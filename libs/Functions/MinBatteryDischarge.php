<?php

declare(strict_types=1);

/**
 * Min Battery Discharge (Erzwungene Einspeisung): Batterie entlädt mit mindestens X W (InWRte negativ).
 * X ist die Batterieleistung am GEN24, der Hausverbrauch ist inkludiert (Einspeisung = X - Hausverbrauch).
 * AUTO: Stufen (Watt, Untergrenze), es gilt die Stufe mit der höchsten erfüllten Untergrenze (SOC > Untergrenze).
 * MANUELL: Manual_W solange SOC > Manual_FloorSOC.
 * AUTO-ONCE / MANUELL-ONCE: wie AUTO / MANUELL, aber nur einmal: Ist die (niedrigste) Untergrenze erreicht,
 * meldet die Funktion onceDone, das Modul stellt den Mode auf OFF.
 */
class StorcMinBatteryDischarge extends StorcFunctionBase
{
    public function id(): string
    {
        return 'MinDis';
    }

    public function title(): string
    {
        return 'Min Battery Discharge';
    }

    protected function defaultStepSoc(int $i): int
    {
        return [1 => 60, 2 => 45, 3 => 30, 4 => 20, 5 => 10][$i];
    }

    protected function stepSocLabel(): string
    {
        return 'über SOC';
    }

    protected function extraManual(): array
    {
        return [[$this->id() . '_Manual_FloorSOC', $this->title() . ' Manual Floor SOC', 'int', 30]];
    }

    public function evaluate(StorcSnapshot $s, array $settings, array &$state, float $hyst): ?StorcRequest
    {
        $mode = $this->mode($settings);
        $reserve = (float)($settings['Reserve_SOC'] ?? 0);   // F14: Untergrenze mindestens Reserve
        if ($mode < self::MODE_AUTO || $mode > self::MODE_MANUAL_ONCE) {
            $state = [];
            return null;
        }
        self::resetOnModeChange($state, $mode);
        // ONCE: einmal bis zur Untergrenze entladen, danach stellt das Modul den Mode auf OFF
        $once = $mode === self::MODE_AUTO_ONCE || $mode === self::MODE_MANUAL_ONCE;
        $tag = $once ? ' (einmal)' : '';
        if ($mode === self::MODE_MANUAL || $mode === self::MODE_MANUAL_ONCE) {
            $w = (float)$this->get($settings, 'Manual_W', -1);
            if ($w <= 0) {
                unset($state['m']);
                return null;
            }
            $f = max($reserve, (float)$this->get($settings, 'Manual_FloorSOC', 30));
            $prev = $state['m'] ?? null;
            $avail = self::latch($prev, $s->soc > $f + $hyst, $s->soc <= $f, $s->soc > $f);
            $state['m'] = $avail;
            if (!$avail) {
                if ($once) {
                    $state['onceDone'] = 'MinDis MANUELL-ONCE: Untergrenze ' . self::fmt($f) . ' % erreicht';
                }
                return null;
            }
            return new StorcRequest(StorcRequest::MIN_DISCHARGE, $w, $this->id(), 'MinDis manuell ' . self::fmt($w) . ' W ueber ' . self::fmt($f) . ' %' . $tag);
        }
        $best = null;
        $active = 0;
        $lowest = null;
        for ($i = 1; $i <= $this->steps; $i++) {
            $w = (float)$this->get($settings, 'Stufe' . $i . '_W', -1);
            if ($w <= 0) {
                unset($state['a'][$i]);
                continue;
            }
            $f = max($reserve, (float)$this->get($settings, 'Stufe' . $i . '_SOC', 100));
            $active++;
            $lowest = $lowest === null ? $f : min($lowest, $f);
            $prev = $state['a'][$i] ?? null;
            $avail = self::latch($prev, $s->soc > $f + $hyst, $s->soc <= $f, $s->soc > $f);
            $state['a'][$i] = $avail;
            if ($avail && ($best === null || $f > $best[0] || ($f == $best[0] && $w > $best[1]))) {
                $best = [$f, $w, $i];
            }
        }
        if ($best === null) {
            if ($once && $active > 0) {
                $state['onceDone'] = 'MinDis AUTO-ONCE: alle Stufen erreicht (bis ' . self::fmt((float)$lowest) . ' %)';
            }
            return null;
        }
        return new StorcRequest(StorcRequest::MIN_DISCHARGE, $best[1], $this->id(), 'MinDis Stufe ' . $best[2] . ' ' . self::fmt($best[1]) . ' W ueber ' . self::fmt($best[0]) . ' %' . $tag);
    }
}
