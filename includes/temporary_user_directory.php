<?php
// Included by users.php after its normal authentication and directory permission checks.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_permission('users.manage');
    $problem = temporary_card_save($conn, (int) ($_POST['scan_id'] ?? 0), (string) ($_POST['full_name'] ?? ''), (string) ($_POST['student_id'] ?? ''), !empty($_POST['remove_temporary_photo']));
    flash($problem ? 'error' : 'ok', $problem ?? 'Temporary details updated.');
    redirect('users.php?status=temporary');
}
$q = substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$page = max(1, (int) ($_GET['page'] ?? 1));
$like = '%' . addcslashes($q, '%_\\') . '%';
// A card assigned through any existing registration/profile workflow leaves this list automatically.
$where = "NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)
    AND (t.full_name LIKE ? OR t.student_id LIKE ? OR t.rfid_number LIKE ?)";
$stmt = $conn->prepare("SELECT COUNT(*) AS n FROM temporary_rfid_profiles t WHERE {$where}");
$stmt->bind_param('sss', $like, $like, $like);
$stmt->execute();
$count = (int) $stmt->get_result()->fetch_assoc()['n'];
$pages = max(1, (int) ceil($count / 25));
$page = min($page, $pages);
$offset = ($page - 1) * 25;
$stmt = $conn->prepare("SELECT t.*,
    (SELECT MAX(s.id) FROM rfid_scans s WHERE s.temporary_profile_id = t.id AND s.user_id IS NULL) AS scan_id,
    (SELECT MAX(s.scanned_at) FROM rfid_scans s WHERE s.temporary_profile_id = t.id) AS last_scan,
    (SELECT s.direction FROM rfid_scans s WHERE s.temporary_profile_id = t.id AND s.result = 'recognized' ORDER BY s.scanned_at DESC, s.id DESC LIMIT 1) AS direction
    FROM temporary_rfid_profiles t WHERE {$where} ORDER BY t.full_name, t.id LIMIT 25 OFFSET ?");
$stmt->bind_param('sssi', $like, $like, $like, $offset);
$stmt->execute();
$people = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$activeNav = 'users';
$pageTitle = 'Temporary Users | Campus Presence';
$pageHeading = 'User Management';
require __DIR__ . '/admin_layout_start.php';
?>
<div class="dashboard-head"><div><h2>Temporary Users</h2><p class="page-subtitle">RFID identities awaiting registration. These profiles cannot sign in.</p></div></div>
<nav class="user-status-chips" aria-label="User directory"><a class="user-status-chip" href="users.php">Registered users</a><a class="user-status-chip is-active" href="users.php?status=temporary" aria-current="page">Temporary Users <strong><?php echo $count; ?></strong></a></nav>
<?php foreach (['ok', 'error'] as $kind): if ($message = flash($kind)): ?><div class="alert alert-<?php echo $kind; ?>" role="status"><?php echo e($message); ?></div><?php endif; endforeach; ?>
<section class="card user-directory">
    <form class="user-filter-bar" method="get" action="users.php"><input type="hidden" name="status" value="temporary"><label class="user-filter-search"><span class="visually-hidden">Search temporary users</span><input type="search" name="q" value="<?php echo e($q); ?>" placeholder="Search full name, student ID or RFID"></label><button type="submit">Search</button></form>
    <div class="table-wrap"><table class="users-table"><thead><tr><th>Full name</th><th>Student ID</th><th>RFID</th><th>Last scan</th><th>Last direction</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($people as $person): ?>
    <tr><td><div class="user-identity"><?php echo user_avatar(temporary_scan_identity($person)); ?><div><strong><?php echo e($person['full_name']); ?></strong><small class="muted">Temporary user</small></div></div></td><td><?php echo e($person['student_id']); ?></td><td><?php echo rfid_masked($person['rfid_number']); ?></td><td><?php echo $person['last_scan'] ? e(date('M j, Y g:i A', strtotime($person['last_scan']))) : 'Never'; ?></td><td><?php echo e(ucfirst($person['direction'] ?? '') ?: 'Unknown'); ?></td><td>
        <a class="btn btn-outline btn-sm" href="scan_history.php?temporary=<?php echo (int) $person['id']; ?>">Scan history<?php echo admin_can('users.manage') ? ' / Assign card' : ''; ?></a>
        <?php if (admin_can('users.manage') && $person['scan_id']): ?><button type="button" class="btn-outline btn-sm" data-temporary-scan="<?php echo (int) $person['scan_id']; ?>" data-temporary-name="<?php echo e($person['full_name']); ?>" data-temporary-photo="<?php echo e($person['profile_picture'] ?? ''); ?>" data-temporary-student="<?php echo e($person['student_id']); ?>">Edit info</button><?php endif; ?>
    </td></tr>
    <?php endforeach; ?>
    <?php if (!$people): ?><tr><td colspan="6">No temporary users found. Add temporary details beside an unknown card in Scan History.</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php if ($pages > 1): ?><nav class="pagination" aria-label="Temporary users pages"><?php if ($page > 1): ?><a href="users.php?<?php echo e(http_build_query(['status' => 'temporary', 'q' => $q, 'page' => $page - 1])); ?>">Previous</a><?php endif; ?><span>Page <?php echo $page; ?> of <?php echo $pages; ?></span><?php if ($page < $pages): ?><a href="users.php?<?php echo e(http_build_query(['status' => 'temporary', 'q' => $q, 'page' => $page + 1])); ?>">Next</a><?php endif; ?></nav><?php endif; ?>
</section>
<?php
$temporaryFormAction = 'users.php?status=temporary';
require __DIR__ . '/temporary_user_dialog.php';
require __DIR__ . '/admin_layout_end.php';
