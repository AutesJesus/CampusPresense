<?php
/**
 * "Still on campus" pings from the phone app (POST token=…&inside=1|0, from app 1.7 also why=left|lost|off; optional
 * at=<unix seconds> for a reading saved while offline and sent later, so it is logged at the time it happened). The
 * signed token is the proof, so no sign-in or form token is needed (the app runs in the background). No location is
 * received; only people who linked the switch to their account have their inside / outside kept: see includes/presence.php.
 */
define('CAMPUS_NO_CSRF', true);
require_once __DIR__ . '/includes/init.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}
// at=<unix seconds>: when the phone saw it (readings saved while offline are sent later). Too old: ignored.
$at = presence_reading_time($_POST['at'] ?? null);
if ($at === false) {
    echo json_encode(['ok' => true, 'result' => 'too_old']);
    exit;
}
$result = presence_ping($conn, (string) ($_POST['token'] ?? ''), ($_POST['inside'] ?? '1') !== '0', (string) ($_POST['why'] ?? ''),
    isset($_POST['building']) ? (int) $_POST['building'] : null, isset($_POST['cell']) ? (string) $_POST['cell'] : null, $at,
    isset($_POST['accuracy']) && (int) $_POST['accuracy'] > 0 ? (int) $_POST['accuracy'] : null);
if ($result === 'invalid') http_response_code(403);
echo json_encode(['ok' => $result !== 'invalid', 'result' => $result]);
