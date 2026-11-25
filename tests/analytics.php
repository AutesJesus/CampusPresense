<?php
// Checks the Analytics page and its numbers in a rolled-back transaction. Synthetic data is placed in March 2001,
// so real records never mix into the period being checked.
// Usage: php tests/analytics.php            (runs every scenario in its own process)
//        php tests/analytics.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['summary_counts', 'visits_and_missing_exits', 'visits_include_temporary', 'small_groups_hidden', 'small_groups_merged', 'reader_repeat_taps', 'adoption_funnel',
    'alert_rates', 'feature_counts', 'track_rejects_unknown', 'usage_endpoint', 'usage_endpoint_rejects_page_views', 'page_open_counted_once',
    'range_parsing', 'admin_sees_page_without_names', 'security_needs_permission', 'csv_export', 'people_by_sex_and_needs', 'people_counts_temporary_visitors', 'geofence_counts'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} analytics check(s) failed.\n" : "All analytics checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzan' . bin2hex(random_bytes(3));
$conn->query('DELETE FROM role_permissions');
$range = ['range' => 'custom', 'from' => '2001-03-01', 'to' => '2001-03-31'];
$from = '2001-03-01 00:00:00';
$to = '2001-04-01 00:00:00';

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

/** A synthetic person created in January 2001 (names start with Zzname so tests can check they never appear). */
$makeUser = static function (string $suffix, array $fields = []) use ($conn, $prefix): int {
    $fields += ['department_course' => 'BS Testing', 'year_level' => 2, 'account_role' => 'student', 'email_verified_at' => null, 'rfid_number' => null, 'created_at' => '2001-01-15 09:00:00'];
    $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, year_level, account_role, email_verified_at, rfid_number, created_at)
        VALUES (?, 'x', 'Zzname', ?, ?, '0', ?, ?, ?, ?, ?, ?)");
    $username = $prefix . $suffix;
    $email = $username . '@example.test';
    $stmt->bind_param('ssssissss', $username, $suffix, $email, $fields['department_course'], $fields['year_level'], $fields['account_role'], $fields['email_verified_at'], $fields['rfid_number'], $fields['created_at']);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$scan = static function (?int $userId, string $at, string $direction = 'entry', string $result = 'recognized', string $reader = 'Zz Gate', ?float $ms = null, ?string $card = null) use ($conn, $prefix): void {
    $card ??= $userId ? 'ZZCARD' . $userId : 'ZZUNKNOWN';
    $stmt = $conn->prepare('INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at, processing_duration_ms) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $dir = $result === 'recognized' ? $direction : null;
    $stmt->bind_param('isssssd', $userId, $card, $result, $dir, $reader, $at, $ms);
    $stmt->execute();
};
$event = static function (string $name, int $userId, string $at) use ($conn): void {
    $stmt = $conn->prepare('INSERT INTO usage_events (event, user_id, created_at) VALUES (?, ?, ?)');
    $stmt->bind_param('sis', $name, $userId, $at);
    $stmt->execute();
};
$makeAdmin = static function (string $role) use ($conn, $prefix): int {
    $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-{$role}', 'x', 0, '{$role}', 1)");
    $id = (int) $conn->insert_id;
    $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-{$role}", 'role' => $role];
    return $id;
};
$page = null;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];

