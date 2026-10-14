<?php
// Checks user/live_status.php: the versions the user pages poll change exactly when their data changes.
// Usage: php tests/live_updates.php            (runs every scenario in its own process)
//        php tests/live_updates.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['baseline', 'new_notification', 'mark_read', 'new_scan', 'map_change', 'emergency_change', 'other_users_ignored'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} live update check(s) failed.\n" : "All live update checks passed.\n");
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
$testPrefix = 'zzlive' . bin2hex(random_bytes(3));
$testHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
$insertUser = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES (?, ?, 'Live', 'Tester', ?, '0000000000', 'Test Department')");
$userIds = [];
foreach (['me', 'other'] as $who) {
    $username = "{$testPrefix}-{$who}";
    $email = "{$username}@example.test";
    $insertUser->bind_param('sss', $username, $testHash, $email);
    $insertUser->execute();
    $userIds[$who] = (int) $conn->insert_id;
}
$me = $userIds['me'];
$_SESSION['user'] = ['id' => $me, 'username' => "{$testPrefix}-me", 'first_name' => 'Live', 'last_name' => 'Tester'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/user/live_status.php';

/** One poll of the endpoint, as the browser would see it. */
function live_poll(): array
{
    global $conn; // the endpoint uses the shared connection
    ob_start();
    require __DIR__ . '/../user/live_status.php';
    return json_decode((string) ob_get_clean(), true) ?: [];
}

$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, $conn): void {
    while (ob_get_level() > 0) ob_end_clean();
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

$conn->query('DELETE FROM campus_emergency_state');
$before = live_poll();
switch ($scenario) {
    case 'baseline':
        $testCheck = static fn() => [($before['unread'] ?? null) === 0 && ($before['emergency']['active'] ?? null) === false && ($before['emergency']['version'] ?? '') === 'off'
            && isset($before['notificationsVersion'], $before['scansVersion'], $before['mapVersion']) && live_poll() == $before, 'answers JSON, and nothing changes between two polls when nothing happened'];
        break;
    case 'new_notification':
        notify_user($conn, $me, 'announcement', 'info', 'Live alert', 'Body');
        $after = live_poll();
        $testCheck = static fn() => [$after['unread'] === 1 && $after['notificationsVersion'] !== $before['notificationsVersion'] && $after['scansVersion'] === $before['scansVersion'], 'a new notification raises the unread count and the notifications version only'];
        break;
    case 'mark_read':
        notify_user($conn, $me, 'announcement', 'info', 'Read it', 'Body');
        $middle = live_poll();
        $conn->query("UPDATE user_notifications SET read_at = NOW() WHERE user_id = {$me}");
        $after = live_poll();
        $testCheck = static fn() => [$after['unread'] === 0 && $after['notificationsVersion'] !== $middle['notificationsVersion'], 'reading a notification changes the version, so other open pages refresh'];
        break;
    case 'new_scan':
        $card = strtoupper($testPrefix) . 'CARD';
        $stmt = $conn->prepare("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location) VALUES (?, ?, 'recognized', 'entry', 'Live Test Gate')");
        $stmt->bind_param('is', $me, $card);
        $stmt->execute();
        $after = live_poll();
        $testCheck = static fn() => [$after['scansVersion'] !== $before['scansVersion'] && $after['notificationsVersion'] === $before['notificationsVersion'], 'a new scan of my card changes the scans version (dashboard and history refresh)'];
        break;
    case 'map_change':
        $geometry = json_encode(['type' => 'Polygon', 'coordinates' => [[[121.0, 14.6], [121.001, 14.6], [121.001, 14.601], [121.0, 14.601], [121.0, 14.6]]]]);
        $stmt = $conn->prepare("INSERT INTO campus_hazard_zones (hazard_type, name, geometry_geojson) VALUES ('flood', ?, ?)");
        $name = "{$testPrefix} flood";
        $stmt->bind_param('ss', $name, $geometry);
        $stmt->execute();
        $after = live_poll();
        $testCheck = static fn() => [$after['mapVersion'] !== $before['mapVersion'], 'a new danger area changes the map version (campus map refreshes)'];
        break;
    case 'emergency_change':
        $adminName = "{$testPrefix}-admin";
        $insertAdmin = $conn->prepare('INSERT INTO admins (username, password_hash, must_change_password) VALUES (?, ?, 0)');
        $insertAdmin->bind_param('ss', $adminName, $testHash);
        $insertAdmin->execute();
        safety_set_emergency($conn, (int) $conn->insert_id, true, 'Live drill', false);
        $after = live_poll();
        $testCheck = static fn() => [$after['emergency']['active'] === true && $after['emergency']['message'] === 'Live drill' && $after['emergency']['version'] !== 'off', 'starting emergency mode is reported with its message (banner appears without a reload)'];
        break;
    case 'other_users_ignored':
        notify_user($conn, $userIds['other'], 'announcement', 'info', 'Not mine', 'Body');
        $after = live_poll();
        $testCheck = static fn() => [$after['unread'] === 0 && $after['notificationsVersion'] === $before['notificationsVersion'], "another user's notifications do not affect my status"];
        break;
}
