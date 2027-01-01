<?php
declare(strict_types=1);
// TPS CRM 0.2 — sezione "CRM" della dashboard operativa: lead (persone e aziende), aziende e referenti, nuovo lead con fonte,
// agente e appuntamento, appuntamenti, compiti, impostazioni di inserimento (fasi, fonti, settori), privacy.
// Operatori, commerciali e agenti arrivano dall'anagrafica unica del Core (Runtime 1.4): qui non si censiscono persone dello staff.

const TPS_CRM_TZ = 'Europe/Rome';

function tpsCrmE(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function tpsCrmTime(?string $utc): string
{
    if (!$utc) return '—';
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(TPS_CRM_TZ))->format('d/m/Y H:i');
}

function tpsCrmOwnerName(TpsCrm $crm, ?int $id, array $user): string
{
    if ($id === null) return 'nessuno';
    if ($id === (int)$user['id']) return 'tu (' . tpsCrmE($user['username']) . ')';
    return tpsCrmE($crm->staffName($id));
}

function tpsCrmForm(array $user, string $action, string $inner, string $button, bool $reauth = false, string $style = ''): string
{
    $auth = $reauth ? '<label>Password attuale <input type="password" name="current_password" autocomplete="current-password" required maxlength="256"></label>'
        . '<label>Codice Authenticator <input name="otp" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" required maxlength="6"></label>' : '';
    return '<form method="post" action="./" class="profile-forms' . ($style !== '' ? ' ' . tpsCrmE($style) : '') . '"><input type="hidden" name="csrf" value="' . tpsCrmE($user['csrf'] ?? '') . '">'
        . '<input type="hidden" name="section" value="crm">' . $inner . $auth . '<button name="action" value="' . tpsCrmE($action) . '">' . tpsCrmE($button) . '</button></form>';
}

function tpsCrmOptions(array $items, string $cur, string $empty = ''): string
{
    $o = $empty !== '' ? '<option value="">' . tpsCrmE($empty) . '</option>' : '';
    foreach ($items as $k => $v) $o .= '<option value="' . tpsCrmE($k) . '"' . ((string)$k === $cur ? ' selected' : '') . '>' . tpsCrmE($v) . '</option>';
    return $o;
}

/** Opzioni con gli utenti dello staff dal Core (nome · ruolo). */
function tpsCrmStaffOptions(array $staff, ?int $cur, string $empty): string
{
    $o = '<option value="">' . tpsCrmE($empty) . '</option>';
    foreach ($staff as $u) $o .= '<option value="' . (int)$u['id'] . '"' . ((int)$u['id'] === (int)$cur ? ' selected' : '') . '>' . tpsCrmE($u['username'] . ' · ' . $u['role_label']) . '</option>';
    return $o;
}

function tpsCrmAssetV(string $f): string { $p = dirname(__DIR__) . '/assets/' . $f; return is_file($p) ? substr(hash_file('sha256', $p), 0, 10) : '0'; }

function tpsCrmMoney(int $cents): string { return number_format($cents / 100, 2, ',', '.') . ' €'; }

function tpsCrmTagChips(array $tags): string
{
    $o = '';
    foreach ($tags as $t) $o .= '<a href="?section=crm&amp;tab=lead&amp;stage=&amp;tag=' . rawurlencode($t) . '" class="crm-tag">' . tpsCrmE($t) . '</a>';
    return $o;
}

function tpsCrmTabs(string $tab, array $user): string
{
    $tabs = ['lead' => 'Lead', 'bacheca' => 'Bacheca', 'aziende' => 'Aziende', 'nuovo' => '+ Nuovo lead', 'appuntamenti' => 'Appuntamenti', 'compiti' => 'Compiti'];
    if (($user['can'])('crm.manage') || ($user['can'])('crm.export')) $tabs['dati'] = 'Import / export';
    if (($user['can'])('crm.manage')) { $tabs['opzioni'] = 'Opzioni'; $tabs['impostazioni'] = 'Impostazioni'; }
    $out = '<link rel="stylesheet" href="./?plugin_asset=tps-crm/crm.css&amp;v=' . tpsCrmAssetV('crm.css') . '"><nav class="panel crm-tabs" aria-label="CRM">';
    foreach ($tabs as $id => $label) $out .= '<a href="?section=crm&amp;tab=' . $id . '"' . ($tab === $id ? ' aria-current="page"' : '') . '>' . tpsCrmE($label) . '</a>';
    return $out . '</nav>';
}

function tpsCrmLimitedUser(array $user): bool { return !($user['can'])('crm.view') && !($user['can'])('crm.manage'); }

function tpsCrmOpRender(TpsCrm $crm, array $q, array $user): string
{
    $tab = in_array($q['tab'] ?? '', ['lead', 'bacheca', 'aziende', 'nuovo', 'appuntamenti', 'compiti', 'dati', 'opzioni', 'impostazioni'], true) ? $q['tab'] : 'lead';
    if (($tab === 'impostazioni' || $tab === 'opzioni') && !($user['can'])('crm.manage')) $tab = 'lead';
    if ($tab === 'dati' && !($user['can'])('crm.manage') && !($user['can'])('crm.export')) $tab = 'lead';
    $st = $crm->stats();
    $head = '<section class="panel"><h2>CRM · Trasys CRM System</h2><dl class="health">';
    foreach ($crm->stages() as $id => $label) $head .= '<div><dt>' . tpsCrmE($label) . '</dt><dd>' . (int)($st['stages'][$id] ?? 0) . '</dd></div>';
    $head .= '<div><dt>Appuntamenti in arrivo</dt><dd>' . (int)$st['appointments_next'] . '</dd></div><div><dt>Compiti aperti</dt><dd>' . (int)$st['open_tasks'] . '</dd></div></dl>'
        . (($fc = $crm->forecast(tpsCrmLimitedUser($user) ? (int)$user['id'] : null)) ? '<p>Valore in trattativa: <strong>' . tpsCrmMoney($fc['open_value']) . '</strong> · previsione pesata: <strong>' . tpsCrmMoney($fc['weighted']) . '</strong> · vinto: <strong>' . tpsCrmMoney($fc['won_value']) . '</strong>'
            . (($stale = count($crm->leads(['stage' => 'open', 'stale' => 1] + (tpsCrmLimitedUser($user) ? ['mine' => (int)$user['id']] : []), 1000))) ? ' · <a href="?section=crm&amp;tab=lead&amp;stale=1"><strong class="crm-stale">' . $stale . ' lead fermi oltre il limite</strong></a>' : '') . '</p>' : '')
        . '<p>Nuovi lead negli ultimi ' . (int)$st['days'] . ' giorni: <strong>' . (int)$st['new_last_days'] . '</strong> · diventati clienti: <strong>' . (int)$st['customers_last_days'] . '</strong>.'
        . (tpsCrmLimitedUser($user) ? ' Vedi solo i lead assegnati a te.' : '') . '</p></section>';
    $body = match ($tab) {
        'aziende' => isset($q['id']) ? tpsCrmCompanyView($crm, (int)$q['id'], $user) : tpsCrmCompanyList($crm, $q, $user),
        'bacheca' => tpsCrmBoard($crm, $q, $user),
        'dati' => tpsCrmDataView($crm, $user),
        'opzioni' => tpsCrmOptionsView($crm, $user),
        'nuovo' => tpsCrmNewForm($crm, $user),
        'appuntamenti' => tpsCrmAppointmentsView($crm, $user),
        'compiti' => tpsCrmTasksView($crm, $user),
        'impostazioni' => tpsCrmSettingsView($crm, $user),
        default => isset($q['id']) ? tpsCrmLeadView($crm, (int)$q['id'], $user) : tpsCrmLeadList($crm, $q, $user),
    };
    return $head . tpsCrmTabs($tab, $user) . $body;
}

