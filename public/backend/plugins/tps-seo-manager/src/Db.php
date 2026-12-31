<?php
declare(strict_types=1);
/**
 * TPS SEO Manager — accesso al database: tabelle del plugin (twc_p_tps_seo_manager_*), MySQL in produzione, SQLite nei test.
 * Solo aggregati: nessun indirizzo IP, nessun identificativo di persona.
 */
final class TpsSeoDb
{
    /** @param callable(string):string $table nome della tabella del plugin */
    public function __construct(public readonly PDO $pdo, private readonly mixed $table) {}

    public function t(string $name): string { return ($this->table)($name); }
    public function mysql(): bool { return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'; }

    /** Migrazione 1: tutte le tabelle. */
    public static function migrate1(PDO $db, callable $table): void
    {
        $my = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $id = $my ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $end = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $n = 'INT NOT NULL DEFAULT 0';
        $sql = [
            // Traffico dai log del server (giorno nel fuso del sito)
            'daily' => "day DATE NOT NULL PRIMARY KEY, views $n, visitors $n",
            'vis' => 'day DATE NOT NULL, h CHAR(16) NOT NULL, PRIMARY KEY (day, h)',
            'pages' => "day DATE NOT NULL, path VARCHAR(300) NOT NULL, views $n, entries $n, search $n, PRIMARY KEY (day, path)",
            'sources' => "day DATE NOT NULL, channel VARCHAR(20) NOT NULL, source VARCHAR(120) NOT NULL, views $n, PRIMARY KEY (day, channel, source)",
            'dims' => "day DATE NOT NULL, dim VARCHAR(10) NOT NULL, val VARCHAR(20) NOT NULL, views $n, PRIMARY KEY (day, dim, val)",
            'bots' => "day DATE NOT NULL, bot VARCHAR(40) NOT NULL, hits $n, pages $n, s3xx $n, s4xx $n, s5xx $n, PRIMARY KEY (day, bot)",
            'botpages' => "path VARCHAR(300) NOT NULL, bot VARCHAR(40) NOT NULL, last_day DATE NOT NULL, hits $n, PRIMARY KEY (path, bot)",
            'notfound' => "day DATE NOT NULL, path VARCHAR(300) NOT NULL, hits $n, humans $n, referer VARCHAR(200) NOT NULL DEFAULT '', PRIMARY KEY (day, path)",
            // Search Console
            'gsc_days' => "day DATE NOT NULL PRIMARY KEY, clicks $n, impressions $n, position DOUBLE NOT NULL DEFAULT 0",
            'gsc_rows' => "id $id, day DATE NOT NULL, query VARCHAR(255) NOT NULL, page VARCHAR(400) NOT NULL, clicks $n, impressions $n, position DOUBLE NOT NULL DEFAULT 0",
            'gsc_dims' => "day DATE NOT NULL, dim VARCHAR(10) NOT NULL, val VARCHAR(20) NOT NULL, clicks $n, impressions $n, position DOUBLE NOT NULL DEFAULT 0, PRIMARY KEY (day, dim, val)",
            'gsc_index' => "uh CHAR(40) NOT NULL PRIMARY KEY, url VARCHAR(400) NOT NULL, verdict VARCHAR(20) NOT NULL, coverage VARCHAR(120) NOT NULL, last_crawl VARCHAR(40) NOT NULL, google_canonical VARCHAR(400) NOT NULL, checked_at DATETIME NOT NULL",
            // Parole chiave seguite e registro dei lavori
            'keywords' => "id $id, keyword VARCHAR(150) NOT NULL UNIQUE, target VARCHAR(400) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, created_by VARCHAR(80) NOT NULL",
            'runs' => "id $id, job VARCHAR(20) NOT NULL, started_at DATETIME NOT NULL, ok TINYINT NOT NULL, message VARCHAR(500) NOT NULL",
        ];
        foreach ($sql as $name => $cols) $db->exec('CREATE TABLE IF NOT EXISTS ' . $table($name) . " ($cols)$end");
        $idx = ['gsc_rows' => 'day', 'runs' => 'job, started_at'];
        foreach ($idx as $name => $cols) {
            $t = $table($name);
            try { $db->exec($my ? "CREATE INDEX {$t}_i ON $t ($cols)" : "CREATE INDEX IF NOT EXISTS {$t}_i ON $t ($cols)"); }
            catch (PDOException) { /* indice già presente (MySQL non ha IF NOT EXISTS) */ }
        }
    }

    /**
     * Schema 2 (0.5.0: Bing, PageSpeed). Creato al bisogno con IF NOT EXISTS: non serve "Aggiorna database",
     * perché le tabelle nuove non toccano quelle esistenti.
     */
    public static function ensure2(PDO $db, callable $table): void
    {
        $my = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $id = $my ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $end = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $n = 'INT NOT NULL DEFAULT 0';
        $f = 'DOUBLE NULL';
        $sql = [
            'bing_days' => "day DATE NOT NULL PRIMARY KEY, clicks $n, impressions $n",
            'bing_rows' => "id $id, day DATE NOT NULL, kind CHAR(1) NOT NULL, k VARCHAR(400) NOT NULL, clicks $n, impressions $n, position DOUBLE NOT NULL DEFAULT 0",
            'psi' => "id $id, url VARCHAR(400) NOT NULL, run_at DATETIME NOT NULL, perf INT NULL, seo INT NULL, a11y INT NULL, bp INT NULL, lcp $f, cls $f, tbt $f, fcp $f, f_lcp $f, f_inp $f, f_cls $f, f_cat VARCHAR(20) NOT NULL DEFAULT ''",
        ];
        foreach ($sql as $name => $cols) $db->exec('CREATE TABLE IF NOT EXISTS ' . $table($name) . " ($cols)$end");
        // 0.5.3: misure PageSpeed anche da desktop (colonna aggiunta al bisogno; le misure precedenti sono mobile)
        try { $db->query('SELECT device FROM ' . $table('psi') . ' WHERE 1=0'); }
        catch (Throwable) { $db->exec('ALTER TABLE ' . $table('psi') . " ADD COLUMN device VARCHAR(8) NOT NULL DEFAULT 'mobile'"); }
    }

    /**
     * Schema 3 (0.6.0: accessi totali dal log). Creato al bisogno con IF NOT EXISTS, come lo schema 2.
     * hits: ogni richiesta del log per giorno e tipo (pagine, file, bot, squadra, pannello) con esito e byte; hits_days: indirizzi diversi del giorno.
     */
    public static function ensure3(PDO $db, callable $table): void
    {
        $my = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $end = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $n = 'INT NOT NULL DEFAULT 0';
        $sql = [
            'hits' => "day DATE NOT NULL, kind VARCHAR(10) NOT NULL, hits $n, s2xx $n, s3xx $n, s4xx $n, s5xx $n, bytes BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (day, kind)",
            'hits_days' => "day DATE NOT NULL PRIMARY KEY, clients $n",
        ];
        foreach ($sql as $name => $cols) $db->exec('CREATE TABLE IF NOT EXISTS ' . $table($name) . " ($cols)$end");
    }

    /**
     * Schema 4 (0.6.2: errori del server per codice e percorso). Creato al bisogno con IF NOT EXISTS.
     * server_errors: risposte 5xx per giorno, codice HTTP e percorso (senza query string), per l'audit email.
     */
    public static function ensure4(PDO $db, callable $table): void
    {
        $my = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $end = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $n = 'INT NOT NULL DEFAULT 0';
        $db->exec('CREATE TABLE IF NOT EXISTS ' . $table('server_errors') . " (day DATE NOT NULL, status INT NOT NULL, path VARCHAR(300) NOT NULL, hits $n, PRIMARY KEY (day, status, path))$end");
    }

    /**
     * Schema 5 (0.7.0: Google Analytics 4). Creato al bisogno con IF NOT EXISTS.
     * ga4_days: totali del giorno; ga4_rows: righe per tipo (c canale, s sorgente/mezzo, l pagina di ingresso, e evento).
     * Solo aggregati: nessun identificativo di persona o di dispositivo.
     */
    public static function ensure5(PDO $db, callable $table): void
    {
        $my = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $id = $my ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $end = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $n = 'INT NOT NULL DEFAULT 0';
        $db->exec('CREATE TABLE IF NOT EXISTS ' . $table('ga4_days') . " (day DATE NOT NULL PRIMARY KEY, sessions $n, users $n, new_users $n, engaged $n, engagement_sec $n, key_events DOUBLE NOT NULL DEFAULT 0)$end");
        $t = $table('ga4_rows');
        $db->exec("CREATE TABLE IF NOT EXISTS $t (id $id, day DATE NOT NULL, kind CHAR(1) NOT NULL, k VARCHAR(300) NOT NULL, sessions $n, users $n, engaged $n, events $n, key_events DOUBLE NOT NULL DEFAULT 0)$end");
        try { $db->exec($my ? "CREATE INDEX {$t}_i ON $t (day, kind)" : "CREATE INDEX IF NOT EXISTS {$t}_i ON $t (day, kind)"); }
        catch (PDOException) { /* indice già presente (MySQL non ha IF NOT EXISTS) */ }
    }

    /**
     * Inserisce o somma: chiave → riga nuova, altrimenti colonne $add sommate.
     * @param array<string,scalar> $key @param array<string,int> $add
     */
    public function add(string $table, array $key, array $add): void
    {
        $this->upsert($table, $key, $add, fn(string $c) => $this->mysql() ? "$c=$c+VALUES($c)" : "$c=$c+excluded.$c");
    }

    /** Inserisce o sostituisce le colonne $set. @param array<string,scalar> $key @param array<string,scalar> $set */
    public function put(string $table, array $key, array $set): void
    {
        $this->upsert($table, $key, $set, fn(string $c) => $this->mysql() ? "$c=VALUES($c)" : "$c=excluded.$c");
    }

    private function upsert(string $table, array $key, array $vals, callable $upd): void
    {
        $t = $this->t($table);
        $cols = array_merge(array_keys($key), array_keys($vals));
        $q = "INSERT INTO $t (" . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
        $q .= $this->mysql() ? ' ON DUPLICATE KEY UPDATE ' : ' ON CONFLICT(' . implode(',', array_keys($key)) . ') DO UPDATE SET ';
        $q .= implode(',', array_map($upd, array_keys($vals)));
        $this->pdo->prepare($q)->execute(array_values(array_merge($key, $vals)));
    }

    /** INSERT che ignora le chiavi già presenti; true se la riga è nuova. */
    public function insertNew(string $table, array $row): bool
    {
        $t = $this->t($table);
        $q = ($this->mysql() ? 'INSERT IGNORE INTO ' : 'INSERT OR IGNORE INTO ') . $t . ' (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')';
        $s = $this->pdo->prepare($q); $s->execute(array_values($row));
        return $s->rowCount() > 0;
    }

    /** @return list<array<string,mixed>> */
    public function rows(string $sql, array $p = []): array
    {
        $s = $this->pdo->prepare($sql); $s->execute($p);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    public function one(string $sql, array $p = []): mixed
    {
        $s = $this->pdo->prepare($sql); $s->execute($p);
        return $s->fetchColumn();
    }

    public function exec(string $sql, array $p = []): int
    {
        $s = $this->pdo->prepare($sql); $s->execute($p);
        return $s->rowCount();
    }

    public function logRun(string $job, bool $ok, string $message, string $now): void
    {
        $this->exec('INSERT INTO ' . $this->t('runs') . ' (job,started_at,ok,message) VALUES (?,?,?,?)', [$job, $now, $ok ? 1 : 0, mb_substr($message, 0, 500)]);
        // registro corto: ultimi 200 lavori
        $keep = $this->one('SELECT id FROM ' . $this->t('runs') . ' ORDER BY id DESC LIMIT 1 OFFSET 199');
        if ($keep !== false) $this->exec('DELETE FROM ' . $this->t('runs') . ' WHERE id<?', [(int)$keep]);
    }
}
