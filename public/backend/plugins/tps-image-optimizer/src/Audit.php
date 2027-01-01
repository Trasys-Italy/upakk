<?php
declare(strict_types=1);
/**
 * TPS Image Optimizer — regole di Google (Lighthouse/PageSpeed) sulle foto delle pagine pubblicate, lette dai file statici
 * del sito (nessuna richiesta web). Pagine: quelle della sitemap; senza sitemap, gli index.html della cartella del sito.
 *
 * Stime: telefono come Lighthouse (412 px di larghezza, densità 1,75), computer a 1350 px e densità 1. La larghezza mostrata
 * viene da "sizes" (vw o px, condizioni max-width/min-width) o, in mancanza, dall'attributo width.
 * "Prima foto grande": tra le prime due foto del contenuto principale, prima di circa 600 caratteri di testo (è la candidata
 * all'LCP; le foto più in basso possono restare lazy).
 */
final class TpsImgAudit
{
    public const LABELS = [
        'broken_source' => ['<source> che punta a un file inesistente (la foto non si vede: il browser non torna al JPG)', 'error'],
        'broken_img' => ['Foto che punta a un file inesistente', 'error'],
        'lcp_lazy' => ['Prima foto grande con loading="lazy" (ritarda l\'LCP)', 'error'],
        'heavy' => ['File scaricato da un telefono oltre il limite di peso', 'error'],
        'img_dims' => ['Foto senza width e height (spostamenti della pagina, CLS)', 'warn'],
        'lcp_priority' => ['Prima foto grande senza fetchpriority="high"', 'warn'],
        'oversized' => ['Foto servita più larga del doppio della misura mostrata', 'warn'],
        'no_modern' => ['JPG/PNG oltre 100 KB senza versione WebP o AVIF', 'warn'],
        'img_alt' => ['Foto senza attributo alt', 'warn'],
        'offscreen_eager' => ['Foto lontane dalla parte visibile senza loading="lazy"', 'info'],
    ];
    public const MOBILE = [412, 1.75];
    public const DESKTOP = [1350, 1.0];
    public const MAX_PAGES = 3000;
    public const EXAMPLES = 40;

    /** @var array<string,?array{int,int,int}> */ private array $sizeCache = [];

    public function __construct(private readonly string $docroot, private readonly string $host, private readonly int $maxKb = 200) {}

