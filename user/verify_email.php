<?php
/**
 * Email codes for a signed-in user:
 *   ?purpose=verify  confirm the account's email address (from the "verify your email" bar); sends a code when opened
 *   ?purpose=enable  turn on two-step sign-in (started from Profile, which sends the code)
 */
require_once __DIR__ . '/../includes/init.php';
require_user();
$uid = (int) current_user()['id'];
$isVerify = ($_GET['purpose'] ?? '') === 'verify';
$purpose = $isVerify ? 'verify_email' : (($_GET['purpose'] ?? '') === 'enable' ? 'enable_2fa' : '');
if ($purpose === 'enable_2fa' && (int) ($_SESSION['pending_2fa_setup_user'] ?? 0) !== $uid) redirect('settings.php');
if ($purpose === '') redirect('settings.php');
$self = 'verify_email.php?purpose=' . ($isVerify ? 'verify' : 'enable');
$profile = user_profile($conn);

if ($isVerify) {
    if (!empty($profile['email_verified_at'])) {
        flash('ok', 'Your email is already verified.');
        redirect('dashboard.php');
    }
    // Send a code when the page opens (unless one is still valid) or when "Send a new code" is pressed.
    $resend = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'resend';
    $live = $conn->prepare("SELECT id FROM user_email_challenges WHERE user_id = ? AND purpose = 'verify_email' AND expires_at > NOW() LIMIT 1");
    $live->bind_param('i', $uid);
    $live->execute();
    $hasLiveCode = (bool) $live->get_result()->fetch_assoc();
    $live->close();
    if ($resend || ($_SERVER['REQUEST_METHOD'] === 'GET' && !$hasLiveCode)) {
        if (!campus_mail_ready()) {
            flash('error', "Email isn't set up on this server yet, so we can't send a code. Please try again later.");
        } elseif (campus_email_code($conn, $uid, (string) $profile['email'], 'verify_email', 'Verify your email for Campus Presense', 'Confirm this is your email address for Campus Presense.')) {
            flash('ok', 'We sent a 6-digit code to ' . campus_mask_email((string) $profile['email']) . '. It may take a minute; check Spam too.');
        } elseif (empty($GLOBALS['campus_mail_last_error'])) {
            flash('error', 'A code was sent less than a minute ago. Wait a moment before asking for another.');
        } else {
            flash('error', "We couldn't send the email right now. Try again in a few minutes.");
        }
        redirect($self);
    }
}

$error = flash('error'); $ok = flash('ok');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = trim($_POST['code'] ?? '');
    $q = $conn->prepare('SELECT id, code_hash, attempts FROM user_email_challenges WHERE user_id = ? AND purpose = ? AND expires_at > NOW() ORDER BY id DESC LIMIT 1');
    $q->bind_param('is', $uid, $purpose); $q->execute(); $challenge = $q->get_result()->fetch_assoc(); $q->close();
    if (!$challenge || (int)$challenge['attempts'] >= 5 || !preg_match('/^\d{6}$/', $code) || !password_verify($code, $challenge['code_hash'])) {
        if ($challenge) { $bad = $conn->prepare('UPDATE user_email_challenges SET attempts = attempts + 1 WHERE id = ?'); $bad->bind_param('i', $challenge['id']); $bad->execute(); $bad->close(); }
        flash('error', 'That code is invalid or expired.'); redirect($self);
    }
    if ($isVerify) {
        $done = $conn->prepare('UPDATE users SET email_verified_at = COALESCE(email_verified_at, CURRENT_TIMESTAMP) WHERE id = ?');
    } else {
        $done = $conn->prepare('UPDATE users SET email_2fa_enabled = 1, email_verified_at = CURRENT_TIMESTAMP WHERE id = ?');
    }
    $done->bind_param('i', $uid); $done->execute(); $done->close();
    $consume = $conn->prepare('DELETE FROM user_email_challenges WHERE user_id = ? AND purpose = ?'); $consume->bind_param('is', $uid, $purpose); $consume->execute(); $consume->close();
    if ($isVerify) { flash('ok', 'Thanks! Your email is verified.'); redirect('dashboard.php'); }
    unset($_SESSION['pending_2fa_setup_user']); flash('ok', 'Email two-step sign-in is now enabled.'); redirect('settings.php');
}
?>
<?php require_once __DIR__ . '/../includes/auth_layout.php'; auth_page_start('Verify your email', ['base' => '../']); ?>
<header class="auth-head">
    <span class="auth-icon-badge"><?php echo auth_icon('shield'); ?></span>
    <h2><?php echo $isVerify ? 'Verify your email' : 'Turn on two-step sign-in'; ?></h2>
    <p><?php echo $isVerify ? 'Enter the 6-digit code we sent to ' . e(campus_mask_email((string) $profile['email'])) . '.' : 'Enter the 6-digit code we sent to your account email.'; ?></p>
</header>
<?php auth_alerts($error, $ok); ?>
<form class="auth-form" method="post" action="<?php echo e($self); ?>">
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
    <div class="auth-field">
        <label for="code">Verification code</label>
        <input id="code" name="code" class="auth-code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus placeholder="••••••">
    </div>
    <button type="submit" class="auth-submit"><?php echo $isVerify ? 'Verify email' : 'Verify and turn on'; ?> <?php echo auth_icon('arrow'); ?></button>
</form>
<?php if ($isVerify): ?>
<form class="auth-resend" method="post" action="<?php echo e($self); ?>">
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="action" value="resend">
    <p class="auth-switch">Didn't get it? Check your spam folder, or <button type="submit" class="auth-link-button">send a new code</button>.</p>
</form>
<p class="auth-switch"><a href="dashboard.php">← Do this later</a> · <a href="settings.php#personal">Wrong email? Change it in Profile</a></p>
<?php else: ?>
<p class="auth-switch"><a href="settings.php">← Back to profile</a></p>
<?php endif; ?>
<?php auth_page_end('../'); ?>
