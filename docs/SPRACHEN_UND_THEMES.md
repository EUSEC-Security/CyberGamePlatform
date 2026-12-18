# Sprachen, Themes, Formen und Ablaufplan

## 1. Sprachen

### Wie die Sprache gewählt wird
1. Ausdrückliche Wahl über das Sprachmenü oben rechts (Link `?lang=xx`, ohne Cookie).
2. Sonst die Browsersprache (`Accept-Language`, mit Gewichtung; `de-AT` → `de`, `nb`/`nn` → `no`, `sr-ME` → `cnr`).
3. Sonst die **Standardsprache** (Voreinstellung: Englisch).

Es werden nur Sprachen angeboten, für die eine Sprachdatei existiert (optional einschränkbar unter *Einstellungen → Sprachen*).

### Wo die Texte liegen

| Was | Wo | Wer pflegt es |
|---|---|---|
| Alle Oberflächentexte, Fehlermeldungen, PDF-Texte, Vorlage der Teilnahmebedingungen, **alle Fragen/Antworten** | `cyberadvent_app/lang/<code>.json` (außerhalb des Webroots – enthält die richtigen Antworten) | Betreiber / Übersetzer |
| Abweichende Inhalte nur für **eine** Institution | `cyberadvent_app/data/tenants/<institution>/lang/<code>.json` – nur geänderte Schlüssel nötig | Betreiber |
| Titel, Untertitel, Hinweise, Gewinntexte, Kontakttext, Frist | `config.php` → `texts` je Sprache – bequem im Dashboard *Einstellungen → Texte je Sprache* | fachliche Administration |
| Gewinnbezeichnungen | `config.php` → `prize_catalog` – im Dashboard je Sprache übersetzbar | fachliche Administration |
| Teilnahmebedingungen | `data/tenants/<institution>/rules/vN.json` (alle Sprachen einer Version) – im Dashboard je Sprache | fachliche Administration |

### Sprachen bei der Einrichtung festlegen (neu in 3.1)
Im Einrichtungsassistenten, Schritt **3 – Sprachen & Texte**, werden die angebotenen Sprachen angekreuzt (✓ = Übersetzung der Oberfläche/Fragen bereits vorhanden), dazu Standardsprache und Basissprache. Für **jede** angekreuzte Sprache gibt es einen eigenen Block mit Titel, Untertitel, Organisationstext, Footer, **eigener Datenschutzerklärung und eigenem Impressum** sowie eigenen **Teilnahmebedingungen** (vorausgefüllt aus der Sprachvorlage; Platzhalter [Institution], [Start], [Ende], [Ansprechpartner] werden mit dem Datumsformat der jeweiligen Sprache ersetzt). Später im Dashboard unter *Einstellungen → Texte, rechtliche Links & Teilnahmebedingungen je Sprache* änderbar.

**Rechtliche Links:** Hat eine Sprache eine eigene Adresse, gilt diese; sonst die **allgemeine** Adresse (Schritt 6 bzw. *Allgemeine Einstellungen*). Bewusst kein Rückgriff auf die Adresse einer anderen Sprache. Nur `https://`-Adressen werden angenommen.

**Fallback überall:** gewünschte Sprache → Standardsprache (en) → Basissprache der Institution → irgendeine vorhandene. Fehlende Schlüssel und fehlende Fragen werden einzeln ergänzt – eine Übersetzung kann also schrittweise wachsen.

### Felder einer Frage (Abschnitt `items`)
`icon`, `title`, `text` (Absätze mit Leerzeile trennen), `example` (Kasten „Praxisbeispiel“), optional `example_title` (eigene Überschrift für diesen Kasten, z. B. „Was heißt das für meine Arbeit?“), `question`, `options`, `correct` (Index der richtigen Antwort ab 0; `null` = Umfrage ohne richtige Antwort), `explanation`, `tip`.

