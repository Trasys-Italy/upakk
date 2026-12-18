<?php
declare(strict_types=1);
/**
 * TPS Shipping — entrypoint del TPS Plugin Runtime (Runtime 1.8).
 * - InPost (Global API): spedizioni da API dalla Logistica, etichette PDF, impostazioni e permessi InPost.
 * - IndaBox (API merchant v1.2): punti di ritiro nella mappa del checkout (servizio "pickup.points"), condizioni IndaBox,
 *   segnalazione dell'ordine e stato del ritiro.
 * Riquadri nella sezione Logistica del Core (opPanel), ordini letti tramite il Core (commerce.read), credenziali scritte
 * dal deploy (credentials.read). Documentazione: README.md del plugin.
 */
require_once __DIR__ . '/inpost.php';
require_once __DIR__ . '/indabox.php';
require_once __DIR__ . '/panel.php';

return static function (TwcPluginApi $tps): void {
    $tps->migrate(1, static function (PDO $db) use ($tps): void {
        if ($tps->table('inpost') !== TPS_SHIP_T_INPOST || $tps->table('indabox') !== TPS_SHIP_T_INDABOX) throw new RuntimeException('nomi delle tabelle');
        inpostShipSchema($db);
        indaboxSchema($db);
    });

    // Contesto comune: cartella dati, credenziali (lette una volta per richiesta), database e ordini solo quando servono.
    $ctx = static function () use ($tps): array {
        static $c = [];
        return $c[$tps->id] ??= [
            'dir' => $tps->dataDir(),
            'inpost' => inpostCredentials($tps->credentials('inpost-global')),
            'indabox' => indaboxCredentials($tps->credentials('indabox')),
            'pdo' => static fn(): PDO => $tps->db(),
            'orders' => static function () use ($tps): array { static $o = null; return $o ??= $tps->commerceOrders(500); },
        ];
    };

    $tps->opPanel('logistics', 'Spedizioni', static fn(array $q, array $user): string => tpsShipRenderOrders($ctx(), $user));
    $tps->opPanel('logistics', 'Impostazioni InPost', static fn(array $q, array $user): string => tpsShipRenderInpostSettings($ctx(), $user));
    $tps->opPanel('logistics', 'Impostazioni IndaBox', static fn(array $q, array $user): string => tpsShipRenderIndaboxSettings($ctx(), $user));

    // Azioni: chi gestisce logistica o e-commerce. Con "reauth" il Core chiede password + codice Authenticator.
    $perms = ['logistics.manage', 'commerce.manage'];
    $actions = [
        'p_ship_create' => true, 'p_ship_create_free' => false, 'p_ship_label' => false, 'p_ship_settings' => true, 'p_ship_test' => false,
        'p_ibx_submit' => true, 'p_ibx_submit_free' => false, 'p_ibx_status' => false, 'p_ibx_settings' => true, 'p_ibx_test' => false,
    ];
    foreach ($actions as $name => $reauth) {
        $tps->opAction($name, $perms, static fn(array $post, array $files, array $user): array => tpsShipHandle($ctx(), $name, $post, $user), $reauth);
    }

    // Punti IndaBox per la mappa e il checkout (API pubbliche, senza database).
    $tps->service('pickup.points', static fn() => [
        'active' => static fn(string $cc): bool => indaboxActive($ctx()['dir'], $ctx()['indabox'], $cc),
        'near' => static function (string $cc, float $lat, float $lng, int $n) use ($ctx): array {
            $c = $ctx();
            if (!indaboxActive($c['dir'], $c['indabox'], $cc)) return [];
            return indaboxNearestOut(indaboxNear($c['dir'], $lat, $lng, $c['indabox']), $lat, $lng, $n);
        },
        'owns' => static fn(string $id): bool => indaboxPointId($id) !== null,
        'check' => static function (string $cc, string $id, array $post) use ($ctx): ?string {
            $c = $ctx();
            if (!indaboxActive($c['dir'], $c['indabox'], $cc) || indaboxKnownPoint($c['dir'], $id) === null) return 'Il punto IndaBox scelto non è disponibile: scegline un altro.';
            if (($post['indabox_terms'] ?? null) !== '1') return 'Per ritirare in un punto IndaBox accetta le condizioni del servizio IndaBox.';
            return null;
        },
    ]);
};
