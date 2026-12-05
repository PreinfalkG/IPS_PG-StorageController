# Storage Controller – Detailentwurf v2
Der erste Schritt ist ein SOC-gesteuerter Basis-Controller mit vier Funktionen auf der Modbus-Steuerung des GEN24. Spitzenkappung, Wallbox und Forecast kommen später als zusätzliche Funktionen, ohne den Kern zu ändern.
Entwurf zum Abstimmen, Stand 21.11.2026. Noch kein Code. Ersetzt v1.

## 1. Scope und Leitplanken
Der Controller ersetzt die zeitabhängige Batteriesteuerung des GEN24 komplett, weil diese den SOC nicht einbezieht. Es gibt keinen Mischbetrieb mit nativen GEN24-Funktionen.
Funktion
Bedeutung
Register (Modell 124)
Min Battery Charge (Erzwungene Nachladung)
Batterie lädt mit mindestens X W
OutWRte negativ (Bit 1), ChaGriSet = 1
Limit Battery Charge
Ladeleistung höchstens X W
InWRte ≥ 0 (Bit 0)
Limit Battery Discharge
Entladeleistung höchstens X W
OutWRte ≥ 0 (Bit 1)
Min Battery Discharge (Erzwungene Einspeisung)
Batterie entlädt mit mindestens X W, Hausverbrauch inklusive
InWRte negativ (Bit 0)
Min Battery Discharge ist ein Sollwert für die Batterieleistung am GEN24. Die Netzeinspeisung ergibt sich daraus: 2500 W Entladung bei 500 W Hausverbrauch sind 2000 W Einspeisung. Eine Regelung auf einen Einspeisewert am Zählpunkt gehört nicht zu v1 (siehe Abschnitt 2).
Leitplanken:
- Nur der Storage Controller schreibt die Batterie-Register. Gilt keine Forderung, läuft der GEN24 im nativen Normalbetrieb (Mod 0, Automatik).
- Mehrere PV-Anlagen: Die Batterie hängt nur am GEN24. Die Leitgröße für spätere Funktionen ist der Netzanschlusspunkt (Linz-Netz, alle 5 s).
- Namen: Bibliothek IPS_PG-StorageController, Modul StorageController, Präfix STORC.
- Alle Watt-Einstellungen: -1 = aus, 0 = sperren, > 0 = Watt. MODE pro Funktion: 0 OFF, 1 AUTO, 2 MANUELL.
- Wochenpläne bleiben extern und setzen nur Variablen.

## 2. Baukasten und Erweiterbarkeit
Jede Funktion ist ein eigener Baustein, der seine Variablen selbst beschreibt. Kern, Arbiter und Actuator kennen keine Funktion im Detail. Eine neue Funktion ist eine neue Klasse plus ein Eintrag in der Funktionsliste.
Baustein
Aufgabe
IPS-abhängig
Funktion (Interface)
settings() deklariert die Variablen, evaluate() liefert Forderungen
nein
Forderung
Art (Obergrenze Laden/Entladen, Mindestwert Laden/Entladen), Watt, Quelle, Priorität, Grund
nein
InputSnapshot
normalisierte Eingänge mit Frische-Prüfung
ja (dünn)
Arbiter
löst Konflikte in Prioritätsstufen und liefert genau einen Zielzustand
nein
Actuator
einziger Schreiber auf das Modbus-Gerät
ja
Takte: ereignisgesteuert bei jedem Linz-Netz-Update (5 s) mit Timer-Fallback, dazu ein langsamer Takt alle 60 s.
Prioritätsstufen im Arbiter (für später vorbereitet): Sicherheit, dann Obergrenzen, dann Freigaben (Override), dann Mindestwerte.
Später
Neue Eingänge
Neue Forderungen
Kern ändern?
Spitzenkappung
Linz 1.7.0 und 1.8.0 (schon im Snapshot)
gibt Entladung frei (Stufe Freigabe), deckelt Netzladung
nein
Wallbox-Schutz
OCPP-Leistung
Obergrenze Entladen
nein
Wallbox-Begrenzung (Ampere)
OCPP
eigener Ausgang, zweiter Actuator
Arbiter unverändert
Forecast
PV-Forecast, PV gesamt
verändert Stufen und Obergrenzen dynamisch
nein
Netzpunkt-Regelung (Einspeise-Sollwert)
Linz 5 s
Mindestwert Entladen dynamisch
nein

