<?php
/**
 * CyberAdvent – Kommandozeilen-Tests (werden von run_tests.php aufgerufen)
 *   php tests/unit_tests.php <testumgebung>
 * Nutzt die CLI-only Zeitsimulation $GLOBALS['CA_TEST_NOW'] (über das Web nicht erreichbar).
 */
declare(strict_types=1);
$env = $argv[1] ?? '';
if (!is_file($env . '/cyberadvent_app/core.php')) { fwrite(STDERR, "Testumgebung fehlt\n"); exit(2); }
define('CA_ENTRY', 'test');
require $env . '/cyberadvent_app/core.php';
require $env . '/cyberadvent_app/public.php';
require $env . '/cyberadvent_app/admin.php';

$pass = 0; $fail = 0;
function ok(string $n, bool $c, string $i = ''): void
{
    global $pass, $fail;
    if ($c) { $pass++; echo "  ✔ $n\n"; } else { $fail++; echo "  ✘ $n" . ($i ? "  →  $i" : '') . "\n"; }
}
function at(string $utc): void { $GLOBALS['CA_TEST_NOW'] = $utc; }
function err(callable $f): ?string { try { $f(); return null; } catch (CaHttpError $e) { return $e->codeName; } }
function addsec(string $utc, float $s): string { return (new DateTimeImmutable($utc))->modify(sprintf('+%d seconds', (int)$s))->format('Y-m-d\TH:i:s\Z'); }

$T = ca_load_tenant('landratsamt_traunstein', false);
$T['cfg']['prize']['enabled'] = true;
$T['cfg']['features']['draw_delay'] = 10;
$T['cfg']['features']['max_draws_per_ip_day'] = 0;
$Q = ca_items($T, 'de');

echo "-- Losnummern & Prüfziffer\n";
$nr = ca_make_losnr($T, 5);
ok('Format L05-XXXX-XXXX', preg_match('/^L05-\d{4}-\d{4}$/', $nr) === 1, $nr);
ok('Toleranz: Kleinbuchstaben, Leerzeichen, ohne Bindestriche', ca_parse_losnr(strtolower(str_replace('-', ' ', $nr)))['canon'] === $nr);
ok('Element 00 bzw. 3-stellig abgelehnt (max. 99)', ca_parse_losnr('L00-1234-5678') === null && ca_parse_losnr('L100-1234-5678') === null);
ok('Falsche Länge abgelehnt', ca_parse_losnr('L05-1234-567') === null && ca_parse_losnr('L05-1234-56789') === null);
ok('Path-Traversal unmöglich', ca_parse_losnr('L05-../../x') === null && preg_match('/^T?L\d{10}$/', ca_parse_losnr('TEST-L05-1234-5678')['file']) === 1);
ok('TEST-Präfix erkannt', ca_parse_losnr('test-l05 1234 5678')['test'] === true);
$checks = []; for ($i = 0; $i < 2000; $i++) { $checks[] = ca_make_check(); }
ok('Prüfziffer immer 6 Ziffern', count(array_filter($checks, fn($c) => preg_match('/^\d{6}$/', $c) === 1)) === 2000);
$many = []; for ($i = 0; $i < 20000; $i++) { $many[ca_make_losnr($T, 1)] = 1; }
ok('20.000 Losnummern erzeugt, Kollisionen < 0,1 % (werden beim Anlegen ohnehin ausgeschlossen)', count($many) > 19980, (string)count($many));

echo "-- Datumslogik (Europe/Berlin, nur Serverzeit)\n";
at('2026-11-30T22:59:59Z'); $k = ca_clock($T);
ok('30.11. 23:59:59 Berlin → vor Start', $k['phase'] === 'before' && $k['day'] === 0);
at('2026-11-30T23:00:00Z'); ok('01.12. 00:00:00 Berlin → Türchen 1', ca_clock($T)['day'] === 1);
at('2026-12-24T22:59:00Z'); ok('24.12. 23:59 → Türchen 24', ca_clock($T)['day'] === 24);
at('2026-12-24T23:00:00Z'); $k = ca_clock($T); ok('25.12. → beendet', $k['phase'] === 'after' && $k['day'] === 0);
at('2025-12-05T10:00:00Z'); ok('Anderes Jahr → kein Türchen aktiv', ca_clock($T)['day'] === 0);

