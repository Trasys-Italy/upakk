<?php
/**
 * TPS — script del consenso e del tag Google Analytics 4 per il sito pubblico (plugin TPS SEO Manager).
 * File comune, identico in ogni sito TPS: identità e cartella privata arrivano da backend/site.php.
 * Risponde con un commento vuoto se GA4 non è attivato nel pannello, se il plugin è spento o assente e fuori dalla produzione.
 * Sta in /api/ e non in /backend/: chi chiama /backend/ viene contato come squadra ed escluso dalle visite dei log.
 * Nessun cookie, nessuna sessione, nessun dato del visitatore letto o salvato.
 */
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: text/javascript; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
header('Cache-Control: public, max-age=600'); // spegnere il tag ha effetto entro 10 minuti
$out = "/* GA4 non attivo */\n";
try {
  $core = dirname(__DIR__) . '/backend';
  $ga4 = $core . '/plugins/tps-seo-manager/src/Ga4.php';
  if (is_file($ga4) && is_file($core . '/site-config.php') && is_file($core . '/plugin-runtime.php')) {
    require_once $core . '/site-config.php';
    require_once $core . '/plugin-runtime.php';
    require_once $ga4;
    $env = webCoreEnvironmentFor($_SERVER);
    if ($env !== null) {
      $dir = webCorePrivateDir($env);
      $out = TpsSeoGa4::publicScript($dir, $env, TwcRuntime::isEnabled($dir, 'tps-seo-manager'));
    }
  }
} catch (Throwable $e) { error_log('ga4: script non disponibile ' . get_class($e)); }
echo $out;