## 3. Eingänge
Alle Quellen werden im Modul-Formular als Variablen gewählt, es gibt keine festen IDs.
Eingang
Quelle
Verwendung in v1
Frische
SOC
Modbus 124 ChaState
Pflicht für alle Stufen
≤ 15 s
Batterieleistung
VA BatteryPower (Modell 160, positiv = Laden)
Plausibilität, Anzeige
≤ 15 s
Umrechnungsbasis
WChaMax (Modell 124)
Watt in Prozent
statisch
Netz Bezug, Einspeisung (W, Wh)
Linz-Netz 1.7.0, 1.8.0, 2.7.0, 2.8.0
Anzeige, Plausibilität, optionaler Einspeisedeckel
≤ 30 s
PV gesamt
deine Summenvariable
Anzeige und Log, später Forecast
je nach Quelle
GEN24 AC-Leistung
Modell 11x
Plausibilität
≤ 15 s
Ein veralteter SOC führt zum Fehlerstatus und zur Freigabe der Register (siehe Abschnitt 6). Der Fronius-Smartmeter wird nicht verwendet.

## 4. SOC-Logik der vier Funktionen
Jede Funktion arbeitet im MODE MANUELL mit festen Werten und im MODE AUTO mit SOC-Stufen. Eine Hysterese (Eigenschaft SOC_Hyst, Standard 1 %) verhindert Flattern an den Schwellen, die Stufenanzahl ist je Funktion einstellbar (Standard 3). Das ist ein Vorschlag, bitte prüfen (F3, F4).
Funktion
MANUELL
AUTO (Stufen)
Beispiel
Min Battery Charge
MinChg_Manual_W bis MinChg_Manual_TargetSOC
Stufen (Watt, Ziel-SOC): es gilt die erste Stufe (aufsteigend nach Ziel), deren Ziel-SOC noch nicht erreicht ist
5000 W bis 60 %, 2000 W bis 90 %: SOC 50 → 5000 W, SOC 70 → 2000 W, SOC 90 → aus
Limit Battery Charge
LimChg_Manual_W (SOC-unabhängig)
Stufen (ab SOC, max. Watt): das kleinste Limit aller Stufen mit SOC ≥ Schwelle
ab 80 % max. 3000 W, ab 95 % max. 500 W
Limit Battery Discharge
LimDis_Manual_W (SOC-unabhängig)
Stufen (bis SOC, max. Watt): das kleinste Limit aller Stufen mit SOC ≤ Schwelle
bis 40 % max. 1000 W, bis 20 % 0 W (gesperrt)
Min Battery Discharge
MinDis_Manual_W, solange SOC > MinDis_Manual_FloorSOC
Stufen (Watt, Untergrenze): es gilt die Stufe mit der höchsten erfüllten Untergrenze (SOC > Untergrenze)
3000 W über 60 %, 1000 W über 30 %: SOC 70 → 3000 W, SOC 50 → 1000 W, SOC 25 → aus
Konvention: Limits -1 = aus, 0 = sperren, > 0 = Watt. Mindestwerte: ≤ 0 = aus (die Nachladeleistung ist neu positiv, bisher negativ).
Variablen je Funktion (Fn = MinChg, LimChg, LimDis, MinDis): {Fn}_Mode, {Fn}_Manual_W, bei den Mindestwerten zusätzlich Ziel- bzw. Untergrenzen-SOC, dazu {Fn}_StufeN_SOC und {Fn}_StufeN_W. Status: State, Decision_Reason, Target_Mod, Target_InWRte_W, Target_OutWRte_W, Last_Write, Write_OK_Cnt, Write_Err_Cnt.
Eigenschaften im Formular (bewusst nicht per Wochenplan änderbar): OwnInSide und OwnOutSide (siehe Abschnitt 7), SOC_Hyst, MaxCharge_W, MaxDischarge_W, Fallback_W (Standard 50 W, siehe Abschnitt 5), HeartbeatSec (Standard 300), MaxExport_W (optional, aus), Variablen-Mapping der Eingänge.

