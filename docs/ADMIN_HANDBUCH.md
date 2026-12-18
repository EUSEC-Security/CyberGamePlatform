# Handbuch für fachliche Administratoren

## So funktioniert das Spiel (Version 3)

1. Teilnehmende öffnen den Kalender **direkt** – ohne Registrierung, Schlüssel oder Kennung.
2. Türchen des Tages öffnen, Frage beantworten. Bei falscher Antwort beliebig oft neu versuchen.
3. Bei richtiger Antwort startet ein **Countdown (Standard 10 s): „Ihr Los wird gezogen …“**. Danach zieht der **Server** das Los.
4. Angezeigt werden **Losnummer** (z. B. `L05-4827-1936`), **Ziehungszeit** (auf die Sekunde) und eine geheime **Prüfziffer** (6 Ziffern) – mit Warnhinweis.
5. Teilnehmende speichern das Los als **PDF** (wird im Browser erzeugt) oder **drucken** es. Schließen ohne Speichern löst eine Warnung aus.
6. **Das Los wird nie wieder angezeigt.** Es gibt keine Möglichkeit, es erneut abzurufen.
7. Die Administration wählt Lose aus → sie erscheinen auf der eigenen Seite **„Ausgewählte Lose“** (Menü oben; auf der Kalenderseite weist eine Hinweiskarte mit der Anzahl darauf hin) (nur Losnummer + Gewinn) mit der Bitte, sich bei der genannten Stelle zu melden, um das Los zu **verifizieren** und den Gewinn ggf. abzuholen.
8. Verifizierung und Abholung **offline** mit Losnummer, Ziehungszeit und Prüfziffer.

**Seitenaufbau (ab 3.2):** Die Startseite zeigt nur den Kalender. „So funktioniert's & Teilnahmebedingungen“ (Ablauf, Fragen & Antworten, Datenschutz, Teilnahmebedingungen) und „Ausgewählte Lose“ sind eigene Seiten (`?view=info`, `?view=winners`), erreichbar über das Menü oben, die Hinweiskarten auf der Startseite und den Footer-Link „Teilnahmebedingungen“ (`?view=info#rules`). Die Unterseiten lassen sich direkt verlinken, z. B. im Intranet.

**Design:** Unter *Einstellungen → Theme* stehen „Klassisch (Adventskalender wie in der Vorlage)“, „Advent modern“, „Ostern“ und „Glückskekse“ zur Wahl.

Die Seite erscheint automatisch in der Browsersprache (sonst Englisch); Besucher können oben rechts umschalten. Anzahl der Kästchen, Ablaufplan, Theme und Form sind einstellbar – siehe [SPRACHEN_UND_THEMES.md](SPRACHEN_UND_THEMES.md).

Vergangene Türchen können weiterhin zum Nachlesen geöffnet werden (mit Lösung), ein Los gibt es dafür nicht.

## Anmelden und Abmelden

- Adresse: `https://…/<institution>/intern-<zufall>/` (nicht verlinkt – vertraulich behandeln).
- Anmeldung per Browser-Dialog (HTTP-Basic-Auth, keine Cookies). **Abmelden:** Browser vollständig schließen.
- 10 Fehlversuche von derselben Adresse → 15 Minuten Sperre.
- Passwort ändern: Menü **🔑 Passwort**.

## Bereiche

| Menü | Inhalt |
|---|---|
| 📊 **Übersicht** | Lose gesamt/heute, Türchen-Aufrufe, richtige/falsche Antworten, Gewinner, abgeholt, Tagesstatistik, Herkunft |
| 🎟️ **Lose & Gewinner** | Alle Lose mit Losnummer, Tag, Ziehungszeit (ms), **Prüfziffer**, Status, Gewinn; Filter; **Gewinner markieren**; Zufallsvorschlag; CSV-Export |
| ✅ **Abholung prüfen** | Vorgelegtes Los prüfen und als abgeholt markieren |
| ⏱️ **Ereignisse** | Alle (anonymen) Spielereignisse mit Millisekunden |
| ⚙️ **Einstellungen** | **Texte je Sprache** (Titel, Hinweise, Gewinntexte, **Gewinnkatalog**, Teilnahmebedingungen) · Ablaufplan (Anzahl, Freigabe, Zeitraum) · Sprachen · Kontakt · Losziehung · Links, Datenschutz |
| 🎨 **Design** | Theme (Klassisch, Advent modern, Ostern, Glückskekse) · Form der Kästchen · Haupt- und Akzentfarbe · **Logos links, rechts und im Footer** (hochladen, ersetzen, entfernen) · **Logogrößen** (Kopfzeile, Footer, Los) · Hintergrundfarbe der Logo-Bänder auf dem Los |
| 📝 **Inhalte (JSON)** | Oberflächentexte, Fragen und Vorlage der Teilnahmebedingungen je Sprache als JSON bearbeiten, prüfen, herunterladen/hochladen; Verlauf mit Wiederherstellen; Zurücksetzen; neue Sprache anlegen |
| 🧰 **Wartung** | Gewinnerliste/Statistik neu aufbauen, **Sprachdateien prüfen**, Sicherung (ZIP), Löschfristen, Daten löschen |
| 📝 **Protokoll** | Wer hat wann was geändert, markiert oder geprüft |
| 🔑 **Passwort** | Eigenes Passwort ändern |
| 👀 **Vorschau** | Testkalender (nur wenn in `config.php` aktiviert) |

