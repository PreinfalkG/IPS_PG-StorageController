<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/Snapshot.php';
require_once __DIR__ . '/../libs/Controller.php';
require_once __DIR__ . '/Gen24Sim.php';

$fail = 0;
$count = 0;
function check(bool $cond, string $msg): void
{
    global $fail, $count;
    $count++;
    if (!$cond) {
        $fail++;
        echo "FAIL: $msg\n";
    }
}
function near(float $a, float $b, float $eps = 0.006): bool
{
    return abs($a - $b) <= $eps;
}
function snap(float $soc, float $wRef = 20480.0): StorcSnapshot
{
    $s = new StorcSnapshot();
    $s->soc = $soc;
    $s->socAgeSec = 2.0;
    $s->wChaMax = $wRef;
    return $s;
}
function settingsOf(array $over = []): array
{
    $s = [];
    foreach (StorcRegistry::schema(StorcRegistry::defaultFunctions(3)) as $d) {
        $s[$d[0]] = $d[3];
    }
    return array_merge($s, $over);
}
function regsOf(Gen24Sim $sim): array
{
    return $sim->r;
}
$ctl = new StorcController(StorcRegistry::defaultFunctions(3));
$live = ['ownIn' => true, 'ownOut' => true];

/** Zyklus ausführen und auf den Simulator anwenden */
function run(StorcController $c, Gen24Sim $sim, StorcSnapshot $s, array $set, array &$state, array $props)
{
    $r = $c->step($s, $set, $state, regsOf($sim), $props);
    $state = $r['state'];
    $sim->apply($r['writes']);
    return $r;
}

// ---------- T1: alles aus, Start wie dein Ist-Zustand (Mod 1, 100 %/100 %) ----------
$sim = new Gen24Sim();
$sim->r['mod'] = 1;
$st = [];
$r = run($ctl, $sim, snap(50), settingsOf(), $st, $live);
check($sim->r['mod'] === 0 && near($sim->r['in'], 100) && near($sim->r['out'], 100), 'T1 alles aus -> Mod 0, 100/100');
check($r['writes'] === [['mod', 0]], 'T1 nur Mod wird geschrieben');
$r = run($ctl, $sim, snap(50), settingsOf(), $st, $live);
check($r['writes'] === [], 'T1 Idempotenz: nichts mehr zu schreiben');

// ---------- T2: Limit Battery Charge AUTO, Hysterese ----------
$set = settingsOf(['LimChg_Mode' => 1, 'LimChg_Stufe1_SOC' => 80, 'LimChg_Stufe1_W' => 3000, 'LimChg_Stufe2_SOC' => 95, 'LimChg_Stufe2_W' => 500]);
$sim = new Gen24Sim();
$st = [];
run($ctl, $sim, snap(79), $set, $st, $live);
check($sim->r['mod'] === 0, 'T2 SOC 79: kein Limit');
run($ctl, $sim, snap(80), $set, $st, $live);
check($sim->r['mod'] === 1 && near($sim->r['in'], 14.65), 'T2 SOC 80: 3000 W = 14.65 % (' . $sim->r['in'] . ')');
run($ctl, $sim, snap(95), $set, $st, $live);
check(near($sim->r['in'], 2.44), 'T2 SOC 95: Stufe 2 500 W = 2.44 %');
run($ctl, $sim, snap(94.5), $set, $st, $live);
check(near($sim->r['in'], 2.44), 'T2 SOC 94.5: Hysterese haelt Stufe 2');
run($ctl, $sim, snap(93.9), $set, $st, $live);
check(near($sim->r['in'], 14.65), 'T2 SOC 93.9: Stufe 2 faellt zurueck auf 3000 W');
run($ctl, $sim, snap(78.9), $set, $st, $live);
check($sim->r['mod'] === 0, 'T2 SOC 78.9: Stufe 1 faellt weg, Mod 0');

// ---------- T2b: Limit Battery Charge AUTO, SOC-Bereiche (jede Stufe mit eigenem Wert, F3 geaendert 05.12.2026) ----------
$set = settingsOf(['LimChg_Mode' => 1, 'LimChg_Stufe1_SOC' => 50, 'LimChg_Stufe1_W' => 500, 'LimChg_Stufe2_SOC' => 60, 'LimChg_Stufe2_W' => 2500,
    'LimChg_Stufe3_SOC' => 70, 'LimChg_Stufe3_W' => 1000]);
