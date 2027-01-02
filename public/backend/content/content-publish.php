<?php
declare(strict_types=1);
/**
 * TPS Core — scrittura delle pagine sul sito (fase 2 dell'editor, tappa 4: docs/tps/EDITOR-FASE2.md).
 *
 * Al salvataggio di un contenuto il Core scrive le sue pagine nell'ambiente in cui si edita (staging o produzione),
 * senza passare da GitHub: le pagine del contenuto in ogni lingua, l'elenco del blog, la home con gli ultimi racconti, la sitemap (solo in produzione,
 * come lib/seo.ts del tema) e i redirect 301 in un blocco del .htaccess. Toglie le pagine che non devono più uscire
 * (bozza in produzione, traduzione assente, vecchio indirizzo dopo un cambio).
 *
 * Interruttore per tipo e per ambiente in content-schemas/types.json:
 *   "core_pages": {"staging": ["pages", "blog"], "production": []}
 * Un tipo si accende solo quando la prova "HTML identico" del progetto copre tutte le pagine che lo mostrano.
 * I modelli (backend/content-models/, da dist/_tps/modelli) li porta il deploy; senza modelli il Core non scrive nulla e
 * resta la pubblicazione via GitHub.
 */
require_once __DIR__ . '/content-pages.php';

function contentModelsDir(): string { return dirname(__DIR__) . '/content-models'; }
function contentSiteRoot(): string { return dirname(__DIR__, 2); }

/** Scrittore delle pagine per l'ambiente corrente, o null se il Core non pubblica pagine qui (modelli assenti o tipi spenti). */
function contentPagePublisher(TpsContentStore $store, ?string $schemaDir = null, ?string $modelsDir = null, ?string $root = null): ?TpsPagePublisher
{
    $modelsDir ??= contentModelsDir();
    if (!is_file($modelsDir . '/index.json')) return null;
    $models = new TpsPageModels($modelsDir);
    $types = TpsPagePublisher::enabledTypes(contentConfig($schemaDir)['core_pages'], (string)$models->index['env']);
    if (!$types) return null;
    $media = [];
    foreach ($store->listMedia() as $m) $media[$m['id']] = $m;
    return new TpsPagePublisher($models, new TpsPageGenerator($models, $store, $media), $store, $root ?? contentSiteRoot(), $types, new TpsSearch($store->pdo()));
}

final class TpsPagePublisher
{
    /** Tipi che il generatore sa disegnare → chiave dell'indirizzo nel tema. */
    public const ROUTES = ['pages' => 'page', 'blog' => 'post'];
    private const HT_BEGIN = '# BEGIN TPS redirect (scritto dal Core: non modificare a mano)';
    private const HT_END = '# END TPS redirect';

    /** @param list<string> $types tipi pubblicati dal Core in questo ambiente */
    public function __construct(private readonly TpsPageModels $models, private readonly TpsPageGenerator $gen, private readonly TpsContentStore $store,
        private readonly string $root, private readonly array $types, private readonly ?TpsSearch $search = null) {}

    /** Indice della ricerca: ogni pagina scritta o tolta dal Core si aggiorna subito (un errore non ferma la pubblicazione). */
    private function searchIndex(string $path, ?string $html): void
    {
        if (!$this->search) return;
        try { $html === null ? $this->search->remove($path) : $this->search->index($path, $html, $this->models->index['env'] === 'production'); }
        catch (Throwable $e) { error_log("TPS ricerca $path: " . $e->getMessage()); }
    }

    /** @return list<string> tipi accesi per l'ambiente, solo fra quelli che il generatore sa disegnare */
    public static function enabledTypes(array $corePages, string $env): array
    {
        $key = $env === 'production' ? 'production' : 'staging';
        return array_values(array_intersect(array_keys(self::ROUTES), array_filter((array)($corePages[$key] ?? []), 'is_string')));
    }

    public function handles(string $type): bool { return in_array($type, $this->types, true); }
    public function types(): array { return $this->types; }

