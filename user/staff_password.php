<?php
require_once __DIR__ . '/../includes/init.php';
header('Cache-Control: no-store');
require_admin();
if (!staff_user_role_allowed(staff_role())) { http_response_code(403); exit('This staff role cannot use the user portal.'); }
$adminId = (int) current_admin()['id'];
$stmt = $conn->prepare('SELECT username, password_hash, must_change_password FROM admins WHERE id = ?');
$stmt->bind_param('i', $adminId); $stmt->execute();
$account = $stmt->get_result()->fetch_assoc();
$error = flash('error');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current = (string) ($_POST['current_password'] ?? '');
    $password = (string) ($_POST['new_password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');
    $error = verify_current_password($conn, 'admin', $account['username'], $account['password_hash'], $current);
    if (!$error && (strlen($password) < 8 || strlen($password) > 72 || $password !== $confirm)) $error = 'Choose a password of 8–72 characters and enter the same password twice.';
    if (!$error) {
        db_begin($conn);
        try {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare('UPDATE admins SET password_hash = ?, must_change_password = 0 WHERE id = ?');
            $stmt->bind_param('si', $hash, $adminId); $stmt->execute();
            staff_remember_forget_all($conn, $adminId, true);
            admin_audit_log($conn, 'admin_password_changed', 'admin', $adminId, ['portal' => 'user app']);
            db_commit($conn);
            $_SESSION['admin']['must_change_password'] = 0;
            flash('ok', 'Staff password updated. Use it on both login pages.');
            redirect(staff_user_route('profile'));
        } catch (Throwable $failure) { db_rollback($conn); throw $failure; }
    }
}
require_once __DIR__ . '/../includes/auth_layout.php';
auth_page_start('Your staff password', ['base' => '../']);
?>
<header class="auth-head"><h2><?php echo $account['must_change_password'] ? 'Choose your own password' : 'Change staff password'; ?></h2><p>Your staff password works in both the app and staff console.</p></header>
<?php auth_alerts($error); ?>
<form class="auth-form" method="post" data-native>
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
    <div class="auth-field"><label for="current-password">Current staff password</label><input id="current-password" name="current_password" type="password" maxlength="72" autocomplete="current-password" required></div>
    <div class="auth-field"><label for="new-password">New password</label><input id="new-password" name="new_password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required></div>
    <div class="auth-field"><label for="confirm-password">Confirm new password</label><input id="confirm-password" name="confirm_password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required></div>
    <button type="submit" class="auth-submit">Save staff password</button>
</form>
<?php if (!$account['must_change_password']): ?><p class="auth-switch"><a href="<?php echo e(staff_user_route('profile')); ?>">Back to my profile</a></p><?php endif; ?>
<?php auth_page_end('../'); ?>
