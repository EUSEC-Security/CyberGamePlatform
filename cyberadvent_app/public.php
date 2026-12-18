<?php
/**
 * CyberAdvent – öffentliche Seite + JSON-API (mehrsprachig, Theme-fähig)
 * Ohne Teilnehmerkonto, ohne Kennung, ohne Cookies.
 * Wird auch von der geschützten Vorschau im Dashboard verwendet (dann mit Testspeicher).
 */
declare(strict_types=1);
if (!defined('CA_ENTRY')) { http_response_code(403); exit; }

function ca_public_main(string $slug): void
{
    $T = ca_load_tenant($slug, false);
    if ($T['cfg']['security']['require_https']) { ca_enforce_https(); }
    if (isset($_GET['asset'])) { ca_serve_image($T, (string)$_GET['asset']); }
    if (isset($_GET['api'])) {
        ca_headers();
        ca_api($T, (string)$_GET['api']);
    }
    ca_render_calendar($T, ['assets' => CA_ASSETS, 'api' => './?api=', 'img_base' => './', 'keep' => []]);
}

/* =====================================================================
 * JSON-API
 * ===================================================================*/
function ca_api(array $T, string $action): never
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { throw new CaHttpError(405, 'Nur POST erlaubt'); }
    ca_require_same_origin(true);
    $in = ca_json_in();
    $lang = ca_detect_lang($T, $in['lang'] ?? null);
    $L = ca_lang($T, $lang);
    try {
        switch ($action) {
            case 'state':  ca_json_out(ca_state_payload($T));
            case 'open':   ca_json_out(ca_do_open($T, ca_api_day($T, $in), $lang));
            case 'answer': ca_json_out(ca_do_answer($T, ca_api_day($T, $in), $in['choice'] ?? null, $lang));
            case 'draw':   ca_json_out(ca_do_draw($T, (string)($in['ticket'] ?? ''), $in['ref'] ?? '', $lang));
        }
    } catch (CaHttpError $e) {
        $msg = $L['ui']['err_' . $e->codeName] ?? null;
        throw new CaHttpError($e->status, is_string($msg) ? $msg : $e->getMessage(), $e->codeName);
    }
    throw new CaHttpError(404, 'Unbekannte Aktion');
}

function ca_api_day(array $T, array $in): int
{
    $d = $in['day'] ?? null;
    if (!is_int($d) || $d < 1 || $d > ca_item_count($T)) { throw new CaHttpError(400, 'Ungültiges Element'); }
    return $d;
}

/** Status aller Elemente – enthält KEINE Inhalte oder Antworten. */
function ca_state_payload(array $T): array
{
    $clock = ca_clock($T);
    $days = [];
    for ($d = 1; $d <= $clock['count']; $d++) {
        $st = ca_day_active($clock, $d) ? 'today' : (ca_day_past($clock, $d) ? 'past' : 'locked');
        $days[] = ['d' => $d, 'st' => $st, 'date' => ca_item_date($T, $d)];
    }
    return ['ok' => true, 'clock' => $clock, 'days' => $days, 'prize' => (bool)$T['cfg']['prize']['enabled'], 'test' => $T['test']];
}

/** Inhalt eines Elements. Antwortindex wird NIE übertragen; Erklärung nur nach Lösung bzw. für vergangene Elemente. */
function ca_day_content(array $T, int $d, string $lang, bool $withExplanation): array
{
    $q = ca_items($T, $lang)[$d];
    $c = [
        'd' => $d, 'date' => ca_item_date($T, $d), 'icon' => (string)($q['icon'] ?? '🎁'), 'title' => (string)$q['title'],
        'text' => (string)($q['text'] ?? ''), 'example' => (string)($q['example'] ?? ''), 'question' => (string)($q['question'] ?? ''),
        'options' => array_values(array_map('strval', $q['options'])), 'tip' => (string)($q['tip'] ?? ''), 'example_title' => (string)($q['example_title'] ?? ''), 'poll' => ($q['correct'] ?? null) === null,
    ];
    if ($withExplanation) { $c['explanation'] = (string)($q['explanation'] ?? ''); }
    return $c;
}

