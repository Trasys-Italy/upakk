<?php
declare(strict_types=1);
/**
 * TPS Newsletter e Social — invio automatico di ogni nuovo contenuto (decisione del titolare uPakk, 05/12/2026).
 *
 * Fonte: il sito già pubblicato sul server, qualunque sia l'origine del contenuto (Markdown del repository o editor del
 * Core): <docroot>/sitemap.xml + la pagina HTML di ogni indirizzo. Un contenuto è "nuovo" se il suo indirizzo nella
 * lingua principale non è mai stato visto; è un contenuto (e non un indice) se la pagina è og:type=article con dati
 * strutturati Recipe / Article / BlogPosting / NewsArticle. Titolo, descrizione, immagine e indirizzi tradotti (hreflang)
 * si leggono dalla pagina stessa: l'email punta sempre a pagine che esistono.
 *
 * Al primo avvio i contenuti già online vengono solo registrati (nessuna email). Ogni nuovo contenuto crea una campagna
 * "auto" programmata dopo `delay_hours` (finestra in cui il pannello permette di vederla, fermarla o inviarla subito).
 */

final class TpsNewsletterAuto
{
    /** @var array<string,mixed> */ private array $a;

    /**
     * $cfg (dal Template): docroot, prefixes {"ricette": {it,en,pl etichetta}, …}, delay_hours, title_suffix,
     * subject {lang: "Nuova %s: %s"}, outro {lang}, utm (bool),
     * moved {"guide": "blog"}: sezioni che hanno cambiato directory (i contenuti già noti non ripartono come nuovi).
     */
    public function __construct(private readonly TpsNewsletter $nl, array $cfg)
    {
        if (empty($cfg['docroot']) || empty($cfg['prefixes'])) throw new InvalidArgumentException('newsletter auto: docroot e prefixes obbligatori');
        $this->a = $cfg + ['delay_hours' => 2, 'title_suffix' => '', 'subject' => [], 'outro' => [], 'utm' => true, 'moved' => []];
    }

    /**
     * Un giro: registra i contenuti nuovi e crea le campagne; ferma le campagne automatiche la cui pagina non c'è più.
     * @return array{seeded:int,new:list<string>,stopped:list<int>,skipped:string}
     */
    public function run(): array
    {
        $out = ['seeded' => 0, 'new' => [], 'stopped' => [], 'skipped' => ''];
        $pdo = $this->nl->db();
        $this->nl->setMeta('auto_last_run', $this->nl->now());
        $paths = $this->sitemapPaths();
        if ($paths === null) { $out['skipped'] = 'sitemap assente'; return $out; }
        $items = [];
        foreach ($paths as $p) if ($this->matches($p) && ($i = $this->page($p)) !== null) $items[$p] = $i;

        if ($this->nl->meta('auto_seeded') === null) {
            $ins = $pdo->prepare('INSERT OR IGNORE INTO known_pages (path, first_seen) VALUES (?, ?)');
            foreach (array_keys($items) as $p) { $ins->execute([$p, $this->nl->now()]); $out['seeded']++; }
            $this->nl->setMeta('auto_seeded', $this->nl->now());
            return $out;
        }
        $this->followMoves($pdo);
        $known = $pdo->query('SELECT path FROM known_pages')->fetchAll(PDO::FETCH_COLUMN);
        $known = array_flip($known);
        foreach ($items as $p => $item) {
            if (isset($known[$p])) continue;
            $id = $this->createFor($p, $item);
            $pdo->prepare('INSERT OR IGNORE INTO known_pages (path, first_seen, campaign_id) VALUES (?, ?, ?)')->execute([$p, $this->nl->now(), $id]);
            $out['new'][] = $p;
        }
        // contenuto tolto dal sito durante l'attesa: l'email non parte
        foreach ($this->nl->campaigns('scheduled', 500) as $c) {
            if ($c['kind'] !== 'auto' || !str_starts_with((string)$c['ref'], 'page:')) continue;
            if (!is_file($this->file(substr((string)$c['ref'], 5)))) { $this->nl->stop($c['id'], 'Pagina non più online: invio fermato.'); $out['stopped'][] = $c['id']; }
        }
        return $out;
    }

