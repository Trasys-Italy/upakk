<?php
declare(strict_types=1);
// Comandi di pubblicazione del Core (TpsContentCli) e ponte dai Markdown: tabelle preparate dal Core, primo allineamento, ripetizione,
// contenuto modificato nell'editor mai sovrascritto, nuovo articolo dai Markdown, export identico ai Markdown.
require __DIR__ . '/../backend/content/content-core.php';
set_error_handler(static function (int $no, string $msg, string $file, int $line): never { throw new ErrorException($msg, 0, $no, $file, $line); });
function ok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }
$root = dirname(__DIR__);
$schemas = $root . '/backend/content-schemas';
$priv = sys_get_temp_dir() . '/tps-ce-cli-' . bin2hex(random_bytes(4)); mkdir($priv, 0700);
exec('cd ' . escapeshellarg($root) . ' && node scripts/content-export-md.mjs --out ' . escapeshellarg($priv . '/md.json') . ' 2>&1', $o, $rc);
ok($rc === 0, 'export dai Markdown: ' . implode(' ', $o));
$md = json_decode((string)file_get_contents($priv . '/md.json'), true);
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$table = static fn(string $n): string => 'twc_p_tps_content_editor_' . $n;
try {
    // Database senza tabelle: le prepara il Core (nessuno stato "NON CONFIGURATO" come col plugin).
    $first = TpsContentCli::run($pdo, $priv, $schemas, 'export');
    ok(end($first) === 'ESITO: OK' && $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name LIKE 'twc_p_tps_content_editor_%'")->fetchColumn() == 7, 'tabelle create dal Core: ' . implode(' | ', $first));
    $pdo->exec('DELETE FROM twc_p_tps_content_editor_content');
    ok(TpsContentCli::run($pdo, $priv, $schemas, 'boh') === ['ESITO: ERRORE comando sconosciuto'], 'comando sconosciuto');

    // Primo allineamento: database vuoto → tutto importato, export = Markdown
    copy($priv . '/md.json', $priv . '/content-sync.json');
    $out = TpsContentCli::run($pdo, $priv, $schemas, 'sync');
    ok(end($out) === 'ESITO: OK' && str_contains($out[0], '85 nuovi') && !is_file($priv . '/content-sync.json'), 'primo allineamento: ' . implode(' | ', $out));
    $exp = json_decode((string)file_get_contents($priv . '/content-export.json'), true);
    ok($exp['checksum'] === $md['checksum'] && (fileperms($priv . '/content-export.json') & 0777) === 0600, 'export = Markdown, file privato');
    copy($priv . '/md.json', $priv . '/content-sync.json');
    ok(str_contains(TpsContentCli::run($pdo, $priv, $schemas, 'sync')[0], '0 nuovi, 0 aggiornati, 85 invariati'), 'ripetizione senza modifiche');

    // Modifica nell'editor: il Markdown non la sovrascrive mai
    $s = new TpsContentStore($pdo, $table, $schemas, json_decode((string)file_get_contents($schemas . '/types.json'), true)['types']);
    $s->setLanguages('it', ['en', 'pl']);
    $s->saveSeo('ricette', 'fileja-alla-nduja', ['description' => 'Descrizione scritta nell\'editor dalla redazione, più vicina a ciò che cercano i lettori.'], 'antonio');
    $m2 = $md;
    foreach ($m2['collections']['ricette'] as &$e) if ($e['id'] === 'fileja-alla-nduja') $e['data']['description'] = 'Descrizione cambiata nel Markdown, che non deve prevalere sull\'editor.';
    unset($e);
    // ...e un articolo nuovo arriva dai Markdown (attività programmata non ancora passata all'API)
    $m2['collections']['calabria'][] = ['id' => 'la-varia-di-palmi', 'data' => ['title' => 'La Varia di Palmi', 'description' => 'La festa della Varia di Palmi: storia e significato della macchina votiva portata a spalla.', 'sezione' => 'tradizioni', 'published' => '2026-12-09', 'correlate' => []], 'body' => 'Testo.', 'source_hash' => str_repeat('b', 64)];
    $m2['checksum'] = hash('sha256', TpsContentStore::canonical($m2['collections']));
    file_put_contents($priv . '/content-sync.json', json_encode($m2));
    $out = TpsContentCli::run($pdo, $priv, $schemas, 'sync');
    ok(end($out) === 'ESITO: OK' && str_contains($out[0], '1 nuovi, 0 aggiornati') && in_array("protetto (modificato nell'editor, Markdown ignorato): ricette/fileja-alla-nduja", $out, true), 'ponte: nuovo importato, modifica dell\'editor protetta: ' . implode(' | ', $out));
    ok(str_starts_with($s->get('ricette', 'fileja-alla-nduja')['data']['description'], 'Descrizione scritta nell\'editor'), 'testo dell\'editor conservato');
    ok($s->get('calabria', 'la-varia-di-palmi') !== null, 'articolo nuovo dai Markdown');

    // Un Markdown cambiato su un contenuto mai toccato nell'editor si aggiorna
    $m3 = $md;
    $m3['collections']['dispensa'][0]['data']['description'] .= ' Aggiornata.';
    $m3['checksum'] = hash('sha256', TpsContentStore::canonical($m3['collections']));
    file_put_contents($priv . '/content-sync.json', json_encode($m3));
    ok(str_contains(TpsContentCli::run($pdo, $priv, $schemas, 'sync')[0], '0 nuovi, 1 aggiornati'), 'Markdown aggiornato su contenuto mai modificato nell\'editor');

    // Markdown non valido: nessuna modifica
    $m4 = $md; $m4['collections']['ricette'][0]['data']['persone'] = 99; $m4['checksum'] = hash('sha256', TpsContentStore::canonical($m4['collections']));
    file_put_contents($priv . '/content-sync.json', json_encode($m4));
    $out = TpsContentCli::run($pdo, $priv, $schemas, 'sync');
    ok(str_starts_with(end($out), 'ESITO: ERRORE contenuti dei Markdown non validi'), 'Markdown non valido: errore');
    // Richieste dell'editor (Claude, SEO Autopilot): una transazione, un errore = nessuna modifica
    $apply = function (array $req) use ($pdo, $priv, $schemas): array { file_put_contents($priv . '/content-request.json', json_encode($req)); return TpsContentCli::run($pdo, $priv, $schemas, 'apply'); };
    $art = ['title' => 'Il bergamotto di Reggio', 'description' => 'Il bergamotto della costa reggina: storia, profumo e usi in cucina di un agrume che cresce quasi solo qui.', 'sezione' => 'luoghi', 'published' => '2026-12-06', 'draft' => true, 'correlate' => []];
    $out = $apply(['author' => 'claude', 'publish' => true, 'ops' => [
        ['op' => 'save', 'type' => 'calabria', 'slug' => 'bergamotto-di-reggio', 'data' => $art, 'body' => "## Un agrume raro\n\nTesto.", 'status' => 'scheduled', 'publish_at' => '2026-12-06 07:00'],
        ['op' => 'translation', 'type' => 'calabria', 'slug' => 'bergamotto-di-reggio', 'lang' => 'en', 'data' => ['title' => 'Bergamot from Reggio', 'description' => 'Bergamot from the Reggio coast: history, scent and kitchen uses of a citrus that grows almost only here.'], 'body' => 'Text.'],
        ['op' => 'translation', 'type' => 'calabria', 'slug' => 'bergamotto-di-reggio', 'lang' => 'pl', 'data' => ['title' => 'Bergamota z Reggio', 'description' => 'Bergamota z wybrzeża Reggio: historia, zapach i zastosowanie w kuchni owocu, który rośnie prawie tylko tutaj.'], 'body' => 'Tekst.'],
    ]]);
    ok(end($out) === 'ESITO: OK' && $out[0] === 'op 0 save calabria/bergamotto-di-reggio: created' && str_contains($out[1], '[en]: created'), 'Claude: articolo programmato con traduzioni: ' . implode(' | ', $out));
    ok(array_values(array_filter($s->translationStatus('calabria'), fn($x) => $x['slug'] === 'bergamotto-di-reggio' && $x['lang'] === 'pl'))[0]['state'] === 'aggiornata', 'traduzione di Claude aggiornata');
    ok($s->get('calabria', 'bergamotto-di-reggio')['updated_by'] === 'claude' && $s->history('calabria', 'bergamotto-di-reggio')[0]['author'] === 'claude', 'firmato claude');
    $out = $apply(['author' => 'autopilot', 'ops' => [
        ['op' => 'seo', 'type' => 'ricette', 'slug' => 'fileja-alla-nduja', 'fields' => ['title' => 'Fileja alla \'nduja: la pasta vibonese col piccante']],
        ['op' => 'observe', 'type' => 'ricette', 'slug' => 'fileja-alla-nduja', 'lang' => 'it', 'kind' => 'ranking', 'source' => 'openseo', 'on' => '2026-12-04', 'metrics' => ['query' => 'fileja nduja', 'position' => 9.5]],
    ]]);
    ok(end($out) === 'ESITO: OK' && str_contains($out[0], 'seo ricette/fileja-alla-nduja: updated') && str_contains(end($out), 'OK'), 'SEO Autopilot: titolo e osservazione');
    ok(str_contains($out[2], 'modificati nell\'editor'), 'export con conteggio delle modifiche dell\'editor');
    $before = $s->export()['checksum'];
    $out = $apply(['author' => 'autopilot', 'ops' => [['op' => 'observe', 'type' => 'ricette', 'slug' => 'fileja-alla-nduja', 'lang' => 'it', 'kind' => 'ranking', 'source' => 'openseo', 'on' => '2026-12-05', 'metrics' => ['position' => 8.0]], ['op' => 'save', 'type' => 'ricette', 'slug' => 'fileja-alla-nduja', 'data' => [], 'body' => '']]]);
    ok(str_contains(end($out), 'non consentita a SEO Autopilot') && count($s->seoReport('ricette', 'fileja-alla-nduja')) === 1, 'autopilot fuori dai suoi permessi: nessuna modifica (anche l\'osservazione)');
    $out = $apply(['author' => 'claude', 'ops' => [['op' => 'seo', 'type' => 'ricette', 'slug' => 'fileja-alla-nduja', 'fields' => ['description' => 'Valida e abbastanza lunga per la pagina della ricetta.']], ['op' => 'save', 'type' => 'ricette', 'slug' => 'fileja-alla-nduja', 'data' => ['title' => 'x'], 'body' => '']]]);
    ok(str_starts_with(end($out), 'ESITO: ERRORE richiesta non valida') && $s->export()['checksum'] === $before, 'richiesta con un errore: niente applicato');
    // redirect 301 a mano (doppione eliminato senza "pagina che resta", 404 segnalato dal SEO Manager)
    $out = $apply(['author' => 'claude', 'ops' => [['op' => 'redirect', 'type' => 'ricette', 'from' => 'pasta-doppione-sparito', 'to' => 'fileja-alla-nduja']]]);
    ok(end($out) === 'ESITO: OK' && str_contains($out[0], 'redirect ricette/pasta-doppione-sparito: redirect 301 pasta-doppione-sparito → fileja-alla-nduja')
        && in_array(['type' => 'ricette', 'lang' => '', 'from' => 'pasta-doppione-sparito', 'to' => 'fileja-alla-nduja'], $s->redirects(), true), 'redirect a mano: ' . implode(' | ', $out));
    foreach ([['from' => 'fileja-alla-nduja', 'to' => 'fileja-alla-nduja'], ['from' => 'x-y', 'to' => 'non-esiste'], ['from' => 'Maiuscole', 'to' => 'fileja-alla-nduja'], ['from' => 'bergamotto-di-reggio', 'to' => 'fileja-alla-nduja', 'type' => 'calabria']] as $bad) {
        $before = $s->export()['checksum'];
        $out = $apply(['author' => 'claude', 'ops' => [['op' => 'redirect', 'type' => $bad['type'] ?? 'ricette'] + $bad]]);
        ok(str_starts_with(end($out), 'ESITO: ERRORE'), 'redirect rifiutato: ' . json_encode($bad));
    }
    $out = $apply(['author' => 'autopilot', 'ops' => [['op' => 'redirect', 'type' => 'ricette', 'from' => 'a-b', 'to' => 'fileja-alla-nduja']]]);
    ok(str_contains(end($out), 'non consentita a SEO Autopilot'), 'autopilot non crea redirect');
    ok(str_contains(implode('|', $apply(['author' => 'antonio', 'ops' => [['op' => 'observe']]])), 'autore non ammesso'), 'autore sconosciuto');
    ok(TpsContentCli::run($pdo, $priv, $schemas, 'apply') === ['ESITO: ERRORE nessuna richiesta'], 'nessuna richiesta');
    // Transazione chiusa a metà (commit implicito di un DDL su MySQL): errore esplicito, non "There is no active transaction"
    try { $s->transaction(function () use ($pdo) { $pdo->commit(); }); $msg = ''; } catch (RuntimeException $e) { $msg = $e->getMessage(); }
    ok(str_contains($msg, 'commit implicito') && !$pdo->inTransaction(), 'transazione chiusa a metà: errore chiaro ' . $msg);
    // track: parole chiave nella dashboard del SEO Manager (stesso database, stessa transazione)
    $seoDir = $root . '/tps/plugins/tps-seo-manager';
    foreach (['TpsSeoDb' => 'Db.php', 'TpsSeoAccessLog' => 'AccessLog.php', 'TpsSeoGsc' => 'SearchConsole.php', 'TpsSeoGa4' => 'Ga4.php', 'TpsSeoHealth' => 'SiteHealth.php', 'TpsSeoBing' => 'Providers.php', 'TpsSeoManager' => 'Manager.php', 'TpsSeoReport' => 'Report.php'] as $class => $file) if (!class_exists($class, false)) require_once $seoDir . '/src/' . $file;
    $seoT = static fn(string $n): string => 'twc_p_tps_seo_manager_' . $n;
    TpsSeoDb::migrate1($pdo, $seoT);
    mkdir($priv . '/seo', 0700);
    $seoM = new TpsSeoManager(new TpsSeoDb($pdo, $seoT), $priv . '/seo', $seoDir);
    $svc = static fn(string $n): mixed => $n === 'seo.keywords' ? ['track' => fn(array $k, string $t, string $a): array => $seoM->trackKeywords($k, $t, $a)] : null;
    $applyS = function (array $req) use ($pdo, $priv, $schemas, $svc): array { file_put_contents($priv . '/content-request.json', json_encode($req)); return TpsContentCli::run($pdo, $priv, $schemas, 'apply', $svc); };
    $kw = fn(): array => array_column($pdo->query('SELECT keyword, target, created_by FROM ' . $seoT('keywords') . ' ORDER BY keyword')->fetchAll(PDO::FETCH_ASSOC), null, 'keyword');
    $out = $applyS(['author' => 'claude', 'ops' => [
        ['op' => 'seo', 'type' => 'ricette', 'slug' => 'fileja-alla-nduja', 'fields' => ['description' => 'Fileja alla \'nduja: la pasta fatta a mano di Vibo con il salume piccante spalmabile, ricetta passo passo.']],
        ['op' => 'track', 'type' => 'ricette', 'slug' => 'fileja-alla-nduja', 'keywords' => ['Fileja alla  Nduja', 'ricetta fileja', 'fileja alla nduja'], 'target' => '/ricette/fileja-alla-nduja/'],
    ]]);
    ok(end($out) === 'ESITO: OK' && str_contains($out[1], 'op 1 track ricette/fileja-alla-nduja: 2 aggiunte, 0 collegate alla pagina, 0 già seguite'), 'track con seo: ' . implode(' | ', $out));
    ok(($kw()['fileja alla nduja']['target'] ?? '') === '/ricette/fileja-alla-nduja/' && $kw()['ricetta fileja']['created_by'] === 'claude', 'parole normalizzate, pagina e autore');
    $pdo->exec("INSERT INTO " . $seoT('keywords') . " (keyword, target, created_at, created_by) VALUES ('nduja', '', '2026-12-01 10:00:00', 'antonio')");
    $out = $applyS(['author' => 'claude', 'ops' => [['op' => 'track', 'keywords' => ['nduja', 'ricetta fileja', 'pasta calabrese'], 'target' => '/dispensa/nduja/']]]);
    ok(end($out) === 'ESITO: OK' && str_contains($out[0], 'op 0 track /dispensa/nduja/: 1 aggiunte, 1 collegate alla pagina, 0 già seguite, 1 in conflitto (già seguite per un\'altra pagina: ricetta fileja → /ricette/fileja-alla-nduja/)'), 'track: collega, conflitto: ' . implode(' | ', $out));
    ok($kw()['nduja']['target'] === '/dispensa/nduja/' && $kw()['ricetta fileja']['target'] === '/ricette/fileja-alla-nduja/', 'conflitto non cambia la pagina già assegnata');
    $before = $s->export()['checksum']; $n0 = count($kw());
    $out = $applyS(['author' => 'claude', 'ops' => [['op' => 'track', 'keywords' => ['peperoncino'], 'target' => '/ricette/x/'], ['op' => 'seo', 'type' => 'ricette', 'slug' => 'non-esiste-proprio', 'fields' => ['title' => 'x']]]]);
    ok(str_starts_with(end($out), 'ESITO: ERRORE') && count($kw()) === $n0 && $s->export()['checksum'] === $before, 'errore nella richiesta: nessuna parola aggiunta (stessa transazione)');
    foreach ([['keywords' => [], 'target' => '/a/'], ['keywords' => ['x'], 'target' => 'ricette/x'], ['keywords' => ['x'], 'target' => 'https://www.upakk.com/x/'], ['keywords' => [str_repeat('a', 151)], 'target' => '/a/'], ['keywords' => array_fill(0, 51, 'x'), 'target' => '/a/'], ['keywords' => 'x', 'target' => '/a/']] as $bad) {
        $o2 = $applyS(['author' => 'claude', 'ops' => [['op' => 'track'] + $bad]]);
        ok(str_starts_with(end($o2), 'ESITO: ERRORE richiesta non valida: track'), 'track rifiutato: ' . json_encode($bad) . ' ' . end($o2));
    }
    $o2 = $applyS(['author' => 'autopilot', 'ops' => [['op' => 'track', 'keywords' => ['x'], 'target' => '/a/']]]);
    ok(str_contains(end($o2), 'non consentita a SEO Autopilot'), 'autopilot non segue parole');
    $out = $apply(['author' => 'claude', 'ops' => [['op' => 'track', 'keywords' => ['liquirizia'], 'target' => '/dispensa/liquirizia/']]]);
    ok(end($out) === 'ESITO: OK' && str_contains($out[0], 'saltata: SEO Manager non attivo, 1 parole non registrate') && !isset($kw()['liquirizia']), 'senza SEO Manager: saltata e segnalata');
    // seed (staging): contenuti di produzione copiati, file tolto; senza file = errore
    $pdo2 = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    copy($priv . '/md.json', $priv . '/content-seed.json');
    $seed = TpsContentCli::run($pdo2, $priv, $schemas, 'seed');
    ok(end($seed) === 'ESITO: OK' && str_contains($seed[0], 'nuovi') && !is_file($priv . '/content-seed.json') && (int)$pdo2->query('SELECT COUNT(*) FROM twc_p_tps_content_editor_content')->fetchColumn() > 20, 'seed dello staging: ' . implode(' | ', $seed));
    ok(TpsContentCli::run($pdo2, $priv, $schemas, 'seed') === ['ESITO: ERRORE nessun contenuto da copiare'], 'seed senza file');
    echo "Contenuti del Core, comandi di pubblicazione: OK\n";
} finally { exec('rm -rf ' . escapeshellarg($priv)); }