$sim = new Gen24Sim();
$st = [];
run($ctl, $sim, snap(49), $set, $st, $live);
check($sim->r['mod'] === 0, 'T2b SOC 49: kein Limit');
run($ctl, $sim, snap(55), $set, $st, $live);
check($sim->r['mod'] === 1 && near($sim->r['in'], 2.44), 'T2b SOC 55: 500 W');
run($ctl, $sim, snap(65), $set, $st, $live);
check(near($sim->r['in'], 12.21), 'T2b SOC 65: 2500 W gilt, nicht das kleinere 500 W (' . $sim->r['in'] . ')');
run($ctl, $sim, snap(80), $set, $st, $live);
check(near($sim->r['in'], 4.88), 'T2b SOC 80: 1000 W');
run($ctl, $sim, snap(69.5), $set, $st, $live);
check(near($sim->r['in'], 4.88), 'T2b SOC 69.5: Hysterese haelt Stufe 3');
run($ctl, $sim, snap(68.9), $set, $st, $live);
check(near($sim->r['in'], 12.21), 'T2b SOC 68.9: zurueck auf Stufe 2 (2500 W)');
$set2 = $set;   // Reihenfolge der Stufen ist egal
$set2['LimChg_Stufe1_SOC'] = 70; $set2['LimChg_Stufe1_W'] = 1000; $set2['LimChg_Stufe3_SOC'] = 50; $set2['LimChg_Stufe3_W'] = 500;
$st2 = [];
$sim = new Gen24Sim();
run($ctl, $sim, snap(65), $set2, $st2, $live);
check(near($sim->r['in'], 12.21), 'T2b Stufen vertauscht: SOC 65 weiter 2500 W');

// ---------- T3b: Limit Battery Discharge AUTO, SOC-Bereiche abwaerts ----------
$set = settingsOf(['LimDis_Mode' => 1, 'LimDis_Stufe1_SOC' => 57, 'LimDis_Stufe1_W' => 300, 'LimDis_Stufe2_SOC' => 55, 'LimDis_Stufe2_W' => 2000,
    'LimDis_Stufe3_SOC' => 53, 'LimDis_Stufe3_W' => 100]);
$sim = new Gen24Sim();
$st = [];
run($ctl, $sim, snap(58), $set, $st, $live);
check($sim->r['mod'] === 0, 'T3b SOC 58: kein Limit');
run($ctl, $sim, snap(56), $set, $st, $live);
check($sim->r['mod'] === 2 && near($sim->r['out'], 1.46), 'T3b SOC 56: 300 W');
run($ctl, $sim, snap(54), $set, $st, $live);
check(near($sim->r['out'], 9.77), 'T3b SOC 54: 2000 W gilt, nicht das kleinere 300 W (' . $sim->r['out'] . ')');
run($ctl, $sim, snap(52), $set, $st, $live);
check(near($sim->r['out'], 0.49), 'T3b SOC 52: 100 W');

// ---------- T3: Limit Battery Discharge AUTO ----------
$set = settingsOf(['LimDis_Mode' => 1, 'LimDis_Stufe1_SOC' => 40, 'LimDis_Stufe1_W' => 1000, 'LimDis_Stufe2_SOC' => 20, 'LimDis_Stufe2_W' => 0]);
$sim = new Gen24Sim();
$st = [];
run($ctl, $sim, snap(45), $set, $st, $live);
check($sim->r['mod'] === 0, 'T3 SOC 45: kein Limit');
run($ctl, $sim, snap(40), $set, $st, $live);
check($sim->r['mod'] === 0, 'T3 SOC 40: "unter 40 %" noch nicht aktiv');
run($ctl, $sim, snap(39.9), $set, $st, $live);
check($sim->r['mod'] === 2 && near($sim->r['out'], 4.88), 'T3 SOC 39.9: 1000 W = 4.88 %');
run($ctl, $sim, snap(19.9), $set, $st, $live);
check($sim->r['mod'] === 2 && near($sim->r['out'], 0.0), 'T3 SOC 19.9: gesperrt (0 %)');
run($ctl, $sim, snap(20.9), $set, $st, $live);
check(near($sim->r['out'], 0.0), 'T3 SOC 20.9: Hysterese haelt Sperre');
run($ctl, $sim, snap(21.5), $set, $st, $live);
check(near($sim->r['out'], 4.88), 'T3 SOC 21.5: Sperre aufgehoben');

