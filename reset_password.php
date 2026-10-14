<?php
require_once __DIR__ . '/includes/init.php';
$token = $_GET['token'] ?? $_POST['token'] ?? ''; $tokenValid = is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token);
$tokenHash = $tokenValid ? hash('sha256', $token) : ''; $q = $conn->prepare('SELECT user_id FROM password_reset_tokens WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1'); $q->bind_param('s', $tokenHash); $q->execute(); $reset = $q->get_result()->fetch_assoc(); $q->close();
$error = flash('error'); $ok = flash('ok');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = $_POST['password'] ?? ''; $confirm = $_POST['confirm_password'] ?? '';
    if (!$reset || strlen($password) < 12 || strlen($password) > 72 || $password !== $confirm) { flash('error', 'The link is invalid or expired, or the passwords do not match (12–72 characters).'); redirect('reset_password.php?token=' . rawurlencode($token)); }
    $uid = (int)$reset['user_id']; $hash = password_hash($password, PASSWORD_DEFAULT); db_begin($conn);
    try { $up = $conn->prepare('UPDATE users SET password_hash = ? WHERE id = ?'); $up->bind_param('si', $hash, $uid); $up->execute(); $up->close(); remember_forget_all($conn, (int) $uid, false); $used = $conn->prepare('UPDATE password_reset_tokens SET used_at = CURRENT_TIMESTAMP WHERE user_id = ? AND used_at IS NULL'); $used->bind_param('i', $uid); $used->execute(); $used->close(); db_commit($conn); } catch(Throwable $e) { db_rollback($conn); flash('error', 'Password could not be updated. Please request a new link.'); redirect('forgot_password.php'); }
    unset($_SESSION['user']); flash('ok', 'Password updated. You can sign in with your new password.'); redirect('login.php');
}
?>
<?php require_once __DIR__ . '/includes/auth_layout.php'; auth_page_start('Choose a new password'); ?>
<header class="auth-head">
    <span class="auth-icon-badge"><?php echo auth_icon('lock'); ?></span>
    <h2>Choose a new password</h2>
    <p><?php echo $reset ? 'Use 12 to 72 characters. A short sentence is easy to remember and hard to guess.' : 'This reset link is invalid or has expired.'; ?></p>
</header>
<?php auth_alerts($error); ?>
<?php if (!$reset): ?>
    <a class="btn btn-outline auth-secondary" href="forgot_password.php">Request a new link</a>
<?php else: ?>
<form class="auth-form" method="post">
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="token" value="<?php echo e($token); ?>">
    <div class="auth-field">
        <label for="password">New password</label>
        <div class="auth-input"><?php echo auth_icon('lock'); ?><input id="password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required autofocus></div>
    </div>
    <div class="auth-field">
        <label for="confirm_password">Confirm new password</label>
        <div class="auth-input"><?php echo auth_icon('lock'); ?><input id="confirm_password" name="confirm_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required></div>
    </div>
    <button type="submit" class="auth-submit">Update password <?php echo auth_icon('arrow'); ?></button>
</form>
<?php endif; ?>
<p class="auth-switch"><a href="login.php">← Back to sign in</a></p>
<?php auth_page_end(); ?>