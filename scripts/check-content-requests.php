<?php
declare(strict_types=1);
// CI: prova le richieste in content-requests/*.json su una copia del database (SQLite in memoria, contenuti attuali dei
// Markdown), con le stesse regole del server (TpsContentCli::apply). Una richiesta che qui fallisce fallirebbe anche in produzione.
//   php scripts/check-content-requests.php                      (serve Node e npm install per l'export dei Markdown)
//   php scripts/check-content-requests.php --out anteprima.json  scrive anche l'export risultante, per un'anteprima locale:
//   TPS_CONTENT_SOURCE=export TPS_CONTENT_EXPORT=anteprima.json npm run build && node scripts/check-seo.mjs
$root = dirname(__DIR__);
require $root . '/backend/content/content-core.php';
$files = glob($root . '/content-requests/*.json') ?: [];
$outAt = array_search('--out', $argv, true); $outFile = $outAt !== false ? ($argv[$outAt + 1] ?? null) : null;
if (!$files && $outFile === null) { echo "Nessuna richiesta da controllare.\n"; exit(0); }
$tmp = sys_get_temp_dir() . '/ce-req-' . bin2hex(random_bytes(4)) . '.json';
exec('cd ' . escapeshellarg($root) . ' && node scripts/content-export-md.mjs --out ' . escapeshellarg($tmp) . ' 2>&1', $o, $rc);
if ($rc !== 0) { fwrite(STDERR, "export dei Markdown non riuscito\n"); exit(1); }
$md = json_decode((string)file_get_contents($tmp), true); unlink($tmp);
$schemas = $root . '/backend/content-schemas';
$cfg = json_decode((string)file_get_contents($schemas . '/types.json'), true);
$fail = 0;
sort($files);
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$table = static fn(string $n): string => 'twc_p_tps_content_editor_' . $n;
TpsContentStore::migrate1($pdo, $table); TpsContentStore::migrate2($pdo, $table); TpsContentStore::migrate3($pdo, $table); TpsContentStore::migrate4($pdo, $table);
$store = new TpsContentStore($pdo, $table, $schemas, $cfg['types']);
$store->setLanguages($cfg['languages']['source'], $cfg['languages']['targets']);
// Dashboard SEO di prova (plugin TPS SEO Manager sullo stesso database): l'operazione track viene provata per davvero.
// Le parole già seguite in produzione qui non ci sono: i conflitti con la dashboard vera li segnala solo il server.
$seoDir = $root . '/tps/plugins/tps-seo-manager';
foreach (['TpsSeoDb' => 'Db.php', 'TpsSeoAccessLog' => 'AccessLog.php', 'TpsSeoGsc' => 'SearchConsole.php', 'TpsSeoGa4' => 'Ga4.php', 'TpsSeoHealth' => 'SiteHealth.php', 'TpsSeoBing' => 'Providers.php', 'TpsSeoManager' => 'Manager.php', 'TpsSeoReport' => 'Report.php'] as $class => $file) if (!class_exists($class, false)) require_once $seoDir . '/src/' . $file;
$seoTable = static fn(string $n): string => 'twc_p_tps_seo_manager_' . $n;
TpsSeoDb::migrate1($pdo, $seoTable);
$seoData = sys_get_temp_dir() . '/ce-seo-' . bin2hex(random_bytes(4)); mkdir($seoData, 0700);
$seo = new TpsSeoManager(new TpsSeoDb($pdo, $seoTable), $seoData, $seoDir);
$services = static fn(string $name): mixed => $name === 'seo.keywords' ? ['track' => fn(array $k, string $t, string $a): array => $seo->trackKeywords($k, $t, $a)] : null;
$r = $store->import($md);
if ($r['errors']) { fwrite(STDERR, "contenuti dei Markdown non validi\n"); exit(1); }
foreach ($files as $f) {
    $name = basename($f);
    try {
        $out = TpsContentCli::apply($store, json_decode((string)file_get_contents($f), true, 64, JSON_THROW_ON_ERROR), $services);
        echo "✓ $name\n  " . implode("\n  ", $out) . "\n";
    } catch (TpsContentInvalid $e) { $fail = 1; echo "::error file=content-requests/$name::" . implode(' · ', array_slice($e->errors, 0, 8)) . "\n"; }
    catch (Throwable $e) { $fail = 1; echo "::error file=content-requests/$name::" . $e->getMessage() . "\n"; }
}
if ($outFile !== null && !$fail) { file_put_contents($outFile, json_encode($store->export(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); echo "Anteprima: $outFile\n"; }
exit($fail);
