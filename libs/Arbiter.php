<?php

declare(strict_types=1);

require_once __DIR__ . '/Snapshot.php';
require_once __DIR__ . '/Request.php';
require_once __DIR__ . '/Target.php';

/**
 * Löst die Forderungen der Funktionen zu genau einem Zielzustand auf.
 *
 * Regeln (v1):
 *  - Obergrenzen: je Richtung das Minimum.
 *  - Mindestwert größer als Obergrenze derselben Richtung: die Obergrenze gewinnt (F1).
 *  - Min Charge und Min Discharge gleichzeitig: Min Charge hat Vorrang, Warnung (F2).
 *  - Register: OutWRte = -MinCharge, sonst +CapDischarge, sonst frei.
 *              InWRte  = -MinDischarge, sonst +CapCharge, sonst frei.
 *  - Beide Richtungen 0 W: Entladung auf Fallback_W.
 *  - Fenster-Prüfung (Mod 3): -InWRte <= OutWRte.
 *  - Einspeisedeckel (optional, maxExportW): Min Discharge wird so gekürzt, dass die Einspeisung am Zählpunkt
 *    unter maxExportW minus Marge bleibt. Fehlen frische Netzdaten, wird Min Discharge ignoriert.
 *
 *  - STAGE_OVERRIDE (Spitzenkappung, 08.12.2026): CAP_DISCHARGE mit dieser Stufe hebt die Entlade-Obergrenze an:
 *    effektiv = max(min(alle Obergrenzen), Override). Ohne Obergrenze bleibt die Entladung frei.
 *  - CAP_GRID_CHARGE: Obergrenze nur fuer Min Charge (Netzladung), Warnung beim Kuerzen.
 *    Notstrom-Reserve (MinRsvPct) und Einspeisedeckel bleiben davon unberuehrt.
 */
