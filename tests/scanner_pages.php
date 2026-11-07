<?php
// Checks the RFID Scanner and Scan History pages against synthetic records in a rolled-back transaction.
// Usage: php tests/scanner_pages.php            (runs every scenario in its own process)
//        php tests/scanner_pages.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['flag_and_unflag_card', 'assign_unknown_card', 'assign_temporary_card', 'assign_card_taken', 'history_latest_cards', 'history_lists_scans','history_type_filter', 'history_legacy_direction', 'history_reader_filter', 'history_date_filter', 'history_pagination', 'scanner_renders', 'scanner_records_entry', 'scanner_unknown_card'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} scanner page check(s) failed.\n" : "All scanner page checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';

$testPrefix = 'zzscan' . bin2hex(random_bytes(3));
$conn->begin_transaction();
// App code nests savepoints inside this instead of committing it (see db_begin()).
$GLOBALS['campus_db_outer_transaction'] = true;
$testHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
$insertAdmin = $conn->prepare('INSERT INTO admins (username, password_hash, must_change_password) VALUES (?, ?, 0)');
$testAdminName = $testPrefix . '-admin';
$insertAdmin->bind_param('ss', $testAdminName, $testHash);
$insertAdmin->execute();
$_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => $testAdminName, 'must_change_password' => 0];

