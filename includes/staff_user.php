<?php
/** Staff use only their own campus account, identified by account IDs; a shared email never links accounts. */
function staff_user_role_allowed(string $role): bool
{
    return in_array($role, ['admin', 'security', 'drrm'], true);
}

/** Installed user apps deliberately block /admin/. Keep their staff sign-in screens inside /user/. */
function staff_user_route(string $screen): string
{
    $app = is_user_app();
    return '/CampusPresense_2.0/' . match ($screen) {
        'profile' => $app ? 'user/staff_profile.php' : 'admin/user_portal.php',
        'verify' => $app ? 'user/staff_verify.php' : 'admin/verify_login.php',
        'password' => $app ? 'user/staff_password.php' : 'admin/settings.php#security',
        'login' => $app ? 'login.php' : 'admin/login.php?portal=user',
    };
}

/** Route staff credentials from the campus form through the same staff authentication and lockouts. */
function staff_user_login_candidate(mysqli $conn, string $typedLogin, string $password): ?array
{
    $stmt = $conn->prepare("SELECT id, username, password_hash, linked_user_id FROM admins WHERE username = ? AND role IN ('admin', 'security', 'drrm') LIMIT 1");
    $stmt->bind_param('s', $typedLogin); $stmt->execute();
    $staff = $stmt->get_result()->fetch_assoc();
    if (!$staff) return null;
    // Separate accounts can also share a username across the two portals. A valid campus password
    // still selects that campus account; failed guesses must count for both accounts.
    $number = id_number_normalize($typedLogin);
    $stmt = $conn->prepare('SELECT id, username, password_hash FROM users WHERE (username = ? OR id_number = ?) AND deleted_at IS NULL ORDER BY username = ? DESC LIMIT 1');
    $stmt->bind_param('sss', $typedLogin, $number, $typedLogin); $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $staffGuard = auth_guard_status($conn, 'admin', $staff['username']);
    $userGuard = $user ? auth_guard_status($conn, 'user', $user['username']) : null;
    $isOwnProfile = $user && (int) $user['id'] === (int) $staff['linked_user_id'];
    if ($staffGuard['locked'] && (!$user || $isOwnProfile || $userGuard['locked'])) return $staff;
    // Check the robot challenge before testing either password. A Turnstile token is single-use,
    // so the selected sign-in flow reuses this validation for this request only.
    [$humanOk, $humanMessage] = captcha_verify('login_user', captcha_needed_for_login($staffGuard) || ($userGuard && captcha_needed_for_login($userGuard)), true, 0);
    if (!$humanOk) {
        $_SESSION['captcha_login']['user'] = true;
        $_SESSION['auth_last_username']['user'] = $typedLogin;
        flash('error', $humanMessage);
        redirect('/CampusPresense_2.0/login.php');
    }
    if (!defined('CAMPUS_LOGIN_CAPTCHA_VERIFIED')) define('CAMPUS_LOGIN_CAPTCHA_VERIFIED', true);
    if (!$staffGuard['locked'] && password_verify($password, $staff['password_hash'])) return $staff;
    if ($user) {
        if ($isOwnProfile) return $staff;
        if (!$userGuard['locked']) {
            if (password_verify($password, $user['password_hash'])) return null;
            record_auth_attempt($conn, 'user', $user['username'], false);
        }
    }
    return $staff;
}

