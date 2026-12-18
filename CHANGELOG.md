# Changelog – CyberAdvent 2026

Alle Änderungen seit Version 2.0.0. Neueste Version oben.
Kennzeichnung: **Neu** · **Geändert** · **Behoben** · **Entfernt** · ⚠️ = beim Update beachten.
Ausführliche Update-Anleitungen: `docs/INSTALLATION_HETZNER.md`, Abschnitt 6.

---

## 3.4.0 – 24.11.2026

**Neu**
- **Gerätemerker als Anzahl** (`device_marker_max`): *Einstellungen → Gewinnspiel & Losziehung → „Gerätemerker: max. Lose je Tag und Gerät/Browser“*.
  - 0 = aus, 1 = Standard (wie bisher), z. B. 2 = ein zweiter Versuch ist möglich, falls beim ersten etwas schiefgeht.
  - Im Browser wird je Tag nur die Anzahl gespeichert (z. B. `{"3":2}`).
  - Bisherige Einstellung und bereits vorhandene Browser-Einträge werden automatisch übernommen (an = 1, aus = 0).
- **Fragen & Antworten auf der Infoseite schaltbar**: *Einstellungen → Infoseite „So funktioniert's“*.
  - Gesamtschalter plus Einzelschalter für jeden Punkt.
  - Die Spiel- und Teilnahmebedingungen bleiben immer sichtbar.

---

## 3.3.2 – 24.11.2026

**Geändert**
- Theme „Klassisch“, Titel:
  - Georgia (fett, Mediävalziffern) wie 2.0.0; zusätzlich die maßgleiche freie Ersatzschrift **Gelasio** lokal in `ca-assets/fonts/`.
  - Die Ersatzschrift wird nur auf Geräten ohne Georgia geladen (z. B. Android, Linux), damit der Titel überall gleich aussieht.
- Girlande wie 2.0.0: 🎄 ✨ 🔐 ✨ ⭐ ✨ 🛡️ ✨ 🎄.

---

## 3.3.1 – 24.11.2026

**Geändert**
- Theme **„Klassisch“** neu aufgebaut nach `style.css`/`app.js` von Version 2.0.0:
  - Titel in Georgia mit Goldschein statt Schmuckschrift; Text in Nunito/Segoe UI/Systemschrift.
  - Logos oben links und rechts, darunter Girlande, Titel, Untertitel, Organisation und Reiter.
  - Türchen: dieselben Farben und Deko-Symbole (❄️ 🎄 ⭐ 🔔 🎁 🕯️ 🔐 🛡️), Türknauf, „Heute“-Schleife, 🔒/📖, feste Reihenfolge von 2.0.0, Türchen 24 doppelt breit.
  - Öffnen: Aufladen mit Goldschein und Funkeln, Tür schwingt auf.
  - Dialog: Kästen 💼 Praxisbeispiel, ❓ Mini-Quiz, 💡 Sicherheitstipp; Countdown mit großer Zahl und Fortschrittsbalken; Los-Karte, roter PDF-Knopf, Schneefall, roter Hinweis-Toast.
- Theme-Schnittstelle um `order(n)` und `setup()` erweitert.

**Entfernt**
- Lokale Schriftdateien `ca-assets/fonts/` (Version 2.0.0 nutzte keine Web-Fonts).

---

## 3.3.0 – 24.11.2026

**Neu**
- Dashboard-Seite **🎨 Design**: Theme, Form der Kästchen, Haupt- und Akzentfarbe, alle Logos (hochladen, ersetzen, entfernen, Vorschau), Logogrößen und Los-Hintergrund an einer Stelle.
- **Drittes Logo im Footer** der Website. Es erscheint auch auf dem gedruckten bzw. als PDF gespeicherten Los.
- **Logo-Bänder auf dem Los**:
  - Druck und PDF haben oben ein Band mit Logo links und rechts sowie dem Titel, unten ein Band mit dem Footer-Logo.
  - Farbe: Hauptfarbe (Standard) oder eine eigene Farbe; weiße und transparente Logos bleiben so sichtbar.
  - Die Schriftfarbe im Band wird automatisch hell oder dunkel gewählt.
- **Logogrößen einstellbar**: Kopfzeile (Pixel), Footer (Pixel), Los (Millimeter).
- Dashboard-Seite **📝 Inhalte (JSON)**: Oberflächentexte, Fragen und Vorlage der Teilnahmebedingungen je Sprache bearbeiten.
  - Strenge Prüfung vor dem Speichern, Sofortprüfung der Syntax mit Zeilenangabe.
  - Herunterladen und Hochladen der Datei.
  - Verlauf der letzten 20 Versionen mit Wiederherstellen; Zurücksetzen auf die mitgelieferte Fassung.
  - Neue Sprachen anlegen.
  - Gespeichert werden nur die Abweichungen je Institution; Programm-Updates überschreiben sie nicht.