    /**
     * Sezione spostata in un'altra directory (es. /guide/ → /blog/): i contenuti già visti prendono il nuovo indirizzo,
     * così gli iscritti non ricevono di nuovo articoli vecchi e le email già programmate partono lo stesso.
     */
    private function followMoves(PDO $pdo): void
    {
        foreach ((array)$this->a['moved'] as $from => $to) {
            $q = $pdo->prepare('SELECT path FROM known_pages WHERE substr(path, 1, ?) = ?');
            $q->execute([strlen("/$from/"), "/$from/"]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $old) {
                $new = "/$to/" . substr($old, strlen("/$from/"));
                if (!is_file($this->file($new))) continue;
                $pdo->prepare('UPDATE OR REPLACE known_pages SET path = ? WHERE path = ?')->execute([$new, $old]);
                $pdo->prepare('UPDATE OR IGNORE campaigns SET ref = ? WHERE ref = ?')->execute(["page:$new", "page:$old"]);
            }
        }
    }

    public function last(): ?string { return $this->nl->meta('auto_last_run'); }

    /** @return list<string>|null percorsi della lingua principale presenti nella sitemap */
    public function sitemapPaths(): ?array
    {
        $f = rtrim((string)$this->a['docroot'], '/') . '/sitemap.xml';
        if (!is_file($f)) return null;
        preg_match_all('~<loc>\s*([^<\s]+)\s*</loc>~', (string)file_get_contents($f), $m);
        $out = [];
        foreach ($m[1] as $u) {
            $p = (string)parse_url(html_entity_decode($u, ENT_QUOTES | ENT_XML1, 'UTF-8'), PHP_URL_PATH);
            if ($p !== '' && preg_match('~^/(?:[a-z0-9][a-z0-9-]*/)+$~D', $p)) $out[$p] = true;
        }
        return array_keys($out);
    }

    /** /<prefisso>/<slug>/ con prefisso configurato (le altre lingue arrivano dagli hreflang). */
    private function matches(string $p): bool
    {
        $seg = explode('/', trim($p, '/'));
        return count($seg) === 2 && isset($this->a['prefixes'][$seg[0]]);
    }

    private function file(string $path): string
    {
        return rtrim((string)$this->a['docroot'], '/') . $path . 'index.html';
    }

    /**
     * Dati di un contenuto dalla sua pagina: null se la pagina non c'è o non è un contenuto.
     * @return array{kind:string,langs:array<string,array{title:string,description:string,image:string,url:string}>}|null
     */
    public function page(string $path): ?array
    {
        $first = (string)$this->nl->cfg['langs'][0];
        $main = $this->meta($path);
        if ($main === null || !$main['content']) return null;
        $langs = [$first => $main['data']];
        foreach ($main['alternates'] as $l => $url) {
            if ($l === $first || !in_array($l, $this->nl->cfg['langs'], true)) continue;
            $alt = (string)parse_url($url, PHP_URL_PATH);
            $m = preg_match('~^/(?:[a-z0-9][a-z0-9-]*/)+$~D', $alt) ? $this->meta($alt) : null;
            if ($m !== null) $langs[$l] = $m['data'];
        }
        return ['kind' => explode('/', trim($path, '/'))[0], 'langs' => $langs];
    }

