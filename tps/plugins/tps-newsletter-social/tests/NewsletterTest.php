<?php
declare(strict_types=1);
// TPS Newsletter e Social: doppio consenso, conferma, scadenza, cancellazione (link e one-click), limite tentativi,
// trappola, antispam, chiave di invio, invio a blocchi con List-Unsubscribe, statistiche, contratto HTTP del tema.
require __DIR__ . '/../src/http.php';
function nlok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }

$dir = sys_get_temp_dir() . '/tps-nl-' . bin2hex(random_bytes(4));
$t = ['subject' => 'Conferma', 'hello' => 'Ciao,', 'body' => 'conferma', 'button' => 'Confermo', 'ignore' => 'ignora', 'footer' => 'Titolare <srl>', 'unsub' => 'Cancellati'];
$cfg = ['dir' => $dir, 'base' => 'https://www.example.test', 'from' => 'info@example.test', 'from_name' => 'Esempio', 'consent_version' => '2026-12-02',
    'langs' => ['it', 'en', 'pl'], 'pages' => ['it' => '/newsletter/', 'en' => '/en/newsletter/', 'pl' => '/pl/newsletter/'], 'batch' => 2, 'env' => 'test',
    'texts' => ['it' => $t, 'en' => ['subject' => 'Confirm'] + $t, 'pl' => ['subject' => 'Potwierdź'] + $t]];
$mails = [];
$now = 1_800_000_000;
$mailer = function (string $to, string $s, string $html, string $text, ?string $unsub) use (&$mails): bool { $mails[] = compact('to', 's', 'html', 'text', 'unsub'); return true; };
$nl = new TpsNewsletter($cfg, $mailer, function () use (&$now) { return $now; });
$req = fn(string $m, array $get = [], array $post = [], ?string $token = null, string $body = '', string $ip = '203.0.113.7') => ['method' => $m, 'get' => $get, 'post' => $post, 'token' => $token, 'body' => $body, 'ip' => $ip];
$sub = fn(array $p, string $ip = '203.0.113.7', array $as = []) => tpsNewsletterHandle($nl, $req('POST', [], $p + ['action' => 'subscribe'], null, '', $ip), $as);

// configurazione obbligatoria
try { new TpsNewsletter(['dir' => $dir]); nlok(false, 'config incompleta'); } catch (InvalidArgumentException) {}

// 1. validazione
nlok($sub(['email' => 'nope', 'consent' => '1'])['json']['state'] === 'email', 'email non valida');
nlok($sub(['email' => 'a@b.it'])['json']['state'] === 'consenso' && $sub(['email' => 'a@b.it'])['code'] === 422, 'consenso obbligatorio');
nlok($sub(['email' => 'bot@b.it', 'consent' => '1', 'website' => 'x'])['json']['state'] === 'inviata' && $mails === [], 'trappola: stessa risposta, nessuna email');
nlok($sub(['email' => 'x@b.it', 'consent' => '1'], '198.51.100.1', ['verify' => fn() => false])['json']['state'] === 'antispam', 'antispam bloccante');

// 2. iscrizione: pending + email di conferma, consenso registrato senza IP in chiaro
$r = $sub(['email' => ' Mario@Example.IT ', 'consent' => '1', 'lang' => 'pl', 'source' => 'home<script>'], '198.51.100.2');
nlok($r['code'] === 200 && $r['json']['state'] === 'inviata' && count($mails) === 1 && $mails[0]['s'] === 'Potwierdź', 'iscrizione in polacco');
$row = $nl->db()->query("SELECT * FROM subscribers WHERE email='mario@example.it'")->fetch();
nlok($row['status'] === 'pending' && $row['consent_version'] === '2026-12-02' && $row['source'] === 'homescript' && strlen($row['consent_ip_hash']) === 64, 'pending e prova del consenso');
nlok(!str_contains(json_encode($row), '198.51.100.2'), 'IP mai in chiaro');
nlok(str_contains($mails[0]['text'], 'https://www.example.test/api/newsletter.php?action=confirm&t=' . $row['token']) && str_contains($mails[0]['html'], 'Titolare &lt;srl&gt;'), 'link di conferma e footer escapato');

