<?php
require_once __DIR__ . '/../includes/init.php';
require_admin();
require_permission('users.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
    $decision = $_POST['decision'] ?? '';
    if (!$userId || !in_array($decision, ['approve', 'reject'], true)) {
        flash('error', 'Choose a valid role request.');
        redirect('role_requests.php');
    }
    $request = $conn->prepare("SELECT username, requested_role, role_request_status FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1");
    $request->bind_param('i', $userId);
    $request->execute();
    $requestData = $request->get_result()->fetch_assoc();
    $request->close();
    if (!$requestData || $requestData['role_request_status'] !== 'pending' || !in_array($requestData['requested_role'], ['instructor', 'employee', 'professor'], true)) {
        flash('error', 'That role request is no longer pending.');
        redirect('role_requests.php');
    }
    if ($decision === 'approve') {
        $update = $conn->prepare("UPDATE users SET account_role = 'employee', role_request_status = 'approved' WHERE id = ? AND role_request_status = 'pending'");
        $update->bind_param('i', $userId);
        $update->execute();
        $updated = $update->affected_rows === 1;
        $update->close();
        $message = $updated ? 'The Employee role was approved for @' . $requestData['username'] . '.' : 'That request has already been handled.';
        $auditAction = 'user_role_request_approved';
    } else {
        $update = $conn->prepare("UPDATE users SET account_role = 'student', role_request_status = 'rejected' WHERE id = ? AND role_request_status = 'pending'");
        $update->bind_param('i', $userId);
        $update->execute();
        $updated = $update->affected_rows === 1;
        $update->close();
        $message = $updated ? 'The request for @' . $requestData['username'] . ' was rejected. The account remains a Student account.' : 'That request has already been handled.';
        $auditAction = 'user_role_request_rejected';
    }
    if ($updated) {
        admin_audit_log($conn, $auditAction, 'user', (int) $userId, ['requested_role' => 'employee', 'decision' => $decision]);
        if ($decision === 'approve') {
            notify_user($conn, (int) $userId, 'account', 'ok', 'Your Employee role was approved', 'An administrator approved your request. Your account now has the Employee role.', 'settings.php');
        } else {
            notify_user($conn, (int) $userId, 'account', 'warn', "Your role request wasn't approved", 'Your account stays a Student account. Contact an administrator if you have questions.', 'settings.php');
        }
    }
    flash($updated ? 'ok' : 'error', $message);
    redirect('role_requests.php');
}

$requests = $conn->query("SELECT id, username, first_name, last_name, email, department_course, requested_role, created_at FROM users WHERE deleted_at IS NULL AND role_request_status = 'pending' ORDER BY created_at ASC, id ASC");
$activeNav = 'role-requests';
$pageTitle = 'Role Requests | Campus Presence';
$pageHeading = 'Role Requests';
require __DIR__ . '/../includes/admin_layout_start.php';
$error = flash('error');
$ok = flash('ok');
?>
<section class="card dashboard-section role-requests-page">
    <div class="section-heading"><div><p class="kicker">Account review</p><h2>Role requests</h2><p class="muted">Review requests for Employee access.</p></div><span class="user-result-count"><?php echo (int) $requests->num_rows; ?> pending</span></div>
    <?php if ($error): ?><div class="alert alert-error"><?php echo e($error); ?></div><?php endif; ?>
    <?php if ($ok): ?><div class="alert alert-ok"><?php echo e($ok); ?></div><?php endif; ?>
    <?php if ($requests->num_rows === 0): ?>
        <div class="scanner-history-empty"><span aria-hidden="true">✓</span><h3>No pending role requests</h3><p>New Employee access requests will appear here.</p></div>
    <?php else: ?>
        <div class="role-request-list">
            <?php while ($request = $requests->fetch_assoc()): ?>
                <article class="role-request-card" id="role-request-<?php echo (int) $request['id']; ?>">
                    <div class="role-request-person"><span class="user-profile-avatar" aria-hidden="true"><?php echo e(strtoupper(substr($request['first_name'], 0, 1) . substr($request['last_name'], 0, 1))); ?></span><div><h3><?php echo e($request['first_name'] . ' ' . $request['last_name']); ?></h3><p>@<?php echo e($request['username']); ?> · <?php echo e($request['department_course']); ?></p></div></div>
                    <div class="role-request-detail"><span>Requested role</span><strong><?php echo e(in_array($request['requested_role'], ['instructor', 'employee', 'professor'], true) ? 'Employee' : 'Student'); ?></strong></div>
                    <div class="role-request-detail"><span>Email</span><strong><?php echo e($request['email']); ?></strong></div>
                    <div class="role-request-detail"><span>Registered</span><strong><?php echo e(date('M j, Y', strtotime($request['created_at']))); ?></strong></div>
                    <div class="role-request-actions"><form method="post" action="role_requests.php"><input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="user_id" value="<?php echo (int) $request['id']; ?>"><input type="hidden" name="decision" value="approve"><button type="submit">Approve role</button></form><form method="post" action="role_requests.php" onsubmit="return confirm('Reject this role request? The account will remain a Student account.');"><input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="user_id" value="<?php echo (int) $request['id']; ?>"><input type="hidden" name="decision" value="reject"><button type="submit" class="btn-danger">Reject</button></form><a class="btn btn-outline" href="users.php?id=<?php echo (int) $request['id']; ?>">View account</a></div>
                </article>
            <?php endwhile; ?>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
