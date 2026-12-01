<?php
if (session_status() === PHP_SESSION_NONE) {
    if (PHP_SAPI === 'cli') {
        session_save_path(sys_get_temp_dir());
    }
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/env_config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/push.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/admin_ui.php';
require_once __DIR__ . '/notification_center.php';
require_once __DIR__ . '/campus_safety.php';
require_once __DIR__ . '/hotlines.php';
require_once __DIR__ . '/tickets.php';
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/occupancy.php';
require_once __DIR__ . '/adviser.php';
require_once __DIR__ . '/occupancy_history.php';
require_once __DIR__ . '/drill_report.php';
require_once __DIR__ . '/map_lock.php';
require_once __DIR__ . '/captcha.php';
require_once __DIR__ . '/id_number.php';
require_once __DIR__ . '/rfid_claim.php';
require_once __DIR__ . '/legal.php';
require_once __DIR__ . '/page_head.php';
require_once __DIR__ . '/logout_dialog.php';
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/analytics_v2.php';
require_once __DIR__ . '/system_settings.php';
require_once __DIR__ . '/data_reset.php';
require_once __DIR__ . '/programs.php';
require_once __DIR__ . '/accessibility.php';
require_once __DIR__ . '/usability.php';
require_once __DIR__ . '/mobile_app.php';
require_once __DIR__ . '/credits.php';
require_once __DIR__ . '/scans.php';
require_once __DIR__ . '/temporary_users.php';
require_once __DIR__ . '/presence.php';
require_once __DIR__ . '/remember.php';
require_once __DIR__ . '/staff_user.php';

function redirect(string $path): void
{
    header('Location: ' . $path);
    exit;
}

function flash(string $key, ?string $message = null): ?string
{
    if ($message !== null) {
        $_SESSION['flash'][$key] = $message;
        return null;
    }

    $value = $_SESSION['flash'][$key] ?? null;
    unset($_SESSION['flash'][$key]);
    return $value;
}

/**
 * Transaction helpers. MySQL silently commits an open transaction when another one starts, so when
 * a caller (the test suites) already holds a transaction, nested work uses a savepoint instead.
 */
function db_begin(mysqli $conn): void
{
    if (!empty($GLOBALS['campus_db_outer_transaction'])) {
        $conn->query('SAVEPOINT campus_nested');
        return;
    }
    $conn->begin_transaction();
}

function db_commit(mysqli $conn): void
{
    if (!empty($GLOBALS['campus_db_outer_transaction'])) {
        $conn->query('RELEASE SAVEPOINT campus_nested');
        return;
    }
    $conn->commit();
}

function db_rollback(mysqli $conn): void
{
    if (!empty($GLOBALS['campus_db_outer_transaction'])) {
        $conn->query('ROLLBACK TO SAVEPOINT campus_nested');
        return;
    }
    $conn->rollback();
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function current_admin(): ?array
{
    return $_SESSION['admin'] ?? null;
}

function csrf_token(): string
{
    if (empty($_SESSION['_csrf_token'])) {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf_token'];
}

function admin_audit_log(mysqli $conn, string $action, string $entityType, ?int $entityId, array $details = []): void
{
    $adminId = current_admin()['id'] ?? null;
    $encodedDetails = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $ipAddress = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);
    $stmt = $conn->prepare('INSERT INTO admin_audit_logs (admin_id, action, entity_type, entity_id, details, ip_address) VALUES (?, ?, ?, ?, ?, NULLIF(?, \'\'))');
    $stmt->bind_param('ississ', $adminId, $action, $entityType, $entityId, $encodedDetails, $ipAddress);
    $stmt->execute();
    $stmt->close();
}

/*
 * Sign-in protection (user and staff sign-in, password reset, restore).
 *   • Every 5 wrong attempts for an account from one address start a cooldown that grows each time:
 *     5 min → 15 min → 30 min → 1 hour (both adjustable on the Advanced settings page). A successful sign-in clears that address's failures.
 *   • An account with 15 failures from any addresses in 15 minutes is paused for 15 minutes
 *     (guessing from many networks), and one address with 20 failures across any accounts is paused
 *     for 15 minutes (trying one password on many accounts).
 * Times come from the database clock, which also stamps the attempts.
 */
const AUTH_ATTEMPTS_PER_STEP = 5;
const AUTH_COOLDOWNS = [300, 900, 1800, 3600];
const AUTH_ACCOUNT_LIMIT = 15;
const AUTH_ADDRESS_LIMIT = 20;
const AUTH_WIDE_WINDOW = 900;

function auth_client_ip(): string
{
    return substr($_SERVER['REMOTE_ADDR'] ?? 'unknown', 0, 45);
}

/**
 * Whether sign-in is paused for this account type + username right now.
 * Returns locked, retryAfter (seconds), reason (attempts|account|address), remaining (tries before the
 * next cooldown) and nextCooldown (its length in seconds).
 */
function auth_guard_status(mysqli $conn, string $accountType, string $username): array
{
    $ip = auth_client_ip();
    $username = substr($username, 0, 50);
    $count = static function (string $sql, string $types, ...$values) use ($conn): array {
        $stmt = $conn->prepare($sql);
        $stmt->bind_param($types, ...$values);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return [(int) $row['n'], (int) $row['last'], (int) $row['now']];
    };

    [$failures, $last, $now] = $count("SELECT COUNT(*) AS n, COALESCE(UNIX_TIMESTAMP(MAX(attempted_at)), 0) AS last, UNIX_TIMESTAMP(NOW()) AS now
        FROM authentication_attempts WHERE account_type = ? AND username = ? AND ip_address = ? AND succeeded = 0 AND attempted_at >= NOW() - INTERVAL 1 DAY", 'sss', $accountType, $username, $ip);
    // How many tries and how long the pauses are can be changed on the Advanced settings page.
    $perStep = auth_attempts_per_step($conn);
    $cooldowns = auth_cooldowns($conn);
    $step = intdiv($failures, $perStep);
    $status = [
        'locked' => false, 'retryAfter' => 0, 'reason' => null, 'failures' => $failures,
        'remaining' => $perStep - ($failures % $perStep),
        'nextCooldown' => $cooldowns[min($step, count($cooldowns) - 1)],
    ];
    if ($failures >= $perStep && $failures % $perStep === 0) {
        $wait = $last + $cooldowns[min($step - 1, count($cooldowns) - 1)] - $now;
        if ($wait > 0) return ['locked' => true, 'retryAfter' => $wait, 'reason' => 'attempts'] + $status;
    }

    [$accountFailures, $accountLast, $now] = $count("SELECT COUNT(*) AS n, COALESCE(UNIX_TIMESTAMP(MAX(attempted_at)), 0) AS last, UNIX_TIMESTAMP(NOW()) AS now
        FROM authentication_attempts WHERE account_type = ? AND username = ? AND succeeded = 0 AND attempted_at >= NOW() - INTERVAL " . AUTH_WIDE_WINDOW . ' SECOND', 'ss', $accountType, $username);
    if ($accountFailures >= AUTH_ACCOUNT_LIMIT && $accountLast + AUTH_WIDE_WINDOW - $now > 0) {
        return ['locked' => true, 'retryAfter' => $accountLast + AUTH_WIDE_WINDOW - $now, 'reason' => 'account'] + $status;
    }

    [$addressFailures, $addressLast, $now] = $count("SELECT COUNT(*) AS n, COALESCE(UNIX_TIMESTAMP(MAX(attempted_at)), 0) AS last, UNIX_TIMESTAMP(NOW()) AS now
        FROM authentication_attempts WHERE account_type = ? AND ip_address = ? AND succeeded = 0 AND attempted_at >= NOW() - INTERVAL " . AUTH_WIDE_WINDOW . ' SECOND', 'ss', $accountType, $ip);
    if ($addressFailures >= AUTH_ADDRESS_LIMIT && $addressLast + AUTH_WIDE_WINDOW - $now > 0) {
        return ['locked' => true, 'retryAfter' => $addressLast + AUTH_WIDE_WINDOW - $now, 'reason' => 'address'] + $status;
    }
    return $status;
}

function auth_attempt_limited(mysqli $conn, string $accountType, string $username): bool
{
    return auth_guard_status($conn, $accountType, $username)['locked'];
}

/**
 * Checks the current password before a password change in Settings. Wrong guesses count like failed
 * sign-ins (the same pause after too many), so an unlocked, unattended session can't be used to guess it.
 * Returns null when the password is right, otherwise the message to show.
 */
function verify_current_password(mysqli $conn, string $accountType, string $username, string $passwordHash, string $typed): ?string
{
    $guard = auth_guard_status($conn, $accountType, $username);
    if ($guard['locked']) return 'Too many wrong passwords. Try again in ' . auth_wait_text((int) $guard['retryAfter']) . '.';
    if ($typed === '') return 'Enter your current password to set a new one.';
    if (!password_verify($typed, $passwordHash)) {
        record_auth_attempt($conn, $accountType, $username, false);
        return 'Your current password is incorrect.';
    }
    return null;
}

/** "45 seconds", "5 minutes", "1 hour" (rounded up, so the wait is never shorter than said). */
function auth_wait_text(int $seconds): string
{
    if ($seconds < 60) return $seconds . ' second' . ($seconds === 1 ? '' : 's');
    if ($seconds < 3600) { $minutes = (int) ceil($seconds / 60); return $minutes . ' minute' . ($minutes === 1 ? '' : 's'); }
    $hours = (int) ceil($seconds / 3600);
    return $hours . ' hour' . ($hours === 1 ? '' : 's');
}

/** The message shown while sign-in is paused; also remembers when it ends for the page's countdown. */
function auth_lock_message(array $status, string $accountType): string
{
    $_SESSION['auth_lock_until'][$accountType] = time() + $status['retryAfter'];
    $wait = auth_wait_text($status['retryAfter']);
    return match ($status['reason']) {
        'account' => "This account had too many failed sign-ins from different places, so it's paused for your security. Try again in {$wait}.",
        'address' => "Too many failed sign-ins came from your network. Try again in {$wait}.",
        default => "Too many wrong attempts, so sign-in is paused for your security. Try again in {$wait}.",
    };
}

/** After a wrong password: the error, with a warning when few tries are left (or the pause that just began). */
function auth_failure_message(mysqli $conn, string $accountType, string $username, string $error): string
{
    $status = auth_guard_status($conn, $accountType, $username);
    if ($status['locked']) return $error . ' ' . auth_lock_message($status, $accountType);
    if ($status['remaining'] <= 3) {
        $length = $status['nextCooldown'] >= 3600 ? intdiv($status['nextCooldown'], 3600) . '-hour' : intdiv($status['nextCooldown'], 60) . '-minute';
        return sprintf('%s %d attempt%s left before a %s pause.', $error, $status['remaining'], $status['remaining'] === 1 ? '' : 's', $length);
    }
    return $error;
}

/** Seconds until a pause for this kind of sign-in ends on this browser (0 when none), for the countdown. */
function auth_lock_remaining(string $accountType): int
{
    $until = (int) ($_SESSION['auth_lock_until'][$accountType] ?? 0);
    if ($until <= time()) {
        unset($_SESSION['auth_lock_until'][$accountType]);
        return 0;
    }
    return $until - time();
}

function record_auth_attempt(mysqli $conn, string $accountType, string $username, bool $succeeded): void
{
    $ipAddress = auth_client_ip();
    $username = substr($username, 0, 50);
    $successValue = $succeeded ? 1 : 0;
    if ($succeeded) {
        $clear = $conn->prepare('DELETE FROM authentication_attempts WHERE account_type = ? AND username = ? AND ip_address = ? AND succeeded = 0');
        $clear->bind_param('sss', $accountType, $username, $ipAddress);
        $clear->execute();
        $clear->close();
    }
    $stmt = $conn->prepare('INSERT INTO authentication_attempts (account_type, username, ip_address, succeeded) VALUES (?, ?, ?, ?)');
    $stmt->bind_param('sssi', $accountType, $username, $ipAddress, $successValue);
    $stmt->execute();
    $stmt->close();
    $conn->query('DELETE FROM authentication_attempts WHERE attempted_at < NOW() - INTERVAL 30 DAY');
}

function require_user(): void
{
    global $conn;
    if (!empty($_SESSION['staff_user_admin_id']) && !staff_user_session_valid($conn)) {
        unset($_SESSION['user'], $_SESSION['staff_user_admin_id']);
        redirect(staff_user_route('login'));
    }
    if (!current_user()) {
        redirect('/CampusPresense_2.0/login.php');
    }
    $userId = (int) current_user()['id'];
    $stmt = $conn->prepare('SELECT is_banned, deleted_at, must_change_password FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $account = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$account || !empty($account['is_banned'])) {
        unset($_SESSION['user'], $_SESSION['staff_user_admin_id']);
        flash('error', 'This account cannot access the user portal. Contact an administrator.');
        redirect('/CampusPresense_2.0/login.php');
    }
    // Lockdown (Advanced settings): signing everyone out of the user portal.
    if (lockdown_on($conn, 'lockdown.user_signin')) {
        unset($_SESSION['user'], $_SESSION['staff_user_admin_id']);
        redirect('/CampusPresense_2.0/login.php');
    }
    // An account added by an admin: the temporary password is changed in Profile before anything else.
    if (!empty($account['must_change_password']) && empty($_SESSION['staff_user_admin_id']) && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'settings.php') {
        redirect('/CampusPresense_2.0/user/settings.php#security');
    }
}

function require_admin(): void
{
    global $conn;
    $staffSignIn = is_user_app() ? staff_user_route('login') : '/CampusPresense_2.0/admin/login.php';
    if (!current_admin()) {
        redirect($staffSignIn);
    }
    $adminId = (int) current_admin()['id'];
    $stmt = $conn->prepare('SELECT must_change_password, role, is_active FROM admins WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    $adminAccount = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$adminAccount || empty($adminAccount['is_active'])) {
        unset($_SESSION['admin']);
        staff_remember_forget_current($conn);
        if ($adminAccount) flash('error', 'This staff account has been turned off. Contact an administrator.');
        redirect($staffSignIn);
    }
    // Lockdown (Advanced settings): Security and DRRM staff are signed out while it's on.
    if ($adminAccount['role'] !== 'admin' && lockdown_on($conn, 'lockdown.staff_admins_only')) {
        unset($_SESSION['admin']);
        staff_remember_forget_current($conn);
        flash('error', 'The staff console is limited to Admins right now. Contact an administrator.');
        redirect($staffSignIn);
    }
    $_SESSION['admin']['must_change_password'] = (int) $adminAccount['must_change_password'];
    // The role is read on every request, so a change made on the Roles & access page applies right away.
    $_SESSION['admin']['role'] = (string) $adminAccount['role'];
    // Scanner accounts (gate stations, IoT devices) reach the scanner and nothing else, whatever the link.
    $page = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if ($adminAccount['role'] === 'scanner' && !in_array($page, RBAC_SCANNER_PAGES, true)) {
        $wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'json') || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'event-stream')
            || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== '' || $_SERVER['REQUEST_METHOD'] !== 'GET';
        if ($wantsJson) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'message' => 'Scanner accounts can only use the RFID scanner.']);
            exit;
        }
        redirect('/CampusPresense_2.0/admin/scanner.php');
    }
    if (!empty($adminAccount['must_change_password']) && !in_array($page, ['settings.php', 'staff_password.php'], true)) {
        redirect(staff_user_route('password'));
    }
    // Adviser (view only): no changes or downloads, and people's details masked on every page.
    if ($adminAccount['role'] === 'adviser') adviser_view_only_guard();
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function save_profile_image_upload(string $field): ?string
{
    if (!isset($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $upload = $_FILES[$field];
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || ($upload['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new RuntimeException('Images must be 5 MB or smaller. Please try again.');
    }
    $imageInfo = @getimagesize($upload['tmp_name']);
    $mime = $imageInfo['mime'] ?? '';
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime])) {
        throw new RuntimeException('Choose a JPG, PNG, or WebP image.');
    }
    $uploadDirectory = __DIR__ . '/../uploads/profile';
    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
        throw new RuntimeException('The image could not be saved. Please try again.');
    }
    $fileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($upload['tmp_name'], $uploadDirectory . '/' . $fileName)) {
        throw new RuntimeException('The image could not be saved. Please try again.');
    }
    return 'uploads/profile/' . $fileName;
}