// ---------- T4: Min Battery Charge AUTO + ChaGriSet ----------
$set = settingsOf(['MinChg_Mode' => 1, 'MinChg_Stufe1_W' => 5000, 'MinChg_Stufe1_SOC' => 60, 'MinChg_Stufe2_W' => 2000, 'MinChg_Stufe2_SOC' => 90]);
$sim = new Gen24Sim();
$sim->r['chaGri'] = 0;
$st = [];
$r4 = run($ctl, $sim, snap(50), $set, $st, $live);
check($sim->r['mod'] === 2 && near($sim->r['out'], -24.41), 'T4 SOC 50: 5000 W Nachladung');
check($sim->r['chaGri'] === 0 && $r4['warnings'] !== [] && strpos(implode(' ', $r4['warnings']), 'ChaGriSet = 0') !== false, 'T4 ChaGriSet wird nie geschrieben, Warnung bei 0');
check($sim->r['rvrt'] === 900, 'T4 Watchdog 900 s gesetzt');
run($ctl, $sim, snap(70), $set, $st, $live);
check(near($sim->r['out'], -9.77), 'T4 SOC 70: 2000 W');
$sim1 = new Gen24Sim();
$st1 = [];
$r4b = run($ctl, $sim1, snap(50), $set, $st1, $live);
check($sim1->r['chaGri'] === 1 && implode(' ', $r4b['warnings']) === '', 'T4 ChaGriSet = 1: keine Warnung');
foreach ($r4b['writes'] as $w) {
    check($w[0] !== 'chaGri', 'T4 chaGri taucht in keiner Schreibliste auf');
}
run($ctl, $sim, snap(90), $set, $st, $live);
check($sim->r['mod'] === 0, 'T4 SOC 90: Ziel erreicht, Mod 0');
run($ctl, $sim, snap(89.5), $set, $st, $live);
check($sim->r['mod'] === 0, 'T4 SOC 89.5: Hysterese, bleibt aus');
run($ctl, $sim, snap(88.9), $set, $st, $live);
check($sim->r['mod'] === 2 && near($sim->r['out'], -9.77), 'T4 SOC 88.9: Nachladung wieder aktiv');

// ---------- T5: Min Battery Discharge AUTO ----------
$set = settingsOf(['MinDis_Mode' => 1, 'MinDis_Stufe1_W' => 3000, 'MinDis_Stufe1_SOC' => 60, 'MinDis_Stufe2_W' => 1000, 'MinDis_Stufe2_SOC' => 30]);
$sim = new Gen24Sim();
$st = [];
run($ctl, $sim, snap(70), $set, $st, $live);
check($sim->r['mod'] === 1 && near($sim->r['in'], -14.65), 'T5 SOC 70: 3000 W Entladung (' . $sim->r['in'] . ')');
run($ctl, $sim, snap(50), $set, $st, $live);
check(near($sim->r['in'], -4.88), 'T5 SOC 50: 1000 W');
run($ctl, $sim, snap(25), $set, $st, $live);
check($sim->r['mod'] === 0, 'T5 SOC 25: unter allen Untergrenzen, aus');
run($ctl, $sim, snap(30.5), $set, $st, $live);
check($sim->r['mod'] === 0, 'T5 SOC 30.5: Hysterese, bleibt aus');
run($ctl, $sim, snap(31.5), $set, $st, $live);
check(near($sim->r['in'], -4.88), 'T5 SOC 31.5: wieder aktiv');

// ---------- T6: Konflikte ----------
$sim = new Gen24Sim();
$st = [];
$set = settingsOf(['MinChg_Mode' => 2, 'MinChg_Manual_W' => 5000, 'MinChg_Manual_TargetSOC' => 100, 'LimChg_Mode' => 2, 'LimChg_Manual_W' => 3000]);
$r = run($ctl, $sim, snap(50), $set, $st, $live);
check($sim->r['mod'] === 3 && near($sim->r['in'], 14.65) && near($sim->r['out'], -14.65), 'T6 MinChg 5000 gegen LimChg 3000 -> 3000 W (Obergrenze gewinnt)');
check(count($r['warnings']) === 1, 'T6 Warnung wegen gekuerzter Mindestladung');
$sim = new Gen24Sim();
$st = [];
$set = settingsOf(['MinDis_Mode' => 2, 'MinDis_Manual_W' => 3000, 'MinDis_Manual_FloorSOC' => 20, 'LimDis_Mode' => 2, 'LimDis_Manual_W' => 1000]);
run($ctl, $sim, snap(60), $set, $st, $live);
check($sim->r['mod'] === 3 && near($sim->r['in'], -4.88) && near($sim->r['out'], 4.88), 'T6 MinDis 3000 gegen LimDis 1000 -> 1000 W');
$sim = new Gen24Sim();
$st = [];
$set = settingsOf(['MinChg_Mode' => 2, 'MinChg_Manual_W' => 4000, 'MinChg_Manual_TargetSOC' => 100, 'MinDis_Mode' => 2, 'MinDis_Manual_W' => 3000, 'MinDis_Manual_FloorSOC' => 20]);
$r = run($ctl, $sim, snap(50), $set, $st, $live);
check($sim->r['mod'] === 2 && near($sim->r['out'], -19.53), 'T6 MinChg und MinDis gleichzeitig -> MinChg gewinnt');
check(count($r['warnings']) === 1, 'T6 Warnung bei beiden Mindestfunktionen');
$sim = new Gen24Sim();
$st = [];
$set = settingsOf(['LimChg_Mode' => 2, 'LimChg_Manual_W' => 3000, 'LimDis_Mode' => 2, 'LimDis_Manual_W' => 1000]);
run($ctl, $sim, snap(50), $set, $st, $live);
check($sim->r['mod'] === 3 && near($sim->r['in'], 14.65) && near($sim->r['out'], 4.88), 'T6 LimChg und LimDis gleichzeitig gueltig');

