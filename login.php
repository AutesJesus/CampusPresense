<?php
require_once __DIR__ . '/includes/init.php';

if (current_user()) {
    redirect('user/dashboard.php');
}
if (is_user_app() && current_admin() && staff_user_role_allowed(staff_role()) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    redirect(staff_user_route('profile'));
}

$error = flash('error');
$ok = flash('ok');
$lockSeconds = auth_lock_remaining('user');
$lastUsername = (string) ($_SESSION['auth_last_username']['user'] ?? '');
$showCaptcha = !empty($_SESSION['captcha_login']['user']) || captcha_always_for_login();
// Lockdown (Advanced settings): administrators can pause student and employee sign-in.
$signinPaused = lockdown_on($conn, 'lockdown.user_signin');
$pausedMessage = 'Student and employee sign-in is paused by the campus administrators right now. Please try again later. Your saved campus map and hotlines still open on this device.';
if ($signinPaused && !$error) $error = $pausedMessage;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($signinPaused) {
        flash('error', $pausedMessage);
        redirect('login.php');
    }
    $usernameInput = $_POST['username'] ?? '';
    $passwordInput = $_POST['password'] ?? '';
    $username = is_string($usernameInput) ? substr(trim($usernameInput), 0, 50) : '';
    $password = is_string($passwordInput) ? $passwordInput : '';

    if ($username === '' || $password === '') {
        flash('error', 'Enter your username (or student number) and password.');
        redirect('login.php');
    }
    $typedLogin = $username;
    if (staff_user_login_candidate($conn, $typedLogin, $password)) {
        // Reuse staff authentication, including its existing password, cooldowns, two-step check and remember-me.
        define('CAMPUS_STAFF_USER_LOGIN', true);
        require __DIR__ . '/admin/login.php';
        exit;
    }
    // Sign in with a username or a student/employee number. Attempt limits are counted against the
    // account's username, so switching between the two gives no extra guesses.
    $lookup = $conn->prepare('SELECT username FROM users WHERE (username = ? OR id_number = ?) AND deleted_at IS NULL ORDER BY username = ? DESC LIMIT 1');
    $idInput = id_number_normalize($username);
    $lookup->bind_param('sss', $username, $idInput, $username);
    $lookup->execute();
    $username = (string) ($lookup->get_result()->fetch_assoc()['username'] ?? $username);
    $lookup->close();

    // Refill exactly what was typed (never reveal the username behind a student number).
    $_SESSION['auth_last_username']['user'] = $typedLogin;
    $guard = auth_guard_status($conn, 'user', $username);
    if ($guard['locked']) {
        flash('error', auth_lock_message($guard, 'user'));
        redirect('login.php');
    }
    // After 2 wrong passwords the robot check is required. If Cloudflare is unreachable, sign-in still
    // works: the attempt limits above keep protecting the account.
    [$humanOk, $humanMessage] = defined('CAMPUS_LOGIN_CAPTCHA_VERIFIED') ? [true, ''] : captcha_verify('login_user', captcha_needed_for_login($guard), true, 0);
    if (!$humanOk) {
        $_SESSION['captcha_login']['user'] = true;
        flash('error', $humanMessage);
        redirect('login.php');
    }

    $stmt = $conn->prepare('SELECT id, username, password_hash, first_name, last_name, email, email_2fa_enabled, email_verified_at, is_banned FROM users WHERE username = ? AND deleted_at IS NULL LIMIT 1');
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();
    $stmt->close();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        record_auth_attempt($conn, 'user', $username, false);
        if (captcha_needed_for_login(auth_guard_status($conn, 'user', $username))) $_SESSION['captcha_login']['user'] = true;
        flash('error', auth_failure_message($conn, 'user', $username, 'Invalid username or password.'));
        redirect('login.php');
    }

    if (!empty($user['is_banned'])) {
        record_auth_attempt($conn, 'user', $username, false);
        if (captcha_needed_for_login(auth_guard_status($conn, 'user', $username))) $_SESSION['captcha_login']['user'] = true;
        flash('error', 'This account is suspended. Contact an administrator for help.');
        redirect('login.php');
    }
    // Right password: forget the typed username (shared computers) and any pause on this browser.
    $_SESSION['remember_wanted'] = !empty($_POST['remember_me']);
    unset($_SESSION['auth_last_username']['user'], $_SESSION['auth_lock_until']['user'], $_SESSION['captcha_login']['user']);

    // An unverified email doesn't stop sign-in: the portal shows a "verify your email" bar until it's done.

    if (!empty($user['email_2fa_enabled'])) {
        if (!campus_mail_ready() || !campus_email_code($conn, (int)$user['id'], $user['email'], 'login', 'Your sign-in code', 'A sign-in was started for your Campus Presence account.')) {
            flash('error', 'We could not send your sign-in code. Wait a minute and try again, or contact an administrator.'); redirect('login.php');
        }
        $pending = $conn->prepare("SELECT id FROM user_email_challenges WHERE user_id = ? AND purpose = 'login' ORDER BY id DESC LIMIT 1"); $pending->bind_param('i', $user['id']); $pending->execute(); $challenge = $pending->get_result()->fetch_assoc(); $pending->close();
        session_regenerate_id(true); $_SESSION['pending_login_challenge'] = (int)$challenge['id']; $_SESSION['pending_login_user'] = (int)$user['id'];
        redirect('verify_login.php');
    }
    record_auth_attempt($conn, 'user', $username, true);
    session_regenerate_id(true);
    unset($_SESSION['_csrf_token']);
    $_SESSION['user'] = [
        'id' => (int) $user['id'],
        'username' => $user['username'],
        'first_name' => $user['first_name'],
        'last_name' => $user['last_name'],
    ];
    unset($_SESSION['staff_user_admin_id']);
    remember_after_sign_in($conn, (int) $user['id']);

    redirect('user/dashboard.php');
}
?>
<?php require_once __DIR__ . '/includes/auth_layout.php'; auth_page_start('Sign in'); ?>
<header class="auth-head">
    <h2>Welcome back</h2>
    <p>Sign in with your campus or staff username and password.</p>
