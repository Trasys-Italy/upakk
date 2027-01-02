<?php
declare(strict_types=1);
/**
 * TPS Core — Markdown dei contenuti in HTML, identico a quello di Astro (fase 2 dell'editor: pagine generate dal Core).
 *
 * "Markdown TPS": il sottoinsieme che l'editor permette e che i contenuti usano. Paragrafi, titoli (## … ######),
 * elenchi puntati e numerati (anche annidati), citazioni, tabelle GFM, grassetto, corsivo, codice in linea,
 * collegamenti, a capo forzato, righe orizzontali. Niente HTML (lo rifiuta già l'archivio).
 * Come Astro (@astrojs/markdown-remark, impostazioni predefinite): GFM, tipografia "smartypants" (virgolette, apostrofi,
 * "--" → trattino lungo, puntini) e id dei titoli alla maniera di github-slugger.
 * Immagini con indirizzo assoluto ("/media/…", "https://…"). I costrutti che qui non si sanno rendere come Astro (blocchi di
 * codice, note, indirizzi nudi…) li riconosce unsupported(): quelle pagine le pubblica GitHub, mai una versione diversa.
 * La prova "HTML identico" (tests/content-markdown.php contro l'uscita di Astro) garantisce l'equivalenza: un costrutto
 * non coperto non deve passare al Core finché la prova non è verde.
 */
/** Testo con un costrutto che il Core non rende come Astro: la pagina la pubblica GitHub. */
final class TpsMarkdownUnsupported extends RuntimeException {}

final class TpsMarkdown
{
    /** @var array<string,int> */ private array $slugs = [];

    public static function render(string $md): string { return (new self())->blocks(self::lines($md)); }

    /** Costrutto di Astro che il Core non copre, o null. Si guarda il testo senza codice in linea, immagini e collegamenti. */
    public static function unsupported(string $md): ?string
    {
        $md = implode("\n", self::lines($md));
        if (preg_match('/^[ >]*(?:```|~~~)/m', $md)) return 'blocco di codice';
        $s = preg_replace('/(`+)(.+?)\1/s', 'x', $md) ?? $md;
        $s = preg_replace(['/\\\\\n/', '/\\\\[!-\/:-@\[-`{-~]/'], ["  \n", 'y'], $s) ?? $s;
        if (preg_match('/!\[[^\]]*\]\(\s*<?(?!\/|https?:)/', $s)) return 'immagine con indirizzo relativo';
        $s = preg_replace(self::IMAGE, 'x', $s) ?? $s;
        $s = preg_replace([self::LINK, '~<https?://[^\s<>]+>~'], 'x', $s) ?? $s;
        foreach ([
            'immagine' => '/!\[/', 'nota o riferimento' => '/\[\^|^ {0,3}\[[^\]]+\]:|\]\[/m', 'casella di controllo' => '/^[ >]*(?:[-*+]|\d+[.)]) +\[[ xX]\] /m',
            'indirizzo senza collegamento' => '~https?://|\bwww\.|[\w.+-]+@[\w-]+\.\w~i', 'testo barrato' => '/~[^\s~]/', 'HTML' => '~<[a-z/!?]~i', 'entità HTML' => '/&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]*);/i',
            'titolo sottolineato' => '/^ {0,3}[^\s|][^\n]*\n[ >]*(?:=+|-+) *$/m', 'elenco su due livelli nella stessa riga' => '/^[ >]*(?:[-*+]|\d+[.)]) +(?:[-*+]|\d+[.)])(?: |$)|^ *[-*+] +-+ *$/m', 'virgolette dopo un a capo forzato' => '/ {2,}\n[ >]*["\']/', 'asterischi ambigui' => '/\*{4,}|\*\*\*[^*\n]+\*(?!\*\*)/', 'codice rientrato' => '/(?:\A|^(?! |[-*+] |\d+[.)] )[^\n]*\n(?: *\n)+) {4,}\S/m',
        ] as $what => $re) if (preg_match($re, $s)) return $what;
        return null;
    }

    private const IMAGE = '/!\[((?:[^\[\]]|\[[^\[\]]*\])*)\]\(\s*<?([^\s()<>]*(?:\([^\s()]*\)[^\s()<>]*)*)>?(?:\s+(?:"([^"]*)"|\'([^\']*)\'))?\s*\)/u';
    private const LINK = '/\[((?:[^\[\]]|\[[^\[\]]*\])*)\]\(\s*<?([^\s()<>]*(?:\([^\s()]*\)[^\s()<>]*)*)>?(?:\s+(?:"([^"]*)"|\'([^\']*)\'))?\s*\)/u';

