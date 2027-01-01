<?php
declare(strict_types=1);
/**
 * TPS Security — AntiSpam (Cloudflare Turnstile, modalità Managed).
 * Plugin comune TPS, sorgente master: edomea/upakk (tps/plugins/tps-security).
 *
 * API interna per il Core e per tutti i plugin TPS:
 *   $sec = TpsSecurity::forInstall($privateDir, $hosts);   // oppure TpsSecurity::fromCore($env) nel Core TPS
 *   $sec->enabled('smtp');                                   // protezione attiva per il servizio?
 *   $sec->widget('smtp');                                    // HTML del widget da mettere nel modulo
 *   $r = $sec->verify('smtp', $_POST['cf-turnstile-response'] ?? '', $_SERVER['REMOTE_ADDR'] ?? '');
 *   if (!$r->allowed) { ... rifiuta ... }                    // $r->reason: ok|disabled|missing|invalid|replay|hostname|action|unavailable
 *
 * Sicurezza:
 *  - secret key cifrata (XSalsa20-Poly1305) con la chiave dell'installazione (app.key), mai in chiaro su disco;
 *  - validazione lato server obbligatoria (siteverify) per ogni servizio attivo;
 *  - protezione dal riutilizzo: ogni token è accettato una sola volta (impronta SHA-256 registrata 6 minuti, oltre la validità di 300 s);
 *  - hostname del token confrontato con l'elenco dei domini autorizzati, action confrontata con il servizio;
 *  - staging e produzione indipendenti: ogni installazione ha cartella privata, chiave e configurazione proprie.
 */
final class TpsSecurity
{
    public const VERSION = '1.2.0';
    public const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    public const ORIGIN = 'https://challenges.cloudflare.com';
    /** Servizi proteggibili singolarmente e comportamento se Cloudflare non risponde (allow = lascia passare e registra). */
    public const SERVICES = [
        'login'             => ['label' => 'Accesso (login)',              'on_unavailable' => 'allow'],
        'password_recovery' => ['label' => 'Recupero password',            'on_unavailable' => 'allow'],
        'registration'      => ['label' => 'Registrazione e attivazione',  'on_unavailable' => 'deny'],
        'contact'           => ['label' => 'Form di contatto',             'on_unavailable' => 'deny'],
        'smtp'              => ['label' => 'Invii email da moduli (SMTP)', 'on_unavailable' => 'deny'],
        'newsletter'        => ['label' => 'Iscrizione newsletter',        'on_unavailable' => 'deny'],
    ];
    private const CONFIG_FILE = 'tps-security.enc';
    private const REPLAY_FILE = 'tps-security-replay.sqlite';
    private const REPLAY_TTL = 360;

    private ?array $config = null;
    /** @var callable(string,string,array,string):array{status:int,body:string} */
    private $http;

    /**
     * @param string   $privateDir cartella privata dell'installazione (fuori dal webroot), con app.key 0600
     * @param string[] $hosts      host di questa installazione (usati se l'elenco domini della configurazione è vuoto)
     */
    private function __construct(private string $privateDir, private array $hosts, ?callable $http = null)
    {
        $real = realpath($privateDir);
        if ($real === false || !is_dir($real)) throw new RuntimeException('tps-security: cartella privata non valida');
        $this->privateDir = $real;
        $this->hosts = array_values(array_unique(array_map('strtolower', $hosts)));
        $this->http = $http ?? [self::class, 'httpPost'];
    }

    public static function forInstall(string $privateDir, array $hosts, ?callable $http = null): self
    {
        return new self($privateDir, $hosts, $http);
    }

    /** Nel TPS Core: cartella privata e host dell'ambiente (production / staging). */
    public static function fromCore(string $env, ?callable $http = null): self
    {
        if (!function_exists('webCorePrivateDir')) throw new RuntimeException('tps-security: TPS Core non caricato');
        return new self(webCorePrivateDir($env), [webCoreHost($env)], $http);
    }

    // ---------------------------------------------------------------- configurazione

    /** @return array{site_key:string,secret:string,domains:string[],services:array<string,bool>,verified_at:string,updated_at:string} */
    public function config(): array
    {
        if ($this->config !== null) return $this->config;
        $empty = ['site_key' => '', 'secret' => '', 'domains' => [], 'services' => [], 'verified_at' => '', 'updated_at' => ''];
        $p = $this->privateDir . '/' . self::CONFIG_FILE;
        if (!file_exists($p)) return $this->config = $empty;
        $raw = $this->readPrivate($p);
        $c = json_decode($this->unseal($raw), true, 8, JSON_THROW_ON_ERROR);
        return $this->config = array_merge($empty, is_array($c) ? $c : []);
    }

