<?php
declare(strict_types=1);
// TPS Newsletter e Social — funzioni di supporto delle sezioni del pannello.

/**
 * Cartella dei dati della newsletter vista dal pannello. Regola TPS: <privato>/newsletter.sqlite; se il Core gira
 * nell'ambiente "production", il sito pubblico usa la cartella sorella "www" (layout uPakk: ~/upakk-private/www).
 */
function tpsNewsletterPanelDir(string $pluginDataDir): string
{
    $priv = dirname($pluginDataDir, 2);
    if (is_file($priv . '/newsletter.sqlite')) return $priv;
    if (basename($priv) === 'production' && is_dir(dirname($priv) . '/www')) return dirname($priv) . '/www';
    return $priv;
}

/**
 * Configurazione del sito (mittente, testi, pagine, invio automatico) letta dall'adattatore del Template in modalità
 * "solo configurazione": così pannello e cron usano esattamente gli stessi dati dell'API pubblica.
 * Adattatore: costante TPS_NEWSLETTER_SHIM (test) oppure <docroot>/api/newsletter.php. null = adattatore assente.
 */
function tpsNlSiteConfig(): ?array
{
    static $cache = false;
    if ($cache !== false) return $cache;
    $cache = null;
    $root = dirname(__DIR__, 4); // backend/plugins/<id>/src → docroot (repository: tps/plugins/<id>/src → radice)
    $shim = defined('TPS_NEWSLETTER_SHIM') ? (string)TPS_NEWSLETTER_SHIM : null;
    foreach ($shim !== null ? [$shim] : [$root . '/api/newsletter.php', $root . '/public/api/newsletter.php'] as $f) {
        if (!is_file($f)) continue;
        $env = defined('WEB_CORE_ENVIRONMENT') && WEB_CORE_ENVIRONMENT === 'staging' ? 'staging' : 'www';
        if (!defined('TPS_NEWSLETTER_CONFIG')) define('TPS_NEWSLETTER_CONFIG', $env);
        $cfg = (static fn(string $f) => include $f)($f);
        if (is_array($cfg)) { $cfg['auto']['docroot'] ??= dirname($f, 2); $cache = $cfg; }
        break;
    }
    return $cache;
}

