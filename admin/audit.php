<?php
require_once __DIR__ . '/../includes/init.php';
require_admin();
require_permission('audit.view');

// ---------- how each recorded action is described ----------
// Categories group actions for the filter chips; prefixes decide which category an action belongs to.
const AUDIT_CATEGORIES = [
    'signin' => ['label' => 'Sign-ins', 'tone' => 'info', 'icon' => '<path d="M10 17l5-5-5-5M15 12H3M14 3h5a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-5"/>'],
    'users' => ['label' => 'Users', 'tone' => 'info', 'icon' => '<path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2m6-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm12 10v-2a4 4 0 0 0-3-3.9m-1-12a4 4 0 0 1 0 7.8"/>'],
    'reports' => ['label' => 'Reports', 'tone' => 'warn', 'icon' => '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="M12 8v4m0 3v.01"/>'],
    'scans' => ['label' => 'Scans', 'tone' => 'info', 'icon' => '<path d="M4 7V4h3M17 4h3v3M20 17v3h-3M7 20H4v-3M7 12h10"/>'],
    'safety' => ['label' => 'Safety & map', 'tone' => 'danger', 'icon' => '<path d="M9 4 3 6v14l6-2 6 2 6-2V4l-6 2-6-2Zm0 0v14m6-12v14"/>'],
    'alerts' => ['label' => 'Alerts', 'tone' => 'warn', 'icon' => '<path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/>'],
    'account' => ['label' => 'Admin account', 'tone' => 'ok', 'icon' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>'],
    'backup' => ['label' => 'Backups & system', 'tone' => 'warn', 'icon' => '<ellipse cx="12" cy="5.5" rx="8" ry="2.5"/><path d="M4 5.5v13c0 1.4 3.6 2.5 8 2.5s8-1.1 8-2.5v-13M4 12c0 1.4 3.6 2.5 8 2.5s8-1.1 8-2.5"/>'],
    'other' => ['label' => 'Other', 'tone' => 'info', 'icon' => '<circle cx="12" cy="12" r="9"/><path d="M12 8v4m0 4v.01"/>'],
];
const AUDIT_CATEGORY_PREFIXES = [
    'signin' => ['admin_login', 'admin_logout'],
    'account' => ['admin_', 'rbac_', 'staff_'],
    'users' => ['user_', 'users_', 'program_'],
    'reports' => ['security_report'],
    'scans' => ['scan_'],
    'alerts' => ['campus_alert'],
    'backup' => ['backup_', 'audit_log_exported', 'analytics_exported', 'system_'],
    'safety' => ['campus_', 'emergency_setup', 'hotline_', 'occupancy_'],
];
/** Plain-language descriptions: action => [sentence, sensitive?]. */
const AUDIT_ACTIONS = [
    'admin_login' => ['signed in', false], 'admin_login_locked' => ['staff sign-in was paused after wrong passwords', true], 'admin_logout' => ['signed out', false],
    'admin_theme_changed' => ['changed their appearance', false], 'admin_profile_updated' => ['updated their profile', false],
    'admin_password_changed' => ['changed their password', true],
    'user_role_request_approved' => ['approved a role request', false], 'user_role_request_rejected' => ['rejected a role request', false],
    'user_deactivated' => ['deactivated a user', true], 'user_deleted' => ['deleted a user', true], 'user_updated' => ['updated a user', false],
    'user_status_changed' => ['changed a user\'s access', true], 'users_bulk_status' => ['changed access for several users', true], 'users_exported' => ['exported the user list', true],
    'security_report_status_changed' => ['changed a report\'s status', false], 'security_report_updated' => ['updated a report', false],
    'security_report_note_added' => ['added a note to a report', false], 'security_report_bulk_deleted' => ['deleted reports', true], 'security_report_deleted' => ['deleted a report', true],
    'scan_offline_synced' => ['synced scans from the offline scanner', false],
    'scan_record_updated' => ['edited a scan record', true], 'scan_record_deleted' => ['deleted a scan record', true], 'scan_record_bulk_deleted' => ['deleted scan records', true],
    'scan_history_exported' => ['exported scan history', true],
    'program_added' => ['added a program', false], 'program_removed' => ['removed a program', false],
    'campus_alert_sent' => ['sent a campus alert', false], 'campus_alert_sms_test' => ['sent a test text message', false], 'campus_alert_email_test' => ['sent a test email', false], 'campus_alert_push_test' => ['sent a test push notification', false],
    'campus_emergency_started' => ['started emergency mode', true], 'campus_emergency_ended' => ['ended emergency mode', true],
    'campus_marker_added' => ['added a safety place', false], 'campus_marker_updated' => ['updated a safety place', false],
    'campus_marker_moved' => ['moved a safety place', false], 'campus_marker_deleted' => ['deleted a safety place', true],
    'campus_hazard_added' => ['marked a danger area', false], 'campus_hazard_cleared' => ['cleared a danger area', false],
    'campus_geofence_saved' => ['saved the campus fence', false], 'campus_geofence_deleted' => ['removed the campus setup', true],
    'campus_map_details_saved' => ['saved buildings and roads', false],
    'emergency_setup_saved' => ['saved an emergency setup', false], 'emergency_setup_updated' => ['updated an emergency setup', false],
    'emergency_setup_deleted' => ['deleted an emergency setup', true], 'emergency_setup_applied' => ['showed an emergency setup on the map', false],
    'backup_created' => ['downloaded a backup', true], 'backup_restored' => ['restored a backup', true], 'backup_copy_downloaded' => ['downloaded a safety copy', true],
    'audit_log_exported' => ['exported the audit log', true],
    'analytics_exported' => ['exported the analytics report', false],
    'system_reset_unlocked' => ['opened the advanced database settings', true], 'custom_map_saved' => ['saved the Map Studio map', true], 'test_checklist_saved' => ['recorded a test result in the test checklist', false], 'test_checklist_exported' => ['exported the test checklist', false], 'test_checklist_records_viewed' => ['viewed records behind a test checklist number', false], 'presence_people_viewed' => ['viewed who is inside and outside campus (Map Studio)', true], 'ticket_deleted' => ['deleted a concern ticket', true], 'campus_emergency_kept' => ['kept emergency mode on after a reminder', true], 'system_signin_settings_saved' => ['changed the sign-in protection settings', true],
    'system_lockdown_changed' => ['changed a lockdown switch', true], 'system_signins_unlocked' => ['lifted every sign-in pause', true],
    'system_data_reset' => ['reset data', true],
    'occupancy_building_saved' => ['set up a building for occupancy', false], 'occupancy_building_deleted' => ['removed a building from occupancy', true],
    'occupancy_roll_call_exported' => ['exported the on-campus roll call', true],
    'rfid_linked_at_signup' => ["linked a temporary user's card at sign-up (same school ID)", true],
    'occupancy_drill_recording_on' => ['started saving Occupancy counts every 5 minutes (drill)', false], 'occupancy_drill_recording_off' => ['stopped saving counts every 5 minutes', false],
    'rbac_permissions_updated' => ['changed role permissions', true], 'rbac_permissions_reset' => ['reset a role to its default permissions', true],
    'staff_account_created' => ['created a staff account', true], 'staff_role_changed' => ["changed a staff member's role", true], 'staff_password_reset' => ['reset a staff password', true],
    'staff_account_disabled' => ['turned off a staff account', true], 'staff_account_enabled' => ['turned on a staff account', true],
    'hotline_added' => ['added an emergency hotline', false], 'hotline_updated' => ['edited an emergency hotline', false], 'hotline_deleted' => ['deleted an emergency hotline', true],
    'hotline_shown' => ['showed a hotline to users', false], 'hotline_hidden' => ['hid a hotline from users', false], 'hotline_pinned' => ['pinned a hotline', false],
    'hotline_unpinned' => ['unpinned a hotline', false], 'hotline_reordered' => ['reordered the hotlines', false],
    'admin_team_photo_updated' => ['changed a team photo on the About page', false], 'admin_team_photo_removed' => ['removed a team photo from the About page', false],
    'emergency_setup_made_default' => ['made an emergency setup the default', false], 'emergency_setup_default_removed' => ['removed the default emergency setup', false],
];
/** Readable names and links for the records actions point at. */
const AUDIT_RECORDS = [
    'user' => ['User', 'users.php?id='], 'admin' => ['Admin', null], 'security_report' => ['Report', 'security.php?report='],
    'rfid_scan' => ['Scan', 'scan_history.php'], 'announcement' => ['Alert', 'announcements.php'],
    'campus_map_marker' => ['Safety place', 'map_manager.php?tab=places'], 'campus_hazard_zone' => ['Danger area', 'map_manager.php?tab=safety'],
    'campus_geofence' => ['Campus map', 'map_manager.php'], 'campus_emergency' => ['Emergency mode', 'map_manager.php?tab=safety'],
    'campus_emergency_preset' => ['Emergency setup', 'map_manager.php?tab=safety'], 'emergency_hotline' => ['Hotline', 'hotlines.php'], 'role_permissions' => ['Permissions', 'rbac.php'], 'campus_building' => ['Building', 'occupancy.php'],
];

function audit_category(string $action): string
{
    foreach (AUDIT_CATEGORY_PREFIXES as $category => $prefixes) {
        foreach ($prefixes as $prefix) if (str_starts_with($action, $prefix)) return $category;
    }
    return 'other';
}

/** The record type an event is about; older rows stored "0", so fall back to the action name. */
function audit_record_type(array $log): ?string
{
    if (!empty($log['entity_type']) && $log['entity_type'] !== '0' && isset(AUDIT_RECORDS[$log['entity_type']])) return $log['entity_type'];
    foreach (['security_report' => 'security_report', 'user' => 'user', 'scan_' => 'rfid_scan', 'campus_marker' => 'campus_map_marker', 'campus_hazard' => 'campus_hazard_zone',
        'campus_geofence' => 'campus_geofence', 'campus_emergency' => 'campus_emergency', 'campus_alert' => 'announcement', 'emergency_setup' => 'campus_emergency_preset', 'hotline_' => 'emergency_hotline'] as $prefix => $type) {
        if (str_starts_with($log['action'], $prefix)) return $type;
    }
    return null;
}

/** SQL condition (and LIKE parameters) for a category filter. */
function audit_category_sql(string $category, array &$params): string
{
    if ($category === 'other') {
        $all = array_merge(...array_values(AUDIT_CATEGORY_PREFIXES));
        foreach ($all as $prefix) $params[] = $prefix . '%';
        return '(' . implode(' AND ', array_fill(0, count($all), 'a.action NOT LIKE ?')) . ')';
    }
    $conditions = [];
    foreach (AUDIT_CATEGORY_PREFIXES[$category] as $prefix) { $conditions[] = 'a.action LIKE ?'; $params[] = $prefix . '%'; }
    // "Admin account" excludes sign-ins, which have their own chip.
    if ($category === 'account') { $conditions = ['(a.action LIKE ? AND a.action NOT IN (\'admin_login\', \'admin_logout\'))']; }
    return '(' . implode(' OR ', $conditions) . ')';
}

// ---------- filters ----------
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$category = isset(AUDIT_CATEGORIES[$_GET['category'] ?? '']) ? $_GET['category'] : '';
$ranges = ['today' => ['Today', 'CURDATE()'], '7d' => ['7 days', 'CURDATE() - INTERVAL 6 DAY'], '30d' => ['30 days', 'CURDATE() - INTERVAL 29 DAY'], 'all' => ['All time', null]];
$range = isset($ranges[$_GET['range'] ?? '']) ? $_GET['range'] : '30d';
$adminFilter = filter_var($_GET['admin'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$sensitiveOnly = ($_GET['sensitive'] ?? '') === '1';
$sensitiveActions = array_keys(array_filter(AUDIT_ACTIONS, static fn($a) => $a[1]));

/** WHERE clause for the current filters; $skip leaves one filter out (for chip counts). */
$buildWhere = static function (?string $skip = null) use ($search, $category, $range, $ranges, $adminFilter, $sensitiveOnly, $sensitiveActions): array {
    $where = ['1 = 1'];
    $params = [];
    if ($ranges[$range][1]) $where[] = 'a.created_at >= ' . $ranges[$range][1];
    if ($adminFilter) { $where[] = 'a.admin_id = ?'; $params[] = $adminFilter; }
    if ($sensitiveOnly) { $where[] = 'a.action IN (' . implode(',', array_fill(0, count($sensitiveActions), '?')) . ')'; array_push($params, ...$sensitiveActions); }
    if ($search !== '') {
        $like = '%' . $search . '%';
        if (staff_role() === 'adviser') { // view only: details and IP addresses aren't searchable either
            $where[] = "(a.action LIKE ? OR REPLACE(a.action, '_', ' ') LIKE ? OR a.entity_type LIKE ? OR CAST(a.entity_id AS CHAR) LIKE ? OR ad.username LIKE ?)";
            array_push($params, $like, $like, $like, $like, $like);
        } else {
            $where[] = "(a.action LIKE ? OR REPLACE(a.action, '_', ' ') LIKE ? OR a.entity_type LIKE ? OR CAST(a.entity_id AS CHAR) LIKE ? OR ad.username LIKE ? OR a.details LIKE ? OR a.ip_address LIKE ?)";
            array_push($params, $like, $like, $like, $like, $like, $like, $like);
        }
    }
    if ($category !== '' && $skip !== 'category') $where[] = audit_category_sql($category, $params);
    return [implode(' AND ', $where), $params];
};
$runQuery = static function (string $sql, array $params) use ($conn): mysqli_result {
    $stmt = $conn->prepare($sql);
    if ($params) $stmt->bind_param(implode('', array_map(static fn($p) => is_int($p) ? 'i' : 's', $params)), ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
    $stmt->close();
    return $result;
};
$fromSql = 'FROM admin_audit_logs a LEFT JOIN admins ad ON ad.id = a.admin_id';

// Chip counts: everything matching the other filters, split by category.
[$chipWhere, $chipParams] = $buildWhere('category');
$categoryCounts = array_fill_keys(array_keys(AUDIT_CATEGORIES), 0);
$chipRows = $runQuery("SELECT a.action, COUNT(*) AS total {$fromSql} WHERE {$chipWhere} GROUP BY a.action", $chipParams)->fetch_all(MYSQLI_ASSOC);
foreach ($chipRows as $row) $categoryCounts[audit_category($row['action'])] += (int) $row['total'];
$allCount = array_sum($categoryCounts);

[$where, $params] = $buildWhere();
$total = (int) $runQuery("SELECT COUNT(*) AS total {$fromSql} WHERE {$where}", $params)->fetch_assoc()['total'];

// ---------- CSV export of everything matching the filters ----------
if (($_GET['export'] ?? '') === 'csv') {
    admin_audit_log($conn, 'audit_log_exported', 'admin_audit', null, ['rows' => $total]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="admin-audit-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Time', 'Administrator', 'Action', 'Record type', 'Record id', 'IP address', 'Details']);
    $rows = $runQuery("SELECT a.action, a.entity_type, a.entity_id, a.details, a.ip_address, a.created_at, ad.username {$fromSql} WHERE {$where} ORDER BY a.created_at DESC, a.id DESC LIMIT 10000", $params);
    while ($row = $rows->fetch_assoc()) fputcsv($out, [$row['created_at'], $row['username'] ?? 'Deleted admin', $row['action'], audit_record_type($row) ?? '', $row['entity_id'], $row['ip_address'], $row['details']]);
    fclose($out);
    exit;
}

// ---------- page of events ----------
const AUDIT_PER_PAGE = 50;
$pages = max(1, (int) ceil($total / AUDIT_PER_PAGE));
$page = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
$offset = ($page - 1) * AUDIT_PER_PAGE;
$logs = $runQuery("SELECT a.id, a.admin_id, a.action, a.entity_type, a.entity_id, a.details, a.ip_address, a.created_at, ad.username AS admin_username,
        ad.first_name AS admin_first, ad.last_name AS admin_last, ad.profile_picture AS admin_picture, TIMESTAMPDIFF(SECOND, a.created_at, NOW()) AS seconds_ago
    {$fromSql} WHERE {$where} ORDER BY a.created_at DESC, a.id DESC LIMIT " . AUDIT_PER_PAGE . " OFFSET {$offset}", $params)->fetch_all(MYSQLI_ASSOC);

// ---------- summary tiles for the chosen range (ignoring the other filters) ----------
$rangeSql = $ranges[$range][1] ? 'WHERE created_at >= ' . $ranges[$range][1] : '';
$summary = $conn->query("SELECT COUNT(*) AS events, COUNT(DISTINCT admin_id) AS admins, COALESCE(SUM(created_at >= CURDATE()), 0) AS today,
        COALESCE(SUM(action IN ('" . implode("','", array_map([$conn, 'real_escape_string'], $sensitiveActions)) . "')), 0) AS sensitive_events
    FROM admin_audit_logs {$rangeSql}")->fetch_assoc();
$adminOptions = $conn->query('SELECT DISTINCT ad.id, ad.username, ad.first_name, ad.last_name FROM admin_audit_logs a JOIN admins ad ON ad.id = a.admin_id ORDER BY ad.username')->fetch_all(MYSQLI_ASSOC);

$queryFor = static function (array $changes) use ($search, $category, $range, $adminFilter, $sensitiveOnly): string {
    $params = array_filter(['q' => $search, 'category' => $category, 'range' => $range === '30d' ? '' : $range, 'admin' => $adminFilter ?: '', 'sensitive' => $sensitiveOnly ? '1' : ''], static fn($v) => $v !== '');
    foreach ($changes as $key => $value) { if ($value === null || $value === '') unset($params[$key]); else $params[$key] = $value; }
    return 'audit.php' . ($params ? '?' . http_build_query($params) : '');
};
$describeValue = static function ($value): string {
    if (is_bool($value)) return $value ? 'Yes' : 'No';
    if ($value === null || $value === '') return '—';
    if (is_array($value)) return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return (string) $value;
};
$isFiltering = $search !== '' || $category !== '' || $adminFilter || $sensitiveOnly;

$activeNav = 'audit';
$pageTitle = 'Admin Audit | Campus Presence';
$pageHeading = 'Admin Audit';
require __DIR__ . '/../includes/admin_layout_start.php';
$svg = static fn(string $path): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $path . '</svg>';
?>
<div class="dashboard-head">
    <div><h2>Admin audit</h2><p class="page-subtitle">Every change made by administrators, who made it and when</p></div>
    <div class="dashboard-head-actions"><a class="btn btn-outline" href="<?php echo e($queryFor(['export' => 'csv', 'page' => null])); ?>" download>Export CSV</a></div>
</div>

<section class="history-stats audit-stats" aria-label="Summary for <?php echo e(strtolower($ranges[$range][0])); ?>">
    <div class="history-stat"><span class="history-stat-icon tone-info" aria-hidden="true"><?php echo $svg('<path d="M4 6h16M4 12h16M4 18h10"/>'); ?></span><div><small>Events</small><strong><?php echo number_format((int) $summary['events']); ?></strong><em><?php echo e($ranges[$range][0]); ?></em></div></div>
    <div class="history-stat"><span class="history-stat-icon tone-ok" aria-hidden="true"><?php echo $svg('<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>'); ?></span><div><small>Today</small><strong><?php echo number_format((int) $summary['today']); ?></strong><em>Since midnight</em></div></div>
    <div class="history-stat"><span class="history-stat-icon tone-info" aria-hidden="true"><?php echo $svg(AUDIT_CATEGORIES['account']['icon']); ?></span><div><small>Active admins</small><strong><?php echo number_format((int) $summary['admins']); ?></strong><em>Made at least one change</em></div></div>
    <a class="history-stat audit-stat-link" href="<?php echo e($queryFor(['sensitive' => $sensitiveOnly ? null : '1', 'page' => null])); ?>"><span class="history-stat-icon tone-danger" aria-hidden="true"><?php echo $svg('<path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/>'); ?></span><div><small>Sensitive actions</small><strong><?php echo number_format((int) $summary['sensitive_events']); ?></strong><em><?php echo $sensitiveOnly ? 'Showing only these · show all' : 'Deletions, exports, emergencies'; ?></em></div></a>
</section>

<section class="card audit-card">
    <nav class="history-chips audit-chips" aria-label="Filter by category">
        <a href="<?php echo e($queryFor(['category' => null, 'page' => null])); ?>" class="history-chip<?php echo $category === '' ? ' is-active' : ''; ?>">All<span><?php echo number_format($allCount); ?></span></a>
        <?php foreach (AUDIT_CATEGORIES as $key => $meta): if (!$categoryCounts[$key] && $category !== $key) continue; ?>
        <a href="<?php echo e($queryFor(['category' => $key, 'page' => null])); ?>" class="history-chip<?php echo $category === $key ? ' is-active' : ''; ?>"><?php echo e($meta['label']); ?><span><?php echo number_format($categoryCounts[$key]); ?></span></a>
        <?php endforeach; ?>
    </nav>

    <form method="get" action="audit.php" class="history-filterbar" role="search">
        <?php if ($category !== ''): ?><input type="hidden" name="category" value="<?php echo e($category); ?>"><?php endif; ?>
        <?php if ($sensitiveOnly): ?><input type="hidden" name="sensitive" value="1"><?php endif; ?>
        <label class="history-select"><span>When</span>
            <select name="range" onchange="this.form.requestSubmit()"><?php foreach ($ranges as $key => [$label]): ?><option value="<?php echo $key; ?>" <?php echo $range === $key ? 'selected' : ''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select>
        </label>
        <label class="history-select"><span>Admin</span>
            <select name="admin" onchange="this.form.requestSubmit()"><option value="">Everyone</option><?php foreach ($adminOptions as $option): ?><option value="<?php echo (int) $option['id']; ?>" <?php echo $adminFilter === (int) $option['id'] ? 'selected' : ''; ?>><?php echo e(trim($option['first_name'] . ' ' . $option['last_name']) ?: $option['username']); ?></option><?php endforeach; ?></select>
        </label>
        <div class="history-search">
            <?php echo $svg('<circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/>'); ?>
            <label for="audit-search" class="visually-hidden">Search the audit log</label>
            <input id="audit-search" type="search" name="q" value="<?php echo e($search); ?>" placeholder="Search actions, records, details or IP">
        </div>
        <?php if ($isFiltering): ?><a class="history-clear" href="<?php echo e($queryFor(['q' => null, 'category' => null, 'admin' => null, 'sensitive' => null, 'page' => null])); ?>">Clear filters</a><?php endif; ?>
    </form>

    <?php if (!$logs): ?>
        <div class="history-empty"><strong><?php echo $isFiltering ? 'No events match these filters' : 'No admin activity in this period'; ?></strong><p><?php echo $isFiltering ? 'Try another category, admin or time range.' : 'Changes made by administrators will appear here.'; ?></p></div>
    <?php else: ?>
    <ol class="audit-list">
        <?php $currentDay = null; foreach ($logs as $log):
            $day = substr($log['created_at'], 0, 10);
            $cat = audit_category($log['action']);
            $meta = AUDIT_CATEGORIES[$cat];
            [$sentence, $sensitive] = AUDIT_ACTIONS[$log['action']] ?? [str_replace('_', ' ', $log['action']), false];
            // View only (Adviser): no details, which can hold old personal values the masking can't recognise.
            $details = staff_role() === 'adviser' ? [] : (json_decode($log['details'] ?? '', true) ?: []);
            $recordType = audit_record_type($log);
            $record = $recordType ? AUDIT_RECORDS[$recordType] : null;
            // Only name a record when it points at one specific row (not "the admin" or the single emergency switch).
            $recordLabel = $log['entity_id'] && !in_array($recordType, ['admin', 'campus_emergency', 'campus_geofence'], true) ? ($record ? $record[0] . ' #' : '#') . $log['entity_id'] : null;
            $recordHref = $record && $record[1] ? $record[1] . (str_ends_with($record[1], '=') ? (int) $log['entity_id'] : '') : null;
            if ($recordHref && str_ends_with($record[1], '=') && !$log['entity_id']) $recordHref = null;
            $adminName = $log['admin_username'] ? (trim(($log['admin_first'] ?? '') . ' ' . ($log['admin_last'] ?? '')) ?: $log['admin_username']) : 'Deleted admin';
        ?>
            <?php if ($day !== $currentDay): $currentDay = $day; ?>
            <li class="audit-day"><?php echo e($day === date('Y-m-d') ? 'Today' : ($day === date('Y-m-d', strtotime('-1 day')) ? 'Yesterday' : date('l, F j', strtotime($day)))); ?></li>
            <?php endif; ?>
            <li class="audit-item tone-<?php echo e($meta['tone']); ?><?php echo $sensitive ? ' is-sensitive' : ''; ?>">
                <span class="audit-icon"><?php echo $svg($meta['icon']); ?></span>
                <div class="audit-body">
                    <p class="audit-sentence"><strong><?php echo e($adminName); ?></strong> <?php echo e($sentence); ?>
                        <?php if ($recordLabel): ?><?php if ($recordHref): ?><a class="audit-record" href="<?php echo e($recordHref); ?>"><?php echo e($recordLabel); ?></a><?php else: ?><span class="audit-record"><?php echo e($recordLabel); ?></span><?php endif; ?><?php endif; ?>
                        <?php if ($sensitive): ?><span class="audit-tag">Sensitive</span><?php endif; ?>
                    </p>
                    <p class="audit-meta"><span><?php echo e($meta['label']); ?></span><?php if ($log['ip_address']): ?><span>IP <?php echo e($log['ip_address']); ?></span><?php endif; ?><span class="audit-code"><?php echo e($log['action']); ?></span></p>
                    <?php if ($details): ?>
                    <details class="audit-details-toggle">
                        <summary>Details <span><?php echo count($details); ?></span></summary>
                        <dl class="audit-details-list">
                            <?php foreach ($details as $key => $value): ?><div><dt><?php echo e(ucfirst(str_replace('_', ' ', (string) $key))); ?></dt><dd><?php echo e($describeValue($value)); ?></dd></div><?php endforeach; ?>
                        </dl>
                    </details>
                    <?php endif; ?>
                </div>
                <time datetime="<?php echo e(date('c', strtotime($log['created_at']))); ?>" title="<?php echo e(date('M j, Y g:i:s A', strtotime($log['created_at']))); ?>"><?php echo e(date('g:i A', strtotime($log['created_at']))); ?><?php if ((int) $log['seconds_ago'] < 86400): ?><small><?php echo e(time_ago($log['created_at'], (int) $log['seconds_ago'])); ?></small><?php endif; ?></time>
            </li>
        <?php endforeach; ?>
    </ol>
    <?php if ($pages > 1): ?>
    <nav class="history-pager" aria-label="Audit log pages">
        <span>Events <?php echo number_format($offset + 1); ?>–<?php echo number_format($offset + count($logs)); ?> of <?php echo number_format($total); ?></span>
        <div>
            <?php if ($page > 1): ?><a class="btn btn-outline btn-sm" href="<?php echo e($queryFor(['page' => $page - 1])); ?>">‹ Newer</a><?php else: ?><span class="btn btn-outline btn-sm is-disabled">‹ Newer</span><?php endif; ?>
            <span class="history-pager-page">Page <?php echo $page; ?> of <?php echo $pages; ?></span>
            <?php if ($page < $pages): ?><a class="btn btn-outline btn-sm" href="<?php echo e($queryFor(['page' => $page + 1])); ?>">Older ›</a><?php else: ?><span class="btn btn-outline btn-sm is-disabled">Older ›</span><?php endif; ?>
        </div>
    </nav>
    <?php endif; ?>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
