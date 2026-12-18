<?php
// TPS Shipping — InPost (Global API): impostazioni, telefono, payload, token con permessi, organizzazioni, creazione, etichetta, errori.
// Finto server InPost locale: nessuna chiamata reale, nessun costo.
declare(strict_types=1);
require __DIR__.'/fixtures/inpost/start.php';
[$base, $dir, $stop] = inpostFakeStart();
require __DIR__.'/../src/inpost.php';
$ok = fn(bool $c, string $m) => $c ?: throw new RuntimeException($m);
$fails = function (callable $f, string $m): InpostError { try { $f(); } catch (InpostError $e) { return $e; } throw new RuntimeException('atteso errore: '.$m); };
try {
 // Impostazioni: default prudenti
 $s = inpostShipSettings($dir);
 $ok($s['require_totp'] === true && $s['destinations'] === ['IT'] && $s['origin'] === 'PUDO', 'default: codice obbligatorio, solo Italia, partenza da InPost Point');
 $ok($s['scopes'] === INPOST_SCOPES_DEFAULT && !in_array('returns_write', $s['scopes'], true), 'default: resi e ritiri spenti');
 $cred = inpostCredentials(json_decode((string)file_get_contents("$dir/inpost-global.json"), true));
 $ok($cred !== null && $cred['base'] === $base, 'credenziali dalla directory privata');
 $ok(in_array('dati del mittente', inpostShipMissing($s, $cred), true) && in_array('ID organizzazione (pulsante "Prova collegamento")', inpostShipMissing($s, $cred), true), 'mancano mittente e organizzazione');
 $ok(in_array('credenziali InPost sul server (secret INPOST_GLOBAL_ID / INPOST_GLOBAL_KEY)', inpostShipMissing($s, null), true), 'mancano le credenziali');

 // Telefono E.164
 $ok(inpostPhone('333 123 4567', 'IT') === '+393331234567' && inpostPhone('0039 333 1234567', 'IT') === '+393331234567' && inpostPhone('+48 601 000 000', 'PL') === '+48601000000', 'telefono E.164');
 $ok(inpostPhone('393331234567', 'IT') === '+393331234567' && inpostPhone('601000000', 'PL') === '+48601000000', 'prefisso già presente o aggiunto');
 $ok(inpostPhone('abc', 'IT') === null && inpostPhone('123', 'IT') === null && inpostPhone('3331234567', 'ES') === null, 'telefono non valido');

 // Salvataggio impostazioni con errori e poi valido
 $e = $fails(fn() => inpostShipSaveSettings($dir, ['sender_email' => 'x', 'origin' => 'NAVE'], 'ops'), 'impostazioni non valide');
 $ok(isset($e->fields['sender_first_name'], $e->fields['sender_email'], $e->fields['sender_phone'], $e->fields['origin']), 'campi sbagliati segnalati');
 $good = ['sender_company' => 'Aloisio Elettronica e Tlc sas', 'sender_first_name' => 'Antonio', 'sender_last_name' => 'Aloisio', 'sender_email' => 'logistic@upakk.com', 'sender_phone' => '333 1234567',
  'origin' => 'PUDO', 'destinations' => ['IT', 'XX'], 'scopes' => ['points', 'shipments_write', 'organization', 'nonesiste'], 'require_totp' => '1'];
 $s = inpostShipSaveSettings($dir, $good, 'ops');
 $ok($s['sender']['phone'] === '+393331234567' && $s['destinations'] === ['IT'] && $s['scopes'] === ['points', 'shipments_write', 'organization'] && $s['require_totp'] && $s['changed_by'] === 'ops', 'impostazioni salvate e ripulite');
 $ok((fileperms(inpostShipDir($dir).'/settings.json') & 0777) === 0600, 'impostazioni 0600');
 $ok(inpostShipSettings($dir)['sender']['first_name'] === 'Antonio', 'impostazioni rilette');

 // Token: solo con i permessi accesi in dashboard
 $e = $fails(fn() => inpostToken($cred, $s, ['tracking']), 'permesso spento');
 $ok(str_contains($e->getMessage(), 'Tracciamento'), 'messaggio permesso spento');
 $t1 = inpostToken($cred, $s, ['organization']);
 $t2 = inpostToken($cred, $s, ['organization']);
 $ok($t1 === $t2 && count(array_filter(inpostFakeLog($dir), fn($r) => $r['p'] === '/oauth2/token')) === 1, 'token in cache');
 $tok = array_values(array_filter(inpostFakeLog($dir), fn($r) => $r['p'] === '/oauth2/token'))[0];
 parse_str($tok['b'], $tf);
 $ok($tf['scope'] === 'api:account:organization:read' && $tf['grant_type'] === 'client_credentials', 'scope chiesto = solo quello necessario');
 $bad = ['client_id' => 'x', 'secret' => 'y', 'base' => $base];
 $e = $fails(fn() => inpostToken($bad, $s, ['points']), 'credenziali sbagliate');
 $ok($e->http === 401, 'token rifiutato');
 $sr = $s; $sr['scopes'][] = 'returns_write';
 $e = $fails(fn() => inpostToken($cred, $sr, ['returns_write']), 'scope non abilitato sul portale');
 $ok(str_contains($e->getMessage(), 'scope not allowed'), 'descrizione errore OAuth riportata');

 // Organizzazioni
 $orgs = inpostOrganizations($cred, $s);
 $ok(count($orgs) === 1 && $orgs[0]['id'] === '6f1c2d3e-0000-4000-8000-000000000001' && $orgs[0]['name'] === 'ALOISIO ELETTRONICA', 'organizzazioni');
 $s['organization_id'] = $orgs[0]['id'];
 $ok(inpostShipMissing($s, $cred) === [], 'pronto per spedire');

 // Payload
 $order = ['id' => str_repeat('a', 32), 'status' => 'paid', 'country' => 'IT', 'locker' => 'KR01P | Tabacchi | Via Roma 1', 'phone' => '3331234567', 'payer_name' => 'Rosa Bianchi', 'payer_email' => 'rosa@example.test'];
 $in = ['first_name' => 'Rosa', 'last_name' => 'Bianchi', 'email' => 'rosa@example.test', 'phone' => '333 1234567', 'point_id' => 'IT_KR01P', 'size' => 'L', 'weight_kg' => '12,5'];
 $p = inpostShipmentPayload($s, $order, $in);
 $ok($p['destination'] === ['countryCode' => 'IT', 'pointId' => 'KR01P'], 'punto senza prefisso paese');
 $ok($p['origin'] === ['countryCode' => 'IT', 'shippingMethod' => 'PUDO'], 'partenza');
 $ok($p['parcels'][0]['dimensions'] === ['length' => 64, 'width' => 38, 'height' => 41, 'unit' => 'CM'] && $p['parcels'][0]['weight'] === ['amount' => 12.5, 'unit' => 'KG'], 'taglia L e peso');
 $ok($p['recipient']['phone'] === '+393331234567' && $p['sender']['companyName'] === 'Aloisio Elettronica e Tlc sas' && $p['references']['custom']['ordine'] === $order['id'], 'destinatario, mittente, riferimento');
 $e = $fails(fn() => inpostShipmentPayload($s, ['country' => 'PL', 'status' => 'paid'] + $order, $in), 'Polonia non abilitata');
 $ok(isset($e->fields['country']), 'paese non abilitato');
 $e = $fails(fn() => inpostShipmentPayload($s, ['status' => 'created'] + $order, $in), 'ordine non pagato');
 $ok(isset($e->fields['order']), 'solo ordini pagati');
 $e = $fails(fn() => inpostShipmentPayload($s, $order, ['weight_kg' => '30', 'size' => 'XXL', 'point_id' => '<x>'] + $in), 'campi sbagliati');
 $ok(isset($e->fields['weight_kg'], $e->fields['size'], $e->fields['point_id']), 'peso, taglia e punto controllati');
 $s2 = $s; $s2['destinations'] = ['IT', 'PL'];
 $pp = inpostShipmentPayload($s2, ['country' => 'PL'] + $order, ['phone' => '601000000', 'point_id' => 'KRA01M'] + $in);
 $ok($pp['parcels'][0]['dimensions']['height'] === 39 && $pp['recipient']['phone'] === '+48601000000', 'verso l\'estero vano C alto 39 cm, prefisso polacco');

 // Anti-doppione stabile
 $d1 = inpostDedupId($order['id'], 1);
 $ok($d1 === inpostDedupId($order['id'], 1) && $d1 !== inpostDedupId($order['id'], 2) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $d1) === 1, 'UUID anti-doppione stabile');

 // Creazione: stesso ID anti-doppione = stesso tracking
 $tn = inpostCreateShipment($cred, $s, $p, $d1);
 $ok($tn === inpostCreateShipment($cred, $s, $p, $d1), 'nessun doppione con lo stesso ID');
 $req = array_values(array_filter(inpostFakeLog($dir), fn($r) => str_ends_with($r['p'], '/shipments')))[0];
 $ok($req['p'] === '/shipping/v2/organizations/'.$orgs[0]['id'].'/shipments' && $req['h']['x-deduplication-id'] === $d1 && json_decode($req['b'], true)['destination']['pointId'] === 'KR01P', 'richiesta di creazione');
 $e = $fails(fn() => inpostCreateShipment($cred, $s, ['recipient' => ['firstName' => 'Errore']] + $p, inpostDedupId($order['id'], 2)), 'errore di validazione');
 $ok($e->http === 400 && isset($e->fields['shipment.destination.pointId']), 'errori di InPost per campo');
 $e = $fails(fn() => inpostCreateShipment($cred, $s, ['recipient' => ['firstName' => 'Crash']] + $p, inpostDedupId($order['id'], 2)), 'errore interno');
 $ok($e->http === 500 && str_contains($e->getMessage(), 'contact support id X1'), 'errore interno con dettaglio per il supporto');
 $sNo = $s; $sNo['scopes'] = ['points'];
 $fails(fn() => inpostCreateShipment($cred, $sNo, $p, $d1), 'creazione con permesso spento');

 // Etichetta: PDF grezzo e JSON base64
 $pdf = inpostLabel($cred, $s, $tn);
 $ok(str_starts_with($pdf, '%PDF') && str_contains($pdf, 'raw-label'), 'etichetta PDF');
 $ok(str_contains(inpostLabel($cred, $s, '62000000000000000000002'), 'json-label'), 'etichetta da JSON base64');
 inpostSaveLabel($dir, $tn, $pdf);
 $ok(is_file(inpostLabelFile($dir, $tn)) && (fileperms(inpostLabelFile($dir, $tn)) & 0777) === 0600, 'etichetta salvata 0600');
 $t = false; try { inpostLabelFile($dir, '../x'); } catch (InvalidArgumentException) { $t = true; } $ok($t, 'tracking non valido nel percorso');
 echo "Shipping (InPost Global) checks passed\n";
} finally { $stop(); }
