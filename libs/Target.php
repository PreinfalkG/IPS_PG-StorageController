<?php

declare(strict_types=1);

/**
 * Zielzustand des Arbiters. null bei In/Out bedeutet: Seite frei (Rate 100 %, Bit gelöscht).
 * inPct:  > 0 Obergrenze Laden, < 0 Mindestentladung
 * outPct: > 0 Obergrenze Entladen, < 0 Mindestladung
 */
class StorcTarget
{
    /** @var float|null */
    public $inW = null;
    /** @var float|null */
    public $outW = null;
    /** @var float|null */
    public $inPct = null;
    /** @var float|null */
    public $outPct = null;
    /** @var int Bit 0 = InWRte aktiv, Bit 1 = OutWRte aktiv */
    public $mod = 0;
    /** @var bool Min Battery Charge aktiv (braucht ChaGriSet) */
    public $minChargeActive = false;
    /** @var string[] */
    public $reasons = [];
    /** @var string[] */
    public $warnings = [];
    /** @var string|null */
    public $error = null;

    public function rateIn(): float
    {
        return $this->inPct === null ? 100.0 : $this->inPct;
    }

    public function rateOut(): float
    {
        return $this->outPct === null ? 100.0 : $this->outPct;
    }

    public static function release(string $why): StorcTarget
    {
        $t = new StorcTarget();
        $t->reasons[] = $why;
        return $t;
    }
}
