<?php
// Checks sign-in protection (cooldowns after wrong passwords) in a rolled-back transaction.
// Usage: php tests/login_security.php            (runs every scenario in its own process)
//        php tests/login_security.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['warning_before_pause', 'fifth_wrong_attempt_pauses', 'paused_even_with_right_password', 'pause_ends', 'pauses_grow', 'many_addresses_pause_account',
    'one_address_many_accounts_paused', 'right_password_clears_failures', 'staff_pause_audited', 'reset_requests_limited', 'countdown_shown'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} sign-in protection check(s) failed.\n" : "All sign-in protection checks passed.\n");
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
$prefix = 'zzsec' . bin2hex(random_bytes(3));
$_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(2, 250);
$password = 'Correct horse battery 42!';
$hash = password_hash($password, PASSWORD_DEFAULT);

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

/** Records $count failed tries for $username, $secondsAgo seconds ago, from $ip (default: this test's address). */
$fail = static function (string $type, string $username, int $count, int $secondsAgo = 0, ?string $ip = null) use ($conn): void {
    $ip ??= $_SERVER['REMOTE_ADDR'];
    $stmt = $conn->prepare('INSERT INTO authentication_attempts (account_type, username, ip_address, succeeded, attempted_at) VALUES (?, ?, ?, 0, NOW() - INTERVAL ? SECOND)');
    for ($i = 0; $i < $count; $i++) {
        $stmt->bind_param('sssi', $type, $username, $ip, $secondsAgo);
        $stmt->execute();
    }
};
$makeUser = static function () use ($conn, $prefix, $hash): void {
    $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, email_verified_at) VALUES ('{$prefix}', '{$hash}', 'Sec', 'Test', '{$prefix}@example.test', '0', 'Test', NOW())");
};
$loginPost = static function (string $pass) use ($prefix): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['username' => $prefix, 'password' => $pass, 'cf-turnstile-response' => CAPTCHA_TEST_TOKEN];
};
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];
$page = 'login.php';

switch ($scenario) {
    case 'warning_before_pause':
        $makeUser();
        $fail('user', $prefix, 2);
        $loginPost('wrong password here');
        $testCheck = static fn() => [str_contains($_SESSION['flash']['error'] ?? '', 'Invalid username or password. 2 attempts left before a 5-minute pause.'), 'the third wrong try warns how many are left before a pause'];
        break;
    case 'fifth_wrong_attempt_pauses':
        $makeUser();
        $fail('user', $prefix, 4);
        $loginPost('wrong password here');
        $testCheck = static fn() => [str_contains($_SESSION['flash']['error'] ?? '', 'paused') && str_contains($_SESSION['flash']['error'] ?? '', 'Try again in 5 minutes') && auth_lock_remaining('user') > 280,
            'the fifth wrong try starts a 5-minute pause'];
        break;
    case 'paused_even_with_right_password':
        $makeUser();
        $fail('user', $prefix, 5);
        $loginPost($password);
        $testCheck = static fn() => [empty($_SESSION['user']) && str_contains($_SESSION['flash']['error'] ?? '', 'paused'), 'during a pause even the right password is refused'];
        break;
    case 'pause_ends':
        $makeUser();
        $fail('user', $prefix, 5, 6 * 60);
        $loginPost($password);
        $testCheck = static fn() => [($_SESSION['user']['username'] ?? '') === $prefix, 'after the pause the right password works again'];
        break;
    case 'pauses_grow':
        $fail('user', $prefix, 10);
        $page = null;
        $testCheck = static function () use ($conn, $prefix): array {
            $status = auth_guard_status($conn, 'user', $prefix);
            return [$status['locked'] && $status['retryAfter'] > 880 && $status['retryAfter'] <= 900, 'the second pause is longer (15 minutes)'];
        };
        break;
    case 'many_addresses_pause_account':
        // 3 failures each from 5 other networks: no single address reached 5, but the account did reach 15.
        foreach (range(1, 5) as $n) $fail('user', $prefix, 3, 0, "198.51.100.{$n}");
        $page = null;
        $testCheck = static function () use ($conn, $prefix): array {
            $status = auth_guard_status($conn, 'user', $prefix);
            return [$status['locked'] && $status['reason'] === 'account', 'guessing one account from many networks pauses that account'];
        };
        break;
    case 'one_address_many_accounts_paused':
        foreach (range(1, 20) as $n) $fail('user', "{$prefix}-{$n}", 1);
        $page = null;
        $testCheck = static function () use ($conn, $prefix): array {
            $status = auth_guard_status($conn, 'user', "{$prefix}-fresh");
            return [$status['locked'] && $status['reason'] === 'address', 'one network trying many accounts is paused, even for an account it has not tried'];
        };
        break;
    case 'right_password_clears_failures':
        $makeUser();
        $fail('user', $prefix, 3);
        $loginPost($password);
        $testCheck = static fn() => [($_SESSION['user']['username'] ?? '') === $prefix && auth_guard_status($conn, 'user', $prefix)['failures'] === 0, 'signing in clears earlier wrong tries'];
        break;
    case 'staff_pause_audited':
        $conn->query("INSERT INTO admins (username, role, is_active, password_hash, must_change_password) VALUES ('{$prefix}', 'security', 1, '{$hash}', 0)");
        $fail('admin', $prefix, 4);
        $page = 'admin/login.php';
        $loginPost('wrong password here');
        $testCheck = static fn() => [str_contains($_SESSION['flash']['error'] ?? '', 'paused')
            && (int) $conn->query("SELECT COUNT(*) AS c FROM admin_audit_logs WHERE action = 'admin_login_locked' AND details LIKE '%{$prefix}%'")->fetch_assoc()['c'] === 1,
            'a staff sign-in pause starts and is recorded in the audit log'];
        break;
    case 'reset_requests_limited':
        $makeUser();
        $fail('reset', "{$prefix}@example.test", 5);
        $page = 'forgot_password.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['email' => "{$prefix}@example.test", 'cf-turnstile-response' => CAPTCHA_TEST_TOKEN];
        $testCheck = static fn() => [empty($GLOBALS['campus_mail_outbox']) && str_contains($_SESSION['flash']['ok'] ?? '', 'If that email belongs'),
            'too many reset requests send nothing, with the same neutral reply'];
        break;
    case 'countdown_shown':
        $_SESSION['auth_lock_until']['user'] = time() + 125;
        $testCheck = static fn(string $html) => [str_contains($html, 'data-lock-seconds="12') && str_contains($html, 'Sign-in paused') && str_contains($html, '2:0'), 'the sign-in page shows a countdown during a pause'];
        break;
}

if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
