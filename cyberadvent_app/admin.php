<?php
/**
 * CyberAdvent – geschütztes Administrator-Dashboard und Vorschaumodus
 *
 * Zugriffsschutz (ohne Cookies):
 *  1. zufälliger, nicht verlinkter Pfad (nur zusätzliche Hürde, KEIN alleiniger Schutz)
 *  2. HTTP-Basic-Authentifizierung über HTTPS, geprüft in PHP gegen password_hash()
 *  3. Rate-Limiting fehlgeschlagener Anmeldungen je (gehashter) IP
 *  4. CSRF-Token (HMAC, stündlich rotierend) + Origin-Prüfung für alle ändernden Aktionen
 */
declare(strict_types=1);
if (!defined('CA_ENTRY')) { http_response_code(403); exit; }

function ca_admin_main(string $slug): void
{
    $P = ca_load_tenant($slug, false);
    if ($P['cfg']['security']['require_https']) { ca_enforce_https(); }
    $user = ca_admin_auth($P);
    if (isset($_GET['asset'])) { ca_serve_image($P, (string)$_GET['asset']); }

    $page = (string)($_GET['p'] ?? 'dash');
    $previewOn = ca_preview_enabled($P);

    if ($page === 'api') {
        ca_headers();
        if (!$previewOn) { throw new CaHttpError(403, 'Vorschaumodus ist deaktiviert.'); }
        $T = ca_load_tenant($slug, true);
        $a = (string)($_GET['a'] ?? '');
        if (str_starts_with($a, 'preview_')) { ca_preview_tool($T, $user, $a); }
        ca_api($T, $a);
    }
    if ($page === 'preview') {
        if (!$previewOn) { ca_admin_page($P, $user, 'Vorschau', ca_preview_disabled_html($P), 'preview'); }
        $T = ca_load_tenant($slug, true);
        ca_render_calendar($T, [
            'assets' => CA_ASSETS, 'api' => './?p=api&a=', 'img_base' => './',
            'preview' => ['enabled' => true], 'admin_csrf' => ca_csrf_token($P, $user),
        ]);
    }

    $useTest = ($_GET['store'] ?? '') === 'test';
    $T = $useTest ? ca_load_tenant($slug, true) : $P;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        ca_require_same_origin(false);
        if (!ca_csrf_check($P, $user, $_POST['csrf'] ?? null)) { throw new CaHttpError(403, 'Sicherheitstoken abgelaufen. Bitte Seite neu laden und erneut versuchen.'); }
    }

    if ($P['cfg']['retention']['auto_delete'] && random_int(1, 20) === 1) { ca_retention_delete($P, (int)$P['cfg']['retention']['event_days']); }

    switch ($page) {
        case 'dash':     ca_admin_page($P, $user, 'Übersicht', ca_page_dash($T), 'dash', $useTest);
        case 'events':   ca_admin_page($P, $user, 'Codeereignisse', ca_page_events($T), 'events', $useTest);
        case 'lose':     ca_admin_page($P, $user, 'Lose & Gewinner', ca_page_lose($T, $P, $user), 'lose', $useTest);
        case 'export':   ca_export_csv($T, $user, $P);
        case 'pickup':   ca_admin_page($P, $user, 'Abholung prüfen', ca_page_pickup($T, $P, $user), 'pickup', $useTest);
        case 'settings': ca_admin_page($P, $user, 'Fachliche Einstellungen', ca_page_settings($P, $user), 'settings');
        case 'design':   ca_admin_page($P, $user, 'Design', ca_page_design($P, $user), 'design');
        case 'content':  ca_admin_page($P, $user, 'Inhalte & Sprachdateien (JSON)', ca_page_content($P, $user), 'content');
        case 'maint':    ca_admin_page($P, $user, 'Wartung & Daten', ca_page_maint($T, $P, $user), 'maint', $useTest);
        case 'log':      ca_admin_page($P, $user, 'Änderungsprotokoll', ca_page_log($P), 'log');
        case 'password': ca_admin_page($P, $user, 'Passwort ändern', ca_page_password($P, $user), 'password');
    }
    throw new CaHttpError(404, 'Seite nicht gefunden');
}

function ca_preview_enabled(array $T): bool
{
    $p = $T['cfg']['preview'];
    return !empty($p['enabled']) && !empty($p['separate_test_storage']);
}

/* ---------------------------------------------------------------------
 * Authentifizierung
 * -------------------------------------------------------------------*/
function ca_admin_auth(array $T): string
{
    [$u, $pw] = ca_basic_credentials();
    $realm = 'CyberAdvent ' . $T['slug'];
    if (!ca_rate($T, 'admin-fail', 10, 900, false)) {
        ca_headers();
        throw new CaHttpError(429, 'Zu viele fehlgeschlagene Anmeldungen. Bitte 15 Minuten warten.');
    }
    $expectedUser = (string)$T['cfg']['admin']['user'];
    $hash = (string)($T['sec']['admin_hash'] ?? '');
    $userOk = $u !== null && hash_equals($expectedUser, $u);
    $pwOk = $u !== null && $hash !== '' && password_verify((string)$pw, $hash);   // immer prüfen → gleichmäßige Laufzeit
    $ok = $userOk && $pwOk;
    if (!$ok) {
        if ($u !== null) { ca_rate($T, 'admin-fail', 10, 900, true); usleep(random_int(300000, 700000)); }
        ca_headers();
        header('WWW-Authenticate: Basic realm="' . addcslashes($realm, '"\\') . '", charset="UTF-8"');
        throw new CaHttpError(401, 'Anmeldung erforderlich.');
    }
    return $u;
}

function ca_basic_credentials(): array
{
    if (isset($_SERVER['PHP_AUTH_USER'])) { return [(string)$_SERVER['PHP_AUTH_USER'], (string)($_SERVER['PHP_AUTH_PW'] ?? '')]; }
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (stripos($h, 'basic ') === 0) {
        $d = base64_decode(substr($h, 6), true);
        if ($d !== false && str_contains($d, ':')) { [$a, $b] = explode(':', $d, 2); return [$a, $b]; }
    }
    return [null, null];
}

/* ---------------------------------------------------------------------
 * Vorschau-Werkzeuge
 * -------------------------------------------------------------------*/
function ca_preview_tool(array $T, string $user, string $action): never
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { throw new CaHttpError(405, 'Nur POST'); }
    ca_require_same_origin(true);
    $P = ca_load_tenant($T['slug'], false);
    if (!ca_csrf_check($P, $user, $_SERVER['HTTP_X_CA_CSRF'] ?? null)) { throw new CaHttpError(403, 'Sicherheitstoken ungültig – Seite neu laden.'); }
    $in = ca_json_in();
    $stateFile = $T['store'] . '/preview_state.json';
    $state = ca_read_json($stateFile, []) ?? [];
    switch ($action) {
        case 'preview_date':
            $d = $in['date'] ?? null;
            if ($d !== null && (!is_string($d) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4)))) {
                throw new CaHttpError(400, 'Ungültiges Datum');
            }
            $state['simulated_date'] = $d;
            if ($d === null) { unset($state['simulated_date']); }
            ca_write_json($stateFile, $state);
            ca_admin_log($P, $user, 'preview_date', ['date' => $d]);
            break;
        case 'preview_all':
            $state['unlock_all_days'] = (bool)($in['on'] ?? false);
            ca_write_json($stateFile, $state);
            ca_admin_log($P, $user, 'preview_unlock_all', ['on' => $state['unlock_all_days']]);
            break;
        case 'preview_reset':
            ca_rmtree($T['store']);
            $state = null;
            ca_admin_log($P, $user, 'preview_reset');
            break;
        default:
            throw new CaHttpError(404, 'Unbekannte Aktion');
    }
    ca_json_out(['ok' => true]);
}

function ca_preview_disabled_html(array $T): string
{
    return '<div class="panel"><h2>Vorschaumodus ist deaktiviert</h2><p>Zum Aktivieren in der zentralen Konfigurationsdatei dieser Institution</p>'
        . '<pre>cyberadvent_app/data/tenants/' . h($T['slug']) . "/config.php</pre><p>den Abschnitt <code>'preview'</code> ändern:</p>"
        . "<pre>'preview' => [\n    'enabled' => true,\n    'unlock_all_days' => true,\n    'simulated_date' => null,   // z. B. '2026-12-15'\n    'separate_test_storage' => true,\n],</pre>"
        . '<p>Die Vorschau ist danach <b>nur hier im angemeldeten Dashboard</b> erreichbar. Der öffentliche Kalender bleibt unverändert bei den echten Datumsregeln.</p></div>';
}

/* ---------------------------------------------------------------------
 * Layout
 * -------------------------------------------------------------------*/
function ca_admin_page(array $P, string $user, string $title, string $content, string $active, bool $test = false): never
{
    ca_headers();
    header('Content-Type: text/html; charset=utf-8');
    $nav = ['dash' => '📊 Übersicht', 'lose' => '🎟️ Lose & Gewinner', 'pickup' => '✅ Abholung prüfen', 'events' => '⏱️ Ereignisse', 'settings' => '⚙️ Einstellungen', 'design' => '🎨 Design', 'content' => '📝 Inhalte (JSON)', 'maint' => '🧰 Wartung', 'log' => '📝 Protokoll', 'password' => '🔑 Passwort', 'preview' => '👀 Vorschau'];
    $storeQ = $test ? '&store=test' : '';
    $previewOn = ca_preview_enabled($P);
    echo '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><link rel="icon" href="data:,">'
        . '<title>' . h($title) . ' – CyberAdvent Admin</title><link rel="stylesheet" href="' . h(CA_ASSETS) . 'admin.css?v=' . CA_VERSION . '"></head><body' . ($test ? ' class="is-test"' : '') . '>';
    if ($test) { echo '<div class="testbar"><b>TESTDATEN</b> – Anzeige aus dem getrennten Vorschau-Speicher. Keine gültigen Gewinnspiellose. <a href="?p=' . h($active) . '">Zu den Produktivdaten</a></div>'; }
    echo '<header class="ahead"><div><div class="brand">🎄 CyberAdvent · Administration</div><div class="inst">' . h($P['cfg']['institution']['name']) . ' · ' . (int)$P['cfg']['year'] . '</div></div>'
        . '<div class="who">Angemeldet als <b>' . h($user) . '</b><br><small>Abmelden: Browser vollständig schließen (Basic-Auth)</small></div></header>';
    echo '<nav class="anav">';
    foreach ($nav as $k => $label) {
        $q = in_array($k, ['dash', 'events', 'lose', 'pickup', 'maint'], true) ? $storeQ : '';
        echo '<a href="?p=' . $k . h($q) . '"' . ($k === $active ? ' class="active"' : '') . ($k === 'preview' && !$previewOn ? ' title="deaktiviert"' : '') . '>' . h($label) . ($k === 'preview' && $previewOn ? ' <span class="pill">AN</span>' : '') . '</a>';
    }
    echo '</nav>';
    if (in_array($active, ['dash', 'events', 'lose', 'pickup', 'maint'], true) && ($previewOn || is_dir($P['dir'] . '/test'))) {
        echo '<div class="storesw">Datenbereich: <a href="?p=' . h($active) . '"' . (!$test ? ' class="on"' : '') . '>Produktiv</a> <a href="?p=' . h($active) . '&store=test"' . ($test ? ' class="on"' : '') . '>Testdaten (Vorschau)</a></div>';
    }
    echo '<main class="amain"><h1>' . h($title) . '</h1>' . $content . '</main>';
    echo '<footer class="afoot">CyberAdvent ' . CA_VERSION . ' · Zeiten in ' . h($P['cfg']['timezone']) . ' · Serverzeit: ' . h(ca_fmt_ts($P, ca_ts(), true)) . '</footer>';
    echo '<script src="' . h(CA_ASSETS) . 'admin.js?v=' . CA_VERSION . '"></script></body></html>';
    exit;
}

function ca_csrf_field(array $P, string $user): string
{
    return '<input type="hidden" name="csrf" value="' . h(ca_csrf_token($P, $user)) . '">';
}

function ca_pager(int $page, int $pages, array $q): string
{
    if ($pages <= 1) { return ''; }
    $s = '<div class="pager">';
    for ($i = max(1, $page - 4); $i <= min($pages, $page + 4); $i++) {
        $q['page'] = $i;
        $s .= $i === $page ? '<b>' . $i . '</b>' : '<a href="?' . h(http_build_query($q)) . '">' . $i . '</a>';
    }
    return $s . ' <span>von ' . $pages . '</span></div>';
}

/* ---------------------------------------------------------------------
 * Übersicht
 * -------------------------------------------------------------------*/
