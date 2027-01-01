<?php
declare(strict_types=1);
// TPS Newsletter e Social 0.2.0: email del pannello (bozza, prova, invio a blocchi, ferma, elimina), archivio pubblico,
// invio automatico dei nuovi contenuti (sitemap + pagine, primo avvio senza email, attesa, pagina tolta), elenco iscritti.
require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/Auto.php';
function cok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }

$dir = sys_get_temp_dir() . '/tps-nlc-' . bin2hex(random_bytes(4));
$doc = $dir . '/docroot';
mkdir($doc, 0700, true);
$t = ['subject' => 'Conferma', 'hello' => 'Ciao,', 'body' => 'conferma', 'button' => 'Confermo', 'ignore' => 'ignora', 'footer' => 'Titolare srl', 'unsub' => 'Cancellati'];
$cfg = ['dir' => $dir, 'base' => 'https://www.example.test', 'from' => 'info@example.test', 'consent_version' => 'v1', 'brand' => 'Esempio',
    'langs' => ['it', 'en', 'pl'], 'pages' => ['it' => '/newsletter/', 'en' => '/en/newsletter/', 'pl' => '/pl/newsletter/'], 'per_run' => 3,
    'texts' => ['it' => $t, 'en' => ['footer' => 'Owner ltd', 'unsub' => 'Unsubscribe'] + $t, 'pl' => $t],
    'ui' => ['en' => ['online' => 'Read online', 'read' => 'Read', 'archive' => 'Archive']]];
$mails = [];
$now = 1_900_000_000;
$mailer = function (string $to, string $s, string $html, string $text, ?string $unsub) use (&$mails): bool { $mails[] = compact('to', 's', 'html', 'text', 'unsub'); return $to !== 'rotto@b.it'; };
$nl = new TpsNewsletter($cfg, $mailer, function () use (&$now) { return $now; });

// iscritti: 4 confermati (it, en, pl, uno che fallisce), 1 in attesa, 1 cancellato
$add = function (string $email, string $lang, string $status) use ($nl) {
    $nl->db()->prepare("INSERT INTO subscribers (email, lang, status, token, source, created_at, updated_at) VALUES (?, ?, ?, ?, 'home', ?, ?)")
        ->execute([$email, $lang, $status, bin2hex(random_bytes(8)), $nl->now(), $nl->now()]);
};
$add('it@b.it', 'it', 'confirmed'); $add('en@b.it', 'en', 'confirmed'); $add('pl@b.it', 'pl', 'confirmed'); $add('rotto@b.it', 'it', 'confirmed');
$add('attesa@b.it', 'it', 'pending'); $add('via@b.it', 'en', 'unsubscribed');

// 1. editor: testo → HTML sicuro
$html = TpsNewsletter::markdownLite("## Titolo <b>\n\nCiao **mondo** & [link](https://x.test/a?b=1)\nhttps://y.test/z\n\n- uno\n- due\n\n<script>alert(1)</script> [no](javascript:alert(1))");
cok(str_contains($html, '<h2 style="font-size:20px;margin:18px 0 8px">Titolo &lt;b&gt;</h2>') && str_contains($html, '<strong>mondo</strong> &amp;'), 'titolo e grassetto escapati');
cok(str_contains($html, '<a href="https://x.test/a?b=1" style="color:#b3261e;font-weight:bold">link</a>') && str_contains($html, '<a href="https://y.test/z"'), 'link');
cok(str_contains($html, '<ul><li>uno</li><li>due</li></ul>') && !str_contains($html, '<script') && !str_contains($html, 'href="javascript'), 'elenco, niente script');

// 2. bozza manuale: obbligatoria la prima lingua; prova; non va a nessuno finché non si programma
try { $nl->createCampaign('manual', ['en' => 'x'], ['en' => 'y'], 'draft', null, 'op'); cok(false, 'serve la prima lingua'); } catch (InvalidArgumentException) {}
$id = $nl->createCampaign('manual', ['it' => 'Novità', 'en' => 'News'], ['it' => '<p>Ciao</p>', 'en' => '<p>Hello</p>'], 'draft', null, 'mario', null, ['it' => ['subject' => 'Novità', 'body' => 'Ciao']]);
cok(is_int($id) && $nl->campaign($id)['status'] === 'draft', 'bozza');
cok($nl->processQueue()['sent'] === 0 && $mails === [], 'la bozza non parte');
cok($nl->testCampaign($id, 'en') && $mails[0]['to'] === 'info@example.test' && $mails[0]['s'] === '[PROVA] News' && $mails[0]['unsub'] === null, 'prova al mittente');
$mails = [];
$nl->updateDraft($id, ['it' => 'Novità di dicembre'], ['it' => '<p>Ciao a tutti</p>'], ['it' => ['subject' => 'Novità di dicembre', 'body' => 'Ciao a tutti']]);
cok($nl->campaign($id)['subject'] === ['it' => 'Novità di dicembre'] && $nl->campaign($id)['source']['it']['body'] === 'Ciao a tutti', 'modifica della bozza');

