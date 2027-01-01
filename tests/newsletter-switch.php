<?php
declare(strict_types=1);
// Newsletter "silente" (decisione del titolare, 03/12/2026): con tps-newsletter-social spento nel pannello del Core,
// action=status → enabled:false (il modulo del tema resta nascosto), iscrizioni/conferme/invii → "disattivo",
// cancellazione sempre possibile. L'adattatore gira in un sito di prova: <tmp>/site/api, <tmp>/site/backend, <tmp>/tps/plugins.
require __DIR__ . '/../backend/plugin-runtime.php';
function ok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }
function rmtree(string $d): void { if (!is_dir($d) || is_link($d)) { @unlink($d); return; } foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) { $f->isLink() || !$f->isDir() ? unlink($f->getPathname()) : rmdir($f->getPathname()); } rmdir($d); }

$tmp = sys_get_temp_dir() . '/nl-switch-' . bin2hex(random_bytes(4));
$priv = $tmp . '/private'; mkdir($priv, 0700, true);
mkdir($tmp . '/site/api', 0700, true); mkdir($tmp . '/tps/plugins', 0700, true);
copy(__DIR__ . '/../public/api/newsletter.php', $tmp . '/site/api/newsletter.php');
symlink(realpath(__DIR__ . '/../backend'), $tmp . '/site/backend');
symlink(realpath(__DIR__ . '/../tps/plugins/tps-newsletter-social'), $tmp . '/tps/plugins/tps-newsletter-social');
$state = static function (?array $st) use ($priv): void {
    $p = $priv . '/plugin-runtime.json';
    if ($st === null) { @unlink($p); return; }
    file_put_contents($p, json_encode(['plugins' => ['tps-newsletter-social' => $st], 'cron' => []])); chmod($p, 0600);
};
$call = static function (string $method, array $params, string $host = 'www.upakk.com') use ($tmp, $priv): array {
    $boot = '<?php $_SERVER["HTTPS"]="on";$_SERVER["HTTP_HOST"]=' . var_export($host, true) . ';$_SERVER["REQUEST_METHOD"]=' . var_export($method, true) . ';$_SERVER["REMOTE_ADDR"]="192.0.2.7";'
        . ($method === 'POST' ? '$_POST=' : '$_GET=') . var_export($params, true) . ';require ' . var_export($tmp . '/site/api/newsletter.php', true) . ';';
    file_put_contents($tmp . '/boot.php', $boot);
    $out = (string)shell_exec('TWC_PRIVATE_DIR=' . escapeshellarg($priv) . ' php ' . escapeshellarg($tmp . '/boot.php') . ' 2>/dev/null');
    return json_decode($out, true) ?? ['raw' => $out];
};
try {
    // Lettura dello stato
    $state(null); ok(!TwcRuntime::isEnabled($priv, 'tps-newsletter-social'), 'mai attivato = spento');
    $state(['enabled' => true, 'quarantined' => false]); ok(TwcRuntime::isEnabled($priv, 'tps-newsletter-social'), 'acceso');
    $state(['enabled' => true, 'quarantined' => true]); ok(!TwcRuntime::isEnabled($priv, 'tps-newsletter-social'), 'quarantena = spento');
    $state(['enabled' => false]); ok(!TwcRuntime::isEnabled($priv, 'tps-newsletter-social'), 'spento');

    // Spento: silente
    ok($call('GET', ['action' => 'status']) === ['enabled' => false], 'status spento');
    ok(($call('POST', ['action' => 'subscribe', 'email' => 'a@example.test', 'consent' => '1', 'lang' => 'it'])['state'] ?? '') === 'disattivo', 'iscrizione bloccata');
    ok(($call('GET', ['action' => 'confirm', 't' => 'x'])['state'] ?? '') === 'disattivo', 'conferma bloccata');
    ok(($call('GET', ['action' => 'stats'])['state'] ?? '') === 'disattivo', 'statistiche e invii bloccati');
    ok(($call('GET', ['action' => 'antispam'])['state'] ?? '') === 'disattivo', 'antispam non caricato');
    ok(($call('GET', ['action' => 'unsubscribe', 't' => 'x'])['state'] ?? '') !== 'disattivo', 'cancellazione sempre possibile');
    ok(($call('POST', ['action' => 'unsubscribe_request', 'email' => 'non-valida'])['state'] ?? '') === 'email', 'richiesta di cancellazione sempre possibile');
    ok($call('GET', ['action' => 'status'], 'evil.example') === ['enabled' => false], 'host sconosciuto = spento');

    // Acceso: il servizio risponde
    $state(['enabled' => true, 'quarantined' => false]);
    ok($call('GET', ['action' => 'status']) === ['enabled' => true], 'status acceso');
    ok(($call('POST', ['action' => 'subscribe', 'email' => 'non-valida', 'consent' => '1', 'lang' => 'it'])['state'] ?? '') === 'email', 'iscrizione gestita dal plugin');
    echo "Newsletter silente con il plugin spento: OK\n";
} finally { rmtree($tmp); }