function ca_page_dash(array $T): string
{
    $s = ca_stats($T, false);
    $t = $s['today'];
    $kpi = [
        ['Lose insgesamt', $s['lose_total']],
        ['Heute gezogene Lose', array_sum($t['lose'])],
        ['Heute Türchen-Aufrufe', array_sum($t['opened'])],
        ['Heute richtige Antworten', array_sum($t['correct'])],
        ['Heute falsche Antworten', array_sum($t['wrong'])],
        ['Ausgewählte Lose', $s['winners']],
        ['Davon abgeholt', $s['collected']],
        ['Türchen-Aufrufe gesamt', array_sum($s['opened'])],
    ];
    $h = '<div class="kpis">';
    foreach ($kpi as [$l, $v]) { $h .= '<div class="kpi"><div class="v">' . number_format((int)$v, 0, ',', '.') . '</div><div class="l">' . h($l) . '</div></div>'; }
    $h .= '</div>';
    $clock = ca_clock($T);
    $h .= '<p class="muted">Maßgebliches Datum ' . ($T['test'] ? '(Vorschau)' : '') . ': <b>' . h(date('d.m.Y', strtotime($clock['today']))) . '</b>'
        . ($clock['simulated'] ? ' (simuliert)' : '') . ($clock['all'] ? ' – Vorschau: alle 24 Türchen freigeschaltet.' : ($clock['day'] ? ' – heute ist Türchen ' . $clock['day'] . ' aktiv.' : ' – aktuell ist kein Türchen aktiv.')) . '</p>'
        . (!$T['cfg']['prize']['enabled'] ? '<p class="warn">Gewinnspiel ist deaktiviert – nach richtigen Antworten werden keine Lose gezogen.</p>' : '');
    $max = 1;
    foreach ($s['days'] as $d) { $max = max($max, $d['opened'], $d['lose']); }
    $h .= '<h2>Tagesstatistik</h2><div class="tablewrap"><table class="t"><thead><tr><th>Tag</th><th>Datum</th><th class="r">Türchen-Aufrufe</th><th class="r">Richtig</th><th class="r">Falsch</th><th class="r">Quote richtig</th><th class="r">Lose</th><th>Verlauf</th></tr></thead><tbody>';
    foreach ($s['days'] as $n => $d) {
        $h .= '<tr><td>' . $n . '</td><td>' . ($d['date'] ? h(date('d.m.', strtotime($d['date']))) : '–') . '</td><td class="r">' . $d['opened'] . '</td><td class="r">' . $d['correct'] . '</td><td class="r">' . $d['wrong'] . '</td><td class="r">' . ($d['rate'] === null ? '–' : number_format($d['rate'], 1, ',', '') . ' %') . '</td><td class="r"><a href="?p=lose&day=' . $n . ($T['test'] ? '&store=test' : '') . '">' . $d['lose'] . '</a></td>'
            . '<td class="bars"><progress class="b1" max="' . $max . '" value="' . $d['opened'] . '" title="Aufrufe"></progress><progress class="b2" max="' . $max . '" value="' . $d['lose'] . '" title="Lose"></progress></td></tr>';
    }
    $h .= '</tbody></table></div><p class="muted">Ohne Teilnehmerkennung sind alle Zahlen anonyme Ereigniszählungen: „Türchen-Aufrufe“ zählt jedes Öffnen (auch wiederholtes), „Lose“ jedes gezogene Los. Balken: oben Aufrufe, unten Lose.</p>';
    $h .= '<h2>Herkunft (Referrer beim Ziehen eines Loses)</h2>';
    if (!$T['cfg']['features']['referrer']) { $h .= '<p class="muted">Die Referrer-Erfassung ist derzeit deaktiviert.</p>'; }
    $refs = $s['refs'];
    arsort($refs);
    $h .= '<table class="t narrow"><thead><tr><th>Herkunft</th><th class="r">Lose</th></tr></thead><tbody>';
    if (!$refs) { $h .= '<tr><td colspan="2" class="muted">Noch keine Daten</td></tr>'; }
    foreach ($refs as $r => $n) { $h .= '<tr><td>' . h(ca_ref_label((string)$r)) . '</td><td class="r">' . $n . '</td></tr>'; }
    return $h . '</tbody></table><p class="muted">Der Referrer wird vom Browser freiwillig übermittelt, ist unzuverlässig und kein Nachweis von Identität oder Aufenthaltsort. Gespeichert wird nur der Hostname.</p>';
}

/* ---------------------------------------------------------------------
 * Ereignisse
 * -------------------------------------------------------------------*/
function ca_page_events(array $T): string
{
    $files = ca_event_files($T);
    $fDate = (string)($_GET['date'] ?? '');
    $fType = (string)($_GET['type'] ?? '');
    $fDay = (int)($_GET['day'] ?? 0);
    $fLos = ca_parse_losnr((string)($_GET['los'] ?? ''))['canon'] ?? '';
    $page = max(1, (int)($_GET['page'] ?? 1));
    $rows = [];
    $sel = $fDate !== '' && isset($files[$fDate]) ? [$fDate => $files[$fDate]] : $files;
    foreach ($sel as $f) {
        foreach (ca_read_events($f) as $e) {
            if ($fType !== '' && $e['e'] !== $fType) { continue; }
            if ($fDay && (int)($e['d'] ?? 0) !== $fDay) { continue; }
            if ($fLos !== '' && ($e['los'] ?? '') !== $fLos) { continue; }
            $rows[] = $e;
        }
    }
    $rows = array_reverse($rows);
    $per = 100;
    $pages = max(1, (int)ceil(count($rows) / $per));
    $page = min($page, $pages);
    $slice = array_slice($rows, ($page - 1) * $per, $per);
    $h = '<form class="filters" method="get"><input type="hidden" name="p" value="events">' . ($T['test'] ? '<input type="hidden" name="store" value="test">' : '')
        . '<label>Datum <select name="date"><option value="">alle</option>';
    foreach (array_reverse(array_keys($files)) as $d) { $h .= '<option' . ($d === $fDate ? ' selected' : '') . ' value="' . h($d) . '">' . h(date('d.m.Y', strtotime($d))) . '</option>'; }
    $h .= '</select></label><label>Ereignis <select name="type"><option value="">alle</option>';
    foreach (CA_EVENT_LABELS as $k => $l) { $h .= '<option value="' . h($k) . '"' . ($k === $fType ? ' selected' : '') . '>' . h($l) . '</option>'; }
    $h .= '</select></label><label>Tag <input type="number" name="day" min="1" max="24" value="' . ($fDay ?: '') . '"></label>'
        . '<label>Losnummer <input name="los" value="' . h($_GET['los'] ?? '') . '" placeholder="L05-…" size="16"></label><button>Filtern</button></form>';
    $h .= '<p class="muted">' . count($rows) . ' Ereignisse. Zeitstempel serverseitig in UTC mit Mikrosekunden erfasst, angezeigt in ' . h($T['cfg']['timezone']) . ' mit Millisekunden. Ereignisse sind anonym (keine Teilnehmerkennung).</p>';
    $h .= '<div class="tablewrap"><table class="t"><thead><tr><th>Zeitpunkt</th><th>Zone</th><th>Tag</th><th>Ereignis</th><th>Losnummer</th><th>Herkunft</th></tr></thead><tbody>';
    foreach ($slice as $e) {
        $tz = (new DateTimeImmutable($e['t']))->setTimezone(ca_tz($T))->format('T');
        $ref = $e['e'] === 'los_drawn' ? ca_ref_label((string)($e['r'] ?? '')) : '';
        $h .= '<tr><td class="mono">' . h(ca_fmt_ts($T, $e['t'])) . '</td><td>' . h($tz) . '</td><td>' . h((string)($e['d'] ?? '')) . '</td><td>' . h(CA_EVENT_LABELS[$e['e']] ?? $e['e']) . '</td><td class="mono">' . h($e['los'] ?? '') . '</td><td>' . h($ref) . '</td></tr>';
    }
    if (!$slice) { $h .= '<tr><td colspan="6" class="muted">Keine Ereignisse</td></tr>'; }
    $q = array_filter(['p' => 'events', 'store' => $T['test'] ? 'test' : '', 'date' => $fDate, 'type' => $fType, 'day' => $fDay ?: '', 'los' => $_GET['los'] ?? '']);
    return $h . '</tbody></table></div>' . ca_pager($page, $pages, $q);
}

/* ---------------------------------------------------------------------
 * Lose & Gewinner
 * -------------------------------------------------------------------*/
const CA_LOS_STATUS = ['drawn' => 'gezogen', 'won' => '🎁 ausgewählt', 'collected' => '✅ abgeholt'];

function ca_filter_lose(array $T, array $all): array
{
    $fDay = (int)($_GET['day'] ?? 0);
    $fDate = (string)($_GET['date'] ?? '');
    $fStatus = (string)($_GET['status'] ?? '');
    $fNr = preg_replace('/[^0-9]/', '', (string)($_GET['nr'] ?? '')) ?? '';
    return array_values(array_filter($all, static function ($r) use ($T, $fDay, $fDate, $fStatus, $fNr) {
        if ($fDay && (int)$r['day'] !== $fDay) { return false; }
        if ($fStatus === 'open' && $r['status'] !== 'drawn') { return false; }
        if ($fStatus === 'won' && !in_array($r['status'], ['won', 'collected'], true)) { return false; }
        if ($fStatus === 'collected' && $r['status'] !== 'collected') { return false; }
        if ($fStatus === 'pending' && $r['status'] !== 'won') { return false; }
        if ($fNr !== '' && !str_contains(preg_replace('/[^0-9]/', '', $r['nr']) ?? '', $fNr)) { return false; }
        if ($fDate !== '' && ca_local_date($T, new DateTimeImmutable($r['drawn'])) !== $fDate) { return false; }
        return true;
    }));
}

/** Ab dieser Losanzahl liest die Losliste nicht mehr alle Dateien, sondern gezielt (Tag, Gewinner, Losnummer, Zufall). */
const CA_LOSE_FULLSCAN_MAX = 20000;

/**
 * Lose für die Ansicht laden – skaliert auch bei 6.000 Losen/Tag über 24 Tage (~150.000 Dateien):
 * Dateinamen sind billig (glob), Dateiinhalte teuer. Bei großen Mengen werden nur die nötigen Dateien gelesen.
 * @return array{0: array, 1: int, 2: string} [Zeilen, Gesamtzahl, Hinweis]
 */
function ca_lose_view(array $T, int $random): array
{
    $nrs = ca_lose_numbers($T);
    $total = count($nrs);
    $fDay = (int)($_GET['day'] ?? 0);
    $fStatus = (string)($_GET['status'] ?? '');
    $fNr = (string)($_GET['nr'] ?? '');
    $shuffle = static function (array $a): array { for ($i = count($a) - 1; $i > 0; $i--) { $j = random_int(0, $i); [$a[$i], $a[$j]] = [$a[$j], $a[$i]]; } return $a; };  // Fisher-Yates mit CSPRNG
    $note = '';
    if ($total <= CA_LOSE_FULLSCAN_MAX) {
        $rows = ca_filter_lose($T, ca_all_lose($T));
    } elseif (($p = ca_parse_losnr($fNr)) !== null) {
        $rows = ca_filter_lose($T, ca_lose_by_numbers($T, [$p['canon']]));                       // exakte Losnummer: 1 Datei
    } elseif (in_array($fStatus, ['won', 'pending', 'collected'], true) && !$fDay) {
        $rows = ca_filter_lose($T, ca_lose_by_numbers($T, array_column(ca_winners($T), 'nr'))); // Gewinner: nur deren Dateien
    } elseif ($random > 0 && !$fDay) {
        // Zufall über alle Tage: Pool aus Dateinamen ohne bisherige Gewinner, dann nur die gezogenen Dateien lesen
        $won = array_flip(array_column(ca_winners($T), 'nr'));
        $pool = $shuffle(array_values(array_filter($nrs, static fn($n) => !isset($won[$n]))));
        $rows = ca_filter_lose($T, ca_lose_by_numbers($T, array_slice($pool, 0, $random * 2)));
    } else {
        if (!$fDay) {   // ohne Tagesfilter: neuesten Tag zeigen
            $days = array_map(static fn($d) => (int)basename($d), glob($T['store'] . '/lose/[0-9][0-9]', GLOB_ONLYDIR) ?: []);
            $fDay = $days ? max($days) : 0;
            $_GET['day'] = (string)$fDay;
            $note = ' Wegen der großen Losmenge wird ohne Tagesfilter der neueste Tag (' . $fDay . ') angezeigt; Gewinner, exakte Losnummer und Zufallsvorschlag funktionieren über alle Tage, der CSV-Export enthält alle Lose.';
        }
        $rows = ca_filter_lose($T, ca_all_lose($T, $fDay));
    }
    if ($random > 0) {
        $rows = array_slice($shuffle(array_values(array_filter($rows, static fn($r) => $r['status'] === 'drawn'))), 0, $random);
    }
    return [$rows, $total, $note];
}