    public function ready(): bool
    {
        $c = $this->config();
        return $c['site_key'] !== '' && $c['secret'] !== '';
    }

    public function enabled(string $service): bool
    {
        self::assertService($service);
        return $this->ready() && !empty($this->config()['services'][$service]);
    }

    /**
     * Servizi che hanno davvero un modulo collegato in questo sito (`antispam_services` in backend/site.php; senza = tutti).
     * @return string[]
     */
    public static function connected(): array
    {
        $all = array_keys(self::SERVICES);
        $site = function_exists('webCoreSiteDefinition') ? (webCoreSiteDefinition()['antispam_services'] ?? null) : null;
        return is_array($site) ? array_values(array_intersect($all, $site)) : $all;
    }

    /** Domini accettati come hostname del token: elenco configurato, altrimenti gli host dell'installazione. */
    public function domains(): array
    {
        $d = $this->config()['domains'];
        return $d ? $d : $this->hosts;
    }

    /**
     * Salvataggio unico del pannello: chiavi, domini e servizi.
     * Le protezioni nuove si accendono solo se il token di prova è valido con le chiavi e i domini inviati, così un errore
     * non può chiudere fuori nessuno. Se la verifica non riesce: con protezioni attive non cambia nulla, altrimenti
     * restano salvati chiavi e domini, a protezioni spente.
     * @param string|null $secret null = mantieni quella salvata
     * @param array<string,bool> $services
     * @return TpsSecurityResult reason "ok" = verificato; "disabled" = salvato senza bisogno di verifica; altrimenti errore
     */
    public function save(string $siteKey, ?string $secret, array $domains, array $services, string $testToken, string $ip): TpsSecurityResult
    {
        $old = $this->config();
        $secret ??= $old['secret'];
        if (!self::validSiteKey($siteKey) || !self::validSecret($secret)) throw new InvalidArgumentException('chiavi Turnstile non valide');
        $new = $old;
        $new['site_key'] = $siteKey;
        $new['secret'] = $secret;
        $new['domains'] = self::normalizeDomains($domains);
        $new['services'] = [];
        foreach (self::SERVICES as $name => $_) $new['services'][$name] = !empty($services[$name]);
        $sameKeys = $siteKey === $old['site_key'] && $secret === $old['secret'];
        if (!$sameKeys) $new['verified_at'] = '';
        $wanted = array_filter($new['services']);
        $active = array_filter($old['services']);
        // Niente da provare: nessun servizio scelto, oppure solo servizi già attivi con le stesse chiavi e gli stessi domini.
        if (!$wanted || ($sameKeys && $new['domains'] === $old['domains'] && !array_diff_key($wanted, $active))) {
            $this->write($new);
            return new TpsSecurityResult(true, 'disabled');
        }
        $this->config = $new; // la verifica usa le chiavi e i domini inviati, non ancora scritti
        try { $r = $this->siteverify($testToken, $ip, 'tps_security_test'); } finally { $this->config = $old; }
        if ($r->allowed) {
            $new['verified_at'] = gmdate('Y-m-d H:i');
            $this->write($new);
        } elseif (!$active) {
            $new['services'] = [];
            $new['verified_at'] = '';
            $this->write($new);
        }
        return $r;
    }

    /**
     * Salva chiavi e domini. Salvare nuove chiavi spegne tutte le protezioni: si riattivano con activate() dopo una verifica riuscita.
     * @param string|null $secret null = mantieni quella salvata
     */
    public function saveKeys(string $siteKey, ?string $secret, array $domains): void
    {
        $c = $this->config();
        $secret ??= $c['secret'];
        if (!self::validSiteKey($siteKey) || !self::validSecret($secret)) throw new InvalidArgumentException('tps-security: chiavi Turnstile non valide');
        $domains = self::normalizeDomains($domains);
        $changed = $siteKey !== $c['site_key'] || $secret !== $c['secret'];
        $c['site_key'] = $siteKey;
        $c['secret'] = $secret;
        $c['domains'] = $domains;
        if ($changed) { $c['services'] = []; $c['verified_at'] = ''; }
        $this->write($c);
    }

    /**
     * Attiva i servizi scelti solo se il token di prova (widget del pannello, action "tps_security_test") è valido:
     * così chiavi o domini sbagliati non possono chiudere fuori nessuno.
     * @param array<string,bool> $services
     */
    public function activate(array $services, string $testToken, string $ip): TpsSecurityResult
    {
        if (!$this->ready()) return new TpsSecurityResult(false, 'missing');
        $r = $this->siteverify($testToken, $ip, 'tps_security_test');
        if (!$r->allowed) return $r;
        $c = $this->config();
        $c['services'] = [];
        foreach (self::SERVICES as $name => $_) $c['services'][$name] = !empty($services[$name]);
        $c['verified_at'] = gmdate('Y-m-d H:i');
        $this->write($c);
        return $r;
    }

