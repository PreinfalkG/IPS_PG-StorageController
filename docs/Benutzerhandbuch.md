# Storage Controller NEW – Benutzerhandbuch

Modul `STORC` der Bibliothek IPS_PG-StorageController, Stand 17.12.2026 (Bibliothek 0.3).
Steuert die BYD-Batterie am Fronius GEN24 über SunSpec-Modbus Modell 124.

## 1. Grundprinzip

Sechs Funktionen stellen **Forderungen** an die Batterie. Ein **Arbiter** löst alle Forderungen zu genau einem
Zielzustand auf. Der **Actuator** schreibt diesen Zustand auf die GEN24-Register. Fordert keine Funktion etwas,
steht `StorCtl_Mod` auf 0, und der GEN24 regelt die Batterie selbst (Normalbetrieb).

| Register | Bedeutung | Wer schreibt dort |
|---|---|---|
| `OutWRte` (Bit 1) | Entladeseite: ≥ 0 = Entladung höchstens X, < 0 = Ladung mindestens X | LimDis, WbDis, Peak, MinChg |
| `InWRte` (Bit 0) | Ladeseite: ≥ 0 = Ladung höchstens X, < 0 = Entladung mindestens X | LimChg, MinDis |
| `MinRsvPct` | Reserve-SOC (`Reserve_SOC`, Standard 25 %) | nur bei Mod ≠ 0 |
| `InOutWRte_RvrtTms` | Watchdog 900 s: Ohne neuen Write fällt der GEN24 in den Normalbetrieb zurück | nur bei Mod ≠ 0 |
| `ChaGriSet` | Laden aus dem Netz | **wird nie geschrieben**, nur Warnung bei 0 |

Die Watt-Werte rechnet das Modul in Prozent von `WChaMax` (20 480 W) um. Begrenzt wird auf die Dauerleistung
`MaxChargeW` / `MaxDischargeW` (9500 W).

**Takt:** Ein Zyklus läuft bei jedem Update des MASTER Grid Smart Meter (`LastUpdate`, alle 5 s).
Bleibt das Update aus, übernimmt ein Timer (`CycleSec`, 10 s).

## 2. Gemeinsame Bedienung aller Funktionen

**Mode** je Funktion (Variable `<ID>_Mode`):

| Mode | Bedeutung |
|---|---|
| 0 OFF | Funktion fordert nichts |
| 1 AUTO | SOC-Stufen: Der aktuelle SOC wählt die Stufe |
| 2 MANUELL | fester Wert, unabhängig vom SOC; Mindestwerte nur bis Ziel- bzw. ab Untergrenzen-SOC |
| 3 DYNAMISCH | nur bei Wallbox Discharge Limit |
| 3 AUTO-ONCE | nur Min Battery Charge / Discharge: wie AUTO, aber nur einmal, danach Mode automatisch OFF |
| 4 MANUELL-ONCE | nur Min Battery Charge / Discharge: wie MANUELL, aber nur einmal, danach Mode automatisch OFF |

**ONCE-Modes:**
- Sind alle aktiven Stufen bzw. das Ziel erfüllt, stellt das Modul den Mode selbst auf OFF.
  - Bei MinChg: das höchste Ziel ist erreicht.
  - Bei MinDis: die niedrigste Untergrenze ist erreicht.
- Debug-Level 1 meldet das, z. B. „Once: MinChg AUTO-ONCE: alle Stufen erreicht (bis 90 %) -> Mode OFF“.
- Ein Wochenplan oder Skript setzt den Mode wieder auf 3 bzw. 4, z. B. täglich um 22 Uhr. So wird daraus „jede Nacht einmal auf 90 %“.
- Ist beim Einschalten schon alles erfüllt, geht der Mode sofort auf OFF.
- Bei einem Mode-Wechsel beginnen die Stufen neu. Ein Wechsel von AUTO auf AUTO-ONCE bei 89,5 % lädt also noch auf 90 %.
- Ohne aktive Stufe (alle Watt ≤ 0) schaltet nichts ab.

