<?php
declare(strict_types=1);
/**
 * TPS Core — migrazione dei contenuti Staging → Live ("Pubblica su www"). Decisioni del titolare del 04/12/2026.
 *
 * Lo staging NON si collega mai al database di produzione: parla con l'API del Core di www (content-promote-api.php,
 * backend/promote-api.php) con una chiave generata sullo staging e incollata su www; ogni richiesta è firmata.
 *   1. staging: propone solo ciò che è stato creato, modificato o eliminato sullo staging e non ancora migrato (parte per
 *      parte: contenuto principale e ogni traduzione); chi lavora sceglie e preme "Pubblica su www", senza conferme;
 *   2. www riceve le foto e i video mancanti (a pezzi, verificati con SHA-256), poi il pacchetto: confronta con ciò che è
 *      online e scrive in una transazione solo le parti ricevute (nuovo, aggiorna, elimina). Un contenuto modificato anche
 *      su www dopo l'ultima copia nello staging non si sovrascrive, salvo richiesta esplicita ("sovrascrivi");
 *   3. www risponde con la ricevuta; lo staging non ripropone più le parti migrate.
 * La copia www → staging (seed) non sovrascrive le parti modificate sullo staging e non ancora migrate.
 */

final class TpsPromotion
{
    public const FORMAT = 'tps-promotion';
    private const MEDIA_EXT = ['jpg', 'jpeg', 'png', 'webp', 'mp4', 'webm'];
    private const MAX_FILE = 200 * 1024 * 1024;

    public function __construct(private readonly PDO $db, private readonly TpsContentStore $store, private readonly string $mediaDir,
        private readonly string $privateDir, private readonly ?Closure $clock = null) {}

    private function t(string $n): string { return contentTable($n); }
    private function now(): string { return gmdate('Y-m-d H:i:s', $this->clock ? ($this->clock)() : time()); }

    /** Tabella dello staging con l'impronta di ogni parte già migrata. Idempotente. */
    public static function migrate(PDO $db): void
    {
        $end = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $db->exec('CREATE TABLE IF NOT EXISTS ' . contentTable('promoted') . " (type VARCHAR(40) NOT NULL, slug VARCHAR(190) NOT NULL, lang VARCHAR(8) NOT NULL,
            fingerprint CHAR(64) NOT NULL, promoted_at DATETIME NOT NULL, promoted_by VARCHAR(80) NOT NULL, PRIMARY KEY (type, slug, lang))$end");
    }

    /** Impronta del contenuto principale: dati, testo, stato e programmazione (cambiare solo lo stato è una modifica). */
    public static function mainFingerprint(string $hash, string $status, ?string $publishAt): string { return hash('sha256', $hash . '|' . $status . '|' . (string)$publishAt); }

    // ------------------------------------------------------------------ file

