<?php
// Checks campus alert audiences and the admin page against synthetic users in a rolled-back transaction.
// No scenario submits a valid alert, so no email is ever sent.
// Usage: php tests/campus_alerts.php            (runs every scenario in its own process)
//        php tests/campus_alerts.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['custom_sex_and_needs', 'audience_rules', 'app_audience_rules', 'counts_match_recipients', 'deliver_in_app_and_email', 'render_page', 'invalid_type_rejected', 'missing_subject_keeps_draft',
    'custom_filters', 'custom_people', 'custom_counts_match', 'custom_deliver_and_history', 'custom_people_required', 'custom_endpoints', 'delete_alert_removes_notifications'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} campus alert check(s) failed.\n" : "All campus alert checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/campus_alerts.php';

$testPrefix = 'zz-alerttest-' . bin2hex(random_bytes(3));
$conn->begin_transaction();
// App code nests savepoints inside this instead of committing it (see db_begin()).
$GLOBALS['campus_db_outer_transaction'] = true;
$testHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
$insertAdmin = $conn->prepare('INSERT INTO admins (username, password_hash, must_change_password) VALUES (?, ?, 0)');
$testAdminName = $testPrefix . '-admin';
$insertAdmin->bind_param('ss', $testAdminName, $testHash);
$insertAdmin->execute();
$_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => $testAdminName, 'must_change_password' => 0];

// name => [role, opted in, banned, scans as [direction, minutes ago, days ago]]
$people = [
    'inside' => ['student', 1, 0, [['entry', 30, 0]]],
    'left' => ['student', 1, 0, [['entry', 120, 0], ['exit', 30, 0]]],
    'stale' => ['employee', 1, 0, [['entry', 30, 1]]],
    'staff' => ['employee', 1, 0, [['entry', 10, 0]]],
    'never' => ['student', 1, 0, []],
    'optout' => ['student', 0, 0, [['entry', 30, 0]]],
    'banned' => ['student', 1, 1, [['entry', 30, 0]]],
];
$insertUser = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role, receive_email_notifications, is_banned) VALUES (?, ?, 'Alert', 'Tester', ?, '0000000000', 'Test Department', ?, ?, ?)");
$insertScan = $conn->prepare("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (?, ?, 'recognized', ?, 'Test Gate', NOW() - INTERVAL ? DAY - INTERVAL ? MINUTE)");
$emails = [];
$userIds = [];
foreach ($people as $name => [$role, $optedIn, $banned, $scans]) {
    $username = $testPrefix . '-' . $name;
    $email = $username . '@example.test';
    $insertUser->bind_param('ssssii', $username, $testHash, $email, $role, $optedIn, $banned);
    $insertUser->execute();
    $userId = (int) $conn->insert_id;
    $emails[$name] = $email;
    $userIds[$name] = $userId;
    foreach ($scans as [$direction, $minutes, $days]) {
        $card = strtoupper($username);
        $insertScan->bind_param('issii', $userId, $card, $direction, $days, $minutes);
        $insertScan->execute();
    }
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

/** Which synthetic people an audience reaches, by short name. */
$reached = static function (string $role, string $location) use ($conn, $emails): array {
    $found = array_intersect($emails, alert_recipients($conn, $role, $location));
    $names = array_keys($found);
    sort($names);
    return $names;
};

/** Which synthetic people a custom audience reaches in the app, by short name. */
$customReached = static function (array $input) use ($conn, $userIds): array {
    $names = array_keys(array_intersect($userIds, alert_app_user_ids($conn, 'all', 'custom', alert_custom_parse($input))));
    sort($names);
    return $names;
};
/** Gives synthetic people a course and year level (a quote in a course name checks the SQL stays safe). */
$setCourses = static function () use ($conn, $userIds, $testPrefix): array {
    $courseA = $testPrefix . " O'Neil course";
    $courseB = $testPrefix . ' other course';
    foreach (['inside' => [$courseA, 3], 'left' => [$courseA, 1], 'staff' => [$courseB, null], 'banned' => [$courseA, 3]] as $name => [$course, $year]) {
        $stmt = $conn->prepare('UPDATE users SET department_course = ?, year_level = ? WHERE id = ?');
        $stmt->bind_param('sii', $course, $year, $userIds[$name]);
        $stmt->execute();
    }
    return [$courseA, $courseB];
};

$_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/announcements.php';
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];
$renderPage = false;

