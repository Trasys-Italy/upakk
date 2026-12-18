<?php
declare(strict_types=1);
/**
 * uPakk — punti di ritiro InPost: negozi PUDO (InPost Point / PaczkoPunkt) ovunque; locker (Paczkomat)
 * solo nei paesi di PUDO_LOCKER_COUNTRIES, dove il locker è il canale preferito (Polonia).
 *
 * I dati scaricati vivono nella directory PRIVATA dell'ambiente (<home>/upakk-private/<env>/pudo/),
 * fuori dal webroot: il deploy di staging sostituisce il webroot a ogni rilascio e li cancellerebbe.
 *
 * Formato compatto per paese (pudo-XX.json):
 *   { "v":2, "cc":"PL", "updated":"…", "count":N, "p":[[id, nome, lat, lng, via, cap, città, descrizione, [lun..dom], tipo, h24], …] }
 *   ogni giorno è "09:00-13:00,15:00-19:00" oppure "" (chiuso o non indicato); tipo "P" negozio, "L" locker;
 *   h24 = 1 se aperto 24 ore su 24.
 */

require_once __DIR__.'/../site-config.php';

/** Fonti per paese. Solo i paesi presenti qui hanno dati; gli altri risultano "presto disponibili". */
function pudoSources(): array {
 return [
  // Elenchi pubblici InPost, senza token.
  'IT' => ['type' => 'public', 'url' => 'https://api-it-local-points.easypack24.net/v1/points'],
  'PL' => ['type' => 'public', 'url' => 'https://api-pl-points.easypack24.net/v1/points'],
  // InPost Global API (OAuth2 client credentials, scope api:points:read): attiva quando esiste
  // <dir privata>/inpost-global.json con client_id e secret.
  'ES' => ['type' => 'global'], 'BE' => ['type' => 'global'], 'NL' => ['type' => 'global'], 'LU' => ['type' => 'global'],
 ];
}

const PUDO_DATA_VERSION = 3; // 3: locker anche in Italia (il cron riscarica i file più vecchi)
const PUDO_LOCKER_COUNTRIES = ['PL', 'IT']; // Italia: locker aperti il 30/11/2026, con blocco estivo (locker-season.php)

const PUDO_GLOBAL_BASE = ['production' => 'https://api.inpost-group.com', 'stage' => 'https://stage-api.inpost-group.com'];

/** Credenziali Global API dalla directory privata, oppure null se non ancora configurate. */
function pudoGlobalCredentials(string $env): ?array {
 $f = webCorePrivateDir($env).'/inpost-global.json';
 if (!is_file($f) || is_link($f)) return null;
 @chmod($f, 0600);
 $c = json_decode((string)file_get_contents($f), true);
 if (!is_array($c) || !is_string($c['client_id'] ?? null) || !is_string($c['secret'] ?? null) || $c['client_id'] === '' || $c['secret'] === '') return null;
 $api = in_array($c['api'] ?? 'production', ['production', 'stage'], true) ? ($c['api'] ?? 'production') : 'production';
 $test = PHP_SAPI === 'cli' ? getenv('PUDO_TEST_GLOBAL_BASE') : false; // solo test locali (tests/pudo-sync.sh)
 $base = is_string($test) && str_starts_with($test, 'http://127.0.0.1:') ? $test : PUDO_GLOBAL_BASE[$api];
 return ['client_id' => $c['client_id'], 'secret' => $c['secret'], 'base' => $base];
}

/**
 * Converte un punto della Global API (location/v1/points) nel formato compatto.
 * Campi documentati: id (es. "ES_12345"), type ("APM" | "PUDO"), country, coordinates{latitude,longitude}.
 * Nomi, indirizzo e orari letti in modo tollerante: lo schema completo va confermato al primo download reale.
 */
function pudoGlobalCompact(array $it, string $cc): ?array {
 $types = array_map(fn($t) => strtoupper((string)$t), (array)($it['type'] ?? []));
 $kind = in_array('PUDO', $types, true) ? 'P' : (in_array('APM', $types, true) && in_array($cc, PUDO_LOCKER_COUNTRIES, true) ? 'L' : null);
 if ($kind === null) return null;                                          // locker solo dove ammessi
 if (isset($it['country']) && strtoupper((string)$it['country']) !== $cc) return null;
 $st = strtoupper((string)($it['status'] ?? ''));
 if ($st !== '' && in_array($st, ['NONOPERATING', 'NON_OPERATING', 'DISABLED', 'REMOVED', 'INACTIVE', 'CLOSED'], true)) return null;
 $lat = $it['coordinates']['latitude'] ?? null; $lng = $it['coordinates']['longitude'] ?? null; $id = $it['id'] ?? null;
 if (!is_string($id) || !preg_match('/^[A-Z0-9_-]{3,40}$/Di', $id) || !is_numeric($lat) || !is_numeric($lng) || ((float)$lat == 0.0 && (float)$lng == 0.0)) return null;
 $a = is_array($it['address'] ?? null) ? $it['address'] : [];
 $street = pudoClean(trim(($a['street'] ?? $a['line1'] ?? '').' '.($a['buildingNumber'] ?? $a['building_number'] ?? '')));
 $desc = pudoClean(is_string($it['description'] ?? null) ? $it['description'] : '');
 $name = pudoClean($it['displayName'] ?? $it['name'] ?? '') ?: ($desc ?: $id);
 return [$id, $name, round((float)$lat, 6), round((float)$lng, 6), $street, pudoClean($a['postalCode'] ?? $a['postCode'] ?? $a['post_code'] ?? '', 12),
  pudoClean($a['city'] ?? '', 80), $desc, pudoGlobalHours($it), $kind, !empty($it['location247']) ? 1 : 0];
}

