<?php
// Finto server InPost Global per i test (php -S). Registra ogni richiesta in $INPOST_FAKE_DIR/log.jsonl.
declare(strict_types=1);
$dir = getenv('INPOST_FAKE_DIR') ?: sys_get_temp_dir();
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = file_get_contents('php://input');
$h = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
file_put_contents("$dir/log.jsonl", json_encode(['m' => $_SERVER['REQUEST_METHOD'], 'p' => $path, 'h' => $h, 'b' => $body])."\n", FILE_APPEND);
$json = function (int $code, $data, string $type = 'application/json') { http_response_code($code); header('Content-Type: '.$type); echo json_encode($data); exit; };
$bearer = $h['authorization'] ?? '';
if ($path === '/oauth2/token') {
 parse_str($body, $f);
 if (($h['authorization'] ?? '') !== 'Basic '.base64_encode('test-id:test-secret')) $json(401, ['error' => 'invalid_client']);
 if (($f['grant_type'] ?? '') !== 'client_credentials') $json(400, ['error' => 'unsupported_grant_type']);
 if (str_contains((string)($f['scope'] ?? ''), 'api:returns:write')) $json(400, ['error' => 'invalid_scope', 'error_description' => 'scope not allowed']);
 $json(200, ['access_token' => 'tok-'.md5((string)$f['scope']), 'token_type' => 'Bearer', 'expires_in' => 599, 'scope' => $f['scope']]);
}
if (!str_starts_with($bearer, 'Bearer tok-')) $json(401, ['type' => 'TokenInvalid', 'title' => 'Unauthorized', 'status' => 401]);
if ($path === '/account/v1/organizations') $json(200, [['id' => '6f1c2d3e-0000-4000-8000-000000000001', 'name' => 'ALOISIO ELETTRONICA', 'type' => 'COMPANY', 'status' => 'ACTIVE', 'operationalRegion' => 'IT', 'parent' => null]]);
if (preg_match('#^/shipping/v2/organizations/([^/]+)/shipments$#', $path, $m) && $_SERVER['REQUEST_METHOD'] === 'POST') {
 $p = json_decode($body, true);
 if (($p['recipient']['firstName'] ?? '') === 'Errore') $json(400, ['type' => 'ValidationFailed', 'title' => 'Validation failed', 'status' => 400, 'detail' => 'Invalid', 'errors' => ['shipment.destination.pointId' => ['unknown point']]]);
 if (($p['recipient']['firstName'] ?? '') === 'Crash') $json(500, ['type' => 'InternalServerError', 'title' => 'Internal', 'status' => 500, 'detail' => 'contact support id X1']);
 $dedup = $h['x-deduplication-id'] ?? '';
 $f = "$dir/dedup.json"; $map = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
 if (!isset($map[$dedup])) { $map[$dedup] = '6200'.str_pad((string)(count($map) + 1), 20, '0', STR_PAD_LEFT); file_put_contents($f, json_encode($map)); }
 $json(201, ['trackingNumber' => $map[$dedup], 'parcels' => [['parcelNumbers' => [['carrier' => 'inPost', 'id' => 'parcelNumber', 'value' => $map[$dedup]]]]]]);
}
if (preg_match('#^/shipping/v2/organizations/([^/]+)/shipments/([^/]+)/label$#', $path, $m)) {
 if (($h['accept'] ?? '') !== 'application/pdf;format=A4') $json(406, ['title' => 'Not acceptable']);
 if (str_ends_with($m[2], '2')) $json(200, ['label' => ['content' => base64_encode("%PDF-1.4 json-label ".$m[2])]]);
 http_response_code(200); header('Content-Type: application/pdf'); echo "%PDF-1.4 raw-label ".$m[2]; exit;
}
$json(404, ['title' => 'Not found']);
