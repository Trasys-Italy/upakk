<?php
declare(strict_types=1);
/**
 * TPS Shipping — riquadri della sezione Logistica (Runtime 1.8, opPanel) e azioni (opAction).
 * $ctx: ['dir' => cartella dati, 'inpost' => credenziali InPost|null, 'indabox' => credenziali IndaBox|null,
 *        'pdo' => fn(): PDO, 'orders' => fn(): list<array>] — tutto fornito da plugin.php.
 */

function tpsShipE(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/** Inizio modulo: CSRF del Core e ritorno alla sezione Logistica dopo l'azione. */
function tpsShipForm(array $user): string {
 return '<form method="post" action="./" class="profile-forms"><input type="hidden" name="csrf" value="'.tpsShipE((string)($user['csrf'] ?? '')).'"><input type="hidden" name="section" value="logistics">';
}

/** Campi della riconferma del Core (Runtime 1.3): password + codice Authenticator. */
function tpsShipReauthFields(): string {
 return '<label>Password attuale <input type="password" name="current_password" autocomplete="current-password" required maxlength="256"></label>'
  .'<label>Codice Authenticator <input name="otp" required inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6"></label>';
}

function tpsShipButton(string $action, string $label): string {
 return '<button name="action" value="'.tpsShipE($action).'">'.tpsShipE($label).'</button></form>';
}

/** Valori e errori dell'ultimo modulo inviato (in sessione per una sola pagina). */
function tpsShipFlash(): ?array {
 static $f = null;
 if (is_array($_SESSION['tps_shipping_form'] ?? null)) { $f = $_SESSION['tps_shipping_form']; unset($_SESSION['tps_shipping_form']); }
 return $f;
}
function tpsShipRemember(string $form, ?string $order, array $post, array $errors): void {
 unset($post['csrf'], $post['action'], $post['otp'], $post['current_password'], $post['section']);
 $_SESSION['tps_shipping_form'] = ['form' => $form, 'order' => $order, 'input' => $post, 'errors' => $errors];
}
function tpsShipVal(string $form, string $field, string $default, ?string $order = null): string {
 $f = tpsShipFlash();
 if ($f && $f['form'] === $form && ($order === null || $f['order'] === $order) && is_string($f['input'][$field] ?? null)) return $f['input'][$field];
 return $default;
}
function tpsShipErr(string $form, string $field, ?string $order = null): string {
 $f = tpsShipFlash();
 if (!$f || $f['form'] !== $form || ($order !== null && $f['order'] !== $order) || empty($f['errors'][$field])) return '';
 return ' <strong class="field-error" role="alert">'.tpsShipE(implode(', ', (array)$f['errors'][$field])).'</strong>';
}
function tpsShipErrList(string $form, ?string $order, array $known): string {
 $f = tpsShipFlash();
 if (!$f || $f['form'] !== $form || $f['order'] !== $order) return '';
 $h = '';
 foreach ($f['errors'] as $k => $v) if (!in_array($k, $known, true)) $h .= '<p class="field-error" role="alert">'.tpsShipE($k.': '.implode(', ', (array)$v)).'</p>';
 return $h;
}

/** Codice del punto salvato nell'ordine ("CODICE | nome | indirizzo"). */
function tpsShipPickupId(string $locker): string { return trim(explode(' | ', $locker, 2)[0]); }

function tpsShipOrder(array $ctx, mixed $id): ?array {
 if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) return null;
 foreach (($ctx['orders'])() as $o) if ($o['id'] === $id) return $o;
 return null;
}

// ---------------------------------------------------------------- riquadri

