<?php
declare(strict_types=1);
/**
 * TPS Social & Ads — motore delle fasi S1 (post organici su Facebook e Instagram) e S4 (sponsorizzazioni Meta).
 *
 * Post: bozza → approvato (crea un lavoro per canale con chiave idempotente) → pubblicato / parziale / errore.
 *       Modificare un post approvato lo riporta in bozza (l'approvazione vale per quel testo).
 * Sponsorizzate: bozza (budget modificabile) → "in pausa su Meta" (campagna, gruppo, inserzione creati in PAUSA; budget
 *       ancora modificabile, anche su Meta) → approvazione della spesa con password + Authenticator e tetti del ruolo → attiva.
 *       Paesi solo tra quelli ammessi dalle regole (oggi: Italia).
 * Le chiamate a Meta passano da TpsSocialGraph; nei test il trasporto è finto.
 */
final class TpsSocialEngine
{
    public const POST_STATUS = ['draft' => 'Bozza', 'approved' => 'Approvato, in coda', 'published' => 'Pubblicato', 'partial' => 'Pubblicato in parte', 'failed' => 'Errore', 'cancelled' => 'Annullato'];
    public const AD_STATUS = ['draft' => 'Bozza', 'paused' => 'Pronta su Meta, in pausa', 'active' => 'Attiva', 'stopped' => 'Fermata', 'ended' => 'Conclusa', 'error' => 'Errore'];
    public const POST_CHANNELS = ['facebook' => 'Facebook', 'instagram' => 'Instagram'];
    public const MAX_ATTEMPTS = 5;
    public const MIN_DAILY_CENTS = 100;

    /** @param list<string> $allowedHosts domini a cui possono puntare i post (il sito in produzione e l'ambiente corrente) */
    public function __construct(public readonly TpsSocialStore $store, private readonly TpsSocialGraph $graph, private readonly array $allowedHosts) {}

    private function pdo(): PDO { return $this->store->pdo; }
    private function t(string $n): string { return $this->store->t($n); }
    private function q(string $sql, array $p = []): PDOStatement { $s = $this->pdo()->prepare($sql); $s->execute($p); return $s; }
    private function row(string $sql, array $p = []): ?array { $r = $this->q($sql, $p)->fetch(PDO::FETCH_ASSOC); return $r === false ? null : $r; }
    private function now(): string { return $this->store->now(); }
    private static function clip(mixed $v, int $n): string { return mb_substr(trim((string)$v), 0, $n); }

    public static function migrate2(PDO $db, callable $table): void
    {
        $my = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $id = $my ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $ref = $my ? 'BIGINT UNSIGNED' : 'INTEGER';
        $end = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $sql = [
            'posts' => "id $id, uuid CHAR(36) NOT NULL, title VARCHAR(120) NOT NULL, link VARCHAR(500) NOT NULL, image_url VARCHAR(500) NOT NULL DEFAULT '', campaign VARCHAR(60) NOT NULL,"
                . " messages TEXT NOT NULL, channels VARCHAR(60) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'draft', revision CHAR(16) NOT NULL, schedule_at DATETIME NULL,"
                . " created_by INT NULL, approved_by INT NULL, approved_at DATETIME NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL",
            'jobs' => "id $id, post_id $ref NOT NULL, channel VARCHAR(20) NOT NULL, idem_key CHAR(40) NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'queued', attempts INT NOT NULL DEFAULT 0,"
                . " next_at DATETIME NOT NULL, remote_id VARCHAR(80) NOT NULL DEFAULT '', permalink VARCHAR(300) NOT NULL DEFAULT '', last_error VARCHAR(300) NOT NULL DEFAULT '', done_at DATETIME NULL",
            'ads' => "id $id, uuid CHAR(36) NOT NULL, post_id $ref NOT NULL, name VARCHAR(120) NOT NULL, objective VARCHAR(30) NOT NULL, daily_cents INT NOT NULL, days INT NOT NULL,"
                . " countries VARCHAR(60) NOT NULL, age_min INT NOT NULL, age_max INT NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'draft', start_at DATETIME NULL, end_at DATETIME NULL,"
                . " meta_campaign VARCHAR(40) NOT NULL DEFAULT '', meta_adset VARCHAR(40) NOT NULL DEFAULT '', meta_creative VARCHAR(40) NOT NULL DEFAULT '', meta_ad VARCHAR(40) NOT NULL DEFAULT '',"
                . " approved_cents INT NOT NULL DEFAULT 0, approved_by INT NULL, approved_at DATETIME NULL, spend_cents INT NOT NULL DEFAULT 0, impressions INT NOT NULL DEFAULT 0, clicks INT NOT NULL DEFAULT 0,"
                . " insights_at DATETIME NULL, last_error VARCHAR(300) NOT NULL DEFAULT '', created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL",
        ];
        foreach ($sql as $name => $cols) $db->exec('CREATE TABLE IF NOT EXISTS ' . $table($name) . " ($cols)$end");
        foreach ([['jobs', 'k', 'idem_key', true], ['jobs', 'q', 'status, next_at', false], ['posts', 'u', 'uuid', true], ['ads', 'u', 'uuid', true], ['ads', 'p', 'post_id', false]] as [$tn, $sfx, $cols, $u]) {
            $t = $table($tn); $uq = $u ? 'UNIQUE ' : '';
            try { $db->exec($my ? "CREATE {$uq}INDEX {$t}_{$sfx} ON $t ($cols)" : "CREATE {$uq}INDEX IF NOT EXISTS {$t}_{$sfx} ON $t ($cols)"); } catch (PDOException) { /* già presente */ }
        }
    }

