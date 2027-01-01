<?php
declare(strict_types=1);
// TPS Newsletter e Social — sezione "Newsletter" della dashboard operativa (Runtime 1.1): email (archivio e coda),
// nuova email, iscritti. Le azioni sono POST con CSRF del Core e permesso newsletter.manage.

const TPS_NL_TZ = 'Europe/Rome';

function tpsNlTime(?string $utc): string
{
    if (!$utc) return '—';
    $d = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    return $d->setTimezone(new DateTimeZone(TPS_NL_TZ))->format('d/m/Y H:i');
}

function tpsNlOpForm(array $user, string $action, string $inner, string $button, string $class = ''): string
{
    return '<form method="post" action="./" class="' . tpsNlEsc($class) . '" style="display:inline-block;margin:0 6px 6px 0"><input type="hidden" name="csrf" value="' . tpsNlEsc($user['csrf'] ?? '') . '">'
        . '<input type="hidden" name="section" value="newsletter">' . $inner . '<button name="action" value="' . tpsNlEsc($action) . '">' . tpsNlEsc($button) . '</button></form>';
}

function tpsNlTabs(string $tab): string
{
    $out = '<nav class="panel" aria-label="Newsletter" style="display:flex;gap:16px;flex-wrap:wrap">';
    foreach (['email' => 'Email inviate e programmate', 'nuova' => '+ Nuova email', 'iscritti' => 'Iscritti'] as $id => $label) {
        $out .= '<a href="?section=newsletter&amp;tab=' . $id . '"' . ($tab === $id ? ' aria-current="page" style="font-weight:bold"' : '') . '>' . tpsNlEsc($label) . '</a>';
    }
    return $out . '</nav>';
}

function tpsNlOpRender(TwcPluginApi $tps, array $q, array $user): string
{
    $site = tpsNlSiteConfig();
    if ($site === null) return '<section class="panel"><h2>Newsletter</h2><p role="alert">Configurazione del sito non trovata (adattatore api/newsletter.php assente).</p></section>';
    $nl = tpsNlPanel($tps);
    $tab = in_array($q['tab'] ?? '', ['email', 'nuova', 'iscritti'], true) ? $q['tab'] : 'email';
    $st = $nl->stats();
    $c = $st['counts'];
    $last = $nl->meta('queue_last_run');
    $late = $last === null || strtotime($last) < time() - 3 * 3600;
    $head = '<section class="panel"><h2>Newsletter</h2><dl class="health">'
        . '<div><dt>Iscritti confermati</dt><dd>' . (int)($c['confirmed'] ?? 0) . '</dd></div>'
        . '<div><dt>In attesa di conferma</dt><dd>' . (int)($c['pending'] ?? 0) . '</dd></div>'
        . '<div><dt>Cancellati</dt><dd>' . (int)($c['unsubscribed'] ?? 0) . '</dd></div>'
        . '<div><dt>In coda</dt><dd>' . count($nl->campaigns('scheduled', 500)) + count($nl->campaigns('sending', 500)) . '</dd></div></dl>'
        . '<p>Ogni nuovo contenuto pubblicato (ricette, Calabria e percorsi, dispensa, racconti) prepara un\'email che parte da sola dopo '
        . tpsNlEsc((string)($site['auto']['delay_hours'] ?? 2)) . ' ore: nel frattempo puoi vederla, fermarla o inviarla subito.</p>'
        . '<p' . ($late ? ' role="alert"' : '') . '>Ultimo controllo automatico: <strong>' . tpsNlEsc(tpsNlTime($last)) . '</strong>'
        . ($late ? ' — il controllo orario non risulta attivo: usa il pulsante qui sotto o verifica il cron del Core.' : '') . '</p>'
        . tpsNlOpForm($user, 'p_nl_tick', '', 'Controlla i nuovi contenuti e invia la coda adesso') . '</section>';
    $body = match ($tab) {
        'nuova' => tpsNlOpEditor($nl, $q, $user),
        'iscritti' => tpsNlOpSubscribers($nl, $q, $user),
        default => isset($q['id']) ? tpsNlOpCampaign($nl, (int)$q['id'], $q, $user) : tpsNlOpCampaigns($nl),
    };
    return $head . tpsNlTabs($tab) . $body;
}

