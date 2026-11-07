<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$scenarios = ['create_and_switch', 'admin_switch', 'security_switch', 'personal_dashboard', 'admin_tag', 'security_tag', 'drrm_tag', 'user_directory_tag', 'tag_changes', 'link_existing', 'email_collision', 'cannot_choose_someone_else', 'duplicate_setup', 'disabled_staff',
    'role_changed', 'banned_user', 'link_changed', 'scanner_refused', 'adviser_refused', 'lockdown', 'setup_page', 'login_target', 'two_step_target', 'verify_target',
    'existing_email_page', 'create_collision_links', 'email_link_success', 'email_link_wrong', 'email_link_expired', 'email_link_five_wrong',
    'email_link_owner_changed', 'email_link_email_changed', 'email_link_user_blocked', 'email_link_staff_disabled', 'email_link_replay', 'email_link_mail_unavailable', 'email_link_taken'];
if (!isset($argv[1])) {
    $failed = 0;
    foreach ($scenarios as $scenario) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($scenario) . ' 2>&1', $output, $code);
        $passed = $code === 0 && str_starts_with(implode(' ', $output), 'PASS');
        if (!$passed) $failed++;
        echo ($passed ? '  ok   ' : '  FAIL ') . $scenario . ($passed ? '' : ' ' . substr(implode(' ', $output), 0, 500)) . "\n";
    }
    exit($failed ? 1 : 0);
}
$scenario = $argv[1];
if (!in_array($scenario, $scenarios, true)) exit(2);
require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzstaffuser' . bin2hex(random_bytes(4));
$password = 'Test staff password 123!';
$hash = password_hash($password, PASSWORD_DEFAULT);
$email = $prefix . '@example.test';
$role = $scenario === 'scanner_refused' ? 'scanner' : ($scenario === 'adviser_refused' ? 'adviser' : 'drrm');
if (in_array($scenario, ['admin_switch', 'admin_tag', 'user_directory_tag'], true)) $role = 'admin';
if (in_array($scenario, ['security_switch', 'security_tag'], true)) $role = 'security';
$stmt = $conn->prepare("INSERT INTO admins (username, password_hash, first_name, last_name, email, role, is_active, must_change_password) VALUES (?, ?, 'Staff', 'Person', ?, ?, 1, 0)");
$stmt->bind_param('ssss', $prefix, $hash, $email, $role); $stmt->execute();
$adminId = (int) $conn->insert_id;
$_SESSION['admin'] = ['id' => $adminId, 'username' => $prefix, 'role' => $role, 'must_change_password' => 0];
$fields = ['first_name' => 'Staff', 'last_name' => 'Person', 'email' => $email, 'department' => 'Campus Office'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/user_portal.php';
$_GET = $_POST = [];
$testCheck = static fn(string $html): bool => false;
register_shutdown_function(static function () use ($conn, &$testCheck, $scenario): void {
    $html = '';
    while (ob_get_level()) $html = ob_get_clean() . $html;
    try { $passed = $testCheck($html); } catch (Throwable $error) { $passed = false; $html = $error->getMessage(); }
    $conn->rollback();
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $scenario . ($passed ? '' : ' ' . substr(strip_tags($html), 0, 400)) . "\n");
    exit($passed ? 0 : 1);
});
$create = static function () use ($conn, $fields): array {
    $error = staff_user_setup($conn, $fields);
    if ($error) throw new RuntimeException($error);
    return staff_user_account($conn, (int) current_admin()['id']);
};
$makeUser = static function () use ($conn, $prefix, $email, $hash): int {
    $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES (?, ?, 'Campus', 'Person', ?, '', 'Test')");
    $stmt->bind_param('sss', $prefix, $hash, $email); $stmt->execute();
    return (int) $conn->insert_id;
};
ob_start();
switch ($scenario) {
    case 'existing_email_page':
        $makeUser();
        $testCheck = static fn($html) => str_contains($html, 'Send code to link existing account') && !str_contains($html, 'Create my campus profile');
        require __DIR__ . '/../admin/user_portal.php';
        break;
    case 'create_collision_links':
        $makeUser();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $fields + ['action' => 'create', '_csrf' => csrf_token()];
        $testCheck = static fn() => !empty($_SESSION['staff_user_link']['challenge_id']) && staff_user_account($conn, $adminId) === null && empty($_SESSION['flash']['error']);
        require __DIR__ . '/../admin/user_portal.php';
        break;
    case 'email_link_success':
    case 'email_link_wrong':
    case 'email_link_expired':
    case 'email_link_five_wrong':
    case 'email_link_owner_changed':
    case 'email_link_email_changed':
    case 'email_link_user_blocked':
    case 'email_link_staff_disabled':
    case 'email_link_replay':
    case 'email_link_mail_unavailable':
    case 'email_link_taken':
        $userId = $makeUser();
        $card = $prefix . 'card';
        $stmt = $conn->prepare('UPDATE users SET rfid_number = ? WHERE id = ?');
        $stmt->bind_param('si', $card, $userId); $stmt->execute();
        scan_record($conn, $adminId, $card, 'auto', 'entry', 'Test Gate');
        if ($scenario === 'email_link_mail_unavailable') putenv('CAMPUSPRESENSE_SMTP_HOST=');
        $error = staff_user_link_request($conn, $email);
        if ($scenario === 'email_link_mail_unavailable') {
            $testCheck = static fn() => $error !== null && empty($_SESSION['staff_user_link']) && staff_user_account($conn, $adminId) === null;
            break;
        }
        if ($error) throw new RuntimeException($error);
        $mail = $GLOBALS['campus_mail_outbox'][count($GLOBALS['campus_mail_outbox']) - 1];
        preg_match('/code is (\d{6})/', $mail['body'], $match);
        $code = $match[1];
        $challengeId = (int) $_SESSION['staff_user_link']['challenge_id'];
        if ($scenario === 'email_link_wrong') $code = '000000';
        if ($scenario === 'email_link_five_wrong') {
            for ($i = 0; $i < 5; $i++) staff_user_link_verify($conn, '000000');
        }
        if ($scenario === 'email_link_expired') $conn->query("UPDATE admin_email_challenges SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE id = {$challengeId}");
        if ($scenario === 'email_link_owner_changed') $_SESSION['staff_user_link']['admin_id'] = $adminId + 1;
        if ($scenario === 'email_link_email_changed') $conn->query("UPDATE users SET email = 'changed-{$email}' WHERE id = {$userId}");
        if ($scenario === 'email_link_user_blocked') $conn->query("UPDATE users SET is_banned = 1 WHERE id = {$userId}");
        if ($scenario === 'email_link_staff_disabled') $conn->query("UPDATE admins SET is_active = 0 WHERE id = {$adminId}");
        if ($scenario === 'email_link_taken') {
            $other = $prefix . 'other';
            $stmt = $conn->prepare("INSERT INTO admins (username, password_hash, linked_user_id) VALUES (?, 'x', ?)");
            $stmt->bind_param('si', $other, $userId); $stmt->execute();
        }
        $error = staff_user_link_verify($conn, $code);
        if (in_array($scenario, ['email_link_success', 'email_link_replay'], true)) {
            $linked = staff_user_account($conn, $adminId);
            $right = $error === null && (int) $linked['id'] === $userId && $linked['first_name'] === 'Campus'
                && $linked['rfid_number'] === $card && $linked['account_role'] === 'employee' && $linked['password_hash'] === $hash && $linked['email_verified_at'] !== null
                && (int) $conn->query("SELECT COUNT(*) AS n FROM users WHERE email = '{$email}'")->fetch_assoc()['n'] === 1
                && (int) $conn->query("SELECT COUNT(*) AS n FROM rfid_scans WHERE user_id = {$userId}")->fetch_assoc()['n'] === 1;
            if ($scenario === 'email_link_replay') $right = $right && staff_user_link_verify($conn, $code) !== null;
            $testCheck = static fn() => $right;
        } else {
            $testCheck = static fn() => $error !== null && staff_user_account($conn, $adminId) === null;
        }
        break;
    case 'create_and_switch':
    case 'admin_switch':
    case 'security_switch':
        $user = $create();
        staff_user_open($conn);
        $testCheck = static fn() => $user['account_role'] === 'employee' && !password_verify($password, $user['password_hash'])
            && (int) current_user()['id'] === (int) $user['id'] && current_admin()['id'] === $adminId && staff_user_session_valid($conn);
        break;
    case 'personal_dashboard':
        $user = $create();
        staff_user_open($conn);
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/user/dashboard.php';
        $testCheck = static fn($html) => str_contains($html, 'Staff console') && (int) current_user()['id'] === (int) $user['id'];
        require __DIR__ . '/../user/dashboard.php';
        break;
    case 'link_existing':
        $userId = $makeUser();
        $conn->query("UPDATE users SET year_level = 3, requested_role = 'instructor', role_request_status = 'pending' WHERE id = {$userId}");
        $_SESSION['user'] = ['id' => $userId, 'username' => $prefix];
        $error = staff_user_setup($conn, [], true);
        staff_user_open($conn);
        $testCheck = static function () use ($conn, $error, $userId): bool {
            $profile = user_profile($conn);
            return $error === null && current_user()['id'] === $userId && staff_user_session_valid($conn)
                && $profile['account_role'] === 'employee' && staff_user_account($conn, (int) current_admin()['id'])['year_level'] === null
                && $profile['requested_role'] === 'employee' && $profile['role_request_status'] === 'approved';
        };
        break;
    case 'admin_tag':
    case 'security_tag':
    case 'drrm_tag':
        $create(); staff_user_open($conn);
        unset($_SESSION['admin'], $_SESSION['staff_user_admin_id']);
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/user/settings.php';
        $testCheck = static fn($html) => str_contains($html, 'staff-role-tag-' . $role) && str_contains($html, '>' . strtoupper($role) . '</span>')
            && str_contains($html, '>Employee</span>') && !str_contains($html, 'Switch to staff console');
        require __DIR__ . '/../user/settings.php';
        break;
    case 'tag_changes':
        $create(); staff_user_open($conn);
        $conn->query("UPDATE admins SET role = 'security' WHERE id = {$adminId}");
        $changed = user_profile($conn)['staff_role'] === 'security';
        $conn->query("UPDATE admins SET is_active = 0 WHERE id = {$adminId}");
        $testCheck = static fn() => $changed && user_profile($conn)['staff_role'] === null;
        break;
    case 'user_directory_tag':
        $user = $create();
        $_GET = ['q' => $prefix, 'role' => 'employee', 'id' => $user['id']];
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/users.php';
        $testCheck = static fn($html) => substr_count($html, 'staff-role-tag-admin') >= 2 && str_contains($html, 'Staff profiles use the Employee role');
        require __DIR__ . '/../admin/users.php';
        break;
    case 'email_collision':
        $makeUser();
        $error = staff_user_setup($conn, $fields);
        $testCheck = static fn() => $error !== null && staff_user_account($conn, $adminId) === null;
        break;
    case 'cannot_choose_someone_else':
        $userId = $makeUser();
        $error = staff_user_setup($conn, ['user_id' => $userId], true);
        $testCheck = static fn() => $error !== null && staff_user_account($conn, $adminId) === null;
        break;
    case 'duplicate_setup':
        $user = $create();
        $error = staff_user_setup($conn, $fields);
        $testCheck = static fn() => $error !== null && (int) staff_user_account($conn, $adminId)['id'] === (int) $user['id'];
        break;
    case 'disabled_staff':
    case 'role_changed':
    case 'link_changed':
        $create(); staff_user_open($conn);
        $change = ['disabled_staff' => 'is_active = 0', 'role_changed' => "role = 'scanner'", 'link_changed' => 'linked_user_id = NULL'][$scenario];
        $conn->query("UPDATE admins SET {$change} WHERE id = {$adminId}");
        $testCheck = static fn() => current_user() === null && empty($_SESSION['staff_user_admin_id']);
        require_user();
        break;
    case 'banned_user':
        $user = $create();
        $conn->query('UPDATE users SET is_banned = 1 WHERE id = ' . (int) $user['id']);
        try { staff_user_open($conn); } catch (RuntimeException $error) { $testCheck = static fn() => current_user() === null; }
        break;
    case 'scanner_refused':
    case 'adviser_refused':
        $error = staff_user_setup($conn, $fields);
        $testCheck = static fn() => $error !== null && staff_user_account($conn, $adminId) === null;
        break;
    case 'lockdown':
        $create();
        system_settings_save($conn, ['lockdown.user_signin' => '1'], $adminId);
        try { staff_user_open($conn); } catch (RuntimeException $error) { $testCheck = static fn() => current_user() === null; }
        break;
    case 'setup_page':
        $testCheck = static fn($html) => str_contains($html, 'Create my campus profile') && !str_contains($html, 'name="password"');
        require __DIR__ . '/../admin/user_portal.php';
        break;
    case 'login_target':
    case 'two_step_target':
    case 'verify_target':
        unset($_SESSION['admin']);
        $_GET = ['portal' => 'user'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/login.php';
        $_POST = ['username' => $prefix, 'password' => $password, '_csrf' => csrf_token()];
        if ($scenario !== 'login_target') {
            if (!campus_mail_ready()) throw new RuntimeException('Configure test SMTP settings to test staff email codes.');
            $conn->query("UPDATE admins SET email_2fa_enabled = 1 WHERE id = {$adminId}");
        }
        if ($scenario === 'verify_target') {
            $challenge = campus_admin_email_code($conn, $adminId, $email, 'login', 'Test', 'Test');
            $mail = $GLOBALS['campus_mail_outbox'][count($GLOBALS['campus_mail_outbox']) - 1];
            preg_match('/code is (\d{6})/', $mail['body'], $match);
            $_SESSION['pending_admin_id'] = $adminId;
            $_SESSION['pending_admin_challenge'] = $challenge;
            $_SESSION['pending_admin_portal'] = 'user';
            $_POST = ['code' => $match[1], '_csrf' => csrf_token()];
            $testCheck = static fn() => current_admin()['id'] === $adminId && empty($_SESSION['pending_admin_portal']) && current_user() === null;
            require __DIR__ . '/../admin/verify_login.php';
        } else {
            $testCheck = $scenario === 'login_target'
                ? static fn() => current_admin()['id'] === $adminId && current_user() === null
                : static fn() => current_admin() === null && current_user() === null && ($_SESSION['pending_admin_portal'] ?? '') === 'user';
            require __DIR__ . '/../admin/login.php';
        }
        break;
}