function tpsCrmLeadList(TpsCrm $crm, array $q, array $user): string
{
    $f = ['stage' => (string)($q['stage'] ?? 'open'), 'source' => (string)($q['source'] ?? ''), 'q' => (string)($q['q'] ?? ''), 'tag' => (string)($q['tag'] ?? '')];
    if (($q['stale'] ?? '') === '1') $f['stale'] = 1;
    if (tpsCrmLimitedUser($user) || ($q['mine'] ?? '') === '1') $f['mine'] = (int)$user['id'];
    if (($q['agent'] ?? '') !== '' && !tpsCrmLimitedUser($user)) $f['agent'] = (int)$q['agent'];
    $rows = $crm->leads($f, 300);
    $filters = '<form method="get" action="./" class="crm-filters"><input type="hidden" name="section" value="crm"><input type="hidden" name="tab" value="lead">'
        . '<label>Fase <select name="stage">' . tpsCrmOptions(['open' => 'Aperti'] + $crm->stages(false), $f['stage'], 'Tutte') . '</select></label>'
        . '<label>Fonte <select name="source">' . tpsCrmOptions($crm->sources(false), $f['source'], 'Tutte') . '</select></label>'
        . (tpsCrmLimitedUser($user) ? '' : '<label>Agente <select name="agent">' . tpsCrmStaffOptions($crm->agents(), ($q['agent'] ?? '') === '' ? null : (int)$q['agent'], 'Tutti') . '</select></label>')
        . '<label>Azienda, P.IVA, email o telefono <input name="q" maxlength="254" value="' . tpsCrmE($f['q']) . '"></label>'
        . '<label>Etichetta <select name="tag">' . tpsCrmOptions(array_combine(array_keys($crm->allTags()), array_keys($crm->allTags())) ?: [], $f['tag'], 'Tutte') . '</select></label>'
        . '<label><input type="checkbox" name="stale" value="1"' . (isset($f['stale']) ? ' checked' : '') . '> Solo fermi</label>'
        . (tpsCrmLimitedUser($user) ? '' : '<label><input type="checkbox" name="mine" value="1"' . (($q['mine'] ?? '') === '1' ? ' checked' : '') . '> Solo i miei</label>')
        . '<button>Filtra</button></form>';
    $tr = '';
    foreach ($rows as $r) {
        $tr .= '<tr><td><a href="?section=crm&amp;tab=lead&amp;id=' . $r['id'] . '">' . ($r['company'] !== '' ? tpsCrmE($r['company']) : tpsCrmE($r['name'])) . '</a>'
            . ($r['company'] !== '' ? '<br><small>' . tpsCrmE($r['name']) . ($r['job_title'] !== '' ? ' · ' . tpsCrmE($r['job_title']) : '') . ($r['company_city'] !== '' ? ' · ' . tpsCrmE($r['company_city']) : '') . '</small>' : '')
            . '<br><small>' . tpsCrmE(trim($r['email'] . ' ' . $r['phone'])) . '</small>' . ($r['tags'] ? '<br>' . tpsCrmTagChips($r['tags']) : '') . '</td>'
            . '<td>' . tpsCrmE($crm->stages(false)[$r['stage']] ?? $r['stage']) . '<br><small' . ($r['stale'] ? ' class="crm-stale"' : '') . '>' . (int)$r['days_in_stage'] . ' g in fase' . ($r['stale'] ? ' · fermo' : '') . '</small></td>
            <td>' . ($r['value_cents'] > 0 ? tpsCrmE(tpsCrmMoney($r['value_cents'])) : '—') . ($r['expected_close'] ? '<br><small>entro ' . tpsCrmE(date('d/m/Y', strtotime($r['expected_close']))) . '</small>' : '') . '</td><td>' . tpsCrmE($crm->sources(false)[$r['source']] ?? $r['source']) . ($r['campaign'] !== '' ? '<br><small>' . tpsCrmE($r['campaign']) . '</small>' : '') . '</td>'
            . '<td>' . tpsCrmOwnerName($crm, $r['agent_id'], $user) . '</td><td>' . tpsCrmE($r['next_appointment'] ? tpsCrmTime($r['next_appointment']) : '—') . '</td><td>' . tpsCrmE(tpsCrmTime($r['last_activity_at'])) . '</td></tr>';
    }
    if ($tr === '') $tr = '<tr><td colspan="7">Nessun lead con questi filtri. I lead arrivano dai moduli del sito e dai social quando i canali sono collegati, oppure da "+ Nuovo lead" (cold call, agenti, fiere, segnalazioni…).</td></tr>';
    return '<section class="panel"><h2>Lead</h2>' . $filters . '<div class="audit-scroll"><table><thead><tr><th>Cliente potenziale</th><th>Fase</th><th>Valore</th><th>Fonte</th><th>Agente</th><th>Appuntamento</th><th>Ultima attività</th></tr></thead><tbody>' . $tr . '</tbody></table></div>'
        . '<p><small>Nomi e recapiti delle persone sono cifrati nel database; negli elenchi email e telefono sono mascherati.</small></p></section>';
}

function tpsCrmCompanyFields(array $c, array $sectors, string $prefix = 'co_'): string
{
    $v = static fn(string $k): string => tpsCrmE($c[$k] ?? '');
    $sec = ['' => '—'] + ($sectors ? array_combine($sectors, $sectors) : []);
    if (($c['sector'] ?? '') !== '' && !isset($sec[$c['sector']])) $sec[$c['sector']] = $c['sector'];
    return '<label>Ragione sociale <input name="' . $prefix . 'name" maxlength="160" value="' . $v('name') . '"></label>'
        . '<label>Partita IVA <input name="' . $prefix . 'vat" maxlength="20" value="' . $v('vat') . '"></label><label>Codice fiscale <input name="' . $prefix . 'tax_code" maxlength="20" value="' . $v('tax_code') . '"></label>'
        . '<label>Settore <select name="' . $prefix . 'sector">' . tpsCrmOptions($sec, (string)($c['sector'] ?? '')) . '</select></label>'
        . '<label>Telefono dell\'azienda <input name="' . $prefix . 'phone" maxlength="30" value="' . $v('phone') . '"></label><label>Email dell\'azienda <input type="email" name="' . $prefix . 'email" maxlength="254" value="' . $v('email') . '"></label>'
        . '<label>Sito web <input name="' . $prefix . 'website" maxlength="200" value="' . $v('website') . '"></label>'
        . '<label>Indirizzo <input name="' . $prefix . 'address" maxlength="200" value="' . $v('address') . '"></label><label>CAP <input name="' . $prefix . 'zip" maxlength="10" value="' . $v('zip') . '"></label>'
        . '<label>Città <input name="' . $prefix . 'city" maxlength="80" value="' . $v('city') . '"></label><label>Provincia <input name="' . $prefix . 'province" maxlength="4" value="' . $v('province') . '"></label>'
        . '<label>Paese <input name="' . $prefix . 'country" maxlength="2" pattern="[A-Za-z]{2}" value="' . tpsCrmE($c['country'] ?? 'IT') . '"></label>';
}

function tpsCrmCompanyFromPost(array $post, string $prefix = 'co_'): array
{
    $c = [];
    foreach (['name', 'vat', 'tax_code', 'sector', 'phone', 'email', 'website', 'address', 'zip', 'city', 'province', 'country', 'notes'] as $k) $c[$k] = (string)($post[$prefix . $k] ?? '');
    return $c;
}

function tpsCrmCompanyList(TpsCrm $crm, array $q, array $user): string
{
    if (tpsCrmLimitedUser($user)) return '<section class="panel"><p>L\'elenco delle aziende è riservato a chi gestisce il CRM. Le aziende dei tuoi lead sono nelle loro schede.</p></section>';
    $tr = '';
    foreach ($crm->companies((string)($q['q'] ?? '')) as $c) $tr .= '<tr><td><a href="?section=crm&amp;tab=aziende&amp;id=' . (int)$c['id'] . '">' . tpsCrmE($c['name']) . '</a></td><td>' . tpsCrmE($c['vat'] ?: '—') . '</td><td>' . tpsCrmE($c['sector'] ?: '—') . '</td>'
        . '<td>' . tpsCrmE(trim($c['city'] . ' ' . ($c['province'] !== '' ? '(' . $c['province'] . ')' : '')) ?: '—') . '</td><td>' . (int)$c['referents'] . '</td><td>' . (int)$c['open_leads'] . '</td><td>' . (int)$c['won'] . '</td></tr>';
    if ($tr === '') $tr = '<tr><td colspan="7">Nessuna azienda. Si crea insieme al lead in "+ Nuovo lead" (tipo: azienda).</td></tr>';
    return '<section class="panel"><h2>Aziende</h2><form method="get" action="./" class="crm-filters"><input type="hidden" name="section" value="crm"><input type="hidden" name="tab" value="aziende">'
        . '<label>Nome, P.IVA o città <input name="q" maxlength="120" value="' . tpsCrmE($q['q'] ?? '') . '"></label><button>Cerca</button></form>'
        . '<div class="audit-scroll"><table><thead><tr><th>Azienda</th><th>P.IVA</th><th>Settore</th><th>Città</th><th>Referenti</th><th>Lead aperti</th><th>Clienti</th></tr></thead><tbody>' . $tr . '</tbody></table></div></section>';
}

