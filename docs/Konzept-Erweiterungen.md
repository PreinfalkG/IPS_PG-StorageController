# Konzept Erweiterungen: Wallbox, Reporting, Spitzenkappung, Forecast

Stand: 06.12.2026, Entwurf zur Abstimmung. Es ist noch nichts umgesetzt.
Grundlage: `Working Infos/Wallbox/WallboxController.php`, Screenshots vom Objektbaum „Wallbox Controller“ und „PowerMeter #08 :: F80 :: Wallbox“.

---

## 0. Befund zum bestehenden Wallbox Controller (erledigt 07.12.2026)

Erledigt am 07.12.2026: Der Nutzer hat das Ereignis 19114 deaktiviert und die Schreibaufrufe auskommentiert.
Der alte Wallbox Controller wird nach der Ablösung gelöscht. Der Fehler in seinen Stufen ist deshalb egal.
Zur Dokumentation folgt der ursprüngliche Befund.

**Der alte Wallbox Controller schreibt noch auf die OutWRte-Seite, obwohl sein MODE auf OFF steht.**

- Das Ereignis 19114 („Bei Änderung von Leistung Gesamt“, PowerMeter #08) ist aktiv. Damit läuft das Skript 20615 bei jeder Leistungsänderung der Wallbox.
- `ChargingSTOP()` ruft am Ende jeder Ladung **immer** `LimitBatteryDischarge_OFF()` auf, unabhängig vom MODE.
- `CheckSetBatterieDischargeLimit()` mit MODE = OFF ruft ebenfalls `LimitBatteryDischarge_OFF()` auf, sobald OutWRte nicht 100 % ist. Das passiert bei jedem Ladestart und während der Ladung bei jedem Update ≥ 1000 W.
- Was `LimitBatteryDischarge_OFF()` genau schreibt, steht in der Basisklasse `GEN24ModbusController` (Skript 59879). Die kenne ich nicht. Vermutlich setzt sie OutWRte auf 100 % und/oder Bit 1 von StorCtl_Mod. Möglich ist auch, dass sie über die virtuellen Adressen von 124 Storage schreibt.

**Folge:** Ist im neuen Controller gerade MinChg oder LimDis aktiv, während das Auto lädt oder eine Ladung endet, überschreibt der alte Controller den Zustand.
Der neue Controller merkt das beim Readback und schreibt erneut. Im ungünstigen Fall sperrt er nach 3 Versuchen.
Das widerspricht F9 („Nie alter und neuer Controller gleichzeitig auf derselben Seite“). Der Wallbox Controller steht nicht in der Liste der abgeschalteten Altcontroller.

**Vorschlag bis zur Ablösung** (du änderst das in IPS):
- Im Skript 20615 die Aufrufe `$this->CheckSetBatterieDischargeLimit();` (2×) und `$this->LimitBatteryDischarge_OFF();` (in `ChargingSTOP`) auskommentieren. Das Reporting (Energie, Kosten) läuft dann unverändert weiter.
- Alternativ: Ereignis 19114 deaktivieren. Dann fehlt aber das Reporting der nächsten Ladungen.

Nebenbefund: Im alten AUTO ist Stufe 2 nie erreichbar. Der Code prüft zuerst `SOC <= 95` und erst danach `SOC <= 85`. Mit 95 %/1500 W und 85 %/100 W gilt deshalb unter 95 % immer 1500 W.
Mit der neuen Stufen-Logik („unter SOC“, F3) würde das wohl so funktionieren, wie es gemeint war: unter 95 % max. 1500 W, unter 85 % max. 100 W.

---

## 1. Wallbox: eigene Funktion statt Mode in Limit Battery Discharge

### Empfehlung: neue Funktion „Wallbox Discharge Limit“ (ID `WbDis`)

| Kriterium | eigene Funktion `WbDis` | Mode „Wallbox Auto“ in LimDis |
|---|---|---|
| 4 Grundfunktionen unverändert | ja | nein, LimDis bekommt eine zweite Bedeutung |
| LimDis-AUTO (SOC-Schutz) **und** Wallbox-Limit gleichzeitig | ja, der Arbiter nimmt das kleinere Limit | nein, nur eines von beiden |
| Eigene Stufen für die Ladezeit | ja | nur die von LimDis |
| Architektur | neue Klasse + Eintrag in der Registry, Arbiter/Actuator unverändert | Sonderfall in LimDis |
| Bedienung | eigener Block „Wallbox“ in der Visualisierung | weniger Variablen, aber unklarer |

Beide Funktionen fordern `CAP_DISCHARGE`. Der Arbiter nimmt bei Obergrenzen schon heute das Minimum. Sie vertragen sich daher ohne neue Regel.

### Verhalten

- **Ladeerkennung im Controller** (eigene Erkennung, damit der Controller unabhängig vom Reporting funktioniert):
  - Eingang `WallboxPowerVar`: PowerMeter #08, Leistung Gesamt (29002).
  - Ladung beginnt bei ≥ `WbStartW` (1000 W).
  - Ladung endet, wenn die Leistung `WbStopDelaySec` (300 s) lang unter dem Schwellwert lag. So bleibt das Limit auch bei kurzen Pausen des Autos aktiv.
  - Ist die Wallbox-Leistung veraltet oder fehlt sie, gilt „keine Ladung“. Dazu kommt eine Warnung.
- **Modes:**
  - 0 OFF
  - 1 AUTO: SOC-Stufen wie bei LimDis, „Stufe n unter SOC“ und „Stufe n max W“
  - 2 MANUELL: ein fester Wert, z. B. 400 W
  - 3 DYNAMISCH (Vorschlag, siehe unten)

  Die Modes 1–3 wirken nur, solange geladen wird.
- **Mode 3 DYNAMISCH „Batterie deckt nur das Haus“:**
  - Das Limit folgt dem Hausverbrauch ohne Wallbox, statt einem festen Wert wie 400 W.
  - Formel: `Limit = Netzbezug − Einspeisung + Batterie-Entladung − Wallbox-Leistung` (min. 0, gerundet auf 100 W, mit Totband gegen ständiges Schreiben).
  - PV wird dafür nicht gebraucht. Kocht jemand während der Autoladung, deckt die Batterie das. Das Auto bleibt am Netz.
  - Risiko: Es ist ein Regelkreis über den GEN24. Das Schreibtempo muss gebremst werden, z. B. höchstens alle 30 s oder bei Änderungen ≥ 300 W.
- Zusammenspiel mit MinDis (Zwangseinspeisung): Es gilt F1, das Limit gewinnt. Mit MinChg gibt es keinen Konflikt.
- Ausblick: Später kann eine zweite Aktor-Art die Wallbox selbst begrenzen, über OCPP (D6). Das gehört zur Spitzenkappung, siehe 3.

### Technisch neu

- Der Snapshot braucht die Wallbox-Leistung (mit Alter) und eine **Uhrzeit** `now`. Beides fehlt heute.
- `now` brauchen auch die Ladeende-Verzögerung und die Viertelstunden der Spitzenkappung. Die Funktionen müssen dafür testbar bleiben, deshalb kommt die Zeit über den Snapshot und nicht über `time()`.
- Der Funktions-State (gibt es schon für die Hysterese) speichert dann auch „Ladung aktiv“ und „unter Schwelle seit“.

---

## 2. Reporting als eigenes Modul

### Empfehlung: ja, eigenes Modul in derselben Bibliothek

Die Bibliothek `IPS_PG-StorageController` enthält dann zwei (später mehr) Modul-Ordner:
- `StorageController/`: steuert und schreibt Register, sonst nichts.
- `EnergyReport/` (Arbeitstitel, Präfix z. B. `STORR`): schreibt nie auf den GEN24, erzeugt nur Auswertungen.

Gründe:
- Der Controller bleibt klein und sicherheitskritisch. Am Reporting kann man ändern und testen, ohne die Batteriesteuerung anzufassen.
- Reporting hat andere Zeitskalen (Ladevorgang, Viertelstunde, Monat) und eigene Daten (Tarife, Archive).
- Die Spitzenkappungs-Auswertung (Viertelstundenwerte, Monatsmaximum) passt in dasselbe Modul.

### Wallbox-Reporting: Vorschlag für bessere Werte als bisher

Bisher wird der gesamte Netzbezug des Hauses während der Ladung dem Auto zugerechnet: Wallbox-Energie, begrenzt durch den Netzbezug am 1.8.0. Unter 0,3 kWh Netzbezug gilt alles als PV.
Neu:
- **Aufteilung je 5-s-Takt statt über die ganze Ladung:**
  - Netzanteil des Autos = min(Wallbox-Leistung, Netzbezug).
  - Batterieanteil = min(Rest, Batterie-Entladung).
  - PV-Anteil = Rest.

  Das ergibt drei Anteile, **PV / Batterie / Netz**. Der Batterieanteil zeigt, ob das Wallbox-Limit wirkt.
- **Kosten je Viertelstunde:** Energiepreis, Netzentgelte und Abgaben in ct/kWh wie bisher. Zusätzlich zeitabhängige Netzentgelte (SNAP/WiNAP-Variablen sind im Baum schon angelegt) und optional ein dynamischer Energiepreis.
- **Ladevorgänge:**
  - Liste der letzten n Ladungen: Start, Ende, Dauer, kWh, Anteile, Kosten. Als HTML-Tabelle für die Visualisierung, zusätzlich als archivierte Variablen.
  - Summen je Monat und Jahr. Die bisherigen Gesamtsummen (5165,640 kWh, davon 4473,434 PV und 692,206 GRID) lassen sich als Startwerte übernehmen.

---

## 3. Spitzenkappung (ID `Peak`)

**Umgesetzt (Code v1, 08.12.2026, `libs/Functions/PeakShaving.php`), noch nicht in IPS getestet.** Abweichungen und Präzisierungen zum Entwurf unten:
- Modes 0 OFF, 1 AUTO (Viertelstunden-Budget), 2 MANUELL (feste Momentangrenze, `Peak_TargetW` 0–17 000 W, Profil `STORC.WattGrid`).
- Bedarf = Bezug − Einspeisung − Batterie(+ = Laden). Erlaubt: MANUELL `TargetW − Marge`; AUTO `((Ziel − Marge) × 900 s − bisheriger Bezug) / Restzeit`,
  Ziel mind. 2 kW, mit `Peak_DynTarget` zusätzlich höchstens das Budget des Monatsmaximums (minus Marge). Wallbox Mode 0: + Wallbox-Leistung.
- Spitzen-Reserve in beiden Modes: unter `Peak_ReserveSOC` (Standard 0 = aus, Hysterese `SocHyst`) Entladung max. `Peak_ReserveW`.
- Kappen über `STAGE_OVERRIDE`: Batterie mind. Bedarf − erlaubt (100-W-Raster), hebt LimDis/WbDis/Reserve an (Ergänzung A, E13).
  Erhöhung sofort ab 200 W, Absenkung ab 300 W nach 30 s. Ohne andere Obergrenze bleibt die Entladung frei (Mod 0).
- Netzladung: `CAP_GRID_CHARGE` kürzt MinChg auf erlaubt − Bedarf (Senkung sofort, Erhöhung ab 300 W nach 30 s).
- AUTO verteilt das Restbudget gleichmäßig auf die Restzeit (Zukunft unbekannt). Am Anfang einer Viertelstunde verhält es sich wie MANUELL,
  gespartes Budget gibt später Spielraum (Test: 2 min 7500 W nach 8 ruhigen Minuten ohne Batterie).
- Status: `Peak_Active`, `Peak_AllowedW`, `Peak_OverrideW`, `Peak_QuarterAvgW`, `Peak_MonthMaxW`. Nachladen und Forecast-Bedingungen: v2.

### Ausgangslage: Wann entsteht überhaupt Netzbezug?

Im Normalbetrieb (Mod 0) regelt der GEN24 seinen Primärzähler auf 0. Die Batterie deckt also das ganze Haus bis 9500 W. Bezug entsteht nur:
1. wenn der SOC an der Untergrenze ist (7 % bzw. Reserve),
2. wenn ein Entlade-Limit aktiv ist (LimDis, **Wallbox-Limit**),
3. wenn MinChg aus dem Netz lädt,
4. wenn die Last größer ist als Batterie + PV, also über 9,5 kW plus PV, z. B. Wallbox 11 kW + Herd.

Die Spitzenkappung muss deshalb drei Dinge tun:
- im Ernstfall die eigenen Limits lockern,
- die Netzladung bremsen,
- Energie für Spitzen zurückhalten.

### Kernidee: Viertelstunden-Budget statt Momentangrenze

Abgerechnet wird der **Mittelwert** einer Viertelstunde (:00, :15, :30, :45), nicht der Momentanwert.

- Budget je Viertelstunde = Ziel × 15 min. Beispiel: 5 kW → 1,25 kWh.
- Der Controller zählt den bisherigen Bezug in der laufenden Viertelstunde. Dazu integriert er P_1_7_0 alle 5 s und prüft das gegen E_1_8_0. Integrieren ist robuster, weil die kWh bei einem Quellenwechsel springen.
- Erlaubter Bezug für den Rest der Viertelstunde = Restbudget / Restzeit.
- Nur wenn der aktuelle Bezug darüber liegt, muss die Batterie einspringen. Kurze Spitzen (Wasserkocher, Backofen-Anlauf) kosten so keine Batterieenergie, wenn das Budget reicht.
- Sicherheit: eine Marge (z. B. 300 W) und eine Vorlaufzeit. Grund: Eine Batterie aus dem Ruhezustand braucht bis ca. 3 min (Live-Test 29.11.). Gegen Ende einer Viertelstunde wird die Regel deshalb strenger.

### Was die Funktion tut (drei Teile)

**1. Kappen.** Wenn die Prognose der Viertelstunde über dem Ziel liegt, werden die Entlade-Limits (LimDis, WbDis, Spitzen-Reserve) so weit angehoben, dass die Batterie den Überschuss deckt. MinChg wird auf den freien Rest (Ziel − Bezug) gekürzt.
   - Dafür ist `STAGE_OVERRIDE` vorgesehen: Diese Forderung schlägt die normalen Obergrenzen.
   - Sie muss nichts ins Netz einspeisen, sie hebt nur Limits auf. Den Rest erledigt die Eigenverbrauchsregelung des GEN24.

**2. Spitzen-Reserve (`Peak_ReserveSOC`).** Unter diesem SOC darf die Batterie im Alltag nicht mehr (oder nur mit `Peak_ReserveW`, z. B. 0–200 W) entladen werden. Der Rest bleibt für Spitzen. Teil 1 darf die Reserve trotzdem nutzen.
   - Die Reserve liegt über `Reserve_SOC` (Notstrom, F12). Notstrom hat immer Vorrang, die Spitzenkappung entlädt nie unter Reserve_SOC.

**3. Nachladen (`Peak_RechargeSOC`, `Peak_RechargeW`).** Liegt der SOC unter „Nachladen bis“, lädt die Funktion aus dem Netz nach. Die Leistung ist höchstens `Peak_RechargeW` und nie mehr als der freie Rest zum Ziel (Ziel − aktueller Bezug − Marge). **Das Nachladen kann so selbst nie eine Spitze erzeugen.**
   - Bedingung je nach Einstellung: immer, nur bei schwachem Forecast oder nur in einem Zeitfenster. Wochenpläne bleiben extern und setzen nur die Variablen.

### Zusatzoptionen (für mehr Funktionsvielfalt)

- **Dynamisches Ziel** (passt zur SNE-G-V, siehe 6): Abgerechnet wird das Monatsmaximum. Nach einer unvermeidbaren Spitze von 7 kW ist es deshalb sinnlos, weiter auf 5 kW zu kappen.
  - Ziel = max(Grundziel, bisheriges Monatsmaximum − Marge). Das schont die Batterie.
  - Reset am Monatsersten.
  - Untergrenze 2 kW (Mindestbemessung).
  - Ein Zielwert knapp unter 10 kW lohnt besonders, weil der Anteil darüber teurer ist.
- **Wallbox-Behandlung** (wichtigster Konflikt): Eine 11-kW-Ladung ist die größte Spitzenquelle. Die Wallbox-Funktion will dabei gerade **nicht** aus der Batterie laden. Mögliche Einstellung `Peak_WallboxMode`:
  - 0: Wallbox ausnehmen. Das Ziel erhöht sich während der Ladung um die Wallbox-Leistung, die Spitze wird bewusst akzeptiert.
  - 1: Batterie deckt die Spitze. Bei einer langen Ladung leert sich die Batterie dabei schnell (8 kW über 2 h ≈ 16 kWh).
  - 2: Wallbox drosseln über OCPP. Das braucht den zweiten Aktor, später.
- **Nur-Beobachten-Phase:** Zuerst nur messen und anzeigen: Viertelstundenmittel, Prognose, Monatsmaximum, „hätte gekappt“. So bekommen wir Daten für ein sinnvolles Ziel, bevor geschrieben wird. Das passt zu F8.

### Settings-Vorschlag (Idents nach F10)

| Ident | Bedeutung |
|---|---|
| `Peak_Mode` | 0 OFF, 1 AUTO Viertelstunden-Budget, 2 MANUELL Momentangrenze (einfach, konservativ) |
| `Peak_TargetW` | Ziel für den Netzbezug (W, Viertelstundenmittel) |
| `Peak_ReserveSOC` / `Peak_ReserveW` | Spitzen-Reserve und erlaubte Entladung darunter im Alltag |
| `Peak_RechargeSOC` / `Peak_RechargeW` | Nachladen bis SOC, maximale Leistung |
| `Peak_RechargeCond` | 0 nie, 1 immer (bei freier Netzleistung), 2 nur bei schwachem Forecast |
| `Peak_DynTarget` | Monatsmaximum als Ziel nutzen (ja/nein) |
| `Peak_WallboxMode` | 0 ausnehmen, 1 Batterie deckt, (2 OCPP drosseln) |

Status-Variablen: `Peak_QuarterAvgW` (laufendes Mittel), `Peak_ProjectedW` (Prognose der Viertelstunde), `Peak_MonthMaxW`, `Peak_Active`.

### Arbiter-Erweiterung (Skizze)

- Neue Stufe `STAGE_OVERRIDE` für Obergrenzen: Sie setzt eine **Untergrenze für die Obergrenze**. Die effektive Entlade-Obergrenze ist dann max(min(alle CAP), Override-Wert).
- Für die Ladeseite gilt eine Obergrenze für MinChg aus dem Netz: min(MinChg, Override-Freiraum).
- F1/F2 bleiben unverändert. Notstrom-Reserve und Einspeisedeckel bleiben über allem.

---

## 4. Forecast

### Empfehlung: Forecast als eigener Baustein, der nur Variablen liefert

- Der Controller-Kern macht keine HTTP-Abfragen. Er bekommt Forecast-Werte als Eingänge im Snapshot:
  - `PV Rest heute (kWh)`
  - `PV morgen (kWh)`
  - `PV nächste 3 h (kWh)`
  - optional eine Kurve
- Die Quelle ist austauschbar: ein vorhandenes IPS-Modul/Skript, Forecast.Solar, Solcast oder Open-Meteo (Strahlung). Dafür gibt es ein eigenes kleines Modul oder ein Skript, das die Variablen füllt.
- Anlagen für die Prognose:
  - Hausdach 13,12 kWp, 7°, Süd: **Schnee!**
  - Zaun 3,28 kWp, 83°, Süd: im Winter verhältnismäßig stark
  - Garage/Victron ist für die Batterie nicht relevant
- **Plausibilisierung gegen Schnee:** Liegt die echte PV bis z. B. 10:00 unter x % der Prognose, gilt der Tag als „schwach“, egal was die Prognose sagt. Optional gibt es einen Korrekturfaktor, der aus den letzten Tagen gelernt wird.

### Wo der Forecast wirkt

- Spitzenkappung: Bedingung zum Nachladen, siehe 3.
- MinChg AUTO: Netzladung nur, wenn der Forecast für heute oder morgen schwach ist. Optional Ziel-SOC abhängig vom Forecast.
- **Neue Idee „Mittags laden“ (Einspeiseschutz):** Hausdach + Zaun können über 16 kW AC liefern, die Einspeisegrenze liegt bei 12,45 kW. An sonnigen Tagen gibt es also Abregelung. Mit gutem Forecast bremst LimChg die Ladung am Vormittag, damit mittags Platz in der Batterie ist. Das wäre eine eigene Funktion oder ein Mode von LimChg (später).

---

## 5. Vorschlag Reihenfolge

1. **Sofort:** Schreibzugriffe des alten Wallbox Controllers abschalten (siehe 0). ✔ 07.12.2026
2. Snapshot um `now` und Wallbox-Leistung erweitern, Funktion `WbDis` (Modes 1 und 2, Mode 3 danach) mit Tests. Beobachten, dann live.
   ✔ Code 07.12.2026 (alle vier Modes, Tests Kern 106/106, Modul 73/73). Offen: in IPS beobachten, dann live.
   Umsetzung: `libs/Functions/WallboxDischargeLimit.php` (erbt von LimDis), Properties `WallboxPowerVar` (29002) und
   `WallboxMaxAgeSec` (30 s), Status `Wallbox_Charging`, Profile `STORC.ModeWb` und `STORC.Seconds`.
   DYNAMISCH: Limit = Bezug − Einspeisung − Batterie(+ = Laden) − Wallbox, mind. 0, auf 100 W aufgerundet,
   Erhöhung ab 300 W sofort, Absenkung ab 300 W nach 30 s; ohne frische Netzdaten gilt `WbDis_Manual_W` (Standard 400 W).
   Standard-Stufen AUTO: unter 95 % max 1500 W, unter 85 % max 100 W, Stufe 3 aus.
3. Modul `EnergyReport` mit Wallbox-Reporting. Danach den alten Wallbox Controller löschen.
   ✔ Code v1 07.12.2026 (Präfix `STORR`): Wallbox-Ladungen und Viertelstunden-Messung mit Monatsmaximum und Leistungspreis.
   Entscheidungen 07.12.: Umfang Wallbox + Viertelstunden; PV- und Batterieanteil kosten die Einspeisevergütung;
   Summen starten bei 0 (alte Gesamtsummen nicht übernommen). Tests: Kern 37/37, Modul 24/24. Offen: in IPS anlegen und prüfen,
   danach alten Wallbox Controller löschen. Später: SNAP/WiNAP-Netzentgelte zeitabhängig, Wallbox-Energiezähler (34940) statt Leistungsintegration.
4. Spitzenkappung: zuerst Messung/Reporting der Viertelstunden (Beobachten), dann `STAGE_OVERRIDE` im Arbiter, dann Kappen + Reserve, zuletzt Nachladen.
5. Forecast-Baustein, danach die Forecast-Bedingungen in Peak/MinChg und eventuell „Mittags laden“.

---

## 6. Netzentgelte neu (SNE-G-V, ab 2027) – was den Controller betrifft

Quellen: `Working Infos/Strom-Netzentgelte-Neu/` (SNE-G-V vom 09.10.2026, E-Control-Presseinfo 29.10.2026, Notiz des Nutzers zum Entwurf SNT-V 2027).

| Regel | Fundstelle | Folge für uns |
|---|---|---|
| Leistungspreis = **höchster Viertelstundenleistungswert des Kalendermonats** (Bezug, Hauptzählpunkt) | § 3 Abs. 1, § 6 Abs. 1 | Monatsmaximum ist die Zielgröße. Reset am Monatsersten |
| Viertelstunde = Marktintervall (:00, :15, :30, :45), Mittelwert der Bezugsleistung | § 2 Z 17 + Erläuterung | Budget-Logik je fester Viertelstunde, nicht gleitend |
| NE 7: Preis für den Anteil bis 10 kW und ein (höherer) Preis für den Anteil darüber | § 6 Abs. 2 | Jedes kW über 10 kW ist teurer, Kappen über 10 kW lohnt am meisten |
| Mindestbemessung NE 7: 2 kW | § 6 Abs. 3 | Ziel unter 2 kW bringt nichts, Untergrenze für `Peak_TargetW` |
| Rundung: Leistung auf 2 Nachkommastellen (kW) | § 28 Abs. 2 | nur Reporting |
| Einführung je Netzbereich: grundsätzlich ab 01.12.2027, spätestens 01.07.2028; Jän–Nov 2027 für bisher nicht leistungsgemessene Kunden Pauschale je Zählpunkt | § 6 Abs. 3a/3b, Erläuterung | Bis dahin Zeit zum Beobachten. **Stichtag für Linz Netz noch zu klären** |
| SNAP: 01.04.–30.09., 10–16 Uhr günstiger Arbeitspreis | § 7 Abs. 3 | Reporting. Laden lohnt dann eher |
| WiNAP: 01.10.–31.03., 23–05 Uhr günstiger Arbeitspreis, erstmals ab 01.10.2027 | § 7 Abs. 4, § 32 Abs. 4 | Gutes Fenster für Nachladen der Spitzen-Reserve und für die Wallbox |
| Flexible Entnahme: auf Wunsch Vertrag, 2 × 2 h täglich einschränkbar, fester Rest ≥ 4 kW, günstigerer Leistungspreis | § 10 Abs. 2 Z 2, Abs. 4, § 32 Abs. 5 | Spätere Option: eine Funktion „Bezugsfenster“ hält die Grenze mit der Batterie ein |
| Bestandsanschlüsse: netzwirksame Leistung = max(10 kW, Vertrag, Mittel der 2 höchsten Monatswerte 2026) | § 34 Abs. 1 | Betrifft die Anschlussleistung, nicht den Monatspreis. Für den Controller kein Handlungsbedarf |

Hinweis zur Rechnung in der Notiz des Nutzers: Laut § 6 Abs. 2 gilt der höhere Preis nur für den **Anteil über 10 kW**.
Fall 4 (12 kW) wäre dann 10 × 2,57 + 2 × 3,86 = 33,42 € statt 12 × 3,86 = 46,32 €. Das hängt davon ab, wie die SNT-V das umsetzt; zu prüfen.

Beispiel aus der Anlage: Die Autoladung am 04.12.2026 (19,96 kWh, komplett aus dem Netz) ergab ein Monatsmaximum von 15,49 kW.
Gestaffelt gerechnet sind das ca. 46,90 €/Monat netto. Mit 5 kW wären es ca. 12,85 € (Preise laut Notiz, Entwurf SNT-V 2027).

## 7. Vorhandene Bausteine in IPS (Stand 07.12.2026)

**15-Minuten-Maximum** (Kategorie 17389, Skript 54800, Ereignis 44760 alle 15 min):
- Es rechnet aus den Zählerständen des MASTER Grid Smart Meter: E_1_8_0 10063, E_2_8_0 14101, Haushalt 41181.
- Variablen: Bezug aktuell 58430, Max. Monat 24644; Lieferung 22755 / 33764; Haushalt 13560 / 50585; letzter Monat 57739.
- Der Nutzer behält das Skript zur **Kontrolle der erreichten Spitze**. Der Controller nutzt es nicht, er rechnet sein eigenes Viertelstunden-Budget.
- Hinweise:
  - Bei einem Quellenwechsel im MASTER springen die kWh. Die betroffene Viertelstunde kann dann ein falsches Maximum liefern.
  - Der Monats-Reset läuft vor der Berechnung. Die letzte Viertelstunde des Vormonats (23:45–24:00) landet so im neuen Monat.

**PV-Forecast** (Kategorie 16568):
- Mittelwert aus forecast.solar, Open-Meteo, pvnode und Solcast, nur Werte > 2 kWh, sonst −1. Skript 18673, alle 8 min.
- **Forecast Heute Durchschnitt 32700** und **Forecast Morgen Durchschnitt 48862** (kWh). Diese beiden nutzt der Controller.
- Es gibt nur Tageswerte, keine Stundenwerte. Eine Prognose für den Rest des Tages fehlt. Sie wäre später sinnvoll, z. B. aus den Stundenwerten von Solcast oder forecast.solar.

## 8. Entscheidungen 07.12.2026

| Nr. | Entscheidung |
|---|---|
| E1 | Spitzenkappung mit **Viertelstunden-Budget** auf das Monatsmaximum. Das 15-Minuten-Maximum-Skript bleibt nur zur Kontrolle |
| E2 | Wallbox und Spitzenkappung: **beides als Einstellung** (`Peak_WallboxMode` 0 ausnehmen / 1 Batterie deckt, später 2 OCPP) |
| E3 | Forecast: vorhandene Mittelwerte 32700 (heute) und 48862 (morgen). Schnee-Plausibilisierung später |
| E4 | Wallbox Mode 3 **DYNAMISCH** wird umgesetzt (eigener Mode in `WbDis`) |
| E5 | Reporting: fester Tarif (VERBUND seit ca. 09/2026). Ein dynamischer Energiepreis ist **vorzusehen**: Preis als Eingangsvariable, umschaltbar fest/variabel |
| E6 | Alte Wallbox-Stufen bedeuten „unter 95 % max. 1500 W, unter 85 % max. 100 W“. Mit der neuen „unter SOC“-Logik direkt übernehmbar |
| E7 | Ladestart 1000 W und Ende-Verzögerung 300 s bleiben, als **Settings-Variablen** (`WbDis_StartW`, `WbDis_StopDelaySec`) |
| E8 | Reporting als eigenes Modul (`EnergyReport`), Wallbox-Funktion als eigene Funktion `WbDis` (Antwort des Nutzers auf Frage 1, 06.12.) |
| E9 (08.12.) | Energy Report läuft in IPS, Viertelstundenwerte passen zum 15-Minuten-Skript. Grundlage für die Spitzenkappung bestätigt |
| E10 (08.12.) | Peak AUTO: Grundziel 5 kW, dynamisches Ziel max(Grundziel, Monatsmaximum − Marge), mind. 2 kW. `Peak_WallboxMode` Standard 0 (Wallbox ausnehmen) |
| E11 (08.12.) | `Peak_Mode` 2 MANUELL (feste Momentangrenze) ist gewünscht. `Peak_TargetW` dort 0–17 000 W (Hausanschluss 3 × 25 A), eigenes Profil nötig. Plan des Nutzers: über `Peak_ReserveSOC` normal, darunter Netzbezug bis `Peak_TargetW`, Überschuss aus der Batterie |
| E12 (08.12.) | `Peak_MarginW` als Einstellung (Standard 300 W). Kein Vorlauf in v1. `Peak_ReserveSOC`/`Peak_ReserveW` sind Einstellungen des Moduls, nicht des GEN24. Gerätetest offen: Schläft der GEN24 ein, wenn wir die Entladung über dem nativen Mindest-SOC sperren (wie am 29.11. bei ca. 45 % SOC beobachtet), und wie schnell reagiert er dann? |
| E13 (08.12.) | Ergänzung A angenommen: Die Spitzenkappung darf auch über der Reserve Entlade-Limits (LimDis, WbDis) anheben (`STAGE_OVERRIDE`) |

## 9. Offene Fragen (Stand 07.12.2026) – beantwortet

1. Stichtag Linz Netz: nicht relevant. Der Nutzer betreibt die Spitzenkappung schon vorher, als würde sie gelten. Ein- und ausgeschaltet wird über `Peak_Mode` (0 = OFF).
2. Der Forecast (32700/48862) deckt **alle PV-Anlagen** ab: Hausdach, Zaun, Garage und PV-Other.

## (alt) Offene Fragen vom 06.12.2026 – beantwortet, siehe 8

1. **Tarif:** Wie wird die Spitze bei dir abgerechnet (Linz-Netz)? Maßgeblich kann sein:
   - das Monatsmaximum der Viertelstunden,
   - ein Mittel mehrerer Spitzen,
   - ein Jahreswert.

   Seit wann gilt das, und welches Ziel in kW schwebt dir vor? Davon hängen das dynamische Ziel und das Reporting ab.
2. **Wallbox vs. Spitzenkappung:** Während das Auto lädt: Spitze akzeptieren (Wallbox ausnehmen) oder aus der Batterie decken? Oder beides als Einstellung?
3. **Forecast-Quelle:** Gibt es in IPS schon eine Prognose? Falls nein, welche Quelle bevorzugst du? Forecast.Solar ist kostenlos und kennt mehrere Flächen. Solcast hat ein kostenloses Kontingent für Hobbynutzer.
4. **Wallbox Mode 3 DYNAMISCH:** gewünscht? Oder reichen die festen Stufen?
5. **Reporting-Modul:** eigenes Modul in derselben Bibliothek ok? Soll es einen dynamischen Energiepreis kennen (z. B. Spot-Tarif), oder bleiben feste ct/kWh plus SNAP/WiNAP?
6. **Alte Stufen 95 %/1500 W und 85 %/100 W:** War gemeint „unter 95 % max. 1500 W, unter 85 % max. 100 W“?
7. **Ladeerkennung:** Bleiben 1000 W Start und 300 s Ende-Verzögerung? Später könnte auch der Status vom Wattpilot über OCPP („Charging“) die Ladung erkennen.
