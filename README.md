# IPS_PG-StorageController (Phase 1 Kern + Phase 2 Modul)

Kern (`libs/`): reines PHP (7.4 bis 8.x), keine IPS-Abhaengigkeit.
Modul (`StorageController/`): ruft nur `StorcController::step()` auf und fuehrt die Schreibliste aus.
Standard nach der Installation ist **Beobachten**: ohne Haken bei `OwnInSide` und `OwnOutSide` wird nichts geschrieben.

## Aufbau

| Datei | Aufgabe |
|---|---|
| `libs/Snapshot.php` | normalisierte Eingaenge (SOC, WChaMax, Batterieleistung, Netz, PV) mit Frische-Pruefung |
| `libs/Request.php` | Forderung einer Funktion (Obergrenze/Mindestwert je Richtung, Stufe) |
| `libs/Functions/*.php` | die Funktionen: `MinBatteryCharge`, `LimitBatteryCharge`, `LimitBatteryDischarge`, `MinBatteryDischarge`, `WallboxDischargeLimit` |
| `libs/Registry.php` | Funktionsliste und Settings-Schema (daraus legt das Modul die Variablen an) |
| `libs/Arbiter.php` | loest Forderungen zu einem Zielzustand auf (Konfliktregeln F1/F2, Fenster-Pruefung) |
| `libs/Actuator.php` | plant die Modbus-Writes (Reihenfolge, Bit-Merge, Eigentum, Watchdog, Reserve, Reserve) |
| `libs/Controller.php` | ein Zyklus: Funktionen -> Arbiter -> Actuator-Plan, liefert Status und Log |
| `tests/Gen24Sim.php`, `tests/run.php` | GEN24-Simulator (Exception bei ungueltigem Fenster) und Tests |

Neue Funktion (Spitzenkappung, Wallbox, Forecast): neue Klasse von `StorcFunctionBase` plus Eintrag in `StorcRegistry`.
Arbiter, Actuator und Controller bleiben unveraendert, spaetere Stufen (z. B. `STAGE_OVERRIDE`) sind in `StorcRequest` vorbereitet.

## Installation

1. Ordner `IPS_PG-StorageController` nach `<Symcon>/modules/` kopieren (Windows: `C:\ProgramData\Symcon\modules`), im Module Control neu laden oder Dienst neu starten.
2. Instanz **Storage Controller** anlegen und im Formular zuordnen (Objekt-IDs der Anlage, Stand 28.11.2026):

   | Feld | ID | Variable |
   |---|---|---|
   | Batterie-SOC | 53454 | 124 Storage, 40362_ChaState |
   | WChaMax | 52940 | 124 Storage, 40356_WChaMax |
   | Batterieleistung | 23730 | 160 MPPT, BatteryPower |
   | Netzbezug | 52482 | MASTER Grid Smart Meter, P_1_7_0 |
   | Netzeinspeisung | 39246 | MASTER Grid Smart Meter, P_2_7_0 |
   | Aktive Quelle | 48022 | MASTER Grid Smart Meter, Source |
   | Trigger | 56304 | MASTER Grid Smart Meter, LastUpdate |
   | PV gesamt | 44038 | PV Gesamt : AC Power [Calc] |
   | StorCtl_Mod | 34113 | 124 Storage, 40359 |
   | InWRte | 13367 | 124 Storage, 40367 |
   | OutWRte | 41633 | 124 Storage, 40366 |
   | ChaGriSet | 30306 | 124 Storage, 40371 (nur lesen) |
   | MinRsvPct | 23856 | 124 Storage, 40361 |
   | RvrtTms | 19254 | 124 Storage, 40369 |
   | Lebenszeichen 124 | 41356 | 124 Storage, VA_LastUpdate |
   | Lebenszeichen 160 | 45508 | 160 MPPT, VA_LastUpdate |
   | Wallbox-Leistung | 29002 | PowerMeter #08 F80 (MEC), Leistung Gesamt |

