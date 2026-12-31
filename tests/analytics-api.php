<?php
declare(strict_types=1);
/** Test API di lettura Analytics/SEO: auth, metodi, parametri, busta, rotte sui dati aggregati (SQLite). */
require __DIR__ . '/../backend/site-config.php';
require __DIR__ . '/../backend/analytics-api-core.php';
require __DIR__ . '/../tps/plugins/tps-seo-manager/src/Db.php';
require __DIR__ . '/../tps/plugins/tps-seo-manager/src/SiteHealth.php';
require __DIR__ . '/../tps/plugins/tps-seo-manager/src/Report.php';

// Host e prefisso della chiave dalla definizione del sito (backend/site.php): il test vale per ogni Template.
$H = webCoreSiteDefinition()['environments']['production']['host'];
$P = str_replace('-', '_', webCoreSiteDefinition()['slug']) . '_';

function apiCheck(bool $valid, string $test): void
{
    if (!$valid) throw new RuntimeException($test);
}

$base = sys_get_temp_dir() . '/tps-analytics-api-test-' . bin2hex(random_bytes(4));
$private = $base . '/private';
$pluginData = $private . '/plugin-data/tps-seo-manager';
mkdir($pluginData, 0700, true);
file_put_contents($pluginData . '/settings.json', json_encode(['property' => 'sc-domain:example.test']));
file_put_contents($pluginData . '/health.json', json_encode([
    'checked_at' => '2026-12-18 03:00:00', 'pages' => 20, 'urls' => ['https://' . $H . '/'],
    'issues' => ['desc_missing' => [['url' => 'https://' . $H . '/guide/', 'detail' => '']]],
    'counts' => ['desc_missing' => 1],
]));

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$table = static fn(string $n): string => 'twc_p_tps_seo_manager_' . $n;
TpsSeoDb::migrate1($pdo, $table);
TpsSeoDb::ensure2($pdo, $table);
$db = new TpsSeoDb($pdo, $table);
$db->put('daily', ['day' => '2026-12-17'], ['views' => 100, 'visitors' => 80]);
$db->put('daily', ['day' => '2026-12-18'], ['views' => 120, 'visitors' => 90]);
$db->put('sources', ['day' => '2026-12-18', 'channel' => 'Ricerca', 'source' => 'google'], ['views' => 60]);
$db->put('pages', ['day' => '2026-12-18', 'path' => '/guide/'], ['views' => 40, 'entries' => 25, 'search' => 20]);
$db->put('bots', ['day' => '2026-12-18', 'bot' => 'Google'], ['hits' => 30, 'pages' => 25, 's3xx' => 1, 's4xx' => 0, 's5xx' => 0]);
$db->put('gsc_days', ['day' => '2026-12-16'], ['clicks' => 10, 'impressions' => 200, 'position' => 8.5]);
$db->put('gsc_days', ['day' => '2026-12-17'], ['clicks' => 12, 'impressions' => 220, 'position' => 8.0]);
$pdo->exec("INSERT INTO twc_p_tps_seo_manager_gsc_rows (day,query,page,clicks,impressions,position) VALUES
    ('2026-12-17','automazione processi pmi','https://$H/guide/',5,100,7.5),
    ('2026-12-17','sito web aziendale costi','https://$H/guide/',2,80,12.0)");
$db->put('gsc_dims', ['day' => '2026-12-17', 'dim' => 'device', 'val' => 'MOBILE'], ['clicks' => 7, 'impressions' => 150, 'position' => 8.0]);
$db->put('gsc_index', ['uh' => sha1('https://' . $H . '/')], [
    'url' => 'https://' . $H . '/', 'verdict' => 'PASS', 'coverage' => 'Inviata e indicizzata',
    'last_crawl' => '2026-12-15', 'google_canonical' => 'https://' . $H . '/', 'checked_at' => '2026-12-17 04:00:00',
]);
$db->put('bing_days', ['day' => '2026-12-17'], ['clicks' => 3, 'impressions' => 40]);
$pdo->exec("INSERT INTO twc_p_tps_seo_manager_psi (url,run_at,perf,seo,a11y,bp,lcp,cls,tbt,fcp,device)
    VALUES ('https://$H/','2026-12-15 03:00:00',88,95,90,92,2.1,0.01,120,1.4,'mobile')");
$db->logRun('gsc', true, 'Search Console 2026-12-13 → 2026-12-18: 2 giorni, 3 righe ricerca/pagina', '2026-12-18 03:10:00');

$now = (new DateTimeImmutable('2026-12-19 10:30:00', new DateTimeZone('Europe/Rome')))->getTimestamp();
$api = new TpsAnalyticsApi($pdo, $private, $pluginData);

// Senza chiave configurata: 503 not_configured, nessun dato.
$res = $api->handle('GET', ['route' => 'status'], null, '203.0.113.1', $now);
apiCheck($res['code'] === 503 && $res['body']['error']['code'] === 'not_configured', '503 senza chiave configurata');

// Metodo non GET: 405 anche senza autenticazione.
$res = $api->handle('POST', ['route' => 'status'], null, '203.0.113.1', $now);
apiCheck($res['code'] === 405 && $res['body']['error']['code'] === 'method_not_allowed', '405 metodo non GET');

// Chiave generata e salvata come hash, permessi 0600.
$key = TpsAnalyticsApi::generateKey();
TpsAnalyticsApi::saveKeys($private, [['id' => 'test0001', 'sha256' => hash('sha256', $key), 'created_at' => '2026-12-19T10:30:00+01:00']]);
apiCheck((fileperms(TpsAnalyticsApi::keyFile($private)) & 0777) === 0600, 'file chiave 0600');
apiCheck(!str_contains((string)file_get_contents(TpsAnalyticsApi::keyFile($private)), $key), 'chiave in chiaro non salvata');
$auth = 'Bearer ' . $key;

// Chiave assente o errata: 401 generico.
$res = $api->handle('GET', ['route' => 'status'], null, '203.0.113.2', $now);
apiCheck($res['code'] === 401 && $res['body']['error']['code'] === 'unauthorized', '401 senza chiave');
$res = $api->handle('GET', ['route' => 'status'], 'Bearer ' . str_repeat('x', 40), '203.0.113.2', $now);
apiCheck($res['code'] === 401, '401 chiave errata');

// Rotazione: seconda chiave valida, entrambe accettate.
$key2 = TpsAnalyticsApi::generateKey();
TpsAnalyticsApi::saveKeys($private, [
    ['id' => 'test0002', 'sha256' => hash('sha256', $key2), 'created_at' => '2026-12-19T10:31:00+01:00'],
    ['id' => 'test0001', 'sha256' => hash('sha256', $key), 'created_at' => '2026-12-19T10:30:00+01:00'],
]);
$auth = 'Bearer ' . $key2;
$res = $api->handle('GET', ['route' => 'status'], 'Bearer ' . $key, '203.0.113.3', $now);
apiCheck($res['code'] === 200, 'chiave precedente valida dopo rotazione');

// Header personalizzato X-TPS-Analytics-Key: stessa chiave, trasporto alternativo
// dove Authorization non arriva a PHP (Trasys, 25/12/2026).
$res = $api->handle('GET', ['route' => 'status'], null, '203.0.113.3', $now, $key2);
apiCheck($res['code'] === 200, 'header personalizzato con chiave valida');
$res = $api->handle('GET', ['route' => 'status'], null, '203.0.113.3', $now, $key);
apiCheck($res['code'] === 200, 'header personalizzato con chiave precedente dopo rotazione');
$res = $api->handle('GET', ['route' => 'status'], $auth, '203.0.113.3', $now, $key2);
apiCheck($res['code'] === 200, 'entrambi gli header con la stessa chiave');
$res = $api->handle('GET', ['route' => 'status'], null, '203.0.113.2', $now, str_repeat('x', 40));
apiCheck($res['code'] === 401, 'header personalizzato con chiave errata');
$res = $api->handle('GET', ['route' => 'status'], $auth, '203.0.113.2', $now, $key);
apiCheck($res['code'] === 401, 'header discordanti respinti anche se entrambi validi');
$res = $api->handle('GET', ['route' => 'status'], 'Basic abc', '203.0.113.2', $now, $key2);
apiCheck($res['code'] === 401, 'Authorization malformato respinto anche con header personalizzato valido');
$res = $api->handle('GET', ['route' => 'status'], $auth, '203.0.113.2', $now, 'corta');
apiCheck($res['code'] === 401, 'header personalizzato malformato respinto anche con Bearer valido');
// Recupero header da $_SERVER e dagli header grezzi, nome case-insensitive.
apiCheck(TpsAnalyticsApi::apiKeyHeader(['HTTP_X_TPS_ANALYTICS_KEY' => ' ' . $key2 . ' ']) === $key2, 'apiKeyHeader da $_SERVER');
apiCheck(TpsAnalyticsApi::apiKeyHeader([], ['x-tps-analytics-key' => $key2]) === $key2, 'apiKeyHeader da header grezzi');
apiCheck(TpsAnalyticsApi::apiKeyHeader([], []) === '', 'apiKeyHeader assente');

// Status: fonti, freschezza, GA4 non configurato.
$res = $api->handle('GET', ['route' => 'status'], $auth, '203.0.113.3', $now);
apiCheck($res['code'] === 200 && $res['body']['data_status'] === 'complete', 'status ok');
$sources = $res['body']['rows']['sources'];
apiCheck($sources['search_console']['configured'] === true && $sources['search_console']['last_data_date'] === '2026-12-17' && $sources['search_console']['property'] === 'sc-domain:example.test', 'status GSC proprietà e freschezza');
apiCheck($sources['google_analytics_4']['configured'] === false, 'status GA4 non configurato');
apiCheck($res['body']['rows']['last_runs'][0]['job'] === 'gsc' && str_contains($res['body']['rows']['last_runs'][0]['message'], 'righe'), 'status ultimo run con dettaglio job');

// Traffico con confronto periodo precedente.
$res = $api->handle('GET', ['route' => 'traffic', 'from' => '2026-12-17', 'to' => '2026-12-18', 'compare' => 'previous'], $auth, '203.0.113.3', $now);
apiCheck($res['code'] === 200 && $res['body']['totals']['views'] === 220 && $res['body']['totals']['search'] === 60, 'traffic totali');
apiCheck($res['body']['compare_period']['to'] === '2026-12-16' && $res['body']['rows']['top_pages'][0]['path'] === '/guide/', 'traffic confronto e pagine');

// Search Console: riepilogo, query, pagine, query di pagina.
$res = $api->handle('GET', ['route' => 'gsc-summary', 'from' => '2026-12-16', 'to' => '2026-12-18'], $auth, '203.0.113.3', $now);
apiCheck($res['body']['totals']['clicks'] === 22 && $res['body']['data_status'] === 'partial', 'gsc-summary totali e freschezza');
apiCheck($res['body']['property'] === 'sc-domain:example.test', 'gsc-summary proprietà');
$res = $api->handle('GET', ['route' => 'gsc-queries', 'from' => '2026-12-17', 'to' => '2026-12-17', 'limit' => '1'], $auth, '203.0.113.3', $now);
apiCheck(count($res['body']['rows']) === 1 && $res['body']['rows'][0]['key'] === 'automazione processi pmi' && $res['body']['property'] === 'sc-domain:example.test' && $res['body']['freshness']['last_data_date'] === '2026-12-17', 'gsc-queries limit, proprietà e freschezza');
$res = $api->handle('GET', ['route' => 'gsc-page-queries', 'page' => 'https://' . $H . '/guide/', 'from' => '2026-12-17', 'to' => '2026-12-17'], $auth, '203.0.113.3', $now);
apiCheck(count($res['body']['rows']) === 2, 'gsc-page-queries');
$res = $api->handle('GET', ['route' => 'gsc-page-queries', 'from' => '2026-12-17', 'to' => '2026-12-17'], $auth, '203.0.113.3', $now);
apiCheck($res['code'] === 400, 'gsc-page-queries senza page 400');

// Parole chiave seguite: con dati Search Console posizione e pagina obiettivo; senza dati l'elenco resta leggibile
// (serve alla scelta delle parole di una pagina nuova, operazione track).
$pdo->exec("INSERT INTO twc_p_tps_seo_manager_keywords (keyword, target, created_at, created_by) VALUES ('automazione processi pmi', '/guide/', '2026-12-10 10:00:00', 'claude')");
$res = $api->handle('GET', ['route' => 'keywords'], $auth, '203.0.113.3', $now);
apiCheck($res['code'] === 200 && $res['body']['rows'][0]['keyword'] === 'automazione processi pmi' && $res['body']['rows'][0]['target'] === '/guide/'
    && $res['body']['rows'][0]['created_by'] === 'claude' && $res['body']['rows'][0]['impressions'] === 100, 'keywords con Search Console');
$pdo2k = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$dbk = new TpsSeoDb($pdo2k, static fn(string $n): string => 'twc_p_tps_seo_manager_' . $n);
TpsSeoDb::migrate1($pdo2k, static fn(string $n): string => 'twc_p_tps_seo_manager_' . $n);
foreach (['migrate2', 'migrate3'] as $mg) if (method_exists('TpsSeoDb', $mg)) TpsSeoDb::$mg($pdo2k, static fn(string $n): string => 'twc_p_tps_seo_manager_' . $n);
$pdo2k->exec("INSERT INTO twc_p_tps_seo_manager_keywords (keyword, target, created_at, created_by) VALUES ('fileja', '/ricette/fileja/', '2026-12-10 10:00:00', 'claude')");
$resk = (new TpsAnalyticsApi($pdo2k, $private, $pluginData))->handle('GET', ['route' => 'keywords'], $auth, '203.0.113.3', $now);
apiCheck($resk['code'] === 200 && $resk['body']['data_status'] === 'partial' && $resk['body']['rows'][0]['keyword'] === 'fileja'
    && $resk['body']['rows'][0]['position'] === null && $resk['body']['rows'][0]['target'] === '/ricette/fileja/', 'keywords senza Search Console: elenco leggibile ' . json_encode($resk['body']));

// Indicizzazione, salute, crawler, Bing, PageSpeed, opportunità, GA4.
$res = $api->handle('GET', ['route' => 'indexing', 'url' => 'https://' . $H . '/'], $auth, '203.0.113.3', $now);
apiCheck($res['body']['rows'][0]['verdict'] === 'PASS' && $res['body']['property'] === 'sc-domain:example.test', 'indexing con proprietà');
$res = $api->handle('GET', ['route' => 'indexing', 'url' => 'https://example.com/'], $auth, '203.0.113.3', $now);
apiCheck($res['code'] === 400, 'indexing url fuori dominio 400');
$res = $api->handle('GET', ['route' => 'health'], $auth, '203.0.113.3', $now);
apiCheck($res['body']['totals']['pages'] === 20 && isset($res['body']['totals']['score']['score']), 'health');
$res = $api->handle('GET', ['route' => 'crawlers', 'from' => '2026-12-18', 'to' => '2026-12-18'], $auth, '203.0.113.3', $now);
apiCheck($res['body']['rows']['bots'][0]['bot'] === 'Google' && $res['body']['rows']['bots'][0]['hits'] === 30, 'crawlers');
$res = $api->handle('GET', ['route' => 'bing', 'from' => '2026-12-17', 'to' => '2026-12-17'], $auth, '203.0.113.3', $now);
apiCheck($res['body']['totals']['clicks'] === 3, 'bing');
$res = $api->handle('GET', ['route' => 'pagespeed'], $auth, '203.0.113.3', $now);
apiCheck($res['body']['rows'][0]['perf'] === 88, 'pagespeed');
$res = $api->handle('GET', ['route' => 'opportunities', 'from' => '2026-12-17', 'to' => '2026-12-17'], $auth, '203.0.113.3', $now);
apiCheck($res['code'] === 200 && array_key_exists('striking_distance', $res['body']['rows']), 'opportunities');
$res = $api->handle('GET', ['route' => 'ga4-summary'], $auth, '203.0.113.3', $now);
apiCheck($res['code'] === 200 && $res['body']['data_status'] === 'not_configured', 'ga4 not_configured');
// GA4 collegato ma senza dati: empty; con dati: totali, contatti, righe e freschezza.
$ga4 = ['route' => 'ga4-summary', 'from' => '2026-12-17', 'to' => '2026-12-17', 'compare' => 'previous'];
$ga4State = ['property' => '123456789', 'connected' => true, 'synced_at' => '2026-12-19 02:10:00', 'synced_through' => '2026-12-18'];
file_put_contents($pluginData . '/ga4-state.json', json_encode($ga4State));
TpsSeoDb::ensure5($pdo, $table); TpsSeoDb::ensure5($pdo, $table);
$res = $api->handle('GET', $ga4, $auth, '203.0.113.5', $now);
apiCheck($res['body']['data_status'] === 'empty' && $res['body']['rows'] === [] && $res['body']['freshness']['connected'] === true, 'ga4 collegato senza dati: empty');
$db->put('ga4_days', ['day' => '2026-12-17'], ['sessions' => 10, 'users' => 8, 'new_users' => 5, 'engaged' => 6, 'engagement_sec' => 300, 'key_events' => 2]);
$pdo->exec("INSERT INTO {$table('ga4_rows')} (day,kind,k,sessions,users,engaged,events,key_events) VALUES
    ('2026-12-17','c','Organic Search',7,6,5,0,2),('2026-12-17','s','google / organic',7,6,5,0,2),
    ('2026-12-17','l','/contatti/',3,2,2,0,1),('2026-12-17','e','generate_lead',0,0,0,2,2)");
$res = $api->handle('GET', $ga4, $auth, '203.0.113.5', $now);
$b = $res['body'];
apiCheck($b['source'] === 'google_analytics_4' && $b['property'] === '123456789' && $b['data_status'] === 'complete' && $b['period']['from'] === '2026-12-17' && isset($b['generated_at']), 'ga4 busta ' . json_encode($b));
apiCheck($b['totals']['sessions'] === 10 && $b['totals']['leads']['generate_lead'] === 2 && $b['totals']['previous']['sessions'] === 0, 'ga4 totali');
apiCheck($b['rows']['channels'][0]['key'] === 'Organic Search' && $b['rows']['landing_pages'][0]['key'] === '/contatti/' && $b['rows']['events'][0]['lead'] === true && count($b['rows']['daily']) === 1, 'ga4 righe');
apiCheck($b['freshness']['last_data_date'] === '2026-12-17' && $b['freshness']['synced_at'] === '2026-12-19T02:10:00+00:00' && $b['freshness']['synced_through'] === '2026-12-18', 'ga4 freschezza');
apiCheck($api->handle('GET', ['to' => '2026-12-19'] + $ga4, $auth, '203.0.113.5', $now)['body']['data_status'] === 'partial', 'ga4 periodo oltre la raccolta: partial');
apiCheck($api->handle('GET', ['route' => 'status'], $auth, '203.0.113.5', $now)['body']['rows']['sources']['google_analytics_4']['configured'] === true, 'status GA4 configurato');
apiCheck($api->handle('GET', $ga4, 'Bearer ' . str_repeat('x', 40), '203.0.113.6', $now)['code'] === 401, 'ga4 senza chiave valida: 401');

// Periodo vuoto: empty, nessun numero inventato.
$res = $api->handle('GET', ['route' => 'traffic', 'from' => '2025-01-01', 'to' => '2025-01-31'], $auth, '203.0.113.3', $now);
apiCheck($res['body']['data_status'] === 'empty' && $res['body']['totals']['views'] === 0, 'periodo vuoto');

// Parametri invalidi: 400 con codice stabile.
foreach ([
    ['route' => 'traffic', 'from' => '17/12/2026'],
    ['route' => 'traffic', 'from' => '2026-12-18', 'to' => '2026-12-17'],
    ['route' => 'traffic', 'from' => '2025-01-01', 'to' => '2026-12-31'],
    ['route' => 'traffic', 'limit' => '0'],
    ['route' => 'traffic', 'limit' => '1001'],
    ['route' => 'traffic', 'offset' => '-1'],
    ['route' => 'inesistente'],
    ['route' => 'pagespeed', 'device' => 'tablet'],
] as $q) {
    $res = $api->handle('GET', $q, $auth, '203.0.113.4', $now);
    apiCheck($res['code'] === 400 && $res['body']['error']['code'] === 'bad_request', '400 parametri ' . json_encode($q));
}

// Lockout: dopo 10 respinte lo stesso indirizzo resta fuori anche con chiave valida.
for ($i = 0; $i < 10; $i++) $api->handle('GET', ['route' => 'status'], 'Bearer ' . str_repeat('y', 40), '203.0.113.9', $now);
$res = $api->handle('GET', ['route' => 'status'], $auth, '203.0.113.9', $now);
apiCheck($res['code'] === 429 && $res['body']['error']['code'] === 'rate_limited', 'lockout dopo 10 respinte');

// Sola lettura: i dati non sono cambiati.
apiCheck((int)$pdo->query('SELECT SUM(views) FROM twc_p_tps_seo_manager_daily')->fetchColumn() === 220, 'nessuna scrittura sui dati');

// ------------------------------------------------------------ pannello tecnico: gestione chiave senza terminale
foreach (['AccessLog', 'SearchConsole', 'Providers', 'Manager', 'Ui', 'Audit'] as $f) {
    require __DIR__ . '/../tps/plugins/tps-seo-manager/src/' . $f . '.php';
}
require __DIR__ . '/../tps/plugins/tps-seo-manager/src/panels.php';
$_SESSION['csrf'] = 'csrf-test';
$manager = new TpsSeoManager($db, $pluginData, $base . '/backend/plugins/tps-seo-manager',
    static fn(): array => throw new RuntimeException('rete non attesa nei test'));

// La cartella privata del pannello coincide con quella letta dall'endpoint.
apiCheck(tpsSeoAnalyticsPrivateDir($manager) === $private, 'pannello: cartella privata ambiente');
apiCheck(count(tpsSeoAnalyticsKeys($manager) ?? []) === 2, 'pannello: stato chiavi esistenti');

// UI tecnica: riquadro API con stato e pulsanti, hash mai in pagina.
$html = tpsSeoTechnical($manager);
apiCheck(str_contains($html, 'API di lettura per gli agenti (Muse, Claude)') && str_contains($html, 'Ruota la chiave API')
    && str_contains($html, 'Revoca le chiavi API') && str_contains($html, 'test0002'), 'pannello: riquadro chiave API');
apiCheck(!str_contains($html, hash('sha256', $key2)), 'pannello: hash non mostrato');
apiCheck(str_contains($html, 'name="csrf" value="csrf-test"') && str_contains($html, 'name="current_password"')
    && str_contains($html, 'name="otp"'), 'pannello: CSRF e riautenticazione nei form chiave');

// Generazione dal pannello (flusso reale Core: POST azione → notice di sessione →
// redirect 303 → GET pagina, con eventuale refresh): la chiave NON sta nel notice
// generico in cima alla pagina (consumato al primo render, fuori vista dal form),
// ma in uno slot di sessione dedicato renderizzato dentro il riquadro, visibile
// finché non viene chiusa o scade il TTL. Hash 0600, rotazione mantiene la precedente.
unset($_SESSION['seo_analytics_key_once']);
$msg = tpsSeoTechAction($manager, 'seo_analytics_key_generate', []);
apiCheck(!str_contains($msg, $P), 'pannello: chiave fuori dal notice generico');
$panelKey = (string)($_SESSION['seo_analytics_key_once']['key'] ?? '');
apiCheck(preg_match('/^' . preg_quote($P, '/') . '[A-Za-z0-9_-]{40,}$/D', $panelKey) === 1, 'pannello: chiave nello slot di sessione');
// GET dopo redirect: chiave visibile nel riquadro, campo readonly, ID distinto.
$html = tpsSeoTechnical($manager);
apiCheck(str_contains($html, 'Chiave API da copiare ora') && str_contains($html, '>' . $panelKey . '</textarea>')
    && str_contains($html, 'readonly') && str_contains($html, 'ID chiave (non è la chiave)'),
    'pannello: chiave visibile nel riquadro dopo redirect');
// Refresh accidentale entro TTL: la chiave è ancora visibile.
$html = tpsSeoTechnical($manager);
apiCheck(str_contains($html, '>' . $panelKey . '</textarea>'), 'pannello: chiave visibile dopo refresh');
// Scadenza TTL: slot rimosso, chiave non più in pagina.
$_SESSION['seo_analytics_key_once']['expires'] = time() - 1;
$html = tpsSeoTechnical($manager);
apiCheck(!str_contains($html, $panelKey) && !isset($_SESSION['seo_analytics_key_once']), 'pannello: chiave rimossa a TTL scaduto');
$keys = TpsAnalyticsApi::loadKeys($private);
apiCheck(count($keys) === 2 && hash_equals($keys[0]['sha256'], hash('sha256', $panelKey))
    && hash_equals($keys[1]['sha256'], hash('sha256', $key2)), 'pannello: rotazione con precedente valida');
apiCheck((fileperms(TpsAnalyticsApi::keyFile($private)) & 0777) === 0600, 'pannello: file chiave 0600');
apiCheck(!str_contains((string)file_get_contents(TpsAnalyticsApi::keyFile($private)), $panelKey), 'pannello: chiave in chiaro non salvata');
// La chiave non finisce in last-actions.json né in altri file del plugin.
apiCheck(!is_file($pluginData . '/last-actions.json')
    || !str_contains((string)file_get_contents($pluginData . '/last-actions.json'), $panelKey), 'pannello: chiave fuori da last-actions');
$res = $api->handle('GET', ['route' => 'status'], 'Bearer ' . $panelKey, '203.0.113.20', $now);
apiCheck($res['code'] === 200, 'pannello: chiave generata autentica endpoint');
$res = $api->handle('GET', ['route' => 'status'], 'Bearer ' . $key2, '203.0.113.20', $now);
apiCheck($res['code'] === 200, 'pannello: precedente ancora valida');
$res = $api->handle('GET', ['route' => 'status'], 'Bearer ' . $key, '203.0.113.20', $now);
apiCheck($res['code'] === 401, 'pannello: chiave più vecchia fuori rotazione');

// Revoca: senza conferma non succede nulla; con conferma endpoint torna 503.
$msg = tpsSeoTechAction($manager, 'seo_analytics_key_revoke', []);
apiCheck(str_contains($msg, 'non confermata') && TpsAnalyticsApi::loadKeys($private) !== [], 'pannello: revoca senza conferma');
$msg = tpsSeoTechAction($manager, 'seo_analytics_key_revoke', ['confirm' => 'yes']);
apiCheck(str_contains($msg, 'revocate') && TpsAnalyticsApi::loadKeys($private) === [], 'pannello: revoca chiavi');
$res = $api->handle('GET', ['route' => 'status'], 'Bearer ' . $panelKey, '203.0.113.21', $now);
apiCheck($res['code'] === 503 && $res['body']['error']['code'] === 'not_configured', 'pannello: dopo revoca 503');

// Generazione da zero dopo revoca (primo collegamento di Antonio) e chiusura esplicita.
$msg = tpsSeoTechAction($manager, 'seo_analytics_key_generate', []);
$panelKey2 = (string)($_SESSION['seo_analytics_key_once']['key'] ?? '');
apiCheck(preg_match('/^' . preg_quote($P, '/') . '[A-Za-z0-9_-]{40,}$/D', $panelKey2) === 1
    && count(TpsAnalyticsApi::loadKeys($private)) === 1, 'pannello: prima generazione dopo revoca');
$html = tpsSeoTechnical($manager);
apiCheck(str_contains($html, '1 chiave/i attiva/e') && str_contains($html, '>' . $panelKey2 . '</textarea>'),
    'pannello: chiave intera visibile nel riquadro dopo generazione');
$msg = tpsSeoTechAction($manager, 'seo_analytics_key_dismiss', []);
$html = tpsSeoTechnical($manager);
apiCheck(!isset($_SESSION['seo_analytics_key_once']) && !str_contains($html, $panelKey2),
    'pannello: chiusura esplicita rimuove la chiave dalla pagina');

// Recapito header Authorization (cPanel PHP-FPM/CGI lo scarta prima di PHP):
// fallback REDIRECT_HTTP_AUTHORIZATION e header grezzi, priorita' a HTTP_*.
apiCheck(TpsAnalyticsApi::authorizationHeader(['HTTP_AUTHORIZATION' => 'Bearer aaa']) === 'Bearer aaa',
    'header: HTTP_AUTHORIZATION');
apiCheck(TpsAnalyticsApi::authorizationHeader(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer bbb']) === 'Bearer bbb',
    'header: fallback REDIRECT_HTTP_AUTHORIZATION');
apiCheck(TpsAnalyticsApi::authorizationHeader(['HTTP_AUTHORIZATION' => '', 'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer ccc']) === 'Bearer ccc',
    'header: HTTP vuoto, usa REDIRECT');
apiCheck(TpsAnalyticsApi::authorizationHeader([], ['Authorization' => 'Bearer ddd']) === 'Bearer ddd',
    'header: getallheaders Authorization');
apiCheck(TpsAnalyticsApi::authorizationHeader([], ['authorization' => 'Bearer eee']) === 'Bearer eee',
    'header: apache_request_headers minuscolo');
apiCheck(TpsAnalyticsApi::authorizationHeader(['HTTP_AUTHORIZATION' => 'Bearer fff'], ['Authorization' => 'Bearer ggg']) === 'Bearer fff',
    'header: priorita a HTTP_AUTHORIZATION');
apiCheck(TpsAnalyticsApi::authorizationHeader([]) === '' && TpsAnalyticsApi::authorizationHeader([], null) === '',
    'header: assente resta vuoto');
// Il blocco .htaccess di passthrough deve esistere nel repository ed essere
// incluso nell'overlay di pubblicazione workspaces.
$htaccess = (string)file_get_contents(__DIR__ . '/../backend/.htaccess');
apiCheck(str_contains($htaccess, 'SetEnvIfNoCase Authorization') && str_contains($htaccess, 'E=HTTP_AUTHORIZATION')
    && str_contains($htaccess, 'E=REDIRECT_HTTP_AUTHORIZATION'),
    'htaccess: blocco Authorization passthrough presente');
// Il pacchetto di pubblicazione (scripts/release-package.sh, usato da "Pubblica sito vetrina" e dalla prima installazione)
// copia backend/ per intero e i plugin tps/plugins/* in backend/plugins/: deve fallire se mancano endpoint, blocco
// Authorization o riquadro chiave (controllo marker). Il deploy dello staging copia backend/ con rsync (dotfile inclusi).
$publish = (string)file_get_contents(__DIR__ . '/../scripts/release-package.sh');
apiCheck(str_contains($publish, "backend/ release/public/backend/") && str_contains($publish, 'TPS analytics Authorization passthrough')
    && str_contains($publish, '--exclude=/.htaccess') && str_contains($publish, 'release/public/backend/analytics-api.php')
    && str_contains($publish, 'Copia la chiave'), 'pubblicazione: endpoint, .htaccess del backend e riquadro chiave controllati');
apiCheck(str_contains((string)file_get_contents(__DIR__ . '/../.github/workflows/deploy-staging.yml'), "rsync -a --exclude='*.md' backend/ release/public/backend/"), 'staging: backend copiato per intero');
$panels = (string)file_get_contents(__DIR__ . '/../tps/plugins/tps-seo-manager/src/panels.php');
apiCheck(str_contains($panels, 'Chiave API da copiare ora') && str_contains($panels, 'Copia la chiave')
    && !str_contains($panels, 'Copiala ORA'),
    'pannello: campo copia nel riquadro, chiave fuori dal notice generico');
// Grafica campo chiave (segnalazione 20/12/2026: campo piccolo, copia non
// funzionante): textarea a tutta larghezza con a capo, copia con fallback
// execCommand e feedback solo a copia riuscita.
$keyJs = (string)file_get_contents(__DIR__ . '/../tps/plugins/tps-seo-manager/assets/seo-key.js');
$seoCss = (string)file_get_contents(__DIR__ . '/../tps/plugins/tps-seo-manager/assets/seo.css');
apiCheck(str_contains($panels, '<textarea class="seo-key-value" readonly')
    && str_contains($panels, 'plugin_asset=tps-seo-manager/seo-key.js')
    && !str_contains($panels, 'onclick=')
    && str_contains($seoCss, '.seo-key-value') && str_contains($seoCss, 'word-break:break-all')
    && str_contains($keyJs, 'navigator.clipboard.writeText')
    && str_contains($keyJs, "document.execCommand('copy')")
    && str_contains($keyJs, 'Copia non riuscita'),
    'pannello: chiave intera visibile e copia con fallback (asset, CSP-safe)');
apiCheck(TpsAnalyticsApi::authorizationHeader(['REDIRECT_REDIRECT_HTTP_AUTHORIZATION' => 'Bearer <redacted>']) === 'Bearer <redacted>'
    && TpsAnalyticsApi::authorizationHeader(['Authorization' => 'Bearer <redacted>']) === 'Bearer <redacted>',
    'header: varianti REDIRECT doppia e Authorization grezza');

echo "analytics-api: ok\n";
