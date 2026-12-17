<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/Controller.php';

/**
 * Storage Controller (Phase 2): Modul-Huelle um den getesteten Kern.
 * Standard ist Beobachten: Ohne Haken bei OwnInSide/OwnOutSide wird nichts geschrieben.
 */
class StorageController extends IPSModule
{
    private const REG_MAP = [
        'mod' => 'RegMod',
        'in' => 'RegIn',
        'out' => 'RegOut',
        'minRsv' => 'RegMinRsv',
        'rvrt' => 'RegRvrt',
    ];
    private const SETTLE_SEC = 6;     // Wartezeit auf den Readback nach einem Write
    private const MAX_RETRIES = 3;

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyBoolean('Enabled', true);
        $this->RegisterPropertyBoolean('OwnInSide', false);
        $this->RegisterPropertyBoolean('OwnOutSide', false);
        foreach (['SocVar', 'WChaMaxVar', 'BatteryPowerVar', 'GridImportVar', 'GridExportVar', 'GridSourceVar', 'PvTotalVar',
                     'TriggerVar', 'RegMod', 'RegIn', 'RegOut', 'RegChaGri', 'RegMinRsv', 'RegRvrt',
                     'StorageAliveVar', 'MpptAliveVar', 'WallboxPowerVar'] as $p) {
            $this->RegisterPropertyInteger($p, 0);
        }
        $this->RegisterPropertyInteger('Steps', 3);
        $this->RegisterPropertyFloat('MaxChargeW', 9500);
        $this->RegisterPropertyFloat('MaxDischargeW', 9500);
        $this->RegisterPropertyFloat('FallbackW', 50);
        $this->RegisterPropertyFloat('SocHyst', 1.0);
        $this->RegisterPropertyInteger('SocMaxAgeSec', 15);
        $this->RegisterPropertyInteger('GridMaxAgeSec', 15);
        $this->RegisterPropertyInteger('WallboxMaxAgeSec', 30);
        $this->RegisterPropertyInteger('HeartbeatSec', 300);
        $this->RegisterPropertyInteger('RvrtSec', 900);
        $this->RegisterPropertyFloat('MaxExportW', 12400);
        $this->RegisterPropertyFloat('ExportMarginW', 500);
        $this->RegisterPropertyInteger('CycleSec', 10);
        $this->RegisterPropertyInteger('DebugLevel', 1);   // 0 Aus, 1 Ereignisse, 2 Zyklus, 3 Details
        $this->RegisterAttributeString('FuncState', '{}');
        $this->RegisterAttributeString('Expect', '');
        $this->RegisterAttributeInteger('LastFull', 0);
        $this->RegisterAttributeInteger('Retries', 0);
        $this->RegisterAttributeBoolean('Blocked', false);
        $this->RegisterAttributeInteger('OwnedBits', 0);   // zuletzt beschriebene Seiten (Bit 0 In, Bit 1 Out)
        $this->RegisterTimer('Cycle', 0, 'STORC_TimerCycle($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->createProfiles();

        // Settings-Variablen aus dem Schema der Funktionen, Position fest je Funktionsblock (positionFor)
        $extra = 0;
        $funcs = StorcRegistry::defaultFunctions((int)$this->ReadPropertyInteger('Steps'));
        foreach (array_merge(StorcRegistry::globalSchema(), StorcRegistry::schema($funcs)) as $def) {
            list($ident, $name, $type, $default) = $def;
            $oldNames = $def[4] ?? [];
            $isNew = @$this->GetIDForIdent($ident) === false;
            // Neue Beschriftung (z. B. "Stufe 1 ab SOC") auch bei bestehenden Variablen setzen,
            // aber nur, wenn die Variable noch einen frueheren Standardnamen traegt (eigene Namen bleiben)
            if (!$isNew && $oldNames) {
                $vid = $this->GetIDForIdent($ident);
                if (in_array(IPS_GetName($vid), $oldNames, true)) {
                    IPS_SetName($vid, $name);
                }
            }
            $profile = $this->profileFor($ident, $type);
            $pos = $this->positionFor($ident);
            if ($pos === null) {
                $pos = 900 + $extra++;   // unbekannte Variable: ans Ende
            }
            if ($type === 'int') {
                $this->RegisterVariableInteger($ident, $name, $profile, $pos);
            } else {
                $this->RegisterVariableFloat($ident, $name, $profile, $pos);
            }
            // RegisterVariable* setzt die Position nur beim Anlegen, bestehende Variablen hier nachziehen
            IPS_SetPosition($this->GetIDForIdent($ident), $pos);
            $this->EnableAction($ident);
            if ($isNew) {
                $this->SetValue($ident, $default);
            }
        }
        // Status-Variablen
        // Status-Variablen ab Position 600 (bis 17.12.2026 ab 500, bestehende werden verschoben)
        $status = [
            ['State', 'State', 'S', '', 600],
            ['Decision_Reason', 'Decision Reason', 'S', '', 610],
            ['Warnings', 'Warnings', 'S', '', 620],
            ['WouldWrite', 'Would Write', 'S', '', 630],
            ['Target_Mod', 'Target Mod', 'I', '', 640],
            ['Target_InWRte_W', 'Target InWRte W', 'F', 'STORC.Watt', 650],
            ['Target_OutWRte_W', 'Target OutWRte W', 'F', 'STORC.Watt', 660],
            ['Last_Write', 'Last Write', 'I', '~UnixTimestamp', 670],
            ['Write_OK_Cnt', 'Write OK Cnt', 'I', '', 680],
            ['Write_Err_Cnt', 'Write Err Cnt', 'I', '', 690],
            ['Wallbox_Charging', 'Wallbox Charging', 'B', '', 700],
            ['Peak_Active', 'Peak Shaving Active', 'B', '', 710],
            ['Peak_AllowedW', 'Peak Shaving Allowed Grid W', 'F', 'STORC.WattGrid', 720],
            ['Peak_OverrideW', 'Peak Shaving Battery Override W', 'F', 'STORC.WattGrid', 730],
            ['Peak_QuarterAvgW', 'Peak Shaving Quarter Avg W', 'F', 'STORC.WattGrid', 740],
            ['Peak_MonthMaxW', 'Peak Shaving Month Max W', 'F', 'STORC.WattGrid', 750],
        ];
        foreach ($status as [$ident, $name, $t, $profile, $pos]) {
            if ($t === 'S') {
                $this->RegisterVariableString($ident, $name, $profile, $pos);
            } elseif ($t === 'I') {
                $this->RegisterVariableInteger($ident, $name, $profile, $pos);
            } elseif ($t === 'F') {
                $this->RegisterVariableFloat($ident, $name, $profile, $pos);
            } else {
                $this->RegisterVariableBoolean($ident, $name, $profile, $pos);
            }
            IPS_SetPosition($this->GetIDForIdent($ident), $pos);
        }

        // Ereignisgesteuert: Trigger-Variable (MASTER Grid Smart Meter LastUpdate, 5 s), sonst Netzbezug, sonst SOC
        foreach ($this->GetMessageList() as $senderId => $messages) {
            $this->UnregisterMessage($senderId, VM_UPDATE);
        }
        $trigger = $this->triggerVar();
        if ($trigger > 0) {
            $this->RegisterMessage($trigger, VM_UPDATE);
        }
        $enabled = $this->ReadPropertyBoolean('Enabled');
        $this->SetTimerInterval('Cycle', $enabled ? $this->ReadPropertyInteger('CycleSec') * 1000 : 0);

        // Seiten, die nicht mehr beschrieben werden duerfen (deaktiviert oder Haken entfernt), freigeben
        $nowBits = $enabled ? $this->ownBits() : 0;
        $lost = $this->ReadAttributeInteger('OwnedBits') & ~$nowBits;
        if ($lost !== 0) {
            $this->releaseSides(($lost & 1) !== 0, ($lost & 2) !== 0, 'Seite abgegeben');
        }
        $this->WriteAttributeInteger('OwnedBits', $this->ReadAttributeInteger('OwnedBits') & $nowBits);
        if (!$enabled) {
            $this->SetValue('State', 'Deaktiviert');
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === VM_UPDATE && $SenderID === $this->triggerVar()) {
            $last = (float)$this->GetBuffer('LastCycle');
            if (microtime(true) - $last >= 3.0) {
                $this->Cycle();
            }
        }
    }