function tpsNlStatusLabel(array $c): string
{
    $s = TpsNewsletter::STATUSES[$c['status']] ?? $c['status'];
    if ($c['status'] === 'scheduled') $s .= ' · parte dopo le ' . tpsNlTime($c['send_after']);
    if ($c['status'] === 'sending') $s .= ' · ' . (int)$c['recipients'] . ' inviate finora';
    return $s;
}

function tpsNlOpCampaigns(TpsNewsletter $nl): string
{
    $first = (string)$nl->cfg['langs'][0];
    $rows = '';
    foreach ($nl->campaigns(null, 200) as $c) {
        $date = $c['sent_at'] ?: ($c['send_after'] ?: $c['created_at']);
        $rows .= '<tr><td>' . tpsNlEsc(tpsNlTime($date)) . '</td><td>' . ($c['kind'] === 'auto' ? 'Automatica' : 'Manuale') . '</td>'
            . '<td><a href="?section=newsletter&amp;tab=email&amp;id=' . $c['id'] . '">' . tpsNlEsc($c['subject'][$first] ?? '') . '</a></td>'
            . '<td>' . tpsNlEsc(tpsNlStatusLabel($c)) . '</td><td>' . ($c['status'] === 'sent' ? (int)$c['recipients'] . ((int)$c['failed'] ? ' (' . (int)$c['failed'] . ' non riuscite)' : '') : '—') . '</td></tr>';
    }
    if ($rows === '') $rows = '<tr><td colspan="5">Ancora nessuna email. Le email automatiche compaiono qui quando viene pubblicato un nuovo contenuto.</td></tr>';
    return '<section class="panel"><h2>Archivio e coda</h2><p>Archivio pubblico: <a href="' . tpsNlEsc($nl->archiveUrl($first)) . '" target="_blank" rel="noopener">' . tpsNlEsc($nl->archiveUrl($first)) . '</a></p>'
        . '<div class="audit-scroll"><table><thead><tr><th>Data</th><th>Tipo</th><th>Oggetto</th><th>Stato</th><th>Destinatari</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
}

function tpsNlOpCampaign(TpsNewsletter $nl, int $id, array $q, array $user): string
{
    $c = $nl->campaign($id);
    if (!$c) return '<section class="panel"><p role="alert">Email non trovata.</p></section>';
    $langs = array_keys($c['subject']);
    $l = in_array($q['l'] ?? '', $langs, true) ? $q['l'] : $langs[0];
    $m = $nl->renderCampaign($c, $l);
    $hid = '<input type="hidden" name="id" value="' . $id . '">';
    $switch = [];
    foreach ($langs as $x) $switch[] = $x === $l ? '<strong>' . strtoupper($x) . '</strong>' : '<a href="?section=newsletter&amp;tab=email&amp;id=' . $id . '&amp;l=' . $x . '">' . strtoupper($x) . '</a>';
    $act = '';
    if (in_array($c['status'], ['scheduled', 'sending'], true)) $act .= tpsNlOpForm($user, 'p_nl_stop', $hid, 'Ferma l\'invio');
    if ($c['status'] === 'scheduled') $act .= tpsNlOpForm($user, 'p_nl_now', $hid, 'Invia subito');
    if (in_array($c['status'], ['draft', 'stopped'], true)) {
        if ($c['kind'] === 'manual') $act .= '<a class="staff-link" style="margin-right:10px" href="?section=newsletter&amp;tab=nuova&amp;id=' . $id . '">Modifica</a>';
        $act .= tpsNlOpForm($user, 'p_nl_now', $hid . '<label style="display:block"><input type="checkbox" name="confirm" value="yes" required> Confermo l\'invio a tutti gli iscritti confermati</label>', 'Invia a tutti');
        $act .= tpsNlOpForm($user, 'p_nl_delete', $hid, 'Elimina');
    }
    $act .= tpsNlOpForm($user, 'p_nl_test', $hid . '<input type="hidden" name="lang" value="' . tpsNlEsc($l) . '">', 'Prova in ' . strtoupper($l) . ' a ' . $nl->cfg['from']);
    $info = '<dl class="health"><div><dt>Stato</dt><dd>' . tpsNlEsc(tpsNlStatusLabel($c)) . '</dd></div>'
        . '<div><dt>Tipo</dt><dd>' . ($c['kind'] === 'auto' ? 'Automatica' : 'Manuale') . '</dd></div>'
        . '<div><dt>Creata</dt><dd>' . tpsNlEsc(tpsNlTime($c['created_at'])) . ' · ' . tpsNlEsc((string)$c['created_by']) . '</dd></div>'
        . ($c['sent_at'] ? '<div><dt>Inviata</dt><dd>' . tpsNlEsc(tpsNlTime($c['sent_at'])) . ' · ' . (int)$c['recipients'] . ' destinatari</dd></div>' : '') . '</dl>'
        . ($c['note'] ? '<p>' . tpsNlEsc($c['note']) . '</p>' : '')
        . ($c['status'] === 'sent' ? '<p>Online: <a href="' . tpsNlEsc($nl->readOnlineUrl($c, $l)) . '" target="_blank" rel="noopener">' . tpsNlEsc($nl->readOnlineUrl($c, $l)) . '</a></p>' : '');
    return '<section class="panel"><p><a href="?section=newsletter&amp;tab=email">← Tutte le email</a></p><h2>' . tpsNlEsc($m['subject']) . '</h2>' . $info
        . '<p>Lingua: ' . implode(' · ', $switch) . ' (gli iscritti ricevono la loro lingua; se manca, l\'italiano)</p><div>' . $act . '</div>'
        . '<iframe title="Anteprima" sandbox="" style="width:100%;height:720px;border:1px solid #ddd;border-radius:8px;background:#fff" srcdoc="' . tpsNlEsc($m['html']) . '"></iframe></section>';
}

