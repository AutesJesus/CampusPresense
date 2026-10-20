<?php
/**
 * "Am I on campus?" from the phone app each time it is opened (assets/js/presence-here.js). The phone checks its
 * location against the campus fence itself and sends only inside=1 or inside=0; no location is ever received.
 * It counts like a gate scan (see alert_on_campus_sql): scanned in but opened the app at home = outside.
 * POST inside=0|1 with the form token, signed in. JSON.
 */
require_once __DIR__ . '/../includes/init.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
$user = current_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['ok' => false]);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !in_array($_POST['inside'] ?? '', ['0', '1'], true)) {
    http_response_code(422);
    echo json_encode(['ok' => false]);
    exit;
}
// At most one reading every 20 seconds per sign-in (the page checks every couple of minutes anyway).
if (time() - (int) ($_SESSION['presence_here_at'] ?? 0) < 20) {
    echo json_encode(['ok' => true, 'result' => 'ignored']);
    exit;
}
$_SESSION['presence_here_at'] = time();
$changed = presence_geo_record($conn, (int) $user['id'], $_POST['inside'] === '1');
// changed: the side differs from the last reading, so a page showing "on campus" should refresh.
echo json_encode(['ok' => true, 'result' => $_POST['inside'] === '1' ? 'inside' : 'outside', 'changed' => $changed]);