echo "-- Spielablauf & Ziehung\n";
$t0 = '2026-12-05T09:00:00Z'; at($t0);
ok('Heute (5.) → Quiz', ca_do_open($T, 5, 'de')['mode'] === 'quiz');
ok('Morgen (6.) → gesperrt', err(fn() => ca_do_open($T, 6, 'de')) === 'locked');
ok('Gestern (4.) → Nachlesen mit Erklärung', ca_do_open($T, 4, 'de')['mode'] === 'past' && isset(ca_do_open($T, 4, 'de')['content']['explanation']));
ok('Antwort auf 4. bzw. 6. → kein Ticket', err(fn() => ca_do_answer($T, 4, 0, 'de')) === 'inactive' && err(fn() => ca_do_answer($T, 6, 0, 'de')) === 'inactive');
ok('Antwortindex als String abgelehnt', err(fn() => ca_do_answer($T, 5, (string)$Q[5]['correct'], 'de')) === 'error');
ok('Falsche Antwort → kein Ticket', !isset(ca_do_answer($T, 5, ($Q[5]['correct'] + 1) % 3, 'de')['ticket']));
$r = ca_do_answer($T, 5, $Q[5]['correct'], 'de');
ok('Richtige Antwort → Ticket, Countdown 10 s', isset($r['ticket']) && $r['delay'] === 10);
at(addsec($t0, 9));
ok('Ziehung nach 9 s → zu früh', err(fn() => ca_do_draw($T, $r['ticket'], '', 'de')) === 'too_early');
at(addsec($t0, 10));
$los = ca_do_draw($T, $r['ticket'], 'intranet.example.org', 'de');
ok('Ziehung nach 10 s → Los', str_starts_with($los['nr'], 'L05-') && $los['time'] === '05.12.2026, 10:00:10 Uhr', $los['time'] ?? '');
ok('Zweite Ziehung mit demselben Ticket → abgelehnt', err(fn() => ca_do_draw($T, $r['ticket'], '', 'de')) === 'used');
$r2 = ca_do_answer($T, 5, $Q[5]['correct'], 'de');
at(addsec($t0, 10 + 901));
ok('Ticket nach 15 Minuten abgelaufen', err(fn() => ca_do_draw($T, $r2['ticket'], '', 'de')) === 'expired');
at('2026-12-05T23:00:00Z');   // = 06.12. 00:00 Berlin
ok('Um Mitternacht (Berlin) ist Türchen 5 vorbei', err(fn() => ca_do_answer($T, 5, $Q[5]['correct'], 'de')) === 'inactive');
at('2026-12-05T22:59:50Z'); $r4 = ca_do_answer($T, 5, $Q[5]['correct'], 'de');
at('2026-12-05T23:00:05Z');
ok('Ticket kurz vor Mitternacht bleibt nach Mitternacht einlösbar (faire Kulanz)', str_starts_with(ca_do_draw($T, $r4['ticket'], '', 'de')['nr'], 'L05-'));
$tamper = explode('.', $r2['ticket']); $tamper[1] = strrev($tamper[1]);
ok('Manipulierte Signatur → abgelehnt', err(fn() => ca_do_draw($T, implode('.', $tamper), '', 'de')) === 'ticket');
$B = ca_load_tenant('landratsamt_rosenheim', false);
$B['cfg']['prize']['enabled'] = true;
ok('Ticket von Institution A gilt nicht bei B', err(fn() => ca_do_draw($B, $r2['ticket'], '', 'de')) === 'ticket');
$TT = ca_load_tenant('landratsamt_traunstein', true);
ok('Produktivticket gilt nicht im Testspeicher', err(fn() => ca_do_draw($TT, $r2['ticket'], '', 'de')) === 'ticket');
$rec = ca_los_get($T, $los['nr']);
ok('Los gespeichert mit Prüfziffer, Herkunft, Regelversion', $rec['check'] === $los['check'] && $rec['ref'] === 'intranet:intranet.example.org' && $rec['rules_v'] === (int)$T['cfg']['rules_version']);
at('2026-12-05T10:00:00Z');
$Toff = $T; $Toff['cfg']['prize']['enabled'] = false;
ok('Ohne Gewinnspiel: kein Ticket, keine Ziehung', !isset(ca_do_answer($Toff, 5, $Q[5]['correct'], 'de')['ticket']) && err(fn() => ca_do_draw($Toff, 'x.y', '', 'de')) === 'noprize');