**Werte-Konvention:**

| Art | Wert | Bedeutung |
|---|---|---|
| Limits (LimChg, LimDis, WbDis) | −1 (im Slider −50) | aus |
| | 0 | sperren |
| | > 0 | höchstens so viele Watt |
| Mindestwerte (MinChg, MinDis) | ≤ 0 | aus |
| | > 0 | mindestens so viele Watt |

**Stufen:**
- Je Funktion gibt es 1–5 Stufen (Property `Steps`, Standard 3). Jede Stufe hat eine SOC-Schwelle und einen Wattwert.
- Die Reihenfolge der Stufen ist egal, es zählt nur die Schwelle.
- Alle Schwellen haben eine Hysterese. Dadurch springt eine Stufe am Schwellwert nicht hin und her.
  - Jede Funktion hat dafür eine eigene Variable `<ID>_Hyst` (in %, Schritt 0,5; Profil 0–100, weil Symcon ein „%“-Suffix relativ zu Min/Max anzeigt): `MinChg_Hyst`, `LimChg_Hyst`, `LimDis_Hyst`, `MinDis_Hyst`, `WbDis_Hyst`, `Peak_Hyst` (für die Spitzen-Reserve).
  - −1 (Standard) bedeutet: Es gilt die globale `SocHyst` aus dem Formular (1 %).
  - Der Name zeigt, wofür sie gilt:
    - „… SOC Hyst“ (MinChg, MinDis): AUTO und MANUELL, weil auch MANUELL einen Ziel- bzw. Untergrenzen-SOC hat.
    - „… Stufen Hyst“ (LimChg, LimDis, WbDis): nur die AUTO-Stufen.
    - „Peak Shaving Reserve Hyst“: nur die Spitzen-Reserve.

**Anordnung der Variablen:** Jede Funktion hat einen festen Block mit gleichem Aufbau:
- Blöcke: Reserve_SOC 10, Min Battery Charge 100, Min Battery Discharge 150, Limit Battery Charge 200, Limit Battery Discharge 250, Wallbox Discharge Limit 300, Peak Shaving 400, Status-Variablen ab 600.
- Aufbau im Block:
  - +0 Mode
  - +1/+2 Allgemein (WbDis Start W, Stop Delay)
  - +5/+6 MANUELL
  - +9 Hysterese
  - ab +10 die Stufen (SOC, W)
- „Übernehmen“ setzt die Positionen auch bei bestehenden Variablen neu.
  - Beispiel: Mit MinChg-Stufe 3 „1500 W bis 90 %“ und `MinChg_Hyst` = 10 lädt der Controller erst unter 80 % wieder nach. Bei 1 % wäre es schon unter 89 % (Pendeln 89/90 %).

Wochenpläne oder Skripte setzen einfach die Settings-Variablen. Das Modul liest sie in jedem Zyklus neu.

## 3. Die Funktionen

### 3.1 Min Battery Charge (`MinChg`) – Zwangsladung

Die Batterie lädt mit **mindestens** X W, auch aus dem Netz. Dazu wird `OutWRte` negativ gesetzt.

- **MANUELL:**
  - Lädt mit `MinChg_Manual_W`, bis `MinChg_Manual_TargetSOC` erreicht ist.
  - Die Ladung startet erst wieder, wenn der SOC unter Ziel − Hysterese fällt.
- **AUTO:**
  - Stufen „unter SOC“ (Standard 60/80/90 %). Es gilt die Stufe mit dem niedrigsten Ziel, das noch nicht erreicht ist.
  - Beispiel: Stufe 1 = 3000 W bis 60 %, Stufe 2 = 1000 W bis 80 %. Unter 60 % lädt die Batterie mit 3000 W, zwischen 60 und 80 % mit 1000 W.
