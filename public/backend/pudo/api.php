<?php
declare(strict_types=1);
/**
 * uPakk — API pubblica dei punti di ritiro InPost (solo PUDO).
 *
 *   GET ?action=points&cc=PL                     tutti i PUDO del paese (per la mappa)
 *   GET ?action=nearest&cc=PL&q=indirizzo&n=5    i più vicini a un indirizzo o CAP (&kind=P negozi, &kind=L locker)
 *   GET ?action=nearest&cc=PL&lat=..&lng=..&n=5  i più vicini a una posizione
 *
 * Usata dalla pagina "Punti di ritiro" e dal checkout: stessa ricerca, stessi criteri.
 * Punti di un partner forniti da un plugin (servizio "pickup.points", oggi IndaBox dal plugin tps-shipping): "nearest" li aggiunge
 * con tipo "I" (&kind=I solo partner, &kind=P negozi InPost + partner, &kind=L niente partner); "partner" = disponibili nel paese.
 */
ini_set('display_errors', '0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
require __DIR__.'/pudo-core.php';
require __DIR__.'/../plugin-public.php';

$env = webCoreRequireEnvironment();

function pudoOut(int $code, array $body, string $cache = 'no-store'): never {
 http_response_code($code);
 header('Content-Type: application/json; charset=utf-8');
 header('Cache-Control: '.$cache);
 echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
 exit;
}

/** Punti partner (plugin "pickup.points") disponibili nel paese; false se il plugin è spento o assente. */
function pudoPartnerActive(string $env, string $cc): bool {
 $svc = twcPickupService($env);
 try { return $svc !== null && (bool)($svc['active'])($cc); } catch (Throwable) { return false; }
}

try {
 if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') pudoOut(405, ['error' => 'method']);
 $action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
 $cc = is_string($_GET['cc'] ?? null) ? strtoupper($_GET['cc']) : '';
 if (!in_array($cc, pudoCountries(), true)) pudoOut(400, ['error' => 'country']);
 $doc = pudoLoad($env, $cc);
 if ($doc === null) pudoOut(404, ['error' => 'no_data', 'cc' => $cc]);
 // Blocco stagionale: con il blocco attivo i locker del paese non si vedono né si possono scegliere.
 $blocked = pudoLockersBlocked(pudoSeasonLoad($env), $cc);
 $doc['p'] = pudoSeasonFilter($doc['p'], $blocked);
 $seasonal = isset(PUDO_SEASON_DEFAULTS[$cc]);

 if ($action === 'points') {
  $etag = '"'.substr(hash('sha256', (string)($doc['updated'] ?? '').($blocked ? '|L-off' : '')), 0, 16).'"';
  header('ETag: '.$etag);
  if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
  if (str_contains((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') && function_exists('ob_gzhandler')) ob_start('ob_gzhandler');
  pudoOut(200, ['cc' => $cc, 'updated' => $doc['updated'] ?? null, 'count' => count($doc['p']), 'lockers_blocked' => $blocked, 'partner' => pudoPartnerActive($env, $cc), 'p' => $doc['p']], $seasonal ? 'public, max-age=600' : 'public, max-age=3600');
 }

 if ($action === 'nearest') {
  $n = max(1, min(10, (int)($_GET['n'] ?? 5)));
  $lat = $_GET['lat'] ?? null; $lng = $_GET['lng'] ?? null;
  if (is_string($lat) && is_string($lng) && is_numeric($lat) && is_numeric($lng) && abs((float)$lat) <= 90 && abs((float)$lng) <= 180) {
   $o = ['lat' => (float)$lat, 'lng' => (float)$lng];
  } else {
   $q = is_string($_GET['q'] ?? null) ? pudoClean($_GET['q'], 200) : '';
   if (mb_strlen($q) < 2) pudoOut(400, ['error' => 'query']);
   $o = pudoGeocode($env, $q, $cc);
   if ($o === null) pudoOut(404, ['error' => 'not_found']);
  }
  $kind = in_array($_GET['kind'] ?? '', ['P', 'L', 'I'], true) ? $_GET['kind'] : null;
  // Punti partner (plugin): negozi anche loro, quindi compaiono con "Tutti", "Negozi" e il filtro del partner.
  $ibx = [];
  $partner = pudoPartnerActive($env, $cc);
  if ($kind !== 'L' && $partner) {
   try { $ibx = array_values(array_filter((array)(twcPickupService($env)['near'])($cc, $o['lat'], $o['lng'], $n), fn($p) => is_array($p) && ($p['kind'] ?? '') === 'I' && is_string($p['id'] ?? null) && is_numeric($p['km'] ?? null))); }
   catch (Throwable $e) { error_log('uPakk punti partner: '.get_class($e).' '.preg_replace('/[^A-Za-z0-9 _.:-]/', '', substr($e->getMessage(), 0, 120))); }
  }
  $points = $kind === 'I' ? [] : pudoNearest($doc['p'], $o['lat'], $o['lng'], $n, $kind);
  if ($ibx) { $points = array_merge($points, $ibx); usort($points, fn($a, $b) => $a['km'] <=> $b['km']); $points = array_slice($points, 0, $n); }
  pudoOut(200, ['origin' => $o, 'updated' => $doc['updated'] ?? null, 'partner' => $partner, 'points' => $points]);
 }
 pudoOut(400, ['error' => 'action']);
} catch (Throwable $e) {
 error_log('uPakk pudo: '.get_class($e));
 pudoOut(500, ['error' => 'server']);
}