## 5. Arbiter: Zusammenspiel der vier Funktionen
Die vier Funktionen teilen sich zwei Register. Echte Konflikte gibt es nur zwischen Mindestwert und Obergrenze derselben Richtung und zwischen den beiden Mindestfunktionen.
Paar
Register
Verhältnis
Min Charge und Limit Discharge
OutWRte (Bit 1)
gegenläufig, kein Konflikt: bei aktiver Nachladung ist Entladen ohnehin ausgeschlossen
Min Discharge und Limit Charge
InWRte (Bit 0)
gegenläufig, kein Konflikt
Min Charge und Limit Charge
OutWRte negativ, InWRte positiv
gleiche Richtung: Ist der Mindestwert größer als die Obergrenze, gilt die Obergrenze (Vorschlag F1)
Min Discharge und Limit Discharge
InWRte negativ, OutWRte positiv
gleiche Richtung: Obergrenze gewinnt (F1)
Min Charge und Min Discharge
beide Register
widersprüchlich: Min Charge hat Vorrang, Warnung im Log (Vorschlag F2)
Ablauf bei jedem Zyklus:
- Frische und Plausibilität prüfen, bei Fehler die Register freigeben.
- Jede Funktion mit MODE ≠ OFF liefert ihre Forderung.
- Obergrenzen: je Richtung das Minimum.
- Mindestwerte werden auf die Obergrenze derselben Richtung gekürzt. Min Charge vor Min Discharge.
- Abbildung auf die Register: OutWRte = -Min Charge, sonst +Limit Discharge, sonst frei. InWRte = -Min Discharge, sonst +Limit Charge, sonst frei. Mod-Bits entsprechend, Raten = Watt / WChaMax × 100 auf 0,01 % gerundet, begrenzt auf MaxCharge_W und MaxDischarge_W.
- Validierung: bei Mod 3 muss -InWRte ≤ OutWRte gelten, und nie beide Richtungen 0 W (dann Entladung auf Fallback_W, laut Community lehnt der GEN24 beides auf 0 ab, am Gerät zu verifizieren).
- Zielzustand und Begründung gehen an den Actuator und ins Log.

## 6. Actuator
Der Actuator ist der einzige Schreiber und kennt nur den Zielzustand (Mod, InWRte, OutWRte, ChaGriSet).
- Er schreibt per RequestAction auf die Modbus-Variablen der Instanz 124 (Mapping im Formular), nie parallel und mit mindestens 1 s Abstand.
- Schreibreihenfolge: Kommen Mod-Bits hinzu, zuerst die Raten, dann Mod. Fallen Bits weg, zuerst Mod. Bei Mod 3 eine Reihenfolge, die nie ein ungültiges Fenster erzeugt.
- Geschrieben wird bei Änderung und zusätzlich als Heartbeat alle HeartbeatSec (Standard 300 s).
- Watchdog: InOutWRte_RvrtTms wird auf 3 × Heartbeat gesetzt (Standard 900 s) und bei Start und im Betrieb kontrolliert. Fällt IP-Symcon aus, fällt der GEN24 nach Ablauf auf den Normalbetrieb zurück.
- Readback nach spätestens 6 s. Bei Abweichung bis zu 3 Wiederholungen, danach Fehlerstatus, Freigabe und Meldung.
- Bit-Merge: Es werden nur die Bits und Raten der eigenen Seiten überschrieben, die Gegenseite bleibt wie gelesen.
- ChaGriSet wird vom Controller nie geschrieben. Steht es auf 0, gibt der Controller eine Warnung aus. MinRsvPct bleibt unberührt (offen: F7).
- Bei Fehler, beim Deaktivieren und beim Beenden werden die eigenen Seiten freigegeben (Bits löschen, Raten 100 %). Beim Start werden zuerst die Register gelesen, dann erst geschrieben.