// 3. invio a blocchi (per_run 3): ogni confermato una volta, nella sua lingua (fallback italiano), con cancellazione
$nl->schedule($id);
$r1 = $nl->processQueue();
cok($r1['sent'] + $r1['failed'] === 3 && $nl->campaign($id)['status'] === 'sending', 'primo blocco');
$r2 = $nl->processQueue();
cok($r2['sent'] + $r2['failed'] === 1 && $r2['done'] === [$id], 'secondo blocco e fine');
$c = $nl->campaign($id);
cok($c['status'] === 'sent' && (int)$c['recipients'] === 3 && (int)$c['failed'] === 1 && $c['sent_at'] !== null, 'inviata, 3 consegnate e 1 non riuscita');
cok(count($mails) === 4 && count(array_unique(array_column($mails, 'to'))) === 4 && !in_array('attesa@b.it', array_column($mails, 'to'), true) && !in_array('via@b.it', array_column($mails, 'to'), true), 'solo confermati, una volta');
$en = array_values(array_filter($mails, fn($m) => $m['to'] === 'en@b.it'))[0];
cok($en['s'] === 'Novità di dicembre' && str_contains($en['html'], 'Ciao a tutti') && str_contains((string)$en['unsub'], 'action=unsubscribe&t=') && str_contains($en['html'], 'action=leggi&amp;n=' . $c['public_id']), 'traduzione mancante → italiano, link di cancellazione e leggi online');
cok($nl->processQueue()['sent'] === 0 && count($mails) === 4, 'nessun doppio invio');
cok($nl->sends()[0]['subject'] === 'Novità di dicembre', 'registrata negli invii');

// 4. archivio pubblico: solo inviate, senza link personali; pagina elenco
$mails = [];
$leggi = tpsNewsletterHandle($nl, ['method' => 'GET', 'get' => ['action' => 'leggi', 'n' => $c['public_id'], 'l' => 'en'], 'post' => [], 'token' => null, 'body' => '', 'ip' => '']);
cok($leggi['code'] === 200 && str_contains($leggi['html'], 'Ciao a tutti') && !str_contains($leggi['html'], 'unsubscribe') && str_contains($leggi['html'], 'Archivio newsletter'), 'leggi online senza cancellazione personale');
cok(tpsNewsletterHandle($nl, ['method' => 'GET', 'get' => ['action' => 'leggi', 'n' => 'zz'], 'post' => [], 'token' => null, 'body' => '', 'ip' => ''])['code'] === 404, 'identificativo non valido');
$draft = $nl->createCampaign('manual', ['it' => 'Segreta'], ['it' => '<p>x</p>'], 'draft', null, 'op');
cok($nl->publicCampaign($nl->campaign($draft)['public_id']) === null, 'bozze mai pubbliche');
$arch = tpsNewsletterHandle($nl, ['method' => 'GET', 'get' => ['action' => 'archivio', 'l' => 'it'], 'post' => [], 'token' => null, 'body' => '', 'ip' => '']);
cok($arch['code'] === 200 && str_contains($arch['html'], 'Novità di dicembre') && !str_contains($arch['html'], 'Segreta') && str_contains($arch['html'], 'noindex'), 'archivio');

// 5. ferma ed elimina
$s2 = $nl->createCampaign('manual', ['it' => 'Due'], ['it' => '<p>2</p>'], 'draft', null, 'op');
$nl->schedule($s2, gmdate('Y-m-d\TH:i:s\Z', $now + 3600));
cok($nl->processQueue()['sent'] === 0, 'programmata nel futuro: non parte');
$nl->stop($s2, 'fermata');
cok($nl->campaign($s2)['status'] === 'stopped', 'fermata');
$nl->deleteDraft($s2); $nl->deleteDraft($draft);
cok($nl->campaign($s2) === null, 'eliminata');
try { $nl->deleteDraft($id); cok(false, 'inviata non eliminabile'); } catch (RuntimeException) {}
try { $nl->updateDraft($id, ['it' => 'x'], ['it' => 'y'], []); cok(false, 'inviata non modificabile'); } catch (RuntimeException) {}

