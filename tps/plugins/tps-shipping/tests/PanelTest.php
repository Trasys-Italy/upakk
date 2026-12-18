<?php
// TPS Shipping — riquadri della Logistica: moduli con password + Authenticator, ordini InPost e IndaBox, impostazioni,
// errori dei moduli, azioni senza credenziali. Database SQLite in memoria (solo le colonne lette dai riquadri).
declare(strict_types=1);
require __DIR__.'/../src/inpost.php';
require __DIR__.'/../src/indabox.php';
require __DIR__.'/../src/panel.php';
$ok = fn(bool $c, string $m) => $c ?: throw new RuntimeException($m);
$dir = sys_get_temp_dir().'/tps-ship-panel-'.bin2hex(random_bytes(4)); mkdir($dir, 0700, true);
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE '.TPS_SHIP_T_INPOST.' (order_id TEXT, parcel_no INTEGER, status TEXT, tracking_number TEXT, size TEXT, weight_g INTEGER, point_id TEXT, created_by TEXT, error TEXT)');
$pdo->exec('CREATE TABLE '.TPS_SHIP_T_INDABOX.' (order_id TEXT PRIMARY KEY, mode TEXT, status TEXT, codice TEXT, pickup_state TEXT, created_by TEXT, error TEXT)');
$o = ['id' => str_repeat('c', 32), 'status' => 'paid', 'country' => 'IT', 'locker' => 'KR01P | Tabacchi <b> | Via Roma', 'phone' => '3331234567', 'payer_name' => 'Rosa Maria Bianchi',
 'payer_email' => 'rosa@example.test', 'pack_id' => 'x', 'pack_name' => 'Pacco XL', 'pack_size' => 'medium', 'created_at' => '2026-12-18 10:00:00', 'amount_cents' => 6490];
$oi = ['id' => str_repeat('9', 32), 'locker' => 'IBX-2597 | Bar Centrale | Via Roma 10'] + $o;
$orders = [$o, $oi, ['id' => str_repeat('a', 32), 'status' => 'created'] + $o];
$ctx = ['dir' => $dir, 'inpost' => null, 'indabox' => ['merchant_id' => 'M1', 'api_key' => 'K1'], 'pdo' => fn() => $pdo, 'orders' => fn() => $orders];
$user = ['username' => 'ops', 'csrf' => 'tok<>'];
$_SESSION = [];
$render = function () use (&$ctx, $user): string { return tpsShipRenderOrders($ctx, $user).tpsShipRenderInpostSettings($ctx, $user).tpsShipRenderIndaboxSettings($ctx, $user); };
try {
 $h = $render();
 $ok(str_contains($h, 'InPost non ancora pronto') && str_contains($h, 'credenziali InPost sul server'), 'stato non pronto');
 $ok(str_contains($h, 'value="tok&lt;&gt;"') && str_contains($h, 'name="section" value="logistics"'), 'CSRF del Core e ritorno alla Logistica');
 $ok(str_contains($h, 'value="p_ship_create"') && str_contains($h, 'name="current_password"') && str_contains($h, 'name="otp"'), 'creazione con password + Authenticator');
 $ok(str_contains($h, 'value="KR01P"') && str_contains($h, 'value="Rosa"') && str_contains($h, 'value="Maria Bianchi"') && str_contains($h, '<option value="M" selected'), 'modulo precompilato (taglia M dal pacco medium)');
 $ok(!str_contains($h, '<b>') && str_contains($h, '&lt;b&gt;'), 'dati dell\'ordine escapati');
 $ok(substr_count($h, '<article') === 2, 'solo ordini pagati');
 $ok(str_contains($h, 'Punto IndaBox') && str_contains($h, 'value="p_ibx_submit"') && str_contains($h, 'value="64,90"') && str_contains($h, 'prova in sandbox'), 'ordine IndaBox: segnalazione in sandbox');
 $ok(str_contains($h, 'value="p_ship_settings"') && str_contains($h, 'api:returns:write') && str_contains($h, 'value="p_ibx_settings"') && str_contains($h, 'non visibili ai clienti'), 'impostazioni InPost e IndaBox');
 // Codice obbligatorio spento: azioni "_free" senza campi di riconferma nei moduli di creazione
 inpostShipWriteSettings($dir, ['require_totp' => false] + inpostShipSettings($dir));
 indaboxWriteSettings($dir, ['require_totp' => false] + indaboxSettings($dir));
 $h2 = $render();
 $ok(str_contains($h2, 'value="p_ship_create_free"') && str_contains($h2, 'value="p_ibx_submit_free"') && substr_count($h2, 'name="current_password"') === 2, 'riconferma solo per le impostazioni');
 // ...e l'azione "_free" rifiuta se il codice torna obbligatorio
 inpostShipWriteSettings($dir, ['require_totp' => true] + inpostShipSettings($dir));
 $r = tpsShipHandle($ctx, 'p_ship_create_free', ['order' => $o['id']], $user);
 $ok(str_contains($r['notice'], 'Servono password e codice'), 'azione senza riconferma rifiutata col codice obbligatorio');
 // Spedizione creata: tracking, etichetta e modulo per il pacco 2
 $pdo->exec("INSERT INTO ".TPS_SHIP_T_INPOST." VALUES ('{$o['id']}', 1, 'created', '620000000000000000000001', 'L', 12500, 'KR01P', 'ops', NULL)");
 $pdo->exec("INSERT INTO ".TPS_SHIP_T_INDABOX." VALUES ('{$oi['id']}', 'sandbox', 'submitted', 'U00000001', 'arrivata', 'ops', NULL)");
 $h3 = $render();
 $ok(str_contains($h3, '620000000000000000000001') && str_contains($h3, 'value="p_ship_label"') && str_contains($h3, 'pacco 2'), 'spedizione creata con etichetta');
 $ok(str_contains($h3, 'U00000001') && str_contains($h3, 'arrivata') && str_contains($h3, 'value="p_ibx_status"') && !str_contains($h3, 'value="p_ibx_submit'), 'IndaBox segnalato: codice e stato');
 // Errori del modulo accanto ai campi (una sola pagina)
 $r = tpsShipHandle($ctx, 'p_ship_settings', ['sender_email' => 'x', 'origin' => 'NAVE'], $user);
 $ok(str_contains($r['notice'], 'non valide'), 'impostazioni non valide');
 $h4 = tpsShipRenderInpostSettings($ctx, $user);
 $ok(str_contains($h4, 'email non valida') && str_contains($h4, 'value="x"') && !isset($_SESSION['tps_shipping_form']), 'errori e valori inseriti, poi dimenticati');
 // Azioni senza credenziali o su ordini inesistenti
 $ok(str_contains(tpsShipHandle($ctx, 'p_ship_test', [], $user)['notice'], 'INPOST_GLOBAL_ID'), 'prova InPost senza credenziali');
 $ok(tpsShipHandle($ctx, 'p_ship_label', ['order' => 'zzz'], $user)['notice'] === 'Ordine non trovato.', 'ordine non valido');
 $ok(str_contains(tpsShipHandle($ctx, 'p_ship_create', ['order' => $o['id']], $user)['notice'], 'non ancora pronte'), 'InPost non pronto: nessuna chiamata');
 echo "TPS Shipping panel checks passed\n";
} finally { exec('rm -rf '.escapeshellarg($dir)); }