## 7. Betrieb und Umstellung
Die beiden Register-Seiten sind der Eigentumsschalter: InWRte-Seite (Limit Charge, Min Discharge) und OutWRte-Seite (Limit Discharge, Min Charge). Der Actuator schreibt nur Seiten, die ihm laut OwnInSide und OwnOutSide gehören. Alle anderen Seiten werden berechnet und geloggt, aber nicht geschrieben (Beobachten). Das Ergebnis wird mit den tatsächlichen Registerwerten verglichen.
- Beobachten, ca. eine Woche lang, mit dem bisherigen Controller noch aktiv.
- Den bisherigen Controller abschalten, beide Seiten auf live stellen.
Nie dürfen der alte und der neue Controller dieselbe Seite gleichzeitig beschreiben.

## 8. Teststrategie
Die Tests laufen als reines PHP in der Kommandozeile, ohne IP-Symcon, mit einem GEN24-Simulator (Exception bei ungültigem Fenster):
- Alles aus: Mod 0, Raten 100 %.
- Limit Charge: Stufen bei SOC 79, 80, 95 und 100 %.
- Limit Discharge: Stufen bei SOC 45, 40 und 20 %.
- Min Charge: Stufen, Ziel-SOC und Hysterese.
- Min Discharge: Stufen, Untergrenze und Hysterese.
- Konflikte: Min gegen Limit derselben Richtung, Min Charge gegen Min Discharge.
- Beide Richtungen 0: Fallback.
- Schreibreihenfolge am Simulator: nie Exception.
- Optionaler Einspeisedeckel.
- Veraltete Eingänge: Freigabe.
- Neustart, Heartbeat und Watchdog.
- Zufallstests der Invarianten: Fenster gültig, Raten 0 bis 100 %, nie 0 und 0.

