<?php
// Bell data for the user portal: the unread count, plus the list HTML when the bell is opened.
require_once __DIR__ . '/../includes/init.php';
require_user();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$userId = (int) current_user()['id'];
$response = ['count' => user_unread_notification_count($conn, $userId)];
if (($_GET['count_only'] ?? '') !== '1') {
    $shown = user_notification_items($conn, $userId, 12);
    notifications_mark_seen($conn, $userId, array_column($shown, 'id')); // the bell was opened: these are "seen"
    $response['html'] = render_notification_items($shown, 'user');
}
echo json_encode($response, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
