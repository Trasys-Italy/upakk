<?php
declare(strict_types=1);
/**
 * TPS Core — generatore delle pagine dai modelli del tema (fase 2 dell'editor, docs/tps/EDITOR-FASE2.md).
 *
 * "Astro disegna, il Core riempie": i modelli (backend/content-models/, prodotti dal tema con TPS_MODELS=1) contengono il
 * markup di Astro con segnaposto (__tps_nome__) e zone (<!--tps:zona-->…<!--tps:/zona-->). Il Core sceglie la variante
 * giusta per il contenuto, sostituisce i segnaposto con l'escape di Astro per il punto in cui si trovano (testo, attributo,
 * JSON-LD) e riempie le zone: testo Markdown (TpsMarkdown), foto e blocchi dal catalogo dei frammenti, script.
 *
 * Viste coperte: Pagina libera (collezione "pages") e Post (collezione "blog") del tema base TPS.
 * Logica dei dati come tps/themes/tps-base/lib/content.ts (postsFor, pagesFor). La prova "HTML identico"
 * (tests/e2e/pages-identity.mjs) confronta ogni pagina generata con quella di Astro.
 */
require_once __DIR__ . '/content-markdown.php';

final class TpsPageModels
{
    public readonly array $index;
    /** @var array<string,array<string,string>> frammenti per lingua */ private array $fragments = [];

    public function __construct(public readonly string $dir)
    {
        $i = json_decode((string)@file_get_contents($dir . '/index.json'), true);
        if (!is_array($i) || ($i['format'] ?? '') !== 'tps-models' || ($i['version'] ?? 0) !== 1) throw new RuntimeException('modelli delle pagine mancanti o non validi');
        $this->index = $i;
    }

    /**
     * Percorsi delle pagine del sito costruito da Astro (paths.txt, scritto dal deploy: una riga per pagina, "/blog/x/").
     * Servono a non sovrascrivere mai una pagina che non è di un contenuto (newsletter, privacy, ricette…).
     * @return list<string>
     */
    public function builtPaths(): array
    {
        $f = $this->dir . '/paths.txt';
        return is_file($f) ? array_values(array_filter(array_map('trim', file($f) ?: []), fn($l) => str_starts_with($l, '/'))) : [];
    }

    /**
     * Contenuti che in pubblicazione il Core ha reso in modo diverso da Astro ("blog/x", una riga ciascuno; li scrive
     * scripts/content-pages-check.php): le loro pagine restano quelle di Astro, senza fermare gli altri.
     * @return list<string>
     */
    public function astroOnly(): array
    {
        $f = $this->dir . '/solo-astro.txt';
        return is_file($f) ? array_values(array_filter(array_map('trim', file($f) ?: []))) : [];
    }

    public function model(string $view, string $lang, string $variant): string
    {
        $f = $this->dir . "/$view/$lang/$variant/index.html";
        if (!is_file($f)) throw new RuntimeException("modello mancante: $view/$lang/$variant");
        return (string)file_get_contents($f);
    }

    public function fragment(string $lang, string $name): string
    {
        if (!isset($this->fragments[$lang])) {
            $html = (string)@file_get_contents($this->dir . "/frammenti/$lang/index.html");
            preg_match_all('/<!--tps:fragment ([^>]+?)-->(.*?)<!--tps:\/fragment-->/s', $html, $m, PREG_SET_ORDER);
            $this->fragments[$lang] = [];
            foreach ($m as $x) $this->fragments[$lang][$x[1]] = $x[2];
        }
        return $this->fragments[$lang][$name] ?? throw new RuntimeException("frammento mancante: $lang/$name");
    }

