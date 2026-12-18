<?php
/**
 * CyberAdvent – webbasierter Einrichtungsassistent (Logik)
 *
 * Zugriffsschutz:
 *  - Beim allerersten Aufruf wird ein zufälliger Setup-Schlüssel erzeugt und NUR in
 *    cyberadvent_app/data/_platform/SETUP-KEY.txt (außerhalb des Webroots) abgelegt.
 *    Wer ihn per FTP abholen kann, ist als Betreiber legitimiert.
 *  - Mit dem Setup-Schlüssel können Einladungscodes für andere Institutionen erzeugt
 *    werden (einmalig, befristet, nur gehasht gespeichert).
 *  - Kein Cookie, keine Session: Nach erfolgreicher Prüfung wird ein kurzlebiges,
 *    HMAC-signiertes Ticket im Formular mitgeführt.
 */
declare(strict_types=1);
if (!defined('CA_ENTRY')) { http_response_code(403); exit; }

const CA_EUSEC_LOGO = 'https://services.eusec.net/wp-content/uploads/2026/05/Logo_EUSEC_2026_dark_small.png';
const CA_LRA_LOGO = 'https://www.traunstein.com/assets/global/logo/lra_logo_invertiert.svg';

function ca_setup_main(): void
{
    ca_headers();
    if (!ca_is_https() && !ca_https_allowed_insecure()) {
        ca_enforce_https();
    }
    $checks = ca_setup_checks();
    $blocking = array_filter($checks, static fn($c) => $c[0] === 'bad');
    if ($blocking) {
        ca_setup_page('Voraussetzungen nicht erfüllt', '<p class="big">Die Installation wird aus Sicherheitsgründen <b>nicht</b> fortgesetzt, bis alle mit ❌ markierten Punkte behoben sind.</p>' . ca_checks_html($checks) . '<p>Hinweise: siehe <code>docs/INSTALLATION_HETZNER.md</code>.</p>');
    }
    $plat = ca_platform_bootstrap();
    if ($plat === null) {
        ca_setup_page('Setup-Schlüssel erzeugt', '<div class="result ok"><h3>🔑 Ein Setup-Schlüssel wurde erzeugt.</h3><p>Aus Sicherheitsgründen wird er <b>nicht im Browser angezeigt</b>. Lade per FTP/SFTP diese Datei herunter:</p>'
            . '<pre>cyberadvent_app/data/_platform/SETUP-KEY.txt</pre><p>Lade danach diese Seite neu und gib den Schlüssel ein.</p></div>' . ca_checks_html($checks));
    }
    $PT = ['dir' => CA_PLATFORM, 'sec' => ['rl_key' => $plat['rl_key']]];

    $ticket = null;
    $role = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        ca_require_same_origin(false);
        if (isset($_POST['ticket'])) {
            [$role, $inviteId] = ca_ticket_check($plat, (string)$_POST['ticket']);
            $ticket = (string)$_POST['ticket'];
        } elseif (isset($_POST['access'])) {
            if (!ca_rate($PT, 'setup-fail', 10, 900, false)) { throw new CaHttpError(429, 'Zu viele Fehlversuche. Bitte 15 Minuten warten.'); }
            [$role, $inviteId] = ca_access_check($plat, (string)$_POST['access']);
            if ($role === null) {
                ca_rate($PT, 'setup-fail', 10, 900, true);
                usleep(random_int(300000, 800000));
                ca_setup_login('Schlüssel oder Einladungscode ungültig, abgelaufen oder bereits verwendet.', $checks);
            }
            $ticket = ca_ticket_make($plat, $role, $inviteId);
        }
    }
    if ($role === null) { ca_setup_login('', $checks); }

    $action = (string)($_POST['do'] ?? '');
    if ($role === 'operator' && $action === 'invite') { ca_setup_invite($plat, $ticket); }
    if ($action === 'create') { ca_setup_create($plat, $role, $inviteId ?? '', $ticket); }
    if ($role === 'operator' && $action !== 'wizard') { ca_setup_operator_home($plat, $ticket, $checks); }
    ca_setup_wizard($ticket, $role, [], [], $checks);
}

/* ---------------------------------------------------------------------
 * Prüfungen
 * -------------------------------------------------------------------*/
function ca_setup_checks(): array
{
    $c = [];
    $c[] = [version_compare(PHP_VERSION, '8.1.0', '>=') ? (version_compare(PHP_VERSION, '8.3.0', '>=') ? 'ok' : 'warn') : 'bad', 'PHP-Version ' . PHP_VERSION . ' (empfohlen 8.3 oder höher, mindestens 8.1)'];
    foreach (['json', 'mbstring', 'hash', 'ctype', 'pcre'] as $ext) { $c[] = [extension_loaded($ext) ? 'ok' : 'bad', 'PHP-Erweiterung ' . $ext]; }
    $c[] = [function_exists('random_bytes') && function_exists('password_hash') ? 'ok' : 'bad', 'Sichere Zufallszahlen und Passwort-Hashes'];
    $c[] = [extension_loaded('curl') ? 'ok' : 'warn', 'cURL (optional: Logo-Import von URL)'];
    $c[] = [class_exists('ZipArchive') ? 'ok' : 'warn', 'ZipArchive (optional: Sicherung als ZIP)'];
    $c[] = [class_exists('DOMDocument') ? 'ok' : 'warn', 'DOM (optional: zusätzliche SVG-Prüfung)'];
    $c[] = [ini_get('file_uploads') ? 'ok' : 'warn', 'Datei-Uploads erlaubt (für Logos)'];
    $c[] = [ca_is_https() ? 'ok' : (ca_https_allowed_insecure() ? 'warn' : 'bad'), ca_is_https() ? 'HTTPS aktiv' : 'Kein HTTPS' . (ca_https_allowed_insecure() ? ' (nur Testbetrieb erlaubt!)' : '')];
    // Datenverzeichnis
    try {
        ca_mkdir(CA_DATA);
        ca_mkdir(CA_PLATFORM);
        ca_mkdir(CA_TENANTS);
        $probe = CA_PLATFORM . '/.probe-' . bin2hex(random_bytes(4));
        ca_write_atomic($probe, 'x');
        $lockOk = ca_locked($probe . '.lock', static fn() => true);
        @unlink($probe); @unlink($probe . '.lock');
        $c[] = ['ok', 'Datenverzeichnis beschreibbar, atomares Umbenennen möglich'];
        $c[] = [$lockOk ? 'ok' : 'bad', 'Dateisperren (flock) funktionieren'];
    } catch (Throwable $e) {
        $c[] = ['bad', 'Datenverzeichnis cyberadvent_app/data nicht beschreibbar: ' . $e->getMessage()];
    }
    $pub = CA_PUBLIC_DIR;
    $c[] = [is_writable($pub) ? 'ok' : 'bad', 'Öffentliches Verzeichnis beschreibbar (für Kalender-Ordner der Institutionen)'];
    $c[] = [is_file($pub . '/.htaccess') ? 'ok' : 'warn', '.htaccess im öffentlichen Verzeichnis vorhanden'];
    $c[] = [ca_same_owner() ? 'ok' : 'warn', ca_same_owner() ? 'PHP läuft als Dateieigentümer – Daten werden mit 0600/0700 gespeichert' : 'PHP läuft unter anderem Benutzer – Daten werden mit 0660/0770 gespeichert'];
    // Liegen die privaten Daten außerhalb des Webroots?
    $docroot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
    $app = realpath(CA_APP) ?: CA_APP;
    $inside = $docroot !== '' && str_starts_with($app . '/', rtrim($docroot, '/') . '/');
    if (!$inside) {
        $c[] = ['ok', 'Programmkern und Daten liegen außerhalb des Webroots'];
    } else {
        $res = ca_probe_http_access();
        if ($res === 'blocked') { $c[] = ['warn', 'Programmordner liegt im Webroot, direkter Zugriff wird aber nachweislich blockiert (.htaccess). Empfehlung: außerhalb ablegen.']; }
        else { $c[] = ['bad', 'Programmordner liegt im Webroot und der Zugriffsschutz konnte nicht nachgewiesen werden (' . $res . '). Bitte cyberadvent_app/ NEBEN statt IN den Webroot hochladen.']; }
    }
    $c[] = [!ini_get('display_errors') || ini_get('display_errors') === '0' || strtolower((string)ini_get('display_errors')) === 'off' ? 'ok' : 'warn', 'display_errors (wird zur Laufzeit deaktiviert)'];
    return $c;
}

