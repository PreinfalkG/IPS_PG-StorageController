<?php

declare(strict_types=1);

require_once __DIR__ . '/LimitBatteryDischarge.php';

/**
 * Wallbox Discharge Limit (WbDis): begrenzt die Batterie-Entladung, solange das Auto laedt,
 * damit die Ladeleistung fuer das Auto aus dem Netz kommt und nicht aus der Batterie.
 *
 * Ladeerkennung: Start bei Wallbox-Leistung >= StartW, Ende wenn sie StopDelaySec lang darunter lag
 * (fehlende oder veraltete Wallbox-Leistung zaehlt als "darunter").
 *
 * Modes (nur waehrend einer Ladung wirksam):
 *  0 OFF
 *  1 AUTO       SOC-Stufen wie Limit Battery Discharge ("Stufe n unter SOC", "max W")
 *  2 MANUELL    fester Wert Manual_W
 *  3 DYNAMISCH  Limit = Hausverbrauch ohne Wallbox, abzueglich PV:
 *               Netzbezug - Einspeisung - Batterieleistung(+ = Laden) - Wallbox, mind. 0, auf 100 W aufgerundet.
 *               Erhoehung ab 300 W Unterschied sofort, Absenkung ab 300 W erst nach 30 s.
 *               Ohne frische Netz-/Batteriedaten gilt Manual_W (falls >= 0).
 */
class StorcWallboxDischargeLimit extends StorcLimitBatteryDischarge
{
    public const MODE_DYNAMIC = 3;
    public const DYN_STEP_W = 100.0;
    public const DYN_DEADBAND_W = 300.0;
    public const DYN_HOLD_DOWN_SEC = 30;

    public function id(): string
    {
        return 'WbDis';
    }

    public function title(): string
    {
        return 'Wallbox Discharge Limit';
    }

    protected function defaultManualW(): float
    {
        return 400.0;
    }

    protected function defaultStepW(int $i): float
    {
        return [1 => 1500.0, 2 => 100.0][$i] ?? -1.0;
    }

    protected function defaultStepSoc(int $i): int
    {
        return [1 => 95, 2 => 85, 3 => 50, 4 => 30, 5 => 20][$i];
    }

    protected function extraManual(): array
    {
        return [
            ['WbDis_StartW', $this->title() . ' Start W', 'float', 1000.0],
            ['WbDis_StopDelaySec', $this->title() . ' Stop Delay s', 'int', 300],
        ];
    }

    public function evaluate(StorcSnapshot $s, array $settings, array &$state, float $hyst): ?StorcRequest
    {
        $charging = $this->detectCharging($s, $settings, $state);
        $mode = $this->mode($settings);
        if ($mode === self::MODE_OFF || !$charging) {
            unset($state['a'], $state['dyn'], $state['dynTs']);
            return null;
        }
        if ($mode === self::MODE_DYNAMIC) {
            unset($state['a']);
            return $this->dynamic($s, $settings, $state);
        }
        unset($state['dyn'], $state['dynTs']);
        $req = parent::evaluate($s, $settings, $state, $hyst);
        if ($req !== null) {
            $req->reason .= ' (Auto laedt)';
        }
        return $req;
    }

    /** Ladeerkennung mit Ende-Verzoegerung. Zustand: chg (bool), below (Zeit seit unter Schwelle oder null). */
    private function detectCharging(StorcSnapshot $s, array $settings, array &$state): bool
    {
        $startW = (float)$this->get($settings, 'StartW', 1000.0);
        $delay = max(0, (int)$this->get($settings, 'StopDelaySec', 300));
        $now = $s->now();
        $above = $s->wallboxW !== null && $s->wallboxW >= $startW;
        $chg = !empty($state['chg']);
        if ($above) {
            $chg = true;
            $state['below'] = null;
        } elseif ($chg) {
            $since = $state['below'] ?? null;
            if ($since === null) {
                $since = $now;
                $state['below'] = $now;
            }
            if ($now - (int)$since >= $delay) {
                $chg = false;
                $state['below'] = null;
            }
        }
        $state['chg'] = $chg;
        return $chg;
    }

    private function dynamic(StorcSnapshot $s, array $settings, array &$state): ?StorcRequest
    {
        if (!$s->gridFresh() || $s->wallboxW === null) {
            unset($state['dyn'], $state['dynTs']);
            $w = (float)$this->get($settings, 'Manual_W', -1);
            if ($w < 0) {
                return null;
            }
            return new StorcRequest(StorcRequest::CAP_DISCHARGE, $w, $this->id(),
                'WbDis dynamisch ohne frische Netzdaten, Ersatzwert ' . self::fmt($w) . ' W (Auto laedt)');
        }
        $need = $s->gridImportW - $s->gridExportW - $s->batteryW - $s->wallboxW;
        $calc = max(0.0, ceil($need / self::DYN_STEP_W) * self::DYN_STEP_W);
        $now = $s->now();
        $cur = $state['dyn'] ?? null;
        if ($cur === null
            || $calc - $cur >= self::DYN_DEADBAND_W
            || ($cur - $calc >= self::DYN_DEADBAND_W && $now - (int)($state['dynTs'] ?? 0) >= self::DYN_HOLD_DOWN_SEC)) {
            $cur = $calc;
            $state['dyn'] = $cur;
            $state['dynTs'] = $now;
        }
        return new StorcRequest(StorcRequest::CAP_DISCHARGE, (float)$cur, $this->id(),
            'WbDis dynamisch max ' . self::fmt((float)$cur) . ' W (Haus ohne Wallbox ' . self::fmt(round($need)) . ' W, Auto laedt)');
    }
}
