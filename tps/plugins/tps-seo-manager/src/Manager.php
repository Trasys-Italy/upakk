<?php
declare(strict_types=1);
/**
 * TPS SEO Manager — impostazioni, segreti e lavori (log del server, Search Console, indicizzazione, salute del sito).
 * File nella cartella privata del plugin (fuori dal sito, 0600):
 *   settings.json  impostazioni non segrete
 *   gsc.key.enc    JSON dell'account di servizio Google, cifrato (chiave derivata da app.key del Core)
 *   ga4.key.enc    collegamento a Google Analytics 4 (OAuth o account di servizio, sola lettura), cifrato
 *   ga4-state.json proprietà GA4 collegata, ultimo aggiornamento e quota residua (nessun segreto)
 *   log-state.json posizione di lettura del log
 *   health.json    ultimo controllo della salute del sito
 *   salts/         sali del giorno per i visitatori unici (cancellati dopo due giorni)
 */
final class TpsSeoManager
{
    /** Versione delle regole di conteggio del traffico: se cambia, i conteggi si ricalcolano dal log. */
    public const TRAFFIC_VERSION = 2;

    public const DEFAULTS = ['host' => '', 'log_path' => '', 'timezone' => 'Europe/Rome', 'docroot' => '', 'property' => '', 'langs' => '', 'inspect_per_day' => 40,
        'bing_site' => '', 'indexnow_key' => '', 'psi_pages' => 8,
        'ga4_property' => '', 'ga4_tag_id' => '', 'ga4_tag_on' => false];

    /** Fonti con chiave segreta (file cifrati nella cartella privata). */
    public const SECRETS = ['gsc' => 'gsc.key.enc', 'gsc_oauth' => 'gsc.oauth.enc', 'gsc_oauth_pending' => 'gsc.oauth.pending.enc', 'bing' => 'bing.key.enc', 'psi' => 'psi.key.enc',
        'ga4' => 'ga4.key.enc', 'ga4_oauth_pending' => 'ga4.oauth.pending.enc'];

    /** @var callable */ private $http;

    public function __construct(public readonly TpsSeoDb $db, public readonly string $dataDir, private readonly string $pluginDir, ?callable $http = null)
    {
        $this->http = $http ?? TpsSeoGsc::curl();
        if (!is_dir($dataDir) && !mkdir($dataDir, 0700, true) && !is_dir($dataDir)) throw new RuntimeException('cartella dati del plugin');
        // Dentro una transazione altrui (operazione "track" delle richieste all'editor) niente CREATE/ALTER: su MySQL ogni
        // comando DDL chiude la transazione con un commit implicito (incidente 22/12/2026). Le tabelle mancanti si creano
        // alla prossima costruzione fuori transazione (pannello, cron); track usa solo la tabella keywords dello schema 1.
        if ($db->pdo->inTransaction()) return;
        if (!is_file($dataDir . '/schema-2')) {
            TpsSeoDb::ensure2($db->pdo, fn(string $n) => $db->t($n));
            @file_put_contents($dataDir . '/schema-2', gmdate('c'));
        }
        // schema 3 verificato con un marcatore proprio: su Trasys il file schema-3 esisteva già per tabelle di una variante locale
        if (!is_file($dataDir . '/schema-3-hits') && !$db->pdo->inTransaction()) {
            TpsSeoDb::ensure3($db->pdo, fn(string $n) => $db->t($n));
            @file_put_contents($dataDir . '/schema-3-hits', gmdate('c'));
        }
        if (!is_file($dataDir . '/schema-4')) {
            TpsSeoDb::ensure4($db->pdo, fn(string $n) => $db->t($n));
            @file_put_contents($dataDir . '/schema-4', gmdate('c'));
        }
        // Mai CREATE dentro una transazione altrui: su MySQL la chiuderebbe con un commit implicito (vedi PR #168)
        if (!is_file($dataDir . '/schema-5') && !$db->pdo->inTransaction()) {
            TpsSeoDb::ensure5($db->pdo, fn(string $n) => $db->t($n));
            @file_put_contents($dataDir . '/schema-5', gmdate('c'));
        }
    }

    // ------------------------------------------------------------------ impostazioni

    public function settings(): array
    {
        $f = $this->dataDir . '/settings.json';
        $s = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
        $s = array_replace(self::DEFAULTS, is_array($s) ? $s : []);
        if ($s['host'] === '') $s['host'] = self::detectHost();
        if ($s['langs'] === '') $s['langs'] = self::siteLangs();
        if ($s['docroot'] === '') $s['docroot'] = dirname($this->pluginDir, 3); // backend/plugins/<id> → cartella del sito
        if ($s['property'] === '' && $s['host'] !== '') $s['property'] = 'sc-domain:' . preg_replace('/^www\./', '', $s['host']);
        if ($s['bing_site'] === '' && $s['host'] !== '') $s['bing_site'] = 'https://' . $s['host'] . '/';
        if (is_dir($s['docroot']) && !TpsSeoIndexNow::keyFileOk($s['docroot'], (string)$s['indexnow_key'])) {
            // Chiave IndexNow pubblicata con il sito: file <32 esadecimali>.txt che contiene il proprio nome.
            // Il file pubblicato è la prova di proprietà: si adotta anche se nel pannello resta una chiave
            // precedente il cui file manca o non è valido. Una chiave configurata con il suo file valido resta quella.
            foreach (glob(rtrim($s['docroot'], '/') . '/*.txt') ?: [] as $f) {
                $k = basename($f, '.txt');
                if (preg_match('/^[a-f0-9]{32}$/D', $k) && trim((string)file_get_contents($f)) === $k) { $s['indexnow_key'] = $k; break; }
            }
        }
        return $s;
    }