### Zusätzliche Theme-Schnittstellen (ab 3.3.1)
Neben `particles`, `burst`, `decorate`, `open`, `close` kann ein Theme optional anbieten:
- `order(n)` → eigene Reihenfolge der Kästchen als Liste der Nummern (oder `null` für die Standard-Mischung),
- `setup({ $, $$, el, cfg })` → einmal beim Laden aufgerufen, z. B. um das Menü umzuplatzieren (genutzt von `classic`).

### Neue Sprache hinzufügen (z. B. Französisch)
1. `cyberadvent_app/lang/en.json` kopieren → `cyberadvent_app/lang/fr.json`.
2. In `meta` anpassen: `"code": "fr"`, `"name": "Français"`, `"locale": "fr-FR"`, `"datetime_format": "d/m/Y H:i:s"` (PHP-Datumsformat für die Ziehungszeit; muss Stunden, Minuten und Sekunden enthalten).
3. `ui`, `rules_template` und `items` übersetzen. **Platzhalter in `{geschweiften Klammern}` beibehalten.**
4. In `items` die Reihenfolge der `options` beibehalten oder `correct` (0-basierter Index der richtigen Antwort) entsprechend anpassen; `"correct": null` = jede Antwort zählt.
5. Hochladen. Ist bei der Institution eine Liste aktivierter Sprachen gesetzt (Standard seit 3.1), unter *Einstellungen → Allgemeine Einstellungen → Sprachen* `fr` aktivieren (bzw. bei der Einrichtung schon ankreuzen) – dann erscheint sie im Sprachmenü. Kontrolle: Dashboard → *Wartung → Sprachdateien prüfen* (Anzahl Elemente, fehlende Texte, abweichende richtige Antworten).
6. Im Dashboard unter *Einstellungen → Texte je Sprache* die Institutionstexte, Gewinnbezeichnungen und Teilnahmebedingungen auf Französisch ergänzen.

Das Register aller 30 vorgesehenen Sprachen (Name, Flagge, Browser-Aliase) steht in `lang/languages.json`.

### Hinweis zum PDF
Das Los-PDF wird ohne Bibliothek mit den PDF-Standardschriften erzeugt; diese kennen nur westeuropäische Zeichen (Latin-1/WinAnsi). Enthält ein Text andere Schriftzeichen (z. B. Kyrillisch, Griechisch, ř, ł), verwendet **das PDF automatisch die Texte der Standardsprache**. Losnummer, Zeit und Prüfziffer sind immer vollständig. Die **Druckfunktion** des Browsers (und „Als PDF speichern“ im Druckdialog) unterstützt alle Sprachen.

## 2. Gewinne in mehreren Sprachen (Gewinnkatalog)
- Gewinne werden einmal im Katalog angelegt (*Einstellungen → Texte je Sprache → Gewinnkatalog*) und je Sprache übersetzt. Sprachen können jederzeit ergänzt werden.
- Beim Markieren ausgewählter Lose (*Lose & Gewinner*) wählt man den Gewinn aus dem Katalog. Die Startseite zeigt ihn in der Sprache der Besucher; fehlt eine Übersetzung → Standardsprache (en) → Basissprache.
- Eine spätere Übersetzung wirkt sofort auch auf bereits ausgewählte Lose.
- Alternativ ein „freier Text“ (einsprachig, ohne Übersetzung).

## 3. Anzahl und Ablaufplan
*Einstellungen → Ablaufplan & Design* (bzw. `config.php` → `game`):

| Einstellung | Bedeutung |
|---|---|
| `items` | Anzahl Elemente/Fragen/Kästchen (1–99). Die Sprachdatei der Standardsprache muss mindestens so viele `items` enthalten. |
| `mode: 'daily'` | Element n ist nur am Tag `start + n − 1` spielbar (Adventskalender, Ostereier-Countdown …) |
| `mode: 'all'` | Alle Elemente sind von `start` bis `end` gleichzeitig spielbar (z. B. Glückskekse) |
| `start`, `end` | Datum `JJJJ-MM-TT` |

