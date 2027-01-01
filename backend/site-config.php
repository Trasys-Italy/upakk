<?php
declare(strict_types=1);
// Trasys Web Core — resolver di configurazione per istanza.
// Sostituisce dominio, percorsi privati, nomi DB e sessione scritti nel codice di Fotovoltaico Pro.

function webCoreSiteDefinition(?array $override = null): array {
 static $site = null;
 if ($override !== null) { $site = webCoreValidateSite($override); return $site; }
 if ($site === null) { $site = webCoreValidateSite(require __DIR__.'/site.php'); }
 return $site;
}

function webCoreValidateSite(mixed $s): array {
 if (!is_array($s)) throw new RuntimeException('site');
 foreach (['project','slug','owner','domain','version','session_prefix','private_dir'] as $k) {
  if (!is_string($s[$k] ?? null) || $s[$k] === '') throw new RuntimeException('site '.$k);
 }
 foreach (['brand','legal_name'] as $k) if (isset($s[$k]) && (!is_string($s[$k]) || $s[$k] === '' || preg_match('/[\x00-\x1F<>]/', $s[$k]))) throw new RuntimeException('site '.$k);
 if (!preg_match('/^[a-z0-9-]{2,40}$/D', $s['slug']) || !preg_match('/^[A-Za-z0-9]{2,12}$/D', $s['session_prefix'])
  || !preg_match('/^[a-z0-9_.-]{2,64}$/D', $s['private_dir']) || str_contains($s['private_dir'], '..')) throw new RuntimeException('site format');
 if (isset($s['antispam_services']) && (!is_array($s['antispam_services']) || array_filter($s['antispam_services'], fn($x) => !is_string($x) || !preg_match('/^[a-z_]{2,30}$/D', $x)))) throw new RuntimeException('site antispam_services');
 if (!is_array($s['environments'] ?? null) || $s['environments'] === []) throw new RuntimeException('site environments');
 foreach ($s['environments'] as $name => $env) {
  if (!in_array($name, ['staging','production'], true) || !is_array($env) || !is_string($env['host'] ?? null)
   || !preg_match('/^[a-z0-9.-]{3,253}$/D', $env['host']) || !is_bool($env['enabled'] ?? null)
   || !is_string($env['db_name_pattern'] ?? null) || @preg_match($env['db_name_pattern'], '') === false) throw new RuntimeException('site env '.$name);
 }
 foreach ($s['environments'] as $name => $env) {
  if (isset($env['sections_off']) && (!is_array($env['sections_off']) || array_filter($env['sections_off'], fn($x) => !is_string($x) || !preg_match('/^[a-z]{2,20}$/D', $x)))) throw new RuntimeException('site env '.$name.' sections');
 }
 return $s;
}

/** false se la sezione è spenta nell'ambiente (es. e-commerce sul portale di produzione). */
function webCoreSectionEnabled(string $section, ?string $env = null): bool {
 $env ??= defined('WEB_CORE_ENVIRONMENT') ? WEB_CORE_ENVIRONMENT : null;
 if ($env === null) return true;
 return !in_array($section, webCoreSiteDefinition()['environments'][$env]['sections_off'] ?? [], true);
}

/** Ambiente dedotto dall'host richiesto; null se host sconosciuto, ambiente disattivato o connessione non HTTPS. */
function webCoreEnvironmentFor(array $server, ?array $site = null): ?string {
 $site ??= webCoreSiteDefinition();
 if (empty($server['HTTPS']) || $server['HTTPS'] === 'off') return null;
 $host = strtolower((string)($server['HTTP_HOST'] ?? ''));
 foreach ($site['environments'] as $name => $env) {
  if ($env['enabled'] && hash_equals($env['host'], $host)) return $name;
 }
 return null;
}

/** Interrompe con 403 se la richiesta non è per un ambiente abilitato. */
function webCoreRequireEnvironment(): string {
 $env = webCoreEnvironmentFor($_SERVER);
 if ($env === null) { http_response_code(403); exit; }
 if (!defined('WEB_CORE_ENVIRONMENT')) define('WEB_CORE_ENVIRONMENT', $env);
 if (!defined('WEB_CORE_DOMAIN')) define('WEB_CORE_DOMAIN', webCoreSiteDefinition()['domain']);
 return $env;
}

