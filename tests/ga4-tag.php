<?php
declare(strict_types=1);
// public/api/ga4.php (SEO Manager 0.7.0): script del consenso GA4 solo in produzione, con plugin acceso e misurazione attivata.
// L'endpoint gira in un sito di prova come quello pubblicato: <tmp>/site/api, <tmp>/site/backend (con backend/plugins).
function ok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }
function rmtree(string $d): void { foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) { $f->isLink() || !$f->isDir() ? unlink($f->getPathname()) : rmdir($f->getPathname()); } rmdir($d); }
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/ga4-tag-' . bin2hex(random_bytes(4));
$priv = $tmp . '/private'; $data = $priv . '/plugin-data/tps-seo-manager';
mkdir($data, 0700, true); mkdir($tmp . '/site/api', 0700, true); mkdir($tmp . '/site/backend/plugins', 0700, true);
copy($root . '/public/api/ga4.php', $tmp . '/site/api/ga4.php');
foreach (['site-config.php', 'site.php', 'plugin-runtime.php'] as $f) copy($root . '/backend/' . $f, $tmp . '/site/backend/' . $f);
$host = (require $root . '/backend/site.php')['environments']['production']['host'];
$set = static function (bool $plugin, array $s) use ($priv, $data): void {
    file_put_contents($priv . '/plugin-runtime.json', json_encode(['plugins' => ['tps-seo-manager' => ['enabled' => $plugin, 'quarantined' => false]], 'cron' => []]));
    file_put_contents($data . '/settings.json', json_encode($s));
};
$call = static function (string $host, bool $https = true) use ($tmp, $priv): string {
    file_put_contents($tmp . '/boot.php', '<?php ' . ($https ? '$_SERVER["HTTPS"]="on";' : '') . '$_SERVER["HTTP_HOST"]=' . var_export($host, true) . ';require ' . var_export($tmp . '/site/api/ga4.php', true) . ';');
    return (string)shell_exec('TWC_PRIVATE_DIR=' . escapeshellarg($priv) . ' php ' . escapeshellarg($tmp . '/boot.php') . ' 2>/dev/null');
};
$off = static fn(string $js): bool => trim($js) === '/* GA4 non attivo */';
try {
    $on = ['ga4_tag_on' => true, 'ga4_tag_id' => 'G-ABC1234567', 'ga4_property' => '123456789'];
    $set(true, $on);
    ok($off($call($host)), 'plugin assente dal sito: script vuoto');
    symlink($root . '/tps/plugins/tps-seo-manager', $tmp . '/site/backend/plugins/tps-seo-manager');
    $js = $call($host);
    ok(str_contains($js, "'G-ABC1234567'") && !str_contains($js, '__TPS_GA4_ID__') && !str_contains($js, '123456789'), 'attivo: script con il solo ID misurazione');
    ok($off($call('staging.example.test')) && $off($call($host, false)), 'host sconosciuto o senza HTTPS: script vuoto');
    $set(false, $on); ok($off($call($host)), 'plugin spento: script vuoto');
    $set(true, ['ga4_tag_on' => false] + $on); ok($off($call($host)), 'misurazione spenta: script vuoto');
    $set(true, ['ga4_tag_id' => "G-1';alert(1);'"] + $on); ok($off($call($host)), 'ID alterato: script vuoto');
    unlink($data . '/settings.json'); ok($off($call($host)), 'mai configurato: script vuoto');
    $starter = $root . '/tps/themes/tps-starter/public/api/ga4.php';
    ok(!is_file($starter) || sha1_file($starter) === sha1_file($root . '/public/api/ga4.php'), 'stesso file nel modello dei nuovi siti');
} finally { rmtree($tmp); }
echo "Script consenso GA4: OK\n";