/** Prüft per HTTP, ob eine Datei im Datenordner von außen abrufbar ist. */
function ca_probe_http_access(): string
{
    $docroot = rtrim((string)realpath((string)$_SERVER['DOCUMENT_ROOT']), '/');
    $token = bin2hex(random_bytes(8));
    $file = CA_PLATFORM . '/probe-' . $token . '.txt';
    try { ca_write_atomic($file, 'CA-PROBE-' . $token); @chmod($file, 0644); } catch (Throwable) { return 'Testdatei nicht schreibbar'; }
    $rel = substr((string)realpath($file), strlen($docroot));
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    $url = (ca_is_https() ? 'https://' : 'http://') . $host . str_replace('%2F', '/', rawurlencode($rel));
    $result = 'HTTP-Test nicht möglich';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status >= 400 && $status < 500) { $result = 'blocked'; }
        elseif ($status === 200 && is_string($body) && str_contains($body, 'CA-PROBE-' . $token)) { $result = 'Datei ist öffentlich abrufbar!'; }
        elseif ($status > 0) { $result = 'unerwarteter Status ' . $status; }
    }
    @unlink($file);
    return $result;
}

function ca_checks_html(array $checks): string
{
    $h = '<h2>Systemprüfung</h2><ul class="req">';
    foreach ($checks as [$s, $t]) { $h .= '<li class="' . $s . '">' . h($t) . '</li>'; }
    return $h . '</ul>';
}

/* ---------------------------------------------------------------------
 * Plattform, Zugang, Einladungen
 * -------------------------------------------------------------------*/
function ca_platform_bootstrap(): ?array
{
    $file = CA_PLATFORM . '/platform.json';
    return ca_locked(CA_PLATFORM . '/platform.lock', static function () use ($file): ?array {
        $p = ca_read_json($file);
        if ($p && !empty($p['setup_hash'])) { return $p; }
        $key = ca_fmt_key(ca_rand_b32(CA_KEY_LEN));
        $keep = (bool)($p['allow_insecure_http'] ?? false);
        $p = [
            'version' => CA_VERSION, 'created' => ca_ts(), 'setup_hash' => password_hash(ca_norm($key), PASSWORD_BCRYPT, ['cost' => 11]),
            'ticket_key' => ca_secret(), 'rl_key' => ca_secret(), 'public_dir' => realpath(CA_PUBLIC_DIR), 'allow_insecure_http' => $keep,
        ];
        ca_write_atomic(CA_PLATFORM . '/SETUP-KEY.txt', "CyberAdvent – Setup-Schlüssel (Betreiber)\n\n" . $key . "\n\nNur zur Einrichtung neuer Institutionen und für Einladungen.\nNicht weitergeben. Datei liegt außerhalb des Webroots.\nNeuen Schlüssel erzeugen: platform.json löschen (bestehende Institutionen bleiben erhalten).\n");
        ca_write_json($file, $p);
        return null;
    });
}

function ca_access_check(array $plat, string $input): array
{
    $n = ca_norm($input);
    if (strlen($n) === CA_KEY_LEN && password_verify($n, (string)$plat['setup_hash'])) { return ['operator', '']; }
    // Einladungscode: INV-XXXX-XXXX-XXXX-XXXX (nach Crockford-Normalisierung beginnt er mit "1NV")
    if (str_starts_with($n, '1NV') && strlen($n) === 3 + 16) {
        $hash = hash_hmac('sha256', 'invite|' . $n, (string)$plat['ticket_key']);
        $inv = ca_read_json(CA_PLATFORM . '/invites.json', []) ?? [];
        foreach ($inv as $id => $i) {
            if (hash_equals((string)$i['hash'], $hash) && empty($i['used']) && strtotime((string)$i['expires']) > time()) { return ['invite', (string)$id]; }
        }
    }
    return [null, null];
}

function ca_ticket_make(array $plat, string $role, string $inviteId): string
{
    $payload = $role . '|' . $inviteId . '|' . (time() + 3600);
    return base64_encode($payload) . '.' . hash_hmac('sha256', 'ticket|' . $payload, (string)$plat['ticket_key']);
}

function ca_ticket_check(array $plat, string $ticket): array
{
    $parts = explode('.', $ticket, 2);
    if (count($parts) !== 2) { throw new CaHttpError(403, 'Ungültiges Ticket – bitte neu anmelden.'); }
    $payload = (string)base64_decode($parts[0], true);
    if (!hash_equals(hash_hmac('sha256', 'ticket|' . $payload, (string)$plat['ticket_key']), $parts[1])) { throw new CaHttpError(403, 'Ungültiges Ticket – bitte neu anmelden.'); }
    [$role, $inv, $exp] = array_pad(explode('|', $payload), 3, '');
    if ((int)$exp < time()) { throw new CaHttpError(403, 'Sitzung abgelaufen (60 Minuten) – bitte neu anmelden.'); }
    if ($role === 'invite') {
        $all = ca_read_json(CA_PLATFORM . '/invites.json', []) ?? [];
        if (empty($all[$inv]) || !empty($all[$inv]['used'])) { throw new CaHttpError(403, 'Einladung wurde bereits verwendet.'); }
    }
    return [$role, $inv];
}

