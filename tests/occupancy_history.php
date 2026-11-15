<?php
// Checks occupancy history (includes/occupancy_history.php): one save per slot, every 5 minutes during an
// emergency, counts only (never names), needs hidden from staff who may not see them, thinning old samples,
// and the Occupancy page's Look back data and hourly CSV. Synthetic data in a rolled-back transaction.
// Usage: php tests/occupancy_history.php            (runs every scenario in its own process)
//        php tests/occupancy_history.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['one_save_per_slot', 'emergency_every_5_minutes', 'counts_only', 'needs_hidden_without_permission', 'prune_keeps_busiest_hour',
    'page_day_json', 'page_month_json', 'day_traffic', 'page_hourly_csv', 'page_has_look_back', 'reset_with_scans'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} occupancy history check(s) failed.\n" : "All occupancy history checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzoh' . bin2hex(random_bytes(3));
// Only this test's data counts (everything is rolled back at the end).
foreach (['occupancy_history', 'rfid_scans', 'user_geo_events', 'campus_buildings', 'role_permissions'] as $table) $conn->query("DELETE FROM {$table}");
$conn->query("DELETE FROM system_settings WHERE name LIKE 'occupancy.history%'");
$conn->query('UPDATE campus_emergency_state SET is_active = 0');

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn): void {
    while (ob_get_level() > 0) $testHtml .= (string) ob_get_clean();
    try {
        [$passed, $message] = $testCheck($testHtml);
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage() . ' line ' . $error->getLine()];
    }
    $lastError = error_get_last();
    if ($lastError && in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        [$passed, $message] = [false, 'Fatal: ' . $lastError['message'] . ' line ' . $lastError['line']];
    }
    $conn->rollback();
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

$polygon = json_encode(['type' => 'Polygon', 'coordinates' => [[[124.6, 11.0], [124.601, 11.0], [124.601, 11.001], [124.6, 11.001], [124.6, 11.0]]]]);
$makeUser = static function (string $suffix, string $first = 'Zz') use ($conn, $prefix): int {
    $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role) VALUES ('{$prefix}{$suffix}', 'x', '{$first}', 'Tester', '{$prefix}{$suffix}@example.test', '0', 'BS Testing', 'student')");
    return (int) $conn->insert_id;
};
$scan = static function (int $userId, string $reader, int $minutesAgo) use ($conn): void {
    $at = date('Y-m-d H:i:s', time() - $minutesAgo * 60);
    $stmt = $conn->prepare("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (?, 'ZZOH', 'recognized', 'entry', ?, ?)");
    $stmt->bind_param('iss', $userId, $reader, $at);
    $stmt->execute();
};
$makeBuilding = static function (string $name, string $reader, int $capacity) use ($conn, $polygon): int {
    $readers = json_encode([$reader]);
    $stmt = $conn->prepare('INSERT INTO campus_buildings (name, capacity, readers_json, polygon_geojson) VALUES (?, ?, ?, ?)');
    $stmt->bind_param('siss', $name, $capacity, $readers, $polygon);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$profile = static function (int $userId, string $sex, array $needs = []) use ($conn): void {
    accessibility_save($conn, $userId, accessibility_parse(['sex' => $sex, 'assistance' => $needs ? '1' : '', 'needs' => $needs, 'pwd_types' => $needs ? ['visual'] : []], true));
};
/** A stored sample with a given total and per-building counts, at a given slot. */
$store = static function (string $slotAt, int $total, array $buildingCounts = [], bool $emergency = false) use ($conn): void {
    $mix = [];
    foreach ($buildingCounts as $id => $n) $mix[$id] = ['male|' => $n];
    $data = json_encode(['total' => $total, 'inBuildings' => array_sum($buildingCounts), 'grounds' => $total - array_sum($buildingCounts), 'overCapacity' => 0, 'offCampus' => 0,
        'offByRole' => ['Student' => 0, 'Employee' => 0], 'byRole' => ['Student' => $total, 'Employee' => 0], 'phones' => 0, 'areaMissing' => 0,
        'buildingMix' => (object) $mix, 'groundsMix' => ['female|' => $total - array_sum($buildingCounts)], 'areaCells' => []]);
    $flag = $emergency ? 1 : 0;
    $stmt = $conn->prepare('INSERT INTO occupancy_history (slot_at, sampled_at, is_emergency, total, data_json) VALUES (?, ?, ?, ?, ?)');
    $stmt->bind_param('ssiis', $slotAt, $slotAt, $flag, $total, $data);
    $stmt->execute();
};
$staff = static function (string $role) use ($conn, $prefix): void {
    $conn->query("INSERT INTO admins (username, role, is_active, password_hash, must_change_password) VALUES ('{$prefix}-{$role}', '{$role}', 1, 'x', 0)");
    $_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}-{$role}", 'must_change_password' => 0, 'role' => $role];
};
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$page = null;
$now = strtotime(date('Y-m-d') . ' 10:07:00');

