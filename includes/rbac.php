<?php
/**
 * Role-based access control.
 *
 * Seven roles. Staff sign in to the admin portal: Admin (always everything), Security and DRRM (what the
 * Roles & access page allows), Scanner (the RFID scanner and nothing else, for gate stations and devices) and Adviser
 * (sees the console but changes nothing, with people's details masked: includes/adviser.php).
 * Students and employees use the user portal, with a few features that can be switched off per role.
 * Permissions not saved yet fall back to the defaults below.
 */

const RBAC_STAFF_ROLES = [
    'admin' => ['label' => 'Admin', 'hint' => 'Full access to everything, including roles and backups', 'color' => '#b85f66'],
    'security' => ['label' => 'Security', 'hint' => 'Gate and security staff', 'color' => '#2f5fd0'],
    'drrm' => ['label' => 'DRRM', 'hint' => 'Disaster risk reduction and management office', 'color' => '#c98500'],
    'scanner' => ['label' => 'Scanner', 'hint' => 'Scanning stations only: records card taps, sees no history or people lists', 'color' => '#6d5bd0'],
    'adviser' => ['label' => 'Adviser (view only)', 'hint' => 'Can look at every page but change, send or download nothing; names and ID numbers are hidden', 'color' => '#4c7a6b'],
];
/**
 * Roles whose permissions are fixed (not on the Roles & access switches). Scanner stations, and later IoT gate
 * devices, only record taps; they never see scan history, people or any other page.
 */
const RBAC_FIXED_ROLES = [
    'scanner' => ['scanner.use'],
    // View only: the pages to look at. Every change and download is refused for this role (includes/adviser.php),
    // so the "manage" permissions here only open those pages for viewing.
    'adviser' => ['dashboard.view', 'analytics.view', 'scans.view', 'occupancy.view', 'map.manage', 'emergency.control', 'alerts.send', 'hotlines.manage', 'security.view', 'audit.view', 'users.view'],
];
/** The only admin pages (and endpoints) a fixed Scanner account may open; settings.php is for its password. */
const RBAC_SCANNER_PAGES = ['scanner.php', 'offline_scanner.php', 'scan_sync.php', 'settings.php'];
const RBAC_USER_ROLES = [
    'student' => ['label' => 'Student', 'hint' => 'User portal', 'color' => '#1f8a4c'],
    'employee' => ['label' => 'Employee', 'hint' => 'User portal', 'color' => '#0f8f8a'],
];