    /**
     * Script di un componente che Astro scrive una sola volta per pagina, dopo il primo uso (es. il video: <script type="module">).
     * Nel catalogo sta nel primo frammento che usa il componente: il Core lo toglie dai frammenti e lo rimette dopo il primo uso.
     */
    public function componentScript(string $lang): string
    {
        $this->fragment($lang, 'block:text');
        foreach ($this->fragments[$lang] as $name => $html)
            if (str_starts_with($name, 'block:') && preg_match('/<script type="module">.*?<\/script>/s', $html, $m)) {
                foreach ($this->fragments[$lang] as $k => $h) $this->fragments[$lang][$k] = str_replace($m[0], '', $h);
                $this->fragments[$lang]['__script'] = $m[0];
                return $m[0];
            }
        return $this->fragments[$lang]['__script'] ?? '';
    }
}

final class TpsPageGenerator
{
    /** @param array<string,array> $media foto caricate (id → riga di TpsContentStore::listMedia) */
    public function __construct(private readonly TpsPageModels $models, private readonly TpsContentStore $store, private readonly array $media = []) {}

    // ------------------------------------------------------------------ dati delle viste (come lib/content.ts)

    private function defaults(string $type, array $data): array
    {
        foreach ($this->store->schema($type)->properties() as $k => $node) {
            $node = $this->store->schema($type)->deref($node);
            if (!array_key_exists($k, $data) && array_key_exists('default', $node)) $data[$k] = $node['default'];
        }
        return $data;
    }

    /** Vista di un Post nella lingua; null se non esce nel sito (bozza in produzione). */
    public function postView(string $slug, string $lang): ?array
    {
        $c = $this->store->get('blog', $slug);
        if (!$c || $c['status'] === 'scheduled') return null;
        $d = $this->defaults('blog', $c['data']);
        if ($this->models->index['env'] === 'production' && !empty($d['draft'])) return null;
        $def = $this->models->index['defaultLang'];
        $t = $lang === $def ? null : $this->store->translation('blog', $slug, $lang);
        $td = $t['data'] ?? [];
        return ['type' => 'blog', 'view' => 'post', 'id' => $slug, 'lang' => $t ? $lang : $def, 'title' => $td['title'] ?? $d['title'], 'description' => $td['description'] ?? $d['description'],
            'published' => $d['published'], 'updated' => $d['updated'] ?? null, 'draft' => !empty($d['draft']), 'author' => (string)($d['author'] ?? ''),
            'machine' => $t && empty($td['reviewed']), 'blocks' => $td['blocks'] ?? $d['blocks'] ?? [], 'scripts' => $d['scripts'] ?? [], 'body' => $t ? $t['body'] : $c['body'],
            'langs' => $this->models->index['langs']];
    }

    /** Vista di una Pagina libera; null se non esiste in quella lingua o è una bozza in produzione. */
    public function pageView(string $slug, string $lang): ?array
    {
        $c = $this->store->get('pages', $slug);
        if (!$c || $c['status'] === 'scheduled') return null;
        $d = $this->defaults('pages', $c['data']);
        if ($this->models->index['env'] === 'production' && !empty($d['draft'])) return null;
        $def = $this->models->index['defaultLang'];
        $langs = array_values(array_filter($this->models->index['langs'], fn($l) => $l === $def || $this->store->translation('pages', $slug, $l)));
        if (!in_array($lang, $langs, true)) return null;
        $t = $lang === $def ? null : $this->store->translation('pages', $slug, $lang);
        $td = $t['data'] ?? [];
        return ['type' => 'pages', 'view' => 'page', 'id' => $slug, 'lang' => $t ? $lang : $def, 'title' => $td['title'] ?? $d['title'], 'description' => $td['description'] ?? $d['description'],
            'h1' => $td['h1'] ?? ($t ? $td['title'] : ($d['h1'] ?? $d['title'])), 'published' => $d['published'], 'updated' => $d['updated'] ?? null,
            'draft' => !empty($d['draft']), 'noindex' => !empty($d['noindex']), 'photo' => $d['photo'] ?? null, 'blocks' => $td['blocks'] ?? $d['blocks'] ?? [],
            'scripts' => $d['scripts'] ?? [], 'body' => $t ? $t['body'] : $c['body'], 'machine' => $t && empty($td['reviewed']), 'langs' => $langs];
    }