function ca_page_lose(array $T, array $P, string $user): string
{
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $sel = array_values(array_filter(array_map('strval', (array)($_POST['sel'] ?? [])), static fn($x) => ca_parse_losnr($x) !== null));
        $do = (string)($_POST['do'] ?? '');
        $prize = ca_clean_text((string)($_POST['prize'] ?? ''), 200);
        $prizeId = (string)($_POST['prize_id'] ?? '');
        if (!in_array($prizeId, array_column($T['cfg']['prize_catalog'], 'id'), true)) { $prizeId = ''; }
        if ($prizeId !== '' && $prize === '') { $prize = ca_prize_label($T, $prizeId, '', ca_default_lang($T)); }
        if (!$sel) { $msg = '<div class="result bad">Bitte mindestens ein Los auswählen.</div>'; }
        elseif ($do === 'won' && $prize === '') { $msg = '<div class="result bad">Bitte einen Gewinn aus dem Katalog wählen oder eintragen, was gewonnen wurde.</div>'; }
        elseif (in_array($do, ['won', 'unwon', 'collected', 'uncollected'], true)) {
            $n = 0;
            foreach (array_slice($sel, 0, 500) as $nr) { if (ca_los_update($T, $nr, $do, $prize, $prizeId)) { $n++; } }
            ca_admin_log($P, $user, 'lose_' . $do, ['count' => $n, 'lose' => array_slice($sel, 0, 50), 'prize' => $prize, 'prize_id' => $prizeId, 'store' => $T['test'] ? 'test' : 'prod']);
            $label = ['won' => 'als ausgewählt markiert (erscheinen auf der Startseite)', 'unwon' => 'Gewinn entfernt', 'collected' => 'als abgeholt markiert', 'uncollected' => 'Abholung zurückgenommen'][$do];
            $msg = '<div class="result ok">✅ ' . $n . ' Los(e) ' . h($label) . '.</div>';
        }
    }
    $random = max(0, min(200, (int)($_GET['random'] ?? 0)));
    [$rows, $total, $note] = ca_lose_view($T, $random);
    $preselect = $random > 0 ? array_flip(array_column($rows, 'nr')) : [];
    $per = 100;
    $pages = max(1, (int)ceil(count($rows) / $per));
    $page = min(max(1, (int)($_GET['page'] ?? 1)), $pages);
    $slice = array_slice($rows, ($page - 1) * $per, $per);
    $base = ['p' => 'lose'] + ($T['test'] ? ['store' => 'test'] : []);
    $q = array_filter($base + ['day' => $_GET['day'] ?? '', 'date' => $_GET['date'] ?? '', 'status' => $_GET['status'] ?? '', 'nr' => $_GET['nr'] ?? '']);
    $fs = (string)($_GET['status'] ?? '');
    $h = $msg . '<form class="filters" method="get"><input type="hidden" name="p" value="lose">' . ($T['test'] ? '<input type="hidden" name="store" value="test">' : '')
        . '<label>Tag <input type="number" name="day" min="1" max="' . ca_item_count($T) . '" value="' . h($_GET['day'] ?? '') . '"></label>'
        . '<label>Ziehungsdatum <input type="date" name="date" value="' . h($_GET['date'] ?? '') . '"></label>'
        . '<label>Status <select name="status"><option value="">alle</option>'
        . '<option value="open"' . ($fs === 'open' ? ' selected' : '') . '>nur gezogen (kein Gewinn)</option><option value="won"' . ($fs === 'won' ? ' selected' : '') . '>Gewinner (alle)</option>'
        . '<option value="pending"' . ($fs === 'pending' ? ' selected' : '') . '>Gewinner, nicht abgeholt</option><option value="collected"' . ($fs === 'collected' ? ' selected' : '') . '>abgeholt</option></select></label>'
        . '<label>Losnummer enthält <input name="nr" value="' . h($_GET['nr'] ?? '') . '" size="14"></label><button>Filtern</button>'
        . '<label>Zufallsvorschlag <input type="number" name="random" min="1" max="200" value="' . ($random ?: '') . '" placeholder="Anzahl"></label><button name="go" value="1">🎲 Lose vorschlagen</button>'
        . ' <a class="btnlink" href="?' . h(http_build_query(['p' => 'export'] + $q)) . '">⬇ CSV-Export</a></form>';
    $h .= '<p class="muted">' . ($random ? '🎲 Zufallsvorschlag: ' . count($rows) . ' noch nicht gewinnende Lose aus der Filterauswahl (kryptografisch sicherer Zufall). Sie sind vorausgewählt – mit Gewinntext bestätigen oder neu würfeln.' : count($rows) . ' von ' . $total . ' Losen.' . $note) . ' Prüfziffer und Ziehungszeit sind nur hier sichtbar und werden nie veröffentlicht.</p>';
    $h .= '<form method="post" action="?' . h(http_build_query($q)) . '">' . ca_csrf_field($P, $user)
        . '<div class="markbar"><label>Gewinn aus Katalog <select name="prize_id"><option value="">–</option>' . implode('', array_map(static fn($p) => '<option value="' . h($p['id']) . '">' . h(ca_prize_label($T, $p['id'], '', ca_default_lang($T))) . '</option>', $T['cfg']['prize_catalog'])) . '</select></label>'
        . '<label>… oder freier Text (einsprachig) <input name="prize" maxlength="200" placeholder="z. B. Apple iPhone" size="22"></label>'
        . '<button name="do" value="won" class="primary">🎁 Ausgewählte Lose markieren</button>'
        . '<button name="do" value="collected">✅ als abgeholt</button><button name="do" value="uncollected">Abholung zurücknehmen</button>'
        . '<button name="do" value="unwon" class="warnbtn">Gewinn entfernen</button></div>';
    $h .= '<div class="tablewrap"><table class="t"><thead><tr><th><input type="checkbox" id="selAll" title="alle auf dieser Seite"></th><th>Losnummer</th><th>Tag</th><th>Ziehungszeit</th><th>Prüfziffer</th><th>Status</th><th>Gewinn</th><th>Herkunft</th></tr></thead><tbody>';
    foreach ($slice as $r) {
        $h .= '<tr><td><input type="checkbox" name="sel[]" value="' . h($r['nr']) . '"' . (isset($preselect[$r['nr']]) ? ' checked' : '') . '></td><td class="mono"><b>' . h($r['nr']) . '</b></td><td>' . (int)$r['day'] . '</td><td class="mono">' . h(ca_fmt_ts($T, $r['drawn'])) . '</td><td class="mono">' . h($r['check']) . '</td><td>' . h(CA_LOS_STATUS[$r['status']] ?? $r['status'])
            . ($r['collected_at'] ? '<br><small class="muted">' . h(ca_fmt_ts($T, $r['collected_at'])) . '</small>' : '') . '</td><td>' . h(ca_prize_label($T, $r['prize_id'] ?? '', (string)$r['prize'], ca_default_lang($T))) . '</td><td class="small">' . h(ca_ref_label((string)$r['ref'])) . '</td></tr>';
    }
    if (!$slice) { $h .= '<tr><td colspan="8" class="muted">Keine Lose</td></tr>'; }
    return $h . '</tbody></table></div></form>' . ca_pager($page, $pages, $q);
}

/** CSV mit Schutz vor Formelinjektion (Excel/LibreOffice). */
function ca_csv_cell(string $v): string
{
    if ($v !== '' && strpbrk($v[0], "=+-@\t\r|") !== false) { $v = "'" . $v; }
    return '"' . str_replace('"', '""', $v) . '"';
}

function ca_export_csv(array $T, string $user, array $P): never
{
    // Tag für Tag lesen und sofort ausgeben (konstanter Speicherbedarf auch bei >100.000 Losen)
    @set_time_limit(300);
    $fDay = (int)($_GET['day'] ?? 0);
    $days = $fDay ? [$fDay] : array_map(static fn($d) => (int)basename($d), glob($T['store'] . '/lose/[0-9][0-9]', GLOB_ONLYDIR) ?: []);
    sort($days);
    ca_admin_log($P, $user, 'csv_export', ['days' => $fDay ?: 'alle', 'store' => $T['test'] ? 'test' : 'prod']);
    ca_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="cyberadvent-lose-' . $T['slug'] . ($T['test'] ? '-TEST' : '') . '-' . date('Ymd-His') . '.csv"');
    echo "\xEF\xBB\xBF";
    echo implode(';', array_map('ca_csv_cell', ['Institution', 'Losnummer', 'Tag', 'Ziehungszeit', 'Prüfziffer', 'Status', 'Gewinn', 'Abgeholt am', 'Herkunft'])) . "\r\n";
    foreach ($days as $day) {
      $rows = ca_filter_lose($T, ca_all_lose($T, $day));
      usort($rows, static fn($a, $b) => strcmp($a['drawn'], $b['drawn']));
      foreach ($rows as $r) {
        echo implode(';', array_map('ca_csv_cell', [
            (string)$T['cfg']['institution']['name'], $r['nr'], (string)$r['day'], ca_fmt_ts($T, $r['drawn'], true), (string)$r['check'],
            strip_tags(CA_LOS_STATUS[$r['status']] ?? $r['status']), ca_prize_label($T, $r['prize_id'] ?? '', (string)$r['prize'], ca_default_lang($T)), $r['collected_at'] ? ca_fmt_ts($T, $r['collected_at'], true) : '', ca_ref_label((string)$r['ref']),
        ])) . "\r\n";
      }
      flush();
    }
    exit;
}

/* ---------------------------------------------------------------------
 * Abholung prüfen
 * -------------------------------------------------------------------*/
function ca_page_pickup(array $T, array $P, string $user): string
{
    $nr = (string)($_POST['nr'] ?? '');
    $check = preg_replace('/\D/', '', (string)($_POST['check'] ?? '')) ?? '';
    $time = (string)($_POST['time'] ?? '');
    $res = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $do = (string)($_POST['do'] ?? 'check');
        $parsed = ca_parse_losnr($nr);
        $los = $parsed ? ca_los_get($T, $nr) : null;
        if ($parsed && $parsed['test'] !== $T['test']) {
            $res = '<div class="result bad"><h3>❌ ' . ($parsed['test'] ? 'TESTLOS aus dem Vorschaumodus – im Gewinnspiel ungültig.' : 'Produktivlos – wird im Testbereich nicht geprüft.') . '</h3></div>';
        } elseif (!$los) {
            $res = '<div class="result bad"><h3>❌ Losnummer nicht gefunden</h3><p>Tippfehler, erfundene Nummer oder Los einer anderen Institution.</p></div>';
        } else {
            $checkOk = $check !== '' && hash_equals((string)$los['check'], $check);
            $drawn = (new DateTimeImmutable($los['drawn']))->setTimezone(ca_tz($T));
            $digits = preg_replace('/\D/', '', $time) ?? '';
            $timeOk = null;
            if ($digits !== '') { $timeOk = str_contains($digits, $drawn->format('His')) || str_contains($digits, $drawn->format('dmYHis')); }
            if ($do === 'collect' && $checkOk && $los['status'] === 'won') {
                $los = ca_los_update($T, $los['nr'], 'collected');
                ca_admin_log($P, $user, 'pickup_collected', ['los' => $los['nr'], 'store' => $T['test'] ? 'test' : 'prod']);
            } elseif ($do === 'uncollect') {
                $los = ca_los_update($T, $los['nr'], 'uncollected');
            }
            ca_admin_log($P, $user, 'pickup_check', ['los' => $los['nr'], 'check_ok' => $checkOk, 'time_ok' => $timeOk]);
            $won = in_array($los['status'], ['won', 'collected'], true);
            $all = $checkOk && $timeOk !== false && $won;
            $res = '<div class="result ' . ($all ? 'ok' : 'bad') . '"><h3>' . ($all ? ($los['status'] === 'collected' ? '✅ Gewinn wurde abgeholt' : '✅ Ausgewähltes Los verifiziert – Gewinn darf ausgegeben werden') : '⚠️ Prüfung nicht vollständig bestanden') . '</h3><dl>'
                . '<dt>Losnummer</dt><dd class="mono">' . h($los['nr']) . ' (Türchen ' . (int)$los['day'] . ')</dd>'
                . '<dt>Prüfziffer</dt><dd>' . ($checkOk ? '✅ stimmt' : '❌ stimmt nicht' . ($check === '' ? ' (nicht eingegeben)' : '')) . '</dd>'
                . '<dt>Ziehungszeit (gespeichert)</dt><dd class="mono">' . h($drawn->format('d.m.Y, H:i:s')) . ' Uhr</dd>'
                . '<dt>Ziehungszeit (vorgelegt)</dt><dd>' . ($timeOk === null ? '– nicht eingegeben – bitte mit der gespeicherten Zeit vergleichen' : ($timeOk ? '✅ stimmt überein' : '❌ weicht ab')) . '</dd>'
                . '<dt>Status</dt><dd>' . h(CA_LOS_STATUS[$los['status']] ?? $los['status']) . ($won ? ' – <b>' . h(ca_prize_label($T, $los['prize_id'] ?? '', (string)$los['prize'], ca_default_lang($T))) . '</b>' : ' – <b>kein ausgewähltes Los</b>') . '</dd>'
                . ($los['collected_at'] ? '<dt>Abgeholt am</dt><dd class="mono">' . h(ca_fmt_ts($T, $los['collected_at'])) . '</dd>' : '') . '</dl>';
            if ($los['status'] === 'won' && $checkOk) {
                $res .= '<form method="post" action="?p=pickup' . ($T['test'] ? '&store=test' : '') . '">' . ca_csrf_field($P, $user) . '<input type="hidden" name="do" value="collect"><input type="hidden" name="nr" value="' . h($los['nr']) . '"><input type="hidden" name="check" value="' . h($check) . '"><input type="hidden" name="time" value="' . h($time) . '"><button class="primary">✅ Als abgeholt markieren</button></form>';
            } elseif ($los['status'] === 'collected') {
                $res .= '<form method="post" action="?p=pickup' . ($T['test'] ? '&store=test' : '') . '" data-confirm="Abholung wirklich zurücknehmen?">' . ca_csrf_field($P, $user) . '<input type="hidden" name="do" value="uncollect"><input type="hidden" name="nr" value="' . h($los['nr']) . '"><input type="hidden" name="check" value="' . h($check) . '"><button class="warnbtn">Abholung zurücknehmen</button></form>';
            }
            $res .= '<p class="note">Bitte Prüfziffer und Ziehungszeit vom vorgelegten Los (PDF/Ausdruck) abgleichen. Die Software prüft nicht, wer die Person ist; die Berechtigung (z. B. Beschäftigteneigenschaft) prüft die Ausgabestelle nach den Teilnahmebedingungen.</p></div>';
        }
    }
    return '<section class="panel"><h2>Vorgelegtes Los prüfen</h2><form method="post" action="?p=pickup' . ($T['test'] ? '&store=test' : '') . '" autocomplete="off">' . ca_csrf_field($P, $user) . '<input type="hidden" name="do" value="check">'
        . '<label class="fld"><span>Losnummer</span><input class="codein" name="nr" required maxlength="40" value="' . h($nr) . '" placeholder="L05-4827-1936"></label>'
        . '<label class="fld"><span>Prüfziffer</span><input class="codein" name="check" required maxlength="12" inputmode="numeric" value="' . h($check) . '" placeholder="6 Ziffern"></label>'
        . '<label class="fld"><span>Ziehungszeit laut Los (optional, z. B. 05.12.2026, 08:12:14)</span><input name="time" maxlength="40" value="' . h($time) . '"></label>'
        . '<button class="primary">Prüfen</button></form>' . $res . '</section>';
}

/* ---------------------------------------------------------------------
 * Fachliche Einstellungen
 *  Teil A: sprachunabhängig (Ablaufplan, Design, Sprachen, Kontakt, Gewinnspiel, Datenschutz)
 *  Teil B: Texte je Sprache (Titel, Hinweise, Gewinntexte, Gewinnkatalog, Teilnahmebedingungen)
 * -------------------------------------------------------------------*/
function ca_theme_names(): array
{
    // 1. Theme-Ordner relativ zur aufgerufenen Einstiegsdatei (robust nach Umzug/Domainwechsel),
    // 2. sonst der bei der Einrichtung gespeicherte öffentliche Ordner.
    $dirs = [];
    $script = (string)($_SERVER['SCRIPT_FILENAME'] ?? '');
    if ($script !== '' && defined('CA_ASSETS')) { $dirs[] = dirname($script) . '/' . CA_ASSETS . 'themes'; }
    $pub = (string)(ca_platform()['public_dir'] ?? '');
    if ($pub !== '') { $dirs[] = $pub . '/ca-assets/themes'; }
    foreach ($dirs as $dir) {
        $names = [];
        foreach (glob($dir . '/*.js') ?: [] as $f) {
            $n = basename($f, '.js');
            if (preg_match('/^[a-z0-9_-]{1,40}$/', $n) && is_file(dirname($f) . '/' . $n . '.css')) { $names[] = $n; }
        }
        if ($names) { return $names; }
    }
    return ['classic', 'advent', 'easter', 'fortune'];
}

