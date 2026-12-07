<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/Report/EnergyReport.php';

/**
 * Energy Report: Modul-Huelle um StorrEnergyReport. Liest nur, schreibt nie auf den GEN24.
 * Takt wie der Storage Controller: Trigger auf LastUpdate des MASTER Grid Smart Meter, Timer als Ersatz.
 */
class EnergyReport extends IPSModule
{
    private const PERIODS = ['Session' => 's', 'Month' => 'm', 'Year' => 'y', 'Total' => 't'];
    private const PARTS = ['kWh' => 'kwh', 'PV_kWh' => 'pv', 'Batt_kWh' => 'batt', 'Grid_kWh' => 'grid', 'Cost' => 'cost'];
    private const SAVE_SEC = 60;   // Zustand spaetestens alle 60 s dauerhaft sichern

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyBoolean('Enabled', true);
        foreach (['TriggerVar', 'GridImportVar', 'GridSourceVar', 'BatteryPowerVar', 'MpptAliveVar', 'WallboxPowerVar',
                     'PriceEnergyVar', 'PriceGridFeeVar', 'PriceLeviesVar', 'FeedInVar'] as $p) {
            $this->RegisterPropertyInteger($p, 0);
        }
        $this->RegisterPropertyFloat('FeedInCt', 0.0);
        $this->RegisterPropertyInteger('GridMaxAgeSec', 15);
        $this->RegisterPropertyInteger('WallboxMaxAgeSec', 30);
        $this->RegisterPropertyFloat('WbStartW', 1000);
        $this->RegisterPropertyInteger('WbStopDelaySec', 300);
        $this->RegisterPropertyInteger('HistoryCount', 20);
        $this->RegisterPropertyFloat('PeakThresholdKW', 10);
        $this->RegisterPropertyFloat('PeakPriceLow', 2.57);
        $this->RegisterPropertyFloat('PeakPriceHigh', 3.86);
        $this->RegisterPropertyFloat('PeakMinKW', 2);
        $this->RegisterPropertyInteger('CycleSec', 10);
        $this->RegisterPropertyInteger('DebugLevel', 1);   // 0 Aus, 1 Ereignisse, 2 Zyklus
        $this->RegisterAttributeString('State', '{}');
        $this->RegisterTimer('Cycle', 0, 'STORR_TimerCycle($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->createProfiles();

        $this->RegisterVariableFloat('Peak_Current_W', 'Peak Current Quarter W', 'STORR.Watt', 10);
        $this->RegisterVariableFloat('Peak_LastQuarter_W', 'Peak Last Quarter W', 'STORR.Watt', 20);
        $this->RegisterVariableFloat('Peak_MonthMax_W', 'Peak Month Max W', 'STORR.Watt', 30);
        $this->RegisterVariableInteger('Peak_MonthMax_Time', 'Peak Month Max Time', '~UnixTimestamp', 40);
        $this->RegisterVariableFloat('Peak_MonthCost', 'Peak Month Cost', 'STORR.Euro', 50);
        $this->RegisterVariableFloat('Peak_PrevMonthMax_W', 'Peak Previous Month Max W', 'STORR.Watt', 60);
        $this->RegisterVariableFloat('Peak_PrevMonthCost', 'Peak Previous Month Cost', 'STORR.Euro', 70);

        $this->RegisterVariableBoolean('WB_Charging', 'Wallbox Charging', '', 100);
        $pos = 110;
        foreach (self::PERIODS as $p => $k) {
            foreach (self::PARTS as $part => $key) {
                $this->RegisterVariableFloat('WB_' . $p . '_' . $part, 'Wallbox ' . $p . ' ' . str_replace('_', ' ', $part),
                    $part === 'Cost' ? 'STORR.Euro' : 'STORR.kWh', $pos++);
            }
            $pos += 5;
        }
        $this->RegisterVariableString('WB_LastSession', 'Wallbox Last Session', '', 200);
        $this->RegisterVariableString('WB_History', 'Wallbox History', '~HTMLBox', 210);
        $this->RegisterVariableString('Warnings', 'Warnings', '', 300);

        foreach ($this->GetMessageList() as $senderId => $messages) {
            $this->UnregisterMessage($senderId, VM_UPDATE);
        }
        $trigger = $this->triggerVar();
        if ($trigger > 0) {
            $this->RegisterMessage($trigger, VM_UPDATE);
        }
        $this->SetTimerInterval('Cycle', $this->ReadPropertyBoolean('Enabled') ? $this->ReadPropertyInteger('CycleSec') * 1000 : 0);
        if (!$this->ReadPropertyBoolean('Enabled')) {
            $this->saveState($this->loadState());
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

    /** Timer-Ersatz: laeuft nur, wenn der Trigger seit CycleSec ausblieb. */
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
        $sem = 'STORR_Cycle_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 0)) {
            return;
        }
        try {
            $this->SetBuffer('LastCycle', (string)microtime(true));
            $this->doCycle(time());
        } catch (Throwable $e) {
            $this->setIfChanged('Warnings', 'Ausnahme: ' . $e->getMessage());
            $this->LogMessage('Energy Report, Ausnahme im Zyklus: ' . $e->getMessage(), KL_ERROR);
        } finally {
            IPS_SemaphoreLeave($sem);
        }
    }

