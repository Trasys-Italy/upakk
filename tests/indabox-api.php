<?php
// Mappa dei punti con IndaBox: "nearest" unisce InPost e IndaBox in Italia solo con IndaBox acceso; &kind=I solo IndaBox, &kind=L niente IndaBox.
declare(strict_types=1);
require __DIR__.'/fixtures/indabox/start.php';
[$base, $dir, $stop] = indaboxFakeStart();
require __DIR__.'/../backend/indabox/indabox-core.php';
$ok = fn(bool $c, string $m) => $c ?: throw new RuntimeException($m);
$api = function (string $q): array { $out = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/fixtures/indabox/api-cli.php').' '.escapeshellarg($q)); return json_decode((string)$out, true) ?? ['raw' => $out]; };
try {
 mkdir("$dir/pudo", 0700, true);
 file_put_contents("$dir/pudo/pudo-IT.json", json_encode(['updated' => '2026-12-17', 'p' => [
  ['KR01P', 'Tabacchi InPost', 39.40, 17.13, 'Via Mare 1', '88811', 'Cirò Marina', '', [], 'P', 0],
  ['KR02L', 'Locker InPost', 39.38, 17.14, 'Via Lido 2', '88811', 'Cirò Marina', '', [], 'L', 1],
 ]]));
 // Spento: nessun punto IndaBox, nessuna chiamata
 $r = $api('action=nearest&cc=IT&lat=39.37&lng=17.13&n=5');
 $ok(($r['indabox'] ?? null) === false && !array_filter($r['points'], fn($p) => $p['kind'] === 'I') && !indaboxFakeLog($dir), 'IndaBox spento: solo InPost');
 $r = $api('action=points&cc=IT');
 $ok(($r['indabox'] ?? null) === false && count($r['p']) >= 1, 'points: flag spento');
 indaboxSaveSettings('staging', ['enabled' => '1', 'mode' => 'sandbox', 'radius_km' => '10', 'require_totp' => '1'], 'ops');
 $r = $api('action=points&cc=IT');
 $ok($r['indabox'] === true, 'points: flag acceso');
 // Acceso: InPost + IndaBox ordinati per distanza
 $r = $api('action=nearest&cc=IT&lat=39.37&lng=17.13&n=5');
 $kinds = array_column($r['points'], 'kind');
 $ok(in_array('I', $kinds, true) && in_array('P', $kinds, true) && $r['points'][0]['id'] === 'IBX-3001', 'InPost e IndaBox insieme, il più vicino primo');
 $km = array_column($r['points'], 'km'); $sorted = $km; sort($sorted);
 $ok($km === $sorted, 'ordinati per distanza');
 $ok(array_column($api('action=nearest&cc=IT&lat=39.37&lng=17.13&n=5&kind=I')['points'], 'kind') === ['I', 'I'], 'solo IndaBox');
 $ok(!in_array('I', array_column($api('action=nearest&cc=IT&lat=39.37&lng=17.13&n=5&kind=L')['points'], 'kind'), true), 'locker: niente IndaBox');
 $ok(in_array('I', array_column($api('action=nearest&cc=IT&lat=39.37&lng=17.13&n=5&kind=P')['points'], 'kind'), true), 'negozi: anche IndaBox');
 $ok(indaboxKnownPoint('staging', 'IBX-2597') !== null, 'punto ricordato per il checkout');
 // IndaBox non raggiungibile: la mappa continua con InPost
 file_put_contents("$dir/indabox.json", json_encode(['merchant_id' => 'M1', 'api_key' => 'SBAGLIATA']));
 array_map('unlink', glob("$dir/pudo/indabox/near-*.json"));
 $r = $api('action=nearest&cc=IT&lat=39.37&lng=17.13&n=5');
 $ok(isset($r['points']) && !in_array('I', array_column($r['points'], 'kind'), true) && in_array('P', array_column($r['points'], 'kind'), true), 'errore IndaBox: restano i punti InPost');
 echo "IndaBox map API checks passed\n";
} finally { $stop(); }
