<?php
declare(strict_types=1);
/** Testo degli articoli: copertina in cima, immagini inesistenti, segnaposto, sezioni spostate; deposito e correzione dei pubblicati (SQLite). */
require_once __DIR__ . '/../backend/content/content-review.php';
set_error_handler(static function (int $no, string $msg, string $file, int $line): never { throw new ErrorException($msg, 0, $no, $file, $line); });
function ok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }

$tmp = sys_get_temp_dir() . '/tps-body-' . bin2hex(random_bytes(4));
$site = $tmp . '/site'; $priv = $tmp . '/priv';
mkdir($site . '/corporate', 0755, true); mkdir($site . '/media', 0755); mkdir($priv, 0700);
touch($site . '/corporate/vera.webp');
try {
    // funzioni
    ok(TpsContentBody::missing('/corporate/falsa.webp', $site) && !TpsContentBody::missing('/corporate/vera.webp', $site) && !TpsContentBody::missing('https://example.com/a.png', $site), 'immagine inesistente');
    ok(TpsContentBody::missing('/../priv', $site), 'percorso fuori dal sito');
    ok(TpsContentBody::withCover("![x](/corporate/falsa.webp)\n\nTesto.", '/media/c.webp', 'Una [foto]', $site) === "![Una foto](/media/c.webp)\n\nTesto.", 'la copertina sostituisce l\'immagine inesistente');
    ok(TpsContentBody::withCover("![x](/corporate/vera.webp)\n\nTesto.", '/media/c.webp', 'Foto', $site) === "![Foto](/media/c.webp)\n\n![x](/corporate/vera.webp)\n\nTesto.", 'un\'immagine vera resta');
    $once = TpsContentBody::withCover('Testo.', '/media/c.webp', 'Foto', $site);
    ok(TpsContentBody::withCover($once, '/media/c.webp', 'Foto', $site) === $once, 'copertina già presente');
    ok(count(TpsContentBody::problems("![x](/no.webp)\n[immagine: schermata di Word]\n[Foto: guida](https://example.com/)", $site)) === 2, 'problemi: immagine e segnaposto, non i collegamenti');
    $links = '[a](/guide/x/) [b](/guide) [c](https://support.apple.com/it-it/guide/iphone/) [d](/guide-utili/)';
    ok(TpsContentBody::movedLinks($links, ['guide' => 'blog']) === '[a](/blog/x/) [b](/blog) [c](https://support.apple.com/it-it/guide/iphone/) [d](/guide-utili/)', 'collegamenti spostati, esterni intatti');
    ok(TpsContentBody::movedLinks($links, []) === $links, 'nessuna sezione spostata');

    // deposito con copertina
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $store = contentStore($pdo, null, $site . '/media');
    $review = new TpsContentReview($pdo, $store, $priv, static function (): void {}, $site . '/media');
    $s = TpsContentReview::loadSettings($priv); $s['auto_approve'] = false; TpsContentReview::saveSettings($priv, $s);
    $im = imagecreatetruecolor(64, 36); ob_start(); imagepng($im); $png = base64_encode((string)ob_get_clean());
    $p = ['type' => 'blog', 'slug' => 'prova', 'data' => ['title' => 'Prova', 'description' => 'Descrizione di prova.', 'published' => '2027-01-01', 'author' => 'Redazione'],
        'body' => "![Foto](/corporate/articolo-prova.webp)\n\nTesto.", 'cover' => ['id' => 'prova', 'alt' => 'Foto di prova', 'author' => 'Autore', 'license' => 'CC0', 'filename' => 'prova.png', 'data_base64' => $png]];
    $review->deposit($p, 'https://www.example.com');
    $c = $store->get('blog', 'prova');
    ok((bool)preg_match('~^!\[Foto di prova\]\(/media/\d{4}/\d{2}/prova-[a-f0-9]{6}\.png\)\n\nTesto\.$~', $c['body']) && empty($c['data']['blocks']), 'deposito: copertina in cima, niente blocco in fondo: ' . $c['body']);
    $first = $store->listMedia()[0];
    ok($store->mediaUsage($first['id'], $first['src']) === ['blog/prova'], 'foto nel testo: risulta in uso e non si può eliminare');
    $review->deposit($p, 'https://www.example.com');
    ok(count($store->listMedia()) === 2 && $store->get('blog', 'prova')['revision'] === 2, 'stessa bozza inviata di nuovo con lo stesso id di copertina');
    foreach (["Testo [immagine: schermata]", "![a](/no.webp)\n\n![b](/no2.webp)"] as $bad) {
        try { $review->deposit(['slug' => 'respinta', 'body' => $bad] + $p, 'https://www.example.com'); ok(false, 'deposito da respingere'); }
        catch (InvalidArgumentException $e) { ok(str_contains($e->getMessage(), 'testo da correggere'), 'motivo del rifiuto'); }
    }
    ok(count($store->listMedia()) === 2 && $store->get('blog', 'respinta') === null, 'bozza respinta: nessun file e nessun contenuto');

    // correzione degli articoli già pubblicati
    $data = $p['data'] + ['draft' => false, 'blocks' => [['type' => 'photo', 'photo' => $first['id']]]];
    $old = "![Foto](/corporate/articolo-prova.webp)\n\nTesto, vedi [altro](/guide/altro/).";
    $store->save('blog', 'rotto', $data, $old, 'auto-approvazione', 'published');
    $store->save('blog', 'sano', ['blocks' => $data['blocks']] + $data, "![Foto](/corporate/vera.webp)\n\nTesto.", 'antonio', 'published');
    $store->save('blog', 'dai-markdown', $data, $old, 'import', 'published');
    $log = TpsContentBody::repair($store, $site, ['guide' => 'blog']);
    ok($log === ['corretto blog/rotto: copertina, collegamenti'], 'corretto solo l\'articolo rotto: ' . implode(' | ', $log));
    $c = $store->get('blog', 'rotto');
    ok($c['body'] === "![Foto di prova]({$first['src']})\n\nTesto, vedi [altro](/blog/altro/)." && !isset($c['data']['blocks']) && $c['status'] === 'published' && $c['revision'] === 2, 'articolo corretto, ancora pubblicato');
    ok(TpsContentBody::repair($store, $site, ['guide' => 'blog']) === [], 'ripetizione senza modifiche');
    $store->rollback('blog', 'rotto', 1, 'antonio');
    ok($store->get('blog', 'rotto')['body'] === $old, 'correzione annullabile');
    // dal comando di pubblicazione
    $out = TpsContentCli::run($pdo, $priv, __DIR__ . '/../backend/content-schemas', 'sync', null, $site);
    ok(end($out) === 'ESITO: OK' && count(preg_grep('~^corretto blog/rotto: ~', $out)) === 1, 'correzione nel comando sync: ' . implode(' | ', $out));
} finally { exec('rm -rf ' . escapeshellarg($tmp)); }
echo "content-body: OK\n";
