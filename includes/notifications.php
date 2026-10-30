<?php
// In-app notifications for the user portal (bell, sidebar count and Notifications page).

const NOTIFICATION_CATEGORIES = [
    'announcement' => 'Announcements',
    'report' => 'My reports',
    'security' => 'Security',
    'account' => 'Account',
];

function notify_user(mysqli $conn, int $userId, string $category, string $tone, string $title, ?string $body = null, ?string $link = null): int
{
    $stmt = $conn->prepare('INSERT INTO user_notifications (user_id, category, tone, title, body, link) VALUES (?, ?, ?, ?, ?, ?)');
    $title = mb_substr($title, 0, 200);
    $stmt->bind_param('isssss', $userId, $category, $tone, $title, $body, $link);
    $stmt->execute();
    $notificationId = (int) $conn->insert_id;
    $stmt->close();
    // Also as a push notification on the person's phone app (if they use it and allow push).
    if (function_exists('campus_push_users')) {
        campus_push_users($conn, [$userId], $title, (string) $body, notification_safe_link($link, $notificationId), $tone);
    }
    return $notificationId;
}

/** Tell a report's owner that an administrator closed or reopened it. */
function notify_report_status(mysqli $conn, int $reportId, string $newStatus): void
{
    $stmt = $conn->prepare('SELECT user_id, report_type FROM security_reports WHERE id = ?');
    $stmt->bind_param('i', $reportId);
    $stmt->execute();
    $report = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$report || empty($report['user_id'])) return;
    $isLost = $report['report_type'] === 'lost_id';
    $kind = $isLost ? 'missing ID report' : 'unauthorized scan report';
    $link = $isLost ? 'settings.php#missing-id-settings' : 'history.php';
    if ($newStatus === 'resolved') {
        notify_user($conn, (int) $report['user_id'], 'report', 'ok', 'Your ' . $kind . ' was resolved', 'Campus security reviewed report #' . $reportId . ' and marked it as resolved.', $link);
    } else {
        notify_user($conn, (int) $report['user_id'], 'report', 'warn', 'Your ' . $kind . ' was reopened', 'Campus security reopened report #' . $reportId . ' for further review.', $link);
    }
}

function user_unread_notification_count(mysqli $conn, int $userId): int
{
    $stmt = $conn->prepare('SELECT COUNT(*) AS total FROM user_notifications WHERE user_id = ? AND read_at IS NULL');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $total = (int) $stmt->get_result()->fetch_assoc()['total'];
    $stmt->close();
    return $total;
}

function user_recent_notifications(mysqli $conn, int $userId, int $limit = 8): array
{
    $stmt = $conn->prepare('SELECT id, category, tone, title, body, link, read_at, created_at FROM user_notifications WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT ?');
    $stmt->bind_param('ii', $userId, $limit);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Only allow links to pages inside the user portal, e.g. "settings.php#missing-id-settings". */
function notification_safe_link(?string $link, int $notificationId): string
{
    if (is_string($link) && preg_match('/^[a-z_]+\.php(\?[A-Za-z0-9_=&%-]*)?(#[A-Za-z0-9_-]+)?$/', $link)) return $link;
    return 'notifications.php#notification-' . $notificationId;
}

function notification_icon(string $category, string $tone): string
{
    if ($category === 'announcement') return $tone === 'danger' ? '‼' : ($tone === 'warn' ? '!' : 'i');
    if ($category === 'security') return '!';
    if ($category === 'report') return $tone === 'ok' ? '✓' : '↺';
    return $tone === 'ok' ? '✓' : '•';
}
