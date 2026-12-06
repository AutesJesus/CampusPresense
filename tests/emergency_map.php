<?php
// Checks the emergency map (safety places, danger areas, emergency mode) inside a rolled-back transaction.
// Usage: php tests/emergency_map.php            (runs every scenario in its own process)
//        php tests/emergency_map.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['add_marker', 'marker_validation', 'capacity_only_where_it_fits', 'edit_marker', 'move_marker', 'delete_marker', 'save_hazard', 'invalid_hazard_rejected', 'clear_hazard', 'emergency_start_notifies', 'emergency_alert_no_route_line', 'emergency_end', 'admin_page_renders', 'user_map_public_only', 'user_banner',
    'preset_save', 'preset_single_default', 'preset_apply', 'preset_start_default', 'preset_end_restores', 'preset_no_default', 'preset_edit_keeps_map', 'preset_delete', 'preset_quick_start_renders', 'preset_templates_fit', 'emergency_custom_audience', 'emergency_custom_empty_refused',
    'map_lock_toggle', 'map_lock_blocks_place_changes', 'map_lock_keeps_emergency_tools', 'map_lock_blocks_fence', 'map_lock_blocks_building_areas', 'map_lock_page_renders'];
$scenario = $argv[1] ?? null;

if ($scenario === null) {
    $failed = 0;
    foreach ($scenarios as $name) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($name) . ' 2>&1', $output, $code);
        $line = trim(implode(' ', $output));
        $passed = $code === 0 && str_starts_with($line, 'PASS');
        if (!$passed) $failed++;
        fwrite(STDOUT, ($passed ? '  ok   ' : '  FAIL ') . $name . ($passed ? '' : ' — ' . substr($line, 0, 400)) . "\n");
    }
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} emergency map check(s) failed.\n" : "All emergency map checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
// App code nests savepoints inside this instead of committing it (see db_begin()).
$GLOBALS['campus_db_outer_transaction'] = true;
$testPrefix = 'zzsafe' . bin2hex(random_bytes(3));
$testHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
$insertAdmin = $conn->prepare('INSERT INTO admins (username, password_hash, must_change_password) VALUES (?, ?, 0)');
$adminName = $testPrefix . '-admin';
$insertAdmin->bind_param('ss', $adminName, $testHash);
$insertAdmin->execute();
$_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => $adminName, 'must_change_password' => 0];
$conn->query('DELETE FROM campus_emergency_state');
map_lock_set($conn, false, '');