function ca_lang_options(array $codes, string $sel, bool $withEmpty = false): string
{
    $reg = ca_lang_registry()['languages'];
    $o = $withEmpty ? '<option value="">–</option>' : '';
    foreach ($codes as $c) { $o .= '<option value="' . h($c) . '"' . ($c === $sel ? ' selected' : '') . '>' . h(($reg[$c]['flag'] ?? '') . ' ' . ($reg[$c]['name'] ?? $c) . ' (' . $c . ')') . '</option>'; }
    return $o;
}

function ca_page_settings(array $P, string $user): string
{
    $reg = ca_lang_registry()['languages'];
    $base = (string)$P['cfg']['languages']['base'];
    $tl = (string)($_GET['tl'] ?? $base);
    if (!ca_valid_lang_code($tl)) { $tl = $base; }
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            $form = (string)($_POST['form'] ?? '');
            $imgChanges = [];
            if ($form === 'texts') { [$new, $changes] = ca_settings_texts($P, $tl, $_POST); }
            else { [$new, $changes] = ca_settings_apply($P, $_POST); $imgChanges = ca_settings_images($P, $_FILES, $_POST); }
            if ($changes || $imgChanges) {
                if ($changes) { ca_save_config($P['dir'], $new); }
                ca_admin_log($P, $user, 'settings', ['changed' => array_merge($changes, $imgChanges), 'lang' => $form === 'texts' ? $tl : null]);
                $P = ca_load_tenant($P['slug'], false);
                $msg = '<div class="result ok">✅ Gespeichert: ' . h(implode(', ', array_slice(array_merge($changes, $imgChanges), 0, 30))) . '</div>';
            } else {
                $msg = '<div class="result">Keine Änderungen.</div>';
            }
        } catch (RuntimeException $e) {
            $msg = '<div class="result bad">❌ ' . h($e->getMessage()) . '</div>';
        }
    }
    $c = $P['cfg'];
    $g = ca_game($P);
    $f = static fn(string $name, string $label, mixed $val, string $type = 'text', string $extra = '') => '<label class="fld"><span>' . h($label) . '</span>'
        . ($type === 'textarea' ? '<textarea name="' . h($name) . '" rows="4"' . $extra . '>' . h($val) . '</textarea>' : '<input type="' . $type . '" name="' . h($name) . '" value="' . h($val) . '"' . $extra . '>') . '</label>';
    $cb = static fn(string $name, string $label, bool $on) => '<label class="cb"><input type="checkbox" name="' . h($name) . '" value="1"' . ($on ? ' checked' : '') . '> ' . h($label) . '</label>';
    $sel = static fn(string $name, string $label, array $opts, string $cur) => '<label class="fld"><span>' . h($label) . '</span><select name="' . h($name) . '">'
        . implode('', array_map(static fn($k, $v) => '<option value="' . h($k) . '"' . ((string)$k === $cur ? ' selected' : '') . '>' . h($v) . '</option>', array_keys($opts), $opts)) . '</select></label>';
    $avail = ca_available_langs($P);
    $defItems = count(ca_lang($P, ca_default_lang($P))['items']);

    // ---------- Teil B: Texte je Sprache ----------
    $withTexts = array_keys(array_filter($c['texts'], static fn($x) => is_array($x) && array_filter($x, static fn($v) => trim((string)$v) !== '')));
    $tabs = array_values(array_unique(array_merge([$base, ca_default_lang($P)], $withTexts, [$tl])));
    $h = $msg . '<h2>Texte, rechtliche Links & Teilnahmebedingungen je Sprache</h2><p class="muted">Sprache oben wählen – alle Felder darunter gelten nur für diese Sprache: Titel, Untertitel, Footer, Hinweise, Gewinntexte, Gewinnkatalog, Datenschutzerklärung, Impressum und Teilnahmebedingungen. Fehlt ein Text in einer Sprache, wird die Standardsprache (' . h(ca_default_lang($P)) . '), dann die Basissprache (' . h($base) . ') angezeigt. Oberflächentexte und Fragen stehen in den Sprachdateien <code>cyberadvent_app/lang/&lt;code&gt;.json</code>.</p>';
    $h .= '<div class="langtabs">';
    foreach ($tabs as $code) {
        $h .= '<a href="?p=settings&tl=' . h($code) . '"' . ($code === $tl ? ' class="on"' : '') . '>' . h(($reg[$code]['flag'] ?? '🌐') . ' ' . ($reg[$code]['name'] ?? $code)) . (in_array($code, $avail, true) ? '' : ' ⚠️') . '</a>';
    }
    $others = array_values(array_diff(array_keys($reg), $tabs));
    $h .= '<form method="get" class="inline"><input type="hidden" name="p" value="settings"><select name="tl">' . ca_lang_options($others, '') . '</select><button>+ Sprache bearbeiten</button></form></div>';
    if (!in_array($tl, $avail, true)) { $h .= '<p class="warn">⚠️ Für „' . h($tl) . '“ gibt es noch keine Sprachdatei (oder sie ist deaktiviert). Texte können schon gepflegt werden, erscheinen aber erst, wenn <code>lang/' . h($tl) . '.json</code> vorhanden ist.</p>'; }
    $ph = static fn(string $k) => ' placeholder="' . h(ca_text($P, $k, '__none__')) . '"';
    $tv = static fn(string $k) => (string)($c['texts'][$tl][$k] ?? '');
    $h .= '<form method="post" action="?p=settings&tl=' . h($tl) . '" class="settings">' . ca_csrf_field($P, $user) . '<input type="hidden" name="form" value="texts">';
    $h .= '<fieldset><legend>Texte – ' . h(($reg[$tl]['name'] ?? $tl)) . '</legend>'
        . $f('t_title', 'Titel (leer = Standardtitel der Sprachdatei)', $tv('title'), 'text', $ph('title'))
        . $f('t_subtitle', 'Untertitel', $tv('subtitle'), 'text', $ph('subtitle'))
        . $f('t_org_text', 'Organisationstext (Badge über dem Titel)', $tv('org_text'), 'text', $ph('org_text'))
        . $f('t_footer_text', 'Footer-Text', $tv('footer_text'), 'text', $ph('footer_text'))
        . $f('t_notes', 'Organisatorische Hinweise', $tv('notes'), 'textarea', $ph('notes'))
        . $f('t_contact_text', 'Kontakttext', $tv('contact_text'), 'textarea', $ph('contact_text'))
        . $f('t_prize_name', 'Hauptgewinn (Anzeige)', $tv('prize_name'), 'text', $ph('prize_name'))
        . $f('t_prize_description', 'Gewinnbeschreibung', $tv('prize_description'), 'textarea', $ph('prize_description'))
        . $f('t_prize_conditions', 'Ergänzende Gewinnbedingungen', $tv('prize_conditions'), 'textarea', $ph('prize_conditions'))
        . $f('t_prize_deadline', 'Frist für die Meldung', $tv('prize_deadline'), 'text', $ph('prize_deadline')) . '</fieldset>'
        . '<fieldset><legend>Rechtliche Links – ' . h(($reg[$tl]['name'] ?? $tl)) . '</legend><p class="muted full">Eigene Datenschutzerklärung bzw. eigenes Impressum für diese Sprache. Leer = Adresse der Standard-/Basissprache bzw. die allgemeine Adresse unter „Allgemeine Einstellungen → Rechtliche Links“.</p>'
        . $f('t_privacy_url', 'Datenschutzerklärung (https://…)', $tv('privacy_url'), 'url', ' maxlength="500" placeholder="' . h(ca_legal_url($P, 'privacy', $tl)) . '"')
        . $f('t_imprint_url', 'Impressum (https://…)', $tv('imprint_url'), 'url', ' maxlength="500" placeholder="' . h(ca_legal_url($P, 'imprint', $tl)) . '"') . '</fieldset>';
    $h .= '<fieldset><legend>Gewinnkatalog – Bezeichnungen in ' . h(($reg[$tl]['name'] ?? $tl)) . '</legend><p class="muted full">Gewinne einmal anlegen und je Sprache übersetzen. Beim Markieren ausgewählter Lose wird ein Gewinn aus dem Katalog gewählt; die Startseite zeigt ihn in der Sprache der Besucher (Fallback: Standardsprache).</p>';
    foreach ($c['prize_catalog'] as $p) {
        $id = (string)$p['id'];
        $h .= '<label class="fld"><span>' . h($id) . ' – Standard: ' . h(ca_prize_label($P, $id, '', ca_default_lang($P))) . '</span><input name="cat[' . h($id) . ']" maxlength="200" value="' . h((string)($p['texts'][$tl] ?? '')) . '"></label>'
            . '<label class="cb"><input type="checkbox" name="catdel[' . h($id) . ']" value="1"> „' . h($id) . '“ aus dem Katalog löschen</label>';
    }
    $h .= $f('newcat[]', 'Neuer Gewinn (' . $tl . ')', '', 'text', ' maxlength="200" placeholder="z. B. Apple iPhone"') . $f('newcat[]', 'Neuer Gewinn (' . $tl . ')', '', 'text', ' maxlength="200"') . '</fieldset>';
    $rulesAll = ca_rules_all($P);
    $h .= '<fieldset><legend>Teilnahmebedingungen – ' . h(($reg[$tl]['name'] ?? $tl)) . ' (aktuell Version ' . (int)$c['rules_version'] . ')</legend><p class="muted">Jede Änderung erzeugt eine neue Version (alle Sprachen gemeinsam). Leer lassen = Text der Standard-/Basissprache wird angezeigt. Vorlage: „rules_template“ in der Sprachdatei. Formatierung: <code>### Überschrift</code>, <code>**fett**</code>, <code>- Liste</code>.</p>'
        . '<textarea name="rules" rows="16" class="rules" placeholder="' . h(ca_lang($P, $tl)['rules_template'] ?? '') . '">' . h((string)($rulesAll[$tl] ?? '')) . '</textarea>'
        . '<label class="cb"><input type="checkbox" name="rules_from_template" value="1"> Vorlage aus der Sprachdatei übernehmen (überschreibt das Feld)</label></fieldset>';
    $h .= '<button class="primary">Texte für ' . h(($reg[$tl]['name'] ?? $tl)) . ' speichern</button></form>';

    // ---------- Teil A: allgemeine Einstellungen ----------
    $h .= '<h2>Allgemeine Einstellungen</h2><form method="post" enctype="multipart/form-data" class="settings">' . ca_csrf_field($P, $user) . '<input type="hidden" name="form" value="general">';
    $h .= '<p class="muted">Theme, Form der Kästchen, Farben, Logos und Logogrößen: <a href="?p=design">🎨 Design</a> · Texte der Oberfläche und Fragen: <a href="?p=content">📝 Inhalte (JSON)</a></p>';
    $h .= '<fieldset><legend>Ablaufplan</legend>'
        . $f('items', 'Anzahl Elemente/Fragen (1–' . min(CA_MAX_ITEMS, $defItems) . ')', $g['items'], 'number', ' min="1" max="' . min(CA_MAX_ITEMS, $defItems) . '"')
        . $sel('mode', 'Freigabe', ['daily' => 'täglich ein Element (Adventskalender)', 'all' => 'alle Elemente gleichzeitig im Zeitraum'], $g['mode'])
        . $f('start', 'Erster Tag', $g['start'], 'date') . $f('end', 'Letzter Tag (nur „alle gleichzeitig“)', $g['mode'] === 'all' ? $g['end'] : '', 'date')
        . '<p class="muted full">Bei „täglich“ ist Element n am Tag (erster Tag + n − 1) spielbar. Die Sprachdateien enthalten derzeit ' . $defItems . ' Inhalte (Standardsprache).</p></fieldset>';
    $h .= '<fieldset><legend>Sprachen</legend>'
        . '<label class="fld"><span>Standard- und Fallback-Sprache</span><select name="lang_default">' . ca_lang_options($avail, (string)$c['languages']['default']) . '</select></label>'
        . '<label class="fld"><span>Basissprache der Institutionstexte</span><select name="lang_base">' . ca_lang_options(array_keys($reg), $base) . '</select></label>'
        . $f('lang_enabled', 'Angebotene Sprachen (Codes, kommagetrennt; leer = alle vorhandenen)', implode(', ', (array)$c['languages']['enabled']), 'text', ' placeholder="z. B. de, en, fr"')
        . '<p class="muted full">Vorhandene Sprachdateien: ' . h(implode(', ', $avail)) . '. Besucher erhalten automatisch die Sprache ihres Browsers, sonst die Standardsprache, und können oben rechts umschalten.</p></fieldset>';
    $h .= '<fieldset><legend>Ansprechpartner</legend>' . $f('contact_name', 'Name', $c['contact']['name']) . $f('contact_department', 'Institution / Abteilung', $c['contact']['department'])
        . $f('contact_email', 'E-Mail-Adresse', $c['contact']['email'], 'email') . '</fieldset>';
    $h .= '<fieldset><legend>Gewinnspiel & Losziehung</legend>' . $cb('prize_enabled', 'Gewinnspiel anbieten (nach richtiger Antwort wird ein Los gezogen)', (bool)$c['prize']['enabled'])
        . $f('prize_count', 'Anzahl der Preise', $c['prize']['count'], 'number', ' min="1" max="1000"')
        . $f('prize_contact', 'Stelle für Verifizierung/Ausgabe (leer = Ansprechpartner)', $c['prize']['contact']) . $f('prize_contact_email', 'E-Mail dieser Stelle (leer = Ansprechpartner)', $c['prize']['contact_email'], 'email')
        . $f('draw_delay', 'Countdown bis zur Ziehung (Sekunden)', $c['features']['draw_delay'], 'number', ' min="3" max="60"')
        . $f('max_draws', 'Max. Lose je Netzwerk-IP und Tag (0 = unbegrenzt)', $c['features']['max_draws_per_ip_day'], 'number', ' min="0" max="100000"')
        . $f('device_marker_max', 'Gerätemerker: max. Lose je Tag und Gerät/Browser (0 = aus, 1 = Standard)', (int)$c['features']['device_marker_max'], 'number', ' min="0" max="20"')
        . '<label class="fld"><span>Gewinnbild (PNG/JPEG/WebP/SVG, max. 1 MB)</span><input type="file" name="prize_image" accept=".png,.jpg,.jpeg,.webp,.svg"></label>' . $cb('prize_image_remove', 'Gewinnbild entfernen', false)
        . '<p class="muted full">Viele Beschäftigte im Büronetz teilen sich eine öffentliche IP-Adresse – das Tageslimit daher großzügig wählen. Der Gerätemerker ist nur eine Erinnerung im Browser (kein Schutz): z. B. 2 erlauben, wenn ein zweiter Versuch möglich sein soll, falls beim ersten etwas schiefgeht.</p></fieldset>';
    // Infoseite: Sichtbarkeit der Fragen & Antworten (Teilnahmebedingungen bleiben immer sichtbar)
    $Lde = ca_lang($P, 'de');
    $h .= '<fieldset><legend>Infoseite „So funktioniert\'s“: Fragen & Antworten</legend>'
        . $cb('faq_enabled', 'Fragen & Antworten anzeigen (Gesamtschalter)', !empty($c['faq']['enabled']));
    foreach (CA_FAQ_ITEMS as $k => $qk) {
        $note = in_array($k, ['once', 'prize', 'result'], true) ? ' (nur mit Gewinnspiel)' : ($k === 'noprize' ? ' (nur ohne Gewinnspiel)' : ($k === 'notes' ? ' (nur wenn ein Hinweistext eingetragen ist)' : ''));
        $h .= $cb('faq_' . $k, ca_t($Lde, $qk) . $note, !empty($c['faq']['items'][$k] ?? true));
    }
    $h .= '<p class="muted full">Die Spiel- und Teilnahmebedingungen werden auf der Infoseite immer angezeigt.</p></fieldset>';
    $h .= '<fieldset><legend>Footer</legend>' . $f('copyright', 'Copyright-Hinweis (optional)', $c['legal']['copyright']) . '</fieldset>';
    $h .= '<fieldset><legend>Rechtliche Links (allgemein – gilt, wenn für eine Sprache keine eigene Adresse hinterlegt ist)</legend>' . $f('privacy_url', 'Datenschutzerklärung (https://…)', $c['legal']['privacy_url'], 'url') . $f('imprint_url', 'Impressum (https://…)', $c['legal']['imprint_url'], 'url') . '</fieldset>';
    $h .= '<fieldset><legend>Funktionen & Datenschutz</legend>' . $cb('animations', 'Animationen anzeigen', (bool)$c['features']['animations'])
        . $cb('sound', 'Ton-Schalter anbieten (Ton ist für Teilnehmende standardmäßig aus)', (bool)$c['features']['sound'])
        . $cb('referrer', 'Herkunftsseite (nur Hostname) beim Ziehen eines Loses erfassen', (bool)$c['features']['referrer'])
        . $f('intranet_hosts', 'Intranet-Hostnamen (kommagetrennt)', implode(', ', (array)$c['features']['intranet_hosts']))
        . $f('event_days', 'Aufbewahrung Ereignisprotokolle (Tage)', $c['retention']['event_days'], 'number', ' min="7" max="3650"')
        . $cb('auto_delete', 'Abgelaufene Ereignisdateien automatisch löschen', (bool)$c['retention']['auto_delete']) . '</fieldset>';
    return $h . '<button class="primary">Allgemeine Einstellungen speichern</button></form>';
}

