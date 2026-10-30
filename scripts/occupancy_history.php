<?php
/**
 * Saves the occupancy counts for the current slot (includes/occupancy_history.php). Command line only.
 * Web requests already do this, but a cron job keeps the history going when nobody opens the site, e.g. at night:
 *   every 5 minutes: php /path/to/CampusPresense_2.0/scripts/occupancy_history.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../includes/init.php';
$id = occupancy_history_tick($conn);
echo $id ? "Saved occupancy sample #{$id}.\n" : "Nothing to save yet (this slot is already saved).\n";
