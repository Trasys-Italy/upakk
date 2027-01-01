<?php
declare(strict_types=1);
// TPS Image Optimizer: runtime, varianti (editor ed e-commerce), contratto images.variants del Core, servizio subito dopo
// il caricamento, varianti orfane, scadenze, regole Google sulle pagine, pannello e azioni.
$repo = dirname(__DIR__, 4);
require $repo . '/backend/plugin-runtime.php';
require $repo . '/backend/image-variants.php';
function iok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }
function itmp(string $p): string { $d = sys_get_temp_dir() . '/' . $p . bin2hex(random_bytes(4)); mkdir($d, 0700, true); return realpath($d); }
/** Foto di prova: JPG o PNG (con trasparenza) di w×h con un po' di dettaglio, perché la compressione sia realistica. */
function iphoto(string $file, int $w, int $h, string $type = 'jpg'): void
{
    @mkdir(dirname($file), 0755, true);
    $im = imagecreatetruecolor($w, $h);
    if ($type === 'png') { imagealphablending($im, false); imagesavealpha($im, true); imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127)); imagealphablending($im, true); }
    for ($i = 0; $i < 400; $i++) imagefilledellipse($im, random_int(0, $w), random_int(0, $h), random_int(10, 200), random_int(10, 200), imagecolorallocatealpha($im, random_int(0, 255), random_int(0, 255), random_int(0, 255), $type === 'png' ? 40 : 0));
    $type === 'png' ? imagepng($im, $file, 6) : imagejpeg($im, $file, 92);
    imagedestroy($im);
}

iok(trim((string)@file_get_contents(dirname(__DIR__) . '/.htaccess')) === 'Require all denied', 'cartella del plugin mai raggiungibile dal web (.htaccess, richiesto dal pacchetto di pubblicazione)');
$home = itmp('tps-img-');
$priv = $home . '/upakk-private/production'; mkdir($priv, 0700, true);
$site = $home . '/site';
$core = $site . '/backend/plugins'; mkdir($core, 0755, true);
copy($repo . '/backend/image-variants.php', $site . '/backend/image-variants.php');
$src = dirname(__DIR__);
$dst = $core . '/tps-image-optimizer';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
    $rel = substr($f->getPathname(), strlen($src) + 1);
    if (str_starts_with($rel, 'tests') || str_ends_with($rel, '.md')) continue; // come il workflow di pubblicazione
    $t = $dst . '/' . $rel; $f->isDir() ? mkdir($t, 0755, true) : (is_dir(dirname($t)) || mkdir(dirname($t), 0755, true)) && copy($f->getPathname(), $t);
}
file_put_contents($dst . '/.twc-files.json', json_encode(['files' => TwcRuntime::hashTree($dst)]));
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$rt = fn() => new TwcRuntime($priv, $core, $pdo, '0.2.0', ['login', 'logout']);

// ---------------------------------------------------------------- foto di prova
$m = $site . '/media/2026/12';
iphoto("$m/fileja-a1b2c3.jpg", 2000, 1333);
iphoto("$m/logo-d4e5f6.png", 1000, 800, 'png');
iphoto("$m/piccola-0a0b0c.jpg", 300, 200);
iphoto("$priv/catalog/media/nduja-0123456789ab.jpg", 1600, 1600);
iphoto("$site/foto/mare.jpg", 1400, 933);
iphoto("$site/foto/mare-480.webp", 10, 10); // finta variante della build (solo nome)
iphoto("$site/backend/plugins/x.jpg", 900, 600);  // mai letta
iphoto("$site/media/.nascosta.jpg", 900, 600);    // mai letta
symlink("$m/fileja-a1b2c3.jpg", "$m/collegamento.jpg"); // mai seguita
$hashes = ['f' => hash_file('sha256', "$m/fileja-a1b2c3.jpg"), 'p' => hash_file('sha256', "$m/logo-d4e5f6.png"), 'c' => hash_file('sha256', "$priv/catalog/media/nduja-0123456789ab.jpg")];

