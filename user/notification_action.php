<?php
require_once __DIR__ . '/../includes/init.php';
require_user();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}

$userId = (int) current_user()['id'];
$action = (string) ($_POST['action'] ?? '');
$notificationId = (int) (filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: 0);
$returnTo = basename((string) ($_POST['return_to'] ?? 'notifications.php'));
if (!preg_match('/^[a-z0-9_-]+\.php$/i', $returnTo)) $returnTo = 'notifications.php';
$filter = (string) ($_POST['filter'] ?? '');
if ($returnTo === 'notifications.php' && in_array($filter, ['unread', 'announcement', 'report', 'security', 'account'], true)) {
    $returnTo .= '?filter=' . $filter;
}

$statements = [
    'mark_all_read' => ['UPDATE user_notifications SET read_at = CURRENT_TIMESTAMP WHERE user_id = ? AND read_at IS NULL', false],
    // Clicking one notification (page or bell) opens it: that is "opened" for Analytics (and "seen", if not already).
    'mark_read' => ['UPDATE user_notifications SET read_at = COALESCE(read_at, CURRENT_TIMESTAMP), opened_at = COALESCE(opened_at, CURRENT_TIMESTAMP), seen_at = COALESCE(seen_at, CURRENT_TIMESTAMP) WHERE user_id = ? AND id = ?', true],
    'mark_unread' => ['UPDATE user_notifications SET read_at = NULL WHERE user_id = ? AND id = ?', true],
    'delete' => ['DELETE FROM user_notifications WHERE user_id = ? AND id = ?', true],
    'clear_all' => ['DELETE FROM user_notifications WHERE user_id = ?', false],
];
if (isset($statements[$action]) && (!$statements[$action][1] || $notificationId > 0)) {
    [$sql, $needsId] = $statements[$action];
    $stmt = $conn->prepare($sql);
    if ($needsId) $stmt->bind_param('ii', $userId, $notificationId); else $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
    if (!bell_wants_json()) {
        if ($action === 'mark_all_read') flash('ok', 'All notifications marked as read.');
        if ($action === 'delete') flash('ok', 'Notification removed.');
        if ($action === 'clear_all') flash('ok', 'All notifications cleared.');
    }
}

if (bell_wants_json()) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'count' => user_unread_notification_count($conn, $userId)]);
    exit;
}
redirect($returnTo);
