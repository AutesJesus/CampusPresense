<?php
/** Staff use only their own campus account, linked through an authenticated session or verified email. */
function staff_user_role_allowed(string $role): bool
{
    return in_array($role, ['admin', 'security', 'drrm'], true);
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

function staff_user_existing_email(mysqli $conn, string $email): ?array
{
    $stmt = $conn->prepare('SELECT id, email FROM users WHERE email = ? LIMIT 1');
    $stmt->bind_param('s', $email);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

/** A match proposes linking; only a code delivered to that campus account can authorize it. */
function staff_user_link_request(mysqli $conn, string $email): ?string
{
    $adminId = (int) (current_admin()['id'] ?? 0);
    $guard = auth_guard_status($conn, 'staff_link', 'staff-' . $adminId);
    if ($guard['locked']) return 'Please try linking again in ' . auth_wait_text((int) $guard['retryAfter']) . '.';
    if (lockdown_on($conn, 'lockdown.user_signin')) return 'Campus sign-in is paused. Try again when it reopens.';
    $stmt = $conn->prepare("SELECT id FROM admins WHERE id = ? AND is_active = 1 AND must_change_password = 0 AND linked_user_id IS NULL AND role IN ('admin', 'security', 'drrm')");
    $stmt->bind_param('i', $adminId); $stmt->execute();
    if (!$stmt->get_result()->fetch_assoc()) return 'This staff account cannot link a campus profile.';
    $stmt = $conn->prepare('SELECT u.id, u.email FROM users u WHERE u.email = ? AND u.is_banned = 0 AND u.deleted_at IS NULL
        AND NOT EXISTS (SELECT 1 FROM admins a WHERE a.linked_user_id = u.id) LIMIT 1');
    $email = trim($email);
    $stmt->bind_param('s', $email); $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    if (!$user) return 'That campus account is unavailable or already linked to staff. Contact an administrator.';
    if (current_user() && (int) current_user()['id'] !== (int) $user['id']) return 'Use the campus account already signed in, or sign out of it before linking another.';
    $purpose = 'link.' . $user['id'] . '.' . substr(hash('sha256', $user['email']), 0, 8);
    $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM admin_email_challenges WHERE admin_id = ? AND purpose LIKE 'link.%' AND created_at > NOW() - INTERVAL 10 MINUTE");
    $stmt->bind_param('i', $adminId); $stmt->execute();
    if ((int) $stmt->get_result()->fetch_assoc()['n'] >= 5) return 'Too many linking codes requested. Wait 10 minutes and try again.';
    $challenge = campus_admin_email_code($conn, $adminId, $user['email'], $purpose, 'Link your campus profile',
        'You requested to link this Campus Presence account to your staff login. Enter this code on the campus profile setup screen.');
    if (!$challenge) return 'We could not send a linking code. Try again, or sign in to your existing campus account and return here to link it.';
    $_SESSION['staff_user_link'] = ['admin_id' => $adminId, 'user_id' => (int) $user['id'], 'email' => $user['email'], 'challenge_id' => $challenge, 'purpose' => $purpose];
    return null;
}

function staff_user_link_verify(mysqli $conn, string $code): ?string
{
    $pending = $_SESSION['staff_user_link'] ?? [];
    $adminId = (int) (current_admin()['id'] ?? 0);
    if (!$pending || (int) $pending['admin_id'] !== $adminId) return 'Request a new linking code first.';
    $guard = auth_guard_status($conn, 'staff_link', 'staff-' . $adminId);
    if ($guard['locked']) return 'Please try linking again in ' . auth_wait_text((int) $guard['retryAfter']) . '.';
    if (lockdown_on($conn, 'lockdown.user_signin')) return 'Campus sign-in is paused. Try again when it reopens.';
    db_begin($conn);
    try {
        $stmt = $conn->prepare('SELECT * FROM admins WHERE id = ? FOR UPDATE');
        $stmt->bind_param('i', $adminId); $stmt->execute();
        $staff = $stmt->get_result()->fetch_assoc();
        if (!$staff || !$staff['is_active'] || $staff['must_change_password'] || !staff_user_role_allowed($staff['role']) || $staff['linked_user_id']) {
            throw new RuntimeException('This staff account cannot link a campus profile.');
        }
        $userId = (int) $pending['user_id'];
        $stmt = $conn->prepare('SELECT id, email, is_banned, deleted_at FROM users WHERE id = ? FOR UPDATE');
        $stmt->bind_param('i', $userId); $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        if (!$user || $user['email'] !== $pending['email'] || $user['is_banned'] || $user['deleted_at']) {
            throw new RuntimeException('That campus account changed or is unavailable. Request a new code.');
        }
        if (current_user() && (int) current_user()['id'] !== $userId) throw new RuntimeException('Another campus account is signed in. Sign out of it before linking.');
        if (!campus_admin_check_code($conn, (int) $pending['challenge_id'], $adminId, $pending['purpose'], trim($code))) {
            record_auth_attempt($conn, 'staff_link', 'staff-' . $adminId, false);
            db_commit($conn); // Keep the failed-code counter even when linking is refused.
            return 'That code is wrong or expired. Use the newest email, or request a new code.';
        }
        $stmt = $conn->prepare('UPDATE admins SET linked_user_id = ? WHERE id = ?');
        $stmt->bind_param('ii', $userId, $adminId); $stmt->execute();
        $stmt = $conn->prepare('UPDATE users SET email_verified_at = COALESCE(email_verified_at, NOW()) WHERE id = ?');
        $stmt->bind_param('i', $userId); $stmt->execute();
        staff_user_enforce_employee($conn);
        admin_audit_log($conn, 'staff_user_profile_linked', 'user', $userId, ['verification' => 'email code']);
        record_auth_attempt($conn, 'staff_link', 'staff-' . $adminId, true);
        db_commit($conn);
        unset($_SESSION['staff_user_link']);
        return null;
    } catch (Throwable $error) {
        db_rollback($conn);
        if ($error instanceof mysqli_sql_exception && $error->getCode() === 1062) return 'That campus account is already linked to another staff account.';
        if ($error instanceof RuntimeException && !($error instanceof mysqli_sql_exception)) return $error->getMessage();
        throw $error;
    }
}

function staff_user_account(mysqli $conn, int $adminId): ?array
{
    $stmt = $conn->prepare('SELECT u.* FROM admins a JOIN users u ON u.id = a.linked_user_id WHERE a.id = ? LIMIT 1');
    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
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
        return null;
    } catch (Throwable $error) {
        db_rollback($conn);
        if ($error instanceof mysqli_sql_exception && $error->getCode() === 1062) {
            return 'That email or campus account is already in use. Sign in to your existing campus account to link it, or contact an administrator.';
        }
        if ($error instanceof RuntimeException && !($error instanceof mysqli_sql_exception)) return $error->getMessage();
        throw $error;
    }
}