$square = ['type' => 'Polygon', 'coordinates' => [[[121.00, 14.60], [121.01, 14.60], [121.01, 14.61], [121.00, 14.61], [121.00, 14.60]]]];
$seedMarker = static function (string $type, string $name, int $public = 1, string $status = 'open') use ($conn): int {
    $stmt = $conn->prepare('INSERT INTO campus_map_markers (marker_type, name, status, lat, lng, is_public) VALUES (?, ?, ?, 14.605, 121.005, ?)');
    $stmt->bind_param('sssi', $type, $name, $status, $public);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$seedHazard = static function (string $name) use ($conn, $square): int {
    $json = json_encode($square);
    $stmt = $conn->prepare("INSERT INTO campus_hazard_zones (hazard_type, name, geometry_geojson) VALUES ('flood', ?, ?)");
    $stmt->bind_param('ss', $name, $json);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$fetchMarker = static fn(int $id): ?array => $conn->query('SELECT * FROM campus_map_markers WHERE id = ' . $id)->fetch_assoc() ?: null;
// Setups are tested against an otherwise empty map so real places and areas never mix in.
$clearMap = static function () use ($conn): void {
    $conn->query('DELETE FROM campus_map_markers');
    $conn->query('DELETE FROM campus_hazard_zones');
    $conn->query('DELETE FROM campus_emergency_presets');
};
$seedPreset = static function (string $name, array $snapshot, bool $default = false, string $message = 'Drill message') use ($conn): int {
    $json = json_encode($snapshot);
    $isDefault = $default ? 1 : 0;
    $stmt = $conn->prepare('INSERT INTO campus_emergency_presets (name, message, notify, is_default, snapshot_json) VALUES (?, ?, 0, ?, ?)');
    $stmt->bind_param('ssis', $name, $message, $isDefault, $json);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$hazardNames = static fn(): array => array_column($conn->query('SELECT name FROM campus_hazard_zones ORDER BY name')->fetch_all(MYSQLI_ASSOC), 'name');

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn): void {
    while (ob_get_level() > 0) $testHtml .= (string) ob_get_clean();
    try {
        [$passed, $message] = $testCheck();
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage()];
    }
    $lastError = error_get_last();
    if ($lastError && in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        [$passed, $message] = [false, 'Fatal: ' . $lastError['message'] . ' line ' . $lastError['line']];
    }
    $conn->rollback();
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

$json = static fn(): array => json_decode(trim($GLOBALS['testHtml']), true) ?: [];
$post = static function (array $fields): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $fields;
};
$page = 'admin/map_manager.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];

switch ($scenario) {
    case 'add_marker':
        $post(['action' => 'save_marker', 'marker_type' => 'assembly', 'name' => "{$testPrefix} Main field", 'status' => 'open', 'lat' => '14.6051', 'lng' => '121.0052', 'capacity' => '500', 'contact' => 'Guard house', 'description' => 'Enter via Gate 2', 'is_public' => '1']);
        $testCheck = static function () use ($json, $fetchMarker, $testPrefix): array {
            $reply = $json();
            $row = $fetchMarker((int) ($reply['marker']['id'] ?? 0));
            return [($reply['ok'] ?? false) === true && $row && $row['name'] === "{$testPrefix} Main field" && (int) $row['capacity'] === 500 && (int) $row['is_public'] === 1 && abs((float) $row['lat'] - 14.6051) < 1e-6,
                'a new assembly point is saved with its capacity, contact and position'];
        };
        break;
    case 'marker_validation':
        $post(['action' => 'save_marker', 'marker_type' => 'assembly', 'name' => '   ', 'status' => 'open', 'lat' => '14.6', 'lng' => '121']);
        $testCheck = static function () use ($json, $conn): array {
            $reply = $json();
            $bad = [safety_marker_input(['marker_type' => 'nope', 'name' => 'x', 'lat' => 1, 'lng' => 1])[1], safety_marker_input(['marker_type' => 'exit', 'name' => 'x', 'lat' => 95, 'lng' => 1])[1], safety_marker_input(['marker_type' => 'exit', 'name' => 'x', 'status' => 'gone', 'lat' => 1, 'lng' => 1])[1]];
            return [($reply['ok'] ?? true) === false && str_contains($reply['message'] ?? '', 'name') && !in_array(null, $bad, true) && http_response_code() === 422,
                'blank names, unknown types, unknown statuses and out-of-range positions are refused'];
        };
        break;
    case 'capacity_only_where_it_fits':
        $post(['action' => 'save_marker', 'marker_type' => 'fire', 'name' => "{$testPrefix} Extinguisher", 'status' => 'open', 'lat' => '14.6', 'lng' => '121', 'capacity' => '40']);
        $testCheck = static function () use ($json, $fetchMarker): array {
            $row = $fetchMarker((int) ($json()['marker']['id'] ?? 0));
            return [$row && $row['capacity'] === null && (int) $row['is_public'] === 0, 'fire equipment ignores capacity, and an unticked box keeps it staff-only'];
        };
        break;
    case 'edit_marker':
        $id = $seedMarker('shelter', "{$testPrefix} Gym");
        $post(['action' => 'save_marker', 'id' => (string) $id, 'marker_type' => 'shelter', 'name' => "{$testPrefix} Gym", 'status' => 'full', 'lat' => '14.605', 'lng' => '121.005', 'capacity' => '300', 'is_public' => '1']);
        $testCheck = static function () use ($fetchMarker, $id, $conn): array {
            $row = $fetchMarker($id);
            $count = (int) $conn->query("SELECT COUNT(*) AS c FROM campus_map_markers WHERE id = {$id}")->fetch_assoc()['c'];
            return [$row['status'] === 'full' && (int) $row['capacity'] === 300 && $count === 1, 'editing updates the same place instead of adding a copy'];
        };
        break;
    case 'move_marker':
        $id = $seedMarker('exit', "{$testPrefix} Gate 3");
        $post(['action' => 'move_marker', 'id' => (string) $id, 'lat' => '14.6077', 'lng' => '121.0088']);
        $testCheck = static function () use ($fetchMarker, $id): array {
            $row = $fetchMarker($id);
            return [abs((float) $row['lat'] - 14.6077) < 1e-6 && abs((float) $row['lng'] - 121.0088) < 1e-6, 'dragging a pin saves its new position'];
        };
        break;
    case 'delete_marker':
        $id = $seedMarker('first_aid', "{$testPrefix} Clinic");
        $post(['action' => 'delete_marker', 'id' => (string) $id]);
        $testCheck = static fn() => [$fetchMarker($id) === null && ($json()['ok'] ?? false) === true, 'a place can be deleted'];
        break;
    case 'save_hazard':
        $post(['action' => 'save_hazard', 'hazard_type' => 'flood', 'name' => "{$testPrefix} Flooded lot", 'note' => 'Use the north gate', 'geometry' => json_encode($square)]);
        $testCheck = static function () use ($json, $conn, $testPrefix): array {
            $reply = $json();
            $row = $conn->query("SELECT hazard_type, note FROM campus_hazard_zones WHERE name = '{$testPrefix} Flooded lot'")->fetch_assoc();
            return [($reply['hazard']['geometry']['type'] ?? '') === 'Polygon' && $row && $row['hazard_type'] === 'flood' && $row['note'] === 'Use the north gate', 'a danger area is saved with its outline and advice'];
        };
        break;
    case 'invalid_hazard_rejected':
        $open = $square; array_pop($open['coordinates'][0]);
        $post(['action' => 'save_hazard', 'hazard_type' => 'fire', 'name' => "{$testPrefix} Bad", 'geometry' => json_encode($open)]);
        $testCheck = static function () use ($json, $conn, $testPrefix): array {
            $count = (int) $conn->query("SELECT COUNT(*) AS c FROM campus_hazard_zones WHERE name = '{$testPrefix} Bad'")->fetch_assoc()['c'];
            return [($json()['ok'] ?? true) === false && $count === 0, 'an unclosed danger area outline is refused'];
        };
        break;
    case 'clear_hazard':
        $id = $seedHazard("{$testPrefix} Fire");
        $post(['action' => 'clear_hazard', 'id' => (string) $id]);
        $testCheck = static function () use ($conn, $id): array {
            return [$conn->query("SELECT id FROM campus_hazard_zones WHERE id = {$id}")->num_rows === 0, 'clearing removes the danger area'];
        };
        break;
    case 'emergency_start_notifies':
        $insertUser = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, receive_email_notifications) VALUES (?, ?, 'Safe', 'Tester', ?, '0000000000', 'Test Department', 0)");
        $username = $testPrefix . '-user';
        $email = $username . '@example.test';
        $insertUser->bind_param('sss', $username, $testHash, $email);
        $insertUser->execute();
        $userId = (int) $conn->insert_id;
        $clearMap();
        $seedMarker('assembly', "{$testPrefix} Field");
        $post(['action' => 'set_emergency', 'active' => '1', 'message' => 'Earthquake drill. Go to the main field.', 'notify' => '1']);
        $testCheck = static function () use ($json, $conn, $userId): array {
            $reply = $json();
            $state = safety_emergency($conn);
            $notice = $conn->query("SELECT title, tone, body FROM user_notifications WHERE user_id = {$userId}")->fetch_assoc();
            return [$state['active'] && $state['message'] === 'Earthquake drill. Go to the main field.' && $state['startedAt'] !== null && ($reply['notified'] ?? 0) >= 1 && $notice && str_contains($notice['title'], 'Emergency mode is on') && $notice['tone'] === 'danger'
                && str_contains($notice['body'], 'Open the Campus Map to see open assembly points'),
                'starting emergency mode saves the message and alerts users in the app'];
        };
        break;
    case 'emergency_alert_no_route_line':
        // Lockdown-style setup: every assembly point, shelter and exit closed. The alert must not send people to the map.
        $clearMap();
        $seedMarker('assembly', "{$testPrefix} Field", 1, 'closed');
        $seedMarker('shelter', "{$testPrefix} Hall", 1, 'closed');
        $seedMarker('exit', "{$testPrefix} Gate", 1, 'closed');
        $seedMarker('utility', "{$testPrefix} Shutoff", 0, 'open');
        $insertUser = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, receive_email_notifications) VALUES (?, ?, 'Safe', 'Tester', ?, '0000000000', 'Test Department', 0)");
        $username = $testPrefix . '-lock';
        $email = $username . '@example.test';
        $insertUser->bind_param('sss', $username, $testHash, $email);
        $insertUser->execute();
        $userId = (int) $conn->insert_id;
        $post(['action' => 'set_emergency', 'active' => '1', 'message' => 'LOCKDOWN: Stay where you are.', 'notify' => '1']);
        $testCheck = static function () use ($conn, $userId): array {
            $closedBody = (string) ($conn->query("SELECT body FROM user_notifications WHERE user_id = {$userId}")->fetch_assoc()['body'] ?? '');
            $conn->query("UPDATE campus_map_markers SET status = 'open' WHERE marker_type = 'exit'");
            $openNow = safety_has_open_safe_place($conn);
            return [str_contains($closedBody, 'LOCKDOWN: Stay where you are.') && !str_contains($closedBody, 'Open the Campus Map') && $openNow,
                'with every safe place closed the alert is the message alone; an open exit counts as somewhere to go'];
        };
        break;
    case 'emergency_custom_audience':
        // The alert goes only to the people picked beside the Emergency button; the emergency itself is campus-wide.
        $makeUser = static function (string $suffix) use ($conn, $testPrefix, $testHash): int {
            $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, receive_email_notifications) VALUES (?, ?, 'Safe', ?, ?, '', 'Test Department', 0)");
            $username = "{$testPrefix}-{$suffix}"; $email = "{$username}@example.test";
            $stmt->bind_param('ssss', $username, $testHash, $suffix, $email);
            $stmt->execute();
            return (int) $conn->insert_id;
        };
        $chosen = $makeUser('chosen'); $other = $makeUser('other');
        $post(['action' => 'set_emergency', 'active' => '1', 'message' => 'Fire in the IT Building.', 'notify' => '1', 'audience' => json_encode(['scope' => 'custom', 'mode' => 'people', 'people' => [$chosen]])]);
        $testCheck = static function () use ($json, $conn, $chosen, $other): array {
            $reply = $json();
            $got = static fn(int $id): int => (int) $conn->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = {$id} AND title LIKE '%Emergency mode is on%'")->fetch_row()[0];
            return [safety_emergency($conn)['active'] && ($reply['notified'] ?? 0) === 1 && $got($chosen) === 1 && $got($other) === 0,
                'with a custom audience, only the picked person gets the emergency alert (the emergency is still on for everyone)'];
        };
        break;
    case 'emergency_custom_empty_refused':
        // "Pick people" with nobody picked: refused, and the emergency doesn't start.
        $post(['action' => 'set_emergency', 'active' => '1', 'message' => 'Drill', 'notify' => '1', 'audience' => json_encode(['scope' => 'custom', 'mode' => 'people', 'people' => []])]);
        $testCheck = static function () use ($json, $conn): array {
            return [http_response_code() === 422 && !safety_emergency($conn)['active'] && str_contains($json()['message'] ?? '', 'Pick at least one person'),
                'a custom audience with nobody picked is refused before the emergency starts'];
        };
        break;
    case 'emergency_end':
        $conn->query("INSERT INTO campus_emergency_state (id, is_active, message, started_at) VALUES (1, 1, 'Fire drill', NOW())");
        $post(['action' => 'set_emergency', 'active' => '0']);
        $testCheck = static function () use ($conn): array {
            $state = safety_emergency($conn);
            return [!$state['active'] && $state['startedAt'] === null, 'ending emergency mode turns it off'];
        };
        break;
    case 'map_lock_toggle':
        $post(['action' => 'set_map_lock', 'locked' => '1']);
        $testCheck = static function () use ($json, $conn, $adminName): array {
            $reply = $json();
            $state = map_lock_state($conn);
            map_lock_set($conn, false, '');
            return [($reply['ok'] ?? false) === true && ($reply['lock']['by'] ?? '') === $adminName && $state && $state['by'] === $adminName && map_lock_state($conn) === null,
                'the Lock button locks the map (remembering who) and it can be unlocked again'];
        };
        break;
    case 'map_lock_blocks_place_changes':
        $id = $seedMarker('exit', "{$testPrefix} Gate 4");
        map_lock_set($conn, true, $adminName);
        $post(['action' => 'move_marker', 'id' => (string) $id, 'lat' => '14.6077', 'lng' => '121.0088']);
        $testCheck = static function () use ($json, $fetchMarker, $id, $conn): array {
            $reply = $json();
            $row = $fetchMarker($id);
            $refused = array_map(static fn($a) => in_array($a, MAP_LOCKED_ACTIONS, true), ['save_marker', 'delete_marker', 'save_osm_data', 'save_preset', 'delete_preset']);
            return [http_response_code() === 423 && ($reply['locked'] ?? false) === true && str_contains($reply['message'] ?? '', 'locked') && abs((float) $row['lat'] - 14.605) < 1e-6 && !in_array(false, $refused, true),
                'while locked, dragging a place is refused and it stays where it was (adding, editing and deleting places, buildings & roads and saved setups are refused too)'];
        };
        break;
    case 'map_lock_keeps_emergency_tools':
        map_lock_set($conn, true, $adminName);
        $post(['action' => 'save_hazard', 'hazard_type' => 'flood', 'name' => "{$testPrefix} Flooded gate", 'note' => '', 'geometry' => json_encode($square)]);
        $testCheck = static function () use ($json, $conn, $testPrefix): array {
            $row = $conn->query("SELECT id FROM campus_hazard_zones WHERE name = '{$testPrefix} Flooded gate'")->fetch_assoc();
            return [($json()['ok'] ?? false) === true && $row && !in_array('set_emergency', MAP_LOCKED_ACTIONS, true) && !in_array('start_preset', MAP_LOCKED_ACTIONS, true) && !in_array('apply_preset', MAP_LOCKED_ACTIONS, true),
                'while locked, danger areas can still be marked, and emergency mode and saved setups can still be started'];
        };
        break;
    case 'map_lock_blocks_fence':
        map_lock_set($conn, true, $adminName);
        $before = $conn->query('SELECT COUNT(*) AS n FROM campus_geofences')->fetch_assoc()['n'];
        $post(['action' => 'delete_fence']);
        $testCheck = static function () use ($conn, $before): array {
            $after = $conn->query('SELECT COUNT(*) AS n FROM campus_geofences')->fetch_assoc()['n'];
            return [$after === $before && str_contains($_SESSION['flash']['error'] ?? '', 'locked'), 'while locked, the campus fence can\'t be removed (or saved)'];
        };
        break;
    case 'map_lock_blocks_building_areas':
        map_lock_set($conn, true, $adminName);
        $page = 'admin/occupancy.php';
        $before = (int) $conn->query('SELECT COUNT(*) AS n FROM campus_buildings')->fetch_assoc()['n'];
        $post(['action' => 'save_building', 'name' => "{$testPrefix} Hall", 'capacity' => '40', 'polygon' => json_encode($square)]);
        $testCheck = static function () use ($json, $conn, $before): array {
            $after = (int) $conn->query('SELECT COUNT(*) AS n FROM campus_buildings')->fetch_assoc()['n'];
            return [http_response_code() === 423 && str_contains($json()['message'] ?? '', 'locked') && $after === $before, 'while locked, Occupancy\'s building areas can\'t be added or changed'];
        };
        break;
    case 'map_lock_page_renders':
        map_lock_set($conn, true, $adminName);
        $testCheck = static function (): array {
            $html = $GLOBALS['testHtml'];
            return [(bool) preg_match('/class="mm-lock is-locked" id="map-lock" aria-pressed="true"/', $html) && str_contains($html, 'id="map-lock-label">Locked<') && str_contains($html, 'draggable: !mapLock'),
                'the Lock button at the top shows the map as locked'];
        };
        break;
    case 'admin_page_renders':
        $seedMarker('assembly', "{$testPrefix} Field");
        $seedHazard("{$testPrefix} Debris");
        $_GET = ['tab' => 'safety'];
        $testCheck = static function (): array {
            $html = $GLOBALS['testHtml'];
            return [str_contains($html, 'data-place-type="assembly"') && str_contains($html, 'id="draw-hazard"') && str_contains($html, 'id="emergency-start"') && str_contains($html, 'id="marker-dialog"')
                && str_contains($html, 'Debris') && preg_match('/id="geo-panel-safety"[^>]*role="tabpanel"[^>]*>/', $html) && !preg_match('/id="geo-panel-safety"[^>]*hidden/', $html) && str_contains($html, 'id="edit-fence"'),
                'Map Manager renders the emergency map tab with places, danger areas and emergency mode'];
        };
        break;
    case 'preset_save':
        $clearMap();
        $gate = $seedMarker('exit', "{$testPrefix} Gate 3", 1, 'closed');
        $seedMarker('assembly', "{$testPrefix} Field");
        $seedHazard("{$testPrefix} Old building");
        $post(['action' => 'save_preset', 'name' => 'Earthquake', 'message' => 'Drop, cover, hold.', 'notify' => '1', 'make_default' => '1']);
        $testCheck = static function () use ($json, $gate, $testPrefix): array {
            $reply = $json();
            $preset = $reply['presets'][0] ?? [];
            $closed = array_values(array_filter($preset['snapshot']['statuses'] ?? [], static fn($entry) => $entry['status'] === 'closed'));
            return [($preset['name'] ?? '') === 'Earthquake' && $preset['isDefault'] && $preset['notify'] && count($closed) === 1 && $closed[0]['id'] === $gate
                && ($preset['snapshot']['hazards'][0]['name'] ?? '') === "{$testPrefix} Old building" && ($preset['snapshot']['hazards'][0]['geometry']['type'] ?? '') === 'Polygon',
                'saving a setup records every place status and danger area on the map now'];
        };
        break;
    case 'preset_single_default':
        $clearMap();
        $first = $seedPreset('Fire', ['statuses' => [], 'hazards' => []], true);
        $second = $seedPreset('Typhoon', ['statuses' => [], 'hazards' => []]);
        $post(['action' => 'default_preset', 'id' => (string) $second, 'make_default' => '1']);
        $testCheck = static function () use ($conn, $second): array {
            $defaults = array_column($conn->query('SELECT id FROM campus_emergency_presets WHERE is_default = 1')->fetch_all(MYSQLI_ASSOC), 'id');
            return [$defaults === [(string) $second], 'only one setup can be the default'];
        };
        break;
    case 'preset_apply':
        $clearMap();
        $gate = $seedMarker('exit', "{$testPrefix} Gate 3");
        $gym = $seedMarker('shelter', "{$testPrefix} Gym");
        $seedHazard("{$testPrefix} Leftover area");
        $presetId = $seedPreset('Flood', ['statuses' => [['id' => $gate, 'status' => 'closed'], ['id' => $gym, 'status' => 'full']], 'hazards' => [['type' => 'flood', 'name' => "{$testPrefix} Flooded road", 'note' => '', 'geometry' => $square]]]);
        $post(['action' => 'apply_preset', 'id' => (string) $presetId]);
        $testCheck = static function () use ($fetchMarker, $gate, $gym, $hazardNames, $testPrefix, $conn): array {
            return [$fetchMarker($gate)['status'] === 'closed' && $fetchMarker($gym)['status'] === 'full' && $hazardNames() === ["{$testPrefix} Flooded road"] && !safety_emergency($conn)['active'],
                'showing a setup on the map sets statuses and replaces danger areas without starting emergency mode'];
        };
        break;
    case 'preset_start_default':
        $clearMap();
        $gate = $seedMarker('exit', "{$testPrefix} Gate 3");
        $seedPreset('Other', ['statuses' => [], 'hazards' => []]);
        $seedPreset('Earthquake', ['statuses' => [['id' => $gate, 'status' => 'closed']], 'hazards' => [['type' => 'structural', 'name' => "{$testPrefix} Cracked wall", 'note' => '', 'geometry' => $square]]], true, 'Earthquake drill message');
        $post(['action' => 'start_preset', 'use_default' => '1']);
        $testCheck = static function () use ($json, $conn, $fetchMarker, $gate, $hazardNames, $testPrefix): array {
            $state = safety_emergency($conn);
            return [($json()['ok'] ?? false) && $state['active'] && $state['presetName'] === 'Earthquake' && $state['message'] === 'Earthquake drill message' && $state['canRestore']
                && $fetchMarker($gate)['status'] === 'closed' && $hazardNames() === ["{$testPrefix} Cracked wall"],
                'the one-click start applies the default setup and turns emergency mode on'];
        };
        break;
    case 'preset_end_restores':
        $clearMap();
        $gate = $seedMarker('exit', "{$testPrefix} Gate 3");
        $seedHazard("{$testPrefix} Normal-day area");
        $presetId = $seedPreset('Fire', ['statuses' => [['id' => $gate, 'status' => 'closed']], 'hazards' => [['type' => 'fire', 'name' => "{$testPrefix} Burning lab", 'note' => '', 'geometry' => $square]]]);
        // Start through the page code, then end it in the same request flow.
        $before = safety_snapshot($conn);
        safety_apply_snapshot($conn, safety_preset($conn, $presetId)['snapshot'], $_SESSION['admin']['id']);
        safety_set_emergency($conn, $_SESSION['admin']['id'], true, 'Fire drill', false, 'Fire', $before);
        $post(['action' => 'set_emergency', 'active' => '0', 'restore' => '1']);
        $testCheck = static function () use ($json, $conn, $fetchMarker, $gate, $hazardNames, $testPrefix): array {
            $state = safety_emergency($conn);
            return [($json()['restored'] ?? false) === true && !$state['active'] && !$state['canRestore'] && $fetchMarker($gate)['status'] === 'open' && $hazardNames() === ["{$testPrefix} Normal-day area"],
                'ending emergency mode can put places and danger areas back to how they were'];
        };
        break;
    case 'preset_no_default':
        $clearMap();
        $seedPreset('Fire', ['statuses' => [], 'hazards' => []]);
        $post(['action' => 'start_preset', 'use_default' => '1']);
        $testCheck = static fn() => [($json()['ok'] ?? true) === false && str_contains($json()['message'] ?? '', 'no default') && !safety_emergency($conn)['active'], 'the one-click start refuses when no default setup exists'];
        break;
    case 'preset_edit_keeps_map':
        $clearMap();
        $gate = $seedMarker('exit', "{$testPrefix} Gate 3", 1, 'open');
        $presetId = $seedPreset('Fire', ['statuses' => [['id' => $gate, 'status' => 'closed']], 'hazards' => []], true);
        $post(['action' => 'save_preset', 'id' => (string) $presetId, 'name' => 'Fire (main building)', 'message' => 'New message', 'notify' => '1']);
        $testCheck = static function () use ($conn, $presetId): array {
            $preset = safety_preset($conn, $presetId);
            return [$preset['name'] === 'Fire (main building)' && $preset['message'] === 'New message' && $preset['snapshot']['statuses'][0]['status'] === 'closed' && !$preset['isDefault'],
                'editing a setup keeps its saved map unless replaced, and unticking default removes it'];
        };
        break;
    case 'preset_delete':
        $clearMap();
        $presetId = $seedPreset('Lockdown', ['statuses' => [], 'hazards' => []]);
        $post(['action' => 'delete_preset', 'id' => (string) $presetId]);
        $testCheck = static fn() => [safety_preset($conn, $presetId) === null && ($json()['presets'] ?? null) === [], 'a saved setup can be deleted'];
        break;
    case 'preset_templates_fit':
        $clearMap();
        $_GET = ['tab' => 'safety'];
        $testCheck = static function (): array {
            $html = $GLOBALS['testHtml'];
            $ok = count(SAFETY_PRESET_TEMPLATES) === 7;
            foreach (SAFETY_PRESET_TEMPLATES as $name => $message) {
                $ok = $ok && mb_strlen($message) <= 255 && safety_text($message, 255) === $message && str_contains($html, 'data-template="' . $name . '"');
            }
            return [$ok, 'every ready-made setup message fits the 255-character limit and has its quick-name button'];
        };
        break;
    case 'preset_quick_start_renders':
        $clearMap();
        $quakeId = $seedPreset('Earthquake', ['statuses' => [], 'hazards' => []], true);
        $floodId = $seedPreset('Flood', ['statuses' => [], 'hazards' => []]);
        $lockId = $seedPreset('Lockdown', ['statuses' => [], 'hazards' => []]);
        $_GET = ['tab' => 'safety'];
        $testCheck = static function () use ($quakeId, $floodId, $lockId): array {
            $html = $GLOBALS['testHtml'];
            $everySetup = true;
            foreach ([$quakeId, $floodId, $lockId] as $presetId) $everySetup = $everySetup && str_contains($html, 'data-quick-preset="' . $presetId . '"');
            return [$everySetup && str_contains($html, 'Start emergency: Earthquake') && str_contains($html, 'Start emergency: Flood') && str_contains($html, 'Start emergency: Lockdown')
                && strpos($html, 'data-quick-preset="' . $quakeId . '"') < strpos($html, 'data-quick-preset="' . $floodId . '"')
                && substr_count($html, 'Default (red button) · Shows the banner') === 1
                && preg_match('/id="emergency-no-default"[^>]*hidden/', $html) && str_contains($html, 'id="preset-save-dialog"') && str_contains($html, 'id="panic-button"'),
                'the emergency card offers a start button for every saved setup, the default first and marked'];
        };
        break;
    case 'user_map_public_only':
    case 'user_banner':
        $insertUser = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES (?, ?, 'Safe', 'Viewer', ?, '0000000000', 'Test Department')");
        $username = $testPrefix . '-viewer';
        $email = $username . '@example.test';
        $insertUser->bind_param('sss', $username, $testHash, $email);
        $insertUser->execute();
        $_SESSION['user'] = ['id' => (int) $conn->insert_id, 'username' => $username, 'first_name' => 'Safe', 'last_name' => 'Viewer'];
        unset($_SESSION['admin']);
        if ($scenario === 'user_map_public_only') {
            $page = 'user/campus_map.php';
            $seedMarker('assembly', "{$testPrefix} Public field");
            $seedMarker('utility', "{$testPrefix} Main breaker", 0);
            $seedHazard("{$testPrefix} Flooded road");
            $testCheck = static function () use ($testPrefix): array {
                $html = $GLOBALS['testHtml'];
                return [str_contains($html, "{$testPrefix} Public field") && !str_contains($html, "{$testPrefix} Main breaker") && str_contains($html, 'Areas to avoid') && str_contains($html, "{$testPrefix} Flooded road"),
                    'users see public places and danger areas but not staff-only places'];
            };
        } else {
            $page = 'user/dashboard.php';
            $conn->query("INSERT INTO campus_emergency_state (id, is_active, message, started_at) VALUES (1, 1, 'Typhoon signal 3. Stay indoors.', NOW())");
            $testCheck = static function (): array {
                $html = $GLOBALS['testHtml'];
                return [str_contains($html, 'class="emergency-banner"') && str_contains($html, 'Typhoon signal 3. Stay indoors.') && str_contains($html, 'href="campus_map.php?route=1">Route to safety') && !str_contains($html, 'data-my-location'), 'every user page shows the emergency banner with Route to safety (the map, not an outside maps app)'];
            };
        }
        break;
}

$_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
ob_start();
require __DIR__ . '/../' . $page;
