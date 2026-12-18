# Datenschutz – was CyberAdvent tatsächlich speichert (Version 2 – Lose)

Diese Übersicht hilft beim Ergänzen der Datenschutzerklärung. Sie ist **keine Rechtsberatung**; die endgültige Formulierung bitte mit den Datenschutzbeauftragten abstimmen.

## Nicht verwendet
Keine Cookies, keine PHP-Sessions, **keine Teilnehmerkennung**, keine Registrierung, keine Analyse- oder Trackingdienste, keine Tracking-Pixel, keine Google Fonts, keine externen CDNs.

## Gespeichert auf dem Server (je Institution getrennt)

| Daten | Zweck | Speicherdauer |
|---|---|---|
| Je gezogenem Los: Losnummer, Türchen, Ziehungszeit (UTC, Mikrosekunden), Prüfziffer, Version der Teilnahmebedingungen, Status (gezogen/gewonnen/abgeholt), Gewinntext | Verlosung, Abholnachweis | bis zur Löschung durch die Institution |
| Optional: Hostname der Herkunftsseite beim Ziehen (z. B. `intranet.example.de`), keine vollständige URL | begrenzte Herkunftsauswertung | wie Lose; abschaltbar |
| Anonyme Spielereignisse (Zeitpunkt, Türchen, Ereignistyp, ggf. Losnummer) | Statistik, Missbrauchsschutz | konfigurierbar (Standard 180 Tage) |
| Kurzlebige Zähler je **gehashter** IP-Adresse | Missbrauchsschutz (z. B. Tageslimit für Lose) | max. ca. 1 Tag |
| Einmal-Marker verbrauchter Ziehungstickets (zufällige ID, kein Personenbezug) | Verhindert doppelte Ziehung | ca. 2 Tage |
| Admin-Protokoll | Nachvollziehbarkeit | bis zur Löschung |

Die Lose sind ohne Zusatzwissen **keiner Person zuordenbar**. Ein Personenbezug entsteht erst, wenn jemand sein Los bei der Ausgabestelle vorlegt.

## Im Browser der Teilnehmenden
- Wenn der Gerätemerker aktiv ist: im `localStorage` eine Liste der Tagesnummern, für die auf diesem Gerät bereits ein Los gezogen wurde (keine personenbezogenen Daten, wird nicht übertragen). Er dient der Durchsetzung der Spielregel „ein Los pro Tag“. Ob dafür eine Einwilligung nötig ist, bitte mit den Datenschutzbeauftragten klären; der Merker kann in den Einstellungen abgeschaltet werden.
- Das PDF des Loses wird lokal im Browser erzeugt und nicht an den Server übertragen.

## Webhoster
Unabhängig von CyberAdvent kann der Webhoster eigene technische Zugriffsprotokolle (z. B. IP-Adresse, Zeitpunkt, URL, User-Agent) führen. Diese werden durch die Anwendung **nicht** beeinflusst.

## Formulierungsvorschlag (Entwurf)

> Für die Teilnahme am CyberAdvent-Kalender ist keine Registrierung erforderlich. Es werden keine Cookies, keine Teilnehmerkennungen und keine Trackingdienste eingesetzt. Beantworten Sie die Frage des Tages richtig, wird ein Los gezogen; dazu speichern wir die Losnummer, das Türchen, die Ziehungszeit, eine Prüfziffer und die Version der Teilnahmebedingungen. Sofern Ihr Browser dies übermittelt, speichern wir außerdem den Hostnamen der Seite, über die Sie den Kalender aufgerufen haben. Zur Statistik werden anonyme Spielereignisse ohne Personenbezug erfasst. Zum Schutz vor Missbrauch werden IP-Adressen ausschließlich in gehashter Form für höchstens einen Tag verarbeitet. In Ihrem Browser wird lokal vermerkt, für welche Tage auf diesem Gerät bereits ein Los gezogen wurde. Wenn Sie einen Gewinn abholen, prüfen wir Losnummer, Ziehungszeit und Prüfziffer sowie Ihre Teilnahmeberechtigung. Die Lose werden nach Abschluss der Gewinnausgabe gelöscht. Daneben verarbeitet unser Webhoster technische Zugriffsprotokolle nach Maßgabe seiner Bedingungen.