switch ($scenario) {
    case 'audience_rules':
        $expect = [
            ['all', 'all', ['inside', 'left', 'never', 'staff', 'stale']],
            ['all', 'on_campus', ['inside', 'staff']],
            ['all', 'off_campus', ['left', 'never', 'stale']],
            ['student', 'on_campus', ['inside']],
            ['employee', 'off_campus', ['stale']],
        ];
        $problems = [];
        foreach ($expect as [$role, $location, $names]) {
            $got = $reached($role, $location);
            if ($got !== $names) $problems[] = "{$role}/{$location}: got " . implode(',', $got);
        }
        $testCheck = static fn() => [!$problems, 'on/off campus and role rules (opted-out and banned users excluded)' . ($problems ? ' — ' . implode('; ', $problems) : '')];
        break;
    case 'app_audience_rules':
        $appNames = static function (string $role, string $location) use ($conn, $userIds): array {
            $names = array_keys(array_intersect($userIds, alert_app_user_ids($conn, $role, $location)));
            sort($names);
            return $names;
        };
        $allApp = $appNames('all', 'all');
        $onCampusApp = $appNames('all', 'on_campus');
        $testCheck = static fn() => [
            $allApp === ['inside', 'left', 'never', 'optout', 'staff', 'stale'] && $onCampusApp === ['inside', 'optout', 'staff'],
            'in-app audience includes people with email turned off but never banned users (got ' . implode(',', $allApp) . ' / ' . implode(',', $onCampusApp) . ')',
        ];
        break;
    case 'counts_match_recipients':
        $cells = alert_audience_counts($conn);
        $mismatches = [];
        foreach (array_keys(ALERT_ROLES) as $role) {
            foreach (array_keys(ALERT_LOCATIONS) as $location) {
                if ($location === 'custom') continue; // counted by alert_custom_counts (see custom_counts_match)
                $emailShown = alert_count_for($cells, $role, $location, 'email');
                $emailActual = count(alert_recipients($conn, $role, $location));
                $appShown = alert_count_for($cells, $role, $location, 'app');
                $appActual = count(alert_app_user_ids($conn, $role, $location));
                if ($emailShown !== $emailActual) $mismatches[] = "email {$role}/{$location}: shown {$emailShown}, would send {$emailActual}";
                if ($appShown !== $appActual) $mismatches[] = "app {$role}/{$location}: shown {$appShown}, would deliver {$appActual}";
            }
        }
        $testCheck = static fn() => [!$mismatches, 'in-app and email counts shown on the page equal the real recipient lists' . ($mismatches ? ' — ' . implode('; ', $mismatches) : '')];
        break;
    case 'deliver_in_app_and_email':
        // A fake sender records addresses instead of emailing anyone.
        $mailed = [];
        $fakeSender = static function (string $to, string $subject, string $body) use (&$mailed): bool {
            $mailed[] = ['to' => $to, 'subject' => $subject, 'footer' => str_contains($body, 'campus notifications are turned on')];
            return true;
        };
        $result = alert_deliver($conn, (int) $_SESSION['admin']['id'], 'emergency', 'all', 'on_campus', 'Evacuate the test hall', 'Leave now.', $fakeSender);
        $notified = [];
        $stmt = $conn->prepare("SELECT user_id, tone, title, read_at FROM user_notifications WHERE announcement_id = ?");
        $stmt->bind_param('i', $result['id']);
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) $notified[(int) $row['user_id']] = $row;
        $testCheck = static function () use ($notified, $userIds, $emails, $mailed, $result): array {
            $mailedTo = array_column($mailed, 'to');
            $syntheticMailed = array_values(array_intersect($emails, $mailedTo));
            sort($syntheticMailed);
            $expectedMailed = [$emails['inside'], $emails['staff']];
            sort($expectedMailed);
            $ok = isset($notified[$userIds['inside']], $notified[$userIds['staff']], $notified[$userIds['optout']])
                && !isset($notified[$userIds['banned']]) && !isset($notified[$userIds['left']])
                && $notified[$userIds['inside']]['tone'] === 'danger' && $notified[$userIds['inside']]['title'] === '[EMERGENCY] Evacuate the test hall'
                && $notified[$userIds['inside']]['read_at'] === null
                && $syntheticMailed === $expectedMailed && !in_array($emails['optout'], $mailedTo, true)
                && $mailed && $mailed[0]['subject'] === '[EMERGENCY] Evacuate the test hall' && $mailed[0]['footer']
                && $result['sent'] === count($mailed);
            return [$ok, 'alert reaches everyone on campus in the app, but emails only opted-in people'];
        };
        break;
    case 'render_page':
        $renderPage = true;
        $testCheck = static fn() => [str_contains($GLOBALS['testHtml'], 'id="alert-form"') && str_contains($GLOBALS['testHtml'], 'name="location_scope" value="on_campus"') && str_contains($GLOBALS['testHtml'], 'data-review-send') && str_contains($GLOBALS['testHtml'], 'id="alert-confirm"')
            && str_contains($GLOBALS['testHtml'], 'name="location_scope" value="custom"') && str_contains($GLOBALS['testHtml'], 'data-custom-panel') && str_contains($GLOBALS['testHtml'], 'data-people-find'), 'composer renders with location options (including Custom), preview and confirm step'];
        break;
    case 'invalid_type_rejected':
        $renderPage = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['alert_type' => 'spam', 'recipient_role' => 'all', 'location_scope' => 'all', 'title' => 'Test', 'message' => 'Test'];
        $testCheck = static function () use ($conn): array {
            $saved = (int) $conn->query("SELECT COUNT(*) AS c FROM campus_announcements WHERE title = 'Test' AND created_at >= NOW() - INTERVAL 1 MINUTE")->fetch_assoc()['c'];
            return [str_contains($_SESSION['flash']['error'] ?? '', 'Choose an alert type') && $saved === 0, 'unknown alert type is rejected without sending'];
        };
        break;
    case 'missing_subject_keeps_draft':
        $renderPage = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['alert_type' => 'emergency', 'recipient_role' => 'student', 'location_scope' => 'on_campus', 'title' => '', 'message' => 'Draft body to keep'];
        $testCheck = static fn() => [str_contains($_SESSION['flash']['error'] ?? '', 'subject') && ($_SESSION['alert_draft']['message'] ?? '') === 'Draft body to keep' && ($_SESSION['alert_draft']['location'] ?? '') === 'on_campus', 'validation error keeps the draft, including the audience'];
        break;
    case 'custom_filters':
        [$courseA, $courseB] = $setCourses();
        // A building the "inside" person's phone placed them in just now; "left" was placed there long ago.
        $conn->query("INSERT INTO campus_buildings (name, capacity, polygon_geojson) VALUES ('{$testPrefix} hall', 50, '{\"type\":\"Polygon\",\"coordinates\":[]}')");
        $buildingId = (int) $conn->insert_id;
        $conn->query("UPDATE users SET presence_building_id = {$buildingId}, presence_area_at = NOW() WHERE id = " . (int) $userIds['inside']);
        $conn->query("UPDATE users SET presence_building_id = {$buildingId}, presence_area_at = NOW() - INTERVAL 3 HOUR WHERE id = " . (int) $userIds['left']);
        // "staff" was placed in the building just now but has a newer exit tap: they left, so a building alert skips them.
        $conn->query("UPDATE users SET presence_building_id = {$buildingId}, presence_area_at = NOW() WHERE id = " . (int) $userIds['staff']);
        $conn->query("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (" . (int) $userIds['staff'] . ", 'ZZEXIT', 'recognized', 'exit', 'Test Gate', NOW())");
        $expect = [
            [['courses' => [$courseA]], ['inside', 'left']],
            [['courses' => [$courseA], 'years' => ['3']], ['inside']],
            [['courses' => [$courseA, $courseB], 'roles' => ['employee']], ['staff']],
            [['courses' => [$courseA], 'where' => 'on_campus'], ['inside']],
            [['courses' => [$courseA], 'where' => 'off_campus'], ['left']],
            [['building' => (string) $buildingId], ['inside']],
            [['courses' => ['no such course']], []],
        ];
        $problems = [];
        foreach ($expect as $index => [$input, $names]) {
            $got = $customReached($input + ['mode' => 'filters']);
            if ($got !== $names) $problems[] = "#{$index}: got " . implode(',', $got);
        }
        $testCheck = static fn() => [!$problems, 'custom filters (course, year, role, on/off campus, building) combine, skip banned users and handle quotes' . ($problems ? ' — ' . implode('; ', $problems) : '')];
        break;
    case 'custom_sex_and_needs':
        [$courseA] = $setCourses();
        $conn->query("UPDATE users SET sex = 'male' WHERE id = " . (int) $userIds['inside']);
        $conn->query("UPDATE users SET sex = 'female' WHERE id = " . (int) $userIds['left']);
        $conn->query("INSERT INTO user_accessibility (user_id, kind, code) VALUES (" . (int) $userIds['left'] . ", 'need', 'pwd'), (" . (int) $userIds['inside'] . ", 'need', 'prefer_not')");
        $base = ['mode' => 'filters', 'courses' => [$courseA]];
        $male = $customReached($base + ['sex' => ['male']]);
        $notGiven = $customReached($base + ['sex' => ['unspecified']]);
        $needAny = $customReached($base + ['needs' => ['any']]);
        $needPregnant = $customReached($base + ['needs' => ['pregnant']]);
        // Someone outside campus safety (here a Scanner account) can't filter by assistance needs: it is dropped.
        $_SESSION['admin']['role'] = 'scanner';
        $parsedForOthers = alert_custom_parse($base + ['needs' => ['any'], 'sex' => ['female']]);
        $_SESSION['admin']['role'] = 'admin';
        $label = alert_custom_label($conn, alert_custom_parse($base + ['sex' => ['female'], 'needs' => ['pwd']]));
        $testCheck = static fn() => [$male === ['inside'] && $notGiven === [] && $needAny === ['left'] && $needPregnant === [] && $parsedForOthers['needs'] === [] && $parsedForOthers['sex'] === ['female']
            && str_contains($label, 'female') && str_contains($label, 'needing assistance (PWD)'),
            'custom audiences filter by sex and assistance needs ("prefer not to say" is not a need), only for safety staff; got ' . json_encode([$male, $notGiven, $needAny, $needPregnant, $parsedForOthers['needs'], $label])];
        break;
    case 'custom_people':
        $picked = $customReached(['mode' => 'people', 'people' => [$userIds['inside'], $userIds['banned'], $userIds['never'], 'junk']]);
        $one = $customReached(['mode' => 'people', 'people' => [$userIds['stale']]]);
        $none = $customReached(['mode' => 'people', 'people' => []]);
        $testCheck = static fn() => [$picked === ['inside', 'never'] && $one === ['stale'] && $none === [], 'picked people get it (one person works; banned and junk ids are skipped; nobody picked means nobody) — got ' . implode(',', $picked) . ' / ' . implode(',', $one) . ' / ' . implode(',', $none)];
        break;
    case 'custom_counts_match':
        [$courseA] = $setCourses();
        $mismatches = [];
        foreach ([['mode' => 'filters', 'courses' => [$courseA]], ['mode' => 'filters', 'where' => 'on_campus', 'roles' => ['student']], ['mode' => 'people', 'people' => [$userIds['inside'], $userIds['optout']]]] as $index => $input) {
            $custom = alert_custom_parse($input);
            $counts = alert_custom_counts($conn, $custom);
            if ($counts['app'] !== count(alert_app_user_ids($conn, 'all', 'custom', $custom))) $mismatches[] = "app #{$index}";
            if ($counts['email'] !== count(alert_recipients($conn, 'all', 'custom', $custom))) $mismatches[] = "email #{$index}";
        }
        $testCheck = static fn() => [!$mismatches, 'custom counts shown on the page equal the real recipient lists' . ($mismatches ? ' — ' . implode(', ', $mismatches) : '')];
        break;
    case 'custom_deliver_and_history':
        $mailed = [];
        $fakeSender = static function (string $to) use (&$mailed): bool { $mailed[] = $to; return true; };
        $custom = alert_custom_parse(['mode' => 'people', 'people' => [$userIds['never']]]);
        $result = alert_deliver($conn, (int) $_SESSION['admin']['id'], 'announcement', 'student', 'custom', 'Just for you', 'Please visit the registrar.', $fakeSender, null, null, $custom);
        $notifiedIds = array_map('intval', array_column($conn->query('SELECT user_id FROM user_notifications WHERE announcement_id = ' . (int) $result['id'])->fetch_all(MYSQLI_ASSOC), 'user_id'));
        $saved = $conn->query('SELECT recipient_role, location_scope, audience_label, audience_custom FROM campus_announcements WHERE id = ' . (int) $result['id'])->fetch_assoc();
        $testCheck = static function () use ($notifiedIds, $userIds, $mailed, $emails, $saved, $result): array {
            $ok = $notifiedIds === [$userIds['never']] && $mailed === [$emails['never']] && $result['app'] === 1
                && $saved['recipient_role'] === 'all' && $saved['location_scope'] === 'custom' && $saved['audience_label'] === 'Alert Tester'
                && (json_decode((string) $saved['audience_custom'], true)['people'] ?? null) === [$userIds['never']];
            return [$ok, 'an alert to one picked person reaches only them, and the history keeps who it went to'];
        };
        break;
    case 'custom_people_required':
        $renderPage = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['alert_type' => 'announcement', 'recipient_role' => 'all', 'location_scope' => 'custom', 'custom' => ['mode' => 'people'], 'title' => 'Nobody picked', 'message' => 'Body'];
        $testCheck = static function () use ($conn): array {
            $saved = (int) $conn->query("SELECT COUNT(*) AS c FROM campus_announcements WHERE title = 'Nobody picked'")->fetch_assoc()['c'];
            return [str_contains($_SESSION['flash']['error'] ?? '', 'Pick at least one person') && $saved === 0 && ($_SESSION['alert_draft']['custom']['mode'] ?? '') === 'people', 'Custom "Pick people" with nobody picked is refused and the draft is kept'];
        };
        break;
    case 'custom_endpoints':
        $renderPage = true;
        [$courseA] = $setCourses();
        $_GET = ['custom_count' => '1', 'custom' => ['mode' => 'filters', 'courses' => [$courseA]]];
        $testCheck = static function () use ($conn, $testPrefix): array {
            $counts = json_decode(substr($GLOBALS['testHtml'], (int) strpos($GLOBALS['testHtml'], '{')), true);
            // People search is a separate request; run it the same way the page would.
            $like = '%' . $testPrefix . '%';
            $stmt = $conn->prepare("SELECT u.id FROM users u WHERE " . alert_active_where() . " AND u.username LIKE ?");
            $stmt->bind_param('s', $like);
            $stmt->execute();
            $people = alert_custom_people($conn, array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id'));
            $fields = $people ? array_keys($people[0]) : [];
            sort($fields);
            return [($counts['app'] ?? null) === 2 && count($people) === 6 && $fields === ['course', 'id', 'idNumber', 'name', 'role'],
                'custom count endpoint answers with channel counts; picked people show name, ID, role and course only (no location)'];
        };
        break;
    case 'delete_alert_removes_notifications':
        $renderPage = true;
        $conn->query("INSERT INTO campus_announcements (title, message, alert_type, app_count, created_at) VALUES ('{$testPrefix} delete me', 'Body', 'announcement', 1, NOW())");
        $alertId = (int) $conn->insert_id;
        $uid = (int) $userIds['inside'];
        $conn->query("INSERT INTO user_notifications (user_id, category, title, announcement_id, created_at) VALUES ({$uid}, 'announcement', 'Zz delete', {$alertId}, NOW())");
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'delete_alert', 'id' => (string) $alertId];
        $testCheck = static function () use ($conn, $alertId): array {
            $alert = (int) $conn->query("SELECT COUNT(*) AS c FROM campus_announcements WHERE id = {$alertId}")->fetch_assoc()['c'];
            $notif = (int) $conn->query("SELECT COUNT(*) AS c FROM user_notifications WHERE announcement_id = {$alertId}")->fetch_assoc()['c'];
            $logged = (int) $conn->query("SELECT COUNT(*) AS c FROM admin_audit_logs WHERE action = 'campus_alert_deleted' AND entity_id = {$alertId}")->fetch_assoc()['c'];
            return [$alert === 0 && $notif === 0 && $logged === 1 && str_contains($_SESSION['flash']['ok'] ?? '', 'deleted'),
                'deleting a sent alert removes it, clears its in-app notifications, and is written to the audit log'];
        };
        break;
}

if ($renderPage) {
    ob_start();
    require __DIR__ . '/../admin/announcements.php';
}