switch ($scenario) {
    case 'summary_counts':
        $a = $makeUser('a'); $b = $makeUser('b');
        $scan($a, '2001-03-05 08:00:00', 'entry', 'recognized', 'Zz Gate', 10.0);
        $scan($a, '2001-03-05 12:00:00', 'exit', 'recognized', 'Zz Gate', 20.0);
        $scan($b, '2001-03-06 09:00:00', 'entry', 'recognized', 'Zz Gate', 30.0);
        $scan(null, '2001-03-06 09:05:00', 'entry', 'unrecognized', 'Zz Gate', 40.0);
        $scan(null, '2001-03-06 09:06:00', 'entry', 'flagged', 'Zz Gate', 50.0);
        $scan($a, '2001-04-02 08:00:00'); // outside the period
        $s = analytics_summary($conn, $from, $to);
        $testCheck = static fn() => [$s['people'] === 2 && $s['taps'] === 5 && $s['recognized'] === 3 && $s['unrecognized'] === 1 && $s['flagged'] === 1
            && abs($s['scanMedianMs'] - 30.0) < .01 && $s['timedScans'] === 5, 'people, taps, results and the median save time are counted for the period only'];
        break;
    case 'visits_and_missing_exits':
        $a = $makeUser('a'); $b = $makeUser('b');
        $scan($a, '2001-03-05 08:00:00', 'entry');
        $scan($a, '2001-03-05 08:00:40', 'entry'); // repeat tap: ignored
        $scan($a, '2001-03-05 12:00:00', 'exit');
        $scan($b, '2001-03-05 09:00:00', 'entry'); // never scanned out
        $v = analytics_visits($conn, $from, $to);
        $testCheck = static fn() => [$v['visits'] === 1 && $v['missingExits'] === 1 && $v['entries'] === 2 && (int) $v['avgStay'] === 4 * 3600,
            'an entry and exit make a 4-hour visit, a repeat tap is ignored, and a day ending on an entry is a missing exit'];
        break;
    case 'visits_include_temporary':
        // A temporary user's entry and exit count as a visit, the same as a registered account.
        $reg = $makeUser('reg');
        $scan($reg, '2001-03-05 08:00:00', 'entry'); $scan($reg, '2001-03-05 10:00:00', 'exit');
        $tempCard = $prefix . 'TMP';
        $conn->query("INSERT INTO temporary_rfid_profiles (rfid_number, full_name, student_id, course, year_level, sex) VALUES ('{$tempCard}', 'Temp Person', '2026-T', 'BS Alpha', 2, 'female')");
        $tid = (int) $conn->insert_id;
        $conn->query("INSERT INTO rfid_scans (user_id, temporary_profile_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (NULL, {$tid}, '{$tempCard}', 'recognized', 'entry', 'Zz Gate', '2001-03-05 09:00:00')");
        $conn->query("INSERT INTO rfid_scans (user_id, temporary_profile_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (NULL, {$tid}, '{$tempCard}', 'recognized', 'exit', 'Zz Gate', '2001-03-05 11:30:00')");
        $v = analytics_visits($conn, $from, $to);
        $testCheck = static fn() => [$v['visits'] === 2 && $v['entries'] === 2,
            'a temporary user\'s entry and exit count as a visit in analytics, alongside registered accounts; got ' . json_encode(['visits' => $v['visits'], 'entries' => $v['entries']])];
        break;
    case 'people_counts_temporary_visitors':
        // Temporary users who came are counted in "came to campus" by sex, alongside account holders.
        $fem = $makeUser('fem'); $conn->query("UPDATE users SET sex = 'female' WHERE id = {$fem}");
        $scan($fem, '2001-03-05 08:00:00', 'entry');
        $tempCard = $prefix . 'TMPV';
        $conn->query("INSERT INTO temporary_rfid_profiles (rfid_number, full_name, student_id, course, sex) VALUES ('{$tempCard}', 'Temp Male', '2026-TM', 'BSIT', 'male')");
        $tvid = (int) $conn->insert_id;
        $conn->query("INSERT INTO rfid_scans (user_id, temporary_profile_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (NULL, {$tvid}, '{$tempCard}', 'recognized', 'entry', 'Zz Gate', '2001-03-05 09:00:00')");
        $people = analytics_people($conn, $from, $to, false);
        $v = $people['visitors'];
        $testCheck = static fn() => [$v['sex']['male'] === 1 && $v['sex']['female'] === 1 && $v['total'] === 2
            // The split keeps account holders and temporary users separate: 1 female account, 1 male temporary.
            && $v['accountSex']['female'] === 1 && $v['accountSex']['male'] === 0 && $v['accountTotal'] === 1
            && $v['tempSex']['male'] === 1 && $v['tempSex']['female'] === 0 && $v['tempTotal'] === 1,
            'temporary users who came are counted in "came to campus" by sex, split from account holders; got ' . json_encode(['sex' => $v['sex'], 'account' => $v['accountSex'], 'temp' => $v['tempSex']])];
        break;
    case 'geofence_counts':
        // A linked phone crosses the fence: two "inside" (entries) and one "outside" (exit) in the period.
        $a = $makeUser('a'); $b = $makeUser('b');
        $conn->query("INSERT INTO user_geo_events (user_id, inside, started_at, last_seen_at) VALUES
            ({$a}, 1, '2001-03-05 08:00:00', '2001-03-05 09:00:00'), ({$a}, 0, '2001-03-05 12:00:00', '2001-03-05 12:00:00'), ({$b}, 1, '2001-03-06 08:00:00', '2001-03-06 09:00:00'),
            ({$a}, 1, '2001-12-31 08:00:00', '2001-12-31 09:00:00')"); // last one is outside the period
        $g = analytics_geofence($conn, $from, $to);
        $testCheck = static fn() => [$g['entries'] === 2 && $g['exits'] === 1 && $g['people'] === 2 && $g['events'] === 3,
            'geofence entries, exits and distinct phones are counted within the period; got ' . json_encode($g)];
        break;
    case 'small_groups_hidden':
        foreach (range(1, 5) as $i) { $id = $makeUser("al{$i}", ['department_course' => 'BS Alpha']); $scan($id, '2001-03-05 08:00:00'); $scan($id, '2001-03-05 10:00:00', 'exit'); }
        foreach (['be1', 'be2', 'ga1'] as $s) { $id = $makeUser($s, ['department_course' => $s === 'ga1' ? 'BS Gamma' : 'BS Beta']); $scan($id, '2001-03-05 08:00:00'); $scan($id, '2001-03-05 09:00:00', 'exit'); }
        $groups = analytics_visits($conn, $from, $to)['byDepartment'];
        $names = array_column($groups['rows'], 'name');
        $testCheck = static fn() => [$names === ['BS Alpha'] && $groups['hiddenPeople'] === 3, 'a department with 5 people is shown; 3 people in smaller departments are hidden, not listed'];
        break;
    case 'small_groups_merged':
        foreach (range(1, 5) as $i) { $id = $makeUser("al{$i}", ['department_course' => 'BS Alpha']); $scan($id, '2001-03-05 08:00:00'); $scan($id, '2001-03-05 10:00:00', 'exit'); }
        foreach (['be1', 'be2', 'be3', 'ga1', 'ga2'] as $s) { $id = $makeUser($s, ['department_course' => str_starts_with($s, 'ga') ? 'BS Gamma' : 'BS Beta']); $scan($id, '2001-03-05 08:00:00'); $scan($id, '2001-03-05 09:00:00', 'exit'); }
        $rows = analytics_visits($conn, $from, $to)['byDepartment']['rows'];
        $testCheck = static fn() => [array_column($rows, 'name') === ['BS Alpha', 'Smaller groups'] && $rows[1]['people'] === 5 && !empty($rows[1]['merged']),
            'small departments are merged into "Smaller groups" once together they reach 5 people'];
        break;
    case 'reader_repeat_taps':
        $a = $makeUser('a');
        $scan($a, '2001-03-05 10:00:00', 'entry', 'recognized', 'Zz Gate A', 12.0);
        $scan($a, '2001-03-05 10:01:00', 'entry', 'recognized', 'Zz Gate A', 14.0); // repeat
        $scan($a, '2001-03-05 10:01:30', 'entry', 'recognized', 'Zz Gate B', 16.0); // other gate: not a repeat
        $scan($a, '2001-03-05 16:00:00', 'exit', 'recognized', 'Zz Gate A', 18.0);
        $readers = array_column(analytics_readers($conn, $from, $to), null, 'name');
        $testCheck = static fn() => [$readers['Zz Gate A']['taps'] === 3 && $readers['Zz Gate A']['repeats'] === 1 && $readers['Zz Gate B']['repeats'] === 0
            && abs($readers['Zz Gate A']['medianMs'] - 14.0) < .01, 'repeat taps are counted per gate and direction, with each gate\'s save time'];
        break;
    case 'people_by_sex_and_needs':
        $ids = [];
        foreach (range(1, 6) as $i) { $ids["f{$i}"] = $makeUser("f{$i}"); $conn->query("UPDATE users SET sex = 'female' WHERE id = " . $ids["f{$i}"]); }
        $ids['m1'] = $makeUser('m1'); $conn->query("UPDATE users SET sex = 'male' WHERE id = " . $ids['m1']);
        $ids['x1'] = $makeUser('x1');
        foreach (['f1', 'f2'] as $key) $conn->query('INSERT INTO user_accessibility (user_id, kind, code) VALUES (' . $ids[$key] . ", 'need', 'pwd'), (" . $ids[$key] . ", 'pwd', 'deaf')");
        $conn->query('INSERT INTO user_accessibility (user_id, kind, code) VALUES (' . $ids['m1'] . ", 'need', 'prefer_not')");
        foreach (['f1', 'f2', 'f3', 'm1'] as $key) { $scan($ids[$key], '2001-03-05 08:00:00'); $scan($ids[$key], '2001-03-05 10:00:00', 'exit'); }
        $people = analytics_people($conn, $from, $to, true);
        $plain = analytics_people($conn, $from, $to, false);
        $visits = analytics_visits($conn, $from, $to);
        $testCheck = static fn() => [$people['accounts']['sex'] === ['male' => 1, 'female' => 6, 'unspecified' => 1] && $people['visitors']['sex'] === ['male' => 1, 'female' => 3, 'unspecified' => 0]
            && $people['accounts']['anyNeed'] === 2 && $people['visitors']['needs']['pwd'] === 2 && $people['accounts']['pwd']['deaf'] === 2 && $people['accounts']['sexAnswered'] === 7
            && !isset($plain['accounts']['needs']) && analytics_small(2) === 'fewer than ' . ANALYTICS_MIN_GROUP && analytics_small(7) === '7'
            && $visits['bySex']['hiddenPeople'] === 4,
            'people are counted by sex and assistance ("prefer not to say" is no need; needs only when allowed; small groups hidden); got ' . json_encode([$people['accounts']['sex'], $people['visitors']['sex'], $people['accounts']['anyNeed'], $visits['bySex']])];
        break;
    case 'adoption_funnel':
        $a = $makeUser('a', ['email_verified_at' => '2001-01-16 00:00:00', 'rfid_number' => 'ZZRF1']);
        $b = $makeUser('b', ['email_verified_at' => '2001-01-16 00:00:00']);
        $makeUser('c', ['account_role' => 'employee']);
        $makeUser('later', ['created_at' => '2001-05-01 00:00:00']); // after the period
        $scan($a, '2001-03-05 08:00:00');
        $event('view.home', $b, '2001-03-10 10:00:00');
        // Two temporary cards: one tapped in, one never did; a third is already linked to an account and must not count.
        $conn->query("INSERT INTO temporary_rfid_profiles (rfid_number, full_name, created_at) VALUES ('ZZTMPA', 'Temp A', '2001-02-01 00:00:00'), ('ZZTMPB', 'Temp B', '2001-02-01 00:00:00'), ('ZZRF1', 'Already linked', '2001-02-01 00:00:00')");
        $tmpA = (int) $conn->query("SELECT id FROM temporary_rfid_profiles WHERE rfid_number = 'ZZTMPA'")->fetch_assoc()['id'];
        $conn->query("INSERT INTO rfid_scans (user_id, temporary_profile_id, rfid_number, result, direction, reader_location, scanned_at) VALUES (NULL, {$tmpA}, 'ZZTMPA', 'recognized', 'entry', 'Zz Gate', '2001-03-05 08:30:00')");
        $f = analytics_adoption($conn, $from, $to);
        $testCheck = static fn() => [$f['registered'] === 3 && $f['verified'] === 2 && $f['cardLinked'] === 1 && $f['tapped'] === 1 && $f['active'] === 1 && $f['employees'] === 1 && $f['beforePeriod'] === 3
            && $f['tempCards'] === 2 && $f['tempTapped'] === 1,
            'the funnel counts accounts as of the end of the period, plus temporary cards (linked ones excluded); got ' . json_encode(['tempCards' => $f['tempCards'], 'tempTapped' => $f['tempTapped']])];
        break;
    case 'alert_rates':
        $ids = [$makeUser('a'), $makeUser('b'), $makeUser('c'), $makeUser('d')];
        $conn->query("INSERT INTO campus_announcements (title, message, alert_type, app_count, recipient_count, sent_count, failed_count, created_at) VALUES ('Zz drill', 'Test', 'emergency', 4, 4, 3, 1, '2001-03-07 10:00:00')");
        $announcement = (int) $conn->insert_id;
        // a and b saw it after 2 and 6 minutes; a also clicked it after 10 minutes; c pressed "Mark all as read" only.
        $times = [["'2001-03-07 10:02:00'", "'2001-03-07 10:10:00'"], ["'2001-03-07 10:06:00'", 'NULL'], ['NULL', 'NULL'], ['NULL', 'NULL']];
        foreach ($ids as $i => $id) {
            [$seen, $opened] = $times[$i];
            $read = $i === 2 ? "'2001-03-07 11:00:00'" : $opened;
            $conn->query("INSERT INTO user_notifications (user_id, category, title, announcement_id, created_at, read_at, seen_at, opened_at) VALUES ({$id}, 'announcement', 'Zz', {$announcement}, '2001-03-07 10:00:00', {$read}, {$seen}, {$opened})");
        }
        $alerts = analytics_alerts($conn, $from, $to);
        $type = $alerts['types'][0] ?? [];
        $testCheck = static fn() => [($type['alert_type'] ?? '') === 'emergency' && $type['delivered'] === 4 && $type['seen'] === 2 && $type['opened'] === 1 && $type['sent'] === 3 && $type['failed'] === 1
            && (int) $alerts['medianSeenSeconds'] === 240 && (int) $alerts['medianOpenSeconds'] === 600,
            'alerts show how many were seen (2 of 4, median 4 minutes) and opened (1, after 10 minutes); "mark all as read" counts as neither'];
        break;
    case 'feature_counts':
        $a = $makeUser('a'); $b = $makeUser('b');
        $event('hotline.call', $a, '2001-03-05 10:00:00');
        $event('hotline.call', $a, '2001-03-06 10:00:00');
        $event('hotline.call', $b, '2001-03-06 11:00:00');
        $event('map.route', $b, '2001-03-06 11:00:00');
        $events = array_column(analytics_features($conn, $from, $to)['events'], null, 'event');
        $testCheck = static fn() => [$events['hotline.call']['uses'] === 3 && $events['hotline.call']['people'] === 2 && $events['map.route']['uses'] === 1 && $events['hotline.text']['uses'] === 0,
            'feature use shows uses and different people per feature'];
        break;
    case 'track_rejects_unknown':
        $a = $makeUser('a');
        $ok = analytics_track($conn, 'hotline.copy', $a);
        $bad = analytics_track($conn, 'drop table', $a);
        $count = (int) $conn->query("SELECT COUNT(*) AS n FROM usage_events WHERE user_id = {$a}")->fetch_assoc()['n'];
        $testCheck = static fn() => [$ok && !$bad && $count === 1, 'only known feature names are recorded'];
        break;
    case 'usage_endpoint':
        $a = $makeUser('a');
        $_SESSION['user'] = ['id' => $a, 'username' => $prefix . 'a'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['event' => 'hotline.text'];
        $page = 'user/usage.php';
        $testCheck = static fn() => [http_response_code() === 204 && (int) $conn->query("SELECT COUNT(*) AS n FROM usage_events WHERE user_id = {$a} AND event = 'hotline.text'")->fetch_assoc()['n'] === 1,
            'a signed-in user\'s button tap is recorded'];
        break;
    case 'usage_endpoint_rejects_page_views':
        $a = $makeUser('a');
        $_SESSION['user'] = ['id' => $a, 'username' => $prefix . 'a'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['event' => 'view.home'];
        $page = 'user/usage.php';
        $testCheck = static fn() => [http_response_code() === 400 && (int) $conn->query("SELECT COUNT(*) AS n FROM usage_events WHERE user_id = {$a}")->fetch_assoc()['n'] === 0,
            'page opens can\'t be faked through the button endpoint'];
        break;
    case 'page_open_counted_once':
        $a = $makeUser('a', ['email_verified_at' => '2001-01-16 00:00:00']);
        $_SESSION['user'] = ['id' => $a, 'username' => $prefix . 'a'];
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/user/hotlines.php';
        ob_start();
        (static function () use ($conn): void { require __DIR__ . '/../user/hotlines.php'; })();
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        (static function () use ($conn): void { require __DIR__ . '/../user/hotlines.php'; })();
        ob_end_clean();
        $testCheck = static fn() => [(int) $conn->query("SELECT COUNT(*) AS n FROM usage_events WHERE user_id = {$a} AND event = 'view.hotlines'")->fetch_assoc()['n'] === 1,
            'opening a portal page is counted once; background refreshes are not'];
        break;
    case 'range_parsing':
        $custom = analytics_range($conn, $range);
        $bad = analytics_range($conn, ['range' => 'custom', 'from' => '2001-03-31', 'to' => '2001-03-01']);
        $long = analytics_range($conn, ['range' => 'custom', 'from' => '2001-01-01', 'to' => '2001-06-30']);
        $seven = analytics_range($conn, ['range' => '7']);
        $testCheck = static fn() => [$custom['from'] === '2001-03-01 00:00:00' && $custom['to'] === '2001-04-01 00:00:00' && $custom['days'] === 31 && !$custom['weekly']
            && $bad['preset'] === '30' && $long['weekly'] && $seven['days'] === 7, 'periods: custom dates, a backwards range falls back to 30 days, long periods group by week'];
        break;
    case 'admin_sees_page_without_names':
        $makeAdmin('admin');
        foreach (range(1, 6) as $i) { $id = $makeUser("p{$i}", ['department_course' => 'BS Zztesting']); $scan($id, '2001-03-05 08:00:00'); $scan($id, '2001-03-05 11:00:00', 'exit'); }
        $_GET = $range;
        $page = 'admin/analytics.php';
        $testCheck = static function (string $html) use ($prefix): array {
            return [str_contains($html, 'id="an-overview"') && str_contains($html, 'id="an-features"') && str_contains($html, 'BS Zztesting') && str_contains($html, '3h 00m')
                && !str_contains($html, 'Zzname') && !str_contains($html, $prefix . 'p') && !str_contains($html, 'ZZCARD'),
                'the page shows the period\'s totals and groups, and never a student\'s name, username or card number'];
        };
        break;
    case 'security_needs_permission':
        $makeAdmin('security');
        $page = 'admin/analytics.php';
        $testCheck = static fn(string $html) => [!str_contains($html, 'id="an-overview"') && str_contains($_SESSION['flash']['error'] ?? '', "doesn't have access"),
            'Security staff can\'t open analytics until an admin allows it'];
        break;
    case 'csv_export':
        $adminId = $makeAdmin('admin');
        $id = $makeUser('a');
        $scan($id, '2001-03-05 08:00:00');
        $_GET = $range + ['export' => 'csv'];
        $page = 'admin/analytics.php';
        $testCheck = static function (string $html) use ($conn, $adminId, $prefix): array {
            $logged = (int) $conn->query("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE admin_id = {$adminId} AND action = 'analytics_exported'")->fetch_assoc()['n'];
            return [str_contains($html, 'Overview,"Different people on campus",count,1') && str_contains($html, 'Feature use') && !str_contains($html, 'Zzname') && !str_contains($html, $prefix . 'a') && $logged === 1,
                'the CSV export has the totals, no names, and is recorded in the audit log'];
        };
        break;
}
if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
