<?php
// Checks "Remember me" for the user portal: a remembered device signs back in without a session; tampered,
// expired, blocked or deleted ones don't; signing out forgets the device; a new password forgets the others;
// only a hash of the secret is stored. Rolled-back transaction; synthetic accounts only.
// Usage: php tests/remember.php            (runs every scenario in its own process)
//        php tests/remember.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['remembered_device_signs_in', 'tampered_refused', 'expired_refused', 'blocked_or_deleted_refused', 'sign_out_forgets', 'new_password_forgets_others', 'only_hash_stored', 'not_ticked_not_remembered'];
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

switch ($scenario) {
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
