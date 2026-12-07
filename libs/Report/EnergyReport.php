<?php

declare(strict_types=1);

/**
 * Energy Report (Kern, reines PHP, keine IPS-Abhaengigkeit). Schreibt nie auf den GEN24.
 *
 * 1) Viertelstunden (Leistungspreis, SNE-G-V): Mittelwert der Bezugsleistung je fester Viertelstunde
 *    (:00/:15/:30/:45), Monatsmaximum, Vormonat, geschaetzter Leistungspreis (gestaffelt, Mindestbemessung).
 *    Eine Viertelstunde zaehlt zum Monat ihres Beginns. Fehlende Netzdaten verkuerzen die Abdeckung;
 *    der Mittelwert gilt ueber die abgedeckte Zeit und zaehlt nur ab minCoverage fuers Monatsmaximum.
 * 2) Wallbox: Ladeerkennung (Start >= startW, Ende nach stopDelaySec darunter), Aufteilung je Takt:
 *    Netz = min(Wallbox, Bezug), Batterie = min(Rest, Batterie-Entladung), PV = Rest.
 *    Kosten: Netz x Netzpreis (Energie + Netzentgelte + Abgaben), PV und Batterie x Einspeiseverguetung.
 *    Summen je Ladung, Monat, Jahr und gesamt, Liste der letzten Ladungen.
 *
 * Eingang je Takt (step): now (Unix-Zeit), import (W, null = ungueltig), battery (W, + = Laden, null = unbekannt),
 * wallbox (W, null = ungueltig), gridCt (ct/kWh), feedInCt (ct/kWh).
 * Integration: der Wert eines Takts gilt fuer die Zeit seit dem vorigen Takt, hoechstens maxGapSec.
 */
class StorrEnergyReport
{
    /** @var array */
    private $cfg;

    public static function defaultConfig(): array
    {
        return [
            'startW' => 1000.0,
            'stopDelaySec' => 300,
            'maxGapSec' => 30,
            'historyCount' => 20,
            'minCoverage' => 0.5,      // Anteil der Viertelstunde mit gueltigen Netzdaten
            'peakThresholdKW' => 10.0,
            'peakPriceLow' => 2.57,    // EUR/kW/Monat bis zur Schwelle
            'peakPriceHigh' => 3.86,   // EUR/kW/Monat ueber der Schwelle
            'peakMinKW' => 2.0,
        ];
    }

    public function __construct(array $cfg = [])
    {
        $this->cfg = array_merge(self::defaultConfig(), $cfg);
    }

    /**
     * Ein Takt. Schreibt $state fort und liefert Ereignisse (Liste von [Kategorie, Text]).
     */
    public function step(array $in, array &$state): array
    {
        $ev = [];
        $now = (int)$in['now'];
        $last = $state['last'] ?? null;
        $state['last'] = $now;
        if ($last === null || $now <= $last) {
            if (!isset($state['q'])) {
                $state['q'] = ['start' => self::qStart($now), 'ws' => 0.0, 'cov' => 0.0];
            }
            $this->detect($in, $state, $now, $ev);   // Erkennung auch im ersten Takt
            return $ev;
        }
        $cov = min($now - $last, (int)$this->cfg['maxGapSec']);
        $from = $now - $cov;
        $import = isset($in['import']) ? max(0.0, (float)$in['import']) : null;

        // --- Viertelstunden ---
        if (!isset($state['q'])) {
            $state['q'] = ['start' => self::qStart($from), 'ws' => 0.0, 'cov' => 0.0];
        }
        // Luecke: Viertelstunden ohne Daten abschliessen
        if (self::qStart($from) !== $state['q']['start']) {
            $this->closeQuarter($state, $ev);
            $state['q'] = ['start' => self::qStart($from), 'ws' => 0.0, 'cov' => 0.0];
        }
        $t = $from;
        while ($t < $now) {
            $qs = self::qStart($t);
            if ($qs !== $state['q']['start']) {
                $this->closeQuarter($state, $ev);
                $state['q'] = ['start' => $qs, 'ws' => 0.0, 'cov' => 0.0];
            }
            $e = min($qs + 900, $now);
            if ($import !== null) {
                $state['q']['ws'] += $import * ($e - $t);
                $state['q']['cov'] += $e - $t;
            }
            $t = $e;
        }
        if (self::qStart($now) !== $state['q']['start']) {   // Takt genau auf der Grenze
            $this->closeQuarter($state, $ev);
            $state['q'] = ['start' => self::qStart($now), 'ws' => 0.0, 'cov' => 0.0];
        }

        // --- Wallbox ---
        $was = !empty($state['wb']['chg']);
        $chg = $this->detect($in, $state, $now, $ev);
        if ($was || $chg) {
            $this->integrateWallbox($in, $import, $cov, $now, $state);
        }
        if ($was && !$chg) {
            $this->closeSession($state, $ev);
        }
        return $ev;
    }

