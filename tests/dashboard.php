<?php
// Checks that dashboard totals match the database, including scans made today, inside a rolled-back transaction.
// Usage: php tests/dashboard.php            (runs every scenario in its own process)
//        php tests/dashboard.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['clocks_aligned', 'todays_scan_counted', 'live_matches_page', 'on_campus_rule', 'feed_folds_repeats', 'feed_names_temporary', 'insights_math', 'occupancy_today'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} dashboard check(s) failed.\n" : "All dashboard checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/campus_alerts.php';
require_once __DIR__ . '/../includes/dashboard_analytics.php';

$conn->begin_transaction();

// App code nests savepoints inside this instead of committing it (see db_begin()).

$GLOBALS['campus_db_outer_transaction'] = true;
$testHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
$adminName = 'zzdash-' . bin2hex(random_bytes(3));
$insertAdmin = $conn->prepare('INSERT INTO admins (username, password_hash, must_change_password) VALUES (?, ?, 0)');
$insertAdmin->bind_param('ss', $adminName, $testHash);
$insertAdmin->execute();
$_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => $adminName, 'must_change_password' => 0];
// A scan made right now: the case that was missed when PHP and MySQL disagreed about "today".
$card = 'ZZDASH' . strtoupper(bin2hex(random_bytes(3)));
$conn->query("INSERT INTO rfid_scans (user_id, rfid_number, result, reader_location, scanned_at) VALUES (NULL, '{$card}', 'unrecognized', 'Test Gate', NOW())");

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

$expectedScans = (int) $conn->query('SELECT COUNT(*) AS c FROM rfid_scans WHERE scanned_at >= CURDATE() - INTERVAL 6 DAY AND scanned_at < CURDATE() + INTERVAL 1 DAY')->fetch_assoc()['c'];
$expectedInside = (int) $conn->query('SELECT COUNT(*) AS c FROM users u WHERE u.deleted_at IS NULL AND ' . alert_on_campus_sql())->fetch_assoc()['c'];
$metric = static function (string $name): ?int {
    return preg_match('#data-live-metric="' . preg_quote($name, '#') . '">([\d,]+)<#', $GLOBALS['testHtml'], $match) ? (int) str_replace(',', '', $match[1]) : null;
};
$page = null;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];

