<?php
// Avvia il finto server InPost e prepara una cartella con inpost-global.json di test (base: INPOST_TEST_BASE). Ritorna [base, dir, stop].
declare(strict_types=1);
function inpostFakeStart(): array {
 $dir = sys_get_temp_dir().'/upakk-ship-'.bin2hex(random_bytes(4));
 mkdir($dir, 0700, true);
 $port = 0; for ($i = 0; $i < 20 && !$port; $i++) { $p = random_int(20000, 45000); $s = @fsockopen('127.0.0.1', $p, $en, $es, 0.1); if (!$s) $port = $p; else fclose($s); }
 $env = array_merge(getenv(), ['INPOST_FAKE_DIR' => $dir]);
 $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__.'/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
 for ($i = 0; $i < 50; $i++) { $s = @fsockopen('127.0.0.1', $port, $en, $es, 0.1); if ($s) { fclose($s); break; } usleep(100000); }
 file_put_contents("$dir/inpost-global.json", json_encode(['client_id' => 'test-id', 'secret' => 'test-secret', 'api' => 'production']));
 chmod("$dir/inpost-global.json", 0600);
 putenv("INPOST_TEST_BASE=http://127.0.0.1:$port");
 putenv("PUDO_TEST_GLOBAL_BASE=http://127.0.0.1:$port");
 $stop = function () use ($proc, $dir) { proc_terminate($proc); proc_close($proc); exec('rm -rf '.escapeshellarg($dir)); };
 return ["http://127.0.0.1:$port", $dir, $stop];
}
function inpostFakeLog(string $dir): array {
 return is_file("$dir/log.jsonl") ? array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)file_get_contents("$dir/log.jsonl")))) : [];
}
