<?php
declare(strict_types=1);
/** Test bozze da approvare: deposito API autenticato, avviso email, approvazione, modifiche, ack distribuzione (SQLite). */
require_once __DIR__ . '/../backend/review-api-core.php';
require_once __DIR__ . '/../backend/rbac-core.php';
set_error_handler(static function (int $no, string $msg, string $file, int $line): never { throw new ErrorException($msg, 0, $no, $file, $line); });
function ok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }

$private = sys_get_temp_dir() . '/tps-review-test-' . bin2hex(random_bytes(4));
mkdir($private, 0700, true);
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
$mails = [];
$mailer = static function (string $to, string $subject, string $body) use (&$mails): void { $mails[] = [$to, $subject, $body]; };

// RBAC: sezione review per editorial_manager e amministrativi, non per autore
ok(operationalSectionAllowed('editorial_manager', 'review'), 'editorial_manager vede le bozze');
ok(operationalSectionAllowed('operational_admin', 'review'), 'operational_admin vede le bozze');
ok(!operationalSectionAllowed('author', 'review'), 'author non vede le bozze');
// /preview: solo editor e amministratori
foreach (['editor', 'editorial_manager', 'operational_admin', 'technical_admin'] as $role) ok(reviewRoleAllowed($role), "preview ammesso: $role");
foreach (['author', 'seo_manager', 'salesperson', ''] as $role) ok(!reviewRoleAllowed($role), "preview negato: $role");
$previewSrc = (string)file_get_contents(__DIR__ . '/../public/preview/index.php');
ok(str_contains($previewSrc, 'X-Robots-Tag: noindex, nofollow') && str_contains($previewSrc, '<meta name="robots" content="noindex, nofollow">'), 'preview noindex header+meta');
ok(str_contains($previewSrc, "header('Location: /backend/'"), 'preview senza login redirect al login backend');

// senza chiave: 503; chiave errata: 401
$api = new TpsReviewApi($pdo, $private, 'https://www.trasys.it', $mailer);
$res = $api->handle('GET', ['route' => 'status'], null, null, '203.0.113.1', 1000, null);
ok($res['code'] === 503, 'senza chiave 503');
$key = TpsContentReview::generateKey($private);
ok(TpsContentReview::keyValid($private, $key), 'chiave generata valida');
ok(!str_contains((string)file_get_contents($private . '/review-api.json'), $key), 'solo hash salvato');
ok((fileperms($private . '/review-api.json') & 0777) === 0600, 'file impostazioni 0600');
$res = $api->handle('GET', ['route' => 'status'], null, null, '203.0.113.2', 1000, str_repeat('x', 40));
ok($res['code'] === 401, 'chiave errata 401');
$res = $api->handle('GET', ['route' => 'status'], null, 'Bearer ' . $key, '203.0.113.3', 1000, null);
ok($res['code'] === 200 && $res['body']['pending'] === 0, 'status autenticato');

// interruttori (30/12/2026): di default auto-approvazione attiva, avviso social diretto a Muse spento
$s = TpsContentReview::loadSettings($private);
ok($s['auto_approve'] === true && $s['muse_social_notify'] === false, 'default: auto-approvazione attiva, avviso social spento');
// per provare il flusso manuale: auto-approvazione spenta e avviso a Muse acceso
$s['auto_approve'] = false; $s['muse_social_notify'] = true;
TpsContentReview::saveSettings($private, $s);
ok(TpsContentReview::keyValid($private, $key), 'chiave conservata dopo il salvataggio degli interruttori');

// deposito bozza via API + avviso email ad Antonio con link diretto, senza comandi/allegati
$payload = ['type' => 'blog', 'slug' => 'stampante-offline-windows-11', 'score' => 91,
    'social' => 'Stampante offline su Windows 11? Ecco cosa controllare.',
    'data' => ['title' => 'Stampante offline su Windows 11', 'description' => 'Come risolvere la stampante offline su Windows 11.',
        'published' => '2026-12-27', 'author' => 'Redazione Trasys', 'social' => 'Stampante offline su Windows 11? Ecco cosa controllare.'],
    'body' => "La stampante risulta offline.\n\n## Procedura\n\n1. Riavvia la stampante.\n"];