    public function saveSettings(array $in): void
    {
        $cur = is_file($this->dataDir . '/settings.json') ? (array)json_decode((string)file_get_contents($this->dataDir . '/settings.json'), true) : [];
        $clean = [];
        if (isset($in['host'])) { $h = strtolower(trim((string)$in['host'])); if ($h !== '' && !preg_match('/^[a-z0-9.-]{3,190}$/D', $h)) throw new InvalidArgumentException('Host non valido.'); $clean['host'] = $h; }
        if (isset($in['log_path'])) { $p = trim((string)$in['log_path']); if ($p !== '' && (!str_starts_with($p, '/') || str_contains($p, '..'))) throw new InvalidArgumentException('Percorso del log non valido.'); $clean['log_path'] = $p; }
        if (isset($in['timezone'])) { $tz = trim((string)$in['timezone']); if (!in_array($tz, timezone_identifiers_list(), true)) throw new InvalidArgumentException('Fuso orario non valido.'); $clean['timezone'] = $tz; }
        if (isset($in['docroot'])) { $d = trim((string)$in['docroot']); if ($d !== '' && (!str_starts_with($d, '/') || str_contains($d, '..') || !is_dir($d))) throw new InvalidArgumentException('Cartella del sito non valida.'); $clean['docroot'] = $d; }
        if (isset($in['property'])) { $p = trim((string)$in['property']); if ($p !== '' && !preg_match('#^(sc-domain:[a-z0-9.-]+|https://[a-z0-9.-]+/)$#D', $p)) throw new InvalidArgumentException('Proprietà non valida: sc-domain:dominio oppure https://host/.'); $clean['property'] = $p; }
        if (isset($in['langs'])) { $l = strtolower(preg_replace('/\s+/', '', (string)$in['langs'])); if (!preg_match('/^[a-z]{2}(,[a-z]{2}){0,9}$/D', $l)) throw new InvalidArgumentException('Lingue non valide.'); $clean['langs'] = $l; }
        if (isset($in['inspect_per_day'])) $clean['inspect_per_day'] = max(0, min(500, (int)$in['inspect_per_day']));
        if (isset($in['bing_site'])) { $b = trim((string)$in['bing_site']); if ($b !== '' && !preg_match('#^https?://[a-z0-9.-]+/$#D', $b)) throw new InvalidArgumentException('Sito Bing non valido: https://host/'); $clean['bing_site'] = $b; }
        if (isset($in['indexnow_key'])) { $k = trim((string)$in['indexnow_key']); if ($k !== '' && !TpsSeoIndexNow::validKey($k)) throw new InvalidArgumentException('Chiave IndexNow non valida (8–128 lettere, cifre o trattini).'); $clean['indexnow_key'] = $k; }
        if (isset($in['psi_pages'])) $clean['psi_pages'] = max(1, min(20, (int)$in['psi_pages']));
        if (isset($in['ga4_property'])) $clean['ga4_property'] = TpsSeoGa4::propertyId((string)$in['ga4_property']);
        if (isset($in['ga4_tag_id'])) $clean['ga4_tag_id'] = TpsSeoGa4::tagId((string)$in['ga4_tag_id']);
        if (isset($in['ga4_tag_on'])) $clean['ga4_tag_on'] = $in['ga4_tag_on'] === true;
        $this->writeJson('settings.json', array_replace($cur, $clean));
    }

    /** Lingue del sito dalla definizione del progetto (backend/site.php, chiave facoltativa "langs"). */
    public static function siteLangs(): string
    {
        try { $l = function_exists('webCoreSiteDefinition') ? (webCoreSiteDefinition()['langs'] ?? '') : ''; } catch (Throwable) { $l = ''; }
        return is_string($l) && preg_match('/^[a-z]{2}(,[a-z]{2}){0,9}$/D', $l) ? $l : 'it,en,pl';
    }

