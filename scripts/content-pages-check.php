<?php
declare(strict_types=1);
// Prova "HTML identico" sul sito vero, prima di ogni pubblicazione: il Core rigenera in una cartella di prova le pagine dei
// tipi accesi in content-schemas/types.json ("core_pages") e le confronta byte per byte con quelle costruite da Astro
// (pagine dei contenuti, elenco del blog, home con gli ultimi articoli, sitemap). Docs: docs/tps/EDITOR-FASE2.md.
//   php scripts/content-pages-check.php <dist con TPS_MODELS=1> <content-export.json>
// Un singolo contenuto reso in modo diverso va in _tps/modelli/solo-astro.txt: la sua pagina resta quella di Astro.
// Uscita 0 = pronte; 1 = modelli mancanti, oppure elenco, home o sitemap diversi (chi pubblica toglie i modelli: resta la
// pubblicazione via GitHub). Con --severo anche un solo contenuto diverso è un errore (CI).
require dirname(__DIR__) . '/backend/content/content-core.php';
[, $dist, $exportFile] = $argv + [1 => '', 2 => ''];
$strict = in_array('--severo', $argv, true);
@unlink("$dist/_tps/modelli/solo-astro.txt");
$work = sys_get_temp_dir() . '/tps-pages-check-' . bin2hex(random_bytes(4));
$fail = function (string $m): never { fwrite(STDERR, "FAIL: $m\n"); exit(1); };
mkdir("$work/sito", 0700, true);
mkdir("$work/plugins/prova", 0700, true);
register_shutdown_function(static function () use ($work) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) $f->isDir() ? rmdir((string)$f) : unlink((string)$f);
    rmdir($work);
});
$export = json_decode((string)file_get_contents($exportFile), true, 64, JSON_THROW_ON_ERROR);
$store = contentStore(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]), null, "$work/media");
$r = $store->import($export);
if ($r['errors']) $fail(implode("\n", $r['errors']));
// Foto caricate e loro varianti (images.variants): file segnaposto, perché il Core le riscopre dal disco come sul server.
file_put_contents("$work/plugins/prova/twc-plugin.json", json_encode(['id' => 'prova', 'capabilities' => ['images.variants']]));
file_put_contents("$work/plugin-runtime.json", json_encode(['plugins' => ['prova' => ['enabled' => true]]]));
chmod("$work/plugin-runtime.json", 0600);
TpsImageVariants::configure($work, "$work/plugins");
$media = [];
foreach ($export['media'] ?? [] as $m) {
    $media[$m['id']] = ['kind' => $m['kind'], 'src' => $m['src'], 'alt' => $m['alt'], 'width' => (int)($m['width'] ?? 0), 'height' => (int)($m['height'] ?? 0)];
    foreach ([['src' => $m['src']], ...($m['srcset'] ?? []), ...($m['avif'] ?? [])] as $i => $v) {
        if (!preg_match('~^/media/[A-Za-z0-9/_.-]+$~D', $v['src']) || str_contains($v['src'], '..')) continue;
        @mkdir(dirname($work . $v['src']), 0700, true);
        file_put_contents($work . $v['src'], 'x');
        if ($i === 0) touch($work . $v['src'], time() - 60);
    }
}
try { $models = new TpsPageModels("$dist/_tps/modelli"); } catch (Throwable $e) { $fail($e->getMessage()); }
$types = TpsPagePublisher::enabledTypes(contentConfig()['core_pages'], (string)$models->index['env']);
if (!$types) { echo "Nessun tipo pubblicato dal Core: niente da provare\n"; exit(0); }
$gen = new TpsPageGenerator($models, $store, $media);
$pub = new TpsPagePublisher($models, $gen, $store, "$work/sito", $types);
$astro = static fn(string $p): string => (string)@file_get_contents($dist . $p . 'index.html');
$diff = static function (string $p, string $want, string $got): string {
    $n = strspn($want ^ $got, "\0");
    return "$p diversa al byte $n\n  Astro: " . substr($want, max(0, $n - 120), 280) . "\n  Core:  " . substr($got, max(0, $n - 120), 280);
};
// 1) ogni contenuto, da solo
$only = []; $bad = []; $pages = 0;
foreach ($types as $t) foreach ($store->list($t) as $c) foreach ($models->index['langs'] as $l) {
    $v = $t === 'pages' ? $gen->pageView($c['slug'], $l) : $gen->postView($c['slug'], $l);
    $want = $astro($p = $pub->path($t, $c['slug'], $l));
    if ($v === null) { if ($want !== '') $bad[] = "$p: Astro la pubblica, il Core no"; continue; }
    if ($why = $gen->unsupported($v)) { echo "$p resta ad Astro: $why\n"; $only[] = null; }
    elseif (($got = $gen->render($v, $l)) !== $want) { $only[] = "$t/{$c['slug']}"; fwrite(STDERR, $diff($p, $want, $got) . "\n\n"); if ($strict) $bad[] = "$p diversa"; }
    else { $pages++; continue; }
    @mkdir("$work/sito$p", 0700, true);
    file_put_contents("$work/sito{$p}index.html", $want);
}
if ($list = array_unique(array_filter($only))) file_put_contents("$dist/_tps/modelli/solo-astro.txt", implode("\n", $list) . "\n");
// 2) il sito intero: elenchi e sitemap (senza le righe dei contenuti del Core: le deve rimettere lui)
$site = rtrim((string)$models->index['site'], '/');
$own = [];
foreach ($types as $t) foreach ($store->list($t) as $c) foreach ($models->index['langs'] as $l) $own["<url><loc>$site" . $pub->path($t, $c['slug'], $l) . '</loc>'] = true;
$lines = static fn(string $f): array => explode("\n", (string)file_get_contents($f));
$sitemap = $lines("$dist/sitemap.xml");
file_put_contents("$work/sito/sitemap.xml", implode("\n", array_filter($sitemap, fn($x) => !preg_match('~^<url><loc>[^<]+</loc>~', $x, $m) || !isset($own[$m[0]]))));
foreach ($pub->publishAll()['written'] as $p) if (($want = $astro($p)) !== ($got = (string)file_get_contents("$work/sito{$p}index.html"))) $bad[] = $diff($p, $want, $got);
$got = $lines("$work/sito/sitemap.xml"); sort($got); sort($sitemap);
if ($got !== $sitemap) $bad[] = 'sitemap diversa: ' . implode(' ', array_slice([...array_diff($got, $sitemap), ...array_diff($sitemap, $got)], 0, 3));
if ($bad) $fail(count($bad) . " differenze\n" . implode("\n\n", array_slice($bad, 0, 4)));
echo 'Pagine del Core (' . implode(', ', $types) . "): $pages identiche ad Astro, " . count($only) . " lasciate ad Astro; elenchi e sitemap identici\n";
