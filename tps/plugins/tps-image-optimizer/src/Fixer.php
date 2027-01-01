<?php
declare(strict_types=1);
/**
 * TPS Image Optimizer — correzione degli errori foto secondo i parametri Google (Lighthouse/PageSpeed).
 *
 * Correzioni applicate alla pagina pubblicata (file statico), in modo reversibile e registrato:
 *  - img_alt: alt descrittivo dal titolo della pagina o dal nome file ripulito (mai keyword stuffing);
 *  - img_dims: width/height reali del file, SVG compresi (niente CLS);
 *  - lcp_lazy / lcp_priority: prima foto grande eager + fetchpriority="high";
 *  - offscreen_eager: loading="lazy" + decoding="async";
 *  - heavy / oversized / no_modern: variante WebP ridimensionata e compressa accanto all'originale
 *    (originale mai toccato né rinominato: i link esistenti restano validi), src aggiornato alla variante.
 * Non correggibili in sicurezza dal plugin: broken_img / broken_source (il file manca: va ricaricato
 * o va cambiato il riferimento nell'editor) — il pulsante lo spiega invece di inventare una foto.
 * Le pagine statiche vengono sovrascritte a ogni pubblicazione: la correzione automatica
 * (spenta all'inizio, si attiva nelle Impostazioni) le riapplica a ogni controllo notturno.
 */
final class TpsImgFixer
{
    public const FIXABLE = ['img_alt', 'img_dims', 'lcp_lazy', 'lcp_priority', 'offscreen_eager', 'heavy', 'oversized', 'no_modern'];

    public function __construct(private readonly string $docroot, private readonly string $host, private readonly int $webpQ = 75) {}

    /**
     * Corregge un errore su una pagina. $page e $img devono venire dal controllo (audit.json):
     * la pagina deve stare in sitemap e la foto deve esistere davvero in quella pagina.
     * @return array{ok:bool,msg:string}
     */
    public function fix(string $code, string $page, string $img): array
    {
        if (!isset(TpsImgAudit::LABELS[$code])) return ['ok' => false, 'msg' => 'Codice errore sconosciuto.'];
        if (!in_array($code, self::FIXABLE, true)) {
            return ['ok' => false, 'msg' => 'Non correggibile in automatico: il file della foto manca sul server. Ricarica la foto o cambia il riferimento nell\'editor, poi premi "Controlla le pagine adesso".'];
        }
        $audit = new TpsImgAudit($this->docroot, $this->host);
        if (!in_array($page, $audit->pages(), true)) return ['ok' => false, 'msg' => 'Pagina non presente nella sitemap: correzione rifiutata.'];
        $file = $audit->local($page, true);
        if ($file === null) return ['ok' => false, 'msg' => 'File della pagina non trovato sul server.'];
        $html = (string)file_get_contents($file);
        $tag = self::findImgTag($html, $img, $code);
        if ($tag === null) return ['ok' => false, 'msg' => 'Foto non trovata nella pagina (forse già corretta o pagina ripubblicata): riesegui il controllo.'];

        [$newTag, $msg] = $this->correct($code, $tag, $html, $img);
        if ($newTag === $tag) return ['ok' => false, 'msg' => $msg];
        $pos = strpos($html, $tag);
        $out = substr($html, 0, $pos) . $newTag . substr($html, $pos + strlen($tag));
        if (file_put_contents($file, $out, LOCK_EX) === false) return ['ok' => false, 'msg' => 'Scrittura della pagina non riuscita (permessi).'];
        return ['ok' => true, 'msg' => $msg];
    }

    /** Corregge tutti gli errori correggibili di un controllo. @return array{fixed:int,notes:list<string>} */
    public function fixAll(array $audit, int $cap = 200): array
    {
        $fixed = 0;
        $notes = [];
        // Prima gli attributi (alt/dimensioni/priorità/lazy), poi le varianti WebP che cambiano il src.
        $order = ['img_alt', 'img_dims', 'lcp_lazy', 'lcp_priority', 'offscreen_eager', 'heavy', 'oversized', 'no_modern'];
        $issues = (array)($audit['issues'] ?? []);
        uksort($issues, fn($a, $b) => array_search($a, $order, true) <=> array_search($b, $order, true));
        foreach ($issues as $code => $list) {
            if (!in_array($code, self::FIXABLE, true)) continue;
            foreach ((array)$list as $x) {
                if ($fixed >= $cap) break 2;
                $r = $this->fix((string)$code, (string)($x['page'] ?? ''), (string)($x['img'] ?? ''));
                if ($r['ok']) { $fixed++; $notes[] = $code . ' ' . ($x['page'] ?? '') . ' ' . ($x['img'] ?? '') . ': ' . $r['msg']; }
            }
        }
        return ['fixed' => $fixed, 'notes' => $notes];
    }