## Gewinner auswählen

1. **🎟️ Lose & Gewinner** öffnen, ggf. filtern (Tag, Datum, Status „nur gezogen“).
2. Entweder Lose **von Hand ankreuzen** oder **🎲 Zufallsvorschlag**: Anzahl eingeben → das System wählt mit kryptografisch sicherem Zufall aus den noch nicht gewinnenden Losen der aktuellen Filterauswahl aus und kreuzt sie vor. Erneut klicken = neu würfeln.
3. Unter **Gewinn aus Katalog** den Gewinn wählen (Katalog vorher unter *Einstellungen → Texte je Sprache* anlegen und übersetzen) – oder einen einsprachigen freien Text eintragen.
4. **🎁 Ausgewählte Lose markieren** → sofort auf der Startseite sichtbar, in der Sprache der Besucher:
   > **🎁 Ausgewählte Lose** – Folgende Losnummern wurden ausgewählt:
   > `L05-4827-1936` (Apple iPhone)
   > Ist Ihre Losnummer dabei? Dann kontaktieren Sie bitte *Stelle (E-Mail)*, um Ihr Los zu verifizieren und Ihren Gewinn ggf. abzuholen …
5. Korrektur: Lose ankreuzen → **Gewinn entfernen**.

Prüfziffer und Ziehungszeit werden **nie** veröffentlicht – nur Losnummer und Gewinn. Ausgabestelle und E-Mail werden unter *Einstellungen → Gewinnspiel & Losziehung* gepflegt (leer = allgemeiner Ansprechpartner).

**Viele Lose (ab 20.000):** Damit die Losliste schnell bleibt, zeigt sie ohne Tagesfilter nur den **neuesten Tag**. Über alle Tage funktionieren weiterhin: Status „Gewinner“, Suche nach einer **vollständigen** Losnummer und der 🎲 Zufallsvorschlag. Der CSV-Export enthält immer alle Lose (bei sehr vielen Losen einige Sekunden).

## Abholung prüfen (offline)

1. Person legt ihr Los vor (PDF auf dem Handy oder Ausdruck).
2. **✅ Abholung prüfen**: Losnummer und Prüfziffer eingeben, optional die Ziehungszeit vom Los.
3. Ergebnis:
   - Prüfziffer ✅/❌, Ziehungszeit ✅/❌ (bzw. gespeicherte Zeit zum Vergleich), Status und Gewinn.
   - **„Ausgewähltes Los verifiziert – Gewinn darf ausgegeben werden“** nur, wenn Prüfziffer stimmt, die Zeit nicht abweicht und das Los ein Gewinnerlos ist.
4. **Als abgeholt markieren** → auf der Hauptseite erscheint „✓ abgeholt“. Ein zweites Abholen ist so erkennbar.
5. Die Software prüft nicht, *wer* die Person ist. Ob sie zur Institution gehört, prüft die Ausgabestelle nach den Teilnahmebedingungen.

Losnummern sind tolerant gegenüber Kleinschreibung, Leerzeichen und fehlenden Bindestrichen. Testlose (`TEST-…`) werden im Produktivbereich immer abgelehnt.

## Einstellungen zur Losziehung

| Einstellung | Standard | Bedeutung |
|---|---|---|
| Gewinnspiel anbieten | an | aus = reines Lernspiel ohne Lose |
| Countdown bis zur Ziehung | 10 s | wird **serverseitig** erzwungen (frühere Ziehung wird abgelehnt) |
| Max. Lose je Netzwerk-IP und Tag | 300 | Schutz gegen Massenziehungen. **Achtung:** Im Büro teilen sich oft alle eine öffentliche IP – großzügig wählen oder 0 (= unbegrenzt) |
| Gerätemerker | an | Browser merkt sich lokal, für welche Tage schon ein Los gezogen wurde, und bietet dann kein weiteres an |

Jede Änderung der **Teilnahmebedingungen** erzeugt eine neue Version; jedes Los speichert die zum Ziehungszeitpunkt gültige Version.

## Gerätemerker und Infoseite (ab 3.4)

- **Gerätemerker:** *Einstellungen → Gewinnspiel & Losziehung → „Gerätemerker: max. Lose je Tag und Gerät/Browser“*.
  - 0 = aus, 1 = ein Los je Tag und Gerät, 2 oder mehr = weitere Versuche.
  - Ist die Zahl erreicht, sind die Antworten für diesen Tag auf diesem Gerät gesperrt, mit Hinweis.
  - Der Merker ist nur eine Erinnerung im Browser und kein Schutz (anderer Browser, privates Fenster oder gelöschte Daten setzen ihn zurück).
  - Hinweis: Die Teilnahmebedingungen sagen „ein Los pro Person und Tag“. Wer mehrere Versuche erlaubt, sollte dort ergänzen, dass nur ein Los je Person und Tag gewertet wird.