    // ------------------------------------------------------------------ Viertelstunden

    public static function qStart(int $t): int
    {
        return intdiv($t, 900) * 900;
    }

    private function closeQuarter(array &$state, array &$ev): void
    {
        $q = $state['q'];
        $avg = $q['cov'] > 0 && $q['cov'] >= $this->cfg['minCoverage'] * 900 ? $q['ws'] / $q['cov'] : null;
        $state['lastQ'] = ['start' => $q['start'], 'w' => $avg, 'cov' => $q['cov'] / 900];
        $month = date('Y-m', $q['start']);
        if (($state['qMonth'] ?? null) !== $month) {
            if (isset($state['qMonth'])) {
                $state['prevMax'] = $state['max'] ?? null;
                $state['prevMonth'] = $state['qMonth'];
                $ev[] = ['Monat', 'Neuer Monat ' . $month . ', Vormonat Maximum ' . self::fmtW($state['prevMax']['w'] ?? null)];
            }
            $state['qMonth'] = $month;
            $state['max'] = null;
        }
        $ev[] = ['Viertelstunde', date('H:i', $q['start']) . ' Mittel ' . self::fmtW($avg) . ' (Abdeckung ' . round($q['cov'] / 9) . ' %)'];
        if ($avg !== null && ($state['max'] === null || $avg > $state['max']['w'])) {
            $state['max'] = ['w' => $avg, 'start' => $q['start']];
            $ev[] = ['Maximum', 'Neues Monatsmaximum ' . self::fmtW($avg) . ' um ' . date('d.m. H:i', $q['start'])];
        }
    }

    /** Mittelwert der laufenden Viertelstunde (bisher), null ohne Daten. */
    public function currentQuarterW(array $state): ?float
    {
        $q = $state['q'] ?? null;
        return $q !== null && $q['cov'] > 0 ? $q['ws'] / $q['cov'] : null;
    }

    /** Leistungspreis fuer ein Monatsmaximum in W: Mindestbemessung, kW auf 2 Stellen, Anteil ueber der Schwelle teurer. */
    public function peakCost(?float $maxW): float
    {
        $kw = max((float)$this->cfg['peakMinKW'], round(($maxW ?? 0.0) / 1000, 2));
        $thr = (float)$this->cfg['peakThresholdKW'];
        return round(min($kw, $thr) * $this->cfg['peakPriceLow'] + max(0.0, $kw - $thr) * $this->cfg['peakPriceHigh'], 2);
    }

    // ------------------------------------------------------------------ Wallbox

    private function detect(array $in, array &$state, int $now, array &$ev): bool
    {
        $wb = isset($in['wallbox']) ? (float)$in['wallbox'] : null;
        $above = $wb !== null && $wb >= $this->cfg['startW'];
        $chg = !empty($state['wb']['chg']);
        if ($above) {
            if (!$chg) {
                $state['wb']['sess'] = ['start' => $now, 'lastAbove' => $now, 'kwh' => 0.0, 'pv' => 0.0, 'batt' => 0.0, 'grid' => 0.0, 'cost' => 0.0];
                $ev[] = ['Wallbox', 'Ladung erkannt (' . round($wb) . ' W)'];
            }
            $chg = true;
            $state['wb']['below'] = null;
            $state['wb']['sess']['lastAbove'] = $now;
        } elseif ($chg) {
            $since = $state['wb']['below'] ?? null;
            if ($since === null) {
                $since = $now;
                $state['wb']['below'] = $now;
            }
            if ($now - (int)$since >= (int)$this->cfg['stopDelaySec']) {
                $chg = false;
                $state['wb']['below'] = null;
            }
        }
        $state['wb']['chg'] = $chg;
        return $chg;
    }

