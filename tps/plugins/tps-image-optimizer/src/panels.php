<?php
declare(strict_types=1);
/**
 * TPS Image Optimizer — sezione "Foto" del pannello tecnico: riquadri a scomparsa con lo stato accanto al nome
 * (come il SEO Manager 0.5.1). Nessuno stile né script in linea (CSP del pannello): foglio di stile del plugin.
 */

function tpsImgE(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function tpsImgBytes(int $b): string
{
    if ($b >= 1048576) return number_format($b / 1048576, 1, ',', '.') . ' MB';
    return number_format($b / 1024, 0, ',', '.') . ' KB';
}

function tpsImgForm(string $action, string $inner, string $button): string
{
    return '<form method="post" class="img-form"><input type="hidden" name="csrf" value="' . tpsImgE((string)($_SESSION['csrf'] ?? '')) . '">' . $inner
        . '<button name="action" value="' . tpsImgE($action) . '">' . tpsImgE($button) . '</button></form>';
}

/** Riquadro a scomparsa: nome, stato, nota, contenuto, "Ultimo tentativo". */
function tpsImgBox(string $id, string $name, string $tone, string $state, string $note, string $body, bool $open, ?array $last = null): string
{
    $icon = ['ok' => '✓', 'warn' => '!', 'err' => '✕', 'off' => '–'][$tone] ?? '–';
    $h = '<details class="img-box img-box-' . $tone . '" id="foto-' . tpsImgE($id) . '"' . ($open ? ' open' : '') . '><summary>'
        . '<span class="img-box-name">' . tpsImgE($name) . '</span>'
        . '<span class="img-pill img-pill-' . $tone . '"><span aria-hidden="true">' . $icon . '</span> Stato: ' . tpsImgE($state) . '</span>'
        . ($note !== '' ? '<span class="img-box-note">' . $note . '</span>' : '') . '</summary><div class="img-box-body">';
    if ($last) $h .= '<p class="img-last img-last-' . ($last['ok'] ? 'ok' : 'err') . '" role="status"><strong>Ultimo tentativo</strong> (' . tpsImgE(substr((string)$last['at'], 0, 16)) . ' UTC): ' . tpsImgE((string)$last['msg']) . '</p>';
    return $h . $body . '</div></details>';
}

function tpsImgTable(array $head, array $rows, string $empty): string
{
    if (!$rows) return '<p class="img-muted">' . tpsImgE($empty) . '</p>';
    $h = '<div class="img-table-wrap"><table class="img-table"><thead><tr>' . implode('', array_map(fn($x) => '<th scope="col">' . tpsImgE($x) . '</th>', $head)) . '</tr></thead><tbody>';
    foreach ($rows as $r) $h .= '<tr>' . implode('', array_map(fn($c) => '<td>' . $c . '</td>', $r)) . '</tr>';
    return $h . '</tbody></table></div>';
}

/** Barra orizzontale in SVG (niente stili in linea): originale contro varianti. */
function tpsImgBar(int $orig, int $opt): string
{
    if ($orig <= 0) return '';
    $w = max(1, (int)round(300 * min(1, $opt / $orig)));
    return '<svg class="img-bar" viewBox="0 0 300 28" width="300" height="28" role="img" aria-label="' . tpsImgE('Peso tipico scaricato: ' . tpsImgBytes($opt) . ' invece di ' . tpsImgBytes($orig)) . '">'
        . '<rect class="img-bar-orig" x="0" y="2" width="300" height="10" rx="3"/><rect class="img-bar-opt" x="0" y="16" width="' . $w . '" height="10" rx="3"/></svg>';
}

function tpsImgPanel(TpsImgOptimizer $o): string
{
    $css = dirname(__DIR__) . '/assets/images.css';
    $h = '<link rel="stylesheet" href="./?plugin_asset=tps-image-optimizer/images.css&amp;v=' . (is_file($css) ? substr(hash_file('sha256', $css), 0, 10) : '0') . '">';
    $s = $o->settings();
    $srv = TpsImgEncoder::server();
    $tot = $o->totals();
    $audit = $o->readJson('audit.json');
    $lastAll = $o->readJson('last-actions.json');
    $last = static fn(string $id): ?array => isset($lastAll[$id]['at']) && strtotime((string)$lastAll[$id]['at'] . ' UTC') > time() - 86400 ? $lastAll[$id] : null;
    $run = static fn(string $job, string $label): string => tpsImgForm('img_run', '<input type="hidden" name="job" value="' . $job . '">', $label);

    $h .= '<div class="img"><h2>Foto</h2><p>Crea le versioni leggere (WebP' . ($srv['avif'] ? ', AVIF' : '') . ') delle foto caricate nell\'editor e delle foto dei prodotti, '
        . 'in più misure (' . tpsImgE(str_replace(',', ', ', (string)$s['widths'])) . ' px), accanto all\'originale, che non viene mai toccato. Le pagine e lo shop le usano da soli. '
        . 'Lavori automatici: foto nuove subito dopo il caricamento e ogni ora; controllo delle pagine ogni notte.</p><div class="img-boxes">';

    // 1. Server
    $tone = !$srv['gd'] || !$srv['webp'] ? 'err' : (!$srv['avif'] ? 'warn' : 'ok');
    $mem = $srv['memory'] === PHP_INT_MAX ? 'illimitata' : tpsImgBytes($srv['memory']);
    $yes = static fn(bool $b): string => $b ? '<span class="img-ok">✓ sì</span>' : '<span class="img-err">✕ no</span>';
    $h .= tpsImgBox('server', 'Stato del server', $tone, $tone === 'err' ? 'WebP non disponibile' : ($tone === 'warn' ? 'solo WebP' : 'WebP e AVIF'),
        'PHP ' . tpsImgE($srv['php']) . ' · GD ' . tpsImgE($srv['gd_version'] ?: '—') . ' · memoria ' . tpsImgE($mem),
        tpsImgTable(['Funzione', 'Disponibile'], [
            ['GD (librerie grafiche di PHP)', $yes($srv['gd'])], ['Lettura JPG / PNG / WebP', $yes($srv['jpeg']) . ' / ' . $yes($srv['png']) . ' / ' . $yes($srv['webp_read'])],
            ['Scrittura WebP (prova vera)', $yes($srv['webp'])], ['Scrittura AVIF (prova vera)', $yes($srv['avif']) . ($srv['avif'] ? '' : ' <span class="img-muted">facoltativo: serve PHP 8.1+ con libavif. Senza, si usa solo WebP.</span>')],
            ['Rotazione EXIF', $yes($srv['exif'])], ['Memoria di PHP (memory_limit)', tpsImgE($srv['memory_raw'] . ' (' . $mem . ')')],
            ['Tempo massimo di una richiesta', tpsImgE($srv['time'] ? $srv['time'] . ' s' : 'illimitato')],
        ], ''), $tone === 'err');

    // 2. Totali
    $areas = $o->areas();
    $rows = [];
    $all = ['files' => 0, 'bytes' => 0, 'saved' => 0, 'pending' => 0, 'errors' => 0];
    foreach ($areas as $id => $a) {
        $t = $tot[$id] ?? ['files' => 0, 'bytes' => 0, 'var_bytes' => 0, 'variants' => 0, 'saved' => 0, 'pending' => 0, 'errors' => 0];
        foreach ($all as $k => $v) $all[$k] += $t[$k];
        $rows[] = [tpsImgE($a['label']), (string)$t['files'], tpsImgBytes($t['bytes']), $a['mode'] === 'variants' ? (string)$t['variants'] . ' (' . tpsImgBytes($t['var_bytes']) . ')' : '<span class="img-muted">dalla build</span>',
            $a['mode'] === 'variants' ? tpsImgBytes($t['saved']) : '—', ($t['pending'] ? $t['pending'] . ' in coda ' : '') . ($t['errors'] ? '<span class="img-err">' . $t['errors'] . ' errori</span>' : ($t['pending'] ? '' : '<span class="img-ok">✓</span>'))];
    }
    $state = $o->readJson('state.json');
    $tone = $all['errors'] ? 'warn' : ($all['files'] ? 'ok' : 'off');
    $media = $tot['media'] ?? null;
    $h .= tpsImgBox('totali', 'Foto e risparmio', $tone, $all['files'] ? ($all['pending'] ? $all['pending'] . ' in coda' : 'tutto ottimizzato') : 'mai controllate',
        $all['files'] ? tpsImgE($all['files'] . ' foto, ' . tpsImgBytes($all['bytes']) . ' di originali · risparmio stimato ' . tpsImgBytes($all['saved'])) . (isset($state['optimized_at']) ? ' · ultimo giro ' . tpsImgE(substr((string)$state['optimized_at'], 0, 16)) . ' UTC' : '') : 'premi "Ottimizza adesso" o attendi il cron',
        '<p>Per ogni foto il "risparmio" è la differenza tra l\'originale e la versione WebP fino a 1200 px che scarica di solito un telefono o un portatile.</p>'
        . tpsImgTable(['Dove', 'Foto', 'Originali', 'Varianti', 'Risparmio', 'Stato'], $rows, '')
        . ($media && $media['bytes'] ? '<p class="img-muted">Foto dell\'editor: originali contro peso tipico scaricato.</p>' . tpsImgBar($media['bytes'], max(0, $media['bytes'] - $media['saved'])) : '')
        . '<div class="img-buttons">' . $run('optimize', 'Ottimizza adesso') . $run('index', 'Aggiorna l\'elenco delle foto della build') . '</div>'
        . '<p class="img-muted">Dal pannello si lavora al massimo ' . TpsImgOptimizer::MANUAL_SECONDS . ' secondi; il resto lo fa il cron ogni ora (' . (int)$s['batch_seconds'] . ' s per giro).</p>',
        $last('optimize') !== null, $last('optimize'));

    // 3. Le più pesanti
    $heavy = $o->heaviest(20);
    $statusLabel = ['ok' => '<span class="img-ok">✓ varianti pronte</span>', 'pending' => 'in coda', 'error' => '<span class="img-err">✕ errore</span>', 'small' => 'già piccola', 'build' => 'dalla build'];
    $where = ['media' => 'editor', 'catalog' => 'prodotti', 'site' => 'build'];
    $h .= tpsImgBox('pesanti', 'Le 20 foto più pesanti', $heavy && (int)$heavy[0]['bytes'] > (int)$s['max_kb'] * 1024 ? 'warn' : ($heavy ? 'ok' : 'off'),
        $heavy ? 'la più pesante: ' . tpsImgBytes((int)$heavy[0]['bytes']) : 'nessuna foto nell\'elenco', '',
        tpsImgTable(['Foto', 'Dove', 'Misure', 'Originale', 'Scaricata di solito', 'Stato'], array_map(fn($r) => [
            '<code>' . tpsImgE((string)$r['path']) . '</code>', tpsImgE($where[$r['area']] ?? $r['area']), (int)$r['width'] . '×' . (int)$r['height'],
            tpsImgBytes((int)$r['bytes']), (int)$r['typical'] ? tpsImgBytes((int)$r['typical']) : '—',
            ($statusLabel[$r['status']] ?? tpsImgE((string)$r['status'])) . ($r['message'] !== '' ? ' <span class="img-muted">' . tpsImgE((string)$r['message']) . '</span>' : '')], $heavy), 'Nessuna foto: premi "Ottimizza adesso".')
        . '<p class="img-muted">Le foto "dalla build" (tema, /foto/ di Wikimedia) le sovrascrive ogni pubblicazione del sito: le loro versioni leggere si creano in build (scripts/fetch-photos.mjs per /foto/).</p>',
        false);

    // 4. Regole Google
    $counts = (array)($audit['counts'] ?? []);
    $errs = 0; foreach ($counts as $c => $n) if ((TpsImgAudit::LABELS[$c][1] ?? '') === 'error') $errs += $n;
    $tone = !$audit ? 'off' : ($errs ? 'err' : ($counts ? 'warn' : 'ok'));
    $body = '<p>Ogni notte si leggono le pagine pubblicate (sitemap) e si controllano le foto come fa PageSpeed: misure dichiarate, prima foto grande caricata subito, foto lontane caricate dopo, testo alternativo, peso (limite ' . (int)$s['max_kb'] . ' KB) e misura rispetto allo spazio sulla pagina.</p>';
    foreach (TpsImgAudit::LABELS as $code => [$label, $sev]) {
        if (empty($counts[$code])) continue;
        $ex = array_map(fn($x) => ['<code>' . tpsImgE((string)$x['page']) . '</code>', '<code>' . tpsImgE((string)$x['img']) . '</code>', tpsImgE((string)$x['detail']),
            tpsImgForm('img_fix', '<input type="hidden" name="code" value="' . tpsImgE($code) . '"><input type="hidden" name="page" value="' . tpsImgE((string)$x['page']) . '"><input type="hidden" name="img" value="' . tpsImgE((string)$x['img']) . '">', 'Correggi errore')],
            (array)($audit['issues'][$code] ?? []));
        $body .= '<details class="img-issue img-issue-' . $sev . '"><summary><strong>' . (int)$counts[$code] . '</strong> · ' . tpsImgE($label) . '</summary>'
            . tpsImgTable(['Pagina', 'Foto', 'Dettaglio', 'Azione'], $ex, '') . '</details>';
    }
    $body .= '<p class="img-muted">Correzione automatica secondo i parametri Google: <strong>' . (!empty($s['auto_fix']) ? 'attiva' : 'disattivata') . '</strong> — a ogni controllo applica alt descrittivo, width/height, priorità alla prima foto grande, lazy loading per le altre e varianti WebP ridimensionate/compresse, senza toccare gli originali. Ogni errore residuo ha il pulsante «Correggi errore». Si attiva e si disattiva nelle Impostazioni.</p>'
        . '<div class="img-buttons">' . $run('audit', 'Controlla le pagine adesso') . '</div>';
    $h .= tpsImgBox('regole', 'Regole Google nelle pagine', $tone, !$audit ? 'mai controllate' : ($errs ? $errs . ' errori' : ($counts ? array_sum($counts) . ' segnalazioni' : 'tutto in regola')),
        $audit ? tpsImgE(($audit['pages'] ?? 0) . ' pagine, ' . ($audit['images'] ?? 0) . ' foto · ' . substr((string)($audit['checked_at'] ?? ''), 0, 16) . ' UTC' . (!empty($audit['partial']) ? ' · parziale' : '')) : '',
        $body, $errs > 0 || $last('audit') !== null, $last('audit'));

    // 5. Impostazioni
    $in = static fn(string $label, string $name, string $value, string $extra = ''): string => '<label>' . $label . ' <input name="' . $name . '" value="' . tpsImgE($value) . '"' . $extra . '></label>';
    $h .= tpsImgBox('impostazioni', 'Impostazioni', 'off', 'larghezze ' . str_replace(',', ', ', (string)$s['widths']), '',
        tpsImgForm('img_settings',
            $in('Larghezze delle varianti in px', 'widths', (string)$s['widths'], ' maxlength="60"')
            . $in('Qualità WebP (40–95)', 'webp_q', (string)$s['webp_q'], ' type="number" min="40" max="95"')
            . $in('Qualità AVIF (20–90)', 'avif_q', (string)$s['avif_q'], ' type="number" min="20" max="90"')
            . '<label class="img-check"><input type="hidden" name="auto_fix" value="0"><input type="checkbox" name="auto_fix" value="1"' . (!empty($s['auto_fix']) ? ' checked' : '') . '> Correzione automatica degli errori foto secondo i parametri Google</label>'
            . '<label class="img-check"><input type="hidden" name="avif" value="0"><input type="checkbox" name="avif" value="1"' . ($s['avif'] ? ' checked' : '') . '> Crea anche AVIF (se il server lo sa scrivere)</label>'
            . $in('Peso massimo di una foto scaricata da un telefono (KB)', 'max_kb', (string)$s['max_kb'], ' type="number" min="50" max="2000"')
            . $in('Secondi di lavoro per ogni giro del cron', 'batch_seconds', (string)$s['batch_seconds'], ' type="number" min="20" max="600"')
            . $in('Host del sito (per riconoscere le foto con indirizzo completo)', 'host', (string)$s['host'], ' maxlength="190"'),
            'Salva impostazioni')
        . '<p class="img-muted">Cambiando larghezze o formati, le varianti mancanti si creano al giro successivo; quelle già fatte restano valide. Per rifare tutto da zero basta cancellare i file <code>-&lt;larghezza&gt;.webp</code>: si rigenerano dagli originali.</p>',
        $last('impostazioni') !== null, $last('impostazioni'));

    // 6. Registro
    $h .= '</div><details class="img-box img-box-off"><summary><span class="img-box-name">Ultimi lavori</span></summary><div class="img-box-body">'
        . tpsImgTable(['Quando (UTC)', 'Lavoro', 'Esito', 'Dettaglio'], array_map(fn($r) => [tpsImgE(substr((string)$r['started_at'], 0, 16)), tpsImgE((string)$r['job']),
            (int)$r['ok'] ? '<span class="img-ok">✓ OK</span>' : '<span class="img-err">✕ Errore</span>', tpsImgE((string)$r['message'])], $o->runs(15)), 'Nessun lavoro eseguito.')
        . '</div></details></div>';
    return $h;
}

/** Azione del pannello tecnico; l'esito resta nel riquadro ("Ultimo tentativo"). */
function tpsImgAction(TpsImgOptimizer $o, string $action, array $post): string
{
    $box = 'impostazioni';
    if ($action === 'img_run') {
        $job = (string)($post['job'] ?? '');
        if (!in_array($job, ['optimize', 'index', 'audit'], true)) return 'Lavoro non valido.';
        $box = $job === 'index' ? 'optimize' : $job;
        @set_time_limit(60);
        try { $msg = 'Fatto. ' . $o->job($job, microtime(true) + TpsImgOptimizer::MANUAL_SECONDS); $ok = true; }
        catch (Throwable $e) { $msg = 'Non riuscito: ' . mb_substr($e->getMessage(), 0, 300); $ok = false; }
    } elseif ($action === 'img_fix') {
        $box = 'audit';
        try { $r = $o->fixOne((string)($post['code'] ?? ''), (string)($post['page'] ?? ''), (string)($post['img'] ?? ''));
            $msg = ($r['ok'] ? 'Corretto. ' : 'Non corretto: ') . $r['msg']; $ok = $r['ok']; }
        catch (Throwable $e) { $msg = 'Non corretto: ' . mb_substr($e->getMessage(), 0, 300); $ok = false; }
    } elseif ($action === 'img_settings') {
        try { $o->saveSettings(array_intersect_key($post, TpsImgOptimizer::DEFAULTS)); $msg = 'Impostazioni salvate.'; $ok = true; }
        catch (Throwable $e) { $msg = 'Non salvate: ' . $e->getMessage(); $ok = false; }
    } else return 'Azione sconosciuta.';
    try { $o->writeJson('last-actions.json', [$box => ['at' => gmdate('Y-m-d H:i:s'), 'ok' => $ok, 'msg' => mb_substr($msg, 0, 400)]] + $o->readJson('last-actions.json')); } catch (Throwable) {}
    return $msg;
}
