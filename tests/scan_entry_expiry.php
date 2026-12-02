<?php
// Forgot to tap out: an entry with no exit expires after SCAN_ENTRY_EXPIRES_HOURS, so the next tap in auto mode is an
// entry again (not an exit), and Scan History marks the old entry "No exit recorded". Synthetic data, rolled back.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzexp' . bin2hex(random_bytes(5));
$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS {$message}\n";
};
$at = static fn(int $hoursAgo): string => date('Y-m-d H:i:s', time() - $hoursAgo * 3600);
try {
    $check(SCAN_ENTRY_EXPIRES_HOURS === OCCUPANCY_WINDOW_HOURS && SCAN_ENTRY_EXPIRES_HOURS === ALERT_PRESENCE_HOURS,
        'an entry expires at the same time it stops counting in Occupancy and alerts');
    $check(scan_direction_after(null, $at(0)) === 'entry' && scan_direction_after(['direction' => 'exit', 'scanned_at' => $at(1)], $at(0)) === 'entry'
        && scan_direction_after(['direction' => 'entry', 'scanned_at' => $at(2)], $at(0)) === 'exit'
        && scan_direction_after(['direction' => 'entry', 'scanned_at' => $at(SCAN_ENTRY_EXPIRES_HOURS + 1)], $at(0)) === 'entry',
        'after an entry comes an exit, unless the entry has expired');

    $hash = password_hash('Expiry-test-42!', PASSWORD_DEFAULT);
    $stmt = $conn->prepare("INSERT INTO admins (username, password_hash, role) VALUES (?, ?, 'admin')");
    $stmt->bind_param('ss', $prefix, $hash); $stmt->execute();
    $adminId = (int) $conn->insert_id;
    $_SESSION['admin'] = ['id' => $adminId, 'username' => $prefix, 'role' => 'admin'];
    $card = strtoupper($prefix);
    $email = $prefix . '@example.test';
    $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, rfid_number) VALUES (?, ?, 'Forgot', 'Exit', ?, '0', 'Test', ?)");
    $stmt->bind_param('ssss', $prefix, $hash, $email, $card); $stmt->execute();

    // Yesterday: tapped in, never tapped out.
    $yesterday = scan_record($conn, $adminId, $card, 'auto', 'entry', 'Main Gate', ['scanned_at' => $at(SCAN_ENTRY_EXPIRES_HOURS + 8)]);
    $check($yesterday['direction'] === 'entry', 'first tap is an entry');
    $today = scan_record($conn, $adminId, $card, 'auto', 'entry', 'Main Gate');
    $check($today['direction'] === 'entry', 'the next morning, the tap after a forgotten exit is an entry, not an exit');
    $row = $conn->query("SELECT id, user_id AS scan_user_id, rfid_number, scanned_at FROM rfid_scans WHERE id = {$yesterday['id']}")->fetch_assoc();
    $check(scan_entry_expired($conn, $row), 'Scan History marks the forgotten entry "No exit recorded"');
    $todayRow = $conn->query("SELECT id, user_id AS scan_user_id, rfid_number, scanned_at FROM rfid_scans WHERE id = {$today['id']}")->fetch_assoc();
    $check(!scan_entry_expired($conn, $todayRow), "today's entry is not marked while it can still get an exit");
    $conn->query("UPDATE rfid_scans SET scanned_at = scanned_at - INTERVAL " . (SCAN_REPEAT_COOLDOWN_SECONDS + 60) . " SECOND WHERE rfid_number = '{$card}'");
    $out = scan_record($conn, $adminId, $card, 'auto', 'entry', 'Main Gate');
    $check($out['direction'] === 'exit', 'a normal day still goes entry, then exit');

    // Tapped in and out properly, a long time ago: not marked.
    $card2 = $card . 'B';
    $conn->query("UPDATE users SET rfid_number = '{$card2}' WHERE username = '{$prefix}'");
    $in = scan_record($conn, $adminId, $card2, 'auto', 'entry', 'Main Gate', ['scanned_at' => $at(48)]);
    scan_record($conn, $adminId, $card2, 'auto', 'entry', 'Main Gate', ['scanned_at' => $at(40)]);
    $inRow = $conn->query("SELECT id, user_id AS scan_user_id, rfid_number, scanned_at FROM rfid_scans WHERE id = {$in['id']}")->fetch_assoc();
    $check(!scan_entry_expired($conn, $inRow), 'an old entry that was followed by an exit is not marked');

    // Temporary users follow the same rule.
    $temp = $card . 'T';
    temporary_user_create($conn, $temp, ['full_name' => 'Temp Forgot', 'student_id' => '2026-EXP', 'course' => 'BSIT', 'year_level' => '1', 'sex' => 'male']);
    $conn->query("UPDATE rfid_scans SET scanned_at = '" . $at(SCAN_ENTRY_EXPIRES_HOURS + 2) . "' WHERE rfid_number = '{$temp}'");
    $tempTap = scan_record($conn, $adminId, $temp, 'auto', 'entry', 'Main Gate');
    $check($tempTap['result'] === 'recognized' && $tempTap['direction'] === 'entry', "a temporary user's tap after an expired entry is an entry too");
    $conn->rollback();
} catch (Throwable $error) {
    $conn->rollback();
    fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");
    exit(1);
}
