<?php
declare(strict_types=1);
/**
 * TPS SEO Manager — traffico dai log di accesso di Apache (formato "combined" di cPanel).
 *
 * Privacy: nessun cookie, nessuno script nelle pagine. L'indirizzo IP serve solo per contare i visitatori unici del giorno:
 * se ne tiene un'impronta troncata (16 caratteri) con un sale casuale del giorno, che viene cancellato il giorno dopo.
 * Senza il sale l'impronta non è riconducibile all'IP. Non si salvano IP, user agent completi né query string.
 *
 * Lettura incrementale: si ricorda posizione e inode del file; se il file è stato ruotato (inode diverso o più corto)
 * si riparte dall'inizio.
 */
final class TpsSeoAccessLog
{
    public const LINE = '/^(\S+) \S+ \S+ \[([^\]]+)\] "([A-Z]{3,8}) (\S+)[^"]*" (\d{3}) (\S+) "((?:[^"\\\\]|\\\\.)*)" "((?:[^"\\\\]|\\\\.)*)"/';

    /** Bot noti: nome => [regex sul user agent, categoria]. L'ordine conta. */
    public const BOTS = [
        'Google' => ['/Googlebot|Google-InspectionTool|GoogleOther|Storebot-Google|AdsBot-Google|APIs-Google|Mediapartners-Google/i', 'search'],
        'Bing' => ['/bingbot|BingPreview|msnbot|adidxbot/i', 'search'],
        'Apple' => ['/Applebot/i', 'search'],
        'DuckDuckGo' => ['/DuckDuckBot|DuckAssistBot/i', 'search'],
        'Yandex' => ['/YandexBot|YandexImages/i', 'search'],
        'Baidu' => ['/Baiduspider/i', 'search'],
        'Seznam/Qwant' => ['/SeznamBot|Qwantify|Qwantbot/i', 'search'],
        'OpenAI' => ['/GPTBot|ChatGPT-User|OAI-SearchBot/i', 'ai'],
        'Anthropic' => ['/ClaudeBot|Claude-User|Claude-SearchBot|anthropic-ai/i', 'ai'],
        'Perplexity' => ['/PerplexityBot|Perplexity-User/i', 'ai'],
        'Meta AI' => ['/meta-externalagent|meta-externalfetcher/i', 'ai'],
        'Common Crawl' => ['/CCBot/i', 'ai'],
        'ByteDance' => ['/Bytespider/i', 'ai'],
        'Amazon' => ['/Amazonbot/i', 'ai'],
        'Social (anteprime)' => ['/facebookexternalhit|facebookcatalog|Twitterbot|LinkedInBot|Pinterestbot|WhatsApp|TelegramBot|Slackbot|Discordbot|SkypeUriPreview/i', 'other'],
        'Strumenti SEO' => ['/AhrefsBot|SemrushBot|MJ12bot|DotBot|DataForSeoBot|BLEXBot|serpstatbot|Screaming Frog|SeekportBot|rogerbot|PetalBot/i', 'other'],
        'Altri bot' => ['/bot\b|bot\/|crawl|spider|slurp|scrapy|curl\/|wget|python|java\/|go-http|httpclient|okhttp|axios|node-fetch|headless|phantom|lighthouse|pingdom|uptime|monitor|preview|scanner|zgrab|masscan|nuclei|libwww|perl/i', 'other'],
    ];

    /** Motori di ricerca, AI e social riconosciuti dal referrer (host senza www.). */
    public const SEARCH = ['google' => 'Google', 'bing.com' => 'Bing', 'duckduckgo.com' => 'DuckDuckGo', 'search.yahoo' => 'Yahoo', 'yahoo.com' => 'Yahoo',
        'ecosia.org' => 'Ecosia', 'yandex' => 'Yandex', 'baidu.com' => 'Baidu', 'search.brave.com' => 'Brave', 'qwant.com' => 'Qwant', 'startpage.com' => 'Startpage',
        'seznam.cz' => 'Seznam', 'onet.pl' => 'Onet', 'wp.pl' => 'WP.pl', 'libero.it' => 'Libero', 'virgilio.it' => 'Virgilio'];
    public const AI = ['chatgpt.com' => 'ChatGPT', 'chat.openai.com' => 'ChatGPT', 'perplexity.ai' => 'Perplexity', 'gemini.google.com' => 'Gemini', 'bard.google.com' => 'Gemini',
        'copilot.microsoft.com' => 'Copilot', 'claude.ai' => 'Claude', 'you.com' => 'You.com', 'chat.mistral.ai' => 'Mistral', 'deepseek.com' => 'DeepSeek', 'chat.deepseek.com' => 'DeepSeek'];
    public const SOCIAL = ['facebook.com' => 'Facebook', 'fb.com' => 'Facebook', 'fb.me' => 'Facebook', 'instagram.com' => 'Instagram', 't.co' => 'X', 'x.com' => 'X', 'twitter.com' => 'X',
        'linkedin.com' => 'LinkedIn', 'lnkd.in' => 'LinkedIn', 'pinterest' => 'Pinterest', 'pin.it' => 'Pinterest', 'tiktok.com' => 'TikTok', 'youtube.com' => 'YouTube',
        'reddit.com' => 'Reddit', 'whatsapp.com' => 'WhatsApp', 'wa.me' => 'WhatsApp', 't.me' => 'Telegram', 'threads.net' => 'Threads', 'bsky.app' => 'Bluesky'];