    public function RequestAction($Ident, $Value)
    {
        $this->SetValue($Ident, $Value);
        $this->Cycle();
    }

    public function ResetError()
    {
        $this->WriteAttributeBoolean('Blocked', false);
        $this->WriteAttributeInteger('Retries', 0);
        $this->WriteAttributeString('Expect', '');
        $this->setIfChanged('State', 'Fehler zurueckgesetzt');
    }

    /** Gibt die eigenen Seiten frei (Bits loeschen, Raten 100 %). */
    public function Release()
    {
        $this->releaseSides($this->ReadPropertyBoolean('OwnInSide'), $this->ReadPropertyBoolean('OwnOutSide'), 'Freigabe angefordert');
    }

    /** Timer-Fallback: laeuft nur, wenn der Trigger seit CycleSec keinen Zyklus ausgeloest hat. */
    public function TimerCycle()
    {
        $last = (float)$this->GetBuffer('LastCycle');
        if (microtime(true) - $last >= $this->ReadPropertyInteger('CycleSec') - 0.5) {
            $this->Cycle();
        }
    }

    public function Cycle()
    {
        if (!$this->ReadPropertyBoolean('Enabled')) {
            return;
        }
        $sem = 'STORC_Cycle_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 0)) {
            return;   // ein Zyklus laeuft bereits
        }
        try {
            $this->SetBuffer('LastCycle', (string)microtime(true));
            $this->doCycle();
        } catch (Throwable $e) {
            $this->setIfChanged('State', 'Fehler');
            $this->setIfChanged('Warnings', 'Ausnahme: ' . $e->getMessage());
            $this->logError('Ausnahme im Zyklus: ' . $e->getMessage());
        } finally {
            IPS_SemaphoreLeave($sem);
        }
    }

    // ------------------------------------------------------------------

    private function doCycle(): void
    {
        $maxAge = (float)$this->ReadPropertyInteger('SocMaxAgeSec');
        $snap = $this->buildSnapshot();
        $regs = $this->readRegs();
        if ($snap === null || $regs === null) {
            $this->setIfChanged('State', 'Nicht konfiguriert');
            return;
        }
        $regAge = $this->maxRegAge();
        $own = $this->ReadPropertyBoolean('OwnInSide') || $this->ReadPropertyBoolean('OwnOutSide');

        $props = $this->actuatorProps(true);
        // Registerwerte veraltet: weiter berechnen und loggen, aber nicht blind schreiben
        $regStale = $regAge !== null && $regAge > $maxAge;
        $hbSec = max(30, (int)$this->ReadPropertyInteger('HeartbeatSec'));
        $props['forceAll'] = $own && !$regStale && (time() - $this->ReadAttributeInteger('LastFull') >= $hbSec);

        $state = json_decode($this->ReadAttributeString('FuncState'), true);
        $state = is_array($state) ? $state : [];
        $controller = new StorcController(StorcRegistry::defaultFunctions((int)$this->ReadPropertyInteger('Steps')));
        $res = $controller->step($snap, $this->readSettings(), $state, $regs, $props);
        $this->WriteAttributeString('FuncState', json_encode($res['state']));
        // AUTO-ONCE / MANUELL-ONCE erledigt: Mode auf OFF stellen (ein Wochenplan kann ihn wieder setzen)
        foreach ($res['modeOff'] ?? [] as $ident => $why) {
            if (@$this->GetIDForIdent($ident) !== false && (int)$this->GetValue($ident) !== 0) {
                $this->SetValue($ident, 0);
                $this->dbg(1, 'Once', $why . ' -> Mode OFF');
            }
        }
        $wbChg = !empty($res['state']['WbDis']['chg']);
        if ($wbChg !== (bool)$this->GetValue('Wallbox_Charging')) {
            $this->dbg(1, 'Wallbox', $wbChg ? 'Ladung erkannt (' . round((float)$snap->wallboxW) . ' W)' : 'Ladung beendet');
            $this->SetValue('Wallbox_Charging', $wbChg);
        }
        $this->updatePeakStatus($res['state']['Peak'] ?? []);

        // Level 3: Eingaenge, gelesene Register, Forderung je Funktion
        if ($this->debugLevel() >= 3) {
            $this->debugDetails($snap, $regs, $regAge, $res);
        }

        $writes = $res['writes'];
        $status = $res['status'];
        $warnings = $res['warnings'];
        if ($regStale) {
            $writes = [];
            $warnings[] = 'Modbus-Register veraltet (' . round($regAge) . ' s), nichts geschrieben';
            if ($own) {
                $status = 'Fehler';
            }
        }

        // Readback-Kontrolle: gleiches Ziel wie beim letzten Write, aber Register stimmen nicht
        $expect = json_decode($this->ReadAttributeString('Expect'), true);
        if ($own && !$props['forceAll'] && is_array($expect) && $res['final'] !== null && $this->sameFinal($expect['final'], $res['final'])) {
            $since = time() - (int)$expect['ts'];
            if ($this->ReadAttributeBoolean('Blocked')) {
                // bereits gesperrt: nicht weiter zaehlen und nicht erneut melden
            } elseif (!empty($writes)) {
                if ($since < self::SETTLE_SEC) {
                    $writes = [];   // auf Readback warten
                } else {
                    $retries = $this->ReadAttributeInteger('Retries') + 1;
                    $this->WriteAttributeInteger('Retries', $retries);
                    $this->dbg(1, 'Readback', sprintf('abweichend nach %d s: soll %s, ist %s (Versuch %d/%d)', $since,
                        $this->fmtRegs($expect['final']), $this->fmtRegs([$regs['mod'], $regs['in'], $regs['out']]), $retries, self::MAX_RETRIES));
                    if ($retries >= self::MAX_RETRIES) {
                        $this->WriteAttributeBoolean('Blocked', true);
                        $this->logError('Register folgen dem Ziel nicht (' . self::MAX_RETRIES . ' Versuche), Schreiben gesperrt: soll '
                            . $this->fmtRegs($expect['final']) . ', ist ' . $this->fmtRegs([$regs['mod'], $regs['in'], $regs['out']]));
                    }
                }
            } else {
                $this->WriteAttributeInteger('Retries', 0);
                if (empty($expect['ok'])) {
                    $this->dbg(1, 'Readback', sprintf('OK nach %d s (%s)', $since, $this->fmtRegs([$regs['mod'], $regs['in'], $regs['out']])));
                    $expect['ok'] = true;
                    $this->WriteAttributeString('Expect', json_encode($expect));
                }
            }
        } else {
            $this->WriteAttributeInteger('Retries', 0);
        }
        if ($this->ReadAttributeBoolean('Blocked')) {
            $writes = [];
            $status = 'Fehler';
            $warnings[] = 'Register folgen dem Ziel nicht (3 Wiederholungen), Schreiben gesperrt. Ursache pruefen, dann Fehler zuruecksetzen';
        }

        // Ziel-Wechsel (Level 1) vor den Writes ausgeben, damit der Grund direkt ueber den Writes steht
        $t = $res['target'];
        $tKey = $t->mod . '|' . ($t->inW === null ? 'frei' : round($t->inW)) . '|' . ($t->outW === null ? 'frei' : round($t->outW));
        $oldKey = $this->GetBuffer('DbgTarget');
        if ($tKey !== $oldKey) {
            $this->SetBuffer('DbgTarget', $tKey);
            $this->dbg(1, 'Target', ($oldKey === '' ? 'Start: ' : str_replace('|', ' / ', $oldKey) . ' -> ') . sprintf('Mod %d / In %s / Out %s | %s',
                $t->mod, $t->inW === null ? 'frei' : round($t->inW) . ' W', $t->outW === null ? 'frei' : round($t->outW) . ' W',
                $t->reasons ? implode('; ', $t->reasons) : 'keine Forderung'));
        }
        if ($this->debugLevel() >= 3) {
            $this->dbg(3, 'Plan', ($writes ? 'schreiben: ' . $this->fmtWriteList($writes) : 'nichts zu schreiben')
                . ' | bei vollem Eigentum: ' . ($res['wouldWrite'] ? $this->fmtWriteList($res['wouldWrite']) : 'nichts'));
        }

        if (!empty($writes)) {
            $this->execWrites($writes, $regs, $snap->wChaMax);
            $this->WriteAttributeString('Expect', json_encode(['final' => $res['final'], 'ts' => time(), 'ok' => false]));
            $this->WriteAttributeInteger('OwnedBits', $this->ReadAttributeInteger('OwnedBits') | $this->ownBits());
            if ($props['forceAll']) {
                $rvrt = (int)$this->ReadPropertyInteger('RvrtSec');
                $this->dbg(1, 'Heartbeat', 'alle Register neu geschrieben (alle ' . $hbSec . ' s)'
                    . ($rvrt > 0 && $res['final'] !== null && (int)$res['final'][0] !== 0 ? ', Watchdog laeuft wieder ' . $rvrt . ' s' : ''));
            }
        }
        if ($props['forceAll']) {
            $this->WriteAttributeInteger('LastFull', time());
        }

        if ($this->gridSourceInvalid()) {
            $warnings[] = 'Netzdaten: MASTER Grid Smart Meter ohne gueltige Quelle (Source = 0)';
        }
        $wbWarn = $this->wallboxWarning();
        if ($wbWarn !== '') {
            $warnings[] = $wbWarn;
        }
        if ((int)$this->GetValue('Peak_Mode') !== 0 && !$snap->gridFresh()) {
            $warnings[] = 'Spitzenkappung: Netzdaten fehlen oder veraltet, nur die Spitzen-Reserve wirkt';
        }
        // Watchdog: eigene Seite aktiv (Mod != 0), aber lange kein Write mehr -> der GEN24 setzt bald zurueck
        $rvrt = (int)$this->ReadPropertyInteger('RvrtSec');
        $lastWrite = (int)$this->GetValue('Last_Write');
        if ($own && $rvrt > 0 && $lastWrite > 0 && (int)$regs['mod'] !== 0 && time() - $lastWrite > $rvrt * 2 / 3) {
            $warnings[] = 'Watchdog: seit ' . (time() - $lastWrite) . ' s kein Write, der GEN24 setzt nach ' . $rvrt . ' s zurueck';
        }

        $warnText = implode(' | ', $warnings);
        if ($warnText !== $this->GetValue('Warnings')) {
            $this->dbg(1, 'Warn', $warnText === '' ? 'keine Warnungen mehr' : $warnText);
        }
        if ($status !== $this->GetValue('State')) {
            $this->dbg(1, 'State', ($this->GetValue('State') === '' ? '-' : $this->GetValue('State')) . ' -> ' . $status);
        }
        $this->setIfChanged('State', $status);
        $this->setIfChanged('Decision_Reason', $res['log']);
        $this->setIfChanged('Warnings', $warnText);
        $this->setIfChanged('Target_Mod', $t->mod);
        $this->setIfChanged('Target_InWRte_W', $t->inW === null ? -1.0 : (float)$t->inW);
        $this->setIfChanged('Target_OutWRte_W', $t->outW === null ? -1.0 : (float)$t->outW);
        $would = [];
        foreach ($res['wouldWrite'] as $w) {
            $would[] = $w[0] . '=' . $w[1];
        }
        $this->setIfChanged('WouldWrite', implode(', ', $would));
        if ($this->debugLevel() >= 2) {
            $line = $res['log'];
            if ($own && !$regStale) {
                $line .= ' | Heartbeat in ' . max(0, $hbSec - (time() - $this->ReadAttributeInteger('LastFull'))) . ' s';
            }
            $this->dbg(2, 'Cycle', $line);
        }
    }

    // ---- Debug ---------------------------------------------------------

    private function debugLevel(): int
    {
        return (int)$this->ReadPropertyInteger('DebugLevel');
    }

    /** Debug-Ausgabe, wenn das eingestellte Level mindestens $level ist. */
    private function dbg(int $level, string $cat, string $msg): void
    {
        if ($this->debugLevel() >= $level) {
            $this->SendDebug($cat, $msg, 0);
        }
    }

    /** Fehler: immer ins Meldungsfenster (KL_ERROR), ab Level 1 auch ins Debug. */
    private function logError(string $msg): void
    {
        $this->LogMessage($msg, KL_ERROR);
        $this->dbg(1, 'Error', $msg);
    }

    private function debugDetails(StorcSnapshot $s, array $regs, ?float $regAge, array $res): void
    {
        $age = function ($a) {
            return $a === null ? '?' : round($a) . ' s';
        };
        $w = function ($v) {
            return $v === null ? '-' : round($v) . ' W';
        };
        $src = $this->val('GridSourceVar');
        $this->dbg(3, 'Input', sprintf('SOC %s %% (%s) | Netz Bezug %s / Einsp. %s (Quelle %s, %s) | Batterie %s | PV %s | WChaMax %s | Wallbox %s (%s)',
            $s->soc === null ? '?' : round($s->soc, 1), $age($s->socAgeSec), $w($s->gridImportW), $w($s->gridExportW),
            $src === null ? '-' : (int)$src, $age($s->gridAgeSec), $w($s->batteryW), $w($s->pvTotalW), $w($s->wChaMax),
            $w($s->wallboxW), $age($this->age('WallboxPowerVar'))));
        $this->dbg(3, 'Regs', sprintf('Mod %d | In %s | Out %s | MinRsv %s | Rvrt %s | ChaGri %s | Alter %s',
            $regs['mod'], $this->pct($regs['in']), $this->pct($regs['out']), $regs['minRsv'] === null ? '-' : $this->pct((float)$regs['minRsv']),
            $regs['rvrt'] === null ? '-' : $regs['rvrt'] . ' s', $regs['chaGri'] === null ? '-' : $regs['chaGri'], $age($regAge)));
        if (empty($res['requests'])) {
            $this->dbg(3, 'Func', 'keine Auswertung (SOC ungueltig oder veraltet)');
            return;
        }
        $parts = [];
        foreach ($res['requestsAll'] ?? [] as $id => $reqs) {
            if ($reqs === []) {
                $parts[] = $id . ': -';
            }
            foreach ($reqs as $req) {
                $kind = $req->stage === StorcRequest::STAGE_OVERRIDE ? 'OVERRIDE_DISCHARGE' : $req->kind;
                $parts[] = $id . ': ' . $kind . ' ' . round($req->watts) . ' W (' . $req->reason . ')';
            }
        }
        $this->dbg(3, 'Func', implode(' | ', $parts));
    }

    private function pct(float $v): string
    {
        return number_format($v, 2, ',', '') . ' %';
    }

    /** [mod, in, out] lesbar */
    private function fmtRegs(array $f): string
    {
        return sprintf('Mod %d, In %s, Out %s', (int)$f[0], $this->pct((float)$f[1]), $this->pct((float)$f[2]));
    }

    private function fmtWriteList(array $writes): string
    {
        $out = [];
        foreach ($writes as $w) {
            $out[] = $w[0] . '=' . $w[1];
        }
        return implode(', ', $out);
    }

    /** Eine Write-Zeile mit Registername, altem und neuem Wert, bei Raten auch in Watt. */
    private function fmtWrite(string $reg, $old, $new, ?float $wChaMax): string
    {
        switch ($reg) {
            case 'mod':
                $bits = ['keine', 'In', 'Out', 'In+Out'];
                return sprintf('StorCtl_Mod %s -> %d (Bits: %s)', $old === null ? '?' : (int)$old, (int)$new, $bits[(int)$new & 3]);
            case 'in':
            case 'out':
                $watt = $wChaMax !== null && $wChaMax > 0 ? sprintf(' (%d W)', round((float)$new * $wChaMax / 100)) : '';
                return sprintf('%s %s -> %s%s', $reg === 'in' ? 'InWRte' : 'OutWRte', $old === null ? '?' : $this->pct((float)$old), $this->pct((float)$new), $watt);
            case 'minRsv':
                return sprintf('MinRsvPct %s -> %s', $old === null ? '?' : $this->pct((float)$old), $this->pct((float)$new));
            case 'rvrt':
                return sprintf('InOutWRte_RvrtTms (Watchdog) %s -> %d s', $old === null ? '?' : (int)$old . ' s', (int)$new);
        }
        return $reg . ' = ' . $new;
    }

    private function buildSnapshot(): ?StorcSnapshot
    {
        $soc = $this->val('SocVar');
        if ($soc === null) {
            return null;
        }
        $s = new StorcSnapshot();
        $s->soc = $soc;
        $s->socAgeSec = $this->ageVia('SocVar', 'StorageAliveVar');
        $s->wChaMax = $this->val('WChaMaxVar');
        $s->batteryW = $this->val('BatteryPowerVar');
        $s->pvTotalW = $this->val('PvTotalVar');
        // Netzdaten nur, wenn das MASTER Grid Smart Meter eine gueltige Quelle meldet (Source != 0)
        if (!$this->gridSourceInvalid()) {
            $s->gridImportW = $this->val('GridImportVar');
            $s->gridExportW = $this->val('GridExportVar');
        }
        $ages = array_filter([$this->age('GridImportVar'), $this->age('GridExportVar'), $this->ageVia('BatteryPowerVar', 'MpptAliveVar')], function ($a) {
            return $a !== null;
        });
        $s->gridAgeSec = $ages ? max($ages) : null;
        $s->gridMaxAgeSec = (float)$this->ReadPropertyInteger('GridMaxAgeSec');
        $s->now = time();
        // Wallbox-Leistung nur, wenn frisch (veraltet zaehlt fuer die Ladeerkennung als "keine Leistung")
        $wbAge = $this->age('WallboxPowerVar');
        if ($wbAge === null || $wbAge <= $this->ReadPropertyInteger('WallboxMaxAgeSec')) {
            $s->wallboxW = $this->val('WallboxPowerVar');
        }
        return $s;
    }

    /** Status der Spitzenkappung aus dem Funktions-State; Level 1 meldet Beginn und Ende des Kappens. */
    private function updatePeakStatus(array $p): void
    {
        $info = $p['info'] ?? [];
        $ov = (float)($info['ov'] ?? 0.0);
        $active = $ov > 0 || !empty($info['hold']);
        if ($active !== (bool)$this->GetValue('Peak_Active')) {
            $this->dbg(1, 'Peak', $active
                ? sprintf('aktiv: Batterie mind. %d W, Reserve %s, erlaubt %s W, Bedarf %s W', $ov, empty($info['hold']) ? 'aus' : 'halten',
                    $info['allowed'] === null ? '-' : round($info['allowed']), $info['need'] === null ? '-' : round($info['need']))
                : 'inaktiv');
            $this->SetValue('Peak_Active', $active);
        }
        $this->setIfChanged('Peak_AllowedW', ($info['allowed'] ?? null) === null ? 0.0 : (float)round($info['allowed']));
        $this->setIfChanged('Peak_OverrideW', $ov);
        $avg = StorcPeakShaving::quarterAvg($p);
        $this->setIfChanged('Peak_QuarterAvgW', $avg === null ? 0.0 : (float)round($avg));
        $max = ($p['mKey'] ?? null) === date('Y-m') ? ($p['max']['w'] ?? null) : null;
        $this->setIfChanged('Peak_MonthMaxW', $max === null ? 0.0 : (float)round($max));
    }

    /** Warnung, wenn Wallbox Discharge Limit aktiv ist, die Wallbox-Leistung aber fehlt oder veraltet ist. */
    private function wallboxWarning(): string
    {
        if ((int)$this->GetValue('WbDis_Mode') === 0) {
            return '';
        }
        if ($this->varId('WallboxPowerVar') === 0) {
            return 'Wallbox Discharge Limit aktiv, aber keine Wallbox-Leistung zugeordnet';
        }
        $a = $this->age('WallboxPowerVar');
        if ($a !== null && $a > $this->ReadPropertyInteger('WallboxMaxAgeSec')) {
            return 'Wallbox-Leistung veraltet (' . round($a) . ' s)';
        }
        return '';
    }

    /** true, wenn eine Source-Variable zugeordnet ist und 0 (keine gueltige Quelle) meldet. */
    private function gridSourceInvalid(): bool
    {
        $src = $this->val('GridSourceVar');
        return $src !== null && (int)$src === 0;
    }

    private function ownBits(): int
    {
        return ($this->ReadPropertyBoolean('OwnInSide') ? 1 : 0) | ($this->ReadPropertyBoolean('OwnOutSide') ? 2 : 0);
    }

    /** Gibt die angegebenen Seiten frei (Bits loeschen, Raten 100 %), Gegenseite bleibt wie gelesen. */
    private function releaseSides(bool $in, bool $out, string $why): void
    {
        if (!$in && !$out) {
            return;
        }
        $regs = $this->readRegs();
        if ($regs === null) {
            return;
        }
        $p = $this->actuatorProps(false);
        $p['ownIn'] = $in;
        $p['ownOut'] = $out;
        $actuator = new StorcActuator();
        $plan = $actuator->plan($regs, StorcTarget::release($why), $p);
        $this->dbg(1, 'Release', $why . ': ' . ($in && $out ? 'beide Seiten' : ($in ? 'InWRte-Seite' : 'OutWRte-Seite'))
            . ($plan['writes'] ? '' : ', Register bereits frei'));
        $this->execWrites($plan['writes'], $regs, $this->val('WChaMaxVar'));
        $this->WriteAttributeString('Expect', '');
        $this->WriteAttributeInteger('OwnedBits', $this->ReadAttributeInteger('OwnedBits') & ~(($in ? 1 : 0) | ($out ? 2 : 0)));
    }

    private function readRegs(): ?array
    {
        foreach (['RegMod', 'RegIn', 'RegOut'] as $p) {
            if ($this->val($p) === null) {
                return null;
            }
        }
        return [
            'mod' => (int)$this->val('RegMod'),
            'in' => (float)$this->val('RegIn'),
            'out' => (float)$this->val('RegOut'),
            'chaGri' => $this->val('RegChaGri') === null ? null : (int)$this->val('RegChaGri'),
            'minRsv' => $this->val('RegMinRsv'),
            'rvrt' => $this->val('RegRvrt') === null ? null : (int)$this->val('RegRvrt'),
        ];
    }

    private function maxRegAge(): ?float
    {
        $alive = $this->age('StorageAliveVar');
        if ($alive !== null) {
            return $alive;
        }
        $ages = [];
        foreach (['RegMod', 'RegIn', 'RegOut'] as $p) {
            $a = $this->age($p);
            if ($a !== null) {
                $ages[] = $a;
            }
        }
        return $ages ? max($ages) : null;
    }

    private function readSettings(): array
    {
        $out = [];
        $funcs = StorcRegistry::defaultFunctions((int)$this->ReadPropertyInteger('Steps'));
        foreach (array_merge(StorcRegistry::globalSchema(), StorcRegistry::schema($funcs)) as $def) {
            $out[$def[0]] = $this->GetValue($def[0]);
        }
        return $out;
    }

    private function actuatorProps(bool $withLimits): array
    {
        $reserve = (float)$this->GetValue('Reserve_SOC');
        $p = [
            'ownIn' => $this->ReadPropertyBoolean('OwnInSide'),
            'ownOut' => $this->ReadPropertyBoolean('OwnOutSide'),
            'reserveSOC' => ($this->varId('RegMinRsv') > 0 && $reserve > 0) ? $reserve : null,
            'rvrtSec' => $this->varId('RegRvrt') > 0 ? (int)$this->ReadPropertyInteger('RvrtSec') : 0,
        ];
        if ($withLimits) {
            $p['maxChargeW'] = (float)$this->ReadPropertyFloat('MaxChargeW');
            $p['maxDischargeW'] = (float)$this->ReadPropertyFloat('MaxDischargeW');
            $p['fallbackW'] = (float)$this->ReadPropertyFloat('FallbackW');
            $p['hyst'] = (float)$this->ReadPropertyFloat('SocHyst');
            $p['socMaxAgeSec'] = (float)$this->ReadPropertyInteger('SocMaxAgeSec');
            $maxExport = (float)$this->ReadPropertyFloat('MaxExportW');
            $p['maxExportW'] = $maxExport > 0 ? $maxExport : null;
            $p['exportMarginW'] = (float)$this->ReadPropertyFloat('ExportMarginW');
            $p['gridMaxAgeSec'] = (float)$this->ReadPropertyInteger('GridMaxAgeSec');
        }
        return $p;
    }

    /** Fuehrt die Writes nacheinander aus (mindestens 1 s Abstand, nie parallel). */
    private function execWrites(array $writes, array $regs, ?float $wChaMax): void
    {
        $ok = 0;
        $err = 0;
        $n = count($writes);
        foreach ($writes as $i => $w) {
            $prop = self::REG_MAP[$w[0]] ?? null;
            $id = $prop === null ? 0 : $this->varId($prop);
            if ($id <= 0) {
                $err++;
                $this->logError('Write: Register ' . $w[0] . ' nicht zugeordnet, uebersprungen');
                continue;
            }
            $text = $this->fmtWrite($w[0], $regs[$w[0]] ?? null, $w[1], $wChaMax);
            $regs[$w[0]] = $w[1];   // fuer folgende Zeilen gilt der neue Wert als alt
            try {
                $value = ($w[0] === 'mod' || $w[0] === 'rvrt') ? (int)$w[1] : (float)$w[1];
                $res = @RequestAction($id, $value);
                if ($res === false) {
                    $err++;
                    $this->logError('Write fehlgeschlagen: ' . $text);
                } else {
                    $ok++;
                    $this->dbg(1, 'Write', $text);
                }
            } catch (Throwable $e) {
                $err++;
                $this->logError('Write fehlgeschlagen: ' . $text . ' (' . $e->getMessage() . ')');
            }
            if ($i < $n - 1) {
                IPS_Sleep(1100);
            }
        }
        $this->SetValue('Write_OK_Cnt', $this->GetValue('Write_OK_Cnt') + $ok);
        $this->SetValue('Write_Err_Cnt', $this->GetValue('Write_Err_Cnt') + $err);
        $this->SetValue('Last_Write', time());
    }

    private function sameFinal(array $a, array $b): bool
    {
        return (int)$a[0] === (int)$b[0] && abs((float)$a[1] - (float)$b[1]) < 0.006 && abs((float)$a[2] - (float)$b[2]) < 0.006;
    }

    private function triggerVar(): int
    {
        foreach (['TriggerVar', 'GridImportVar', 'SocVar'] as $p) {
            $id = $this->varId($p);
            if ($id > 0) {
                return $id;
            }
        }
        return 0;
    }

    private function varId(string $prop): int
    {
        $id = (int)$this->ReadPropertyInteger($prop);
        return ($id > 0 && @IPS_VariableExists($id)) ? $id : 0;
    }

    private function val(string $prop): ?float
    {
        $id = $this->varId($prop);
        if ($id === 0) {
            return null;
        }
        $v = GetValue($id);
        return is_numeric($v) ? (float)$v : null;
    }

    private function age(string $prop): ?float
    {
        $id = $this->varId($prop);
        if ($id === 0) {
            return null;
        }
        $info = IPS_GetVariable($id);
        return isset($info['VariableUpdated']) && $info['VariableUpdated'] > 0 ? (float)(time() - $info['VariableUpdated']) : null;
    }

    /**
     * Alter eines Modbus-Werts. Das Symcon-Modbus-Geraet schreibt eine Variable nur bei Aenderung oder wenn sie
     * aelter als 60 s ist. VariableUpdated sagt bei konstanten Werten also nichts ueber den letzten Poll aus.
     * Ist eine Lebenszeichen-Variable zugeordnet (virtuelle Adresse VA_LastUpdate = time(), aendert sich bei jedem
     * Poll), zaehlt deren Alter.
     */
    private function ageVia(string $prop, string $aliveProp): ?float
    {
        $alive = $this->age($aliveProp);
        return $alive !== null ? $alive : $this->age($prop);
    }

    private function setIfChanged(string $ident, $value): void
    {
        if ($this->GetValue($ident) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    /**
     * Feste Position der Settings-Variablen (Entscheidung 17.12.2026). Je Funktion ein Block mit gleichem Aufbau:
     * +0 Mode, +1..+4 Allgemein (WbDis Start/Stop), +5..+8 MANUELL, +9 Hysterese, +10.. Stufen (SOC, W je Stufe).
     * Reserve_SOC 10, MinChg 100, MinDis 150, LimChg 200, LimDis 250, WbDis 300, Peak 400, Status ab 600.
     */
    private function positionFor(string $ident): ?int
    {
        if ($ident === 'Reserve_SOC') {
            return 10;
        }
        $peak = ['Peak_Mode' => 0, 'Peak_TargetW' => 1, 'Peak_MarginW' => 2, 'Peak_DynTarget' => 3, 'Peak_WallboxMode' => 4,
            'Peak_ReserveSOC' => 5, 'Peak_ReserveW' => 6, 'Peak_Hyst' => 7];
        if (isset($peak[$ident])) {
            return 400 + $peak[$ident];
        }
        $base = ['MinChg' => 100, 'MinDis' => 150, 'LimChg' => 200, 'LimDis' => 250, 'WbDis' => 300];
        $p = strpos($ident, '_');
        if ($p === false || !isset($base[substr($ident, 0, $p)])) {
            return null;
        }
        $b = $base[substr($ident, 0, $p)];
        $rest = substr($ident, $p + 1);
        $fixed = ['Mode' => 0, 'StartW' => 1, 'StopDelaySec' => 2, 'Manual_W' => 5, 'Manual_TargetSOC' => 6, 'Manual_FloorSOC' => 6, 'Hyst' => 9];
        if (isset($fixed[$rest])) {
            return $b + $fixed[$rest];
        }
        if (preg_match('/^Stufe(\d)_(SOC|W)$/', $rest, $m)) {
            return $b + 10 + ((int)$m[1] - 1) * 2 + ($m[2] === 'W' ? 1 : 0);
        }
        return null;
    }

    private function profileFor(string $ident, string $type): string
    {
        if ($ident === 'WbDis_Mode') {
            return 'STORC.ModeWb';
        }
        if ($ident === 'MinChg_Mode' || $ident === 'MinDis_Mode') {
            return 'STORC.ModeOnce';
        }
        if (substr($ident, -5) === '_Hyst') {
            return 'STORC.Hyst';
        }
        $peak = ['Peak_TargetW' => 'STORC.WattGrid', 'Peak_DynTarget' => 'STORC.OnOff', 'Peak_WallboxMode' => 'STORC.PeakWb',
            'Peak_ReserveSOC' => 'STORC.Percent'];
        if (isset($peak[$ident])) {
            return $peak[$ident];
        }
        if (substr($ident, -5) === '_Mode') {
            return 'STORC.Mode';
        }
        if (substr($ident, -3) === 'Sec') {
            return 'STORC.Seconds';
        }
        if ($ident === 'Reserve_SOC' || substr($ident, -4) === '_SOC' || substr($ident, -9) === 'TargetSOC' || substr($ident, -8) === 'FloorSOC') {
            return 'STORC.Percent';
        }
        return $type === 'float' ? 'STORC.Watt' : '';
    }

    private function createProfiles(): void
    {
        if (!IPS_VariableProfileExists('STORC.Mode')) {
            IPS_CreateVariableProfile('STORC.Mode', 1);
            IPS_SetVariableProfileValues('STORC.Mode', 0, 2, 1);
            IPS_SetVariableProfileAssociation('STORC.Mode', 0, 'OFF', '', -1);
            IPS_SetVariableProfileAssociation('STORC.Mode', 1, 'AUTO', '', -1);
            IPS_SetVariableProfileAssociation('STORC.Mode', 2, 'MANUELL', '', -1);
        }
        if (!IPS_VariableProfileExists('STORC.Watt')) {
            IPS_CreateVariableProfile('STORC.Watt', 2);
            IPS_SetVariableProfileText('STORC.Watt', '', ' W');
            IPS_SetVariableProfileDigits('STORC.Watt', 0);
        }
        // Raster ab -50 in 50-W-Schritten: -50 = aus, 0 = sperren, dann 50, 100, ... (vorher ab -1 -> 99, 599 W)
        // Wird auch bei bestehendem Profil gesetzt, damit ein Modul-Update das Raster korrigiert.
        IPS_SetVariableProfileValues('STORC.Watt', -50, 9500, 50);
        if (!IPS_VariableProfileExists('STORC.ModeWb')) {
            IPS_CreateVariableProfile('STORC.ModeWb', 1);
            IPS_SetVariableProfileValues('STORC.ModeWb', 0, 3, 1);
            IPS_SetVariableProfileAssociation('STORC.ModeWb', 0, 'OFF', '', -1);
            IPS_SetVariableProfileAssociation('STORC.ModeWb', 1, 'AUTO', '', -1);
            IPS_SetVariableProfileAssociation('STORC.ModeWb', 2, 'MANUELL', '', -1);
            IPS_SetVariableProfileAssociation('STORC.ModeWb', 3, 'DYNAMISCH', '', -1);
        }
        if (!IPS_VariableProfileExists('STORC.ModeOnce')) {   // Min Battery Charge / Discharge
            IPS_CreateVariableProfile('STORC.ModeOnce', 1);
            IPS_SetVariableProfileValues('STORC.ModeOnce', 0, 4, 1);
            IPS_SetVariableProfileAssociation('STORC.ModeOnce', 0, 'OFF', '', -1);
            IPS_SetVariableProfileAssociation('STORC.ModeOnce', 1, 'AUTO', '', -1);
            IPS_SetVariableProfileAssociation('STORC.ModeOnce', 2, 'MANUELL', '', -1);
            IPS_SetVariableProfileAssociation('STORC.ModeOnce', 3, 'AUTO-ONCE', '', -1);
            IPS_SetVariableProfileAssociation('STORC.ModeOnce', 4, 'MANUELL-ONCE', '', -1);
        }
        if (!IPS_VariableProfileExists('STORC.Hyst')) {   // SOC-Hysterese je Funktion, -1 = globale SocHyst
            IPS_CreateVariableProfile('STORC.Hyst', 2);
            IPS_SetVariableProfileText('STORC.Hyst', '', ' %');
            IPS_SetVariableProfileDigits('STORC.Hyst', 1);
        }
        // Suffix "%": Symcon zeigt den Wert als (Wert - Min) * 100 / (Max - Min) an. Nur mit Min 0 / Max 100
        // entspricht die Anzeige dem Wert (vorher -1..20: 9,5 wurde als 50 % angezeigt). Min/Max begrenzen
        // den Wert nicht, -1 (global) bleibt eingebbar. Auch bei bestehendem Profil setzen (Korrektur 17.12.2026).
        IPS_SetVariableProfileValues('STORC.Hyst', 0, 100, 0.5);
        if (!IPS_VariableProfileExists('STORC.Seconds')) {
            IPS_CreateVariableProfile('STORC.Seconds', 1);
            IPS_SetVariableProfileText('STORC.Seconds', '', ' s');
            IPS_SetVariableProfileValues('STORC.Seconds', 0, 1800, 30);
        }
        if (!IPS_VariableProfileExists('STORC.WattGrid')) {   // Netzbezug bis Hausanschluss 3 x 25 A
            IPS_CreateVariableProfile('STORC.WattGrid', 2);
            IPS_SetVariableProfileText('STORC.WattGrid', '', ' W');
            IPS_SetVariableProfileDigits('STORC.WattGrid', 0);
            IPS_SetVariableProfileValues('STORC.WattGrid', 0, 17000, 100);
        }
        if (!IPS_VariableProfileExists('STORC.OnOff')) {
            IPS_CreateVariableProfile('STORC.OnOff', 1);
            IPS_SetVariableProfileValues('STORC.OnOff', 0, 1, 1);
            IPS_SetVariableProfileAssociation('STORC.OnOff', 0, 'Aus', '', -1);
            IPS_SetVariableProfileAssociation('STORC.OnOff', 1, 'Ein', '', -1);
        }
        if (!IPS_VariableProfileExists('STORC.PeakWb')) {
            IPS_CreateVariableProfile('STORC.PeakWb', 1);
            IPS_SetVariableProfileValues('STORC.PeakWb', 0, 1, 1);
            IPS_SetVariableProfileAssociation('STORC.PeakWb', 0, 'Wallbox ausnehmen', '', -1);
            IPS_SetVariableProfileAssociation('STORC.PeakWb', 1, 'Batterie deckt', '', -1);
        }
        if (!IPS_VariableProfileExists('STORC.Percent')) {
            IPS_CreateVariableProfile('STORC.Percent', 1);
            IPS_SetVariableProfileText('STORC.Percent', '', ' %');
            IPS_SetVariableProfileValues('STORC.Percent', 0, 100, 1);
        }
    }
}
