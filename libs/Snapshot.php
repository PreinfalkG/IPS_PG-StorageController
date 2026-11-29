<?php

declare(strict_types=1);

/**
 * Normalisierte Momentaufnahme der Eingänge (Phase 1: nur was die vier Funktionen brauchen).
 * Vorzeichen: batteryW positiv = Laden.
 */
class StorcSnapshot
{
    /** @var float|null Batterie-SOC in % */
    public $soc = null;
    /** @var float|null Alter des SOC-Werts in Sekunden (null = unbekannt, gilt als frisch) */
    public $socAgeSec = null;
    /** @var float|null Bezugsgröße der Raten (WChaMax) in W */
    public $wChaMax = null;
    /** @var float|null Batterieleistung in W, positiv = Laden (nur Anzeige/Plausibilität) */
    public $batteryW = null;
    /** @var float|null Netzbezug in W (Linz-Netz 1.7.0), ab Phase 4 relevant */
    public $gridImportW = null;
    /** @var float|null Netzeinspeisung in W (Linz-Netz 2.7.0) */
    public $gridExportW = null;
    /** @var float|null Alter der Netzwerte in Sekunden (null = unbekannt, gilt als frisch) */
    public $gridAgeSec = null;
    /** @var float|null PV gesamt in W */
    public $pvTotalW = null;

    public function socValid(float $maxAgeSec): bool
    {
        if ($this->soc === null || !is_finite($this->soc) || $this->soc < 0 || $this->soc > 100) {
            return false;
        }
        if ($this->socAgeSec !== null && $this->socAgeSec > $maxAgeSec) {
            return false;
        }
        return true;
    }
}
