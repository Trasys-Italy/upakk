<?php
declare(strict_types=1);
/**
 * TPS Core, contenuti — archivio dei contenuti nel database del Core (era il plugin TPS Content Editor 1.0).
 *
 * Il database contiene solo DATI conformi al contratto (schemi del progetto) e il corpo in Markdown limitato:
 * niente HTML, niente stili. Astro resta il renderer: legge l'export ("tps-content-export" v1, stesso formato di
 * scripts/content-export-md.mjs) tramite @edomea/tps-theme/lib/content-source.
 *
 * Tabelle (prefisso del runtime twc_p_tps_content_editor_):
 *  content    un contenuto per (tipo, slug): dati JSON, corpo, stato, programmazione, impronta, revisione corrente
 *  i18n       traduzioni (lingua) di un contenuto: dati JSON completi della traduzione, corpo, impronta
 *  revisions  storico append-only di ogni versione salvata (autore anche "claude" o "autopilot"): annullabile
 *  media      foto (manifesto, Wikimedia Commons o foto proprie): licenza, autore, fonte
 *  redirects  301 quando cambia lo slug di un contenuto pubblicato
 *  seo        osservazioni di visibilità per pagina (posizione, clic, impressioni, interventi) raccolte da SEO Autopilot:
 *             archivio letto dalla futura dashboard SEO (seoReport)
 *
 * Autori: "import" (trasferimento dai Markdown), utenti del pannello (username), "claude" (redazione programmata via API),
 * "autopilot" (SEO Autopilot: solo i campi SEO). Ogni modifica crea una revisione; rollback() ripristina una revisione.
 */
final class TpsContentStore
{
    public const FORMAT = 'tps-content-export';
    public const FORMAT_VERSION = 1;
    public const STATUSES = ['draft', 'scheduled', 'published'];
    /** Campi SEO del contratto (mattone `seo`): gli unici che SEO Autopilot può cambiare. */
    public const SEO_FIELDS = ['title', 'description'];
    private const SLUG = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';
    private const LANG = '/^[a-z]{2}$/D';
    private const AUTHOR = '/^[A-Za-z0-9_.@-]{2,80}$/D';
    private const MAX_BODY = 200_000;

    /** @var array<string,TpsContentSchema> */ private array $schemas = [];

    /**
     * @param callable(string):string $table nome della tabella del plugin (TwcPluginApi::table)
     * @param string $schemaDir cartella con <tipo>.schema.json del progetto; "translations.schema.json" per le traduzioni
     * @param list<string> $types tipi gestiti dall'editor (gli altri restano nel progetto, es. campagne)
     */
    public function __construct(private readonly PDO $db, private $table, private readonly string $schemaDir, private readonly array $types, private readonly ?Closure $clock = null)
    {
        foreach ($types as $t) if (!preg_match('/^[a-z][a-z0-9_-]{1,39}$/D', $t) || $t === 'translations') throw new InvalidArgumentException('tipo non valido: ' . $t);
    }

    private function t(string $name): string { return ($this->table)($name); }
    private function now(): string { return gmdate('Y-m-d H:i:s', $this->clock ? ($this->clock)() : time()); }

    public function schema(string $type): TpsContentSchema
    {
        if ($type !== 'translations' && !in_array($type, $this->types, true)) throw new InvalidArgumentException('tipo non gestito: ' . $type);
        return $this->schemas[$type] ??= TpsContentSchema::fromFile($this->schemaDir . '/' . $type . '.schema.json');
    }

    // ------------------------------------------------------------ database

    /** Migrazione 1: tabelle (MySQL in produzione, SQLite nei test). */
    public static function migrate1(PDO $db, callable $table): void
    {
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $ref = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $text = $mysql ? 'MEDIUMTEXT' : 'TEXT';
        $end = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $c = $table('content'); $i = $table('i18n'); $r = $table('revisions'); $m = $table('media'); $x = $table('redirects'); $o = $table('seo');
        $db->exec("CREATE TABLE IF NOT EXISTS $c (id $id, type VARCHAR(40) NOT NULL, slug VARCHAR(190) NOT NULL, status VARCHAR(12) NOT NULL, publish_at DATETIME NULL,
            data_json $text NOT NULL, body $text NOT NULL, hash CHAR(64) NOT NULL, revision INT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            updated_by VARCHAR(80) NOT NULL, UNIQUE (type, slug))$end");
        $db->exec("CREATE TABLE IF NOT EXISTS $i (id $id, content_id $ref NOT NULL, lang VARCHAR(8) NOT NULL, data_json $text NOT NULL, body $text NOT NULL,
            hash CHAR(64) NOT NULL, revision INT NOT NULL, updated_at DATETIME NOT NULL, updated_by VARCHAR(80) NOT NULL, UNIQUE (content_id, lang),
            FOREIGN KEY (content_id) REFERENCES $c(id) ON DELETE CASCADE)$end");
        $db->exec("CREATE TABLE IF NOT EXISTS $r (id $id, content_id $ref NOT NULL, lang VARCHAR(8) NOT NULL, revision INT NOT NULL, action VARCHAR(20) NOT NULL,
            author VARCHAR(80) NOT NULL, slug VARCHAR(190) NOT NULL, status VARCHAR(12) NOT NULL, data_json $text NOT NULL, body $text NOT NULL, hash CHAR(64) NOT NULL,
            created_at DATETIME NOT NULL, UNIQUE (content_id, lang, revision))$end");
        $db->exec("CREATE TABLE IF NOT EXISTS $m (id $id, photo_id VARCHAR(80) NOT NULL UNIQUE, kind VARCHAR(12) NOT NULL, file VARCHAR(190) NULL, source_url VARCHAR(500) NULL,
            title VARCHAR(300) NOT NULL, author VARCHAR(300) NOT NULL, license VARCHAR(120) NOT NULL, license_url VARCHAR(500) NULL, alt VARCHAR(200) NOT NULL,
            created_at DATETIME NOT NULL, created_by VARCHAR(80) NOT NULL)$end");
        $db->exec("CREATE TABLE IF NOT EXISTS $x (id $id, type VARCHAR(40) NOT NULL, from_slug VARCHAR(190) NOT NULL, to_slug VARCHAR(190) NOT NULL, created_at DATETIME NOT NULL,
            UNIQUE (type, from_slug))$end");
        $db->exec("CREATE TABLE IF NOT EXISTS $o (id $id, type VARCHAR(40) NOT NULL, slug VARCHAR(190) NOT NULL, lang VARCHAR(8) NOT NULL, observed_on DATE NOT NULL,
            source VARCHAR(40) NOT NULL, kind VARCHAR(20) NOT NULL, metrics_json $text NOT NULL, note VARCHAR(500) NOT NULL, created_at DATETIME NOT NULL, created_by VARCHAR(80) NOT NULL" . ($mysql ? ', INDEX page (type, slug, lang, observed_on)' : '') . ")$end");
        // MySQL non ha CREATE INDEX IF NOT EXISTS: l'indice sta nella definizione della tabella; SQLite (test) a parte.
        if (!$mysql) $db->exec("CREATE INDEX IF NOT EXISTS {$o}_page ON $o (type, slug, lang, observed_on)");
    }

