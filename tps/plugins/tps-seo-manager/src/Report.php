<?php
declare(strict_types=1);
/** TPS SEO Manager — interrogazioni per le dashboard (periodo e periodo precedente di uguale durata). */
final class TpsSeoReport
{
    /** CTR atteso per posizione (curva prudente, risultati organici classici). */
    public const EXPECTED_CTR = [1 => 0.27, 2 => 0.15, 3 => 0.10, 4 => 0.07, 5 => 0.05, 6 => 0.04, 7 => 0.03, 8 => 0.025, 9 => 0.02, 10 => 0.018];

    public function __construct(private readonly TpsSeoDb $db) {}

    private function t(string $n): string { return $this->db->t($n); }

    /** @return array{from:string,to:string,pfrom:string,pto:string,days:int} */
    public static function period(string $today, int $days, int $lagDays = 0): array
    {
        $to = (new DateTimeImmutable($today))->modify("-$lagDays days");
        $from = $to->modify('-' . ($days - 1) . ' days');
        return ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'pfrom' => $from->modify("-$days days")->format('Y-m-d'), 'pto' => $from->modify('-1 day')->format('Y-m-d'), 'days' => $days];
    }

    /** Giorni del periodo (per i grafici, anche quelli senza dati). @return list<string> */
    public static function days(string $from, string $to): array
    {
        $out = [];
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) $out[] = $d->format('Y-m-d');
        return $out;
    }

    // ------------------------------------------------------------------ traffico

    public function trafficTotals(string $from, string $to): array
    {
        $r = $this->db->rows('SELECT COALESCE(SUM(views),0) v, COALESCE(SUM(visitors),0) u, COUNT(*) d FROM ' . $this->t('daily') . ' WHERE day>=? AND day<=?', [$from, $to])[0];
        $search = (int)$this->db->one('SELECT COALESCE(SUM(views),0) FROM ' . $this->t('sources') . " WHERE channel='Ricerca' AND day>=? AND day<=?", [$from, $to]);
        $entries = (int)$this->db->one('SELECT COALESCE(SUM(views),0) FROM ' . $this->t('sources') . ' WHERE day>=? AND day<=?', [$from, $to]);
        return ['views' => (int)$r['v'], 'visitors' => (int)$r['u'], 'days' => (int)$r['d'], 'search' => $search, 'entries' => $entries];
    }

    /** Accessi totali dal log per tipo. @return array<string,array{hits:int,s2xx:int,s3xx:int,s4xx:int,s5xx:int,bytes:int}> */
    public function hitsByKind(string $from, string $to): array
    {
        $out = [];
        foreach ($this->db->rows('SELECT kind, SUM(hits) hits, SUM(s2xx) s2xx, SUM(s3xx) s3xx, SUM(s4xx) s4xx, SUM(s5xx) s5xx, SUM(bytes) bytes FROM ' . $this->t('hits') . ' WHERE day>=? AND day<=? GROUP BY kind', [$from, $to]) as $r) {
            $out[(string)$r['kind']] = array_map('intval', array_diff_key($r, ['kind' => 1]));
        }
        return $out;
    }

    /** Accessi totali al giorno. @return array<string,array{hits:int,people:int,bots:int,clients:int}> */
    public function hitsDaily(string $from, string $to): array
    {
        $out = [];
        foreach ($this->db->rows('SELECT day, SUM(hits) hits, SUM(CASE WHEN kind IN (\'page\',\'file\') THEN hits ELSE 0 END) people, SUM(CASE WHEN kind=\'bot\' THEN hits ELSE 0 END) bots FROM ' . $this->t('hits') . ' WHERE day>=? AND day<=? GROUP BY day', [$from, $to]) as $r) {
            $out[(string)$r['day']] = ['hits' => (int)$r['hits'], 'people' => (int)$r['people'], 'bots' => (int)$r['bots'], 'clients' => 0];
        }
        foreach ($this->db->rows('SELECT day, clients FROM ' . $this->t('hits_days') . ' WHERE day>=? AND day<=?', [$from, $to]) as $r) {
            $out[(string)$r['day']] ??= ['hits' => 0, 'people' => 0, 'bots' => 0, 'clients' => 0];
            $out[(string)$r['day']]['clients'] = (int)$r['clients'];
        }
        ksort($out);
        return $out;
    }

    /** Errori del server (5xx) per codice e percorso. @return list<array{status:int,path:string,hits:int}> */
    public function serverErrors(string $from, string $to, int $limit = 10): array
    {
        try {
            $rows = $this->db->rows('SELECT status, path, SUM(hits) hits FROM ' . $this->t('server_errors') . ' WHERE day>=? AND day<=? GROUP BY status, path ORDER BY hits DESC, status, path LIMIT ' . (int)$limit, [$from, $to]);
        } catch (Throwable) { return []; } // tabella non ancora creata (schema 4)
        return array_map(fn($r) => ['status' => (int)$r['status'], 'path' => (string)$r['path'], 'hits' => (int)$r['hits']], $rows);
    }

    /** Primo giorno con accessi totali registrati (null = nessuno). */
    public function hitsFirstDay(): ?string
    {
        $d = $this->db->one('SELECT MIN(day) FROM ' . $this->t('hits'));
        return $d ? (string)$d : null;
    }

    /** @return array<string,array{views:int,visitors:int}> */
    public function trafficDaily(string $from, string $to): array
    {
        $out = [];
        foreach ($this->db->rows('SELECT day, views, visitors FROM ' . $this->t('daily') . ' WHERE day>=? AND day<=?', [$from, $to]) as $r) $out[(string)$r['day']] = ['views' => (int)$r['views'], 'visitors' => (int)$r['visitors']];
        return $out;
    }

    public function channels(string $from, string $to): array
    {
        return $this->db->rows('SELECT channel, SUM(views) views FROM ' . $this->t('sources') . ' WHERE day>=? AND day<=? GROUP BY channel ORDER BY views DESC', [$from, $to]);
    }

    /** Ingressi di un canale per giorno. @return array<string,int> */
    public function channelDaily(string $channel, string $from, string $to): array
    {
        $out = [];
        foreach ($this->db->rows('SELECT day, SUM(views) v FROM ' . $this->t('sources') . ' WHERE channel=? AND day>=? AND day<=? GROUP BY day', [$channel, $from, $to]) as $r) $out[(string)$r['day']] = (int)$r['v'];
        return $out;
    }

    /** Punteggio di salute SEO 0–100 dal controllo delle pagine (errori pesano più degli avvisi). @return array{score:int,level:string,label:string,errors:int,warnings:int} */
    public static function healthScore(array $health): array
    {
        $pages = max(1, (int)($health['pages'] ?? 0));
        $w = ['error' => 1.0, 'warn' => 0.3, 'info' => 0.05];
        $pen = 0.0; $err = $warn = 0;
        foreach ($health['counts'] ?? [] as $code => $n) {
            $lvl = TpsSeoHealth::LABELS[$code][1] ?? 'info';
            $pen += $w[$lvl] * $n;
            if ($lvl === 'error') $err += $n; elseif ($lvl === 'warn') $warn += $n;
        }
        $score = (int)round(100 * max(0, 1 - $pen / $pages));
        [$level, $label] = $score >= 85 ? ['good', 'Buona'] : ($score >= 65 ? ['warning', 'Da migliorare'] : ($score >= 40 ? ['serious', 'Scarsa'] : ['critical', 'Critica']));
        return ['score' => $score, 'level' => $level, 'label' => $label, 'errors' => $err, 'warnings' => $warn];
    }

    public function sources(string $from, string $to, int $limit = 20): array
    {
        return $this->db->rows('SELECT channel, source, SUM(views) views FROM ' . $this->t('sources') . " WHERE day>=? AND day<=? AND channel<>'Diretto' GROUP BY channel, source ORDER BY views DESC LIMIT " . (int)$limit, [$from, $to]);
    }

    public function topPages(string $from, string $to, int $limit = 25): array
    {
        return $this->db->rows('SELECT path, SUM(views) views, SUM(entries) entries, SUM(search) search FROM ' . $this->t('pages') . ' WHERE day>=? AND day<=? GROUP BY path ORDER BY views DESC LIMIT ' . (int)$limit, [$from, $to]);
    }

    public function dims(string $dim, string $from, string $to): array
    {
        return $this->db->rows('SELECT val, SUM(views) views FROM ' . $this->t('dims') . ' WHERE dim=? AND day>=? AND day<=? GROUP BY val ORDER BY views DESC', [$dim, $from, $to]);
    }

    public function bots(string $from, string $to): array
    {
        return $this->db->rows('SELECT bot, SUM(hits) hits, SUM(pages) pages, SUM(s3xx) s3xx, SUM(s4xx) s4xx, SUM(s5xx) s5xx FROM ' . $this->t('bots') . ' WHERE day>=? AND day<=? GROUP BY bot ORDER BY hits DESC', [$from, $to]);
    }

    /** @return array<string,int> visite di Googlebot alle pagine per giorno */
    public function googlebotDaily(string $from, string $to): array
    {
        $out = [];
        foreach ($this->db->rows('SELECT day, pages FROM ' . $this->t('bots') . " WHERE bot='Google' AND day>=? AND day<=?", [$from, $to]) as $r) $out[(string)$r['day']] = (int)$r['pages'];
        return $out;
    }

    public function notFound(string $from, string $to, int $limit = 25): array
    {
        return $this->db->rows('SELECT path, SUM(hits) hits, SUM(humans) humans, MAX(referer) referer, MAX(day) last_day FROM ' . $this->t('notfound') . ' WHERE day>=? AND day<=? GROUP BY path ORDER BY humans DESC, hits DESC LIMIT ' . (int)$limit, [$from, $to]);
    }

    /** Ultima visita di un bot di ricerca per pagina. @return array<string,string> percorso => giorno */
    public function lastCrawl(string $bot = 'Google'): array
    {
        $out = [];
        foreach ($this->db->rows('SELECT path, last_day FROM ' . $this->t('botpages') . ' WHERE bot=?', [$bot]) as $r) $out[(string)$r['path']] = (string)$r['last_day'];
        return $out;
    }

    // ------------------------------------------------------------------ Search Console

    public function hasGsc(): bool { return (bool)$this->db->one('SELECT COUNT(*) FROM ' . $this->t('gsc_days')); }
    public function gscLastDay(): ?string { $d = $this->db->one('SELECT MAX(day) FROM ' . $this->t('gsc_days')); return $d ? (string)$d : null; }

    public function gscTotals(string $from, string $to): array
    {
        $r = $this->db->rows('SELECT COALESCE(SUM(clicks),0) c, COALESCE(SUM(impressions),0) i, COALESCE(SUM(position*impressions),0) pw FROM ' . $this->t('gsc_days') . ' WHERE day>=? AND day<=?', [$from, $to])[0];
        $i = (int)$r['i'];
        return ['clicks' => (int)$r['c'], 'impressions' => $i, 'ctr' => $i ? (int)$r['c'] / $i : 0.0, 'position' => $i ? (float)$r['pw'] / $i : 0.0];
    }

    /** @return array<string,array{clicks:int,impressions:int,position:float}> */
    public function gscDaily(string $from, string $to): array
    {
        $out = [];
        foreach ($this->db->rows('SELECT day, clicks, impressions, position FROM ' . $this->t('gsc_days') . ' WHERE day>=? AND day<=?', [$from, $to]) as $r) $out[(string)$r['day']] = ['clicks' => (int)$r['clicks'], 'impressions' => (int)$r['impressions'], 'position' => (float)$r['position']];
        return $out;
    }

    /**
     * Ricerche o pagine aggregate sul periodo, con la variazione rispetto al periodo precedente.
     * @param 'query'|'page' $by
     */
    public function gscTop(string $by, string $from, string $to, string $pfrom, string $pto, int $limit = 50, string $filter = ''): array
    {
        $col = $by === 'page' ? 'page' : 'query';
        $w = ''; $p = [$from, $to];
        if ($filter !== '') { $w = " AND $col LIKE ? ESCAPE '!'"; $p[] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filter) . '%'; }
        $rows = $this->db->rows("SELECT $col k, SUM(clicks) clicks, SUM(impressions) impressions, SUM(position*impressions) pw FROM " . $this->t('gsc_rows') . " WHERE day>=? AND day<=?$w GROUP BY $col ORDER BY clicks DESC, impressions DESC LIMIT " . (int)$limit, $p);
        if (!$rows) return [];
        $keys = array_column($rows, 'k');
        $prev = [];
        $in = implode(',', array_fill(0, count($keys), '?'));
        foreach ($this->db->rows("SELECT $col k, SUM(impressions) i, SUM(position*impressions) pw, SUM(clicks) c FROM " . $this->t('gsc_rows') . " WHERE day>=? AND day<=? AND $col IN ($in) GROUP BY $col", array_merge([$pfrom, $pto], $keys)) as $r) {
            $prev[(string)$r['k']] = ['clicks' => (int)$r['c'], 'position' => (int)$r['i'] ? (float)$r['pw'] / (int)$r['i'] : null];
        }
        return array_map(function ($r) use ($prev) {
            $i = (int)$r['impressions'];
            return ['key' => (string)$r['k'], 'clicks' => (int)$r['clicks'], 'impressions' => $i, 'ctr' => $i ? (int)$r['clicks'] / $i : 0.0,
                'position' => $i ? (float)$r['pw'] / $i : 0.0, 'prev_position' => $prev[(string)$r['k']]['position'] ?? null, 'prev_clicks' => $prev[(string)$r['k']]['clicks'] ?? 0];
        }, $rows);
    }

    public function gscDim(string $dim, string $from, string $to, int $limit = 10): array
    {
        return $this->db->rows('SELECT val, SUM(clicks) clicks, SUM(impressions) impressions FROM ' . $this->t('gsc_dims') . ' WHERE dim=? AND day>=? AND day<=? GROUP BY val ORDER BY clicks DESC, impressions DESC LIMIT ' . (int)$limit, [$dim, $from, $to]);
    }

    /** Clic e impressioni per lingua (dal prefisso della pagina). */
    public function gscLangs(string $from, string $to): array
    {
        $out = [];
        foreach ($this->db->rows('SELECT page, SUM(clicks) c, SUM(impressions) i FROM ' . $this->t('gsc_rows') . ' WHERE day>=? AND day<=? GROUP BY page', [$from, $to]) as $r) {
            $l = TpsSeoAccessLog::lang((string)parse_url((string)$r['page'], PHP_URL_PATH));
            $out[$l]['clicks'] = ($out[$l]['clicks'] ?? 0) + (int)$r['c'];
            $out[$l]['impressions'] = ($out[$l]['impressions'] ?? 0) + (int)$r['i'];
        }
        uasort($out, fn($a, $b) => $b['impressions'] <=> $a['impressions']);
        return $out;
    }

    // ------------------------------------------------------------------ Bing

    public function hasBing(): bool { try { return (bool)$this->db->one('SELECT COUNT(*) FROM ' . $this->t('bing_days')); } catch (Throwable) { return false; } }

    public function bingTotals(string $from, string $to): array
    {
        $r = $this->db->rows('SELECT COALESCE(SUM(clicks),0) c, COALESCE(SUM(impressions),0) i FROM ' . $this->t('bing_days') . ' WHERE day>=? AND day<=?', [$from, $to])[0];
        return ['clicks' => (int)$r['c'], 'impressions' => (int)$r['i']];
    }

    /** @return array<string,array{clicks:int,impressions:int}> */
    public function bingDaily(string $from, string $to): array
    {
        $out = [];
        foreach ($this->db->rows('SELECT day, clicks, impressions FROM ' . $this->t('bing_days') . ' WHERE day>=? AND day<=?', [$from, $to]) as $r) $out[(string)$r['day']] = ['clicks' => (int)$r['clicks'], 'impressions' => (int)$r['impressions']];
        return $out;
    }

    /** Ricerche ('q') o pagine ('p') su Bing nel periodo. */
    public function bingTop(string $kind, string $from, string $to, int $limit = 50): array
    {
        return array_map(fn($r) => ['key' => (string)$r['k'], 'clicks' => (int)$r['c'], 'impressions' => (int)$r['i'], 'position' => (int)$r['i'] ? (float)$r['pw'] / (int)$r['i'] : 0.0],
            $this->db->rows('SELECT k, SUM(clicks) c, SUM(impressions) i, SUM(position*impressions) pw FROM ' . $this->t('bing_rows') . ' WHERE kind=? AND day>=? AND day<=? GROUP BY k ORDER BY c DESC, i DESC LIMIT ' . (int)$limit, [$kind, $from, $to]));
    }

    // ------------------------------------------------------------------ velocità (PageSpeed)

    /** Ultima misura per pagina. */
    public function psiLatest(string $device = 'mobile'): array
    {
        try {
            return $this->db->rows('SELECT p.* FROM ' . $this->t('psi') . ' p JOIN (SELECT url, MAX(id) mid FROM ' . $this->t('psi') . ' WHERE device=? GROUP BY url) l ON l.mid=p.id ORDER BY p.perf ASC, p.url', [$device]);
        } catch (Throwable) { return []; }
    }

    /** Media del punteggio prestazioni per settimana (andamento). @return array<string,float> */
    public function psiWeekly(int $weeks = 12, string $device = 'mobile'): array
    {
        $out = [];
        try {
            foreach ($this->db->rows('SELECT run_at, perf FROM ' . $this->t('psi') . ' WHERE device=? AND perf IS NOT NULL AND run_at>=? ORDER BY run_at', [$device, gmdate('Y-m-d', time() - $weeks * 7 * 86400)]) as $r) {
                $d = substr((string)$r['run_at'], 0, 10);
                $out[$d][] = (int)$r['perf'];
            }
        } catch (Throwable) { return []; }
        return array_map(fn($l) => array_sum($l) / count($l), $out);
    }

    // ------------------------------------------------------------------ campagne (UTM)

    /** Campagne con UTM (newsletter, social, altre): sorgente · campagna. */
    public function campaigns(string $from, string $to, int $limit = 15): array
    {
        return $this->db->rows('SELECT channel, source, SUM(views) views FROM ' . $this->t('sources') . " WHERE day>=? AND day<=? AND channel IN ('Email','Social','Campagne') AND source LIKE ? GROUP BY channel, source ORDER BY views DESC LIMIT " . (int)$limit, [$from, $to, '%·%']);
    }

    // ------------------------------------------------------------------ parole chiave

    public function keywords(): array
    {
        return $this->db->rows('SELECT id, keyword, target, created_at, created_by FROM ' . $this->t('keywords') . ' ORDER BY keyword');
    }

    /**
     * Posizione di ogni parola chiave seguita: media pesata sulle impressioni negli ultimi 7 giorni e nei 7 precedenti,
     * serie giornaliera, pagina che si posiziona.
     */
    public function keywordRanks(string $lastDay, int $days = 28): array
    {
        $kws = $this->keywords();
        if (!$kws) return [];
        $to = new DateTimeImmutable($lastDay);
        $from = $to->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $w7 = $to->modify('-6 days')->format('Y-m-d'); $p7 = $to->modify('-13 days')->format('Y-m-d');
        $out = [];
        foreach ($kws as $k) {
            $q = mb_strtolower($k['keyword']);
            $rows = $this->db->rows('SELECT day, page, clicks, impressions, position FROM ' . $this->t('gsc_rows') . ' WHERE query=? AND day>=? AND day<=?', [$q, $from, $lastDay]);
            $series = []; $pages = [];
            $agg = ['now' => [0, 0.0, 0], 'prev' => [0, 0.0, 0], 'all' => [0, 0.0, 0]];
            foreach ($rows as $r) {
                $d = (string)$r['day']; $i = (int)$r['impressions']; $pos = (float)$r['position'];
                $series[$d][0] = ($series[$d][0] ?? 0) + $i; $series[$d][1] = ($series[$d][1] ?? 0) + $pos * $i;
                $pages[(string)$r['page']] = ($pages[(string)$r['page']] ?? 0) + $i;
                foreach (['all' => true, 'now' => $d >= $w7, 'prev' => $d >= $p7 && $d < $w7] as $b => $ok) if ($ok) { $agg[$b][0] += $i; $agg[$b][1] += $pos * $i; $agg[$b][2] += (int)$r['clicks']; }
            }
            $avg = fn(array $a) => $a[0] ? $a[1] / $a[0] : null;
            arsort($pages);
            $out[] = $k + ['position' => $avg($agg['now']), 'prev' => $avg($agg['prev']), 'impressions' => $agg['all'][0], 'clicks' => $agg['all'][2],
                'page' => (string)(array_key_first($pages) ?? ''), 'series' => array_map(fn($s) => $s[0] ? $s[1] / $s[0] : null, $series)];
        }
        return $out;
    }

    /** Ricerche con impressioni non ancora seguite (suggerimenti). */
    public function keywordSuggestions(string $from, string $to, int $limit = 15): array
    {
        $tracked = array_flip(array_map(fn($k) => mb_strtolower($k['keyword']), $this->keywords()));
        $out = [];
        foreach ($this->db->rows('SELECT query, SUM(impressions) i, SUM(position*impressions) pw FROM ' . $this->t('gsc_rows') . ' WHERE day>=? AND day<=? GROUP BY query ORDER BY i DESC LIMIT 200', [$from, $to]) as $r) {
            if (isset($tracked[(string)$r['query']])) continue;
            $out[] = ['query' => (string)$r['query'], 'impressions' => (int)$r['i'], 'position' => (int)$r['i'] ? (float)$r['pw'] / (int)$r['i'] : 0.0];
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    // ------------------------------------------------------------------ Google Analytics 4 (0.7.0)

    public function ga4LastDay(): ?string { try { return ($v = $this->db->one('SELECT MAX(day) FROM ' . $this->t('ga4_days'))) ? (string)$v : null; } catch (Throwable) { return null; } }

    /** Totali del periodo. users = somma degli utenti di ogni giorno (chi torna in un altro giorno conta di nuovo). */
    public function ga4Totals(string $from, string $to): array
    {
        $r = $this->db->rows('SELECT COALESCE(SUM(sessions),0) s, COALESCE(SUM(users),0) u, COALESCE(SUM(new_users),0) n, COALESCE(SUM(engaged),0) e, COALESCE(SUM(engagement_sec),0) t, COALESCE(SUM(key_events),0) k FROM ' . $this->t('ga4_days') . ' WHERE day>=? AND day<=?', [$from, $to])[0];
        $s = (int)$r['s'];
        return ['sessions' => $s, 'users' => (int)$r['u'], 'new_users' => (int)$r['n'], 'engaged_sessions' => (int)$r['e'],
            'engagement_rate' => $s ? (int)$r['e'] / $s : 0.0, 'engagement_seconds_per_session' => $s ? (int)$r['t'] / $s : 0.0, 'key_events' => (float)$r['k']];
    }

    /** @return array<string,array{sessions:int,users:int,engaged_sessions:int,key_events:float}> solo i giorni con dati */
    public function ga4Daily(string $from, string $to): array
    {
        $out = [];
        foreach ($this->db->rows('SELECT day, sessions, users, engaged, key_events FROM ' . $this->t('ga4_days') . ' WHERE day>=? AND day<=? ORDER BY day', [$from, $to]) as $r)
            $out[(string)$r['day']] = ['sessions' => (int)$r['sessions'], 'users' => (int)$r['users'], 'engaged_sessions' => (int)$r['engaged'], 'key_events' => (float)$r['key_events']];
        return $out;
    }

    /** @param 'c'|'s'|'l' $kind canale, sorgente/mezzo, pagina di ingresso */
    public function ga4Top(string $kind, string $from, string $to, int $limit = 50): array
    {
        return array_map(fn($x) => ['key' => (string)$x['k'], 'sessions' => (int)$x['s'], 'users' => (int)$x['u'], 'engaged_sessions' => (int)$x['e'],
            'engagement_rate' => (int)$x['s'] ? (int)$x['e'] / (int)$x['s'] : 0.0, 'key_events' => (float)$x['ke']],
            $this->db->rows('SELECT k, SUM(sessions) s, SUM(users) u, SUM(engaged) e, SUM(key_events) ke FROM ' . $this->t('ga4_rows') . ' WHERE kind=? AND day>=? AND day<=? GROUP BY k ORDER BY s DESC, k LIMIT ' . (int)$limit, [$kind, $from, $to]));
    }

    /** Eventi del periodo; lead = eventi di contatto inviati dal sito (GA4_LEADS). */
    public function ga4Events(string $from, string $to, int $limit = 50): array
    {
        return array_map(fn($x) => ['event' => (string)$x['k'], 'count' => (int)$x['n'], 'key_events' => (float)$x['ke'], 'lead' => isset(self::GA4_LEADS[(string)$x['k']])],
            $this->db->rows('SELECT k, SUM(events) n, SUM(key_events) ke FROM ' . $this->t('ga4_rows') . " WHERE kind='e' AND day>=? AND day<=? GROUP BY k ORDER BY n DESC, k LIMIT " . (int)$limit, [$from, $to]));
    }

    /** Eventi di contatto: nome inviato dal sito => etichetta. */
    public const GA4_LEADS = ['generate_lead' => 'Modulo contatti inviato', 'click_phone' => 'Clic sul telefono', 'click_email' => 'Clic sull\'email', 'click_whatsapp' => 'Clic su WhatsApp'];

    /** @return array<string,int> tutti gli eventi di contatto, anche a zero */
    public function ga4Leads(string $from, string $to): array
    {
        $out = array_fill_keys(array_keys(self::GA4_LEADS), 0);
        $in = implode(',', array_fill(0, count($out), '?'));
        foreach ($this->db->rows('SELECT k, SUM(events) n FROM ' . $this->t('ga4_rows') . " WHERE kind='e' AND day>=? AND day<=? AND k IN ($in) GROUP BY k", [$from, $to, ...array_keys($out)]) as $r) $out[(string)$r['k']] = (int)$r['n'];
        return $out;
    }

    // ------------------------------------------------------------------ opportunità

    /** Ricerca+pagina in posizione 4–20 con impressioni: un ritocco può portarle in alto. */
    public function strikingDistance(string $from, string $to, int $minImpr = 10, int $limit = 30): array
    {
        $rows = $this->db->rows('SELECT query, page, SUM(clicks) c, SUM(impressions) i, SUM(position*impressions) pw FROM ' . $this->t('gsc_rows') . ' WHERE day>=? AND day<=? GROUP BY query, page HAVING SUM(impressions)>=' . (int)$minImpr . ' ORDER BY i DESC LIMIT 500', [$from, $to]);
        $out = [];
        foreach ($rows as $r) {
            $pos = (float)$r['pw'] / max(1, (int)$r['i']);
            if ($pos >= 4 && $pos <= 20) $out[] = ['query' => (string)$r['query'], 'page' => (string)$r['page'], 'clicks' => (int)$r['c'], 'impressions' => (int)$r['i'], 'position' => $pos];
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    /** Pagine con CTR molto sotto l'atteso per la loro posizione: titolo e descrizione da riscrivere. */
    public function lowCtr(string $from, string $to, int $minImpr = 50, int $limit = 20): array
    {
        $out = [];
        foreach ($this->db->rows('SELECT page, SUM(clicks) c, SUM(impressions) i, SUM(position*impressions) pw FROM ' . $this->t('gsc_rows') . ' WHERE day>=? AND day<=? GROUP BY page HAVING SUM(impressions)>=' . (int)$minImpr . ' ORDER BY i DESC LIMIT 300', [$from, $to]) as $r) {
            $i = (int)$r['i']; $pos = (float)$r['pw'] / max(1, $i); $ctr = (int)$r['c'] / max(1, $i);
            $exp = self::EXPECTED_CTR[max(1, (int)round($pos))] ?? 0.01;
            if ($pos <= 10 && $ctr < $exp * 0.5) $out[] = ['page' => (string)$r['page'], 'clicks' => (int)$r['c'], 'impressions' => $i, 'ctr' => $ctr, 'expected' => $exp, 'position' => $pos];
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    /** Pagine della sitemap senza impressioni nel periodo. @param list<string> $urls */
    public function noImpressions(array $urls, string $from, string $to): array
    {
        $seen = array_flip(array_map('strval', array_column($this->db->rows('SELECT DISTINCT page FROM ' . $this->t('gsc_rows') . ' WHERE day>=? AND day<=? AND impressions>0', [$from, $to]), 'page')));
        return array_values(array_filter($urls, fn($u) => !isset($seen[$u])));
    }

    public function indexStatus(): array
    {
        return $this->db->rows('SELECT url, verdict, coverage, last_crawl, google_canonical, checked_at FROM ' . $this->t('gsc_index') . " ORDER BY CASE verdict WHEN 'PASS' THEN 1 ELSE 0 END, url");
    }

    public function runs(int $limit = 30, ?string $job = null): array
    {
        return $job === null
            ? $this->db->rows('SELECT job, started_at, ok, message FROM ' . $this->t('runs') . ' ORDER BY id DESC LIMIT ' . (int)$limit)
            : $this->db->rows('SELECT job, started_at, ok, message FROM ' . $this->t('runs') . ' WHERE job=? ORDER BY id DESC LIMIT ' . (int)$limit, [$job]);
    }

    /** Modifiche SEO e misure registrate nell'editor del Core (SEO Autopilot, Claude). Tabelle dell'editor: sola lettura. */
    public function editorLog(int $limit = 40): array
    {
        $pre = 'twc_p_tps_content_editor_';
        try {
            $rev = $this->db->rows("SELECT r.created_at, r.author, r.action, r.lang, r.slug, c.type, r.data_json FROM {$pre}revisions r JOIN {$pre}content c ON c.id=r.content_id WHERE r.author IN ('autopilot','claude') ORDER BY r.created_at DESC, r.id DESC LIMIT " . (int)$limit);
        } catch (Throwable) { return ['available' => false, 'revisions' => [], 'observations' => 0]; }
        try { $obs = (int)$this->db->one("SELECT COUNT(*) FROM {$pre}seo"); } catch (Throwable) { $obs = 0; }
        foreach ($rev as &$r) { $d = json_decode((string)$r['data_json'], true); $r['title'] = is_array($d) ? (string)($d['title'] ?? $d['nome'] ?? '') : ''; unset($r['data_json']); }
        return ['available' => true, 'revisions' => $rev, 'observations' => $obs];
    }
}
