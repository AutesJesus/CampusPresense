<?php
// Checks Map Studio (admin/secret.php, includes/custom_map.php): the page opens only after unlocking Advanced
// database settings, saving needs the Admin permission but not a fresh unlock, maps are cleaned and checked
// (types, shapes, distance from campus, IDs, limits), two saves can't overwrite each other, and saves are audited.
// Also the testing view of who is inside / outside: unlock needed, the same rule as the dashboard, a reason for each
// person (gate scan, phone, old scan, no records), and opening it is audited.
// Rolled-back transaction.
// Usage: php tests/map_studio.php            (runs every scenario in its own process)
//        php tests/map_studio.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['page_needs_unlock', 'page_opens_when_unlocked', 'save_roundtrip', 'save_without_unlock', 'stale_save_refused', 'security_staff_refused',
    'bad_maps_refused', 'clean_drops_extras', 'renderer_types_match', 'people_needs_unlock', 'people_inside_outside_and_why'];
$scenario = $argv[1] ?? null;

if ($scenario === null) {
    $failed = 0;
    foreach ($scenarios as $name) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($name) . ' 2>&1', $output, $code);
        $line = trim(implode(' ', $output));
        $passed = $code === 0 && str_contains($line, 'PASS');
        if (!$passed) $failed++;
        fwrite(STDOUT, ($passed ? '  ok   ' : '  FAIL ') . $name . ($passed ? '' : ' — ' . substr($line, 0, 400)) . "\n");
    }
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} Map Studio check(s) failed.\n" : "All Map Studio checks passed.\n");
    exit($failed ? 1 : 0);
}
if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/custom_map.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzms' . bin2hex(random_bytes(3));

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn): void {
    while (ob_get_level() > 0) $testHtml .= (string) ob_get_clean();
    try {
        [$passed, $message] = $testCheck($testHtml);
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage() . ' line ' . $error->getLine()];
    }
    $lastError = error_get_last();
    if ($lastError && in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        [$passed, $message] = [false, 'Fatal: ' . $lastError['message'] . ' line ' . $lastError['line']];
    }
    $conn->rollback();
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . ($passed ? '' : ' — page: ' . substr(trim(strip_tags($testHtml)), 0, 200)) . "\n");
    exit($passed ? 0 : 1);
});

