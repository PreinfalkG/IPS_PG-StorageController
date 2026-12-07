<?php

declare(strict_types=1);

/**
 * Mock-Test des Moduls EnergyReport gegen einen minimalen IPS-Ersatz.
 * Ersetzt keinen Test in echtem IP-Symcon, faengt aber Programmierfehler ab.
 * Die Zeit wird ueber doCycle($now) vorgegeben (Reflection), die Eingaenge sind immer frisch.
 */
date_default_timezone_set('Europe/Vienna');
define('VM_UPDATE', 10603);
define('KL_ERROR', 10205);

$W = ['vars' => [], 'profiles' => []];
function wvar(int $id, $v, ?int $updated = null): void
{
    global $W;
    $W['vars'][$id] = ['v' => $v, 'u' => $updated ?? time()];
}
function IPS_VariableExists($id) { global $W; return isset($W['vars'][$id]); }
function GetValue($id) { global $W; return $W['vars'][$id]['v']; }
function IPS_GetVariable($id) { global $W; return ['VariableUpdated' => $W['vars'][$id]['u']]; }
function IPS_SemaphoreEnter($n, $ms) { return true; }
function IPS_SemaphoreLeave($n) { return true; }
function IPS_VariableProfileExists($n) { global $W; return isset($W['profiles'][$n]); }
function IPS_CreateVariableProfile($n, $t) { global $W; $W['profiles'][$n] = $t; }
function IPS_SetVariableProfileText($n, $a, $b) { }
function IPS_SetVariableProfileDigits($n, $d) { }

class IPSModule
{
    public $InstanceID = 43;
    public $props = [];
    public $attrs = [];
    public $vars = [];
    public $profilesOf = [];
    public $buffers = [];
    public $debug = [];
    public $log = [];
    public $messages = [];
    public $timer = [];

    public function Create() {}
    public function ApplyChanges() {}
    public function RegisterPropertyBoolean($n, $d) { $this->props[$n] = $this->props[$n] ?? $d; }
    public function RegisterPropertyInteger($n, $d) { $this->props[$n] = $this->props[$n] ?? $d; }
    public function RegisterPropertyFloat($n, $d) { $this->props[$n] = $this->props[$n] ?? $d; }
    public function ReadPropertyBoolean($n) { return (bool)$this->props[$n]; }
    public function ReadPropertyInteger($n) { return (int)$this->props[$n]; }
    public function ReadPropertyFloat($n) { return (float)$this->props[$n]; }
    public function RegisterAttributeString($n, $d) { $this->attrs[$n] = $this->attrs[$n] ?? $d; }
    public function ReadAttributeString($n) { return $this->attrs[$n]; }
    public function WriteAttributeString($n, $v) { $this->attrs[$n] = $v; }
    public function RegisterTimer($n, $i, $s) { $this->timer[$n] = $i; }
    public function SetTimerInterval($n, $i) { $this->timer[$n] = $i; }
    public function RegisterVariableInteger($i, $n, $p = '', $pos = 0) { $this->reg($i, 0, $p); }
    public function RegisterVariableFloat($i, $n, $p = '', $pos = 0) { $this->reg($i, 0.0, $p); }
    public function RegisterVariableBoolean($i, $n, $p = '', $pos = 0) { $this->reg($i, false, $p); }
    public function RegisterVariableString($i, $n, $p = '', $pos = 0) { $this->reg($i, '', $p); }
    private function reg($i, $d, $p) { $this->vars[$i] = $this->vars[$i] ?? $d; $this->profilesOf[$i] = $p; }
    public function SetValue($i, $v) { $this->vars[$i] = $v; }
    public function GetValue($i) { return $this->vars[$i]; }
    public function RegisterMessage($s, $m) { $this->messages[$s] = $m; }
    public function UnregisterMessage($s, $m) { unset($this->messages[$s]); }
    public function GetMessageList() { return $this->messages; }
    public function SetBuffer($n, $v) { $this->buffers[$n] = $v; }
    public function GetBuffer($n) { return $this->buffers[$n] ?? ''; }
    public function SendDebug($a, $b, $c) { $this->debug[] = "$a: $b"; }
    public function LogMessage($msg, $type) { $this->log[] = "$type: $msg"; }
}

require_once __DIR__ . '/../EnergyReport/module.php';

