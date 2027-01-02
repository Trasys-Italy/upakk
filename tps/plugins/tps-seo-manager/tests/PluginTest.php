<?php
declare(strict_types=1);
// TPS SEO Manager: runtime, log del server, Search Console (Google finto), salute del sito, pannelli e azioni.
$repo = dirname(__DIR__, 4);
require $repo . '/backend/plugin-runtime.php';
function sok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }
function stmp(string $p): string { $d = sys_get_temp_dir() . '/' . $p . bin2hex(random_bytes(4)); mkdir($d, 0700, true); return realpath($d); }

$home = stmp('tps-seo-');
$priv = $home . '/upakk-private/production'; mkdir($priv, 0700, true);
file_put_contents($priv . '/app.key', random_bytes(32));
$core = $home . '/site/backend/plugins'; mkdir($core, 0700, true);
$src = dirname(__DIR__);
$dst = $core . '/tps-seo-manager';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
    $rel = substr($f->getPathname(), strlen($src) + 1);
    if (str_starts_with($rel, 'tests') || str_ends_with($rel, '.md')) continue; // come il workflow di pubblicazione
    $t = $dst . '/' . $rel; $f->isDir() ? mkdir($t, 0700, true) : (is_dir(dirname($t)) || mkdir(dirname($t), 0700, true)) && copy($f->getPathname(), $t);
}
file_put_contents($dst . '/.twc-files.json', json_encode(['files' => TwcRuntime::hashTree($dst)]));
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$rt = fn() => new TwcRuntime($priv, $core, $pdo, '0.2.0', ['login', 'logout']);

// ---------------------------------------------------------------- sito statico di prova
$site = $home . '/site';
$page = function (string $path, string $title, string $desc, string $body, array $extra = []) use ($site) {
    $url = 'https://www.example.test' . $path;
    $alt = $extra['hreflang'] ?? ['it' => $url, 'en' => $url, 'pl' => $url, 'x-default' => $url];
    $links = ''; foreach ($alt as $l => $h) $links .= '<link rel="alternate" hreflang="' . $l . '" href="' . $h . '">';
    $html = '<!doctype html><html><head><title>' . $title . '</title><meta name="description" content="' . $desc . '"><link rel="canonical" href="' . ($extra['canonical'] ?? $url) . '">' . $links
        . ($extra['head'] ?? '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","headline":"x"}</script>') . '</head><body><nav><a href="/">Home</a></nav><main>' . $body . '</main></body></html>';
    @mkdir($site . $path, 0700, true);
    file_put_contents($site . $path . 'index.html', $html);
    return $url;
};
$long = str_repeat('Parola calabrese di prova per il contenuto. ', 60);
$urls = [
    $page('/', 'uPakk — ingredienti calabresi per le tue ricette', str_repeat('Descrizione della home con abbastanza caratteri. ', 2), '<h1>uPakk</h1><a href="/ricette/fileja/">Fileja</a><a href="/ricette/vecchia/">Vecchia</a><a href="/non-esiste/">rotto</a>' . $long),
    $page('/ricette/fileja/', 'Fileja alla \'nduja: la ricetta calabrese originale', str_repeat('Fileja con la nduja, ricetta della Calabria. ', 2), '<h1>Fileja</h1><img src="/a.jpg"><img src="/b.jpg" alt="Fileja">' . $long),
    $page('/ricette/orfana/', 'Corto', '', '<h1>Uno</h1><h1>Due</h1>poche parole', ['head' => '<meta name="robots" content="noindex"><script type="application/ld+json">{rotto</script>', 'canonical' => 'https://www.example.test/altro/', 'hreflang' => ['it' => 'x']]),
];
file_put_contents($site . '/sitemap.xml', '<?xml version="1.0"?><urlset>' . implode('', array_map(fn($u) => "<url><loc>$u</loc></url>", array_merge($urls, ['https://www.example.test/manca/']))) . '</urlset>');
file_put_contents($site . '/.htaccess', "RewriteEngine On\nRewriteRule ^ricette/vecchia/?$ /ricette/fileja/ [R=301,L]\n");

