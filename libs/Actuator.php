<?php

declare(strict_types=1);

require_once __DIR__ . '/Target.php';

/**
 * Plant die Modbus-Schreibzugriffe (rein, ohne IPS). Der Schreiber im Modul führt die Liste nur aus.
 *
 * Logische Register: mod, in, out, chaGri, minRsv, rvrt.
 * Regeln:
 *  - Nur Seiten schreiben, die dem Controller gehören (ownIn = InWRte/Bit 0, ownOut = OutWRte/Bit 1).
 *  - Bit-Merge: Bits der Gegenseite bleiben wie gelesen.
 *  - Kommen Mod-Bits hinzu: erst Raten, dann Mod. Fallen Bits weg: erst Mod, dann Raten.
 *  - Bei Mod 3 eine Rate-Reihenfolge, die nie ein ungültiges Fenster (-In > Out) erzeugt.
 *  - Watchdog (rvrt) und Reserve (minRsv) werden vor der Aktivierung gesetzt.
 *  - ChaGriSet wird nie geschrieben (Entscheidung 22.11.2026), der Controller meldet nur eine Warnung bei Wert 0.
 */
class StorcActuator
{
    private const EPS = 0.005;

    /**
     * @param array $regs  aktuelle Registerwerte: mod, in, out, chaGri, minRsv (float|null), rvrt (int|null)
     * @param array $p     ownIn, ownOut, reserveSOC (float|null), rvrtSec, forceAll
     * @return array       ['writes' => [[name, value], ...], 'final' => [mod, in, out]|null, 'warnings' => [...]]
     */
    public function plan(array $regs, StorcTarget $t, array $p): array
    {
        $res = ['writes' => [], 'final' => null, 'warnings' => []];
        $ownIn = !empty($p['ownIn']);
        $ownOut = !empty($p['ownOut']);
        if (!$ownIn && !$ownOut) {
            return $res;
        }
        $ownedBits = ($ownIn ? 1 : 0) | ($ownOut ? 2 : 0);
        $mod0 = ((int)$regs['mod']) & 3;
        $in0 = (float)$regs['in'];
        $out0 = (float)$regs['out'];
        $mod1 = ($mod0 & ~$ownedBits) | ($t->mod & $ownedBits);
        $in1 = $ownIn ? $t->rateIn() : $in0;
        $out1 = $ownOut ? $t->rateOut() : $out0;

        if ($mod1 === 3 && (-$in1) > $out1 + self::EPS) {
            $res['warnings'][] = 'Zielzustand mit Gegenseite ungueltig, nichts geschrieben';
            return $res;
        }
        if ($mod1 === 3 && abs($in1) <= self::EPS && abs($out1) <= self::EPS) {
            $res['warnings'][] = 'Zielzustand mit Gegenseite sperrt beide Richtungen, nichts geschrieben';
            return $res;
        }
        $res['final'] = [$mod1, $in1, $out1];
        $force = !empty($p['forceAll']);

        $pre = [];
        if ($mod1 !== 0) {
            $rvrt = (int)($p['rvrtSec'] ?? 0);
            if ($rvrt > 0 && ((int)($regs['rvrt'] ?? -1)) !== $rvrt) {
                $pre[] = ['rvrt', $rvrt];
            }
            $reserve = $p['reserveSOC'] ?? null;
            if ($reserve !== null && ($regs['minRsv'] === null || abs((float)$regs['minRsv'] - (float)$reserve) > self::EPS)) {
                $pre[] = ['minRsv', round((float)$reserve, 2)];
            }
        }
        $added = $mod1 & ~$mod0;
        $modChanged = $mod1 !== $mod0 || ($force && $ownedBits !== 0);
        $inChanged = $ownIn && (abs($in1 - $in0) > self::EPS || $force);
        $outChanged = $ownOut && (abs($out1 - $out0) > self::EPS || $force);

        $inFirst = ((-$in1) <= $out0 + self::EPS);
        $rates = [];
        if ($inFirst) {
            if ($inChanged) {
                $rates[] = ['in', round($in1, 2)];
            }
            if ($outChanged) {
                $rates[] = ['out', round($out1, 2)];
            }
        } else {
            if ($outChanged) {
                $rates[] = ['out', round($out1, 2)];
            }
            if ($inChanged) {
                $rates[] = ['in', round($in1, 2)];
            }
        }
        $modW = $modChanged ? [['mod', $mod1]] : [];

        $control = $added !== 0 ? array_merge($rates, $modW) : array_merge($modW, $rates);
        $res['writes'] = array_merge($pre, $control);
        return $res;
    }
}
