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
$notice = flash('ok');
if ($user) {
    try {
        staff_user_open($conn);
        redirect('../user/dashboard.php');
    } catch (RuntimeException $failure) {
        $error = $failure->getMessage();
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? 'create');
    if ($action === 'link_cancel') {
        unset($_SESSION['staff_user_link']);
        redirect('user_portal.php');
    } elseif ($action === 'link_verify') {
        $error = staff_user_link_verify($conn, (string) ($_POST['code'] ?? ''));
    } elseif ($action === 'link_send' || ($action === 'create' && staff_user_existing_email($conn, trim((string) ($_POST['email'] ?? ''))))) {
        $error = staff_user_link_request($conn, (string) ($_POST['email'] ?? ''));
        if (!$error) flash('ok', 'Check your email for the linking code. Your existing profile, RFID card and history will be kept.');
    } else {
        $error = staff_user_setup($conn, $_POST, $action === 'link_current');
    }
    if (!$error) redirect('user_portal.php');
}
$stmt = $conn->prepare('SELECT first_name, last_name, email FROM admins WHERE id = ?');
$stmt->bind_param('i', $adminId);
$stmt->execute();
$staff = $stmt->get_result()->fetch_assoc();
$pendingLink = $_SESSION['staff_user_link'] ?? null;
if ($pendingLink && (int) $pendingLink['admin_id'] !== $adminId) {
    unset($_SESSION['staff_user_link']);
    $pendingLink = null;
}
$linkEmail = trim((string) ($_POST['email'] ?? $staff['email'] ?? ''));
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
<?php elseif ($pendingLink): ?>
<form class="auth-form" method="post" data-native>
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="link_verify">
    <p>Enter the code sent to <strong><?php echo e(campus_mask_email($pendingLink['email'])); ?></strong> to link your existing campus account. Your profile, RFID card and history stay with it.</p>
    <div class="auth-field"><label for="link-code">Verification code</label><input id="link-code" class="auth-code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus></div>
    <button type="submit" class="auth-submit">Verify and link my account</button>
</form>
<form class="auth-form" method="post" data-native>
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="link_send"><input type="hidden" name="email" value="<?php echo e($pendingLink['email']); ?>">
    <button type="submit" class="btn btn-outline">Request a code</button>
</form>
<form method="post" data-native><input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="link_cancel"><button type="submit" class="btn btn-outline">Use another account</button></form>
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
<?php endif; ?>
<form class="auth-form" method="post" data-native>
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="link_send">
    <div class="auth-field"><label for="link-email">Existing campus account email</label><input id="link-email" type="email" name="email" maxlength="120" value="<?php echo e($linkEmail); ?>" required></div>
    <button type="submit" class="<?php echo $existingEmail ? 'auth-submit' : 'btn btn-outline'; ?>">Send code to link existing account</button>
</form>
<p class="auth-switch">You can also <a href="../login.php">sign in to your existing campus account</a>, then return here to link it.</p>
<?php endif; ?>
<?php endif; ?>
<p class="auth-switch"><a href="dashboard.php">Back to staff console</a></p>
<?php auth_page_end('../'); ?>
