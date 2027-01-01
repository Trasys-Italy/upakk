<?php
declare(strict_types=1);
/**
 * TPS SEO Manager — Google Analytics 4 (0.7.0): lettura con la Data API v1beta, ambito analytics.readonly.
 * L'accesso (OAuth o account di servizio) è quello di TpsSeoGsc con un ambito diverso. Si salvano solo aggregati per giorno.
 * Il tag sul sito è separato dalla lettura: public/api/ga4.php + assets/ga4-consent.js, solo dopo il consenso (Basic Consent Mode).
 */
final class TpsSeoGa4
{
    public const SCOPE = 'https://www.googleapis.com/auth/analytics.readonly';
    private const API = 'https://analyticsdata.googleapis.com/v1beta/properties/';
    private const ROWS = 100000;

    /** @param callable(string,string,array,string):array{0:int,1:string} $http */
    public function __construct(private readonly TpsSeoGsc $auth, private readonly string $property, private readonly mixed $http) {}

    /** ID numerico della proprietà ("properties/123" accettato); '' = nessuna. */
    public static function propertyId(string $v): string
    {
        $v = (string)preg_replace('#^properties/#', '', trim($v));
        if ($v === '') return '';
        if (preg_match('/^G-/i', $v)) throw new InvalidArgumentException('Questo è l\'ID misurazione (G-…): qui serve l\'ID numerico della proprietà, in GA4 → Amministrazione → Dettagli proprietà.');
        if (!preg_match('/^[0-9]{6,15}$/D', $v)) throw new InvalidArgumentException('ID proprietà GA4 non valido: solo cifre, es. 123456789.');
        return $v;
    }

    /** ID misurazione dello stream web (G-…); '' = nessuno. */
    public static function tagId(string $v): string
    {
        $v = strtoupper(trim($v));
        if ($v !== '' && !preg_match('/^G-[A-Z0-9]{6,14}$/D', $v)) throw new InvalidArgumentException('ID misurazione non valido: ha la forma G-XXXXXXXXXX (GA4 → Amministrazione → Stream di dati → Web).');
        return $v;
    }

    private function call(string $method, array $body): array
    {
        [$code, $raw] = ($this->http)('POST', self::API . $this->property . ':' . $method,
            ['Authorization: Bearer ' . $this->auth->accessToken(), 'Content-Type: application/json'], (string)json_encode($body, JSON_UNESCAPED_SLASHES));
        $j = json_decode($raw, true);
        if ($code === 200 && is_array($j)) return $j;
        $msg = mb_substr((string)($j['error']['message'] ?? ''), 0, 200);
        throw new RuntimeException('Google Analytics 4: ' . match (true) {
            $code === 429 => 'limite di richieste di Google raggiunto (HTTP 429). I dati già scaricati restano: si riprova al prossimo passaggio notturno.',
            $code === 403 && preg_match('/has not been used|is disabled/i', $msg) === 1 => 'la "Google Analytics Data API" non è abilitata nel progetto Google Cloud. Abilitala, aspetta qualche minuto e riprova.',
            $code === 403 => 'l\'account collegato non può leggere la proprietà ' . $this->property . ' (HTTP 403). Aggiungilo in GA4 → Amministrazione → Gestione accessi alla proprietà, ruolo Visualizzatore.',
            default => 'HTTP ' . $code . ($msg !== '' ? ' — ' . $msg : ''),
        });
    }

    /** Verifica che la proprietà sia leggibile. */
    public function check(): void
    {
        $this->call('runReport', ['dateRanges' => [['startDate' => '7daysAgo', 'endDate' => 'yesterday']], 'metrics' => [['name' => 'sessions']], 'limit' => '1']);
    }

