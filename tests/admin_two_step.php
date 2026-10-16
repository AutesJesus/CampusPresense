<?php
// Checks staff two-step sign-in (an emailed code after the password): turning it on (proved with a code) and off
// (needs the password), signing in with it, wrong codes, and "required for all staff".
// Rolled-back transaction; command-line runs never send real email (it goes to an outbox).
// Usage: php tests/admin_two_step.php            (runs every scenario in its own process)
//        php tests/admin_two_step.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['login_without_two_step', 'login_with_two_step_sends_code', 'right_code_signs_in', 'wrong_code_refused', 'required_for_all_staff',
    'required_skips_accounts_without_email', 'turn_on_needs_password', 'turn_on_sends_code', 'confirm_code_turns_on', 'turn_off_needs_password', 'only_admins_require_for_all'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} two-step check(s) failed.\n" : "All two-step sign-in checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zz2fa' . bin2hex(random_bytes(3));
$password = 'Staff password long 123';

$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, $conn): void {
    while (ob_get_level() > 0) $GLOBALS['zz_out'] = ($GLOBALS['zz_out'] ?? '') . (string) ob_get_clean();
    try {
        [$passed, $message] = $testCheck();
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage() . ' line ' . $error->getLine()];
    }
    $conn->rollback();
    if (!$passed) $message .= ' | flash: ' . json_encode($_SESSION['flash'] ?? null) . ' | out: ' . substr(trim(strip_tags($GLOBALS['zz_out'] ?? '')), 0, 200);
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

if (!campus_mail_ready()) {
    // Two-step sign-in needs email settings; CI sets dummy ones (the CLI only captures mail).
    $testCheck = static fn() => [true, 'skipped: email is not configured here'];
    exit;
}