    /**
     * Migrazione 2 (0.2.0): impronta della sorgente per le traduzioni. content.source_hash = impronta del testo originale
     * a cui si riferiscono le traduzioni (data.source_hash della traduzione): uguali → traduzione aggiornata.
     * Per i contenuti importati dai Markdown è lo SHA-256 del file originale (come scripts/i18n.mjs), così le traduzioni di oggi
     * restano "aggiornate"; dopo una modifica nell'editor diventa sourceFingerprint().
     */
    public static function migrate2(PDO $db, callable $table): void
    {
        foreach (['content', 'revisions'] as $n) {
            $t = $table($n);
            $cols = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? $db->query("SHOW COLUMNS FROM $t LIKE 'source_hash'")->fetchAll()
                : array_filter($db->query("PRAGMA table_info($t)")->fetchAll(PDO::FETCH_ASSOC), fn($c) => $c['name'] === 'source_hash');
            if (!$cols) $db->exec("ALTER TABLE $t ADD COLUMN source_hash CHAR(64) NOT NULL DEFAULT ''");
        }
    }

    /** Migrazione 3 (04/12/2026): contenuti eliminati dall'editor, perché il ponte dai Markdown non li ripeschi e la migrazione li porti su www. */
    public static function migrate3(PDO $db, callable $table): void
    {
        $end = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $db->exec('CREATE TABLE IF NOT EXISTS ' . $table('removed') . " (type VARCHAR(40) NOT NULL, slug VARCHAR(190) NOT NULL, removed_at DATETIME NOT NULL,
            removed_by VARCHAR(80) NOT NULL, PRIMARY KEY (type, slug))$end");
    }

    /** Migrazione 4 (04/12/2026): redirect per lingua (indirizzi tradotti). lang '' = tutte le lingue. */
    public static function migrate4(PDO $db, callable $table): void
    {
        $x = $table('redirects');
        try { $db->query("SELECT lang FROM $x WHERE 1=0"); return; } catch (PDOException) {}
        // tabella nuova con l'unicità per lingua (type, lang, from_slug), dati copiati, vecchia tolta
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $end = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $n = $x . '_v4';
        $db->exec("DROP TABLE IF EXISTS $n");
        $db->exec("CREATE TABLE $n (id $id, type VARCHAR(40) NOT NULL, lang VARCHAR(8) NOT NULL DEFAULT '', from_slug VARCHAR(190) NOT NULL, to_slug VARCHAR(190) NOT NULL,
            created_at DATETIME NOT NULL, UNIQUE (type, lang, from_slug))$end");
        $db->exec("INSERT INTO $n (type,lang,from_slug,to_slug,created_at) SELECT type,'',from_slug,to_slug,created_at FROM $x");
        $db->exec("DROP TABLE $x");
        $db->exec("ALTER TABLE $n RENAME TO $x");
    }

    /** Impronta del testo originale per le traduzioni: dati (senza lo stato di bozza) e corpo. */
    public static function sourceFingerprint(array $data, string $body): string
    {
        unset($data['draft']);
        return self::hash($data, $body);
    }

    // ------------------------------------------------------------ lingue

    /** @var array{source:string,targets:list<string>} */ private array $languages = ['source' => 'it', 'targets' => []];
    /** Lingue del progetto: sorgente e lingue attive per le traduzioni (le traduzioni in lingue non attive restano conservate). */
    public function setLanguages(string $source, array $targets): void
    {
        foreach ([$source, ...$targets] as $l) if (!is_string($l) || !preg_match(self::LANG, $l)) throw new InvalidArgumentException('lingua non valida');
        $this->languages = ['source' => $source, 'targets' => array_values(array_diff($targets, [$source]))];
    }
    public function languages(): array { return $this->languages; }
    /** Tipi di contenuto del progetto (content-schemas/types.json). @return list<string> */
    public function types(): array { return $this->types; }
    /** Connessione al database (indice della ricerca, che vive nello stesso database). */
    public function pdo(): PDO { return $this->db; }

    /**
     * Copertura delle traduzioni: per ogni contenuto e lingua attiva "aggiornata", "da aggiornare" (originale cambiato dopo
     * la traduzione) o "mancante". @return list<array{type:string,slug:string,lang:string,state:string,machine:bool,reviewed:bool}>
     */
    public function translationStatus(?string $type = null): array
    {
        $out = [];
        foreach ($type ? [$type] : $this->types as $t) foreach ($this->list($t) as $c) {
            $src = $c['source_hash'] !== '' ? $c['source_hash'] : self::sourceFingerprint($c['data'], $c['body']);
            foreach ($this->languages['targets'] as $lang) {
                $tr = $this->translation($t, $c['slug'], $lang);
                $out[] = ['type' => $t, 'slug' => $c['slug'], 'lang' => $lang,
                    'state' => !$tr ? 'mancante' : (($tr['data']['source_hash'] ?? '') === $src ? 'aggiornata' : 'da aggiornare'),
                    'machine' => (bool)($tr['data']['machine'] ?? false), 'reviewed' => (bool)($tr['data']['reviewed'] ?? false)];
            }
        }
        return $out;
    }

    /** Impronta corrente dell'originale (da scrivere in data.source_hash di una traduzione nuova o aggiornata). */
    public function sourceHash(string $type, string $slug): string
    {
        $c = $this->get($type, $slug) ?? throw new InvalidArgumentException('contenuto inesistente');
        return $c['source_hash'] !== '' ? $c['source_hash'] : self::sourceFingerprint($c['data'], $c['body']);
    }

    // ------------------------------------------------------------ validazione

