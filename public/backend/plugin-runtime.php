<?php
declare(strict_types=1);
/**
 * TPS Plugin Runtime v1 (twc-plugin-api-1) — esecuzione dei plugin nel Core. Progetto: docs/tps/PLUGIN-RUNTIME.md.
 *
 * Tutti i plugin risiedono nella cartella del sito backend/plugins/<id>/: se un plugin blocca il pannello si rimuove
 * cancellando (o rinominando) la sua cartella via FTP o dal File Manager di cPanel.
 * Provenienze:
 *  - "core":      plugin comuni pubblicati con il Core in backend/plugins/<id>/ (arrivano dal repository tramite PR e test);
 *                 integrità rispetto a .twc-files.json generato dal workflow di pubblicazione.
 *  - "installed": pacchetti firmati caricati dal pannello (Plugin Manager: verificati nella cartella privata, poi spostati in backend/plugins/<id>/);
 *                 integrità rispetto alle impronte registrate all'attivazione.
 * Stato (attivo, disattivo, quarantena, migrazioni, cron) in <privato>/plugin-runtime.json (0600).
 * Un plugin si carica solo se: attivo, compatibile, file integri, migrazioni allineate. Errori isolati per plugin;
 * un errore fatale durante il caricamento o l'esecuzione mette il plugin in quarantena alla fine della richiesta.
 * Limite dichiarato: PHP non ha una sandbox, un plugin attivo gira con i privilegi del Core. Per questo solo plugin dal
 * repository master (revisionati) o firmati, capacità dichiarate e approvate all'attivazione, password + TOTP per attivare.
 */

const TWC_RUNTIME_API = 'twc-plugin-api-1';
const TWC_RUNTIME_CAPABILITIES = ['panel.section', 'panel.action', 'panel.operational', 'cron', 'db.own-tables', 'http.outbound', 'mail', 'service', 'export.public', 'security.antispam', 'images.variants', 'secrets', 'staff.read', 'commerce.read', 'credentials.read'];
/** Runtime 1.8 — sezioni operative del Core in cui i plugin aggiungono riquadri (opPanel), sotto quelli del Core. */
const TWC_RUNTIME_OP_PANEL_SECTIONS = ['logistics'];
/** Runtime 1.8 — file di credenziali scritti dal deploy nella cartella privata, leggibili dai plugin con "credentials.read". */
const TWC_RUNTIME_CREDENTIALS = ['inpost-global', 'indabox'];
/** Sezioni del pannello operativo che un plugin può fornire (Runtime 1.1). */
// Post, Pagine e Media sono del Core dal 04/12/2026 (editor integrato, regole TPS v1.2): un plugin può fornire le sezioni SEO e Analytics (05/12/2026).
const TWC_RUNTIME_OP_SECTIONS = ['seo', 'analytics', 'newsletter', 'social', 'crm']; // newsletter: 05/12/2026; social e crm: 08/12/2026 (Trasys Radar: tps-social-ads, tps-crm)
const TWC_RUNTIME_CRON = ['hourly' => 3300, 'daily' => 82800];

final class TwcPluginCapabilityError extends RuntimeException {}

/** API che il Core passa all'entrypoint di ciascun plugin. */
final class TwcPluginApi
{
    /** @var array<string,array{label:string,permission:string,render:callable}> */ public array $sections = [];
    /** @var array<string,array{permission:string,handler:callable,reauth:bool}> */ public array $actions = [];
    /** @var array<string,array{every:string,fn:callable}> */ public array $crons = [];
    /** @var array<string,callable> */ public array $services = [];
    /** @var array<int,callable> */ public array $migrations = [];
    /** @var array<string,list<callable>> */ public array $hooks = [];
    /** @var array<string,array{label:string,render:callable}> */ public array $opSections = [];
    /** @var array<string,array{permissions:list<string>,handler:callable,reauth:bool}> */ public array $opActions = [];
    /** @var array<string,list<array{label:string,render:callable}>> */ public array $opPanels = [];
    /** Runtime 1.3: risolve i servizi degli altri plugin attivi (impostato dal runtime dopo il caricamento). */
    private ?Closure $resolver = null;

    public function __construct(public readonly string $id, public readonly array $manifest, private readonly ?PDO $pdo, private readonly string $dataRoot) {}

    /** Runtime 1.6: invio tramite l'SMTP del Core (impostato dal runtime). */
    private ?Closure $mailer = null;
    private int $mailSent = 0;

    /** @internal usato da TwcRuntime */
    public function bindResolver(Closure $resolver): void { $this->resolver = $resolver; }
    /** @internal usato da TwcRuntime */
    public function bindMailer(Closure $mailer): void { $this->mailer = $mailer; }
    /** Runtime 1.7: indirizzo dell'Amministratore tecnico (impostato dal runtime, mai restituito al plugin). */
    private ?Closure $adminEmail = null;
    /** @internal usato da TwcRuntime */
    public function bindAdminEmail(Closure $f): void { $this->adminEmail = $f; }

