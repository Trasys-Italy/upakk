<?php
// TPS Shipping — IndaBox: firma, impostazioni, punti vicini con cache e punti noti, formato mappa, messaggio di segnalazione, errori.
// Finto server IndaBox locale: nessuna chiamata reale.
declare(strict_types=1);
require __DIR__.'/fixtures/indabox/start.php';
[$base, $dir, $stop] = indaboxFakeStart();
require __DIR__.'/../src/indabox.php';
$ok = fn(bool $c, string $m) => $c ?: throw new RuntimeException($m);
$fails = function (callable $f, string $m): IndaboxError { try { $f(); } catch (IndaboxError $e) { return $e; } throw new RuntimeException('atteso errore: '.$m); };
try {
 // Spento di default, sandbox, codice obbligatorio
 $s = indaboxSettings($dir);
 $ok(!$s['enabled'] && $s['mode'] === 'sandbox' && $s['require_totp'] && $s['radius_km'] === 10, 'default prudenti');
 $cred = indaboxCredentials(json_decode((string)file_get_contents("$dir/indabox.json"), true));
 $ok(!indaboxActive($dir, $cred, 'IT'), 'spento finché non si accende');
 $ok($cred === ['merchant_id' => 'M1', 'api_key' => 'K1'], 'credenziali dal file del deploy');

 // Firma come da guida: HMAC-SHA256 del JSON, chiave id_merchant.apikey
 $ok(indaboxToken($cred, '{"a":1}') === hash_hmac('sha256', '{"a":1}', 'M1K1') && strlen(indaboxToken($cred, '{}')) === 64, 'firma');

 // Impostazioni
 $e = $fails(fn() => indaboxSaveSettings($dir, ['mode' => 'live', 'radius_km' => '99'], 'ops'), 'impostazioni non valide');
 $ok(isset($e->fields['mode'], $e->fields['radius_km']), 'campi sbagliati');
 $s = indaboxSaveSettings($dir, ['enabled' => '1', 'mode' => 'sandbox', 'radius_km' => '5', 'require_totp' => '1'], 'ops');
 $ok($s['enabled'] && $s['radius_km'] === 5 && indaboxActive($dir, $cred, 'IT') && !indaboxActive($dir, $cred, 'PL') && !indaboxActive($dir, null, 'IT'), 'acceso solo in Italia');
 $ok((fileperms(indaboxDir($dir).'/settings.json') & 0777) === 0600, 'impostazioni 0600');

 // Punti vicini: righe compatte valide, punto rotto scartato, markup ripulito
 $rows = indaboxNear($dir, 39.37, 17.13, $cred);
 $ok(count($rows) === 2 && $rows[0][0] === 'IBX-2597' && $rows[0][9] === 'I' && $rows[0][5] === '88811', 'righe compatte IndaBox');
 $ok($rows[0][4] === 'Via Roma 10' && $rows[0][6] === 'Cirò Marina (KR)' && str_contains($rows[0][7], 'lun-sab 7-21') && str_contains($rows[0][7], 'Bar'), 'indirizzo, città e orari');
 $ok(!str_contains($rows[1][1], '<'), 'nome senza markup');
 $call = array_values(array_filter(indaboxFakeLog($dir), fn($r) => $r['script'] === 'getPointsLatLng'))[0];
 $ok($call['mode'] === 'sandbox' && json_decode($call['msg'], true)['radius'] === '5', 'chiamata in sandbox con il raggio scelto');
 // Cache: la stessa zona non richiama IndaBox
 indaboxNear($dir, 39.3701, 17.1302, $cred);
 $ok(count(array_filter(indaboxFakeLog($dir), fn($r) => $r['script'] === 'getPointsLatLng')) === 1, 'cache per zona');
 // Punti noti per la verifica del checkout
 $ok(indaboxKnownPoint($dir, 'IBX-2597')[1] === 'Bar Centrale' && indaboxKnownPoint($dir, 'IBX-9999') === null, 'punti già visti');
 $ok(indaboxPointId('IBX-2597') === '2597' && indaboxPointId('KR01P') === null && indaboxPointId('IBX-../x') === null, 'codice punto IndaBox');
 // Formato "nearest" della mappa
 $near = indaboxNearestOut($rows, 39.37, 17.13, 1);
 $ok(count($near) === 1 && $near[0]['id'] === 'IBX-3001' && $near[0]['kind'] === 'I' && $near[0]['km'] < 1, 'più vicino prima');

 // Credenziali sbagliate: errore leggibile
 $e = $fails(fn() => indaboxCall(['merchant_id' => 'M1', 'api_key' => 'XX'], $s, 'countPointsComune', ['comune' => 'Roma']), 'firma sbagliata');
 $ok(str_contains($e->getMessage(), 'INVALID TOKEN'), 'INVALID TOKEN riportato');
 $ok(indaboxCountComune($cred, $s, 'Cirò Marina') === 7, 'conteggio punti per comune');

 // Messaggio di segnalazione
 $order = ['id' => str_repeat('d', 32), 'status' => 'paid', 'locker' => 'IBX-2597 | Bar Centrale | Via Roma 10, 88811 Cirò Marina (KR)'];
 $in = ['first_name' => 'Rosa', 'last_name' => 'Bianchi', 'email' => 'rosa@example.test', 'mobile' => '+39 333 1234567', 'value' => '64,90'];
 $m = indaboxSubmitMessage($s, $order, $in);
 $ok($m === ['ref' => 'UPK-TEST-'.$order['id'], 'pointid' => '2597', 'rcv' => ['first_name' => 'Rosa', 'last_name' => 'Bianchi', 'email' => 'rosa@example.test', 'mobile' => '+393331234567'], 'value' => '64.90'], 'messaggio submitOrder');
 $e = $fails(fn() => indaboxSubmitMessage($s, ['locker' => 'KR01P | InPost'] + $order, $in), 'ordine senza punto IndaBox');
 $ok(isset($e->fields['order']), 'solo ordini con punto IndaBox');
 $e = $fails(fn() => indaboxSubmitMessage($s, $order, ['value' => '600', 'email' => 'x', 'mobile' => 'abc'] + $in), 'campi sbagliati');
 $ok(isset($e->fields['value'], $e->fields['email'], $e->fields['mobile']), 'valore massimo 500 €, email e cellulare');
 $ok(indaboxRef('abc', 'production') === 'UPK-abc' && indaboxRef('abc', 'sandbox') === 'UPK-TEST-abc', 'riferimenti separati per sandbox e produzione');
 echo "IndaBox checks passed\n";
} finally { $stop(); }
