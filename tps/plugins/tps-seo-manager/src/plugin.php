<?php
declare(strict_types=1);
/**
 * TPS SEO Manager — entrypoint del TPS Plugin Runtime.
 *  Pannello operativo: sezione "Analytics" (traffico dai log del server) e sezione "SEO" (Search Console, parole chiave,
 *  opportunità, indicizzazione, salute del sito, registro dell'autopilot).
 *  Pannello tecnico: "SEO Manager" (collegamenti, impostazioni, lavori manuali).
 *  Cron: log ogni ora; Search Console, indicizzazione e salute del sito una volta al giorno.
 */
foreach (['TpsSeoDb' => 'Db.php', 'TpsSeoAccessLog' => 'AccessLog.php', 'TpsSeoGsc' => 'SearchConsole.php', 'TpsSeoGa4' => 'Ga4.php', 'TpsSeoHealth' => 'SiteHealth.php',
    'TpsSeoBing' => 'Providers.php', 'TpsSeoManager' => 'Manager.php', 'TpsSeoReport' => 'Report.php', 'TpsSeoUi' => 'Ui.php', 'TpsSeoAudit' => 'Audit.php'] as $class => $file) {
    if (!class_exists($class, false)) require_once __DIR__ . '/' . $file;
}
if (!function_exists('tpsSeoAnalytics')) require_once __DIR__ . '/panels.php';

