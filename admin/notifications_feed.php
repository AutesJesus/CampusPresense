<?php
require_once __DIR__ . '/../includes/init.php';
require_admin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$afterId = filter_var($_GET['after_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
$afterId = $afterId === false ? 0 : (int) $afterId;
$adminId = (int) current_admin()['id'];
$maxStmt = $conn->prepare("SELECT COALESCE(MAX(id), ?) AS latest_id FROM rfid_scans WHERE source = 'card' AND id > ? AND result = 'recognized' AND direction IN ('entry', 'exit')");
$maxStmt->bind_param('ii', $afterId, $afterId);
$maxStmt->execute();
$latestId = (int) ($maxStmt->get_result()->fetch_assoc()['latest_id'] ?? $afterId);
$maxStmt->close();
$stmt = $conn->prepare("SELECT s.id, s.direction, s.scanned_at, s.reader_location, u.first_name, u.last_name
    FROM rfid_scans s JOIN users u ON u.id = s.user_id
    WHERE s.source = 'card' AND s.id > ? AND s.result = 'recognized' AND s.direction IN ('entry', 'exit')
      AND NOT EXISTS (SELECT 1 FROM admin_notification_dismissals d WHERE d.admin_id = ? AND d.notification_type = 'campus_scan' AND d.entity_id = s.id)
    ORDER BY s.id ASC LIMIT 30");
$stmt->bind_param('ii', $afterId, $adminId);
$stmt->execute();
$result = $stmt->get_result();
$items = [];
while ($scan = $result->fetch_assoc()) {
    $items[] = [
        'id' => (int) $scan['id'],
        'direction' => $scan['direction'],
        'name' => trim($scan['first_name'] . ' ' . $scan['last_name']),
        'location' => $scan['reader_location'] ?: 'Main Gate',
        'scanned_at' => $scan['scanned_at'],
    ];
}
$stmt->close();
echo json_encode(['items' => $items, 'latest_id' => $latestId], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
