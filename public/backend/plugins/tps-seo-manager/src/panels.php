<?php
declare(strict_types=1);
// TPS SEO Manager — sezioni del pannello: Analytics e SEO (operativo), SEO Manager (tecnico).

/** Nome del progetto (backend/site.php), per i testi del pannello. */
if (!function_exists('tpsSeoSiteName')) { function tpsSeoSiteName(): string { try { return function_exists('webCoreSiteDefinition') ? (string)(webCoreSiteDefinition()['brand'] ?? webCoreSiteDefinition()['project'] ?? 'il sito') : 'il sito'; } catch (Throwable) { return 'il sito'; } } }

const TPS_SEO_PERIODS = [7, 28, 90, 365];
const TPS_SEO_CHANNELS = ['Ricerca' => 'c-search', 'Diretto' => 'c-direct', 'Social' => 'c-social', 'AI' => 'c-ai', 'Siti esterni' => 'c-ref', 'Email' => 'c-mail', 'Campagne' => 'c-camp'];
const TPS_SEO_LANGS = ['it' => 'Italiano', 'en' => 'Inglese', 'pl' => 'Polacco', 'es' => 'Spagnolo', 'fr' => 'Francese', 'de' => 'Tedesco'];

function tpsSeoDays(array $q): int { $d = (int)($q['days'] ?? 28); return in_array($d, TPS_SEO_PERIODS, true) ? $d : 28; }

function tpsSeoOpForm(array $user, string $action, string $inner, string $button, string $tab, string $cls = ''): string
{
    // Pannello tecnico ($user['section']): stessa azione senza il prefisso "p_", riservato al pannello operativo.
    $section = (string)($user['section'] ?? 'seo');
    if ($section !== 'seo') $action = (string)preg_replace('/^p_/', '', $action);
    return '<form method="post" class="seo-form ' . TpsSeoUi::e($cls) . '"><input type="hidden" name="csrf" value="' . TpsSeoUi::e($user['csrf']) . '"><input type="hidden" name="section" value="' . TpsSeoUi::e($section) . '"><input type="hidden" name="tab" value="' . TpsSeoUi::e($tab) . '">'
        . $inner . '<button name="action" value="' . TpsSeoUi::e($action) . '">' . TpsSeoUi::e($button) . '</button></form>';
}

/** Data dell'ultimo aggiornamento di un lavoro. */
function tpsSeoLastRun(TpsSeoReport $r, string $job): string
{
    $x = $r->runs(1, $job)[0] ?? null;
    if (!$x) return 'mai';
    return TpsSeoUi::e(substr((string)$x['started_at'], 0, 16)) . ' UTC' . ((int)$x['ok'] ? '' : ' (errore)');
}

// ====================================================================== ANALYTICS (traffico)

const TPS_SEO_ANALYTICS_TABS = ['traffico' => 'Visite', 'ga4' => 'Google Analytics', 'accessi' => 'Accessi totali (log)'];

/**
 * Sezione Analytics. $section = indirizzo della sezione nel pannello che la mostra
 * (operativo: "analytics"; tecnico: "p-tps-seo-manager-analytics").
 */
function tpsSeoAnalytics(TpsSeoManager $m, array $q, string $section = 'analytics'): string
{
    $r = new TpsSeoReport($m->db);
    $days = tpsSeoDays($q);
    $p = TpsSeoReport::period($m->today(), $days);
    $base = $m->base();
    $u = 'TpsSeoUi';
    $tab = isset(TPS_SEO_ANALYTICS_TABS[$q['tab'] ?? '']) ? (string)$q['tab'] : 'traffico';
    $nav = TpsSeoUi::nav($section, TPS_SEO_ANALYTICS_TABS, $tab, $days, TPS_SEO_PERIODS);
    if ($tab === 'ga4') return TpsSeoUi::css() . '<div class="seo">' . TpsSeoUi::header('Google Analytics 4', 'Dati letti da Google: comprendono solo chi ha accettato i cookie statistici, quindi sono meno delle visite dei log. Aggiornato: ' . tpsSeoLastRun($r, 'ga4') . '.', $nav) . tpsSeoGa4Report($m, $r, $p) . '</div>';
    if ($tab === 'accessi') return TpsSeoUi::css() . '<div class="seo">' . TpsSeoUi::header('Accessi totali al sito', 'Tutte le richieste registrate nel log del server: persone, file delle pagine, bot e pannello. Aggiornato: ' . tpsSeoLastRun($r, 'log') . '.', $nav) . tpsSeoAccessi($r, $p) . '</div>';
    $h = TpsSeoUi::css() . '<div class="seo">' . TpsSeoUi::header('Traffico del sito', 'Visite reali dai log del server: niente cookie, nessun dato personale. Aggiornato: ' . tpsSeoLastRun($r, 'log') . '.', $nav);
    $now = $r->trafficTotals($p['from'], $p['to']); $prev = $r->trafficTotals($p['pfrom'], $p['pto']);
    if ($now['views'] === 0 && $prev['views'] === 0) {
        return $h . '<section class="panel"><p class="empty">Nessuna visita registrata ancora. I dati arrivano con la lettura oraria del log del server (cron del Core): se resta vuoto, controlla il log nel pannello tecnico → SEO Manager.</p></section></div>';
    }
    $ppv = fn($t) => $t['visitors'] ? $t['views'] / $t['visitors'] : 0;
    $daysList = TpsSeoReport::days($p['from'], $p['to']);
    $daily = $r->trafficDaily($p['from'], $p['to']);
    $series = fn(string $k) => array_map(fn($d) => isset($daily[$d]) ? (float)$daily[$d][$k] : 0.0, $daysList);
    $searchDaily = $r->channelDaily('Ricerca', $p['from'], $p['to']);
    $gb = $r->googlebotDaily($p['from'], $p['to']);
    $bots = $r->bots($p['from'], $p['to']);
    $cat = [];
    foreach (TpsSeoAccessLog::BOTS as $name => [, $c]) $cat[$name] = $c;
    $aiHits = array_sum(array_map(fn($b) => ($cat[$b['bot']] ?? '') === 'ai' ? (int)$b['hits'] : 0, $bots));
    $nfHumans = array_sum(array_map(fn($x) => (int)$x['humans'], $r->notFound($p['from'], $p['to'], 500)));

    // ---- cruscotto
    $h .= '<div class="seo-cockpit">'
        . TpsSeoUi::tile('Visitatori unici', TpsSeoUi::n($now['visitors']), TpsSeoUi::delta($now['visitors'], $prev['visitors']) . ' sul periodo precedente', $series('visitors'), '', true, false, 'blue', 'users')
        . TpsSeoUi::tile('Pagine viste', TpsSeoUi::n($now['views']), TpsSeoUi::delta($now['views'], $prev['views']), $series('views'), '', false, false, 'violet', 'eye')
        . TpsSeoUi::tile('Arrivi da Google e motori', TpsSeoUi::n($now['search']), TpsSeoUi::delta($now['search'], $prev['search']), array_map(fn($d) => (float)($searchDaily[$d] ?? 0), $daysList), $now['entries'] ? TpsSeoUi::pct($now['search'] / $now['entries'], 0) . ' degli ingressi' : '', false, false, 'aqua', 'search')
        . TpsSeoUi::tile('Pagine per visitatore', TpsSeoUi::n($ppv($now), 1), TpsSeoUi::delta($ppv($now), $ppv($prev), 'up', false, 1), [], 'quanto si fermano', false, false, 'orange', 'layers')
        . TpsSeoUi::tile('Pagine lette da Googlebot', TpsSeoUi::n(array_sum($gb)), '', array_map(fn($d) => (float)($gb[$d] ?? 0), $daysList), 'più letture = indicizzazione più rapida', false, false, 'green', 'bot')
        . TpsSeoUi::tile('Richieste dei crawler AI', TpsSeoUi::n($aiHits), '', [], 'ChatGPT, Claude, Perplexity…', false, false, 'magenta', 'spark')
        . '<section class="panel seo-tile tile-red"><header>' . TpsSeoUi::icon('alert', $nfHumans ? 'red' : 'green') . '<h2>Pagine non trovate</h2></header><p class="seo-tile-value">' . TpsSeoUi::n($nfHumans) . '</p><p class="seo-tile-meta">'
        . ($nfHumans === 0 ? TpsSeoUi::status('good', 'nessuna visita persa') : TpsSeoUi::status($nfHumans > 20 ? 'serious' : 'warning', 'visite finite su un 404')) . '</p></section>'
        . '</div>';

    // ---- da dove arrivano, dispositivi, lingue
    $ch = $r->channels($p['from'], $p['to']);
    $byCh = array_column(array_map(fn($x) => ['c' => $x['channel'], 'v' => (int)$x['views']], $ch), 'v', 'c');
    $chDef = ['Ricerca' => ['Motori di ricerca', 'blue', 'search'], 'Social' => ['Social', 'orange', 'share'], 'AI' => ['Assistenti AI', 'aqua', 'spark'], 'Siti esterni' => ['Altri siti', 'yellow', 'link'], 'Email' => ['Email e campagne', 'magenta', 'mail'], 'Diretto' => ['Diretto', 'violet', 'arrow']];
    $parts = []; $chRows = [];
    $chTot = max(1, array_sum($byCh));
    foreach ($chDef as $k => [$label, $tone, $icon]) {
        $v = ($byCh[$k] ?? 0) + ($k === 'Email' ? ($byCh['Campagne'] ?? 0) : 0);
        $parts[] = ['label' => $label, 'value' => (float)$v, 'cls' => 'tone-' . $tone];
        $chRows[] = ['label' => $label, 'value' => (float)$v, 'max' => (float)$chTot, 'tone' => $tone, 'icon' => $icon, 'text' => '<strong>' . TpsSeoUi::pct($v / $chTot, 0) . '</strong> <span class="seo-muted">' . TpsSeoUi::n($v) . '</span>'];
    }
    usort($chRows, fn($a, $b) => $b['value'] <=> $a['value']);
    $dimRows = function (string $dim, array $labels, array $look) use ($r, $p): array {
        $rows = $r->dims($dim, $p['from'], $p['to']);
        $t = max(1, array_sum(array_map(fn($x) => (int)$x['views'], $rows)));
        return array_map(fn($x) => ['label' => $labels[$x['val']] ?? $x['val'], 'value' => (float)$x['views'], 'max' => (float)$t, 'tone' => $look[$x['val']][0] ?? 'blue', 'icon' => $look[$x['val']][1] ?? 'globe',
            'text' => '<strong>' . TpsSeoUi::pct((int)$x['views'] / $t, 0) . '</strong> <span class="seo-muted">' . TpsSeoUi::n((int)$x['views']) . '</span>'], $rows);
    };
    $h .= '<div class="seo-cockpit">'
        . '<section class="panel seo-wide"><h2>Da dove arrivano</h2>' . TpsSeoUi::segbar($parts, 'ingressi', false) . TpsSeoUi::rankList($chRows) . '<p class="seo-note">Ingresso = prima pagina vista arrivando da fuori.</p></section>'
        . '<section class="panel"><h2>Dispositivi</h2>' . TpsSeoUi::rankList($dimRows('device', ['mobile' => 'Smartphone', 'desktop' => 'Computer', 'tablet' => 'Tablet'], ['mobile' => ['orange', 'phone'], 'desktop' => ['blue', 'monitor'], 'tablet' => ['aqua', 'phone']])) . '</section>'
        . '<section class="panel"><h2>Lingue</h2>' . TpsSeoUi::rankList($dimRows('lang', TPS_SEO_LANGS, ['it' => ['green', 'globe'], 'en' => ['blue', 'globe'], 'pl' => ['red', 'globe'], 'es' => ['yellow', 'globe'], 'fr' => ['violet', 'globe'], 'de' => ['orange', 'globe']])) . '</section>'
        . '</div>';

    $h .= tpsSeoAudience($r, $p);

    $h .= '<section class="panel"><h2>Andamento giornaliero</h2>' . TpsSeoUi::chart($daysList, [
        ['label' => 'Visitatori', 'cls' => 's1', 'values' => array_map(fn($d) => (float)$d['visitors'], $daily)],
        ['label' => 'Pagine viste', 'cls' => 's2', 'values' => array_map(fn($d) => (float)$d['views'], $daily)],
    ]) . '</section>';

    // canali e fonti
    $ch = $r->channels($p['from'], $p['to']);
    $max = max(1, ...array_map(fn($x) => (int)$x['views'], $ch ?: [['views' => 1]]));
    $tot = max(1, array_sum(array_map(fn($x) => (int)$x['views'], $ch)));
    $rows = array_map(fn($x) => ['<strong>' . TpsSeoUi::e($x['channel']) . '</strong>', TpsSeoUi::n((int)$x['views']), TpsSeoUi::pct((int)$x['views'] / $tot, 0), TpsSeoUi::bar((int)$x['views'], $max, TPS_SEO_CHANNELS[$x['channel']] ?? '')], $ch);
    $src = $r->sources($p['from'], $p['to'], 15);
    $smax = max(1, ...array_map(fn($x) => (int)$x['views'], $src ?: [['views' => 1]]));
    $srows = array_map(fn($x) => [TpsSeoUi::e($x['source']), TpsSeoUi::e($x['channel']), TpsSeoUi::n((int)$x['views']), TpsSeoUi::bar((int)$x['views'], $smax, TPS_SEO_CHANNELS[$x['channel']] ?? '')], $src);
    $h .= '<div class="panels"><section class="panel"><h2>Canali in dettaglio</h2>' . TpsSeoUi::table(['Canale', 'Ingressi', 'Quota', ''], $rows)
        . '</section>'
        . '<section class="panel"><h2>Fonti principali</h2>' . TpsSeoUi::table(['Fonte', 'Canale', 'Ingressi', ''], $srows, 'Nessun ingresso da motori, social o altri siti nel periodo.') . '</section></div>';

    // pagine
    $pages = $r->topPages($p['from'], $p['to'], 25);
    $pmax = max(1, ...array_map(fn($x) => (int)$x['views'], $pages ?: [['views' => 1]]));
    $prow = array_map(fn($x) => [TpsSeoUi::link((string)$x['path'], $base), TpsSeoUi::n((int)$x['views']), TpsSeoUi::n((int)$x['entries']), TpsSeoUi::n((int)$x['search']), TpsSeoUi::bar((int)$x['views'], $pmax)], $pages);
    $h .= '<section class="panel"><h2>Pagine più viste</h2>' . TpsSeoUi::table(['Pagina', 'Viste', 'Ingressi', 'Da motori di ricerca', ''], $prow) . '</section>';

    // bot
    $brow = fn(array $list) => array_map(fn($x) => ['<strong>' . TpsSeoUi::e($x['bot']) . '</strong>', TpsSeoUi::n((int)$x['hits']), TpsSeoUi::n((int)$x['pages']), TpsSeoUi::n((int)$x['s3xx']), (int)$x['s4xx'] ? '<span class="seo-warn">' . TpsSeoUi::n((int)$x['s4xx']) . '</span>' : '0', (int)$x['s5xx'] ? '<span class="seo-err">' . TpsSeoUi::n((int)$x['s5xx']) . '</span>' : '0'], $list);
    $search = array_values(array_filter($bots, fn($b) => ($cat[$b['bot']] ?? '') === 'search'));
    $ai = array_values(array_filter($bots, fn($b) => ($cat[$b['bot']] ?? '') === 'ai'));
    $other = array_values(array_filter($bots, fn($b) => ($cat[$b['bot']] ?? 'other') === 'other'));
    $h .= '<section class="panel"><h2>Motori di ricerca che leggono il sito</h2><p>Quante volte i crawler hanno chiesto pagine e file. Errori 4xx/5xx frequenti vanno controllati.</p>'
        . TpsSeoUi::table(['Crawler', 'Richieste', 'Pagine', '3xx', '4xx', '5xx'], $brow($search), 'Nessun passaggio registrato.')
        . ($gb ? '<h3>Pagine lette da Googlebot al giorno</h3>' . TpsSeoUi::chart($daysList, [['label' => 'Googlebot', 'cls' => 's3', 'values' => array_map('floatval', $gb)]], ['height' => 150]) : '') . '</section>';
    $h .= '<div class="panels"><section class="panel"><h2>Crawler delle AI</h2><p>Letture per addestramento o per rispondere agli utenti (ChatGPT, Claude, Perplexity…): sono il segnale che il sito può essere citato dalle AI.</p>'
        . TpsSeoUi::table(['Crawler', 'Richieste', 'Pagine', '3xx', '4xx', '5xx'], $brow($ai), 'Nessun crawler AI nel periodo.') . '</section>'
        . '<section class="panel"><h2>Altri bot</h2>' . TpsSeoUi::table(['Bot', 'Richieste', 'Pagine', '3xx', '4xx', '5xx'], $brow($other), 'Nessuno.') . '</section></div>';

    // 404
    $nf = $r->notFound($p['from'], $p['to']);
    $h .= '<section class="panel"><h2>Pagine non trovate (404)</h2><p>Indirizzi chiesti da persone o da Googlebot che non esistono. Se arrivano da un altro sito o da Google, serve un redirect 301 verso la pagina giusta.</p>'
        . TpsSeoUi::table(['Indirizzo', 'Richieste', 'Da persone', 'Provenienza', 'Ultima volta'], array_map(fn($x) => ['<code>' . TpsSeoUi::e($x['path']) . '</code>', TpsSeoUi::n((int)$x['hits']), TpsSeoUi::n((int)$x['humans']), TpsSeoUi::e($x['referer'] ?: '—'), TpsSeoUi::e(TpsSeoUi::date((string)$x['last_day']))], $nf), 'Nessuna pagina non trovata nel periodo.') . '</section>';
    return $h . '</div>';
}