3. Beobachten: Variablen `State`, `Decision_Reason`, `Warnings`, `WouldWrite` pruefen. Alle `*_Mode` stehen zu Beginn auf 0 (OFF).
   Erwartung beim ersten Beobachten: `WouldWrite` zeigt nur `mod=0` (StorCtl_Mod steht derzeit auf 1 ohne Wirkung).
4. Live: alte Bloecke abschalten, nichts mehr auf die virtuellen Adressen von 124 Storage schreiben, dann `OwnInSide` und `OwnOutSide` aktivieren.

## Takt, Netzdaten und Freigabe

- Zyklus bei jedem Update von `LastUpdate` des MASTER Grid Smart Meter (alle 5 s, als Letztes geschrieben, damit sind 1.7.0 und 2.7.0 desselben Laufs schon da).
  Ohne Trigger-Variable: Netzbezug, sonst SOC. Der Timer (`CycleSec`, 10 s) laeuft nur, wenn der Trigger ausbleibt.
- `Source = 0` (keine gueltige Quelle): Netzdaten gelten sofort als ungueltig, Min Battery Discharge wird bei aktivem Einspeisedeckel ausgesetzt, Warnung.
- Frische: SOC und Register hoechstens 15 s (`SocMaxAgeSec`), Netzdaten und Batterieleistung hoechstens 15 s (`GridMaxAgeSec`).
  Das Symcon-Modbus-Geraet schreibt eine Variable nur bei Aenderung oder wenn sie aelter als 60 s ist (Doku „Vorlagen“).
  Konstante Register wirken deshalb bis zu 60 s alt. Darum zaehlt das Alter der Lebenszeichen-Variable `VA_LastUpdate`
  (`StorageAliveVar` fuer SOC und Register, `MpptAliveVar` fuer die Batterieleistung). Ohne Zuordnung gilt das Alter der Variable selbst.
- Freigabe: beim Deaktivieren und beim Entfernen eines Eigentums-Hakens gibt das Modul die betroffene Seite frei (Bit loeschen, Rate 100 %).
  Beim Loeschen der Instanz oder beim Herunterfahren von IP-Symcon greift der Watchdog (RvrtTms 900 s).

## Modul Energy Report (Praefix STORR, 07.12.2026)

Zweites Modul der Bibliothek (`EnergyReport/`, Kern `libs/Report/EnergyReport.php`). Liest nur, schreibt nie auf den GEN24.
Takt wie der Controller: Trigger auf `LastUpdate` des MASTER Grid Smart Meter, Timer `CycleSec` als Ersatz.

- **Viertelstunden (Leistungspreis):** Mittel der Bezugsleistung (P_1_7_0) je fester Viertelstunde, Monatsmaximum mit Zeitpunkt,
  Vormonat, geschaetzter Leistungspreis (Anteil bis 10 kW 2,57 EUR, darueber 3,86 EUR je kW und Monat, mindestens 2 kW, kW auf 2 Stellen).
  Eine Viertelstunde zaehlt zum Monat ihres Beginns (23:45-24:00 gehoert zum alten Monat). Ohne gueltige Netzdaten
  (Source 0 oder aelter als `GridMaxAgeSec`) fehlt die Zeit; mit weniger als 50 % Abdeckung zaehlt die Viertelstunde nicht.
  Pausen ueber 30 s (z. B. IPS-Neustart) werden nicht ueberbrueckt.
- **Wallbox:** Ladung ab `WbStartW` (1000 W), Ende nach `WbStopDelaySec` (300 s) darunter. Je Takt: Netz = min(Wallbox, Bezug),
  Batterie = min(Rest, Batterie-Entladung), PV = Rest. Ohne gueltigen Bezug zaehlt alles als Netz.
  Kosten: Netz x (Energiepreis + Netzentgelte + Abgaben), PV und Batterie x Einspeiseverguetung (Variable oder fester Wert).
  Summen fuer laufende Ladung, Monat, Jahr und gesamt (Start bei 0), letzte Ladung als Text, Liste der letzten 20 Ladungen als HTML.