    /**
     * Scarica il periodo (giorni inclusi, fuso della proprietà) e sostituisce i giorni nel database.
     * Un solo gruppo di 5 rapporti: una chiamata al giorno per sito.
     * @return array{days:int,rows:int,truncated:bool,quota:array<string,int>}
     */
    public function sync(TpsSeoDb $db, string $from, string $to): array
    {
        $rep = fn(array $dims, array $metrics): array => ['dateRanges' => [['startDate' => $from, 'endDate' => $to]],
            'dimensions' => array_map(fn($n) => ['name' => $n], $dims), 'metrics' => array_map(fn($n) => ['name' => $n], $metrics),
            'limit' => (string)self::ROWS, 'returnPropertyQuota' => true];
        $m = ['sessions', 'totalUsers', 'engagedSessions', 'keyEvents'];
        $j = $this->call('batchRunReports', ['requests' => [
            $rep(['date'], ['sessions', 'totalUsers', 'newUsers', 'engagedSessions', 'userEngagementDuration', 'keyEvents']),
            $rep(['date', 'sessionDefaultChannelGroup'], $m),
            $rep(['date', 'sessionSourceMedium'], $m),
            $rep(['date', 'landingPagePlusQueryString'], $m),
            $rep(['date', 'eventName'], ['eventCount', 'keyEvents']),
        ]]);
        $reports = $j['reports'] ?? [];
        if (count($reports) !== 5) throw new RuntimeException('Google Analytics 4: risposta incompleta, dati precedenti conservati.');
        $truncated = false; $quota = [];
        $read = function (array $r) use (&$truncated, &$quota): array {
            $rows = $r['rows'] ?? [];
            if ((int)($r['rowCount'] ?? 0) > count($rows)) $truncated = true;
            foreach (['tokensPerDay', 'tokensPerHour'] as $q) if (isset($r['propertyQuota'][$q]['remaining'])) $quota[$q] = (int)$r['propertyQuota'][$q]['remaining'];
            $out = [];
            foreach ($rows as $x) {
                $d = array_column($x['dimensionValues'] ?? [], 'value');
                if (!preg_match('/^(\d{4})(\d{2})(\d{2})$/D', (string)($d[0] ?? ''), $p)) continue;
                $out[] = ["$p[1]-$p[2]-$p[3]", (string)($d[1] ?? ''), array_map('floatval', array_column($x['metricValues'] ?? [], 'value'))];
            }
            return $out;
        };
        $days = $read($reports[0]);
        $sum = []; // giorno, tipo, voce => [sessioni, utenti, con interazione, eventi, eventi chiave]
        foreach (['c' => 1, 's' => 2, 'l' => 3, 'e' => 4] as $kind => $i) foreach ($read($reports[$i]) as [$day, $k, $v]) {
            // pagine: solo il percorso, i parametri dell'indirizzo possono contenere dati personali
            if ($kind === 'l') $k = (string)preg_replace('/[?#].*$/s', '', $k);
            $k = mb_substr($k === '' ? '(not set)' : $k, 0, 300);
            $row = $kind === 'e' ? [0, 0, 0, $v[0] ?? 0, $v[1] ?? 0] : [$v[0] ?? 0, $v[1] ?? 0, $v[2] ?? 0, 0, $v[3] ?? 0];
            foreach ($row as $n => $x) $sum[$day][$kind][$k][$n] = ($sum[$day][$kind][$k][$n] ?? 0) + $x;
        }
        $count = 0;
        $db->pdo->beginTransaction();
        try {
            foreach (['ga4_days', 'ga4_rows'] as $t) $db->exec('DELETE FROM ' . $db->t($t) . ' WHERE day>=? AND day<=?', [$from, $to]);
            foreach ($days as [$day, , $v]) $db->put('ga4_days', ['day' => $day], ['sessions' => (int)($v[0] ?? 0), 'users' => (int)($v[1] ?? 0), 'new_users' => (int)($v[2] ?? 0),
                'engaged' => (int)($v[3] ?? 0), 'engagement_sec' => (int)round($v[4] ?? 0), 'key_events' => (float)($v[5] ?? 0)]);
            $ins = $db->pdo->prepare('INSERT INTO ' . $db->t('ga4_rows') . ' (day,kind,k,sessions,users,engaged,events,key_events) VALUES (?,?,?,?,?,?,?,?)');
            foreach ($sum as $day => $kinds) foreach ($kinds as $kind => $list) foreach ($list as $k => $v) {
                $ins->execute([$day, $kind, (string)$k, (int)$v[0], (int)$v[1], (int)$v[2], (int)$v[3], (float)$v[4]]); $count++;
            }
            $db->pdo->commit();
        } catch (Throwable $e) { if ($db->pdo->inTransaction()) $db->pdo->rollBack(); throw $e; }
        return ['days' => count($days), 'rows' => $count, 'truncated' => $truncated, 'quota' => $quota];
    }

    /**
     * Script del tag per il sito pubblico (public/api/ga4.php): solo in produzione, con il plugin acceso, l'ID impostato e
     * l'interruttore attivo. Altrimenti una riga di commento: nessun banner di consenso e nessuna richiesta a Google.
     */
    public static function publicScript(string $privateDir, string $env, bool $pluginOn): string
    {
        $off = "/* GA4 non attivo */\n";
        if ($env !== 'production' || !$pluginOn) return $off;
        $f = $privateDir . '/plugin-data/tps-seo-manager/settings.json';
        $s = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        if (!is_array($s) || ($s['ga4_tag_on'] ?? false) !== true) return $off;
        try { $id = self::tagId((string)($s['ga4_tag_id'] ?? '')); } catch (InvalidArgumentException) { return $off; }
        $js = @file_get_contents(dirname(__DIR__) . '/assets/ga4-consent.js');
        return $id === '' || !is_string($js) ? $off : str_replace('__TPS_GA4_ID__', $id, $js);
    }
}
