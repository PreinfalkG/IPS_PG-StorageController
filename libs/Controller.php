<?php

declare(strict_types=1);

require_once __DIR__ . '/Registry.php';
require_once __DIR__ . '/Arbiter.php';
require_once __DIR__ . '/Actuator.php';

/**
 * Orchestriert einen Zyklus: Funktionen -> Arbiter -> Actuator-Plan.
 * Das Modul (Phase 2) ruft nur step() auf und führt die Schreibliste aus.
 */
class StorcController
{
    /** @var StorcFunctionBase[] */
    private $functions;
    /** @var StorcArbiter */
    private $arbiter;
    /** @var StorcActuator */
    private $actuator;

    public function __construct(array $functions)
    {
        $this->functions = $functions;
        $this->arbiter = new StorcArbiter();
        $this->actuator = new StorcActuator();
    }

    public static function defaultProps(): array
    {
        return [
            'ownIn' => false,
            'ownOut' => false,
            'maxChargeW' => 9500.0,
            'maxDischargeW' => 9500.0,
            'fallbackW' => 50.0,
            'hyst' => 1.0,
            'socMaxAgeSec' => 15.0,
            'reserveSOC' => null,
            'rvrtSec' => 900,
            'forceAll' => false,
            'maxExportW' => null,
            'exportMarginW' => 500.0,
            'gridMaxAgeSec' => 15.0,
        ];
    }

    /**
     * @param array $settings Settings-Variablen (ident => Wert)
     * @param array $state    Zustand des letzten Zyklus (Hysterese je Funktion)
     * @param array $regs     aktuelle Registerwerte (siehe StorcActuator::plan)
     * @return array state, target, writes, wouldWrite, final, status, log, warnings, requests (je Funktions-ID),
     *               modeOff (Mode-Variable => Grund: ONCE-Mode erledigt, Mode auf 0 setzen)
     */
    public function step(StorcSnapshot $s, array $settings, array $state, array $regs, array $props = []): array
    {
        $p = array_merge(self::defaultProps(), $props);
        $own = $p['ownIn'] || $p['ownOut'];
        $byFunc = [];   // erste Forderung je Funktion (null = keine), fuer Debug-Ausgaben
        $allByFunc = [];   // alle Forderungen je Funktion
        $modeOff = [];     // Mode-Variable => Grund (ONCE-Modes erledigt, Modul setzt den Mode auf 0)

        if (!$s->socValid((float)$p['socMaxAgeSec'])) {
            $target = StorcTarget::release('SOC ungueltig oder veraltet -> Freigabe');
            $status = 'Fehler';
        } else {
            $requests = [];
            foreach ($this->functions as $f) {
                $fs = $state[$f->id()] ?? [];
                $reqs = $f->evaluateAll($s, $settings, $fs, $f->hyst($settings, (float)$p['hyst']));
                if (isset($fs['onceDone'])) {
                    // AUTO-ONCE / MANUELL-ONCE erledigt: das Modul stellt den Mode auf OFF
                    $modeOff[$f->id() . '_Mode'] = (string)$fs['onceDone'];
                    unset($fs['onceDone']);
                }
                $state[$f->id()] = $fs;
                $byFunc[$f->id()] = $reqs[0] ?? null;
                $allByFunc[$f->id()] = $reqs;
                foreach ($reqs as $req) {
                    $requests[] = $req;
                }
            }
            $target = $this->arbiter->decide($requests, $s, $p);
            $status = $target->error !== null ? 'Fehler' : ($own ? 'OK' : 'Beobachten');
        }

        $alerts = [];
        if (isset($regs['chaGri']) && $regs['chaGri'] !== null && (int)$regs['chaGri'] === 0) {
            $alerts[] = $target->minChargeActive
                ? 'ChaGriSet = 0: Min Battery Charge kann nicht aus dem Netz laden'
                : 'ChaGriSet = 0: Laden aus Netz und anderen Quellen ist am GEN24 nicht erlaubt';
        }
        $plan = $this->actuator->plan($regs, $target, $p);
        $all = $this->actuator->plan($regs, $target, array_merge($p, ['ownIn' => true, 'ownOut' => true]));

        $log = sprintf(
            'SOC %s | In %s | Out %s | Mod %d | %s',
            $s->soc === null ? '?' : round($s->soc, 1),
            $target->inW === null ? 'frei' : round($target->inW) . ' W',
            $target->outW === null ? 'frei' : round($target->outW) . ' W',
            $target->mod,
            $target->reasons ? implode('; ', $target->reasons) : 'keine Forderung'
        );
        $warn = array_merge($target->warnings, $alerts);
        if ($warn) {
            $log .= ' | WARNUNG: ' . implode('; ', $warn);
        }
        return [
            'state' => $state,
            'target' => $target,
            'writes' => $plan['writes'],
            'wouldWrite' => $all['writes'],
            'final' => $plan['final'],
            'status' => $status,
            'log' => $log,
            'warnings' => array_merge($warn, $plan['warnings']),
            'requests' => $byFunc,
            'requestsAll' => $allByFunc,
            'modeOff' => $modeOff,
        ];
    }
}