/** Staff permissions by area. "locked" ones are for Admin only and can't be given to other roles. */
const RBAC_STAFF_PERMISSIONS = [
    'Overview' => [
        'dashboard.view' => ['label' => 'View the dashboard', 'hint' => 'Live activity and traffic'],
        'analytics.view' => ['label' => 'View analytics', 'hint' => 'Pilot trends and reports (totals only), CSV export'],
        'scanner.use' => ['label' => 'Use the RFID scanner', 'hint' => 'Record entries and exits at a gate'],
        'scans.view' => ['label' => 'View scan history', 'hint' => 'Every card read at the gates'],
        'scans.edit' => ['label' => 'Edit and delete scan records', 'hint' => 'Fix or remove gate records'],
        'scans.export' => ['label' => 'Export scan history', 'hint' => 'Download records as a CSV file'],
    ],
    'Safety & emergency' => [
        'emergency.control' => ['label' => 'Run emergencies', 'hint' => 'Start and end emergency mode, mark danger areas'],
        'occupancy.view' => ['label' => 'Monitor building occupancy', 'hint' => 'Who is on campus and in which building, roll call'],
        'map.manage' => ['label' => 'Edit the campus map', 'hint' => 'Fence, walkways, safety places and emergency setups'],
        'alerts.send' => ['label' => 'Send campus alerts', 'hint' => 'Announcements and emergency alerts'],
        'hotlines.manage' => ['label' => 'Manage emergency hotlines', 'hint' => 'Add, edit and pin hotline numbers'],
    ],
    'Security' => [
        'security.view' => ['label' => 'View security logs and reports', 'hint' => 'Flagged scans and user reports'],
        'security.manage' => ['label' => 'Handle reports', 'hint' => 'Change status, add notes, delete reports'],
        'audit.view' => ['label' => 'View the admin audit log', 'hint' => 'Every change made by staff'],
    ],
    'People' => [
        'users.view' => ['label' => 'View user accounts', 'hint' => 'Students and employees'],
        'users.manage' => ['label' => 'Manage users', 'hint' => 'Edit accounts, block access, approve role requests'],
    ],
    'System' => [
        'backup.manage' => ['label' => 'Back up, restore and reset data', 'hint' => 'Restoring or resetting can replace or remove everything, including roles', 'locked' => true],
        'rbac.manage' => ['label' => 'Manage roles and staff accounts', 'hint' => 'This page', 'locked' => true],
    ],
];
const RBAC_USER_PERMISSIONS = [
    'User portal' => [
        'user.history' => ['label' => 'Attendance history', 'hint' => 'Calendar and scan log'],
        'user.campus_map' => ['label' => 'Campus map', 'hint' => 'Safety places and route to safety'],
        'user.map_test_point' => ['label' => 'Map test point', 'hint' => 'A practice pin on the campus map to try the route to safety from any spot'],
        'user.hotlines' => ['label' => 'Emergency hotlines', 'hint' => 'Call, text or copy numbers'],
    ],
];
const RBAC_DEFAULTS = [
    'security' => ['dashboard.view', 'scanner.use', 'scans.view', 'scans.export', 'security.view', 'security.manage', 'alerts.send', 'users.view'],
    'drrm' => ['dashboard.view', 'scans.view', 'emergency.control', 'occupancy.view', 'map.manage', 'alerts.send', 'hotlines.manage'],
    'student' => ['user.history', 'user.campus_map', 'user.map_test_point', 'user.hotlines'],
    'employee' => ['user.history', 'user.campus_map', 'user.map_test_point', 'user.hotlines'],
];
/** Admin pages in menu order, with the permission each needs (used to find a page someone can open). */
const RBAC_ADMIN_PAGES = [
    'dashboard.php' => ['dashboard.view'], 'analytics.php' => ['analytics.view'], 'scanner.php' => ['scanner.use'], 'offline_scanner.php' => ['scanner.use'], 'scan_history.php' => ['scans.view'],
    'map_manager.php' => ['map.manage', 'emergency.control'], 'occupancy.php' => ['occupancy.view'], 'announcements.php' => ['alerts.send'], 'hotlines.php' => ['hotlines.manage'],
    'security.php' => ['security.view'], 'audit.php' => ['audit.view'], 'users.php' => ['users.view'], 'role_requests.php' => ['users.manage'],
    'backup.php' => ['backup.manage'], 'rbac.php' => ['rbac.manage'],
];

/** Every permission key → its definition, for one portal. */
function rbac_permission_list(string $portal = 'staff'): array
{
    $list = [];
    foreach ($portal === 'staff' ? RBAC_STAFF_PERMISSIONS : RBAC_USER_PERMISSIONS as $group) $list += $group;
    return $list;
}

/** The permissions a role has (Admin: all staff permissions). */
function rbac_role_permissions(mysqli $conn, string $role): array
{
    if ($role === 'admin') return array_keys(rbac_permission_list('staff'));
    if (isset(RBAC_FIXED_ROLES[$role])) return RBAC_FIXED_ROLES[$role];
    if (isset($GLOBALS['rbac_cache'][$role])) return $GLOBALS['rbac_cache'][$role];
    $portal = isset(RBAC_USER_ROLES[$role]) ? 'user' : 'staff';
    $known = rbac_permission_list($portal);
    $allowed = array_fill_keys(RBAC_DEFAULTS[$role] ?? [], true);
    $stmt = $conn->prepare('SELECT permission, allowed FROM role_permissions WHERE role = ?');
    $stmt->bind_param('s', $role);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) $allowed[$row['permission']] = (bool) $row['allowed'];
    $stmt->close();
    $result = [];
    foreach ($known as $key => $info) if (!empty($allowed[$key]) && empty($info['locked'])) $result[] = $key;
    return $GLOBALS['rbac_cache'][$role] = $result;
}