**Geändert**
- *Einstellungen → Allgemeine Einstellungen* enthält keine Design-Felder mehr (Theme, Form, Farben, Logos); diese stehen unter *🎨 Design*.

---

## 3.2.1 – 23.11.2026

**Neu**
- Gedrucktes Los und PDF-Los enthalten oben die Logos der Website (links und rechts). Unterstützt PNG, JPG, WebP und SVG. Platzhalter-Logos werden nicht übernommen.
- Optionales Feld `example_title` je Frage: eigene Überschrift für den Kasten „Praxisbeispiel“ (genutzt an Tag 1: „Was heißt das für meine Arbeit?“).

**Geändert – Inhalte (Deutsch und Englisch)**
- Tag 1: „KI in der Verwaltung“ ersetzt „Geheimcodes in der Bibel“ (Atbasch). Tag 1 ist damit ein normales Quiz statt einer Umfrage.
- Tag 3 (Passwörter): neues Praxisbeispiel und neue Quizfrage.
- Tag 4 (Zwei-Faktor-Authentifizierung): neuer Sicherheitstipp.
- Tag 5 (Social Engineering): neues Praxisbeispiel und neuer Sicherheitstipp.
- Tag 7 (Ransomware): Antworttext „Netzwerkverbindungen/WLAN trennen …“ und neuer Sicherheitstipp.
- Tag 8 (E-Mail-Sicherheit): gekürzter Text.
- Tag 11: „Cloud-Speicher – praktisch, aber nicht ohne Risiko“ ersetzt „Datenschutz“.
- Tage 12, 14, 23: neue Sicherheitstipps.
- Tag 19 (Backups): überarbeitet (Offline-Kopie, neue Quizfrage).

**Entfernt**
- Hinweis unter dem Quiz „Mit dem Ziehen eines Loses bestätigen Sie, dass Sie zur berechtigten Institution gehören, und akzeptieren die Teilnahmebedingungen …“.

⚠️ Hat eine Institution eigene Fragen unter `data/tenants/<x>/lang/de.json`, gelten dort weiterhin diese.

---

## 3.2.0 – 23.11.2026

**Neu**
- Theme **„Klassisch“** (`classic`): das Design der ursprünglichen Vorlage mit Nachthimmel, Girlande, Schmuckschrift, roten/grünen/blauen/braunen Türchen mit Goldrand, Türknauf und Deko-Symbol sowie cremefarbenen Dialogen. Die Schriften „Mountains of Christmas“ und „Nunito“ werden lokal ausgeliefert (`ca-assets/fonts/`), nicht über Google.
- Eigene Seiten statt einer langen Startseite:
  - „So funktioniert's & Teilnahmebedingungen“ (`?view=info`, Teilnahmebedingungen unter `#rules`)
  - „Ausgewählte Lose“ (`?view=winners`, mit Hinweis, falls noch keine Lose ausgewählt sind)
- Menü oben: Kalender · So funktioniert's · Ausgewählte Lose (mit Anzahl). Auf der Startseite verlinken Hinweiskarten auf die Unterseiten.
- Theme-Auswahl mit Anzeigenamen: Klassisch, Advent modern, Ostern, Glückskekse.

**Geändert**
- Die Startseite zeigt nur noch den Kalender.
- Der Footer-Link „Teilnahmebedingungen“ führt zur Infoseite.
- Beim Sprachwechsel bleiben Besucher auf der aktuellen Unterseite.
- Mobil: Kopfzeile einzeilig mit Symbolen.
- Installationen aus Version 2 behalten nach dem Update automatisch das klassische Design.
- `.htaccess`: Schriftdateien (`.woff2`) mit korrektem Typ und Cache-Dauer.

**Behoben**
- Die Theme-Liste im Dashboard ist jetzt auch nach einem Umzug oder Domainwechsel vollständig. Sie wird aus dem tatsächlichen Ordner ermittelt, nicht nur aus `public_dir` in `platform.json`.

⚠️ `ca-assets/` komplett ersetzen und `.htaccess` aktualisieren.

---

## 3.1.2 – 22.11.2026