// 3. conferma → redirect alla pagina della lingua; token sconosciuto → scaduto
$c = tpsNewsletterHandle($nl, $req('GET', ['action' => 'confirm', 't' => $row['token']]));
nlok($c['code'] === 303 && $c['location'] === 'https://www.example.test/pl/newsletter/?stato=confermata', 'conferma');
nlok(tpsNewsletterHandle($nl, $req('GET', ['action' => 'confirm', 't' => 'zzz']))['location'] === 'https://www.example.test/newsletter/?stato=scaduto', 'token sconosciuto');
nlok(tpsNewsletterHandle($nl, $req('GET', ['action' => 'confirm', 't' => '']))['location'] === 'https://www.example.test/newsletter/?stato=scaduto', 'token vuoto');
// già confermato: nessuna nuova email, nessuna rivelazione
$n = count($mails);
nlok($sub(['email' => 'mario@example.it', 'consent' => '1'], '198.51.100.3')['json']['state'] === 'inviata' && count($mails) === $n, 'già iscritto');

// 4. scadenza della conferma dopo 7 giorni
$sub(['email' => 'lento@b.it', 'consent' => '1'], '198.51.100.4');
$tok = $nl->db()->query("SELECT token FROM subscribers WHERE email='lento@b.it'")->fetchColumn();
$now += 8 * 86400;
nlok(str_ends_with(tpsNewsletterHandle($nl, $req('GET', ['action' => 'confirm', 't' => $tok]))['location'], '?stato=scaduto'), 'conferma scaduta');

// 5. limite tentativi per impronta IP (5 l'ora)
for ($i = 0; $i < 5; $i++) $last = $sub(['email' => "r$i@b.it", 'consent' => '1'], '192.0.2.9');
nlok($last['json']['state'] === 'inviata' && $sub(['email' => 'r9@b.it', 'consent' => '1'], '192.0.2.9')['code'] === 429, 'limite tentativi');
$now += 3700;
nlok($sub(['email' => 'r9@b.it', 'consent' => '1'], '192.0.2.9')['json']['state'] === 'inviata', 'limite azzerato dopo un\'ora');

// 6. chiave di invio e statistiche
nlok(tpsNewsletterHandle($nl, $req('GET', ['action' => 'stats'], [], 'x'))['code'] === 403, 'senza chiave');
$key = str_repeat('k', 40); file_put_contents($dir . '/newsletter.key', $key);
nlok(tpsNewsletterHandle($nl, $req('GET', ['action' => 'stats'], [], 'sbagliata'))['code'] === 403, 'chiave sbagliata');
$s = tpsNewsletterHandle($nl, $req('GET', ['action' => 'health'], [], $key));
nlok($s['code'] === 200 && $s['json']['counts']['confirmed'] === 1 && $s['json']['confirmed_by_lang'] === ['pl' => 1] && $s['json']['env'] === 'test', 'statistiche');

// 7. invio a blocchi: conferma altri 2 iscritti (3 confermati, blocchi da 2)
foreach (['r0@b.it', 'r1@b.it'] as $e) { $tk = $nl->db()->query("SELECT token FROM subscribers WHERE email='$e'")->fetchColumn(); $nl->db()->exec("UPDATE subscribers SET updated_at='" . $nl->now() . "' WHERE email='$e'"); tpsNewsletterHandle($nl, $req('GET', ['action' => 'confirm', 't' => $tk])); }
$msg = ['subject' => ['it' => 'Novità', 'pl' => 'Nowości'], 'html' => ['it' => '<p>Ciao</p>', 'pl' => '<p>Cześć</p>']];
$send = fn(array $extra) => tpsNewsletterHandle($nl, $req('POST', [], ['action' => 'send'], $key, json_encode($msg + $extra)));
nlok(tpsNewsletterHandle($nl, $req('POST', [], ['action' => 'send'], $key, '{"subject":{}}'))['code'] === 422, 'oggetto obbligatorio');
nlok(tpsNewsletterHandle($nl, $req('POST', [], ['action' => 'send'], null, json_encode($msg)))['code'] === 403, 'invio senza chiave');
$mails = [];
$p = $send(['test' => true, 'test_lang' => 'pl']);
nlok($p['json']['sent'] === 1 && $mails[0]['to'] === 'info@example.test' && $mails[0]['s'] === 'Nowości' && $p['json']['next_offset'] === null, 'prova solo al mittente');
$mails = [];
$b1 = $send(['offset' => 0]); $b2 = $send(['offset' => $b1['json']['next_offset']]);
nlok($b1['json']['sent'] === 2 && $b1['json']['next_offset'] === 2 && $b2['json']['sent'] === 1 && $b2['json']['next_offset'] === null && $b2['json']['total'] === 3, 'blocchi');
nlok(count($mails) === 3 && count(array_unique(array_column($mails, 'to'))) === 3, 'ognuno una volta');
$mpl = array_values(array_filter($mails, fn($m) => $m['to'] === 'mario@example.it'))[0];
nlok($mpl['s'] === 'Nowości' && str_contains((string)$mpl['unsub'], 'action=unsubscribe&t=') && str_contains($mpl['text'], 'Cancellati: '), 'lingua dell\'iscritto e link di cancellazione');
$sends = $nl->sends();
nlok(count($sends) === 2 && (int)$sends[0]['test'] === 0 && (int)$sends[0]['recipients'] === 3 && (int)$sends[1]['test'] === 1, 'storico invii');