    /**
     * Scrive (o toglie) le pagine di un contenuto in tutte le lingue, poi elenco del blog, sitemap e redirect.
     * @param list<string> $oldSlugs indirizzi precedenti (cambio di indirizzo): le loro pagine si tolgono
     * @return array{written:list<string>,removed:list<string>}
     */
    public function publish(string $type, string $slug, array $oldSlugs = []): array
    {
        if (!$this->handles($type)) throw new InvalidArgumentException("il Core non pubblica le pagine del tipo $type");
        // prima di toccare il sito: se una lingua la deve costruire Astro si rinuncia, e chi chiama passa da GitHub
        foreach ($this->langs() as $lang) if (($v = $this->view($type, $slug, $lang)) && ($why = $this->gen->unsupported($v))) throw new TpsMarkdownUnsupported("$type/$slug: $why");
        $log = ['written' => [], 'removed' => []];
        foreach ($oldSlugs as $old) if ($old !== $slug) foreach ($this->langs() as $lang) $this->remove($this->path($type, $old, $lang), $log);
        foreach ($this->langs() as $lang) {
            $v = $this->view($type, $slug, $lang);
            if ($v) $this->write($this->path($type, $slug, $lang), $this->gen->render($v, $lang), $log);
            else $this->remove($this->path($type, $slug, $lang), $log);
        }
        if ($type === 'blog') $this->lists($log);
        $this->sitemap([[$type, $slug], ...array_map(fn($o) => [$type, $o], $oldSlugs)]);
        $this->redirects();
        return $log;
    }

    /** Tutte le pagine dei tipi accesi (dopo un deploy o per riallineare). */
    public function publishAll(): array
    {
        $log = ['written' => [], 'removed' => []];
        $keys = [];
        foreach ($this->types as $type) foreach ($this->store->list($type) as $c) {
            foreach ($this->langs() as $lang) {
                $v = $this->view($type, $c['slug'], $lang);
                if ($v && $this->gen->unsupported($v)) continue; // pagina di Astro: resta com'è
                if ($v) $this->write($this->path($type, $c['slug'], $lang), $this->gen->render($v, $lang), $log);
                else $this->remove($this->path($type, $c['slug'], $lang), $log);
            }
            $keys[] = [$type, $c['slug']];
        }
        if ($this->handles('blog')) $this->lists($log);
        $this->sitemap($keys);
        $this->redirects();
        return $log;
    }

    private function langs(): array { return $this->models->index['langs']; }

    /**
     * Indirizzo già usato da un'altra pagina del sito? Si controlla per un contenuto nuovo o con l'indirizzo cambiato
     * (l'editor lo rifiuta prima di salvare), come fa la rotta del progetto che ferma la build: pagine costruite da Astro
     * (newsletter, privacy, ricette… e i contenuti esistenti al deploy), elenco del blog, pagine degli altri contenuti.
     * @return ?string il percorso in conflitto
     */
    public function conflict(string $type, string $slug): ?string
    {
        $taken = array_fill_keys($this->models->builtPaths(), true);
        foreach ($this->langs() as $l) $taken[(string)$this->models->index['routes']['blog'][$l]] = true;
        foreach (self::ROUTES as $t => $_) foreach (array_column($this->store->list($t), 'slug') as $s)
            if ($t !== $type || $s !== $slug) foreach ($this->langs() as $l) $taken[$this->path($t, $s, $l)] = true;
        foreach ($this->langs() as $l) if (isset($taken[$p = $this->path($type, $slug, $l)])) return $p;
        return null;
    }

    /** La pagina c'è o la scrive il Core? Un contenuto che aspetta la build di Astro non va in elenchi e sitemap: sarebbe un 404. */
    private function online(array $v, string $lang): bool
    {
        return $this->gen->unsupported($v) === null || is_file($this->root . $this->path($v['type'], $v['id'], $lang) . 'index.html');
    }

    private function view(string $type, string $slug, string $lang): ?array
    {
        return $type === 'pages' ? $this->gen->pageView($slug, $lang) : $this->gen->postView($slug, $lang);
    }