// A known square fence, so "near campus" is predictable.
$conn->query("INSERT INTO campus_geofences (id, boundary_geojson) VALUES (1, '{\"type\":\"Polygon\",\"coordinates\":[[[124.6040,11.0090],[124.6070,11.0090],[124.6070,11.0120],[124.6040,11.0120],[124.6040,11.0090]]]}')
    ON DUPLICATE KEY UPDATE boundary_geojson = VALUES(boundary_geojson)");
$conn->query('DELETE FROM custom_map');
$signInStaff = static function (string $role) use ($conn, $prefix): int {
    $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-{$role}', 'x', 0, '{$role}', 1)");
    $id = (int) $conn->insert_id;
    $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-{$role}", 'role' => $role];
    return $id;
};
$unlock = static function (int $adminId): void { $_SESSION['data_reset_unlock'] = ['admin' => $adminId, 'until' => time() + 300]; };
$square = static fn(float $lng, float $lat, float $size = 0.0002): array => ['type' => 'Polygon', 'coordinates' => [[[$lng, $lat], [$lng + $size, $lat], [$lng + $size, $lat + $size], [$lng, $lat + $size], [$lng, $lat]]]];
$goodMap = static fn() => ['layers' => [
    ['id' => 'campus', 'name' => 'Campus grounds', 'kind' => 'outdoor', 'minZoom' => 15, 'maxZoom' => 23, 'visible' => true, 'locked' => false, 'opacity' => 1, 'features' => [
        ['id' => 'f1', 'type' => 'building', 'name' => 'Main Building', 'geometry' => $square(124.605, 11.010)],
        ['id' => 'f2', 'type' => 'walkway', 'name' => '', 'geometry' => ['type' => 'LineString', 'coordinates' => [[124.6045, 11.0095], [124.6060, 11.0110]]]],
        ['id' => 'f3', 'type' => 'gate', 'name' => 'Main Gate', 'geometry' => ['type' => 'Point', 'coordinates' => [124.6041, 11.0091]]],
    ]],
    ['id' => 'main-f1', 'name' => 'Main Building · Floor 1', 'kind' => 'interior', 'building' => 'Main Building', 'floor' => 1, 'minZoom' => 19, 'maxZoom' => 23, 'features' => [
        ['id' => 'r1', 'type' => 'classroom', 'name' => 'Room 101', 'geometry' => $square(124.60502, 11.01002, 0.00005)],
        ['id' => 'w1', 'type' => 'wall', 'name' => '', 'geometry' => ['type' => 'LineString', 'coordinates' => [[124.60502, 11.01002], [124.60510, 11.01002]]]],
    ]],
]];
$post = static function (array $fields): void { $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $fields; };
$json = static fn(string $html): array => json_decode($html, true) ?: [];
$page = 'admin/secret.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];

switch ($scenario) {
    case 'page_needs_unlock':
        $signInStaff('admin');
        $testCheck = static fn(string $html) => [!str_contains($html, 'data-map-studio') && str_contains($_SESSION['flash']['error'] ?? '', 'Unlock Advanced database settings'),
            'Map Studio stays shut until Advanced database settings are unlocked'];
        break;
    case 'page_opens_when_unlocked':
        $unlock($signInStaff('admin'));
        $testCheck = static function (string $html): array {
            preg_match('#<script type="application/json" id="ms-config">(.*?)</script>#s', $html, $m);
            $config = json_decode($m[1] ?? '', true) ?: [];
            return [str_contains($html, 'data-map-studio') && count($config['fence'] ?? []) === 5 && isset($config['types']['room'], $config['types']['building'])
                && ($config['doc']['layers'][0]['id'] ?? '') === 'campus' && $config['version'] === 0 && str_contains($html, 'map-studio.js'),
                'unlocked, it opens with the fence, the feature types and a blank map to start on'];
        };
        break;
    case 'save_roundtrip':
        $adminId = $signInStaff('admin');
        $unlock($adminId);
        $post(['action' => 'save_map', 'version' => '0', 'doc' => json_encode($goodMap())]);
        $testCheck = static function (string $html) use ($json, $conn, $adminId): array {
            $result = $json($html);
            $saved = custom_map_load($conn);
            $audit = (int) $conn->query("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE admin_id = {$adminId} AND action = 'custom_map_saved'")->fetch_assoc()['n'];
            return [($result['ok'] ?? false) && $result['version'] === 1 && $saved['version'] === 1 && count($saved['doc']['layers']) === 2
                && $saved['doc']['layers'][1]['features'][0]['name'] === 'Room 101' && $saved['doc']['layers'][1]['floor'] === 1 && $audit === 1,
                'a good map saves as version 1 with its floors and names, and the save is in the audit log'];
        };
        break;
    case 'save_without_unlock':
        $signInStaff('admin');
        $post(['action' => 'save_map', 'version' => '0', 'doc' => json_encode($goodMap())]);
        $testCheck = static fn(string $html) => [($json($html)['ok'] ?? false) === true, 'saving still works after the 10-minute unlock runs out, so a long drawing session is not lost'];
        break;
    case 'stale_save_refused':
        $adminId = $signInStaff('admin');
        [$first] = custom_map_save($conn, $goodMap(), 0, $adminId);
        $post(['action' => 'save_map', 'version' => '0', 'doc' => json_encode(['layers' => []])]);
        $testCheck = static fn(string $html) => [$first === 1 && http_response_code() === 409 && str_contains($json($html)['message'] ?? '', 'Someone saved')
            && count(custom_map_load($conn)['doc']['layers']) === 2,
            'a save based on an older version is refused instead of overwriting the newer map'];
        break;
    case 'security_staff_refused':
        $signInStaff('security');
        $post(['action' => 'save_map', 'version' => '0', 'doc' => json_encode($goodMap())]);
        $testCheck = static fn(string $html) => [http_response_code() === 403 && ($json($html)['ok'] ?? true) === false && custom_map_load($conn)['version'] === 0,
            'staff without the Admin permission cannot save the map'];
        break;
    case 'bad_maps_refused':
        $page = null;
        $bounds = custom_map_bounds($conn);
        $cases = [];
        $map = $goodMap(); $map['layers'][0]['features'][0]['type'] = 'spaceship'; $cases['unknown type'] = $map;
        $map = $goodMap(); $map['layers'][0]['features'][0]['geometry'] = $square(120.0, 14.5); $cases['far from campus'] = $map;
        $map = $goodMap(); $map['layers'][0]['features'][0]['geometry'] = ['type' => 'LineString', 'coordinates' => [[124.605, 11.01], [124.6051, 11.01]]]; $cases['wrong shape for type'] = $map;
        $map = $goodMap(); $map['layers'][0]['features'][0]['geometry']['coordinates'][0] = [[124.605, 11.01], [124.6051, 11.01]]; $cases['too few corners'] = $map;
        $map = $goodMap(); $map['layers'][0]['features'][1]['id'] = 'f1'; $cases['duplicate shape id'] = $map;
        $map = $goodMap(); $map['layers'][1]['id'] = 'campus'; $cases['duplicate layer id'] = $map;
        $map = $goodMap(); $map['layers'][0]['id'] = '<script>'; $cases['bad layer id'] = $map;
        $map = $goodMap(); $map['layers'][0]['features'][2]['geometry']['coordinates'] = ['x', 'y']; $cases['not numbers'] = $map;
        $cases['not a map'] = 'hello';
        $refused = [];
        foreach ($cases as $label => $doc) if (custom_map_clean($doc, $bounds)[0] === null) $refused[] = $label;
        $testCheck = static fn() => [count($refused) === count($cases), 'refused: ' . implode(', ', $refused) . ' (of ' . count($cases) . ')'];
        break;
    case 'clean_drops_extras':
        $page = null;
        $map = $goodMap();
        $map['layers'][0]['minZoom'] = 2;
        $map['layers'][0]['maxZoom'] = 99;
        $map['layers'][0]['evil'] = '<script>';
        $map['layers'][0]['features'][0]['style'] = ['fill' => 'red;background:url(x)', 'stroke' => '#AABBCC', 'opacity' => 7, 'onclick' => 'x'];
        $map['layers'][0]['features'][0]['name'] = str_repeat('A', 300);
        $map['layers'][1]['floor'] = 999;
        $map['layers'][0]['features'][1]['geometry']['coordinates'][0] = [124.604512345678912, 11.0095];
        [$clean] = custom_map_clean($map, custom_map_bounds($conn));
        $feature = $clean['layers'][0]['features'][0];
        $testCheck = static fn() => [$clean['layers'][0]['minZoom'] === CUSTOM_MAP_MIN_ZOOM && $clean['layers'][0]['maxZoom'] === CUSTOM_MAP_MAX_ZOOM && !isset($clean['layers'][0]['evil'])
            && $feature['style'] === ['stroke' => '#aabbcc', 'opacity' => 1.0] && mb_strlen($feature['name']) === 80 && $clean['layers'][1]['floor'] === 60
            && $clean['layers'][0]['features'][1]['geometry']['coordinates'][0][0] === 124.60451235,
            'unknown fields go, colours must be #rrggbb, zooms and floors are kept in range, names are cut to 80 characters'];
        break;
    case 'renderer_types_match':
        $page = null;
        $js = file_get_contents(__DIR__ . '/../assets/js/map-studio.js');
        preg_match('/const lastType = (.*);/', $js, $line);
        preg_match_all("/(?:area|line|point): '([a-z]+)'/", $line[1] ?? '', $m);
        $missing = array_diff(array_unique($m[1]), array_keys(CUSTOM_MAP_TYPES));
        $geomsOk = !array_filter(CUSTOM_MAP_TYPES, static fn($t) => !in_array($t['geom'], ['area', 'line', 'point'], true) || !in_array($t['kind'], ['outdoor', 'interior', 'any'], true));
        $testCheck = static fn() => [count($m[1]) >= 6 && !$missing && $geomsOk, "the editor's default types exist on the server" . ($missing ? ': missing ' . implode(', ', $missing) : '')];
        break;
    case 'people_needs_unlock':
        $signInStaff('admin');
        $_GET = ['people' => '1'];
        $testCheck = static fn(string $html) => [http_response_code() === 403 && ($json($html)['ok'] ?? true) === false && !str_contains($html, '"people"'),
            'the inside / outside list needs the Advanced settings unlock'];
        break;
    case 'people_inside_outside_and_why':
        $adminId = $signInStaff('admin');
        $unlock($adminId);
        $person = static function (string $key, bool $linked = false) use ($conn, $prefix): int {
            $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role, rfid_number) VALUES ('{$prefix}{$key}', 'x', 'Zz', '{$key}', '{$prefix}{$key}@example.test', '0', 'BSIT', 'student', 'ZZMS{$key}')");
            $id = (int) $conn->insert_id;
            if ($linked) $conn->query("UPDATE users SET presence_linked_at = NOW() - INTERVAL 1 DAY WHERE id = {$id}");
            return $id;
        };
        $scan = static fn(int $id, string $direction, int $minutesAgo) => $conn->query("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES ({$id}, 'ZZMS', 'recognized', '{$direction}', 'Main Gate', NOW() - INTERVAL {$minutesAgo} MINUTE)");
        $geo = static fn(int $id, int $inside, int $minutesAgo) => $conn->query("INSERT INTO user_geo_events (user_id, inside, started_at, last_seen_at) VALUES ({$id}, {$inside}, NOW() - INTERVAL {$minutesAgo} MINUTE, NOW() - INTERVAL {$minutesAgo} MINUTE)");
        $ids = ['scanIn' => $person('scanin'), 'expired' => $person('expired'), 'none' => $person('none'), 'phoneIn' => $person('phonein', true), 'phoneOut' => $person('phoneout', true)];
        $scan($ids['scanIn'], 'entry', 60);
        $scan($ids['expired'], 'entry', 20 * 60);
        $scan($ids['phoneIn'], 'exit', 90);
        $geo($ids['phoneIn'], 1, 30);
        $scan($ids['phoneOut'], 'entry', 120);
        $geo($ids['phoneOut'], 0, 20);
        $_GET = ['people' => '1', 'opened' => '1'];
        $testCheck = static function (string $html) use ($json, $conn, $ids, $adminId): array {
            $data = $json($html);
            $byId = array_column($data['people'] ?? [], null, 'id');
            $expect = ['scanIn' => [true, 'scan'], 'expired' => [false, 'expired'], 'none' => [false, 'none'], 'phoneIn' => [true, 'phone'], 'phoneOut' => [false, 'phone']];
            $wrong = [];
            foreach ($expect as $key => [$inside, $source]) {
                $p = $byId[$ids[$key]] ?? null;
                if (!$p || $p['inside'] !== $inside || $p['source'] !== $source || $p['why'] === '') $wrong[] = $key . '=' . json_encode($p ? [$p['inside'], $p['source']] : null);
            }
            $audit = (int) $conn->query("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE admin_id = {$adminId} AND action = 'presence_people_viewed'")->fetch_assoc()['n'];
            $sameAsDashboard = ($data['inside'] ?? -1) === campus_presence_counts($conn)['accountsInside'];
            $noLocation = !preg_match('/"(lat|lng|latitude|longitude)"/', $html);
            return [!$wrong && $sameAsDashboard && $audit === 1 && $noLocation,
                'each person is inside or outside with the right reason (scan, old scan, none, phone in, phone left), counts match the dashboard, no locations, opening is audited' . ($wrong ? ' — wrong: ' . implode(', ', $wrong) : '')];
        };
        break;
}
if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
