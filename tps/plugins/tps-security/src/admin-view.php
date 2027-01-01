<?php
// TPS Security — riquadro del pannello (Amministratore Tecnico → Sicurezza).
// Richiede: $tpsSecurity (TpsSecurity|null) e gli helper del Core e(), te(), formStart(), field(), action().
if (!isset($view) || $view !== 'dashboard' || ($_SESSION['auth'] ?? false) !== true) { http_response_code(404); exit; }
$sec = $tpsSecurity ?? null;
?>
<section class="panel profile-forms" id="tps-security"><h2>TPS Security — AntiSpam <small>v<?=e(TpsSecurity::VERSION)?></small></h2>
<?php if (isset($_SESSION['tps_security_notice'])): ?><p role="status"><?=e($_SESSION['tps_security_notice'])?></p><?php unset($_SESSION['tps_security_notice']); endif; ?>
<?php if (!$sec): ?><p role="alert"><?=te('Modulo non disponibile: controlla la cartella privata dell\'installazione.')?></p></section><?php return; endif;
$c = $sec->config(); $ready = $sec->ready(); ?>
<p><?=te('Cloudflare Turnstile in modalità Managed: blocca i robot senza enigmi per le persone. Ogni servizio si attiva separatamente; i token sono verificati sul server e accettati una sola volta.')?></p>
<dl class="health">
<div><dt><?=te('Chiavi')?></dt><dd class="<?=$ready?'ok':''?>"><?=$ready?e(te('Salvate').' · site key '.substr($c['site_key'],0,10).'…'):te('Non configurate')?></dd></div>
<div><dt><?=te('Domini autorizzati')?></dt><dd><?=e(implode(', ', $sec->domains()))?></dd></div>
<?php foreach (TpsSecurity::SERVICES as $name => $meta): ?><div><dt><?=te($meta['label'])?></dt><dd class="<?=$sec->enabled($name)?'ok':''?>"><?=$sec->enabled($name)?te('Protetto'):te('Non protetto')?></dd></div><?php endforeach; ?>
<?php if ($c['verified_at'] !== ''): ?><div><dt><?=te('Ultima verifica')?></dt><dd><?=e($c['verified_at'])?> UTC</dd></div><?php endif; ?>
</dl>

<h3>1. <?=te('Chiavi e domini')?></h3>
<p><?=te('Cloudflare → Turnstile → Aggiungi widget, modalità "Managed". Puoi usare lo stesso widget su più domini: aggiungili sia in Cloudflare sia qui (uno per riga). Salvare chiavi nuove spegne le protezioni finché non completi la verifica.')?></p>
<p><a href="https://dash.cloudflare.com/?to=/:account/turnstile" target="_blank" rel="noopener noreferrer"><?=te('Apri Cloudflare Turnstile')?> ↗</a> · <a href="https://developers.cloudflare.com/turnstile/get-started/widget-management/dashboard/" target="_blank" rel="noopener noreferrer"><?=te('Guida ufficiale (in inglese)')?> ↗</a></p>
<?php formStart(); ?>
<label>Site Key<input name="site_key" required maxlength="80" autocomplete="off" value="<?=e($c['site_key'])?>"></label>
<label>Secret Key<input name="secret_key" type="password" maxlength="100" autocomplete="off"<?=$ready?' placeholder="'.e(te('salvata: lascia vuoto per non cambiarla')).'"':' required'?>></label>
<label><?=te('Domini autorizzati (vuoto = solo questo sito)')?><textarea name="domains" rows="3" maxlength="2000"><?=e(implode("\n", $c['domains']))?></textarea></label>
<?php field('current_password','Password attuale','password','current-password'); field('otp','Codice Authenticator attuale','text','one-time-code'); action('tps_security_keys','Salva chiavi e domini'); ?>

<?php if ($ready): ?>
<h3>2. <?=te('Servizi protetti')?></h3>
<p><?=te('Scegli i servizi e completa il controllo: le protezioni si salvano solo se Cloudflare conferma, così chiavi o domini sbagliati non chiudono fuori nessuno.')?></p>
<?php formStart(); foreach (TpsSecurity::SERVICES as $name => $meta): ?>
<label class="staff-check"><input type="checkbox" name="service_<?=e($name)?>" value="1"<?=$sec->enabled($name)?' checked':''?>> <?=te($meta['label'])?></label>
<?php endforeach; ?>
<?=$sec->widget('tps_security_test')?>
<?php field('current_password','Password attuale','password','current-password'); field('otp','Codice Authenticator attuale','text','one-time-code'); action('tps_security_activate','Verifica e salva servizi'); ?>
<?php if (array_filter($c['services'])): formStart(); field('current_password','Password attuale','password','current-password'); field('otp','Codice Authenticator attuale','text','one-time-code'); action('tps_security_disable','Disattiva tutte le protezioni'); endif; ?>
<?php endif; ?>
<p><small><?=te('Se Cloudflare non risponde: accesso e recupero password restano consentiti (password e codice Authenticator sono comunque obbligatori) e l\'evento va nel registro; gli altri servizi vengono bloccati.')?></small></p>
</section>