// ---------- T7: beide Richtungen 0 ----------
$sim = new Gen24Sim();
$st = [];
$set = settingsOf(['LimChg_Mode' => 2, 'LimChg_Manual_W' => 0, 'LimDis_Mode' => 2, 'LimDis_Manual_W' => 0]);
run($ctl, $sim, snap(50), $set, $st, $live);
check($sim->r['mod'] === 3 && near($sim->r['in'], 0) && near($sim->r['out'], 0.24), 'T7 beide gesperrt -> Entladung auf Fallback 50 W (' . $sim->r['out'] . ' %)');

// ---------- T8: Begrenzung auf 9500 W ----------
$sim = new Gen24Sim();
$st = [];
$set = settingsOf(['MinChg_Mode' => 2, 'MinChg_Manual_W' => 12000, 'MinChg_Manual_TargetSOC' => 100]);
run($ctl, $sim, snap(50), $set, $st, $live);
check(near($sim->r['out'], -46.39), 'T8 12000 W auf 9500 W begrenzt = -46.39 % (' . $sim->r['out'] . ')');

// ---------- T9/T10: Fehlerfaelle ----------
$sim = new Gen24Sim();
$sim->r = ['mod' => 3, 'in' => 20.0, 'out' => -10.0, 'chaGri' => 1, 'minRsv' => 10.0, 'rvrt' => 900];
$st = [];
$s = snap(50);
$s->socAgeSec = 120.0;
$r = run($ctl, $sim, $s, settingsOf(['MinChg_Mode' => 2, 'MinChg_Manual_W' => 1000]), $st, $live);
check($r['status'] === 'Fehler' && $sim->r['mod'] === 0 && near($sim->r['in'], 100) && near($sim->r['out'], 100), 'T9 veralteter SOC -> Freigabe');
$sim = new Gen24Sim();
$r = run($ctl, $sim, snap(50, 0.0), settingsOf(['MinChg_Mode' => 2, 'MinChg_Manual_W' => 1000]), $st, $live);
check($r['status'] === 'Fehler' && $sim->r['mod'] === 0, 'T10 WChaMax 0 -> Freigabe');

// ---------- T11: Eigentum / Beobachten ----------
$sim = new Gen24Sim();
$sim->r['mod'] = 2;
$sim->r['out'] = 10.0;
$st = [];
$set = settingsOf(['LimChg_Mode' => 2, 'LimChg_Manual_W' => 3000]);
$r = run($ctl, $sim, snap(50), $set, $st, ['ownIn' => true, 'ownOut' => false]);
check($sim->r['mod'] === 3 && near($sim->r['in'], 14.65) && near($sim->r['out'], 10.0), 'T11 nur InWRte-Seite: OutWRte-Seite und Bit 1 bleiben');
$sim = new Gen24Sim();
$st = [];
$r = run($ctl, $sim, snap(50), $set, $st, []);
check($r['writes'] === [] && $r['status'] === 'Beobachten' && count($r['wouldWrite']) > 0, 'T11 Beobachten: keine Writes, wouldWrite gefuellt');
$sim->r['mod'] = 2;
$sim->r['out'] = -20.0;
$r = $ctl->step(snap(50), $set, $st, regsOf($sim), ['ownIn' => true, 'ownOut' => false]);
check($r['writes'] === [] && count($r['warnings']) > 0, 'T11 Gegenseite macht Ziel ungueltig -> nichts geschrieben');

