<?php
/**
 * Data reset (Advanced settings → Advanced database settings): wipes the chosen kinds of data in one
 * transaction. Admin and staff accounts are never touched. A safety copy is saved first (see admin/backup.php).
 */

/** After entering their password, an admin can reset data for this long on this browser. */
const DATA_RESET_UNLOCK_SECONDS = 600;
/** What must be typed to confirm a reset. */
const DATA_RESET_PHRASE = 'RESET';

/** Whether this admin unlocked the reset section in the last DATA_RESET_UNLOCK_SECONDS. */
function data_reset_unlocked(int $adminId): bool
{
    return ($_SESSION['data_reset_unlock']['admin'] ?? 0) === $adminId && ($_SESSION['data_reset_unlock']['until'] ?? 0) > time();
}

/** What can be wiped. 'requires': other groups that must go too (so nothing is left pointing nowhere). */
const DATA_RESET_GROUPS = [
    'scans' => ['label' => 'Gate scans', 'hint' => 'Every entry and exit tap, including unknown and flagged cards, phone inside / outside records and saved occupancy history.', 'tables' => ['rfid_scans', 'user_geo_events', 'occupancy_history']],
    'reports' => ['label' => 'Security reports', 'hint' => 'Lost-ID and "not my scan" reports with their notes.', 'tables' => ['security_reports', 'admin_notification_dismissals']],
    'tickets' => ['label' => 'Concerns (tickets)', 'hint' => 'Concerns sent to Admin, DRRM and Security, with every reply.', 'tables' => ['support_ticket_replies', 'support_tickets']],
    'alerts' => ['label' => 'Campus alerts & notifications', 'hint' => 'Sent alerts and every in-app notification.', 'tables' => ['user_notifications', 'campus_announcements']],
    'usage' => ['label' => 'Analytics feature use', 'hint' => 'Portal page opens and button use counted for Analytics.', 'tables' => ['usage_events']],
    'accounts' => ['label' => 'Student & employee accounts', 'hint' => 'Every user account and temporary RFID identity, with photos, codes and requests. Their scans and reports go too.', 'tables' => ['user_email_challenges', 'password_reset_tokens', 'users', 'temporary_rfid_profiles'], 'requires' => ['scans', 'reports', 'usage']],
    'signins' => ['label' => 'Sign-in records', 'hint' => 'Failed and successful sign-in attempts. Also lifts every sign-in pause.', 'tables' => ['authentication_attempts']],
    'audit' => ['label' => 'Admin audit log', 'hint' => 'The history of staff actions. The reset itself is still recorded afterwards.', 'tables' => ['admin_audit_logs']],
    'map' => ['label' => 'Campus map & emergency setup', 'hint' => 'Campus fence, walkways, safety places, danger areas, saved emergency setups and the Map Studio map. Ends emergency mode.', 'tables' => ['campus_hazard_zones', 'campus_map_markers', 'campus_emergency_presets', 'campus_emergency_state', 'campus_geofences', 'custom_map']],
    'buildings' => ['label' => 'Occupancy buildings', 'hint' => 'Buildings set up for occupancy, with their readers and capacity.', 'tables' => ['campus_buildings']],
    'hotlines' => ['label' => 'Emergency hotlines', 'hint' => 'Every hotline number shown to users.', 'tables' => ['emergency_hotlines']],
    'roles' => ['label' => 'Role permissions', 'hint' => 'Security, DRRM, student and employee permissions go back to their defaults.', 'tables' => ['role_permissions']],
];
/** Delete order: rows that point at other rows go first. */
const DATA_RESET_ORDER = ['usage_events', 'user_notifications', 'admin_notification_dismissals', 'security_reports', 'support_ticket_replies', 'support_tickets', 'rfid_scans', 'user_geo_events', 'occupancy_history', 'campus_announcements',
    'user_email_challenges', 'password_reset_tokens', 'users', 'temporary_rfid_profiles', 'authentication_attempts', 'admin_audit_logs', 'campus_hazard_zones', 'campus_map_markers',
    'campus_emergency_presets', 'campus_emergency_state', 'campus_geofences', 'custom_map', 'campus_buildings', 'emergency_hotlines', 'role_permissions'];

