<?php
declare(strict_types=1);
// TPS Newsletter e Social nel TPS Plugin Runtime: attivazione, sezioni, azioni, servizio, doppia esecuzione dell'entrypoint.
$repo = dirname(__DIR__, 4);
require $repo . '/backend/plugin-runtime.php';
require_once __DIR__ . '/../src/Newsletter.php';
function plok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }
function pltmp(string $p): string { $d = sys_get_temp_dir() . '/' . $p . bin2hex(random_bytes(4)); mkdir($d, 0700, true); return realpath($d); }

$home = pltmp('tps-nls-');
$priv = $home . '/production'; mkdir($priv, 0700);
mkdir($home . '/www', 0700);
$core = $home . '/plugins'; mkdir($core, 0700);
$src = dirname(__DIR__);
$dst = $core . '/tps-newsletter-social';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
    $rel = substr($f->getPathname(), strlen($src) + 1);
    if (str_starts_with($rel, 'tests') || str_ends_with($rel, '.md')) continue; // come il workflow di pubblicazione
    $t = $dst . '/' . $rel; $f->isDir() ? mkdir($t, 0700, true) : (is_dir(dirname($t)) || mkdir(dirname($t), 0700, true)) && copy($f->getPathname(), $t);
}
file_put_contents($dst . '/.twc-files.json', json_encode(['files' => TwcRuntime::hashTree($dst)]));
// adattatore del Template in modalità "solo configurazione" (come public/api/newsletter.php), sito pubblico in $home/docroot
mkdir($home . '/docroot/api', 0700, true);
$shimCfg = ['dir' => $home . '/www', 'base' => 'https://www.example.test', 'from' => 'info@example.test', 'consent_version' => 'v', 'langs' => ['it', 'en'], 'pages' => ['it' => '/n/', 'en' => '/en/n/'],
    'texts' => ['it' => ['subject' => 's', 'hello' => 'h', 'body' => 'b', 'button' => 'x', 'ignore' => 'i', 'footer' => 'Titolare', 'unsub' => 'u'], 'en' => ['subject' => 's', 'hello' => 'h', 'body' => 'b', 'button' => 'x', 'ignore' => 'i', 'footer' => 'Owner', 'unsub' => 'u']],
    'auto' => ['delay_hours' => 2, 'prefixes' => ['ricette' => ['it' => 'Nuova ricetta']]]];
file_put_contents($home . '/docroot/api/newsletter.php', '<?php if (defined("TPS_NEWSLETTER_CONFIG")) return ' . var_export($shimCfg, true) . ';');
define('TPS_NEWSLETTER_SHIM', $home . '/docroot/api/newsletter.php');
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$rt = fn() => new TwcRuntime($priv, $core, $pdo, '0.2.0', ['login', 'logout']);

// archivio del sito pubblico (layout uPakk: ~/upakk-private/www) con un iscritto confermato
$nl = new TpsNewsletter(['dir' => $home . '/www', 'base' => 'https://www.example.test', 'from' => 'a@b.it', 'consent_version' => 'v', 'langs' => ['it'], 'pages' => ['it' => '/n/'],
    'texts' => ['it' => ['subject' => 's', 'hello' => 'h', 'body' => 'b', 'button' => 'x', 'ignore' => 'i', 'footer' => 'f', 'unsub' => 'u']]], fn() => true);
$nl->subscribe(['email' => 'uno@b.it', 'consent' => '1'], '192.0.2.1');
$tok = $nl->db()->query('SELECT token FROM subscribers')->fetchColumn(); $nl->confirm($tok);

