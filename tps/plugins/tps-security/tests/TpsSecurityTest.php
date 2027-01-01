<?php
declare(strict_types=1);
// Test del plugin TPS Security (eseguiti in CI da scripts/test-php.sh). Nessuna chiamata di rete: Cloudflare è simulato.
require __DIR__ . '/../src/TpsSecurity.php';
require __DIR__ . '/../src/admin.php';
function ok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }
function throws(callable $f, string $why): void { try { $f(); } catch (Throwable) { return; } throw new RuntimeException('FAIL (nessuna eccezione): ' . $why); }
function install(): string {
    $d = sys_get_temp_dir() . '/tps-sec-' . bin2hex(random_bytes(5)); mkdir($d, 0700);
    file_put_contents($d . '/app.key', base64_encode(random_bytes(32))); chmod($d . '/app.key', 0600);
    return realpath($d);
}
function cleanup(string $d): void { foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) if (is_file($f)) unlink($f); rmdir($d); }

// Cloudflare simulato: token "good-*" valido, hostname/action configurabili; registra le richieste.
$cf = ['host' => 'www.upakk.com', 'action' => null, 'down' => false, 'seen' => [], 'calls' => 0];
$http = function (string $url, array $f) use (&$cf): array {
    $cf['calls']++;
    if ($cf['down']) throw new RuntimeException('rete');
    if ($url !== TpsSecurity::VERIFY_URL) return ['status' => 404, 'body' => ''];
    if (!str_starts_with($f['secret'], '0x4')) return ['status' => 200, 'body' => json_encode(['success' => false, 'error-codes' => ['invalid-input-secret']])];
    if (isset($cf['seen'][$f['response']])) return ['status' => 200, 'body' => json_encode(['success' => false, 'error-codes' => ['timeout-or-duplicate']])];
    $cf['seen'][$f['response']] = true;
    if (!str_starts_with($f['response'], 'good-')) return ['status' => 200, 'body' => json_encode(['success' => false, 'error-codes' => ['invalid-input-response']])];
    ok(preg_match('/^[0-9a-f-]{36}$/', $f['idempotency_key']) === 1, 'idempotency key');
    return ['status' => 200, 'body' => json_encode(['success' => true, 'hostname' => $cf['host'], 'action' => $cf['action'] ?? 'tps_security_test'])];
};
$SITE = '0x4AAAAAAAB_cdEfGhIjKlMn'; $SECRET = '0x4AAAAAAAB_cdEfGhIjKlMnOpQrStUvWxYz012345';
$n = 0; $tok = function () use (&$n) { return 'good-' . (++$n); };

// 1. chiavi e cifratura
$dir = install();
$s = TpsSecurity::forInstall($dir, ['www.upakk.com'], $http);
ok(!$s->ready() && !$s->enabled('login') && $s->verify('login', '', '1.2.3.4')->allowed, 'senza configurazione nessun blocco');
throws(fn() => $s->saveKeys('abc', 'def', []), 'chiavi non valide');
throws(fn() => $s->saveKeys($SITE, $SECRET, ['not a domain']), 'dominio non valido');
throws(fn() => $s->verify('sconosciuto', 'x', ''), 'servizio sconosciuto');
$s->saveKeys($SITE, $SECRET, ['www.upakk.com', 'WWW.ALTRO-TEMPLATE.EXAMPLE ', 'www.upakk.com']);
$raw = file_get_contents($dir . '/tps-security.enc');
ok(!str_contains($raw, $SECRET) && (fileperms($dir . '/tps-security.enc') & 0777) === 0600, 'secret cifrata, file 0600');
ok(TpsSecurity::forInstall($dir, [], $http)->config()['secret'] === $SECRET, 'rilettura');
ok($s->domains() === ['www.upakk.com', 'www.altro-template.example'], 'domini normalizzati e senza doppioni');