    public static function detectHost(): string
    {
        if (defined('WEB_CORE_ENVIRONMENT') && function_exists('webCoreHost')) { try { return (string)webCoreHost(WEB_CORE_ENVIRONMENT); } catch (Throwable) {} }
        return (string)preg_replace('/:\d+$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
    }

    public function ownHosts(): array
    {
        $h = $this->settings()['host'];
        $bare = preg_replace('/^www\./', '', $h);
        return array_values(array_unique(array_filter([$h, $bare, 'www.' . $bare])));
    }

    public function base(): string { return 'https://' . $this->settings()['host']; }

    /** Home dell'account (per ~/access-logs): la cartella privata è ~/<progetto>-private/<ambiente>. */
    public function home(): string
    {
        $h = getenv('HOME');
        if (is_string($h) && $h !== '' && is_dir($h . '/access-logs')) return $h;
        return dirname($this->dataDir, 4);
    }

    public function logPath(): ?string
    {
        $p = $this->settings()['log_path'];
        if ($p !== '') return $p;
        return TpsSeoAccessLog::candidates($this->home(), $this->settings()['host'])[0] ?? null;
    }

    // ------------------------------------------------------------------ chiave Google

    private function secretKey(): string
    {
        $app = dirname($this->dataDir, 2) . '/app.key';
        if (is_file($app) && is_readable($app)) return sodium_crypto_generichash('tps-seo-manager:gsc:' . file_get_contents($app), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $f = $this->dataDir . '/local.key';
        if (!is_file($f)) { file_put_contents($f, random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES), LOCK_EX); @chmod($f, 0600); }
        return (string)file_get_contents($f);
    }

    /** Salva un segreto cifrato (libsodium) nella cartella privata. */
    public function saveSecret(string $name, string $value): void
    {
        $f = $this->dataDir . '/' . (self::SECRETS[$name] ?? throw new InvalidArgumentException('segreto sconosciuto'));
        $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        file_put_contents($f, base64_encode($n . sodium_crypto_secretbox($value, $n, $this->secretKey())), LOCK_EX);
        @chmod($f, 0600);
    }

    public function secret(string $name): ?string
    {
        $f = $this->dataDir . '/' . (self::SECRETS[$name] ?? '');
        if (!isset(self::SECRETS[$name]) || !is_file($f)) return null;
        $raw = base64_decode((string)file_get_contents($f), true);
        if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
        $p = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->secretKey());
        return $p === false ? null : $p;
    }

    public function removeSecret(string $name): void { if (isset(self::SECRETS[$name])) @unlink($this->dataDir . '/' . self::SECRETS[$name]); }

    public function saveGscKey(string $json): array
    {
        $k = TpsSeoGsc::parseKey($json);
        $this->saveSecret('gsc', (string)json_encode($k));
        return $k;
    }

    public function removeGscKey(): void { $this->removeSecret('gsc'); }

    public function gscKey(): ?array
    {
        $p = $this->secret('gsc');
        $k = $p === null ? null : json_decode($p, true);
        return is_array($k) ? $k : null;
    }

    public function bing(): ?TpsSeoBing
    {
        $k = $this->secret('bing');
        return $k ? new TpsSeoBing($k, $this->settings()['bing_site'], $this->http) : null;
    }

    public function bingWith(string $key): TpsSeoBing { return new TpsSeoBing($key, $this->settings()['bing_site'], $this->http); }

    public function psi(): ?TpsSeoPsi
    {
        $k = $this->secret('psi');
        return $k ? new TpsSeoPsi($k, $this->http) : null;
    }

    public function psiWith(string $key): TpsSeoPsi { return new TpsSeoPsi($key, $this->http); }

    public function gscWith(array $key): TpsSeoGsc { return new TpsSeoGsc($key, $this->settings()['property'], $this->http); }

    public function oauthRedirect(): string { return $this->base() . '/backend/seo-oauth-return.php'; }

    public function gscOAuth(): ?array
    {
        $p = $this->secret('gsc_oauth');
        $k = $p === null ? null : json_decode($p, true);
        return is_array($k) && ($k['property'] ?? '') === $this->settings()['property'] ? $k : null;
    }

    public function gscOAuthStart(string $json): array
    {
        $client = TpsSeoGsc::oauthClient($json, $this->oauthRedirect());
        $pending = TpsSeoGsc::oauthStart($client, $this->oauthRedirect(), $this->settings()['property'], time());
        $this->saveSecret('gsc_oauth_pending', json_encode($client, JSON_THROW_ON_ERROR));
        return $pending;
    }

    public function gscOAuthFinish(array $pending, string $state, string $code): string
    {
        if (($pending['property'] ?? '') !== $this->settings()['property'] || ($pending['redirect'] ?? '') !== $this->oauthRedirect())
            throw new RuntimeException('Configurazione modificata: ripeti il collegamento.');
        $secret = $this->secret('gsc_oauth_pending');
        $client = $secret === null ? null : json_decode($secret, true);
        if (!is_array($client)) throw new RuntimeException('Configurazione OAuth assente: ripeti il collegamento.');
        $this->removeSecret('gsc_oauth_pending');
        $key = TpsSeoGsc::oauthExchange($client, $pending, $state, $code, time(), $this->http);
        $permission = $this->gscWith($key)->propertyPermission();
        $this->saveSecret('gsc_oauth', json_encode($key, JSON_THROW_ON_ERROR));
        return $permission;
    }

    public function gsc(): ?TpsSeoGsc
    {
        $k = $this->gscOAuth() ?? $this->gscKey();
        return $k ? new TpsSeoGsc($k, $this->settings()['property'], $this->http) : null;
    }

    // ------------------------------------------------------------------ Google Analytics 4 (0.7.0)

