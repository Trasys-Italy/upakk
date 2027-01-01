<?php
declare(strict_types=1);
/**
 * TPS Shipping — spedizioni InPost con la Global API (Shipping v2, Account v1).
 *
 * $dir = cartella dati del plugin (privata). Credenziali: inpost-global.json della cartella privata del Core
 * (client_id, secret, api), scritte dal deploy di staging dai secret GitHub INPOST_GLOBAL_ID / INPOST_GLOBAL_KEY e lette con
 * la capacità "credentials.read" (inpostCredentials()). Mai nel repository.
 * Impostazioni (mittente, partenza, paesi, permessi, codice obbligatorio): <dati plugin>/inpost/settings.json (0600).
 * Etichette PDF: <dati plugin>/inpost/labels/<tracking>.pdf (0600).
 *
 * L'account InPost è solo di produzione: ogni spedizione creata è reale e fatturata. La creazione è sempre manuale dalla
 * dashboard Logistica e, finché "Codice Authenticator obbligatorio" è acceso, chiede password + codice (riconferma del Core).
 */
require_once __DIR__.'/site.php';

/** Permessi InPost: chiave della dashboard => scope OAuth (nomi del Merchant Portal). */
/** Tabella delle spedizioni del plugin (= $tps->table('inpost')). */
const TPS_SHIP_T_INPOST = 'twc_p_tps_shipping_inpost';

/** Basi della Global API (pudo-core del Core usa le stesse per i punti). */
const INPOST_BASE = ['production' => 'https://api.inpost-group.com', 'stage' => 'https://stage-api.inpost-group.com'];

/**
 * Credenziali dal file del deploy (array letto con $tps->credentials('inpost-global')), con la base dell'API.
 * In test (CLI) la base si sostituisce con INPOST_TEST_BASE (solo http://127.0.0.1:...).
 */
function inpostCredentials(?array $c): ?array {
 if (!is_array($c) || !is_string($c['client_id'] ?? null) || !is_string($c['secret'] ?? null) || $c['client_id'] === '' || $c['secret'] === '') return null;
 $api = in_array($c['api'] ?? 'production', ['production', 'stage'], true) ? ($c['api'] ?? 'production') : 'production';
 $test = PHP_SAPI === 'cli' ? getenv('INPOST_TEST_BASE') : false;
 return ['client_id' => $c['client_id'], 'secret' => $c['secret'], 'base' => is_string($test) && str_starts_with($test, 'http://127.0.0.1:') ? $test : INPOST_BASE[$api]];
}

const INPOST_SCOPES = [
 'points' => ['api:points:read', 'Punti (lettura)'],
 'shipments_write' => ['api:shipments:write', 'Spedizioni (creazione ed etichette)'],
 'shipments_read' => ['api:shipments:read', 'Spedizioni (lettura)'],
 'tracking' => ['api:tracking:read', 'Tracciamento pacchi'],
 'organization' => ['api:account:organization:read', 'Organizzazioni (lettura)'],
 'returns_read' => ['api:returns:read', 'Resi (lettura)'],
 'returns_write' => ['api:returns:write', 'Resi (creazione)'],
 'pickups_read' => ['api:one-time-pickups:read', 'Ritiro pacchi (lettura)'],
 'pickups_write' => ['api:one-time-pickups:write', 'Ritiro pacchi (prenotazione)'],
];
const INPOST_SCOPES_DEFAULT = ['points', 'shipments_write', 'shipments_read', 'tracking', 'organization'];
/** Paesi di destinazione gestibili. PL si accende solo quando InPost conferma la tratta IT→PL sul contratto. */
const INPOST_DESTINATIONS = ['IT', 'PL'];
const INPOST_PHONE_PREFIX = ['IT' => '39', 'PL' => '48'];
/** Taglie InPost (A/B/C) in cm, imballo compreso. Verso l'estero il vano C è alto 39 cm. */
const INPOST_SIZES = ['S' => [64, 38, 8], 'M' => [64, 38, 19], 'L' => [64, 38, 41]];
const INPOST_PACK_SIZE = ['regular' => 'S', 'medium' => 'M', 'XL' => 'L'];

final class InpostError extends RuntimeException {
 /** @param array<string,string[]> $fields */
 public function __construct(string $message, public readonly array $fields = [], public readonly int $http = 0) { parent::__construct($message); }
}