    /** @return list<string> percorsi delle pagine (/x/) */
    public function pages(): array
    {
        $root = rtrim($this->docroot, '/');
        $out = [];
        $queue = ['/sitemap.xml', '/sitemap-index.xml'];
        $seen = [];
        while ($queue && count($seen) < 30) {
            $p = array_shift($queue);
            if (isset($seen[$p])) continue;
            $seen[$p] = true;
            $f = $root . $p;
            if (!is_file($f) || is_link($f)) continue;
            $xml = (string)file_get_contents($f);
            if (!preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#i', $xml, $m)) continue;
            foreach ($m[1] as $loc) {
                $path = (string)parse_url(html_entity_decode($loc, ENT_QUOTES | ENT_XML1, 'UTF-8'), PHP_URL_PATH);
                if (str_ends_with($path, '.xml')) $queue[] = $path; else $out[] = $path === '' ? '/' : $path;
            }
        }
        if (!$out) {
            $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                fn($f) => !$f->isLink() && $f->getFilename()[0] !== '.' && !in_array($f->getFilename(), TpsImgOptimizer::SKIP_DIRS, true)));
            foreach ($it as $f) if ($f->getFilename() === 'index.html') $out[] = substr($f->getPath(), strlen($root)) . '/';
        }
        return array_slice(array_values(array_unique($out)), 0, self::MAX_PAGES);
    }

    /** @return array{checked_at:string,pages:int,images:int,partial:bool,counts:array<string,int>,issues:array<string,list<array{page:string,img:string,detail:string}>>} */
    public function run(string $now, ?float $deadline = null): array
    {
        $issues = [];
        $counts = [];
        $pages = $images = 0;
        $partial = false;
        foreach ($this->pages() as $path) {
            if ($deadline !== null && microtime(true) > $deadline) { $partial = true; break; }
            $f = $this->local($path, true);
            if ($f === null) continue;
            $pages++;
            foreach ($this->page((string)file_get_contents($f)) as [$code, $img, $detail]) {
                $counts[$code] = ($counts[$code] ?? 0) + 1;
                if (count($issues[$code] ?? []) < self::EXAMPLES) $issues[$code][] = ['page' => $path, 'img' => mb_substr($img, 0, 200), 'detail' => mb_substr($detail, 0, 200)];
            }
            $images += $this->lastImages;
        }
        uksort($counts, fn($a, $b) => array_search($a, array_keys(self::LABELS), true) <=> array_search($b, array_keys(self::LABELS), true));
        return ['checked_at' => $now, 'pages' => $pages, 'images' => $images, 'partial' => $partial, 'counts' => $counts, 'issues' => $issues];
    }

    private int $lastImages = 0;

    /**
     * Problemi delle foto di una pagina HTML. @return list<array{string,string,string}> [codice, foto, dettaglio]
     */
    public function page(string $html): array
    {
        $out = [];
        $prev = libxml_use_internal_errors(true);
        $d = new DOMDocument();
        $d->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors(); libxml_use_internal_errors($prev);
        $x = new DOMXPath($d);
        $main = $x->query('//main')->item(0) ?? $x->query('//body')->item(0);
        $this->lastImages = 0;
        if (!$main) return $out;
        $big = 0;
        $lcpDone = false;
        foreach ($x->query('//img') as $img) {
            /** @var DOMElement $img */
            $src = trim($img->getAttribute('src'));
            if ($src === '' || str_starts_with($src, 'data:')) continue;
            if ((int)$img->getAttribute('width') === 1 && (int)$img->getAttribute('height') === 1) continue; // pixel di tracciamento
            $this->lastImages++;
            $label = $src;
            $isSvg = (bool)preg_match('/\.svg(\?|$)/i', $src);
            $inMain = $this->inside($img, $main) && !$this->underAny($img, ['header', 'nav', 'footer']);
            // <picture> più vicino (il parser HTML di libxml non conosce <source> come elemento vuoto e può annidarci l'<img>)
            $picture = null;
            for ($p = $img->parentNode, $i = 0; $p instanceof DOMElement && $i < 4; $p = $p->parentNode, $i++) if (strtolower($p->nodeName) === 'picture') { $picture = $p; break; }

            if (!$img->hasAttribute('alt')) $out[] = ['img_alt', $label, ''];
            if (!$img->hasAttribute('width') || !$img->hasAttribute('height')) $out[] = ['img_dims', $label, ''];

            // file esistenti: <img> e tutti i candidati dei <source>
            if ($this->local($src) === null && $this->isOwn($src)) $out[] = ['broken_img', $label, ''];
            $sources = [];
            if ($picture) foreach ($picture->getElementsByTagName('source') as $s) {
                $cands = self::srcset($s->getAttribute('srcset'));
                foreach ($cands as $c) if ($this->isOwn($c['url']) && $this->local($c['url']) === null) $out[] = ['broken_source', $label, $c['url']];
                $sources[] = ['type' => strtolower($s->getAttribute('type')), 'cands' => $cands, 'sizes' => $s->getAttribute('sizes')];
            }
            if ($img->hasAttribute('srcset')) $sources[] = ['type' => '', 'cands' => self::srcset($img->getAttribute('srcset')), 'sizes' => $img->getAttribute('sizes')];

            if ($isSvg) continue;
            // candidata LCP
            $width = (int)$img->getAttribute('width');
            if ($inMain && ($width === 0 || $width >= 200)) {
                $big++;
                if (!$lcpDone && $big <= 2 && $this->textBefore($img, $main) < 600) {
                    if (strtolower($img->getAttribute('loading')) === 'lazy') $out[] = ['lcp_lazy', $label, ''];
                    elseif (strtolower($img->getAttribute('fetchpriority')) !== 'high') $out[] = ['lcp_priority', $label, ''];
                    $lcpDone = true; // una sola candidata per pagina
                } elseif ($big > 3 && strtolower($img->getAttribute('loading')) !== 'lazy') $out[] = ['offscreen_eager', $label, ''];
            }

            // peso e misura di ciò che scarica il browser
            foreach (['mobile' => self::MOBILE, 'desktop' => self::DESKTOP] as $dev => [$vw, $dpr]) {
                $sizes = $sources[0]['sizes'] ?? $img->getAttribute('sizes');
                $shown = self::shownWidth($sizes, $vw, $width);
                $pick = $this->pick($sources, $src, $shown * $dpr);
                if ($pick === null) continue;
                [$url, $pw, $bytes, $type] = $pick;
                if ($dev === 'mobile' && $bytes > $this->maxKb * 1024) $out[] = ['heavy', $label, sprintf('%s: %d KB (limite %d KB)', $url, (int)round($bytes / 1024), $this->maxKb)];
                if ($pw > 0 && $shown > 0 && $pw > 2 * $shown * max(1.0, $dpr) && $bytes > 30 * 1024) { $out[] = ['oversized', $label, sprintf('%s: %d px per %d px mostrati (%s)', $url, $pw, $shown, $dev === 'mobile' ? 'telefono' : 'computer')]; break; }
            }
            $modern = array_filter($sources, fn($s) => in_array($s['type'], ['image/webp', 'image/avif'], true) || array_filter($s['cands'], fn($c) => preg_match('/\.(webp|avif)(\?|$)/i', $c['url'])));
            if (!$modern && preg_match('/\.(jpe?g|png)(\?|$)/i', $src) && ($sz = $this->size($src)) && $sz[2] > 100 * 1024) $out[] = ['no_modern', $label, (int)round($sz[2] / 1024) . ' KB'];
        }
        return $out;
    }

    /** Candidati di un srcset. @return list<array{url:string,w:int}> */
    public static function srcset(string $s): array
    {
        $out = [];
        foreach (preg_split('/,\s+/', trim($s)) ?: [] as $part) {
            if (trim($part) === '') continue;
            $bits = preg_split('/\s+/', trim($part));
            $out[] = ['url' => html_entity_decode((string)$bits[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'w' => isset($bits[1]) && preg_match('/^(\d+)w$/', $bits[1], $m) ? (int)$m[1] : 0];
        }
        return $out;
    }

    /** Larghezza mostrata in px CSS per un viewport: dal primo "sizes" che vale, altrimenti dall'attributo width (al massimo il viewport). */
    public static function shownWidth(string $sizes, int $viewport, int $attrWidth): int
    {
        if (trim($sizes) !== '') {
            foreach (explode(',', $sizes) as $part) {
                $part = trim($part);
                if (!preg_match('/^(?:\((min|max)-width:\s*(\d+)px\)\s+)?(\d+(?:\.\d+)?)(vw|px)$/', $part, $m)) {
                    if (preg_match('/^\(/', $part)) continue; // condizione non riconosciuta
                    break;
                }
                if ($m[1] === 'max' && $viewport > (int)$m[2]) continue;
                if ($m[1] === 'min' && $viewport < (int)$m[2]) continue;
                return (int)round($m[4] === 'vw' ? $viewport * (float)$m[3] / 100 : (float)$m[3]);
            }
        }
        return $attrWidth > 0 ? min($attrWidth, $viewport) : $viewport;
    }

    /** File scelto dal browser: primo <source> utile (AVIF/WebP), candidato più piccolo che basta. @return ?array{string,int,int,string} */
    private function pick(array $sources, string $src, float $need): ?array
    {
        foreach ($sources as $s) {
            $cands = array_values(array_filter($s['cands'], fn($c) => $c['w'] > 0 && $this->size($c['url']) !== null));
            if (!$cands) continue;
            usort($cands, fn($a, $b) => $a['w'] <=> $b['w']);
            $c = end($cands);
            foreach ($cands as $x) if ($x['w'] >= $need) { $c = $x; break; }
            $sz = $this->size($c['url']);
            return [$c['url'], $c['w'], $sz[2], $s['type']];
        }
        $sz = $this->size($src);
        return $sz ? [$src, $sz[0], $sz[2], ''] : null;
    }

    /** Larghezza, altezza e peso di un file del sito, o null. @return ?array{int,int,int} */
    private function size(string $url): ?array
    {
        if (array_key_exists($url, $this->sizeCache)) return $this->sizeCache[$url];
        $f = $this->local($url);
        $info = $f ? @getimagesize($f) : false;
        return $this->sizeCache[$url] = $f ? [(int)($info[0] ?? 0), (int)($info[1] ?? 0), (int)filesize($f)] : null;
    }

    /**
     * Misure di un file immagine. getimagesize() non legge gli SVG: si usano width/height del tag <svg> (numeri o px),
     * altrimenti il viewBox. Il file non viene interpretato come XML (nessuna entità esterna). @return ?array{int,int}
     */
    public static function dimensions(string $file): ?array
    {
        $info = @getimagesize($file);
        if ($info && $info[0] > 0 && $info[1] > 0) return [(int)$info[0], (int)$info[1]];
        if (!preg_match('/\.svg$/i', $file)) return null;
        $head = (string)preg_replace('/<!--.*?-->/s', '', (string)@file_get_contents($file, false, null, 0, 65536));
        if (!preg_match('/<svg\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', $head, $m)) return null;
        $attr = static fn(string $n): string => preg_match('/\s' . $n . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $m[0], $a) ? trim($a[1] !== '' ? $a[1] : ($a[2] ?? '')) : '';
        $px = static fn(string $v): float => preg_match('/^(\d+(?:\.\d+)?)(?:px)?$/i', $v, $a) ? (float)$a[1] : 0.0;
        [$w, $h] = [$px($attr('width')), $px($attr('height'))];
        $box = preg_split('/[\s,]+/', $attr('viewBox')) ?: [];
        [$bw, $bh] = count($box) === 4 ? [$px($box[2]), $px($box[3])] : [0.0, 0.0];
        if ($bw > 0 && $bh > 0) {
            if ($w > 0 && $h <= 0) $h = $w * $bh / $bw;
            elseif ($h > 0 && $w <= 0) $w = $h * $bw / $bh;
            elseif ($w <= 0) [$w, $h] = [$bw, $bh];
        }
        return $w > 0 && $h > 0 ? [max(1, (int)round($w)), max(1, (int)round($h))] : null;
    }

    /** L'indirizzo è di questo sito (relativo alla radice o con il nostro host)? */
    private function isOwn(string $url): bool
    {
        if (str_starts_with($url, '//')) $url = 'https:' . $url;
        if (preg_match('#^https?://([^/]+)#i', $url, $m)) {
            $h = strtolower($m[1]);
            $bare = preg_replace('/^www\./', '', strtolower($this->host));
            return $bare !== '' && ($h === $bare || $h === 'www.' . $bare);
        }
        return str_starts_with($url, '/');
    }

    /** File statico del sito per un indirizzo (cartella → index.html se $page), o null. Mai fuori dalla cartella del sito. */
    public function local(string $url, bool $page = false): ?string
    {
        if (!$this->isOwn($url)) return null;
        $path = rawurldecode((string)parse_url(str_starts_with($url, '//') ? 'https:' . $url : $url, PHP_URL_PATH));
        if ($path === '' || str_contains($path, '..') || str_contains($path, "\0")) return null;
        $f = rtrim($this->docroot, '/') . $path;
        if ($page && (str_ends_with($path, '/') || is_dir($f))) $f = rtrim($f, '/') . '/index.html';
        return is_file($f) && !is_link($f) ? $f : null;
    }

    private function inside(DOMNode $n, DOMNode $anc): bool
    {
        for ($p = $n->parentNode; $p; $p = $p->parentNode) if ($p === $anc) return true;
        return false;
    }

    private function underAny(DOMNode $n, array $tags): bool
    {
        for ($p = $n->parentNode; $p instanceof DOMElement; $p = $p->parentNode) if (in_array(strtolower($p->nodeName), $tags, true)) return true;
        return false;
    }

    /** Caratteri di testo del contenuto principale prima della foto. */
    private function textBefore(DOMElement $img, DOMNode $main): int
    {
        $n = 0;
        $x = new DOMXPath($img->ownerDocument);
        // l'unione XPath restituisce i nodi in ordine di documento: si somma il testo fino alla foto
        foreach ($x->query('.//img | .//text()[not(ancestor::script) and not(ancestor::style)]', $main) as $t) {
            if ($t === $img || $t->isSameNode($img)) return $n;
            if ($t instanceof DOMText) $n += mb_strlen(trim($t->textContent));
        }
        return $n;
    }
}
