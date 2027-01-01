<?php
declare(strict_types=1);
/**
 * TPS Core — API di lettura Analytics/SEO (sola lettura).
 *
 * Espone a un client macchina (agenti AI: Muse, Claude) i dati aggregati già raccolti dal
 * plugin TPS SEO Manager nelle tabelle twc_p_tps_seo_manager_*: traffico dai
 * log, Search Console, indicizzazione, salute del sito, crawler, Bing e
 * PageSpeed. Nessuna scrittura sulle tabelle dati, nessun dato personale,
 * nessun contenuto dei lead. GA4 (SEO Manager 0.7.0) si legge dai dati già
 * raccolti: la rotta ga4-summary non chiama mai Google e risponde
 * not_configured finché la proprietà non è collegata dal pannello.
 *
 * Autenticazione: stessa chiave in Authorization Bearer oppure in X-TPS-Analytics-Key;
 * lato server si conserva solo l'hash SHA-256 in analytics-api.json nella cartella privata dell'ambiente
 * (0600, fuori dal webroot, pattern meta-smm.json). La chiave si genera con
 * backend/tools/analytics-api-key.php e si mostra una sola volta.
 * Host del sito e prefisso della chiave dalla definizione del sito (backend/site.php: slug,
 * environments.<ambiente>.host), mai scritti nel Core. Portata nel master dalla scheda D1
 * (Trasys, 20/12/2026). Vedi docs/tps/ANALYTICS-API.md.
 */
final class TpsAnalyticsApi
{
    public const ROUTES = ['status', 'traffic', 'gsc-summary', 'gsc-queries', 'gsc-pages', 'gsc-page-queries',
        'indexing', 'health', 'crawlers', 'bing', 'pagespeed', 'opportunities', 'keywords', 'ga4-summary'];
    private const TABLE_PREFIX = 'twc_p_tps_seo_manager_';

    public function __construct(
        private readonly ?PDO $pdo,
        private readonly string $privateDir,
        private readonly string $pluginDataDir,
        private readonly ?string $siteHost = null,
    ) {}

    /** Slug del sito (backend/site.php) con trattini → trattini bassi: prefisso della chiave e nome della fonte di status. */
    public static function siteSlug(): string
    {
        try { return function_exists('webCoreSiteDefinition') ? str_replace('-', '_', (string)webCoreSiteDefinition()['slug']) : 'tps'; }
        catch (Throwable) { return 'tps'; }
    }

    /** Host pubblico dell'ambiente corrente (production salvo WEB_CORE_ENVIRONMENT diverso), dalla definizione del sito. */
    public static function defaultHost(): string
    {
        try {
            if (!function_exists('webCoreSiteDefinition')) return '';
            $env = defined('WEB_CORE_ENVIRONMENT') ? (string)WEB_CORE_ENVIRONMENT : 'production';
            $envs = webCoreSiteDefinition()['environments'];
            return (string)($envs[$env]['host'] ?? $envs['production']['host'] ?? '');
        } catch (Throwable) { return ''; }
    }

    private function host(): string { return $this->siteHost ?? self::defaultHost(); }

    // ------------------------------------------------------------------ chiave

    public static function keyFile(string $privateDir): string
    {
        return rtrim($privateDir, '/') . '/analytics-api.json';
    }

