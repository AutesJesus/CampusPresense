<?php
/**
 * For the phone app when someone turns on "Count me on campus": a signed token for this device (not linked to
 * the account on the server), the campus fence the app checks against, and how often to ping. JSON.
 * ?device=<id> renews the token of a device that already has one.
 */
require_once __DIR__ . '/../includes/init.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
if (!current_user()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Sign in first.']);
    exit;
}
$issued = presence_issue_token(isset($_GET['device']) ? (string) $_GET['device'] : null);
$firstName = trim((string) (user_profile($conn)['first_name'] ?? ''));
echo json_encode([
    'ok' => true,
    'token' => $issued['token'],
    'device' => $issued['device'],
    'expires' => $issued['expires'],
    'fence' => presence_fence($conn),
    'pingUrl' => rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/CampusPresense_2.0/user/presence_token.php'), 2), '/') . '/presence_ping.php',
    'everySeconds' => 60,
    // Shown by the phone itself, at most once a day, when it first sees itself inside the fence (kept on the phone).
    'welcome' => $firstName !== '' ? "Welcome to EVSU, {$firstName}!" : 'Welcome to EVSU!',
]);
