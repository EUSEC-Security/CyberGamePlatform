<?php
/**
 * CyberAdvent – gemeinsamer Programmkern
 *
 * Diese Datei liegt AUSSERHALB des Webroots (Ordner cyberadvent_app/).
 * Sie wird von den kleinen, automatisch erzeugten Einstiegsdateien der
 * einzelnen Institutionen eingebunden. Ein Update dieser Datei wirkt
 * sofort für alle Institutionen auf dem Server.
 *
 * Inhalt: Konstanten, Zeit, Dateispeicher (atomar + flock), Kryptografie,
 * Mandanten laden, Ereignisprotokoll, Statistik-Cache, Rate-Limiting,
 * HTTP-Hilfen und Router.
 */
declare(strict_types=1);

if (!defined('CA_ENTRY')) { http_response_code(403); exit('Forbidden'); }

const CA_VERSION   = '3.4.0';
const CA_B32       = '0123456789ABCDEFGHJKMNPQRSTVWXYZ'; // Crockford Base32 (ohne I, L, O, U)
const CA_MAX_ITEMS = 99;   // max. Anzahl Elemente (Losnummer enthält 2-stellige Elementnummer)
const CA_TEXT_KEYS = ['title', 'subtitle', 'org_text', 'footer_text', 'notes', 'contact_text', 'prize_name', 'prize_description', 'prize_conditions', 'prize_deadline', 'privacy_url', 'imprint_url'];
const CA_URL_TEXT_KEYS = ['privacy_url', 'imprint_url'];   // je Sprache, Fallback: legal.* (sprachunabhängig)
const CA_SHAPES = ['rounded', 'square', 'circle', 'egg', 'hexagon', 'ticket', 'cookie'];
/** Anzeigenamen bekannter Themes (eigene Themes erscheinen mit ihrem Dateinamen). */
const CA_THEME_LABELS = ['classic' => 'Klassisch (wie Version 2.0.0)', 'advent' => 'Advent modern', 'easter' => 'Ostern (Ostereier)', 'fortune' => 'Glückskekse'];

/** Theme-Auswahlliste: bekannte zuerst (klassisch, modern …), dann eigene. */
function ca_theme_options(array $names): array
{
    $o = [];
    foreach (array_keys(CA_THEME_LABELS) as $n) { if (in_array($n, $names, true)) { $o[$n] = CA_THEME_LABELS[$n]; } }
    foreach ($names as $n) { $o[$n] ??= $n; }
    return $o;
}

const CA_SHAPE_LABELS = ['rounded' => 'abgerundet', 'square' => 'eckig', 'circle' => 'rund', 'egg' => 'Ei', 'hexagon' => 'Sechseck', 'ticket' => 'Ticket', 'cookie' => 'Glückskeks'];
const CA_KEY_LEN   = 25;   // Setup-Schlüssel des Betreibers: 25 × 5 Bit = 125 Bit
const CA_LOS_DIGITS = 8;   // Zufallsziffern der Losnummer (L05-4827-1936) – öffentlich, kein Geheimnis
const CA_CHECK_DIGITS = 6; // Prüfziffer – geheim, nur einmal angezeigt (zusammen mit Ziehungszeit Abholnachweis)
const CA_TICKET_MAX = 900; // Ziehungsticket gilt max. 15 Minuten nach der richtigen Antwort

define('CA_APP', __DIR__);
define('CA_DATA', CA_APP . '/data');
define('CA_PLATFORM', CA_DATA . '/_platform');
define('CA_TENANTS', CA_DATA . '/tenants');

const CA_RESERVED_SLUGS = ['ca-assets', 'setup', 'data', 'cyberadvent_app', 'admin', 'api', 'assets', 'cgi-bin', 'tenants', '_platform', 'test', 'tests'];

/* =====================================================================
 * Fehlerbehandlung – keine internen Details an Besucher ausgeben
 * ===================================================================*/
ini_set('display_errors', '0');
error_reporting(E_ALL);
set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no)) { return false; }
    throw new ErrorException($str, 0, $no, $file, $line);
});

final class CaHttpError extends RuntimeException
{
    public function __construct(public int $status, string $message, public string $codeName = 'error')
    {
        parent::__construct($message);
    }
}

/* =====================================================================
 * Zeit
 * ===================================================================*/
function ca_utc(): DateTimeImmutable
{
    // Nur für automatisierte Tests auf der Kommandozeile (über das Web NICHT erreichbar):
    if (PHP_SAPI === 'cli' && isset($GLOBALS['CA_TEST_NOW'])) { return new DateTimeImmutable((string)$GLOBALS['CA_TEST_NOW'], new DateTimeZone('UTC')); }
    return new DateTimeImmutable('now', new DateTimeZone('UTC')); // enthält Mikrosekunden
}

function ca_ts(?DateTimeImmutable $t = null): string
{
    return ($t ?? ca_utc())->format('Y-m-d\TH:i:s.u\Z');
}

function ca_tz(array $T): DateTimeZone
{
    return new DateTimeZone($T['cfg']['timezone'] ?? 'Europe/Berlin');
}

/** Lokales Datum (Y-m-d) eines UTC-Zeitstempels in der Mandanten-Zeitzone. */
function ca_local_date(array $T, ?DateTimeImmutable $t = null): string
{
    return ($t ?? ca_utc())->setTimezone(ca_tz($T))->format('Y-m-d');
}

/** Anzeigeformat: 01.12.2026 08:12:14.153 (Europe/Berlin) */
function ca_fmt_ts(array $T, ?string $ts, bool $withZone = false): string
{
    if (!$ts) { return '–'; }
    try {
        $d = new DateTimeImmutable($ts);
    } catch (Throwable) {
        return '–';
    }
    $l = $d->setTimezone(ca_tz($T));
    return $l->format('d.m.Y H:i:s.') . substr($l->format('u'), 0, 3) . ($withZone ? ' ' . $l->format('T') : '');
}

/* =====================================================================
 * Dateispeicher
 * ===================================================================*/
function ca_perm_dir(): int  { return ca_same_owner() ? 0700 : 0770; }
function ca_perm_file(): int { return ca_same_owner() ? 0600 : 0660; }

/** Läuft PHP unter demselben Benutzer, dem die Programmdateien gehören? (Hetzner: in der Regel ja) */
function ca_same_owner(): bool
{
    static $same = null;
    if ($same === null) {
        $same = function_exists('posix_geteuid') ? (@fileowner(__FILE__) === posix_geteuid()) : true;
    }
    return $same;
}

function ca_mkdir(string $dir): void
{
    if (is_dir($dir)) { return; }
    if (!@mkdir($dir, ca_perm_dir(), true) && !is_dir($dir)) {
        throw new RuntimeException('Verzeichnis kann nicht angelegt werden: ' . basename($dir));
    }
    @chmod($dir, ca_perm_dir());
}

/** Atomares Schreiben: temporäre Datei + fsync + rename (auf demselben Dateisystem atomar). */
function ca_write_atomic(string $file, string $data): void
{
    ca_mkdir(dirname($file));
    $tmp = $file . '.tmp-' . bin2hex(random_bytes(6));
    $fh = fopen($tmp, 'xb');
    if ($fh === false) { throw new RuntimeException('Schreiben fehlgeschlagen'); }
    try {
        if (fwrite($fh, $data) !== strlen($data)) { throw new RuntimeException('Schreiben unvollständig'); }
        fflush($fh);
        if (function_exists('fsync')) { @fsync($fh); }
    } finally {
        fclose($fh);
    }
    @chmod($tmp, ca_perm_file());
    if (!rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('Umbenennen fehlgeschlagen');
    }
}