/** Retire links created by the old email-only matcher; an email match never establishes staff identity. */
function staff_user_repair_legacy_email_links(mysqli $conn): void
{
    $candidates = $conn->query("SELECT a.id, a.linked_user_id, l.details FROM admins a
        JOIN admin_audit_logs l ON l.id = (SELECT MAX(x.id) FROM admin_audit_logs x
            WHERE x.admin_id = a.id AND x.action = 'staff_user_profile_linked' AND x.entity_type = 'user')
        AND l.entity_id = a.linked_user_id WHERE a.linked_user_id IS NOT NULL")->fetch_all(MYSQLI_ASSOC);
    foreach ($candidates as $candidate) {
        $details = json_decode((string) $candidate['details'], true);
        if (($details['method'] ?? '') !== 'staff account email') continue;
        db_begin($conn);
        try {
            $staffId = (int) $candidate['id'];
            $stmt = $conn->prepare('SELECT linked_user_id FROM admins WHERE id = ? FOR UPDATE');
            $stmt->bind_param('i', $staffId); $stmt->execute();
            $userId = (int) ($stmt->get_result()->fetch_assoc()['linked_user_id'] ?? 0);
            // Recheck after taking the lock so a newer intentional link is never removed.
            $stmt = $conn->prepare("SELECT entity_id, details FROM admin_audit_logs WHERE admin_id = ? AND action = 'staff_user_profile_linked' AND entity_type = 'user' ORDER BY id DESC LIMIT 1");
            $stmt->bind_param('i', $staffId); $stmt->execute();
            $latest = $stmt->get_result()->fetch_assoc();
            $latestDetails = json_decode((string) ($latest['details'] ?? ''), true);
            if ($userId && $userId === (int) ($latest['entity_id'] ?? 0) && ($latestDetails['method'] ?? '') === 'staff account email') {
                $stmt = $conn->prepare('UPDATE admins SET linked_user_id = NULL WHERE id = ?');
                $stmt->bind_param('i', $staffId); $stmt->execute();
                admin_audit_log($conn, 'staff_user_email_link_removed', 'admin', $staffId, ['user_id' => $userId, 'reason' => 'email match does not establish staff identity']);
            }
            db_commit($conn);
        } catch (Throwable $error) {
            db_rollback($conn);
            throw $error;
        }
    }
}

/** Keep the personal account's campus role consistent with its assigned staff role. */
function staff_user_enforce_employee(mysqli $conn): void
{
    $conn->query("UPDATE users u JOIN admins a ON a.linked_user_id = u.id
        SET u.account_role = 'employee', u.requested_role = 'employee', u.role_request_status = 'approved', u.year_level = NULL
        WHERE a.role IN ('admin', 'security', 'drrm') AND u.deleted_at IS NULL
        AND (u.account_role <> 'employee' OR u.requested_role <> 'employee' OR u.role_request_status <> 'approved' OR u.year_level IS NOT NULL)");
}

function staff_user_badge(?string $role): string
{
    if (!$role || !staff_user_role_allowed($role)) return '';
    return '<span class="role-badge staff-role-tag staff-role-tag-' . $role . '" title="Campus staff role">' . strtoupper($role) . '</span>';
}

function staff_user_linked_role(mysqli $conn, int $userId): ?string
{
    $stmt = $conn->prepare("SELECT role FROM admins WHERE linked_user_id = ? AND role IN ('admin', 'security', 'drrm') LIMIT 1");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc()['role'] ?? null;
}

function staff_user_account(mysqli $conn, int $adminId): ?array
{
    $stmt = $conn->prepare('SELECT u.* FROM admins a JOIN users u ON u.id = a.linked_user_id WHERE a.id = ? LIMIT 1');
    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

/** Detach the current staff member's profile without changing or deleting the campus account. */
function staff_user_detach(mysqli $conn): ?string
{
    $adminId = (int) (current_admin()['id'] ?? 0);
    db_begin($conn);
    try {
        $stmt = $conn->prepare('SELECT role, is_active, must_change_password, linked_user_id FROM admins WHERE id = ? FOR UPDATE');
        $stmt->bind_param('i', $adminId); $stmt->execute();
        $staff = $stmt->get_result()->fetch_assoc();
        if (!$staff || !$staff['is_active'] || $staff['must_change_password'] || !staff_user_role_allowed($staff['role'])) throw new RuntimeException('This staff account cannot change its campus profile.');
        $oldId = (int) $staff['linked_user_id'];
        if (!$oldId) throw new RuntimeException('No campus profile is linked.');
        $stmt = $conn->prepare('UPDATE admins SET linked_user_id = NULL WHERE id = ?');
        $stmt->bind_param('i', $adminId); $stmt->execute();
        admin_audit_log($conn, 'staff_user_profile_detached', 'user', $oldId);
        db_commit($conn);
        if ((int) (current_user()['id'] ?? 0) === $oldId) {
            remember_forget_current($conn);
            unset($_SESSION['user'], $_SESSION['staff_user_admin_id']);
            session_regenerate_id(true);
            unset($_SESSION['_csrf_token']);
        }
        return null;
    } catch (Throwable $error) {
        db_rollback($conn);
        if ($error instanceof RuntimeException && !($error instanceof mysqli_sql_exception)) return $error->getMessage();
        throw $error;
    }
}

function staff_user_session_valid(mysqli $conn): bool
{
    $adminId = (int) ($_SESSION['staff_user_admin_id'] ?? 0);
    if (!$adminId || (int) (current_admin()['id'] ?? 0) !== $adminId) return false;
    $stmt = $conn->prepare('SELECT role, is_active, must_change_password, linked_user_id FROM admins WHERE id = ?');
    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    $staff = $stmt->get_result()->fetch_assoc();
    return $staff && staff_user_role_allowed($staff['role']) && $staff['is_active'] && !$staff['must_change_password']
        && (int) $staff['linked_user_id'] === (int) (current_user()['id'] ?? 0)
        && !($staff['role'] !== 'admin' && lockdown_on($conn, 'lockdown.staff_admins_only'));
}

function staff_user_open(mysqli $conn): void
{
    staff_user_enforce_employee($conn);
    $adminId = (int) (current_admin()['id'] ?? 0);
    $user = staff_user_account($conn, $adminId);
    if (!$user || $user['deleted_at'] || $user['is_banned'] || lockdown_on($conn, 'lockdown.user_signin')) {
        throw new RuntimeException('Your campus profile is unavailable or campus sign-in is paused.');
    }
    if (current_user() && (int) current_user()['id'] !== (int) $user['id']) {
        throw new RuntimeException('Sign out of the other campus account before opening your staff profile.');
    }
    $_SESSION['staff_user_admin_id'] = $adminId;
    $_SESSION['user'] = ['id' => (int) $user['id'], 'username' => $user['username'], 'first_name' => $user['first_name'], 'last_name' => $user['last_name']];
    if (!staff_user_session_valid($conn)) {
        unset($_SESSION['user'], $_SESSION['staff_user_admin_id']);
        throw new RuntimeException('This staff account cannot open the user portal.');
    }
    // This session remains backed by the staff login and its two-step check, never a separate user cookie.
    remember_forget_current($conn);
    session_regenerate_id(true);
    unset($_SESSION['_csrf_token']);
    admin_audit_log($conn, 'staff_user_portal_opened', 'user', (int) $user['id']);
}

/** Creates a personal employee profile or links the campus account already authenticated in this session. */
function staff_user_setup(mysqli $conn, array $fields, bool $linkCurrent = false): ?string
{
    if (lockdown_on($conn, 'lockdown.user_signin')) return 'Campus sign-in is paused. Try again when it reopens.';
    $adminId = (int) (current_admin()['id'] ?? 0);
    db_begin($conn);
    try {
        $stmt = $conn->prepare('SELECT * FROM admins WHERE id = ? FOR UPDATE');
        $stmt->bind_param('i', $adminId);
        $stmt->execute();
        $staff = $stmt->get_result()->fetch_assoc();
        if (!$staff || !$staff['is_active'] || $staff['must_change_password'] || !staff_user_role_allowed($staff['role'])) {
            throw new RuntimeException('This staff account cannot create a campus profile.');
        }
        if ($staff['linked_user_id']) throw new RuntimeException('Your staff account already has a linked campus profile.');
        if ($linkCurrent) {
            $userId = (int) (current_user()['id'] ?? 0);
            $stmt = $conn->prepare('SELECT id FROM users WHERE id = ? AND deleted_at IS NULL AND is_banned = 0 FOR UPDATE');
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            if (!$stmt->get_result()->fetch_assoc()) throw new RuntimeException('Sign in to your own campus account before linking it.');
        } else {
            $first = trim((string) ($fields['first_name'] ?? ''));
            $last = trim((string) ($fields['last_name'] ?? ''));
            $email = trim((string) ($fields['email'] ?? ''));
            $phone = trim((string) ($fields['phone'] ?? ''));
            $department = trim((string) ($fields['department'] ?? ''));
            if ($first === '' || $last === '' || mb_strlen($first) > 80 || mb_strlen($last) > 80
                || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120 || strlen($phone) > 30 || $department === '' || mb_strlen($department) > 150) {
                throw new RuntimeException('Enter your first and last name, a valid email and department. Phone number is optional.');
            }
            $username = $staff['username'];
            $taken = $conn->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
            $taken->bind_param('s', $username);
            $taken->execute();
            if ($taken->get_result()->fetch_assoc()) $username = 'staff.' . $adminId . '.' . bin2hex(random_bytes(4));
            // A random, unknown user password prevents a second login from bypassing staff authentication.
            $password = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
            $photo = $staff['profile_picture'];
            $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role, profile_picture) VALUES (?, ?, ?, ?, ?, ?, ?, 'employee', ?)");
            $stmt->bind_param('ssssssss', $username, $password, $first, $last, $email, $phone, $department, $photo);
            $stmt->execute();
            $userId = (int) $conn->insert_id;
        }
        $stmt = $conn->prepare('UPDATE admins SET linked_user_id = ? WHERE id = ?');
        $stmt->bind_param('ii', $userId, $adminId);
        $stmt->execute();
        admin_audit_log($conn, 'staff_user_profile_linked', 'user', $userId, ['existing_account' => $linkCurrent]);
        staff_user_enforce_employee($conn);
        db_commit($conn);
        if (!$linkCurrent && current_user()) {
            remember_forget_current($conn);
            unset($_SESSION['user'], $_SESSION['staff_user_admin_id'], $_SESSION['push_token']);
        }
        return null;
    } catch (Throwable $error) {
        db_rollback($conn);
        if ($error instanceof mysqli_sql_exception && $error->getCode() === 1062) {
            return 'That username or campus account is already in use. Contact an administrator.';
        }
        if ($error instanceof RuntimeException && !($error instanceof mysqli_sql_exception)) return $error->getMessage();
        throw $error;
    }
}