$fail = 0;
$count = 0;
function check(bool $c, string $m): void
{
    global $fail, $count;
    $count++;
    if (!$c) {
        $fail++;
        echo "FAIL: $m\n";
    }
}
function near($a, float $b, float $eps = 0.01): bool
{
    return is_numeric($a) && abs((float)$a - $b) <= $eps;
}
// IDs: Import 200, Source 201, Trigger 202, Batterie 203, Alive 204, Wallbox 205, Preise 206-208, Einspeisung 209
function world(): void
{
    global $W;
    $W['vars'] = [];
    wvar(200, 0.0);
    wvar(201, 1);
    wvar(202, time());
    wvar(203, 0.0);
    wvar(204, time());
    wvar(205, 0.0);
    wvar(206, 14.0);   // Energie
    wvar(207, 10.0);   // Netzentgelte
    wvar(208, 6.0);    // Abgaben -> 30 ct
    wvar(209, 8.0);    // Einspeiseverguetung
}
function newReport(array $over = []): EnergyReport
{
    $m = new EnergyReport();
    $m->props = array_merge(['GridImportVar' => 200, 'GridSourceVar' => 201, 'TriggerVar' => 202, 'BatteryPowerVar' => 203,
        'MpptAliveVar' => 204, 'WallboxPowerVar' => 205, 'PriceEnergyVar' => 206, 'PriceGridFeeVar' => 207,
        'PriceLeviesVar' => 208, 'FeedInVar' => 209], $over);
    $m->Create();
    $m->ApplyChanges();
    return $m;
}
$cyc = new ReflectionMethod(EnergyReport::class, 'doCycle');
$cyc->setAccessible(true);
/** Takte alle 5 s von $from bis $to mit gesetzten Eingaengen */
function run(EnergyReport $m, int $from, int $to, array $set): void
{
    global $cyc;
    foreach ($set as $id => $v) {
        wvar($id, $v);
    }
    for ($t = $from; $t <= $to; $t += 5) {
        $cyc->invoke($m, $t);
    }
}

// ---- a) Anlegen ----
world();
$m = newReport();
check(count($m->vars) === 31,'a) Variablenanzahl ' . count($m->vars));
check($m->profilesOf['WB_Month_Cost'] === 'STORR.Euro' && $m->profilesOf['WB_Total_PV_kWh'] === 'STORR.kWh'
    && $m->profilesOf['Peak_MonthMax_W'] === 'STORR.Watt' && $m->profilesOf['WB_History'] === '~HTMLBox', 'a) Profile');
check(isset($W['profiles']['STORR.Watt'], $W['profiles']['STORR.kWh'], $W['profiles']['STORR.Euro']), 'a) eigene Profile angelegt');
check(isset($m->messages[202]) && $m->timer['Cycle'] === 10000, 'a) Trigger auf LastUpdate, Timer 10 s');

// ---- b) Viertelstunde und Monatsmaximum ----
$T0 = mktime(10, 0, 0, 12, 7, 2026);
run($m, $T0, $T0 + 900, [200 => 4000.0]);
check(near($m->vars['Peak_LastQuarter_W'], 4000.0, 1) && near($m->vars['Peak_MonthMax_W'], 4000.0, 1), 'b) Viertelstunde 4000 W, Monatsmaximum');
check($m->vars['Peak_MonthMax_Time'] === $T0, 'b) Zeitpunkt des Maximums 10:00');
check(near($m->vars['Peak_MonthCost'], 10.28), 'b) Leistungspreis 4 kW x 2,57 = 10,28 EUR (' . $m->vars['Peak_MonthCost'] . ')');
run($m, $T0 + 905, $T0 + 1000, [200 => 1000.0]);
check(near($m->vars['Peak_Current_W'], 1000.0, 1) && near($m->vars['Peak_MonthMax_W'], 4000.0, 1), 'b) laufende Viertelstunde 1000 W, Maximum bleibt');
check(count(preg_grep('/^Maximum: Neues Monatsmaximum 4000 W/', $m->debug)) === 1, 'b) Debug-Ereignis Maximum');
check($m->vars['Warnings'] === '', 'b) keine Warnung (' . $m->vars['Warnings'] . ')');