/** Byte in forma leggibile (kB, MB, GB). */
/** Scheda "Google Analytics": dati GA4 già raccolti nel database. */
function tpsSeoGa4Report(TpsSeoManager $m, TpsSeoReport $r, array $p): string
{
    $last = $r->ga4LastDay();
    if ($last === null) return '<section class="panel"><p class="empty">' . ($m->ga4() === null
        ? 'Google Analytics 4 non è collegato. Si collega dal pannello tecnico → SEO Manager → Google Analytics 4.'
        : 'Google Analytics 4 è collegato, ma non ci sono ancora dati. Arrivano ogni notte: Google impiega 24-48 ore a elaborare le visite.') . '</p></section>';
    $now = $r->ga4Totals($p['from'], $p['to']); $prev = $r->ga4Totals($p['pfrom'], $p['pto']);
    $leads = $r->ga4Leads($p['from'], $p['to']); $leadsPrev = array_sum($r->ga4Leads($p['pfrom'], $p['pto']));
    $daily = $r->ga4Daily($p['from'], $p['to']);
    $series = fn(string $k) => array_map(fn($d) => (float)($daily[$d][$k] ?? 0), TpsSeoReport::days($p['from'], $p['to']));
    $h = '<div class="seo-tiles">'
        . TpsSeoUi::tile('Sessioni', TpsSeoUi::n($now['sessions']), TpsSeoUi::delta($now['sessions'], $prev['sessions']), $series('sessions'))
        . TpsSeoUi::tile('Utenti', TpsSeoUi::n($now['users']), TpsSeoUi::delta($now['users'], $prev['users']), $series('users'), 'Somma degli utenti di ogni giorno.')
        . TpsSeoUi::tile('Sessioni con interazione', TpsSeoUi::pct($now['engagement_rate']), '', [], TpsSeoUi::n($now['engagement_seconds_per_session']) . ' secondi di attenzione a sessione')
        . TpsSeoUi::tile('Contatti', TpsSeoUi::n(array_sum($leads)), TpsSeoUi::delta(array_sum($leads), $leadsPrev), [], 'Moduli inviati e clic su telefono, email e WhatsApp.')
        . '</div>';
    $top = fn(array $rows, bool $code = false): array => array_map(fn($x) => [$code ? '<code>' . TpsSeoUi::e($x['key']) . '</code>' : TpsSeoUi::e($x['key']), TpsSeoUi::n($x['sessions']), TpsSeoUi::n($x['users']), TpsSeoUi::pct($x['engagement_rate']), TpsSeoUi::n($x['key_events'])], $rows);
    $cols = fn(string $c): array => [$c, 'Sessioni', 'Utenti', 'Con interazione', 'Eventi chiave'];
    $none = 'Nessun dato nel periodo.';
    return $h
        . '<section class="panel"><h2>Contatti dal sito</h2>' . TpsSeoUi::table(['Contatto', 'Evento GA4', 'Numero'], array_map(fn($k, $n) => [TpsSeoUi::e(TpsSeoReport::GA4_LEADS[$k]), '<code>' . TpsSeoUi::e($k) . '</code>', TpsSeoUi::n($n)], array_keys($leads), $leads), $none) . '</section>'
        . '<section class="panel"><h2>Canali</h2>' . TpsSeoUi::table($cols('Canale'), $top($r->ga4Top('c', $p['from'], $p['to'], 20)), $none) . '</section>'
        . '<section class="panel"><h2>Sorgenti</h2>' . TpsSeoUi::table($cols('Sorgente / mezzo'), $top($r->ga4Top('s', $p['from'], $p['to'], 30)), $none) . '</section>'
        . '<section class="panel"><h2>Pagine di ingresso</h2>' . TpsSeoUi::table($cols('Pagina'), $top($r->ga4Top('l', $p['from'], $p['to'], 30), true), $none) . '</section>'
        . '<section class="panel"><h2>Eventi</h2>' . TpsSeoUi::table(['Evento', 'Numero', 'Eventi chiave'], array_map(fn($x) => ['<code>' . TpsSeoUi::e($x['event']) . '</code>', TpsSeoUi::n($x['count']), TpsSeoUi::n($x['key_events'])], $r->ga4Events($p['from'], $p['to'], 30)), $none) . '</section>';
}

function tpsSeoBytes(int $b): string
{
    foreach (['GB' => 1 << 30, 'MB' => 1 << 20, 'kB' => 1 << 10] as $u => $d) if ($b >= $d) return TpsSeoUi::n($b / $d, $b >= 10 * $d ? 0 : 1) . ' ' . $u;
    return TpsSeoUi::n($b) . ' B';
}

/** Scheda "Accessi totali (log)": ogni riga valida del log di Apache, senza filtri. */
function tpsSeoAccessi(TpsSeoReport $r, array $p): string
{
    $now = $r->hitsByKind($p['from'], $p['to']); $prev = $r->hitsByKind($p['pfrom'], $p['pto']);
    $first = $r->hitsFirstDay();
    if (!$now && !$prev) return '<section class="panel"><p class="empty">Nessun accesso registrato ancora. I totali arrivano con la lettura oraria del log del server; al primo giro si recuperano anche le righe del log già lette.</p></section>';
    $sum = static fn(array $k, string $c) => array_sum(array_map(fn($x) => (int)$x[$c], $k));
    $tot = $sum($now, 'hits'); $ptot = $sum($prev, 'hits');
    $daysList = TpsSeoReport::days($p['from'], $p['to']);
    $daily = $r->hitsDaily($p['from'], $p['to']);
    $series = fn(string $k) => array_map(fn($d) => (float)($daily[$d][$k] ?? 0), $daysList);
    $clients = array_sum(array_map(fn($x) => $x['clients'], $daily));
    $pclients = array_sum(array_map(fn($x) => $x['clients'], $r->hitsDaily($p['pfrom'], $p['pto'])));
    $err5 = $sum($now, 's5xx'); $err4 = $sum($now, 's4xx');
    $bytes = $sum($now, 'bytes');
    $active = array_values(array_filter($daysList, fn($d) => isset($daily[$d])));
    $avg = $active ? $tot / count($active) : 0;
    $h = '<div class="seo-cockpit">'
        . TpsSeoUi::tile('Richieste totali', TpsSeoUi::n($tot), TpsSeoUi::delta($tot, $ptot) . ' sul periodo precedente', $series('hits'), 'ogni riga del log: pagine, file, bot, pannello', true, false, 'blue', 'layers')
        . TpsSeoUi::tile('Media al giorno', TpsSeoUi::n($avg), '', [], count($active) . ' giorni con dati', false, false, 'violet', 'arrow')
        . TpsSeoUi::tile('Indirizzi diversi', TpsSeoUi::n($clients), TpsSeoUi::delta($clients, $pclients), $series('clients'), 'somma dei valori giornalieri, bot compresi', false, false, 'aqua', 'users')
        . TpsSeoUi::tile('Dati trasferiti', tpsSeoBytes($bytes), '', [], 'byte inviati dal server', false, false, 'green', 'monitor')
        . '<section class="panel seo-tile tile-red"><header>' . TpsSeoUi::icon('alert', $err5 ? 'red' : 'green') . '<h2>Errori del server (5xx)</h2></header><p class="seo-tile-value">' . TpsSeoUi::n($err5) . '</p><p class="seo-tile-meta">'
        . ($err5 === 0 ? TpsSeoUi::status('good', 'nessun errore') : TpsSeoUi::status($err5 > 20 ? 'serious' : 'warning', 'risposte con errore del server')) . ' · ' . TpsSeoUi::n($err4) . ' richieste 4xx</p></section>'
        . '</div>';
    $tones = ['page' => 'blue', 'file' => 'violet', 'bot' => 'orange', 'staff' => 'aqua', 'panel' => 'yellow'];
    $icons = ['page' => 'eye', 'file' => 'layers', 'bot' => 'bot', 'staff' => 'users', 'panel' => 'monitor'];
    $parts = []; $rank = []; $rows = [];
    foreach (TpsSeoAccessLog::KINDS as $k => $label) {
        $x = $now[$k] ?? ['hits' => 0, 's2xx' => 0, 's3xx' => 0, 's4xx' => 0, 's5xx' => 0, 'bytes' => 0];
        $parts[] = ['label' => $label, 'value' => (float)$x['hits'], 'cls' => 'tone-' . $tones[$k]];
        $rank[] = ['label' => $label, 'value' => (float)$x['hits'], 'max' => (float)max(1, $tot), 'tone' => $tones[$k], 'icon' => $icons[$k], 'text' => '<strong>' . TpsSeoUi::pct($x['hits'] / max(1, $tot), 0) . '</strong> <span class="seo-muted">' . TpsSeoUi::n($x['hits']) . '</span>'];
        $rows[] = ['<strong>' . TpsSeoUi::e($label) . '</strong>', TpsSeoUi::n($x['hits']), TpsSeoUi::pct($x['hits'] / max(1, $tot), 0), TpsSeoUi::n($x['s2xx']), TpsSeoUi::n($x['s3xx']),
            $x['s4xx'] ? '<span class="seo-warn">' . TpsSeoUi::n($x['s4xx']) . '</span>' : '0', $x['s5xx'] ? '<span class="seo-err">' . TpsSeoUi::n($x['s5xx']) . '</span>' : '0', tpsSeoBytes($x['bytes'])];
    }
    $rows[] = ['<strong>Totale</strong>', '<strong>' . TpsSeoUi::n($tot) . '</strong>', '100%', TpsSeoUi::n($sum($now, 's2xx')), TpsSeoUi::n($sum($now, 's3xx')), TpsSeoUi::n($err4), TpsSeoUi::n($err5), tpsSeoBytes($bytes)];
    usort($rank, fn($a, $b) => $b['value'] <=> $a['value']);
    $h .= '<section class="panel"><h2>Di chi sono le richieste</h2>' . TpsSeoUi::segbar($parts, 'richieste', false) . TpsSeoUi::rankList($rank) . '</section>';
    $h .= '<section class="panel"><h2>Andamento giornaliero</h2>' . TpsSeoUi::chart($daysList, [
        ['label' => 'Richieste totali', 'cls' => 's1', 'values' => $series('hits')],
        ['label' => 'Da persone (pagine e file)', 'cls' => 's2', 'values' => $series('people')],
        ['label' => 'Da bot', 'cls' => 's3', 'values' => $series('bots')],
    ]) . '</section>';
    $h .= '<section class="panel"><h2>Dettaglio per tipo ed esito</h2>' . TpsSeoUi::table(['Tipo', 'Richieste', 'Quota', '2xx', '3xx', '4xx', '5xx', 'Dati'], $rows)
        . '<p class="seo-note">Conta ogni riga valida del log di Apache, senza filtri. Le «Visite» della scheda accanto sono solo le pagine viste da persone (esito 200/304, squadra esclusa). «Squadra» sono le visite al sito di chi ha aperto il pannello lo stesso giorno. «Indirizzi diversi»: impronta di IP e browser con il sale del giorno, nessun IP salvato.'
        . ($first ? ' Dati disponibili dal ' . TpsSeoUi::e(TpsSeoUi::date($first)) . '.' : '') . '</p></section>';
    return $h;
}

/** Pubblico: iscritti alla newsletter (servizio del plugin Newsletter) e campagne UTM (newsletter e social). */
function tpsSeoAudience(TpsSeoReport $r, array $p): string
{
    $stats = null;
    try {
        $rt = function_exists('twcOperationalRuntime') ? twcOperationalRuntime(new PDO('sqlite::memory:'), '') : null;
        if ($rt && isset($rt->services['newsletter.stats'])) $stats = (($rt->services['newsletter.stats'])())();
    } catch (Throwable) { $stats = null; }
    $camps = $r->campaigns($p['from'], $p['to']);
    if (!$stats && !$camps) return '';
    $h = '<div class="seo-cockpit">';
    if (is_array($stats)) {
        $c = (array)($stats['counts'] ?? []);
        $conf = (int)($c['confirmed'] ?? 0);
        $last = $stats['last_send'] ?? null;
        $h .= TpsSeoUi::tile('Iscritti alla newsletter', TpsSeoUi::n($conf), '', [], (int)($c['pending'] ?? 0) . ' in attesa di conferma · ' . (int)($c['unsubscribed'] ?? 0) . ' disiscritti', false, false, 'magenta', 'mail');
        $langs = (array)($stats['confirmed_by_lang'] ?? []);
        $tot = max(1, array_sum($langs));
        $h .= '<section class="panel"><h2>Iscritti per lingua</h2>' . TpsSeoUi::rankList(array_map(fn($k, $v) => ['label' => TPS_SEO_LANGS[$k] ?? $k, 'value' => (float)$v, 'max' => (float)$tot, 'tone' => ['it' => 'green', 'en' => 'blue', 'pl' => 'red'][$k] ?? 'violet', 'icon' => 'globe', 'text' => '<strong>' . TpsSeoUi::n((int)$v) . '</strong>'], array_keys($langs), $langs)) . '</section>';
        $h .= '<section class="panel seo-tile tile-violet"><header>' . TpsSeoUi::icon('mail', 'violet') . '<h2>Ultimo invio</h2></header>' . ($last ? '<p><strong>' . TpsSeoUi::e((string)$last['subject']) . '</strong></p><p class="seo-muted">' . TpsSeoUi::n((int)$last['recipients']) . ' destinatari · ' . TpsSeoUi::e(substr((string)$last['at'], 0, 10)) . '</p>' : '<p class="seo-muted">Nessun invio ancora.</p>') . '</section>';
    }
    if ($camps) {
        $max = max(1, ...array_map(fn($x) => (int)$x['views'], $camps));
        $h .= '<section class="panel' . (is_array($stats) ? '' : ' seo-wide') . '"><h2>Campagne che portano visite</h2>' . TpsSeoUi::rankList(array_map(fn($x) => ['label' => (string)$x['source'], 'value' => (float)$x['views'], 'max' => (float)$max, 'tone' => $x['channel'] === 'Email' ? 'magenta' : ($x['channel'] === 'Social' ? 'orange' : 'yellow'), 'icon' => $x['channel'] === 'Email' ? 'mail' : 'share', 'text' => '<strong>' . TpsSeoUi::n((int)$x['views']) . '</strong>'], array_slice($camps, 0, 6))) . '</section>';
    }
    return $h . '</div>';
}

// ====================================================================== SEO (posizionamento)

function tpsSeoSeo(TpsSeoManager $m, array $q, array $user, string $section = 'seo'): string
{
    $r = new TpsSeoReport($m->db);
    $days = tpsSeoDays($q);
    $tabs = ['panoramica' => 'Panoramica', 'ricerche' => 'Ricerche', 'pagine' => 'Pagine', 'parole' => 'Parole chiave', 'opportunita' => 'Opportunità', 'indicizzazione' => 'Indicizzazione',
        'bing' => 'Bing e Copilot', 'velocita' => 'Velocità', 'ai' => 'AI e backlink', 'salute' => 'Salute del sito', 'registro' => 'Registro'];
    $tab = isset($tabs[$q['tab'] ?? '']) ? (string)$q['tab'] : 'panoramica';
    $h = TpsSeoUi::css() . '<div class="seo">';
    $gsc = $r->hasGsc();
    $last = $r->gscLastDay();
    $intro = $gsc ? 'Dati di Google Search Console fino al ' . TpsSeoUi::e(TpsSeoUi::date((string)$last)) . ' (Google li pubblica con 2–3 giorni di ritardo).'
        : ($m->gsc() ? 'Search Console collegato: i dati arrivano con il primo aggiornamento notturno (o con "Aggiorna adesso" nel pannello tecnico).'
            : 'Search Console non ancora collegato: posizioni, ricerche e indicizzazione compaiono dopo il collegamento (pannello tecnico → SEO Manager). Salute del sito, parole chiave e registro funzionano già.');
    $h .= TpsSeoUi::header('SEO e posizionamento su Google', $intro, TpsSeoUi::nav($section, $tabs, $tab, $days, TPS_SEO_PERIODS));
    $p = TpsSeoReport::period($last ?? $m->today(), $days);
    $base = $m->base();
    $fn = 'tpsSeoTab' . ucfirst($tab);
    return $h . $fn($m, $r, $p, $base, $q, $user, $gsc) . '</div>';
}