$card = strtoupper($testPrefix) . 'A';
$lostCard = strtoupper($testPrefix) . 'LOST';
$unknownCard = strtoupper($testPrefix) . 'UNK';
$insertUser = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, rfid_number, receive_email_notifications) VALUES (?, ?, 'Scan', ?, ?, '0000000000', 'Test Department', ?, 0)");
$users = [];
foreach (['holder' => $card, 'owner' => null] as $name => $userCard) {
    $username = $testPrefix . $name;
    $last = ucfirst($name);
    $email = $username . '@example.test';
    $insertUser->bind_param('sssss', $username, $testHash, $last, $email, $userCard);
    $insertUser->execute();
    $users[$name] = (int) $conn->insert_id;
}
$report = $conn->prepare("INSERT INTO security_reports (user_id, report_type, rfid_number, details, card_disabled) VALUES (?, 'lost_id', ?, 'Lost', 1)");
$report->bind_param('is', $users['owner'], $lostCard);
$report->execute();
$reportId = (int) $conn->insert_id;
$scan = $conn->prepare("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (?, ?, ?, ?, ?, NOW() - INTERVAL ? MINUTE)");
foreach ([
    [$users['holder'], $card, 'recognized', 'entry', $testPrefix . ' North Gate', 10],
    [$users['holder'], $card, 'recognized', 'exit', $testPrefix . ' South Gate', 5],
    [null, $lostCard, 'flagged', 'entry', $testPrefix . ' North Gate', 3],
    [null, $unknownCard, 'unrecognized', 'entry', $testPrefix . ' North Gate', 1],
    [$users['holder'], $card, 'recognized', 'entry', $testPrefix . ' North Gate', 60 * 24 * 3],
] as [$uid, $c, $result, $direction, $reader, $minutes]) {
    $scan->bind_param('issssi', $uid, $c, $result, $direction, $reader, $minutes);
    $scan->execute();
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

/** Only the results table, so the page header and tiles don't produce false matches. */
$table = static fn(): string => (string) strstr($GLOBALS['testHtml'], '<table class="security-table scan-table">');
$page = 'admin/scan_history.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['q' => $testPrefix];
$_POST = [];

switch ($scenario) {
    case 'flag_and_unflag_card':
        // Flag blocks the unknown card (its next tap is flagged, Security gets a report). Unflag is checked by the helper.
        $unknownScan = (int) $conn->query("SELECT id FROM rfid_scans WHERE rfid_number = '{$unknownCard}' LIMIT 1")->fetch_assoc()['id'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'flag_card', 'scan_id' => $unknownScan, '_csrf' => csrf_token()];
        $testCheck = static function () use ($conn, $unknownCard, $unknownScan): array {
            require_once __DIR__ . '/../includes/scans.php';
            $scanResult = $conn->query("SELECT result FROM rfid_scans WHERE id = {$unknownScan}")->fetch_assoc()['result'];
            $report = $conn->query("SELECT card_disabled, user_id FROM security_reports WHERE rfid_number = '{$unknownCard}' AND report_type = 'lost_id'")->fetch_assoc();
            $next = scan_record($conn, (int) $_SESSION['admin']['id'], $unknownCard, 'auto', 'entry', 'Main Gate', []);
            return [$scanResult === 'flagged' && $report && (int) $report['card_disabled'] === 1 && $report['user_id'] === null && $next['result'] === 'flagged',
                'flagging an unknown card blocks it: the tap and later taps are flagged, with a report in Security Logs'];
        };
        break;
    case 'assign_temporary_card':
    case 'assign_unknown_card':
        // An admin links the unknown card to the owner (who has no card); the next tap would be recognized.
        $unknownScan = (int) $conn->query("SELECT id FROM rfid_scans WHERE rfid_number = '{$unknownCard}' LIMIT 1")->fetch_assoc()['id'];
        if ($scenario === 'assign_temporary_card') {
            temporary_card_save($conn, $unknownScan, 'Temporary Card Holder', '2026-TEMP');
            $temporaryTap = scan_record($conn, (int) $_SESSION['admin']['id'], $unknownCard, 'auto', 'entry', 'Main Gate');
            $unknownScan = $temporaryTap['id'];
        }
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'assign_card', 'scan_id' => $unknownScan, 'user_id' => $users['owner'], '_csrf' => csrf_token()];
        $testCheck = static function () use ($conn, $users, $unknownCard): array {
            $linked = $conn->query("SELECT rfid_number FROM users WHERE id = {$users['owner']}")->fetch_assoc()['rfid_number'];
            $logged = (int) $conn->query("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE action = 'rfid_card_assigned' AND entity_id = {$users['owner']}")->fetch_assoc()['n'];
            return [$linked === $unknownCard && $logged === 1 && str_contains($_SESSION['flash']['ok'] ?? '', 'Card linked'), 'an unknown card from Scan History can be assigned to a person (audit-logged)'];
        };
        break;
    case 'assign_card_taken':
        // A card already used by someone else, or a blocked (missing) card, is refused.
        $flaggedScan = (int) $conn->query("SELECT id FROM rfid_scans WHERE rfid_number = '{$unknownCard}' LIMIT 1")->fetch_assoc()['id'];
        $conn->query("UPDATE users SET rfid_number = '{$unknownCard}' WHERE id = {$users['holder']}");
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'assign_card', 'scan_id' => $flaggedScan, 'user_id' => $users['owner'], '_csrf' => csrf_token()];
        $testCheck = static function () use ($conn, $users): array {
            $owner = $conn->query("SELECT rfid_number FROM users WHERE id = {$users['owner']}")->fetch_assoc()['rfid_number'];
            return [$owner === null && str_contains($_SESSION['flash']['error'] ?? '', 'already linked'), 'a card already linked to someone else is not assigned again'];
        };
        break;
    case 'history_latest_cards':
        $freshReader = $testPrefix . ' Fresh Gate';
        $fresh = $conn->prepare("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (?, ?, 'recognized', 'entry', ?, NOW())");
        $fresh->bind_param('iss', $users['holder'], $card, $freshReader);
        $fresh->execute();
        $testCheck = static function () use ($freshReader, $users): array {
            $cards = (string) strstr((string) strstr($GLOBALS['testHtml'], '<div class="latest-gate-grid">'), '<div class="security-overview scan-overview">', true);
            $entryCard = (string) strstr($cards, 'aria-label="Latest exit"', true);
            return [str_contains($entryCard, 'users.php?id=' . $users['holder'] . '">Scan Holder') && str_contains($entryCard, 'Just now') && str_contains($entryCard, $freshReader) && str_contains($cards, 'Before that') && str_contains($cards, 'Latest exit'),
                'latest entry card features the newest person with a "Just now" time and lists earlier people'];
        };
        break;
    case 'history_lists_scans':
        $testCheck = static fn() => [
            str_contains($table(), 'Scan Holder') && str_contains($table(), $unknownCard) && str_contains($table(), 'Unknown card')
            && str_contains($table(), 'Scan Owner') && str_contains($table(), 'security.php?report=' . $reportId)
            && str_contains($table(), 'class="day-row"') && str_contains($GLOBALS['testHtml'], 'Showing 1–5 of 5'),
            'history lists every scan, names the missing card owner and links to the report',
        ];
        break;
    case 'history_type_filter':
        $_GET['type'] = 'flagged';
        $testCheck = static fn() => [str_contains($table(), $lostCard) && !str_contains($table(), $unknownCard) && !str_contains($table(), '>Entry<'), 'type filter shows only flagged scans'];
        break;
    case 'history_legacy_direction':
        $_GET['direction'] = 'exit';
        $testCheck = static fn() => [str_contains($table(), 'South Gate') && !str_contains($table(), 'North Gate'), 'old ?direction= links still filter'];
        break;
    case 'history_reader_filter':
        $_GET['reader'] = $testPrefix . ' South Gate';
        $testCheck = static fn() => [str_contains($GLOBALS['testHtml'], 'Showing 1–1 of 1'), 'reader filter narrows to one gate'];
        break;
    case 'history_date_filter':
        $_GET['from'] = date('Y-m-d', strtotime('-1 day'));
        $testCheck = static fn() => [str_contains($GLOBALS['testHtml'], 'Showing 1–4 of 4'), 'date filter excludes the scan from three days ago'];
        break;
    case 'history_pagination':
        for ($i = 0; $i < 52; $i++) {
            $minutes = 100 + $i;
            $uid = $users['holder'];
            $reader = $testPrefix . ' Bulk Gate';
            $result = 'recognized';
            $direction = 'entry';
            $scan->bind_param('issssi', $uid, $card, $result, $direction, $reader, $minutes);
            $scan->execute();
        }
        $_GET['page'] = '2';
        $testCheck = static fn() => [str_contains($GLOBALS['testHtml'], 'Showing 51–57 of 57') && str_contains($GLOBALS['testHtml'], 'Page 2 of 2'), 'pagination splits results into pages of 50'];
        break;
    case 'scanner_renders':
        $page = 'admin/scanner.php';
        $_GET = [];
        $testCheck = static fn() => [str_contains($GLOBALS['testHtml'], 'data-scanner-input') && str_contains($GLOBALS['testHtml'], 'data-mode-choice="exit"') && str_contains($GLOBALS['testHtml'], 'Waiting for a scan') && str_contains($GLOBALS['testHtml'], 'Reader location'), 'scanner page renders the scan field, mode switch and idle result'];
        break;
    case 'scanner_records_entry':
        $page = 'admin/scanner.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = [];
        $_POST = ['rfid_number' => $card, 'direction_mode' => 'manual', 'direction' => 'entry', 'reader_location' => 'Unit Test Gate'];
        $testCheck = static function () use ($conn, $card): array {
            $row = $conn->query("SELECT result, direction, reader_location FROM rfid_scans WHERE rfid_number = '" . $conn->real_escape_string($card) . "' ORDER BY id DESC LIMIT 1")->fetch_assoc();
            $preview = $_SESSION['scan_preview'] ?? [];
            return [$row['result'] === 'recognized' && $row['direction'] === 'entry' && $row['reader_location'] === 'Unit Test Gate' && ($preview['first_name'] ?? '') === 'Scan', 'a known card is recorded and shown in the result panel'];
        };
        break;
    case 'scanner_unknown_card':
        $page = 'admin/scanner.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = [];
        $_POST = ['rfid_number' => $testPrefix . 'NOPE', 'direction_mode' => 'auto', 'direction' => 'entry', 'reader_location' => 'Unit Test Gate'];
        $testCheck = static function (): array {
            return [($_SESSION['scan_preview']['result'] ?? '') === 'unrecognized', 'an unknown card is recorded as unrecognized'];
        };
        break;
}

$_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
ob_start();
require __DIR__ . '/../' . $page;
