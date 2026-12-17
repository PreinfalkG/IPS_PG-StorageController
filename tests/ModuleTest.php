<?php

declare(strict_types=1);

/**
 * Mock-Test des Moduls: prueft module.php gegen einen minimalen IPS-Ersatz und den GEN24-Simulator.
 * Er ersetzt keinen Test in echtem IP-Symcon (API-Semantik der Konsole), faengt aber Programmierfehler ab.
 */
define('VM_UPDATE', 10603);
define('KL_ERROR', 10205);
require_once __DIR__ . '/Gen24Sim.php';

$W = ['vars' => [], 'sim' => new Gen24Sim(), 'deadDevice' => false, 'writeLog' => [], 'profiles' => []];

function wvar(int $id, $v, ?int $updated = null): void
{
    global $W;
    $W['vars'][$id] = ['v' => $v, 'u' => $updated ?? time()];
}
function IPS_VariableExists($id) { global $W; return isset($W['vars'][$id]); }
function GetValue($id) { global $W; return $W['vars'][$id]['v']; }
function IPS_GetVariable($id) { global $W; return ['VariableUpdated' => $W['vars'][$id]['u']]; }
function IPS_GetName($id) { global $W; return $W['names'][$id] ?? ''; }
function IPS_SetName($id, $n) { global $W; $W['names'][$id] = $n; }
function IPS_SetPosition($id, $p) { global $W; $W['pos'][$id] = $p; }
function IPS_SemaphoreEnter($n, $ms) { return true; }
function IPS_SemaphoreLeave($n) { return true; }
function IPS_Sleep($ms) { }
function IPS_VariableProfileExists($n) { global $W; return isset($W['profiles'][$n]); }
function IPS_CreateVariableProfile($n, $t) { global $W; $W['profiles'][$n] = true; }
function IPS_SetVariableProfileValues($n, $a, $b, $c) { }
function IPS_SetVariableProfileText($n, $a, $b) { }
function IPS_SetVariableProfileDigits($n, $d) { }
function IPS_SetVariableProfileAssociation($n, $v, $nm, $i, $c) { }
const REGIDS = ['mod' => 110, 'in' => 111, 'out' => 112, 'chaGri' => 113, 'minRsv' => 114, 'rvrt' => 115];
function RequestAction($id, $value)
{
    global $W;
    $name = array_search($id, REGIDS, true);
    if ($name === false) {
        return false;
    }
    $W['writeLog'][] = $name . '=' . $value;
    if ($W['deadDevice']) {
        return true;   // Write angenommen, Register aendert sich aber nicht
    }
    $W['sim']->write($name, $value);   // wirft bei ungueltigem Fenster
    wvar($id, $value);
    return true;
}

class IPSModule
{
    public $InstanceID = 42;
    public $props = [];
    public $attrs = [];
    public $vars = [];
    public $buffers = [];
    public $debug = [];

    public function Create() {}
    public function ApplyChanges() {}
    public function RegisterPropertyBoolean($n, $d) { $this->props[$n] = $this->props[$n] ?? $d; }
    public function RegisterPropertyInteger($n, $d) { $this->props[$n] = $this->props[$n] ?? $d; }
    public function RegisterPropertyFloat($n, $d) { $this->props[$n] = $this->props[$n] ?? $d; }
    public function ReadPropertyBoolean($n) { return (bool)$this->props[$n]; }
    public function ReadPropertyInteger($n) { return (int)$this->props[$n]; }
    public function ReadPropertyFloat($n) { return (float)$this->props[$n]; }
    public function RegisterAttributeString($n, $d) { $this->attrs[$n] = $this->attrs[$n] ?? $d; }
    public function RegisterAttributeInteger($n, $d) { $this->attrs[$n] = $this->attrs[$n] ?? $d; }
    public function RegisterAttributeBoolean($n, $d) { $this->attrs[$n] = $this->attrs[$n] ?? $d; }
    public function ReadAttributeString($n) { return $this->attrs[$n]; }
    public function ReadAttributeInteger($n) { return $this->attrs[$n]; }
    public function ReadAttributeBoolean($n) { return $this->attrs[$n]; }
    public function WriteAttributeString($n, $v) { $this->attrs[$n] = $v; }
    public function WriteAttributeInteger($n, $v) { $this->attrs[$n] = $v; }
    public function WriteAttributeBoolean($n, $v) { $this->attrs[$n] = $v; }
    public function RegisterTimer($n, $i, $s) {}
    public function SetTimerInterval($n, $i) {}
    // Wie IPS: Name nur beim Anlegen setzen, bei bestehender Variable bleibt er
    // Wie IPS: Position nur beim Anlegen setzen
    public function RegisterVariableInteger($i, $n, $p = '', $pos = 0) { $this->regVar($i, $n, 0, $pos); }
    public function RegisterVariableFloat($i, $n, $p = '', $pos = 0) { $this->regVar($i, $n, 0.0, $pos); }
    public function RegisterVariableBoolean($i, $n, $p = '', $pos = 0) { $this->regVar($i, $n, false, $pos); }
    public function RegisterVariableString($i, $n, $p = '', $pos = 0) { $this->regVar($i, $n, '', $pos); }
    private function regVar($i, $n, $d, $pos)
    {
        global $W;
        if (!array_key_exists($i, $this->vars)) {
            $this->vars[$i] = $d;
            $W['names'][$this->GetIDForIdent($i)] = $n;
            $W['pos'][$this->GetIDForIdent($i)] = $pos;
        }
    }
    public function GetIDForIdent($i) { return array_key_exists($i, $this->vars) ? 1000 + array_search($i, array_keys($this->vars)) : false; }
    public function EnableAction($i) {}
    public function SetValue($i, $v) { $this->vars[$i] = $v; }
    public function GetValue($i) { return $this->vars[$i]; }
    public function RegisterMessage($s, $m) {}
    public function UnregisterMessage($s, $m) {}
    public function GetMessageList() { return []; }
    public function SetBuffer($n, $v) { $this->buffers[$n] = $v; }
    public function GetBuffer($n) { return $this->buffers[$n] ?? ''; }
    public $log = [];
    public function SendDebug($a, $b, $c) { $this->debug[] = "$a: $b"; }
    public function LogMessage($msg, $type) { $this->log[] = "$type: $msg"; }
}

