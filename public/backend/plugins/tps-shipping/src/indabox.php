<?php
declare(strict_types=1);
/**
 * TPS Shipping — punti di ritiro IndaBox (API merchant v1.2, https://www.indabox.it/api-integration/).
 *
 * Chiamate: POST <base>/<script>.php con id_merchant, msg (JSON) e token = HMAC-SHA256(msg, id_merchant . apikey) in esadecimale.
 * Basi: sandbox https://www.indabox.it/sandbox/v1.2 · produzione https://www.indabox.it/api/v1.2 (solo con il merchant in produzione).
 *
 * $dir = cartella dati del plugin. Credenziali: indabox.json della cartella privata del Core {merchant_id, api_key}, scritte dal
 * deploy di staging dai secret GitHub INDABOX_MERCHANT_ID / INDABOX_API_KEY e lette con "credentials.read". Mai nel repository.
 * Impostazioni: <dati plugin>/indabox/settings.json (0600). Cache delle ricerche e punti già visti: <dati plugin>/indabox/cache/.
 *
 * I punti IndaBox entrano nella mappa dei punti di ritiro tramite il servizio "pickup.points" (solo Italia, tipo "I", codice
 * "IBX-<pointid>"). IndaBox non trasporta i pacchi: il pacco va spedito all'indirizzo del punto con un corriere, poi si
 * "segnala" a IndaBox (submitOrder), che restituisce il codice di ritiro (U…).
 */
require_once __DIR__.'/site.php';

/** Tabella delle segnalazioni del plugin (= $tps->table('indabox')). */
const TPS_SHIP_T_INDABOX = 'twc_p_tps_shipping_indabox';

function tpsShipClean(mixed $s, int $max = 160): string {
 $s = trim(preg_replace('/\s+/u', ' ', (string)$s) ?? '');
 $s = preg_replace('/[\x00-\x1F\x7F<>]/u', '', $s) ?? '';
 return mb_substr($s, 0, $max);
}

function tpsShipKm(float $a1, float $o1, float $a2, float $o2): float {
 $h = sin(deg2rad($a2 - $a1) / 2) ** 2 + cos(deg2rad($a1)) * cos(deg2rad($a2)) * sin(deg2rad($o2 - $o1) / 2) ** 2;
 return 2 * 6371.0 * asin(min(1.0, sqrt($h)));
}

const INDABOX_BASE = ['sandbox' => 'https://www.indabox.it/sandbox/v1.2', 'production' => 'https://www.indabox.it/api/v1.2'];
const INDABOX_COUNTRIES = ['IT'];
const INDABOX_PREFIX = 'IBX-';
const INDABOX_CACHE_TTL = 86400;          // ricerche: 24 ore
const INDABOX_KNOWN_TTL = 90 * 86400;     // punti già visti: 90 giorni
const INDABOX_KNOWN_MAX = 20000;
/** Limiti dichiarati da IndaBox: 0,2 m³ e 500 € per pacco; peso 15 o 20 kg secondo la pagina (da confermare: si usa 15). */
const INDABOX_MAX_KG = 15;
const INDABOX_MAX_VALUE_CENTS = 50000;

final class IndaboxError extends RuntimeException {
 /** @param array<string,string[]> $fields */
 public function __construct(string $message, public readonly array $fields = []) { parent::__construct($message); }
}

function indaboxDir(string $dir): string {
 $d = $dir.'/indabox';
 if (!is_dir($d)) mkdir($d, 0700, true);
 @chmod($d, 0700);
 return $d;
}

function indaboxDataDir(string $dir): string {
 $d = indaboxDir($dir).'/cache';
 if (!is_dir($d)) @mkdir($d, 0700, true);
 return $d;
}

/** Credenziali merchant dal file del deploy (array letto con $tps->credentials('indabox')), o null. */
function indaboxCredentials(?array $j): ?array {
 if (!is_array($j) || !is_string($j['merchant_id'] ?? null) || !is_string($j['api_key'] ?? null) || $j['merchant_id'] === '' || $j['api_key'] === '') return null;
 if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $j['merchant_id'])) return null;
 return ['merchant_id' => $j['merchant_id'], 'api_key' => $j['api_key']];
}

