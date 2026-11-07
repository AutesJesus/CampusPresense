<?php
/**
 * "Remember me" for the student / employee portal: stay signed in on this device for REMEMBER_DAYS, even after
 * closing the browser or the phone app.
 * The cookie holds "<selector>:<validator>"; the server keeps the selector and only a SHA-256 of the validator,
 * so a copy of the database can't be used to sign in. Signing out forgets this device; changing the password
 * forgets every other device; blocked or deleted accounts can't come back in.
 * Staff get the same for STAFF_REMEMBER_DAYS (a week): their own cookie and admin_remember_tokens table; turning the
 * account off, a password change or reset, or lockdown ends it. Both tables are created in db.php.
 */
const REMEMBER_COOKIE = 'campus_remember';
const REMEMBER_DAYS = 30;
const STAFF_REMEMBER_COOKIE = 'campus_staff_remember';
const STAFF_REMEMBER_DAYS = 7;

function remember_cookie_set(string $value, int $expires, string $name = REMEMBER_COOKIE): void
{
    if (PHP_SAPI === 'cli') { if ($expires < time()) unset($_COOKIE[$name]); else $_COOKIE[$name] = $value; return; }
    setcookie($name, $value, [
        'expires' => $expires,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    if ($expires < time()) unset($_COOKIE[$name]); else $_COOKIE[$name] = $value;
}

/** Remembers this device for the signed-in user (call right after a successful sign-in). */
function remember_issue(mysqli $conn, int $userId): void
{
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $hash = hash('sha256', $validator);
    $expires = time() + REMEMBER_DAYS * 86400;
    $expiresAt = date('Y-m-d H:i:s', $expires);
    $agent = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 190);
    $stmt = $conn->prepare('INSERT INTO user_remember_tokens (user_id, selector, validator_hash, expires_at, user_agent) VALUES (?, ?, ?, ?, ?)');
    $stmt->bind_param('issss', $userId, $selector, $hash, $expiresAt, $agent);
    $stmt->execute();
    $stmt->close();
    remember_cookie_set($selector . ':' . $validator, $expires);
}

/** After any finished sign-in: remember the device if the person ticked "Remember me". */
function remember_after_sign_in(mysqli $conn, int $userId): void
{
    if (!empty($_SESSION['remember_wanted'])) remember_issue($conn, $userId);
    unset($_SESSION['remember_wanted']);
}

/** The token row for the cookie on this request, if it's valid. */
function remember_lookup(mysqli $conn): ?array
{
    $cookie = (string) ($_COOKIE[REMEMBER_COOKIE] ?? '');
    if (!preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $cookie, $m)) return null;
    $stmt = $conn->prepare('SELECT t.id, t.user_id, t.validator_hash, t.expires_at, u.username, u.first_name, u.last_name, u.is_banned, u.deleted_at
        FROM user_remember_tokens t JOIN users u ON u.id = t.user_id WHERE t.selector = ? LIMIT 1');
    $stmt->bind_param('s', $m[1]);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row || !hash_equals($row['validator_hash'], hash('sha256', $m[2]))) return null;
    if (strtotime($row['expires_at']) < time() || !empty($row['is_banned']) || $row['deleted_at'] !== null) return null;
    return $row;
}

/** No session but a valid "remember me" cookie: sign the person back in. Bad or stale cookies are removed. */
function remember_restore(mysqli $conn): void
{
    if (current_user() || empty($_COOKIE[REMEMBER_COOKIE])) return;
    $row = remember_lookup($conn);
    if (!$row) { remember_cookie_set('', time() - 3600); return; }
    session_regenerate_id(true);
    unset($_SESSION['_csrf_token']);
    $_SESSION['user'] = ['id' => (int) $row['user_id'], 'username' => $row['username'], 'first_name' => $row['first_name'], 'last_name' => $row['last_name']];
    unset($_SESSION['staff_user_admin_id']);
    $id = (int) $row['id'];
    $conn->query("UPDATE user_remember_tokens SET last_used_at = NOW() WHERE id = {$id}");
}

/** Signing out: forget this device. */
function remember_forget_current(mysqli $conn): void
{
    $cookie = (string) ($_COOKIE[REMEMBER_COOKIE] ?? '');
    if (preg_match('/^([a-f0-9]{24}):/', $cookie, $m)) {
        $stmt = $conn->prepare('DELETE FROM user_remember_tokens WHERE selector = ?');
        $stmt->bind_param('s', $m[1]);
        $stmt->execute();
        $stmt->close();
    }
    if ($cookie !== '') remember_cookie_set('', time() - 3600);
}

