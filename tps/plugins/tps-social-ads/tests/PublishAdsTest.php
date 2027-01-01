<?php
declare(strict_types=1);
require_once dirname(__DIR__, 4) . '/backend/site-config.php'; // identità del sito (marchio, titolare)
// TPS Social & Ads 0.2 — S1 (post su Facebook e Instagram) e S4 (sponsorizzate Meta) con un Meta finto: nessuna rete.
// Verifica: validazioni, UTM, coda idempotente, ritentativi, programmazione, verifica dei collegamenti, sponsorizzate create in pausa,
// budget modificabile prima della pubblicazione (anche su Meta), solo Italia, approvazione con tetti per ruolo, stop, risultati.
$repo = dirname(__DIR__, 4);
require $repo . '/backend/plugin-runtime.php';
require $repo . '/backend/rbac-core.php';
set_error_handler(static function (int $no, string $msg, string $file, int $line): never { throw new ErrorException($msg, 0, $no, $file, $line); });
function pok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }
function pfails(callable $f, string $why, string $contains = ''): void {
    try { $f(); } catch (Throwable $e) { if ($contains === '' || str_contains($e->getMessage(), $contains)) return; throw new RuntimeException("FAIL: $why (motivo diverso: {$e->getMessage()})"); }
    throw new RuntimeException('FAIL (accettato): ' . $why);
}

// ---------------------------------------------------------------- Meta finto
$calls = []; $fail = [];
$GLOBALS['tps_social_graph_transport'] = static function (string $method, string $url, array $p) use (&$calls, &$fail): array {
    $path = preg_replace('~^https://graph\.facebook\.com/v26\.0/~', '', $url);
    $calls[] = [$method, $path, $p];
    foreach ($fail as $k => $msg) if (str_contains($method . ' ' . $path, $k)) { unset($fail[$k]); return [400, json_encode(['error' => ['message' => $msg . ' ' . $p['access_token'], 'code' => 100]])]; }
    $id = static fn(string $pre) => $pre . random_int(100000, 999999);
    return [200, json_encode(match (true) {
        $method === 'GET' && $path === '1234567890' && ($p['fields'] ?? '') === 'access_token,name' => ['access_token' => 'test_page_token_xyz', 'name' => 'uPakk'],
        $method === 'GET' && $path === '1234567890' => ['name' => 'uPakk'],
        $method === 'GET' && $path === '17841400000000001' => ['username' => 'upakk'],
        $method === 'GET' && $path === 'act_998877665544' => ['name' => 'uPakk Ads', 'account_status' => 1, 'currency' => 'EUR'],
        $method === 'POST' && $path === '1234567890/feed' => ['id' => '1234567890_' . random_int(1000, 9999)],
        $method === 'GET' && str_starts_with($path, '1234567890_') => ['permalink_url' => 'https://www.facebook.com/upakk/posts/1'],
        $method === 'POST' && $path === '17841400000000001/media' => ['id' => $id('c')],
        $method === 'GET' && str_starts_with($path, 'c') => ['status_code' => 'FINISHED'],
        $method === 'POST' && $path === '17841400000000001/media_publish' => ['id' => $id('m')],
        $method === 'GET' && str_starts_with($path, 'm') => ['permalink' => 'https://www.instagram.com/p/abc/'],
        $method === 'POST' && $path === 'act_998877665544/campaigns' => ['id' => '120001'],
        $method === 'POST' && $path === 'act_998877665544/adsets' => ['id' => '120002'],
        $method === 'POST' && $path === 'act_998877665544/adcreatives' => ['id' => '120003'],
        $method === 'POST' && $path === 'act_998877665544/ads' => ['id' => '120004'],
        $method === 'POST' && in_array($path, ['120001', '120002', '120004'], true) => ['success' => true],
        $method === 'GET' && $path === '120001/insights' => ['data' => [['spend' => '3.21', 'impressions' => '1500', 'inline_link_clicks' => '42']]],
        default => ['error' => ['message' => "chiamata inattesa $method $path"]],
    })];
};
$GLOBALS['tps_social_hosts'] = ['www.upakk.com', 'staging.upakk.com'];
$find = static function (string $method, string $path) use (&$calls): array { return array_values(array_filter($calls, fn($c) => $c[0] === $method && $c[1] === $path)); };

