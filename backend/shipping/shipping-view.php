<?php
// Vista della sezione Logistica: spedizioni InPost (inclusa da operational-view.php, variabile $shippingView da shipViewData()).
$sv = $shippingView; $ss = $sv['settings']; $sf = $sv['form'];
$ibx = $sv['ibx'] ?? ['settings' => indaboxDefaults(), 'cred' => false, 'rows' => [], 'points' => []]; $is = $ibx['settings'];
$shipErr = function (string $form, string $field, ?string $order = null) use ($sf): string {
 if (!$sf || ($sf['form'] ?? '') !== $form || ($order !== null && ($sf['order'] ?? '') !== $order) || empty($sf['errors'][$field])) return '';
 return ' <strong class="field-error" role="alert">'.e(implode(', ', (array)$sf['errors'][$field])).'</strong>';
};
$shipVal = function (string $form, string $field, string $default, ?string $order = null) use ($sf): string {
 if ($sf && ($sf['form'] ?? '') === $form && ($order === null || ($sf['order'] ?? '') === $order) && is_string($sf['input'][$field] ?? null)) return $sf['input'][$field];
 return $default;
};
$packSizes = array_column(commerceCatalog()['packs'], 'size', 'id');
$sizeLabel = ['S' => 'S · 8×38×64 cm', 'M' => 'M · 19×38×64 cm', 'L' => 'L · 41×38×64 cm (39 cm verso l\'estero)'];
?>
<section class="panel">
 <h2>Spedizioni InPost</h2>
 <?php if ($sv['missing']): ?>
  <p role="status"><strong>Non ancora pronte.</strong> Manca: <?=e(implode('; ', $sv['missing']))?>.</p>
 <?php else: ?>
  <p role="status"><strong>Pronte.</strong> Ogni spedizione creata è <strong>reale e fatturata</strong> da InPost<?=$ss['require_totp'] ? ' e chiede il codice Authenticator' : ''?>. Una spedizione per pacco; l'etichetta PDF A4 si stampa con la laser.</p>
 <?php endif; ?>
 <?php if (!$sv['orders']): ?>
  <p>Nessun ordine pagato da spedire.</p>
 <?php else: foreach ($sv['orders'] as $o):
  $oid = $o['id']; $ships = $sv['shipments'][$oid] ?? [];
  $pickupId = commercePickupId((string)$o['locker']);
  $names = preg_split('/\s+/u', trim((string)$o['payer_name']), 2) ?: ['', ''];
  $size = INPOST_PACK_SIZE[$packSizes[$o['pack_id']] ?? 'XL'] ?? 'L';
  $next = 1; foreach ($ships as $n => $r) if ($r['status'] === 'created') $next = max($next, $n + 1);
 ?>
  <article class="panel" id="ordine-<?=e($oid)?>">
   <h3><?=e($o['pack_name'])?> · <?=e($o['country'])?> · <?=e($o['created_at'])?> UTC</h3>
   <p>Punto: <?=e((string)$o['locker'])?> · Cellulare: <?=e((string)$o['phone'])?> · Cliente: <?=e(trim($o['payer_name'].' '.$o['payer_email']))?></p>
   <?php if (str_starts_with($pickupId, INDABOX_PREFIX)): $ir = $ibx['rows'][$oid] ?? null; $ip = $ibx['points'][$oid] ?? null; ?>
    <p><strong>Punto IndaBox</strong> (<?=e($pickupId)?>): spedisci il pacco con il corriere a questo indirizzo, intestato al cliente presso il punto:<br>
     <?php if ($ip): ?><?=e($ip[1])?>, <?=e($ip[4])?>, <?=e($ip[5])?> <?=e($ip[6])?><?=$ip[7] !== '' ? ' · '.e($ip[7]) : ''?><?php else: ?><?=e((string)$o['locker'])?> <em>(dettagli del punto non più in cache: verifica su indabox.it)</em><?php endif; ?></p>
    <p>Quando il pacco è partito, segnalalo a IndaBox: il cliente riceverà il codice per ritirarlo.</p>
    <?php if ($ir && $ir['status'] === 'submitted'): ?>
     <p>Segnalato a IndaBox (<?=e($ir['mode'])?>): codice di ritiro <code><?=e((string)$ir['codice'])?></code> · stato <strong><?=e((string)($ir['pickup_state'] ?? 'in attesa'))?></strong> · da <?=e($ir['created_by'])?>.</p>
     <?php formStart(); ?><input type="hidden" name="order" value="<?=e($oid)?>"><?php action('ship_ibx_status', 'Aggiorna stato IndaBox'); ?>
    <?php endif; ?>
    <?php if (!$ir || $ir['status'] !== 'submitted' || $ir['mode'] !== $is['mode']): ?>
     <?php if ($ir && $ir['status'] === 'failed'): ?><p><strong>Segnalazione non riuscita</strong>: <?=e((string)$ir['error'])?>. Correggi e riprova.</p><?php endif; ?>
     <details<?=($sf['form'] ?? '') === 'ibx' && ($sf['order'] ?? '') === $oid ? ' open' : ''?>>
      <summary>Segnala a IndaBox (<?=e($is['mode'])?>)</summary>
      <?php formStart(); ?>
       <input type="hidden" name="order" value="<?=e($oid)?>">
       <label>Nome <input name="first_name" required maxlength="60" value="<?=e($shipVal('ibx', 'first_name', (string)($names[0] ?? ''), $oid))?>"></label><?=$shipErr('ibx', 'first_name', $oid)?>
       <label>Cognome <input name="last_name" required maxlength="60" value="<?=e($shipVal('ibx', 'last_name', (string)($names[1] ?? ''), $oid))?>"></label><?=$shipErr('ibx', 'last_name', $oid)?>
       <label>Email <input type="email" name="email" required value="<?=e($shipVal('ibx', 'email', (string)$o['payer_email'], $oid))?>"></label><?=$shipErr('ibx', 'email', $oid)?>
       <label>Cellulare (per l'SMS IndaBox) <input name="mobile" value="<?=e($shipVal('ibx', 'mobile', (string)$o['phone'], $oid))?>"></label><?=$shipErr('ibx', 'mobile', $oid)?>
       <label>Valore della merce (€, max 500) <input name="value" required inputmode="decimal" value="<?=e($shipVal('ibx', 'value', isset($o['amount_cents']) ? number_format($o['amount_cents'] / 100, 2, ',', '') : '', $oid))?>"></label><?=$shipErr('ibx', 'value', $oid)?>
       <?php if ($is['require_totp']): ?><label>Codice Authenticator <input name="otp" required inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6"></label><?=$shipErr('ibx', 'otp', $oid)?><?php endif; ?>
       <?=$shipErr('ibx', 'order', $oid)?>
      <?php action('ship_ibx_submit', $is['mode'] === 'production' ? 'Segnala a IndaBox (reale, consuma un credito)' : 'Segnala a IndaBox (prova in sandbox)'); ?>
     </details>
    <?php endif; ?>
   <?php else: ?>
   <?php foreach ($ships as $n => $r): ?>
    <p>Pacco <?=(int)$n?>:
     <?php if ($r['status'] === 'created'): ?>
      <strong>spedizione creata</strong>, tracking <code><?=e((string)$r['tracking_number'])?></code> (<?=e($r['size'])?>, <?=e(number_format($r['weight_g'] / 1000, 2, ',', '.'))?> kg, punto <?=e($r['point_id'])?>, da <?=e($r['created_by'])?>).
      <?php formStart(); ?><input type="hidden" name="order" value="<?=e($oid)?>"><input type="hidden" name="parcel_no" value="<?=(int)$n?>"><?php action('ship_label', 'Etichetta PDF'); ?>
     <?php else: ?>
      <strong><?=$r['status'] === 'failed' ? 'non riuscita' : 'in sospeso'?></strong><?=$r['error'] ? ': '.e($r['error']) : ''?>. Riprova qui sotto: InPost riconosce il tentativo e non crea doppioni.
     <?php endif; ?>
    </p>
   <?php endforeach; ?>
   <?php if ($next <= 2): ?>
    <details<?=($sf['order'] ?? '') === $oid ? ' open' : ''?>>
     <summary>Crea spedizione InPost — pacco <?=$next?></summary>
     <?php formStart(); ?>
      <input type="hidden" name="order" value="<?=e($oid)?>">
      <input type="hidden" name="parcel_no" value="<?=$next?>">
      <fieldset><legend>Destinatario</legend>
       <label>Nome <input name="first_name" required maxlength="60" value="<?=e($shipVal('ship', 'first_name', (string)($names[0] ?? ''), $oid))?>"></label><?=$shipErr('ship', 'first_name', $oid)?>
       <label>Cognome <input name="last_name" required maxlength="60" value="<?=e($shipVal('ship', 'last_name', (string)($names[1] ?? ''), $oid))?>"></label><?=$shipErr('ship', 'last_name', $oid)?>
       <label>Email <input type="email" name="email" required value="<?=e($shipVal('ship', 'email', (string)$o['payer_email'], $oid))?>"></label><?=$shipErr('ship', 'email', $oid)?>
       <label>Cellulare <input name="phone" required value="<?=e($shipVal('ship', 'phone', (string)$o['phone'], $oid))?>"></label><?=$shipErr('ship', 'phone', $oid)?>
      </fieldset>
      <fieldset><legend>Pacco</legend>
       <label>Codice punto di ritiro <input name="point_id" required maxlength="40" value="<?=e($shipVal('ship', 'point_id', $pickupId, $oid))?>"></label><?=$shipErr('ship', 'point_id', $oid)?>
       <label>Taglia <select name="size"><?php foreach ($sizeLabel as $k => $lbl): ?><option value="<?=$k?>"<?=$shipVal('ship', 'size', $size, $oid) === $k ? ' selected' : ''?>><?=e($lbl)?></option><?php endforeach; ?></select></label><?=$shipErr('ship', 'size', $oid)?>
       <label>Peso (kg, imballo compreso) <input name="weight_kg" required inputmode="decimal" value="<?=e($shipVal('ship', 'weight_kg', '', $oid))?>"></label><?=$shipErr('ship', 'weight_kg', $oid)?>
      </fieldset>
      <?php if ($ss['require_totp']): ?><label>Codice Authenticator <input name="otp" required inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6"></label><?=$shipErr('ship', 'otp', $oid)?><?php endif; ?>
      <?php foreach (['country', 'order'] as $f) echo $shipErr('ship', $f, $oid); ?>
      <?php if ($sf && ($sf['order'] ?? '') === $oid) foreach ($sf['errors'] as $k => $v) if (!in_array($k, ['first_name', 'last_name', 'email', 'phone', 'point_id', 'size', 'weight_kg', 'otp', 'country', 'order'], true)) echo '<p class="field-error" role="alert">'.e($k.': '.implode(', ', (array)$v)).'</p>'; ?>
     <?php action('ship_create', 'Crea spedizione (reale, a pagamento)'); ?>
    </details>
   <?php endif; ?>
   <?php endif; ?>
  </article>
 <?php endforeach; endif; ?>
</section>

<section class="panel profile-forms">
 <h2>Impostazioni InPost</h2>
 <p>Collegamento: <?=$sv['cred'] ? 'credenziali presenti sul server ('.e($sv['api']).')' : '<strong>credenziali non presenti</strong> (secret INPOST_GLOBAL_ID / INPOST_GLOBAL_KEY)'?>.
  Organizzazione: <?=$ss['organization_id'] !== '' ? '<code>'.e($ss['organization_id']).'</code>' : 'non ancora impostata'?>.
  <?php if ($ss['changed_at']): ?>Ultima modifica: <?=e($ss['changed_at'])?> UTC<?=$ss['changed_by'] ? ' da '.e($ss['changed_by']) : ''?>.<?php endif; ?></p>
 <?php if ($sv['orgs'] !== null): ?>
  <ul><?php foreach ($sv['orgs'] as $org): ?><li><code><?=e($org['id'])?></code> — <?=e($org['name'])?> (<?=e($org['type'])?>, <?=e($org['status'])?>, <?=e($org['region'])?>)</li><?php endforeach; ?></ul>
 <?php endif; ?>
 <?php formStart(); ?><p>Prova collegamento: chiede un token e legge le organizzazioni dell'account. Non crea spedizioni.</p><?php action('ship_test', 'Prova collegamento InPost'); ?>
 <?php formStart(); $sendr = $ss['sender']; ?>
  <fieldset><legend>Mittente</legend>
   <?php foreach (['company' => 'Ragione sociale (facoltativa)', 'first_name' => 'Nome', 'last_name' => 'Cognome', 'email' => 'Email', 'phone' => 'Cellulare'] as $k => $lbl): ?>
    <label><?=e($lbl)?> <input name="sender_<?=$k?>"<?=$k === 'company' ? '' : ' required'?><?=$k === 'email' ? ' type="email"' : ''?> value="<?=e($shipVal('settings', 'sender_'.$k, (string)$sendr[$k]))?>"></label><?=$shipErr('settings', 'sender_'.$k)?>
   <?php endforeach; ?>
  </fieldset>
  <fieldset><legend>Partenza dei pacchi</legend>
   <label><input type="radio" name="origin" value="PUDO"<?=$ss['origin'] === 'PUDO' ? ' checked' : ''?>> Li porto a un InPost Point</label>
   <label><input type="radio" name="origin" value="HUB"<?=$ss['origin'] === 'HUB' ? ' checked' : ''?>> Ritiro InPost in magazzino</label>
  </fieldset>
  <fieldset><legend>Paesi di destinazione abilitati</legend>
   <?php foreach (INPOST_DESTINATIONS as $cc): ?><label><input type="checkbox" name="destinations[]" value="<?=$cc?>"<?=in_array($cc, $ss['destinations'], true) ? ' checked' : ''?>> <?=$cc?><?=$cc === 'PL' ? ' (solo quando InPost conferma la tratta Italia → Polonia)' : ''?></label><?php endforeach; ?>
  </fieldset>
  <fieldset><legend>Permessi InPost usati dal sito</legend>
   <p>Sul Merchant Portal l'app può avere tutti i permessi: qui scegli quali chiede davvero il sito.</p>
   <?php foreach (INPOST_SCOPES as $k => [$scope, $lbl]): ?><label><input type="checkbox" name="scopes[]" value="<?=$k?>"<?=in_array($k, $ss['scopes'], true) ? ' checked' : ''?>> <?=e($lbl)?> <code><?=e($scope)?></code></label><?php endforeach; ?>
  </fieldset>
  <fieldset><legend>Sicurezza</legend>
   <label><input type="checkbox" name="require_totp" value="1"<?=$ss['require_totp'] ? ' checked' : ''?>> Codice Authenticator obbligatorio per ogni spedizione (fase di test)</label>
   <label>ID organizzazione (facoltativo, lo compila "Prova collegamento") <input name="organization_id" maxlength="255" value="<?=e($shipVal('settings', 'organization_id', $ss['organization_id']))?>"></label><?=$shipErr('settings', 'organization_id')?>
  </fieldset>
  <label>Codice Authenticator <input name="otp" required inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6"></label><?=$shipErr('settings', 'otp')?>
 <?php action('ship_settings_save', 'Salva impostazioni InPost'); ?>
</section>

<section class="panel profile-forms">
 <h2>Impostazioni IndaBox</h2>
 <p>Punti di ritiro IndaBox (bar, edicole, negozi) nella mappa del checkout, solo in Italia.
  Stato: <strong><?=$is['enabled'] && $ibx['cred'] ? 'visibili ai clienti' : 'non visibili ai clienti'?></strong>
  · credenziali <?=$ibx['cred'] ? 'presenti sul server' : '<strong>non presenti</strong> (secret INDABOX_MERCHANT_ID / INDABOX_API_KEY)'?>
  · ambiente <strong><?=e($is['mode'])?></strong>.
  <?php if ($is['changed_at']): ?>Ultima modifica: <?=e($is['changed_at'])?> UTC<?=$is['changed_by'] ? ' da '.e($is['changed_by']) : ''?>.<?php endif; ?></p>
 <?php formStart(); ?><p>Prova collegamento: conta i punti IndaBox a Cirò Marina, senza segnalare spedizioni.</p><?php action('ship_ibx_test', 'Prova collegamento IndaBox'); ?>
 <?php formStart(); ?>
  <label><input type="checkbox" name="enabled" value="1"<?=$is['enabled'] ? ' checked' : ''?>> Mostra i punti IndaBox al checkout (Italia)</label>
  <fieldset><legend>Ambiente</legend>
   <label><input type="radio" name="mode" value="sandbox"<?=$is['mode'] === 'sandbox' ? ' checked' : ''?>> Sandbox (prove, nessun effetto reale)</label>
   <label><input type="radio" name="mode" value="production"<?=$is['mode'] === 'production' ? ' checked' : ''?>> Produzione (solo dopo il contratto firmato con IndaBox)</label>
  </fieldset><?=$shipErr('ibx_settings', 'mode')?>
  <label>Raggio di ricerca dei punti (km, 1–50) <input name="radius_km" required inputmode="numeric" value="<?=e($shipVal('ibx_settings', 'radius_km', (string)$is['radius_km']))?>"></label><?=$shipErr('ibx_settings', 'radius_km')?>
  <label><input type="checkbox" name="require_totp" value="1"<?=$is['require_totp'] ? ' checked' : ''?>> Codice Authenticator obbligatorio per ogni segnalazione</label>
  <label>Codice Authenticator <input name="otp" required inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6"></label><?=$shipErr('ibx_settings', 'otp')?>
 <?php action('ship_ibx_settings_save', 'Salva impostazioni IndaBox'); ?>
</section>
