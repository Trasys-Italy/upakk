<?php
declare(strict_types=1);
/**
 * Genera, ruota o revoca la chiave dell'API di lettura Analytics/SEO.
 *
 *   php backend/tools/analytics-api-key.php generate [--env=production|staging]
 *   php backend/tools/analytics-api-key.php status   [--env=production|staging]
 *   php backend/tools/analytics-api-key.php revoke   [--env=production|staging]
 *
 * generate stampa la chiave UNA sola volta a terminale: va inserita subito
 * nel flusso sicuro di Muse, mai in chat, email o repository. Lato server
 * resta solo l'hash SHA-256 in analytics-api.json nella cartella privata
 * dell'ambiente (0600, fuori dal webroot). Se una chiave esiste già,
 * generate la ruota: la precedente resta valida come seconda chiave finché
 * non viene revocata o sostituita da un'altra rotazione.
 * Vedi docs/analytics-readonly-api.md.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/site-config.php';
require dirname(__DIR__) . '/analytics-api-core.php';

$command = $argv[1] ?? '';
$env = 'production';
foreach (array_slice($argv, 2) as $arg) {
    if (preg_match('/^--env=(staging|production)$/D', $arg, $m)) $env = $m[1];
    else { fwrite(STDERR, "Argomento non valido: $arg\n"); exit(2); }
}
if (!in_array($command, ['generate', 'status', 'revoke'], true)) {
    fwrite(STDERR, "Uso: php backend/tools/analytics-api-key.php generate|status|revoke [--env=production|staging]\n");
    exit(2);
}

try {
    $dir = webCorePrivateDir($env);
    $keys = TpsAnalyticsApi::loadKeys($dir);
    if ($command === 'status') {
        if ($keys === []) {
            echo "API Analytics ($env): nessuna chiave configurata (l'endpoint risponde 503 not_configured).\n";
            exit(0);
        }
        echo "API Analytics ($env): " . count($keys) . " chiave/i attiva/e.\n";
        foreach ($keys as $i => $k) {
            echo '  ' . ($i === 0 ? 'corrente  ' : 'precedente') . '  id ' . $k['id'] . '  creata ' . $k['created_at'] . "\n";
        }
        exit(0);
    }
    if ($command === 'revoke') {
        $file = TpsAnalyticsApi::keyFile($dir);
        if (is_file($file) && !unlink($file)) throw new RuntimeException('revoca non riuscita');
        echo "API Analytics ($env): chiavi revocate. L'endpoint risponde 503 not_configured.\n";
        exit(0);
    }
    // generate / rotazione
    $key = TpsAnalyticsApi::generateKey();
    $new = ['id' => bin2hex(random_bytes(4)), 'sha256' => hash('sha256', $key),
        'created_at' => (new DateTimeImmutable('now', new DateTimeZone('Europe/Rome')))->format(DATE_ATOM)];
    TpsAnalyticsApi::saveKeys($dir, array_slice([$new, ...$keys], 0, 2));
    echo "Chiave API Analytics ($env) generata. Copiala ORA nel flusso sicuro dell'agente (connettore Muse o segreto dell'ambiente di Claude):\n";
    echo "non verrà mostrata di nuovo e non va incollata in chat, email o repository.\n\n";
    echo $key . "\n\n";
    if ($keys !== []) echo "La chiave precedente resta valida come seconda chiave finché non la revochi o ruoti di nuovo.\n";
    echo "Verifica: php backend/tools/analytics-api-key.php status --env=$env\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Errore: ' . $e->getMessage() . "\n");
    exit(1);
}