echo "-- Parallelität (16 Prozesse)\n";
at('2026-12-08T09:00:00Z');
$tk = ca_do_answer($T, 8, $Q[8]['correct'], 'de')['ticket'];
at('2026-12-08T09:00:11Z');
$out = sys_get_temp_dir() . '/ca-par-' . bin2hex(random_bytes(3)); @mkdir($out);
if (function_exists('pcntl_fork')) {
    $kids = [];
    for ($i = 0; $i < 16; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) { try { $x = ca_do_draw($T, $tk, '', 'de'); file_put_contents("$out/$i", $x['nr']); } catch (Throwable) { } exit(0); }
        $kids[] = $pid;
    }
    foreach ($kids as $k2) { pcntl_waitpid($k2, $st); }
    ok('16 Prozesse, gleiches Ticket → genau 1 Los', count(glob("$out/*")) === 1, (string)count(glob("$out/*")));
    array_map('unlink', glob("$out/*") ?: []);
    $tks = []; at('2026-12-08T10:00:00Z');
    for ($i = 0; $i < 16; $i++) { $tks[] = ca_do_answer($T, 8, $Q[8]['correct'], 'de')['ticket']; }
    at('2026-12-08T10:00:11Z');
    $kids = [];
    foreach ($tks as $i => $tki) {
        $pid = pcntl_fork();
        if ($pid === 0) { $x = ca_do_draw($T, $tki, '', 'de'); file_put_contents("$out/$i", $x['nr']); exit(0); }
        $kids[] = $pid;
    }
    foreach ($kids as $k2) { pcntl_waitpid($k2, $st); }
    $got = array_map(fn($f) => file_get_contents($f), glob("$out/*"));
    ok('16 Prozesse, 16 Tickets → 16 verschiedene Lose', count($got) === 16 && count(array_unique($got)) === 16);
} else { ok('pcntl fehlt – Paralleltest übersprungen (HTTP-Test deckt ab)', true); }

echo "-- Tageslimit je IP\n";
$Tl = $T; $Tl['cfg']['features']['max_draws_per_ip_day'] = 3; $Tl['cfg']['features']['draw_delay'] = 0;
$_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(1, 250);
at('2026-12-09T09:00:00Z');
$res = [];
for ($i = 0; $i < 5; $i++) { $res[] = err(fn() => ca_do_draw($Tl, ca_do_answer($Tl, 9, $Q[9]['correct'], 'de')['ticket'], '', 'de')) ?? 'ok'; }
ok('Max. 3 Lose je IP/Tag, danach 429', $res === ['ok', 'ok', 'ok', 'rate', 'rate'], json_encode($res));

