<?php
// TPS Shipping, IndaBox con il database (MySQL): segnalazione dell'ordine (una volta per ambiente), errore registrato e nuovo tentativo, stato del ritiro.
declare(strict_types=1);
require __DIR__.'/../tps/plugins/tps-shipping/tests/fixtures/indabox/start.php';
[$base, $dir, $stop] = indaboxFakeStart();
require __DIR__.'/../tps/plugins/tps-shipping/src/indabox.php';
$ok = fn(bool $c, string $m) => $c ?: throw new RuntimeException($m);
try {
 $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=twc_ci;charset=utf8mb4', 'twc_ci', 'ci-only-password', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
 $pdo->exec('DROP TABLE IF EXISTS '.TPS_SHIP_T_INDABOX);
 indaboxSchema($pdo); indaboxSchema($pdo);
 $cred = indaboxCredentials(json_decode((string)file_get_contents("$dir/indabox.json"), true));
 $s = indaboxSaveSettings($dir, ['enabled' => '1', 'mode' => 'sandbox', 'radius_km' => '10', 'require_totp' => '1'], 'ops');
 $order = ['id' => str_repeat('e', 32), 'status' => 'paid', 'locker' => 'IBX-2597 | Bar Centrale | Via Roma 10'];
 $in = ['first_name' => 'Rosa', 'last_name' => 'Bianchi', 'email' => 'rosa@example.test', 'mobile' => '3331234567', 'value' => '64,90'];

 // Errore di IndaBox: riga "failed" con il messaggio
 $t = false; try { indaboxSubmitOrder($pdo, $cred, $s, $order, ['first_name' => 'Errore'] + $in, 'ops'); } catch (IndaboxError $e) { $t = str_contains($e->getMessage(), 'KO'); }
 $r = indaboxRows($pdo, [$order['id']])[$order['id']];
 $ok($t && $r['status'] === 'failed' && $r['codice'] === null, 'errore registrato');

 // Nuovo tentativo: codice U… salvato
 $row = indaboxSubmitOrder($pdo, $cred, $s, $order, $in, 'ops');
 $ok($row['status'] === 'submitted' && str_starts_with((string)$row['codice'], 'U') && $row['mode'] === 'sandbox' && (int)$row['value_cents'] === 6490 && $row['point_id'] === '2597', 'segnalazione riuscita');
 $msg = json_decode(array_values(array_filter(indaboxFakeLog($dir), fn($x) => $x['script'] === 'submitOrder'))[1]['msg'], true);
 $ok($msg['ref'] === 'UPK-TEST-'.$order['id'] && $msg['pointid'] === '2597' && $msg['value'] === '64.90', 'messaggio inviato');

 // Seconda segnalazione nello stesso ambiente: rifiutata senza chiamare IndaBox
 $before = count(indaboxFakeLog($dir));
 $t = false; try { indaboxSubmitOrder($pdo, $cred, $s, $order, $in, 'ops'); } catch (IndaboxError $e) { $t = str_contains($e->getMessage(), 'già segnalato'); }
 $ok($t && count(indaboxFakeLog($dir)) === $before, 'nessun doppione');

 // Stato del ritiro
 $ok(indaboxRefreshStatus($pdo, $cred, $s, [$order['id'], str_repeat('f', 32)]) === 1, 'stato aggiornato');
 $ok(indaboxRows($pdo, [$order['id']])[$order['id']]['pickup_state'] === 'arrivata', 'stato "arrivata"');

 // Passaggio in produzione: lo stesso ordine si può segnalare con il riferimento di produzione
 $p = indaboxSaveSettings($dir, ['enabled' => '1', 'mode' => 'production', 'radius_km' => '10', 'require_totp' => '1'], 'ops');
 $row = indaboxSubmitOrder($pdo, $cred, $p, $order, $in, 'ops');
 $last = json_decode(array_values(array_filter(indaboxFakeLog($dir), fn($x) => $x['script'] === 'submitOrder'))[2]['msg'], true);
 $ok($row['mode'] === 'production' && $last['ref'] === 'UPK-'.$order['id'], 'produzione con riferimento separato');
 echo "IndaBox MySQL checks passed\n";
} finally { $stop(); }