// ---------- T12: Heartbeat, Watchdog, Reserve ----------
$sim = new Gen24Sim();
$st = [];
$set = settingsOf(['LimChg_Mode' => 2, 'LimChg_Manual_W' => 3000]);
run($ctl, $sim, snap(50), $set, $st, array_merge($live, ['reserveSOC' => 25.0]));
check($sim->r['minRsv'] === 25.0 && $sim->r['rvrt'] === 900, 'T12 Reserve 25 % und Watchdog 900 s gesetzt');
$r = run($ctl, $sim, snap(50), $set, $st, $live);
check($r['writes'] === [], 'T12 ohne Aenderung kein Write');
$r = run($ctl, $sim, snap(50), $set, $st, array_merge($live, ['forceAll' => true]));
check(count($r['writes']) === 3, 'T12 Heartbeat schreibt alle eigenen Register (' . count($r['writes']) . ')');
$sim2 = new Gen24Sim();
$r = run($ctl, $sim2, snap(50), settingsOf(), $st, array_merge($live, ['reserveSOC' => 25.0]));
check($r['writes'] === [] && $sim2->r['rvrt'] === 0, 'T12 im Normalbetrieb (Mod 0) wird weder Watchdog noch Reserve geschrieben');

// ---------- T13: Schema ----------
$schema = StorcRegistry::schema(StorcRegistry::defaultFunctions(3));
$idents = array_column($schema, 0);
check(count($idents) === count(array_unique($idents)), 'T13 Idents eindeutig (' . count($idents) . ' Variablen)');
check(in_array('MinChg_Manual_TargetSOC', $idents, true) && in_array('MinDis_Manual_FloorSOC', $idents, true), 'T13 Ziel-/Untergrenzen-SOC vorhanden');


// ---------- T15: Einspeisedeckel (12400 W, Marge 500 W) ----------
$setE = settingsOf(['MinDis_Mode' => 2, 'MinDis_Manual_W' => 5000, 'MinDis_Manual_FloorSOC' => 20]);
function snapE(float $soc, ?float $export, ?float $batt, ?float $age = 2.0): StorcSnapshot
{
    $s = snap($soc);
    $s->gridExportW = $export;
    $s->batteryW = $batt;
    $s->gridAgeSec = $age;
    return $s;
}
$propsE = array_merge($live, ['maxExportW' => 12400.0]);
$sim = new Gen24Sim();
$st = [];
run($ctl, $sim, snapE(60, 10000, 0), $setE, $st, $propsE);
check($sim->r['mod'] === 1 && near($sim->r['in'], -9.28), 'T15 Einspeisung 10000 W, Batterie 0: MinDis auf 1900 W gekuerzt (' . $sim->r['in'] . ' %)');
run($ctl, $sim, snapE(60, 11900, -1900), $setE, $st, $propsE);
check(near($sim->r['in'], -9.28), 'T15 Regelkreis stabil: Entladung 1900 W, Einspeisung 11900 W bleibt bei 1900 W');
$r = run($ctl, $sim, snapE(60, 13000, -1900), $setE, $st, $propsE);
check(near($sim->r['in'], -3.91), 'T15 Einspeisung 13000 W bei 1900 W Entladung: MinDis auf 800 W reduziert (' . $sim->r['in'] . ' %)');
$r = run($ctl, $sim, snapE(60, 13000, 0), $setE, $st, $propsE);
check($sim->r['mod'] === 0 && count($r['warnings']) > 0, 'T15 Einspeisung ueber Grenze durch PV allein: MinDis aus');
$r = run($ctl, $sim, snapE(60, 2000, 0), $setE, $st, $propsE);
check(near($sim->r['in'], -24.41), 'T15 viel Platz: volle 5000 W');
$r = run($ctl, $sim, snapE(60, null, 0), $setE, $st, $propsE);
check($sim->r['mod'] === 0 && count($r['warnings']) > 0, 'T15 Netzdaten fehlen: MinDis ignoriert, Warnung');
$r = run($ctl, $sim, snapE(60, 2000, 0, 120.0), $setE, $st, $propsE);
check($sim->r['mod'] === 0, 'T15 Netzdaten veraltet: MinDis ignoriert');
$r = run($ctl, $sim, snapE(60, 13000, 0, 2.0), $setE, $st, $live);
check(near($sim->r['in'], -24.41), 'T15 Deckel aus (maxExportW null): keine Kuerzung');

// ---------- T16: Untergrenze mindestens Reserve (F14) ----------
$setR = settingsOf(['MinDis_Mode' => 2, 'MinDis_Manual_W' => 3000, 'MinDis_Manual_FloorSOC' => 10, 'Reserve_SOC' => 25]);
$sim = new Gen24Sim();
$st = [];
run($ctl, $sim, snap(20), $setR, $st, $live);
check($sim->r['mod'] === 0, 'T16 SOC 20 unter Reserve 25: keine erzwungene Entladung');
run($ctl, $sim, snap(27), $setR, $st, $live);
check($sim->r['mod'] === 1, 'T16 SOC 27 ueber Reserve + Hysterese: aktiv');
check(count(StorcRegistry::globalSchema()) === 1 && StorcRegistry::globalSchema()[0][0] === 'Reserve_SOC', 'T16 globale Settings: Reserve_SOC');

