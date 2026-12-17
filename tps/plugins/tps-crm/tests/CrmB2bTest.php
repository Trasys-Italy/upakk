<?php
declare(strict_types=1);
// TPS CRM 0.2 — aziende e referenti, fonti (web, social, cold call, agenti…), agente assegnato e appuntamenti,
// impostazioni di inserimento (fasi, fonti, settori), anagrafica unica dello staff dal Core (Runtime 1.4, ruolo Agente).
$repo = dirname(__DIR__, 4);
require $repo . '/backend/plugin-runtime.php';
require $repo . '/backend/rbac-core.php';
set_error_handler(static function (int $no, string $msg, string $file, int $line): never { throw new ErrorException($msg, 0, $no, $file, $line); });
function bok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }
function bfails(callable $f, string $why, string $contains = ''): void {
    try { $f(); } catch (Throwable $e) { if ($contains === '' || str_contains($e->getMessage(), $contains)) return; throw new RuntimeException("FAIL: $why (motivo diverso: {$e->getMessage()})"); }
    throw new RuntimeException('FAIL (accettato): ' . $why);
}

$home = sys_get_temp_dir() . '/tps-crm-b2b-' . bin2hex(random_bytes(4));
$priv = "$home/private"; $core = "$home/site/backend/plugins";
mkdir($priv, 0700, true); mkdir($core, 0755, true);
file_put_contents("$priv/app.key", random_bytes(32));
$src = dirname(__DIR__); $dst = "$core/tps-crm";
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
    $rel = substr($f->getPathname(), strlen($src) + 1);
    if (str_starts_with($rel, 'tests') || str_ends_with($rel, '.md')) continue;
    $t = "$dst/$rel"; $f->isDir() ? mkdir($t, 0755, true) : (is_dir(dirname($t)) || mkdir(dirname($t), 0755, true)) && copy($f->getPathname(), $t);
}
file_put_contents("$dst/.twc-files.json", json_encode(['files' => TwcRuntime::hashTree($dst)]));
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE twc_pending_accounts (id INTEGER PRIMARY KEY, username TEXT NOT NULL, email TEXT NOT NULL, role_id TEXT NOT NULL, created_at TEXT NOT NULL)');
$pdo->exec('CREATE TABLE twc_staff_state (account_id INTEGER PRIMARY KEY, status TEXT NOT NULL)');
foreach ([[2, 'antonio', 'operational_admin'], [9, 'giulia', 'marketing'], [21, 'marco', 'salesperson'], [31, 'rocco', 'sales_agent'], [32, 'nino', 'sales_agent'], [33, 'pina', 'sales_agent'], [40, 'eva', 'editor']] as [$i, $u, $r])
    $pdo->exec("INSERT INTO twc_pending_accounts VALUES ($i, '$u', '$u@example.it', '$r', '2026-12-01 00:00:00')");
$pdo->exec("INSERT INTO twc_staff_state VALUES (32, 'suspended')");
$rt = fn() => new TwcRuntime($priv, $core, $pdo, '0.2.0', ['login', 'logout']);
$can = static fn(string $role) => static fn(string $p): bool => roleAllows($role, $p);
$u = static fn(int $id, string $name, string $role) => ['id' => $id, 'username' => $name, 'role' => $role, 'csrf' => 'c', 'can' => $can($role)];
$admin = $u(2, 'antonio', 'operational_admin'); $mkt = $u(9, 'giulia', 'marketing'); $rocco = $u(31, 'rocco', 'sales_agent'); $pina = $u(33, 'pina', 'sales_agent');