    /** Prefissi che non sono pagine del sito. */
    private const NOT_PAGES = ['/backend', '/api/', '/_astro/', '/cdn-cgi/', '/.well-known/', '/wp-', '/xmlrpc', '/cgi-bin', '/.env', '/.git'];

    /** @param list<string> $ownHosts host del sito (con e senza www) */
    public function __construct(private readonly TpsSeoDb $db, private readonly array $ownHosts, private readonly string $timezone, private readonly string $saltDir) {}

    /**
     * Legge le righe nuove del log e aggiorna gli aggregati.
     * $totalsOnly: aggiorna solo gli accessi totali (recupero dei dati già letti prima della 0.6.0, senza contare due volte le visite).
     * @param array{path?:string,inode?:int,offset?:int} $state
     * @return array{state:array,lines:int,views:int,bots:int,skipped:int,rotated:bool}
     */
    public function ingest(string $file, array $state, int $maxBytes = 60_000_000, bool $totalsOnly = false): array
    {
        if (!is_file($file) || !is_readable($file)) throw new RuntimeException('log non leggibile: ' . basename($file));
        clearstatcache(true, $file);
        $st = stat($file);
        $inode = (int)($st['ino'] ?? 0); $size = (int)($st['size'] ?? 0);
        $offset = (int)($state['offset'] ?? 0);
        $rotated = ($state['path'] ?? '') !== $file || (int)($state['inode'] ?? -1) !== $inode || $offset > $size;
        if ($rotated) $offset = 0;
        $fh = fopen($file, 'rb');
        if (!$fh) throw new RuntimeException('log non apribile');
        fseek($fh, $offset);
        $res = ['lines' => 0, 'views' => 0, 'bots' => 0, 'skipped' => 0];
        $acc = new TpsSeoAccumulator();
        $read = 0; $hits = [];
        while ($read < $maxBytes && ($line = fgets($fh, 16384)) !== false) {
            if (!str_ends_with($line, "\n")) break; // riga ancora in scrittura: la si legge al prossimo giro
            $read += strlen($line);
            $res['lines']++;
            $hit = $this->parse($line);
            if ($hit === null) { $res['skipped']++; continue; }
            $hits[] = $hit;
        }
        fclose($fh);
        // 1° giro: chi ha aperto il pannello (/backend) quel giorno è della squadra: le sue visite al sito non contano
        $days = array_values(array_unique(array_column($hits, 'day')));
        if ($days) {
            $in = implode(',', array_fill(0, count($days), '?'));
            foreach ($this->db->rows('SELECT day, h FROM ' . $this->db->t('vis') . " WHERE day IN ($in) AND h LIKE 's%'", $days) as $r) $acc->staff[(string)$r['day']][(string)$r['h']] = false;
        }
        foreach ($hits as $hit) {
            if (str_starts_with(strtolower($hit['path']), '/backend') && self::bot($hit['ua']) === null) {
                $k = $this->staffKey($hit['day'], $hit['ip']);
                if (!isset($acc->staff[$hit['day']][$k])) $acc->staff[$hit['day']][$k] = true; // true = nuovo, da salvare
            }
        }
        $res['staff'] = 0;
        foreach ($hits as $hit) {
            $this->total($hit, $acc);
            if ($totalsOnly) continue;
            $kind = $this->record($hit, $acc);
            if ($kind === 'view') $res['views']++; elseif ($kind === 'bot') $res['bots']++; elseif ($kind === 'staff') $res['staff']++;
        }
        $this->flush($acc);
        return $res + ['state' => ['path' => $file, 'inode' => $inode, 'offset' => $offset + $read], 'rotated' => $rotated];
    }