    private function integrateWallbox(array $in, ?float $import, int $cov, int $now, array &$state): void
    {
        $wb = max(0.0, (float)($in['wallbox'] ?? 0.0));
        if ($wb <= 0 || $cov <= 0) {
            return;
        }
        // ohne gueltigen Netzbezug zaehlt alles als Netz (konservativ), ohne Batteriewert keine Batterie-Entladung
        $gridW = $import === null ? $wb : min($wb, $import);
        $rest = $wb - $gridW;
        $dis = isset($in['battery']) ? max(0.0, -(float)$in['battery']) : 0.0;
        $battW = min($rest, $dis);
        $pvW = $rest - $battW;
        $h = $cov / 3600000.0;   // W * s -> kWh
        $d = ['kwh' => $wb * $h, 'pv' => $pvW * $h, 'batt' => $battW * $h, 'grid' => $gridW * $h];
        $d['cost'] = ($d['grid'] * (float)($in['gridCt'] ?? 0) + ($d['pv'] + $d['batt']) * (float)($in['feedInCt'] ?? 0)) / 100.0;

        $m = date('Y-m', $now);
        $y = date('Y', $now);
        if (($state['sums']['mKey'] ?? null) !== $m) {
            $state['sums']['m'] = self::zero();
            $state['sums']['mKey'] = $m;
        }
        if (($state['sums']['yKey'] ?? null) !== $y) {
            $state['sums']['y'] = self::zero();
            $state['sums']['yKey'] = $y;
        }
        if (!isset($state['sums']['t'])) {
            $state['sums']['t'] = self::zero();
        }
        foreach ($d as $k => $v) {
            $state['wb']['sess'][$k] += $v;
            $state['sums']['m'][$k] += $v;
            $state['sums']['y'][$k] += $v;
            $state['sums']['t'][$k] += $v;
        }
    }

    private function closeSession(array &$state, array &$ev): void
    {
        $s = $state['wb']['sess'];
        $entry = ['start' => $s['start'], 'end' => $s['lastAbove'], 'kwh' => round($s['kwh'], 3), 'pv' => round($s['pv'], 3),
            'batt' => round($s['batt'], 3), 'grid' => round($s['grid'], 3), 'cost' => round($s['cost'], 2)];
        $hist = $state['hist'] ?? [];
        array_unshift($hist, $entry);
        $state['hist'] = array_slice($hist, 0, max(1, (int)$this->cfg['historyCount']));
        $state['lastSess'] = $entry;
        $ev[] = ['Wallbox', sprintf('Ladung beendet: %s kWh (PV %s, Batterie %s, Netz %s), %s EUR',
            self::num($entry['kwh']), self::num($entry['pv']), self::num($entry['batt']), self::num($entry['grid']), number_format($entry['cost'], 2, ',', ''))];
    }

    /** Summen eines Zeitraums ('m', 'y', 't') bzw. der laufenden Ladung ('s'); Monat/Jahr nur, wenn sie zum Zeitpunkt $now gehoeren. */
    public static function sums(array $state, string $which, int $now): array
    {
        if ($which === 's') {
            return isset($state['wb']['sess']) && !empty($state['wb']['chg']) ? $state['wb']['sess'] : self::zero();
        }
        if ($which === 'm' && ($state['sums']['mKey'] ?? null) !== date('Y-m', $now)) {
            return self::zero();
        }
        if ($which === 'y' && ($state['sums']['yKey'] ?? null) !== date('Y', $now)) {
            return self::zero();
        }
        return $state['sums'][$which] ?? self::zero();
    }

    /** HTML-Tabelle der letzten Ladungen (fuer ~HTMLBox). */
    public static function historyHtml(array $state): string
    {
        $rows = '';
        foreach ($state['hist'] ?? [] as $h) {
            $dur = max(0, (int)$h['end'] - (int)$h['start']);
            $rows .= '<tr><td>' . date('d.m.Y', $h['start']) . '</td><td>' . date('H:i', $h['start']) . '–' . date('H:i', $h['end']) . '</td>'
                . '<td>' . sprintf('%d:%02d', intdiv($dur, 3600), intdiv($dur % 3600, 60)) . '</td>'
                . '<td>' . self::num($h['kwh']) . '</td><td>' . self::num($h['pv']) . '</td><td>' . self::num($h['batt']) . '</td>'
                . '<td>' . self::num($h['grid']) . '</td><td>' . number_format($h['cost'], 2, ',', '') . '</td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="8">noch keine Ladung</td></tr>';
        }
        return '<table style="width:100%;border-collapse:collapse;text-align:right">'
            . '<tr><th style="text-align:left">Datum</th><th>Zeit</th><th>Dauer</th><th>kWh</th><th>PV</th><th>Batterie</th><th>Netz</th><th>EUR</th></tr>'
            . $rows . '</table>';
    }

    private static function zero(): array
    {
        return ['kwh' => 0.0, 'pv' => 0.0, 'batt' => 0.0, 'grid' => 0.0, 'cost' => 0.0];
    }

    private static function num(float $v): string
    {
        return number_format($v, 2, ',', '');
    }

    public static function fmtW(?float $w): string
    {
        return $w === null ? '-' : round($w) . ' W';
    }
}