/* ---------------------------------------------------------------------
 * Design: Theme, Form, Farben, Logos, Logogrößen, Los-Hintergrund
 * -------------------------------------------------------------------*/
function ca_page_design(array $P, string $user): string
{
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            [$new, $changes] = ca_design_apply($P, $_POST);
            $img = ca_settings_images($P, $_FILES, $_POST);
            if ($changes) { ca_save_config($P['dir'], $new); }
            if ($changes || $img) {
                ca_admin_log($P, $user, 'design', ['changed' => array_merge($changes, $img)]);
                $P = ca_load_tenant($P['slug'], false);
                $msg = '<div class="result ok">✅ Gespeichert: ' . h(implode(', ', array_merge($changes, $img))) . '</div>';
            } else { $msg = '<div class="result">Keine Änderungen.</div>'; }
        } catch (RuntimeException $e) { $msg = '<div class="result bad">❌ ' . h($e->getMessage()) . '</div>'; }
    }
    $c = $P['cfg']; $b = $c['branding'];
    $f = static fn(string $name, string $label, mixed $val, string $type = 'text', string $extra = '') => '<label class="fld"><span>' . h($label) . '</span><input type="' . $type . '" name="' . h($name) . '" value="' . h($val) . '"' . $extra . '></label>';
    $sel = static fn(string $name, string $label, array $opts, string $cur) => '<label class="fld"><span>' . h($label) . '</span><select name="' . h($name) . '">'
        . implode('', array_map(static fn($k, $v) => '<option value="' . h($k) . '"' . ((string)$k === $cur ? ' selected' : '') . '>' . h($v) . '</option>', array_keys($opts), $opts)) . '</select></label>';
    $logo = static function (string $name, string $label, string $hint) use ($P): string {
        $has = ca_has_image($P, $name);
        $mt = 0; foreach (array_keys(CA_IMG_TYPES) as $e) { if (is_file($P['dir'] . '/images/' . $name . '.' . $e)) { $mt = filemtime($P['dir'] . '/images/' . $name . '.' . $e); } }
        return '<div class="logobox"><b>' . h($label) . '</b><div class="thumb">' . ($has ? '<img src="?asset=' . h($name) . '&amp;v=' . $mt . '" alt="">' : '<span class="muted">' . h($hint) . '</span>') . '</div>'
            . '<label class="fld"><span>' . ($has ? 'Ersetzen' : 'Hochladen') . ' (PNG, JPG, WebP, SVG; max. 1 MB)</span><input type="file" name="' . h($name) . '" accept=".png,.jpg,.jpeg,.webp,.svg"></label>'
            . ($has ? '<label class="cb"><input type="checkbox" name="' . h($name) . '_remove" value="1"> entfernen</label>' : '') . '</div>';
    };
    $losCustom = preg_match('/^#[0-9a-f]{6}$/i', (string)($b['los_bg'] ?? '')) === 1;
    $h = $msg . '<p class="muted">Änderungen wirken sofort auf der öffentlichen Seite. Tipp: In der <a href="?p=preview">Vorschau</a> ein Testlos ziehen und Druck/PDF prüfen.</p>'
        . '<form method="post" enctype="multipart/form-data" class="settings">' . ca_csrf_field($P, $user) . '<input type="hidden" name="form" value="design">'
        . '<fieldset><legend>Theme & Form</legend>'
        . $sel('theme', 'Design / Theme (Ornamente & Öffnungsanimation)', ca_theme_options(ca_theme_names()), (string)$c['theme']['name'])
        . $sel('shape', 'Form der Kästchen', CA_SHAPE_LABELS, (string)$c['theme']['shape'])
        . '<p class="muted full">„Klassisch“ = Design der ursprünglichen Vorlage, „Advent modern“ = modernes Design. Eigene Themes: <code>ca-assets/themes/&lt;name&gt;.css</code> + <code>.js</code>.</p></fieldset>'
        . '<fieldset><legend>Farben</legend>'
        . $f('color_main', 'Hauptfarbe (Seitenhintergrund)', $b['color_main'], 'color') . $f('color_accent', 'Akzentfarbe', $b['color_accent'], 'color')
        . '<label class="fld"><span>Hintergrund der Logo-Bänder auf dem Los (Druck/PDF)</span><select name="los_bg_mode"><option value="main"' . (!$losCustom ? ' selected' : '') . '>wie Hauptfarbe (empfohlen, auch für weiße Logos)</option><option value="custom"' . ($losCustom ? ' selected' : '') . '>eigene Farbe</option></select></label>'
        . $f('los_bg', 'Eigene Farbe der Logo-Bänder', $losCustom ? (string)$b['los_bg'] : (string)$b['color_main'], 'color')
        . '<p class="muted full">Das Los bekommt oben (Logos links/rechts, Titel) und unten (Footer-Logo) ein Band in dieser Farbe. Die Schriftfarbe im Band wird automatisch hell oder dunkel gewählt.</p></fieldset>'
        . '<fieldset><legend>Logos</legend><div class="logos full">'
        . $logo('logo_left', 'Logo links (Kopfzeile)', 'Platzhalter') . $logo('logo_right', 'Logo rechts (Kopfzeile)', 'Platzhalter') . $logo('logo_footer', 'Logo im Footer', 'kein Footer-Logo')
        . '</div><p class="muted full">Alle Logos erscheinen auch auf dem gedruckten bzw. als PDF gespeicherten Los: links/rechts im Kopfband, das Footer-Logo im Fußband. Logos werden geprüft (Typ, Inhalt, SVG ohne Skripte/externe Verweise) und lokal gespeichert.</p></fieldset>'
        . '<fieldset><legend>Logogrößen</legend>'
        . $f('logo_size', 'Kopfzeile: Höhe der Logos (Pixel, 20–160)', (int)$b['logo_size'], 'number', ' min="20" max="160"')
        . $f('logo_size_footer', 'Footer: Höhe des Logos (Pixel, 20–240)', (int)$b['logo_size_footer'], 'number', ' min="20" max="240"')
        . $f('los_logo_mm', 'Los (Druck/PDF): Höhe der Logos (Millimeter, 8–40)', (int)$b['los_logo_mm'], 'number', ' min="8" max="40"')
        . '<p class="muted full">Auf Smartphones werden die Kopfzeilen-Logos automatisch auf höchstens 34 Pixel begrenzt, damit das Menü Platz hat.</p></fieldset>'
        . '<button class="primary">Design speichern</button></form>';
    return $h;
}

function ca_design_apply(array $P, array $in): array
{
    $new = $P['cfg'];
    $theme = (string)($in['theme'] ?? '');
    if (!in_array($theme, ca_theme_names(), true)) { throw new RuntimeException('Unbekanntes Theme.'); }
    $shape = (string)($in['shape'] ?? '');
    if (!in_array($shape, CA_SHAPES, true)) { throw new RuntimeException('Unbekannte Form.'); }
    $col = static function (string $k) use ($in): string {
        $v = strtolower(trim((string)($in[$k] ?? '')));
        if (!preg_match('/^#[0-9a-f]{6}$/', $v)) { throw new RuntimeException('Ungültige Farbe (' . $k . ').'); }
        return $v;
    };
    $num = static function (string $k, int $min, int $max, string $label) use ($in): int {
        $v = filter_var($in[$k] ?? null, FILTER_VALIDATE_INT);
        if ($v === false || $v < $min || $v > $max) { throw new RuntimeException($label . ' muss zwischen ' . $min . ' und ' . $max . ' liegen.'); }
        return $v;
    };
    $new['theme'] = ['name' => $theme, 'shape' => $shape];
    $new['branding']['color_main'] = $col('color_main');
    $new['branding']['color_accent'] = $col('color_accent');
    $new['branding']['los_bg'] = ($in['los_bg_mode'] ?? 'main') === 'custom' ? $col('los_bg') : '';
    $new['branding']['logo_size'] = $num('logo_size', 20, 160, 'Logohöhe Kopfzeile');
    $new['branding']['logo_size_footer'] = $num('logo_size_footer', 20, 240, 'Logohöhe Footer');
    $new['branding']['los_logo_mm'] = $num('los_logo_mm', 8, 40, 'Logohöhe auf dem Los');
    return [$new, ca_diff_keys($P['cfg'], $new)];
}

/* ---------------------------------------------------------------------
 * Inhalte & Sprachdateien (JSON) bearbeiten
 *
 * Sicherheit: nur angemeldete Administration + CSRF + gleiche Herkunft (zentral geprüft);
 * gespeichert wird ausschließlich als JSON-Überschreibung dieser Institution unter
 * data/tenants/<x>/lang/<code>.json (außerhalb des Webroots, nie als PHP ausgeführt);
 * die mitgelieferten Programmdateien in cyberadvent_app/lang/ bleiben unverändert.
 * Strenge Strukturprüfung (erlaubte Felder, Typen, Längen, Größe), alle Texte werden
 * auf der Seite als Text ausgegeben (kein HTML). Jede Speicherung legt eine Vorversion
 * im Verlauf ab und wird protokolliert; „Auf Standard zurücksetzen“ löscht die Überschreibung.
 * -------------------------------------------------------------------*/
const CA_LANG_ITEM_FIELDS = ['icon' => 16, 'title' => 200, 'text' => 6000, 'example_title' => 200, 'example' => 3000, 'question' => 600, 'options' => 300, 'correct' => 0, 'explanation' => 3000, 'tip' => 2000];
const CA_LANG_EDIT_MAX = 1048576;

/** Wirksamer Inhalt einer Sprache für diese Institution: Programmdatei + Überschreibung. */
function ca_lang_effective(array $P, string $code): array
{
    $G = ca_lang_json(CA_APP . '/lang/' . $code . '.json');
    $O = ca_read_json($P['dir'] . '/lang/' . $code . '.json');
    if ($G === null && $O === null) {   // neue Sprache: Vorlage aus der Standardsprache
        $D = ca_lang($P, ca_default_lang($P));
        $reg = ca_lang_registry()['languages'][$code] ?? [];
        return ['meta' => ['name' => (string)($reg['name'] ?? $code), 'locale' => $code, 'datetime_format' => (string)($D['meta']['datetime_format'] ?? 'Y-m-d H:i:s')],
                'ui' => $D['ui'], 'rules_template' => $D['rules_template'], 'items' => array_values($D['items'])];
    }
    $G ??= [];
    $E = [];
    if ($G === [] || isset($O['meta'])) { $E['meta'] = array_intersect_key(array_merge((array)($G['meta'] ?? []), (array)($O['meta'] ?? [])), array_flip(['name', 'locale', 'datetime_format'])); }
    $E['ui'] = array_merge((array)($G['ui'] ?? []), (array)($O['ui'] ?? []));
    $E['rules_template'] = (string)(($O['rules_template'] ?? '') !== '' ? $O['rules_template'] : ($G['rules_template'] ?? ''));
    $items = array_values((array)($G['items'] ?? []));
    foreach (array_values((array)($O['items'] ?? [])) as $i => $it) { if (is_array($it)) { $items[$i] = $it; } }
    $E['items'] = $items;
    return $E;
}

