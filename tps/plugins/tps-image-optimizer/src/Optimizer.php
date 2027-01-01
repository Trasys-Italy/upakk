<?php
declare(strict_types=1);
/**
 * TPS Image Optimizer — cartelle delle foto, varianti, indice e lavori.
 *
 * Aree:
 *  - media    <sito>/media/**                 foto caricate dall'editor del Core → varianti WebP/AVIF accanto all'originale
 *  - catalog  <privato>/catalog/media/*      foto dei prodotti dell'e-commerce   → varianti (servite da shop/api.php?action=img&w=)
 *  - site     resto del sito pubblicato        foto della build (tema, /foto/ Wikimedia, /brand/…) → solo controllo: la build
 *             le sovrascrive a ogni pubblicazione, le varianti vanno create in build (scripts/fetch-photos.mjs per /foto/)
 * Mai: /backend/, /_tps/, file e cartelle nascosti, collegamenti simbolici. Gli originali non si toccano.
 *
 * File nella cartella privata del plugin: settings.json, audit.json (controllo delle pagine), last-actions.json.
 */
final class TpsImgOptimizer
{
    public const DEFAULTS = ['widths' => '480,800,1200,1600', 'webp_q' => 75, 'avif_q' => 50, 'avif' => 1, 'max_kb' => 200, 'batch_seconds' => 120, 'host' => '', 'docroot' => '', 'auto_fix' => 0]; // auto_fix riscrive le pagine pubblicate: si accende solo dal pannello
    /** Dal pannello al massimo 20 secondi (la sessione resta bloccata): il resto lo fa il cron. */
    public const MANUAL_SECONDS = 20;
    /** Subito dopo un caricamento (servizio images.optimize). */
    public const UPLOAD_SECONDS = 15;
    /** Cartelle del sito mai lette. */
    public const SKIP_DIRS = ['backend', '_tps', 'media', 'cgi-bin', 'node_modules'];
    public const MAX_SITE_FILES = 20000;
    /** Nome di una variante di un file del Core: <id>-<6 o 12 esadecimali>-<w>.webp|avif (editor, anagrafica prodotti). */
    public const CORE_VARIANT = '/^(.+-[a-f0-9]{6}(?:[a-f0-9]{6})?)-(\d{2,4})\.(webp|avif)$/D';

    public function __construct(public readonly TpsImgDb $db, public readonly string $dataDir, private readonly string $pluginDir)
    {
        if (!is_dir($dataDir) && !mkdir($dataDir, 0700, true) && !is_dir($dataDir)) throw new RuntimeException('cartella dati del plugin');
    }

    // ------------------------------------------------------------------ impostazioni

    public function settings(): array
    {
        $s = array_replace(self::DEFAULTS, $this->readJson('settings.json'));
        if ($s['docroot'] === '') $s['docroot'] = dirname($this->pluginDir, 3); // backend/plugins/<id> → cartella del sito
        if ($s['host'] === '') $s['host'] = self::detectHost();
        return $s;
    }

    public function saveSettings(array $in): void
    {
        $clean = [];
        if (isset($in['widths'])) {
            $w = array_values(array_unique(array_map('intval', preg_split('/[\s,;]+/', trim((string)$in['widths']), -1, PREG_SPLIT_NO_EMPTY) ?: [])));
            sort($w);
            if (!$w || count($w) > 8 || min($w) < 160 || max($w) > 3840) throw new InvalidArgumentException('Larghezze non valide: da 1 a 8 numeri tra 160 e 3840 (es. 480,800,1200,1600).');
            $clean['widths'] = implode(',', $w);
        }
        foreach (['webp_q' => [40, 95], 'avif_q' => [20, 90], 'max_kb' => [50, 2000], 'batch_seconds' => [20, 600]] as $k => [$lo, $hi]) {
            if (!isset($in[$k])) continue;
            $v = (int)$in[$k];
            if ($v < $lo || $v > $hi) throw new InvalidArgumentException("Valore non valido per $k: da $lo a $hi.");
            $clean[$k] = $v;
        }
        if (array_key_exists('avif', $in)) $clean['avif'] = (int)!empty($in['avif']);
        if (array_key_exists('auto_fix', $in)) $clean['auto_fix'] = (int)!empty($in['auto_fix']);
        if (isset($in['host'])) { $h = strtolower(trim((string)$in['host'])); if ($h !== '' && !preg_match('/^[a-z0-9.-]{3,190}$/D', $h)) throw new InvalidArgumentException('Host non valido.'); $clean['host'] = $h; }
        $this->writeJson('settings.json', array_replace($this->readJson('settings.json'), $clean));
    }

