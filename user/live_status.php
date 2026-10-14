<?php
// Small, cheap status answer for assets/js/live-updates.js, polled while a user page is open.
// Each "version" changes when that kind of data changes, so the page knows what to refresh.
require_once __DIR__ . '/../includes/init.php';
require_user();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$userId = (int) current_user()['id'];

$stmt = $conn->prepare('SELECT COALESCE(MAX(id), 0) AS latest, COUNT(*) AS total, COALESCE(SUM(read_at IS NULL), 0) AS unread FROM user_notifications WHERE user_id = ?');
$stmt->bind_param('i', $userId);
$stmt->execute();
$notifications = $stmt->get_result()->fetch_assoc();
$stmt->close();

$stmt = $conn->prepare('SELECT COALESCE(MAX(id), 0) AS latest FROM rfid_scans WHERE user_id = ?');
$stmt->bind_param('i', $userId);
$stmt->execute();
$latestScan = (int) $stmt->get_result()->fetch_assoc()['latest'];
$stmt->close();

$map = $conn->query("SELECT
        (SELECT CONCAT(COUNT(*), '/', COALESCE(MAX(updated_at), '')) FROM campus_map_markers WHERE is_public = 1) AS markers,
        (SELECT CONCAT(COUNT(*), '/', COALESCE(MAX(id), 0)) FROM campus_hazard_zones) AS hazards,
        (SELECT COALESCE(MAX(updated_at), '') FROM campus_geofences) AS fence")->fetch_assoc();

$emergency = safety_emergency($conn);

echo json_encode([
    'unread' => (int) $notifications['unread'],
    'notificationsVersion' => $notifications['latest'] . '/' . $notifications['total'] . '/' . $notifications['unread'],
    'scansVersion' => (string) $latestScan,
    'mapVersion' => md5(implode('|', $map)),
    'hotlinesVersion' => hotlines_version($conn),
    'emergency' => [
        'active' => $emergency['active'],
        'message' => $emergency['active'] ? $emergency['message'] : '',
        'version' => $emergency['active'] ? md5($emergency['startedAt'] . '|' . $emergency['message'] . '|' . $emergency['presetName']) : 'off',
    ],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
