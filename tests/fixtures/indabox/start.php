<?php
// Avvia il finto server IndaBox e prepara la directory privata con credenziali di test. Ritorna [base, dir, stop].
declare(strict_types=1);
function indaboxFakeStart(): array {
 $dir = sys_get_temp_dir().'/upakk-ibx-'.bin2hex(random_bytes(4));
 mkdir($dir, 0700, true);
 $port = 0; for ($i = 0; $i < 20 && !$port; $i++) { $p = random_int(20000, 45000); $s = @fsockopen('127.0.0.1', $p, $en, $es, 0.1); if (!$s) $port = $p; else fclose($s); }
 $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__.'/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, array_merge(getenv(), ['INDABOX_FAKE_DIR' => $dir]));
 for ($i = 0; $i < 50; $i++) { $s = @fsockopen('127.0.0.1', $port, $en, $es, 0.1); if ($s) { fclose($s); break; } usleep(100000); }
 file_put_contents("$dir/indabox.json", json_encode(['merchant_id' => 'M1', 'api_key' => 'K1']));
 chmod("$dir/indabox.json", 0600);
 putenv('TWC_PRIVATE_DIR='.$dir);
 putenv("INDABOX_TEST_BASE=http://127.0.0.1:$port");
 return ["http://127.0.0.1:$port", $dir, function () use ($proc, $dir) { proc_terminate($proc); proc_close($proc); exec('rm -rf '.escapeshellarg($dir)); }];
}
function indaboxFakeLog(string $dir): array {
 return is_file("$dir/log.jsonl") ? array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)file_get_contents("$dir/log.jsonl")))) : [];
}