    public function disableAll(): void
    {
        $c = $this->config();
        $c['services'] = [];
        $this->write($c);
    }

    // ---------------------------------------------------------------- verifica

    /** Validazione lato server di un token per un servizio. Servizio non attivo → consentito (reason "disabled"). */
    public function verify(string $service, string $token, string $ip): TpsSecurityResult
    {
        self::assertService($service);
        if (!$this->enabled($service)) return new TpsSecurityResult(true, 'disabled');
        $r = $this->siteverify($token, $ip, $service);
        if ($r->reason === 'unavailable' && self::SERVICES[$service]['on_unavailable'] === 'allow') return new TpsSecurityResult(true, 'unavailable');
        return $r;
    }

    private function siteverify(string $token, string $ip, string $action): TpsSecurityResult
    {
        $token = trim($token);
        if ($token === '') return new TpsSecurityResult(false, 'missing');
        if (strlen($token) > 2048) return new TpsSecurityResult(false, 'invalid');
        // Riutilizzo: il token viene "consumato" prima di interpellare Cloudflare, quindi anche due invii simultanei non passano.
        if (!$this->consume($token)) return new TpsSecurityResult(false, 'replay');
        $c = $this->config();
        try {
            $resp = ($this->http)(self::VERIFY_URL, [
                'secret' => $c['secret'], 'response' => $token,
                'remoteip' => filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '',
                'idempotency_key' => self::uuid(),
            ]);
        } catch (Throwable) {
            return new TpsSecurityResult(false, 'unavailable');
        }
        if (($resp['status'] ?? 0) === 0 || ($resp['status'] ?? 0) >= 500) return new TpsSecurityResult(false, 'unavailable');
        $j = json_decode((string)($resp['body'] ?? ''), true);
        if (!is_array($j)) return new TpsSecurityResult(false, 'unavailable');
        $codes = array_values(array_filter((array)($j['error-codes'] ?? []), 'is_string'));
        if (($j['success'] ?? false) !== true) return new TpsSecurityResult(false, in_array('timeout-or-duplicate', $codes, true) ? 'replay' : 'invalid', $codes);
        $test = self::isTestKey($c['site_key']);
        if (!$test) {
            $host = strtolower((string)($j['hostname'] ?? ''));
            if ($host === '' || !in_array($host, $this->domains(), true)) return new TpsSecurityResult(false, 'hostname', $codes);
            if (($j['action'] ?? '') !== $action) return new TpsSecurityResult(false, 'action', $codes);
        }
        return new TpsSecurityResult(true, 'ok', $codes);
    }