function inpostShipDir(string $dir): string {
 $d = $dir.'/inpost';
 if (!is_dir($d)) { mkdir($d, 0700, true); }
 @chmod($d, 0700);
 return $d;
}

function inpostShipDefaults(): array {
 return ['require_totp' => true, 'origin' => 'PUDO', 'destinations' => ['IT'], 'scopes' => INPOST_SCOPES_DEFAULT, 'organization_id' => '',
  'sender' => ['company' => '', 'first_name' => '', 'last_name' => '', 'email' => '', 'phone' => ''], 'changed_at' => null, 'changed_by' => null];
}

/** Impostazioni lette in modo tollerante: i valori non validi tornano ai default. */
function inpostShipSettings(string $dir): array {
 $d = inpostShipDefaults();
 $f = inpostShipDir($dir).'/settings.json';
 $j = is_file($f) && !is_link($f) ? json_decode((string)file_get_contents($f), true) : null;
 if (!is_array($j)) return $d;
 if (is_bool($j['require_totp'] ?? null)) $d['require_totp'] = $j['require_totp'];
 if (in_array($j['origin'] ?? null, ['PUDO', 'HUB'], true)) $d['origin'] = $j['origin'];
 if (is_array($j['destinations'] ?? null)) $d['destinations'] = array_values(array_intersect(INPOST_DESTINATIONS, $j['destinations']));
 if (is_array($j['scopes'] ?? null)) $d['scopes'] = array_values(array_intersect(array_keys(INPOST_SCOPES), $j['scopes']));
 if (is_string($j['organization_id'] ?? null) && preg_match('/^[A-Za-z0-9-]{1,255}$/D', $j['organization_id'])) $d['organization_id'] = $j['organization_id'];
 foreach (array_keys($d['sender']) as $k) if (is_string($j['sender'][$k] ?? null)) $d['sender'][$k] = $j['sender'][$k];
 foreach (['changed_at', 'changed_by'] as $k) if (is_string($j[$k] ?? null)) $d[$k] = $j[$k];
 return $d;
}

function inpostShipWriteSettings(string $dir, array $s): void {
 $f = inpostShipDir($dir).'/settings.json';
 $tmp = $f.'.tmp';
 file_put_contents($tmp, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
 chmod($tmp, 0600);
 rename($tmp, $f);
}

/** Telefono in E.164. Senza prefisso internazionale si usa quello del paese indicato. null se non valido. */
function inpostPhone(mixed $phone, string $cc): ?string {
 if (!is_string($phone)) return null;
 $p = preg_replace('/[\s().-]/', '', trim($phone)) ?? '';
 if (str_starts_with($p, '00')) $p = '+'.substr($p, 2);
 if (!str_starts_with($p, '+')) {
  $pre = INPOST_PHONE_PREFIX[$cc] ?? null;
  if ($pre === null) return null;
  $p = str_starts_with($p, $pre) && strlen($p) > 10 ? '+'.$p : '+'.$pre.$p;
 }
 return preg_match('/^\+[1-9][0-9]{7,14}$/D', $p) ? $p : null;
}

function inpostCleanName(mixed $s, int $max = 80): string {
 if (!is_string($s) || !mb_check_encoding($s, 'UTF-8')) return '';
 $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
 return preg_match('/[\x00-\x1F\x7F<>]/u', $s) ? '' : mb_substr($s, 0, $max);
}

/** Salva le impostazioni dalla dashboard. Lancia InpostError con i campi sbagliati. */
function inpostShipSaveSettings(string $dir, array $in, string $user): array {
 $s = inpostShipSettings($dir);
 $err = [];
 $sender = [];
 foreach (['company' => 80, 'first_name' => 60, 'last_name' => 60] as $k => $max) $sender[$k] = inpostCleanName($in['sender_'.$k] ?? '', $max);
 if ($sender['first_name'] === '') $err['sender_first_name'] = ['obbligatorio'];
 if ($sender['last_name'] === '') $err['sender_last_name'] = ['obbligatorio'];
 $email = trim((string)($in['sender_email'] ?? ''));
 if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) $err['sender_email'] = ['email non valida'];
 $phone = inpostPhone($in['sender_phone'] ?? '', 'IT');
 if ($phone === null) $err['sender_phone'] = ['cellulare non valido'];
 $origin = $in['origin'] ?? '';
 if (!in_array($origin, ['PUDO', 'HUB'], true)) $err['origin'] = ['valore non valido'];
 $dest = array_values(array_intersect(INPOST_DESTINATIONS, (array)($in['destinations'] ?? [])));
 $scopes = array_values(array_intersect(array_keys(INPOST_SCOPES), (array)($in['scopes'] ?? [])));
 $org = trim((string)($in['organization_id'] ?? ''));
 if ($org !== '' && !preg_match('/^[A-Za-z0-9-]{1,255}$/D', $org)) $err['organization_id'] = ['ID non valido'];
 if ($err) throw new InpostError('Impostazioni non valide', $err);
 $sender['email'] = $email; $sender['phone'] = $phone;
 $s = array_merge($s, ['sender' => $sender, 'origin' => $origin, 'destinations' => $dest, 'scopes' => $scopes, 'organization_id' => $org,
  'require_totp' => ($in['require_totp'] ?? '') === '1', 'changed_at' => gmdate('Y-m-d H:i:s'), 'changed_by' => mb_substr($user, 0, 64)]);
 inpostShipWriteSettings($dir, $s);
 return $s;
}

