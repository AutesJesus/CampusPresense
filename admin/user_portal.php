<?php
require_once __DIR__ . '/../includes/init.php';
header('Cache-Control: no-store');
if (str_contains($_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? '', 'prefetch')) {
    http_response_code(204);
    exit;
}
require_admin();
if (!staff_user_role_allowed(staff_role())) {
    http_response_code(403);
    exit('Personal campus profiles are available to Admin, Security and DRRM staff.');
}
$adminId = (int) current_admin()['id'];
$user = staff_user_account($conn, $adminId);
$error = flash('error');
if ($user) {
    try {
        staff_user_open($conn);
        redirect('../user/dashboard.php');
    } catch (RuntimeException $failure) {
        $error = $failure->getMessage();
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $error = staff_user_setup($conn, $_POST, ($_POST['action'] ?? '') === 'link_current');
    if (!$error) redirect('user_portal.php');
}
$stmt = $conn->prepare('SELECT first_name, last_name, email FROM admins WHERE id = ?');
$stmt->bind_param('i', $adminId);
$stmt->execute();
$staff = $stmt->get_result()->fetch_assoc();
require_once __DIR__ . '/../includes/auth_layout.php';
auth_page_start('Your campus profile', ['base' => '../', 'portal' => 'admin']);
?>
<header class="auth-head"><h2>Your campus profile</h2><p>Use your staff login for your own attendance, RFID card, notifications and campus map.</p></header>
<?php auth_alerts($error); ?>
<?php if (!$user): ?>
<?php if (current_user()): ?>
<form class="auth-form" method="post" data-native>
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="link_current">
    <p>Link your signed-in campus account, <strong>@<?php echo e(current_user()['username']); ?></strong>, to your staff login.</p>
    <button type="submit" class="auth-submit">Link my campus account</button>
</form>
<?php else: ?>
<form class="auth-form" method="post" data-native>
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="create">
    <?php foreach (['first_name' => 'First name', 'last_name' => 'Last name', 'email' => 'Email', 'department' => 'Department', 'phone' => 'Phone (optional)'] as $key => $label): ?>
    <div class="auth-field"><label for="personal-<?php echo $key; ?>"><?php echo $label; ?></label><input id="personal-<?php echo $key; ?>" name="<?php echo $key; ?>" type="<?php echo $key === 'email' ? 'email' : 'text'; ?>" maxlength="<?php echo in_array($key, ['first_name', 'last_name'], true) ? 80 : ($key === 'phone' ? 30 : ($key === 'email' ? 120 : 150)); ?>" value="<?php echo e((string) ($_POST[$key] ?? $staff[$key] ?? ($key === 'department' ? PROGRAMS_OFFICE : ''))); ?>" <?php echo $key !== 'phone' ? 'required' : ''; ?>></div>
    <?php endforeach; ?>
    <button type="submit" class="auth-submit">Create my campus profile</button>
</form>
<p class="auth-switch">Already have a campus account? <a href="../login.php">Sign in to it</a>, then return here to link it.</p>
<?php endif; ?>
<?php endif; ?>
<p class="auth-switch"><a href="dashboard.php">Back to staff console</a></p>
<?php auth_page_end('../'); ?>