    /** @return list<string> */
    private static function lines(string $md): array
    {
        $md = str_replace(["\r\n", "\r"], "\n", $md);
        $md = str_replace("\t", '    ', $md);
        return explode("\n", rtrim($md, "\n"));
    }

    // ------------------------------------------------------------------ blocchi

    /** @param list<string> $lines */
    private function blocks(array $lines): string
    {
        $out = [];
        $n = count($lines);
        for ($i = 0; $i < $n;) {
            $l = $lines[$i];
            if (trim($l) === '') { $i++; continue; }
            if (preg_match('/^ {0,3}(#{1,6})(?:[ \t]+(.*?))?(?:[ \t]+#+)?[ \t]*$/', $l, $m)) {
                $lvl = strlen($m[1]);
                $text = trim($m[2] ?? '');
                $inner = $this->inline($text);
                $id = $this->slug(self::plain($inner));
                $out[] = "<h$lvl id=\"" . self::attr($id) . "\">$inner</h$lvl>";
                $i++; continue;
            }
            if (preg_match('/^ {0,3}((?:\*[ \t]*){3,}|(?:-[ \t]*){3,}|(?:_[ \t]*){3,})$/', $l)) { $out[] = '<hr>'; $i++; continue; }
            if (preg_match('/^ {0,3}>/', $l)) {
                $q = [];
                while ($i < $n && trim($lines[$i]) !== '') { $q[] = preg_replace('/^ {0,3}> ?/', '', $lines[$i]); $i++; }
                $out[] = "<blockquote>\n" . $this->blocks($q) . "\n</blockquote>";
                continue;
            }
            if (self::listMarker($l) !== null) { [$html, $i] = $this->listAt($lines, $i); $out[] = $html; continue; }
            if ($i + 1 < $n && str_contains($l, '|') && self::isDelimiterRow($lines[$i + 1])) { [$html, $i] = $this->tableAt($lines, $i); $out[] = $html; continue; }
            // paragrafo: fino a riga vuota o a un blocco che interrompe
            $p = [];
            while ($i < $n && trim($lines[$i]) !== '') {
                $x = $lines[$i];
                if ($p && (preg_match('/^ {0,3}(#{1,6})([ \t]|$)/', $x) || preg_match('/^ {0,3}>/', $x) || self::interruptsParagraph($x))) break;
                $p[] = $x; $i++;
            }
            $out[] = '<p>' . $this->inline(self::joinParagraph($p)) . '</p>';
        }
        return implode("\n", $out);
    }

    /** Righe del paragrafo: rientri iniziali tolti; "  " o "\" a fine riga = a capo forzato. */
    private static function joinParagraph(array $p): string
    {
        $s = '';
        $last = count($p) - 1;
        foreach ($p as $k => $x) {
            $x = ltrim($x, ' ');
            if ($k < $last) {
                if (preg_match('/ {2,}$/', $x)) $x = rtrim($x, ' ') . "\u{1}BR\u{1}";
                elseif (str_ends_with($x, '\\') && !str_ends_with($x, '\\\\')) $x = substr($x, 0, -1) . "\u{1}BR\u{1}";
                else $x = rtrim($x, ' ');
                $s .= $x . "\n";
            } else $s .= rtrim($x, ' ');
        }
        return $s;
    }

    private static function interruptsParagraph(string $x): bool
    {
        if (preg_match('/^ {0,3}((?:\*[ \t]*){3,}|(?:-[ \t]*){3,}|(?:_[ \t]*){3,})$/', $x)) return true;
        $m = self::listMarker($x);
        // un elenco interrompe un paragrafo se non è vuoto; quello numerato solo se parte da 1
        return $m !== null && trim($m['rest']) !== '' && (!$m['ordered'] || $m['start'] === 1);
    }

