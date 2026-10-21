<?php
/**
 * "Am I on campus?" from the phone app each time it is opened (assets/js/presence-here.js). The phone checks its
 * location against the campus fence itself and sends only inside=1 or inside=0; no location is ever received.
 * It counts like a gate scan (see alert_on_campus_sql): scanned in but opened the app at home = outside.
 * Inside, it may also send building=<id> (the mapped Occupancy building it is in) and cell=<i>:<j> (its ~25 m square of
 * the campus grid, presence_grid), both worked out on the phone: only the latest is kept, for Occupancy's heat maps.
 * When the phone couldn't tell, it sends why instead (skip=near|denied|unavailable|timeout, with the accuracy in
 * metres for "near"), so Admins can see in Map Studio's In / out view why a phone isn't counting.
 * POST with the form token, signed in. JSON.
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
$inside = $_POST['inside'] ?? '';
$skip = (string) ($_POST['skip'] ?? '');
$skipNotes = ['near' => 'too close to the fence to tell', 'denied' => 'location not allowed', 'unavailable' => 'no location fix', 'timeout' => 'location took too long'];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || (!in_array($inside, ['0', '1'], true) && !isset($skipNotes[$skip]))) {
    http_response_code(422);
    echo json_encode(['ok' => false]);
    exit;
}
$userId = (int) $user['id'];
$accuracy = max(0, min(99999, (int) ($_POST['accuracy'] ?? 0)));
$note = isset($skipNotes[$skip]) ? $skipNotes[$skip] : ($inside === '1' ? 'inside' : 'outside');
if ($accuracy) $note .= ' (±' . $accuracy . ' m)';
$stmt = $conn->prepare('UPDATE users SET presence_check_at = NOW(), presence_check_note = ? WHERE id = ?');
$stmt->bind_param('si', $note, $userId);
$stmt->execute();
$stmt->close();
if ($skip !== '') {
    echo json_encode(['ok' => true, 'result' => 'skipped']);
    exit;
}
// At most one reading every 20 seconds per sign-in.
if (time() - (int) ($_SESSION['presence_here_at'] ?? 0) < 20) {
    echo json_encode(['ok' => true, 'result' => 'ignored']);
    exit;
}
$_SESSION['presence_here_at'] = time();
$changed = presence_geo_record($conn, $userId, $inside === '1');
// Where on campus (inside only): the mapped building the phone is in and its ~25 m square, both worked out on the
// phone. Only valid ones are kept; outside clears them.
$buildingId = null;
$cell = null;
if ($inside === '1') {
    $askedBuilding = (int) ($_POST['building'] ?? 0);
    if ($askedBuilding > 0) {
        $stmt = $conn->prepare('SELECT id FROM campus_buildings WHERE id = ?');
        $stmt->bind_param('i', $askedBuilding);
        $stmt->execute();
        $buildingId = $stmt->get_result()->fetch_row() ? $askedBuilding : null;
        $stmt->close();
    }
    $askedCell = (string) ($_POST['cell'] ?? '');
    if (preg_match('/^(-?\d{1,3}):(-?\d{1,3})$/', $askedCell, $m) && abs((int) $m[1]) <= 400 && abs((int) $m[2]) <= 400) $cell = (int) $m[1] . ':' . (int) $m[2];
}
presence_area_record($conn, $userId, $buildingId, $cell);
// changed: the side differs from the last reading, so a page showing "on campus" should refresh.
echo json_encode(['ok' => true, 'result' => $inside === '1' ? 'inside' : 'outside', 'changed' => $changed]);
