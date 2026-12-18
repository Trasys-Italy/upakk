<?php
declare(strict_types=1);
// UPAKK — modulo commerce nativo (MVP): pacchi predefiniti, ordini, pagamento PayPal.
// Prezzo e disponibilità sono sempre ricalcolati lato server dal catalogo: il browser invia solo l'ID del pacco.

const COMMERCE_STATUSES = ['created','approved','paid','failed','cancelled','refunded'];

function commerceCatalog(?string $path = null): array {
 $path ??= __DIR__.'/catalog.json';
 $raw = is_file($path) ? file_get_contents($path) : false;
 if (!is_string($raw) || strlen($raw) > 200000) throw new RuntimeException('catalog');
 $c = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
 if (($c['currency'] ?? null) !== 'EUR' || !is_array($c['ship_to'] ?? null) || !is_array($c['packs'] ?? null)) throw new RuntimeException('catalog shape');
 foreach ($c['ship_to'] as $cc) if (!is_string($cc) || !preg_match('/^[A-Z]{2}$/D', $cc)) throw new RuntimeException('catalog country');
 $ids = [];
 foreach ($c['packs'] as $p) {
  if (!is_string($p['id'] ?? null) || !preg_match('/^[a-z0-9-]{3,60}$/D', $p['id']) || isset($ids[$p['id']])) throw new RuntimeException('catalog id');
  if (!is_int($p['price_cents'] ?? null) || $p['price_cents'] < 100 || $p['price_cents'] > 100000) throw new RuntimeException('catalog price');
  if (!is_bool($p['price_confirmed'] ?? null) || !is_bool($p['purchasable'] ?? null) || !is_string($p['name'] ?? null)) throw new RuntimeException('catalog flags');
  if (!in_array($p['size'] ?? null, ['regular','medium','XL'], true)) throw new RuntimeException('catalog size');
  $ids[$p['id']] = true;
 }
 return $c;
}

/** Restituisce il pacco acquistabile in questo ambiente o lancia eccezione. */
function commerceQuote(array $catalog, mixed $packId, string $env): array {
 if (!is_string($packId)) throw new InvalidArgumentException('pack');
 foreach ($catalog['packs'] as $p) {
  if (hash_equals($p['id'], $packId)) {
   if (!$p['purchasable']) throw new InvalidArgumentException('pack unavailable');
   // In produzione si vendono solo pacchi con prezzo confermato.
   if ($env === 'production' && !$p['price_confirmed']) throw new InvalidArgumentException('pack price unconfirmed');
   return ['id' => $p['id'], 'name' => $p['name'], 'amount_cents' => $p['price_cents'], 'currency' => $catalog['currency']];
  }
 }
 throw new InvalidArgumentException('pack');
}