// ---------------------------------------------------------------- Core senza plugin: nessuna variante
TpsImageVariants::configure($priv, $core);
iok(!TpsImageVariants::active(), 'plugin spento: il Core non usa varianti');
iok(TpsImageVariants::forUrl("$m/fileja-a1b2c3.jpg", '/media/2026/12/fileja-a1b2c3.jpg') === [], 'nessuna variante senza plugin');

// ---------------------------------------------------------------- attivazione
$r = $rt(); $r->boot();
iok(($r->plugins['tps-image-optimizer']['status'] ?? '') === 'disabled', 'scoperto e spento');
$r->activate('tps-image-optimizer');
$r = $rt(); iok($r->boot() === [], 'caricato senza problemi');
iok(isset($r->sections['p-tps-image-optimizer-foto']) && $r->sections['p-tps-image-optimizer-foto']['permission'] === 'images.configure', 'sezione tecnica');
iok($r->actions['img_run']['reauth'] === false && isset($r->actions['img_settings'], $r->actions['img_fix']), 'azioni, pulsante Correggi errore incluso');
iok(isset($r->services['images.optimize'], $r->services['images.summary']), 'servizi');
TpsImageVariants::configure($priv, $core);
iok(TpsImageVariants::active() && TpsImageVariants::providers($priv, $core) === ['tps-image-optimizer'], 'capacità images.variants riconosciuta dal Core');

$o = new TpsImgOptimizer(new TpsImgDb($pdo, fn(string $n) => 'twc_p_tps_image_optimizer_' . $n), $priv . '/plugin-data/tps-image-optimizer', $dst);
iok($o->settings()['docroot'] === $site, 'cartella del sito ricavata dal percorso del plugin');
iok($o->types() === ['webp'] || $o->types() === ['avif', 'webp'], 'formati scrivibili: almeno WebP');
$hasAvif = in_array('avif', $o->types(), true);

// scansione: niente /backend/, file nascosti, collegamenti, varianti
$siteFiles = iterator_to_array($o->originals('site'), false);
iok(in_array("$site/foto/mare.jpg", $siteFiles, true) && !in_array("$site/foto/mare-480.webp", $siteFiles, true), 'build: originale sì, variante no');
iok(!array_filter($siteFiles, fn($f) => str_contains($f, '/backend/') || str_contains($f, '/media/')), 'build: niente /backend/ né /media/');
$mediaFiles = iterator_to_array($o->originals('media'), false);
iok(count($mediaFiles) === 3 && !array_filter($mediaFiles, fn($f) => str_contains($f, 'collegamento') || str_contains($f, 'nascosta')), 'media: niente collegamenti né file nascosti');

// ---------------------------------------------------------------- scadenza già passata: tutto in coda
$msg = $o->job('optimize', microtime(true) - 1);
iok(str_contains($msg, 'in coda'), 'scadenza: le foto restano in coda (' . $msg . ')');
iok(!is_file("$m/fileja-a1b2c3-480.webp"), 'scadenza: nessuna variante');

