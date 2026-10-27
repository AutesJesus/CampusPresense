<?php
// Marks a notification as read, then follows its link (or shows it on the Notifications page).
require_once __DIR__ . '/../includes/init.php';
require_user();

$userId = (int) current_user()['id'];
$notificationId = (int) (filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) ?: 0);
$stmt = $conn->prepare('SELECT id, link FROM user_notifications WHERE id = ? AND user_id = ? LIMIT 1');
$stmt->bind_param('ii', $notificationId, $userId);
$stmt->execute();
$notification = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$notification) redirect('notifications.php');

$markRead = $conn->prepare('UPDATE user_notifications SET read_at = COALESCE(read_at, CURRENT_TIMESTAMP), opened_at = COALESCE(opened_at, CURRENT_TIMESTAMP), seen_at = COALESCE(seen_at, CURRENT_TIMESTAMP) WHERE id = ? AND user_id = ?');
$markRead->bind_param('ii', $notificationId, $userId);
$markRead->execute();
$markRead->close();

redirect(notification_safe_link($notification['link'], $notificationId));