    /**
     * Runtime 1.7 — email di solo testo all'Amministratore tecnico (capacità "mail"): il Core legge l'indirizzo dal proprio
     * archivio e il plugin non lo vede mai. Stessi limiti e stesse eccezioni di mail().
     */
    public function mailAdmin(string $subject, string $text): void
    {
        $this->need('mail');
        $to = $this->adminEmail !== null ? (string)($this->adminEmail)() : '';
        if ($to === '') throw new RuntimeException('email dell\'Amministratore tecnico non disponibile');
        $this->mail($to, $subject, $text);
    }

    /**
     * Runtime 1.6 — email di solo testo tramite l'SMTP configurato nel pannello tecnico del Core (capacità "mail").
     * Oggetto ridotto ad ASCII (max 160), testo max 8000 caratteri, al massimo 50 email per richiesta e per plugin.
     * Eccezione se l'SMTP del Core non è configurato o l'invio fallisce: il plugin decide se ritentare.
     */
    public function mail(string $to, string $subject, string $text): void
    {
        $this->need('mail');
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) throw new InvalidArgumentException($this->id . ': destinatario non valido');
        if (++$this->mailSent > 50) throw new RuntimeException($this->id . ': troppe email in una richiesta');
        $ascii = function_exists('iconv') ? (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $subject) : $subject;
        $ascii = trim((string)preg_replace('/[^\x20-\x7e]+/', '', str_replace(['«', '»', '→'], ['"', '"', '->'], $ascii === '' ? $subject : $ascii)));
        $ascii = substr($ascii !== '' ? $ascii : 'Notifica', 0, 160);
        $text = mb_substr(str_replace("\r\n", "\n", $text), 0, 8000);
        if ($this->mailer === null) throw new RuntimeException('invio email non disponibile');
        ($this->mailer)($to, $ascii, $text);
    }

    private function need(string $cap): void
    {
        if (!in_array($cap, $this->manifest['capabilities'] ?? [], true)) throw new TwcPluginCapabilityError($this->id . ': capacità non dichiarata ' . $cap);
    }
    public function section(string $id, string $label, string $permission, callable $render): void
    {
        $this->need('panel.section');
        if (!preg_match('/^[a-z][a-z0-9-]{1,40}$/D', $id)) throw new InvalidArgumentException($this->id . ': sezione non valida');
        $this->sections['p-' . $this->id . '-' . $id] = ['label' => mb_substr($label, 0, 60), 'permission' => $permission, 'render' => $render];
    }
    public function action(string $name, string $permission, callable $handler, bool $reauth = true): void
    {
        $this->need('panel.action');
        if (!preg_match('/^[a-z][a-z0-9_]{2,40}$/D', $name)) throw new InvalidArgumentException($this->id . ': azione non valida');
        $this->actions[$name] = ['permission' => $permission, 'handler' => $handler, 'reauth' => $reauth];
    }
    /**
     * Runtime 1.1 — sezione del pannello OPERATIVO (redazione, media, SEO) al posto del segnaposto del Core.
     * $coreSection: seo, analytics (Post, Pagine e Media sono del Core); la visibilità segue i permessi del Core per quella sezione.
     * render(array $query, array $user): string HTML. $user = id, username, role, csrf, can(permesso).
     */
    public function opSection(string $coreSection, string $label, callable $render): void
    {
        $this->need('panel.operational');
        if (!in_array($coreSection, TWC_RUNTIME_OP_SECTIONS, true)) throw new InvalidArgumentException($this->id . ': sezione operativa non valida');
        $this->opSections[$coreSection] = ['label' => mb_substr($label, 0, 60), 'render' => $render];
    }
    /**
     * Runtime 1.1 — azione del pannello operativo (POST con CSRF del Core). Nome "p_<...>"; basta uno dei permessi indicati.
     * handler(array $post, array $files, array $user): array{notice:string, query?:string} (query = parametri della pagina di ritorno).
     * Runtime 1.3 — $reauth: il Core chiede di nuovo password + codice Authenticator dell'utente (campi current_password e otp
     * del modulo) prima di eseguire l'azione; codice non riutilizzabile, tentativi limitati.
     */
    public function opAction(string $name, array $permissions, callable $handler, bool $reauth = false): void
    {
        $this->need('panel.operational');
        if (!preg_match('/^p_[a-z0-9_]{2,40}$/D', $name) || !$permissions) throw new InvalidArgumentException($this->id . ': azione operativa non valida');
        $this->opActions[$name] = ['permissions' => array_values(array_map('strval', $permissions)), 'handler' => $handler, 'reauth' => $reauth];
    }
    /**
     * Runtime 1.8 — riquadro di un plugin in una sezione operativa del Core (oggi: logistics), mostrato sotto i riquadri
     * del Core. Visibilità e permessi della sezione restano del Core; le azioni del riquadro sono opAction().
     * render(array $query, array $user): string HTML.
     */
    public function opPanel(string $coreSection, string $label, callable $render): void
    {
        $this->need('panel.operational');
        if (!in_array($coreSection, TWC_RUNTIME_OP_PANEL_SECTIONS, true)) throw new InvalidArgumentException($this->id . ': sezione per riquadri non valida');
        $this->opPanels[$coreSection][] = ['label' => mb_substr($label, 0, 60), 'render' => $render];
    }
    /**
     * Runtime 1.8 — ordini dello shop letti tramite il Core (capacità "commerce.read"), già decifrati, più recenti prima.
     * Solo lettura: il plugin non scrive nelle tabelle dello shop. [] se lo shop non è disponibile.
     * @return list<array<string,mixed>>
     */
    public function commerceOrders(int $limit = 200): array
    {
        $this->need('commerce.read');
        if ($this->pdo === null) return [];
        require_once __DIR__ . '/core-crypto.php';
        require_once __DIR__ . '/commerce/commerce-core.php';
        if (!function_exists('commerceOrderList')) return [];
        try {
            commerceSchema($this->pdo);
            $rows = commerceOrderList($this->pdo, keyRead(dirname($this->dataRoot)), max(1, min(500, $limit)));
            // taglia del pacco dal catalogo (regular / medium / XL), utile ai plugin delle spedizioni
            $sizes = function_exists('commerceCatalog') ? array_column(commerceCatalog()['packs'] ?? [], 'size', 'id') : [];
            foreach ($rows as &$r) $r['pack_size'] = (string)($sizes[$r['pack_id']] ?? '');
            unset($r);
            return $rows;
        } catch (PDOException) { return []; }
    }
    /**
     * Runtime 1.8 — credenziali scritte dal deploy nella cartella privata (capacità "credentials.read"), solo i nomi
     * ammessi da TWC_RUNTIME_CREDENTIALS (es. "indabox" → indabox.json). null se il file manca o non è valido.
     */
    public function credentials(string $name): ?array
    {
        $this->need('credentials.read');
        if (!in_array($name, TWC_RUNTIME_CREDENTIALS, true)) throw new InvalidArgumentException($this->id . ': credenziali non ammesse');
        $f = dirname($this->dataRoot) . '/' . $name . '.json';
        $j = is_file($f) && !is_link($f) ? json_decode((string)file_get_contents($f), true) : null;
        return is_array($j) ? $j : null;
    }
    public function cron(string $name, string $every, callable $fn): void
    {
        $this->need('cron');
        if (!isset(TWC_RUNTIME_CRON[$every]) || !preg_match('/^[a-z][a-z0-9_-]{1,40}$/D', $name)) throw new InvalidArgumentException($this->id . ': cron non valido');
        $this->crons[$name] = ['every' => $every, 'fn' => $fn];
    }
    public function service(string $name, callable $factory): void
    {
        $this->need('service');
        if (!preg_match('/^[a-z][a-z0-9_.-]{1,60}$/D', $name)) throw new InvalidArgumentException($this->id . ': servizio non valido');
        $this->services[$name] = $factory;
    }
    public function migrate(int $version, callable $fn): void
    {
        $this->need('db.own-tables');
        if ($version < 1 || isset($this->migrations[$version])) throw new InvalidArgumentException($this->id . ': migrazione non valida');
        $this->migrations[$version] = $fn;
    }
    public function hook(string $event, callable $fn): void
    {
        if (!in_array($event, ['before_update', 'after_publish', 'user_disabled'], true)) throw new InvalidArgumentException($this->id . ': evento non valido');
        $this->hooks[$event][] = $fn;
    }
    /** Nome di una tabella del plugin: twc_p_<id>_<nome> (incluso nei backup del Core). */
    public function table(string $name): string
    {
        $this->need('db.own-tables');
        if (!preg_match('/^[a-z][a-z0-9_]{1,30}$/D', $name)) throw new InvalidArgumentException($this->id . ': tabella non valida');
        return 'twc_p_' . str_replace('-', '_', $this->id) . '_' . $name;
    }
    public function db(): PDO
    {
        $this->need('db.own-tables');
        if (!$this->pdo) throw new RuntimeException($this->id . ': database non disponibile');
        return $this->pdo;
    }
    /** Cartella privata del plugin (0700), fuori dal webroot. */
    public function dataDir(): string
    {
        $d = $this->dataRoot . '/' . $this->id;
        if (!is_dir($d) && !mkdir($d, 0700, true)) throw new RuntimeException($this->id . ': cartella dati');
        return $d;
    }
    public function lastMigration(): int { return $this->migrations ? max(array_keys($this->migrations)) : 0; }

    /**
     * Runtime 1.3 — chiave segreta di 32 byte del plugin per uno scopo (cifratura di token e dati personali).
     * Derivata (HKDF-SHA256) dalla chiave d'istanza del Core (app.key nella cartella privata): nessun file di chiavi in più,
     * stessa chiave dopo un ripristino. Plugin e scopi diversi ricevono chiavi diverse.
     */
    public function secretKey(string $purpose): string
    {
        $this->need('secrets');
        if (!preg_match('/^[a-z][a-z0-9_.-]{1,40}$/D', $purpose)) throw new InvalidArgumentException($this->id . ': scopo della chiave non valido');
        $file = dirname($this->dataRoot) . '/app.key';
        $raw = is_file($file) && !is_link($file) ? file_get_contents($file) : false;
        if (!is_string($raw)) throw new RuntimeException($this->id . ': chiave d\'istanza non disponibile');
        $key = strlen($raw) === 32 ? $raw : base64_decode(trim($raw), true);
        if (!is_string($key) || strlen($key) !== 32) throw new RuntimeException($this->id . ': chiave d\'istanza non valida');
        return hash_hkdf('sha256', $key, 32, 'tps-plugin:' . $this->id . ':' . $purpose, 'twc-plugin-api-1');
    }

    /**
     * Runtime 1.4 — anagrafica unica dello staff, letta dal Core (capacità "staff.read"): operatori, commerciali e agenti
     * si censiscono solo in Utenti del Core e i plugin li ricevono da qui. Solo account attivi; con $anyPermission, solo
     * quelli il cui ruolo ha almeno uno dei permessi. Nessun dato di accesso (password, Authenticator) e nessuna email.
     * @return list<array{id:int, username:string, role:string, role_label:string}>
     */
    public function staff(array $anyPermission = []): array
    {
        $this->need('staff.read');
        if ($this->pdo === null) return [];
        try {
            $rows = $this->pdo->query("SELECT p.id, p.username, p.role_id FROM twc_pending_accounts p LEFT JOIN twc_staff_state s ON s.account_id = p.id WHERE COALESCE(s.status, 'active') = 'active' ORDER BY p.username")->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) { return []; }
        $catalog = function_exists('roleCatalog') ? roleCatalog() : [];
        $out = [];
        foreach ($rows as $r) {
            $role = (string)$r['role_id'];
            if ($anyPermission && function_exists('roleAllows')) {
                $ok = false;
                foreach ($anyPermission as $perm) if (roleAllows($role, (string)$perm)) { $ok = true; break; }
                if (!$ok) continue;
            }
            $out[] = ['id' => (int)$r['id'], 'username' => (string)$r['username'], 'role' => $role, 'role_label' => (string)($catalog[$role][0] ?? $role)];
        }
        return $out;
    }

    /**
     * Runtime 1.3 — servizio di un altro plugin attivo (registrato con service()), o null se il plugin è spento o assente.
     * Il chiamante deve funzionare anche senza: i plugin restano indipendenti e rimovibili.
     */
    public function lookup(string $service): mixed
    {
        if (!preg_match('/^[a-z][a-z0-9_.-]{1,60}$/D', $service) || $this->resolver === null) return null;
        return ($this->resolver)($service);
    }
}

