<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zztmp' . bin2hex(random_bytes(5));
$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS {$message}\n";
};
// Earlier taps move a minute back, so the next tap is outside the repeat cooldown.
$later = static fn() => $conn->query("UPDATE rfid_scans SET scanned_at = scanned_at - INTERVAL 1 MINUTE WHERE rfid_number LIKE '{$prefix}%'");
try {
    $hash = password_hash('Temporary-test-42!', PASSWORD_DEFAULT);
    $stmt = $conn->prepare("INSERT INTO admins (username, password_hash, role) VALUES (?, ?, 'admin')");
    $stmt->bind_param('ss', $prefix, $hash); $stmt->execute();
    $adminId = (int) $conn->insert_id;
    $_SESSION['admin'] = ['id' => $adminId, 'username' => $prefix, 'role' => 'admin'];
    $unknown = scan_record($conn, $adminId, $prefix, 'auto', 'entry', 'Main Gate');
    $check($unknown['result'] === 'unrecognized', 'first unknown tap stays unrecognized');
    $check(temporary_card_save($conn, $unknown['id'], '', '2026-001') !== null, 'empty name is rejected');
    $check(temporary_card_save($conn, $unknown['id'], 'Temporary Test Person', '2026-001') === null, 'temporary profile saved');
    $profile = temporary_card_profile($conn, $prefix);
    $check($profile['profile_picture'] === null, 'photo is optional when creating a temporary profile');
    $photoPath = 'uploads/profile/' . str_repeat('a', 32) . '.png';
    $photoStmt = $conn->prepare('UPDATE temporary_rfid_profiles SET profile_picture = ? WHERE id = ?');
    $photoStmt->bind_param('si', $photoPath, $profile['id']); $photoStmt->execute();
    $check(temporary_card_save($conn, $unknown['id'], 'Temporary Test Person', '2026-001') === null
        && temporary_card_profile($conn, $prefix)['profile_picture'] === $photoPath, 'editing without uploading preserves the current photo');
    $_FILES['temporary_photo'] = ['error' => UPLOAD_ERR_OK, 'size' => 6 * 1024 * 1024, 'tmp_name' => __FILE__];
    $check(temporary_card_save($conn, $unknown['id'], 'Should not save', '2026-001') !== null
        && temporary_card_profile($conn, $prefix)['full_name'] === 'Temporary Test Person', 'oversized upload is rejected without changing details');
    $_FILES['temporary_photo'] = ['error' => UPLOAD_ERR_OK, 'size' => 100, 'tmp_name' => __FILE__];
    $check(temporary_card_save($conn, $unknown['id'], 'Should not save', '2026-001') !== null, 'non-image upload is rejected');
    unset($_FILES['temporary_photo']);
    $old = $conn->query('SELECT result, direction, temporary_profile_id FROM rfid_scans WHERE id = ' . $unknown['id'])->fetch_assoc();
    $check($old['result'] === 'recognized' && $old['direction'] === 'entry' && (int) $old['temporary_profile_id'] === (int) $profile['id'], 'the tap refused just before they were added becomes their first entry');
    $uuid = '12345678-1234-1234-1234-' . bin2hex(random_bytes(6));
    $later();
    $entry = scan_record($conn, $adminId, $prefix, 'auto', 'entry', 'Main Gate', ['client_uuid' => $uuid]);
    $check($entry['result'] === 'recognized' && $entry['direction'] === 'exit' && $entry['user']['first_name'] === 'Temporary Test Person', 'next tap recognizes temporary name and exits (the first entry was logged when they were added)');
    $check($entry['user']['profile_picture'] === $photoPath, 'scanner result includes temporary photo');
    $duplicate = scan_record($conn, $adminId, $prefix, 'auto', 'entry', 'Main Gate', ['client_uuid' => $uuid]);
    $check($duplicate['duplicate'] && $duplicate['user']['first_name'] === 'Temporary Test Person', 'offline retry keeps temporary identity without adding a tap');
    $count = static fn() => (int) $conn->query("SELECT COUNT(*) FROM rfid_scans WHERE rfid_number = '{$prefix}'")->fetch_row()[0];
    $before = $count();
    $repeat = scan_record($conn, $adminId, $prefix, 'auto', 'entry', 'Main Gate');
    $check($repeat['repeat'] !== null && $repeat['direction'] === 'exit' && $repeat['id'] === $entry['id'] && $count() === $before, 'a second tap within the cooldown saves nothing and keeps the exit');
    $later();
    $exit = scan_record($conn, $adminId, $prefix, 'auto', 'entry', 'Main Gate');
    $check($exit['direction'] === 'entry', 'automatic next tap enters again');
    $later();
    $manual = scan_record($conn, $adminId, $prefix, 'manual', 'entry', 'Main Gate');
    $check($manual['direction'] === 'entry', 'manual direction is respected');
    $check(temporary_card_save($conn, $unknown['id'], 'Updated Temporary Name', '2026-002') === null, 'temporary identity can be edited');
    $check(temporary_card_save($conn, $unknown['id'], 'Updated Temporary Name', '2026-002', true) === null
        && temporary_card_profile($conn, $prefix)['profile_picture'] === null, 'current temporary photo can be removed');
    $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, rfid_number) VALUES (?, ?, 'Registered', 'Person', ?, '0', 'Test', ?)");
    $email = $prefix . '@example.test';
    $stmt->bind_param('ssss', $prefix, $hash, $email, $prefix); $stmt->execute();
    $userId = (int) $conn->insert_id;
    $later();
    $registered = scan_record($conn, $adminId, $prefix, 'auto', 'entry', 'Main Gate');
    $check((int) $registered['user']['id'] === $userId && $registered['user']['first_name'] === 'Registered' && $registered['direction'] === 'exit', 'registered account takes over card and continues entry/exit');
    $check(temporary_card_save($conn, $unknown['id'], 'Should not overwrite', '2026-003') !== null, 'registered card rejects temporary edits');
    $conn->query('UPDATE users SET is_banned = 1 WHERE id = ' . $userId);
    $later();
    $banned = scan_record($conn, $adminId, $prefix, 'auto', 'entry', 'Main Gate');
    $check($banned['result'] === 'unrecognized', 'banned user cannot fall back to temporary identity');
    $blockedCard = $prefix . 'blocked';
    $unknownBlocked = scan_record($conn, $adminId, $blockedCard, 'auto', 'entry', 'Main Gate');
    temporary_card_save($conn, $unknownBlocked['id'], 'Blocked Temporary', '2026-004');
    $stmt = $conn->prepare("INSERT INTO security_reports (report_type, rfid_number, details, card_disabled) VALUES ('lost_id', ?, 'Test', 1)");
    $stmt->bind_param('s', $blockedCard); $stmt->execute();
    $later();
    $blocked = scan_record($conn, $adminId, $blockedCard, 'auto', 'entry', 'Main Gate');
    $check($blocked['result'] === 'flagged', 'blocked card remains flagged despite temporary profile');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/scan_history.php';
    $_GET = ['q' => $prefix];
    $_POST = [];
    ob_start();
    require __DIR__ . '/../admin/scan_history.php';
    $html = ob_get_clean();
    $check(str_contains($html, 'Updated Temporary Name') && str_contains($html, 'data-temporary-scan=') && str_contains($html, 'data-assign-scan='), 'history renders temporary identities with edit and assignment actions');
    $_GET = ['status' => 'temporary', 'q' => $prefix];
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/users.php';
    ob_start();
    require __DIR__ . '/../includes/temporary_user_directory.php';
    $html = ob_get_clean();
    $check(str_contains($html, 'Blocked Temporary') && !str_contains($html, '<strong>Updated Temporary Name</strong>'), 'temporary directory shows unregistered cards and excludes assigned cards');
    $conn->rollback();
} catch (Throwable $error) {
    $conn->rollback();
    fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");
    exit(1);
}