/**
 * The profile photo guide (what a proper photo looks like) and the adjuster (drag and zoom to frame it), shared by
 * sign-up and Profile. assets/js/profile-crop.js runs both for a file input with data-crop-kind and a label for it.
 */
function profile_photo_dialogs(): string
{
    return '<dialog class="photo-guide" id="photo-guide" aria-labelledby="photo-guide-title">
    <div class="photo-guide-body">
        <span class="photo-guide-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="12" cy="11" r="3.2"/><path d="M6.5 18a6 6 0 0 1 11 0"/></svg></span>
        <h2 id="photo-guide-title">Photo guidelines</h2>
        <p>Your photo helps campus security confirm your identity at the gate. Kindly use a recent photo similar to your school ID.</p>
        <ul class="photo-guide-list">
            <li>Face clearly visible and facing the camera</li>
            <li>Plain background with good lighting</li>
            <li>No filters, stickers or edited images</li>
            <li>No sunglasses, caps or masks (religious attire is welcome)</li>
            <li>Only you in the photo</li>
        </ul>
        <p class="photo-guide-note">Photos that do not meet these guidelines may be replaced by an administrator. Thank you for understanding.</p>
        <div class="photo-guide-actions"><button type="button" class="btn-outline" data-photo-guide-cancel>Cancel</button><button type="button" data-photo-guide-choose autofocus>Choose a photo</button></div>
    </div>
</dialog>
<dialog class="image-crop-dialog" id="profile-image-crop" aria-labelledby="image-crop-title"><div class="image-crop-content"><div><p class="kicker">Photo adjustment</p><h2 id="image-crop-title">Position your photo</h2><p class="muted" data-crop-hint>Drag the image to choose what appears in the frame.</p></div><div class="image-crop-frame" data-crop-frame><img alt="Image crop preview" draggable="false"></div><label class="image-crop-zoom">Zoom <input type="range" min="1" max="3" step="0.01" value="1" data-crop-zoom data-no-dirty></label><div class="dialog-actions"><button type="button" class="btn btn-outline" data-crop-cancel>Cancel</button><button type="button" data-crop-apply>Use this crop</button></div></div></dialog>';
}

