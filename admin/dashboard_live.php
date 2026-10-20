<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/campus_alerts.php';
require_once __DIR__ . '/../includes/dashboard_analytics.php';
require_admin();
require_permission('dashboard.view', true);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$parseDate = static function ($value): ?DateTimeImmutable {
    if (!is_string($value)) return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d') !== $value) return null;
    return $date;
};
$today = new DateTimeImmutable('today');
$startDate = $parseDate($_GET['start_date'] ?? null) ?? $today->modify('-6 days');
$endDate = $parseDate($_GET['end_date'] ?? null) ?? $today;
if ($startDate > $endDate || $startDate->diff($endDate)->days > 30) {
    $startDate = $today->modify('-6 days');
    $endDate = $today;
}
$periodStart = $startDate->format('Y-m-d') . ' 00:00:00';
$periodEnd = $endDate->modify('+1 day')->format('Y-m-d') . ' 00:00:00';

$metricsQuery = $conn->prepare("SELECT COUNT(*) AS scans, COALESCE(SUM(result = 'recognized'), 0) AS recognized, COALESCE(SUM(result IN ('unrecognized', 'flagged')), 0) AS unrecognized, COALESCE(SUM(result = 'flagged'), 0) AS flagged, COUNT(DISTINCT user_id) AS unique_users FROM rfid_scans WHERE source = 'card' AND scanned_at >= ? AND scanned_at < ?");
$metricsQuery->bind_param('ss', $periodStart, $periodEnd);
$metricsQuery->execute();
$metrics = $metricsQuery->get_result()->fetch_assoc();
$metricsQuery->close();

$presence = campus_presence_counts($conn);
$insideCount = $presence['inside'];
$openReports = (int) $conn->query("SELECT COUNT(*) AS total FROM security_reports WHERE status = 'open'")->fetch_assoc()['total'];
$directionQuery = $conn->prepare("SELECT COALESCE(SUM(direction = 'entry'), 0) AS entries, COALESCE(SUM(direction = 'exit'), 0) AS exits FROM rfid_scans WHERE source = 'card' AND result = 'recognized' AND direction IN ('entry', 'exit') AND scanned_at >= ? AND scanned_at < ?");
$directionQuery->bind_param('ss', $periodStart, $periodEnd);
$directionQuery->execute();
$directions = $directionQuery->get_result()->fetch_assoc();
$directionQuery->close();

// The same feed as the page, with repeated taps folded into one row.
$recentScans = array_map(static fn(array $row): array => $row + ['reader_location' => $row['reader']], dashboard_feed($conn, 6));

echo json_encode([
    'metrics' => [
        'scans' => (int) $metrics['scans'],
        'recognized' => (int) $metrics['recognized'],
        'unrecognized' => (int) $metrics['unrecognized'],
        'flagged' => (int) $metrics['flagged'],
        'inside' => $insideCount,
        // Everyone else with an account (same "not deleted" rule as the dashboard's people count).
        'outside' => $presence['outside'],
        'students_inside' => $presence['studentsInside'],
        'staff_inside' => $presence['staffInside'],
        'students_outside' => $presence['studentsOutside'],
        'staff_outside' => $presence['staffOutside'],
        'reports' => $openReports,
        'unique' => (int) $metrics['unique_users'],
        'entries' => (int) $directions['entries'],
        'exits' => (int) $directions['exits'],
    ],
    'recent_scans' => $recentScans,
    'updated_at' => date('g:i A'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
