<?php
declare(strict_types=1);
/**
 * TPS SEO Manager — audit giornaliero per l'Amministratore tecnico (0.6.0).
 * Ogni giorno dalle 01:00 (ora italiana), al primo passaggio del cron del Core, un'email di solo testo
 * con i dati del giorno precedente: visite, accessi totali dal log, bot, 404, Search Console, Bing, salute del sito, velocità, lavori.
 * Destinatario: l'Amministratore tecnico, indirizzo letto dal Core ($tps->mailAdmin, Runtime 1.7).
 */
final class TpsSeoAudit
{
    public const TZ = 'Europe/Rome';
    public const HOUR = 1;
    private const MAX = 7900; // limite del Core per il testo: 8000 caratteri

    /** Giorno da riepilogare se l'audit è dovuto adesso, altrimenti null. */
    public static function due(TpsSeoManager $m, ?DateTimeImmutable $now = null): ?string
    {
        $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone(self::TZ));
        if ((int)$now->format('G') < self::HOUR) return null;
        $day = $now->modify('-1 day')->format('Y-m-d');
        return (string)($m->readJson('audit-state.json')['day'] ?? '') >= $day ? null : $day;
    }

    /**
     * Prepara i dati (log fino a ora, salute del sito se più vecchia di 12 ore) e invia con $send(oggetto, testo).
     * Lo stato si scrive solo dopo un invio riuscito: se l'invio fallisce si riprova al passaggio successivo del cron.
     */
    public static function run(TpsSeoManager $m, string $day, callable $send): string
    {
        $notes = [];
        try { $m->job('log'); } catch (Throwable $e) { $notes[] = 'log del server: ' . $e->getMessage(); }
        $lastHealth = $m->lastOk('health');
        if ($lastHealth === null || $lastHealth < gmdate('Y-m-d H:i:s', time() - 12 * 3600)) {
            try { $m->job('health'); } catch (Throwable $e) { $notes[] = 'salute del sito: ' . $e->getMessage(); }
        }
        [$subject, $text] = self::compose($m, $day, $notes);
        try {
            $send($subject, $text);
        } catch (Throwable $e) {
            $m->db->logRun('audit', false, 'audit del ' . $day . ' non inviato: ' . $e->getMessage(), $m->now());
            throw $e;
        }
        $m->writeJson('audit-state.json', ['day' => $day, 'sent_at' => $m->now()]);
        $msg = 'audit del ' . $day . ' inviato all\'Amministratore tecnico (' . mb_strlen($text) . ' caratteri)';
        $m->db->logRun('audit', true, $msg, $m->now());
        return $msg;
    }

    /** @return array{0:string,1:string} oggetto e testo */
    public static function compose(TpsSeoManager $m, string $day, array $notes = []): array
    {
        $r = new TpsSeoReport($m->db);
        $n = static fn($v, int $d = 0): string => TpsSeoUi::n($v, $d);
        $pct = static fn(float $v): string => TpsSeoUi::pct($v, 1);
        $prevDay = (new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
        $wFrom = (new DateTimeImmutable($day))->modify('-7 days')->format('Y-m-d');
        $dLabel = (new DateTimeImmutable($day))->format('d/m/Y');
        $host = (string)$m->settings()['host'];
        $vs = static function (float $now, float $prev): string {
            if ($prev == 0.0) return $now > 0 ? '(nuovo)' : '';
            $d = ($now - $prev) / $prev * 100;
            return '(' . ($d >= 0 ? '+' : '') . TpsSeoUi::n($d, 0) . '% sul giorno prima)';
        };
        $line = static fn(string $label, string $value, string $extra = ''): string => '- ' . $label . ': ' . $value . ($extra !== '' ? ' ' . $extra : '') . "\n";
        $sec = static fn(string $t): string => "\n" . mb_strtoupper($t) . "\n" . str_repeat('-', mb_strlen($t)) . "\n";
        $alerts = [];

        // ------------------------------------------------ visite
        $t = $r->trafficTotals($day, $day); $tp = $r->trafficTotals($prevDay, $prevDay);
        $w = $r->trafficTotals($wFrom, $prevDay);
        $v = $sec('Visite (persone, squadra esclusa)')
            . $line('Visitatori unici', $n($t['visitors']), $vs($t['visitors'], $tp['visitors']))
            . $line('Pagine viste', $n($t['views']), $vs($t['views'], $tp['views']))
            . ($w['days'] ? $line('Media dei 7 giorni prima', $n($w['visitors'] / $w['days'], 1) . ' visitatori, ' . $n($w['views'] / $w['days'], 1) . ' pagine al giorno') : '')
            . $line('Ingressi da fuori', $n($t['entries']), $t['entries'] ? '(' . $n($t['search']) . ' da motori di ricerca, ' . $pct($t['search'] / $t['entries']) . ')' : '');
        $ch = $r->channels($day, $day);
        if ($ch) $v .= '- Canali: ' . implode(', ', array_map(fn($x) => $x['channel'] . ' ' . $n((int)$x['views']), $ch)) . "\n";
        $dev = $r->dims('device', $day, $day); $lang = $r->dims('lang', $day, $day);
        if ($dev) $v .= '- Dispositivi: ' . implode(', ', array_map(fn($x) => (['mobile' => 'smartphone', 'desktop' => 'computer', 'tablet' => 'tablet'][$x['val']] ?? $x['val']) . ' ' . $n((int)$x['views']), $dev)) . "\n";
        if ($lang) $v .= '- Lingue: ' . implode(', ', array_map(fn($x) => $x['val'] . ' ' . $n((int)$x['views']), $lang)) . "\n";
        $src = $r->sources($day, $day, 8);
        if ($src) $v .= "Fonti principali:\n" . implode('', array_map(fn($x) => '  ' . $x['source'] . ' (' . $x['channel'] . '): ' . $n((int)$x['views']) . "\n", $src));
        $pages = $r->topPages($day, $day, 10);
        if ($pages) $v .= "Pagine più viste:\n" . implode('', array_map(fn($x) => '  ' . $x['path'] . ': ' . $n((int)$x['views']) . ' viste, ' . $n((int)$x['entries']) . ' ingressi' . ((int)$x['search'] ? ', ' . $n((int)$x['search']) . ' da ricerca' : '') . "\n", $pages));
        $camps = $r->campaigns($day, $day, 5);
        if ($camps) $v .= "Campagne (UTM):\n" . implode('', array_map(fn($x) => '  ' . $x['source'] . ': ' . $n((int)$x['views']) . "\n", $camps));

        // ------------------------------------------------ accessi totali
        $hk = $r->hitsByKind($day, $day); $hkp = $r->hitsByKind($prevDay, $prevDay);
        $sum = static fn(array $k, string $c) => array_sum(array_map(fn($x) => (int)$x[$c], $k));
        $hd = $r->hitsDaily($day, $day)[$day] ?? ['clients' => 0];
        $a = $sec('Accessi totali dal log del server')
            . $line('Richieste totali', $n($sum($hk, 'hits')), $vs($sum($hk, 'hits'), $sum($hkp, 'hits')))
            . $line('Indirizzi diversi', $n($hd['clients']))
            . $line('Dati trasferiti', tpsSeoBytes($sum($hk, 'bytes')))
            . $line('Esiti', '2xx ' . $n($sum($hk, 's2xx')) . ', 3xx ' . $n($sum($hk, 's3xx')) . ', 4xx ' . $n($sum($hk, 's4xx')) . ', 5xx ' . $n($sum($hk, 's5xx')));
        foreach (TpsSeoAccessLog::KINDS as $k => $label) {
            if (!isset($hk[$k])) continue;
            $x = $hk[$k];
            $a .= '  ' . $label . ': ' . $n($x['hits']) . ' (4xx ' . $n($x['s4xx']) . ', 5xx ' . $n($x['s5xx']) . ', ' . tpsSeoBytes($x['bytes']) . ")\n";
        }
        if (!$hk) $a .= "- Nessun accesso registrato: controllare la lettura del log nel pannello tecnico.\n";
        // spaccato 5xx per codice e percorso; il 503 dell'endpoint analytics senza chiave è atteso, non un avviso
        $errs5 = $r->serverErrors($day, $day, 10);
        $expected5 = 0; $real5 = 0;
        if ($errs5) {
            $a .= "Errori del server (5xx) per codice e percorso:\n";
            foreach ($errs5 as $e) {
                $expected = $e['status'] === 503 && str_ends_with(strtolower($e['path']), '/backend/analytics-api.php');
                if ($expected) $expected5 += $e['hits']; else $real5 += $e['hits'];
                $a .= '  ' . $e['status'] . ' ' . $e['path'] . ': ' . $n($e['hits']) . ($expected ? ' (atteso: endpoint analytics senza chiave)' : '') . "\n";
            }
            $shown5 = $expected5 + $real5;
            if ($sum($hk, 's5xx') > $shown5) { $real5 += $sum($hk, 's5xx') - $shown5; $a .= '  altri percorsi: ' . $n($sum($hk, 's5xx') - $shown5) . "\n"; }
        } else {
            $real5 = $sum($hk, 's5xx'); // giorni letti prima dello schema 4: nessuno spaccato disponibile
        }
        if ($real5 > 0) $alerts[] = $n($real5) . ' risposte con errore del server (5xx)';

        // ------------------------------------------------ bot e 404
        $bots = $r->bots($day, $day);
        $cat = [];
        foreach (TpsSeoAccessLog::BOTS as $name => [, $c]) $cat[$name] = $c;
        $b = $sec('Bot e crawler');
        $b .= $bots ? implode('', array_map(fn($x) => '- ' . $x['bot'] . ' [' . (['search' => 'motore', 'ai' => 'AI', 'other' => 'altro'][$cat[$x['bot']] ?? 'other']) . ']: ' . $n((int)$x['hits']) . ' richieste, ' . $n((int)$x['pages']) . ' pagine'
            . ((int)$x['s4xx'] ? ', 4xx ' . $n((int)$x['s4xx']) : '') . ((int)$x['s5xx'] ? ', 5xx ' . $n((int)$x['s5xx']) : '') . "\n", array_slice($bots, 0, 12))) : "- Nessun passaggio registrato.\n";
        if (!array_filter($bots, fn($x) => $x['bot'] === 'Google')) $alerts[] = 'Googlebot non è passato ieri';
        $nf = $r->notFound($day, $day, 10);
        $b .= $sec('Pagine non trovate (404)');
        $b .= $nf ? implode('', array_map(fn($x) => '- ' . $x['path'] . ': ' . $n((int)$x['hits']) . ' richieste, ' . $n((int)$x['humans']) . ' da persone' . ($x['referer'] ? ', da ' . $x['referer'] : '') . "\n", $nf)) : "- Nessuna.\n";
        $nfHumans = array_sum(array_map(fn($x) => (int)$x['humans'], $nf));
        if ($nfHumans > 0) $alerts[] = $n($nfHumans) . ' visite di persone finite su un 404';

        // ------------------------------------------------ SEO: Search Console, Bing, parole chiave
        $s = $sec('SEO: Google Search Console');
        if ($r->hasGsc()) {
            $last = (string)$r->gscLastDay();
            $lp = (new DateTimeImmutable($last))->modify('-1 day')->format('Y-m-d');
            $g = $r->gscTotals($last, $last); $gp = $r->gscTotals($lp, $lp);
            $g28 = $r->gscTotals((new DateTimeImmutable($last))->modify('-27 days')->format('Y-m-d'), $last);
            $s .= '- Ultimo giorno disponibile: ' . (new DateTimeImmutable($last))->format('d/m/Y') . " (Google pubblica i dati con 2-3 giorni di ritardo)\n"
                . $line('Clic', $n($g['clicks']), $vs($g['clicks'], $gp['clicks']))
                . $line('Impressioni', $n($g['impressions']), $vs($g['impressions'], $gp['impressions']))
                . $line('CTR', $pct($g['ctr']))
                . $line('Posizione media', $n($g['position'], 1), $gp['impressions'] ? '(giorno prima ' . $n($gp['position'], 1) . ')' : '')
                . $line('Ultimi 28 giorni', $n($g28['clicks']) . ' clic, ' . $n($g28['impressions']) . ' impressioni, posizione ' . $n($g28['position'], 1));
            $q = $r->gscTop('query', $last, $last, $lp, $lp, 10);
            if ($q) $s .= "Ricerche principali:\n" . implode('', array_map(fn($x) => '  "' . $x['key'] . '": ' . $n($x['clicks']) . ' clic, ' . $n($x['impressions']) . ' impr., pos. ' . $n($x['position'], 1) . "\n", $q));
            $kw = $r->keywordRanks($last, 28);
            if ($kw) $s .= "Parole chiave seguite (posizione media 7 giorni):\n" . implode('', array_map(fn($x) => '  ' . $x['keyword'] . ': ' . ($x['position'] !== null ? $n($x['position'], 1) : 'non presente') . ($x['prev'] !== null && $x['position'] !== null ? ' (settimana prima ' . $n($x['prev'], 1) . ')' : '') . "\n", array_slice($kw, 0, 12)));
            $idx = $r->indexStatus();
            if ($idx) {
                $ok = count(array_filter($idx, fn($x) => $x['verdict'] === 'PASS'));
                $s .= $line('Indicizzazione controllata', $n($ok) . ' pagine indicizzate su ' . $n(count($idx)) . ' verificate');
            }
        } else {
            $s .= "- Search Console non collegato o senza dati (pannello tecnico -> SEO Manager).\n";
        }
        if ($r->hasBing()) {
            $bt = $r->bingTotals($day, $day);
            $s .= $sec('SEO: Bing e Copilot') . $line('Clic', $n((int)($bt['clicks'] ?? 0))) . $line('Impressioni', $n((int)($bt['impressions'] ?? 0)));
        }

        // ------------------------------------------------ salute del sito e velocità
        $h = $m->readJson('health.json');
        $hs = $sec('Salute del sito');
        if ($h) {
            $score = TpsSeoReport::healthScore($h);
            $hs .= $line('Punteggio', $score['score'] . '/100 (' . $score['label'] . ')') . $line('Pagine controllate', $n((int)$h['pages']))
                . $line('Problemi', $n($score['errors']) . ' errori, ' . $n($score['warnings']) . ' avvisi') . $line('Controllo del', (string)($h['checked_at'] ?? '') . ' UTC');
            $counts = (array)($h['counts'] ?? []);
            arsort($counts);
            foreach ($counts as $code => $cnt) if ($cnt) $hs .= '  ' . (TpsSeoHealth::LABELS[$code][0] ?? $code) . ': ' . $n((int)$cnt) . "\n";
            if ($score['errors'] > 0) $alerts[] = $n($score['errors']) . ' errori nella salute del sito';
        } else {
            $hs .= "- Nessun controllo disponibile.\n";
        }
        foreach (['mobile' => 'Velocità da smartphone', 'desktop' => 'Velocità da computer'] as $devName => $label) {
            $psi = $r->psiLatest($devName);
            if (!$psi) continue;
            $perf = array_values(array_filter(array_map(fn($x) => $x['perf'], $psi), fn($x) => $x !== null));
            $hs .= $line($label . ' (PageSpeed, ultima misura)', $perf ? $n(array_sum($perf) / count($perf), 0) . '/100 su ' . count($perf) . ' pagine, la più lenta ' . $psi[0]['url'] . ' (' . $n((int)$psi[0]['perf']) . ')' : 'n.d.');
        }

        // ------------------------------------------------ lavori
        $since = (new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone(self::TZ)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $errs = array_filter($r->runs(200), fn($x) => !(int)$x['ok'] && (string)$x['started_at'] >= $since);
        $j = $sec('Lavori automatici');
        $j .= $errs ? implode('', array_map(fn($x) => '- ' . $x['job'] . ' ' . substr((string)$x['started_at'], 0, 16) . ' UTC: ' . mb_substr((string)$x['message'], 0, 200) . "\n", array_slice(array_values($errs), 0, 8))) : "- Tutti i lavori riusciti.\n";
        foreach ($notes as $note) $j .= '- Prima dell\'invio: ' . $note . "\n";
        if ($errs) $alerts[] = count($errs) . ' lavori automatici con errore';

        // ------------------------------------------------ composizione
        $head = 'Audit giornaliero SEO, Analytics e salute del sito' . "\n" . $host . ' - ' . $dLabel . "\n\n"
            . 'In sintesi: ' . $n($t['visitors']) . ' visitatori, ' . $n($t['views']) . ' pagine viste, ' . $n($sum($hk, 'hits')) . " richieste totali al server.\n"
            . ($alerts ? "Da guardare:\n" . implode('', array_map(fn($x) => '! ' . $x . "\n", $alerts)) : "Nessun segnale da guardare.\n");
        $foot = "\n--\nDashboard: " . $m->base() . "/backend/?section=p-tps-seo-manager-analytics\n"
            . "Email automatica di TPS SEO Manager, ogni giorno dalle 01:00 (ora italiana) con i dati del giorno precedente.\n";
        $text = $head . $v . $a . $b . $s . $hs . $j;
        if (mb_strlen($text) + mb_strlen($foot) > self::MAX) $text = mb_substr($text, 0, self::MAX - mb_strlen($foot) - 60) . "\n[... testo accorciato: il resto è nella dashboard]\n";
        $subject = 'Audit ' . $host . ' ' . $dLabel . ': ' . $t['visitors'] . ' visitatori, ' . $sum($hk, 'hits') . ' richieste' . ($alerts ? ', ' . count($alerts) . ' da guardare' : '');
        return [$subject, $text . $foot];
    }
}