- Zuordnung: Netzbezug 52482, Source 48022, Trigger 56304, Batterie 23730, Lebenszeichen 45508, Wallbox 29002,
  Energiepreis 48332, Netzentgelte 54190, Abgaben 54157, Einspeiseverguetung: Variable oder fester Wert im Formular.
- Archivierung: Die Variablen fuer Monatsmaximum und Summen bei Bedarf selbst im Archiv aktivieren.
- Zustand: laufend im Puffer, dauerhaft im Attribut `State` (bei Ereignissen und alle 60 s).

## Tests ausfuehren

    php tests/run.php              # Kern: Funktionen, Arbiter, Actuator, Fuzz
    php tests/ModuleTest.php       # Modul gegen einen IPS-Mock und den GEN24-Simulator
    php tests/ReportTest.php       # Energy-Report-Kern (37 Pruefungen)
    php tests/ReportModuleTest.php # Energy-Report-Modul gegen einen IPS-Mock (24 Pruefungen)

Kern-Tests: 166 Pruefungen, darunter 30000 Zufallszyklen (Fuzz): keine Exception 3, Fenster nie ungueltig, nie beide Richtungen 0 W,
Register entsprechen bei voller Eigentuemerschaft dem Zielzustand.

## Annahmen und offene Punkte

- Normalbetrieb = Mod 0 (Automatik des GEN24), wenn keine Funktion etwas fordert.
- Standard-Dauerleistung Laden/Entladen: 9500 W (`maxChargeW`, `maxDischargeW`). `WChaMax` (20480 W) ist nur die Bezugsgroesse der Prozente.
- `reserveSOC` (Standard `null`) wird als MinRsvPct geschrieben, aber nur wenn Mod != 0. Ob MinRsvPct im Modbus-Modus die native Reservekapazitaet (25 %) ersetzt, ist am Geraet zu pruefen.
- ChaGriSet wird nie geschrieben (Entscheidung 22.11.2026). Steht das Register auf 0, enthaelt `warnings` bzw. das Log eine Warnung.
- Watchdog `rvrtSec` Standard 900 s, wird nur geschrieben, wenn Mod != 0.
- Einspeisedeckel (`MaxExportW`, Standard 12400 W, Marge 500 W): kuerzt Min Battery Discharge. Fehlen frische Netzdaten, wird Min Battery Discharge ignoriert.
- Hysterese je Funktion (17.12.2026): `<ID>_Hyst` (%, Profil `STORC.Hyst`), -1 = globale `SocHyst`. Gilt auch fuer WbDis und die Peak-Reserve.
  Namen: "SOC Hyst" (MinChg/MinDis, AUTO + MANUELL), "Stufen Hyst" (LimChg/LimDis/WbDis, nur AUTO), "Peak Shaving Reserve Hyst".
- Positionen (17.12.2026, `positionFor` im Modul): Reserve_SOC 10, MinChg 100, MinDis 150, LimChg 200, LimDis 250, WbDis 300, Peak 400,
  Status ab 600. Im Block: +0 Mode, +1/+2 Allgemein, +5/+6 MANUELL, +9 Hysterese, ab +10 Stufen. ApplyChanges setzt die Positionen
  per `IPS_SetPosition` auch bei bestehenden Variablen (RegisterVariable* setzt sie nur beim Anlegen).
- ONCE-Modes (17.12.2026) fuer Min Battery Charge und Min Battery Discharge: 3 AUTO-ONCE, 4 MANUELL-ONCE (Profil `STORC.ModeOnce`).
  Sind alle aktiven Stufen bzw. das Ziel erfuellt, liefert der Controller `modeOff` und das Modul stellt den Mode auf 0 (Debug "Once").
  Ein Mode-Wechsel setzt die Stufen-Zustaende zurueck.
