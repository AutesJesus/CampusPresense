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
    $identity = trim((string) ($_POST['username'] ?? ''));
    // Each request counts like a failed try: 5 per email starts a pause; 20 from one network too.
    // The reply is the same either way, so nobody learns which emails have accounts.
    $resetPaused = auth_guard_status($conn, 'reset', $email)['locked'];
    record_auth_attempt($conn, 'reset', $email, false);
    if (!$resetPaused && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $sql = 'SELECT id, is_banned, deleted_at FROM users WHERE email = ?';
        if ($identity !== '') $sql .= ' AND (username = ? OR id_number = ?)';
        $q = $conn->prepare($sql . ' LIMIT 2');
        if ($identity !== '') {
            $number = id_number_normalize($identity);
            $q->bind_param('sss', $email, $identity, $number);
        } else $q->bind_param('s', $email);
        $q->execute(); $matches = $q->get_result()->fetch_all(MYSQLI_ASSOC); $q->close();
        // Never pick the first account when several people entered the same contact email.
        if (count($matches) === 1 && !$matches[0]['is_banned'] && !$matches[0]['deleted_at'] && campus_mail_ready()) campus_send_password_reset($conn, (int) $matches[0]['id'], $email);
    }
    flash('ok', 'If that email belongs to an active account, a password reset link will be sent shortly.'); redirect('forgot_password.php');
}
?>
<?php require_once __DIR__ . '/includes/auth_layout.php'; auth_page_start('Forgot password'); ?>
<header class="auth-head">
    <span class="auth-icon-badge"><?php echo auth_icon('lock'); ?></span>
    <h2>Forgot your password?</h2>
    <p>Enter your account email. If another account shares it, include your username or student / employee number so the reset applies only to your account.</p>
</header>
<?php auth_alerts($error, $ok); ?>
<form class="auth-form" method="post">
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
    <div class="auth-field">
        <label for="email">Account email</label>
        <div class="auth-input"><?php echo auth_icon('mail'); ?><input id="email" name="email" type="email" required autocomplete="email" autofocus placeholder="you@example.com"></div>
    </div>
    <div class="auth-field">
        <label for="reset-username">Username or student / employee number (for shared emails)</label>
        <input id="reset-username" name="username" type="text" maxlength="50" autocomplete="username" placeholder="Enter this if another account uses your email">
    </div>
    <?php echo captcha_fields('reset'); ?>
<button type="submit" class="auth-submit">Send reset link <?php echo auth_icon('arrow'); ?></button>
</form>
<p class="auth-switch"><a href="login.php">← Back to sign in</a></p>
<?php auth_page_end(); ?>