// ---------------------------------------------------------------- cron: varianti create
$r = $rt(); $r->boot();
$out = $r->runCron(time());
iok(($out['tps-image-optimizer:optimize'] ?? '') === 'ok' && ($out['tps-image-optimizer:nightly'] ?? '') === 'ok', 'cron: ' . json_encode($out));
foreach ([480, 800, 1200, 1600] as $w) {
    iok(is_file("$m/fileja-a1b2c3-$w.webp"), "variante $w WebP");
    $i = getimagesize("$m/fileja-a1b2c3-$w.webp");
    iok($i[0] === $w && $i[1] === (int)round(1333 * $w / 2000) && $i[2] === IMAGETYPE_WEBP, "misure della variante $w");
    iok(!$hasAvif || is_file("$m/fileja-a1b2c3-$w.avif"), "variante $w AVIF se disponibile");
}
iok(!is_file("$m/fileja-a1b2c3-2000.webp") && !is_file("$m/fileja-a1b2c3-2400.webp"), 'mai più larga dell\'originale');
iok(filesize("$m/fileja-a1b2c3-800.webp") < filesize("$m/fileja-a1b2c3.jpg") / 2, 'WebP 800 molto più leggero del JPG');
iok(is_file("$m/logo-d4e5f6-480.webp") && is_file("$m/logo-d4e5f6-800.webp") && !is_file("$m/logo-d4e5f6-1200.webp"), 'PNG 1000 px: 480 e 800');
$lp = imagecreatefromwebp("$m/logo-d4e5f6-480.webp");
iok((imagecolorat($lp, 0, 0) >> 24 & 0x7F) > 0 || (imagecolorat($lp, 479, 383) >> 24 & 0x7F) > 0, 'PNG con trasparenza: WebP con alfa');
imagedestroy($lp);
iok(!glob("$m/piccola-0a0b0c-*"), 'foto più stretta di 480 px: nessuna variante');
iok(is_file("$priv/catalog/media/nduja-0123456789ab-1200.webp") && !is_file("$priv/catalog/media/nduja-0123456789ab-1600.webp"), 'e-commerce: varianti più strette dell\'originale');
iok((fileperms("$priv/catalog/media/nduja-0123456789ab-800.webp") & 0777) === (fileperms("$priv/catalog/media/nduja-0123456789ab.jpg") & 0777), 'e-commerce: stessi permessi dell\'originale');
iok(!glob("$site/foto/mare-800*") && !glob("$site/backend/plugins/x-*"), 'build e /backend/: nessuna variante creata');
iok(hash_file('sha256', "$m/fileja-a1b2c3.jpg") === $hashes['f'] && hash_file('sha256', "$m/logo-d4e5f6.png") === $hashes['p'] && hash_file('sha256', "$priv/catalog/media/nduja-0123456789ab.jpg") === $hashes['c'], 'originali intatti');
iok(!glob("$m/.tps-img-*") && !glob("$priv/catalog/media/.tps-img-*"), 'nessun file temporaneo rimasto');

// indice e totali
$t = $o->totals();
iok(($t['media']['files'] ?? 0) === 3 && ($t['catalog']['files'] ?? 0) === 1 && ($t['site']['files'] ?? 0) >= 1, 'indice per area: ' . json_encode($t));
iok($t['media']['saved'] > 0 && $t['media']['pending'] === 0 && $t['media']['errors'] === 0, 'risparmio e nessuna coda');
$rows = array_column($o->heaviest(20), null, 'path');
iok($rows['/media/2026/12/fileja-a1b2c3.jpg']['status'] === 'ok' && $rows['/media/2026/12/piccola-0a0b0c.jpg']['status'] === 'small' && $rows['/foto/mare.jpg']['status'] === 'build', 'stati nell\'indice');

// secondo giro: nulla da fare
$before = filemtime("$m/fileja-a1b2c3-800.webp");
iok(str_starts_with($o->job('optimize'), '0 foto lavorate'), 'secondo giro: nulla da rifare');
clearstatcache(); iok(filemtime("$m/fileja-a1b2c3-800.webp") === $before, 'varianti non riscritte');

