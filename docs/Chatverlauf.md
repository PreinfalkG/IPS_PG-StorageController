# Chatverlauf: GEN24 Modbus-Check und Storage Controller (IP-Symcon)

Zeitraum: 14.11.2026 bis 27.11.2026

Hinweis: Deine Nachrichten sind im Wortlaut enthalten (Anhänge nur als Dateiname oder Beschreibung). Meine Antworten sind zusammengefasst, wo mit "[gekürzt]" markiert. Werkzeugaufrufe, Rohausgaben und Code stehen nicht im Verlauf, die Ergebnisse liegen in den gelieferten Dateien (siehe Dateiliste am Ende).

---

## 1. Check "124 - Storage"

**Du:** Ich habe eine PV Anlage mit GEN24, BYD Speicher, Ohmpilot, Wattpilot, ... In den nächsten Tagen möchte ich meinen bestehenden Storage-, Wallbox Controller in IP-Symcon mit dir auf neue Beine stellen. Basis ist die Steuerung des GEN24 über ModBus ... Können wir jetzt als Vorarbeit mein IP-Symcon Modbus Gerät "124 - Storage" genau querchecken? ... Auch die virtuellen Adressen bitte querchecken. (Anhänge: Screenshots, modbus GEN24 - 124 Storage.json, Fronius Register Map xlsx)

**Claude [gekürzt]:** Das Modbus-Gerät passt (alle Adressen, Datentypen, Faktoren, Schreibrechte korrekt). Verbesserungen: Datenblock 40353–40378 statt Einzelabfragen, VAChaMax nur lesen, RvrtTms als Watchdog nutzen. Die virtuellen Adressen sind zum Lesen brauchbar, beim Schreiben gab es Logikfehler: Bit-Logik von StorCtl_Mod (Mod nie 3, Deaktivieren setzte Mod 1 statt Bit zu löschen), Fallback bei ungültigem Fenster, Schreibreihenfolge, Division durch 0, 0 W bei CHARGE_MIN/DISCHARGE_MIN, ControlActive ohne Bits, Kosmetik (-24480 statt -20480, Tippfehler). Empfehlung: virtuelle Adressen als Leseschicht, Schreiben über eine zentrale Controller-Funktion.

## 2. Optimiertes 124-JSON

**Du:** Könntest du mir ein optimiertes 'modbus GEN24 - 124 Storage.json' für den Import erstellen und alle deine Punkte korrigieren/optimieren (z.B. Bit-Logik für StorCtl_Mod und alles andere)

**Claude [gekürzt]:** Datei `modbus GEN24 - 124 Storage (optimiert).json` geliefert: korrigierte Bit-Logik (| = / & ~), nur eigene Funktion abschalten, gültige Fenster, sichere Schreibreihenfolge, Guards, ControlActive mit Bits. 13.980 Fälle gegen simulierten GEN24 getestet. Datenblock musste manuell gesetzt werden (Start 40353, Anzahl 26).

**Du:** (Screenshot Datenblock) Könnte die Datenblock konfiguration so passen?
**Claude:** Ja (FC 03, Start 40353, Anzahl 26, 2000 ms).

**Du:** Anbei wieder der Export als json ... Kannst du das mal checken
**Claude [gekürzt]:** Export in Ordnung, Datenblock korrekt (Poller 4000 ms im Export). Profile werden beim Import nicht überschritten (-24480, 0-W-Labels, Tippfehler noch alt).

**Du:** Was muss ich bei CHARGE_MIN und DISCHARGE_MIN genau ändern?
**Claude:** Assoziation bei Wert 0 jeweils auf `0 W - DEAKTIVIERT`.

**Du:** wo genau sind die Tippfehler bei ChaSt und StorCtl_Mod
**Claude:** ChaSt Wert 3 "DISCHAGING" -> "DISCHARGING"; StorCtl_Mod Wert 2 und 3 "DiSCHARGE" -> "DISCHARGE".

## 3. Weitere Modbus-Geräte

**Du:** Können wir das Gerät '160 MPPT' auch noch checken und optimieren
**Claude [gekürzt]:** Adressen korrekt. Fund: dynamische Scale Factors, deshalb Datenblock 40263/90. Weitere Änderungen: BatteryEfficiency-Ident, -0,01-Platzhalter bei DCP, DCW_TOTAL, neue VA `BatteryPower`.

**Du:** wenn ich das json importiere, werden dann die Variablen neu angelegt und bekommen neue IDs?
**Claude:** Sehr wahrscheinlich bleiben alle bestehenden IDs erhalten (Zuordnung über Ident), nur BatteryPower ist neu. Absicherung: IDs notieren, ggf. in temporärer Instanz testen.

**Du:** checke und optimiere auch die '123 Controls'
**Claude [gekürzt]:** Adressen korrekt; Datenblock 40237/26; WMaxLim_Ena und RvrtTms schreibbar; Name von 40262 korrigiert; Hinweis zu WMaxLimPct und RvrtTms.

**Du:** 122 Status / 121 Settings / 120 Nameplate / 11x Inverter / 001 Common
**Claude [gekürzt]:** Alle Adressen korrekt, jeweils Datenblock gesetzt. 122: neue VA Ris_Ohm. 11x: Fehler in VA_Efficiency (Division durch 0) korrigiert. 001: Fehler bei String-Längen (Länge = Zeichen, nicht Register), gleiche Korrektur in 160 und 122. Profile-Korrekturen von Hand nötig (Var.1, OperatingState, PvInverterStatus, InverterControls).