require_once __DIR__ . '/../StorageController/module.php';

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
function resetWorld(): void
{
    global $W;
    $W['sim'] = new Gen24Sim();
    $W['sim']->r = ['mod' => 0, 'in' => 100.0, 'out' => 100.0, 'chaGri' => 1, 'minRsv' => 10.0, 'rvrt' => 0];
    $W['deadDevice'] = false;
    $W['writeLog'] = [];
    wvar(100, 50.0);       // SOC
    wvar(101, 20480.0);    // WChaMax
    wvar(102, 0.0);        // Batterieleistung
    wvar(103, 30.0);       // Netzbezug (Trigger)
    wvar(104, 0.0);        // Einspeisung
    wvar(105, 3000.0);     // PV
    wvar(106, time());     // LastUpdate (Trigger)
    wvar(107, 1);          // Source (1 = Linz-Netz MQTT)
    wvar(110, 0);
    wvar(111, 100.0);
    wvar(112, 100.0);
    wvar(113, 1);
    wvar(114, 10.0);
    wvar(115, 0);
}
function newModule(array $over = []): StorageController
{
    $m = new StorageController();
    $m->props = array_merge(['SocVar' => 100, 'WChaMaxVar' => 101, 'BatteryPowerVar' => 102, 'GridImportVar' => 103, 'GridExportVar' => 104, 'PvTotalVar' => 105,
        'TriggerVar' => 106, 'GridSourceVar' => 107,
        'RegMod' => 110, 'RegIn' => 111, 'RegOut' => 112, 'RegChaGri' => 113, 'RegMinRsv' => 114, 'RegRvrt' => 115], $over);
    $m->Create();
    $m->ApplyChanges();
    return $m;
}

// ---- a) Schema und Variablen ----
resetWorld();
$m = newModule();
check(array_key_exists('LimChg_Mode', $m->vars) && array_key_exists('MinDis_Manual_FloorSOC', $m->vars) && $m->vars['Reserve_SOC'] === 25, 'a) Settings-Variablen aus dem Schema angelegt, Reserve_SOC = 25');
check(count($m->vars) === 74, 'a) Variablenanzahl ' . count($m->vars));
check($m->vars['MinChg_Hyst'] === -1.0 && $m->vars['Peak_Hyst'] === -1.0 && $m->vars['WbDis_Hyst'] === -1.0, 'a) Hysterese je Funktion angelegt, Standard -1 (global)');
check(isset($W['profiles']['STORC.ModeOnce'], $W['profiles']['STORC.Hyst']), 'a) Profile STORC.ModeOnce und STORC.Hyst angelegt');
check($m->vars['Peak_TargetW'] === 5000.0 && $m->vars['Peak_Mode'] === 0 && $m->vars['Peak_Active'] === false, 'a) Peak-Settings und Status angelegt');
check(isset($W['profiles']['STORC.WattGrid'], $W['profiles']['STORC.OnOff'], $W['profiles']['STORC.PeakWb']), 'a) Profile WattGrid, OnOff, PeakWb angelegt');
check(array_key_exists('WbDis_StartW', $m->vars) && $m->vars['WbDis_StopDelaySec'] === 300 && $m->vars['Wallbox_Charging'] === false,
    'a) WbDis-Settings und Wallbox_Charging angelegt');
check(isset($W['profiles']['STORC.ModeWb'], $W['profiles']['STORC.Seconds']), 'a) Profile STORC.ModeWb und STORC.Seconds angelegt');