    // ------------------------------------------------------------------ pagina

    /** Perché questa pagina la deve costruire Astro (testo con un costrutto che il Core non rende uguale), o null. */
    public function unsupported(array $v): ?string
    {
        if (in_array($v['type'] . '/' . $v['id'], $this->models->astroOnly(), true)) return 'resa diversa da Astro';
        foreach ([$v['body'], ...array_map(fn($b) => ($b['type'] ?? '') === 'text' ? (string)$b['md'] : '', $v['blocks'])] as $md)
            if ($why = TpsMarkdown::unsupported($md)) return $why;
        return null;
    }

    public function render(array $v, string $lang): string
    {
        // Varianti (models/paths.ts del tema): solo dove cambia il markup fuori dalle zone.
        $usesVideo = (bool)array_filter($v['blocks'], fn($b) => in_array($b['type'] ?? '', ['youtube', 'vimeo', 'video'], true));
        $variant = $v['view'] === 'page'
            ? 'foto-' . (int)!empty($v['photo']) . '.video-' . (int)$usesVideo . '.auto-' . (int)$v['machine'] . '.noindex-' . (int)($v['draft'] || $v['noindex']) . '.lingue-' . implode('+', $v['langs'])
            : "mostra-{$v['lang']}.video-" . (int)$usesVideo . '.auto-' . (int)$v['machine'] . '.noindex-' . (int)$v['draft'];
        $html = $this->models->model($v['view'], $lang, $variant);
        $zones = [
            'body' => TpsMarkdown::render($v['body']),
            'blocks' => $this->blocks($v['blocks'], $lang),
            'scripts-head' => $this->scripts($v['scripts'], 'head'),
            'scripts-body' => $this->scripts($v['scripts'], 'body'),
        ];
        // foto in testata: lo spazio finale del componente c'è già nel modello, dopo la zona
        if ($v['view'] === 'page' && $v['photo']) $zones['photo'] = rtrim($this->photo($lang, (string)$v['photo'], '16 / 9', true), ' ');
        $html = self::zones($html, $zones);
        $published = self::iso($v['published']);
        $values = ['slug' => $v['id'], 'title' => $v['title'], 'description' => $v['description'], 'h1' => $v['h1'] ?? '', 'author' => $v['author'] ?? '',
            'published_iso' => $published, 'modified_iso' => $v['updated'] ? self::iso($v['updated']) : $published, 'published_long' => $this->longDate($lang, $v['published'])];
        return self::fill($html, $values);
    }

    /** Racconti della lingua come postsFor(): dal più recente, a parità di data in ordine di indirizzo. @return list<array> */
    public function posts(string $lang): array
    {
        $out = [];
        foreach ($this->store->list('blog') as $c) if ($v = $this->postView($c['slug'], $lang)) $out[] = $v;
        usort($out, fn($a, $b) => strcmp(self::iso($b['published']), self::iso($a['published'])) ?: strcmp($a['id'], $b['id']));
        return $out;
    }

    /** Elenco del blog (views/Blog.astro del tema o del progetto): tutti i racconti, o solo quelli accettati da $only. */
    public function renderBlog(string $lang, ?callable $only = null): string
    {
        return $this->renderList('blog', $lang, array_values(array_filter($this->posts($lang), $only ?? fn() => true)));
    }

    /** Home con gli ultimi racconti (blog.homePosts del progetto): mai bozze. */
    public function renderHome(string $lang, ?callable $only = null): string
    {
        $posts = array_values(array_filter($this->posts($lang), fn($p) => !$p['draft'] && (!$only || $only($p))));
        return $this->renderList('home', $lang, array_slice($posts, 0, (int)($this->models->index['homePosts'] ?? 0)));
    }