switch ($scenario) {
    case 'clocks_aligned':
        $dbNow = strtotime($conn->query('SELECT NOW() AS n')->fetch_assoc()['n']);
        $drift = abs(time() - $dbNow);
        $sameDay = date('Y-m-d') === $conn->query('SELECT CURDATE() AS d')->fetch_assoc()['d'];
        $testCheck = static fn() => [$drift <= 60 && $sameDay, "PHP and MySQL agree on the current time and date (drift {$drift}s, timezone " . date_default_timezone_get() . ')'];
        break;
    case 'todays_scan_counted':
        $page = 'admin/dashboard.php';
        $testCheck = static function () use ($metric, $expectedScans): array {
            $shown = $metric('scans');
            return [$shown === $expectedScans, "dashboard total includes today's scans (shown {$shown}, database {$expectedScans})"];
        };
        break;
    case 'live_matches_page':
        $page = 'admin/dashboard_live.php';
        $testCheck = static function () use ($expectedScans, $expectedInside): array {
            $data = json_decode((string) strstr($GLOBALS['testHtml'], '{'), true) ?: [];
            $scans = (int) ($data['metrics']['scans'] ?? -1);
            $inside = (int) ($data['metrics']['inside'] ?? -1);
            return [$scans === $expectedScans && $inside === $expectedInside, "live refresh reports the same totals (scans {$scans}/{$expectedScans}, on campus {$inside}/{$expectedInside})"];
        };
        break;
    case 'on_campus_rule':
        $page = 'admin/dashboard.php';
        $testCheck = static function () use ($metric, $expectedInside): array {
            $shown = $metric('inside');
            return [$shown === $expectedInside, "\"On campus now\" uses the same rule as the scanner and alerts (shown {$shown}, expected {$expectedInside})"];
        };
        break;
    case 'feed_folds_repeats':
        // Five quick repeat taps (newer than any real scan) become one feed row with a count.
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$adminName}-u', 'x', 'Feed', 'Tester', '{$adminName}@example.test', '0', 'Test')");
        $uid = (int) $conn->insert_id;
        foreach ([5, 4, 3, 2, 1] as $minutesAhead) $conn->query("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES ({$uid}, '{$card}', 'recognized', 'entry', 'Fold Gate', NOW() + INTERVAL {$minutesAhead} MINUTE)");
        $conn->query("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES ({$uid}, '{$card}', 'recognized', 'exit', 'Fold Gate', NOW() + INTERVAL 6 MINUTE)");
        $testCheck = static function () use ($conn): array {
            $feed = dashboard_feed($conn, 6);
            return [($feed[0]['kind'] ?? '') === 'exit' && $feed[0]['count'] === 1 && ($feed[1]['kind'] ?? '') === 'entry' && $feed[1]['count'] === 5 && $feed[1]['user_name'] === 'Feed Tester',
                'repeated taps by the same person at the same gate fold into one feed row (×5)'];
        };
        break;
    case 'feed_names_temporary':
        // A temporary user's recognized tap shows their name in the live feed, not "Unknown card".
        $tempCard = 'ZZDASHTMP' . strtoupper(bin2hex(random_bytes(3)));
        $conn->query("INSERT INTO temporary_rfid_profiles (rfid_number, full_name, student_id, course) VALUES ('{$tempCard}', 'Tempo Visitor', '2026-TMP', 'BSIT')");
        $tempId = (int) $conn->insert_id;
        $conn->query("INSERT INTO rfid_scans (user_id, temporary_profile_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (NULL, {$tempId}, '{$tempCard}', 'recognized', 'entry', 'Temp Gate', NOW() + INTERVAL 20 MINUTE)");
        $testCheck = static function () use ($conn): array {
            $feed = dashboard_feed($conn, 6);
            return [($feed[0]['user_name'] ?? '') === 'Tempo Visitor' && ($feed[0]['kind'] ?? '') === 'entry' && ($feed[0]['initials'] ?? '') === 'TV',
                'a temporary user\'s tap shows their name and initials in the live feed, not "Unknown card"'];
        };
        break;
    case 'insights_math':
        // A quiet past day: A stays 8:00–16:00 (with one repeat tap), B stays 9:00–12:00, C enters but never exits.
        $people = [];
        foreach (['A', 'B', 'C'] as $who) {
            $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$adminName}-{$who}', 'x', '{$who}', 'Tester', '{$adminName}-{$who}@example.test', '0', 'Test')");
            $people[$who] = (int) $conn->insert_id;
        }
        $day = '2001-02-03';
        $rows = [['A', 'entry', '08:00:00'], ['A', 'entry', '08:00:40'], ['A', 'exit', '16:00:00'], ['B', 'entry', '09:00:00'], ['B', 'exit', '12:00:00'], ['C', 'entry', '10:00:00']];
        foreach ($rows as [$who, $direction, $time]) $conn->query("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES ({$people[$who]}, 'ZZINS{$who}', 'recognized', '{$direction}', 'Insight Gate', '{$day} {$time}')");
        $testCheck = static function () use ($conn, $day): array {
            $insights = dashboard_insights($conn, "{$day} 00:00:00", '2001-02-04 00:00:00');
            // Average stay = (480 + 180) / 2 = 330 minutes.
            return [$insights['avgStayMinutes'] === 330 && $insights['missingExit'] === 1 && $insights['repeatTaps'] === 1 && $insights['visitors'] === 3 && $insights['visits'] === 3,
                'average stay, missing exits, repeat taps and visitors are counted correctly (got ' . json_encode($insights) . ')'];
        };
        break;
    case 'occupancy_today':
        $before = dashboard_occupancy_today($conn)['series'][(int) date('G')] ?? 0;
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$adminName}-o', 'x', 'Occ', 'Tester', '{$adminName}-o@example.test', '0', 'Test')");
        $uid = (int) $conn->insert_id;
        $conn->query("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES ({$uid}, 'ZZOCC', 'recognized', 'entry', 'Occ Gate', NOW() - INTERVAL 1 SECOND)");
        $testCheck = static function () use ($conn, $before): array {
            $after = dashboard_occupancy_today($conn);
            $now = $after['series'][(int) date('G')] ?? null;
            return [(int) date('G') < 6 || $now === $before + 1, "someone who just walked in is counted in the current hour (before {$before}, after {$now})"];
        };
        break;
}

if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
