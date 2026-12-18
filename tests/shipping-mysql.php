<?php
// TPS Shipping, InPost con il database (MySQL): un pacco = una spedizione, nessun doppione, errore registrato e nuovo tentativo.
declare(strict_types=1);
require __DIR__.'/../tps/plugins/tps-shipping/tests/fixtures/inpost/start.php';
[$base, $dir, $stop] = inpostFakeStart();
require __DIR__.'/../tps/plugins/tps-shipping/src/inpost.php';
$ok = fn(bool $c, string $m) => $c ?: throw new RuntimeException($m);
try {
 $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=twc_ci;charset=utf8mb4', 'twc_ci', 'ci-only-password', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
 $pdo->exec('DROP TABLE IF EXISTS '.TPS_SHIP_T_INPOST);
 inpostShipSchema($pdo); inpostShipSchema($pdo);
 $cred = inpostCredentials(json_decode((string)file_get_contents("$dir/inpost-global.json"), true));
 $s = inpostShipSaveSettings($dir, ['sender_first_name' => 'Antonio', 'sender_last_name' => 'Aloisio', 'sender_email' => 'logistic@upakk.com', 'sender_phone' => '3331234567',
  'origin' => 'PUDO', 'destinations' => ['IT'], 'scopes' => INPOST_SCOPES_DEFAULT, 'require_totp' => '1', 'organization_id' => '6f1c2d3e-0000-4000-8000-000000000001'], 'ops');
 $order = ['id' => str_repeat('b', 32), 'status' => 'paid', 'country' => 'IT'];
 $in = ['first_name' => 'Rosa', 'last_name' => 'Bianchi', 'email' => 'rosa@example.test', 'phone' => '3331234567', 'point_id' => 'KR01P', 'size' => 'L', 'weight_kg' => '10'];

 // Primo tentativo fallito (errore InPost): riga "failed" con il messaggio
 $t = false; try { inpostShipOrderParcel($pdo, $dir, $cred, $s, $order, 1, ['first_name' => 'Errore'] + $in, 'ops'); } catch (InpostError) { $t = true; }
 $r = inpostShipmentsByOrder($pdo, [$order['id']])[$order['id']][1];
 $ok($t && $r['status'] === 'failed' && str_contains((string)$r['error'], 'HTTP 400') && $r['tracking_number'] === null, 'errore registrato');

 // Nuovo tentativo: stesso ID anti-doppione, spedizione creata ed etichetta salvata
 $row = inpostShipOrderParcel($pdo, $dir, $cred, $s, $order, 1, $in, 'ops');
 $ok($row['status'] === 'created' && $row['tracking_number'] !== null && $row['dedup_id'] === inpostDedupId($order['id'], 1) && (int)$row['weight_g'] === 10000, 'spedizione creata');
 $ok(is_file(inpostLabelFile($dir, $row['tracking_number'])), 'etichetta scaricata subito');
 $posts = array_values(array_filter(inpostFakeLog($dir), fn($x) => str_ends_with($x['p'], '/shipments')));
 $ok(count($posts) === 2 && $posts[0]['h']['x-deduplication-id'] === $posts[1]['h']['x-deduplication-id'], 'stesso ID anti-doppione nei due tentativi');

 // Seconda creazione sullo stesso pacco: rifiutata senza chiamare InPost
 $t = false; try { inpostShipOrderParcel($pdo, $dir, $cred, $s, $order, 1, $in, 'ops'); } catch (InpostError $e) { $t = str_contains($e->getMessage(), 'già creata'); }
 $ok($t && count(array_filter(inpostFakeLog($dir), fn($x) => str_ends_with($x['p'], '/shipments'))) === 2, 'nessun doppione');

 // Secondo pacco dello stesso ordine: spedizione separata
 $row2 = inpostShipOrderParcel($pdo, $dir, $cred, $s, $order, 2, ['size' => 'M', 'weight_kg' => '4'] + $in, 'ops');
 $ok($row2['tracking_number'] !== $row['tracking_number'] && count(inpostShipmentsByOrder($pdo, [$order['id']])[$order['id']]) === 2, 'due pacchi, due spedizioni');
 $t = false; try { inpostShipOrderParcel($pdo, $dir, $cred, $s, $order, 3, $in, 'ops'); } catch (InpostError) { $t = true; }
 $ok($t, 'al massimo due pacchi');

 echo "Shipping MySQL checks passed\n";
} finally { $stop(); }
