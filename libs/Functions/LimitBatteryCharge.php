<?php

declare(strict_types=1);

/** Limit Battery Charge: Ladeleistung höchstens X W (InWRte >= 0). AUTO: SOC-Bereiche aufwärts, die Stufe mit der höchsten erreichten Schwelle (SOC >= Schwelle) gilt. */
class StorcLimitBatteryCharge extends StorcFunctionBase
{
    protected function stepSocLabel(): string
    {
        return 'ab SOC';
    }

    protected function hystLabel(): string
    {
        return 'Stufen Hyst';
    }

    protected function stepWLabel(): string
    {
        return 'max W';
    }

    public function id(): string
    {
        return 'LimChg';
    }

    public function title(): string
    {
        return 'Limit Battery Charge';
    }

    protected function defaultStepSoc(int $i): int
    {
        return [1 => 80, 2 => 90, 3 => 95, 4 => 98, 5 => 100][$i];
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
            return new StorcRequest(StorcRequest::CAP_CHARGE, $w, $this->id(), 'LimChg manuell ' . self::fmt($w) . ' W');
        }
        // SOC-Bereiche aufwaerts: es gilt die erreichte Stufe mit der hoechsten Schwelle (ab SOC), F3 geaendert 05.12.2026
        $best = null;   // [Schwelle, Watt, Stufe]
        for ($i = 1; $i <= $this->steps; $i++) {
            $w = (float)$this->get($settings, 'Stufe' . $i . '_W', -1);
            if ($w < 0) {
                unset($state['a'][$i]);
                continue;
            }
            $t = (float)$this->get($settings, 'Stufe' . $i . '_SOC', 100);
            $prev = $state['a'][$i] ?? null;
            $act = self::latch($prev, $s->soc >= $t, $s->soc < $t - $hyst, $s->soc >= $t);
            $state['a'][$i] = $act;
            if ($act && ($best === null || $t > $best[0] || ($t == $best[0] && $w < $best[1]))) {
                $best = [$t, $w, $i];
            }
        }
        if ($best === null) {
            return null;
        }
        return new StorcRequest(StorcRequest::CAP_CHARGE, $best[1], $this->id(), 'LimChg Stufe ' . $best[2] . ' (ab ' . self::fmt($best[0]) . ' %) max ' . self::fmt($best[1]) . ' W');
    }
}
