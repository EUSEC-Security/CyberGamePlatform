# Installation auf Hetzner Webhosting (ohne SSH, ohne Datenbank)

## 1. Vorbereitung in der Hetzner-Verwaltung (konsoleH)

1. **PHP-Version** für die Domain auf **8.3** (mindestens 8.1) stellen.
2. **SSL/TLS-Zertifikat** (z. B. Let's Encrypt) für die Domain aktivieren. Ohne HTTPS verweigert der Assistent die Installation.
3. FTP-/SFTP-Zugangsdaten bereithalten. Bei Hetzner Webhosting liegt das Webverzeichnis üblicherweise im Ordner `public_html` innerhalb deines FTP-Stammverzeichnisses.
4. Optional: Prüfe die Einstellungen zu **Zugriffsprotokollen (Access-Logs)** des Hosters. Diese Protokolle sind unabhängig von CyberAdvent und werden von dessen Einstellungen nicht beeinflusst (siehe DATENSCHUTZ_BAUSTEINE.md).

> Menübezeichnungen können sich bei Hetzner ändern – maßgeblich ist die jeweils aktuelle Hetzner-Dokumentation.

## 2. Hochladen

Zielstruktur auf dem Webspace:

```
/                                   ← FTP-Stammverzeichnis (nicht öffentlich)
├── cyberadvent_app/                ← HIER hochladen (außerhalb des Webroots!)
│   ├── core.php, public.php, admin.php, setup.php
│   ├── content/
│   └── data/                       ← muss für PHP beschreibbar sein
└── public_html/                    ← Webroot
    ├── setup.php                   ← aus dem Paketordner public_html/
    ├── .htaccess                   ← aus dem Paketordner public_html/ (versteckte Datei – im FTP-Programm einblenden!)
    └── ca-assets/
```

- Den **Ordner** `cyberadvent_app` direkt neben `public_html` hochladen.
- Den **Inhalt** des Paketordners `public_html/` in deinen `public_html`-Ordner hochladen. Soll der Kalender in einem Unterordner laufen (z. B. `public_html/advent/`), dorthin hochladen – `setup.php` sucht `cyberadvent_app` automatisch bis zu drei Ebenen höher.
- Den Ordner `tests/` und `docs/` **nicht** hochladen.
- Übertragungsmodus „automatisch“ bzw. „binär“; keine Dateien umbenennen.

**Berechtigungen:** Hetzner Webhosting führt PHP üblicherweise unter deinem eigenen Benutzer aus. Dann reicht die Standardeinstellung (Ordner 755, Dateien 644); CyberAdvent legt seine Daten selbst mit 700/600 an. Der Assistent zeigt an, welcher Fall vorliegt.

### Wenn der Tarif keinen Ordner außerhalb des Webroots erlaubt
Lade `cyberadvent_app/` in den Webroot. Der Assistent prüft dann per HTTP-Anfrage, ob eine Testdatei im Datenordner von außen abrufbar ist. Nur wenn der Zugriff nachweislich blockiert wird (mitgelieferte `.htaccess`-Dateien `Require all denied`), wird die Installation fortgesetzt – sonst bricht sie mit ❌ ab. Empfehlung bleibt: außerhalb ablegen.

## 3. Einrichtungsassistent

1. `https://deine-domain.de/setup.php` aufrufen. Die **Systemprüfung** muss ohne ❌ sein.
2. Beim ersten Aufruf wird ein **Setup-Schlüssel** erzeugt – er wird bewusst **nicht im Browser angezeigt**. Per FTP herunterladen: `cyberadvent_app/data/_platform/SETUP-KEY.txt`.
3. Seite neu laden, Setup-Schlüssel eingeben → **Betreiberübersicht**.
4. „Einrichtungsassistent starten“ und die 8 Schritte ausfüllen:
   1. Institution, Kurzname, Jahr, Verzeichnisname (wird vorgeschlagen, streng geprüft)
   2. Branding: Titel, Untertitel, Logos (Upload **oder** einmaliger Import von URL), Farben, Texte
   3. Ansprechpartner
   4. Gewinnspiel ja/nein mit allen Angaben
   5. Teilnahmebedingungen (Vorschlag, frei editierbar)
   6. Datenschutz-/Impressum-Links, Referrer-Erfassung
   7. Administrator (Benutzername + Passwort 12–72 Zeichen)
   8. Abschließen → Installationstest
5. Ergebnis: **öffentliche Kalender-URL** und **geheime Dashboard-URL**. Dashboard-URL sofort im Passwortmanager speichern.

Die Platzhalter-Standardlogos: Im Assistenten sind die URLs des EUSEC- und des Landratsamt-Traunstein-Logos vorbelegt. Sie werden **einmalig** serverseitig geladen (nur HTTPS, keine internen Netze, keine Weiterleitungen, max. 1 MB, Inhaltsprüfung) und lokal gespeichert. Klappt das nicht (z. B. ausgehende Verbindungen gesperrt), erscheint ein Platzhalter – Logo dann im Dashboard unter *Einstellungen* hochladen. Für andere Institutionen bitte das eigene Logo verwenden.

## 4. Weitere Institutionen

**Auf demselben Server:** Betreiberübersicht → erneut „Einrichtungsassistent starten“. Jede Institution bekommt eigenen Ordner, eigene Geheimnisse, eigene Daten und eigenes Dashboard.

**Durch die Institution selbst:** Betreiberübersicht → „Einladungscode erzeugen“ (einmalig, befristet). Code + Adresse von `setup.php` sicher übermitteln (z. B. telefonisch). Mit dem Einladungscode kann genau **eine** Institution angelegt werden; die Betreiberübersicht bleibt verborgen.

**Unabhängige Installation auf eigenem Hosting:** Die Institution erhält das ZIP-Paket und führt diese Anleitung auf ihrem eigenen Webspace aus.

## 5. Vorschaumodus aktivieren (vor dem 1. Dezember testen)

Per FTP `cyberadvent_app/data/tenants/<verzeichnis>/config.php` herunterladen, bearbeiten, hochladen:

```php
'preview' => [
    'enabled' => true,              // Vorschau im Dashboard verfügbar
    'unlock_all_days' => true,      // alle 24 Türchen gleichzeitig spielbar
    'simulated_date' => null,       // oder z. B. '2026-12-15'
    'separate_test_storage' => true // muss true bleiben
],
```

Dann Dashboard → **👀 Vorschau**. Nach ca. 2 Sekunden ist die Änderung aktiv (PHP-Cache). Zum Abschalten `'enabled' => false`. Der öffentliche Kalender ist in **beiden** Fällen unverändert.

## 6. Updates (ein Update für alle Institutionen)

1. Sicherung erstellen (siehe 7).
2. Neue Version von `cyberadvent_app/core.php`, `public.php`, `admin.php`, `setup.php` und `lang/` sowie `public_html/…/ca-assets/` hochladen und überschreiben.
3. **Niemals** `cyberadvent_app/data/` überschreiben oder löschen.
4. Eigene Inhalte/Übersetzungen nur für eine Institution gehören nicht in `lang/` (wird beim Update überschrieben), sondern nach `data/tenants/<verzeichnis>/lang/<code>.json`. Eigene **neue** Sprachen in `lang/` beim Update nicht löschen.

## 6.0 Update von Version 2.x direkt auf 3.2 (Schritt für Schritt)

Alle Zwischenversionen (3.0, 3.1) sind in 3.2 enthalten – ein einziges Update genügt. Pfade im Beispiel: Programm unter `/usr/home/buf96y/cyberadvent_app`, öffentlicher Teil unter `public_html/<domain>/advent/`.

**Vorher**
1. **Sicherung:** Dashboard → *Wartung* → „Sicherung herunterladen“, zusätzlich per FTP den Ordner `cyberadvent_app/data/` herunterladen.
2. Falls Sie Fragen einer Institution selbst geändert haben (`data/tenants/<x>/questions.php`): Datei aufheben – siehe Schritt 7.

**Programmordner `cyberadvent_app/` (außerhalb des Webroots)**
3. Hochladen und **überschreiben:** `core.php`, `public.php`, `admin.php`, `setup.php`.
4. **Neu** hochladen: den kompletten Ordner `lang/` (Sprachdateien, `languages.json`).
5. **Löschen:** den alten Ordner `content/` (die Fragen stehen jetzt in `lang/de.json` / `lang/en.json`).
6. **Nicht anfassen:** den Ordner `data/` (Konfiguration, Lose, Gewinner, Statistik, Passwörter).

**Öffentlicher Ordner `public_html/<domain>/advent/`**
7. Den Ordner `ca-assets/` **komplett ersetzen** (alten löschen, neuen hochladen) – er enthält jetzt zusätzlich `themes/` und `img/`.
8. `.htaccess` durch die neue Fassung **ersetzen** (neu: Schriftdateien `.woff2`). Ausnahme: Sie haben sie selbst angepasst – dann nur die Zeilen mit `woff2` übernehmen. Die Datei ist versteckt (im FTP-Programm versteckte Dateien einblenden).
9. **Nicht überschreiben:** `setup.php` (enthält Ihren eingetragenen Pfad `$CA_APP_DIR`) und die Ordner der Institutionen (`landratsamt_…/` mit `intern-…/`).

**Danach (je Institution im Dashboard)**
10. Dashboard öffnen. Das Design bleibt automatisch **„Klassisch“** – also wie bisher. Unter *Einstellungen → Theme* können Sie jederzeit auf „Advent modern“ o. a. wechseln.
11. *Einstellungen → Allgemeine Einstellungen → Sprachen:* Standardsprache ist neu **Englisch** (Besucher mit deutschem Browser sehen weiter Deutsch). Wenn alle Besucher ohne passende Sprache Deutsch sehen sollen, Standardsprache auf **Deutsch** stellen. Gewünschte Sprachen aktivieren.
12. *Einstellungen → Texte je Sprache:* bisherige Texte gelten als Deutsch. Für Englisch Titel, Gewinntexte, Datenschutz-/Impressum-Link und Teilnahmebedingungen ergänzen (optional).
13. Einmal **Speichern** in beiden Einstellungsbereichen – `config.php` wird im neuen, kommentierten Format geschrieben.
14. Geänderte Fragen aus Schritt 2 nach `data/tenants/<x>/lang/de.json` übertragen (Format wie `lang/de.json`, Abschnitt `items`).
15. **Vorschau** testen (Kalender, Türchen öffnen, Los ziehen, PDF, Seiten „So funktioniert's“ und „Ausgewählte Lose“), danach *Wartung → Alle Testdaten löschen*.

Hinweise: Bereits gezogene Lose, Prüfziffern und ausgewählte Gewinner bleiben gültig. Falls kurz nach dem Hochladen noch die alte Seite erscheint, liegt das am PHP-Zwischenspeicher (OPcache) – nach 1–2 Minuten neu laden. Rückweg: alte Dateien wieder hochladen und `data/` aus der Sicherung zurückspielen.

## 6a. Update von Version 1 (Codes) auf Version 2 (Lose)

1. Hochladen und überschreiben: `cyberadvent_app/core.php`, `public.php`, `admin.php`, `setup.php`, `content/rules_default.txt` sowie den kompletten Ordner `public_html/…/ca-assets/`.
2. Dashboard → *Einstellungen*: **Teilnahmebedingungen** an die Losmechanik anpassen (Vorlage: `content/rules_default.txt`; ein Speichern erzeugt eine neue Version), Ausgabestelle/E-Mail und Countdown/IP-Limit prüfen.
3. Dashboard → *Wartung* → „Alle Testdaten löschen“ (alte Testteilnahmen/-codes werden nicht mehr verwendet).
4. Alte Ordner `prod/participants`, `prod/codes`, `prod/pids` sind ungenutzt und können per FTP gelöscht werden.
5. Neue Einstellungen in `config.php` werden automatisch mit Standardwerten ergänzt (spätestens beim nächsten Speichern im Dashboard ausgeschrieben).

## 6b. Update von Version 2 auf Version 3 (Sprachen, Themes, Anzahl)

1. Hochladen und überschreiben: `cyberadvent_app/core.php`, `public.php`, `admin.php`, `setup.php`, den **neuen Ordner** `cyberadvent_app/lang/` sowie den kompletten Ordner `ca-assets/` (enthält jetzt `themes/`).
2. Den alten Ordner `cyberadvent_app/content/` löschen (Inhalte stehen jetzt in `lang/de.json` und `lang/en.json`). Eigene Fragen aus einer früheren `data/tenants/<x>/questions.php` bitte in `data/tenants/<x>/lang/de.json` übertragen (Format wie `lang/de.json`, Abschnitt `items`).
3. Die bestehende Konfiguration wird **automatisch übernommen**: bisherige Texte (Titel, Hinweise, Gewinntexte) gelten als **Deutsch** (Basissprache), Ablaufplan = 24 Türchen ab 1. Dezember, Theme `advent`. Die Teilnahmebedingungen `rules/vN.txt` gelten als deutsche Fassung.
4. **Neu: Standardsprache ist Englisch.** Besucher mit deutschem Browser sehen weiterhin Deutsch; alle anderen Englisch. Im Dashboard unter *Einstellungen → Texte je Sprache → English* Titel, Gewinntexte und Teilnahmebedingungen auf Englisch ergänzen (oder unter *Sprachen* die Standardsprache auf Deutsch stellen).
5. Bereits ausgewählte Lose behalten ihren Gewinntext; für Übersetzungen den Gewinn im **Gewinnkatalog** anlegen und die Lose erneut mit dem Katalogeintrag markieren.
6. Einmal *Einstellungen* speichern, damit `config.php` im neuen, kommentierten Format geschrieben wird.

## 6c. Update von Version 3.0 auf 3.1 (Sprachen im Assistenten, Links je Sprache, Glückskeks)

1. Hochladen und überschreiben: `cyberadvent_app/core.php`, `public.php`, `admin.php`, `setup.php` sowie den kompletten Ordner `ca-assets/` (neu: `themes/fortune.css` und `fortune.js`).
2. Keine Datenmigration nötig. Bestehende Institutionen nutzen weiter die allgemeinen Adressen für Datenschutz/Impressum, bis unter *Einstellungen → Texte … je Sprache* eigene Adressen eingetragen werden.
3. Glückskeks wählen: *Einstellungen → Allgemeine Einstellungen → Form der Kästchen: Glückskeks*, passend dazu Theme `fortune`.

## 6d. Update von 3.1 auf 3.2 (klassisches Design, eigene Seiten für Infos und ausgewählte Lose)

Hochladen und überschreiben: `cyberadvent_app/core.php`, `public.php`, `admin.php`, `setup.php`, `lang/de.json`, `lang/en.json` sowie den kompletten Ordner `ca-assets/` (neu: `themes/classic.*`, `fonts/`) und die `.htaccess` im öffentlichen Ordner (Schriften). Keine Datenmigration.

## 6h. Update von 3.3.2 auf 3.4.0 (Gerätemerker-Anzahl, FAQ-Schalter)

Hochladen und überschreiben: `cyberadvent_app/core.php`, `public.php`, `admin.php`, `lang/de.json`, `lang/en.json`, `ca-assets/app.js`. Die Konfiguration wird automatisch übernommen (bisher „Gerätemerker an“ → Anzahl 1). Nach dem Update einmal *Einstellungen → Allgemeine Einstellungen* speichern, dann steht der neue Wert auch in `config.php`.

## 6g. Update von 3.3.1 auf 3.3.2 (Titelschrift „Klassisch“)

Hochladen: `ca-assets/themes/classic.css`, den Ordner `ca-assets/fonts/` (enthält nur noch `gelasio-*.woff2` und die Lizenz; alte Dateien darin dürfen gelöscht werden), `cyberadvent_app/core.php`.

## 6f. Update von 3.3.0 auf 3.3.1 (Theme „Klassisch“ wie 2.0.0)

Hochladen und überschreiben: `ca-assets/themes/classic.css`, `ca-assets/themes/classic.js`, `ca-assets/app.js`, `cyberadvent_app/core.php`. Optional: Ordner `ca-assets/fonts/` löschen (wird nicht mehr benötigt). Tipp: Für die Logogröße von 2.0.0 unter *🎨 Design* „Kopfzeile: Höhe der Logos“ auf **64** stellen.

## 6e. Update von 3.2.1 auf 3.3.0 (Seite „Design“, Footer-Logo, Logogrößen, farbige Logo-Bänder auf dem Los, JSON-Editor)

Hochladen und überschreiben:
- `cyberadvent_app/`: `core.php`, `public.php`, `admin.php`, `lang/de.json`, `lang/en.json`
- `ca-assets/`: `app.js`, `style.css`, `admin.js`, `admin.css`

Keine Datenmigration. Vorhandene Logos, Farben und das Theme bleiben erhalten; sie stehen jetzt unter *🎨 Design*. Neue Einstellungen starten mit: Kopfzeilen-Logo 42 px, Footer-Logo 56 px, Los-Logos 16 mm, Logo-Bänder in der Hauptfarbe.

**3.2.1:** Logos auf gedrucktem Los und PDF, überarbeitete Fragen (Tage 1, 3, 4, 5, 7, 8, 11, 12, 14, 19, 23), Hinweis „Mit dem Ziehen eines Loses bestätigen Sie …“ entfernt. Hochladen und überschreiben: `cyberadvent_app/core.php`, `public.php`, `lang/de.json`, `lang/en.json`, `ca-assets/app.js`, `ca-assets/style.css`. Hinweis: Hat eine Institution eigene Fragen unter `data/tenants/<x>/lang/de.json`, gelten dort weiterhin diese.

**3.1.2:** `cyberadvent_app/core.php` und `admin.php` überschreiben (schnelle Losliste und Gewinnerverwaltung bei sehr vielen Losen). Keine Datenmigration.

**3.1.1:** zusätzlich den Ordner `ca-assets/img/` (fotorealistischer Glückskeks) sowie `ca-assets/style.css` und `ca-assets/themes/fortune.css` hochladen.

## 7. Datensicherung und Wiederherstellung

**Was gesichert werden muss:** der komplette Ordner `cyberadvent_app/data/tenants/<verzeichnis>/` – inklusive `secret.php`. Die Lose (inkl. Prüfziffern) liegen in `prod/lose/` – ohne Sicherung kann eine Abholung nach Datenverlust nicht mehr geprüft werden. Für die Plattform zusätzlich `cyberadvent_app/data/_platform/`.

**Sicherung:**
- Dashboard → *Wartung* → „Sicherung herunterladen (ZIP)“ (benötigt ZipArchive), oder
- per FTP den Ordner herunterladen.
- Empfehlung im Dezember: täglich, und vor/nach der Gewinnspielprüfung. Sicherungen verschlüsselt und zugriffsgeschützt aufbewahren.

**Wiederherstellung:**
1. Ordner `<verzeichnis>/` nach `cyberadvent_app/data/tenants/` hochladen (überschreiben).
2. Falls der öffentliche Ordner fehlt: `public_html/<verzeichnis>/index.php` und `public_html/<verzeichnis>/<admin-pfad>/index.php` aus einer Sicherung zurückspielen oder neu anlegen (Inhalt siehe Abschnitt 9). Der Admin-Pfad steht in `config.php` unter `'admin' => ['path' => …]`.
3. Dashboard → *Wartung* → „Gewinnerliste neu aufbauen“ und „Statistik neu aufbauen“.

## 8. Fehlersuche

| Problem | Lösung |
|---|---|
| Dashboard fragt endlos nach dem Passwort | Der Server reicht den `Authorization`-Header nicht an PHP weiter. Prüfen, ob die mitgelieferte `.htaccess` im Webroot liegt (versteckte Datei!). |
| „Interner Fehler“ | PHP-Fehlerprotokoll in konsoleH prüfen (Einträge beginnen mit `[CyberAdvent]`). Keine Details werden an Besucher ausgegeben. |
| 500-Fehler direkt nach Upload | `.htaccess`-Direktive wird nicht unterstützt – Zeilen mit `Header`/`SetEnvIf` testweise auskommentieren. |
| „Nur über HTTPS erlaubt“ | Zertifikat aktivieren und Seite über `https://` aufrufen. |
| Setup-Schlüssel verloren | `cyberadvent_app/data/_platform/platform.json` per FTP löschen und `setup.php` neu aufrufen (bestehende Institutionen bleiben erhalten; offene Einladungen werden ungültig). |
| Admin-Passwort ändern | Dashboard → 🔑 Passwort. |
| Admin-Passwort vergessen | In `secret.php` den Wert `admin_hash` durch einen neuen bcrypt-Hash ersetzen (z. B. mit `php -r "echo password_hash('NEU', PASSWORD_BCRYPT);"` auf einem eigenen Rechner). |

## 9. Inhalt der Einstiegsdateien (zur Wiederherstellung)

```php
<?php
define('CA_ENTRY', 'public');                 // im Admin-Ordner: 'admin'
define('CA_TENANT', 'landratsamt_traunstein');
define('CA_ASSETS', '../ca-assets/');         // im Admin-Ordner: '../../ca-assets/'
require '/ABSOLUTER/PFAD/cyberadvent_app/core.php';
ca_main();
```