function tpsSeoNeedGsc(bool $gsc): string
{
    return $gsc ? '' : '<section class="panel"><p class="empty">Questa scheda usa i dati di Search Console, non ancora disponibili.</p></section>';
}

function tpsSeoPosCell(float $pos, ?float $prev): string
{
    return TpsSeoUi::n($pos, 1) . ' ' . TpsSeoUi::delta($pos, $prev, 'down', false, 1);
}

function tpsSeoTabPanoramica(TpsSeoManager $m, TpsSeoReport $r, array $p, string $base, array $q, array $user, bool $gsc): string
{
    $health = $m->readJson('health.json');
    $daysList = TpsSeoReport::days($p['from'], $p['to']);
    $h = '';
    if ($gsc) {
        $now = $r->gscTotals($p['from'], $p['to']); $prev = $r->gscTotals($p['pfrom'], $p['pto']);
        $d = $r->gscDaily($p['from'], $p['to']);
        $col = fn(string $k) => array_map(fn($day) => isset($d[$day]) ? (float)$d[$day][$k] : 0.0, $daysList);
        $pos = array_map(fn($day) => isset($d[$day]) && $d[$day]['impressions'] ? (float)$d[$day]['position'] : null, $daysList);
        $h .= '<div class="seo-cockpit">'
            . TpsSeoUi::tile('Clic da Google', TpsSeoUi::n($now['clicks']), TpsSeoUi::delta($now['clicks'], $prev['clicks']) . ' sul periodo precedente', $col('clicks'), '', false, false, 'blue', 'click')
            . TpsSeoUi::tile('Impressioni', TpsSeoUi::n($now['impressions']), TpsSeoUi::delta($now['impressions'], $prev['impressions']), $col('impressions'), 'volte in cui il sito è apparso', false, false, 'violet', 'eye')
            . TpsSeoUi::tile('Posizione media', $now['impressions'] ? TpsSeoUi::n($now['position'], 1) : '—', $now['impressions'] && $prev['impressions'] ? TpsSeoUi::delta($now['position'], $prev['position'], 'down', false, 1) : '', $pos, '1 = primo risultato', false, true, 'aqua', 'trophy')
            . TpsSeoUi::tile('CTR medio', TpsSeoUi::pct($now['ctr']), TpsSeoUi::delta($now['ctr'], $prev['ctr']), [], 'clic su impressioni', false, false, 'orange', 'percent')
            . '</div>';
    }
    // salute, indicizzazione, parole chiave
    $hs = TpsSeoReport::healthScore($health);
    $idx = $r->indexStatus();
    $ok = count(array_filter($idx, fn($x) => $x['verdict'] === 'PASS'));
    $ratio = $idx ? $ok / count($idx) : 0;
    $kw = $gsc ? $r->keywordRanks((string)$r->gscLastDay()) : [];
    $band = ['Prime 3' => 0, '4–10' => 0, '11–20' => 0, 'Oltre 20' => 0, 'Non in classifica' => 0];
    foreach ($kw as $k) { $x = $k['position']; $band[$x === null ? 'Non in classifica' : ($x <= 3 ? 'Prime 3' : ($x <= 10 ? '4–10' : ($x <= 20 ? '11–20' : 'Oltre 20')))]++; }
    $kwParts = []; $i = 1;
    foreach ($band as $label => $n) $kwParts[] = ['label' => $label, 'value' => (float)$n, 'cls' => 'k' . $i++];
    $h .= '<div class="seo-cockpit">'
        . ($health ? TpsSeoUi::gaugeTile('Salute SEO del sito', $hs['score'], 100, $hs['score'] . '<small>/100</small>', $hs['level'], $hs['label'], $hs['errors'] . ' errori · ' . $hs['warnings'] . ' avvisi su ' . (int)$health['pages'] . ' pagine')
            : '<section class="panel seo-tile"><h2>Salute SEO del sito</h2><p class="seo-muted">Controllo non ancora eseguito.</p></section>')
        . ($idx ? TpsSeoUi::gaugeTile('Pagine indicizzate', $ok, count($idx), $ok . '<small>/' . count($idx) . '</small>', $ratio >= 0.9 ? 'good' : ($ratio >= 0.6 ? 'warning' : 'serious'), $ratio >= 0.9 ? 'Quasi tutte su Google' : 'Parte delle pagine non è su Google', 'pagine controllate in Search Console', 'search')
            : '<section class="panel seo-tile"><h2>Pagine indicizzate</h2><p class="seo-muted">' . ($gsc ? 'Controllo in corso (di notte).' : 'Serve Search Console.') . '</p></section>')
        . '<section class="panel seo-wide"><h2>Parole chiave seguite: dove sono su Google</h2>'
        . ($kw ? TpsSeoUi::segbar($kwParts, 'parole chiave') : '<p class="seo-muted">' . ($gsc ? 'Aggiungi le parole chiave nella scheda "Parole chiave".' : 'Serve Search Console.') . '</p>') . '</section>'
        . '</div>';
    $h .= tpsSeoGa4Overview($m, $r, (int)$p['days'], (string)($q['section'] ?? ''));
    $h .= tpsSeoOtherSources($m, $r, $p);
    if (!$gsc) return $h;
    $d = $r->gscDaily($p['from'], $p['to']);
    // una misura per grafico: clic e impressioni hanno scale diverse
    $h .= '<div class="panels"><section class="panel"><h2>Clic al giorno</h2>' . TpsSeoUi::chart($daysList, [['label' => 'Clic', 'cls' => 's1', 'values' => array_map(fn($x) => (float)$x['clicks'], $d)]], ['height' => 190, 'width' => 440]) . '</section>'
        . '<section class="panel"><h2>Impressioni al giorno</h2>' . TpsSeoUi::chart($daysList, [['label' => 'Impressioni', 'cls' => 's2', 'values' => array_map(fn($x) => (float)$x['impressions'], $d)]], ['height' => 190, 'width' => 440]) . '</section></div>';
    $h .= '<section class="panel"><h2>Posizione media al giorno</h2>' . TpsSeoUi::chart($daysList, [['label' => 'Posizione (più in alto = meglio)', 'cls' => 's3', 'values' => array_map(fn($x) => $x['impressions'] ? (float)$x['position'] : null, $d)]], ['invert' => true, 'height' => 150, 'format' => fn($v) => TpsSeoUi::n($v, 1)]) . '</section>';
    $qs = $r->gscTop('query', $p['from'], $p['to'], $p['pfrom'], $p['pto'], 10);
    $ps = $r->gscTop('page', $p['from'], $p['to'], $p['pfrom'], $p['pto'], 10);
    $h .= '<div class="panels"><section class="panel"><h2>Ricerche principali</h2>' . TpsSeoUi::table(['Ricerca', 'Clic', 'Impr.', 'Pos.'], array_map(fn($x) => [TpsSeoUi::e($x['key']), TpsSeoUi::n($x['clicks']), TpsSeoUi::n($x['impressions']), tpsSeoPosCell($x['position'], $x['prev_position'])], $qs)) . '</section>'
        . '<section class="panel"><h2>Pagine principali</h2>' . TpsSeoUi::table(['Pagina', 'Clic', 'Impr.', 'Pos.'], array_map(fn($x) => [TpsSeoUi::link($x['key'], $base), TpsSeoUi::n($x['clicks']), TpsSeoUi::n($x['impressions']), tpsSeoPosCell($x['position'], $x['prev_position'])], $ps)) . '</section></div>';
    $langs = $r->gscLangs($p['from'], $p['to']);
    $lt = max(1, array_sum(array_column($langs, 'impressions')));
    $countries = $r->gscDim('country', $p['from'], $p['to'], 6);
    $ct = max(1, array_sum(array_map(fn($x) => (int)$x['impressions'], $countries)));
    $devices = $r->gscDim('device', $p['from'], $p['to']);
    $dt = max(1, array_sum(array_map(fn($x) => (int)$x['impressions'], $devices)));
    $mr = fn(string $label, int $impr, int $clicks, int $tot) => ['label' => $label, 'value' => (float)$impr, 'max' => (float)$tot, 'text' => '<strong>' . TpsSeoUi::pct($impr / $tot, 0) . '</strong> <span class="seo-muted">' . TpsSeoUi::n($impr) . ' impr. · ' . TpsSeoUi::n($clicks) . ' clic</span>'];
    $h .= '<div class="seo-cockpit">'
        . '<section class="panel"><h2>Lingua delle pagine</h2>' . TpsSeoUi::meters(array_map(fn($k, $x) => $mr(TPS_SEO_LANGS[$k] ?? $k, $x['impressions'], $x['clicks'], $lt), array_keys($langs), $langs)) . '</section>'
        . '<section class="panel"><h2>Paesi</h2>' . TpsSeoUi::meters(array_map(fn($x) => $mr(strtoupper((string)$x['val']), (int)$x['impressions'], (int)$x['clicks'], $ct), $countries)) . '</section>'
        . '<section class="panel"><h2>Dispositivi</h2>' . TpsSeoUi::meters(array_map(fn($x) => $mr(['mobile' => 'Smartphone', 'desktop' => 'Computer', 'tablet' => 'Tablet'][$x['val']] ?? $x['val'], (int)$x['impressions'], (int)$x['clicks'], $dt), $devices)) . '</section>'
        . '</div>';
    return $h;
}

/** Riquadri Google Analytics 4 della Panoramica: periodo fino a oggi, gli stessi numeri della scheda Analytics → Google Analytics. */
function tpsSeoGa4Overview(TpsSeoManager $m, TpsSeoReport $r, int $days, string $section): string
{
    $connected = $m->ga4() !== null;
    $has = $r->ga4LastDay() !== null;
    $synced = (string)($m->readJson('ga4-state.json')['synced_at'] ?? '');
    $failed = $connected && (int)($r->runs(1, 'ga4')[0]['ok'] ?? 1) === 0;
    $info = ($synced === '' ? 'Nessun aggiornamento ancora.' : 'Ultimo aggiornamento: ' . TpsSeoUi::e(substr($synced, 0, 16)) . ' UTC.')
        . ($failed ? ' <span class="seo-err">L\'ultimo tentativo non è riuscito: vedi Registro.</span>' : '')
        . (!$connected && $has ? ' <span class="seo-warn">Collegamento non attivo: i dati non si aggiornano.</span>' : '');
    $head = '<h3 class="seo-subhead">Google Analytics 4</h3>';
    $empty = fn(string $text): string => $head . '<section class="panel"><p class="empty">' . $text . '</p><p class="seo-note">' . $info . '</p></section>';
    if (!$has) return $empty($connected
        ? 'Collegato, ma non ci sono ancora dati: si contano solo le visite di chi accetta i cookie statistici e Google impiega 24-48 ore a elaborarle.'
        : 'Da collegare nel pannello tecnico → SEO Manager → Google Analytics 4.');
    $p = TpsSeoReport::period($m->today(), $days);
    $now = $r->ga4Totals($p['from'], $p['to']); $prev = $r->ga4Totals($p['pfrom'], $p['pto']);
    $leads = $r->ga4Leads($p['from'], $p['to']); $contacts = array_sum($leads);
    if ($now['sessions'] === 0 && $contacts === 0) return $empty('Nessuna visita con consenso ai cookie statistici nel periodo.');
    $daily = $r->ga4Daily($p['from'], $p['to']);
    $series = fn(string $k) => array_map(fn($d) => (float)($daily[$d][$k] ?? 0), TpsSeoReport::days($p['from'], $p['to']));
    $top = $r->ga4Top('c', $p['from'], $p['to'], 1)[0] ?? null;
    $names = ['generate_lead' => 'moduli', 'click_phone' => 'telefono', 'click_email' => 'email', 'click_whatsapp' => 'WhatsApp'];
    $analytics = $section === 'p-tps-seo-manager-seo' ? 'p-tps-seo-manager-analytics' : 'analytics';
    return $head . '<div class="seo-cockpit">'
        . TpsSeoUi::tile('Sessioni', TpsSeoUi::n($now['sessions']), TpsSeoUi::delta($now['sessions'], $prev['sessions']), $series('sessions'), '', false, false, 'blue', 'eye')
        . TpsSeoUi::tile('Utenti', TpsSeoUi::n($now['users']), TpsSeoUi::delta($now['users'], $prev['users']), $series('users'), 'somma degli utenti di ogni giorno', false, false, 'violet', 'users')
        . TpsSeoUi::tile('Canale principale', $top ? TpsSeoUi::e($top['key']) : '—', '', [], $top && $now['sessions'] ? TpsSeoUi::n($top['sessions']) . ' sessioni su ' . TpsSeoUi::n($now['sessions']) : '', false, false, 'aqua', 'share')
        . TpsSeoUi::tile('Contatti', TpsSeoUi::n($contacts), TpsSeoUi::delta($contacts, array_sum($r->ga4Leads($p['pfrom'], $p['pto']))), [], implode(' · ', array_map(fn($k, $n) => ($names[$k] ?? $k) . ' ' . TpsSeoUi::n($n), array_keys($leads), $leads)), false, false, 'orange', 'mail')
        . '</div><p class="seo-note">Solo visite con consenso ai cookie statistici. ' . $info . ' <a href="?section=' . $analytics . '&amp;tab=ga4&amp;days=' . $days . '">Dettaglio in Analytics</a></p>';
}

/** Riquadri delle altre fonti: Bing, velocità, AI, backlink. */
function tpsSeoOtherSources(TpsSeoManager $m, TpsSeoReport $r, array $p): string
{
    $bing = $r->hasBing() ? $r->bingTotals($p['from'], $p['to']) : null;
    $bingPrev = $bing ? $r->bingTotals($p['pfrom'], $p['pto']) : null;
    $psi = $r->psiLatest();
    $perf = array_values(array_filter(array_map(fn($x) => $x['perf'] === null ? null : (int)$x['perf'], $psi), fn($v) => $v !== null));
    $avg = $perf ? (int)round(array_sum($perf) / count($perf)) : null;
    $ai = $m->import('ai-visibility');
    $bl = $m->import('backlinks');
    $aiRate = isset($ai['summary']['mention_rate']) ? (float)$ai['summary']['mention_rate'] : null;
    $h = '<div class="seo-cockpit">';
    $h .= $bing ? TpsSeoUi::tile('Clic da Bing', TpsSeoUi::n($bing['clicks']), TpsSeoUi::delta($bing['clicks'], $bingPrev['clicks']), [], TpsSeoUi::n($bing['impressions']) . ' impressioni · anche ChatGPT e Copilot', false, false, 'blue', 'search')
        : '<section class="panel seo-tile tile-blue"><header>' . TpsSeoUi::icon('search', 'blue') . '<h2>Bing e Copilot</h2></header><p class="seo-muted">' . ($m->secret('bing') ? 'Collegato: i dati arrivano di notte.' : 'Da collegare nel pannello tecnico.') . '</p></section>';
    $h .= $avg !== null ? TpsSeoUi::gaugeTile('Velocità su mobile', $avg, 100, $avg . '<small>/100</small>', $avg >= 90 ? 'good' : ($avg >= 50 ? 'warning' : 'critical'), $avg >= 90 ? 'Veloce' : ($avg >= 50 ? 'Da migliorare' : 'Lenta'), 'media di ' . count($perf) . ' pagine (PageSpeed)', 'spark')
        : '<section class="panel seo-tile tile-aqua"><header>' . TpsSeoUi::icon('spark', 'aqua') . '<h2>Velocità su mobile</h2></header><p class="seo-muted">' . ($m->secret('psi') ? 'Prima misura nella notte.' : 'Da collegare nel pannello tecnico.') . '</p></section>';
    $h .= $aiRate !== null ? TpsSeoUi::gaugeTile('Citato dalle AI', $aiRate * 100, 100, TpsSeoUi::n($aiRate * 100, 0) . '<small>%</small>', $aiRate >= 0.3 ? 'good' : ($aiRate >= 0.1 ? 'warning' : 'serious'), 'delle domande controllate', 'rapporto del ' . substr((string)($ai['generated_at'] ?? ''), 0, 10), 'spark')
        : (function () use ($r, $p): string {
            $views = (int)array_sum(array_map(fn($x) => $x['channel'] === 'AI' ? (int)$x['views'] : 0, $r->sources($p['from'], $p['to'], 200)));
            $cat = []; foreach (TpsSeoAccessLog::BOTS as $name => [, $c]) $cat[$name] = $c;
            $hits = (int)array_sum(array_map(fn($b) => ($cat[$b['bot']] ?? '') === 'ai' ? (int)$b['hits'] : 0, $r->bots($p['from'], $p['to'])));
            return TpsSeoUi::tile('Arrivi dalle AI', TpsSeoUi::n($views), '', [], TpsSeoUi::n($hits) . ' letture dei crawler AI (ChatGPT, Claude, Perplexity…)', false, false, 'magenta', 'spark');
        })();
    $h .= isset($bl['summary']['referring_domains']) ? TpsSeoUi::tile('Siti che linkano ' . tpsSeoSiteName(), TpsSeoUi::n((int)$bl['summary']['referring_domains']), '', [], TpsSeoUi::n((int)($bl['summary']['backlinks'] ?? 0)) . ' link · rapporto del ' . substr((string)($bl['generated_at'] ?? ''), 0, 10), false, false, 'orange', 'link')
        : '<section class="panel seo-tile tile-orange"><header>' . TpsSeoUi::icon('link', 'orange') . '<h2>Siti che linkano ' . TpsSeoUi::e(tpsSeoSiteName()) . '</h2></header><p class="seo-muted">Primo rapporto mensile in arrivo.</p></section>';
    return $h . '</div>';
}