- Stufen (AUTO): Es gilt der Wert der Stufe, in deren SOC-Bereich der SOC liegt, die Reihenfolge der Stufen ist egal, Hysterese 1 % bzw. `<ID>_Hyst`.
  Limit Battery Charge „ab SOC“ (SOC >= Schwelle), Limit Battery Discharge „unter SOC“ (SOC < Schwelle),
  Min Battery Charge „unter (Ziel-)SOC“ (SOC < Ziel), Min Battery Discharge „ueber (Untergrenze) SOC“ (SOC > Untergrenze).
  Die Variablennamen zeigen das an („Stufe 1 ab SOC“, „Stufe 1 max W“). Alte Standardnamen werden beim Uebernehmen umbenannt, eigene Namen bleiben.
- Debug (`DebugLevel`, Standard 1): 0 Aus, 1 Ereignisse (Target, Write mit altem/neuem Wert und Watt, Readback, Heartbeat,
  State, Warn, Release), 2 zusaetzlich eine Cycle-Zeile pro Zyklus mit Restzeit bis zum Heartbeat, 3 zusaetzlich Input, Regs,
  Func (Forderung je Funktion) und Plan. Fehler (fehlgeschlagener Write, Schreibsperre, Ausnahme) stehen unabhaengig davon
  im Meldungsfenster (KL_ERROR). Warnung, wenn bei eigener Seite und Mod != 0 laenger als 2/3 der Watchdog-Zeit kein Write kam.
- Modul-Test (94 Pruefungen) nutzt einen IPS-Mock. Er ersetzt keinen Test in echtem IP-Symcon: API-Semantik (RequestAction auf Modbus-Variablen, Profile, MessageSink) ist dort zu verifizieren.
- Readback: nach einem Write wartet das Modul 6 s, wiederholt bis zu 3-mal und sperrt dann das Schreiben (Button "Fehler zuruecksetzen").
- Wallbox Discharge Limit (`WbDis`, 07.12.2026): begrenzt die Batterie-Entladung nur, solange das Auto laedt
  (Start ab `WbDis_StartW` 1000 W, Ende nach `WbDis_StopDelaySec` 300 s darunter; fehlende oder veraltete Wallbox-Leistung
  zaehlt als "darunter"). Modes: 0 OFF, 1 AUTO (Stufen "unter SOC" wie LimDis), 2 MANUELL, 3 DYNAMISCH
  (Limit = Hausverbrauch ohne Wallbox abzueglich PV = Bezug - Einspeisung - Batterie - Wallbox, mind. 0, 100-W-Raster,
  Totband 300 W, Absenkung erst nach 30 s; ohne frische Netzdaten gilt `WbDis_Manual_W`). Status `Wallbox_Charging`,
  Warnung bei aktivem Mode ohne gueltige Wallbox-Leistung (`WallboxMaxAgeSec`, 30 s). Mit LimDis gilt das kleinere Limit.
- Spitzenkappung (`Peak`, 08.12.2026): Modes 0 OFF, 1 AUTO (Viertelstunden-Budget auf das Ziel, mind. 2 kW, optional dynamisch
  auf das Monatsmaximum), 2 MANUELL (feste Grenze `Peak_TargetW` 0-17000 W). Marge `Peak_MarginW` (300 W).
  Unter `Peak_ReserveSOC` wird die Entladung auf `Peak_ReserveW` begrenzt, das Netz liefert bis zur Grenze, die Batterie den Rest.
  Die Batterie darf den Ueberschuss ueber der Grenze auch gegen LimDis/WbDis liefern (Arbiter `STAGE_OVERRIDE`),
  Min Charge wird auf den freien Rest gekuerzt (`CAP_GRID_CHARGE`). `Peak_WallboxMode` 0 nimmt die Autoladung aus.
  Status: `Peak_Active`, `Peak_AllowedW`, `Peak_OverrideW`, `Peak_QuarterAvgW`, `Peak_MonthMaxW`.
- Nicht enthalten: Nachladen fuer die Spitzen-Reserve, Forecast (kommen spaeter).
- Beide Richtungen 0 W: Entladung auf `fallbackW` (50 W), laut Community lehnt der GEN24 beides auf 0 ab. Am Geraet zu verifizieren.