// ---------- T17: Wallbox Discharge Limit (WbDis) ----------
function snapW(float $soc, ?float $wb, int $now, ?float $imp = null, ?float $exp = null, ?float $batt = null): StorcSnapshot
{
    $s = snap($soc);
    $s->wallboxW = $wb;
    $s->now = $now;
    $s->gridImportW = $imp;
    $s->gridExportW = $exp;
    $s->batteryW = $batt;
    $s->gridAgeSec = 2.0;
    return $s;
}
$schemaW = array_column(StorcRegistry::schema(StorcRegistry::defaultFunctions(3)), null, 0);
check(isset($schemaW['WbDis_Mode'], $schemaW['WbDis_Manual_W'], $schemaW['WbDis_StartW'], $schemaW['WbDis_StopDelaySec'], $schemaW['WbDis_Stufe3_W']),
    'T17 Schema: WbDis-Variablen vorhanden');
check($schemaW['WbDis_StartW'][3] === 1000.0 && $schemaW['WbDis_StopDelaySec'][3] === 300 && $schemaW['WbDis_Mode'][3] === 0,
    'T17 Standard: Start 1000 W, Stop-Verzoegerung 300 s, Mode OFF');
check($schemaW['WbDis_Stufe1_SOC'][3] === 95 && $schemaW['WbDis_Stufe1_W'][3] === 1500.0 && $schemaW['WbDis_Stufe2_SOC'][3] === 85
    && $schemaW['WbDis_Stufe2_W'][3] === 100.0 && $schemaW['WbDis_Stufe3_W'][3] === -1.0, 'T17 Standard-Stufen 95 %/1500 W, 85 %/100 W, Stufe 3 aus');
check($schemaW['WbDis_Stufe1_SOC'][1] === 'Wallbox Discharge Limit Stufe 1 unter SOC', 'T17 Name "Stufe 1 unter SOC"');

// MANUELL mit Ladeerkennung und Ende-Verzoegerung
$set = settingsOf(['WbDis_Mode' => 2]);   // Manual_W 400
$sim = new Gen24Sim();
$st = [];
run($ctl, $sim, snapW(50, 0, 1000), $set, $st, $live);
check($sim->r['mod'] === 0, 'T17 MANUELL: Auto laedt nicht -> kein Limit');
run($ctl, $sim, snapW(50, 900, 1002), $set, $st, $live);
check($sim->r['mod'] === 0, 'T17 900 W unter Start 1000 W -> keine Ladung');
$r = run($ctl, $sim, snapW(50, 1500, 1005), $set, $st, $live);
check($sim->r['mod'] === 2 && near($sim->r['out'], 1.95), 'T17 Ladung erkannt -> 400 W (' . $sim->r['out'] . ' %)');
check(!empty($r['state']['WbDis']['chg']) && strpos($r['requests']['WbDis']->reason ?? '', 'Auto laedt') !== false, 'T17 Zustand chg und Begruendung "Auto laedt"');
run($ctl, $sim, snapW(50, 0, 1010), $set, $st, $live);
check($sim->r['mod'] === 2, 'T17 Pause: Limit bleibt waehrend der Verzoegerung');
run($ctl, $sim, snapW(50, null, 1309), $set, $st, $live);
check($sim->r['mod'] === 2, 'T17 299 s unter Schwelle (Wert fehlt): Limit bleibt');
$r = run($ctl, $sim, snapW(50, 0, 1310), $set, $st, $live);
check($sim->r['mod'] === 0 && empty($r['state']['WbDis']['chg']), 'T17 300 s unter Schwelle: Ladung beendet, Freigabe');
run($ctl, $sim, snapW(50, 2000, 1400), $set, $st, $live);
run($ctl, $sim, snapW(50, 0, 1500), $set, $st, $live);
run($ctl, $sim, snapW(50, 1200, 1600), $set, $st, $live);
run($ctl, $sim, snapW(50, 0, 1899), $set, $st, $live);
check($sim->r['mod'] === 2, 'T17 kurzer Wiederanstieg setzt die Verzoegerung zurueck');

// OFF: Ladeerkennung laeuft weiter, aber kein Limit
$st = [];
$sim = new Gen24Sim();
$r = run($ctl, $sim, snapW(50, 5000, 1000), settingsOf(), $st, $live);
check($sim->r['mod'] === 0 && !empty($r['state']['WbDis']['chg']), 'T17 OFF: Ladung erkannt, aber kein Limit');