function tpsNlOpEditor(TpsNewsletter $nl, array $q, array $user): string
{
    $c = isset($q['id']) ? $nl->campaign((int)$q['id']) : null;
    if ($c && ($c['kind'] !== 'manual' || !in_array($c['status'], ['draft', 'stopped'], true))) $c = null;
    $fields = '';
    foreach ($nl->cfg['langs'] as $i => $l) {
        if (!isset($nl->cfg['texts'][$l])) continue;
        $src = $c['source'][$l] ?? ['subject' => '', 'body' => ''];
        $fields .= '<fieldset style="margin:0 0 14px"><legend>' . strtoupper($l) . ($i === 0 ? ' (obbligatoria)' : ' (facoltativa: se vuota, chi legge in ' . strtoupper($l) . ' riceve l\'italiano)') . '</legend>'
            . '<label>Oggetto <input name="subject_' . $l . '" maxlength="150" value="' . tpsNlEsc($src['subject']) . '"' . ($i === 0 ? ' required' : '') . '></label>'
            . '<label>Testo <textarea name="body_' . $l . '" rows="' . ($i === 0 ? 14 : 8) . '" maxlength="20000"' . ($i === 0 ? ' required' : '') . '>' . tpsNlEsc($src['body']) . '</textarea></label></fieldset>';
    }
    return '<section class="panel profile-forms"><h2>' . ($c ? 'Modifica email' : 'Nuova email') . '</h2>'
        . '<p>Formato del testo: una riga vuota separa i paragrafi; <code>## Titolo</code>; righe che iniziano con <code>- </code> per un elenco; <code>**grassetto**</code>; <code>[testo del link](https://…)</code>. Gli indirizzi https:// diventano link. Saluto, piè di pagina, "leggi online" e cancellazione si aggiungono da soli.</p>'
        . '<form method="post" action="./"><input type="hidden" name="csrf" value="' . tpsNlEsc($user['csrf'] ?? '') . '"><input type="hidden" name="section" value="newsletter">'
        . ($c ? '<input type="hidden" name="id" value="' . $c['id'] . '">' : '') . $fields
        . '<button name="action" value="p_nl_save">Salva e vedi l\'anteprima</button></form><p>Dopo il salvataggio: anteprima, prova a ' . tpsNlEsc($nl->cfg['from']) . ' e invio.</p></section>';
}