function indaboxBase(array $settings): string {
 $t = PHP_SAPI === 'cli' ? getenv('INDABOX_TEST_BASE') : false;
 if (is_string($t) && $t !== '') return rtrim($t, '/').'/'.$settings['mode'];
 return INDABOX_BASE[$settings['mode']];
}

function indaboxDefaults(): array {
 return ['enabled' => false, 'mode' => 'sandbox', 'radius_km' => 10, 'require_totp' => true, 'changed_at' => null, 'changed_by' => null];
}

function indaboxSettings(string $dir): array {
 $d = indaboxDefaults();
 $f = indaboxDir($dir).'/settings.json';
 $j = is_file($f) && !is_link($f) ? json_decode((string)file_get_contents($f), true) : null;
 if (!is_array($j)) return $d;
 if (is_bool($j['enabled'] ?? null)) $d['enabled'] = $j['enabled'];
 if (in_array($j['mode'] ?? null, ['sandbox', 'production'], true)) $d['mode'] = $j['mode'];
 if (is_int($j['radius_km'] ?? null) && $j['radius_km'] >= 1 && $j['radius_km'] <= 50) $d['radius_km'] = $j['radius_km'];
 if (is_bool($j['require_totp'] ?? null)) $d['require_totp'] = $j['require_totp'];
 foreach (['changed_at', 'changed_by'] as $k) if (is_string($j[$k] ?? null)) $d[$k] = $j[$k];
 return $d;
}

