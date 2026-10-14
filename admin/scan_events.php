<?php
require_once __DIR__ . '/../includes/init.php';
require_admin();
require_permission(['scanner.use', 'scans.view'], true);
session_write_close();

ignore_user_abort(true);
set_time_limit(30);
header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('X-Accel-Buffering: no');
header('Connection: keep-alive');
while (ob_get_level() > 0) ob_end_flush();

$lastEventId = filter_var($_SERVER['HTTP_LAST_EVENT_ID'] ?? ($_GET['after_id'] ?? 0), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
$lastEventId = $lastEventId === false ? 0 : (int) $lastEventId;
if ($lastEventId === 0) {
    $lastEventId = (int) ($conn->query('SELECT COALESCE(MAX(id), 0) AS latest_id FROM rfid_scans')->fetch_assoc()['latest_id'] ?? 0);
}

echo "retry: 3000\n\n";
@ob_flush();
flush();
$stopAt = time() + 25;
while (time() < $stopAt && !connection_aborted()) {
    $latestId = (int) ($conn->query('SELECT COALESCE(MAX(id), 0) AS latest_id FROM rfid_scans')->fetch_assoc()['latest_id'] ?? $lastEventId);
    if ($latestId > $lastEventId) {
        $lastEventId = $latestId;
        echo 'id: ' . $lastEventId . "\n";
        echo "event: scan\n";
        echo 'data: ' . json_encode(['latest_id' => $lastEventId]) . "\n\n";
        @ob_flush();
        flush();
    } else {
        echo ": keep-alive\n\n";
        @ob_flush();
        flush();
    }
    sleep(2);
}
