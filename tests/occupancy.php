<?php
// Checks building occupancy (who is where) and its page in a rolled-back transaction.
// Usage: php tests/occupancy.php            (runs every scenario in its own process)
//        php tests/occupancy.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['gate_entry_on_grounds', 'building_entry_inside', 'building_exit_back_to_grounds', 'gate_exit_leaves_campus', 'old_scans_ignored', 'over_capacity',
    'drrm_can_view', 'security_cannot_view', 'save_building', 'reader_used_once', 'setup_needs_map_permission', 'live_data', 'roll_call_export', 'off_campus_count', 'dashboard_outside_counts', 'dashboard_counts_temporary_users',
    'sex_and_needs_in_snapshot', 'needs_only_for_safety_staff', 'export_has_sex_and_needs', 'page_has_people_window', 'area_counts_by_kind',
    'roll_call_locked', 'occupancy_names_censored'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} occupancy check(s) failed.\n" : "All occupancy checks passed.\n");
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
$prefix = 'zzocc' . bin2hex(random_bytes(3));
// Only this test's scans and buildings count (everything is rolled back at the end).
$conn->query('DELETE FROM rfid_scans');
$conn->query('DELETE FROM campus_buildings');
$conn->query('DELETE FROM role_permissions');

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn): void {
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

$polygon = ['type' => 'Polygon', 'coordinates' => [[[124.6, 11.0], [124.601, 11.0], [124.601, 11.001], [124.6, 11.001], [124.6, 11.0]]]];
$makeUser = static function (string $suffix, string $role = 'student') use ($conn, $prefix): int {
    $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role) VALUES ('{$prefix}{$suffix}', 'x', 'Zz', '{$suffix}', '{$prefix}{$suffix}@example.test', '0', 'BS Testing', '{$role}')");
    return (int) $conn->insert_id;
};
$scan = static function (int $userId, string $reader, string $direction, int $minutesAgo) use ($conn): void {
    $at = date('Y-m-d H:i:s', time() - $minutesAgo * 60);
    $stmt = $conn->prepare("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (?, 'ZZOCC', 'recognized', ?, ?, ?)");
    $stmt->bind_param('isss', $userId, $direction, $reader, $at);
    $stmt->execute();
};
$makeBuilding = static function (string $name, array $readers, int $capacity = 0) use ($conn, $polygon): int {
    $readersJson = json_encode($readers);
    $poly = json_encode($polygon);
    $stmt = $conn->prepare('INSERT INTO campus_buildings (name, capacity, readers_json, polygon_geojson) VALUES (?, ?, ?, ?)');
    $stmt->bind_param('siss', $name, $capacity, $readersJson, $poly);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$snap = static fn() => occupancy_snapshot($conn, occupancy_buildings($conn));
$staff = static function (string $role) use ($conn, $prefix): void {
    $conn->query("INSERT INTO admins (username, role, is_active, password_hash, must_change_password) VALUES ('{$prefix}-{$role}', '{$role}', 1, 'x', 0)");
    $_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}-{$role}", 'must_change_password' => 0, 'role' => $role];
};
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];
$page = null;

// Sex and assistance for a synthetic person (includes/accessibility.php).
$profile = static function (int $userId, string $sex, array $needs = [], array $pwd = []) use ($conn): void {
    accessibility_save($conn, $userId, accessibility_parse(['sex' => $sex, 'assistance' => $needs ? '1' : '', 'needs' => $needs, 'pwd_types' => $pwd], true));
};

