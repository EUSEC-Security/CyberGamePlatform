# Sicherheit

## Checkliste vor dem Livegang

- [ ] `cyberadvent_app/` liegt **außerhalb** des Webroots (Systemprüfung im Assistenten ohne ❌/⚠️).
- [ ] HTTPS aktiv, `http://` leitet auf `https://` um; `security.require_https` ist `true`.
- [ ] `platform.json` enthält `"allow_insecure_http": false` (nur für lokale Tests auf `true`).
- [ ] `.htaccess` liegt im Webroot (versteckte Datei).
- [ ] `tests/` und `docs/` wurden **nicht** hochgeladen.
- [ ] Admin-Passwort ist eine lange, einzigartige Passphrase; Dashboard-URL nur im Passwortmanager.
- [ ] Teilnahmebedingungen auf die Losmechanik angepasst (v2-Vorlage in `content/rules_default.txt`).
- [ ] Ausgabestelle und E-Mail unter *Einstellungen → Gewinnspiel & Losziehung* eingetragen; IP-Tageslimit an das Büronetz angepasst.
- [ ] Vorschaumodus ist **aus** (`'preview' => ['enabled' => false, …]`), Testdaten gelöscht.
- [ ] `https://…/<institution>/intern-xyz/` (erfundener Pfad) zeigt **kein** Dashboard.
- [ ] Direktaufruf von `https://…/cyberadvent_app/core.php` und `…/data/` liefert 403/404 (falls im Webroot).
- [ ] Teilnahmebedingungen und Datenschutzerklärung rechtlich geprüft; Referrer-Erfassung in der Datenschutzerklärung erwähnt oder deaktiviert.
- [ ] Datensicherung inkl. `secret.php` eingerichtet und Wiederherstellung einmal geprobt.
- [ ] `SETUP-KEY.txt` sicher aufbewahrt; nicht benötigte Einladungen abgelaufen.
- [ ] Browser-Entwicklertools auf der Kalenderseite: keine Anfragen an fremde Domains, keine Cookies.

## Bedrohungen und Gegenmaßnahmen

| Bedrohung | Maßnahme |
|---|---|
| Cross-Site-Scripting / HTML-Injection | Konsequentes `htmlspecialchars` bei jeder Ausgabe; Frontend baut DOM nur mit `textContent` (kein `innerHTML` mit Daten); strikte **CSP** ohne `unsafe-inline` (Theme-Farben per Nonce); Richtext-Formatierung escaped zuerst |
| PHP-Injection über Konfiguration | `config.php` wird nur mit `var_export` erzeugt und vor dem Speichern per Roundtrip geprüft |
| Directory Traversal | Mandanten-Namen nur `[a-z0-9_-]`, reservierte Namen gesperrt; Dateinamen sind HMAC-Hex; Bild-Namen per Whitelist; `ca_rmtree` nur innerhalb von `data/` |
| Manipulierte API-Anfragen | Strenge Typprüfung (`day` Integer 1–24, `choice` Integer); Datum, Antwort und Losziehung ausschließlich serverseitig |
| Vorzeitige Losziehung | Ziehung nur mit HMAC-signiertem Ticket aus einer richtigen Antwort; Countdown serverseitig erzwungen; Ticket max. 15 min, nur für den Tag der Antwort |
| Mehrfachziehung / Race Conditions | Einmal-Marker je Ticket per `fopen 'x'` (atomar); Losdateien exklusiv angelegt; getestet mit 16 Prozessen / 10 parallelen HTTP-Anfragen |
| Massenziehung durch Skripte | Countdown je Los, IP-Tageslimit (konfigurierbar), Rate-Limit für Antworten |
| Unberechtigte Abholung | Öffentlich nur Losnummer; Abholung erfordert zusätzlich Prüfziffer (6 Ziffern, geheim) **und** sekundengenaue Ziehungszeit; Prüfung persönlich bei der Ausgabestelle; „abgeholt“-Status verhindert Doppelausgabe |
| Brute Force Admin | bcrypt, 10 Fehlversuche/15 min je IP, Verzögerung bei Fehlern, gleichmäßige Laufzeit |
| Unberechtigter Admin-Zugriff | Zufallspfad **plus** Basic-Auth über HTTPS; Pfad allein reicht nicht |
| CSRF | Teilnehmer-API: kein Cookie + eigener Header (`X-CyberAdvent`) erzwingt Preflight + Origin-/Sec-Fetch-Prüfung. Dashboard (Basic-Auth wird automatisch gesendet!): HMAC-CSRF-Token in jedem Formular + Origin-Prüfung |
| Mandantenübergreifender Zugriff | Getrennte Ordner, getrennte Geheimnisse (HMAC-Schlüssel, Code-Schlüssel, Passwort); Schlüssel/Codes einer Institution sind bei einer anderen schlicht unbekannt |
| Missbrauch des Assistenten | Setup-Schlüssel nur per FTP erreichbar (Nachweis des Hosting-Zugangs); Einladungen einmalig und befristet, nur gehasht gespeichert; Tickets HMAC-signiert, 60 min gültig; Fehlversuche begrenzt |
| Unsichere Uploads | Größe ≤ 1 MB, Magic-Bytes + `getimagesize`, SVG-Prüfung (keine Skripte, Event-Handler, externen Verweise, Entities, foreignObject); Speicherung außerhalb des Webroots; Auslieferung mit `Content-Security-Policy: sandbox` und `nosniff` |
| SSRF beim Logo-Import | Nur `https`, Port 443, keine Zugangsdaten in URL, DNS-Auflösung gegen private/reservierte Netze geprüft und per `CURLOPT_RESOLVE` festgenagelt (kein DNS-Rebinding), keine Weiterleitungen, Größen- und Zeitlimit |
| Manipulation des Vorschaumodus | Aktivierung nur in PHP-Konfiguration; nur unter Dashboard-Pfad mit Basic-Auth; Vorschau-Werkzeuge zusätzlich CSRF-geschützt; getrennter Speicher und Code-Schlüssel; öffentliche URL-Parameter wirkungslos |
| Offenlegung privater Konfiguration | Daten außerhalb des Webroots; zusätzlich `.htaccess` `Require all denied`; Einstiegsguard in jeder PHP-Datei; `display_errors` aus, keine Fehlerdetails an Besucher |
| Bearbeiten der Sprachdateien (JSON) im Dashboard | Nur angemeldete Administration der eigenen Institution, CSRF-Token + Origin-Prüfung; Speicherung ausschließlich als JSON-Überschreibung unter `data/tenants/<x>/lang/` (außerhalb des Webroots, wird nie als PHP geladen oder ausgeführt); mitgelieferte Programmdateien sind nicht beschreibbar; strenge Strukturprüfung (Whitelist der Abschnitte und Felder, Typen, Längen, max. 1 MB, JSON-Tiefe 8, gültige UTF-8-Texte, Steuerzeichen entfernt); alle Texte werden als Text ausgegeben (`htmlspecialchars` bzw. `textContent`) – eingefügtes HTML/JavaScript erscheint nur als Zeichen; Vorversion im Verlauf, Wiederherstellen nur aus dem Verlauf (Dateiname geprüft), jede Änderung im Protokoll |
| CSV-Formelinjektion | Zellen, die mit `= + - @ Tab CR |` beginnen, werden mit `'` entschärft |
| Clickjacking | `X-Frame-Options: DENY`, `frame-ancestors 'none'` |

