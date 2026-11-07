<?php
require_once __DIR__ . '/includes/init.php';
$challengeId = (int)($_SESSION['pending_login_challenge'] ?? 0); $uid = (int)($_SESSION['pending_login_user'] ?? 0);
if (!$challengeId || !$uid || current_user()) redirect('login.php');
$error = flash('error');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = trim($_POST['code'] ?? ''); $q = $conn->prepare('SELECT c.code_hash, c.attempts, c.expires_at, u.id, u.username, u.first_name, u.last_name, u.is_banned FROM user_email_challenges c JOIN users u ON u.id = c.user_id WHERE c.id = ? AND c.user_id = ? AND c.purpose = \'login\' LIMIT 1');
    $q->bind_param('ii', $challengeId, $uid); $q->execute(); $record = $q->get_result()->fetch_assoc(); $q->close();
    $good = $record && (int)$record['attempts'] < 5 && strtotime($record['expires_at']) > time() && preg_match('/^\d{6}$/', $code) && password_verify($code, $record['code_hash']) && empty($record['is_banned']);
    if (!$good) {
        if ($record) { $bad = $conn->prepare('UPDATE user_email_challenges SET attempts = attempts + 1 WHERE id = ?'); $bad->bind_param('i', $challengeId); $bad->execute(); $bad->close(); }
        flash('error', 'That code is invalid, expired, or the account is unavailable.'); redirect('verify_login.php');
    }
    $clear = $conn->prepare('DELETE FROM user_email_challenges WHERE user_id = ? AND purpose = \'login\''); $clear->bind_param('i', $uid); $clear->execute(); $clear->close();
    record_auth_attempt($conn, 'user', $record['username'], true); session_regenerate_id(true); unset($_SESSION['_csrf_token'], $_SESSION['pending_login_challenge'], $_SESSION['pending_login_user']);
    $_SESSION['user'] = ['id'=>(int)$record['id'], 'username'=>$record['username'], 'first_name'=>$record['first_name'], 'last_name'=>$record['last_name']]; unset($_SESSION['staff_user_admin_id']); remember_after_sign_in($conn, (int) $record['id']); redirect('user/dashboard.php');
}
?>
<?php require_once __DIR__ . '/includes/auth_layout.php'; auth_page_start('Verify sign-in'); ?>
<header class="auth-head">
    <span class="auth-icon-badge"><?php echo auth_icon('mail'); ?></span>
    <h2>Check your email</h2>
    <p>We sent a 6-digit sign-in code to your account email. It expires in a few minutes.</p>
</header>
<?php auth_alerts($error); ?>
<form class="auth-form" method="post">
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
    <div class="auth-field">
        <label for="code">Sign-in code</label>
        <input id="code" name="code" class="auth-code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus placeholder="000000">
    </div>
    <button type="submit" class="auth-submit">Verify and sign in <?php echo auth_icon('arrow'); ?></button>
</form>
<p class="auth-switch">Didn't get it? Check spam, or <a href="login.php">start again</a> to get a new code.</p>
<?php auth_page_end(); ?>