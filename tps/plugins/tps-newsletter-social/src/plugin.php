<?php
declare(strict_types=1);
/**
 * TPS Newsletter e Social — entrypoint del TPS Plugin Runtime (pannello del Core).
 * Sezioni: Newsletter (iscritti, invii, cancellazione su richiesta) e Social (regole dei canali, prova del pacchetto in dry-run).
 * L'API pubblica della newsletter NON passa da qui: la serve l'adattatore del Template, che include src/http.php.
 */
// Caricati una sola volta anche se un'altra copia del plugin (es. nel repository) è già stata inclusa.
if (!class_exists('TpsNewsletter', false)) require_once __DIR__ . '/Newsletter.php';
if (!function_exists('socialRules')) require_once __DIR__ . '/Social.php';
if (!class_exists('TpsNewsletterAuto', false)) require_once __DIR__ . '/Auto.php';
if (!function_exists('tpsNlPanel')) require_once __DIR__ . '/panel.php';
if (!function_exists('tpsNlOpRender')) require_once __DIR__ . '/operational.php'; // funzioni di supporto in un file separato: l'entrypoint può essere eseguito più volte per richiesta

return static function (TwcPluginApi $tps): void {
    // ---------------------------------------------------------------- Newsletter
    $tps->section('newsletter', 'Newsletter', 'newsletter.manage', static function () use ($tps): string {
        try {
            $nl = tpsNlPanel($tps);
            if (!is_file($nl->cfg['dir'] . '/newsletter.sqlite')) return '<h2>Newsletter</h2><p>Nessun archivio iscritti ancora creato in questo ambiente: si crea alla prima iscrizione dal sito.</p>';
            $st = $nl->stats();
        } catch (Throwable $e) {
            return '<h2>Newsletter</h2><p role="alert">Archivio iscritti non leggibile (' . tpsNlEsc(get_class($e)) . ').</p>';
        }
        $c = $st['counts'];
        $out = '<h2>Iscritti</h2><dl class="health">'
            . '<div><dt>Confermati</dt><dd>' . (int)($c['confirmed'] ?? 0) . '</dd></div>'
            . '<div><dt>In attesa di conferma</dt><dd>' . (int)($c['pending'] ?? 0) . '</dd></div>'
            . '<div><dt>Cancellati</dt><dd>' . (int)($c['unsubscribed'] ?? 0) . '</dd></div></dl>';
        $langs = [];
        foreach ($st['confirmed_by_lang'] as $l => $n) $langs[] = tpsNlEsc(strtoupper((string)$l)) . ' ' . (int)$n;
        $out .= '<p>Confermati per lingua: ' . ($langs ? implode(' · ', $langs) : '—') . '</p>';
        $out .= '<h2>Ultimi invii</h2><div class="audit-scroll"><table><thead><tr><th>Data</th><th>Oggetto</th><th>Destinatari</th><th>Tipo</th></tr></thead><tbody>';
        $rows = $nl->sends(15);
        foreach ($rows as $r) $out .= '<tr><td>' . tpsNlEsc($r['at']) . '</td><td>' . tpsNlEsc($r['subject']) . '</td><td>' . (int)$r['recipients'] . '</td><td>' . ((int)$r['test'] ? 'Prova' : 'Invio') . '</td></tr>';
        if (!$rows) $out .= '<tr><td colspan="4">Nessun invio registrato.</td></tr>';
        $out .= '</tbody></table></div>';
        $out .= '<p>Gli invii partono dal workflow GitHub <strong>Newsletter - invia le novità</strong> (prima PROVA, poi INVIA).</p>';
        $out .= '<h2>Cancellazione su richiesta</h2><p>Per chi chiede la cancellazione per email o di persona. L\'indirizzo resta come "cancellato" (prova della revoca) e non riceve più nulla.</p>'
            . tpsNlForm('newsletter_unsubscribe', '<label>Email da cancellare <input type="email" name="email" required maxlength="254"></label>', 'Cancella dalla newsletter', true);
        return $out;
    });
    $tps->action('newsletter_unsubscribe', 'newsletter.manage', static function (array $post) use ($tps): string {
        $email = (string)($post['email'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return 'Indirizzo non valido.';
        return tpsNlPanel($tps)->unsubscribeEmail($email) ? 'Indirizzo cancellato dalla newsletter.' : 'Indirizzo non presente tra gli iscritti attivi.';
    }, reauth: true);

    // ---------------------------------------------------------------- Social
    $tps->section('social', 'Social', 'social.manage', static function () use ($tps): string {
        $rules = socialRules();
        $out = '<h2>Canali</h2><div class="audit-scroll"><table><thead><tr><th>Canale</th><th>Limite tecnico</th><th>Consigliato</th><th>Formati</th><th>Pubblicazione</th></tr></thead><tbody>';
        foreach ($rules['channels'] as $id => $r) {
            $out .= '<tr><td>' . tpsNlEsc($r['label'] ?? $id) . '</td><td>' . (int)$r['hard_max'] . '</td><td>' . (int)$r['soft_max'] . '</td><td>' . tpsNlEsc(implode(', ', $r['formats'] ?? ['—'])) . '</td><td>' . tpsNlEsc($r['automation'] ?? '') . '</td></tr>';
        }
        $out .= '</tbody></table></div><p>Stato: <strong>solo prova (dry-run)</strong>. Nessuna chiamata ai social e nessun token salvato finché non ci sono le app Meta/TikTok approvate e l\'autorizzazione del titolare.</p>';
        $out .= '<h2>Prova un pacchetto del Social Studio</h2><p>Incolla il JSON esportato dallo Studio: il connettore lo valida e mostra le richieste che invierebbe.</p>'
            . tpsNlForm('social_dry_run', '<label>Pacchetto JSON <textarea name="package" rows="8" required maxlength="200000"></textarea></label>', 'Verifica in dry-run', false);
        $f = $tps->dataDir() . '/last-dry-run.json';
        if (is_file($f)) {
            $last = json_decode((string)file_get_contents($f), true);
            if (is_array($last)) $out .= '<h2>Ultima verifica</h2><pre style="white-space:pre-wrap;max-height:420px;overflow:auto">' . tpsNlEsc(json_encode($last, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre>';
        }
        return $out;
    });
    $tps->action('social_dry_run', 'social.manage', static function (array $post) use ($tps): string {
        $raw = (string)($post['package'] ?? '');
        $f = $tps->dataDir() . '/last-dry-run.json';
        try {
            if (strlen($raw) > 200000) throw new InvalidArgumentException('Pacchetto troppo grande');
            $pkg = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($pkg)) throw new InvalidArgumentException('Pacchetto non valido');
            $host = function_exists('webCoreHost') && defined('WEB_CORE_ENVIRONMENT') ? (string)webCoreHost(WEB_CORE_ENVIRONMENT) : (string)preg_replace('/:\d+$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
            $plan = socialDispatch($pkg, socialRules(), $host, ['graph_version' => 'v21.0', 'facebook_page_id' => '{facebook_page_id}', 'instagram_user_id' => '{instagram_user_id}']);
            file_put_contents($f, json_encode(['esito' => 'valido', 'host' => $host] + $plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            @chmod($f, 0600);
            return 'Pacchetto valido: ' . count($plan['jobs']) . ' canali pianificati (nessuna pubblicazione).';
        } catch (Throwable $e) {
            file_put_contents($f, json_encode(['esito' => 'non valido', 'errore' => mb_substr($e->getMessage(), 0, 200)], JSON_UNESCAPED_UNICODE));
            @chmod($f, 0600);
            return 'Pacchetto non valido: ' . mb_substr($e->getMessage(), 0, 200);
        }
    }, reauth: false);

    // ---------------------------------------------------------------- Dashboard operativa (0.2.0)
    $tps->opSection('newsletter', 'Newsletter', static fn(array $q, array $user): string => tpsNlOpRender($tps, $q, $user));
    foreach (['p_nl_save', 'p_nl_test', 'p_nl_now', 'p_nl_stop', 'p_nl_delete', 'p_nl_unsub', 'p_nl_tick'] as $act) {
        $tps->opAction($act, ['newsletter.manage'], static fn(array $post, array $files, array $user): array => tpsNlOpAction($tps, $act, $post, $user));
    }
    // Ogni ora: nuovi contenuti → email programmate; coda di invio a blocchi (limite orario dell'hosting).
    $tps->cron('newsletter', 'hourly', static function () use ($tps): void { tpsNlTick($tps); });

    // Servizio per altri plugin (es. dashboard SEO): conteggi della newsletter, senza indirizzi.
    $tps->service('newsletter.stats', static fn() => static fn(): array => tpsNlPanel($tps)->stats());
};