/** Lingua del cliente per PayPal e pagine di esito. Valori ammessi solo da locales.json; altrimenti la lingua predefinita. */
function commerceLocales(?string $path = null): array {
 static $cache = [];
 $path ??= __DIR__.'/locales.json';
 if (!isset($cache[$path])) {
  $d = json_decode((string)file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
  if (!is_array($d['locales'] ?? null) || !isset($d['locales'][$d['default'] ?? ''])) throw new RuntimeException('locales shape');
  foreach ($d['locales'] as $code => $l) {
   if (!preg_match('/^[a-z]{2}$/D', (string)$code) || !preg_match('/^[a-z]{2}-[A-Z]{2}$/D', (string)($l['paypal'] ?? ''))) throw new RuntimeException('locale');
   foreach (['thanks', 'cancelled'] as $k) if (!preg_match('#^/(?:[a-z0-9-]+/)+$#D', (string)($l[$k] ?? ''))) throw new RuntimeException('locale path');
  }
  $cache[$path] = $d;
 }
 return $cache[$path];
}

function commerceLocale(mixed $lang, ?string $path = null): array {
 $d = commerceLocales($path);
 $code = is_string($lang) && isset($d['locales'][$lang]) && ($d['locales'][$lang]['enabled'] ?? true) !== false ? $lang : $d['default'];
 return ['code' => $code] + $d['locales'][$code];
}

/** Testo breve senza caratteri di controllo né markup, spazi normalizzati, troncato a $max caratteri. */
function commerceCleanText(mixed $s, int $max): string {
 if (!is_string($s) || !mb_check_encoding($s, 'UTF-8')) return '';
 $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
 if (preg_match('/[\x00-\x1F\x7F<>]/u', $s)) return '';
 return mb_substr($s, 0, $max);
}

/**
 * Punto di ritiro scelto sulla mappa (campi pudo_* di PickupMap). null se il modulo non li invia (ripiego testuale).
 * @return array{id:string,cc:string,name:string,address:string}|null
 */
function commercePickupFromPost(array $post): ?array {
 $id = $post['pudo_id'] ?? null;
 if ($id === null || $id === '') return null;
 if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{3,40}$/D', $id)) throw new InvalidArgumentException('pudo_id');
 $cc = $post['pudo_cc'] ?? null;
 if (!is_string($cc) || !preg_match('/^[A-Z]{2}$/D', $cc)) throw new InvalidArgumentException('pudo_cc');
 return ['id' => $id, 'cc' => $cc, 'name' => commerceCleanText($post['pudo_name'] ?? '', 80), 'address' => commerceCleanText($post['pudo_address'] ?? '', 160)];
}

/** Codice del punto di ritiro dal riepilogo salvato ("CODICE | nome | indirizzo"); per le spedizioni (plugin tps-shipping). */
function commercePickupId(string $locker): string {
 return trim(explode(' | ', $locker, 2)[0]);
}

/** Vero se il codice esiste tra i punti sincronizzati del paese (righe compatte: indice 0 = codice). */
function commercePickupKnown(array $rows, string $id): bool {
 foreach ($rows as $r) if (is_array($r) && ($r[0] ?? null) === $id) return true;
 return false;
}

function commerceValidateCheckout(array $post, array $catalog): array {
 $pickup = commercePickupFromPost($post);
 $country = $post['country'] ?? null; $phone = $post['phone'] ?? null;
 // Con la mappa il paese è quello del punto scelto; se il modulo lo invia comunque, deve coincidere.
 if ($pickup !== null && ($country === null || $country === '')) $country = $pickup['cc'];
 if (!is_string($country) || !in_array($country, $catalog['ship_to'], true)) throw new InvalidArgumentException('country');
 if ($pickup !== null) {
  if ($pickup['cc'] !== $country) throw new InvalidArgumentException('country');
  $locker = mb_substr(implode(' | ', array_filter([$pickup['id'], $pickup['name'], $pickup['address']], 'strlen')), 0, 250);
 } else {
  $locker = $post['locker'] ?? null;
  if (!is_string($locker)) throw new InvalidArgumentException('locker');
  $locker = trim(preg_replace('/\s+/u', ' ', $locker) ?? '');
  if (mb_strlen($locker) < 3 || mb_strlen($locker) > 120 || preg_match('/[\x00-\x1F\x7F<>]/u', $locker) || !mb_check_encoding($locker, 'UTF-8')) throw new InvalidArgumentException('locker');
 }
 if (!is_string($phone)) throw new InvalidArgumentException('phone');
 $phone = str_replace(' ', '', trim($phone));
 if (!preg_match('/^\+?[0-9]{8,15}$/D', $phone)) throw new InvalidArgumentException('phone');
 if (($post['terms'] ?? null) !== '1') throw new InvalidArgumentException('terms');
 return ['country' => $country, 'locker' => $locker, 'phone' => $phone, 'pudo_id' => $pickup['id'] ?? null];
}

function commerceFormatAmount(int $cents): string { return intdiv($cents, 100).'.'.str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT); }

