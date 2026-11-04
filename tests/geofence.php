<?php
// Checks geofence math, validation and the Map Manager save handlers inside a rolled-back transaction.
// Usage: php tests/geofence.php            (runs every scenario in its own process)
//        php tests/geofence.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['point_in_polygon', 'shape_validation', 'campus_fence_lookup', 'save_fence', 'fence_change_keeps_details', 'same_fence_keeps_details', 'invalid_fence_rejected', 'save_details', 'page_renders'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} geofence check(s) failed.\n" : "All geofence checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/geofence.php';

$conn->begin_transaction();

// App code nests savepoints inside this instead of committing it (see db_begin()).

$GLOBALS['campus_db_outer_transaction'] = true;
$testHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
$adminName = 'zzgeo-' . bin2hex(random_bytes(3));
$insertAdmin = $conn->prepare('INSERT INTO admins (username, password_hash, must_change_password) VALUES (?, ?, 0)');
$insertAdmin->bind_param('ss', $adminName, $testHash);
$insertAdmin->execute();
$_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => $adminName, 'must_change_password' => 0];
$conn->query('DELETE FROM campus_geofences WHERE id = 1');

// A concave "L"-shaped campus around (lat 14.60, lng 121.00): the top-right corner is cut out.
$lShape = ['type' => 'Polygon', 'coordinates' => [[[121.00, 14.60], [121.02, 14.60], [121.02, 14.61], [121.01, 14.61], [121.01, 14.62], [121.00, 14.62], [121.00, 14.60]]]];
$square = ['type' => 'Polygon', 'coordinates' => [[[121.00, 14.60], [121.03, 14.60], [121.03, 14.63], [121.00, 14.63], [121.00, 14.60]]]];
$path = ['type' => 'LineString', 'coordinates' => [[121.001, 14.601], [121.005, 14.605]]];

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

$saved = static function () use ($conn): ?array {
    return $conn->query('SELECT boundary_geojson, pathway_geojson, osm_features_geojson, south_lat FROM campus_geofences WHERE id = 1')->fetch_assoc() ?: null;
};
$postFence = static function (?array $fence, ?array $pathway = null, ?array $area = null): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['action' => 'save_fence', 'boundary_geojson' => $fence ? json_encode($fence) : '', 'pathway_geojson' => $pathway ? json_encode($pathway) : '',
        'south_lat' => $area[0] ?? '', 'west_lng' => $area[1] ?? '', 'north_lat' => $area[2] ?? '', 'east_lng' => $area[3] ?? ''];
};
$seed = static function (array $fence, bool $withDetails) use ($conn): void {
    $fenceJson = json_encode($fence);
    $details = $withDetails ? json_encode(['type' => 'FeatureCollection', 'features' => []]) : null;
    $stmt = $conn->prepare('INSERT INTO campus_geofences (id, boundary_geojson, osm_features_geojson) VALUES (1, ?, ?)');
    $stmt->bind_param('ss', $fenceJson, $details);
    $stmt->execute();
};
$renderPage = false;
$_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/map_manager.php';
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];

