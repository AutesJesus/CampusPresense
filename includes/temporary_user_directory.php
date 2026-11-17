<?php
// Temporary directory content inside the shared User Management page.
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
$matches = admin_can('users.manage') ? temporary_account_matches($conn, $people) : [];
?>
<section class="card user-directory" data-ajax-region>
    <form class="user-filter-bar" method="get" action="users.php"><input type="hidden" name="status" value="temporary"><label class="user-filter-search"><span class="visually-hidden">Search temporary users</span><input type="search" name="q" value="<?php echo e($q); ?>" placeholder="Search full name, student ID or RFID"></label><button type="submit">Search</button></form>
    <p class="muted temporary-users-note">Temporary users are for RFID only: no sign-in. When one registers, assign their card to the new account and every tap moves to it.</p>
    <div class="table-wrap"><table class="users-table"><thead><tr><th>Full name</th><th>School ID</th><th>Course &amp; year</th><th>RFID</th><th>Last scan</th><th>Last direction</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($people as $person): ?>
    <tr><td><div class="user-identity"><?php echo user_avatar(temporary_scan_identity($person)); ?><div><strong><?php echo e($person['full_name']); ?></strong><small class="muted">Temporary user</small></div></div></td><td><?php echo e($person['student_id']); ?></td><td><?php echo e(temporary_course_label($person) ?: '—'); ?><?php if (!empty($person['sex']) && isset(SEX_OPTIONS[$person['sex']])): ?><small class="muted"><?php echo e(SEX_OPTIONS[$person['sex']]); ?></small><?php endif; ?></td><td><?php echo rfid_masked($person['rfid_number']); ?></td><td><?php echo $person['last_scan'] ? e(date('M j, Y g:i A', strtotime($person['last_scan']))) : 'Never'; ?></td><td><?php echo e(ucfirst($person['direction'] ?? '') ?: 'Unknown'); ?></td><td>
        <a class="btn btn-outline btn-sm" href="scan_history.php?temporary=<?php echo (int) $person['id']; ?>">Scan history</a>
        <?php if (admin_can('users.manage')): $match = $matches[(int) $person['id']] ?? null; ?>
        <button type="button" class="btn-outline btn-sm" data-temporary-profile="<?php echo (int) $person['id']; ?>" data-temporary-name="<?php echo e($person['full_name']); ?>" data-temporary-photo="<?php echo e($person['profile_picture'] ?? ''); ?>" data-temporary-student="<?php echo e($person['student_id']); ?>" data-temporary-course="<?php echo e((string) ($person['course'] ?? '')); ?>" data-temporary-year="<?php echo e((string) ($person['year_level'] ?? '')); ?>" data-temporary-sex="<?php echo e((string) ($person['sex'] ?? '')); ?>">Edit info</button>
        <button type="button" class="btn-sm" data-assign-profile="<?php echo (int) $person['id']; ?>" data-assign-name="<?php echo e($person['full_name']); ?>" data-assign-card="<?php echo e(rfid_mask_text($person['rfid_number'])); ?>" data-assign-prefill="<?php echo e($match ? $person['student_id'] : $person['full_name']); ?>">Assign to account</button>
        <form method="post" action="users.php?status=temporary" class="temporary-delete-form" data-native style="display:inline"><input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="delete_temporary"><input type="hidden" name="profile_id" value="<?php echo (int) $person['id']; ?>"><button type="submit" class="btn-outline btn-sm" style="color:var(--danger);border-color:var(--danger)" data-temporary-delete="<?php echo e($person['full_name']); ?>">Delete</button></form>
        <?php if ($match): ?><small class="temporary-match">Registered: <?php echo e(trim($match['first_name'] . ' ' . $match['last_name']) ?: '@' . $match['username']); ?> has the same school ID</small><?php endif; ?>
        <?php endif; ?>
    </td></tr>
    <?php endforeach; ?>
    <?php if (!$people): ?><tr><td colspan="7">No temporary users found. Use Add temporary user, or add details beside an unknown card in Scan History.</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php if ($pages > 1): ?><nav class="pagination" aria-label="Temporary users pages"><?php if ($page > 1): ?><a data-ajax-link href="users.php?<?php echo e(http_build_query(['status' => 'temporary', 'q' => $q, 'page' => $page - 1])); ?>">Previous</a><?php endif; ?><span>Page <?php echo $page; ?> of <?php echo $pages; ?></span><?php if ($page < $pages): ?><a data-ajax-link href="users.php?<?php echo e(http_build_query(['status' => 'temporary', 'q' => $q, 'page' => $page + 1])); ?>">Next</a><?php endif; ?></nav><?php endif; ?>
</section>
