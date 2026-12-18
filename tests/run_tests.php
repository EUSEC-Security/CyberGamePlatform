<?php
/**
 * CyberAdvent – automatisierte Tests (lokal ausführen, NICHT auf dem Produktivserver)
 *
 *   php tests/run_tests.php
 *
 * Baut eine Wegwerf-Installation in einem Temp-Ordner auf, startet den eingebauten
 * PHP-Webserver (HTTP, nur lokal – daher wird "allow_insecure_http" gesetzt) und prüft
 * Einrichtungsassistent, Kalender-API, Dashboard, Vorschau und Sicherheitsfunktionen.
 * Anschließend laufen die Kommandozeilen-Tests (tests/unit_tests.php) für Datumslogik,
 * Codeformat und parallele Codevergabe.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$env = sys_get_temp_dir() . '/ca-test-' . bin2hex(random_bytes(4));
mkdir($env);
exec('cp -r ' . escapeshellarg($root . '/cyberadvent_app') . ' ' . escapeshellarg($env . '/cyberadvent_app'));
exec('cp -r ' . escapeshellarg($root . '/public_html') . ' ' . escapeshellarg($env . '/public_html'));
exec('rm -rf ' . escapeshellarg($env . '/cyberadvent_app/data/_platform') . ' ' . escapeshellarg($env . '/cyberadvent_app/data/tenants'));
@mkdir($env . '/cyberadvent_app/data/_platform', 0700, true);
file_put_contents($env . '/cyberadvent_app/data/_platform/platform.json', json_encode(['allow_insecure_http' => true]));

$port = random_int(20000, 40000);
$base = "http://127.0.0.1:$port";
$srv = proc_open(['php', '-S', "127.0.0.1:$port", '-t', $env . '/public_html'], [0 => ['pipe', 'r'], 1 => ['file', $env . '/server.log', 'a'], 2 => ['file', $env . '/server.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '8'] + getenv());
usleep(700000);

$pass = 0; $fail = 0; $failed = [];
function check(string $name, bool $cond, string $info = ''): void
{
    global $pass, $fail, $failed;
    if ($cond) { $pass++; echo "  ✔ $name\n"; }
    else { $fail++; $failed[] = $name; echo "  ✘ $name" . ($info !== '' ? "  →  " . substr($info, 0, 300) : '') . "\n"; }
}
function req(string $method, string $path, array $o = []): array
{
    global $base;
    $ch = curl_init($base . $path);
    $h = $o['headers'] ?? [];
    if (!array_filter($h, fn($x) => stripos($x, 'Accept-Language:') === 0) && !isset($o['nolang'])) { $h[] = 'Accept-Language: de-DE,de;q=0.9'; }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30]);
    if (isset($o['json'])) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($o['json'])); }
    if (isset($o['form'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, $o['form']); }
    if (isset($o['auth'])) { curl_setopt($ch, CURLOPT_USERPWD, $o['auth']); }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
    $res = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $body = substr($res, $hs);
    return ['s' => $status, 'h' => substr($res, 0, $hs), 'b' => $body, 'j' => json_decode($body, true)];
}
function api(string $tenantPath, string $action, array $body, ?string $key = null, array $extra = []): array
{
    $h = array_merge(['X-CyberAdvent: 1'], $key ? ['X-CA-Key: ' . $key] : [], $extra['headers'] ?? []);
    return req('POST', $tenantPath . (str_contains($tenantPath, '?') ? '&' : '?') . (isset($extra['admin']) ? 'p=api&a=' : 'api=') . $action, ['json' => $body, 'headers' => $h] + (isset($extra['auth']) ? ['auth' => $extra['auth']] : []));
}
function ticket(string $html): string
{
    preg_match('/name="ticket" value="([^"]+)"/', $html, $m);
    return html_entity_decode($m[1] ?? '', ENT_QUOTES);
}
function wizardForm(string $ticket, array $over = []): array
{
    return $over + [
        'ticket' => $ticket, 'do' => 'create', 'inst_name' => 'Landratsamt Traunstein', 'inst_short' => 'LRA TS', 'start' => '2026-12-01', 'items' => '24', 'mode' => 'daily', 'end' => '', 'slug' => 'landratsamt_traunstein',
        'theme' => 'advent', 'shape' => 'rounded', 'langs[0]' => 'de', 'langs[1]' => 'en', 'lang_default' => 'en', 'base_lang' => 'de',
        'l[de][title]' => '', 'l[de][subtitle]' => '', 'l[de][org_text]' => '', 'l[de][footer_text]' => 'Footer', 'l[de][privacy_url]' => '', 'l[de][imprint_url]' => '',
        'l[de][rules]' => "## Regeln\n[Institution] – Kontakt: [Ansprechpartner]\nmindestens 21 unterschiedliche gültige Tagescodes",
        'l[en][title]' => 'Cyber Advent EN Setup', 'l[en][subtitle]' => '', 'l[en][org_text]' => '', 'l[en][footer_text]' => 'Footer EN',
        'l[en][privacy_url]' => 'https://example.org/en/privacy', 'l[en][imprint_url]' => 'https://example.org/en/imprint',
        'l[en][rules]' => "## Rules\n[Institution] – contact: [Ansprechpartner], from [Start]",
        'logo_left_url' => '', 'logo_right_url' => '', 'color_main' => '#0b1a33', 'color_accent' => '#e8c26a', 
        'contact_name' => 'Max Muster', 'contact_department' => 'IT-Sicherheit', 'contact_email' => 'it@example.org', 'contact_text' => '',
        'prize_enabled' => '1', 'prize_name' => 'Apple iPhone', 'prize_count' => '1', 'prize_description' => 'Ein Smartphone', 'prize_contact_email' => 'gewinn@example.org',
        'prize_contact' => '', 'prize_deadline' => '09.01.2027', 'prize_conditions' => '',
        'privacy_url' => 'https://bay-sec.de/dach/datenschutzerklaerung/', 'imprint_url' => 'https://bay-sec.de/dach/impressum/', 'referrer' => '1', 'intranet_hosts' => 'intranet.example.org',
        'admin_user' => 'admin', 'admin_pw' => 'Sehr-Geheimes-Passwort-2026', 'admin_pw2' => 'Sehr-Geheimes-Passwort-2026',
    ];
}
function setPreview(string $env, string $slug, bool $on): void
{
    $f = "$env/cyberadvent_app/data/tenants/$slug/config.php";
    $c = file_get_contents($f);
    $c = preg_replace("/('preview' => \[\s*'enabled' => )(true|false)/", '${1}' . ($on ? 'true' : 'false'), $c);
    $c = preg_replace("/'draw_delay' => \d+/", "'draw_delay' => 2", $c);   // Test: kurzer Countdown
    file_put_contents($f, $c);
    sleep(3); // OPcache prüft Zeitstempel nur alle 2 s (wie nach FTP-Upload)
}

try {
    echo "\n== Einrichtungsassistent ==\n";
    $r = req('GET', '/setup.php');
    check('Erster Aufruf erzeugt Setup-Schlüssel (nicht im Browser)', $r['s'] === 200 && str_contains($r['b'], 'SETUP-KEY.txt') && is_file("$env/cyberadvent_app/data/_platform/SETUP-KEY.txt"), $r['b']);
    preg_match('/([0-9A-Z]{5}(-[0-9A-Z]{5}){4})/', (string)file_get_contents("$env/cyberadvent_app/data/_platform/SETUP-KEY.txt"), $m);
    $setupKey = $m[1] ?? '';
    check('Schlüssel taucht nicht im HTML auf', !str_contains($r['b'], $setupKey));
    check('Keine Cookies im Setup', !preg_match('/^Set-Cookie/mi', $r['h']));
    $r = req('POST', '/setup.php', ['form' => ['access' => 'FALSCH-FALSCH-FALSCH-FALSCH-FALSC']]);
    check('Falscher Setup-Schlüssel abgelehnt', str_contains($r['b'], 'ungültig'));
    $r = req('POST', '/setup.php', ['form' => ['access' => strtolower($setupKey)]]);
    $tk = ticket($r['b']);
    check('Setup-Schlüssel akzeptiert (Betreiberübersicht)', str_contains($r['b'], 'Betreiberübersicht') && $tk !== '', $r['b']);
    $r = req('POST', '/setup.php', ['form' => ['ticket' => $tk . 'x', 'do' => 'wizard']]);
    check('Manipuliertes Ticket abgelehnt', $r['s'] === 403);
    $r = req('POST', '/setup.php', ['form' => ['ticket' => $tk, 'do' => 'wizard']]);
    check('Assistent zeigt 8 Schritte', substr_count($r['b'], 'class="step panel"') === 8, (string)substr_count($r['b'], 'class="step panel"'));

    $bad = req('POST', '/setup.php', ['form' => wizardForm($tk, ['slug' => '../evil', 'admin_pw2' => 'anders', 'l[en][imprint_url]' => 'javascript:alert(1)'])]);
    check('Assistent: Sprachauswahl mit 30 Sprachen und Sprachblöcken', substr_count($r['b'], 'name="langs[]"') === 30 && substr_count($r['b'], 'class="inner langblock') === 30 && str_contains($r['b'], 'value="cookie"'));
    check('Assistent: ungültige Impressum-Adresse je Sprache abgelehnt', str_contains($bad['b'], 'Muss mit https:// beginnen'));
    check('Path-Traversal im Verzeichnisnamen verhindert', str_contains($bad['b'], 'Ungültig oder reserviert') && !is_dir("$env/evil"));
    check('Passwortabgleich geprüft', str_contains($bad['b'], 'stimmen nicht überein'));
    $res = req('POST', '/setup.php', ['form' => wizardForm($tk, ['logo_left' => new CURLFile(__DIR__ . '/fixtures/logo-ok.svg', 'image/svg+xml', 'logo.svg'), 'logo_right' => new CURLFile(__DIR__ . '/fixtures/logo-evil.svg', 'image/svg+xml', 'evil.svg')])]);
    check('Institution A angelegt', str_contains($res['b'], 'Installation abgeschlossen'), $res['b']);
    check('Installationstest bestanden', str_contains($res['b'], 'Installationstest bestanden'));
    check('Sicheres SVG übernommen', is_file("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/images/logo_left.svg"));
    check('SVG mit Skript abgelehnt', !is_file("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/images/logo_right.svg") && str_contains($res['b'], 'nicht erlaubte'));
    $dup = req('POST', '/setup.php', ['form' => wizardForm($tk)]);
    check('Doppelter Verzeichnisname abgelehnt', str_contains($dup['b'], 'bereits vergeben'));
    $inv = req('POST', '/setup.php', ['form' => ['ticket' => $tk, 'do' => 'invite', 'label' => 'LRA Rosenheim', 'days' => '7']]);
    preg_match('/(INV(-[0-9A-Z]{4}){4})/', $inv['b'], $m);
    $invite = $m[1] ?? '';
    check('Einladungscode erzeugt', $invite !== '');
    $r = req('POST', '/setup.php', ['form' => ['access' => $invite]]);
    $tkB = ticket($r['b']);
    check('Einladung führt direkt in den Assistenten (keine Betreiberrechte)', str_contains($r['b'], 'Neue Institution einrichten') && !str_contains($r['b'], 'Betreiberübersicht'));
    $res = req('POST', '/setup.php', ['form' => wizardForm($tkB, ['slug' => 'landratsamt_rosenheim', 'inst_name' => 'Landratsamt Rosenheim', 'prize_enabled' => '0', 'admin_pw' => 'Anderes-Passwort-Rosenheim', 'admin_pw2' => 'Anderes-Passwort-Rosenheim'])]);
    check('Institution B per Einladung angelegt', str_contains($res['b'], 'Installation abgeschlossen'), $res['b']);
    $r = req('POST', '/setup.php', ['form' => ['access' => $invite]]);
    check('Einladung nur einmal verwendbar', str_contains($r['b'], 'ungültig'));

    $reg = json_decode(file_get_contents("$env/cyberadvent_app/data/_platform/tenants.json"), true);
    $A = '/landratsamt_traunstein/'; $B = '/landratsamt_rosenheim/';
    $admA = $A . $reg['landratsamt_traunstein']['admin_path'] . '/';
    $admB = $B . $reg['landratsamt_rosenheim']['admin_path'] . '/';
    $authA = 'admin:Sehr-Geheimes-Passwort-2026';
    $stub = file_get_contents("$env/public_html/landratsamt_traunstein/index.php");
    check('Einstiegsdatei ist winzig und bindet zentralen Kern ein', strlen($stub) < 600 && str_contains($stub, 'core.php'));
    check('secret.php enthält Passwort-Hash, kein Klartext', !str_contains(file_get_contents("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/secret.php"), 'Sehr-Geheimes'));
    $cfgTxt = file_get_contents("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/config.php");
    check('Konfiguration kommentiert und Vorschau standardmäßig aus', str_contains($cfgTxt, 'GESCHÜTZTER VORSCHAUMODUS') && preg_match("/'preview' => \[\s*'enabled' => false/", $cfgTxt) === 1);
    check('Platzhalter in Regeln ersetzt (rules/v1.json, Sprache de)', str_contains(json_decode(file_get_contents("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/rules/v1.json"), true)['de'] ?? '', 'Landratsamt Traunstein – Kontakt: Max Muster'));
    $rj = json_decode(file_get_contents("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/rules/v1.json"), true);
    check('Teilnahmebedingungen je Sprache aus dem Assistenten (en mit Datum im englischen Format)', str_contains($rj['en'] ?? '', 'Landratsamt Traunstein – contact: Max Muster') && !str_contains($rj['en'] ?? '', '[Start]'));
    $cfgArr = include "$env/cyberadvent_app/data/tenants/landratsamt_traunstein/config.php";
    check('Assistent: aktivierte Sprachen de+en, Basis de, Standard en', $cfgArr['languages']['enabled'] === ['de', 'en'] && $cfgArr['languages']['base'] === 'de' && $cfgArr['languages']['default'] === 'en');
    check('Assistent: Texte & Rechtslinks je Sprache gespeichert', ($cfgArr['texts']['en']['title'] ?? '') === 'Cyber Advent EN Setup' && ($cfgArr['texts']['en']['privacy_url'] ?? '') === 'https://example.org/en/privacy' && !isset($cfgArr['texts']['de']['privacy_url']));
    check('Gewinnkatalog mit erstem Gewinn angelegt', str_contains(file_get_contents("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/config.php"), "'p1'"));

    echo "\n== Öffentlicher Kalender ==\n";
    $r = req('GET', $A);
    check('Kalenderseite lädt direkt (ohne Startschritt)', $r['s'] === 200 && str_contains($r['b'], 'id="grid"') && !str_contains($r['b'], 'Teilnahme starten') && !str_contains($r['b'], 'Wiederherstellungsschl'));
    check('Kein Codearchiv mehr', !str_contains($r['b'], 'Codearchiv'));
    check('Content-Security-Policy gesetzt', preg_match("/Content-Security-Policy: default-src 'self'; script-src 'self'/i", $r['h']) === 1);
    check('Keine Cookies', !preg_match('/^Set-Cookie/mi', $r['h']));
    check('Keine externen Schriften/CDNs/Tracker', !preg_match('#(googleapis|gstatic|cdn\.|analytics|<script[^>]+src="https?://)#i', $r['b']));
    check('Footer-Links Datenschutz & Impressum', str_contains($r['b'], 'bay-sec.de/dach/datenschutzerklaerung') && str_contains($r['b'], 'bay-sec.de/dach/impressum'));
    $rEn = req('GET', $A . '?lang=en');
    check('Englische Seite: eigene Datenschutz-/Impressum-Links und Titel', str_contains($rEn['b'], 'https://example.org/en/privacy') && str_contains($rEn['b'], 'https://example.org/en/imprint') && !str_contains($rEn['b'], 'bay-sec.de/dach/impressum') && str_contains($rEn['b'], 'Cyber Advent EN Setup'));
    check('Keine Antworten/Erklärungen im HTML', !str_contains($r['b'], 'Künstlicher Zeitdruck ist ein klassischer Trick'));
    check('Hinweis „nur einmal angezeigt“ sichtbar', str_contains($r['b'], 'nie wieder angezeigt'));
    check('Noch keine Gewinnerliste', !str_contains($r['b'], 'id="wTitle"'));
    check('Gewinnspiel B ausgeblendet', str_contains(req('GET', $B)['b'], 'keine Verlosung vorgesehen'));

    echo "\n== Mehrsprachigkeit ==\n";
    $r = req('GET', $A, ['nolang' => 1]);
    check('Ohne Browsersprache: Englisch (Standard)', str_contains($r['b'], '<html lang="en"') && str_contains($r['b'], 'Welcome to the CyberAdvent challenge!'));
    $r = req('GET', $A, ['headers' => ['Accept-Language: fr-FR,fr;q=0.9']]);
    check('Nicht vorhandene Sprache (fr) → Fallback Englisch', str_contains($r['b'], '<html lang="en"'));
    $r = req('GET', $A, ['headers' => ['Accept-Language: fr-FR,de-AT;q=0.8,en;q=0.5']]);
    check('Browser-Präferenzliste: de-AT → Deutsch', str_contains($r['b'], '<html lang="de"') && str_contains($r['b'], 'Willkommen zur CyberAdvent-Challenge!'));
    $r = req('GET', $A . '?lang=en');
    check('Sprachwahl per Link (?lang=en) schlägt Browsersprache', str_contains($r['b'], '<html lang="en"') && str_contains($r['b'], 'hreflang="de"'));
    check('Ungültiger Sprachcode ignoriert', str_contains(req('GET', $A . '?lang=../x')['b'], '<html lang="de"'));
    check('Institutionstexte fallen auf Basissprache zurück (Hinweis/Kontakt)', str_contains(req('GET', $A . '?lang=en')['b'], 'Max Muster'));
    $o = api($A, 'state', ['lang' => 'en']);
    check('API-Fehlermeldungen übersetzt', api($A, 'open', ['day' => 1, 'lang' => 'en'])['j']['error'] === 'Patience! This item is not open yet.' && api($A, 'open', ['day' => 1, 'lang' => 'de'])['j']['error'] === 'Geduld! Dieses Türchen ist noch nicht geöffnet.');
    check('Theme-Dateien eingebunden', str_contains($r['b'], 'themes/advent.css') && str_contains($r['b'], 'themes/advent.js'));
    check('Asset-Pfadmanipulation → 404', req('GET', $A . '?asset=../../secret')['s'] === 404);
    $r = req('GET', $A . '?asset=logo_left');
    check('Logo mit Sandbox-CSP ausgeliefert', $r['s'] === 200 && str_contains($r['h'], 'sandbox'));

    echo "\n== Öffentliche API (Produktiv, echtes Datum) ==\n";
    check('Ohne X-CyberAdvent-Header abgelehnt (CSRF-Schutz)', req('POST', $A . '?api=state', ['json' => []])['s'] === 403);
    check('Fremder Origin abgelehnt', api($A, 'state', [], null, ['headers' => ['Origin: https://evil.example']])['s'] === 403);
    $st = api($A, 'state', []);
    check('Status ohne Inhalte', $st['s'] === 200 && count($st['j']['days']) === 24 && !str_contains($st['b'], 'question'));
    $today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
    $isBefore = $today < '2026-12-01';
    if ($isBefore) {
        check('Vor dem 1.12. alle Türchen gesperrt', count(array_filter($st['j']['days'], fn($d) => $d['st'] === 'locked')) === 24);
        $o = api($A, 'open', ['day' => 1]);
        check('Türchen 1 vor Dezember → 403', $o['s'] === 403 && ($o['j']['err'] ?? '') === 'locked');
        $o = api($A, 'answer', ['day' => 5, 'choice' => 2]);
        check('Manipulierte Antwort auf künftiges Türchen → kein Ticket', $o['s'] === 403 && !isset($o['j']['ticket']));
    }
    check('Ungültiger Tag → 400', api($A, 'open', ['day' => 25])['s'] === 400 && api($A, 'open', ['day' => '5'])['s'] === 400);
    check('Gefälschtes Ziehungsticket → 403', api($A, 'draw', ['ticket' => base64_encode('5|1|' . str_repeat('a', 24) . '|1') . '.' . str_repeat('0', 64)])['s'] === 403);

    echo "\n== Administrator-Dashboard ==\n";
    check('Ohne Anmeldung → 401 + Basic-Auth', ($r = req('GET', $admA))['s'] === 401 && str_contains($r['h'], 'WWW-Authenticate: Basic'));
    check('Falsches Passwort → 401', req('GET', $admA, ['auth' => 'admin:falsch'])['s'] === 401);
    check('Zugang von A gilt nicht für B', req('GET', $admB, ['auth' => $authA])['s'] === 401);
    $r = req('GET', $admA, ['auth' => $authA]);
    check('Dashboard lädt mit Kennzahlen', $r['s'] === 200 && str_contains($r['b'], 'Lose insgesamt') && str_contains($r['b'], 'Tagesstatistik'));
    check('Erfundener Admin-Pfad → kein Dashboard', !str_contains(req('GET', $A . 'intern-abc/', ['auth' => $authA])['b'], 'Lose insgesamt'));
    check('Vorschau deaktiviert → Hinweis', str_contains(req('GET', $admA . '?p=preview', ['auth' => $authA])['b'], 'Vorschaumodus ist deaktiviert'));
    check('Vorschau-API deaktiviert → 403', api($admA, 'state', [], null, ['admin' => 1, 'auth' => $authA])['s'] === 403);
    check('Einstellungen ohne CSRF-Token → 403', req('POST', $admA . '?p=settings', ['auth' => $authA, 'form' => ['title' => 'x']])['s'] === 403);

    echo "\n== Geschützter Vorschaumodus: Losziehung ==\n";
    setPreview($env, 'landratsamt_traunstein', true);
    $r = req('GET', $admA . '?p=preview', ['auth' => $authA]);
    check('Vorschau mit Anmeldung erreichbar + Testbanner', $r['s'] === 200 && str_contains($r['b'], 'TESTMODUS – Vorschau / Keine gültigen Gewinnspiellose'));
    preg_match('/"csrf":"([^"]+)"/', $r['b'], $m);
    $csrf = $m[1] ?? '';
    check('Vorschau ohne Anmeldung → 401', req('GET', $admA . '?p=preview')['s'] === 401);
    check('Öffentlicher URL-Parameter ?preview=1 wirkungslos', !str_contains(req('GET', $A . '?preview=1')['b'], 'TESTMODUS'));
    $pa = ['admin' => 1, 'auth' => $authA];
    $pac = $pa + ['headers' => ['X-CA-CSRF: ' . $csrf]];
    check('Vorschau-Werkzeug ohne CSRF → 403', api($admA, 'preview_all', ['on' => true], null, $pa)['s'] === 403);
    check('Alle 24 Türchen freischalten', api($admA, 'preview_all', ['on' => true], null, $pac)['s'] === 200);
    $s = api($admA, 'state', [], null, $pa);
    check('unlock_all: alle 24 spielbar', count(array_filter($s['j']['days'], fn($d) => $d['st'] === 'today')) === 24);
    $o = api($admA, 'open', ['day' => 2], null, $pa);
    check('Inhalt ohne richtige Antwort und Erklärung', $o['s'] === 200 && !isset($o['j']['content']['explanation']) && !str_contains($o['b'], '"correct"') && count($o['j']['content']['options']) === 3);
    $w = api($admA, 'answer', ['day' => 2, 'choice' => 0], null, $pa);
    check('Falsche Antwort → kein Ticket', $w['j']['correct'] === false && !isset($w['j']['ticket']));
    $c = api($admA, 'answer', ['day' => 2, 'choice' => 2], null, $pa);
    $ticket = $c['j']['ticket'] ?? '';
    check('Richtige Antwort → Ziehungsticket + Countdown', $ticket !== '' && ($c['j']['delay'] ?? 0) === 2 && isset($c['j']['explanation']), $c['b']);
    $d0 = api($admA, 'draw', ['ticket' => $ticket], null, $pa);
    check('Ziehung vor Ablauf des Countdowns abgelehnt (serverseitig)', $d0['s'] === 409 && ($d0['j']['err'] ?? '') === 'too_early');
    check('Testticket im öffentlichen Kalender ungültig', api($A, 'draw', ['ticket' => $ticket])['s'] === 403);
    usleep(2100000);
    $d = api($admA, 'draw', ['ticket' => $ticket, 'ref' => 'intranet.example.org'], null, $pa);
    $los = $d['j'] ?? [];
    check('Los gezogen: TEST-L02-XXXX-XXXX', preg_match('/^TEST-L02-\d{4}-\d{4}$/', $los['nr'] ?? '') === 1, $d['b']);
    check('Prüfziffer 6 Ziffern + Ziehungszeit mit Sekunden', preg_match('/^\d{6}$/', $los['check'] ?? '') === 1 && preg_match('/^\d{2}\.\d{2}\.\d{4}, \d{2}:\d{2}:\d{2} Uhr$/', $los['time'] ?? '') === 1);
    check('Ausgabestelle aus Einstellungen', str_contains($los['pickup'] ?? '', 'gewinn@example.org'));
    $d2 = api($admA, 'draw', ['ticket' => $ticket], null, $pa);
    check('Ticket nur einmal verwendbar (kein zweites Los)', $d2['s'] === 409 && ($d2['j']['err'] ?? '') === 'used');
    $parts = explode('.', $ticket);
    $forged = rtrim(strtr(base64_encode(str_replace('2|', '3|', base64_decode(strtr($parts[0], '-_', '+/')))), '+/', '-_'), '=') . '.' . $parts[1];
    check('Manipuliertes Ticket (anderer Tag) → 403', api($admA, 'draw', ['ticket' => $forged], null, $pa)['s'] === 403);
    // 10 parallele Ziehungen mit demselben Ticket
    $t2 = api($admA, 'answer', ['day' => 6, 'choice' => 0], null, $pa)['j']['ticket'] ?? '';
    usleep(2100000);
    $mh = curl_multi_init(); $hs = [];
    for ($i = 0; $i < 10; $i++) {
        $ch = curl_init($base . $admA . '?p=api&a=draw');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_USERPWD => $authA, CURLOPT_POSTFIELDS => json_encode(['ticket' => $t2]), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CyberAdvent: 1']]);
        curl_multi_add_handle($mh, $ch); $hs[] = $ch;
    }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh); } while ($run);
    $ok = 0;
    foreach ($hs as $ch) { $j = json_decode((string)curl_multi_getcontent($ch), true); if (!empty($j['nr'])) { $ok++; } }
    check('10 parallele Ziehungen mit einem Ticket → genau 1 Los', $ok === 1, (string)$ok);
    $files = glob("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/test/lose/*/*.json");
    check('Genau 2 Losdateien im Testspeicher', count($files) === 2, (string)count($files));
    $rec = json_decode(file_get_contents(glob("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/test/lose/02/*.json")[0]), true);
    check('Losdatei: Prüfziffer, Ziehungszeit, Regelversion, Herkunft', $rec['check'] === $los['check'] && $rec['rules_v'] === 1 && $rec['ref'] === 'intranet:intranet.example.org');
    check('Keine Losdaten im öffentlichen Speicher', !is_dir("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/prod/lose"));
    // simuliertes Datum
    api($admA, 'preview_all', ['on' => false], null, $pac);
    api($admA, 'preview_date', ['date' => '2026-12-10'], null, $pac);
    $s = api($admA, 'state', [], null, $pa);
    $byDay = array_column($s['j']['days'], 'st', 'd');
    check('Simuliertes Datum 10.12.: Tag 10 heute, 11 gesperrt, 9 vergangen', $s['j']['clock']['simulated'] && $byDay[10] === 'today' && $byDay[11] === 'locked' && $byDay[9] === 'past', json_encode($byDay));
    $o = api($admA, 'open', ['day' => 9], null, $pa);
    check('Vergangenes Türchen: Nachlesen mit Erklärung', $o['s'] === 200 && $o['j']['mode'] === 'past' && isset($o['j']['content']['explanation']));
    check('Vergangenes Türchen: kein Los', api($admA, 'answer', ['day' => 9, 'choice' => 1], null, $pa)['s'] === 403);
    check('Zukünftiges Türchen gesperrt', api($admA, 'open', ['day' => 11], null, $pa)['s'] === 403);
    check('Ungültiges Datum abgelehnt', api($admA, 'preview_date', ['date' => '2026-13-45'], null, $pac)['s'] === 400);
    if ($isBefore) { check('Öffentliche API trotz Vorschau weiter gesperrt', api($A, 'open', ['day' => 10])['s'] === 403); }

    echo "\n== Lose, Gewinner, Abholung ==\n";
    $lp = req('GET', $admA . '?p=lose&store=test', ['auth' => $authA]);
    preg_match('/name="csrf" value="([^"]+)"/', $lp['b'], $m);
    $fcsrf = html_entity_decode($m[1] ?? '');
    check('Backend zeigt Losnummer, Prüfziffer und Ziehungszeit (ms)', str_contains($lp['b'], $los['nr']) && str_contains($lp['b'], $los['check']) && preg_match('/\d{2}:\d{2}:\d{2}\.\d{3}/', $lp['b']) === 1);
    $rp = req('GET', $admA . '?p=lose&store=test&random=1', ['auth' => $authA]);
    check('Zufallsvorschlag wählt 1 Los vor', substr_count($rp['b'], 'name="sel[]"') === 1 && str_contains($rp['b'], ' checked>'));
    $r = req('POST', $admA . '?p=lose&store=test', ['auth' => $authA, 'form' => ['csrf' => $fcsrf, 'do' => 'won', 'sel[]' => $los['nr'], 'prize' => '']]);
    check('Gewinner ohne Gewinntext abgelehnt', str_contains($r['b'], 'was gewonnen wurde'));
    $r = req('POST', $admA . '?p=lose&store=test', ['auth' => $authA, 'form' => ['csrf' => $fcsrf, 'do' => 'won', 'sel[]' => $los['nr'], 'prize' => 'Apple iPhone <b>16</b>']]);
    check('Los als ausgewählt markiert', str_contains($r['b'], '1 Los(e) als ausgewählt markiert'));
    $pvCal = req('GET', $admA . '?p=preview', ['auth' => $authA]);
    check('Kalenderseite: nur Hinweiskarte „1 Lose … ausgewählt“ mit Link, keine Liste', str_contains($pvCal['b'], '1 Lose wurden bereits ausgewählt') && str_contains($pvCal['b'], 'href="?view=winners&amp;p=preview"') && !str_contains($pvCal['b'], $los['nr']) && !str_contains($pvCal['b'], 'class="faq"'));
    check('Kalenderseite: Link zur Infoseite statt eingebetteter FAQ/Regeln', str_contains($pvCal['b'], 'href="?view=info&amp;p=preview"') && !str_contains($pvCal['b'], 'id="rules"'));
    $pv = req('GET', $admA . '?p=preview&view=winners', ['auth' => $authA]);
    check('Seite „Ausgewählte Lose“: Losnummer + Gewinn, Zurück-Link, kein Kalender', str_contains($pv['b'], 'Ausgewählte Lose') && str_contains($pv['b'], 'aria-current="page"') && str_contains($pv['b'], 'Zurück zum Kalender') && !str_contains($pv['b'], 'id="grid"') && str_contains($pv['b'], 'href="?p=preview"'));
    check('Startseite (Vorschau): „Ausgewählte Lose“ mit Losnummer + Gewinn', str_contains($pv['b'], 'Ausgewählte Lose') && str_contains($pv['b'], $los['nr']) && str_contains($pv['b'], '(Apple iPhone &lt;b&gt;16&lt;/b&gt;)'));
    check('Hinweis: kontaktieren, um Los zu verifizieren und ggf. abzuholen (nicht „gewonnen“)', str_contains($pv['b'], 'kontaktieren Sie bitte') && str_contains($pv['b'], 'verifizieren') && str_contains($pv['b'], 'gewinn@example.org') && !str_contains($pv['b'], 'haben gewonnen'));
    check('Gewinnerliste englisch', str_contains(req('GET', $admA . '?p=preview&lang=en', ['auth' => $authA])['b'], 'Selected tickets'));
    check('Öffentlich KEINE Prüfziffer/Ziehungszeit', !str_contains($pv['b'], $los['check']) && !str_contains(file_get_contents("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/test/winners.json"), $los['check']));
    check('Testgewinner nicht im öffentlichen Kalender', !str_contains(req('GET', $A)['b'], 'id="wTitle"'));
    $pk = ['auth' => $authA];
    $r = req('POST', $admA . '?p=pickup&store=test', $pk + ['form' => ['csrf' => $fcsrf, 'do' => 'check', 'nr' => $los['nr'], 'check' => '000000', 'time' => '']]);
    check('Abholung: falsche Prüfziffer erkannt', str_contains($r['b'], '❌ stimmt nicht') && !str_contains($r['b'], 'Als abgeholt markieren'));
    $r = req('POST', $admA . '?p=pickup&store=test', $pk + ['form' => ['csrf' => $fcsrf, 'do' => 'check', 'nr' => strtolower(str_replace('-', ' ', $los['nr'])), 'check' => $los['check'], 'time' => '01.01.2020, 00:00:00']]);
    check('Abholung: abweichende Ziehungszeit erkannt', str_contains($r['b'], '❌ weicht ab') && str_contains($r['b'], 'nicht vollständig bestanden'));
    $r = req('POST', $admA . '?p=pickup&store=test', $pk + ['form' => ['csrf' => $fcsrf, 'do' => 'check', 'nr' => $los['nr'], 'check' => $los['check'], 'time' => str_replace(' Uhr', '', $los['time'])]]);
    check('Abholung: alles korrekt → Gewinn darf ausgegeben werden', str_contains($r['b'], 'Ausgewähltes Los verifiziert') && str_contains($r['b'], 'Als abgeholt markieren'));
    $r = req('POST', $admA . '?p=pickup&store=test', $pk + ['form' => ['csrf' => $fcsrf, 'do' => 'collect', 'nr' => $los['nr'], 'check' => $los['check'], 'time' => '']]);
    check('Als abgeholt markiert', str_contains($r['b'], 'Gewinn wurde abgeholt'));
    check('Hauptseite zeigt „abgeholt“', str_contains(req('GET', $admA . '?p=preview&view=winners', ['auth' => $authA])['b'], '✓ abgeholt'));
    $r = req('POST', $admA . '?p=pickup', $pk + ['form' => ['csrf' => $fcsrf, 'do' => 'check', 'nr' => $los['nr'], 'check' => $los['check']]]);
    check('Testlos in Produktivprüfung ungültig', str_contains($r['b'], 'TESTLOS aus dem Vorschaumodus'));
    $r = req('POST', $admA . '?p=pickup&store=test', $pk + ['form' => ['csrf' => $fcsrf, 'do' => 'check', 'nr' => 'TEST-L02-0000-0000', 'check' => '123456']]);
    check('Erfundene Losnummer nicht gefunden', str_contains($r['b'], 'Losnummer nicht gefunden'));
    $csv = req('GET', $admA . '?p=export&store=test', ['auth' => $authA]);
    check('CSV-Export mit Prüfziffer', $csv['s'] === 200 && str_contains($csv['h'], 'text/csv') && str_contains($csv['b'], $los['check']) && substr_count($csv['b'], 'TEST-L') === 2);
    $dash = req('GET', $admA . '?store=test', ['auth' => $authA]);
    preg_match('/<div class="v">(\d+)<\/div><div class="l">Lose insgesamt/', $dash['b'], $m);
    check('Teststatistik: 2 Lose', ($m[1] ?? '') === '2');
    preg_match('/<div class="v">(\d+)<\/div><div class="l">Lose insgesamt/', req('GET', $admA, ['auth' => $authA])['b'], $m);
    check('Produktivstatistik ohne Testlose', ($m[1] ?? '') === '0');
    $ev = req('GET', $admA . '?p=events&store=test', ['auth' => $authA]);
    check('Ereignisse mit Millisekunden und Typen', preg_match('/\d{2}:\d{2}:\d{2}\.\d{3}/', $ev['b']) === 1 && str_contains($ev['b'], 'Los gezogen') && str_contains($ev['b'], 'Gewinn abgeholt') && str_contains($ev['b'], 'Antwort falsch'));
    @unlink("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/test/winners.json");
    req('POST', $admA . '?p=maint&store=test', ['auth' => $authA, 'form' => ['csrf' => $fcsrf, 'do' => 'winners']]);
    check('Gewinnerliste aus Losdateien neu aufbaubar', str_contains((string)@file_get_contents("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/test/winners.json"), $los['nr']));

    echo "\n== Einstellungen: Texte je Sprache, Katalog, XSS, Versionierung ==\n";
    $formOf = function (string $html, string $which): array {
        $dom = new DOMDocument(); @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $out = [];
        foreach ($dom->getElementsByTagName('form') as $fm) {
            $isIt = false;
            foreach ($fm->getElementsByTagName('input') as $in) { if ($in->getAttribute('name') === 'form' && $in->getAttribute('value') === $which) { $isIt = true; } }
            if (!$isIt) { continue; }
            foreach ($fm->getElementsByTagName('input') as $in) {
                $n = $in->getAttribute('name'); $ty = $in->getAttribute('type');
                if ($n === '' || $ty === 'file' || str_ends_with($n, '[]')) { continue; }
                if ($ty === 'checkbox') { if ($in->hasAttribute('checked')) { $out[$n] = '1'; } continue; }
                $out[$n] = $in->getAttribute('value');
            }
            foreach ($fm->getElementsByTagName('textarea') as $ta) { $out[$ta->getAttribute('name')] = $ta->textContent; }
            foreach ($fm->getElementsByTagName('select') as $se) { foreach ($se->getElementsByTagName('option') as $op) { if ($op->hasAttribute('selected')) { $out[$se->getAttribute('name')] = $op->getAttribute('value'); } } }
        }
        return $out;
    };
    $sp = req('GET', $admA . '?p=settings&tl=de', ['auth' => $authA]);
    $form = $formOf($sp['b'], 'texts');
    $form['t_title'] = '<script>alert(1)</script> Titel';
    $form['rules'] = ($form['rules'] ?? '') . "\nNeue Regel";
    $form['newcat[0]'] = 'Gutschein';
    $r = req('POST', $admA . '?p=settings&tl=de', ['auth' => $authA, 'form' => $form]);
    check('Texte (de) gespeichert + Regeln als v2 + Katalogeintrag', str_contains($r['b'], 'Gespeichert') && is_file("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/rules/v2.json") && str_contains(file_get_contents("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/config.php"), 'Gutschein'), substr(strip_tags($r['b']), 0, 300));
    $pg = req('GET', $A);
    check('XSS im Titel wird escaped', !str_contains($pg['b'], '<script>alert(1)</script>') && str_contains($pg['b'], '&lt;script&gt;'));
    $pgi = req('GET', $A . '?view=info');
    check('Infoseite zeigt Regelversion 2 (eigene Seite, Anker #rules)', str_contains($pgi['b'], 'Version 2') && str_contains($pgi['b'], 'Neue Regel') && str_contains($pgi['b'], 'id="rules"') && !str_contains($pgi['b'], 'id="grid"'));
    check('Footer-Link „Teilnahmebedingungen“ führt zur Infoseite', str_contains($pg['b'], 'href="?view=info#rules"'));
    check('Unbekannte Unterseite → Kalender', str_contains(req('GET', $A . '?view=../x')['b'], 'id="grid"'));
    check('Sprachwechsel bleibt auf der Unterseite', str_contains($pgi['b'], 'href="?view=info&amp;lang=en"'));
    $sp = req('GET', $admA . '?p=settings&tl=en', ['auth' => $authA]);
    $form = $formOf($sp['b'], 'texts');
    $form['t_title'] = 'Cyber Advent English Title';
    $form['t_imprint_url'] = 'https://example.org/en/imprint-2';
    foreach ($form as $k => $v) { if (str_starts_with($k, 'cat[')) { $form[$k] = 'Gift voucher EN'; } }
    req('POST', $admA . '?p=settings&tl=en', ['auth' => $authA, 'form' => $form]);
    check('Englischer Titel nur auf englischer Seite', str_contains(req('GET', $A . '?lang=en')['b'], 'Cyber Advent English Title') && !str_contains(req('GET', $A)['b'], 'Cyber Advent English Title'));
    check('Einstellungen: Impressum je Sprache änderbar', str_contains(req('GET', $A . '?lang=en')['b'], 'https://example.org/en/imprint-2') && !str_contains(req('GET', $A . '?lang=de')['b'], 'imprint-2'));
    $bad2 = $form; $bad2['t_privacy_url'] = 'http://unsicher.example.org';
    check('Einstellungen: Datenschutz-Link je Sprache muss https sein', str_contains(req('POST', $admA . '?p=settings&tl=en', ['auth' => $authA, 'form' => $bad2])['b'], 'müssen mit https:// beginnen'));
    check('Englische Regeln aus dem Assistenten bleiben bei neuer deutscher Version erhalten', str_contains(req('GET', $A . '?view=info&lang=en')['b'], 'contact: Max Muster') && !str_contains(req('GET', $A . '?view=info&lang=en')['b'], 'Neue Regel'));
    check('Änderung im Protokoll', str_contains(req('GET', $admA . '?p=log', ['auth' => $authA])['b'], 'rules_version'));
    $gen = $formOf(req('GET', $admA . '?p=settings', ['auth' => $authA])['b'], 'general');
    $gen['items'] = '12';
    $r = req('POST', $admA . '?p=settings', ['auth' => $authA, 'form' => $gen]);
    check('Allgemeine Einstellungen gespeichert (12 Elemente)', str_contains($r['b'], 'Gespeichert'), substr(strip_tags($r['b']), 0, 300));
    check('Allgemeine Einstellungen enthalten keine Design-Felder mehr (Verweis auf Seite „Design“)', !str_contains($r['b'], 'name="theme"') && str_contains($r['b'], 'href="?p=design"'));
    $desPg = req('GET', $admA . '?p=design', ['auth' => $authA]);
    $des = $formOf($desPg['b'], 'design');
    check('Seite „Design“: Theme, Form, Farben, 3 Logos, Größen, Los-Hintergrund', isset($des['theme'], $des['shape'], $des['color_main'], $des['logo_size'], $des['logo_size_footer'], $des['los_logo_mm'], $des['los_bg_mode']) && substr_count($desPg['b'], 'type="file"') === 3 && str_contains($desPg['b'], '🎨 Design'));
    $des['theme'] = 'easter'; $des['shape'] = 'egg';
    $r = req('POST', $admA . '?p=design', ['auth' => $authA, 'form' => $des]);
    check('Design gespeichert (Theme easter, Form Ei)', str_contains($r['b'], 'Gespeichert'), substr(strip_tags($r['b']), 0, 300));
    $st = api($A, 'state', []);
    $pg = req('GET', $A);
    check('Nur noch 12 Elemente + Ostern-Theme + Eiform', count($st['j']['days']) === 12 && str_contains($pg['b'], 'themes/easter.js') && str_contains($pg['b'], 'shape-egg'));
    check('Element 13 existiert nicht mehr', api($A, 'open', ['day' => 13])['s'] === 400);
    $des['theme'] = 'fortune'; $des['shape'] = 'cookie';
    req('POST', $admA . '?p=design', ['auth' => $authA, 'form' => $des]);
    $pg = req('GET', $A);
    check('Glückskeks-Form + Theme fortune wählbar', str_contains($pg['b'], 'themes/fortune.js') && str_contains($pg['b'], 'shape-cookie'));
    check('Theme-Auswahl: „Klassisch“ zuerst, mit Anzeigenamen', (bool)preg_match('/<select name="theme">\s*<option value="classic"[^>]*>Klassisch/', $desPg['b']) && str_contains($desPg['b'], 'Advent modern'));
    $des['theme'] = 'classic'; $des['shape'] = 'rounded';
    req('POST', $admA . '?p=design', ['auth' => $authA, 'form' => $des]);
    $pg = req('GET', $A);
    $ccss = (string)file_get_contents("$env/public_html/ca-assets/themes/classic.css");
    check('Klassisches Design (wie 2.0.0) wählbar: Georgia-Titel (lokale Gelasio-Ersatzschrift), keine externen Quellen', str_contains($pg['b'], 'themes/classic.css') && str_contains($pg['b'], 'theme-classic') && str_contains($ccss, '"Georgia"') && str_contains($ccss, '"Georgia","CA Gelasio"') && req('GET', '/ca-assets/fonts/gelasio-latin-700-normal.woff2', ['nolang' => true])['s'] === 200 && !preg_match('#https?://#', $ccss) && !preg_match('#https?://(?!example)[^"\']*\.(woff2?|css)#', $pg['b']));
    $pf = "$env/cyberadvent_app/data/_platform/platform.json"; $pj = file_get_contents($pf);
    file_put_contents($pf, json_encode(['public_dir' => '/gibt/es/nicht'] + json_decode($pj, true)));
    $setPg = req('GET', $admA . '?p=design', ['auth' => $authA]);
    check('Theme-Liste auch bei falschem public_dir (z. B. nach Domainumzug) vollständig', str_contains($setPg['b'], 'value="fortune"') && str_contains($setPg['b'], 'value="classic"'));
    file_put_contents($pf, $pj);
    // Logogrößen, Los-Hintergrund, Footer-Logo
    $des['logo_size'] = '64'; $des['logo_size_footer'] = '90'; $des['los_logo_mm'] = '22'; $des['los_bg_mode'] = 'custom'; $des['los_bg'] = '#123456';
    $r = req('POST', $admA . '?p=design', ['auth' => $authA, 'form' => $des + ['logo_footer' => new CURLFile(__DIR__ . '/fixtures/logo-ok.svg', 'image/svg+xml', 'f.svg')]]);
    check('Design: Größen, eigene Los-Farbe und Footer-Logo gespeichert', str_contains($r['b'], 'logo_footer') && str_contains($r['b'], 'Gespeichert'), substr(strip_tags($r['b']), 0, 300));
    $pg = req('GET', $A);
    preg_match('#<script type="application/json" id="ca-config">(.*?)</script>#s', $pg['b'], $cm);
    $ccfg = json_decode(html_entity_decode($cm[1] ?? '{}'), true) ?: json_decode($cm[1] ?? '{}', true);
    check('Seite: Logohöhen als CSS-Variablen, Footer-Logo sichtbar', str_contains($pg['b'], '--logo-h:64px') && str_contains($pg['b'], '--logo-foot-h:90px') && str_contains($pg['b'], 'class="logo-foot"') && str_contains($pg['b'], '?asset=logo_footer'));
    check('Los-Einstellungen an die Seite übergeben (Farbe, Schriftfarbe, mm)', ($ccfg['los']['bg'] ?? '') === '#123456' && ($ccfg['los']['fg'] ?? '') === '#fff3c4' && ($ccfg['los']['mm'] ?? 0) === 22);
    check('Footer-Logo wird ausgeliefert', req('GET', $A . '?asset=logo_footer')['s'] === 200);
    $bad = $des; $bad['logo_size'] = '500';
    check('Ungültige Logogröße abgelehnt', str_contains(req('POST', $admA . '?p=design', ['auth' => $authA, 'form' => $bad])['b'], 'zwischen 20 und 160'));
    $bad = $des; $bad['color_main'] = 'red;}body{x';
    check('Ungültige Farbe abgelehnt', str_contains(req('POST', $admA . '?p=design', ['auth' => $authA, 'form' => $bad])['b'], 'Ungültige Farbe'));
    $des['los_bg_mode'] = 'main'; $des['logo_footer_remove'] = '1';
    req('POST', $admA . '?p=design', ['auth' => $authA, 'form' => $des]);
    $pg = req('GET', $A);
    check('Footer-Logo entfernbar; Los-Farbe wieder = Hauptfarbe', !str_contains($pg['b'], 'class="logo-foot"') && str_contains($pg['b'], '"bg":"' . $des['color_main'] . '"'), substr($pg['b'], strpos($pg['b'], '"los"') ?: 0, 80));
    unset($des['logo_footer_remove']);
    $gen['items'] = '99';
    check('Mehr Elemente als Inhalte in der Sprachdatei → abgelehnt', str_contains(req('POST', $admA . '?p=settings', ['auth' => $authA, 'form' => $gen])['b'], 'zwischen 1 und 24'));
    $gen['items'] = '24';
    req('POST', $admA . '?p=settings', ['auth' => $authA, 'form' => $gen]);
    // Gerätemerker-Anzahl und FAQ-Schalter
    check('Einstellungen: Gerätemerker als Anzahl + FAQ-Schalter vorhanden', isset($gen['device_marker_max'], $gen['faq_enabled'], $gen['faq_fair']) && $gen['device_marker_max'] === '1');
    $g2 = $gen; $g2['device_marker_max'] = '3'; unset($g2['faq_fair'], $g2['faq_who']);
    $r = req('POST', $admA . '?p=settings', ['auth' => $authA, 'form' => $g2]);
    check('Gerätemerker 3 + zwei FAQ-Punkte aus gespeichert', str_contains($r['b'], 'Gespeichert'), substr(strip_tags($r['b']), 0, 300));
    check('Seite erhält marker_max 3', str_contains(req('GET', $A)['b'], '"marker_max":3'));
    $inf = req('GET', $A . '?view=info');
    preg_match_all('#<summary>(.*?)</summary>#', $inf['b'], $mm); $sums = $mm[1] ?? [];
    check('Infoseite: ausgeblendete FAQ-Punkte fehlen, andere und Teilnahmebedingungen bleiben', !in_array('Welche Fair-Play-Regeln gelten?', $sums, true) && !in_array('Wer darf teilnehmen?', $sums, true) && in_array('Wie funktioniert das Spiel?', $sums, true) && str_contains($inf['b'], 'id="rules"'), implode(' | ', $sums));
    $g3 = $g2; unset($g3['faq_enabled']); $g3['device_marker_max'] = '0';
    req('POST', $admA . '?p=settings', ['auth' => $authA, 'form' => $g3]);
    $inf = req('GET', $A . '?view=info');
    check('FAQ-Gesamtschalter aus: keine Fragen & Antworten, Teilnahmebedingungen weiter sichtbar', !str_contains($inf['b'], 'class="faq"') && str_contains($inf['b'], 'id="rules"') && str_contains($inf['b'], 'Spiel- und Teilnahmebedingungen'));
    check('Gerätemerker 0 = aus (Datenschutz-FAQ ohne Merker-Hinweis)', str_contains(req('GET', $A)['b'], '"marker_max":0'));
    $bad = $gen; $bad['device_marker_max'] = '999';
    req('POST', $admA . '?p=settings', ['auth' => $authA, 'form' => $bad]);
    check('Zu große Anzahl wird auf 20 begrenzt', str_contains(req('GET', $A)['b'], '"marker_max":20'));
    req('POST', $admA . '?p=settings', ['auth' => $authA, 'form' => $gen]);
    $des['theme'] = '../x';
    check('Unbekanntes Theme abgelehnt', str_contains(req('POST', $admA . '?p=design', ['auth' => $authA, 'form' => $des])['b'], 'Unbekanntes Theme'));
    $des['theme'] = 'advent';
    req('POST', $admA . '?p=design', ['auth' => $authA, 'form' => $des]);

    echo "\n== Inhalte (JSON) bearbeiten ==\n";
    $ovf = "$env/cyberadvent_app/data/tenants/landratsamt_traunstein/lang/de.json";
    $cp = req('GET', $admA . '?p=content&lang=de', ['auth' => $authA]);
    preg_match('/name="csrf" value="([^"]+)"/', $cp['b'], $m); $ccsrf = html_entity_decode($m[1] ?? '');
    $dom = new DOMDocument(); @$dom->loadHTML('<?xml encoding="utf-8"?>' . $cp['b']);
    $jsonTxt = ''; foreach ($dom->getElementsByTagName('textarea') as $ta) { if ($ta->getAttribute('name') === 'json') { $jsonTxt = $ta->textContent; } }
    $J = json_decode($jsonTxt, true);
    check('Editor zeigt wirksamen Inhalt (Deutsch) als gültiges JSON', is_array($J) && ($J['items'][0]['title'] ?? '') === 'KI in der Verwaltung' && isset($J['ui']['nav_info']));
    $post = fn(array $f) => req('POST', $admA . '?p=content&lang=de', ['auth' => $authA, 'form' => $f + ['csrf' => $ccsrf]]);
    check('Kaputtes JSON abgelehnt, nichts gespeichert', str_contains($post(['act' => 'save', 'json' => '{"ui": {"nav_info": "x",}}'])['b'], 'Kein gültiges JSON') && !is_file($ovf));
    $J2 = $J; $J2['ui']['hackme'] = 'x';
    check('Unbekannter Schlüssel abgelehnt', str_contains($post(['act' => 'save', 'json' => json_encode($J2)])['b'], 'unbekannter Schlüssel'));
    $J2 = $J; $J2['items'][1]['correct'] = 7;
    check('Ungültiger Antwort-Index abgelehnt', str_contains($post(['act' => 'save', 'json' => json_encode($J2)])['b'], 'correct&quot; = 7'));
    $J2 = $J; $J2['items'][1]['evil'] = '<?php system("id"); ?>';
    check('Unbekanntes Feld in Frage abgelehnt', str_contains($post(['act' => 'save', 'json' => json_encode($J2)])['b'], 'unbekanntes Feld'));
    $J2 = $J; array_splice($J2['items'], 5);
    check('Zu wenige Fragen abgelehnt', str_contains($post(['act' => 'save', 'json' => json_encode($J2)])['b'], 'konfiguriert sind 24'));
    check('„Nur prüfen“ speichert nicht', str_contains($post(['act' => 'check', 'json' => $jsonTxt])['b'], 'keine Fehler') && !is_file($ovf));
    check('Ohne gültiges Sicherheitstoken abgelehnt', req('POST', $admA . '?p=content&lang=de', ['auth' => $authA, 'form' => ['act' => 'save', 'json' => $jsonTxt, 'csrf' => 'x']])['s'] === 403);
    $J2 = $J; $J2['items'][1]['title'] = 'Phishing <b>neu</b>'; $J2['ui']['nav_info'] = 'Infos <script>alert(1)</script>';
    $r = $post(['act' => 'save', 'json' => json_encode($J2, JSON_UNESCAPED_UNICODE)]);
    check('Gültige Änderung gespeichert', str_contains($r['b'], 'Gespeichert') && str_contains($r['b'], 'Fragen 2'), substr(strip_tags($r['b']), 0, 400));
    $ov = json_decode((string)@file_get_contents($ovf), true);
    check('Überschreibung enthält nur die Abweichungen', is_array($ov) && array_keys($ov['ui'] ?? []) === ['nav_info'] && count($ov['items'] ?? []) === 2 && $ov['items'][0] === null && !isset($ov['rules_template']));
    $pg = req('GET', $A);
    $cfgRaw = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('define("CA_ENTRY","test"); require "' . $env . '/cyberadvent_app/core.php"; $T = ca_load_tenant("landratsamt_traunstein", false); echo ca_items($T, "de")[2]["title"], "|", ca_items($T, "de")[1]["title"];'));
    check('Geänderte Frage wirkt (Frage 2), andere unverändert', $cfgRaw === 'Phishing <b>neu</b>|KI in der Verwaltung', (string)$cfgRaw);
    check('Oberflächentext geändert und escaped', str_contains($pg['b'], 'Infos &lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($pg['b'], 'Infos <script>'));
    check('Programmdatei unverändert', str_contains((string)file_get_contents("$env/cyberadvent_app/lang/de.json"), '"title": "KI in der Verwaltung"') && !str_contains((string)file_get_contents("$env/cyberadvent_app/lang/de.json"), 'Phishing <b>neu</b>'));
    check('Änderung im Protokoll', str_contains(req('GET', $admA . '?p=log', ['auth' => $authA])['b'], 'lang_edit'));
    $J3 = $J2; $J3['items'][2]['tip'] = 'Neuer Tipp 3';
    $post(['act' => 'save', 'json' => json_encode($J3, JSON_UNESCAPED_UNICODE)]);
    $hist = glob(dirname($ovf) . '/_history/de-*.json') ?: [];
    check('Vorversion im Verlauf gesichert', count($hist) >= 1);
    $cp = req('GET', $admA . '?p=content&lang=de', ['auth' => $authA]);
    check('Verlauf mit Wiederherstellen angezeigt', str_contains($cp['b'], 'Wiederherstellen'));
    $post(['act' => 'restore', 'version' => basename(end($hist))]);
    $ov = json_decode((string)file_get_contents($ovf), true);
    check('Wiederherstellen: Stand vor der letzten Änderung', !str_contains(json_encode($ov, JSON_UNESCAPED_UNICODE), 'Neuer Tipp 3') && str_contains(json_encode($ov, JSON_UNESCAPED_UNICODE), 'Phishing'));
    check('Wiederherstellen: fremde Dateinamen abgelehnt', str_contains($post(['act' => 'restore', 'version' => '../../config.php'])['b'], 'nicht gefunden'));
    $post(['act' => 'reset']);
    check('Zurücksetzen entfernt die Überschreibung', !is_file($ovf) && str_contains(req('GET', $A)['b'], 'So funktioniert'));
    $cpNew = req('GET', $admA . '?p=content&lang=fr', ['auth' => $authA]);
    check('Neue Sprache anlegbar (Vorlage aus Standardsprache)', str_contains($cpNew['b'], 'noch keine Sprachdatei') && str_contains($cpNew['b'], 'datetime_format'));
    check('Konfiguration bleibt gültiges PHP', is_array(include "$env/cyberadvent_app/data/tenants/landratsamt_traunstein/config.php"));
    check('Sprachprüfung im Wartungsbereich', str_contains(req('GET', $admA . '?p=maint', ['auth' => $authA])['b'], 'Sprachdateien prüfen'));

    echo "\n== Passwort ändern ==\n";
    $pp = req('GET', $admA . '?p=password', ['auth' => $authA]);
    preg_match('/name="csrf" value="([^"]+)"/', $pp['b'], $m);
    $pc = html_entity_decode($m[1] ?? '');
    $r = req('POST', $admA . '?p=password', ['auth' => $authA, 'form' => ['csrf' => $pc, 'current' => 'falsch', 'new' => 'Neues-Passwort-Advent-2026', 'repeat' => 'Neues-Passwort-Advent-2026']]);
    check('Falsches aktuelles Passwort abgelehnt', str_contains($r['b'], 'aktuelle Passwort ist falsch'));
    $r = req('POST', $admA . '?p=password', ['auth' => $authA, 'form' => ['csrf' => $pc, 'current' => 'Sehr-Geheimes-Passwort-2026', 'new' => 'Neues-Passwort-Advent-2026', 'repeat' => 'Neues-Passwort-Advent-2026']]);
    check('Passwort geändert', str_contains($r['b'], 'Passwort geändert'));
    sleep(3);
    check('Altes Passwort ungültig', req('GET', $admA, ['auth' => $authA])['s'] === 401);
    $authA = 'admin:Neues-Passwort-Advent-2026';
    check('Neues Passwort gültig', req('GET', $admA, ['auth' => $authA])['s'] === 200);
    $pa = ['admin' => 1, 'auth' => $authA];
    $pac = $pa + ['headers' => ['X-CA-CSRF: ' . $csrf]];

    echo "\n== Vorschau aus / Testdaten löschen ==\n";
    api($admA, 'preview_reset', [], null, $pac);
    check('Testdaten gelöscht', !is_dir("$env/cyberadvent_app/data/tenants/landratsamt_traunstein/test/lose"));
    setPreview($env, 'landratsamt_traunstein', false);
    check('Vorschau aus → Vorschau-API 403', api($admA, 'state', [], null, $pa)['s'] === 403);

    echo "\n== Brute-Force-Schutz ==\n";
    $c429 = 0;
    for ($i = 0; $i < 12; $i++) { if (req('GET', $admB, ['auth' => 'admin:falsch' . $i])['s'] === 429) { $c429++; } }
    check('Admin-Fehlanmeldungen begrenzt (429)', $c429 >= 1);
} catch (Throwable $e) {
    check('Unerwarteter Fehler: ' . $e->getMessage(), false);
}

proc_terminate($srv);
echo "\n== Kommandozeilen-Tests ==\n";
passthru('php ' . escapeshellarg(__DIR__ . '/unit_tests.php') . ' ' . escapeshellarg($env), $unitRc);
$log = (string)@file_get_contents($env . '/server.log');
$phpErrors = preg_match_all('/(PHP (Fatal|Warning|Notice|Deprecated)|\[CyberAdvent\])/', $log);
check('Keine PHP-Fehler/Warnungen im Serverlog', $phpErrors === 0, implode("\n", array_slice(preg_grep('/PHP |CyberAdvent/', explode("\n", $log)), 0, 5)));
echo "\nHTTP-Tests: $pass bestanden, $fail fehlgeschlagen" . ($failed ? ' (' . implode('; ', $failed) . ')' : '') . "\n";
echo "Testumgebung: $env\n";
exit(($fail || $unitRc) ? 1 : 0);