switch ($scenario) {
    case 'one_save_per_slot':
        $due = occupancy_history_due($conn, $now);
        $first = occupancy_history_tick($conn, $now);
        $again = occupancy_history_tick($conn, $now + 120);           // same 15-minute slot
        $next = occupancy_history_tick($conn, $now + 9 * 60);         // 10:16, the next slot
        $slots = array_column($conn->query('SELECT slot_at FROM occupancy_history ORDER BY slot_at')->fetch_all(MYSQLI_ASSOC), 'slot_at');
        $testCheck = static fn() => [$due === [strtotime(date('Y-m-d') . ' 10:00:00'), false] && $first && $again === null && $next
            && $slots === [date('Y-m-d') . ' 10:00:00', date('Y-m-d') . ' 10:15:00'] && !occupancy_history_claim($conn, strtotime(date('Y-m-d') . ' 10:15:00')),
            'each 15-minute slot is saved once, by whichever request comes first'];
        break;
    case 'emergency_every_5_minutes':
        occupancy_history_tick($conn, $now);
        $conn->query('UPDATE campus_emergency_state SET is_active = 1, started_at = NOW()');
        if (!$conn->affected_rows) $conn->query("INSERT INTO campus_emergency_state (id, is_active, message, started_at) VALUES (1, 1, 'Drill', NOW())");
        $due = occupancy_history_due($conn, $now + 60); // 10:08: the 10:05 slot is due straight away
        occupancy_history_tick($conn, $now + 60);
        $quiet = occupancy_history_tick($conn, $now + 2 * 60); // 10:09: saved already
        occupancy_history_tick($conn, $now + 4 * 60);          // 10:11: the 10:10 slot
        $rows = $conn->query('SELECT slot_at, is_emergency FROM occupancy_history ORDER BY slot_at')->fetch_all(MYSQLI_ASSOC);
        $day = date('Y-m-d');
        $testCheck = static fn() => [$due === [strtotime("{$day} 10:05:00"), true] && $quiet === null
            && array_column($rows, 'slot_at') === ["{$day} 10:00:00", "{$day} 10:05:00", "{$day} 10:10:00"] && array_column($rows, 'is_emergency') == [0, 1, 1],
            'during an emergency a sample is saved every 5 minutes, marked as an emergency'];
        break;
    case 'counts_only':
        $hall = $makeBuilding('Hall', 'Hall Door', 30);
        $a = $makeUser('a', 'Secretname');
        $b = $makeUser('b', 'Othername');
        $c = $makeUser('c', 'Gatename');
        $profile($a, 'female', ['pwd']);
        $profile($b, 'male');
        $scan($a, 'Hall Door', 5);
        $scan($b, 'Hall Door', 5);
        $scan($c, 'Main Gate', 5);
        $id = occupancy_history_record($conn);
        $row = $conn->query("SELECT total, data_json FROM occupancy_history WHERE id = {$id}")->fetch_assoc();
        $data = json_decode($row['data_json'], true);
        $testCheck = static fn() => [(int) $row['total'] === 3 && $data['buildingMix'][$hall] == ['female|pwd' => 1, 'male|' => 1] && $data['groundsMix'] == ['other|' => 1]
            && !preg_match('/Secretname|Othername|Gatename|' . preg_quote((string) $a, '/') . '\b.*username|zzoh/i', $row['data_json']),
            'a sample stores counts per building and the grounds, split by sex and needs, with no names or usernames'];
        break;
    case 'needs_hidden_without_permission':
        $store(date('Y-m-d') . ' 09:00:00', 3, [7 => 2]);
        $conn->query("UPDATE occupancy_history SET data_json = JSON_SET(data_json, '$.buildingMix', JSON_OBJECT('7', JSON_OBJECT('female|pwd', 1, 'female|', 1)), '$.areaCells', JSON_ARRAY(JSON_ARRAY(11.0, 124.6, 2, JSON_OBJECT('male|senior', 2))))");
        $with = occupancy_history_day($conn, date('Y-m-d'), true)[0];
        $without = occupancy_history_day($conn, date('Y-m-d'), false)[0];
        $testCheck = static fn() => [(array) $with['buildingMix'] == ['7' => ['female|pwd' => 1, 'female|' => 1]] && (array) $without['buildingMix'] == ['7' => ['female|' => 2]]
            && $without['areaCells'][0][3] == ['male|' => 2] && !str_contains(json_encode($without), 'pwd') && !str_contains(json_encode($without), 'senior'),
            'staff who may not see assistance needs get the same counts without them'];
        break;
    case 'prune_keeps_busiest_hour':
        $old = date('Y-m-d', strtotime('-' . (OCCUPANCY_HISTORY_DETAIL_DAYS + 5) . ' days'));
        foreach (['08:00' => 5, '08:15' => 9, '08:30' => 9, '08:45' => 2, '09:00' => 4] as $time => $total) $store("{$old} {$time}:00", $total);
        $store(date('Y-m-d', strtotime('-' . (OCCUPANCY_HISTORY_KEEP_DAYS + 3) . ' days')) . ' 08:00:00', 50);
        $store(date('Y-m-d') . ' 08:00:00', 1);
        $store(date('Y-m-d') . ' 08:15:00', 2);
        occupancy_history_prune($conn);
        $left = array_column($conn->query('SELECT slot_at FROM occupancy_history ORDER BY slot_at')->fetch_all(MYSQLI_ASSOC), 'slot_at');
        $conn->query("INSERT INTO occupancy_history (slot_at, sampled_at, total, data_json) VALUES ('{$old} 08:50:00', '{$old} 08:50:00', 99, '{}')");
        occupancy_history_prune($conn); // already pruned today: does nothing
        $stillThere = (int) $conn->query("SELECT COUNT(*) AS n FROM occupancy_history WHERE slot_at = '{$old} 08:50:00'")->fetch_assoc()['n'];
        $testCheck = static fn() => [$left === ["{$old} 08:15:00", "{$old} 09:00:00", date('Y-m-d') . ' 08:00:00', date('Y-m-d') . ' 08:15:00'] && $stillThere === 1,
            'after 90 days only the busiest sample of each hour stays, after 2 years none; recent samples are untouched; once a day'];
        break;
    case 'page_day_json':
        $hall = $makeBuilding('Hall', 'Hall Door', 30);
        $store(date('Y-m-d') . ' 08:00:00', 4, [$hall => 3]);
        $store(date('Y-m-d') . ' 08:15:00', 6, [$hall => 5], true);
        $store(date('Y-m-d', strtotime('-1 day')) . ' 08:00:00', 1);
        $staff('drrm');
        $_GET = ['history' => date('Y-m-d')];
        $page = 'admin/occupancy.php';
        $testCheck = static function (string $html) use ($hall): array {
            $data = json_decode($html, true);
            $samples = $data['samples'] ?? [];
            return [count($samples) === 2 && $samples[1]['emergency'] === true && $samples[1]['buildingMix'][$hall]['male|'] === 5 && $data['range']['first'] === date('Y-m-d', strtotime('-1 day')),
                'Look back gets every sample of the chosen day, with the emergency flag and the first saved day'];
        };
        break;
    case 'page_month_json':
        // The Look back calendar: days with people counted or gate taps are marked; a day with nobody and no taps is not.
        $month = date('Y-m', strtotime('first day of last month'));
        $store("{$month}-02 08:00:00", 4);
        $store("{$month}-02 08:15:00", 9);
        $store("{$month}-03 08:00:00", 0);
        $conn->query("INSERT INTO rfid_scans (rfid_number, result, direction, reader_location, scanned_at) VALUES ('{$prefix}CAL', 'unrecognized', NULL, 'Main Gate', '{$month}-05 07:30:00')");
        $staff('drrm');
        $_GET = ['history_month' => $month];
        $page = 'admin/occupancy.php';
        $testCheck = static function (string $html) use ($month): array {
            $days = json_decode($html, true)['days'] ?? [];
            return [($days["{$month}-02"]['peak'] ?? null) === 9 && ($days["{$month}-02"]['saved'] ?? null) === 2 && ($days["{$month}-03"]['peak'] ?? null) === 0
                && ($days["{$month}-05"]['taps'] ?? 0) >= 1 && !isset($days["{$month}-04"]),
                'the calendar gets each day\'s busiest count, saved times and gate taps; quiet days are left out'];
        };
        break;
    case 'day_traffic':
        // The day summary's gate traffic: entries, exits, unknown and flagged taps, people, and taps per hour.
        $day = date('Y-m-d', strtotime('-2 days'));
        $user = $makeUser('traffic');
        foreach ([["{$day} 07:10:00", 'recognized', 'entry', $user], ["{$day} 07:40:00", 'recognized', 'entry', $user], ["{$day} 16:05:00", 'recognized', 'exit', $user], ["{$day} 09:00:00", 'unrecognized', null, null], ["{$day} 09:30:00", 'flagged', null, null]] as [$at, $result, $direction, $who]) {
            $stmt = $conn->prepare("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (?, ?, ?, ?, 'Main Gate', ?)");
            $card = $prefix . 'TR';
            $stmt->bind_param('issss', $who, $card, $result, $direction, $at);
            $stmt->execute();
        }
        $traffic = occupancy_day_traffic($conn, $day);
        $testCheck = static fn() => [$traffic['entries'] === 2 && $traffic['exits'] === 1 && $traffic['unknown'] === 1 && $traffic['flagged'] === 1 && $traffic['people'] === 1
            && $traffic['hourEntries'][7] === 2 && $traffic['hourExits'][16] === 1,
            'the day summary counts entries, exits, unknown and flagged taps, people scanned, and taps hour by hour'];
        break;
    case 'page_hourly_csv':
        $hall = $makeBuilding('Hall', 'Hall Door', 10);
        $store(date('Y-m-d') . ' 08:00:00', 4, [$hall => 4]);
        $store(date('Y-m-d') . ' 08:15:00', 12, [$hall => 12]);
        $staff('admin');
        $_GET = ['history_export' => 'csv', 'date' => date('Y-m-d'), 'days' => '7'];
        $page = 'admin/occupancy.php';
        $testCheck = static function (string $html) use ($conn): array {
            $logged = (int) $conn->query("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE action = 'occupancy_history_exported'")->fetch_assoc()['n'];
            return [str_contains($html, 'Hour,Place,"Average people","Most people",Capacity,"Busiest vs capacity",Samples') && str_contains($html, '"' . date('Y-m-d') . ' 08:00",Hall,8,12,10,120%,2')
                && str_contains($html, '"' . date('Y-m-d') . ' 08:00","Whole campus",8,12,,,2') && $logged === 1,
                'the hourly CSV has each place\'s average and busiest count against capacity, and is audit-logged'];
        };
        break;
    case 'page_has_look_back':
        $staff('admin');
        $page = 'admin/occupancy.php';
        $testCheck = static fn(string $html) => [substr_count($html, 'data-occ-history-toggle ') === 1 && str_contains($html, 'data-occ-history-toggle data-key="Y"') && str_contains($html, 'Print / PDF') && str_contains($html, 'data-occ-history ') && str_contains($html, 'data-occ-hist-slider') && str_contains($html, 'history_export=csv') && str_contains($html, 'data-occ-cal') && str_contains($html, 'data-occ-hist-summary'),
            'Occupancy has Look back in the map tools, the time bar with Print / PDF, and the hourly export'];
        break;
    case 'reset_with_scans':
        $groups = DATA_RESET_GROUPS['scans']['tables'];
        $testCheck = static fn() => [in_array('occupancy_history', $groups, true) && in_array('occupancy_history', DATA_RESET_ORDER, true),
            'resetting gate scans also clears the saved occupancy history'];
        break;
}
if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