function ca_setup_invite(array $plat, string $ticket): never
{
    $label = ca_clean_setup((string)($_POST['label'] ?? ''), 100);
    $days = max(1, min(60, (int)($_POST['days'] ?? 14)));
    $code = 'INV-' . implode('-', str_split(ca_rand_b32(16), 4));
    $id = bin2hex(random_bytes(6));
    ca_locked(CA_PLATFORM . '/platform.lock', static function () use ($plat, $code, $id, $label, $days) {
        $inv = ca_read_json(CA_PLATFORM . '/invites.json', []) ?? [];
        $inv[$id] = ['hash' => hash_hmac('sha256', 'invite|' . ca_norm($code), (string)$plat['ticket_key']), 'label' => $label, 'created' => ca_ts(), 'expires' => gmdate('Y-m-d\TH:i:s\Z', time() + $days * 86400), 'used' => null];
        ca_write_json(CA_PLATFORM . '/invites.json', $inv);
    });
    ca_setup_page('Einladung erstellt', '<div class="result ok"><h3>Einladungscode für ' . h($label ?: 'eine Institution') . '</h3><pre class="big">' . h($code) . '</pre>'
        . '<p>Gültig für <b>eine</b> Einrichtung, ' . $days . ' Tage. Er wird nur jetzt angezeigt. Übermittle ihn auf einem sicheren Weg (z. B. telefonisch) zusammen mit der Adresse dieser Seite.</p></div>'
        . ca_ticket_form($ticket, '', 'Zurück zur Übersicht'));
}

function ca_ticket_form(string $ticket, string $do, string $label, string $extra = ''): string
{
    return '<form method="post" class="inline"><input type="hidden" name="ticket" value="' . h($ticket) . '"><input type="hidden" name="do" value="' . h($do) . '">' . $extra . '<button>' . h($label) . '</button></form>';
}

/* ---------------------------------------------------------------------
 * Seiten
 * -------------------------------------------------------------------*/
function ca_setup_page(string $title, string $body): never
{
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><link rel="icon" href="data:,"><title>' . h($title) . ' – CyberAdvent Einrichtung</title>'
        . '<link rel="stylesheet" href="' . h(CA_ASSETS) . 'admin.css?v=' . CA_VERSION . '"></head><body><header class="ahead"><div><div class="brand">🎄 CyberAdvent · Einrichtungsassistent</div><div class="inst">Version ' . CA_VERSION . '</div></div></header>'
        . '<main class="amain wizard"><h1>' . h($title) . '</h1>' . $body . '</main><script src="' . h(CA_ASSETS) . 'admin.js?v=' . CA_VERSION . '"></script></body></html>';
    exit;
}

function ca_setup_login(string $err, array $checks): never
{
    ca_setup_page('Anmeldung', ($err ? '<div class="result bad">' . h($err) . '</div>' : '')
        . '<section class="panel"><form method="post" autocomplete="off"><label class="fld"><span>Setup-Schlüssel (Betreiber) oder Einladungscode (Institution)</span>'
        . '<input name="access" required maxlength="64" class="codein" spellcheck="false" placeholder="XXXXX-XXXXX-… oder INV-XXXX-…"></label><button class="primary">Weiter</button></form>'
        . '<p class="muted">Der Setup-Schlüssel liegt nach dem ersten Aufruf in <code>cyberadvent_app/data/_platform/SETUP-KEY.txt</code> (nur per FTP erreichbar). Institutionen erhalten vom Betreiber einen einmaligen Einladungscode.</p></section>'
        . ca_checks_html($checks));
}

function ca_setup_operator_home(array $plat, string $ticket, array $checks): never
{
    $tenants = ca_read_json(CA_PLATFORM . '/tenants.json', []) ?? [];
    $inv = ca_read_json(CA_PLATFORM . '/invites.json', []) ?? [];
    $h = '<section class="panel"><h2>Neue Institution</h2>' . ca_ticket_form($ticket, 'wizard', '➕ Einrichtungsassistent starten') . '</section>';
    $h .= '<section class="panel"><h2>Einladung für eine Institution erstellen</h2><form method="post"><input type="hidden" name="ticket" value="' . h($ticket) . '"><input type="hidden" name="do" value="invite">'
        . '<label class="fld"><span>Bezeichnung (z. B. Landratsamt Rosenheim)</span><input name="label" maxlength="100"></label><label class="fld"><span>Gültigkeit in Tagen</span><input type="number" name="days" value="14" min="1" max="60"></label><button>Einladungscode erzeugen</button></form></section>';
    $h .= '<section class="panel"><h2>Eingerichtete Institutionen</h2><table class="t"><thead><tr><th>Institution</th><th>Kalender</th><th>Dashboard</th><th>Erstellt</th></tr></thead><tbody>';
    foreach ($tenants as $slug => $t) {
        $h .= '<tr><td>' . h($t['name']) . '</td><td><a href="' . h($slug) . '/">' . h($slug) . '/</a></td><td class="mono">' . h($slug . '/' . $t['admin_path'] . '/') . '</td><td class="mono">' . h(substr((string)$t['created'], 0, 10)) . '</td></tr>';
    }
    if (!$tenants) { $h .= '<tr><td colspan="4" class="muted">Noch keine</td></tr>'; }
    $h .= '</tbody></table></section><section class="panel"><h2>Einladungen</h2><table class="t"><thead><tr><th>Bezeichnung</th><th>Gültig bis</th><th>Status</th></tr></thead><tbody>';
    foreach ($inv as $i) { $h .= '<tr><td>' . h($i['label']) . '</td><td class="mono">' . h(substr((string)$i['expires'], 0, 10)) . '</td><td>' . ($i['used'] ? 'verwendet für ' . h($i['used']) : (strtotime((string)$i['expires']) < time() ? 'abgelaufen' : 'offen')) . '</td></tr>'; }
    if (!$inv) { $h .= '<tr><td colspan="3" class="muted">Keine</td></tr>'; }
    $h .= '</tbody></table></section>' . ca_checks_html($checks);
    ca_setup_page('Betreiberübersicht', $h);
}

/** Vorlage der Teilnahmebedingungen aus der Sprachdatei (rules_template). */
function ca_default_rules(string $lang): string
{
    $d = ca_lang_json(CA_APP . '/lang/' . (ca_valid_lang_code($lang) ? $lang : 'en') . '.json') ?? ca_lang_json(CA_APP . '/lang/en.json') ?? [];
    return strtr((string)($d['rules_template'] ?? ''), ['{INSTITUTION}' => '[Institution]', '{START}' => '[Start]', '{END}' => '[Ende]', '{CONTACT}' => '[Ansprechpartner]']);
}