// 6. iscritti: filtri, ricerca (caratteri speciali), pagine
$r = $nl->subscribers(['status' => 'confirmed']);
cok($r['total'] === 4 && $r['pages'] === 1, 'filtro stato');
cok($nl->subscribers(['q' => 'EN@'])['total'] === 1 && $nl->subscribers(['q' => '%'])['total'] === 0 && $nl->subscribers(['q' => '_'])['total'] === 0, 'ricerca, jolly neutralizzati');
cok($nl->subscribers(['lang' => 'en'])['total'] === 2 && $nl->subscribers(['lang' => 'xx'])['total'] === 6, 'filtro lingua');
for ($i = 0; $i < 60; $i++) $add("tanti$i@b.it", 'it', 'pending');
$p2 = $nl->subscribers(['page' => 2]);
cok($p2['pages'] === 2 && count($p2['rows']) === 16 && $p2['page'] === 2 && $nl->subscribers(['page' => 99])['page'] === 2, 'pagine');

// 7. invio automatico dei nuovi contenuti
$page = function (string $path, string $title, string $type, string $schema, array $alts, string $img = '') use ($doc) {
    @mkdir($doc . $path, 0700, true);
    $links = ''; foreach ($alts as $l => $p) $links .= '<link rel="alternate" hreflang="' . $l . '" href="https://www.example.test' . $p . '">';
    file_put_contents($doc . $path . 'index.html', '<html><head><meta property="og:title" content="' . htmlspecialchars($title) . ' | Esempio"><meta property="og:description" content="Descrizione di ' . htmlspecialchars($title) . '">'
        . '<meta property="og:type" content="' . $type . '"><meta property="og:url" content="https://www.example.test' . $path . '"><meta property="og:image" content="https://www.example.test/og.png">' . $links
        . '<script type="application/ld+json">{"@type":"' . $schema . '"' . ($img && !str_starts_with($img, '/') ? ',"image":["' . $img . '"]' : '') . '}</script></head><body><header><img src="/logo.png"></header><main><img src="/illustrazione.svg">'
        . ($img && str_starts_with($img, '/') ? '<figure><picture><img src="' . $img . '" alt=""></picture></figure>' : '') . '</main></body></html>');
};
$sitemap = function (array $paths) use ($doc) {
    file_put_contents($doc . '/sitemap.xml', '<urlset>' . implode('', array_map(fn($p) => '<url><loc>https://www.example.test' . $p . '</loc></url>', $paths)) . '</urlset>');
};
$auto = new TpsNewsletterAuto($nl, ['docroot' => $doc, 'delay_hours' => 2, 'title_suffix' => ' | Esempio',
    'prefixes' => ['ricette' => ['it' => 'Nuova ricetta', 'en' => 'New recipe'], 'calabria' => ['it' => 'Calabria']], 'subject' => ['it' => '%s: %s', 'en' => '%s — %s'], 'outro' => ['it' => 'Rispondi pure.']]);