echo "-- Gewinner & Abholung\n";
ok('Gewinner markieren', ca_los_update($T, $los['nr'], 'won', 'Apple iPhone')['status'] === 'won');
$w = ca_winners($T);
ok('Gewinnerliste enthält Losnummer + Gewinn, KEINE Prüfziffer/Ziehungszeit', count($w) === 1 && $w[0]['nr'] === $los['nr'] && $w[0]['prize'] === 'Apple iPhone' && !str_contains(json_encode($w), $los['check']) && !isset($w[0]['drawn']));
ok('Abgeholt markieren', ca_los_update($T, $los['nr'], 'collected')['collected_at'] !== null && ca_winners($T)[0]['collected'] === true);
$other = array_values(array_filter(ca_all_lose($T, 5), fn($x) => $x['nr'] !== $los['nr']))[0]['nr'];
ok('Nicht-Gewinner kann nicht „abgeholt“ werden', ca_los_update($T, $other, 'collected')['status'] === 'drawn');
ok('Gewinn entfernen', ca_los_update($T, $los['nr'], 'unwon')['status'] === 'drawn' && ca_winners($T) === []);
ok('Unbekanntes / Testlos → null', ca_los_update($T, 'L05-0000-0000', 'won', 'x') === null && ca_los_update($T, 'TEST-' . $los['nr'], 'won', 'x') === null);
ca_los_update($T, $los['nr'], 'won', 'A'); ca_los_update($T, $other, 'won', 'B');
ok('Gewinnerliste inkrementell = vollständiger Neuaufbau', ca_winners($T) === ca_rebuild_winners($T) && count(ca_winners($T)) === 2);
ca_los_update($T, $los['nr'], 'unwon'); ca_los_update($T, $other, 'unwon');
$nums = ca_lose_numbers($T);
ok('Losnummern aus Dateinamen (ohne Inhalte) = alle Lose', count($nums) === count(ca_all_lose($T)) && in_array($los['nr'], $nums, true));
ok('Gezieltes Lesen einzelner Lose; fremde/Test-Nummern ignoriert', count(ca_lose_by_numbers($T, [$los['nr'], 'TEST-' . $los['nr'], '../x'])) === 1);