    /** @return ?array{ip:string,day:string,method:string,path:string,query:string,status:int,bytes:int,ref:string,ua:string} */
    public function parse(string $line): ?array
    {
        if (!preg_match(self::LINE, $line, $m)) return null;
        $t = DateTimeImmutable::createFromFormat('d/M/Y:H:i:s O', $m[2]);
        if (!$t) return null;
        $day = $t->setTimezone(new DateTimeZone($this->timezone))->format('Y-m-d');
        $target = $m[4];
        if (preg_match('#^https?://[^/]+(/.*)?$#i', $target, $abs)) $target = $abs[1] ?? '/';
        $q = '';
        if (($p = strpos($target, '?')) !== false) { $q = substr($target, $p + 1); $target = substr($target, 0, $p); }
        if (($p = strpos($target, '#')) !== false) $target = substr($target, 0, $p);
        $path = rawurldecode($target);
        if ($path === '' || $path[0] !== '/' || !mb_check_encoding($path, 'UTF-8')) return null;
        return ['ip' => $m[1], 'day' => $day, 'method' => $m[3], 'path' => mb_substr($path, 0, 300), 'query' => $q, 'status' => (int)$m[5],
            'bytes' => ctype_digit($m[6]) ? (int)$m[6] : 0,
            'ref' => stripcslashes($m[7]) === '-' ? '' : stripcslashes($m[7]), 'ua' => stripcslashes($m[8]) === '-' ? '' : stripcslashes($m[8])];
    }

    /** È una pagina del sito (non un file statico, non il pannello)? */
    public static function isPage(string $path): bool
    {
        foreach (self::NOT_PAGES as $p) if (str_starts_with(strtolower($path), $p)) return false;
        $base = basename($path);
        return str_ends_with($path, '/') || str_ends_with($base, '.html') || !str_contains($base, '.');
    }

    /** @return ?array{0:string,1:string} [nome, categoria] se il user agent è un bot */
    public static function bot(string $ua): ?array
    {
        if (trim($ua) === '') return ['Altri bot', 'other'];
        foreach (self::BOTS as $name => [$re, $cat]) if (preg_match($re, $ua)) return [$name, $cat];
        return null;
    }

    public static function device(string $ua): string
    {
        if (preg_match('/iPad|Tablet|Nexus (7|9|10)|SM-T\d|Kindle|Silk/i', $ua)) return 'tablet';
        if (preg_match('/Mobi|iPhone|Android.+Mobile|Windows Phone|Opera Mini/i', $ua)) return 'mobile';
        return 'desktop';
    }

    public static function lang(string $path): string
    {
        return preg_match('#^/(en|pl|es|fr|de)(/|$)#', $path, $m) ? $m[1] : 'it';
    }

    /**
     * Canale e fonte di un ingresso dal referrer (null = navigazione interna).
     * @return ?array{0:string,1:string}
     */
    public function channel(string $ref, string $query): ?array
    {
        parse_str($query, $qs);
        $utm = is_string($qs['utm_source'] ?? null) ? mb_substr(strtolower(trim($qs['utm_source'])), 0, 50) : '';
        $medium = is_string($qs['utm_medium'] ?? null) ? strtolower($qs['utm_medium']) : '';
        $camp = is_string($qs['utm_campaign'] ?? null) ? mb_substr(strtolower(trim($qs['utm_campaign'])), 0, 60) : '';
        if ($utm !== '') {
            $src = $camp !== '' ? $utm . ' · ' . $camp : $utm; // la campagna resta visibile (newsletter e post social)
            if (str_contains($medium, 'mail') || str_contains($utm, 'newsletter')) return ['Email', $src];
            if (preg_match('/facebook|instagram|tiktok|social|whatsapp|pinterest|linkedin|telegram|youtube/', $utm . ' ' . $medium)) return ['Social', $src];
            return ['Campagne', $src];
        }
        if ($ref === '') return ['Diretto', '(diretto)'];
        if (str_starts_with($ref, 'android-app://')) {
            if (str_contains($ref, 'googlequicksearchbox')) return ['Ricerca', 'Google'];
            return ['Siti esterni', mb_substr(substr($ref, 14), 0, 120)];
        }
        $host = strtolower((string)parse_url($ref, PHP_URL_HOST));
        if ($host === '') return ['Diretto', '(diretto)'];
        if (in_array($host, $this->ownHosts, true)) return null;
        $h = preg_replace('/^(www|m|l|lm|mobile)\./', '', $host);
        foreach (self::AI as $k => $name) if ($h === $k || str_ends_with($h, '.' . $k)) return ['AI', $name];
        foreach (self::SEARCH as $k => $name) if (preg_match('/(^|\.)' . preg_quote($k, '/') . '(\.|$)/', $h)) return ['Ricerca', $name];
        foreach (self::SOCIAL as $k => $name) if (preg_match('/(^|\.)' . preg_quote($k, '/') . '(\.|$)/', $h)) return ['Social', $name];
        return ['Siti esterni', mb_substr($h, 0, 120)];
    }

