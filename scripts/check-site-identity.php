<?php
declare(strict_types=1);
// Nessun riferimento a uPakk negli altri siti TPS (regola del titolare, 17/12/2026; docs/tps/ATTIVAZIONE.md).
//   php scripts/check-site-identity.php                         parti comuni (Core e plugin): nome, domini e titolare solo in backend/site.php
//   php scripts/check-site-identity.php --pacchetto <cartella>  pacchetto da installare: se il sito non è uPakk, si ferma al primo residuo
// Nel PHP i commenti non contano (il sorgente comune nasce nel repository di uPakk); in tutti gli altri file conta ogni testo.
const SITE_ID_WORDS = '/upakk|aloisio/i';
// Identificativi tecnici del plugin newsletter, mai mostrati: cambiarli romperebbe pacchetti e registri esistenti.
// L'email del titolare è il destinatario predefinito degli avvisi su tutti i siti TPS (content-review.php).
const SITE_ID_CONTRACT = ['upakk.social-package/1', 'upakk-social|', 'antonio.aloisio@trasys.it'];
// E-commerce di uPakk: non ancora comune, non fa parte del pacchetto degli altri siti.
const SITE_ID_LOCAL = ['site.php', 'commerce/', 'shop/', 'pudo/', 'catalog/', 'content-schemas/'];

/** @return list<string> "file:riga: testo" */
function siteIdentityFile(string $path, string $label): array {
 $src = (string)file_get_contents($path);
 if (str_contains(substr($src, 0, 8000), "\0")) return [];
 $chunks = [[1, $src]];
 if (str_ends_with($path, '.php')) {
  $chunks = [];
  foreach (token_get_all($src) as $t) if (is_array($t) && !in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) $chunks[] = [$t[2], $t[1]];
 }
 $out = [];
 foreach ($chunks as [$line, $text]) {
  $text = str_replace(SITE_ID_CONTRACT, '', $text);
  if (!preg_match(SITE_ID_WORDS, $text)) continue;
  foreach (explode("\n", $text) as $i => $l) if (preg_match('/.{0,40}(?:upakk|aloisio).{0,40}/iu', $l, $m)) $out[] = $label.':'.($line + $i).': '.trim($m[0]);
 }
 return $out;
}

/** @return list<string> */
function siteIdentityTree(string $root, string $prefix, array $skip = []): array {
 $out = [];
 foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
  $rel = substr($f->getPathname(), strlen(rtrim($root, '/')) + 1);
  foreach ($skip as $s) if ($rel === $s || (str_ends_with($s, '/') && str_starts_with($rel, $s))) continue 2;
  if (preg_match('~(^|/)(tests|vendor)/|\.md$~', $rel)) continue;
  if (preg_match(SITE_ID_WORDS, $rel)) $out[] = $prefix.$rel.': nome del file';
  array_push($out, ...siteIdentityFile($f->getPathname(), $prefix.$rel));
 }
 sort($out);
 return $out;
}

function siteIdentityCommon(string $repo): array {
 return array_merge(siteIdentityTree($repo.'/backend', 'backend/', SITE_ID_LOCAL), siteIdentityTree($repo.'/tps/plugins', 'tps/plugins/'));
}

/** @return ?list<string> residui nel pacchetto; null se il pacchetto è quello di uPakk */
function siteIdentityPackage(string $public): ?array {
 $site = require $public.'/backend/site.php';
 if (($site['domain'] ?? '') === 'upakk.com' && ($site['slug'] ?? '') === 'upakk') return null;
 $out = siteIdentityTree($public, '');
 if (strtoupper((string)($site['session_prefix'] ?? '')) === 'UPK') $out[] = 'backend/site.php: session_prefix è quello di uPakk';
 foreach ($site['environments'] ?? [] as $name => $env) if (str_contains((string)($env['db_name_pattern'] ?? ''), '_upk_')) $out[] = 'backend/site.php: db_name_pattern di '.$name.' è quello di uPakk';
 return $out;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
$package = ($argv[1] ?? '') === '--pacchetto';
if ($package && !is_file(($argv[2] ?? '').'/backend/site.php')) { fwrite(STDERR, "uso: check-site-identity.php [--pacchetto <cartella pubblica del pacchetto>]\n"); exit(64); }
$found = $package ? siteIdentityPackage(rtrim($argv[2], '/')) : siteIdentityCommon(dirname(__DIR__));
if ($found === null) { echo "Identità del sito: pacchetto di uPakk, controllo non necessario\n"; exit(0); }
if ($found) {
 fwrite(STDERR, ($package ? 'Il pacchetto contiene ancora riferimenti a uPakk' : 'Riferimenti a uPakk nelle parti comuni (usare backend/site.php)').' ('.count($found)."):\n - ".implode("\n - ", array_slice($found, 0, 60))."\n");
 exit(1);
}
echo $package ? "Identità del sito: nessun riferimento a uPakk nel pacchetto\n" : "Identità del sito: Core e plugin comuni senza riferimenti a uPakk\n";
