<?php
declare(strict_types=1);
// TPS SEO Manager su MySQL (CI: servizio mysql:8.4): migrazione ripetibile, somme e sostituzioni (ON DUPLICATE KEY), INSERT IGNORE,
// lettura del log, sincronizzazione Search Console, interrogazioni delle dashboard (HAVING, LIKE con ESCAPE, GREATEST).
$src = dirname(__DIR__) . '/tps/plugins/tps-seo-manager/src';
foreach (['Db', 'AccessLog', 'SearchConsole', 'Ga4', 'SiteHealth', 'Providers', 'Manager', 'Report', 'Ui'] as $f) require $src . '/' . $f . '.php';
set_error_handler(static function (int $no, string $msg, string $file, int $line): never { throw new ErrorException($msg, 0, $no, $file, $line); });
function ok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }

$pdo = new PDO('mysql:host=127.0.0.1;dbname=twc_ci;charset=utf8mb4', 'twc_ci', 'ci-only-password', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$table = static fn(string $n): string => 'twc_p_tps_seo_manager_' . $n;
foreach (['daily', 'vis', 'pages', 'sources', 'dims', 'bots', 'botpages', 'notfound', 'gsc_days', 'gsc_rows', 'gsc_dims', 'gsc_index', 'keywords', 'runs', 'bing_days', 'bing_rows', 'psi', 'hits', 'hits_days', 'ga4_days', 'ga4_rows'] as $n) $pdo->exec('DROP TABLE IF EXISTS ' . $table($n));
TpsSeoDb::migrate1($pdo, $table);
TpsSeoDb::migrate1($pdo, $table); // ripetibile (indici già presenti)
TpsSeoDb::ensure3($pdo, $table); TpsSeoDb::ensure3($pdo, $table); // accessi totali (0.6.0), ripetibile
$db = new TpsSeoDb($pdo, $table);

$home = sys_get_temp_dir() . '/tps-seo-my-' . bin2hex(random_bytes(4));
mkdir($home . '/access-logs', 0700, true);
$log = $home . '/access-logs/upakk.main.it-ssl_log';
$day = (new DateTimeImmutable('now', new DateTimeZone('Europe/Rome')))->format('d/M/Y');
$ua = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile/15E148 Safari/604.1';
$bot = 'Mozilla/5.0 (compatible; Googlebot/2.1)';
file_put_contents($log, implode('', [
    "203.0.113.1 - - [$day:09:00:00 +0100] \"GET /dispensa/nduja/ HTTP/2\" 200 10 \"https://www.google.com/\" \"$ua\"\n",
    "203.0.113.1 - - [$day:09:01:00 +0100] \"GET /ricette/fileja-alla-nduja/ HTTP/2\" 200 10 \"https://www.upakk.com/dispensa/nduja/\" \"$ua\"\n",
    "203.0.113.2 - - [$day:09:02:00 +0100] \"GET /pl/przepisy/ HTTP/2\" 200 10 \"https://www.bing.com/\" \"$ua\"\n",
    "66.249.66.1 - - [$day:09:03:00 +0100] \"GET /dispensa/nduja/ HTTP/2\" 200 10 \"-\" \"$bot\"\n",
    "66.249.66.1 - - [$day:08:03:00 +0100] \"GET /dispensa/nduja/ HTTP/2\" 200 10 \"-\" \"$bot\"\n",
    "203.0.113.3 - - [$day:09:04:00 +0100] \"GET /vecchia/ HTTP/2\" 404 10 \"https://altro.it/\" \"$ua\"\n",
]));
$al = new TpsSeoAccessLog($db, ['www.upakk.com', 'upakk.com'], 'Europe/Rome', $home . '/salts');
$r1 = $al->ingest($log, []);
ok($r1['views'] === 3 && $r1['bots'] === 2, 'lettura: ' . json_encode($r1));
$r2 = $al->ingest($log, ['path' => $log, 'inode' => -1, 'offset' => 0]); // stesso file riletto da capo: le somme raddoppiano
$rep = new TpsSeoReport($db);
$today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Rome')))->format('Y-m-d');
$t = $rep->trafficTotals($today, $today);
ok($t['views'] === 6 && $t['visitors'] === 2 && $t['search'] === 4, 'somme con ON DUPLICATE KEY, visitatori con INSERT IGNORE: ' . json_encode($t));
$bp = $pdo->query("SELECT last_day, hits FROM {$table('botpages')} WHERE path='/dispensa/nduja/' AND bot='Google'")->fetch(PDO::FETCH_ASSOC);
$hk = $rep->hitsByKind($today, $today);
ok(($hk['page']['hits'] ?? 0) === 8 && ($hk['bot']['hits'] ?? 0) === 4 && ($hk['page']['s4xx'] ?? 0) === 2 && ($hk['page']['bytes'] ?? 0) === 80, 'accessi totali su MySQL: ' . json_encode($hk));
ok(($rep->hitsDaily($today, $today)[$today]['clients'] ?? 0) === 4, 'indirizzi diversi su MySQL');
ok($bp['last_day'] === $today && (int)$bp['hits'] === 4, 'ultima visita di Googlebot con GREATEST');
ok((int)$rep->notFound($today, $today)[0]['humans'] === 2 && $rep->notFound($today, $today)[0]['referer'] === 'altro.it', '404');
ok(array_map('intval', array_column($rep->channels($today, $today), 'views', 'channel')) === ['Ricerca' => 4], 'canali');
ok(count($rep->dims('lang', $today, $today)) === 2, 'lingue');

// Search Console con trasporto finto
$rsa = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($rsa, $pem);
$d1 = (new DateTimeImmutable($today))->modify('-3 days')->format('Y-m-d');
$fake = function (string $m, string $url, array $h, string $body) use ($d1): array {
    if (str_ends_with($url, '/token')) return [200, '{"access_token":"t"}'];
    $b = json_decode($body, true);
    $rows = match ($b['dimensions']) {
        ['date'] => [['keys' => [$d1], 'clicks' => 3, 'impressions' => 90, 'ctr' => 0, 'position' => 7.5]],
        ['date', 'query', 'page'] => [['keys' => [$d1, '‘nduja di spilinga 100%_x', 'https://www.upakk.com/dispensa/nduja/'], 'clicks' => 2, 'impressions' => 60, 'ctr' => 0, 'position' => 8.0],
            ['keys' => [$d1, 'fileja', 'https://www.upakk.com/'], 'clicks' => 0, 'impressions' => 70, 'ctr' => 0, 'position' => 2.0]],
        default => [['keys' => [$d1, 'ita'], 'clicks' => 3, 'impressions' => 90, 'ctr' => 0, 'position' => 7.5]],
    };
    return [200, json_encode(['rows' => $rows])];
};
$g = new TpsSeoGsc(['client_email' => 'a@b.iam.gserviceaccount.com', 'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token'], 'sc-domain:upakk.com', $fake);
$g->sync($db, $d1, $d1); $g->sync($db, $d1, $d1);
ok((int)$pdo->query("SELECT COUNT(*) FROM {$table('gsc_rows')}")->fetchColumn() === 2, 'sincronizzazione sostituisce i giorni');
$p = TpsSeoReport::period($d1, 7);
ok($rep->gscTotals($p['from'], $p['to'])['clicks'] === 3, 'totali');
ok(count($rep->gscTop('query', $p['from'], $p['to'], $p['pfrom'], $p['pto'], 50, '100%_')) === 1 && count($rep->gscTop('query', $p['from'], $p['to'], $p['pfrom'], $p['pto'], 50, '0%x')) === 0, 'filtro LIKE con caratteri speciali');
ok($rep->strikingDistance($p['from'], $p['to'])[0]['position'] === 8.0, 'posizioni 4–20 (HAVING)');
ok($rep->lowCtr($p['from'], $p['to'], 50)[0]['page'] === 'https://www.upakk.com/', 'CTR basso');
$db->insertNew('keywords', ['keyword' => '‘nduja di spilinga 100%_x', 'target' => '', 'created_at' => gmdate('Y-m-d H:i:s'), 'created_by' => 't']);
ok(!$db->insertNew('keywords', ['keyword' => '‘nduja di spilinga 100%_x', 'target' => '', 'created_at' => gmdate('Y-m-d H:i:s'), 'created_by' => 't']), 'parola chiave doppia ignorata');
ok(abs($rep->keywordRanks($d1)[0]['position'] - 8.0) < 0.01, 'ranking');
ok(is_array($rep->editorLog()), 'registro dell\'editor (tabelle presenti o assenti)');
// schema 2: Bing e PageSpeed (IF NOT EXISTS, ripetibile)
TpsSeoDb::ensure2($pdo, $table); TpsSeoDb::ensure2($pdo, $table);
$bfake = function (string $m, string $url) use ($d1): array {
    $ms = strtotime($d1 . ' 00:00:00 UTC') * 1000;
    if (str_contains($url, 'GetRankAndTrafficStats')) return [200, json_encode(['d' => [['Clicks' => 1, 'Impressions' => 9, 'Date' => "/Date($ms-0800)/"]]])];
    return [200, json_encode(['d' => [['Query' => 'Nduja', 'Clicks' => 1, 'Impressions' => 9, 'AvgImpressionPosition' => 3.0, 'Date' => "/Date($ms)/"]]])];
};
(new TpsSeoBing('k', 'https://www.upakk.com/', $bfake))->sync($db);
(new TpsSeoBing('k', 'https://www.upakk.com/', $bfake))->sync($db);
ok($rep->bingTotals($d1, $d1)['impressions'] === 9 && count($rep->bingTop('q', $d1, $d1)) === 1 && $rep->bingTop('q', $d1, $d1)[0]['position'] === 3.0, 'Bing su MySQL');
foreach ([[60, '2026-12-01 01:00:00'], [80, '2026-12-08 01:00:00']] as [$perf, $at]) $db->exec('INSERT INTO ' . $table('psi') . ' (url,run_at,perf,seo,a11y,bp,lcp,cls,tbt,fcp,f_lcp,f_inp,f_cls,f_cat) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)', ['https://www.upakk.com/', $at, $perf, 100, 95, 96, 2000.0, 0.01, 100.0, 900.0, null, null, null, '']);
ok(count($rep->psiLatest()) === 1 && (int)$rep->psiLatest()[0]['perf'] === 80, 'ultima misura PageSpeed per pagina');
$db->exec('INSERT INTO ' . $table('psi') . " (url,device,run_at,perf) VALUES ('https://www.upakk.com/','desktop','2026-12-08 01:00:00',97)");
ok((int)$rep->psiLatest('desktop')[0]['perf'] === 97 && (int)$rep->psiLatest()[0]['perf'] === 80 && count($rep->psiWeekly(520, 'desktop')) === 1, 'PageSpeed desktop separato da mobile');
// tabella psi della 0.5.0 (senza device): la colonna si aggiunge al bisogno, le misure restano mobile
$pdo->exec('DROP TABLE ' . $table('psi'));
$pdo->exec('CREATE TABLE ' . $table('psi') . ' (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, url VARCHAR(400) NOT NULL, run_at DATETIME NOT NULL, perf INT NULL, seo INT NULL, a11y INT NULL, bp INT NULL, lcp DOUBLE NULL, cls DOUBLE NULL, tbt DOUBLE NULL, fcp DOUBLE NULL, f_lcp DOUBLE NULL, f_inp DOUBLE NULL, f_cls DOUBLE NULL, f_cat VARCHAR(20) NOT NULL DEFAULT \'\') ENGINE=InnoDB');
$pdo->exec('INSERT INTO ' . $table('psi') . " (url,run_at,perf) VALUES ('https://www.upakk.com/','2026-12-05 19:51:00',69)");
TpsSeoDb::ensure2($pdo, $table);
TpsSeoDb::ensure2($pdo, $table);
ok((int)$rep->psiLatest()[0]['perf'] === 69 && $rep->psiLatest('desktop') === [], 'colonna device aggiunta a una tabella esistente');
// Google Analytics 4 (0.7.0): schema ripetibile, sostituzione dei giorni in transazione, somme e contatti
TpsSeoDb::ensure5($pdo, $table); TpsSeoDb::ensure5($pdo, $table);
$g4fake = function (string $m, string $url) use ($d1): array {
    if (str_ends_with($url, '/token')) return [200, '{"access_token":"t"}'];
    $x = fn(array $k, array $v): array => ['rowCount' => 1, 'rows' => [['dimensionValues' => array_map(fn($a) => ['value' => $a], $k), 'metricValues' => array_map(fn($a) => ['value' => (string)$a], $v)]]];
    $d = str_replace('-', '', $d1);
    return [200, json_encode(['reports' => [$x([$d], [10, 8, 5, 6, 300, 1.5]), $x([$d, 'Organic Search'], [7, 6, 5, 1]), $x([$d, 'google / organic'], [7, 6, 5, 1]), $x([$d, '/città/?q=1'], [3, 2, 2, 1]), $x([$d, 'generate_lead'], [2, 1.5])]])];
};
$g4 = new TpsSeoGa4(new TpsSeoGsc(['client_email' => 'a@b.iam.gserviceaccount.com', 'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token'], '123456789', $g4fake, TpsSeoGa4::SCOPE), '123456789', $g4fake);
$g4->sync($db, $d1, $d1); $g4->sync($db, $d1, $d1);
ok($rep->ga4Totals($d1, $d1)['sessions'] === 10 && $rep->ga4Totals($d1, $d1)['key_events'] === 1.5 && $rep->ga4LastDay() === $d1, 'GA4 su MySQL: totali');
ok($rep->ga4Top('l', $d1, $d1)[0]['key'] === '/città/' && $rep->ga4Leads($d1, $d1)['generate_lead'] === 2 && count($rep->ga4Events($d1, $d1)) === 1, 'GA4 su MySQL: pagine, contatti, eventi');
$db->put('sources', ['day' => $today, 'channel' => 'Email', 'source' => 'newsletter · natale'], ['views' => 3]);
ok($rep->campaigns($today, $today)[0]['source'] === 'newsletter · natale', 'campagne UTM');
for ($i = 0; $i < 205; $i++) $db->logRun('log', true, 'x', gmdate('Y-m-d H:i:s'));
ok((int)$pdo->query("SELECT COUNT(*) FROM {$table('runs')}")->fetchColumn() === 200, 'registro dei lavori limitato a 200');

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($home, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); rmdir($home);
echo "SEO Manager su MySQL: OK\n";
