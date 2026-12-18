<?php
/**
 * CyberAdvent – einfacher Lasttest gegen den GESCHÜTZTEN VORSCHAUMODUS
 * (berührt keine Produktivdaten; Testdaten danach im Dashboard löschen).
 *
 * Voraussetzungen: PHP 8.1+ mit cURL auf DEINEM Rechner, Vorschau in config.php aktiviert,
 * 'unlock_all_days' => true und im Dashboard „Max. Lose je IP und Tag“ = 0.
 *
 *   php tests/loadtest.php https://example.de/landratsamt_traunstein/intern-xxxx/ admin 'Passwort' 30 200
 *
 * Je Durchlauf: open → answer(falsch) → answer(richtig) → Countdown abwarten → draw.
 * Ausgabe: Durchsatz, Fehlerquote und Antwortzeiten (Median, p95, max) je Aktion.
 */
declare(strict_types=1);
[$_, $url, $user, $pw, $conc, $total] = array_pad($argv, 6, null);
if (!$url || !$user || $pw === null) { fwrite(STDERR, "Aufruf: php loadtest.php <dashboard-url> <user> <passwort> [parallel=20] [durchläufe=100]\n"); exit(2); }
$conc = max(1, (int)($conc ?? 20));
$total = max(1, (int)($total ?? 100));
$url = rtrim($url, '/') . '/';
$Q = json_decode((string)@file_get_contents(__DIR__ . '/../cyberadvent_app/lang/en.json'), true);   // richtige Antworten liefert der Server nie
$ans = [];
foreach (array_values($Q['items'] ?? []) as $i => $it) { $ans[$i + 1] = (int)($it['correct'] ?? 0); }
$maxDay = max(1, count($ans));

function mk(string $url, string $user, string $pw, string $action, array $body): CurlHandle
{
    $ch = curl_init($url . '?p=api&a=' . $action);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_USERPWD => "$user:$pw", CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CyberAdvent: 1'], CURLOPT_POSTFIELDS => json_encode($body)]);
    return $ch;
}
$st = json_decode((string)curl_exec(mk($url, $user, $pw, 'state', ['lang' => 'en'])), true);
if (!is_array($st['days'] ?? null)) { fwrite(STDERR, "Vorschau-API nicht erreichbar (Vorschau aktiviert? Zugangsdaten?)\n"); exit(1); }
$maxDay = min($maxDay, count($st['days']));
$steps = ['open', 'wrong', 'answer', 'draw'];
$queue = range(1, $total); $active = []; $waiting = [];
$times = []; $errors = []; $lose = 0;
$mh = curl_multi_init();
$t0 = microtime(true);
$launch = static function (int $id, array &$v) use ($mh, $url, $user, $pw, $ans, $steps) {
    $s = $steps[$v['step']]; $d = $v['day'];
    $body = match ($s) { 'open' => ['day' => $d, 'lang' => 'en'], 'wrong' => ['day' => $d, 'choice' => ($ans[$d] + 1) % 3, 'lang' => 'en'], 'answer' => ['day' => $d, 'choice' => $ans[$d], 'lang' => 'en'], 'draw' => ['ticket' => $v['ticket'], 'lang' => 'en'] };
    $v['ch'] = mk($url, $user, $pw, $s === 'wrong' ? 'answer' : $s, $body); $v['t'] = microtime(true); $v['name'] = $s;
    curl_multi_add_handle($mh, $v['ch']);
};
while ($queue || $active || $waiting) {
    while ($queue && count($active) + count($waiting) < $conc) {
        $id = array_shift($queue);
        $active[$id] = ['step' => 0, 'day' => random_int(min(2, $maxDay), $maxDay), 'ticket' => ''];
        $launch($id, $active[$id]);
    }
    foreach ($waiting as $id => $v) { if (microtime(true) >= $v['at']) { unset($waiting[$id]); $active[$id] = $v; $launch($id, $active[$id]); } }
    curl_multi_exec($mh, $running);
    curl_multi_select($mh, 0.05);
    while ($info = curl_multi_info_read($mh)) {
        foreach ($active as $id => $v) {
            if ($v['ch'] !== $info['handle']) { continue; }
            $times[$v['name']][] = (microtime(true) - $v['t']) * 1000;
            $status = (int)curl_getinfo($v['ch'], CURLINFO_RESPONSE_CODE);
            $j = json_decode((string)curl_multi_getcontent($v['ch']), true);
            curl_multi_remove_handle($mh, $v['ch']);
            unset($active[$id]);
            if ($status !== 200 || !($j['ok'] ?? false)) { $errors[] = $v['name'] . ' HTTP ' . $status . ' ' . ($j['error'] ?? ''); break; }
            if ($v['name'] === 'draw') { $lose++; break; }
            $v['step']++;
            if ($v['name'] === 'answer') { $v['ticket'] = (string)($j['ticket'] ?? ''); $waiting[$id] = $v + ['at' => microtime(true) + (int)($j['delay'] ?? 10) + 0.2]; }
            else { $active[$id] = $v; $launch($id, $active[$id]); }
            break;
        }
    }
}
$dur = microtime(true) - $t0;
$req = array_sum(array_map('count', $times));
printf("\n%d Durchläufe, %d parallel, %d Anfragen in %.1f s (inkl. Countdown-Wartezeit)\n", $total, $conc, $req, $dur);
printf("Lose gezogen: %d, Fehler: %d (%.2f %%)\n\n", $lose, count($errors), $req ? count($errors) / $req * 100 : 0);
printf("%-8s %6s %8s %8s %8s\n", 'Aktion', 'n', 'Median', 'p95', 'Max');
foreach ($times as $k => $arr) {
    sort($arr);
    $p = static fn(float $q) => $arr[(int)min(count($arr) - 1, floor(count($arr) * $q))];
    printf("%-8s %6d %6.0fms %6.0fms %6.0fms\n", $k, count($arr), $p(0.5), $p(0.95), end($arr));
}
if ($errors) { echo "\nErste Fehler:\n  " . implode("\n  ", array_slice(array_unique($errors), 0, 10)) . "\n"; }
echo "\nDanach: Dashboard → Wartung → „Alle Testdaten löschen“, IP-Tageslimit zurückstellen.\n";
