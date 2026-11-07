<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$scenarios = ['create_and_switch', 'admin_switch', 'security_switch', 'personal_dashboard', 'admin_tag', 'security_tag', 'drrm_tag', 'user_directory_tag', 'tag_changes', 'link_existing', 'email_collision', 'cannot_choose_someone_else', 'duplicate_setup', 'disabled_staff',
    'role_changed', 'banned_user', 'link_changed', 'scanner_refused', 'adviser_refused', 'lockdown', 'setup_page', 'login_target', 'two_step_target', 'verify_target',
    'shared_email_page', 'shared_email_create', 'reject_email_link', 'shared_email_reset_ambiguous', 'shared_email_reset_username', 'shared_email_reset_wrong_username', 'shared_email_login', 'shared_email_verify_isolated', 'separate_existing_link',
    'legacy_email_badge', 'legacy_email_bridge', 'legacy_keep_explicit', 'legacy_other_account',
    'campus_admin_credentials', 'campus_drrm_credentials', 'campus_security_credentials', 'campus_staff_wrong_password', 'campus_staff_disabled', 'campus_staff_locked', 'campus_staff_password_change', 'campus_staff_old_password', 'campus_staff_mfa', 'campus_staff_username_collision', 'campus_staff_profile_security', 'campus_staff_temp_profile'];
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
if (in_array($scenario, ['admin_switch', 'admin_tag', 'user_directory_tag', 'legacy_email_badge', 'legacy_email_bridge', 'legacy_keep_explicit', 'legacy_other_account'], true)) $role = 'admin';
if (in_array($scenario, ['security_switch', 'security_tag'], true)) $role = 'security';
if (in_array($scenario, ['campus_admin_credentials', 'campus_staff_username_collision'], true)) $role = 'admin';
if ($scenario === 'campus_security_credentials') $role = 'security';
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
    case 'campus_admin_credentials':
    case 'campus_drrm_credentials':
    case 'campus_security_credentials':
    case 'campus_staff_wrong_password':
    case 'campus_staff_disabled':
    case 'campus_staff_locked':
    case 'campus_staff_password_change':
    case 'campus_staff_old_password':
    case 'campus_staff_mfa':
    case 'campus_staff_username_collision':
    case 'campus_staff_temp_profile':
        $otherId = $scenario === 'campus_staff_username_collision' ? $makeUser() : null;
        $personal = $create();
        if ($scenario === 'campus_staff_temp_profile') $conn->query('UPDATE users SET must_change_password = 1 WHERE id = ' . (int) $personal['id']);
        unset($_SESSION['admin']);
        $typedPassword = $password;
        if ($scenario === 'campus_staff_wrong_password') $typedPassword = 'wrong-password';
        if ($scenario === 'campus_staff_disabled') $conn->query("UPDATE admins SET is_active = 0 WHERE id = {$adminId}");
        if ($scenario === 'campus_staff_locked') for ($i = 0; $i < 5; $i++) record_auth_attempt($conn, 'admin', $prefix, false);
        if (in_array($scenario, ['campus_staff_password_change', 'campus_staff_old_password'], true)) {
            $changedHash = password_hash('Changed staff password 456!', PASSWORD_DEFAULT);
            $stmt = $conn->prepare('UPDATE admins SET password_hash = ? WHERE id = ?');
            $stmt->bind_param('si', $changedHash, $adminId); $stmt->execute();
            if ($scenario === 'campus_staff_password_change') $typedPassword = 'Changed staff password 456!';
        }
        if ($scenario === 'campus_staff_mfa') $conn->query("UPDATE admins SET email_2fa_enabled = 1 WHERE id = {$adminId}");
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/login.php';
        $_POST = ['username' => $prefix, 'password' => $typedPassword, 'cf-turnstile-response' => CAPTCHA_TEST_TOKEN];
        $testCheck = static function () use ($conn, $scenario, $adminId, $personal, $role, $otherId): bool {
            if (in_array($scenario, ['campus_staff_wrong_password', 'campus_staff_disabled', 'campus_staff_locked', 'campus_staff_old_password'], true)) return current_admin() === null && current_user() === null && !empty($_SESSION['flash']['error']);
            if ($scenario === 'campus_staff_mfa') return current_admin() === null && current_user() === null && ($_SESSION['pending_admin_portal'] ?? '') === 'user' && !empty($_SESSION['pending_admin_challenge']);
            if ((int) (current_admin()['id'] ?? 0) !== $adminId) return false;
            staff_user_open($conn);
            if ($scenario === 'campus_staff_temp_profile') {
                $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/user/dashboard.php';
                require_user();
            }
            return (int) current_user()['id'] === (int) $personal['id'] && user_profile($conn)['staff_role'] === $role
                && (!$otherId || (int) current_user()['id'] !== $otherId);
        };
        require __DIR__ . '/../login.php';
        break;
    case 'campus_staff_profile_security':
        $create(); staff_user_open($conn);
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/user/settings.php';
        $testCheck = static fn($html) => str_contains($html, 'Manage staff password and sign-in') && !str_contains($html, 'name="current_password"');
        require __DIR__ . '/../user/settings.php';
        break;
    case 'legacy_email_badge':
    case 'legacy_email_bridge':
        $userId = $makeUser();
        $card = $prefix . 'card';
        $stmt = $conn->prepare('UPDATE users SET rfid_number = ? WHERE id = ?');
        $stmt->bind_param('si', $card, $userId); $stmt->execute();
        scan_record($conn, $adminId, $card, 'auto', 'entry', 'Test Gate');
        $conn->query("UPDATE admins SET linked_user_id = {$userId} WHERE id = {$adminId}");
        admin_audit_log($conn, 'staff_user_profile_linked', 'user', $userId, ['method' => 'staff account email']);
        $_SESSION['user'] = ['id' => $userId, 'username' => $prefix, 'first_name' => 'Campus', 'last_name' => 'Person'];
        if ($scenario === 'legacy_email_bridge') $_SESSION['staff_user_admin_id'] = $adminId;
        staff_user_repair_legacy_email_links($conn);
        staff_user_repair_legacy_email_links($conn);
        staff_user_enforce_employee($conn);
        if ($scenario === 'legacy_email_bridge') {
            $testCheck = static fn() => current_user() === null && empty($_SESSION['staff_user_admin_id']);
            require_user();
        } else {
            $testCheck = static fn($html) => !str_contains($html, 'staff-role-tag-admin') && staff_user_account($conn, $adminId) === null
                && user_profile($conn)['staff_role'] === null && user_profile($conn)['account_role'] === 'student'
                && (int) $conn->query("SELECT COUNT(*) AS n FROM rfid_scans WHERE user_id = {$userId}")->fetch_assoc()['n'] === 1
                && (int) $conn->query("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE action = 'staff_user_email_link_removed' AND entity_id = {$adminId}")->fetch_assoc()['n'] === 1;
            $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/user/settings.php';
            require __DIR__ . '/../user/settings.php';
        }
        break;
    case 'legacy_keep_explicit':
    case 'legacy_other_account':
        $otherId = $makeUser();
        $personal = $create();
        admin_audit_log($conn, 'staff_user_profile_linked', 'user', $scenario === 'legacy_other_account' ? $otherId : (int) $personal['id'], ['method' => 'staff account email']);
        if ($scenario === 'legacy_keep_explicit') admin_audit_log($conn, 'staff_user_profile_linked', 'user', (int) $personal['id'], ['existing_account' => true]);
        staff_user_repair_legacy_email_links($conn);
        $testCheck = static fn() => (int) staff_user_account($conn, $adminId)['id'] === (int) $personal['id']
            && staff_user_linked_role($conn, $otherId) === null;
        break;
    case 'shared_email_page':
        $makeUser();
        $testCheck = static fn($html) => str_contains($html, 'Create my campus profile') && !str_contains($html, 'Link my existing account');
        require __DIR__ . '/../admin/user_portal.php';
        break;
    case 'shared_email_create':
        $otherId = $makeUser();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $fields + ['action' => 'create', '_csrf' => csrf_token()];
        $testCheck = static fn() => (int) staff_user_account($conn, $adminId)['id'] !== $otherId
            && (int) $conn->query("SELECT COUNT(*) AS n FROM users WHERE email = '{$email}'")->fetch_assoc()['n'] === 2
            && $conn->query("SELECT account_role FROM users WHERE id = {$otherId}")->fetch_assoc()['account_role'] === 'student';
        require __DIR__ . '/../admin/user_portal.php';
        break;
    case 'reject_email_link':
        $makeUser();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'link_existing', 'email' => $email];
        $testCheck = static fn() => staff_user_account($conn, $adminId) === null;
        require __DIR__ . '/../admin/user_portal.php';
        break;
    case 'shared_email_login':
    case 'shared_email_verify_isolated':
        $otherId = $makeUser();
        $personal = $create();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        if ($scenario === 'shared_email_login') {
            $campusPassword = $password . '-campus';
            $campusHash = password_hash($campusPassword, PASSWORD_DEFAULT);
            $stmt = $conn->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $stmt->bind_param('si', $campusHash, $otherId); $stmt->execute();
            $_POST = ['username' => $prefix, 'password' => $campusPassword, 'cf-turnstile-response' => CAPTCHA_TEST_TOKEN];
            $testCheck = static fn() => current_user()['id'] === $otherId && staff_user_account($conn, $adminId)['id'] === $personal['id']
                && user_profile($conn)['staff_role'] === null;
            require __DIR__ . '/../login.php';
        } else {
            $_SESSION['user'] = ['id' => $otherId, 'username' => $prefix, 'first_name' => 'Campus', 'last_name' => 'Person'];
            campus_email_code($conn, $otherId, $email, 'verify_email', 'Test', 'Test');
            $mail = $GLOBALS['campus_mail_outbox'][count($GLOBALS['campus_mail_outbox']) - 1];
            preg_match('/code is (\d{6})/', $mail['body'], $match);
            $_GET = ['purpose' => 'verify'];
            $_POST = ['code' => $match[1]];
            $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/user/verify_email.php';
            $testCheck = static fn() => $conn->query("SELECT email_verified_at FROM users WHERE id = {$otherId}")->fetch_assoc()['email_verified_at'] !== null
                && staff_user_account($conn, $adminId)['email_verified_at'] === null && user_profile($conn)['staff_role'] === null;
            require __DIR__ . '/../user/verify_email.php';
        }
        break;
    case 'shared_email_reset_ambiguous':
    case 'shared_email_reset_username':
    case 'shared_email_reset_wrong_username':
        $otherId = $makeUser();
        $personal = $create();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/forgot_password.php';
        $_POST = ['email' => $email, 'cf-turnstile-response' => CAPTCHA_TEST_TOKEN];
        if ($scenario === 'shared_email_reset_username') $_POST['username'] = $personal['username'];
        if ($scenario === 'shared_email_reset_wrong_username') $_POST['username'] = 'wrong-' . $prefix;
        $testCheck = static function () use ($conn, $scenario, $otherId, $personal): bool {
            $tokens = $conn->query('SELECT user_id FROM password_reset_tokens WHERE user_id IN (' . $otherId . ',' . (int) $personal['id'] . ')')->fetch_all(MYSQLI_ASSOC);
            return $scenario === 'shared_email_reset_username'
                ? count($tokens) === 1 && (int) $tokens[0]['user_id'] === (int) $personal['id']
                : $tokens === [] && empty($GLOBALS['campus_mail_outbox']);
        };
        require __DIR__ . '/../forgot_password.php';
        break;
    case 'separate_existing_link':
        $old = $create(); staff_user_open($conn);
        $error = staff_user_detach($conn);
        $personal = $create();
        $testCheck = static fn() => $error === null && (int) $personal['id'] !== (int) $old['id'] && current_user() === null
            && (int) $conn->query('SELECT COUNT(*) AS n FROM users WHERE id = ' . (int) $old['id'])->fetch_assoc()['n'] === 1;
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
        $otherId = $makeUser();
        $error = staff_user_setup($conn, $fields);
        $testCheck = static fn() => $error === null && (int) staff_user_account($conn, $adminId)['id'] !== $otherId;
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
