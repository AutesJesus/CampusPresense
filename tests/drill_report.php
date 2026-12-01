<?php
// Checks the drill report (includes/drill_report.php, admin/drill_report.php) in a rolled-back transaction, with
// made-up counts only.
// Usage: php tests/drill_report.php            (runs every scenario in its own process)
//        php tests/drill_report.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['emergencies_paired', 'buildings_clear_times', 'record_every_five_minutes', 'page_renders', 'needs_occupancy_permission', 'adviser_cannot_start_recording', 'alerts_count_only_on_campus', 'headcount_compared', 'headcount_saved_from_page', 'adviser_cannot_add_headcount'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} drill report check(s) failed.\n" : "All drill report checks passed.\n");
    exit($failed ? 1 : 0);
}
if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzdr' . bin2hex(random_bytes(3));
$conn->query('DELETE FROM occupancy_history');
$conn->query('DELETE FROM campus_buildings');
$conn->query("DELETE FROM admin_audit_logs WHERE action IN ('campus_emergency_started', 'campus_emergency_ended')");
$conn->query('DELETE FROM drill_headcounts');
$conn->query("DELETE FROM system_settings WHERE name IN ('" . DRILL_FAST_SETTING . "', 'occupancy.history_slot')");

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn): void {
    while (ob_get_level() > 1) ob_end_flush();
    while (ob_get_level() > 0) $testHtml .= (string) ob_get_clean();
    try {
        [$passed, $message] = $testCheck($testHtml);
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

$staff = static function (string $role) use ($conn, $prefix): int {
    $conn->query("INSERT INTO admins (username, role, is_active, password_hash, must_change_password) VALUES ('{$prefix}-{$role}', '{$role}', 1, 'x', 0)");
    $id = (int) $conn->insert_id;
    $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-{$role}", 'must_change_password' => 0, 'role' => $role];
    return $id;
};
$building = static function (string $name) use ($conn): int {
    $conn->query("INSERT INTO campus_buildings (name, capacity, readers_json, polygon_geojson) VALUES ('{$name}', 50, '[]', '{\"type\":\"Polygon\",\"coordinates\":[[[124.6,11.0],[124.601,11.0],[124.601,11.001],[124.6,11.0]]]}')");
    return (int) $conn->insert_id;
};
// One saved sample: people per building ([id => count]) and on the grounds, at $at.
$sample = static function (int $at, array $inside, int $grounds) use ($conn): void {
    $inB = array_sum($inside);
    $data = json_encode(['total' => $inB + $grounds, 'inBuildings' => $inB, 'grounds' => $grounds, 'overCapacity' => 0, 'offCampus' => 0, 'offByRole' => [], 'byRole' => [],
        'phones' => 0, 'areaMissing' => 0, 'buildingMix' => (object) array_map(static fn($c) => ['male|' => $c], array_filter($inside)), 'groundsMix' => ['male|' => $grounds], 'areaCells' => []]);
    $stmt = $conn->prepare('INSERT INTO occupancy_history (slot_at, sampled_at, is_emergency, total, data_json) VALUES (FROM_UNIXTIME(?), FROM_UNIXTIME(?), 1, ?, ?)');
    $total = $inB + $grounds;
    $stmt->bind_param('iiis', $at, $at, $total, $data);
    $stmt->execute();
};
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = 'localhost';
$_GET = [];
$_POST = [];
$page = null;

switch ($scenario) {
    case 'emergencies_paired':
        $id = $staff('admin');
        foreach ([['campus_emergency_started', 100], ['campus_emergency_ended', 70], ['campus_emergency_started', 30]] as [$action, $minutesAgo]) {
            $conn->query("INSERT INTO admin_audit_logs (admin_id, action, entity_type, entity_id, details, created_at) VALUES ({$id}, '{$action}', 'campus_emergency', 1, '{}', NOW() - INTERVAL {$minutesAgo} MINUTE)");
        }
        $list = drill_emergencies($conn);
        $testCheck = static fn() => [count($list) === 2 && $list[0]['end'] === null && $list[1]['end'] - $list[1]['start'] === 30 * 60,
            'emergencies are paired start → end, newest first; one still on has no end'];
        break;
    case 'buildings_clear_times':
        $a = $building('Hall A'); $b = $building('Hall B');
        $start = strtotime('today 10:00');
        $sample($start - 300, [$a => 20, $b => 10], 5);
        $sample($start, [$a => 20, $b => 10], 5);
        $sample($start + 300, [$a => 8, $b => 0], 27);
        $sample($start + 600, [$a => 0, $b => 0], 35);
        $sample($start + 900, [$a => 0, $b => 0], 33);
        $report = drill_report($conn, occupancy_buildings($conn), $start, $start + 900);
        $rows = array_column($report['buildings'], null, 'name');
        $testCheck = static fn() => [$report['atStart']['inBuildings'] === 30 && $rows['Hall B']['clearedAfter'] === 5 && $rows['Hall A']['clearedAfter'] === 10
            && $report['allClear'] === 10 && $report['peakGrounds']['count'] === 35 && $report['every'] === 5,
            'buildings empty after 5 and 10 minutes, all clear after 10, the most on the grounds is 35, samples every 5 minutes'];
        break;
    case 'record_every_five_minutes':
        // A quiet drill: no emergency, but "Record every 5 minutes" on.
        // 7 minutes past the current quarter hour, inside the hour "Record every 5 minutes" stays on from now.
        $quarter = intdiv(time(), 900) * 900;
        $now = $quarter + 420;
        $normal = occupancy_history_due($conn, $now);
        drill_set_fast($conn, 60);
        $fast = occupancy_history_due($conn, $now);
        $testCheck = static fn() => [$normal[0] === $quarter && $fast[0] === $quarter + 300 && $fast[1] === false,
            'normally every 15 minutes (:00); with Record every 5 minutes on, :05, and it is not marked as an emergency'];
        break;
    case 'page_renders':
        $staff('drrm');
        $a = $building('Hall A');
        $start = strtotime('today 10:00');
        $sample($start, [$a => 12], 3);
        $sample($start + 300, [$a => 0], 15);
        drill_headcount_add($conn, $start + 300, 'grounds', 16, null);
        $_GET = ['date' => date('Y-m-d', $start), 'from' => '10:00', 'to' => '10:05'];
        $page = 'admin/drill_report.php';
        $testCheck = static fn(string $html) => [str_contains($html, '</html>') && str_contains($html, 'All buildings empty after') && str_contains($html, 'Hall A') && str_contains($html, '5 min')
            && str_contains($html, 'Headcount check') && str_contains($html, '<td>16</td>') && str_contains($html, 'Add headcount') && str_contains($html, '93.8% accurate'),
            'DRRM opens the report for a time window: tiles, the building and when it emptied, and the headcount check (16 counted, 15 by the system)'];
        break;
    case 'needs_occupancy_permission':
        $staff('security');
        $_SERVER['HTTP_ACCEPT'] = 'text/html';
        $page = 'admin/drill_report.php';
        $testCheck = static fn(string $html) => [!str_contains($html, 'All buildings empty after') && !admin_can('occupancy.view'), 'Security (no Occupancy access) can\'t open it'];
        break;
    case 'adviser_cannot_start_recording':
        $staff('adviser');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_REFERER'] = 'http://localhost/CampusPresense_2.0/admin/drill_report.php';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'fast_on'];
        $page = 'admin/drill_report.php';
        $testCheck = static fn() => [drill_fast_until($conn) === 0 && str_contains($_SESSION['flash']['error'] ?? '', 'View only'), 'the view-only adviser can open the report but not start recording'];
        break;
    case 'alerts_count_only_on_campus':
        // An alert during a drill reaches three people: two on campus (one opens it), one who tapped out earlier.
        $user = static function (string $suffix) use ($conn, $prefix): int {
            $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role) VALUES ('{$prefix}{$suffix}', 'x', 'Zz', '{$suffix}', '{$prefix}{$suffix}@example.test', '0', 'BS Testing', 'student')");
            return (int) $conn->insert_id;
        };
        $tap = static function (int $id, string $direction, int $at) use ($conn): void {
            $when = date('Y-m-d H:i:s', $at);
            $stmt = $conn->prepare("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (?, 'ZZDRILL', 'recognized', ?, 'Main Gate', ?)");
            $stmt->bind_param('iss', $id, $direction, $when);
            $stmt->execute();
        };
        $start = time() - 1800;
        [$in1, $in2, $out] = [$user('a'), $user('b'), $user('c')];
        foreach ([$in1, $in2, $out] as $id) $tap($id, 'entry', $start - 3600);
        $tap($out, 'exit', $start - 600);
        $sample($start, [], 2);
        $conn->query("INSERT INTO campus_announcements (title, message, recipient_count, alert_type, created_at) VALUES ('{$prefix} drill', 'x', 3, 'emergency', FROM_UNIXTIME({$start} + 60))");
        $alertId = (int) $conn->insert_id;
        foreach ([$in1, $in2, $out] as $id) {
            $read = $id === $in1 || $id === $out ? "FROM_UNIXTIME({$start} + 120)" : 'NULL';
            $conn->query("INSERT INTO user_notifications (user_id, category, title, announcement_id, read_at) VALUES ({$id}, 'alert', 'x', {$alertId}, {$read})");
        }
        $report = drill_report($conn, occupancy_buildings($conn), $start, $start + 900);
        $alert = $report['alerts'][0] ?? [];
        $testCheck = static fn() => [($alert['onCampus'] ?? null) === 2 && $alert['recipients'] === 2 && $alert['opened'] === 1 && $alert['openedFast'] === 1,
            'only the 2 people on campus are counted (reached 2 of 2, 1 opened); the person who tapped out is left out'];
        break;
    case 'headcount_compared':
        $a = $building('Hall A');
        $start = strtotime('today 10:00');
        $sample($start, [$a => 10], 4);
        $sample($start + 300, [$a => 2], 12);
        drill_headcount_add($conn, $start + 60, 'b:' . $a, 10, null);      // exact (sample at 10:00)
        drill_headcount_add($conn, $start + 280, 'grounds', 14, null);      // system 12: 2 fewer
        drill_headcount_add($conn, $start + 290, 'campus', 13, null);       // system 14: 1 more
        drill_headcount_add($conn, $start + 3600, 'grounds', 9, null);      // no saved count within 10 minutes
        $report = drill_report($conn, occupancy_buildings($conn), $start, $start + 3700);
        $hc = $report['headcounts'];
        $diffs = array_column($hc['rows'], 'diff');
        $testCheck = static fn() => [$diffs === [0, -2, 1, null] && $hc['summary']['compared'] === 3 && $hc['summary']['exact'] === 1
            && $hc['summary']['mae'] === 1.0 && $hc['summary']['accuracy'] === 91.9,
            'hand counts sit next to the nearest saved count: exact, -2, +1, and one with no count nearby; average difference 1, 91.9% accurate'];
        break;
    case 'headcount_saved_from_page':
        $staff('drrm');
        $a = $building('Hall A');
        $start = strtotime('today 10:00');
        $sample($start, [$a => 6], 0);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_REFERER'] = 'http://localhost/CampusPresense_2.0/admin/drill_report.php';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'headcount_add', 'date' => date('Y-m-d', $start), 'time' => '10:01', 'place' => 'b:' . $a, 'counted' => '7',
            'view' => ['date' => date('Y-m-d', $start), 'from' => '10:00', 'to' => '10:30', 'evil' => 'x']];
        $page = 'admin/drill_report.php';
        $testCheck = static function () use ($conn, $a): array {
            $row = $conn->query('SELECT place, counted, counted_at FROM drill_headcounts')->fetch_assoc();
            $location = implode(' ', array_filter(headers_list(), static fn($h) => stripos($h, 'Location:') === 0));
            return [$row && $row['place'] === 'b:' . $a && (int) $row['counted'] === 7 && str_ends_with($row['counted_at'], '10:01:00')
                && str_contains($_SESSION['flash']['ok'] ?? '', 'Headcount saved') && !str_contains($location, 'evil'),
                'DRRM saves a headcount from the page; only the report filters are kept for going back'];
        };
        break;
    case 'adviser_cannot_add_headcount':
        $staff('adviser');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_REFERER'] = 'http://localhost/CampusPresense_2.0/admin/drill_report.php';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'headcount_add', 'date' => date('Y-m-d'), 'time' => '10:00', 'place' => 'grounds', 'counted' => '3'];
        $page = 'admin/drill_report.php';
        $testCheck = static fn() => [(int) $conn->query('SELECT COUNT(*) AS n FROM drill_headcounts')->fetch_assoc()['n'] === 0, 'the view-only adviser can\'t add headcounts'];
        break;
}

if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
