<?php
declare(strict_types=1);
/**
 * TPS Core — testo degli articoli depositati: copertina, immagini inesistenti, collegamenti a sezioni spostate (01/01/2027).
 *
 * La copertina è la prima immagine del testo, con il file caricato in /media/: così sta in cima all'articolo e i siti la
 * usano anche per la card dell'elenco. Prima finiva in un blocco foto dopo il testo, mentre il testo poteva citare un file
 * mai esistito sul sito (caso reale: sei articoli di Trasys con /corporate/articolo-….webp).
 */
final class TpsContentBody
{
    private const IMAGE = '/!\[([^\]]*)\]\(\s*([^)\s]+)(?:\s+"[^"]*")?\s*\)/u';
    /** Segnaposto lasciati nel testo, es. "[immagine: schermata…]": non un collegamento [testo](…). */
    private const PLACEHOLDER = '/\[(?:immagine|screenshot|schermata|foto)\s*:[^\]]*\](?!\()/iu';

    /** Un'immagine del sito (percorso che inizia con "/") il cui file non c'è. Gli indirizzi esterni non si controllano. */
    public static function missing(string $src, string $siteRoot): bool
    {
        if (!str_starts_with($src, '/') || str_starts_with($src, '//')) return false;
        $path = rawurldecode((string)parse_url($src, PHP_URL_PATH));
        return $path === '' || str_contains($path, '..') || str_contains($path, "\0") || !is_file(rtrim($siteRoot, '/') . $path);
    }

    /** Mette la copertina in cima. Se il testo cita un'immagine inesistente, la prima viene sostituita dalla copertina. */
    public static function withCover(string $body, string $src, string $alt, string $siteRoot): string
    {
        $img = '![' . str_replace(['[', ']', '\\'], '', trim($alt)) . '](' . $src . ')';
        if (preg_match_all(self::IMAGE, $body, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) foreach ($m as $x) {
            if ($x[2][0] === $src) return $body;
            if (!self::missing($x[2][0], $siteRoot)) continue;
            $body = substr($body, 0, $x[0][1]) . substr($body, $x[0][1] + strlen($x[0][0]));
            break;
        }
        return $img . "\n\n" . ltrim($body);
    }

    /** @return list<string> problemi che il lettore vedrebbe: immagini inesistenti e segnaposto */
    public static function problems(string $body, string $siteRoot): array
    {
        $out = [];
        if (preg_match_all(self::IMAGE, $body, $m)) foreach (array_unique($m[2]) as $src) if (self::missing($src, $siteRoot)) $out[] = "immagine inesistente sul sito: $src";
        if (preg_match_all(self::PLACEHOLDER, $body, $m)) foreach ($m[0] as $p) $out[] = 'segnaposto da togliere: ' . mb_substr($p, 0, 80);
        return $out;
    }

    /**
     * Collegamenti interni verso una sezione spostata: /guide/x/ → /blog/x/. Solo percorsi del sito, mai indirizzi esterni.
     * @param array<string,string> $moved vecchia directory => nuova (backend/site.php, "moved_sections")
     */
    public static function movedLinks(string $body, array $moved): string
    {
        foreach ($moved as $from => $to) {
            if (!preg_match('/^[a-z0-9-]+$/D', (string)$from) || !preg_match('/^[a-z0-9-]+$/D', (string)$to)) continue;
            $body = preg_replace('~(\]\(\s*)/' . $from . '(?=[/)#?\s])~', '${1}/' . $to, $body) ?? $body;
        }
        return $body;
    }

    /**
     * Corregge gli articoli già pubblicati (comando "sync", a ogni pubblicazione del sito). Tocca solo ciò che è rotto:
     *  - unico blocco = una foto caricata, e il testo cita un'immagine inesistente: la foto prende il suo posto in cima;
     *  - collegamenti interni a sezioni spostate.
     * Ogni correzione è una revisione annullabile dall'editor. Ripetuta, non cambia più nulla.
     * @param array<string,string> $moved
     * @return list<string> righe per il registro
     */
    public static function repair(TpsContentStore $store, string $siteRoot, array $moved, string $author = 'claude'): array
    {
        $out = [];
        $media = array_column($store->listMedia(), null, 'id');
        foreach ($store->list('blog') as $c) {
            // le bozze in attesa restano come sono: la decisione del titolare vale per la revisione che ha letto
            if ($c['status'] !== 'published' || $c['updated_by'] === 'import') continue;
            $data = $c['data']; $body = (string)$c['body']; $what = [];
            $blocks = $data['blocks'] ?? [];
            $photo = count($blocks) === 1 && ($blocks[0]['type'] ?? '') === 'photo' ? ($media[$blocks[0]['photo'] ?? ''] ?? null) : null;
            if ($photo && !self::missing($photo['src'], $siteRoot) && preg_match(self::IMAGE, $body, $m) && self::missing($m[2], $siteRoot)) {
                $body = self::withCover($body, $photo['src'], $photo['alt'], $siteRoot);
                unset($data['blocks']);
                $what[] = 'copertina';
            }
            $linked = self::movedLinks($body, $moved);
            if ($linked !== $body) { $body = $linked; $what[] = 'collegamenti'; }
            if (!$what) continue;
            $store->save('blog', $c['slug'], $data, $body, $author, $c['status'], $c['publish_at']);
            $out[] = "corretto blog/{$c['slug']}: " . implode(', ', $what);
        }
        return $out;
    }
}