$home = sys_get_temp_dir() . '/tps-soc2-' . bin2hex(random_bytes(4));
$priv = "$home/private"; $core = "$home/site/backend/plugins";
mkdir($priv, 0700, true); mkdir($core, 0755, true);
file_put_contents("$priv/app.key", random_bytes(32));
$src = dirname(__DIR__); $dst = "$core/tps-social-ads";
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
    $rel = substr($f->getPathname(), strlen($src) + 1);
    if (str_starts_with($rel, 'tests') || str_ends_with($rel, '.md')) continue;
    $t = "$dst/$rel"; $f->isDir() ? mkdir($t, 0755, true) : (is_dir(dirname($t)) || mkdir(dirname($t), 0755, true)) && copy($f->getPathname(), $t);
}
file_put_contents("$dst/.twc-files.json", json_encode(['files' => TwcRuntime::hashTree($dst)]));
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$rt = fn() => new TwcRuntime($priv, $core, $pdo, '0.2.0', ['login', 'logout']);
$can = static fn(string $role) => static fn(string $p): bool => roleAllows($role, $p);
$admin = ['id' => 2, 'username' => 'antonio', 'role' => 'operational_admin', 'csrf' => 'c', 'can' => $can('operational_admin')];
$mkt = ['id' => 9, 'username' => 'giulia', 'role' => 'marketing', 'csrf' => 'c', 'can' => $can('marketing')];
$ed = ['id' => 11, 'username' => 'eva', 'role' => 'editor', 'csrf' => 'c', 'can' => $can('editor')];