// ---- b) Beobachten: nichts schreiben ----
$m->SetValue('LimChg_Mode', 2);
$m->SetValue('LimChg_Manual_W', 3000.0);
$m->Cycle();
check($W['writeLog'] === [], 'b) Beobachten: keine Writes');
check($m->vars['State'] === 'Beobachten', 'b) State Beobachten (' . $m->vars['State'] . ')');
check(strpos($m->vars['WouldWrite'], 'in=14.65') !== false, 'b) WouldWrite zeigt in=14.65 (' . $m->vars['WouldWrite'] . ')');

// ---- c) Live: schreiben ----
$m = newModule(['OwnInSide' => true, 'OwnOutSide' => true]);
$m->SetValue('LimChg_Mode', 2);
$m->SetValue('LimChg_Manual_W', 3000.0);
$m->Cycle();
check($W['sim']->r['mod'] === 1 && abs($W['sim']->r['in'] - 14.65) < 0.01, 'c) Live: Mod 1, InWRte 14.65 %');
check($W['sim']->r['rvrt'] === 900 && abs($W['sim']->r['minRsv'] - 25.0) < 0.01, 'c) Watchdog 900 s und Reserve 25 % geschrieben');
check($m->vars['State'] === 'OK' && $m->vars['Write_OK_Cnt'] >= 4, 'c) State OK, Writes gezaehlt (' . $m->vars['Write_OK_Cnt'] . ')');
check($W['writeLog'][0] !== 'mod=1', 'c) Reihenfolge: Raten/Watchdog vor Mod (' . implode(',', $W['writeLog']) . ')');
$n = count($W['writeLog']);
$m->Cycle();
check(count($W['writeLog']) === $n, 'c) zweiter Zyklus ohne Aenderung: keine Writes');

// ---- d) Heartbeat ----
$m->WriteAttributeInteger('LastFull', time() - 400);
$n = count($W['writeLog']);
$m->Cycle();
check(count($W['writeLog']) - $n === 3, 'd) Heartbeat schreibt alle eigenen Register neu (' . (count($W['writeLog']) - $n) . ')');

// ---- e) veraltete Register ----
wvar(111, 14.65, time() - 300);
$n = count($W['writeLog']);
$m->SetValue('LimChg_Manual_W', 1000.0);
$m->Cycle();
check(count($W['writeLog']) === $n && $m->vars['State'] === 'Fehler', 'e) veraltete Register: nichts geschrieben, State Fehler');
wvar(111, 14.65);

// ---- f) Geraet reagiert nicht: Wiederholungen, dann Sperre ----
resetWorld();
$m = newModule(['OwnInSide' => true, 'OwnOutSide' => true]);
$m->SetValue('LimChg_Mode', 2);
$m->SetValue('LimChg_Manual_W', 3000.0);
$W['deadDevice'] = true;
$m->Cycle();
$first = count($W['writeLog']);
check($first > 0, 'f) erster Zyklus schreibt');
$m->Cycle();
check(count($W['writeLog']) === $first, 'f) innerhalb der Wartezeit kein erneuter Write');
for ($i = 0; $i < 4; $i++) {
    $e = json_decode($m->ReadAttributeString('Expect'), true);
    $e['ts'] = time() - 10;
    $m->WriteAttributeString('Expect', json_encode($e));
    $m->Cycle();
}
check($m->ReadAttributeBoolean('Blocked') === true && $m->vars['State'] === 'Fehler', 'f) nach 3 Wiederholungen: Schreiben gesperrt, State Fehler');
check(count(preg_grep('/^10205: Register folgen dem Ziel nicht/', $m->log)) === 1, 'f) Sperre steht genau einmal im Meldungsfenster (KL_ERROR)');
check(count(preg_grep('/^Readback: abweichend .*Versuch 1\/3/', $m->debug)) === 1, 'f) Debug zeigt den abweichenden Readback');
check(count(preg_grep('/^Readback: OK/', $m->debug)) === 0, 'f) gesperrt: kein falsches Readback OK');
$n = count($W['writeLog']);
$m->Cycle();
check(count($W['writeLog']) === $n, 'f) gesperrt: keine weiteren Writes');
$m->ResetError();
check($m->ReadAttributeBoolean('Blocked') === false, 'f) ResetError hebt die Sperre auf');

// ---- g) Freigabe ----
resetWorld();
$m = newModule(['OwnInSide' => true, 'OwnOutSide' => true]);
$m->SetValue('MinChg_Mode', 2);
$m->SetValue('MinChg_Manual_W', 4000.0);
$m->SetValue('MinChg_Manual_TargetSOC', 100);
$m->Cycle();
check($W['sim']->r['mod'] === 2 && abs($W['sim']->r['out'] + 19.53) < 0.01, 'g) Min Battery Charge 4000 W aktiv');
$m->Release();
check($W['sim']->r['mod'] === 0 && abs($W['sim']->r['out'] - 100) < 0.01, 'g) Release: Mod 0, Raten 100 %');