function tpsShipRenderOrders(array $ctx, array $user): string {
 $dir = $ctx['dir'];
 $ss = inpostShipSettings($dir); $is = indaboxSettings($dir);
 $orders = array_values(array_filter(($ctx['orders'])(), fn($o) => ($o['status'] ?? '') === 'paid'));
 $pdo = ($ctx['pdo'])();
 $ids = array_column($orders, 'id');
 $ships = inpostShipmentsByOrder($pdo, $ids);
 $ibxRows = indaboxRows($pdo, $ids);
 $missing = inpostShipMissing($ss, $ctx['inpost']);
 $f = tpsShipFlash();
 $sizeLabel = ['S' => 'S · 8×38×64 cm', 'M' => 'M · 19×38×64 cm', 'L' => 'L · 41×38×64 cm (39 cm verso l\'estero)'];
 $h = '<section class="panel"><h2>Spedizioni</h2>';
 $h .= $missing
  ? '<p role="status"><strong>InPost non ancora pronto.</strong> Manca: '.tpsShipE(implode('; ', $missing)).'.</p>'
  : '<p role="status"><strong>InPost pronto.</strong> Ogni spedizione creata è <strong>reale e fatturata</strong>'.($ss['require_totp'] ? ' e chiede password e codice Authenticator' : '').'. Una spedizione per pacco; etichetta PDF A4.</p>';
 if (!$orders) return $h.'<p>Nessun ordine pagato da spedire.</p></section>';
 foreach ($orders as $o) {
  $oid = (string)$o['id'];
  $pickup = tpsShipPickupId((string)$o['locker']);
  $names = preg_split('/\s+/u', trim((string)$o['payer_name']), 2) ?: [''];
  $first = (string)($names[0] ?? ''); $last = (string)($names[1] ?? '');
  $open = $f && ($f['order'] ?? '') === $oid ? ' open' : '';
  $h .= '<article class="panel" id="ordine-'.tpsShipE($oid).'"><h3>'.tpsShipE((string)$o['pack_name']).' · '.tpsShipE((string)$o['country']).' · '.tpsShipE((string)$o['created_at']).' UTC</h3>'
   .'<p>Punto: '.tpsShipE((string)$o['locker']).' · Cellulare: '.tpsShipE((string)$o['phone']).' · Cliente: '.tpsShipE(trim($o['payer_name'].' '.$o['payer_email'])).'</p>';
  if (str_starts_with($pickup, INDABOX_PREFIX)) {
   // ---- ordine con punto IndaBox
   $ir = $ibxRows[$oid] ?? null; $ip = indaboxKnownPoint($dir, $pickup);
   $h .= '<p><strong>Punto IndaBox</strong> ('.tpsShipE($pickup).'): spedisci il pacco con il corriere a questo indirizzo, intestato al cliente presso il punto:<br>'
    .($ip ? tpsShipE($ip[1]).', '.tpsShipE($ip[4]).', '.tpsShipE($ip[5]).' '.tpsShipE($ip[6]).($ip[7] !== '' ? ' · '.tpsShipE($ip[7]) : '') : tpsShipE((string)$o['locker']).' <em>(dettagli del punto non più in cache: verifica su indabox.it)</em>')
    .'</p><p>Quando il pacco è partito, segnalalo a IndaBox: il cliente riceverà il codice per ritirarlo.</p>';
   if ($ir && $ir['status'] === 'submitted') {
    $h .= '<p>Segnalato a IndaBox ('.tpsShipE($ir['mode']).'): codice di ritiro <code>'.tpsShipE((string)$ir['codice']).'</code> · stato <strong>'.tpsShipE((string)($ir['pickup_state'] ?? 'in attesa')).'</strong> · da '.tpsShipE($ir['created_by']).'.</p>'
     .tpsShipForm($user).'<input type="hidden" name="order" value="'.tpsShipE($oid).'">'.tpsShipButton('p_ibx_status', 'Aggiorna stato IndaBox');
   }
   if (!$ir || $ir['status'] !== 'submitted' || $ir['mode'] !== $is['mode']) {
    if ($ir && $ir['status'] === 'failed') $h .= '<p><strong>Segnalazione non riuscita</strong>: '.tpsShipE((string)$ir['error']).'. Correggi e riprova.</p>';
    $value = isset($o['amount_cents']) ? number_format($o['amount_cents'] / 100, 2, ',', '') : '';
    $h .= '<details'.$open.'><summary>Segnala a IndaBox ('.tpsShipE($is['mode']).')</summary>'.tpsShipForm($user).'<input type="hidden" name="order" value="'.tpsShipE($oid).'">'
     .'<label>Nome <input name="first_name" required maxlength="60" value="'.tpsShipE(tpsShipVal('ibx', 'first_name', $first, $oid)).'"></label>'.tpsShipErr('ibx', 'first_name', $oid)
     .'<label>Cognome <input name="last_name" required maxlength="60" value="'.tpsShipE(tpsShipVal('ibx', 'last_name', $last, $oid)).'"></label>'.tpsShipErr('ibx', 'last_name', $oid)
     .'<label>Email <input type="email" name="email" required value="'.tpsShipE(tpsShipVal('ibx', 'email', (string)$o['payer_email'], $oid)).'"></label>'.tpsShipErr('ibx', 'email', $oid)
     .'<label>Cellulare (per l\'SMS IndaBox) <input name="mobile" value="'.tpsShipE(tpsShipVal('ibx', 'mobile', (string)$o['phone'], $oid)).'"></label>'.tpsShipErr('ibx', 'mobile', $oid)
     .'<label>Valore della merce (€, max 500) <input name="value" required inputmode="decimal" value="'.tpsShipE(tpsShipVal('ibx', 'value', $value, $oid)).'"></label>'.tpsShipErr('ibx', 'value', $oid)
     .($is['require_totp'] ? tpsShipReauthFields() : '').tpsShipErrList('ibx', $oid, ['first_name', 'last_name', 'email', 'mobile', 'value'])
     .tpsShipButton($is['require_totp'] ? 'p_ibx_submit' : 'p_ibx_submit_free', $is['mode'] === 'production' ? 'Segnala a IndaBox (reale, consuma un credito)' : 'Segnala a IndaBox (prova in sandbox)').'</details>';
   }
  } else {
   // ---- ordine con punto InPost
   $rows = $ships[$oid] ?? [];
   $next = 1;
   foreach ($rows as $n => $r) {
    if ($r['status'] === 'created') {
     $next = max($next, $n + 1);
     $h .= '<p>Pacco '.(int)$n.': <strong>spedizione creata</strong>, tracking <code>'.tpsShipE((string)$r['tracking_number']).'</code> ('.tpsShipE($r['size']).', '.tpsShipE(number_format($r['weight_g'] / 1000, 2, ',', '.')).' kg, punto '.tpsShipE($r['point_id']).', da '.tpsShipE($r['created_by']).').'
      .tpsShipForm($user).'<input type="hidden" name="order" value="'.tpsShipE($oid).'"><input type="hidden" name="parcel_no" value="'.(int)$n.'">'.tpsShipButton('p_ship_label', 'Etichetta PDF').'</p>';
    } else {
     $h .= '<p>Pacco '.(int)$n.': <strong>'.($r['status'] === 'failed' ? 'non riuscita' : 'in sospeso').'</strong>'.($r['error'] ? ': '.tpsShipE($r['error']) : '').'. Riprova qui sotto: InPost riconosce il tentativo e non crea doppioni.</p>';
    }
   }
   if ($next <= 2) {
    $size = INPOST_PACK_SIZE[(string)($o['pack_size'] ?? '') ?: 'XL'] ?? 'L';
    $opts = '';
    foreach ($sizeLabel as $k => $lbl) $opts .= '<option value="'.$k.'"'.(tpsShipVal('ship', 'size', $size, $oid) === $k ? ' selected' : '').'>'.tpsShipE($lbl).'</option>';
    $h .= '<details'.$open.'><summary>Crea spedizione InPost — pacco '.$next.'</summary>'.tpsShipForm($user)
     .'<input type="hidden" name="order" value="'.tpsShipE($oid).'"><input type="hidden" name="parcel_no" value="'.$next.'">'
     .'<fieldset><legend>Destinatario</legend>'
     .'<label>Nome <input name="first_name" required maxlength="60" value="'.tpsShipE(tpsShipVal('ship', 'first_name', $first, $oid)).'"></label>'.tpsShipErr('ship', 'first_name', $oid)
     .'<label>Cognome <input name="last_name" required maxlength="60" value="'.tpsShipE(tpsShipVal('ship', 'last_name', $last, $oid)).'"></label>'.tpsShipErr('ship', 'last_name', $oid)
     .'<label>Email <input type="email" name="email" required value="'.tpsShipE(tpsShipVal('ship', 'email', (string)$o['payer_email'], $oid)).'"></label>'.tpsShipErr('ship', 'email', $oid)
     .'<label>Cellulare <input name="phone" required value="'.tpsShipE(tpsShipVal('ship', 'phone', (string)$o['phone'], $oid)).'"></label>'.tpsShipErr('ship', 'phone', $oid)
     .'</fieldset><fieldset><legend>Pacco</legend>'
     .'<label>Codice punto di ritiro <input name="point_id" required maxlength="40" value="'.tpsShipE(tpsShipVal('ship', 'point_id', $pickup, $oid)).'"></label>'.tpsShipErr('ship', 'point_id', $oid)
     .'<label>Taglia <select name="size">'.$opts.'</select></label>'.tpsShipErr('ship', 'size', $oid)
     .'<label>Peso (kg, imballo compreso) <input name="weight_kg" required inputmode="decimal" value="'.tpsShipE(tpsShipVal('ship', 'weight_kg', '', $oid)).'"></label>'.tpsShipErr('ship', 'weight_kg', $oid)
     .'</fieldset>'.($ss['require_totp'] ? tpsShipReauthFields() : '').tpsShipErrList('ship', $oid, ['first_name', 'last_name', 'email', 'phone', 'point_id', 'size', 'weight_kg'])
     .tpsShipButton($ss['require_totp'] ? 'p_ship_create' : 'p_ship_create_free', 'Crea spedizione (reale, a pagamento)').'</details>';
   }
  }
  $h .= '</article>';
 }
 return $h.'</section>';
}

