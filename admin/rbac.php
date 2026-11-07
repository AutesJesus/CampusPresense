<?php
require_once __DIR__ . '/../includes/init.php';
require_admin();
require_permission('rbac.manage');

$adminId = (int) current_admin()['id'];
$editableRoles = array_merge(array_diff(array_keys(RBAC_STAFF_ROLES), ['admin'], array_keys(RBAC_FIXED_ROLES)), array_keys(RBAC_USER_ROLES));
$activeAdmins = static fn() => (int) $conn->query("SELECT COUNT(*) AS c FROM admins WHERE role = 'admin' AND is_active = 1")->fetch_assoc()['c'];
$findStaff = static function (int $id) use ($conn): ?array {
    $stmt = $conn->prepare('SELECT id, username, role, is_active FROM admins WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
};
$back = static fn(string $tab = 'permissions') => redirect('rbac.php' . ($tab === 'staff' ? '?tab=staff' : ''));

/** A student or employee who can become staff (not deleted, not linked to a staff account yet). */
$findLinkableUser = static function (int $id) use ($conn): ?array {
    $stmt = $conn->prepare('SELECT u.id, u.username, u.first_name, u.last_name, u.email, u.account_role, u.department_course, u.profile_picture
        FROM users u WHERE u.id = ? AND u.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM admins a WHERE a.linked_user_id = u.id) LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
};

// ---------- search students and employees to make into staff (JSON) ----------
if (isset($_GET['search_users'])) {
    header('Content-Type: application/json');
    $q = trim((string) ($_GET['q'] ?? ''));
    if (mb_strlen($q) < 2) { echo json_encode(['users' => []]); exit; }
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $stmt = $conn->prepare("SELECT u.id, u.username, u.id_number, u.first_name, u.last_name, u.email, u.account_role, u.department_course, u.profile_picture
        FROM users u
        WHERE u.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM admins a WHERE a.linked_user_id = u.id)
          AND (CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR u.username LIKE ? OR u.email LIKE ? OR u.department_course LIKE ? OR u.id_number LIKE ?)
        ORDER BY u.first_name, u.last_name LIMIT 8");
    $stmt->bind_param('sssss', $like, $like, $like, $like, $like);
    $stmt->execute();
    $users = array_map(static fn($row) => [
        'id' => (int) $row['id'], 'username' => $row['username'], 'firstName' => (string) $row['first_name'], 'lastName' => (string) $row['last_name'],
        'email' => (string) $row['email'], 'role' => $row['account_role'] === 'student' ? 'Student' : 'Employee', 'department' => (string) $row['department_course'], 'idNumber' => (string) ($row['id_number'] ?? ''),
        'photo' => $row['profile_picture'] ? '../' . $row['profile_picture'] : null, 'initials' => user_initials($row),
    ], $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
    $stmt->close();
    echo json_encode(['users' => $users], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_permissions') {
        $submitted = is_array($_POST['perm'] ?? null) ? $_POST['perm'] : [];
        $allChanges = [];
        foreach ($editableRoles as $role) {
            $chosen = array_values(array_filter((array) ($submitted[$role] ?? []), 'is_string'));
            $changes = rbac_save_role($conn, $role, $chosen);
            if ($changes) $allChanges[$role] = $changes;
        }
        if ($allChanges) {
            admin_audit_log($conn, 'rbac_permissions_updated', 'role_permissions', null, array_map(static fn($changes) => implode(', ', array_map(static fn($key, $on) => ($on ? '+' : '−') . $key, array_keys($changes), $changes)), $allChanges));
            flash('ok', 'Permissions saved. They apply right away, including to people who are signed in.');
        } else {
            flash('ok', 'Nothing changed.');
        }
        $back();
    }

    if ($action === 'reset_role') {
        $role = (string) ($_POST['role'] ?? '');
        if (in_array($role, $editableRoles, true)) {
            $stmt = $conn->prepare('DELETE FROM role_permissions WHERE role = ?');
            $stmt->bind_param('s', $role);
            $stmt->execute();
            $stmt->close();
            rbac_forget();
            admin_audit_log($conn, 'rbac_permissions_reset', 'role_permissions', null, ['role' => $role]);
            $label = (RBAC_STAFF_ROLES + RBAC_USER_ROLES)[$role]['label'];
            flash('ok', "{$label} is back to its default permissions.");
        }
        $back();
    }

    if ($action === 'create_staff') {
        $username = strtolower(trim((string) ($_POST['username'] ?? '')));
        $first = trim((string) ($_POST['first_name'] ?? ''));
        $last = trim((string) ($_POST['last_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $role = (string) ($_POST['role'] ?? '');
        $password = (string) ($_POST['password'] ?? '');
        $linkedId = (int) ($_POST['user_id'] ?? 0);
        $linkedUser = $linkedId > 0 ? $findLinkableUser($linkedId) : null;
        $error = null;
        if ($linkedId > 0 && !$linkedUser) $error = 'That user no longer exists or already has a staff account.';
        elseif (!preg_match('/^[a-z0-9._-]{3,50}$/', $username)) $error = 'Usernames are 3–50 characters: letters, numbers, dots, dashes or underscores.';
        elseif ($first === '' || $last === '' || strlen($first) > 80 || strlen($last) > 80) $error = 'Enter a first and last name.';
        elseif ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120)) $error = 'Enter a valid email address or leave it empty.';
        elseif (!isset(RBAC_STAFF_ROLES[$role])) $error = 'Choose a role.';
        elseif (strlen($password) < 8 || strlen($password) > 72) $error = 'The temporary password must be 8 to 72 characters.';
        if (!$error) {
            $stmt = $conn->prepare('SELECT COUNT(*) AS c FROM admins WHERE username = ? OR (? <> \'\' AND email = ?)');
            $stmt->bind_param('sss', $username, $email, $email);
            $stmt->execute();
            if ((int) $stmt->get_result()->fetch_assoc()['c'] > 0) $error = 'That username or email is already used by another staff account.';
            $stmt->close();
        }
        if ($error) {
            flash('error', $error);
            $back('staff');
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $emailValue = $email === '' ? null : $email;
        // A temporary password: the new staff member must choose their own when they first sign in.
        $linkValue = $linkedUser ? (int) $linkedUser['id'] : null;
        // Someone made from an existing account keeps their profile photo, as a copy of their own: sharing
        // one file meant a later change on either account could leave the other with a broken photo.
        $photo = profile_image_copy($linkedUser['profile_picture'] ?? null);
        $stmt = $conn->prepare('INSERT INTO admins (username, role, is_active, linked_user_id, password_hash, must_change_password, first_name, last_name, email, profile_picture) VALUES (?, ?, 1, ?, ?, 1, ?, ?, ?, ?)');
        $stmt->bind_param('ssisssss', $username, $role, $linkValue, $hash, $first, $last, $emailValue, $photo);
        $stmt->execute();
        $newId = (int) $conn->insert_id;
        $stmt->close();
        admin_audit_log($conn, 'staff_account_created', 'admin', $newId, ['username' => $username, 'role' => $role] + ($linkedUser ? ['from_user' => '@' . $linkedUser['username']] : []));
        staff_user_enforce_employee($conn);
        flash('ok', "Created @{$username} as " . RBAC_STAFF_ROLES[$role]['label'] . ($linkedUser ? ' for ' . trim($linkedUser['first_name'] . ' ' . $linkedUser['last_name']) : '') . '. Share the temporary password with them privately; they must change it when they first sign in.');
        $back('staff');
    }

    $staff = $findStaff((int) ($_POST['id'] ?? 0));
    if (!$staff) {
        flash('error', 'That staff account no longer exists.');
        $back('staff');
    }
    $isSelf = (int) $staff['id'] === $adminId;
    $lastAdmin = $staff['role'] === 'admin' && (int) $staff['is_active'] === 1 && $activeAdmins() <= 1;

    if ($action === 'set_role') {
        $role = (string) ($_POST['role'] ?? '');
        if (!isset(RBAC_STAFF_ROLES[$role])) { flash('error', 'Choose a role.'); $back('staff'); }
        if ($isSelf) { flash('error', "You can't change your own role. Ask another administrator."); $back('staff'); }
        if ($lastAdmin && $role !== 'admin') { flash('error', 'This is the only active administrator, so it has to stay an Admin.'); $back('staff'); }
        $stmt = $conn->prepare('UPDATE admins SET role = ? WHERE id = ?');
        $stmt->bind_param('si', $role, $staff['id']);
        $stmt->execute();
        $stmt->close();
        admin_audit_log($conn, 'staff_role_changed', 'admin', (int) $staff['id'], ['username' => $staff['username'], 'from' => $staff['role'], 'to' => $role]);
        staff_user_enforce_employee($conn);
        flash('ok', "@{$staff['username']} is now " . RBAC_STAFF_ROLES[$role]['label'] . '.');
    } elseif ($action === 'toggle_active') {
        $turnOn = !(int) $staff['is_active'];
        if ($isSelf) { flash('error', "You can't turn off your own account."); $back('staff'); }
        if (!$turnOn && $lastAdmin) { flash('error', 'This is the only active administrator, so it has to stay on.'); $back('staff'); }
        $value = $turnOn ? 1 : 0;
        $stmt = $conn->prepare('UPDATE admins SET is_active = ? WHERE id = ?');
        $stmt->bind_param('ii', $value, $staff['id']);
        $stmt->execute();
        $stmt->close();
        if (!$turnOn) staff_remember_forget_all($conn, (int) $staff['id']);
        admin_audit_log($conn, $turnOn ? 'staff_account_enabled' : 'staff_account_disabled', 'admin', (int) $staff['id'], ['username' => $staff['username']]);
        flash('ok', "@{$staff['username']} is " . ($turnOn ? 'turned on and can sign in again.' : 'turned off and is signed out on their next click.'));
    } elseif ($action === 'reset_password') {
        $password = (string) ($_POST['password'] ?? '');
        if (strlen($password) < 8 || strlen($password) > 72) { flash('error', 'The temporary password must be 8 to 72 characters.'); $back('staff'); }
        if ($isSelf) { flash('error', 'Change your own password in Profile.'); $back('staff'); }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare('UPDATE admins SET password_hash = ?, must_change_password = 1 WHERE id = ?');
        $stmt->bind_param('si', $hash, $staff['id']);
        $stmt->execute();
        $stmt->close();
        staff_remember_forget_all($conn, (int) $staff['id']);
        admin_audit_log($conn, 'staff_password_reset', 'admin', (int) $staff['id'], ['username' => $staff['username']]);
        flash('ok', "Temporary password set for @{$staff['username']}. They must choose a new one when they next sign in.");
    }
    $back('staff');
}

$error = flash('error');
$ok = flash('ok');
$tab = ($_GET['tab'] ?? '') === 'staff' ? 'staff' : 'permissions';
$staffRows = $conn->query('SELECT a.id, a.username, a.role, a.is_active, a.first_name, a.last_name, a.email, a.profile_picture, a.must_change_password, a.created_at, u.username AS linked_username, u.account_role AS linked_role, u.department_course AS linked_department
    FROM admins a LEFT JOIN users u ON u.id = a.linked_user_id ORDER BY a.role = \'admin\' DESC, a.is_active DESC, a.first_name, a.username')->fetch_all(MYSQLI_ASSOC);
$staffCounts = array_fill_keys(array_keys(RBAC_STAFF_ROLES), 0);
foreach ($staffRows as $row) if ($row['is_active'] && isset($staffCounts[$row['role']])) $staffCounts[$row['role']]++;
$userCounts = ['student' => 0, 'employee' => 0];
foreach ($conn->query("SELECT account_role = 'student' AS is_student, COUNT(*) AS c FROM users WHERE deleted_at IS NULL GROUP BY is_student")->fetch_all(MYSQLI_ASSOC) as $row) {
    $userCounts[$row['is_student'] ? 'student' : 'employee'] += (int) $row['c'];
}
$granted = [];
foreach (array_keys(RBAC_STAFF_ROLES + RBAC_USER_ROLES) as $role) $granted[$role] = rbac_role_permissions($conn, $role);
$staffPermissionCount = count(rbac_permission_list('staff'));
$userPermissionCount = count(rbac_permission_list('user'));

$activeNav = 'rbac';
$pageTitle = 'Roles & Access | Campus Presence';
$pageHeading = 'Roles & Access';
require __DIR__ . '/../includes/admin_layout_start.php';
$csrf = '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
$roleIcons = [
    'admin' => '<circle cx="8" cy="15" r="4"/><path d="m10.8 12.2 8.7-8.7M16 7l2.5 2.5M14 9l2 2"/>',
    'security' => '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/>',
    'drrm' => '<path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/>',
    'scanner' => '<path d="M4 7V4h3M17 4h3v3M20 17v3h-3M7 20H4v-3M7 12h10M9 9v6m6-6v6"/>',
    'adviser' => '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
    'student' => '<path d="M3 9.5 12 4l9 5.5-9 5.5-9-5.5Z"/><path d="M7 12v4.5c1.4 1.3 3.1 2 5 2s3.6-.7 5-2V12M21 9.5V15"/>',
    'employee' => '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M3 13h18"/>',
];
$svg = static fn(string $paths): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $paths . '</svg>';
$check = $svg('<path d="m5 12.5 4.5 4.5L19 7.5"/>');
$lock = $svg('<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>');
$roleMeta = RBAC_STAFF_ROLES + RBAC_USER_ROLES;
?>
<div class="dashboard-head">
    <div><h2>Roles &amp; access</h2><p class="page-subtitle">Choose what each role can see and do. Admins always have full access.</p></div>
    <div class="dashboard-head-actions"><button type="button" data-staff-new><?php echo $svg('<path d="M12 5v14M5 12h14"/>'); ?>Add staff account</button></div>
</div>
<?php if ($error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($ok): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>

<section class="rbac-roles" aria-label="Roles">
    <?php foreach ($roleMeta as $role => $meta): $isUser = isset(RBAC_USER_ROLES[$role]); ?>
    <article class="rbac-role" style="--role:<?php echo $meta['color']; ?>">
        <span class="rbac-role-icon"><?php echo $svg($roleIcons[$role] ?? '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>'); ?></span>
        <div>
            <h3><?php echo e($meta['label']); ?><small><?php echo $isUser ? 'User portal' : 'Staff portal'; ?></small></h3>
            <p><?php echo e($meta['hint']); ?></p>
            <p class="rbac-role-stats"><span><strong><?php echo number_format($isUser ? $userCounts[$role] : $staffCounts[$role]); ?></strong> <?php echo $isUser ? 'accounts' : 'active staff'; ?></span><span><strong><?php echo count($granted[$role]); ?></strong>/<?php echo $isUser ? $userPermissionCount : $staffPermissionCount; ?> permissions</span></p>
        </div>
    </article>
    <?php endforeach; ?>
</section>

<section class="card rbac-card">
    <div class="rbac-tabs" role="tablist" aria-label="Roles and access">
        <button type="button" role="tab" id="rbac-tab-permissions" aria-controls="rbac-panel-permissions" aria-selected="<?php echo $tab === 'permissions' ? 'true' : 'false'; ?>" data-rbac-tab="permissions">Permissions</button>
        <button type="button" role="tab" id="rbac-tab-staff" aria-controls="rbac-panel-staff" aria-selected="<?php echo $tab === 'staff' ? 'true' : 'false'; ?>" data-rbac-tab="staff">Staff accounts <span class="tab-count"><?php echo count($staffRows); ?></span></button>
    </div>

    <div role="tabpanel" id="rbac-panel-permissions" aria-labelledby="rbac-tab-permissions" <?php echo $tab === 'permissions' ? '' : 'hidden'; ?>>
        <form method="post" action="rbac.php" class="rbac-form" data-rbac-form>
            <?php echo $csrf; ?>
            <input type="hidden" name="action" value="save_permissions">
            <?php foreach (['staff' => [RBAC_STAFF_PERMISSIONS, array_keys(RBAC_STAFF_ROLES)], 'user' => [RBAC_USER_PERMISSIONS, array_keys(RBAC_USER_ROLES)]] as $portal => [$groups, $roles]): ?>
            <div class="rbac-matrix-wrap">
                <table class="rbac-matrix">
                    <thead><tr>
                        <th scope="col"><?php echo $portal === 'staff' ? 'Staff portal' : 'User portal'; ?></th>
                        <?php foreach ($roles as $role): ?>
                        <th scope="col" style="--role:<?php echo $roleMeta[$role]['color']; ?>"><span class="rbac-col-head"><span class="rbac-dot"></span><?php echo e($roleMeta[$role]['label']); ?></span>
                            <?php if (isset(RBAC_FIXED_ROLES[$role])): ?><small>Fixed</small><?php elseif ($role !== 'admin'): ?><button type="submit" form="rbac-reset-<?php echo $role; ?>" class="rbac-reset" title="Go back to the default permissions for <?php echo e($roleMeta[$role]['label']); ?>">Reset</button><?php else: ?><small>Always on</small><?php endif; ?></th>
                        <?php endforeach; ?>
                    </tr></thead>
                    <?php foreach ($groups as $groupName => $permissions): ?>
                    <tbody>
                        <?php if ($portal === 'staff'): ?><tr class="rbac-group"><th colspan="<?php echo count($roles) + 1; ?>" scope="rowgroup"><?php echo e($groupName); ?></th></tr><?php endif; ?>
                        <?php foreach ($permissions as $key => $info): $locked = !empty($info['locked']); ?>
                        <tr>
                            <th scope="row"><strong><?php echo e($info['label']); ?></strong><small><?php echo e($info['hint']); ?></small></th>
                            <?php foreach ($roles as $role): ?>
                            <td>
                                <?php if ($role === 'admin'): ?><span class="rbac-fixed is-on" title="Admins always have this"><?php echo $check; ?></span>
                                <?php elseif (isset(RBAC_FIXED_ROLES[$role])): ?><?php if (in_array($key, RBAC_FIXED_ROLES[$role], true)): ?><span class="rbac-fixed is-on" title="Scanner accounts always have this, and nothing else"><?php echo $check; ?></span><?php else: ?><span class="rbac-fixed" title="Scanner accounts only use the scanner">–</span><?php endif; ?>
                                <?php elseif ($locked): ?><span class="rbac-fixed" title="Admins only"><?php echo $lock; ?></span>
                                <?php else: ?><label class="rbac-switch" style="--role:<?php echo $roleMeta[$role]['color']; ?>"><input type="checkbox" name="perm[<?php echo $role; ?>][]" value="<?php echo e($key); ?>" <?php echo in_array($key, $granted[$role], true) ? 'checked' : ''; ?> aria-label="<?php echo e($roleMeta[$role]['label'] . ': ' . $info['label']); ?>"><span></span></label><?php endif; ?>
                            </td>
                            <?php endforeach; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <?php endforeach; ?>
                </table>
            </div>
            <?php endforeach; ?>
            <p class="rbac-footnote"><?php echo $lock; ?>Backups and this page stay with Admins: restoring a backup or changing roles could otherwise be used to give yourself more access. Students and employees are set in User Management.</p>
            <div class="rbac-savebar" data-rbac-bar>
                <span data-rbac-status>Changes apply right away, including to people who are signed in.</span>
                <button type="button" class="btn-outline" data-rbac-discard hidden>Discard</button>
                <button type="submit" data-rbac-save disabled>Save permissions</button>
            </div>
        </form>
        <?php foreach ($editableRoles as $role): ?><form id="rbac-reset-<?php echo $role; ?>" method="post" action="rbac.php" hidden><?php echo $csrf; ?><input type="hidden" name="action" value="reset_role"><input type="hidden" name="role" value="<?php echo $role; ?>"></form><?php endforeach; ?>
    </div>

    <div role="tabpanel" id="rbac-panel-staff" aria-labelledby="rbac-tab-staff" <?php echo $tab === 'staff' ? '' : 'hidden'; ?>>
        <ul class="rbac-staff">
            <?php foreach ($staffRows as $row):
                $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')) ?: $row['username'];
                $isSelf = (int) $row['id'] === $adminId;
                $role = isset(RBAC_STAFF_ROLES[$row['role']]) ? $row['role'] : 'admin';
            ?>
            <li class="rbac-staff-row<?php echo $row['is_active'] ? '' : ' is-off'; ?>" style="--role:<?php echo RBAC_STAFF_ROLES[$role]['color']; ?>">
                <span class="rbac-avatar"><?php if (!empty($row['profile_picture'])): ?><img src="../<?php echo e($row['profile_picture']); ?>" alt=""><?php else: ?><?php echo e(user_initials($row)); ?><?php endif; ?></span>
                <div class="rbac-staff-main">
                    <strong><?php echo e($name); ?><?php if ($isSelf): ?> <span class="rbac-badge">You</span><?php endif; ?><?php if (!$row['is_active']): ?> <span class="rbac-badge is-off">Turned off</span><?php elseif ($row['must_change_password']): ?> <span class="rbac-badge is-warn">Temporary password</span><?php endif; ?></strong>
                    <small>@<?php echo e($row['username']); ?><?php echo $row['email'] ? ' · ' . e($row['email']) : ''; ?> · since <?php echo e(date('M j, Y', strtotime($row['created_at']))); ?></small>
                    <?php if ($row['linked_username']): ?><small class="rbac-linked"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/></svg>Also a <?php echo $row['linked_role'] === 'student' ? 'student' : 'employee'; ?> · @<?php echo e($row['linked_username']); ?><?php echo $row['linked_department'] ? ' · ' . e($row['linked_department']) : ''; ?></small><?php endif; ?>
                </div>
                <form method="post" action="rbac.php" class="rbac-role-form">
                    <?php echo $csrf; ?><input type="hidden" name="action" value="set_role"><input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
                    <label class="visually-hidden" for="role-<?php echo (int) $row['id']; ?>">Role for <?php echo e($name); ?></label>
                    <select id="role-<?php echo (int) $row['id']; ?>" name="role" data-autosubmit <?php echo $isSelf ? 'disabled title="You can\'t change your own role"' : ''; ?>>
                        <?php foreach (RBAC_STAFF_ROLES as $key => $meta): ?><option value="<?php echo $key; ?>" <?php echo $role === $key ? 'selected' : ''; ?>><?php echo e($meta['label']); ?></option><?php endforeach; ?>
                    </select>
                </form>
                <div class="rbac-staff-tools">
                    <?php if (!$isSelf): ?>
                    <button type="button" class="btn-outline btn-sm" data-staff-password="<?php echo (int) $row['id']; ?>" data-staff-name="<?php echo e($name); ?>">Reset password</button>
                    <form method="post" action="rbac.php"><?php echo $csrf; ?><input type="hidden" name="action" value="toggle_active"><input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>"><button type="submit" class="btn-outline btn-sm<?php echo $row['is_active'] ? ' is-danger-text' : ''; ?>"><?php echo $row['is_active'] ? 'Turn off' : 'Turn on'; ?></button></form>
                    <?php else: ?><a class="btn-outline btn-sm btn" href="settings.php">Your settings</a><?php endif; ?>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>
        <p class="rbac-footnote">Turning an account off signs that person out on their next click and stops them signing in. Their past actions stay in the audit log.</p>
    </div>
</section>

<dialog class="report-sheet rbac-dialog" id="staff-dialog" aria-labelledby="staff-dialog-title">
    <form method="post" action="rbac.php" class="rbac-dialog-form">
        <?php echo $csrf; ?><input type="hidden" name="action" value="create_staff">
        <header class="report-sheet-head">
            <span class="rbac-role-icon" style="--role:#6b4fd8"><?php echo $svg('<circle cx="10" cy="8" r="4"/><path d="M3 21a7 7 0 0 1 14 0M19 8v6M16 11h6"/>'); ?></span>
            <div class="report-sheet-title"><h2 id="staff-dialog-title">Add a staff account</h2><p>They sign in at the staff portal with a temporary password.</p></div>
            <button type="button" class="user-manage-close" data-dialog-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </header>
        <div class="report-sheet-body">
            <fieldset class="rbac-role-pick">
                <legend>Role</legend>
                <?php foreach (RBAC_STAFF_ROLES as $key => $meta): ?>
                <label style="--role:<?php echo $meta['color']; ?>"><input type="radio" name="role" value="<?php echo $key; ?>" <?php echo $key === 'security' ? 'checked' : ''; ?>><span><span class="rbac-role-icon"><?php echo $svg($roleIcons[$key]); ?></span><strong><?php echo e($meta['label']); ?></strong><small><?php echo e($meta['hint']); ?></small></span></label>
                <?php endforeach; ?>
            </fieldset>
            <fieldset class="rbac-source">
                <legend>Who is this for?</legend>
                <div class="ca-segment" role="radiogroup" aria-label="Who is this for?">
                    <label><input type="radio" name="source" value="existing" checked data-source><span>An existing student or employee</span></label>
                    <label><input type="radio" name="source" value="new" data-source><span>Someone new</span></label>
                </div>
            </fieldset>
            <div class="rbac-user-search" data-source-panel="existing">
                <label for="staff-search">Find the person</label>
                <div class="history-search rbac-search-box">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg>
                    <input id="staff-search" type="search" placeholder="Name, student number, username, email or course" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="staff-results" data-user-search>
                </div>
                <ul id="staff-results" class="rbac-results" role="listbox" aria-label="Matching people" hidden></ul>
                <p class="rbac-search-hint muted" data-search-hint>Type at least 2 letters. People who already have a staff account aren't listed.</p>
                <div class="rbac-picked" data-picked hidden>
                    <span class="rbac-avatar" data-picked-avatar></span>
                    <div><strong data-picked-name></strong><small data-picked-meta></small></div>
                    <button type="button" class="btn-outline btn-sm" data-picked-change>Change</button>
                </div>
                <input type="hidden" name="user_id" value="">
            </div>
            <div class="settings-fields" data-staff-fields>
                <div><label for="staff-first">First name</label><input id="staff-first" name="first_name" maxlength="80" required autocomplete="off"></div>
                <div><label for="staff-last">Last name</label><input id="staff-last" name="last_name" maxlength="80" required autocomplete="off"></div>
                <div><label for="staff-username">Username</label><input id="staff-username" name="username" maxlength="50" pattern="[A-Za-z0-9._\-]{3,50}" required autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="e.g. guard.reyes"></div>
                <div><label for="staff-email">Email <span class="settings-optional">optional</span></label><input id="staff-email" name="email" type="email" maxlength="120" autocomplete="off"></div>
                <div class="settings-field-wide"><label for="staff-password">Temporary password</label>
                    <div class="rbac-password"><input id="staff-password" name="password" type="text" minlength="8" maxlength="72" required autocomplete="off" spellcheck="false"><button type="button" class="btn-outline btn-sm" data-generate>Generate</button></div>
                    <small class="muted">Share it privately. They must choose their own password when they first sign in.</small></div>
            </div>
        </div>
        <footer class="report-sheet-foot"><span class="muted">Recorded in the admin audit log.</span><div class="report-sheet-actions"><button type="button" class="btn-outline" data-dialog-close>Cancel</button><button type="submit">Create account</button></div></footer>
    </form>
</dialog>

<dialog class="report-sheet rbac-dialog" id="password-dialog" aria-labelledby="password-dialog-title">
    <form method="post" action="rbac.php" class="rbac-dialog-form">
        <?php echo $csrf; ?><input type="hidden" name="action" value="reset_password"><input type="hidden" name="id" value="">
        <header class="report-sheet-head">
            <span class="rbac-role-icon" style="--role:#c98500"><?php echo $lock; ?></span>
            <div class="report-sheet-title"><h2 id="password-dialog-title">Reset password</h2><p data-password-for></p></div>
            <button type="button" class="user-manage-close" data-dialog-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </header>
        <div class="report-sheet-body">
            <div class="settings-fields"><div class="settings-field-wide"><label for="reset-password">Temporary password</label>
                <div class="rbac-password"><input id="reset-password" name="password" type="text" minlength="8" maxlength="72" required autocomplete="off" spellcheck="false"><button type="button" class="btn-outline btn-sm" data-generate>Generate</button></div>
                <small class="muted">They must choose a new password when they next sign in.</small></div></div>
        </div>
        <footer class="report-sheet-foot"><span></span><div class="report-sheet-actions"><button type="button" class="btn-outline" data-dialog-close>Cancel</button><button type="submit">Set temporary password</button></div></footer>
    </form>
</dialog>

<script>
(() => {
    const form = document.querySelector('[data-rbac-form]');
    if (!form) return;
    // ---------- tabs ----------
    const tabs = [...document.querySelectorAll('[data-rbac-tab]')];
    tabs.forEach((tab) => tab.addEventListener('click', () => {
        tabs.forEach((other) => {
            const on = other === tab;
            other.setAttribute('aria-selected', String(on));
            document.getElementById(other.getAttribute('aria-controls')).hidden = !on;
        });
        history.replaceState(history.state, '', tab.dataset.rbacTab === 'staff' ? 'rbac.php?tab=staff' : 'rbac.php');
    }));

    // ---------- unsaved permission changes ----------
    const bar = form.querySelector('[data-rbac-bar]'), status = form.querySelector('[data-rbac-status]');
    const save = form.querySelector('[data-rbac-save]'), discard = form.querySelector('[data-rbac-discard]');
    const initial = new Map([...form.querySelectorAll('input[type=checkbox]')].map((box) => [box, box.checked]));
    let saving = false;
    const changed = () => [...initial].filter(([box, was]) => box.checked !== was).length;
    form.addEventListener('change', () => {
        const count = changed();
        bar.classList.toggle('is-dirty', count > 0);
        save.disabled = count === 0;
        discard.hidden = count === 0;
        status.textContent = count ? `${count} unsaved change${count === 1 ? '' : 's'}` : 'Changes apply right away, including to people who are signed in.';
    });
    discard.addEventListener('click', () => { initial.forEach((was, box) => { box.checked = was; }); form.dispatchEvent(new Event('change')); });
    form.addEventListener('submit', () => { saving = true; });
    if (window.campusRbacUnload) window.removeEventListener('beforeunload', window.campusRbacUnload);
    window.campusRbacUnload = (event) => { if (!saving && document.body.contains(form) && changed()) { event.preventDefault(); event.returnValue = ''; } };
    window.addEventListener('beforeunload', window.campusRbacUnload);

    // ---------- staff ----------
    document.querySelectorAll('[data-autosubmit]').forEach((select) => select.addEventListener('change', () => select.form.requestSubmit()));
    const wire = (dialog) => {
        dialog.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => dialog.close()));
        dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
        dialog.querySelector('form').addEventListener('submit', (event) => { if (event.target.checkValidity()) dialog.close(); });
        dialog.querySelectorAll('[data-generate]').forEach((button) => button.addEventListener('click', () => {
            // Readable random password: four groups from an alphabet without look-alike characters.
            const alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
            const bytes = crypto.getRandomValues(new Uint8Array(16));
            const chars = [...bytes].map((b) => alphabet[b % alphabet.length]).join('');
            button.previousElementSibling.value = chars.match(/.{4}/g).join('-');
        }));
    };
    const staffDialog = document.getElementById('staff-dialog'), passwordDialog = document.getElementById('password-dialog');
    wire(staffDialog);
    wire(passwordDialog);
    // ---------- add staff: from an existing student/employee, or someone new ----------
    const staffForm = staffDialog.querySelector('form');
    const search = staffForm.querySelector('[data-user-search]');
    const results = staffForm.querySelector('#staff-results');
    const hint = staffForm.querySelector('[data-search-hint]');
    const picked = staffForm.querySelector('[data-picked]');
    const fields = staffForm.querySelector('[data-staff-fields]');
    const searchPanel = staffForm.querySelector('[data-source-panel="existing"]');
    const userId = staffForm.querySelector('input[name="user_id"]');
    const field = (name) => staffForm.querySelector(`[name="${name}"]`);
    const escapeHtml = (text) => String(text).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const avatar = (user) => user.photo ? `<img src="${escapeHtml(user.photo)}" alt="">` : escapeHtml(user.initials);
    let found = [], active = -1, timer = null, request = 0;

    const mode = () => staffForm.querySelector('[data-source]:checked').value;
    function syncMode() {
        const existing = mode() === 'existing';
        searchPanel.hidden = !existing;
        // From an existing account, the details appear once a person is picked.
        fields.hidden = existing && !userId.value;
    }
    function showResults(list, message) {
        found = list;
        active = list.length ? 0 : -1;
        results.innerHTML = list.map((user, index) => `<li role="option" id="staff-option-${index}" class="rbac-result" data-index="${index}" aria-selected="${index === active}">
            <span class="rbac-avatar">${avatar(user)}</span>
            <span><strong>${escapeHtml(`${user.firstName} ${user.lastName}`.trim() || user.username)}</strong><small>${user.idNumber ? `${escapeHtml(user.idNumber)} · ` : ''}@${escapeHtml(user.username)} · ${escapeHtml(user.role)}${user.department ? ` · ${escapeHtml(user.department)}` : ''}</small></span>
            <span class="rbac-result-role is-${user.role.toLowerCase()}">${escapeHtml(user.role)}</span></li>`).join('');
        results.hidden = !list.length;
        search.setAttribute('aria-expanded', String(list.length > 0));
        search.setAttribute('aria-activedescendant', list.length ? 'staff-option-0' : '');
        hint.textContent = message;
    }
    function highlight(index) {
        active = (index + found.length) % found.length;
        results.querySelectorAll('[role="option"]').forEach((option, i) => option.setAttribute('aria-selected', String(i === active)));
        search.setAttribute('aria-activedescendant', `staff-option-${active}`);
        results.querySelector(`#staff-option-${active}`)?.scrollIntoView({ block: 'nearest' });
    }
    function pick(user) {
        userId.value = user.id;
        field('first_name').value = user.firstName;
        field('last_name').value = user.lastName;
        field('email').value = user.email;
        field('username').value = user.username.toLowerCase().replace(/[^a-z0-9._-]/g, '').slice(0, 50);
        picked.querySelector('[data-picked-avatar]').innerHTML = avatar(user);
        picked.querySelector('[data-picked-name]').textContent = `${user.firstName} ${user.lastName}`.trim() || user.username;
        picked.querySelector('[data-picked-meta]').textContent = `@${user.username} · ${user.role}${user.department ? ` · ${user.department}` : ''}`;
        picked.hidden = false;
        search.closest('.rbac-search-box').hidden = true;
        showResults([], 'Check the details below. You can still edit them.');
        syncMode();
        field('password').focus();
    }
    function unpick() {
        userId.value = '';
        picked.hidden = true;
        search.closest('.rbac-search-box').hidden = false;
        ['first_name', 'last_name', 'email', 'username'].forEach((name) => { field(name).value = ''; });
        showResults([], 'Type at least 2 letters. People who already have a staff account aren\'t listed.');
        syncMode();
        search.value = '';
        search.focus();
    }
    search.addEventListener('input', () => {
        clearTimeout(timer);
        const q = search.value.trim();
        if (q.length < 2) { showResults([], 'Type at least 2 letters. People who already have a staff account aren\'t listed.'); return; }
        timer = setTimeout(async () => {
            const mine = ++request;
            hint.textContent = 'Searching…';
            try {
                const response = await fetch(`rbac.php?search_users=1&q=${encodeURIComponent(q)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                const data = await response.json();
                if (mine !== request) return;
                showResults(data.users || [], data.users && data.users.length ? 'Use ↑ ↓ and Enter, or click a person.' : `No student or employee matches “${q}”.`);
            } catch (_) {
                if (mine === request) showResults([], 'Search failed. Check your connection and try again.');
            }
        }, 200);
    });
    search.addEventListener('keydown', (event) => {
        if (!found.length) return;
        if (event.key === 'ArrowDown') { event.preventDefault(); highlight(active + 1); }
        else if (event.key === 'ArrowUp') { event.preventDefault(); highlight(active - 1); }
        else if (event.key === 'Enter') { event.preventDefault(); pick(found[active]); }
        else if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); showResults([], ''); }
    });
    results.addEventListener('mousedown', (event) => {
        const option = event.target.closest('[data-index]');
        if (!option) return;
        event.preventDefault();
        pick(found[Number(option.dataset.index)]);
    });
    picked.querySelector('[data-picked-change]').addEventListener('click', unpick);
    staffForm.querySelectorAll('[data-source]').forEach((radio) => radio.addEventListener('change', () => {
        if (mode() === 'new') { userId.value = ''; picked.hidden = true; search.closest('.rbac-search-box').hidden = false; }
        syncMode();
        (mode() === 'new' ? field('first_name') : search).focus();
    }));
    // Picking a person is required in "existing" mode.
    staffForm.addEventListener('submit', (event) => {
        if (mode() === 'existing' && !userId.value) {
            event.preventDefault();
            event.stopImmediatePropagation();
            hint.textContent = 'Search for the person and pick them from the list first.';
            hint.classList.add('is-error');
            search.focus();
        }
    }, true);

    document.querySelectorAll('[data-staff-new]').forEach((button) => button.addEventListener('click', () => {
        staffForm.reset();
        userId.value = '';
        picked.hidden = true;
        search.closest('.rbac-search-box').hidden = false;
        hint.classList.remove('is-error');
        showResults([], 'Type at least 2 letters. People who already have a staff account aren\'t listed.');
        syncMode();
        staffDialog.showModal();
        search.focus();
    }));
    document.querySelectorAll('[data-staff-password]').forEach((button) => button.addEventListener('click', () => {
        const dialogForm = passwordDialog.querySelector('form');
        dialogForm.reset();
        dialogForm.elements.id.value = button.dataset.staffPassword;
        passwordDialog.querySelector('[data-password-for]').textContent = `For ${button.dataset.staffName}`;
        passwordDialog.showModal();
        dialogForm.elements.password.focus();
    }));
})();
</script>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
