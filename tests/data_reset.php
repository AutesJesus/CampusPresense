<?php
// Checks Backup & Restore's advanced database settings (password gate and data reset) and the lockdown switches, in a rolled-back
// transaction. Safety copies go to a temporary folder, so real ones are never touched.
// Usage: php tests/data_reset.php            (runs every scenario in its own process)
//        php tests/data_reset.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['locked_until_password', 'wrong_password_refused', 'unlock_opens_page', 'security_staff_refused', 'reset_needs_unlock', 'reset_needs_phrase',
    'reset_needs_password', 'reset_scans_only', 'reset_accounts_takes_their_data', 'expand_requirements', 'signin_defaults_unchanged',
    'lockdown_blocks_user_signin', 'lockdown_signs_users_out', 'lockdown_closes_registration', 'lockdown_staff_admins_only'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} data reset check(s) failed.\n" : "All data reset checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzadv' . bin2hex(random_bytes(3));
$safetyDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix;
$GLOBALS['backup_safety_dir'] = $safetyDir;
$password = 'Correct horse battery 42!';
$hash = password_hash($password, PASSWORD_DEFAULT);

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn, $safetyDir): void {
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
    foreach (glob($safetyDir . '/*') ?: [] as $file) @unlink($file);
    if (is_dir($safetyDir)) @rmdir($safetyDir);
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

$count = static fn(string $sql): int => (int) $conn->query($sql)->fetch_assoc()['n'];
$signInStaff = static function (string $role) use ($conn, $prefix, $hash): int {
    $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-{$role}', '{$hash}', 0, '{$role}', 1)");
    $id = (int) $conn->insert_id;
    $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-{$role}", 'role' => $role];
    return $id;
};
$unlock = static function (int $adminId): void { $_SESSION['data_reset_unlock'] = ['admin' => $adminId, 'until' => time() + 300]; };
$makeUser = static function (string $suffix) use ($conn, $prefix, $hash): int {
    $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, email_verified_at) VALUES ('{$prefix}{$suffix}', '{$hash}', 'Zz', 'User', '{$prefix}{$suffix}@example.test', '0', 'Test', NOW())");
    return (int) $conn->insert_id;
};
$post = static function (array $fields): void { $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $fields; };
$setting = static function (string $name, string $value) use ($conn): void {
    $stmt = $conn->prepare('INSERT INTO system_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
    $stmt->bind_param('ss', $name, $value);
    $stmt->execute();
    unset($GLOBALS['system_settings_cache']);
};
$page = 'admin/backup.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];

switch ($scenario) {
    case 'locked_until_password':
        $signInStaff('admin');
        $testCheck = static fn(string $html) => [str_contains($html, 'Advanced database settings') && str_contains($html, 'Enter your admin password') && str_contains($html, 'value="reset_unlock"') && !str_contains($html, 'name="action" value="reset"'),
            'advanced database settings ask for the admin password before showing the reset'];
        break;
    case 'wrong_password_refused':
        $signInStaff('admin');
        $post(['action' => 'reset_unlock', 'password' => 'not the password']);
        $testCheck = static fn() => [empty($_SESSION['data_reset_unlock']) && str_contains($_SESSION['flash']['error'] ?? '', 'not correct')
            && $count("SELECT COUNT(*) AS n FROM authentication_attempts WHERE account_type = 'data_reset' AND username = '{$prefix}-admin' AND succeeded = 0") === 1,
            'a wrong password keeps it locked and counts toward the sign-in pause'];
        break;
    case 'unlock_opens_page':
        $adminId = $signInStaff('admin');
        $post(['action' => 'reset_unlock', 'password' => $password]);
        $testCheck = static fn() => [($_SESSION['data_reset_unlock']['admin'] ?? 0) === $adminId && ($_SESSION['data_reset_unlock']['until'] ?? 0) > time() + 500
            && $count("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE admin_id = {$adminId} AND action = 'system_reset_unlocked'") === 1,
            'the right password opens it for 10 minutes and is recorded in the audit log'];
        break;
    case 'security_staff_refused':
        $signInStaff('security');
        $testCheck = static fn(string $html) => [!str_contains($html, 'Advanced database settings') && str_contains($_SESSION['flash']['error'] ?? '', "doesn't have access"), 'only Admins can open Backup & Restore and its reset'];
        break;
    case 'reset_needs_unlock':
        $signInStaff('admin');
        $makeUser('a');
        $post(['action' => 'reset', 'groups' => ['accounts'], 'confirm_text' => 'RESET', 'password' => $password]);
        $testCheck = static fn() => [$count("SELECT COUNT(*) AS n FROM users WHERE username = '{$prefix}a'") === 1 && str_contains($_SESSION['flash']['error'] ?? '', 'password again'),
            'nothing is reset without unlocking first'];
        break;
    case 'reset_needs_phrase':
        $unlock($signInStaff('admin'));
        $makeUser('a');
        $post(['action' => 'reset', 'groups' => ['accounts'], 'confirm_text' => 'yes', 'password' => $password]);
        $testCheck = static fn() => [$count("SELECT COUNT(*) AS n FROM users WHERE username = '{$prefix}a'") === 1 && str_contains($_SESSION['flash']['error'] ?? '', 'Type RESET'),
            'the reset needs RESET typed in'];
        break;
    case 'reset_needs_password':
        $unlock($signInStaff('admin'));
        $makeUser('a');
        $post(['action' => 'reset', 'groups' => ['accounts'], 'confirm_text' => 'reset', 'password' => 'wrong one']);
        $testCheck = static fn() => [$count("SELECT COUNT(*) AS n FROM users WHERE username = '{$prefix}a'") === 1 && str_contains($_SESSION['flash']['error'] ?? '', 'nothing was reset'),
            'the reset needs the password again (and a wrong one changes nothing)'];
        break;
    case 'reset_scans_only':
        $adminId = $signInStaff('admin');
        $unlock($adminId);
        $userId = $makeUser('a');
        $conn->query("INSERT INTO rfid_scans (user_id, rfid_number, result, direction) VALUES ({$userId}, 'ZZADV', 'recognized', 'entry')");
        $post(['action' => 'reset', 'groups' => ['scans'], 'confirm_text' => 'RESET', 'password' => $password]);
        $testCheck = static fn() => [$count('SELECT COUNT(*) AS n FROM rfid_scans') === 0 && $count("SELECT COUNT(*) AS n FROM users WHERE id = {$userId}") === 1
            && $count("SELECT COUNT(*) AS n FROM admins WHERE id = {$adminId}") === 1 && count(glob($safetyDir . '/before-reset-*.cpbackup') ?: []) === 1
            && $count("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE action = 'system_data_reset' AND admin_id = {$adminId}") === 1,
            'resetting only scans keeps accounts and admins, saves a safety copy first, and is audited'];
        break;
    case 'reset_accounts_takes_their_data':
        $adminId = $signInStaff('admin');
        $unlock($adminId);
        $userId = $makeUser('a');
        $conn->query("UPDATE admins SET linked_user_id = {$userId} WHERE id = {$adminId}");
        $conn->query("INSERT INTO rfid_scans (user_id, rfid_number, result, direction) VALUES ({$userId}, 'ZZADV', 'recognized', 'entry')");
        $conn->query("INSERT INTO usage_events (event, user_id) VALUES ('view.home', {$userId})");
        $conn->query("INSERT INTO emergency_hotlines (name, category, number) VALUES ('Zz hotline', 'police', '911')");
        $post(['action' => 'reset', 'groups' => ['accounts'], 'confirm_text' => 'RESET', 'password' => $password]);
        $testCheck = static fn() => [$count('SELECT COUNT(*) AS n FROM users') === 0 && $count('SELECT COUNT(*) AS n FROM rfid_scans') === 0 && $count('SELECT COUNT(*) AS n FROM usage_events') === 0
            && $count("SELECT COUNT(*) AS n FROM admins WHERE id = {$adminId} AND linked_user_id IS NULL") === 1 && $count("SELECT COUNT(*) AS n FROM emergency_hotlines WHERE name = 'Zz hotline'") === 1,
            'resetting accounts also clears their scans and feature use, unlinks staff, and leaves unticked data (hotlines) alone'];
        break;
    case 'expand_requirements':
        $page = null;
        $expanded = data_reset_expand(['accounts', 'bogus']);
        $testCheck = static fn() => [$expanded === ['scans', 'reports', 'usage', 'accounts'], 'choosing accounts adds their scans, reports and feature use; unknown names are ignored'];
        break;
    case 'signin_defaults_unchanged':
        $page = null;
        $conn->query('DELETE FROM system_settings');
        unset($GLOBALS['system_settings_cache']);
        $testCheck = static fn() => [auth_attempts_per_step($conn) === 5 && auth_cooldowns($conn) === [300, 900, 1800, 3600] && auth_captcha_after($conn) === 2
            && !lockdown_on($conn, 'lockdown.user_signin'), 'with nothing saved, sign-in protection works exactly as before'];
        break;
    case 'lockdown_blocks_user_signin':
        $setting('lockdown.user_signin', '1');
        $makeUser('a');
        $page = 'login.php';
        $post(['username' => "{$prefix}a", 'password' => $password]);
        $testCheck = static fn() => [empty($_SESSION['user']) && str_contains($_SESSION['flash']['error'] ?? '', 'paused'), 'with the lockdown on, students can\'t sign in'];
        break;
    case 'lockdown_signs_users_out':
        $setting('lockdown.user_signin', '1');
        $userId = $makeUser('a');
        $_SESSION['user'] = ['id' => $userId, 'username' => "{$prefix}a"];
        $page = 'user/dashboard.php';
        $testCheck = static fn() => [empty($_SESSION['user']), 'with the lockdown on, signed-in students are signed out'];
        break;
    case 'lockdown_closes_registration':
        $setting('lockdown.registration', '1');
        $page = 'register.php';
        $post(['username' => "{$prefix}new", 'password' => $password, 'cf-turnstile-response' => CAPTCHA_TEST_TOKEN]);
        $testCheck = static fn() => [$count("SELECT COUNT(*) AS n FROM users WHERE username = '{$prefix}new'") === 0 && str_contains($_SESSION['flash']['error'] ?? '', 'closed'),
            'with sign-ups closed, nobody can register'];
        break;
    case 'lockdown_staff_admins_only':
        $setting('lockdown.staff_admins_only', '1');
        $signInStaff('security');
        $page = 'admin/dashboard.php';
        $testCheck = static fn() => [empty($_SESSION['admin']) && str_contains($_SESSION['flash']['error'] ?? '', 'limited to Admins'), 'with "Admins only" on, Security staff are signed out'];
        break;
}
if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
