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
                     'StorageAliveVar', 'MpptAliveVar'] as $p) {
            $this->RegisterPropertyInteger($p, 0);
        }
        $this->RegisterPropertyInteger('Steps', 3);
        $this->RegisterPropertyFloat('MaxChargeW', 9500);
        $this->RegisterPropertyFloat('MaxDischargeW', 9500);
        $this->RegisterPropertyFloat('FallbackW', 50);
        $this->RegisterPropertyFloat('SocHyst', 1.0);
        $this->RegisterPropertyInteger('SocMaxAgeSec', 15);
        $this->RegisterPropertyInteger('GridMaxAgeSec', 15);
        $this->RegisterPropertyInteger('HeartbeatSec', 300);
        $this->RegisterPropertyInteger('RvrtSec', 900);
        $this->RegisterPropertyFloat('MaxExportW', 12400);
        $this->RegisterPropertyFloat('ExportMarginW', 500);
        $this->RegisterPropertyInteger('CycleSec', 10);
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

        // Settings-Variablen aus dem Schema der Funktionen
        $pos = 10;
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
            if ($type === 'int') {
                $this->RegisterVariableInteger($ident, $name, $profile, $pos++);
            } else {
                $this->RegisterVariableFloat($ident, $name, $profile, $pos++);
            }
            $this->EnableAction($ident);
            if ($isNew) {
                $this->SetValue($ident, $default);
            }
        }
        // Status-Variablen
        $this->RegisterVariableString('State', 'State', '', 500);
        $this->RegisterVariableString('Decision_Reason', 'Decision Reason', '', 510);
        $this->RegisterVariableString('Warnings', 'Warnings', '', 520);
        $this->RegisterVariableString('WouldWrite', 'Would Write', '', 530);
        $this->RegisterVariableInteger('Target_Mod', 'Target Mod', '', 540);
        $this->RegisterVariableFloat('Target_InWRte_W', 'Target InWRte W', 'STORC.Watt', 550);
        $this->RegisterVariableFloat('Target_OutWRte_W', 'Target OutWRte W', 'STORC.Watt', 560);
        $this->RegisterVariableInteger('Last_Write', 'Last Write', '~UnixTimestamp', 570);
        $this->RegisterVariableInteger('Write_OK_Cnt', 'Write OK Cnt', '', 580);
        $this->RegisterVariableInteger('Write_Err_Cnt', 'Write Err Cnt', '', 590);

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
            $this->SendDebug('Cycle', 'Ausnahme: ' . $e->getMessage(), 0);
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
            if (!empty($writes)) {
                if ($since < self::SETTLE_SEC) {
                    $writes = [];   // auf Readback warten
                } else {
                    $retries = $this->ReadAttributeInteger('Retries') + 1;
                    $this->WriteAttributeInteger('Retries', $retries);
                    if ($retries >= self::MAX_RETRIES) {
                        $this->WriteAttributeBoolean('Blocked', true);
                    }
                }
            } else {
                $this->WriteAttributeInteger('Retries', 0);
            }
        } else {
            $this->WriteAttributeInteger('Retries', 0);
        }
        if ($this->ReadAttributeBoolean('Blocked')) {
            $writes = [];
            $status = 'Fehler';
            $warnings[] = 'Register folgen dem Ziel nicht (3 Wiederholungen), Schreiben gesperrt. Ursache pruefen, dann Fehler zuruecksetzen';
        }

        if (!empty($writes)) {
            $this->execWrites($writes);
            $this->WriteAttributeString('Expect', json_encode(['final' => $res['final'], 'ts' => time()]));
            $this->WriteAttributeInteger('OwnedBits', $this->ReadAttributeInteger('OwnedBits') | $this->ownBits());
        }
        if ($props['forceAll']) {
            $this->WriteAttributeInteger('LastFull', time());
        }

        if ($this->gridSourceInvalid()) {
            $warnings[] = 'Netzdaten: MASTER Grid Smart Meter ohne gueltige Quelle (Source = 0)';
        }

        $t = $res['target'];
        $this->setIfChanged('State', $status);
        $this->setIfChanged('Decision_Reason', $res['log']);
        $this->setIfChanged('Warnings', implode(' | ', $warnings));
        $this->setIfChanged('Target_Mod', $t->mod);
        $this->setIfChanged('Target_InWRte_W', $t->inW === null ? -1.0 : (float)$t->inW);
        $this->setIfChanged('Target_OutWRte_W', $t->outW === null ? -1.0 : (float)$t->outW);
        $would = [];
        foreach ($res['wouldWrite'] as $w) {
            $would[] = $w[0] . '=' . $w[1];
        }
        $this->setIfChanged('WouldWrite', implode(', ', $would));
        $this->SendDebug('Cycle', $res['log'], 0);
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
        return $s;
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
        $this->execWrites($plan['writes']);
        $this->WriteAttributeString('Expect', '');
        $this->WriteAttributeInteger('OwnedBits', $this->ReadAttributeInteger('OwnedBits') & ~(($in ? 1 : 0) | ($out ? 2 : 0)));
        $this->SendDebug('Release', $why . ': ' . json_encode($plan['writes']), 0);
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
    private function execWrites(array $writes): void
    {
        $ok = 0;
        $err = 0;
        $n = count($writes);
        foreach ($writes as $i => $w) {
            $prop = self::REG_MAP[$w[0]] ?? null;
            $id = $prop === null ? 0 : $this->varId($prop);
            if ($id <= 0) {
                $err++;
                $this->SendDebug('Write', 'Register ' . $w[0] . ' nicht zugeordnet, uebersprungen', 0);
                continue;
            }
            try {
                $value = ($w[0] === 'mod' || $w[0] === 'rvrt') ? (int)$w[1] : (float)$w[1];
                $res = @RequestAction($id, $value);
                if ($res === false) {
                    $err++;
                } else {
                    $ok++;
                }
                $this->SendDebug('Write', $w[0] . ' = ' . $w[1], 0);
            } catch (Throwable $e) {
                $err++;
                $this->SendDebug('Write', $w[0] . ' Fehler: ' . $e->getMessage(), 0);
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

    private function profileFor(string $ident, string $type): string
    {
        if (substr($ident, -5) === '_Mode') {
            return 'STORC.Mode';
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
        if (!IPS_VariableProfileExists('STORC.Percent')) {
            IPS_CreateVariableProfile('STORC.Percent', 1);
            IPS_SetVariableProfileText('STORC.Percent', '', ' %');
            IPS_SetVariableProfileValues('STORC.Percent', 0, 100, 1);
        }
    }
}