function webCoreHost(string $env): string { return webCoreSiteDefinition()['environments'][$env]['host']; }
function webCoreBackendBase(string $env): string { return 'https://'.webCoreHost($env).'/backend/'; }
/** Nome del marchio come si scrive nei testi (site.php "brand"); se manca, il nome del progetto. */
function webCoreBrand(): string { $s = webCoreSiteDefinition(); return $s['brand'] ?? $s['project']; }
function webCoreProjectName(): string { return webCoreSiteDefinition()['project']; }
function webCoreEnvironmentLabel(string $env): string { return $env === 'production' ? 'Produzione' : 'Staging'; }
function webCoreSessionName(string $env): string { return '__Secure-'.webCoreSiteDefinition()['session_prefix'].($env === 'production' ? 'prod' : 'stage'); }
function webCoreRecoveryFilename(string $env): string {
 return preg_replace('/[^A-Za-z0-9-]/', '', webCoreProjectName()).'-'.($env === 'production' ? 'Produzione' : 'Staging').'-Recovery.txt';
}

/** Directory privata dell'ambiente, fuori dal webroot. */
function webCorePrivateDir(string $env, ?string $home = null, ?string $override = null): string {
 $override ??= getenv('TWC_PRIVATE_DIR') ?: null;
 if (is_string($override) && $override !== '') {
  if ($override[0] !== '/' || str_contains($override, '..')) throw new RuntimeException('private override');
  return rtrim($override, '/');
 }
 if ($home === null) {
  if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) { $pw = posix_getpwuid(posix_geteuid()); $home = is_array($pw) ? ($pw['dir'] ?? null) : null; }
  $home ??= getenv('HOME') ?: null;
 }
 if (!is_string($home) || $home === '' || $home[0] !== '/') throw new RuntimeException('home');
 return rtrim($home, '/').'/'.webCoreSiteDefinition()['private_dir'].'/'.$env;
}

/** Valida la configurazione privata contro l'ambiente: impedisce incroci staging/produzione. */
function webCoreDatabaseConfig(mixed $cfg, string $env): array {
 if (!is_array($cfg) || ($cfg['environment'] ?? '') !== $env || !is_array($cfg['database'] ?? null)) throw new RuntimeException('environment');
 $db = $cfg['database'];
 $pattern = webCoreSiteDefinition()['environments'][$env]['db_name_pattern'];
 foreach (['name','user','password'] as $k) if (!is_string($db[$k] ?? null) || $db[$k] === '') throw new RuntimeException('database '.$k);
 if (($db['host'] ?? 'localhost') !== 'localhost' || !preg_match($pattern, $db['name']) || !preg_match('/^[a-z0-9_]{1,80}$/D', $db['user'])
  || $db['password'] === 'INSERISCI_PASSWORD_MYSQL') throw new RuntimeException('environment');
 $port = $db['port'] ?? 3306;
 if (!is_int($port) || $port < 1 || $port > 65535) throw new RuntimeException('database port');
 return ['name' => $db['name'], 'user' => $db['user'], 'password' => $db['password'], 'host' => 'localhost', 'port' => $port];
}

function webCorePdo(array $db): PDO {
 $pdo = new PDO('mysql:host=localhost;port='.$db['port'].';dbname='.$db['name'].';charset=utf8mb4', $db['user'], $db['password'],
  [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 5]);
 if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $db['name']) throw new RuntimeException('database mismatch');
 return $pdo;
}

/** Legge la chiave d'istanza: 32 byte grezzi oppure gli stessi in base64 (formato scritto dai workflow di provisioning). */
function webCoreDecodeKey(string $raw): string {
 if (strlen($raw) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) return $raw;
 $t = trim($raw);
 if (preg_match('/^[A-Za-z0-9+\/]{43}=$/D', $t)) { $k = base64_decode($t, true); if (is_string($k) && strlen($k) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) return $k; }
 throw new RuntimeException('key');
}