    /** true se il token non era mai stato visto (e lo registra); false se è un riutilizzo. */
    private function consume(string $token): bool
    {
        $hash = hash('sha256', $token);
        $now = time();
        $db = $this->replayDb();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->prepare('DELETE FROM used WHERE expires < ?')->execute([$now]);
            $q = $db->prepare('INSERT OR IGNORE INTO used (hash, expires) VALUES (?, ?)');
            $q->execute([$hash, $now + self::REPLAY_TTL]);
            $fresh = $q->rowCount() === 1;
            $db->exec('COMMIT');
            return $fresh;
        } catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
    }

    private function replayDb(): PDO
    {
        $p = $this->privateDir . '/' . self::REPLAY_FILE;
        $new = !file_exists($p);
        $db = new PDO('sqlite:' . $p, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
        if ($new) @chmod($p, 0600);
        $db->exec('CREATE TABLE IF NOT EXISTS used (hash TEXT PRIMARY KEY, expires INTEGER NOT NULL)');
        return $db;
    }

    // ---------------------------------------------------------------- interfaccia

    /** HTML del widget Managed per il servizio (vuoto se la protezione non è attiva). Il token arriva in "cf-turnstile-response". */
    public function widget(string $service, bool $force = false): string
    {
        if ($service === 'tps_security_test') $force = true; else self::assertService($service);
        $action = $service;
        if (!$this->ready() || (!$force && !$this->enabled($service))) return '';
        $k = htmlspecialchars($this->config()['site_key'], ENT_QUOTES, 'UTF-8');
        return '<div class="cf-turnstile" data-sitekey="' . $k . '" data-action="' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8') . '" data-appearance="always" data-theme="auto" data-size="flexible"></div>'
            . '<script src="' . self::ORIGIN . '/turnstile/v0/api.js" async defer></script>';
    }

    /** Sorgenti da aggiungere alla Content-Security-Policy dove compare il widget. */
    public static function cspSources(): array
    {
        return ['script-src' => self::ORIGIN, 'frame-src' => self::ORIGIN, 'connect-src' => self::ORIGIN];
    }

    /** Site key pubblica, per i moduli che caricano il widget da JavaScript (null se il servizio non è protetto). */
    public function publicSiteKey(string $service): ?string
    {
        return $this->enabled($service) ? $this->config()['site_key'] : null;
    }

    // ---------------------------------------------------------------- utilità

    public static function validSiteKey(string $k): bool { return (bool)preg_match('/^[0-9]x[A-Za-z0-9_-]{10,60}$/D', $k); }
    public static function validSecret(string $k): bool { return (bool)preg_match('/^[0-9]x[A-Za-z0-9_-]{20,80}$/D', $k); }
    /** Chiavi di prova pubbliche di Cloudflare (1x…): non riportano hostname/action reali. */
    public static function isTestKey(string $siteKey): bool { return str_starts_with($siteKey, '1x0000000000') || str_starts_with($siteKey, '2x0000000000') || str_starts_with($siteKey, '3x0000000000'); }

    public static function normalizeDomains(array $domains): array
    {
        $out = [];
        foreach ($domains as $d) {
            $d = strtolower(trim((string)$d));
            if ($d === '') continue;
            if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $d)) throw new InvalidArgumentException('tps-security: dominio non valido: ' . $d);
            $out[$d] = true;
        }
        if (count($out) > 20) throw new InvalidArgumentException('tps-security: massimo 20 domini');
        return array_keys($out);
    }

    private static function assertService(string $service): void
    {
        if (!isset(self::SERVICES[$service])) throw new InvalidArgumentException('tps-security: servizio sconosciuto ' . $service);
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** @return array{status:int,body:string} */
    public static function httpPost(string $url, array $fields): array
    {
        $h = curl_init($url);
        curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded']]);
        $body = curl_exec($h); $status = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE); $err = curl_errno($h); curl_close($h);
        if ($body === false || $err) throw new RuntimeException('tps-security: Cloudflare non raggiungibile');
        return ['status' => $status, 'body' => (string)$body];
    }

    private function key(): string
    {
        $raw = $this->readPrivate($this->privateDir . '/app.key');
        if (strlen($raw) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) return $raw;
        $k = base64_decode(trim($raw), true);
        if (!is_string($k) || strlen($k) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) throw new RuntimeException('tps-security: chiave d\'installazione non valida');
        return $k;
    }

    private function readPrivate(string $p): string
    {
        clearstatcache(true, $p);
        if (is_link($p) || !is_file($p) || (fileperms($p) & 0777) !== 0600) throw new RuntimeException('tps-security: file privato non sicuro ' . basename($p));
        $v = file_get_contents($p);
        if (!is_string($v)) throw new RuntimeException('tps-security: lettura ' . basename($p));
        return $v;
    }

    private function seal(string $plain): string
    {
        $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($n . sodium_crypto_secretbox($plain, $n, $this->key()));
    }

    private function unseal(string $sealed): string
    {
        $v = base64_decode($sealed, true);
        if ($v === false || strlen($v) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) throw new RuntimeException('tps-security: configurazione illeggibile');
        $p = sodium_crypto_secretbox_open(substr($v, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($v, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key());
        if ($p === false) throw new RuntimeException('tps-security: configurazione illeggibile');
        return $p;
    }

    private function write(array $c): void
    {
        $c['updated_at'] = gmdate('Y-m-d H:i');
        $path = $this->privateDir . '/' . self::CONFIG_FILE;
        $tmp = $this->privateDir . '/.' . self::CONFIG_FILE . '-' . bin2hex(random_bytes(8)) . '.tmp';
        $fp = fopen($tmp, 'xb');
        if (!$fp) throw new RuntimeException('tps-security: scrittura');
        try {
            chmod($tmp, 0600);
            $data = $this->seal(json_encode($c, JSON_THROW_ON_ERROR));
            if (fwrite($fp, $data) !== strlen($data) || !fflush($fp)) throw new RuntimeException('tps-security: scrittura');
        } finally { fclose($fp); }
        if (!rename($tmp, $path)) { @unlink($tmp); throw new RuntimeException('tps-security: scrittura'); }
        $this->config = array_merge(['site_key' => '', 'secret' => '', 'domains' => [], 'services' => [], 'verified_at' => ''], $c);
    }
}

/** Esito di una verifica: allowed decide, reason spiega (ok|disabled|missing|invalid|replay|hostname|action|unavailable). */
final class TpsSecurityResult
{
    /** @param string[] $errorCodes codici restituiti da Cloudflare */
    public function __construct(public readonly bool $allowed, public readonly string $reason, public readonly array $errorCodes = []) {}
}