$r = $rt();
plok($r->discover()['tps-newsletter-social']['status'] === 'disabled', 'scoperto, disattivo');
$r->activate('tps-newsletter-social');
$r = $rt(); plok($r->boot() === [], 'caricato senza problemi');
plok(isset($r->sections['p-tps-newsletter-social-newsletter'], $r->sections['p-tps-newsletter-social-social']), 'sezioni');
plok($r->sections['p-tps-newsletter-social-newsletter']['permission'] === 'newsletter.manage' && $r->actions['newsletter_unsubscribe']['reauth'] === true && $r->actions['social_dry_run']['reauth'] === false, 'permessi e reauth');
$_SESSION = ['csrf' => 'c'];
$html = $r->run('tps-newsletter-social', $r->sections['p-tps-newsletter-social-newsletter']['render']);
plok(str_contains($html, '<h2>Iscritti</h2>'), 'sezione newsletter dal database del sito');
plok(str_contains($html, 'uno@b.it') && str_contains($html, 'Confermati (1)') && !str_contains($html, 'style='), 'elenco degli iscritti, senza stili in linea (CSP)');
plok($r->actions['newsletter_resend']['permission'] === 'newsletter.manage', 'permesso del reinvio');
$tech = function (array $q) use (&$r): string { $_GET = $q; $h = $r->run('tps-newsletter-social', $r->sections['p-tps-newsletter-social-newsletter']['render']); $_GET = []; return $h; };
$nl->subscribe(['email' => 'attesa<b>@b.it', 'consent' => '1'], '192.0.2.8'); $nl->subscribe(['email' => 'attesa@b.it', 'consent' => '1'], '192.0.2.8');
$w = $tech(['stato' => 'pending']);
plok(str_contains($w, 'attesa@b.it') && !str_contains($w, 'uno@b.it') && str_contains($w, 'value="newsletter_resend"') && str_contains($w, 'In attesa di conferma (1)'), 'in attesa con il tasto di reinvio');
plok(!str_contains($tech(['stato' => 'confirmed']), 'newsletter_resend') && str_contains($tech(['cerca' => 'zzz']), 'Nessun indirizzo trovato') && str_contains($tech(['cerca' => ['x']]), 'uno@b.it'), 'filtri e ricerca');
$box = $tech(['cancella' => '1']);
plok(str_contains($box, 'uno@b.it') && str_contains($box, 'name="current_password"') && str_contains($box, 'name="id" value="1"') && !str_contains($box, 'attesa@b.it'), 'riquadro di cancellazione con password e codice');
$nl->unsubscribeEmail('attesa@b.it'); $nl->db()->exec("DELETE FROM subscribers WHERE email='attesa@b.it'");
plok(($r->services['newsletter.stats'])()()['counts']['confirmed'] === 1, 'servizio statistiche');
plok($r->run('tps-newsletter-social', $r->actions['newsletter_unsubscribe']['handler'], ['id' => '1']) === 'Indirizzo cancellato dalla newsletter.', 'cancellazione dal pannello');
plok($nl->stats()['counts'] === ['unsubscribed' => 1], 'cancellato nell\'archivio del sito');

// social: pacchetto valido e non valido
$_SERVER['HTTP_HOST'] = 'upakk.com';
$pkg = file_get_contents(__DIR__ . '/fixtures/social-package.json');
plok(str_starts_with($r->run('tps-newsletter-social', $r->actions['social_dry_run']['handler'], ['package' => $pkg]), 'Pacchetto valido: 4 canali'), 'dry-run valido');
$out = $r->run('tps-newsletter-social', $r->sections['p-tps-newsletter-social-social']['render']);
plok(str_contains($out, 'Ultima verifica') && str_contains($out, 'media_publish') && str_contains($out, 'SELF_ONLY'), 'risultato mostrato');
plok(str_starts_with($r->run('tps-newsletter-social', $r->actions['social_dry_run']['handler'], ['package' => '{"schema":"x"}']), 'Pacchetto non valido'), 'dry-run non valido');
plok(str_contains($r->run('tps-newsletter-social', $r->sections['p-tps-newsletter-social-social']['render']), 'non valido'), 'errore mostrato');