**Behoben – Leistung bei großen Teilnehmerzahlen** (getestet mit 6.000 Losen pro Tag, 144.000 insgesamt)
- Die Losliste im Dashboard liest nicht mehr alle Los-Dateien.
  - Ab 20.000 Losen zeigt sie ohne Filter den neuesten Tag.
  - Über alle Tage funktionieren weiter: der Filter „Gewinner“, die Suche nach einer vollständigen Losnummer und der Zufallsvorschlag (lokal gemessen 0,3–0,5 s statt 2–10 s).
- Beim Markieren von Gewinnern wird nur der betroffene Eintrag der Gewinnerliste geändert statt die ganze Liste neu aufgebaut.
- Der CSV-Export wird Tag für Tag gestreamt und braucht unabhängig von der Losmenge gleich viel Speicher.
- Die Gewinnerliste ist bei gleicher Zeit stabil sortiert.

---

## 3.1.1 – 22.11.2026

**Geändert**
- Die Form „Glückskeks“ ist jetzt eine fotorealistische Grafik (`ca-assets/img/fortune-cookie.svg`) mit Teigporen, gebräunten Rändern und Schatten. Die Nummer steckt als Papierzettel im Keks.
- Hervorhebung „heute“: leuchtender Schein um die Keksform statt eines Rahmens.

---

## 3.1.0 – 22.11.2026

**Neu**
- Einrichtungsassistent, Schritt „Sprachen & Texte“: Sprachen auswählen, Standard- und Basissprache festlegen und je Sprache eintragen:
  - Titel, Untertitel, Organisationstext und Footer
  - Datenschutzerklärung und Impressum
  - Teilnahmebedingungen
- Einstellungen: Datenschutzerklärung und Impressum je Sprache. Ohne eigene Adresse gilt die allgemeine; die Adresse einer anderen Sprache wird nie übernommen. Nur `https://` ist erlaubt.
- Form „Glückskeks“ (`cookie`) und Theme „Glückskekse“ (`fortune`): Der Keks zerbricht beim Öffnen und gibt einen Zettel frei.

**Geändert**
- ⚠️ Ist eine Liste aktivierter Sprachen gesetzt (Standard bei neuen Installationen), erscheint eine neu hochgeladene Sprachdatei erst nach dem Aktivieren im Menü.

---

## 3.0.0 – 22.11.2026

**Neu – Mehrsprachigkeit**
- Alle Texte der Oberfläche sowie Fragen und Antworten liegen in Sprachdateien (`cyberadvent_app/lang/de.json`, `en.json`). Eine neue Sprache kommt durch Hochladen einer Datei hinzu.
- 30 europäische Sprachen sind vorbereitet; Deutsch und Englisch sind vollständig übersetzt.
- Die Sprache wird automatisch nach der Browsereinstellung gewählt. Standard und Rückfall ist Englisch. Umschalter oben rechts.
- Texte, Gewinntexte und Teilnahmebedingungen je Sprache. Gewinnkatalog mit Übersetzungen (Standard Englisch).
- Eigene Übersetzungen oder Fragen je Institution unter `data/tenants/<x>/lang/<code>.json`.

**Neu – Gestaltung und Ablauf**
- Modernisiertes Design.
- Austauschbare Themes mit eigener Öffnungsanimation: Advent (Tür schwingt auf, Schnee) und Ostern (Ei bricht auf).
- Formen der Kästchen: abgerundet, eckig, rund, Ei, Sechseck, Ticket.
- Anzahl der Fragen bzw. Kästchen frei wählbar (1–99). Ablauf „ein Element pro Tag“ oder „alle gleichzeitig“, mit Start- und Enddatum (z. B. Ostereier, Glückskekse).
- PDF-Los: Bei Schriftzeichen außerhalb Westeuropas werden automatisch die Texte der Standardsprache verwendet. Drucken unterstützt alle Sprachen.

**Geändert**
- Startseite: Lose werden als **„ausgewählt“** bezeichnet (nicht „gewonnen“), mit der Bitte, die Ansprechperson zur Verifizierung und gegebenenfalls Abholung zu kontaktieren.
- Die Einstellungen sind geteilt in „Texte je Sprache“ und „Allgemeine Einstellungen“.

**Entfernt**
- Ordner `cyberadvent_app/content/` (Fragen stehen jetzt in den Sprachdateien).

⚠️ Bestehende Texte gelten nach dem Update als Deutsch, die Standardsprache ist Englisch. Konfiguration und Teilnahmebedingungen (`rules/vN.txt`) werden automatisch übernommen.

---

## 2.0.0 – Ausgangsversion

Losverfahren:
- Richtige Antwort → 10-Sekunden-Countdown → Losnummer, Ziehungszeit und Prüfziffer.
- PDF und Druck; das Los wird nur einmal angezeigt.
- Die Administration wählt Gewinner aus; Abholung offline.