- **AUTO-ONCE / MANUELL-ONCE:** einmal bis zum (höchsten) Ziel laden, danach Mode OFF und kein Nachladen.
- **Hinweise:**
  - Aus dem Ruhezustand (SLEEPING) braucht der GEN24 ca. 3 min, bis die Ladung wirkt (Live-Test 29.11.).
  - Limit Battery Charge (F1) und die Spitzenkappung können die Ladung kürzen (siehe Abschnitt 4).

### 3.2 Limit Battery Charge (`LimChg`) – Ladebegrenzung

Die Ladeleistung wird auf **höchstens** X W begrenzt, `InWRte` ≥ 0. Das schont die Batterie bei hohem SOC.
Bei 0 W ist das Laden gesperrt.

- **MANUELL:** fester Wert `LimChg_Manual_W`.
- **AUTO:**
  - Stufen „ab SOC“ (Standard 80/90/95 %). Eine Stufe gilt, sobald SOC ≥ Schwelle.
  - Sind mehrere Stufen erreicht, gilt die mit der **höchsten** Schwelle.
  - Beispiel: ab 80 % max 3000 W, ab 95 % max 500 W.

### 3.3 Limit Battery Discharge (`LimDis`) – Entladebegrenzung

Die Entladeleistung wird auf **höchstens** X W begrenzt, `OutWRte` ≥ 0. Bei 0 W ist die Entladung gesperrt,
die Batterie hält ihre Energie.

- **MANUELL:** fester Wert `LimDis_Manual_W`.
- **AUTO:**
  - Stufen „unter SOC“ (Standard 50/40/30 %). Eine Stufe gilt, sobald SOC < Schwelle.
  - Sind mehrere Stufen erreicht, gilt die mit der **niedrigsten** Schwelle.
  - Beispiel: unter 50 % max 2000 W, unter 30 % max 0 W.

### 3.4 Min Battery Discharge (`MinDis`) – Zwangseinspeisung

Die Batterie entlädt mit **mindestens** X W, `InWRte` negativ. Gemeint ist die Batterieleistung am GEN24.
Davon geht zuerst der Hausverbrauch ab, der Rest wird eingespeist.

- **MANUELL:**
  - Entlädt mit `MinDis_Manual_W`, solange SOC > `MinDis_Manual_FloorSOC` (Standard 30 %).
  - Die Entladung startet erst wieder, wenn der SOC über Untergrenze + Hysterese steigt.
- **AUTO:**
  - Stufen „über SOC“ (Standard 60/45/30 %).
  - Es gilt die Stufe mit der höchsten Untergrenze, die der SOC noch übersteigt.
- **AUTO-ONCE / MANUELL-ONCE:** einmal bis zur (niedrigsten) Untergrenze einspeisen, danach Mode OFF.
- **Schutz:**
  - Keine Untergrenze liegt unter `Reserve_SOC` (F14).
  - Der Einspeisedeckel (`MaxExportW` 12 400 W − Marge 500 W) kürzt die Leistung.
  - Ohne frische Netzdaten wird MinDis ausgesetzt.

### 3.5 Wallbox Discharge Limit (`WbDis`) – Batterie schützen beim Autoladen

Die Funktion begrenzt die Entladung **nur während einer Autoladung**. Das Auto lädt dann aus dem Netz bzw. aus PV
statt aus der Hausbatterie.

- **Ladeerkennung:**
  - Die Ladung beginnt, sobald die Wallbox-Leistung (Zähler 29002) `WbDis_StartW` (1000 W) erreicht.
  - Sie endet, wenn die Leistung `WbDis_StopDelaySec` (300 s) lang darunter liegt.
  - Ein fehlender oder veralteter Wert (älter als `WallboxMaxAgeSec`, 30 s) zählt als „darunter“.
  - Status: `Wallbox_Charging`.
- **AUTO:**
  - Wie LimDis „unter SOC“.
  - Standard: unter 95 % max 1500 W, unter 85 % max 100 W. Bei vollem Akku darf die Batterie also etwas mithelfen.
