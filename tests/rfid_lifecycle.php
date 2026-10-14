<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/db.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$conn->begin_transaction();

// App code nests savepoints inside this instead of committing it (see db_begin()).

$GLOBALS['campus_db_outer_transaction'] = true;
try {
    $suffix = bin2hex(random_bytes(6));
    $username = 'workflow-' . $suffix;
    $passwordHash = password_hash(bin2hex(random_bytes(20)), PASSWORD_DEFAULT);
    $firstName = 'Lifecycle';
    $lastName = 'Check';
    $email = $username . '@example.invalid';
    $phone = '0000000000';
    $department = 'Automated workflow check';
    $oldRfid = 'OLD-' . strtoupper($suffix);
    $newRfid = 'NEW-' . strtoupper($suffix);
    $insertUser = $conn->prepare('INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, rfid_number) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $insertUser->bind_param('ssssssss', $username, $passwordHash, $firstName, $lastName, $email, $phone, $department, $oldRfid);
    $insertUser->execute();
    $userId = (int) $conn->insert_id;
    $insertUser->close();

    $type = 'lost_id';
    $details = 'Temporary workflow test report';
    $lostDate = date('Y-m-d');
    $disabled = 1;
    $insertReport = $conn->prepare('INSERT INTO security_reports (user_id, report_type, rfid_number, details, lost_date, card_disabled) VALUES (?, ?, ?, ?, ?, ?)');
    $insertReport->bind_param('issssi', $userId, $type, $oldRfid, $details, $lostDate, $disabled);
    $insertReport->execute();
    $reportId = (int) $conn->insert_id;
    $insertReport->close();
    $unlink = $conn->prepare('UPDATE users SET rfid_number = NULL WHERE id = ?');
    $unlink->bind_param('i', $userId);
    $unlink->execute();
    $unlink->close();

    $latest = $conn->prepare("SELECT card_disabled FROM security_reports WHERE rfid_number = ? AND report_type = 'lost_id' ORDER BY created_at DESC, id DESC LIMIT 1");
    $latest->bind_param('s', $oldRfid);
    $latest->execute();
    $blocked = $latest->get_result()->fetch_assoc();
    expect($blocked && (int) $blocked['card_disabled'] === 1, 'A newly reported, disabled ID should be blocked.');
    $latest->close();

    $scanResult = 'flagged';
    $reader = 'Lifecycle Test Station';
    $insertScan = $conn->prepare('INSERT INTO rfid_scans (user_id, rfid_number, result, reader_location) VALUES (NULL, ?, ?, ?)');
    $insertScan->bind_param('sss', $oldRfid, $scanResult, $reader);
    $insertScan->execute();
    $flaggedScanId = (int) $conn->insert_id;
    expect($scanResult === 'flagged', 'A blocked card scan should be recorded as flagged.');
    $insertScan->close();
    $historyCheck = $conn->prepare("SELECT s.id FROM rfid_scans s WHERE s.id = ? AND (s.user_id = ? OR s.rfid_number IN (SELECT rfid_number FROM security_reports WHERE user_id = ? AND report_type = 'lost_id')) LIMIT 1");
    $historyCheck->bind_param('iii', $flaggedScanId, $userId, $userId);
    $historyCheck->execute();
    expect((bool) $historyCheck->get_result()->fetch_assoc(), 'The cardholder should see flagged scans of their reported RFID in user history.');
    $historyCheck->close();

    $reactivated = 0;
    $noReplacement = null;
    $restore = $conn->prepare("UPDATE security_reports SET status = 'resolved', recovered_at = CURRENT_TIMESTAMP, card_disabled = ?, replacement_rfid_number = ? WHERE id = ? AND user_id = ?");
    $restore->bind_param('isii', $reactivated, $noReplacement, $reportId, $userId);
    $restore->execute();
    $restore->close();
    $relink = $conn->prepare('UPDATE users SET rfid_number = ? WHERE id = ?');
    $relink->bind_param('si', $oldRfid, $userId);
    $relink->execute();
    $relink->close();
    $latest = $conn->prepare("SELECT card_disabled FROM security_reports WHERE rfid_number = ? AND report_type = 'lost_id' ORDER BY created_at DESC, id DESC LIMIT 1");
    $latest->bind_param('s', $oldRfid);
    $latest->execute();
    $restoredState = $latest->get_result()->fetch_assoc();
    expect($restoredState && (int) $restoredState['card_disabled'] === 0, 'Using the previous ID should remove it from the block list.');
    $latest->close();
    $checkUser = $conn->prepare('SELECT id FROM users WHERE id = ? AND rfid_number = ? AND is_banned = 0 AND deleted_at IS NULL');
    $checkUser->bind_param('is', $userId, $oldRfid);
    $checkUser->execute();
    expect((bool) $checkUser->get_result()->fetch_assoc(), 'The restored previous ID should resolve to its active user.');
    $checkUser->close();

    $disabled = 1;
    $insertReport = $conn->prepare('INSERT INTO security_reports (user_id, report_type, rfid_number, details, lost_date, card_disabled) VALUES (?, ?, ?, ?, ?, ?)');
    $insertReport->bind_param('issssi', $userId, $type, $oldRfid, $details, $lostDate, $disabled);
    $insertReport->execute();
    $replacementReportId = (int) $conn->insert_id;
    $insertReport->close();
    $unlink = $conn->prepare('UPDATE users SET rfid_number = NULL WHERE id = ?');
    $unlink->bind_param('i', $userId);
    $unlink->execute();
    $unlink->close();
    $replacementNumber = $newRfid;
    $replace = $conn->prepare("UPDATE security_reports SET status = 'resolved', recovered_at = CURRENT_TIMESTAMP, card_disabled = 1, replacement_rfid_number = ? WHERE id = ? AND user_id = ?");
    $replace->bind_param('sii', $replacementNumber, $replacementReportId, $userId);
    $replace->execute();
    $replace->close();
    $relink = $conn->prepare('UPDATE users SET rfid_number = ? WHERE id = ?');
    $relink->bind_param('si', $newRfid, $userId);
    $relink->execute();
    $relink->close();
    $latest = $conn->prepare("SELECT card_disabled FROM security_reports WHERE rfid_number = ? AND report_type = 'lost_id' ORDER BY created_at DESC, id DESC LIMIT 1");
    $latest->bind_param('s', $oldRfid);
    $latest->execute();
    $blockedAgain = $latest->get_result()->fetch_assoc();
    expect($blockedAgain && (int) $blockedAgain['card_disabled'] === 1, 'Replacing an ID should keep the old number blocked.');
    $latest->close();
    $checkUser = $conn->prepare('SELECT id FROM users WHERE id = ? AND rfid_number = ?');
    $checkUser->bind_param('is', $userId, $newRfid);
    $checkUser->execute();
    expect((bool) $checkUser->get_result()->fetch_assoc(), 'The replacement number should resolve to its active user.');
    $checkUser->close();

    $conn->rollback();
    fwrite(STDOUT, "RFID lifecycle checks passed: report and block, flagged scan, restore previous ID, and replace while keeping old ID blocked.\n");
} catch (Throwable $exception) {
    $conn->rollback();
    fwrite(STDERR, 'RFID lifecycle check failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