/** Orari lun..dom da forme diverse: [{dayOfWeek|day, from|open|start, to|close|end}] oppure {monday:[...]}. */
function pudoGlobalHours(array $it): array {
 $src = $it['openingHours'] ?? $it['operatingHours'] ?? $it['opening_hours'] ?? null;
 $out = array_fill(0, 7, '');
 if (!is_array($src)) return $out;
 $dayIdx = fn($d) => array_search(strtolower(substr((string)$d, 0, 3)), ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], true);
 $hm = function ($v): ?string {
  if (is_int($v) || (is_string($v) && ctype_digit($v))) { $v = (int)$v; return sprintf('%02d:%02d', intdiv($v, 60) % 24, $v % 60); }
  return is_string($v) && preg_match('/^(\d{1,2}):(\d{2})/', $v, $m) ? sprintf('%02d:%s', (int)$m[1], $m[2]) : null;
 };
 $slots = [];
 foreach ($src as $k => $v) {
  if (is_string($k) && is_array($v) && ($i = $dayIdx($k)) !== false) { foreach ($v as $s) if (is_array($s)) $slots[] = [$i, $s]; }
  elseif (is_array($v) && ($i = $dayIdx($v['dayOfWeek'] ?? $v['day'] ?? '')) !== false) {
   if (isset($v['hours']) && is_array($v['hours'])) { foreach ($v['hours'] as $s) if (is_array($s)) $slots[] = [$i, $s]; } else $slots[] = [$i, $v];
  }
 }
 $parts = array_fill(0, 7, []);
 foreach ($slots as [$i, $s]) {
  $a = $hm($s['from'] ?? $s['open'] ?? $s['start'] ?? null); $b = $hm($s['to'] ?? $s['close'] ?? $s['end'] ?? null);
  if ($a && $b) $parts[$i][] = "$a-$b";
 }
 foreach ($parts as $i => $p) $out[$i] = implode(',', $p);
 return $out;
}

const PUDO_DAYS = ['monday','tuesday','wednesday','thursday','friday','saturday','sunday'];
const PUDO_INACTIVE = ['NonOperating', 'Disabled', 'Removed', 'Overloaded'];

/** Paesi di consegna del catalogo: stessa lista del checkout. */
function pudoCountries(): array {
 $cat = json_decode((string)file_get_contents(__DIR__.'/../commerce/catalog.json'), true);
 return array_values(array_filter((array)($cat['ship_to'] ?? []), fn($c) => is_string($c) && preg_match('/^[A-Z]{2}$/D', $c)));
}

function pudoDataDir(string $env): string {
 $dir = webCorePrivateDir($env).'/pudo';
 if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('pudo dir');
 return $dir;
}

/** "P" negozio, "L" locker (solo nei paesi ammessi), null se escluso. */
function pudoKind(array $it, string $cc): ?string {
 $types = array_map('strval', (array)($it['type'] ?? []));
 if (in_array('pop', $types, true)) return 'P';
 if (in_array('parcel_locker', $types, true)) return in_array($cc, PUDO_LOCKER_COUNTRIES, true) ? 'L' : null;
 return null; // tipo sconosciuto: escluso per prudenza
}

function pudoIsActive(array $it): bool { return !in_array((string)($it['status'] ?? ''), PUDO_INACTIVE, true); }

function pudoHours(array $it): array {
 $c = $it['operating_hours_extended']['customer'] ?? null;
 $out = [];
 foreach (PUDO_DAYS as $d) {
  $parts = [];
  foreach ((array)(is_array($c) ? ($c[$d] ?? []) : []) as $s) {
   if (is_array($s) && isset($s['start'], $s['end'])) $parts[] = sprintf('%02d:%02d-%02d:%02d', intdiv((int)$s['start'], 60) % 24, (int)$s['start'] % 60, intdiv((int)$s['end'], 60) % 24, (int)$s['end'] % 60);
  }
  $out[] = implode(',', $parts);
 }
 return $out;
}

function pudoClean(mixed $s, int $max = 160): string {
 $s = trim(preg_replace('/\s+/u', ' ', (string)$s) ?? '');
 $s = preg_replace('/[\x00-\x1F\x7F<>]/u', '', $s) ?? '';
 return mb_substr($s, 0, $max);
}