function tpsSeoTabBing(TpsSeoManager $m, TpsSeoReport $r, array $p, string $base, array $q, array $user, bool $gsc): string
{
    if (!$r->hasBing()) return '<section class="panel"><p class="empty">' . ($m->secret('bing') ? 'Bing è collegato: i dati arrivano con l\'aggiornamento notturno (Bing pubblica le statistiche con qualche giorno di ritardo).' : 'Bing Webmaster Tools non è ancora collegato (pannello tecnico → SEO Manager).') . '</p></section>';
    $p = TpsSeoReport::period($m->today(), $p['days']);
    $now = $r->bingTotals($p['from'], $p['to']); $prev = $r->bingTotals($p['pfrom'], $p['pto']);
    $days = TpsSeoReport::days($p['from'], $p['to']);
    $d = $r->bingDaily($p['from'], $p['to']);
    $h = '<div class="seo-cockpit">'
        . TpsSeoUi::tile('Clic da Bing', TpsSeoUi::n($now['clicks']), TpsSeoUi::delta($now['clicks'], $prev['clicks']), array_map(fn($x) => (float)($d[$x]['clicks'] ?? 0), $days), '', false, false, 'blue', 'click')
        . TpsSeoUi::tile('Impressioni su Bing', TpsSeoUi::n($now['impressions']), TpsSeoUi::delta($now['impressions'], $prev['impressions']), array_map(fn($x) => (float)($d[$x]['impressions'] ?? 0), $days), '', false, false, 'violet', 'eye')
        . '<section class="panel seo-tile seo-wide tile-aqua"><header>' . TpsSeoUi::icon('spark', 'aqua') . '<h2>Perché conta Bing</h2></header><p>Bing fornisce i risultati web a <strong>ChatGPT Search</strong>, <strong>Microsoft Copilot</strong>, DuckDuckGo, Ecosia e Yahoo. Essere indicizzati e ben posizionati qui aumenta le probabilità di essere citati dalle AI. Le pagine nuove vengono segnalate subito con IndexNow.</p></section>'
        . '</div>';
    $h .= '<div class="panels"><section class="panel"><h2>Impressioni al giorno</h2>' . TpsSeoUi::chart($days, [['label' => 'Impressioni Bing', 'cls' => 'violet', 'values' => array_map(fn($x) => (float)$x['impressions'], $d)]], ['height' => 190, 'width' => 440]) . '</section>'
        . '<section class="panel"><h2>Clic al giorno</h2>' . TpsSeoUi::chart($days, [['label' => 'Clic Bing', 'cls' => 'blue', 'values' => array_map(fn($x) => (float)$x['clicks'], $d)]], ['height' => 190, 'width' => 440]) . '</section></div>';
    $rows = fn(array $list, bool $page) => array_map(fn($x) => [$page ? TpsSeoUi::link($x['key'], $base) : TpsSeoUi::e($x['key']), TpsSeoUi::n($x['clicks']), TpsSeoUi::n($x['impressions']), $x['position'] ? TpsSeoUi::n($x['position'], 1) : '—'], $list);
    return $h . '<div class="panels"><section class="panel"><h2>Ricerche su Bing</h2>' . TpsSeoUi::table(['Ricerca', 'Clic', 'Impr.', 'Pos.'], $rows($r->bingTop('q', $p['pfrom'], $p['to'], 50), false), 'Nessuna ricerca registrata da Bing.') . '</section>'
        . '<section class="panel"><h2>Pagine su Bing</h2>' . TpsSeoUi::table(['Pagina', 'Clic', 'Impr.', 'Pos.'], $rows($r->bingTop('p', $p['pfrom'], $p['to'], 50), true), 'Nessuna pagina registrata da Bing.') . '</section></div>';
}

function tpsSeoTabVelocita(TpsSeoManager $m, TpsSeoReport $r, array $p, string $base, array $q, array $user, bool $gsc): string
{
    $list = $r->psiLatest('mobile');
    $desk = [];
    foreach ($r->psiLatest('desktop') as $x) $desk[(string)$x['url']] = $x;
    if (!$list && !$desk) return '<section class="panel"><p class="empty">' . ($m->secret('psi') ? 'PageSpeed è collegato: la prima misura arriva con l\'aggiornamento notturno (poi una volta a settimana).' : 'PageSpeed Insights non è ancora collegato (pannello tecnico → SEO Manager).') . '</p></section>';
    $avg = static function (array $rows, string $k): ?float {
        $v = array_values(array_filter(array_map(fn($x) => $x[$k] === null ? null : (float)$x[$k], $rows), fn($v) => $v !== null));
        return $v ? array_sum($v) / count($v) : null;
    };
    $lvl = fn(?float $s) => $s === null ? 'warning' : ($s >= 90 ? 'good' : ($s >= 50 ? 'warning' : 'critical'));
    $lab = fn(?float $s) => $s === null ? '—' : ($s >= 90 ? 'Buono' : ($s >= 50 ? 'Da migliorare' : 'Scarso'));
    $h = '';
    foreach (['mobile' => ['Da mobile (quello che conta per Google)', $list], 'desktop' => ['Da desktop', array_values($desk)]] as $dev => [$title, $rows]) {
        if (!$rows) { $h .= '<section class="panel"><h2>' . $title . '</h2><p class="empty">Prima misura da ' . $dev . ' con l\'aggiornamento notturno.</p></section>'; continue; }
        $h .= '<h3 class="seo-subhead">' . $title . '</h3><div class="seo-cockpit">';
        foreach (['perf' => ['Prestazioni', 'spark'], 'seo' => ['SEO tecnica', 'search'], 'a11y' => ['Accessibilità', 'users'], 'bp' => ['Buone pratiche', 'shield']] as $k => [$label, $icon]) {
            $v = $avg($rows, $k);
            $h .= TpsSeoUi::gaugeTile($label, (float)($v ?? 0), 100, ($v === null ? '—' : (string)round($v)) . '<small>/100</small>', $lvl($v), $lab($v), 'media su ' . count($rows) . ' pagine · ' . $dev, $icon);
        }
        $h .= '</div>';
    }
    $wm = $r->psiWeekly(12, 'mobile'); $wd = $r->psiWeekly(12, 'desktop');
    $days = array_values(array_unique(array_merge(array_keys($wm), array_keys($wd)))); sort($days);
    $fill = static function (array $v) use ($days): array { $o = []; $last = null; foreach ($days as $d) { $last = $v[$d] ?? $last; if ($last !== null) $o[$d] = $last; } return $o; };
    $wm = $fill($wm); $wd = $fill($wd);
    if (count($days) >= 2) $h .= '<section class="panel"><h2>Andamento delle prestazioni</h2>' . TpsSeoUi::chart($days, [
        ['label' => 'Mobile (media)', 'cls' => 'aqua', 'values' => $wm],
        ['label' => 'Desktop (media)', 'cls' => 'violet', 'values' => $wd]], ['height' => 170]) . '</section>';
    $g = function (string $metric, $v, string $txt): string {
        $grade = TpsSeoPsi::grade($metric, $v === null ? null : (float)$v);
        return $grade === null ? '<span class="seo-muted">—</span>' : TpsSeoUi::status($grade, $txt);
    };
    $ms = fn($v) => $v === null ? '—' : TpsSeoUi::n((float)$v / 1000, 1) . ' s';
    $score = fn($v) => $v === null ? '<span class="seo-muted">—</span>' : '<strong class="seo-rank ' . ((int)$v >= 90 ? 'top3' : ((int)$v >= 50 ? 'top20' : '')) . '">' . (int)$v . '</strong>';
    $urls = array_values(array_unique(array_merge(array_map(fn($x) => (string)$x['url'], $list), array_keys($desk))));
    $mob = [];
    foreach ($list as $x) $mob[(string)$x['url']] = $x;
    $rows = array_map(function (string $u) use ($mob, $desk, $base, $g, $ms, $score) {
        $a = $mob[$u] ?? null; $d = $desk[$u] ?? null;
        $f = $a['f_cat'] ?? '';
        return [TpsSeoUi::link($u, $base),
            $score($a['perf'] ?? null), $score($d['perf'] ?? null),
            $g('lcp', $a['lcp'] ?? null, $ms($a['lcp'] ?? null)), $g('lcp', $d['lcp'] ?? null, $ms($d['lcp'] ?? null)),
            $g('cls', $a['cls'] ?? null, ($a['cls'] ?? null) === null ? '—' : TpsSeoUi::n((float)$a['cls'], 2)), $g('cls', $d['cls'] ?? null, ($d['cls'] ?? null) === null ? '—' : TpsSeoUi::n((float)$d['cls'], 2)),
            $g('tbt', $a['tbt'] ?? null, ($a['tbt'] ?? null) === null ? '—' : TpsSeoUi::n((float)$a['tbt']) . ' ms'), $g('tbt', $d['tbt'] ?? null, ($d['tbt'] ?? null) === null ? '—' : TpsSeoUi::n((float)$d['tbt']) . ' ms'),
            $f !== '' ? TpsSeoUi::status(['FAST' => 'good', 'AVERAGE' => 'warning', 'SLOW' => 'critical'][$f] ?? 'warning', ['FAST' => 'Veloce', 'AVERAGE' => 'Medio', 'SLOW' => 'Lento'][$f] ?? $f) : '<span class="seo-muted">pochi dati</span>',
            TpsSeoUi::e(substr((string)($a['run_at'] ?? $d['run_at'] ?? ''), 0, 10))];
    }, $urls);
    return $h . '<section class="panel"><h2>Pagine misurate: mobile e desktop a confronto</h2><p class="seo-note">Per ogni metrica la prima colonna è mobile (📱), la seconda desktop (🖥). LCP = tempo per vedere il contenuto principale (buono sotto 2,5 s). CLS = spostamenti della pagina (buono sotto 0,1). TBT = blocchi durante il caricamento (buono sotto 200 ms). "Utenti reali" = dati Chrome degli ultimi 28 giorni da mobile, quando Google ne ha abbastanza.</p>'
        . TpsSeoUi::table(['Pagina', '📱 Prestazioni', '🖥 Prestazioni', '📱 LCP', '🖥 LCP', '📱 CLS', '🖥 CLS', '📱 TBT', '🖥 TBT', 'Utenti reali', 'Misura'], $rows) . '</section>';
}

function tpsSeoTabAi(TpsSeoManager $m, TpsSeoReport $r, array $p, string $base, array $q, array $user, bool $gsc): string
{
    $ai = $m->import('ai-visibility');
    $bl = $m->import('backlinks');
    $h = '';
    // dai log: crawler e arrivi dalle AI
    $pp = TpsSeoReport::period($m->today(), $p['days']);
    $bots = $r->bots($pp['from'], $pp['to']);
    $cat = [];
    foreach (TpsSeoAccessLog::BOTS as $name => [, $c]) $cat[$name] = $c;
    $aiBots = array_values(array_filter($bots, fn($b) => ($cat[$b['bot']] ?? '') === 'ai'));
    $maxB = max(1, ...array_map(fn($b) => (int)$b['hits'], $aiBots ?: [['hits' => 1]]));
    $tones = ['OpenAI' => 'aqua', 'Anthropic' => 'orange', 'Perplexity' => 'blue', 'Meta AI' => 'violet', 'Common Crawl' => 'yellow', 'ByteDance' => 'magenta', 'Amazon' => 'red'];
    $refs = array_values(array_filter($r->sources($pp['from'], $pp['to'], 100), fn($x) => $x['channel'] === 'AI'));
    $h .= '<div class="seo-cockpit"><section class="panel seo-wide"><h2>Chi legge il sito per le AI (dal log del server)</h2>'
        . TpsSeoUi::rankList(array_map(fn($b) => ['label' => $b['bot'], 'value' => (float)$b['hits'], 'max' => (float)$maxB, 'tone' => $tones[$b['bot']] ?? 'blue', 'icon' => 'bot', 'text' => '<strong>' . TpsSeoUi::n((int)$b['hits']) . '</strong> <span class="seo-muted">richieste · ' . TpsSeoUi::n((int)$b['pages']) . ' pagine</span>'], $aiBots))
        . '</section><section class="panel seo-wide"><h2>Visite arrivate dalle AI</h2>'
        . TpsSeoUi::rankList(array_map(fn($x) => ['label' => $x['source'], 'value' => (float)$x['views'], 'max' => (float)max(1, ...array_map(fn($y) => (int)$y['views'], $refs)), 'tone' => 'aqua', 'icon' => 'spark', 'text' => '<strong>' . TpsSeoUi::n((int)$x['views']) . '</strong> <span class="seo-muted">ingressi</span>'], $refs))
        . '<p class="seo-note">ChatGPT, Perplexity, Gemini, Copilot, Claude: persone che hanno cliccato un link a ' . TpsSeoUi::e(tpsSeoSiteName()) . ' dentro una risposta.</p></section></div>';
    // rapporto OpenSEO visibilità AI
    if ($ai) {
        $prompts = (array)($ai['prompts'] ?? []);
        $engines = [];
        foreach ($prompts as $pr) foreach ((array)($pr['engines'] ?? []) as $e => $v) $engines[$e] = true;
        $engines = array_keys($engines);
        $cell = fn($v) => !is_array($v) ? '<span class="seo-muted">—</span>' : (!empty($v['cited']) ? TpsSeoUi::status('good', 'citato') : (!empty($v['mentioned']) ? TpsSeoUi::status('warning', 'nominato') : '<span class="seo-muted">no</span>'));
        $h .= '<section class="panel"><h2>Le AI citano ' . TpsSeoUi::e(tpsSeoSiteName()) . '? (rapporto del ' . TpsSeoUi::e(substr((string)($ai['generated_at'] ?? ''), 0, 10)) . ')</h2><p class="seo-note">Domande che un utente farebbe a un assistente AI; "citato" = link al sito nella risposta, "nominato" = marchio senza link. Fonte: OpenSEO, una volta al mese.</p>'
            . TpsSeoUi::table(array_merge(['Domanda'], array_map('ucfirst', $engines)), array_map(fn($pr) => array_merge([TpsSeoUi::e((string)($pr['prompt'] ?? ''))], array_map(fn($e) => $cell($pr['engines'][$e] ?? null), $engines)), $prompts));
        if (!empty($ai['competitors'])) $h .= '<h3>Chi viene citato al posto nostro</h3>' . TpsSeoUi::table(['Sito', 'Citazioni'], array_map(fn($c) => [TpsSeoUi::e((string)($c['domain'] ?? '')), TpsSeoUi::n((int)($c['mentions'] ?? 0))], array_slice((array)$ai['competitors'], 0, 12)));
        $h .= '</section>';
    } else $h .= '<section class="panel"><h2>Citazioni nelle risposte delle AI</h2><p>Gratis: <strong>Bing Webmaster Tools → AI Performance</strong> mostra quante volte le pagine di ' . TpsSeoUi::e(tpsSeoSiteName()) . ' sono citate nelle risposte di Copilot e di Bing. Il controllo su ChatGPT, Gemini, Perplexity e Claude con OpenSEO è a pagamento (circa 3.500 crediti per 12 domande): si attiva solo su decisione del titolare e compare qui.</p><p><a class="seo-url" href="https://www.bing.com/webmasters/aiperformance?siteUrl=' . TpsSeoUi::e(rawurlencode($m->settings()['bing_site'])) . '" target="_blank" rel="noopener noreferrer">Apri AI Performance su Bing ↗</a></p></section>';
    // rapporto backlink
    if ($bl) {
        $s = (array)($bl['summary'] ?? []);
        $h .= '<div class="seo-cockpit">'
            . TpsSeoUi::tile('Siti che linkano', TpsSeoUi::n((int)($s['referring_domains'] ?? 0)), isset($s['prev_referring_domains']) ? TpsSeoUi::delta((float)$s['referring_domains'], (float)$s['prev_referring_domains']) : '', [], 'domini diversi', false, false, 'orange', 'link')
            . TpsSeoUi::tile('Link totali', TpsSeoUi::n((int)($s['backlinks'] ?? 0)), '', [], 'verso il sito', false, false, 'violet', 'share')
            . TpsSeoUi::tile('Nuovi nel mese', TpsSeoUi::n(count((array)($bl['new'] ?? []))), '', [], '', false, false, 'green', 'spark')
            . TpsSeoUi::tile('Persi nel mese', TpsSeoUi::n(count((array)($bl['lost'] ?? []))), '', [], '', false, false, 'red', 'alert')
            . '</div>';
        $h .= '<section class="panel"><h2>Siti che linkano ' . TpsSeoUi::e(tpsSeoSiteName()) . ' (rapporto del ' . TpsSeoUi::e(substr((string)($bl['generated_at'] ?? ''), 0, 10)) . ')</h2>'
            . TpsSeoUi::table(['Sito', 'Pagina che linka', 'Testo del link', 'Visto dal'], array_map(fn($x) => [TpsSeoUi::e((string)($x['domain'] ?? '')), isset($x['url']) ? '<a class="seo-url" href="' . TpsSeoUi::e((string)$x['url']) . '" target="_blank" rel="noopener noreferrer nofollow">' . TpsSeoUi::e(mb_substr((string)$x['url'], 0, 70)) . '</a>' : '—', TpsSeoUi::e((string)($x['anchor'] ?? '')), TpsSeoUi::e(substr((string)($x['first_seen'] ?? ''), 0, 10))], array_slice((array)($bl['top'] ?? []), 0, 50)), 'Ancora nessun link da altri siti: è il prossimo lavoro (consorzi, Pro Loco, associazioni, stampa locale).')
            . '</section>';
    }
    return $h;
}