/** Prüft bearbeitetes JSON streng. Gibt [bereinigt, Hinweise] zurück oder wirft eine Fehlerliste. */
function ca_lang_validate(array $P, string $code, string $json): array
{
    if (strlen($json) > CA_LANG_EDIT_MAX) { throw new RuntimeException('Zu groß (max. 1 MB).'); }
    try { $d = json_decode($json, true, 8, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING); }
    catch (JsonException $e) { throw new RuntimeException('Kein gültiges JSON: ' . $e->getMessage() . '. Tipp: Kommas zwischen Einträgen, keine Kommas vor } oder ], Texte in "doppelten Anführungszeichen", Zeilenumbruch als \n.'); }
    if (!is_array($d) || array_is_list($d)) { throw new RuntimeException('Erwartet wird ein JSON-Objekt { … } mit den Abschnitten "ui", "items" und optional "rules_template", "meta".'); }
    $err = []; $warn = [];
    $clean = static function ($v, int $max, string $where) use (&$err): string {
        if (!is_string($v)) { $err[] = $where . ': muss ein Text sein.'; return ''; }
        if (!mb_check_encoding($v, 'UTF-8')) { $err[] = $where . ': ungültige Zeichenkodierung.'; return ''; }
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', str_replace("\r\n", "\n", $v)) ?? '';
        if (mb_strlen($v) > $max) { $err[] = $where . ': zu lang (max. ' . $max . ' Zeichen).'; }
        return $v;
    };
    foreach (array_keys($d) as $k) { if (!in_array($k, ['meta', 'ui', 'items', 'rules_template'], true)) { $err[] = 'Unbekannter Abschnitt "' . $k . '".'; } }
    $out = [];
    if (isset($d['meta'])) {
        if (!is_array($d['meta'])) { $err[] = '"meta" muss ein Objekt sein.'; }
        else {
            foreach ($d['meta'] as $k => $v) {
                if (in_array($k, ['code', '_info'], true)) { continue; }
                if (!in_array($k, ['name', 'locale', 'datetime_format'], true)) { $err[] = 'meta: unbekanntes Feld "' . $k . '".'; continue; }
                $v = $clean($v, 60, 'meta.' . $k);
                if ($k === 'datetime_format' && !preg_match('#^[A-Za-z0-9 .,:/\\\\\'()-]{1,60}$#', $v)) { $err[] = 'meta.datetime_format: nur Formatzeichen wie d.m.Y, H:i:s erlaubt.'; }
                if ($k === 'locale' && !preg_match('/^[A-Za-z]{2,3}([-_][A-Za-z0-9]{2,8})*$/', $v)) { $err[] = 'meta.locale: z. B. "de-DE".'; }
                $out['meta'][$k] = $v;
            }
        }
    }
    $known = [];
    foreach (['en', 'de', $code] as $c) { $known += (array)(ca_lang_json(CA_APP . '/lang/' . $c . '.json')['ui'] ?? []); }
    $ref = array_merge((array)(ca_lang_json(CA_APP . '/lang/' . ca_default_lang($P) . '.json')['ui'] ?? []), (array)(ca_lang_json(CA_APP . '/lang/' . $code . '.json')['ui'] ?? []));
    if (isset($d['ui'])) {
        if (!is_array($d['ui']) || ($d['ui'] !== [] && array_is_list($d['ui']))) { $err[] = '"ui" muss ein Objekt { "schlüssel": "Text", … } sein.'; }
        else {
            foreach ($d['ui'] as $k => $v) {
                $k = (string)$k;
                if (!isset($known[$k])) { $err[] = 'ui: unbekannter Schlüssel "' . mb_substr($k, 0, 60) . '" (Tippfehler?).'; continue; }
                $v = $clean($v, 2000, 'ui.' . $k);
                preg_match_all('/\{[a-z_]+\}/', (string)($ref[$k] ?? ''), $m);
                foreach (array_unique($m[0]) as $ph) { if (!str_contains($v, $ph)) { $warn[] = 'ui.' . $k . ': Platzhalter ' . $ph . ' fehlt – an dieser Stelle wird dann kein Wert eingesetzt.'; } }
                $out['ui'][$k] = $v;
            }
        }
    }
    if (isset($d['rules_template'])) { $out['rules_template'] = $clean($d['rules_template'], 30000, 'rules_template'); }
    if (isset($d['items'])) {
        if (!is_array($d['items']) || !array_is_list($d['items'])) { $err[] = '"items" muss eine Liste [ {…}, {…} ] sein.'; }
        else {
            $need = ca_item_count($P);
            if (count($d['items']) < $need) { $err[] = '"items" enthält ' . count($d['items']) . ' Fragen, konfiguriert sind ' . $need . '.'; }
            if (count($d['items']) > CA_MAX_ITEMS) { $err[] = 'Höchstens ' . CA_MAX_ITEMS . ' Fragen.'; }
            foreach ($d['items'] as $i => $it) {
                $w = 'Frage ' . ($i + 1);
                if (!is_array($it) || array_is_list($it)) { $err[] = $w . ': muss ein Objekt { … } sein.'; continue; }
                $o = [];
                foreach ($it as $k => $v) {
                    if (!array_key_exists($k, CA_LANG_ITEM_FIELDS)) { $err[] = $w . ': unbekanntes Feld "' . mb_substr((string)$k, 0, 40) . '".'; continue; }
                    if ($k === 'options') {
                        if (!is_array($v) || !array_is_list($v) || count($v) < 2 || count($v) > 6) { $err[] = $w . ': "options" braucht 2 bis 6 Antworten.'; continue; }
                        $o['options'] = array_map(static fn($x, $j) => $clean($x, 300, $w . ', Antwort ' . ($j + 1)), $v, array_keys($v));
                    } elseif ($k === 'correct') {
                        if ($v !== null && !is_int($v)) { $err[] = $w . ': "correct" muss eine Zahl (0 = erste Antwort) oder null (Umfrage) sein.'; continue; }
                        $o['correct'] = $v;
                    } else { $o[$k] = $clean($v, CA_LANG_ITEM_FIELDS[$k], $w . ', ' . $k); }
                }
                foreach (['title', 'question'] as $req) { if (trim((string)($o[$req] ?? '')) === '') { $err[] = $w . ': "' . $req . '" fehlt.'; } }
                if (!isset($o['options'])) { $err[] = $w . ': "options" fehlt.'; }
                elseif (array_key_exists('correct', $o) && $o['correct'] !== null && ($o['correct'] < 0 || $o['correct'] >= count($o['options']))) { $err[] = $w . ': "correct" = ' . $o['correct'] . ' gibt es nicht (0 bis ' . (count($o['options']) - 1) . ').'; }
                if (!array_key_exists('correct', $o)) { $err[] = $w . ': "correct" fehlt (Index der richtigen Antwort, 0 = erste; null = Umfrage).'; }
                $out['items'][] = $o;
            }
        }
    }
    if ($err) { throw new RuntimeException(implode("\n", array_slice($err, 0, 40)) . (count($err) > 40 ? "\n… und " . (count($err) - 40) . ' weitere' : '')); }
    return [$out, $warn];
}

/** Speichert nur die Abweichungen gegenüber der Programmdatei als Überschreibung der Institution. */
function ca_lang_save_override(array $P, string $code, array $N): array
{
    $G = ca_lang_json(CA_APP . '/lang/' . $code . '.json');
    if ($G === null) { $ov = $N; $changed = ['neue Sprache']; }
    else {
        $ov = []; $changed = [];
        if (isset($N['meta'])) { $m = array_diff_assoc($N['meta'], array_intersect_key((array)($G['meta'] ?? []), $N['meta'])); if ($m) { $ov['meta'] = $m; $changed[] = 'meta'; } }
        $ui = [];
        foreach ((array)($N['ui'] ?? []) as $k => $v) { if (($G['ui'][$k] ?? null) !== $v) { $ui[$k] = $v; } }
        if ($ui) { $ov['ui'] = $ui; $changed[] = count($ui) . ' Oberflächentext(e)'; }
        if (isset($N['rules_template']) && $N['rules_template'] !== (string)($G['rules_template'] ?? '')) { $ov['rules_template'] = $N['rules_template']; $changed[] = 'rules_template'; }
        $gi = array_values((array)($G['items'] ?? [])); $items = []; $nums = [];
        foreach ((array)($N['items'] ?? []) as $i => $it) {
            $same = isset($gi[$i]) && json_encode(ca_ksort_rec($gi[$i])) === json_encode(ca_ksort_rec($it));
            $items[$i] = $same ? null : $it;
            if (!$same) { $nums[] = $i + 1; }
        }
        while ($items && end($items) === null) { array_pop($items); }
        if ($items) { $ov['items'] = $items; $changed[] = 'Fragen ' . implode(', ', $nums); }
    }
    $file = $P['dir'] . '/lang/' . $code . '.json';
    ca_lang_backup($P, $code);
    if ($ov) { ca_write_json($file, $ov); } elseif (is_file($file)) { unlink($file); }
    return $changed ?: ['keine Abweichung zur Programmdatei – Überschreibung entfernt'];
}

function ca_lang_backup(array $P, string $code): void
{
    $file = $P['dir'] . '/lang/' . $code . '.json';
    if (!is_file($file)) { return; }
    $hd = $P['dir'] . '/lang/_history';
    if (!is_dir($hd)) { mkdir($hd, 0700, true); }
    copy($file, $hd . '/' . $code . '-' . ca_utc()->format('Ymd-His') . '.json');
    $all = glob($hd . '/' . $code . '-*.json') ?: [];
    sort($all);
    foreach (array_slice($all, 0, max(0, count($all) - 20)) as $old) { @unlink($old); }
}