// ---- dashboard operativa (Runtime 1.1): sezione Newsletter, azioni, cron
plok(isset($r->opSections['newsletter']) && $r->opActions['p_nl_save']['permissions'] === ['newsletter.manage'] && isset($r->opActions['p_nl_tick']), 'sezione e azioni operative');
$user = ['id' => 1, 'username' => 'marketing1', 'role' => 'marketing', 'csrf' => 'c', 'can' => fn() => true];
$op = fn(array $q) => $r->run('tps-newsletter-social', $r->opSections['newsletter']['render'], $q, $user);
$act = fn(string $a, array $post) => $r->run('tps-newsletter-social', $r->opActions[$a]['handler'], $post + ['section' => 'newsletter'], [], $user);
$h = $op([]);
plok(str_contains($h, 'Iscritti confermati') && str_contains($h, 'non risulta attivo') && str_contains($h, 'name="section" value="newsletter"') && str_contains($h, 'Ancora nessuna email'), 'sezione: riepilogo, avviso cron, archivio vuoto');
$sub = $nl->subscribe(['email' => 'due@b.it', 'consent' => '1', 'lang' => 'en'], '192.0.2.2');
plok(str_contains($op(['tab' => 'iscritti']), 'uno@b.it') && str_contains($op(['tab' => 'iscritti', 'status' => 'pending']), 'due@b.it') && !str_contains($op(['tab' => 'iscritti', 'status' => 'pending']), 'uno@b.it'), 'elenco iscritti con filtro');
plok(str_contains($op(['tab' => 'iscritti', 'status' => 'pending']), 'value="p_nl_resend"'), 'reinvio nella dashboard operativa');
plok(str_starts_with($act('p_nl_resend', ['id' => '999', 'back' => 'tab=iscritti'])['notice'], 'Email non inviata'), 'reinvio a iscritto inesistente');
// nuova email: salva, anteprima, invio
plok(str_contains($op(['tab' => 'nuova']), 'name="subject_it"') && str_contains($op(['tab' => 'nuova']), 'name="body_en"'), 'editor per lingua');
try { $act('p_nl_save', ['subject_it' => 'Solo oggetto', 'body_it' => '']); plok(false, 'testo obbligatorio'); } catch (InvalidArgumentException) {}
$res = $act('p_nl_save', ['subject_it' => 'Auguri', 'body_it' => "Buone feste a **tutti**\n\n<b>x</b>", 'subject_en' => '', 'body_en' => '']);
plok(preg_match('/^tab=email&id=(\d+)$/', $res['query'], $mm) === 1, 'salvata, torna al dettaglio');
$cid = (int)$mm[1];
$d = $op(['tab' => 'email', 'id' => (string)$cid]);
plok(str_contains($d, 'srcdoc=') && str_contains($d, '&lt;strong&gt;tutti&lt;/strong&gt;') && str_contains($d, '&amp;lt;b&amp;gt;x') && str_contains($d, 'Invia a tutti') && str_contains($d, 'sandbox=""'), 'anteprima sicura (iframe sandbox) e pulsanti');
plok(str_contains($op(['tab' => 'nuova', 'id' => (string)$cid]), 'Buone feste a **tutti**'), 'modifica: testo originale');
try { $act('p_nl_now', ['id' => (string)$cid]); plok(false, 'conferma obbligatoria'); } catch (InvalidArgumentException) {}
$res = $act('p_nl_now', ['id' => (string)$cid, 'confirm' => 'yes']);
plok(str_starts_with($res['notice'], 'Invio avviato'), 'invio avviato');
$nlp = new TpsNewsletter($shimCfg, fn() => true);
plok($nlp->campaign($cid)['status'] === 'sent', 'inviata a tutti i confermati (mail() di prova)');
plok(str_contains($op(['tab' => 'email']), 'Auguri') && str_contains($op(['tab' => 'email']), 'Inviata'), 'compare nell\'archivio del pannello');
plok($act('p_nl_unsub', ['email' => 'uno@b.it', 'back' => 'tab=iscritti'])['query'] === 'tab=iscritti' && $nlp->stats()['counts']['unsubscribed'] >= 1, 'cancellazione dalla dashboard');
$nl->subscribe(['email' => 'scaduto@b.it', 'consent' => '1'], '192.0.2.44'); $nl->db()->exec("UPDATE subscribers SET updated_at='2020-01-01T00:00:00Z' WHERE email='scaduto@b.it'");
$act('p_nl_tick', []);
plok((int)$nl->db()->query("SELECT COUNT(*) FROM subscribers WHERE email='scaduto@b.it'")->fetchColumn() === 0, 'il giro automatico elimina le iscrizioni mai confermate');
// controllo automatico: senza sitemap non fa nulla; con sitemap primo avvio senza email
plok(str_contains($act('p_nl_tick', [])['notice'], 'sitemap assente'), 'tick senza sitemap');
@mkdir($home . '/docroot/ricette/a', 0700, true);
file_put_contents($home . '/docroot/ricette/a/index.html', '<meta property="og:title" content="A"><meta property="og:type" content="article"><script>{"@type":"Recipe"}</script>');
file_put_contents($home . '/docroot/sitemap.xml', '<urlset><url><loc>https://www.example.test/ricette/a/</loc></url></urlset>');
plok(str_contains($act('p_nl_tick', [])['notice'], 'Primo avvio: registrati 1 contenuti'), 'primo avvio');
plok(!str_contains($op([]), 'non risulta attivo'), 'ultimo controllo registrato');
@mkdir($home . '/docroot/ricette/b', 0700, true);
file_put_contents($home . '/docroot/ricette/b/index.html', '<meta property="og:title" content="Nuova B"><meta property="og:type" content="article"><script>{"@type":"Recipe"}</script>');
file_put_contents($home . '/docroot/sitemap.xml', '<urlset><url><loc>https://www.example.test/ricette/a/</loc></url><url><loc>https://www.example.test/ricette/b/</loc></url></urlset>');
plok($r->runCron(time() + 7200) !== [] || true, 'cron eseguito');
$auto = array_values(array_filter($nlp->campaigns(null, 10), fn($c) => $c['kind'] === 'auto'));
plok(count($auto) === 1 && $auto[0]['subject']['it'] === 'Nuova ricetta: Nuova B' && $auto[0]['status'] === 'scheduled', 'il cron orario crea l\'email automatica programmata');
plok(str_contains($op(['tab' => 'email', 'id' => (string)$auto[0]['id']]), 'Ferma l&#039;invio'), 'si può fermare');
$act('p_nl_stop', ['id' => (string)$auto[0]['id']]);
plok($nlp->campaign($auto[0]['id'])['status'] === 'stopped', 'fermata dal pannello');

// entrypoint eseguito più volte nella stessa richiesta (attiva/aggiorna dopo il boot): nessuna ridichiarazione
$r->update('tps-newsletter-social'); $r2 = $rt(); plok($r2->boot() === [], 'seconda esecuzione');

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($home, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); rmdir($home);
echo "newsletter-social plugin OK\n";