final class TwcRuntime
{
    /** @var array<string,array{id:string,source:string,path:string,manifest:array,status:string,reason:string,api:?TwcPluginApi}> */
    public array $plugins = [];
    /** @var array<string,array{plugin:string,label:string,permission:string,render:callable}> */ public array $sections = [];
    /** @var array<string,array{plugin:string,permission:string,handler:callable,reauth:bool}> */ public array $actions = [];
    /** @var array<string,callable> */ public array $services = [];
    /** @var array<string,array{plugin:string,label:string,render:callable}> */ public array $opSections = [];
    /** @var array<string,array{plugin:string,permissions:list<string>,handler:callable}> */ public array $opActions = [];
    /** @var array<string,list<array{plugin:string,label:string,render:callable}>> */ public array $opPanels = [];
    private array $state = ['plugins' => [], 'cron' => []];
    private ?string $running = null;

    /**
     * @param string   $privateDir   cartella privata dell'installazione (stato del runtime e dati dei plugin)
     * @param string[] $reserved     azioni del Core che un plugin non può ridefinire
     */
    public function __construct(private readonly string $privateDir, private readonly string $coreDir, private readonly ?PDO $pdo, private readonly string $coreVersion, private readonly array $reserved = [])
    {
        $this->state = $this->readState();
        register_shutdown_function([$this, 'onShutdown']);
    }