function ca_page_content(array $P, string $user): string
{
    $reg = ca_lang_registry()['languages'];
    $code = (string)($_GET['lang'] ?? ca_default_lang($P));
    if (!ca_valid_lang_code($code) || !isset($reg[$code])) { $code = ca_default_lang($P); }
    $file = $P['dir'] . '/lang/' . $code . '.json';
    $msg = ''; $draft = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $act = (string)($_POST['act'] ?? '');
        try {
            if ($act === 'reset') {
                ca_lang_backup($P, $code); @unlink($file);
                ca_admin_log($P, $user, 'lang_reset', ['lang' => $code]);
                $msg = '<div class="result ok">✅ Auf die mitgelieferte Fassung zurückgesetzt (Vorversion im Verlauf).</div>';
            } elseif ($act === 'restore') {
                $name = (string)($_POST['version'] ?? '');
                if (!preg_match('/^' . preg_quote($code, '/') . '-\d{8}-\d{6}\.json$/', $name) || !is_file($P['dir'] . '/lang/_history/' . $name)) { throw new RuntimeException('Version nicht gefunden.'); }
                $raw = (string)file_get_contents($P['dir'] . '/lang/_history/' . $name);
                $chk = json_decode($raw, true, 8);   // Verlauf enthält nur zuvor geprüfte Überschreibungen; Grundprüfung genügt
                if (!is_array($chk) || array_diff(array_keys($chk), ['meta', 'ui', 'items', 'rules_template'])) { throw new RuntimeException('Version ist beschädigt.'); }
                ca_lang_backup($P, $code);
                ca_write_atomic($file, $raw);
                ca_admin_log($P, $user, 'lang_restore', ['lang' => $code, 'version' => $name]);
                $msg = '<div class="result ok">✅ Version ' . h($name) . ' wiederhergestellt.</div>';
            } else {
                $draft = (string)($_POST['json'] ?? '');
                [$N, $warn] = ca_lang_validate($P, $code, $draft);
                $w = $warn ? '<div class="result">⚠️ Hinweise:<br>' . nl2br(h(implode("\n", array_slice($warn, 0, 20)))) . '</div>' : '';
                if ($act === 'check') { $msg = '<div class="result ok">✅ Geprüft: keine Fehler. (Noch nicht gespeichert.)</div>' . $w; }
                else {
                    $changed = ca_lang_save_override($P, $code, $N);
                    ca_admin_log($P, $user, 'lang_edit', ['lang' => $code, 'changed' => $changed]);
                    $msg = '<div class="result ok">✅ Gespeichert (' . h($code) . '): ' . h(implode(', ', $changed)) . '</div>' . $w;
                    $draft = null;
                }
            }
        } catch (RuntimeException $e) {
            $msg = '<div class="result bad">❌ Nicht gespeichert:<br>' . nl2br(h($e->getMessage())) . '</div>';
        }
    }
    $avail = ca_available_langs($P);
    $h = $msg . '<p class="muted">Hier bearbeiten Sie die Texte der Oberfläche (<code>ui</code>), die Fragen (<code>items</code>) und die Vorlage der Teilnahmebedingungen (<code>rules_template</code>) – nur für diese Institution. '
        . 'Gespeichert werden nur Ihre Abweichungen; die mitgelieferten Dateien bleiben unverändert, und Programm-Updates überschreiben Ihre Änderungen nicht. '
        . 'Jede Speicherung wird geprüft, protokolliert und die Vorversion im Verlauf abgelegt.</p>';
    $h .= '<div class="langtabs">';
    foreach (array_values(array_unique(array_merge($avail, [$code]))) as $c) {
        $h .= '<a href="?p=content&amp;lang=' . h($c) . '"' . ($c === $code ? ' class="on"' : '') . '>' . h(($reg[$c]['flag'] ?? '🌐') . ' ' . ($reg[$c]['name'] ?? $c)) . (is_file($P['dir'] . '/lang/' . $c . '.json') ? ' ✎' : '') . '</a>';
    }
    $h .= '</div><form method="get" class="inline"><input type="hidden" name="p" value="content"><label>Weitere Sprache bearbeiten/anlegen: <select name="lang">';
    foreach ($reg as $c => $l) { $h .= '<option value="' . h($c) . '"' . ($c === $code ? ' selected' : '') . '>' . h(($l['flag'] ?? '') . ' ' . ($l['name'] ?? $c)) . '</option>'; }
    $h .= '</select></label> <button>Öffnen</button></form>';
    $isNew = ca_lang_json(CA_APP . '/lang/' . $code . '.json') === null && !is_file($file);
    if ($isNew) { $h .= '<div class="result">Für ' . h($reg[$code]['name'] ?? $code) . ' gibt es noch keine Sprachdatei. Vorlage: Inhalte der Standardsprache – bitte übersetzen und speichern. Danach die Sprache unter <a href="?p=settings">Einstellungen → Sprachen</a> aktivieren, falls dort eine Auswahl gesetzt ist.</div>'; }
    $json = $draft ?? json_encode(ca_lang_effective($P, $code), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $h .= '<form method="post" class="jsonedit">' . ca_csrf_field($P, $user)
        . '<p class="muted">Aufbau einer Frage: <code>icon</code>, <code>title</code>, <code>text</code> (Absätze mit <code>\n\n</code>), <code>example_title</code> (optional), <code>example</code>, <code>question</code>, <code>options</code> (2–6 Antworten), <code>correct</code> (0 = erste Antwort, <code>null</code> = Umfrage), <code>explanation</code>, <code>tip</code>. HTML wird nicht ausgeführt, sondern als Text angezeigt.</p>'
        . '<textarea name="json" id="jsonText" rows="32" spellcheck="false" autocomplete="off">' . h((string)$json) . '</textarea>'
        . '<p id="jsonStatus" class="muted" aria-live="polite"></p>'
        . '<div class="row"><button class="primary" name="act" value="save">Prüfen & speichern</button> <button name="act" value="check">Nur prüfen</button> '
        . '<button type="button" id="jsonDownload" data-name="' . h($P['slug'] . '-' . $code) . '.json">⬇️ Herunterladen</button> '
        . '<label class="filebtn">⬆️ Datei laden <input type="file" id="jsonUpload" accept=".json,application/json"></label></div></form>';
    if (is_file($file)) {
        $h .= '<form method="post" class="inline" data-confirm="Alle eigenen Änderungen für diese Sprache verwerfen? (Die aktuelle Fassung wird im Verlauf gesichert.)">' . ca_csrf_field($P, $user) . '<button name="act" value="reset" class="danger">↺ Auf mitgelieferte Fassung zurücksetzen</button></form>';
    }
    $hist = glob($P['dir'] . '/lang/_history/' . $code . '-*.json') ?: [];
    rsort($hist);
    if ($hist) {
        $h .= '<h2>Verlauf (letzte ' . count($hist) . ')</h2><table class="tbl"><tr><th>Gesichert (UTC)</th><th>Größe</th><th></th></tr>';
        foreach ($hist as $hf) {
            $n = basename($hf);
            preg_match('/-(\d{8})-(\d{6})\.json$/', $n, $m);
            $h .= '<tr><td>' . h(substr($m[1], 6, 2) . '.' . substr($m[1], 4, 2) . '.' . substr($m[1], 0, 4) . ' ' . substr($m[2], 0, 2) . ':' . substr($m[2], 2, 2) . ':' . substr($m[2], 4, 2)) . '</td><td>' . number_format(filesize($hf) / 1024, 1, ',', '.') . ' KB</td>'
                . '<td><form method="post" class="inline" data-confirm="Diese Version wiederherstellen? (Die aktuelle Fassung wird im Verlauf gesichert.)">' . ca_csrf_field($P, $user) . '<input type="hidden" name="version" value="' . h($n) . '"><button name="act" value="restore">Wiederherstellen</button></form></td></tr>';
        }
        $h .= '</table>';
    }
    return $h;
}

function ca_clean_text(string $s, int $max = 2000): string
{
    $s = str_replace("\r\n", "\n", $s);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
    if (!mb_check_encoding($s, 'UTF-8')) { throw new RuntimeException('Ungültige Zeichenkodierung.'); }
    return mb_substr(trim($s), 0, $max);
}

function ca_settings_apply(array $P, array $in): array
{
    $new = $P['cfg'];
    $t = static fn(string $k, int $max = 2000) => ca_clean_text((string)($in[$k] ?? ''), $max);
    $email = $t('contact_email', 254);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { throw new RuntimeException('Ungültige E-Mail-Adresse.'); }
    foreach (['privacy_url', 'imprint_url'] as $u) {
        if (!preg_match('#^https://[^\s"\'<>]{3,500}$#i', $t($u, 500))) { throw new RuntimeException('Rechtliche Links müssen mit https:// beginnen.'); }
    }
    // Ablaufplan
    $defItems = count(ca_lang($P, ca_default_lang($P))['items']);
    $items = (int)($in['items'] ?? 24);
    if ($items < 1 || $items > min(CA_MAX_ITEMS, $defItems)) { throw new RuntimeException('Anzahl Elemente muss zwischen 1 und ' . min(CA_MAX_ITEMS, $defItems) . ' liegen (so viele Inhalte enthält die Sprachdatei der Standardsprache).'); }
    $start = $t('start', 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) { throw new RuntimeException('Ungültiger erster Tag.'); }
    $mode = ($in['mode'] ?? 'daily') === 'all' ? 'all' : 'daily';
    $end = $t('end', 10);
    if ($mode === 'all') {
        if ($end !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) || $end < $start)) { throw new RuntimeException('Letzter Tag muss nach dem ersten Tag liegen.'); }
    }
    $new['game'] = ['items' => $items, 'mode' => $mode, 'start' => $start, 'end' => $mode === 'all' && $end !== '' ? $end : null];
    $new['year'] = (int)substr($start, 0, 4);
    // Sprachen
    $avail = ca_available_langs($P);
    $ld = (string)($in['lang_default'] ?? 'en');
    if (!in_array($ld, $avail, true)) { throw new RuntimeException('Standardsprache muss eine vorhandene Sprachdatei sein.'); }
    $lb = (string)($in['lang_base'] ?? 'de');
    if (!ca_valid_lang_code($lb)) { throw new RuntimeException('Ungültige Basissprache.'); }
    $enabled = array_values(array_unique(array_filter(array_map(static fn($x) => strtolower(trim($x)), explode(',', $t('lang_enabled', 400))), 'ca_valid_lang_code')));
    if ($enabled && !in_array($ld, $enabled, true)) { $enabled[] = $ld; }
    $new['languages'] = ['default' => $ld, 'base' => $lb, 'enabled' => $enabled];
    // Kontakt & Gewinnspiel
    $new['contact'] = ['name' => $t('contact_name', 200), 'department' => $t('contact_department', 200), 'email' => $email];
    $pmail = $t('prize_contact_email', 254);
    if ($pmail !== '' && !filter_var($pmail, FILTER_VALIDATE_EMAIL)) { throw new RuntimeException('Ungültige E-Mail-Adresse der Ausgabestelle.'); }
    $new['prize'] = ['enabled' => !empty($in['prize_enabled']), 'count' => max(1, min(1000, (int)($in['prize_count'] ?? 1))), 'contact' => $t('prize_contact', 300), 'contact_email' => $pmail];
    $new['legal'] = ['privacy_url' => $t('privacy_url', 500), 'imprint_url' => $t('imprint_url', 500), 'copyright' => $t('copyright', 200)];
    $hosts = array_values(array_filter(array_map(static fn($x) => strtolower(trim($x)), explode(',', $t('intranet_hosts', 1000))), static fn($x) => (bool)preg_match('/^[a-z0-9.-]{3,253}$/', $x)));
    $new['features'] = [
        'animations' => !empty($in['animations']), 'sound' => !empty($in['sound']), 'referrer' => !empty($in['referrer']), 'intranet_hosts' => $hosts,
        'draw_delay' => max(3, min(60, (int)($in['draw_delay'] ?? 10))), 'max_draws_per_ip_day' => max(0, min(100000, (int)($in['max_draws'] ?? 300))),
        'device_marker_max' => max(0, min(20, (int)($in['device_marker_max'] ?? 1))),
    ];
    $new['faq'] = ['enabled' => !empty($in['faq_enabled']), 'items' => []];
    foreach (array_keys(CA_FAQ_ITEMS) as $k) { $new['faq']['items'][$k] = !empty($in['faq_' . $k]); }
    $new['retention'] = ['event_days' => max(7, min(3650, (int)($in['event_days'] ?? 180))), 'auto_delete' => !empty($in['auto_delete'])];
    return [$new, ca_diff_keys($P['cfg'], $new)];
}

/** Texte, Gewinnkatalog und Teilnahmebedingungen einer Sprache speichern. */
function ca_settings_texts(array $P, string $tl, array $in): array
{
    $new = $P['cfg'];
    $texts = [];
    foreach (CA_TEXT_KEYS as $k) {
        $max = in_array($k, ['notes', 'contact_text', 'prize_description', 'prize_conditions'], true) ? 4000 : 300;
        $texts[$k] = ca_clean_text((string)($in['t_' . $k] ?? ''), in_array($k, CA_URL_TEXT_KEYS, true) ? 500 : $max);
        if (in_array($k, CA_URL_TEXT_KEYS, true) && $texts[$k] !== '' && !preg_match('#^https://[^\s"\'<>]{3,500}$#i', $texts[$k])) {
            throw new RuntimeException('Rechtliche Links müssen mit https:// beginnen.');
        }
    }
    if (array_filter($texts, static fn($v) => $v !== '')) { $new['texts'][$tl] = $texts; } else { unset($new['texts'][$tl]); }
    // Gewinnkatalog
    $cat = [];
    $del = (array)($in['catdel'] ?? []);
    foreach ($P['cfg']['prize_catalog'] as $p) {
        $id = (string)$p['id'];
        if (!empty($del[$id])) { continue; }
        $txt = ca_clean_text((string)(($in['cat'] ?? [])[$id] ?? ($p['texts'][$tl] ?? '')), 200);
        $p['texts'] = (array)($p['texts'] ?? []);
        if ($txt !== '') { $p['texts'][$tl] = $txt; } else { unset($p['texts'][$tl]); }
        if ($p['texts']) { $cat[] = ['id' => $id, 'texts' => $p['texts']]; }
    }
    foreach ((array)($in['newcat'] ?? []) as $nt) {
        $nt = ca_clean_text((string)$nt, 200);
        if ($nt === '') { continue; }
        $id = 'p' . bin2hex(random_bytes(3));
        $cat[] = ['id' => $id, 'texts' => [$tl => $nt]];
    }
    $new['prize_catalog'] = $cat;
    $changes = ca_diff_keys($P['cfg'], $new);
    // Teilnahmebedingungen (versioniert, alle Sprachen gemeinsam)
    $rules = !empty($in['rules_from_template']) ? (string)(ca_lang($P, $tl)['rules_template'] ?? '') : (string)($in['rules'] ?? '');
    if (!empty($in['rules_from_template'])) {
        $contact = trim(implode(', ', array_filter([(string)$P['cfg']['contact']['name'], (string)$P['cfg']['contact']['department']])) . ($P['cfg']['contact']['email'] ? ' (' . $P['cfg']['contact']['email'] . ')' : ''));
        $L = ca_lang($P, $tl);
        $g = ca_game($P);
        $rules = strtr($rules, ['{INSTITUTION}' => (string)$P['cfg']['institution']['name'], '{START}' => ca_fmt_date($L, $g['start']), '{END}' => ca_fmt_date($L, $g['end']), '{CONTACT}' => $contact]);
    }
    $rules = ca_clean_text($rules, 30000);
    $all = ca_rules_all($P);
    if ($rules !== trim(str_replace("\r\n", "\n", (string)($all[$tl] ?? '')))) {
        if ($rules === '') { unset($all[$tl]); } else { $all[$tl] = $rules; }
        $v = (int)$P['cfg']['rules_version'] + 1;
        ca_write_json($P['dir'] . '/rules/v' . $v . '.json', $all);
        $new['rules_version'] = $v;
        $changes[] = 'rules_version ' . $P['cfg']['rules_version'] . ' → ' . $v . ' (' . $tl . ')';
    }
    return [$new, $changes];
}

function ca_diff_keys(array $old, array $new): array
{
    $a = ca_flatten($old);
    $b = ca_flatten($new);
    $out = [];
    foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
        if (($a[$k] ?? null) !== ($b[$k] ?? null)) { $out[] = $k; }
    }
    return $out;
}

function ca_flatten(array $a, string $p = ''): array
{
    $o = [];
    foreach ($a as $k => $v) {
        if (is_array($v) && !array_is_list($v)) { $o += ca_flatten($v, $p . $k . '.'); }
        else { $o[$p . $k] = $v; }
    }
    return $o;
}