// ---- c) Wallbox-Ladung ----
$W0 = mktime(18, 0, 0, 12, 7, 2026);
run($m, $W0 - 5, $W0 - 5, [205 => 0.0]);   // Vortakt ohne Ladung (sonst zaehlt die Luecke seit 10:16 mit)
run($m, $W0, $W0 + 3600, [205 => 11000.0, 200 => 8000.0, 203 => -2000.0]);
check($m->vars['WB_Charging'] === true, 'c) Ladung erkannt');
check(near($m->vars['WB_Session_kWh'], 11.0, 0.05) && near($m->vars['WB_Session_Grid_kWh'], 8.0, 0.05) && near($m->vars['WB_Session_Batt_kWh'], 2.0, 0.02)
    && near($m->vars['WB_Session_PV_kWh'], 1.0, 0.02), 'c) laufende Ladung 11 kWh = Netz 8 + Batterie 2 + PV 1');
check(near($m->vars['WB_Session_Cost'], 2.64, 0.02), 'c) Kosten 2,64 EUR (' . $m->vars['WB_Session_Cost'] . ')');
check(near($m->vars['WB_Month_kWh'], $m->vars['WB_Session_kWh'], 0.002), 'c) Monat laeuft mit');
run($m, $W0 + 3605, $W0 + 3610 + 300, [205 => 0.0, 200 => 300.0, 203 => 0.0]);
check($m->vars['WB_Charging'] === false && $m->vars['WB_Session_kWh'] === 0.0, 'c) Ladung nach 300 s beendet');
check(strpos($m->vars['WB_LastSession'], '07.12.2026 18:00-19:00: 11,') === 0, 'c) letzte Ladung (' . $m->vars['WB_LastSession'] . ')');
check(substr_count($m->vars['WB_History'], '<tr>') === 2, 'c) HTML-Liste mit einer Ladung');
check(near($m->vars['WB_Total_kWh'], $m->vars['WB_Month_kWh'], 0.001) && near($m->vars['WB_Year_Cost'], $m->vars['WB_Total_Cost'], 0.001), 'c) Summen Monat/Jahr/Gesamt');
check(count(preg_grep('/^Wallbox: Ladung beendet: 11,/', $m->debug)) === 1, 'c) Debug-Ereignis Ladung beendet');

// ---- d) Zustand ueberlebt Neustart (Attribut) ----
$attr = $m->attrs['State'];
$m2 = new EnergyReport();
$m2->props = $m->props;
$m2->attrs = ['State' => $attr];
$m2->Create();
$m2->ApplyChanges();
run($m2, $W0 + 4000, $W0 + 4000, []);
check(near($m2->vars['WB_Total_kWh'], $m->vars['WB_Total_kWh'], 0.001) && near($m2->vars['Peak_MonthMax_W'], 8000.0, 1),
    'd) nach Neustart: Summen und Maximum aus dem Attribut');

// ---- e) Warnungen und ungueltige Daten ----
wvar(201, 0);   // Source 0
run($m, $W0 + 5000, $W0 + 5005, []);
check(strpos($m->vars['Warnings'], 'Source = 0') !== false, 'e) Warnung bei Source = 0');
wvar(201, 1);
wvar(205, 0.0, time() - 120);
run($m, $W0 + 5010, $W0 + 5010, []);
check(strpos($m->vars['Warnings'], 'Wallbox-Leistung veraltet') !== false, 'e) Warnung bei veralteter Wallbox-Leistung');
$m3 = newReport(['WallboxPowerVar' => 0, 'GridImportVar' => 0, 'TriggerVar' => 0]);
run($m3, $T0, $T0 + 10, []);
check(strpos($m3->vars['Warnings'], 'Netzbezug nicht zugeordnet') !== false && strpos($m3->vars['Warnings'], 'Wallbox-Leistung nicht zugeordnet') !== false
    && $m3->messages === [], 'e) ohne Zuordnung: Warnungen, kein Trigger');

// ---- f) Einspeiseverguetung als fester Wert ----
world();
$m4 = newReport(['FeedInVar' => 0, 'FeedInCt' => 10.0]);
run($m4, $W0, $W0 + 3600, [205 => 3600.0, 200 => 0.0, 203 => 0.0]);
check(near($m4->vars['WB_Session_PV_kWh'], 3.6, 0.02) && near($m4->vars['WB_Session_Cost'], 0.36, 0.01), 'f) 3,6 kWh PV x 10 ct = 0,36 EUR');

echo "\n$count Pruefungen, $fail fehlgeschlagen\n";
exit($fail === 0 ? 0 : 1);