## 9. Fragen an dich
F1 bis F5 und F7 brauche ich vor Phase 1, die übrigen können wir parallel klären. Wenn mein Vorschlag passt, reicht ein "passt".
Nr
Frage
Mein Vorschlag
F1
Min Battery Charge 5 kW, aber Limit Battery Charge 3 kW (gleiche Richtung): Welche Funktion gewinnt? Dasselbe bei Min und Limit Discharge.
Die Obergrenze gewinnt, der Mindestwert wird auf das Limit gekürzt und im Log vermerkt.
F2
Min Battery Charge und Min Battery Discharge gleichzeitig aktiv (z. B. überlappende Wochenpläne): Was soll passieren?
Min Charge hat Vorrang, Warnung im Log. Alternative: beide aus.
F3
Passt die Stufenlogik aus Abschnitt 4 (ab/bis SOC, kleinstes Limit gewinnt, Hysterese 1 %)? Reichen 3 Stufen pro Funktion?
Ja, Standard 3 Stufen, einstellbar bis 5.
Geändert am 05.12.2026 (lokale Kopie, nicht im Original-Doc): Statt „kleinstes Limit gewinnt“ gilt bei allen Funktionen der Wert der
Stufe, in deren SOC-Bereich der SOC liegt. Limit Battery Charge: ab SOC (≥, höchste erreichte Schwelle). Limit Battery Discharge:
unter SOC (<, niedrigste erreichte Schwelle). Min Battery Charge: unter Ziel-SOC (<), Min Battery Discharge: über Untergrenze (>), beide
in der Rechnung unverändert. Reihenfolge der Stufen egal, Hysterese 1 % je Grenze. Beschriftung in IPS: „Stufe n ab/unter/über SOC“,
Limits „Stufe n max W“.
F4
Im MODE MANUELL: Soll der Watt-Wert SOC-unabhängig gelten, bei den Mindestwerten nur mit Ziel- bzw. Untergrenzen-SOC?
Ja. Der Wochenplan setzt MODE, Watt und diese SOC-Werte.
F5
Welche Dauerleistung soll der Controller für Laden und Entladen annehmen? WChaMax liefert 20480 W, das ist nur die Bezugsgröße der Prozente.
MaxCharge_W und MaxDischarge_W im Formular, Standard 10000 W (GEN24 10 kW). Bitte die BYD-Dauerleistung nennen.
F6
Gibt es am Zählpunkt eine maximale Einspeiseleistung (Netzzugang, mehrere Wechselrichter)? Soll Min Battery Discharge darunter gedeckelt werden?
Optional MaxExport_W (aus). Bei Überschreitung (Linz 2.7.0) wird Min Discharge reduziert.
F7
Native GEN24-Einstellungen im Fronius-Web: Ist die zeitabhängige Batteriesteuerung leer, der Betrieb auf Automatik, "Laden aus dem Netz" erlaubt, und welcher native Mindest-SOC ist eingestellt?
Normalbetrieb = Mod 0, MinRsvPct unberührt, ChaGriSet nur bei Min Charge auf 1. Bitte die Werte nennen.
F8
Umstellung: erst Beobachten, dann beide Seiten gemeinsam live, oder Seite für Seite?
Beobachten (ca. 1 Woche), dann beide Seiten gemeinsam.
F9
Schreiben Notstrom Controller, HOME Controller oder PV Überschuss Steuerung auf die Register von Modell 124 (StorCtl_Mod, InWRte, OutWRte, ChaGriSet, MinRsvPct) oder auf eine Notstrom-Reserve?
Die Referenzen der Modbus-Variablen in IP-Symcon prüfen (Rechtsklick auf die Variable) und mir die Treffer nennen.
F10
Variablennamen: Englisch wie bei dir (Min Battery Charge usw.)?
Ja, Idents MinChg_*, LimChg_*, LimDis_*, MinDis_*, Anzeigenamen englisch.
F11
Ausfall von IP-Symcon: Rückfall des GEN24 auf Normalbetrieb nach 15 Minuten (Watchdog 900 s). Passt das?
Ja.

## 10. Phasenplan
Phase
Inhalt
1
Kern ohne IPS: Funktionen, Arbiter, GEN24-Simulator, Tests (Code mit Testbericht)
2
Modul-Hülle: Eigenschaften, Variablen, Mapping, Beobachten ohne Schreiben
3
Actuator, Watchdog und Umstellung über den Eigentumsschalter
4
Erweiterungen einzeln: Spitzenkappung, Wallbox-Schutz und -Begrenzung, Forecast, Netzpunkt-Regelung