    /** Tipi di richiesta degli accessi totali, nell'ordine in cui si mostrano. */
    public const KINDS = ['page' => 'Pagine viste da persone', 'file' => 'File delle pagine (immagini, stili, script)', 'bot' => 'Bot e crawler', 'staff' => 'Squadra (visite al sito)', 'panel' => 'Pannello di gestione (/backend)'];

    /** Tipo di richiesta per gli accessi totali: ogni riga valida del log conta, anche bot, file e pannello. */
    public function kind(array $hit, array $staff): string
    {
        if (self::bot($hit['ua']) !== null) return 'bot';
        if (str_starts_with(strtolower($hit['path']), '/backend')) return 'panel';
        if (isset($staff[$hit['day']][$this->staffKey($hit['day'], $hit['ip'])])) return 'staff';
        return self::isPage($hit['path']) ? 'page' : 'file';
    }

    /** Accessi totali: ogni richiesta del log, per tipo ed esito, più gli indirizzi diversi del giorno (impronta col sale, come i visitatori). */
    private function total(array $hit, TpsSeoAccumulator $acc): void
    {
        $k = $this->kind($hit, $acc->staff);
        $t = &$acc->totals[$hit['day']][$k];
        $t ??= ['hits' => 0, 's2xx' => 0, 's3xx' => 0, 's4xx' => 0, 's5xx' => 0, 'bytes' => 0];
        $t['hits']++;
        $s = $hit['status'];
        $t[$s >= 500 ? 's5xx' : ($s >= 400 ? 's4xx' : ($s >= 300 ? 's3xx' : 's2xx'))]++;
        $t['bytes'] += $hit['bytes'] ?? 0;
        unset($t);
        if ($s >= 500) { // spaccato 5xx per codice e percorso (path già senza query string)
            $e = &$acc->serverErrors[$hit['day']][$s . "\0" . $hit['path']];
            $e = ($e ?? 0) + 1;
            unset($e);
        }
        $acc->clients[$hit['day']]['t' . substr(hash('sha256', $this->salt($hit['day']) . "\0all\0" . $hit['ip'] . "\0" . $hit['ua']), 0, 15)] = true;
    }