function tpsCrmCompanyView(TpsCrm $crm, int $id, array $user): string
{
    if (tpsCrmLimitedUser($user)) return tpsCrmCompanyList($crm, [], $user);
    try { $c = $crm->company($id); } catch (InvalidArgumentException) { return '<section class="panel"><p role="alert">Azienda non trovata.</p></section>'; }
    $crm->logAccess((int)$user['id'], 'view', 'company:' . $c['uuid']);
    $manage = ($user['can'])('crm.manage');
    $hid = '<input type="hidden" name="company" value="' . (int)$c['id'] . '">';
    $out = '<section class="panel"><p><a href="?section=crm&amp;tab=aziende">← Tutte le aziende</a></p><h2>' . tpsCrmE($c['name']) . '</h2>'
        . '<p>' . tpsCrmE(implode(' · ', array_filter([$c['vat'] !== '' ? 'P.IVA ' . $c['vat'] : '', $c['sector'], trim($c['address'] . ' ' . $c['zip'] . ' ' . $c['city'] . ($c['province'] !== '' ? ' (' . $c['province'] . ')' : '')), $c['phone'], $c['email'], $c['website']]))) . '</p>';
    if ($manage) $out .= '<details><summary>Modifica i dati dell\'azienda</summary>' . tpsCrmForm($user, 'p_crm_company_save', $hid . tpsCrmCompanyFields($c, $crm->sectors())
        . '<label>Note interne <textarea name="co_notes" rows="2" maxlength="2000">' . tpsCrmE($c['notes']) . '</textarea></label>', 'Salva l\'azienda') . '</details>';
    $ref = '';
    foreach ($c['contacts'] as $p) $ref .= '<tr><td>' . tpsCrmE($p['name'] ?: '—') . ($p['is_primary'] ? ' <small>(principale)</small>' : '') . '</td><td>' . tpsCrmE($p['job_title'] ?: '—') . '</td><td>' . tpsCrmE($p['email'] ?: '—') . '</td><td>' . tpsCrmE($p['phone'] ?: '—') . '</td></tr>';
    $out .= '<h3>Referenti</h3><div class="audit-scroll"><table><thead><tr><th>Nome</th><th>Ruolo</th><th>Email</th><th>Telefono</th></tr></thead><tbody>' . ($ref ?: '<tr><td colspan="4">Nessun referente.</td></tr>') . '</tbody></table></div>';
    if ($manage) $out .= '<details><summary>+ Aggiungi un referente</summary>' . tpsCrmForm($user, 'p_crm_referent', $hid . '<label>Nome e cognome <input name="name" maxlength="120" required></label><label>Ruolo (es. titolare, acquisti) <input name="job_title" maxlength="80"></label>'
        . '<label>Email <input type="email" name="email" maxlength="254"></label><label>Telefono <input name="phone" maxlength="20"></label><label class="staff-check"><input type="checkbox" name="is_primary" value="1"> Referente principale</label>', 'Aggiungi referente') . '</details>';
    $leads = '';
    foreach ($crm->leads(['company' => (int)$c['id'], 'stage' => ''], 100) as $l) $leads .= '<li><a href="?section=crm&amp;tab=lead&amp;id=' . $l['id'] . '">' . tpsCrmE(tpsCrmTime($l['created_at'])) . '</a> · ' . tpsCrmE($crm->stages(false)[$l['stage']] ?? $l['stage']) . ' · ' . tpsCrmE($crm->sources(false)[$l['source']] ?? $l['source']) . '</li>';
    return $out . '<h3>Lead</h3>' . ($leads !== '' ? '<ul>' . $leads . '</ul>' : '<p>Nessun lead.</p>') . '</section>';
}

