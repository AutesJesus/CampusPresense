<?php
// Checks the emergency reminder: emergency mode never ends by itself, but after an hour (and every hour after) staff who
// can run emergencies get a "still needed?" reminder in their bell; "Keep it on" hides it until the next hour (and is
// audited); staff without that permission don't get it; the staff banner says how long it has been on.
// Rolled-back transaction.
// Usage: php tests/emergency_reminder.php            (runs every scenario in its own process)
//        php tests/emergency_reminder.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['no_reminder_in_first_hour', 'reminder_after_an_hour', 'keep_it_on_hides_until_next_hour', 'security_gets_no_reminder', 'staff_banner_shows_duration', 'never_ends_by_itself'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} emergency reminder check(s) failed.\n" : "All emergency reminder checks passed.\n");
    exit($failed ? 1 : 0);
}
if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzrem' . bin2hex(random_bytes(3));

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn): void {
    while (ob_get_level() > 0) $testHtml .= (string) ob_get_clean();
    try {
        [$passed, $message] = $testCheck($testHtml);
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage() . ' line ' . $error->getLine()];
    }
    $conn->rollback();
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

$signInStaff = static function (string $role) use ($conn, $prefix): int {
    $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-{$role}', 'x', 0, '{$role}', 1)");
    $id = (int) $conn->insert_id;
    $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-{$role}", 'role' => $role];
    return $id;
};
// Emergency mode on, started this many minutes ago.
$emergencyFor = static fn(int $minutes) => $conn->query("INSERT INTO campus_emergency_state (id, is_active, message, started_at) VALUES (1, 1, 'Test emergency', NOW() - INTERVAL {$minutes} MINUTE)
    ON DUPLICATE KEY UPDATE is_active = 1, message = VALUES(message), started_at = VALUES(started_at)");
$reminderItem = static fn(int $adminId) => array_values(array_filter(admin_notification_items($conn, $adminId), static fn($i) => $i['type'] === 'emergency_reminder'))[0] ?? null;

switch ($scenario) {
    case 'no_reminder_in_first_hour':
        $id = $signInStaff('drrm');
        $emergencyFor(40);
        $testCheck = static fn() => [admin_notification_counts($conn, $id)['emergency'] === 0 && $reminderItem($id) === null, 'no reminder during the first hour'];
        break;
    case 'reminder_after_an_hour':
        $id = $signInStaff('drrm');
        $emergencyFor(75);
        $testCheck = static function () use ($conn, $id, $reminderItem): array {
            $item = $reminderItem($id);
            $first = admin_notification_items($conn, $id)[0] ?? null;
            return [admin_notification_counts($conn, $id)['emergency'] === 1 && $item && str_contains($item['title'], '1 h 15 min') && $first && $first['type'] === 'emergency_reminder'
                && str_contains(render_notification_items([$item], 'admin'), 'Keep it on'),
                'after an hour, DRRM gets "Emergency mode has been on for 1 h 15 min", first in the bell, with Keep it on / End'];
        };
        break;
    case 'keep_it_on_hides_until_next_hour':
        $id = $signInStaff('admin');
        $emergencyFor(70);
        $reminder = emergency_reminder($conn);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $_POST = ['action' => 'dismiss', 'notification_type' => 'emergency_reminder', 'entity_id' => (string) $reminder['id']];
        $testCheck = static function () use ($conn, $id, $emergencyFor): array {
            $hidden = admin_notification_counts($conn, $id)['emergency'] === 0;
            $audited = (int) $conn->query("SELECT COUNT(*) FROM admin_audit_logs WHERE admin_id = {$id} AND action = 'campus_emergency_kept'")->fetch_row()[0] === 1;
            $stillOn = safety_emergency($conn)['active'];
            // The same emergency an hour later: the next reminder is due.
            $conn->query('UPDATE campus_emergency_state SET started_at = started_at - INTERVAL 60 MINUTE WHERE id = 1');
            $back = admin_notification_counts($conn, $id)['emergency'] === 1;
            return [$hidden && $audited && $stillOn && $back, 'Keep it on hides the reminder until the next hour (emergency stays on, audited), then it comes back'];
        };
        ob_start();
        require __DIR__ . '/../admin/notification_action.php';
        break;
    case 'security_gets_no_reminder':
        $id = $signInStaff('security');
        $emergencyFor(130);
        $testCheck = static fn() => [admin_notification_counts($conn, $id)['emergency'] === 0 && $reminderItem($id) === null, 'staff who can\'t run emergencies (Security) get no reminder'];
        break;
    case 'staff_banner_shows_duration':
        $signInStaff('drrm');
        $emergencyFor(95);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/occupancy.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'Emergency mode is on · 1 h 35 min') && str_contains($html, 'Still needed?') && str_contains($html, 'Keep or end'),
            'the staff banner says how long it has been on and asks if it is still needed'];
        ob_start();
        require __DIR__ . '/../admin/occupancy.php';
        break;
    case 'never_ends_by_itself':
        $signInStaff('drrm');
        $emergencyFor(60 * 30);
        $testCheck = static fn() => [safety_emergency($conn)['active'] === true && emergency_reminder($conn) !== null, 'even after 30 hours emergency mode is still on (only a person ends it); the reminder keeps coming'];
        break;
}
