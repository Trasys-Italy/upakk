<?php
declare(strict_types=1);
// Collegamento tra il TPS Core di uPakk e il plugin comune TPS Security (tps/plugins/tps-security).
// In produzione/staging il plugin è pubblicato in backend/plugins/tps-security/ dai workflow; nel repository sta in tps/plugins/.
if (PHP_SAPI !== 'cli' && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
function tpsSecuritySrc(): ?string {
 foreach ([dirname(__DIR__).'/plugins/tps-security/src', dirname(__DIR__, 2).'/tps/plugins/tps-security/src'] as $d) if (is_file($d.'/TpsSecurity.php')) return $d;
 return null;
}
// Se la cartella del plugin è stata rimossa (FTP / cPanel) il pannello continua a funzionare, senza protezione anti-spam.
if (tpsSecuritySrc() !== null) { require_once tpsSecuritySrc().'/TpsSecurity.php'; require_once tpsSecuritySrc().'/admin.php'; }
else { if (!defined('TPS_SECURITY_ACTIONS')) define('TPS_SECURITY_ACTIONS', ['tps_security_save']); error_log('TPS Security non installato: protezione anti-spam assente'); }
/** Servizio protetto per ciascuna azione dei moduli pubblici del Core. */
const TPS_SECURITY_CORE_ACTIONS = [
 'login' => 'login',
 'reset_begin' => 'password_recovery', 'master_begin' => 'password_recovery', 'staff_recovery_verify' => 'password_recovery',
 'token' => 'registration', 'activation_verify' => 'registration',
];
function tpsSecurity(): ?TpsSecurity {
 static $s = false;
 if (!class_exists('TpsSecurity', false)) return null;
 // Interruttore nella pagina Plugin: TPS Security sospeso = nessuna protezione finché non viene riacceso.
 if (function_exists('webCorePrivateDir') && class_exists('TwcRuntime', false)) { try { if (TwcRuntime::isSuspended(webCorePrivateDir(WEB_CORE_ENVIRONMENT), 'tps-security')) return null; } catch (Throwable) {} }
 elseif (function_exists('webCorePrivateDir')) { try { $rs = webCorePrivateDir(WEB_CORE_ENVIRONMENT).'/plugin-runtime.json'; if (is_file($rs) && !empty(json_decode((string)file_get_contents($rs), true)['plugins']['tps-security']['suspended'])) return null; } catch (Throwable) {} }
 if ($s === false) { try { $s = TpsSecurity::fromCore(WEB_CORE_ENVIRONMENT); $s->config(); } catch (Throwable $e) { error_log('TPS Security unavailable '.get_class($e)); $s = null; } }
 return $s;
}
/** Widget per il servizio collegato all'azione (stringa vuota se non protetto). */
function tpsSecurityWidgetFor(string $service): string { $s = tpsSecurity(); return $s ? $s->widget($service) : ''; }
/** CSP del pannello: Cloudflare ammesso quando le chiavi sono configurate e nella pagina Sicurezza, dove si provano chiavi nuove. */
function tpsSecurityCsp(): string {
 $sec = tpsSecurity();
 $cf = $sec && ($sec->ready() || ($_GET['section'] ?? null) === 'security') ? ' https://challenges.cloudflare.com' : '';
 return "default-src 'none'; style-src 'self'; script-src 'self'$cf; img-src 'self'; frame-src".($cf !== '' ? $cf : " 'none'")."; connect-src 'self'$cf; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";
}
/** Verifica Turnstile per un POST del Core. @return TpsSecurityResult|null null = azione non protetta */
function tpsSecurityGuardPost(array $post, string $ip): ?TpsSecurityResult {
 $service = TPS_SECURITY_CORE_ACTIONS[(string)($post['action'] ?? '')] ?? null;
 $s = tpsSecurity();
 if ($service === null || !$s) return null;
 return $s->verify($service, (string)($post['cf-turnstile-response'] ?? ''), $ip);
}
/** Avviso dopo un controllo non superato (una volta sola). */
function tpsSecurityNotice(): string {
 if (empty($_SESSION['tps_security_block'])) return '';
 unset($_SESSION['tps_security_block']);
 return '<p role="alert">'.(function_exists('te') ? te('Controllo anti-spam non superato: completalo e riprova.') : 'Controllo anti-spam non superato: completalo e riprova.').'</p>';
}