## 4. Konzept Storage Controller

**Du:** Mein jetziger Controller ist über die Jahre entstanden ... [vier Blöcke: Erzwungene Nachladung, Limit Battery Charge, Limit Battery Discharge, Wallbox Controller] Ich möchte einen ganz neuen Controller erstellen ... Spitzenkappung vom Netzbezug ... Wochenpläne extern ... Bitte vorerst eine Analyse und ein Konzept ...

**Claude [gekürzt]:** Analyse: vier Blöcke, aber nur zwei Register-Seiten (InWRte, OutWRte), mehrere Schreiber konkurrieren; Watchdog RvrtTms stand auf 0. Recherche (Peak Shaving, evcc, Predbat, Fronius-Praxis, Netzentgelte). Konzept: Modul, ein Schreiber (Actuator), ein Entscheider (Arbiter), Watt-Konvention -1/0/>0, zwei Takte, Fail-safe, Beobachtungsmodus. Entscheidungen D1–D8.

**Du:** D1 Modul passt; D2 und D4 noch erklären; D3 passt; D5 ja; D6 Controller darf Wattpilot begrenzen (OCPP-Modul); D7 ja; D8 Beobachtungsmodus super, Schattenmodus erklären. Wichtig: Tronity-SOC, Linz-Netz Smart Meter Adapter (verrechnungsrelevant).
**Claude:** Erklärungen zu D2, D4, D8; Linz-Netz-Zähler als einzige Quelle für die Spitzenkappung; Wattpilot-Limit abhängig vom OCPP-Modul; Tronity-Hinweis.

**Du:** Update-Rate des Adapters 5 s; Tronity falscher Screenshot; OCPP-Modul bietet vermutlich kein SetChargingProfile; D2, D4, D8 OK.

## 5. Detailentwurf und Scope-Änderung

Claude erstellte das Dokument "Storage Controller – Detailentwurf" (v1).

**Du:** Bitte ändern wir vorerst den Scope auf: Erzwungene Nachladung (Min Battery Charge), Limit Battery Charge, Limit Battery Discharge, Min Battery Discharge (Erzwungene Einspeisung, Hausverbrauch inkludiert) ... Namen IPS_PG-StorageController / StorageController / STORC gut ... mehrere PV-Anlagen, BYD 22,1 kWh am GEN24 ... alte Skripte bewusst nicht teilen ... Detailentwurf noch mal erstellen.
**Claude:** Detailentwurf v2 (Scope, Baukasten, Eingänge, SOC-Logik, Arbiter, Actuator, Umstellung, Tests, Fragen F1–F11, Phasenplan).

**Du:** F1/F2 passt; F3/F4 passt; F5 9500 W (320–480 V, 22 A); F7 Min-SOC 7 %, Reserve 25 %, Laden aus Netz erlaubt, GEN24-Zeitpläne leer; F9 andere Controller deaktiviert, werden gelöscht.

## 6. Phase 1 (Kern)

**Claude [gekürzt]:** Kern als reines PHP (Funktionen, Arbiter, Actuator-Plan, Controller, GEN24-Simulator), 48 Prüfungen inklusive 30.000 Zufallszyklen. Neue Punkte F12 (Reserve_SOC/MinRsvPct), F13 (ChaGriSet), F14.

**Du:** F12/F14 passt. F13: ChaGriSet ist auf 1, ich glaube dieses Register beschreiben wir lieber nicht. Gib eine Warnung aus falls es mal auf 0 ist. Was sind deine Fragen zu F6, F8, F11?
**Claude:** ChaGriSet wird nie geschrieben, Warnung bei 0 (53 Prüfungen). Fragen zu F6 (Einspeisegrenze), F8 (Umstellung), F11 (Watchdog).

**Du:** F6 12.400 Watt; F8 erst beobachten, dann beide Seiten gemeinsam live; F11 900 s passt.

## 7. Phase 2 (Modul)

**Claude [gekürzt]:** IP-Symcon-Modul `StorageController` (Präfix STORC) mit Variablen aus dem Schema, Formular, Timer und Ereignis, Readback mit 3 Wiederholungen, Heartbeat, Einspeisedeckel 12.400 W, Beobachtungsmodus als Standard. 64 Kern- und 23 Modul-Prüfungen (Mock). Paket `IPS_PG-StorageController_Phase2.zip`. Offen: Test in echtem IP-Symcon (RequestAction auf Modbus-Variablen, Profile, MessageSink).

## 8. Letzte Anfrage

**Du:** kannst du mir den ganzen Chat verlauf zum Download geben
**Claude:** Diese Datei.

---

## Gelieferte Dateien (in diesem Chat erstellt)

- modbus GEN24 - 001 Common (optimiert).json
- modbus GEN24 - 11x Inverter (optimiert).json
- modbus GEN24 - 120 Nameplate (optimiert).json
- modbus GEN24 - 121 Settings (optimiert).json
- modbus GEN24 - 122 Status (optimiert).json
- modbus GEN24 - 123 Controls (optimiert).json
- modbus GEN24 - 124 Storage (optimiert).json
- modbus GEN24 - 160 MPPT (optimiert).json
- IPS_PG-StorageController_Phase2.zip
- Dokument "Storage Controller – Detailentwurf" (Claude Docs, Abschnitte 1–12)