function tpsSeoTabRicerche(TpsSeoManager $m, TpsSeoReport $r, array $p, string $base, array $q, array $user, bool $gsc): string
{
    if (!$gsc) return tpsSeoNeedGsc($gsc);
    $f = mb_substr(trim((string)($q['q'] ?? '')), 0, 80);
    $rows = $r->gscTop('query', $p['from'], $p['to'], $p['pfrom'], $p['pto'], 200, $f);
    $form = '<form method="get" class="seo-filter"><input type="hidden" name="section" value="seo"><input type="hidden" name="tab" value="ricerche"><input type="hidden" name="days" value="' . $p['days'] . '"><label>Filtra <input name="q" value="' . TpsSeoUi::e($f) . '" maxlength="80"></label><button>Filtra</button></form>';
    return '<section class="panel"><h2>Ricerche con cui il sito compare su Google</h2>' . $form . TpsSeoUi::table(['Ricerca', 'Clic', 'Impressioni', 'CTR', 'Posizione', 'Clic periodo prec.'],
        array_map(fn($x) => [TpsSeoUi::e($x['key']), TpsSeoUi::n($x['clicks']), TpsSeoUi::n($x['impressions']), TpsSeoUi::pct($x['ctr']), tpsSeoPosCell($x['position'], $x['prev_position']), TpsSeoUi::n($x['prev_clicks'])], $rows)) . '</section>';
}

function tpsSeoTabPagine(TpsSeoManager $m, TpsSeoReport $r, array $p, string $base, array $q, array $user, bool $gsc): string
{
    if (!$gsc) return tpsSeoNeedGsc($gsc);
    $rows = $r->gscTop('page', $p['from'], $p['to'], $p['pfrom'], $p['pto'], 200);
    $crawl = $r->lastCrawl();
    return '<section class="panel"><h2>Pagine nei risultati di Google</h2>' . TpsSeoUi::table(['Pagina', 'Clic', 'Impressioni', 'CTR', 'Posizione', 'Ultima visita di Googlebot'],
        array_map(fn($x) => [TpsSeoUi::link($x['key'], $base), TpsSeoUi::n($x['clicks']), TpsSeoUi::n($x['impressions']), TpsSeoUi::pct($x['ctr']), tpsSeoPosCell($x['position'], $x['prev_position']), TpsSeoUi::e(isset($crawl[(string)parse_url($x['key'], PHP_URL_PATH)]) ? TpsSeoUi::date($crawl[(string)parse_url($x['key'], PHP_URL_PATH)]) : '—')], $rows)) . '</section>';
}

function tpsSeoTabParole(TpsSeoManager $m, TpsSeoReport $r, array $p, string $base, array $q, array $user, bool $gsc): string
{
    $can = ($user['can'])('seo.manage');
    $last = $r->gscLastDay() ?? $m->today();
    $ranks = $r->keywordRanks($last, 28);
    $days = TpsSeoReport::days((new DateTimeImmutable($last))->modify('-27 days')->format('Y-m-d'), $last);
    $rows = [];
    foreach ($ranks as $k) {
        $pos = $k['position'];
        $badge = $pos === null ? '<span class="seo-muted">non in classifica</span>' : '<strong class="seo-rank ' . ($pos <= 3 ? 'top3' : ($pos <= 10 ? 'top10' : ($pos <= 20 ? 'top20' : 'far'))) . '">' . TpsSeoUi::n($pos, 1) . '</strong>';
        $target = $k['target'] !== '' ? TpsSeoUi::link($k['target'], $base) : '<span class="seo-muted">—</span>';
        $mismatch = $k['target'] !== '' && $k['page'] !== '' && rtrim((string)parse_url($k['page'], PHP_URL_PATH), '/') !== rtrim((string)parse_url($k['target'], PHP_URL_PATH) ?: $k['target'], '/');
        $rows[] = ['<strong>' . TpsSeoUi::e($k['keyword']) . '</strong>', $badge . ' ' . TpsSeoUi::delta($pos, $k['prev'], 'down', false, 1), TpsSeoUi::spark($days, $k['series']), TpsSeoUi::n($k['impressions']), TpsSeoUi::n($k['clicks']),
            ($k['page'] !== '' ? TpsSeoUi::link($k['page'], $base) : '<span class="seo-muted">—</span>') . ($mismatch ? ' <span class="seo-warn" title="Google mostra una pagina diversa da quella obiettivo">≠ obiettivo</span>' : ''), $target,
            $can ? tpsSeoOpForm($user, 'p_seo_kw_remove', '<input type="hidden" name="id" value="' . (int)$k['id'] . '">', 'Togli', 'parole', 'seo-inline') : ''];
    }
    $h = '<section class="panel"><h2>Ranking delle parole chiave</h2><p>Posizione media su Google negli ultimi 7 giorni (pesata sulle impressioni), variazione rispetto ai 7 precedenti e tendenza di 28 giorni. Fonte: Search Console, senza costi.</p>'
        . TpsSeoUi::table(['Parola chiave', 'Posizione', 'Tendenza 28 gg', 'Impressioni', 'Clic', 'Pagina che si posiziona', 'Pagina obiettivo', ''], $rows, 'Nessuna parola chiave seguita: aggiungile qui sotto.') . '</section>';
    if ($can) {
        $h .= '<section class="panel"><h2>Aggiungi parole chiave</h2>' . tpsSeoOpForm($user, 'p_seo_kw_add',
            '<label>Parole chiave (una per riga, massimo 50) <textarea name="keywords" rows="4" maxlength="5000" required></textarea></label><label>Pagina obiettivo (facoltativa, vale per tutte) <input name="target" maxlength="400" placeholder="/blog/nome-articolo/"></label>', 'Aggiungi', 'parole') . '</section>';
        $sugg = $gsc ? $r->keywordSuggestions($p['from'], $p['to']) : [];
        if ($sugg) $h .= '<section class="panel"><h2>Ricerche già presenti su Google, non ancora seguite</h2>' . TpsSeoUi::table(['Ricerca', 'Impressioni', 'Posizione', ''],
            array_map(fn($s) => [TpsSeoUi::e($s['query']), TpsSeoUi::n($s['impressions']), TpsSeoUi::n($s['position'], 1), tpsSeoOpForm($user, 'p_seo_kw_add', '<input type="hidden" name="keywords" value="' . TpsSeoUi::e($s['query']) . '">', 'Segui', 'parole', 'seo-inline')], $sugg)) . '</section>';
    }
    return $h;
}

function tpsSeoTabOpportunita(TpsSeoManager $m, TpsSeoReport $r, array $p, string $base, array $q, array $user, bool $gsc): string
{
    $h = '';
    $health = $m->readJson('health.json');
    $urls = $health['urls'] ?? [];
    if ($gsc) {
        $sd = $r->strikingDistance($p['from'], $p['to']);
        $h .= '<section class="panel"><h2>Vicine alle prime posizioni (4–20)</h2><p>Ricerche per cui una pagina è già vicina alla cima: arricchire il testo con quella ricerca, migliorare titolo e collegamenti interni verso la pagina è il modo più rapido per guadagnare clic.</p>'
            . TpsSeoUi::table(['Ricerca', 'Pagina', 'Posizione', 'Impressioni', 'Clic'], array_map(fn($x) => [TpsSeoUi::e($x['query']), TpsSeoUi::link($x['page'], $base), TpsSeoUi::n($x['position'], 1), TpsSeoUi::n($x['impressions']), TpsSeoUi::n($x['clicks'])], $sd), 'Nessuna ricerca in questa fascia (servono almeno 10 impressioni).') . '</section>';
        $lc = $r->lowCtr($p['from'], $p['to']);
        $h .= '<section class="panel"><h2>Titolo e descrizione da migliorare</h2><p>Pagine in prima pagina che ricevono molti meno clic del normale per la loro posizione: il risultato non invoglia.</p>'
            . TpsSeoUi::table(['Pagina', 'Posizione', 'Impressioni', 'CTR', 'CTR atteso'], array_map(fn($x) => [TpsSeoUi::link($x['page'], $base), TpsSeoUi::n($x['position'], 1), TpsSeoUi::n($x['impressions']), TpsSeoUi::pct($x['ctr']), TpsSeoUi::pct($x['expected'], 0)], $lc), 'Nessuna pagina con CTR anomalo (servono almeno 50 impressioni).') . '</section>';
        if ($urls) {
            $none = $r->noImpressions($urls, $p['from'], $p['to']);
            $h .= '<section class="panel"><h2>Pagine mai apparse su Google nel periodo</h2><p>' . count($none) . ' pagine della sitemap su ' . count($urls) . ' senza impressioni: da collegare meglio dalle pagine forti o da rivedere nel contenuto.</p>'
                . TpsSeoUi::table(['Pagina'], array_map(fn($u) => [TpsSeoUi::link($u, $base)], array_slice($none, 0, 60)), 'Tutte le pagine hanno impressioni.') . '</section>';
        }
    }
    // pagine mai lette da Googlebot (dai log)
    if ($urls) {
        $crawl = $r->lastCrawl('Google');
        $limit = (new DateTimeImmutable($m->today()))->modify('-30 days')->format('Y-m-d');
        $stale = [];
        foreach ($urls as $u) { $path = (string)parse_url($u, PHP_URL_PATH); $d = $crawl[$path] ?? null; if ($d === null || $d < $limit) $stale[] = [TpsSeoUi::link($u, $base), $d === null ? '<span class="seo-warn">mai (da quando si leggono i log)</span>' : TpsSeoUi::e(TpsSeoUi::date($d))]; }
        $h .= '<section class="panel"><h2>Pagine che Googlebot non visita da 30 giorni</h2><p>Dai log del server. Le pagine nuove o poco collegate vengono visitate meno: aggiungere collegamenti interni e chiedere l\'indicizzazione in Search Console.</p>'
            . TpsSeoUi::table(['Pagina', 'Ultima visita di Googlebot'], array_slice($stale, 0, 60), 'Googlebot ha visitato tutte le pagine della sitemap negli ultimi 30 giorni.') . '</section>';
    }
    $nf = array_filter($r->notFound($p['from'], $p['to'], 50), fn($x) => (int)$x['humans'] > 0 || $x['referer'] !== '');
    $h .= '<section class="panel"><h2>Redirect da creare</h2><p>Indirizzi non trovati che ricevono visite da persone o collegamenti: un 301 verso la pagina giusta recupera traffico e valore SEO.</p>'
        . TpsSeoUi::table(['Indirizzo', 'Richieste', 'Da persone', 'Provenienza'], array_map(fn($x) => ['<code>' . TpsSeoUi::e($x['path']) . '</code>', TpsSeoUi::n((int)$x['hits']), TpsSeoUi::n((int)$x['humans']), TpsSeoUi::e($x['referer'] ?: '—')], $nf), 'Nessun indirizzo da reindirizzare.') . '</section>';
    return $h;
}

function tpsSeoTabIndicizzazione(TpsSeoManager $m, TpsSeoReport $r, array $p, string $base, array $q, array $user, bool $gsc): string
{
    $rows = $r->indexStatus();
    if (!$rows) return '<section class="panel"><p class="empty">' . ($m->gsc() ? 'Il primo controllo dell\'indicizzazione parte con l\'aggiornamento notturno (fino a ' . (int)$m->settings()['inspect_per_day'] . ' pagine al giorno).' : 'Serve il collegamento a Search Console.') . '</p></section>';
    $ok = count(array_filter($rows, fn($x) => $x['verdict'] === 'PASS'));
    $label = ['PASS' => 'Indicizzata', 'NEUTRAL' => 'Non indicizzata', 'FAIL' => 'Errore', 'PARTIAL' => 'Parziale'];
    return '<section class="panel"><h2>Stato di indicizzazione</h2><p>' . $ok . ' pagine indicizzate su ' . count($rows) . ' controllate. Controllo a rotazione con l\'API di Search Console; per una pagina nuova si può chiedere l\'indicizzazione da Search Console.</p>'
        . TpsSeoUi::table(['Pagina', 'Esito', 'Stato secondo Google', 'Ultima scansione', 'Canonical scelto da Google', 'Controllo'], array_map(fn($x) => [
            TpsSeoUi::link((string)$x['url'], $base), '<span class="' . ($x['verdict'] === 'PASS' ? 'seo-ok' : 'seo-warn') . '">' . TpsSeoUi::e($label[$x['verdict']] ?? $x['verdict']) . '</span>', TpsSeoUi::e($x['coverage']),
            TpsSeoUi::e($x['last_crawl'] ? substr((string)$x['last_crawl'], 0, 10) : '—'),
            $x['google_canonical'] !== '' && rtrim((string)$x['google_canonical'], '/') !== rtrim((string)$x['url'], '/') ? '<span class="seo-warn">' . TpsSeoUi::e($x['google_canonical']) . '</span>' : '<span class="seo-muted">uguale</span>',
            TpsSeoUi::e(substr((string)$x['checked_at'], 0, 10))], $rows)) . '</section>';
}

function tpsSeoTabSalute(TpsSeoManager $m, TpsSeoReport $r, array $p, string $base, array $q, array $user, bool $gsc): string
{
    $h = $m->readJson('health.json');
    if (!$h) return '<section class="panel"><p class="empty">Il controllo della salute del sito parte con l\'aggiornamento notturno.</p></section>';
    $out = '<section class="panel"><h2>Salute SEO delle pagine</h2><p>Controllo del ' . TpsSeoUi::e(substr((string)$h['checked_at'], 0, 16)) . ' UTC su ' . (int)$h['pages'] . ' pagine della sitemap, letto dai file pubblicati.</p>';
    $order = ['error' => 0, 'warn' => 1, 'info' => 2];
    $codes = array_keys($h['issues'] ?? []);
    usort($codes, fn($a, $b) => ($order[TpsSeoHealth::LABELS[$a][1] ?? 'info'] <=> $order[TpsSeoHealth::LABELS[$b][1] ?? 'info']) ?: count($h['issues'][$b]) <=> count($h['issues'][$a]));
    if (!$codes) return $out . '<p class="seo-ok">Nessun problema trovato.</p></section>';
    $lvl = ['error' => ['Errore', 'seo-err'], 'warn' => ['Avviso', 'seo-warn'], 'info' => ['Info', 'seo-muted']];
    $out .= TpsSeoUi::table(['Problema', 'Gravità', 'Pagine'], array_map(fn($c) => [TpsSeoUi::e(TpsSeoHealth::LABELS[$c][0] ?? $c), '<span class="' . $lvl[TpsSeoHealth::LABELS[$c][1] ?? 'info'][1] . '">' . $lvl[TpsSeoHealth::LABELS[$c][1] ?? 'info'][0] . '</span>', (string)count($h['issues'][$c])], $codes)) . '</section>';
    foreach ($codes as $c) {
        $list = $h['issues'][$c];
        $out .= '<details class="panel seo-details"><summary><strong>' . TpsSeoUi::e(TpsSeoHealth::LABELS[$c][0] ?? $c) . '</strong> — ' . count($list) . ' pagine</summary>'
            . TpsSeoUi::table(['Pagina', 'Dettaglio'], array_map(fn($i) => [TpsSeoUi::link($i['url'], $base), TpsSeoUi::e($i['detail'])], array_slice($list, 0, 200))) . '</details>';
    }
    return $out;
}