function ca_settings_images(array $P, array $files, array $in): array
{
    $changes = [];
    foreach (['logo_left', 'logo_right', 'logo_footer', 'prize_image'] as $field) {
        if (empty($files[$field]) || ($files[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) { continue; }
        if ($files[$field]['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($files[$field]['tmp_name'])) { throw new RuntimeException('Upload fehlgeschlagen.'); }
        if ($files[$field]['size'] > 1024 * 1024) { throw new RuntimeException('Bild größer als 1 MB.'); }
        ca_store_image($P['dir'], $field === 'prize_image' ? 'prize' : $field, (string)file_get_contents($files[$field]['tmp_name']));
        $changes[] = $field;
    }
    foreach (['logo_left' => 'logo_left', 'logo_right' => 'logo_right', 'logo_footer' => 'logo_footer', 'prize_image' => 'prize'] as $field => $name) {
        if (!empty($in[$field . '_remove']) && ca_has_image($P, $name)) {
            foreach (array_keys(CA_IMG_TYPES) as $e) { @unlink($P['dir'] . '/images/' . $name . '.' . $e); }
            $changes[] = $field . ' entfernt';
        }
    }
    return $changes;
}

/* ---------------------------------------------------------------------
 * Wartung
 * -------------------------------------------------------------------*/
function ca_retention_delete(array $T, int $days): int
{
    $limit = ca_utc()->modify('-' . $days . ' days')->setTimezone(ca_tz($T))->format('Y-m-d');
    $n = 0;
    foreach ([$T['dir'] . '/prod', $T['dir'] . '/test'] as $store) {
        foreach (glob($store . '/events/*.jsonl') ?: [] as $f) {
            if (basename($f, '.jsonl') < $limit) { @unlink($f); $n++; }
        }
    }
    return $n;
}

function ca_page_maint(array $T, array $P, string $user): string
{
    $out = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $do = (string)($_POST['do'] ?? '');
        switch ($do) {
            case 'winners':
                $w = ca_rebuild_winners($T);
                ca_admin_log($P, $user, 'winners_rebuild', ['store' => $T['test'] ? 'test' : 'prod', 'count' => count($w)]);
                $out = '<div class="result ok">✅ Öffentliche Gewinnerliste aus den Losdateien neu aufgebaut (' . count($w) . ' Einträge).</div>';
                break;
            case 'rebuild':
                ca_stats($T, true);
                ca_admin_log($P, $user, 'stats_rebuild', ['store' => $T['test'] ? 'test' : 'prod']);
                $out = '<div class="result ok">✅ Statistik wurde vollständig aus den Ereignisdateien neu aufgebaut.</div>';
                break;
            case 'retention':
                $n = ca_retention_delete($P, (int)$P['cfg']['retention']['event_days']);
                ca_admin_log($P, $user, 'retention_delete', ['files' => $n]);
                $out = '<div class="result ok">✅ ' . $n . ' Ereignisdatei(en) gelöscht.</div>';
                break;
            case 'delete_test':
                ca_rmtree($P['dir'] . '/test');
                ca_admin_log($P, $user, 'delete_test');
                $out = '<div class="result ok">✅ Alle Testdaten gelöscht.</div>';
                break;
            case 'delete_prod':
                if (($_POST['confirm'] ?? '') !== $P['slug']) { $out = '<div class="result bad">❌ Bestätigung stimmt nicht – nichts gelöscht.</div>'; break; }
                ca_rmtree($P['dir'] . '/prod');
                ca_admin_log($P, $user, 'delete_prod');
                $out = '<div class="result ok">✅ Alle produktiven Lose, Gewinner, Ereignisse und Statistiken wurden gelöscht.</div>';
                break;
            case 'backup':
                ca_backup_download($P, $user);
        }
    }
    $csrf = ca_csrf_field($P, $user);
    $q = $T['test'] ? '&store=test' : '';
    $form = static fn(string $do, string $label, string $cls = '', string $extra = '', string $confirm = '') => '<form method="post" action="?p=maint' . h($q) . '" class="inline"' . ($confirm ? ' data-confirm="' . h($confirm) . '"' : '') . '>' . $csrf . '<input type="hidden" name="do" value="' . $do . '">' . $extra . '<button class="' . $cls . '">' . h($label) . '</button></form>';
    $evFiles = count(ca_event_files($T));
    $parts = count(glob($T['store'] . '/lose/*/*.json') ?: []);
    return $out
        . '<section class="panel"><h2>Konsistenz</h2><p>Die Losdateien sind die maßgebliche Quelle. Die öffentliche Gewinnerliste und die Statistik werden daraus bzw. aus den Ereignisdateien erzeugt und lassen sich jederzeit neu aufbauen.</p>'
        . $form('winners', 'Gewinnerliste neu aufbauen') . ' ' . $form('rebuild', 'Statistik neu aufbauen')
        . '<p class="muted">Datenbereich: ' . ($T['test'] ? 'Testdaten' : 'Produktiv') . ' · ' . $parts . ' Lose · ' . $evFiles . ' Ereignisdateien</p></section>'
        . ca_lang_check_html($P)
        . '<section class="panel"><h2>Datensicherung</h2><p>Die Sicherung enthält Konfiguration, <b>mandantenspezifische Geheimnisse</b>, Teilnahmebedingungen, Bilder, alle Lose (mit Prüfziffern), Gewinner und Ereignisse. Bewahre sie verschlüsselt und zugriffsgeschützt auf.</p>'
        . (class_exists('ZipArchive') ? $form('backup', '⬇ Sicherung herunterladen (ZIP)') : '<p class="warn">ZipArchive ist auf diesem Server nicht verfügbar – bitte den Ordner per FTP sichern.</p>')
        . '<p class="muted">Alternativ per FTP: Ordner <code>cyberadvent_app/data/tenants/' . h($P['slug']) . '/</code> vollständig herunterladen.</p></section>'
        . '<section class="panel"><h2>Aufbewahrung & Löschung</h2><p>Aufbewahrungsfrist für Ereignisprotokolle: <b>' . (int)$P['cfg']['retention']['event_days'] . ' Tage</b> (änderbar unter Einstellungen). Hinweis: Gelöschte Ereignisse fehlen danach in der Statistik; Lose und Gewinner bleiben erhalten.</p>'
        . $form('retention', 'Abgelaufene Ereignisdateien jetzt löschen', '', '', 'Ereignisdateien älter als die Aufbewahrungsfrist löschen?') . ' '
        . $form('delete_test', 'Alle Testdaten löschen', '', '', 'Alle Testdaten (Vorschau) löschen?')
        . '<h3>Produktivdaten vollständig löschen (z. B. nach Abschluss des Gewinnspiels)</h3>'
        . $form('delete_prod', 'Endgültig löschen', 'danger', '<input name="confirm" placeholder="zur Bestätigung: ' . h($P['slug']) . '" required> ', 'Wirklich ALLE produktiven Lose, Gewinner und Ereignisse unwiderruflich löschen?')
        . '</section>';
}

function ca_backup_download(array $P, string $user): never
{
    $tmp = $P['dir'] . '/.backup-' . bin2hex(random_bytes(6)) . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::EXCL) !== true) { throw new RuntimeException('Sicherung konnte nicht erstellt werden'); }
    $base = realpath($P['dir']);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $path = $f->getPathname();
        if ($f->isDir() || str_contains($path, '/rl/') || str_contains($path, '/tickets/') || str_ends_with($path, '.lock') || str_contains(basename($path), '.backup-') || str_contains(basename($path), '.tmp-')) { continue; }
        $zip->addFile($path, $P['slug'] . '/' . substr($path, strlen($base) + 1));
    }
    $zip->addFromString($P['slug'] . '/BACKUP-INFO.txt', "CyberAdvent " . CA_VERSION . "\nInstitution: " . $P['cfg']['institution']['name'] . "\nErstellt: " . ca_ts() . "\n\nWiederherstellung: Ordner nach cyberadvent_app/data/tenants/ kopieren (siehe docs/INSTALLATION_HETZNER.md).\n");
    $zip->close();
    ca_admin_log($P, $user, 'backup_download');
    ca_headers();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="cyberadvent-backup-' . $P['slug'] . '-' . date('Ymd-His') . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

function ca_page_log(array $P): string
{
    $lines = is_file($P['dir'] . '/admin_log.jsonl') ? (file($P['dir'] . '/admin_log.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    $lines = array_slice(array_reverse($lines), 0, 500);
    $h = '<p class="muted">Protokoll administrativer Änderungen und Prüfungen (neueste zuerst, max. 500).</p><div class="tablewrap"><table class="t"><thead><tr><th>Zeitpunkt</th><th>Benutzer</th><th>Aktion</th><th>Details</th></tr></thead><tbody>';
    foreach ($lines as $l) {
        $e = json_decode($l, true);
        if (!is_array($e)) { continue; }
        $h .= '<tr><td class="mono">' . h(ca_fmt_ts($P, $e['t'] ?? '')) . '</td><td>' . h($e['u'] ?? '') . '</td><td>' . h($e['a'] ?? '') . '</td><td class="mono small">' . h(json_encode($e['x'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</td></tr>';
    }
    if (!$lines) { $h .= '<tr><td colspan="4" class="muted">Noch keine Einträge</td></tr>'; }
    return $h . '</tbody></table></div>';
}

/* ---------------------------------------------------------------------
 * Administrator-Passwort ändern
 * -------------------------------------------------------------------*/
function ca_page_password(array $P, string $user): string
{
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $cur = (string)($_POST['current'] ?? '');
        $new = (string)($_POST['new'] ?? '');
        $rep = (string)($_POST['repeat'] ?? '');
        if (!password_verify($cur, (string)$P['sec']['admin_hash'])) {
            ca_rate($P, 'admin-fail', 10, 900, true);
            $msg = '<div class="result bad">❌ Das aktuelle Passwort ist falsch.</div>';
        } elseif (mb_strlen($new) < 12 || strlen($new) > 72) {
            $msg = '<div class="result bad">❌ Das neue Passwort muss 12–72 Zeichen lang sein.</div>';
        } elseif (!hash_equals($new, $rep)) {
            $msg = '<div class="result bad">❌ Die neuen Passwörter stimmen nicht überein.</div>';
        } elseif (hash_equals($new, $cur) || strcasecmp($new, $user) === 0) {
            $msg = '<div class="result bad">❌ Bitte ein anderes Passwort wählen.</div>';
        } else {
            ca_locked($P['dir'] . '/secret.lock', static function () use ($P, $new): void {
                $sec = require $P['dir'] . '/secret.php';
                $sec['admin_hash'] = password_hash($new, PASSWORD_BCRYPT, ['cost' => 11]);
                $sec['admin_changed'] = ca_ts();
                ca_write_atomic($P['dir'] . '/secret.php', "<?php\n// CyberAdvent – mandantenspezifische Geheimnisse. NICHT weitergeben, NICHT ändern\n// (sonst werden Codes/Schlüssel ungültig). Für Sicherungen zwingend mitsichern.\nreturn " . var_export($sec, true) . ";\n");
                if (function_exists('opcache_invalidate')) { @opcache_invalidate($P['dir'] . '/secret.php', true); }
            });
            ca_admin_log($P, $user, 'password_changed');
            return '<div class="result ok"><h3>✅ Passwort geändert</h3><p>Dein Browser hat noch das alte Passwort gespeichert. Beim nächsten Klick fragt er erneut – dann mit dem <b>neuen</b> Passwort anmelden (ggf. Browser schließen und neu öffnen).</p></div>';
        }
    }
    return $msg . '<section class="panel"><form method="post" action="?p=password" autocomplete="off">' . ca_csrf_field($P, $user)
        . '<label class="fld"><span>Aktuelles Passwort</span><input type="password" name="current" required autocomplete="current-password"></label>'
        . '<label class="fld"><span>Neues Passwort (12–72 Zeichen, lange Passphrase empfohlen)</span><input type="password" name="new" required minlength="12" maxlength="72" autocomplete="new-password"></label>'
        . '<label class="fld"><span>Neues Passwort wiederholen</span><input type="password" name="repeat" required minlength="12" maxlength="72" autocomplete="new-password"></label>'
        . '<button class="primary">Passwort ändern</button></form><p class="muted">Benutzername bleibt <b>' . h($user) . '</b>. Die Änderung wird im Protokoll vermerkt (ohne Passwort).</p></section>';
}

/* ---------------------------------------------------------------------
 * Sprachdateien prüfen
 * -------------------------------------------------------------------*/
function ca_lang_check_html(array $P): string
{
    $def = ca_default_lang($P);
    $need = ca_item_count($P);
    $D = ca_lang_json(CA_APP . '/lang/' . $def . '.json') ?? [];
    $reg = ca_lang_registry()['languages'];
    $h = '<section class="panel"><h2>Sprachdateien prüfen</h2><p class="muted">Standardsprache: <b>' . h($def) . '</b> · benötigte Elemente: <b>' . $need . '</b>. Fehlende Texte/Elemente werden aus der Standardsprache ergänzt. Die Antwortreihenfolge muss in jeder Sprache zum eigenen <code>correct</code>-Index passen.</p>'
        . '<table class="t"><thead><tr><th>Sprache</th><th class="r">Elemente</th><th class="r">Fehlende UI-Texte</th><th>Abweichende richtige Antwort (Element)</th><th>Teilnahmebedingungen</th></tr></thead><tbody>';
    $rules = ca_rules_all($P);
    foreach (ca_available_langs($P) as $code) {
        $own = [];
        foreach ([CA_APP . '/lang/' . $code . '.json', $P['dir'] . '/lang/' . $code . '.json'] as $f) { if ($d = ca_lang_json($f)) { $own = array_replace_recursive($own, $d); } }
        $items = array_values((array)($own['items'] ?? []));
        $missingUi = array_diff(array_keys((array)($D['ui'] ?? [])), array_keys((array)($own['ui'] ?? [])));
        $mism = [];
        foreach ($items as $i => $it) {
            $ref = $D['items'][$i]['correct'] ?? 'x';
            if (($it['correct'] ?? null) !== $ref) { $mism[] = $i + 1; }
        }
        $h .= '<tr><td>' . h(($reg[$code]['flag'] ?? '') . ' ' . ($reg[$code]['name'] ?? $code)) . '</td><td class="r' . (count($items) < $need ? ' warn' : '') . '">' . count($items) . '</td><td class="r">' . count($missingUi) . '</td><td>' . ($mism ? '<span class="warn">' . h(implode(', ', array_slice($mism, 0, 20))) . '</span>' : '✓') . '</td><td>' . (isset($rules[$code]) ? '✓' : '<span class="muted">Fallback</span>') . '</td></tr>';
    }
    return $h . '</tbody></table><p class="muted">Neue Sprache: <code>lang/en.json</code> kopieren, als <code>lang/&lt;code&gt;.json</code> speichern (z. B. <code>fr.json</code>) und übersetzen. Eigene Inhalte nur für diese Institution: <code>data/tenants/' . h($P['slug']) . '/lang/&lt;code&gt;.json</code> (nur geänderte Schlüssel nötig).</p></section>';
}