    // ------------------------------------------------------------ scoperta e caricamento

    /** Elenco dei plugin disponibili con lo stato calcolato (senza eseguirli). */
    public function discover(): array
    {
        $found = [];
        // Tutti i plugin stanno nella cartella del sito (backend/plugins/<id>/). Cancellare o rinominare la cartella via FTP
        // o dal File Manager di cPanel basta a escludere un plugin: non viene più caricato e il pannello riparte.
        foreach (glob($this->coreDir . '/*/twc-plugin.json') ?: [] as $m) {
            $path = dirname($m);
            $installed = is_file($path . '/.twc-state.json') && !is_file($path . '/.twc-files.json');
            $found[basename($path)] = ['source' => $installed ? 'installed' : 'core', 'path' => $path];
        }
        ksort($found);
        $out = [];
        foreach ($found as $id => $f) {
            $entry = ['id' => $id, 'source' => $f['source'], 'path' => $f['path'], 'manifest' => [], 'status' => 'disabled', 'reason' => '', 'api' => null];
            try {
                $manifest = $this->manifest($f['path']);
                if ($manifest['id'] !== $id) throw new RuntimeException('id del manifest diverso dalla cartella');
                $entry['manifest'] = $manifest;
                $s = $this->state['plugins'][$id] ?? [];
                if (!empty($manifest['managed_by_core'])) { $entry['status'] = !empty($s['suspended']) ? 'suspended' : 'core'; $out[$id] = $entry; continue; }
                if (!empty($s['quarantined'])) { $entry['status'] = 'quarantined'; $entry['reason'] = (string)($s['reason'] ?? ''); }
                elseif (!empty($s['enabled'])) $entry['status'] = 'active';
                $compat = $this->compatibility($manifest);
                if ($compat !== '') { $entry['status'] = $entry['status'] === 'active' ? 'incompatible' : $entry['status']; $entry['reason'] = $compat; }
            } catch (Throwable $e) {
                $entry['status'] = 'invalid';
                $entry['reason'] = mb_substr($e->getMessage(), 0, 160);
            }
            $out[$id] = $entry;
        }
        return $out;
    }

