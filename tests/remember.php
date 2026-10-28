<?php
// Checks "Remember me" for the user portal: a remembered device signs back in without a session; tampered,
// expired, blocked or deleted ones don't; signing out forgets the device; a new password forgets the others;
// only a hash of the secret is stored. Staff get the same for a week, ended by turning the account off, a password
// change or reset, or lockdown. Rolled-back transaction; synthetic accounts only.
// Usage: php tests/remember.php            (runs every scenario in its own process)
//        php tests/remember.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['remembered_device_signs_in', 'tampered_refused', 'expired_refused', 'blocked_or_deleted_refused', 'sign_out_forgets', 'new_password_forgets_others', 'only_hash_stored', 'not_ticked_not_remembered',
    'staff_remembered_for_a_week', 'staff_refused_when_off_expired_or_locked_down', 'staff_sign_out_and_password_forget', 'staff_and_user_cookies_separate', 'staff_sign_in_page_offers_it'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} remember-me check(s) failed.\n" : "All remember-me checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzrem' . bin2hex(random_bytes(3));

$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, $conn): void {
    try {
        [$passed, $message] = $testCheck();
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage() . ' line ' . $error->getLine()];
    }
    $conn->rollback();
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});
$conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$prefix}', 'x', 'Zz', 'Remember', '{$prefix}@example.test', '0', 'BSIT')");
$userId = (int) $conn->insert_id;
/** A new visit with only the remember cookie (no session). */
$freshVisit = static function (string $cookie) use ($conn): ?array {
    $_SESSION = [];
    $_COOKIE = [REMEMBER_COOKIE => $cookie];
    remember_restore($conn);
    return current_user();
};

$conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-sec', 'x', 0, 'security', 1)");
$staffId = (int) $conn->insert_id;
/** A new visit with only the staff remember cookie (no session). */
$freshStaffVisit = static function (string $cookie) use ($conn): ?array {
    $_SESSION = [];
    $_COOKIE = [STAFF_REMEMBER_COOKIE => $cookie];
    staff_remember_restore($conn);
    return current_admin();
};

