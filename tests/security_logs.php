<?php
// Exercises admin/security.php against synthetic records inside a transaction that is always rolled back.
// Usage: php tests/security_logs.php            (runs every scenario in its own process)
//        php tests/security_logs.php <scenario> (internal: one page request per process)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['list_reports', 'filter_open', 'filter_type', 'tab_flagged', 'tab_unrecognized', 'detail_lost', 'detail_unauthorized', 'close_with_note', 'reopen', 'save_note', 'bulk_close', 'update_details', 'delete_report'];
$scenario = $argv[1] ?? null;

if ($scenario === null) {
    $failed = 0;
    foreach ($scenarios as $name) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($name) . ' 2>&1', $output, $code);
        $line = trim(implode(' ', $output));
        $passed = $code === 0 && str_starts_with($line, 'PASS');
        if (!$passed) $failed++;
        fwrite(STDOUT, ($passed ? '  ok   ' : '  FAIL ') . $name . ($passed ? '' : ' — ' . substr($line, 0, 400)) . "\n");
    }
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} security log check(s) failed.\n" : "All security log checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';

$testPrefix = 'zz-sectest-' . bin2hex(random_bytes(3));
$testCard = strtoupper($testPrefix) . '-LOST';
$testUnknownCard = strtoupper($testPrefix) . '-UNKNOWN';
$conn->begin_transaction();
// App code nests savepoints inside this instead of committing it (see db_begin()).
$GLOBALS['campus_db_outer_transaction'] = true;

$testHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
$insertAdmin = $conn->prepare('INSERT INTO admins (username, password_hash, must_change_password) VALUES (?, ?, 0)');
$testAdminName = $testPrefix . '-admin';
$insertAdmin->bind_param('ss', $testAdminName, $testHash);
$insertAdmin->execute();
$testAdminId = (int) $conn->insert_id;
$_SESSION['admin'] = ['id' => $testAdminId, 'username' => $testAdminName, 'must_change_password' => 0];
$insertAdmin->close();

$insertUser = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES (?, ?, 'Sec', 'Tester', ?, '0000000000', 'Test Department')");
$testUsername = $testPrefix . '-user';
$testEmail = $testUsername . '@example.test';
$insertUser->bind_param('sss', $testUsername, $testHash, $testEmail);
$insertUser->execute();
$testUserId = (int) $conn->insert_id;
$insertUser->close();

$scanInsert = $conn->prepare("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (?, ?, ?, ?, 'Test Gate', NOW() - INTERVAL 5 MINUTE)");
$scanRows = [[$testUserId, $testCard, 'recognized', 'entry'], [null, $testCard, 'flagged', 'entry'], [null, $testUnknownCard, 'unrecognized', 'entry']];
$testScanIds = [];
foreach ($scanRows as [$uid, $card, $result, $direction]) {
    $scanInsert->bind_param('isss', $uid, $card, $result, $direction);
    $scanInsert->execute();
    $testScanIds[] = (int) $conn->insert_id;
}
$scanInsert->close();

$lostInsert = $conn->prepare("INSERT INTO security_reports (user_id, report_type, rfid_number, details, lost_date, card_disabled) VALUES (?, 'lost_id', ?, ?, CURDATE(), 1)");
$lostDetails = $testPrefix . ' lost my card near the library';
$lostInsert->bind_param('iss', $testUserId, $testCard, $lostDetails);
$lostInsert->execute();
$testLostId = (int) $conn->insert_id;
$lostInsert->close();
$unauthInsert = $conn->prepare("INSERT INTO security_reports (user_id, scan_id, report_type, rfid_number, details, status) VALUES (?, ?, 'unauthorized_scan', ?, ?, 'resolved')");
$unauthDetails = $testPrefix . ' I was not at campus at this time';
$unauthInsert->bind_param('iiss', $testUserId, $testScanIds[0], $testCard, $unauthDetails);
$unauthInsert->execute();
$testUnauthId = (int) $conn->insert_id;
$unauthInsert->close();

function test_report(mysqli $conn, int $id): ?array
{
    $stmt = $conn->prepare('SELECT status, admin_note, resolved_at, resolved_by_admin_id, details FROM security_reports WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn): void {
    while (ob_get_level() > 0) $testHtml .= (string) ob_get_clean();
    try {
        [$passed, $message] = $testCheck();
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage()];
    }
    $lastError = error_get_last();
    if ($lastError && in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        [$passed, $message] = [false, 'Fatal: ' . $lastError['message'] . ' line ' . $lastError['line']];
    }
    $conn->rollback();
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

$shows = static fn(string $needle): bool => str_contains($GLOBALS['testHtml'], $needle);
$_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/security.php';
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['q' => $testPrefix];
$_POST = [];
$testPost = static function (array $fields) use ($testPrefix): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_GET = [];
    $_POST = $fields + ['return_query' => 'q=' . $testPrefix];
};