    /** Carica ed esegue gli entrypoint dei plugin attivi. Restituisce i problemi trovati (per il pannello). */
    public function boot(): array
    {
        $problems = [];
        foreach ($this->discover() as $id => $p) {
            $this->plugins[$id] = $p;
            if ($p['status'] !== 'active') continue;
            $err = $this->verifyFiles($p);
            if ($err !== '') { $this->plugins[$id]['status'] = 'tampered'; $this->plugins[$id]['reason'] = $err; $problems[$id] = $err; continue; }
            try {
                $api = $this->execute($p);
                $done = (int)($this->state['plugins'][$id]['migrated'] ?? 0);
                if ($api->lastMigration() > $done) { $this->plugins[$id]['status'] = 'needs_update'; $this->plugins[$id]['reason'] = 'aggiornamento del database richiesto'; continue; }
                $this->register($id, $api);
                $this->plugins[$id]['api'] = $api;
            } catch (Throwable $e) {
                $this->quarantine($id, 'errore al caricamento: ' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 120));
                $this->plugins[$id]['status'] = 'quarantined';
                $problems[$id] = 'messo in quarantena';
            }
        }
        return $problems;
    }

    private function execute(array $p): TwcPluginApi
    {
        $api = new TwcPluginApi($p['id'], $p['manifest'], $this->pdo, $this->privateDir . '/plugin-data');
        $file = $p['path'] . '/' . $p['manifest']['entrypoint'];
        $this->running = $p['id'];
        try {
            $entry = (static fn(string $f) => require $f)($file);
            if (!is_callable($entry)) throw new RuntimeException('l\'entrypoint non restituisce una funzione');
            $entry($api);
        } finally { $this->running = null; }
        return $api;
    }

    private function register(string $id, TwcPluginApi $api): void
    {
        foreach ($api->actions as $name => $a) {
            if (in_array($name, $this->reserved, true) || isset($this->actions[$name])) throw new RuntimeException("azione $name già usata");
        }
        foreach ($api->sections as $sid => $s) $this->sections[$sid] = ['plugin' => $id] + $s;
        foreach ($api->actions as $name => $a) $this->actions[$name] = ['plugin' => $id] + $a;
        foreach ($api->services as $name => $f) $this->services[$name] ??= $f;
        foreach ($api->opActions as $name => $a) if (isset($this->opActions[$name])) throw new RuntimeException("azione $name già usata");
        foreach ($api->opSections as $sid => $sec) $this->opSections[$sid] ??= ['plugin' => $id] + $sec;
        foreach ($api->opActions as $name => $a) $this->opActions[$name] = ['plugin' => $id] + $a;
        foreach ($api->opPanels as $sec => $list) foreach ($list as $panel) $this->opPanels[$sec][] = ['plugin' => $id] + $panel;
        $api->bindResolver(fn(string $name): mixed => $this->resolve($name));
        $api->bindMailer(fn(string $to, string $subject, string $text) => $this->sendMail($to, $subject, $text));
        $api->bindAdminEmail(fn(): string => $this->adminEmail());
    }

    /** Runtime 1.7 — indirizzo dell'Amministratore tecnico sostituibile nei test: fn(): string. */
    public ?Closure $adminEmailFor = null;

    private function adminEmail(): string
    {
        if ($this->adminEmailFor !== null) return (string)($this->adminEmailFor)();
        if ($this->pdo === null) return '';
        try { $e = $this->pdo->query('SELECT email FROM twc_admin WHERE id=1')->fetchColumn(); }
        catch (Throwable) { return ''; }
        return is_string($e) && filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : '';
    }

    /** Runtime 1.6 — invio sostituibile nei test: fn(string $to, string $subject, string $text): void. */
    public ?Closure $mailer = null;

    private function sendMail(string $to, string $subject, string $text): void
    {
        if ($this->mailer !== null) { ($this->mailer)($to, $subject, $text); return; }
        if (!function_exists('smtpLoad')) require_once __DIR__ . '/smtp-core.php';
        if (!function_exists('keyRead')) require_once __DIR__ . '/core-crypto.php';
        $cfg = smtpLoad($this->privateDir);
        if ($cfg === null) throw new RuntimeException('SMTP del Core non configurato (pannello tecnico → SMTP)');
        try { smtpSendText($cfg, $to, $subject, $text); }
        catch (Throwable $e) { throw new RuntimeException('invio non riuscito' . (smtpLastDetail() !== '' ? ': ' . smtpLastDetail() : '')); }
    }

    /** Runtime 1.3 — istanza di un servizio registrato (la factory viene chiamata una volta per richiesta). */
    private array $resolved = [];
    public function resolve(string $name): mixed
    {
        if (array_key_exists($name, $this->resolved)) return $this->resolved[$name];
        $f = $this->services[$name] ?? null;
        if ($f === null) return null;
        try { return $this->resolved[$name] = $f(); }
        catch (Throwable $e) { error_log('TPS runtime servizio ' . $name . ': ' . get_class($e)); return $this->resolved[$name] = null; }
    }

    /**
     * Runtime 1.1 — file statici dei plugin (assets/*.js|css) per il pannello: backend/?plugin_asset=<id>/<file>.
     * Solo plugin accesi; per i plugin del repository il file deve corrispondere all'impronta pubblicata (.twc-files.json).
     */
    public static function serveAsset(string $privateDir, string $pluginsDir, string $ref): void
    {
        $types = ['js' => 'text/javascript; charset=UTF-8', 'css' => 'text/css; charset=UTF-8'];
        if (!preg_match('~^([a-z][a-z0-9-]{2,62})/([a-z0-9][a-z0-9._-]{0,60}\.(js|css))$~D', $ref, $m) || str_contains($m[2], '..')) { http_response_code(404); return; }
        $file = $pluginsDir . '/' . $m[1] . '/assets/' . $m[2];
        if (!self::isEnabled($privateDir, $m[1]) || !is_file($file) || is_link($file)) { http_response_code(404); return; }
        $list = $pluginsDir . '/' . $m[1] . '/.twc-files.json';
        if (is_file($list)) {
            $files = json_decode((string)file_get_contents($list), true)['files'] ?? [];
            if (!hash_equals((string)($files['assets/' . $m[2]] ?? ''), hash_file('sha256', $file))) { http_response_code(404); return; }
        }
        header('Content-Type: ' . $types[$m[3]]);
        header('Cache-Control: private, max-age=3600');
        header('X-Content-Type-Options: nosniff');
        readfile($file);
    }

    /** Esegue una callback di un plugin isolando le eccezioni; un errore fatale verrà intercettato da onShutdown. */
    public function run(string $id, callable $fn, mixed ...$args): mixed
    {
        $this->running = $id;
        try { return $fn(...$args); } finally { $this->running = null; }
    }

    // ------------------------------------------------------------ gestione (pannello)

    /** Attiva un plugin: compatibilità, capacità ammesse, impronte, migrazioni. Il backup prima dell'attivazione lo fa il chiamante. */
    public function activate(string $id): void
    {
        $p = $this->discover()[$id] ?? null;
        if (!$p || in_array($p['status'], ['invalid', 'core', 'suspended'], true)) throw new RuntimeException('plugin non attivabile dal runtime');
        if (($c = $this->compatibility($p['manifest'])) !== '') throw new RuntimeException($c);
        $state = $this->state['plugins'][$id] ?? [];
        if ($p['source'] === 'installed') $state['hashes'] = $this->hashTree($p['path']);
        else { $err = $this->verifyFiles($p); if ($err !== '') throw new RuntimeException($err); }
        $api = $this->execute($p);
        foreach (array_keys($api->actions) as $name) if (in_array($name, $this->reserved, true)) throw new RuntimeException("azione $name riservata al Core");
        $state = $this->migrateTo($id, $api, $state);
        $state['enabled'] = true; $state['quarantined'] = false; $state['reason'] = '';
        $state['version'] = $p['manifest']['version']; $state['activated_at'] = gmdate('Y-m-d H:i');
        $this->state['plugins'][$id] = $state;
        $this->writeState();
    }

    /** Esegue le migrazioni in sospeso dopo un aggiornamento del plugin. */
    public function update(string $id): void
    {
        $p = $this->discover()[$id] ?? null;
        if (!$p || empty($this->state['plugins'][$id]['enabled'])) throw new RuntimeException('plugin non attivo');
        $err = $p['source'] === 'core' ? $this->verifyFiles($p) : '';
        if ($err !== '') throw new RuntimeException($err);
        if ($p['source'] === 'installed') $this->state['plugins'][$id]['hashes'] = $this->hashTree($p['path']);
        $this->state['plugins'][$id] = $this->migrateTo($id, $this->execute($p), $this->state['plugins'][$id]);
        $this->state['plugins'][$id]['version'] = $p['manifest']['version'];
        $this->writeState();
    }

    /**
     * Riattiva (interruttore) un plugin già attivato in passato: file ricontrollati contro le impronte registrate,
     * nessuna nuova approvazione. Se ci sono migrazioni in sospeso serve "Aggiorna database" (con backup).
     */
    public function reenable(string $id): void
    {
        $p = $this->discover()[$id] ?? null;
        $state = $this->state['plugins'][$id] ?? [];
        if (!$p || in_array($p['status'], ['invalid', 'core', 'suspended'], true)) throw new RuntimeException('plugin non attivabile dal runtime');
        if (empty($state['activated_at'])) throw new RuntimeException('prima attivazione: approva le capacità con il pulsante Attiva');
        if (($c = $this->compatibility($p['manifest'])) !== '') throw new RuntimeException($c);
        $err = $this->verifyFiles($p);
        if ($err !== '') throw new RuntimeException($err);
        $api = $this->execute($p);
        foreach (array_keys($api->actions) as $name) if (in_array($name, $this->reserved, true)) throw new RuntimeException("azione $name riservata al Core");
        if ($api->lastMigration() > (int)($state['migrated'] ?? 0)) throw new RuntimeException('aggiornamento del database richiesto: usa Aggiorna database');
        $state['enabled'] = true; $state['quarantined'] = false; $state['reason'] = '';
        $this->state['plugins'][$id] = $state;
        $this->writeState();
    }

    /** Interruttore dei plugin gestiti dal Core (manifest managed_by_core): sospende o riprende il loro effetto. */
    public function setSuspended(string $id, bool $suspended): void
    {
        $p = $this->discover()[$id] ?? null;
        if (!$p || !in_array($p['status'], ['core', 'suspended'], true)) throw new RuntimeException('non è un plugin gestito dal Core');
        $this->state['plugins'][$id]['suspended'] = $suspended;
        $this->writeState();
    }

    /** Lettura rapida, senza istanziare il runtime (usata dal collegamento dei plugin gestiti dal Core). */
    public static function isSuspended(string $privateDir, string $id): bool
    {
        $p = $privateDir . '/plugin-runtime.json';
        if (!is_file($p) || is_link($p)) return false;
        $s = json_decode((string)@file_get_contents($p), true);
        return is_array($s) && !empty($s['plugins'][$id]['suspended']);
    }

    /**
     * Lettura rapida, senza istanziare il runtime: il plugin è acceso (attivato, non spento, non in quarantena)?
     * Usata dalle parti pubbliche di un Template (es. api/newsletter.php) per restare silenti quando il plugin è spento.
     */
    public static function isEnabled(string $privateDir, string $id): bool
    {
        $p = $privateDir . '/plugin-runtime.json';
        if (!is_file($p) || is_link($p)) return false;
        $s = json_decode((string)@file_get_contents($p), true);
        $st = is_array($s) ? ($s['plugins'][$id] ?? null) : null;
        return is_array($st) && !empty($st['enabled']) && empty($st['quarantined']);
    }

    public function deactivate(string $id): void
    {
        $this->state['plugins'][$id]['enabled'] = false;
        $this->state['plugins'][$id]['quarantined'] = false;
        $this->writeState();
    }

    /** Toglie la quarantena lasciando il plugin disattivo: va riattivato esplicitamente. */
    public function release(string $id): void
    {
        $this->state['plugins'][$id]['quarantined'] = false;
        $this->state['plugins'][$id]['enabled'] = false;
        $this->state['plugins'][$id]['reason'] = '';
        $this->writeState();
    }

    public function quarantine(string $id, string $reason): void
    {
        $this->state = $this->readState();
        $this->state['plugins'][$id]['quarantined'] = true;
        $this->state['plugins'][$id]['enabled'] = false;
        $this->state['plugins'][$id]['reason'] = mb_substr($reason, 0, 200);
        $this->state['plugins'][$id]['quarantined_at'] = gmdate('Y-m-d H:i');
        $this->writeState();
        error_log('TPS runtime: plugin ' . $id . ' in quarantena');
    }

    private function migrateTo(string $id, TwcPluginApi $api, array $state): array
    {
        $done = (int)($state['migrated'] ?? 0);
        ksort($api->migrations);
        foreach ($api->migrations as $v => $fn) {
            if ($v <= $done) continue;
            if (!$this->pdo) throw new RuntimeException('database non disponibile per le migrazioni');
            $this->run($id, $fn, $this->pdo);
            $state['migrated'] = $v;
            $this->state['plugins'][$id] = $state;
            $this->writeState();
        }
        return $state;
    }

    // ------------------------------------------------------------ cron

    /** Esegue i lavori programmati scaduti dei plugin caricati. @return array<string,string> esito per lavoro */
    public function runCron(int $now): array
    {
        $out = [];
        foreach ($this->plugins as $id => $p) {
            if (!$p['api']) continue;
            foreach ($p['api']->crons as $name => $job) {
                $key = $id . ':' . $name;
                $last = (int)($this->state['cron'][$key] ?? 0);
                if ($now - $last < TWC_RUNTIME_CRON[$job['every']]) { $out[$key] = 'non scaduto'; continue; }
                $this->state['cron'][$key] = $now; $this->writeState();
                try { $this->run($id, $job['fn']); $out[$key] = 'ok'; }
                catch (Throwable $e) { $out[$key] = 'errore: ' . get_class($e); error_log('TPS cron ' . $key . ' ' . get_class($e)); }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ integrità

    private function verifyFiles(array $p): string
    {
        if ($p['source'] === 'core') {
            $list = $p['path'] . '/.twc-files.json';
            if (!is_file($list)) return 'elenco file mancante (.twc-files.json)';
            $expected = json_decode((string)file_get_contents($list), true);
            if (!is_array($expected) || !isset($expected['files']) || !is_array($expected['files'])) return 'elenco file non valido';
            $expected = $expected['files'];
        } else {
            $expected = $this->state['plugins'][$p['id']]['hashes'] ?? null;
            if (!is_array($expected)) return 'impronte mancanti: riattivare il plugin';
        }
        $actual = $this->hashTree($p['path']);
        if ($actual != $expected) {
            $diff = array_keys(array_diff_assoc($actual, $expected) + array_diff_assoc($expected, $actual));
            return 'file diversi da quelli pubblicati: ' . implode(', ', array_slice($diff, 0, 3));
        }
        return '';
    }

    /** Impronte SHA-256 dei file del plugin (escluso l'elenco stesso e lo stato del Plugin Manager). */
    public static function hashTree(string $root): array
    {
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isLink()) throw new RuntimeException('collegamento simbolico nel plugin');
            if (!$f->isFile()) continue;
            $rel = substr($f->getPathname(), strlen($root) + 1);
            if ($rel === '.twc-files.json' || $rel === '.twc-state.json') continue;
            $out[str_replace('\\', '/', $rel)] = hash_file('sha256', $f->getPathname());
        }
        ksort($out);
        return $out;
    }

    // ------------------------------------------------------------ compatibilità e manifest

    private function manifest(string $path): array
    {
        $m = json_decode((string)file_get_contents($path . '/twc-plugin.json'), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($m)) throw new RuntimeException('manifest non valido');
        if (!is_string($m['id'] ?? null) || !preg_match('/^[a-z][a-z0-9-]{2,62}$/D', $m['id'])) throw new RuntimeException('id non valido');
        if (!is_string($m['version'] ?? null) || !preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.-]+)?$/D', $m['version'])) throw new RuntimeException('versione non valida');
        if (!is_string($m['entrypoint'] ?? null) || !preg_match('~^src/[A-Za-z0-9_./-]+\.php$~D', $m['entrypoint']) || str_contains($m['entrypoint'], '..')) throw new RuntimeException('entrypoint non valido');
        if (!is_file($path . '/' . $m['entrypoint'])) throw new RuntimeException('entrypoint mancante');
        $m['capabilities'] = array_values(array_filter((array)($m['capabilities'] ?? []), 'is_string'));
        $m['name'] = is_string($m['name'] ?? null) ? mb_substr($m['name'], 0, 120) : $m['id'];
        return $m;
    }

    /** '' se compatibile, altrimenti il motivo. */
    public function compatibility(array $m): string
    {
        if (($m['api'] ?? null) !== TWC_RUNTIME_API) return 'API non supportata';
        $unknown = array_diff($m['capabilities'] ?? [], TWC_RUNTIME_CAPABILITIES);
        if ($unknown) return 'capacità non supportate: ' . implode(', ', $unknown);
        $req = (string)($m['requires_core'] ?? '');
        if ($req !== '') {
            if (!preg_match('/^(>=|<=|>|<|=|==)?\s*([0-9]+\.[0-9]+\.[0-9]+)$/D', $req, $r)) return 'requisito del Core non valido';
            if (!version_compare($this->coreVersion, $r[2], $r[1] === '' ? '>=' : ($r[1] === '=' ? '==' : $r[1]))) return 'richiede Core ' . $req;
        }
        return '';
    }

    // ------------------------------------------------------------ stato

    private function readState(): array
    {
        $p = $this->privateDir . '/plugin-runtime.json';
        if (!file_exists($p)) return ['plugins' => [], 'cron' => []];
        if (is_link($p) || (fileperms($p) & 0777) !== 0600) throw new RuntimeException('stato del runtime non sicuro');
        $s = json_decode((string)file_get_contents($p), true);
        return is_array($s) ? $s + ['plugins' => [], 'cron' => []] : ['plugins' => [], 'cron' => []];
    }

    private function writeState(): void
    {
        $p = $this->privateDir . '/plugin-runtime.json';
        $tmp = $this->privateDir . '/.plugin-runtime-' . bin2hex(random_bytes(6)) . '.tmp';
        $fp = fopen($tmp, 'xb');
        if (!$fp) throw new RuntimeException('stato del runtime');
        try { chmod($tmp, 0600); fwrite($fp, json_encode($this->state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)); fflush($fp); }
        finally { fclose($fp); }
        if (!rename($tmp, $p)) { @unlink($tmp); throw new RuntimeException('stato del runtime'); }
    }

    public function state(string $id): array { return $this->state['plugins'][$id] ?? []; }

    /** Errore fatale mentre girava codice di un plugin → quarantena (la richiesta successiva non lo carica). */
    public function onShutdown(): void
    {
        $e = error_get_last();
        if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR], true)) return;
        $id = $this->running;
        if ($id === null) {
            foreach ($this->plugins as $pid => $p) if (str_starts_with((string)$e['file'], $p['path'] . '/')) { $id = $pid; break; }
        }
        if ($id !== null) { try { $this->quarantine($id, 'errore fatale: ' . mb_substr((string)$e['message'], 0, 150)); } catch (Throwable) {} }
    }
}
