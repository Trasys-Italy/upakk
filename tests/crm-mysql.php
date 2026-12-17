<?php
declare(strict_types=1);
require_once __DIR__ . '/../backend/site-config.php'; // identità del sito (titolare e pagante degli annunci)
// TPS CRM e TPS Social & Ads su MySQL (CI: servizio mysql:8.4): migrazioni ripetibili, indici unici, lead idempotenti,
// ON DUPLICATE KEY delle impostazioni e dei collegamenti, ordinamenti dei compiti, anonimizzazione con CASE.
$p = dirname(__DIR__) . '/tps/plugins';
require "$p/tps-crm/src/Crm.php";
require "$p/tps-social-ads/src/Channels.php";
require "$p/tps-social-ads/src/Store.php";
require "$p/tps-social-ads/src/Graph.php";
require "$p/tps-social-ads/src/Engine.php";
set_error_handler(static function (int $no, string $msg, string $file, int $line): never { throw new ErrorException($msg, 0, $no, $file, $line); });
function ok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }

$pdo = new PDO('mysql:host=127.0.0.1;dbname=twc_ci;charset=utf8mb4', 'twc_ci', 'ci-only-password', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$ct = static fn(string $n): string => 'twc_p_tps_crm_' . $n;
$st = static fn(string $n): string => 'twc_p_tps_social_ads_' . $n;
foreach (['contacts', 'consents', 'leads', 'activities', 'tasks', 'access_log', 'settings', 'companies', 'appointments', 'tags', 'outbox'] as $n) $pdo->exec('DROP TABLE IF EXISTS ' . $ct($n));
foreach (['connections', 'settings', 'audit', 'posts', 'jobs', 'ads'] as $n) $pdo->exec('DROP TABLE IF EXISTS ' . $st($n));
TpsCrm::migrate1($pdo, $ct); TpsCrm::migrate1($pdo, $ct); // ripetibile
TpsCrm::migrate2($pdo, $ct); TpsCrm::migrate2($pdo, $ct);
TpsCrm::migrate3($pdo, $ct); TpsCrm::migrate3($pdo, $ct);
TpsCrm::migrate4($pdo, $ct); TpsCrm::migrate4($pdo, $ct);
TpsSocialStore::migrate1($pdo, $st); TpsSocialStore::migrate1($pdo, $st);
TpsSocialEngine::migrate2($pdo, $st); TpsSocialEngine::migrate2($pdo, $st);

$crm = new TpsCrm($pdo, $ct, random_bytes(32));
$a = $crm->upsertLead(['source' => 'meta_lead_ads', 'external_id' => 'lg-1', 'email' => 'Ewa@Example.pl', 'name' => 'Ewa', 'consents' => ['marketing' => true]]);
ok($crm->upsertLead(['source' => 'meta_lead_ads', 'external_id' => 'lg-1', 'email' => 'ewa@example.pl'])['lead'] === $a['lead'], 'idempotenza (source, external_id)');
$dupBlocked = false;
try { $pdo->exec("INSERT INTO twc_p_tps_crm_leads (uuid, contact_id, source, external_id, created_at, updated_at, last_activity_at) VALUES ('x', 1, 'meta_lead_ads', 'lg-1', NOW(), NOW(), NOW())"); } catch (PDOException) { $dupBlocked = true; }
ok($dupBlocked, 'indice unico su (source, external_id)');
$b = $crm->upsertLead(['source' => 'site_form', 'email' => 'ewa@example.pl', 'note' => 'Pacco grande']);
ok($b['lead'] === $a['lead'] && $b['created'] === false, 'stesso contatto, lead aperto riusato');
$id = (int)$crm->leadIdByUuid($a['lead']);
$crm->addTask($id, 'Senza scadenza', null, 1, 1);
$crm->addTask($id, 'Con scadenza', '2026-12-20', 1, 1);
ok($crm->openTasks()[0]['title'] === 'Con scadenza' && count($crm->tasksOf($id)) === 2, 'ordinamento dei compiti (scadenze prima)');
$crm->setSetting('retention_days', '90'); $crm->setSetting('retention_days', '120');
ok($crm->retentionDays() === 120, 'impostazioni ON DUPLICATE KEY');
ok($crm->hasConsent('ewa@example.pl', 'marketing') && count($crm->leads(['stage' => 'open'])) === 1 && $crm->stats()['open'] === 1, 'letture');
$crm->anonymizeContact($crm->contactIdOfLead($id), 1, 'richiesta');
$l = $crm->lead($id);
ok($l['stage'] === 'lost' && $l['lost_reason'] === 'anonimizzato' && $l['contact']['email'] === '' && !$crm->hasConsent('ewa@example.pl', 'marketing'), 'anonimizzazione (ordine delle assegnazioni in MySQL): ' . $l['stage'] . '/' . $l['lost_reason']);
ok($crm->anonymizeStale() === 0, 'conservazione: nulla da fare');
// 0.2: aziende, referenti, appuntamenti, impostazioni (colonne aggiunte con ALTER TABLE su MySQL)
$x = $crm->upsertLead(['source' => 'cold_call', 'name' => 'Giuseppe Russo', 'job_title' => 'Titolare', 'company' => ['name' => 'Trattoria Da Peppe srl', 'vat' => 'IT01234567890', 'city' => 'Cirò Marina'], 'appointment' => ['at' => '2030-12-15T10:30', 'mode' => 'customer']]);
$y = $crm->upsertLead(['source' => 'event', 'name' => 'giuseppe  russo', 'company' => ['name' => 'TRATTORIA DA PEPPE SRL', 'vat' => 'IT01234567890']]);
ok($x['created'] && !$y['created'] && $y['lead'] === $x['lead'] && count($crm->company((int)$crm->lead($x['lead_id'])['company_id'])['contacts']) === 1, 'azienda e referente deduplicati su MySQL');
ok($crm->lead($x['lead_id'])['stage'] === 'appointment' && count($crm->appointments()) === 1 && $crm->leads(['q' => 'peppe'])[0]['next_appointment'] === '2030-12-15 09:30:00', 'appuntamento e fase su MySQL');
$crm->saveConfig(array_map(fn($k, $v) => ['key' => $k, 'label' => $v, 'active' => true], array_keys(TpsCrm::STAGES), TpsCrm::STAGES), [['label' => 'LinkedIn', 'active' => true]], ['Ristorazione'], null);
ok(isset($crm->sources()['x_linkedin']) && count($crm->companies('peppe')) === 1, 'impostazioni e ricerca aziende su MySQL');

$s = new TpsSocialStore($pdo, $st, random_bytes(32));
$s->connect('facebook', ['page_id' => '1234567'], 'test_' . str_repeat('x', 30), 1);
$s->connect('facebook', ['page_id' => '7654321'], 'test_' . str_repeat('y', 30), 1);
ok($s->channels()['facebook']['fields']['page_id'] === '7654321' && $s->token('facebook') === 'test_' . str_repeat('y', 30), 'collegamento aggiornato (ON DUPLICATE KEY)');
$s->setPolicy(20000, 5000, 300, 1); $s->setPolicy(30000, 5000, 0, 1);
ok($s->policy()['marketing_month_cents'] === 30000 && count($s->auditLog()) === 4, 'regole di spesa e registro');
// S1 e S4 su MySQL, con Meta finto
$fake = static function (string $m, string $u, array $p): array {
    $path = preg_replace('~^https://graph\.facebook\.com/v26\.0/~', '', $u);
    return [200, json_encode(match (true) {
        str_ends_with($path, '/feed') => ['id' => '7654321_1'], $m === 'GET' && $path === '7654321' => ['access_token' => 'test_page_tok'],
        str_ends_with($path, '/campaigns') => ['id' => '91'], str_ends_with($path, '/adsets') => ['id' => '92'], str_ends_with($path, '/adcreatives') => ['id' => '93'], str_ends_with($path, '/ads') => ['id' => '94'],
        default => ['success' => true, 'permalink_url' => 'https://facebook.com/x'],
    })];
};
// CRM 0.3 su MySQL: valore, etichette (indice unico), previsione con GROUP BY, lead fermi, import ed export CSV
$v = $crm->upsertLead(['source' => 'cold_call', 'name' => 'Bar Sud', 'phone' => '+39 0962 000111', 'value' => '1.200,00', 'expected_close' => '2027-03-01', 'tags' => ['Bar', 'bar', 'fiera']]);
ok($crm->lead($v['lead_id'])['value_cents'] === 120000 && $crm->lead($v['lead_id'])['expected_close'] === '2027-03-01' && $crm->tagsOf($v['lead_id']) === ['bar', 'fiera'], 'valore ed etichette su MySQL');
$tagDup = false;
try { $pdo->exec('INSERT INTO twc_p_tps_crm_tags (lead_id, tag) VALUES (' . (int)$v['lead_id'] . ", 'bar')"); } catch (PDOException) { $tagDup = true; }
ok($tagDup, 'indice unico (lead, etichetta)');
ok($crm->forecast()['weighted'] >= 12000 && count($crm->leads(['tag' => 'fiera'])) === 1, 'previsione ed etichette filtrate su MySQL');
$pdo->exec("UPDATE twc_p_tps_crm_leads SET stage_changed_at = '2026-01-01 00:00:00' WHERE id = " . (int)$v['lead_id']);
ok($crm->notifyStale() >= 1 && $crm->notifyStale() === 0, 'lead fermi su MySQL');
$imp = $crm->importCsv("azienda;nome;email;valore\nHotel Sila;Ugo;ugo@sila.example;300\n", 'import', ['kr'], null, 1);
ok($imp['created'] === 1 && str_contains($crm->exportCsv(['tag' => 'kr'], 1, 'prova MySQL'), '"Hotel Sila"'), 'import ed export CSV su MySQL');
// CRM 0.4 su MySQL: coda delle notifiche
$crm->saveNotifyConfig('vendite@example.com', ['lead' => true, 'stage' => true], 'https://staging.example.com/backend/', 1);
$nl = $crm->upsertLead(['source' => 'site_form', 'name' => 'Nora', 'email' => 'nora@example.com']);
$crm->setStage($nl['lead_id'], 'contacted', 1);
$mails = [];
ok($crm->flushNotifications(function ($to, $s, $t) use (&$mails) { $mails[] = $s; }) === ['sent' => 2, 'failed' => 0] && $crm->notifyStatus()['sent_7d'] === 2, 'notifiche su MySQL: ' . json_encode($mails));

$s->connect('meta_ads', ['ad_account_id' => 'act_1234567', 'dataset_id' => ''], 'test_' . str_repeat('z', 30), 1);
$e = new TpsSocialEngine($s, new TpsSocialGraph('v26.0', $fake), ['www.upakk.com']);
$pid = $e->createPost(['title' => 'Prova', 'link' => 'https://www.upakk.com/', 'channels' => ['facebook'], 'msg_facebook' => 'Ciao'], 1);
$e->approvePost($pid, 1);
ok($e->runQueue()['done'] === 1 && $e->post($pid)['status'] === 'published' && $e->runQueue()['done'] === 0, 'coda dei post su MySQL');
$aid = $e->createAd($pid, ['name' => 'Prova', 'daily' => '5', 'days' => '1', 'countries' => ['IT']], 1);
$e->pushAd($aid, 1);
$e->updateAd($aid, ['name' => 'Prova', 'daily' => '7', 'days' => '1', 'countries' => ['IT']], 1);
$e->approveAd($aid, 'marketing', true, 1);
ok($e->ad($aid)['status'] === 'active' && $e->monthApprovedCents() === 700 && count($e->ads()) === 1, 'sponsorizzata su MySQL');
foreach (['contacts', 'consents', 'leads', 'activities', 'tasks', 'access_log', 'settings', 'companies', 'appointments', 'tags', 'outbox'] as $n) $pdo->exec('DROP TABLE IF EXISTS ' . $ct($n));
foreach (['connections', 'settings', 'audit', 'posts', 'jobs', 'ads'] as $n) $pdo->exec('DROP TABLE IF EXISTS ' . $st($n));
echo "TPS CRM e TPS Social & Ads su MySQL — OK\n";