    // ================================================================== regole

    /** Paesi ammessi per le sponsorizzate (decisione del 08/12/2026: per ora solo Italia). @return list<string> */
    public function allowedCountries(): array
    {
        $v = $this->store->setting('allowed_countries') ?? 'IT';
        return array_values(array_filter(explode(',', strtoupper($v)), fn($c) => preg_match('/^[A-Z]{2}$/', $c) === 1));
    }
    public function setAllowedCountries(string $csv, ?int $by): void
    {
        $list = array_values(array_unique(array_filter(array_map(fn($c) => strtoupper(trim($c)), explode(',', $csv)))));
        foreach ($list as $c) if (!preg_match('/^[A-Z]{2}$/', $c)) throw new InvalidArgumentException("paese non valido: $c");
        if (!$list) throw new InvalidArgumentException('indica almeno un paese');
        $this->store->setSetting('allowed_countries', implode(',', $list));
        $this->store->audit($by, 'countries', implode(',', $list));
    }
    /** Chi beneficia e chi paga gli annunci rivolti all'UE (obbligo del Digital Services Act, campi richiesti da Meta). */
    public function dsa(): array
    {
        // valori iniziali dall'identità del sito (backend/site.php): titolare e ragione sociale
        $site = function_exists('webCoreSiteDefinition') ? webCoreSiteDefinition() : [];
        return ['beneficiary' => $this->store->setting('dsa_beneficiary') ?? (string)($site['owner'] ?? ''), 'payor' => $this->store->setting('dsa_payor') ?? (string)($site['legal_name'] ?? $site['owner'] ?? '')];
    }
    public function setDsa(string $beneficiary, string $payor, ?int $by): void
    {
        $b = self::clip($beneficiary, 120); $p = self::clip($payor, 120);
        if ($b === '' || $p === '') throw new InvalidArgumentException('beneficiario e pagante obbligatori');
        $this->store->setSetting('dsa_beneficiary', $b); $this->store->setSetting('dsa_payor', $p);
        $this->store->audit($by, 'dsa', "$b / $p");
    }

    // ================================================================== post (S1)

