<?php

declare(strict_types=1);

/** Tests des EnergyReport-Kerns (Viertelstunden, Monatsmaximum, Leistungspreis, Wallbox-Aufteilung und Summen). */
date_default_timezone_set('Europe/Vienna');
require_once __DIR__ . '/../libs/Report/EnergyReport.php';

$fail = 0;
$count = 0;
function check(bool $cond, string $msg): void
{
    global $fail, $count;
    $count++;
    if (!$cond) {
        $fail++;
        echo "FAIL: $msg\n";
    }
}
function near(?float $a, float $b, float $eps = 0.001): bool
{
    return $a !== null && abs($a - $b) <= $eps;
}
/** Takte alle $step s von $from bis $to (inkl.) mit festen Werten */
function feed(StorrEnergyReport $r, array &$st, int $from, int $to, array $vals, int $step = 5, array &$events = null): void
{
    for ($t = $from; $t <= $to; $t += $step) {
        $ev = $r->step(array_merge(['now' => $t], $vals), $st);
        if ($events !== null) {
            foreach ($ev as $e) {
                $events[] = $e;
            }
        }
    }
}

$r = new StorrEnergyReport();
$T0 = mktime(10, 0, 0, 12, 7, 2026);   // 07.12.2026 10:00 (Viertelstundengrenze)

// ---------- R1: Viertelstunden-Mittel ----------
$st = [];
feed($r, $st, $T0, $T0 + 450, ['import' => 2000.0]);           // erste Haelfte 2000 W
feed($r, $st, $T0 + 455, $T0 + 900, ['import' => 6000.0]);     // zweite Haelfte 6000 W (Takt 900 schliesst ab)
check(near($st['lastQ']['w'] ?? null, 4000.0, 15.0), 'R1 Mittel 10:00-10:15 = 4000 W (' . ($st['lastQ']['w'] ?? 'null') . ')');
check(($st['lastQ']['start'] ?? 0) === $T0, 'R1 Start der Viertelstunde 10:00');
check(near($st['max']['w'] ?? null, $st['lastQ']['w'], 0.001), 'R1 Monatsmaximum = erste Viertelstunde');
check(near($st['lastQ']['cov'], 1.0, 0.01), 'R1 Abdeckung 100 % (' . $st['lastQ']['cov'] . ')');

// ---------- R2: Takt ueber die Grenze wird aufgeteilt ----------
$st = [];
$r->step(['now' => $T0 + 895, 'import' => 1000.0], $st);
$r->step(['now' => $T0 + 905, 'import' => 3000.0], $st);   // 5 s alte, 5 s neue Viertelstunde mit 3000 W
check(($st['q']['start'] ?? 0) === $T0 + 900 && near($st['q']['ws'], 15000.0) && near($st['q']['cov'], 5.0), 'R2 Anteil in der neuen Viertelstunde 5 s');
check(near($r->currentQuarterW($st), 3000.0), 'R2 laufender Mittelwert 3000 W');

// ---------- R3: Luecken und Abdeckung ----------
$st = [];
feed($r, $st, $T0, $T0 + 300, ['import' => 5000.0]);
feed($r, $st, $T0 + 305, $T0 + 900, ['import' => null]);     // Netzdaten fehlen
check(array_key_exists('w', $st['lastQ']) && $st['lastQ']['w'] === null && near($st['lastQ']['cov'], 0.333, 0.01), 'R3 nur 33 % Abdeckung: Viertelstunde ungueltig');
check(array_key_exists('max', $st) && $st['max'] === null, 'R3 ungueltige Viertelstunde zaehlt nicht fuers Maximum');
feed($r, $st, $T0 + 905, $T0 + 1500, ['import' => 4000.0]);
feed($r, $st, $T0 + 1505, $T0 + 1800, ['import' => null]);
check(near($st['lastQ']['w'], 4000.0, 1.0) && near($st['max']['w'], 4000.0, 1.0), 'R3 66 % Abdeckung: Mittel ueber die abgedeckte Zeit zaehlt');
$st = [];
$r->step(['now' => $T0 + 100, 'import' => 8000.0], $st);
$r->step(['now' => $T0 + 3700, 'import' => 1000.0], $st);   // eine Stunde Pause (IPS aus)
check(($st['q']['start'] ?? 0) === $T0 + 3600 && near($st['q']['cov'], 30.0), 'R3 lange Pause: nur maxGap 30 s integriert, neue Viertelstunde');