echo "-- Mehrsprachigkeit & Ablaufplan\n";
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = '';
ok('Ohne Browsersprache → en', ca_detect_lang($T) === 'en');
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'de-CH,de;q=0.9,en;q=0.8';
ok('de-CH → de', ca_detect_lang($T) === 'de');
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'nb-NO,fr;q=0.9,de;q=0.5';
ok('nb (→ no, keine Datei), fr (keine Datei) → nächste Präferenz de', ca_detect_lang($T) === 'de');
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'fr,en;q=0.1';
ok('q-Werte beachtet', ca_detect_lang($T) === 'en');
ok('Parameter schlägt Browser, ungültiger Parameter ignoriert', ca_detect_lang($T, 'de') === 'de' && ca_detect_lang($T, 'zz') === 'en' && ca_detect_lang($T, '../de') === 'en');
@mkdir($T['dir'] . '/lang', 0700, true);
file_put_contents($T['dir'] . '/lang/fr.json', json_encode(['meta' => ['code' => 'fr', 'locale' => 'fr-FR'], 'ui' => ['nav_calendar' => 'Calendrier'], 'items' => [['icon' => '🇫🇷', 'title' => 'Bonjour', 'options' => ['a', 'b'], 'correct' => null]]]));
$Tf = ca_load_tenant('landratsamt_traunstein', false);
ok('Neue Sprachdatei (fr) erscheint erst, wenn fr aktiviert ist', !in_array('fr', ca_available_langs($Tf), true));
$Tf['cfg']['languages']['enabled'][] = 'fr';
ok('Neue Sprache durch Datei (fr) + Aktivierung verfügbar', in_array('fr', ca_available_langs($Tf), true));
$Tf['cfg']['languages']['enabled'] = [];
ok('Leere Aktivierungsliste = alle vorhandenen Sprachdateien', in_array('fr', ca_available_langs($Tf), true));
$Lf = ca_lang($Tf, 'fr');
ok('Fehlende UI-Texte → Fallback Standardsprache', $Lf['ui']['nav_calendar'] === 'Calendrier' && $Lf['ui']['nav_info'] === 'How it works & terms');
ok('Fehlende Elemente → Fallback je Element', ca_items($Tf, 'fr')[1]['title'] === 'Bonjour' && ca_items($Tf, 'fr')[2]['title'] === 'Recognising phishing e-mails');
$Tf['cfg']['languages']['enabled'] = ['de', 'en'];
ok('Sprachen einschränkbar (enabled)', !in_array('fr', ca_available_langs($Tf), true));
unlink($T['dir'] . '/lang/fr.json');
ok('Platzhalter-Ersetzung', ca_t(ca_lang($T, 'en'), 'locked_toast', ['n' => 7, 'date' => 'x']) === 'Patience! Number 7 opens on x.');
$Tc = $T; $Tc['cfg']['texts'] = ['de' => ['title' => 'DE-Titel'], 'en' => ['title' => 'EN title']]; $Tc['cfg']['languages']['base'] = 'de';
ok('Institutionstexte: Sprache → Standard → Basis', ca_text($Tc, 'title', 'en') === 'EN title' && ca_text($Tc, 'title', 'de') === 'DE-Titel' && ca_text($Tc, 'title', 'pl') === 'EN title');
$Tc['cfg']['prize_catalog'] = [['id' => 'p1', 'texts' => ['de' => 'Gutschein', 'en' => 'Voucher']]];
ok('Gewinnkatalog: Übersetzung + Fallback', ca_prize_label($Tc, 'p1', 'x', 'de') === 'Gutschein' && ca_prize_label($Tc, 'p1', 'x', 'it') === 'Voucher' && ca_prize_label($Tc, 'zz', 'Snapshot', 'de') === 'Snapshot');
$Tg = $T; $Tg['cfg']['game'] = ['items' => 6, 'mode' => 'daily', 'start' => '2027-03-28', 'end' => null];
at('2027-03-30T10:00:00Z'); $k = ca_clock($Tg);
ok('Eigener Ablaufplan (6 Ostereier ab 28.03.): heute Nr. 3, Nr. 2 vorbei, Nr. 4 gesperrt', $k['day'] === 3 && ca_day_past($k, 2) && !ca_day_active($k, 4) && !ca_day_past($k, 4) && $k['count'] === 6);
ok('Element 7 existiert nicht', !ca_day_active(array_merge($k, ['all' => true]), 7));
$Tg['cfg']['game'] = ['items' => 10, 'mode' => 'all', 'start' => '2027-01-01', 'end' => '2027-01-31'];
at('2027-01-15T10:00:00Z'); $k = ca_clock($Tg);
ok('Modus „alle gleichzeitig“ (Glückskekse): alle 10 spielbar', $k['all'] && ca_day_active($k, 1) && ca_day_active($k, 10) && !ca_day_active($k, 11));
at('2027-02-01T10:00:00Z'); $k = ca_clock($Tg);
ok('… danach alle vergangen', $k['phase'] === 'after' && ca_day_past($k, 5));
$old = ['year' => 2026, 'code_prefix' => 'CYB26', 'branding' => ['title' => 'Alter Titel', 'subtitle' => 'Alt', 'color_main' => '#000000'], 'notes' => 'Hinweis', 'contact' => ['name' => 'X', 'text' => 'Kontakt'], 'prize' => ['enabled' => true, 'name' => 'iPhone', 'min_codes' => 21]];
$m = ca_migrate_config($old);
ok('Alte Konfiguration (v1/v2) wird übernommen', $m['texts']['de']['title'] === 'Alter Titel' && $m['texts']['de']['prize_name'] === 'iPhone' && $m['game']['start'] === '2026-12-01' && $m['game']['items'] === 24 && !isset($m['branding']['title']) && !isset($m['prize']['min_codes']));
$c1 = ca_day_content($T, 1, 'de', true);
ok('Tag 1 = „KI in der Verwaltung“ mit eigenem Kastentitel, Antwort C', $c1['title'] === 'KI in der Verwaltung' && $c1['example_title'] === 'Was heißt das für meine Arbeit?' && ca_items($T, 'de')[1]['correct'] === 2 && !$c1['poll']);
ok('Hinweis „Mit dem Ziehen eines Loses bestätigen Sie …“ wird nicht mehr angezeigt', !str_contains(file_get_contents($env . '/public_html/ca-assets/app.js'), "t('consent'"));
ok('Migration: device_marker true → device_marker_max 1, false → 0', ca_migrate_config(['features' => ['device_marker' => true]])['features']['device_marker_max'] === 1 && ca_migrate_config(['features' => ['device_marker' => false]])['features']['device_marker_max'] === 0 && !array_key_exists('device_marker', ca_migrate_config(['features' => ['device_marker' => true]])['features']));
ok('FAQ-Schalter: Standard alles sichtbar, Gesamtschalter wirkt', ca_faq_on($T, 'fair') && !ca_faq_on(['cfg' => ['faq' => ['enabled' => false, 'items' => []]]], 'fair') && !ca_faq_on(['cfg' => ['faq' => ['enabled' => true, 'items' => ['fair' => false]]]], 'fair'));
ok('Version 2 → klassisches Design bleibt erhalten', ($m['theme']['name'] ?? '') === 'classic');
ok('Version 3 behält gewähltes Theme', !isset(ca_migrate_config(['game' => ['items' => 24], 'theme' => ['name' => 'advent']])['theme']['name']) || ca_migrate_config(['game' => ['items' => 24], 'theme' => ['name' => 'advent']])['theme']['name'] === 'advent');
file_put_contents($T['dir'] . '/rules/v77.txt', 'Alte Regeln');
ok('Alte Regeldatei (vN.txt) → Basissprache', ca_rules_text($T, 'en', 77) === 'Alte Regeln');
@unlink($T['dir'] . '/rules/v77.txt');
foreach (glob($env . '/cyberadvent_app/lang/*.json') as $lf) { $j = json_decode(file_get_contents($lf), true); if (basename($lf) === 'languages.json') { continue; } ok('Sprachdatei ' . basename($lf) . ' gültig (JSON, 24 Elemente, korrekte Indizes)', is_array($j) && count($j['items']) === 24 && count(array_filter($j['items'], fn($i) => $i['correct'] === null || ($i['correct'] >= 0 && $i['correct'] < count($i['options'])))) === 24); }