switch ($scenario) {
    case 'staff_remembered_for_a_week':
        $_SESSION['staff_remember_wanted'] = true;
        staff_remember_after_sign_in($conn, $staffId);
        $cookie = $_COOKIE[STAFF_REMEMBER_COOKIE];
        $row = $conn->query("SELECT TIMESTAMPDIFF(HOUR, NOW(), expires_at) AS h, validator_hash FROM admin_remember_tokens WHERE admin_id = {$staffId}")->fetch_assoc();
        $staff = $freshStaffVisit($cookie);
        $logged = (int) $conn->query("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE action = 'admin_login' AND entity_id = {$staffId} AND details LIKE '%remembered_device%'")->fetch_assoc()['n'];
        $testCheck = static fn() => [STAFF_REMEMBER_DAYS === 7 && $row && $row['h'] >= 167 && $row['h'] <= 168 && $row['validator_hash'] === hash('sha256', explode(':', $cookie)[1])
            && ($staff['id'] ?? 0) === $staffId && $staff['role'] === 'security' && $logged === 1,
            'a ticked staff sign-in is remembered for 7 days (hash only), signs back in with its role, and is audit-logged'];
        break;
    case 'staff_refused_when_off_expired_or_locked_down':
        staff_remember_issue($conn, $staffId);
        $cookie = $_COOKIE[STAFF_REMEMBER_COOKIE];
        $conn->query("UPDATE admins SET is_active = 0 WHERE id = {$staffId}");
        $off = $freshStaffVisit($cookie);
        $conn->query("UPDATE admins SET is_active = 1 WHERE id = {$staffId}");
        system_settings_save($conn, ['lockdown.staff_admins_only' => '1'], $staffId);
        $locked = $freshStaffVisit($cookie);
        system_settings_save($conn, ['lockdown.staff_admins_only' => '0'], $staffId);
        staff_remember_issue($conn, $staffId);
        $fresh = $_COOKIE[STAFF_REMEMBER_COOKIE];
        $conn->query("UPDATE admin_remember_tokens SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE admin_id = {$staffId}");
        $expired = $freshStaffVisit($fresh);
        $testCheck = static fn() => [$off === null && $locked === null && $expired === null && empty($_COOKIE[STAFF_REMEMBER_COOKIE]),
            'a turned-off account, lockdown (non-admins) or a week passing ends the remembered staff sign-in, and the cookie is removed'];
        break;
    case 'staff_sign_out_and_password_forget':
        staff_remember_issue($conn, $staffId);
        $signedOut = $_COOKIE[STAFF_REMEMBER_COOKIE];
        staff_remember_forget_current($conn);
        staff_remember_issue($conn, $staffId);
        $otherPc = $_COOKIE[STAFF_REMEMBER_COOKIE];
        staff_remember_issue($conn, $staffId);
        $thisPc = $_COOKIE[STAFF_REMEMBER_COOKIE];
        staff_remember_forget_all($conn, $staffId, true); // own password change on this PC
        $kept = $_COOKIE[STAFF_REMEMBER_COOKIE];
        $afterOwn = [$freshStaffVisit($otherPc), $freshStaffVisit($thisPc), $freshStaffVisit($kept)];
        $_COOKIE = [STAFF_REMEMBER_COOKIE => $kept];
        staff_remember_forget_all($conn, $staffId); // reset by an administrator, or turned off
        $left = (int) $conn->query("SELECT COUNT(*) AS n FROM admin_remember_tokens WHERE admin_id = {$staffId}")->fetch_assoc()['n'];
        $testCheck = static fn() => [$freshStaffVisit($signedOut) === null && $afterOwn[0] === null && $afterOwn[1] === null && ($afterOwn[2]['id'] ?? 0) === $staffId && $left === 0,
            'signing out forgets the PC; a new password signs out other PCs (this one stays); a reset or turning off forgets them all'];
        break;
    case 'staff_and_user_cookies_separate':
        staff_remember_issue($conn, $staffId);
        $staffCookie = $_COOKIE[STAFF_REMEMBER_COOKIE];
        remember_issue($conn, $userId);
        $userCookie = $_COOKIE[REMEMBER_COOKIE];
        $_SESSION = [];
        $_COOKIE = [REMEMBER_COOKIE => $staffCookie];
        remember_restore($conn);
        $staffAsUser = current_user();
        $asStaff = $freshStaffVisit($userCookie);
        $testCheck = static fn() => [STAFF_REMEMBER_COOKIE !== REMEMBER_COOKIE && $staffAsUser === null && $asStaff === null, 'a staff cookie never signs into the user portal, and a user cookie never into the staff console'];
        break;
    case 'staff_sign_in_page_offers_it':
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/login.php';
        ob_start();
        require __DIR__ . '/../admin/login.php';
        $html = (string) ob_get_clean();
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0) CampusPresenseStaff/1.1.0';
        ob_start();
        require __DIR__ . '/../admin/login.php';
        $inApp = (string) ob_get_clean();
        $testCheck = static fn() => [str_contains($html, 'name="remember_me"') && str_contains($html, 'Stay signed in for 7 days') && !str_contains($html, 'name="remember_me" type="checkbox" value="1" checked')
            && str_contains($inApp, 'name="remember_me" type="checkbox" value="1" checked'),
            'the staff sign-in offers "Remember me" (7 days), ticked by default in the Windows app'];
        break;
    case 'remembered_device_signs_in':
        remember_issue($conn, $userId);
        $user = $freshVisit($_COOKIE[REMEMBER_COOKIE]);
        $testCheck = static fn() => [($user['id'] ?? 0) === $userId && $user['username'] !== '', 'a remembered device is signed back in when the session is gone'];
        break;
    case 'tampered_refused':
        remember_issue($conn, $userId);
        [$selector, $validator] = explode(':', $_COOKIE[REMEMBER_COOKIE]);
        $wrong = $freshVisit($selector . ':' . str_repeat('0', 64));
        $garbage = $freshVisit('not-a-token');
        $testCheck = static fn() => [$wrong === null && $garbage === null, 'a changed or made-up cookie signs nobody in'];
        break;
    case 'expired_refused':
        remember_issue($conn, $userId);
        $cookie = $_COOKIE[REMEMBER_COOKIE];
        $conn->query("UPDATE user_remember_tokens SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE user_id = {$userId}");
        $testCheck = static fn() => [$freshVisit($cookie) === null, 'after ' . REMEMBER_DAYS . ' days the device must sign in again'];
        break;
    case 'blocked_or_deleted_refused':
        remember_issue($conn, $userId);
        $cookie = $_COOKIE[REMEMBER_COOKIE];
        $conn->query("UPDATE users SET is_banned = 1 WHERE id = {$userId}");
        $blocked = $freshVisit($cookie);
        $conn->query("UPDATE users SET is_banned = 0, deleted_at = NOW() WHERE id = {$userId}");
        $deleted = $freshVisit($cookie);
        $testCheck = static fn() => [$blocked === null && $deleted === null, 'blocked or deleted accounts are not signed back in'];
        break;
    case 'sign_out_forgets':
        remember_issue($conn, $userId);
        $cookie = $_COOKIE[REMEMBER_COOKIE];
        remember_forget_current($conn);
        $testCheck = static fn() => [$freshVisit($cookie) === null && empty($_COOKIE[REMEMBER_COOKIE]) === false || $freshVisit($cookie) === null, 'signing out forgets this device'];
        break;
    case 'new_password_forgets_others':
        remember_issue($conn, $userId);
        $otherPhone = $_COOKIE[REMEMBER_COOKIE];
        remember_issue($conn, $userId);
        $thisDevice = $_COOKIE[REMEMBER_COOKIE];
        remember_forget_all($conn, $userId);
        $kept = $_COOKIE[REMEMBER_COOKIE];
        $testCheck = static fn() => [$freshVisit($otherPhone) === null && $freshVisit($thisDevice) === null && ($freshVisit($kept)['id'] ?? 0) === $userId,
            'a new password signs out other remembered devices; the one changing it stays remembered'];
        break;
    case 'only_hash_stored':
        remember_issue($conn, $userId);
        [$selector, $validator] = explode(':', $_COOKIE[REMEMBER_COOKIE]);
        $row = $conn->query("SELECT validator_hash FROM user_remember_tokens WHERE selector = '{$selector}'")->fetch_assoc();
        $testCheck = static fn() => [$row && $row['validator_hash'] === hash('sha256', $validator) && $row['validator_hash'] !== $validator, 'the database keeps only a hash of the device secret'];
        break;
    case 'not_ticked_not_remembered':
        $_SESSION['remember_wanted'] = false;
        $_COOKIE = [];
        remember_after_sign_in($conn, $userId);
        $count = (int) $conn->query("SELECT COUNT(*) AS n FROM user_remember_tokens WHERE user_id = {$userId}")->fetch_assoc()['n'];
        $testCheck = static fn() => [$count === 0 && empty($_COOKIE[REMEMBER_COOKIE]), 'without the tick, nothing is remembered'];
        break;
}
