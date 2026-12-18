<?php
// Runtime 1.8 + plugin tps-shipping (MySQL): attivazione e tabelle del plugin, riquadri nella Logistica, azioni con
// riconferma, ordini letti tramite il Core (commerce.read), credenziali (credentials.read), servizio "pickup.points"
// nella mappa pubblica (backend/pudo/api.php) e nel controllo del checkout. Finto server IndaBox: nessuna chiamata reale.
declare(strict_types=1);
$repo = dirname(__DIR__);
require $repo.'/tps/plugins/tps-shipping/tests/fixtures/indabox/start.php';
[$base, $fake, $stop] = indaboxFakeStart();
require $repo.'/backend/site-config.php';
require $repo.'/backend/core-crypto.php';
require $repo.'/backend/plugin-runtime.php';
require $repo.'/backend/commerce/commerce-core.php';
$ok = fn(bool $c, string $m) => $c ?: throw new RuntimeException('FAIL: '.$m);
$home = sys_get_temp_dir().'/tps-ship-int-'.bin2hex(random_bytes(4));
$priv = "$home/private"; $core = "$home/site/backend/plugins";
mkdir($priv, 0700, true); mkdir($core, 0755, true);
$priv = realpath($priv);
file_put_contents("$priv/app.key", base64_encode(random_bytes(32))); chmod("$priv/app.key", 0600);
copy("$fake/indabox.json", "$priv/indabox.json");
// Plugin copiato come lo pubblica il deploy (senza test e documentazione) con l'elenco delle impronte
$src = $repo.'/tps/plugins/tps-shipping'; $dst = "$core/tps-shipping";
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
 $rel = substr($f->getPathname(), strlen($src) + 1);
 if (str_starts_with($rel, 'tests') || str_ends_with($rel, '.md')) continue;
 $t = "$dst/$rel"; $f->isDir() ? @mkdir($t, 0755, true) : ((is_dir(dirname($t)) || mkdir(dirname($t), 0755, true)) && copy($f->getPathname(), $t));
}
file_put_contents("$dst/.twc-files.json", json_encode(['files' => TwcRuntime::hashTree($dst)]));
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=twc_ci;charset=utf8mb4', 'twc_ci', 'ci-only-password', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
foreach (['twc_p_tps_shipping_inpost', 'twc_p_tps_shipping_indabox', 'twc_shop_orders', 'twc_shop_events'] as $t) $pdo->exec("DROP TABLE IF EXISTS $t");
$rt = fn() => new TwcRuntime($priv, $core, $pdo, '0.2.0', ['login', 'logout']);
$api = function (string $q) use ($repo, $priv, $core): array {
 $env = 'TWC_PRIVATE_DIR='.escapeshellarg($priv).' TWC_TEST_PLUGINS_DIR='.escapeshellarg($core).' INDABOX_TEST_BASE='.escapeshellarg((string)getenv('INDABOX_TEST_BASE'));
 $out = shell_exec($env.' '.escapeshellarg(PHP_BINARY).' '.escapeshellarg($repo.'/tests/fixtures/pudo-api-cli.php').' '.escapeshellarg($q).' 2>/dev/null');
 return json_decode((string)$out, true) ?? ['raw' => $out];
};
try {
 mkdir("$priv/pudo", 0700, true);
 file_put_contents("$priv/pudo/pudo-IT.json", json_encode(['updated' => '2026-12-18', 'p' => [
  ['KR01P', 'Tabacchi InPost', 39.40, 17.13, 'Via Mare 1', '88811', 'Cirò Marina', '', [], 'P', 0],
  ['KR02L', 'Locker InPost', 39.38, 17.14, 'Via Lido 2', '88811', 'Cirò Marina', '', [], 'L', 1],
 ]]));
 // Plugin spento: la mappa resta solo InPost
 $r = $api('action=nearest&cc=IT&lat=39.37&lng=17.13&n=5');
 $ok(($r['partner'] ?? null) === false && !in_array('I', array_column($r['points'] ?? [], 'kind'), true) && count($r['points']) === 2, 'plugin spento: solo InPost');

 // Attivazione: capacità del Runtime 1.8 riconosciute, tabelle del plugin create
 $r = $rt(); $r->boot();
 $ok($r->plugins['tps-shipping']['status'] === 'disabled' && $r->compatibility($r->plugins['tps-shipping']['manifest']) === '', 'installato spento e compatibile');
 $r->activate('tps-shipping');
 $r = $rt(); $ok($r->boot() === [], 'caricato senza problemi');
 $tables = $pdo->query("SHOW TABLES LIKE 'twc_p_tps_shipping_%'")->fetchAll(PDO::FETCH_COLUMN);
 sort($tables);
 $ok($tables === ['twc_p_tps_shipping_indabox', 'twc_p_tps_shipping_inpost'], 'tabelle con il prefisso del plugin');
 $ok(array_column($r->opPanels['logistics'] ?? [], 'label') === ['Spedizioni', 'Impostazioni InPost', 'Impostazioni IndaBox'], 'tre riquadri nella Logistica');
 $ok($r->opActions['p_ship_create']['reauth'] === true && $r->opActions['p_ship_create_free']['reauth'] === false && $r->opActions['p_ibx_submit']['reauth'] === true && $r->opActions['p_ship_settings']['reauth'] === true && $r->opActions['p_ibx_settings']['reauth'] === true, 'riconferma per creazione, segnalazione e impostazioni');
 $ok($r->opActions['p_ship_create']['permissions'] === ['logistics.manage', 'commerce.manage'], 'permessi logistica ed e-commerce');
 $ok(isset($r->services['pickup.points']), 'servizio punti di ritiro');

 // Ordini tramite il Core (commerce.read) con la taglia del pacco
 commerceSchema($pdo);
 $key = keyRead($priv);
 $pack = commerceCatalog()['packs'][0];
 $oid = commerceCreateOrder($pdo, ['id' => $pack['id'], 'name' => $pack['name'], 'amount_cents' => 6490, 'currency' => 'EUR'], ['country' => 'IT', 'locker' => 'IBX-2597 | Bar Centrale | Via Roma 10', 'phone' => '3331234567'], 'staging', $key);
 $pdo->prepare("UPDATE twc_shop_orders SET status='paid' WHERE id=?")->execute([$oid]);
 $panel = $r->opPanels['logistics'][0];
 $_SESSION = [];
 $html = $r->run($panel['plugin'], $panel['render'], [], ['id' => 1, 'username' => 'ops', 'role' => 'operational_admin', 'csrf' => 'c', 'can' => fn() => true]);
 $ok(str_contains($html, 'Punto IndaBox') && str_contains($html, 'IBX-2597') && str_contains($html, '3331234567') && str_contains($html, 'value="64,90"'), 'riquadro Spedizioni con l\'ordine decifrato dal Core');
 $ok(($pack['size'] ?? '') === '' || str_contains(json_encode($r->plugins['tps-shipping']['api']->commerceOrders()), '"pack_size":"'.$pack['size'].'"'), 'taglia del pacco negli ordini');

 // Credenziali dal deploy (solo i nomi ammessi)
 $apiObj = $r->plugins['tps-shipping']['api'];
 $ok($apiObj->credentials('indabox')['merchant_id'] === 'M1' && $apiObj->credentials('inpost-global') === null, 'credenziali lette dalla cartella privata');
 $t = false; try { $apiObj->credentials('../app'); } catch (InvalidArgumentException) { $t = true; }
 $ok($t, 'solo credenziali ammesse');

 // IndaBox spento nelle impostazioni del plugin: mappa invariata
 $r2 = $api('action=nearest&cc=IT&lat=39.37&lng=17.13&n=5');
 $ok(($r2['partner'] ?? null) === false && !in_array('I', array_column($r2['points'], 'kind'), true), 'IndaBox spento: solo InPost');
 // Acceso: punti IndaBox nella mappa, filtri, verifica del checkout
 indaboxSaveSettings("$priv/plugin-data/tps-shipping", ['enabled' => '1', 'mode' => 'sandbox', 'radius_km' => '10', 'require_totp' => '1'], 'ops');
 $ok($api('action=points&cc=IT')['partner'] === true && ($api('action=points&cc=PL')['partner'] ?? false) === false, 'points: partner solo in Italia');
 $r3 = $api('action=nearest&cc=IT&lat=39.37&lng=17.13&n=5');
 $ok($r3['partner'] === true && $r3['points'][0]['id'] === 'IBX-3001' && in_array('P', array_column($r3['points'], 'kind'), true), 'InPost e IndaBox insieme, il più vicino primo');
 $km = array_column($r3['points'], 'km'); $sorted = $km; sort($sorted);
 $ok($km === $sorted, 'ordinati per distanza');
 $ok(array_column($api('action=nearest&cc=IT&lat=39.37&lng=17.13&n=5&kind=I')['points'], 'kind') === ['I', 'I'], 'solo IndaBox');
 $ok(!in_array('I', array_column($api('action=nearest&cc=IT&lat=39.37&lng=17.13&n=5&kind=L')['points'], 'kind'), true), 'locker: niente IndaBox');
 $ok(in_array('I', array_column($api('action=nearest&cc=IT&lat=39.37&lng=17.13&n=5&kind=P')['points'], 'kind'), true), 'negozi: anche IndaBox');
 // Verifica del checkout (servizio del plugin, stesso runtime pubblico)
 putenv('TWC_PRIVATE_DIR='.$priv); putenv('TWC_TEST_PLUGINS_DIR='.$core);
 require $repo.'/backend/plugin-public.php';
 $svc = twcPickupService('staging');
 $ok($svc !== null && ($svc['owns'])('IBX-2597') && !($svc['owns'])('KR01P'), 'il plugin riconosce i suoi punti');
 $ok(($svc['check'])('IT', 'IBX-2597', ['indabox_terms' => '1']) === null, 'punto noto e condizioni accettate');
 $ok(str_contains((string)($svc['check'])('IT', 'IBX-2597', []), 'condizioni'), 'condizioni IndaBox obbligatorie');
 $ok(str_contains((string)($svc['check'])('IT', 'IBX-9999', ['indabox_terms' => '1']), 'non è disponibile'), 'punto mai visto rifiutato');
 // IndaBox non raggiungibile: la mappa continua con InPost
 file_put_contents("$priv/indabox.json", json_encode(['merchant_id' => 'M1', 'api_key' => 'SBAGLIATA']));
 array_map('unlink', glob("$priv/plugin-data/tps-shipping/indabox/cache/near-*.json") ?: []);
 $r4 = $api('action=nearest&cc=IT&lat=39.37&lng=17.13&n=5');
 $ok(!in_array('I', array_column($r4['points'], 'kind'), true) && in_array('P', array_column($r4['points'], 'kind'), true), 'errore IndaBox: restano i punti InPost');
 // Plugin disattivato: di nuovo solo InPost
 $rt()->deactivate('tps-shipping');
 $ok(($api('action=nearest&cc=IT&lat=39.37&lng=17.13&n=5')['partner'] ?? null) === false, 'plugin disattivato: niente partner');
 echo "TPS Shipping plugin + Runtime 1.8 (MySQL) checks passed\n";
} finally { $stop(); exec('rm -rf '.escapeshellarg($home)); }