    /** Aggiunge una richiesta agli aggregati in memoria. @return string view|bot|other */
    private function record(array $hit, TpsSeoAccumulator $acc): string
    {
        $bot = self::bot($hit['ua']);
        $page = self::isPage($hit['path']);
        $s = $hit['status'];
        if ($bot !== null) {
            $b = &$acc->bots[$hit['day']][$bot[0]];
            $b ??= ['hits' => 0, 'pages' => 0, 's3xx' => 0, 's4xx' => 0, 's5xx' => 0];
            $b['hits']++;
            if ($page) $b['pages']++;
            if ($s >= 300 && $s < 400) $b['s3xx']++; elseif ($s >= 400 && $s < 500) $b['s4xx']++; elseif ($s >= 500) $b['s5xx']++;
            unset($b);
            if ($page && $s === 200 && $bot[1] !== 'other') {
                $k = $hit['path'] . "\0" . $bot[0];
                $acc->botPages[$k] = ['path' => $hit['path'], 'bot' => $bot[0], 'day' => max($hit['day'], $acc->botPages[$k]['day'] ?? ''), 'hits' => ($acc->botPages[$k]['hits'] ?? 0) + 1];
            }
            if ($page && $s === 404 && $bot[0] === 'Google') $this->notFound($acc, $hit, false);
            return 'bot';
        }
        if (!$page || !in_array($hit['method'], ['GET', 'HEAD'], true)) return 'other';
        if (isset($acc->staff[$hit['day']][$this->staffKey($hit['day'], $hit['ip'])])) return 'staff';
        if ($s === 404) { $this->notFound($acc, $hit, true); return 'other'; }
        if ($hit['method'] !== 'GET' || ($s !== 200 && $s !== 304)) return 'other';
        $day = $hit['day'];
        $acc->views[$day] = ($acc->views[$day] ?? 0) + 1;
        $acc->visitors[$day][$this->visitorHash($day, $hit['ip'], $hit['ua'])] = true;
        $p = &$acc->pages[$day][$hit['path']];
        $p ??= ['views' => 0, 'entries' => 0, 'search' => 0];
        $p['views']++;
        $ch = $this->channel($hit['ref'], $hit['query']);
        if ($ch !== null) {
            $p['entries']++;
            if ($ch[0] === 'Ricerca') $p['search']++;
            $k = $ch[0] . "\0" . $ch[1];
            $acc->sources[$day][$k] = ($acc->sources[$day][$k] ?? 0) + 1;
        }
        unset($p);
        foreach (['lang' => self::lang($hit['path']), 'device' => self::device($hit['ua'])] as $dim => $val) {
            $acc->dims[$day][$dim . "\0" . $val] = ($acc->dims[$day][$dim . "\0" . $val] ?? 0) + 1;
        }
        return 'view';
    }

    private function notFound(TpsSeoAccumulator $acc, array $hit, bool $human): void
    {
        $n = &$acc->notFound[$hit['day']][$hit['path']];
        $n ??= ['hits' => 0, 'humans' => 0, 'ref' => ''];
        $n['hits']++;
        if ($human) $n['humans']++;
        $host = strtolower((string)parse_url($hit['ref'], PHP_URL_HOST));
        if ($hit['ref'] !== '' && $n['ref'] === '') $n['ref'] = mb_substr(in_array($host, $this->ownHosts, true) ? (string)parse_url($hit['ref'], PHP_URL_PATH) : $host, 0, 200);
        unset($n);
    }

    /** Impronta dell'indirizzo di chi usa il pannello, con il sale del giorno ('s' + 15 caratteri: non si confonde con i visitatori). */
    private function staffKey(string $day, string $ip): string
    {
        return 's' . substr(hash('sha256', $this->salt($day) . "\0staff\0" . $ip), 0, 15);
    }

    /** Impronta del visitatore con il sale del giorno (cancellato dopo due giorni). */
    private function visitorHash(string $day, string $ip, string $ua): string
    {
        return substr(hash('sha256', $this->salt($day) . "\0" . $ip . "\0" . $ua), 0, 16);
    }