/** Heute: Quiz. Vergangene Elemente: zum Nachlesen inkl. Erklärung, ohne Los. Zukunft: gesperrt. */
function ca_do_open(array $T, int $d, string $lang): array
{
    $clock = ca_clock($T);
    if (ca_day_active($clock, $d)) {
        ca_event($T, 'door_opened', ['d' => $d]);
        return ['ok' => true, 'mode' => 'quiz', 'content' => ca_day_content($T, $d, $lang, false), 'prize' => (bool)$T['cfg']['prize']['enabled'], 'rules_v' => (int)$T['cfg']['rules_version']];
    }
    if (ca_day_past($clock, $d)) {
        return ['ok' => true, 'mode' => 'past', 'content' => ca_day_content($T, $d, $lang, true)];
    }
    throw new CaHttpError(403, 'Element ' . $d . ' ist noch nicht geöffnet.', 'locked');
}

/** Antwort prüfen. Bei richtiger Antwort: signiertes Ziehungsticket (das Los zieht erst der Server nach dem Countdown). */
function ca_do_answer(array $T, int $d, mixed $choice, string $lang): array
{
    if (!ca_day_active(ca_clock($T), $d)) { throw new CaHttpError(403, 'Diese Mission kann heute nicht gelöst werden.', 'inactive'); }
    $q = ca_items($T, $lang)[$d];
    if (!is_int($choice) || $choice < 0 || $choice >= count($q['options'])) { throw new CaHttpError(400, 'Ungültige Antwort'); }
    if (!ca_rate($T, $T['test'] ? 'answer-test' : 'answer', 3000, 3600)) { throw new CaHttpError(429, 'Zu viele Anfragen von diesem Netzwerk.', 'rate'); }
    $ok = ($q['correct'] ?? null) === null || $choice === (int)$q['correct'];
    if (!$ok) {
        ca_event($T, 'answer_wrong', ['d' => $d]);
        return ['ok' => true, 'correct' => false];
    }
    ca_event($T, 'answer_correct', ['d' => $d]);
    $res = ['ok' => true, 'correct' => true, 'explanation' => (string)($q['explanation'] ?? '')];
    if ($T['cfg']['prize']['enabled']) {
        $res['ticket'] = ca_draw_ticket($T, $d);
        $res['delay'] = max(0, (int)$T['cfg']['features']['draw_delay']);
    }
    return $res;
}

/** Los ziehen – Ergebnis wird genau einmal ausgeliefert und ist danach für den Browser nicht mehr abrufbar. */
function ca_do_draw(array $T, string $ticket, mixed $ref, string $lang): array
{
    if (!$T['cfg']['prize']['enabled']) { throw new CaHttpError(403, 'Derzeit findet keine Verlosung statt.', 'noprize'); }
    $r = ca_draw($T, $ticket, ca_classify_referrer($T, $ref));
    $L = ca_lang($T, $lang);
    $fmt = (string)($L['meta']['datetime_format'] ?? 'Y-m-d H:i:s');
    $drawn = (new DateTimeImmutable($r['drawn']))->setTimezone(ca_tz($T));
    $def = ca_default_lang($T);
    return [
        'ok' => true, 'nr' => $r['nr'], 'check' => $r['check'], 'day' => $r['day'],
        'time' => $drawn->format($fmt), 'time_iso' => $drawn->format('Y-m-d H:i:s'),
        'title' => (string)ca_items($T, $lang)[$r['day']]['title'], 'title_fallback' => (string)ca_items($T, $def)[$r['day']]['title'],
        'institution' => (string)$T['cfg']['institution']['name'], 'pickup' => ca_pickup_line($T),
        'deadline' => ca_text($T, 'prize_deadline', $lang), 'test' => $T['test'],
    ];
}

/** "Name, Abteilung (mail@…)" der Stelle für Verifizierung/Abholung. */
function ca_pickup_line(array $T): string
{
    $c = $T['cfg'];
    $name = trim((string)$c['prize']['contact']);
    $mail = trim((string)$c['prize']['contact_email']);
    if ($name === '') { $name = trim(implode(', ', array_filter([(string)$c['contact']['name'], (string)$c['contact']['department']]))); }
    if ($mail === '') { $mail = (string)$c['contact']['email']; }
    return $name . ($mail !== '' ? ' (' . $mail . ')' : '');
}

/* =====================================================================
 * Seite
 * ===================================================================*/
function ca_hex_mix(string $hex, string $with, float $t): string
{
    $a = sscanf(ltrim($hex, '#'), '%02x%02x%02x');
    $b = sscanf(ltrim($with, '#'), '%02x%02x%02x');
    $c = [];
    for ($i = 0; $i < 3; $i++) { $c[] = (int)round($a[$i] + ($b[$i] - $a[$i]) * $t); }
    return sprintf('#%02x%02x%02x', ...$c);
}

