<?php

declare(strict_types=1);

/**
 * Min Battery Charge (Erzwungene Nachladung): Batterie lädt mit mindestens X W (OutWRte negativ).
 * AUTO: Stufen (Watt, Ziel-SOC), es gilt die erste Stufe (aufsteigend nach Ziel), deren Ziel noch nicht erreicht ist.
 * MANUELL: Manual_W bis Manual_TargetSOC.
 */
class StorcMinBatteryCharge extends StorcFunctionBase
{
    public function id(): string
    {
        return 'MinChg';
    }

    public function title(): string
    {
        return 'Min Battery Charge';
    }

    protected function stepSocLabel(): string
    {
        return 'unter SOC';
    }

    protected function defaultManualW(): float
    {
        return -1.0;
    }

    protected function defaultStepSoc(int $i): int
    {
        return [1 => 60, 2 => 80, 3 => 90, 4 => 95, 5 => 100][$i];
    }

    protected function extraManual(): array
    {
        return [[$this->id() . '_Manual_TargetSOC', $this->title() . ' Manual Target SOC', 'int', 100]];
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
            if ($w <= 0) {
                unset($state['m']);
                return null;
            }
            $t = (float)$this->get($settings, 'Manual_TargetSOC', 100);
            $prev = $state['m'] ?? null;
            $reached = self::latch($prev, $s->soc >= $t, $s->soc < $t - $hyst, $s->soc >= $t);
            $state['m'] = $reached;
            if ($reached) {
                return null;
            }
            return new StorcRequest(StorcRequest::MIN_CHARGE, $w, $this->id(), 'MinChg manuell ' . self::fmt($w) . ' W bis ' . self::fmt($t) . ' %');
        }
        $list = [];
        for ($i = 1; $i <= $this->steps; $i++) {
            $w = (float)$this->get($settings, 'Stufe' . $i . '_W', -1);
            if ($w <= 0) {
                unset($state['a'][$i]);
                continue;
            }
            $list[] = [(float)$this->get($settings, 'Stufe' . $i . '_SOC', 100), $w, $i];
        }
        usort($list, function ($a, $b) {
            return $a[0] <=> $b[0] ?: $a[2] <=> $b[2];
        });
        $result = null;
        foreach ($list as $e) {
            list($t, $w, $i) = $e;
            $prev = $state['a'][$i] ?? null;
            $reached = self::latch($prev, $s->soc >= $t, $s->soc < $t - $hyst, $s->soc >= $t);
            $state['a'][$i] = $reached;
            if (!$reached && $result === null) {
                $result = new StorcRequest(StorcRequest::MIN_CHARGE, $w, $this->id(), 'MinChg Stufe ' . $i . ' ' . self::fmt($w) . ' W bis ' . self::fmt($t) . ' %');
            }
        }
        return $result;
    }
}