function tpsNlPanel(TwcPluginApi $tps): TpsNewsletter
{
    static $nl = null;
    if ($nl instanceof TpsNewsletter) return $nl;
    $site = tpsNlSiteConfig();
    if ($site !== null) return $nl = new TpsNewsletter($site);
    $host = (string)preg_replace('/:\d+$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? 'localhost')));
    return new TpsNewsletter([
        'dir' => tpsNewsletterPanelDir($tps->dataDir()),
        'base' => 'https://' . ($host !== '' ? $host : 'localhost'),
        'from' => 'panel@localhost', 'consent_version' => '-', 'langs' => ['it'], 'pages' => ['it' => '/'],
        'texts' => ['it' => ['subject' => '', 'hello' => '', 'body' => '', 'button' => '', 'ignore' => '', 'footer' => '', 'unsub' => '']],
    ], static fn() => false);
}

function tpsNlEsc(mixed $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function tpsNlForm(string $action, string $inner, string $button, bool $reauth): string
{
    $csrf = tpsNlEsc($_SESSION['csrf'] ?? '');
    $auth = $reauth ? '<label>Password attuale <input type="password" name="current_password" autocomplete="current-password" required></label>'
        . '<label>Codice Authenticator attuale <input type="text" name="otp" inputmode="numeric" autocomplete="one-time-code" required></label>' : '';
    return '<form method="post"><input type="hidden" name="csrf" value="' . $csrf . '">' . $inner . $auth
        . '<button name="action" value="' . tpsNlEsc($action) . '">' . tpsNlEsc($button) . '</button></form>';
}

/** Invio automatico dei nuovi contenuti (null se il Template non lo configura). */
function tpsNlAuto(TwcPluginApi $tps): ?TpsNewsletterAuto
{
    $site = tpsNlSiteConfig();
    if ($site === null || empty($site['auto']['prefixes'])) return null;
    return new TpsNewsletterAuto(tpsNlPanel($tps), $site['auto']);
}

/** Un giro automatico: iscrizioni mai confermate scadute, nuovi contenuti, coda di invio. Usato dal cron orario e dal pulsante del pannello. */
function tpsNlTick(TwcPluginApi $tps, ?int $limit = null): array
{
    $nl = tpsNlPanel($tps);
    $nl->purgePending();
    $auto = tpsNlAuto($tps);
    $a = $auto ? $auto->run() : ['seeded' => 0, 'new' => [], 'stopped' => [], 'skipped' => 'non configurato'];
    $q = $nl->processQueue($limit);
    $nl->setMeta('queue_last_run', $nl->now());
    return ['auto' => $a, 'queue' => $q];
}

function tpsNlCss(): string
{
    $f = dirname(__DIR__) . '/assets/newsletter.css';
    return '<link rel="stylesheet" href="./?plugin_asset=tps-newsletter-social/newsletter.css&amp;v=' . (is_file($f) ? substr((string)hash_file('sha256', $f), 0, 10) : '0') . '">';
}

/** Reinvio della conferma: esito da mostrare nel pannello. */
function tpsNlResend(TpsNewsletter $nl, int $id): string
{
    $why = $nl->resendConfirm($id);
    return $why === '' ? 'Email di conferma inviata di nuovo.' : 'Email non inviata: ' . $why . '.';
}

/** Data della conferma scaduta? (il link vale confirm_days giorni dall'ultimo invio) */
function tpsNlExpired(TpsNewsletter $nl, array $s): bool
{
    return $s['status'] === 'pending' && strtotime((string)$s['updated_at']) < strtotime($nl->now()) - (int)$nl->cfg['confirm_days'] * 86400;
}

/**
 * Pannello tecnico: elenco degli iscritti con filtri per stato, ricerca, reinvio della conferma e cancellazione.
 * La cancellazione passa da un riquadro con password e codice. Niente stili in linea: la CSP del pannello li blocca.
 */
function tpsNlTechSubscribers(TpsNewsletter $nl, array $counts, array $q): string
{
    $sec = 'p-tps-newsletter-social-newsletter';
    $str = static fn(string $k): string => is_string($q[$k] ?? null) ? $q[$k] : '';
    $status = isset(TpsNewsletter::SUB_STATUS[$str('stato')]) ? $str('stato') : '';
    $find = mb_substr(trim($str('cerca')), 0, 100);
    $url = static fn(array $p): string => './?' . tpsNlEsc(http_build_query(['section' => $sec] + array_filter($p, static fn($v) => $v !== '')));

    $del = (int)$str('cancella') > 0 ? $nl->subscriber((int)$str('cancella')) : null;
    if ($del && $del['status'] !== 'unsubscribed') {
        return tpsNlCss() . '<h2>Cancellare questo iscritto?</h2><p><strong>' . tpsNlEsc($del['email']) . '</strong> · ' . tpsNlEsc(TpsNewsletter::SUB_STATUS[$del['status']] ?? $del['status']) . '</p>'
            . '<p>Non riceverà più nulla. L\'indirizzo resta tra i cancellati come prova della revoca; per tornare deve iscriversi di nuovo dal sito.</p><div class="profile-forms nl-confirm">'
            . tpsNlForm('newsletter_unsubscribe', '<input type="hidden" name="id" value="' . (int)$del['id'] . '">', 'Cancella dalla newsletter', true)
            . '<p><a class="nl-back" href="' . $url(['stato' => $status, 'cerca' => $find]) . '">Annulla</a></p></div>';
    }

    $r = $nl->subscribers(['q' => $find, 'status' => $status, 'page' => (int)$str('pagina')]);
    $tabs = '';
    foreach (['' => 'Tutti', 'confirmed' => 'Confermati', 'pending' => 'In attesa di conferma', 'unsubscribed' => 'Cancellati'] as $k => $label) {
        $n = $k === '' ? array_sum(array_map('intval', $counts)) : (int)($counts[$k] ?? 0);
        $tabs .= '<a href="' . $url(['stato' => $k]) . '"' . ($k === $status ? ' aria-current="page"' : '') . '>' . $label . ' (' . $n . ')</a>';
    }
    $rows = '';
    foreach ($r['rows'] as $s) {
        $act = '—';
        if ($s['status'] !== 'unsubscribed') {
            $block = $s['status'] === 'pending' ? $nl->resendBlock($s) : '';
            $act = '<div class="nl-actions">'
                . ($s['status'] !== 'pending' ? '' : ($block === '' ? tpsNlForm('newsletter_resend', '<input type="hidden" name="id" value="' . (int)$s['id'] . '">', 'Invia di nuovo la conferma', false) : '<span>' . tpsNlEsc(ucfirst($block)) . '</span>'))
                . '<a href="' . $url(['cancella' => (string)$s['id'], 'stato' => $status, 'cerca' => $find]) . '">Cancella</a></div>';
        }
        $rows .= '<tr><td>' . tpsNlEsc($s['email']) . '</td><td>' . tpsNlEsc(TpsNewsletter::SUB_STATUS[$s['status']] ?? $s['status']) . (tpsNlExpired($nl, $s) ? ' · link scaduto' : '') . '</td>'
            . '<td data-k="Lingua">' . tpsNlEsc(strtoupper((string)$s['lang'])) . '</td><td data-k="Iscrizione">' . tpsNlEsc(tpsNlTime($s['consent_at'] ?: $s['created_at'])) . '</td>'
            . '<td data-k="Conferma o cancellazione">' . tpsNlEsc(tpsNlTime($s['status'] === 'unsubscribed' ? $s['unsubscribed_at'] : ($s['status'] === 'confirmed' ? $s['confirmed_at'] : null))) . '</td><td>' . $act . '</td></tr>';
    }
    if ($rows === '') $rows = '<tr><td colspan="6">' . ($find !== '' ? 'Nessun indirizzo trovato.' : 'Nessun indirizzo in questo elenco.') . '</td></tr>';
    $pager = '';
    if ($r['pages'] > 1) {
        $pg = static fn(int $n): string => $url(['stato' => $status, 'cerca' => $find, 'pagina' => (string)$n]);
        $pager = '<p>Pagina ' . $r['page'] . ' di ' . $r['pages'] . ($r['page'] > 1 ? ' · <a href="' . $pg($r['page'] - 1) . '">Precedente</a>' : '') . ($r['page'] < $r['pages'] ? ' · <a href="' . $pg($r['page'] + 1) . '">Successiva</a>' : '') . '</p>';
    }
    return tpsNlCss() . '<h2>Iscritti</h2><nav class="promote-tabs nl-tabs" aria-label="Iscritti per stato">' . $tabs . '</nav>'
        . '<form class="user-toolbar" method="get" action="./"><input type="hidden" name="section" value="' . $sec . '">' . ($status !== '' ? '<input type="hidden" name="stato" value="' . tpsNlEsc($status) . '">' : '')
        . '<input type="search" name="cerca" maxlength="100" value="' . tpsNlEsc($find) . '" placeholder="Cerca un indirizzo" aria-label="Cerca un indirizzo"></form>'
        . '<div class="audit-scroll nl-list"><table><thead><tr><th>Email</th><th>Stato</th><th>Lingua</th><th>Iscrizione</th><th>Conferma o cancellazione</th><th>Azioni</th></tr></thead><tbody>' . $rows . '</tbody></table></div>' . $pager
        . '<p>La conferma si può inviare di nuovo una volta ogni 24 ore, al massimo ' . TpsNewsletter::RESEND_MAX . ' volte. Chi non conferma entro ' . (int)$nl->cfg['pending_days'] . ' giorni viene eliminato. Gli indirizzi sono dati personali: non copiarli fuori dal pannello.</p>';
}