$res = $api->handle('POST', ['route' => 'draft'], $payload, null, '203.0.113.4', 1001, $key);
ok($res['code'] === 200 && $res['body']['notified'] === true, 'deposito bozza + avviso: ' . json_encode($res['body']));
$decisionId = (int)$res['body']['decision_id'];
ok(str_contains($res['body']['review_url'], '/preview/?id=' . $decisionId), 'link diretto alla bozza in /preview');
ok(count($mails) === 1 && $mails[0][0] === 'antonio.aloisio@trasys.it', 'avviso ad Antonio');
ok(str_contains($mails[0][2], $res['body']['review_url']), 'avviso con link alla bozza');
$store = contentStore($pdo);
$item = $store->get('blog', 'stampante-offline-windows-11');
ok($item['status'] === 'draft' && $item['data']['draft'] === true && $item['created_by'] === 'claude', 'bozza draft autore claude');

// approvazione: pubblicazione immediata + email a Muse con tutto per i social
$review = new TpsContentReview($pdo, $store, $private, $mailer);
ok(count($review->pending()) === 1, 'una bozza pending');
$out = $review->approve($decisionId, 'antonio', 'https://www.trasys.it');
$item = $store->get('blog', 'stampante-offline-windows-11');
ok($item['status'] === 'published' && $item['data']['draft'] === false, 'approva = pubblicato');
ok(is_file($private . '/content/publish-request.json'), 'richiesta ripubblicazione live');
$pub = json_decode((string)file_get_contents($private . '/content/publish-request.json'), true);
ok(($pub['live'] ?? false) === true, 'publish-request live');
ok($out['public_url'] === 'https://www.trasys.it/blog/stampante-offline-windows-11/', 'URL pubblico guida');
$last = $mails[count($mails) - 1];
ok($last[0] === 'trasys@muse.ai' && str_contains($last[2], $out['public_url']) && str_contains($last[2], 'Testo social:'), 'notifica Muse completa per i social');

// esiti: approvata non distribuita, poi ack idempotente
$res = $api->handle('GET', ['route' => 'decisions', 'status' => 'approved', 'undistributed' => '1'], null, null, '203.0.113.5', 1002, $key);
ok($res['code'] === 200 && count($res['body']['decisions']) === 1, 'approvata non distribuita rilevata');
$res = $api->handle('POST', ['route' => 'ack'], ['decision_id' => $decisionId, 'facebook_url' => 'https://facebook.com/trasys.it/posts/1', 'instagram_url' => 'https://instagram.com/p/abc'], null, '203.0.113.6', 1003, $key);
ok($res['code'] === 200 && $res['body']['distribution_ack_at'] !== null, 'ack distribuzione');
$ackAt = $res['body']['distribution_ack_at'];
$res = $api->handle('POST', ['route' => 'ack'], ['decision_id' => $decisionId, 'facebook_url' => 'https://facebook.com/altro'], null, '203.0.113.7', 1004, $key);
ok($res['body']['distribution_ack_at'] === $ackAt && $res['body']['distribution']['facebook_url'] === 'https://facebook.com/trasys.it/posts/1', 'ack idempotente');
$res = $api->handle('GET', ['route' => 'decisions', 'status' => 'approved', 'undistributed' => '1'], null, null, '203.0.113.8', 1005, $key);
ok(count($res['body']['decisions']) === 0, 'nessuna approvazione da distribuire dopo ack');

// richiesta modifiche: nota obbligatoria, bozza resta draft, email a Muse
$payload2 = $payload;
$payload2['slug'] = 'aggiornare-teamviewer';
$payload2['data']['title'] = 'Aggiornare TeamViewer';
$res = $api->handle('POST', ['route' => 'draft'], $payload2, null, '203.0.113.9', 1006, $key);
$id2 = (int)$res['body']['decision_id'];
try { $review->requestChanges($id2, 'antonio', '  '); ok(false, 'nota vuota rifiutata'); }
catch (InvalidArgumentException) {}
$out = $review->requestChanges($id2, 'antonio', 'Aggiungi la procedura per macOS.');
ok($out['decision']['status'] === 'changes_requested' && $out['decision']['note'] === 'Aggiungi la procedura per macOS.', 'nota salvata');
ok($store->get('blog', 'aggiornare-teamviewer')['status'] === 'draft', 'bozza resta draft');
$last = $mails[count($mails) - 1];
ok($last[0] === 'trasys@muse.ai' && str_contains($last[2], 'Aggiungi la procedura per macOS.'), 'email modifiche a Muse');