cok($auto->run()['skipped'] === 'sitemap assente', 'senza sitemap non fa nulla');
$page('/ricette/vecchia/', 'Vecchia', 'article', 'Recipe', ['it' => '/ricette/vecchia/']);
$page('/calabria/storia/', 'Storia', 'website', 'CollectionPage', ['it' => '/calabria/storia/']);
$sitemap(['/', '/ricette/', '/ricette/vecchia/', '/calabria/storia/']);
$a0 = $auto->run();
cok($a0['seeded'] === 1 && $a0['new'] === [] && $nl->campaigns(null, 50) !== [] && count($nl->campaigns('scheduled')) === 0, 'primo avvio: contenuti esistenti registrati, nessuna email');
// nuovo contenuto con traduzione inglese, un indice nuovo (non è un contenuto) e un tipo non configurato
$page('/ricette/nuova/', 'Fileja & nduja', 'article', 'Recipe', ['it' => '/ricette/nuova/', 'en' => '/en/recipes/new/', 'pl' => '/pl/przepisy/manca/'], 'https://www.example.test/foto/fileja.jpg');
$page('/en/recipes/new/', 'Fileja with nduja', 'article', 'Recipe', ['it' => '/ricette/nuova/', 'en' => '/en/recipes/new/']);
$page('/calabria/percorsi/', 'Percorsi', 'website', 'CollectionPage', []);
$page('/pagine/chi-siamo/', 'Chi siamo', 'article', 'Article', []);
$sitemap(['/', '/ricette/vecchia/', '/ricette/nuova/', '/en/recipes/new/', '/calabria/storia/', '/calabria/percorsi/', '/pagine/chi-siamo/']);
$a1 = $auto->run();
cok($a1['new'] === ['/ricette/nuova/'], 'solo il nuovo contenuto');
cok($auto->run()['new'] === [], 'una sola volta');
$ac = $nl->campaigns('scheduled')[0];
cok($ac['kind'] === 'auto' && $ac['ref'] === 'page:/ricette/nuova/' && $ac['send_after'] === gmdate('Y-m-d\TH:i:s\Z', $now + 7200), 'programmata dopo 2 ore');
cok($ac['subject'] === ['it' => 'Nuova ricetta: Fileja & nduja', 'en' => 'New recipe — Fileja with nduja'], 'oggetto per lingua, senza suffisso del sito; polacco assente → italiano');
cok(str_contains($ac['body']['it'], 'src="https://www.example.test/foto/fileja.jpg"') && str_contains($ac['body']['it'], 'Fileja &amp; nduja') && str_contains($ac['body']['it'], 'utm_source=newsletter&amp;utm_medium=email&amp;utm_campaign=ricette-nuova') && str_contains($ac['body']['it'], 'Rispondi pure.'), 'modello articolo con foto, link tracciato e chiusura');
cok(str_contains($ac['body']['en'], 'https://www.example.test/en/recipes/new/?utm_source') && str_contains($ac['body']['en'], '>Read →<'), 'versione inglese punta alla pagina inglese');
$mails = [];
cok($nl->processQueue()['sent'] === 0, 'non parte prima delle 2 ore');
$now += 7201;
$nl->processQueue(10);
$got = array_column($mails, 's', 'to');
cok(($got['en@b.it'] ?? '') === 'New recipe — Fileja with nduja' && ($got['pl@b.it'] ?? '') === 'Nuova ricetta: Fileja & nduja' && $nl->campaign($ac['id'])['status'] === 'sent', 'dopo 2 ore parte, ognuno nella sua lingua');
// contenuto pubblicato e poi tolto durante l'attesa
$page('/calabria/tolto/', 'Tolto', 'article', 'Article', []);
$sitemap(['/ricette/vecchia/', '/ricette/nuova/', '/calabria/tolto/']);
cok($auto->run()['new'] === ['/calabria/tolto/'], 'nuovo articolo Calabria');
unlink($doc . '/calabria/tolto/index.html');
$r = $auto->run();
$tc = $nl->campaign($r['stopped'][0] ?? 0);
cok($tc !== null && $tc['status'] === 'stopped' && str_contains((string)$tc['note'], 'non più online'), 'pagina tolta: invio fermato');
// sezione spostata (/calabria/ → /blog/): gli articoli già noti non ripartono, l'email già programmata resta valida
$page('/calabria/attesa/', 'In attesa', 'article', 'Article', []);
$sitemap(['/ricette/vecchia/', '/ricette/nuova/', '/calabria/attesa/']);
cok($auto->run()['new'] === ['/calabria/attesa/'], 'articolo programmato prima dello spostamento');
unlink($doc . '/calabria/attesa/index.html');
$page('/blog/attesa/', 'In attesa', 'article', 'Article', []);
$page('/blog/nuovo/', 'Nuovo', 'article', 'Article', []);
$sitemap(['/ricette/vecchia/', '/ricette/nuova/', '/blog/attesa/', '/blog/nuovo/']);
$moved = new TpsNewsletterAuto($nl, ['docroot' => $doc, 'prefixes' => ['ricette' => ['it' => 'Nuova ricetta'], 'blog' => ['it' => 'Articolo']], 'moved' => ['calabria' => 'blog']]);
$m = $moved->run();
cok($m['new'] === ['/blog/nuovo/'] && $m['stopped'] === [], 'spostamento: email solo per l\'articolo davvero nuovo');
$refs = array_column($nl->campaigns('scheduled'), 'ref');
sort($refs);
cok($refs === ['page:/blog/attesa/', 'page:/blog/nuovo/'] && $moved->run()['new'] === [], 'l\'email in attesa segue il nuovo indirizzo');
cok($nl->meta('auto_last_run') !== null, 'ora dell\'ultimo controllo');
$page('/ricette/con-foto/', 'Con foto', 'article', 'Recipe', [], '/foto/sardella.jpg');
$page('/ricette/senza-foto/', 'Senza foto', 'article', 'Recipe', []);
cok($auto->page('/ricette/con-foto/')['langs']['it']['image'] === 'https://www.example.test/foto/sardella.jpg', 'foto del contenuto dentro <main> (non logo, non svg)');
cok($auto->page('/ricette/senza-foto/')['langs']['it']['image'] === 'https://www.example.test/og.png', 'senza foto: immagine di condivisione');

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); rmdir($dir);
echo "newsletter campagne, archivio e invio automatico OK\n";