class StorcArbiter
{
    public function decide(array $requests, StorcSnapshot $s, array $cfg): StorcTarget
    {
        $t = new StorcTarget();
        $wRef = $s->wChaMax;
        if ($wRef === null || !is_finite($wRef) || $wRef <= 0) {
            $t->error = 'WChaMax ungueltig';
            $t->reasons[] = 'WChaMax ungueltig -> Freigabe';
            return $t;
        }
        $maxC = (float)$cfg['maxChargeW'];
        $maxD = (float)$cfg['maxDischargeW'];
        $fallback = (float)$cfg['fallbackW'];

        $capC = $capD = $minC = $minD = $ovD = $capGC = null;
        $whyCapC = $whyCapD = $whyMinC = $whyMinD = $whyOvD = $whyCapGC = '';
        foreach ($requests as $r) {
            if ($r->kind === StorcRequest::CAP_DISCHARGE && $r->stage === StorcRequest::STAGE_OVERRIDE) {
                if ($r->watts > $maxD) {
                    $t->warnings[] = 'Spitzenkappung: Batterie muesste ' . round($r->watts) . ' W liefern, moeglich sind ' . round($maxD) . ' W';
                }
                $w = min($r->watts, $maxD);
                if ($ovD === null || $w > $ovD) {
                    $ovD = $w;
                    $whyOvD = $r->reason;
                }
                continue;
            }
            switch ($r->kind) {
                case StorcRequest::CAP_GRID_CHARGE:
                    $w = max(0.0, $r->watts);
                    if ($capGC === null || $w < $capGC) {
                        $capGC = $w;
                        $whyCapGC = $r->reason;
                    }
                    break;
                case StorcRequest::CAP_CHARGE:
                    $w = min($r->watts, $maxC);
                    if ($capC === null || $w < $capC) {
                        $capC = $w;
                        $whyCapC = $r->reason;
                    }
                    break;
                case StorcRequest::CAP_DISCHARGE:
                    $w = min($r->watts, $maxD);
                    if ($capD === null || $w < $capD) {
                        $capD = $w;
                        $whyCapD = $r->reason;
                    }
                    break;
                case StorcRequest::MIN_CHARGE:
                    $w = min($r->watts, $maxC);
                    if ($minC === null || $w > $minC) {
                        $minC = $w;
                        $whyMinC = $r->reason;
                    }
                    break;
                case StorcRequest::MIN_DISCHARGE:
                    $w = min($r->watts, $maxD);
                    if ($minD === null || $w > $minD) {
                        $minD = $w;
                        $whyMinD = $r->reason;
                    }
                    break;
            }
        }

        // Einspeisedeckel (optional): Entladung = aktuelle Entladung + verbleibender Platz bis zur Grenze
        $maxExport = isset($cfg['maxExportW']) ? (float)$cfg['maxExportW'] : 0.0;
        if ($minD !== null && $maxExport > 0) {
            $e = $s->gridExportW;
            $b = $s->batteryW;
            $maxAge = isset($cfg['gridMaxAgeSec']) ? (float)$cfg['gridMaxAgeSec'] : 30.0;
            $stale = $s->gridAgeSec !== null && $s->gridAgeSec > $maxAge;
            if ($e === null || $b === null || !is_finite($e) || !is_finite($b) || $stale) {
                $t->warnings[] = 'Einspeisedeckel: Netzdaten fehlen oder veraltet, MinDis ignoriert';
                $minD = null;
            } else {
                $margin = isset($cfg['exportMarginW']) ? (float)$cfg['exportMarginW'] : 500.0;
                $dNow = max(0.0, -$b);
                $cap = floor(max(0.0, $dNow + ($maxExport - $margin - $e)) / 100) * 100;
                if ($minD > $cap) {
                    $t->warnings[] = 'Einspeisedeckel: MinDis ' . round($minD) . ' W auf ' . round($cap) . ' W gekuerzt (Einspeisung ' . round($e) . ' W, Grenze ' . round($maxExport) . ' W)';
                    $minD = $cap;
                }
            }
        }

        // STAGE_OVERRIDE (Spitzenkappung): effektive Entlade-Obergrenze = max(min(alle Obergrenzen), Override).
        // Ohne Obergrenze ist die Entladung ohnehin frei, dann ist nichts zu tun.
        if ($ovD !== null && $capD !== null && $ovD > $capD) {
            $whyCapD = $whyOvD . ' (Limit ' . round($capD) . ' W angehoben)';
            $capD = $ovD;
        }
        // Netzladung (erzwungenes Laden) hoechstens bis zur Grenze der Spitzenkappung
        if ($minC !== null && $capGC !== null && $minC > $capGC) {
            $t->warnings[] = 'MinChg ' . round($minC) . ' W auf ' . round($capGC) . ' W gekuerzt (' . $whyCapGC . ')';
            $minC = $capGC;
        }

        // F1: Obergrenze gewinnt gegen Mindestwert derselben Richtung
        if ($minC !== null && $capC !== null && $minC > $capC) {
            $t->warnings[] = 'MinChg ' . round($minC) . ' W auf Limit ' . round($capC) . ' W gekuerzt';
            $minC = $capC;
        }
        if ($minD !== null && $capD !== null && $minD > $capD) {
            $t->warnings[] = 'MinDis ' . round($minD) . ' W auf Limit ' . round($capD) . ' W gekuerzt';
            $minD = $capD;
        }
        if ($minC !== null && $minC <= 0) {
            $minC = null;
        }
        if ($minD !== null && $minD <= 0) {
            $minD = null;
        }
        // F2: beide Mindestfunktionen -> Min Charge hat Vorrang
        if ($minC !== null && $minD !== null) {
            $t->warnings[] = 'MinChg und MinDis gleichzeitig aktiv, MinDis ignoriert';
            $minD = null;
        }

        // Register-Abbildung
        $outW = null;
        $inW = null;
        if ($minC !== null) {
            $outW = -$minC;
            $t->reasons[] = $whyMinC;
        } elseif ($capD !== null) {
            $outW = $capD;
            $t->reasons[] = $whyCapD;
        }
        if ($minD !== null) {
            $inW = -$minD;
            $t->reasons[] = $whyMinD;
        } elseif ($capC !== null) {
            $inW = $capC;
            $t->reasons[] = $whyCapC;
        }

        // nie beide Richtungen gesperrt
        if ($inW !== null && $outW !== null && $inW == 0 && $outW == 0) {
            $outW = $fallback;
            $t->warnings[] = 'Laden und Entladen gesperrt, Entladung auf Fallback ' . round($fallback) . ' W';
        }

        $t->minChargeActive = $minC !== null;
        $t->inW = $inW;
        $t->outW = $outW;
        $t->inPct = $inW === null ? null : $this->pct($inW, $wRef);
        $t->outPct = $outW === null ? null : $this->pct($outW, $wRef);
        $t->mod = ($inW !== null ? 1 : 0) | ($outW !== null ? 2 : 0);

        // Sicherheitsnetz: Fenster-Pruefung
        if ($t->mod === 3 && (-$t->inPct) > $t->outPct + 0.005) {
            $t->error = 'ungueltiges Leistungsfenster';
            $t->warnings[] = 'ungueltiges Leistungsfenster (In ' . $t->inPct . ' %, Out ' . $t->outPct . ' %) -> Freigabe';
            $t->inW = $t->outW = $t->inPct = $t->outPct = null;
            $t->mod = 0;
            $t->minChargeActive = false;
        }
        return $t;
    }

    private function pct(float $w, float $wRef): float
    {
        return max(-100.0, min(100.0, round($w / $wRef * 100, 2)));
    }
}