    private static function writeJson(string $file, array $data): void
    {
        $tmp = dirname($file) . '/.' . basename($file) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) === false) throw new RuntimeException('scrittura non riuscita');
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) { @unlink($tmp); throw new RuntimeException('scrittura non riuscita'); }
    }

    private static function readJson(string $file): ?array
    {
        if (!is_file($file) || is_link($file)) return null;
        $j = json_decode((string)file_get_contents($file), true, 64);
        return is_array($j) ? $j : null;
    }

    // ------------------------------------------------------------------ staging: cosa migrare

    /** @return array<string,string> "tipo/slug/lingua" → impronta migrata */
    private function promoted(): array
    {
        self::migrate($this->db);
        $out = [];
        foreach ($this->db->query('SELECT type,slug,lang,fingerprint FROM ' . $this->t('promoted'))->fetchAll(PDO::FETCH_ASSOC) as $r) $out["{$r['type']}/{$r['slug']}/{$r['lang']}"] = $r['fingerprint'];
        return $out;
    }

    /** Traduzioni con autore e data dell'ultima modifica. @return list<array> */
    private function translationRows(?string $type = null, ?string $slug = null): array
    {
        $sql = 'SELECT c.type,c.slug,i.lang,i.data_json,i.body,i.hash,i.updated_at,i.updated_by FROM ' . $this->t('i18n') . ' i JOIN ' . $this->t('content') . ' c ON c.id=i.content_id';
        $args = [];
        if ($type !== null) { $sql .= ' WHERE c.type=? AND c.slug=?'; $args = [$type, $slug]; }
        $q = $this->db->prepare($sql . ' ORDER BY c.type,c.slug,i.lang');
        $q->execute($args);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Impronta di un'eliminazione (cambia se il contenuto viene ricreato ed eliminato di nuovo). */
    public static function deleteFingerprint(string $removedAt): string { return hash('sha256', 'delete|' . $removedAt); }

    /**
     * Contenuti con parti create, modificate o eliminate sullo staging e non ancora migrate. Le parti copiate da www (autore
     * "import") e quelle già migrate senza modifiche successive non si propongono.
     * @return list<array{key:string,type:string,slug:string,title:string,status:string,parts:list<array{lang:string,updated_at:string,updated_by:string}>,new:bool,delete:bool}>
     */
    public function candidates(): array
    {
        $done = $this->promoted();
        $out = [];
        foreach ($this->types() as $type) foreach ($this->store->list($type) as $c) {
            $fp = self::mainFingerprint($c['hash'], $c['status'], $c['publish_at']);
            if ($c['updated_by'] !== 'import' && ($done["$type/{$c['slug']}/"] ?? null) !== $fp)
                $out["$type/{$c['slug']}"]['parts'][] = ['lang' => '', 'updated_at' => $c['updated_at'], 'updated_by' => $c['updated_by']];
        }
        foreach ($this->translationRows() as $r) {
            if (!in_array($r['type'], $this->types(), true)) continue;
            if ($r['updated_by'] !== 'import' && ($done["{$r['type']}/{$r['slug']}/{$r['lang']}"] ?? null) !== $r['hash'])
                $out["{$r['type']}/{$r['slug']}"]['parts'][] = ['lang' => $r['lang'], 'updated_at' => $r['updated_at'], 'updated_by' => $r['updated_by']];
        }
        $list = [];
        foreach ($out as $key => $x) {
            [$type, $slug] = explode('/', $key, 2);
            $c = $this->store->get($type, $slug);
            if (!$c) continue;
            $everDone = (bool)array_filter(array_keys($done), fn($k) => str_starts_with($k, "$key/"));
            $list[] = ['key' => $key, 'type' => $type, 'slug' => $slug, 'title' => (string)($c['data']['title'] ?? $slug), 'status' => $c['status'],
                'parts' => $x['parts'], 'new' => !$everDone && $c['created_by'] !== 'import', 'delete' => false];
        }
        foreach ($this->store->removed() as $r) {
            if (!in_array($r['type'], $this->types(), true) || $r['removed_by'] === 'import') continue;
            $key = "{$r['type']}/{$r['slug']}";
            if (($done["$key/"] ?? null) === self::deleteFingerprint($r['removed_at'])) continue;
            $list[] = ['key' => $key, 'type' => $r['type'], 'slug' => $r['slug'], 'title' => $r['slug'], 'status' => 'deleted',
                'parts' => [['lang' => '', 'updated_at' => $r['removed_at'], 'updated_by' => $r['removed_by']]], 'new' => false, 'delete' => true];
        }
        usort($list, fn($a, $b) => strcmp(max(array_column($b['parts'], 'updated_at')), max(array_column($a['parts'], 'updated_at'))) ?: strcmp($a['key'], $b['key']));
        return $list;
    }

    private function types(): array { return $this->store->types(); }

    /** File /media/… citati nel testo, come la copertina degli articoli. @return list<string> */
    private static function bodyMedia(string $body): array { return preg_match_all('~\]\(\s*(/media/[^)\s]+)~', $body, $m) ? $m[1] : []; }

    /** Foto e video dello staging usati da dati e traduzioni (per id o per indirizzo /media/…). @return list<array> */
    private function mediaUsed(array $values): array
    {
        $strings = [];
        array_walk_recursive($values, function ($v) use (&$strings) { if (is_string($v) && strlen($v) < 300) $strings[$v] = true; });
        $out = [];
        foreach ($this->store->listMedia() as $m) if (isset($strings[$m['id']]) || isset($strings[$m['src']])) $out[$m['id']] = $m;
        return array_values($out);
    }

    /**
     * Pacchetto con i contenuti scelti (solo le parti da migrare) e i file usati, con il percorso locale di ogni file
     * (campo "path", che non viaggia: lo usa il client per spedire i file).
     * @param list<string> $keys "tipo/slug"
     */
    public function package(array $keys, string $by): array
    {
        $cands = array_column($this->candidates(), null, 'key');
        $keys = array_values(array_unique(array_filter($keys, fn($k) => is_string($k) && isset($cands[$k]))));
        if (!$keys) throw new InvalidArgumentException('nessun contenuto scelto fra quelli da migrare');
        $items = []; $media = [];
        foreach ($keys as $key) {
            [$type, $slug] = explode('/', $key, 2);
            if ($cands[$key]['delete']) {
                // la "pagina che resta" scelta all'eliminazione viaggia con il pacchetto: su www si creano gli stessi 301
                $to = null;
                foreach ($this->store->redirects() as $r) if ($r['type'] === $type && $r['lang'] === '' && $r['from'] === $slug) { $to = $r['to']; break; }
                $items[] = ['type' => $type, 'slug' => $slug, 'title' => $cands[$key]['title'], 'delete' => true, 'redirect_to' => $to,
                    'fingerprint' => self::deleteFingerprint($cands[$key]['parts'][0]['updated_at']), 'main' => null, 'translations' => []];
                continue;
            }
            $c = $this->store->get($type, $slug);
            $langs = array_column($cands[$key]['parts'], 'lang');
            $item = ['type' => $type, 'slug' => $slug, 'title' => $cands[$key]['title'], 'delete' => false, 'main' => null, 'translations' => []];
            $values = [];
            if (in_array('', $langs, true)) {
                $item['main'] = ['status' => $c['status'], 'publish_at' => $c['publish_at'], 'data' => $c['data'], 'body' => $c['body'], 'source_hash' => $c['source_hash'],
                    'fingerprint' => self::mainFingerprint($c['hash'], $c['status'], $c['publish_at'])];
                $values[] = $c['data']; $values[] = self::bodyMedia((string)$c['body']);
            }
            foreach ($this->translationRows($type, $slug) as $r) {
                if (!in_array($r['lang'], $langs, true)) continue;
                $d = json_decode($r['data_json'], true, 64, JSON_THROW_ON_ERROR);
                $item['translations'][] = ['lang' => $r['lang'], 'data' => $d, 'body' => $r['body'], 'fingerprint' => $r['hash']];
                $values[] = $d; $values[] = self::bodyMedia((string)$r['body']);
            }
            foreach ($this->mediaUsed($values) as $m) { $media[$m['id']] = $m; $item['media'][] = $m['id']; }
            $items[] = $item;
        }
        $files = [];
        foreach ($media as $id => $m) {
            $src = $this->mediaDir . substr($m['src'], strlen('/media'));
            if (!is_file($src) || is_link($src)) throw new RuntimeException("file mancante sullo staging: {$m['src']}");
            $ext = strtolower(pathinfo($m['src'], PATHINFO_EXTENSION));
            if (!in_array($ext, self::MEDIA_EXT, true)) throw new RuntimeException("tipo di file non ammesso: {$m['src']}");
            $files[] = ['id' => $id, 'kind' => $m['kind'], 'src' => $m['src'], 'alt' => $m['alt'], 'author' => (string)$m['author'], 'license' => (string)$m['license'],
                'ext' => $ext, 'sha256' => hash_file('sha256', $src), 'bytes' => filesize($src), 'path' => $src];
        }
        $seed = self::readJson(contentDataDir($this->privateDir) . '/seeded-at.json');
        return ['format' => self::FORMAT, 'version' => 2, 'id' => gmdate('YmdHis') . '-' . bin2hex(random_bytes(4)), 'prepared_at' => $this->now(), 'prepared_by' => $by,
            'seeded_at' => $seed['at'] ?? null, 'items' => $items, 'media' => $files];
    }

    /** Ricevuta di www: le parti migrate non si propongono più. @return int contenuti segnati come migrati */
    public function markPromoted(array $receipt, string $by): int
    {
        self::migrate($this->db);
        $n = 0;
        foreach ((array)($receipt['items'] ?? []) as $it) {
            if (!is_array($it) || !is_string($it['type'] ?? null) || !is_string($it['slug'] ?? null)) continue;
            foreach ((array)($it['parts'] ?? []) as $lang => $fp) {
                if (!is_string($fp) || !preg_match('/^[a-f0-9]{64}$/D', $fp)) continue;
                $lang = (string)$lang === '_' ? '' : (string)$lang;
                $this->db->prepare('DELETE FROM ' . $this->t('promoted') . ' WHERE type=? AND slug=? AND lang=?')->execute([$it['type'], $it['slug'], $lang]);
                $this->db->prepare('INSERT INTO ' . $this->t('promoted') . ' (type,slug,lang,fingerprint,promoted_at,promoted_by) VALUES (?,?,?,?,?,?)')
                    ->execute([$it['type'], $it['slug'], $lang, $fp, $this->now(), substr($by, 0, 80)]);
            }
            $n++;
        }
        self::writeJson(contentDataDir($this->privateDir) . '/last-promotion.json', ['applied_at' => $this->now(), 'applied_by' => $by, 'count' => $n]);
        return $n;
    }

    public function lastPromotion(): ?array { return self::readJson(contentDataDir($this->privateDir) . '/last-promotion.json'); }

    /**
     * Copia www → staging senza perdere il lavoro dello staging: le parti modificate (o eliminate) sullo staging e non ancora
     * migrate restano; tutto il resto prende la versione di produzione. Registra l'ora della copia (serve a www per
     * riconoscere i conflitti).
     */
    public function seed(array $export): array
    {
        TpsContentStore::checkExport($export);
        $keepMain = []; $keepTr = [];
        foreach ($this->candidates() as $c) foreach ($c['parts'] as $p) $p['lang'] === '' ? $keepMain[$c['key']] = true : $keepTr["{$c['key']}/{$p['lang']}"] = true;
        $col = $export['collections']; $kept = [];
        foreach ($this->types() as $type) $col[$type] = array_values(array_filter($col[$type] ?? [], function ($e) use ($type, $keepMain, &$kept) {
            if (!isset($keepMain["$type/" . ($e['id'] ?? '')])) return true;
            $kept[] = "$type/{$e['id']}"; return false;
        }));
        $col['translations'] = array_values(array_filter($col['translations'] ?? [], function ($e) use ($keepTr, $keepMain, &$kept) {
            $d = $e['data'] ?? [];
            $key = ($d['kind'] ?? '') . '/' . ($d['source'] ?? '');
            $gone = isset($keepMain[$key]) && !$this->store->get((string)($d['kind'] ?? ''), (string)($d['source'] ?? ''));
            if (!isset($keepTr[$key . '/' . ($d['lang'] ?? '')]) && !$gone) return true;
            $kept[] = 'translations/' . ($e['id'] ?? ''); return false;
        }));
        $f = ['format' => $export['format'], 'version' => $export['version'], 'collections' => $col, 'checksum' => hash('sha256', TpsContentStore::canonical($col))];
        $r = $this->store->import($f, 'import');
        if (!$r['errors']) self::writeJson(contentDataDir($this->privateDir) . '/seeded-at.json', ['at' => $this->now()]);
        return $r + ['kept' => $kept];
    }

    // ------------------------------------------------------------------ produzione: controllo e scrittura

    /** Il pacchetto crea (o aggiorna) anche questo contenuto? */
    private function inPackage(array $pkg, string $type, string $slug): bool
    {
        foreach ((array)$pkg['items'] as $x) if (($x['type'] ?? '') === $type && ($x['slug'] ?? '') === $slug && empty($x['delete']) && !empty($x['main'])) return true;
        return false;
    }

    /** Stato di un pacchetto confrontato con il database di produzione (solo lettura): new, update, delete, conflict, same, blocked. */
    public function review(array $pkg): array
    {
        if (($pkg['format'] ?? '') !== self::FORMAT || !is_array($pkg['items'] ?? null)) throw new InvalidArgumentException('pacchetto non valido');
        $mediaById = array_column((array)($pkg['media'] ?? []), null, 'id');
        $prodMedia = array_column($this->store->listMedia(), null, 'id');
        $seeded = is_string($pkg['seeded_at'] ?? null) ? $pkg['seeded_at'] : null;
        // modificato su www dopo la copia nello staging, da una persona di www (non dall'import né da una migrazione dallo staging)
        $byWww = static fn(array $row): bool => $seeded !== null && $row['updated_at'] > $seeded && $row['updated_by'] !== 'import' && !str_starts_with((string)$row['updated_by'], 'staging');
        foreach ($pkg['items'] as $i => $it) {
            $type = (string)($it['type'] ?? ''); $slug = (string)($it['slug'] ?? '');
            $problems = [];
            if (!in_array($type, $this->types(), true)) $problems[] = 'tipo sconosciuto';
            if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)) $problems[] = 'indirizzo non valido';
            $c = $problems ? null : $this->store->get($type, $slug);
            $changes = []; $conflict = false;
            if (!empty($it['delete'])) {
                $to = $it['redirect_to'] ?? null;
                if ($to !== null && (!is_string($to) || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $to) || $to === $slug)) $problems[] = 'pagina che resta non valida';
                elseif ($to !== null && !$problems && !$this->store->get($type, $to) && !$this->inPackage($pkg, $type, $to)) $problems[] = "la pagina che resta ($to) non è su www";
                if ($c) { $changes[] = $to !== null ? "elimina con 301 verso $to" : 'elimina'; if ($byWww($c)) $conflict = true; }
                $pkg['items'][$i] += ['main' => null, 'translations' => []];
            } elseif (!empty($it['main'])) {
                $m = $it['main'];
                $fp = TpsContentStore::hash((array)$m['data'], (string)$m['body']);
                $same = $c && self::mainFingerprint($c['hash'], $c['status'], $c['publish_at']) === self::mainFingerprint($fp, (string)$m['status'], $m['publish_at'] ?? null);
                if (!$same) $changes[] = $c ? 'testo e dati' : 'nuovo';
                if ($c && !$same && $byWww($c)) $conflict = true;
            } elseif (!$c) $problems[] = 'il contenuto principale non è su www e non è stato inviato';
            foreach ((array)($it['translations'] ?? []) as $t) {
                $cur = $c ? $this->store->translation($type, $slug, (string)$t['lang']) : null;
                if ($cur && $cur['hash'] === TpsContentStore::hash((array)$t['data'], (string)$t['body'])) continue;
                $changes[] = 'traduzione ' . strtoupper((string)$t['lang']);
                if ($cur && $seeded) {
                    $q = $this->db->prepare('SELECT i.updated_at,i.updated_by FROM ' . $this->t('i18n') . ' i JOIN ' . $this->t('content') . ' c ON c.id=i.content_id WHERE c.type=? AND c.slug=? AND i.lang=?');
                    $q->execute([$type, $slug, $t['lang']]); $row = $q->fetch(PDO::FETCH_ASSOC);
                    if ($row && $byWww($row)) $conflict = true;
                }
            }
            foreach ((array)($it['media'] ?? []) as $mid) {
                $m = $mediaById[$mid] ?? null;
                if (!$m) { $problems[] = "file $mid mancante"; continue; }
                if (isset($prodMedia[$mid]) && $prodMedia[$mid]['src'] !== $m['src']) $problems[] = "su www il nome \"$mid\" è già usato da un altro file";
            }
            $pkg['items'][$i]['state'] = $problems ? 'blocked' : (!$changes ? 'same' : (!empty($it['delete']) ? ($conflict ? 'conflict' : 'delete') : (!$c ? 'new' : ($conflict ? 'conflict' : 'update'))));
            $pkg['items'][$i]['changes'] = $changes;
            $pkg['items'][$i]['problems'] = $problems;
            $pkg['items'][$i]['key'] = "$type/$slug";
        }
        return $pkg;
    }

    /**
     * Scrive in produzione i contenuti del pacchetto (tutti, o quelli di $keys). Solo le parti ricevute, mai altri contenuti;
     * i contenuti in conflitto restano come sono su www salvo $force. I file nuovi si copiano in /media/ da $file (percorso
     * locale del file ricevuto, verificato con SHA-256) prima dei dati.
     * @param callable(array):string $file
     * @return array{applied:list<string>,skipped:list<array{key:string,title:string,state:string,problems:list<string>}>,media:int,github:bool,receipt:array}
     */
    public function apply(array $pkg, ?array $keys, string $by, ?TpsPagePublisher $pages, callable $file, bool $force = false): array
    {
        $pkg = $this->review($pkg);
        $chosen = []; $skipped = [];
        foreach ($pkg['items'] as $it) {
            if ($keys !== null && !in_array($it['key'], $keys, true)) continue;
            $ok = in_array($it['state'], ['new', 'update', 'delete', 'same'], true) || ($it['state'] === 'conflict' && $force);
            if ($ok) $chosen[] = $it; else $skipped[] = ['key' => $it['key'], 'title' => (string)($it['title'] ?? $it['key']), 'state' => $it['state'], 'problems' => $it['problems']];
        }
        $mediaById = array_column((array)$pkg['media'], null, 'id');
        $prodMedia = array_column($this->store->listMedia(), null, 'id');
        // 1. file: copiati in /media/ prima dei dati (un contenuto non deve mai puntare a un file assente)
        $copied = [];
        foreach ($chosen as $it) foreach ((array)($it['media'] ?? []) as $mid) {
            if (isset($prodMedia[$mid]) || isset($copied[$mid])) continue;
            $m = $mediaById[$mid];
            if (!preg_match('/^[a-f0-9]{64}$/D', (string)$m['sha256']) || !in_array((string)$m['ext'], self::MEDIA_EXT, true)) throw new RuntimeException("file $mid non valido");
            if (!preg_match('~^/media/[a-z0-9][a-z0-9/_.-]{1,180}$~D', (string)$m['src']) || str_contains($m['src'], '..') || strtolower(pathinfo($m['src'], PATHINFO_EXTENSION)) !== $m['ext'])
                throw new RuntimeException("percorso del file $mid non valido");
            $dest = $this->mediaDir . substr($m['src'], strlen('/media'));
            if (is_file($dest) && hash_file('sha256', $dest) !== $m['sha256']) throw new RuntimeException("su www esiste già un file diverso in {$m['src']}");
            if (!is_file($dest)) {
                $src = $file($m);
                if (!is_file($src) || is_link($src) || filesize($src) > self::MAX_FILE || hash_file('sha256', $src) !== $m['sha256']) throw new RuntimeException("file $mid non ricevuto o alterato");
                if (!is_dir(dirname($dest)) && !@mkdir(dirname($dest), 0755, true)) throw new RuntimeException('cartella dei file non creata');
                if (!copy($src, $dest)) throw new RuntimeException("copia del file $mid non riuscita");
                @chmod($dest, 0644);
            }
            $copied[$mid] = $m;
        }
        // 2. dati: tutto o niente (eliminazioni per ultime: la pagina che resta può arrivare con lo stesso pacchetto)
        usort($chosen, fn($a, $b) => (int)!empty($a['delete']) <=> (int)!empty($b['delete']));
        $receipt = [];
        $this->store->transaction(function () use ($chosen, $copied, $by, &$receipt) {
            foreach ($copied as $mid => $m) $this->store->addMedia($mid, (string)$m['kind'], (string)$m['src'], (string)$m['alt'], (string)$m['author'], (string)$m['license'], $by);
            foreach ($chosen as $it) {
                $parts = [];
                if (!empty($it['delete'])) {
                    $to = is_string($it['redirect_to'] ?? null) ? $it['redirect_to'] : null;
                    if ($this->store->get($it['type'], $it['slug'])) $this->store->delete($it['type'], $it['slug'], $by, $to);
                    elseif ($to !== null) $this->store->addRedirect($it['type'], '', $it['slug'], $to);
                    $parts['_'] = (string)$it['fingerprint'];
                }
                if (!empty($it['main'])) {
                    $m = $it['main'];
                    $this->store->save($it['type'], $it['slug'], (array)$m['data'], (string)$m['body'], $by, (string)$m['status'], $m['publish_at'] ?? null, 'promote');
                    $parts['_'] = (string)$m['fingerprint'];
                }
                foreach ((array)$it['translations'] as $t) {
                    $this->store->saveTranslation($it['type'], $it['slug'], (string)$t['lang'], (array)$t['data'], (string)$t['body'], $by, 'promote');
                    $parts[(string)$t['lang']] = (string)$t['fingerprint'];
                }
                $receipt[] = ['type' => $it['type'], 'slug' => $it['slug'], 'parts' => $parts];
            }
        });
        // 3. pagine: scritte dal Core per i tipi accesi, gli altri con la pubblicazione via GitHub
        $github = false;
        foreach ($chosen as $it) {
            if ($it['state'] === 'same') continue;
            if ($pages?->handles($it['type'])) {
                try { $pages->publish($it['type'], $it['slug']); }
                catch (Throwable $e) { error_log("TPS migrazione pagine {$it['key']}: " . $e->getMessage()); $github = true; }
            } else $github = true;
        }
        if ($github) contentRequestPublish($this->privateDir, $by, true);
        return ['applied' => array_column($chosen, 'key'), 'titles' => array_map(fn($i) => (string)($i['title'] ?? $i['key']), $chosen), 'skipped' => $skipped,
            'media' => count($copied), 'github' => $github, 'receipt' => ['package' => (string)($pkg['id'] ?? ''), 'items' => $receipt]];
    }
}

/** Migrazione Staging → Live per l'ambiente corrente. $privateDir: cartella privata dell'ambiente. */
function contentPromotion(PDO $pdo, string $privateDir): TpsPromotion
{
    return new TpsPromotion($pdo, contentStore($pdo), contentMediaDir(), $privateDir);
}
