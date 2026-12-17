<?php
declare(strict_types=1);
/**
 * TPS SEO Manager — componenti HTML del pannello. La CSP del pannello non ammette script né stili in linea:
 * grafici e barre sono SVG disegnati dal server (attributi, non stili), tooltip con <title>, stili in assets/seo.css.
 */
final class TpsSeoUi
{
    public static function e(mixed $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

    public static function n(int|float $v, int $dec = 0): string { return number_format((float)$v, $dec, ',', '.'); }

    public static function pct(float $v, int $dec = 1): string { return self::n($v * 100, $dec) . '%'; }

    public static function date(string $d): string { $t = DateTimeImmutable::createFromFormat('Y-m-d', substr($d, 0, 10)); return $t ? $t->format('d/m') : $d; }

    /** Variazione rispetto al periodo precedente. $better: 'up' (più è meglio) o 'down' (posizione: meno è meglio). */
    public static function delta(?float $now, ?float $prev, string $better = 'up', bool $percent = true, int $dec = 0): string
    {
        if ($now === null || $prev === null) return '<span class="seo-delta">—</span>';
        if ($percent) {
            if ($prev == 0.0) return $now > 0 ? '<span class="seo-delta up">nuovo</span>' : '<span class="seo-delta">—</span>';
            $d = ($now - $prev) / $prev * 100; $txt = ($d > 0 ? '+' : '') . self::n($d, 0) . '%';
        } else {
            $d = $now - $prev; $txt = $better === 'down' ? self::n(abs($d), $dec) . ($d < 0 ? ' più in alto' : ' più in basso') : ($d > 0 ? '+' : '') . self::n($d, $dec);
        }
        if (abs($d) < 0.05) return '<span class="seo-delta">=</span>';
        $good = $better === 'up' ? $d > 0 : $d < 0;
        return '<span class="seo-delta ' . ($good ? 'up' : 'down') . '">' . ($good ? '▲ ' : '▼ ') . self::e($txt) . '</span>';
    }

    /** Riquadro numero chiave. */
    public static function kpi(string $label, string $value, string $delta = '', string $note = ''): string
    {
        return '<section class="panel metric seo-kpi"><h2>' . self::e($label) . '</h2><strong>' . $value . '</strong><p>' . $delta . ($note !== '' ? ' <span class="seo-muted">' . self::e($note) . '</span>' : '') . '</p></section>';
    }

    /** Barra proporzionale (SVG). */
    public static function bar(float $v, float $max, string $cls = ''): string
    {
        $w = $max > 0 ? max(0.5, min(100, $v / $max * 100)) : 0;
        return '<svg class="seo-bar ' . self::e($cls) . '" viewBox="0 0 100 6" preserveAspectRatio="none" aria-hidden="true"><rect class="seo-bar-bg" width="100" height="6" rx="1"/><rect class="seo-bar-fg" width="' . round($w, 2) . '" height="6" rx="1"/></svg>';
    }

    /** Tinta di una serie: s1→blu, s2→arancio, s3→acqua (o un tono esplicito). */
    public const TONES = ['blue', 'orange', 'aqua', 'yellow', 'magenta', 'violet', 'green', 'red'];
    private static function tone(string $cls): string { return ['s1' => 'blue', 's2' => 'orange', 's3' => 'aqua'][$cls] ?? (in_array($cls, self::TONES, true) ? $cls : 'blue'); }

    /** Curva morbida (Catmull-Rom → Bézier) per una lista di punti. @param list<array{0:float,1:float}> $p */
    private static function smooth(array $p): string
    {
        $n = count($p);
        if ($n === 0) return '';
        $d = 'M' . round($p[0][0], 1) . ' ' . round($p[0][1], 1);
        for ($i = 0; $i < $n - 1; $i++) {
            $p0 = $p[max(0, $i - 1)]; $p1 = $p[$i]; $p2 = $p[$i + 1]; $p3 = $p[min($n - 1, $i + 2)];
            $c1 = [$p1[0] + ($p2[0] - $p0[0]) / 6, $p1[1] + ($p2[1] - $p0[1]) / 6];
            $c2 = [$p2[0] - ($p3[0] - $p1[0]) / 6, $p2[1] - ($p3[1] - $p1[1]) / 6];
            $d .= ' C' . round($c1[0], 1) . ' ' . round($c1[1], 1) . ',' . round($c2[0], 1) . ' ' . round($c2[1], 1) . ',' . round($p2[0], 1) . ' ' . round($p2[1], 1);
        }
        return $d;
    }

    /**
     * Grafico ad area su giorni: curve morbide, riempimento sfumato, una sola scala.
     * @param list<string> $days
     * @param list<array{label:string,cls:string,values:array<string,?float>}> $series misure diverse vanno in grafici separati
     * @param array{invert?:bool,height?:int,width?:int,format?:callable} $opt invert: asse invertito (posizione)
     */
    public static function chart(array $days, array $series, array $opt = []): string
    {
        $W = (int)($opt['width'] ?? 760); $H = (int)($opt['height'] ?? 240); $pl = 46; $pr = 16; $pt = 14; $pb = 30;
        $n = count($days);
        if ($n === 0) return '';
        $invert = !empty($opt['invert']);
        $lo = null; $hi = null;
        foreach ($series as $s) foreach ($s['values'] as $v) if ($v !== null) { $lo = $lo === null ? $v : min($lo, $v); $hi = $hi === null ? $v : max($hi, $v); }
        if ($lo === null) return '<p class="seo-muted">Nessun dato nel periodo.</p>';
        if ($invert) { $lo = max(1, floor($lo)); $hi = max($lo + 4, ceil($hi)); } else { $lo = 0; $hi = max(4, self::nice($hi)); } // conteggi: tacche intere
        $x = fn(int $i) => $pl + ($n > 1 ? $i * ($W - $pl - $pr) / ($n - 1) : ($W - $pl - $pr) / 2);
        $y = fn(float $v) => $invert ? $pt + ($v - $lo) / max(1e-9, $hi - $lo) * ($H - $pt - $pb) : $H - $pb - ($v - $lo) / max(1e-9, $hi - $lo) * ($H - $pt - $pb);
        $svg = '<svg class="seo-chart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . self::e(implode(', ', array_column($series, 'label'))) . '">';
        foreach ([0, 0.25, 0.5, 0.75, 1] as $f) {
            $gy = round($pt + $f * ($H - $pt - $pb), 1);
            $val = $invert ? $lo + $f * ($hi - $lo) : $hi - $f * ($hi - $lo);
            $svg .= '<line class="seo-grid' . ($f === 1 ? ' seo-base' : '') . '" x1="' . $pl . '" x2="' . ($W - $pr) . '" y1="' . $gy . '" y2="' . $gy . '"/>'
                . '<text class="seo-axis" x="' . ($pl - 8) . '" y="' . ($gy + 4) . '" text-anchor="end">' . self::e(self::short($invert ? round($val) : $val)) . '</text>';
        }
        $step = max(1, (int)ceil($n / 8));
        for ($i = 0; $i < $n; $i += $step) $svg .= '<text class="seo-axis" x="' . round($x($i), 1) . '" y="' . ($H - 8) . '" text-anchor="middle">' . self::e(self::date($days[$i])) . '</text>';
        $base = $invert ? $pt : $H - $pb;
        $marks = '';
        foreach ($series as $k => $s) {
            $tone = self::tone($s['cls']);
            $segs = []; $cur = [];
            foreach ($days as $i => $d) {
                $v = $s['values'][$d] ?? ($invert ? null : 0.0);
                if ($v === null) { if ($cur) $segs[] = $cur; $cur = []; continue; }
                $cur[] = [$x($i), $y((float)$v), $d, (float)$v];
                $marks .= '<circle class="seo-hit" cx="' . round($x($i), 1) . '" cy="' . round($y((float)$v), 1) . '" r="11"><title>' . self::e(self::date($d) . ' · ' . $s['label'] . ': ' . (isset($opt['format']) ? ($opt['format'])((float)$v) : self::n((float)$v, $invert ? 1 : 0))) . '</title></circle>';
            }
            if ($cur) $segs[] = $cur;
            foreach ($segs as $seg) {
                $line = self::smooth(array_map(fn($q) => [$q[0], $q[1]], $seg));
                if (count($seg) > 1 && !$invert) $svg .= '<path class="seo-area tone-' . $tone . (count($series) > 1 ? ' seo-area-soft' : '') . '" d="' . $line . ' L' . round(end($seg)[0], 1) . ' ' . $base . ' L' . round($seg[0][0], 1) . ' ' . $base . ' Z"/>';
                $svg .= '<path class="seo-line tone-' . $tone . '" d="' . $line . '"/>';
                if ($n <= 31) foreach ($seg as $q) $svg .= '<circle class="seo-dot tone-' . $tone . '" cx="' . round($q[0], 1) . '" cy="' . round($q[1], 1) . '" r="3.5"/>';
            }
        }
        $svg .= $marks . '</svg>';
        if (count($series) === 1) return '<div class="seo-chart-wrap">' . $svg . '</div>';
        $legend = '<p class="seo-legend">';
        foreach ($series as $s) $legend .= '<span><i class="seo-key tone-' . self::tone($s['cls']) . '"></i>' . self::e($s['label']) . '</span>';
        return '<div class="seo-chart-wrap">' . $legend . '</p>' . $svg . '</div>';
    }

    /** Linea minima di tendenza (posizione: asse invertito). @param array<string,?float> $values */
    public static function spark(array $days, array $values, bool $invert = true): string
    {
        $vals = array_filter(array_map(fn($d) => $values[$d] ?? null, $days), fn($v) => $v !== null);
        if (count($vals) < 2) return '<span class="seo-muted">—</span>';
        $lo = min($vals); $hi = max($vals); $n = count($days);
        $pts = [];
        foreach ($days as $i => $d) {
            if (!isset($values[$d])) continue;
            $f = ($values[$d] - $lo) / max(0.001, $hi - $lo);
            $pts[] = round($i * 100 / max(1, $n - 1), 1) . ',' . round($invert ? 2 + $f * 16 : 18 - $f * 16, 1);
        }
        return '<svg class="seo-spark" viewBox="0 0 100 20" preserveAspectRatio="none" aria-hidden="true"><polyline points="' . implode(' ', $pts) . '"/></svg>';
    }


    // ------------------------------------------------------------------ cruscotto

    /** Stato (colore di stato + icona + etichetta: mai il colore da solo). */
    public const STATUS = ['good' => ['✓', 'seo-st-good'], 'warning' => ['!', 'seo-st-warn'], 'serious' => ['!', 'seo-st-serious'], 'critical' => ['✕', 'seo-st-crit']];

    public static function status(string $level, string $label): string
    {
        [$icon, $cls] = self::STATUS[$level] ?? self::STATUS['warning'];
        return '<span class="seo-status ' . $cls . '"><span class="seo-status-icon" aria-hidden="true">' . $icon . '</span>' . self::e($label) . '</span>';
    }

    /** Icone del cruscotto (tratto 2px, 24×24). */
    public const ICONS = [
        'users' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.6 3.4-5.5 6.5-5.5s5.7 1.9 6.5 5.5"/><circle cx="17" cy="9" r="2.5"/><path d="M16.5 14.6c2.6.2 4.3 1.9 5 4.9"/>',
        'eye' => '<path d="M2 12s3.6-6.5 10-6.5S22 12 22 12s-3.6 6.5-10 6.5S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'search' => '<circle cx="10.5" cy="10.5" r="6.5"/><path d="M15.5 15.5 21 21"/>',
        'layers' => '<path d="M12 3 2.5 8 12 13l9.5-5z"/><path d="m2.5 13 9.5 5 9.5-5"/>',
        'bot' => '<rect x="4" y="8" width="16" height="11" rx="3"/><path d="M12 4v4M9 13h.01M15 13h.01"/>',
        'spark' => '<path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5 18 18M6 18l2.5-2.5M15.5 8.5 18 6"/>',
        'alert' => '<path d="M12 3 2 20h20z"/><path d="M12 10v4M12 17h.01"/>',
        'click' => '<path d="m9 9 11 4-4.5 1.5L14 19z"/><path d="M5 3.5 6 6M3.5 5 6 6M9 2.5V5"/>',
        'target' => '<circle cx="12" cy="12" r="8.5"/><circle cx="12" cy="12" r="4.5"/><circle cx="12" cy="12" r="1"/>',
        'percent' => '<path d="M19 5 5 19"/><circle cx="7" cy="7" r="2.5"/><circle cx="17" cy="17" r="2.5"/>',
        'shield' => '<path d="M12 3 4 6v6c0 4.5 3.4 8 8 9 4.6-1 8-4.5 8-9V6z"/><path d="m8.5 12 2.5 2.5 4.5-5"/>',
        'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.5 3.8 5.5 3.8 9s-1.3 6.5-3.8 9c-2.5-2.5-3.8-5.5-3.8-9S9.5 5.5 12 3z"/>',
        'phone' => '<rect x="7" y="2.5" width="10" height="19" rx="2.5"/><path d="M11 18.5h2"/>',
        'monitor' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
        'share' => '<circle cx="6" cy="12" r="2.5"/><circle cx="18" cy="6" r="2.5"/><circle cx="18" cy="18" r="2.5"/><path d="m8.3 10.9 7.4-3.8M8.3 13.1l7.4 3.8"/>',
        'link' => '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
        'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3.5 6 8.5 7 8.5-7"/>',
        'arrow' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'trophy' => '<path d="M8 4h8v5a4 4 0 0 1-8 0z"/><path d="M8 6H4.5a3 3 0 0 0 3.5 4M16 6h3.5a3 3 0 0 1-3.5 4M12 13v4M8.5 20h7"/>',
    ];

    public static function icon(string $name, string $tone = 'blue'): string
    {
        return '<span class="seo-ico tone-' . self::e($tone) . '" aria-hidden="true"><svg viewBox="0 0 24 24">' . (self::ICONS[$name] ?? self::ICONS['spark']) . '</svg></span>';
    }

    /**
     * Riquadro con icona colorata, numero grande, variazione e area di tendenza.
     * @param list<?float> $trend valori giornalieri (null = giorno senza dati)
     */
    public static function tile(string $label, string $value, string $delta = '', array $trend = [], string $note = '', bool $hero = false, bool $invert = false, string $tone = 'blue', string $icon = 'spark'): string
    {
        $spark = count(array_filter($trend, fn($v) => $v !== null)) >= 2 ? self::trend($trend, $invert, $hero ? 70 : 44, $label, $tone) : '';
        return '<section class="panel seo-tile tile-' . self::e($tone) . ($hero ? ' seo-hero' : '') . '"><header>' . self::icon($icon, $tone) . '<h2>' . self::e($label) . '</h2></header><p class="seo-tile-value">' . $value . '</p>'
            . '<p class="seo-tile-meta">' . $delta . ($note !== '' ? ' <span class="seo-muted">' . self::e($note) . '</span>' : '') . '</p>' . $spark . '</section>';
    }

    /** Area di tendenza di un riquadro, sfumata nel colore del riquadro. @param list<?float> $values */
    public static function trend(array $values, bool $invert, int $h, string $label, string $tone = 'blue'): string
    {
        $vals = array_values($values);
        $ok = array_filter($vals, fn($v) => $v !== null);
        $lo = min($ok); $hi = max($ok); $n = count($vals); $W = 300;
        if ($hi - $lo < 1e-9) { $lo -= 1; $hi += 1; }
        $pts = [];
        foreach ($vals as $i => $v) {
            if ($v === null) continue;
            $f = ($v - $lo) / ($hi - $lo);
            $pts[] = [2 + $i * ($W - 4) / max(1, $n - 1), $invert ? 4 + $f * ($h - 10) : $h - 4 - $f * ($h - 10)];
        }
        $line = self::smooth($pts);
        $last = end($pts);
        return '<svg class="seo-trend" viewBox="0 0 ' . $W . ' ' . $h . '" preserveAspectRatio="none" role="img" aria-label="' . self::e('Tendenza: ' . $label) . '">'
            . '<path class="seo-area tone-' . self::e($tone) . '" d="' . $line . ' L' . round($last[0], 1) . ' ' . $h . ' L' . round($pts[0][0], 1) . ' ' . $h . ' Z"/>'
            . '<path class="seo-line tone-' . self::e($tone) . '" d="' . $line . '"/></svg>';
    }

    /**
     * Barra segmentata (un intero diviso in parti), con legenda: nome, valore e quota per ogni parte.
     * @param list<array{label:string,value:float,cls:string}> $parts
     */
    public static function segbar(array $parts, string $unit = '', bool $legend = true): string
    {
        $parts = array_values(array_filter($parts, fn($p) => $p['value'] > 0));
        $tot = array_sum(array_column($parts, 'value'));
        if ($tot <= 0) return '<p class="seo-muted">Nessun dato nel periodo.</p>';
        $W = 1000; $gap = 4; $x = 0.0;
        $usable = $W - $gap * (count($parts) - 1);
        $svg = '<svg class="seo-segbar" viewBox="0 0 ' . $W . ' 28" preserveAspectRatio="none" role="img" aria-label="' . self::e(implode(', ', array_map(fn($p) => $p['label'] . ' ' . self::pct($p['value'] / $tot, 0), $parts))) . '">';
        foreach ($parts as $i => $p) {
            $w = max(2, $p['value'] / $tot * $usable);
            $svg .= '<rect class="seo-seg ' . self::e($p['cls']) . '" x="' . round($x, 1) . '" y="0" width="' . round($w, 1) . '" height="28" rx="4"><title>' . self::e($p['label'] . ': ' . self::n($p['value']) . ($unit !== '' ? " $unit" : '') . ' (' . self::pct($p['value'] / $tot, 0) . ')') . '</title></rect>';
            $x += $w + $gap;
        }
        if (!$legend) return $svg . '</svg>';
        $svg .= '</svg><ul class="seo-seglegend">';
        foreach ($parts as $p) $svg .= '<li><svg viewBox="0 0 12 12" aria-hidden="true"><rect class="seo-seg ' . self::e($p['cls']) . '" width="12" height="12" rx="3"/></svg><span>' . self::e($p['label']) . '</span><strong>' . self::pct($p['value'] / $tot, 0) . '</strong><span class="seo-muted">' . self::n($p['value']) . '</span></li>';
        return $svg . '</ul>';
    }

    /** Elenco di misure: nome, barra e valore per riga, barre allineate. @param list<array{label:string,value:float,max:float,text:string,cls?:string}> $rows */
    public static function meters(array $rows): string
    {
        if (!$rows) return '<p class="seo-muted">Nessun dato nel periodo.</p>';
        $h = '<ul class="seo-meters">';
        foreach ($rows as $r) {
            $w = $r['max'] > 0 ? max(0.8, min(100, $r['value'] / $r['max'] * 100)) : 0;
            $h .= '<li><span class="seo-meter-name">' . self::e($r['label']) . '</span><svg class="seo-meter" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true"><rect class="seo-meter-track" width="100" height="10" rx="3"/><rect class="seo-meter-fill ' . self::e($r['cls'] ?? '') . '" width="' . round($w, 2) . '" height="10" rx="3"/></svg><span class="seo-meter-value">' . $r['text'] . '</span></li>';
        }
        return $h . '</ul>';
    }

    /** Anello di misura (valore su massimo) con il numero al centro e lo stato sotto. */
    public static function gaugeTile(string $label, float $value, float $max, string $valueText, string $level, string $statusLabel, string $note = '', string $icon = 'shield'): string
    {
        $f = $max > 0 ? max(0, min(1, $value / $max)) : 0;
        $r = 52; $c = 2 * M_PI * $r;
        $cls = self::STATUS[$level][1] ?? 'seo-st-warn';
        $ring = '<svg class="seo-ring" viewBox="0 0 128 128" role="img" aria-label="' . self::e("$label: " . strip_tags($valueText)) . '">'
            . '<circle class="seo-ring-track" cx="64" cy="64" r="' . $r . '"/>'
            . ($f > 0 ? '<circle class="seo-ring-fill ' . $cls . '" cx="64" cy="64" r="' . $r . '" stroke-dasharray="' . round($c * $f, 1) . ' ' . round($c, 1) . '" transform="rotate(-90 64 64)"/>' : '')
            . '<text class="seo-ring-text" x="64" y="70" text-anchor="middle">' . self::e(strip_tags(explode('<small>', $valueText)[0])) . '</text>'
            . (str_contains($valueText, '<small>') ? '<text class="seo-ring-sub" x="64" y="90" text-anchor="middle">' . self::e(strip_tags('<small>' . explode('<small>', $valueText)[1])) . '</text>' : '')
            . '</svg>';
        return '<section class="panel seo-tile seo-gauge"><header>' . self::icon($icon, $level === 'good' ? 'green' : ($level === 'critical' ? 'red' : 'yellow')) . '<h2>' . self::e($label) . '</h2></header>'
            . '<div class="seo-gauge-body">' . $ring . '<div><p class="seo-tile-meta">' . self::status($level, $statusLabel) . '</p>' . ($note !== '' ? '<p class="seo-muted">' . self::e($note) . '</p>' : '') . '</div></div></section>';
    }

    /** Elenco con icona colorata, nome, barra e valore (canali, dispositivi). @param list<array{label:string,value:float,max:float,text:string,tone:string,icon:string}> $rows */
    public static function rankList(array $rows): string
    {
        if (!array_filter($rows, fn($r) => $r['value'] > 0)) return '<p class="seo-muted">Nessun dato nel periodo.</p>';
        $h = '<ul class="seo-ranklist">';
        foreach ($rows as $r) {
            $w = $r['max'] > 0 ? max(0.8, min(100, $r['value'] / $r['max'] * 100)) : 0;
            $h .= '<li>' . self::icon($r['icon'], $r['tone']) . '<div><p><span>' . self::e($r['label']) . '</span><span class="seo-rank-val">' . $r['text'] . '</span></p>'
                . '<svg class="seo-meter" viewBox="0 0 100 8" preserveAspectRatio="none" aria-hidden="true"><rect class="seo-meter-track" width="100" height="8" rx="4"/><rect class="seo-meter-fill tone-' . self::e($r['tone']) . '" width="' . round($w, 2) . '" height="8" rx="4"/></svg></div></li>';
        }
        return $h . '</ul>';
    }

    /** Marchio del sito (backend/site.php). */
    public static function brand(): string { return function_exists('webCoreBrand') ? webCoreBrand() : 'il sito'; }
    public static function domain(): string { return function_exists('webCoreSiteDefinition') ? (string)webCoreSiteDefinition()['domain'] : 'il sito'; }

    /** Testata colorata della sezione. */
    public static function header(string $title, string $subtitle, string $nav): string
    {
        return self::defs() . '<section class="seo-banner"><div><p class="seo-banner-kicker">' . self::e(self::brand()) . ' · ' . self::e(date('Y')) . '</p><h2>' . self::e($title) . '</h2><p>' . $subtitle . '</p></div>' . $nav . '</section>';
    }

    /** Sfumature per aree e tendenze (una volta per pagina). */
    public static function defs(): string
    {
        $g = '';
        foreach (self::TONES as $t) $g .= '<linearGradient id="seo-g-' . $t . '" x1="0" y1="0" x2="0" y2="1"><stop offset="0" class="seo-stop tone-' . $t . '"/><stop offset="1" class="seo-stop seo-stop-end tone-' . $t . '"/></linearGradient>';
        return '<svg class="seo-defs" width="0" height="0" aria-hidden="true" focusable="false"><defs>' . $g . '</defs></svg>';
    }

    private static function nice(float $v): float
    {
        if ($v <= 0) return 1;
        $e = 10 ** floor(log10($v)); $f = $v / $e;
        return ($f <= 1 ? 1 : ($f <= 2 ? 2 : ($f <= 5 ? 5 : 10))) * $e;
    }

    private static function short(float $v): string
    {
        if (abs($v) >= 1000000) return self::n($v / 1000000, 1) . 'M';
        if (abs($v) >= 1000) return self::n($v / 1000, abs($v) >= 10000 ? 0 : 1) . 'k';
        return self::n($v, $v != floor($v) ? 1 : 0);
    }

    /** Tabella semplice. @param list<string> $head @param list<list<string>> $rows celle già in HTML */
    public static function table(array $head, array $rows, string $empty = 'Nessun dato nel periodo.', string $cls = ''): string
    {
        $h = '<div class="audit-scroll"><table class="seo-table ' . self::e($cls) . '"><thead><tr>';
        foreach ($head as $c) $h .= '<th>' . self::e($c) . '</th>';
        $h .= '</tr></thead><tbody>';
        foreach ($rows as $r) $h .= '<tr><td>' . implode('</td><td>', $r) . '</td></tr>';
        if (!$rows) $h .= '<tr><td colspan="' . count($head) . '" class="seo-muted">' . self::e($empty) . '</td></tr>';
        return $h . '</tbody></table></div>';
    }

    /** Percorso o URL mostrato corto, con collegamento alla pagina pubblica. */
    public static function link(string $urlOrPath, string $base): string
    {
        $url = str_starts_with($urlOrPath, 'http') ? $urlOrPath : rtrim($base, '/') . $urlOrPath;
        $label = (string)(parse_url($url, PHP_URL_PATH) ?: '/');
        return '<a href="' . self::e($url) . '" target="_blank" rel="noopener noreferrer" class="seo-url">' . self::e(rawurldecode($label)) . '</a>';
    }

    /** Selettore del periodo e schede. @param array<string,string> $tabs */
    public static function nav(string $section, array $tabs, string $tab, int $days, array $periods = [7, 28, 90]): string
    {
        $h = $tabs ? '<nav class="seo-tabs" aria-label="Schede">' : '';
        foreach ($tabs as $id => $label) $h .= '<a href="?section=' . self::e($section) . '&amp;tab=' . self::e($id) . '&amp;days=' . $days . '"' . ($id === $tab ? ' aria-current="page"' : '') . '>' . self::e($label) . '</a>';
        $h .= ($tabs ? '</nav>' : '') . '<p class="seo-periods">Periodo: ';
        foreach ($periods as $p) $h .= '<a href="?section=' . self::e($section) . '&amp;tab=' . self::e($tab) . '&amp;days=' . $p . '"' . ($p === $days ? ' aria-current="true"' : '') . '>' . ($p === 365 ? '12 mesi' : $p . ' giorni') . '</a> ';
        return $h . '</p>';
    }

    /** Foglio di stile con l'impronta del file nell'indirizzo: a ogni versione il browser scarica quello nuovo. */
    public static function css(): string
    {
        $f = dirname(__DIR__) . '/assets/seo.css';
        $v = is_file($f) ? substr(hash_file('sha256', $f), 0, 10) : '0';
        return '<link rel="stylesheet" href="./?plugin_asset=tps-seo-manager/seo.css&amp;v=' . $v . '">';
    }
}