    /** @return list<array{id:string,sha256:string,created_at:string}> hash validi, [] se file assente o illeggibile */
    public static function loadKeys(string $privateDir): array
    {
        $f = self::keyFile($privateDir);
        if (!is_file($f)) return [];
        $raw = json_decode((string)@file_get_contents($f), true);
        if (!is_array($raw) || !is_array($raw['keys'] ?? null)) return [];
        $out = [];
        foreach ($raw['keys'] as $k) {
            if (is_array($k) && is_string($k['sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $k['sha256'])) {
                $out[] = ['id' => is_string($k['id'] ?? null) ? $k['id'] : '', 'sha256' => $k['sha256'],
                    'created_at' => is_string($k['created_at'] ?? null) ? $k['created_at'] : ''];
            }
        }
        return array_slice($out, 0, 2);
    }

    /** Scrive gli hash nel file privato in modo atomico, permessi 0600. */
    public static function saveKeys(string $privateDir, array $keys): void
    {
        $dir = rtrim($privateDir, '/');
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('cartella privata');
        $tmp = $dir . '/.analytics-api.' . bin2hex(random_bytes(6)) . '.tmp';
        $json = json_encode(['version' => 1, 'keys' => array_values($keys)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        if (file_put_contents($tmp, $json, LOCK_EX) === false) throw new RuntimeException('scrittura chiave');
        chmod($tmp, 0600);
        if (!rename($tmp, self::keyFile($dir))) { @unlink($tmp); throw new RuntimeException('scrittura chiave'); }
        chmod(self::keyFile($dir), 0600);
    }

    public static function generateKey(): string
    {
        return self::siteSlug() . '_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * Recupera l'header Authorization da $_SERVER o dagli header grezzi.
     * Su cPanel PHP-FPM/CGI Apache scarta Authorization prima di PHP: il
     * blocco in backend/.htaccess lo re-inietta come HTTP_AUTHORIZATION
     * (SetEnvIf) o REDIRECT_HTTP_AUTHORIZATION (RewriteRule con E=).
     * Qui leggiamo tutte le varianti note, in ordine.
     *
     * @param array<string,mixed> $server  tipicamente $_SERVER
     * @param array<string,string>|null $headers getallheaders()/apache_request_headers()
     */
    public static function authorizationHeader(array $server, ?array $headers = null): string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION',
            'REDIRECT_REDIRECT_HTTP_AUTHORIZATION', 'Authorization'] as $name) {
            $value = $server[$name] ?? '';
            if (is_string($value) && trim($value) !== '') return trim($value);
        }
        foreach ($headers ?? [] as $name => $value) {
            if (strtolower((string)$name) === 'authorization' && trim((string)$value) !== '') {
                return trim((string)$value);
            }
        }
        return '';
    }

    /**
     * Recupera l'header personalizzato X-TPS-Analytics-Key da $_SERVER o
     * dagli header grezzi. È il trasporto alternativo della stessa chiave
     * Bearer per gli hosting dove Authorization non arriva a PHP nonostante
     * il passthrough in backend/.htaccess (verificato su Trasys, 25/12/2026:
     * richieste presenti nei log e PHP eseguito, chiave valida respinta 401
     * sia da Muse sia da curl del titolare). Mai chiave in query string.
     *
     * @param array<string,mixed> $server  tipicamente $_SERVER
     * @param array<string,string>|null $headers getallheaders()/apache_request_headers()
     */
    public static function apiKeyHeader(array $server, ?array $headers = null): string
    {
        $value = $server['HTTP_X_TPS_ANALYTICS_KEY'] ?? '';
        if (is_string($value) && trim($value) !== '') return trim($value);
        foreach ($headers ?? [] as $name => $value) {
            if (strtolower((string)$name) === 'x-tps-analytics-key' && trim((string)$value) !== '') {
                return trim((string)$value);
            }
        }
        return '';
    }

    /**
     * La chiave può arrivare come Authorization: Bearer oppure come
     * X-TPS-Analytics-Key: stessa chiave, stesso hash, stessi limiti.
     * Se entrambi gli header sono presenti devono portare la stessa chiave
     * valida; un header presente ma malformato respinge la richiesta.
     */
    private function authorized(?string $auth, ?string $apiKey = null): bool
    {
        $candidate = null;
        if (is_string($auth) && trim($auth) !== '') {
            if (!preg_match('/^Bearer ([A-Za-z0-9_-]{32,128})$/D', trim($auth), $m)) return false;
            $candidate = $m[1];
        }
        if (is_string($apiKey) && trim($apiKey) !== '') {
            if (!preg_match('/^[A-Za-z0-9_-]{32,128}$/D', trim($apiKey))) return false;
            if ($candidate !== null && !hash_equals($candidate, trim($apiKey))) return false;
            $candidate = trim($apiKey);
        }
        if ($candidate === null) return false;
        $hash = hash('sha256', $candidate);
        foreach (self::loadKeys($this->privateDir) as $k) {
            if (hash_equals($k['sha256'], $hash)) return true;
        }
        return false;
    }

    // ------------------------------------------------------------------ rate limit

    /** Contatore su file nella cartella privata, modello promote-api.php. */
    private function bucket(string $kind, string $remoteAddr, int $now, int $window): string
    {
        $dir = rtrim($this->privateDir, '/') . '/analytics-api-rate';
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $slot = (string)intdiv($now, $window);
        foreach (glob($dir . '/*') ?: [] as $f) {
            if (is_file($f) && filemtime($f) < $now - 3600) @unlink($f);
        }
        return $dir . '/' . $kind . '-' . $slot . '-' . substr(hash('sha256', $remoteAddr . '|' . $slot . '|' . __DIR__), 0, 24);
    }

    private function bump(string $bucket): int
    {
        $n = (int)@file_get_contents($bucket) + 1;
        @file_put_contents($bucket, (string)$n, LOCK_EX);
        return $n;
    }

    // ------------------------------------------------------------------ ingresso

    /** @return array{code:int,body:array,headers:array<string,string>} */
    public function handle(string $method, array $query, ?string $auth, string $remoteAddr, ?int $now = null, ?string $apiKey = null): array
    {
        $now ??= time();
        if ($method !== 'GET') return $this->error(405, 'method_not_allowed', 'solo GET', ['Allow' => 'GET']);
        // Tetto complessivo per indirizzo: 120 richieste al minuto.
        if ($this->bump($this->bucket('all', $remoteAddr, $now, 60)) > 120) {
            return $this->error(429, 'rate_limited', 'troppe richieste: riprova fra un minuto', ['Retry-After' => '60']);
        }
        if (self::loadKeys($this->privateDir) === []) {
            return $this->error(503, 'not_configured', 'API non configurata');
        }
        // Lockout anti-abuso: 10 richieste respinte in 10 minuti, come promote-api.php.
        $rejects = $this->bucket('reject', $remoteAddr, $now, 600);
        if ((int)@file_get_contents($rejects) >= 10) {
            return $this->error(429, 'rate_limited', 'troppe richieste respinte: riprova fra 10 minuti', ['Retry-After' => '600']);
        }
        if (!$this->authorized($auth, $apiKey)) {
            $this->bump($rejects);
            return $this->error(401, 'unauthorized', 'non autorizzato', ['WWW-Authenticate' => 'Bearer']);
        }
        try {
            $route = $query['route'] ?? 'status';
            if (!is_string($route) || !in_array($route, self::ROUTES, true)) {
                return $this->error(400, 'bad_request', 'rotta non valida');
            }
            if ($this->pdo === null) return $this->error(503, 'source_unavailable', 'fonte dati non disponibile');
            $period = $this->period($query, $now);
            $limit = $this->intParam($query, 'limit', 100, 1, 1000);
            $offset = $this->intParam($query, 'offset', 0, 0, 100000);
            $compare = ($query['compare'] ?? '') === 'previous';
            $body = $this->dispatch($route, $query, $period, $limit, $offset, $compare, $now);
            return $this->ok($body);
        } catch (InvalidArgumentException $e) {
            return $this->error(400, 'bad_request', $e->getMessage());
        } catch (PDOException) {
            return $this->error(503, 'source_unavailable', 'fonte dati non disponibile');
        } catch (Throwable $e) {
            error_log('TPS analytics API: ' . get_class($e));
            return $this->error(500, 'internal_error', 'errore interno');
        }
    }

    private function ok(array $body): array { return ['code' => 200, 'body' => $body, 'headers' => []]; }

    private function error(int $code, string $errorCode, string $message, array $headers = []): array
    {
        return ['code' => $code, 'body' => ['error' => ['code' => $errorCode, 'message' => $message]], 'headers' => $headers];
    }

    // ------------------------------------------------------------------ parametri

    /** @return array{from:string,to:string,pfrom:string,pto:string,days:int} */
    private function period(array $query, int $now): array
    {
        $today = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Europe/Rome'))->format('Y-m-d');
        $to = $this->dateParam($query, 'to') ?? $today;
        $from = $this->dateParam($query, 'from') ?? (new DateTimeImmutable($to))->modify('-27 days')->format('Y-m-d');
        if ($from > $to) throw new InvalidArgumentException('periodo non valido: from dopo to');
        $days = (int)(new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%a') + 1;
        if ($days > 366) throw new InvalidArgumentException('periodo troppo lungo: massimo 366 giorni');
        $pTo = (new DateTimeImmutable($from))->modify('-1 day');
        return ['from' => $from, 'to' => $to, 'pfrom' => $pTo->modify('-' . ($days - 1) . ' days')->format('Y-m-d'),
            'pto' => $pTo->format('Y-m-d'), 'days' => $days];
    }

    private function dateParam(array $query, string $name): ?string
    {
        if (!isset($query[$name])) return null;
        $v = $query[$name];
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v)) throw new InvalidArgumentException("$name non valida: formato YYYY-MM-DD");
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if ($d === false || $d->format('Y-m-d') !== $v) throw new InvalidArgumentException("$name non valida: formato YYYY-MM-DD");
        return $v;
    }

    private function intParam(array $query, string $name, int $default, int $min, int $max): int
    {
        if (!isset($query[$name])) return $default;
        $v = $query[$name];
        if (!is_string($v) && !is_int($v)) throw new InvalidArgumentException("$name non valido");
        if (!preg_match('/^\d+$/D', (string)$v)) throw new InvalidArgumentException("$name non valido");
        $n = (int)$v;
        if ($n < $min || $n > $max) throw new InvalidArgumentException("$name fuori intervallo: $min-$max");
        return $n;
    }

    // ------------------------------------------------------------------ busta

    private function envelope(string $source, ?array $period, string $status, array $freshness, array $totals, array $rows, ?array $comparePeriod = null): array
    {
        $body = [
            'source' => $source,
            'timezone' => 'Europe/Rome',
            'generated_at' => (new DateTimeImmutable('now', new DateTimeZone('Europe/Rome')))->format(DATE_ATOM),
            'data_status' => $status,
            'freshness' => $freshness,
        ];
        if ($period !== null) $body['period'] = ['from' => $period['from'], 'to' => $period['to'], 'days' => $period['days']];
        if ($comparePeriod !== null) $body['compare_period'] = ['from' => $comparePeriod['from'], 'to' => $comparePeriod['to']];
        if ($totals !== []) $body['totals'] = $totals;
        $body['rows'] = $rows;
        return $body;
    }

    private function statusFor(bool $hasRows, ?string $lastDay, ?array $period): string
    {
        if ($lastDay === null) return 'not_configured';
        if (!$hasRows) return 'empty';
        if ($period !== null && $lastDay < $period['to']) return 'partial';
        return 'complete';
    }

    // ------------------------------------------------------------------ dati

    private function report(): TpsSeoReport
    {
        if (!class_exists('TpsSeoDb', false) || !class_exists('TpsSeoReport', false)) {
            foreach ([__DIR__ . '/plugins/tps-seo-manager/src', dirname(__DIR__) . '/tps/plugins/tps-seo-manager/src'] as $dir) {
                if (is_file($dir . '/Db.php') && is_file($dir . '/Report.php')) {
                    require_once $dir . '/Db.php';
                    if (is_file($dir . '/SiteHealth.php')) require_once $dir . '/SiteHealth.php';
                    require_once $dir . '/Report.php';
                    break;
                }
            }
        }
        if (!class_exists('TpsSeoReport', false)) throw new RuntimeException('plugin SEO non disponibile');
        return new TpsSeoReport(new TpsSeoDb($this->pdo, static fn(string $n): string => self::TABLE_PREFIX . $n));
    }

    /** Ultimo giorno con dati in una tabella giornaliera, null se tabella assente o vuota. */
    private function lastDay(string $table, string $column = 'day'): ?string
    {
        try {
            $v = $this->pdo->query('SELECT MAX(' . $column . ') FROM ' . self::TABLE_PREFIX . $table)->fetchColumn();
            return is_string($v) && $v !== '' ? substr($v, 0, 10) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function pluginJson(string $name): array
    {
        $f = rtrim($this->pluginDataDir, '/') . '/' . $name;
        if (!is_file($f)) return [];
        $raw = json_decode((string)@file_get_contents($f), true);
        return is_array($raw) ? $raw : [];
    }

    private function property(): ?string
    {
        $p = $this->pluginJson('settings.json')['property'] ?? null;
        return is_string($p) && $p !== '' ? $p : null;
    }

    private function dispatch(string $route, array $query, array $p, int $limit, int $offset, bool $compare, int $now): array
    {
        $r = $this->report();
        $cmp = $compare ? ['from' => $p['pfrom'], 'to' => $p['pto']] : null;
        switch ($route) {
            case 'status':
                return $this->status($r);
            case 'traffic':
                $totals = $r->trafficTotals($p['from'], $p['to']);
                if ($compare) $totals['previous'] = $r->trafficTotals($p['pfrom'], $p['pto']);
                $daily = [];
                foreach ($r->trafficDaily($p['from'], $p['to']) as $day => $v) $daily[] = ['day' => $day] + $v;
                $last = $this->lastDay('daily');
                return $this->envelope('server_log', $p, $this->statusFor($daily !== [], $last, $p),
                    ['last_data_date' => $last], $totals, [
                        'daily' => $daily,
                        'channels' => $this->numRows($r->channels($p['from'], $p['to'])),
                        'top_pages' => array_slice($this->numRows($r->topPages($p['from'], $p['to'], $limit + $offset)), $offset, $limit),
                        'sources' => $this->numRows($r->sources($p['from'], $p['to'], $limit)),
                        'campaigns' => $this->numRows($r->campaigns($p['from'], $p['to'], $limit)),
                        'not_found' => array_map(static fn(array $x): array => ['path' => (string)$x['path'], 'hits' => (int)$x['hits'],
                            'humans' => (int)$x['humans'], 'last_day' => (string)$x['last_day']], $r->notFound($p['from'], $p['to'], $limit)),
                    ], $cmp);
            case 'ga4-summary':
                return $this->ga4($r, $p, $limit, $compare, $cmp);
            case 'gsc-summary':
                $totals = $r->gscTotals($p['from'], $p['to']);
                if ($compare) $totals['previous'] = $r->gscTotals($p['pfrom'], $p['pto']);
                $daily = [];
                foreach ($r->gscDaily($p['from'], $p['to']) as $day => $v) $daily[] = ['day' => $day] + $v;
                $last = $r->gscLastDay();
                $body = $this->envelope('search_console', $p, $this->statusFor($daily !== [], $last, $p),
                    ['last_data_date' => $last, 'note' => 'Search Console ha ritardo tipico di 2-3 giorni'], $totals, [
                        'daily' => $daily,
                        'countries' => $this->numRows($r->gscDim('country', $p['from'], $p['to'], $limit)),
                        'devices' => $this->numRows($r->gscDim('device', $p['from'], $p['to'], $limit)),
                    ], $cmp);
                return $this->withProperty($body);
            case 'gsc-queries':
            case 'gsc-pages':
                $rows = array_slice($r->gscTop($route === 'gsc-pages' ? 'page' : 'query', $p['from'], $p['to'], $p['pfrom'], $p['pto'], $limit + $offset), $offset, $limit);
                $last = $r->gscLastDay();
                return $this->withProperty($this->envelope('search_console', $p, $this->statusFor($rows !== [], $last, $p),
                    ['last_data_date' => $last, 'note' => 'Search Console ha ritardo tipico di 2-3 giorni'],
                    $r->gscTotals($p['from'], $p['to']), $rows, ['from' => $p['pfrom'], 'to' => $p['pto']]));
            case 'gsc-page-queries':
                $page = $query['page'] ?? null;
                if (!is_string($page) || $page === '' || mb_strlen($page) > 400) throw new InvalidArgumentException('page obbligatoria');
                $rows = $this->pageQueries($page, $p, $limit, $offset);
                $last = $r->gscLastDay();
                return $this->withProperty($this->envelope('search_console', $p, $this->statusFor($rows !== [], $last, $p),
                    ['last_data_date' => $last], ['page' => $page], $rows, ['from' => $p['pfrom'], 'to' => $p['pto']]));
            case 'indexing':
                $rows = $r->indexStatus();
                if (isset($query['url'])) {
                    $url = $query['url'];
                    if (!is_string($url) || $this->host() === '' || parse_url($url, PHP_URL_HOST) !== $this->host()) {
                        throw new InvalidArgumentException('url non valida: solo ' . ($this->host() ?: 'il sito'));
                    }
                    $rows = array_values(array_filter($rows, static fn(array $x): bool => $x['url'] === $url));
                }
                $last = $this->lastDay('gsc_index', 'checked_at');
                $total = count($rows);
                return $this->withProperty($this->envelope('search_console_indexing', null, $this->statusFor($rows !== [], $last, null),
                    ['last_data_date' => $last], ['urls' => $total], array_slice($rows, $offset, $limit)));
            case 'health':
                $health = $this->pluginJson('health.json');
                if ($health === []) {
                    return $this->envelope('site_health', null, 'not_configured', ['note' => 'nessun controllo salute registrato'], [], []);
                }
                $issues = [];
                foreach (($health['issues'] ?? []) as $code => $list) {
                    foreach (array_slice(is_array($list) ? $list : [], 0, $limit) as $issue) {
                        $issues[] = ['code' => (string)$code, 'url' => (string)($issue['url'] ?? ''), 'detail' => (string)($issue['detail'] ?? '')];
                    }
                }
                $totals = ['pages' => (int)($health['pages'] ?? 0), 'counts' => array_map('intval', is_array($health['counts'] ?? null) ? $health['counts'] : [])];
                if (class_exists('TpsSeoHealth', false)) $totals['score'] = TpsSeoReport::healthScore($health);
                return $this->envelope('site_health', null, 'complete',
                    ['last_data_date' => isset($health['checked_at']) ? substr((string)$health['checked_at'], 0, 10) : null,
                        'checked_at' => $health['checked_at'] ?? null], $totals, $issues);
            case 'crawlers':
                $rows = $this->numRows($r->bots($p['from'], $p['to']));
                $last = $this->lastDay('bots');
                return $this->envelope('server_log_crawlers', $p, $this->statusFor($rows !== [], $last, $p),
                    ['last_data_date' => $last], [], [
                        'bots' => $rows,
                        'googlebot_daily' => $r->googlebotDaily($p['from'], $p['to']),
                        'last_crawl' => $r->lastCrawl('Google'),
                    ]);
            case 'bing':
                if (!$r->hasBing()) return $this->envelope('bing_webmaster', $p, 'not_configured', ['note' => 'nessun dato Bing registrato'], [], []);
                $totals = $r->bingTotals($p['from'], $p['to']);
                if ($compare) $totals['previous'] = $r->bingTotals($p['pfrom'], $p['pto']);
                $daily = [];
                foreach ($r->bingDaily($p['from'], $p['to']) as $day => $v) $daily[] = ['day' => $day] + $v;
                $last = $this->lastDay('bing_days');
                return $this->envelope('bing_webmaster', $p, $this->statusFor($daily !== [], $last, $p),
                    ['last_data_date' => $last], $totals, [
                        'daily' => $daily,
                        'queries' => $r->bingTop('q', $p['from'], $p['to'], $limit),
                        'pages' => $r->bingTop('p', $p['from'], $p['to'], $limit),
                    ], $cmp);
            case 'pagespeed':
                $device = $query['device'] ?? 'mobile';
                if (!in_array($device, ['mobile', 'desktop'], true)) throw new InvalidArgumentException('device non valido: mobile o desktop');
                $rows = array_map(static fn(array $x): array => [
                    'url' => (string)$x['url'], 'run_at' => (string)$x['run_at'], 'device' => (string)($x['device'] ?? 'mobile'),
                    'perf' => $x['perf'] === null ? null : (int)$x['perf'], 'seo' => $x['seo'] === null ? null : (int)$x['seo'],
                    'a11y' => $x['a11y'] === null ? null : (int)$x['a11y'], 'bp' => $x['bp'] === null ? null : (int)$x['bp'],
                    'lcp' => $x['lcp'] === null ? null : (float)$x['lcp'], 'cls' => $x['cls'] === null ? null : (float)$x['cls'],
                    'tbt' => $x['tbt'] === null ? null : (float)$x['tbt'], 'fcp' => $x['fcp'] === null ? null : (float)$x['fcp'],
                ], array_slice($r->psiLatest($device), $offset, $limit));
                $last = $this->lastDay('psi', 'run_at');
                return $this->envelope('pagespeed_insights', null, $this->statusFor($rows !== [], $last, null),
                    ['last_data_date' => $last], ['device' => $device, 'weekly_perf' => $r->psiWeekly(12, $device)], $rows);
            case 'opportunities':
                $last = $r->gscLastDay();
                return $this->withProperty($this->envelope('search_console', $p, $this->statusFor($last !== null, $last, $p),
                    ['last_data_date' => $last], [], [
                        'striking_distance' => $r->strikingDistance($p['from'], $p['to'], 10, $limit),
                        'low_ctr' => $r->lowCtr($p['from'], $p['to'], 50, $limit),
                    ]));
            case 'keywords':
                $last = $r->gscLastDay();
                // Senza dati Search Console l'elenco delle parole seguite resta leggibile (posizioni null): serve a chi
                // sceglie le parole di una pagina nuova per evitare doppioni e pagine in concorrenza (operazione track).
                $rows = array_map(static fn(array $k): array => [
                    'keyword' => (string)$k['keyword'], 'target' => (string)$k['target'], 'created_at' => (string)($k['created_at'] ?? ''),
                    'created_by' => (string)($k['created_by'] ?? ''), 'position' => $k['position'] ?? null,
                    'prev_position' => $k['prev'] ?? null, 'impressions' => (int)($k['impressions'] ?? 0), 'clicks' => (int)($k['clicks'] ?? 0),
                    'page' => (string)($k['page'] ?? ''), 'series' => $k['series'] ?? [],
                ], $last === null ? $r->keywords() : $r->keywordRanks($last, min(90, $p['days'])));
                return $this->withProperty($this->envelope('search_console', $p, $last === null ? ($rows === [] ? 'empty' : 'partial') : $this->statusFor($rows !== [], $last, $p),
                    ['last_data_date' => $last], [], $rows));
        }
        throw new InvalidArgumentException('rotta non valida');
    }

    /** GA4 dalle tabelle del SEO Manager (raccolta notturna): nessuna chiamata a Google da qui. */
    private function ga4(TpsSeoReport $r, array $p, int $limit, bool $compare, ?array $cmp): array
    {
        $st = $this->pluginJson('ga4-state.json');
        $last = $this->lastDay('ga4_days');
        $connected = ($st['connected'] ?? false) === true;
        if ($last === null && !$connected) {
            return $this->envelope('google_analytics_4', $p, 'not_configured', ['last_data_date' => null,
                'note' => 'GA4 non è collegato al TPS SEO Manager: nessun dato da leggere'], [], []);
        }
        $fresh = ['last_data_date' => $last, 'synced_at' => isset($st['synced_at']) ? str_replace(' ', 'T', (string)$st['synced_at']) . '+00:00' : null,
            'synced_through' => $st['synced_through'] ?? null, 'connected' => $connected,
            'note' => 'Solo visitatori che hanno accettato i cookie statistici. users = somma degli utenti giornalieri. Google elabora i dati in 24-48 ore'];
        if ($last === null) return ['property' => (string)($st['property'] ?? '')] + $this->envelope('google_analytics_4', $p, 'empty', $fresh, [], []);
        $totals = $r->ga4Totals($p['from'], $p['to']) + ['leads' => $r->ga4Leads($p['from'], $p['to'])];
        if ($compare) $totals['previous'] = $r->ga4Totals($p['pfrom'], $p['pto']) + ['leads' => $r->ga4Leads($p['pfrom'], $p['pto'])];
        $daily = [];
        foreach ($r->ga4Daily($p['from'], $p['to']) as $day => $v) $daily[] = ['day' => $day] + $v;
        // completezza misurata sulla raccolta: un giorno senza visite consenzienti non ha righe
        $status = $this->statusFor($daily !== [], max($last, (string)($st['synced_through'] ?? '')), $p);
        return ['property' => (string)($st['property'] ?? '')] + $this->envelope('google_analytics_4', $p, $status, $fresh, $totals, [
            'daily' => $daily,
            'channels' => $r->ga4Top('c', $p['from'], $p['to'], $limit),
            'sources' => $r->ga4Top('s', $p['from'], $p['to'], $limit),
            'landing_pages' => $r->ga4Top('l', $p['from'], $p['to'], $limit),
            'events' => $r->ga4Events($p['from'], $p['to'], $limit),
        ], $cmp);
    }

    /** Aggiunge la proprietà Search Console configurata, per confrontare endpoint e dashboard. */
    private function withProperty(array $body): array
    {
        return $this->property() !== null ? ['property' => $this->property()] + $body : $body;
    }

    private function status(TpsSeoReport $r): array
    {
        $health = $this->pluginJson('health.json');
        $ga4 = $this->pluginJson('ga4-state.json');
        $sources = [
            'server_log' => ['last_data_date' => $this->lastDay('daily')],
            'search_console' => ['last_data_date' => $r->gscLastDay(), 'property' => $this->property()],
            'search_console_indexing' => ['last_data_date' => $this->lastDay('gsc_index', 'checked_at')],
            'site_health' => ['last_data_date' => isset($health['checked_at']) ? substr((string)$health['checked_at'], 0, 10) : null],
            'bing_webmaster' => ['last_data_date' => $this->lastDay('bing_days')],
            'pagespeed_insights' => ['last_data_date' => $this->lastDay('psi', 'run_at')],
            'google_analytics_4' => ['last_data_date' => $this->lastDay('ga4_days'), 'connected' => ($ga4['connected'] ?? false) === true, 'synced_at' => $ga4['synced_at'] ?? null],
        ];
        foreach ($sources as $name => &$s) {
            $s = ['configured' => $s['last_data_date'] !== null] + $s;
        }
        unset($s);
        $runs = [];
        try {
            foreach ($r->runs(10) as $run) {
                $runs[] = ['job' => (string)$run['job'], 'started_at' => (string)$run['started_at'], 'ok' => (bool)(int)$run['ok'],
                    'message' => mb_substr((string)($run['message'] ?? ''), 0, 300)];
            }
        } catch (Throwable) {
        }
        $any = array_filter($sources, static fn(array $s): bool => $s['configured']);
        return $this->envelope(self::siteSlug() . '_analytics', null, $any ? 'complete' : 'not_configured',
            ['note' => 'ultimo giorno con dati per fonte'], ['routes' => self::ROUTES], ['sources' => $sources, 'last_runs' => $runs]);
    }

    /** Query che portano traffico a una pagina, con periodo precedente. */
    private function pageQueries(string $page, array $p, int $limit, int $offset): array
    {
        $t = self::TABLE_PREFIX . 'gsc_rows';
        $stmt = $this->pdo->prepare("SELECT query k, SUM(clicks) clicks, SUM(impressions) impressions, SUM(position*impressions) pw
            FROM $t WHERE day>=? AND day<=? AND page=? GROUP BY query ORDER BY clicks DESC, impressions DESC LIMIT ? OFFSET ?");
        $stmt->bindValue(1, $p['from']); $stmt->bindValue(2, $p['to']); $stmt->bindValue(3, $page);
        $stmt->bindValue(4, $limit, PDO::PARAM_INT); $stmt->bindValue(5, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return [];
        $keys = array_column($rows, 'k');
        $in = implode(',', array_fill(0, count($keys), '?'));
        $prev = [];
        $stmt = $this->pdo->prepare("SELECT query k, SUM(clicks) c, SUM(impressions) i, SUM(position*impressions) pw
            FROM $t WHERE day>=? AND day<=? AND page=? AND query IN ($in) GROUP BY query");
        $stmt->execute(array_merge([$p['pfrom'], $p['pto'], $page], $keys));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $prev[(string)$x['k']] = ['clicks' => (int)$x['c'], 'position' => (int)$x['i'] ? (float)$x['pw'] / (int)$x['i'] : null];
        }
        return array_map(static function (array $x) use ($prev): array {
            $i = (int)$x['impressions'];
            return ['key' => (string)$x['k'], 'clicks' => (int)$x['clicks'], 'impressions' => $i,
                'ctr' => $i ? (int)$x['clicks'] / $i : 0.0, 'position' => $i ? (float)$x['pw'] / $i : 0.0,
                'prev_clicks' => $prev[(string)$x['k']]['clicks'] ?? 0, 'prev_position' => $prev[(string)$x['k']]['position'] ?? null];
        }, $rows);
    }

    /** Converte in numeri i valori numerici restituiti come stringhe da MySQL. */
    private function numRows(array $rows): array
    {
        return array_map(static function (array $row): array {
            foreach ($row as $k => $v) {
                if (is_string($v) && preg_match('/^-?\d+$/D', $v)) $row[$k] = (int)$v;
                elseif (is_string($v) && preg_match('/^-?\d+\.\d+$/D', $v)) $row[$k] = (float)$v;
            }
            return $row;
        }, $rows);
    }
}
