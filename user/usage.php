<?php
// Records one use of a portal feature (hotline buttons, route to safety, test point) for Analytics.
// Sent by assets/js/usage.js with navigator.sendBeacon; only the events in ANALYTICS_EVENTS are accepted.
require_once __DIR__ . '/../includes/init.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !current_user()) {
    http_response_code(204);
    exit;
}
$event = (string) ($_POST['event'] ?? '');
// Buttons only: page opens are counted by the layout itself, so they can't be sent from here.
if (str_starts_with($event, 'view.') || !analytics_track($conn, $event, (int) current_user()['id'])) {
    http_response_code(400);
    exit;
}
http_response_code(204);