function ca_write_json(string $file, array $data): void
{
    ca_write_atomic($file, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
}

function ca_read_json(string $file, ?array $default = null): ?array
{
    if (!is_file($file)) { return $default; }
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') { return $default; }
    try {
        $d = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        return $default;
    }
    return is_array($d) ? $d : $default;
}

/** Datei exklusiv neu anlegen. false, wenn sie bereits existiert (atomar dank Modus "x"). */
function ca_create_exclusive(string $file, string $data): bool
{
    ca_mkdir(dirname($file));
    $fh = @fopen($file, 'xb');
    if ($fh === false) {
        if (file_exists($file)) { return false; }
        throw new RuntimeException('Datei kann nicht angelegt werden');
    }
    fwrite($fh, $data);
    fflush($fh);
    if (function_exists('fsync')) { @fsync($fh); }
    fclose($fh);
    @chmod($file, ca_perm_file());
    return true;
}

/** Zeile anhängen (O_APPEND + kurze exklusive Sperre nur auf DIESER Datei). */
function ca_append(string $file, string $line): void
{
    ca_mkdir(dirname($file));
    $new = !is_file($file);
    $fh = fopen($file, 'ab');
    if ($fh === false) { throw new RuntimeException('Protokoll nicht beschreibbar'); }
    try {
        flock($fh, LOCK_EX);
        fwrite($fh, $line . "\n");
        fflush($fh);
        flock($fh, LOCK_UN);
    } finally {
        fclose($fh);
    }
    if ($new) { @chmod($file, ca_perm_file()); }
}

/** Führt $fn unter einer exklusiven Sperre auf $lockFile aus (feingranular, z. B. je Teilnahme). */
function ca_locked(string $lockFile, callable $fn): mixed
{
    ca_mkdir(dirname($lockFile));
    $fh = fopen($lockFile, 'cb');
    if ($fh === false) { throw new RuntimeException('Sperrdatei nicht verfügbar'); }
    try {
        if (!flock($fh, LOCK_EX)) { throw new RuntimeException('Sperre nicht möglich'); }
        return $fn();
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/** Verzeichnis rekursiv löschen – nur innerhalb von CA_DATA erlaubt. */
function ca_rmtree(string $dir): void
{
    $real = realpath($dir);
    $base = realpath(CA_DATA);
    if ($real === false || $base === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) { return; }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($real);
}

/* =====================================================================
 * Kryptografie, Schlüssel, Codes
 * ===================================================================*/
function ca_rand_b32(int $len): string
{
    $s = '';
    for ($i = 0; $i < $len; $i++) { $s .= CA_B32[random_int(0, 31)]; }
    return $s;
}

function ca_secret(): string { return bin2hex(random_bytes(32)); }

/** Normalisierung (Crockford): Großbuchstaben, Trennzeichen entfernen, O→0, I/L→1. */
function ca_norm(string $s): string
{
    $s = strtoupper($s);
    $s = strtr($s, ['O' => '0', 'I' => '1', 'L' => '1']);
    return preg_replace('/[^0-9A-Z]/', '', $s) ?? '';
}

function ca_fmt_key(string $k): string { return implode('-', str_split($k, 5)); }

/* ---------- Losnummern ---------- */
/** Erzeugt eine Losnummer, z. B. L05-4827-1936 bzw. TEST-L05-4827-1936 (Vorschau). */
function ca_make_losnr(array $T, int $day): string
{
    $n = '';
    for ($i = 0; $i < CA_LOS_DIGITS; $i++) { $n .= (string)random_int(0, 9); }
    return ($T['test'] ? 'TEST-' : '') . 'L' . sprintf('%02d', $day) . '-' . substr($n, 0, 4) . '-' . substr($n, 4);
}

/** Tolerantes Einlesen einer Losnummer (Leerzeichen, Kleinschreibung, ohne Bindestriche). */
function ca_parse_losnr(string $input): ?array
{
    $n = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $input) ?? '');
    $test = false;
    if (str_starts_with($n, 'TEST')) { $test = true; $n = substr($n, 4); }
    if (!preg_match('/^L(\d{2})(\d{' . CA_LOS_DIGITS . '})$/', $n, $m)) { return null; }
    $day = (int)$m[1];
    if ($day < 1 || $day > CA_MAX_ITEMS) { return null; }
    return [
        'test' => $test, 'day' => $day,
        'canon' => ($test ? 'TEST-' : '') . 'L' . $m[1] . '-' . substr($m[2], 0, 4) . '-' . substr($m[2], 4),
        'file' => ($test ? 'T' : '') . 'L' . $m[1] . $m[2],   // nur Ziffern/Buchstaben → kein Path-Traversal
    ];
}

function ca_make_check(): string
{
    return str_pad((string)random_int(0, 10 ** CA_CHECK_DIGITS - 1), CA_CHECK_DIGITS, '0', STR_PAD_LEFT);
}

function ca_csrf_token(array $T, string $user, int $offset = 0): string
{
    $slot = intdiv(time(), 3600) - $offset;
    return substr(hash_hmac('sha256', 'csrf|' . $T['slug'] . '|' . $user . '|' . $slot, $T['sec']['csrf_key']), 0, 40);
}

function ca_csrf_check(array $T, string $user, ?string $token): bool
{
    if (!is_string($token) || $token === '') { return false; }
    return hash_equals(ca_csrf_token($T, $user, 0), $token) || hash_equals(ca_csrf_token($T, $user, 1), $token);
}

/* =====================================================================
 * Ausgabe-Kodierung
 * ===================================================================*/
function h(mixed $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

function ca_json_script(mixed $data): string
{
    return json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/**
 * Minimaler, sicherer Textformatierer für Teilnahmebedingungen und Hinweise:
 * erst vollständig escapen, dann nur **fett**, "### Überschrift" und "- Liste" umsetzen.
 */
function ca_richtext(string $text): string
{
    $out = '';
    $inList = false;
    foreach (preg_split('/\R/', $text) ?: [] as $line) {
        $t = trim($line);
        $esc = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', h($t)) ?? h($t);
        if (str_starts_with($t, '- ')) {
            if (!$inList) { $out .= '<ul>'; $inList = true; }
            $out .= '<li>' . substr($esc, 2) . '</li>';
            continue;
        }
        if ($inList) { $out .= '</ul>'; $inList = false; }
        if ($t === '') { continue; }
        if (str_starts_with($t, '### ')) { $out .= '<h4>' . substr($esc, 4) . '</h4>'; continue; }
        if (str_starts_with($t, '## '))  { $out .= '<h3>' . substr($esc, 3) . '</h3>'; continue; }
        $out .= '<p>' . $esc . '</p>';
    }
    if ($inList) { $out .= '</ul>'; }
    return $out;
}

/* =====================================================================
 * Plattform & Mandanten
 * ===================================================================*/
function ca_valid_slug(string $s): bool
{
    return (bool)preg_match('/^[a-z0-9][a-z0-9_-]{1,46}[a-z0-9]$/', $s) && !in_array($s, CA_RESERVED_SLUGS, true)
        && !str_starts_with($s, 'intern-') && !str_contains($s, '--') && !str_contains($s, '__');
}

function ca_platform(): array
{
    return ca_read_json(CA_PLATFORM . '/platform.json', []) ?? [];
}

function ca_tenant_dir(string $slug): string
{
    if (!ca_valid_slug($slug)) { throw new CaHttpError(404, 'Unbekannte Instanz'); }
    return CA_TENANTS . '/' . $slug;
}

/** Lädt eine Institution. $test = true wählt den getrennten Testspeicher. */
function ca_load_tenant(string $slug, bool $test = false): array
{
    $dir = ca_tenant_dir($slug);
    if (!is_file($dir . '/config.php') || !is_file($dir . '/secret.php')) {
        throw new CaHttpError(404, 'Diese Instanz ist nicht eingerichtet.');
    }
    $cfg = require $dir . '/config.php';
    $sec = require $dir . '/secret.php';
    if (!is_array($cfg) || !is_array($sec)) { throw new RuntimeException('Konfiguration beschädigt'); }
    $cfg = array_replace_recursive(ca_default_config(), ca_migrate_config($cfg));
    $cfg['texts'] = is_array($cfg['texts'] ?? null) ? $cfg['texts'] : [];
    $cfg['prize_catalog'] = array_values(is_array($cfg['prize_catalog'] ?? null) ? $cfg['prize_catalog'] : []);
    return [
        'slug'  => $slug,
        'dir'   => $dir,
        'cfg'   => $cfg,
        'sec'   => $sec,
        'test'  => $test,
        'store' => $dir . ($test ? '/test' : '/prod'),
    ];
}

/**
 * Übernimmt Konfigurationen älterer Versionen (1.x/2.x): einsprachige Texte → texts[base],
 * Jahr → Ablaufplan ab 1. Dezember mit 24 Elementen. Wird beim nächsten Speichern ausgeschrieben.
 */
/** Schalter der Infoseite „So funktioniert's“: Fragen & Antworten (die Teilnahmebedingungen sind immer sichtbar). */
const CA_FAQ_ITEMS = ['how' => 'faq_how_q', 'when' => 'faq_when_q', 'once' => 'faq_once_q', 'prize' => 'faq_prize_q', 'result' => 'faq_result_q',
                      'noprize' => 'faq_noprize_q', 'who' => 'faq_who_q', 'fair' => 'faq_fair_q', 'contact' => 'faq_contact_q', 'notes' => 'faq_notes_q', 'data' => 'faq_data_q'];

/** Ist ein FAQ-Punkt sichtbar? (Gesamtschalter + Einzelschalter) */
function ca_faq_on(array $T, string $key): bool
{
    $f = $T['cfg']['faq'] ?? [];
    return !empty($f['enabled']) && !empty($f['items'][$key] ?? true);
}

function ca_migrate_config(array $c): array
{
    // bis 3.3: device_marker (ja/nein) → device_marker_max (Anzahl je Tag und Gerät)
    if (isset($c['features']) && array_key_exists('device_marker', $c['features'])) {
        $c['features']['device_marker_max'] ??= $c['features']['device_marker'] ? 1 : 0;
        unset($c['features']['device_marker']);
    }
    $base = (string)($c['languages']['base'] ?? 'de');
    $isV2 = !isset($c['game']) && !isset($c['theme']);
    if (!isset($c['texts'])) {
        $b = $c['branding'] ?? [];
        $p = $c['prize'] ?? [];
        $t = [
            'title' => (string)($b['title'] ?? ''), 'subtitle' => (string)($b['subtitle'] ?? ''),
            'org_text' => (string)($b['org_text'] ?? ''), 'footer_text' => (string)($b['footer_text'] ?? ''),
            'notes' => (string)($c['notes'] ?? ''), 'contact_text' => (string)($c['contact']['text'] ?? ''),
            'prize_name' => (string)($p['name'] ?? ''), 'prize_description' => (string)($p['description'] ?? ''),
            'prize_conditions' => (string)($p['conditions'] ?? ''), 'prize_deadline' => (string)($p['deadline'] ?? ''),
        ];
        $c['texts'] = array_filter($t, static fn($v) => $v !== '') ? [$base => $t] : [];
    }
    if (!isset($c['game'])) {
        $c['game'] = ['items' => 24, 'mode' => 'daily', 'start' => sprintf('%04d-12-01', (int)($c['year'] ?? 2026)), 'end' => null];
    }
    if (!isset($c['languages'])) { $c['languages'] = ['default' => 'en', 'base' => $base, 'enabled' => []]; }
    // Version 2 kannte keine Themes: das gewohnte klassische Aussehen beibehalten
    if ($isV2) { $c['theme'] = ['name' => 'classic', 'shape' => 'rounded']; }
    foreach (['title', 'subtitle', 'org_text', 'footer_text'] as $k) { unset($c['branding'][$k]); }
    foreach (['name', 'description', 'conditions', 'deadline', 'min_codes', 'image'] as $k) { unset($c['prize'][$k]); }
    unset($c['notes'], $c['contact']['text'], $c['code_prefix'], $c['features']['max_wrong_per_day']);
    return $c;
}

function ca_default_config(): array
{
    return [
        'year' => 2026,
        'timezone' => 'Europe/Berlin',
        'institution' => ['name' => '', 'short' => ''],
        'game' => ['items' => 24, 'mode' => 'daily', 'start' => '2026-12-01', 'end' => null],
        'theme' => ['name' => 'advent', 'shape' => 'rounded'],
        'languages' => ['default' => 'en', 'base' => 'de', 'enabled' => []],
        'texts' => [],
        'branding' => ['color_main' => '#0b1a33', 'color_accent' => '#e8c26a', 'logo_left' => '', 'logo_right' => '',
                       'logo_size' => 42, 'logo_size_footer' => 56, 'los_logo_mm' => 16, 'los_bg' => ''],
        'contact' => ['name' => '', 'department' => '', 'email' => ''],
        'prize' => ['enabled' => true, 'count' => 1, 'contact' => '', 'contact_email' => ''],
        'prize_catalog' => [],
        'rules_version' => 1,
        'legal' => [
            'privacy_url' => 'https://bay-sec.de/dach/datenschutzerklaerung/',
            'imprint_url' => 'https://bay-sec.de/dach/impressum/',
            'copyright' => '',
        ],
        'features' => [
            'animations' => true, 'sound' => true, 'referrer' => true, 'intranet_hosts' => [],
            'draw_delay' => 10, 'max_draws_per_ip_day' => 300, 'device_marker_max' => 1,
        ],
        'faq' => ['enabled' => true, 'items' => array_fill_keys(array_keys(CA_FAQ_ITEMS), true)],
        'retention' => ['event_days' => 180, 'auto_delete' => false],
        'admin' => ['path' => '', 'user' => 'admin'],
        'preview' => ['enabled' => false, 'unlock_all_days' => true, 'simulated_date' => null, 'separate_test_storage' => true],
        'security' => ['require_https' => true],
    ];
}

/* =====================================================================
 * Mehrsprachigkeit
 *  - Zentrale Sprachdateien: cyberadvent_app/lang/<code>.json (ui, rules_template, items)
 *  - Optionale Überschreibung je Institution: data/tenants/<x>/lang/<code>.json
 *  - Neue Sprache = neue Datei. Fallback: Standardsprache (en) je Schlüssel und je Element.
 *  - Sprachdateien liegen außerhalb des Webroots (enthalten die richtigen Antworten).
 * ===================================================================*/
function ca_lang_registry(): array
{
    static $r = null;
    if ($r === null) { $r = ca_read_json(CA_APP . '/lang/languages.json', []) ?? []; $r['languages'] ??= []; }
    return $r;
}

function ca_valid_lang_code(mixed $c): bool
{
    return is_string($c) && (bool)preg_match('/^[a-z]{2,3}$/', $c);
}

function ca_lang_json(string $file): ?array
{
    static $cache = [];
    if (!array_key_exists($file, $cache)) {
        $cache[$file] = null;
        if (is_file($file)) {
            $d = json_decode((string)file_get_contents($file), true);
            if (is_array($d)) { $cache[$file] = $d; }
            else { error_log('[CyberAdvent] Sprachdatei fehlerhaft (JSON): ' . basename($file)); }
        }
    }
    return $cache[$file];
}

/** Verfügbare Sprachen (Datei vorhanden, ggf. auf 'enabled' eingeschränkt). */
function ca_available_langs(array $T): array
{
    $codes = [];
    foreach ([CA_APP . '/lang', $T['dir'] . '/lang'] as $dir) {
        foreach (glob($dir . '/*.json') ?: [] as $f) {
            $c = basename($f, '.json');
            if (ca_valid_lang_code($c) && ca_lang_json($f) !== null) { $codes[$c] = true; }
        }
    }
    $enabled = array_filter((array)($T['cfg']['languages']['enabled'] ?? []), 'ca_valid_lang_code');
    if ($enabled) { $codes = array_intersect_key($codes, array_flip($enabled)); }
    $out = array_keys($codes);
    $reg = ca_lang_registry()['languages'];
    usort($out, static fn($a, $b) => strcmp((string)($reg[$a]['name'] ?? $a), (string)($reg[$b]['name'] ?? $b)));
    return $out;
}

function ca_default_lang(array $T): string
{
    $avail = ca_available_langs($T);
    $d = (string)($T['cfg']['languages']['default'] ?? 'en');
    return in_array($d, $avail, true) ? $d : (in_array('en', $avail, true) ? 'en' : ($avail[0] ?? 'en'));
}

/** Sprache bestimmen: ausdrücklicher Parameter → Browser (Accept-Language) → Standard (en). */
function ca_detect_lang(array $T, mixed $param = null): string
{
    $avail = ca_available_langs($T);
    if (ca_valid_lang_code($param) && in_array($param, $avail, true)) { return $param; }
    $alias = [];
    foreach (ca_lang_registry()['languages'] as $code => $l) { foreach ((array)($l['aliases'] ?? []) as $a) { $alias[strtolower((string)$a)] = $code; } }
    $prefs = [];
    foreach (explode(',', (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) as $i => $part) {
        $bits = explode(';', trim($part));
        $tag = strtolower(trim($bits[0]));
        if ($tag === '' || !preg_match('/^[a-z]{1,8}(-[a-z0-9]{1,8})*$/', $tag)) { continue; }
        $q = 1.0;
        foreach (array_slice($bits, 1) as $b) { if (preg_match('/^\s*q=([0-9.]+)/', $b, $m)) { $q = (float)$m[1]; } }
        $prefs[] = [$tag, $q, $i];
    }
    usort($prefs, static fn($a, $b) => [$b[1], $a[2]] <=> [$a[1], $b[2]]);
    foreach ($prefs as [$tag]) {
        foreach ([$tag, $alias[$tag] ?? null, explode('-', $tag)[0], $alias[explode('-', $tag)[0]] ?? null] as $cand) {
            if ($cand !== null && in_array($cand, $avail, true)) { return $cand; }
        }
    }
    return ca_default_lang($T);
}

/** Zusammengeführte Sprachdaten: Standardsprache als Fallback, darüber die gewünschte Sprache, jeweils zentral + Institution. */
function ca_lang(array $T, string $code): array
{
    static $cache = [];
    $def = ca_default_lang($T);
    $key = $T['dir'] . '|' . $code . '|' . $def;
    if (isset($cache[$key])) { return $cache[$key]; }
    $layers = [];
    foreach (array_unique([$def, $code]) as $c) {
        foreach ([CA_APP . '/lang/' . $c . '.json', $T['dir'] . '/lang/' . $c . '.json'] as $f) {
            if (ca_valid_lang_code($c) && ($d = ca_lang_json($f))) { $layers[] = $d; }
        }
    }
    $L = ['code' => $code, 'meta' => [], 'ui' => [], 'rules_template' => '', 'items' => []];
    foreach ($layers as $d) {
        $L['meta'] = array_merge($L['meta'], (array)($d['meta'] ?? []));
        $L['ui'] = array_merge($L['ui'], array_filter((array)($d['ui'] ?? []), 'is_string'));
        if (!empty($d['rules_template']) && is_string($d['rules_template'])) { $L['rules_template'] = $d['rules_template']; }
        foreach (array_values((array)($d['items'] ?? [])) as $i => $it) {
            if (is_array($it) && !empty($it['title']) && is_array($it['options'] ?? null)) { $L['items'][$i + 1] = $it; }
        }
    }
    $L['meta']['code'] = $code;
    return $cache[$key] = $L;
}

/** Übersetzung mit {platzhaltern}. */
function ca_t(array $L, string $key, array $vars = []): string
{
    $s = (string)($L['ui'][$key] ?? $key);
    $r = [];
    foreach ($vars as $k => $v) { $r['{' . $k . '}'] = (string)$v; }
    return strtr($s, $r);
}

/** Elemente (Fragen) in der gewünschten Sprache, 1..Anzahl. */
function ca_items(array $T, string $code): array
{
    $L = ca_lang($T, $code);
    $n = ca_item_count($T);
    $out = [];
    for ($i = 1; $i <= $n; $i++) {
        if (!isset($L['items'][$i])) { throw new RuntimeException('Sprachdateien enthalten nur ' . count($L['items']) . ' Elemente, konfiguriert sind ' . $n . '.'); }
        $out[$i] = $L['items'][$i];
    }
    return $out;
}

function ca_item_count(array $T): int
{
    return max(1, min(CA_MAX_ITEMS, (int)($T['cfg']['game']['items'] ?? 24)));
}

/** Institutionstext (Titel, Hinweise, Gewinn …) in Sprache → Standardsprache → Basissprache → irgendeine. */
function ca_text(array $T, string $key, string $code): string
{
    $texts = $T['cfg']['texts'];
    foreach ([$code, ca_default_lang($T), (string)$T['cfg']['languages']['base']] as $c) {
        $v = trim((string)($texts[$c][$key] ?? ''));
        if ($v !== '') { return $v; }
    }
    foreach ($texts as $t) { $v = trim((string)($t[$key] ?? '')); if ($v !== '') { return $v; } }
    return '';
}

/** Datenschutzerklärung/Impressum je Sprache (Fallback-Kette wie Texte, zuletzt die allgemeine Adresse). */
function ca_legal_url(array $T, string $kind, string $code): string
{
    // Bewusst KEIN Fallback auf die Adresse einer anderen Sprache: ohne eigene Adresse gilt die allgemeine.
    $u = (string)($T['cfg']['texts'][$code][$kind . '_url'] ?? '');
    if ($u === '' || !preg_match('#^https://[^\s"\'<>]{3,500}$#i', $u)) { $u = (string)($T['cfg']['legal'][$kind . '_url'] ?? ''); }
    return $u;
}

/** Teilnahmebedingungen einer Version, alle Sprachen: rules/vN.json (neu) bzw. rules/vN.txt (alt = Basissprache). */
function ca_rules_all(array $T, ?int $version = null): array
{
    $v = $version ?? (int)$T['cfg']['rules_version'];
    $j = ca_read_json($T['dir'] . '/rules/v' . $v . '.json');
    if (is_array($j)) { return array_filter($j, 'is_string'); }
    $f = $T['dir'] . '/rules/v' . $v . '.txt';
    return is_file($f) ? [(string)$T['cfg']['languages']['base'] => (string)file_get_contents($f)] : [];
}

function ca_rules_text(array $T, string $code = '', ?int $version = null): string
{
    $all = ca_rules_all($T, $version);
    foreach ([$code, ca_default_lang($T), (string)$T['cfg']['languages']['base']] as $c) {
        if ($c !== '' && trim((string)($all[$c] ?? '')) !== '') { return $all[$c]; }
    }
    return (string)(reset($all) ?: '');
}

/** Gewinnbezeichnung aus dem Gewinnkatalog in der Sprache (Fallback: Standardsprache, Basissprache, gespeicherter Text). */
function ca_prize_label(array $T, ?string $id, string $snapshot, string $code): string
{
    foreach ($T['cfg']['prize_catalog'] as $p) {
        if ($id !== null && $id !== '' && ($p['id'] ?? '') === $id) {
            foreach ([$code, ca_default_lang($T), (string)$T['cfg']['languages']['base']] as $c) {
                $v = trim((string)($p['texts'][$c] ?? ''));
                if ($v !== '') { return $v; }
            }
            foreach ((array)($p['texts'] ?? []) as $v) { if (trim((string)$v) !== '') { return (string)$v; } }
        }
    }
    return $snapshot;
}

/** Datum im Sprachformat (nur Ziffern/Monatsname aus PHP, ohne intl-Abhängigkeit). */
function ca_fmt_date(array $L, ?string $iso): string
{
    if (!$iso) { return ''; }
    $f = (string)($L['meta']['date_format'] ?? '');
    if ($f === '') { $f = str_contains((string)($L['meta']['datetime_format'] ?? ''), '.') ? 'd.m.Y' : (str_starts_with((string)($L['meta']['datetime_format'] ?? ''), 'Y') ? 'Y-m-d' : 'd/m/Y'); }
    return (new DateTimeImmutable($iso))->format($f);
}

/* =====================================================================
 * Ablaufplan (ausschließlich serverseitig)
 *  mode 'daily': Element n ist nur am Tag start + (n-1) spielbar (Adventskalender)
 *  mode 'all':   alle Elemente sind von start bis end spielbar (z. B. Glückskekse)
 * ===================================================================*/
function ca_game(array $T): array
{
    $g = $T['cfg']['game'];
    $n = ca_item_count($T);
    $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$g['start']) ? (string)$g['start'] : '2026-12-01';
    $mode = ($g['mode'] ?? 'daily') === 'all' ? 'all' : 'daily';
    $end = $mode === 'all' && is_string($g['end'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $g['end']) ? $g['end'] : ca_add_days($start, $n - 1);
    return ['items' => $n, 'mode' => $mode, 'start' => $start, 'end' => $end];
}

function ca_add_days(string $date, int $days): string
{
    return (new DateTimeImmutable($date . ' 12:00:00', new DateTimeZone('UTC')))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

function ca_days_between(string $a, string $b): int
{
    return (int)round(((new DateTimeImmutable($b . ' 12:00:00', new DateTimeZone('UTC')))->getTimestamp() - (new DateTimeImmutable($a . ' 12:00:00', new DateTimeZone('UTC')))->getTimestamp()) / 86400);
}

/** Datum eines Elements (nur Modus 'daily'). */
function ca_item_date(array $T, int $d): ?string
{
    $g = ca_game($T);
    return $g['mode'] === 'daily' ? ca_add_days($g['start'], $d - 1) : null;
}

/**
 * Maßgebliche Situation:
 *  today (echt oder – nur in der geschützten Vorschau – simuliert), day (heute aktives Element oder 0),
 *  all (alle Elemente spielbar: Vorschau-Freischaltung oder Modus 'all'), phase before|running|after
 */
function ca_clock(array $T): array
{
    $today = ca_local_date($T);
    $simulated = false;
    $unlock = false;
    if ($T['test']) {
        $p = $T['cfg']['preview'];
        $state = ca_read_json($T['store'] . '/preview_state.json', []) ?? [];
        $sim = $state['simulated_date'] ?? $p['simulated_date'] ?? null;
        if (is_string($sim) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $sim)) { $today = $sim; $simulated = true; }
        $unlock = (bool)($state['unlock_all_days'] ?? $p['unlock_all_days']);
    }
    $g = ca_game($T);
    $phase = $today < $g['start'] ? 'before' : ($today > $g['end'] ? 'after' : 'running');
    $day = 0;
    if ($phase === 'running' && $g['mode'] === 'daily') {
        $d = ca_days_between($g['start'], $today) + 1;
        if ($d >= 1 && $d <= $g['items']) { $day = $d; }
    }
    $all = $unlock || ($g['mode'] === 'all' && $phase === 'running');
    return ['today' => $today, 'day' => $day, 'all' => $all, 'preview_all' => $unlock, 'simulated' => $simulated, 'phase' => $phase,
            'mode' => $g['mode'], 'start' => $g['start'], 'end' => $g['end'], 'count' => $g['items']];
}

/** Darf Element $d heute gespielt werden? */
function ca_day_active(array $clock, int $d): bool
{
    return $d >= 1 && $d <= $clock['count'] && ($clock['all'] || $clock['day'] === $d);
}

function ca_day_past(array $clock, int $d): bool
{
    return !ca_day_active($clock, $d) && ($clock['phase'] === 'after' || ($clock['mode'] === 'daily' && $clock['phase'] === 'running' && $d < $clock['day']));
}

/* =====================================================================
 * Lose – ohne Teilnehmerkonto, ohne Kennung
 *
 * Ablauf: richtige Antwort → signiertes Ziehungsticket (einmalig, 15 min) →
 * Browser zeigt Countdown → frühestens nach draw_delay Sekunden zieht der SERVER
 * das Los (Losnummer + Ziehungszeit + Prüfziffer) und liefert es genau EINMAL aus.
 * Je Los eine Datei: lose/<TT>/<losnr>.json (exklusiv angelegt → keine Doppelvergabe).
 * ===================================================================*/
function ca_ticket_key(array $T): string
{
    return hash_hmac('sha256', 'draw-ticket|' . ($T['test'] ? 'test' : 'prod') . '|' . $T['slug'], (string)$T['sec']['key_pepper']);
}

function ca_now_float(): float
{
    return (float)ca_utc()->format('U.u');
}

function ca_draw_ticket(array $T, int $day): string
{
    $payload = $day . '|' . sprintf('%.3F', ca_now_float()) . '|' . bin2hex(random_bytes(12)) . '|' . (int)$T['cfg']['rules_version'];
    return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=') . '.' . hash_hmac('sha256', $payload, ca_ticket_key($T));
}

/** Prüft ein Ziehungsticket. Liefert [day, issued, nonce, rules_v] oder wirft CaHttpError. */
function ca_ticket_parse(array $T, string $ticket): array
{
    $parts = explode('.', $ticket, 2);
    $payload = count($parts) === 2 ? (string)base64_decode(strtr($parts[0], '-_', '+/'), true) : '';
    if ($payload === '' || !hash_equals(hash_hmac('sha256', $payload, ca_ticket_key($T)), $parts[1] ?? '')) {
        throw new CaHttpError(403, 'Ungültiges Ziehungsticket.', 'ticket');
    }
    $f = explode('|', $payload);
    if (count($f) !== 4 || !preg_match('/^[0-9a-f]{24}$/', $f[2])) { throw new CaHttpError(403, 'Ungültiges Ziehungsticket.', 'ticket'); }
    return ['day' => (int)$f[0], 'issued' => (float)$f[1], 'nonce' => $f[2], 'rules_v' => (int)$f[3]];
}

function ca_los_file(array $T, array $parsed): string
{
    return $T['store'] . '/lose/' . sprintf('%02d', $parsed['day']) . '/' . $parsed['file'] . '.json';
}

function ca_los_get(array $T, string $input): ?array
{
    $p = ca_parse_losnr($input);
    if (!$p || $p['test'] !== $T['test']) { return null; }
    return ca_read_json(ca_los_file($T, $p));
}

/** Zieht ein Los. Einmalig je Ticket, frühestens nach draw_delay Sekunden. */
function ca_draw(array $T, string $ticket, string $ref): array
{
    $t = ca_ticket_parse($T, $ticket);
    $age = ca_now_float() - $t['issued'];
    $delay = max(0, (int)$T['cfg']['features']['draw_delay']);
    if ($age < $delay) { throw new CaHttpError(409, 'Die Ziehung läuft noch – bitte kurz warten.', 'too_early'); }
    if ($age > CA_TICKET_MAX) { throw new CaHttpError(410, 'Die Ziehung ist abgelaufen. Bitte beantworten Sie die Frage erneut.', 'expired'); }
    $max = (int)$T['cfg']['features']['max_draws_per_ip_day'];
    if ($max > 0 && !ca_rate($T, $T['test'] ? 'draw-test' : 'draw', $max, 86400, false)) {
        throw new CaHttpError(429, 'Von diesem Netzwerk wurden heute bereits sehr viele Lose gezogen. Bitte wenden Sie sich an den Ansprechpartner.', 'rate');
    }
    if (!ca_create_exclusive($T['store'] . '/tickets/' . substr(hash('sha256', $t['nonce']), 0, 32), '1')) {
        throw new CaHttpError(409, 'Für diese Antwort wurde bereits ein Los gezogen.', 'used');
    }
    if (random_int(1, 100) === 1) { ca_cleanup_old($T['store'] . '/tickets', 2 * 86400); }
    if ($max > 0) { ca_rate($T, $T['test'] ? 'draw-test' : 'draw', $max, 86400, true); }
    for ($i = 0; $i < 20; $i++) {
        $nr = ca_make_losnr($T, $t['day']);
        $parsed = ca_parse_losnr($nr);
        $now = ca_ts();
        $rec = [
            'nr' => $nr, 'day' => $t['day'], 'drawn' => $now, 'check' => ca_make_check(), 'rules_v' => $t['rules_v'],
            'ref' => $ref, 'status' => 'drawn', 'prize' => '', 'won_at' => null, 'collected_at' => null,
        ];
        if (ca_create_exclusive(ca_los_file($T, $parsed), json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))) {
            ca_event($T, 'los_drawn', ['d' => $t['day'], 'los' => $nr, 'r' => $ref]);
            return $rec;
        }
    }
    throw new RuntimeException('Losvergabe fehlgeschlagen');
}

/** Alle Lose (optional nur eines Tages). Quelle der Wahrheit sind die Losdateien. */
function ca_all_lose(array $T, int $day = 0): array
{
    $pattern = $T['store'] . '/lose/' . ($day ? sprintf('%02d', $day) : '*') . '/*.json';
    $out = [];
    foreach (glob($pattern) ?: [] as $f) {
        $r = ca_read_json($f);
        if ($r && isset($r['nr'])) { $out[] = $r; }
    }
    usort($out, static fn($a, $b) => strcmp($b['drawn'], $a['drawn']));
    return $out;
}

/** Nur die Losnummern (aus den Dateinamen, ohne Dateiinhalte zu lesen) – schnell auch bei >100.000 Losen. */
function ca_lose_numbers(array $T, int $day = 0): array
{
    $out = [];
    foreach (glob($T['store'] . '/lose/' . ($day ? sprintf('%02d', $day) : '*') . '/*.json') ?: [] as $f) {
        $p = ca_parse_losnr(basename($f, '.json'));
        if ($p) { $out[] = $p['canon']; }
    }
    return $out;
}

/** Einzelne Lose gezielt lesen (z. B. Gewinner, Zufallsvorschlag). */
function ca_lose_by_numbers(array $T, array $nrs): array
{
    $out = [];
    foreach ($nrs as $nr) {
        $p = ca_parse_losnr((string)$nr);
        if (!$p || $p['test'] !== $T['test']) { continue; }
        $r = ca_read_json(ca_los_file($T, $p));
        if ($r && isset($r['nr'])) { $out[] = $r; }
    }
    usort($out, static fn($a, $b) => strcmp($b['drawn'], $a['drawn']));
    return $out;
}

/** Status eines Loses ändern: won (mit Gewinn aus Katalog/Text) | unwon | collected | uncollected */
function ca_los_update(array $T, string $nr, string $action, string $prize = '', string $prizeId = ''): ?array
{
    $p = ca_parse_losnr($nr);
    if (!$p || $p['test'] !== $T['test']) { return null; }
    $file = ca_los_file($T, $p);
    $res = ca_locked($file . '.lock', static function () use ($T, $file, $action, $prize, $prizeId): ?array {
        $r = ca_read_json($file);
        if (!$r) { return null; }
        switch ($action) {
            case 'won':        $r['status'] = 'won'; $r['prize'] = $prize; $r['prize_id'] = $prizeId; $r['won_at'] = $r['won_at'] ?? ca_ts(); $r['collected_at'] = null; break;
            case 'unwon':      $r['status'] = 'drawn'; $r['prize'] = ''; $r['prize_id'] = ''; $r['won_at'] = null; $r['collected_at'] = null; break;
            case 'collected':  if ($r['status'] !== 'won' && $r['status'] !== 'collected') { return $r; } $r['status'] = 'collected'; $r['collected_at'] = ca_ts(); break;
            case 'uncollected': if ($r['status'] === 'collected') { $r['status'] = 'won'; $r['collected_at'] = null; } break;
            default: return null;
        }
        ca_write_json($file, $r);
        return $r;
    });
    if ($res) {
        ca_event($T, 'los_' . $action, ['d' => $res['day'], 'los' => $res['nr']]);
        ca_winners_apply($T, $res);   // nur diesen Eintrag ändern – kein Neuaufbau über alle Lose
    }
    return $res;
}

/** Einen Eintrag der öffentlichen Gewinnerliste aktualisieren (inkrementell, gesperrt). */
function ca_winners_apply(array $T, array $r): void
{
    ca_locked($T['store'] . '/winners.lock', static function () use ($T, $r) {
        $w = array_values(array_filter(ca_winners($T), static fn($x) => ($x['nr'] ?? '') !== $r['nr']));
        if (in_array($r['status'], ['won', 'collected'], true)) {
            $w[] = ['nr' => $r['nr'], 'prize' => (string)$r['prize'], 'prize_id' => (string)($r['prize_id'] ?? ''), 'day' => (int)$r['day'], 'won_at' => (string)$r['won_at'], 'collected' => $r['status'] === 'collected'];
        }
        usort($w, static fn($a, $b) => [$a['won_at'], $a['nr']] <=> [$b['won_at'], $b['nr']]);
        ca_write_json($T['store'] . '/winners.json', $w);
    });
}

/** Öffentliche Gewinnerliste (nur Losnummer + Gewinn; NIE Prüfziffer oder Ziehungszeit). Vollständiger Neuaufbau (Wartung). */
function ca_rebuild_winners(array $T): array
{
    $w = [];
    foreach (ca_all_lose($T) as $r) {
        if (in_array($r['status'], ['won', 'collected'], true)) {
            $w[] = ['nr' => $r['nr'], 'prize' => (string)$r['prize'], 'prize_id' => (string)($r['prize_id'] ?? ''), 'day' => (int)$r['day'], 'won_at' => (string)$r['won_at'], 'collected' => $r['status'] === 'collected'];
        }
    }
    usort($w, static fn($a, $b) => [$a['won_at'], $a['nr']] <=> [$b['won_at'], $b['nr']]);
    ca_write_json($T['store'] . '/winners.json', $w);
    return $w;
}

function ca_winners(array $T): array
{
    return ca_read_json($T['store'] . '/winners.json', []) ?? [];
}

function ca_cleanup_old(string $dir, int $age): void
{
    $limit = time() - $age;
    foreach (glob($dir . '/*') ?: [] as $f) { if (@filemtime($f) < $limit) { @unlink($f); } }
}

/* =====================================================================
 * Ereignisprotokoll (je Kalendertag eine JSONL-Datei, nur Anhängen)
 * ===================================================================*/
const CA_EVENT_LABELS = [
    'door_opened'    => 'Türchen aufgerufen',
    'answer_wrong'   => 'Antwort falsch',
    'answer_correct' => 'Richtig beantwortet (Ziehung gestartet)',
    'los_drawn'      => 'Los gezogen',
    'los_won'        => 'Als Gewinner markiert',
    'los_unwon'      => 'Gewinn entfernt',
    'los_collected'  => 'Gewinn abgeholt',
    'los_uncollected' => 'Abholung zurückgenommen',
];

function ca_event(array $T, string $type, array $data = []): void
{
    $now = ca_utc();
    $e = ['t' => ca_ts($now), 'e' => $type] + $data;
    ca_append($T['store'] . '/events/' . ca_local_date($T, $now) . '.jsonl', json_encode($e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

/** Liste der Ereignisdateien (Datum => Pfad), aufsteigend. */
function ca_event_files(array $T): array
{
    $out = [];
    foreach (glob($T['store'] . '/events/*.jsonl') ?: [] as $f) {
        $d = basename($f, '.jsonl');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) { $out[$d] = $f; }
    }
    ksort($out);
    return $out;
}

function ca_read_events(string $file): Generator
{
    $fh = @fopen($file, 'rb');
    if (!$fh) { return; }
    try {
        while (($line = fgets($fh)) !== false) {
            $line = trim($line);
            if ($line === '') { continue; }
            $e = json_decode($line, true);
            if (is_array($e) && isset($e['t'], $e['e'])) { yield $e; }
        }
    } finally {
        fclose($fh);
    }
}

/* =====================================================================
 * Statistik – aus Ereignissen aggregiert, je Tagesdatei zwischengespeichert,
 * jederzeit vollständig neu aufbaubar ("Statistik neu aufbauen").
 * ===================================================================*/
function ca_aggregate_file(string $file): array
{
    $a = ca_aggregate_empty();
    foreach (ca_read_events($file) as $e) {
        $a['events']++;
        $d = (string)($e['d'] ?? '');
        switch ($e['e']) {
            case 'door_opened':    $a['opened'][$d] = ($a['opened'][$d] ?? 0) + 1; break;
            case 'answer_correct': $a['correct'][$d] = ($a['correct'][$d] ?? 0) + 1; break;
            case 'answer_wrong':   $a['wrong'][$d] = ($a['wrong'][$d] ?? 0) + 1; break;
            case 'los_drawn':
                $a['lose'][$d] = ($a['lose'][$d] ?? 0) + 1;
                $r = (string)($e['r'] ?? '');
                $a['refs'][$r] = ($a['refs'][$r] ?? 0) + 1;
                break;
        }
    }
    return $a;
}

function ca_aggregate_empty(): array
{
    return ['opened' => [], 'correct' => [], 'wrong' => [], 'lose' => [], 'refs' => [], 'events' => 0];
}

function ca_stats(array $T, bool $rebuild = false): array
{
    $cacheFile = $T['store'] . '/stats/cache.json';
    $cache = $rebuild ? [] : (ca_read_json($cacheFile, []) ?? []);
    $files = ca_event_files($T);
    $changed = false;
    $per = [];
    foreach ($files as $date => $f) {
        clearstatcache(true, $f);
        $sig = filesize($f) . ':' . filemtime($f) . ':v2';
        if (($cache[$date]['sig'] ?? '') !== $sig) {
            $cache[$date] = ['sig' => $sig, 'agg' => ca_aggregate_file($f)];
            $changed = true;
        }
        $per[$date] = $cache[$date]['agg'];
    }
    foreach (array_keys($cache) as $date) { if (!isset($files[$date])) { unset($cache[$date]); $changed = true; } }
    if ($changed) { try { ca_write_json($cacheFile, $cache); } catch (Throwable) { /* Cache ist optional */ } }

    $tot = ['opened' => [], 'correct' => [], 'wrong' => [], 'lose' => [], 'refs' => [], 'events' => 0];
    foreach ($per as $a) {
        $tot['events'] += $a['events'];
        foreach (['opened', 'correct', 'wrong', 'lose', 'refs'] as $k) {
            foreach ($a[$k] as $x => $n) { $tot[$k][$x] = ($tot[$k][$x] ?? 0) + $n; }
        }
    }
    $tot['lose_total'] = array_sum($tot['lose']);
    $tot['today'] = $per[ca_local_date($T)] ?? ca_aggregate_empty();
    $w = ca_winners($T);
    $tot['winners'] = count($w);
    $tot['collected'] = count(array_filter($w, static fn($x) => $x['collected']));
    $days = [];
    for ($d = 1; $d <= ca_item_count($T); $d++) {
        $k = (string)$d;
        $c = $tot['correct'][$k] ?? 0;
        $wr = $tot['wrong'][$k] ?? 0;
        $days[$d] = [
            'date' => ca_item_date($T, $d), 'opened' => $tot['opened'][$k] ?? 0, 'correct' => $c, 'wrong' => $wr,
            'lose' => $tot['lose'][$k] ?? 0, 'rate' => ($c + $wr) > 0 ? round($c / ($c + $wr) * 100, 1) : null,
        ];
    }
    $tot['days'] = $days;
    return $tot;
}

/** Referrer datensparsam klassifizieren: nur Hostname bzw. Kategorie. */
function ca_classify_referrer(array $T, mixed $host): string
{
    if (!$T['cfg']['features']['referrer']) { return 'off'; }
    $host = is_string($host) ? strtolower(trim($host)) : '';
    if ($host === '' || strlen($host) > 253 || !preg_match('/^[a-z0-9.-]+$/', $host) || !str_contains($host, '.')) { return ''; }
    $own = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $own = preg_replace('/:\d+$/', '', $own);
    if ($host === $own) { return ''; }   // interne Navigation = keine Herkunft
    foreach ((array)$T['cfg']['features']['intranet_hosts'] as $ih) {
        $ih = strtolower(trim((string)$ih));
        if ($ih !== '' && ($host === $ih || str_ends_with($host, '.' . $ih))) { return 'intranet:' . $host; }
    }
    return 'extern:' . $host;
}

function ca_ref_label(string $r): string
{
    if ($r === '') { return 'Unbekannt / nicht übermittelt'; }
    if ($r === 'off') { return 'Erfassung deaktiviert'; }
    if (str_starts_with($r, 'intranet:')) { return 'Intranet der Institution (' . substr($r, 9) . ')'; }
    if (str_starts_with($r, 'extern:')) { return 'Externe Webseite (' . substr($r, 7) . ')'; }
    return 'Sonstige Herkunft';
}

/* =====================================================================
 * Rate-Limiting (Dateizähler je gehashter IP und Zeitfenster;
 * IP-Adressen werden nicht im Klartext gespeichert, Dateien verfallen)
 * ===================================================================*/
function ca_rate(array $T, string $bucket, int $limit, int $window, bool $count = true): bool
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0');
    $slot = intdiv(time(), $window);
    $key = hash_hmac('sha256', $bucket . '|' . $ip . '|' . $slot, $T['sec']['rl_key']);
    $dir = $T['dir'] . '/rl';
    $file = $dir . '/' . substr($key, 0, 32);
    if (random_int(1, 200) === 1) { ca_rate_cleanup($dir); }
    if (!$count) { return (int)@file_get_contents($file) < $limit; }   // reine Prüfung ohne Sperre
    return ca_locked($file . '.lock', static function () use ($file, $limit, $count): bool {
        $n = (int)@file_get_contents($file);
        if ($n >= $limit) { return false; }
        if ($count) { ca_write_atomic($file, (string)($n + 1)); }
        return true;
    });
}

function ca_rate_cleanup(string $dir): void
{
    $limit = time() - 7200;
    foreach (glob($dir . '/*') ?: [] as $f) {
        if (@filemtime($f) < $limit) { @unlink($f); }
    }
}

/* =====================================================================
 * HTTP
 * ===================================================================*/
function ca_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443'
        || strtolower((string)($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https';
}

function ca_https_allowed_insecure(): bool
{
    // Nur für lokale Tests: per FTP in data/_platform/platform.json "allow_insecure_http": true setzen.
    return (bool)(ca_platform()['allow_insecure_http'] ?? false);
}

function ca_enforce_https(): void
{
    if (ca_is_https() || ca_https_allowed_insecure()) { return; }
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && $host !== '') {
        header('Location: https://' . $host . (string)($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }
    throw new CaHttpError(403, 'Nur über HTTPS erlaubt.');
}

function ca_headers(string $nonce = '', bool $noStore = true): void
{
    header_remove('X-Powered-By');
    $csp = "default-src 'self'; script-src 'self'; style-src 'self'" . ($nonce ? " 'nonce-$nonce'" : '')
         . "; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'; object-src 'none'";
    header('Content-Security-Policy: ' . $csp);
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    if (ca_is_https()) { header('Strict-Transport-Security: max-age=31536000'); }
    if ($noStore) { header('Cache-Control: no-store, max-age=0'); header('Pragma: no-cache'); }
}

function ca_json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** JSON-Body einlesen (max. 16 KB). */
function ca_json_in(): array
{
    $ct = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (!str_starts_with($ct, 'application/json')) { throw new CaHttpError(415, 'JSON erwartet'); }
    $raw = file_get_contents('php://input', false, null, 0, 16384);
    $d = json_decode((string)$raw, true);
    if (!is_array($d)) { throw new CaHttpError(400, 'Ungültige Anfrage'); }
    return $d;
}

/** Schutz gegen Cross-Site-Anfragen: eigener Header (erzwingt CORS-Preflight) + Origin-Prüfung. */
function ca_require_same_origin(bool $customHeader = true): void
{
    if ($customHeader && ($_SERVER['HTTP_X_CYBERADVENT'] ?? '') !== '1') { throw new CaHttpError(403, 'Anfrage abgelehnt'); }
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '') {
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        $oh = (string)parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '');
        if (!hash_equals(strtolower($host), strtolower($oh))) { throw new CaHttpError(403, 'Fremde Herkunft abgelehnt'); }
    }
    $sfs = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
    if ($sfs !== '' && !in_array($sfs, ['same-origin', 'none'], true)) { throw new CaHttpError(403, 'Fremde Herkunft abgelehnt'); }
}

/* =====================================================================
 * Logos & Bilder (privat gespeichert, mit restriktiven Headern ausgeliefert)
 * ===================================================================*/
const CA_IMG_TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml'];
/** Bilder, die eine Institution hochladen kann (Dateiname ohne Endung). */
const CA_IMAGE_NAMES = ['logo_left', 'logo_right', 'logo_footer', 'prize'];

/** Ist für diesen Namen ein eigenes Bild hochgeladen? */
function ca_has_image(array $T, string $name): bool
{
    foreach (array_keys(CA_IMG_TYPES) as $ext) { if (is_file($T['dir'] . '/images/' . $name . '.' . $ext)) { return true; } }
    return false;
}

/** Hintergrundfarbe der Logo-Bänder auf dem Los (leer = Hauptfarbe). */
function ca_los_bg(array $T): string
{
    $b = (string)($T['cfg']['branding']['los_bg'] ?? '');
    return preg_match('/^#[0-9a-f]{6}$/i', $b) ? strtolower($b) : strtolower((string)$T['cfg']['branding']['color_main']);
}

/** Gut lesbare Schriftfarbe (hell/dunkel) auf einer Hintergrundfarbe. */
function ca_text_on(string $hex): string
{
    $h = ltrim($hex, '#');
    if (!preg_match('/^[0-9a-f]{6}$/i', $h)) { return '#ffffff'; }
    [$r, $g, $b] = array_map(static fn($x) => hexdec($x) / 255, str_split($h, 2));
    $lin = static fn($c) => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    $L = 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);
    return $L > 0.4 ? '#1d2433' : '#fff3c4';
}

/** Prüft Bilddaten. Gibt Dateiendung zurück oder wirft Fehler. */
function ca_validate_image(string $data): string
{
    if (strlen($data) < 16 || strlen($data) > 1024 * 1024) { throw new RuntimeException('Bild ist leer oder größer als 1 MB.'); }
    if (str_starts_with($data, "\x89PNG\r\n\x1a\n")) { $ext = 'png'; }
    elseif (str_starts_with($data, "\xFF\xD8\xFF")) { $ext = 'jpg'; }
    elseif (substr($data, 0, 4) === 'RIFF' && substr($data, 8, 4) === 'WEBP') { $ext = 'webp'; }
    else {
        $head = ltrim(substr($data, 0, 2048), "\xEF\xBB\xBF \t\r\n");
        if (!preg_match('/^(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE svg[^>]*>\s*)?<svg[\s>]/is', $head)) {
            throw new RuntimeException('Nur PNG, JPEG, WebP oder SVG sind erlaubt.');
        }
        ca_svg_check($data);
        return 'svg';
    }
    if ($ext !== 'webp' || function_exists('imagecreatefromwebp')) {
        $info = @getimagesizefromstring($data);
        if (!$info || $info[0] < 1 || $info[1] < 1 || $info[0] > 6000 || $info[1] > 6000) { throw new RuntimeException('Bilddatei ist beschädigt oder zu groß.'); }
    }
    return $ext;
}

/** Strikte SVG-Prüfung: keine Skripte, Event-Handler, externen Verweise oder eingebetteten Objekte. */
function ca_svg_check(string $svg): void
{
    $bad = [
        '/<\s*script/i', '/<\s*foreignObject/i', '/<\s*(iframe|embed|object|audio|video|use|image|animate|set|handler|listener)\b/i',
        '/\son[a-z]+\s*=/i', '/javascript\s*:/i', '/<!ENTITY/i', '/(xlink:)?href\s*=\s*["\']\s*(?!#)/i',
        '/url\s*\(\s*["\']?\s*(?!#)/i', '/@import/i', '/data\s*:\s*text\/html/i',
    ];
    foreach ($bad as $re) {
        if (preg_match($re, $svg)) { throw new RuntimeException('Die SVG-Datei enthält nicht erlaubte Elemente (z. B. Skripte, externe Verweise oder eingebettete Bilder).'); }
    }
    if (class_exists('DOMDocument')) {
        $prev = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $ok = $doc->loadXML($svg, LIBXML_NONET); // keine Entitäten-Ersetzung, kein Netzwerk
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok || strtolower($doc->documentElement?->localName ?? '') !== 'svg') { throw new RuntimeException('Die SVG-Datei ist kein gültiges SVG.'); }
    }
}

/** Speichert ein Bild im privaten Mandantenordner. $name: logo_left | logo_right | prize */
function ca_store_image(string $tenantDir, string $name, string $data): string
{
    $ext = ca_validate_image($data);
    foreach (CA_IMG_TYPES as $e => $_) { @unlink($tenantDir . '/images/' . $name . '.' . $e); }
    ca_write_atomic($tenantDir . '/images/' . $name . '.' . $ext, $data);
    return $name . '.' . $ext;
}

/**
 * Logo-Import von einer HTTPS-URL mit SSRF-Schutz:
 * nur https, Port 443, öffentliche IP (keine privaten/reservierten Netze),
 * DNS-Auflösung wird festgenagelt (CURLOPT_RESOLVE), keine Weiterleitungen, max. 1 MB, 8 s.
 */
function ca_fetch_image_url(string $url): string
{
    $u = parse_url($url);
    if (!$u || ($u['scheme'] ?? '') !== 'https' || empty($u['host']) || isset($u['user']) || isset($u['pass']) || (isset($u['port']) && (int)$u['port'] !== 443)) {
        throw new RuntimeException('Nur https-Adressen ohne Zugangsdaten und ohne abweichenden Port sind erlaubt.');
    }
    $host = strtolower($u['host']);
    if (!preg_match('/^[a-z0-9.-]+$/', $host)) { throw new RuntimeException('Ungültiger Hostname.'); }
    $ips = @gethostbynamel($host) ?: [];
    if (!$ips) { throw new RuntimeException('Hostname kann nicht aufgelöst werden.'); }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new RuntimeException('Ziel liegt in einem nicht erlaubten (internen) Netzbereich.');
        }
    }
    if (!function_exists('curl_init')) { throw new RuntimeException('cURL ist nicht verfügbar – bitte Logo hochladen.'); }
    $buf = '';
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url, CURLOPT_RESOLVE => [$host . ':443:' . $ips[0]], CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_USERAGENT => 'CyberAdvent-Setup/' . CA_VERSION,
        CURLOPT_WRITEFUNCTION => static function ($c, $chunk) use (&$buf) {
            $buf .= $chunk;
            return strlen($buf) > 1024 * 1024 ? 0 : strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($ok === false || $status !== 200) { throw new RuntimeException('Download fehlgeschlagen (HTTP ' . $status . ').'); }
    return $buf;
}

function ca_serve_image(array $T, string $name): never
{
    if (!in_array($name, CA_IMAGE_NAMES, true)) { throw new CaHttpError(404, 'Nicht gefunden'); }
    foreach (CA_IMG_TYPES as $ext => $mime) {
        $f = $T['dir'] . '/images/' . $name . '.' . $ext;
        if (is_file($f)) {
            header_remove('X-Powered-By');
            header('Content-Type: ' . $mime);
            header('X-Content-Type-Options: nosniff');
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
            header('Cross-Origin-Resource-Policy: same-origin');
            header('Cache-Control: public, max-age=3600');
            header('Content-Length: ' . filesize($f));
            readfile($f);
            exit;
        }
    }
    throw new CaHttpError(404, 'Nicht gefunden');
}

/** URL eines Bildes (privat → über Einstiegsdatei ausgeliefert, sonst Platzhalter aus ca-assets). */
function ca_image_url(array $T, string $name, string $assets, string $base = './'): string
{
    foreach (array_keys(CA_IMG_TYPES) as $ext) {
        $f = $T['dir'] . '/images/' . $name . '.' . $ext;
        if (is_file($f)) { return $base . '?asset=' . $name . '&v=' . filemtime($f); }
    }
    if ($name === 'prize' || $name === 'logo_footer') { return ''; }
    return $assets . 'logos/' . ($name === 'logo_left' ? 'logo-left-placeholder.svg' : 'logo-right-placeholder.svg');
}

/* =====================================================================
 * Konfigurationsdatei schreiben (kommentiert, mit var_export → sicher gegen Code-Injection)
 * ===================================================================*/
function ca_export(mixed $v, int $indent = 1): string
{
    $pad = str_repeat('    ', $indent);
    if (is_array($v)) {
        if ($v === []) { return '[]'; }
        $isList = array_is_list($v);
        $s = "[\n";
        foreach ($v as $k => $item) {
            $s .= $pad . ($isList ? '' : var_export($k, true) . ' => ') . ca_export($item, $indent + 1) . ",\n";
        }
        return $s . str_repeat('    ', $indent - 1) . ']';
    }
    return var_export($v, true);
}

function ca_render_config(array $c): string
{
    $sec = static fn(string $title, string $key, string $doc) => "\n    // ---------------------------------------------------------------\n    // $title\n" . ($doc ? preg_replace('/^/m', '    // ', $doc) . "\n" : '') . '    ' . var_export($key, true) . ' => ' . ca_export($c[$key], 2) . ",\n";
    $out = "<?php\n/**\n * CyberAdvent – zentrale Konfiguration dieser Institution\n *\n"
        . " * Diese Datei darf per FTP bearbeitet werden. Änderungen über das Dashboard\n"
        . " * schreiben sie neu (Kommentare bleiben erhalten, eigene Zusatzkommentare nicht).\n"
        . " * Geheimnisse und Passwort-Hash stehen NICHT hier, sondern in secret.php.\n"
        . " * Werte immer in einfachen Anführungszeichen lassen; Datei muss gültiges PHP bleiben.\n */\nreturn [\n";
    $out .= "    // Zeitzone (maßgeblich für die Freigabe – nur der Server zählt). 'year' wird nur noch für Altdaten genutzt.\n";
    $out .= '    \'year\' => ' . var_export($c['year'], true) . ",\n";
    $out .= '    \'timezone\' => ' . var_export($c['timezone'], true) . ",\n";
    $out .= $sec('Institution', 'institution', '');
    $out .= $sec('ABLAUFPLAN', 'game', "items: Anzahl der Elemente/Fragen/Kästchen (1–99). Die Sprachdateien müssen mindestens so viele Inhalte enthalten.\nmode:  'daily' = Element n ist nur am Tag start+(n-1) spielbar (Adventskalender)\n       'all'   = alle Elemente sind von start bis end spielbar (z. B. Glückskekse)\nstart: erster Tag (JJJJ-MM-TT). end: nur für mode 'all' (null = start + items - 1).");
    $out .= $sec('DESIGN-THEME', 'theme', "name:  Ordner/Datei in ca-assets/themes/<name>.css und .js (mitgeliefert: 'classic', 'advent', 'easter', 'fortune').\n       Das Theme bestimmt Öffnungsanimation und Effekte (z. B. Schnee).\nshape: Form der Kästchen: 'rounded', 'square', 'circle', 'egg', 'hexagon', 'ticket', 'cookie' (Glückskeks).");
    $out .= $sec('SPRACHEN', 'languages', "default: Standard- und Fallback-Sprache (z. B. 'en'). base: Sprache, in der die Institution ihre Texte zuerst gepflegt hat.\nenabled: [] = alle vorhandenen Sprachdateien anbieten, sonst z. B. ['de', 'en', 'fr'].\nNeue Sprache: Datei cyberadvent_app/lang/<code>.json anlegen (Vorlage: en.json).");
    $out .= $sec('Gestaltung', 'branding', "Farben als #rrggbb. Logos werden über Assistent/Dashboard hochgeladen (Dateiname in images/).");
    $out .= $sec('Texte der Institution je Sprache (Titel, Hinweise, Gewinn …) – am einfachsten im Dashboard pflegen', 'texts', "Fehlt ein Text in einer Sprache, wird die Standardsprache, dann die Basissprache verwendet.");
    $out .= $sec('Ansprechpartner', 'contact', '');
    $out .= $sec('Gewinnspiel', 'prize', "enabled: true = nach richtiger Antwort wird ein Los gezogen; false = reines Lernspiel.\ncontact / contact_email: Stelle für Verifizierung/Ausgabe der Gewinne (leer = allgemeiner Ansprechpartner).");
    $out .= $sec('Gewinnkatalog (Gewinne mit Übersetzungen; Auswahl beim Markieren ausgewählter Lose)', 'prize_catalog', "Beispiel: ['id' => 'iphone', 'texts' => ['en' => 'Apple iPhone', 'de' => 'Apple iPhone', 'fr' => 'Un iPhone']]");
    $out .= "\n    // Aktuelle Version der Teilnahmebedingungen (Texte je Sprache in rules/vN.json, versioniert über das Dashboard)\n";
    $out .= '    \'rules_version\' => ' . var_export($c['rules_version'], true) . ",\n";
    $out .= $sec('Rechtliche Links (dauerhaft im Footer sichtbar)', 'legal', '');
    $out .= $sec('Funktionen', 'features', "animations: Animationen (Öffnen, Effekte). sound: Ton-Schalter anzeigen (standardmäßig AUS).\nreferrer: Herkunftsseite (nur Hostname) je Los erfassen. intranet_hosts: z. B. ['intranet.lra-ts.de'].\ndraw_delay: Sekunden Countdown bis zur Ziehung (serverseitig erzwungen).\nmax_draws_per_ip_day: max. Lose je (gehashter) IP-Adresse und Tag, 0 = unbegrenzt (Achtung: Büro-Netze teilen eine IP).\ndevice_marker_max: Gerätemerker – so viele Lose je Tag und Gerät/Browser erlaubt die Seite (0 = Merker aus, 1 = Standard).");
    $out .= $sec('Infoseite: Fragen & Antworten', 'faq', "enabled: alle Fragen & Antworten ein/aus. items: einzelne Punkte ein/aus (how, when, once, prize, result, noprize, who, fair, contact, notes, data).\nDie Spiel- und Teilnahmebedingungen sind immer sichtbar.");
    $out .= $sec('Aufbewahrung', 'retention', "event_days: Ereignisdateien älter als N Tage dürfen gelöscht werden.\nauto_delete: true = beim Öffnen des Dashboards automatisch löschen.");
    $out .= $sec('Administration', 'admin', "path: geheimer Ordnername des Dashboards (nicht ändern – Ordner wurde so angelegt).\nuser: Benutzername. Passwort-Hash liegt in secret.php.");
    $out .= $sec('GESCHÜTZTER VORSCHAUMODUS', 'preview', "enabled:          true = Vorschau im Dashboard verfügbar (NUR mit Admin-Anmeldung).\n                  Der öffentliche Kalender bleibt IMMER bei den echten Datumsregeln.\nunlock_all_days:  true = in der Vorschau sind alle Elemente gleichzeitig spielbar.\nsimulated_date:   z. B. '2026-12-15' = Vorschau verhält sich wie an diesem Tag; null = echtes Datum.\n                  (Kann in der Vorschau-Leiste temporär überschrieben werden.)\nseparate_test_storage: muss true bleiben – Testdaten liegen getrennt in test/.");
    $out .= $sec('Sicherheit', 'security', "require_https: muss im Produktivbetrieb true sein.");
    return $out . "];\n";
}

/** Schlüssel rekursiv sortieren (Listen bleiben in Reihenfolge) – für den typgenauen Inhaltsvergleich. */
function ca_ksort_rec(mixed $a): mixed
{
    if (!is_array($a)) { return $a; }
    $a = array_map('ca_ksort_rec', $a);
    if (!array_is_list($a)) { ksort($a); }
    return $a;
}

function ca_save_config(string $dir, array $cfg): void
{
    $php = ca_render_config($cfg);
    // Plausibilitätsprüfung: erzeugte Datei muss wieder dasselbe Array liefern
    $tmp = $dir . '/.config-check-' . bin2hex(random_bytes(4)) . '.php';
    ca_write_atomic($tmp, $php);
    try {
        $back = require $tmp;
    } finally {
        @unlink($tmp);
    }
    if (ca_ksort_rec($back) !== ca_ksort_rec($cfg)) { throw new RuntimeException('Konfiguration konnte nicht sicher geschrieben werden.'); }
    ca_write_atomic($dir . '/config.php', $php);
    if (function_exists('opcache_invalidate')) { @opcache_invalidate($dir . '/config.php', true); }
}

function ca_admin_log(array $T, string $user, string $action, array $details = []): void
{
    ca_append($T['dir'] . '/admin_log.jsonl', json_encode(['t' => ca_ts(), 'u' => $user, 'a' => $action, 'x' => $details], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/* =====================================================================
 * Router
 * ===================================================================*/
function ca_fail(Throwable $e, bool $json): never
{
    $status = $e instanceof CaHttpError ? $e->status : 500;
    $msg = $e instanceof CaHttpError ? $e->getMessage() : 'Interner Fehler. Bitte später erneut versuchen.';
    if (!$e instanceof CaHttpError) { error_log('[CyberAdvent] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
    if (headers_sent()) { exit; }
    ca_headers();
    if ($json) { ca_json_out(['ok' => false, 'error' => $msg, 'err' => $e instanceof CaHttpError ? $e->codeName : 'error'], $status); }
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>CyberAdvent</title></head>'
       . '<body style="font-family:system-ui,sans-serif;background:#0b1a33;color:#fff8ec;display:grid;place-items:center;min-height:100vh;margin:0">'
       . '<main style="max-width:560px;padding:24px;text-align:center"><h1>🎄 CyberAdvent</h1><p>' . h($msg) . '</p></main></body></html>';
    exit;
}

function ca_main(): void
{
    $isApi = isset($_GET['api']) || (CA_ENTRY === 'admin' && ($_GET['p'] ?? '') === 'api');
    try {
        if (CA_ENTRY === 'setup') {
            require CA_APP . '/setup.php';
            ca_setup_main();
            return;
        }
        if (!defined('CA_TENANT')) { throw new CaHttpError(404, 'Nicht gefunden'); }
        if (CA_ENTRY === 'public') {
            require CA_APP . '/public.php';
            ca_public_main(CA_TENANT);
            return;
        }
        if (CA_ENTRY === 'admin') {
            require CA_APP . '/public.php';
            require CA_APP . '/admin.php';
            ca_admin_main(CA_TENANT);
            return;
        }
        throw new CaHttpError(404, 'Nicht gefunden');
    } catch (Throwable $e) {
        ca_fail($e, $isApi);
    }
}