// ---- h) ChaGriSet nie schreiben, Warnung bei 0 ----
resetWorld();
wvar(113, 0);
$W['sim']->r['chaGri'] = 0;
$m = newModule(['OwnInSide' => true, 'OwnOutSide' => true]);
$m->SetValue('MinChg_Mode', 2);
$m->SetValue('MinChg_Manual_W', 4000.0);
$m->SetValue('MinChg_Manual_TargetSOC', 100);
$m->Cycle();
check(!in_array('chaGri=1', $W['writeLog'], true) && $W['sim']->r['chaGri'] === 0, 'h) ChaGriSet wird nicht geschrieben');
check(strpos($m->vars['Warnings'], 'ChaGriSet = 0') !== false, 'h) Warnung bei ChaGriSet = 0 (' . $m->vars['Warnings'] . ')');

// ---- i) Einspeisedeckel ueber das Modul ----
resetWorld();
wvar(104, 10000.0);
$m = newModule(['OwnInSide' => true, 'OwnOutSide' => true, 'MaxExportW' => 12400]);
$m->SetValue('MinDis_Mode', 2);
$m->SetValue('MinDis_Manual_W', 5000.0);
$m->SetValue('MinDis_Manual_FloorSOC', 20);
$m->Cycle();
check(abs($W['sim']->r['in'] + 9.28) < 0.01, 'i) Einspeisedeckel: MinDis 1900 W (' . $W['sim']->r['in'] . ' %)');

// ---- j) nicht konfiguriert ----
resetWorld();
$m = newModule(['SocVar' => 0]);
$m->Cycle();
check($m->vars['State'] === 'Nicht konfiguriert' && $W['writeLog'] === [], 'j) ohne SOC-Variable: Nicht konfiguriert, keine Writes');

// ---- k) MASTER Grid Smart Meter ohne gueltige Quelle (Source = 0) ----
resetWorld();
wvar(104, 2000.0);
wvar(107, 0);
$m = newModule(['OwnInSide' => true, 'OwnOutSide' => true, 'MaxExportW' => 12400]);
$m->SetValue('MinDis_Mode', 2);
$m->SetValue('MinDis_Manual_W', 5000.0);
$m->SetValue('MinDis_Manual_FloorSOC', 20);
$m->Cycle();
check($W['sim']->r['in'] >= 0, 'k) Source = 0: MinDis ignoriert (in ' . $W['sim']->r['in'] . ' %)');
check(strpos($m->vars['Warnings'], 'Source = 0') !== false, 'k) Warnung Source = 0 (' . $m->vars['Warnings'] . ')');
wvar(107, 1);
$m->Cycle();
check(abs($W['sim']->r['in'] + 24.41) < 0.01, 'k) Source wieder gueltig: MinDis 5000 W (' . $W['sim']->r['in'] . ' %)');

// ---- l) Trigger: LastUpdate statt Netzbezug ----
resetWorld();
$m = newModule();
$m->SetBuffer('LastCycle', '0');
$m->MessageSink(time(), 103, VM_UPDATE, []);
check((float)$m->GetBuffer('LastCycle') === 0.0, 'l) Update von Netzbezug loest keinen Zyklus aus, wenn TriggerVar gesetzt');
$m->MessageSink(time(), 106, VM_UPDATE, []);
check((float)$m->GetBuffer('LastCycle') > 0, 'l) Update von LastUpdate loest den Zyklus aus');
$m = newModule(['TriggerVar' => 0]);
$m->SetBuffer('LastCycle', '0');
$m->MessageSink(time(), 103, VM_UPDATE, []);
check((float)$m->GetBuffer('LastCycle') > 0, 'l) ohne TriggerVar: Netzbezug ist der Trigger');

// ---- m) Timer-Fallback nur ohne Trigger ----
resetWorld();
$m = newModule();
$m->SetBuffer('LastCycle', (string)(microtime(true) - 2));
$m->TimerCycle();
check(microtime(true) - (float)$m->GetBuffer('LastCycle') > 1.5, 'm) Timer laeuft nicht, wenn der Trigger gerade einen Zyklus ausgeloest hat');
$m->SetBuffer('LastCycle', (string)(microtime(true) - 30));
$m->TimerCycle();
check(microtime(true) - (float)$m->GetBuffer('LastCycle') < 1.0, 'm) Timer laeuft, wenn der Trigger ausbleibt');

// ---- n) SOC-Frische 15 s ----
resetWorld();
wvar(100, 50.0, time() - 20);
$m = newModule(['OwnInSide' => true, 'OwnOutSide' => true]);
$m->SetValue('LimChg_Mode', 2);
$m->SetValue('LimChg_Manual_W', 3000.0);
$m->Cycle();
check($m->vars['State'] === 'Fehler' && $W['sim']->r['mod'] === 0, 'n) SOC 20 s alt: Fehler, nichts aktiviert');