function tpsShipRenderInpostSettings(array $ctx, array $user): string {
 $ss = inpostShipSettings($ctx['dir']); $cred = $ctx['inpost'];
 $orgs = is_array($_SESSION['tps_shipping_orgs'] ?? null) ? $_SESSION['tps_shipping_orgs'] : null; unset($_SESSION['tps_shipping_orgs']);
 $h = '<section class="panel profile-forms"><h2>Impostazioni InPost</h2><p>Collegamento: '
  .($cred ? 'credenziali presenti sul server ('.tpsShipE($cred['base']).')' : '<strong>credenziali non presenti</strong> (secret INPOST_GLOBAL_ID / INPOST_GLOBAL_KEY)')
  .'. Organizzazione: '.($ss['organization_id'] !== '' ? '<code>'.tpsShipE($ss['organization_id']).'</code>' : 'non ancora impostata').'.'
  .($ss['changed_at'] ? ' Ultima modifica: '.tpsShipE($ss['changed_at']).' UTC'.($ss['changed_by'] ? ' da '.tpsShipE($ss['changed_by']) : '').'.' : '').'</p>';
 if ($orgs !== null) {
  $h .= '<ul>';
  foreach ($orgs as $org) $h .= '<li><code>'.tpsShipE($org['id']).'</code> — '.tpsShipE($org['name']).' ('.tpsShipE($org['type']).', '.tpsShipE($org['status']).', '.tpsShipE($org['region']).')</li>';
  $h .= '</ul>';
 }
 $h .= tpsShipForm($user).'<p>Prova collegamento: chiede un token e legge le organizzazioni dell\'account. Non crea spedizioni.</p>'.tpsShipButton('p_ship_test', 'Prova collegamento InPost');
 $h .= tpsShipForm($user).'<fieldset><legend>Mittente</legend>';
 foreach (['company' => 'Ragione sociale (facoltativa)', 'first_name' => 'Nome', 'last_name' => 'Cognome', 'email' => 'Email', 'phone' => 'Cellulare'] as $k => $lbl)
  $h .= '<label>'.tpsShipE($lbl).' <input name="sender_'.$k.'"'.($k === 'company' ? '' : ' required').($k === 'email' ? ' type="email"' : '').' value="'.tpsShipE(tpsShipVal('settings', 'sender_'.$k, (string)$ss['sender'][$k])).'"></label>'.tpsShipErr('settings', 'sender_'.$k);
 $h .= '</fieldset><fieldset><legend>Partenza dei pacchi</legend>'
  .'<label><input type="radio" name="origin" value="PUDO"'.($ss['origin'] === 'PUDO' ? ' checked' : '').'> Li porto a un InPost Point</label>'
  .'<label><input type="radio" name="origin" value="HUB"'.($ss['origin'] === 'HUB' ? ' checked' : '').'> Ritiro InPost in magazzino</label></fieldset>'.tpsShipErr('settings', 'origin')
  .'<fieldset><legend>Paesi di destinazione abilitati</legend>';
 foreach (INPOST_DESTINATIONS as $cc) $h .= '<label><input type="checkbox" name="destinations[]" value="'.$cc.'"'.(in_array($cc, $ss['destinations'], true) ? ' checked' : '').'> '.$cc.($cc === 'PL' ? ' (solo quando InPost conferma la tratta Italia → Polonia)' : '').'</label>';
 $h .= '</fieldset><fieldset><legend>Permessi InPost usati dal sito</legend><p>Sul Merchant Portal l\'app può avere tutti i permessi: qui scegli quali chiede davvero il sito.</p>';
 foreach (INPOST_SCOPES as $k => [$scope, $lbl]) $h .= '<label><input type="checkbox" name="scopes[]" value="'.$k.'"'.(in_array($k, $ss['scopes'], true) ? ' checked' : '').'> '.tpsShipE($lbl).' <code>'.tpsShipE($scope).'</code></label>';
 $h .= '</fieldset><fieldset><legend>Sicurezza</legend>'
  .'<label><input type="checkbox" name="require_totp" value="1"'.($ss['require_totp'] ? ' checked' : '').'> Password e codice Authenticator obbligatori per ogni spedizione (fase di test)</label>'
  .'<label>ID organizzazione (facoltativo, lo compila "Prova collegamento") <input name="organization_id" maxlength="255" value="'.tpsShipE(tpsShipVal('settings', 'organization_id', $ss['organization_id'])).'"></label>'.tpsShipErr('settings', 'organization_id')
  .'</fieldset>'.tpsShipReauthFields().tpsShipButton('p_ship_settings', 'Salva impostazioni InPost');
 return $h.'</section>';
}

