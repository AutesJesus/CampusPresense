<?php
// Confirms a user's email address with the 6-digit code sent after sign-up (or at sign-in while unverified),
// then signs them in.
require_once __DIR__ . '/includes/init.php';

$userId = (int) ($_SESSION['pending_verify_user'] ?? 0);
if (!$userId || current_user()) redirect(current_user() ? 'user/dashboard.php' : 'login.php');
$maskedEmail = (string) ($_SESSION['pending_verify_email'] ?? 'your email');

$lookup = $conn->prepare('SELECT id, username, first_name, last_name, email, is_banned, email_verified_at FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1');
$lookup->bind_param('i', $userId);
$lookup->execute();
$account = $lookup->get_result()->fetch_assoc();
$lookup->close();
if (!$account || !empty($account['is_banned'])) {
    unset($_SESSION['pending_verify_user'], $_SESSION['pending_verify_email']);
    flash('error', 'That account is not available. Contact an administrator for help.');
    redirect('login.php');
}

$signIn = static function (array $account) use ($conn): void {
    record_auth_attempt($conn, 'user', $account['username'], true);
    session_regenerate_id(true);
    unset($_SESSION['_csrf_token'], $_SESSION['pending_verify_user'], $_SESSION['pending_verify_email']);
    $_SESSION['user'] = ['id' => (int) $account['id'], 'username' => $account['username'], 'first_name' => $account['first_name'], 'last_name' => $account['last_name']];
    remember_after_sign_in($conn, (int) $account['id']);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') === 'resend') {
        $sent = campus_email_code($conn, $userId, (string) $account['email'], 'verify_email', 'Verify your email for Campus Presense', 'Here is a new code to confirm this is your email address.');
        flash($sent ? 'ok' : 'error', $sent ? "A new code is on its way to {$maskedEmail}." : 'Please wait a minute before asking for another code.');
        redirect('verify_account.php');
    }

    $code = trim((string) ($_POST['code'] ?? ''));
    $q = $conn->prepare("SELECT id, code_hash, attempts, expires_at FROM user_email_challenges WHERE user_id = ? AND purpose = 'verify_email' ORDER BY id DESC LIMIT 1");
    $q->bind_param('i', $userId);
    $q->execute();
    $challenge = $q->get_result()->fetch_assoc();
    $q->close();
    $valid = $challenge && (int) $challenge['attempts'] < 5 && strtotime($challenge['expires_at']) > time()
        && preg_match('/^\d{6}$/', $code) && password_verify($code, $challenge['code_hash']);
    if (!$valid) {
        if ($challenge) {
            $bad = $conn->prepare('UPDATE user_email_challenges SET attempts = attempts + 1 WHERE id = ?');
            $bad->bind_param('i', $challenge['id']);
            $bad->execute();
            $bad->close();
        }
        $tooMany = $challenge && (int) $challenge['attempts'] + 1 >= 5;
        flash('error', !$challenge || strtotime($challenge['expires_at']) <= time() ? 'That code has expired. Send a new one below.'
            : ($tooMany ? 'Too many wrong tries. Send a new code below.' : "That code isn't right. Check the email and try again."));
        redirect('verify_account.php');
    }

    $verify = $conn->prepare('UPDATE users SET email_verified_at = COALESCE(email_verified_at, CURRENT_TIMESTAMP) WHERE id = ?');
    $verify->bind_param('i', $userId);
    $verify->execute();
    $verify->close();
    $clear = $conn->prepare("DELETE FROM user_email_challenges WHERE user_id = ? AND purpose = 'verify_email'");
    $clear->bind_param('i', $userId);
    $clear->execute();
    $clear->close();
    $signIn($account);
    flash('ok', 'Your email is verified. Welcome to Campus Presense!');
    redirect('user/dashboard.php');
}

$error = flash('error');
$ok = flash('ok');
?>
<?php require_once __DIR__ . '/includes/auth_layout.php'; auth_page_start('Verify your email'); ?>
<header class="auth-head">
    <span class="auth-icon-badge"><?php echo auth_icon('mail'); ?></span>
    <h2>Verify your email</h2>
    <p>We sent a 6-digit code to <strong><?php echo e($maskedEmail); ?></strong>. Enter it below to finish signing in. The code expires in 10 minutes.</p>
</header>
<?php auth_alerts($error, $ok); ?>
<form class="auth-form" method="post" action="verify_account.php">
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="action" value="verify">
    <div class="auth-field">
        <label for="code">Verification code</label>
        <input id="code" name="code" class="auth-code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus placeholder="000000">
    </div>
    <button type="submit" class="auth-submit">Verify and continue <?php echo auth_icon('arrow'); ?></button>
</form>
<form class="auth-resend" method="post" action="verify_account.php">
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="action" value="resend">
    <p class="auth-switch">Didn't get it? Check your spam folder, or <button type="submit" class="auth-link-button">send a new code</button>.</p>
</form>
<p class="auth-switch"><a href="login.php">Use a different account</a></p>
<?php auth_page_end(); ?>
