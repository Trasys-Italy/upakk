<?php
declare(strict_types=1);
/**
 * TPS Image Optimizer — entrypoint del TPS Plugin Runtime.
 *  Varianti responsive (WebP, AVIF se il server lo sa scrivere) delle foto caricate dall'editor e delle foto dei prodotti,
 *  secondo il contratto "images.variants" del Core (backend/image-variants.php): il Core le usa solo se il plugin è acceso
 *  e solo se esistono davvero. Gli originali non si toccano.
 *  Pannello tecnico: "Foto" (stato del server, totali, foto più pesanti, regole Google nelle pagine, impostazioni).
 *  Cron: ogni ora le foto nuove (a lotti); ogni notte indice delle foto della build e controllo delle pagine.
 *  Servizi: images.optimize (subito dopo un caricamento), images.summary (totali per altri plugin).
 */
if (!class_exists('TpsImageVariants', false)) {
    $core = dirname(__DIR__, 3) . '/image-variants.php'; // backend/plugins/<id>/src → backend/image-variants.php
    if (!is_file($core)) throw new RuntimeException('Core senza il contratto images.variants (backend/image-variants.php): aggiorna il Core');
    require_once $core;
}
foreach (['TpsImgDb' => 'Db.php', 'TpsImgEncoder' => 'Encoder.php', 'TpsImgOptimizer' => 'Optimizer.php', 'TpsImgAudit' => 'Audit.php', 'TpsImgFixer' => 'Fixer.php'] as $class => $file) {
    if (!class_exists($class, false)) require_once __DIR__ . '/' . $file;
}
if (!function_exists('tpsImgPanel')) require_once __DIR__ . '/panels.php';

return static function (TwcPluginApi $tps): void {
    $tps->migrate(1, static fn(PDO $db) => TpsImgDb::migrate1($db, fn(string $n) => $tps->table($n)));
    $opt = static function () use ($tps): TpsImgOptimizer {
        static $o = [];
        return $o[$tps->id] ??= new TpsImgOptimizer(new TpsImgDb($tps->db(), fn(string $n) => $tps->table($n)), $tps->dataDir(), dirname(__DIR__));
    };

    // ------------------------------------------------------------ pannello tecnico
    $tps->section('foto', 'Foto', 'images.configure', static fn(): string => tpsImgPanel($opt()));
    $tps->action('img_run', 'images.configure', static fn(array $post): string => tpsImgAction($opt(), 'img_run', $post), reauth: false);
    $tps->action('img_settings', 'images.configure', static fn(array $post): string => tpsImgAction($opt(), 'img_settings', $post), reauth: false);
    $tps->action('img_fix', 'images.configure', static fn(array $post): string => tpsImgAction($opt(), 'img_fix', $post), reauth: false);

    // ------------------------------------------------------------ lavori automatici (cron del Core, minuto 7 di ogni ora)
    $tps->cron('optimize', 'hourly', static fn() => $opt()->job('optimize'));
    $tps->cron('nightly', 'daily', static function () use ($opt): void {
        $o = $opt();
        $errors = [];
        foreach (['index', 'audit'] as $job) { try { $o->job($job); } catch (Throwable $e) { $errors[] = "$job: " . $e->getMessage(); } }
        if ($errors) throw new RuntimeException(implode(' | ', $errors));
    });

    // ------------------------------------------------------------ servizi
    // Il Core lo chiama subito dopo il caricamento di una foto (editor, anagrafica prodotti): TpsImageVariants::notify().
    $tps->service('images.optimize', static fn() => static fn(string $file): array => $opt()->optimizeNow($file));
    $tps->service('images.summary', static fn() => static fn(): array => ['totals' => $opt()->totals(), 'audit' => array_intersect_key($opt()->readJson('audit.json'), ['checked_at' => 1, 'pages' => 1, 'images' => 1, 'counts' => 1])]);
};
