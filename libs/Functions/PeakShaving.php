<?php

declare(strict_types=1);

/**
 * Spitzenkappung (Peak Shaving, ID Peak). Leistungspreis = hoechste Viertelstunde (Bezug) im Monat (SNE-G-V).
 *
 * Steuerbar ist nur die Batterie: Bedarf = Bezug - Einspeisung - Batterie(+ = Laden) = Haus abzueglich PV.
 * Damit das Netz hoechstens "erlaubt" liefert, muss die Batterie (Bedarf - erlaubt) entladen duerfen.
 *
 * Modes:
 *  0 OFF
 *  1 AUTO      Viertelstunden-Budget: erlaubt = (Budget - bisheriger Bezug) / Restzeit.
 *              Budget = (Ziel - Marge) x 15 min, Ziel mind. 2 kW. Dynamisches Ziel (Peak_DynTarget):
 *              hoechstens das Budget des bisherigen Monatsmaximums (minus Marge) wird ausgeschoepft.
 *  2 MANUELL   feste Momentangrenze: erlaubt = Peak_TargetW - Marge (0 ... 17 000 W).
 *
 * Wirkung (beide Modes):
 *  - Spitzen-Reserve: unter Peak_ReserveSOC wird die Entladung auf Peak_ReserveW begrenzt (Netz deckt bis "erlaubt").
 *  - Kappen: Ueberschuss ueber "erlaubt" darf die Batterie liefern, auch gegen LimDis/WbDis/Reserve (STAGE_OVERRIDE).
 *    Erhoehung sofort (ab 200 W, kleinere faengt die Marge ab), Absenkung ab 300 W Unterschied erst nach 30 s.
 *  - Netzladung (MinChg) hoechstens bis "erlaubt" (CAP_GRID_CHARGE). Senkung sofort, Erhoehung verzoegert.
 *  - Peak_WallboxMode 0: die Wallbox-Leistung erhoeht "erlaubt" (Autoladung kommt aus dem Netz, nur das Haus wird gekappt).
 *    1: die Batterie deckt auch die Wallbox-Spitze.
 * Ohne frische Netzdaten wirkt nur die Spitzen-Reserve. Notstrom-Reserve (MinRsvPct, GEN24) bleibt immer darunter.
 */
class StorcPeakShaving extends StorcFunctionBase
{
    public const STEP_W = 100.0;
    public const DEADBAND_W = 300.0;
    public const RAISE_MIN_W = 200.0;     // kleinere Erhoehungen faengt die Marge ab (weniger Writes)
    public const HOLD_SEC = 30;
    public const MIN_TARGET_W = 2000.0;   // Mindestbemessung NE 7
    public const MAX_GAP_SEC = 30;
    public const MIN_COVERAGE = 0.5;

    public function id(): string
    {
        return 'Peak';
    }

    public function title(): string
    {
        return 'Peak Shaving';
    }

    public function schema(): array
    {
        $t = $this->title();
        return [
            ['Peak_Mode', $t . ' Mode', 'int', 0],
            ['Peak_TargetW', $t . ' Target W', 'float', 5000.0],
            ['Peak_MarginW', $t . ' Margin W', 'float', 300.0],
            ['Peak_DynTarget', $t . ' Dynamic Target', 'int', 1],
            ['Peak_WallboxMode', $t . ' Wallbox Mode', 'int', 0],
            ['Peak_ReserveSOC', $t . ' Reserve SOC', 'int', 0],
            ['Peak_ReserveW', $t . ' Reserve W', 'float', 0.0],
            ['Peak_Hyst', $t . ' Reserve Hyst', 'float', -1.0, [$t . ' Reserve SOC Hyst']],
        ];
    }

    public function evaluate(StorcSnapshot $s, array $settings, array &$state, float $hyst): ?StorcRequest
    {
        return $this->evaluateAll($s, $settings, $state, $hyst)[0] ?? null;
    }

