<?php
require_once __DIR__ . '/includes/init.php';
$ok = flash('ok'); $error = flash('error');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    [$humanOk, $humanMessage] = captcha_verify('reset');
    if (!$humanOk) {
        flash('error', $humanMessage);
        redirect('forgot_password.php');
    }
    $email = strtolower(trim($_POST['email'] ?? ''));
    // Each request counts like a failed try: 5 per email starts a pause; 20 from one network too.
    // The reply is the same either way, so nobody learns which emails have accounts.
    $resetPaused = auth_guard_status($conn, 'reset', $email)['locked'];
    record_auth_attempt($conn, 'reset', $email, false);
    if (!$resetPaused && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $q = $conn->prepare('SELECT id FROM users WHERE email = ? AND deleted_at IS NULL AND is_banned = 0 LIMIT 1'); $q->bind_param('s', $email); $q->execute(); $user = $q->get_result()->fetch_assoc(); $q->close();
        if ($user && campus_mail_ready()) {
            $uid = (int)$user['id']; $token = bin2hex(random_bytes(32)); $hash = hash('sha256', $token); $expires = date('Y-m-d H:i:s', time()+3600);
            $ins = $conn->prepare('INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)'); $ins->bind_param('iss', $uid, $hash, $expires); $ins->execute(); $ins->close();
            $base = rtrim(getenv('CAMPUSPRESENSE_BASE_URL') ?: 'http://localhost/CampusPresense_2.0', '/'); $url = $base . '/reset_password.php?token=' . rawurlencode($token);
            campus_send_email($email, 'Reset your Campus Presence password', "A password reset was requested for your account. Use this link within one hour:\n\n{$url}\n\nIf you did not request this, ignore this message.");
        }
    }
    flash('ok', 'If that email belongs to an active account, a password reset link will be sent shortly.'); redirect('forgot_password.php');
}
?>
<?php require_once __DIR__ . '/includes/auth_layout.php'; auth_page_start('Forgot password'); ?>
<header class="auth-head">
    <span class="auth-icon-badge"><?php echo auth_icon('lock'); ?></span>
    <h2>Forgot your password?</h2>
    <p>Enter the email on your account and we'll send you a link to choose a new one.</p>
</header>
<?php auth_alerts($error, $ok); ?>
<form class="auth-form" method="post">
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
    <div class="auth-field">
        <label for="email">Account email</label>
        <div class="auth-input"><?php echo auth_icon('mail'); ?><input id="email" name="email" type="email" required autocomplete="email" autofocus placeholder="you@example.com"></div>
    </div>
    <?php echo captcha_fields('reset'); ?>
<button type="submit" class="auth-submit">Send reset link <?php echo auth_icon('arrow'); ?></button>
</form>
<p class="auth-switch"><a href="login.php">← Back to sign in</a></p>
<?php auth_page_end(); ?>