/** Cosa manca per poter creare spedizioni (vuoto = pronto). */
function inpostShipMissing(array $s, ?array $cred): array {
 $m = [];
 if ($cred === null) $m[] = 'credenziali InPost sul server (secret INPOST_GLOBAL_ID / INPOST_GLOBAL_KEY)';
 if ($s['sender']['first_name'] === '' || $s['sender']['email'] === '' || $s['sender']['phone'] === '') $m[] = 'dati del mittente';
 if ($s['organization_id'] === '') $m[] = 'ID organizzazione (pulsante "Prova collegamento")';
 if (!in_array('shipments_write', $s['scopes'], true)) $m[] = 'permesso "Spedizioni (creazione ed etichette)"';
 if (!$s['destinations']) $m[] = 'almeno un paese di destinazione';
 return $m;
}

// ---------------------------------------------------------------- HTTP e token

/** @return array{0:int,1:string,2:string} codice, corpo, content-type */
function inpostHttp(string $method, string $url, array $headers = [], ?string $body = null): array {
 $ch = curl_init($url);
 $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_HTTPHEADER => $headers,
  CURLOPT_USERAGENT => tpsShipUserAgent('shipping')];
 if ($method === 'POST') { $opt[CURLOPT_POST] = true; $opt[CURLOPT_POSTFIELDS] = (string)$body; }
 curl_setopt_array($ch, $opt);
 $res = curl_exec($ch);
 $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
 $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
 curl_close($ch);
 if (!is_string($res)) throw new InpostError('InPost non raggiungibile');
 return [$code, $res, $type];
}

/** Token OAuth client credentials per gli scope chiesti, solo se accesi in dashboard. Cache in memoria per scope. */
function inpostToken(array $cred, array $settings, array $need): string {
 static $cache = [];
 foreach ($need as $k) if (!in_array($k, $settings['scopes'], true)) throw new InpostError('Permesso InPost spento in dashboard: '.INPOST_SCOPES[$k][1]);
 $scope = implode(' ', array_map(fn($k) => INPOST_SCOPES[$k][0], $need));
 $ck = $cred['base'].'|'.$cred['client_id'].'|'.$scope;
 if (isset($cache[$ck]) && $cache[$ck][1] > time() + 30) return $cache[$ck][0];
 [$code, $body] = inpostHttp('POST', $cred['base'].'/oauth2/token',
  ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json', 'Authorization: Basic '.base64_encode($cred['client_id'].':'.$cred['secret'])],
  http_build_query(['grant_type' => 'client_credentials', 'scope' => $scope]));
 $j = json_decode($body, true);
 if ($code !== 200 || !is_string($j['access_token'] ?? null)) {
  $why = is_array($j) ? (string)($j['error_description'] ?? $j['error'] ?? '') : '';
  throw new InpostError('Token InPost non ottenuto (HTTP '.$code.($why !== '' ? ', '.mb_substr($why, 0, 120) : '').'): controlla credenziali e scope abilitati sul Merchant Portal', [], $code);
 }
 $cache[$ck] = [$j['access_token'], time() + max(60, (int)($j['expires_in'] ?? 300))];
 return $j['access_token'];
}