// indirizzi per tipo: /blog/ comune, pagine nella radice, le sezioni del sito con il loro nome
foreach (['blog' => '/blog/x/', 'pages' => '/x/', 'ricette' => '/ricette/x/', 'calabria' => '/calabria/x/'] as $t => $p) {
    ok(TpsContentReview::defaultPublicPath($t, 'x') === $p, "indirizzo predefinito $t");
}

// guardie: deposito su contenuto pubblicato rifiutato
$res = $api->handle('POST', ['route' => 'draft'], $payload, null, '203.0.113.10', 1007, $key);
ok($res['code'] === 422, 'deposito su pubblicato rifiutato');

// interruttore spento: il payload auto_approve non basta, la bozza attende Approva
$payloadOff = $payload;
$payloadOff['slug'] = 'guida-interruttore-spento';
$payloadOff['auto_approve'] = true;
$payloadOff['data']['title'] = 'Guida con interruttore spento';
$res = $api->handle('POST', ['route' => 'draft'], $payloadOff, null, '203.0.113.12', 1008, $key);
ok($res['code'] === 200 && $res['body']['status'] === 'pending', 'interruttore spento: resta pending anche con auto_approve nel payload');
ok($store->get('blog', 'guida-interruttore-spento')['status'] === 'draft', 'interruttore spento: bozza non pubblicata');

// auto-approvazione attiva (default): ogni deposito si pubblica subito, senza clic in /preview
$s = TpsContentReview::loadSettings($private);
$s['auto_approve'] = true;
TpsContentReview::saveSettings($private, $s);
$payload3 = $payload;
$payload3['slug'] = 'guida-auto-approvata';
$payload3['public_path'] = '/guide/guida-auto-approvata/'; // vecchia directory: ignorata, gli articoli stanno in /blog/
$payload3['data']['title'] = 'Guida auto-approvata';
$res = $api->handle('POST', ['route' => 'draft'], $payload3, null, '203.0.113.11', 1009, $key);
ok($res['code'] === 200 && $res['body']['status'] === 'approved' && $res['body']['auto_approved'] === true, 'auto-approvazione nel deposito');
ok($res['body']['public_url'] === 'https://www.trasys.it/blog/guida-auto-approvata/', 'URL pubblico auto-approvata');
ok($store->get('blog', 'guida-auto-approvata')['status'] === 'published', 'auto-approvata pubblicata subito');
ok(count($review->pending()) === 1, 'resta solo la bozza con interruttore spento');
$last = $mails[count($mails) - 1];
ok($last[0] === 'antonio.aloisio@trasys.it' && str_contains($last[2], $res['body']['public_url']), 'avviso al titolare del post pubblicato automaticamente');
ok($mails[count($mails) - 2][0] === 'trasys@muse.ai' && str_contains($mails[count($mails) - 2][2], 'auto-approvazione'), 'con avviso social acceso, Muse riceve la distribuzione');

// avviso social diretto spento (default): pubblicazione senza email a Muse, i social li fa Muse via newsletter
$s = TpsContentReview::loadSettings($private);
$s['muse_social_notify'] = false;
TpsContentReview::saveSettings($private, $s);
$before = count($mails);
$payload4 = $payload;
$payload4['slug'] = 'guida-social-via-newsletter';
$payload4['data']['title'] = 'Guida social via newsletter';
$res = $api->handle('POST', ['route' => 'draft'], $payload4, null, '203.0.113.13', 1010, $key);
ok($res['body']['status'] === 'approved' && $res['body']['notified'] === false, 'avviso social spento: nessuna email di distribuzione');
$newMails = array_slice($mails, $before);
ok(count($newMails) === 1 && $newMails[0][0] === 'antonio.aloisio@trasys.it', 'solo l\'avviso al titolare, niente email a Muse');

// revoca chiave
TpsContentReview::revokeKeys($private);
ok(!TpsContentReview::keyValid($private, $key), 'chiave revocata non valida');

echo "content-review: OK\n";
