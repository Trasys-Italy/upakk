<?php
declare(strict_types=1);
/**
 * TPS Core — bozze da approvare (26/12/2026).
 *
 * Flusso: un agente (Muse) deposita una bozza via API (backend/review-api.php) come contenuto
 * draft autore "claude"; il titolare riceve un avviso email con link diretto alla bozza nel
 * pannello operativo (sezione "Bozze da approvare", permesso posts.review e affini), la legge
 * in anteprima e in fondo alla pagina trova i comandi Approva / Richiedi modifiche.
 * Approva = pubblicazione immediata (status published + richiesta di ripubblicazione) e
 * notifica email a Muse con tutto il necessario per la distribuzione social immediata.
 * Richiedi modifiche = nota salvata sulla bozza + email a Muse.
 * Le decisioni sono registrate in tabella (pending|approved|changes_requested) con ack di
 * distribuzione idempotente, così Muse rileva le approvazioni non ancora distribuite senza
 * duplicati (email immediata + polling dell'endpoint esiti come rete di sicurezza).
 * Vedi docs/tps/BOZZE-DA-APPROVARE.md.
 */
require_once __DIR__ . '/content-core.php';
require_once __DIR__ . '/content-media.php';
require_once dirname(__DIR__) . '/core-crypto.php';
require_once dirname(__DIR__) . '/smtp-core.php';

final class TpsContentReview
{
    /** Directory comune degli articoli, uguale su tutti i siti TPS e in tutte le lingue. */
    public const BLOG_DIR = 'blog';
    public const STATUSES = ['pending', 'approved', 'changes_requested'];
    public const DEFAULT_NOTIFY_EMAIL = 'antonio.aloisio@trasys.it';
    public const DEFAULT_MUSE_EMAIL = 'trasys@muse.ai';

    /** @var null|Closure(string,string,string):void mailer iniettabile (test); null = SMTP del pannello */
    private ?Closure $mailer;

    public function __construct(
        private readonly PDO $db,
        private readonly TpsContentStore $store,
        private readonly string $privateDir,
        ?Closure $mailer = null,
        private readonly ?string $mediaDir = null,
    ) {
        $this->mailer = $mailer;
        self::migrate($db);
    }

    private function t(): string { return contentTable('review_decisions'); }

    /** Tabella decisioni: idempotente, stesso stile delle migrazioni contenuti. */
    public static function migrate(PDO $db): void
    {
        $t = contentTable('review_decisions');
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $ref = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $end = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $db->exec("CREATE TABLE IF NOT EXISTS $t (
            id $id,
            content_id $ref NOT NULL,
            type VARCHAR(40) NOT NULL,
            slug VARCHAR(190) NOT NULL,
            revision INTEGER NOT NULL,
            status VARCHAR(24) NOT NULL DEFAULT 'pending',
            score INTEGER NULL,
            social_text TEXT NULL,
            cover_media_id VARCHAR(81) NULL,
            cover_url VARCHAR(255) NULL,
            public_path VARCHAR(255) NULL,
            note TEXT NULL,
            decided_by VARCHAR(80) NULL,
            created_at VARCHAR(19) NOT NULL,
            updated_at VARCHAR(19) NOT NULL,
            decided_at VARCHAR(19) NULL,
            distribution_ack_at VARCHAR(19) NULL,
            distribution_json TEXT NULL,
            UNIQUE(content_id, revision)
        )$end");
    }

    // ------------------------------------------------------------ impostazioni e chiave

    public static function settingsFile(string $privateDir): string
    {
        return rtrim($privateDir, '/') . '/review-api.json';
    }