- **MANUELL:** fester Wert `WbDis_Manual_W` (400 W).
- **DYNAMISCH (Mode 3):**
  - Die Batterie deckt nur das Haus (ohne Wallbox) abzüglich PV. Das Auto bekommt nichts aus der Batterie.
  - Limit = Bezug − Einspeisung − Batterie − Wallbox, mindestens 0, auf 100 W aufgerundet.
  - Eine Erhöhung ab 300 W Unterschied gilt sofort, eine Absenkung erst nach 30 s.
  - Ohne frische Netzdaten gilt `WbDis_Manual_W`.
- **Zusammen mit LimDis:** Es gilt das kleinere Limit.

### 3.6 Peak Shaving (`Peak`) – Spitzenkappung für den Leistungspreis

Hintergrund: Ab 2027/28 bemisst Linz Netz den Leistungspreis nach der höchsten Viertelstunde Netzbezug im Monat
(2,57 €/kW bis 10 kW, 3,86 €/kW darüber). Die Spitzenkappung lässt die Batterie Spitzen abdecken, damit der
Netzbezug unter einer Grenze bleibt.

- **Bedarf:** Bezug − Einspeisung − Batterie (+ = Laden). Das ist der Hausverbrauch abzüglich PV, unabhängig davon, was die Batterie gerade tut.
- **MANUELL (Mode 2):**
  - Feste Momentangrenze: erlaubter Netzbezug = `Peak_TargetW` (0–17 000 W) − `Peak_MarginW` (300 W).
  - Diesen Modus empfehle ich für den Alltag.
- **AUTO (Mode 1), Viertelstunden-Budget:**
  - erlaubt = ((Ziel − Marge) × 900 s − bisheriger Bezug der Viertelstunde) / Restzeit. Das Ziel ist mindestens 2 kW.
  - Das Restbudget wird gleichmäßig auf die Restzeit verteilt. Am Anfang der Viertelstunde verhält sich AUTO deshalb wie MANUELL.
  - War die Viertelstunde bisher ruhig, darf am Ende mehr aus dem Netz kommen. Dann wird weniger Batterie verbraucht.
  - `Peak_DynTarget` = 1 (Standard): Liegt das Monatsmaximum schon über dem Ziel, darf die Viertelstunde bis zum Monatsmaximum − Marge gehen. Die Batterie spart sich unnötige Arbeit, die Monatsspitze steht ja schon fest.
- **Wirkung in beiden Modes:**
  - **Kappen:**
    - Liegt der Bedarf über „erlaubt“, muss die Batterie mindestens die Differenz liefern, auf 100 W aufgerundet.
    - Dieser Override hebt ein LimDis-, WbDis- oder Reserve-Limit an. Gibt es kein Limit, bleibt die Entladung ohnehin frei.
    - Eine Erhöhung gilt sofort (ab 200 W), eine Absenkung ab 300 W Unterschied erst nach 30 s.
  - **Netzladung:** MinChg wird auf „erlaubt − Bedarf“ gekürzt. Eine Zwangsladung erzeugt so keine Spitze.
  - **Wallbox (`Peak_WallboxMode`):**
    - 0 (Standard): Die Autoladung erhöht „erlaubt“. Das Auto lädt aus dem Netz, nur das Haus wird gekappt.
    - 1: Die Batterie deckt auch die Wallbox-Spitze.
  - **Spitzen-Reserve:**
    - Unter `Peak_ReserveSOC` wird die Entladung auf `Peak_ReserveW` begrenzt (Standard 0 % = aus). Das Netz liefert dann bis zur Grenze, die Batterie nur den Teil darüber.
    - So bleibt Energie für Spitzen übrig, statt dass die Batterie den Grundverbrauch deckt.
  - **Ohne frische Netzdaten:** Nur die Spitzen-Reserve wirkt, dazu erscheint eine Warnung.
- **Status-Variablen:**
  - `Peak_Active`
  - `Peak_AllowedW`: erlaubter Netzbezug jetzt
  - `Peak_OverrideW`: Batterie liefert mindestens
  - `Peak_QuarterAvgW`: laufende Viertelstunde
  - `Peak_MonthMaxW`