echo "-- Statistik\n";
$s1 = ca_stats($T); $s2 = ca_stats($T, true);
ok('Statistik-Cache = Neuaufbau', json_encode($s1['days']) === json_encode($s2['days']));
ok('Lose je Tag gezählt (Tag 5: 2, Tag 8: 17)', $s2['days'][5]['lose'] === 2 && $s2['days'][8]['lose'] === 17, json_encode([$s2['days'][5], $s2['days'][8]]));
ok('Lose aus Dateien = Lose aus Ereignissen', count(ca_all_lose($T)) === $s2['lose_total'], count(ca_all_lose($T)) . ' vs ' . $s2['lose_total']);

echo "-- Sicherheitsfunktionen\n";
ok('CSV-Formelinjektion neutralisiert', ca_csv_cell('=HYPERLINK("x")') === '"\'=HYPERLINK(""x"")"' && ca_csv_cell('+1') === '"\'+1"' && ca_csv_cell('@a') === '"\'@a"');
$evil = [
    '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg" onload="x()"></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg"><a href="javascript:x"><rect/></a></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg"><image href="https://evil/x.png"/></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><div/></foreignObject></svg>',
    '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg">&x;</svg>',
    '<svg xmlns="http://www.w3.org/2000/svg"><style>@import url(https://evil/x.css);</style></svg>',
    "\x89PNG\r\n\x1a\n" . str_repeat('A', 100),
    '<?php echo 1; ?>',
];
$rej = 0;
foreach ($evil as $e) { try { ca_validate_image($e); } catch (RuntimeException) { $rej++; } }
ok('Gefährliche/kaputte Bilder abgelehnt (' . count($evil) . ' Fälle)', $rej === count($evil), "$rej/" . count($evil));
ok('Slug-Validierung', !ca_valid_slug('../x') && !ca_valid_slug('a') && !ca_valid_slug('intern-x') && !ca_valid_slug('ca-assets') && ca_valid_slug('stadt_muenchen'));
ok('Richtext escaped HTML', !str_contains(ca_richtext("**<img src=x onerror=alert(1)>**"), '<img'));
$cfg = $B['cfg'];
$cfg['branding']['footer_text'] = "'; system('id'); /* \\' \" ?> <?php";
ca_save_config($B['dir'], $cfg);
$back = require $B['dir'] . '/config.php';
ok('Konfigurationsdatei sicher gegen Code-Injektion (Roundtrip)', $back['branding']['footer_text'] === $cfg['branding']['footer_text']);
ok('Zeitsimulation ist auf CLI beschränkt', str_contains(file_get_contents($env . '/cyberadvent_app/core.php'), "PHP_SAPI === 'cli' && isset(\$GLOBALS['CA_TEST_NOW'])"));

