<?php
// Checks Analytics V2 metrics in a rolled-back transaction. Synthetic data lives in March 2001 so real records never mix in.
// Usage: php tests/analytics_v2.php            (runs every scenario in its own process)
//        php tests/analytics_v2.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['peak_occupancy', 'regulars_bucketed', 'temp_conversion', 'includes_temporary_in_presence', 'renders_for_admin'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} analytics V2 check(s) failed.\n" : "All analytics V2 checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzv2' . bin2hex(random_bytes(3));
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

$makeUser = static function (string $suffix, array $fields = []) use ($conn, $prefix): int {
    $fields += ['rfid_number' => null, 'created_at' => '2001-01-15 09:00:00'];
    $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, year_level, account_role, rfid_number, created_at)
        VALUES (?, 'x', 'Zzname', ?, ?, '0', 'BS Testing', 2, 'student', ?, ?)");
    $username = $prefix . $suffix;
    $email = $username . '@example.test';
    $stmt->bind_param('sssss', $username, $suffix, $email, $fields['rfid_number'], $fields['created_at']);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$scan = static function (?int $userId, string $at, string $direction = 'entry', ?string $card = null) use ($conn): void {
    $card ??= $userId ? 'ZZCARD' . $userId : 'ZZUNKNOWN';
    $stmt = $conn->prepare("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at, source) VALUES (?, ?, 'recognized', ?, 'Zz Gate', ?, 'card')");
    $stmt->bind_param('isss', $userId, $card, $direction, $at);
    $stmt->execute();
};
$tempProfile = static function (string $card, string $createdAt = '2001-02-01 00:00:00') use ($conn): int {
    $stmt = $conn->prepare("INSERT INTO temporary_rfid_profiles (rfid_number, full_name, created_at) VALUES (?, 'Zz Temp', ?)");
    $stmt->bind_param('ss', $card, $createdAt);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$tempScan = static function (int $tempId, string $card, string $at, string $direction = 'entry') use ($conn): void {
    $stmt = $conn->prepare("INSERT INTO rfid_scans (user_id, temporary_profile_id, rfid_number, result, direction, reader_location, scanned_at, source) VALUES (NULL, ?, ?, 'recognized', ?, 'Zz Gate', ?, 'card')");
    $stmt->bind_param('isss', $tempId, $card, $direction, $at);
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

switch ($scenario) {
    case 'peak_occupancy':
        // One day: inside climbs to 3 (A,B,D) before anyone else leaves, so the peak is 3, not the 4 who came.
        $a = $makeUser('a'); $b = $makeUser('b'); $c = $makeUser('c'); $d = $makeUser('d');
        $scan($a, '2001-03-05 08:00:00', 'entry');
        $scan($b, '2001-03-05 08:10:00', 'entry');
        $scan($a, '2001-03-05 08:20:00', 'exit');
        $scan($c, '2001-03-05 08:30:00', 'entry');
        $scan($d, '2001-03-05 08:40:00', 'entry'); // inside now A? no (left), so B,C,D = 3
        $scan($b, '2001-03-05 08:50:00', 'exit');
        // A quieter later day with a peak of 1.
        $scan($a, '2001-03-06 09:00:00', 'entry');
        $scan($a, '2001-03-06 17:00:00', 'exit');
        $peak = analytics_v2_peak($conn, $from, $to);
        $testCheck = static fn() => [$peak['peak'] === 3 && $peak['peakDate'] === '2001-03-05' && count($peak['series']) === 2
            && $peak['series'][1]['peak'] === 1,
            'peak occupancy is the most inside at once (3), not the 4 who came; got ' . json_encode($peak)];
        break;
    case 'regulars_bucketed':
        // P1 comes 3 days, P2 comes 1 day (one-time), P3 comes 5 days.
        $p1 = $makeUser('p1'); $p2 = $makeUser('p2'); $p3 = $makeUser('p3');
        foreach (['03', '04', '05'] as $d) $scan($p1, "2001-03-{$d} 08:00:00", 'entry');
        $scan($p2, '2001-03-10 08:00:00', 'entry');
        foreach (['11', '12', '13', '14', '15'] as $d) $scan($p3, "2001-03-{$d} 08:00:00", 'entry');
        $r = analytics_v2_regulars($conn, $from, $to);
        $counts = array_column($r['buckets'], 'count');
        $testCheck = static fn() => [$counts === [1, 1, 1, 0] && $r['people'] === 3 && $r['oneTime'] === 1 && $r['regulars'] === 2 && (int) $r['medianDays'] === 3,
            'visit frequency is bucketed by distinct days; one-time and regulars counted; got ' . json_encode(['buckets' => $counts, 'oneTime' => $r['oneTime'], 'regulars' => $r['regulars'], 'median' => $r['medianDays']])];
        break;
    case 'temp_conversion':
        // X: linked to a registered account (converted). Y: temporary, tapped, not linked. Z: temporary, never tapped.
        $makeUser('x', ['rfid_number' => 'ZZTMPX']);
        $tempProfile('ZZTMPX', '2001-02-01 00:00:00');
        $y = $tempProfile('ZZTMPY', '2001-02-02 00:00:00');
        $tempScan($y, 'ZZTMPY', '2001-03-05 08:00:00', 'entry');
        $tempProfile('ZZTMPZ', '2001-02-03 00:00:00');
        $c = analytics_v2_conversion($conn, $to);
        $testCheck = static fn() => [$c['total'] === 3 && $c['converted'] === 1 && $c['pending'] === 2 && $c['tapped'] === 1 && abs($c['rate'] - 1 / 3) < 0.001,
            'temporary → registered conversion counts linked cards and separates tapped vs never tapped; got ' . json_encode($c)];
        break;
    case 'includes_temporary_in_presence':
        // A temporary user and an account holder are both inside at once: peak should be 2.
        $acc = $makeUser('acc');
        $t = $tempProfile('ZZTMPT', '2001-02-01 00:00:00');
        $scan($acc, '2001-03-05 08:00:00', 'entry');
        $tempScan($t, 'ZZTMPT', '2001-03-05 08:05:00', 'entry');
        $peak = analytics_v2_peak($conn, $from, $to);
        $reg = analytics_v2_regulars($conn, $from, $to);
        $testCheck = static fn() => [$peak['peak'] === 2 && $reg['people'] === 2,
            'temporary users are counted alongside account holders in presence metrics; got ' . json_encode(['peak' => $peak['peak'], 'people' => $reg['people']])];
        break;
    case 'renders_for_admin':
        $conn->query('DELETE FROM role_permissions'); // admin role bypasses; make sure no stale rows block it
        $makeAdmin('admin');
        $u = $makeUser('p1', ['rfid_number' => 'ZZLINKED']);
        $scan($u, '2001-03-05 08:00:00', 'entry');
        $scan($u, '2001-03-05 12:00:00', 'exit');
        $t = $tempProfile('ZZLINKED', '2001-02-01 00:00:00'); // became an account later
        $t2 = $tempProfile('ZZOPEN', '2001-02-02 00:00:00');
        $tempScan($t2, 'ZZOPEN', '2001-03-05 09:00:00', 'entry');
        $_GET = ['range' => 'custom', 'from' => '2001-03-01', 'to' => '2001-03-31'];
        $page = 'admin/analytics_v2.php';
        $testCheck = static function (string $html) use ($prefix): array {
            return [str_contains($html, 'Analytics V2') && str_contains($html, 'Peak occupancy per day') && str_contains($html, 'Temporary') && str_contains($html, 'How often people come')
                && !str_contains($html, 'Zzname') && !str_contains($html, $prefix . 'p') && !str_contains($html, 'ZZLINKED') && !str_contains($html, 'ZZOPEN'),
                'the V2 page renders its sections with no student name or card number'];
        };
        break;
}
if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