function tpsCrmLeadView(TpsCrm $crm, int $id, array $user): string
{
    try { $l = $crm->lead($id); } catch (InvalidArgumentException) { return '<section class="panel"><p role="alert">Lead non trovato.</p></section>'; }
    if (!TpsCrm::canSee($l, $user)) return '<section class="panel"><p role="alert">Questo lead non è assegnato a te.</p></section>';
    $crm->logAccess((int)$user['id'], 'view', 'lead:' . $l['uuid']);
    $c = $l['contact']; $co = $l['company'];
    $manage = ($user['can'])('crm.manage');
    $hid = '<input type="hidden" name="lead" value="' . (int)$l['id'] . '">';
    $title = $co ? $co['name'] : ($c['anonymized_at'] ? 'Contatto anonimo' : ($c['name'] ?: 'Contatto senza nome'));
    $out = '<section class="panel"><p><a href="?section=crm&amp;tab=lead">← Tutti i lead</a>' . ($co && !tpsCrmLimitedUser($user) ? ' · <a href="?section=crm&amp;tab=aziende&amp;id=' . (int)$co['id'] . '">scheda azienda</a>' : '') . '</p><h2>' . tpsCrmE($title) . '</h2><dl class="health">'
        . '<div><dt>Fase</dt><dd>' . tpsCrmE($crm->stages(false)[$l['stage']] ?? $l['stage']) . '</dd></div>'
        . '<div><dt>Fonte</dt><dd>' . tpsCrmE(($crm->sources(false)[$l['source']] ?? $l['source']) . ($l['source_detail'] !== '' ? ' · ' . $l['source_detail'] : '')) . '</dd></div>'
        . '<div><dt>Agente</dt><dd>' . tpsCrmOwnerName($crm, $l['agent_id'] === null ? null : (int)$l['agent_id'], $user) . '</dd></div>'
        . '<div><dt>Responsabile interno</dt><dd>' . tpsCrmOwnerName($crm, $l['owner_id'] === null ? null : (int)$l['owner_id'], $user) . '</dd></div>'
        . '<div><dt>' . ($co ? 'Referente' : 'Contatto') . '</dt><dd>' . tpsCrmE(($c['anonymized_at'] ? 'anonimo' : ($c['name'] ?: '—')) . ($c['job_title'] !== '' ? ' · ' . $c['job_title'] : '')) . '</dd></div>'
        . '<div><dt>Email</dt><dd>' . tpsCrmE($c['email'] ?: '—') . '</dd></div><div><dt>Telefono</dt><dd>' . tpsCrmE($c['phone'] ?: '—') . '</dd></div>'
        . '<div><dt>Campagna</dt><dd>' . tpsCrmE($l['campaign'] ?: ($l['utm_campaign'] ?: '—')) . '</dd></div>'
        . '<div><dt>Valore</dt><dd>' . ((int)$l['value_cents'] > 0 ? tpsCrmE(tpsCrmMoney((int)$l['value_cents'])) : '—') . '</dd></div>'
        . '<div><dt>Chiusura prevista</dt><dd>' . ($l['expected_close'] ? tpsCrmE(date('d/m/Y', strtotime($l['expected_close']))) : '—') . '</dd></div>'
        . '<div><dt>In questa fase da</dt><dd>' . (int)$l['days_in_stage'] . ' giorni</dd></div>'
        . '<div><dt>Creato</dt><dd>' . tpsCrmE(tpsCrmTime($l['created_at'])) . '</dd></div></dl>'
        . ($l['stale'] ? '<p role="alert" class="crm-alert"><strong>Lead fermo</strong>: è in questa fase da ' . (int)$l['days_in_stage'] . ' giorni, oltre il limite di ' . (int)($crm->stagesMeta()[$l['stage']]['rot'] ?? 0) . '. Fallo avanzare o chiudilo.</p>' : '')
        . '<p>Etichette: ' . ($l['tags'] ? tpsCrmTagChips($l['tags']) : '—') . '</p>';
    if ($co) {
        $out .= '<p><strong>Azienda:</strong> ' . tpsCrmE(implode(' · ', array_filter([$co['vat'] !== '' ? 'P.IVA ' . $co['vat'] : '', $co['sector'], trim($co['city'] . ($co['province'] !== '' ? ' (' . $co['province'] . ')' : '')), $co['phone'], $co['email']]))) . '</p>';
        $refs = array_filter($co['contacts'], fn($p) => $p['id'] !== (int)$c['id']);
        if ($refs) $out .= '<p><small>Altri referenti: ' . tpsCrmE(implode(', ', array_map(fn($p) => $p['name'] . ($p['job_title'] !== '' ? ' (' . $p['job_title'] . ')' : '') . ($p['phone'] !== '' ? ' ' . $p['phone'] : ''), $refs))) . '</small></p>';
    }
    $cons = '';
    foreach (TpsCrm::PURPOSES as $p => $label) {
        $s = $l['consents'][$p] ?? null;
        $cons .= '<li>' . tpsCrmE($label) . ': <strong>' . ($s === null ? 'mai chiesto' : ($s['granted'] ? 'sì' : 'no / revocato')) . '</strong>'
            . ($s ? ' <small>(' . tpsCrmE(tpsCrmTime($s['at'])) . ', ' . tpsCrmE($crm->sources(false)[$s['source']] ?? $s['source']) . ($s['version'] !== '' ? ', testo ' . tpsCrmE($s['version']) : '') . ')</small>' : '') . '</li>';
    }
    $out .= '<h3>Consensi</h3><ul>' . $cons . '</ul>';
    if ($manage && !$c['anonymized_at']) {
        $out .= tpsCrmForm($user, 'p_crm_consent', $hid . '<label>Finalità <select name="purpose">' . tpsCrmOptions(TpsCrm::PURPOSES, '') . '</select></label><label>Stato <select name="granted"><option value="0">Revoca</option><option value="1">Concesso (raccolto per iscritto o a voce, annotato)</option></select></label>'
            . '<label>Versione del testo <input name="version" maxlength="40" placeholder="es. 2026-12-10"></label>', 'Registra consenso');
    }
    $out .= '</section>';

    $acts = '<section class="panel"><h2>Lavora il lead</h2>';
    if (!$c['anonymized_at']) {
        $acts .= tpsCrmForm($user, 'p_crm_stage', $hid . '<label>Fase <select name="stage">' . tpsCrmOptions($crm->stages(), (string)$l['stage']) . '</select></label><label>Motivo (se perso) <input name="reason" maxlength="120"></label>', 'Cambia fase');
        $acts .= tpsCrmForm($user, 'p_crm_deal', $hid . '<label>Valore (€) <input name="value" inputmode="decimal" maxlength="16" value="' . ((int)$l['value_cents'] > 0 ? number_format((int)$l['value_cents'] / 100, 2, ',', '') : '') . '"></label>'
            . '<label>Chiusura prevista <input type="date" name="expected_close" value="' . tpsCrmE((string)($l['expected_close'] ?? '')) . '"></label>', 'Salva valore');
        $acts .= tpsCrmForm($user, 'p_crm_tags', $hid . '<label>Etichette (separate da virgola) <input name="tags" maxlength="400" list="crm-tags" value="' . tpsCrmE(implode(', ', $l['tags'])) . '"></label>'
            . '<datalist id="crm-tags">' . implode('', array_map(fn($t) => '<option value="' . tpsCrmE($t) . '">', array_keys($crm->allTags()))) . '</datalist>', 'Salva etichette');
        $acts .= tpsCrmForm($user, 'p_crm_appointment', $hid . '<label>Appuntamento il <input type="datetime-local" name="at" required></label><label>Modalità <select name="mode">' . tpsCrmOptions(TpsCrm::APPOINTMENT_MODES, 'office') . '</select></label>'
            . '<label>Luogo o link <input name="place" maxlength="160"></label>' . ($manage ? '<label>Agente <select name="agent">' . tpsCrmStaffOptions($crm->agents(), $l['agent_id'] === null ? null : (int)$l['agent_id'], 'L\'agente del lead') . '</select></label>' : '')
            . '<label>Note <input name="note" maxlength="1000"></label>', 'Fissa appuntamento');
        $acts .= tpsCrmForm($user, 'p_crm_note', $hid . '<label>Tipo <select name="kind"><option value="call">Chiamata</option><option value="note">Nota</option><option value="message">Messaggio</option><option value="email">Email</option></select></label>'
            . '<label>Testo <textarea name="text" rows="3" maxlength="2000" required></textarea></label><p><small>Non scrivere dati sanitari, religiosi o altre categorie particolari, né dati di pagamento.</small></p>', 'Aggiungi alla cronologia');
        $acts .= tpsCrmForm($user, 'p_crm_task', $hid . '<label>Compito <input name="title" maxlength="160" required placeholder="es. Richiamare per l\'offerta"></label><label>Scadenza <input type="datetime-local" name="due"></label>', 'Aggiungi compito');
        if ($manage) {
            $acts .= tpsCrmForm($user, 'p_crm_agent', $hid . '<label>Agente <select name="agent">' . tpsCrmStaffOptions($crm->agents(), $l['agent_id'] === null ? null : (int)$l['agent_id'], 'Nessuno') . '</select></label>', 'Assegna agente');
            $acts .= tpsCrmForm($user, 'p_crm_assign', $hid . '<label>Responsabile interno <select name="owner">' . tpsCrmStaffOptions($crm->staffList(), $l['owner_id'] === null ? null : (int)$l['owner_id'], 'Nessuno') . '</select></label>', 'Assegna responsabile');
        }
    }
    $aps = '';
    foreach ($l['appointments'] as $a) {
        $aps .= '<li><strong>' . tpsCrmE(tpsCrmTime($a['at'])) . '</strong> · ' . tpsCrmE(TpsCrm::APPOINTMENT_MODES[$a['mode']] ?? $a['mode']) . ($a['place'] !== '' ? ' · ' . tpsCrmE($a['place']) : '') . ' · agente ' . tpsCrmOwnerName($crm, $a['agent_id'] === null ? null : (int)$a['agent_id'], $user)
            . ' · <em>' . tpsCrmE(TpsCrm::APPOINTMENT_OUTCOMES[$a['outcome']] ?? $a['outcome']) . '</em>' . ($a['note'] !== '' ? '<br><small>' . tpsCrmE($a['note']) . '</small>' : '')
            . ($a['outcome'] === 'planned' ? ' ' . tpsCrmForm($user, 'p_crm_appointment_outcome', '<input type="hidden" name="appointment" value="' . (int)$a['id'] . '"><select name="outcome">' . tpsCrmOptions(['done' => 'Svolto', 'noshow' => 'Non presentato', 'cancelled' => 'Annullato'], 'done') . '</select>', 'Registra esito', false, 'crm-inline') : '') . '</li>';
    }
    $acts .= '<h3>Appuntamenti</h3>' . ($aps !== '' ? '<ul>' . $aps . '</ul>' : '<p>Nessun appuntamento.</p>');
    $tasks = '';
    foreach ($crm->tasksOf((int)$l['id']) as $t) {
        $tasks .= '<li>' . ($t['done_at'] ? '<s>' . tpsCrmE($t['title']) . '</s>' : tpsCrmE($t['title'])) . ' <small>' . ($t['due_at'] ? 'entro ' . tpsCrmE(tpsCrmTime($t['due_at'])) : 'senza scadenza') . '</small>'
            . ($t['done_at'] ? '' : ' ' . tpsCrmForm($user, 'p_crm_task_done', '<input type="hidden" name="task" value="' . (int)$t['id'] . '">', 'Fatto', false, 'crm-inline')) . '</li>';
    }
    $acts .= '<h3>Compiti</h3>' . ($tasks !== '' ? '<ul>' . $tasks . '</ul>' : '<p>Nessun compito.</p>') . '</section>';

    $tl = '';
    foreach ($crm->timeline((int)$l['id']) as $a) {
        $txt = $a['body'];
        if ($a['kind'] === 'stage') $txt = ($crm->stages(false)[$a['meta']['from'] ?? ''] ?? '?') . ' → ' . ($crm->stages(false)[$a['meta']['to'] ?? ''] ?? '?') . (($a['meta']['reason'] ?? '') !== '' ? ' (' . $a['meta']['reason'] . ')' : '');
        if ($a['kind'] === 'consent') $txt = (TpsCrm::PURPOSES[$a['meta']['purpose'] ?? ''] ?? '?') . ': ' . (!empty($a['meta']['granted']) ? 'concesso' : 'revocato');
        if ($a['kind'] === 'appointment' && !empty($a['meta']['at'])) $txt = tpsCrmTime($a['meta']['at']) . ' · ' . $txt;
        $tl .= '<tr><td>' . tpsCrmE(tpsCrmTime($a['at'])) . '</td><td>' . tpsCrmE(TpsCrm::ACTIVITY[$a['kind']] ?? $a['kind']) . '</td><td class="crm-pre">' . tpsCrmE($txt) . '</td><td>' . ($a['by_user'] === null ? 'sistema' : tpsCrmOwnerName($crm, $a['by_user'], $user)) . '</td></tr>';
    }
    $hist = '<section class="panel"><h2>Cronologia</h2><div class="audit-scroll"><table><thead><tr><th>Quando</th><th>Tipo</th><th>Dettaglio</th><th>Chi</th></tr></thead><tbody>' . $tl . '</tbody></table></div></section>';

    $erase = '';
    if ($manage && !$c['anonymized_at']) {
        $erase = '<section class="panel"><h2>Cancellazione su richiesta (GDPR)</h2><p>Per chi chiede di essere cancellato: nome, recapiti e testi della persona vengono eliminati, il lead aperto diventa "Perso". I dati dell\'azienda restano. Non si può annullare.</p>'
            . tpsCrmForm($user, 'p_crm_erase', $hid . '<label class="staff-check"><input type="checkbox" name="confirm" value="yes" required> Confermo la cancellazione dei dati di questa persona.</label>', 'Cancella i dati della persona', true) . '</section>';
    }
    return $out . $acts . $hist . $erase;
}

