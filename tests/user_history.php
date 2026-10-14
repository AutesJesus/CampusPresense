<?php
// Checks user/history.php (attendance history) against synthetic scans in a rolled-back transaction.
// Usage: php tests/user_history.php            (runs every scenario in its own process)
//        php tests/user_history.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['summary', 'calendar_counts', 'missing_exit', 'filter_out', 'legacy_result_filter', 'search', 'week_filter', 'sort_oldest', 'pages', 'csv_export', 'report_scan', 'cannot_report_others', 'empty_month'];
$scenario = $argv[1] ?? null;

if ($scenario === null) {
    $failed = 0;
    foreach ($scenarios as $name) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($name) . ' 2>&1', $output, $code);
        $line = trim(implode(' ', $output));
        $passed = $code === 0 && str_contains($line, 'PASS');
        if (!$passed) $failed++;
        fwrite(STDOUT, ($passed ? '  ok   ' : '  FAIL ') . $name . ($passed ? '' : ' — ' . substr($line, 0, 400)) . "\n");
    }
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} attendance history check(s) failed.\n" : "All attendance history checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
// App code nests savepoints inside this instead of committing it (see db_begin()).
$GLOBALS['campus_db_outer_transaction'] = true;
$testPrefix = 'zzhist' . bin2hex(random_bytes(3));
$testHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
$card = strtoupper($testPrefix) . 'CARD';
$insertUser = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, rfid_number) VALUES (?, ?, 'Hist', 'Tester', ?, '0000000000', 'Test Department', ?)");
$users = [];
foreach (['me' => $card, 'other' => $card . 'OTHER'] as $who => $userCard) {
    $username = "{$testPrefix}-{$who}";
    $email = "{$username}@example.test";
    $insertUser->bind_param('ssss', $username, $testHash, $email, $userCard);
    $insertUser->execute();
    $users[$who] = (int) $conn->insert_id;
}
$me = $users['me'];
$_SESSION['user'] = ['id' => $me, 'username' => "{$testPrefix}-me", 'first_name' => 'Hist', 'last_name' => 'Tester'];

