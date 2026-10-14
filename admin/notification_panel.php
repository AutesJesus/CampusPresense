<?php
// Bell data for the admin portal: the unread count, plus the list HTML when the bell is opened.
require_once __DIR__ . '/../includes/init.php';
require_admin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$adminId = (int) current_admin()['id'];
$counts = admin_notification_counts($conn, $adminId);
$response = ['count' => $counts['total'], 'counts' => $counts];
if (($_GET['count_only'] ?? '') !== '1') {
    $response['html'] = render_notification_items(admin_notification_items($conn, $adminId, 20), 'admin');
}
echo json_encode($response, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