$makeAdmin = static function (bool $twoStep = false, string $role = 'admin', bool $withEmail = true) use ($conn, $prefix, $password): int {
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $conn->prepare('INSERT INTO admins (username, password_hash, must_change_password, role, is_active, first_name, last_name, email, email_2fa_enabled) VALUES (?, ?, 0, ?, 1, \'Zz\', \'Admin\', ?, ?)');
    $username = "{$prefix}-admin";
    $email = $withEmail ? "{$prefix}-admin@example.test" : null;
    $on = $twoStep ? 1 : 0;
    $stmt->bind_param('ssssi', $username, $hash, $role, $email, $on);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$codeFromMail = static fn(): string => preg_match('/code is (\d{6})/', $GLOBALS['campus_mail_outbox'][count($GLOBALS['campus_mail_outbox'] ?? []) - 1]['body'] ?? '', $m) ? $m[1] : '';
$loginPost = static fn() => $_POST = ['_csrf' => csrf_token(), 'username' => "{$prefix}-admin", 'password' => $password];
$twoStepOf = static fn(int $id): int => (int) $conn->query("SELECT email_2fa_enabled FROM admins WHERE id = {$id}")->fetch_row()[0];
$page = null;

switch ($scenario) {
    case 'login_without_two_step':
        $id = $makeAdmin(false);
        $loginPost();
        $testCheck = static fn() => [(int) ($_SESSION['admin']['id'] ?? 0) === $id && empty($GLOBALS['campus_mail_outbox']), 'without two-step, the right password signs in and no code is sent'];
        $page = 'admin/login.php';
        break;
    case 'login_with_two_step_sends_code':
        $id = $makeAdmin(true);
        $loginPost();
        $testCheck = static function () use ($id, $prefix, $codeFromMail): array {
            $mail = $GLOBALS['campus_mail_outbox'][0] ?? null;
            return [empty($_SESSION['admin']) && (int) ($_SESSION['pending_admin_id'] ?? 0) === $id && $mail && $mail['to'] === "{$prefix}-admin@example.test" && $codeFromMail() !== '',
                'with two-step on, the right password only sends a code; the console stays closed until it is entered'];
        };
        $page = 'admin/login.php';
        break;
    case 'right_code_signs_in':
    case 'wrong_code_refused':
        $id = $makeAdmin(true);
        $challenge = campus_admin_email_code($conn, $id, "{$prefix}-admin@example.test", 'login', 'Your staff sign-in code', 'Test.');
        $_SESSION['pending_admin_challenge'] = $challenge;
        $_SESSION['pending_admin_id'] = $id;
        $code = $codeFromMail();
        $_POST = ['_csrf' => csrf_token(), 'code' => $scenario === 'right_code_signs_in' ? $code : ($code === '000000' ? '111111' : '000000')];
        $testCheck = $scenario === 'right_code_signs_in'
            ? static fn() => [(int) ($_SESSION['admin']['id'] ?? 0) === $id && empty($_SESSION['pending_admin_id']), 'the emailed code finishes signing in']
            : static fn() => [empty($_SESSION['admin']) && (int) $conn->query("SELECT attempts FROM admin_email_challenges WHERE id = {$challenge}")->fetch_row()[0] === 1,
                'a wrong code is refused and counted (five wrong codes spend it)'];
        $page = 'admin/verify_login.php';
        break;
    case 'required_for_all_staff':
    case 'required_skips_accounts_without_email':
        $id = $makeAdmin(false, 'security', $scenario === 'required_for_all_staff');
        system_settings_save($conn, ['auth.staff_email_codes' => '1'], $id);
        $loginPost();
        $testCheck = $scenario === 'required_for_all_staff'
            ? static fn() => [empty($_SESSION['admin']) && (int) ($_SESSION['pending_admin_id'] ?? 0) === $id, 'when required for all staff, an account that never turned it on still gets a code']
            : static fn() => [(int) ($_SESSION['admin']['id'] ?? 0) === $id, 'an account without an email signs in with just its password (nowhere to send a code)'];
        $page = 'admin/login.php';
        break;
    case 'turn_on_needs_password':
    case 'turn_on_sends_code':
        $id = $makeAdmin(false);
        $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-admin", 'role' => 'admin'];
        $_POST = ['_csrf' => csrf_token(), 'action' => 'twofa_start', 'twofa_password' => $scenario === 'turn_on_sends_code' ? $password : 'wrong password'];
        $testCheck = $scenario === 'turn_on_sends_code'
            ? static fn() => [!empty($_SESSION['admin_2fa_challenge']) && $codeFromMail() !== '' && $twoStepOf($id) === 0, 'turning it on emails a confirming code first (not on yet)']
            : static fn() => [empty($_SESSION['admin_2fa_challenge']) && empty($GLOBALS['campus_mail_outbox']) && str_contains($_SESSION['flash']['error'] ?? '', 'incorrect'), 'a wrong password sends nothing'];
        $page = 'admin/settings.php';
        break;
    case 'confirm_code_turns_on':
        $id = $makeAdmin(false);
        $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-admin", 'role' => 'admin'];
        $_SESSION['admin_2fa_challenge'] = campus_admin_email_code($conn, $id, "{$prefix}-admin@example.test", 'enable', 'Confirm', 'Test.');
        $_POST = ['_csrf' => csrf_token(), 'action' => 'twofa_confirm', 'twofa_code' => $codeFromMail()];
        $testCheck = static fn() => [$twoStepOf($id) === 1 && empty($_SESSION['admin_2fa_challenge']), 'the right code turns two-step sign-in on'];
        $page = 'admin/settings.php';
        break;
    case 'turn_off_needs_password':
        $id = $makeAdmin(true);
        $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-admin", 'role' => 'admin'];
        $_POST = ['_csrf' => csrf_token(), 'action' => 'twofa_off', 'twofa_password' => ''];
        $testCheck = static fn() => [$twoStepOf($id) === 1 && str_contains($_SESSION['flash']['error'] ?? '', 'current password'), 'it can\'t be turned off without the password'];
        $page = 'admin/settings.php';
        break;
    case 'only_admins_require_for_all':
        $id = $makeAdmin(false, 'security');
        $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-admin", 'role' => 'security'];
        $_POST = ['_csrf' => csrf_token(), 'action' => 'twofa_require', 'twofa_require_all' => '1', 'twofa_password' => $password];
        $testCheck = static fn() => [system_setting($conn, 'auth.staff_email_codes') === '0', 'Security and DRRM staff can\'t switch on "required for all staff"'];
        $page = 'admin/settings.php';
        break;
}
if ($page !== null) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    ob_start();
    require __DIR__ . '/../' . $page;
}