    /** Corpo: Markdown limitato. Nessun HTML (tag o commenti), nessuno script, dimensione limitata. */
    public static function bodyErrors(string $body): array
    {
        $e = [];
        if (!mb_check_encoding($body, 'UTF-8')) return ['corpo: codifica non valida'];
        if (strlen($body) > self::MAX_BODY) $e[] = 'corpo: troppo lungo';
        if (preg_match('/<\/?[A-Za-z][^>]*>|<!--|<\?|<!\[CDATA\[/', $body)) $e[] = 'corpo: HTML non ammesso (solo Markdown)';
        if (preg_match('/\]\(\s*(?:javascript|data|vbscript):/i', $body)) $e[] = 'corpo: collegamento non ammesso';
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $body)) $e[] = 'corpo: caratteri di controllo';
        return $e;
    }

    /**
     * Blocchi e script (contratto 1.1) oltre lo schema: il testo dei blocchi segue le regole del corpo (niente HTML);
     * il codice degli script non può chiudere il tag <script>; video e script solo da indirizzi https o da /media/.
     */
    public static function extrasErrors(array $data): array
    {
        $e = [];
        foreach ((array)($data['blocks'] ?? []) as $i => $b) {
            if (!is_array($b)) continue;
            if (($b['type'] ?? '') === 'text') foreach (self::bodyErrors((string)($b['md'] ?? '')) as $w) $e[] = "blocks/$i: " . str_replace('corpo: ', '', $w);
            if (in_array($b['type'] ?? '', ['photo', 'gallery', 'youtube', 'vimeo', 'video'], true) && isset($b['caption']) && is_string($b['caption']) && preg_match('/[<>]/', $b['caption'])) $e[] = "blocks/$i: didascalia con < o >";
        }
        foreach ((array)($data['scripts'] ?? []) as $i => $sc) {
            if (is_array($sc) && ($sc['kind'] ?? '') === 'inline' && preg_match('~</script~i', (string)($sc['code'] ?? ''))) $e[] = "scripts/$i: il codice non può contenere </script>";
        }
        return $e;
    }

    private function check(string $type, string $slug, array $data, string $body, string $author): void
    {
        if (!preg_match(self::SLUG, $slug) || strlen($slug) > 190) throw new TpsContentInvalid(['slug: solo lettere minuscole, numeri e trattini']);
        if (!preg_match(self::AUTHOR, $author)) throw new InvalidArgumentException('autore non valido');
        $errors = array_merge($this->schema($type)->validate($data), self::bodyErrors($body), self::extrasErrors($data));
        if ($errors) throw new TpsContentInvalid($errors);
    }

    // ------------------------------------------------------------ lettura

    public function get(string $type, string $slug): ?array
    {
        $q = $this->db->prepare('SELECT c.*, ' . $this->creatorSql() . ' FROM ' . $this->t('content') . ' c WHERE c.type=? AND c.slug=?');
        $q->execute([$type, $slug]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->row($row) : null;
    }

    private function row(array $r): array
    {
        return ['id' => (int)$r['id'], 'type' => $r['type'], 'slug' => $r['slug'], 'status' => $r['status'], 'publish_at' => $r['publish_at'],
            'data' => json_decode($r['data_json'], true, 64, JSON_THROW_ON_ERROR), 'body' => $r['body'], 'hash' => $r['hash'], 'revision' => (int)$r['revision'], 'source_hash' => (string)($r['source_hash'] ?? ''),
            'updated_at' => $r['updated_at'], 'updated_by' => $r['updated_by'], 'created_by' => (string)($r['created_by'] ?? '')];
    }
    /** Autore della prima versione (per il ruolo Autore, che modifica solo i propri contenuti). */
    private function creatorSql(): string
    {
        return "(SELECT r.author FROM " . $this->t('revisions') . " r WHERE r.content_id = c.id AND r.lang = '' AND r.revision = 1) AS created_by";
    }

    private string $mediaRoot = ''; private string $mediaUrl = '/media';
    /** Cartella pubblica dei file caricati e suo indirizzo: servono per dimensioni e peso dei file nell'elenco e nell'export. */
    public function setMediaRoot(string $dir, string $url = '/media'): void { $this->mediaRoot = rtrim($dir, '/'); $this->mediaUrl = rtrim($url, '/'); }
    private function mediaFile(string $src): ?string
    {
        if ($this->mediaRoot === '' || !str_starts_with($src, $this->mediaUrl . '/') || str_contains($src, '..')) return null;
        $p = $this->mediaRoot . substr($src, strlen($this->mediaUrl));
        return is_file($p) ? $p : null;
    }

    // ------------------------------------------------------------ media (foto e video caricati nel pannello)

    public const MEDIA_ID = '/^[a-z0-9][a-z0-9-]{1,80}$/D';

    /** Registra un file già salvato in /media/ (il file lo scrive l'editor). */
    public function addMedia(string $id, string $kind, string $src, string $alt, string $author, string $license, string $by): void
    {
        $e = [];
        if (!preg_match(self::MEDIA_ID, $id)) $e[] = 'id: solo lettere minuscole, numeri e trattini (2-81 caratteri)';
        if (!in_array($kind, ['image', 'video'], true)) $e[] = 'tipo non valido';
        if (!preg_match('~^/media/[a-z0-9][a-z0-9/_.-]{1,180}$~D', $src) || str_contains($src, '..')) $e[] = 'file non valido';
        if ($kind === 'image' && (mb_strlen(trim($alt)) < 3 || mb_strlen($alt) > 200)) $e[] = 'testo alternativo: da 3 a 200 caratteri (descrive la foto a chi non la vede)';
        if (mb_strlen($author) > 300 || mb_strlen($license) > 120 || preg_match('/[<>]/', $alt . $author . $license)) $e[] = 'autore o licenza non validi';
        if (!preg_match(self::AUTHOR, $by)) $e[] = 'utente non valido';
        if ($e) throw new TpsContentInvalid($e);
        $q = $this->db->prepare('SELECT 1 FROM ' . $this->t('media') . ' WHERE photo_id=?'); $q->execute([$id]);
        if ($q->fetchColumn()) throw new TpsContentInvalid(["id: \"$id\" è già usato da un altro file"]);
        $this->db->prepare('INSERT INTO ' . $this->t('media') . ' (photo_id,kind,file,source_url,title,author,license,license_url,alt,created_at,created_by) VALUES (?,?,?,NULL,?,?,?,NULL,?,?,?)')
            ->execute([$id, $kind, $src, $id, $author, $license, $alt, $this->now(), $by]);
    }

    /** @return list<array{id:string,kind:string,src:string,alt:string,width:int,height:int,mime:string,bytes:int,author:string,license:string,created_at:string,created_by:string}> */
    public function listMedia(): array
    {
        $rows = $this->db->query('SELECT * FROM ' . $this->t('media') . " WHERE file IS NOT NULL AND file<>'' ORDER BY created_at DESC, photo_id")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(function ($r) {
            $p = $this->mediaFile((string)$r['file']);
            $img = $p && $r['kind'] === 'image' ? @getimagesize($p) : false;
            $ext = strtolower(pathinfo((string)$r['file'], PATHINFO_EXTENSION));
            return ['id' => $r['photo_id'], 'kind' => $r['kind'], 'src' => $r['file'], 'alt' => $r['alt'], 'width' => $img ? (int)$img[0] : 0, 'height' => $img ? (int)$img[1] : 0,
                'mime' => ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'mp4' => 'video/mp4', 'webm' => 'video/webm'][$ext] ?? '', 'bytes' => $p ? (int)filesize($p) : 0,
                'author' => $r['author'], 'license' => $r['license'], 'created_at' => $r['created_at'], 'created_by' => $r['created_by']];
        }, $rows);
    }

    /** Contenuti e traduzioni che usano un file (per id o indirizzo). @return list<string> */
    public function mediaUsage(string $id, string $src): array
    {
        $out = [];
        foreach ($this->db->query('SELECT type,slug,data_json,body FROM ' . $this->t('content'))->fetchAll(PDO::FETCH_ASSOC) as $r)
            if (preg_match('/"' . preg_quote($id, '/') . '"|' . preg_quote(json_encode($src, JSON_UNESCAPED_SLASHES), '/') . '/', $r['data_json']) || str_contains((string)$r['body'], $src)) $out[] = "{$r['type']}/{$r['slug']}";
        foreach ($this->db->query('SELECT c.type,c.slug,i.lang,i.data_json,i.body FROM ' . $this->t('i18n') . ' i JOIN ' . $this->t('content') . ' c ON c.id=i.content_id')->fetchAll(PDO::FETCH_ASSOC) as $r)
            if (preg_match('/"' . preg_quote($id, '/') . '"|' . preg_quote(json_encode($src, JSON_UNESCAPED_SLASHES), '/') . '/', $r['data_json']) || str_contains((string)$r['body'], $src)) $out[] = "{$r['type']}/{$r['slug']} [{$r['lang']}]";
        return $out;
    }

    /** Elimina la registrazione di un file non usato; restituisce l'indirizzo del file da cancellare. */
    public function deleteMedia(string $id): string
    {
        $q = $this->db->prepare('SELECT file FROM ' . $this->t('media') . ' WHERE photo_id=?'); $q->execute([$id]);
        $src = $q->fetchColumn();
        if (!is_string($src) || $src === '') throw new InvalidArgumentException('file inesistente');
        if ($used = $this->mediaUsage($id, $src)) throw new TpsContentInvalid(['file usato in: ' . implode(', ', array_slice($used, 0, 5))]);
        $this->db->prepare('DELETE FROM ' . $this->t('media') . ' WHERE photo_id=?')->execute([$id]);
        return $src;
    }

    /**
     * Varianti responsive di un file caricato (WebP "srcset", AVIF "avif"), solo quelle che esistono davvero e solo se un
     * plugin con la capacità images.variants è acceso (backend/image-variants.php). Vuoto altrimenti.
     * @return array{srcset?:list<array{w:int,src:string}>,avif?:list<array{w:int,src:string}>}
     */
    public function mediaVariants(string $src): array
    {
        $p = $this->mediaFile($src);
        if ($p === null || !class_exists('TpsImageVariants')) return [];
        try { return TpsImageVariants::forUrl($p, $src); } catch (Throwable) { return []; }
    }

    /** Media per l'export (ordinati per id): letti dal tema per mostrare le foto e i video caricati, con le varianti se ci sono. */
    public function mediaExport(): array
    {
        $m = array_map(fn($x) => ['id' => $x['id'], 'kind' => $x['kind'], 'src' => $x['src'], 'alt' => $x['alt']] + ($x['width'] ? ['width' => $x['width'], 'height' => $x['height']] : []) + ['author' => $x['author'], 'license' => $x['license']]
            + ($x['kind'] === 'image' && $x['width'] ? $this->mediaVariants($x['src']) : []), $this->listMedia());
        usort($m, fn($a, $b) => strcmp($a['id'], $b['id']));
        return $m;
    }

    /** @return list<array> contenuti di un tipo, per slug */
    public function list(string $type): array
    {
        $this->schema($type);
        $q = $this->db->prepare('SELECT c.*, ' . $this->creatorSql() . ' FROM ' . $this->t('content') . ' c WHERE c.type=? ORDER BY c.slug');
        $q->execute([$type]);
        return array_map(fn($r) => $this->row($r), $q->fetchAll(PDO::FETCH_ASSOC));
    }

    public function translation(string $type, string $slug, string $lang): ?array
    {
        $q = $this->db->prepare('SELECT i.* FROM ' . $this->t('i18n') . ' i JOIN ' . $this->t('content') . ' c ON c.id=i.content_id WHERE c.type=? AND c.slug=? AND i.lang=?');
        $q->execute([$type, $slug, $lang]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r ? ['lang' => $r['lang'], 'data' => json_decode($r['data_json'], true, 64, JSON_THROW_ON_ERROR), 'body' => $r['body'], 'hash' => $r['hash'], 'revision' => (int)$r['revision']] : null;
    }

    /** @return list<array> storico (più recente prima) */
    public function history(string $type, string $slug, string $lang = ''): array
    {
        $c = $this->get($type, $slug);
        if (!$c) return [];
        $q = $this->db->prepare('SELECT id,revision,action,author,status,hash,created_at FROM ' . $this->t('revisions') . ' WHERE content_id=? AND lang=? ORDER BY revision DESC');
        $q->execute([$c['id'], $lang]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    // ------------------------------------------------------------ scrittura

    /**
     * Crea o aggiorna un contenuto. Restituisce "created", "updated" o "unchanged" (nessuna revisione se nulla cambia).
     * Lo stato segue il campo `draft` del contratto quando il tipo lo prevede (draft=true → bozza, Astro la mostra solo
     * in anteprima/staging); senza `draft` lo stato è quello indicato.
     */
    public function save(string $type, string $slug, array $data, string $body, string $author, ?string $status = null, ?string $publishAt = null, string $action = 'save', ?string $sourceHash = null): string
    {
        $this->check($type, $slug, $data, $body, $author);
        if ($sourceHash !== null && !preg_match('/^[a-f0-9]{64}$/D', $sourceHash)) throw new InvalidArgumentException('impronta della sorgente non valida');
        $status ??= $this->schema($type)->has('draft') ? (!empty($data['draft']) ? 'draft' : 'published') : 'published';
        if (!in_array($status, self::STATUSES, true)) throw new InvalidArgumentException('stato non valido');
        if ($status === 'scheduled' && ($publishAt === null || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/D', $publishAt))) throw new InvalidArgumentException('data di programmazione non valida');
        if ($status !== 'scheduled') $publishAt = null;
        elseif (strlen($publishAt) === 16) $publishAt .= ':00'; // stessa forma restituita da MySQL
        $hash = self::hash($data, $body);
        return $this->tx(function () use ($type, $slug, $data, $body, $author, $status, $publishAt, $hash, $action, $sourceHash) {
            $cur = $this->get($type, $slug);
            $now = $this->now();
            $json = self::json($data);
            // Impronta per le traduzioni: data dall'import/rollback; altrimenti invariata se il testo non cambia (anche se cambia solo la bozza).
            $fp = self::sourceFingerprint($data, $body);
            $src = $sourceHash ?? (($cur && self::sourceFingerprint($cur['data'], $cur['body']) === $fp && $cur['source_hash'] !== '') ? $cur['source_hash'] : $fp);
            if ($cur && $cur['hash'] === $hash && $cur['status'] === $status && $cur['publish_at'] === $publishAt && $cur['source_hash'] === $src) return 'unchanged';
            if (!$cur) {
                $this->db->prepare('DELETE FROM ' . $this->t('removed') . ' WHERE type=? AND slug=?')->execute([$type, $slug]);
                $q = $this->db->prepare('INSERT INTO ' . $this->t('content') . ' (type,slug,status,publish_at,data_json,body,hash,revision,created_at,updated_at,updated_by,source_hash) VALUES (?,?,?,?,?,?,?,1,?,?,?,?)');
                $q->execute([$type, $slug, $status, $publishAt, $json, $body, $hash, $now, $now, $author, $src]);
                $id = (int)$this->db->lastInsertId(); $rev = 1;
            } else {
                $id = $cur['id']; $rev = $cur['revision'] + 1;
                $q = $this->db->prepare('UPDATE ' . $this->t('content') . ' SET status=?,publish_at=?,data_json=?,body=?,hash=?,revision=?,updated_at=?,updated_by=?,source_hash=? WHERE id=? AND revision=?');
                $q->execute([$status, $publishAt, $json, $body, $hash, $rev, $now, $author, $src, $id, $cur['revision']]);
                if ($q->rowCount() !== 1) throw new RuntimeException('contenuto modificato da un altro salvataggio: ricarica');
            }
            $this->revision($id, '', $rev, $action, $author, $slug, $status, $json, $body, $hash, $now, $src);
            return $cur ? 'updated' : 'created';
        });
    }

    /** SEO Autopilot e pannello SEO: cambia solo i campi SEO del contenuto (o della traduzione se $lang). */
    public function saveSeo(string $type, string $slug, array $seo, string $author, string $lang = ''): string
    {
        $extra = array_diff(array_keys($seo), self::SEO_FIELDS);
        if ($extra) throw new TpsContentInvalid(array_map(fn($k) => "$k: non è un campo SEO", $extra));
        if ($lang === '') {
            $c = $this->get($type, $slug) ?? throw new InvalidArgumentException('contenuto inesistente');
            return $this->save($type, $slug, array_replace($c['data'], $seo), $c['body'], $author, $c['status'], $c['publish_at'], 'seo');
        }
        $t = $this->translation($type, $slug, $lang) ?? throw new InvalidArgumentException('traduzione inesistente');
        return $this->saveTranslation($type, $slug, $lang, array_replace($t['data'], $seo), $t['body'], $author, 'seo');
    }

    /** Traduzione: dati completi secondo lo schema "translations" (kind/lang/source coerenti con il contenuto). */
    public function saveTranslation(string $type, string $slug, string $lang, array $data, string $body, string $author, string $action = 'save'): string
    {
        if (!preg_match(self::LANG, $lang)) throw new InvalidArgumentException('lingua non valida');
        if (($data['kind'] ?? null) !== $type || ($data['lang'] ?? null) !== $lang || ($data['source'] ?? null) !== $slug) throw new TpsContentInvalid(['kind/lang/source: non corrispondono al contenuto']);
        $errors = array_merge($this->schema('translations')->validate($data), self::bodyErrors($body), self::extrasErrors($data));
        if (!preg_match(self::AUTHOR, $author)) throw new InvalidArgumentException('autore non valido');
        if ($errors) throw new TpsContentInvalid($errors);
        $hash = self::hash($data, $body);
        return $this->tx(function () use ($type, $slug, $lang, $data, $body, $author, $hash, $action) {
            $c = $this->get($type, $slug) ?? throw new InvalidArgumentException('contenuto di origine inesistente: ' . "$type/$slug");
            $cur = $this->translation($type, $slug, $lang);
            if ($cur && $cur['hash'] === $hash) return 'unchanged';
            $now = $this->now(); $json = self::json($data); $rev = ($cur['revision'] ?? 0) + 1;
            if (!$cur) {
                $q = $this->db->prepare('INSERT INTO ' . $this->t('i18n') . ' (content_id,lang,data_json,body,hash,revision,updated_at,updated_by) VALUES (?,?,?,?,?,?,?,?)');
                $q->execute([$c['id'], $lang, $json, $body, $hash, $rev, $now, $author]);
            } else {
                $q = $this->db->prepare('UPDATE ' . $this->t('i18n') . ' SET data_json=?,body=?,hash=?,revision=?,updated_at=?,updated_by=? WHERE content_id=? AND lang=? AND revision=?');
                $q->execute([$json, $body, $hash, $rev, $now, $author, $c['id'], $lang, $cur['revision']]);
                if ($q->rowCount() !== 1) throw new RuntimeException('traduzione modificata da un altro salvataggio: ricarica');
            }
            $this->revision($c['id'], $lang, $rev, $action, $author, $slug, $c['status'], $json, $body, $hash, $now);
            return $cur ? 'updated' : 'created';
        });
    }

    /** Cambia lo slug: il vecchio indirizzo diventa un redirect 301 (catene risolte verso l'ultimo slug). */
    /**
     * Il redirect 301 è registrato qui, ma il sito lo applica solo quando il Core conosce gli indirizzi di ogni tipo e lingua
     * (modelli del tema, fase 2 dell'editor). Fino ad allora il cambio di indirizzo è sospeso: la vecchia pagina sparirebbe.
     */
    public const RENAME_PENDING = 'indirizzo: il cambio di indirizzo (con redirect 301) sarà disponibile con la pubblicazione dal Core; per ora lascia l\'indirizzo invariato, altrimenti la vecchia pagina sparirebbe da Google';
    /** Vale per tutti i tipi (prove della logica del redirect). */
    public static bool $redirectsApplied = false;
    /** Tipi le cui pagine le scrive il Core in questo ambiente: lì il redirect 301 è applicato davvero (.htaccess). */
    public static array $renameTypes = [];
    public static function renameAvailable(?string $type = null): bool { return self::$redirectsApplied || ($type !== null && in_array($type, self::$renameTypes, true)); }

    public function rename(string $type, string $from, string $to, string $author): void
    {
        if (!self::renameAvailable($type)) throw new TpsContentInvalid([self::RENAME_PENDING]);
        if (!preg_match(self::SLUG, $to)) throw new TpsContentInvalid(['slug: solo lettere minuscole, numeri e trattini']);
        $this->tx(function () use ($type, $from, $to, $author) {
            $c = $this->get($type, $from) ?? throw new InvalidArgumentException('contenuto inesistente');
            if ($this->get($type, $to)) throw new InvalidArgumentException('slug già usato');
            $now = $this->now();
            $this->db->prepare('UPDATE ' . $this->t('content') . ' SET slug=?,revision=revision+1,updated_at=?,updated_by=? WHERE id=?')->execute([$to, $now, $author, $c['id']]);
            $this->revision($c['id'], '', $c['revision'] + 1, 'rename', $author, $to, $c['status'], self::json($c['data']), $c['body'], $c['hash'], $now, $c['source_hash']);
            foreach ($this->db->query('SELECT lang,data_json FROM ' . $this->t('i18n') . ' WHERE content_id=' . (int)$c['id'])->fetchAll(PDO::FETCH_ASSOC) as $tr) {
                $d = json_decode($tr['data_json'], true); $d['source'] = $to;
                $this->db->prepare('UPDATE ' . $this->t('i18n') . ' SET data_json=? WHERE content_id=? AND lang=?')->execute([self::json($d), $c['id'], $tr['lang']]);
            }
            if ($c['status'] === 'published') {
                $this->db->prepare('UPDATE ' . $this->t('redirects') . ' SET to_slug=? WHERE type=? AND to_slug=?')->execute([$to, $type, $from]);
                $this->db->prepare('DELETE FROM ' . $this->t('redirects') . ' WHERE type=? AND from_slug=?')->execute([$type, $to]);
                $this->db->prepare('INSERT INTO ' . $this->t('redirects') . ' (type,lang,from_slug,to_slug,created_at) VALUES (?,?,?,?,?)')->execute([$type, '', $from, $to, $now]);
            }
        });
    }

    /**
     * Elimina un contenuto con le sue traduzioni (solo gli amministratori, dall'editor). Lo storico delle revisioni resta
     * (revisione "delete"); i redirect che portavano al contenuto si tolgono. Registra l'eliminazione (tabella "removed"):
     * il ponte dai Markdown non lo ripesca e la migrazione Staging → Live la porta su www.
     */
    public function delete(string $type, string $slug, string $author, ?string $redirectTo = null): void
    {
        if (!preg_match(self::AUTHOR, $author)) throw new InvalidArgumentException('autore non valido');
        $this->schema($type);
        $this->tx(function () use ($type, $slug, $author, $redirectTo) {
            $c = $this->get($type, $slug) ?? throw new InvalidArgumentException('contenuto inesistente');
            if ($redirectTo !== null && ($redirectTo === $slug || !$this->get($type, $redirectTo))) throw new InvalidArgumentException('il contenuto verso cui reindirizzare non esiste');
            $trSlugs = [];
            foreach ($this->db->query('SELECT lang,data_json FROM ' . $this->t('i18n') . ' WHERE content_id=' . (int)$c['id'])->fetchAll(PDO::FETCH_ASSOC) as $tr) {
                $ts = json_decode($tr['data_json'], true)['slug'] ?? null;
                if (is_string($ts) && $ts !== '' && $ts !== $slug) $trSlugs[$tr['lang']] = $ts;
            }
            $now = $this->now();
            $this->revision($c['id'], '', $c['revision'] + 1, 'delete', $author, $slug, $c['status'], self::json($c['data']), $c['body'], $c['hash'], $now, $c['source_hash']);
            $this->db->prepare('DELETE FROM ' . $this->t('i18n') . ' WHERE content_id=?')->execute([$c['id']]);
            $this->db->prepare('DELETE FROM ' . $this->t('content') . ' WHERE id=?')->execute([$c['id']]);
            if ($redirectTo !== null) {
                // pagina unita a un'altra: tutti i suoi indirizzi (italiano, tradotti, vecchi) portano lì con un 301
                $this->addRedirect($type, '', $slug, $redirectTo);
                foreach ($trSlugs as $l => $ts) $this->addRedirect($type, (string)$l, $ts, $redirectTo);
            } else $this->db->prepare('DELETE FROM ' . $this->t('redirects') . ' WHERE type=? AND to_slug=?')->execute([$type, $slug]);
            $this->db->prepare('DELETE FROM ' . $this->t('removed') . ' WHERE type=? AND slug=?')->execute([$type, $slug]);
            $this->db->prepare('INSERT INTO ' . $this->t('removed') . ' (type,slug,removed_at,removed_by) VALUES (?,?,?,?)')->execute([$type, $slug, $now, $author]);
        });
    }

    /** Contenuti eliminati. @return list<array{type:string,slug:string,removed_at:string,removed_by:string}> */
    public function removed(): array
    {
        return $this->db->query('SELECT type,slug,removed_at,removed_by FROM ' . $this->t('removed') . ' ORDER BY type,slug')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Ripristina una revisione precedente (crea una nuova revisione "rollback"). */
    public function rollback(string $type, string $slug, int $revision, string $author, string $lang = ''): string
    {
        $c = $this->get($type, $slug) ?? throw new InvalidArgumentException('contenuto inesistente');
        $q = $this->db->prepare('SELECT * FROM ' . $this->t('revisions') . ' WHERE content_id=? AND lang=? AND revision=?');
        $q->execute([$c['id'], $lang, $revision]);
        $r = $q->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException('revisione inesistente');
        $data = json_decode($r['data_json'], true, 64, JSON_THROW_ON_ERROR);
        if ($lang !== '') { $data['source'] = $slug; return $this->saveTranslation($type, $slug, $lang, $data, $r['body'], $author, 'rollback'); }
        return $this->save($type, $slug, $data, $r['body'], $author, $r['status'] === 'scheduled' ? 'draft' : $r['status'], null, 'rollback', ($r['source_hash'] ?? '') !== '' ? $r['source_hash'] : null);
    }

    /** Pubblica i contenuti programmati scaduti (cron). @return list<string> "tipo/slug" pubblicati */
    public function publishDue(string $author = 'scheduler'): array
    {
        $q = $this->db->prepare('SELECT type,slug FROM ' . $this->t('content') . " WHERE status='scheduled' AND publish_at<=? ORDER BY publish_at, type, slug");
        $q->execute([$this->now()]);
        $done = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $c = $this->get($r['type'], $r['slug']);
            $data = $c['data'];
            if ($this->schema($r['type'])->has('draft')) $data['draft'] = false;
            $this->save($r['type'], $r['slug'], $data, $c['body'], $author, 'published', null, 'publish');
            $done[] = $r['type'] . '/' . $r['slug'];
        }
        return $done;
    }

    private function revision(int $id, string $lang, int $rev, string $action, string $author, string $slug, string $status, string $json, string $body, string $hash, string $now, string $sourceHash = ''): void
    {
        $this->db->prepare('INSERT INTO ' . $this->t('revisions') . ' (content_id,lang,revision,action,author,slug,status,data_json,body,hash,created_at,source_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id, $lang, $rev, mb_substr($action, 0, 20), $author, $slug, $status, $json, $body, $hash, $now, $sourceHash]);
    }

    /** Più operazioni in un'unica transazione (es. una richiesta di Claude): un errore = nessuna modifica. */
    public function transaction(callable $fn): mixed { return $this->tx($fn); }

    private function tx(callable $fn): mixed
    {
        if ($this->db->inTransaction()) return $fn();
        $this->db->beginTransaction();
        try {
            $r = $fn();
            // Un comando DDL (CREATE/ALTER) su MySQL chiude la transazione con un commit implicito: le operazioni fin lì
            // sono già salvate e le successive in autocommit. Lo si dice chiaramente invece di "There is no active transaction".
            if (!$this->db->inTransaction()) throw new RuntimeException('transazione chiusa da un commit implicito (comando DDL durante la richiesta): modifiche salvate senza transazione, controllare prima di riapplicare');
            $this->db->commit(); return $r;
        }
        catch (Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }

    // ------------------------------------------------------------ SEO: osservazioni di visibilità

    public const SEO_KINDS = ['ranking', 'traffic', 'audit', 'change'];
    private const SEO_METRICS = ['query' => 'string', 'position' => 'number', 'clicks' => 'int', 'impressions' => 'int', 'ctr' => 'number',
        'engine' => 'string', 'country' => 'string', 'device' => 'string', 'score' => 'number', 'issues' => 'int', 'field' => 'string', 'before' => 'string', 'after' => 'string', 'revision' => 'int'];

    /**
     * Registra un'osservazione per una pagina (tipo/slug/lingua): ranking (query, posizione), traffic (clic, impressioni),
     * audit (punteggio, problemi) o change (intervento di SEO Autopilot: campo, prima/dopo, revisione annullabile).
     */
    public function recordSeo(string $type, string $slug, string $lang, string $kind, string $source, string $observedOn, array $metrics, string $author, string $note = ''): int
    {
        $this->schema($type);
        if (!preg_match(self::SLUG, $slug) || !preg_match(self::LANG, $lang)) throw new InvalidArgumentException('pagina non valida');
        if (!in_array($kind, self::SEO_KINDS, true)) throw new InvalidArgumentException('tipo di osservazione non valido');
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,39}$/D', $source) || !preg_match(self::AUTHOR, $author)) throw new InvalidArgumentException('fonte o autore non validi');
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $observedOn, $d) || !checkdate((int)$d[2], (int)$d[3], (int)$d[1])) throw new InvalidArgumentException('data non valida');
        foreach ($metrics as $k => $v) {
            $want = self::SEO_METRICS[$k] ?? null;
            $okv = match ($want) { 'string' => is_string($v) && mb_strlen($v) <= 300, 'int' => is_int($v) && $v >= 0, 'number' => (is_int($v) || is_float($v)) && is_finite((float)$v), default => false };
            if (!$okv) throw new TpsContentInvalid(["$k: metrica non ammessa o non valida"]);
        }
        $this->db->prepare('INSERT INTO ' . $this->t('seo') . ' (type,slug,lang,observed_on,source,kind,metrics_json,note,created_at,created_by) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$type, $slug, $lang, $observedOn, $source, $kind, self::json($metrics), mb_substr($note, 0, 500), $this->now(), $author]);
        return (int)$this->db->lastInsertId();
    }

    /** Archivio SEO per la dashboard: tutte le osservazioni (filtrabili per pagina), in ordine cronologico. */
    public function seoReport(?string $type = null, ?string $slug = null, ?string $since = null): array
    {
        $w = []; $p = [];
        if ($type !== null) { $w[] = 'type=?'; $p[] = $type; }
        if ($slug !== null) { $w[] = 'slug=?'; $p[] = $slug; }
        if ($since !== null) { $w[] = 'observed_on>=?'; $p[] = $since; }
        $q = $this->db->prepare('SELECT type,slug,lang,observed_on,source,kind,metrics_json,note,created_by FROM ' . $this->t('seo') . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY observed_on,id');
        $q->execute($p);
        return array_map(fn($r) => ['type' => $r['type'], 'slug' => $r['slug'], 'lang' => $r['lang'], 'on' => $r['observed_on'], 'source' => $r['source'], 'kind' => $r['kind'],
            'metrics' => json_decode($r['metrics_json'], true), 'note' => $r['note'], 'by' => $r['created_by']], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    // ------------------------------------------------------------ import / export

    /**
     * Import idempotente di un export (dai Markdown o da un'altra installazione). Valida tutto prima di scrivere:
     * un solo contenuto non valido → nessuna modifica. Non cancella contenuti assenti dall'export.
     * @return array{created:int,updated:int,unchanged:int,errors:list<string>}
     */
    public function import(array $export, string $author = 'import'): array
    {
        self::checkExport($export);
        $col = $export['collections'];
        $errors = [];
        foreach ($this->types as $type) {
            foreach ($col[$type] ?? [] as $e) {
                $why = $this->schema($type)->validate($e['data'] ?? null);
                $why = array_merge($why, self::bodyErrors((string)($e['body'] ?? '')), preg_match(self::SLUG, (string)($e['id'] ?? '')) ? [] : ['slug non valido'],
                    !isset($e['source_hash']) || (is_string($e['source_hash']) && preg_match('/^[a-f0-9]{64}$/D', $e['source_hash'])) ? [] : ['impronta della sorgente non valida']);
                foreach ($why as $w) $errors[] = "$type/" . ($e['id'] ?? '?') . ": $w";
            }
        }
        $known = [];
        foreach ($this->types as $type) foreach ($col[$type] ?? [] as $e) $known["$type/{$e['id']}"] = true;
        foreach ($col['translations'] ?? [] as $e) {
            $d = $e['data'] ?? [];
            $kind = (string)($d['kind'] ?? ''); $lang = (string)($d['lang'] ?? ''); $src = (string)($d['source'] ?? '');
            if (!in_array($kind, $this->types, true)) continue;
            $why = array_merge($this->schema('translations')->validate($d), self::bodyErrors((string)($e['body'] ?? '')));
            if (($e['id'] ?? null) !== "$kind/$lang/$src") $why[] = 'id diverso da tipo/lingua/origine';
            if (!isset($known["$kind/$src"]) && !$this->get($kind, $src)) $why[] = 'contenuto di origine assente';
            foreach ($why as $w) $errors[] = 'translations/' . ($e['id'] ?? '?') . ": $w";
        }
        $out = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => $errors];
        if ($errors) return $out;
        $this->tx(function () use ($col, $author, &$out) {
            foreach ($this->types as $type) foreach ($col[$type] ?? [] as $e) $out[$this->save($type, $e['id'], $e['data'], (string)($e['body'] ?? ''), $author, null, null, 'import', $e['source_hash'] ?? null)]++;
            foreach ($col['translations'] ?? [] as $e) {
                $d = $e['data'];
                if (!in_array($d['kind'], $this->types, true)) continue;
                $out[$this->saveTranslation($d['kind'], $d['source'], $d['lang'], $d, (string)($e['body'] ?? ''), $author, 'import')]++;
            }
        });
        return $out;
    }

    /**
     * Ponte dai Markdown durante il passaggio (pubblicazione dal database, Markdown ancora nel repository):
     * aggiunge i contenuti e le traduzioni nuovi; aggiorna quelli esistenti SOLO se l'ultima modifica è un import
     * (mai toccati nell'editor). Ciò che è stato modificato nell'editor non viene mai sovrascritto: è segnalato in "protetti".
     * Valida tutto prima di scrivere (un errore = nessuna modifica). @return array{created:int,updated:int,unchanged:int,protected:list<string>,errors:list<string>}
     */
    public function importBridge(array $export): array
    {
        self::checkExport($export);
        $col = $export['collections'];
        $protected = [];
        $keep = static fn(?array $row): bool => $row !== null && ($row['updated_by'] ?? '') !== 'import';
        $gone = [];
        foreach ($this->removed() as $r) $gone["{$r['type']}/{$r['slug']}"] = true;
        $filtered = $col;
        foreach ($this->types as $type) {
            $filtered[$type] = [];
            foreach ($col[$type] ?? [] as $e) {
                if (isset($gone["$type/" . ($e['id'] ?? '')])) continue; // eliminato nell'editor: il Markdown non lo ripesca
                $c = $this->get($type, (string)($e['id'] ?? ''));
                if ($keep($c) && $c['hash'] !== self::hash($e['data'] ?? [], (string)($e['body'] ?? ''))) { $protected[] = "$type/{$e['id']}"; continue; }
                $filtered[$type][] = $e;
            }
        }
        $filtered['translations'] = [];
        foreach ($col['translations'] ?? [] as $e) {
            $d = $e['data'] ?? [];
            if (isset($gone[($d['kind'] ?? '') . '/' . ($d['source'] ?? '')])) continue;
            if (in_array($d['kind'] ?? null, $this->types, true) && $this->get((string)$d['kind'], (string)($d['source'] ?? ''))) {
                $t = $this->translationRow((string)$d['kind'], (string)$d['source'], (string)($d['lang'] ?? ''));
                if ($keep($t) && $t['hash'] !== self::hash($d, (string)($e['body'] ?? ''))) { $protected[] = 'translations/' . ($e['id'] ?? '?'); continue; }
            }
            $filtered['translations'][] = $e;
        }
        $filtered = ['format' => self::FORMAT, 'version' => self::FORMAT_VERSION, 'collections' => $filtered, 'checksum' => hash('sha256', self::canonical($filtered))];
        return $this->import($filtered, 'import') + ['protected' => $protected];
    }

    private function translationRow(string $type, string $slug, string $lang): ?array
    {
        $q = $this->db->prepare('SELECT i.hash,i.updated_by FROM ' . $this->t('i18n') . ' i JOIN ' . $this->t('content') . ' c ON c.id=i.content_id WHERE c.type=? AND c.slug=? AND i.lang=?');
        $q->execute([$type, $slug, $lang]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Anteprima di un import, senza scrivere: quanti contenuti/traduzioni sarebbero nuovi, modificati o invariati. */
    public function importPreview(array $export): array
    {
        self::checkExport($export);
        $out = ['nuovi' => 0, 'modificati' => 0, 'invariati' => 0];
        foreach ($this->types as $type) foreach ($export['collections'][$type] ?? [] as $e) {
            $c = $this->get($type, (string)$e['id']);
            $out[!$c ? 'nuovi' : ($c['hash'] === self::hash($e['data'], (string)($e['body'] ?? '')) && ($e['source_hash'] ?? $c['source_hash']) === $c['source_hash'] ? 'invariati' : 'modificati')]++;
        }
        foreach ($export['collections']['translations'] ?? [] as $e) {
            $d = $e['data'] ?? []; if (!in_array($d['kind'] ?? null, $this->types, true)) continue;
            $tr = $this->get($d['kind'], (string)$d['source']) ? $this->translation($d['kind'], (string)$d['source'], (string)$d['lang']) : null;
            $out[!$tr ? 'nuovi' : ($tr['hash'] === self::hash($d, (string)($e['body'] ?? '')) ? 'invariati' : 'modificati')]++;
        }
        return $out;
    }

    /**
     * Export deterministico per la build Astro: tutti i contenuti con i loro dati (le bozze portano draft=true e Astro
     * le mostra solo fuori produzione, come con i Markdown). I programmati non ancora scaduti restano fuori.
     */
    public function export(): array
    {
        $collections = [];
        foreach ($this->types as $type) {
            $collections[$type] = [];
            foreach ($this->list($type) as $c) {
                if ($c['status'] === 'scheduled') continue;
                $collections[$type][] = ['id' => $c['slug'], 'data' => $c['data'], 'body' => $c['body'], 'source_hash' => $c['source_hash'] !== '' ? $c['source_hash'] : self::sourceFingerprint($c['data'], $c['body'])];
            }
        }
        $tr = [];
        $q = $this->db->query('SELECT c.type,c.slug,c.status,i.lang,i.data_json,i.body FROM ' . $this->t('i18n') . ' i JOIN ' . $this->t('content') . ' c ON c.id=i.content_id');
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['status'] === 'scheduled' || !in_array($r['type'], $this->types, true)) continue;
            $tr[] = ['id' => "{$r['type']}/{$r['lang']}/{$r['slug']}", 'data' => json_decode($r['data_json'], true, 64, JSON_THROW_ON_ERROR), 'body' => $r['body']];
        }
        usort($tr, fn($a, $b) => strcmp($a['id'], $b['id']));
        $collections['translations'] = $tr;
        // "edited": contenuti e traduzioni la cui ultima modifica viene dall'editor (non dall'import dei Markdown). Fuori dal checksum.
        $edited = (int)$this->db->query('SELECT COUNT(*) FROM ' . $this->t('content') . " WHERE updated_by<>'import'")->fetchColumn()
            + (int)$this->db->query('SELECT COUNT(*) FROM ' . $this->t('i18n') . " WHERE updated_by<>'import'")->fetchColumn();
        $out = ['format' => self::FORMAT, 'version' => self::FORMAT_VERSION, 'source' => 'tps-content-editor', /* valore del formato v1, invariato */ 'collections' => $collections,
            'checksum' => hash('sha256', self::canonical($collections)), 'edited' => $edited];
        // Media caricati (foto e video in /media/): fuori dal checksum, che resta confrontabile con l'export dei Markdown.
        try { $media = $this->mediaExport(); } catch (Throwable) { $media = []; }
        if ($media) $out['media'] = $media;
        // Contenuti eliminati nell'editor: la pubblicazione li toglie anche dalla build di riferimento dai Markdown. Fuori dal checksum.
        $removed = array_map(fn($r) => ['type' => $r['type'], 'slug' => $r['slug']], array_values(array_filter($this->removed(), fn($r) => in_array($r['type'], $this->types, true))));
        if ($removed) { $out['removed'] = $removed; $out['edited'] += count($removed); }
        // Redirect 301 (cambi di indirizzo, indirizzi tradotti, eliminazioni con rimando): li scrive la build. Fuori dal checksum.
        $redirects = array_values(array_map(fn($r) => array_filter($r, fn($v, $k) => $k !== 'lang' || $v !== '', ARRAY_FILTER_USE_BOTH), array_filter($this->redirects(), fn($r) => in_array($r['type'], $this->types, true))));
        if ($redirects) $out['redirects'] = $redirects;
        return $out;
    }

    /** @return list<array{type:string,from:string,to:string}> */
    /**
     * Redirect 301 da un indirizzo vecchio (slug, in una lingua o in tutte) al contenuto $to (slug italiano attuale).
     * I redirect che puntavano a $from seguono (niente catene); un redirect da un indirizzo che è di nuovo un contenuto si toglie.
     */
    public function addRedirect(string $type, string $lang, string $from, string $to): void
    {
        if ($from === $to && $lang === '') return;
        $now = $this->now();
        $this->db->prepare('UPDATE ' . $this->t('redirects') . ' SET to_slug=? WHERE type=? AND to_slug=?')->execute([$to, $type, $from]);
        $this->db->prepare('DELETE FROM ' . $this->t('redirects') . ' WHERE type=? AND lang=? AND from_slug=?')->execute([$type, $lang, $from]);
        $this->db->prepare('INSERT INTO ' . $this->t('redirects') . ' (type,lang,from_slug,to_slug,created_at) VALUES (?,?,?,?,?)')->execute([$type, $lang, $from, $to, $now]);
    }

    /**
     * Redirect 301 aggiunto a mano (richieste dell'editor, op "redirect"): da un indirizzo che non è un contenuto
     * a un contenuto esistente. $lang '' = l'indirizzo in tutte le lingue che usano lo slug italiano.
     */
    public function manualRedirect(string $type, string $lang, string $from, string $to, string $author): string
    {
        if (!preg_match(self::AUTHOR, $author)) throw new InvalidArgumentException('autore non valido');
        $this->schema($type);
        foreach ([$from, $to] as $x) if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $x)) throw new InvalidArgumentException("indirizzo non valido: $x");
        if ($lang !== '' && !preg_match('/^[a-z]{2}$/D', $lang)) throw new InvalidArgumentException('lingua non valida');
        if ($from === $to) throw new InvalidArgumentException('redirect verso sé stesso');
        if (!$this->get($type, $to)) throw new InvalidArgumentException("il contenuto di destinazione $type/$to non esiste");
        if ($lang === '' && $this->get($type, $from)) throw new InvalidArgumentException("$type/$from è un contenuto vivo: niente redirect");
        if ($lang !== '') foreach ($this->db->query('SELECT data_json FROM ' . $this->t('i18n') . ' WHERE lang=' . $this->db->quote($lang))->fetchAll(PDO::FETCH_COLUMN) as $j) {
            if ((json_decode((string)$j, true)['slug'] ?? null) === $from) throw new InvalidArgumentException("$from è l'indirizzo vivo di una traduzione: niente redirect");
        }
        $this->tx(fn() => $this->addRedirect($type, $lang, $from, $to));
        return 'redirect 301 ' . ($lang === '' ? '' : "[$lang] ") . "$from → $to";
    }

    public function redirects(): array
    {
        return array_map(fn($r) => ['type' => $r['type'], 'lang' => (string)$r['lang'], 'from' => $r['from_slug'], 'to' => $r['to_slug']],
            $this->db->query('SELECT type,lang,from_slug,to_slug FROM ' . $this->t('redirects') . ' ORDER BY type,lang,from_slug')->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function checkExport(array $export): void
    {
        if (($export['format'] ?? null) !== self::FORMAT || ($export['version'] ?? null) !== self::FORMAT_VERSION) throw new InvalidArgumentException('formato di export non supportato');
        if (!is_array($export['collections'] ?? null)) throw new InvalidArgumentException('export senza collezioni');
        if (!is_string($export['checksum'] ?? null) || !hash_equals(hash('sha256', self::canonical($export['collections'])), $export['checksum'])) throw new InvalidArgumentException('checksum dell\'export non valido');
    }

    // ------------------------------------------------------------ forma canonica

    /** Stessa forma di canonical() in scripts/content-export-md.mjs: chiavi ordinate, liste in ordine, JSON senza spazi. */
    public static function canonical(mixed $v): string
    {
        if (is_array($v)) {
            if (array_is_list($v)) return '[' . implode(',', array_map([self::class, 'canonical'], $v)) . ']';
            $keys = array_map('strval', array_keys($v));
            usort($keys, [self::class, 'utf16Compare']);
            return '{' . implode(',', array_map(fn($k) => self::scalar($k) . ':' . self::canonical($v[$k]), $keys)) . '}';
        }
        return self::scalar($v);
    }

    private static function scalar(mixed $v): string
    {
        if (is_float($v) && floor($v) === $v && abs($v) < 1e15) return (string)(int)$v; // come JSON.stringify(12.0) === "12"
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** Ordine di Array.prototype.sort() di JavaScript (unità UTF-16). */
    private static function utf16Compare(string $a, string $b): int
    {
        return strcmp(mb_convert_encoding($a, 'UTF-16BE', 'UTF-8'), mb_convert_encoding($b, 'UTF-16BE', 'UTF-8'));
    }

    public static function hash(array $data, string $body): string { return hash('sha256', self::canonical(['data' => $data, 'body' => $body])); }
    public static function json(array $data): string { return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION); }
}

/** Dati non validi: elenco leggibile dei motivi (per il pannello e per l'API). */
final class TpsContentInvalid extends InvalidArgumentException
{
    /** @param list<string> $errors */
    public function __construct(public readonly array $errors) { parent::__construct('dati non validi: ' . implode('; ', array_slice($errors, 0, 5))); }
}