    /** @return array{ordered:bool,char:string,start:int,indent:int,content:int,rest:string}|null */
    private static function listMarker(string $l): ?array
    {
        if (preg_match('/^( {0,3})([-*+])( {1,4}|$)(.*)$/', $l, $m) && !preg_match('/^ {0,3}((?:\*[ \t]*){3,}|(?:-[ \t]*){3,})$/', $l))
            return ['ordered' => false, 'char' => $m[2], 'start' => 0, 'indent' => strlen($m[1]), 'content' => strlen($m[1]) + 1 + max(1, strlen($m[3])), 'rest' => $m[4]];
        if (preg_match('/^( {0,3})(\d{1,9})([.)])( {1,4}|$)(.*)$/', $l, $m))
            return ['ordered' => true, 'char' => $m[3], 'start' => (int)$m[2], 'indent' => strlen($m[1]), 'content' => strlen($m[1]) + strlen($m[2]) + 1 + max(1, strlen($m[4])), 'rest' => $m[5]];
        return null;
    }

    /** Elenco a partire dalla riga $i. @return array{0:string,1:int} */
    private function listAt(array $lines, int $i): array
    {
        $first = self::listMarker($lines[$i]);
        $n = count($lines);
        $items = []; $loose = false; $blankBetween = false;
        while ($i < $n) {
            $m = self::listMarker($lines[$i]);
            if ($m === null || $m['ordered'] !== $first['ordered'] || $m['char'] !== $first['char']) break;
            $body = [$m['rest']];
            $i++;
            $sawBlank = false;
            while ($i < $n) {
                $x = $lines[$i];
                if (trim($x) === '') { $sawBlank = true; $body[] = ''; $i++; continue; }
                $ind = strlen($x) - strlen(ltrim($x, ' '));
                if ($ind >= $m['content']) { $body[] = substr($x, $m['content']); $i++; continue; }
                if (!$sawBlank && self::listMarker($x) === null && !preg_match('/^ {0,3}(#|>)/', $x)) { $body[] = $x; $i++; continue; } // continuazione pigra
                break;
            }
            while ($body && end($body) === '') { array_pop($body); $blankBetween = true; }
            if (in_array('', $body, true)) $loose = true;
            $items[] = $body;
            if ($i < $n && trim($lines[$i - 1]) === '' && ($next = self::listMarker($lines[$i])) !== null && $next['ordered'] === $first['ordered'] && $next['char'] === $first['char']) $loose = $loose || $blankBetween;
            $blankBetween = false;
        }
        $tag = $first['ordered'] ? 'ol' : 'ul';
        $attr = $first['ordered'] && $first['start'] !== 1 ? ' start="' . $first['start'] . '"' : '';
        $lis = [];
        foreach ($items as $body) {
            $inner = $this->blocks($body);
            if (!$loose && preg_match('~^<p>((?:(?!</p>).)*)</p>$~Ds', $inner, $one)) { $lis[] = "<li>{$one[1]}</li>"; continue; } // un solo paragrafo, anche su più righe
            if (!$loose) $inner = preg_replace('~^<p>(.*?)</p>$~ms', '$1', $inner) ?? $inner; // elenco stretto: niente <p>
            if (!$loose) $inner = preg_replace('~<p>((?:(?!</p>).)*)</p>(?=\n<(?:ul|ol)>)~s', '$1', $inner) ?? $inner;
            $lis[] = $loose || str_contains($inner, "\n") ? "<li>" . ($loose ? "\n" : '') . $inner . ($loose || str_contains($inner, "\n") ? "\n" : '') . "</li>" : "<li>$inner</li>";
        }
        return ["<$tag$attr>\n" . implode("\n", $lis) . "\n</$tag>", $i];
    }

