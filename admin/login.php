<?php
require_once __DIR__ . '/../includes/init.php';
$campusStaffLogin = defined('CAMPUS_STAFF_USER_LOGIN');
$staffUserPortal = $campusStaffLogin || ($_GET['portal'] ?? '') === 'user';
$loginPath = $campusStaffLogin ? '/CampusPresense_2.0/login.php' : ($staffUserPortal ? 'login.php?portal=user' : 'login.php');
$loginUiPortal = $campusStaffLogin ? 'user' : 'admin';
$staffLanding = $staffUserPortal ? staff_user_route('profile') : 'dashboard.php';

if (current_admin() && !$campusStaffLogin) {
    redirect($staffLanding);
}

$error = flash('error');
$lockSeconds = auth_lock_remaining('admin');
$lastUsername = (string) ($_SESSION['auth_last_username']['admin'] ?? '');
$showCaptcha = !empty($_SESSION['captcha_login']['admin']) || captcha_always_for_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usernameInput = $_POST['username'] ?? '';
    $passwordInput = $_POST['password'] ?? '';
    $username = is_string($usernameInput) ? substr(trim($usernameInput), 0, 50) : '';
    $password = is_string($passwordInput) ? $passwordInput : '';

    if ($username === '' || $password === '') {
        flash('error', 'Enter both username and password.');
        redirect($loginPath);
    }

    $_SESSION['auth_last_username'][$loginUiPortal] = $username;
    $guard = auth_guard_status($conn, 'admin', $username);
    if ($guard['locked']) {
        flash('error', auth_lock_message($guard, $loginUiPortal));
        redirect($loginPath);
    }
    // After 2 wrong passwords the robot check is required. If Cloudflare is unreachable, sign-in still
    // works: the attempt limits above keep protecting the account.
    [$humanOk, $humanMessage] = $campusStaffLogin && defined('CAMPUS_LOGIN_CAPTCHA_VERIFIED') ? [true, ''] : captcha_verify($campusStaffLogin ? 'login_user' : 'login_admin', captcha_needed_for_login($guard), true, 0);
    if (!$humanOk) {
        $_SESSION['captcha_login'][$loginUiPortal] = true;
        flash('error', $humanMessage);
        redirect($loginPath);
    }

    $stmt = $conn->prepare('SELECT id, username, password_hash, must_change_password, role, is_active, email, email_2fa_enabled FROM admins WHERE username = ? LIMIT 1');
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $admin = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$admin || !password_verify($password, $admin['password_hash'])) {
        record_auth_attempt($conn, 'admin', $username, false);
        if (captcha_needed_for_login(auth_guard_status($conn, 'admin', $username))) $_SESSION['captcha_login'][$loginUiPortal] = true;
        $message = auth_failure_message($conn, 'admin', $username, 'Invalid username or password.');
        if ($campusStaffLogin) {
            $lockedStaff = auth_guard_status($conn, 'admin', $username);
            if ($lockedStaff['locked']) $_SESSION['auth_lock_until']['user'] = time() + (int) $lockedStaff['retryAfter'];
        }
        // A staff sign-in pause is worth knowing about: record when one starts.
        if (auth_guard_status($conn, 'admin', $username)['locked']) {
            admin_audit_log($conn, 'admin_login_locked', 'admin', $admin ? (int) $admin['id'] : null, ['username' => $username, 'known_account' => (bool) $admin]);
        }
        flash('error', $message);
        redirect($loginPath);
    }
    unset($_SESSION['auth_last_username'][$loginUiPortal], $_SESSION['auth_lock_until'][$loginUiPortal], $_SESSION['captcha_login'][$loginUiPortal]);
    $_SESSION['staff_remember_wanted'] = !empty($_POST['remember_me']);

    if (empty($admin['is_active'])) {
        flash('error', 'This staff account has been turned off. Contact an administrator.');
        redirect($loginPath);
    }
    // Lockdown (Advanced settings): only Admins may use the staff console.
    if ($admin['role'] !== 'admin' && lockdown_on($conn, 'lockdown.staff_admins_only')) {
        flash('error', 'The staff console is limited to Admins right now. Contact an administrator.');
        redirect($loginPath);
    }

    // Two-step sign-in: the password was right; a code sent to the account's email finishes it (verify_login.php).
    if (admin_two_step_on($conn, $admin)) {
        $challengeId = campus_admin_email_code($conn, (int) $admin['id'], (string) $admin['email'], 'login', 'Your staff sign-in code',
            'Someone (hopefully you) entered the right password for your Campus Presence staff account.');
        if (!$challengeId) {
            flash('error', 'We could not email your sign-in code. Wait a minute and try again, or ask another administrator to check the mail settings.');
            redirect($loginPath);
        }
        session_regenerate_id(true);
        $_SESSION['pending_admin_challenge'] = $challengeId;
        $_SESSION['pending_admin_id'] = (int) $admin['id'];
        $_SESSION['pending_admin_portal'] = $staffUserPortal ? 'user' : 'console';
        admin_audit_log($conn, 'admin_login_code_sent', 'admin', (int) $admin['id'], ['to' => campus_mask_email((string) $admin['email'])]);
        redirect(staff_user_route('verify'));
    }

    record_auth_attempt($conn, 'admin', $username, true);
    session_regenerate_id(true);
    unset($_SESSION['_csrf_token']);
    $_SESSION['admin'] = [
        'id' => (int) $admin['id'],
        'username' => $admin['username'],
        'must_change_password' => (int) $admin['must_change_password'],
        'role' => (string) $admin['role'],
    ];
    admin_audit_log($conn, 'admin_login', 'admin', (int) $admin['id'], []);
    staff_remember_after_sign_in($conn, (int) $admin['id']);

    redirect($staffLanding);
}
?>
<?php require_once __DIR__ . '/../includes/auth_layout.php'; auth_page_start('Admin sign in', ['base' => '../', 'portal' => 'admin']); ?>
<header class="auth-head">
    <span class="auth-badge"><?php echo auth_icon('shield'); ?><?php echo $staffUserPortal ? 'User portal' : 'Admin console'; ?></span>
    <h2>Staff sign in</h2>
    <p><?php echo $staffUserPortal ? 'Use your staff account to open your personal campus profile.' : 'For administrators, security and DRRM staff.'; ?></p>