// AUTO mit Standard-Stufen ("unter SOC")
$set = settingsOf(['WbDis_Mode' => 1]);
$sim = new Gen24Sim();
$st = [];
run($ctl, $sim, snapW(96, 5000, 1000), $set, $st, $live);
check($sim->r['mod'] === 0, 'T17 AUTO SOC 96: keine Stufe erreicht');
run($ctl, $sim, snapW(90, 5000, 1005), $set, $st, $live);
check($sim->r['mod'] === 2 && near($sim->r['out'], 7.32), 'T17 AUTO SOC 90: Stufe 1 1500 W (' . $sim->r['out'] . ' %)');
run($ctl, $sim, snapW(80, 5000, 1010), $set, $st, $live);
check(near($sim->r['out'], 0.49), 'T17 AUTO SOC 80: Stufe 2 100 W');
run($ctl, $sim, snapW(80, 0, 1015), $set, $st, $live);
check(near($sim->r['out'], 0.49), 'T17 AUTO: Stufe bleibt in der Verzoegerung');

// Zusammenspiel mit LimDis: kleineres Limit gewinnt
$set = settingsOf(['WbDis_Mode' => 2, 'LimDis_Mode' => 2, 'LimDis_Manual_W' => 200]);
$sim = new Gen24Sim();
$st = [];
run($ctl, $sim, snapW(50, 5000, 1000), $set, $st, $live);
check(near($sim->r['out'], 0.98), 'T17 LimDis 200 W und WbDis 400 W -> 200 W');
$set['LimDis_Manual_W'] = 3000;
run($ctl, $sim, snapW(50, 5000, 1005), $set, $st, $live);
check(near($sim->r['out'], 1.95), 'T17 LimDis 3000 W und WbDis 400 W -> 400 W');

// DYNAMISCH: Haus ohne Wallbox = Bezug - Einspeisung - Batterie(+ = Laden) - Wallbox
$set = settingsOf(['WbDis_Mode' => 3]);
$sim = new Gen24Sim();
$st = [];
$r = run($ctl, $sim, snapW(50, 11000, 2000, 10000, 0, -2000), $set, $st, $live);
check($sim->r['mod'] === 2 && near($sim->r['out'], 4.88), 'T17 DYN: 10000 + 2000 - 11000 = 1000 W (' . $sim->r['out'] . ' %)');
check(strpos($r['requests']['WbDis']->reason, 'dynamisch max 1000 W') !== false, 'T17 DYN Begruendung');
run($ctl, $sim, snapW(50, 11000, 2005, 10150, 0, -2000), $set, $st, $live);
check(near($sim->r['out'], 4.88), 'T17 DYN: +150 W (gerundet 1200) unter Totband 300 W -> bleibt 1000 W');
run($ctl, $sim, snapW(50, 11000, 2010, 10400, 0, -2000), $set, $st, $live);
check(near($sim->r['out'], 6.84), 'T17 DYN: +400 W -> sofort 1400 W');
run($ctl, $sim, snapW(50, 11000, 2020, 9900, 0, -2000), $set, $st, $live);
check(near($sim->r['out'], 6.84), 'T17 DYN: -500 W, Absenkung erst nach 30 s');
run($ctl, $sim, snapW(50, 11000, 2040, 9900, 0, -2000), $set, $st, $live);
check(near($sim->r['out'], 4.39), 'T17 DYN: nach 30 s auf 900 W');
run($ctl, $sim, snapW(50, 11000, 2045, 9000, 2000, 0), $set, $st, $live);
check(near($sim->r['out'], 4.39), 'T17 DYN: negativer Bedarf (PV-Ueberschuss) -> 0, aber Haltezeit');
run($ctl, $sim, snapW(50, 11000, 2075, 9000, 2000, 0), $set, $st, $live);
check($sim->r['mod'] === 2 && near($sim->r['out'], 0.0), 'T17 DYN: PV-Ueberschuss -> Entladung gesperrt (0 W)');
$s = snapW(50, 11000, 2080, 10000, 0, -2000);
$s->gridAgeSec = 60.0;
$r = run($ctl, $sim, $s, $set, $st, $live);
check(near($sim->r['out'], 1.95) && strpos($r['requests']['WbDis']->reason, 'Ersatzwert') !== false, 'T17 DYN: Netzdaten veraltet -> Ersatzwert Manual_W 400 W');
$s = snapW(50, 11000, 2085, 10000, 0, null);
run($ctl, $sim, $s, $set, $st, $live);
check(near($sim->r['out'], 1.95), 'T17 DYN: Batterieleistung fehlt -> Ersatzwert');
$set['WbDis_Manual_W'] = -1;
run($ctl, $sim, snapW(50, 11000, 2090, null, null, null), $set, $st, $live);
check($sim->r['mod'] === 0, 'T17 DYN: ohne Netzdaten und Ersatzwert -1 -> kein Limit');

