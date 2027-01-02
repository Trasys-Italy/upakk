<?php
declare(strict_types=1);
/**
 * TPS Core — contenuti del sito (editor integrato nel Core dal 04/12/2026, regole TPS v1.2).
 *
 * L'archivio dei contenuti fa parte del Core: «TPS senza editor non può esistere». Sostituisce il plugin
 * tps-content-editor 1.0 (ritirato): stessa logica (TpsContentStore, TpsContentSchema, TpsContentCli), stesse tabelle
 * e stessi dati, nessuna migrazione dei dati.
 *
 * Tabelle: prefisso storico `twc_p_tps_content_editor_` (era il prefisso del plugin). Restano con questo nome per non
 * spostare dati in produzione; appartengono ora al Core. Un'eventuale rinomina sarà un intervento separato e controllato.
 *
 * Configurazione del progetto: backend/content-schemas/ (types.json, <tipo>.schema.json, translations.schema.json,
 * photos.json generato in pubblicazione con le foto del manifesto). File caricati: <sito>/media/.
 * Dati privati: <privato>/content/ (publish-request.json, letto dal workflow di pubblicazione del progetto).
 */
require_once dirname(__DIR__) . '/image-variants.php';
require_once __DIR__ . '/content-schema.php';
require_once __DIR__ . '/content-store.php';
require_once __DIR__ . '/content-body.php';
require_once __DIR__ . '/content-cli.php';
require_once __DIR__ . '/content-publish.php';
require_once __DIR__ . '/content-promote.php';
require_once __DIR__ . '/content-search.php';

const TPS_CONTENT_TABLE_PREFIX = 'twc_p_tps_content_editor_';

function contentSchemaDir(): string { return dirname(__DIR__) . '/content-schemas'; }
function contentMediaDir(): string { return dirname(__DIR__, 2) . '/media'; }

/** Sezioni del sito spostate (backend/site.php, "moved_sections": vecchia directory => nuova), es. ['guide' => 'blog']. */
function contentMovedSections(): array
{
    $site = require dirname(__DIR__) . '/site.php';
    return array_filter(is_array($site['moved_sections'] ?? null) ? $site['moved_sections'] : [], 'is_string');
}

/** @return array{types:list<string>,languages:array{source:string,targets:list<string>},labels:array<string,string>,translated_slugs:list<string>,build_redirects:list<string>,core_pages:array<string,list<string>>} */
function contentConfig(?string $schemaDir = null): array
{
    $schemaDir ??= contentSchemaDir();
    $cfg = json_decode((string)@file_get_contents($schemaDir . '/types.json'), true);
    if (!is_array($cfg) || !is_array($cfg['types'] ?? null)) throw new RuntimeException('configurazione dei tipi mancante (content-schemas/types.json)');
    $l = is_array($cfg['languages'] ?? null) ? $cfg['languages'] : [];
    return [
        'types' => array_values(array_filter($cfg['types'], 'is_string')),
        'languages' => ['source' => (string)($l['source'] ?? 'it'), 'targets' => array_values(array_filter((array)($l['targets'] ?? []), 'is_string'))],
        'labels' => array_filter((array)($cfg['labels'] ?? []), 'is_string'),
        // tipi con indirizzo tradotto per lingua; tipi i cui 301 li scrive la build del sito
        'translated_slugs' => array_values(array_filter((array)($cfg['translated_slugs'] ?? []), 'is_string')),
        'build_redirects' => array_values(array_filter((array)($cfg['build_redirects'] ?? []), 'is_string')),
        // tipi le cui pagine le scrive il Core (fase 2), per ambiente: {"staging": [...], "production": [...]}
        'core_pages' => array_map(fn($l) => array_values(array_filter((array)$l, 'is_string')), array_intersect_key(is_array($cfg['core_pages'] ?? null) ? $cfg['core_pages'] : [], ['staging' => 1, 'production' => 1])),
    ];
}

function contentTable(string $name): string { return TPS_CONTENT_TABLE_PREFIX . $name; }