// 8. cancellazione: link (redirect) e one-click (POST); poi non riceve più nulla
$tk = $nl->db()->query("SELECT token FROM subscribers WHERE email='mario@example.it'")->fetchColumn();
$u = tpsNewsletterHandle($nl, $req('GET', ['action' => 'unsubscribe', 't' => $tk]));
nlok($u['code'] === 303 && str_ends_with($u['location'], '/pl/newsletter/?stato=cancellata'), 'cancellazione da link');
$tk2 = $nl->db()->query("SELECT token FROM subscribers WHERE email='r0@b.it'")->fetchColumn();
nlok(tpsNewsletterHandle($nl, $req('POST', [], ['action' => 'unsubscribe', 't' => $tk2]))['json']['state'] === 'cancellata', 'one-click');
nlok($nl->unsubscribeEmail('R1@B.IT') === true && $nl->unsubscribeEmail('r1@b.it') === false, 'cancellazione dal pannello');
nlok(($nl->stats()['counts']['confirmed'] ?? 0) === 0, 'nessun confermato rimasto');
// re-iscrizione dopo cancellazione: torna pending con nuovo consenso
$now += 3700;
nlok($sub(['email' => 'r0@b.it', 'consent' => '1'], '192.0.2.50')['json']['state'] === 'inviata' && $nl->db()->query("SELECT status FROM subscribers WHERE email='r0@b.it'")->fetchColumn() === 'pending', 're-iscrizione');

// il vecchio link di conferma non annulla la cancellazione
$tkr = $nl->db()->query("SELECT token FROM subscribers WHERE email='r1@b.it'")->fetchColumn();
nlok(str_ends_with(tpsNewsletterHandle($nl, $req('GET', ['action' => 'confirm', 't' => $tkr]))['location'], '?stato=scaduto') && $nl->db()->query("SELECT status FROM subscribers WHERE email='r1@b.it'")->fetchColumn() === 'unsubscribed', 'conferma dopo la cancellazione');