/** Errore leggibile da una risposta ProblemDetail di InPost. */
function inpostProblem(int $code, string $body): InpostError {
 $j = json_decode($body, true);
 $fields = [];
 if (is_array($j['errors'] ?? null)) foreach ($j['errors'] as $k => $v) $fields[mb_substr((string)$k, 0, 120)] = array_map(fn($x) => mb_substr((string)$x, 0, 120), (array)$v);
 $title = is_array($j) ? (string)($j['detail'] ?? $j['title'] ?? '') : '';
 $msg = match (true) {
  $code === 401 => 'InPost: token non valido o scaduto',
  $code === 403 => 'InPost: permesso negato (scope non abilitato sul Merchant Portal?)',
  $code === 400 => 'InPost: dati della spedizione non validi',
  $code >= 500 => 'InPost: errore interno, riprova più tardi',
  default => 'InPost: risposta inattesa',
 };
 return new InpostError($msg.' (HTTP '.$code.')'.($title !== '' ? ' — '.mb_substr($title, 0, 200) : ''), $fields, $code);
}

/** Organizzazioni dell'account (Account API). */
function inpostOrganizations(array $cred, array $settings): array {
 $t = inpostToken($cred, $settings, ['organization']);
 [$code, $body] = inpostHttp('GET', $cred['base'].'/account/v1/organizations', ['Authorization: Bearer '.$t, 'Accept: application/json']);
 if ($code !== 200) throw inpostProblem($code, $body);
 $out = [];
 foreach ((array)json_decode($body, true) as $o) {
  if (is_array($o) && is_string($o['id'] ?? null)) $out[] = ['id' => $o['id'], 'name' => (string)($o['name'] ?? ''), 'type' => (string)($o['type'] ?? ''), 'status' => (string)($o['status'] ?? ''), 'region' => (string)($o['operationalRegion'] ?? '')];
 }
 return $out;
}

// ---------------------------------------------------------------- spedizioni

/** Codice del punto per la Shipping API: senza il prefisso paese della Location API ("IT_ABC123" → "ABC123"). */
function inpostPointId(string $id, string $cc): string {
 return str_starts_with($id, $cc.'_') ? substr($id, strlen($cc) + 1) : $id;
}

/** ID anti-doppione stabile per ordine + pacco: un nuovo tentativo non crea una seconda etichetta. */
function inpostDedupId(string $orderId, int $parcel): string {
 $h = hash('sha256', tpsShipSite()['slug'].'-ship|'.$orderId.'|'.$parcel);
 return sprintf('%s-%s-4%s-%s%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), dechex(8 | (hexdec($h[16]) & 3)), substr($h, 17, 3), substr($h, 20, 12));
}

/**
 * Valida il modulo "Crea spedizione" e prepara il corpo per POST /shipping/v2/.../shipments.
 * $order: riga di commerceOrderList (dati già decifrati). Lancia InpostError con i campi sbagliati.
 */
function inpostShipmentPayload(array $settings, array $order, array $in): array {
 $err = [];
 $cc = (string)$order['country'];
 if (!in_array($cc, $settings['destinations'], true)) $err['country'] = ['paese di destinazione non abilitato nelle impostazioni InPost'];
 if (($order['status'] ?? '') !== 'paid') $err['order'] = ['si spediscono solo ordini pagati'];
 $first = inpostCleanName($in['first_name'] ?? '', 60); $last = inpostCleanName($in['last_name'] ?? '', 60);
 if ($first === '') $err['first_name'] = ['obbligatorio'];
 if ($last === '') $err['last_name'] = ['obbligatorio'];
 $email = trim((string)($in['email'] ?? ''));
 if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) $err['email'] = ['email non valida'];
 $phone = inpostPhone($in['phone'] ?? '', $cc);
 if ($phone === null) $err['phone'] = ['cellulare non valido'];
 $point = trim((string)($in['point_id'] ?? ''));
 if (!preg_match('/^[A-Za-z0-9_-]{3,40}$/D', $point)) $err['point_id'] = ['codice punto non valido'];
 $size = $in['size'] ?? '';
 if (!isset(INPOST_SIZES[$size])) $err['size'] = ['taglia non valida'];
 $kg = is_string($in['weight_kg'] ?? null) ? str_replace(',', '.', trim($in['weight_kg'])) : '';
 if (!is_numeric($kg) || (float)$kg < 0.1 || (float)$kg > 25) $err['weight_kg'] = ['peso tra 0,1 e 25 kg'];
 if ($err) throw new InpostError('Dati della spedizione non validi', $err);
 [$l, $w, $h] = INPOST_SIZES[$size];
 if ($size === 'L' && $cc !== 'IT') $h = 39;
 $snd = $settings['sender'];
 $sender = ['firstName' => $snd['first_name'], 'lastName' => $snd['last_name'], 'email' => $snd['email'], 'phone' => $snd['phone']] + ($snd['company'] !== '' ? ['companyName' => $snd['company']] : []);
 return [
  'sender' => $sender,
  'recipient' => ['firstName' => $first, 'lastName' => $last, 'email' => $email, 'phone' => $phone],
  'origin' => ['countryCode' => 'IT', 'shippingMethod' => $settings['origin']],
  'destination' => ['countryCode' => $cc, 'pointId' => inpostPointId($point, $cc)],
  'parcels' => [['type' => 'STANDARD', 'dimensions' => ['length' => $l, 'width' => $w, 'height' => $h, 'unit' => 'CM'], 'weight' => ['amount' => round((float)$kg, 3), 'unit' => 'KG']]],
  'references' => ['custom' => ['ordine' => (string)$order['id']]],
 ];
}