/** Rows in each group right now. */
function data_reset_counts(mysqli $conn): array
{
    $counts = [];
    foreach (DATA_RESET_GROUPS as $key => $group) {
        $counts[$key] = 0;
        foreach ($group['tables'] as $table) {
            // The first table is what people mean by the group (e.g. users, not their old codes).
            $counts[$key] += (int) $conn->query("SELECT COUNT(*) AS n FROM `{$table}`")->fetch_assoc()['n'];
            break;
        }
    }
    return $counts;
}

/** The chosen groups plus the ones they require, in display order. */
function data_reset_expand(array $selected): array
{
    $chosen = array_fill_keys(array_intersect($selected, array_keys(DATA_RESET_GROUPS)), true);
    foreach (array_keys($chosen) as $key) foreach (DATA_RESET_GROUPS[$key]['requires'] ?? [] as $required) $chosen[$required] = true;
    return array_values(array_filter(array_keys(DATA_RESET_GROUPS), static fn($key) => isset($chosen[$key])));
}

/**
 * Wipes the groups (already expanded) in one transaction and returns rows removed per group.
 * Photos of deleted user accounts are removed afterwards (unless an admin uses the same file).
 */
function data_reset_run(mysqli $conn, array $groups): array
{
    $tables = [];
    foreach ($groups as $key) foreach (DATA_RESET_GROUPS[$key]['tables'] as $table) $tables[$table] = $key;
    $photos = [];
    if (in_array('accounts', $groups, true)) {
        foreach ($conn->query('SELECT profile_picture, cover_picture FROM users')->fetch_all(MYSQLI_ASSOC) as $row) {
            foreach ($row as $path) if ($path) $photos[$path] = true;
        }
        foreach ($conn->query('SELECT profile_picture FROM temporary_rfid_profiles')->fetch_all(MYSQLI_ASSOC) as $row) {
            if ($row['profile_picture']) $photos[$row['profile_picture']] = true;
        }
        foreach ($conn->query('SELECT profile_picture, cover_picture FROM admins')->fetch_all(MYSQLI_ASSOC) as $row) {
            foreach ($row as $path) unset($photos[$path]);
        }
    }
    $removed = array_fill_keys($groups, 0);
    db_begin($conn);
    try {
        if (isset($tables['users'])) $conn->query('UPDATE admins SET linked_user_id = NULL WHERE linked_user_id IS NOT NULL');
        foreach (DATA_RESET_ORDER as $table) {
            if (!isset($tables[$table])) continue;
            $conn->query("DELETE FROM `{$table}`");
            if ($table === DATA_RESET_GROUPS[$tables[$table]]['tables'][0]) $removed[$tables[$table]] += $conn->affected_rows;
        }
        db_commit($conn);
    } catch (Throwable $error) {
        db_rollback($conn);
        throw $error;
    }
    // Photo files are removed only when the database change is final. Inside an outer transaction (the test
    // suites) everything is rolled back afterwards, and deleted files would not come back with it.
    if (empty($GLOBALS['campus_db_outer_transaction'])) {
        // Never delete a file that any remaining account (user or staff) still points to.
        foreach (['users', 'admins'] as $table) {
            foreach ($conn->query("SELECT profile_picture, cover_picture FROM {$table}")->fetch_all(MYSQLI_ASSOC) as $row) {
                foreach ($row as $path) unset($photos[$path]);
            }
        }
        foreach ($conn->query('SELECT profile_picture FROM temporary_rfid_profiles')->fetch_all(MYSQLI_ASSOC) as $row) {
            unset($photos[$row['profile_picture'] ?? '']);
        }
        foreach (array_keys($photos) as $path) {
            if (preg_match('#^uploads/profile/[a-f0-9]{32}\.(jpg|png|webp)$#', $path)) @unlink(dirname(__DIR__) . '/' . $path);
        }
    }
    unset($GLOBALS['rbac_cache'], $GLOBALS['system_settings_cache']);
    return $removed;
}
