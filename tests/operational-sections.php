<?php
declare(strict_types=1);
// Dashboard operativa: ogni sezione dei plugin (TWC_OP_PLUGIN_SECTIONS) deve essere ammessa dal punto d'ingresso,
// avere un permesso nel Core e una voce di menu. Nasce dal 05/12/2026: "newsletter" aggiunta al plugin ma non all'ingresso.
$src = (string)file_get_contents(__DIR__ . '/../backend/operational-auth.php');
function osok(bool $v, string $why): void { if (!$v) throw new RuntimeException('FAIL: ' . $why); }
preg_match("/const TWC_OP_PLUGIN_SECTIONS=\\[([^\\]]*)\\]/", $src, $m);
$sections = array_map(fn($x) => trim($x, " '"), explode(',', $m[1] ?? ''));
osok(count($sections) >= 3 && in_array('newsletter', $sections, true), 'elenco delle sezioni dei plugin');
osok(str_contains($src, "array_merge(['home','posts','review','pages','media','ai','commerce','logistics','products','stock','profile','users','promote'],TWC_OP_PLUGIN_SECTIONS)"), "l'ingresso ammette le sezioni dei plugin");
require __DIR__ . '/../backend/rbac-core.php';
$runtime = (string)file_get_contents(__DIR__ . '/../backend/plugin-runtime.php');
$view = (string)file_get_contents(__DIR__ . '/../backend/operational-view.php');
foreach ($sections as $s) {
    osok(backendSectionPermission($s) !== null, "permesso per $s");
    osok(str_contains($runtime, "'$s'"), "runtime ammette $s");
    osok(str_contains($view, "'$s'=>"), "voce di menu per $s");
}
osok(operationalSectionAllowed('operational_admin', 'newsletter') && operationalSectionAllowed('marketing', 'newsletter'), 'Amministratore Operativo e Marketing vedono la Newsletter');
echo "Sezioni operative dei plugin: ingresso, permessi, runtime e menu allineati — OK\n";