function tpsCrmNewForm(TpsCrm $crm, array $user): string
{
    $cons = '';
    foreach (TpsCrm::PURPOSES as $p => $label) $cons .= '<label class="staff-check"><input type="checkbox" name="consent_' . $p . '" value="1"> ' . tpsCrmE($label) . '</label>';
    $refs = '';
    for ($i = 1; $i <= 3; $i++) $refs .= '<fieldset><legend>' . ($i === 1 ? 'Referente principale / contatto' : 'Altro referente (facoltativo)') . '</legend><label>Nome e cognome <input name="r' . $i . '_name" maxlength="120"></label>'
        . '<label>Ruolo in azienda <input name="r' . $i . '_job" maxlength="80" placeholder="es. titolare, acquisti"></label><label>Email <input type="email" name="r' . $i . '_email" maxlength="254"></label><label>Telefono (con prefisso, es. +39…) <input name="r' . $i . '_phone" maxlength="20"></label></fieldset>';
    $manage = ($user['can'])('crm.manage');
    $agents = $crm->agents();
    return '<section class="panel"><h2>Nuovo lead</h2><p>Per i potenziali clienti che non arrivano da sito o social: cold call, agenti, fiere, segnalazioni, negozio, telefonate. '
        . 'Serve un recapito del contatto oppure la ragione sociale dell\'azienda. Se il contatto o l\'azienda esistono già, la richiesta si aggiunge al lead aperto.</p>'
        . tpsCrmForm($user, 'p_crm_new',
            '<fieldset><legend>Tipo</legend><label class="staff-check"><input type="radio" name="kind" value="person" checked> Persona (privato)</label><label class="staff-check"><input type="radio" name="kind" value="company"> Azienda</label></fieldset>'
            . '<fieldset><legend>Azienda (solo per il tipo Azienda)</legend>' . tpsCrmCompanyFields([], $crm->sectors()) . '</fieldset>' . $refs
            . '<label>Lingua <select name="lang"><option value="it">Italiano</option><option value="pl">Polacco</option><option value="en">Inglese</option></select></label>'
            . '<fieldset><legend>Acquisizione</legend><label>Fonte <select name="source" required>' . tpsCrmOptions($crm->manualSources(), 'cold_call') . '</select></label>'
            . '<label>Dettaglio della fonte (es. nome della fiera, chi ha segnalato) <input name="source_detail" maxlength="120"></label>'
            . '<label>Fase iniziale <select name="stage">' . tpsCrmOptions(array_diff_key($crm->stages(), ['lost' => 1, 'customer' => 1]), 'new') . '</select></label>'
            . ($manage ? '<label>Agente assegnato (dall\'anagrafica del Core) <select name="agent">' . tpsCrmStaffOptions($agents, null, 'Nessuno') . '</select></label>' : '')
            . (!$agents && $manage ? '<p><small>Nessun agente: si creano in Utenti del Core con il ruolo <strong>Agente</strong> o <strong>Commerciale</strong>.</small></p>' : '') . '</fieldset>'
            . '<fieldset><legend>Appuntamento (facoltativo)</legend><label>Data e ora <input type="datetime-local" name="ap_at"></label><label>Modalità <select name="ap_mode">' . tpsCrmOptions(TpsCrm::APPOINTMENT_MODES, 'customer') . '</select></label><label>Luogo o link <input name="ap_place" maxlength="160"></label></fieldset>'
            . '<label>Valore stimato (€) <input name="value" inputmode="decimal" maxlength="16"></label><label>Chiusura prevista <input type="date" name="expected_close"></label>'
            . '<label>Etichette (separate da virgola) <input name="tags" maxlength="400" placeholder="es. ristoranti, natale"></label>'
            . '<label>Richiesta o note <textarea name="note" rows="3" maxlength="2000"></textarea></label>'
            . '<fieldset><legend>Consensi raccolti (solo quelli dati davvero dal contatto)</legend>' . $cons . '<label>Versione del testo informativo <input name="consent_version" maxlength="40" placeholder="es. 2026-12-10"></label></fieldset>'
            . '<label class="staff-check"><input type="checkbox" name="assign_me" value="1" checked> Responsabile interno: io</label>', 'Crea lead') . '</section>';
}

function tpsCrmAppointmentsView(TpsCrm $crm, array $user): string
{
    $mine = tpsCrmLimitedUser($user) ? (int)$user['id'] : null;
    $rows = '';
    foreach ($crm->appointments($mine) as $a) {
        $rows .= '<tr><td>' . tpsCrmE(tpsCrmTime($a['at'])) . '</td><td><a href="?section=crm&amp;tab=lead&amp;id=' . (int)$a['lead_id'] . '">' . tpsCrmE($a['company'] ?: 'lead #' . (int)$a['lead_id']) . '</a></td>'
            . '<td>' . tpsCrmE(TpsCrm::APPOINTMENT_MODES[$a['mode']] ?? $a['mode']) . ($a['place'] !== '' ? ' · ' . tpsCrmE($a['place']) : '') . '</td><td>' . tpsCrmOwnerName($crm, $a['agent_id'] === null ? null : (int)$a['agent_id'], $user) . '</td><td>' . tpsCrmE(TpsCrm::APPOINTMENT_OUTCOMES[$a['outcome']] ?? $a['outcome']) . '</td></tr>';
    }
    if ($rows === '') $rows = '<tr><td colspan="5">Nessun appuntamento in agenda.</td></tr>';
    return '<section class="panel"><h2>Appuntamenti</h2>' . ($mine ? '<p>I tuoi appuntamenti e quelli dei tuoi lead.</p>' : '') . '<div class="audit-scroll"><table><thead><tr><th>Quando</th><th>Lead</th><th>Dove</th><th>Agente</th><th>Esito</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
}

function tpsCrmTasksView(TpsCrm $crm, array $user): string
{
    $mine = tpsCrmLimitedUser($user) ? (int)$user['id'] : null;
    $rows = '';
    foreach ($crm->openTasks($mine) as $t) {
        $late = $t['due_at'] !== null && strtotime($t['due_at'] . ' UTC') < time();
        $rows .= '<tr><td>' . ($late ? '<strong>' : '') . tpsCrmE(tpsCrmTime($t['due_at'])) . ($late ? ' · in ritardo</strong>' : '') . '</td><td><a href="?section=crm&amp;tab=lead&amp;id=' . (int)$t['lead_id'] . '">' . tpsCrmE($t['title']) . '</a></td>'
            . '<td>' . tpsCrmOwnerName($crm, $t['owner_id'] === null ? null : (int)$t['owner_id'], $user) . '</td><td>' . tpsCrmForm($user, 'p_crm_task_done', '<input type="hidden" name="task" value="' . (int)$t['id'] . '"><input type="hidden" name="back" value="compiti">', 'Fatto', false, 'crm-inline') . '</td></tr>';
    }
    if ($rows === '') $rows = '<tr><td colspan="4">Nessun compito aperto.</td></tr>';
    return '<section class="panel"><h2>Compiti aperti</h2><div class="audit-scroll"><table><thead><tr><th>Scadenza</th><th>Compito</th><th>Assegnato a</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
}

