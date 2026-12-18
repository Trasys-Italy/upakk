<?php
declare(strict_types=1);
/**
 * Runtime 1.8 — plugin attivi nelle API pubbliche (mappa dei punti di ritiro, checkout), senza database.
 * Solo i servizi registrati con service() sono usati qui; se il runtime o il plugin non c'è, il chiamante prosegue senza.
 *
 * Servizio "pickup.points" (punti di ritiro aggiuntivi, es. IndaBox dal plugin tps-shipping): la factory restituisce
 *   ['active' => fn(string $cc): bool,                       punti aggiuntivi disponibili in quel paese
 *    'near'   => fn(string $cc, float $lat, float $lng, int $n): list<array>,  stesso formato di pudoNearest(), tipo "I"
 *    'owns'   => fn(string $id): bool,                        il codice punto appartiene al plugin
 *    'check'  => fn(string $cc, string $id, array $post): ?string]  null = punto valido, altrimenti il messaggio per il cliente
 */
require_once __DIR__.'/site-config.php';

function twcPublicRuntime(string $env): ?object {
 static $rt = [];
 if (array_key_exists($env, $rt)) return $rt[$env];
 require_once __DIR__.'/plugin-runtime.php';
 $plugins = __DIR__.'/plugins';
 if (PHP_SAPI === 'cli' && is_string(getenv('TWC_TEST_PLUGINS_DIR')) && getenv('TWC_TEST_PLUGINS_DIR') !== '') $plugins = (string)getenv('TWC_TEST_PLUGINS_DIR');
 try {
  $r = new TwcRuntime(webCorePrivateDir($env), $plugins, null, (string)webCoreSiteDefinition()['version'], []);
  foreach ($r->boot() as $id => $p) error_log('TPS runtime (pubblico) '.$id.': '.$p);
  $rt[$env] = $r;
 } catch (Throwable $e) { error_log('TPS runtime (pubblico) '.get_class($e)); $rt[$env] = null; }
 return $rt[$env];
}

/** Servizio "pickup.points" valido, oppure null. */
function twcPickupService(string $env): ?array {
 static $svc = [];
 if (array_key_exists($env, $svc)) return $svc[$env];
 $svc[$env] = null;
 $rt = twcPublicRuntime($env);
 $factory = $rt?->services['pickup.points'] ?? null;
 if (!is_callable($factory)) return null;
 try {
  $s = $factory();
  if (is_array($s) && is_callable($s['active'] ?? null) && is_callable($s['near'] ?? null) && is_callable($s['owns'] ?? null) && is_callable($s['check'] ?? null)) $svc[$env] = $s;
 } catch (Throwable $e) { error_log('TPS pickup.points '.get_class($e)); }
 return $svc[$env];
}