return static function (TwcPluginApi $tps): void {
    $tps->migrate(1, static fn(PDO $db) => TpsSeoDb::migrate1($db, fn(string $n) => $tps->table($n)));
    $manager = static function () use ($tps): TpsSeoManager {
        static $m = [];
        return $m[$tps->id] ??= new TpsSeoManager(new TpsSeoDb($tps->db(), fn(string $n) => $tps->table($n)), $tps->dataDir(), dirname(__DIR__));
    };

    // ------------------------------------------------------------ pannello operativo
    $tps->opSection('analytics', 'Analytics', static fn(array $q, array $user): string => tpsSeoAnalytics($manager(), $q));
    $tps->opSection('seo', 'SEO', static fn(array $q, array $user): string => tpsSeoSeo($manager(), $q, $user));
    $tps->opAction('p_seo_kw_add', ['seo.manage'], static fn(array $post, array $files, array $user): array => tpsSeoKwAdd($manager(), $post, $user));
    $tps->opAction('p_seo_kw_remove', ['seo.manage'], static fn(array $post, array $files, array $user): array => tpsSeoKwRemove($manager(), $post));

    // ------------------------------------------------------------ pannello tecnico
    $tps->section('seo-manager', 'SEO Manager', 'seo.configure', static fn(): string => tpsSeoTechnical($manager()));
    // Le stesse dashboard dell'Amministratore operativo (decisione del titolare del 17/12/2026: visibili a entrambi gli amministratori).
    // Dalla 0.8.2 anche l'Amministratore tecnico aggiunge e toglie le parole chiave (segnalazione #209); il resto è in sola lettura.
    $techUser = static fn(): array => ['id' => 0, 'username' => 'amministratore tecnico', 'role' => 'technical_admin', 'csrf' => (string)($_SESSION['csrf'] ?? ''),
        'section' => 'p-tps-seo-manager-seo', 'can' => static fn(string $p): bool => $p === 'seo.manage'];
    $tps->action('seo_kw_add', 'seo.configure', static fn(array $post): string => tpsSeoKwAdd($manager(), $post, $techUser())['notice'], reauth: false);
    $tps->action('seo_kw_remove', 'seo.configure', static fn(array $post): string => tpsSeoKwRemove($manager(), $post)['notice'], reauth: false);
    $tps->section('analytics', 'Analytics', 'seo.configure', static fn(): string => tpsSeoAnalytics($manager(), $_GET, 'p-tps-seo-manager-analytics'));
    $tps->section('seo', 'SEO', 'seo.configure', static fn(): string => tpsSeoSeo($manager(), $_GET, $techUser(), 'p-tps-seo-manager-seo'));
    foreach (['seo_run' => false, 'seo_settings' => false, 'seo_gsc_key' => true, 'seo_gsc_remove' => true, 'seo_gsc_oauth_start' => true, 'seo_gsc_oauth_remove' => true, 'seo_secret' => true, 'seo_secret_remove' => true,
        'seo_ga4_oauth_start' => true, 'seo_ga4_key' => true, 'seo_ga4_remove' => true, 'seo_ga4_tag' => true,
        'seo_analytics_key_generate' => true, 'seo_analytics_key_revoke' => true, 'seo_analytics_key_dismiss' => false] as $action => $reauth) {
        $tps->action($action, 'seo.configure', static fn(array $post): string => tpsSeoTechAction($manager(), $action, $post), reauth: $reauth);
    }

    // ------------------------------------------------------------ lavori automatici
    $tps->cron('log', 'hourly', static fn() => $manager()->job('log'));
    $tps->cron('nightly', 'daily', static function () use ($manager): void {
        $m = $manager();
        $errors = [];
        $jobs = ['health', 'gsc', 'inspect', 'bing', 'indexnow'];
        if ($m->ga4() !== null) $jobs[] = 'ga4';
        $last = $m->lastOk('psi');
        if ($last === null || $last < gmdate('Y-m-d H:i:s', time() - 6 * 86400)) $jobs[] = 'psi'; // velocità: una volta a settimana
        foreach ($jobs as $job) { try { $m->job($job); } catch (Throwable $e) { $errors[] = "$job: " . $e->getMessage(); } }
        if ($errors) throw new RuntimeException(implode(' | ', $errors));
    });

    // Audit giornaliero all'Amministratore tecnico (decisione del titolare del 17/12/2026): dalle 01:00 ora italiana,
    // al primo passaggio del cron del Core, con i dati del giorno precedente. Registrato dopo "log": il cron lo esegue dopo la lettura.
    $tps->cron('audit', 'hourly', static function () use ($manager, $tps): void {
        $m = $manager();
        $day = TpsSeoAudit::due($m);
        if ($day !== null) TpsSeoAudit::run($m, $day, static fn(string $s, string $t) => $tps->mailAdmin($s, $t));
    });
    $tps->action('seo_audit_send', 'seo.configure', static function () use ($manager, $tps): string {
        $m = $manager();
        $day = (new DateTimeImmutable('now', new DateTimeZone(TpsSeoAudit::TZ)))->modify('-1 day')->format('Y-m-d');
        @set_time_limit(90);
        try { return 'Fatto. ' . TpsSeoAudit::run($m, $day, static fn(string $s, string $t) => $tps->mailAdmin($s, $t)) . '.'; }
        catch (Throwable $e) { return 'Non riuscito: ' . mb_substr($e->getMessage(), 0, 300); }
    }, reauth: false);

    // ------------------------------------------------------------ servizio per altri plugin
    $tps->service('seo.summary', static fn() => static function () use ($manager): array {
        $m = $manager(); $r = new TpsSeoReport($m->db);
        $p = TpsSeoReport::period($m->today(), 28);
        return ['traffic' => $r->trafficTotals($p['from'], $p['to']), 'search' => $r->hasGsc() ? $r->gscTotals($p['from'], $p['to']) : null];
    });
    // Parole chiave seguite (0.6.3): elenco e "track" per l'operazione omonima delle richieste all'editor del Core
    // (backend/content/content-cli.php). Stesso database del Core: la scrittura entra nella transazione della richiesta.
    // Il SEO Manager si costruisce quando il servizio viene risolto (prima della transazione, vedi content-run.php),
    // così gli schemi mancanti si creano fuori dalla transazione della richiesta.
    $tps->service('seo.keywords', static function () use ($manager): array {
        $m = $manager();
        return [
            'list' => static fn(): array => (new TpsSeoReport($m->db))->keywords(),
            'track' => static fn(array $keywords, string $target, string $author): array => $m->trackKeywords($keywords, $target, $author),
        ];
    });
};