function tpsNlOpSubscribers(TpsNewsletter $nl, array $q, array $user): string
{
    $f = ['q' => (string)($q['q'] ?? ''), 'status' => (string)($q['status'] ?? ''), 'lang' => (string)($q['lang'] ?? ''), 'page' => (int)($q['page'] ?? 1)];
    $r = $nl->subscribers($f);
    $opt = static fn(array $list, string $cur) => implode('', array_map(static fn($k, $v) => '<option value="' . tpsNlEsc($k) . '"' . ($k === $cur ? ' selected' : '') . '>' . tpsNlEsc($v) . '</option>', array_keys($list), $list));
    $langs = ['' => 'Tutte le lingue'] + array_combine($nl->cfg['langs'], array_map('strtoupper', $nl->cfg['langs']));
    $form = '<form method="get" action="./" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end"><input type="hidden" name="section" value="newsletter"><input type="hidden" name="tab" value="iscritti">'
        . '<label>Cerca email <input name="q" maxlength="100" value="' . tpsNlEsc($f['q']) . '"></label>'
        . '<label>Stato <select name="status">' . $opt(['' => 'Tutti'] + TpsNewsletter::SUB_STATUS, $f['status']) . '</select></label>'
        . '<label>Lingua <select name="lang">' . $opt($langs, $f['lang']) . '</select></label><button>Filtra</button></form>';
    $rows = '';
    foreach ($r['rows'] as $s) {
        $rows .= '<tr><td>' . tpsNlEsc($s['email']) . '</td><td>' . tpsNlEsc(strtoupper((string)$s['lang'])) . '</td><td>' . tpsNlEsc(TpsNewsletter::SUB_STATUS[$s['status']] ?? $s['status']) . (tpsNlExpired($nl, $s) ? ' · link scaduto' : '') . '</td>'
            . '<td>' . tpsNlEsc(tpsNlTime($s['created_at'])) . '</td><td>' . tpsNlEsc(tpsNlTime($s['confirmed_at'])) . '</td><td>' . tpsNlEsc((string)$s['source']) . '</td><td>'
            . ($s['status'] !== 'pending' ? '' : (($block = $nl->resendBlock($s)) === '' ? tpsNlOpForm($user, 'p_nl_resend', '<input type="hidden" name="id" value="' . (int)$s['id'] . '"><input type="hidden" name="back" value="' . tpsNlEsc(http_build_query(['tab' => 'iscritti'] + array_filter($f))) . '">', 'Invia di nuovo la conferma') : '<span>' . tpsNlEsc(ucfirst($block)) . '</span> '))
            . ($s['status'] !== 'unsubscribed' ? tpsNlOpForm($user, 'p_nl_unsub', '<input type="hidden" name="email" value="' . tpsNlEsc($s['email']) . '"><input type="hidden" name="back" value="' . tpsNlEsc(http_build_query(['tab' => 'iscritti'] + array_filter($f))) . '">', 'Cancella') : tpsNlEsc(tpsNlTime($s['unsubscribed_at'])))
            . '</td></tr>';
    }
    if ($rows === '') $rows = '<tr><td colspan="7">Nessun iscritto con questi filtri.</td></tr>';
    $pager = '';
    if ($r['pages'] > 1) {
        $base = '?section=newsletter&amp;' . tpsNlEsc(http_build_query(['tab' => 'iscritti', 'q' => $f['q'], 'status' => $f['status'], 'lang' => $f['lang']]));
        $pager = '<p>Pagina ' . $r['page'] . ' di ' . $r['pages'] . ($r['page'] > 1 ? ' · <a href="' . $base . '&amp;page=' . ($r['page'] - 1) . '">← precedente</a>' : '') . ($r['page'] < $r['pages'] ? ' · <a href="' . $base . '&amp;page=' . ($r['page'] + 1) . '">successiva →</a>' : '') . '</p>';
    }
    return '<section class="panel"><h2>Iscritti (' . $r['total'] . ')</h2>' . $form
        . '<p>"Cancella" registra la revoca (l\'indirizzo resta come prova e non riceve più nulla). Gli indirizzi sono dati personali: non copiarli fuori dal pannello.</p>'
        . '<div class="audit-scroll"><table><thead><tr><th>Email</th><th>Lingua</th><th>Stato</th><th>Iscrizione</th><th>Conferma</th><th>Fonte</th><th>Azioni</th></tr></thead><tbody>' . $rows . '</tbody></table></div>' . $pager . '</section>';
}

// ------------------------------------------------------------------------------------------------ azioni