Weitere Header: `Strict-Transport-Security`, `Referrer-Policy: same-origin`, `Cross-Origin-Opener-Policy`, `Cross-Origin-Resource-Policy`, `Permissions-Policy`, `Cache-Control: no-store` für dynamische Seiten.

## Bekannte Grenzen (bitte transparent kommunizieren)

- **Ein Los pro Person und Tag ist nicht technisch erzwingbar.** Gerätemerker (anderer Browser/privates Fenster umgeht ihn) und IP-Tageslimit (Büro-NAT, Mobilfunk) sind nur Erschwernisse. Wer viel Aufwand treibt, kann mehrere Lose ziehen. Abhilfe ist organisatorisch (Teilnahmebedingungen, Ausschluss bei erkennbarem Missbrauch) – oder eine Rückkehr zu einer Kennung.
- Die Selbsterklärung „gehört zur Institution“ ist nicht technisch überprüfbar; die Ausgabestelle prüft bei Abholung.
- **Basic-Auth:** Kein Abmelde-Knopf (Browser schließen); Browser können Zugangsdaten speichern. Auf geteilten Geräten nicht speichern lassen.
- **Verlorene Lose** können nicht ersetzt werden (bewusst: kein Endpunkt liefert Lose erneut aus).
- **Referrer** ist freiwillig vom Browser übermittelt und fälschbar – nie als Nachweis von Identität oder Ort verwenden.
- **Rate-Limiting nach IP:** Viele Beschäftigte hinter einem gemeinsamen Internetzugang teilen sich die Zähler. Grenzwerte sind daher großzügig (z. B. 300 neue Teilnahmen pro Stunde und IP).
- **Shared Hosting:** Andere Kunden desselben Servers sind durch die Rechtetrennung des Hosters getrennt; CyberAdvent setzt Dateirechte 600/700, wenn PHP als Dateieigentümer läuft.
- **Zeitsimulation für Tests** (`$GLOBALS['CA_TEST_NOW']`) wirkt ausschließlich auf der Kommandozeile (`PHP_SAPI === 'cli'`), nie über das Web.