    /** Credenziale già presente per Search Console, riusabile per GA4: client OAuth oppure account di servizio. */
    public function gscCredential(string $kind): ?array
    {
        if ($kind === 'oauth') {
            $k = json_decode((string)$this->secret('gsc_oauth'), true);
            return is_array($k) && isset($k['client_id'], $k['client_secret']) ? ['client_id' => (string)$k['client_id'], 'client_secret' => (string)$k['client_secret']] : null;
        }
        return $this->gscKey();
    }

    private function ga4With(array $key, string $property): TpsSeoGa4
    {
        return new TpsSeoGa4(new TpsSeoGsc($key, $property, $this->http, TpsSeoGa4::SCOPE), $property, $this->http);
    }

    /** Collegamento attivo, solo se riferito alla proprietà impostata. */
    public function ga4(): ?TpsSeoGa4
    {
        $k = json_decode((string)$this->secret('ga4'), true);
        $p = $this->settings()['ga4_property'];
        return is_array($k) && $p !== '' && ($k['property'] ?? '') === $p ? $this->ga4With($k, $p) : null;
    }

    /** Come è collegato: 'oauth', email dell'account di servizio, oppure null. */
    public function ga4Method(): ?string
    {
        $k = json_decode((string)$this->secret('ga4'), true);
        return !is_array($k) ? null : (($k['type'] ?? '') === 'oauth_user' ? 'oauth' : (string)($k['client_email'] ?? ''));
    }

    /** Primo passo OAuth. $json vuoto = stesso client Google già usato per Search Console (stesso URI di ritorno). */
    public function ga4OAuthStart(string $property, string $json): array
    {
        $property = TpsSeoGa4::propertyId($property);
        if ($property === '') throw new InvalidArgumentException('Scrivi l\'ID numerico della proprietà GA4.');
        $client = trim($json) !== '' ? TpsSeoGsc::oauthClient($json, $this->oauthRedirect())
            : ($this->gscCredential('oauth') ?? throw new InvalidArgumentException('Nessun client OAuth di Search Console da riusare: incolla il JSON del client Web.'));
        $pending = TpsSeoGsc::oauthStart($client, $this->oauthRedirect(), $property, time(), TpsSeoGa4::SCOPE);
        $this->saveSecret('ga4_oauth_pending', json_encode($client, JSON_THROW_ON_ERROR));
        return $pending;
    }

    public function ga4OAuthFinish(array $pending, string $state, string $code): string
    {
        if (($pending['redirect'] ?? '') !== $this->oauthRedirect()) throw new RuntimeException('Configurazione modificata: ripeti il collegamento.');
        $client = json_decode((string)$this->secret('ga4_oauth_pending'), true);
        if (!is_array($client)) throw new RuntimeException('Configurazione OAuth assente: ripeti il collegamento.');
        $this->removeSecret('ga4_oauth_pending');
        return $this->ga4Connect(TpsSeoGsc::oauthExchange($client, $pending, $state, $code, time(), $this->http, TpsSeoGa4::SCOPE), (string)$pending['property']);
    }

    /** Collegamento con account di servizio. $json vuoto = stesso account già usato per Search Console. */
    public function ga4ServiceAccount(string $property, string $json): string
    {
        $property = TpsSeoGa4::propertyId($property);
        if ($property === '') throw new InvalidArgumentException('Scrivi l\'ID numerico della proprietà GA4.');
        $key = trim($json) !== '' ? TpsSeoGsc::parseKey($json)
            : ($this->gscCredential('service') ?? throw new InvalidArgumentException('Nessun account di servizio di Search Console da riusare: incolla il JSON della chiave.'));
        return $this->ga4Connect($key, $property);
    }

    /** Verifica la lettura, poi salva (cifrato). Se la proprietà cambia, i dati della precedente si cancellano: non si mescolano. */
    private function ga4Connect(array $key, string $property): string
    {
        $this->ga4With($key, $property)->check();
        $prev = $this->readJson('ga4-state.json');
        if (($prev['property'] ?? $property) !== $property) {
            foreach (['ga4_days', 'ga4_rows'] as $t) $this->db->exec('DELETE FROM ' . $this->db->t($t));
            $prev = [];
        }
        $this->saveSecret('ga4', json_encode(['property' => $property] + $key, JSON_THROW_ON_ERROR));
        $this->saveSettings(['ga4_property' => $property]);
        $this->writeJson('ga4-state.json', ['property' => $property, 'connected' => true] + $prev);
        $this->db->logRun('ga4', true, 'Google Analytics 4 collegato in sola lettura alla proprietà ' . $property, $this->now());
        return $property;
    }

    public function ga4Disconnect(): void
    {
        $this->removeSecret('ga4');
        $this->removeSecret('ga4_oauth_pending');
        $st = $this->readJson('ga4-state.json');
        if ($st) $this->writeJson('ga4-state.json', ['connected' => false] + $st);
        $this->db->logRun('ga4', true, 'Google Analytics 4 scollegato dal pannello', $this->now());
    }

    // ------------------------------------------------------------------ lavori

    public function now(): string { return gmdate('Y-m-d H:i:s'); }

    // ------------------------------------------------------------------ parole chiave seguite da fuori (0.6.3)

