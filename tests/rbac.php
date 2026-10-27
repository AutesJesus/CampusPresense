<?php
// Checks roles and permissions (staff and user portal) in a rolled-back transaction.
// Usage: php tests/rbac.php            (runs every scenario in its own process)
//        php tests/rbac.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['admin_has_everything', 'security_defaults', 'security_page_blocked', 'security_page_allowed', 'sidebar_hides_links', 'map_action_needs_permission',
    'save_matrix', 'locked_cannot_be_granted', 'reset_role', 'rbac_page_admin_only', 'create_staff', 'cannot_change_own_role', 'disabled_staff_signed_out',
    'disabled_staff_cannot_sign_in', 'bell_filtered', 'user_feature_off', 'user_nav_hides_feature', 'search_users', 'search_admin_only', 'create_staff_from_user', 'user_linked_once',
    'scanner_only_scans', 'scanner_page_has_no_history', 'scanner_blocked_elsewhere', 'scanner_endpoint_refused', 'scanner_cannot_be_widened', 'scanner_offline_no_log', 'create_scanner_from_users_page'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} access check(s) failed.\n" : "All access checks passed.\n");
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
$prefix = 'zzrbac' . bin2hex(random_bytes(3));
// Start from the default permissions (rolled back at the end).
$conn->query('DELETE FROM role_permissions');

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

