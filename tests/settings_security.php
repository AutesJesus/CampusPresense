<?php
// Checks the Security part of user Profile and admin Settings: a new password needs the current one (wrong guesses
// count like failed sign-ins), and "Forgot your password?" emails a reset link to a signed-in user.
// Rolled-back transaction; command-line runs never send real email (it goes to an outbox).
// Usage: php tests/settings_security.php            (runs every scenario in its own process)
//        php tests/settings_security.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['profile_claimed_rfid', 'student_number_editable', 'student_number_change', 'student_number_duplicate', 'student_number_username_conflict', 'student_number_invalid', 'student_number_failed_profile', 'employee_number_change', 'employee_number_editable', 'employee_number_duplicate', 'employee_number_optional', 'employee_number_clear', 'employee_number_omitted', 'student_number_required', 'user_change_needs_current', 'user_wrong_current_refused', 'user_right_current_changes', 'user_wrong_guesses_count',
    'user_forgot_sends_link', 'admin_change_needs_current', 'admin_right_current_changes'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} settings security check(s) failed.\n" : "All settings security checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzsec' . bin2hex(random_bytes(3));
$oldPassword = 'Old password long 123';
$newPassword = 'Brand new password 456';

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

$makeUser = static function () use ($conn, $prefix, $oldPassword): int {
    $hash = password_hash($oldPassword, PASSWORD_DEFAULT);
    $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, middle_name, email, phone, department_course, email_verified_at) VALUES (?, ?, 'Zz', 'Security', 'Test', ?, '09170000000', 'BS Testing', NOW())");
    $username = $prefix;
    $email = "{$prefix}@example.test";
    $stmt->bind_param('sss', $username, $hash, $email);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$makeAdmin = static function () use ($conn, $prefix, $oldPassword): int {
    $hash = password_hash($oldPassword, PASSWORD_DEFAULT);
    $stmt = $conn->prepare("INSERT INTO admins (username, password_hash, must_change_password, role, is_active, first_name, last_name, email) VALUES (?, ?, 0, 'admin', 1, 'Zz', 'Admin', ?)");
    $username = "{$prefix}-admin";
    $email = "{$prefix}-admin@example.test";
    $stmt->bind_param('sss', $username, $hash, $email);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$hashOf = static fn(string $table, int $id): string => (string) $conn->query("SELECT password_hash FROM {$table} WHERE id = {$id}")->fetch_row()[0];
/** The fields the user Profile form sends, with a password change. */
$userForm = static fn(string $current) => ['_csrf' => csrf_token(), 'first_name' => 'Zz', 'last_name' => 'Security', 'middle_name' => 'Test', 'email' => "{$prefix}@example.test",
    'phone' => '09170000000', 'department_course' => 'BS Testing', 'year_level' => '2', 'rfid_supported' => '0', 'ui_theme' => 'light',
    'current_password' => $current, 'new_password' => $newPassword, 'confirm_password' => $newPassword];
$adminForm = static fn(string $current) => ['_csrf' => csrf_token(), 'first_name' => 'Zz', 'last_name' => 'Admin', 'email' => "{$prefix}-admin@example.test", 'ui_theme' => 'light',
    'current_password' => $current, 'new_password' => $newPassword, 'confirm_password' => $newPassword];
$page = null; // the page to post to (loaded at the end, at the top level, where $conn is in scope)

switch ($scenario) {
    case 'profile_claimed_rfid':
        $id = $makeUser();
        $card = strtoupper($prefix) . '-TAKEN';
        $ownerName = $prefix . '-owner';
        $ownerEmail = $ownerName . '@example.test';
        $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, rfid_number) VALUES (?, 'x', 'Other', 'Owner', ?, '', 'BS Testing', ?)");
        $stmt->bind_param('sss', $ownerName, $ownerEmail, $card); $stmt->execute();
        $ownerId = (int) $conn->insert_id;
        $_SESSION['user'] = ['id' => $id, 'username' => $prefix];
        $_POST = $userForm($oldPassword);
        $_POST['new_password'] = $_POST['confirm_password'] = '';
        $_POST['rfid_supported'] = '1';
        $_POST['rfid_number'] = '  ' . strtolower($card) . '  ';
        $testCheck = static function () use ($conn, $id, $ownerId, $card): array {
            return [$conn->query("SELECT rfid_number FROM users WHERE id = {$id}")->fetch_row()[0] === null
                && $conn->query("SELECT rfid_number FROM users WHERE id = {$ownerId}")->fetch_row()[0] === $card
                && ($_SESSION['flash']['error'] ?? '') === RFID_CLAIMED_MESSAGE,
                'profile refuses a claimed card and preserves both accounts'];
        };
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $page = 'user/settings.php';
        break;
    case 'student_number_editable':
    case 'student_number_change':
    case 'student_number_duplicate':
    case 'student_number_username_conflict':
    case 'student_number_invalid':
    case 'student_number_failed_profile':
    case 'employee_number_change':
    case 'employee_number_editable':
    case 'employee_number_duplicate':
    case 'employee_number_optional':
    case 'employee_number_clear':
    case 'employee_number_omitted':
    case 'student_number_required':
        $id = $makeUser();
        $oldNumber = '2026-OLD-' . strtoupper($prefix);
        $newNumber = '2026-NEW-' . strtoupper($prefix);
        $stmt = $conn->prepare('UPDATE users SET id_number = ? WHERE id = ?');
        $stmt->bind_param('si', $oldNumber, $id); $stmt->execute();
        if (str_starts_with($scenario, 'employee_number_')) $conn->query("UPDATE users SET account_role = 'employee' WHERE id = {$id}");
        $_SESSION['user'] = ['id' => $id, 'username' => $prefix];
        $_POST = $userForm($oldPassword);
        $_POST['new_password'] = $_POST['confirm_password'] = '';
        $_POST['id_number'] = '  ' . strtolower($newNumber) . '  ';
        if (in_array($scenario, ['employee_number_clear', 'student_number_required'], true)) $_POST['id_number'] = '';
        if ($scenario === 'employee_number_omitted') unset($_POST['id_number']);
        if (in_array($scenario, ['student_number_duplicate', 'student_number_username_conflict', 'employee_number_duplicate'], true)) {
            $otherName = $scenario === 'student_number_username_conflict' ? $newNumber : $prefix . '-other';
            $otherNumber = in_array($scenario, ['student_number_duplicate', 'employee_number_duplicate'], true) ? $newNumber : null;
            $otherEmail = $prefix . '-other@example.test';
            $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, id_number) VALUES (?, 'x', 'Other', 'Student', ?, '', 'BS Testing', ?)");
            $stmt->bind_param('sss', $otherName, $otherEmail, $otherNumber); $stmt->execute();
        }
        if ($scenario === 'student_number_invalid') $_POST['id_number'] = 'bad!';
        if ($scenario === 'student_number_failed_profile') {
            $_POST['new_password'] = $_POST['confirm_password'] = $newPassword;
            $_POST['current_password'] = 'wrong';
        }
        $testCheck = static function () use ($conn, $id, $scenario, $oldNumber, $newNumber): array {
            $saved = $conn->query("SELECT id_number FROM users WHERE id = {$id}")->fetch_assoc()['id_number'];
            if ($scenario === 'employee_number_optional') {
                $html = $GLOBALS['zz_out'] ?? '';
                preg_match('~<input[^>]*name="id_number"[^>]*>~', $html, $input);
                return [!empty($input[0]) && !preg_match('/\srequired(?:\s|>|=)/', $input[0]) && str_contains($html, 'Optional for employees'), 'employee ID is clearly optional in the profile form'];
            }
            if ($scenario === 'employee_number_clear') return [$saved === null && empty($_SESSION['flash']['error']), 'an employee can clear a previously saved ID'];
            if ($scenario === 'employee_number_omitted') return [$saved === $oldNumber && empty($_SESSION['flash']['error']), 'omitting the employee ID field preserves its existing value'];
            if (in_array($scenario, ['student_number_editable', 'employee_number_editable'], true)) {
                return [str_contains($GLOBALS['zz_out'] ?? '', 'name="id_number"') && str_contains($GLOBALS['zz_out'] ?? '', 'value="' . $oldNumber . '"') && str_contains($GLOBALS['zz_out'] ?? '', 'School / Employee ID'), 'school / employee IDs have an editable populated field'];
            }
            if ($scenario === 'student_number_change') return [$saved === $newNumber && empty($_SESSION['flash']['error']), 'a student can change and normalize their existing number'];
            if ($scenario === 'employee_number_change') return [$saved === $newNumber && empty($_SESSION['flash']['error']), 'employees can edit an existing school / employee ID'];
            return [$saved === $oldNumber && !empty($_SESSION['flash']['error']), 'invalid, duplicate or failed profile changes keep the original student number'];
        };
        $page = 'user/settings.php';
        break;
    case 'user_change_needs_current':
    case 'user_wrong_current_refused':
    case 'user_right_current_changes':
        $id = $makeUser();
        $_SESSION['user'] = ['id' => $id, 'username' => $prefix];
        $_POST = $userForm(['user_change_needs_current' => '', 'user_wrong_current_refused' => 'not my password at all', 'user_right_current_changes' => $oldPassword][$scenario]);
        $testCheck = match ($scenario) {
            'user_change_needs_current' => static fn() => [password_verify($oldPassword, $hashOf('users', $id)) && str_contains($_SESSION['flash']['error'] ?? '', 'current password'),
                'a new password is refused without the current one'],
            'user_wrong_current_refused' => static fn() => [password_verify($oldPassword, $hashOf('users', $id)) && str_contains($_SESSION['flash']['error'] ?? '', 'incorrect'),
                'a wrong current password is refused and nothing changes'],
            default => static fn() => [password_verify($newPassword, $hashOf('users', $id)) && empty($_SESSION['flash']['error']),
                'with the right current password, the new password is saved'],
        };
        $page = 'user/settings.php';
        break;
    case 'user_wrong_guesses_count':
        $id = $makeUser();
        $_SESSION['user'] = ['id' => $id, 'username' => $prefix];
        for ($i = 0; $i < 8; $i++) verify_current_password($conn, 'user', $prefix, $hashOf('users', $id), 'wrong guess ' . $i);
        $locked = verify_current_password($conn, 'user', $prefix, $hashOf('users', $id), $oldPassword);
        $testCheck = static fn() => [is_string($locked) && str_contains($locked, 'Too many') && auth_guard_status($conn, 'user', $prefix)['locked'],
            'repeated wrong current passwords pause it (even the right one is refused until the pause ends), like sign-in'];
        break;
    case 'user_forgot_sends_link':
        $id = $makeUser();
        $_SESSION['user'] = ['id' => $id, 'username' => $prefix];
        $_POST = ['_csrf' => csrf_token(), 'action' => 'send_reset_link'];
        $testCheck = static function () use ($conn, $id, $prefix): array {
            $mail = $GLOBALS['campus_mail_outbox'][0] ?? null;
            $tokens = (int) $conn->query("SELECT COUNT(*) FROM password_reset_tokens WHERE user_id = {$id} AND used_at IS NULL AND expires_at > NOW()")->fetch_row()[0];
            return [$mail && $mail['to'] === "{$prefix}@example.test" && str_contains($mail['body'], 'reset_password.php?token=') && $tokens === 1
                && str_contains($_SESSION['flash']['ok'] ?? '', 'reset link'),
                '"Forgot your password?" emails a one-hour reset link to the account address (captured, not really sent)'];
        };
        $page = 'user/settings.php';
        break;
    case 'admin_change_needs_current':
    case 'admin_right_current_changes':
        $id = $makeAdmin();
        $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-admin", 'role' => 'admin'];
        $_POST = $adminForm($scenario === 'admin_right_current_changes' ? $oldPassword : 'wrong password here');
        $testCheck = $scenario === 'admin_right_current_changes'
            ? static fn() => [password_verify($newPassword, $hashOf('admins', $id)) && empty($_SESSION['flash']['error']), 'staff: the right current password lets the new one be saved']
            : static fn() => [password_verify($oldPassword, $hashOf('admins', $id)) && str_contains($_SESSION['flash']['error'] ?? '', 'incorrect'), 'staff: a wrong current password is refused'];
        $page = 'admin/settings.php';
        break;
}
if ($page !== null) {
    $_SERVER['REQUEST_METHOD'] = in_array($scenario, ['student_number_editable', 'employee_number_editable', 'employee_number_optional'], true) ? 'GET' : 'POST';
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    ob_start();
    require __DIR__ . '/../' . $page;
}