function ca_safe_color(string $c, string $fallback): string
{
    return preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? strtolower($c) : $fallback;
}

function ca_safe_url(string $u): string
{
    return preg_match('#^https://[^\s"\'<>]+$#i', $u) ? $u : '#';
}

/** Theme-Name prüfen (Dateien müssen in ca-assets/themes/ existieren). */
function ca_theme(array $T): array
{
    $name = (string)($T['cfg']['theme']['name'] ?? 'advent');
    if (!preg_match('/^[a-z0-9_-]{1,40}$/', $name)) { $name = 'advent'; }
    $shape = (string)($T['cfg']['theme']['shape'] ?? 'rounded');
    if (!in_array($shape, CA_SHAPES, true)) { $shape = 'rounded'; }
    return ['name' => $name, 'shape' => $shape];
}

/**
 * Gibt die vollständige Seite aus.
 * $o: assets, api, img_base, preview (array|null), admin_csrf, keep (Query-Parameter für Sprachlinks)
 */
function ca_render_calendar(array $T, array $o): never
{
    $lang = ca_detect_lang($T, $_GET['lang'] ?? null);
    $L = ca_lang($T, $lang);
    $c = $T['cfg'];
    $t = static fn(string $k, array $v = []) => h(ca_t($L, $k, $v));
    $txt = static fn(string $k) => ca_text($T, $k, $lang);
    $nonce = base64_encode(random_bytes(16));
    ca_headers($nonce, true);
    header('Content-Type: text/html; charset=utf-8');
    header('Content-Language: ' . $lang);
    header('Vary: Accept-Language');
    $main = ca_safe_color((string)$c['branding']['color_main'], '#0b1a33');
    $acc = ca_safe_color((string)$c['branding']['color_accent'], '#e8c26a');
    $theme = ca_theme($T);
    $assets = $o['assets'];
    $v = '?v=' . CA_VERSION;
    $g = ca_game($T);
    $count = $g['items'];
    $prizeOn = (bool)$c['prize']['enabled'];
    $rulesV = (int)$c['rules_version'];
    $winners = $prizeOn ? ca_winners($T) : [];
    $pickup = ca_pickup_line($T);
    $inst = (string)$c['institution']['name'];
    $title = $txt('title') ?: ca_t($L, 'default_title', ['count' => $count]);
    $subtitle = $txt('subtitle') ?: ca_t($L, 'default_subtitle', ['count' => $count]);
    $deadline = $txt('prize_deadline');
    $contactLine = trim(implode(', ', array_filter([(string)$c['contact']['name'], (string)$c['contact']['department']])));
    $email = filter_var((string)$c['contact']['email'], FILTER_VALIDATE_EMAIL) ? (string)$c['contact']['email'] : '';
    $reg = ca_lang_registry()['languages'];
    $langs = ca_available_langs($T);
    $def = ca_default_lang($T);
    $pdfKeys = ['pdf_heading', 'pdf_item', 'pdf_warning', 'pdf_contact', 'pdf_published', 'pdf_created', 'pdf_test', 'los_nr', 'los_time', 'los_check'];
    $Ldef = ca_lang($T, $def);
    $clientCfg = [
        'api' => $o['api'], 'lang' => $lang, 'locale' => (string)($L['meta']['locale'] ?? $lang), 'rules_v' => $rulesV,
        'storage_key' => 'cyberadvent:' . $T['slug'] . ':' . $g['start'] . ($T['test'] ? ':test' : ''),
        'animations' => (bool)$c['features']['animations'], 'sound' => (bool)$c['features']['sound'],
        'referrer' => (bool)$c['features']['referrer'], 'marker_max' => max(0, (int)$c['features']['device_marker_max']),
        'prize' => $prizeOn, 'test' => $T['test'], 'institution' => $inst, 'title' => $title, 'pickup' => $pickup,
        'theme' => $theme, 'count' => $count, 'tz' => (string)$c['timezone'],
        'i18n' => $T['test'] ? $L['ui'] : array_filter($L['ui'], static fn($k) => !str_starts_with((string)$k, 'test_'), ARRAY_FILTER_USE_KEY), 'pdf_fallback' => array_intersect_key($Ldef['ui'], array_flip($pdfKeys)),
        'preview' => $o['preview'] ?? null, 'csrf' => $o['admin_csrf'] ?? null,
    ];
    $whenKey = $g['mode'] === 'all' ? 'faq_when_all' : 'faq_when_daily';
    // Unterseiten: Kalender (Standard), „So funktioniert's & Teilnahmebedingungen“, „Ausgewählte Lose“
    $view = is_string($_GET['view'] ?? null) && in_array($_GET['view'], ['info', 'winners'], true) ? $_GET['view'] : 'calendar';
    if ($view === 'winners' && !$prizeOn) { $view = 'calendar'; }
    $keep = static fn(array $extra) => array_filter(array_intersect_key($_GET, array_flip(['p', 'store', 'lang'])), 'is_string') + $extra;
    $pageUrl = static function (string $to, string $frag = '') use ($keep): string {
        $q = $keep([]);
        unset($q['view']);
        if ($to !== 'calendar') { $q = ['view' => $to] + $q; }
        $qs = http_build_query($q);
        return ($qs === '' ? './' : '?' . $qs) . ($frag !== '' ? '#' . $frag : '');
    };
    $langUrl = static function (string $code) use ($view): string {
        $q = array_filter(array_intersect_key($_GET, array_flip(['p', 'store'])), 'is_string');
        return '?' . http_build_query(($view !== 'calendar' ? ['view' => $view] : []) + $q + ['lang' => $code]);
    };
    $cur = static fn(string $v) => $v === $view ? ' aria-current="page"' : '';
    $br = $c['branding'];
    $logoH = max(20, min(160, (int)($br['logo_size'] ?? 42)));
    $logoFootH = max(20, min(240, (int)($br['logo_size_footer'] ?? 56)));
    $footLogo = ca_image_url($T, 'logo_footer', $assets, $o['img_base']);
    $losBg = ca_los_bg($T);
    $clientCfg['los'] = ['bg' => $losBg, 'fg' => ca_text_on($losBg), 'mm' => max(8, min(40, (int)($br['los_logo_mm'] ?? 16)))];
    $clientCfg['page'] = $view;
    ?>
<!DOCTYPE html>
<html lang="<?= h($lang) ?>" dir="<?= h((string)($L['meta']['dir'] ?? 'ltr')) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="referrer" content="same-origin">
<meta name="robots" content="noindex,nofollow">
<meta name="color-scheme" content="dark">
<link rel="icon" href="data:,">
<title><?= $view === 'info' ? $t('nav_info') . ' – ' : ($view === 'winners' ? $t('winners_title') . ' – ' : '') ?><?= h($title) ?><?= $T['test'] ? ' – TEST' : '' ?></title>
<link rel="stylesheet" href="<?= h($assets) ?>style.css<?= h($v) ?>">
<link rel="stylesheet" href="<?= h($assets) ?>themes/<?= h($theme['name']) ?>.css<?= h($v) ?>">
<style nonce="<?= h($nonce) ?>">:root{--bg:<?= $main ?>;--bg-2:<?= ca_hex_mix($main, '#ffffff', .07) ?>;--bg-3:<?= ca_hex_mix($main, '#ffffff', .16) ?>;--accent:<?= $acc ?>;--accent-soft:<?= ca_hex_mix($acc, '#ffffff', .72) ?>;--accent-deep:<?= ca_hex_mix($acc, '#000000', .5) ?>;--logo-h:<?= $logoH ?>px;--logo-foot-h:<?= $logoFootH ?>px}</style>
</head>
<body class="view-<?= h($view) ?> theme-<?= h($theme['name']) ?><?= $c['features']['animations'] ? '' : ' no-anim' ?><?= $T['test'] ? ' is-test' : '' ?>">
<?php if ($T['test']): ?>
<div class="testbar" role="status">
  <strong><?= $t('test_banner') ?></strong>
  <span class="testbar-info" id="testInfo"></span>
  <span class="testbar-tools">
    <label><?= $t('test_date') ?> <input type="date" id="tDate"></label>
    <button type="button" id="tDateSet"><?= $t('test_set') ?></button>
    <button type="button" id="tDateReal"><?= $t('test_real') ?></button>
    <label><input type="checkbox" id="tAll"> <?= $t('test_all') ?></label>
    <button type="button" id="tMarker"><?= $t('test_marker') ?></button>
    <button type="button" id="tReset"><?= $t('test_reset') ?></button>
    <a href="./">← <?= $t('test_back') ?></a>
  </span>
</div>
<?php endif; ?>
<canvas id="fxCanvas" aria-hidden="true"></canvas>
<header class="site-head">
  <div class="head-inner">
    <img class="logo" src="<?= h(ca_image_url($T, 'logo_left', $assets, $o['img_base'])) ?>" alt="<?= $t('logo_left') ?>">
    <nav class="head-nav" aria-label="Navigation">
      <a href="<?= h($pageUrl('calendar')) ?>"<?= $cur('calendar') ?>><span aria-hidden="true">📅</span> <?= $t('nav_calendar') ?></a>
      <a href="<?= h($pageUrl('info')) ?>"<?= $cur('info') ?>><span aria-hidden="true">ℹ️</span> <?= $t('nav_info') ?></a>
      <?php if ($prizeOn): ?><a href="<?= h($pageUrl('winners')) ?>"<?= $cur('winners') ?>><span aria-hidden="true">🎁</span> <?= $t('winners_title') ?><?= $winners ? ' <span class="badge">' . count($winners) . '</span>' : '' ?></a><?php endif; ?>
      <?php if (count($langs) > 1): ?>
      <details class="lang">
        <summary aria-label="<?= $t('lang_label') ?>"><span aria-hidden="true"><?= h((string)($reg[$lang]['flag'] ?? '🌐')) ?></span> <?= h(strtoupper($lang)) ?></summary>
        <ul>
          <?php foreach ($langs as $lc): ?>
          <li><a href="<?= h($langUrl($lc)) ?>" hreflang="<?= h($lc) ?>" lang="<?= h($lc) ?>"<?= $lc === $lang ? ' aria-current="true"' : '' ?>><span aria-hidden="true"><?= h((string)($reg[$lc]['flag'] ?? '🌐')) ?></span> <?= h((string)($reg[$lc]['name'] ?? $lc)) ?></a></li>
          <?php endforeach; ?>
        </ul>
      </details>
      <?php endif; ?>
    </nav>
    <img class="logo" src="<?= h(ca_image_url($T, 'logo_right', $assets, $o['img_base'])) ?>" alt="<?= $t('logo_right', ['institution' => $inst]) ?>">
  </div>
</header>

<main class="page">
<?php if ($view === 'calendar'): ?>
  <section class="hero">
    <?php if ($txt('org_text') !== '' || $inst !== ''): ?><p class="eyebrow"><?= h($txt('org_text') ?: $inst) ?></p><?php endif; ?>
    <h1><?= h($title) ?></h1>
    <p class="lead"><?= h($subtitle) ?></p>
    <p class="status" id="todayLine" aria-live="polite"></p>
  </section>

  <?php if ($winners): ?>
  <a class="panel teaser winners-teaser" href="<?= h($pageUrl('winners')) ?>">
    <span class="teaser-icon" aria-hidden="true">🎁</span>
    <span class="teaser-text"><b><?= $t('winners_teaser', ['n' => count($winners)]) ?></b> <?= $t('winners_teaser_sub') ?></span>
    <span class="teaser-go" aria-hidden="true">→</span>
  </a>
  <?php endif; ?>

  <section id="calendar" aria-label="<?= $t('nav_calendar') ?>">
    <div class="grid shape-<?= h($theme['shape']) ?><?= $count <= 12 ? ' few' : '' ?>" id="grid"></div>
  </section>

  <a class="panel teaser" href="<?= h($pageUrl('info')) ?>">
    <span class="teaser-icon" aria-hidden="true">ℹ️</span>
    <span class="teaser-text"><b><?= $t('nav_info') ?></b> <?= $t('info_teaser_sub') ?></span>
    <span class="teaser-go" aria-hidden="true">→</span>
  </a>

<?php elseif ($view === 'info'): ?>
  <section class="hero hero-sub">
    <p class="back"><a href="<?= h($pageUrl('calendar')) ?>">← <?= $t('back_to_calendar') ?></a></p>
    <h1><?= $t('nav_info') ?></h1>
  </section>
  <section id="info" class="info">
    <div class="panel intro">
      <h2><?= $t('info_title') ?></h2>
      <p class="lead-sm"><?= $t('info_lead', ['count' => $count]) ?><?= $prizeOn ? $t('info_lead_prize') : '' ?></p>
      <p class="hint"><?= $t('info_hint') ?></p>
    </div>
    <?php $fq = static fn(string $k): bool => ca_faq_on($T, $k); $faqAny = false; foreach (array_keys(CA_FAQ_ITEMS) as $fk) { $faqAny = $faqAny || $fq($fk); } ?>
    <?php if ($faqAny): ?>
    <div class="faq">
      <?php if ($fq('how')): ?><details open><summary><?= $t('faq_how_q') ?></summary><p><?= $t('faq_how_a') ?><?= $prizeOn ? $t('faq_how_prize', ['delay' => (int)$c['features']['draw_delay']]) : '' ?></p></details><?php endif; ?>
      <?php if ($fq('when')): ?><details><summary><?= $t('faq_when_q') ?></summary><p><?= $t($whenKey, ['start' => ca_fmt_date($L, $g['start']), 'end' => ca_fmt_date($L, $g['end']), 'tz' => (string)$c['timezone']]) ?></p></details><?php endif; ?>
      <?php if ($prizeOn): ?>
      <?php if ($fq('once')): ?><details open class="warn"><summary><?= $t('faq_once_q') ?></summary><p><?= $t('faq_once_a') ?></p></details><?php endif; ?>
      <?php if ($fq('prize') && ($txt('prize_name') !== '' || $txt('prize_description') !== '')): ?>
      <details><summary><?= $t('faq_prize_q') ?></summary>
        <div class="prize">
          <?php $pimg = ca_image_url($T, 'prize', $assets, $o['img_base']); if ($pimg !== ''): ?><img src="<?= h($pimg) ?>" alt=""><?php endif; ?>
          <div><?php if ($txt('prize_name') !== ''): ?><p><b><?= h($txt('prize_name')) ?></b><?= (int)$c['prize']['count'] > 1 ? ' (' . (int)$c['prize']['count'] . '×)' : '' ?></p><?php endif; ?><?= ca_richtext($txt('prize_description')) ?></div>
        </div>
      </details>
      <?php endif; ?>
      <?php if ($fq('result')): ?><details><summary><?= $t('faq_result_q') ?></summary><p><?= $t('faq_result_a', ['contact' => $pickup]) ?><?= $deadline !== '' ? $t('faq_result_deadline', ['deadline' => $deadline]) : '' ?> <a href="<?= h($pageUrl('winners')) ?>"><?= $t('winners_title') ?> →</a></p><?= ca_richtext($txt('prize_conditions')) ?></details><?php endif; ?>
      <?php else: ?>
      <?php if ($fq('noprize')): ?><details><summary><?= $t('faq_noprize_q') ?></summary><p><?= $t('faq_noprize_a') ?></p></details><?php endif; ?>
      <?php endif; ?>
      <?php if ($fq('who')): ?><details><summary><?= $t('faq_who_q') ?></summary><p><?= $t('faq_who_a', ['institution' => $inst]) ?><?= $prizeOn ? $t('faq_who_prize') : '' ?></p></details><?php endif; ?>
      <?php if ($fq('fair')): ?><details><summary><?= $t('faq_fair_q') ?></summary><p><?= $t('faq_fair_a') ?></p></details><?php endif; ?>
      <?php if ($fq('contact')): ?><details><summary><?= $t('faq_contact_q') ?></summary><p><?= h($contactLine) ?><?php if ($email): ?><br><a href="mailto:<?= h($email) ?>"><?= h($email) ?></a><?php endif; ?></p><?= ca_richtext($txt('contact_text')) ?></details><?php endif; ?>
      <?php if ($fq('notes') && $txt('notes') !== ''): ?><details open><summary><?= $t('faq_notes_q') ?></summary><?= ca_richtext($txt('notes')) ?></details><?php endif; ?>
      <?php if ($fq('data')): ?><details><summary><?= $t('faq_data_q') ?></summary><p><?= $t('faq_data_a') ?><?= $c['features']['referrer'] ? $t('faq_data_ref') : '' ?><?= (int)$c['features']['device_marker_max'] > 0 ? $t('faq_data_marker') : '' ?><?= $t('faq_data_more') ?> <a href="<?= h(ca_safe_url(ca_legal_url($T, 'privacy', $lang))) ?>" rel="noopener" target="_blank"><?= $t('privacy') ?></a>.</p></details><?php endif; ?>
    </div>
    <?php endif; ?>
    <div class="panel rules-panel" id="rules">
      <h2><?= $t('rules_title', ['v' => $rulesV]) ?></h2>
      <div class="rules"><?= ca_richtext(ca_rules_text($T, $lang)) ?></div>
    </div>
    <p class="back center"><a class="btn" href="<?= h($pageUrl('calendar')) ?>">📅 <?= $t('back_to_calendar') ?></a></p>
  </section>

<?php else: /* winners */ ?>
  <section class="hero hero-sub">
    <p class="back"><a href="<?= h($pageUrl('calendar')) ?>">← <?= $t('back_to_calendar') ?></a></p>
    <h1><?= $t('winners_title') ?></h1>
  </section>
  <section class="panel winners" aria-labelledby="wTitle">
    <?php if ($winners): ?>
    <div class="winners-head"><span class="winners-icon" aria-hidden="true">🎁</span><h2 id="wTitle"><?= $t('winners_intro') ?></h2></div>
    <ul class="wlist">
      <?php foreach ($winners as $w): $pl = ca_prize_label($T, $w['prize_id'] ?? '', (string)$w['prize'], $lang); ?>
      <li><code><?= h($w['nr']) ?></code><?= $pl !== '' ? ' <span class="wprize">(' . h($pl) . ')</span>' : '' ?><?= $w['collected'] ? ' <span class="picked">✓ ' . $t('winners_collected') . '</span>' : '' ?></li>
      <?php endforeach; ?>
    </ul>
    <p class="winners-contact"><?= $t('winners_contact', ['contact' => $pickup]) ?><?= $deadline !== '' ? ' ' . $t('winners_deadline', ['deadline' => $deadline]) : '' ?></p>
    <?php else: ?>
    <div class="winners-head"><span class="winners-icon" aria-hidden="true">⏳</span><h2 id="wTitle"><?= $t('winners_none') ?></h2></div>
    <p class="winners-contact"><?= $t('winners_none_sub') ?></p>
    <?php endif; ?>
  </section>
  <p class="back center"><a class="btn" href="<?= h($pageUrl('calendar')) ?>">📅 <?= $t('back_to_calendar') ?></a></p>
<?php endif; ?>
</main>

<footer class="site-foot">
  <?php if ($footLogo !== ''): ?><p class="foot-logo"><img class="logo-foot" src="<?= h($footLogo) ?>" alt="<?= $t('logo_footer', ['institution' => $inst]) ?>"></p><?php endif; ?>
  <?php if ($txt('footer_text') !== ''): ?><p><?= h($txt('footer_text')) ?></p><?php endif; ?>
  <?php if ($contactLine !== ''): ?><p><?= $t('footer_contact') ?>: <?= h($contactLine) ?><?php if ($email): ?> · <a href="mailto:<?= h($email) ?>"><?= h($email) ?></a><?php endif; ?></p><?php endif; ?>
  <p class="legal">
    <a href="<?= h(ca_safe_url(ca_legal_url($T, 'privacy', $lang))) ?>" rel="noopener" target="_blank"><?= $t('privacy') ?></a>
    <a href="<?= h(ca_safe_url(ca_legal_url($T, 'imprint', $lang))) ?>" rel="noopener" target="_blank"><?= $t('imprint') ?></a>
    <a href="<?= h($pageUrl('info', 'rules')) ?>"><?= $t('rules_link') ?></a>
  </p>
  <p class="small"><?= $c['legal']['copyright'] !== '' ? h($c['legal']['copyright']) . ' · ' : '' ?><?= $t('no_cookies') ?><?php if ($c['features']['sound']): ?> · <button type="button" id="soundBtn" class="linkbtn" aria-pressed="false"><?= $t('sound_off') ?></button><?php endif; ?></p>
</footer>

<div class="overlay" id="overlay" role="dialog" aria-modal="true" aria-labelledby="mtitle" hidden>
  <div class="modal" id="modal" tabindex="-1"></div>
</div>
<div id="printLos" class="print-los" aria-hidden="true"></div>
<div class="toast" id="toast" role="status" aria-live="polite"></div>
<div id="fx" aria-hidden="true"></div>
<script type="application/json" id="ca-config"><?= ca_json_script($clientCfg) ?></script>
<script src="<?= h($assets) ?>themes/<?= h($theme['name']) ?>.js<?= h($v) ?>"></script>
<script src="<?= h($assets) ?>app.js<?= h($v) ?>"></script>
</body>
</html>
<?php
    exit;
}
