# CyberAdvent 2026 – Knack den Code, nicht deine Sicherheit!

Mandantenfähiger Cybersecurity-Adventskalender für Behörden und Unternehmen – **Version 3.2**: klassisches oder modernes Design wählbar, eigene Seiten für „So funktioniert's & Teilnahmebedingungen“ und „Ausgewählte Lose“; mehrsprachig (Sprachdateien, Browsersprache, Fallback Englisch; Sprachen samt Texten, Datenschutz/Impressum und Teilnahmebedingungen je Sprache schon im Einrichtungsassistenten), frei wählbare Anzahl und Ablaufplan (Advent, Ostern, Glückskekse …), austauschbare Themes und Kästchenformen, Losziehung mit PDF, Gewinnkatalog mit Übersetzungen.
**PHP 8.1+ (empfohlen 8.3), keine Datenbank, keine Cookies, kein Tracking, kein Composer, keine Kommandozeile.**
Läuft auf gewöhnlichem Hetzner Shared Hosting; Installation per FTP + Browser.

## Schnellstart

1. ZIP entpacken. Es enthält zwei Ordner: `cyberadvent_app/` und `public_html/`.
2. Per FTP/SFTP hochladen:
   - `cyberadvent_app/` **neben** dein Webverzeichnis (z. B. neben `public_html`), also **außerhalb** des Webroots.
   - den **Inhalt** von `public_html/` in dein Webverzeichnis (bzw. einen Unterordner davon).
3. Im Browser `https://deine-domain.de/setup.php` aufrufen → Systemprüfung → Setup-Schlüssel wird erzeugt.
4. Setup-Schlüssel per FTP aus `cyberadvent_app/data/_platform/SETUP-KEY.txt` holen und eingeben.
5. Assistent durchlaufen (8 Schritte) → Kalender-URL und geheime Dashboard-URL werden angezeigt.

Ausführlich: [docs/INSTALLATION_HETZNER.md](docs/INSTALLATION_HETZNER.md)

## Dokumentation

| Dokument | Inhalt |
|---|---|
| [docs/ARCHITEKTUR.md](docs/ARCHITEKTUR.md) | Aufbau, Dateien, Speicherformat, Abläufe, Entscheidungen und Abweichungen |
| [docs/INSTALLATION_HETZNER.md](docs/INSTALLATION_HETZNER.md) | Installation, weitere Institutionen, Updates, Sicherung & Wiederherstellung, Fehlersuche |
| [docs/ADMIN_HANDBUCH.md](docs/ADMIN_HANDBUCH.md) | Bedienung für fachliche Administratoren: Dashboard, Codeprüfung, Gewinnspiel, Vorschau |
| [docs/SICHERHEIT.md](docs/SICHERHEIT.md) | Sicherheitscheckliste, Schutzmaßnahmen, bekannte Grenzen |
| [docs/SPRACHEN_UND_THEMES.md](docs/SPRACHEN_UND_THEMES.md) | Neue Sprache hinzufügen, Texte je Sprache, Gewinnkatalog, Anzahl/Ablaufplan, Formen, eigenes Theme |
| [docs/DATENSCHUTZ_BAUSTEINE.md](docs/DATENSCHUTZ_BAUSTEINE.md) | Was tatsächlich gespeichert wird – Textbausteine für die Datenschutzerklärung |
| [CHANGELOG.md](CHANGELOG.md) | Änderungen seit Version 2.0.0 |
| [docs/TESTS.md](docs/TESTS.md) | Automatisierte Tests (Ergebnisse), offene manuelle Tests, Lasttest-Anleitung |

## Paketinhalt

```
cyberadvent_app/            ← AUSSERHALB des Webroots
├── core.php                Programmkern: Speicher, Krypto, Mandanten, Ereignisse, Statistik, Router
├── public.php              Kalenderseite + JSON-API (auch für die Vorschau)
├── admin.php               Dashboard, Codeprüfung, Einstellungen, Wartung, Vorschau-Werkzeuge
├── setup.php               Einrichtungsassistent (Logik)
├── lang/en.json, de.json   ALLE Frontend-Texte + Fragen/Antworten je Sprache (nie komplett an den Browser)
├── lang/languages.json     Register der 30 vorgesehenen Sprachen (Name, Flagge, Aliase)
└── data/                   wird zur Laufzeit befüllt (je Institution getrennt)
public_html/                ← Inhalt INS Webverzeichnis
├── setup.php               winzige Einstiegsdatei des Assistenten
├── .htaccess               Sicherheitsregeln, HTTPS, Basic-Auth-Weitergabe
└── ca-assets/              CSS, JavaScript, Platzhalter-Logos (lokal, keine CDNs)
    └── themes/             advent, easter, fortune (.css/.js) – Ornamente & Öffnungsanimation
tests/                      automatisierte Tests + Lasttest (nur lokal ausführen, nicht hochladen)
docs/                       Dokumentation
```

Pro Institution erzeugt der Assistent zwei winzige Einstiegsdateien (`<verzeichnis>/index.php` und `<verzeichnis>/intern-<zufall>/index.php`), die nur den zentralen Kern einbinden. **Ein Update von `cyberadvent_app/` versorgt alle Institutionen gleichzeitig.**

## Teststatus

Automatisiert ausgeführt (lokal, PHP 8.3.6, eingebauter PHP-Webserver + Headless-Chrome): **182 HTTP-Tests und 85 Kommandozeilen-Tests bestanden, 0 fehlgeschlagen**; Browser-Durchlauf (klassisches Design, Advent-, Oster- und Glückskeks-Theme, Desktop/Mobil, Deutsch/Englisch) inkl. PDF-Validierung. Auf echtem Hetzner-Hosting ist Version 3 **noch nicht** getestet – siehe [docs/TESTS.md](docs/TESTS.md).

> Die mitgelieferten Teilnahmebedingungen und Datenschutz-Bausteine sind ein Entwurf und müssen vor einem echten Gewinnspiel rechtlich geprüft werden.