    // ------------------------------------------------------------------

    private function doCycle(int $now): void
    {
        $report = $this->report();
        $state = $this->loadState();
        $warn = [];
        $in = $this->readInputs($now, $warn);
        $events = $report->step($in, $state);

        foreach ($events as $e) {
            $this->dbg(1, $e[0], $e[1]);
        }
        $this->dbg(2, 'Cycle', sprintf('Bezug %s | Batterie %s | Wallbox %s | Netz %s ct, Einsp. %s ct | Viertelstunde %s',
            StorrEnergyReport::fmtW($in['import']), StorrEnergyReport::fmtW($in['battery']), StorrEnergyReport::fmtW($in['wallbox']),
            round($in['gridCt'], 2), round($in['feedInCt'], 2), StorrEnergyReport::fmtW($report->currentQuarterW($state))));

        // Viertelstunden
        $this->setIfChanged('Peak_Current_W', round((float)$report->currentQuarterW($state)));
        if (isset($state['lastQ'])) {
            $this->setIfChanged('Peak_LastQuarter_W', round((float)$state['lastQ']['w']));
        }
        $max = $state['max'] ?? null;
        $this->setIfChanged('Peak_MonthMax_W', $max === null ? 0.0 : round($max['w']));
        $this->setIfChanged('Peak_MonthMax_Time', $max === null ? 0 : (int)$max['start']);
        $this->setIfChanged('Peak_MonthCost', $report->peakCost($max === null ? null : $max['w']));
        $prev = $state['prevMax'] ?? null;
        if (isset($state['prevMonth'])) {
            $this->setIfChanged('Peak_PrevMonthMax_W', $prev === null ? 0.0 : round($prev['w']));
            $this->setIfChanged('Peak_PrevMonthCost', $report->peakCost($prev === null ? null : $prev['w']));
        }

        // Wallbox
        $this->setIfChanged('WB_Charging', !empty($state['wb']['chg']));
        foreach (self::PERIODS as $p => $k) {
            $sums = StorrEnergyReport::sums($state, $k, $now);
            foreach (self::PARTS as $part => $key) {
                $this->setIfChanged('WB_' . $p . '_' . $part, round((float)$sums[$key], $key === 'cost' ? 2 : 3));
            }
        }
        if (isset($state['lastSess'])) {
            $l = $state['lastSess'];
            $this->setIfChanged('WB_LastSession', sprintf('%s %s-%s: %s kWh (PV %s, Batterie %s, Netz %s), %s EUR',
                date('d.m.Y', $l['start']), date('H:i', $l['start']), date('H:i', $l['end']),
                $this->num($l['kwh']), $this->num($l['pv']), $this->num($l['batt']), $this->num($l['grid']), number_format($l['cost'], 2, ',', '')));
        }
        $this->setIfChanged('WB_History', StorrEnergyReport::historyHtml($state));
        $this->setIfChanged('Warnings', implode(' | ', $warn));

        $this->SetBuffer('State', json_encode($state));
        if ($events !== [] || $now - (int)$this->GetBuffer('LastSave') >= self::SAVE_SEC) {
            $this->saveState($state);
            $this->SetBuffer('LastSave', (string)$now);
        }
    }