switch ($scenario) {
    case 'point_in_polygon':
        $ring = $lShape['coordinates'][0];
        $checks = [
            geofence_point_in_ring(14.605, 121.005, $ring) === true,   // lower-left, inside
            geofence_point_in_ring(14.605, 121.015, $ring) === true,   // lower-right arm, inside
            geofence_point_in_ring(14.615, 121.005, $ring) === true,   // upper-left arm, inside
            geofence_point_in_ring(14.615, 121.015, $ring) === false,  // the cut-out corner, outside
            geofence_point_in_ring(14.590, 121.005, $ring) === false,  // south of campus
            geofence_point_in_ring(14.605, 121.030, $ring) === false,  // east of campus
        ];
        $testCheck = static fn() => [!in_array(false, $checks, true), 'inside/outside is correct for a concave (L-shaped) campus'];
        break;
    case 'shape_validation':
        $unclosed = $square; array_pop($unclosed['coordinates'][0]);
        $outOfRange = $square; $outOfRange['coordinates'][0][1] = [200, 14.6];
        $checks = [
            geofence_valid_polygon($square), geofence_valid_polygon($lShape),
            !geofence_valid_polygon($unclosed), !geofence_valid_polygon($outOfRange),
            !geofence_valid_polygon(['type' => 'Polygon', 'coordinates' => [[[1, 1], [2, 2], [1, 1]]]]),
            !geofence_valid_polygon($path), !geofence_valid_polygon(null),
            geofence_valid_linestring($path), !geofence_valid_linestring(['type' => 'LineString', 'coordinates' => [[121, 14]]]),
        ];
        $testCheck = static fn() => [!in_array(false, $checks, true), 'polygons must be closed, in range and have 3+ corners; paths need 2+ points'];
        break;
    case 'campus_fence_lookup':
        $before = point_in_campus_fence($conn, 14.605, 121.005);
        $seed($lShape, false);
        $inside = point_in_campus_fence($conn, 14.605, 121.005);
        $outside = point_in_campus_fence($conn, 14.615, 121.015);
        $testCheck = static fn() => [$before === null && $inside === true && $outside === false, 'point_in_campus_fence() is null without a fence, then true/false against the saved fence'];
        break;
    case 'save_fence':
        $renderPage = true;
        $postFence($square, $path, [14.59, 120.99, 14.64, 121.04]);
        $testCheck = static function () use ($saved, $square): array {
            $row = $saved();
            return [$row && json_decode($row['boundary_geojson'], true) == $square && $row['pathway_geojson'] !== null && (float) $row['south_lat'] === 14.59 && str_contains($_SESSION['flash']['ok'] ?? '', 'saved'), 'fence, path and map area are saved'];
        };
        break;
    case 'fence_change_keeps_details':
        $seed($square, true);
        $renderPage = true;
        $postFence($lShape);
        $testCheck = static function () use ($saved): array {
            $row = $saved();
            return [$row['osm_features_geojson'] !== null && str_contains($_SESSION['flash']['ok'] ?? '', 'stay until you load them again'), 'changing the fence keeps the old buildings/roads until they are loaded again'];
        };
        break;
    case 'same_fence_keeps_details':
        $seed($square, true);
        $renderPage = true;
        $postFence($square, $path);
        $testCheck = static function () use ($saved): array {
            $row = $saved();
            return [$row['osm_features_geojson'] !== null && $row['pathway_geojson'] !== null, 'saving with an unchanged fence keeps the saved buildings/roads'];
        };
        break;
    case 'invalid_fence_rejected':
        $renderPage = true;
        $bad = $square; array_pop($bad['coordinates'][0]);
        $postFence($bad);
        $testCheck = static fn() => [$saved() === null && str_contains($_SESSION['flash']['error'] ?? '', 'valid'), 'an unclosed fence is rejected and nothing is saved'];
        break;
    case 'save_details':
        $seed($square, false);
        $renderPage = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'save_osm_data', 'osm_features_geojson' => json_encode(['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'properties' => ['building' => 'yes'], 'geometry' => $square]]])];
        $testCheck = static function () use ($saved): array {
            $response = json_decode(trim($GLOBALS['testHtml']), true);
            $row = $saved();
            return [($response['ok'] ?? false) === true && $row['osm_features_geojson'] !== null, 'buildings/roads save returns JSON ok and stores the data'];
        };
        break;
    case 'page_renders':
        $seed($lShape, false);
        $renderPage = true;
        $testCheck = static fn() => [str_contains($GLOBALS['testHtml'], 'id="edit-fence"') && str_contains($GLOBALS['testHtml'], 'id="test-point"') && str_contains($GLOBALS['testHtml'], 'body.set(\'_csrf\'') && str_contains($GLOBALS['testHtml'], 'id="fence-form" data-native'), 'page renders editing, testing and the CSRF-protected details save'];
        break;
}

if ($renderPage) {
    ob_start();
    require __DIR__ . '/../admin/map_manager.php';
}
