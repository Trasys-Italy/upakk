<?php
declare(strict_types=1);
// TPS Backup da riga di comando (cron di cPanel).
//   php backup-run.php daily                 backup quotidiano (cron notturno installato dal workflow del portale)
//   php backup-run.php preupdate "<motivo>"  prima di un aggiornamento (avviato dal workflow di pubblicazione)
//   php backup-run.php status                configurato sì/no (per decidere se bloccare un aggiornamento)
// Ambiente: production se è attivo, altrimenti staging; oppure secondo argomento --env=staging.
// Stampa solo esiti e dimensioni. Ultima riga: "ESITO: OK", "ESITO: NON CONFIGURATO" o "ESITO: ERRORE ...".
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/../site-config.php';
require __DIR__.'/../backup/backup-core.php';
require __DIR__.'/../smtp-core.php';

$kind = $argv[1] ?? '';
$env = 'production'; $reason = '';
foreach (array_slice($argv, 2) as $a) { if (preg_match('/^--env=(staging|production)$/D', $a, $m)) $env = $m[1]; else $reason = $a; }
if (!in_array($kind, ['daily', 'preupdate', 'status'], true)) { fwrite(STDERR, "uso: backup-run.php daily|preupdate|status [motivo] [--env=staging]\n"); exit(64); }
echo gmdate('c')." backup $kind ($env)\n";
try {
 if (!webCoreSiteDefinition()['environments'][$env]['enabled']) throw new RuntimeException("ambiente $env non attivo");
 $dir = webCorePrivateDir($env);
 $settings = bkpSettings($dir);
 if (!bkpConfigured($settings)) { echo "ESITO: NON CONFIGURATO\n"; exit($kind === 'status' ? 0 : 3); }
 if ($kind === 'status') { echo "ESITO: OK\n"; exit(0); }
 $pdo = webCorePdo(webCoreDatabaseConfig(require $dir.'/config.php', $env));
 $key = bkpKey($dir);
 $alert = function (string $subject, string $text) use ($pdo, $dir, $key): void {
  if (!is_file($dir.'/smtp.enc')) return;
  $cfg = smtpValidate(json_decode(bkpUnseal(bkpPrivate($dir.'/smtp.enc'), $key), true, 512, JSON_THROW_ON_ERROR));
  $to = (string)$pdo->query('SELECT email FROM twc_admin WHERE id=1')->fetchColumn();
  if ($to !== '') smtpSendText($cfg, $to, webCoreBrand().' - '.$subject, $text);
 };
 $newsletter = dirname($dir).'/www/newsletter.sqlite';
 $r = bkpRun($pdo, $dir, $kind, $reason, 'cron', webCoreBrand().' backup - '.webCoreHost($env), $env === 'production' ? $newsletter : null, 'bkpHttp', $alert);
 echo '  archivio '.$r['file'].' ('.number_format($r['bytes'] / 1024, 0, ',', '.')." KB) su Google Drive, verificato\n";
 echo '  copie rimosse dalla rotazione: '.$r['rotated']."\n";
 echo "ESITO: OK\n";
} catch (Throwable $e) {
 echo 'ESITO: ERRORE '.$e->getMessage()."\n";
 exit(1);
}