// ---------- R4: Monatswechsel, letzte Viertelstunde zum alten Monat ----------
$st = [];
$M = mktime(23, 45, 0, 11, 30, 2026);   // 30.11.2026 23:45
feed($r, $st, $M - 900, $M, ['import' => 3000.0]);
feed($r, $st, $M + 5, $M + 900, ['import' => 9000.0]);   // 23:45-24:00 gehoert zum November
check(($st['qMonth'] ?? '') === '2026-11' && near($st['max']['w'], 9000.0, 1.0), 'R4 23:45-24:00 zaehlt zum alten Monat');
$evs = [];
feed($r, $st, $M + 905, $M + 1800, ['import' => 2000.0], 5, $evs);
check(($st['qMonth'] ?? '') === '2026-12' && near($st['max']['w'], 2000.0, 1.0), 'R4 neuer Monat beginnt mit eigenem Maximum');
check(near($st['prevMax']['w'], 9000.0, 1.0) && ($st['prevMonth'] ?? '') === '2026-11', 'R4 Vormonat 9000 W');
check(count(array_filter($evs, function ($e) { return $e[0] === 'Monat'; })) === 1, 'R4 genau ein Monatswechsel-Ereignis');

// ---------- R5: Leistungspreis ----------
check($r->peakCost(15490.0) === 46.89, 'R5 15,49 kW: 10 x 2,57 + 5,49 x 3,86 = 46,89 EUR (' . $r->peakCost(15490.0) . ')');
check($r->peakCost(12000.0) === 33.42, 'R5 12 kW = 33,42 EUR');
check($r->peakCost(5000.0) === 12.85, 'R5 5 kW = 12,85 EUR');
check($r->peakCost(800.0) === 5.14 && $r->peakCost(null) === 5.14, 'R5 Mindestbemessung 2 kW = 5,14 EUR');

// ---------- R6: Wallbox-Ladung, Aufteilung und Kosten ----------
$st = [];
$evs = [];
$base = ['import' => 0.0, 'battery' => 0.0, 'wallbox' => 0.0, 'gridCt' => 30.0, 'feedInCt' => 8.0];
$W0 = mktime(18, 0, 0, 12, 7, 2026);
feed($r, $st, $W0, $W0 + 60, $base, 5, $evs);
check(empty($st['wb']['chg']), 'R6 keine Ladung bei 0 W');
// 1 h: Wallbox 11000 W, Bezug 8000 W (davon Haus 0), Batterie entlaedt 2000 W, Rest PV 1000 W
feed($r, $st, $W0 + 65, $W0 + 65 + 3600, array_merge($base, ['wallbox' => 11000.0, 'import' => 8000.0, 'battery' => -2000.0]), 5, $evs);
check(!empty($st['wb']['chg']), 'R6 Ladung erkannt');
$s = StorrEnergyReport::sums($st, 's', $W0 + 3665);
check(near($s['kwh'], 11.0, 0.02) && near($s['grid'], 8.0, 0.02) && near($s['batt'], 2.0, 0.01) && near($s['pv'], 1.0, 0.01),
    'R6 Aufteilung 11 kWh = Netz 8 + Batterie 2 + PV 1 (' . json_encode($s) . ')');
check(near($s['cost'], 8.0 * 0.30 + 3.0 * 0.08, 0.01), 'R6 Kosten 8 x 30 ct + 3 x 8 ct = 2,64 EUR (' . $s['cost'] . ')');
// Pause kuerzer als 300 s: Ladung laeuft weiter
feed($r, $st, $W0 + 3670, $W0 + 3900, $base, 5, $evs);
feed($r, $st, $W0 + 3905, $W0 + 4000, array_merge($base, ['wallbox' => 3000.0, 'import' => 3000.0]), 5, $evs);
check(!empty($st['wb']['chg']) && !isset($st['hist']), 'R6 Pause 230 s: dieselbe Ladung');
// Ende: 300 s unter 1000 W (Rest 500 W Nachladen wird noch mitgezaehlt)
feed($r, $st, $W0 + 4005, $W0 + 4310, array_merge($base, ['wallbox' => 500.0, 'import' => 500.0]), 5, $evs);
check(empty($st['wb']['chg']) && count($st['hist']) === 1, 'R6 300 s unter Schwelle: Ladung beendet und gespeichert');
$h = $st['hist'][0];
check($h['start'] === $W0 + 65 && $h['end'] === $W0 + 4000, 'R6 Start/Ende = erste/letzte Leistung ueber Schwelle');
check(near($h['kwh'], 11.0 + 3000 * 95 / 3600000 + 500 * 305 / 3600000, 0.03), 'R6 Energie der Ladung inkl. Pause und Auslauf (' . $h['kwh'] . ')');
check(count(array_filter($evs, function ($e) { return $e[0] === 'Wallbox'; })) === 2, 'R6 Ereignisse Start und Ende');
$m = StorrEnergyReport::sums($st, 'm', $W0 + 5000);
$y = StorrEnergyReport::sums($st, 'y', $W0 + 5000);
$tt = StorrEnergyReport::sums($st, 't', $W0 + 5000);
check(near($m['kwh'], $h['kwh'], 0.002) && near($y['kwh'], $h['kwh'], 0.002) && near($tt['kwh'], $h['kwh'], 0.002), 'R6 Monat = Jahr = Gesamt = Ladung');
check(StorrEnergyReport::sums($st, 's', $W0 + 5000)['kwh'] === 0.0, 'R6 laufende Ladung nach Ende 0');