echo "-- Durchsatz (Richtwert, kein Lasttest)\n";
$Tp = $T; $Tp['cfg']['features']['draw_delay'] = 0;
at('2026-12-12T09:00:00Z');
$t = microtime(true);
for ($i = 0; $i < 300; $i++) { ca_do_open($Tp, 12, 'de'); ca_do_draw($Tp, ca_do_answer($Tp, 12, $Q[12]['correct'], 'de')['ticket'], '', 'de'); }
$dt = microtime(true) - $t;
printf("  ℹ 300 × (öffnen + beantworten + Los ziehen) in %.2f s → %.1f ms je Durchlauf (lokale SSD)\n", $dt, $dt / 300 * 1000);
$t = microtime(true); $n = count(ca_all_lose($Tp)); printf("  ℹ Losliste mit %d Losen geladen in %.0f ms\n", $n, (microtime(true) - $t) * 1000);
ok('Durchsatz plausibel', $dt < 30);

echo "-- Große Losmengen (6.000 Lose/Tag)\n";
$Tb = $T; $Tb['store'] = sys_get_temp_dir() . '/ca-big-' . bin2hex(random_bytes(4));
$big = 24000; $t = microtime(true);
for ($d = 1; $d <= 4; $d++) {
    @mkdir($Tb['store'] . '/lose/' . sprintf('%02d', $d), 0700, true);
    for ($i = 0; $i < $big / 4; $i++) {
        $nr = sprintf('L%02d-%04d-%04d', $d, intdiv($i, 10000), $i % 10000);
        file_put_contents($Tb['store'] . '/lose/' . sprintf('%02d', $d) . '/' . str_replace('-', '', $nr) . '.json', json_encode(['nr' => $nr, 'day' => $d, 'drawn' => sprintf('2026-12-%02dT08:00:%02d.000000Z', $d, $i % 60), 'check' => '123456', 'rules_v' => 1, 'ref' => '', 'status' => 'drawn', 'prize' => '', 'won_at' => null, 'collected_at' => null]));
    }
}
printf("  ℹ %d Lose angelegt in %.1f s\n", $big, microtime(true) - $t);
ca_los_update($Tb, 'L02-0000-0007', 'won', 'Preis');
$view = static function (array $get, int $random = 0) use ($Tb) { $_GET = $get; $t = microtime(true); $r = ca_lose_view($Tb, $random); return [$r, (microtime(true) - $t) * 1000]; };
[[$rows, $total, $note], $ms] = $view([]);
printf("  ℹ Losliste ohne Filter: %d von %d in %.0f ms\n", count($rows), $total, $ms);
ok('Große Menge: ohne Filter nur neuester Tag + Hinweis', $total === $big && count($rows) === $big / 4 && (int)$rows[0]['day'] === 4 && str_contains($note, 'neueste Tag'));
[[$rows], $ms] = $view(['status' => 'won']);
ok('Große Menge: Gewinner über alle Tage aus Gewinnerliste', count($rows) === 1 && $rows[0]['nr'] === 'L02-0000-0007');
[[$rows], $ms] = $view(['nr' => 'l03 0000 0042']);
ok('Große Menge: exakte Losnummer liest genau eine Datei', count($rows) === 1 && $rows[0]['nr'] === 'L03-0000-0042');
[[$rows], $ms] = $view([], 25);
printf("  ℹ Zufallsvorschlag (25 aus %d) in %.0f ms\n", $big, $ms);
ok('Große Menge: Zufallsvorschlag über alle Tage, ohne bisherige Gewinner', count($rows) === 25 && !in_array('L02-0000-0007', array_column($rows, 'nr'), true) && count(array_unique(array_column($rows, 'day'))) > 1);
$_GET = [];
array_map('unlink', glob($Tb['store'] . '/lose/*/*') ?: []); array_map('rmdir', glob($Tb['store'] . '/lose/*') ?: []);

echo "\nKommandozeilen-Tests: $pass bestanden, $fail fehlgeschlagen\n";
exit($fail ? 1 : 0);
