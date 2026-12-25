<?php
declare(strict_types=1);
// TPS Core — API di lettura Analytics/SEO per gli agenti AI (Muse, Claude) (backend/analytics-api-core.php).
//   GET /backend/analytics-api.php?route=status|traffic|gsc-summary|gsc-queries|gsc-pages|
//       gsc-page-queries|indexing|health|crawlers|bing|pagespeed|opportunities|keywords|ga4-summary
//   Header: Authorization: Bearer <chiave> oppure X-TPS-Analytics-Key: <chiave>
//   (stessa chiave; il secondo trasporto serve dove Authorization non arriva a PHP)
// Sola lettura sui dati aggregati del plugin TPS SEO Manager. Nessuna sessione, nessun cookie.
// Senza chiave configurata risponde 503 not_configured; con chiave errata 401 generico.
// Vedi docs/tps/ANALYTICS-API.md.
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
$send = static function (int $code, array $body, array $headers = []): never {
    http_response_code($code);
    foreach ($headers as $name => $value) header($name . ': ' . $value);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
require __DIR__ . '/analytics-api-core.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    $send(405, ['error' => ['code' => 'method_not_allowed', 'message' => 'solo GET']], ['Allow' => 'GET']);
}
require __DIR__ . '/site-config.php';
$env = webCoreEnvironmentFor($_SERVER);
if ($env === null) $send(403, ['error' => ['code' => 'forbidden', 'message' => 'ambiente non valido']]);
define('WEB_CORE_ENVIRONMENT', $env);
try {
    $dir = webCorePrivateDir($env);
    $headers = function_exists('getallheaders') ? (getallheaders() ?: null) : null;
    if ($headers === null && function_exists('apache_request_headers')) {
        $headers = apache_request_headers() ?: null;
    }
    $server = $_SERVER;
    if (function_exists('apache_getenv')) {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $name) {
            $value = apache_getenv($name, true);
            if (is_string($value) && trim($value) !== '' && empty($server[$name])) $server[$name] = $value;
        }
    }
    $auth = TpsAnalyticsApi::authorizationHeader($server, $headers);
    $apiKey = TpsAnalyticsApi::apiKeyHeader($server, $headers);
    // Prima il controllo chiave senza database: 503 se non configurata, 401 se errata.
    $gate = new TpsAnalyticsApi(null, $dir, $dir . '/plugin-data/tps-seo-manager');
    if (TpsAnalyticsApi::loadKeys($dir) === []) {
        $res = $gate->handle('GET', $_GET, $auth, (string)($_SERVER['REMOTE_ADDR'] ?? ''), null, $apiKey);
        $send($res['code'], $res['body'], $res['headers']);
    }
    $pdo = null;
    try {
        $pdo = webCorePdo(webCoreDatabaseConfig(require $dir . '/config.php', $env));
    } catch (Throwable) {
        $pdo = null; // handle() risponde 503 source_unavailable dopo l'autenticazione
    }
    $api = new TpsAnalyticsApi($pdo, $dir, $dir . '/plugin-data/tps-seo-manager');
    $res = $api->handle('GET', $_GET, $auth, (string)($_SERVER['REMOTE_ADDR'] ?? ''), null, $apiKey);
    $send($res['code'], $res['body'], $res['headers']);
} catch (Throwable $e) {
    error_log('TPS analytics API: ' . get_class($e));
    $send(500, ['error' => ['code' => 'internal_error', 'message' => 'errore interno']]);
}