- **Infoseite:** *Einstellungen → Infoseite „So funktioniert's“*.
  - Gesamtschalter „Fragen & Antworten anzeigen“ und Einzelschalter je Frage.
  - Die Spiel- und Teilnahmebedingungen werden immer angezeigt.

## Texte und rechtliche Links je Sprache

*Einstellungen → Texte, rechtliche Links & Teilnahmebedingungen je Sprache*: oben die Sprache wählen, dann Titel, Untertitel, Footer, **Datenschutzerklärung und Impressum** (eigene Adresse je Sprache, leer = allgemeine Adresse) sowie die Teilnahmebedingungen dieser Sprache bearbeiten. Jede Änderung der Teilnahmebedingungen erzeugt eine neue Version; die anderen Sprachen der Vorversion bleiben erhalten. Welche Sprachen angeboten werden, steht unter *Allgemeine Einstellungen → Sprachen*.

## Design (ab 3.3)

- **Logos auf dem Los:** Druck und PDF zeigen oben ein Band mit Logo links und rechts sowie Titel, unten ein Band mit dem Footer-Logo. Die Bänder haben die **Hauptfarbe** (oder eine eigene Farbe). Weiße oder transparente Logos bleiben so sichtbar; die Schrift im Band wird automatisch hell oder dunkel gesetzt.
- **Größen:** Kopfzeile in Pixel (20–160), Footer in Pixel (20–240), Los in Millimetern (8–40). Auf Smartphones sind die Kopfzeilen-Logos auf 34 Pixel begrenzt.
- Nach Änderungen in der **Vorschau** ein Testlos ziehen und Druck/PDF prüfen.

## Inhalte (JSON) bearbeiten (ab 3.3)

1. *📝 Inhalte (JSON)* öffnen, Sprache wählen. Angezeigt wird der aktuell wirksame Inhalt (mitgelieferte Datei + eigene Änderungen).
2. Text ändern. Unter dem Feld zeigt eine Sofortprüfung Syntaxfehler mit Zeile an.
3. **Nur prüfen** (speichert nicht) oder **Prüfen & speichern**. Der Server prüft streng: nur bekannte Felder, Texte statt Code, Längen, 2–6 Antworten, gültiger Index der richtigen Antwort (`correct`: 0 = erste Antwort, `null` = Umfrage), mindestens so viele Fragen wie eingestellt. Fehlende `{platzhalter}` werden als Hinweis gemeldet.
4. Gespeichert werden nur die Abweichungen in `data/tenants/<x>/lang/<code>.json`. Die mitgelieferten Dateien bleiben unverändert, Programm-Updates überschreiben Ihre Änderungen nicht.
5. **Verlauf:** Jede Speicherung sichert die Vorversion (letzte 20) – *Wiederherstellen* ist jederzeit möglich. **Zurücksetzen** entfernt alle eigenen Änderungen dieser Sprache.
6. **Neue Sprache:** unter „Weitere Sprache“ wählen; Vorlage sind die Inhalte der Standardsprache. Nach dem Speichern ggf. unter *Einstellungen → Sprachen* aktivieren.

Tipp: Größere Überarbeitungen mit **⬇️ Herunterladen** in einem Editor (z. B. Notepad++, VS Code) erledigen und mit **⬆️ Datei laden** zurückholen – dann prüfen und speichern.

## Vorschaumodus

1. In `config.php` `'preview' => ['enabled' => true, …]` setzen (siehe Installationsanleitung, Abschnitt 5).
2. Dashboard → **👀 Vorschau**. Gelber Balken: **„TESTMODUS – Vorschau / Keine gültigen Gewinnspiellose“**.
3. Werkzeugleiste: **Simuliertes Datum**, **Alle 24 Türchen**, **Gerätemerker löschen** (um am selben Tag erneut Lose zu ziehen), **Testdaten löschen**.
4. Testen: Countdown, Los-Anzeige, PDF, Drucken, Schließen-Warnung, dann im Dashboard mit **Testdaten (Vorschau)** Gewinner markieren, Hauptseite (Vorschau) prüfen, Abholung prüfen.
5. Danach `'enabled' => false` und *Wartung → Alle Testdaten löschen*.

## Was das System nicht kann (bitte kommunizieren)

- **„Ein Los pro Person und Tag“ ist technisch nicht erzwingbar.** Ohne Kennung kann niemand erkennen, ob zwei Lose derselben Person gehören. Gerätemerker und IP-Tageslimit erschweren Mehrfachziehungen nur (anderer Browser, privates Fenster, anderes Gerät umgehen sie). Die Regel steht in den Teilnahmebedingungen und wird organisatorisch durchgesetzt.
- Ein verlorenes Los kann nicht wiederhergestellt werden – auch die Administration gibt Prüfziffern nicht heraus.
- Die Software prüft nicht die Beschäftigteneigenschaft.