    /** @return array{string,string} [tag corretto, messaggio] */
    private function correct(string $code, string $tag, string $html, string $img): array
    {
        switch ($code) {
            case 'img_alt':
                if (preg_match('/\balt\s*=\s*"[^"]+"/i', $tag) || preg_match('/\brole\s*=\s*"presentation"/i', $tag) || preg_match('/\baria-hidden\s*=\s*"true"/i', $tag)) {
                    return [$tag, 'Alt già presente o foto decorativa: nessuna correzione.'];
                }
                $alt = self::altText($html, $img);
                return [self::setAttr($tag, 'alt', $alt), 'Alt aggiunto: "' . $alt . '".'];
            case 'img_dims':
                $local = (new TpsImgAudit($this->docroot, $this->host))->local($img);
                $dims = $local ? TpsImgAudit::dimensions($local) : null;
                if (!$dims) return [$tag, 'Dimensioni del file non leggibili: correzione non applicata.'];
                [$w, $h] = $dims;
                $attrW = preg_match('/\bwidth\s*=\s*"(\d+)"/i', $tag, $m) ? (int)$m[1] : 0;
                if ($attrW > 0 && $w > 0) { $h = max(1, (int)round($attrW * $h / $w)); $w = $attrW; }
                $t = self::setAttr(self::setAttr($tag, 'width', (string)$w), 'height', (string)$h);
                return [$t, "Dimensioni dichiarate {$w}×{$h} (niente spostamenti di pagina)."];
            case 'lcp_lazy':
            case 'lcp_priority':
                $t = self::setAttr(self::setAttr($tag, 'loading', 'eager'), 'fetchpriority', 'high');
                return [$t, 'Prima foto grande: caricamento immediato con fetchpriority="high".'];
            case 'offscreen_eager':
                $t = self::setAttr(self::setAttr($tag, 'loading', 'lazy'), 'decoding', 'async');
                return [$t, 'Foto lontana dalla parte visibile: loading="lazy".'];
            case 'heavy':
            case 'oversized':
            case 'no_modern':
                return $this->webpVariant($tag, $img);
        }
        return [$tag, 'Nessuna correzione disponibile.'];
    }

    /** Variante WebP ridimensionata/compressa accanto all'originale; src aggiornato, originale intatto. */
    private function webpVariant(string $tag, string $img): array
    {
        $local = (new TpsImgAudit($this->docroot, $this->host))->local($img);
        if ($local === null) return [$tag, 'File della foto non trovato: variante non creata.'];
        if (!function_exists('imagewebp')) return [$tag, 'Il server non sa scrivere WebP (GD): variante non creata.'];
        $info = @getimagesize($local);
        if (!$info) return [$tag, 'Foto non leggibile: variante non creata.'];
        $attrW = preg_match('/\bwidth\s*=\s*"(\d+)"/i', $tag, $m) ? (int)$m[1] : 0;
        $targetW = min((int)$info[0], $attrW > 0 ? max(480, $attrW * 2) : 1200, 1600);
        $path = (string)parse_url($img, PHP_URL_PATH);
        $variantPath = preg_replace('/\.(jpe?g|png|webp)$/i', '-opt-' . $targetW . '.webp', $path);
        if ($variantPath === $path || $variantPath === null) return [$tag, 'Formato non convertibile in sicurezza.'];
        $variantFile = rtrim($this->docroot, '/') . $variantPath;
        if (!is_file($variantFile) || filemtime($variantFile) < filemtime($local)) {
            $src = match ($info[2]) {
                IMAGETYPE_JPEG => @imagecreatefromjpeg($local),
                IMAGETYPE_PNG => @imagecreatefrompng($local),
                IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($local) : false,
                default => false,
            };
            if (!$src) return [$tag, 'Foto non decodificabile dal server: variante non creata.'];
            $scaled = $targetW < (int)$info[0] ? imagescale($src, $targetW) : $src;
            if (!$scaled || !imagewebp($scaled, $variantFile, $this->webpQ)) return [$tag, 'Scrittura della variante WebP non riuscita.'];
        }
        $before = (int)filesize($local);
        $after = (int)filesize($variantFile);
        if ($after >= $before && str_ends_with(strtolower($path), '.webp')) return [$tag, 'La variante non sarebbe più leggera: nessuna modifica.'];
        $t = self::setAttr($tag, 'src', $variantPath);
        $t = preg_replace('/\bsrcset\s*=\s*"[^"]*"/i', '', $t) ?? $t;
        return [$t, sprintf('Variante WebP %d px creata accanto all\'originale (%d KB invece di %d KB); originale intatto.', $targetW, (int)round($after / 1024), (int)round($before / 1024))];
    }