function tpsShipRenderIndaboxSettings(array $ctx, array $user): string {
 $is = indaboxSettings($ctx['dir']); $cred = $ctx['indabox'] !== null;
 return '<section class="panel profile-forms"><h2>Impostazioni IndaBox</h2><p>Punti di ritiro IndaBox (bar, edicole, negozi) nella mappa del checkout, solo in Italia. Stato: <strong>'
  .($is['enabled'] && $cred ? 'visibili ai clienti' : 'non visibili ai clienti').'</strong> · credenziali '
  .($cred ? 'presenti sul server' : '<strong>non presenti</strong> (secret INDABOX_MERCHANT_ID / INDABOX_API_KEY)').' · ambiente <strong>'.tpsShipE($is['mode']).'</strong>.'
  .($is['changed_at'] ? ' Ultima modifica: '.tpsShipE($is['changed_at']).' UTC'.($is['changed_by'] ? ' da '.tpsShipE($is['changed_by']) : '').'.' : '').'</p>'
  .tpsShipForm($user).'<p>Prova collegamento: conta i punti IndaBox a Cirò Marina, senza segnalare spedizioni.</p>'.tpsShipButton('p_ibx_test', 'Prova collegamento IndaBox')
  .tpsShipForm($user)
  .'<label><input type="checkbox" name="enabled" value="1"'.($is['enabled'] ? ' checked' : '').'> Mostra i punti IndaBox al checkout (Italia)</label>'
  .'<fieldset><legend>Ambiente</legend><label><input type="radio" name="mode" value="sandbox"'.($is['mode'] === 'sandbox' ? ' checked' : '').'> Sandbox (prove, nessun effetto reale)</label>'
  .'<label><input type="radio" name="mode" value="production"'.($is['mode'] === 'production' ? ' checked' : '').'> Produzione (solo dopo il contratto firmato con IndaBox)</label></fieldset>'.tpsShipErr('ibx_settings', 'mode')
  .'<label>Raggio di ricerca dei punti (km, 1–50) <input name="radius_km" required inputmode="numeric" value="'.tpsShipE(tpsShipVal('ibx_settings', 'radius_km', (string)$is['radius_km'])).'"></label>'.tpsShipErr('ibx_settings', 'radius_km')
  .'<label><input type="checkbox" name="require_totp" value="1"'.($is['require_totp'] ? ' checked' : '').'> Password e codice Authenticator obbligatori per ogni segnalazione</label>'
  .tpsShipReauthFields().tpsShipButton('p_ibx_settings', 'Salva impostazioni IndaBox').'</section>';
}