// ---------------------------------------------------------------- contratto del Core
TpsImageVariants::configure($priv, $core);
$v = TpsImageVariants::forUrl("$m/fileja-a1b2c3.jpg", '/media/2026/12/fileja-a1b2c3.jpg');
iok(array_column($v['srcset'], 'w') === [480, 800, 1200, 1600] && $v['srcset'][0]['src'] === '/media/2026/12/fileja-a1b2c3-480.webp', 'Core: srcset WebP dalle varianti vere');
iok($hasAvif ? count($v['avif'] ?? []) === 4 : !isset($v['avif']), 'Core: AVIF solo se esiste');
iok(TpsImageVariants::srcset($v['srcset']) === '/media/2026/12/fileja-a1b2c3-480.webp 480w, /media/2026/12/fileja-a1b2c3-800.webp 800w, /media/2026/12/fileja-a1b2c3-1200.webp 1200w, /media/2026/12/fileja-a1b2c3-1600.webp 1600w', 'Core: attributo srcset');
iok(TpsImageVariants::isVariant("$m/fileja-a1b2c3-800.webp") && !TpsImageVariants::isVariant("$m/fileja-a1b2c3.jpg"), 'Core: riconosce le varianti');

// originale cambiato (più recente): varianti superate → il Core non le usa, il cron le rifà
touch("$m/fileja-a1b2c3.jpg", time() + 5); clearstatcache();
iok(TpsImageVariants::files("$m/fileja-a1b2c3.jpg") === [], 'Core: varianti più vecchie dell\'originale ignorate');
iok($o->needsWork("$m/fileja-a1b2c3.jpg"), 'originale più recente: da rifare');
$o->job('optimize');
clearstatcache();
iok(count(TpsImageVariants::files("$m/fileja-a1b2c3.jpg")['webp'] ?? []) === 4, 'varianti rifatte dall\'originale');

// variante vuota (scrittura interrotta): ignorata e rifatta
file_put_contents("$m/fileja-a1b2c3-480.webp", '');
iok(array_column(TpsImageVariants::files("$m/fileja-a1b2c3.jpg")['webp'], 'w') === [800, 1200, 1600], 'Core: variante vuota esclusa dal srcset');
$o->job('optimize'); clearstatcache();
iok(filesize("$m/fileja-a1b2c3-480.webp") > 0, 'variante vuota rifatta');

// ---------------------------------------------------------------- servizio subito dopo il caricamento
iphoto("$m/nuova-abcdef.jpg", 1300, 900);
TpsImageVariants::notify($r, "$m/nuova-abcdef.jpg");
iok(is_file("$m/nuova-abcdef-1200.webp") && is_file("$m/nuova-abcdef-480.webp"), 'servizio images.optimize: varianti subito');
iphoto("$home/fuori.jpg", 1300, 900);
iok($o->optimizeNow("$home/fuori.jpg")['error'] === 'file fuori dalle cartelle gestite' && !glob("$home/fuori-*"), 'servizio: niente fuori dalle aree');
iok($o->optimizeNow("$site/foto/mare.jpg")['error'] === 'file fuori dalle cartelle gestite', 'servizio: la build non si tocca');
TpsImageVariants::notify(null, "$m/nuova-abcdef.jpg"); // senza runtime: nessun errore

// ---------------------------------------------------------------- foto cancellata: varianti orfane via
unlink("$m/nuova-abcdef.jpg");
iok(count($o->orphans('media')) >= 2, 'varianti orfane trovate');
$msg = $o->job('optimize');
iok(!glob("$m/nuova-abcdef-*") && str_contains($msg, 'orfane'), 'varianti orfane cancellate');
iok(!isset(array_column($o->heaviest(50), null, 'path')['/media/2026/12/nuova-abcdef.jpg']), 'foto cancellata tolta dall\'indice');
file_put_contents("$m/scritta-a-mano-800.webp", 'x'); // nome non del Core: mai toccato
$o->job('optimize');
iok(is_file("$m/scritta-a-mano-800.webp"), 'file con nome simile ma non del Core: non cancellato');
iok(TpsImageVariants::remove("$priv/catalog/media/nduja-0123456789ab.jpg") >= 3 && !glob("$priv/catalog/media/nduja-0123456789ab-*"), 'Core: varianti cancellate con la foto');

