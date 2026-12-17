<?php

declare(strict_types=1);

/** Limit Battery Discharge: Entladeleistung höchstens X W (OutWRte >= 0). AUTO: SOC-Bereiche abwärts, die Stufe mit der niedrigsten erreichten Schwelle (SOC < Schwelle) gilt. */
class StorcLimitBatteryDischarge extends StorcFunctionBase
{
    protected function stepSocLabel(): string
    {
        return 'unter SOC';
    }

    protected function hystLabel(): string
    {
        return 'Stufen Hyst';   // gilt auch fuer WbDis (erbt)
    }

    protected function stepWLabel(): string
    {
        return 'max W';
    }

    public function id(): string
    {
        return 'LimDis';
    }

    public function title(): string
    {
        return 'Limit Battery Discharge';
    }

    protected function defaultStepSoc(int $i): int
    {
        return [1 => 50, 2 => 40, 3 => 30, 4 => 20, 5 => 10][$i];
    }

    public function evaluate(StorcSnapshot $s, array $settings, array &$state, float $hyst): ?StorcRequest
    {
        $mode = $this->mode($settings);
        if ($mode === self::MODE_OFF) {
            $state = [];
            return null;
        }
        if ($mode === self::MODE_MANUAL) {
            $w = (float)$this->get($settings, 'Manual_W', -1);
            if ($w < 0) {
                return null;
            }
            return new StorcRequest(StorcRequest::CAP_DISCHARGE, $w, $this->id(), $this->id() . ' manuell ' . self::fmt($w) . ' W');
        }
        // SOC-Bereiche abwaerts: es gilt die erreichte Stufe mit der niedrigsten Schwelle (unter SOC, SOC < Schwelle), F3 geaendert 05.12.2026
        $best = null;   // [Schwelle, Watt, Stufe]
        for ($i = 1; $i <= $this->steps; $i++) {
            $w = (float)$this->get($settings, 'Stufe' . $i . '_W', -1);
            if ($w < 0) {
                unset($state['a'][$i]);
                continue;
            }
            $t = (float)$this->get($settings, 'Stufe' . $i . '_SOC', 0);
            $prev = $state['a'][$i] ?? null;
            $act = self::latch($prev, $s->soc < $t, $s->soc > $t + $hyst, $s->soc < $t);
            $state['a'][$i] = $act;
            if ($act && ($best === null || $t < $best[0] || ($t == $best[0] && $w < $best[1]))) {
                $best = [$t, $w, $i];
            }
        }
        if ($best === null) {
            return null;
        }
        return new StorcRequest(StorcRequest::CAP_DISCHARGE, $best[1], $this->id(), $this->id() . ' Stufe ' . $best[2] . ' (unter ' . self::fmt($best[0]) . ' %) max ' . self::fmt($best[1]) . ' W');
    }
}