function tpsCrmSettingsView(TpsCrm $crm, array $user): string
{
    $meta = $crm->stagesMeta();
    $listRows = static function (array $all, array $active, string $name, array $fixed) use ($meta): string {
        $out = ''; $i = 0; $st = $name === 'st';
        $num = static fn(string $n, int $i, int $v, int $max, bool $lock): string => $lock ? (string)$v : '<input type="number" name="' . $n . '[' . $i . ']" min="0" max="' . $max . '" value="' . $v . '" class="crm-num">';
        foreach ($all as $k => $label) {
            $closed = in_array($k, TpsCrm::CLOSED_STAGES, true);
            $out .= '<tr><td><input type="hidden" name="' . $name . '_key[' . $i . ']" value="' . tpsCrmE($k) . '"><input name="' . $name . '_label[' . $i . ']" maxlength="60" value="' . tpsCrmE($label) . '"></td>'
                . '<td>' . (in_array($k, $fixed, true) ? 'sempre' : '<input type="checkbox" name="' . $name . '_active[' . $i . ']" value="1"' . (isset($active[$k]) ? ' checked' : '') . '>') . '</td>'
                . ($st ? '<td>' . $num('st_prob', $i, $meta[$k]['prob'] ?? 50, 100, $closed) . '</td><td>' . $num('st_rot', $i, $meta[$k]['rot'] ?? 0, 365, $closed) . '</td>' : '') . '<td><code>' . tpsCrmE($k) . '</code></td></tr>';
            $i++;
        }
        for ($j = 0; $j < 2; $j++, $i++) $out .= '<tr><td><input name="' . $name . '_label[' . $i . ']" maxlength="60" placeholder="Nuova voce"></td><td><input type="checkbox" name="' . $name . '_active[' . $i . ']" value="1" checked></td>'
            . ($st ? '<td>' . $num('st_prob', $i, 50, 100, false) . '</td><td>' . $num('st_rot', $i, 0, 365, false) . '</td>' : '') . '<td>nuova</td></tr>';
        return $out;
    };
    $form = '<p>Etichette e ordine si cambiano qui (l\'ordine è quello delle righe). Le fasi <strong>Acquisito</strong>, <strong>Cliente</strong> e <strong>Perso</strong> restano sempre. Le voci spente non si propongono più, ma i lead che le hanno le conservano.</p>'
        . '<h3>Fasi di lavorazione</h3><p><small><strong>Probabilità</strong>: quanto è probabile chiudere un lead in quella fase (serve alla previsione pesata). <strong>Giorni max</strong>: oltre questo limite il lead è "fermo", diventa rosso e l\'agente riceve un compito (0 = nessun limite).</small></p>'
        . '<table><thead><tr><th>Etichetta</th><th>Attiva</th><th>Probabilità %</th><th>Giorni max</th><th>Codice</th></tr></thead><tbody>' . $listRows($crm->stages(false), $crm->stages(), 'st', TpsCrm::FIXED_STAGES) . '</tbody></table>'
        . '<h3>Fonti di acquisizione</h3><p><small>Meta Lead Ads, TikTok, Click-to-WhatsApp, newsletter ed e-commerce sono usate dai collegamenti automatici: spegnerle le toglie solo dai filtri e dall\'inserimento a mano.</small></p>'
        . '<table><thead><tr><th>Etichetta</th><th>Attiva</th><th>Codice</th></tr></thead><tbody>' . $listRows($crm->sources(false), $crm->sources(), 'so', []) . '</tbody></table>'
        . '<h3>Settori delle aziende</h3><label>Uno per riga <textarea name="sectors" rows="6" maxlength="3000">' . tpsCrmE(implode("\n", $crm->sectors())) . '</textarea></label>';
    $staffRows = '';
    foreach ($crm->staffList(['crm.leads', 'crm.manage', 'crm.view']) as $u) $staffRows .= '<li>' . tpsCrmE($u['username']) . ' · ' . tpsCrmE($u['role_label']) . '</li>';
    $log = '';
    foreach ($crm->accessLog(50) as $r) $log .= '<tr><td>' . tpsCrmE(tpsCrmTime($r['at'])) . '</td><td>' . tpsCrmOwnerName($crm, (int)$r['user_id'], $user) . '</td><td>' . tpsCrmE($r['action']) . '</td><td><code>' . tpsCrmE($r['target']) . '</code></td><td>' . tpsCrmE($r['reason']) . '</td></tr>';
    if ($log === '') $log = '<tr><td colspan="5">Nessuna consultazione registrata.</td></tr>';
    return '<section class="panel"><h2>Impostazioni di inserimento</h2>' . tpsCrmForm($user, 'p_crm_config', $form, 'Salva le impostazioni') . '</section>'
        . '<section class="panel"><h2>Operatori e agenti</h2><p>Sono un\'anagrafica unica del <strong>Core</strong>: si creano, sospendono e modificano solo in <strong>Utenti</strong> (ruoli <em>Agente</em>, <em>Commerciale</em>, <em>Marketing</em>, <em>Amministratore operativo</em>). Il CRM li legge da lì e ogni modulo TPS usa le stesse persone.</p>'
        . ($staffRows !== '' ? '<ul>' . $staffRows . '</ul>' : '<p>Nessun utente con accesso al CRM oltre a te.</p>') . '</section>'
        . '<section class="panel"><h2>Conservazione dei dati</h2><p>I contatti che non sono diventati clienti e restano senza attività oltre questo periodo vengono resi anonimi ogni notte. Valore da confermare con il consulente privacy (proposta: 365 giorni).</p>'
        . tpsCrmForm($user, 'p_crm_settings', '<label>Giorni di conservazione dei lead non convertiti <input type="number" name="retention_days" min="30" max="3650" required value="' . $crm->retentionDays() . '"></label>', 'Salva', true) . '</section>'
        . '<section class="panel"><h2>Registro delle consultazioni</h2><p>Ogni apertura di una scheda con dati in chiaro, modifica delle impostazioni e cancellazione restano qui.</p><div class="audit-scroll"><table><thead><tr><th>Quando</th><th>Chi</th><th>Azione</th><th>Oggetto</th><th>Dettaglio</th></tr></thead><tbody>' . $log . '</tbody></table></div></section>';
}

/** Bacheca: una colonna per fase attiva, schede trascinabili (assets/board.js) con modulo di riserva senza JavaScript. */
function tpsCrmBoard(TpsCrm $crm, array $q, array $user): string
{
    $f = ['stage' => ''];
    if (tpsCrmLimitedUser($user) || ($q['mine'] ?? '') === '1') $f['mine'] = (int)$user['id'];
    if (($q['tag'] ?? '') !== '') $f['tag'] = (string)$q['tag'];
    $leads = $crm->leads($f, 1000);
    $meta = $crm->stagesMeta();
    $fc = $crm->forecast(tpsCrmLimitedUser($user) ? (int)$user['id'] : null)['stages'];
    $cols = '';
    foreach ($crm->stages() as $k => $label) {
        if ($k === 'lost') continue;
        $cards = '';
        foreach ($leads as $r) {
            if ($r['stage'] !== $k) continue;
            $cards .= '<li class="crm-card' . ($r['stale'] ? ' is-stale' : '') . '" draggable="true" data-lead="' . (int)$r['id'] . '">'
                . '<a href="?section=crm&amp;tab=lead&amp;id=' . (int)$r['id'] . '"><strong>' . tpsCrmE($r['company'] !== '' ? $r['company'] : $r['name']) . '</strong></a>'
                . '<br><small>' . ($r['value_cents'] > 0 ? tpsCrmE(tpsCrmMoney($r['value_cents'])) . ' · ' : '') . (int)$r['days_in_stage'] . ' g' . ($r['stale'] ? ' · <strong class="crm-stale">fermo</strong>' : '') . ($r['agent_id'] !== null ? ' · ' . tpsCrmOwnerName($crm, $r['agent_id'], $user) : '') . '</small>'
                . ($r['tags'] ? '<br>' . tpsCrmTagChips($r['tags']) : '')
                . '<details><summary><small>Sposta</small></summary>' . tpsCrmForm($user, 'p_crm_stage', '<input type="hidden" name="lead" value="' . (int)$r['id'] . '"><input type="hidden" name="back" value="bacheca"><select name="stage">' . tpsCrmOptions($crm->stages(), $k) . '</select>', 'Sposta') . '</details></li>';
        }
        $sum = $fc[$k] ?? ['count' => 0, 'value' => 0, 'weighted' => 0];
        $cols .= '<section class="crm-col" data-stage="' . tpsCrmE($k) . '">'
            . '<h3>' . tpsCrmE($label) . ' <small>(' . (int)$sum['count'] . ')</small></h3><p><small>' . tpsCrmE(tpsCrmMoney((int)$sum['value'])) . ' · ' . (int)$meta[$k]['prob'] . '%'
            . ((int)$meta[$k]['rot'] > 0 ? ' · max ' . (int)$meta[$k]['rot'] . ' g' : '') . '</small></p><ul>' . $cards . '</ul></section>';
    }
    return '<section class="panel"><h2>Bacheca</h2><p>Trascina una scheda in un\'altra colonna per cambiare fase (oppure "Sposta"). Bordo rosso = lead fermo oltre i giorni massimi della fase. I lead persi non compaiono: sono nell\'elenco Lead.</p>'
        . '<form id="crm-board-move" method="post" action="./" hidden><input type="hidden" name="csrf" value="' . tpsCrmE($user['csrf'] ?? '') . '"><input type="hidden" name="section" value="crm"><input type="hidden" name="action" value="p_crm_stage"><input type="hidden" name="back" value="bacheca"><input type="hidden" name="lead" value=""><input type="hidden" name="stage" value=""></form>'
        . '<div class="crm-board">' . $cols . '</div>'
        . '<script src="./?plugin_asset=tps-crm/board.js&amp;v=' . tpsCrmAssetV('board.js') . '" defer></script></section>';
}