</header>
<?php auth_alerts($error); auth_lock_notice($lockSeconds); ?>
<form class="auth-form" method="post" action="<?php echo e($loginPath); ?>" data-login-loader="<?php echo $staffUserPortal ? 'Opening your campus profile' : 'Opening the console'; ?>">
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
    <div class="auth-field">
        <label for="username">Staff username</label>
        <div class="auth-input"><?php echo auth_icon('user'); ?><input id="username" name="username" type="text" maxlength="50" autocomplete="username" autocapitalize="none" spellcheck="false" required <?php echo $lastUsername === '' ? 'autofocus' : ''; ?> value="<?php echo e($lastUsername); ?>" placeholder="Staff username"></div>
    </div>
    <div class="auth-field">
        <label for="password">Password</label>
        <div class="auth-input"><?php echo auth_icon('lock'); ?><input id="password" name="password" type="password" maxlength="72" autocomplete="current-password" required <?php echo $lastUsername !== '' ? 'autofocus' : ''; ?> placeholder="Your password"></div>
    </div>
    <?php echo captcha_fields('login_admin', $showCaptcha); ?>
<label class="auth-remember" for="remember_me"><input id="remember_me" name="remember_me" type="checkbox" value="1"<?php echo is_staff_app() ? ' checked' : ''; ?>><span>Remember me on this device <small>Stay signed in for <?php echo STAFF_REMEMBER_DAYS; ?> days. Only on your own computer or the gate PC, never a shared one.</small></span></label>
<button type="submit" class="auth-submit"><?php echo $staffUserPortal ? 'Sign in to user portal' : 'Sign in to console'; ?> <?php echo auth_icon('arrow'); ?></button>
</form>
<p class="auth-note"><?php echo auth_icon('shield'); ?>Sign-ins are recorded in the admin audit log. After 5 wrong passwords, sign-in pauses for 5 minutes, and each further 5 make the pause longer.</p>
<?php if (!is_staff_app()): ?><p class="auth-switch">Not staff? <a href="../login.php">Go to the campus sign in</a></p><?php endif; ?>
<?php echo app_download_buttons('../', true); ?>
<?php auth_page_end('../'); ?>