// ---------------------------------------------------------------- azioni

/** Esegue un'azione del plugin. Ritorna la risposta per il Core (notice, eventuale download). */
function tpsShipHandle(array $ctx, string $act, array $post, array $user): array {
 $dir = $ctx['dir']; $who = (string)($user['username'] ?? '');
 $ss = inpostShipSettings($dir); $is = indaboxSettings($dir);
 switch ($act) {
  case 'p_ship_settings':
   try { inpostShipSaveSettings($dir, $post, $who); } catch (InpostError $e) { tpsShipRemember('settings', null, $post, $e->fields); return ['notice' => 'Impostazioni InPost non valide: controlla i campi evidenziati.']; }
   return ['notice' => 'Impostazioni InPost salvate.'];
  case 'p_ship_test':
   if ($ctx['inpost'] === null) return ['notice' => 'Credenziali InPost non presenti sul server: aggiungi i secret INPOST_GLOBAL_ID e INPOST_GLOBAL_KEY e ripubblica lo staging.'];
   try { $orgs = inpostOrganizations($ctx['inpost'], $ss); } catch (InpostError $e) { return ['notice' => 'Prova collegamento InPost non riuscita. '.$e->getMessage()]; }
   $_SESSION['tps_shipping_orgs'] = $orgs;
   if (count($orgs) === 1 && $ss['organization_id'] === '') {
    $ss['organization_id'] = $orgs[0]['id']; $ss['changed_at'] = gmdate('Y-m-d H:i:s'); $ss['changed_by'] = $who;
    inpostShipWriteSettings($dir, $ss);
    return ['notice' => 'Collegamento InPost riuscito. Organizzazione "'.$orgs[0]['name'].'" salvata nelle impostazioni.'];
   }
   return ['notice' => 'Collegamento InPost riuscito: '.count($orgs).' organizzazioni trovate.'];
  case 'p_ibx_settings':
   try { $saved = indaboxSaveSettings($dir, $post, $who); } catch (IndaboxError $e) { tpsShipRemember('ibx_settings', null, $post, $e->fields); return ['notice' => 'Impostazioni IndaBox non valide: controlla i campi evidenziati.']; }
   return ['notice' => 'Impostazioni IndaBox salvate'.($saved['enabled'] && $ctx['indabox'] === null ? ': IndaBox resta invisibile ai clienti finché mancano le credenziali sul server.' : '.')];
  case 'p_ibx_test':
   if ($ctx['indabox'] === null) return ['notice' => 'Credenziali IndaBox non presenti sul server: aggiungi i secret INDABOX_MERCHANT_ID e INDABOX_API_KEY e ripubblica lo staging.'];
   try { $n = indaboxCountComune($ctx['indabox'], $is, 'Cirò Marina'); } catch (IndaboxError $e) { return ['notice' => 'Prova collegamento IndaBox non riuscita ('.$is['mode'].'). '.$e->getMessage()]; }
   return ['notice' => 'Collegamento IndaBox riuscito ('.$is['mode'].'): '.$n.' punti IndaBox a Cirò Marina.'];
 }
 $order = tpsShipOrder($ctx, $post['order'] ?? null);
 if ($order === null) return ['notice' => 'Ordine non trovato.'];
 $pdo = ($ctx['pdo'])();
 switch ($act) {
  case 'p_ship_label':
   $row = inpostShipmentsByOrder($pdo, [$order['id']])[$order['id']][(int)($post['parcel_no'] ?? 1)] ?? null;
   if (!$row || $row['status'] !== 'created') return ['notice' => 'Nessuna etichetta per questo pacco.'];
   $file = inpostLabelFile($dir, (string)$row['tracking_number']);
   if (!is_file($file)) {
    if ($ctx['inpost'] === null) return ['notice' => 'Credenziali InPost non presenti sul server.'];
    try { inpostSaveLabel($dir, (string)$row['tracking_number'], inpostLabel($ctx['inpost'], $ss, (string)$row['tracking_number'])); } catch (InpostError $e) { return ['notice' => 'Etichetta non scaricata. '.$e->getMessage()]; }
   }
   return ['notice' => 'Etichetta scaricata.', 'download' => ['name' => 'inpost-'.$row['tracking_number'].'.pdf', 'type' => 'application/pdf', 'body' => (string)file_get_contents($file)]];
  case 'p_ship_create':
  case 'p_ship_create_free':
   // senza riconferma solo se il codice obbligatorio è stato spento nelle impostazioni
   if ($act === 'p_ship_create_free' && $ss['require_totp']) return ['notice' => 'Servono password e codice Authenticator: ricarica la pagina.'];
   if ($m = inpostShipMissing($ss, $ctx['inpost'])) { tpsShipRemember('ship', $order['id'], $post, []); return ['notice' => 'Spedizioni InPost non ancora pronte. Manca: '.implode('; ', $m).'.']; }
   try { $row = inpostShipOrderParcel($pdo, $dir, $ctx['inpost'], $ss, $order, (int)($post['parcel_no'] ?? 1), $post, $who); }
   catch (InpostError $e) { tpsShipRemember('ship', $order['id'], $post, $e->fields); return ['notice' => 'Spedizione non creata. '.$e->getMessage()]; }
   return ['notice' => 'Spedizione creata: tracking '.$row['tracking_number'].'. Scarica l\'etichetta e stampala su A4.'];
  case 'p_ibx_submit':
  case 'p_ibx_submit_free':
   if ($act === 'p_ibx_submit_free' && $is['require_totp']) return ['notice' => 'Servono password e codice Authenticator: ricarica la pagina.'];
   if ($ctx['indabox'] === null) return ['notice' => 'Credenziali IndaBox non presenti sul server.'];
   try { $row = indaboxSubmitOrder($pdo, $ctx['indabox'], $is, $order, $post, $who); }
   catch (IndaboxError $e) { tpsShipRemember('ibx', $order['id'], $post, $e->fields); return ['notice' => 'Segnalazione a IndaBox non riuscita. '.$e->getMessage()]; }
   return ['notice' => 'Ordine segnalato a IndaBox ('.$row['mode'].'): codice di ritiro '.$row['codice'].'.'];
  case 'p_ibx_status':
   if ($ctx['indabox'] === null) return ['notice' => 'Credenziali IndaBox non presenti sul server.'];
   try { $n = indaboxRefreshStatus($pdo, $ctx['indabox'], $is, [$order['id']]); } catch (IndaboxError $e) { return ['notice' => 'Stato IndaBox non aggiornato. '.$e->getMessage()]; }
   return ['notice' => $n ? 'Stato del ritiro IndaBox aggiornato.' : 'Nessuna segnalazione IndaBox da aggiornare per questo ordine.'];
 }
 return ['notice' => 'Operazione non disponibile.'];
}