/** New password: forget every remembered device; this one stays remembered if it was. */
function remember_forget_all(mysqli $conn, int $userId, bool $keepThisDevice = true): void
{
    $wasRemembered = $keepThisDevice && remember_lookup($conn) !== null;
    $stmt = $conn->prepare('DELETE FROM user_remember_tokens WHERE user_id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
    if ($wasRemembered) remember_issue($conn, $userId);
    elseif (!empty($_COOKIE[REMEMBER_COOKIE])) remember_cookie_set('', time() - 3600);
}

// ---------- Staff console: "Remember me" for a week ----------

/** Remembers this device for the signed-in staff account (call right after a successful staff sign-in). */
function staff_remember_issue(mysqli $conn, int $adminId): void
{
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $hash = hash('sha256', $validator);
    $expires = time() + STAFF_REMEMBER_DAYS * 86400;
    $expiresAt = date('Y-m-d H:i:s', $expires);
    $agent = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 190);
    $stmt = $conn->prepare('INSERT INTO admin_remember_tokens (admin_id, selector, validator_hash, expires_at, user_agent) VALUES (?, ?, ?, ?, ?)');
    $stmt->bind_param('issss', $adminId, $selector, $hash, $expiresAt, $agent);
    $stmt->execute();
    $stmt->close();
    remember_cookie_set($selector . ':' . $validator, $expires, STAFF_REMEMBER_COOKIE);
}

/** After a finished staff sign-in (password, or password and email code): remember it if "Remember me" was ticked. */
function staff_remember_after_sign_in(mysqli $conn, int $adminId): void
{
    if (!empty($_SESSION['staff_remember_wanted'])) staff_remember_issue($conn, $adminId);
    unset($_SESSION['staff_remember_wanted']);
}

/** The staff token row for the cookie on this request, if it's valid and the account may still sign in. */
function staff_remember_lookup(mysqli $conn): ?array
{
    $cookie = (string) ($_COOKIE[STAFF_REMEMBER_COOKIE] ?? '');
    if (!preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $cookie, $m)) return null;
    $stmt = $conn->prepare('SELECT t.id, t.admin_id, t.validator_hash, t.expires_at, a.username, a.role, a.is_active, a.must_change_password
        FROM admin_remember_tokens t JOIN admins a ON a.id = t.admin_id WHERE t.selector = ? LIMIT 1');
    $stmt->bind_param('s', $m[1]);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row || !hash_equals($row['validator_hash'], hash('sha256', $m[2]))) return null;
    if (strtotime($row['expires_at']) < time() || empty($row['is_active'])) return null;
    // Lockdown: only Admins may use the console, so nobody else comes back in by cookie either.
    if ($row['role'] !== 'admin' && lockdown_on($conn, 'lockdown.staff_admins_only')) return null;
    return $row;
}

/** No staff session but a valid staff cookie: sign the staff member back in (audit-logged). Bad cookies are removed. */
function staff_remember_restore(mysqli $conn): void
{
    if (current_admin() || empty($_COOKIE[STAFF_REMEMBER_COOKIE])) return;
    $row = staff_remember_lookup($conn);
    if (!$row) { staff_remember_forget_current($conn); return; }
    session_regenerate_id(true);
    unset($_SESSION['_csrf_token']);
    $_SESSION['admin'] = ['id' => (int) $row['admin_id'], 'username' => $row['username'], 'must_change_password' => (int) $row['must_change_password'], 'role' => (string) $row['role']];
    $id = (int) $row['id'];
    $conn->query("UPDATE admin_remember_tokens SET last_used_at = NOW() WHERE id = {$id}");
    admin_audit_log($conn, 'admin_login', 'admin', (int) $row['admin_id'], ['remembered_device' => 'yes']);
}

/** Signing out (or the account can't use the console any more): forget this device's staff sign-in. */
function staff_remember_forget_current(mysqli $conn): void
{
    $cookie = (string) ($_COOKIE[STAFF_REMEMBER_COOKIE] ?? '');
    if (preg_match('/^([a-f0-9]{24}):/', $cookie, $m)) {
        $stmt = $conn->prepare('DELETE FROM admin_remember_tokens WHERE selector = ?');
        $stmt->bind_param('s', $m[1]);
        $stmt->execute();
        $stmt->close();
    }
    if ($cookie !== '') remember_cookie_set('', time() - 3600, STAFF_REMEMBER_COOKIE);
}

/**
 * A staff account's password changed, was reset, or the account was turned off: forget all its remembered devices.
 * $keepThisDevice: the staff member changed their own password here, so this device stays remembered if it was.
 */
function staff_remember_forget_all(mysqli $conn, int $adminId, bool $keepThisDevice = false): void
{
    $current = $keepThisDevice ? staff_remember_lookup($conn) : null;
    $wasRemembered = $current !== null && (int) $current['admin_id'] === $adminId;
    $stmt = $conn->prepare('DELETE FROM admin_remember_tokens WHERE admin_id = ?');
    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    $stmt->close();
    if ($wasRemembered) staff_remember_issue($conn, $adminId);
}