    /**
     * Interruttori (decisione titolare 30/12/2026):
     * - auto_approve (default attivo): ogni bozza depositata si pubblica subito; spento, attende Approva in /preview
     *   anche se il deposito chiede auto_approve. Comanda sempre l'interruttore del pannello.
     * - muse_social_notify (default spento): i social li fa Muse tramite l'iscrizione alla newsletter, quindi
     *   l'email diretta "distribuisci sui social" a ogni approvazione resta spenta per evitare doppioni.
     * @return array{keys:list<array{id:string,sha256:string,created_at:string}>,notify_email:string,muse_email:string,auto_approve:bool,muse_social_notify:bool}
     */
    public static function loadSettings(string $privateDir): array
    {
        $out = ['keys' => [], 'notify_email' => self::DEFAULT_NOTIFY_EMAIL, 'muse_email' => self::DEFAULT_MUSE_EMAIL,
            'auto_approve' => true, 'muse_social_notify' => false];
        $f = self::settingsFile($privateDir);
        if (!is_file($f)) return $out;
        $raw = json_decode((string)@file_get_contents($f), true);
        if (!is_array($raw)) return $out;
        foreach ((array)($raw['keys'] ?? []) as $k) {
            if (is_array($k) && is_string($k['sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $k['sha256'])) {
                $out['keys'][] = ['id' => is_string($k['id'] ?? null) ? $k['id'] : '', 'sha256' => $k['sha256'],
                    'created_at' => is_string($k['created_at'] ?? null) ? $k['created_at'] : ''];
            }
        }
        $out['keys'] = array_slice($out['keys'], 0, 2);
        foreach (['notify_email', 'muse_email'] as $field) {
            $v = $raw[$field] ?? null;
            if (is_string($v) && filter_var($v, FILTER_VALIDATE_EMAIL)) $out[$field] = $v;
        }
        foreach (['auto_approve', 'muse_social_notify'] as $flag) {
            if (is_bool($raw[$flag] ?? null)) $out[$flag] = $raw[$flag];
        }
        return $out;
    }

    public static function saveSettings(string $privateDir, array $settings): void
    {
        $dir = rtrim($privateDir, '/');
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('cartella privata');
        $data = ['version' => 1, 'keys' => array_values(array_slice((array)($settings['keys'] ?? []), 0, 2)),
            'notify_email' => (string)($settings['notify_email'] ?? self::DEFAULT_NOTIFY_EMAIL),
            'muse_email' => (string)($settings['muse_email'] ?? self::DEFAULT_MUSE_EMAIL),
            'auto_approve' => (bool)($settings['auto_approve'] ?? true),
            'muse_social_notify' => (bool)($settings['muse_social_notify'] ?? false)];
        $tmp = $dir . '/.review-api.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) === false) {
            throw new RuntimeException('scrittura impostazioni bozze');
        }
        chmod($tmp, 0600);
        if (!rename($tmp, self::settingsFile($dir))) { @unlink($tmp); throw new RuntimeException('scrittura impostazioni bozze'); }
        chmod(self::settingsFile($dir), 0600);
    }

    /** Genera una nuova chiave (rotazione: restano valide al massimo le ultime 2). La chiave in chiaro si mostra una sola volta. */
    public static function generateKey(string $privateDir): string
    {
        $key = 'tps_review_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $s = self::loadSettings($privateDir);
        array_unshift($s['keys'], ['id' => bin2hex(random_bytes(4)), 'sha256' => hash('sha256', $key), 'created_at' => gmdate('Y-m-d H:i:s')]);
        self::saveSettings($privateDir, $s);
        return $key;
    }

    public static function revokeKeys(string $privateDir): void
    {
        $s = self::loadSettings($privateDir);
        $s['keys'] = [];
        self::saveSettings($privateDir, $s);
    }

    public static function keyValid(string $privateDir, ?string $candidate): bool
    {
        if (!is_string($candidate) || !preg_match('/^[A-Za-z0-9_-]{32,128}$/D', $candidate)) return false;
        $hash = hash('sha256', $candidate);
        foreach (self::loadSettings($privateDir)['keys'] as $k) {
            if (hash_equals($k['sha256'], $hash)) return true;
        }
        return false;
    }

    // ------------------------------------------------------------ email (best-effort)

    /** Invia una notifica; false se SMTP non configurato o invio fallito. Non blocca mai il flusso. */
    public function notify(string $to, string $subject, string $body): bool
    {
        $subject = substr(preg_replace('/[^\x20-\x7e]/', '', $subject) ?? '', 0, 160);
        $body = substr($body, 0, 8000);
        try {
            if ($this->mailer !== null) { ($this->mailer)($to, $subject, $body); return true; }
            $cfg = smtpLoad($this->privateDir);
            if ($cfg === null) { error_log('TPS bozze: SMTP non configurato, notifica non inviata a ' . $to); return false; }
            smtpSendText($cfg, $to, $subject, $body);
            return true;
        } catch (Throwable $e) {
            error_log('TPS bozze: notifica email fallita (' . get_class($e) . ')');
            return false;
        }
    }

    // ------------------------------------------------------------ deposito bozza (API Muse)

    /**
     * Deposita/aggiorna una bozza autore "claude" e crea la decisione pending.
     * $payload: type, slug, data (campi schema), body (Markdown), score?, social?, public_path?,
     * cover? {id, alt, author, license, filename, data_base64}.
     * Guardie: mai sovrascrivere un contenuto pubblicato o una bozza di altri.
     * @return array{decision:array,notified:bool,review_url:string}
     */
    public function deposit(array $payload, string $baseUrl): array
    {
        $type = (string)($payload['type'] ?? '');
        $slug = (string)($payload['slug'] ?? '');
        $data = $payload['data'] ?? null;
        $body = $payload['body'] ?? null;
        if (!is_array($data) || !is_string($body)) throw new InvalidArgumentException('data e body obbligatori');
        $existing = $this->store->get($type, $slug);
        if ($existing !== null) {
            if ($existing['status'] !== 'draft') throw new DomainException('contenuto gia pubblicato: deposito rifiutato');
            if (($existing['created_by'] ?? '') !== 'claude') throw new DomainException('bozza di un altro autore: deposito rifiutato');
        }
        $root = dirname($this->mediaDir());
        if ($type === 'blog') $body = TpsContentBody::movedLinks($body, contentMovedSections());
        // Controllo prima di salvare il file: una bozza respinta non lascia foto inutilizzate. Per gli articoli la copertina prende
        // il posto della prima immagine inesistente; ogni altro problema va corretto da chi deposita.
        $hasCover = is_array($payload['cover'] ?? null);
        $check = $type === 'blog' && $hasCover ? TpsContentBody::withCover($body, 'https://copertina', '', $root) : $body;
        if ($bad = TpsContentBody::problems($check, $root)) throw new InvalidArgumentException('testo da correggere: ' . implode('; ', array_slice($bad, 0, 5)));
        $coverId = null; $coverUrl = null;
        if (is_array($payload['cover'] ?? null)) {
            [$coverId, $coverUrl] = $this->storeCover($payload['cover']);
            // Copertina: campo photo/foto se lo schema del tipo lo prevede, altrimenti prima immagine del testo (content-body.php).
            if (in_array($type, ['pages'], true)) $data['photo'] = $coverId;
            elseif (in_array($type, ['calabria', 'ricette', 'dispensa'], true)) $data['foto'] = $coverId;
            else $body = TpsContentBody::withCover($body, $coverUrl, (string)$payload['cover']['alt'], $root);
        }
        if (array_key_exists('draft', $data) || in_array($type, ['blog', 'pages'], true)) $data['draft'] = true;
        $social = is_string($payload['social'] ?? null) ? substr(trim($payload['social']), 0, 1000)
            : (is_string($data['social'] ?? null) ? $data['social'] : null);
        $score = isset($payload['score']) && is_numeric($payload['score']) ? max(0, min(100, (int)$payload['score'])) : null;
        // Gli articoli stanno sempre nella directory comune: un public_path diverso nel deposito non conta.
        $publicPath = $type !== 'blog' && is_string($payload['public_path'] ?? null) && str_starts_with($payload['public_path'], '/')
            ? substr($payload['public_path'], 0, 255) : self::defaultPublicPath($type, $slug);

        $this->store->save($type, $slug, $data, $body, 'claude', 'draft', null, 'save');
        $item = $this->store->get($type, $slug);
        $now = gmdate('Y-m-d H:i:s');
        $check = $this->db->prepare('SELECT id FROM ' . $this->t() . ' WHERE content_id=? AND revision=?');
        $check->execute([(int)$item['id'], (int)$item['revision']]);
        if ($check->fetch()) {
            $this->db->prepare('UPDATE ' . $this->t() . ' SET status=?,score=?,social_text=?,cover_media_id=?,cover_url=?,public_path=?,updated_at=? WHERE content_id=? AND revision=?')
                ->execute(['pending', $score, $social, $coverId, $coverUrl, $publicPath, $now, (int)$item['id'], (int)$item['revision']]);
        } else {
            $this->db->prepare('INSERT INTO ' . $this->t() . ' (content_id,type,slug,revision,status,score,social_text,cover_media_id,cover_url,public_path,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([(int)$item['id'], $type, $slug, (int)$item['revision'], 'pending', $score, $social, $coverId, $coverUrl, $publicPath, $now, $now]);
        }
        $decision = $this->decisionFor((int)$item['id'], (int)$item['revision']);
        $reviewUrl = rtrim($baseUrl, '/') . '/preview/?id=' . (int)$decision['id'];
        // Auto-approvazione (decisione titolare 30/12/2026): la decide l'interruttore del pannello
        // (default attivo), non il payload. Attiva: la bozza si pubblica subito; /preview resta per
        // lettura e controllo. Spenta: la bozza attende Approva in /preview.
        $settings = self::loadSettings($this->privateDir);
        $title = (string)($data['title'] ?? $slug);
        if ($settings['auto_approve']) {
            $out = $this->approve((int)$decision['id'], 'auto-approvazione', $baseUrl);
            $this->notify($settings['notify_email'], 'Post pubblicato automaticamente: ' . $title,
                "Ciao Antonio,\nun nuovo post e' stato pubblicato automaticamente (auto-approvazione attiva).\n\n"
                . 'Titolo: ' . $title . "\nTipo: " . $type . "\nIndirizzo: " . $out['public_url'] . "\n\n"
                . "Lo trovi nella sezione Post del pannello. Per fermare le pubblicazioni automatiche: Bozze da approvare > Auto-approvazione.\n");
            return ['decision' => $out['decision'], 'notified' => $out['notified'],
                'review_url' => $reviewUrl, 'public_url' => $out['public_url'], 'auto_approved' => true];
        }
        // Solo avviso con link diretto alla bozza: niente comandi in email, niente allegati.
        $notified = $this->notify($settings['notify_email'],
            'Bozza da approvare: ' . $title,
            "Ciao Antonio,\nuna nuova bozza e' pronta per la tua approvazione nell'area protetta di Trasys.it.\n\n"
            . 'Titolo: ' . $title . "\nTipo: " . $type . ($score !== null ? "\nPunteggio qualita': " . $score . '/100' : '') . "\n\n"
            . "Leggila e approva (o richiedi modifiche) da qui:\n" . $reviewUrl . "\n\nMuse\n");
        return ['decision' => $decision, 'notified' => $notified, 'review_url' => $reviewUrl];
    }

    private function mediaDir(): string { return $this->mediaDir ?? contentMediaDir(); }

    /** @return array{0:string,1:string} id media e URL pubblico della copertina */
    private function storeCover(array $cover): array
    {
        $b64 = (string)($cover['data_base64'] ?? '');
        $bin = base64_decode($b64, true);
        if ($bin === false || $bin === '' || strlen($bin) > TpsContentMedia::MAX_IMAGE) {
            throw new InvalidArgumentException('copertina: data_base64 non valido o oltre 10 MB');
        }
        foreach (['alt', 'author', 'license'] as $f) {
            if (trim((string)($cover[$f] ?? '')) === '') throw new InvalidArgumentException('copertina: ' . $f . ' obbligatorio (licenza verificabile)');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'tps-cover-');
        if ($tmp === false || file_put_contents($tmp, $bin) === false) throw new RuntimeException('copertina: file temporaneo');
        try {
            $media = new TpsContentMedia($this->store, $this->mediaDir());
            // Bozza inviata di nuovo con lo stesso id: il file nuovo prende un id libero, il vecchio non si sovrascrive.
            $id = strtolower(trim((string)($cover['id'] ?? ''))) ?: TpsContentMedia::idFromName((string)($cover['filename'] ?? 'copertina.webp'));
            if (in_array($id, array_column($this->store->listMedia(), 'id'), true)) $id = substr($id, 0, 70) . '-' . bin2hex(random_bytes(3));
            $out = $media->store($tmp, (string)($cover['filename'] ?? 'copertina.webp'), strlen($bin),
                ['id' => $id, 'alt' => (string)$cover['alt'],
                 'author' => (string)$cover['author'], 'license' => (string)$cover['license']], 'claude', false);
            return [(string)$out['id'], (string)$out['src']];
        } finally { @unlink($tmp); }
    }

    /**
     * Indirizzo pubblico in italiano: articoli in /blog/<slug>/ su tutti i siti TPS (docs/tps/RUOLI-E-REGOLE.md),
     * pagine libere in /<slug>/, gli altri tipi nella sezione con il loro nome (/ricette/<slug>/, /calabria/<slug>/…).
     */
    public static function defaultPublicPath(string $type, string $slug): string
    {
        return $type === 'pages' ? '/' . $slug . '/' : '/' . ($type === 'blog' ? self::BLOG_DIR : $type) . '/' . $slug . '/';
    }

    // ------------------------------------------------------------ lettura decisioni

    private function decisionRow(array $r): array
    {
        return ['id' => (int)$r['id'], 'content_id' => (int)$r['content_id'], 'type' => $r['type'], 'slug' => $r['slug'],
            'revision' => (int)$r['revision'], 'status' => $r['status'],
            'score' => $r['score'] === null ? null : (int)$r['score'], 'social_text' => $r['social_text'],
            'cover_media_id' => $r['cover_media_id'], 'cover_url' => $r['cover_url'], 'public_path' => $r['public_path'],
            'note' => $r['note'], 'decided_by' => $r['decided_by'], 'created_at' => $r['created_at'],
            'updated_at' => $r['updated_at'], 'decided_at' => $r['decided_at'],
            'distribution_ack_at' => $r['distribution_ack_at'],
            'distribution' => $r['distribution_json'] ? json_decode((string)$r['distribution_json'], true) : null];
    }

    public function decision(int $id): ?array
    {
        $q = $this->db->prepare('SELECT * FROM ' . $this->t() . ' WHERE id=?');
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r ? $this->decisionRow($r) : null;
    }

    private function decisionFor(int $contentId, int $revision): array
    {
        $q = $this->db->prepare('SELECT * FROM ' . $this->t() . ' WHERE content_id=? AND revision=?');
        $q->execute([$contentId, $revision]);
        return $this->decisionRow($q->fetch(PDO::FETCH_ASSOC));
    }

    /** Bozze in attesa (pending) con i dati del contenuto, per l'elenco nel pannello. */
    public function pending(): array
    {
        $rows = $this->db->query('SELECT * FROM ' . $this->t() . " WHERE status='pending' ORDER BY created_at DESC, id DESC")
            ->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $d = $this->decisionRow($r);
            $item = $this->store->get($d['type'], $d['slug']);
            if ($item === null || $item['status'] !== 'draft') continue;
            $d['title'] = (string)($item['data']['title'] ?? $d['slug']);
            $d['description'] = (string)($item['data']['description'] ?? '');
            $out[] = $d;
        }
        return $out;
    }

    /** Esiti per Muse: filtro status e/o solo approvazioni non ancora distribuite. */
    public function decisions(?string $status = null, bool $undistributedOnly = false): array
    {
        $sql = 'SELECT * FROM ' . $this->t() . ' WHERE 1=1';
        $args = [];
        if ($status !== null && in_array($status, self::STATUSES, true)) { $sql .= ' AND status=?'; $args[] = $status; }
        if ($undistributedOnly) $sql .= " AND status='approved' AND distribution_ack_at IS NULL";
        $sql .= ' ORDER BY id DESC LIMIT 100';
        $q = $this->db->prepare($sql);
        $q->execute($args);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = $this->decisionRow($r);
            $item = $this->store->get($d['type'], $d['slug']);
            $d['title'] = (string)($item['data']['title'] ?? $d['slug']);
            $out[] = $d;
        }
        return $out;
    }

