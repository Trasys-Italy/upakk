<?php
declare(strict_types=1);
// Articoli pubblicati dal Core senza GitHub (segnalazione #204): home con gli ultimi articoli, copertine, costrutti che
// restano ad Astro e riallineamento dal cron. Modelli finti e minimi: l'identità con Astro la provano tests/e2e/pages-identity.mjs
// e, sui contenuti veri di ogni sito, scripts/content-pages-check.php.
require __DIR__ . '/../backend/content/content-core.php';
function ok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }
$tmp = sys_get_temp_dir() . '/tps-lists-' . bin2hex(random_bytes(4));
$put = static function (string $f, string $s) use ($tmp): void { @mkdir(dirname("$tmp/$f"), 0700, true); file_put_contents("$tmp/$f", $s); };
$months = array_fill(0, 12, '{d} mese {y}');
$put('modelli/index.json', json_encode(['format' => 'tps-models', 'version' => 1, 'site' => 'https://www.example.com/', 'env' => 'production', 'langs' => ['it'], 'defaultLang' => 'it',
    'routes' => ['page' => ['it' => '/__tps_slug__/'], 'post' => ['it' => '/blog/__tps_slug__/'], 'blog' => ['it' => '/blog/'], 'home' => ['it' => '/']],
    'homePosts' => 2, 'covers' => ['vecchio' => ['src' => '/c.svg', 'alt' => 'Del progetto']], 'months' => ['it' => $months], 'photos' => []]));
$item = '<li>__tps_post_slug__|<!--C--></li>';
foreach (['home', 'blog'] as $v) {
    $frags = '';
    foreach ([0, 1] as $c) $frags .= "<!--tps:fragment $v:item:draft-0:cover-$c-->" . str_replace('<!--C-->', $c ? '<img src="__tps_post_cover_src__" alt="__tps_post_cover_alt__">' : '', $item) . '<!--tps:/fragment-->';
    $put("modelli/$v/it/vuoto-0/index.html", "$v:<!--tps:posts-->$frags<!--tps:/posts-->");
    $put("modelli/$v/it/vuoto-1/index.html", "$v vuoto");
}
$put('modelli/post/it/mostra-it.video-0.auto-0.noindex-0/index.html', '<h1>__tps_title__</h1><!--tps:body--><!--tps:/body-->');
$put('sito/sitemap.xml', "<?xml version=\"1.0\"?>\n<urlset>\n<url><loc>https://www.example.com/</loc></url>\n</urlset>\n");
$store = contentStore(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]), null, "$tmp/media");
$save = fn(string $slug, string $day, string $body, bool $draft = false) => $store->save('blog', $slug, ['title' => "T & $slug", 'description' => 'D', 'published' => $day, 'author' => 'A', 'draft' => $draft], $body, 'prova', $draft ? 'draft' : 'published');
$make = function () use ($tmp, $store): TpsPagePublisher { $m = new TpsPageModels("$tmp/modelli"); return new TpsPagePublisher($m, new TpsPageGenerator($m, $store), $store, "$tmp/sito", ['blog']); };
$page = fn(string $f): string => (string)@file_get_contents("$tmp/sito/$f");

foreach ([['vecchio', '2026-01-01', 'Ciao.'], ['medio', '2026-01-02', 'Ciao.'], ['nuovo', '2026-01-03', "![Foto \"bella\"](/media/a.webp)\n\nCiao."]] as [$s, $d, $b]) { $save($s, $d, $b); $make()->publish('blog', $s); }
ok($page('index.html') === 'home:<li>nuovo|<img src="/media/a.webp" alt="Foto &#34;bella&#34;"></li><li>medio|</li>', 'home con gli ultimi due articoli: ' . $page('index.html'));
ok(str_contains($page('blog/index.html'), '<li>vecchio|<img src="/c.svg" alt="Del progetto"></li>'), 'copertina del progetto nell\'elenco');
ok(str_contains($page('sitemap.xml'), '/blog/nuovo/</loc>') && str_contains($page('sitemap.xml'), 'example.com/</loc>'), 'sitemap aggiornata');

// un testo che il Core non rende come Astro: nessuna pagina, e nessun collegamento verso un 404
$save('codice', '2026-01-04', "Testo.\n\n```bash\nls\n```");
$why = null;
try { $make()->publish('blog', 'codice'); } catch (TpsMarkdownUnsupported $e) { $why = $e->getMessage(); }
ok($why === 'blog/codice: blocco di codice', 'blocco di codice rifiutato');
$save('altro', '2026-01-05', 'Ciao.'); $make()->publish('blog', 'altro');
foreach (['index.html', 'blog/index.html', 'sitemap.xml'] as $f) ok(!str_contains($page($f), 'codice') && str_contains($page($f), 'altro'), "$f: articolo in attesa di Astro escluso, gli altri no");
// pubblicato da Astro: compare negli elenchi e il Core non lo riscrive
$put('sito/blog/codice/index.html', 'di Astro'); $make()->publishAll();
ok($page('blog/codice/index.html') === 'di Astro' && str_contains($page('blog/index.html'), 'codice') && str_contains($page('sitemap.xml'), '/blog/codice/'), 'pagina di Astro conservata');
// reso diverso in pubblicazione (solo-astro.txt): la pagina resta com'è
$put('modelli/solo-astro.txt', "blog/medio\n"); $put('sito/blog/medio/index.html', 'di Astro'); $make()->publishAll();
ok($page('blog/medio/index.html') === 'di Astro' && $page('blog/vecchio/index.html') !== '', 'solo il contenuto diverso resta ad Astro');

foreach (['casella' => "- [ ] da fare", 'nudo' => 'Vai su https://example.com ora', 'email' => 'Scrivi a info@example.com', 'html' => 'a <b>b</b>', 'relativa' => '![x](foto.webp)', 'entità' => 'a&nbsp;b', 'titolo' => "Titolo\n==="] as $k => $md) ok(TpsMarkdown::unsupported($md) !== null, "costrutto riconosciuto: $k");
foreach (['[info@example.com](mailto:info@example.com) e `<b>`', "Sopra\n\n---\n\nSotto", "1. a\n   - b\n\n2. c", '![Foto](/media/a.webp) e <https://example.com/>', "| a | b |\n|---|---|\n| 1 | 2 |"] as $md) ok(TpsMarkdown::unsupported($md) === null, "costrutto coperto: $md — " . TpsMarkdown::unsupported($md));
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) $f->isDir() ? rmdir((string)$f) : unlink((string)$f);
rmdir($tmp);
echo "Articoli dal Core: home, copertine, costrutti lasciati ad Astro — OK\n";