// ---------------------------------------------------------------- memoria
iok(!TpsImgEncoder::fits(9000, 9000, 1600), 'foto da 81 MP rifiutata');
iok(TpsImgEncoder::widthsFor(1000, [480, 800, 1200, 1600]) === [480, 800], 'larghezze più strette dell\'originale');

// ---------------------------------------------------------------- regole Google sulle pagine
iphoto("$site/foto/pesante.jpg", 2400, 1600);
$bigJpg = "$site/foto/pesante.jpg";
while (filesize($bigJpg) < 260 * 1024) { iphoto($bigJpg, 2400, 1600); $im = imagecreatefromjpeg($bigJpg); imagejpeg($im, $bigJpg, 100); imagedestroy($im); }
$pageHtml = fn(string $main) => '<!doctype html><html><head><title>x</title></head><body><header><img src="/brand/logo.svg" alt="uPakk" width="120" height="40"></header><main>' . $main . '</main></body></html>';
@mkdir("$site/brand", 0755, true); file_put_contents("$site/brand/logo.svg", '<svg xmlns="http://www.w3.org/2000/svg"/>');
@mkdir("$site/ricette/fileja", 0755, true);
file_put_contents("$site/ricette/fileja/index.html", $pageHtml(
    '<h1>Fileja</h1><img src="/foto/pesante.jpg" alt="Fileja" loading="lazy">'                                                                  // LCP lazy, senza misure, pesante, oversized
    . '<picture><source type="image/webp" srcset="/media/2026/12/manca-480.webp 480w" sizes="100vw"><img src="/media/2026/12/fileja-a1b2c3.jpg" width="2000" height="1333" alt="x" loading="lazy"></picture>' // source rotto
    . '<p>' . str_repeat('testo ', 200) . '</p><img src="/foto/mare.jpg" width="1400" height="933" alt="Mare" loading="lazy"><img src="/foto/mare.jpg" width="1400" height="933" alt="Mare" loading="lazy">'
    . '<img src="/foto/mare.jpg" width="1400" height="933">'                                                                                         // senza alt, fuori vista senza lazy
    . '<img src="/foto/non-esiste.jpg" width="10" height="10" alt="">'));
@mkdir("$site/buona", 0755, true);
file_put_contents("$site/buona/index.html", $pageHtml('<h1>Buona</h1><picture><source type="image/webp" srcset="/media/2026/12/fileja-a1b2c3-480.webp 480w, /media/2026/12/fileja-a1b2c3-800.webp 800w, /media/2026/12/fileja-a1b2c3-1200.webp 1200w" sizes="(max-width: 760px) 100vw, 50vw"><img src="/media/2026/12/fileja-a1b2c3.jpg" width="2000" height="1333" alt="Fileja" loading="eager" fetchpriority="high"></picture>'));
file_put_contents("$site/sitemap.xml", '<?xml version="1.0"?><urlset><url><loc>https://www.example.test/ricette/fileja/</loc></url><url><loc>https://www.example.test/buona/</loc></url></urlset>');
$o->saveSettings(['host' => 'www.example.test', 'auto_fix' => 0]); // prima solo rilevamento
$o->job('audit');
$a = $o->readJson('audit.json');
iok($a['pages'] === 2 && $a['images'] >= 7, 'pagine e foto controllate: ' . json_encode([$a['pages'], $a['images']]));
foreach (['lcp_lazy', 'img_dims', 'heavy', 'oversized', 'broken_source', 'broken_img', 'img_alt', 'offscreen_eager', 'no_modern'] as $code) iok(($a['counts'][$code] ?? 0) > 0, "regola $code trovata: " . json_encode($a['counts']));
$good = array_filter(array_merge(...array_values($a['issues'])), fn($x) => $x['page'] === '/buona/');
iok(!$good, 'pagina fatta bene: nessuna segnalazione (' . json_encode(array_values($good)) . ')');
// pulsante «Correggi errore» singolo (validato contro il controllo) + correzione automatica
$fix = $o->fixOne('img_alt', '/ricette/fileja/', '/foto/mare.jpg');
iok($fix['ok'] && str_contains((string)file_get_contents("$site/ricette/fileja/index.html"), 'alt="Mare"'), 'Correggi errore: alt aggiunto ' . json_encode($fix));
iok(!$o->fixOne('img_alt', '/ricette/fileja/', '/foto/mai-vista.jpg')['ok'], 'correzione rifiutata fuori dal controllo');
iok(!$o->fixOne('broken_img', '/ricette/fileja/', '/foto/non-esiste.jpg')['ok'], 'foto mancante: spiegazione, nessuna invenzione');
$o->saveSettings(['auto_fix' => 1]);
iok(!empty($o->settings()['auto_fix']), 'auto-correzione accesa dalle impostazioni');
$msg = $o->job('audit');
$a2 = $o->readJson('audit.json');
$html2 = (string)file_get_contents("$site/ricette/fileja/index.html");
iok(str_contains($msg, 'correzioni automatiche'), 'auto-correzione applicata: ' . $msg);
iok(!isset($a2['counts']['lcp_lazy'], $a2['counts']['img_dims'], $a2['counts']['img_alt'], $a2['counts']['offscreen_eager']), 'errori correggibili risolti: ' . json_encode($a2['counts']));
iok(isset($a2['counts']['broken_img']), 'errori non correggibili restano segnalati');
iok(str_contains($html2, 'fetchpriority="high"') && str_contains($html2, 'loading="lazy"'), 'priorità LCP e lazy applicati');
iok(glob("$site/foto/pesante-opt-*.webp") && is_file($bigJpg), 'variante WebP creata, originale intatto');
iok($o->readJson('fixes.json') !== [], 'registro correzioni scritto');