## 11. Antworten vom 21.11.2026 und neue Punkte
Entschieden: F1 bis F4 passen wie vorgeschlagen. F5: Dauerleistung Laden und Entladen 9500 W (MaxCharge_W, MaxDischarge_W). F9: Die anderen Controller schreiben zwar auf dieselben Register, sind aber deaktiviert und werden nach dem Umstieg gelöscht. Damit gibt es beim Umstieg keinen aktiven zweiten Schreiber.
F7, Ist-Stand der nativen Einstellungen: Mindest-SOC 7 %, Reservekapazität für Notstrom 25 % (Winter), Warnlimit 20 %, Laden aus anderen Generatoren und aus dem Netz erlaubt, Zeitpläne leer.
Nr
Neue Frage
Mein Vorschlag
F12
Der Modbus-Wert MinRsvPct steht aktuell auf 10 %. Er ersetzt laut Community im Modbus-Modus (Mod ≠ 0) die native Grenze. Dann könnte die Batterie unter die 25 % Notstrom-Reserve entladen. Soll der Controller MinRsvPct auf die Reserve setzen, und soll es dazu eine Setting-Variable Reserve_SOC geben, die du beim Saisonwechsel parallel zum Fronius-Web änderst?
Ja, Standard 25 %. Zusätzlich am Gerät prüfen, was MinRsvPct im Modbus-Modus wirklich bewirkt.
F13
ChaGriSet steht auf GRID und das Fronius-Web erlaubt das Laden aus anderen Quellen. Bei ChaGriSet = 0 würde die Batterie im Modbus-Modus eventuell nicht mehr aus den anderen PV-Anlagen laden.
ChaGriSet bleibt auf 1 und wird nie zurückgesetzt. Am Gerät prüfen, wie sich 0 verhält.
F14
Die Floor-SOC-Werte von Min Battery Discharge sollten nicht unter die Notstrom-Reserve fallen.
Der Controller begrenzt die Untergrenze auf mindestens Reserve_SOC.
Geräte-Tests vor dem Scharfschalten (am Gerät prüfen, nicht aus der Doku ableitbar): Entladeuntergrenze im Modbus-Modus gegen MinRsvPct, Verhalten einer erzwungenen Entladung an der Untergrenze, erreichte Netzladeleistung gegen den Sollwert, Verhalten bei beiden Richtungen auf 0 W, Verhalten von ChaGriSet = 0.
Stand Phase 1: Der Kern ist umgesetzt und getestet (Funktionen, Arbiter, Actuator-Plan, Controller, GEN24-Simulator). Reserve_SOC ist als Parameter vorbereitet. Die Floor-Begrenzung aus F14 folgt im Modul.
Entschieden am 22.11.2026: F12 und F14 passen (Reserve_SOC, Untergrenzen mindestens Reserve). F13: ChaGriSet wird nie geschrieben, bei Wert 0 gibt der Controller nur eine Warnung aus. Phase 1 ist entsprechend angepasst (53 Prüfungen bestanden).

## 12. Stand Phase 2 (23.11.2026)
Entschieden: F6 Einspeisegrenze am Zählpunkt 12.400 W (Marge 500 W, optionaler Deckel für Min Battery Discharge). F8 erst Beobachten, dann beide Seiten gemeinsam live. F11 Watchdog 900 s.
Umgesetzt: Das IP-Symcon-Modul StorageController (Präfix STORC) in der Bibliothek IPS_PG-StorageController. Es legt die Settings-Variablen aus dem Schema der Funktionen an, liest SOC, Netz und Register aus den im Formular gewählten Variablen und läuft ereignisgesteuert beim Linz-Netz-Update mit Timer-Fallback. Der Standard ist Beobachten, ohne OwnInSide und OwnOutSide wird nichts geschrieben.
Zusätzlich im Kern: Reserve_SOC als globale Einstellung (setzt MinRsvPct, begrenzt die Untergrenzen von Min Battery Discharge), Einspeisedeckel, Warnung bei ChaGriSet = 0.
Tests: 64 Prüfungen im Kern (inklusive 30.000 Zufallszyklen) und 23 Prüfungen des Moduls gegen einen IPS-Mock und den GEN24-Simulator. Der Mock ersetzt keinen Test in echtem IP-Symcon.
Noch zu verifizieren in IP-Symcon: RequestAction auf die Modbus-Variablen (Prozentwerte mit Faktor), Profile und MessageSink am Linz-Netz-Update.
Erster Test: Instanz anlegen und beobachten. Alle Modes stehen auf OFF, WouldWrite sollte nur das Lösen des aktuellen Mod 1 zeigen (mod=0). Danach einzelne Funktionen im Beobachten probieren. Live erst nach dem Abschalten der alten Blöcke.