<?php

declare(strict_types=1);

require_once __DIR__ . '/Functions/FunctionBase.php';
require_once __DIR__ . '/Functions/MinBatteryCharge.php';
require_once __DIR__ . '/Functions/LimitBatteryCharge.php';
require_once __DIR__ . '/Functions/LimitBatteryDischarge.php';
require_once __DIR__ . '/Functions/MinBatteryDischarge.php';
require_once __DIR__ . '/Functions/WallboxDischargeLimit.php';
require_once __DIR__ . '/Functions/PeakShaving.php';

/** Liste der Funktionen. Neue Funktionen (Spitzenkappung, Wallbox, Forecast) werden hier ergänzt. */
class StorcRegistry
{
    /** @param int $steps Stufenanzahl je Funktion */
    public static function defaultFunctions(int $steps = 3): array
    {
        return [
            new StorcMinBatteryCharge($steps),
            new StorcLimitBatteryCharge($steps),
            new StorcLimitBatteryDischarge($steps),
            new StorcMinBatteryDischarge($steps),
            new StorcWallboxDischargeLimit($steps),   // am Ende, damit bestehende Variablen ihre Position behalten
            new StorcPeakShaving($steps),
        ];
    }

    /** Globale Settings (nicht funktionsbezogen): [ident, name, type, default] */
    public static function globalSchema(): array
    {
        return [['Reserve_SOC', 'Reserve SOC', 'int', 25]];
    }

    /** Alle Settings-Variablen aller Funktionen: [ident, name, type, default] */
    public static function schema(array $functions): array
    {
        $all = [];
        foreach ($functions as $f) {
            foreach ($f->schema() as $def) {
                $all[] = $def;
            }
        }
        return $all;
    }
}