// ---- o) Freigabe beim Deaktivieren und beim Entfernen eines Hakens ----
resetWorld();
$m = newModule(['OwnInSide' => true, 'OwnOutSide' => true]);
$m->SetValue('MinChg_Mode', 2);
$m->SetValue('MinChg_Manual_W', 4000.0);
$m->SetValue('MinChg_Manual_TargetSOC', 100);
$m->SetValue('LimChg_Mode', 2);
$m->SetValue('LimChg_Manual_W', 3000.0);
$m->Cycle();
check($W['sim']->r['mod'] === 3, 'o) beide Seiten aktiv (Mod ' . $W['sim']->r['mod'] . ')');
$m->props['OwnOutSide'] = false;
$m->ApplyChanges();
check($W['sim']->r['mod'] === 1 && abs($W['sim']->r['out'] - 100) < 0.01 && abs($W['sim']->r['in'] - 14.65) < 0.01, 'o) Haken OutWRte entfernt: nur Out-Seite freigegeben');
$m->props['Enabled'] = false;
$m->ApplyChanges();
check($W['sim']->r['mod'] === 0 && abs($W['sim']->r['in'] - 100) < 0.01 && $m->vars['State'] === 'Deaktiviert', 'o) Deaktiviert: In-Seite freigegeben, Mod 0');
$n = count($W['writeLog']);
$m->ApplyChanges();
check(count($W['writeLog']) === $n, 'o) erneutes ApplyChanges schreibt nichts');

// ---- p) Beobachten: Deaktivieren schreibt nichts ----
resetWorld();
$W['sim']->r['mod'] = 1;
wvar(110, 1);
$m = newModule();
$m->Cycle();
$m->props['Enabled'] = false;
$m->ApplyChanges();
check($W['writeLog'] === [] && $W['sim']->r['mod'] === 1, 'p) Beobachten und Deaktivieren: keine Writes, Mod bleibt 1');

// ---- q) Beobachten mit veralteten Registern: trotzdem berechnen und loggen ----
resetWorld();
wvar(110, 1, time() - 40);
$m = newModule();
$m->SetValue('LimChg_Mode', 2);
$m->SetValue('LimChg_Manual_W', 3000.0);
$m->Cycle();
check($m->vars['State'] === 'Beobachten', 'q) Beobachten bleibt Beobachten (' . $m->vars['State'] . ')');
check(strpos($m->vars['Warnings'], 'Modbus-Register veraltet') !== false, 'q) Warnung veraltete Register');
check(strpos($m->vars['WouldWrite'], 'in=14.65') !== false && strpos($m->vars['Decision_Reason'], 'LimChg') !== false, 'q) WouldWrite und Decision_Reason trotzdem aktuell');
check($W['writeLog'] === [], 'q) keine Writes');

// ---- r) Profil fuer Ziel-SOC ----
$m = new StorageController();
$rp = new ReflectionMethod($m, 'profileFor');
$rp->setAccessible(true);
check($rp->invoke($m, 'MinChg_Manual_TargetSOC', 'int') === 'STORC.Percent' && $rp->invoke($m, 'MinDis_Manual_FloorSOC', 'int') === 'STORC.Percent', 'r) Ziel- und Untergrenzen-SOC bekommen das Prozent-Profil');

// ---- s) Lebenszeichen VA_LastUpdate: konstante Werte sind 40 s alt, das Geraet pollt aber ----
resetWorld();
foreach ([100, 101, 102, 110, 111, 112, 113, 114, 115] as $id) {
    wvar($id, $W['vars'][$id]['v'], time() - 40);   // Symcon schreibt unveraenderte Werte nur alle 60 s
}
wvar(120, time());   // 124 Storage VA_LastUpdate
wvar(121, time());   // 160 MPPT VA_LastUpdate
$m = newModule(['OwnInSide' => true, 'StorageAliveVar' => 120, 'MpptAliveVar' => 121]);
$m->SetValue('LimChg_Mode', 2);
$m->SetValue('LimChg_Manual_W', 3000.0);
$m->Cycle();
check(strpos($m->vars['Warnings'], 'veraltet') === false && $m->vars['State'] !== 'Fehler', 's) Lebenszeichen frisch: keine Warnung trotz 40 s alter Werte (' . $m->vars['Warnings'] . ')');
check(abs($W['sim']->r['in'] - 14.65) < 0.01 && $W['sim']->r['mod'] === 1, 's) Lebenszeichen frisch: Write ausgefuehrt');
resetWorld();
wvar(120, time() - 20, time() - 20);   // Geraet pollt nicht mehr
wvar(121, time());
$m = newModule(['OwnInSide' => true, 'StorageAliveVar' => 120, 'MpptAliveVar' => 121]);
$m->SetValue('LimChg_Mode', 2);
$m->SetValue('LimChg_Manual_W', 3000.0);
$m->Cycle();
check(strpos($m->vars['Warnings'], 'Modbus-Register veraltet (20 s)') !== false && $m->vars['State'] === 'Fehler' && $W['writeLog'] === [], 's) Lebenszeichen 20 s alt: veraltet, Fehler, keine Writes (' . $m->vars['Warnings'] . ')');