switch ($scenario) {
    case 'sex_and_needs_in_snapshot':
        $hall = $makeBuilding('Hall', ['Hall Door'], 30);
        $a = $makeUser('a');
        $b = $makeUser('b');
        $profile($a, 'female', ['pwd', 'pregnant'], ['visual']);
        $profile($b, 'male', ['prefer_not']);
        $scan($a, 'Hall Door', 'entry', 5);
        $scan($b, 'Hall Door', 'entry', 5);
        $withNeeds = occupancy_snapshot($conn, occupancy_buildings($conn), null, true);
        $without = occupancy_snapshot($conn, occupancy_buildings($conn));
        $find = static fn(array $snapshot, int $id) => array_values(array_filter($snapshot['people'], static fn($p) => $p['id'] === $id))[0] ?? null;
        $testCheck = static function () use ($withNeeds, $without, $find, $a, $b, $hall): array {
            $pa = $find($withNeeds, $a);
            $pb = $find($withNeeds, $b);
            $qa = $find($without, $a);
            return [$pa && $pa['sex'] === 'female' && $pa['needs'] === ['pwd', 'pregnant'] && $pa['pwd'] === ['visual'] && $pa['buildingId'] === $hall
                && $pb && $pb['sex'] === 'male' && $pb['needs'] === [] // "prefer not to say" is not a need
                && $qa && $qa['sex'] === 'female' && $qa['needs'] === [] && $qa['pwd'] === [],
                'people on campus carry their sex, and their assistance needs only when asked for (safety staff)'];
        };
        break;
    case 'needs_only_for_safety_staff':
        // The Privacy notice says only Admin, DRRM and Security see assistance details. Those are today's staff roles;
        // a new staff role must be added to accessibility_staff_can_see() on purpose, so this lists every role.
        $seen = [];
        foreach (array_keys(RBAC_STAFF_ROLES) as $role) {
            $_SESSION['admin'] = ['id' => 1, 'username' => 'x', 'role' => $role];
            $seen[$role] = accessibility_staff_can_see();
        }
        $testCheck = static fn() => [$seen === ['admin' => true, 'security' => true, 'drrm' => true, 'scanner' => false, 'adviser' => false],
            'assistance details are for the campus safety roles only (Admin, Security, DRRM); got ' . json_encode($seen)];
        break;
    case 'export_has_sex_and_needs':
        $hall = $makeBuilding('Hall', ['Hall Door'], 30);
        $a = $makeUser('a');
        $profile($a, 'female', ['pwd'], ['deaf']);
        $scan($a, 'Hall Door', 'entry', 5);
        $staff('admin');
        $_SESSION['data_reset_unlock'] = ['admin' => $_SESSION['admin']['id'], 'until' => time() + 600];
        $page = 'admin/backup.php';
        $_GET = ['export' => 'rollcall'];
        $testCheck = static fn(string $html) => [str_contains($html, 'Sex,Where') && str_contains($html, 'Needs assistance') && str_contains($html, 'Female') && str_contains($html, 'PWD: Deaf or hard of hearing'),
            'the roll call CSV has sex and, for safety staff, who needs assistance'];
        break;
    case 'area_counts_by_kind':
        // Three phones in the same ~25 m square: the square says how many of each kind (for the Show checkmarks),
        // never who; without safety-staff access the needs part stays empty.
        $conn->query("INSERT INTO campus_geofences (id, boundary_geojson) VALUES (1, '{\"type\":\"Polygon\",\"coordinates\":[[[124.6040,11.0090],[124.6070,11.0090],[124.6070,11.0120],[124.6040,11.0120],[124.6040,11.0090]]]}') ON DUPLICATE KEY UPDATE boundary_geojson = VALUES(boundary_geojson)");
        foreach ([['a', 'female', ['pwd'], ['visual']], ['b', 'female', ['pwd'], ['deaf']], ['c', 'male', [], []]] as [$suffix, $sex, $needs, $types]) {
            $id = $makeUser($suffix);
            $profile($id, $sex, $needs, $types);
            $scan($id, 'Main Gate', 'entry', 5);
            $conn->query("UPDATE users SET presence_cell = '2:3', presence_area_at = NOW() WHERE id = {$id}");
        }
        $withNeeds = occupancy_snapshot($conn, occupancy_buildings($conn), null, true)['areaCells'];
        $without = occupancy_snapshot($conn, occupancy_buildings($conn))['areaCells'];
        $testCheck = static fn() => [count($withNeeds) === 1 && $withNeeds[0][2] === 3 && $withNeeds[0][3] == ['female|pwd' => 2, 'male|' => 1]
            && $without[0][3] == ['female|' => 2, 'male|' => 1] && !str_contains(json_encode($withNeeds), 'visual'),
            'an area square counts people by kind (sex and assistance), never names or disability details; got ' . json_encode([$withNeeds, $without])];
        break;
    case 'page_has_people_window':
        $makeBuilding('Hall', ['Hall Door'], 30);
        $staff('drrm');
        $page = 'admin/occupancy.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'data-occ-group') && str_contains($html, 'data-show-sex="female"') && str_contains($html, 'data-show-need="pwd"') && str_contains($html, 'data-mix="female"') && str_contains($html, 'occ-mix-legend'),
            'the page has the People window, the Show people checkmarks (assistance ones for safety staff), the People mix and the dot legend'];
        break;
    case 'dashboard_outside_counts':
        $before = campus_presence_counts($conn);
        $a = $makeUser('a');
        $makeUser('b');
        $makeUser('c');
        $e = $makeUser('e', 'employee');
        $makeUser('f', 'employee');
        $scan($a, 'Main Gate', 'entry', 10);
        $scan($e, 'Main Gate', 'entry', 10);
        $testCheck = static function () use ($conn, $before): array {
            $now = campus_presence_counts($conn);
            return [$now['studentsOutside'] === $before['studentsOutside'] + 2 && $now['staffOutside'] === $before['staffOutside'] + 1
                && $now['inside'] === $before['inside'] + 2 && $now['inside'] + $now['outside'] === $now['total']
                && $now['studentsInside'] === $before['studentsInside'] + 1 && $now['staffInside'] === $before['staffInside'] + 1 && $now['studentsInside'] + $now['staffInside'] === $now['inside'],
                'the dashboard splits who is outside into students and staff, and on + off campus = every account'];
        };
        break;
    case 'dashboard_counts_temporary_users':
        // Temporary users count as students on the Dashboard: one tapped in (inside), one with no tap and one whose entry
        // expired (both outside). Map Studio's list of accounts (accountsInside) does not change.
        $staff('admin');
        $before = campus_presence_counts($conn);
        $details = ['full_name' => 'Zz Temp', 'student_id' => '2026-ZZ', 'course' => 'BSIT', 'year_level' => '1', 'sex' => 'male'];
        $tempTap = static function (string $card, int $hoursAgo) use ($conn): void {
            $profile = (int) temporary_card_profile($conn, $card)['id'];
            $at = date('Y-m-d H:i:s', time() - $hoursAgo * 3600);
            $stmt = $conn->prepare("INSERT INTO rfid_scans (rfid_number, temporary_profile_id, result, direction, reader_location, scanned_at) VALUES (?, ?, 'recognized', 'entry', 'Main Gate', ?)");
            $stmt->bind_param('sis', $card, $profile, $at);
            $stmt->execute();
        };
        foreach (['IN', 'NONE', 'OLD'] as $kind) temporary_user_create($conn, "{$prefix}TMP{$kind}", $details, false);
        $tempTap("{$prefix}TMPIN", 1);
        $tempTap("{$prefix}TMPOLD", SCAN_ENTRY_EXPIRES_HOURS + 4);
        $testCheck = static function () use ($conn, $before): array {
            $now = campus_presence_counts($conn);
            return [$now['inside'] === $before['inside'] + 1 && $now['studentsInside'] === $before['studentsInside'] + 1 && $now['studentsOutside'] === $before['studentsOutside'] + 2
                && $now['total'] === $before['total'] + 3 && $now['inside'] + $now['outside'] === $now['total'] && $now['accountsInside'] === $before['accountsInside'],
                'temporary users count as students on the Dashboard (inside while their entry is fresh), and the accounts-only count is unchanged'];
        };
        break;
    case 'off_campus_count':
        $before = $snap();
        $a = $makeUser('a');
        $makeUser('b');
        $makeUser('e', 'employee');
        $scan($a, 'Main Gate', 'entry', 10);
        $testCheck = static function () use ($snap, $before, $conn): array {
            $s = $snap();
            $accounts = (int) $conn->query('SELECT COUNT(*) FROM users WHERE deleted_at IS NULL')->fetch_row()[0];
            return [$s['offCampus'] === $before['offCampus'] + 2 && $s['offByRole']['Student'] === $before['offByRole']['Student'] + 1
                && $s['offByRole']['Employee'] === $before['offByRole']['Employee'] + 1 && $s['total'] + $s['offCampus'] === $accounts,
                'everyone with an account who is not on campus counts as off campus (on + off = all accounts), split into students and employees'];
        };
        break;
    case 'gate_entry_on_grounds':
        $a = $makeUser('a');
        $scan($a, 'Main Gate', 'entry', 30);
        $testCheck = static function () use ($snap): array {
            $s = $snap();
            return [$s['total'] === 1 && $s['grounds'] === 1 && $s['inBuildings'] === 0 && $s['byRole']['Student'] === 1 && end($s['hourly']) === 1, 'entering at a gate puts someone on the grounds'];
        };
        break;
    case 'building_entry_inside':
        $id = $makeBuilding('Zz Library', ['ZZ Library Door']);
        $a = $makeUser('a');
        $scan($a, 'Main Gate', 'entry', 60);
        $scan($a, 'zz library door', 'entry', 20);
        $testCheck = static function () use ($snap, $id): array {
            $s = $snap();
            return [$s['total'] === 1 && $s['inBuildings'] === 1 && $s['byBuilding'][$id] === 1 && $s['people'][0]['buildingId'] === $id, 'scanning in at a building door counts the person inside (reader names ignore case)'];
        };
        break;
    case 'building_exit_back_to_grounds':
        $id = $makeBuilding('Zz Library', ['ZZ Library Door']);
        $a = $makeUser('a');
        $scan($a, 'Main Gate', 'entry', 60);
        $scan($a, 'ZZ Library Door', 'entry', 40);
        $scan($a, 'ZZ Library Door', 'exit', 10);
        $testCheck = static fn() => [($s = $snap())['total'] === 1 && $s['grounds'] === 1 && $s['byBuilding'][$id] === 0, 'leaving a building puts the person back on the grounds, still on campus'];
        break;
    case 'gate_exit_leaves_campus':
        $makeBuilding('Zz Library', ['ZZ Library Door']);
        $a = $makeUser('a');
        $scan($a, 'ZZ Library Door', 'entry', 60);
        $scan($a, 'Exit Gate', 'exit', 5);
        $testCheck = static fn() => [$snap()['total'] === 0, 'scanning out at a gate means off campus'];
        break;
    case 'old_scans_ignored':
        $a = $makeUser('a');
        $scan($a, 'Main Gate', 'entry', 20 * 60);
        $testCheck = static fn() => [$snap()['total'] === 0, 'an entry from more than 16 hours ago no longer counts'];
        break;
    case 'over_capacity':
        $id = $makeBuilding('Zz Lab', ['ZZ Lab Door'], 1);
        foreach (['a', 'b'] as $who) { $u = $makeUser($who, $who === 'b' ? 'employee' : 'student'); $scan($u, 'ZZ Lab Door', 'entry', 10); }
        $testCheck = static fn() => [($s = $snap())['overCapacity'] === 1 && $s['byBuilding'][$id] === 2 && $s['byRole']['Employee'] === 1, 'a building above its capacity is counted as over capacity'];
        break;
    case 'drrm_can_view':
        $staff('drrm');
        $page = 'admin/occupancy.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'Building occupancy') && str_contains($html, 'data-occ-setup') && empty($_SESSION['flash']['error']), 'DRRM can open Occupancy and set up buildings'];
        break;
    case 'security_cannot_view':
        $staff('security');
        $page = 'admin/occupancy.php';
        $testCheck = static fn(string $html) => [!str_contains($html, 'Building occupancy') && str_contains($_SESSION['flash']['error'] ?? '', "doesn't have access"), 'Security cannot open Occupancy by default'];
        break;
    case 'save_building':
        $staff('admin');
        $page = 'admin/occupancy.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'save_building', 'name' => 'Zz IT Building', 'capacity' => '120', 'readers' => ['IT Door 1', 'it door 1', 'IT Door 2'], 'polygon' => json_encode($polygon)];
        $testCheck = static function (string $html) use ($conn): array {
            $reply = json_decode($html, true);
            $row = $conn->query("SELECT * FROM campus_buildings WHERE name = 'Zz IT Building'")->fetch_assoc();
            return [($reply['ok'] ?? false) && $row && (int) $row['capacity'] === 120 && json_decode($row['readers_json'], true) === ['IT Door 1', 'IT Door 2'], 'a building is saved with its capacity and readers (duplicates removed)'];
        };
        break;
    case 'reader_used_once':
        $makeBuilding('Zz Gym', ['Shared Door']);
        $staff('admin');
        $page = 'admin/occupancy.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'save_building', 'name' => 'Zz Hall', 'capacity' => '0', 'readers' => ['shared door'], 'polygon' => json_encode($polygon)];
        $testCheck = static fn(string $html) => [!(json_decode($html, true)['ok'] ?? true) && str_contains($html, 'already a reader for Zz Gym'), 'a reader can only be the door of one building'];
        break;
    case 'setup_needs_map_permission':
        rbac_save_role($conn, 'drrm', ['occupancy.view']);
        $staff('drrm');
        $page = 'admin/occupancy.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'save_building', 'name' => 'Zz Blocked', 'capacity' => '0', 'polygon' => json_encode($polygon)];
        $testCheck = static fn(string $html) => [str_contains($html, '"ok":false') && !$conn->query("SELECT id FROM campus_buildings WHERE name = 'Zz Blocked'")->fetch_assoc(), 'watching occupancy without map editing cannot change buildings'];
        break;
    case 'live_data':
        $a = $makeUser('a');
        // Within today even just after midnight (CI runs at any hour), so it counts in "entries today".
        $scan($a, 'Main Gate', 'entry', min(5, intdiv(time() - strtotime('today'), 60)));
        $staff('drrm');
        $page = 'admin/occupancy.php';
        $_GET = ['data' => '1'];
        $testCheck = static function (string $html): array {
            $data = json_decode($html, true);
            return [($data['snapshot']['total'] ?? null) === 1 && isset($data['readers'][0]['kind']) && $data['readers'][0]['entriesToday'] === 1, 'the live data answers with totals and reader traffic'];
        };
        break;
    case 'roll_call_export':
        $a = $makeUser('a');
        $scan($a, 'Main Gate', 'entry', 5);
        $staff('admin');
        $_SESSION['data_reset_unlock'] = ['admin' => $_SESSION['admin']['id'], 'until' => time() + 600];
        $page = 'admin/backup.php';
        $_GET = ['export' => 'rollcall'];
        $testCheck = static fn(string $html) => [str_starts_with($html, 'Name,Username,"Student / employee number",Role') || str_starts_with($html, 'Name,Username,Student / employee number,Role') && str_contains($html, 'On the grounds') && (int) $conn->query("SELECT COUNT(*) AS c FROM admin_audit_logs WHERE action = 'occupancy_roll_call_exported'")->fetch_assoc()['c'] === 1,
            'the roll call exports as CSV (Advanced settings, unlocked) and is recorded in the audit log'];
        break;
    case 'roll_call_locked':
        // Locked Advanced settings: no roll call CSV, and Occupancy has no roll call export any more.
        $a = $makeUser('a');
        $scan($a, 'Main Gate', 'entry', 5);
        $staff('admin');
        $page = 'admin/backup.php';
        $_GET = ['export' => 'rollcall'];
        $testCheck = static fn(string $html) => [!str_starts_with($html, 'Name,Username') && !str_contains(file_get_contents(__DIR__ . '/../admin/occupancy.php'), "'export'] ?? '') === 'csv'"),
            'the roll call CSV needs the unlocked Advanced settings; Occupancy no longer exports it'];
        break;
    case 'occupancy_names_censored':
        // Occupancy's live data names nobody: censored names, no username or ID number.
        $a = $makeUser('alpha');
        $scan($a, 'Main Gate', 'entry', 5);
        $staff('drrm');
        $page = 'admin/occupancy.php';
        $_GET = ['data' => '1'];
        $testCheck = static function (string $html): array {
            $person = json_decode($html, true)['snapshot']['people'][0] ?? [];
            return [($person['name'] ?? '') === 'Z**** A****' && !isset($person['username']) && !isset($person['idNumber']) && !str_contains($html, 'alpha'),
                'Occupancy gets censored names only ("Z**** A****"), never usernames or ID numbers'];
        };
        break;
}

if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