    /** Alt descrittivo: titolo pagina ripulito dal nome sito, altrimenti nome file ripulito. Mai parole chiave a ripetizione. */
    public static function altText(string $html, string $img): string
    {
        $title = '';
        if (preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m)) $title = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8'));
        $title = trim((string)preg_replace('/\s*[|\-–—]\s*[^|\-–—]{2,40}$/u', '', $title));
        if (mb_strlen($title) >= 12) return mb_substr($title, 0, 150);
        $name = pathinfo((string)parse_url($img, PHP_URL_PATH), PATHINFO_FILENAME);
        $name = trim((string)preg_replace('/[-_]+/', ' ', preg_replace('/-\d{2,4}$/', '', $name) ?? $name));
        return $name !== '' ? mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1) : 'Foto';
    }

    /** Primo tag <img> con quel src, come stringa originale (per sostituirlo senza riformattare la pagina). */
    /** Con foto ripetute nella pagina sceglie il tag che mostra davvero l'errore, non il primo con quel src. */
    public static function findImgTag(string $html, string $src, string $code = ''): ?string
    {
        if (!preg_match_all('/<img\b[^>]*>/i', $html, $m)) return null;
        $first = null;
        foreach ($m[0] as $tag) {
            $match = (preg_match('/\bsrc\s*=\s*"([^"]*)"/i', $tag, $s) && html_entity_decode($s[1], ENT_QUOTES, 'UTF-8') === $src)
                || (preg_match("/\\bsrc\\s*=\\s*'([^']*)'/i", $tag, $s) && html_entity_decode($s[1], ENT_QUOTES, 'UTF-8') === $src);
            if (!$match) continue;
            $first ??= $tag;
            $shows = match ($code) {
                'img_alt' => !preg_match('/\balt\s*=\s*"[^"]+"/i', $tag),
                'img_dims' => !preg_match('/\bwidth\s*=/i', $tag) || !preg_match('/\bheight\s*=/i', $tag),
                'lcp_lazy' => (bool)preg_match('/\bloading\s*=\s*"lazy"/i', $tag),
                'lcp_priority' => !preg_match('/\bfetchpriority\s*=\s*"high"/i', $tag),
                'offscreen_eager' => !preg_match('/\bloading\s*=\s*"lazy"/i', $tag),
                default => true,
            };
            if ($shows) return $tag;
        }
        return $first;
    }

    public static function setAttr(string $tag, string $name, string $value): string
    {
        $attr = $name . '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"';
        if (preg_match('/\b' . $name . '\s*=\s*"[^"]*"/i', $tag)) return preg_replace('/\b' . $name . '\s*=\s*"[^"]*"/i', $attr, $tag, 1) ?? $tag;
        if (preg_match("/\\b" . $name . "\\s*=\\s*'[^']*'/i", $tag)) return preg_replace("/\\b" . $name . "\\s*=\\s*'[^']*'/i", $attr, $tag, 1) ?? $tag;
        return preg_replace('/\s*\/?>$/', ' ' . $attr . '>', $tag, 1) ?? $tag;
    }
}
