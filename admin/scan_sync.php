<?php
/**
 * The offline scanner's link to the server (JSON).
 *   GET  ?state=1   → is this device still signed in, a fresh form token, the operator's name, the server time.
 *   GET  ?roster=1  → card list for showing names while offline: a SHA-256 of each card number (never the number
 *                     itself), the person's name, program and last direction; reported-missing cards are marked.
 *   POST            → _csrf + scans (JSON list of taps saved on the device). Each tap is recorded with the same
 *                     rules as a live scan, at the time it was really made, and saved once even if sent again.
 * Answers per tap: synced (saved), rejected (can't ever be saved: bad data, too old) or error (try again later).
 */
require_once __DIR__ . '/../includes/init.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

if (!current_admin()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'signedOut' => true, 'message' => 'Signed out. Sign in again to sync.']);
    exit;
}
require_admin();
require_permission('scanner.use', true);

/** The fingerprint the device uses to look a card up without storing its number. Must match offline-scanner.js. */
function scan_sync_card_hash(string $rfid): string
{
    return hash('sha256', 'campus-presense-card:' . strtoupper(trim($rfid)));
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['state'])) {
    $admin = current_admin();
    echo json_encode(['ok' => true, 'csrf' => csrf_token(), 'operator' => (string) $admin['username'], 'serverTime' => date(DATE_ATOM)]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['roster'])) {
    $people = [];
    $rows = $conn->query("SELECT u.rfid_number, u.first_name, u.last_name, u.department_course,
            (SELECT s.direction FROM rfid_scans s WHERE s.user_id = u.id AND s.result = 'recognized' AND s.direction IN ('entry', 'exit') ORDER BY s.scanned_at DESC, s.id DESC LIMIT 1) AS last_direction
        FROM users u WHERE u.deleted_at IS NULL AND u.is_banned = 0 AND u.rfid_number IS NOT NULL AND u.rfid_number <> ''");
    foreach ($rows as $row) {
        $people[scan_sync_card_hash($row['rfid_number'])] = ['n' => trim($row['first_name'] . ' ' . $row['last_name']), 'd' => (string) $row['department_course'], 's' => 'ok', 'l' => (string) ($row['last_direction'] ?? '')];
    }
    $temporaryPeople = $conn->query("SELECT t.*,
        (SELECT s.direction FROM rfid_scans s WHERE s.rfid_number = t.rfid_number AND s.result = 'recognized' ORDER BY s.scanned_at DESC, s.id DESC LIMIT 1) AS last_direction
        FROM temporary_rfid_profiles t WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)");
    foreach ($temporaryPeople as $row) {
        $people[scan_sync_card_hash($row['rfid_number'])] = ['n' => $row['full_name'], 'd' => 'Temporary user · ' . $row['student_id'], 's' => 'ok', 'l' => (string) ($row['last_direction'] ?? '')];
    }
    // Cards reported missing (and blocked) are flagged even when no account uses them any more.
    $missing = $conn->query("SELECT r.rfid_number, u.first_name, u.last_name, u.department_course FROM security_reports r LEFT JOIN users u ON u.id = r.user_id
        WHERE r.report_type = 'lost_id' AND r.card_disabled = 1 AND r.id = (SELECT MAX(r2.id) FROM security_reports r2 WHERE r2.rfid_number = r.rfid_number AND r2.report_type = 'lost_id')");
    foreach ($missing as $row) {
        $people[scan_sync_card_hash($row['rfid_number'])] = ['n' => trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')) ?: 'Card owner', 'd' => (string) ($row['department_course'] ?? ''), 's' => 'flagged', 'l' => ''];
    }
    $list = [];
    foreach ($people as $hash => $person) $list[] = ['h' => $hash] + $person;
    echo json_encode(['ok' => true, 'generatedAt' => date(DATE_ATOM), 'people' => $list], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Use POST to send scans.']);
    exit;
}

// Temporary users added on a device while offline (same queue as the taps). Sent before the taps, so their taps are
// recognized. The device queued their first entry as a tap, so none is logged here. Sent twice (the answer was lost):
// the same card with the same name and school ID counts as saved.
if (isset($_POST['temporaries'])) {
    $items = json_decode((string) $_POST['temporaries'], true);
    if (!is_array($items) || count($items) > 50) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Send between 1 and 50 temporary users at a time.']);
        exit;
    }
    $canAdd = admin_can('users.manage');
    $results = [];
    foreach ($items as $item) {
        $id = is_array($item) ? (string) ($item['id'] ?? '') : '';
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id)) { $results[] = ['id' => $id, 'status' => 'rejected', 'message' => 'No valid ID.']; continue; }
        if (!$canAdd) { $results[] = ['id' => $id, 'status' => 'rejected', 'message' => 'Your account cannot add temporary users.']; continue; }
        $card = trim((string) ($item['rfid'] ?? ''));
        $input = ['full_name' => (string) ($item['full_name'] ?? ''), 'student_id' => (string) ($item['student_id'] ?? ''), 'course' => (string) ($item['course'] ?? ''),
            'year_level' => (string) ($item['year_level'] ?? ''), 'sex' => (string) ($item['sex'] ?? '')];
        $existing = $card !== '' ? temporary_card_profile($conn, $card) : null;
        if ($existing && trim($existing['full_name']) === trim($input['full_name']) && trim($existing['student_id']) === trim($input['student_id'])) {
            $results[] = ['id' => $id, 'status' => 'synced', 'name' => $existing['full_name']];
            continue;
        }
        try {
            $problem = temporary_user_create($conn, $card, $input, false);
        } catch (Throwable $error) {
            error_log('Offline temporary user sync failed: ' . $error->getMessage());
            $results[] = ['id' => $id, 'status' => 'error', 'message' => 'The server could not save it right now.'];
            continue;
        }
        $results[] = $problem ? ['id' => $id, 'status' => 'rejected', 'message' => $problem] : ['id' => $id, 'status' => 'synced', 'name' => trim($input['full_name'])];
    }
    echo json_encode(['ok' => true, 'results' => $results], JSON_UNESCAPED_UNICODE);
    exit;
}

$scans = json_decode((string) ($_POST['scans'] ?? ''), true);
if (!is_array($scans) || count($scans) > 100) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Send between 1 and 100 scans at a time.']);
    exit;
}
$adminId = (int) current_admin()['id'];
$device = mb_substr(trim((string) ($_POST['device'] ?? '')), 0, 60);
$results = [];
$synced = 0;
foreach ($scans as $scan) {
    $id = is_array($scan) ? (string) ($scan['id'] ?? '') : '';
    $reject = static fn(string $message) => ['id' => $id, 'status' => 'rejected', 'message' => $message];
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id)) { $results[] = $reject('This scan has no valid ID.'); continue; }
    $rfid = trim((string) ($scan['rfid'] ?? ''));
    $mode = (string) ($scan['mode'] ?? 'auto');
    $reader = trim((string) ($scan['reader'] ?? '')) ?: 'Main Gate';
    $at = scan_sync_time((string) ($scan['at'] ?? ''));
    if ($rfid === '' || strlen($rfid) > 64) { $results[] = $reject('The card number is empty or too long.'); continue; }
    if (!in_array($mode, ['auto', 'entry', 'exit'], true)) { $results[] = $reject('Unknown scan direction.'); continue; }
    if (strlen($reader) > 120) { $results[] = $reject('The reader name is too long.'); continue; }
    if ($at === null) { $results[] = $reject('The scan time is not valid (in the future, or older than ' . SCAN_SYNC_MAX_AGE_DAYS . ' days). Check the device clock.'); continue; }
    try {
        $saveMs = isset($scan['saveMs']) && is_numeric($scan['saveMs']) && $scan['saveMs'] >= 0 && $scan['saveMs'] <= 60000 ? round((float) $scan['saveMs'], 2) : null;
        $saved = scan_record($conn, $adminId, $rfid, $mode === 'auto' ? 'auto' : 'manual', $mode === 'exit' ? 'exit' : 'entry', $reader,
            ['scanned_at' => $at, 'client_uuid' => $id, 'from_device' => true, 'device_save_ms' => $saveMs, 'started' => hrtime(true)]);
    } catch (Throwable $error) {
        error_log('Offline scan sync failed: ' . $error->getMessage());
        $results[] = ['id' => $id, 'status' => 'error', 'message' => 'The server could not save it right now.'];
        continue;
    }
    $person = $saved['user'] ?? $saved['missing'];
    if (!$saved['duplicate']) $synced++;
    $results[] = ['id' => $id, 'status' => 'synced', 'serverId' => $saved['id'], 'result' => $saved['result'], 'direction' => $saved['direction'],
        'name' => $person ? trim(($person['first_name'] ?? '') . ' ' . ($person['last_name'] ?? '')) : ''];
}
if ($synced > 0) admin_audit_log($conn, 'scan_offline_synced', 'admin', $adminId, ['scans' => $synced, 'device' => $device]);
echo json_encode(['ok' => true, 'results' => $results], JSON_UNESCAPED_UNICODE);