    private static function isDelimiterRow(string $l): bool
    {
        $c = self::cells($l);
        if (!$c) return false;
        foreach ($c as $x) if (!preg_match('/^:?-+:?$/', trim($x))) return false;
        return true;
    }
    /** @return list<string> */
    private static function cells(string $l): array
    {
        $l = trim($l);
        if (str_starts_with($l, '|')) $l = substr($l, 1);
        if (str_ends_with($l, '|') && !str_ends_with($l, '\\|')) $l = substr($l, 0, -1);
        $out = []; $cur = '';
        for ($k = 0, $len = strlen($l); $k < $len; $k++) {
            if ($l[$k] === '\\' && ($l[$k + 1] ?? '') === '|') { $cur .= '|'; $k++; continue; }
            if ($l[$k] === '|') { $out[] = $cur; $cur = ''; continue; }
            $cur .= $l[$k];
        }
        $out[] = $cur;
        return array_map('trim', $out);
    }
    /** @return array{0:string,1:int} */
    private function tableAt(array $lines, int $i): array
    {
        $head = self::cells($lines[$i]);
        $align = array_map(fn($d) => str_starts_with(trim($d), ':') && str_ends_with(trim($d), ':') ? 'center' : (str_ends_with(trim($d), ':') ? 'right' : (str_starts_with(trim($d), ':') ? 'left' : '')), self::cells($lines[$i + 1]));
        $i += 2;
        $rows = [];
        while ($i < count($lines) && trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) { $rows[] = self::cells($lines[$i]); $i++; }
        $cell = function (string $tag, string $v, int $k) use ($align) {
            $a = $align[$k] ?? '';
            return "<$tag" . ($a ? " align=\"$a\"" : '') . '>' . $this->inline($v) . "</$tag>";
        };
        $h = "<table>\n<thead>\n<tr>\n";
        foreach ($head as $k => $v) $h .= $cell('th', $v, $k) . "\n";
        $h .= "</tr>\n</thead>";
        if ($rows) {
            $h .= "\n<tbody>";
            foreach ($rows as $r) {
                $h .= "\n<tr>\n";
                foreach (array_keys($head) as $k) $h .= $cell('td', $r[$k] ?? '', $k) . "\n";
                $h .= '</tr>';
            }
            $h .= "\n</tbody>";
        }
        return [$h . "\n</table>", $i];
    }

    // ------------------------------------------------------------------ in linea