function tpsSeoTabRegistro(TpsSeoManager $m, TpsSeoReport $r, array $p, string $base, array $q, array $user, bool $gsc): string
{
    $log = $r->editorLog(60);
    $h = '<section class="panel"><h2>Modifiche di SEO Autopilot e redazione</h2>';
    if (!$log['available']) return $h . '<p>Archivio dell\'editor non disponibile in questo ambiente.</p></section>';
    $act = ['seo' => 'Campi SEO', 'save' => 'Salvataggio', 'translation' => 'Traduzione', 'rollback' => 'Ripristino', 'rename' => 'Cambio indirizzo', 'import' => 'Import', 'publish' => 'Pubblicazione'];
    $h .= '<p>Ogni modifica è una revisione annullabile nell\'editor (Post → storico). Misure registrate dall\'autopilot: ' . TpsSeoUi::n($log['observations']) . '.</p>'
        . TpsSeoUi::table(['Data (UTC)', 'Autore', 'Operazione', 'Contenuto', 'Lingua'], array_map(fn($x) => [TpsSeoUi::e(substr((string)$x['created_at'], 0, 16)), TpsSeoUi::e($x['author'] === 'autopilot' ? 'SEO Autopilot' : 'Claude (redazione)'),
            TpsSeoUi::e($act[$x['action']] ?? $x['action']), TpsSeoUi::e(($x['title'] !== '' ? $x['title'] . ' · ' : '') . $x['type'] . '/' . $x['slug']), TpsSeoUi::e(strtoupper((string)$x['lang']))], $log['revisions']), 'Nessuna modifica automatica registrata.') . '</section>';
    $h .= '<section class="panel"><h2>Raccolta dei dati</h2>' . TpsSeoUi::table(['Quando (UTC)', 'Lavoro', 'Esito', 'Dettaglio'], array_map(fn($x) => [TpsSeoUi::e(substr((string)$x['started_at'], 0, 16)), TpsSeoUi::e(['log' => 'Log del server', 'gsc' => 'Search Console', 'inspect' => 'Indicizzazione', 'health' => 'Salute del sito', 'ga4' => 'Google Analytics 4'][$x['job']] ?? $x['job']),
        (int)$x['ok'] ? '<span class="seo-ok">OK</span>' : '<span class="seo-err">Errore</span>', TpsSeoUi::e($x['message'])], $r->runs(25)), 'Nessun lavoro eseguito.') . '</section>';
    return $h;
}

/** Azioni operative: parole chiave. */
function tpsSeoKwAdd(TpsSeoManager $m, array $post, array $user): array
{
    $target = $m->normalizeTarget((string)($post['target'] ?? ''));
    $list = array_slice(array_values(array_unique(array_filter(array_map(fn($k) => TpsSeoManager::normalizeKeyword($k), preg_split('/\R/u', (string)($post['keywords'] ?? ''))), fn($k) => $k !== ''))), 0, 50);
    if (!$list) throw new InvalidArgumentException('Nessuna parola chiave.');
    if ($target !== '') {
        // Con una pagina obiettivo valgono le regole di "track": nessun doppione, e i conflitti si vedono invece di passare per «già seguite».
        $x = $m->trackKeywords($list, $target, (string)$user['username']);
        $notice = count($x['added']) . ' parole chiave aggiunte';
        if ($x['targeted']) $notice .= ', ' . count($x['targeted']) . ' già seguite e ora collegate alla pagina';
        if ($x['existing']) $notice .= ', ' . count($x['existing']) . ' già seguite per questa pagina';
        if ($x['conflicts']) $notice .= '. ' . count($x['conflicts']) . ' non cambiate, già seguite per un\'altra pagina: '
            . implode('; ', array_map(static fn(array $c): string => $c['keyword'] . ' → ' . $c['target'], array_slice($x['conflicts'], 0, 5))) . (count($x['conflicts']) > 5 ? '; …' : '');
        return ['notice' => $notice . '.', 'query' => 'tab=parole'];
    }
    $n = 0;
    foreach ($list as $k) if ($m->db->insertNew('keywords', ['keyword' => $k, 'target' => '', 'created_at' => $m->now(), 'created_by' => mb_substr((string)$user['username'], 0, 80)])) $n++;
    return ['notice' => "$n parole chiave aggiunte" . ($n < count($list) ? ' (' . (count($list) - $n) . ' già seguite)' : '') . '.', 'query' => 'tab=parole'];
}

function tpsSeoKwRemove(TpsSeoManager $m, array $post): array
{
    $n = $m->db->exec('DELETE FROM ' . $m->db->t('keywords') . ' WHERE id=?', [(int)($post['id'] ?? 0)]);
    return ['notice' => $n ? 'Parola chiave tolta.' : 'Parola chiave non trovata.', 'query' => 'tab=parole'];
}

// ====================================================================== PANNELLO TECNICO

function tpsSeoTechForm(string $action, string $inner, string $button, bool $reauth): string
{
    $auth = $reauth ? '<label>Password attuale <input type="password" name="current_password" autocomplete="current-password" required></label><label>Codice Authenticator attuale <input type="text" name="otp" inputmode="numeric" autocomplete="one-time-code" required></label>' : '';
    return '<form method="post" class="seo-form"><input type="hidden" name="csrf" value="' . TpsSeoUi::e($_SESSION['csrf'] ?? '') . '">' . $inner . $auth . '<button name="action" value="' . TpsSeoUi::e($action) . '">' . TpsSeoUi::e($button) . '</button></form>';
}

/** Riquadro a scomparsa di una fonte dati: nome, stato del collegamento, impostazioni e comandi. */
function tpsSeoProvider(string $id, string $name, string $tone, string $state, string $note, string $body, bool $open, ?array $last): string
{
    $icon = ['ok' => '✓', 'warn' => '!', 'err' => '✕', 'off' => '–'][$tone] ?? '–';
    $h = '<details class="seo-prov seo-prov-' . $tone . '" id="fonte-' . TpsSeoUi::e($id) . '"' . ($open ? ' open' : '') . '><summary>'
        . '<span class="seo-prov-name">' . TpsSeoUi::e($name) . '</span>'
        . '<span class="seo-pill seo-pill-' . $tone . '"><span aria-hidden="true">' . $icon . '</span> Stato: ' . TpsSeoUi::e($state) . '</span>'
        . ($note !== '' ? '<span class="seo-prov-note">' . $note . '</span>' : '')
        . '</summary><div class="seo-prov-body">';
    if ($last) $h .= '<p class="seo-last seo-last-' . ($last['ok'] ? 'ok' : 'err') . '" role="status"><strong>Ultimo tentativo</strong> (' . TpsSeoUi::e(substr((string)$last['at'], 11, 5)) . ' UTC): ' . TpsSeoUi::e((string)$last['msg']) . '</p>';
    return $h . $body . '</div></details>';
}

/** Riquadro "Google Analytics 4": lettura dei dati (OAuth o account di servizio) e, separata, misurazione sul sito. */
function tpsSeoGa4Provider(TpsSeoManager $m, TpsSeoReport $r, array $s, callable $runs, ?array $last, bool $recent): string
{
    $e = TpsSeoUi::e(...);
    $on = $m->ga4() !== null;
    $method = $m->ga4Method();
    $st = $m->readJson('ga4-state.json');
    $pending = $_SESSION['ga4_oauth_pending'] ?? null;
    $waiting = is_array($pending) && ($pending['expires'] ?? 0) >= time();
    $prop = '<label>ID proprietà GA4 (solo numeri) <input name="ga4_property" inputmode="numeric" maxlength="30" required placeholder="123456789" value="' . $e($s['ga4_property']) . '"></label>';
    $reuse = static fn(bool $has, string $what): string => $has ? '<p class="seo-steps">Lascia vuoto per riusare ' . $what . ' di Search Console.</p>' : '';
    $hasClient = $m->gscCredential('oauth') !== null; $hasService = $m->gscCredential('service') !== null;
    $body = '<p class="seo-steps">Sessioni, utenti, canali, pagine di ingresso, eventi e contatti della tua proprietà GA4, in sola lettura. Si scaricano ogni notte e si vedono in Analytics → Google Analytics e nella rotta <code>ga4-summary</code> dell\'API.</p>';
    if ($on) $body .= '<ul class="seo-steps"><li>Collegamento: ' . ($method === 'oauth' ? 'OAuth 2.0' : 'account di servizio <code>' . $e((string)$method) . '</code>') . ', sola lettura</li>'
        . '<li>Ultimo aggiornamento: ' . (isset($st['synced_at']) ? $e(substr((string)$st['synced_at'], 0, 16)) . ' UTC' : 'mai') . '</li>'
        . (isset($st['quota']['tokensPerDay']) ? '<li>Quota Google rimasta oggi: ' . TpsSeoUi::n((int)$st['quota']['tokensPerDay']) . ' (una raccolta al giorno ne usa poche decine)</li>' : '') . '</ul>'
        . $runs(['ga4' => 'Scarica Google Analytics']);
    $body .= '<details class="seo-howto"' . (!$on || $waiting ? ' open' : '') . '><summary>' . ($on ? 'Cambia proprietà o collegamento' : 'Come collegarlo') . '</summary>'
        . '<ol class="seo-steps"><li>Google Cloud Console, stesso progetto usato per Search Console → <em>API e servizi</em> → abilita <strong>Google Analytics Data API</strong>.</li>'
        . '<li>GA4 → <em>Amministrazione → Dettagli proprietà</em>: copia l\'<strong>ID proprietà</strong> (solo numeri, non quello che inizia con G-).</li>'
        . '<li>Scegli uno dei due modi qui sotto. Le credenziali restano cifrate nella cartella privata del server: non inviarle in chat.</li></ol>'
        . '<h3 class="seo-subhead">Con il tuo account Google (OAuth 2.0)</h3><p class="seo-steps">L\'account deve poter leggere la proprietà GA4. URI di ritorno del client: <code>' . $e($m->oauthRedirect()) . '</code>.</p>' . $reuse($hasClient, 'il client OAuth')
        . tpsSeoTechForm('seo_ga4_oauth_start', $prop . '<label>JSON client OAuth Web <textarea name="oauth_json" rows="4" maxlength="16000"' . ($hasClient ? '' : ' required') . ' autocomplete="off" spellcheck="false"></textarea></label>', 'Prepara collegamento Google', true)
        . ($waiting ? '<p><a rel="noreferrer" href="' . $e($pending['url']) . '">Autorizza Google Analytics (scade dopo 10 minuti)</a></p>' : '')
        . '<h3 class="seo-subhead">Con un account di servizio</h3><p class="seo-steps">In GA4 → <em>Amministrazione → Gestione accessi alla proprietà</em> aggiungi l\'email dell\'account di servizio con ruolo <strong>Visualizzatore</strong>.</p>' . $reuse($hasService, 'l\'account di servizio')
        . tpsSeoTechForm('seo_ga4_key', $prop . '<label>Chiave JSON <textarea name="key" rows="4" maxlength="16000"' . ($hasService ? '' : ' required') . ' autocomplete="off" spellcheck="false"></textarea></label>', 'Verifica e collega', true) . '</details>';
    if ($method !== null) $body .= '<details class="seo-howto"><summary>Scollega</summary><p>I dati già scaricati restano. Per revocare anche il consenso remoto usa le impostazioni del tuo account Google.</p>' . tpsSeoTechForm('seo_ga4_remove', '', 'Scollega Google Analytics 4', true) . '</details>';
    $tag = $s['ga4_tag_on'] && $s['ga4_tag_id'] !== '';
    $body .= '<details class="seo-howto"' . ($on && !$tag ? ' open' : '') . '><summary>Misurazione sul sito: ' . ($tag ? 'attiva (' . $e($s['ga4_tag_id']) . ')' : 'spenta') . '</summary>'
        . '<p class="seo-steps">Fa comparire la richiesta di consenso e, solo dopo "Accetta", carica Google Analytics (Basic Consent Mode: prima della scelta non parte nulla verso Google). Funziona solo in produzione; la modifica arriva ai visitatori entro 10 minuti.</p>'
        . '<p class="seo-steps">Contatti misurati: ' . implode(', ', array_map(fn($k, $l) => $e($l) . ' (<code>' . $e($k) . '</code>)', array_keys(TpsSeoReport::GA4_LEADS), TpsSeoReport::GA4_LEADS)) . '. In GA4 → <em>Amministrazione → Eventi</em> segnali come eventi chiave.</p>'
        . '<p class="seo-steps">Se Google Analytics è già installato sul sito in altro modo, toglilo prima: le visite verrebbero contate due volte.</p>'
        . tpsSeoTechForm('seo_ga4_tag', '<label>ID misurazione <input name="ga4_tag_id" maxlength="20" placeholder="G-XXXXXXXXXX" value="' . $e($s['ga4_tag_id']) . '"></label>'
            . '<label>Stato <select name="state"><option value="on"' . ($tag ? ' selected' : '') . '>Attiva</option><option value="off"' . ($tag ? '' : ' selected') . '>Spenta</option></select></label>'
            . '<label><input type="checkbox" name="privacy" value="yes"> L\'informativa privacy pubblicata descrive Google Analytics 4 (obbligatorio per attivare)</label>', 'Salva misurazione', true) . '</details>';
    $lastDay = $r->ga4LastDay();
    return tpsSeoProvider('ga4', 'Google Analytics 4', $on ? 'ok' : 'warn', $on ? 'collegato' : 'non collegato',
        ($on ? 'proprietà ' . $e($s['ga4_property']) . ' · dati fino al ' . $e($lastDay ?? '—') : 'sessioni, canali e contatti') . ' · misurazione sul sito ' . ($tag ? 'attiva' : 'spenta'),
        $body, $waiting || $recent, $last);
}

/** Carica TpsAnalyticsApi dal Core: in produzione backend/analytics-api-core.php, nel repository backend/ alla radice. */
function tpsSeoAnalyticsApiCore(): bool
{
    if (class_exists('TpsAnalyticsApi', false)) return true;
    foreach ([dirname(__DIR__, 3) . '/analytics-api-core.php', dirname(__DIR__, 4) . '/backend/analytics-api-core.php'] as $f) {
        if (is_file($f)) { require_once $f; return class_exists('TpsAnalyticsApi', false); }
    }
    return false;
}

/** Cartella privata dell'ambiente, la stessa letta dall'endpoint backend/analytics-api.php. */
function tpsSeoAnalyticsPrivateDir(TpsSeoManager $m): string
{
    if (defined('WEB_CORE_ENVIRONMENT') && function_exists('webCorePrivateDir')) {
        try { return webCorePrivateDir(WEB_CORE_ENVIRONMENT); } catch (Throwable) {}
    }
    // dataDir = <privata>/plugin-data/tps-seo-manager
    return dirname($m->dataDir, 2);
}

/** @return list<array{id:string,sha256:string,created_at:string}>|null null se il Core API non è disponibile */
function tpsSeoAnalyticsKeys(TpsSeoManager $m): ?array
{
    if (!tpsSeoAnalyticsApiCore()) return null;
    return TpsAnalyticsApi::loadKeys(tpsSeoAnalyticsPrivateDir($m));
}

/**
 * Chiave appena generata, in chiaro solo in sessione server-side per 10 minuti.
 * Non sta nel notice generico del Core (in cima alla pagina, consumato al primo
 * render: fuori vista dal form in fondo e perso al refresh): viene renderizzata
 * dentro il riquadro finché Antonio non la chiude o scade il TTL. Mai in URL,
 * log, last-actions.json o audit; al logout la sessione viene distrutta.
 */
function tpsSeoAnalyticsKeyOnce(): ?string
{
    $slot = $_SESSION['seo_analytics_key_once'] ?? null;
    if (!is_array($slot) || !is_string($slot['key'] ?? null)) return null;
    if ((int)($slot['expires'] ?? 0) < time()) {
        unset($_SESSION['seo_analytics_key_once']);
        return null;
    }
    return $slot['key'];
}


