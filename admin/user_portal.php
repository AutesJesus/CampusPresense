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
$stmt = $conn->prepare('SELECT first_name, last_name, email FROM admins WHERE id = ?');
$stmt->bind_param('i', $adminId);
$stmt->execute();
$staff = $stmt->get_result()->fetch_assoc();
$user = staff_user_account($conn, $adminId);
$error = flash('error');
$notice = flash('ok');
unset($_SESSION['staff_user_link']);
if ($user) {
    try {
        staff_user_open($conn);
        redirect('../user/dashboard.php');
    } catch (RuntimeException $failure) {
        $error = $failure->getMessage();
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? 'create');
    if ($action === 'link_existing' || ($action === 'create' && staff_user_existing_email($conn, trim((string) ($_POST['email'] ?? ''))))) {
        $error = $action === 'create' && strcasecmp(trim((string) ($_POST['email'] ?? '')), trim((string) $staff['email'])) !== 0
            ? 'That email belongs to an existing campus account. Sign in to that account first to link it.'
            : staff_user_link_existing($conn);
    } elseif (in_array($action, ['create', 'link_current'], true)) {
        $error = staff_user_setup($conn, $_POST, $action === 'link_current');
    } else {
        $error = 'Reload this page to link your existing campus account.';
    }
    if (!$error) redirect('user_portal.php');
}
$linkEmail = trim((string) ($staff['email'] ?? ''));
$existingEmail = $linkEmail !== '' ? staff_user_existing_email($conn, $linkEmail) : null;
require_once __DIR__ . '/../includes/auth_layout.php';
auth_page_start('Your campus profile', ['base' => '../', 'portal' => 'admin']);
?>
<header class="auth-head"><h2>Your campus profile</h2><p>Use your staff login for your own attendance, RFID card, notifications and campus map.</p></header>
<?php auth_alerts($error, $notice); ?>
<?php if (!$user): ?>
<?php if (current_user()): ?>
<form class="auth-form" method="post" data-native>
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="link_current">
    <p>Link your signed-in campus account, <strong>@<?php echo e(current_user()['username']); ?></strong>, to your staff login.</p>
    <button type="submit" class="auth-submit">Link my campus account</button>
</form>
<?php else: ?>
<?php if (!$existingEmail): ?>
<form class="auth-form" method="post" data-native>
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="create">
    <?php foreach (['first_name' => 'First name', 'last_name' => 'Last name', 'email' => 'Email', 'department' => 'Department', 'phone' => 'Phone (optional)'] as $key => $label): ?>
    <div class="auth-field"><label for="personal-<?php echo $key; ?>"><?php echo $label; ?></label><input id="personal-<?php echo $key; ?>" name="<?php echo $key; ?>" type="<?php echo $key === 'email' ? 'email' : 'text'; ?>" maxlength="<?php echo in_array($key, ['first_name', 'last_name'], true) ? 80 : ($key === 'phone' ? 30 : ($key === 'email' ? 120 : 150)); ?>" value="<?php echo e((string) ($_POST[$key] ?? $staff[$key] ?? ($key === 'department' ? PROGRAMS_OFFICE : ''))); ?>" <?php echo $key !== 'phone' ? 'required' : ''; ?>></div>
    <?php endforeach; ?>
    <button type="submit" class="auth-submit">Create my campus profile</button>
</form>
<?php else: ?>
<p>Your email already has a campus account. Link it to your staff login to keep your existing profile, RFID card and history.</p>
<form class="auth-form" method="post" data-native>
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="link_existing">
    <p><strong><?php echo e($linkEmail); ?></strong></p>
    <button type="submit" class="auth-submit">Link my existing account</button>
</form>
<?php endif; ?>
<p class="auth-switch">You can also <a href="../login.php">sign in to your existing campus account</a>, then return here to link it.</p>
<?php endif; ?>
<?php endif; ?>
<p class="auth-switch"><a href="dashboard.php">Back to staff console</a></p>
<?php auth_page_end('../'); ?>