// ---- t) Beschriftung ab/bis/ueber und Umbenennen bestehender Variablen ----
resetWorld();
$W['names'] = [];
$m = newModule();
$nm = function (string $ident) use ($m) { global $W; return $W['names'][$m->GetIDForIdent($ident)]; };
check($nm('LimChg_Stufe1_SOC') === 'Limit Battery Charge Stufe 1 ab SOC' && $nm('LimChg_Stufe1_W') === 'Limit Battery Charge Stufe 1 max W'
    && $nm('LimDis_Stufe2_SOC') === 'Limit Battery Discharge Stufe 2 unter SOC' && $nm('MinChg_Stufe3_SOC') === 'Min Battery Charge Stufe 3 unter SOC'
    && $nm('MinDis_Stufe1_SOC') === 'Min Battery Discharge Stufe 1 über SOC' && $nm('MinDis_Stufe1_W') === 'Min Battery Discharge Stufe 1 W', 't) neue Beschriftung beim Anlegen');
$W['names'][$m->GetIDForIdent('LimChg_Stufe1_SOC')] = 'Limit Battery Charge Stufe 1 SOC';   // alter Standardname
$W['names'][$m->GetIDForIdent('LimDis_Stufe1_SOC')] = 'Mein eigener Name';                 // vom Nutzer umbenannt
$W['names'][$m->GetIDForIdent('LimDis_Stufe2_SOC')] = 'Limit Battery Discharge Stufe 2 bis SOC';   // Zwischenstand "bis"
$m->ApplyChanges();
check($nm('LimChg_Stufe1_SOC') === 'Limit Battery Charge Stufe 1 ab SOC', 't) alter Standardname wird umbenannt');
check($nm('LimDis_Stufe2_SOC') === 'Limit Battery Discharge Stufe 2 unter SOC', 't) "bis SOC" wird zu "unter SOC"');
check($nm('LimDis_Stufe1_SOC') === 'Mein eigener Name', 't) eigener Name des Nutzers bleibt');

// ---- u) Debug-Level ----
$dbgRun = function (int $level) {
    global $W;
    resetWorld();
    $m = newModule(['OwnInSide' => true, 'OwnOutSide' => true, 'DebugLevel' => $level]);
    $m->SetValue('MinChg_Manual_W', 600.0);
    $m->SetValue('MinChg_Manual_TargetSOC', 60);
    $m->debug = [];
    $m->SetValue('MinChg_Mode', 2);
    $m->Cycle();   // Ziel neu, Writes
    $m->Cycle();   // Readback
    return $m;
};
$has = function (StorageController $m, string $re) { return count(preg_grep($re, $m->debug)) > 0; };
$m = $dbgRun(0);
check($m->debug === [] && $m->log === [], 'u) Level 0: kein Debug, keine Meldung');
$m = $dbgRun(1);
check($has($m, '/^Target: .*Out -600 W \| MinChg manuell 600 W bis 60 %/'), 'u) Level 1: Ziel-Wechsel mit Grund');
check($has($m, '/^Write: InOutWRte_RvrtTms \(Watchdog\) 0 s -> 900 s$/'), 'u) Level 1: Watchdog-Write');
check($has($m, '/^Write: OutWRte 100,00 % -> -2,93 % \(-600 W\)$/'), 'u) Level 1: Rate mit altem Wert und Watt');
check($has($m, '/^Write: StorCtl_Mod 0 -> 2 \(Bits: Out\)$/'), 'u) Level 1: Mod mit Bits');
check($has($m, '/^Readback: OK nach \d+ s/') && $has($m, '/^State: .* -> OK$/'), 'u) Level 1: Readback OK und State-Wechsel');
check(!$has($m, '/^(Cycle|Input|Regs|Func|Plan):/'), 'u) Level 1: keine Zyklus- oder Detailzeilen');
$m = $dbgRun(2);
check($has($m, '/^Cycle: SOC 50 .*Heartbeat in \d+ s$/') && !$has($m, '/^Input:/'), 'u) Level 2: Zyklus-Zeile mit Heartbeat, keine Details');
$m = $dbgRun(3);
check($has($m, '/^Input: SOC 50 %/') && $has($m, '/^Regs: Mod /') && $has($m, '/^Func: MinChg: MIN_CHARGE 600 W/') && $has($m, '/^Plan: /'), 'u) Level 3: Eingaenge, Register, Funktionen, Plan');
// Heartbeat-Meldung
$e = $m->ReadAttributeInteger('LastFull');
$m->WriteAttributeInteger('LastFull', time() - 400);
$m->Cycle();
check($has($m, '/^Heartbeat: alle Register neu geschrieben .*Watchdog laeuft wieder 900 s$/'), 'u) Heartbeat mit Watchdog-Hinweis');

