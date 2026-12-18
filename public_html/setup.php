<?php
/**
 * CyberAdvent – Einrichtungsassistent (öffentliche Einstiegsdatei)
 * Sucht den Programmordner cyberadvent_app/ – bevorzugt AUSSERHALB des Webroots.
 *
 * Falls er nicht automatisch gefunden wird: hier den absoluten Pfad eintragen, z. B.
 *   $CA_APP_DIR = '/usr/www/users/deinname/cyberadvent_app';
 */
declare(strict_types=1);
$CA_APP_DIR = '';

define('CA_ENTRY', 'setup');
define('CA_ASSETS', 'ca-assets/');
define('CA_PUBLIC_DIR', __DIR__);

$candidates = [];
if ($CA_APP_DIR !== '') { $candidates[] = rtrim($CA_APP_DIR, '/'); }
for ($i = 1, $d = __DIR__; $i <= 6 && dirname($d) !== $d; $i++) {
    $d = dirname($d);
    $candidates[] = $d . '/cyberadvent_app';
    $candidates[] = $d . '/cyberadvent-2026/cyberadvent_app';   // falls der ZIP-Ordner komplett hochgeladen wurde
}
$candidates[] = __DIR__ . '/cyberadvent_app';
foreach ($candidates as $c) {
    if (@is_file($c . '/core.php')) {
        require $c . '/core.php';
        ca_main();
        exit;
    }
}
http_response_code(500);
header('Content-Type: text/plain; charset=utf-8');
echo "CyberAdvent: Programmordner 'cyberadvent_app' wurde nicht gefunden.\n\n"
   . "Diese Datei liegt in:\n  " . __DIR__ . "\n\nGesucht wurde in:\n  " . implode("\n  ", $candidates) . "\n\n"
   . "open_basedir (vom Hoster erlaubte Bereiche): " . (ini_get('open_basedir') ?: '(keine Einschränkung)') . "\n\n"
   . "Lösung: Den Ordner cyberadvent_app (mit core.php direkt darin) an einen der oben genannten Orte\n"
   . "hochladen – bevorzugt in dein FTP-Stammverzeichnis neben public_html – oder den Pfad oben in\n"
   . "dieser Datei bei \$CA_APP_DIR eintragen. Siehe docs/INSTALLATION_HETZNER.md\n";
