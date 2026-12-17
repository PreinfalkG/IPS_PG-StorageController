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
function near(?float $a, float $b, float $eps = 0.006): bool
{
    return $a !== null && abs($a - $b) <= $eps;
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

// ---------- T18: Spitzenkappung (Peak) ----------
function snapP(float $soc, int $now, ?float $imp, ?float $exp, ?float $batt, ?float $wb = null): StorcSnapshot
{
    $s = snapW($soc, $wb, $now, $imp, $exp, $batt);
    return $s;
}
function outW(Gen24Sim $sim): ?float
{
    return ($sim->r['mod'] & 2) ? $sim->r['out'] / 100 * 20480 : null;
}
$schemaP = array_column(StorcRegistry::schema(StorcRegistry::defaultFunctions(3)), null, 0);
check(isset($schemaP['Peak_Mode'], $schemaP['Peak_TargetW'], $schemaP['Peak_MarginW'], $schemaP['Peak_DynTarget'], $schemaP['Peak_WallboxMode'],
    $schemaP['Peak_ReserveSOC'], $schemaP['Peak_ReserveW']) && !isset($schemaP['Peak_Manual_W']), 'T18 Schema: 7 Peak-Variablen, keine Stufen');
check($schemaP['Peak_TargetW'][3] === 5000.0 && $schemaP['Peak_MarginW'][3] === 300.0 && $schemaP['Peak_DynTarget'][3] === 1
    && $schemaP['Peak_WallboxMode'][3] === 0 && $schemaP['Peak_Mode'][3] === 0, 'T18 Standard: Ziel 5000, Marge 300, dynamisch, Wallbox ausnehmen, OFF');

// Override hebt LimDis an (Ergaenzung A, 08.12.2026)
$set = settingsOf(['Peak_Mode' => 2, 'LimDis_Mode' => 2, 'LimDis_Manual_W' => 1000]);
$sim = new Gen24Sim();
$st = [];
$r = run($ctl, $sim, snapP(70, 1000, 6000, 0, -1000), $set, $st, $live);   // Haus 7000 W, Batterie darf 1000
check(near(outW($sim), 2300, 5), 'T18 MANUELL: LimDis 1000 W auf 2300 W angehoben (Bedarf 7000 - erlaubt 4700) (' . outW($sim) . ')');
check(strpos(implode('; ', $r['target']->reasons), 'Limit 1000 W angehoben') !== false, 'T18 Begruendung nennt das angehobene Limit');
$set = settingsOf(['Peak_Mode' => 2]);
$sim = new Gen24Sim();
$st = [];
run($ctl, $sim, snapP(70, 1000, 0, 0, -7000), $set, $st, $live);
check($sim->r['mod'] === 0, 'T18 ohne anderes Limit: Entladung bleibt frei (Mod 0)');

// Spitzen-Reserve (Plan des Nutzers): unter Peak_ReserveSOC Netz bis Ziel, Ueberschuss aus der Batterie
$set = settingsOf(['Peak_Mode' => 2, 'Peak_ReserveSOC' => 40]);
$sim = new Gen24Sim();
$st = [];
run($ctl, $sim, snapP(35, 1000, 3000, 0, 0), $set, $st, $live);
check($sim->r['mod'] === 2 && near(outW($sim), 0, 1), 'T18 Reserve: Haus 3000 W unter Ziel -> Batterie haelt (0 W)');
$r = run($ctl, $sim, snapP(35, 1005, 8000, 0, 0), $set, $st, $live);
check(near(outW($sim), 3300, 5), 'T18 Reserve: Haus 8000 W -> Batterie 3300 W, Netz 4700 W (' . outW($sim) . ')');
run($ctl, $sim, snapP(35, 1010, 4700, 0, -3300), $set, $st, $live);
check(near(outW($sim), 3300, 5), 'T18 Regelkreis stabil (Batterie liefert, Bedarf unveraendert)');
run($ctl, $sim, snapP(35, 1015, 4700, 0, -2300), $set, $st, $live);   // Bedarf 7000
check(near(outW($sim), 3300, 5), 'T18 Absenkung erst nach 30 s');
run($ctl, $sim, snapP(35, 1040, 4700, 0, -2300), $set, $st, $live);
check(near(outW($sim), 2300, 5), 'T18 nach 30 s auf 2300 W');
run($ctl, $sim, snapP(35, 1045, 4800, 0, -2300), $set, $st, $live);   // +100 W
check(near(outW($sim), 2300, 5), 'T18 kleine Erhoehung (100 W) faengt die Marge ab');
run($ctl, $sim, snapP(35, 1050, 5000, 0, -2300), $set, $st, $live);   // +300 W
check(near(outW($sim), 2600, 5), 'T18 Erhoehung ab 200 W sofort (' . outW($sim) . ')');
run($ctl, $sim, snapP(41, 1055, 3000, 0, 0), $set, $st, $live);
check($sim->r['mod'] === 2, 'T18 SOC 41: Hysterese haelt die Reserve');
run($ctl, $sim, snapP(41.5, 1060, 3000, 0, 0), $set, $st, $live);
check($sim->r['mod'] === 0, 'T18 SOC 41,5: Reserve aus, GEN24 normal');
foreach ([[17000.0, 0.0, 'Ziel 17000 W: Batterie haelt komplett'], [0.0, 8000.0, 'Ziel 0 W: Batterie deckt alles']] as $c) {
    $sim = new Gen24Sim();
    $st = [];
    run($ctl, $sim, snapP(35, 1000, 8000, 0, 0), settingsOf(['Peak_Mode' => 2, 'Peak_ReserveSOC' => 40, 'Peak_TargetW' => $c[0]]), $st, $live);
    check(near(outW($sim), $c[1], 5), 'T18 ' . $c[2] . ' (' . outW($sim) . ')');
}
$sim = new Gen24Sim();
$st = [];
run($ctl, $sim, snapP(35, 1000, 3000, 0, 0), settingsOf(['Peak_Mode' => 2, 'Peak_ReserveSOC' => 40, 'Peak_ReserveW' => 150]), $st, $live);
check(near(outW($sim), 200, 60), 'T18 Peak_ReserveW 150 W (wach halten) (' . outW($sim) . ')');
$sim = new Gen24Sim();
$st = [];
$s = snapP(35, 1000, 8000, 0, 0);
$s->gridAgeSec = 60.0;
run($ctl, $sim, $s, settingsOf(['Peak_Mode' => 2, 'Peak_ReserveSOC' => 40]), $st, $live);
check($sim->r['mod'] === 2 && near(outW($sim), 0, 1), 'T18 Netzdaten veraltet: nur die Reserve wirkt');

// Wallbox: Mode 0 nimmt die Autoladung aus, Mode 1 laesst die Batterie decken
$set = settingsOf(['Peak_Mode' => 2, 'WbDis_Mode' => 2]);   // WbDis 400 W
$sim = new Gen24Sim();
$st = [];
run($ctl, $sim, snapP(70, 1000, 13600, 0, -400, 11000), $set, $st, $live);   // Haus 3000 + Auto 11000
check(near(outW($sim), 400, 5), 'T18 Wallbox ausnehmen: Haus 3000 W, Auto aus dem Netz, WbDis 400 W bleibt');
run($ctl, $sim, snapP(70, 1005, 17600, 0, -400, 11000), $set, $st, $live);   // Herd: Haus 7000
check(near(outW($sim), 2300, 5), 'T18 Wallbox ausnehmen: Hausspitze 7000 W -> Batterie 2300 W (' . outW($sim) . ')');
$set['Peak_WallboxMode'] = 1;
$sim = new Gen24Sim();
$st = [];
$r = run($ctl, $sim, snapP(70, 1000, 17600, 0, -400, 11000), $set, $st, $live);
check(near(outW($sim), 9500, 5) && strpos(implode(' ', $r['warnings']), 'Batterie muesste 13300 W liefern') !== false,
    'T18 Batterie deckt: 13300 W gefordert, 9500 W moeglich, Warnung (' . outW($sim) . ')');

// Netzladung (MinChg) nur bis zum freien Rest
$set = settingsOf(['Peak_Mode' => 2, 'MinChg_Mode' => 2, 'MinChg_Manual_W' => 5000, 'MinChg_Manual_TargetSOC' => 100]);
$sim = new Gen24Sim();
$st = [];
$r = run($ctl, $sim, snapP(50, 1000, 7000, 0, 5000), $set, $st, $live);   // Haus 2000, laedt 5000
check(near(outW($sim), -2700, 5) && strpos(implode(' ', $r['warnings']), 'MinChg 5000 W auf 2700 W gekuerzt') !== false,
    'T18 MinChg 5000 W auf 2700 W gekuerzt (4700 - 2000) (' . outW($sim) . ')');
run($ctl, $sim, snapP(50, 1005, 4700, 0, 2700), $set, $st, $live);
check(near(outW($sim), -2700, 5), 'T18 Netzladung stabil');
run($ctl, $sim, snapP(50, 1010, 7700, 0, 2700), $set, $st, $live);   // Haus jetzt 5000
check(near(outW($sim), 0, 5) || $sim->r['mod'] === 0, 'T18 Haus 5000 W: Netzladung sofort auf 0 (' . outW($sim) . ', Mod ' . $sim->r['mod'] . ')');
run($ctl, $sim, snapP(50, 1015, 2000, 0, 0), $set, $st, $live);   // Haus wieder 2000
check($sim->r['mod'] === 0 || near(outW($sim), 0, 5), 'T18 Erhoehung der Netzladung erst nach 30 s');
run($ctl, $sim, snapP(50, 1045, 2000, 0, 0), $set, $st, $live);
check(near(outW($sim), -2700, 5), 'T18 nach 30 s wieder 2700 W (' . outW($sim) . ')');

// AUTO: Viertelstunden-Budget im Regelkreis (LimDis 0 = Batterie sonst gesperrt)
function quarterRun(StorcController $c, array $set, int $q0, callable $house, array &$st, array $props, float &$battWs): float
{
    $sim = new Gen24Sim();
    $battWs = 0.0;
    $sumImp = 0.0;
    for ($t = $q0; $t < $q0 + 900; $t += 5) {
        $need = $house($t - $q0);
        $cap = outW($sim);
        $bat = $cap === null ? $need : min($need, max(0.0, $cap));
        $imp = $need - $bat;
        run($c, $sim, snapP(60, $t, $imp, 0, -$bat), $set, $st, $props);
        // nach dem Zyklus gilt der neue Wert fuer die naechsten 5 s
        $cap = outW($sim);
        $bat = $cap === null ? $need : min($need, max(0.0, $cap));
        $sumImp += ($need - $bat) * 5;
        $battWs += $bat * 5;
    }
    return $sumImp / 900;
}
$Q0 = mktime(10, 0, 0, 12, 8, 2026);
$spike = function (int $sec) { return ($sec >= 300 && $sec < 600) ? 8000.0 : 1800.0; };
$set = settingsOf(['Peak_Mode' => 1, 'LimDis_Mode' => 2, 'LimDis_Manual_W' => 0]);
$st = [];
$bAuto = 0.0;
$avg = quarterRun($ctl, $set, $Q0, $spike, $st, $live, $bAuto);
check($avg <= 5000, 'T18 AUTO: 5 min 8000 W, Viertelstundenmittel unter 5000 W (' . round($avg) . ' W)');
$setM = settingsOf(['Peak_Mode' => 2, 'LimDis_Mode' => 2, 'LimDis_Manual_W' => 0]);
$stM = [];
$bMan = 0.0;
$avgM = quarterRun($ctl, $setM, $Q0, $spike, $stM, $live, $bMan);
check($bAuto < $bMan * 0.8, 'T18 AUTO braucht weniger Batterie als MANUELL (' . round($bAuto / 3600) . ' Wh gegen ' . round($bMan / 3600) . ' Wh)');
check($avgM <= 5000, 'T18 MANUELL haelt das Mittel ebenfalls (' . round($avgM) . ' W)');
// Kurze Spitze nach einer ruhigen Phase: das gesparte Budget deckt sie, keine Batterie
$mid = function (int $sec) { return ($sec >= 480 && $sec < 600) ? 7500.0 : 1800.0; };
$st = [];
$bE = 0.0;
$avgE = quarterRun($ctl, $set, $Q0, $mid, $st, $live, $bE);
check($bE == 0.0 && $avgE < 5000, 'T18 AUTO: 2 min 7500 W nach 8 ruhigen Minuten kostet keine Batterie (' . round($avgE) . ' W)');
$stM = [];
$bMM = 0.0;
quarterRun($ctl, $setM, $Q0, $mid, $stM, $live, $bMM);
check($bMM > 0, 'T18 MANUELL nutzt dafuer Batterie (' . round($bMM / 3600) . ' Wh)');
// Hinweis: Das Restbudget wird gleichmaessig auf die Restzeit verteilt (Zukunft unbekannt). Am Anfang der
// Viertelstunde ist noch nichts gespart, AUTO verhaelt sich dort wie MANUELL.
$early = function (int $sec) { return $sec < 120 ? 8000.0 : 1800.0; };
$st = [];
$bE = 0.0;
quarterRun($ctl, $set, $Q0, $early, $st, $live, $bE);
$stM = [];
$bEM = 0.0;
quarterRun($ctl, $setM, $Q0, $early, $stM, $live, $bEM);
check($bE <= $bEM && $bE > 0, 'T18 AUTO: Spitze am Anfang wie MANUELL (' . round($bE / 3600) . ' gegen ' . round($bEM / 3600) . ' Wh)');
$late = function (int $sec) { return $sec >= 600 ? 9000.0 : 3000.0; };
$st = [];
$bL = 0.0;
$avgL = quarterRun($ctl, $set, $Q0, $late, $st, $live, $bL);
check($avgL <= 5000 && $bL > 0, 'T18 AUTO: lange Spitze am Ende, Mittel unter 5000 W (' . round($avgL) . ' W)');

// Dynamisches Ziel: nach einer Viertelstunde mit 9000 W wird bis 8700 W nicht mehr gekappt
$st = [];
$b = 0.0;
quarterRun($ctl, settingsOf(['LimDis_Mode' => 2, 'LimDis_Manual_W' => 0]), $Q0, function () { return 9000.0; }, $st, $live, $b);   // Peak OFF, misst trotzdem
$b = 0.0;
$avgD = quarterRun($ctl, $set, $Q0 + 900, function () { return 8000.0; }, $st, $live, $b);
check(near($st['Peak']['max']['w'] ?? 0.0, 9000.0, 60) && $b == 0.0 && near($avgD, 8000, 1), 'T18 dynamisches Ziel: 8000 W unter Monatsmaximum ~9000 W, keine Batterie ('
    . json_encode($st['Peak']['max'] ?? null) . ', Batterie ' . round($b / 3600) . ' Wh, Mittel ' . round($avgD) . ' W)');
$st2 = $st;
$b = 0.0;
quarterRun($ctl, array_merge($set, ['Peak_DynTarget' => 0]), $Q0 + 1800, function () { return 8000.0; }, $st2, $live, $b);
check($b > 0, 'T18 ohne dynamisches Ziel wird wieder auf 5000 W gekappt');
// Monatswechsel: Maximum vom November gilt im Dezember nicht
$st = [];
$b = 0.0;
$N = mktime(23, 45, 0, 11, 30, 2026);
quarterRun($ctl, settingsOf(['LimDis_Mode' => 2, 'LimDis_Manual_W' => 0]), $N, function () { return 9000.0; }, $st, $live, $b);
$b = 0.0;
quarterRun($ctl, $set, $N + 900, function () { return 8000.0; }, $st, $live, $b);
check($b > 0 && ($st['Peak']['mKey'] ?? '') === '2026-11', 'T18 neuer Monat: kein dynamisches Ziel aus dem Vormonat (' . round($b / 3600) . ' Wh Batterie)');

// ---------- T19: Hysterese je Funktion, AUTO-ONCE / MANUELL-ONCE ----------
$c19 = new StorcController(StorcRegistry::defaultFunctions(3));
$cyc = function (float $soc, array $set, array &$st) use ($c19, $live) {
    $sim = new Gen24Sim();
    $r = $c19->step(snap($soc), $set, $st, regsOf($sim), $live);
    $st = $r['state'];
    return $r;
};
$mc = settingsOf(['MinChg_Mode' => 1, 'MinChg_Stufe1_W' => 2600.0, 'MinChg_Stufe1_SOC' => 70, 'MinChg_Stufe2_W' => 2000.0, 'MinChg_Stufe2_SOC' => 85,
    'MinChg_Stufe3_W' => 1500.0, 'MinChg_Stufe3_SOC' => 90]);
$st = [];
$cyc(90.0, $mc, $st);
$r = $cyc(88.9, $mc, $st);
check($r['target']->minChargeActive && near($r['target']->outW, -1500.0, 0.1), 'T19 Hyst global 1 %: bei 88,9 % wieder 1500 W (Pendeln wie bisher)');
$mc['MinChg_Hyst'] = 10.0;
$st = [];
$cyc(90.0, $mc, $st);
$r = $cyc(80.5, $mc, $st);
check(!$r['target']->minChargeActive, 'T19 MinChg_Hyst 10 %: bei 80,5 % noch kein Nachladen');
$r = $cyc(79.9, $mc, $st);
check(near($r['target']->outW, -1500.0, 0.1), 'T19 MinChg_Hyst 10 %: unter 80 % Stufe 3 (1500 W)');
$r = $cyc(74.9, $mc, $st);
check(near($r['target']->outW, -2000.0, 0.1), 'T19 MinChg_Hyst 10 %: unter 75 % Stufe 2 (2000 W)');
$f19 = new StorcMinBatteryCharge(3);
check(near($f19->hyst(['MinChg_Hyst' => -1.0], 1.0), 1.0) && near($f19->hyst(['MinChg_Hyst' => 5.0], 1.0), 5.0) && near($f19->hyst([], 2.0), 2.0), 'T19 hyst(): -1/fehlend = global, sonst eigener Wert');
// LimDis mit eigener Hysterese
$ld = settingsOf(['LimDis_Mode' => 1, 'LimDis_Stufe1_W' => 0.0, 'LimDis_Stufe1_SOC' => 30, 'LimDis_Hyst' => 5.0]);
$st = [];
$cyc(29.0, $ld, $st);
$r = $cyc(34.0, $ld, $st);
check(near($r['target']->outW, 50.0, 0.1) || near($r['target']->outW, 0.0, 0.1), 'T19 LimDis_Hyst 5 %: bei 34 % gilt die Sperre noch');
$r = $cyc(35.1, $ld, $st);
check($r['target']->outW === null, 'T19 LimDis_Hyst 5 %: ueber 35 % frei');
// Peak-Reserve mit eigener Hysterese
$pk = settingsOf(['Peak_Mode' => 2, 'Peak_ReserveSOC' => 50, 'Peak_ReserveW' => 0.0, 'Peak_Hyst' => 4.0]);
$st = [];
$cyc(49.0, $pk, $st);
$cyc(53.0, $pk, $st);
check(!empty($st['Peak']['h']), 'T19 Peak_Hyst 4 %: Reserve haelt bei 53 %');
$cyc(54.5, $pk, $st);
check(empty($st['Peak']['h']), 'T19 Peak_Hyst 4 %: Reserve frei ueber 54 %');

// AUTO-ONCE MinChg
$mo = $mc;
$mo['MinChg_Mode'] = 3;
unset($mo['MinChg_Hyst']);
$st = [];
$r = $cyc(84.0, $mo, $st);
check(near($r['target']->outW, -2000.0, 0.1) && $r['modeOff'] === [] && strpos(implode(' ', $r['target']->reasons), '(einmal)') !== false, 'T19 AUTO-ONCE: 84 % -> Stufe 2, Grund mit (einmal)');
$r = $cyc(87.0, $mo, $st);
check(near($r['target']->outW, -1500.0, 0.1) && $r['modeOff'] === [], 'T19 AUTO-ONCE: 87 % -> Stufe 3');
$r = $cyc(90.0, $mo, $st);
check(!$r['target']->minChargeActive && isset($r['modeOff']['MinChg_Mode']), 'T19 AUTO-ONCE: 90 % erreicht -> modeOff MinChg_Mode');
check(!isset($r['state']['MinChg']['onceDone']), 'T19 onceDone wird nicht im Zustand gespeichert');
$st = [];
$r = $cyc(92.0, $mo, $st);
check(isset($r['modeOff']['MinChg_Mode']), 'T19 AUTO-ONCE: schon ueber allen Zielen -> sofort OFF');
$moEmpty = settingsOf(['MinChg_Mode' => 3]);
$st = [];
$r = $cyc(50.0, $moEmpty, $st);
check($r['modeOff'] === [], 'T19 AUTO-ONCE ohne aktive Stufe: kein Abschalten');
// Wechsel AUTO -> AUTO-ONCE knapp unter dem Ziel: alter "erreicht"-Zustand schaltet nicht sofort ab
$st = [];
$cyc(90.0, $mc + ['MinChg_Hyst' => 5.0], $st);
$r = $cyc(89.5, $mo, $st);
check(near($r['target']->outW, -1500.0, 0.1) && $r['modeOff'] === [], 'T19 Wechsel AUTO -> AUTO-ONCE bei 89,5 %: laedt noch auf 90 %');
// MANUELL-ONCE MinChg
$mm = settingsOf(['MinChg_Mode' => 4, 'MinChg_Manual_W' => 3000.0, 'MinChg_Manual_TargetSOC' => 60]);
$st = [];
$r = $cyc(55.0, $mm, $st);
check(near($r['target']->outW, -3000.0, 0.1) && $r['modeOff'] === [], 'T19 MANUELL-ONCE: 3000 W bis 60 %');
$r = $cyc(60.0, $mm, $st);
check(isset($r['modeOff']['MinChg_Mode']) && strpos($r['modeOff']['MinChg_Mode'], 'MANUELL-ONCE') !== false, 'T19 MANUELL-ONCE: Ziel erreicht -> OFF');
// MinDis AUTO-ONCE / MANUELL-ONCE
$dm = settingsOf(['MinDis_Mode' => 3, 'MinDis_Stufe1_W' => 3000.0, 'MinDis_Stufe1_SOC' => 60, 'MinDis_Stufe2_W' => 1000.0, 'MinDis_Stufe2_SOC' => 40, 'Reserve_SOC' => 25]);
$st = [];
$r = $cyc(70.0, $dm, $st);
check(near($r['target']->inW, -3000.0, 0.1) && $r['modeOff'] === [], 'T19 MinDis AUTO-ONCE: 70 % -> 3000 W');
$r = $cyc(50.0, $dm, $st);
check(near($r['target']->inW, -1000.0, 0.1) && $r['modeOff'] === [], 'T19 MinDis AUTO-ONCE: 50 % -> 1000 W');
$r = $cyc(40.0, $dm, $st);
check($r['target']->inW === null && isset($r['modeOff']['MinDis_Mode']), 'T19 MinDis AUTO-ONCE: 40 % erreicht -> OFF');
$dmm = settingsOf(['MinDis_Mode' => 4, 'MinDis_Manual_W' => 2000.0, 'MinDis_Manual_FloorSOC' => 50, 'Reserve_SOC' => 25]);
$st = [];
$r = $cyc(55.0, $dmm, $st);
check(near($r['target']->inW, -2000.0, 0.1) && $r['modeOff'] === [], 'T19 MinDis MANUELL-ONCE: 2000 W ueber 50 %');
$r = $cyc(50.0, $dmm, $st);
check(isset($r['modeOff']['MinDis_Mode']), 'T19 MinDis MANUELL-ONCE: Untergrenze erreicht -> OFF');
// unbekannter Mode bei MinChg = aus
$st = [];
$r = $cyc(50.0, settingsOf(['MinChg_Mode' => 7, 'MinChg_Manual_W' => 3000.0]), $st);
check(!$r['target']->minChargeActive && $r['modeOff'] === [], 'T19 unbekannter Mode 7: wie OFF');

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
    $set['MinChg_Mode'] = mt_rand(0, 4);
    $set['MinDis_Mode'] = mt_rand(0, 4);
    foreach (['MinChg', 'LimChg', 'LimDis', 'MinDis', 'WbDis', 'Peak'] as $fn) {
        $set[$fn . '_Hyst'] = [-1.0, 0.0, 1.0, 5.0, 10.0][mt_rand(0, 4)];
    }
    $set['MinChg_Manual_TargetSOC'] = mt_rand(0, 100);
    $set['MinDis_Manual_FloorSOC'] = mt_rand(0, 100);
    $set['WbDis_Mode'] = mt_rand(0, 3);
    $set['WbDis_StopDelaySec'] = mt_rand(0, 1) ? 0 : 300;
    $set['Peak_Mode'] = mt_rand(0, 2);
    $set['Peak_TargetW'] = (float)mt_rand(0, 170) * 100;
    $set['Peak_ReserveSOC'] = mt_rand(0, 1) ? 0 : mt_rand(0, 100);
    $set['Peak_ReserveW'] = (float)$vals[mt_rand(0, count($vals) - 1)];
    $set['Peak_WallboxMode'] = mt_rand(0, 1);
    $set['Peak_DynTarget'] = mt_rand(0, 1);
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