    public static function detectHost(): string
    {
        if (defined('WEB_CORE_ENVIRONMENT') && function_exists('webCoreHost')) { try { return (string)webCoreHost((string)WEB_CORE_ENVIRONMENT); } catch (Throwable) {} }
        return (string)preg_replace('/:\d+$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
    }

    /** @return list<int> */
    public function widths(): array { return array_map('intval', explode(',', (string)$this->settings()['widths'])); }

    /** Formati da creare (solo quelli che il server sa scrivere). @return list<string> */
    public function types(): array
    {
        $s = $this->settings();
        return array_values(array_filter(['avif', 'webp'], fn($t) => ($t !== 'avif' || $s['avif']) && TpsImgEncoder::canWrite($t)));
    }

    public function quality(): array { $s = $this->settings(); return ['webp' => (int)$s['webp_q'], 'avif' => (int)$s['avif_q']]; }

    public function privateDir(): string { return dirname($this->dataDir, 2); } // <privato>/plugin-data/<id>

    /** Aree con la loro cartella. @return array<string,array{root:string,mode:string,label:string}> */
    public function areas(): array
    {
        $doc = rtrim($this->settings()['docroot'], '/');
        return [
            'media' => ['root' => $doc . '/media', 'mode' => 'variants', 'label' => 'Foto dell\'editor (/media/)'],
            'catalog' => ['root' => $this->privateDir() . '/catalog/media', 'mode' => 'variants', 'label' => 'Foto dei prodotti (e-commerce)'],
            'site' => ['root' => $doc, 'mode' => 'check', 'label' => 'Foto della build (tema, /foto/, /brand/…)'],
        ];
    }

    // ------------------------------------------------------------------ scansione

    /**
     * Originali raster di un'area (JPG, PNG, WebP), escluse le varianti e i file nascosti; niente collegamenti simbolici.
     * @return Generator<int,string>
     */
    public function originals(string $area): Generator
    {
        $a = $this->areas()[$area] ?? throw new InvalidArgumentException('area sconosciuta');
        $root = realpath($a['root']);
        if ($root === false || !is_dir($root)) return;
        $stack = [$root];
        $n = 0;
        while ($stack) {
            $dir = array_pop($stack);
            $items = @scandir($dir);
            if ($items === false) continue;
            foreach ($items as $name) {
                if ($name === '.' || $name === '..' || $name[0] === '.') continue;
                $p = $dir . '/' . $name;
                if (is_link($p)) continue;
                if (is_dir($p)) {
                    if ($area === 'site' && $dir === $root && in_array($name, self::SKIP_DIRS, true)) continue;
                    if ($area === 'site' && is_file($p . '/backend/site-config.php')) continue; // un altro sito dentro la cartella
                    if (substr_count(substr($p, strlen($root)), '/') <= 8) $stack[] = $p;
                    continue;
                }
                if (!preg_match(TpsImageVariants::ORIGINAL, $name) || TpsImageVariants::isVariant($p)) continue;
                // aree con varianti: una variante orfana (originale cancellato) non diventa un originale
                if ($a['mode'] === 'variants' && preg_match(self::CORE_VARIANT, $name)) continue;
                if ($area === 'site' && ++$n > self::MAX_SITE_FILES) return;
                yield $p;
            }
        }
    }

    /**
     * Varianti orfane (originale cancellato) di un'area con varianti: solo nomi del Core (<id>-<6 o 12 esadecimali>-<w>.webp|avif)
     * e larghezze di questo plugin, così un file caricato a mano con un nome simile non si tocca. @return list<string>
     */
    public function orphans(string $area): array
    {
        $a = $this->areas()[$area];
        $root = realpath($a['root']);
        if ($a['mode'] !== 'variants' || $root === false) return [];
        $out = [];
        $widths = array_flip($this->widths());
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isLink() || !$f->isFile() || !preg_match(self::CORE_VARIANT, $f->getFilename(), $m)) continue;
            if (!isset($widths[(int)$m[2]])) continue;
            $has = false;
            foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) if (is_file($f->getPath() . '/' . $m[1] . '.' . $ext)) { $has = true; break; }
            if (!$has) $out[] = $f->getPathname();
        }
        return $out;
    }

    /** Percorso mostrato nel pannello e chiave dell'indice. */
    public function relPath(string $area, string $file): string
    {
        $root = (string)realpath($this->areas()[$area]['root']);
        $rel = ltrim(substr($file, strlen($root)), '/');
        return match ($area) { 'media' => '/media/' . $rel, 'site' => '/' . $rel, default => $rel };
    }

    /** Area con varianti che contiene il file (dopo realpath), o null. */
    public function areaOf(string $file): ?string
    {
        $real = realpath($file);
        if ($real === false || is_link($file)) return null;
        foreach ($this->areas() as $id => $a) {
            if ($a['mode'] !== 'variants') continue;
            $root = realpath($a['root']);
            if ($root !== false && str_starts_with($real, $root . '/')) return $id;
        }
        return null;
    }

    // ------------------------------------------------------------------ varianti

    /** Una foto ha varianti da creare o rifare? (solo intestazione e date dei file: nessuna apertura) */
    public function needsWork(string $file): bool
    {
        $info = @getimagesize($file);
        if (!$info) return false;
        $w = (int)$info[0];
        if ($info[2] === IMAGETYPE_JPEG && in_array(TpsImgEncoder::orientation($file), [6, 8], true)) $w = (int)$info[1];
        $mtime = (int)filemtime($file);
        foreach (TpsImgEncoder::plan($file, $w, $this->widths(), $this->types()) as [, , $path]) if (TpsImgEncoder::stale($path, $mtime)) return true;
        return false;
    }

    /** Crea le varianti di una foto e aggiorna l'indice. */
    public function optimizeFile(string $area, string $file, ?float $deadline = null): array
    {
        $r = TpsImgEncoder::variants($file, $this->widths(), $this->types(), $this->quality(), $deadline);
        $this->index($area, $file, $r);
        return $r;
    }

    /** Riga dell'indice di una foto (con il risultato dell'encoder o leggendo le varianti già presenti). */
    private function index(string $area, string $file, ?array $r = null): void
    {
        clearstatcache(true, $file);
        $info = @getimagesize($file);
        $vars = [];
        foreach (TpsImageVariants::files($file) as $type => $list) foreach ($list as $v) $vars[] = ['w' => $v['w'], 'type' => $type, 'bytes' => (int)filesize($v['file'])];
        $webp = array_values(array_filter($vars, fn($v) => $v['type'] === 'webp'));
        usort($webp, fn($a, $b) => $a['w'] <=> $b['w']);
        // peso "tipico": la variante WebP più larga fino a 1200 px (quella che scarica un telefono o un portatile)
        $typical = 0;
        foreach ($webp as $v) if ($v['w'] <= 1200 || $typical === 0) $typical = $v['bytes'];
        $w = (int)($r['width'] ?? ($info[0] ?? 0));
        $planned = count(TpsImgEncoder::plan($file, $w ?: 1, $this->widths(), $this->types()));
        $status = match (true) {
            $area === 'site' => 'build',
            !$info => 'error',
            ($r['error'] ?? '') !== '' => 'error',
            ($r['pending'] ?? 0) > 0 => 'pending',
            $planned === 0 => 'small',
            count($vars) >= $planned => 'ok',
            default => 'pending',
        };
        $this->db->putFile($area, $this->relPath($area, $file), ['width' => $w, 'height' => (int)($r['height'] ?? ($info[1] ?? 0)), 'bytes' => (int)filesize($file), 'mtime' => (int)filemtime($file),
            'variants' => count($vars), 'var_bytes' => array_sum(array_column($vars, 'bytes')), 'typical' => $typical, 'status' => $status,
            'message' => (string)($r['error'] ?? ($status === 'small' ? 'già più stretta di ' . min($this->widths()) . ' px' : ''))], $this->now());
    }

    // ------------------------------------------------------------------ lavori

    public function now(): string { return gmdate('Y-m-d H:i:s'); }

    /** Esegue un lavoro registrandone l'esito. $deadline: microtime limite (pannello); null = tempo del cron. */
    public function job(string $name, ?float $deadline = null): string
    {
        try {
            $msg = match ($name) {
                'optimize' => $this->jobOptimize($deadline ?? microtime(true) + (int)$this->settings()['batch_seconds']),
                'index' => $this->jobIndex($deadline),
                'audit' => $this->jobAudit($deadline),
                default => throw new InvalidArgumentException('lavoro sconosciuto'),
            };
            $this->db->logRun($name, true, $msg, $this->now());
            return $msg;
        } catch (Throwable $e) {
            $this->db->logRun($name, false, mb_substr($e->getMessage(), 0, 400), $this->now());
            throw $e;
        }
    }

    /** Varianti delle foto nuove o cambiate (editor ed e-commerce), a lotti fino alla scadenza; varianti orfane cancellate. */
    private function jobOptimize(float $deadline): string
    {
        if (!$this->types()) throw new RuntimeException('il server non sa scrivere WebP (GD senza WebP): nessuna variante possibile');
        $done = $made = $errors = $left = $removed = 0;
        $err = '';
        foreach (['media', 'catalog'] as $area) {
            $known = [];
            foreach ($this->db->rows('SELECT uh, mtime, bytes, status FROM ' . $this->db->t('files') . ' WHERE area=?', [$area]) as $row) $known[$row['uh']] = $row;
            $seen = [];
            $complete = true;
            foreach ($this->originals($area) as $file) {
                $uh = sha1($area . ':' . $this->relPath($area, $file));
                $seen[$uh] = true;
                $k = $known[$uh] ?? null;
                $changed = !$k || (int)$k['mtime'] !== (int)filemtime($file) || (int)$k['bytes'] !== (int)filesize($file);
                if (!$this->needsWork($file)) {
                    if ($changed || in_array($k['status'] ?? '', ['pending', 'error'], true)) $this->index($area, $file);
                    continue;
                }
                if (microtime(true) > $deadline) { $left++; $complete = false; continue; }
                $r = $this->optimizeFile($area, $file, $deadline);
                $done++; $made += $r['made'];
                if ($r['error'] !== '') { $errors++; $err = $err ?: basename($file) . ': ' . $r['error']; }
                if ($r['pending'] > 0 && $r['error'] === '') $left++;
            }
            if ($complete) $this->db->prune($area, $seen);
            foreach ($this->orphans($area) as $o) if (@unlink($o)) $removed++;
        }
        $this->writeJson('state.json', ['optimized_at' => $this->now(), 'left' => $left] + $this->readJson('state.json'));
        return sprintf('%d foto lavorate, %d varianti create%s%s%s', $done, $made, $left ? ", $left in coda per il prossimo giro" : ', nessuna in coda',
            $removed ? ", $removed varianti orfane cancellate" : '', $errors ? ", $errors errori ($err)" : '');
    }

    /** Indice delle foto della build (solo controllo): pesi, misure, varianti già presenti. */
    private function jobIndex(?float $deadline = null): string
    {
        $seen = [];
        $n = 0;
        $complete = true;
        foreach ($this->originals('site') as $file) {
            if ($deadline !== null && microtime(true) > $deadline) { $complete = false; break; }
            $seen[sha1('site:' . $this->relPath('site', $file))] = true;
            $this->index('site', $file);
            $n++;
        }
        if ($complete) $this->db->prune('site', $seen);
        return "Indice delle foto della build: $n file" . ($complete ? '' : ' (fermato per tempo: il resto di notte)');
    }

    private function jobAudit(?float $deadline = null): string
    {
        $s = $this->settings();
        $audit = new TpsImgAudit($s['docroot'], $s['host'], (int)$s['max_kb']);
        $a = $audit->run($this->now(), $deadline);
        $fixed = 0;
        // Correzione automatica, se accesa nelle Impostazioni (parametri Google): applica le correzioni sicure
        // e ricontrolla, così il pannello mostra solo gli errori residui veri.
        if (!empty($s['auto_fix']) && $a['counts']) {
            $r = (new TpsImgFixer($s['docroot'], $s['host'], (int)$s['webp_q']))->fixAll($a);
            $fixed = $r['fixed'];
            if ($fixed) {
                $this->logFixes($r['notes']);
                $a = $audit->run($this->now(), $deadline);
            }
        }
        $this->writeJson('audit.json', $a);
        $err = 0;
        foreach ($a['counts'] as $code => $c) if ((TpsImgAudit::LABELS[$code][1] ?? '') === 'error') $err += $c;
        return sprintf('Regole Google: %d pagine, %d foto, %d errori, %d segnalazioni%s%s', $a['pages'], $a['images'], $err, array_sum($a['counts']) - $err,
            $fixed ? ", $fixed correzioni automatiche applicate" : '', $a['partial'] ? ' (controllo parziale per tempo)' : '');
    }

    /** Pulsante «Correggi errore»: una correzione singola, validata contro l'ultimo controllo. */
    public function fixOne(string $code, string $page, string $img): array
    {
        $audit = $this->readJson('audit.json');
        $known = false;
        foreach ((array)($audit['issues'][$code] ?? []) as $x) if (($x['page'] ?? '') === $page && ($x['img'] ?? '') === $img) $known = true;
        if (!$known) return ['ok' => false, 'msg' => 'Errore non presente nell\'ultimo controllo: premi "Controlla le pagine adesso" e riprova.'];
        $s = $this->settings();
        $r = (new TpsImgFixer($s['docroot'], $s['host'], (int)$s['webp_q']))->fix($code, $page, $img);
        if ($r['ok']) {
            $this->logFixes(["$code $page $img: " . $r['msg']]);
            $a = (new TpsImgAudit($s['docroot'], $s['host'], (int)$s['max_kb']))->run($this->now());
            $this->writeJson('audit.json', $a);
        }
        return $r;
    }

    /** Registro correzioni (fixes.json, cartella privata, nessun segreto): reversibili, originali intatti. */
    private function logFixes(array $notes): void
    {
        $log = $this->readJson('fixes.json');
        foreach ($notes as $n) $log[] = ['at' => $this->now(), 'note' => mb_substr((string)$n, 0, 300)];
        $this->writeJson('fixes.json', array_slice($log, -200));
    }

    /** Servizio images.optimize: varianti subito dopo un caricamento (solo file delle aree con varianti). */
    public function optimizeNow(string $file): array
    {
        $area = $this->areaOf($file);
        if ($area === null || !preg_match(TpsImageVariants::ORIGINAL, $file)) return ['made' => 0, 'error' => 'file fuori dalle cartelle gestite'];
        if (!$this->types()) return ['made' => 0, 'error' => 'WebP non disponibile'];
        return $this->optimizeFile($area, (string)realpath($file), microtime(true) + self::UPLOAD_SECONDS);
    }

    // ------------------------------------------------------------------ cruscotto

    /** Totali per area. @return array<string,array{files:int,bytes:int,var_bytes:int,variants:int,saved:int,pending:int,errors:int}> */
    public function totals(): array
    {
        $out = [];
        foreach ($this->db->rows('SELECT area, COUNT(*) files, SUM(bytes) bytes, SUM(var_bytes) var_bytes, SUM(variants) variants,'
            . " SUM(CASE WHEN typical>0 AND typical<bytes THEN bytes-typical ELSE 0 END) saved, SUM(CASE WHEN status='pending' THEN 1 ELSE 0 END) pending,"
            . " SUM(CASE WHEN status='error' THEN 1 ELSE 0 END) errors FROM " . $this->db->t('files') . ' GROUP BY area') as $r)
            $out[$r['area']] = array_map('intval', array_diff_key($r, ['area' => 1]));
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public function heaviest(int $n = 20): array
    {
        return $this->db->rows('SELECT area, path, width, height, bytes, variants, typical, status, message FROM ' . $this->db->t('files') . ' ORDER BY bytes DESC LIMIT ' . max(1, min(100, $n)));
    }

    /** @return list<array<string,mixed>> */
    public function runs(int $n = 15): array
    {
        return $this->db->rows('SELECT job, started_at, ok, message FROM ' . $this->db->t('runs') . ' ORDER BY id DESC LIMIT ' . max(1, min(100, $n)));
    }

    public function lastOk(string $job): ?string
    {
        $v = $this->db->one('SELECT MAX(started_at) FROM ' . $this->db->t('runs') . ' WHERE job=? AND ok=1', [$job]);
        return $v ? (string)$v : null;
    }

    // ------------------------------------------------------------------ file privati

    public function readJson(string $name): array
    {
        $f = $this->dataDir . '/' . $name;
        $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        return is_array($j) ? $j : [];
    }

    public function writeJson(string $name, array $data): void
    {
        $f = $this->dataDir . '/' . $name;
        $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @chmod($tmp, 0600);
        rename($tmp, $f);
    }
}
