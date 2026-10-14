<?php
/**
 * "Remember me" for the student / employee portal: stay signed in on this device for REMEMBER_DAYS, even after
 * closing the browser or the phone app.
 * The cookie holds "<selector>:<validator>"; the server keeps the selector and only a SHA-256 of the validator,
 * so a copy of the database can't be used to sign in. Signing out forgets this device; changing the password
 * forgets every other device; blocked or deleted accounts can't come back in. Staff sign-ins are not remembered.
 * The user_remember_tokens table is created in db.php.
 */
const REMEMBER_COOKIE = 'campus_remember';
const REMEMBER_DAYS = 30;

function remember_cookie_set(string $value, int $expires): void
{
    if (PHP_SAPI === 'cli') { $_COOKIE[REMEMBER_COOKIE] = $value; return; }
    setcookie(REMEMBER_COOKIE, $value, [
        'expires' => $expires,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    if ($expires < time()) unset($_COOKIE[REMEMBER_COOKIE]); else $_COOKIE[REMEMBER_COOKIE] = $value;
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