    public function evaluateAll(StorcSnapshot $s, array $settings, array &$state, float $hyst): array
    {
        $fresh = $s->gridFresh();
        $this->integrate($s, $state, $fresh);   // Viertelstunde und Monatsmaximum laufen immer mit
        $mode = $this->mode($settings);
        $state['info'] = ['allowed' => null, 'need' => null, 'ov' => 0.0, 'gc' => null, 'hold' => false];
        if ($mode !== self::MODE_AUTO && $mode !== self::MODE_MANUAL) {
            unset($state['ov'], $state['ovTs'], $state['gc'], $state['gcTs'], $state['h']);
            return [];
        }
        $out = [];
        $margin = max(0.0, (float)$this->get($settings, 'MarginW', 300.0));
        $wbMode = (int)$this->get($settings, 'WallboxMode', 0);
        $wb = ($wbMode === 0 && $s->wallboxW !== null) ? max(0.0, $s->wallboxW) : 0.0;

        // Spitzen-Reserve (SOC-Schwelle mit Hysterese)
        $resSoc = (float)$this->get($settings, 'ReserveSOC', 0);
        $hold = $resSoc > 0 && self::latch($state['h'] ?? null, $s->soc < $resSoc, $s->soc > $resSoc + $hyst, $s->soc < $resSoc);
        $state['h'] = $hold;
        $state['info']['hold'] = $hold;
        if ($hold) {
            $resW = max(0.0, (float)$this->get($settings, 'ReserveW', 0.0));
            $out[] = new StorcRequest(StorcRequest::CAP_DISCHARGE, $resW, $this->id(),
                'Peak Reserve unter ' . self::fmt($resSoc) . ' %, Entladung max ' . self::fmt($resW) . ' W');
        }
        if (!$fresh) {
            unset($state['ov'], $state['ovTs'], $state['gc'], $state['gcTs']);
            return $out;
        }

        // erlaubter Netzbezug jetzt
        $now = $s->now();
        if ($mode === self::MODE_MANUAL) {
            $target = max(0.0, (float)$this->get($settings, 'TargetW', 5000.0));
            $allowed = max(0.0, $target - $margin) + $wb;
            $label = 'Peak manuell Ziel ' . self::fmt($target) . ' W';
        } else {
            $target = max(self::MIN_TARGET_W, (float)$this->get($settings, 'TargetW', 5000.0));
            $q = $state['q'];
            $el = max(0, $now - $q['start']);
            $rest = max(5, $q['start'] + 900 - $now);
            $imp = max(0.0, $s->gridImportW);
            $missing = max(0.0, $el - $q['cov']);                    // Zeit ohne Daten: mit aktuellem Wert geschaetzt
            $e = $q['e'] + $missing * $imp;
            $eWb = $wbMode === 0 ? $q['wb'] + $missing * $wb : 0.0;
            $allowed = (($target - $margin) * 900 + $eWb - $e) / $rest + $wb;
            $label = 'Peak auto Ziel ' . self::fmt($target) . ' W';
            $max = ($state['mKey'] ?? null) === date('Y-m', $q['start']) ? ($state['max']['w'] ?? null) : null;   // nur Maximum dieses Monats
            if ((int)$this->get($settings, 'DynTarget', 1) === 1 && $max !== null && $max - $margin > $target) {
                $allowed = max($allowed, (($max - $margin) * 900 - $e) / $rest);
                $label = 'Peak auto Ziel ' . self::fmt($target) . ' W, Monatsmax ' . self::fmt(round($max)) . ' W';
            }
            $allowed = max(0.0, $allowed);
        }
        $need = $s->gridImportW - $s->gridExportW - $s->batteryW;
        $state['info']['allowed'] = $allowed;
        $state['info']['need'] = $need;

        // Kappen: Batterie liefert den Ueberschuss (Erhoehung sofort, Absenkung verzoegert)
        $calc = max(0.0, ceil(($need - $allowed) / self::STEP_W) * self::STEP_W);
        $cur = $state['ov'] ?? 0.0;
        if (($calc > $cur && ($cur == 0.0 || $calc - $cur >= self::RAISE_MIN_W))
            ||(($cur - $calc >= self::DEADBAND_W || $calc == 0.0) && $now - (int)($state['ovTs'] ?? 0) >= self::HOLD_SEC)) {
            if ($calc != $cur) {
                $state['ovTs'] = $now;
            }
            $cur = $calc;
        }
        $state['ov'] = $cur;
        $state['info']['ov'] = $cur;
        if ($cur > 0) {
            $out[] = StorcRequest::overrideDischarge($cur, $this->id(), $label . ': Batterie mind. ' . self::fmt($cur)
                . ' W (Bedarf ' . self::fmt(round($need)) . ' W, erlaubt ' . self::fmt(round($allowed)) . ' W)');
        }

        // Netzladung begrenzen (Senkung sofort, Erhoehung verzoegert)
        $gcCalc = max(0.0, floor(($allowed - $need) / self::STEP_W) * self::STEP_W);
        $gc = $state['gc'] ?? null;
        if ($gc === null || $gcCalc < $gc
            || ($gcCalc - $gc >= self::DEADBAND_W && $now - (int)($state['gcTs'] ?? 0) >= self::HOLD_SEC)) {
            $gc = $gcCalc;
            $state['gcTs'] = $now;
        }
        $state['gc'] = $gc;
        $state['info']['gc'] = $gc;
        $out[] = new StorcRequest(StorcRequest::CAP_GRID_CHARGE, $gc, $this->id(), $label . ': Netzladung max ' . self::fmt($gc) . ' W');
        return $out;
    }