    /** Elenco di racconti: variante vuota o zona "posts" con un frammento per racconto (con o senza copertina, se la vista la prevede). */
    private function renderList(string $view, string $lang, array $posts): string
    {
        $html = $this->models->model($view, $lang, 'vuoto-' . (int)!$posts);
        if (!$posts) return $html;
        preg_match_all('/<!--tps:fragment (' . $view . ':item:[a-z0-9:-]+)-->(.*?)<!--tps:\/fragment-->/s', $html, $m, PREG_SET_ORDER);
        $frag = array_column($m, 2, 1);
        $items = '';
        foreach ($posts as $p) {
            $cover = $this->cover($p);
            $name = "$view:item:draft-" . (int)$p['draft'];
            $items .= self::fill($frag[$name . ':cover-' . (int)($cover !== null)] ?? $frag[$name] ?? throw new RuntimeException("frammento mancante: $name"), [
                'post_slug' => $p['id'], 'post_lang' => $p['lang'], 'post_title' => $p['title'], 'post_description' => $p['description'], 'post_author' => $p['author'],
                'post_cover_src' => $cover['src'] ?? '', 'post_cover_alt' => $cover['alt'] ?? '',
                'post_published_iso' => self::iso($p['published']), 'post_published_long' => $this->longDate($lang, $p['published'])]);
        }
        return self::zones($html, ['posts' => $items]);
    }

    /** Copertina come coverOf() del tema (lib/content.ts): prima immagine del testo, altrimenti quella del progetto (blog.covers). */
    private function cover(array $p): ?array
    {
        if (preg_match('/!\[([^\]]*)\]\(([^)\s]+)\)/', $p['body'], $m)) return ['src' => $m[2], 'alt' => $m[1] !== '' ? $m[1] : $p['title']];
        return $this->models->index['covers'][$p['id']] ?? null;
    }

    // ------------------------------------------------------------------ zone

    private static function zones(string $html, array $zones): string
    {
        foreach ($zones as $name => $content) {
            $q = preg_quote($name, '/');
            $html = preg_replace_callback('/<!--tps:' . $q . '-->.*?<!--tps:\/' . $q . '-->/s', fn() => $content, $html) ?? $html;
        }
        return $html;
    }

    /** Contenuto di una zona dentro un frammento. */
    private static function inner(string $html, string $zone): string
    {
        $q = preg_quote($zone, '/');
        return preg_match('/<!--tps:' . $q . '-->(.*?)<!--tps:\/' . $q . '-->/s', $html, $m) ? $m[1] : '';
    }

    private function photoForm(string $id): array
    {
        if (isset($this->media[$id]) && $this->media[$id]['kind'] === 'image') {
            $m = $this->media[$id];
            $origin = str_starts_with($m['src'], '/media/') ? ($this->models->index['mediaOrigin'] ?? '') : '';
            $vals = ['photo_src' => $origin . $m['src'], 'photo_alt' => $m['alt'], 'photo_w' => (string)$m['width'], 'photo_h' => (string)$m['height'], 'photo_id' => $id];
            if (!$m['width']) return ['own-nodim', $vals];
            // varianti responsive (WebP, AVIF) create dal plugin images.variants: solo quelle presenti sul server
            $v = $this->store->mediaVariants($m['src']);
            $pre = fn(array $l) => array_map(fn($x) => ['w' => $x['w'], 'src' => $origin . $x['src']], $l);
            return self::withSrcset('own', $vals, $pre($v['srcset'] ?? []), $pre($v['avif'] ?? []));
        }
        $p = $this->models->index['photos'][$id] ?? null;
        if (!$p) return ['missing', []];
        $vals = ['photo_src' => $p['src'], 'photo_alt' => $p['alt'], 'photo_w' => (string)($p['width'] ?? ''), 'photo_h' => (string)($p['height'] ?? ''), 'photo_id' => $id,
            'photo_author' => (string)($p['author'] ?? ''), 'photo_source' => (string)($p['source'] ?? ''), 'photo_license' => (string)($p['license'] ?? ''), 'photo_license_url' => (string)($p['licenseUrl'] ?? '')];
        $form = !empty($p['own']) ? (isset($p['width']) ? 'own' : 'own-nodim')
            : (!empty($p['license']) ? (!empty($p['licenseUrl']) ? 'wiki' : 'wiki-nourl') : 'wiki-nolic');
        // foto del manifesto: varianti WebP (e AVIF) scritte dalla build del tema (foto-credits.json), come lib/photos.ts
        return $form === 'own-nodim' ? [$form, $vals] : self::withSrcset($form, $vals, (array)($p['srcset'] ?? []), (array)($p['avif'] ?? []));
    }

