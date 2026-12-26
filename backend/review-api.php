<?php
declare(strict_types=1);
// TPS Core — API bozze da approvare per gli agenti AI (Muse) (backend/review-api-core.php).
//   POST /backend/review-api.php?route=draft        deposito bozza (JSON)
//   GET  /backend/review-api.php?route=decisions&status=approved&undistributed=1
//   POST /backend/review-api.php?route=ack          conferma distribuzione social
//   GET  /backend/review-api.php?route=status
//   Header: X-TPS-Review-Key: <chiave> oppure Authorization: Bearer <chiave>
// Chiave dedicata generata nel pannello operativo, sezione "Bozze da approvare".
// Nessuna sessione, nessun cookie. Vedi docs/tps/BOZZE-DA-APPROVARE.md.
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
require __DIR__ . '/review-api-core.php';
require __DIR__ . '/site-config.php';
$env = webCoreEnvironmentFor($_SERVER);
if ($env === null) $send(403, ['error' => ['code' => 'forbidden', 'message' => 'ambiente non valido']]);
define('WEB_CORE_ENVIRONMENT', $env);
try {
    $dir = webCorePrivateDir($env);
    $headers = function_exists('getallheaders') ? (getallheaders() ?: null) : null;
    if ($headers === null && function_exists('apache_request_headers')) $headers = apache_request_headers() ?: null;
    $server = $_SERVER;
    if (function_exists('apache_getenv')) {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $name) {
            $value = apache_getenv($name, true);
            if (is_string($value) && trim($value) !== '' && empty($server[$name])) $server[$name] = $value;
        }
    }
    $auth = TpsAnalyticsApi::authorizationHeader($server, $headers);
    $apiKey = TpsReviewApi::apiKeyHeader($server, $headers);
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $json = null;
    if ($method === 'POST') {
        $raw = (string)file_get_contents('php://input', false, null, 0, 12 * 1024 * 1024 + 1);
        if (strlen($raw) > 12 * 1024 * 1024) $send(413, ['error' => ['code' => 'too_large', 'message' => 'corpo oltre 12 MB']]);
        $json = json_decode($raw, true);
        if (!is_array($json)) $send(400, ['error' => ['code' => 'bad_request', 'message' => 'JSON non valido']]);
    }
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $baseUrl = 'https://' . $host;
    $pdo = null;
    try { $pdo = webCorePdo(webCoreDatabaseConfig(require $dir . '/config.php', $env)); }
    catch (Throwable) { $pdo = null; }
    $api = new TpsReviewApi($pdo, $dir, $baseUrl);
    $res = $api->handle($method, $_GET, $json, $auth, (string)($_SERVER['REMOTE_ADDR'] ?? ''), null, $apiKey);
    $send($res['code'], $res['body'], $res['headers']);
} catch (Throwable $e) {
    error_log('TPS review API: ' . get_class($e));
    $send(500, ['error' => ['code' => 'internal_error', 'message' => 'errore interno']]);
}
