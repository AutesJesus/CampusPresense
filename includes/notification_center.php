<?php
// The notification bell shared by the admin and user portals. Pages only load the unread count;
// the list itself is fetched from notification_panel.php when the bell is opened.

const BELL_ICONS = [
    'flag' => '<path d="M12 9v4m0 4h.01M10.3 3.9 2.4 18a2 2 0 0 0 1.7 3h15.8a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/>',
    'report' => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6m-6 4h4"/>',
    'role' => '<path d="M15 21v-2a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm7 0 2 2 4-4"/>',
    'announcement' => '<path d="M3 11v2a1 1 0 0 0 1 1h2l5 4V6L6 10H4a1 1 0 0 0-1 1Zm12-3a5 5 0 0 1 0 8m3-11a9 9 0 0 1 0 14"/>',
    'security' => '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="M12 8v4m0 4h.01"/>',
    'ticket' => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><path d="M8 9h8M8 13h5"/>',
    'ok' => '<path d="M20 6 9 17l-5-5"/>',
    'info' => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-8h.01"/>',
];

/** Undismissed admin notification counts by type (one query, used for the bell badge and sidebar). */
function admin_notification_counts(mysqli $conn, int $adminId): array
{
    $stmt = $conn->prepare("SELECT
        (SELECT COUNT(*) FROM users u WHERE u.deleted_at IS NULL AND u.role_request_status = 'pending' AND NOT EXISTS (SELECT 1 FROM admin_notification_dismissals d WHERE d.admin_id = ? AND d.notification_type = 'role_request' AND d.entity_id = u.id)) AS roles,
        (SELECT COUNT(*) FROM rfid_scans s WHERE s.result = 'flagged' AND NOT EXISTS (SELECT 1 FROM admin_notification_dismissals d WHERE d.admin_id = ? AND d.notification_type = 'flagged_scan' AND d.entity_id = s.id)) AS scans,
        (SELECT COUNT(*) FROM security_reports r WHERE r.status = 'open' AND NOT EXISTS (SELECT 1 FROM admin_notification_dismissals d WHERE d.admin_id = ? AND d.notification_type = 'user_report' AND d.entity_id = r.id)) AS reports");
    $stmt->bind_param('iii', $adminId, $adminId, $adminId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    // Staff only hear about areas their role can open.
    $counts = [
        'roles' => admin_can('users.manage') ? (int) $row['roles'] : 0,
        'scans' => admin_can_any(['security.view', 'scans.view']) ? (int) $row['scans'] : 0,
        'reports' => admin_can('security.view') ? (int) $row['reports'] : 0,
    ];
    // New concerns sent to this staff member's office (Admins: the Admin office).
    $counts['tickets'] = 0;
    if ($team = ticket_home_team()) {
        $tickets = $conn->prepare("SELECT COUNT(*) FROM support_tickets t WHERE t.team = ? AND t.status = 'open' AND NOT EXISTS (SELECT 1 FROM admin_notification_dismissals d WHERE d.admin_id = ? AND d.notification_type = 'support_ticket' AND d.entity_id = t.id)");
        $tickets->bind_param('si', $team, $adminId);
        $tickets->execute();
        $counts['tickets'] = (int) $tickets->get_result()->fetch_row()[0];
        $tickets->close();
    }
    // Emergency mode still on after an hour (and every hour after): "still needed?" for staff who can end it.
    $counts['emergency'] = admin_emergency_reminder($conn, $adminId) ? 1 : 0;
    $counts['total'] = $counts['roles'] + $counts['scans'] + $counts['reports'] + $counts['tickets'] + $counts['emergency'];
    return $counts;
}

/** The newest undismissed admin notifications, in one common item shape. */
function admin_notification_items(mysqli $conn, int $adminId, int $limit = 20): array
{
    $items = [];
    $showScans = admin_can_any(['security.view', 'scans.view']);
    $showRoles = admin_can('users.manage');
    $showReports = admin_can('security.view');
    $scans = $conn->prepare("SELECT s.id, s.rfid_number, s.scanned_at, s.reader_location, mu.first_name, mu.last_name
        FROM rfid_scans s
        LEFT JOIN users mu ON mu.id = (SELECT mr.user_id FROM security_reports mr WHERE mr.rfid_number = s.rfid_number AND mr.report_type = 'lost_id' ORDER BY mr.id DESC LIMIT 1)
        WHERE s.result = 'flagged' AND NOT EXISTS (SELECT 1 FROM admin_notification_dismissals d WHERE d.admin_id = ? AND d.notification_type = 'flagged_scan' AND d.entity_id = s.id)
        ORDER BY s.scanned_at DESC, s.id DESC LIMIT ?");
    $scans->bind_param('ii', $adminId, $limit);
    $scans->execute();
    foreach ($showScans ? $scans->get_result()->fetch_all(MYSQLI_ASSOC) : [] as $row) {
        $owner = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
        $items[] = ['group' => 'scans', 'type' => 'flagged_scan', 'id' => (int) $row['id'], 'icon' => 'flag', 'tone' => 'danger',
            'title' => 'Missing ID scanned at ' . ($row['reader_location'] ?: 'Main Gate'),
            'detail' => ($owner !== '' ? $owner . "'s card" : 'A reported card') . ' · RFID ' . $row['rfid_number'],
            'created_at' => $row['scanned_at'], 'href' => 'scan_history.php?type=flagged#scan-' . (int) $row['id'], 'unread' => true];
    }
    $scans->close();

    $roles = $conn->prepare("SELECT u.id, u.first_name, u.last_name, u.department_course, u.requested_role, u.created_at FROM users u
        WHERE u.deleted_at IS NULL AND u.role_request_status = 'pending' AND NOT EXISTS (SELECT 1 FROM admin_notification_dismissals d WHERE d.admin_id = ? AND d.notification_type = 'role_request' AND d.entity_id = u.id)
        ORDER BY u.created_at DESC, u.id DESC LIMIT ?");
    $roles->bind_param('ii', $adminId, $limit);
    $roles->execute();
    foreach ($showRoles ? $roles->get_result()->fetch_all(MYSQLI_ASSOC) : [] as $row) {
        $items[] = ['group' => 'roles', 'type' => 'role_request', 'id' => (int) $row['id'], 'icon' => 'role', 'tone' => 'info',
            'title' => trim($row['first_name'] . ' ' . $row['last_name']) . ' requested the ' . ucfirst((string) $row['requested_role']) . ' role',
            'detail' => (string) $row['department_course'], 'created_at' => $row['created_at'], 'href' => 'role_requests.php#role-request-' . (int) $row['id'], 'unread' => true];
    }
    $roles->close();

    $reports = $conn->prepare("SELECT r.id, r.report_type, r.details, r.created_at, u.first_name, u.last_name, u.username FROM security_reports r LEFT JOIN users u ON u.id = r.user_id
        WHERE r.status = 'open' AND NOT EXISTS (SELECT 1 FROM admin_notification_dismissals d WHERE d.admin_id = ? AND d.notification_type = 'user_report' AND d.entity_id = r.id)
        ORDER BY r.created_at DESC, r.id DESC LIMIT ?");
    $reports->bind_param('ii', $adminId, $limit);
    $reports->execute();
    foreach ($showReports ? $reports->get_result()->fetch_all(MYSQLI_ASSOC) : [] as $row) {
        $reporter = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')) ?: ($row['username'] ?? 'A user');
        $isLost = $row['report_type'] === 'lost_id';
        $items[] = ['group' => 'reports', 'type' => 'user_report', 'id' => (int) $row['id'], 'icon' => 'report', 'tone' => $isLost ? 'warn' : 'danger',
            'title' => $reporter . ' reported ' . ($isLost ? 'a missing ID' : 'an unauthorized scan'),
            'detail' => trim((string) $row['details']), 'created_at' => $row['created_at'], 'href' => 'security.php?status=open&report=' . (int) $row['id'], 'unread' => true];
    }
    $reports->close();

    if ($team = ticket_home_team()) {
        $tickets = $conn->prepare("SELECT t.id, t.subject, t.category, t.team, t.created_at, u.first_name, u.last_name, u.username FROM support_tickets t JOIN users u ON u.id = t.user_id
            WHERE t.team = ? AND t.status = 'open' AND NOT EXISTS (SELECT 1 FROM admin_notification_dismissals d WHERE d.admin_id = ? AND d.notification_type = 'support_ticket' AND d.entity_id = t.id)
            ORDER BY t.created_at DESC, t.id DESC LIMIT ?");
        $tickets->bind_param('sii', $team, $adminId, $limit);
        $tickets->execute();
        foreach ($tickets->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $sender = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')) ?: ($row['username'] ?? 'A user');
            $items[] = ['group' => 'tickets', 'type' => 'support_ticket', 'id' => (int) $row['id'], 'icon' => 'ticket', 'tone' => 'info',
                'title' => $sender . ' sent a concern: ' . $row['subject'],
                'detail' => TICKET_CATEGORIES[$row['team']][$row['category']] ?? 'Concern', 'created_at' => $row['created_at'],
                'href' => 'tickets.php?team=' . $row['team'] . '&id=' . (int) $row['id'], 'unread' => true];
        }
        $tickets->close();
    }

    usort($items, static fn($a, $b) => strtotime($b['created_at']) <=> strtotime($a['created_at']));
    // The emergency reminder always comes first.
    if ($reminder = admin_emergency_reminder($conn, $adminId)) {
        array_unshift($items, ['group' => 'emergency', 'type' => 'emergency_reminder', 'id' => $reminder['id'], 'icon' => 'security', 'tone' => 'danger',
            'title' => 'Emergency mode has been on for ' . emergency_duration_text($reminder['minutes']),
            'detail' => 'Is it still needed? Keep it on, or end it when it is over (everyone gets the all-clear).',
            'created_at' => $reminder['due'], 'href' => 'map_manager.php?tab=safety', 'unread' => true]);
    }
    return array_slice($items, 0, $limit);
}

/** The emergency reminder for this staff member (they can run emergencies and haven't pressed Keep it on this hour), or null. */
function admin_emergency_reminder(mysqli $conn, int $adminId): ?array
{
    if (!admin_can('emergency.control')) return null;
    $reminder = emergency_reminder($conn);
    if (!$reminder) return null;
    $stmt = $conn->prepare("SELECT 1 FROM admin_notification_dismissals WHERE admin_id = ? AND notification_type = 'emergency_reminder' AND entity_id = ?");
    $stmt->bind_param('ii', $adminId, $reminder['id']);
    $stmt->execute();
    $kept = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    return $kept ? null : $reminder;
}

/** The newest notifications for a portal user, in the same item shape. */
function user_notification_items(mysqli $conn, int $userId, int $limit = 12): array
{
    $items = [];
    foreach (user_recent_notifications($conn, $userId, $limit) as $row) {
        $icon = $row['category'] === 'announcement' ? 'announcement' : ($row['category'] === 'security' ? 'security' : ($row['tone'] === 'ok' ? 'ok' : 'info'));
        $items[] = ['group' => $row['category'], 'type' => 'user', 'id' => (int) $row['id'], 'icon' => $icon, 'tone' => $row['tone'],
            'title' => $row['title'], 'detail' => trim((string) $row['body']), 'created_at' => $row['created_at'],
            'href' => 'notification_open.php?id=' . (int) $row['id'], 'unread' => !$row['read_at'], 'category' => $row['category'], 'has_link' => !empty($row['link'])];
    }
    return $items;
}

/** HTML for the bell list. $portal is "admin" (dismissable) or "user" (mark read). */
function render_notification_items(array $items, string $portal): string
{
    if (!$items) {
        return '<div class="bell-empty"><span aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5"/></svg></span><strong>You\'re all caught up</strong><p>'
            . ($portal === 'admin' ? 'New reports, concerns, flagged scans and role requests will show up here.' : 'Campus alerts and updates about your account will show up here.') . '</p></div>';
    }
    $html = '';
    $section = null;
    foreach ($items as $item) {
        if ($portal === 'user') {
            $itemSection = $item['unread'] ? 'New' : 'Earlier';
            if ($itemSection !== $section) {
                $section = $itemSection;
                $html .= '<p class="bell-section">' . $section . '</p>';
            }
        }
        $detail = $item['detail'];
        if (mb_strlen($detail) > 140) $detail = mb_substr($detail, 0, 137) . '…';
        $html .= '<div class="bell-item tone-' . e($item['tone']) . ($item['unread'] ? ' is-unread' : '') . '" data-bell-item data-group="' . e($item['group']) . '" data-type="' . e($item['type']) . '" data-id="' . (int) $item['id'] . '">'
            . '<a class="bell-item-link" href="' . e($item['href']) . '">'
            . '<span class="bell-icon" aria-hidden="true"><svg viewBox="0 0 24 24">' . (BELL_ICONS[$item['icon']] ?? BELL_ICONS['info']) . '</svg></span>'
            . '<span class="bell-copy"><strong>' . e($item['title']) . '</strong>' . ($detail !== '' ? '<span class="bell-detail">' . e($detail) . '</span>' : '')
            . '<time datetime="' . e(date('c', strtotime($item['created_at']))) . '">' . e(time_ago($item['created_at'])) . '</time></span></a>';
        $close = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>';
        $html .= '<div class="bell-item-actions">';
        if ($portal === 'admin' && $item['type'] === 'emergency_reminder') {
            // Keep it on = dismiss until the next hour; End = Map Manager's emergency controls.
            $html .= '<button type="button" class="bell-item-action bell-keep" data-bell-dismiss title="Keep emergency mode on (reminds you again in an hour)">Keep it on</button>'
                . '<a class="bell-item-action bell-end" href="map_manager.php?tab=safety" title="End emergency mode">End</a>';
        } elseif ($portal === 'admin') {
            $html .= '<button type="button" class="bell-item-action" data-bell-dismiss aria-label="Dismiss" title="Dismiss">' . $close . '</button>';
        } else {
            if ($item['unread']) {
                $html .= '<button type="button" class="bell-item-action" data-bell-read aria-label="Mark as read" title="Mark as read"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg></button>';
            }
            $html .= '<button type="button" class="bell-item-action" data-bell-delete aria-label="Remove notification" title="Remove">' . $close . '</button>';
        }
        $html .= '</div></div>';
    }
    return $html;
}

/** The bell button and its (initially empty) panel. The list is loaded by assets/js/notification-bell.js on open. */
function render_bell(string $portal, int $count): string
{
    $isAdmin = $portal === 'admin';
    $badge = $count > 99 ? '99+' : (string) $count;
    $label = $isAdmin ? ($count ? "Notifications, {$count} need attention" : 'Notifications') : ($count ? "Notifications, {$count} unread" : 'Notifications');
    $filters = '';
    if ($isAdmin) {
        $filters = '<div class="bell-filters" role="group" aria-label="Filter notifications">';
        foreach (['all' => 'All', 'reports' => 'Reports', 'scans' => 'Flagged', 'roles' => 'Roles'] as $key => $text) {
            $filters .= '<button type="button" data-bell-filter="' . $key . '"' . ($key === 'all' ? ' class="is-active" aria-pressed="true"' : ' aria-pressed="false"') . '>' . $text . '<span data-bell-filter-count="' . $key . '"></span></button>';
        }
        $filters .= '</div>';
    }
    $skeleton = str_repeat('<div class="bell-skeleton"><span></span><div><i></i><i></i></div></div>', 3);
    return '<div class="bell" data-bell data-portal="' . $portal . '" data-panel-url="notification_panel.php" data-action-url="notification_action.php">'
        . '<button class="notification-bell" type="button" data-bell-trigger aria-expanded="false" aria-haspopup="dialog" aria-controls="bell-panel" aria-label="' . e($label) . '">'
        . '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>'
        . '<span class="notification-count" data-bell-badge' . ($count ? '' : ' hidden') . '>' . $badge . '</span></button>'
        . '<div class="bell-panel" id="bell-panel" role="dialog" aria-label="Notifications" data-bell-panel hidden>'
        . '<header class="bell-head"><div class="bell-title"><strong>Notifications</strong><span class="bell-chip" data-bell-chip' . ($count ? '' : ' hidden') . '>' . $badge . ($isAdmin ? '' : ' new') . '</span></div>'
        . ($isAdmin ? '' : '<button type="button" class="bell-text-button" data-bell-read-all' . ($count ? '' : ' hidden') . '>Mark all read</button>')
        // Admin: shown when something needs attention. User: shown once the list has notifications.
        . '<button type="button" class="bell-text-button' . ($isAdmin ? '' : ' bell-text-danger') . '" data-bell-clear' . ($count || !$isAdmin ? '' : ' hidden') . '>Clear all</button>'
        . '<button type="button" class="bell-close" data-bell-close aria-label="Close notifications"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>'
        . $filters
        . '<div class="bell-list" data-bell-list aria-live="polite" aria-busy="true">' . $skeleton . '</div>'
        . '<footer class="bell-foot"><a href="' . ($isAdmin ? 'security.php' : 'notifications.php') . '">' . ($isAdmin ? 'Open Security Logs' : 'View all notifications') . '</a></footer>'
        . '</div></div>';
}

/** True when the request came from the bell script and wants JSON instead of a redirect. */
function bell_wants_json(): bool
{
    return str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
}

/** Notes when notifications were first shown to their owner (the list or the bell), for Analytics' time to see. */
function notifications_mark_seen(mysqli $conn, int $userId, array $ids): void
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return;
    $conn->query('UPDATE user_notifications SET seen_at = CURRENT_TIMESTAMP WHERE user_id = ' . $userId . ' AND seen_at IS NULL AND id IN (' . implode(',', $ids) . ')');
}

/**
 * The popup that shows one notification in full (Notifications and Home): opened by assets/js/notice-dialog.js,
 * which also marks it read. $returnTo and $filter bring "Mark as unread" and "Remove" back to the same page.
 */
function user_notice_dialog(string $returnTo, string $filter = ''): string
{
    $hidden = static fn(string $action): string => '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="id" value="" data-dialog-id>'
        . '<input type="hidden" name="return_to" value="' . e($returnTo) . '"><input type="hidden" name="filter" value="' . e($filter) . '">';
    return '<dialog class="notice-dialog" id="notice-dialog" aria-labelledby="notice-dialog-title">'
        . '<div class="notice-dialog-head"><span class="notice-dialog-icon" data-dialog-icon></span>'
        . '<div class="notice-dialog-heading"><p class="notice-dialog-meta"><span class="notice-dialog-cat" data-dialog-category></span><time data-dialog-when></time></p><h2 id="notice-dialog-title" data-dialog-title></h2></div>'
        . '<button type="button" class="notice-dialog-close" data-dialog-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></div>'
        . '<div class="notice-dialog-body" data-dialog-body tabindex="-1" autofocus></div>'
        . '<div class="notice-dialog-foot">'
        . '<form method="post" action="notification_action.php" data-native>' . $hidden('mark_unread') . '<button type="submit" class="notice-dialog-quiet"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>Mark as unread</button></form>'
        . '<form method="post" action="notification_action.php" data-native>' . $hidden('delete') . '<button type="submit" class="notice-dialog-quiet is-danger"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>Remove</button></form>'
        . '<span class="notice-dialog-spacer"></span>'
        . '<a class="notice-dialog-primary" data-dialog-link hidden>View details<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>'
        . '<button type="button" class="notice-dialog-primary" data-dialog-close data-dialog-done>Done</button>'
        . '</div></dialog>';
}