try {
    // ruolo Agente e anagrafica unica del Core
    bok(isset(roleCatalog()['sales_agent']) && roleCatalog()['sales_agent'][0] === 'Agente' && roleAllows('sales_agent', 'crm.leads') && !roleAllows('sales_agent', 'crm.view') && !roleAllows('sales_agent', 'crm.export'), 'ruolo Agente nel Core');
    bok(operationalSectionAllowed('sales_agent', 'crm') && !operationalSectionAllowed('sales_agent', 'social'), 'l\'Agente apre solo il CRM');
    $api = new TwcPluginApi('demo', ['capabilities' => ['staff.read']], $pdo, "$priv/plugin-data");
    $all = array_column($api->staff(), 'username');
    bok(in_array('rocco', $all, true) && !in_array('nino', $all, true), 'staff attivo dal Core (sospesi esclusi)');
    bok(array_column($api->staff(['crm.leads']), 'username') === ['marco', 'pina', 'rocco'], 'filtro per permesso: ' . json_encode(array_column($api->staff(['crm.leads']), 'username')));
    bok(!str_contains(json_encode($api->staff()), '@example.it'), 'nessuna email dello staff ai plugin');
    bfails(fn() => (new TwcPluginApi('demo', ['capabilities' => []], $pdo, "$priv/plugin-data"))->staff(), 'capacità staff.read obbligatoria', 'capacità');

    $r = $rt(); $r->boot(); $r->activate('tps-crm');
    $r = $rt(); bok($r->boot() === [], 'CRM 0.2 caricato (migrazioni 1 e 2)');
    $act = fn(string $name, array $post, array $usr) => $r->run('tps-crm', $r->opActions[$name]['handler'], $post, [], $usr);
    $render = fn(array $q, array $usr) => $r->run('tps-crm', $r->opSections['crm']['render'], $q, $usr);
    $crm = null;

    // nuovo lead di un'azienda da cold call, con agente e appuntamento
    $html = $render(['tab' => 'nuovo'], $admin);
    bok(str_contains($html, 'value="cold_call" selected') && str_contains($html, 'rocco · Agente') && !str_contains($html, 'nino ·') && !str_contains($html, 'value="meta_lead_ads"'), 'modulo: fonti a mano, agenti dal Core');
    $post = ['kind' => 'company', 'co_name' => 'Trattoria Da Peppe srl', 'co_vat' => 'IT01234567890', 'co_sector' => 'Ristorazione', 'co_city' => 'Cirò Marina', 'co_province' => 'KR', 'co_phone' => '0962 31000',
        'r1_name' => 'Giuseppe Russo', 'r1_job' => 'Titolare', 'r1_phone' => '+39 333 1112223', 'r2_name' => 'Anna Russo', 'r2_job' => 'Acquisti', 'r2_email' => 'acquisti@dapeppe.it',
        'source' => 'cold_call', 'source_detail' => 'Lista ristoranti KR', 'stage' => 'new', 'agent' => '31', 'ap_at' => '2030-12-15T10:30', 'ap_mode' => 'customer', 'ap_place' => 'In trattoria', 'note' => 'Interessato ai pacchi per la cucina', 'assign_me' => '1'];
    $res = $act('p_crm_new', $post, $admin);
    $lid = (int)substr($res['query'], strlen('tab=lead&id='));
    $crm = new TpsCrm($pdo, fn(string $n) => 'twc_p_tps_crm_' . $n, (new TwcPluginApi('tps-crm', ['capabilities' => ['secrets']], null, "$priv/plugin-data"))->secretKey('crm.pii'));
    $l = $crm->lead($lid);
    bok($l['company']['name'] === 'Trattoria Da Peppe srl' && $l['company']['vat'] === 'IT01234567890' && count($l['company']['contacts']) === 2, 'azienda con 2 referenti');
    bok($l['contact']['name'] === 'Giuseppe Russo' && $l['contact']['job_title'] === 'Titolare' && $l['company']['contacts'][0]['is_primary'], 'referente principale');
    bok((int)$l['agent_id'] === 31 && (int)$l['owner_id'] === 2 && $l['source'] === 'cold_call' && $l['source_detail'] === 'Lista ristoranti KR', 'fonte, agente e responsabile');
    bok($l['stage'] === 'appointment' && count($l['appointments']) === 1 && $l['appointments'][0]['at'] === '2030-12-15 09:30:00', 'agente assegnato → appuntamento fissato (fase avanzata da sola)');
    $kinds = array_column($crm->timeline($lid), 'kind');
    bok(in_array('appointment', $kinds, true) && in_array('stage', $kinds, true), 'cronologia con appuntamento e fasi');
    $list = $render(['tab' => 'lead'], $admin);
    bok(str_contains($list, 'Trattoria Da Peppe srl') && str_contains($list, 'Cold call') && str_contains($list, 'rocco') && str_contains($list, '15/12/2030 10:30'), 'elenco: azienda, fonte, agente, appuntamento');
    bok(str_contains($render(['tab' => 'lead', 'q' => 'peppe'], $admin), 'Trattoria') && str_contains($render(['tab' => 'lead', 'q' => 'IT01234567890'], $admin), 'Trattoria'), 'ricerca per nome e partita IVA');

    // stessa azienda da un'altra fonte: nessun doppione
    $res2 = $act('p_crm_new', ['kind' => 'company', 'co_name' => 'TRATTORIA da Peppe SRL', 'co_vat' => 'IT 01234567890', 'r1_name' => 'Giuseppe Russo', 'source' => 'event', 'source_detail' => 'Fiera di Crotone'], $mkt);
    bok($res2['query'] === $res['query'] && str_contains($res2['notice'], 'esistevano già'), 'azienda già presente (P.IVA): richiesta aggiunta al lead aperto');
    bok(count($crm->companies()) === 1, 'una sola azienda');

    // agenti: vedono solo i propri lead e appuntamenti
    bok(str_contains($render(['tab' => 'lead'], $rocco), 'Trattoria') && str_contains($render(['tab' => 'appuntamenti'], $rocco), 'Trattoria'), 'l\'agente vede il suo lead e il suo appuntamento');
    bok(!str_contains($render(['tab' => 'lead'], $pina), 'Trattoria') && !str_contains($render(['tab' => 'appuntamenti'], $pina), 'Trattoria') && str_contains($render(['tab' => 'lead', 'id' => (string)$lid], $pina), 'non è assegnato a te'), 'un altro agente no');
    bok(str_contains($render(['tab' => 'aziende'], $rocco), 'riservato'), 'elenco aziende riservato');
    $act('p_crm_note', ['lead' => (string)$lid, 'kind' => 'call', 'text' => 'Chiamato, conferma l\'appuntamento'], $rocco);
    $apId = (int)$crm->lead($lid)['appointments'][0]['id'];
    $act('p_crm_appointment_outcome', ['appointment' => (string)$apId, 'outcome' => 'done'], $rocco);
    bok($crm->lead($lid)['appointments'][0]['outcome'] === 'done', 'l\'agente registra l\'esito');
    bfails(fn() => $act('p_crm_appointment_outcome', ['appointment' => (string)$apId, 'outcome' => 'done'], $pina), 'altro agente: no', 'non assegnato');
    bfails(fn() => $act('p_crm_agent', ['lead' => (string)$lid, 'agent' => '32'], $admin), 'agente sospeso nel Core: non assegnabile', 'anagrafica del Core');
    bfails(fn() => $act('p_crm_agent', ['lead' => (string)$lid, 'agent' => '999'], $admin), 'utente inesistente', 'anagrafica del Core');
    $act('p_crm_agent', ['lead' => (string)$lid, 'agent' => '33'], $admin);
    bok(str_contains($render(['tab' => 'lead'], $pina), 'Trattoria') && !str_contains($render(['tab' => 'lead'], $rocco), 'Trattoria'), 'riassegnato a un altro agente');
    $act('p_crm_stage', ['lead' => (string)$lid, 'stage' => 'proposal'], $pina);
    bok($crm->lead($lid)['stage'] === 'proposal', 'offerta inviata');

    // aziende e referenti
    $cid = (int)$crm->lead($lid)['company_id'];
    $html = $render(['tab' => 'aziende', 'id' => (string)$cid], $admin);
    bok(str_contains($html, 'Anna Russo') && str_contains($html, 'Acquisti') && str_contains($html, 'acquisti@dapeppe.it'), 'scheda azienda con referenti');
    $act('p_crm_referent', ['company' => (string)$cid, 'name' => 'Luca Russo', 'job_title' => 'Cuoco', 'phone' => '+39 320 0000001', 'is_primary' => '1'], $admin);
    $co = $crm->company($cid);
    bok(count($co['contacts']) === 3 && $co['contacts'][0]['name'] === 'Luca Russo' && count(array_filter($co['contacts'], fn($c) => $c['is_primary'])) === 1, 'nuovo referente principale (uno solo)');
    $act('p_crm_company_save', ['company' => (string)$cid, 'co_name' => 'Trattoria Da Peppe srl', 'co_vat' => 'IT01234567890', 'co_sector' => 'Ristorazione', 'co_city' => 'Cirò Marina', 'co_province' => 'KR', 'co_email' => 'info@dapeppe.it', 'co_country' => 'IT', 'co_notes' => 'Cliente storico del negozio'], $admin);
    bok($crm->company($cid)['email'] === 'info@dapeppe.it' && $crm->company($cid)['notes'] === 'Cliente storico del negozio', 'dati dell\'azienda modificati');
    bok(!str_contains(json_encode($pdo->query('SELECT notes_enc FROM twc_p_tps_crm_companies')->fetchAll()), 'storico'), 'note dell\'azienda cifrate');
    bfails(fn() => $act('p_crm_company_save', ['company' => (string)$cid, 'co_name' => 'X', 'co_vat' => '12'], $admin), 'partita IVA non valida', 'partita IVA');
    bfails(fn() => $act('p_crm_new', ['kind' => 'company', 'co_name' => '', 'r1_name' => 'Senza azienda', 'source' => 'cold_call'], $admin), 'azienda senza ragione sociale', 'ragione sociale');

    // persona da Facebook (inserita a mano) e da sito
    $res3 = $act('p_crm_new', ['kind' => 'person', 'r1_name' => 'Maria Bianchi', 'r1_email' => 'maria@example.com', 'source' => 'facebook', 'source_detail' => 'Commento al post sul pacco XL'], $mkt);
    bok($crm->lead((int)substr($res3['query'], 12))['company'] === null && $crm->lead((int)substr($res3['query'], 12))['stage'] === 'new', 'lead di un privato');

    // impostazioni di inserimento
    $html = $render(['tab' => 'impostazioni'], $admin);
    bok(str_contains($html, 'Fasi di lavorazione') && str_contains($html, 'Fonti di acquisizione') && str_contains($html, 'Operatori e agenti') && str_contains($html, 'rocco · Agente'), 'pagina impostazioni con staff dal Core');
    bok(!str_contains($render(['tab' => 'impostazioni'], $rocco), 'Fasi di lavorazione'), 'impostazioni solo per chi gestisce il CRM');
    $st = $crm->stages(false); $so = $crm->sources(false);
    $post = ['sectors' => "Ristorazione\nHotel\nGastronomia"];
    $i = 0;
    foreach ($st as $k => $v) { $post['st_key'][$i] = $k; $post['st_label'][$i] = $k === 'proposal' ? 'Preventivo inviato' : $v; if ($k !== 'qualified') $post['st_active'][$i] = '1'; $i++; }
    $post['st_label'][$i] = 'Sopralluogo'; $post['st_active'][$i] = '1';
    $i = 0;
    foreach ($so as $k => $v) { $post['so_key'][$i] = $k; $post['so_label'][$i] = $v; if ($k !== 'facebook') $post['so_active'][$i] = '1'; $i++; }
    $post['so_label'][$i] = 'LinkedIn'; $post['so_active'][$i] = '1';
    $act('p_crm_config', $post, $admin);
    $stages = $crm->stages();
    bok($stages['proposal'] === 'Preventivo inviato' && !isset($stages['qualified']) && isset($stages['x_sopralluogo']) && array_key_last($stages) === 'lost', 'fasi rinominate, spente, aggiunte; Cliente e Perso in fondo: ' . json_encode($stages));
    bok(isset($crm->stages(false)['qualified']), 'fase spenta conservata per i lead vecchi');
    bok(isset($crm->sources()['x_linkedin']) && !isset($crm->sources()['facebook']) && isset($crm->sources(false)['facebook']), 'fonti aggiunte e spente');
    bok(!isset($crm->manualSources()['meta_lead_ads']) && isset($crm->manualSources()['x_linkedin']), 'fonti di sistema non selezionabili a mano');
    bok($crm->sectors() === ['Ristorazione', 'Hotel', 'Gastronomia'], 'settori');
    $bad = $post; unset($bad['st_key'][0], $bad['st_label'][0]);
    bfails(fn() => $act('p_crm_config', $bad, $admin), 'fase obbligatoria rimossa', 'obbligatoria');
    $act('p_crm_stage', ['lead' => (string)$lid, 'stage' => 'x_sopralluogo'], $admin);
    bok($crm->lead($lid)['stage'] === 'x_sopralluogo' && str_contains($render(['tab' => 'lead', 'id' => (string)$lid], $admin), 'Sopralluogo'), 'fase personalizzata usata');
    bfails(fn() => $act('p_crm_new', ['kind' => 'person', 'r1_name' => 'X', 'r1_email' => 'x@example.com', 'source' => 'facebook'], $mkt), 'fonte spenta non selezionabile', 'fonte non valida');

    // servizio per gli altri plugin: lead di un'azienda dai social
    $up = $r->resolve('crm.lead.upsert');
    $x = $up(['source' => 'meta_lead_ads', 'external_id' => 'lg-77', 'name' => 'Paolo Verdi', 'email' => 'paolo@hotelmare.it', 'company' => ['name' => 'Hotel Mare', 'city' => 'Crotone'], 'job_title' => 'Direttore']);
    bok($x['created'] && $crm->lead($x['lead_id'])['company']['name'] === 'Hotel Mare', 'il servizio crm.lead.upsert accetta l\'azienda');
    $s = ($r->resolve('crm.stats'))();
    bok($s['open'] >= 2 && isset($s['stages']['x_sopralluogo']), 'statistiche con fasi personalizzate');
    echo "TPS CRM 0.2: aziende, referenti, fonti, agenti dal Core, appuntamenti e impostazioni — OK\n";
} finally {
    exec('rm -rf ' . escapeshellarg($home));
}