    /** @return array{title:string,link:string,image_url:string,campaign:string,messages:array<string,string>,channels:list<string>,schedule_at:?string} */
    private function cleanPost(array $in): array
    {
        $title = self::clip($in['title'] ?? '', 120);
        if ($title === '') throw new InvalidArgumentException('titolo interno obbligatorio');
        $link = trim((string)($in['link'] ?? ''));
        $u = parse_url($link);
        if (!is_array($u) || ($u['scheme'] ?? '') !== 'https' || !in_array(strtolower((string)($u['host'] ?? '')), $this->allowedHosts, true) || isset($u['user']) || strlen($link) > 400)
            throw new InvalidArgumentException('il link deve essere una pagina https del sito (' . implode(', ', $this->allowedHosts) . ')');
        $img = trim((string)($in['image_url'] ?? ''));
        if ($img !== '' && (!preg_match('~^https://[^\s"\'<>]{5,490}$~D', $img))) throw new InvalidArgumentException('indirizzo della foto non valido (serve https)');
        $channels = array_values(array_intersect(array_keys(self::POST_CHANNELS), (array)($in['channels'] ?? [])));
        if (!$channels) throw new InvalidArgumentException('scegli almeno un canale');
        $msgs = [];
        foreach ($channels as $c) {
            $m = trim((string)($in['msg_' . $c] ?? ''));
            if ($m === '') throw new InvalidArgumentException(self::POST_CHANNELS[$c] . ': testo vuoto');
            $max = (int)(TpsSocialChannels::RULES[$c]['hard_max'] ?? 2200);
            if (mb_strlen($m) > $max) throw new InvalidArgumentException(self::POST_CHANNELS[$c] . ": testo oltre $max caratteri");
            $msgs[$c] = $m;
        }
        if (in_array('instagram', $channels, true)) {
            if ($img === '') throw new InvalidArgumentException('Instagram: serve una foto');
            if (!preg_match('~\.jpe?g(\?|$)~i', $img)) throw new InvalidArgumentException('Instagram accetta solo foto JPEG (.jpg)');
            if (substr_count($msgs['instagram'], '#') > 30) throw new InvalidArgumentException('Instagram: al massimo 30 hashtag');
        }
        $camp = preg_replace('/[^a-z0-9-]+/', '-', strtolower(self::clip($in['campaign'] ?? '', 60))) ?: '';
        $camp = trim($camp, '-') ?: trim((string)preg_replace('/[^a-z0-9-]+/', '-', strtolower($title)), '-');
        $sched = null;
        if (!empty($in['schedule_at'])) {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', (string)$in['schedule_at'], new DateTimeZone('Europe/Rome'));
            if (!$d) throw new InvalidArgumentException('data di pubblicazione non valida');
            $sched = $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        return ['title' => $title, 'link' => $link, 'image_url' => $img, 'campaign' => mb_substr($camp, 0, 60), 'messages' => $msgs, 'channels' => $channels, 'schedule_at' => $sched];
    }

    private static function revision(array $p): string { return substr(hash('sha256', json_encode([$p['link'], $p['image_url'], $p['messages'], $p['channels']], JSON_UNESCAPED_UNICODE)), 0, 16); }

    public function createPost(array $in, ?int $by): int
    {
        $p = $this->cleanPost($in);
        $now = $this->now();
        $this->q('INSERT INTO ' . $this->t('posts') . ' (uuid, title, link, image_url, campaign, messages, channels, status, revision, schedule_at, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', [
            TpsSocialUuid::v4(), $p['title'], $p['link'], $p['image_url'], $p['campaign'], json_encode($p['messages'], JSON_UNESCAPED_UNICODE), implode(',', $p['channels']), 'draft', self::revision($p), $p['schedule_at'], $by, $now, $now]);
        $id = (int)$this->pdo()->lastInsertId();
        $this->store->audit($by, 'post_create', "#$id " . $p['title']);
        return $id;
    }

    public function updatePost(int $id, array $in, ?int $by): void
    {
        $old = $this->post($id);
        if (!in_array($old['status'], ['draft', 'approved', 'failed'], true)) throw new RuntimeException('post già pubblicato: creane uno nuovo');
        $p = $this->cleanPost($in);
        $this->q('UPDATE ' . $this->t('posts') . " SET title=?, link=?, image_url=?, campaign=?, messages=?, channels=?, status='draft', revision=?, schedule_at=?, approved_by=NULL, approved_at=NULL, updated_at=? WHERE id=?", [
            $p['title'], $p['link'], $p['image_url'], $p['campaign'], json_encode($p['messages'], JSON_UNESCAPED_UNICODE), implode(',', $p['channels']), self::revision($p), $p['schedule_at'], $this->now(), $id]);
        $this->q('DELETE FROM ' . $this->t('jobs') . " WHERE post_id=? AND status<>'done'", [$id]);
        $this->store->audit($by, 'post_edit', "#$id (torna in bozza)");
    }

    public function post(int $id): array
    {
        $p = $this->row('SELECT * FROM ' . $this->t('posts') . ' WHERE id=?', [$id]) ?? throw new InvalidArgumentException('post non trovato');
        $p['messages'] = (array)json_decode((string)$p['messages'], true);
        $p['channels'] = array_values(array_filter(explode(',', (string)$p['channels'])));
        $p['jobs'] = $this->q('SELECT channel, status, attempts, remote_id, permalink, last_error, done_at, next_at FROM ' . $this->t('jobs') . ' WHERE post_id=? ORDER BY id', [$id])->fetchAll(PDO::FETCH_ASSOC);
        return $p;
    }
    public function posts(int $limit = 100): array { return $this->q('SELECT id, title, status, channels, schedule_at, created_at, updated_at FROM ' . $this->t('posts') . ' ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)))->fetchAll(PDO::FETCH_ASSOC); }

    /** Approva: un lavoro per canale, con chiave idempotente legata al testo approvato (nessun doppio post sui tentativi). */
    public function approvePost(int $id, ?int $by): void
    {
        $p = $this->post($id);
        if ($p['status'] !== 'draft') throw new RuntimeException('si approvano solo le bozze');
        foreach ($p['channels'] as $c) if ($this->store->fields($c) === []) throw new RuntimeException(self::POST_CHANNELS[$c] . ' non è collegato (Social e Ads → Collegamenti)');
        $now = $this->now();
        foreach ($p['channels'] as $c) {
            $key = sha1($p['uuid'] . '|' . $c . '|' . $p['revision']);
            $done = $this->row('SELECT id FROM ' . $this->t('jobs') . ' WHERE idem_key=?', [$key]);
            if ($done) continue;
            $this->q('INSERT INTO ' . $this->t('jobs') . ' (post_id, channel, idem_key, status, attempts, next_at) VALUES (?,?,?,?,?,?)', [$id, $c, $key, 'queued', 0, $p['schedule_at'] ?? $now]);
        }
        $this->q('UPDATE ' . $this->t('posts') . " SET status='approved', approved_by=?, approved_at=?, updated_at=? WHERE id=?", [$by, $now, $now, $id]);
        $this->store->audit($by, 'post_approve', "#$id " . implode(',', $p['channels']));
    }

    public function cancelPost(int $id, ?int $by): void
    {
        $p = $this->post($id);
        if (in_array($p['status'], ['published', 'partial'], true)) throw new RuntimeException('post già pubblicato: va tolto dai social a mano');
        $this->q('DELETE FROM ' . $this->t('jobs') . " WHERE post_id=? AND status<>'done'", [$id]);
        $this->q('UPDATE ' . $this->t('posts') . " SET status='cancelled', updated_at=? WHERE id=?", [$this->now(), $id]);
        $this->store->audit($by, 'post_cancel', "#$id");
    }

    /** Pubblica subito un post approvato (anche se era programmato). */
    public function publishNow(int $id, ?int $by): array
    {
        $p = $this->post($id);
        if ($p['status'] !== 'approved' && $p['status'] !== 'failed') throw new RuntimeException('il post deve essere approvato');
        $this->q('UPDATE ' . $this->t('jobs') . " SET next_at=?, status=CASE WHEN status='error' THEN 'queued' ELSE status END, attempts=CASE WHEN status='error' THEN 0 ELSE attempts END WHERE post_id=? AND status<>'done'", [$this->now(), $id]);
        $this->store->audit($by, 'post_now', "#$id");
        return $this->runQueue(20, $id);
    }

    public static function withUtm(string $link, string $channel, string $campaign): string
    {
        $u = parse_url($link);
        parse_str($u['query'] ?? '', $q);
        $q += ['utm_source' => $channel, 'utm_medium' => 'social', 'utm_campaign' => $campaign];
        return $u['scheme'] . '://' . $u['host'] . ($u['path'] ?? '/') . '?' . http_build_query($q) . (isset($u['fragment']) ? '#' . $u['fragment'] : '');
    }

    /** Esegue i lavori in coda arrivati all'ora (cron ogni ora, o "Pubblica adesso"). @return array{done:int,errors:int} */
    public function runQueue(int $max = 10, ?int $onlyPost = null): array
    {
        $now = $this->now();
        $jobs = $this->q('SELECT j.* FROM ' . $this->t('jobs') . ' j JOIN ' . $this->t('posts') . " p ON p.id=j.post_id WHERE j.status='queued' AND j.next_at<=? AND p.status IN ('approved','failed','partial')"
            . ($onlyPost !== null ? ' AND j.post_id=' . (int)$onlyPost : '') . ' ORDER BY j.next_at, j.id LIMIT ' . max(1, min(50, $max)), [$now])->fetchAll(PDO::FETCH_ASSOC);
        $done = 0; $errors = 0; $touched = [];
        foreach ($jobs as $j) {
            $touched[(int)$j['post_id']] = true;
            // presa in carico: un altro giro concorrente non lo ripete
            if ($this->q('UPDATE ' . $this->t('jobs') . " SET status='running', attempts=attempts+1 WHERE id=? AND status='queued'", [$j['id']])->rowCount() !== 1) continue;
            try {
                $p = $this->post((int)$j['post_id']);
                [$remote, $link] = $this->publishTo($j['channel'], $p);
                $this->q('UPDATE ' . $this->t('jobs') . " SET status='done', remote_id=?, permalink=?, last_error='', done_at=? WHERE id=?", [$remote, mb_substr($link, 0, 300), $this->now(), $j['id']]);
                $done++;
            } catch (Throwable $e) {
                $att = (int)$j['attempts'] + 1;
                $final = $att >= self::MAX_ATTEMPTS || $e instanceof InvalidArgumentException;
                $next = gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + 600 * (2 ** min($att, 5)));
                $this->q('UPDATE ' . $this->t('jobs') . ' SET status=?, last_error=?, next_at=? WHERE id=?', [$final ? 'error' : 'queued', mb_substr($e->getMessage(), 0, 300), $next, $j['id']]);
                $errors++;
            }
        }
        foreach (array_keys($touched) as $pid) $this->refreshPostStatus($pid);
        return ['done' => $done, 'errors' => $errors];
    }

    private function refreshPostStatus(int $id): void
    {
        $st = $this->q('SELECT status FROM ' . $this->t('jobs') . ' WHERE post_id=?', [$id])->fetchAll(PDO::FETCH_COLUMN);
        if (!$st) return;
        $done = count(array_filter($st, fn($s) => $s === 'done')); $err = count(array_filter($st, fn($s) => $s === 'error'));
        $status = $done === count($st) ? 'published' : ($err > 0 && $done + $err === count($st) ? ($done > 0 ? 'partial' : 'failed') : null);
        if ($status !== null) $this->q('UPDATE ' . $this->t('posts') . ' SET status=?, updated_at=? WHERE id=?', [$status, $this->now(), $id]);
    }

    /** @return array{0:string,1:string} id remoto e link al post */
    private function publishTo(string $channel, array $p): array
    {
        $token = $this->store->token($channel) ?? throw new RuntimeException(self::POST_CHANNELS[$channel] . ' non collegato');
        $f = $this->store->fields($channel);
        $link = self::withUtm($p['link'], $channel, $p['campaign']);
        if ($channel === 'facebook') {
            $pt = $this->graph->pageToken($f['page_id'], $token);
            $r = $this->graph->post($f['page_id'] . '/feed', ['message' => $p['messages']['facebook'], 'link' => $link], $pt);
            $id = (string)($r['id'] ?? throw new TpsSocialGraphError('Meta non ha restituito l\'ID del post'));
            $perm = '';
            try { $perm = (string)($this->graph->get($id, ['fields' => 'permalink_url'], $pt)['permalink_url'] ?? ''); } catch (Throwable) {}
            return [$id, $perm];
        }
        if ($channel === 'instagram') {
            // su Instagram i link nel testo non sono cliccabili: si aggiunge l'indirizzo in chiaro, senza UTM ingombranti
            $caption = $p['messages']['instagram'];
            $c = $this->graph->post($f['ig_user_id'] . '/media', ['image_url' => $p['image_url'], 'caption' => $caption], $token);
            $cid = (string)($c['id'] ?? throw new TpsSocialGraphError('Meta non ha restituito il contenitore'));
            $status = 'IN_PROGRESS';
            for ($i = 0; $i < 5 && $status === 'IN_PROGRESS'; $i++) {
                $status = (string)($this->graph->get($cid, ['fields' => 'status_code'], $token)['status_code'] ?? 'FINISHED');
                if ($status === 'IN_PROGRESS' && $i < 4) usleep(1_500_000);
            }
            if ($status !== 'FINISHED') throw new TpsSocialGraphError("Instagram: contenitore in stato $status");
            $r = $this->graph->post($f['ig_user_id'] . '/media_publish', ['creation_id' => $cid], $token);
            $id = (string)($r['id'] ?? throw new TpsSocialGraphError('Meta non ha restituito l\'ID del media'));
            $perm = '';
            try { $perm = (string)($this->graph->get($id, ['fields' => 'permalink'], $token)['permalink'] ?? ''); } catch (Throwable) {}
            return [$id, $perm];
        }
        throw new InvalidArgumentException('canale non ancora supportato');
    }

    // ================================================================== verifica dei collegamenti

    public function verify(string $channel, ?int $by): string
    {
        $token = $this->store->token($channel) ?? throw new RuntimeException('canale non collegato');
        $f = $this->store->fields($channel);
        try {
            $info = match ($channel) {
                'facebook', 'meta_leads' => 'Pagina «' . ($this->graph->get($f['page_id'], ['fields' => 'name'], $token)['name'] ?? '?') . '»',
                'instagram' => 'Instagram @' . ($this->graph->get($f['ig_user_id'], ['fields' => 'username'], $token)['username'] ?? '?'),
                'whatsapp' => 'Numero ' . ($this->graph->get($f['phone_number_id'], ['fields' => 'display_phone_number'], $token)['display_phone_number'] ?? '?'),
                'meta_ads' => (static function (array $a): string {
                    $states = [1 => 'attivo', 2 => 'disattivato', 3 => 'non saldato', 7 => 'in revisione', 9 => 'in periodo di grazia', 101 => 'chiuso'];
                    return 'Account «' . ($a['name'] ?? '?') . '», ' . ($states[(int)($a['account_status'] ?? 0)] ?? 'stato ' . ($a['account_status'] ?? '?')) . ', valuta ' . ($a['currency'] ?? '?');
                })($this->graph->get($f['ad_account_id'], ['fields' => 'name,account_status,currency'], $token)),
                default => throw new InvalidArgumentException('verifica disponibile dalla fase ' . TpsSocialChannels::ALL[$channel]['phase']),
            };
            $this->store->markChecked($channel, '');
            $this->store->audit($by, 'verify', "$channel ok");
            return $info;
        } catch (TpsSocialGraphError $e) {
            $this->store->markChecked($channel, $e->getMessage());
            $this->store->audit($by, 'verify', "$channel errore");
            throw $e;
        }
    }

    // ================================================================== sponsorizzate (S4)

    private function cleanAd(array $in): array
    {
        $name = self::clip($in['name'] ?? '', 120);
        if ($name === '') throw new InvalidArgumentException('nome della sponsorizzata obbligatorio');
        $eur = str_replace(',', '.', trim((string)($in['daily'] ?? '')));
        if (!preg_match('/^[0-9]{1,6}(\.[0-9]{1,2})?$/D', $eur)) throw new InvalidArgumentException('budget giornaliero non valido');
        $daily = (int)round((float)$eur * 100);
        if ($daily < self::MIN_DAILY_CENTS) throw new InvalidArgumentException('budget giornaliero minimo 1,00 €');
        $days = (int)($in['days'] ?? 0);
        if ($days < 1 || $days > 90) throw new InvalidArgumentException('durata tra 1 e 90 giorni');
        $countries = array_values(array_unique(array_map('strtoupper', (array)($in['countries'] ?? []))));
        if (!$countries) throw new InvalidArgumentException('scegli almeno un paese');
        foreach ($countries as $c) if (!in_array($c, $this->allowedCountries(), true)) throw new InvalidArgumentException("paese non ammesso dalle regole: $c");
        $amin = (int)($in['age_min'] ?? 18); $amax = (int)($in['age_max'] ?? 65);
        if ($amin < 18 || $amax > 65 || $amin > $amax) throw new InvalidArgumentException('età tra 18 e 65');
        $start = null;
        if (!empty($in['start'])) {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', (string)$in['start'], new DateTimeZone('Europe/Rome'));
            if (!$d) throw new InvalidArgumentException('data di inizio non valida');
            $start = $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        return ['name' => $name, 'daily_cents' => $daily, 'days' => $days, 'countries' => implode(',', $countries), 'age_min' => $amin, 'age_max' => $amax, 'start_at' => $start];
    }

    /** Sponsorizzata di un post già pubblicato su Facebook (l'inserzione riusa il post: stessi like e commenti). */
    public function createAd(int $postId, array $in, ?int $by): int
    {
        $this->facebookPostId($postId);
        $a = $this->cleanAd($in);
        $now = $this->now();
        $this->q('INSERT INTO ' . $this->t('ads') . ' (uuid, post_id, name, objective, daily_cents, days, countries, age_min, age_max, status, start_at, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
            TpsSocialUuid::v4(), $postId, $a['name'], 'OUTCOME_TRAFFIC', $a['daily_cents'], $a['days'], $a['countries'], $a['age_min'], $a['age_max'], 'draft', $a['start_at'], $by, $now, $now]);
        $id = (int)$this->pdo()->lastInsertId();
        $this->store->audit($by, 'ad_create', "#$id " . $a['name'] . ' ' . $a['daily_cents'] . 'c x ' . $a['days'] . 'g ' . $a['countries']);
        return $id;
    }

    private function facebookPostId(int $postId): string
    {
        $j = $this->row('SELECT remote_id FROM ' . $this->t('jobs') . " WHERE post_id=? AND channel='facebook' AND status='done' ORDER BY id DESC LIMIT 1", [$postId]);
        if ($j === null || $j['remote_id'] === '') throw new InvalidArgumentException('si sponsorizza un post già pubblicato su Facebook');
        return (string)$j['remote_id'];
    }

    public function ad(int $id): array { return $this->row('SELECT * FROM ' . $this->t('ads') . ' WHERE id=?', [$id]) ?? throw new InvalidArgumentException('sponsorizzata non trovata'); }
    public function ads(int $limit = 100): array { return $this->q('SELECT a.*, p.title post_title FROM ' . $this->t('ads') . ' a JOIN ' . $this->t('posts') . ' p ON p.id=a.post_id ORDER BY a.id DESC LIMIT ' . max(1, min(500, $limit)))->fetchAll(PDO::FETCH_ASSOC); }
    public static function totalCents(array $ad): int { return (int)$ad['daily_cents'] * (int)$ad['days']; }

    /** Budget, durata, pubblico modificabili finché la spesa non è approvata (anche dopo la creazione in pausa su Meta). */
    public function updateAd(int $id, array $in, ?int $by): void
    {
        $ad = $this->ad($id);
        if (!in_array($ad['status'], ['draft', 'paused', 'stopped', 'error'], true)) throw new RuntimeException('la sponsorizzata è attiva: fermala prima di cambiarla');
        $a = $this->cleanAd($in);
        if ($ad['meta_adset'] !== '') {
            [$start, $end] = $this->window($a);
            $this->graph->post($ad['meta_adset'], ['daily_budget' => $a['daily_cents'], 'end_time' => $end, 'start_time' => $start,
                'targeting' => $this->targeting($a)], $this->adsToken());
        }
        // la spesa già approvata resta contata nel mese; per ripartire serve una nuova approvazione (conta solo l'eventuale aumento)
        $this->q('UPDATE ' . $this->t('ads') . ' SET name=?, daily_cents=?, days=?, countries=?, age_min=?, age_max=?, start_at=?, updated_at=? WHERE id=?', [
            $a['name'], $a['daily_cents'], $a['days'], $a['countries'], $a['age_min'], $a['age_max'], $a['start_at'], $this->now(), $id]);
        $this->store->audit($by, 'ad_edit', "#$id " . $a['daily_cents'] . 'c x ' . $a['days'] . 'g ' . $a['countries']);
    }

    private function adsToken(): string { return $this->store->token('meta_ads') ?? throw new RuntimeException('account pubblicitario Meta non collegato'); }
    private function targeting(array $a): array
    {
        return ['geo_locations' => ['countries' => explode(',', $a['countries'])], 'age_min' => (int)$a['age_min'], 'age_max' => (int)$a['age_max'],
            'targeting_automation' => ['advantage_audience' => 0]];
    }
    /** @return array{0:string,1:string} inizio e fine in ISO 8601 */
    private function window(array $a): array
    {
        $start = $a['start_at'] !== null && strtotime($a['start_at'] . ' UTC') > strtotime($this->now() . ' UTC') + 600 ? strtotime($a['start_at'] . ' UTC') : strtotime($this->now() . ' UTC') + 900;
        return [gmdate('c', $start), gmdate('c', $start + (int)$a['days'] * 86400)];
    }

    /** Crea campagna, gruppo, creatività e inserzione su Meta, tutto in PAUSA: nessuna spesa. */
    public function pushAd(int $id, ?int $by): void
    {
        $ad = $this->ad($id);
        if ($ad['status'] !== 'draft' && $ad['status'] !== 'error') throw new RuntimeException('sponsorizzata già creata su Meta');
        $token = $this->adsToken();
        $acct = $this->store->fields('meta_ads')['ad_account_id'];
        $page = $this->store->fields('facebook')['page_id'] ?? throw new RuntimeException('Pagina Facebook non collegata');
        $story = $this->facebookPostId((int)$ad['post_id']);
        if (!str_contains($story, '_')) $story = $page . '_' . $story;
        [$start, $end] = $this->window($ad);
        $dsa = $this->dsa();
        if ($dsa['beneficiary'] === '' || $dsa['payor'] === '') throw new RuntimeException('beneficiario o pagante degli annunci mancante: compila i dati di trasparenza nelle regole');
        try {
            if ($ad['meta_campaign'] === '') {
                $c = $this->graph->post($acct . '/campaigns', ['name' => 'TPS · ' . $ad['name'], 'objective' => 'OUTCOME_TRAFFIC', 'status' => 'PAUSED', 'special_ad_categories' => [], 'is_adset_budget_sharing_enabled' => 'false'], $token);
                $ad['meta_campaign'] = (string)$c['id'];
                $this->q('UPDATE ' . $this->t('ads') . ' SET meta_campaign=? WHERE id=?', [$ad['meta_campaign'], $id]);
            }
            if ($ad['meta_adset'] === '') {
                $s = $this->graph->post($acct . '/adsets', ['name' => 'TPS · ' . $ad['name'], 'campaign_id' => $ad['meta_campaign'], 'daily_budget' => (int)$ad['daily_cents'],
                    'billing_event' => 'IMPRESSIONS', 'optimization_goal' => 'LINK_CLICKS', 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP', 'destination_type' => 'WEBSITE',
                    'targeting' => $this->targeting($ad), 'start_time' => $start, 'end_time' => $end, 'status' => 'PAUSED',
                    'dsa_beneficiary' => $dsa['beneficiary'], 'dsa_payor' => $dsa['payor']], $token);
                $ad['meta_adset'] = (string)$s['id'];
                $this->q('UPDATE ' . $this->t('ads') . ' SET meta_adset=? WHERE id=?', [$ad['meta_adset'], $id]);
            }
            if ($ad['meta_creative'] === '') {
                $cr = $this->graph->post($acct . '/adcreatives', ['name' => 'TPS · ' . $ad['name'], 'object_story_id' => $story], $token);
                $ad['meta_creative'] = (string)$cr['id'];
                $this->q('UPDATE ' . $this->t('ads') . ' SET meta_creative=? WHERE id=?', [$ad['meta_creative'], $id]);
            }
            if ($ad['meta_ad'] === '') {
                $x = $this->graph->post($acct . '/ads', ['name' => 'TPS · ' . $ad['name'], 'adset_id' => $ad['meta_adset'], 'creative' => ['creative_id' => $ad['meta_creative']], 'status' => 'PAUSED'], $token);
                $ad['meta_ad'] = (string)$x['id'];
            }
            $this->q('UPDATE ' . $this->t('ads') . " SET meta_ad=?, status='paused', last_error='', updated_at=? WHERE id=?", [$ad['meta_ad'], $this->now(), $id]);
            $this->store->audit($by, 'ad_push', "#$id in pausa su Meta (campagna {$ad['meta_campaign']})");
        } catch (Throwable $e) {
            $this->q('UPDATE ' . $this->t('ads') . " SET status='error', last_error=?, updated_at=? WHERE id=?", [mb_substr($e->getMessage(), 0, 300), $this->now(), $id]);
            throw $e;
        }
    }

    /** Spesa già approvata nel mese corrente (somma dei totali approvati), per i tetti del Marketing. */
    public function monthApprovedCents(): int
    {
        $from = substr($this->now(), 0, 7) . '-01 00:00:00';
        return (int)$this->q('SELECT COALESCE(SUM(approved_cents),0) FROM ' . $this->t('ads') . ' WHERE approved_at >= ?', [$from])->fetchColumn();
    }

    /** Approvazione della spesa e avvio (password + Authenticator li chiede il Core). */
    public function approveAd(int $id, string $role, bool $hasPermission, ?int $by): array
    {
        $ad = $this->ad($id);
        if ($ad['status'] !== 'paused' && $ad['status'] !== 'stopped') throw new RuntimeException('prima crea la sponsorizzata su Meta (in pausa)');
        $total = self::totalCents($ad);
        $already = (int)$ad['approved_cents'];
        $extra = max(0, $total - $already);
        if ($extra > 0) {
            $ok = TpsSocialStore::canApproveSpend($this->store->policy(), $role, $hasPermission, $extra, $this->monthApprovedCents(), $total);
            if (!$ok['ok']) { $this->store->audit($by, 'ad_approve_denied', "#$id $extra c: " . $ok['reason']); throw new RuntimeException($ok['reason']); }
        } elseif (!$hasPermission) throw new RuntimeException('Il ruolo non può approvare spese pubblicitarie.');
        $token = $this->adsToken();
        foreach ([$ad['meta_campaign'], $ad['meta_adset'], $ad['meta_ad']] as $obj) $this->graph->post($obj, ['status' => 'ACTIVE'], $token);
        $now = $this->now();
        $this->q('UPDATE ' . $this->t('ads') . " SET status='active', approved_cents=?, approved_by=?, approved_at=COALESCE(approved_at, ?), updated_at=? WHERE id=?", [max($already, $total), $by, $now, $now, $id]);
        $this->store->audit($by, 'ad_approve', "#$id avviata, totale " . $total . 'c');
        return ['total_cents' => $total];
    }

    public function stopAd(int $id, ?int $by): void
    {
        $ad = $this->ad($id);
        if ($ad['meta_ad'] !== '') foreach ([$ad['meta_ad'], $ad['meta_adset'], $ad['meta_campaign']] as $obj) $this->graph->post($obj, ['status' => 'PAUSED'], $this->adsToken());
        $this->q('UPDATE ' . $this->t('ads') . " SET status=?, updated_at=? WHERE id=?", [$ad['meta_ad'] !== '' ? 'stopped' : 'draft', $this->now(), $id]);
        $this->store->audit($by, 'ad_stop', "#$id");
    }

    /** Spesa, impressioni e click da Meta (cron giornaliero e pulsante "Aggiorna"). */
    public function refreshAd(int $id): array
    {
        $ad = $this->ad($id);
        if ($ad['meta_campaign'] === '') return $ad;
        $r = $this->graph->get($ad['meta_campaign'] . '/insights', ['fields' => 'spend,impressions,inline_link_clicks', 'date_preset' => 'maximum'], $this->adsToken());
        $d = (array)($r['data'][0] ?? []);
        $status = $ad['status'];
        if ($status === 'active' && $ad['approved_at'] !== null && strtotime($ad['approved_at'] . ' UTC') + (int)$ad['days'] * 86400 < strtotime($this->now() . ' UTC')) $status = 'ended';
        $this->q('UPDATE ' . $this->t('ads') . ' SET spend_cents=?, impressions=?, clicks=?, insights_at=?, status=? WHERE id=?', [(int)round((float)($d['spend'] ?? 0) * 100), (int)($d['impressions'] ?? 0), (int)($d['inline_link_clicks'] ?? 0), $this->now(), $status, $id]);
        return $this->ad($id);
    }

    public function refreshActiveAds(): int
    {
        $n = 0;
        foreach ($this->q('SELECT id FROM ' . $this->t('ads') . " WHERE status IN ('active','stopped') AND meta_campaign<>''")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            try { $this->refreshAd((int)$id); $n++; } catch (Throwable $e) { $this->q('UPDATE ' . $this->t('ads') . ' SET last_error=? WHERE id=?', [mb_substr($e->getMessage(), 0, 300), $id]); }
        }
        return $n;
    }
}

/** UUID v4 senza dipendere dal plugin CRM. */
final class TpsSocialUuid
{
    public static function v4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
