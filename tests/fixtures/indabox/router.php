<?php
// Finto server IndaBox per i test (php -S). Merchant "M1", apikey "K1". Registra le chiamate in $INDABOX_FAKE_DIR/log.jsonl.
declare(strict_types=1);
$dir = getenv('INDABOX_FAKE_DIR') ?: sys_get_temp_dir();
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$out = function ($data) { header('Content-Type: application/json'); echo is_string($data) ? json_encode($data) : json_encode($data); exit; };
if (!preg_match('#^/(sandbox|production)/([A-Za-z]+)\.php$#', $path, $m) || $_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(404); exit; }
[$all, $mode, $script] = $m;
$mid = $_POST['id_merchant'] ?? ''; $msg = $_POST['msg'] ?? ''; $tok = $_POST['token'] ?? '';
file_put_contents("$dir/log.jsonl", json_encode(['mode' => $mode, 'script' => $script, 'msg' => $msg, 'mid' => $mid])."\n", FILE_APPEND);
if ($mid !== 'M1' || !hash_equals(hash_hmac('sha256', $msg, 'M1K1'), $tok)) $out('INVALID TOKEN');
$p = json_decode($msg, true);
if ($script === 'getPointsLatLng') {
 if (!isset($p['lat'], $p['lng'], $p['radius'])) $out('KO');
 $lat = (float)$p['lat']; $lng = (float)$p['lng'];
 $out([
  ['pointid' => '2597', 'name' => 'Bar Centrale', 'toponimo' => 'Via', 'indirizzo' => 'Roma', 'civico' => '10', 'cap' => '88811', 'comune' => 'Cirò Marina', 'provincia' => 'KR', 'presso_note' => '', 'tel' => '0962000000', 'lat' => (string)($lat + 0.01), 'lng' => (string)($lng + 0.01), 'orari' => 'lun-sab 7-21', 'categoria' => 'Bar', 'distance' => '1.2'],
  ['pointid' => '3001', 'name' => 'Edicola <b>Mare</b>', 'toponimo' => 'Piazza', 'indirizzo' => 'Kennedy', 'civico' => '', 'cap' => '88811', 'comune' => 'Cirò Marina', 'provincia' => 'KR', 'lat' => (string)($lat + 0.002), 'lng' => (string)$lng, 'orari' => '', 'categoria' => 'Edicola'],
  ['pointid' => 'x y', 'name' => 'Rotto', 'lat' => 'abc', 'lng' => '1'],
 ]);
}
if ($script === 'submitOrder') {
 if (($p['rcv']['first_name'] ?? '') === 'Errore') $out('KO');
 if (!isset($p['ref'], $p['pointid'], $p['rcv']['first_name'], $p['rcv']['last_name'], $p['rcv']['email'], $p['value'])) $out('parametro mancante');
 $f = "$dir/refs.json"; $refs = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
 if (isset($refs[$p['ref']])) $out('codice ref duplicato-esistente');
 $refs[$p['ref']] = 'U'.str_pad((string)(count($refs) + 1), 8, '0', STR_PAD_LEFT); file_put_contents($f, json_encode($refs));
 $out(['codice' => $refs[$p['ref']]]);
}
if ($script === 'getShipmentStatusbyTid') {
 $f = "$dir/refs.json"; $refs = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
 $r = [];
 foreach ((array)($p['transaction_ids'] ?? []) as $ref) $r[] = isset($refs[$ref]) ? ['ref' => $ref, 'id_utente' => '1', 'point_id' => '2597', 'data' => '2026-12-17 10:00:00', 'stato' => 'arrivata', 'codice' => $refs[$ref], 'esiste' => true] : ['ref' => $ref, 'esiste' => false];
 $out($r);
}
if ($script === 'countPointsComune') $out([['comune' => (string)($p['comune'] ?? ''), 'count' => '7']]);
$out('ERROR');