switch ($scenario) {
    case 'list_reports':
        $testCheck = static fn() => [$shows('#' . $testLostId) && $shows('#' . $testUnauthId) && $shows('lost my card near the library') && !$shows('id="report-detail-dialog"'), 'reports list shows both synthetic reports'];
        break;
    case 'filter_open':
        $_GET['status'] = 'open';
        $testCheck = static fn() => [$shows('#' . $testLostId . '</span>') && !$shows('#' . $testUnauthId . '</span>'), 'Open filter hides resolved reports'];
        break;
    case 'filter_type':
        $_GET['type'] = 'unauthorized_scan';
        $testCheck = static fn() => [$shows('#' . $testUnauthId . '</span>') && !$shows('#' . $testLostId . '</span>'), 'type filter keeps unauthorized scan reports'];
        break;
    case 'tab_flagged':
        $_GET = ['tab' => 'flagged', 'q' => $testCard];
        $testCheck = static fn() => [$shows($testCard) && $shows('report=' . $testLostId) && $shows('View report') && $shows('Sec Tester'), 'flagged tab links the scan to its missing ID report and owner'];
        break;
    case 'tab_unrecognized':
        $_GET = ['tab' => 'unrecognized', 'q' => $testUnknownCard];
        $testCheck = static fn() => [$shows($testUnknownCard) && !$shows('View report'), 'unrecognized tab lists the unknown card'];
        break;
    case 'detail_lost':
        $_GET['report'] = (string) $testLostId;
        $testCheck = static fn() => [$shows('id="report-detail-dialog"') && $shows('lost my card near the library') && $shows('No scans of this card since it was reported') && $shows('>Disabled</span>') && $shows('users.php?id=' . $GLOBALS['testUserId'] . '">View profile') && $shows('Close report'), 'missing ID detail shows message, card state, reporter link and close action'];
        break;
    case 'detail_unauthorized':
        $_GET['report'] = (string) $testUnauthId;
        $testCheck = static fn() => [$shows('Disputed scan') && $shows('Test Gate · Entry') && $shows('Reopen report') && $shows('Resolved'), 'unauthorized scan detail shows the disputed scan'];
        break;
    case 'close_with_note':
        $testPost(['action' => 'set_report_status', 'report_id' => (string) $testLostId, 'status' => 'resolved', 'admin_note' => 'Card returned at the guard house']);
        $testCheck = static function () use ($conn, $testLostId, $testAdminId): array {
            $r = test_report($conn, $testLostId);
            $audit = (int) $conn->query("SELECT COUNT(*) AS c FROM admin_audit_logs WHERE entity_type = 'security_report' AND entity_id = {$testLostId} AND action = 'security_report_status_changed'")->fetch_assoc()['c'];
            $passed = $r['status'] === 'resolved' && $r['admin_note'] === 'Card returned at the guard house' && $r['resolved_at'] !== null && (int) $r['resolved_by_admin_id'] === $testAdminId && $audit === 1;
            return [$passed, 'closing saves status, note, who resolved it and an audit entry' . ($passed ? '' : ' ' . json_encode(['status' => $r['status'], 'note' => $r['admin_note'], 'resolved_at_set' => $r['resolved_at'] !== null, 'resolved_by_ok' => (int) $r['resolved_by_admin_id'] === $testAdminId, 'audit_rows' => $audit]))];
        };
        break;
    case 'reopen':
        $testPost(['action' => 'set_report_status', 'report_id' => (string) $testUnauthId, 'status' => 'open', 'admin_note' => '']);
        $testCheck = static function () use ($conn, $testUnauthId): array {
            $r = test_report($conn, $testUnauthId);
            return [$r['status'] === 'open' && $r['resolved_at'] === null && $r['resolved_by_admin_id'] === null, 'reopening clears the resolution'];
        };
        break;
    case 'save_note':
        $testPost(['action' => 'save_report_note', 'report_id' => (string) $testLostId, 'status' => 'resolved', 'admin_note' => 'Called the owner']);
        $testCheck = static function () use ($conn, $testLostId): array {
            $r = test_report($conn, $testLostId);
            return [$r['status'] === 'open' && $r['admin_note'] === 'Called the owner' && str_contains($_SESSION['flash']['ok'] ?? '', 'note saved'), 'saving a note keeps the status unchanged'];
        };
        break;
    case 'bulk_close':
        $testPost(['action' => 'bulk_reports', 'bulk_op' => 'close', 'selected_ids' => [(string) $testLostId, (string) $testUnauthId]]);
        $testCheck = static function () use ($conn, $testLostId, $testUnauthId, $testAdminId): array {
            $lost = test_report($conn, $testLostId);
            $unauth = test_report($conn, $testUnauthId);
            return [$lost['status'] === 'resolved' && (int) $lost['resolved_by_admin_id'] === $testAdminId && $unauth['status'] === 'resolved' && str_contains($_SESSION['flash']['ok'] ?? '', '1 report closed'), 'bulk close only changes reports that were open'];
        };
        break;
    case 'update_details':
        $testPost(['action' => 'update_report', 'report_id' => (string) $testLostId, 'details' => 'Corrected details', 'rfid_number' => $testCard, 'lost_date' => date('Y-m-d')]);
        $testCheck = static function () use ($conn, $testLostId): array {
            return [test_report($conn, $testLostId)['details'] === 'Corrected details', 'editing report details saves them'];
        };
        break;
    case 'delete_report':
        $testPost(['action' => 'delete_report', 'report_id' => (string) $testUnauthId]);
        $testCheck = static function () use ($conn, $testUnauthId): array {
            return [test_report($conn, $testUnauthId) === null, 'deleting removes the report'];
        };
        break;
}

ob_start();
require __DIR__ . '/../admin/security.php';