    /** Forma unica di una parola chiave: minuscole, spazi compressi; '' se vuota o oltre 150 caratteri. */
    public static function normalizeKeyword(string $k): string
    {
        $k = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $k)));
        return mb_strlen($k) <= 150 ? $k : '';
    }

    /** Percorso della pagina obiettivo: '/…' del sito, oppure '' (nessuna). Un indirizzo completo deve essere del sito. */
    public function normalizeTarget(string $target): string
    {
        $target = trim($target);
        if ($target === '') return '';
        if (str_starts_with($target, 'http')) {
            if (!str_starts_with($target, $this->base() . '/')) throw new InvalidArgumentException('La pagina obiettivo deve essere del sito.');
            $target = (string)parse_url($target, PHP_URL_PATH);
        }
        if (!preg_match('#^/[^\s<>"]{0,398}$#u', $target)) throw new InvalidArgumentException('Pagina obiettivo non valida: scrivi il percorso, es. /ricette/…/');
        return $target;
    }

    /**
     * Servizio seo.keywords → track: segue le parole chiave per una pagina (operazione "track" delle richieste all'editor).
     * Nuova parola: aggiunta. Già seguita senza pagina: le si assegna questa. Già seguita per questa pagina: invariata.
     * Già seguita per un'altra pagina: NON cambiata e segnalata come conflitto (due pagine che si contendono la stessa ricerca).
     * @param list<string> $keywords
     * @return array{added:list<string>,targeted:list<string>,existing:list<string>,conflicts:list<array{keyword:string,target:string}>}
     */
    public function trackKeywords(array $keywords, string $target, string $author): array
    {
        $target = $this->normalizeTarget($target);
        $list = [];
        foreach ($keywords as $k) { $n = is_string($k) ? self::normalizeKeyword($k) : ''; if ($n !== '') $list[$n] = true; }
        if (!$list || count($list) > 50) throw new InvalidArgumentException('Da 1 a 50 parole chiave valide (massimo 150 caratteri ciascuna).');
        $t = $this->db->t('keywords');
        $out = ['added' => [], 'targeted' => [], 'existing' => [], 'conflicts' => []];
        foreach (array_keys($list) as $k) {
            $k = (string)$k;
            $row = $this->db->rows('SELECT id, target FROM ' . $t . ' WHERE keyword=?', [$k])[0] ?? null;
            if ($row === null) {
                $this->db->insertNew('keywords', ['keyword' => $k, 'target' => $target, 'created_at' => $this->now(), 'created_by' => mb_substr($author, 0, 80)]);
                $out['added'][] = $k;
            } elseif ((string)$row['target'] === $target) {
                $out['existing'][] = $k;
            } elseif ((string)$row['target'] === '') {
                $this->db->exec('UPDATE ' . $t . ' SET target=? WHERE id=?', [$target, (int)$row['id']]);
                $out['targeted'][] = $k;
            } else {
                $out['conflicts'][] = ['keyword' => $k, 'target' => (string)$row['target']];
            }
        }
        return $out;
    }
    public function today(): string { return (new DateTimeImmutable('now', new DateTimeZone($this->settings()['timezone'])))->format('Y-m-d'); }

    /** Lavoro avviato dal pannello: al massimo 20 secondi, poi il resto lo fa il cron (il server web chiude le richieste lunghe). */
    public const INDEXNOW_BATCH = 40;
    public const MANUAL_SECONDS = 20;
    public const MANUAL_INSPECT = 8;

    /** Esegue un lavoro registrandone l'esito. $deadline (microtime) per i lavori avviati dal pannello. */
    public function job(string $name, ?float $deadline = null): string
    {
        try {
            $msg = match ($name) {
                'log' => $this->jobLog(),
                'gsc' => $this->jobGsc(),
                'inspect' => $this->jobInspect($deadline),
                'health' => $this->jobHealth(),
                'bing' => $this->jobBing(),
                'indexnow' => $this->jobIndexNow(),
                'psi' => $this->jobPsi($deadline),
                'ga4' => $this->jobGa4($deadline),
                default => throw new InvalidArgumentException('lavoro sconosciuto'),
            };
            $this->db->logRun($name, true, $msg, $this->now());
            return $msg;
        } catch (Throwable $e) {
            $msg = mb_substr($e->getMessage(), 0, 400);
            $this->db->logRun($name, false, $msg, $this->now());
            throw $e;
        }
    }

    private function jobLog(): string
    {
        $file = $this->logPath();
        if ($file === null) throw new RuntimeException('log del sito non trovato in ~/access-logs: impostare il percorso nel pannello tecnico');
        // una lettura alla volta: cron e pannello insieme conterebbero due volte le stesse righe
        $lock = fopen($this->dataDir . '/log-ingest.lock', 'c');
        if (!$lock) throw new RuntimeException('lock del log non disponibile');
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('lettura del log già in corso');
            return $this->readLog($file);
        } finally { fclose($lock); }
    }

    private function readLog(string $file): string
    {
        $state = $this->readJson('log-state.json');
        $rebuilt = false;
        if (($state['v'] ?? 1) < self::TRAFFIC_VERSION) {
            // regole di conteggio cambiate (0.4.0: visite della squadra escluse): si ricalcola tutto rileggendo il log da capo
            foreach (['daily', 'vis', 'pages', 'sources', 'dims', 'bots', 'botpages', 'notfound', 'hits', 'hits_days'] as $t) $this->db->exec('DELETE FROM ' . $this->db->t($t));
            $state = []; $rebuilt = true;
        }
        $s = $this->settings();
        $reader = new TpsSeoAccessLog($this->db, $this->ownHosts(), $s['timezone'], $this->dataDir . '/salts');
        // 0.6.0: accessi totali. Le righe già lette prima di questa versione si rileggono solo per i totali
        // (le visite non si contano due volte), a blocchi, finché il file è lo stesso.
        $back = $state['totals'] ?? null;
        if ($back === null) {
            $back = $rebuilt || empty($state['offset']) ? ['done' => true] : ['inode' => (int)($state['inode'] ?? 0), 'offset' => 0, 'end' => (int)$state['offset']];
        }
        $backMsg = '';
        if (empty($back['done'])) {
            clearstatcache(true, $file);
            if ((int)(@stat($file)['ino'] ?? -1) !== (int)$back['inode'] || (int)$back['offset'] >= (int)$back['end']) {
                $back = ['done' => true];
            } else {
                $b = $reader->ingest($file, ['path' => $file, 'inode' => (int)$back['inode'], 'offset' => (int)$back['offset']], max(1, min(60_000_000, (int)$back['end'] - (int)$back['offset'])), true);
                $back['offset'] = (int)$b['state']['offset'];
                if ($back['offset'] >= (int)$back['end'] || $b['lines'] === 0) $back = ['done' => true];
                $backMsg = sprintf(' · accessi totali recuperati da %d righe già lette%s', $b['lines'], empty($back['done']) ? ' (continua al prossimo giro)' : '');
            }
        }
        $r = $reader->ingest($file, $state);
        $this->writeJson('log-state.json', $r['state'] + ['read_at' => $this->now(), 'v' => self::TRAFFIC_VERSION, 'totals' => $back]);
        return sprintf('%s: %d righe lette, %d visualizzazioni di pagine, %d richieste di bot, %d visite della squadra escluse%s', basename($file), $r['lines'], $r['views'], $r['bots'], $r['staff'],
            $rebuilt ? ' (conteggi ricalcolati da capo)' : ($r['rotated'] ? ' (file nuovo o ruotato: letto dall\'inizio)' : '')) . $backMsg;
    }

    private function jobGsc(): string
    {
        $g = $this->gsc();
        if (!$g) return 'Search Console non collegato: nessun dato scaricato';
        $last = (string)($this->db->one('SELECT MAX(day) FROM ' . $this->db->t('gsc_days')) ?: '');
        $today = new DateTimeImmutable($this->today());
        // primo giro: 16 mesi (massimo di Google); poi gli ultimi 5 giorni, che Google ancora aggiorna
        $from = $last === '' ? $today->modify('-480 days') : min(new DateTimeImmutable($last), $today->modify('-1 day'))->modify('-4 days');
        $r = $g->sync($this->db, $from->format('Y-m-d'), $today->modify('-1 day')->format('Y-m-d'));
        // dati più vecchi di 16 mesi: fuori
        $old = $today->modify('-490 days')->format('Y-m-d');
        foreach (['gsc_days', 'gsc_rows', 'gsc_dims'] as $t) $this->db->exec('DELETE FROM ' . $this->db->t($t) . ' WHERE day<?', [$old]);
        return sprintf('Search Console %s → %s: %d giorni, %d righe ricerca/pagina', $from->format('Y-m-d'), $today->modify('-1 day')->format('Y-m-d'), $r['days'], $r['rows']);
    }

    /** Minuti fra due scaricamenti GA4 avviati a mano: Google limita le richieste per proprietà. */
    public const GA4_CACHE_MINUTES = 10;

    private function jobGa4(?float $deadline = null): string
    {
        $g = $this->ga4();
        if (!$g) return 'Google Analytics 4 non collegato: nessun dato scaricato';
        $st = $this->readJson('ga4-state.json');
        if ($deadline !== null && isset($st['synced_at']) && strtotime($st['synced_at'] . ' UTC') > time() - self::GA4_CACHE_MINUTES * 60)
            return 'Google Analytics 4: dati già aggiornati da meno di ' . self::GA4_CACHE_MINUTES . ' minuti, Google non è stato richiamato';
        $today = new DateTimeImmutable($this->today());
        $to = $today->modify('-1 day');
        // primo giro: un anno; poi gli ultimi giorni, che Google elabora ancora (24-48 ore)
        $through = (string)($st['synced_through'] ?? '');
        $from = $through === '' ? $today->modify('-365 days') : min(new DateTimeImmutable($through), $to)->modify('-3 days');
        $r = $g->sync($this->db, $from->format('Y-m-d'), $to->format('Y-m-d'));
        $old = $today->modify('-490 days')->format('Y-m-d');
        foreach (['ga4_days', 'ga4_rows'] as $t) $this->db->exec('DELETE FROM ' . $this->db->t($t) . ' WHERE day<?', [$old]);
        $this->writeJson('ga4-state.json', ['synced_at' => $this->now(), 'synced_through' => $to->format('Y-m-d'), 'quota' => $r['quota']] + $st);
        return sprintf('Google Analytics 4 %s → %s: %d giorni con dati, %d righe%s', $from->format('Y-m-d'), $to->format('Y-m-d'), $r['days'], $r['rows'],
            $r['truncated'] ? ' (elenco troncato: troppe righe)' : '');
    }

    private function jobInspect(?float $deadline = null): string
    {
        $g = $this->gsc();
        if (!$g) return 'Search Console non collegato: indicizzazione non controllata';
        // la sitemap pubblicata adesso, non l'elenco dell'ultimo controllo della salute: dopo un cambio di directory
        // (es. da /guide/ a /blog/) quell'elenco contiene ancora gli indirizzi vecchi, che oggi sono redirect
        $urls = (new TpsSeoHealth($this->settings()['docroot'], $this->base()))->sitemapUrls();
        if (!$urls) $urls = $this->readJson('health.json')['urls'] ?? [];
        // indirizzi non più in sitemap: tolti prima dei controlli, così un errore di Google non li lascia nel conteggio
        if ($urls) {
            $keep = array_flip(array_map('sha1', $urls));
            foreach ($this->db->rows('SELECT uh FROM ' . $this->db->t('gsc_index')) as $r) if (!isset($keep[$r['uh']])) $this->db->exec('DELETE FROM ' . $this->db->t('gsc_index') . ' WHERE uh=?', [$r['uh']]);
        }
        $done = [];
        foreach ($this->db->rows('SELECT url, checked_at FROM ' . $this->db->t('gsc_index')) as $r) $done[$r['url']] = $r['checked_at'];
        usort($urls, fn($a, $b) => ($done[$a] ?? '') <=> ($done[$b] ?? '')); // prima mai controllati, poi i più vecchi
        $n = 0; $errors = 0;
        $limit = (int)$this->settings()['inspect_per_day'];
        if ($deadline !== null) $limit = min($limit, self::MANUAL_INSPECT);
        $stopped = false;
        foreach (array_slice($urls, 0, $limit) as $url) {
            if ($deadline !== null && microtime(true) > $deadline) { $stopped = true; break; }
            try {
                $r = $g->inspect($url);
                $this->db->put('gsc_index', ['uh' => sha1($url)], ['url' => mb_substr($url, 0, 400), 'verdict' => mb_substr($r['verdict'], 0, 20), 'coverage' => mb_substr($r['coverage'], 0, 120),
                    'last_crawl' => mb_substr($r['last_crawl'], 0, 40), 'google_canonical' => mb_substr($r['google_canonical'], 0, 400), 'checked_at' => $this->now()]);
                $n++;
            } catch (Throwable $e) {
                if (++$errors >= 3) throw $e;
            }
        }
        return "Indicizzazione: $n indirizzi controllati" . ($errors ? ", $errors errori" : '') . ($deadline !== null ? ' (dal pannello al massimo ' . self::MANUAL_INSPECT . ': gli altri li controlla il cron di notte)' : '') . ($stopped ? ', fermato per tempo' : '');
    }

    private function jobHealth(): string
    {
        $s = $this->settings();
        if (!is_dir($s['docroot'])) throw new RuntimeException('cartella del sito non trovata');
        $h = (new TpsSeoHealth($s['docroot'], $this->base(), explode(',', $s['langs'])))->run($this->now());
        $this->writeJson('health.json', $h);
        $err = 0;
        foreach ($h['counts'] as $code => $n) if ((TpsSeoHealth::LABELS[$code][1] ?? '') === 'error') $err += $n;
        return sprintf('Salute del sito: %d pagine, %d errori, %d segnalazioni', $h['pages'], $err, array_sum($h['counts']) - $err);
    }

    private function jobBing(): string
    {
        $b = $this->bing();
        if (!$b) return 'Bing non collegato: nessun dato scaricato';
        $r = $b->sync($this->db);
        return sprintf('Bing: %d giorni, %d righe ricerche, %d righe pagine', $r['days'], $r['queries'], $r['pages']);
    }

    private function jobIndexNow(): string
    {
        $s = $this->settings();
        $key = $s['indexnow_key'];
        if ($key === '') return 'IndexNow non configurato';
        if (!TpsSeoIndexNow::keyFileOk($s['docroot'], $key)) throw new RuntimeException('IndexNow: il file ' . $key . '.txt non è nella radice del sito o non contiene la chiave');
        $h = $this->readJson('health.json');
        $now = $h['hashes'] ?? [];
        if (!$now) return 'IndexNow: nessuna impronta delle pagine (serve prima il controllo della salute del sito)';
        $state = $this->readJson('indexnow-state.json');
        $before = $state['hashes'] ?? [];
        $d = TpsSeoIndexNow::diff($now, $before);
        // A lotti: i motori rifiutano (HTTP 429) i primi invii troppo grandi di un sito nuovo. Il resto parte le notti seguenti.
        $urls = array_slice(array_merge($d['changed'], $d['removed']), 0, self::INDEXNOW_BATCH);
        $pending = count($d['changed']) + count($d['removed']) - count($urls);
        try {
            $sent = TpsSeoIndexNow::submit($this->http, $s['host'], $key, $urls);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'HTTP 429')) throw new RuntimeException('IndexNow: il motore chiede di rallentare (HTTP 429). Nessun problema: le pagine restano in coda e partono nei prossimi giorni.');
            throw $e;
        }
        foreach ($urls as $u) { if (isset($now[$u])) $before[$u] = $now[$u]; else unset($before[$u]); }
        $this->writeJson('indexnow-state.json', ['hashes' => $before, 'sent_at' => $this->now(), 'last' => array_slice($urls, 0, 50)]);
        return $sent ? sprintf('IndexNow: %d indirizzi segnalati%s', $sent, $pending ? ", $pending in coda per i prossimi giorni" : '') : 'IndexNow: nessuna pagina cambiata';
    }

    /**
     * Pagine misurate da PageSpeed: home, le 3 sezioni con più pagine (es. /ricette/, /blog/) e le più viste.
     * Solo indirizzi della sitemap pubblicata: ogni sito ha le sue sezioni, una pagina inesistente fa fallire la misura.
     * @return list<string>
     */
    public function psiUrls(): array
    {
        $base = $this->base();
        $home = $base . '/';
        $map = array_flip((new TpsSeoHealth($this->settings()['docroot'], $base))->sitemapUrls());
        $sections = [];
        foreach (array_keys($map) as $u) {
            // home delle lingue (/en/) escluse: due lettere
            if (preg_match('#^(/[^/]{3,}/)[^/]+/?$#', substr($u, strlen($base)), $x) && isset($map[$base . $x[1]])) $sections[$base . $x[1]] = ($sections[$base . $x[1]] ?? 0) + 1;
        }
        arsort($sections);
        $urls = [$home, ...array_slice(array_keys($sections), 0, 3)];
        $from = (new DateTimeImmutable($this->today()))->modify('-28 days')->format('Y-m-d');
        foreach ($this->db->rows('SELECT path, SUM(views) v FROM ' . $this->db->t('pages') . ' WHERE day>=? GROUP BY path ORDER BY v DESC, path LIMIT 100', [$from]) as $r) {
            $u = $base . $r['path'];
            if (isset($map[$u]) && !in_array($u, $urls, true) && !preg_match('#^/[a-z]{2}/$#', (string)$r['path'])) $urls[] = $u;
        }
        return array_slice($urls, 0, (int)$this->settings()['psi_pages']);
    }

    private function jobPsi(?float $deadline = null): string
    {
        $p = $this->psi();
        if (!$p) return 'PageSpeed non collegato: nessuna misura';
        $urls = $deadline !== null ? [$this->base() . '/'] : $this->psiUrls(); // dal pannello solo la home (una misura dura 10–30 s)
        $n = 0; $err = [];
        foreach ($urls as $u) foreach (['mobile', 'desktop'] as $dev) {
            if ($deadline !== null && $dev === 'desktop' && microtime(true) > $deadline) continue; // dal pannello il desktop solo se resta tempo
            try {
                $r = $p->run($u, $dev);
                $this->db->exec('INSERT INTO ' . $this->db->t('psi') . ' (url,device,run_at,perf,seo,a11y,bp,lcp,cls,tbt,fcp,f_lcp,f_inp,f_cls,f_cat) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    [$u, $dev, $this->now(), $r['perf'], $r['seo'], $r['a11y'], $r['bp'], $r['lcp'], $r['cls'], $r['tbt'], $r['fcp'], $r['f_lcp'], $r['f_inp'], $r['f_cls'], mb_substr((string)$r['f_cat'], 0, 20)]);
                $n++;
            } catch (Throwable $e) { $err[] = $e->getMessage(); if (count($err) >= 2) break 2; }
        }
        $old = (new DateTimeImmutable())->modify('-400 days')->format('Y-m-d H:i:s');
        $this->db->exec('DELETE FROM ' . $this->db->t('psi') . ' WHERE run_at<?', [$old]);
        if (!$n && $err) throw new RuntimeException($err[0]);
        return "PageSpeed: $n misure (mobile e desktop)" . ($err ? ', ' . count($err) . ' errori' : '');
    }

    /** Ultima esecuzione riuscita di un lavoro (UTC) o null. */
    public function lastOk(string $job): ?string
    {
        $v = $this->db->one('SELECT MAX(started_at) FROM ' . $this->db->t('runs') . ' WHERE job=? AND ok=1', [$job]);
        return $v ? (string)$v : null;
    }

    /** Rapporti importati (OpenSEO: visibilità AI, backlink), scritti da un workflow in imports/. */
    public function import(string $name): array
    {
        return preg_match('/^[a-z-]{2,40}$/D', $name) ? $this->readJson('imports/' . $name . '.json') : [];
    }

    // ------------------------------------------------------------------ file

    public function readJson(string $name): array
    {
        $f = $this->dataDir . '/' . $name;
        $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        return is_array($j) ? $j : [];
    }

    public function writeJson(string $name, array $data): void
    {
        $f = $this->dataDir . '/' . $name;
        $tmp = $f . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @chmod($tmp, 0600);
        rename($tmp, $f);
    }
}