/** Import da CSV (crm.manage) ed export (crm.export, con password + Authenticator e motivo). */
function tpsCrmDataView(TpsCrm $crm, array $user): string
{
    $out = '';
    if (($user['can'])('crm.manage')) {
        $src = array_diff_key($crm->sources(), ['meta_lead_ads' => 1, 'tiktok_lead' => 1, 'ctwa' => 1, 'newsletter' => 1, 'commerce' => 1]);
        $out .= '<section class="panel"><h2>Importa da CSV</h2><p>Per liste di cold call, contatti raccolti alle fiere, vecchi file Excel (salvati come CSV). Prima riga = intestazioni, separatore <code>;</code> o <code>,</code>. Colonne riconosciute: '
            . '<code>azienda</code>, <code>piva</code>, <code>settore</code>, <code>citta</code>, <code>provincia</code>, <code>indirizzo</code>, <code>nome</code>, <code>ruolo</code>, <code>email</code>, <code>telefono</code>, <code>fonte</code>, <code>dettaglio_fonte</code>, <code>etichette</code>, <code>valore</code>, <code>chiusura_prevista</code> (AAAA-MM-GG), <code>note</code>. '
            . 'Aziende e contatti già presenti si uniscono, non si duplicano. Nessun consenso viene dato per scontato. Massimo 2000 righe e 2 MB.</p>'
            . '<form method="post" action="./" enctype="multipart/form-data" class="profile-forms"><input type="hidden" name="csrf" value="' . tpsCrmE($user['csrf'] ?? '') . '"><input type="hidden" name="section" value="crm">'
            . '<label>File CSV <input type="file" name="csv" accept=".csv,text/csv" required></label>'
            . '<label>Fonte se la colonna manca <select name="source">' . tpsCrmOptions($src + ['import' => $crm->sources(false)['import']], 'import') . '</select></label>'
            . '<label>Etichette da aggiungere a tutti <input name="tags" maxlength="200" placeholder="es. fiera-crotone-2026"></label>'
            . '<label>Agente da assegnare <select name="agent">' . tpsCrmStaffOptions($crm->agents(), null, 'Nessuno') . '</select></label>'
            . '<button name="action" value="p_crm_import">Importa</button></form></section>';
    }
    if (($user['can'])('crm.export')) {
        $out .= '<section class="panel"><h2>Esporta in CSV</h2><p>Il file contiene dati personali in chiaro: serve un motivo, password e codice Authenticator, e l\'export resta nel registro delle consultazioni. Si apre con Excel (separatore <code>;</code>).</p>'
            . tpsCrmForm($user, 'p_crm_export', '<label>Fase <select name="stage">' . tpsCrmOptions(['open' => 'Aperti'] + $crm->stages(false), '', 'Tutte') . '</select></label>'
                . '<label>Etichetta <select name="tag">' . tpsCrmOptions(array_combine(array_keys($crm->allTags()), array_keys($crm->allTags())) ?: [], '', 'Tutte') . '</select></label>'
                . '<label>Motivo <input name="reason" minlength="5" maxlength="200" required placeholder="es. lista per la campagna telefonica di gennaio"></label>', 'Scarica il CSV', true) . '</section>';
    }
    return $out;
}

/** Opzioni: notifiche email (indirizzo unico per ora; in futuro ogni email a chi è di competenza). */
function tpsCrmOptionsView(TpsCrm $crm, array $user): string
{
    $c = $crm->notifyConfig(); $st = $crm->notifyStatus();
    $ev = '';
    foreach (TpsCrm::NOTIFY_EVENTS as $k => $label) $ev .= '<label><input type="checkbox" name="ev_' . $k . '" value="1"' . ($c['events'][$k] ? ' checked' : '') . '> ' . tpsCrmE($label) . '</label>';
    $state = $c['to'] === '' ? '<p><strong>Notifiche spente</strong>: nessun indirizzo impostato.</p>'
        : '<p>Notifiche attive verso <strong>' . tpsCrmE($c['to']) . '</strong>. Inviate negli ultimi 7 giorni: ' . $st['sent_7d'] . ($st['last_sent'] ? ' (ultima ' . tpsCrmE(tpsCrmTime($st['last_sent'])) . ')' : '')
          . ' · in coda: ' . $st['queued'] . ' · non riuscite: ' . $st['failed'] . '.</p>'
          . ($st['last_error'] !== '' && ($st['queued'] + $st['failed']) > 0 ? '<p role="alert" class="crm-alert">Ultimo errore: ' . tpsCrmE($st['last_error']) . '</p>' : '');
    return '<section class="panel"><h2>Notifiche email</h2>'
        . '<p>Un\'email per ogni lead acquisito da qualsiasi canale (sito, Facebook, Instagram, Lead Ads, WhatsApp, cold call, agenti, inserimento a mano…) e per ogni cambio di fase, con chi l\'ha fatto e il link alla scheda. Un import CSV manda una sola email di riepilogo.</p>'
        . '<p><small>Per ora tutte le notifiche vanno a un unico indirizzo; più avanti ognuna potrà andare a chi è di competenza (agente, responsabile, marketing). '
        . 'Le email partono dall\'SMTP configurato nel pannello tecnico (SMTP) e contengono nome, azienda, fonte, fase, agente e valore, mai email o telefono del contatto. Se l\'invio non riesce si ritenta ogni ora, fino a 5 volte.</small></p>'
        . $state
        . tpsCrmForm($user, 'p_crm_notify', '<label>Indirizzo email per le notifiche (vuoto = spente) <input type="email" name="to" maxlength="254" value="' . tpsCrmE($c['to']) . '" placeholder="es. vendite@esempio.it"></label>'
            . '<fieldset><legend>Cosa notificare</legend>' . $ev . '</fieldset>', 'Salva', true)
        . ($c['to'] !== '' ? tpsCrmForm($user, 'p_crm_notify_test', '', 'Invia un\'email di prova') : '')
        . ($st['failed'] > 0 ? tpsCrmForm($user, 'p_crm_notify_retry', '', 'Ritenta le ' . $st['failed'] . ' non riuscite') : '')
        . '</section>';
}