function pudoCompact(array $it, string $kind = 'P'): ?array {
 $lat = $it['location']['latitude'] ?? null; $lng = $it['location']['longitude'] ?? null; $id = $it['name'] ?? null;
 if (!is_string($id) || !preg_match('/^[A-Z0-9_-]{3,40}$/Di', $id) || !is_numeric($lat) || !is_numeric($lng)) return null;
 $ad = is_array($it['address_details'] ?? null) ? $it['address_details'] : [];
 $street = pudoClean(trim(($ad['street'] ?? '').' '.($ad['building_number'] ?? '')));
 if ($street === '') $street = pudoClean($it['address']['line1'] ?? '');
 $desc = pudoClean($it['location_description'] ?? '');
 return [$id, pudoClean($it['display_name'] ?? '') ?: ($desc ?: $id), round((float)$lat, 6), round((float)$lng, 6),
  $street, pudoClean($ad['post_code'] ?? '', 12), pudoClean($ad['city'] ?? '', 80), $desc, pudoHours($it), $kind, !empty($it['location_247']) ? 1 : 0];
}

/** Filtra e compatta una pagina di risultati InPost. */
function pudoFilterItems(array $items, string $cc): array {
 $out = [];
 foreach ($items as $it) if (is_array($it) && ($k = pudoKind($it, $cc)) && pudoIsActive($it) && ($p = pudoCompact($it, $k))) $out[$p[0]] = $p;
 return $out;
}

function pudoLoad(string $env, string $cc): ?array {
 if (!preg_match('/^[A-Z]{2}$/D', $cc)) return null;
 $f = pudoDataDir($env)."/pudo-$cc.json";
 if (!is_file($f)) return null;
 $d = json_decode((string)file_get_contents($f), true);
 return is_array($d) && is_array($d['p'] ?? null) ? $d : null;
}

function pudoHaversineKm(float $a1, float $o1, float $a2, float $o2): float {
 $h = sin(deg2rad($a2 - $a1) / 2) ** 2 + cos(deg2rad($a1)) * cos(deg2rad($a2)) * sin(deg2rad($o2 - $o1) / 2) ** 2;
 return 2 * 6371.0 * asin(min(1.0, sqrt($h)));
}

/** I punti più vicini a un'origine (il primo è il più vicino); $kind "P"/"L" filtra per tipo. */
function pudoNearest(array $points, float $lat, float $lng, int $n = 5, ?string $kind = null): array {
 $pick = function (float $box) use ($points, $lat, $lng, $kind): array {
  $r = [];
  foreach ($points as $p) {
   if ($kind !== null && ($p[9] ?? 'P') !== $kind) continue;
   if (abs($p[2] - $lat) > $box || abs($p[3] - $lng) > $box * 1.6) continue;
   $r[] = [$p, pudoHaversineKm($lat, $lng, $p[2], $p[3])];
  }
  return $r;
 };
 $c = $pick(1.5);
 if (count($c) < $n) $c = $pick(180.0);
 usort($c, fn($a, $b) => $a[1] <=> $b[1]);
 return array_map(fn($x) => ['id' => $x[0][0], 'name' => $x[0][1], 'lat' => $x[0][2], 'lng' => $x[0][3], 'street' => $x[0][4],
  'zip' => $x[0][5], 'city' => $x[0][6], 'desc' => $x[0][7], 'hours' => $x[0][8], 'kind' => $x[0][9] ?? 'P', 'h24' => $x[0][10] ?? 0,
  'km' => round($x[1], 2)], array_slice($c, 0, $n));
}

/** Geocodifica con Nominatim (OpenStreetMap): cache su file privato, al massimo 1 richiesta al secondo. */
function pudoGeocode(string $env, string $q, string $cc): ?array {
 $dir = pudoDataDir($env).'/geocode';
 if (!is_dir($dir)) @mkdir($dir, 0700, true);
 $key = $dir.'/'.hash('sha256', strtolower($cc.'|'.$q)).'.json';
 if (is_file($key) && filemtime($key) > time() - 90 * 86400) return json_decode((string)file_get_contents($key), true);
 $lock = fopen($dir.'/.lock', 'c');
 if ($lock && flock($lock, LOCK_EX)) { $last = (float)stream_get_contents($lock); $wait = 1.05 - (microtime(true) - $last); if ($wait > 0) usleep((int)($wait * 1e6)); }
 $ch = curl_init('https://nominatim.openstreetmap.org/search?'.http_build_query(['q' => $q, 'countrycodes' => strtolower($cc), 'format' => 'jsonv2', 'limit' => 1]));
 curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_USERAGENT => 'uPakk/1.0 (https://upakk.com)']);
 $body = curl_exec($ch); curl_close($ch);
 if ($lock) { ftruncate($lock, 0); rewind($lock); fwrite($lock, (string)microtime(true)); flock($lock, LOCK_UN); fclose($lock); }
 $j = is_string($body) ? json_decode($body, true) : null;
 if (!is_array($j) || !isset($j[0]['lat'], $j[0]['lon'])) return null;
 $res = ['lat' => (float)$j[0]['lat'], 'lng' => (float)$j[0]['lon']];
 @file_put_contents($key, json_encode($res));
 return $res;
}

require_once __DIR__.'/locker-season.php';