Beispiele:
- **Adventskalender:** 24, täglich, Start 01.12.
- **Ostereier:** 10, täglich, Start 10 Tage vor Ostern, Theme `easter`, Form `egg`.
- **Glückskekse:** 30, alle gleichzeitig, 01.–31.01., Theme `fortune`, Form `cookie`, eigene Fragen in den Sprachdateien.

Losnummern enthalten die Elementnummer (`L07-…`), daher max. 99 Elemente.

## 4. Formen der Kästchen
`rounded` (abgerundet), `square` (eckig), `circle` (rund), `egg` (Ei), `hexagon` (Sechseck), `ticket` (Ticket mit Einkerbungen), `cookie` (chinesischer Glückskeks als fotorealistische Grafik `ca-assets/img/fortune-cookie.svg` mit Teigporen, gebräunten Rändern und Schatten in der Falte; die Nummer steckt als Papierzettel im Keks; passt zum Theme `fortune`). Die Grafik ist selbst gezeichnet (kein Fremdfoto, keine Lizenzfragen) und kann durch ein eigenes Bild gleichen Namens (Seitenverhältnis 4:3, freigestellt) ersetzt werden. Umsetzung rein per CSS (`style.css`, Abschnitt „Formen“) – weitere Formen lassen sich dort ergänzen.

## 5. Eigenes Theme (Ornamente & Öffnungsanimation)
Ein Theme besteht aus zwei Dateien in `public_html/…/ca-assets/themes/`:

**`<name>.css`** – Aussehen der Kästchen (`.theme-<name> .tile-face …`) und Animationsklassen (`.is-charging`, `.is-opening`, `.is-open`).

**`<name>.js`** – registriert das Theme:
```js
(window.CAThemes = window.CAThemes || {}).cookie = {
  particles: { count: 40, colors: ['#f5d9a8'], size: [1, 3], speed: [0.2, 0.6], sway: 0.6 },   // oder null
  burst: ['🥠', '✨', '⭐'],                       // Funken beim Öffnen/Erfolg
  decorate(tile, info) {                           // info: {d, st, index}
    tile.classList.add('v' + (info.index % 4));
  },
  async open(tile, fx) {                           // Öffnungsanimation (Promise)
    tile.classList.add('is-charging'); await fx.wait(400);
    tile.classList.add('is-open', 'is-opening');
    const r = tile.getBoundingClientRect(); fx.burst(r.left + r.width / 2, r.top + r.height / 2, 16);
    await fx.wait(600);
  },
  close(tile) { tile.classList.remove('is-open', 'is-opening'); },
};
```
Danach im Dashboard *Einstellungen → Theme* auswählen. Mitgeliefert: `classic` (Aussehen wie Version 2.0.0: Logos oben links/rechts, Girlande, Titel in Georgia mit Goldschein (Ersatzschrift Gelasio lokal für Geräte ohne Georgia), Reiter unter dem Titel, Türchen in Rot/Grün/Blau/Braun mit gestricheltem Goldrand, Türknauf und Deko-Symbolen ❄️🎄⭐🔔🎁🕯️🔐🛡️, feste Türchen-Reihenfolge von 2.0.0 und Türchen 24 doppelt breit, cremefarbene Dialoge mit 💼/❓/💡-Kästen, Countdown mit großer Zahl und Fortschrittsbalken; keine Web-Fonts), `advent` (modernes Design, Tür schwingt auf, Schnee), `easter` (Ei bricht auf, Blütenblätter) und `fortune` (Glückskeks zerbricht in zwei Hälften und gibt einen Zettel frei). Bei `prefers-reduced-motion` oder ausgeschalteten Animationen wird die Animation übersprungen.

Struktur eines Kästchens (für eigenes CSS):
```html
<button class="tile st-today|st-locked|st-past [drawn]" data-day="5">
  <span class="tile-inside"></span>          <!-- Lichtschein dahinter -->
  <span class="tile-face">                    <!-- Vorderseite -->
    <span class="tile-num">5</span><span class="tile-date">5. Dez.</span>
    <span class="tile-chip">Heute</span><span class="tile-state">🔒</span>
  </span>
</button>
```
