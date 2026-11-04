<?php
/**
 * For the phone app when someone turns on "Count me on campus": a signed token for this device, the campus fence the
 * app checks against, and how often to ping. JSON. ?device=<id> renews the token of a device that already has one.
 * &consent=1 (app 1.7+, after the person agreed) links the token to their account, so the phone's inside / outside
 * counts like a gate scan (includes/presence.php); older apps get an anonymous token as before.
 */
require_once __DIR__ . '/../includes/init.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
if (!current_user()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Sign in first.']);
    exit;
}
$userId = (int) current_user()['id'];
// Agreeing again starts a new link: tokens from before it (another phone, or before a sign-out) stop working.
$stmt = $conn->prepare('UPDATE users SET presence_linked_at = NOW() WHERE id = ? AND ? = 1');
$consent = (int) (($_GET['consent'] ?? '') === '1');
$stmt->bind_param('ii', $userId, $consent);
$stmt->execute();
$stmt->close();
$stmt = $conn->prepare('SELECT presence_linked_at IS NOT NULL AS linked FROM users WHERE id = ?');
$stmt->bind_param('i', $userId);
$stmt->execute();
$linked = (bool) ($stmt->get_result()->fetch_assoc()['linked'] ?? false);
$stmt->close();
$issued = presence_issue_token(isset($_GET['device']) ? (string) $_GET['device'] : null, $linked ? $userId : null);
$firstName = trim((string) (user_profile($conn)['first_name'] ?? ''));
echo json_encode([
    'ok' => true,
    'token' => $issued['token'],
    'linked' => $linked,
    'device' => $issued['device'],
    'expires' => $issued['expires'],
    'fence' => presence_fence($conn),
    // Buffer zone in metres outside the fence: a reading there keeps the last side (for app versions that read it).
    'buffer' => PRESENCE_FENCE_BUFFER_METRES,
    // Readings saved while offline can be sent later with at=<unix seconds>, up to this many seconds old.
    'readingMaxAge' => PRESENCE_READING_MAX_AGE,
    // App 1.10+: the building outlines and the area grid, so the phone can say where on campus it is (never coordinates).
    'buildings' => presence_buildings_for_phone($conn),
    'grid' => presence_grid($conn),
    'pingUrl' => rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/CampusPresense_2.0/user/presence_token.php'), 2), '/') . '/presence_ping.php',
    'everySeconds' => 60,
    // Shown by the phone itself, at most once a day, when it first sees itself inside the fence (kept on the phone).
    'welcome' => $firstName !== '' ? "Welcome to EVSU, {$firstName}!" : 'Welcome to EVSU!',
]);
