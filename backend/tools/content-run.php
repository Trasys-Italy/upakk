<?php
declare(strict_types=1);
// TPS Core, contenuti da riga di comando (avviato dai workflow di pubblicazione tramite cPanel, scripts/cpanel-run-once.sh).
//   php content-run.php sync     importa <privato>/content-sync.json (ponte dai Markdown) e scrive l'export
//   php content-run.php export   scrive <privato>/content-export.json, sorgente della build del sito
//   php content-run.php apply    applica <privato>/content-request.json (Claude, SEO Autopilot) e scrive l'export;
//                                l'operazione track usa il servizio seo.keywords del plugin TPS SEO Manager, se acceso
//   php content-run.php seed --env=staging   copia i contenuti di produzione nel database dello staging (editor di prova)
//   php content-run.php pages [--env=staging]  riscrive le pagine dei tipi pubblicati dal Core (fase 2), dopo ogni deploy
//   php content-run.php search [--env=staging] ricostruisce l'indice della ricerca da tutte le pagine del sito, dopo ogni deploy
//   php content-run.php htaccess [--env=staging] inserisce nel .htaccess del sito i redirect 301 della build, dopo ogni deploy
//   php content-run.php slugs [--apply] [--set=tipo/slug/lingua=indirizzo …]  indirizzi tradotti mancanti (articoli, dispensa): elenco proposto; --apply li salva con i 301
// Ambiente production salvo --env=staging (seed e pages): i contenuti del portale vivono in produzione.
// Dal 04/12/2026 l'archivio fa parte del Core (backend/content/): il plugin tps-content-editor è ritirato.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../site-config.php';
echo gmdate('c') . ' contenuti ' . ($argv[1] ?? '') . "\n";
try {
    require __DIR__ . '/../content/content-core.php';
    $env = in_array('--env=staging', $argv, true) ? 'staging' : 'production';
    if ($env === 'staging' && !in_array($argv[1] ?? '', ['seed', 'pages', 'search', 'htaccess'], true)) { echo "ESITO: ERRORE sullo staging sono ammessi solo seed, pages e search\n"; exit(1); }
    $dir = webCorePrivateDir($env);
    TpsImageVariants::configure($dir); // varianti delle foto nell'export, se il plugin che le crea è acceso
    if (!is_file($dir . '/config.php')) { echo "ESITO: NON CONFIGURATO configurazione privata mancante\n"; exit(3); }
    $pdo = webCorePdo(webCoreDatabaseConfig(require $dir . '/config.php', $env));
    if (($argv[1] ?? '') === 'htaccess') {
        // blocco dei redirect 301 della build (backend/content-schemas/redirects-build.txt) nel .htaccess del sito
        // più le sezioni spostate del sito ("moved_sections" in backend/site.php): regola generale, vale anche per gli articoli futuri
        $n = TpsPagePublisher::buildRedirects(contentSiteRoot(), contentSchemaDir() . '/redirects-build.txt', TpsPagePublisher::movedRules(contentMovedSections(), contentConfig()['languages']['targets']));
        echo "ESITO: OK redirect 301 della build nel .htaccess: $n\n";
        exit(0);
    }
    if (($argv[1] ?? '') === 'search') {
        $n = (new TpsSearch($pdo))->reindex(contentSiteRoot(), $env === 'production');
        echo "ESITO: OK indice della ricerca: $n pagine\n";
        exit(0);
    }
    if (($argv[1] ?? '') === 'pages') {
        // Dopo il deploy: il sito appena copiato può non avere le pagine salvate durante la build, né il blocco dei redirect.
        $pages = contentPagePublisher(contentStore($pdo));
        if (!$pages) { echo "ESITO: OK nessun tipo pubblicato dal Core in questo ambiente\n"; exit(0); }
        $log = $pages->publishAll();
        echo 'ESITO: OK pagine del Core (' . implode(', ', $pages->types()) . '): ' . count($log['written']) . ' scritte, ' . count($log['removed']) . " tolte\n";
        exit(0);
    }
    if (($argv[1] ?? '') === 'slugs') {
        require_once __DIR__ . '/../content/editor-http.php';
        $store = contentStore($pdo);
        $ed = new TpsContentEditor($store, contentConfig(), new TpsContentMedia($store, contentMediaDir()), ['id' => 0, 'username' => 'tps-indirizzi', 'can' => static fn(string $p): bool => true], $dir, contentManifestPhotos());
        $apply = in_array('--apply', $argv, true);
        $over = [];
        foreach ($argv as $a) if (preg_match('~^--set=([a-z]+/[a-z0-9-]+/[a-z]{2})=([a-z0-9-]+)$~D', $a, $m)) $over[$m[1]] = $m[2];
        $list = $ed->fillTranslatedSlugs($apply, $over);
        foreach ($list as $x) echo "{$x['type']}\t{$x['lang']}\t{$x['slug']}\t" . ($x['proposed'] === $x['slug'] ? '(resta uguale)' : $x['proposed']) . "\t{$x['title']}\n";
        echo 'ESITO: OK ' . count($list) . ' traduzioni senza indirizzo proprio' . ($apply ? ', indirizzi salvati con i redirect 301 e pubblicazione richiesta' : ' (solo elenco, nulla salvato)') . "\n";
        exit(0);
    }
    // apply: servizi dei plugin accesi (seo.keywords per l'operazione "track"), sullo stesso database della richiesta
    $services = null;
    if (($argv[1] ?? '') === 'apply') {
        require_once __DIR__ . '/../plugin-runtime.php';
        try {
            $rt = new TwcRuntime($dir, dirname(__DIR__) . '/plugins', $pdo, (string)webCoreSiteDefinition()['version']);
            foreach ($rt->boot() as $pid => $why) echo "plugin $pid: $why\n";
            // Servizi risolti PRIMA della transazione della richiesta: la loro inizializzazione può eseguire CREATE/ALTER,
            // che su MySQL chiudono la transazione con un commit implicito (incidente del 22/12/2026, lotto 1 SEO).
            $resolved = [];
            foreach (['seo.keywords'] as $name) { try { $resolved[$name] = $rt->resolve($name); } catch (Throwable $e) { echo "servizio $name non disponibile (" . get_class($e) . ")\n"; } }
            $services = static fn(string $name): mixed => $resolved[$name] ?? null;
        } catch (Throwable $e) { echo 'plugin non disponibili (' . get_class($e) . "): le operazioni track saranno saltate\n"; }
    }
    $lines = TpsContentCli::run($pdo, $dir, __DIR__ . '/../content-schemas', (string)($argv[1] ?? ''), $services);
    echo implode("\n", $lines) . "\n";
    exit(str_starts_with(end($lines), 'ESITO: OK') ? 0 : 1);
} catch (Throwable $e) { echo 'ESITO: ERRORE ' . get_class($e) . "\n"; exit(1); }
