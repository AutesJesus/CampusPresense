<?php
/**
 * Staff two-step sign-in, step 2: the 6-digit code emailed after the right password (see admin/login.php).
 * Five wrong codes or ten minutes and the code is spent: sign in again for a new one.
 */
require_once __DIR__ . '/../includes/init.php';

$challengeId = (int) ($_SESSION['pending_admin_challenge'] ?? 0);
$adminId = (int) ($_SESSION['pending_admin_id'] ?? 0);
$staffUserPortal = ($_SESSION['pending_admin_portal'] ?? '') === 'user';
$staffUserPortal = $staffUserPortal || is_user_app();
$verifyPath = staff_user_route('verify');
$loginPath = $staffUserPortal ? staff_user_route('login') : 'login.php';
$landingPath = $staffUserPortal ? staff_user_route('profile') : 'dashboard.php';
if (!$challengeId || !$adminId || current_admin()) redirect(current_admin() ? $landingPath : $loginPath);
$error = flash('error');

$stmt = $conn->prepare('SELECT id, username, email, must_change_password, role, is_active FROM admins WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $adminId);
$stmt->execute();
$admin = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$admin) {
    unset($_SESSION['pending_admin_challenge'], $_SESSION['pending_admin_id'], $_SESSION['pending_admin_portal']);
    redirect($loginPath);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = preg_replace('/\s+/', '', (string) ($_POST['code'] ?? ''));
    if (!campus_admin_check_code($conn, $challengeId, $adminId, 'login', $code)) {
        record_auth_attempt($conn, 'admin', (string) $admin['username'], false);
        admin_audit_log($conn, 'admin_login_code_wrong', 'admin', $adminId, []);
        flash('error', 'That code is wrong or has expired. Check the newest email, or sign in again to get a new code.');
        redirect($verifyPath);
    }
    // The account may have been turned off, or the console limited to Admins, since the password step.
    if (empty($admin['is_active']) || ($admin['role'] !== 'admin' && lockdown_on($conn, 'lockdown.staff_admins_only'))) {
        unset($_SESSION['pending_admin_challenge'], $_SESSION['pending_admin_id'], $_SESSION['pending_admin_portal']);
        flash('error', empty($admin['is_active']) ? 'This staff account has been turned off. Contact an administrator.' : 'The staff console is limited to Admins right now. Contact an administrator.');
        redirect($loginPath);
    }
    record_auth_attempt($conn, 'admin', (string) $admin['username'], true);
    session_regenerate_id(true);
    unset($_SESSION['_csrf_token'], $_SESSION['pending_admin_challenge'], $_SESSION['pending_admin_id'], $_SESSION['pending_admin_portal']);
    $_SESSION['admin'] = [
        'id' => (int) $admin['id'],
        'username' => $admin['username'],
        'must_change_password' => (int) $admin['must_change_password'],
        'role' => (string) $admin['role'],
    ];
    admin_audit_log($conn, 'admin_login', 'admin', (int) $admin['id'], ['two_step' => 'email code']);
    staff_remember_after_sign_in($conn, (int) $admin['id']);
    redirect($landingPath);
}
?>
<?php require_once __DIR__ . '/../includes/auth_layout.php'; auth_page_start('Verify sign-in', ['base' => '../', 'portal' => is_user_app() ? 'user' : 'admin']); ?>
<header class="auth-head">
    <span class="auth-icon-badge"><?php echo auth_icon('mail'); ?></span>
    <h2>Check your email</h2>
    <p>We sent a 6-digit sign-in code to <strong><?php echo e(campus_mask_email((string) $admin['email'])); ?></strong>. It expires in 10 minutes.</p>
</header>
<?php auth_alerts($error); ?>
<form class="auth-form" method="post" action="<?php echo e($verifyPath); ?>">
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
    <div class="auth-field">
        <label for="code">Sign-in code</label>
        <input id="code" name="code" class="auth-code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus placeholder="000000">
    </div>
    <button type="submit" class="auth-submit">Verify and sign in <?php echo auth_icon('arrow'); ?></button>
</form>
<p class="auth-switch">Didn't get it? Check spam, or <a href="<?php echo e($loginPath); ?>">sign in again</a> to get a new code.</p>
<?php auth_page_end('../'); ?>