/** Clears the per-request cache after permissions change. */
function rbac_forget(): void
{
    unset($GLOBALS['rbac_cache']);
}

/** Whether the signed-in staff member is a Scanner account (the scanner page only, no history). */
function staff_scanner_only(): bool
{
    return current_admin() !== null && staff_role() === 'scanner';
}

function staff_role(): string
{
    $role = current_admin()['role'] ?? 'admin';
    return isset(RBAC_STAFF_ROLES[$role]) ? $role : 'admin';
}

/** Whether the signed-in staff member may do this. */
function admin_can(string $permission): bool
{
    global $conn;
    if (!current_admin()) return false;
    return staff_role() === 'admin' || in_array($permission, rbac_role_permissions($conn, staff_role()), true);
}

/** Whether the signed-in staff member has at least one of these permissions. */
function admin_can_any(array $permissions): bool
{
    foreach ($permissions as $permission) if (admin_can($permission)) return true;
    return false;
}

/** The first admin page this person may open (settings is always allowed). */
function rbac_first_page(): string
{
    foreach (RBAC_ADMIN_PAGES as $page => $permissions) if (admin_can_any($permissions)) return $page;
    return 'settings.php';
}

/**
 * Stops the request unless the staff member has one of these permissions.
 * JSON callers get a 403 reply; pages send the person to a page they can use.
 */
function require_permission(string|array $permissions, bool $json = false): void
{
    $permissions = (array) $permissions;
    if (admin_can_any($permissions)) return;
    if ($json) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'message' => "Your role doesn't allow this. Ask an administrator for access."]);
        exit;
    }
    $page = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $landing = rbac_first_page();
    // Signing in lands on the dashboard: if that isn't allowed, go quietly to the first page that is.
    if ($page !== 'dashboard.php' || $_SERVER['REQUEST_METHOD'] === 'POST') flash('error', "Your role doesn't have access to that. Ask an administrator if you need it.");
    redirect($landing === $page ? 'settings.php' : $landing);
}

// ---------- user portal ----------

/** The user portal role of the signed-in user: student or employee. */
function user_portal_role(): string
{
    global $conn;
    static $roles = [];
    $id = (int) (current_user()['id'] ?? 0);
    if (!isset($roles[$id])) {
        $stmt = $conn->prepare('SELECT account_role FROM users WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $role = (string) ($stmt->get_result()->fetch_assoc()['account_role'] ?? 'student');
        $stmt->close();
        $roles[$id] = $role === 'student' ? 'student' : 'employee';
    }
    return $roles[$id];
}

function user_can(string $permission): bool
{
    global $conn;
    return current_user() && in_array($permission, rbac_role_permissions($conn, user_portal_role()), true);
}

function require_user_permission(string $permission): void
{
    if (user_can($permission)) return;
    flash('error', 'That part of the portal is turned off for your account type.');
    redirect('dashboard.php');
}

// ---------- saving ----------

/** Saves one role's permissions (only known, unlocked ones; Admin can't be changed). */
function rbac_save_role(mysqli $conn, string $role, array $permissions): array
{
    if ($role === 'admin' || isset(RBAC_FIXED_ROLES[$role]) || (!isset(RBAC_STAFF_ROLES[$role]) && !isset(RBAC_USER_ROLES[$role]))) return [];
    $known = rbac_permission_list(isset(RBAC_USER_ROLES[$role]) ? 'user' : 'staff');
    $changes = [];
    $before = rbac_role_permissions($conn, $role);
    $stmt = $conn->prepare('INSERT INTO role_permissions (role, permission, allowed) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE allowed = VALUES(allowed)');
    foreach ($known as $key => $info) {
        if (!empty($info['locked'])) continue;
        $allowed = in_array($key, $permissions, true) ? 1 : 0;
        $stmt->bind_param('ssi', $role, $key, $allowed);
        $stmt->execute();
        if ($allowed !== (int) in_array($key, $before, true)) $changes[$key] = (bool) $allowed;
    }
    $stmt->close();
    rbac_forget();
    return $changes;
}