    /**
     * Forma con le varianti, come components/Photo.astro: "<forma>-ss" con il solo WebP, "<forma>-ss-avif" con AVIF e WebP
     * (l'AVIF senza WebP non si usa: il WebP è il ripiego di chi non conosce l'AVIF). Senza WebP resta la forma semplice.
     */
    private static function withSrcset(string $form, array $vals, array $webp, array $avif): array
    {
        if (!$webp) return [$form, $vals];
        $vals['photo_srcset'] = TpsImageVariants::srcset($webp);
        if (!$avif) return ["$form-ss", $vals];
        $vals['photo_avifset'] = TpsImageVariants::srcset($avif);
        return ["$form-ss-avif", $vals];
    }

    private function photo(string $lang, string $id, string $ratio, bool $eager): string
    {
        [$form, $vals] = $this->photoForm($id);
        return self::fill($this->models->fragment($lang, "photo:$form:eager-" . (int)$eager), $vals + ['ratio' => $ratio]);
    }

    private function blocks(array $blocks, string $lang): string
    {
        if (!$blocks) return '';
        $script = $this->models->componentScript($lang);
        $videoSeen = false;
        $items = '';
        foreach ($blocks as $b) {
            $cap = isset($b['caption']) && $b['caption'] !== '' ? 1 : 0;
            $vals = ['caption' => (string)($b['caption'] ?? '')];
            switch ($b['type'] ?? '') {
                case 'text':
                    $frag = self::zones($this->models->fragment($lang, 'block:text'), ['md' => TpsMarkdown::render((string)$b['md'])]);
                    break;
                case 'photo':
                    [$form, $pv] = $this->photoForm((string)$b['photo']);
                    $frag = self::fill($this->models->fragment($lang, "block:photo:$form:wide-" . (int)!empty($b['wide']) . ":caption-$cap"), $pv + $vals + ['ratio' => 'auto']);
                    break;
                case 'gallery':
                    $photos = implode('', array_map(fn($id) => $this->photo($lang, (string)$id, '4 / 3', false), (array)$b['photos']));
                    $frag = self::fill(self::zones($this->models->fragment($lang, "block:gallery:caption-$cap"), ['photos' => $photos]), $vals);
                    break;
                case 'youtube':
                case 'vimeo':
                    $start = $b['type'] === 'youtube' && !empty($b['start']) ? 1 : 0;
                    $name = $b['type'] === 'youtube' ? "block:youtube:caption-$cap:start-$start" : "block:vimeo:caption-$cap";
                    $frag = self::fill($this->models->fragment($lang, $name), $vals + ['video_id' => (string)$b['id'], 'video_title' => (string)$b['title'], 'video_start' => (string)($b['start'] ?? '')]);
                    break;
                case 'video':
                    $poster = null;
                    if (!empty($b['poster'])) { [$form, $pv] = $this->photoForm((string)$b['poster']); if ($form !== 'missing') $poster = $pv['photo_src']; }
                    $src = (string)$b['src'];
                    if (str_starts_with($src, '/media/')) $src = ($this->models->index['mediaOrigin'] ?? '') . $src;
                    $frag = self::fill($this->models->fragment($lang, "block:video:caption-$cap:poster-" . (int)($poster !== null)), $vals + ['video_src' => $src, 'video_title' => (string)$b['title'], 'photo_src' => (string)$poster]);
                    break;
                default:
                    continue 2;
            }
            $item = self::inner($frag, 'item');
            if (in_array($b['type'], ['youtube', 'vimeo', 'video'], true) && !$videoSeen) { $item .= $script; $videoSeen = true; }
            $items .= $item;
        }
        // involucro dei blocchi: quello del frammento di testo, con i blocchi al posto dell'esempio
        $wrap = self::inner($this->models->fragment($lang, 'block:text'), 'blocks');
        return preg_replace('/<!--tps:item-->.*<!--tps:\/item-->/s', str_replace(['\\', '$'], ['\\\\', '\\$'], $items), $wrap) ?? '';
    }