## 4. Wie Konflikte gelöst werden (Arbiter)

1. **Obergrenzen** derselben Richtung: Es gilt die kleinste. **Mindestwerte**: Es gilt der größte.
2. **Peak-Override:** effektive Entlade-Obergrenze = max(kleinstes Limit, Override).
3. **F1:** Liegt ein Mindestwert über der Obergrenze derselben Richtung, gewinnt die Obergrenze.
   Beispiel: LimChg 1000 W begrenzt MinChg 3000 W auf 1000 W.
4. **F2:** Fordern MinChg und MinDis gleichzeitig, gewinnt MinChg, und es erscheint eine Warnung.
5. **Beide Richtungen 0 W:** Die Entladung wird auf `FallbackW` (50 W) gesetzt, weil der GEN24 laut Community beides 0 ablehnt.
6. **Fensterprüfung (Mod 3):** Ist das Fenster ungültig (−InWRte > OutWRte), wird freigegeben.

## 5. Sicherheit, Betrieb und Diagnose

- **Eigentum:**
  - Geschrieben wird nur auf Seiten mit Haken: `OwnInSide` (InWRte) und `OwnOutSide` (OutWRte).
  - Ohne Haken läuft das Modul im **Beobachten-Betrieb**: Es rechnet alles und zeigt in `WouldWrite`, was es schreiben würde.
  - Für den Live-Betrieb beide Seiten gemeinsam einschalten.
- **Freigabe:**
  - Beim Deaktivieren der Instanz oder beim Entfernen eines Hakens setzt das Modul die Seite zurück (Bit aus, Rate 100 %). Button „Eigene Seiten freigeben“.
  - Fällt IP-Symcon aus, greift der Watchdog nach 900 s.
- **Schreiben:**
  - Writes laufen nacheinander mit 1,1 s Abstand und in einer Reihenfolge, die nie ein ungültiges Fenster erzeugt.
  - Nach 6 s prüft das Modul den geschriebenen Wert (Readback). Nach 3 Fehlversuchen sperrt es das Schreiben, „Fehler zurücksetzen“ hebt die Sperre auf.
  - Alle 300 s schreibt es alles neu (Heartbeat), damit der Watchdog nicht auslöst.
- **Frische:**
  - SOC und Register höchstens 15 s alt. Maßgeblich ist das Lebenszeichen `VA_LastUpdate` des Modbus-Geräts.
  - Netzdaten und Batterieleistung höchstens 15 s alt. `Source = 0` des MASTER Grid Smart Meter gilt als „keine Netzdaten“.
  - Sind die Register veraltet, wird nichts geschrieben.
- **Status:**
  - `State` (OK / Beobachten / Fehler)
  - `Decision_Reason`: welche Funktion was bewirkt
  - `Warnings`
  - `WouldWrite`
  - `Target_Mod` / `Target_InWRte_W` / `Target_OutWRte_W`
  - `Last_Write`, `Write_OK_Cnt` / `Write_Err_Cnt`
- **Debug (`DebugLevel`):**
  - 0 Aus
  - 1 Ereignisse (Writes alt → neu, Readback, Heartbeat, Wechsel)
  - 2 zusätzlich eine Zeile pro Zyklus
  - 3 zusätzlich Eingänge, Register, Forderung je Funktion, Schreibplan
  - Fehler stehen immer im Meldungsfenster.
- **Öffentliche Funktionen:** `STORC_Cycle($id)`, `STORC_ResetError($id)`, `STORC_Release($id)`.

## 6. Noch offen (Gerätetests)

- Ersetzt `MinRsvPct` im Modbus-Betrieb die native Notstrom-Reserve des GEN24?
- Lehnt der GEN24 „beide Richtungen 0 W“ wirklich ab?
- Schläft der GEN24 bei gesperrter Entladung ein (E12)?
- WbDis und Peak sind in IP-Symcon noch nicht live getestet.
