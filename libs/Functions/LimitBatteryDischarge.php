<?php

declare(strict_types=1);

/** Limit Battery Discharge: Entladeleistung höchstens X W (OutWRte >= 0). AUTO: bei SOC <= Schwelle, kleinstes Limit gewinnt. */
class StorcLimitBatteryDischarge extends StorcFunctionBase
{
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
            return new StorcRequest(StorcRequest::CAP_DISCHARGE, $w, $this->id(), 'LimDis manuell ' . self::fmt($w) . ' W');
        }
        $best = null;
        $why = '';
        for ($i = 1; $i <= $this->steps; $i++) {
            $w = (float)$this->get($settings, 'Stufe' . $i . '_W', -1);
            if ($w < 0) {
                unset($state['a'][$i]);
                continue;
            }
            $t = (float)$this->get($settings, 'Stufe' . $i . '_SOC', 0);
            $prev = $state['a'][$i] ?? null;
            $act = self::latch($prev, $s->soc <= $t, $s->soc > $t + $hyst, $s->soc <= $t);
            $state['a'][$i] = $act;
            if ($act && ($best === null || $w < $best)) {
                $best = $w;
                $why = 'LimDis Stufe ' . $i . ' (bis ' . self::fmt($t) . ' %) max ' . self::fmt($w) . ' W';
            }
        }
        return $best === null ? null : new StorcRequest(StorcRequest::CAP_DISCHARGE, $best, $this->id(), $why);
    }
}
