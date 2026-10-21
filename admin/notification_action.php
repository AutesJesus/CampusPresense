<?php
require_once __DIR__ . '/../includes/init.php';
require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}

$adminId = (int) current_admin()['id'];
$action = (string) ($_POST['action'] ?? '');
$returnTo = basename((string) ($_POST['return_to'] ?? 'dashboard.php'));
if (!preg_match('/^[a-z0-9_-]+\.php$/i', $returnTo)) {
    $returnTo = 'dashboard.php';
}

if ($action === 'clear_all') {
    db_begin($conn);
    try {
        $conn->query("INSERT IGNORE INTO admin_notification_dismissals (admin_id, notification_type, entity_id)
            SELECT {$adminId}, 'flagged_scan', id FROM rfid_scans WHERE result = 'flagged'");
        $conn->query("INSERT IGNORE INTO admin_notification_dismissals (admin_id, notification_type, entity_id)
            SELECT {$adminId}, 'campus_scan', id FROM rfid_scans WHERE result = 'recognized' AND direction IN ('entry', 'exit')");
        $conn->query("INSERT IGNORE INTO admin_notification_dismissals (admin_id, notification_type, entity_id)
            SELECT {$adminId}, 'role_request', id FROM users WHERE deleted_at IS NULL AND role_request_status = 'pending'");
        $conn->query("INSERT IGNORE INTO admin_notification_dismissals (admin_id, notification_type, entity_id)
            SELECT {$adminId}, 'user_report', id FROM security_reports WHERE status = 'open'");
        $conn->query("INSERT IGNORE INTO admin_notification_dismissals (admin_id, notification_type, entity_id)
            SELECT {$adminId}, 'support_ticket', id FROM support_tickets WHERE status = 'open'");
        if ($reminder = emergency_reminder($conn)) $conn->query("INSERT IGNORE INTO admin_notification_dismissals (admin_id, notification_type, entity_id) VALUES ({$adminId}, 'emergency_reminder', " . (int) $reminder['id'] . ')');
        db_commit($conn);
    } catch (Throwable $error) {
        db_rollback($conn);
        http_response_code(500);
        exit('Notifications could not be cleared. Please try again.');
    }
} elseif ($action === 'dismiss') {
    $type = (string) ($_POST['notification_type'] ?? '');
    $entityId = filter_var($_POST['entity_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $sources = [
        'flagged_scan' => ['rfid_scans', "result = 'flagged'"],
        'campus_scan' => ['rfid_scans', "result = 'recognized' AND direction IN ('entry', 'exit')"],
        'role_request' => ['users', "deleted_at IS NULL AND role_request_status = 'pending'"],
        'user_report' => ['security_reports', "status = 'open'"],
        'support_ticket' => ['support_tickets', "status = 'open'"],
    ];
    // "Keep it on": only this hour's reminder of the emergency that is on now.
    $reminder = $type === 'emergency_reminder' ? emergency_reminder($conn) : null;
    if ($reminder && $entityId === $reminder['id']) {
        $save = $conn->prepare("INSERT IGNORE INTO admin_notification_dismissals (admin_id, notification_type, entity_id) VALUES (?, 'emergency_reminder', ?)");
        $save->bind_param('ii', $adminId, $entityId);
        $save->execute();
        $save->close();
        admin_audit_log($conn, 'campus_emergency_kept', 'campus_emergency', 1, ['on_for' => emergency_duration_text($reminder['minutes'])]);
    }
    if ($entityId && isset($sources[$type])) {
        [$table, $condition] = $sources[$type];
        $exists = $conn->prepare("SELECT id FROM {$table} WHERE id = ? AND {$condition} LIMIT 1");
        $exists->bind_param('i', $entityId);
        $exists->execute();
        $active = $exists->get_result()->num_rows > 0;
        $exists->close();
        if ($active) {
            $save = $conn->prepare('INSERT IGNORE INTO admin_notification_dismissals (admin_id, notification_type, entity_id) VALUES (?, ?, ?)');
            $save->bind_param('isi', $adminId, $type, $entityId);
            $save->execute();
            $save->close();
        }
    }
}

if (bell_wants_json()) {
    header('Content-Type: application/json; charset=utf-8');
    $counts = admin_notification_counts($conn, $adminId);
    echo json_encode(['ok' => true, 'count' => $counts['total'], 'counts' => $counts]);
    exit;
}
header('Location: ' . $returnTo, true, 303);
exit;
