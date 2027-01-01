<?php
declare(strict_types=1);
// TPS Security — azioni del pannello. Il chiamante (Core TPS) ha già verificato sessione, ruolo, CSRF, password e TOTP.

const TPS_SECURITY_ACTIONS = ['tps_security_save'];

/**
 * Esegue un'azione del pannello e restituisce il messaggio per l'amministratore.
 * Il Core registra come non riusciti i messaggi che contengono "non ".
 */
function tpsSecurityAdminHandle(TpsSecurity $sec, string $act, array $post, string $ip): string
{
    if ($act !== 'tps_security_save') throw new InvalidArgumentException('tps-security: azione sconosciuta');
    $secret = trim((string)($post['secret_key'] ?? ''));
    $domains = preg_split('/[\s,;]+/', (string)($post['domains'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $wanted = [];
    foreach (TpsSecurity::SERVICES as $name => $_) $wanted[$name] = ($post['service_' . $name] ?? '') === '1';
    $hadActive = (bool)array_filter($sec->config()['services']);
    $r = $sec->save(trim((string)($post['site_key'] ?? '')), $secret === '' ? null : $secret, $domains, $wanted, (string)($post['cf-turnstile-response'] ?? ''), $ip);
    if ($r->allowed) {
        if (!array_filter($wanted)) return 'Chiavi e domini salvati. Protezioni spente: scegli i servizi da proteggere e salva.';
        return $r->reason === 'ok' ? 'Verifica riuscita. Chiavi, domini e servizi protetti salvati.' : 'Servizi protetti aggiornati.';
    }
    $why = match ($r->reason) {
        'missing' => 'Il controllo Cloudflare non era completo.',
        'unavailable' => 'Cloudflare non raggiungibile: riprova tra poco.',
        'hostname' => 'Il dominio di questa pagina non è tra quelli autorizzati: aggiungilo nei domini e nel widget Cloudflare.',
        'replay' => 'Il controllo non è più valido: ricarica la pagina e riprova.',
        default => 'Verifica non superata: controlla Site Key, Secret Key e domini del widget.',
    };
    return $why . ($hadActive ? ' Le impostazioni di prima sono rimaste: non è cambiato nulla.' : ' Chiavi e domini sono salvati, le protezioni non sono attive.');
}
