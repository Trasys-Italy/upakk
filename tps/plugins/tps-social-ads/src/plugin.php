<?php
declare(strict_types=1);
/**
 * TPS Social & Ads (Trasys Radar) — Social Connector e Advertising Manager, entrypoint del TPS Plugin Runtime.
 * S0: canali, collegamenti cifrati, regole di spesa, registro. S1: post su Facebook e Instagram (bozza → approvazione → coda).
 * S4: sponsorizzate Meta (bozza con budget modificabile → in pausa su Meta → approvazione della spesa con Authenticator → attiva).
 * Progetto: docs/tps/SOCIAL-ADS-CRM.md. Il CRM è un plugin separato (tps-crm): qui si usa solo il suo servizio, se acceso.
 */
if (!class_exists('TpsSocialChannels', false)) require_once __DIR__ . '/Channels.php';
if (!class_exists('TpsSocialStore', false)) require_once __DIR__ . '/Store.php';
if (!class_exists('TpsSocialGraph', false)) require_once __DIR__ . '/Graph.php';
if (!class_exists('TpsSocialEngine', false)) require_once __DIR__ . '/Engine.php';
if (!function_exists('tpsSocOpRender')) require_once __DIR__ . '/operational.php';

/** Domini a cui possono puntare i post: il sito in produzione e l'ambiente corrente. */
if (!function_exists('tpsSocAllowedHosts')) { function tpsSocAllowedHosts(): array
{
    $hosts = [];
    if (function_exists('webCoreSiteDefinition')) {
        foreach ((array)(webCoreSiteDefinition()['environments'] ?? []) as $env => $def) if (in_array($env, ['production', 'staging'], true) && !empty($def['host'])) $hosts[] = strtolower((string)$def['host']);
    }
    return $hosts;
} }

return static function (TwcPluginApi $tps): void {
    $tps->migrate(1, static fn(PDO $db) => TpsSocialStore::migrate1($db, $tps->table(...)));
    $tps->migrate(2, static fn(PDO $db) => TpsSocialEngine::migrate2($db, $tps->table(...)));

    $engine = static function () use ($tps): TpsSocialEngine {
        static $e = [];
        if (!isset($e[$tps->id])) {
            $hook = $GLOBALS['tps_social_graph_transport'] ?? null; // solo nei test: trasporto finto, nessuna rete
            $e[$tps->id] = new TpsSocialEngine(new TpsSocialStore($tps->db(), $tps->table(...), $tps->secretKey('social.tokens')),
                new TpsSocialGraph(TpsSocialChannels::META_GRAPH_VERSION, is_callable($hook) ? $hook : null), $GLOBALS['tps_social_hosts'] ?? tpsSocAllowedHosts());
        }
        return $e[$tps->id];
    };

    $tps->opSection('social', 'Social e Ads', static function (array $q, array $user) use ($tps, $engine): string {
        $stats = $tps->lookup('crm.stats');
        return tpsSocOpRender($engine(), $q, $user, is_callable($stats) ? $stats : null);
    });
    $acts = [
        'p_soc_connect' => [['social.connect'], true], 'p_soc_disconnect' => [['social.connect'], true], 'p_soc_policy' => [['social.connect'], true],
        'p_soc_rules' => [['social.connect'], true], 'p_soc_verify' => [['social.connect'], false],
        'p_soc_post_save' => [['social.compose'], false], 'p_soc_post_approve' => [['social.publish'], false], 'p_soc_post_now' => [['social.publish'], false], 'p_soc_post_cancel' => [['social.publish'], false],
        'p_soc_ad_save' => [['ads.draft'], false], 'p_soc_ad_push' => [['ads.draft'], false], 'p_soc_ad_refresh' => [['ads.draft', 'ads.spend.approve'], false],
        'p_soc_ad_stop' => [['ads.draft', 'ads.spend.approve'], false], 'p_soc_ad_approve' => [['ads.spend.approve'], true],
    ];
    foreach ($acts as $name => [$perms, $reauth]) {
        $tps->opAction($name, $perms, static fn(array $post, array $files, array $user): array => tpsSocOpAction($engine(), $name, $post, $user), $reauth);
    }

    // Ogni ora: post in coda arrivati all'ora di pubblicazione. Ogni giorno: spesa e click delle sponsorizzate.
    $tps->cron('queue', 'hourly', static function () use ($engine): void { $engine()->runQueue(20); });
    $tps->cron('insights', 'daily', static function () use ($engine): void { $engine()->refreshActiveAds(); });

    // Servizi per gli altri plugin (nessun token esce dal plugin).
    $tps->service('social.channels', static fn() => static fn(): array => $engine()->store->channels());
    $tps->service('social.spend.check', static fn() => static fn(string $role, bool $hasPermission, int $amountCents, int $monthApprovedCents): array
        => TpsSocialStore::canApproveSpend($engine()->store->policy(), $role, $hasPermission, $amountCents, $monthApprovedCents));
};
