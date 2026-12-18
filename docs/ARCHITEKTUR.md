# Architektur

Leitprinzip: **So einfach wie möglich, so sicher wie nötig.** Reines PHP mit Standardfunktionen, Dateispeicher statt Datenbank, Vanilla-JS ohne Abhängigkeiten.

## Überblick

```
Browser ──HTTPS──► public_html/<institution>/index.php   (3 Zeilen: CA_ENTRY='public', CA_TENANT=…)
                        │ require
                        ▼
                  cyberadvent_app/core.php ──► public.php  (Seite + JSON-API)
                        │                 └──► admin.php   (Dashboard, Vorschau)  ◄── …/intern-<zufall>/index.php
                        │                 └──► setup.php   (Assistent)            ◄── public_html/setup.php
                        ▼
                  cyberadvent_app/data/tenants/<institution>/   (privat, außerhalb Webroot)
```

## Dateien und warum es genau diese sind

| Datei | Zweck | Begründung |
|---|---|---|
| `core.php` | Gemeinsame Funktionen + Router | Ein Ort für alle sicherheitskritischen Bausteine (Dateisperren, Krypto, Datumslogik) |
| `public.php` | Kalender + API | Wird auch von der Vorschau genutzt → identische Logik in Test und Produktion |
| `admin.php` | Dashboard | Wird nur nach Anmeldung geladen |
| `setup.php` | Assistent | Wird nur bei der Einrichtung geladen |
| `lang/<code>.json` | Alle Frontend-Texte + Fragen/Antworten je Sprache | Neue Sprache = neue Datei; liegt außerhalb des Webroots, weil sie die richtigen Antworten enthält; der Browser erhält nur Oberflächentexte und den jeweils geöffneten Inhalt ohne Lösung |
| `ca-assets/themes/<name>.css/.js` | Ornamente, Öffnungsanimation, Partikel | Austauschbar ohne Änderung am Kern (Advent, Ostern …) |
| `data/tenants/<x>/config.php` | **Zentrale Konfiguration je Institution** | Die eine Datei, die per FTP bearbeitet wird (inkl. Vorschaumodus) |
| `data/tenants/<x>/secret.php` | Geheimnisse + Passwort-Hash | Getrennt von config.php, damit beim Bearbeiten der Konfiguration keine Geheimnisse beschädigt/geteilt werden |

## Speicherlayout je Institution

```
data/tenants/<institution>/
├── config.php            zentrale Konfiguration (kommentiert, var_export → keine Code-Injektion)
├── secret.php            key_pepper (u. a. Ticket-Signatur), code_key, test_code_key, csrf_key, rl_key, admin_hash (bcrypt)
├── lang/<code>.json      optional: eigene Inhalte/Übersetzungen nur für diese Institution
├── rules/v1.json, v2.json  versionierte Teilnahmebedingungen (alle Sprachen je Version; Altdaten vN.txt = Basissprache)
├── images/               logo_left.*, logo_right.*, prize.*  (geprüft, mit Sandbox-CSP ausgeliefert)
├── admin_log.jsonl       Protokoll administrativer Änderungen und Prüfungen
├── rl/                   kurzlebige Rate-Limit-Zähler (gehashte IP)
├── prod/                 ── Produktivdaten ──
│   ├── lose/05/L0548271936.json   je Los EINE Datei (maßgebliche Quelle), exklusiv angelegt
│   ├── lose/05/….json.lock        Sperrdatei bei Statusänderung (gewonnen/abgeholt)
│   ├── winners.json               öffentliche Gewinnerliste (nur Losnummer + Gewinn), aus Losdateien erzeugt
│   ├── tickets/<hash>             Einmal-Marker verbrauchter Ziehungstickets (2 Tage)
│   ├── events/2026-12-05.jsonl    anonymes Ereignisprotokoll, je Kalendertag eine Datei
│   └── stats/cache.json           Statistik-Cache (aus Ereignissen neu aufbaubar)
└── test/                 ── identische Struktur, NUR für den Vorschaumodus ── (+ preview_state.json)
```

- Keine große JSON-Datei, keine globale Sperre. Atomares Schreiben (Temp-Datei + `fsync` + `rename`), neue Lose per `fopen('x')`.
- Losdateinamen bestehen nur aus Ziffern und `L`/`T` → kein Path-Traversal.

## Teilnahme ohne Konto, ohne Kennung, ohne Cookies

Es gibt keine Teilnehmer-ID und keinen Wiederherstellungsschlüssel. Jedes Los steht für sich.

## Losziehung – atomar, einmalig, serverseitig

1. **Antwort** (`answer`): Server prüft Tag (nur Serverzeit, Europe/Berlin) und Antwort. Bei richtiger Antwort liefert er ein **Ziehungsticket**: `Tag | Ausstellungszeit | 96-Bit-Zufall | Regelversion`, signiert per HMAC-SHA256 mit einem mandanten- und speicherspezifischen Schlüssel (Produktiv ≠ Test ≠ andere Institution).
2. **Countdown** im Browser (Standard 10 s).
3. **Ziehung** (`draw`): Server prüft Signatur, **Mindestalter = Countdown** (frühere Anfragen → abgelehnt), Höchstalter 15 min, IP-Tageslimit, und legt den Einmal-Marker des Tickets **exklusiv** an (`fopen 'x'`) → jedes Ticket ergibt höchstens ein Los, auch bei parallelen Anfragen. Dann wird die Losdatei exklusiv angelegt (Kollision → neue Nummer).
4. Antwort mit Losnummer, Ziehungszeit (Sekunden) und Prüfziffer (6 Ziffern, CSPRNG). **Es gibt keinen Endpunkt, der ein Los erneut ausliefert.**
5. PDF und Druckansicht entstehen im Browser – ohne Bibliothek, ohne Serverkontakt.

