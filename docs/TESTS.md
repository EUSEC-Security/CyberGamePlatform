# Tests und Qualitätssicherung

## Automatisierte Tests – tatsächlich ausgeführt

Umgebung: lokaler Linux-Rechner, **PHP 8.3.6 CLI**, eingebauter PHP-Webserver (8 Worker, **HTTP** statt HTTPS), Chrome headless. Datum der Ausführung: 20.11.2026 (also vor dem 1. Dezember – Produktivlogik für Dezembertage wurde per CLI-Zeitsimulation geprüft).

```
php tests/run_tests.php
→ HTTP-Tests: 182 bestanden, 0 fehlgeschlagen
→ Kommandozeilen-Tests: 85 bestanden, 0 fehlgeschlagen
```

| Bereich | Geprüft (Auszug) |
|---|---|
| Installation | Setup-Schlüssel nur per Datei; falscher Schlüssel/manipuliertes Ticket; 8 Schritte; Path-Traversal; doppelter Name; zwei Institutionen (Betreiber + Einladung); Einladung nur einmal; Installationstest (Losnummern, Ziehungstickets); SVG mit Skript abgelehnt |
| Kalender | direkt spielbar (kein Start-/Schlüsselschritt, kein Codearchiv); keine Antworten im HTML; Hinweis „nur einmal angezeigt“; Gewinnspiel aus → keine Verlosung |
| Datumslogik | Zeitzonengrenze 30.11. 23:59:59 ↔ 01.12. 00:00 (Berlin); 24./25.12.; falsches Jahr; heute/gesperrt/vergangen; vergangene Türchen nur zum Nachlesen ohne Los; Mitternachts-Kulanz für Tickets |
| Losziehung | Ticket nur bei richtiger Antwort; Ziehung vor Ablauf des Countdowns abgelehnt (9 s vs. 10 s); Ticket nur einmal; nach 15 min abgelaufen; manipulierte Signatur/anderer Tag; Ticket anderer Institution bzw. Test↔Produktiv ungültig; Format `L05-XXXX-XXXX`, Prüfziffer 6 Ziffern, Zeit mit Sekunden; IP-Tageslimit (3 → 4. und 5. Los abgelehnt) |
| Parallelität | 16 Prozesse bzw. 10 HTTP-Anfragen mit **einem** Ticket → genau 1 Los; 16 Tickets parallel → 16 verschiedene Lose |
| Gewinner & Abholung | Markieren nur mit Gewinntext; Hauptseite „Bisher haben gewonnen“ mit Losnummer + Gewinn (HTML-escaped), Abholhinweis mit E-Mail + Glückwunsch; **keine** Prüfziffer/Ziehungszeit öffentlich; Zufallsvorschlag; Abholprüfung erkennt falsche Prüfziffer und abweichende Zeit; „abgeholt“ erscheint auf der Hauptseite; Nicht-Gewinner nicht abholbar; Testlos produktiv ungültig; Gewinnerliste neu aufbaubar |
| Mehrsprachigkeit | ohne Browsersprache → Englisch; nicht vorhandene Sprache → Fallback; Präferenzliste mit q-Werten (de-AT → de, nb → no); Sprachwahl per Link schlägt Browser; ungültige Codes ignoriert; neue Sprache per Datei (fr) inkl. Fallback je Schlüssel und je Element; Einschränkung „enabled“; übersetzte API-Fehlermeldungen; Institutionstexte, Gewinnkatalog und Teilnahmebedingungen mit Fallback-Kette; Texte je Sprache im Dashboard speichern; alle Sprachdateien gültig |
| Ablaufplan & Design | 12 statt 24 Elemente (Element 13 nicht mehr erreichbar); eigener Zeitraum (6 Ostereier ab 28.03.); Modus „alle gleichzeitig“; mehr Elemente als Inhalte → abgelehnt; Theme-/Formwechsel (easter/egg, fortune/cookie); Assistent mit Sprachauswahl (30 Sprachen), Texten/Links/Teilnahmebedingungen je Sprache, ungültige Links je Sprache abgelehnt; Links je Sprache auf der öffentlichen Seite; unbekanntes Theme abgelehnt; Übernahme alter Konfigurationen (v1/v2) |
| Dashboard | Anmeldung, Mandantentrennung, Kennzahlen, Ereignisse mit Millisekunden, CSV mit Prüfziffer, Produktivstatistik ohne Testlose, CSRF, Protokoll, Passwort ändern |
| Sicherheit | XSS; CSP; keine Cookies; keine externen Ressourcen; Origin/Header-Prüfung; 9 gefährliche Bildvarianten; CSV-Formelinjektion; Config-Injektion; Brute-Force Admin |
| Browser (Chrome headless) | Design v3: Advent-, Oster- und Glückskeks-Theme (Eiform, Keksform inkl. Öffnen), Sprachblöcke im Assistenten, 12 Elemente, Sprachmenü, Deutsch/Englisch, Mobil; Türchen → Antwort → Countdown → Los → **PDF-Download (mit qpdf als gültig geprüft, Umlaute korrekt)** → „Fertig“ erst nach Speichern aktiv → erneutes Öffnen am selben Tag gesperrt (Gerätemerker) → Schließen ohne Speichern zeigt Warnung mit allen Losdaten → Gewinner im Backend markiert → Gewinnerliste auf der Hauptseite; Mobilansicht; **keine JavaScript- oder CSP-Fehler** |

## Richtwerte zur Leistung (lokal, NICHT Hetzner)