// ---------- T14: Zufallstests (Fuzz) ----------
mt_srand(20261121);
$vals = [-1, 0, 100, 500, 1000, 2000, 3000, 5000, 9500, 12000];
$sim = new Gen24Sim();
$st = [];
$funcs = ['MinChg', 'LimChg', 'LimDis', 'MinDis', 'WbDis'];
$wbVals = [null, 0.0, 800.0, 1500.0, 11000.0];
$iterations = 30000;
$exceptions = 0;
$invalid = 0;
$bothZero = 0;
$mismatch = 0;
for ($n = 0; $n < $iterations; $n++) {
    $set = settingsOf();
    foreach ($funcs as $fn) {
        $set[$fn . '_Mode'] = mt_rand(0, 2);
        $set[$fn . '_Manual_W'] = $vals[mt_rand(0, count($vals) - 1)];
        for ($i = 1; $i <= 3; $i++) {
            $set[$fn . '_Stufe' . $i . '_W'] = $vals[mt_rand(0, count($vals) - 1)];
            $set[$fn . '_Stufe' . $i . '_SOC'] = mt_rand(0, 100);
        }
    }
    $set['MinChg_Manual_TargetSOC'] = mt_rand(0, 100);
    $set['MinDis_Manual_FloorSOC'] = mt_rand(0, 100);
    $set['WbDis_Mode'] = mt_rand(0, 3);
    $set['WbDis_StopDelaySec'] = mt_rand(0, 1) ? 0 : 300;
    $soc = mt_rand(0, 1000) / 10;
    $fs = snap($soc);
    $fs->now = 1000000 + $n * 5;
    $fs->wallboxW = $wbVals[mt_rand(0, count($wbVals) - 1)];
    if (mt_rand(0, 3) > 0) {
        $fs->gridImportW = (float)mt_rand(0, 15000);
        $fs->gridExportW = (float)mt_rand(0, 12000);
        $fs->batteryW = (float)mt_rand(-9500, 9500);
        $fs->gridAgeSec = (float)mt_rand(0, 30);
    }
    $ownIn = (bool)mt_rand(0, 1);
    $ownOut = (bool)mt_rand(0, 1);
    $props = ['ownIn' => $ownIn, 'ownOut' => $ownOut, 'forceAll' => mt_rand(0, 9) === 0, 'reserveSOC' => mt_rand(0, 1) ? 25.0 : null];
    try {
        $r = $ctl->step($fs, $set, $st, regsOf($sim), $props);
        $st = $r['state'];
        $sim->apply($r['writes']);
    } catch (Exception $e) {
        $exceptions++;
        if ($exceptions <= 3) {
            echo 'EXC: ' . $e->getMessage() . "\n";
        }
        $sim = new Gen24Sim();
        $st = [];
        continue;
    }
    $reg = $sim->r;
    if (($reg['mod'] & 3) === 3 && (-$reg['in']) > $reg['out'] + 0.0051) {
        $invalid++;
    }
    if (($reg['mod'] & 3) === 3 && $reg['in'] == 0 && $reg['out'] == 0) {
        $bothZero++;
    }
    if ($ownIn && $ownOut && $r['target']->error === null && $r['status'] !== 'Fehler') {
        $t = $r['target'];
        if ($reg['mod'] !== $t->mod || !near($reg['in'], $t->rateIn()) || !near($reg['out'], $t->rateOut())) {
            $mismatch++;
            if ($mismatch <= 3) {
                echo 'MISMATCH: ' . json_encode($reg) . ' <> mod ' . $t->mod . ' in ' . $t->rateIn() . ' out ' . $t->rateOut() . "\n";
            }
        }
    }
    if (mt_rand(0, 20) === 0) {
        $sim->r = ['mod' => mt_rand(0, 1) ? 0 : 1, 'in' => 100.0, 'out' => 100.0, 'chaGri' => mt_rand(0, 1), 'minRsv' => 10.0, 'rvrt' => 0];
    }
}
check($exceptions === 0, "T14 Fuzz: keine Exception 3 in $iterations Zyklen (gefunden: $exceptions)");
check($invalid === 0, "T14 Fuzz: Fenster nie ungueltig (gefunden: $invalid)");
check($bothZero === 0, "T14 Fuzz: nie beide Richtungen 0 W (gefunden: $bothZero)");
check($mismatch === 0, "T14 Fuzz: Register entsprechen dem Ziel bei voller Eigentuemerschaft (gefunden: $mismatch)");

echo "\n$count Pruefungen, $fail fehlgeschlagen\n";
exit($fail === 0 ? 0 : 1);