Ein Ticket, das kurz vor Mitternacht ausgestellt wurde, bleibt 15 Minuten einlösbar (Kulanz), gilt aber nur für den Tag, an dem die Frage beantwortet wurde.

Getestet: 16 parallele Prozesse bzw. 10 parallele HTTP-Anfragen mit demselben Ticket → genau ein Los; 16 Tickets parallel → 16 verschiedene Lose.

## Gewinner

Die Administration markiert Lose als Gewinner (mit Gewinntext) bzw. als abgeholt. Jede Änderung erzeugt `winners.json` neu; die Hauptseite liest nur diese Datei. Prüfziffer und Ziehungszeit werden nie veröffentlicht – sie sind zusammen mit der Losnummer der Abholnachweis.

## Datumslogik (Ablaufplan)

`game.mode = 'daily'`: Element n ist nur am Tag `start + n − 1` spielbar. `'all'`: alle Elemente von `start` bis `end`. Ausschließlich Serverzeit.


| Status | Bedeutung |
|---|---|
| `locked` | Zukunft – gesperrt, keine Inhalte an den Browser |
| `today` | Heute – Quiz und Losziehung möglich |
| `past` | Vergangen – zum Nachlesen inkl. Lösung, **kein** Los |

Die Gerätezeit spielt keine Rolle. Der Browser rechnet nur die Anzeige „noch X Tage“ aus dem **vom Server gelieferten** Datum.

## Vorschaumodus

- Aktivierung ausschließlich in `config.php` (`'preview' => ['enabled' => true, …]`).
- Erreichbar **nur** unter dem Dashboard-Pfad und **nur** nach Basic-Auth. Der öffentliche Kalender lädt die Institution immer mit `test = false` – es gibt keinen Parameter, der das ändert.
- Eigener Speicher `test/`, eigene Ticket-Signatur, Lose mit Präfix `TEST-`. Produktive Prüfungen lehnen Testlose ab; Testtickets sind im öffentlichen Kalender ungültig.
- `unlock_all_days` und `simulated_date` sind getrennte Funktionen; beide können in der Vorschau-Leiste temporär überschrieben werden (gespeichert in `test/preview_state.json`).

## Statistik

Aggregiert je Ereignisdatei, zwischengespeichert mit Signatur (Größe + Änderungszeit). Nur geänderte Tagesdateien werden neu gelesen; „Statistik neu aufbauen“ verwirft den Cache vollständig. Alle Zahlen stammen aus echten, serverseitig erfassten Ereignissen.

## Bewusste Entscheidungen und Abweichungen

| Thema | Umsetzung | Grund |
|---|---|---|
| **Ein Los pro Person und Tag** | Nur als Spielregel + Erschwernisse (Gerätemerker im Browser, IP-Tageslimit, serverseitiger Countdown, Einmal-Tickets) | Ohne Kennung technisch nicht erzwingbar; bewusster Zielkonflikt zwischen Anonymität und Fairness |
| Gerätemerker | `localStorage` mit Tagesnummern, abschaltbar | Einzige cookie-freie Möglichkeit, eine erneute Ziehung im selben Browser zu verhindern |
| PDF | Im Browser erzeugt (eigener Mini-PDF-Generator, Helvetica/WinAnsi) | Kein Serverendpunkt, der das Los erneut liefern könnte; keine Bibliothek |
| Gewinnerauswahl | Manuell oder per Zufallsvorschlag (CSPRNG), immer durch Bestätigung der Administration | Software teilt keine Gewinne eigenständig zu |
| Mehrsprachigkeit | Sprachdateien je Sprache, Fallback je Schlüssel und je Element auf die Standardsprache (en); Sprachwahl per Browser oder Link, ohne Cookie | Neue Sprachen ohne Codeänderung; unvollständige Übersetzungen funktionieren |
| Richtige Antwort je Sprache | Jede Sprachdatei hat eigenen `correct`-Index; Dashboard prüft Abweichungen gegenüber der Standardsprache | Übersetzer dürfen Antworten umsortieren; Fehler werden sichtbar |
| PDF | Standardschriften (Latin-1); bei anderen Schriftzeichen automatisch Texte der Standardsprache, Druckfunktion für alle Sprachen | Keine Schriftdateien/Bibliotheken nötig |
| Ansprache Deutsch | Durchgängig „Sie“ | Einheitlicher, professioneller Ton |
| Gewinner-Formulierung | „Ausgewählte Lose“ + Bitte um Kontakt zur Verifizierung | Keine Gewinnzusage auf der Startseite |
| Anzahl & Ablauf | 1–99 Elemente, Modus täglich oder alle gleichzeitig, frei wählbarer Zeitraum | Wiederverwendbar für Ostern, Glückskekse u. a. |
| PHP-Version | Läuft ab 8.1, empfohlen 8.3 | Keine 8.3-spezifischen Funktionen nötig |
| Admin-Anmeldung | HTTP-Basic-Auth über HTTPS, bcrypt | Ohne Cookies; bcrypt statt Argon2id wegen Prüfung bei jeder Anfrage |
| Schutz des Assistenten | Setup-Schlüssel nur per FTP + einmalige Einladungscodes | Nachweis des Hosting-Zugangs ohne Shell |
| Schriften | Systemschriften | Keine Google Fonts |
| Standardlogos | Einmaliger, SSRF-geschützter Import bei der Installation | Keine externen Anfragen beim Kalenderaufruf |
| Statistik | Anonyme Ereigniszählung („Türchen-Aufrufe“ statt „eindeutige Teilnahmen“) | Ohne Kennung gibt es keine eindeutigen Teilnehmer |