- Kernlogik ohne HTTP: 300 × (öffnen + beantworten + Los ziehen) in 0,66 s → **ca. 2 ms je Durchlauf**; Losliste mit 322 Losen in 4 ms geladen.
- Öffentliche API über den eingebauten PHP-Server, 20 parallel: `start` Median 15 ms (p95 39 ms), `state` Median 8 ms (p95 23 ms).
- Vorschau-API (mit Basic-Auth) ist deutlich langsamer, weil bei **jeder** Anfrage das Passwort geprüft wird (bcrypt Kosten 11 ≈ 50–150 ms CPU). Die öffentliche API ist davon nicht betroffen.

- **Großmenge (Szenario 6.000 Teilnehmende/Tag × 24 Tage = 144.000 Lose), lokal gemessen über den PHP-Webserver:**
  - Öffentlicher Ablauf, 20 parallel, 600 Teilnahmen (2.400 Anfragen): Median 1–3 ms, p95 6–14 ms, max. 37 ms je Anfrage, 0 Fehler. Die Ziehung liest nie die gesamte Losmenge und wird mit wachsender Losanzahl nicht langsamer.
  - Dashboard → Lose (neuester Tag, Gewinner, exakte Losnummer, Zufallsvorschlag über alle Tage): 0,3–0,5 s; 10 Gewinner markieren: 0,4 s; CSV-Export aller 144.000 Lose: 4,8 s (Tag für Tag gestreamt, konstanter Speicher).
  - Statistik: 30.000 Ereignisse eines Tages in 0,03 s aggregiert (Tageswerte werden zwischengespeichert).
  - Vor 3.1.2 las die Losliste alle Dateien (2–10 s, ~200 MB Speicher) und jede Gewinnmarkierung baute die Gewinnerliste komplett neu auf – behoben.

Diese Werte sind **keine Zusage** für Hetzner. Die tatsächliche Grenze hängt von PHP-Prozesslimits, CPU-Anteil und Dateisystem des Tarifs ab und muss per Lasttest auf dem Zielsystem ermittelt werden.

## Noch durchzuführen (manuell, auf dem Zielsystem)

| # | Test | Erwartung |
|---|---|---|
| M1 | Installation auf Hetzner Webhosting per FTP + `setup.php` | Systemprüfung ohne ❌, Installation erfolgreich |
| M2 | HTTPS-Umleitung `http://` → `https://` | 301 auf https |
| M3 | Dashboard-Anmeldung auf Hetzner (Weitergabe des `Authorization`-Headers über `.htaccess`) | Anmeldung funktioniert |
| M4 | Logo-Import von den vorbelegten URLs | Logos lokal gespeichert (sonst Upload) |
| M5 | Direktaufrufe `…/cyberadvent_app/…`, `…/<institution>/intern-falsch/` | 403/404, kein Dashboard |
| M6 | Vorschau auf iOS Safari, Android Chrome, Windows Edge/Firefox: Countdown, PDF-Download (iOS öffnet PDF-Vorschau → „Teilen/Sichern“), Drucken, Schließen-Warnung | funktioniert |
| M7 | Lasttest gegen die Vorschau (unten) | Fehlerquote 0 %, akzeptable p95 |
| M8 | Sicherung herunterladen und auf Testinstallation wiederherstellen | Codes weiterhin prüfbar |
| M9 | Bildschirmleser (NVDA/VoiceOver) und reine Tastaturbedienung | Türchen, Dialog und Archiv bedienbar |
| M10 | Am 1. Dezember: echtes Türchen 1 spielen, Los im Dashboard und unter „Abholung prüfen“ kontrollieren | gültig |
| M11 | IP-Tageslimit im echten Büronetz (alle Beschäftigten hinter einer IP?) | Limit passend eingestellt |

## Lasttest-Anleitung

Der Lasttest läuft **auf deinem Rechner** (PHP 8.1+ mit cURL), nicht auf dem Server, und nutzt den **geschützten Vorschaumodus** – Produktivdaten werden nicht berührt.

1. In `config.php` der Institution Vorschau aktivieren (`'enabled' => true`, `'unlock_all_days' => true`).
2. Hoster ggf. vorab informieren und außerhalb der Hauptzeiten testen.
3. Ausführen (Beispiel: 30 parallel, 200 Teilnahmen à 6 Anfragen):
   ```
   php tests/loadtest.php https://example.de/landratsamt_traunstein/intern-xxxx/ admin 'Passwort' 30 200
   ```
4. Ausgabe: Anfragen/s, Fehlerquote, Median/p95/Max je Aktion. Vorher im Dashboard das IP-Tageslimit auf 0 setzen (sonst 429 nach wenigen Losen) und danach zurückstellen.
5. Ergebnis bewerten: Da die Vorschau-API zusätzlich bcrypt pro Anfrage prüft, ist das ein **konservativer** Wert – die öffentliche API ist schneller.
6. Danach Dashboard → Wartung → „Alle Testdaten löschen“ und Vorschau deaktivieren.

Für eine reine Kapazitätsschätzung der öffentlichen Seite kann zusätzlich ein Werkzeug wie `ab` (ApacheBench) die Startseite abfragen, z. B. `ab -n 500 -c 25 https://example.de/landratsamt_traunstein/`.

## Tests lokal ausführen

```
php tests/run_tests.php
```
Benötigt PHP 8.1+ CLI mit `curl`, `dom`, optional `pcntl` und `gd`. Erstellt eine Wegwerf-Installation im Temp-Ordner; nichts wird im Projekt verändert.