$password = 'Correct horse battery 42!';
$makeStaff = static function (string $role, string $suffix = '') use ($conn, $prefix, $password): int {
    $username = "{$prefix}-{$role}{$suffix}";
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $conn->prepare('INSERT INTO admins (username, role, is_active, password_hash, must_change_password, first_name, last_name) VALUES (?, ?, 1, ?, 0, \'Zz\', \'Staff\')');
    $stmt->bind_param('sss', $username, $role, $hash);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$signIn = static function (int $id, string $role) use ($prefix): void { $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-{$role}", 'must_change_password' => 0, 'role' => $role]; };
$staffRow = static fn(int $id): array => $conn->query("SELECT * FROM admins WHERE id = {$id}")->fetch_assoc();
$post = static function (array $data): void { $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $data + ['_csrf' => csrf_token()]; };
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];
$page = null;

switch ($scenario) {
    case 'admin_has_everything':
        $signIn($makeStaff('admin'), 'admin');
        $testCheck = static fn() => [admin_can('backup.manage') && admin_can('rbac.manage') && admin_can('map.manage') && rbac_first_page() === 'dashboard.php', 'an Admin can do everything, including backups and roles'];
        break;
    case 'security_defaults':
        $signIn($makeStaff('security'), 'security');
        $testCheck = static fn() => [admin_can('scans.view') && admin_can('security.manage') && admin_can('alerts.send') && !admin_can('map.manage') && !admin_can('emergency.control') && !admin_can('backup.manage') && !admin_can('rbac.manage') && !admin_can('users.manage'),
            'Security gets gate and report tools by default, not the map, backups or roles'];
        break;
    case 'security_page_blocked':
        $signIn($makeStaff('security'), 'security');
        $page = 'admin/map_manager.php';
        $testCheck = static fn(string $html) => [str_contains($_SESSION['flash']['error'] ?? '', "doesn't have access") && !str_contains($html, 'geo-tabs'), 'Security is sent away from the Map Manager with a message'];
        break;
    case 'security_page_allowed':
        $signIn($makeStaff('security'), 'security');
        $page = 'admin/scan_history.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'Scan History') && empty($_SESSION['flash']['error']), 'Security can open Scan History'];
        break;
    case 'sidebar_hides_links':
        $signIn($makeStaff('security'), 'security');
        $page = 'admin/scan_history.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'href="security.php"') && !str_contains($html, 'href="map_manager.php"') && !str_contains($html, 'href="backup.php"') && !str_contains($html, 'href="rbac.php"') && !str_contains($html, 'href="role_requests.php"') && str_contains($html, 'Security staff'),
            'the sidebar only lists pages the role can open'];
        break;
    case 'map_action_needs_permission':
        $id = $makeStaff('drrm');
        rbac_save_role($conn, 'drrm', ['dashboard.view', 'emergency.control']);
        $signIn($id, 'drrm');
        $page = 'admin/map_manager.php';
        $post(['action' => 'save_marker', 'type' => 'assembly', 'name' => 'Zz place', 'lat' => '11', 'lng' => '124']);
        $testCheck = static fn(string $html) => [str_contains($html, '"ok":false') && str_contains($html, "doesn't allow") && (int) $conn->query("SELECT COUNT(*) AS c FROM campus_map_markers WHERE name = 'Zz place'")->fetch_assoc()['c'] === 0,
            'a DRRM role without map editing gets a refusal when trying to add a place'];
        break;
    case 'save_matrix':
        $signIn($makeStaff('admin'), 'admin');
        $page = 'admin/rbac.php';
        $post(['action' => 'save_permissions', 'perm' => ['security' => ['dashboard.view', 'scans.view'], 'drrm' => ['map.manage'], 'student' => ['user.history'], 'employee' => ['user.history', 'user.hotlines']]]);
        $testCheck = static fn() => [rbac_role_permissions($conn, 'security') === ['dashboard.view', 'scans.view'] && rbac_role_permissions($conn, 'drrm') === ['map.manage'] && rbac_role_permissions($conn, 'student') === ['user.history']
            && (int) $conn->query("SELECT COUNT(*) AS c FROM admin_audit_logs WHERE action = 'rbac_permissions_updated'")->fetch_assoc()['c'] >= 1, 'the matrix saves each role and is recorded in the audit log'];
        break;
    case 'locked_cannot_be_granted':
        $signIn($makeStaff('admin'), 'admin');
        $page = 'admin/rbac.php';
        $post(['action' => 'save_permissions', 'perm' => ['security' => ['backup.manage', 'rbac.manage', 'scans.view'], 'admin' => []]]);
        $testCheck = static function () use ($conn): array {
            $_SESSION['admin']['role'] = 'security';
            return [rbac_role_permissions($conn, 'security') === ['scans.view'] && !admin_can('backup.manage') && !admin_can('rbac.manage') && count(rbac_role_permissions($conn, 'admin')) === count(rbac_permission_list('staff')),
                'backups and roles stay Admin-only, and Admin itself cannot be reduced'];
        };
        break;
    case 'reset_role':
        rbac_save_role($conn, 'security', []);
        $signIn($makeStaff('admin'), 'admin');
        $page = 'admin/rbac.php';
        $post(['action' => 'reset_role', 'role' => 'security']);
        $testCheck = static fn() => [rbac_role_permissions($conn, 'security') === array_values(array_intersect(array_keys(rbac_permission_list('staff')), RBAC_DEFAULTS['security'])), 'Reset puts a role back to its defaults'];
        break;
    case 'rbac_page_admin_only':
        $signIn($makeStaff('drrm'), 'drrm');
        $page = 'admin/rbac.php';
        $post(['action' => 'save_permissions', 'perm' => ['drrm' => ['backup.manage', 'users.manage']]]);
        $testCheck = static fn(string $html) => [!in_array('users.manage', rbac_role_permissions($conn, 'drrm'), true) && str_contains($_SESSION['flash']['error'] ?? '', "doesn't have access"), 'only Admins can change roles (DRRM cannot give itself more)'];
        break;
    case 'create_staff':
        $signIn($makeStaff('admin'), 'admin');
        $page = 'admin/rbac.php';
        $post(['action' => 'create_staff', 'username' => "{$prefix}-new", 'first_name' => 'Zz', 'last_name' => 'Guard', 'email' => '', 'role' => 'security', 'password' => 'Temporary pass 1234']);
        $testCheck = static function () use ($conn, $prefix): array {
            $row = $conn->query("SELECT * FROM admins WHERE username = '{$prefix}-new'")->fetch_assoc();
            return [$row && $row['role'] === 'security' && (int) $row['must_change_password'] === 1 && (int) $row['is_active'] === 1 && password_verify('Temporary pass 1234', $row['password_hash']),
                'an Admin creates a Security account that must change its temporary password'];
        };
        break;
    case 'cannot_change_own_role':
        $id = $makeStaff('admin');
        $signIn($id, 'admin');
        $page = 'admin/rbac.php';
        $post(['action' => 'set_role', 'id' => (string) $id, 'role' => 'security']);
        $testCheck = static fn() => [$staffRow($id)['role'] === 'admin' && str_contains($_SESSION['flash']['error'] ?? '', 'own role'), 'nobody can change their own role'];
        break;
    case 'disabled_staff_signed_out':
        $id = $makeStaff('security');
        $conn->query("UPDATE admins SET is_active = 0 WHERE id = {$id}");
        $signIn($id, 'security');
        $page = 'admin/scan_history.php';
        $testCheck = static fn(string $html) => [empty($_SESSION['admin']) && str_contains($_SESSION['flash']['error'] ?? '', 'turned off'), 'a turned-off account is signed out on its next click'];
        break;
    case 'disabled_staff_cannot_sign_in':
        $id = $makeStaff('security');
        $conn->query("UPDATE admins SET is_active = 0 WHERE id = {$id}");
        $page = 'admin/login.php';
        $post(['username' => "{$prefix}-security", 'password' => $password]);
        $testCheck = static fn() => [empty($_SESSION['admin']) && str_contains($_SESSION['flash']['error'] ?? '', 'turned off'), 'a turned-off account cannot sign in'];
        break;
    case 'bell_filtered':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, requested_role, role_request_status) VALUES ('{$prefix}-req', 'x', 'Zz', 'Req', '{$prefix}@example.test', '0', 'Test', 'employee', 'pending')");
        $id = $makeStaff('security');
        $signIn($id, 'security');
        $testCheck = static function () use ($conn, $id): array {
            $counts = admin_notification_counts($conn, $id);
            $items = admin_notification_items($conn, $id);
            return [$counts['roles'] === 0 && !array_filter($items, static fn($item) => $item['group'] === 'roles'), 'Security is not notified about role requests it cannot handle'];
        };
        break;
    case 'user_feature_off':
        rbac_save_role($conn, 'student', ['user.history', 'user.hotlines']);
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role) VALUES ('{$prefix}-stu', 'x', 'Zz', 'Student', '{$prefix}@example.test', '0', 'Test', 'student')");
        $_SESSION['user'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}-stu"];
        $page = 'user/campus_map.php';
        $testCheck = static fn(string $html) => [str_contains($_SESSION['flash']['error'] ?? '', 'turned off') && !str_contains($html, 'campus-map'), 'a student cannot open a feature turned off for students'];
        break;
    case 'user_nav_hides_feature':
        rbac_save_role($conn, 'employee', ['user.history']);
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role) VALUES ('{$prefix}-emp', 'x', 'Zz', 'Employee', '{$prefix}@example.test', '0', 'Test', 'employee')");
        $_SESSION['user'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}-emp"];
        $page = 'user/dashboard.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'href="history.php"') && !str_contains($html, 'href="campus_map.php"') && !str_contains($html, 'href="hotlines.php"'), 'the user sidebar hides features turned off for the role'];
        break;
    case 'search_users':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role) VALUES ('{$prefix}-emp', 'x', 'Zzmarlon', 'Tester', '{$prefix}@example.test', '0', 'BS Testing', 'employee')");
        $userId = (int) $conn->insert_id;
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role) VALUES ('{$prefix}-gone', 'x', 'Zzmarlon', 'Deleted', '{$prefix}-gone@example.test', '0', 'BS Testing', 'student')");
        $conn->query('UPDATE users SET deleted_at = NOW() WHERE id = ' . (int) $conn->insert_id);
        $signIn($makeStaff('admin'), 'admin');
        $page = 'admin/rbac.php';
        $_GET = ['search_users' => '1', 'q' => 'zzmarlon tes'];
        $testCheck = static function (string $html) use ($userId): array {
            $users = json_decode($html, true)['users'] ?? null;
            return [is_array($users) && count($users) === 1 && $users[0]['id'] === $userId && $users[0]['role'] === 'Employee' && $users[0]['department'] === 'BS Testing', 'searching by name finds the student or employee (not deleted accounts)'];
        };
        break;
    case 'search_admin_only':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$prefix}-stu', 'x', 'Zzmarlon', 'Student', '{$prefix}@example.test', '0', 'Test')");
        $signIn($makeStaff('security'), 'security');
        $page = 'admin/rbac.php';
        $_GET = ['search_users' => '1', 'q' => 'Zzmarlon'];
        $testCheck = static fn(string $html) => [!str_contains($html, 'Zzmarlon') && str_contains($_SESSION['flash']['error'] ?? '', "doesn't have access"), 'only Admins can search people to make into staff'];
        break;
    case 'create_staff_from_user':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role, profile_picture) VALUES ('{$prefix}-stu', 'x', 'Zz', 'Student', '{$prefix}@example.test', '0', 'Test', 'student', 'uploads/profile/zz.png')");
        $userId = (int) $conn->insert_id;
        $signIn($makeStaff('admin'), 'admin');
        $page = 'admin/rbac.php';
        $post(['action' => 'create_staff', 'user_id' => (string) $userId, 'username' => "{$prefix}-staff", 'first_name' => 'Zz', 'last_name' => 'Student', 'email' => "{$prefix}-staff@example.test", 'role' => 'drrm', 'password' => 'Temporary pass 1234']);
        $testCheck = static function () use ($conn, $prefix, $userId): array {
            $row = $conn->query("SELECT * FROM admins WHERE username = '{$prefix}-staff'")->fetch_assoc();
            return [$row && (int) $row['linked_user_id'] === $userId && $row['role'] === 'drrm' && $row['profile_picture'] === null && (int) $row['must_change_password'] === 1,
                'a staff account made from a student keeps the link (their photo is copied when the file exists; here it does not, so no broken photo is kept)'];
        };
        break;
    case 'user_linked_once':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$prefix}-stu', 'x', 'Zz', 'Student', '{$prefix}@example.test', '0', 'Test')");
        $userId = (int) $conn->insert_id;
        $first = $makeStaff('security');
        $conn->query("UPDATE admins SET linked_user_id = {$userId} WHERE id = {$first}");
        $signIn($makeStaff('admin'), 'admin');
        $page = 'admin/rbac.php';
        $post(['action' => 'create_staff', 'user_id' => (string) $userId, 'username' => "{$prefix}-again", 'first_name' => 'Zz', 'last_name' => 'Student', 'email' => '', 'role' => 'security', 'password' => 'Temporary pass 1234']);
        $testCheck = static fn() => [!$conn->query("SELECT id FROM admins WHERE username = '{$prefix}-again'")->fetch_assoc() && str_contains($_SESSION['flash']['error'] ?? '', 'already has a staff account'), 'a person can only be linked to one staff account'];
        break;
    case 'scanner_only_scans':
        $signIn($makeStaff('scanner'), 'scanner');
        $testCheck = static fn() => [admin_can('scanner.use') && !admin_can('scans.view') && !admin_can('dashboard.view') && !admin_can('users.view') && !admin_can('occupancy.view')
            && rbac_first_page() === 'scanner.php' && staff_scanner_only(), 'a Scanner account can scan and do nothing else'];
        break;
    case 'scanner_page_has_no_history':
        $signIn($makeStaff('scanner'), 'scanner');
        $page = 'admin/scanner.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'data-scan-queue-form') && !str_contains($html, 'scan_history.php') && !str_contains($html, 'Recent scans')
            && !str_contains($html, 'Entries today') && !str_contains($html, 'topbar-search') && !str_contains($html, 'href="dashboard.php"') && str_contains($html, 'Scanner staff'),
            'the Scanner sees the scanner only: no recent scans, totals, history links, search or other pages'];
        break;
    case 'scanner_blocked_elsewhere':
        $signIn($makeStaff('scanner'), 'scanner');
        $page = 'admin/scan_history.php';
        // require_admin() redirects before the page prints anything (CLI has no headers to read).
        $testCheck = static fn(string $html) => [trim($html) === '' && empty($_SESSION['flash']['error']),
            'a Scanner account opening Scan History is sent back to the scanner'];
        break;
    case 'scanner_endpoint_refused':
        $signIn($makeStaff('scanner'), 'scanner');
        $page = 'admin/scan_events.php';
        $_SERVER['HTTP_ACCEPT'] = 'text/event-stream';
        $testCheck = static fn(string $html) => [str_contains($html, '"ok":false') && str_contains($html, 'only use the RFID scanner'), 'live scan feeds refuse Scanner accounts'];
        break;
    case 'scanner_cannot_be_widened':
        $signIn($makeStaff('admin'), 'admin');
        $page = 'admin/rbac.php';
        $post(['action' => 'save_permissions', 'perm' => ['scanner' => ['scans.view', 'dashboard.view', 'scanner.use'], 'security' => ['scans.view']]]);
        $testCheck = static fn() => [rbac_role_permissions($conn, 'scanner') === ['scanner.use'] && rbac_save_role($conn, 'scanner', ['scans.view']) === []
            && (int) $conn->query("SELECT COUNT(*) AS c FROM role_permissions WHERE role = 'scanner'")->fetch_assoc()['c'] === 0, 'the Scanner role is fixed: Roles & access cannot add to it'];
        break;
    case 'create_scanner_from_users_page':
        // User Management's "Add user → Scanner" posts these fields (the Add user form's names) to Roles & access.
        $signIn($makeStaff('admin'), 'admin');
        $page = 'admin/rbac.php';
        $post(['action' => 'create_staff', 'account_role' => 'scanner', 'role' => 'scanner', 'first_name' => 'Main Gate', 'last_name' => 'Scanner', 'username' => "{$prefix}-gate", 'email' => '', 'password' => 'abcd-efgh-jkmn-42']);
        $testCheck = static function () use ($conn, $prefix): array {
            $row = $conn->query("SELECT * FROM admins WHERE username = '{$prefix}-gate'")->fetch_assoc();
            return [$row && $row['role'] === 'scanner' && (int) $row['must_change_password'] === 1 && password_verify('abcd-efgh-jkmn-42', $row['password_hash']),
                'a Scanner account can be made from User Management (posted to Roles & access)'];
        };
        break;
    case 'scanner_offline_no_log':
        $signIn($makeStaff('scanner'), 'scanner');
        $page = 'admin/offline_scanner.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'data-osc-form') && preg_match('/class="card osc-log"[^>]*hidden/', $html) === 1, 'the offline scanner hides its tap log from Scanner accounts'];
        break;
}
if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