    /** @var array<string,string> */ private array $salts = [];
    private function salt(string $day): string
    {
        if (isset($this->salts[$day])) return $this->salts[$day];
        if (!is_dir($this->saltDir)) mkdir($this->saltDir, 0700, true);
        $f = $this->saltDir . '/salt-' . $day . '.key';
        if (!is_file($f)) { file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX); @chmod($f, 0600); }
        return $this->salts[$day] = (string)file_get_contents($f);
    }

    /** Scrive gli aggregati nel database e cancella sali e impronte dei giorni vecchi. */
    private function flush(TpsSeoAccumulator $acc): void
    {
        $db = $this->db;
        $db->pdo->beginTransaction();
        try {
            foreach ($acc->visitors as $day => $set) foreach (array_keys($set) as $h) $db->insertNew('vis', ['day' => $day, 'h' => $h]);
            foreach ($acc->staff as $day => $set) foreach ($set as $h => $new) if ($new) $db->insertNew('vis', ['day' => $day, 'h' => $h]);
            foreach ($acc->views as $day => $v) {
                $vis = (int)$db->one('SELECT COUNT(*) FROM ' . $db->t('vis') . " WHERE day=? AND h NOT LIKE 's%' AND h NOT LIKE 't%'", [$day]);
                $db->add('daily', ['day' => $day], ['views' => $v]);
                $db->put('daily', ['day' => $day], ['visitors' => $vis]);
            }
            foreach ($acc->clients as $day => $set) foreach (array_keys($set) as $h) $db->insertNew('vis', ['day' => $day, 'h' => $h]);
            foreach ($acc->totals as $day => $ks) {
                foreach ($ks as $k => $t) $db->add('hits', ['day' => $day, 'kind' => $k], $t);
                $db->put('hits_days', ['day' => $day], ['clients' => (int)$db->one('SELECT COUNT(*) FROM ' . $db->t('vis') . " WHERE day=? AND h LIKE 't%'", [$day])]);
            }
            foreach ($acc->serverErrors as $day => $es) foreach ($es as $k => $cnt) { [$st, $pth] = explode("\0", $k, 2); $db->add('server_errors', ['day' => $day, 'status' => (int)$st, 'path' => $pth], ['hits' => $cnt]); }
            foreach ($acc->pages as $day => $ps) foreach ($ps as $path => $p) $db->add('pages', ['day' => $day, 'path' => $path], $p);
            foreach ($acc->sources as $day => $ss) foreach ($ss as $k => $v) { [$c, $s] = explode("\0", $k, 2); $db->add('sources', ['day' => $day, 'channel' => $c, 'source' => $s], ['views' => $v]); }
            foreach ($acc->dims as $day => $ds) foreach ($ds as $k => $v) { [$d, $val] = explode("\0", $k, 2); $db->add('dims', ['day' => $day, 'dim' => $d, 'val' => $val], ['views' => $v]); }
            foreach ($acc->bots as $day => $bs) foreach ($bs as $bot => $b) $db->add('bots', ['day' => $day, 'bot' => $bot], $b);
            $bt = $db->t('botpages');
            $bq = $db->pdo->prepare("INSERT INTO $bt (path,bot,last_day,hits) VALUES (?,?,?,?) " . ($db->mysql()
                ? 'ON DUPLICATE KEY UPDATE last_day=GREATEST(last_day,VALUES(last_day)), hits=hits+VALUES(hits)'
                : 'ON CONFLICT(path,bot) DO UPDATE SET last_day=MAX(last_day,excluded.last_day), hits=hits+excluded.hits'));
            foreach ($acc->botPages as $bp) $bq->execute([$bp['path'], $bp['bot'], $bp['day'], $bp['hits']]);
            foreach ($acc->notFound as $day => $ns) foreach ($ns as $path => $n) {
                $db->add('notfound', ['day' => $day, 'path' => $path], ['hits' => $n['hits'], 'humans' => $n['humans']]);
                if ($n['ref'] !== '') $db->exec('UPDATE ' . $db->t('notfound') . " SET referer=? WHERE day=? AND path=? AND referer=''", [$n['ref'], $day, $path]);
            }
            $today = (new DateTimeImmutable('now', new DateTimeZone($this->timezone)))->format('Y-m-d');
            $keep = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
            $db->exec('DELETE FROM ' . $db->t('vis') . ' WHERE day<?', [$keep]);
            $db->pdo->commit();
        } catch (Throwable $e) {
            $db->pdo->rollBack();
            throw $e;
        }
        foreach (glob($this->saltDir . '/salt-*.key') ?: [] as $f) {
            if (preg_match('/salt-(\d{4}-\d{2}-\d{2})\.key$/', $f, $m) && $m[1] < ($keep ?? '')) @unlink($f);
        }
    }

    /**
     * Trova il log del sito nella home dell'account (cPanel: ~/access-logs/<dominio>-ssl_log;
     * per un dominio aggiuntivo il nome è <dominio>.<dominio principale>-ssl_log).
     * @return list<string>
     */
    public static function candidates(string $home, string $host): array
    {
        $bare = preg_replace('/^www\./', '', strtolower($host));
        $out = [];
        foreach (glob(rtrim($home, '/') . '/access-logs/*') ?: [] as $f) {
            $b = strtolower(basename($f));
            if (!str_ends_with($b, '-ssl_log')) continue;
            $name = substr($b, 0, -8);
            if ($name === $bare || $name === 'www.' . $bare || str_starts_with($name, preg_replace('/\.[a-z]+$/', '', $bare) . '.') && !str_starts_with($name, 'staging.')) $out[] = $f;
        }
        usort($out, fn($a, $b) => (str_starts_with(strtolower(basename($a)), $bare) ? 0 : 1) <=> (str_starts_with(strtolower(basename($b)), $bare) ? 0 : 1));
        return $out;
    }
}

/** Aggregati in memoria di una lettura. */
final class TpsSeoAccumulator
{
    public array $views = [], $visitors = [], $pages = [], $sources = [], $dims = [], $bots = [], $botPages = [], $notFound = [], $staff = [], $totals = [], $clients = [], $serverErrors = [];
}