/** Azioni operative del CRM. @return array{notice:string, query?:string} */
function tpsCrmOpAction(TpsCrm $crm, string $act, array $post, array $user, array $files = [], ?Closure $mail = null): array
{
    $uid = (int)$user['id'];
    $leadId = (int)($post['lead'] ?? 0);
    $back = static fn(int $id): string => 'tab=lead&id=' . $id;
    $guard = static function (int $id) use ($crm, $user): void {
        $l = $crm->lead($id);
        if (!TpsCrm::canSee($l, $user)) throw new RuntimeException('lead non assegnato a te');
        if ($l['contact']['anonymized_at']) throw new RuntimeException('contatto anonimizzato');
    };
    $manage = ($user['can'])('crm.manage');
    switch ($act) {
        case 'p_crm_new':
            $consents = [];
            foreach (array_keys(TpsCrm::PURPOSES) as $p) if (($post['consent_' . $p] ?? '') === '1') $consents[$p] = true;
            $source = (string)($post['source'] ?? 'manual');
            if (!isset($crm->manualSources()[$source])) throw new InvalidArgumentException('fonte non valida');
            $company = ($post['kind'] ?? '') === 'company' ? tpsCrmCompanyFromPost($post) : null;
            if ($company !== null && trim($company['name']) === '') throw new InvalidArgumentException('per un\'azienda serve la ragione sociale');
            $in = ['source' => $source, 'source_detail' => $post['source_detail'] ?? '', 'name' => $post['r1_name'] ?? '', 'job_title' => $post['r1_job'] ?? '',
                'email' => $post['r1_email'] ?? '', 'phone' => $post['r1_phone'] ?? '', 'lang' => $post['lang'] ?? '', 'country' => $company['country'] ?? ($post['country'] ?? ''),
                'note' => $post['note'] ?? '', 'consents' => $consents, 'consent_version' => $post['consent_version'] ?? '', 'stage' => $post['stage'] ?? 'new',
                'agent_id' => $manage ? ($post['agent'] ?? null) : null, 'owner_id' => ($post['assign_me'] ?? '') === '1' || tpsCrmLimitedUser($user) ? $uid : null,
                'tags' => explode(',', (string)($post['tags'] ?? ''))];
            if (trim((string)($post['value'] ?? '')) !== '') $in['value'] = $post['value'];
            if (trim((string)($post['expected_close'] ?? '')) !== '') $in['expected_close'] = $post['expected_close'];
            if ($company !== null) $in['company'] = $company;
            if (!empty($post['ap_at'])) $in['appointment'] = ['at' => $post['ap_at'], 'mode' => $post['ap_mode'] ?? 'customer', 'place' => $post['ap_place'] ?? ''];
            $r = $crm->upsertLead($in, $uid);
            if ($company !== null) {
                $cid = (int)($crm->lead($r['lead_id'])['company_id'] ?? 0);
                for ($i = 2; $i <= 3; $i++) if (trim((string)($post['r' . $i . '_name'] ?? '')) !== '')
                    $crm->addReferent($cid, ['name' => $post['r' . $i . '_name'], 'job_title' => $post['r' . $i . '_job'] ?? '', 'email' => $post['r' . $i . '_email'] ?? '', 'phone' => $post['r' . $i . '_phone'] ?? ''], $uid);
            }
            return ['notice' => $r['created'] ? 'Lead creato.' : 'Il contatto o l\'azienda esistevano già: richiesta aggiunta al lead aperto.', 'query' => $back($r['lead_id'])];
        case 'p_crm_stage':
            $guard($leadId);
            $crm->setStage($leadId, (string)($post['stage'] ?? ''), $uid, (string)($post['reason'] ?? ''));
            return ['notice' => 'Fase aggiornata.', 'query' => ($post['back'] ?? '') === 'bacheca' ? 'tab=bacheca' : $back($leadId)];
        case 'p_crm_deal':
            $guard($leadId);
            $crm->setDeal($leadId, (string)($post['value'] ?? ''), (string)($post['expected_close'] ?? ''), $uid);
            return ['notice' => 'Valore salvato.', 'query' => $back($leadId)];
        case 'p_crm_tags':
            $guard($leadId);
            $crm->setTags($leadId, explode(',', (string)($post['tags'] ?? '')), $uid);
            return ['notice' => 'Etichette salvate.', 'query' => $back($leadId)];
        case 'p_crm_import':
            $f = $files['csv'] ?? null;
            if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name']) && !defined('TPS_CRM_TEST_UPLOADS')) throw new InvalidArgumentException('carica un file CSV');
            if ((int)($f['size'] ?? 0) > 2_097_152) throw new InvalidArgumentException('file troppo grande (massimo 2 MB)');
            $res = $crm->importCsv((string)file_get_contents((string)$f['tmp_name']), (string)($post['source'] ?? 'import'), explode(',', (string)($post['tags'] ?? '')), ($post['agent'] ?? '') === '' ? null : (int)$post['agent'], $uid);
            return ['notice' => 'Import: ' . $res['created'] . ' lead nuovi, ' . $res['merged'] . ' uniti a lead esistenti' . ($res['errors'] ? ', ' . count($res['errors']) . ' righe scartate (' . implode('; ', array_slice($res['errors'], 0, 5)) . ')' : '') . '.', 'query' => 'tab=dati'];
        case 'p_crm_export':
            $filter = ['stage' => (string)($post['stage'] ?? '')];
            if (($post['tag'] ?? '') !== '') $filter['tag'] = (string)$post['tag'];
            $csv = $crm->exportCsv($filter, $uid, (string)($post['reason'] ?? ''));
            return ['notice' => 'Export pronto.', 'download' => ['name' => 'crm-lead-' . gmdate('Ymd-His') . '.csv', 'type' => 'text/csv; charset=utf-8', 'body' => $csv]];
        case 'p_crm_note':
            $guard($leadId);
            $crm->addNote($leadId, (string)($post['text'] ?? ''), $uid, (string)($post['kind'] ?? 'note'));
            return ['notice' => 'Aggiunto alla cronologia.', 'query' => $back($leadId)];
        case 'p_crm_task':
            $guard($leadId);
            $l = $crm->lead($leadId);
            $crm->addTask($leadId, (string)($post['title'] ?? ''), (string)($post['due'] ?? ''), $l['owner_id'] === null ? $uid : (int)$l['owner_id'], $uid);
            return ['notice' => 'Compito aggiunto.', 'query' => $back($leadId)];
        case 'p_crm_task_done':
            $taskId = (int)($post['task'] ?? 0);
            $lid = $crm->taskLead($taskId);
            if ($lid === null) throw new InvalidArgumentException('compito non trovato');
            $guard($lid);
            $lid = $crm->completeTask($taskId, $uid);
            return ['notice' => 'Compito completato.', 'query' => ($post['back'] ?? '') === 'compiti' ? 'tab=compiti' : $back($lid)];
        case 'p_crm_appointment':
            $guard($leadId);
            $crm->addAppointment($leadId, (string)($post['at'] ?? ''), (string)($post['mode'] ?? 'office'), (string)($post['place'] ?? ''), $manage && ($post['agent'] ?? '') !== '' ? (int)$post['agent'] : null, (string)($post['note'] ?? ''), $uid);
            return ['notice' => 'Appuntamento fissato.', 'query' => $back($leadId)];
        case 'p_crm_appointment_outcome':
            $aid = (int)($post['appointment'] ?? 0);
            $lid = $crm->appointmentLead($aid) ?? throw new InvalidArgumentException('appuntamento non trovato');
            $guard($lid);
            $crm->setAppointmentOutcome($aid, (string)($post['outcome'] ?? ''), $uid);
            return ['notice' => 'Esito registrato.', 'query' => $back($lid)];
        case 'p_crm_agent':
            $guard($leadId);
            $crm->setAgent($leadId, ($post['agent'] ?? '') === '' ? null : (int)$post['agent'], $uid);
            return ['notice' => 'Agente salvato.', 'query' => $back($leadId)];
        case 'p_crm_assign':
            $guard($leadId);
            $owner = ($post['owner'] ?? '') === '' ? null : (int)$post['owner'];
            if ($owner !== null && $owner !== $uid && $crm->staff !== null && !isset($crm->staffList(['dashboard.view'])[$owner])) throw new InvalidArgumentException('utente non presente nell\'anagrafica del Core');
            $crm->assign($leadId, $owner, $uid);
            return ['notice' => 'Responsabile salvato.', 'query' => $back($leadId)];
        case 'p_crm_consent':
            $guard($leadId);
            $crm->setConsent($crm->contactIdOfLead($leadId), (string)($post['purpose'] ?? ''), ($post['granted'] ?? '') === '1', 'manual', (string)($post['version'] ?? ''), $uid);
            return ['notice' => 'Consenso registrato.', 'query' => $back($leadId)];
        case 'p_crm_company_save':
            $cid = (int)($post['company'] ?? 0);
            $crm->updateCompany($cid, tpsCrmCompanyFromPost($post), $uid);
            return ['notice' => 'Azienda salvata.', 'query' => 'tab=aziende&id=' . $cid];
        case 'p_crm_referent':
            $cid = (int)($post['company'] ?? 0);
            $crm->addReferent($cid, ['name' => $post['name'] ?? '', 'job_title' => $post['job_title'] ?? '', 'email' => $post['email'] ?? '', 'phone' => $post['phone'] ?? '', 'is_primary' => ($post['is_primary'] ?? '') === '1'], $uid);
            return ['notice' => 'Referente aggiunto.', 'query' => 'tab=aziende&id=' . $cid];
        case 'p_crm_config':
            $rows = static function (string $n) use ($post): array {
                $out = [];
                foreach ((array)($post[$n . '_label'] ?? []) as $i => $label) {
                    $row = ['key' => (string)(((array)($post[$n . '_key'] ?? []))[$i] ?? ''), 'label' => (string)$label, 'active' => (((array)($post[$n . '_active'] ?? []))[$i] ?? '') === '1'];
                    if ($n === 'st') { if (isset(((array)($post['st_prob'] ?? []))[$i])) $row['prob'] = (int)$post['st_prob'][$i]; if (isset(((array)($post['st_rot'] ?? []))[$i])) $row['rot'] = (int)$post['st_rot'][$i]; }
                    $out[] = $row;
                }
                return $out;
            };
            $crm->saveConfig($rows('st'), $rows('so'), preg_split('/\R/', (string)($post['sectors'] ?? '')) ?: [], $uid);
            return ['notice' => 'Impostazioni di inserimento salvate.', 'query' => 'tab=impostazioni'];
        case 'p_crm_erase':
            if (($post['confirm'] ?? '') !== 'yes') throw new InvalidArgumentException('conferma mancante');
            $l = $crm->lead($leadId);
            $crm->anonymizeContact((int)$l['contact']['id'], $uid, 'richiesta');
            $crm->logAccess($uid, 'erase', 'lead:' . $l['uuid'], 'richiesta dell\'interessato');
            return ['notice' => 'Dati della persona cancellati.', 'query' => $back($leadId)];
        case 'p_crm_notify':
            $host = (string)($_SERVER['HTTP_HOST'] ?? '');
            $url = preg_match('/^[a-z0-9.-]+(:\d+)?$/D', $host) ? 'https://' . $host . rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/backend/index.php'))), '/') . '/' : $crm->notifyConfig()['url'];
            $crm->saveNotifyConfig((string)($post['to'] ?? ''), array_map(fn($k) => ($post['ev_' . $k] ?? '') === '1', array_combine(array_keys(TpsCrm::NOTIFY_EVENTS), array_keys(TpsCrm::NOTIFY_EVENTS))), $url, $uid);
            return ['notice' => trim((string)($post['to'] ?? '')) === '' ? 'Notifiche spente.' : 'Notifiche salvate. Usa "Invia un\'email di prova" per verificare.', 'query' => 'tab=opzioni'];
        case 'p_crm_notify_test':
            if ($mail === null) throw new RuntimeException('invio email non disponibile');
            $crm->sendTestNotification($mail);
            return ['notice' => 'Email di prova inviata a ' . $crm->notifyConfig()['to'] . '.', 'query' => 'tab=opzioni'];
        case 'p_crm_notify_retry':
            return ['notice' => $crm->retryNotifications() . ' notifiche rimesse in coda.', 'query' => 'tab=opzioni'];
        case 'p_crm_settings':
            $d = (int)($post['retention_days'] ?? 0);
            if ($d < 30 || $d > 3650) throw new InvalidArgumentException('periodo non valido (30–3650 giorni)');
            $crm->setSetting('retention_days', (string)$d);
            return ['notice' => 'Impostazioni salvate.', 'query' => 'tab=impostazioni'];
    }
    throw new InvalidArgumentException('azione sconosciuta');
}