// ---------- R7: Hausverbrauch geht nicht aufs Auto, wenn Bezug < Wallbox ----------
$st = [];
feed($r, $st, $W0, $W0 + 3600, array_merge($base, ['wallbox' => 4000.0, 'import' => 1000.0, 'battery' => 500.0]));   // Batterie laedt
$s = StorrEnergyReport::sums($st, 's', $W0 + 3600);
check(near($s['grid'], 1.0, 0.01) && near($s['batt'], 0.0) && near($s['pv'], 3.0, 0.01), 'R7 Batterie laedt: Netz 1 kWh, PV 3 kWh');
$st = [];
feed($r, $st, $W0, $W0 + 3600, array_merge($base, ['wallbox' => 4000.0, 'import' => null, 'battery' => null]));
$s = StorrEnergyReport::sums($st, 's', $W0 + 3600);
check(near($s['grid'], 4.0, 0.01), 'R7 ohne Netzdaten: alles Netz (konservativ)');

// ---------- R8: Monats- und Jahreswechsel der Summen ----------
$st = [];
$Y = mktime(23, 0, 0, 12, 31, 2026);
feed($r, $st, $Y, $Y + 3600, array_merge($base, ['wallbox' => 3600.0, 'import' => 3600.0]));   // bis 01.01.2027 00:00
feed($r, $st, $Y + 3605, $Y + 7200, array_merge($base, ['wallbox' => 3600.0, 'import' => 3600.0]));
$t2 = $Y + 7200;
check(near(StorrEnergyReport::sums($st, 'm', $t2)['kwh'], 3.6, 0.02) && near(StorrEnergyReport::sums($st, 'y', $t2)['kwh'], 3.6, 0.02),
    'R8 Januar: Monat und Jahr nur die neue Stunde (' . StorrEnergyReport::sums($st, 'm', $t2)['kwh'] . ')');
check(near(StorrEnergyReport::sums($st, 't', $t2)['kwh'], 7.2, 0.02) && near(StorrEnergyReport::sums($st, 's', $t2)['kwh'], 7.2, 0.02),
    'R8 Gesamt und laufende Ladung ueber den Jahreswechsel');
check(StorrEnergyReport::sums($st, 'm', mktime(0, 0, 0, 2, 1, 2027))['kwh'] === 0.0, 'R8 Monatssumme gehoert nicht zum Februar');

// ---------- R9: Liste begrenzt, HTML ----------
$r2 = new StorrEnergyReport(['historyCount' => 3, 'stopDelaySec' => 0]);
$st = [];
for ($i = 0; $i < 5; $i++) {
    $t = $W0 + $i * 1000;
    feed($r2, $st, $t, $t + 100, array_merge($base, ['wallbox' => 2000.0 + $i, 'import' => 2000.0]));
    feed($r2, $st, $t + 105, $t + 110, $base);
}
check(count($st['hist']) === 3 && $st['hist'][0]['start'] === $W0 + 4000, 'R9 nur die letzten 3 Ladungen, neueste zuerst');
$html = StorrEnergyReport::historyHtml($st);
check(substr_count($html, '<tr>') === 4 && strpos($html, '07.12.2026') !== false, 'R9 HTML-Tabelle mit Kopf und 3 Zeilen');
check(strpos(StorrEnergyReport::historyHtml([]), 'noch keine Ladung') !== false, 'R9 leere Liste');

echo "\n$count Pruefungen, $fail fehlgeschlagen\n";
exit($fail === 0 ? 0 : 1);