    /** Script aggiuntivi come components/Scripts.astro. */
    private function scripts(array $list, string $placement): string
    {
        $out = '';
        foreach ($list as $s) {
            if (($s['placement'] ?? 'body') !== $placement) continue;
            if (($s['kind'] ?? '') === 'src') $out .= '<script src="' . self::attr((string)$s['src']) . '"' . (!empty($s['async']) ? ' async' : '') . (!empty($s['defer']) ? ' defer' : '') . (!empty($s['module']) ? ' type="module"' : '') . '></script>';
            else $out .= '<script' . (!empty($s['module']) ? ' type="module"' : '') . '>' . (string)($s['code'] ?? '') . '</script>';
        }
        return $out;
    }

    // ------------------------------------------------------------------ segnaposto, escape e date (come Astro)

    /** Sostituisce i segnaposto con l'escape del punto in cui si trovano: JSON-LD, attributo o testo. */
    public static function fill(string $html, array $values): string
    {
        if (!str_contains($html, '__tps_')) return $html;
        $sub = static function (string $s, callable $esc) use ($values): string {
            return preg_replace_callback('/__tps_([a-z0-9_]+?)__/', fn($m) => array_key_exists($m[1], $values) ? $esc((string)$values[$m[1]]) : $m[0], $s) ?? $s;
        };
        $parts = preg_split('/(<script type="application\/ld\+json">.*?<\/script>|<[^>]+>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        foreach ($parts as $i => $p) {
            if (!str_contains($p, '__tps_')) continue;
            if (str_starts_with($p, '<script type="application/ld+json">')) $parts[$i] = $sub($p, [self::class, 'json']);
            elseif (str_starts_with($p, '<')) $parts[$i] = $sub($p, [self::class, 'attr']);
            else $parts[$i] = $sub($p, [self::class, 'text']);
        }
        return implode('', $parts);
    }

    public static function text(string $s): string { return strtr($s, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#39;']); }
    public static function attr(string $s): string { return strtr($s, ['&' => '&#38;', '"' => '&#34;']); }
    public static function json(string $s): string { return substr(json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR), 1, -1); }

    /** Data come Date.toISOString() di una data del contratto (AAAA-MM-GG = mezzanotte UTC). */
    public static function iso(string $d): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d)) return $d . 'T00:00:00.000Z';
        return (new DateTimeImmutable($d))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** Data lunga come Intl (dateStyle: long), dai formati esportati dal tema per ogni mese. */
    private function longDate(string $lang, string $d): string
    {
        $t = (new DateTimeImmutable(self::iso($d)))->setTimezone(new DateTimeZone('UTC'));
        $pattern = $this->models->index['months'][$lang][(int)$t->format('n') - 1] ?? '{d}/{m}/{y}';
        return strtr($pattern, ['{d}' => $t->format('j'), '{y}' => $t->format('Y')]);
    }
}
