<?php
declare(strict_types=1);
// OAuth relay: no session here (Strict cookies). A same-origin click returns to the authenticated technical panel.
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Content-Type: text/html; charset=UTF-8');
$state = $_GET['state'] ?? '';
$code = $_GET['code'] ?? '';
if (!is_string($state) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $state) || !is_string($code) || strlen($code) > 4096) {
    http_response_code(400);
    echo '<!doctype html><html lang="it"><meta charset="utf-8"><title>Collegamento non valido</title><p>Collegamento OAuth non valido. Riapri SEO Manager.</p></html>';
    exit;
}
$target = './?' . http_build_query(['section' => 'p-tps-seo-manager-seo-manager', 'gsc_oauth_state' => $state, 'gsc_oauth_code' => $code], '', '&', PHP_QUERY_RFC3986);
echo '<!doctype html><html lang="it"><meta charset="utf-8"><title>Collegamento Google</title><h1>Collegamento Google</h1><p>Completa il collegamento nella sessione tecnica già aperta.</p><p><a rel="noreferrer" href="' . htmlspecialchars($target, ENT_QUOTES, 'UTF-8') . '">Completa collegamento</a></p></html>';