    private function readInputs(int $now, array &$warn): array
    {
        $gridMax = (float)$this->ReadPropertyInteger('GridMaxAgeSec');
        $import = null;
        if ($this->varId('GridImportVar') === 0) {
            $warn[] = 'Netzbezug nicht zugeordnet';
        } else {
            $src = $this->val('GridSourceVar');
            $age = $this->age('GridImportVar');
            if ($src !== null && (int)$src === 0) {
                $warn[] = 'Netzdaten: keine gueltige Quelle (Source = 0)';
            } elseif ($age !== null && $age > $gridMax) {
                $warn[] = 'Netzbezug veraltet (' . round($age) . ' s)';
            } else {
                $import = $this->val('GridImportVar');
            }
        }
        $battery = null;
        $bAge = $this->ageVia('BatteryPowerVar', 'MpptAliveVar');
        if ($this->varId('BatteryPowerVar') > 0 && ($bAge === null || $bAge <= $gridMax)) {
            $battery = $this->val('BatteryPowerVar');
        }
        $wallbox = null;
        if ($this->varId('WallboxPowerVar') === 0) {
            $warn[] = 'Wallbox-Leistung nicht zugeordnet';
        } else {
            $wAge = $this->age('WallboxPowerVar');
            if ($wAge !== null && $wAge > $this->ReadPropertyInteger('WallboxMaxAgeSec')) {
                $warn[] = 'Wallbox-Leistung veraltet (' . round($wAge) . ' s)';
            } else {
                $wallbox = $this->val('WallboxPowerVar');
            }
        }
        $gridCt = 0.0;
        foreach (['PriceEnergyVar', 'PriceGridFeeVar', 'PriceLeviesVar'] as $p) {
            $gridCt += (float)($this->val($p) ?? 0.0);
        }
        $feedIn = $this->varId('FeedInVar') > 0 ? (float)$this->val('FeedInVar') : $this->ReadPropertyFloat('FeedInCt');
        return ['now' => $now, 'import' => $import, 'battery' => $battery, 'wallbox' => $wallbox, 'gridCt' => $gridCt, 'feedInCt' => $feedIn];
    }

    private function report(): StorrEnergyReport
    {
        return new StorrEnergyReport([
            'startW' => $this->ReadPropertyFloat('WbStartW'),
            'stopDelaySec' => $this->ReadPropertyInteger('WbStopDelaySec'),
            'historyCount' => $this->ReadPropertyInteger('HistoryCount'),
            'peakThresholdKW' => $this->ReadPropertyFloat('PeakThresholdKW'),
            'peakPriceLow' => $this->ReadPropertyFloat('PeakPriceLow'),
            'peakPriceHigh' => $this->ReadPropertyFloat('PeakPriceHigh'),
            'peakMinKW' => $this->ReadPropertyFloat('PeakMinKW'),
        ]);
    }

    /** Laufender Zustand im Puffer, dauerhaft im Attribut (bei Ereignissen und alle 60 s). */
    private function loadState(): array
    {
        $buf = $this->GetBuffer('State');
        $s = json_decode($buf !== '' ? $buf : $this->ReadAttributeString('State'), true);
        return is_array($s) ? $s : [];
    }

    private function saveState(array $state): void
    {
        $this->WriteAttributeString('State', json_encode($state));
    }

    private function triggerVar(): int
    {
        foreach (['TriggerVar', 'GridImportVar'] as $p) {
            $id = $this->varId($p);
            if ($id > 0) {
                return $id;
            }
        }
        return 0;
    }

    private function createProfiles(): void
    {
        $defs = [['STORR.Watt', 0, ' W'], ['STORR.kWh', 3, ' kWh'], ['STORR.Euro', 2, ' €']];
        foreach ($defs as $d) {
            if (!IPS_VariableProfileExists($d[0])) {
                IPS_CreateVariableProfile($d[0], 2);
                IPS_SetVariableProfileDigits($d[0], $d[1]);
                IPS_SetVariableProfileText($d[0], '', $d[2]);
            }
        }
    }

    private function dbg(int $level, string $cat, string $msg): void
    {
        if ((int)$this->ReadPropertyInteger('DebugLevel') >= $level) {
            $this->SendDebug($cat, $msg, 0);
        }
    }

    private function num(float $v): string
    {
        return number_format($v, 2, ',', '');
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
}