// 2. attivazione solo dopo verifica riuscita
ok($s->activate(['login' => true], '', '1.2.3.4')->reason === 'missing' && !$s->enabled('login'), 'senza token nessuna attivazione');
ok($s->activate(['login' => true], 'bad-1', '1.2.3.4')->reason === 'invalid' && !$s->enabled('login'), 'token non valido');
$cf['host'] = 'evil.example';
ok($s->activate(['login' => true], $tok(), '1.2.3.4')->reason === 'hostname' && !$s->enabled('login'), 'dominio non autorizzato');
$cf['host'] = 'www.upakk.com';
ok($s->activate(['login' => true, 'smtp' => true, 'password_recovery' => true], $tok(), '1.2.3.4')->allowed, 'attivazione');
ok($s->enabled('login') && $s->enabled('smtp') && !$s->enabled('contact') && !$s->enabled('newsletter'), 'servizi singoli');

// 3. verifica lato server, action, riutilizzo
$cf['action'] = 'login';
$t = $tok();
ok($s->verify('login', $t, '203.0.113.5')->reason === 'ok', 'token valido');
$calls = $cf['calls'];
ok($s->verify('login', $t, '203.0.113.5')->reason === 'replay' && $cf['calls'] === $calls, 'riutilizzo bloccato localmente, senza chiamare Cloudflare');
ok(TpsSecurity::forInstall($dir, ['www.upakk.com'], $http)->verify('login', $t, '')->reason === 'replay', 'riutilizzo bloccato anche da un altro processo');
$cf['seen']['good-dup'] = true;
ok($s->verify('login', 'good-dup', '')->reason === 'replay', 'timeout-or-duplicate di Cloudflare = riutilizzo');
ok($s->verify('smtp', $tok(), '')->reason === 'action', 'token di un altro modulo (action) rifiutato');
$cf['action'] = 'smtp';
ok($s->verify('smtp', $tok(), '')->allowed, 'smtp');
ok($s->verify('smtp', '', '')->reason === 'missing' && !$s->verify('smtp', '', '')->allowed, 'token mancante');
ok($s->verify('contact', '', '')->reason === 'disabled' && $s->verify('contact', '', '')->allowed, 'servizio non attivo = consentito');
$cf['host'] = 'www.altro-template.example';
ok($s->verify('smtp', $tok(), '')->allowed, 'stesse credenziali su un secondo dominio autorizzato');
$cf['host'] = 'www.upakk.com';

// 4. Cloudflare non raggiungibile: login/recupero consentiti (MFA), moduli pubblici bloccati
$cf['down'] = true;
$cf['action'] = 'login';
$r = $s->verify('login', $tok(), ''); ok($r->allowed && $r->reason === 'unavailable', 'login con Cloudflare giù');
$r = $s->verify('smtp', $tok(), ''); ok(!$r->allowed && $r->reason === 'unavailable', 'smtp con Cloudflare giù');
$cf['down'] = false;

// 5. widget e chiave pubblica
$w = $s->widget('login');
ok(str_contains($w, 'data-sitekey="' . $SITE . '"') && str_contains($w, 'data-action="login"') && str_contains($w, 'challenges.cloudflare.com/turnstile/v0/api.js') && !str_contains($w, $SECRET), 'widget');
ok($s->widget('contact') === '' && $s->publicSiteKey('contact') === null && $s->publicSiteKey('smtp') === $SITE, 'widget solo per servizi attivi');
ok(str_contains($s->widget('tps_security_test'), 'data-action="tps_security_test"'), 'widget di prova del pannello');

// 6. nuove chiavi spengono le protezioni; disattivazione
$s->saveKeys($SITE, null, ['www.upakk.com']);
ok($s->enabled('login'), 'stesse chiavi (secret mantenuta): protezioni invariate');
$s->saveKeys('0x4BBBBBBBB_cdEfGhIjKlMn', $SECRET, []);
ok(!$s->enabled('login') && $s->config()['verified_at'] === '', 'chiavi nuove: protezioni spente');
ok($s->domains() === ['www.upakk.com'], 'domini vuoti = host dell\'installazione');

