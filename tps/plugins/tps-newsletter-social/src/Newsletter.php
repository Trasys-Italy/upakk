<?php
declare(strict_types=1);
/**
 * TPS Newsletter e Social — newsletter con doppio consenso (double opt-in), senza servizi esterni.
 * Logica comune a tutti i progetti TPS. La configurazione del progetto (mittente, testi, pagine, versione del consenso,
 * cartella dei dati) la passa l'adattatore del Template (per uPakk: public/api/newsletter.php).
 *
 * Dati: SQLite in una cartella privata fuori dal webroot (tabelle subscribers, attempts, sends). L'IP non si salva mai
 * in chiaro: solo un'impronta con sale locale, usata per il limite di tentativi e come prova del consenso.
 * Spostato da public/api/newsletter.php il 03/12/2026: stesso schema, stessi stati, stessi link.
 */

final class TpsNewsletter
{
    public const SCHEMA = [
        'CREATE TABLE IF NOT EXISTS subscribers (
    id INTEGER PRIMARY KEY, email TEXT UNIQUE NOT NULL, lang TEXT NOT NULL DEFAULT \'it\', status TEXT NOT NULL,
    token TEXT UNIQUE NOT NULL, source TEXT, consent_version TEXT, consent_at TEXT, consent_ip_hash TEXT,
    confirmed_at TEXT, unsubscribed_at TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)',
        'CREATE TABLE IF NOT EXISTS attempts (ip_hash TEXT NOT NULL, at INTEGER NOT NULL)',
        'CREATE TABLE IF NOT EXISTS sends (id INTEGER PRIMARY KEY, subject TEXT, recipients INTEGER, test INTEGER, at TEXT)',
        // 0.2.0 — email del pannello e invii automatici: campagne, consegne (una per iscritto), contenuti già visti, stato.
        'CREATE TABLE IF NOT EXISTS campaigns (id INTEGER PRIMARY KEY, public_id TEXT UNIQUE NOT NULL, kind TEXT NOT NULL, ref TEXT UNIQUE,
    status TEXT NOT NULL, subject_json TEXT NOT NULL, body_json TEXT NOT NULL, source_json TEXT, send_after TEXT, note TEXT,
    created_by TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, started_at TEXT, sent_at TEXT, recipients INTEGER NOT NULL DEFAULT 0, failed INTEGER NOT NULL DEFAULT 0)',
        'CREATE TABLE IF NOT EXISTS deliveries (campaign_id INTEGER NOT NULL, subscriber_id INTEGER NOT NULL, status TEXT NOT NULL, at TEXT NOT NULL, PRIMARY KEY (campaign_id, subscriber_id))',
        'CREATE TABLE IF NOT EXISTS known_pages (path TEXT PRIMARY KEY, first_seen TEXT NOT NULL, campaign_id INTEGER)',
        'CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT)',
        // 0.3.0 — email di servizio già spedite a un indirizzo (reinvio della conferma, link di cancellazione): servono solo ai limiti contro l'abuso.
        'CREATE TABLE IF NOT EXISTS service_mails (subscriber_id INTEGER NOT NULL, kind TEXT NOT NULL, at INTEGER NOT NULL)',
    ];

    /** Stati di una campagna: bozza, programmata (parte dopo send_after), in invio, inviata, fermata. */
    public const STATUSES = ['draft' => 'Bozza', 'scheduled' => 'Programmata', 'sending' => 'In invio', 'sent' => 'Inviata', 'stopped' => 'Fermata'];

    /** Reinvio della conferma dal pannello: al massimo 3 per ogni richiesta di iscrizione, uno ogni 24 ore. */
    public const RESEND_MAX = 3;
    public const RESEND_EVERY = 86400;
    /** Email con il link di cancellazione chieste dal sito: al massimo 3 al giorno per indirizzo. */
    public const UNSUB_MAIL_MAX = 3;

    /** @var array<string,mixed> */ public readonly array $cfg;
    private ?PDO $pdo = null;
    /** @var callable */ private $mailer;
    /** @var callable */ private $clock;

    /**
     * @param array<string,mixed> $cfg dir, base, from, from_name, consent_version, langs, pages, texts[lang], batch?,
     *        endpoint?, max_attempts?, confirm_days?, pending_days? (giorni prima di eliminare un'iscrizione mai confermata), brand?, accent?, logo? (URL https di un PNG), logo_width?
     * @param callable|null $mailer fn(string $to, string $subject, string $html, string $text, ?string $unsubUrl): bool
     */
    public function __construct(array $cfg, ?callable $mailer = null, ?callable $clock = null)
    {
        foreach (['dir', 'base', 'from', 'consent_version', 'langs', 'pages', 'texts'] as $k) {
            if (empty($cfg[$k])) throw new InvalidArgumentException('newsletter: configurazione mancante ' . $k);
        }
        if (!str_starts_with((string)$cfg['base'], 'https://') && !str_starts_with((string)$cfg['base'], 'http://localhost')) throw new InvalidArgumentException('newsletter: base deve essere https');
        $this->cfg = $cfg + ['from_name' => 'Newsletter', 'batch' => 40, 'per_run' => 100, 'endpoint' => '/api/newsletter.php', 'max_attempts' => 5, 'confirm_days' => 7, 'pending_days' => 30, 'brand' => (string)($cfg['from_name'] ?? 'Newsletter'), 'accent' => '#b3261e', 'env' => '', 'ui' => []];
        $this->mailer = $mailer ?? [$this, 'phpMail'];
        $this->clock = $clock ?? 'time';
    }

    // ------------------------------------------------------------ infrastruttura

    public function db(): PDO
    {
        if ($this->pdo) return $this->pdo;
        if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) throw new RuntimeException('sqlite non disponibile');
        $dir = (string)$this->cfg['dir'];
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) throw new RuntimeException('cartella privata');
        $pdo = new PDO('sqlite:' . $dir . '/newsletter.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA journal_mode=WAL');
        foreach (self::SCHEMA as $sql) $pdo->exec($sql);
        return $this->pdo = $pdo;
    }

    private function time(): int { return (int)($this->clock)(); }
    public function now(): string { return gmdate('Y-m-d\TH:i:s\Z', $this->time()); }

    public function ipHash(string $ip): string
    {
        $saltFile = $this->cfg['dir'] . '/newsletter.salt';
        if (!is_file($saltFile)) { @file_put_contents($saltFile, bin2hex(random_bytes(16))); @chmod($saltFile, 0600); }
        return hash('sha256', (string)@file_get_contents($saltFile) . '|' . $ip);
    }

    /** Chiave per invio e statistiche (file 0600 nella cartella privata, scritto dal workflow di pubblicazione). */
    public function authorized(mixed $given): bool
    {
        $f = $this->cfg['dir'] . '/newsletter.key';
        $key = is_file($f) ? trim((string)file_get_contents($f)) : '';
        return strlen($key) >= 32 && is_string($given) && hash_equals($key, $given);
    }

    public function lang(mixed $l): string
    {
        return is_string($l) && in_array($l, $this->cfg['langs'], true) ? $l : (string)$this->cfg['langs'][0];
    }

    /** @return array<string,string> */
    public function text(string $lang): array
    {
        return $this->cfg['texts'][$lang] ?? $this->cfg['texts'][$this->cfg['langs'][0]];
    }

    public function pageUrl(string $lang, string $state): string
    {
        $pages = $this->cfg['pages'];
        return $this->cfg['base'] . ($pages[$lang] ?? reset($pages)) . ($state !== '' ? '?stato=' . rawurlencode($state) : '');
    }

    public function endpointUrl(string $action, string $token): string
    {
        return $this->cfg['base'] . $this->cfg['endpoint'] . '?action=' . $action . '&t=' . $token;
    }

    // ------------------------------------------------------------ iscrizione e consenso

    /**
     * Iscrizione: salva "pending" e invia l'email di conferma. Stati: inviata, email, consenso, troppe, errore.
     * Il controllo antispam (Turnstile) lo fa il chiamante prima di questo metodo.
     * @return array{0:int,1:string} codice HTTP, stato
     */
    public function subscribe(array $post, string $ip): array
    {
        $pdo = $this->db();
        if (!empty($post['website'])) return [200, 'inviata']; // trappola: i robot ricevono la stessa risposta
        $email = strtolower(trim((string)($post['email'] ?? '')));
        $lang = $this->lang($post['lang'] ?? '');
        $source = substr((string)preg_replace('/[^a-z0-9:_-]/i', '', (string)($post['source'] ?? 'sito')), 0, 60);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) return [422, 'email'];
        if (($post['consent'] ?? '') !== '1') return [422, 'consenso'];
        $ipHash = $this->ipHash($ip);
        if (!$this->attempt($ipHash)) return [429, 'troppe'];

        $row = $pdo->prepare('SELECT * FROM subscribers WHERE email = ?'); $row->execute([$email]); $s = $row->fetch();
        if ($s && $s['status'] === 'confirmed') return [200, 'inviata']; // nessuna rivelazione di chi è già iscritto
        $token = bin2hex(random_bytes(24));
        $now = $this->now();
        $cv = (string)$this->cfg['consent_version'];
        if ($s) {
            $pdo->prepare('UPDATE subscribers SET lang=?, status=\'pending\', token=?, source=?, consent_version=?, consent_at=?, consent_ip_hash=?, unsubscribed_at=NULL, updated_at=? WHERE id=?')
                ->execute([$lang, $token, $source, $cv, $now, $ipHash, $now, $s['id']]);
        } else {
            $pdo->prepare('INSERT INTO subscribers (email, lang, status, token, source, consent_version, consent_at, consent_ip_hash, created_at, updated_at) VALUES (?, ?, \'pending\', ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$email, $lang, $token, $source, $cv, $now, $ipHash, $now, $now]);
        }
        return $this->mailConfirm($email, $lang, $token) ? [200, 'inviata'] : [500, 'errore'];
    }

    /** Un tentativo per impronta, al massimo max_attempts l'ora. false = limite raggiunto. */
    private function attempt(string $hash): bool
    {
        $pdo = $this->db();
        $pdo->prepare('DELETE FROM attempts WHERE at < ?')->execute([$this->time() - 3600]);
        $n = $pdo->prepare('SELECT COUNT(*) FROM attempts WHERE ip_hash = ?'); $n->execute([$hash]);
        if ((int)$n->fetchColumn() >= (int)$this->cfg['max_attempts']) return false;
        $pdo->prepare('INSERT INTO attempts (ip_hash, at) VALUES (?, ?)')->execute([$hash, $this->time()]);
        return true;
    }

    private function mailConfirm(string $email, string $lang, string $token): bool
    {
        $t = $this->text($lang);
        return $this->mailAction($email, $lang, $t, $this->endpointUrl('confirm', $token));
    }

    /** Email di servizio con un solo pulsante. $t: subject, hello, body, button, ignore, footer. */
    private function mailAction(string $email, string $lang, array $t, string $url): bool
    {
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $inner = '<p>' . $h($t['hello']) . '</p><p>' . $h($t['body']) . '</p>'
            . '<p style="margin:24px 0"><a href="' . $h($url) . '" style="background:' . $h((string)$this->cfg['accent']) . ';color:#fff;text-decoration:none;padding:12px 20px;border-radius:8px;font-weight:bold;display:inline-block">' . $h($t['button']) . '</a></p>'
            . '<p style="font-size:13px;color:#6b625a">' . $h($t['ignore']) . '</p>';
        return (bool)($this->mailer)($email, $t['subject'], $this->layout($lang, $inner, $h($t['footer'])), $t['hello'] . "\n\n" . $t['body'] . "\n\n" . $url . "\n\n" . $t['ignore'] . "\n\n" . $t['footer'], null);
    }

    private function serviceMails(int $id, string $kind, int $since): array
    {
        $q = $this->db()->prepare('SELECT at FROM service_mails WHERE subscriber_id=? AND kind=? AND at>=? ORDER BY at DESC');
        $q->execute([$id, $kind, $since]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Si può reinviare la conferma a questo iscritto? '' = sì, altrimenti il motivo da mostrare nel pannello.
     * Conta solo i reinvii della richiesta in corso: una nuova iscrizione dal sito riparte da zero.
     */
    public function resendBlock(array $s): string
    {
        if ($s['status'] !== 'pending') return 'non in attesa di conferma';
        $sent = $this->serviceMails((int)$s['id'], 'confirm', (int)strtotime((string)($s['consent_at'] ?: $s['created_at'])));
        if (count($sent) >= self::RESEND_MAX) return 'già reinviata ' . self::RESEND_MAX . ' volte';
        if ($sent && $sent[0] > $this->time() - self::RESEND_EVERY) return 'già reinviata nelle ultime 24 ore';
        return '';
    }

    /**
     * Reinvio dal pannello dell'email di conferma a chi è in attesa. Il consenso registrato non cambia; il link vale di
     * nuovo confirm_days giorni. @return string '' se spedita, altrimenti il motivo
     */
    public function resendConfirm(int $id): string
    {
        $s = $this->subscriber($id);
        if (!$s) return 'iscritto non trovato';
        if (($why = $this->resendBlock($s)) !== '') return $why;
        $pdo = $this->db();
        $pdo->prepare('INSERT INTO service_mails (subscriber_id, kind, at) VALUES (?, \'confirm\', ?)')->execute([$id, $this->time()]);
        $row = (int)$pdo->lastInsertId();
        if (!$this->mailConfirm((string)$s['email'], (string)$s['lang'], (string)$s['token'])) {
            $pdo->prepare('DELETE FROM service_mails WHERE rowid=?')->execute([$row]); // non spedita: non conta nel limite
            return 'il server di posta ha rifiutato l\'invio';
        }
        $pdo->prepare('UPDATE subscribers SET updated_at=? WHERE id=? AND status=\'pending\'')->execute([$this->now(), $id]);
        return '';
    }

    /**
     * Cancellazione chiesta dal sito con il solo indirizzo. La risposta è la stessa che l'indirizzo sia iscritto o no:
     * ricerca e invio dell'email stanno nella funzione restituita, da eseguire dopo la risposta (nemmeno il tempo la rivela).
     * Stati: cancellazione, email, troppe. L'antispam lo controlla il chiamante.
     * @return array{0:int,1:string,2:?callable}
     */
    public function requestUnsubscribe(array $post, string $ip): array
    {
        $this->db();
        if (!empty($post['website'])) return [200, 'cancellazione', null];
        $email = strtolower(trim((string)($post['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) return [422, 'email', null];
        // Conteggio separato dalle iscrizioni: chi ha provato più volte a iscriversi deve comunque potersi cancellare.
        if (!$this->attempt(hash('sha256', 'unsub|' . $this->ipHash($ip)))) return [429, 'troppe', null];
        return [200, 'cancellazione', function () use ($email): void {
            $pdo = $this->db();
            $q = $pdo->prepare('SELECT * FROM subscribers WHERE email=? AND status<>\'unsubscribed\''); $q->execute([$email]);
            if (!$s = $q->fetch()) return;
            $pdo->prepare('DELETE FROM service_mails WHERE kind=\'unsub\' AND at<?')->execute([$this->time() - 86400]);
            if (count($this->serviceMails((int)$s['id'], 'unsub', $this->time() - 86400)) >= self::UNSUB_MAIL_MAX) return;
            $pdo->prepare('INSERT INTO service_mails (subscriber_id, kind, at) VALUES (?, \'unsub\', ?)')->execute([$s['id'], $this->time()]);
            $lang = (string)$s['lang'];
            if (!$this->mailAction($email, $lang, $this->unsubText($lang), $this->endpointUrl('unsubscribe', (string)$s['token']))) error_log('newsletter: email di cancellazione non spedita');
        }];
    }

    /** Testi dell'email di cancellazione; il Template può cambiarli con texts[lingua]['unsub_mail']. */
    private function unsubText(string $lang): array
    {
        $b = (string)$this->cfg['brand'];
        $d = [
            'it' => ['subject' => "Conferma la cancellazione dalla newsletter di $b", 'hello' => 'Ciao,', 'body' => "abbiamo ricevuto la richiesta di cancellare questo indirizzo dalla newsletter di $b. Per completare la cancellazione conferma qui:", 'button' => 'Confermo la cancellazione', 'ignore' => 'Se non sei stato tu, ignora questa email: la tua iscrizione resta com\'è.'],
            'en' => ['subject' => "Confirm you want to unsubscribe from the $b newsletter", 'hello' => 'Hi,', 'body' => "we received a request to remove this address from the $b newsletter. To complete it, please confirm here:", 'button' => 'Confirm and unsubscribe', 'ignore' => 'If this wasn\'t you, just ignore this email: your subscription stays as it is.'],
            'pl' => ['subject' => "Potwierdź wypisanie z newslettera $b", 'hello' => 'Cześć,', 'body' => "otrzymaliśmy prośbę o usunięcie tego adresu z newslettera $b. Aby dokończyć, potwierdź tutaj:", 'button' => 'Potwierdzam wypisanie', 'ignore' => 'Jeśli to nie Ty, zignoruj tę wiadomość: Twój zapis pozostaje bez zmian.'],
        ];
        $t = $this->text($lang);
        return (array)($t['unsub_mail'] ?? []) + ($d[$lang] ?? $d[$this->cfg['langs'][0]] ?? $d['en']) + ['footer' => $t['footer']];
    }

    /** @return array{0:string,1:string} lingua, stato (confermata|scaduto) */
    public function confirm(string $token): array
    {
        $pdo = $this->db();
        $q = $pdo->prepare('SELECT * FROM subscribers WHERE token = ?'); $q->execute([$token]); $s = $q->fetch();
        if (!$s || $token === '') return [(string)$this->cfg['langs'][0], 'scaduto'];
        if ($s['status'] === 'unsubscribed') return [$s['lang'], 'scaduto']; // il vecchio link di conferma non annulla una cancellazione
        if ($s['status'] === 'pending' && strtotime($s['updated_at']) < $this->time() - (int)$this->cfg['confirm_days'] * 86400) return [$s['lang'], 'scaduto'];
        if ($s['status'] !== 'confirmed') $pdo->prepare('UPDATE subscribers SET status=\'confirmed\', confirmed_at=?, updated_at=? WHERE id=?')->execute([$this->now(), $this->now(), $s['id']]);
        return [$s['lang'], 'confermata'];
    }

    /** Cancellazione con il token dei link (anche one-click RFC 8058). @return string lingua dell'iscritto */
    public function unsubscribe(string $token): string
    {
        $pdo = $this->db();
        $q = $pdo->prepare('SELECT * FROM subscribers WHERE token = ?'); $q->execute([$token]); $s = $q->fetch();
        if ($s && $token !== '' && $s['status'] !== 'unsubscribed') $pdo->prepare('UPDATE subscribers SET status=\'unsubscribed\', unsubscribed_at=?, updated_at=? WHERE id=?')->execute([$this->now(), $this->now(), $s['id']]);
        return $s['lang'] ?? (string)$this->cfg['langs'][0];
    }

    /** Cancellazione dal pannello su richiesta dell'interessato. @return bool true se l'indirizzo era presente */
    public function unsubscribeEmail(string $email): bool
    {
        $email = strtolower(trim($email));
        $q = $this->db()->prepare('UPDATE subscribers SET status=\'unsubscribed\', unsubscribed_at=?, updated_at=? WHERE email=? AND status<>\'unsubscribed\'');
        $q->execute([$this->now(), $this->now(), $email]);
        return $q->rowCount() === 1;
    }

    /** @return array<string,mixed>|null */
    public function subscriber(int $id): ?array
    {
        $q = $this->db()->prepare('SELECT * FROM subscribers WHERE id=?'); $q->execute([$id]);
        return $q->fetch() ?: null;
    }

    /**
     * Elimina gli indirizzi in attesa da oltre pending_days giorni (dall'iscrizione o dall'ultimo reinvio). Solo chi non ha
     * mai confermato: confermati, cancellati (prova della revoca) e chi era già stato iscritto non si toccano.
     * @return int indirizzi eliminati
     */
    public function purgePending(): int
    {
        $pdo = $this->db();
        $limit = gmdate('Y-m-d\TH:i:s\Z', $this->time() - max(1, (int)$this->cfg['pending_days']) * 86400);
        $q = $pdo->prepare('DELETE FROM subscribers WHERE status=\'pending\' AND confirmed_at IS NULL AND updated_at<?');
        $q->execute([$limit]);
        $n = $q->rowCount();
        // SQLite può riusare l'id di una riga eliminata: i limiti di invio non devono passare a un altro indirizzo.
        if ($n > 0) $pdo->exec('DELETE FROM service_mails WHERE subscriber_id NOT IN (SELECT id FROM subscribers)');
        return $n;
    }

    // ------------------------------------------------------------ statistiche e invio

    /** @return array<string,mixed> */
    public function stats(): array
    {
        $pdo = $this->db();
        return [
            'counts' => $pdo->query('SELECT status, COUNT(*) n FROM subscribers GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR),
            'confirmed_by_lang' => $pdo->query('SELECT lang, COUNT(*) n FROM subscribers WHERE status=\'confirmed\' GROUP BY lang')->fetchAll(PDO::FETCH_KEY_PAIR),
            'last_send' => $pdo->query('SELECT subject, recipients, at FROM sends WHERE test=0 ORDER BY id DESC LIMIT 1')->fetch() ?: null,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function sends(int $limit = 20): array
    {
        return $this->db()->query('SELECT subject, recipients, test, at FROM sends ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)))->fetchAll();
    }

    /**
     * Invio a blocchi agli iscritti confermati. $in: {subject:{lang}, html:{lang}, text?:{lang}, offset?, test?, test_to?, test_lang?}
     * @return array{code:int,body:array<string,mixed>}
     */
    public function send(array $in): array
    {
        $first = (string)$this->cfg['langs'][0];
        if (empty($in['subject'][$first]) || empty($in['html'][$first])) return ['code' => 422, 'body' => ['error' => "servono subject.$first e html.$first"]];
        $pdo = $this->db();
        $offset = max(0, (int)($in['offset'] ?? 0));
        $batch = (int)$this->cfg['batch'];
        $test = !empty($in['test']);
        $list = $test
            ? [['email' => (string)($in['test_to'] ?? $this->cfg['from']), 'lang' => (string)($in['test_lang'] ?? $first), 'token' => 'test']]
            : $pdo->query('SELECT email, lang, token FROM subscribers WHERE status=\'confirmed\' ORDER BY id LIMIT ' . $batch . ' OFFSET ' . $offset)->fetchAll();
        $sent = 0; $failed = 0;
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        // UTM automatici sui link al sito: ogni invio è una campagna riconoscibile in Analytics (TPS SEO Manager)
        $campaign = self::campaignSlug((string)($in['campaign'] ?? ''), (string)$in['subject'][$first], substr($this->now(), 0, 10));
        foreach ($list as $r) {
            $l = isset($in['subject'][$r['lang']], $in['html'][$r['lang']]) ? $r['lang'] : $first;
            $t = $this->text($l);
            $unsub = $this->endpointUrl('unsubscribe', $r['token']);
            $footer = $h($t['footer']) . '<br><a href="' . $h($unsub) . '" style="color:#6b625a">' . $h($t['unsub']) . '</a>';
            $text = ($in['text'][$l] ?? strip_tags((string)$in['html'][$l])) . "\n\n" . $t['footer'] . "\n" . $t['unsub'] . ': ' . $unsub;
            $body = self::withUtm((string)$in['html'][$l], (string)parse_url((string)$this->cfg['base'], PHP_URL_HOST), $campaign);
            ($this->mailer)($r['email'], (string)$in['subject'][$l], $this->layout($l, $body, $footer), $text, $unsub) ? $sent++ : $failed++;
        }
        $total = (int)$pdo->query('SELECT COUNT(*) FROM subscribers WHERE status=\'confirmed\'')->fetchColumn();
        $next = $test ? null : ($offset + count($list) < $total ? $offset + count($list) : null);
        if ($test || $next === null) $pdo->prepare('INSERT INTO sends (subject, recipients, test, at) VALUES (?, ?, ?, ?)')->execute([(string)$in['subject'][$first], $test ? $sent : $total, $test ? 1 : 0, $this->now()]);
        return ['code' => 200, 'body' => ['sent' => $sent, 'failed' => $failed, 'total' => $total, 'next_offset' => $next]];
    }

    // ------------------------------------------------------------ stato, iscritti

    public function meta(string $k): ?string
    {
        $q = $this->db()->prepare('SELECT v FROM meta WHERE k=?'); $q->execute([$k]);
        $v = $q->fetchColumn();
        return $v === false ? null : (string)$v;
    }
    public function setMeta(string $k, string $v): void
    {
        $this->db()->prepare('INSERT INTO meta (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k, $v]);
    }

    /**
     * Elenco iscritti per il pannello. $f: q (parte dell'email), status, lang, page (da 1). 50 per pagina.
     * @return array{rows:list<array<string,mixed>>,total:int,page:int,pages:int}
     */
    public function subscribers(array $f = []): array
    {
        $where = []; $args = [];
        if (($f['q'] ?? '') !== '') { $where[] = "email LIKE ? ESCAPE '!'"; $args[] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower(trim((string)$f['q']))) . '%'; }
        if (isset(self::SUB_STATUS[$f['status'] ?? ''])) { $where[] = 'status=?'; $args[] = $f['status']; }
        if (($f['lang'] ?? '') !== '' && in_array($f['lang'], $this->cfg['langs'], true)) { $where[] = 'lang=?'; $args[] = $f['lang']; }
        $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $c = $this->db()->prepare('SELECT COUNT(*) FROM subscribers' . $w); $c->execute($args); $total = (int)$c->fetchColumn();
        $pages = max(1, (int)ceil($total / 50)); $page = min($pages, max(1, (int)($f['page'] ?? 1)));
        $q = $this->db()->prepare('SELECT id, email, lang, status, source, consent_version, consent_at, created_at, updated_at, confirmed_at, unsubscribed_at FROM subscribers' . $w . ' ORDER BY id DESC LIMIT 50 OFFSET ' . (($page - 1) * 50));
        $q->execute($args);
        return ['rows' => $q->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }
    public const SUB_STATUS = ['confirmed' => 'Confermato', 'pending' => 'In attesa di conferma', 'unsubscribed' => 'Cancellato'];

    // ------------------------------------------------------------ campagne (email del pannello e invii automatici)

    /**
     * Nuova campagna. $subject e $body per lingua (body = HTML interno, già sicuro); la prima lingua è obbligatoria.
     * $ref unico (es. "page:/ricette/x/"): una seconda campagna con lo stesso riferimento non viene creata (restituisce null).
     */
    public function createCampaign(string $kind, array $subject, array $body, string $status, ?string $sendAfter, string $by, ?string $ref = null, ?array $source = null, string $note = ''): ?int
    {
        $first = (string)$this->cfg['langs'][0];
        if (trim((string)($subject[$first] ?? '')) === '' || trim((string)($body[$first] ?? '')) === '') throw new InvalidArgumentException("servono oggetto e testo in $first");
        if (!isset(self::STATUSES[$status]) || in_array($status, ['sending', 'sent'], true)) throw new InvalidArgumentException('stato non valido');
        $now = $this->now();
        $q = $this->db()->prepare('INSERT OR IGNORE INTO campaigns (public_id, kind, ref, status, subject_json, body_json, source_json, send_after, note, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $q->execute([bin2hex(random_bytes(8)), $kind, $ref, $status, self::json($this->onlyLangs($subject)), self::json($this->onlyLangs($body)), $source === null ? null : self::json($source), $sendAfter, $note, $by, $now, $now]);
        return $q->rowCount() === 1 ? (int)$this->db()->lastInsertId() : null;
    }

    public function updateDraft(int $id, array $subject, array $body, array $source): void
    {
        $c = $this->campaign($id);
        if (!$c || !in_array($c['status'], ['draft', 'scheduled', 'stopped'], true)) throw new RuntimeException('si modificano solo email non ancora partite');
        $first = (string)$this->cfg['langs'][0];
        if (trim((string)($subject[$first] ?? '')) === '' || trim((string)($body[$first] ?? '')) === '') throw new InvalidArgumentException("servono oggetto e testo in $first");
        $this->db()->prepare('UPDATE campaigns SET subject_json=?, body_json=?, source_json=?, updated_at=? WHERE id=?')
            ->execute([self::json($this->onlyLangs($subject)), self::json($this->onlyLangs($body)), self::json($source), $this->now(), $id]);
    }

    /** Programma l'invio (adesso o a un'ora UTC "Y-m-d\TH:i:s\Z"). */
    public function schedule(int $id, ?string $when = null): void
    {
        $c = $this->campaign($id);
        if (!$c || !in_array($c['status'], ['draft', 'scheduled', 'stopped'], true)) throw new RuntimeException('email già inviata o in invio');
        $this->db()->prepare('UPDATE campaigns SET status=\'scheduled\', send_after=?, updated_at=? WHERE id=?')->execute([$when ?? $this->now(), $this->now(), $id]);
    }

    /** Ferma una campagna programmata o in invio (chi l'ha già ricevuta resta registrato). */
    public function stop(int $id, string $note = ''): void
    {
        $c = $this->campaign($id);
        if (!$c || !in_array($c['status'], ['scheduled', 'sending'], true)) throw new RuntimeException('si fermano solo email programmate o in invio');
        $this->db()->prepare('UPDATE campaigns SET status=\'stopped\', note=?, updated_at=? WHERE id=?')->execute([$note !== '' ? $note : (string)$c['note'], $this->now(), $id]);
    }

    public function deleteDraft(int $id): void
    {
        $q = $this->db()->prepare('DELETE FROM campaigns WHERE id=? AND status IN (\'draft\',\'stopped\') AND id NOT IN (SELECT campaign_id FROM deliveries)');
        $q->execute([$id]);
        if ($q->rowCount() !== 1) throw new RuntimeException('si eliminano solo bozze o email fermate mai consegnate a nessuno');
    }

    /** @return array<string,mixed>|null */
    public function campaign(int $id): ?array
    {
        $q = $this->db()->prepare('SELECT * FROM campaigns WHERE id=?'); $q->execute([$id]);
        $r = $q->fetch();
        return $r ? $this->decode($r) : null;
    }
    /** Campagna inviata, per l'archivio pubblico. */
    public function publicCampaign(string $publicId): ?array
    {
        if (!preg_match('/^[a-f0-9]{16}$/D', $publicId)) return null;
        $q = $this->db()->prepare('SELECT * FROM campaigns WHERE public_id=? AND status=\'sent\''); $q->execute([$publicId]);
        $r = $q->fetch();
        return $r ? $this->decode($r) : null;
    }
    /** @return list<array<string,mixed>> */
    public function campaigns(?string $status = null, int $limit = 100): array
    {
        $sql = 'SELECT * FROM campaigns' . ($status ? ' WHERE status=?' : '') . ' ORDER BY COALESCE(sent_at, send_after, created_at) DESC, id DESC LIMIT ' . max(1, min(500, $limit));
        $q = $this->db()->prepare($sql); $q->execute($status ? [$status] : []);
        return array_map(fn($r) => $this->decode($r), $q->fetchAll());
    }

    private function decode(array $r): array
    {
        foreach (['subject', 'body', 'source'] as $k) $r[$k] = json_decode((string)($r[$k . '_json'] ?? 'null'), true) ?: [];
        $r['id'] = (int)$r['id'];
        return $r;
    }
    private function onlyLangs(array $a): array
    {
        $out = [];
        foreach ($this->cfg['langs'] as $l) if (isset($a[$l]) && trim((string)$a[$l]) !== '') $out[$l] = (string)$a[$l];
        return $out;
    }
    private static function json(mixed $v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); }

    /** Lingua della campagna per un iscritto: la sua se l'email è tradotta, altrimenti la prima. */
    public function campaignLang(array $c, string $lang): string
    {
        return isset($c['subject'][$lang], $c['body'][$lang]) ? $lang : (string)$this->cfg['langs'][0];
    }

    public function readOnlineUrl(array $c, string $lang): string
    {
        return $this->cfg['base'] . $this->cfg['endpoint'] . '?action=leggi&n=' . $c['public_id'] . '&l=' . $lang;
    }
    public function archiveUrl(string $lang): string
    {
        return $this->cfg['base'] . $this->cfg['endpoint'] . '?action=archivio&l=' . $lang;
    }

    /**
     * Email completa per un destinatario: corpo + "leggi online" + piè di pagina con cancellazione.
     * Senza token (archivio pubblico e anteprima) il link di cancellazione non c'è.
     * @return array{subject:string,html:string,text:string,lang:string,unsub:?string}
     */
    public function renderCampaign(array $c, string $lang, ?string $token = null): array
    {
        $l = $this->campaignLang($c, $lang);
        $t = $this->text($l);
        $ui = $this->ui($l);
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $online = $this->readOnlineUrl($c, $l);
        $unsub = $token !== null ? $this->endpointUrl('unsubscribe', $token) : null;
        $top = $token !== null ? '<p style="font-size:12px;color:#6b625a;margin:0 0 12px;text-align:right"><a href="' . $h($online) . '" style="color:#6b625a">' . $h($ui['online']) . '</a></p>' : '';
        $footer = $h($t['footer']) . '<br><a href="' . $h($this->archiveUrl($l)) . '" style="color:#6b625a">' . $h($ui['archive']) . '</a>'
            . ($unsub ? ' · <a href="' . $h($unsub) . '" style="color:#6b625a">' . $h($t['unsub']) . '</a>' : '');
        $body = (string)$c['body'][$l];
        $text = trim(html_entity_decode(strip_tags((string)preg_replace(['~<a [^>]*href="([^"]+)"[^>]*>(.*?)</a>~s', '~</p>|<br\s*/?>|</h[1-4]>|</div>~'], ['$2 ($1)', "\n\n"], $body)), ENT_QUOTES, 'UTF-8'));
        $text = preg_replace("/\n{3,}/", "\n\n", $text) . "\n\n" . $ui['online'] . ': ' . $online . "\n" . $t['footer'] . ($unsub ? "\n" . $t['unsub'] . ': ' . $unsub : '');
        return ['subject' => (string)$c['subject'][$l], 'html' => $this->layout($l, $top . $body, $footer), 'text' => $text, 'lang' => $l, 'unsub' => $unsub];
    }

    /** Testi dell'interfaccia delle email (leggi online, archivio, leggi) con valori predefiniti. @return array<string,string> */
    public function ui(string $lang): array
    {
        $d = ['online' => 'Leggi online', 'archive' => 'Archivio newsletter', 'read' => 'Leggi', 'archive_title' => 'Archivio della newsletter', 'archive_empty' => 'Nessuna newsletter inviata finora.', 'back' => 'Torna al sito'];
        return (array)($this->cfg['ui'][$lang] ?? []) + (array)($this->cfg['ui'][$this->cfg['langs'][0]] ?? []) + $d;
    }

    /**
     * Invia la coda: le campagne programmate e scadute passano "in invio"; ogni iscritto confermato riceve ogni campagna
     * una sola volta (tabella deliveries). Al massimo $limit email per chiamata (limite orario dell'hosting).
     * @return array{sent:int,failed:int,done:list<int>}
     */
    public function processQueue(?int $limit = null): array
    {
        $pdo = $this->db();
        $limit ??= (int)$this->cfg['per_run'];
        $now = $this->now();
        $pdo->prepare('UPDATE campaigns SET status=\'sending\', started_at=?, updated_at=? WHERE status=\'scheduled\' AND send_after<=?')->execute([$now, $now, $now]);
        $sent = 0; $failed = 0; $done = [];
        foreach ($pdo->query('SELECT * FROM campaigns WHERE status=\'sending\' ORDER BY id')->fetchAll() as $row) {
            $c = $this->decode($row);
            $q = $pdo->prepare('SELECT id, email, lang, token FROM subscribers WHERE status=\'confirmed\' AND id NOT IN (SELECT subscriber_id FROM deliveries WHERE campaign_id=?) ORDER BY id LIMIT ' . max(0, $limit - $sent - $failed));
            $q->execute([$c['id']]);
            $list = $limit - $sent - $failed > 0 ? $q->fetchAll() : [];
            foreach ($list as $s) {
                $m = $this->renderCampaign($c, (string)$s['lang'], (string)$s['token']);
                $ok = ($this->mailer)((string)$s['email'], $m['subject'], $m['html'], $m['text'], $m['unsub']);
                $ok ? $sent++ : $failed++;
                $pdo->prepare('INSERT OR IGNORE INTO deliveries (campaign_id, subscriber_id, status, at) VALUES (?,?,?,?)')->execute([$c['id'], $s['id'], $ok ? 'sent' : 'failed', $this->now()]);
            }
            $left = $pdo->prepare('SELECT COUNT(*) FROM subscribers WHERE status=\'confirmed\' AND id NOT IN (SELECT subscriber_id FROM deliveries WHERE campaign_id=?)');
            $left->execute([$c['id']]);
            $n = $pdo->prepare('SELECT SUM(status=\'sent\'), SUM(status=\'failed\') FROM deliveries WHERE campaign_id=?'); $n->execute([$c['id']]);
            [$ok, $ko] = array_map('intval', $n->fetch(PDO::FETCH_NUM));
            if ((int)$left->fetchColumn() === 0) {
                $pdo->prepare('UPDATE campaigns SET status=\'sent\', sent_at=?, recipients=?, failed=?, updated_at=? WHERE id=?')->execute([$this->now(), $ok, $ko, $this->now(), $c['id']]);
                $pdo->prepare('INSERT INTO sends (subject, recipients, test, at) VALUES (?, ?, 0, ?)')->execute([(string)$c['subject'][$this->cfg['langs'][0]], $ok, $this->now()]);
                $done[] = $c['id'];
            } else {
                $pdo->prepare('UPDATE campaigns SET recipients=?, failed=?, updated_at=? WHERE id=?')->execute([$ok, $ko, $this->now(), $c['id']]);
            }
            if ($sent + $failed >= $limit) break;
        }
        return ['sent' => $sent, 'failed' => $failed, 'done' => $done];
    }

    /** Prova di una campagna a un indirizzo (di solito il mittente), in una lingua. Non entra nelle consegne. */
    public function testCampaign(int $id, string $lang, ?string $to = null): bool
    {
        $c = $this->campaign($id);
        if (!$c) throw new RuntimeException('email non trovata');
        $m = $this->renderCampaign($c, $lang, 'prova');
        $ok = ($this->mailer)($to ?? (string)$this->cfg['from'], '[PROVA] ' . $m['subject'], $m['html'], $m['text'], null);
        $this->db()->prepare('INSERT INTO sends (subject, recipients, test, at) VALUES (?, 1, 1, ?)')->execute(['[PROVA] ' . $m['subject'], $this->now()]);
        return $ok;
    }

    /**
     * Testo dell'editor → HTML sicuro per le email. Tutto viene escapato; poi: riga vuota = nuovo paragrafo,
     * "## " titolo, "- " elenco, **grassetto**, [testo](https://…) e indirizzi https://… diventano link.
     */
    public static function markdownLite(string $src, string $accent = '#b3261e'): string
    {
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $inline = static function (string $s) use ($h, $accent): string {
            $s = $h($s);
            $s = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $s);
            $s = preg_replace_callback('~\[([^\]]{1,200})\]\((https://[^\s)<>"]{1,500})\)~u', static fn($m) => '<a href="' . $m[2] . '" style="color:' . $accent . ';font-weight:bold">' . $m[1] . '</a>', $s);
            return preg_replace_callback('~(?<![">=])(https://[^\s<>"]{1,500})~u', static fn($m) => '<a href="' . $m[1] . '" style="color:' . $accent . '">' . $m[1] . '</a>', $s);
        };
        $out = '';
        foreach (preg_split("/\R{2,}/", trim(str_replace("\r", '', $src))) as $block) {
            $lines = array_values(array_filter(array_map('rtrim', explode("\n", $block)), static fn($l) => $l !== ''));
            if (!$lines) continue;
            if (str_starts_with($lines[0], '## ')) { $out .= '<h2 style="font-size:20px;margin:18px 0 8px">' . $inline(substr($lines[0], 3)) . '</h2>'; array_shift($lines); if (!$lines) continue; }
            if (count(array_filter($lines, static fn($l) => str_starts_with($l, '- '))) === count($lines)) {
                $out .= '<ul>' . implode('', array_map(static fn($l) => '<li>' . $inline(substr($l, 2)) . '</li>', $lines)) . '</ul>';
            } else {
                $out .= '<p>' . implode('<br>', array_map($inline, $lines)) . '</p>';
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ email

    /** Nome della campagna: quello dato, altrimenti data + oggetto (minuscolo, trattini). */
    public static function campaignSlug(string $given, string $subject, string $date): string
    {
        $base = $given !== '' ? $given : $date . '-' . $subject;
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower((string)iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $base))), '-');
        return substr($slug !== '' ? $slug : 'newsletter', 0, 60);
    }

    /** Aggiunge utm_source=newsletter, utm_medium=email, utm_campaign ai link verso il sito (non tocca quelli che hanno già utm_). */
    public static function withUtm(string $html, string $host, string $campaign): string
    {
        $bare = preg_replace('/^www\./', '', strtolower($host));
        if ($bare === '') return $html;
        return (string)preg_replace_callback('/href="(https?:\/\/(?:www\.)?' . preg_quote($bare, '/') . '(?:[\/?#][^"]*)?)"/i', static function (array $m) use ($campaign): string {
            $url = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            if (str_contains($url, 'utm_') || str_contains($url, '/backend') || str_contains($url, 'action=unsubscribe')) return $m[0];
            $frag = '';
            if (($p = strpos($url, '#')) !== false) { $frag = substr($url, $p); $url = substr($url, 0, $p); }
            $url .= (str_contains($url, '?') ? '&' : '?') . 'utm_source=newsletter&utm_medium=email&utm_campaign=' . rawurlencode($campaign);
            return 'href="' . htmlspecialchars($url . $frag, ENT_QUOTES, 'UTF-8') . '"';
        }, $html);
    }

    public function layout(string $lang, string $inner, string $footer): string
    {
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        return '<!doctype html><html lang="' . $h($lang) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            . '<body style="margin:0;background:#f5efe4;font-family:Arial,Helvetica,sans-serif;color:#1d1a17">'
            . '<div style="max-width:600px;margin:0 auto;padding:24px">'
            . $this->masthead($h)
            . '<div style="background:#fff;border-radius:12px;padding:24px;line-height:1.55">' . $inner . '</div>'
            . '<p style="font-size:12px;color:#6b625a;margin-top:16px">' . $footer . '</p></div></body></html>';
    }

    /**
     * Testata dell'email: logo (PNG con URL https assoluto, cfg "logo" + "logo_width") collegato al sito, oppure il nome
     * del marchio in testo se il logo non è configurato. Niente SVG: Gmail e Outlook non lo mostrano.
     */
    private function masthead(callable $h): string
    {
        $brand = (string)$this->cfg['brand'];
        $logo = (string)($this->cfg['logo'] ?? '');
        if ($logo !== '' && preg_match('~^https://[^\s"<>]+\.png$~i', $logo)) {
            $w = max(60, min(300, (int)($this->cfg['logo_width'] ?? 160)));
            return '<p style="margin:0 0 16px"><a href="' . $h((string)$this->cfg['base'] . '/') . '" style="text-decoration:none">'
                . '<img src="' . $h($logo) . '" alt="' . $h($brand) . '" width="' . $w . '" style="display:block;width:' . $w . 'px;max-width:100%;height:auto;border:0;font-size:22px;font-weight:bold;color:' . $h((string)$this->cfg['accent']) . '"></a></p>';
        }
        return '<p style="font-size:22px;font-weight:bold;color:' . $h((string)$this->cfg['accent']) . ';margin:0 0 16px">' . $h($brand) . '</p>';
    }

    private static function mime(string $s): string { return '=?UTF-8?B?' . base64_encode($s) . '?='; }

    /** Invio con mail() di PHP (nessun fornitore esterno). Intestazioni List-Unsubscribe per la cancellazione con un clic. */
    public function phpMail(string $to, string $subject, string $html, string $text, ?string $unsubUrl = null): bool
    {
        $from = (string)$this->cfg['from'];
        if (preg_match('/[\r\n]/', $to . $from . (string)$unsubUrl)) return false;
        $boundary = 'tps' . bin2hex(random_bytes(8));
        $headers = [
            'From: ' . self::mime((string)$this->cfg['from_name']) . ' <' . $from . '>',
            'Reply-To: ' . $from,
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];
        if ($unsubUrl) {
            $headers[] = 'List-Unsubscribe: <' . $unsubUrl . '>, <mailto:' . $from . '?subject=unsubscribe>';
            $headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
        }
        $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
            . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html))
            . "--$boundary--\r\n";
        return mail($to, self::mime($subject), $body, implode("\r\n", $headers), '-f' . $from);
    }
}
