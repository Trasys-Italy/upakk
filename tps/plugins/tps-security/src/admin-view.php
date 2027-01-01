<?php
// TPS Security — riquadro del pannello (Amministratore Tecnico → Sicurezza).
// Richiede: $tpsSecurity (TpsSecurity|null) e gli helper del Core e(), te(), formStart(), field(), action().
if (!isset($view) || $view !== 'dashboard' || ($_SESSION['auth'] ?? false) !== true) { http_response_code(404); exit; }
$sec = $tpsSecurity ?? null;
?>
<section class="panel profile-forms" id="tps-security"><h2>TPS Security — AntiSpam <small>v<?=e(TpsSecurity::VERSION)?></small></h2>
<?php if (isset($_SESSION['tps_security_notice'])): ?><p role="status"><?=e($_SESSION['tps_security_notice'])?></p><?php unset($_SESSION['tps_security_notice']); endif; ?>
<?php if (!$sec): ?><p role="alert"><?=te('Modulo non disponibile: controlla la cartella privata dell\'installazione.')?></p></section><?php return; endif;
$c = $sec->config(); $ready = $sec->ready(); $connected = TpsSecurity::connected(); ?>
<p><?=te('Cloudflare Turnstile in modalità Managed: blocca i robot senza enigmi per le persone. Ogni servizio si attiva separatamente; i token sono verificati sul server e accettati una sola volta.')?></p>
<dl class="health">
<div><dt><?=te('Chiavi')?></dt><dd class="<?=$ready?'ok':''?>"><?=$ready?e(te('Salvate').' · site key '.substr($c['site_key'],0,10).'…'):te('Non configurate')?></dd></div>
<div><dt><?=te('Domini autorizzati')?></dt><dd><?=e(implode(', ', $sec->domains()))?></dd></div>
<?php $on = array_map(fn($n) => te(TpsSecurity::SERVICES[$n]['label']), array_values(array_filter($connected, fn($n) => $sec->enabled($n)))); ?><div><dt><?=te('Servizi protetti')?></dt><dd class="<?=$on?'ok':''?>"><?=$on?implode(', ', $on):te('Nessuno')?></dd></div>
<?php if ($c['verified_at'] !== ''): ?><div><dt><?=te('Ultima verifica')?></dt><dd><?=e($c['verified_at'])?> UTC</dd></div><?php endif; ?>
</dl>

<p><a href="https://dash.cloudflare.com/?to=/:account/turnstile" target="_blank" rel="noopener noreferrer"><?=te('Apri Cloudflare Turnstile')?> ↗</a> · <a href="https://developers.cloudflare.com/turnstile/get-started/widget-management/dashboard/" target="_blank" rel="noopener noreferrer"><?=te('Guida ufficiale (in inglese)')?> ↗</a></p>
<?php formStart(); ?>
<h3>1. <?=te('Chiavi e domini')?></h3>
<p><?=te('Cloudflare → Turnstile → Aggiungi widget, modalità "Managed". Puoi usare lo stesso widget su più domini: aggiungili sia in Cloudflare sia qui (uno per riga).')?></p>
<label>Site Key<input name="site_key" required maxlength="80" autocomplete="off" value="<?=e($c['site_key'])?>"></label>
<label>Secret Key<input name="secret_key" type="password" maxlength="100" autocomplete="off"<?=$ready?' placeholder="'.e(te('salvata: lascia vuoto per non cambiarla')).'"':' required'?>></label>
<label><?=te('Domini autorizzati (vuoto = solo questo sito)')?><textarea name="domains" rows="3" maxlength="2000"><?=e(implode("\n", $c['domains']))?></textarea></label>
<h3>2. <?=te('Servizi protetti')?></h3>
<p><?=te('Togli tutte le spunte e salva per spegnere le protezioni.')?></p>
<?php foreach (TpsSecurity::SERVICES as $name => $meta): $has = in_array($name, $connected, true); ?>
<label class="staff-check"><input type="checkbox" name="service_<?=e($name)?>" value="1"<?=$has?($sec->enabled($name)?' checked':''):' disabled'?>> <?=te($meta['label'])?><?php if (!$has): ?> <small>(<?=te('nessun modulo collegato in questo sito')?>)</small><?php endif; ?></label>
<?php endforeach; ?>
<h3>3. <?=te('Controllo e salvataggio')?></h3>
<p><?=te('Il controllo Cloudflare prova le chiavi scritte qui sopra. Le protezioni si accendono solo se riesce, così un errore non chiude fuori nessuno.')?></p>
<div id="tps-security-check" data-sitekey="<?=e($c['site_key'])?>"></div>
<p id="tps-security-check-status" role="status" data-empty="<?=te('Scrivi la Site Key: il controllo compare qui.')?>" data-wait="<?=te('Controllo in corso…')?>" data-ok="<?=te('Controllo completato: ora puoi salvare.')?>" data-key="<?=te('Cloudflare non riconosce questa Site Key: controllala.')?>" data-domain="<?=te('Questo dominio manca nel widget su Cloudflare: aggiungilo lì, poi ricarica la pagina.')?>" data-error="<?=te('Controllo non riuscito: ricarica la pagina e riprova.')?>" data-block="<?=te('Aspetta che il controllo sia completo, oppure togli le spunte ai servizi per salvare solo chiavi e domini.')?>"></p>
<noscript><p role="alert"><?=te('Per attivare le protezioni serve JavaScript.')?></p></noscript>
<?php field('current_password','Password attuale','password','current-password'); field('otp','Codice Authenticator attuale','text','one-time-code'); action('tps_security_save','Salva tutto'); ?>
<script defer src="./tps-security-v1.js"></script>
<p><small><?=te('Se Cloudflare non risponde: accesso e recupero password restano consentiti (password e codice Authenticator sono comunque obbligatori) e l\'evento va nel registro; gli altri servizi vengono bloccati.')?></small></p>
</section>
