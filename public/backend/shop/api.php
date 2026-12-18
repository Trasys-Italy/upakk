<?php
declare(strict_types=1);
// API pubblica dello shop UPAKK: crea ordine (pacco pronto o UPAKK su misura) → PayPal → ritorno/cattura → webhook.
// quote: preventivo JSON del carrello su misura (autorità su prezzi e capienza); cart: ordine dal carrello su misura.
// catalog: catalogo pubblico dall'anagrafica (con disponibilità); img: foto dei prodotti dell'anagrafica.
ini_set('display_errors', '0');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
require __DIR__.'/../commerce/shop-runtime.php';

$env = webCoreRequireEnvironment();
$host = webCoreHost($env);
$site = 'https://'.$host;
$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
$method = $_SERVER['REQUEST_METHOD'] ?? '';

function shopRedirect(string $url): never { header('Location: '.$url, true, 303); exit; }
function shopFail(int $code, string $text): never { http_response_code($code); header('Content-Type: text/plain; charset=UTF-8'); echo $text, "\n"; exit; }
function shopLog(string $what, Throwable $e): void { error_log('UPAKK shop '.$what.': '.get_class($e).' '.preg_replace('/[^A-Za-z0-9 _.\/-]/', '', substr($e->getMessage(), 0, 120))); }
function shopJson(int $code, array $data): never { http_response_code($code); header('Content-Type: application/json; charset=UTF-8'); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n"; exit; }
/** Il punto scelto sulla mappa deve esistere tra quelli sincronizzati (se i dati del paese sono disponibili). */
function shopCheckPickup(string $env, array $checkout, bool $shopsOnly = false): void {
 if ($checkout['pudo_id'] === null) return;
 require_once __DIR__.'/../pudo/pudo-core.php';
 // Punto IndaBox: IndaBox acceso, punto visto in una ricerca recente, condizioni IndaBox accettate (richiesto dal contratto merchant).
 if (str_starts_with($checkout['pudo_id'], 'IBX-')) {
  require_once __DIR__.'/../indabox/indabox-core.php';
  if (!indaboxActive($env, $checkout['country']) || indaboxKnownPoint($env, $checkout['pudo_id']) === null) shopFail(400, 'Il punto IndaBox scelto non è disponibile: scegline un altro.');
  if (($_POST['indabox_terms'] ?? null) !== '1') shopFail(400, 'Per ritirare in un punto IndaBox accetta le condizioni del servizio IndaBox.');
  return;
 }
 $points = pudoLoad($env, $checkout['country']);
 if ($points === null) return;
 // Locker esclusi con il blocco estivo, o sempre se il pacco contiene prodotti che temono il caldo.
 $rows = pudoSeasonFilter($points['p'], $shopsOnly || pudoLockersBlocked(pudoSeasonLoad($env), $checkout['country']));
 if (!commercePickupKnown($rows, $checkout['pudo_id'])) shopFail(400, $shopsOnly ? 'Il tuo pacco contiene prodotti che temono il caldo: scegli un negozio InPost, non un locker.' : 'Il punto di ritiro scelto non è disponibile in questo periodo: scegline un altro.');
}
/** Giacenza vendibile dall'anagrafica (solo se lo shop usa il catalogo pubblicato). */
function shopStock(PDO $pdo, array $shop): ?array {
 if (($shop['source'] ?? '') !== 'anagrafica') return null;
 require_once __DIR__.'/../catalog/catalog-core.php';
 catalogSchema($pdo);
 return catalogStockMap($pdo);
}

try {
 $rt = shopRuntime($env);
 $pdo = $rt['pdo'];
 $paypal = PayPalClient::forEnvironment($rt['paypal'], $env);

 if ($action === 'create' && $method === 'POST') {
  if (!shopSameOrigin($_SERVER, $host)) shopFail(403, 'Richiesta non valida.');
  try { shopRateLimit($rt['dir'], (string)($_SERVER['REMOTE_ADDR'] ?? '')); }
  catch (OverflowException) { shopFail(429, 'Troppe richieste. Riprova tra qualche minuto.'); }
  try {
   $quote = commerceQuote($rt['catalog'], $_POST['pack'] ?? null, $env);
   $checkout = commerceValidateCheckout($_POST, $rt['catalog']);
  } catch (InvalidArgumentException $e) {
   shopFail(400, 'Controlla i dati del modulo: punto di ritiro, cellulare e accettazione delle condizioni sono obbligatori.');
  }
  shopCheckPickup($env, $checkout);
  $loc = commerceLocale($_POST['lang'] ?? null);
  $orderId = commerceCreateOrder($pdo, $quote, $checkout, $env, $rt['key']);
  [$ppId, $approve] = $paypal->createOrder($orderId, 'uPakk - '.$quote['name'], $quote['amount_cents'], $quote['currency'],
   $site.'/backend/shop/api.php?action=return&lang='.$loc['code'], $site.'/backend/shop/api.php?action=cancel&lang='.$loc['code'], 'uPakk', $loc['paypal']);
  commerceAttachPayPal($pdo, $orderId, $ppId);
  shopRedirect($approve);
 }

 if ($action === 'catalog' && $method === 'GET') {
  // Catalogo pubblico: solo se pubblicato dall'anagrafica; i segnaposto del repository sono già nella pagina statica.
  $c = $rt['shop'];
  if (($c['source'] ?? '') !== 'anagrafica') shopJson(200, ['source' => 'repo']);
  $stock = shopStock($pdo, $c);
  $c['stock'] = array_map(fn($n) => min(99, (int)$n), array_intersect_key($stock ?? [], array_flip(array_column($c['products'], 'id'))));
  if ($env === 'production') {
   $c['products'] = array_values(array_filter($c['products'], fn($p) => $p['price_confirmed']));
   $ids = array_flip(array_column($c['products'], 'id'));
   $c['recipes'] = array_values(array_filter($c['recipes'], fn($r) => $r['price_confirmed'] && !array_diff_key(array_flip(array_column($r['bom'], 'sku')), $ids)));
  }
  unset($c['_note']);
  // Varianti WebP delle foto (plugin images.variants acceso): larghezze per foto, la pagina le chiede con &w=
  require_once __DIR__.'/../catalog/catalog-core.php';
  $files = [];
  foreach (array_merge($c['products'], $c['recipes']) as $it) foreach ((array)($it['images'] ?? []) as $f) $files[] = $f;
  $variants = catalogImageVariantWidths($rt['dir'], $files);
  if ($variants) $c['img_variants'] = $variants;
  header('Cache-Control: public, max-age=60');
  shopJson(200, $c);
 }

 if ($action === 'img' && $method === 'GET') {
  require_once __DIR__.'/../catalog/catalog-core.php';
  $f = is_string($_GET['f'] ?? null) ? $_GET['f'] : '';
  $path = $rt['dir'].'/catalog/media/'.$f;
  if (!catalogImageValidName($f) || !is_file($path)) shopFail(404, 'Not found');
  $type = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($f, PATHINFO_EXTENSION)];
  // &w=<larghezza>: variante WebP (contratto images.variants), solo se esiste e il plugin che le crea è acceso
  if (isset($_GET['w'])) {
   $w = is_string($_GET['w']) && preg_match('/^[1-9][0-9]{1,3}$/D', $_GET['w']) ? (int)$_GET['w'] : 0;
   $v = null;
   foreach (catalogImageVariantWidths($rt['dir'], [$f])[$f] ?? [] as $vw) if ($vw === $w) $v = TpsImageVariants::path($path, $w, 'webp');
   if ($v === null || !is_file($v)) shopFail(404, 'Not found');
   [$path, $type] = [$v, 'image/webp'];
  }
  header('Content-Type: '.$type);
  header('Content-Length: '.filesize($path));
  header('Cache-Control: public, max-age=31536000, immutable');
  header_remove('X-Robots-Tag');
  readfile($path);
  exit;
 }

 if ($action === 'quote' && $method === 'POST') {
  if (!shopSameOrigin($_SERVER, $host)) shopJson(403, ['error' => 'origin']);
  try { shopRateLimit($rt['dir'], (string)($_SERVER['REMOTE_ADDR'] ?? ''), 120, 3000, 'quote'); }
  catch (OverflowException) { shopJson(429, ['error' => 'rate']); }
  $raw = file_get_contents('php://input', false, null, 0, 8193);
  $in = is_string($raw) && strlen($raw) <= 8192 ? json_decode($raw, true, 6) : null;
  $cc = is_array($in) && is_string($in['country'] ?? null) && in_array($in['country'], $rt['catalog']['ship_to'], true) ? $in['country'] : null;
  if ($cc === null) shopJson(400, ['error' => 'country']);
  try { $lines = shopParseCart($in['cart'] ?? null, $rt['shop']); }
  catch (InvalidArgumentException) { shopJson(400, ['error' => 'cart']); }
  shopJson(200, shopQuote($rt['shop'], $lines, $cc, $env, shopStock($pdo, $rt['shop'])));
 }

 if ($action === 'cart' && $method === 'POST') {
  if (!shopSameOrigin($_SERVER, $host)) shopFail(403, 'Richiesta non valida.');
  try { shopRateLimit($rt['dir'], (string)($_SERVER['REMOTE_ADDR'] ?? '')); }
  catch (OverflowException) { shopFail(429, 'Troppe richieste. Riprova tra qualche minuto.'); }
  try {
   $lines = shopParseCart($_POST['cart'] ?? null, $rt['shop']);
   $checkout = commerceValidateCheckout($_POST, $rt['catalog']);
  } catch (InvalidArgumentException $e) {
   shopFail(400, 'Controlla i dati del modulo: pacco, punto di ritiro, cellulare e accettazione delle condizioni sono obbligatori.');
  }
  // Rivalidazione server prima del pagamento: composizione, prezzi e capienza dal catalogo, paese dal punto di ritiro.
  $sq = shopQuote($rt['shop'], $lines, $checkout['country'], $env, shopStock($pdo, $rt['shop']));
  if (!$sq['ok']) shopFail(409, 'Il tuo UPAKK non si può confermare così com\'è (spazio, peso o disponibilità): torna allo shop e correggilo.');
  shopCheckPickup($env, $checkout, $sq['shops_only']);
  $loc = commerceLocale($_POST['lang'] ?? null);
  $quote = ['id' => 'upakk-'.$sq['box'], 'name' => shopOrderLabel($sq), 'amount_cents' => $sq['total_cents'], 'currency' => $rt['shop']['currency']];
  $orderId = commerceCreateOrder($pdo, $quote, $checkout, $env, $rt['key']);
  shopSaveComposition($pdo, $orderId, $sq, $rt['shop']);
  [$ppId, $approve] = $paypal->createOrder($orderId, 'uPakk - '.$quote['name'], $quote['amount_cents'], $quote['currency'],
   $site.'/backend/shop/api.php?action=return&lang='.$loc['code'], $site.'/backend/shop/api.php?action=cancel&lang='.$loc['code'], 'uPakk', $loc['paypal']);
  commerceAttachPayPal($pdo, $orderId, $ppId);
  shopRedirect($approve);
 }

 if (($action === 'return' || $action === 'cancel') && $method === 'GET') {
  $token = $_GET['token'] ?? null;
  $loc = commerceLocale($_GET['lang'] ?? null);
  if (!is_string($token) || !preg_match('/^[A-Z0-9]{5,64}$/D', $token) || !($order = commerceFindByPayPal($pdo, $token))) shopRedirect($site.$loc['cancelled']);
  if ($action === 'cancel') { commerceSetStatus($pdo, $token, ['created'], 'cancelled'); shopRedirect($site.$loc['cancelled']); }
  if ($order['status'] === 'paid') shopRedirect($site.$loc['thanks']);
  try {
   $cap = $paypal->captureOrder($token);
   commerceMarkPaid($pdo, $token, $cap['capture_id'], $cap['amount_cents'], $cap['currency'], $cap['payer'], $rt['key']);
   commerceRecordEvent($pdo, 'return', $cap['capture_id'], 'capture', $order['id'], 'paid');
   shopRedirect($site.$loc['thanks']);
  } catch (Throwable $e) {
   shopLog('capture', $e);
   $again = commerceFindByPayPal($pdo, $token);
   shopRedirect($site.($again && $again['status'] === 'paid' ? $loc['thanks'] : $loc['cancelled']));
  }
 }

 if ($action === 'webhook' && $method === 'POST') {
  $raw = file_get_contents('php://input', false, null, 0, 65537);
  if (!is_string($raw) || strlen($raw) > 65536) shopFail(413, 'payload');
  $webhookId = (string)($rt['paypal']['webhook_id'] ?? '');
  $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
  if (!$paypal->verifyWebhook($headers, $raw, $webhookId)) shopFail(400, 'signature');
  $event = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
  $eventId = (string)($event['id'] ?? ''); $type = (string)($event['event_type'] ?? ''); $res = $event['resource'] ?? [];
  if ($eventId === '' || !is_array($res)) shopFail(400, 'event');
  $ppId = match (true) {
   $type === 'CHECKOUT.ORDER.APPROVED' => (string)($res['id'] ?? ''),
   str_starts_with($type, 'PAYMENT.CAPTURE.') => (string)($res['supplementary_data']['related_ids']['order_id'] ?? ''),
   default => '',
  };
  $order = $ppId !== '' ? commerceFindByPayPal($pdo, $ppId) : null;
  $outcome = 'ignored';
  if ($order) {
   if ($type === 'CHECKOUT.ORDER.APPROVED' && in_array($order['status'], ['created','approved'], true)) {
    // Il cliente ha approvato ma potrebbe aver chiuso il browser: catturiamo lato server.
    commerceSetStatus($pdo, $ppId, ['created'], 'approved');
    $cap = $paypal->captureOrder($ppId);
    commerceMarkPaid($pdo, $ppId, $cap['capture_id'], $cap['amount_cents'], $cap['currency'], $cap['payer'], $rt['key']);
    $outcome = 'paid';
   } elseif ($type === 'PAYMENT.CAPTURE.COMPLETED') {
    $amount = commerceParseAmount($res['amount']['value'] ?? null);
    if ($amount === null || !is_string($res['id'] ?? null)) shopFail(400, 'capture');
    commerceMarkPaid($pdo, $ppId, $res['id'], $amount, (string)($res['amount']['currency_code'] ?? ''), [], $rt['key']);
    $outcome = 'paid';
   } elseif (in_array($type, ['PAYMENT.CAPTURE.REFUNDED','PAYMENT.CAPTURE.REVERSED'], true)) {
    $outcome = commerceSetStatus($pdo, $ppId, ['paid'], 'refunded') ? 'refunded' : 'noop';
   } elseif ($type === 'PAYMENT.CAPTURE.DENIED') {
    $outcome = commerceSetStatus($pdo, $ppId, ['created','approved'], 'failed') ? 'failed' : 'noop';
   }
  }
  // Registrazione dopo l'elaborazione: un errore sopra fa ritentare PayPal; le transizioni sono idempotenti.
  commerceRecordEvent($pdo, 'paypal', $eventId, $type, $order['id'] ?? null, $outcome);
  http_response_code(200); header('Content-Type: text/plain; charset=UTF-8'); echo "ok\n"; exit;
 }

 shopFail(404, 'Not found');
} catch (Throwable $e) {
 shopLog('failure', $e);
 if ($action === 'webhook') shopFail(500, 'error');
 if ($action === 'quote') shopJson(500, ['error' => 'server']);
 shopRedirect($site.(isset($loc) ? $loc['cancelled'] : '/ordine/annullato/'));
}