// ---- v) Wallbox Discharge Limit ----
resetWorld();
$m = newModule(['OwnInSide' => true, 'OwnOutSide' => true, 'DebugLevel' => 3]);
$m->SetValue('WbDis_Mode', 2);
$m->Cycle();
check(strpos($m->vars['Warnings'], 'keine Wallbox-Leistung zugeordnet') !== false, 'v) Warnung ohne Wallbox-Variable');
check($W['sim']->r['mod'] === 0, 'v) ohne Wallbox-Leistung kein Limit');
resetWorld();
wvar(120, 0.0);
$m = newModule(['OwnInSide' => true, 'OwnOutSide' => true, 'DebugLevel' => 3, 'WallboxPowerVar' => 120]);
$m->SetValue('WbDis_Mode', 2);
$m->Cycle();
check($W['sim']->r['mod'] === 0 && $m->vars['Wallbox_Charging'] === false && strpos($m->vars['Warnings'], 'Wallbox') === false, 'v) Wallbox 0 W: kein Limit, keine Warnung');
check($has($m, '/^Input: .*\| Wallbox 0 W/'), 'v) Debug-Input zeigt Wallbox');
wvar(120, 7000.0);
$m->debug = [];
$m->Cycle();
check($m->vars['Wallbox_Charging'] === true && $has($m, '/^Wallbox: Ladung erkannt \(7000 W\)$/'), 'v) Ladung erkannt, Status und Debug');
check($W['sim']->r['mod'] === 2 && abs($W['sim']->r['out'] - 1.95) < 0.01, 'v) Live: OutWRte 400 W = 1,95 % (' . $W['sim']->r['out'] . ')');
check(strpos($m->vars['Decision_Reason'], 'Auto laedt') !== false, 'v) Decision_Reason nennt die Ladung');
wvar(120, 7000.0, time() - 120);   // veraltet -> zaehlt als keine Leistung
$m->Cycle();
check(strpos($m->vars['Warnings'], 'Wallbox-Leistung veraltet') !== false && $m->vars['Wallbox_Charging'] === true, 'v) veraltet: Warnung, Ladung bleibt in der Verzoegerung');
$fsW = json_decode($m->ReadAttributeString('FuncState'), true);
$fsW['WbDis']['below'] = time() - 400;
$m->WriteAttributeString('FuncState', json_encode($fsW));
$m->debug = [];
$m->Cycle();
check($m->vars['Wallbox_Charging'] === false && $has($m, '/^Wallbox: Ladung beendet$/'), 'v) nach Verzoegerung: Ladung beendet');

// ---- w) Spitzenkappung MANUELL mit Reserve ----
resetWorld();
wvar(100, 35.0);       // SOC unter Peak-Reserve
wvar(103, 8000.0);     // Bezug 8000 W, Batterie 0
$m = newModule(['OwnInSide' => true, 'OwnOutSide' => true, 'DebugLevel' => 3]);
$m->SetValue('Peak_ReserveSOC', 40);
$m->SetValue('Peak_Mode', 2);
$m->debug = [];
$m->Cycle();
check($W['sim']->r['mod'] === 2 && abs($W['sim']->r['out'] - 16.11) < 0.01, 'w) Reserve + Ziel 5000: Batterie 3300 W = 16,11 % (' . $W['sim']->r['out'] . ')');
check($m->vars['Peak_Active'] === true && $m->vars['Peak_OverrideW'] === 3300.0 && $m->vars['Peak_AllowedW'] === 4700.0, 'w) Status aktiv, Override 3300, erlaubt 4700');
check($has($m, '/^Peak: aktiv: Batterie mind\. 3300 W, Reserve halten/'), 'w) Debug-Ereignis Peak aktiv');
check($has($m, '/^Func: .*Peak: CAP_DISCHARGE 0 W .*Peak: OVERRIDE_DISCHARGE 3300 W .*Peak: CAP_GRID_CHARGE/'), 'w) Func-Zeile zeigt alle Peak-Forderungen');
check(strpos($m->vars['Decision_Reason'], 'Peak manuell Ziel 5000 W') !== false, 'w) Decision_Reason (' . $m->vars['Decision_Reason'] . ')');
wvar(107, 0);   // Source 0
$m->Cycle();
check(strpos($m->vars['Warnings'], 'Spitzenkappung: Netzdaten fehlen') !== false, 'w) Warnung ohne Netzdaten');