function indaboxWriteSettings(string $dir, array $s): void {
 $f = indaboxDir($dir).'/settings.json';
 file_put_contents($f.'.tmp', json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
 chmod($f.'.tmp', 0600);
 rename($f.'.tmp', $f);
}

function indaboxSaveSettings(string $dir, array $in, string $user): array {
 $mode = $in['mode'] ?? '';
 $radius = filter_var($in['radius_km'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
 $err = [];
 if (!in_array($mode, ['sandbox', 'production'], true)) $err['mode'] = ['valore non valido'];
 if ($radius === false) $err['radius_km'] = ['tra 1 e 50 km'];
 if ($err) throw new IndaboxError('Impostazioni non valide', $err);
 $s = array_merge(indaboxSettings($dir), ['enabled' => ($in['enabled'] ?? '') === '1', 'mode' => $mode, 'radius_km' => $radius,
  'require_totp' => ($in['require_totp'] ?? '') === '1', 'changed_at' => gmdate('Y-m-d H:i:s'), 'changed_by' => mb_substr($user, 0, 64)]);
 indaboxWriteSettings($dir, $s);
 return $s;
}

/** IndaBox attivo nel checkout: acceso in dashboard e con le credenziali sul server. */
function indaboxActive(string $dir, ?array $cred, ?string $cc = null): bool {
 if ($cc !== null && !in_array($cc, INDABOX_COUNTRIES, true)) return false;
 return indaboxSettings($dir)['enabled'] && $cred !== null;
}

// ---------------------------------------------------------------- chiamate

/** Firma del messaggio: HMAC-SHA256 del JSON esatto, chiave = id merchant + apikey. */
function indaboxToken(array $cred, string $msg): string {
 return hash_hmac('sha256', $msg, $cred['merchant_id'].$cred['api_key']);
}

/** Chiamata firmata. Ritorna la risposta JSON decodificata; lancia IndaboxError con il testo dell'errore IndaBox. */
function indaboxCall(array $cred, array $settings, string $script, array $msg): array {
 if (!preg_match('/^[A-Za-z]+$/D', $script)) throw new InvalidArgumentException('script');
 $json = json_encode($msg === [] ? new stdClass() : $msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
 $ch = curl_init(indaboxBase($settings).'/'.$script.'.php');
 curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10,
  CURLOPT_POSTFIELDS => http_build_query(['id_merchant' => $cred['merchant_id'], 'msg' => $json, 'token' => indaboxToken($cred, $json)]),
  CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_USERAGENT => tpsShipUserAgent('indabox')]);
 $body = curl_exec($ch);
 $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
 curl_close($ch);
 if (!is_string($body)) throw new IndaboxError('IndaBox non raggiungibile');
 $j = json_decode(trim($body), true);
 if (!is_array($j)) {
  $txt = is_string($j) ? $j : trim(strip_tags($body));
  throw new IndaboxError('IndaBox: '.($txt !== '' ? mb_substr($txt, 0, 200) : 'risposta vuota').' (HTTP '.$code.')');
 }
 foreach (['error', 'errore', 'msg_error'] as $k) if (isset($j[$k]) && is_scalar($j[$k])) throw new IndaboxError('IndaBox: '.mb_substr((string)$j[$k], 0, 200));
 if (isset($j['esito']) && in_array(strtoupper((string)$j['esito']), ['KO', 'ERROR'], true)) throw new IndaboxError('IndaBox: '.mb_substr((string)($j['messaggio'] ?? $j['message'] ?? $j['esito']), 0, 200));
 if ($code >= 400) throw new IndaboxError('IndaBox: errore HTTP '.$code);
 return $j;
}

/** Punto IndaBox → riga compatta della mappa: [id, nome, lat, lng, via, cap, città, descrizione, orari, tipo, 24h]. */
function indaboxCompact(array $p): ?array {
 $pid = $p['pointid'] ?? null;
 if (!is_scalar($pid) || !preg_match('/^[0-9A-Za-z]{1,20}$/D', (string)$pid)) return null;
 $lat = $p['lat'] ?? null; $lng = $p['lng'] ?? null;
 if (!is_numeric($lat) || !is_numeric($lng) || abs((float)$lat) > 90 || abs((float)$lng) > 180 || ((float)$lat == 0.0 && (float)$lng == 0.0)) return null;
 $street = tpsShipClean(trim(implode(' ', array_filter([(string)($p['toponimo'] ?? ''), (string)($p['indirizzo'] ?? ''), (string)($p['civico'] ?? '')], 'strlen'))), 120);
 $city = tpsShipClean((string)($p['comune'] ?? $p['localita'] ?? ''), 80);
 $prov = tpsShipClean((string)($p['provincia'] ?? ''), 4);
 $desc = tpsShipClean(trim(implode(' · ', array_filter([(string)($p['categoria'] ?? ''), (string)($p['orari'] ?? ''), (string)($p['presso_note'] ?? '')], fn($x) => trim($x) !== ''))), 200);
 return [INDABOX_PREFIX.$pid, tpsShipClean((string)($p['name'] ?? ''), 80) ?: 'IndaBox', round((float)$lat, 6), round((float)$lng, 6), $street,
  tpsShipClean((string)($p['cap'] ?? ''), 10), $city.($prov !== '' ? ' ('.$prov.')' : ''), $desc, null, 'I', 0];
}

function indaboxPointId(string $id): ?string {
 return str_starts_with($id, INDABOX_PREFIX) && preg_match('/^[0-9A-Za-z]{1,20}$/D', substr($id, strlen(INDABOX_PREFIX))) ? substr($id, strlen(INDABOX_PREFIX)) : null;
}

/** Ricorda i punti visti nelle ricerche: servono a verificare il punto scelto al checkout e a mostrarlo in Logistica. */
function indaboxRemember(string $dir, array $rows): void {
 if (!$rows) return;
 $f = indaboxDataDir($dir).'/known.json';
 $h = fopen($f, 'c+');
 if (!$h || !flock($h, LOCK_EX)) return;
 $known = json_decode((string)stream_get_contents($h), true);
 if (!is_array($known)) $known = [];
 $now = time();
 foreach ($rows as $r) $known[$r[0]] = ['r' => $r, 't' => $now];
 $known = array_filter($known, fn($k) => is_array($k) && ($k['t'] ?? 0) > $now - INDABOX_KNOWN_TTL);
 if (count($known) > INDABOX_KNOWN_MAX) { uasort($known, fn($a, $b) => $b['t'] <=> $a['t']); $known = array_slice($known, 0, INDABOX_KNOWN_MAX, true); }
 ftruncate($h, 0); rewind($h);
 fwrite($h, json_encode($known, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
 flock($h, LOCK_UN); fclose($h);
 @chmod($f, 0600);
}

/** Riga del punto già visto in una ricerca, o null. */
function indaboxKnownPoint(string $dir, string $id): ?array {
 $f = indaboxDataDir($dir).'/known.json';
 $known = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
 $k = is_array($known) ? ($known[$id] ?? null) : null;
 return is_array($k) && ($k['t'] ?? 0) > time() - INDABOX_KNOWN_TTL && is_array($k['r'] ?? null) ? $k['r'] : null;
}

/**
 * Punti IndaBox vicini a una posizione (getPointsLatLng), con cache di 24 ore per zona (circa 1 km) e raggio.
 * @return list<array> righe compatte
 */
function indaboxNear(string $dir, float $lat, float $lng, ?array $cred, ?array $settings = null): array {
 $settings ??= indaboxSettings($dir);
 if ($cred === null) throw new IndaboxError('Credenziali IndaBox non presenti');
 $key = indaboxDataDir($dir).'/near-'.hash('sha256', $settings['mode'].'|'.round($lat, 2).'|'.round($lng, 2).'|'.$settings['radius_km']).'.json';
 if (is_file($key) && filemtime($key) > time() - INDABOX_CACHE_TTL) {
  $c = json_decode((string)file_get_contents($key), true);
  if (is_array($c)) return $c;
 }
 $res = indaboxCall($cred, $settings, 'getPointsLatLng', ['lat' => (string)round($lat, 6), 'lng' => (string)round($lng, 6), 'radius' => (string)$settings['radius_km']]);
 $rows = [];
 foreach (array_is_list($res) ? $res : [] as $p) if (is_array($p) && ($r = indaboxCompact($p)) !== null) $rows[] = $r;
 @file_put_contents($key, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
 @chmod($key, 0600);
 indaboxRemember($dir, $rows);
 // Pulizia leggera della cache scaduta.
 if (random_int(1, 50) === 1) foreach (glob(indaboxDataDir($dir).'/near-*.json') ?: [] as $old) if (filemtime($old) < time() - INDABOX_CACHE_TTL) @unlink($old);
 return $rows;
}

/** Righe compatte → formato "nearest" della mappa, con la distanza. */
function indaboxNearestOut(array $rows, float $lat, float $lng, int $n): array {
 $out = [];
 foreach ($rows as $r) $out[] = ['id' => $r[0], 'name' => $r[1], 'lat' => $r[2], 'lng' => $r[3], 'street' => $r[4], 'zip' => $r[5], 'city' => $r[6],
  'desc' => $r[7], 'hours' => null, 'kind' => 'I', 'h24' => 0, 'km' => round(tpsShipKm($lat, $lng, $r[2], $r[3]), 2)];
 usort($out, fn($a, $b) => $a['km'] <=> $b['km']);
 return array_slice($out, 0, $n);
}

/** Numero di punti IndaBox in un comune (countPointsComune): usato da "Prova collegamento". */
function indaboxCountComune(array $cred, array $settings, string $comune): int {
 $r = indaboxCall($cred, $settings, 'countPointsComune', ['comune' => $comune]);
 return (int)($r[0]['count'] ?? 0);
}

// ---------------------------------------------------------------- segnalazioni (submitOrder)

function indaboxSchema(PDO $pdo): void {
 $pdo->exec("CREATE TABLE IF NOT EXISTS ".TPS_SHIP_T_INDABOX." (
  order_id CHAR(32) NOT NULL PRIMARY KEY,
  point_id VARCHAR(24) NOT NULL,
  mode VARCHAR(10) NOT NULL,
  status VARCHAR(12) NOT NULL,
  codice VARCHAR(32) NULL,
  pickup_state VARCHAR(20) NULL,
  value_cents INT UNSIGNED NOT NULL,
  error VARCHAR(255) NULL,
  created_by VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  INDEX(codice)
 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Riferimento dell'ordine per IndaBox (unico): sandbox e produzione separati, così le prove non bloccano l'ordine vero. */
function indaboxRef(string $orderId, string $mode): string {
 return ($mode === 'sandbox' ? 'UPK-TEST-' : 'UPK-').$orderId;
}

function indaboxRows(PDO $pdo, array $orderIds): array {
 if (!$orderIds) return [];
 $q = $pdo->prepare('SELECT * FROM '.TPS_SHIP_T_INDABOX.' WHERE order_id IN ('.implode(',', array_fill(0, count($orderIds), '?')).')');
 $q->execute(array_values($orderIds));
 $out = [];
 foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['order_id']] = $r;
 return $out;
}

/** Valida il modulo "Segnala a IndaBox" e prepara il messaggio per submitOrder. */
function indaboxSubmitMessage(array $settings, array $order, array $in): array {
 $err = [];
 if (($order['status'] ?? '') !== 'paid') $err['order'] = ['si segnalano solo ordini pagati'];
 $pid = indaboxPointId(indaboxOrderPoint((string)($order['locker'] ?? '')));
 if ($pid === null) $err['order'] = ['l\'ordine non ha un punto IndaBox'];
 $clean = fn($v, $max) => is_string($v) && mb_check_encoding($v, 'UTF-8') && !preg_match('/[\x00-\x1F\x7F<>]/u', $v) ? mb_substr(trim(preg_replace('/\s+/u', ' ', $v) ?? ''), 0, $max) : '';
 $first = $clean($in['first_name'] ?? '', 60); $last = $clean($in['last_name'] ?? '', 60);
 if ($first === '') $err['first_name'] = ['obbligatorio'];
 if ($last === '') $err['last_name'] = ['obbligatorio'];
 $email = trim((string)($in['email'] ?? ''));
 if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) $err['email'] = ['email non valida'];
 $mobile = preg_replace('/[\s().-]/', '', (string)($in['mobile'] ?? '')) ?? '';
 if ($mobile !== '' && !preg_match('/^\+?[0-9]{8,15}$/D', $mobile)) $err['mobile'] = ['cellulare non valido'];
 $value = is_string($in['value'] ?? null) ? str_replace(',', '.', trim($in['value'])) : '';
 if (!preg_match('/^[0-9]{1,5}(\.[0-9]{1,2})?$/D', $value) || (float)$value <= 0) $err['value'] = ['valore merce non valido'];
 elseif ((int)round((float)$value * 100) > INDABOX_MAX_VALUE_CENTS) $err['value'] = ['IndaBox accetta pacchi fino a 500 €'];
 if ($err) throw new IndaboxError('Dati della segnalazione non validi', $err);
 return ['ref' => indaboxRef((string)$order['id'], $settings['mode']), 'pointid' => $pid,
  'rcv' => ['first_name' => $first, 'last_name' => $last, 'email' => $email] + ($mobile !== '' ? ['mobile' => $mobile] : []),
  'value' => number_format((float)$value, 2, '.', '')];
}

/** Codice del punto dal riepilogo salvato nell'ordine ("CODICE | nome | indirizzo"). */
function indaboxOrderPoint(string $locker): string {
 return trim(explode(' | ', $locker, 2)[0]);
}

/**
 * Segnala a IndaBox la spedizione dell'ordine (una volta per ambiente). Da fare quando il pacco è partito verso il punto.
 * Ritorna la riga aggiornata; in errore la riga resta "failed" con il messaggio e si può riprovare.
 */
function indaboxSubmitOrder(PDO $pdo, array $cred, array $settings, array $order, array $in, string $user): array {
 $msg = indaboxSubmitMessage($settings, $order, $in);
 $q = $pdo->prepare('SELECT * FROM '.TPS_SHIP_T_INDABOX.' WHERE order_id=?');
 $q->execute([$order['id']]);
 $row = $q->fetch(PDO::FETCH_ASSOC);
 if ($row && $row['status'] === 'submitted' && $row['mode'] === $settings['mode']) throw new IndaboxError('Ordine già segnalato a IndaBox: codice '.$row['codice']);
 $cents = (int)round((float)$msg['value'] * 100);
 if ($row) {
  $pdo->prepare("UPDATE ".TPS_SHIP_T_INDABOX." SET point_id=?,mode=?,status='pending',codice=NULL,pickup_state=NULL,value_cents=?,error=NULL,created_by=?,updated_at=UTC_TIMESTAMP() WHERE order_id=?")
   ->execute([$msg['pointid'], $settings['mode'], $cents, mb_substr($user, 0, 64), $order['id']]);
 } else {
  try {
   $pdo->prepare("INSERT INTO ".TPS_SHIP_T_INDABOX." (order_id,point_id,mode,status,value_cents,created_by,created_at,updated_at) VALUES (?,?,?,'pending',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
    ->execute([$order['id'], $msg['pointid'], $settings['mode'], $cents, mb_substr($user, 0, 64)]);
  } catch (PDOException $e) {
   if (($e->errorInfo[1] ?? null) === 1062) throw new IndaboxError('Segnalazione già in corso, ricarica la pagina');
   throw $e;
  }
 }
 try {
  $r = indaboxCall($cred, $settings, 'submitOrder', $msg);
  $codice = $r['codice'] ?? null;
  if (!is_string($codice) || !preg_match('/^[A-Za-z0-9-]{2,32}$/D', $codice)) throw new IndaboxError('IndaBox: risposta senza codice di ritiro');
 } catch (IndaboxError $e) {
  $pdo->prepare("UPDATE ".TPS_SHIP_T_INDABOX." SET status='failed',error=?,updated_at=UTC_TIMESTAMP() WHERE order_id=?")->execute([mb_substr($e->getMessage(), 0, 255), $order['id']]);
  throw $e;
 }
 $pdo->prepare("UPDATE ".TPS_SHIP_T_INDABOX." SET status='submitted',codice=?,pickup_state='in attesa',error=NULL,updated_at=UTC_TIMESTAMP() WHERE order_id=?")->execute([$codice, $order['id']]);
 $q->execute([$order['id']]);
 return $q->fetch(PDO::FETCH_ASSOC);
}

/** Aggiorna lo stato dei ritiri segnalati (getShipmentStatusbyTid): "in attesa", "arrivata", "conclusa". */
function indaboxRefreshStatus(PDO $pdo, array $cred, array $settings, array $orderIds): int {
 $rows = array_filter(indaboxRows($pdo, $orderIds), fn($r) => $r['status'] === 'submitted' && $r['mode'] === $settings['mode']);
 if (!$rows) return 0;
 $refs = array_map(fn($id) => indaboxRef((string)$id, $settings['mode']), array_keys($rows));
 $res = indaboxCall($cred, $settings, 'getShipmentStatusbyTid', ['transaction_ids' => array_values($refs)]);
 $n = 0;
 $u = $pdo->prepare('UPDATE '.TPS_SHIP_T_INDABOX.' SET pickup_state=?,updated_at=UTC_TIMESTAMP() WHERE order_id=?');
 foreach (array_is_list($res) ? $res : [] as $s) {
  if (!is_array($s) || ($s['esiste'] ?? false) !== true || !is_string($s['ref'] ?? null) || !is_string($s['stato'] ?? null)) continue;
  $prefix = $settings['mode'] === 'sandbox' ? 'UPK-TEST-' : 'UPK-';
  if (!str_starts_with($s['ref'], $prefix)) continue;
  $oid = substr($s['ref'], strlen($prefix));
  if (!isset($rows[$oid])) continue;
  $u->execute([mb_substr($s['stato'], 0, 20), $oid]);
  $n++;
 }
 return $n;
}