    /** @return array{content:bool,data:array{title:string,description:string,image:string,url:string},alternates:array<string,string>}|null */
    private function meta(string $path): ?array
    {
        $f = $this->file($path);
        if (!is_file($f) || filesize($f) > 3_000_000) return null;
        $html = (string)file_get_contents($f);
        $og = [];
        if (preg_match_all('~<meta\s+property="og:([a-z_:]+)"\s+content="([^"]*)"~i', $html, $m, PREG_SET_ORDER)) foreach ($m as $x) $og[strtolower($x[1])] ??= html_entity_decode($x[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $alts = [];
        if (preg_match_all('~<link\s+rel="alternate"\s+hreflang="([a-z]{2})"\s+href="([^"]+)"~i', $html, $m, PREG_SET_ORDER)) foreach ($m as $x) $alts[strtolower($x[1])] = html_entity_decode($x[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $isContent = ($og['type'] ?? '') === 'article' && preg_match('~"@type"\s*:\s*"(?:Recipe|Article|BlogPosting|NewsArticle)"~', $html) === 1;
        $image = (string)($og['image'] ?? '');
        // Foto del contenuto: dati strutturati, poi la prima foto (jpg/png/webp, non illustrazioni svg) dentro <main>, poi og:image.
        if (preg_match('~"@type"\s*:\s*"(?:Recipe|Article|BlogPosting|NewsArticle)".*?"image"\s*:\s*(?:\[\s*)?"(https://[^"]+)"~s', $html, $im)) $image = stripslashes($im[1]);
        elseif (preg_match('~<main\b.*?</main>~s', $html, $mm) && preg_match('~<img\b[^>]*\bsrc="([^"]+\.(?:jpe?g|png|webp))"~i', $mm[0], $im)) {
            $src = html_entity_decode($im[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (str_starts_with($src, '/') && !str_starts_with($src, '//')) $src = $this->nl->cfg['base'] . $src;
            if (str_starts_with($src, 'https://')) $image = $src;
        }
        $title = (string)($og['title'] ?? '');
        $suffix = (string)$this->a['title_suffix'];
        if ($suffix !== '' && str_ends_with($title, $suffix)) $title = substr($title, 0, -strlen($suffix));
        $url = (string)($og['url'] ?? ($this->nl->cfg['base'] . $path));
        if (trim($title) === '') return null;
        return ['content' => $isContent, 'data' => ['title' => trim($title), 'description' => trim((string)($og['description'] ?? '')), 'image' => str_starts_with($image, 'https://') ? $image : '', 'url' => $url], 'alternates' => $alts];
    }

    private function createFor(string $path, array $item): ?int
    {
        $subject = []; $body = [];
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $accent = $h((string)$this->nl->cfg['accent']);
        foreach ($item['langs'] as $l => $d) {
            $label = (string)($this->a['prefixes'][$item['kind']][$l] ?? $this->a['prefixes'][$item['kind']][$this->nl->cfg['langs'][0]] ?? '');
            $subject[$l] = sprintf((string)($this->a['subject'][$l] ?? '%s: %s'), $label, $d['title']);
            $url = $d['url'];
            if ($this->a['utm']) $url .= (str_contains($url, '?') ? '&' : '?') . 'utm_source=newsletter&utm_medium=email&utm_campaign=' . rawurlencode(trim($path, '/') === '' ? 'home' : str_replace('/', '-', trim($path, '/')));
            $ui = $this->nl->ui($l);
            $body[$l] = ($d['image'] !== '' ? '<p style="margin:0 0 16px"><a href="' . $h($url) . '"><img src="' . $h($d['image']) . '" alt="' . $h($d['title']) . '" width="552" style="width:100%;max-width:552px;height:auto;border-radius:10px;display:block"></a></p>' : '')
                . '<p style="margin:0;font-size:12px;font-weight:bold;letter-spacing:.04em;text-transform:uppercase;color:' . $accent . '">' . $h($label) . '</p>'
                . '<h1 style="margin:6px 0 10px;font-size:24px;line-height:1.25"><a href="' . $h($url) . '" style="color:#1d1a17;text-decoration:none">' . $h($d['title']) . '</a></h1>'
                . ($d['description'] !== '' ? '<p style="margin:0 0 18px;color:#4a433d">' . $h($d['description']) . '</p>' : '')
                . '<p style="margin:0 0 20px"><a href="' . $h($url) . '" style="background:' . $accent . ';color:#fff;text-decoration:none;padding:12px 20px;border-radius:8px;font-weight:bold;display:inline-block">' . $h($ui['read']) . ' →</a></p>'
                . (isset($this->a['outro'][$l]) ? '<p style="margin:0;color:#4a433d">' . $h((string)$this->a['outro'][$l]) . '</p>' : '');
        }
        $when = gmdate('Y-m-d\TH:i:s\Z', strtotime($this->nl->now()) + (int)round((float)$this->a['delay_hours'] * 3600));
        return $this->nl->createCampaign('auto', $subject, $body, 'scheduled', $when, 'automatico', 'page:' . $path, null, 'Nuovo contenuto: ' . $path);
    }
}