// 8b. cancellazione chiesta dal sito: stessa risposta per chiunque, email solo a chi è iscritto, link funzionante
$ask = fn(string $e, string $ip, array $x = [], array $as = []) => tpsNewsletterHandle($nl, $req('POST', [], $x + ['action' => 'unsubscribe_request', 'email' => $e, 'lang' => 'it'], null, '', $ip), $as);
$sub(['email' => 'via@b.it', 'consent' => '1', 'lang' => 'pl'], '192.0.2.60');
$tv = $nl->db()->query("SELECT token FROM subscribers WHERE email='via@b.it'")->fetchColumn(); $nl->confirm($tv);
$mails = [];
$yes = $ask(' VIA@b.it ', '192.0.2.61'); $no = $ask('mai-visto@b.it', '192.0.2.62'); $gone = $ask('r1@b.it', '192.0.2.63');
$same = fn(array $r) => [$r['code'], $r['json'], isset($r['after'])];
nlok($same($yes) === [200, ['state' => 'cancellazione'], true] && $same($yes) === $same($no) && $same($yes) === $same($gone), 'risposta identica per iscritto, sconosciuto e già cancellato');
nlok($mails === [], 'nessun invio prima della risposta');
($no['after'])(); ($gone['after'])(); nlok($mails === [], 'nessuna email a chi non è iscritto');
($yes['after'])();
nlok(count($mails) === 1 && $mails[0]['to'] === 'via@b.it' && str_contains($mails[0]['s'], 'Potwierdź wypisanie') && str_contains($mails[0]['text'], 'action=unsubscribe&t=' . $tv), 'email nella lingua dell\'iscritto con il link');
nlok($nl->db()->query("SELECT status FROM subscribers WHERE email='via@b.it'")->fetchColumn() === 'confirmed', 'senza conferma resta iscritto');
for ($i = 0; $i < 4; $i++) { $x = $ask('via@b.it', '192.0.2.' . (70 + $i)); nlok($same($x) === $same($no), 'oltre il limite la risposta non cambia'); ($x['after'])(); }
nlok(count($mails) === TpsNewsletter::UNSUB_MAIL_MAX, 'al massimo 3 email al giorno per indirizzo');
nlok($ask('nope', '192.0.2.61')['json']['state'] === 'email' && $ask('a@b.it', '192.0.2.61', [], ['verify' => fn() => false])['json']['state'] === 'antispam', 'indirizzo non valido e antispam');
nlok(!isset($ask('via@b.it', '192.0.2.61', ['website' => 'x'])['after']), 'trappola');
for ($i = 0; $i < 5; $i++) $ask("q$i@b.it", '192.0.2.80');
nlok($ask('q9@b.it', '192.0.2.80')['code'] === 429 && $sub(['email' => 'nuovo@b.it', 'consent' => '1'], '192.0.2.80')['code'] === 200, 'limite per impronta, separato dalle iscrizioni');
nlok(tpsNewsletterHandle($nl, $req('GET', ['action' => 'unsubscribe_request', 'email' => 'via@b.it']))['code'] === 400, 'richiesta solo POST');
nlok(str_ends_with(tpsNewsletterHandle($nl, $req('GET', ['action' => 'unsubscribe', 't' => $tv]))['location'], '/pl/newsletter/?stato=cancellata'), 'il link completa la cancellazione');

// 8c. reinvio della conferma dal pannello: solo a chi è in attesa, uno ogni 24 ore, al massimo 3, link di nuovo valido
$id = (int)$nl->db()->query("SELECT id FROM subscribers WHERE email='nuovo@b.it'")->fetchColumn();
$tn = $nl->subscriber($id)['token']; $consent = $nl->subscriber($id)['consent_at']; $mails = [];
$now += 8 * 86400;
nlok($nl->resendConfirm($id) === '' && count($mails) === 1 && str_contains($mails[0]['text'], 'action=confirm&t=' . $tn), 'reinvio');
nlok(str_contains($nl->resendConfirm($id), '24 ore') && count($mails) === 1, 'uno ogni 24 ore');
$now += 86401; nlok($nl->resendConfirm($id) === '', 'secondo'); $now += 86401; nlok($nl->resendConfirm($id) === '', 'terzo');
$now += 86401; nlok(str_contains($nl->resendConfirm($id), '3 volte') && count($mails) === 3, 'al massimo 3');
nlok($nl->subscriber($id)['consent_at'] === $consent && $nl->confirm($tn)[1] === 'confermata', 'consenso invariato e link di nuovo valido');
nlok($nl->resendConfirm($id) !== '' && $nl->resendConfirm(999999) !== '', 'mai a confermati o inesistenti');
$sub(['email' => 'guasto@b.it', 'consent' => '1'], '192.0.2.90');
$ig = (int)$nl->db()->query("SELECT id FROM subscribers WHERE email='guasto@b.it'")->fetchColumn();
$ko = new TpsNewsletter($cfg, fn() => false, fn() => $now);
nlok(str_contains($ko->resendConfirm($ig), 'server di posta') && $nl->resendConfirm($ig) === '', 'invio non riuscito: non conta nel limite');