/** @return array{notice:string,query?:string} */
function tpsNlOpAction(TwcPluginApi $tps, string $act, array $post, array $user): array
{
    $nl = tpsNlPanel($tps);
    $id = (int)($post['id'] ?? 0);
    $back = 'tab=email' . ($id ? '&id=' . $id : '');
    switch ($act) {
        case 'p_nl_save':
            $subject = []; $body = []; $source = [];
            foreach ($nl->cfg['langs'] as $l) {
                $s = trim((string)($post['subject_' . $l] ?? '')); $b = trim((string)($post['body_' . $l] ?? ''));
                if (mb_strlen($s) > 150 || mb_strlen($b) > 20000) throw new InvalidArgumentException('testo troppo lungo');
                if ($s === '' && $b === '') continue;
                if ($s === '' || $b === '') throw new InvalidArgumentException('in ' . strtoupper($l) . ' servono sia l\'oggetto sia il testo');
                $subject[$l] = $s; $body[$l] = TpsNewsletter::markdownLite($b, (string)$nl->cfg['accent']); $source[$l] = ['subject' => $s, 'body' => $b];
            }
            if ($id) { $nl->updateDraft($id, $subject, $body, $source); }
            else { $id = (int)$nl->createCampaign('manual', $subject, $body, 'draft', null, (string)$user['username'], null, $source); }
            return ['notice' => 'Email salvata come bozza. Controlla l\'anteprima, fai una prova e poi invia.', 'query' => 'tab=email&id=' . $id];
        case 'p_nl_test':
            $ok = $nl->testCampaign($id, (string)($post['lang'] ?? 'it'));
            return ['notice' => $ok ? 'Prova inviata a ' . $nl->cfg['from'] . '.' : 'Prova non inviata: il server di posta ha rifiutato l\'invio.', 'query' => $back . '&l=' . rawurlencode((string)($post['lang'] ?? 'it'))];
        case 'p_nl_now':
            $c = $nl->campaign($id);
            if ($c && $c['status'] !== 'scheduled' && ($post['confirm'] ?? '') !== 'yes') throw new InvalidArgumentException('conferma l\'invio a tutti gli iscritti');
            $nl->schedule($id);
            $r = $nl->processQueue();
            return ['notice' => 'Invio avviato: ' . $r['sent'] . ' email spedite adesso' . ($r['failed'] ? ', ' . $r['failed'] . ' non riuscite' : '') . '. Il resto parte con il controllo orario.', 'query' => $back];
        case 'p_nl_stop':
            $nl->stop($id, 'Fermata da ' . $user['username'] . ' il ' . tpsNlTime($nl->now()) . '.');
            return ['notice' => 'Invio fermato.', 'query' => $back];
        case 'p_nl_delete':
            $nl->deleteDraft($id);
            return ['notice' => 'Email eliminata.', 'query' => 'tab=email'];
        case 'p_nl_unsub':
            $email = (string)($post['email'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('indirizzo non valido');
            $ok = $nl->unsubscribeEmail($email);
            $q = (string)($post['back'] ?? 'tab=iscritti');
            return ['notice' => $ok ? 'Indirizzo cancellato dalla newsletter.' : 'Indirizzo non presente tra gli iscritti attivi.', 'query' => preg_match('/^[A-Za-z0-9_=&.%-]{0,300}$/D', $q) ? $q : 'tab=iscritti'];
        case 'p_nl_resend':
            $q = (string)($post['back'] ?? 'tab=iscritti');
            return ['notice' => tpsNlResend($nl, $id), 'query' => preg_match('/^[A-Za-z0-9_=&.%-]{0,300}$/D', $q) ? $q : 'tab=iscritti'];
        case 'p_nl_tick':
            $r = tpsNlTick($tps);
            $a = $r['auto'];
            $n = count($a['new']);
            $msg = $a['seeded'] ? 'Primo avvio: registrati ' . $a['seeded'] . ' contenuti già online (nessuna email). ' : ($n ? $n . ' nuovi contenuti: email programmate. ' : 'Nessun nuovo contenuto. ');
            if ($a['skipped'] !== '') $msg = 'Controllo dei contenuti saltato (' . $a['skipped'] . '). ';
            return ['notice' => $msg . 'Coda: ' . $r['queue']['sent'] . ' email spedite' . ($r['queue']['failed'] ? ', ' . $r['queue']['failed'] . ' non riuscite' : '') . '.', 'query' => 'tab=email'];
    }
    throw new RuntimeException('azione sconosciuta');
}
