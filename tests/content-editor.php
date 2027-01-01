<?php
declare(strict_types=1);
// Editor dei contenuti del Core (Decap CMS, backend "tps"): ruoli, configurazione generata dagli schemi, bozze e
// pubblicazione, traduzioni (rivista/non automatica, lingua vuota = mancante), revisione obsoleta rifiutata, cambio di
// indirizzo con 301, programmazione in ora italiana, campi vuoti dell'interfaccia, foto caricate, richiesta di pubblicazione.
const TPS_CONTENT_TEST = true;
require __DIR__ . '/../backend/content/content-core.php';
require __DIR__ . '/../backend/content/content-media.php';
require __DIR__ . '/../backend/content/content-editor.php';
require __DIR__ . '/../backend/content/content-preview.php';
set_error_handler(static function (int $no, string $msg, string $file, int $line): never { throw new ErrorException($msg, 0, $no, $file, $line); });
function ok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }
function fails(callable $f, string $why, string $contains = ''): void {
    try { $f(); } catch (Throwable $e) { if ($contains === '' || str_contains($e->getMessage(), $contains)) return; throw new RuntimeException("FAIL: $why (motivo diverso: {$e->getMessage()})"); }
    throw new RuntimeException('FAIL (accettato): ' . $why);
}
$tmp = sys_get_temp_dir() . '/tps-ed-' . bin2hex(random_bytes(4));
mkdir($tmp . '/site/media', 0755, true); mkdir($tmp . '/private', 0700, true);
$now = strtotime('2026-12-04 09:00:00 UTC');
$clock = function () use (&$now) { return $now; };
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
$cfg = contentConfig();
$s = contentStore($pdo, null, $tmp . '/site/media');
$media = new TpsContentMedia($s, $tmp . '/site/media');
$perms = [
    'admin' => ['posts.manage', 'posts.publish', 'pages.manage', 'media.manage'],
    'resp' => ['posts.review', 'media.manage'],
    'editor' => ['posts.draft', 'media.upload'],
    'autore' => ['posts.own.draft'],
    'nessuno' => [],
];
$photos = [['id' => 'tropea-spiaggia', 'alt' => 'Il mare di Tropea', 'src' => '/foto/tropea-spiaggia.jpg']];
$ed = static fn(string $name, string $role) => new TpsContentEditor($s, $cfg, $media, ['id' => 7, 'username' => $name, 'can' => static fn(string $p): bool => in_array($p, $perms[$role], true)], $tmp . '/private', $photos, $clock);
$admin = $ed('antonio', 'admin'); $resp = $ed('giulia', 'resp'); $editor = $ed('marco', 'editor'); $autore = $ed('lucia', 'autore'); $altro = $ed('pino', 'autore');
$raw = static fn(array $it, array $tr = []) => json_encode(['it' => $it] + $tr, JSON_UNESCAPED_UNICODE);
$doc = static fn(array $r) => json_decode($r['raw'], true);
$pubreq = static fn() => contentPublishRequest($tmp . '/private');
try {
    // 1. permessi e configurazione di Decap generata dagli schemi del progetto
    fails(fn() => $ed('x', 'nessuno')->handle(['op' => 'config']), 'senza permessi niente editor', 'permessi');
    $c = $admin->handle(['op' => 'config'])['config'];
    ok($c['backend']['name'] === 'tps' && $c['i18n']['structure'] === 'single_file' && $c['i18n']['locales'] === ['it', 'en', 'pl'] && $c['locale'] === 'it', 'backend tps, lingue it/en/pl');
    ok(array_column($c['collections'], 'name') === $cfg['types'], 'una collezione per tipo');
    $col = array_column($c['collections'], null, 'name');
    $f = array_column($col['ricette']['fields'], null, 'name');
    ok($f['tipo']['widget'] === 'select' && $f['persone']['widget'] === 'number' && $f['persone']['value_type'] === 'int' && $f['foto']['widget'] === 'tps-photo', 'widget dagli schemi (select, numero, foto)');
    ok($f['published']['widget'] === 'datetime' && $f['published']['format'] === 'YYYY-MM-DD', 'date di solo giorno');
    ok($f['ingredienti']['widget'] === 'list' && array_column($f['ingredienti']['fields'], 'name') === ['nome', 'qta', 'dispensa'] && $f['ingredienti']['i18n'] === true, 'ingredienti traducibili');
    ok($f['tipo']['i18n'] === false && $f['title']['i18n'] === true && $f['body']['i18n'] === true && !isset($f['draft']) && $f['_stato']['widget'] === 'select', 'campi traducibili e stato');
    $b = array_column($col['blog']['fields'], null, 'name');
    ok($b['blocks']['typeKey'] === 'type' && array_column($b['blocks']['types'], 'name') === ['text', 'photo', 'gallery', 'youtube', 'vimeo', 'video'] && isset($b['scripts']), 'blocchi a tipi e script per l\'amministratore');
    $gallery = array_column($b['blocks']['types'], null, 'name')['gallery'];
    ok(array_column($gallery['fields'], null, 'name')['photos']['field']['widget'] === 'tps-photo', 'galleria con il selettore delle foto');
    ok(array_column(array_column($b['blocks']['types'], null, 'name')['text']['fields'], null, 'name')['md']['widget'] === 'markdown', 'blocco di testo in Markdown');
    $ce = $editor->handle(['op' => 'config'])['config'];
    $ef = array_column(array_column($ce['collections'], null, 'name')['blog']['fields'], null, 'name');
    ok(!in_array('pages', array_column($ce['collections'], 'name'), true) && !isset($ef['scripts']) && array_column($ef['_stato']['options'], 'value') === ['draft'] && !isset($ef['_pubblica_il']), 'Editor: niente pagine, script né pubblicazione');
    ok(array_column($col['pages']['fields'], null, 'name')['h1']['i18n'] === true, 'pagine: H1 traducibile');
    foreach ($c['collections'] as $cc) ok($cc['delete'] === true && $cc['format'] === 'json' && $cc['folder'] === $cc['name'], 'l\'amministratore elimina: ' . $cc['name']);
    foreach (array_merge($ce['collections'], $resp->handle(['op' => 'config'])['config']['collections']) as $cc) ok($cc['delete'] === false, 'solo gli amministratori eliminano: ' . $cc['name']);

    // 2. l'Editor crea una bozza (anche se chiede di pubblicare): campi vuoti dell'interfaccia tolti, numeri convertiti
    $it = ['title' => 'La festa del paese', 'description' => 'Racconto della festa', 'published' => '2026-12-04', 'author' => 'Marco', 'social' => '', 'updated' => null,
        'blocks' => [['type' => 'text', 'md' => 'Un **testo**.'], ['type' => 'youtube', 'id' => 'dQw4w9WgXcQ', 'title' => 'Video di prova', 'caption' => '', 'start' => '']],
        'body' => "## Ciao\r\nTesto.", '_stato' => 'published', '_slug' => '', '_rev' => ''];
    $r = $editor->handle(['op' => 'save', 'path' => 'blog/festa-del-paese.json', 'raw' => $raw($it)]);
    $row = $s->get('blog', 'festa-del-paese');
    ok($r['result'] === 'created' && $row['status'] === 'draft' && $row['data']['draft'] === true && $row['body'] === "## Ciao\nTesto.", 'bozza dell\'Editor: ' . json_encode($r));
    ok(!array_key_exists('social', $row['data']) && !array_key_exists('updated', $row['data']) && !isset($row['data']['blocks'][1]['caption']) && !isset($row['data']['blocks'][1]['start']), 'campi vuoti non salvati');
    ok($row['created_by'] === 'marco' && $pubreq()['live'] === false && $pubreq()['by'] === 'marco', 'autore e richiesta di anteprima');
    ok(is_file($tmp . '/private/content/publish-request.json') && (fileperms($tmp . '/private/content') & 0777) === 0700, 'richiesta nella cartella privata del Core');

    // il contenuto torna a Decap con stato, indirizzo e revisione; risalvarlo uguale non crea revisioni
    $e = $editor->handle(['op' => 'entry', 'path' => 'blog/festa-del-paese.json']);
    $d = $doc($e);
    ok($d['it']['_stato'] === 'draft' && $d['it']['_slug'] === 'festa-del-paese' && $d['it']['_rev'] === 1 && !isset($d['it']['draft']) && $d['en'] === [] && $d['pl'] === [], 'formato per Decap (lingue mancanti vuote)');
    ok($editor->handle(['op' => 'save', 'path' => $e['path'], 'raw' => $e['raw']])['result'] === 'unchanged' && $s->get('blog', 'festa-del-paese')['revision'] === 1, 'nessuna modifica, nessuna revisione');
    ok($editor->handle(['op' => 'entry', 'path' => 'blog/non-esiste.json']) === ['path' => 'blog/non-esiste.json', 'missing' => true], 'indirizzo libero: missing');
    ok(in_array('blog/festa-del-paese.json', array_column($editor->handle(['op' => 'entries', 'type' => 'blog'])['entries'], 'path'), true), 'elenco della collezione');

    // 3. revisione vecchia rifiutata; l'Autore non tocca le bozze altrui; il Responsabile pubblica
    $d['it']['title'] = 'Festa del paese';
    $r = $resp->handle(['op' => 'save', 'path' => $e['path'], 'raw' => json_encode(['it' => array_merge($d['it'], ['_stato' => 'published'])])]);
    ok($r['result'] === 'updated' && $s->get('blog', 'festa-del-paese')['status'] === 'published' && $pubreq()['live'] === true, 'il Responsabile pubblica');
    fails(fn() => $resp->handle(['op' => 'save', 'path' => $e['path'], 'raw' => $e['raw']]), 'revisione vecchia', 'modificato da un altro salvataggio');
    $pub = $doc($resp->handle(['op' => 'entry', 'path' => $e['path']]));
    fails(fn() => $editor->handle(['op' => 'save', 'path' => $e['path'], 'raw' => json_encode($pub)]), 'l\'Editor non modifica un pubblicato', 'permesso');
    $own = ['title' => 'Bozza di Lucia', 'description' => 'Una bozza', 'published' => '2026-12-04', 'body' => 'Testo.', '_stato' => 'draft'];
    $autore->handle(['op' => 'save', 'path' => 'blog/bozza-lucia.json', 'raw' => $raw($own)]);
    fails(fn() => $altro->handle(['op' => 'save', 'path' => 'blog/bozza-lucia.json', 'raw' => $raw($own + ['_rev' => 1])]), 'bozza altrui', 'permesso');
    fails(fn() => $autore->handle(['op' => 'entries', 'type' => 'pages']), 'pagine solo a chi le gestisce', 'non autorizzato');

    // 4. traduzioni: salvata da una persona = rivista e non automatica; lingua vuota = resta mancante
    $pub['it']['_rev'] = $s->get('blog', 'festa-del-paese')['revision'];
    $pub['en'] = ['title' => 'The village feast', 'description' => 'A story', 'body' => 'Text.'];
    $pub['pl'] = ['title' => '', 'body' => ''];
    $r = $resp->handle(['op' => 'save', 'path' => $e['path'], 'raw' => json_encode($pub)]);
    $en = $s->translation('blog', 'festa-del-paese', 'en');
    ok($r['result'] === 'unchanged' && str_contains($r['notice'], 'EN') && $en && $en['data']['reviewed'] === true && $en['data']['machine'] === false && $en['data']['source_hash'] === $s->sourceHash('blog', 'festa-del-paese'), 'traduzione EN salvata e aggiornata');
    ok($s->translation('blog', 'festa-del-paese', 'pl') === null, 'PL vuota resta mancante');
    $state = array_column(array_filter($s->translationStatus('blog'), fn($x) => $x['slug'] === 'festa-del-paese'), 'state', 'lang');
    ok($state === ['en' => 'aggiornata', 'pl' => 'mancante'], 'copertura: ' . json_encode($state));
    // cambia l'originale, non l'inglese: la traduzione diventa "da aggiornare" e resta com'era
    $cur = $doc($resp->handle(['op' => 'entry', 'path' => $e['path']]));
    $cur['it']['body'] = 'Testo cambiato.';
    $resp->handle(['op' => 'save', 'path' => $e['path'], 'raw' => json_encode($cur)]);
    ok($s->translation('blog', 'festa-del-paese', 'en')['revision'] === 1 && array_column(array_filter($s->translationStatus('blog'), fn($x) => $x['slug'] === 'festa-del-paese'), 'state', 'lang')['en'] === 'da aggiornare', 'originale cambiato: EN da aggiornare');
    // ingredienti tradotti: solo nome e quantità
    $ric = $s->list('ricette');
    if ($ric) {
        $rp = 'ricette/' . $ric[0]['slug'] . '.json';
        $rd = $doc($admin->handle(['op' => 'entry', 'path' => $rp]));
        $rd['pl'] = ['title' => 'Przepis', 'ingredienti' => [['nome' => 'Fasola', 'qta' => '200 g', 'dispensa' => 'fagioli']], 'passi' => ['Krok 1', 'Krok 2'], 'body' => ''];
        $admin->handle(['op' => 'save', 'path' => $rp, 'raw' => json_encode($rd)]);
        ok($s->translation('ricette', $ric[0]['slug'], 'pl')['data']['ingredienti'] === [['nome' => 'Fasola', 'qta' => '200 g']], 'ingredienti PL senza il collegamento alla dispensa');
    }

    // 5. cambio di indirizzo (solo chi pubblica) con redirect 301
    $cur = $doc($resp->handle(['op' => 'entry', 'path' => $e['path']]));
    $cur['it']['_slug'] = 'festa-paese';
    fails(fn() => $resp->handle(['op' => 'save', 'path' => $e['path'], 'raw' => json_encode($cur)]), 'cambio di indirizzo sospeso fino alla fase 2', 'pubblicazione dal Core');
    TpsContentStore::$redirectsApplied = true;
    $r = $resp->handle(['op' => 'save', 'path' => $e['path'], 'raw' => json_encode($cur)]);
    ok($r['renamed'] === 'festa-paese' && $r['path'] === 'blog/festa-paese.json' && $s->get('blog', 'festa-paese') && $s->redirects()[0]['from'] === 'festa-del-paese', 'indirizzo cambiato con 301');
    $draft = $doc($autore->handle(['op' => 'entry', 'path' => 'blog/bozza-lucia.json']));
    $draft['it']['_slug'] = 'altro-indirizzo';
    fails(fn() => $autore->handle(['op' => 'save', 'path' => 'blog/bozza-lucia.json', 'raw' => json_encode($draft)]), 'l\'Autore non cambia indirizzo', 'indirizzo');

    // 6. programmazione in ora italiana (UTC nel database); data passata = pubblicato subito
    $p = ['title' => 'Chi siamo', 'description' => 'Chi siamo', 'published' => '2026-12-04', 'body' => 'Noi.', '_stato' => 'scheduled', '_pubblica_il' => '2026-12-06 10:30'];
    $admin->handle(['op' => 'save', 'path' => 'pages/chi-siamo.json', 'raw' => $raw($p)]);
    $pg = $s->get('pages', 'chi-siamo');
    ok($pg['status'] === 'scheduled' && $pg['publish_at'] === '2026-12-06 09:30:00' && $doc($admin->handle(['op' => 'entry', 'path' => 'pages/chi-siamo.json']))['it']['_pubblica_il'] === '2026-12-06 10:30', 'programmato alle 10:30 di Roma = 09:30 UTC');
    fails(fn() => $admin->handle(['op' => 'save', 'path' => 'pages/senza-data.json', 'raw' => $raw(['_pubblica_il' => ''] + $p)]), 'programmato senza data valida', 'programmazione');
    $admin->handle(['op' => 'save', 'path' => 'pages/subito.json', 'raw' => $raw(['_pubblica_il' => '2026-12-01 08:00'] + $p)]);
    ok($s->get('pages', 'subito')['status'] === 'published', 'data passata: pubblicato subito');
    fails(fn() => $editor->handle(['op' => 'save', 'path' => 'pages/x.json', 'raw' => $raw($p)]), 'l\'Editor non tocca le pagine', 'non autorizzato');
    fails(fn() => $admin->handle(['op' => 'save', 'path' => '../x.json', 'raw' => '{}']), 'percorso non valido', 'percorso');
    fails(fn() => $admin->handle(['op' => 'save', 'path' => 'blog/nuovo.json', 'raw' => $raw(['title' => 'X', 'body' => '<script>x</script>', '_stato' => 'draft'])]), 'HTML rifiutato', 'non validi');

    // 7. foto: caricamento con testo alternativo e diritti, elenco unito al manifesto, eliminazione solo se non usata
    $img = imagecreatetruecolor(40, 30); $png = $tmp . '/prova.png'; imagepng($img, $png); imagedestroy($img);
    fails(fn() => $editor->handle(['op' => 'upload', 'alt' => 'Una prova'], ['file' => ['tmp_name' => $png, 'name' => 'prova.png', 'size' => filesize($png), 'error' => 0]]), 'diritti da confermare', 'diritti');
    $m = $editor->handle(['op' => 'upload', 'alt' => 'Una foto di prova', 'rights' => '1'], ['file' => ['tmp_name' => $png, 'name' => 'Prova Foto.png', 'size' => filesize($png), 'error' => 0]])['media'];
    ok($m['id'] === 'prova-foto' && str_starts_with($m['url'], '/media/' . gmdate('Y') . '/') && is_file($tmp . '/site' . $m['url']) && is_file($tmp . '/site/media/.htaccess'), 'foto caricata in /media/: ' . json_encode($m));
    $ids = array_column($admin->handle(['op' => 'photos'])['photos'], 'id');
    ok(in_array('prova-foto', $ids, true) && in_array('tropea-spiaggia', $ids, true), 'foto del sito + foto caricate');
    $m2 = $editor->handle(['op' => 'upload', 'alt' => 'Seconda prova', 'rights' => '1'], ['file' => ['tmp_name' => $png, 'name' => 'prova-foto.png', 'size' => filesize($png), 'error' => 0]])['media'];
    ok($m2['id'] === 'prova-foto-2', 'id già usato: numerato');
    fails(fn() => $editor->handle(['op' => 'media_delete', 'id' => 'prova-foto-2']), 'l\'Editor non elimina file', 'media');
    $cur = $doc($resp->handle(['op' => 'entry', 'path' => 'blog/festa-paese.json']));
    $cur['it']['blocks'][] = ['type' => 'photo', 'photo' => 'prova-foto', 'caption' => 'Didascalia', 'wide' => false];
    $resp->handle(['op' => 'save', 'path' => 'blog/festa-paese.json', 'raw' => json_encode($cur)]);
    $last = end($s->get('blog', 'festa-paese')['data']['blocks']);
    ok($last === ['type' => 'photo', 'photo' => 'prova-foto', 'caption' => 'Didascalia', 'wide' => false], 'blocco foto salvato');
    fails(fn() => $admin->handle(['op' => 'media_delete', 'id' => 'prova-foto']), 'foto usata non eliminabile', 'usato');
    $admin->handle(['op' => 'media_delete', 'path' => ltrim($m2['url'], '/')]);
    ok(!is_file($tmp . '/site' . $m2['url']) && !in_array('prova-foto-2', array_column($admin->handle(['op' => 'media'])['media'], 'id'), true), 'foto non usata eliminata');

    ok(TpsContentEditor::videoIds([['type' => 'youtube', 'id' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=3'], ['type' => 'youtube', 'id' => 'https://youtu.be/dQw4w9WgXcQ'], ['type' => 'vimeo', 'id' => 'https://vimeo.com/76979871']])
        === [['type' => 'youtube', 'id' => 'dQw4w9WgXcQ'], ['type' => 'youtube', 'id' => 'dQw4w9WgXcQ'], ['type' => 'vimeo', 'id' => '76979871']], 'indirizzi YouTube e Vimeo → codice');

    // 7b. eliminazione (solo amministratori): contenuto e traduzioni tolti, registrata, il ponte dai Markdown non la ripesca
    fails(fn() => $resp->handle(['op' => 'delete', 'path' => 'blog/da-eliminare.json']), 'la responsabile non elimina', 'amministratori');
    fails(fn() => $editor->handle(['op' => 'delete', 'path' => 'blog/da-eliminare.json']), 'l\'editor non elimina', 'amministratori');
    $src = $s->get('blog', 'festa-paese');
    $s->save('blog', 'da-eliminare', $src['data'], $src['body'], 'antonio');
    $gone = $s->get('blog', 'da-eliminare');
    $r = $admin->handle(['op' => 'delete', 'path' => 'blog/da-eliminare.json']);
    ok($r['ok'] && $s->get('blog', 'da-eliminare') === null && str_contains($r['notice'], 'Eliminato'), 'eliminato');
    ok($s->removed()[0]['type'] === 'blog' && $s->removed()[0]['slug'] === 'da-eliminare' && $s->removed()[0]['removed_by'] === 'antonio', 'eliminazione registrata');
    ok(($s->export()['removed'] ?? null) === [['type' => 'blog', 'slug' => 'da-eliminare']], 'export con l\'elenco degli eliminati');
    $bridge = ['format' => 'tps-content-export', 'version' => 1, 'collections' => ['blog' => [['id' => 'da-eliminare', 'data' => $gone['data'], 'body' => $gone['body']]], 'translations' => []]];
    $bridge['checksum'] = hash('sha256', TpsContentStore::canonical($bridge['collections']));
    $s->importBridge($bridge);
    ok($s->get('blog', 'da-eliminare') === null, 'il ponte dai Markdown non ripesca un contenuto eliminato');
    fails(fn() => $admin->handle(['op' => 'delete', 'path' => 'blog/da-eliminare.json']), 'già eliminato', 'inesistente');
    $s->save('blog', 'da-eliminare', $gone['data'], $gone['body'], 'antonio');
    ok($s->removed() === [] && !isset($s->export()['removed']), 'ricreato con lo stesso indirizzo: non più eliminato');

    // 7c. anteprima vera: pagina pubblicata dello stesso tipo, riempita con i dati del modulo (anche non salvati)
    fails(fn() => $admin->handle(['op' => 'preview', 'type' => 'ricette', 'raw' => '{}']), 'anteprima senza indice delle pagine', 'pubblicazione');
    mkdir($tmp . '/site/ricette/pasta-e-fagioli', 0755, true);
    file_put_contents($tmp . '/site/ricette/pasta-e-fagioli/index.html', '<!doctype html><html lang="it"><head><meta charset="utf-8"><title>Pasta e fagioli | Sito</title></head><body><header>Menu del sito</header>'
        . '<article data-tps-content="ricette/pasta-e-fagioli"><h1 data-tps-f="title">Pasta e fagioli</h1><p data-tps-f="persone" data-tps-fmt="pattern" data-tps-pattern="Per {n} persone">Per 4 persone</p>'
        . '<dd data-tps-f="preparazione_min" data-tps-fmt="min" data-tps-pattern="{n} min">20 min</dd><span data-tps-f="difficolta" data-tps-fmt="map" data-tps-map=\'{"facile":"Facile","media":"Media"}\'>Media</span>'
        . '<ul data-tps-list="ingredienti"><li><b data-tps-f="qta">200 g</b> <span data-tps-f="nome">pasta</span><span data-tps-if="dispensa"> · <a href="/x/">scheda</a></span></li><li><b data-tps-f="qta">1</b> <span data-tps-f="nome">x</span></li></ul>'
        . '<ol data-tps-list="passi"><li id="passo-1" data-tps-f=".">Vecchio</li></ol><p data-tps-f="da_casa" data-tps-empty="Niente">sale</p>'
        . '<figure data-tps-photo="foto"><img src="/foto/vecchia.jpg" srcset="/a 1x" alt="vecchia"><figcaption>Credito vecchio</figcaption></figure><section data-tps-md="body"><p>Vecchio testo</p></section></article><footer>Piede</footer></body></html>');
    file_put_contents($tmp . '/index.json', json_encode(['pages' => ['ricette' => ['pasta-e-fagioli' => ['it' => '/ricette/pasta-e-fagioli/']]]]));
    $pv = new TpsPreview($tmp . '/site', ['ricette' => ['pasta-e-fagioli' => ['it' => '/ricette/pasta-e-fagioli/', 'en' => '/en/recipes/assente/']]], ['tropea-spiaggia' => ['src' => '/foto/tropea-spiaggia.jpg', 'alt' => 'Il mare di Tropea']], 'it');
    $edp = new TpsContentEditor($s, $cfg, $media, ['id' => 9, 'username' => 'antonio', 'can' => static fn(string $p): bool => in_array($p, $perms['admin'], true)], $tmp . '/private', $photos, $clock, null, $pv);
    $form = ['it' => ['title' => 'Zuppa <nuova>', 'persone' => '6', 'preparazione_min' => 75, 'difficolta' => 'facile', 'foto' => 'tropea-spiaggia', 'da_casa' => [],
        'ingredienti' => [['nome' => 'ceci', 'qta' => '300 g'], ['nome' => 'cipolla', 'qta' => '1', 'dispensa' => 'cipolla-rossa-di-tropea']], 'passi' => ['Ammolla.', 'Cuoci.'], 'body' => "## Storia\n\nTesto **nuovo**."],
        'en' => ['title' => 'New soup', 'ingredienti' => [['nome' => 'chickpeas'], ['nome' => 'onion']], 'body' => ''], 'pl' => []];
    $r = $edp->handle(['op' => 'preview', 'type' => 'ricette', 'slug' => '', 'raw' => json_encode($form), 'lang' => 'it']);
    ok(preg_match('/^\.\/\?editor_preview=(u9-[a-f0-9]{24})$/D', $r['url'], $mm) === 1 && $r['langs'] === ['it', 'en', 'pl'], 'indirizzo dell\'anteprima');
    $html = TpsContentEditor::previewFile($tmp . '/private', 9, $mm[1]);
    ok(TpsContentEditor::previewFile($tmp . '/private', 7, $mm[1]) === null && TpsContentEditor::previewFile($tmp . '/private', 9, '../x') === null, 'anteprima solo del proprio utente');
    ok(str_contains($html, '<header>Menu del sito</header>') && str_contains($html, '<footer>Piede</footer>') && str_contains($html, '<title>Zuppa &lt;nuova&gt; | Sito</title>'), 'pagina vera del sito, titolo aggiornato');
    ok(str_contains($html, '>Zuppa &lt;nuova&gt;</h1>') && str_contains($html, '>Per 6 persone<') && str_contains($html, '>1 h 15 min<') && str_contains($html, '>Facile<'), 'campi, formati ed etichette');
    ok(substr_count($html, '<li') === 4 && str_contains($html, '300 g</b> <span>ceci</span></li>') && str_contains($html, 'cipolla</span><span> · <a href="/x/">scheda</a></span>'), 'lista degli ingredienti dal modello, collegamento solo se c\'è la dispensa');
    ok(str_contains($html, '<li id="passo-1">Ammolla.</li><li id="passo-2">Cuoci.</li>') && str_contains($html, '>Niente<'), 'passi numerati e testo per la lista vuota');
    ok(str_contains($html, 'src="/foto/tropea-spiaggia.jpg" alt="Il mare di Tropea"') && !str_contains($html, 'srcset') && !str_contains($html, 'Credito vecchio'), 'foto scelta, senza il credito della foto di prima');
    ok(str_contains($html, '<h2 id="storia">Storia</h2>') && str_contains($html, '<strong>nuovo</strong>') && !str_contains($html, 'Vecchio') && str_contains($html, 'noindex'), 'testo Markdown, niente del contenuto di prima, noindex');
    $r = $edp->handle(['op' => 'preview', 'type' => 'ricette', 'slug' => 'zuppa', 'raw' => json_encode($form), 'lang' => 'en']);
    $html = TpsContentEditor::previewFile($tmp . '/private', 9, substr($r['url'], strlen('./?editor_preview=')));
    ok($r['lang'] === 'en' && str_contains($html, '>New soup</h1>') && str_contains($html, '<span>chickpeas</span>') && str_contains($html, '300 g') && str_contains($html, 'Testo <strong>nuovo</strong>'), 'inglese: campi tradotti, il resto dall\'originale');
    ok(count(glob($tmp . '/private/content/preview/*.html')) === 1, 'una sola anteprima per utente');

    // 7d. indirizzi tradotti (articoli Calabria, dispensa): dal titolo tradotto, a mano, unici per lingua, 301 dal vecchio
    ok(array_column(array_column($c['collections'], null, 'name')['calabria']['fields'], null, 'name')['slug']['i18n'] === true
        && !isset(array_column(array_column($c['collections'], null, 'name')['ricette']['fields'], null, 'name')['slug']), 'campo indirizzo tradotto solo per articoli e dispensa');
    ok(TpsContentEditor::slugify("Przeprowadzka do Kalabrii: co warto wiedzieć?") === 'przeprowadzka-do-kalabrii-co-warto-wiedziec' && TpsContentEditor::slugify("'Nduja, l'Ł") === 'nduja-ll', 'indirizzo dal titolo (accenti e lettere polacche)');
    $art = ['title' => 'Trasferirsi in Calabria', 'description' => 'Guida pratica per chi vuole trasferirsi in Calabria.', 'sezione' => 'vivere', 'published' => '2026-12-01', '_stato' => 'published'];
    $admin->handle(['op' => 'save', 'path' => 'calabria/trasferirsi-in-calabria.json', 'raw' => $raw($art, ['en' => ['title' => 'Moving to Calabria', 'description' => 'A practical guide for moving to Calabria.']])]);
    $tr = $s->translation('calabria', 'trasferirsi-in-calabria', 'en');
    ok(($tr['data']['slug'] ?? null) === 'moving-to-calabria', 'traduzione nuova: indirizzo dal titolo inglese');
    $rd = array_values(array_filter($s->redirects(), fn($r) => $r['type'] === 'calabria'));
    ok($rd === [['type' => 'calabria', 'lang' => 'en', 'from' => 'trasferirsi-in-calabria', 'to' => 'trasferirsi-in-calabria']], '301 dal vecchio indirizzo inglese (slug italiano)');
    $admin->handle(['op' => 'save', 'path' => 'calabria/trasferirsi-in-calabria.json', 'raw' => $raw($art + ['_rev' => $s->get('calabria', 'trasferirsi-in-calabria')['revision']], ['en' => ['title' => 'Moving to Calabria: the guide', 'description' => 'A practical guide for moving to Calabria.', 'slug' => 'moving-to-calabria']])]);
    ok($s->translation('calabria', 'trasferirsi-in-calabria', 'en')['data']['slug'] === 'moving-to-calabria', 'titolo cambiato: l\'indirizzo resta');
    $admin->handle(['op' => 'save', 'path' => 'calabria/trasferirsi-in-calabria.json', 'raw' => $raw($art + ['_rev' => $s->get('calabria', 'trasferirsi-in-calabria')['revision']], ['en' => ['title' => 'Moving to Calabria: the guide', 'description' => 'A practical guide for moving to Calabria.', 'slug' => 'move-to-calabria']])]);
    $rd = array_values(array_filter($s->redirects(), fn($r) => $r['type'] === 'calabria'));
    ok(count($rd) === 2 && in_array(['type' => 'calabria', 'lang' => 'en', 'from' => 'moving-to-calabria', 'to' => 'trasferirsi-in-calabria'], $rd, true), 'indirizzo cambiato a mano: 301 anche dal precedente');
    $art2 = ['title' => 'Vivere in Calabria', 'description' => 'Come si vive davvero in Calabria, mese per mese.', 'sezione' => 'vivere', 'published' => '2026-12-01', '_stato' => 'published'];
    fails(fn() => $admin->handle(['op' => 'save', 'path' => 'calabria/vivere-in-calabria.json', 'raw' => $raw($art2, ['en' => ['title' => 'Living in Calabria', 'description' => 'How life in Calabria really is.', 'slug' => 'move-to-calabria']])]), 'indirizzo già usato in inglese', 'già usato');
    fails(fn() => $admin->handle(['op' => 'save', 'path' => 'calabria/vivere-in-calabria.json', 'raw' => $raw($art2, ['en' => ['title' => 'Living in Calabria', 'description' => 'How life in Calabria really is.', 'slug' => 'Living In Calabria']])]), 'indirizzo scritto male', 'living-in-calabria');
    $admin->handle(['op' => 'save', 'path' => 'calabria/vivere-in-calabria.json', 'raw' => $raw($art2 + ($s->get('calabria', 'vivere-in-calabria') ? ['_rev' => $s->get('calabria', 'vivere-in-calabria')['revision']] : []), ['en' => ['title' => 'Move to Calabria', 'description' => 'How life in Calabria really is.']])]);
    ok($s->translation('calabria', 'vivere-in-calabria', 'en')['data']['slug'] === 'move-to-calabria-2', 'dal titolo, già usato: -2');
    ok(array_column($s->export()['redirects'], 'lang') !== [] && in_array(['type' => 'calabria', 'lang' => 'en', 'from' => 'trasferirsi-in-calabria', 'to' => 'trasferirsi-in-calabria'], $s->export()['redirects'], true), 'redirect nell\'export per la build');
    $r = $admin->handle(['op' => 'save', 'path' => 'calabria/vivere-in-calabria.json', 'raw' => $raw(['title' => 'Mare e montagna', '_rev' => $s->get('calabria', 'vivere-in-calabria')['revision']] + $art2)]);
    ok(str_contains($r['notice'], 'non contiene parole del titolo'), 'avviso SEO: indirizzo senza parole del titolo');

    // 7e. doppione eliminato con rimando: tutti i suoi indirizzi portano alla pagina che resta
    fails(fn() => $admin->handle(['op' => 'delete', 'path' => 'calabria/vivere-in-calabria.json', 'redirect' => 'non-esiste']), 'rimando verso un contenuto inesistente', 'non è un contenuto');
    $r = $admin->handle(['op' => 'delete', 'path' => 'calabria/vivere-in-calabria.json', 'redirect' => 'https://www.upakk.com/calabria/trasferirsi-in-calabria/']);
    $rd = array_values(array_filter($s->redirects(), fn($r) => $r['type'] === 'calabria'));
    ok(str_contains($r['notice'], 'redirect 301') && $s->get('calabria', 'vivere-in-calabria') === null
        && in_array(['type' => 'calabria', 'lang' => '', 'from' => 'vivere-in-calabria', 'to' => 'trasferirsi-in-calabria'], $rd, true)
        && in_array(['type' => 'calabria', 'lang' => 'en', 'from' => 'move-to-calabria-2', 'to' => 'trasferirsi-in-calabria'], $rd, true), 'doppione eliminato: italiano e inglese portano alla pagina che resta');

    // 8. storico e operazioni sconosciute
    ok(count($admin->handle(['op' => 'history', 'path' => 'blog/festa-paese.json'])['history']) >= 3, 'storico delle versioni');
    fails(fn() => $admin->handle(['op' => 'boh']), 'operazione sconosciuta', 'sconosciuta');

    echo "Editor del Core (Decap CMS): ruoli, configurazione dagli schemi, bozze e pubblicazione, traduzioni, revisione, indirizzo 301, programmazione, foto — OK\n";
} finally {
    exec('rm -rf ' . escapeshellarg($tmp));
}