// 8d. iscrizioni mai confermate: eliminate dopo 30 giorni; confermati, cancellati ed ex iscritti restano
$sub(['email' => 'vecchio@b.it', 'consent' => '1'], '192.0.2.91'); $sub(['email' => 'sollecitato@b.it', 'consent' => '1'], '192.0.2.92');
$sub(['email' => 'via@b.it', 'consent' => '1'], '192.0.2.93'); // già confermato in passato, poi cancellato, ora di nuovo in attesa
$keep = $nl->db()->query("SELECT email FROM subscribers WHERE status<>'pending' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$has = fn(string $e): bool => (bool)$nl->db()->query("SELECT COUNT(*) FROM subscribers WHERE email='$e'")->fetchColumn();
$now += 29 * 86400; $nl->purgePending(); nlok($has('vecchio@b.it'), 'prima dei 30 giorni resta');
nlok($nl->resendConfirm((int)$nl->db()->query("SELECT id FROM subscribers WHERE email='sollecitato@b.it'")->fetchColumn()) === '', 'reinvio al 29° giorno');
$now += 2 * 86400; nlok($nl->purgePending() >= 1 && !$has('vecchio@b.it'), 'eliminato dopo 30 giorni');
nlok($has('sollecitato@b.it') && $has('via@b.it'), 'i 30 giorni ripartono dal reinvio; un ex iscritto non si elimina');
nlok($nl->db()->query("SELECT email FROM subscribers WHERE status<>'pending' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) === $keep && count($keep) > 2, 'confermati e cancellati intatti');

// 9. antispam: site key; azione sconosciuta
nlok(tpsNewsletterHandle($nl, $req('GET', ['action' => 'antispam']))['json'] === ['site_key' => null], 'antispam spento');
nlok(tpsNewsletterHandle($nl, $req('GET', ['action' => 'antispam']), ['site_key' => fn() => 'sk'])['json']['site_key'] === 'sk', 'antispam acceso');
nlok(tpsNewsletterHandle($nl, $req('GET', ['action' => 'boh']))['code'] === 400, 'azione sconosciuta');
nlok(tpsNewsletterHandle($nl, $req('GET', [], ['action' => 'subscribe']))['code'] === 400, 'iscrizione solo POST');

// 10. errore del mailer → stato errore; database non disponibile → errore senza dettagli
$bad = new TpsNewsletter($cfg, fn() => false, fn() => $now + 99999);
nlok(tpsNewsletterHandle($bad, $req('POST', [], ['action' => 'subscribe', 'email' => 'z@b.it', 'consent' => '1'], null, '', '192.0.2.77'))['json']['state'] === 'errore', 'mailer in errore');
file_put_contents($dir . '/file', 'x');
$broken = new TpsNewsletter(['dir' => $dir . '/file/sub'] + $cfg, $mailer);
$e = tpsNewsletterHandle($broken, $req('POST', [], ['action' => 'subscribe', 'email' => 'z@b.it', 'consent' => '1']));
nlok($e['code'] === 500 && $e['json'] === ['state' => 'errore'], 'cartella non disponibile');

// UTM automatici sui link al sito (TPS SEO Manager li riconosce come canale Email, campagna per campagna)
nlok(TpsNewsletter::campaignSlug('', 'Ricette di Natale: turdilli!', '2026-12-05') === '2026-12-05-ricette-di-natale-turdilli', 'nome campagna');
$u = TpsNewsletter::withUtm('<a href="https://www.upakk.com/ricette/turdilli/#passo-2">x</a> <a href="https://upakk.com/?a=1">y</a> <a href="https://altro.it/">z</a> <a href="https://www.upakk.com/x?utm_source=fb">w</a>', 'www.upakk.com', 'natale');
nlok(str_contains($u, 'href="https://www.upakk.com/ricette/turdilli/?utm_source=newsletter&amp;utm_medium=email&amp;utm_campaign=natale#passo-2"') && str_contains($u, '/?a=1&amp;utm_source=newsletter') && str_contains($u, 'href="https://altro.it/"') && str_contains($u, 'x?utm_source=fb"'), 'UTM sui link del sito: ' . $u);

// Testata: logo PNG https collegato al sito; senza logo (o con un URL non valido) resta il nome del marchio
$withLogo = new TpsNewsletter(['logo' => 'https://www.upakk.com/brand/upakk-logo-email.png', 'logo_width' => 160, 'brand' => 'uPakk'] + $cfg, $mailer);
$lh = $withLogo->layout('it', '<p>x</p>', 'f');
nlok(str_contains($lh, '<img src="https://www.upakk.com/brand/upakk-logo-email.png" alt="uPakk" width="160"') && str_contains($lh, '<a href="' . $cfg['base'] . '/"'), 'logo nella testata');
nlok(!str_contains((new TpsNewsletter(['brand' => 'uPakk'] + $cfg, $mailer))->layout('it', '', 'f'), '<img'), 'senza logo: testo');
nlok(!str_contains((new TpsNewsletter(['logo' => 'http://x.it/a.svg"><script>'] + $cfg, $mailer))->layout('it', '', 'f'), '<img'), 'logo non valido ignorato');

foreach (glob($dir . '/*') as $f) unlink($f); rmdir($dir);
echo "newsletter OK\n";
