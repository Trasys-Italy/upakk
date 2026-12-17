<?php
declare(strict_types=1);
// TPS Social & Ads — sezione "Social e Ads" della dashboard operativa: panoramica (canali, fasi, prerequisiti, CRM),
// collegamenti agli account (password + Authenticator), regole di spesa, registro.

function tpsSocE(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function tpsSocTime(?string $utc): string
{
    if (!$utc) return '—';
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Rome'))->format('d/m/Y H:i');
}

function tpsSocMoney(int $cents, string $cur = 'EUR'): string { return number_format($cents / 100, 2, ',', '.') . ' ' . ($cur === 'EUR' ? '€' : $cur); }

function tpsSocForm(array $user, string $action, string $inner, string $button, bool $reauth = false): string
{
    $auth = $reauth ? '<label>Password attuale <input type="password" name="current_password" autocomplete="current-password" required maxlength="256"></label>'
        . '<label>Codice Authenticator <input name="otp" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" required maxlength="6"></label>' : '';
    return '<form method="post" action="./" class="profile-forms"><input type="hidden" name="csrf" value="' . tpsSocE($user['csrf'] ?? '') . '"><input type="hidden" name="section" value="social">'
        . $inner . $auth . '<button name="action" value="' . tpsSocE($action) . '">' . tpsSocE($button) . '</button></form>';
}

function tpsSocTabs(string $tab, array $user): string
{
    $tabs = ['panoramica' => 'Panoramica', 'post' => 'Post'];
    if (($user['can'])('ads.draft') || ($user['can'])('ads.spend.approve')) $tabs['sponsorizzate'] = 'Sponsorizzate';
    if (($user['can'])('social.connect')) $tabs += ['connessioni' => 'Collegamenti', 'spesa' => 'Regole di spesa', 'registro' => 'Registro'];
    elseif (($user['can'])('ads.spend.approve')) $tabs += ['spesa' => 'Regole di spesa'];
    $out = '<nav class="panel" aria-label="Social e Ads" style="display:flex;gap:16px;flex-wrap:wrap">';
    foreach ($tabs as $id => $label) $out .= '<a href="?section=social&amp;tab=' . $id . '"' . ($tab === $id ? ' aria-current="page" style="font-weight:bold"' : '') . '>' . tpsSocE($label) . '</a>';
    return $out . '</nav>';
}

/** @param ?callable():array $crmStats servizio crm.stats del plugin TPS CRM, se acceso */
function tpsSocOpRender(TpsSocialEngine $e, array $q, array $user, ?callable $crmStats): string
{
    $s = $e->store;
    $tab = (string)($q['tab'] ?? 'panoramica');
    $ads = ($user['can'])('ads.draft') || ($user['can'])('ads.spend.approve');
    $allowed = ['panoramica' => true, 'post' => true, 'sponsorizzate' => $ads, 'connessioni' => ($user['can'])('social.connect'), 'registro' => ($user['can'])('social.connect'), 'spesa' => ($user['can'])('social.connect') || ($user['can'])('ads.spend.approve')];
    if (empty($allowed[$tab])) $tab = 'panoramica';
    $body = match ($tab) {
        'post' => isset($q['id']) || isset($q['nuovo']) ? tpsSocPostForm($e, $q, $user) : tpsSocPosts($e, $user),
        'sponsorizzate' => isset($q['id']) || isset($q['post']) ? tpsSocAdForm($e, $q, $user) : tpsSocAds($e, $user),
        'connessioni' => tpsSocConnections($s, $user),
        'spesa' => tpsSocSpend($s, $user, $e),
        'registro' => tpsSocAudit($s, $user),
        default => tpsSocOverview($s, $crmStats),
    };
    return '<section class="panel"><h2>Social e Ads · Trasys Radar</h2><p>Dal prodotto o dalla pagina al cliente: pubblicazione sui social, sponsorizzazioni con spesa approvata, lead nel CRM, risultati. '
        . 'Disponibili: <strong>post su Facebook e Instagram</strong> (S1) e <strong>sponsorizzate Meta</strong> (S4), con il CRM. Lead Ads, WhatsApp e TikTok arrivano con le fasi S2, S3 e S5.</p></section>'
        . tpsSocTabs($tab, $user) . $body;
}

function tpsSocSel(array $opts, string $cur): string { $o = ''; foreach ($opts as $k => $v) $o .= '<option value="' . tpsSocE($k) . '"' . ((string)$k === $cur ? ' selected' : '') . '>' . tpsSocE($v) . '</option>'; return $o; }
function tpsSocLocal(?string $utc): string { return $utc ? (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Rome'))->format('Y-m-d\TH:i') : ''; }

function tpsSocPosts(TpsSocialEngine $e, array $user): string
{
    $rows = '';
    foreach ($e->posts(100) as $p) {
        $rows .= '<tr><td><a href="?section=social&amp;tab=post&amp;id=' . (int)$p['id'] . '">' . tpsSocE($p['title']) . '</a></td><td>' . tpsSocE(str_replace(',', ', ', $p['channels'])) . '</td><td>' . tpsSocE(TpsSocialEngine::POST_STATUS[$p['status']] ?? $p['status']) . '</td>'
            . '<td>' . tpsSocE($p['schedule_at'] ? tpsSocTime($p['schedule_at']) : 'subito dopo l\'approvazione') . '</td><td>' . tpsSocE(tpsSocTime($p['updated_at'])) . '</td></tr>';
    }
    if ($rows === '') $rows = '<tr><td colspan="5">Ancora nessun post.</td></tr>';
    return '<section class="panel"><h2>Post</h2>' . (($user['can'])('social.compose') ? '<p><a href="?section=social&amp;tab=post&amp;nuovo=1">+ Nuovo post</a></p>' : '')
        . '<p>Flusso: bozza → approvazione (chi ha il permesso di pubblicare) → pubblicazione all\'ora scelta. Modificare un post approvato lo riporta in bozza. '
        . 'I link ricevono da soli gli UTM per canale (<code>utm_source</code>, <code>utm_medium=social</code>, <code>utm_campaign</code>).</p>'
        . '<div class="audit-scroll"><table><thead><tr><th>Post</th><th>Canali</th><th>Stato</th><th>Pubblicazione</th><th>Aggiornato</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
}

function tpsSocPostForm(TpsSocialEngine $e, array $q, array $user): string
{
    $p = isset($q['id']) ? $e->post((int)$q['id']) : ['id' => 0, 'title' => '', 'link' => '', 'image_url' => '', 'campaign' => '', 'messages' => [], 'channels' => ['facebook'], 'status' => 'draft', 'schedule_at' => null, 'jobs' => []];
    $edit = in_array($p['status'], ['draft', 'approved', 'failed'], true) && ($user['can'])('social.compose');
    $out = '<section class="panel"><p><a href="?section=social&amp;tab=post">← Tutti i post</a></p><h2>' . ($p['id'] ? tpsSocE($p['title']) . ' <small>· ' . tpsSocE(TpsSocialEngine::POST_STATUS[$p['status']] ?? $p['status']) . '</small>' : 'Nuovo post') . '</h2>';
    if ($p['jobs']) {
        $out .= '<ul>';
        foreach ($p['jobs'] as $j) $out .= '<li><strong>' . tpsSocE(TpsSocialEngine::POST_CHANNELS[$j['channel']] ?? $j['channel']) . '</strong>: '
            . tpsSocE(['queued' => 'in coda (' . tpsSocTime($j['next_at']) . ')', 'running' => 'in pubblicazione', 'done' => 'pubblicato il ' . tpsSocTime($j['done_at']), 'error' => 'errore'][$j['status']] ?? $j['status'])
            . ($j['permalink'] !== '' ? ' · <a href="' . tpsSocE($j['permalink']) . '" target="_blank" rel="noopener">apri</a>' : '') . ($j['last_error'] !== '' ? ' · <small>' . tpsSocE($j['last_error']) . '</small>' : '') . '</li>';
        $out .= '</ul>';
    }
    if ($edit) {
        $ch = '';
        foreach (TpsSocialEngine::POST_CHANNELS as $c => $label) $ch .= '<label class="staff-check"><input type="checkbox" name="channels[]" value="' . $c . '"' . (in_array($c, $p['channels'], true) ? ' checked' : '') . '> ' . tpsSocE($label) . '</label>';
        $out .= tpsSocForm($user, 'p_soc_post_save', '<input type="hidden" name="id" value="' . (int)$p['id'] . '">'
            . '<label>Titolo interno <input name="title" maxlength="120" required value="' . tpsSocE($p['title']) . '"></label>'
            . '<label>Pagina del sito da promuovere (prodotto, pacco, ricetta, articolo) <input type="url" name="link" maxlength="400" required placeholder="https://www.esempio.it/…" value="' . tpsSocE($p['link']) . '"></label>'
            . '<label>Foto (https, JPEG per Instagram) <input type="url" name="image_url" maxlength="490" value="' . tpsSocE($p['image_url']) . '"></label>'
            . '<fieldset><legend>Canali</legend>' . $ch . '</fieldset>'
            . '<label>Testo per Facebook <textarea name="msg_facebook" rows="5" maxlength="63206">' . tpsSocE($p['messages']['facebook'] ?? '') . '</textarea></label>'
            . '<label>Testo per Instagram (il link non è cliccabile: scrivi "link in bio" o il nome della pagina) <textarea name="msg_instagram" rows="5" maxlength="2200">' . tpsSocE($p['messages']['instagram'] ?? '') . '</textarea></label>'
            . '<label>Codice campagna (UTM) <input name="campaign" maxlength="60" placeholder="es. natale-pacco-xl" value="' . tpsSocE($p['campaign']) . '"></label>'
            . '<label>Pubblica il (vuoto = subito dopo l\'approvazione) <input type="datetime-local" name="schedule_at" value="' . tpsSocE(tpsSocLocal($p['schedule_at'])) . '"></label>'
            . '<p><small>Solo contenuti di questo sito: niente prodotti, marchi o foto di altre aziende.</small></p>', $p['id'] ? 'Salva (torna in bozza)' : 'Crea bozza');
    }
    if ($p['id'] && ($user['can'])('social.publish')) {
        $hid = '<input type="hidden" name="id" value="' . (int)$p['id'] . '">';
        if ($p['status'] === 'draft') $out .= tpsSocForm($user, 'p_soc_post_approve', $hid, 'Approva per la pubblicazione');
        if (in_array($p['status'], ['approved', 'failed'], true)) $out .= tpsSocForm($user, 'p_soc_post_now', $hid, 'Pubblica adesso');
        if (in_array($p['status'], ['draft', 'approved', 'failed'], true)) $out .= tpsSocForm($user, 'p_soc_post_cancel', $hid, 'Annulla il post');
    }
    $fbDone = false;
    foreach ($p['jobs'] as $j) if ($j['channel'] === 'facebook' && $j['status'] === 'done') $fbDone = true;
    if ($fbDone && ($user['can'])('ads.draft')) $out .= '<p><a href="?section=social&amp;tab=sponsorizzate&amp;post=' . (int)$p['id'] . '"><strong>Sponsorizza questo post →</strong></a></p>';
    return $out . '</section>';
}

function tpsSocAds(TpsSocialEngine $e, array $user): string
{
    $p = $e->store->policy();
    $rows = '';
    foreach ($e->ads(100) as $a) {
        $rows .= '<tr><td><a href="?section=social&amp;tab=sponsorizzate&amp;id=' . (int)$a['id'] . '">' . tpsSocE($a['name']) . '</a><br><small>' . tpsSocE($a['post_title']) . '</small></td>'
            . '<td>' . tpsSocE(TpsSocialEngine::AD_STATUS[$a['status']] ?? $a['status']) . '</td><td>' . tpsSocE(tpsSocMoney((int)$a['daily_cents'])) . ' × ' . (int)$a['days'] . ' g = <strong>' . tpsSocE(tpsSocMoney(TpsSocialEngine::totalCents($a))) . '</strong></td>'
            . '<td>' . tpsSocE($a['countries']) . '</td><td>' . tpsSocE(tpsSocMoney((int)$a['spend_cents'])) . ' · ' . (int)$a['clicks'] . ' click</td></tr>';
    }
    if ($rows === '') $rows = '<tr><td colspan="5">Nessuna sponsorizzata. Si parte da un post pubblicato su Facebook: Post → apri il post → "Sponsorizza questo post".</td></tr>';
    return '<section class="panel"><h2>Sponsorizzate</h2><p>Approvate questo mese: <strong>' . tpsSocE(tpsSocMoney($e->monthApprovedCents())) . '</strong> · tetto del Marketing ' . tpsSocE(tpsSocMoney($p['marketing_month_cents'])) . ' · paesi ammessi: <strong>' . tpsSocE(implode(', ', $e->allowedCountries())) . '</strong></p>'
        . '<div class="audit-scroll"><table><thead><tr><th>Sponsorizzata</th><th>Stato</th><th>Budget</th><th>Paesi</th><th>Speso</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
}

function tpsSocAdForm(TpsSocialEngine $e, array $q, array $user): string
{
    $a = isset($q['id']) ? $e->ad((int)$q['id']) : ['id' => 0, 'post_id' => (int)($q['post'] ?? 0), 'name' => '', 'daily_cents' => 500, 'days' => 1, 'countries' => implode(',', $e->allowedCountries()), 'age_min' => 18, 'age_max' => 65, 'status' => 'draft', 'start_at' => null, 'last_error' => '', 'approved_cents' => 0, 'spend_cents' => 0, 'impressions' => 0, 'clicks' => 0, 'insights_at' => null, 'meta_campaign' => ''];
    $post = $e->post((int)$a['post_id']);
    $total = TpsSocialEngine::totalCents($a);
    $out = '<section class="panel"><p><a href="?section=social&amp;tab=sponsorizzate">← Tutte le sponsorizzate</a></p><h2>' . ($a['id'] ? tpsSocE($a['name']) . ' <small>· ' . tpsSocE(TpsSocialEngine::AD_STATUS[$a['status']] ?? $a['status']) . '</small>' : 'Nuova sponsorizzata') . '</h2>'
        . '<p>Post: <a href="?section=social&amp;tab=post&amp;id=' . (int)$post['id'] . '">' . tpsSocE($post['title']) . '</a> · obiettivo: traffico verso <code>' . tpsSocE($post['link']) . '</code></p>';
    if ($a['id']) {
        $out .= '<dl class="health"><div><dt>Totale previsto</dt><dd>' . tpsSocE(tpsSocMoney($total)) . '</dd></div><div><dt>Già approvato</dt><dd>' . tpsSocE(tpsSocMoney((int)$a['approved_cents'])) . '</dd></div>'
            . '<div><dt>Speso</dt><dd>' . tpsSocE(tpsSocMoney((int)$a['spend_cents'])) . '</dd></div><div><dt>Impressioni</dt><dd>' . (int)$a['impressions'] . '</dd></div><div><dt>Click al sito</dt><dd>' . (int)$a['clicks'] . '</dd></div></dl>'
            . ($a['insights_at'] ? '<p><small>Dati Meta del ' . tpsSocE(tpsSocTime($a['insights_at'])) . '</small></p>' : '') . ($a['last_error'] !== '' ? '<p role="alert">' . tpsSocE($a['last_error']) . '</p>' : '');
    }
    $editable = in_array($a['status'], ['draft', 'paused', 'stopped', 'error'], true) && ($user['can'])('ads.draft');
    if ($editable) {
        $cc = '';
        foreach ($e->allowedCountries() as $c) $cc .= '<label class="staff-check"><input type="checkbox" name="countries[]" value="' . tpsSocE($c) . '"' . (in_array($c, explode(',', $a['countries']), true) ? ' checked' : '') . '> ' . tpsSocE($c) . '</label>';
        $out .= tpsSocForm($user, 'p_soc_ad_save', '<input type="hidden" name="id" value="' . (int)$a['id'] . '"><input type="hidden" name="post" value="' . (int)$post['id'] . '">'
            . '<label>Nome <input name="name" maxlength="120" required value="' . tpsSocE($a['name'] ?: $post['title']) . '"></label>'
            . '<label>Budget giornaliero (€) <input type="number" name="daily" min="1" step="0.01" required value="' . number_format((int)$a['daily_cents'] / 100, 2, '.', '') . '"></label>'
            . '<label>Durata (giorni) <input type="number" name="days" min="1" max="90" required value="' . (int)$a['days'] . '"></label>'
            . '<fieldset><legend>Paesi (ammessi dalle regole)</legend>' . $cc . '</fieldset>'
            . '<label>Età da <input type="number" name="age_min" min="18" max="65" value="' . (int)$a['age_min'] . '"></label><label>a <input type="number" name="age_max" min="18" max="65" value="' . (int)$a['age_max'] . '"></label>'
            . '<label>Inizio (vuoto = appena approvata) <input type="datetime-local" name="start" value="' . tpsSocE(tpsSocLocal($a['start_at'])) . '"></label>'
            . ($a['meta_campaign'] !== '' ? '<p><small>La sponsorizzata è già su Meta in pausa: salvando aggiorno anche budget, date e pubblico su Meta.</small></p>' : ''),
            $a['id'] ? 'Salva le modifiche' : 'Crea bozza');
    }
    if ($a['id']) {
        $hid = '<input type="hidden" name="id" value="' . (int)$a['id'] . '">';
        if (in_array($a['status'], ['draft', 'error'], true) && ($user['can'])('ads.draft')) $out .= tpsSocForm($user, 'p_soc_ad_push', $hid, 'Crea su Meta in pausa (nessuna spesa)');
        if (in_array($a['status'], ['paused', 'stopped'], true) && ($user['can'])('ads.spend.approve'))
            $out .= tpsSocForm($user, 'p_soc_ad_approve', $hid . '<p>Approvi una spesa fino a <strong>' . tpsSocE(tpsSocMoney($total)) . '</strong> (' . tpsSocE(tpsSocMoney((int)$a['daily_cents'])) . ' al giorno per ' . (int)$a['days'] . ' giorni) in ' . tpsSocE($a['countries']) . '. La sponsorizzata parte subito dopo.</p>', 'Approva la spesa e avvia', true);
        if ($a['status'] === 'active' && (($user['can'])('ads.draft') || ($user['can'])('ads.spend.approve'))) $out .= tpsSocForm($user, 'p_soc_ad_stop', $hid, 'Ferma subito');
        if ($a['meta_campaign'] !== '') $out .= tpsSocForm($user, 'p_soc_ad_refresh', $hid, 'Aggiorna i risultati da Meta');
    }
    return $out . '</section>';
}

function tpsSocOverview(TpsSocialStore $s, ?callable $crmStats): string
{
    $rows = '';
    foreach ($s->channels() as $id => $c) {
        $state = $c['connected'] ? 'Collegato' . ($c['last_error'] !== '' ? ' · errore: ' . $c['last_error'] : ($c['checked_at'] ? '' : ' · da verificare alla fase ' . $c['phase'])) : 'Da collegare';
        $rows .= '<tr><td>' . tpsSocE($c['label']) . '</td><td>' . tpsSocE(TpsSocialChannels::ALL[$id]['does']) . '</td><td>' . tpsSocE($c['phase']) . '</td><td>' . ($c['connected'] ? '<strong>' . tpsSocE($state) . '</strong>' : tpsSocE($state)) . '</td></tr>';
    }
    $out = '<section class="panel"><h2>Canali</h2><div class="audit-scroll"><table><thead><tr><th>Canale</th><th>Cosa fa</th><th>Fase</th><th>Stato</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
    $crm = '<section class="panel"><h2>Lead</h2>';
    try { $st = $crmStats !== null ? $crmStats() : null; } catch (Throwable) { $st = null; }
    if (is_array($st)) {
        $crm .= '<dl class="health"><div><dt>Lead aperti</dt><dd>' . (int)$st['open'] . '</dd></div><div><dt>Nuovi in ' . (int)$st['days'] . ' giorni</dt><dd>' . (int)$st['new_last_days'] . '</dd></div>'
            . '<div><dt>Clienti in ' . (int)$st['days'] . ' giorni</dt><dd>' . (int)$st['customers_last_days'] . '</dd></div></dl>';
        $src = [];
        foreach ((array)$st['sources_last_days'] as $k => $n) $src[] = tpsSocE((class_exists('TpsCrm', false) ? (TpsCrm::SOURCES[$k] ?? $k) : $k) . ' ' . (int)$n);
        $crm .= '<p>Per fonte: ' . ($src ? implode(' · ', $src) : '—') . ' · <a href="?section=crm">Apri il CRM</a></p>';
    } else {
        $crm .= '<p>Il plugin <strong>TPS CRM</strong> è spento: i lead dei social non vengono raccolti. Attivalo dal pannello tecnico → Plugin.</p>';
    }
    $crm .= '</section>';
    $ph = '';
    foreach (TpsSocialChannels::PHASES as $id => $label) $ph .= '<li><strong>' . tpsSocE($id) . '</strong> — ' . tpsSocE($label) . (in_array($id, ['S0', 'C1'], true) ? ' <em>(in corso)</em>' : '') . '</li>';
    $pre = '';
    foreach (TpsSocialChannels::PREREQUISITES as $p) $pre .= '<li>' . tpsSocE($p) . '</li>';
    return $out . $crm . '<section class="panel"><h2>Fasi</h2><ol>' . $ph . '</ol></section><section class="panel"><h2>Da preparare fuori dal sito (hanno tempi di attesa)</h2><ul>' . $pre . '</ul></section>';
}

function tpsSocConnections(TpsSocialStore $s, array $user): string
{
    $out = '<section class="panel"><h2>Collegamenti</h2><p>Si incollano gli ID degli account e il token di un <strong>utente di sistema</strong> del Business Manager di Trasys (non scade come i token personali). '
        . 'Il token viene cifrato subito e non si rivede più: per cambiarlo si ricollega il canale. Serve password + codice Authenticator. '
        . '"Verifica con Meta" legge il nome della Pagina, dell\'account Instagram o pubblicitario per controllare ID e token.</p></section>';
    foreach ($s->channels() as $id => $c) {
        $def = TpsSocialChannels::ALL[$id];
        $fields = '';
        foreach ($def['fields'] as $fid => $f) $fields .= '<label>' . tpsSocE($f['label']) . ' <input name="f_' . tpsSocE($fid) . '" maxlength="128" value="' . tpsSocE($c['fields'][$fid] ?? '') . '"><small>' . tpsSocE($f['hint']) . '</small></label>';
        $fields .= '<label>' . tpsSocE($def['token']) . ' <input type="password" name="token" autocomplete="off" required maxlength="4096"></label>';
        $out .= '<section class="panel"><h3>' . tpsSocE($c['label']) . ' <small>· fase ' . tpsSocE($c['phase']) . '</small></h3>'
            . '<p>' . ($c['connected'] ? 'Collegato il ' . tpsSocE(tpsSocTime($c['connected_at'])) . ' · token ' . tpsSocE($c['token_hint'])
                . ($c['checked_at'] ? ' · verificato il ' . tpsSocE(tpsSocTime($c['checked_at'])) . ($c['last_error'] !== '' ? ': <strong>' . tpsSocE($c['last_error']) . '</strong>' : ': ok') : ' · non ancora verificato') : 'Non collegato') . '</p>'
            . '<p><small>Permessi da concedere: ' . tpsSocE(implode(', ', $def['scopes'])) . ($def['notes'] !== '' ? '. ' . tpsSocE($def['notes']) : '') . '</small></p>'
            . tpsSocForm($user, 'p_soc_connect', '<input type="hidden" name="channel" value="' . tpsSocE($id) . '">' . $fields, $c['connected'] ? 'Ricollega' : 'Collega', true)
            . ($c['connected'] && in_array($id, ['facebook', 'instagram', 'meta_ads', 'meta_leads', 'whatsapp'], true) ? tpsSocForm($user, 'p_soc_verify', '<input type="hidden" name="channel" value="' . tpsSocE($id) . '">', 'Verifica con Meta') : '')
            . ($c['connected'] ? tpsSocForm($user, 'p_soc_disconnect', '<input type="hidden" name="channel" value="' . tpsSocE($id) . '">', 'Scollega', true) : '') . '</section>';
    }
    return $out;
}

function tpsSocSpend(TpsSocialStore $s, array $user, TpsSocialEngine $e): string
{
    $p = $s->policy();
    $dsa = $e->dsa();
    $out = '<section class="panel"><h2>Regole di spesa</h2><ul>'
        . '<li>Le campagne nascono <strong>in pausa</strong> su Meta e TikTok e partono solo dopo l\'approvazione della spesa con password e Authenticator.</li>'
        . '<li>Il profilo <strong>Marketing</strong> approva da solo fino a <strong>' . tpsSocE(tpsSocMoney($p['marketing_month_cents'])) . ' al mese</strong> e <strong>' . tpsSocE(tpsSocMoney($p['campaign_cents'])) . ' per campagna</strong>; oltre serve l\'Amministratore operativo.</li>'
        . '<li>Stop automatico per costo del lead: ' . ($p['cpl_stop_cents'] > 0 ? 'oltre <strong>' . tpsSocE(tpsSocMoney($p['cpl_stop_cents'])) . '</strong> per lead' : 'non impostato') . ' (attivo dalla fase S4).</li></ul></section>';
    if (($user['can'])('social.connect')) {
        $eur = static fn(int $c): string => number_format($c / 100, 2, '.', '');
        $out .= '<section class="panel"><h2>Modifica i tetti</h2>' . tpsSocForm($user, 'p_soc_policy',
            '<label>Tetto mensile del Marketing (€) <input type="number" name="month" min="0" step="0.01" required value="' . $eur($p['marketing_month_cents']) . '"></label>'
            . '<label>Tetto per campagna senza Amministratore (€) <input type="number" name="campaign" min="0" step="0.01" required value="' . $eur($p['campaign_cents']) . '"></label>'
            . '<label>Stop se il costo per lead supera (€, 0 = mai) <input type="number" name="cpl" min="0" step="0.01" required value="' . $eur($p['cpl_stop_cents']) . '"></label>', 'Salva i tetti', true) . '</section>';
        $out .= '<section class="panel"><h2>Paesi e trasparenza (UE)</h2>' . tpsSocForm($user, 'p_soc_rules',
            '<label>Paesi ammessi per le sponsorizzate (codici di 2 lettere, separati da virgola) <input name="countries" maxlength="60" required value="' . tpsSocE(implode(',', $e->allowedCountries())) . '"></label>'
            . '<label>Beneficiario degli annunci (chi viene promosso) <input name="dsa_beneficiary" maxlength="120" required value="' . tpsSocE($dsa['beneficiary']) . '"></label>'
            . '<label>Chi paga gli annunci <input name="dsa_payor" maxlength="120" required value="' . tpsSocE($dsa['payor']) . '"></label>'
            . '<p><small>Per gli annunci rivolti all\'UE Meta chiede per legge (Digital Services Act) chi beneficia e chi paga: compaiono nella libreria pubblica degli annunci.</small></p>', 'Salva', true) . '</section>';
    } else {
        $out .= '<section class="panel"><p>Paesi ammessi: <strong>' . tpsSocE(implode(', ', $e->allowedCountries())) . '</strong> · beneficiario: ' . tpsSocE($dsa['beneficiary']) . ' · pagante: ' . tpsSocE($dsa['payor']) . '</p></section>';
    }
    return $out;
}

function tpsSocAudit(TpsSocialStore $s, array $user): string
{
    $rows = '';
    foreach ($s->auditLog(100) as $r) $rows .= '<tr><td>' . tpsSocE(tpsSocTime($r['at'])) . '</td><td>' . ($r['user_id'] === null ? 'sistema' : ((int)$r['user_id'] === (int)$user['id'] ? 'tu' : 'utente #' . (int)$r['user_id'])) . '</td><td>' . tpsSocE($r['action']) . '</td><td>' . tpsSocE($r['detail']) . '</td></tr>';
    if ($rows === '') $rows = '<tr><td colspan="4">Nessuna operazione registrata.</td></tr>';
    return '<section class="panel"><h2>Registro</h2><div class="audit-scroll"><table><thead><tr><th>Quando</th><th>Chi</th><th>Operazione</th><th>Dettaglio</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
}

/** @return array{notice:string, query?:string} */
function tpsSocOpAction(TpsSocialEngine $e, string $act, array $post, array $user): array
{
    $s = $e->store;
    $uid = (int)$user['id'];
    $id = (int)($post['id'] ?? 0);
    switch ($act) {
        case 'p_soc_post_save':
            if ($id > 0) { $e->updatePost($id, $post, $uid); return ['notice' => 'Post salvato in bozza.', 'query' => 'tab=post&id=' . $id]; }
            $id = $e->createPost($post, $uid);
            return ['notice' => 'Bozza creata. Ora va approvata da chi pubblica.', 'query' => 'tab=post&id=' . $id];
        case 'p_soc_post_approve':
            $e->approvePost($id, $uid);
            $p = $e->post($id);
            if ($p['schedule_at'] === null) { $r = $e->runQueue(20, $id); return ['notice' => 'Approvato. Pubblicati: ' . $r['done'] . ($r['errors'] ? ', errori: ' . $r['errors'] . ' (riprovo da solo)' : '') . '.', 'query' => 'tab=post&id=' . $id]; }
            return ['notice' => 'Approvato: parte il ' . tpsSocTime($p['schedule_at']) . '.', 'query' => 'tab=post&id=' . $id];
        case 'p_soc_post_now':
            $r = $e->publishNow($id, $uid);
            return ['notice' => 'Pubblicati: ' . $r['done'] . ($r['errors'] ? ', errori: ' . $r['errors'] : '') . '.', 'query' => 'tab=post&id=' . $id];
        case 'p_soc_post_cancel':
            $e->cancelPost($id, $uid);
            return ['notice' => 'Post annullato.', 'query' => 'tab=post'];
        case 'p_soc_verify':
            $ch = (string)($post['channel'] ?? '');
            try { return ['notice' => 'Collegamento verificato: ' . $e->verify($ch, $uid) . '.', 'query' => 'tab=connessioni']; }
            catch (TpsSocialGraphError $x) { return ['notice' => 'Verifica non riuscita: ' . $x->getMessage(), 'query' => 'tab=connessioni']; }
        case 'p_soc_ad_save':
            if ($id > 0) { $e->updateAd($id, $post, $uid); return ['notice' => 'Sponsorizzata aggiornata.', 'query' => 'tab=sponsorizzate&id=' . $id]; }
            $id = $e->createAd((int)($post['post'] ?? 0), $post, $uid);
            return ['notice' => 'Bozza creata: controlla budget e durata, poi "Crea su Meta in pausa".', 'query' => 'tab=sponsorizzate&id=' . $id];
        case 'p_soc_ad_push':
            $e->pushAd($id, $uid);
            return ['notice' => 'Creata su Meta in pausa: nessuna spesa finché non approvi.', 'query' => 'tab=sponsorizzate&id=' . $id];
        case 'p_soc_ad_approve':
            $r = $e->approveAd($id, (string)$user['role'], ($user['can'])('ads.spend.approve'), $uid);
            return ['notice' => 'Spesa approvata (' . tpsSocMoney($r['total_cents']) . '): sponsorizzata avviata.', 'query' => 'tab=sponsorizzate&id=' . $id];
        case 'p_soc_ad_stop':
            $e->stopAd($id, $uid);
            return ['notice' => 'Sponsorizzata fermata.', 'query' => 'tab=sponsorizzate&id=' . $id];
        case 'p_soc_ad_refresh':
            $e->refreshAd($id);
            return ['notice' => 'Risultati aggiornati.', 'query' => 'tab=sponsorizzate&id=' . $id];
        case 'p_soc_rules':
            $e->setAllowedCountries((string)($post['countries'] ?? ''), $uid);
            $e->setDsa((string)($post['dsa_beneficiary'] ?? ''), (string)($post['dsa_payor'] ?? ''), $uid);
            return ['notice' => 'Paesi e dati di trasparenza salvati.', 'query' => 'tab=spesa'];
        case 'p_soc_connect':
            $ch = (string)($post['channel'] ?? '');
            $def = TpsSocialChannels::ALL[$ch] ?? throw new InvalidArgumentException('canale sconosciuto');
            $fields = [];
            foreach (array_keys($def['fields']) as $fid) $fields[$fid] = (string)($post['f_' . $fid] ?? '');
            $s->connect($ch, $fields, (string)($post['token'] ?? ''), $uid);
            return ['notice' => $def['label'] . ': collegato. Il token è cifrato.', 'query' => 'tab=connessioni'];
        case 'p_soc_disconnect':
            $ch = (string)($post['channel'] ?? '');
            $s->disconnect($ch, $uid);
            return ['notice' => (TpsSocialChannels::ALL[$ch]['label'] ?? $ch) . ': scollegato, token eliminato.', 'query' => 'tab=connessioni'];
        case 'p_soc_policy':
            $c = static function (mixed $v): int {
                $v = str_replace(',', '.', trim((string)$v));
                if (!preg_match('/^[0-9]{1,9}(\.[0-9]{1,2})?$/D', $v)) throw new InvalidArgumentException('importo non valido');
                return (int)round((float)$v * 100);
            };
            $s->setPolicy($c($post['month'] ?? ''), $c($post['campaign'] ?? ''), $c($post['cpl'] ?? ''), $uid);
            return ['notice' => 'Regole di spesa salvate.', 'query' => 'tab=spesa'];
    }
    throw new InvalidArgumentException('azione sconosciuta');
}