    /** Viertelstunde (Bezug und Wallbox) integrieren, Monatsmaximum fortschreiben. */
    private function integrate(StorcSnapshot $s, array &$state, bool $fresh): void
    {
        $now = $s->now();
        $last = $state['last'] ?? null;
        $state['last'] = $now;
        if (!isset($state['q'])) {
            $state['q'] = self::newQ($now);
        }
        $dt = ($last === null || $now <= $last) ? 0 : min($now - $last, self::MAX_GAP_SEC);
        $imp = $fresh ? max(0.0, $s->gridImportW) : null;
        $wb = $s->wallboxW !== null ? max(0.0, $s->wallboxW) : 0.0;
        $t = $now - $dt;
        if (intdiv($t, 900) * 900 !== $state['q']['start']) {
            $this->closeQ($state);
            $state['q'] = self::newQ($t);
        }
        while ($t < $now) {
            $qs = intdiv($t, 900) * 900;
            if ($qs !== $state['q']['start']) {
                $this->closeQ($state);
                $state['q'] = self::newQ($t);
            }
            $e = min($qs + 900, $now);
            if ($imp !== null) {
                $state['q']['e'] += $imp * ($e - $t);
                $state['q']['wb'] += $wb * ($e - $t);
                $state['q']['cov'] += $e - $t;
            }
            $t = $e;
        }
        if (intdiv($now, 900) * 900 !== $state['q']['start']) {
            $this->closeQ($state);
            $state['q'] = self::newQ($now);
        }
    }

    private static function newQ(int $t): array
    {
        return ['start' => intdiv($t, 900) * 900, 'e' => 0.0, 'wb' => 0.0, 'cov' => 0];
    }

    private function closeQ(array &$state): void
    {
        $q = $state['q'];
        $month = date('Y-m', $q['start']);
        if (($state['mKey'] ?? null) !== $month) {
            $state['mKey'] = $month;
            $state['max'] = null;
        }
        if ($q['cov'] >= self::MIN_COVERAGE * 900) {
            $avg = $q['e'] / $q['cov'];
            $state['lastQ'] = $avg;
            if (($state['max'] ?? null) === null || $avg > $state['max']['w']) {
                $state['max'] = ['w' => $avg, 'start' => $q['start']];
            }
        }
    }

    /** Laufendes Viertelstundenmittel (fuer Status), null ohne Daten. */
    public static function quarterAvg(array $state): ?float
    {
        $q = $state['q'] ?? null;
        return $q !== null && $q['cov'] > 0 ? $q['e'] / $q['cov'] : null;
    }
}