// ---------------------------------------------------------------- log Apache di prova
mkdir($home . '/access-logs');
$log = $home . '/access-logs/example.main.it-ssl_log';
file_put_contents($home . '/access-logs/staging.example.test-ssl_log', '');
$day = (new DateTimeImmutable('now', new DateTimeZone('Europe/Rome')))->format('d/M/Y');
$L = fn(string $ip, string $req, int $st, string $ref, string $ua, string $time = '10:00:00') => "$ip - - [$day:$time +0100] \"$req HTTP/2\" $st 1234 \"$ref\" \"$ua\"\n";
$chrome = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36';
$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1';
$lines = $L('203.0.113.7', 'GET /ricette/fileja/?utm_x=1', 200, 'https://www.google.it/', $chrome)
    . $L('203.0.113.7', 'GET /', 200, 'https://www.example.test/ricette/fileja/', $chrome)
    . $L('203.0.113.7', 'GET /_astro/app.css', 200, 'https://www.example.test/', $chrome)
    . $L('198.51.100.9', 'GET /en/', 200, '-', $iphone)
    . $L('198.51.100.9', 'GET /ricette/fileja/', 200, 'https://chatgpt.com/', $iphone)
    . $L('192.0.2.44', 'GET /ricette/fileja/', 200, 'https://l.facebook.com/', $iphone)
    . $L('192.0.2.45', 'GET /?utm_source=newsletter&utm_medium=email', 200, '-', $chrome)
    . $L('192.0.2.46', 'GET /pagina-sparita/', 404, 'https://altrosito.it/articolo', $chrome)
    . $L('66.249.66.1', 'GET /ricette/fileja/', 200, '-', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')
    . $L('66.249.66.1', 'GET /vecchio/', 404, '-', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')
    . $L('66.249.66.2', 'GET /robots.txt', 200, '-', 'Mozilla/5.0 (compatible; Googlebot/2.1)')
    . $L('40.77.1.1', 'GET /', 301, '-', 'Mozilla/5.0 (compatible; bingbot/2.0)')
    . $L('20.1.1.1', 'GET /ricette/fileja/', 200, '-', 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2)')
    . $L('20.1.1.2', 'GET /', 200, '-', 'Mozilla/5.0 (compatible; ClaudeBot/1.0)')
    . $L('1.2.3.4', 'GET /wp-login.php', 404, '-', 'curl/8.0')
    . $L('203.0.113.8', 'POST /backend/', 200, '-', $chrome)
    . "riga non valida\n";
file_put_contents($log, $lines);

// ---------------------------------------------------------------- Google finto
$rsa = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($rsa, $pem);
$pub = openssl_pkey_get_details($rsa)['key'];
$keyJson = json_encode(['type' => 'service_account', 'client_email' => 'seo@progetto.iam.gserviceaccount.com', 'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token']);
$calls = [];
$lastDay = (new DateTimeImmutable('now', new DateTimeZone('Europe/Rome')))->modify('-2 days')->format('Y-m-d');
$prevDay = (new DateTimeImmutable($lastDay))->modify('-8 days')->format('Y-m-d');
$fake = function (string $method, string $url, array $headers, string $body) use (&$calls, $pub, $lastDay, $prevDay): array {
    $calls[] = [$method, $url];
    if (str_ends_with($url, '/token')) {
        parse_str($body, $f);
        if (($f['grant_type'] ?? '') === 'authorization_code') {
            sok($f['code'] === 'test-code' && strlen($f['code_verifier']) === 43 && $f['redirect_uri'] === 'https://www.example.test/backend/seo-oauth-return.php', 'scambio OAuth con PKCE');
            return [200, json_encode(['access_token' => 'tok', 'refresh_token' => 'fake-refresh', 'scope' => $GLOBALS['oauthScope'] ?? TpsSeoGsc::SCOPE])];
        }
        if (($f['grant_type'] ?? '') === 'refresh_token') {
            sok($f['refresh_token'] === 'fake-refresh', 'rinnovo OAuth');
            return [200, '{"access_token":"tok"}'];
        }
        [$h, $c, $s] = explode('.', $f['assertion']);
        $sig = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
        if (openssl_verify("$h.$c", $sig, $pub, OPENSSL_ALGO_SHA256) !== 1) return [400, '{"error":"invalid_grant"}'];
        $claims = json_decode(base64_decode(strtr($c, '-_', '+/')), true);
        if (!in_array($claims['scope'], [TpsSeoGsc::SCOPE, TpsSeoGa4::SCOPE], true)) return [400, '{"error":"scope"}'];
        return [200, '{"access_token":"tok","expires_in":3600}'];
    }
    if (str_contains($url, 'ssl.bing.com/webmaster/api.svc/json/')) {
        if (!str_contains($url, 'apikey=BINGKEY0123456789abcdef')) return [401, '{"ErrorCode":3,"Message":"InvalidApiKey"}'];
        $ms = (strtotime($lastDay . ' 00:00:00 UTC') * 1000);
        if (str_contains($url, 'GetUserSites')) return [200, json_encode(['d' => [['Url' => 'https://www.example.test/', 'IsVerified' => true]]])];
        if (str_contains($url, 'GetRankAndTrafficStats')) return [200, json_encode(['d' => [['Clicks' => 2, 'Impressions' => 30, 'Date' => "/Date($ms-0800)/"]]])];
        if (str_contains($url, 'GetQueryStats')) return [200, json_encode(['d' => [['Query' => 'Nduja Calabrese', 'Clicks' => 2, 'Impressions' => 20, 'AvgImpressionPosition' => 4.5, 'AvgClickPosition' => 3, 'Date' => "/Date($ms)/"]]])];
        if (str_contains($url, 'GetPageStats')) return [200, json_encode(['d' => [['Query' => 'https://www.example.test/ricette/fileja/', 'Clicks' => 2, 'Impressions' => 25, 'AvgImpressionPosition' => 5, 'Date' => "/Date($ms)/"]]])];
    }
    if (str_contains($url, 'pagespeedonline/v5/runPagespeed')) {
        if (!str_contains($url, 'key=PSIKEY0123456789abcdef')) return [400, '{"error":{"message":"API key not valid"}}'];
        return [200, json_encode(['lighthouseResult' => ['categories' => ['performance' => ['score' => str_contains($url, 'strategy=desktop') ? 0.99 : 0.93], 'seo' => ['score' => 1], 'accessibility' => ['score' => 0.97], 'best-practices' => ['score' => 0.96]],
            'audits' => ['largest-contentful-paint' => ['numericValue' => 1900.5], 'cumulative-layout-shift' => ['numericValue' => 0.02], 'total-blocking-time' => ['numericValue' => 120], 'first-contentful-paint' => ['numericValue' => 900]]],
            'loadingExperience' => ['overall_category' => 'FAST', 'metrics' => ['LARGEST_CONTENTFUL_PAINT_MS' => ['percentile' => 2100], 'INTERACTION_TO_NEXT_PAINT' => ['percentile' => 90], 'CUMULATIVE_LAYOUT_SHIFT_SCORE' => ['percentile' => 3]]]])];
    }
    if ($url === 'https://api.indexnow.org/IndexNow') {
        $b = json_decode($body, true);
        $GLOBALS['indexnow'][] = $b;
        if (!empty($GLOBALS['indexnow429'])) return [429, '{"errorCode":"TooManyRequests"}'];
        return ($b['key'] ?? '') === 'testkey12345' && ($b['keyLocation'] ?? '') === 'https://www.example.test/testkey12345.txt' ? [202, ''] : [403, 'chiave'];
    }
    if (!in_array('Authorization: Bearer tok', $headers, true)) return [401, '{"error":{"message":"no auth"}}'];
    if (str_ends_with($url, '/webmasters/v3/sites/' . rawurlencode('sc-domain:example.test'))) return [200, json_encode(['siteUrl' => 'sc-domain:example.test', 'permissionLevel' => 'siteOwner'])];
    if (str_ends_with($url, '/webmasters/v3/sites')) return [200, json_encode(['siteEntry' => [['siteUrl' => 'sc-domain:example.test', 'permissionLevel' => 'siteRestrictedUser']]])];
    if (str_contains($url, '/searchAnalytics/query')) {
        $b = json_decode($body, true);
        sok(str_contains($url, rawurlencode('sc-domain:example.test')), 'proprietà nella chiamata');
        $dims = $b['dimensions'];
        $rows = match ($dims) {
            ['date'] => [['keys' => [$prevDay], 'clicks' => 1, 'impressions' => 40, 'ctr' => 0.025, 'position' => 12.0], ['keys' => [$lastDay], 'clicks' => 5, 'impressions' => 200, 'ctr' => 0.025, 'position' => 6.5]],
            ['date', 'query', 'page'] => [
                ['keys' => [$lastDay, 'Fileja Nduja', 'https://www.example.test/ricette/fileja/'], 'clicks' => 4, 'impressions' => 120, 'ctr' => 0.03, 'position' => 6.0],
                ['keys' => [$prevDay, 'fileja nduja', 'https://www.example.test/ricette/fileja/'], 'clicks' => 1, 'impressions' => 30, 'ctr' => 0.03, 'position' => 11.0],
                ['keys' => [$lastDay, 'pasta calabrese', 'https://www.example.test/'], 'clicks' => 0, 'impressions' => 80, 'ctr' => 0, 'position' => 3.2],
            ],
            ['date', 'country'] => [['keys' => [$lastDay, 'ita'], 'clicks' => 5, 'impressions' => 190, 'ctr' => 0, 'position' => 6]],
            ['date', 'device'] => [['keys' => [$lastDay, 'MOBILE'], 'clicks' => 3, 'impressions' => 150, 'ctr' => 0, 'position' => 6]],
            default => [],
        };
        $rows = array_values(array_filter($rows, fn($x) => $x['keys'][0] >= $b['startDate'] && $x['keys'][0] <= $b['endDate'])); // come Google: solo il periodo chiesto
        return [200, json_encode(['rows' => $b['startRow'] > 0 ? [] : $rows])];
    }
    if (str_contains($url, 'urlInspection')) {
        if (!empty($GLOBALS['inspectError'])) return [500, '{}'];
        $b = json_decode($body, true);
        $ok = str_ends_with($b['inspectionUrl'], '/ricette/fileja/');
        return [200, json_encode(['inspectionResult' => ['indexStatusResult' => ['verdict' => $ok ? 'PASS' : 'NEUTRAL', 'coverageState' => $ok ? 'Submitted and indexed' : 'URL is unknown to Google', 'lastCrawlTime' => '2026-12-01T10:00:00Z', 'googleCanonical' => $ok ? $b['inspectionUrl'] : '']]])];
    }
    if (str_starts_with($url, 'https://analyticsdata.googleapis.com/v1beta/properties/')) {
        if (!empty($GLOBALS['ga4Error'])) return $GLOBALS['ga4Error'];
        $b = json_decode($body, true);
        if (str_ends_with($url, 'properties/123456789:runReport') || str_ends_with($url, 'properties/987654321:runReport')) return [200, '{"rowCount":0}'];
        if (!str_ends_with($url, 'properties/123456789:batchRunReports')) return [403, '{"error":{"message":"User does not have sufficient permissions"}}'];
        $GLOBALS['ga4Body'] = $b;
        $d = str_replace('-', '', $lastDay);
        $row = fn(array $k, array $v): array => ['dimensionValues' => array_map(fn($x) => ['value' => $x], $k), 'metricValues' => array_map(fn($x) => ['value' => (string)$x], $v)];
        $rep = fn(array $rows): array => ['rows' => $rows, 'rowCount' => count($rows), 'propertyQuota' => ['tokensPerDay' => ['consumed' => 5, 'remaining' => 199990]]];
        return [200, json_encode(['reports' => [
            $rep([$row([$d], [10, 8, 5, 6, 300, 2])]),
            $rep([$row([$d, 'Organic Search'], [7, 6, 5, 2]), $row([$d, 'Direct'], [3, 2, 1, 0])]),
            $rep([$row([$d, 'google / organic'], [7, 6, 5, 2])]),
            $rep([$row([$d, '/contatti/?email=mario@example.test'], [2, 2, 1, 1]), $row([$d, '/contatti/'], [3, 2, 2, 1]), $row([$d, '(not set)'], [1, 1, 0, 0])]),
            $rep([$row([$d, 'page_view'], [30, 0]), $row([$d, 'generate_lead'], [2, 2]), $row([$d, 'click_phone'], [1, 0])]),
        ]])];
    }
    return [404, '{}'];
};

// ---------------------------------------------------------------- runtime: attivazione e registrazioni
$_SERVER['HTTP_HOST'] = 'www.example.test';
putenv('HOME=' . $home);
$r = $rt();
sok(($r->discover()['tps-seo-manager']['status'] ?? '') === 'disabled', 'scoperto, disattivo');
$r->activate('tps-seo-manager');
$r = $rt(); sok($r->boot() === [], 'caricato senza problemi');
sok(isset($r->opSections['seo'], $r->opSections['analytics']), 'sezioni operative SEO e Analytics');
sok(isset($r->sections['p-tps-seo-manager-seo-manager']) && $r->sections['p-tps-seo-manager-seo-manager']['permission'] === 'seo.configure', 'sezione tecnica');
sok(($r->sections['p-tps-seo-manager-analytics']['permission'] ?? '') === 'seo.configure' && ($r->sections['p-tps-seo-manager-seo']['permission'] ?? '') === 'seo.configure', 'Analytics e SEO anche nel pannello tecnico');
sok($r->actions['seo_gsc_key']['reauth'] === true && $r->actions['seo_run']['reauth'] === false, 'reauth sulle azioni sensibili');
sok(isset($r->opActions['p_seo_kw_add'], $r->opActions['p_seo_kw_remove']), 'azioni operative');

// manager diretto con Google finto, stessa base dati e cartella del plugin
$m = new TpsSeoManager(new TpsSeoDb($pdo, fn(string $n) => 'twc_p_tps_seo_manager_' . $n), $priv . '/plugin-data/tps-seo-manager', $dst, $fake);
$m->saveSettings(['host' => 'www.example.test', 'docroot' => $site]);
sok($m->home() === $home, 'home dalla variabile HOME');
sok($m->logPath() === $log, 'log trovato tra i candidati (dominio aggiuntivo, non lo staging): ' . $m->logPath());
sok($m->settings()['property'] === 'sc-domain:example.test', 'proprietà predefinita');

// ---------------------------------------------------------------- log
$msg = $m->job('log');
sok(str_contains($msg, '17 righe') && str_contains($msg, '6 visualizzazioni'), 'lettura log: ' . $msg);
$rep = new TpsSeoReport($m->db);
$today = $m->today();
$t = $rep->trafficTotals($today, $today);
sok($t['views'] === 6 && $t['visitors'] === 4, 'viste e visitatori unici: ' . json_encode($t));
sok($t['search'] === 1, 'un ingresso da Google');
$ch = array_column($rep->channels($today, $today), 'views', 'channel');
sok(($ch['Ricerca'] ?? 0) === 1 && ($ch['AI'] ?? 0) === 1 && ($ch['Social'] ?? 0) === 1 && ($ch['Email'] ?? 0) === 1 && ($ch['Diretto'] ?? 0) === 1, 'canali: ' . json_encode($ch));
$pages = array_column($rep->topPages($today, $today), null, 'path');
sok((int)$pages['/ricette/fileja/']['views'] === 3 && (int)$pages['/ricette/fileja/']['search'] === 1, 'pagina con viste e ingressi da ricerca');
sok(!isset($pages['/_astro/app.css']) && !isset($pages['/backend/']), 'file statici e pannello esclusi');
$bots = array_column($rep->bots($today, $today), null, 'bot');
sok((int)$bots['Google']['hits'] === 3 && (int)$bots['Google']['pages'] === 2 && (int)$bots['Google']['s4xx'] === 1, 'Googlebot: richieste, pagine, 404');
sok(isset($bots['OpenAI'], $bots['Anthropic'], $bots['Bing'], $bots['Altri bot']), 'crawler AI e altri bot');
$nf = array_column($rep->notFound($today, $today), null, 'path');
sok((int)$nf['/pagina-sparita/']['humans'] === 1 && $nf['/pagina-sparita/']['referer'] === 'altrosito.it' && (int)$nf['/vecchio/']['humans'] === 0, '404 da persone e da Googlebot');
sok(!isset($nf['/wp-login.php']), 'scansioni di bot non sono 404 del sito');
sok(isset($rep->lastCrawl()['/ricette/fileja/']), 'ultima visita di Googlebot per pagina');
$langs = array_column($rep->dims('lang', $today, $today), 'views', 'val');
$dev = array_column($rep->dims('device', $today, $today), 'views', 'val');
sok(($langs['en'] ?? 0) === 1 && ($dev['mobile'] ?? 0) === 3, 'lingue e dispositivi');
// nessun IP né user agent salvato
$dump = '';
foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'twc_p_tps_seo_manager_%'")->fetchAll(PDO::FETCH_COLUMN) as $tb) $dump .= json_encode($pdo->query("SELECT * FROM $tb")->fetchAll(PDO::FETCH_ASSOC));
sok(!str_contains($dump, '203.0.113') && !str_contains($dump, '198.51.100') && !str_contains($dump, 'Chrome/131'), 'nessun IP o user agent nel database');
// accessi totali (0.6.0): ogni riga valida del log, per tipo ed esito
$hk = $rep->hitsByKind($today, $today);
sok(($hk['page']['hits'] ?? 0) === 7 && ($hk['file']['hits'] ?? 0) === 1 && ($hk['bot']['hits'] ?? 0) === 7 && ($hk['panel']['hits'] ?? 0) === 1 && !isset($hk['staff']), 'accessi per tipo: ' . json_encode($hk));
sok(array_sum(array_column($hk, 's4xx')) === 3 && array_sum(array_column($hk, 'bytes')) === 16 * 1234, 'esiti e byte degli accessi totali');
sok(($rep->hitsDaily($today, $today)[$today]['clients'] ?? 0) === 12, 'indirizzi diversi del giorno: ' . json_encode($rep->hitsDaily($today, $today)));
sok($rep->trafficTotals($today, $today)['visitors'] === 4, 'le impronte dei totali non cambiano i visitatori unici');
// recupero per i siti già attivi: totali assenti, log già letto → si rileggono solo i totali, le visite non raddoppiano
foreach (['hits', 'hits_days'] as $tb) $pdo->exec("DELETE FROM twc_p_tps_seo_manager_$tb");
$st = $m->readJson('log-state.json'); unset($st['totals']); $m->writeJson('log-state.json', $st);
$msg = $m->job('log');
sok(str_contains($msg, 'recuperati da 17 righe') && array_sum(array_column($rep->hitsByKind($today, $today), 'hits')) === 16 && $rep->trafficTotals($today, $today)['views'] === 6, 'recupero dei totali: ' . $msg);
sok(!str_contains($m->job('log'), 'recuperati'), 'recupero fatto una volta sola');
// lettura incrementale: nessun doppio conteggio, poi righe nuove, poi rotazione
$m->job('log');
sok($rep->trafficTotals($today, $today)['views'] === 6, 'seconda lettura senza righe nuove: nessun doppio conteggio');
file_put_contents($log, $L('203.0.113.7', 'GET /en/', 200, 'https://www.example.test/', $chrome) . 'riga a metà senza a capo', FILE_APPEND);
$m->job('log');
$t2 = $rep->trafficTotals($today, $today);
sok($t2['views'] === 7 && $t2['visitors'] === 4, 'riga nuova contata, stesso visitatore, riga incompleta rimandata');
file_put_contents($log, $L('192.0.2.99', 'GET /', 200, '-', $chrome)); // rotazione: file più corto
sok(str_contains($m->job('log'), 'ruotato'), 'rotazione riconosciuta');
sok($rep->trafficTotals($today, $today)['visitors'] === 5, 'nuovo visitatore dopo la rotazione');
sok(count(glob($priv . '/plugin-data/tps-seo-manager/salts/*.key')) >= 1, 'sale del giorno');

// visite della squadra: chi apre il pannello quel giorno non conta come visitatore (nemmeno le pagine viste prima nello stesso blocco)
file_put_contents($log, $L('203.0.113.60', 'GET /ricette/fileja/', 200, '-', $chrome) . $L('203.0.113.60', 'GET /backend/?section=analytics', 200, '-', $chrome) . $L('203.0.113.60', 'GET /en/', 200, '-', $chrome), FILE_APPEND);
$msg = $m->job('log');
sok(str_contains($msg, '2 visite della squadra escluse') && $rep->trafficTotals($today, $today)['views'] === 8 && $rep->trafficTotals($today, $today)['visitors'] === 5, 'squadra esclusa: ' . $msg);
file_put_contents($log, $L('203.0.113.60', 'GET /dispensa/', 200, '-', $iphone), FILE_APPEND);
sok(str_contains($m->job('log'), '1 visite della squadra') && $rep->trafficTotals($today, $today)['views'] === 8, 'squadra riconosciuta anche nelle letture successive (stesso indirizzo, altro dispositivo)');

// ---------------------------------------------------------------- salute del sito
$msg = $m->job('health');
$h = $m->readJson('health.json');
sok($h['pages'] === 4, 'pagine dalla sitemap: ' . $msg);
foreach (['missing', 'title_short', 'desc_missing', 'h1_many', 'canonical_other', 'noindex', 'hreflang_missing', 'jsonld_invalid', 'img_alt', 'thin', 'broken_link', 'orphan'] as $code) sok(isset($h['issues'][$code]), "controllo $code");
sok(count($h['issues']['broken_link']) === 1 && str_contains($h['issues']['broken_link'][0]['detail'], '/non-esiste/') && !str_contains($h['issues']['broken_link'][0]['detail'], 'vecchia'), 'link rotto trovato, redirect 301 riconosciuto');
sok(!in_array('https://www.example.test/ricette/fileja/', array_column($h['issues']['orphan'], 'url'), true), 'pagina collegata non orfana');
sok(!isset($h['issues']['title_long']) && count($h['issues']['img_alt']) === 1, 'nessun falso positivo su titoli e immagini con alt');

// ---------------------------------------------------------------- Search Console
sok(str_contains($m->job('gsc'), 'non collegato'), 'senza chiave nessuna chiamata');
try { TpsSeoGsc::parseKey('{"type":"user"}'); sok(false, 'chiave errata accettata'); } catch (InvalidArgumentException) {}
$notice = tpsSeoTechAction($m, 'seo_gsc_key', ['key' => $keyJson, 'property' => '']);
sok(str_contains($notice, 'collegato'), 'collegamento: ' . $notice);
$enc = (string)file_get_contents($priv . '/plugin-data/tps-seo-manager/gsc.key.enc');
sok(!str_contains($enc, 'PRIVATE KEY') && !str_contains(base64_decode($enc), 'PRIVATE KEY') && $m->gscKey()['client_email'] === 'seo@progetto.iam.gserviceaccount.com', 'chiave cifrata e rileggibile');
$clientJson = json_encode(['web' => ['client_id' => 'test.apps.googleusercontent.com', 'client_secret' => 'fake.secret.test', 'redirect_uris' => [$m->oauthRedirect()]]]);
$pending = $m->gscOAuthStart($clientJson);
sok(str_contains($pending['url'], 'access_type=offline') && str_contains($pending['url'], 'code_challenge_method=S256'), 'OAuth offline e PKCE');
try { TpsSeoGsc::oauthExchange(TpsSeoGsc::oauthClient($clientJson, $m->oauthRedirect()), $pending, 'wrong-state', 'test-code', time(), $fake); sok(false, 'state errato accettato'); } catch (RuntimeException) {}
sok($m->gscOAuthFinish($pending, $pending['state'], 'test-code') === 'siteOwner', 'verifica proprietà via OAuth');
sok($m->gscOAuth()['refresh_token'] === 'fake-refresh' && !str_contains((string)file_get_contents($m->dataDir . '/gsc.oauth.enc'), 'fake-refresh'), 'refresh token cifrato');
sok($m->gscKey() !== null, 'account servizio preservato');
$msg = $m->job('gsc');
sok(str_contains($msg, '2 giorni') && str_contains($msg, '3 righe'), 'sincronizzazione: ' . $msg);
$p = TpsSeoReport::period($lastDay, 7);
$tot = $rep->gscTotals($p['from'], $p['to']);
sok($tot['clicks'] === 5 && $tot['impressions'] === 200, 'totali Search Console');
$qs = $rep->gscTop('query', $p['from'], $p['to'], $p['pfrom'], $p['pto']);
sok($qs[0]['key'] === 'fileja nduja' && abs($qs[0]['prev_position'] - 11.0) < 0.01, 'ricerche in minuscolo, con la posizione precedente');
sok($rep->gscTop('query', $p['from'], $p['to'], $p['pfrom'], $p['pto'], 50, 'past')[0]['key'] === 'pasta calabrese', 'filtro');
$m->job('gsc');
sok((int)$pdo->query('SELECT COUNT(*) FROM twc_p_tps_seo_manager_gsc_rows')->fetchColumn() === 3, 'nuova sincronizzazione sostituisce i giorni, nessun doppione');
$msg = $m->job('inspect');
$idx = array_column($rep->indexStatus(), 'verdict', 'url');
sok(str_contains($msg, '4 indirizzi') && $idx['https://www.example.test/ricette/fileja/'] === 'PASS' && $idx['https://www.example.test/'] === 'NEUTRAL', 'indicizzazione: ' . $msg);
// articoli spostati dopo il controllo della salute (health.json ha ancora i vecchi indirizzi): conta la sitemap pubblicata
$map0 = (string)file_get_contents($site . '/sitemap.xml');
file_put_contents($site . '/sitemap.xml', str_replace('/ricette/orfana/', '/blog/orfana/', $map0));
sok(in_array('https://www.example.test/ricette/orfana/', $m->readJson('health.json')['urls'], true), 'elenco della salute non aggiornato');
$inspectError = true;
try { $m->job('inspect'); sok(false, 'errore di Google ignorato'); } catch (RuntimeException) {}
$inspectError = false;
sok(!in_array('https://www.example.test/ricette/orfana/', array_column($rep->indexStatus(), 'url'), true), 'indirizzo vecchio fuori dal conteggio anche se Google non risponde');
$m->job('inspect', microtime(true) + 20);
$idx = array_column($rep->indexStatus(), 'verdict', 'url');
sok(count($idx) === 4 && isset($idx['https://www.example.test/blog/orfana/']), 'indirizzo nuovo controllato anche dal comando manuale: ' . json_encode($idx));
file_put_contents($site . '/sitemap.xml', $map0);
$m->job('inspect');
// opportunità
sok($rep->strikingDistance($p['from'], $p['to'])[0]['query'] === 'fileja nduja', 'ricerca in posizione 4–20');
sok($rep->lowCtr($p['from'], $p['to'], 50)[0]['page'] === 'https://www.example.test/', 'CTR basso in posizione 3');
sok(in_array('https://www.example.test/ricette/orfana/', $rep->noImpressions($h['urls'], $p['from'], $p['to']), true), 'pagine senza impressioni');

$m->removeSecret('gsc_oauth');
sok($m->gscOAuth() === null && $m->gsc() !== null, 'fallback account di servizio');

// ---------------------------------------------------------------- Google Analytics 4
foreach (['seo_ga4_oauth_start', 'seo_ga4_key', 'seo_ga4_remove', 'seo_ga4_tag'] as $a) sok($r->actions[$a]['reauth'] === true && $r->actions[$a]['permission'] === 'seo.configure', "$a: solo pannello tecnico con password e Authenticator");
sok(!isset($r->opActions['p_seo_ga4_tag'], $r->opActions['p_seo_ga4_key']), 'nessuna azione GA4 per i ruoli operativi');
$n0 = count($calls);
sok($m->ga4() === null && str_contains($m->job('ga4'), 'non collegato') && count($calls) === $n0, 'GA4 non collegato: nessuna chiamata a Google');
$ga4Dir = $m->dataDir;
$pan = fn(string $section = 'seo'): string => tpsSeoSeo($m, ['section' => $section, 'days' => '28'], ['csrf' => 'x', 'can' => fn(string $p): bool => true], $section);
sok(str_contains($pan(), '<h3 class="seo-subhead">Google Analytics 4</h3>') && str_contains($pan(), 'Da collegare nel pannello tecnico → SEO Manager → Google Analytics 4'), 'Panoramica SEO: GA4 da collegare');
sok(str_contains(tpsSeoTechAction($m, 'seo_ga4_key', ['ga4_property' => 'G-ABCDEF1234', 'key' => '']), 'ID misurazione'), 'ID misurazione al posto della proprietà: spiegato');
sok(str_contains(tpsSeoTechAction($m, 'seo_ga4_key', ['ga4_property' => '555555555', 'key' => '']), 'Visualizzatore') && $m->ga4() === null && $m->settings()['ga4_property'] === '', 'proprietà non leggibile: nulla salvato');
$ga4Error = [403, '{"error":{"message":"Google Analytics Data API has not been used in project 1 before or it is disabled."}}'];
sok(str_contains(tpsSeoTechAction($m, 'seo_ga4_key', ['ga4_property' => '123456789', 'key' => '']), 'non è abilitata'), 'API non abilitata: spiegato');
$ga4Error = null;
$x = tpsSeoTechAction($m, 'seo_ga4_key', ['ga4_property' => 'properties/123456789', 'key' => '']);
sok(str_contains($x, 'collegato alla proprietà 123456789') && $m->ga4Method() === 'seo@progetto.iam.gserviceaccount.com', 'account di servizio di Search Console riusato: ' . $x);
foreach (glob($ga4Dir . '/*') as $f) if (str_contains($f, 'ga4')) sok(!str_contains((string)file_get_contents($f), 'PRIVATE KEY') && (fileperms($f) & 0777) === 0600, 'credenziali GA4 cifrate, permessi 0600: ' . basename($f));
sok(str_contains($pan(), 'non ci sono ancora dati') && str_contains($pan(), 'Nessun aggiornamento ancora'), 'Panoramica SEO: GA4 collegato senza dati');
$x = $m->job('ga4');
sok(str_contains($x, '1 giorni con dati'), 'raccolta GA4: ' . $x);
sok(count($ga4Body['requests']) === 5 && $ga4Body['requests'][0]['dateRanges'][0]['startDate'] === (new DateTimeImmutable($today))->modify('-365 days')->format('Y-m-d') && $ga4Body['requests'][0]['returnPropertyQuota'] === true, 'prima raccolta: un anno in una sola chiamata');
$m->job('ga4');
sok($ga4Body['requests'][0]['dateRanges'][0]['startDate'] === (new DateTimeImmutable($today))->modify('-4 days')->format('Y-m-d'), 'raccolte successive: solo gli ultimi giorni');
$g4 = $rep->ga4Totals($lastDay, $lastDay);
sok($g4['sessions'] === 10 && $g4['users'] === 8 && abs($g4['engagement_rate'] - 0.6) < 0.001 && abs($g4['engagement_seconds_per_session'] - 30) < 0.001 && $g4['key_events'] === 2.0, 'totali GA4 senza doppioni: ' . json_encode($g4));
$lp = $rep->ga4Top('l', $lastDay, $lastDay);
sok($lp[0]['key'] === '/contatti/' && $lp[0]['sessions'] === 5 && !str_contains(json_encode($lp), 'mario'), 'pagine di ingresso senza parametri, sommate');
sok($rep->ga4Leads($lastDay, $lastDay) === ['generate_lead' => 2, 'click_phone' => 1, 'click_email' => 0, 'click_whatsapp' => 0], 'contatti');
$n0 = count($calls);
sok(str_contains($m->job('ga4', microtime(true) + 5), 'già aggiornati') && count($calls) === $n0, 'comando manuale ripetuto: dati in cache, Google non richiamato');
$ga4Error = [429, '{"error":{"message":"Exhausted property tokens per day."}}'];
$err = ''; try { $m->job('ga4'); } catch (RuntimeException $e) { $err = $e->getMessage(); }
$ga4Error = null;
sok(str_contains($err, '429') && $rep->ga4Totals($lastDay, $lastDay)['sessions'] === 10, 'quota esaurita: errore chiaro, dati conservati');
$html = $r->run('tps-seo-manager', $r->sections['p-tps-seo-manager-analytics']['render'], []);
$_SESSION['csrf'] = 'x';
$tab = tpsSeoAnalytics($m, ['tab' => 'ga4', 'days' => '28']);
sok(str_contains($tab, 'Organic Search') && str_contains($tab, 'Modulo contatti inviato') && !str_contains($tab, 'style=') && !str_contains($tab, '<script'), 'scheda Google Analytics');
$x = $pan();
sok(str_contains($x, 'Organic Search') && str_contains($x, '7 sessioni su 10') && str_contains($x, 'moduli 2 · telefono 1 · email 0 · WhatsApp 0') && str_contains($x, 'Ultimo aggiornamento: ' . gmdate('Y-m-d')), 'Panoramica SEO: riquadri GA4');
sok(str_contains($x, 'ultimo tentativo non è riuscito') && str_contains($x, '?section=analytics&amp;tab=ga4&amp;days=28') && str_contains($pan('p-tps-seo-manager-seo'), '?section=p-tps-seo-manager-analytics&amp;tab=ga4'), 'Panoramica SEO: errore dichiarato e dettaglio nello stesso pannello');
$box = tpsSeoTechnical($m);
sok(str_contains($box, 'id="fonte-ga4"') && str_contains($box, 'proprietà 123456789') && str_contains($box, 'Misurazione sul sito: spenta'), 'riquadro GA4');
// OAuth: riuso del client di Search Console, ambito diverso, ritorno riconosciuto dallo state
$m->gscOAuthFinish($p0 = $m->gscOAuthStart($clientJson), $p0['state'], 'test-code');
$x = tpsSeoTechAction($m, 'seo_ga4_oauth_start', ['ga4_property' => '123456789', 'oauth_json' => '']);
$p4 = $_SESSION['ga4_oauth_pending'] ?? null;
sok(is_array($p4) && str_contains($p4['url'], rawurlencode(TpsSeoGa4::SCOPE)) && !str_contains($p4['url'], 'webmasters'), 'OAuth GA4 con ambito analytics.readonly: ' . $x);
$oauthScope = TpsSeoGa4::SCOPE;
$_GET = ['gsc_oauth_state' => 'altro', 'gsc_oauth_code' => 'test-code'];
sok(str_contains(tpsSeoTechnical($m), 'non valida o scaduta') && isset($_SESSION['ga4_oauth_pending']), 'state sconosciuto rifiutato');
$_GET['gsc_oauth_state'] = $p4['state'];
sok(str_contains(tpsSeoTechnical($m), 'Google Analytics 4 collegato via OAuth') && $m->ga4Method() === 'oauth' && !isset($_SESSION['ga4_oauth_pending']), 'OAuth GA4 completato');
$_GET = []; $oauthScope = null;
$m->removeSecret('gsc_oauth');
sok($m->ga4() !== null, 'togliere Search Console non scollega GA4');
// misurazione sul sito
sok(str_contains(tpsSeoTechAction($m, 'seo_ga4_tag', ['ga4_tag_id' => 'G-ABC1234567', 'state' => 'on']), 'informativa privacy') && !$m->settings()['ga4_tag_on'], 'tag: serve la conferma dell\'informativa');
sok(str_contains(tpsSeoTechAction($m, 'seo_ga4_tag', ['ga4_tag_id' => 'UA-1', 'state' => 'on', 'privacy' => 'yes']), 'Non salvate'), 'tag: ID non valido');
sok(str_contains(TpsSeoGa4::publicScript($priv, 'production', true), 'non attivo'), 'spento: script vuoto');
sok(str_contains(tpsSeoTechAction($m, 'seo_ga4_tag', ['ga4_tag_id' => 'g-abc1234567', 'state' => 'on', 'privacy' => 'yes']), 'Misurazione attivata'), 'tag attivato');
$js = TpsSeoGa4::publicScript($priv, 'production', true);
sok(str_contains($js, "'G-ABC1234567'") && !str_contains($js, '__TPS_GA4_ID__'), 'script con ID');
foreach ([['staging', true], ['production', false]] as [$env, $pon]) sok(str_contains(TpsSeoGa4::publicScript($priv, $env, $pon), 'non attivo'), 'mai fuori produzione o a plugin spento');
sok(!str_contains($js, '123456789') && !str_contains($js, 'refresh'), 'nello script pubblico solo l\'ID misurazione');
tpsSeoTechAction($m, 'seo_settings', ['timezone' => 'Europe/Rome', 'ga4_tag_id' => 'G-ZZZZZZZZZZ', 'ga4_property' => '987654321']);
sok($m->settings()['ga4_tag_id'] === 'G-ABC1234567' && $m->settings()['ga4_property'] === '123456789', 'le impostazioni senza password non toccano GA4');
tpsSeoTechAction($m, 'seo_ga4_tag', ['ga4_tag_id' => 'G-ABC1234567', 'state' => 'off']);
sok(str_contains(TpsSeoGa4::publicScript($priv, 'production', true), 'non attivo'), 'tag spento');
// cambio di proprietà: i dati della precedente non restano mescolati
tpsSeoTechAction($m, 'seo_ga4_key', ['ga4_property' => '987654321', 'key' => $keyJson]);
sok($m->settings()['ga4_property'] === '987654321' && $rep->ga4LastDay() === null, 'proprietà cambiata: dati precedenti tolti');
sok(str_contains(tpsSeoTechAction($m, 'seo_ga4_remove', []), 'scollegato') && $m->ga4() === null && $m->readJson('ga4-state.json')['connected'] === false, 'scollegato');
$ga4Log = implode('|', array_column($rep->runs(50, 'ga4'), 'message'));
sok(str_contains($ga4Log, 'collegato in sola lettura') && str_contains($ga4Log, 'scollegato dal pannello') && str_contains($ga4Log, 'Misurazione GA4 sul sito attivata'), 'collegamento e scollegamento nel registro');

// ---------------------------------------------------------------- Bing, PageSpeed, IndexNow
sok(str_contains(tpsSeoTechAction($m, 'seo_secret', ['name' => 'bing', 'value' => 'BINGKEYSBAGLIATA0000']), 'non riuscito'), 'chiave Bing errata rifiutata');
$m->saveSettings(['bing_site' => 'https://example.test/']);
$x = tpsSeoTechAction($m, 'seo_secret', ['name' => 'bing', 'value' => 'BINGKEY0123456789abcdef']); sok(str_contains($x, 'Bing collegato') && $m->settings()['bing_site'] === 'https://www.example.test/', 'Bing collegato, sito dell\'account adottato (www/senza www): ' . $x);
sok(!str_contains((string)file_get_contents($priv . '/plugin-data/tps-seo-manager/bing.key.enc'), 'BINGKEY'), 'chiave Bing cifrata');
$msg = $m->job('bing');
sok(str_contains($msg, '1 giorni') && $rep->bingTotals($lastDay, $lastDay)['clicks'] === 2 && $rep->bingTop('q', $lastDay, $lastDay)[0]['key'] === 'nduja calabrese', 'Bing: ' . $msg);
sok(str_contains(tpsSeoTechAction($m, 'seo_secret', ['name' => 'psi', 'value' => 'PSIKEY0123456789abcdef']), '93/100'), 'PageSpeed collegato con la misura della home');
// pagine da misurare: dalla sitemap del sito, sezioni comprese
$B = 'https://www.example.test';
file_put_contents($site . '/sitemap.xml', '<urlset>' . implode('', array_map(fn($x) => "<url><loc>$B$x</loc></url>", ['/', '/en/', '/en/blog/', '/blog/', '/blog/a/', '/blog/b/', '/contatti/', '/ricette/fileja/'])) . '</urlset>');
sok($m->psiUrls() === ["$B/", "$B/blog/", "$B/ricette/fileja/"], 'velocità: sezioni della sitemap e pagine viste, nessun indirizzo inesistente: ' . json_encode($m->psiUrls()));
$msg = $m->job('psi');
$psi = $rep->psiLatest();
$psiD = $rep->psiLatest('desktop');
sok(count($psiD) === count($psi) && (int)$psiD[0]['perf'] === 99, 'PageSpeed anche da desktop');
sok(str_contains($msg, 'misure (mobile e desktop)') && count($psi) === 3 && (int)$psi[0]['perf'] === 93 && abs((float)$psi[0]['f_cls'] - 0.03) < 1e-9 && TpsSeoPsi::grade('lcp', 1900.5) === 'good', 'PageSpeed: ' . $msg);
sok(str_contains($m->job('psi', microtime(true) + 20), '2 misure'), 'dal pannello solo la home, mobile e desktop');
file_put_contents($site . '/sitemap.xml', $map0);
sok(str_contains($m->job('indexnow'), 'non configurato'), 'IndexNow senza chiave');
$m->saveSettings(['indexnow_key' => 'testkey12345']);
try { $m->job('indexnow'); sok(false, 'IndexNow senza file'); } catch (RuntimeException $e) { sok(str_contains($e->getMessage(), 'testkey12345.txt'), 'file della chiave richiesto'); }
file_put_contents($site . '/testkey12345.txt', "testkey12345\n");
$msg = $m->job('indexnow');
sok(str_contains($msg, '3 indirizzi') && count($GLOBALS['indexnow'][0]['urlList']) === 3 && $GLOBALS['indexnow'][0]['host'] === 'www.example.test', 'IndexNow prima volta: ' . $msg);
sok(str_contains($m->job('indexnow'), 'nessuna pagina cambiata'), 'IndexNow: nulla di nuovo');
file_put_contents($site . '/ricette/fileja/index.html', str_replace('<h1>Fileja</h1>', '<h1>Fileja</h1><p>Aggiunta</p>', (string)file_get_contents($site . '/ricette/fileja/index.html')));
$m->job('health');
$msg = $m->job('indexnow');
sok(str_contains($msg, '1 indirizzi') && end($GLOBALS['indexnow'])['urlList'] === ['https://www.example.test/ricette/fileja/'], 'IndexNow solo la pagina cambiata: ' . $msg);
file_put_contents($site . '/ricette/fileja/index.html', str_replace('<p>Aggiunta</p>', '<p>Aggiunta due</p>', (string)file_get_contents($site . '/ricette/fileja/index.html')));
$m->job('health');
$GLOBALS['indexnow429'] = true;
try { $m->job('indexnow'); sok(false, 'IndexNow 429'); } catch (RuntimeException $e) { sok(str_contains($e->getMessage(), 'rallentare'), 'IndexNow 429 spiegato'); }
$GLOBALS['indexnow429'] = false;
sok(str_contains($m->job('indexnow'), '1 indirizzi'), 'dopo il 429 la pagina resta in coda e riparte');
// rapporti importati (OpenSEO)
@mkdir($priv . '/plugin-data/tps-seo-manager/imports', 0700, true);
file_put_contents($priv . '/plugin-data/tps-seo-manager/imports/ai-visibility.json', json_encode(['generated_at' => '2026-12-07', 'summary' => ['mention_rate' => 0.25], 'prompts' => [['prompt' => 'dove comprare nduja', 'engines' => ['chatgpt' => ['mentioned' => true, 'cited' => true], 'perplexity' => ['mentioned' => false]]]], 'competitors' => [['domain' => 'giuincalabria.com', 'mentions' => 3]]]));
file_put_contents($priv . '/plugin-data/tps-seo-manager/imports/backlinks.json', json_encode(['generated_at' => '2026-12-07', 'summary' => ['referring_domains' => 3, 'backlinks' => 7], 'top' => [['domain' => 'prolocociro.it', 'url' => 'https://prolocociro.it/x', 'anchor' => 'uPakk', 'first_seen' => '2026-12-01']], 'new' => [], 'lost' => []]));

// ---------------------------------------------------------------- parole chiave (azioni operative)
$user = ['id' => 1, 'username' => 'antonio', 'role' => 'operational_admin', 'csrf' => 'c', 'can' => fn(string $perm) => true];
$res = $r->run('tps-seo-manager', $r->opActions['p_seo_kw_add']['handler'], ['keywords' => "Fileja Nduja\n  nduja  \nfileja nduja\n", 'target' => 'https://www.example.test/ricette/fileja/'], [], $user);
sok(str_starts_with($res['notice'], '2 parole chiave aggiunte') && $res['query'] === 'tab=parole', 'aggiunta: ' . $res['notice']);
try { tpsSeoKwAdd($m, ['keywords' => 'x', 'target' => 'https://altro.it/x'], $user); sok(false, 'obiettivo esterno accettato'); } catch (InvalidArgumentException) {}
$ranks = array_column($rep->keywordRanks($lastDay), null, 'keyword');
sok(abs($ranks['fileja nduja']['position'] - 6.0) < 0.01 && abs($ranks['fileja nduja']['prev'] - 11.0) < 0.01 && $ranks['fileja nduja']['target'] === '/ricette/fileja/', 'ranking pesato, settimana precedente, obiettivo');
sok($ranks['nduja']['position'] === null, 'parola non in classifica');
sok(array_column($rep->keywordSuggestions($p['from'], $p['to']), 'query') === ['pasta calabrese'], 'suggerimenti solo per ricerche non seguite');

// ---------------------------------------------------------------- pannelli
$_SESSION = ['csrf' => 'c'];
// il runtime crea un proprio manager con cURL: per le viste si usa lo stesso database, già popolato
$html = $r->run('tps-seo-manager', $r->opSections['analytics']['render'], ['days' => '7'], $user);
foreach (['Visitatori unici', 'seo-chart', 'Ricerca', 'ChatGPT', 'Googlebot', 'OpenAI', '/pagina-sparita/', 'plugin_asset=tps-seo-manager/seo.css'] as $s) sok(str_contains($html, $s), "analytics contiene $s");
sok(!str_contains($html, 'style=') && !str_contains($html, '<script'), 'niente stili o script in linea (CSP)');
foreach (['panoramica', 'ricerche', 'pagine', 'parole', 'opportunita', 'indicizzazione', 'bing', 'velocita', 'ai', 'salute', 'registro'] as $tab) {
    $html = $r->run('tps-seo-manager', $r->opSections['seo']['render'], ['tab' => $tab, 'days' => '28'], $user);
    sok(str_contains($html, 'aria-current="page">'), "scheda $tab");
    sok(!str_contains($html, 'style=') && !str_contains($html, '<script'), "scheda $tab senza stili o script in linea");
}
$vel = $r->run('tps-seo-manager', $r->opSections['seo']['render'], ['tab' => 'velocita'], $user);
sok(str_contains($vel, '🖥 Prestazioni') && str_contains($vel, 'Da desktop') && str_contains($vel, '>99<'), 'scheda Velocità con mobile e desktop');
$html = $r->run('tps-seo-manager', $r->opSections['seo']['render'], ['tab' => 'panoramica'], $user);
sok(str_contains($html, 'Clic da Bing') && str_contains($html, 'Velocità su mobile') && (str_contains($html, 'Citato dalle AI') || str_contains($html, 'Arrivi dalle AI')) && str_contains($html, 'Siti che linkano ' . tpsSeoSiteName()), 'panoramica con le altre fonti');
$html = $r->run('tps-seo-manager', $r->opSections['seo']['render'], ['tab' => 'bing'], $user);
sok(str_contains($html, 'nduja calabrese') && str_contains($html, 'ChatGPT Search'), 'scheda Bing');
$html = $r->run('tps-seo-manager', $r->opSections['seo']['render'], ['tab' => 'velocita'], $user);
sok(str_contains($html, 'Prestazioni') && str_contains($html, '1,9 s') && str_contains($html, 'Veloce'), 'scheda velocità');
$html = $r->run('tps-seo-manager', $r->opSections['seo']['render'], ['tab' => 'ai'], $user);
sok(str_contains($html, 'dove comprare nduja') && str_contains($html, 'giuincalabria.com') && str_contains($html, 'prolocociro.it') && str_contains($html, 'OpenAI'), 'scheda AI e backlink');
$html = $r->run('tps-seo-manager', $r->opSections['seo']['render'], ['tab' => 'parole'], $user);
sok(str_contains($html, 'fileja nduja') && str_contains($html, 'seo-rank') && str_contains($html, 'p_seo_kw_remove') && str_contains($html, 'pasta calabrese'), 'scheda parole chiave');
$html = $r->run('tps-seo-manager', $r->opSections['seo']['render'], ['tab' => 'salute'], $user);
sok(str_contains($html, 'Collegamenti interni a pagine inesistenti') && str_contains($html, '<details'), 'scheda salute');
$html = $r->run('tps-seo-manager', $r->opSections['seo']['render'], ['tab' => 'registro'], $user);
sok(str_contains($html, 'Archivio dell') || str_contains($html, 'Nessuna modifica'), 'registro senza editor nel test');
$ro = ['can' => fn(string $perm) => false] + $user;
sok(!str_contains($r->run('tps-seo-manager', $r->opSections['seo']['render'], ['tab' => 'parole'], $ro), 'p_seo_kw_add'), 'senza seo.manage nessun modulo');
$acc = $r->run('tps-seo-manager', $r->opSections['analytics']['render'], ['tab' => 'accessi'], $user);
sok(str_contains($acc, 'Accessi totali al sito') && str_contains($acc, 'Bot e crawler') && str_contains($acc, 'Pannello di gestione') && str_contains($acc, '?section=analytics&amp;tab=accessi'), 'scheda Accessi totali (operativo)');
sok(str_contains($r->run('tps-seo-manager', $r->opSections['analytics']['render'], [], $user), 'Accessi totali (log)'), 'scheda raggiungibile da Analytics');
$_GET = ['tab' => 'accessi'];
$tA = $r->run('tps-seo-manager', $r->sections['p-tps-seo-manager-analytics']['render']);
sok(str_contains($tA, 'Accessi totali al sito') && str_contains($tA, '?section=p-tps-seo-manager-analytics&amp;tab=traffico'), 'Analytics nel pannello tecnico, link della sezione tecnica');
$_GET = ['tab' => 'parole'];
$tS = $r->run('tps-seo-manager', $r->sections['p-tps-seo-manager-seo']['render']);
sok(str_contains($tS, 'SEO e posizionamento') && str_contains($tS, '?section=p-tps-seo-manager-seo&amp;tab=') && !str_contains($tS, 'p_seo_kw_'), 'SEO nel pannello tecnico');
sok(str_contains($tS, 'Aggiungi parole chiave') && str_contains($tS, 'value="seo_kw_add"') && str_contains($tS, 'value="seo_kw_remove"') && str_contains($tS, 'name="section" value="p-tps-seo-manager-seo"') && str_contains($tS, 'name="csrf" value="c"'), 'modulo delle parole chiave nel pannello tecnico (#209)');
$kwT = fn(string $words, string $target): string => $r->run('tps-seo-manager', $r->actions['seo_kw_add']['handler'], ['keywords' => $words, 'target' => $target]);
sok($r->actions['seo_kw_add']['permission'] === 'seo.configure' && !$r->actions['seo_kw_add']['reauth'] && str_starts_with($kwT("prova tecnica\nPROVA  tecnica", '/prova/'), '1 parole chiave aggiunte'), 'parola aggiunta dal pannello tecnico, doppione scartato');
sok(str_contains($kwT('prova tecnica', '/prova/'), '0 parole chiave aggiunte, 1 già seguite per questa pagina'), 'già seguita per la stessa pagina');
sok(str_contains($kwT('prova tecnica', '/altra/'), 'prova tecnica → /prova/') && array_column($rep->keywords(), 'target', 'keyword')['prova tecnica'] === '/prova/', 'conflitto segnalato e non cambiato');
$kwId = (int)array_column($rep->keywords(), 'id', 'keyword')['prova tecnica'];
sok($r->run('tps-seo-manager', $r->actions['seo_kw_remove']['handler'], ['id' => (string)$kwId]) === 'Parola chiave tolta.', 'parola tolta dal pannello tecnico');
$_GET = [];
$tech = $r->run('tps-seo-manager', $r->sections['p-tps-seo-manager-seo-manager']['render']);
sok(str_contains($tech, 'example.main.it-ssl_log') && str_contains($tech, 'Stato: collegato') && str_contains($tech, 'id="fonte-bing"') && str_contains($tech, 'Ultimo tentativo') && str_contains($tech, 'seo_gsc_key') && str_contains($tech, 'name="csrf" value="c"'), 'pannello tecnico');
sok(str_contains($tech, 'id="fonte-audit"') && str_contains($tech, 'seo_audit_send'), 'audit giornaliero nel pannello tecnico');
// ---------------------------------------------------------------- audit giornaliero (0.6.0)
sok(isset($r->actions['seo_audit_send']) && $r->actions['seo_audit_send']['permission'] === 'seo.configure', 'azione di invio dell\'audit');
$rome = new DateTimeZone('Europe/Rome');
sok(TpsSeoAudit::due($m, new DateTimeImmutable('2030-03-10 00:40', $rome)) === null, 'prima delle 01:00 nessun audit');
sok(TpsSeoAudit::due($m, new DateTimeImmutable('2030-03-10 01:07', $rome)) === '2030-03-09', 'dalle 01:00 l\'audit del giorno prima');
[$aSubj, $aText] = TpsSeoAudit::compose($m, $today);
foreach (['VISITE (PERSONE', 'ACCESSI TOTALI DAL LOG DEL SERVER', 'Richieste totali', 'BOT E CRAWLER', 'Google [motore]', 'PAGINE NON TROVATE', '/pagina-sparita/', 'SEO: GOOGLE SEARCH CONSOLE', 'SALUTE DEL SITO', 'Punteggio', 'LAVORI AUTOMATICI', 'p-tps-seo-manager-analytics'] as $want) sok(str_contains($aText, $want), 'testo dell\'audit: ' . $want);
sok(mb_strlen($aText) <= 8000 && str_contains($aSubj, 'visitatori'), 'audit entro i limiti del Core');
// errori 5xx per codice e percorso (0.6.2): il 503 analytics senza chiave è atteso, il 500 vero si segnala
$m->db->add('server_errors', ['day' => $today, 'status' => 503, 'path' => '/backend/analytics-api.php'], ['hits' => 9]);
[, $aText5] = TpsSeoAudit::compose($m, $today);
sok(str_contains($aText5, '503 /backend/analytics-api.php: 9 (atteso: endpoint analytics senza chiave)') && !str_contains($aText5, 'risposte con errore del server'), '503 analytics atteso: spaccato senza avviso');
$m->db->add('server_errors', ['day' => $today, 'status' => 500, 'path' => '/backend/'], ['hits' => 2]);
[, $aText5] = TpsSeoAudit::compose($m, $today);
sok(str_contains($aText5, '500 /backend/: 2') && str_contains($aText5, '! 2 risposte con errore del server (5xx)'), '500 vero segnalato con percorso, 503 atteso escluso dal conteggio');
// raccolta dal log: percorso senza query string
$pdo5 = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$table5 = fn(string $n): string => 'twc_p_tps_seo_manager_' . $n;
TpsSeoDb::migrate1($pdo5, $table5); TpsSeoDb::ensure3($pdo5, $table5); TpsSeoDb::ensure4($pdo5, $table5);
$db5 = new TpsSeoDb($pdo5, $table5);
$log5 = $home . '/errori-ssl_log';
file_put_contents($log5, $L('203.0.113.9', 'GET /backend/analytics-api.php?route=status&key=segreta', 503, '-', $chrome)
    . $L('203.0.113.9', 'GET /backend/analytics-api.php?route=traffic', 503, '-', $chrome)
    . $L('203.0.113.9', 'POST /backend/', 500, '-', $chrome));
(new TpsSeoAccessLog($db5, ['www.example.test'], 'Europe/Rome', $home . '/salts5'))->ingest($log5, []);
$errs5 = (new TpsSeoReport($db5))->serverErrors($today, $today);
sok($errs5 === [['status' => 503, 'path' => '/backend/analytics-api.php', 'hits' => 2], ['status' => 500, 'path' => '/backend/', 'hits' => 1]], '5xx raccolti per codice e percorso senza query: ' . json_encode($errs5));
$mails = [];
$r->adminEmailFor = fn() => 'tecnico@example.test';
$r->mailer = function (string $to, string $subj, string $text) { throw new RuntimeException('SMTP giù'); };
$res = $r->run('tps-seo-manager', $r->actions['seo_audit_send']['handler'], []);
sok(str_starts_with($res, 'Non riuscito') && !isset($m->readJson('audit-state.json')['day']), 'invio fallito: nessuno stato, si riprova');
$r->mailer = function (string $to, string $subj, string $text) use (&$mails) { $mails[] = [$to, $subj, $text]; };
$res = $r->run('tps-seo-manager', $r->actions['seo_audit_send']['handler'], []);
$yday = (new DateTimeImmutable('now', $rome))->modify('-1 day')->format('Y-m-d');
sok(str_starts_with($res, 'Fatto') && count($mails) === 1 && $mails[0][0] === 'tecnico@example.test' && preg_match('/^[\x20-\x7e]+$/', $mails[0][1]) === 1, 'audit inviato all\'Amministratore tecnico: ' . $res);
sok(($m->readJson('audit-state.json')['day'] ?? '') === $yday && TpsSeoAudit::due($m) === null, 'audit di ieri segnato come inviato: nessun doppione dal cron');
$r->adminEmailFor = fn() => '';
sok(str_contains($r->run('tps-seo-manager', $r->actions['seo_audit_send']['handler'], []), 'Amministratore tecnico non disponibile') && count($mails) === 1, 'senza indirizzo dell\'Amministratore tecnico nessun invio');
sok(str_contains(tpsSeoTechAction($m, 'seo_settings', ['timezone' => 'Marte/Base']), 'Non salvate'), 'impostazione non valida rifiutata');
sok(str_contains(tpsSeoTechAction($m, 'seo_secret', ['name' => 'bing', 'value' => "\u{00A0}BINGKEY0123456789abcdef\u{200B} "]), 'Bing collegato'), 'chiave Bing con spazi invisibili ripulita');
tpsSeoTechAction($m, 'seo_secret', ['name' => 'psi', 'value' => 'corta']);
$lastA = $m->readJson('last-actions.json');
sok(($lastA['psi']['ok'] ?? true) === false && ($lastA['bing']['ok'] ?? false) === true, 'esito dell\'ultimo tentativo ricordato per fonte');
sok(str_contains(tpsSeoTechAction($m, 'seo_run', ['job' => 'health']), 'Fatto'), 'lavoro manuale');
// cron dal runtime: il lavoro orario del log gira (manager del runtime, stesso database)
$m->removeGscKey(); $m->removeSecret('bing'); $m->removeSecret('psi'); $m->saveSettings(['indexnow_key' => '']); // il cron del runtime userebbe la rete vera
$out = $r->runCron(time() + 7200);
sok(($out['tps-seo-manager:log'] ?? '') === 'ok' && ($out['tps-seo-manager:nightly'] ?? '') === 'ok', 'cron: ' . json_encode($out));
$res = $r->run('tps-seo-manager', $r->opActions['p_seo_kw_remove']['handler'], ['id' => (string)$ranks['nduja']['id']], [], $user);
sok($res['notice'] === 'Parola chiave tolta.' && count($rep->keywords()) === 1, 'rimozione');
sok(is_array(($r->services['seo.summary'])()()['traffic']), 'servizio riepilogo');
// servizio seo.keywords (0.6.2): elenco e track per l'operazione omonima delle richieste all'editor
$kwSvc = ($r->services['seo.keywords'])();
$tr = ($kwSvc['track'])(['  Fileja  FATTA in casa ', 'pasta vibonese'], '/ricette/fileja-alla-nduja/', 'claude');
sok($tr['added'] === ['fileja fatta in casa', 'pasta vibonese'] && $tr['conflicts'] === [], 'track: aggiunte normalizzate ' . json_encode($tr));
$tr = ($kwSvc['track'])(['pasta vibonese', 'fileja fatta in casa'], '/dispensa/nduja/', 'claude');
sok(count($tr['conflicts']) === 2 && $tr['conflicts'][0]['target'] === '/ricette/fileja-alla-nduja/', 'track: conflitto con altra pagina segnalato, nulla cambiato');
sok(in_array('pasta vibonese', array_column(($kwSvc['list'])(), 'keyword'), true), 'list: parole seguite');
$tr = ($kwSvc['track'])(['https test'], 'https://www.example.test/ricette/x/', 'claude');
sok($tr['added'] === ['https test'] && array_column(($kwSvc['list'])(), 'target', 'keyword')['https test'] === '/ricette/x/', 'track: indirizzo completo del sito ridotto al percorso');
foreach ([[[], '/a/'], [['x'], 'https://altro.test/a/'], [['x'], 'senza-barra']] as [$k, $t]) {
    $bad = false; try { ($kwSvc['track'])($k, $t, 'claude'); } catch (InvalidArgumentException) { $bad = true; }
    sok($bad, 'track rifiutato: ' . json_encode([$k, $t]));
}
// Dentro una transazione altrui il costruttore non esegue DDL (MySQL farebbe un commit implicito: incidente 22/12/2026)
$txDir = sys_get_temp_dir() . '/seo-tx-' . bin2hex(random_bytes(4));
$txPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$txT = static fn(string $n): string => 'twc_p_tps_seo_manager_' . $n;
TpsSeoDb::migrate1($txPdo, $txT);
$txPdo->beginTransaction();
$txM = new TpsSeoManager(new TpsSeoDb($txPdo, $txT), $txDir, __DIR__ . '/..');
sok($txPdo->inTransaction() && !is_file($txDir . '/schema-2') && !is_file($txDir . '/schema-4'), 'in transazione: nessuno schema creato');
sok($txM->trackKeywords(['parola in transazione'], '/x/', 'claude')['added'] === ['parola in transazione'], 'in transazione: track funziona con lo schema 1');
$txPdo->commit();
new TpsSeoManager(new TpsSeoDb($txPdo, $txT), $txDir, __DIR__ . '/..');
sok(is_file($txDir . '/schema-4'), 'fuori transazione: schemi creati');

// seconda esecuzione dell'entrypoint
$r->update('tps-seo-manager'); sok($rt()->boot() === [], 'seconda esecuzione');

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($home, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); rmdir($home);
echo "seo-manager plugin OK\n";