try {
    $r = $rt(); $r->boot(); $r->activate('tps-social-ads');
    $r = $rt(); pok($r->boot() === [], 'caricato (migrazioni 1 e 2)');
    $act = fn(string $name, array $post, array $u) => $r->run('tps-social-ads', $r->opActions[$name]['handler'], $post, [], $u);
    $render = fn(array $q, array $u) => $r->run('tps-social-ads', $r->opSections['social']['render'], $q, $u);
    pok($r->opActions['p_soc_ad_approve']['reauth'] === true && $r->opActions['p_soc_ad_approve']['permissions'] === ['ads.spend.approve'] && $r->opActions['p_soc_post_approve']['permissions'] === ['social.publish'], 'permessi delle azioni');
    pok(!roleAllows('editor', 'social.publish') && !roleAllows('editor', 'ads.draft') && roleAllows('marketing', 'ads.spend.approve'), 'l\'editor prepara ma non pubblica né sponsorizza');

    $tok = 'test_' . str_repeat('Q7w', 10);
    $act('p_soc_connect', ['channel' => 'facebook', 'f_page_id' => '1234567890', 'token' => $tok], $admin);
    $act('p_soc_connect', ['channel' => 'instagram', 'f_ig_user_id' => '17841400000000001', 'token' => $tok], $admin);
    $act('p_soc_connect', ['channel' => 'meta_ads', 'f_ad_account_id' => 'act_998877665544', 'f_dataset_id' => '', 'token' => $tok], $admin);
    pok(str_contains($act('p_soc_verify', ['channel' => 'facebook'], $admin)['notice'], 'Pagina «uPakk»'), 'verifica della Pagina');
    pok(str_contains($act('p_soc_verify', ['channel' => 'meta_ads'], $admin)['notice'], 'attivo, valuta EUR'), 'verifica dell\'account pubblicitario');
    $fail['GET 17841400000000001'] = 'Invalid OAuth access token';
    $res = $act('p_soc_verify', ['channel' => 'instagram'], $admin);
    pok(str_contains($res['notice'], 'Invalid OAuth') && !str_contains($res['notice'], $tok), 'verifica fallita, token mai nel messaggio');
    pok(str_contains($render(['tab' => 'connessioni'], $admin), 'Invalid OAuth'), 'esito della verifica nel pannello');

    // ---------------------------------------------------------------- S1: post
    $base = ['title' => 'Pacco legumi', 'link' => 'https://www.upakk.com/ricette/pasta-e-ceci/', 'image_url' => 'https://www.upakk.com/media/2026/12/ceci.jpg',
        'channels' => ['facebook', 'instagram'], 'msg_facebook' => 'Pasta e ceci calabrese: gli ingredienti arrivano a casa tua.', 'msg_instagram' => 'Pasta e ceci #calabria #cucinaitaliana', 'campaign' => 'Natale Pacco XL'];
    pfails(fn() => $act('p_soc_post_save', ['link' => 'https://altrosito.it/x'] + $base, $ed), 'link fuori dal sito', 'pagina https del sito');
    pfails(fn() => $act('p_soc_post_save', ['image_url' => 'https://www.upakk.com/a.png'] + $base, $ed), 'Instagram senza JPEG', 'JPEG');
    pfails(fn() => $act('p_soc_post_save', ['channels' => []] + $base, $ed), 'nessun canale', 'canale');
    pfails(fn() => $act('p_soc_post_save', ['msg_instagram' => str_repeat('a', 2201)] + $base, $ed), 'testo Instagram troppo lungo', '2200');
    $res = $act('p_soc_post_save', $base, $ed);
    $pid = (int)substr($res['query'], strlen('tab=post&id='));
    pok($pid > 0 && str_contains($res['notice'], 'Bozza'), 'l\'editor crea la bozza');
    pok(!str_contains($render(['tab' => 'post', 'id' => (string)$pid], $ed), 'p_soc_post_approve') && str_contains($render(['tab' => 'post', 'id' => (string)$pid], $mkt), 'p_soc_post_approve'), 'approva solo chi pubblica');
    $calls = [];
    $res = $act('p_soc_post_approve', ['id' => (string)$pid], $mkt);
    pok(str_contains($res['notice'], 'Pubblicati: 2'), 'approvato e pubblicato subito: ' . $res['notice']);
    $feed = $find('POST', '1234567890/feed');
    pok(count($feed) === 1 && $feed[0][2]['access_token'] === 'test_page_token_xyz', 'Facebook: pubblicato col token della Pagina');
    pok(str_contains($feed[0][2]['link'], 'utm_source=facebook') && str_contains($feed[0][2]['link'], 'utm_medium=social') && str_contains($feed[0][2]['link'], 'utm_campaign=natale-pacco-xl'), 'UTM per canale: ' . $feed[0][2]['link']);
    pok(count($find('POST', '17841400000000001/media')) === 1 && count($find('POST', '17841400000000001/media_publish')) === 1, 'Instagram: contenitore e pubblicazione');
    $html = $render(['tab' => 'post', 'id' => (string)$pid], $mkt);
    pok(str_contains($html, 'Pubblicato') && str_contains($html, 'instagram.com/p/abc') && str_contains($html, 'Sponsorizza questo post'), 'stato, link ai post e invito a sponsorizzare');
    $calls = [];
    pfails(fn() => $act('p_soc_post_now', ['id' => (string)$pid], $mkt), 'nessuna ripubblicazione di un post pubblicato', 'approvato');
    pfails(fn() => $act('p_soc_post_save', ['id' => (string)$pid] + $base, $ed), 'un post pubblicato non si modifica', 'già pubblicato');
    pok($calls === [], 'nessun doppio post');

    // coda, ritentativi e programmazione con l'orologio sotto controllo
    $key = (new TwcPluginApi('tps-social-ads', ['capabilities' => ['secrets']], null, "$priv/plugin-data"))->secretKey('social.tokens');
    $clock = time();
    $store = new TpsSocialStore($pdo, fn(string $n) => 'twc_p_tps_social_ads_' . $n, $key, function () use (&$clock): int { return $clock; });
    $e = new TpsSocialEngine($store, new TpsSocialGraph('v26.0', $GLOBALS['tps_social_graph_transport']), ['www.upakk.com']);
    $sid = $e->createPost(['schedule_at' => (new DateTimeImmutable('@' . ($clock + 7200)))->setTimezone(new DateTimeZone('Europe/Rome'))->format('Y-m-d\TH:i'), 'channels' => ['facebook']] + $base, 9);
    $e->approvePost($sid, 9);
    pok($e->runQueue()['done'] === 0 && $e->post($sid)['status'] === 'approved', 'programmato: non parte prima dell\'ora');
    $clock += 7300;
    $fail['POST 1234567890/feed'] = 'Temporary error';
    $q1 = $e->runQueue();
    pok($q1['errors'] === 1 && $e->post($sid)['jobs'][0]['status'] === 'queued' && (int)$e->post($sid)['jobs'][0]['attempts'] === 1, 'errore temporaneo: ritenta più tardi');
    pok($e->runQueue()['done'] === 0, 'attesa prima del nuovo tentativo');
    $clock += 1300;
    pok($e->runQueue()['done'] === 1 && $e->post($sid)['status'] === 'published', 'secondo tentativo riuscito');
    $bad = $e->createPost(['channels' => ['facebook']] + $base, 9);
    $e->approvePost($bad, 9);
    for ($i = 0; $i < TpsSocialEngine::MAX_ATTEMPTS; $i++) { $fail['POST 1234567890/feed'] = 'Permanent error'; $e->runQueue(); $clock += 40000; }
    pok($e->post($bad)['status'] === 'failed' && $e->post($bad)['jobs'][0]['status'] === 'error', 'dopo 5 tentativi: errore');
    pok(TpsSocialEngine::withUtm('https://www.upakk.com/a/?x=1#p', 'instagram', 'c') === 'https://www.upakk.com/a/?x=1&utm_source=instagram&utm_medium=social&utm_campaign=c#p', 'UTM con query e ancora');

    // ---------------------------------------------------------------- S4: sponsorizzate
    $ad = ['name' => 'Pasta e ceci · test Italia', 'daily' => '5', 'days' => '1', 'countries' => ['IT'], 'age_min' => '25', 'age_max' => '65'];
    pfails(fn() => $act('p_soc_ad_save', ['post' => (string)$bad] + $ad, $mkt), 'si sponsorizza solo un post pubblicato su Facebook', 'già pubblicato');
    pfails(fn() => $act('p_soc_ad_save', ['post' => (string)$pid, 'countries' => ['PL']] + $ad, $mkt), 'solo Italia per ora', 'non ammesso');
    pfails(fn() => $act('p_soc_ad_save', ['post' => (string)$pid, 'daily' => '0,50'] + $ad, $mkt), 'budget minimo', 'minimo');
    pfails(fn() => $act('p_soc_ad_save', ['post' => (string)$pid, 'days' => '0'] + $ad, $mkt), 'durata minima', 'durata');
    pok(str_contains($render(['tab' => 'sponsorizzate', 'post' => (string)$pid], $mkt), 'value="IT"') && !str_contains($render(['tab' => 'sponsorizzate', 'post' => (string)$pid], $mkt), 'value="PL"'), 'nel modulo solo i paesi ammessi');
    $res = $act('p_soc_ad_save', ['post' => (string)$pid] + $ad, $mkt);
    $aid = (int)substr($res['query'], strlen('tab=sponsorizzate&id='));
    $act('p_soc_ad_save', ['id' => (string)$aid, 'post' => (string)$pid, 'daily' => '6,00'] + $ad, $mkt);
    pok((int)$e->ad($aid)['daily_cents'] === 600 && $e->ad($aid)['status'] === 'draft', 'budget modificato in bozza');
    $calls = [];
    $act('p_soc_ad_push', ['id' => (string)$aid], $mkt);
    $adset = $find('POST', 'act_998877665544/adsets')[0][2];
    $camp = $find('POST', 'act_998877665544/campaigns')[0][2];
    pok($camp['status'] === 'PAUSED' && $adset['status'] === 'PAUSED' && $find('POST', 'act_998877665544/ads')[0][2]['status'] === 'PAUSED', 'tutto creato in PAUSA');
    pok((int)$adset['daily_budget'] === 600 && json_decode($adset['targeting'], true)['geo_locations']['countries'] === ['IT'] && json_decode($adset['targeting'], true)['age_min'] === 25, 'budget, Italia ed età su Meta');
    pok($adset['dsa_beneficiary'] === 'uPakk – Aloisio sas' && $adset['dsa_payor'] !== '', 'beneficiario e pagante (DSA)');
    pok(str_starts_with($find('POST', 'act_998877665544/adcreatives')[0][2]['object_story_id'], '1234567890_'), 'l\'inserzione riusa il post della Pagina');
    pok($e->ad($aid)['status'] === 'paused', 'pronta su Meta, in pausa');
    $calls = [];
    $act('p_soc_ad_save', ['id' => (string)$aid, 'post' => (string)$pid, 'daily' => '5', 'days' => '2'] + $ad, $mkt);
    $upd = $find('POST', '120002');
    pok(count($upd) === 1 && (int)$upd[0][2]['daily_budget'] === 500 && $e->ad($aid)['days'] === 2, 'budget modificato anche su Meta prima di pubblicare');
    pok(str_contains($render(['tab' => 'sponsorizzate', 'id' => (string)$aid], $mkt), 'Approvi una spesa fino a <strong>10,00 €</strong>'), 'riepilogo della spesa prima dell\'approvazione');
    pfails(fn() => $act('p_soc_ad_approve', ['id' => (string)$aid], $ed), 'l\'editor non approva', 'non può approvare');
    $calls = [];
    $res = $act('p_soc_ad_approve', ['id' => (string)$aid], $mkt);
    pok(str_contains($res['notice'], '10,00 €') && count(array_filter($calls, fn($c) => ($c[2]['status'] ?? '') === 'ACTIVE')) === 3, 'approvata e avviata');
    $clock = time(); // l'approvazione via pannello usa l'orologio reale: riallinea quello finto (fine mese)
    pok($e->monthApprovedCents() === 1000 && $e->ad($aid)['status'] === 'active', 'spesa del mese contata');
    pfails(fn() => $act('p_soc_ad_save', ['id' => (string)$aid, 'post' => (string)$pid] + $ad, $mkt), 'attiva: non si modifica', 'fermala');
    $act('p_soc_ad_refresh', ['id' => (string)$aid], $mkt);
    pok((int)$e->ad($aid)['spend_cents'] === 321 && (int)$e->ad($aid)['clicks'] === 42, 'risultati da Meta');
    $calls = [];
    $act('p_soc_ad_stop', ['id' => (string)$aid], $mkt);
    pok($e->ad($aid)['status'] === 'stopped' && count(array_filter($calls, fn($c) => ($c[2]['status'] ?? '') === 'PAUSED')) === 3, 'fermata su Meta');
    $act('p_soc_ad_approve', ['id' => (string)$aid], $mkt);
    pok($e->monthApprovedCents() === 1000, 'riavvio con lo stesso budget: spesa non contata due volte');
    $act('p_soc_ad_stop', ['id' => (string)$aid], $mkt);
    $act('p_soc_ad_save', ['id' => (string)$aid, 'post' => (string)$pid, 'daily' => '30', 'days' => '2'] + $ad, $mkt);
    pfails(fn() => $act('p_soc_ad_approve', ['id' => (string)$aid], $mkt), 'Marketing oltre il tetto per campagna (60 € > 50 €)', 'Amministratore operativo');
    pok($act('p_soc_ad_approve', ['id' => (string)$aid], $admin)['notice'] !== '' && $e->monthApprovedCents() === 6000, 'l\'Amministratore operativo approva oltre il tetto (conta l\'aumento)');
    pok(str_contains($render(['tab' => 'sponsorizzate'], $mkt), '60,00 €') && str_contains($render(['tab' => 'spesa'], $admin), 'Digital Services Act'), 'elenco e regole');
    pfails(fn() => $act('p_soc_rules', ['countries' => 'IT,XYZ', 'dsa_beneficiary' => 'a', 'dsa_payor' => 'b'], $admin), 'paese non valido', 'paese');
    $act('p_soc_rules', ['countries' => 'it, pl', 'dsa_beneficiary' => 'uPakk', 'dsa_payor' => 'Aloisio sas'], $admin);
    pok($e->allowedCountries() === ['IT', 'PL'] && $e->dsa() === ['beneficiary' => 'uPakk', 'payor' => 'Aloisio sas'], 'paesi e DSA modificabili');
    pok(!str_contains(json_encode($pdo->query('SELECT * FROM twc_p_tps_social_ads_audit')->fetchAll()), 'Q7wQ7w'), 'nessun token nel registro');
    echo "TPS Social & Ads 0.2 (S1 post Facebook/Instagram, S4 sponsorizzate Meta) — OK\n";
} finally {
    exec('rm -rf ' . escapeshellarg($home));
}