    /** @param list<string> $keep segnaposto già presi dal testo esterno (codice o immagine dentro un collegamento) */
    private function inline(string $s, array $keep = []): string
    {
        // 1. codice in linea e collegamenti diventano segnaposto; il resto si tratta come testo
        $hold = static function (string $html) use (&$keep): string { $keep[] = $html; return "\u{2}" . (count($keep) - 1) . "\u{3}"; };
        $s = preg_replace_callback('/(`+)(.+?)\1/s', fn($m) => $hold('<code>' . self::esc(self::codeText($m[2])) . '</code>'), $s) ?? $s;
        $s = preg_replace_callback('/\\\\([!"#$%&\'()*+,\-.\/:;<=>?@\[\\\\\]^_`{|}~])/', fn($m) => $hold(self::esc($m[1])), $s) ?? $s;
        // immagini: testo alternativo senza formattazione, né virgolette curve (come Astro)
        $s = preg_replace_callback(self::IMAGE, function ($m) use ($hold, &$keep) {
            $raw = fn(string $t): string => html_entity_decode(strip_tags(preg_replace_callback('/\x{2}(\d+)\x{3}/u', fn($k) => $keep[(int)$k[1]] ?? '', $t) ?? $t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $attr = fn(string $t): string => str_replace("'", '&#x27;', self::attr($t));
            $alt = str_replace(["\u{10}", "\u{11}", "\u{12}", "\u{13}"], '', $this->emphasis($m[1]));
            $title = ($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? '');
            return $hold('<img src="' . self::attr(self::url($m[2])) . '" alt="' . $attr($raw($alt)) . '"' . ($title !== '' ? ' title="' . $attr($raw($title)) . '"' : '') . '>');
        }, $s) ?? $s;
        $s = preg_replace_callback(self::LINK, function ($m) use ($hold) {
            $title = ($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? '');
            return $hold('<a href="' . self::attr(self::url($m[2])) . '"' . ($title !== '' ? ' title="' . self::attr(self::smarty($title)) . '"' : '') . ">\u{4}" . $m[1] . "\u{5}</a>");
        }, $s) ?? $s;
        $s = preg_replace_callback('~<(https?://[^\s<>]+)>~', fn($m) => $hold('<a href="' . self::attr($m[1]) . '">' . self::esc($m[1]) . '</a>'), $s) ?? $s;
        // 2. enfasi (** e __, poi * e _) sul testo
        $s = $this->emphasis($s);
        // 3. tipografia ed escape del testo, segnaposto ripristinati (il testo dei collegamenti segue le stesse regole)
        $s = self::smarty($s);
        $s = self::esc($s);
        $s = str_replace("\u{1}BR\u{1}", '<br>', $s);
        $s = str_replace(["\u{10}", "\u{11}", "\u{12}", "\u{13}"], ['<strong>', '</strong>', '<em>', '</em>'], $s);
        for ($k = 0; $k < 3 && str_contains($s, "\u{2}"); $k++)
            $s = preg_replace_callback('/\x{2}(\d+)\x{3}/u', function ($m) use ($keep) {
                return preg_replace_callback('/\x{4}(.*?)\x{5}/su', fn($t) => $this->inline($t[1], $keep), $keep[(int)$m[1]]) ?? '';
            }, $s) ?? $s;
        return $s;
    }

    /** Grassetto e corsivo: coppie di delimitatori con le regole di fianco (flanking) di CommonMark, semplificate. */
    private function emphasis(string $s): string
    {
        // ***testo*** = corsivo che contiene il grassetto (come Astro)
        $s = preg_replace('/(?<![\\\\*])\*\*\*(?=\S)(.+?)(?<=\S)\*\*\*(?!\*)/su', "\u{12}\u{10}$1\u{11}\u{13}", $s) ?? $s;
        $patterns = [
            ['/(?<![\\\\*])\*\*(?=\S)(.+?)(?<=\S)\*\*(?!\*)/su', 's'],
            ['/(?<![\w_])__(?=\S)(.+?)(?<=\S)__(?![\w_])/su', 's'],
            ['/(?<![\\\\*])\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?!\*)/su', 'e'],
            ['/(?<![\w_])_(?=[^\s_])(.+?)(?<=[^\s_])_(?![\w_])/su', 'e'],
        ];
        for ($round = 0; $round < 4; $round++) {
            $before = $s;
            foreach ($patterns as [$re, $t]) $s = preg_replace($re, $t === 's' ? "\u{10}$1\u{11}" : "\u{12}$1\u{13}", $s) ?? $s;
            if ($s === $before) break;
        }
        return $s;
    }

    private static function codeText(string $c): string
    {
        $c = str_replace("\n", ' ', $c);
        return strlen($c) > 2 && $c[0] === ' ' && $c[-1] === ' ' && trim($c) !== '' ? substr($c, 1, -1) : $c;
    }

    /** Tipografia come retext-smartypants (impostazioni di Astro): virgolette e apostrofi curvi, -- e ---, ... */
    public static function smarty(string $s): string
    {
        // come retext-smartypants con le opzioni di Astro: "--" diventa trattino lungo, "---" resta com'è
        $s = preg_replace('/(?<!-)--(?!-)/', "\u{2014}", $s) ?? $s;
        $s = str_replace('...', "\u{2026}", $s);
        // apostrofi e virgolette singole
        $s = preg_replace("/(?<=[\p{L}\p{N}])'(?=[\p{L}\p{N}])/u", "\u{2019}", $s) ?? $s;
        $s = preg_replace("/'(?=\d{2}s)/u", "\u{2019}", $s) ?? $s;
        $s = preg_replace("/(^|[\s(\[{\x{2014}\x{2013}-]|[\x{10}\x{12}]|\x{2}\d+\x{3})'(?=\S)/u", "$1\u{2018}", $s) ?? $s;
        $s = str_replace("'", "\u{2019}", $s);
        // virgolette doppie
        $s = preg_replace('/(^|[\s(\[{\x{2014}\x{2013}-]|[\x{10}\x{12}])"(?=\S)/u', "$1\u{201C}", $s) ?? $s;
        $s = str_replace('"', "\u{201D}", $s);
        return $s;
    }

    private static function url(string $u): string
    {
        return preg_replace_callback('/[^A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]/u', fn($m) => rawurlencode($m[0]), $u) ?? $u;
    }

    /** Testo senza tag, per l'id del titolo. */
    private static function plain(string $html): string { return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'); }

    /** Id dei titoli come github-slugger: minuscolo, punteggiatura tolta, spazi → trattini, duplicati numerati. */
    private function slug(string $text): string
    {
        $s = mb_strtolower($text, 'UTF-8');
        $s = preg_replace('/[^\p{L}\p{M}\p{N}\p{Pc} \-]/u', '', $s) ?? $s;
        $s = str_replace(' ', '-', $s);
        $base = $s; $k = $this->slugs[$base] ?? 0;
        $id = $k ? "$base-$k" : $base;
        while (isset($this->slugs[$id]) && $id !== $base) { $k++; $id = "$base-$k"; }
        $this->slugs[$base] = $k + 1;
        $this->slugs[$id] ??= 1;
        return str_ends_with($id, '-') ? substr($id, 0, -1) : $id; // come rehypeHeadingIds di Astro
    }

    private static function esc(string $s): string { return str_replace(['&', '<', '>'], ['&#x26;', '&#x3C;', '>'], $s); }
    private static function attr(string $s): string { return str_replace(['&', '"'], ['&#x26;', '&#x22;'], $s); }
}