</header>
<?php auth_alerts($error, $ok); auth_lock_notice($lockSeconds); ?>
<form class="auth-form" method="post" action="login.php" data-login-loader>
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
    <div class="auth-field">
        <label for="username">Username or student number</label>
        <div class="auth-input"><?php echo auth_icon('user'); ?><input id="username" name="username" type="text" maxlength="50" autocomplete="username" autocapitalize="none" spellcheck="false" required <?php echo $lastUsername === '' ? 'autofocus' : ''; ?> value="<?php echo e($lastUsername); ?>" placeholder="Username or student number"></div>
    </div>
    <div class="auth-field">
        <div class="auth-label-row"><label for="password">Password</label><a href="forgot_password.php">Forgot password?</a></div>
        <div class="auth-input"><?php echo auth_icon('lock'); ?><input id="password" name="password" type="password" maxlength="72" autocomplete="current-password" required <?php echo $lastUsername !== '' ? 'autofocus' : ''; ?> placeholder="Your password"></div>
    </div>
    <?php echo captcha_fields('login_user', $showCaptcha); ?>
<label class="auth-remember" for="remember_me"><input id="remember_me" name="remember_me" type="checkbox" value="1"<?php echo is_user_app() ? ' checked' : ''; ?>><span>Remember me on this device <small>Campus accounts: <?php echo REMEMBER_DAYS; ?> days. Staff accounts: <?php echo STAFF_REMEMBER_DAYS; ?> days. Don't use on shared computers.</small></span></label>
<button type="submit" class="auth-submit">Sign in <?php echo auth_icon('arrow'); ?></button>
</form>
<div class="auth-divider"><span>New to Campus Presence?</span></div>
<a class="btn btn-outline auth-secondary" href="register.php">Create an account</a>
<?php if (!is_user_app()): ?><p class="auth-switch">Administrator? <a href="admin/login.php">Sign in to the admin console</a></p><?php endif; ?>
<?php echo app_download_buttons(); ?>
<?php auth_page_end(); ?>