/** Crea la spedizione. Ritorna il numero di tracking. */
function inpostCreateShipment(array $cred, array $settings, array $payload, string $dedup): string {
 $t = inpostToken($cred, $settings, ['shipments_write']);
 [$code, $body] = inpostHttp('POST', $cred['base'].'/shipping/v2/organizations/'.rawurlencode($settings['organization_id']).'/shipments',
  ['Authorization: Bearer '.$t, 'Content-Type: application/json', 'Accept: application/json', 'X-Deduplication-Id: '.$dedup], json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
 if ($code !== 200 && $code !== 201) throw inpostProblem($code, $body);
 $j = json_decode($body, true);
 $tn = $j['trackingNumber'] ?? null;
 if (!is_string($tn) || !preg_match('/^[A-Za-z0-9-]{4,64}$/D', $tn)) throw new InpostError('InPost: risposta senza numero di tracking');
 return $tn;
}

/** Scarica l'etichetta PDF A4 (accetta sia il PDF grezzo sia il JSON con base64). */
function inpostLabel(array $cred, array $settings, string $tracking): string {
 $t = inpostToken($cred, $settings, ['shipments_write']);
 [$code, $body, $type] = inpostHttp('GET', $cred['base'].'/shipping/v2/organizations/'.rawurlencode($settings['organization_id']).'/shipments/'.rawurlencode($tracking).'/label',
  ['Authorization: Bearer '.$t, 'Accept: application/pdf;format=A4']);
 if ($code !== 200) throw inpostProblem($code, $body);
 if (!str_starts_with($body, '%PDF')) {
  $j = json_decode($body, true);
  $b64 = is_array($j) ? ($j['label']['content'] ?? $j['label'] ?? null) : null;
  $pdf = is_string($b64) ? base64_decode($b64, true) : false;
  if (!is_string($pdf) || !str_starts_with($pdf, '%PDF')) throw new InpostError('InPost: etichetta non in formato PDF ('.mb_substr($type, 0, 60).')');
  $body = $pdf;
 }
 return $body;
}

function inpostLabelFile(string $dir, string $tracking): string {
 if (!preg_match('/^[A-Za-z0-9-]{4,64}$/D', $tracking)) throw new InvalidArgumentException('tracking');
 $d = inpostShipDir($dir).'/labels';
 if (!is_dir($d)) mkdir($d, 0700, true);
 return "$d/$tracking.pdf";
}

function inpostSaveLabel(string $dir, string $tracking, string $pdf): void {
 $f = inpostLabelFile($dir, $tracking);
 file_put_contents($f.'.tmp', $pdf);
 chmod($f.'.tmp', 0600);
 rename($f.'.tmp', $f);
}

// ---------------------------------------------------------------- database

function inpostShipSchema(PDO $pdo): void {
 $pdo->exec("CREATE TABLE IF NOT EXISTS ".TPS_SHIP_T_INPOST." (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id CHAR(32) NOT NULL,
  parcel_no TINYINT UNSIGNED NOT NULL,
  dedup_id CHAR(36) NOT NULL,
  status VARCHAR(12) NOT NULL,
  tracking_number VARCHAR(64) NULL,
  country CHAR(2) NOT NULL,
  point_id VARCHAR(40) NOT NULL,
  size CHAR(1) NOT NULL,
  weight_g INT UNSIGNED NOT NULL,
  error VARCHAR(255) NULL,
  created_by VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uniq_parcel (order_id, parcel_no),
  INDEX(order_id), INDEX(tracking_number)
 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Spedizioni per ordine: [order_id => [parcel_no => riga]]. */
function inpostShipmentsByOrder(PDO $pdo, array $orderIds): array {
 if (!$orderIds) return [];
 $in = implode(',', array_fill(0, count($orderIds), '?'));
 $q = $pdo->prepare("SELECT * FROM ".TPS_SHIP_T_INPOST." WHERE order_id IN ($in) ORDER BY order_id, parcel_no");
 $q->execute(array_values($orderIds));
 $out = [];
 foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['order_id']][(int)$r['parcel_no']] = $r;
 return $out;
}

/**
 * Crea la spedizione di un pacco dell'ordine, una sola volta. Riprova con lo stesso ID anti-doppione se il tentativo
 * precedente è fallito o è rimasto in sospeso. Ritorna la riga aggiornata; lancia InpostError (registrato nella riga).
 */
function inpostShipOrderParcel(PDO $pdo, string $dir, array $cred, array $settings, array $order, int $parcel, array $in, string $user): array {
 if ($parcel < 1 || $parcel > 2) throw new InpostError('Numero pacco non valido', ['parcel_no' => ['1 o 2']]);
 $payload = inpostShipmentPayload($settings, $order, $in);
 $dedup = inpostDedupId((string)$order['id'], $parcel);
 $q = $pdo->prepare('SELECT * FROM '.TPS_SHIP_T_INPOST.' WHERE order_id=? AND parcel_no=?');
 $q->execute([$order['id'], $parcel]);
 $row = $q->fetch(PDO::FETCH_ASSOC);
 if ($row && $row['status'] === 'created') throw new InpostError('Spedizione già creata per questo pacco: tracking '.$row['tracking_number']);
 $vals = [$payload['destination']['countryCode'], $payload['destination']['pointId'], (string)$in['size'], (int)round((float)str_replace(',', '.', (string)$in['weight_kg']) * 1000), mb_substr($user, 0, 64)];
 if ($row) {
  $u = $pdo->prepare("UPDATE ".TPS_SHIP_T_INPOST." SET status='pending',error=NULL,country=?,point_id=?,size=?,weight_g=?,created_by=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND status<>'created'");
  $u->execute([...$vals, $row['id']]);
  if ($u->rowCount() !== 1) throw new InpostError('Spedizione modificata da un\'altra operazione, ricarica la pagina');
 } else {
  try {
   $pdo->prepare("INSERT INTO ".TPS_SHIP_T_INPOST." (order_id,parcel_no,dedup_id,status,country,point_id,size,weight_g,created_by,created_at,updated_at) VALUES (?,?,?,'pending',?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
    ->execute([$order['id'], $parcel, $dedup, ...$vals]);
  } catch (PDOException $e) {
   if (($e->errorInfo[1] ?? null) === 1062) throw new InpostError('Spedizione già in corso per questo pacco, ricarica la pagina');
   throw $e;
  }
 }
 try {
  $tracking = inpostCreateShipment($cred, $settings, $payload, $dedup);
 } catch (InpostError $e) {
  $pdo->prepare("UPDATE ".TPS_SHIP_T_INPOST." SET status='failed',error=?,updated_at=UTC_TIMESTAMP() WHERE order_id=? AND parcel_no=?")->execute([mb_substr($e->getMessage(), 0, 255), $order['id'], $parcel]);
  throw $e;
 }
 $pdo->prepare("UPDATE ".TPS_SHIP_T_INPOST." SET status='created',tracking_number=?,error=NULL,updated_at=UTC_TIMESTAMP() WHERE order_id=? AND parcel_no=?")->execute([$tracking, $order['id'], $parcel]);
 // L'etichetta si scarica subito; se non riesce resta il pulsante "Etichetta PDF" per riprovare.
 try { inpostSaveLabel($dir, $tracking, inpostLabel($cred, $settings, $tracking)); } catch (Throwable) {}
 $q->execute([$order['id'], $parcel]);
 return $q->fetch(PDO::FETCH_ASSOC);
}