function ca_setup_wizard(string $ticket, string $role, array $v, array $err, array $checks): never
{
    $d = static fn(string $k, string $def = '') => array_key_exists($k, $v) ? (string)$v[$k] : $def;
    $e = static fn(string $k) => isset($err[$k]) ? '<span class="fielderr warn">' . h($err[$k]) . '</span>' : '';
    $in = static fn(string $name, string $label, string $def = '', string $type = 'text', string $attr = '', bool $full = false) =>
        '<label class="fld' . ($full ? ' full' : '') . '"><span>' . h($label) . '</span><input type="' . $type . '" id="' . h($name) . '" name="' . h($name) . '" value="' . h($d($name, $def)) . '"' . $attr . '>' . $e($name) . '</label>';
    $ta = static fn(string $name, string $label, string $def = '', int $rows = 3) => '<label class="fld full"><span>' . h($label) . '</span><textarea name="' . h($name) . '" rows="' . $rows . '">' . h($d($name, $def)) . '</textarea>' . $e($name) . '</label>';
    $year = (int)date('Y');   // Standard: aktuelles Jahr (mindestens 2026)
    $stepNames = ['Institution & Ablauf', 'Design', 'Sprachen & Texte', 'Ansprechpartner', 'Gewinnspiel', 'Rechtliches', 'Administrator', 'Abschluss'];
    $reg = ca_lang_registry()['languages'];
    $langFiles = array_values(array_filter(array_keys($reg), static fn($c) => is_file(CA_APP . '/lang/' . $c . '.json')));
    $langOpts = static fn(array $codes, string $sel) => implode('', array_map(static fn($c) => '<option value="' . h($c) . '"' . ($c === $sel ? ' selected' : '') . '>' . h(($reg[$c]['flag'] ?? '') . ' ' . ($reg[$c]['name'] ?? $c)) . '</option>', $codes));
    $maxItems = count((ca_lang_json(CA_APP . '/lang/en.json') ?? [])['items'] ?? []);
    $themes = [];
    foreach (glob(CA_PUBLIC_DIR . '/ca-assets/themes/*.js') ?: [] as $f) { $n = basename($f, '.js'); if (preg_match('/^[a-z0-9_-]{1,40}$/', $n)) { $themes[] = $n; } }
    if (!$themes) { $themes = ['advent']; }
    $selBox = static fn(string $name, string $label, array $opts, string $cur) => '<label class="fld"><span>' . h($label) . '</span><select name="' . h($name) . '" id="' . h($name) . '">'
        . implode('', array_map(static fn($k, $val) => '<option value="' . h($k) . '"' . ((string)$k === $cur ? ' selected' : '') . '>' . h($val) . '</option>', array_keys($opts), $opts)) . '</select></label>';
    $h = (count($err) ? '<div class="result bad">Bitte die markierten Angaben prüfen. (Ausgewählte Dateien müssen ggf. erneut ausgewählt werden.)</div>' : '')
        . '<ol class="steps">' . implode('', array_map(static fn($s, $i) => '<li>' . ($i + 1) . '. ' . h($s) . '</li>', $stepNames, array_keys($stepNames))) . '</ol>'
        . '<form method="post" enctype="multipart/form-data" autocomplete="off"><input type="hidden" name="ticket" value="' . h($ticket) . '"><input type="hidden" name="do" value="create">';
    $h .= '<fieldset class="step panel"><legend>1 – Institution</legend>'
        . $in('inst_name', 'Name der Institution *', '', 'text', ' required maxlength="150" placeholder="Landratsamt Traunstein"', true)
        . $in('inst_short', 'Kurzname', '', 'text', ' maxlength="40" placeholder="LRA TS"')
        . $in('start', 'Erster Tag *', max(2026, $year) . '-12-01', 'date', ' required')
        . $in('items', 'Anzahl Elemente/Fragen/Kästchen *', '24', 'number', ' required min="1" max="' . $maxItems . '"')
        . $selBox('mode', 'Freigabe', ['daily' => 'täglich ein Element (Adventskalender)', 'all' => 'alle Elemente gleichzeitig im Zeitraum'], $d('mode', 'daily'))
        . $in('end', 'Letzter Tag (nur bei „alle gleichzeitig“)', '', 'date')
        . $in('slug', 'Verzeichnisname (URL) *', '', 'text', ' required pattern="[a-z0-9][a-z0-9_\-]{1,46}[a-z0-9]" maxlength="48" placeholder="landratsamt_traunstein"', true)
        . '<p class="muted full">Erlaubt: Kleinbuchstaben, Ziffern, „_“ und „-“ (3–48 Zeichen). Die Kalender-Adresse lautet dann https://' . h((string)($_SERVER['HTTP_HOST'] ?? 'example.de')) . h(rtrim(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/setup.php')), '/')) . '/<b>verzeichnisname</b>/</p></fieldset>';
    $h .= '<fieldset class="step panel"><legend>2 – Design</legend>'
        . $selBox('theme', 'Theme (Ornamente & Öffnungsanimation)', ca_theme_options($themes), $d('theme', 'advent'))
        . $selBox('shape', 'Form der Kästchen', CA_SHAPE_LABELS, $d('shape', 'rounded'))
        . '<label class="fld"><span>Logo links – Datei hochladen</span><input type="file" name="logo_left" accept=".png,.jpg,.jpeg,.webp,.svg"></label>'
        . $in('logo_left_url', '… oder einmalig von URL importieren', CA_EUSEC_LOGO, 'url', ' maxlength="500"')
        . '<label class="fld"><span>Logo rechts – Datei hochladen</span><input type="file" name="logo_right" accept=".png,.jpg,.jpeg,.webp,.svg"></label>'
        . $in('logo_right_url', '… oder einmalig von URL importieren', CA_LRA_LOGO, 'url', ' maxlength="500"')
        . '<p class="muted full">Logos werden bei der Installation geprüft (Typ, Inhalt, max. 1 MB, SVG ohne Skripte/externe Verweise) und <b>lokal gespeichert</b> – der Kalender lädt nie externe Bilder. URL leer lassen = Platzhalter.</p>'
        . $in('color_main', 'Hauptfarbe (Hintergrund)', '#0b1a33', 'color') . $in('color_accent', 'Akzentfarbe', '#e8c26a', 'color') . '</fieldset>';

    // Schritt 3: Sprachen – je angekreuzter Sprache eigene Texte, Links und Teilnahmebedingungen
    $checked = isset($v['langs']) && is_array($v['langs']) ? $v['langs'] : ['de', 'en'];
    $lv = static function (string $code, string $k, string $def = ''): string { $x = $_POST['l'][$code][$k] ?? null; return is_string($x) ? $x : $def; };
    $h .= '<fieldset class="step panel"><legend>3 – Sprachen & Texte</legend><p class="muted full">Welche Sprachen soll der Kalender anbieten? Besucher erhalten automatisch die Sprache ihres Browsers, sonst die Standardsprache, und können oben rechts umschalten. Für jede angekreuzte Sprache erscheinen unten eigene Felder. Sprachen mit ✓ haben bereits eine Übersetzung der Oberfläche und Fragen; andere erscheinen, sobald <code>lang/&lt;code&gt;.json</code> hochgeladen wird.</p>'
        . '<div class="langpick full">';
    foreach ($reg as $code => $l) {
        $has = in_array($code, $langFiles, true);
        $h .= '<label class="cb"><input type="checkbox" name="langs[]" value="' . h($code) . '"' . (in_array($code, $checked, true) ? ' checked' : '') . '> ' . h(($l['flag'] ?? '') . ' ' . ($l['name'] ?? $code)) . ($has ? ' ✓' : '') . '</label>';
    }
    $h .= '</div>' . (isset($err['langs']) ? '<span class="fielderr warn full">' . h($err['langs']) . '</span>' : '')
        . '<label class="fld"><span>Standard- und Fallback-Sprache *</span><select name="lang_default">' . $langOpts($langFiles, $d('lang_default', 'en')) . '</select></label>'
        . '<label class="fld"><span>Basissprache (Sprache der Kontakt- und Gewinntexte in Schritt 4/5)</span><select name="base_lang">' . $langOpts(array_keys($reg), $d('base_lang', 'de')) . '</select></label>';
    foreach ($reg as $code => $l) {
        $name = ($l['flag'] ?? '') . ' ' . ($l['name'] ?? $code);
        $ek = static fn(string $k) => isset($err['l_' . $code . '_' . $k]) ? '<span class="fielderr warn">' . h($err['l_' . $code . '_' . $k]) . '</span>' : '';
        $fld = static fn(string $k, string $label, string $type = 'text', string $attr = '') => '<label class="fld"><span>' . h($label) . '</span><input type="' . $type . '" name="l[' . h($code) . '][' . $k . ']" value="' . h($lv($code, $k)) . '"' . $attr . '>' . $ek($k) . '</label>';
        $h .= '<fieldset class="inner langblock full" data-lang="' . h($code) . '"><legend>' . h($name) . '</legend>'
            . $fld('title', 'Titel (leer = Standardtitel der Sprachdatei)', 'text', ' maxlength="200"')
            . $fld('subtitle', 'Untertitel (leer = Standard)', 'text', ' maxlength="300"')
            . $fld('org_text', 'Organisationstext (Badge über dem Titel)', 'text', ' maxlength="200"')
            . $fld('footer_text', 'Footer-Text', 'text', ' maxlength="500"')
            . $fld('privacy_url', 'Datenschutzerklärung (leer = allgemeine Adresse aus Schritt 6)', 'url', ' maxlength="500"')
            . $fld('imprint_url', 'Impressum (leer = allgemeine Adresse aus Schritt 6)', 'url', ' maxlength="500"')
            . '<label class="fld full"><span>Spiel- und Teilnahmebedingungen (' . h($l['name'] ?? $code) . ') – Platzhalter [Institution], [Start], [Ende], [Ansprechpartner] werden ersetzt. Vor einem echten Gewinnspiel rechtlich prüfen lassen.</span>'
            . '<textarea name="l[' . h($code) . '][rules]" rows="12">' . h($lv($code, 'rules', ca_default_rules($code))) . '</textarea></label></fieldset>';
    }
    $h .= '</fieldset>';
    $h .= '<fieldset class="step panel"><legend>4 – Ansprechpartner</legend>'
        . $in('contact_name', 'Name *', '', 'text', ' required maxlength="200"') . $in('contact_department', 'Institution bzw. Abteilung', '', 'text', ' maxlength="200"')
        . $in('contact_email', 'E-Mail-Adresse *', '', 'email', ' required maxlength="254"') . $ta('contact_text', 'Optionaler Kontakttext (in der Basissprache)') . '</fieldset>';
    $pzOn = $d('prize_enabled', '1') === '1';
    $h .= '<fieldset class="step panel"><legend>5 – Gewinnspiel</legend><div class="full"><b>Soll ein Gewinnspiel angeboten werden?</b><br>'
        . '<label class="cb"><input type="checkbox" id="prize_enabled" name="prize_enabled" value="1"' . ($pzOn ? ' checked' : '') . '> Ja, Gewinnspiel anbieten (ohne Haken: reines Lernspiel)</label></div>'
        . '<div id="prizeFields" class="full"><fieldset class="inner">'
        . $in('prize_name', 'Name des Gewinns in der Basissprache (wird im Gewinnkatalog angelegt; Übersetzungen später im Dashboard)', 'Apple iPhone', 'text', ' maxlength="200"') . $in('prize_count', 'Anzahl der Preise', '1', 'number', ' min="1" max="1000"')
        . $ta('prize_description', 'Beschreibung', 'Jede richtig gelöste Mission ergibt ein Los. Unter allen Losen werden Lose ausgewählt und hier veröffentlicht.')
        . '<label class="fld"><span>Optionales Gewinnbild</span><input type="file" name="prize_image" accept=".png,.jpg,.jpeg,.webp,.svg"></label>'
        . $in('prize_contact', 'Stelle für Verifizierung/Ausgabe (leer = Ansprechpartner aus Schritt 3)', '', 'text', ' maxlength="300"')
        . $in('prize_contact_email', 'E-Mail dieser Stelle (leer = wie Schritt 3)', '', 'email', ' maxlength="254"')
        . $in('prize_deadline', 'Frist für die Meldung', '', 'text', ' maxlength="100" placeholder="z. B. 09.01.' . (max(2026, $year) + 1) . '"')
        . $ta('prize_conditions', 'Ergänzende Bedingungen') . '</fieldset></div></fieldset>';
    $h .= '<fieldset class="step panel"><legend>6 – Rechtliches & Datenschutz</legend><p class="muted full">Allgemeine Adressen – gelten für alle Sprachen ohne eigene Adresse aus Schritt 3.</p>'
        . $in('privacy_url', 'Datenschutzerklärung (allgemein) *', 'https://bay-sec.de/dach/datenschutzerklaerung/', 'url', ' required maxlength="500"', true)
        . $in('imprint_url', 'Impressum (allgemein) *', 'https://bay-sec.de/dach/impressum/', 'url', ' required maxlength="500"', true)
        . '<label class="cb full"><input type="checkbox" name="referrer" value="1"' . ($d('referrer', '1') === '1' ? ' checked' : '') . '> Herkunftsseite (nur Hostname) beim Ziehen eines Loses erfassen – in der Datenschutzerklärung erwähnen</label>'
        . $in('intranet_hosts', 'Intranet-Hostnamen (kommagetrennt, optional)', '', 'text', ' maxlength="1000" placeholder="intranet.lra-ts.de"', true) . '</fieldset>';
    $h .= '<fieldset class="step panel"><legend>7 – Administratorzugang</legend>'
        . $in('admin_user', 'Benutzername *', 'admin', 'text', ' required pattern="[A-Za-z0-9._\-]{3,32}" maxlength="32" autocomplete="off"')
        . '<span></span>' . $in('admin_pw', 'Passwort * (mind. 12 Zeichen)', '', 'password', ' required minlength="12" maxlength="72" autocomplete="new-password"')
        . $in('admin_pw2', 'Passwort wiederholen *', '', 'password', ' required minlength="12" maxlength="72" autocomplete="new-password"')
        . '<p class="muted full">Das Passwort wird nur als bcrypt-Hash gespeichert (12–72 Zeichen; eine lange Passphrase ist ideal). Die Anmeldung erfolgt per HTTP-Basic-Auth über HTTPS (ohne Cookies) unter einem zufälligen Dashboard-Pfad, der nirgends verlinkt wird.</p></fieldset>';
    $h .= '<fieldset class="step panel"><legend>8 – Installation abschließen</legend><p class="full">Beim Abschließen werden alle Angaben geprüft, der Instanzordner und die Konfiguration erstellt, mandantenspezifische Geheimnisse erzeugt, sichere Berechtigungen gesetzt, der Administrationszugang eingerichtet und ein Installationstest durchgeführt.</p>'
        . '<p class="full muted">Der Vorschaumodus ist nach der Installation <b>aus</b>. Aktivierung über <code>config.php</code> der Institution (siehe Handbuch).</p></fieldset>';
    $h .= '<div class="wnav"><button type="button" id="wPrev">‹ Zurück</button><button type="button" id="wNext">Weiter ›</button><button class="primary" id="wSubmit">✅ Installation abschließen</button></div></form>';
    if ($role === 'operator') { $h .= ca_ticket_form($ticket, '', '← Betreiberübersicht'); }
    ca_setup_page('Neue Institution einrichten', $h);
}

/* ---------------------------------------------------------------------
 * Anlegen
 * -------------------------------------------------------------------*/
function ca_clean_setup(string $s, int $max): string
{
    $s = str_replace("\r\n", "\n", $s);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
    if (!mb_check_encoding($s, 'UTF-8')) { return ''; }
    return mb_substr(trim($s), 0, $max);
}

function ca_setup_create(array $plat, string $role, string $inviteId, string $ticket): never
{
    $v = [];
    foreach ($_POST as $k => $val) { if (is_string($val) && !in_array($k, ['admin_pw', 'admin_pw2', 'ticket'], true)) { $v[$k] = $val; } }
    $t = static fn(string $k, int $max = 2000) => ca_clean_setup((string)($_POST[$k] ?? ''), $max);
    $err = [];
    $name = $t('inst_name', 150);
    if ($name === '') { $err['inst_name'] = 'Pflichtfeld'; }
    $start = $t('start', 10);
    if (!preg_match('/^(20[2-9]\d)-\d{2}-\d{2}$/', $start)) { $err['start'] = 'Ungültiges Datum'; }
    $year = (int)substr($start, 0, 4);
    $maxItems = count((ca_lang_json(CA_APP . '/lang/en.json') ?? [])['items'] ?? []);
    $items = (int)($_POST['items'] ?? 24);
    if ($items < 1 || $items > min(CA_MAX_ITEMS, $maxItems)) { $err['items'] = '1 bis ' . min(CA_MAX_ITEMS, $maxItems) . ' (so viele Inhalte enthalten die Sprachdateien)'; }
    $mode = ($_POST['mode'] ?? 'daily') === 'all' ? 'all' : 'daily';
    $end = $t('end', 10);
    if ($mode === 'all' && $end !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) || $end < $start)) { $err['end'] = 'Muss nach dem ersten Tag liegen'; }
    $reg = ca_lang_registry()['languages'];
    $langs = array_values(array_unique(array_filter((array)($_POST['langs'] ?? []), static fn($c) => ca_valid_lang_code($c) && isset($reg[$c]))));
    if (!$langs) { $err['langs'] = 'Bitte mindestens eine Sprache wählen'; }
    $langDefault = ca_valid_lang_code($_POST['lang_default'] ?? null) && is_file(CA_APP . '/lang/' . $_POST['lang_default'] . '.json') ? (string)$_POST['lang_default'] : 'en';
    if ($langs && !in_array($langDefault, $langs, true)) { $langs[] = $langDefault; }
    $textLang = ca_valid_lang_code($_POST['base_lang'] ?? null) ? (string)$_POST['base_lang'] : ($langs[0] ?? 'de');
    if ($langs && !in_array($textLang, $langs, true)) { $langs[] = $textLang; }
    $v['langs'] = $langs;
    $perLang = [];
    foreach ($langs as $code) {
        $lin = is_array($_POST['l'][$code] ?? null) ? $_POST['l'][$code] : [];
        $g = static fn(string $k, int $max) => ca_clean_setup(is_string($lin[$k] ?? null) ? $lin[$k] : '', $max);
        $row = ['title' => $g('title', 200), 'subtitle' => $g('subtitle', 300), 'org_text' => $g('org_text', 200), 'footer_text' => $g('footer_text', 500),
                'privacy_url' => $g('privacy_url', 500), 'imprint_url' => $g('imprint_url', 500), 'rules' => $g('rules', 30000)];
        foreach (['privacy_url', 'imprint_url'] as $u) {
            if ($row[$u] !== '' && !preg_match('#^https://[^\s"\'<>]{3,500}$#i', $row[$u])) { $err['l_' . $code . '_' . $u] = 'Muss mit https:// beginnen'; }
        }
        $perLang[$code] = $row;
    }
    $theme = preg_match('/^[a-z0-9_-]{1,40}$/', (string)($_POST['theme'] ?? '')) && is_file(CA_PUBLIC_DIR . '/ca-assets/themes/' . $_POST['theme'] . '.js') ? (string)$_POST['theme'] : 'advent';
    $shape = in_array($_POST['shape'] ?? '', CA_SHAPES, true) ? (string)$_POST['shape'] : 'rounded';
    $slug = strtolower($t('slug', 48));
    if (!ca_valid_slug($slug)) { $err['slug'] = 'Ungültig oder reserviert (3–48 Zeichen: a–z, 0–9, _ und -; keine doppelten Trennzeichen)'; }
    elseif (file_exists(CA_TENANTS . '/' . $slug) || file_exists(CA_PUBLIC_DIR . '/' . $slug)) { $err['slug'] = 'Dieser Verzeichnisname ist bereits vergeben'; }
    $email = $t('contact_email', 254);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $err['contact_email'] = 'Ungültige E-Mail-Adresse'; }
    if ($t('contact_name', 200) === '') { $err['contact_name'] = 'Pflichtfeld'; }
    foreach (['privacy_url', 'imprint_url'] as $u) { if (!preg_match('#^https://[^\s"\'<>]{3,500}$#i', $t($u, 500))) { $err[$u] = 'Muss mit https:// beginnen'; } }
    foreach (['color_main', 'color_accent'] as $c) { if (!preg_match('/^#[0-9a-fA-F]{6}$/', $t($c, 7))) { $err[$c] = 'Ungültige Farbe'; } }
    $user = $t('admin_user', 32);
    if (!preg_match('/^[A-Za-z0-9._-]{3,32}$/', $user)) { $err['admin_user'] = '3–32 Zeichen: Buchstaben, Ziffern, . _ -'; }
    $pw = (string)($_POST['admin_pw'] ?? '');
    if (mb_strlen($pw) < 12) { $err['admin_pw'] = 'Mindestens 12 Zeichen'; }
    elseif (strlen($pw) > 72) { $err['admin_pw'] = 'Höchstens 72 Byte (bcrypt-Grenze)'; }
    elseif (!hash_equals($pw, (string)($_POST['admin_pw2'] ?? ''))) { $err['admin_pw2'] = 'Passwörter stimmen nicht überein'; }
    elseif (strcasecmp($pw, $user) === 0 || stripos($pw, $slug) !== false) { $err['admin_pw'] = 'Passwort darf Benutzer- oder Verzeichnisnamen nicht enthalten'; }
    $pmail = $t('prize_contact_email', 254);
    if ($pmail !== '' && !filter_var($pmail, FILTER_VALIDATE_EMAIL)) { $err['prize_contact_email'] = 'Ungültige E-Mail-Adresse'; }
    if ($err) { ca_setup_wizard($ticket, $role, $v, $err, []); }

    $contactLine = trim($t('contact_name', 200) . ($t('contact_department', 200) !== '' ? ', ' . $t('contact_department', 200) : '') . ' (' . $email . ')');
    $endDate = $mode === 'all' && $end !== '' ? $end : ca_add_days($start, $items - 1);
    $rules = [];
    $texts = [];
    foreach ($perLang as $code => $row) {
        $Ltmp = ['meta' => (ca_lang_json(CA_APP . '/lang/' . $code . '.json') ?? ca_lang_json(CA_APP . '/lang/en.json') ?? [])['meta'] ?? []];
        if ($row['rules'] !== '') {
            $rules[$code] = strtr($row['rules'], ['[Institution]' => $name, '[Ansprechpartner]' => $contactLine, '[Start]' => ca_fmt_date($Ltmp, $start), '[Ende]' => ca_fmt_date($Ltmp, $endDate)]);
        }
        unset($row['rules']);
        if ($code === $textLang) {
            $row += ['notes' => '', 'contact_text' => $t('contact_text'), 'prize_name' => $t('prize_name', 200), 'prize_description' => $t('prize_description'),
                     'prize_conditions' => $t('prize_conditions'), 'prize_deadline' => $t('prize_deadline', 100)];
        }
        $row = array_filter($row, static fn($x) => $x !== '');
        if ($row) { $texts[$code] = $row; }
    }
    $hosts = array_values(array_filter(array_map(static fn($x) => strtolower(trim($x)), explode(',', $t('intranet_hosts', 1000))), static fn($x) => (bool)preg_match('/^[a-z0-9.-]{3,253}$/', $x)));
    $adminPath = 'intern-' . strtolower(ca_rand_b32(16));

    $cfg = array_replace_recursive(ca_default_config(), [
        'year' => $year,
        'institution' => ['name' => $name, 'short' => $t('inst_short', 40)],
        'game' => ['items' => $items, 'mode' => $mode, 'start' => $start, 'end' => $mode === 'all' && $end !== '' ? $end : null],
        'theme' => ['name' => $theme, 'shape' => $shape],
        'languages' => ['default' => $langDefault, 'base' => $textLang, 'enabled' => $langs],
        'branding' => ['color_main' => strtolower($t('color_main', 7)), 'color_accent' => strtolower($t('color_accent', 7))],
        'contact' => ['name' => $t('contact_name', 200), 'department' => $t('contact_department', 200), 'email' => $email],
        'prize' => [
            'enabled' => !empty($_POST['prize_enabled']), 'count' => max(1, min(1000, (int)($_POST['prize_count'] ?? 1))),
            'contact' => $t('prize_contact', 300), 'contact_email' => $pmail,
        ],
        'legal' => ['privacy_url' => $t('privacy_url', 500), 'imprint_url' => $t('imprint_url', 500)],
        'features' => ['referrer' => !empty($_POST['referrer']), 'intranet_hosts' => $hosts],
        'admin' => ['path' => $adminPath, 'user' => $user],
    ]);
    $cfg['features']['intranet_hosts'] = $hosts;
    $cfg['texts'] = $texts;
    $cfg['languages']['enabled'] = $langs;
    $cfg['prize_catalog'] = $t('prize_name', 200) !== '' ? [['id' => 'p1', 'texts' => [$textLang => $t('prize_name', 200)]]] : [];

    $notes = [];
    $result = ca_locked(CA_PLATFORM . '/platform.lock', static function () use ($slug, $cfg, $pw, $rules, $textLang, $name, $adminPath, $role, $inviteId, &$notes): array {
        $tdir = CA_TENANTS . '/' . $slug;
        $pdir = CA_PUBLIC_DIR . '/' . $slug;
        if (file_exists($tdir) || file_exists($pdir)) { throw new CaHttpError(409, 'Verzeichnisname wurde soeben vergeben.'); }
        if ($role === 'invite') {
            $inv = ca_read_json(CA_PLATFORM . '/invites.json', []) ?? [];
            if (empty($inv[$inviteId]) || !empty($inv[$inviteId]['used'])) { throw new CaHttpError(403, 'Einladung bereits verwendet.'); }
        }
        // 1. Instanzordner + Berechtigungen
        foreach (['', '/prod', '/rules', '/images', '/rl'] as $sub) { ca_mkdir($tdir . $sub); }
        file_put_contents($tdir . '/.htaccess', "Require all denied\n");
        // 2. Geheimnisse (eigene Datei, nie über das Dashboard bearbeitet)
        $sec = [
            'key_pepper' => ca_secret(), 'code_key' => ca_secret(), 'test_code_key' => ca_secret(),
            'csrf_key' => ca_secret(), 'rl_key' => ca_secret(),
            // bcrypt statt Argon2id: Basic-Auth prüft bei JEDER Anfrage – bcrypt braucht kaum RAM (Shared Hosting)
            'admin_hash' => password_hash($pw, PASSWORD_BCRYPT, ['cost' => 11]),
            'created' => ca_ts(),
        ];
        ca_write_atomic($tdir . '/secret.php', "<?php\n// CyberAdvent – mandantenspezifische Geheimnisse. NICHT weitergeben, NICHT ändern\n// (sonst werden Codes/Schlüssel ungültig). Für Sicherungen zwingend mitsichern.\nreturn " . var_export($sec, true) . ";\n");
        // 3. Konfiguration + Teilnahmebedingungen v1
        ca_save_config($tdir, $cfg);
        ca_write_json($tdir . '/rules/v1.json', $rules);
        // 4. Bilder (Fehler sind nicht fatal → Platzhalter)
        foreach (['logo_left' => 'logo_left', 'logo_right' => 'logo_right', 'prize_image' => 'prize'] as $field => $target) {
            try {
                if (!empty($_FILES[$field]) && ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($_FILES[$field]['tmp_name'])) {
                    if ($_FILES[$field]['size'] > 1024 * 1024) { throw new RuntimeException('größer als 1 MB'); }
                    ca_store_image($tdir, $target, (string)file_get_contents($_FILES[$field]['tmp_name']));
                    $notes[] = 'ok|' . $field . ' hochgeladen';
                } elseif ($field !== 'prize_image' && trim((string)($_POST[$field . '_url'] ?? '')) !== '') {
                    ca_store_image($tdir, $target, ca_fetch_image_url(trim((string)$_POST[$field . '_url'])));
                    $notes[] = 'ok|' . $field . ' von URL importiert und lokal gespeichert';
                }
            } catch (Throwable $e) {
                $notes[] = 'warn|' . $field . ': ' . $e->getMessage() . ' – Platzhalter wird verwendet, später im Dashboard hochladen.';
            }
        }
        // 5. Öffentliche Einstiegsdateien (winzig; der Programmcode bleibt zentral)
        $app = realpath(CA_APP);
        $stub = static fn(string $entry, string $assets) => "<?php\n// CyberAdvent – automatisch erzeugte Einstiegsdatei. Nicht bearbeiten.\n// Der gesamte Programmcode liegt zentral in cyberadvent_app/ (außerhalb des Webroots).\n"
            . "define('CA_ENTRY', " . var_export($entry, true) . ");\ndefine('CA_TENANT', " . var_export($slug, true) . ");\ndefine('CA_ASSETS', " . var_export($assets, true) . ");\nrequire " . var_export($app . '/core.php', true) . ";\nca_main();\n";
        foreach ([$pdir, $pdir . '/' . $adminPath] as $dir) {
            if (!@mkdir($dir, 0755) && !is_dir($dir)) { throw new RuntimeException('Öffentlicher Ordner kann nicht angelegt werden.'); }
        }
        ca_write_atomic($pdir . '/index.php', $stub('public', '../ca-assets/'));
        ca_write_atomic($pdir . '/' . $adminPath . '/index.php', $stub('admin', '../../ca-assets/'));
        foreach ([$pdir . '/index.php', $pdir . '/' . $adminPath . '/index.php'] as $f) { @chmod($f, 0644); }
        // 6. Installationstest
        $T = ca_load_tenant($slug, false);
        $nr = ca_make_losnr($T, 5);
        $parsed = ca_parse_losnr(strtolower(str_replace('-', ' ', $nr)));
        if (!$parsed || $parsed['canon'] !== $nr) { throw new RuntimeException('Installationstest: Losnummernformat fehlerhaft'); }
        ca_ticket_parse($T, ca_draw_ticket($T, 5));
        $probe = $T['store'] . '/.install-test';
        ca_write_atomic($probe, 'ok');
        $lockOk = ca_locked($probe . '.lock', static fn() => true);
        if (!$lockOk || file_get_contents($probe) !== 'ok') { throw new RuntimeException('Installationstest: Speicher fehlerhaft'); }
        @unlink($probe); @unlink($probe . '.lock');
        if (count(ca_items($T, ca_default_lang($T))) !== ca_item_count($T)) { throw new RuntimeException('Installationstest: Inhalte unvollständig'); }
        $notes[] = 'ok|Installationstest bestanden (Konfiguration, Geheimnisse, Speicher, Sperren, Losnummern, Ziehungstickets, Sprachdateien und Inhalte)';
        // 7. Registrieren
        $reg = ca_read_json(CA_PLATFORM . '/tenants.json', []) ?? [];
        $reg[$slug] = ['name' => $name, 'admin_path' => $adminPath, 'created' => ca_ts(), 'via' => $role];
        ca_write_json(CA_PLATFORM . '/tenants.json', $reg);
        if ($role === 'invite') {
            $inv = ca_read_json(CA_PLATFORM . '/invites.json', []) ?? [];
            $inv[$inviteId]['used'] = $slug;
            ca_write_json(CA_PLATFORM . '/invites.json', $inv);
        }
        return ['slug' => $slug, 'admin' => $adminPath];
    });

    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    $base = (ca_is_https() ? 'https://' : 'http://') . $host . rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';
    $pub = $base . $result['slug'] . '/';
    $adm = $pub . $result['admin'] . '/';
    $h = '<div class="result ok"><h3>🎉 Installation abgeschlossen</h3><dl><dt>Institution</dt><dd>' . h($name) . '</dd><dt>Öffentlicher Kalender</dt><dd><a href="' . h($pub) . '">' . h($pub) . '</a></dd>'
        . '<dt>Administrator-Dashboard</dt><dd class="mono">' . h($adm) . '</dd><dt>Benutzername</dt><dd>' . h($user) . '</dd></dl>'
        . '<p class="note">Bitte die Dashboard-Adresse jetzt sicher notieren (Passwortmanager). Sie wird nirgends verlinkt. Der Pfad allein gewährt keinen Zugriff – zusätzlich sind Benutzername und Passwort nötig.</p></div>';
    $h .= '<ul class="req">';
    foreach ($notes as $n) { [$s, $txt] = explode('|', $n, 2); $h .= '<li class="' . h($s) . '">' . h($txt) . '</li>'; }
    $h .= '</ul><h2>Nächste Schritte</h2><ol><li>Dashboard öffnen und anmelden.</li><li>Zum Testen den Vorschaumodus in <code>cyberadvent_app/data/tenants/' . h($result['slug']) . '/config.php</code> aktivieren (<code>\'enabled\' => true</code>).</li><li>Teilnahmebedingungen und Datenschutzerklärung rechtlich prüfen lassen.</li><li>Datensicherung einplanen (Dashboard → Wartung).</li></ol>';
    if ($role === 'operator') { $h .= ca_ticket_form($ticket, '', '← Betreiberübersicht'); }
    ca_setup_page('Fertig!', $h);
}
