<?php
/**
 * For the phone app (1.10+): the campus fence, the mapped buildings and the area grid, refreshed now and then while
 * signed in, so the phone's inside / outside, building and ~25 m area checks use the current map. Nothing is linked or
 * changed here (see presence_token.php for turning "Count me on campus" on). JSON.
 */
require_once __DIR__ . '/../includes/init.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
if (!current_user()) {
    http_response_code(401);
    echo json_encode(['ok' => false]);
    exit;
}
echo json_encode(['ok' => true, 'fence' => presence_fence($conn), 'buffer' => PRESENCE_FENCE_BUFFER_METRES, 'readingMaxAge' => PRESENCE_READING_MAX_AGE, 'buildings' => presence_buildings_for_phone($conn), 'grid' => presence_grid($conn)]);