function commerceParseAmount(mixed $value): ?int {
 if (!is_string($value) || !preg_match('/^([0-9]{1,7})(?:\.([0-9]{1,2}))?$/D', $value, $m)) return null;
 return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '0', 2, '0');
}

function commerceSchema(PDO $pdo): void {
 $pdo->exec("CREATE TABLE IF NOT EXISTS twc_shop_orders (
  id CHAR(32) PRIMARY KEY,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  environment VARCHAR(12) NOT NULL,
  status VARCHAR(12) NOT NULL,
  pack_id VARCHAR(60) NOT NULL,
  pack_name VARCHAR(160) NOT NULL,
  amount_cents INT UNSIGNED NOT NULL,
  currency CHAR(3) NOT NULL,
  country CHAR(2) NOT NULL,
  locker_cipher TEXT NOT NULL,
  phone_cipher TEXT NOT NULL,
  paypal_order_id VARCHAR(64) NULL UNIQUE,
  paypal_capture_id VARCHAR(64) NULL UNIQUE,
  payer_email_cipher TEXT NULL,
  payer_name_cipher TEXT NULL,
  INDEX(status), INDEX(created_at)
 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
 $pdo->exec("CREATE TABLE IF NOT EXISTS twc_shop_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  received_at DATETIME NOT NULL,
  source VARCHAR(16) NOT NULL,
  external_id VARCHAR(80) NOT NULL,
  event_type VARCHAR(80) NOT NULL,
  order_id CHAR(32) NULL,
  outcome VARCHAR(16) NOT NULL,
  UNIQUE KEY uniq_external (source, external_id),
  INDEX(order_id)
 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** I dati personali (locker, telefono, email, nome) sono cifrati a riposo con la chiave dell'istanza. */
function commerceSeal(string $plain, string $key): string {
 $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
 return base64_encode($n.sodium_crypto_secretbox($plain, $n, $key));
}
function commerceUnseal(string $sealed, string $key): string {
 $v = base64_decode($sealed, true);
 if ($v === false || strlen($v) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) throw new RuntimeException('crypto');
 $p = sodium_crypto_secretbox_open(substr($v, 24), substr($v, 0, 24), $key);
 if ($p === false) throw new RuntimeException('crypto');
 return $p;
}

function commerceCreateOrder(PDO $pdo, array $quote, array $checkout, string $env, string $key): string {
 $id = bin2hex(random_bytes(16));
 $q = $pdo->prepare('INSERT INTO twc_shop_orders (id,created_at,updated_at,environment,status,pack_id,pack_name,amount_cents,currency,country,locker_cipher,phone_cipher) VALUES (?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),?,?,?,?,?,?,?,?,?)');
 $q->execute([$id, $env, 'created', $quote['id'], $quote['name'], $quote['amount_cents'], $quote['currency'], $checkout['country'],
  commerceSeal($checkout['locker'], $key), commerceSeal($checkout['phone'], $key)]);
 return $id;
}

function commerceAttachPayPal(PDO $pdo, string $orderId, string $paypalId): void {
 if (!preg_match('/^[A-Z0-9]{5,64}$/D', $paypalId)) throw new RuntimeException('paypal id');
 $q = $pdo->prepare("UPDATE twc_shop_orders SET paypal_order_id=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND status='created' AND paypal_order_id IS NULL");
 $q->execute([$paypalId, $orderId]);
 if ($q->rowCount() !== 1) throw new RuntimeException('attach');
}

function commerceFindByPayPal(PDO $pdo, string $paypalId): ?array {
 $q = $pdo->prepare('SELECT * FROM twc_shop_orders WHERE paypal_order_id=?');
 $q->execute([$paypalId]);
 $r = $q->fetch(PDO::FETCH_ASSOC);
 return $r ?: null;
}

/**
 * Segna l'ordine come pagato in modo idempotente. Importo e valuta catturati devono coincidere con quelli salvati.
 * Ritorna 'paid' (transizione eseguita), 'already' (già pagato con la stessa cattura) o lancia eccezione.
 */
function commerceMarkPaid(PDO $pdo, string $paypalId, string $captureId, int $amountCents, string $currency, array $payer, string $key): string {
 if (!preg_match('/^[A-Z0-9]{5,64}$/D', $captureId)) throw new RuntimeException('capture id');
 $order = commerceFindByPayPal($pdo, $paypalId);
 if (!$order) throw new RuntimeException('order not found');
 if ($order['status'] === 'paid') {
  if (hash_equals((string)$order['paypal_capture_id'], $captureId)) return 'already';
  throw new RuntimeException('capture mismatch');
 }
 if ((int)$order['amount_cents'] !== $amountCents || $order['currency'] !== $currency) throw new RuntimeException('amount mismatch');
 if (!in_array($order['status'], ['created','approved'], true)) throw new RuntimeException('status '.$order['status']);
 $email = is_string($payer['email'] ?? null) && strlen($payer['email']) <= 254 ? $payer['email'] : '';
 $name = is_string($payer['name'] ?? null) ? mb_substr($payer['name'], 0, 160) : '';
 $q = $pdo->prepare("UPDATE twc_shop_orders SET status='paid',paypal_capture_id=?,payer_email_cipher=?,payer_name_cipher=?,updated_at=UTC_TIMESTAMP() WHERE paypal_order_id=? AND status IN ('created','approved')");
 $q->execute([$captureId, commerceSeal($email, $key), commerceSeal($name, $key), $paypalId]);
 if ($q->rowCount() !== 1) {
  $again = commerceFindByPayPal($pdo, $paypalId);
  if ($again && $again['status'] === 'paid' && hash_equals((string)$again['paypal_capture_id'], $captureId)) return 'already';
  throw new RuntimeException('concurrent update');
 }
 return 'paid';
}

function commerceSetStatus(PDO $pdo, string $paypalId, array $from, string $to): bool {
 if (!in_array($to, COMMERCE_STATUSES, true) || array_diff($from, COMMERCE_STATUSES)) throw new RuntimeException('status');
 $in = implode(',', array_fill(0, count($from), '?'));
 $q = $pdo->prepare("UPDATE twc_shop_orders SET status=?,updated_at=UTC_TIMESTAMP() WHERE paypal_order_id=? AND status IN ($in)");
 $q->execute([$to, $paypalId, ...$from]);
 return $q->rowCount() === 1;
}

/** Registra un evento esterno una sola volta. Ritorna false se già ricevuto (replay o reinvio). */
function commerceRecordEvent(PDO $pdo, string $source, string $externalId, string $type, ?string $orderId, string $outcome): bool {
 try {
  $q = $pdo->prepare('INSERT INTO twc_shop_events (received_at,source,external_id,event_type,order_id,outcome) VALUES (UTC_TIMESTAMP(),?,?,?,?,?)');
  $q->execute([$source, mb_substr($externalId, 0, 80), mb_substr($type, 0, 80), $orderId, $outcome]);
  return true;
 } catch (PDOException $e) {
  if (($e->errorInfo[1] ?? null) === 1062) return false;
  throw $e;
 }
}

/** Elenco ordini per il pannello operativo (dati personali decifrati solo qui, mai nei log). */
function commerceOrderList(PDO $pdo, string $key, int $limit = 100): array {
 $limit = max(1, min(500, $limit));
 $rows = $pdo->query('SELECT * FROM twc_shop_orders ORDER BY created_at DESC LIMIT '.$limit)->fetchAll(PDO::FETCH_ASSOC);
 foreach ($rows as &$r) {
  foreach (['locker','phone','payer_email','payer_name'] as $f) {
   $c = $r[$f.'_cipher'] ?? null;
   try { $r[$f] = is_string($c) && $c !== '' ? commerceUnseal($c, $key) : ''; } catch (Throwable) { $r[$f] = '(non leggibile)'; }
   unset($r[$f.'_cipher']);
  }
 }
 return $rows;
}