    /** Percorso del sito ("/blog/x/") di un contenuto, dall'indirizzo esportato dal tema. */
    public function path(string $type, string $slug, string $lang): string
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,120}$/D', $slug)) throw new InvalidArgumentException("indirizzo non valido: $slug");
        $route = (string)($this->models->index['routes'][self::ROUTES[$type]][$lang] ?? '');
        if (!str_contains($route, '__tps_slug__')) throw new RuntimeException("indirizzo del tipo $type in $lang mancante nei modelli");
        return self::checkPath(str_replace('__tps_slug__', $slug, $route));
    }

    private static function checkPath(string $p): string
    {
        if (!preg_match('~^/(?:[a-z0-9][a-z0-9-]*/)*$~D', $p) || str_starts_with($p, '/backend/') || str_starts_with($p, '/_tps/') || str_starts_with($p, '/media/'))
            throw new RuntimeException("percorso non ammesso: $p");
        return $p;
    }

    // ------------------------------------------------------------------ file

    private function write(string $path, string $html, array &$log): void
    {
        $dir = $this->root . rtrim($path, '/');
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) throw new RuntimeException("cartella non creata: $path");
        $file = $dir . '/index.html';
        $this->searchIndex($path, $html);
        if (is_file($file) && file_get_contents($file) === $html) return;
        self::atomic($file, $html);
        $log['written'][] = $path;
    }

    private function remove(string $path, array &$log): void
    {
        $dir = $this->root . rtrim($path, '/');
        if (!is_file($dir . '/index.html')) return;
        @unlink($dir . '/index.html');
        $this->searchIndex($path, null);
        $log['removed'][] = $path;
        // la cartella si toglie solo se è rimasta vuota (mai cartelle con altri file)
        if (is_dir($dir) && count(scandir($dir)) === 2) @rmdir($dir);
    }

    public static function atomic(string $file, string $content): void
    {
        $tmp = dirname($file) . '/.' . basename($file) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $content) === false) throw new RuntimeException('scrittura non riuscita: ' . basename($file));
        @chmod($tmp, 0644);
        if (!@rename($tmp, $file)) { @unlink($tmp); throw new RuntimeException('scrittura non riuscita: ' . basename($file)); }
    }

    /** Pagine che elencano i racconti: elenco del blog e, se il progetto la dichiara, home con gli ultimi racconti. */
    private function lists(array &$log): void
    {
        $routes = $this->models->index['routes'];
        foreach ($this->langs() as $lang) {
            $only = fn(array $p): bool => $this->online($p, $lang);
            $this->write(self::checkPath((string)($routes['blog'][$lang] ?? '')), $this->gen->renderBlog($lang, $only), $log);
            if (isset($routes['home'][$lang])) $this->write(self::checkPath((string)$routes['home'][$lang]), $this->gen->renderHome($lang, $only), $log);
        }
    }

    // ------------------------------------------------------------------ sitemap (solo produzione, come lib/seo.ts)

    private function abs(string $path): string { return rtrim((string)$this->models->index['site'], '/') . $path; }

    /** Righe <url> della sitemap per un percorso per lingua, con le alternate hreflang (sitemapXml del tema). */
    private function urlLines(array $paths, bool $multi): array
    {
        $def = $this->models->index['defaultLang'];
        $out = [];
        foreach ($paths as $l => $p) {
            $links = '';
            if ($multi || count($paths) > 1) {
                foreach ($paths as $a => $q) $links .= '<xhtml:link rel="alternate" hreflang="' . $a . '" href="' . $this->abs($q) . '"/>';
                $links .= '<xhtml:link rel="alternate" hreflang="x-default" href="' . $this->abs($paths[$def]) . '"/>';
            }
            $out[] = '<url><loc>' . $this->abs($p) . '</loc>' . $links . '</url>';
        }
        return $out;
    }

    /**
     * Aggiorna la sitemap per i contenuti indicati: toglie le loro righe e rimette quelle attuali (stesse regole del
     * progetto di partenza e di uPakk: racconti pubblicati in tutte le lingue, elenco del blog se c'è almeno un racconto,
     * pagine libere non in bozza e non escluse dalla ricerca nelle lingue in cui esistono). Fuori produzione resta vuota.
     * @param list<array{0:string,1:string}> $keys
     */
    private function sitemap(array $keys): void
    {
        if ($this->models->index['env'] !== 'production') return;
        $file = $this->root . '/sitemap.xml';
        if (!is_file($file)) return;
        $xml = (string)file_get_contents($file);
        if (!preg_match('/^(.*?<urlset[^>]*>\n)(.*?)(\n?<\/urlset>\n?)$/s', $xml, $m)) throw new RuntimeException('sitemap.xml non riconosciuta');
        $lines = $m[2] === '' ? [] : explode("\n", $m[2]);
        $drop = []; $add = [];
        foreach ($keys as [$type, $slug]) {
            $paths = [];
            foreach ($this->langs() as $l) $paths[$l] = $this->path($type, $slug, $l);
            foreach ($paths as $p) $drop[$this->abs($p)] = true;
            $views = [];
            foreach ($this->langs() as $l) if (($v = $this->view($type, $slug, $l)) && !$v['draft'] && empty($v['noindex']) && $this->online($v, $l)) $views[$l] = $v;
            if (!$views) continue;
            if ($type === 'blog') $add = [...$add, ...$this->urlLines($paths, true)];
            else $add = [...$add, ...$this->urlLines(array_intersect_key($paths, array_flip($views[array_key_first($views)]['langs'])), false)];
        }
        if ($this->handles('blog')) {
            $blog = [];
            foreach ($this->langs() as $l) $blog[$l] = self::checkPath((string)$this->models->index['routes']['blog'][$l]);
            $hasPosts = (bool)array_filter($this->gen->posts($this->models->index['defaultLang']), fn($p) => !$p['draft']);
            $present = (bool)array_filter($lines, fn($x) => str_starts_with($x, '<url><loc>' . $this->abs($blog[$this->models->index['defaultLang']]) . '</loc>'));
            if (!$hasPosts) foreach ($blog as $p) $drop[$this->abs($p)] = true;
            elseif (!$present) $add = [...$this->urlLines($blog, true), ...$add];
        }
        $kept = array_values(array_filter($lines, fn($x) => !(preg_match('~^<url><loc>([^<]+)</loc>~', $x, $u) && isset($drop[$u[1]]))));
        $new = $m[1] . implode("\n", [...$kept, ...$add]) . $m[3];
        if ($new !== $xml) self::atomic($file, $new);
    }

    // ------------------------------------------------------------------ redirect 301 nel .htaccess

    /** Righe RedirectMatch per i cambi di indirizzo dei tipi pubblicati dal Core, in ogni lingua. */
    public function redirectLines(): array
    {
        $out = [];
        foreach ($this->store->redirects() as $r) {
            if (!$this->handles($r['type'])) continue;
            if (($r['lang'] ?? '') !== '') continue; // redirect per lingua: indirizzi tradotti, solo per i tipi costruiti da Astro (per ora)
            foreach ($this->langs() as $l) {
                try { $from = $this->path($r['type'], $r['from'], $l); $to = $this->path($r['type'], $r['to'], $l); } catch (Throwable) { continue; }
                // solo se la destinazione esiste in quella lingua (pagina libera senza traduzione: niente redirect verso un 404)
                if (!is_file($this->root . $to . 'index.html')) continue;
                $out[] = 'RedirectMatch 301 ^' . preg_quote(rtrim($from, '/'), '~') . '/?$ ' . $to;
            }
        }
        return $out;
    }

    /** Riscrive il blocco del Core nel .htaccess del sito; il resto del file non si tocca. Copia di sicurezza in .htaccess.tps-bak. */
    private const BUILD_BEGIN = '# BEGIN TPS redirect (build';
    private const BUILD_END = '# END TPS redirect (build)';

    /**
     * 301 permanenti di una sezione spostata, per l'elenco e per ogni articolo presente e futuro: /guide/x/ → /blog/x/.
     * Regola generale, senza elenchi: vale per ogni sito TPS che dichiara "moved_sections" in backend/site.php.
     * @param array<string,string> $moved vecchia directory => nuova
     * @param list<string> $langs lingue con prefisso nell'indirizzo (/en/guide/x/ → /en/blog/x/)
     * @param string $origin origine assoluta (https://www.esempio.it) per un solo passaggio anche dal dominio senza www
     * @return list<string> righe RewriteRule
     */
    public static function movedRules(array $moved, array $langs = [], string $origin = ''): array
    {
        if ($origin !== '' && !preg_match('~^https://[a-z0-9.-]+$~D', $origin)) throw new InvalidArgumentException('origine dei redirect non valida');
        $out = [];
        foreach ($moved as $from => $to) {
            if (!preg_match('/^[a-z0-9-]+$/D', (string)$from) || !preg_match('/^[a-z0-9-]+$/D', (string)$to) || (string)$from === (string)$to) continue;
            if (isset($moved[$to])) throw new InvalidArgumentException("sezioni spostate a catena: $from → $to");
            foreach (['', ...$langs] as $l) {
                if ($l !== '' && !preg_match('/^[a-z]{2}$/D', $l)) continue;
                $p = $l === '' ? '' : "$l/";
                $out[] = "RewriteRule ^$p$from/?\$ $origin/$p$to/ [R=301,L]";
                $out[] = "RewriteRule ^$p$from/([a-z0-9-]+)/?\$ $origin/$p$to/\$1/ [R=301,L]";
            }
        }
        return $out;
    }

    /**
     * Blocco dei redirect 301 scritti dalla build del sito (indirizzi cambiati, tradotti, uniti) nel .htaccess della radice:
     * sostituisce quello precedente, lascia il resto del file com'è (regole di dominio, blocco del Core). Copia .tps-bak.
     * Le sezioni spostate (movedRules) vanno in coda allo stesso blocco: un indirizzo cambiato singolarmente ha la precedenza.
     * @param list<string> $moved righe di movedRules(), senza origine
     * @return int righe di redirect
     */
    public static function buildRedirects(string $root, string $blockFile, array $moved = []): int
    {
        $file = rtrim($root, '/') . '/.htaccess';
        $block = is_file($blockFile) ? trim((string)file_get_contents($blockFile)) : '';
        if ($block !== '' && (!str_starts_with($block, self::BUILD_BEGIN) || !str_ends_with($block, self::BUILD_END)
            || preg_match('/^(?!#|<IfModule mod_rewrite\.c>$|<\/IfModule>$|RewriteEngine On$|RewriteRule \^[a-z0-9\/-]+\/\?\$ \/[a-z0-9\/-]*\/ \[R=301,L\]$).+$/m', $block)))
            throw new RuntimeException('blocco dei redirect della build non valido');
        if ($moved) {
            if ($block === '') $block = self::BUILD_BEGIN . ": indirizzi cambiati, tradotti o uniti; non modificare a mano)\n<IfModule mod_rewrite.c>\nRewriteEngine On\n</IfModule>\n" . self::BUILD_END;
            $block = substr_replace($block, implode("\n", $moved) . "\n", (int)strrpos($block, '</IfModule>'), 0);
        }
        $cur = is_file($file) ? (string)file_get_contents($file) : '';
        $q = '/\n*' . preg_quote(self::BUILD_BEGIN, '/') . '.*?' . preg_quote(self::BUILD_END, '/') . '\n?/s';
        $base = rtrim((string)preg_replace($q, "\n", $cur), "\n");
        $new = $block === '' ? ($base === '' ? '' : $base . "\n") : ($base === '' ? '' : $base . "\n\n") . $block . "\n";
        if ($new !== $cur) {
            if ($cur !== '') @copy($file, $file . '.tps-bak');
            self::atomic($file, $new);
        }
        return substr_count($block, '[R=301,L]');
    }

    public function redirects(): void
    {
        $file = $this->root . '/.htaccess';
        $cur = is_file($file) ? (string)file_get_contents($file) : '';
        $lines = $this->redirectLines();
        $block = $lines ? self::HT_BEGIN . "\n<IfModule mod_alias.c>\n" . implode("\n", $lines) . "\n</IfModule>\n" . self::HT_END . "\n" : '';
        $q = '/' . preg_quote(self::HT_BEGIN, '/') . '.*?' . preg_quote(self::HT_END, '/') . '\n?/s';
        $new = preg_match($q, $cur) ? preg_replace_callback($q, fn() => $block, $cur) : ($block === '' ? $cur : rtrim($cur, "\n") . ($cur === '' ? '' : "\n\n") . $block);
        if ($new === $cur) return;
        if ($cur !== '') @copy($file, $file . '.tps-bak');
        self::atomic($file, (string)$new);
    }
}
