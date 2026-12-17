<?php

declare(strict_types=1);

/**
 * Basis aller Funktionsbausteine. Eine neue Funktion = neue Klasse + Eintrag in StorcRegistry.
 * Der Kern (Arbiter, Actuator, Modul) kennt keine Funktion im Detail:
 *  - schema()   beschreibt die Settings-Variablen (das Modul legt sie daraus an)
 *  - evaluate() liefert eine Forderung oder null
 *
 * Settings-Konvention: Limits -1 = aus, 0 = sperren, > 0 = Watt. Mindestwerte: <= 0 = aus.
 * MODE: 0 OFF, 1 AUTO (SOC-Stufen), 2 MANUELL; Min Charge/Discharge zusaetzlich 3 AUTO-ONCE, 4 MANUELL-ONCE.
 * SOC-Hysterese je Funktion: Settings-Variable <ID>_Hyst (%), -1 = globale SocHyst aus dem Formular.
 */
abstract class StorcFunctionBase
{
    public const MODE_OFF = 0;
    public const MODE_AUTO = 1;
    public const MODE_MANUAL = 2;
    public const MODE_AUTO_ONCE = 3;
    public const MODE_MANUAL_ONCE = 4;

    /** @var int */
    protected $steps;

    public function __construct(int $steps = 3)
    {
        $this->steps = max(1, min(5, $steps));
    }

    abstract public function id(): string;

    abstract public function title(): string;

    /** @param array $state Hysterese-Zustand dieser Funktion (wird fortgeschrieben) */
    abstract public function evaluate(StorcSnapshot $s, array $settings, array &$state, float $hyst): ?StorcRequest;

    /**
     * Alle Forderungen dieses Zyklus. Standard: die eine Forderung aus evaluate().
     * Funktionen mit mehreren Forderungen (Spitzenkappung) ueberschreiben diese Methode.
     * @return StorcRequest[]
     */
    public function evaluateAll(StorcSnapshot $s, array $settings, array &$state, float $hyst): array
    {
        $r = $this->evaluate($s, $settings, $state, $hyst);
        return $r === null ? [] : [$r];
    }

    /**
     * Variablen-Definitionen: [ident, name, type(int|float), default, fruehere Namen (optional, Liste)].
     * Die frueheren Namen erlauben dem Modul, bestehende Variablen umzubenennen, solange der Nutzer sie nicht selbst umbenannt hat.
     */
    public function schema(): array
    {
        $id = $this->id();
        $out = [
            [$id . '_Mode', $this->title() . ' Mode', 'int', 0],
            [$id . '_Hyst', $this->title() . ' ' . $this->hystLabel(), 'float', -1.0,
                $this->hystLabel() === 'SOC Hyst' ? [] : [$this->title() . ' SOC Hyst']],
            [$id . '_Manual_W', $this->title() . ' Manual W', 'float', $this->defaultManualW()],
        ];
        foreach ($this->extraManual() as $e) {
            $out[] = $e;
        }
        for ($i = 1; $i <= $this->steps; $i++) {
            $base = $this->title() . ' Stufe ' . $i . ' ';
            // fruehere Standardnamen: bis 05.12.2026 "Stufe n SOC", kurz danach "Stufe n bis SOC"
            $out[] = [$id . '_Stufe' . $i . '_SOC', $base . $this->stepSocLabel(), 'int', $this->defaultStepSoc($i), [$base . 'SOC', $base . 'bis SOC']];
            $out[] = [$id . '_Stufe' . $i . '_W', $base . $this->stepWLabel(), 'float', $this->defaultStepW($i), [$base . 'W']];
        }
        return $out;
    }

    /** Beschriftung der Stufen-Schwelle in der Visualisierung: "ab SOC", "unter SOC" oder "über SOC". */
    protected function stepSocLabel(): string
    {
        return 'SOC';
    }

    /**
     * Beschriftung der Hysterese: "SOC Hyst" (gilt fuer AUTO und MANUELL, weil MANUELL einen Ziel-/Untergrenzen-SOC hat)
     * oder "Stufen Hyst" (Limits: nur AUTO).
     */
    protected function hystLabel(): string
    {
        return 'SOC Hyst';
    }

    /** Beschriftung der Stufen-Leistung: "W" (Mindestwerte) oder "max W" (Limits). */
    protected function stepWLabel(): string
    {
        return 'W';
    }

    protected function defaultManualW(): float
    {
        return -1.0;
    }

    protected function defaultStepW(int $i): float
    {
        return $this->defaultManualW();
    }

    protected function defaultStepSoc(int $i): int
    {
        return 50;
    }

    /** @return array zusätzliche Manuell-Variablen (z. B. Ziel-/Untergrenzen-SOC) */
    protected function extraManual(): array
    {
        return [];
    }

    protected function get(array $settings, string $name, $default)
    {
        $k = $this->id() . '_' . $name;
        return array_key_exists($k, $settings) && $settings[$k] !== null ? $settings[$k] : $default;
    }

    protected function mode(array $settings): int
    {
        return (int)$this->get($settings, 'Mode', 0);
    }

    /** SOC-Hysterese dieser Funktion: eigener Wert <ID>_Hyst, bei < 0 (oder fehlend) der globale Wert. */
    public function hyst(array $settings, float $global): float
    {
        $h = (float)$this->get($settings, 'Hyst', -1.0);
        return $h < 0 ? $global : $h;
    }

    /**
     * Mode-Wechsel erkennen: Bei einem neuen Mode beginnen die Stufen-Zustaende neu
     * (wichtig fuer AUTO-ONCE / MANUELL-ONCE, damit ein alter "erreicht"-Zustand nicht sofort abschaltet).
     */
    protected static function resetOnModeChange(array &$state, int $mode): void
    {
        if (($state['mode'] ?? null) !== $mode) {
            $state = ['mode' => $mode];
        }
    }

    /**
     * Schwellen-Zustand mit Hysterese: $on -> true, $off -> false, dazwischen alter Zustand
     * (beim ersten Mal $initial).
     */
    protected static function latch(?bool $prev, bool $on, bool $off, bool $initial): bool
    {
        if ($on) {
            return true;
        }
        if ($off) {
            return false;
        }
        return $prev === null ? $initial : $prev;
    }

    protected static function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
    }
}