// ---- x) AUTO-ONCE: Mode geht nach Erreichen des Ziels auf OFF ----
$m = new StorageController();
check($rp->invoke($m, 'MinChg_Mode', 'int') === 'STORC.ModeOnce' && $rp->invoke($m, 'MinDis_Mode', 'int') === 'STORC.ModeOnce'
    && $rp->invoke($m, 'LimChg_Mode', 'int') === 'STORC.Mode' && $rp->invoke($m, 'LimDis_Hyst', 'float') === 'STORC.Hyst', 'x) Profile ModeOnce und Hyst');
resetWorld();
wvar(100, 85.0);
$m = newModule(['OwnInSide' => true, 'OwnOutSide' => true, 'DebugLevel' => 1]);
$m->SetValue('MinChg_Stufe1_W', 1500.0);
$m->SetValue('MinChg_Stufe1_SOC', 90);
$m->SetValue('MinChg_Mode', 3);
$m->Cycle();
check($W['sim']->r['mod'] === 2 && abs($W['sim']->r['out'] + 7.32) < 0.01 && strpos($m->vars['Decision_Reason'], '(einmal)') !== false, 'x) AUTO-ONCE laedt mit 1500 W (' . $m->vars['Decision_Reason'] . ')');
wvar(100, 90.0);
$m->debug = [];
$m->Cycle();
check($m->vars['MinChg_Mode'] === 0 && $has($m, '/^Once: MinChg AUTO-ONCE: alle Stufen erreicht \(bis 90 %\) -> Mode OFF$/'), 'x) Ziel erreicht: Mode OFF mit Debug-Meldung');
wvar(100, 88.0);
$m->Cycle();
check($W['sim']->r['mod'] === 0 && $m->vars['MinChg_Mode'] === 0, 'x) danach kein Nachladen');

// ---- y) Feste Positionen je Block und Namen der Hysterese ----
resetWorld();
$W['names'] = [];
$W['pos'] = [];
$m = newModule();
$ps = function (string $ident) use ($m) { global $W; return $W['pos'][$m->GetIDForIdent($ident)] ?? null; };
$nm = function (string $ident) use ($m) { global $W; return $W['names'][$m->GetIDForIdent($ident)]; };
check($ps('Reserve_SOC') === 10 && $ps('MinChg_Mode') === 100 && $ps('MinChg_Manual_W') === 105 && $ps('MinChg_Manual_TargetSOC') === 106
    && $ps('MinChg_Hyst') === 109 && $ps('MinChg_Stufe1_SOC') === 110 && $ps('MinChg_Stufe1_W') === 111 && $ps('MinChg_Stufe3_W') === 115, 'y) MinChg-Block 100');
check($ps('MinDis_Mode') === 150 && $ps('MinDis_Manual_FloorSOC') === 156 && $ps('LimChg_Mode') === 200 && $ps('LimChg_Hyst') === 209
    && $ps('LimDis_Stufe2_SOC') === 262 && $ps('WbDis_StartW') === 301 && $ps('WbDis_StopDelaySec') === 302 && $ps('WbDis_Hyst') === 309, 'y) Bloecke MinDis 150, LimChg 200, LimDis 250, WbDis 300');
check($ps('Peak_Mode') === 400 && $ps('Peak_ReserveW') === 406 && $ps('Peak_Hyst') === 407 && $ps('State') === 600 && $ps('Peak_MonthMaxW') === 750, 'y) Peak 400, Status ab 600');
$allPos = [];
foreach (array_keys($m->vars) as $ident) {
    $allPos[] = $ps($ident);
}
check(count($allPos) === count(array_unique($allPos)) && !in_array(null, $allPos, true) && max($allPos) < 900, 'y) keine doppelte Position, keine unbekannte Variable');
check($nm('MinChg_Hyst') === 'Min Battery Charge SOC Hyst' && $nm('LimChg_Hyst') === 'Limit Battery Charge Stufen Hyst'
    && $nm('WbDis_Hyst') === 'Wallbox Discharge Limit Stufen Hyst' && $nm('Peak_Hyst') === 'Peak Shaving Reserve Hyst', 'y) Namen der Hysterese');
// bestehende Instanz: alte Positionen und alte Namen werden nachgezogen
$W['pos'][$m->GetIDForIdent('LimChg_Stufe1_SOC')] = 22;
$W['pos'][$m->GetIDForIdent('State')] = 500;
$W['names'][$m->GetIDForIdent('LimDis_Hyst')] = 'Limit Battery Discharge SOC Hyst';
$W['names'][$m->GetIDForIdent('Peak_Hyst')] = 'Peak Shaving Reserve SOC Hyst';
$m->ApplyChanges();
check($ps('LimChg_Stufe1_SOC') === 210 && $ps('State') === 600, 'y) bestehende Variablen werden verschoben');
check($nm('LimDis_Hyst') === 'Limit Battery Discharge Stufen Hyst' && $nm('Peak_Hyst') === 'Peak Shaving Reserve Hyst', 'y) alte Hyst-Namen werden umbenannt');

echo "\n$count Pruefungen, $fail fehlgeschlagen\n";
exit($fail === 0 ? 0 : 1);
