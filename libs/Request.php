<?php

declare(strict_types=1);

/**
 * Forderung einer Funktion an den Arbiter.
 * Art: Obergrenze (CAP_*) oder Mindestwert (MIN_*) je Richtung (Laden/Entladen).
 * Die Stufe bestimmt die Rangfolge im Arbiter. Spätere Funktionen (z. B. Spitzenkappung)
 * hängen sich in eine bestehende Stufe ein oder nutzen STAGE_OVERRIDE.
 */
class StorcRequest
{
    public const CAP_CHARGE = 'CAP_CHARGE';
    public const CAP_DISCHARGE = 'CAP_DISCHARGE';
    public const MIN_CHARGE = 'MIN_CHARGE';
    public const MIN_DISCHARGE = 'MIN_DISCHARGE';
    /** Obergrenze nur fuer erzwungenes Laden (MIN_CHARGE), z. B. Spitzenkappung: Netzladung hoechstens bis zum freien Rest */
    public const CAP_GRID_CHARGE = 'CAP_GRID_CHARGE';

    public const STAGE_SAFETY = 1;
    public const STAGE_CAP = 2;
    /** CAP_DISCHARGE mit dieser Stufe hebt die Entlade-Obergrenze mindestens auf diesen Wert (Spitzenkappung) */
    public const STAGE_OVERRIDE = 3;
    public const STAGE_MIN = 4;

    /** @var string */
    public $kind;
    /** @var float */
    public $watts;
    /** @var string */
    public $source;
    /** @var string */
    public $reason;
    /** @var int */
    public $stage;

    public function __construct(string $kind, float $watts, string $source, string $reason)
    {
        $this->kind = $kind;
        $this->watts = $watts;
        $this->source = $source;
        $this->reason = $reason;
        $this->stage = ($kind === self::CAP_CHARGE || $kind === self::CAP_DISCHARGE || $kind === self::CAP_GRID_CHARGE) ? self::STAGE_CAP : self::STAGE_MIN;
    }

    /** Entlade-Freigabe der Spitzenkappung: die effektive Entlade-Obergrenze ist mindestens $watts. */
    public static function overrideDischarge(float $watts, string $source, string $reason): self
    {
        $r = new self(self::CAP_DISCHARGE, $watts, $source, $reason);
        $r->stage = self::STAGE_OVERRIDE;
        return $r;
    }
}