function tpsSeoTechnical(TpsSeoManager $m): string
{
    $r = new TpsSeoReport($m->db);
    $s = $m->settings();
    $log = $m->logPath();
    $state = $m->readJson('log-state.json');
    $key = $m->gscKey();
    $oauthResult = '';
    if (isset($_GET['gsc_oauth_state'])) {
        // Il ritorno da Google è unico: lo "state" dice se si stava collegando Search Console o Analytics 4.
        $returnedState = $_GET['gsc_oauth_state'];
        $code = is_string($_GET['gsc_oauth_code'] ?? null) ? $_GET['gsc_oauth_code'] : '';
        $oauthResult = 'Sessione OAuth non valida o scaduta. Ripeti il collegamento.';
        foreach (['gsc_oauth_pending', 'ga4_oauth_pending'] as $slot) {
            $pending = $_SESSION[$slot] ?? null;
            if (!is_array($pending) || !is_string($returnedState) || !hash_equals($pending['state'], $returnedState)) continue;
            unset($_SESSION[$slot]);
            try {
                $oauthResult = $slot === 'gsc_oauth_pending'
                    ? 'Search Console collegato via OAuth (' . $m->gscOAuthFinish($pending, $returnedState, $code) . '). Scarica i dati per verificare la sincronizzazione.'
                    : 'Google Analytics 4 collegato via OAuth alla proprietà ' . $m->ga4OAuthFinish($pending, $returnedState, $code) . ' (sola lettura). Premi "Scarica Google Analytics" per i primi dati.';
            } catch (Throwable $e) { $oauthResult = 'Collegamento non riuscito: ' . $e->getMessage(); }
            break;
        }
    }
    $oauth = $m->gscOAuth();
    $pending = $_SESSION['gsc_oauth_pending'] ?? null;
    $connected = $oauth !== null || $key !== null;
    $lastAll = $m->readJson('last-actions.json');
    $last = static function (string $id) use ($lastAll): ?array {
        $x = $lastAll[$id] ?? null;
        return is_array($x) && isset($x['at']) && strtotime((string)$x['at'] . ' UTC') > time() - 86400 ? $x : null;
    };
    $recent = static fn(?array $x): bool => $x !== null && strtotime((string)$x['at'] . ' UTC') > time() - 900;
    $runs = static fn(array $jobs): string => '<div class="seo-buttons">' . implode('', array_map(fn($j, $l) => tpsSeoTechForm('seo_run', '<input type="hidden" name="job" value="' . $j . '">', $l, false), array_keys($jobs), $jobs)) . '</div>';
    $set = static fn(string $prov, string $fields): string => tpsSeoTechForm('seo_settings', '<input type="hidden" name="prov" value="' . $prov . '">' . $fields, 'Salva impostazioni', false);
    $in = static fn(string $label, string $name, string $value, string $extra = ''): string => '<label>' . $label . ' <input name="' . $name . '" value="' . TpsSeoUi::e($value) . '"' . $extra . '></label>';
    $keyForm = static fn(string $name, string $label, bool $has, string $btn): string => tpsSeoTechForm('seo_secret', '<input type="hidden" name="name" value="' . $name . '"><label>' . $label . ' <input name="value" maxlength="200" required autocomplete="off" spellcheck="false"></label>', $has ? 'Sostituisci la chiave' : $btn, true);
    $remove = static fn(string $name, string $label): string => tpsSeoTechForm('seo_secret_remove', '<input type="hidden" name="name" value="' . $name . '">', $label, true);

    $h = TpsSeoUi::css() . '<div class="seo"><h2>SEO Manager</h2><p>Raccoglie i dati per le sezioni <strong>Analytics</strong> e <strong>SEO</strong> del pannello operativo. Apri una fonte per vederne le impostazioni. Lavori automatici: log del server ogni ora, tutte le altre fonti ogni notte (PageSpeed una volta a settimana).</p><div class="seo-provs">';

    // API di lettura per gli agenti (Muse, Claude): chiave Bearer gestita qui, senza terminale.
    $apiKeys = tpsSeoAnalyticsKeys($m);
    if ($apiKeys === null) {
        $h .= tpsSeoProvider('analytics-api', 'API di lettura per gli agenti (Muse, Claude)', 'err', 'non disponibile',
            'endpoint backend/analytics-api.php non trovato',
            '<p class="seo-steps">Il file del Core <code>backend/analytics-api-core.php</code> non è raggiungibile da questo pannello: pubblica di nuovo il sito o verifica l\'installazione.</p>',
            true, null);
    } else {
        $apiBody = '<p class="seo-steps">Endpoint in sola lettura <code>/backend/analytics-api.php</code> sui dati Analytics/SEO già raccolti, per gli agenti AI (Muse, Claude). '
            . 'La chiave si genera qui: compare in questo riquadro e va copiata subito nel flusso sicuro dell\'agente (connettore Muse o segreto dell\'ambiente di Claude), mai in chat, email o repository. '
            . 'Resta visibile per 10 minuti o finché non la chiudi; sul server resta solo l\'hash. Generarne una nuova ruota la chiave: la precedente resta valida come seconda chiave finché non revochi o ruoti di nuovo.</p>';
        $onceKey = tpsSeoAnalyticsKeyOnce();
        if ($onceKey !== null) {
            // Campo a tutta larghezza con la chiave intera visibile (a capo, senza
            // scorrimento orizzontale) e copia con fallback. Stili e script stanno
            // negli asset del plugin (assets/seo.css, assets/seo-key.js): la CSP
            // del pannello (style-src/script-src 'self') blocca inline, ed e' per
            // questo che campo e pulsante copia non funzionavano (20/12/2026).
            $keyJs = dirname(__DIR__) . '/assets/seo-key.js';
            $keyJsV = is_file($keyJs) ? substr(hash_file('sha256', $keyJs), 0, 10) : '0';
            $apiBody .= '<div class="seo-key-once" role="alert"><p><strong>Chiave API da copiare ora</strong> — incollala nel flusso sicuro dell\'agente (connettore Muse o segreto dell\'ambiente di Claude), poi chiudi questo avviso. '
                . 'Se ricarichi la pagina resta visibile per 10 minuti dalla generazione.</p>'
                . '<label class="seo-key-label">Chiave API'
                . '<textarea class="seo-key-value" readonly rows="3" spellcheck="false" autocomplete="off">'
                . TpsSeoUi::e($onceKey) . '</textarea></label>'
                . '<p class="seo-key-actions">'
                . '<button type="button" class="seo-key-copy">Copia la chiave</button>'
                . '<span class="seo-key-copy-status" role="status" aria-live="polite"></span></p>'
                . '<script defer src="./?plugin_asset=tps-seo-manager/seo-key.js&amp;v=' . $keyJsV . '"></script>'
                . tpsSeoTechForm('seo_analytics_key_dismiss', '', 'Ho copiato la chiave, chiudi', false)
                . '</div>';
        }
        if ($apiKeys !== []) {
            $apiBody .= '<ul class="seo-steps">' . implode('', array_map(
                fn($k, $i) => '<li>Chiave ' . ($i === 0 ? 'corrente' : 'precedente') . ' · ID chiave (non è la chiave) <code>' . TpsSeoUi::e($k['id']) . '</code> · creata ' . TpsSeoUi::e($k['created_at']) . '</li>',
                $apiKeys, array_keys($apiKeys))) . '</ul>';
        }
        $apiBody .= tpsSeoTechForm('seo_analytics_key_generate', '', $apiKeys === [] ? 'Genera la chiave API' : 'Ruota la chiave API', true);
        if ($apiKeys !== []) {
            $apiBody .= tpsSeoTechForm('seo_analytics_key_revoke',
                '<label><input type="checkbox" name="confirm" value="yes" required> Confermo: revoca tutte le chiavi, gli agenti non potranno più leggere i dati finché non ne genero una nuova</label>',
                'Revoca le chiavi API', true);
        }
        $h .= tpsSeoProvider('analytics-api', 'API di lettura per gli agenti (Muse, Claude)', $apiKeys === [] ? 'warn' : 'ok',
            $apiKeys === [] ? 'chiave non generata' : count($apiKeys) . ' chiave/i attiva/e',
            $apiKeys === [] ? 'genera la chiave per collegare gli agenti ai dati' : 'ID chiave corrente (non è la chiave) ' . TpsSeoUi::e($apiKeys[0]['id']) . ' · creata ' . TpsSeoUi::e($apiKeys[0]['created_at']),
            $apiBody, $apiKeys === [] || tpsSeoAnalyticsKeyOnce() !== null, null);
    }

    // Audit giornaliero (0.6.0)
    $aud = $m->readJson('audit-state.json');
    $audLast = $m->db->rows('SELECT started_at, ok, message FROM ' . $m->db->t('runs') . " WHERE job='audit' ORDER BY id DESC LIMIT 1")[0] ?? null;
    $h .= tpsSeoProvider('audit', 'Audit giornaliero via email', $audLast && !(int)$audLast['ok'] ? 'err' : ($aud ? 'ok' : 'off'), $aud ? 'ultimo audit: ' . TpsSeoUi::date((string)$aud['day']) : 'non ancora inviato',
        'all\'Amministratore tecnico, ogni giorno dalle 01:00 (ora italiana)',
        '<p class="seo-steps">Ogni giorno, al primo passaggio del cron dopo le 01:00 ora italiana, l\'Amministratore tecnico riceve un\'email con i dati del giorno precedente: visite, accessi totali dal log, bot, pagine non trovate, Search Console, Bing, salute del sito, velocità ed eventuali errori dei lavori. Si usa l\'SMTP del Core; se l\'invio fallisce si riprova all\'ora successiva.</p>'
        . ($audLast ? '<p class="seo-muted">Ultimo tentativo: ' . TpsSeoUi::e(substr((string)$audLast['started_at'], 0, 16)) . ' UTC · ' . TpsSeoUi::e(mb_substr((string)$audLast['message'], 0, 200)) . '</p>' : '')
        . tpsSeoTechForm('seo_audit_send', '', 'Invia adesso l\'audit di ieri', false), false, null);

    // Log del server
    $logOk = $log !== null && is_readable($log);
    $h .= tpsSeoProvider('log', 'Log del server (Analytics)', $logOk ? 'ok' : 'err', $logOk ? 'collegato' : 'non trovato',
        $logOk ? TpsSeoUi::e(basename($log)) . (isset($state['read_at']) ? ' · ultima lettura ' . TpsSeoUi::e(substr((string)$state['read_at'], 0, 16)) . ' UTC' : '') : 'nessun log in ~/access-logs',
        '<p class="seo-steps">Il traffico si legge dal log di Apache del sito: nessun cookie, nessuna chiave. Le visite di chi entra nel pannello sono escluse.</p>'
        . $runs(['log' => 'Leggi il log adesso'])
        . $set('log', $in('Host del sito', 'host', $s['host'], ' maxlength="190"')
            . '<label>Percorso del log (vuoto = automatico) <input name="log_path" value="' . TpsSeoUi::e($m->readJson('settings.json')['log_path'] ?? '') . '" maxlength="400" placeholder="' . TpsSeoUi::e($log ?? '/home/utente/access-logs/dominio-ssl_log') . '"></label>'
            . $in('Fuso orario dei giorni', 'timezone', $s['timezone'], ' maxlength="60"')),
        !$logOk || $recent($last('log')), $last('log'));

    // Google Search Console — OAuth e account di servizio
    if ($oauthResult !== '') $h .= '<section class="panel"><p>' . TpsSeoUi::e($oauthResult) . '</p><a href="?section=p-tps-seo-manager-seo-manager">Torna al SEO Manager</a></section>';
    $h .= tpsSeoProvider('gsc', 'Google Search Console', $connected ? 'ok' : 'warn', $connected ? 'collegato' : 'non collegato',
        $connected ? 'proprietà ' . TpsSeoUi::e($s['property']) . ' · dati fino al ' . TpsSeoUi::e($r->gscLastDay() ?? '—') : 'ricerche, posizioni e indicizzazione su Google',
        ($oauth ? '<p class="seo-steps">OAuth 2.0 attivo — sola lettura.</p>' : ($key ? '<p class="seo-steps">Account di servizio <code>' . TpsSeoUi::e($key['client_email']) . '</code>.</p>' : ''))
        . ($connected ? $runs(['gsc' => 'Scarica Search Console', 'inspect' => 'Controlla 8 pagine su Google']) : '')
        . '<details class="seo-howto"' . (!$connected || is_array($pending) ? ' open' : '') . '><summary>OAuth 2.0 — account Google già autorizzato</summary>'
        . '<p>Alternativa all\'account di servizio. Autorizzazione Google in sola lettura; il consenso può coprire altre proprietà dell\'utente, ma TPS usa soltanto <code>' . TpsSeoUi::e($s['property']) . '</code>.</p>'
        . '<p>Nel progetto Google Cloud crea un client OAuth di tipo applicazione web, abilita Search Console API, registra questo URI esatto:</p><p><code>' . TpsSeoUi::e($m->oauthRedirect()) . '</code></p>'
        . '<p>Configura il consenso per accesso offline duraturo (non lasciare l\'app in modalità di test). Incolla il JSON del client Web; non inviarlo in chat.</p>'
        . tpsSeoTechForm('seo_gsc_oauth_start', '<label>JSON client OAuth Web <textarea name="oauth_json" rows="5" maxlength="16000" required autocomplete="off" spellcheck="false"></textarea></label>', 'Prepara collegamento Google', true)
        . (is_array($pending) && ($pending['expires'] ?? 0) >= time() ? '<p><a rel="noreferrer" href="' . TpsSeoUi::e($pending['url']) . '">Autorizza con Google (scade dopo 10 minuti)</a></p>' : '')
        . ($oauth ? tpsSeoTechForm('seo_gsc_oauth_remove', '', 'Scollega OAuth dal sito', true) . '<p>Per revocare anche il consenso remoto usa le impostazioni del tuo account Google.</p>' : '') . '</details>'
        . '<details class="seo-howto"' . ($key ? '' : ' open') . '><summary>' . ($key ? 'Sostituisci la chiave' : 'Come collegarlo') . '</summary>'
        . '<ol class="seo-steps"><li>Google Cloud Console → crea (o scegli) un progetto → <em>API e servizi</em> → abilita <strong>Google Search Console API</strong>.</li>'
        . '<li><em>IAM e amministrazione → Account di servizio</em> → crea un account (es. <code>' . TpsSeoUi::e(preg_replace('/[^a-z0-9]+/', '-', strtolower(tpsSeoSiteName()))) . '-seo</code>), nessun ruolo → <em>Chiavi → Aggiungi chiave → JSON</em>: si scarica un file.</li>'
        . '<li>Search Console → proprietà <code>' . TpsSeoUi::e($s['property']) . '</code> → <em>Impostazioni → Utenti e autorizzazioni → Aggiungi utente</em>: l\'email dell\'account di servizio con permesso <strong>Limitato</strong>.</li>'
        . '<li>Incolla qui sotto il contenuto del file JSON. Viene cifrato e conservato nella cartella privata, fuori dal sito.</li></ol>'
        . tpsSeoTechForm('seo_gsc_key', '<label>Chiave JSON dell\'account di servizio <textarea name="key" rows="6" maxlength="20000" required spellcheck="false" autocomplete="off"></textarea></label><label>Proprietà <input name="property" value="' . TpsSeoUi::e($s['property']) . '" maxlength="200"></label>', 'Verifica e collega', true)
        . '</details>'
        . $set('gsc', '<label>Pagine da controllare in Search Console al giorno <input type="number" name="inspect_per_day" min="0" max="500" value="' . (int)$s['inspect_per_day'] . '"></label>')
        . ($key ? tpsSeoTechForm('seo_gsc_remove', '', 'Scollega Search Console', true) : ''),
        !$connected || is_array($pending) || $oauthResult !== '' || $recent($last('gsc')), $last('gsc'));

    $h .= tpsSeoGa4Provider($m, $r, $s, $runs, $last('ga4'), $recent($last('ga4')));

    // Bing
    $bing = $m->secret('bing') !== null;
    $lb = $last('bing');
    $h .= tpsSeoProvider('bing', 'Bing Webmaster Tools', $bing ? 'ok' : ($lb && !$lb['ok'] ? 'err' : 'warn'), $bing ? 'collegato' : ($lb && !$lb['ok'] ? 'errore nel collegamento' : 'non collegato'),
        $bing ? 'sito ' . TpsSeoUi::e($s['bing_site']) . ($r->hasBing() ? '' : ' · in attesa dei primi dati') : 'Bing, ChatGPT Search e Copilot',
        ($bing ? $runs(['bing' => 'Scarica Bing']) : '')
        . '<details class="seo-howto"' . ($bing ? '' : ' open') . '><summary>' . ($bing ? 'Sostituisci la chiave' : 'Come collegarlo') . '</summary>'
        . '<ol class="seo-steps"><li>bing.com/webmasters → accedi (anche con Google) → <em>Importa da Google Search Console</em>: nessuna verifica da fare.</li><li>Ingranaggio in alto a destra → <em>API access</em> → <em>API Key</em> (o <em>Generate</em>), copia la chiave e incollala qui.</li></ol>'
        . $keyForm('bing', 'Chiave API di Bing Webmaster', $bing, 'Verifica e collega Bing') . '</details>'
        . $set('bing', $in('Sito su Bing (come compare in Bing Webmaster)', 'bing_site', $s['bing_site'], ' maxlength="200"'))
        . ($bing ? $remove('bing', 'Scollega Bing') : ''),
        !$bing || $recent($lb), $lb);

    // PageSpeed
    $psi = $m->secret('psi') !== null;
    $lp = $last('psi');
    $pl = $r->psiLatest();
    $h .= tpsSeoProvider('psi', 'PageSpeed Insights', $psi ? 'ok' : ($lp && !$lp['ok'] ? 'err' : 'warn'), $psi ? 'collegato' : ($lp && !$lp['ok'] ? 'errore nel collegamento' : 'non collegato'),
        $psi ? (int)$s['psi_pages'] . ' pagine a settimana' . ($pl ? ' · ultima misura ' . TpsSeoUi::e(substr((string)max(array_column($pl, 'run_at')), 0, 10)) : '') : 'velocità e Core Web Vitals da mobile',
        ($psi ? $runs(['psi' => 'Misura velocità della home']) : '')
        . '<details class="seo-howto"' . ($psi ? '' : ' open') . '><summary>' . ($psi ? 'Sostituisci la chiave' : 'Come collegarlo') . '</summary>'
        . '<ol class="seo-steps"><li>Google Cloud Console (stesso progetto di Search Console) → abilita <strong>PageSpeed Insights API</strong>.</li><li><em>Credenziali → Crea credenziali → Chiave API</em>, limitata alla sola PageSpeed Insights API; <em>Mostra chiave</em>, copiala e incollala qui.</li></ol>'
        . $keyForm('psi', 'Chiave API di PageSpeed Insights', $psi, 'Verifica e collega PageSpeed') . '</details>'
        . $set('psi', '<label>Pagine misurate ogni settimana <input type="number" name="psi_pages" min="1" max="20" value="' . (int)$s['psi_pages'] . '"></label>')
        . ($psi ? $remove('psi', 'Scollega PageSpeed') : ''),
        !$psi || $recent($lp), $lp);

    // IndexNow
    $inOk = $s['indexnow_key'] !== '' && TpsSeoIndexNow::keyFileOk($s['docroot'], $s['indexnow_key']);
    $h .= tpsSeoProvider('indexnow', 'IndexNow', $inOk ? 'ok' : 'warn', $inOk ? 'attivo' : ($s['indexnow_key'] === '' ? 'chiave non impostata' : 'file della chiave mancante'),
        $inOk ? 'segnala ogni notte le pagine cambiate a Bing, Yandex, Seznam e Naver' : 'serve il file &lt;chiave&gt;.txt nella radice del sito',
        '<p class="seo-steps">Chiave pubblica: un file <code>&lt;chiave&gt;.txt</code> con dentro la chiave, nella radice del sito. Nessuna registrazione.</p>'
        . ($inOk ? $runs(['indexnow' => 'Segnala pagine con IndexNow']) : '')
        . $set('indexnow', $in('Chiave IndexNow', 'indexnow_key', $s['indexnow_key'], ' maxlength="128"')),
        !$inOk || $recent($last('indexnow')), $last('indexnow'));

    // Salute del sito
    $sm = is_file(rtrim($s['docroot'], '/') . '/sitemap.xml');
    $h .= tpsSeoProvider('health', 'Salute del sito', $sm ? 'ok' : 'err', $sm ? 'attivo' : 'sitemap non trovata',
        TpsSeoUi::e($s['docroot']),
        '<p class="seo-steps">Controlla ogni notte le pagine della sitemap: titoli, descrizioni, canonical, hreflang, immagini, collegamenti.</p>'
        . $runs(['health' => 'Controlla salute del sito'])
        . $set('health', $in('Cartella del sito', 'docroot', $s['docroot'], ' maxlength="400"') . $in('Lingue del sito (hreflang attesi)', 'langs', $s['langs'], ' maxlength="40"')),
        !$sm || $recent($last('health')), $last('health'));

    $h .= '</div><details class="seo-prov seo-prov-off" open><summary><span class="seo-prov-name">Ultimi lavori</span></summary><div class="seo-prov-body">'
        . TpsSeoUi::table(['Quando (UTC)', 'Lavoro', 'Esito', 'Dettaglio'], array_map(fn($x) => [TpsSeoUi::e(substr((string)$x['started_at'], 0, 16)), TpsSeoUi::e($x['job']), (int)$x['ok'] ? '<span class="seo-ok">✓ OK</span>' : '<span class="seo-err">✕ Errore</span>', TpsSeoUi::e($x['message'])], $r->runs(20)), 'Nessun lavoro eseguito.')
        . '</div></details>';
    return $h . '</div>';
}