// 7. salvataggio unico dal pannello
$cf['action'] = null;
$one = install(); $u = TpsSecurity::forInstall($one, ['www.upakk.com'], $http);
$post = fn(array $x = []) => $x + ['site_key' => $SITE, 'secret_key' => $SECRET, 'domains' => "www.upakk.com\nwww.altro-template.example"];
$go = function (array $p) use (&$u) { return tpsSecurityAdminHandle($u, 'tps_security_save', $p, '1.2.3.4'); };
$good = fn(string $m) => !str_contains($m, 'non '); // stessa regola del registro del Core
$calls = $cf['calls'];
ok($good($go($post())) && $u->ready() && !$u->enabled('login') && $cf['calls'] === $calls, 'solo chiavi: salvate senza verifica');
ok(!$good($go($post(['service_login' => '1']))) && !$u->enabled('login') && $u->ready(), 'senza token le protezioni restano spente');
ok(!$good($go($post(['service_login' => '1', 'cf-turnstile-response' => 'bad-9']))) && !$u->enabled('login'), 'token non valido');
unlink($one . '/tps-security.enc'); $u = TpsSecurity::forInstall($one, ['www.upakk.com'], $http);
ok($good($go($post(['service_login' => '1', 'service_smtp' => '1', 'cf-turnstile-response' => $tok()]))) && $u->enabled('login') && $u->enabled('smtp') && !$u->enabled('contact'), 'chiavi nuove e servizi in un solo salvataggio');
$same = ['secret_key' => '', 'service_login' => '1'];
ok($good($go($post($same))) && $u->enabled('login') && !$u->enabled('smtp') && $u->config()['secret'] === $SECRET, 'togliere un servizio non richiede il controllo e conserva la Secret Key');
$before = $u->config();
ok(!$good($go($post(['site_key' => '0x4BBBBBBBB_cdEfGhIjKlMn', 'service_login' => '1']))) && $u->config() === $before, 'chiavi nuove non verificate: protezioni e chiavi di prima');
ok(TpsSecurity::forInstall($one, [], $http)->config() === $before, 'niente di scritto su disco');
ok(!$good($go(['domains' => 'www.altro-template.example', 'cf-turnstile-response' => $tok()] + $post($same))) && $u->enabled('login') && $u->domains() === ['www.upakk.com', 'www.altro-template.example'], 'togliere il dominio del pannello è rifiutato');
$cf['down'] = true;
ok(!$good($go($post($same + ['service_contact' => '1', 'cf-turnstile-response' => $tok()]))) && $u->enabled('login') && !$u->enabled('contact'), 'Cloudflare giù: nulla cambia');
$cf['down'] = false;
ok($good($go($post(['secret_key' => '']))) && !$u->enabled('login') && $u->ready(), 'senza spunte tutto spento, chiavi conservate');
throws(fn() => $go($post(['site_key' => 'abc'])), 'site key non valida');
throws(fn() => tpsSecurityAdminHandle($u, 'altro', [], ''), 'azione sconosciuta');
cleanup($one);

// 8. ambienti indipendenti (staging / produzione)
$stage = install();
$st = TpsSecurity::forInstall($stage, ['staging.upakk.com'], $http);
ok(!$st->ready(), 'lo staging non eredita la configurazione della produzione');
copy($dir . '/tps-security.enc', $stage . '/tps-security.enc'); chmod($stage . '/tps-security.enc', 0600);
throws(fn() => TpsSecurity::forInstall($stage, [], $http)->config(), 'configurazione di un altro ambiente illeggibile (chiave diversa)');

// 9. file privati non sicuri
chmod($dir . '/app.key', 0644);
throws(fn() => TpsSecurity::forInstall($dir, [], $http)->config(), 'app.key con permessi larghi rifiutata');
chmod($dir . '/app.key', 0600);

cleanup($dir); cleanup($stage);
echo "TPS Security " . TpsSecurity::VERSION . ": chiavi cifrate, attivazione verificata, validazione server, riutilizzo, multi-dominio, servizi singoli, indisponibilità, ambienti indipendenti, pannello — OK\n";