    // ------------------------------------------------------------ decisioni del titolare

    /**
     * Approva: pubblica subito (status published + ripubblicazione live) e notifica Muse
     * con tutto il necessario per la distribuzione social immediata.
     */
    public function approve(int $id, string $username, string $baseUrl): array
    {
        $d = $this->decision($id) ?? throw new DomainException('bozza inesistente');
        if ($d['status'] !== 'pending') throw new DomainException('bozza gia decisa');
        $item = $this->store->get($d['type'], $d['slug']) ?? throw new DomainException('contenuto inesistente');
        if ($item['status'] !== 'draft' || (int)$item['revision'] !== $d['revision']) {
            throw new DomainException('la bozza e cambiata dopo il deposito: ricarica la pagina');
        }
        $data = $item['data'];
        if (array_key_exists('draft', $data)) $data['draft'] = false;
        $this->store->save($d['type'], $d['slug'], $data, (string)$item['body'], $username, 'published', null, 'approve');
        TpsImageVariants::configure($this->privateDir); // varianti delle foto nelle pagine scritte dal Core
        $pages = function_exists('contentPagesOrNull') ? contentPagesOrNull($this->store) : null;
        if ($pages !== null && $pages->handles($d['type'])) {
            try { $pages->publish($d['type'], $d['slug']); }
            catch (Throwable $e) { error_log('TPS bozze publish: ' . $e->getMessage()); contentRequestPublish($this->privateDir, $username, true); }
        } else {
            contentRequestPublish($this->privateDir, $username, true);
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->db->prepare('UPDATE ' . $this->t() . ' SET status=?,decided_by=?,decided_at=?,updated_at=? WHERE id=?')
            ->execute(['approved', $username, $now, $now, $id]);
        $d = $this->decision($id);
        $publicUrl = rtrim($baseUrl, '/') . (string)$d['public_path'];
        $coverUrl = $d['cover_url'] ? rtrim($baseUrl, '/') . $d['cover_url'] : '';
        $settings = self::loadSettings($this->privateDir);
        // Social: li fa Muse tramite l'iscrizione alla newsletter (decisione titolare 30/12/2026).
        // L'email diretta di distribuzione parte solo se l'interruttore muse_social_notify è attivo.
        $notified = $settings['muse_social_notify'] && $this->notify($settings['muse_email'],
            'Bozza approvata e pubblicata: ' . (string)($item['data']['title'] ?? $d['slug']),
            "La bozza e' approvata e pubblicata sul web. Distribuisci subito sui social (Facebook, Instagram, newsletter) senza altri passaggi manuali.\n\n"
            . 'Titolo: ' . (string)($item['data']['title'] ?? '') . "\n"
            . 'Tipo: ' . $d['type'] . "\nSlug: " . $d['slug'] . "\n"
            . 'URL pubblico: ' . $publicUrl . "\n"
            . ($coverUrl !== '' ? 'Copertina: ' . $coverUrl . "\n" : '')
            . ($d['social_text'] ? 'Testo social: ' . $d['social_text'] . "\n" : '')
            . 'Approvata da: ' . $username . ' il ' . $now . " UTC\n"
            . 'Decision ID: ' . $id . " (ack distribuzione via review-api route=ack)\n");
        return ['decision' => $d, 'public_url' => $publicUrl, 'notified' => $notified];
    }

    /** Richiedi modifiche: nota obbligatoria salvata sulla bozza + email a Muse. La bozza resta draft. */
    public function requestChanges(int $id, string $username, string $note): array
    {
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 4000) throw new InvalidArgumentException('nota obbligatoria (max 4000 caratteri)');
        $d = $this->decision($id) ?? throw new DomainException('bozza inesistente');
        if ($d['status'] !== 'pending') throw new DomainException('bozza gia decisa');
        $now = gmdate('Y-m-d H:i:s');
        $this->db->prepare('UPDATE ' . $this->t() . ' SET status=?,note=?,decided_by=?,decided_at=?,updated_at=? WHERE id=?')
            ->execute(['changes_requested', $note, $username, $now, $now, $id]);
        $item = $this->store->get($d['type'], $d['slug']);
        $settings = self::loadSettings($this->privateDir);
        $notified = $this->notify($settings['muse_email'],
            'Modifiche richieste: ' . (string)($item['data']['title'] ?? $d['slug']),
            "Antonio ha richiesto modifiche alla bozza (resta non pubblicata).\n\n"
            . 'Titolo: ' . (string)($item['data']['title'] ?? '') . "\nTipo: " . $d['type'] . "\nSlug: " . $d['slug'] . "\n"
            . 'Decision ID: ' . $id . "\n\nNota di Antonio:\n" . $note . "\n");
        return ['decision' => $this->decision($id), 'notified' => $notified];
    }

    /** Ack distribuzione social: idempotente, registra i link dei post. */
    public function ackDistribution(int $id, array $links): array
    {
        $d = $this->decision($id) ?? throw new DomainException('decisione inesistente');
        if ($d['status'] !== 'approved') throw new DomainException('solo le approvazioni si confermano distribuite');
        if ($d['distribution_ack_at'] !== null) return $d; // idempotente: niente duplicati
        $clean = [];
        foreach (['facebook_url', 'instagram_url', 'newsletter'] as $k) {
            $v = $links[$k] ?? null;
            if (is_string($v) && trim($v) !== '' && strlen($v) <= 500) $clean[$k] = trim($v);
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->db->prepare('UPDATE ' . $this->t() . ' SET distribution_ack_at=?,distribution_json=?,updated_at=? WHERE id=? AND distribution_ack_at IS NULL')
            ->execute([$now, json_encode($clean, JSON_UNESCAPED_SLASHES), $now, $id]);
        return $this->decision($id);
    }
}
