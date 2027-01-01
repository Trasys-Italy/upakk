<?php
declare(strict_types=1);
/**
 * TPS SEO Manager — Google Search Console (API gratuita) con account di servizio.
 * Il titolare crea l'account di servizio e lo aggiunge come utente della proprietà con permesso "Limitato" (sola lettura).
 * Ambito OAuth: webmasters.readonly. Nessuna libreria: JWT firmato RS256 con OpenSSL, HTTP con cURL (iniettabile nei test).
 */
final class TpsSeoGsc
{
    public const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';
    private const API = 'https://searchconsole.googleapis.com';
    private ?string $token = null;

    /**
     * @param array{client_email:string,private_key:string,token_uri?:string} $key
     * @param callable(string,string,array,string):array{0:int,1:string} $http (metodo, url, intestazioni, corpo) → [stato, corpo]
     */
    public function __construct(private readonly array $key, private readonly string $property, private readonly mixed $http, private readonly string $scope = self::SCOPE) {}

    /** Valida il JSON della chiave dell'account di servizio. @return array{client_email:string,private_key:string,token_uri:string} */
    public static function parseKey(string $json): array
    {
        $k = json_decode($json, true);
        if (!is_array($k) || ($k['type'] ?? '') !== 'service_account') throw new InvalidArgumentException('Non è il file JSON di un account di servizio Google.');
        if (!filter_var($k['client_email'] ?? '', FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('client_email mancante.');
        if (!is_string($k['private_key'] ?? null) || !openssl_pkey_get_private($k['private_key'])) throw new InvalidArgumentException('Chiave privata non valida.');
        $uri = (string)($k['token_uri'] ?? 'https://oauth2.googleapis.com/token');
        if (!preg_match('#^https://oauth2\.googleapis\.com/token$|^https://accounts\.google\.com/o/oauth2/token$#', $uri)) throw new InvalidArgumentException('token_uri non previsto.');
        return ['client_email' => $k['client_email'], 'private_key' => $k['private_key'], 'token_uri' => $uri];
    }

    public static function b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

    /** JWT firmato per lo scambio con il token di accesso. */
    public function assertion(int $now): string
    {
        $h = self::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $c = self::b64(json_encode(['iss' => $this->key['client_email'], 'scope' => $this->scope, 'aud' => $this->key['token_uri'] ?? 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600]));
        if (!openssl_sign("$h.$c", $sig, $this->key['private_key'], OPENSSL_ALGO_SHA256)) throw new RuntimeException('firma non riuscita');
        return "$h.$c." . self::b64($sig);
    }

    /** OAuth Web Server: client, redirect e token limitati alla proprietà autorizzata. */
    public static function oauthClient(string $json, string $redirect): array
    {
        $j = json_decode($json, true);
        $w = $j['web'] ?? null;
        if (!is_array($w) || !is_string($w['client_id'] ?? null) || !preg_match('/^[a-zA-Z0-9._-]+\.apps\.googleusercontent\.com$/D', $w['client_id'])
            || !is_string($w['client_secret'] ?? null) || strlen($w['client_secret']) < 10 || strlen($w['client_secret']) > 512
            || !is_array($w['redirect_uris'] ?? null) || !in_array($redirect, $w['redirect_uris'], true)) {
            throw new InvalidArgumentException('JSON del client OAuth Web non valido o URI di reindirizzamento non registrato.');
        }
        return ['client_id' => $w['client_id'], 'client_secret' => $w['client_secret']];
    }

    public static function oauthStart(array $client, string $redirect, string $property, int $now, string $scope = self::SCOPE): array
    {
        $state = self::b64(random_bytes(32));
        $verifier = self::b64(random_bytes(32));
        $url = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $client['client_id'], 'redirect_uri' => $redirect, 'response_type' => 'code', 'scope' => $scope,
            'access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'false', 'state' => $state,
            'code_challenge' => self::b64(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256'
        ], '', '&', PHP_QUERY_RFC3986);
        return ['state' => $state, 'verifier' => $verifier, 'property' => $property, 'redirect' => $redirect, 'expires' => $now + 600, 'url' => $url];
    }

    public static function oauthExchange(array $client, array $pending, string $state, string $code, int $now, callable $http, string $scope = self::SCOPE): array
    {
        if (($pending['expires'] ?? 0) < $now || !is_string($pending['state'] ?? null) || !hash_equals($pending['state'], $state)
            || $code === '' || strlen($code) > 4096) throw new RuntimeException('Sessione OAuth non valida o scaduta. Ripeti il collegamento.');
        [$status, $raw] = $http('POST', 'https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $client['client_id'],
                'client_secret' => $client['client_secret'], 'redirect_uri' => $pending['redirect'], 'code_verifier' => $pending['verifier']]));
        $j = json_decode($raw, true);
        if ($status !== 200 || !is_string($j['refresh_token'] ?? null) || $j['refresh_token'] === ''
            || !is_string($j['access_token'] ?? null) || !in_array($scope, explode(' ', (string)($j['scope'] ?? '')), true))
            throw new RuntimeException('Google non ha restituito un consenso offline in sola lettura (HTTP ' . $status . '). Ripeti il consenso.');
        return $client + ['type' => 'oauth_user', 'refresh_token' => $j['refresh_token'], 'property' => $pending['property']];
    }

    public function propertyPermission(): string
    {
        $j = $this->call('GET', '/webmasters/v3/sites/' . rawurlencode($this->property));
        if (($j['siteUrl'] ?? '') !== $this->property || !in_array($j['permissionLevel'] ?? '', ['siteOwner', 'siteFullUser', 'siteRestrictedUser'], true))
            throw new RuntimeException('La proprietà selezionata non è accessibile.');
        return $j['permissionLevel'];
    }

    /** Token di accesso per l'ambito richiesto (usato anche da Google Analytics 4, src/Ga4.php). */
    public function accessToken(): string
    {
        if ($this->token !== null) return $this->token;
        if (($this->key['type'] ?? '') === 'oauth_user') {
            [$status, $raw] = ($this->http)('POST', 'https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query(['grant_type' => 'refresh_token', 'client_id' => $this->key['client_id'], 'client_secret' => $this->key['client_secret'], 'refresh_token' => $this->key['refresh_token']]));
            $j = json_decode($raw, true);
            if ($status !== 200 || !is_string($j['access_token'] ?? null) || $j['access_token'] === '')
                throw new RuntimeException('Rinnovo OAuth Google non riuscito (HTTP ' . $status . '). Verifica il consenso nel pannello tecnico.');
            return $this->token = $j['access_token'];
        }
        [$code, $body] = ($this->http)('POST', $this->key['token_uri'] ?? 'https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $this->assertion(time())]));
        $j = json_decode($body, true);
        if ($code !== 200 || !is_string($j['access_token'] ?? null)) throw new RuntimeException('Accesso a Google non riuscito: ' . self::err($j, $code));
        return $this->token = $j['access_token'];
    }

    private static function err(mixed $j, int $code): string
    {
        $m = is_array($j) ? ($j['error']['message'] ?? $j['error_description'] ?? (is_string($j['error'] ?? null) ? $j['error'] : '')) : '';
        return 'HTTP ' . $code . ($m !== '' ? ' — ' . mb_substr((string)$m, 0, 200) : '');
    }

    private function call(string $method, string $path, ?array $body = null): array
    {
        [$code, $raw] = ($this->http)($method, self::API . $path, ['Authorization: Bearer ' . $this->accessToken(), 'Content-Type: application/json'], $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES));
        $j = json_decode($raw, true);
        if ($code !== 200 || !is_array($j)) throw new RuntimeException('Search Console: ' . self::err($j, $code));
        return $j;
    }

    /** Proprietà visibili all'account di servizio. @return array<string,string> siteUrl => permesso */
    public function sites(): array
    {
        $out = [];
        foreach ($this->call('GET', '/webmasters/v3/sites')['siteEntry'] ?? [] as $s) $out[(string)$s['siteUrl']] = (string)$s['permissionLevel'];
        return $out;
    }

    /** @return list<array{keys:list<string>,clicks:float,impressions:float,ctr:float,position:float}> */
    public function query(string $start, string $end, array $dimensions, int $rowLimit = 25000, int $startRow = 0): array
    {
        $j = $this->call('POST', '/webmasters/v3/sites/' . rawurlencode($this->property) . '/searchAnalytics/query',
            ['startDate' => $start, 'endDate' => $end, 'dimensions' => $dimensions, 'rowLimit' => $rowLimit, 'startRow' => $startRow, 'dataState' => 'all', 'type' => 'web']);
        return $j['rows'] ?? [];
    }

    /** Tutte le righe, a pagine da 25.000 (massimo 4 pagine). */
    public function queryAll(string $start, string $end, array $dimensions): array
    {
        $all = [];
        for ($i = 0; $i < 4; $i++) {
            $rows = $this->query($start, $end, $dimensions, 25000, $i * 25000);
            array_push($all, ...$rows);
            if (count($rows) < 25000) break;
        }
        return $all;
    }

    /** Stato di indicizzazione di un indirizzo (URL Inspection API, 2.000 al giorno per proprietà). */
    public function inspect(string $url): array
    {
        $j = $this->call('POST', '/v1/urlInspection/index:inspect', ['inspectionUrl' => $url, 'siteUrl' => $this->property, 'languageCode' => 'it-IT']);
        $r = $j['inspectionResult']['indexStatusResult'] ?? [];
        return ['verdict' => (string)($r['verdict'] ?? 'VERDICT_UNSPECIFIED'), 'coverage' => (string)($r['coverageState'] ?? ''),
            'last_crawl' => (string)($r['lastCrawlTime'] ?? ''), 'google_canonical' => (string)($r['googleCanonical'] ?? '')];
    }

    /**
     * Sincronizza i dati di ricerca dal giorno $from a $to (inclusi): totali, ricerca+pagina, paese, dispositivo.
     * I giorni del periodo vengono sostituiti (Google aggiorna gli ultimi giorni).
     * @return array{days:int,rows:int}
     */
    public function sync(TpsSeoDb $db, string $from, string $to): array
    {
        $days = $this->query($from, $to, ['date']);
        $rows = $this->queryAll($from, $to, ['date', 'query', 'page']);
        $dims = ['country' => $this->query($from, $to, ['date', 'country']), 'device' => $this->query($from, $to, ['date', 'device'])];
        $db->pdo->beginTransaction();
        try {
            foreach (['gsc_days', 'gsc_rows', 'gsc_dims'] as $t) $db->exec('DELETE FROM ' . $db->t($t) . ' WHERE day>=? AND day<=?', [$from, $to]);
            foreach ($days as $r) $db->put('gsc_days', ['day' => $r['keys'][0]], ['clicks' => (int)$r['clicks'], 'impressions' => (int)$r['impressions'], 'position' => round((float)$r['position'], 2)]);
            $ins = $db->pdo->prepare('INSERT INTO ' . $db->t('gsc_rows') . ' (day,query,page,clicks,impressions,position) VALUES (?,?,?,?,?,?)');
            foreach ($rows as $r) $ins->execute([$r['keys'][0], mb_substr(mb_strtolower($r['keys'][1]), 0, 255), mb_substr($r['keys'][2], 0, 400), (int)$r['clicks'], (int)$r['impressions'], round((float)$r['position'], 2)]);
            foreach ($dims as $dim => $list) foreach ($list as $r) {
                $db->put('gsc_dims', ['day' => $r['keys'][0], 'dim' => $dim, 'val' => mb_substr(strtolower($r['keys'][1]), 0, 20)], ['clicks' => (int)$r['clicks'], 'impressions' => (int)$r['impressions'], 'position' => round((float)$r['position'], 2)]);
            }
            $db->pdo->commit();
        } catch (Throwable $e) { $db->pdo->rollBack(); throw $e; }
        return ['days' => count($days), 'rows' => count($rows)];
    }

    /** Trasporto HTTP reale (solo https, timeout, niente redirect). */
    public static function curl(): callable
    {
        return static function (string $method, string $url, array $headers, string $body): array {
            if (!str_starts_with($url, 'https://')) throw new RuntimeException('solo https');
            $c = curl_init($url);
            curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
            if ($method !== 'GET') curl_setopt($c, CURLOPT_POSTFIELDS, $body);
            $out = curl_exec($c);
            $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            $err = curl_error($c);
            curl_close($c);
            if ($out === false) throw new RuntimeException('rete: ' . $err);
            return [$code, (string)$out];
        };
    }
}