/** Esegue l'azione e ne ricorda l'esito nel riquadro della fonte (visibile anche dopo il ricaricamento della pagina). */
function tpsSeoTechAction(TpsSeoManager $m, string $action, array $post): string
{
    $jobProv = ['log' => 'log', 'gsc' => 'gsc', 'inspect' => 'gsc', 'health' => 'health', 'bing' => 'bing', 'indexnow' => 'indexnow', 'psi' => 'psi', 'ga4' => 'ga4'];
    $prov = match ($action) {
        'seo_run' => $jobProv[(string)($post['job'] ?? '')] ?? null,
        'seo_secret', 'seo_secret_remove' => in_array($post['name'] ?? '', ['bing', 'psi'], true) ? (string)$post['name'] : null,
        'seo_gsc_key', 'seo_gsc_remove', 'seo_gsc_oauth_start', 'seo_gsc_oauth_remove' => 'gsc',
        'seo_ga4_oauth_start', 'seo_ga4_key', 'seo_ga4_remove', 'seo_ga4_tag' => 'ga4',
        'seo_settings' => isset($jobProv[(string)($post['prov'] ?? '')]) ? (string)$post['prov'] : null,
        default => null,
    };
    $msg = tpsSeoTechDo($m, $action, $post);
    if ($prov !== null) {
        $ok = !preg_match('/^(Non riuscit|Collegamento non riuscito|Chiave non valida|Non salvate|Chiave Bing valida, ma|Chiave valida, ma|Nome non valido|Azione sconosciuta)/u', $msg);
        try { $m->writeJson('last-actions.json', [$prov => ['at' => gmdate('Y-m-d H:i:s'), 'ok' => $ok, 'msg' => mb_substr($msg, 0, 400)]] + $m->readJson('last-actions.json')); } catch (Throwable) {}
    }
    return $msg;
}

function tpsSeoTechDo(TpsSeoManager $m, string $action, array $post): string
{
    switch ($action) {
        case 'seo_run':
            $job = (string)($post['job'] ?? '');
            if (!in_array($job, ['log', 'gsc', 'inspect', 'health', 'bing', 'indexnow', 'psi', 'ga4'], true)) return 'Lavoro non valido.';
            @set_time_limit(60);
            try { return 'Fatto. ' . $m->job($job, microtime(true) + TpsSeoManager::MANUAL_SECONDS); } catch (Throwable $e) { return 'Non riuscito: ' . mb_substr($e->getMessage(), 0, 300); }
        case 'seo_ga4_oauth_start':
            try {
                $_SESSION['ga4_oauth_pending'] = $m->ga4OAuthStart((string)($post['ga4_property'] ?? ''), (string)($post['oauth_json'] ?? ''));
                return 'Preparato. Apri il riquadro Google Analytics 4 e seleziona Autorizza Google Analytics entro 10 minuti.';
            } catch (Throwable $e) { return 'Collegamento non riuscito: ' . mb_substr($e->getMessage(), 0, 300); }
        case 'seo_ga4_key':
            try { return 'Google Analytics 4 collegato alla proprietà ' . $m->ga4ServiceAccount((string)($post['ga4_property'] ?? ''), (string)($post['key'] ?? '')) . '. I dati arrivano con "Scarica Google Analytics" o di notte.'; }
            catch (Throwable $e) { return 'Collegamento non riuscito: ' . mb_substr($e->getMessage(), 0, 300); }
        case 'seo_ga4_remove':
            unset($_SESSION['ga4_oauth_pending']);
            $m->ga4Disconnect();
            return 'Google Analytics 4 scollegato. I dati già scaricati restano; la misurazione sul sito si spegne a parte.';
        case 'seo_ga4_tag':
            $on = ($post['state'] ?? '') === 'on';
            if ($on && ($post['privacy'] ?? '') !== 'yes') return 'Non salvate: conferma che l\'informativa privacy pubblicata descrive Google Analytics 4.';
            try {
                $id = TpsSeoGa4::tagId((string)($post['ga4_tag_id'] ?? ''));
                if ($on && $id === '') return 'Non salvate: scrivi l\'ID misurazione (G-…).';
                $m->saveSettings(['ga4_tag_id' => $id, 'ga4_tag_on' => $on]);
                $m->db->logRun('ga4', true, $on ? 'Misurazione GA4 sul sito attivata (' . $id . ')' : 'Misurazione GA4 sul sito spenta', $m->now());
                return $on ? 'Misurazione attivata: entro 10 minuti il sito chiede il consenso e misura solo chi accetta.' : 'Misurazione spenta: entro 10 minuti il sito non carica più Google Analytics.';
            } catch (Throwable $e) { return 'Non salvate: ' . $e->getMessage(); }
        case 'seo_gsc_oauth_start':
            try {
                $_SESSION['gsc_oauth_pending'] = $m->gscOAuthStart((string)($post['oauth_json'] ?? ''));
                return 'Preparato. Riapri SEO Manager e seleziona Autorizza con Google entro 10 minuti.';
            } catch (Throwable $e) { return 'Collegamento non riuscito: ' . $e->getMessage(); }
        case 'seo_gsc_oauth_remove':
            unset($_SESSION['gsc_oauth_pending']);
            $m->removeSecret('gsc_oauth');
            $m->removeSecret('gsc_oauth_pending');
            return 'OAuth scollegato dal sito. I dati già scaricati restano.';
        case 'seo_gsc_key':
            try {
                if (trim((string)($post['property'] ?? '')) !== '') $m->saveSettings(['property' => (string)$post['property']]);
                $k = TpsSeoGsc::parseKey((string)($post['key'] ?? ''));
                $prop = $m->settings()['property'];
                $sites = $m->gscWith($k)->sites();
                if (!isset($sites[$prop])) return 'Chiave valida, ma l\'account ' . $k['client_email'] . ' non vede la proprietà ' . $prop . '. Aggiungilo come utente in Search Console e riprova.'
                    . ($sites ? ' Proprietà visibili: ' . implode(', ', array_keys($sites)) . '.' : '');
                $m->saveGscKey((string)$post['key']);
                return 'Search Console collegato (' . $sites[$prop] . '). I dati arrivano con "Scarica Search Console" o di notte.';
            } catch (Throwable $e) { return 'Collegamento non riuscito: ' . mb_substr($e->getMessage(), 0, 300); }
        case 'seo_secret':
            $name = (string)($post['name'] ?? '');
            $value = (string)preg_replace('/[\s\x{00A0}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+/u', '', (string)($post['value'] ?? ''));
            if (!in_array($name, ['bing', 'psi'], true) || !preg_match('/^[A-Za-z0-9_\-]{16,200}$/D', $value)) return 'Chiave non valida: incolla solo la chiave (lettere, cifre, trattini; almeno 16 caratteri).';
            @set_time_limit(60);
            try {
                if ($name === 'bing') {
                    $sites = $m->bingWith($value)->sites();
                    $want = rtrim($m->settings()['bing_site'], '/');
                    if (!in_array($want, array_map(fn($x) => rtrim($x, '/'), $sites), true)) {
                        // Sito importato da Search Console come dominio: su Bing compare senza www (o con www). Si usa quello.
                        $bare = fn(string $u) => preg_replace('#^https?://(www\.)?#', '', rtrim($u, '/'));
                        foreach ($sites as $x) if ($bare($x) === $bare($want)) { $m->saveSettings(['bing_site' => rtrim($x, '/') . '/']); $want = rtrim($x, '/'); break; }
                    }
                    if (!in_array($want, array_map(fn($x) => rtrim($x, '/'), $sites), true)) return 'Chiave Bing valida, ma il sito ' . $want . ' non è nell\'account. Siti: ' . (implode(', ', $sites) ?: 'nessuno') . '.';
                    $m->saveSecret('bing', $value);
                    return 'Bing collegato (sito ' . $want . '/). I dati arrivano con "Scarica Bing" o di notte.';
                }
                $r = $m->psiWith($value)->run($m->base() . '/');
                $m->saveSecret('psi', $value);
                return 'PageSpeed collegato: la home ha ' . ($r['perf'] ?? '—') . '/100 su mobile. Le altre pagine si misurano di notte, una volta a settimana.';
            } catch (Throwable $e) { return 'Collegamento non riuscito: ' . mb_substr($e->getMessage(), 0, 300); }
        case 'seo_secret_remove':
            $name = (string)($post['name'] ?? '');
            if (!in_array($name, ['bing', 'psi'], true)) return 'Nome non valido.';
            $m->removeSecret($name);
            return 'Scollegato.';
        case 'seo_gsc_remove':
            $m->removeGscKey();
            return 'Search Console scollegato. I dati già scaricati restano.';
        case 'seo_analytics_key_generate':
            // La chiave in chiaro va nello slot di sessione dedicato (TTL 10 minuti,
            // renderizzato nel riquadro), NON nel messaggio di ritorno: quello finisce
            // nel notice generico del Core in cima alla pagina, consumato al primo
            // render e fuori vista dal form. Mai in last-actions.json, log, URL o
            // audit. Sul server resta solo l'hash, come da CLI.
            try {
                if (!tpsSeoAnalyticsApiCore()) return 'Non riuscita: endpoint API non disponibile su questo sito.';
                $dir = tpsSeoAnalyticsPrivateDir($m);
                $keys = TpsAnalyticsApi::loadKeys($dir);
                $key = TpsAnalyticsApi::generateKey();
                $new = ['id' => bin2hex(random_bytes(4)), 'sha256' => hash('sha256', $key),
                    'created_at' => (new DateTimeImmutable('now', new DateTimeZone('Europe/Rome')))->format(DATE_ATOM)];
                TpsAnalyticsApi::saveKeys($dir, array_slice([$new, ...$keys], 0, 2));
                $_SESSION['seo_analytics_key_once'] = ['key' => $key, 'expires' => time() + 600];
                return 'Chiave API generata: la trovi nel riquadro «API di lettura per gli agenti (Muse, Claude)», campo «Chiave API da copiare ora». Copiala nel flusso sicuro dell\'agente (connettore Muse o segreto dell\'ambiente di Claude) entro 10 minuti; non va incollata in chat, email o repository.'
                    . ($keys !== [] ? ' La chiave precedente resta valida come seconda chiave finché non la revochi o ruoti di nuovo.' : '');
            } catch (Throwable $e) { return 'Non riuscita: ' . mb_substr($e->getMessage(), 0, 300); }
        case 'seo_analytics_key_dismiss':
            unset($_SESSION['seo_analytics_key_once']);
            return 'Avviso chiave chiuso. La chiave resta valida; se non l\'hai copiata, ruotala per generarne una nuova.';
        case 'seo_analytics_key_revoke':
            if (($post['confirm'] ?? '') !== 'yes') return 'Revoca non confermata.';
            try {
                if (!tpsSeoAnalyticsApiCore()) return 'Non riuscita: endpoint API non disponibile su questo sito.';
                $file = TpsAnalyticsApi::keyFile(tpsSeoAnalyticsPrivateDir($m));
                if (is_file($file) && !unlink($file)) return 'Non riuscita: revoca non completata.';
                unset($_SESSION['seo_analytics_key_once']);
                return 'Chiavi API revocate. L\'endpoint risponde 503 not_configured finché non generi una nuova chiave.';
            } catch (Throwable $e) { return 'Non riuscita: ' . mb_substr($e->getMessage(), 0, 300); }
        case 'seo_settings':
            try { $m->saveSettings(array_filter(array_intersect_key($post, TpsSeoManager::DEFAULTS), fn($k) => !str_starts_with($k, 'ga4_'), ARRAY_FILTER_USE_KEY)); /* GA4: solo con password e Authenticator */ return 'Impostazioni salvate.'; }
            catch (Throwable $e) { return 'Non salvate: ' . $e->getMessage(); }
    }
    return 'Azione sconosciuta.';
}