/**
 * Copies a saved profile image to a new file of its own (e.g. when a user becomes staff), so changing or
 * removing the photo on one account can never break the other. Returns the new path, or null.
 */
function profile_image_copy(?string $relative): ?string
{
    if (!$relative || !preg_match('#^uploads/profile/[a-f0-9]{32}\.(jpg|png|webp)$#', $relative, $match)) return null;
    $source = __DIR__ . '/../' . $relative;
    if (!is_file($source)) return null;
    $fileName = bin2hex(random_bytes(16)) . '.' . $match[1];
    return copy($source, __DIR__ . '/../uploads/profile/' . $fileName) ? 'uploads/profile/' . $fileName : null;
}

/**
 * Staff photos that point to a missing file are repaired: a staff account made from a user gets a copy of
 * that user's current photo, otherwise the photo is cleared (initials are shown). Cheap: few staff rows.
 */
function staff_photos_heal(mysqli $conn, string $usernamePrefix = ''): void
{
    // Tests pass their own username prefix so only their made-up accounts are touched.
    $stmt = $conn->prepare('SELECT a.id, a.profile_picture, a.cover_picture, u.profile_picture AS user_picture FROM admins a LEFT JOIN users u ON u.id = a.linked_user_id
        WHERE (a.profile_picture IS NOT NULL OR a.cover_picture IS NOT NULL) AND a.username LIKE CONCAT(?, \'%\')');
    $stmt->bind_param('s', $usernamePrefix);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($rows as $row) {
        $missing = static fn(?string $path): bool => $path !== null && $path !== '' && !is_file(__DIR__ . '/../' . $path);
        if (!$missing($row['profile_picture']) && !$missing($row['cover_picture'])) continue;
        $picture = $missing($row['profile_picture']) ? profile_image_copy($row['user_picture']) : $row['profile_picture'];
        $cover = $missing($row['cover_picture']) ? null : $row['cover_picture'];
        $id = (int) $row['id'];
        $stmt = $conn->prepare('UPDATE admins SET profile_picture = ?, cover_picture = ? WHERE id = ?');
        $stmt->bind_param('ssi', $picture, $cover, $id);
        $stmt->execute();
        $stmt->close();
    }
}

function user_profile(mysqli $conn): ?array
{
    $user = current_user();
    if (!$user) {
        return null;
    }

    $stmt = $conn->prepare("SELECT id, username, id_number, first_name, last_name, middle_name, has_middle_name, email, phone, department_course, year_level, rfid_number, rfid_supported, profile_picture, cover_picture, ui_theme, receive_email_notifications, receive_sms_notifications, receive_push_notifications, email_2fa_enabled, email_verified_at, account_role, requested_role, role_request_status, must_change_password, (SELECT a.role FROM admins a WHERE a.linked_user_id = users.id AND a.is_active = 1 AND a.role IN ('admin', 'security', 'drrm') LIMIT 1) AS staff_role FROM users WHERE id = ? LIMIT 1");
    $stmt->bind_param('i', $user['id']);
    $stmt->execute();
    $profile = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $profile ?: null;
}

// Existing linked staff profiles also use the Employee role, including when signed in through campus credentials.
staff_user_repair_legacy_email_links($conn);
staff_user_enforce_employee($conn);

// "Remember me": no session yet, but this device was remembered at sign-in.
if (PHP_SAPI !== 'cli') remember_restore($conn);
if (PHP_SAPI !== 'cli') staff_remember_restore($conn);

// A form bigger than the server accepts (php.ini post_max_size) arrives empty, without its token. Say what happened
// instead of "This form expired".
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !$_POST && !$_FILES && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $serverLimit = (string) ini_get('post_max_size');
    $message = 'That file is larger than this server accepts (' . $serverLimit . 'B). Ask the server administrator to raise PHP\'s upload limit.';
    http_response_code(413);
    if (($_SERVER['HTTP_SEC_FETCH_MODE'] ?? 'navigate') !== 'navigate') {
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => $message]);
        exit;
    }
    flash('error', $message);
    $back = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $sameSite = $back !== '' && parse_url($back, PHP_URL_HOST) === parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
    redirect($sameSite ? (string) parse_url($back, PHP_URL_PATH) . (parse_url($back, PHP_URL_QUERY) ? '?' . parse_url($back, PHP_URL_QUERY) : '') : '/CampusPresense_2.0/index.php');
}

// Requests that prove themselves another way (the phone app's signed presence pings) skip the form token.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !defined('CAMPUS_NO_CSRF')) {
    $submittedToken = $_POST['_csrf'] ?? '';
    if (!is_string($submittedToken) || !hash_equals(csrf_token(), $submittedToken)) {
        http_response_code(419);
        echo 'This form expired. Reload the page and try again.';
        exit;
    }
}

// Occupancy history: after each web request, save the heat map's counts if this 15-minute slot isn't saved yet
// (includes/occupancy_history.php). Command-line runs (tests, the cron script) call it themselves.
if (PHP_SAPI !== 'cli') {
    register_shutdown_function(static function () use ($conn): void { occupancy_history_tick($conn); });
}