// A past month so "today" never interferes: day 3 = 8:00–16:00, day 4 = 9:00–12:00, day 5 = in only.
$month = date('Y-m', strtotime('first day of -2 months'));
$scanIds = [];
$addScan = static function (int $userId, string $rfid, string $result, string $direction, string $at, string $reader = 'Test Gate') use ($conn, &$scanIds): int {
    $stmt = $conn->prepare('INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('isssss', $userId, $rfid, $result, $direction, $reader, $at);
    $stmt->execute();
    return $scanIds[] = (int) $conn->insert_id;
};
$addScan($me, $card, 'recognized', 'entry', "{$month}-03 08:00:00", 'North Gate');
$addScan($me, $card, 'recognized', 'exit', "{$month}-03 16:00:00", 'South Gate');
$addScan($me, $card, 'recognized', 'entry', "{$month}-04 09:00:00", 'North Gate');
$addScan($me, $card, 'recognized', 'exit', "{$month}-04 12:00:00", 'North Gate');
$addScan($me, $card, 'recognized', 'entry', "{$month}-05 10:00:00", 'North Gate');
$addScan($me, $card, 'flagged', 'entry', "{$month}-06 20:00:00", 'Back Gate');
$otherScan = $addScan($users['other'], $card . 'OTHER', 'recognized', 'entry', "{$month}-03 08:30:00", 'North Gate');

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

/** Only the scan log list, so the calendar and the day popup don't produce false matches. */
$table = static fn(): string => (string) strstr((string) strstr($GLOBALS['testHtml'], '<div class="history-log-days">'), '</section>', true);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/user/history.php';
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
$_GET = ['month' => $month];
$_POST = [];

switch ($scenario) {
    case 'summary':
        // 3 days with an entry; time = 8h + 3h (day 5 has no exit, so it adds nothing); arrival avg of 8:00, 9:00, 10:00 = 9:00.
        $testCheck = static function (): array {
            $html = $GLOBALS['testHtml'];
            $stats = (string) strstr((string) strstr($html, '<section class="history-stats"'), '</section>', true);
            return [str_contains($stats, '<small>Days on campus</small><strong>3</strong>') && str_contains($stats, '<strong>11h</strong>') && str_contains($stats, '9:00 AM') && str_contains($stats, 'Alerts</small><strong>1</strong>'),
                'summary shows days on campus, total time, average arrival and alerts'];
        };
        break;
    case 'calendar_counts':
        $testCheck = static function () use ($month): array {
            $cell = (string) strstr((string) strstr($GLOBALS['testHtml'], 'data-day="' . $month . '-03"'), '</button>', true);
            $flagCell = (string) strstr((string) strstr($GLOBALS['testHtml'], 'data-day="' . $month . '-06"'), '</button>', true);
            return [str_contains($cell, '</i>1<em> in</em>') && str_contains($cell, '</i>1<em> out</em>') && str_contains($cell, 'is-flag is-zero') && str_contains($cell, '>8h<') && str_contains($flagCell, '</i>1<em> flag</em>') && str_contains($GLOBALS['testHtml'], 'id="day-panel"') && str_contains($GLOBALS['testHtml'], '<dialog class="report-sheet history-day-dialog"'),
                'each calendar day shows its entry, exit and flag counts plus hours, and details open in a popup'];
        };
        break;
    case 'missing_exit':
        $testCheck = static function () use ($month): array {
            $html = $GLOBALS['testHtml'];
            preg_match('/<button type="button" class="([^"]*)" data-day="' . $month . '-05"/', $html, $match);
            preg_match('/<button type="button" class="([^"]*)" data-day="' . $month . '-06"/', $html, $flagged);
            return [str_contains($match[1] ?? '', 'is-missing') && str_contains($flagged[1] ?? '', 'has-alert'), 'a past day with no exit scan and a day with a flagged scan are marked'];
        };
        break;
    case 'filter_out':
        $_GET['type'] = 'exit';
        $testCheck = static fn() => [substr_count($table(), 'history-kind is-exit') === 2 && !str_contains($table(), 'history-kind is-entry') && str_contains($GLOBALS['testHtml'], '2 of 6 scans'), 'the Out chip shows only exits'];
        break;
    case 'legacy_result_filter':
        $_GET['result'] = 'flagged';
        $testCheck = static fn() => [str_contains($table(), 'history-kind is-flagged') && !str_contains($table(), 'history-kind is-entry'), 'old ?result= links still filter the log'];
        break;
    case 'search':
        $_GET['q'] = 'South';
        $testCheck = static fn() => [str_contains($table(), 'South Gate') && !str_contains($table(), 'North Gate'), 'search narrows the log by reader'];
        break;
    case 'week_filter':
        // The week holding day 6 (Mon–Sun) never holds day 3 unless they share a week, so compare with the month's weeks.
        $week = (int) ceil(((int) (new DateTimeImmutable("{$month}-01"))->format('N') - 1 + 6) / 7);
        $_GET['week'] = (string) $week;
        $testCheck = static function () use ($table, $month): array {
            $log = $table();
            $sameWeekAs6 = static fn(string $d): bool => (new DateTimeImmutable("{$month}-{$d}"))->format('W') === (new DateTimeImmutable("{$month}-06"))->format('W');
            $expected = array_filter(['03', '04', '05', '06'], $sameWeekAs6);
            $shown = array_filter(['03', '04', '05', '06'], static fn(string $d): bool => str_contains($log, 'data-day="' . $month . '-' . $d . '"'));
            return [array_values($expected) === array_values($shown) && str_contains($GLOBALS['testHtml'], 'Clear filters'), 'the week picker shows only that week'];
        };
        break;
    case 'sort_oldest':
        $_GET['sort'] = 'oldest';
        $testCheck = static function () use ($table, $month): array {
            $log = $table();
            return [strpos($log, 'data-day="' . $month . '-03"') < strpos($log, 'data-day="' . $month . '-06"'), 'oldest first puts the earliest day at the top'];
        };
        break;
    case 'pages':
        for ($day = 10; $day <= 20; $day++) $addScan($me, $card, 'recognized', 'entry', sprintf('%s-%02d 08:00:00', $month, $day));
        $_GET['page'] = '2';
        $testCheck = static function () use ($table): array {
            $html = $GLOBALS['testHtml'];
            return [substr_count($table(), '<details class="history-log-day') === 7 && str_contains($html, 'Days 8–14 of 15') && str_contains($html, 'Page 2 of 3') && str_contains($html, 'page=3') && str_contains($html, 'page=1'),
                'the log shows 7 days per page with page links'];
        };
        break;
    case 'csv_export':
        $_GET['export'] = 'csv';
        $testCheck = static function () use ($card): array {
            $lines = array_values(array_filter(explode("\n", trim($GLOBALS['testHtml']))));
            return [str_starts_with($lines[0] ?? '', 'Date,Time,Type,Reader,Card') && count($lines) === 7 && str_contains($GLOBALS['testHtml'], $card) && !str_contains($GLOBALS['testHtml'], 'OTHER'), 'CSV download lists only my scans for the month'];
        };
        break;
    case 'report_scan':
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = [];
        $_POST = ['scan_id' => (string) $scanIds[0], 'note' => 'I was not on campus then.', 'month' => $month];
        $testCheck = static function () use ($conn, $me, $scanIds): array {
            $row = $conn->query("SELECT report_type, details FROM security_reports WHERE user_id = {$me} AND scan_id = {$scanIds[0]}")->fetch_assoc();
            return [$row && $row['report_type'] === 'unauthorized_scan' && $row['details'] === 'I was not on campus then.' && str_contains($_SESSION['flash']['ok'] ?? '', 'sent to the administrator'), '"Not me?" files a scan report'];
        };
        break;
    case 'cannot_report_others':
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = [];
        $_POST = ['scan_id' => (string) $otherScan, 'note' => 'Trying', 'month' => $month];
        $testCheck = static function () use ($conn, $otherScan): array {
            $count = (int) $conn->query("SELECT COUNT(*) AS c FROM security_reports WHERE scan_id = {$otherScan}")->fetch_assoc()['c'];
            return [$count === 0 && str_contains($_SESSION['flash']['error'] ?? '', 'could not be found'), "someone else's scan can't be reported (or seen)"];
        };
        break;
    case 'empty_month':
        $_GET['month'] = date('Y-m', strtotime('first day of -4 months'));
        $testCheck = static fn() => [str_contains($GLOBALS['testHtml'], 'No scans in') && str_contains($GLOBALS['testHtml'], '<small>Days on campus</small><strong>0</strong>'), 'a month without scans shows a friendly empty state'];
        break;
}

ob_start();
require __DIR__ . '/../user/history.php';