// ---------------------------------------------------------------- misure degli SVG (getimagesize non le legge)
@mkdir("$site/corporate", 0755, true); @mkdir("$site/servizi", 0755, true);
$svg = function (string $name, string $attrs) use ($site): string { $f = "$site/corporate/$name.svg"; file_put_contents($f, "<?xml version=\"1.0\"?>\n<!-- <svg width=\"1\" height=\"1\"> -->\n<svg xmlns=\"http://www.w3.org/2000/svg\" $attrs><rect width=\"5\" height=\"5\"/></svg>"); return $f; };
foreach ([
    ['viewBox="0 0 800 450" role="img" aria-label="a > b"', [800, 450]], ['width="64" height="32px"', [64, 32]], ["viewBox='0,0,300,150'", [300, 150]],
    ['width="400" viewBox="0 0 800 450"', [400, 225]], ['height="90" viewBox="0 0 800 450"', [160, 90]], ['width="100%" height="100%" viewBox="0 0 24 24"', [24, 24]],
    ['stroke-width="3"', null], ['viewBox="0 0 0 0"', null], ['width="100%"', null],
] as $i => [$attrs, $want]) iok(TpsImgAudit::dimensions($svg("m$i", $attrs)) === $want, "misure SVG: $attrs → " . json_encode(TpsImgAudit::dimensions("$site/corporate/m$i.svg")));
file_put_contents("$site/corporate/finto.svg", 'non è un svg'); iok(TpsImgAudit::dimensions("$site/corporate/finto.svg") === null, 'SVG non valido: nessuna misura inventata');
iok(TpsImgAudit::dimensions($bigJpg) === [2400, 1600], 'misure JPG invariate');
$svg('servizio', 'viewBox="0 0 800 450"');
file_put_contents("$site/servizi/index.html", $pageHtml('<h1>Servizi</h1><img src="/corporate/servizio.svg" alt="Servizio"><img src="/corporate/servizio.svg" alt="Largo" width="400"><img src="/corporate/m6.svg" alt="Senza misure">'));
file_put_contents("$site/sitemap.xml", '<?xml version="1.0"?><urlset><url><loc>https://www.example.test/servizi/</loc></url></urlset>');
$o->saveSettings(['auto_fix' => 0]); $o->job('audit');
iok(($o->readJson('audit.json')['counts']['img_dims'] ?? 0) === 3, 'SVG senza misure segnalati');
$o->saveSettings(['auto_fix' => 1]); $o->job('audit');
$svgHtml = (string)file_get_contents("$site/servizi/index.html");
iok(str_contains($svgHtml, 'alt="Servizio" width="800" height="450">') && str_contains($svgHtml, 'width="400" height="225">'), 'SVG corretti dal viewBox');
iok(($o->readJson('audit.json')['counts']['img_dims'] ?? 0) === 1 && !$o->fixOne('img_dims', '/servizi/', '/corporate/m6.svg')['ok'], 'SVG senza alcuna misura: resta segnalato');
iok(TpsImgAudit::shownWidth('(max-width: 760px) 100vw, 50vw', 412, 0) === 412 && TpsImgAudit::shownWidth('(max-width: 760px) 100vw, 50vw', 1350, 0) === 675 && TpsImgAudit::shownWidth('', 1350, 300) === 300, 'misura mostrata da sizes');