/** Tabelle dei contenuti: idempotente (CREATE IF NOT EXISTS, colonne aggiunte solo se mancano). */
function contentMigrate(PDO $pdo): void
{
    static $done = [];
    $k = spl_object_id($pdo);
    if (isset($done[$k])) return;
    TpsContentStore::migrate1($pdo, 'contentTable');
    TpsContentStore::migrate2($pdo, 'contentTable');
    TpsContentStore::migrate3($pdo, 'contentTable');
    TpsContentStore::migrate4($pdo, 'contentTable');
    $done[$k] = true;
}

function contentStore(PDO $pdo, ?string $schemaDir = null, ?string $mediaDir = null): TpsContentStore
{
    $schemaDir ??= contentSchemaDir();
    $cfg = contentConfig($schemaDir);
    contentMigrate($pdo);
    $s = new TpsContentStore($pdo, 'contentTable', $schemaDir, $cfg['types']);
    $s->setLanguages($cfg['languages']['source'], $cfg['languages']['targets']);
    $s->setMediaRoot($mediaDir ?? contentMediaDir());
    return $s;
}

/** Cartella privata dei contenuti (0700). */
function contentDataDir(string $privateDir): string
{
    $d = rtrim($privateDir, '/') . '/content';
    if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) throw new RuntimeException('cartella privata dei contenuti');
    return $d;
}

/**
 * Chiede la ripubblicazione del sito: <privato>/content/publish-request.json ({"at","by","live"}). Il workflow del
 * progetto la legge ogni pochi minuti, la cancella e pubblica (live = www, altrimenti solo l'anteprima sullo staging).
 * Fase 1 dell'editor nel Core: la pagina si genera ancora con la build Astro; dalla fase 2 la genera il Core.
 */
function contentRequestPublish(string $privateDir, string $by, bool $live): void
{
    $f = contentDataDir($privateDir) . '/publish-request.json';
    $old = contentPublishRequest($privateDir) ?? [];
    $req = ['at' => gmdate('Y-m-d H:i:s'), 'by' => $by, 'live' => $live || !empty($old['live'])];
    $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, json_encode($req)) !== false) { @chmod($tmp, 0600); @rename($tmp, $f); }
}

function contentPublishRequest(string $privateDir): ?array
{
    $f = rtrim($privateDir, '/') . '/content/publish-request.json';
    if (!is_file($f) || is_link($f)) return null;
    $r = json_decode((string)file_get_contents($f), true);
    return is_array($r) ? $r : null;
}

/** Scrittore delle pagine del Core, o null (nessun modello, tipi spenti o modelli illeggibili: resta GitHub). */
function contentPagesOrNull(TpsContentStore $store): ?TpsPagePublisher
{
    try { return contentPagePublisher($store); }
    catch (Throwable $e) { error_log('TPS pagine: modelli non utilizzabili: ' . $e->getMessage()); return null; }
}

/**
 * Cron orario del Core: pubblica i contenuti programmati scaduti. Le pagine dei tipi gestiti dal Core si scrivono subito;
 * per gli altri (o se la scrittura fallisce) si chiede la ripubblicazione via GitHub.
 */
function contentCron(PDO $pdo, string $privateDir): string
{
    TpsImageVariants::configure($privateDir);
    $store = contentStore($pdo);
    $due = $store->publishDue();
    $pages = $due ? contentPagesOrNull($store) : null;
    $github = false;
    foreach ($due as $key) {
        [$type, $slug] = explode('/', $key, 2);
        if (!$pages?->handles($type)) { $github = true; continue; }
        try { $pages->publish($type, $slug); }
        catch (Throwable $e) { error_log("TPS pagine $key: " . $e->getMessage()); $github = true; }
    }
    if ($github) contentRequestPublish($privateDir, 'programmazione', true);
    // Richiesta ancora in attesa di GitHub (che avvia i controlli programmati anche con ore di ritardo): i tipi del Core si
    // riallineano da qui, così una scrittura fallita al momento della pubblicazione si ripara entro un'ora.
    if (contentPublishRequest($privateDir) && ($pages ??= contentPagesOrNull($store))) {
        try { $pages->publishAll(); } catch (Throwable $e) { error_log('TPS pagine, riallineamento: ' . $e->getMessage()); }
    }
    return $due ? 'contenuti programmati pubblicati: ' . implode(', ', array_slice($due, 0, 10)) : 'nessun contenuto programmato in scadenza';
}