// ---------------------------------------------------------------- pannello e azioni
$_SESSION['csrf'] = 'tok';
$html = $r->run('tps-image-optimizer', $r->sections['p-tps-image-optimizer-foto']['render']);
foreach (['Stato del server', 'Foto e risparmio', 'Le 20 foto più pesanti', 'Regole Google nelle pagine', 'Impostazioni', 'Ottimizza adesso', 'Correggi errore', 'Correzione automatica', 'fileja-a1b2c3.jpg', '?plugin_asset=tps-image-optimizer/images.css'] as $needle) iok(str_contains($html, $needle), "pannello: $needle");
iok(!preg_match('/<script|<style|\sstyle=/i', $html), 'pannello senza script né stili in linea (CSP)');
iok(str_starts_with($r->run('tps-image-optimizer', $r->actions['img_settings']['handler'], ['widths' => '20,9000']), 'Non salvate'), 'impostazioni non valide rifiutate');
iok($r->run('tps-image-optimizer', $r->actions['img_settings']['handler'], ['widths' => '640, 480,1280', 'webp_q' => '70', 'avif' => '0']) === 'Impostazioni salvate.' && $o->settings()['widths'] === '480,640,1280', 'impostazioni salvate e ordinate');
iok($o->types() === ['webp'], 'AVIF spento dalle impostazioni');
iok(str_starts_with($r->run('tps-image-optimizer', $r->actions['img_run']['handler'], ['job' => 'optimize']), 'Fatto.'), '"Ottimizza adesso"');
iok(is_file("$m/fileja-a1b2c3-640.webp") && is_file("$m/fileja-a1b2c3-1280.webp"), 'larghezze nuove create al giro successivo');
iok(($o->readJson('last-actions.json')['optimize']['ok'] ?? false) === true, 'ultimo tentativo ricordato');
iok($r->run('tps-image-optimizer', $r->actions['img_run']['handler'], ['job' => 'rm -rf']) === 'Lavoro non valido.', 'lavoro sconosciuto rifiutato');
$sum = ($r->services['images.summary'])()();
iok(isset($sum['totals']['media'], $sum['audit']['counts']), 'servizio images.summary');

// ---------------------------------------------------------------- spento: il Core torna a non usare varianti
$r->deactivate('tps-image-optimizer');
TpsImageVariants::configure($priv, $core);
iok(!TpsImageVariants::active() && TpsImageVariants::forUrl("$m/fileja-a1b2c3.jpg", '/media/2026/12/fileja-a1b2c3.jpg') === [], 'plugin spento: Core silente');

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($home, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) ($f->isDir() && !$f->isLink()) ? rmdir($f->getPathname()) : unlink($f->getPathname()); rmdir($home);
echo "image-optimizer plugin OK\n";
