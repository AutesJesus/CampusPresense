<?php
require_once __DIR__ . '/../includes/init.php';
require_admin();
require_permission('occupancy.view');

$adminId = (int) current_admin()['id'];
$canSetup = admin_can('map.manage');
$buildings = occupancy_buildings($conn);
// Accessibility / special assistance needs: campus safety staff only (Admin, DRRM, Security).
$seeNeeds = accessibility_staff_can_see();

// ---------- live data for the page script ----------
if (isset($_GET['data'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $snapshot = occupancy_snapshot_private(occupancy_snapshot($conn, $buildings, null, $seeNeeds));
    echo json_encode(['snapshot' => $snapshot, 'readers' => occupancy_readers($conn, $buildings), 'emergency' => safety_emergency($conn)['active']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    exit;
}

// ---------- history: one day's saved counts (includes/occupancy_history.php) ----------
$historyDate = static function (string $value): string {
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value && $value <= date('Y-m-d') ? $value : date('Y-m-d');
};
if (isset($_GET['history'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $day = $historyDate((string) $_GET['history']);
    echo json_encode(['date' => $day, 'samples' => occupancy_history_day($conn, $day, $seeNeeds), 'range' => occupancy_history_range($conn), 'traffic' => occupancy_day_traffic($conn, $day)], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    exit;
}
// The Look back calendar: which days of a month had activity (people counted or gate taps).
if (isset($_GET['history_month'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $_GET['history_month']) ? (string) $_GET['history_month'] : date('Y-m');
    echo json_encode(['month' => $month, 'days' => (object) occupancy_history_month($conn, $month)]);
    exit;
}
// Hour by hour, average and busiest count per building, for reports (counts only).
if (($_GET['history_export'] ?? '') === 'csv') {
    $to = $historyDate((string) ($_GET['date'] ?? ''));
    $days = in_array((int) ($_GET['days'] ?? 1), [1, 7, OCCUPANCY_HISTORY_EXPORT_DAYS], true) ? (int) $_GET['days'] : 1;
    $from = date('Y-m-d', strtotime("{$to} -" . ($days - 1) . ' days'));
    $rows = occupancy_history_hours($conn, $buildings, $from, $to);
    admin_audit_log($conn, 'occupancy_history_exported', 'campus_building', null, ['from' => $from, 'to' => $to, 'rows' => count($rows)]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="occupancy-by-hour-' . ($from === $to ? $to : "{$from}-to-{$to}") . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Hour', 'Place', 'Average people', 'Most people', 'Capacity', 'Busiest vs capacity', 'Samples']);
    foreach ($rows as [$hour, $place, $average, $peak, $capacity, $samples]) {
        fputcsv($out, [$hour, $place, $average, $peak, $capacity ?: '', $capacity ? round($peak / $capacity * 100) . '%' : '', $samples]);
    }
    fclose($out);
    exit;
}

// ---------- setting up buildings (JSON replies) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('map.manage', true);
    header('Content-Type: application/json');
    $reply = static function (array $data, int $status = 200): void {
        http_response_code($status);
        echo json_encode($data + ['ok' => $status < 400], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        exit;
    };
    $action = $_POST['action'] ?? '';
    $id = (int) ($_POST['id'] ?? 0);
    $existing = $id ? (array_values(array_filter($buildings, static fn($b) => $b['id'] === $id))[0] ?? null) : null;
    if ($id && !$existing) $reply(['message' => 'That building no longer exists. Reload the page.'], 404);
    // Building areas are part of the map: the Map Manager's lock keeps them as they are (includes/map_lock.php).
    if (in_array($action, ['save_building', 'delete_building'], true) && map_lock_state($conn)) $reply(['locked' => true, 'message' => MAP_LOCK_MESSAGE], 423);

    if ($action === 'save_building') {
        [$data, $error] = occupancy_building_input($_POST);
        if ($error) $reply(['message' => $error], 422);
        // A reader can only be the door of one building.
        foreach ($buildings as $other) {
            if ($other['id'] === $id) continue;
            $taken = array_intersect(array_map('mb_strtolower', $data['readers']), array_map('mb_strtolower', $other['readers']));
            if ($taken) $reply(['message' => '"' . $data['readers'][array_key_first($taken)] . "\" is already a reader for {$other['name']}."], 422);
        }
        $readers = json_encode($data['readers'], JSON_UNESCAPED_UNICODE);
        $polygon = json_encode($data['polygon']);
        if ($existing) {
            $stmt = $conn->prepare('UPDATE campus_buildings SET name = ?, capacity = ?, readers_json = ?, polygon_geojson = ?, updated_by_admin_id = ? WHERE id = ?');
            $stmt->bind_param('sissii', $data['name'], $data['capacity'], $readers, $polygon, $adminId, $id);
        } else {
            $stmt = $conn->prepare('INSERT INTO campus_buildings (name, capacity, readers_json, polygon_geojson, updated_by_admin_id) VALUES (?, ?, ?, ?, ?)');
            $stmt->bind_param('sissi', $data['name'], $data['capacity'], $readers, $polygon, $adminId);
        }
        $stmt->execute();
        $savedId = $existing ? $id : (int) $conn->insert_id;
        $stmt->close();
        admin_audit_log($conn, 'occupancy_building_saved', 'campus_building', $savedId, ['name' => $data['name'], 'capacity' => $data['capacity'], 'readers' => implode(', ', $data['readers']) ?: 'none']);
        $reply(['buildings' => occupancy_buildings($conn), 'savedId' => $savedId]);
    }
    if ($action === 'delete_building' && $existing) {
        $stmt = $conn->prepare('DELETE FROM campus_buildings WHERE id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
        admin_audit_log($conn, 'occupancy_building_deleted', 'campus_building', $id, ['name' => $existing['name']]);
        $reply(['buildings' => occupancy_buildings($conn)]);
    }
    $reply(['message' => 'Unknown action.'], 400);
}

$setup = $conn->query('SELECT boundary_geojson, osm_features_geojson FROM campus_geofences WHERE id = 1')->fetch_assoc() ?: [];
$fence = !empty($setup['boundary_geojson']) ? json_decode($setup['boundary_geojson'], true) : null;
$osmBuildings = [];
foreach ((json_decode((string) ($setup['osm_features_geojson'] ?? ''), true)['features'] ?? []) as $feature) {
    if (!empty($feature['properties']['building']) && ($feature['geometry']['type'] ?? '') === 'Polygon') {
        $osmBuildings[] = ['name' => (string) ($feature['properties']['name'] ?? ''), 'polygon' => $feature['geometry']];
    }
}
$snapshot = occupancy_snapshot_private(occupancy_snapshot($conn, $buildings, null, $seeNeeds));
$readers = occupancy_readers($conn, $buildings);
$emergency = safety_emergency($conn);
$jsonFlags = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

$activeNav = 'occupancy';
$pageTitle = 'Occupancy | Campus Presence';
$pageHeading = 'Occupancy';
// The map library's stylesheet goes in <head>, so the map never shows unstyled while loading.
$layoutHead = page_head_leaflet('../', false);
require __DIR__ . '/../includes/admin_layout_start.php';
$svg = static fn(string $paths): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $paths . '</svg>';
?>
<div class="dashboard-head">
    <div><h2>Building occupancy</h2><p class="page-subtitle">Who is on campus right now, and in which building</p><p class="print-only occ-print-when" data-occ-print-when></p></div>
    <div class="dashboard-head-actions">
        <span class="occ-live" data-occ-live><span class="live-dot" aria-hidden="true"></span><span data-occ-updated>Live</span></span>
        <?php // Simulate and Set up buildings live in the map's icon panel; these stay (hidden) as the toggles it presses. ?>
        <button type="button" class="btn-outline" data-occ-simulate aria-pressed="false" hidden><span>Simulate</span></button>
        <?php if ($canSetup): ?><button type="button" class="btn-outline" data-occ-setup aria-pressed="false" hidden><span>Set up buildings</span></button><?php endif; ?>
    </div>
</div>
<?php if ($emergency['active']): ?><div class="alert alert-error occ-emergency" role="alert"><strong>Emergency mode is on.</strong> The full roll call (who is still on campus, by name) is in <strong>Advanced settings</strong>, in the locked area.</div><?php endif; ?>

<section class="history-stats occ-stats" aria-label="Right now">
    <div class="history-stat"><span class="history-stat-icon tone-info" aria-hidden="true"><?php echo $svg('<path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2m6-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm12 10v-2a4 4 0 0 0-3-3.9m-1-12a4 4 0 0 1 0 7.8"/>'); ?></span><div><small>On campus now</small><strong data-occ-total><?php echo $snapshot['total']; ?></strong><em data-occ-roles><?php echo e(occupancy_people_text($snapshot['byRole'])); ?></em><em class="occ-phones" title="People who turned on Count me on campus in the phone app, heard in the last <?php echo PRESENCE_WINDOW_MINUTES; ?> minutes. Anonymous: a total only.">📱 <b data-occ-phones><?php echo (int) $snapshot['phones']; ?></b><span> phones (app)</span></em></div></div>
    <div class="history-stat"><span class="history-stat-icon tone-muted" aria-hidden="true"><?php echo $svg('<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>'); ?></span><div><small>Off campus</small><strong data-occ-off><?php echo (int) $snapshot['offCampus']; ?></strong><em data-occ-off-roles><?php echo e(occupancy_people_text($snapshot['offByRole'])); ?></em></div></div>
    <div class="history-stat"><span class="history-stat-icon tone-ok" aria-hidden="true"><?php echo $svg('<path d="M4 21V5a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v16M15 10h4a1 1 0 0 1 1 1v10M2.5 21h19M8 8h3M8 12h3M8 16h3"/>'); ?></span><div><small>Inside buildings</small><strong data-occ-in><?php echo $snapshot['inBuildings']; ?></strong><em><?php echo count($buildings); ?> building<?php echo count($buildings) === 1 ? '' : 's'; ?> set up</em></div></div>
    <div class="history-stat"><span class="history-stat-icon tone-warn" aria-hidden="true"><?php echo $svg('<path d="M3 20h18M6 20v-4a6 6 0 0 1 12 0v4M12 4v3M5 8l2 2M19 8l-2 2"/>'); ?></span><div><small>On the grounds</small><strong data-occ-grounds><?php echo $snapshot['grounds']; ?></strong><em>Entered campus, not in a building</em></div></div>
    <div class="history-stat"><span class="history-stat-icon tone-danger" aria-hidden="true"><?php echo $svg('<path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/>'); ?></span><div><small>Over capacity</small><strong data-occ-over><?php echo $snapshot['overCapacity']; ?></strong><em>Buildings above their limit</em></div></div>
</section>

<div class="occ-layout">
    <section class="card geo-map-card occ-map-card">
        <div class="geo-map-toolbar">
            <div class="occ-note" data-occ-note data-state="open">
            <button type="button" class="occ-note-open" data-occ-note-open aria-label="Show the map note" title="Show the map note">?</button>
            <div class="occ-note-box"><span class="geo-map-message" data-occ-message><?php echo $osmBuildings || $buildings ? 'Buildings are coloured by how full they are. Click one for details.' : 'Load buildings and roads in the Map Manager first, then set up buildings here.'; ?></span><button type="button" class="occ-note-hide" data-occ-note-hide aria-label="Hide the map note" title="Hide"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></div>
            </div>
            <div class="ca-segment occ-view" role="radiogroup" aria-label="Map view">
                <label><input type="radio" name="occ_view" value="status" checked><span>Capacity</span></label>
                <label><input type="radio" name="occ_view" value="heat"><span>Heat map</span></label>
                <label><input type="radio" name="occ_view" value="area"><span>Area heat <span class="occ-beta">Beta</span></span></label>
            </div>
        </div>
        <!-- Simulation: a floating window with made-up numbers to try the map and heat map. Only in this browser; nothing is saved. -->
        <section class="occ-sim sim-window" data-occ-sim role="dialog" aria-modal="false" aria-labelledby="occ-sim-title" hidden>
            <header class="occ-sim-bar" data-sim-drag title="Drag to move">
                <span class="occ-sim-badge">Simulation</span>
                <strong id="occ-sim-title">Test crowds</strong>
                <span class="occ-sim-total" data-occ-sim-total></span>
                <button type="button" class="occ-sim-win" data-sim-hide aria-expanded="true" aria-controls="occ-sim-body" title="Hide"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 12h12"/></svg><span class="visually-hidden">Hide</span></button>
                <button type="button" class="occ-sim-win is-close" data-occ-sim-stop title="Stop simulation"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg><span class="visually-hidden">Stop simulation</span></button>
            </header>
            <div class="occ-sim-body" id="occ-sim-body">
                <p class="occ-sim-note"><?php echo $svg('<circle cx="12" cy="12" r="9"/><path d="M12 8h.01M11 12h1v5h1"/>'); ?><span>Made-up numbers only. Nothing is saved and nobody is notified; live updates pause until you stop.</span></p>
                <section class="occ-sim-group" aria-labelledby="occ-sim-mix-title">
                    <h4 class="occ-sim-group-head" id="occ-sim-mix-title"><?php echo $svg('<circle cx="8" cy="7" r="3"/><circle cx="16" cy="7" r="3"/><path d="M2.5 20a5.5 5.5 0 0 1 11 0M10.5 20a5.5 5.5 0 0 1 11 0"/>'); ?>People mix</h4>
                    <p class="occ-sim-hint">Each simulated person gets a random sex and, for some, a need for assistance. Click a building to see the list.</p>
                    <div class="occ-mix-rows">
                        <label class="occ-mix-row"><span><i class="occ-dot" style="--c:#e0559a"></i>Female <small>the rest are male</small></span><input type="range" min="0" max="100" step="5" data-mix="female" aria-label="Female percent"><b data-mix-out="female"></b></label>
                        <label class="occ-mix-row"><span><i class="occ-dot" style="--c:#8a8f98"></i>Prefer not to say</span><input type="range" min="0" max="30" step="1" data-mix="preferNot" aria-label="Prefer not to say percent"><b data-mix-out="preferNot"></b></label>
                        <label class="occ-mix-row"><span><i class="occ-dot is-ring" style="--c:#7c3aed"></i>Needs assistance <small>PWD, pregnant, senior…</small></span><input type="range" min="0" max="50" step="1" data-mix="assist" aria-label="Needs assistance percent"><b data-mix-out="assist"></b></label>
                    </div>
                    <div class="occ-sim-actions">
                        <button type="button" class="occ-sim-btn" data-mix-reroll title="Give everyone a new random profile with these shares"><?php echo $svg('<path d="M20 12a8 8 0 1 1-2.3-5.6L20 8M20 3v5h-5"/>'); ?>Re-roll profiles</button>
                        <label class="occ-sim-toggle" title="Colour the Area heat dots by sex, with a ring for people needing assistance"><input type="checkbox" data-mix-colour checked><span><?php echo $svg('<circle cx="8" cy="12" r="4"/><circle cx="16" cy="12" r="4"/>'); ?>Colour dots</span></label>
                    </div>
                </section>
                <section class="occ-sim-group" aria-labelledby="occ-sim-area-title">
                    <h4 class="occ-sim-group-head" id="occ-sim-area-title"><?php echo $svg('<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.5"/>'); ?>Area crowd <span class="occ-beta">Beta</span></h4>
                    <p class="occ-sim-hint">Random people inside the campus fence, for the Area heat view.</p>
                    <div class="occ-sim-controls">
                        <label class="occ-sim-number" title="How many people"><?php echo $svg('<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.5a3.5 3.5 0 0 1 0 7M21.5 20a6.5 6.5 0 0 0-4-6"/>'); ?><span class="visually-hidden">People</span><input type="number" min="0" max="3000" step="10" value="300" data-area-count aria-label="People"></label>
                        <div class="ca-segment occ-sim-seg" role="radiogroup" aria-label="How they spread">
                            <label title="Gathered in 2–4 spots"><input type="radio" name="occ_area_pattern" value="hotspots" checked><span><?php echo $svg('<circle cx="8" cy="9" r="3"/><circle cx="16" cy="15" r="4"/>'); ?>Hotspots</span></label>
                            <label title="Spread across campus"><input type="radio" name="occ_area_pattern" value="even"><span><?php echo $svg('<circle cx="5" cy="6" r="1.4"/><circle cx="12" cy="6" r="1.4"/><circle cx="19" cy="6" r="1.4"/><circle cx="5" cy="12" r="1.4"/><circle cx="12" cy="12" r="1.4"/><circle cx="19" cy="12" r="1.4"/><circle cx="5" cy="18" r="1.4"/><circle cx="12" cy="18" r="1.4"/><circle cx="19" cy="18" r="1.4"/>'); ?>Even</span></label>
                        </div>
                        <label class="occ-sim-toggle" title="Show each person as a dot"><input type="checkbox" data-area-dots checked><span><?php echo $svg('<circle cx="12" cy="12" r="2"/><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/>'); ?>Dots</span></label>
                    </div>
                    <div class="occ-sim-actions">
                        <button type="button" class="occ-sim-btn is-primary" data-area-scatter><?php echo $svg('<path d="M12 3v3M12 18v3M3 12h3M18 12h3M5.6 5.6l2.1 2.1M16.3 16.3l2.1 2.1M5.6 18.4l2.1-2.1M16.3 7.7l2.1-2.1"/>'); ?>Scatter people</button>
                        <button type="button" class="occ-sim-btn" data-area-clear><?php echo $svg('<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>'); ?>Clear</button>
                    </div>
                </section>
                <section class="occ-sim-group" aria-labelledby="occ-sim-buildings-title">
                    <h4 class="occ-sim-group-head" id="occ-sim-buildings-title"><?php echo $svg('<path d="M4 21V5a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v16M15 10h4a1 1 0 0 1 1 1v10M2.5 21h19M8 8h3M8 12h3M8 16h3"/>'); ?>Buildings</h4>
                    <div class="occ-sim-actions occ-sim-presets" role="group" aria-label="Quick crowds">
                        <button type="button" class="occ-sim-btn" data-sim-preset="random" title="A random number of people in each building"><?php echo $svg('<path d="M16 3h5v5M4 20 21 3M21 16v5h-5M15 15l6 6M4 4l5 5"/>'); ?>Random</button>
                        <button type="button" class="occ-sim-btn" data-sim-preset="busy" title="60–95% of each building's capacity"><?php echo $svg('<path d="M4 18a8 8 0 1 1 16 0"/><path d="m12 18 4-5"/>'); ?>Near full</button>
                        <button type="button" class="occ-sim-btn" data-sim-preset="over" title="Some buildings above their capacity"><?php echo $svg('<path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/>'); ?>Over capacity</button>
                        <button type="button" class="occ-sim-btn" data-sim-preset="empty" title="Nobody in any building"><?php echo $svg('<circle cx="12" cy="12" r="8"/><path d="M6.5 17.5 17.5 6.5"/>'); ?>Empty</button>
                    </div>
                    <div class="occ-sim-rows" data-occ-sim-rows></div>
                </section>
                <footer class="occ-sim-foot"><button type="button" class="occ-sim-btn is-stop" data-occ-sim-stop><?php echo $svg('<rect x="6" y="6" width="12" height="12" rx="2"/>'); ?>Stop simulation</button></footer>
            </div>
        </section>
        <!-- People in a building (or counts for an area): a floating window, drag it anywhere. -->
        <section class="sim-window occ-group" data-occ-group role="dialog" aria-modal="false" aria-labelledby="occ-group-title" hidden>
            <header class="occ-sim-bar occ-group-bar" data-sim-drag title="Drag to move">
                <span class="occ-group-icon" aria-hidden="true"><?php echo $svg('<path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2m6-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm12 10v-2a4 4 0 0 0-3-3.9m-1-12a4 4 0 0 1 0 7.8"/>'); ?></span>
                <span class="occ-group-titles"><strong id="occ-group-title" data-occ-group-title>People</strong><small data-occ-group-sub></small></span>
                <button type="button" class="occ-sim-win" data-sim-hide aria-expanded="true" title="Hide"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 12h12"/></svg><span class="visually-hidden">Hide</span></button>
                <button type="button" class="occ-sim-win is-close" data-occ-group-close title="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg><span class="visually-hidden">Close</span></button>
            </header>
            <div class="occ-sim-body occ-group-body">
                <div class="occ-group-summary" data-occ-group-summary></div>
                <ul class="occ-group-list" data-occ-group-list></ul>
            </div>
        </section>
        <div class="occ-map-stage">
            <div id="occ-map" class="campus-map geo-map occ-map" role="application" aria-label="Building occupancy map"></div>
            <!-- Tool strip down the left of the map (like Map Manager's Compact layout): views, map tools, actions.
                 Hovering a tool shows its name and what it does (data-tip / data-tip-desc). Full screen takes the
                 simulation and People windows along. -->
            <nav class="occ-strip" data-occ-view-tools aria-label="Map tools">
            <div class="occ-strip-group" role="group" aria-label="View">
                <button type="button" class="occ-strip-tool" data-occ-view-btn="status" data-key="C" data-tip="Capacity" data-tip-desc="Buildings coloured by how full they are." aria-label="Capacity view"><?php echo $svg('<path d="M4 21V5a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v16M15 10h4a1 1 0 0 1 1 1v10M2.5 21h19"/><path d="M8 8h3M8 12h3M8 16h3"/>'); ?></button>
                <button type="button" class="occ-strip-tool" data-occ-view-btn="heat" data-key="H" data-tip="Heat map" data-tip-desc="Glows brighter where more people are, building by building." aria-label="Heat map view"><?php echo $svg('<path d="M12 21c-3.9 0-6.5-2.6-6.5-6.2 0-3.5 2.6-5.6 3.9-8.3.6 1.7 1.6 2.8 2.8 3.4C12.6 7.4 13.6 5 15.6 3c.4 3.2 2.9 5.4 2.9 9.6 0 5-2.9 8.4-6.5 8.4Z"/>'); ?></button>
                <button type="button" class="occ-strip-tool" data-occ-view-btn="area" data-key="A" data-tip="Area heat (Beta)" data-tip-desc="Crowds anywhere on the grounds, from phones (about 25 m squares)." aria-label="Area heat view"><?php echo $svg('<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.5"/>'); ?></button>
                <button type="button" class="occ-strip-tool" data-occ-strip-heat data-key="S" data-tip="Heat settings" data-tip-desc="Colours, glow size, and which people to show." aria-label="Heat settings"><?php echo $svg('<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>'); ?><i class="occ-strip-dot" data-occ-strip-filtered hidden></i></button>
            </div>
            <div class="occ-strip-group" role="group" aria-label="Map">
            <button type="button" class="occ-strip-tool occ-fit" data-occ-fit data-key="W" data-tip="Whole campus" data-tip-desc="Zoom out to show the whole campus." aria-label="Show the whole campus"><?php echo $svg('<path d="M3 10.5 12 4l9 6.5"/><path d="M5.5 9v10h13V9M10 19v-5h4v5"/>'); ?></button>
            <div class="occ-base" data-occ-base>
                <button type="button" class="occ-strip-tool" data-occ-base-toggle data-key="L" aria-expanded="false" aria-controls="occ-base-panel" data-tip="Layers" data-tip-desc="Background map: soft, standard, dark or satellite." aria-label="Layers: background map"><?php echo $svg('<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 13 9 5 9-5"/>'); ?></button>
                <div class="occ-base-panel" id="occ-base-panel" data-occ-base-panel hidden>
                    <strong>Background map</strong>
                    <div class="occ-base-options" role="radiogroup" aria-label="Background map">
                        <?php foreach (['soft' => 'Soft', 'standard' => 'Standard', 'dark' => 'Dark', 'satellite' => 'Satellite'] as $key => $label): ?>
                        <label><input type="radio" name="occ_base" value="<?php echo $key; ?>"><span class="occ-base-swatch is-<?php echo $key; ?>" aria-hidden="true"></span><span><?php echo $label; ?></span></label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <button type="button" class="occ-strip-tool" data-occ-fullscreen data-key="F" aria-pressed="false" data-tip="Full screen" data-tip-desc="Fill the screen with the map. Press again, or Esc, to leave." aria-label="Full screen"><svg viewBox="0 0 24 24" aria-hidden="true"><path data-fs-icon d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg></button>
            <button type="button" class="occ-strip-tool" data-occ-side-toggle data-key="P" aria-pressed="false" data-tip="Hide the list on the right" data-tip-desc="More room for the map; the Buildings, Roll call and Readers list folds away." aria-label="Hide the list on the right"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M15 4v16"/></svg></button>
            <button type="button" class="occ-strip-tool" data-occ-note-toggle data-key="N" aria-pressed="false" data-tip="Hide map notes" data-tip-desc="Hide the note at the top of the map, like what the colours mean." aria-label="Hide map notes"><?php echo $svg('<path d="M4 5h16v11H9l-5 4V5Z"/><path d="M8 9.5h8M8 12.5h5"/>'); ?></button>
            </div>
            <!-- The page's actions (Simulate and Set up press the hidden header toggles), so they work in full screen too. -->
            <div class="occ-strip-group" role="group" aria-label="Actions">
            <button type="button" class="occ-strip-tool" data-occ-history-toggle data-key="Y" aria-pressed="false" data-tip="Look back" data-tip-desc="Replay any saved day. Counts are saved every 15 minutes (every 5 during an emergency)." aria-label="Look back"><?php echo $svg('<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>'); ?></button>
            <a class="occ-strip-tool" href="drill_report.php" data-native data-tip="Drill report" data-tip-desc="How an emergency or drill went: buildings emptying, the assembly area and alert reach. Counts only." aria-label="Drill report"><?php echo $svg('<path d="M9 3h6v3H9zM7 4.5H5.5A1.5 1.5 0 0 0 4 6v13.5A1.5 1.5 0 0 0 5.5 21h13a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H17"/><path d="M8 16l2.5-3 2 2 3.5-4.5"/>'); ?></a>
            <button type="button" class="occ-strip-tool" data-occ-rail-for="[data-occ-simulate]" data-key="M" aria-pressed="false" data-tip="Simulate crowds" data-tip-desc="Try made-up crowds and people mixes on the map. Nothing is saved." aria-label="Simulate crowds"><?php echo $svg('<path d="M9 3h6M10 3v6.5L4.6 18.4A1.7 1.7 0 0 0 6 21h12a1.7 1.7 0 0 0 1.4-2.6L14 9.5V3M7.5 15h9"/>'); ?></button>
            <?php if ($canSetup): ?><button type="button" class="occ-strip-tool" data-occ-rail-for="[data-occ-setup]" data-key="B" aria-pressed="false" data-tip="Set up buildings" data-tip-desc="Click a building on the map to name it, set its capacity and its door readers." aria-label="Set up buildings"><?php echo $svg('<path d="M4 21V5a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v16M15 10h4a1 1 0 0 1 1 1v10M2.5 21h19M8 8h3M8 12h3"/>'); ?></button><?php endif; ?>
            </div>
            </nav>
            <!-- Heat map settings, shown in the Heat map view. -->
            <div class="occ-heat-tools" data-occ-heat-tools hidden>
                <button type="button" class="occ-map-btn" data-occ-heat-toggle aria-expanded="false" aria-controls="occ-heat-panel"><?php echo $svg('<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>'); ?><span>Heat settings</span><i class="occ-filtered-dot" data-occ-filtered hidden title="Showing some people only"></i></button>
                <div class="occ-heat-panel" id="occ-heat-panel" data-occ-heat-panel hidden>
                    <header><strong>Heat mapping</strong><button type="button" class="occ-heat-close" data-occ-heat-close aria-label="Close heat settings"><?php echo $svg('<path d="M6 6l12 12M18 6 6 18"/>'); ?></button></header>
                    <!-- Who the glow counts: a person shows when their sex is ticked and their kind of assistance is ticked. -->
                    <fieldset class="occ-show" data-occ-show>
                        <legend>Show people <small data-occ-show-summary>Everyone</small></legend>
                        <span class="occ-show-label">Sex</span>
                        <div class="occ-show-row">
                            <?php foreach (['male' => ['Male', '#3b82f6'], 'female' => ['Female', '#e0559a'], 'other' => ['Not given', '#8a8f98']] as $key => [$label, $colour]): ?>
                            <label class="occ-show-check"><input type="checkbox" data-show-sex="<?php echo $key; ?>" checked><i class="occ-dot" style="--c:<?php echo $colour; ?>"></i><span><?php echo $label; ?></span></label>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($seeNeeds): ?>
                        <span class="occ-show-label">Assistance</span>
                        <div class="occ-show-row is-list">
                            <?php foreach (['none' => ['No assistance needed', '#8a8f98', false], 'pwd' => ['PWD', '#7c3aed', true], 'pregnant' => ['Pregnant', '#0d9488', true], 'senior' => ['Senior citizen', '#b45309', true], 'mobility_temp' => ['Temporary mobility', '#ea580c', true], 'other' => ['Other', '#475569', true]] as $key => [$label, $colour, $ring]): ?>
                            <label class="occ-show-check"><input type="checkbox" data-show-need="<?php echo $key; ?>" checked><i class="occ-dot<?php echo $ring ? ' is-ring' : ''; ?>" style="--c:<?php echo $colour; ?>"></i><span><?php echo $label; ?></span></label>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <div class="occ-show-quick">
                            <button type="button" class="btn-outline btn-sm" data-show-preset="all">Everyone</button>
                            <?php if ($seeNeeds): ?><button type="button" class="btn-outline btn-sm" data-show-preset="assist">Needing assistance</button><?php endif; ?>
                        </div>
                    </fieldset>
                    <fieldset class="occ-heat-styles"><legend>Colours</legend>
                        <?php foreach (['classic' => ['Classic', '#22c55e, #facc15, #f97316, #dc2626'], 'thermal' => ['Blue to red', '#2c7bb6, #00a6ca, #f9d057, #f29e2e, #d7191c'], 'single' => ['Single colour', 'rgba(220, 38, 38, .15), #dc2626']] as $key => [$label, $stops]): ?>
                        <label><input type="radio" name="occ_heat_style" value="<?php echo $key; ?>" data-heat="style"><i style="background: linear-gradient(90deg, <?php echo $stops; ?>)"></i><span><?php echo $label; ?></span></label>
                        <?php endforeach; ?>
                    </fieldset>
                    <label class="occ-heat-range"><span>Radius <b data-heat-out="radius"></b></span><input type="range" min="10" max="100" step="2" data-heat="radius"></label>
                    <label class="occ-heat-check"><input type="checkbox" data-heat="autoRadius"><span>Grow with zoom <small>Glows get bigger as you zoom in</small></span></label>
                    <label class="occ-heat-range"><span>Opacity <b data-heat-out="opacity"></b></span><input type="range" min="20" max="100" step="5" data-heat="opacity"></label>
                    <label class="occ-heat-range"><span>Intensity threshold <b data-heat-out="threshold"></b></span><input type="range" min="0" max="90" step="5" data-heat="threshold"><small>Hides buildings quieter than this share of the busiest one</small></label>
                    <label class="occ-heat-check"><input type="checkbox" data-heat="spread"><span>Spread over each building <small>Follows building shapes; nearby busy buildings can merge</small></span></label>
                    <label class="occ-heat-check"><input type="checkbox" data-heat="hideLabels"><span>Hide building numbers</span></label>
                    <label class="occ-heat-check"><input type="checkbox" data-heat="hideOutlines"><span>Hide building outlines</span></label>
                    <button type="button" class="btn-outline btn-sm" data-occ-heat-reset>Reset to default</button>
                </div>
            </div>
            <!-- Look back: replay a saved day (includes/occupancy_history.php). Counts only; live updates pause meanwhile. -->
            <div class="occ-timebar" data-occ-history role="group" aria-label="Look back" hidden>
                <div class="occ-tb-row">
                    <button type="button" class="occ-tb-grip" data-occ-tb-grip title="Drag to move · double-click to put it back" aria-label="Move the replay bar"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="6" r="1.4"/><circle cx="15" cy="6" r="1.4"/><circle cx="9" cy="12" r="1.4"/><circle cx="15" cy="12" r="1.4"/><circle cx="9" cy="18" r="1.4"/><circle cx="15" cy="18" r="1.4"/></svg></button>
                    <span class="occ-cal-wrap">
                        <button type="button" class="occ-tb-date" data-occ-hist-date aria-haspopup="dialog" aria-expanded="false" title="Pick a day: highlighted days had activity"><?php echo $svg('<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>'); ?><span data-occ-hist-date-label>Today</span></button>
                        <div class="occ-cal" data-occ-cal role="dialog" aria-label="Pick a day" hidden>
                            <div class="occ-cal-head"><button type="button" data-occ-cal-step="-1" aria-label="Previous month"><?php echo $svg('<path d="m15 6-6 6 6 6"/>'); ?></button><strong data-occ-cal-month></strong><button type="button" data-occ-cal-step="1" aria-label="Next month"><?php echo $svg('<path d="m9 6 6 6-6 6"/>'); ?></button></div>
                            <div class="occ-cal-grid" data-occ-cal-grid></div>
                            <div class="occ-cal-foot"><span class="occ-cal-key"><i aria-hidden="true"></i>Activity (brighter = busier)</span><button type="button" data-occ-cal-today>Today</button></div>
                        </div>
                    </span>
                    <span class="occ-tb-steps">
                        <button type="button" class="occ-tb-btn" data-occ-hist-step="-1" title="Earlier" aria-label="Earlier"><?php echo $svg('<path d="m15 6-6 6 6 6"/>'); ?></button>
                        <button type="button" class="occ-tb-btn is-play" data-occ-hist-play title="Play the day" aria-label="Play the day" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path data-play-icon d="M8 5v14l11-7z"/></svg></button>
                        <button type="button" class="occ-tb-btn" data-occ-hist-step="1" title="Later" aria-label="Later"><?php echo $svg('<path d="m9 6 6 6-6 6"/>'); ?></button>
                    </span>
                    <strong class="occ-tb-when" data-occ-hist-when aria-live="polite">Loading…</strong>
                    <span class="occ-tb-emerg" data-occ-hist-emerg hidden>Emergency</span>
                    <button type="button" class="occ-tb-live" data-occ-hist-close><span class="live-dot" aria-hidden="true"></span>Back to live</button>
                    <button type="button" class="occ-tb-btn occ-tb-min" data-occ-tb-min aria-pressed="false" title="Minimize" aria-label="Minimize the replay bar"><svg viewBox="0 0 24 24" aria-hidden="true"><path data-min-icon d="M6 12h12"/></svg></button>
                </div>
                <input type="range" class="occ-tb-slider" data-occ-hist-slider min="0" max="0" value="0" aria-label="Time of day">
                <div class="occ-tb-foot">
                    <span data-occ-hist-note></span>
                    <span class="occ-tb-export">
                        <button type="button" class="occ-tb-btn is-wide is-summary" data-occ-hist-summary title="The whole day: busiest times, gate traffic and an hour-by-hour heat map"><?php echo $svg('<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>'); ?>Summary</button>
                        <label class="visually-hidden" for="occ-hist-days">Export range</label>
                        <select id="occ-hist-days" data-occ-hist-days><option value="1">This day</option><option value="7">7 days to this day</option><option value="<?php echo OCCUPANCY_HISTORY_EXPORT_DAYS; ?>"><?php echo OCCUPANCY_HISTORY_EXPORT_DAYS; ?> days to this day</option></select>
                        <a class="occ-tb-btn is-wide" href="occupancy.php?history_export=csv" data-occ-hist-export data-native title="Average and busiest count per building, hour by hour"><?php echo $svg('<path d="M12 3v12m0 0-4.5-4.5M12 15l4.5-4.5M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/>'); ?>By hour (CSV)</a>
                        <button type="button" class="occ-tb-btn is-wide" data-print-page title="Print this moment, or choose Save as PDF in the print window"><?php echo $svg('<path d="M7 9V3h10v6M7 17H4.5A1.5 1.5 0 0 1 3 15.5v-5A1.5 1.5 0 0 1 4.5 9h15a1.5 1.5 0 0 1 1.5 1.5v5a1.5 1.5 0 0 1-1.5 1.5H17"/><path d="M7 14h10v7H7z"/>'); ?>Print / PDF</button>
                    </span>
                </div>
            </div>
            <div class="occ-legend occ-heat-legend" aria-label="Heat map legend" hidden><span>Fewer people</span><i class="occ-heat-scale" aria-hidden="true"></i><span>Most people</span></div>
            <!-- Area heat dots: colour by sex, a ring for people needing assistance. -->
            <div class="occ-legend occ-mix-legend" aria-label="Dot colours" hidden>
                <span><i style="--c:#3b82f6"></i>Male</span><span><i style="--c:#e0559a"></i>Female</span><span><i style="--c:#8a8f98"></i>Not given</span>
                <span><i class="is-ring" style="--c:#7c3aed"></i>Needs assistance</span>
            </div>
            <div class="occ-legend occ-status-legend" aria-label="Legend">
                <span><i style="--c:#8f98a3"></i>Empty</span><span><i style="--c:#1f8a4c"></i>Under 50%</span><span><i style="--c:#c98500"></i>50–80%</span><span><i style="--c:#e2531e"></i>80–100%</span><span><i style="--c:#b3261e"></i>Over</span><span><i style="--c:#2f5fd0"></i>No limit set</span>
            </div>
        </div>
    </section>

    <aside class="card occ-side">
        <div class="panel-resize" data-panel-resize role="separator" aria-orientation="vertical" aria-label="Resize the list (drag, or use the arrow keys; double-click to reset)" title="Drag to resize · double-click to reset" tabindex="0"></div>
        <div class="occ-tabs" role="tablist" aria-label="Occupancy details">
            <button type="button" role="tab" id="occ-tab-buildings" aria-controls="occ-panel-buildings" aria-selected="true">Buildings</button>
            <button type="button" role="tab" id="occ-tab-readers" aria-controls="occ-panel-readers" aria-selected="false">Readers</button>
        </div>
        <div role="tabpanel" id="occ-panel-buildings" aria-labelledby="occ-tab-buildings" class="occ-panel">
            <ul class="occ-buildings" data-occ-buildings></ul>
        </div>
        <div role="tabpanel" id="occ-panel-readers" aria-labelledby="occ-tab-readers" class="occ-panel" hidden>
            <p class="occ-panel-note">Card readers and today's taps. Readers not assigned to a building count as campus gates.<?php echo $canSetup ? ' Assign one to a building with <strong>Set up buildings</strong> (B).' : ''; ?></p>
            <ul class="occ-readers" data-occ-readers></ul>
        </div>
    </aside>
</div>

<section class="card occ-chart-card" aria-labelledby="occ-chart-title">
    <header class="occ-chart-head"><h3 id="occ-chart-title" data-occ-chart-title>On campus today</h3><small class="muted" data-occ-peak></small></header>
    <div class="occ-chart" data-occ-chart></div>
</section>

<?php if ($canSetup): ?>
<dialog class="report-sheet occ-dialog" id="occ-building-dialog" aria-labelledby="occ-dialog-title">
    <form class="occ-dialog-form" data-occ-form>
        <input type="hidden" name="id" value="0">
        <input type="hidden" name="polygon" value="">
        <header class="report-sheet-head">
            <span class="occ-dialog-icon" aria-hidden="true"><?php echo $svg('<path d="M4 21V5a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v16M15 10h4a1 1 0 0 1 1 1v10M2.5 21h19M8 8h3M8 12h3M8 16h3"/>'); ?></span>
            <div class="report-sheet-title"><h2 id="occ-dialog-title">Set up building</h2><p>Occupancy counts people who scan in at this building's door readers.</p></div>
            <button type="button" class="user-manage-close" data-dialog-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </header>
        <div class="report-sheet-body">
            <div class="settings-fields">
                <div><label for="occ-name">Name</label><input id="occ-name" name="name" maxlength="100" required placeholder="e.g. IT Building"></div>
                <div><label for="occ-capacity">Capacity <span class="settings-optional">people</span></label><input id="occ-capacity" name="capacity" type="number" min="0" max="100000" placeholder="0 = no limit"></div>
            </div>
            <fieldset class="occ-reader-pick">
                <legend>Door readers <small>Scans at these readers count as going in or out of this building</small></legend>
                <div data-occ-reader-options></div>
                <div class="occ-reader-add"><label class="visually-hidden" for="occ-new-reader">Add a reader name</label><input id="occ-new-reader" placeholder="Add a reader name, e.g. IT Building Door" data-occ-new-reader><button type="button" class="btn-outline btn-sm" data-occ-add-reader>Add</button></div>
                <p class="occ-reader-hint">Use the same name as the <strong>Reader location</strong> on the RFID scanner at that door. A building with no readers stays at 0.</p>
            </fieldset>
            <p class="occ-dialog-error" data-occ-error hidden></p>
        </div>
        <footer class="report-sheet-foot">
            <button type="button" class="btn-outline is-danger-text" data-occ-delete hidden>Remove building</button>
            <div class="report-sheet-actions"><button type="button" class="btn-outline" data-dialog-close>Cancel</button><button type="submit">Save building</button></div>
        </footer>
    </form>
</dialog>
<?php endif; ?>

<script src="../assets/vendor/leaflet/leaflet.js"></script>
<script src="../assets/js/fence-buffer.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/fence-buffer.js'); ?>"></script>
<script src="../assets/js/sim-window.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/sim-window.js'); ?>"></script>
<script src="../assets/js/panel-resize.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/panel-resize.js'); ?>"></script>
<script src="../assets/vendor/leaflet-heat/leaflet-heat.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/vendor/leaflet-heat/leaflet-heat.js'); ?>"></script>
<script>
(() => {
    const mapBox = document.getElementById('occ-map');
    if (!mapBox) return;
    const fence = <?php echo json_encode($fence, $jsonFlags); ?>;
    const FENCE_BUFFER = <?php echo PRESENCE_FENCE_BUFFER_METRES; ?>; // metres (includes/presence.php)
    const osmBuildings = <?php echo json_encode($osmBuildings, $jsonFlags); ?>;
    let buildings = <?php echo json_encode($buildings, $jsonFlags); ?>;
    let snapshot = <?php echo json_encode($snapshot, $jsonFlags); ?>;
    let readers = <?php echo json_encode($readers, $jsonFlags); ?>;
    const canSetup = <?php echo $canSetup ? 'true' : 'false'; ?>;
    // Sex and accessibility / special assistance (includes/accessibility.php). Assistance needs only reach campus
    // safety staff (seeNeeds); colours tell the groups apart in lists, windows and on the Area heat dots.
    const seeNeeds = <?php echo $seeNeeds ? 'true' : 'false'; ?>;
    const pwdTypes = <?php echo json_encode(PWD_TYPES, $jsonFlags); ?>;
    const SEX_COLOURS = { male: '#3b82f6', female: '#e0559a', other: '#8a8f98' };
    const SEX_LABELS = { male: 'Male', female: 'Female', other: 'Not given' };
    const NEED_INFO = { pwd: ['PWD', '#7c3aed'], pregnant: ['Pregnant', '#0d9488'], senior: ['Senior citizen', '#b45309'], mobility_temp: ['Temporary mobility', '#ea580c'], other: ['Other assistance', '#475569'] };
    const sexOf = (p) => (p.sex === 'male' || p.sex === 'female' ? p.sex : 'other');
    const needsOf = (p) => (p.needs || []).filter((need) => NEED_INFO[need]);
    // Heat settings > Show people (checkmarks): a person counts on the Heat map and Area heat when their sex is ticked
    // and their kind of assistance is ticked ("No assistance needed" for everyone else). Remembered in this browser.
    const SHOW_DEFAULT = { sex: { male: true, female: true, other: true }, needs: { none: true, pwd: true, pregnant: true, senior: true, mobility_temp: true, other: true } };
    let show = JSON.parse(JSON.stringify(SHOW_DEFAULT));
    try { const saved = JSON.parse(localStorage.getItem('occ-show') || 'null'); if (saved) show = { sex: { ...show.sex, ...saved.sex }, needs: { ...show.needs, ...saved.needs } }; } catch (_) { /* storage blocked or bad data */ }
    if (!seeNeeds) show.needs = { ...SHOW_DEFAULT.needs }; // assistance filters are for safety staff only
    const filtered = () => Object.values(show.sex).some((on) => !on) || Object.values(show.needs).some((on) => !on);
    const showKind = (sex, needs) => show.sex[sex] && (needs.length ? needs.some((need) => show.needs[need]) : show.needs.none);
    const matchWho = (p) => showKind(sexOf(p), needsOf(p));
    const whoCount = (id) => (!filtered() ? (snapshot.byBuilding[id] || 0) : (snapshot.people || []).filter((p) => p.buildingId === id && matchWho(p)).length);
    const whoGrounds = () => (!filtered() ? snapshot.grounds : (snapshot.people || []).filter((p) => p.buildingId === null && matchWho(p)).length);
    /** One area square's counts ({"sex|needs": n}) narrowed by the checkmarks, plus its breakdown for the tooltip. */
    function cellCounts(mixByKind) {
        const out = { shown: 0, male: 0, female: 0, other: 0, assist: 0, needs: {} };
        Object.entries(mixByKind || {}).forEach(([kind, n]) => {
            const [sex, list] = kind.split('|');
            const needs = list ? list.split(',').filter((need) => NEED_INFO[need]) : [];
            out[sex in SEX_COLOURS ? sex : 'other'] += n;
            if (needs.length) out.assist += n;
            needs.forEach((need) => { out.needs[need] = (out.needs[need] || 0) + n; });
            if (showKind(sex in SEX_COLOURS ? sex : 'other', needs)) out.shown += n;
        });
        return out;
    }
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const $ = (selector, root = document) => root.querySelector(selector);
    const esc = (text) => String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    // The note at the top of the map shows for 5 seconds, then shrinks to a "?" button. "?" shows it again,
    // with a button to hide it, until hidden; a new note shows for 5 seconds again.
    // States (CSS animates between them): open (shown, hides itself), pinned (opened with "?", has an X), collapsed.
    const note = $('[data-occ-note]'), noteText = $('[data-occ-message]'), noteOpen = $('[data-occ-note-open]'), noteBox = $('.occ-note-box');
    let noteTimer = 0;
    function setNote(state) {
        clearTimeout(noteTimer);
        note.dataset.state = state;
        noteBox.inert = state === 'collapsed';
        noteOpen.inert = state !== 'collapsed';
        if (state === 'open') noteTimer = setTimeout(() => setNote('collapsed'), 5000);
    }
    noteOpen.addEventListener('click', () => setNote('pinned'));
    $('[data-occ-note-hide]').addEventListener('click', () => { setNote('collapsed'); noteOpen.focus({ preventScroll: true }); });
    setNote('open');
    const say = (text) => {
        if (noteText.textContent === text) return;
        noteText.textContent = text;
        if (note.dataset.state !== 'pinned') setNote('open'); // opened with "?": stays open
    };
    const ago = (iso) => {
        const seconds = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000);
        if (seconds < 60) return 'just now';
        if (seconds < 3600) return `${Math.floor(seconds / 60)} min ago`;
        return new Date(iso).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    };
    // Colour by how full a building is (blue when no limit is set).
    const level = (count, capacity) => {
        if (!count) return { color: '#8f98a3', label: 'Empty' };
        if (!capacity) return { color: '#2f5fd0', label: 'No limit set' };
        const ratio = count / capacity;
        if (ratio > 1) return { color: '#b3261e', label: 'Over capacity' };
        if (ratio >= .8) return { color: '#e2531e', label: 'Nearly full' };
        if (ratio >= .5) return { color: '#c98500', label: 'Busy' };
        return { color: '#1f8a4c', label: 'Room to spare' };
    };
    const nameOf = (id) => (buildings.find((b) => b.id === id) || {}).name || 'Building';

    // ---------- map ----------
    if (!window.L) { say('The map could not load (no internet?). The lists still work.'); }
    const map = window.L ? L.map(mapBox, { zoomControl: false }) : null;
    if (map) L.control.zoom({ position: 'bottomright' }).addTo(map); // the tool strip has the left side
    let buildingLayer = null, osmLayer = null, setupMode = false, heatLayer = null;
    // Map view: "status" colours buildings by how full they are; "heat" glows where the people are. Remembered here.
    let view = 'status';
    try { const saved = localStorage.getItem('occ-map-view'); if (saved === 'heat' || saved === 'area') view = saved; } catch (_) { /* storage blocked */ }
    // Heat map settings (like a heat-mapping tool): colours, size, opacity, threshold. Remembered in this browser.
    const HEAT_STYLES = {
        classic: { label: 'Classic', stops: { 0.25: '#22c55e', 0.55: '#facc15', 0.8: '#f97316', 1: '#dc2626' } },
        thermal: { label: 'Blue to red', stops: { 0.2: '#2c7bb6', 0.45: '#00a6ca', 0.65: '#f9d057', 0.85: '#f29e2e', 1: '#d7191c' } },
        single: { label: 'Single colour', stops: { 0: '#dc2626', 1: '#dc2626' } },
    };
    // Defaults match the original look: one glow per building, sized by zoom (spreading over buildings is opt-in; it merges busy campuses into one blob).
    const HEAT_DEFAULTS = { style: 'thermal', radius: 42, autoRadius: true, opacity: 85, threshold: 0, spread: false, hideLabels: false, hideOutlines: false };
    let heatPrefs = { ...HEAT_DEFAULTS };
    try { heatPrefs = { ...HEAT_DEFAULTS, ...JSON.parse(localStorage.getItem('occ-heat-2') || '{}') }; } catch (_) { /* storage blocked or bad data */ }
    if (!HEAT_STYLES[heatPrefs.style]) heatPrefs.style = HEAT_DEFAULTS.style;
    // Glow size in screen pixels; "grow with zoom" keeps it the same size on the ground (set at zoom 17).
    const heatRadius = () => heatPrefs.autoRadius && map ? Math.round(Math.max(18, Math.min(70, (map.getZoom() - 14) * 14)) * heatPrefs.radius / 42) : heatPrefs.radius;
    // Points across a building's outline, about one glow apart, so the heat takes the building's shape.
    function spreadPoints(polygon, spacing) {
        const ring = polygon.coordinates[0].map(([lng, lat]) => map.latLngToLayerPoint([lat, lng]));
        const xs = ring.map((p) => p.x), ys = ring.map((p) => p.y);
        const inside = (x, y) => { let hit = false; for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) { const a = ring[i], b = ring[j]; if ((a.y > y) !== (b.y > y) && x < (b.x - a.x) * (y - a.y) / (b.y - a.y) + a.x) hit = !hit; } return hit; };
        const step = Math.max(6, spacing), out = [];
        for (let x = Math.min(...xs) + step / 2; x < Math.max(...xs); x += step) {
            for (let y = Math.min(...ys) + step / 2; y < Math.max(...ys); y += step) if (inside(x, y)) { const ll = map.layerPointToLatLng([x, y]); out.push([ll.lat, ll.lng]); }
        }
        return out.length ? out.slice(0, 60) : [centroid(polygon)];
    }
    // Where each building's count label was dragged to (this browser only), by building id.
    let labelSpots = {};
    try { labelSpots = JSON.parse(localStorage.getItem('occ-label-spots') || '{}') || {}; } catch (_) { /* storage blocked or bad data */ }
    const insidePolygon = (polygon, lat, lng) => { const ring = polygon.coordinates[0]; let hit = false; for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) { const [xi, yi] = ring[i], [xj, yj] = ring[j]; if ((yi > lat) !== (yj > lat) && lng < (xj - xi) * (lat - yi) / (yj - yi) + xi) hit = !hit; } return hit; };
    // A building's spot: where its label was dragged (if still inside the building), else its middle.
    const buildingSpot = (b) => { const spot = labelSpots[b.id]; return spot && insidePolygon(b.polygon, spot[0], spot[1]) ? spot : centroid(b.polygon); };
    const saveLabelSpots = () => { try { localStorage.setItem('occ-label-spots', JSON.stringify(labelSpots)); } catch (_) { /* storage blocked */ } };
    // Simulation: made-up counts (only in this browser). realSnapshot holds the live data meanwhile.
    let simulating = false, realSnapshot = null, simCounts = {}, simGrounds = 0;
    // Look back: a saved day being replayed ({ date, samples, index, hourly }); liveSnapshot keeps the live data meanwhile.
    let lookBack = null, liveSnapshot = null;
    let areaPoints = [], areaLayer = null, areaDots = true; // Area heat (Beta): simulated positions [lat, lng, person]
    let colourDots = true; // Area heat dots coloured by sex, ringed when needing assistance
    if (map) {
        // A quiet base map (OpenStreetMap, toned down in CSS: .occ-map .leaflet-tile-pane), so building colours and the heat glow stand out.
        const theme = document.body.dataset.theme;
        const darkMap = theme === 'dark' || (theme !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches);
        // Background maps (Layers button): OpenStreetMap shown soft, standard or dark (CSS filters, see
        // .occ-map.base-*), or Esri satellite imagery. Remembered in this browser.
        const osmTiles = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 20, maxNativeZoom: 19, attribution: '&copy; OpenStreetMap contributors' });
        const satelliteTiles = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: 20, maxNativeZoom: 19, attribution: 'Imagery &copy; Esri, Maxar, Earthstar Geographics' });
        window.campusOccBase = (name) => {
            const base = ['soft', 'standard', 'dark', 'satellite'].includes(name) ? name : 'soft';
            ['soft', 'standard', 'dark', 'satellite'].forEach((key) => mapBox.classList.toggle(`base-${key}`, key === base));
            if (base === 'satellite') { map.removeLayer(osmTiles); satelliteTiles.addTo(map); } else { map.removeLayer(satelliteTiles); osmTiles.addTo(map); }
            try { localStorage.setItem('occ-basemap', base); } catch (_) { /* storage blocked */ }
            document.querySelectorAll('input[name="occ_base"]').forEach((radio) => { radio.checked = radio.value === base; });
        };
        let savedBase = 'soft';
        try { savedBase = localStorage.getItem('occ-basemap') || 'soft'; } catch (_) { /* storage blocked */ }
        window.campusOccBase(savedBase);
        if (fence) {
            // Dim everything outside the campus fence.
            const rings = (fence.type === 'MultiPolygon' ? fence.coordinates.map((polygon) => polygon[0]) : [fence.coordinates[0]]).map((ring) => ring.map(([lng, lat]) => [lat, lng]));
            L.polygon([[[85, -180], [85, 180], [-85, 180], [-85, -180]], ...rings], { stroke: false, fillColor: darkMap ? '#000' : '#1d1c21', fillOpacity: darkMap ? 0.35 : 0.14, interactive: false }).addTo(map);
            // The buffer zone (staff only): a band outside the fence where a phone keeps its last side (assets/js/fence-buffer.js).
            if (window.fenceBufferRing) rings.forEach((ring) => L.polygon([fenceBufferRing(ring, FENCE_BUFFER), ring], { color: '#d08a1e', weight: 1.5, opacity: 0.8, dashArray: '6 5', fillColor: '#e0a43a', fillOpacity: 0.2, interactive: false }).bindTooltip(`Buffer zone (${FENCE_BUFFER} m): a phone here keeps its last side`, { sticky: true }).addTo(map));
            L.geoJSON(fence, { style: { color: '#b85f66', weight: 2.5, fillOpacity: 0, interactive: false } }).addTo(map);
        }
        osmLayer = L.layerGroup().addTo(map);
        buildingLayer = L.layerGroup().addTo(map);
        const all = [fence, ...osmBuildings.map((b) => b.polygon), ...buildings.map((b) => b.polygon)].filter(Boolean);
        if (all.length) map.fitBounds(L.geoJSON({ type: 'FeatureCollection', features: all.map((g) => ({ type: 'Feature', geometry: g, properties: {} })) }).getBounds(), { padding: [20, 20] });
        else map.setView([12.8797, 121.774], 5);
    }
    // The map fills the screen below the header and stats, however tall they wrap (see --occ-map-top in style.css).
    function fitMapHeight() {
        document.documentElement.style.setProperty('--occ-map-top', `${Math.round(mapBox.getBoundingClientRect().top + window.scrollY)}px`);
        if (map) map.invalidateSize();
    }
    fitMapHeight();
    window.removeEventListener('resize', window.campusOccFit || (() => {}));
    window.campusOccFit = fitMapHeight;
    window.addEventListener('resize', fitMapHeight);
    const centroid = (polygon) => { const ring = polygon.coordinates[0]; return ring.reduce((sum, [lng, lat]) => [sum[0] + lat / ring.length, sum[1] + lng / ring.length], [0, 0]); };
    // An OSM outline that is already set up as a building (same spot) isn't drawn twice.
    const isSetUp = (polygon) => { const [lat, lng] = centroid(polygon); return buildings.some((b) => { const [blat, blng] = centroid(b.polygon); return Math.abs(blat - lat) < 0.00004 && Math.abs(blng - lng) < 0.00004; }); };

    function drawMap() {
        if (!map) return;
        osmLayer.clearLayers();
        buildingLayer.clearLayers();
        const heat = (view === 'heat' || view === 'area') && !setupMode; // buildings as quiet outlines
        $('.occ-mix-legend').hidden = !(view === 'area' && !setupMode && areaDots && colourDots && (areaPoints.length || (snapshot.areaCells || []).length));
        if (heatLayer) { map.removeLayer(heatLayer); heatLayer = null; }
        if (areaLayer) { map.removeLayer(areaLayer); areaLayer = null; }
        if (view === 'area' && !setupMode && window.L && L.heatLayer) drawArea();
        if (view === 'heat' && !setupMode && window.L && L.heatLayer) {
            // Each building glows as strongly as its crowd compared with the busiest building, spread over its outline.
            const zoom = map.getZoom();
            const radius = heatRadius();
            const busiest = Math.max(1, ...buildings.map((b) => whoCount(b.id)));
            const points = [];
            buildings.forEach((b) => {
                const weight = whoCount(b.id) / busiest;
                if (!weight || weight * 100 < heatPrefs.threshold) return;
                (heatPrefs.spread ? spreadPoints(b.polygon, radius * 0.8) : [buildingSpot(b)]).forEach(([lat, lng]) => points.push([lat, lng, weight]));
            });
            // People on campus but not placed in a building (gate scans only): a soft glow over the campus grounds,
            // so the map shows that people are here even without building readers or phone areas.
            if (whoGrounds() > 0 && fence) {
                const groundsWeight = 0.45 * Math.min(1, whoGrounds() / Math.max(5, busiest));
                const polygons = fence.type === 'MultiPolygon' ? fence.coordinates.map((rings) => ({ coordinates: rings })) : [{ coordinates: fence.coordinates }];
                polygons.forEach((polygon) => spreadPoints(polygon, radius * 1.1).forEach(([lat, lng]) => points.push([lat, lng, groundsWeight])));
            }
            // maxZoom = the current zoom: full strength at every zoom (the layer is redrawn on zoom anyway).
            heatLayer = L.heatLayer(points, { radius, blur: Math.round(radius * 0.62), max: 1, minOpacity: 0.3, maxZoom: zoom, gradient: HEAT_STYLES[heatPrefs.style].stops }).addTo(map);
            if (heatLayer._canvas) heatLayer._canvas.style.opacity = heatPrefs.opacity / 100;
        }
        osmBuildings.forEach((item) => {
            if (isSetUp(item.polygon)) return;
            const layer = L.geoJSON(item.polygon, { style: { color: '#8f98a3', weight: 1, dashArray: setupMode ? '4 3' : null, fillColor: '#c9ced4', fillOpacity: setupMode ? 0.45 : 0.18 }, interactive: setupMode });
            if (setupMode) {
                layer.bindTooltip(`${esc(item.name || 'Unnamed building')} · click to set up`, { sticky: true, direction: 'top', offset: [0, -14] });
                layer.on('click', () => openSetup({ id: 0, name: item.name, capacity: 0, readers: [], polygon: item.polygon }));
            }
            layer.addTo(osmLayer);
        });
        buildings.forEach((building) => {
            const count = snapshot.byBuilding[building.id] || 0;
            const { color, label } = level(count, building.capacity);
            const layer = L.geoJSON(building.polygon, { style: heat ? { color: '#5b6470', weight: heatPrefs.hideOutlines ? 0 : 1.5, fillOpacity: 0 } : { color, weight: 2.5, fillColor: color, fillOpacity: count ? 0.55 : 0.22 } });
            layer.bindTooltip(() => buildingTip(building), { sticky: true, direction: 'top', offset: [0, -14], className: 'occ-building-tip' });
            layer.on('click', () => setupMode ? openSetup(building) : focusBuilding(building.id));
            layer.addTo(buildingLayer);
            if (heat && (heatPrefs.hideLabels || view === 'area')) return;
            // The building's spot (its count label, and the centre of its heat glow) can be dragged anywhere inside
            // the building, e.g. to where people actually gather. Remembered in this browser; double-click puts it back.
            const tag = L.marker(buildingSpot(building), { draggable: !setupMode, keyboard: false, title: 'Drag to move within the building · double-click to put back', zIndexOffset: 500,
                icon: L.divIcon({ className: 'occ-label', html: `<span style="--c:${heat ? (filtered() ? NEED_INFO.pwd[1] : '#2a292e') : color}">${heat ? whoCount(building.id) : count}</span>`, iconSize: null }) }).addTo(buildingLayer);
            let dragFrom = null, lastInside = null;
            tag.on('dragstart', () => { dragFrom = lastInside = tag.getLatLng(); });
            // It can't leave the building: past the outline it stops at the last spot inside.
            tag.on('drag', () => {
                const { lat, lng } = tag.getLatLng();
                if (insidePolygon(building.polygon, lat, lng)) lastInside = tag.getLatLng(); else tag.setLatLng(lastInside);
            });
            tag.on('dragend', () => {
                // A click with a slightly moving mouse is not a drag: under 10 px, the spot stays where it was.
                if (dragFrom && map.latLngToContainerPoint(dragFrom).distanceTo(map.latLngToContainerPoint(tag.getLatLng())) < 10) { tag.setLatLng(dragFrom); return; }
                const { lat, lng } = tag.getLatLng();
                labelSpots[building.id] = [lat, lng];
                saveLabelSpots();
                if (view === 'heat') drawMap(); // the glow moves with it
            });
            tag.on('dblclick', (event) => { L.DomEvent.stop(event.originalEvent); delete labelSpots[building.id]; saveLabelSpots(); drawMap(); });
            tag.on('click', () => setupMode ? openSetup(building) : focusBuilding(building.id));
        });
    }
    /** Hovering a building: how many, and the totals by sex and needing assistance (counts only, no names). */
    function buildingTip(building) {
        const count = snapshot.byBuilding[building.id] || 0;
        const { label } = level(count, building.capacity);
        const counts = tally((snapshot.people || []).filter((p) => p.buildingId === building.id));
        const dot = (colour, ring) => `<i class="occ-dot${ring ? ' is-ring' : ''}" style="--c:${colour}"></i>`;
        const mix = count ? `<span class="occ-tip-mix">${dot(SEX_COLOURS.male)}${counts.male} male ${dot(SEX_COLOURS.female)}${counts.female} female${counts.other ? ` ${dot(SEX_COLOURS.other)}${counts.other} not given` : ''}</span>`
            + ((seeNeeds || simulating) && counts.assist ? `<span class="occ-tip-mix">${dot(NEED_INFO.pwd[1], true)}${counts.assist} need${counts.assist === 1 ? 's' : ''} assistance${Object.keys(counts.needs).length ? ` (${Object.entries(counts.needs).map(([need, n]) => `${n} ${NEED_INFO[need][0]}`).join(', ')})` : ''}</span>` : '') : '';
        return `<strong>${esc(building.name)}</strong><br>${count}${building.capacity ? ` / ${building.capacity}` : ''} people · ${label}${mix ? `<br>${mix}` : ''}`;
    }
    function focusBuilding(id) {
        const building = buildings.find((b) => b.id === id);
        if (!building || !map) return;
        map.flyToBounds(L.geoJSON(building.polygon).getBounds(), { padding: [80, 80], maxZoom: 19, duration: 0.6 });
        document.querySelectorAll('[data-building-row]').forEach((row) => row.classList.toggle('is-focused', Number(row.dataset.buildingRow) === id));
        const count = snapshot.byBuilding[id] || 0;
        say(`${building.name}: ${count}${building.capacity ? ` of ${building.capacity}` : ''} people inside.`);
        openGroup({ kind: 'building', id });
    }

    // ---------- lists ----------
    function renderTiles() {
        $('[data-occ-total]').textContent = snapshot.total;
        const peopleText = (roles) => `${roles?.Student ?? 0} student${(roles?.Student ?? 0) === 1 ? '' : 's'} · ${roles?.Employee ?? 0} employee${(roles?.Employee ?? 0) === 1 ? '' : 's'}`;
        $('[data-occ-roles]').textContent = peopleText(snapshot.byRole);
        if ($('[data-occ-off]')) {
            $('[data-occ-off]').textContent = snapshot.offCampus ?? 0;
            $('[data-occ-off-roles]').textContent = peopleText(snapshot.offByRole);
        }
        $('[data-occ-in]').textContent = snapshot.inBuildings;
        $('[data-occ-grounds]').textContent = snapshot.grounds;
        $('[data-occ-over]').textContent = snapshot.overCapacity;
        if ($('[data-occ-phones]')) $('[data-occ-phones]').textContent = snapshot.phones ?? 0;
        $('[data-occ-updated]').textContent = simulating ? 'Simulation · paused' : lookBack ? 'History · live paused' : `Live · ${new Date(snapshot.at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`;
        $('[data-occ-live]').classList.toggle('is-sim', simulating);
        $('[data-occ-live]').classList.toggle('is-history', !!lookBack);
        // On paper: which moment this is.
        const moment = new Date(snapshot.at);
        $('[data-occ-print-when]').textContent = simulating ? 'Simulated crowds (made-up numbers, not real counts)'
            : snapshot.dayHeat ? `Whole day, ${moment.toLocaleDateString([], { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })}: the busiest each place reached`
            : snapshot.history ? `Saved counts for ${moment.toLocaleDateString([], { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })}, ${moment.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}${snapshot.emergency ? ' · during an emergency' : ''}`
            : `Live counts at ${moment.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}, ${moment.toLocaleDateString([], { month: 'long', day: 'numeric', year: 'numeric' })}`;
        if (simulating) $('[data-occ-roles]').textContent = 'Simulated crowd';
    }
    function renderBuildings() {
        const list = $('[data-occ-buildings]');
        if (!buildings.length) {
            list.innerHTML = `<li class="occ-empty"><strong>No buildings set up yet</strong><span>${canSetup ? 'Click <b>Set up buildings</b>, then click a building on the map.' : 'Ask an administrator or DRRM to set up buildings.'}</span></li>`;
            return;
        }
        const rows = buildings.map((b) => ({ ...b, count: snapshot.byBuilding[b.id] || 0 })).sort((a, b) => b.count - a.count || a.name.localeCompare(b.name));
        list.innerHTML = rows.map((b) => {
            const { color, label } = level(b.count, b.capacity);
            const width = b.capacity ? Math.min(100, Math.round(b.count / b.capacity * 100)) : (b.count ? 100 : 0);
            return `<li><button type="button" class="occ-building" data-building-row="${b.id}" style="--c:${color}">
                <span class="occ-building-main"><strong>${esc(b.name)}</strong><small>${label}${b.readers.length ? '' : ' · no door readers yet'}</small></span>
                <span class="occ-building-count"><b>${b.count}</b>${b.capacity ? `<small>/ ${b.capacity}</small>` : ''}</span>
                <span class="occ-bar" aria-hidden="true"><i style="width:${width}%"></i></span></button></li>`;
        }).join('') + `<li><button type="button" class="occ-building is-grounds" data-grounds-row style="--c:#8a8f98">
                <span class="occ-building-main"><strong>On the grounds</strong><small>On campus, not in a building</small></span>
                <span class="occ-building-count"><b>${snapshot.grounds || 0}</b></span></button></li>`;
        list.querySelector('[data-grounds-row]').addEventListener('click', () => openGroup({ kind: 'grounds' }));
        list.querySelectorAll('[data-building-row]').forEach((row) => row.addEventListener('click', () => focusBuilding(Number(row.dataset.buildingRow))));
    }
    function renderReaders() {
        const list = $('[data-occ-readers]');
        if (!readers.length) { list.innerHTML = '<li class="occ-empty"><strong>No scans yet</strong></li>'; return; }
        // Icon (gate or building door), name and what it counts, then today's entries and exits as two small figures.
        list.innerHTML = readers.map((r) => `<li class="occ-reader"><span class="occ-reader-icon is-${r.kind}" title="${r.kind === 'gate' ? 'Campus gate' : 'Building door'}">${r.kind === 'gate' ? '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 21V8l8-5 8 5v13M9 21v-6h6v6"/></svg>' : '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 21V5a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v16M15 10h4a1 1 0 0 1 1 1v10M2.5 21h19"/></svg>'}</span>
            <span class="occ-person-main" title="${esc(r.name)}"><strong>${esc(r.name)}</strong><small>${r.kind === 'gate' ? 'Campus gate' : 'Door of ' + esc(r.buildingName)}${r.lastScan ? ' · last tap ' + ago(r.lastScan) : ''}</small></span>
            <span class="occ-reader-counts" aria-label="Today: ${r.entriesToday} in, ${r.exitsToday} out"><span><b>${r.entriesToday}</b><small>in</small></span><span><b>${r.exitsToday}</b><small>out</small></span></span></li>`).join('');
    }
    function renderChart() {
        // Live: today so far. Looking back: that day's busiest count per hour (hours with nothing saved stay empty).
        const hours = snapshot.hourly;
        const counted = hours.filter((value) => value !== undefined);
        const most = counted.length ? Math.max(...counted) : 0;
        const peak = Math.max(1, most);
        const peakHour = hours.indexOf(most);
        const nowHour = snapshot.history ? snapshot.hourIndex : hours.length - 1;
        const label = (h) => new Date(2000, 0, 1, h).toLocaleTimeString([], { hour: 'numeric' });
        $('[data-occ-chart-title]').textContent = snapshot.history ? `On campus · ${new Date(snapshot.at).toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' })}` : 'On campus today';
        $('[data-occ-peak]').innerHTML = most ? `Peak ${most} people around ${label(peakHour)}${snapshot.history ? '<span class="occ-chart-hint"> · click an hour to see it</span>' : ''}` : snapshot.history ? 'Nobody was counted on this day' : 'No one has been on campus yet today';
        $('[data-occ-chart]').classList.toggle('is-history', !!snapshot.history);
        $('[data-occ-chart]').innerHTML = Array.from({ length: 24 }, (_, h) => {
            const value = hours[h];
            const future = value === undefined;
            return `<div class="occ-col${future ? ' is-future' : ''}${h === nowHour ? ' is-now' : ''}" data-hour="${h}" title="${label(h)}: ${future ? (snapshot.history ? 'nothing saved' : '—') : `${value} on campus`}">
                <span class="occ-col-bar" style="height:${future ? 0 : Math.max(value ? 4 : 0, value / peak * 100)}%"><b>${future || !value ? '' : value}</b></span><small>${h % 3 === 0 ? label(h) : ''}</small></div>`;
        }).join('');
    }
    function renderAll() { renderTiles(); renderBuildings(); renderReaders(); renderChart(); drawMap(); renderGroup(); }

    // ---------- tabs ----------
    const tabs = [...document.querySelectorAll('.occ-tabs [role="tab"]')];
    tabs.forEach((tab) => tab.addEventListener('click', () => tabs.forEach((other) => {
        other.setAttribute('aria-selected', String(other === tab));
        document.getElementById(other.getAttribute('aria-controls')).hidden = other !== tab;
    })));

    // ---------- live updates every 20 seconds (paused while the tab is hidden) ----------
    async function refresh() {
        if (document.hidden || !document.body.contains(mapBox)) return;
        try {
            const response = await fetch('occupancy.php?data=1', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            if (!response.ok) return;
            const data = await response.json();
            readers = data.readers;
            if (lookBack) { liveSnapshot = data.snapshot; return; }
            if (simulating) { realSnapshot = data.snapshot; return; }
            snapshot = data.snapshot;
            renderAll();
        } catch (_) { /* offline for a moment: try again next time */ }
    }
    if (window.campusOccTimer) clearInterval(window.campusOccTimer);
    window.campusOccTimer = setInterval(refresh, 20000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });

    // ---------- setting up buildings ----------
    const setupButton = $('[data-occ-setup]');
    const dialog = document.getElementById('occ-building-dialog');
    function openSetup(building) {
        if (!dialog) return;
        const form = $('[data-occ-form]', dialog);
        form.reset();
        form.elements.id.value = building.id || 0;
        form.elements.polygon.value = JSON.stringify(building.polygon);
        form.elements.name.value = building.name || '';
        form.elements.capacity.value = building.capacity || '';
        $('#occ-dialog-title').textContent = building.id ? `Edit ${building.name}` : 'Set up building';
        $('[data-occ-delete]', dialog).hidden = !building.id;
        $('[data-occ-error]', dialog).hidden = true;
        const chosen = new Set((building.readers || []).map((r) => r.toLowerCase()));
        const options = [...new Map([...readers.map((r) => r.name), ...(building.readers || [])].map((name) => [name.toLowerCase(), name])).values()];
        $('[data-occ-reader-options]', dialog).innerHTML = options.length ? options.map((name) => {
            const owner = readers.find((r) => r.name.toLowerCase() === name.toLowerCase() && r.buildingId && r.buildingId !== building.id);
            return `<label class="occ-reader-option${owner ? ' is-taken' : ''}"><input type="checkbox" name="readers[]" value="${esc(name)}" ${chosen.has(name.toLowerCase()) ? 'checked' : ''} ${owner ? 'disabled' : ''}>
                <span><strong>${esc(name)}</strong><small>${owner ? `Used by ${esc(owner.buildingName)}` : (readers.find((r) => r.name === name)?.kind === 'gate' ? 'Currently a campus gate' : 'This building')}</small></span></label>`;
        }).join('') : '<p class="occ-reader-hint">No readers have scanned yet. Add the reader name below.</p>';
        dialog.showModal();
        form.elements.name.focus();
    }
    if (dialog) {
        const form = $('[data-occ-form]', dialog);
        dialog.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => dialog.close()));
        dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
        $('[data-occ-add-reader]', dialog).addEventListener('click', () => {
            const input = $('[data-occ-new-reader]', dialog);
            const name = input.value.trim();
            if (!name) return;
            const label = document.createElement('label');
            label.className = 'occ-reader-option';
            label.innerHTML = `<input type="checkbox" name="readers[]" value="${esc(name)}" checked><span><strong>${esc(name)}</strong><small>New reader</small></span>`;
            const box = $('[data-occ-reader-options]', dialog);
            if (box.querySelector('p')) box.innerHTML = '';
            box.appendChild(label);
            input.value = '';
        });
        $('[data-occ-new-reader]', dialog).addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); $('[data-occ-add-reader]', dialog).click(); } });
        const send = async (body) => {
            body.append('_csrf', csrf);
            const response = await fetch('occupancy.php', { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const data = await response.json().catch(() => ({ ok: false, message: 'The server did not answer. Try again.' }));
            if (!data.ok) throw new Error(data.message || 'Could not save.');
            return data;
        };
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const body = new FormData(form);
            body.append('action', 'save_building');
            try {
                const data = await send(body);
                buildings = data.buildings;
                dialog.close();
                say(`Saved ${form.elements.name.value}.`);
                await refresh();
                renderAll();
            } catch (error) {
                const box = $('[data-occ-error]', dialog);
                box.textContent = error.message;
                box.hidden = false;
            }
        });
        const removeButton = $('[data-occ-delete]', dialog);
        let armed = false;
        removeButton.addEventListener('click', async () => {
            if (!armed) { armed = true; removeButton.textContent = 'Click again to remove'; setTimeout(() => { armed = false; removeButton.textContent = 'Remove building'; }, 3500); return; }
            const body = new FormData();
            body.append('action', 'delete_building');
            body.append('id', form.elements.id.value);
            try {
                const data = await send(body);
                buildings = data.buildings;
                dialog.close();
                say('Building removed.');
                await refresh();
                renderAll();
            } catch (error) { say(error.message); }
        });
    }
    if (setupButton) setupButton.addEventListener('click', () => {
        setupMode = !setupMode;
        setupButton.setAttribute('aria-pressed', String(setupMode));
        setupButton.querySelector('span').textContent = setupMode ? 'Done setting up' : 'Set up buildings';
        mapBox.classList.toggle('is-setup', setupMode);
        say(setupMode ? (osmBuildings.length ? 'Click a grey building to set it up, or a coloured one to edit it.' : 'Load buildings and roads in the Map Manager first.') : 'Buildings are coloured by how full they are. Click one for details.');
        drawMap();
    });

    // ---------- map view: capacity colours or heat map ----------
    const statusText = () => view === 'area'
        ? (areaPoints.length ? `Area heat (Beta): ${areaPoints.length} simulated people. Redder means more people close together.` : areaLiveText())
        : view === 'heat' ? `Heat map${filtered() ? ` (showing: ${showSummary()})` : ''}: brighter and redder where more people are. Click a building for the list.` : 'Buildings are coloured by how full they are. Click one for the list of people.';
    function areaLiveText() {
        const placed = (snapshot.areaCells || []).reduce((sum, cell) => sum + cell[2], 0);
        const missing = snapshot.areaMissing || 0;
        if (!placed) return `Area heat (Beta): no phone areas yet. ${snapshot.total ? `${snapshot.total} on campus, but their phones haven't reported an area (they appear once they open the app on campus).` : 'Nobody is on campus right now.'} Simulate > Area crowd tries it out.`;
        return `Area heat (Beta): ${placed} ${placed === 1 ? 'person' : 'people'} placed by their phones (~25 m areas, last 30 min)${missing ? `; ${missing} more on campus without a phone area` : ''}. Redder means more people close together.`;
    }
    function setView(next) {
        view = next;
        try { localStorage.setItem('occ-map-view', view); } catch (_) { /* storage blocked */ }
        document.querySelectorAll('input[name="occ_view"]').forEach((radio) => { radio.checked = radio.value === view; });
        const glowView = view === 'heat' || view === 'area';
        $('.occ-heat-legend').hidden = !glowView;
        $('[data-occ-heat-tools]').hidden = !glowView;
        // The strip shows the view, and Heat settings only works for the two heat views.
        document.querySelectorAll('[data-occ-view-btn]').forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.occViewBtn === view)));
        const stripHeat = $('[data-occ-strip-heat]');
        stripHeat.disabled = !glowView;
        stripHeat.dataset.tipDesc = glowView ? 'Colours, glow size, and which people to show.' : 'For the Heat map and Area heat views.';
        if (!glowView) showHeatPanel(false);
        $('.occ-status-legend').hidden = glowView;
        if (!setupMode) say(statusText());
        drawMap();
    }
    document.querySelectorAll('input[name="occ_view"]').forEach((radio) => radio.addEventListener('change', () => setView(radio.value)));

    // ---------- heat map settings ----------
    const heatTools = $('[data-occ-heat-tools]'), heatPanel = $('[data-occ-heat-panel]'), heatToggle = $('[data-occ-heat-toggle]');
    function showHeatPanel(open) {
        heatPanel.hidden = !open;
        heatToggle.setAttribute('aria-expanded', String(open));
        $('[data-occ-strip-heat]').setAttribute('aria-expanded', String(open));
    }
    function syncHeatControls() {
        heatPanel.querySelectorAll('[data-heat]').forEach((input) => {
            const key = input.dataset.heat;
            if (input.type === 'radio') input.checked = input.value === heatPrefs[key];
            else if (input.type === 'checkbox') input.checked = !!heatPrefs[key];
            else input.value = heatPrefs[key];
        });
        heatPanel.querySelector('[data-heat-out="radius"]').textContent = `${heatPrefs.radius} px`;
        heatPanel.querySelector('[data-heat-out="opacity"]').textContent = `${heatPrefs.opacity}%`;
        heatPanel.querySelector('[data-heat-out="threshold"]').textContent = heatPrefs.threshold ? `${heatPrefs.threshold}%` : 'Off';
        const stops = Object.entries(HEAT_STYLES[heatPrefs.style].stops).sort((a, b) => a[0] - b[0]).map(([at, colour]) => `${colour} ${Math.round(at * 100)}%`);
        $('.occ-heat-scale').style.background = heatPrefs.style === 'single' ? 'linear-gradient(90deg, rgba(220, 38, 38, .15), #dc2626)' : `linear-gradient(90deg, ${stops.join(', ')})`;
    }
    heatPanel.addEventListener('input', (event) => {
        const key = event.target.dataset.heat;
        if (!key) return;
        heatPrefs[key] = event.target.type === 'checkbox' ? event.target.checked : event.target.type === 'radio' ? event.target.value : Number(event.target.value);
        try { localStorage.setItem('occ-heat-2', JSON.stringify(heatPrefs)); } catch (_) { /* storage blocked */ }
        syncHeatControls();
        drawMap();
    });
    $('[data-occ-heat-reset]').addEventListener('click', () => {
        heatPrefs = { ...HEAT_DEFAULTS };
        try { localStorage.removeItem('occ-heat-2'); } catch (_) { /* storage blocked */ }
        syncHeatControls();
        show = JSON.parse(JSON.stringify(SHOW_DEFAULT));
        applyShow(); // redraws the map
    });
    heatToggle.addEventListener('click', () => showHeatPanel(heatPanel.hidden));
    $('[data-occ-heat-close]').addEventListener('click', () => showHeatPanel(false));
    document.addEventListener('click', (event) => { if (!heatPanel.hidden && !heatTools.contains(event.target) && !event.target.closest('[data-occ-strip-heat]')) showHeatPanel(false); });
    if (window.L) L.DomEvent.disableClickPropagation(heatTools);
    syncHeatControls();
    // Layers: pick the background map.
    const baseBox = $('[data-occ-base]'), basePanel = $('[data-occ-base-panel]'), baseToggle = $('[data-occ-base-toggle]');
    const showBase = (open) => { basePanel.hidden = !open; baseToggle.setAttribute('aria-expanded', String(open)); };
    baseBox.hidden = !map;
    if (map) L.DomEvent.disableClickPropagation(baseBox);
    baseToggle.addEventListener('click', () => showBase(basePanel.hidden));
    basePanel.addEventListener('change', (event) => { if (event.target.name === 'occ_base') { window.campusOccBase(event.target.value); showBase(false); } });
    document.addEventListener('click', (event) => { if (!basePanel.hidden && !baseBox.contains(event.target)) showBase(false); });
    // "Campus" button: back to the whole campus.
    const fitButton = $('[data-occ-fit]');
    fitButton.hidden = !map;
    if (map) {
        L.DomEvent.disableClickPropagation(fitButton);
        fitButton.addEventListener('click', () => {
            const all = [fence, ...buildings.map((b) => b.polygon)].filter(Boolean);
            if (all.length) map.flyToBounds(L.geoJSON({ type: 'FeatureCollection', features: all.map((g) => ({ type: 'Feature', geometry: g, properties: {} })) }).getBounds(), { padding: [30, 30], duration: 0.6 });
        });
    }
    // ---------- more room for the map: hide the list on the right, or full screen ----------
    const layout = document.querySelector('.occ-layout'), viewTools = $('[data-occ-view-tools]');
    const sideToggle = $('[data-occ-side-toggle]'), fsButton = $('[data-occ-fullscreen]');
    if (map) L.DomEvent.disableClickPropagation(viewTools);
    function setSideHidden(hidden) {
        layout.classList.toggle('is-side-hidden', hidden);
        sideToggle.setAttribute('aria-pressed', String(hidden));
        sideToggle.dataset.tip = hidden ? 'Show the list on the right' : 'Hide the list on the right';
        sideToggle.setAttribute('aria-label', sideToggle.dataset.tip);
        try { localStorage.setItem('occ-side-hidden', hidden ? '1' : '0'); } catch (_) { /* storage blocked */ }
        // The list's column slides shut (CSS, about 0.35 s): keep the map filling it every frame.
        if (map) { const until = performance.now() + 420; const follow = () => { map.invalidateSize({ pan: false }); if (performance.now() < until) requestAnimationFrame(follow); }; requestAnimationFrame(follow); }
    }
    sideToggle.addEventListener('click', () => setSideHidden(!layout.classList.contains('is-side-hidden')));
    try { if (localStorage.getItem('occ-side-hidden') === '1') setSideHidden(true); } catch (_) { /* storage blocked */ }
    // Hide the note at the top of the map.
    const noteToggle = $('[data-occ-note-toggle]');
    function setNotesHidden(hidden) {
        document.querySelector('.occ-map-card').classList.toggle('is-notes-hidden', hidden);
        noteToggle.setAttribute('aria-pressed', String(hidden));
        noteToggle.dataset.tip = hidden ? 'Show map notes' : 'Hide map notes';
        noteToggle.setAttribute('aria-label', noteToggle.dataset.tip);
        try { localStorage.setItem('occ-notes-hidden', hidden ? '1' : '0'); } catch (_) { /* storage blocked */ }
    }
    noteToggle.addEventListener('click', () => setNotesHidden(noteToggle.getAttribute('aria-pressed') !== 'true'));
    try { if (localStorage.getItem('occ-notes-hidden') === '1') setNotesHidden(true); } catch (_) { /* storage blocked */ }
    // The list's left edge can be dragged wider or narrower (remembered).
    window.panelResize({ handle: $('[data-panel-resize]'), layout, panel: $('.occ-side'), cssVar: '--occ-side-w', storageKey: 'occ-side-w', min: 260, max: 560, edge: 'left',
        onResize: () => map?.invalidateSize({ pan: false }) });
    // One-letter shortcuts for the strip (shown in its hover tips), like Map Manager's: no modifier keys, not while typing.
    document.addEventListener('keydown', (event) => {
        if (event.ctrlKey || event.metaKey || event.altKey || event.repeat || event.key.length !== 1) return;
        if (event.target.closest?.('input, textarea, select, [contenteditable]') || document.querySelector('dialog[open]')) return;
        const tool = [...viewTools.querySelectorAll('[data-key]')].find((item) => item.dataset.key.toLowerCase() === event.key.toLowerCase());
        if (!tool || tool.disabled || tool.hidden || tool.closest('[hidden]')) return;
        event.preventDefault();
        hideStripTip();
        tool.click();
    });
    // Strip: the view buttons and Heat settings (its panel opens beside the strip).
    document.querySelectorAll('[data-occ-view-btn]').forEach((button) => button.addEventListener('click', () => setView(button.dataset.occViewBtn)));
    $('[data-occ-strip-heat]').addEventListener('click', () => showHeatPanel(heatPanel.hidden));
    // Hover tips for the strip, like Map Manager's: the tool's name and what it does, to its right. Kept inside the
    // map card so they also show in full screen.
    const stripTip = document.createElement('div');
    stripTip.className = 'mm-tip';
    stripTip.setAttribute('role', 'tooltip');
    stripTip.hidden = true;
    document.querySelector('.occ-map-card').append(stripTip);
    let tipTimer = 0, tipWarm = 0;
    const hideStripTip = () => { clearTimeout(tipTimer); if (!stripTip.hidden) tipWarm = Date.now(); stripTip.hidden = true; };
    function showStripTip(tool) {
        stripTip.innerHTML = '';
        const head = document.createElement('strong');
        head.textContent = tool.dataset.tip;
        if (tool.dataset.key) { const kbd = document.createElement('kbd'); kbd.textContent = tool.dataset.key; head.append(kbd); }
        stripTip.append(head);
        if (tool.dataset.tipDesc) { const desc = document.createElement('span'); desc.textContent = tool.dataset.tipDesc; stripTip.append(desc); }
        if (tool.disabled) { const note = document.createElement('em'); note.textContent = 'Not available in this view'; stripTip.append(note); }
        stripTip.hidden = false;
        const box = tool.getBoundingClientRect(), size = stripTip.getBoundingClientRect();
        stripTip.style.left = `${Math.round(box.right + 10)}px`;
        stripTip.style.top = `${Math.round(Math.max(8, Math.min(box.top + box.height / 2 - size.height / 2, window.innerHeight - size.height - 8)))}px`;
    }
    viewTools.addEventListener('pointerover', (event) => {
        const tool = event.target.closest('.occ-strip-tool');
        if (!tool || event.pointerType === 'touch') return;
        // Panels open beside the strip: no tip over them.
        if (!heatPanel.hidden || !$('[data-occ-base-panel]').hidden) return;
        clearTimeout(tipTimer);
        tipTimer = setTimeout(() => showStripTip(tool), Date.now() - tipWarm < 600 ? 0 : 300);
    });
    viewTools.addEventListener('pointerout', (event) => { if (!event.relatedTarget || !event.relatedTarget.closest?.('.occ-strip-tool')) hideStripTip(); });
    viewTools.addEventListener('focusin', (event) => { const tool = event.target.closest('.occ-strip-tool'); if (tool && tool.matches(':focus-visible')) showStripTip(tool); });
    viewTools.addEventListener('focusout', hideStripTip);
    viewTools.addEventListener('pointerdown', hideStripTip);
    // Simulate and Set up buildings in the strip press the header buttons, and show the same on / off state.
    document.querySelectorAll('[data-occ-rail-for]').forEach((railButton) => {
        const original = $(railButton.dataset.occRailFor);
        if (!original) { railButton.hidden = true; return; }
        const label = railButton.dataset.tip;
        railButton.addEventListener('click', () => original.click());
        const sync = () => {
            const on = original.getAttribute('aria-pressed') === 'true';
            railButton.setAttribute('aria-pressed', String(on));
            railButton.dataset.tip = on ? (original.textContent.trim() || label) : label;
            railButton.setAttribute('aria-label', railButton.dataset.tip);
        };
        new MutationObserver(sync).observe(original, { attributes: true, attributeFilter: ['aria-pressed'] });
        sync();
    });
    const mapCard = document.querySelector('.occ-map-card');
    fsButton.hidden = !mapCard.requestFullscreen;
    fsButton.addEventListener('click', () => {
        if (document.fullscreenElement) document.exitFullscreen(); else mapCard.requestFullscreen().catch(() => say('Full screen is not available in this browser.'));
    });
    document.addEventListener('fullscreenchange', () => {
        const on = document.fullscreenElement === mapCard;
        fsButton.setAttribute('aria-pressed', String(on));
        fsButton.dataset.tip = on ? 'Exit full screen (Esc)' : 'Full screen';
        fsButton.setAttribute('aria-label', fsButton.dataset.tip);
        $('[data-fs-icon]').setAttribute('d', on ? 'M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5' : 'M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5');
        setTimeout(fitMapHeight, 50); // the map takes the new size
    });

    // Labels shrink when zoomed out, so they never cover the buildings they count.
    const markFar = () => map.getContainer().classList.toggle('is-far', map.getZoom() < 17);
    if (map) { markFar(); map.on('zoomend', () => { markFar(); if (view === 'heat' || view === 'area') drawMap(); }); } // the glow follows the zoom level

    // ---------- Area heat (Beta): which parts of campus are crowded, from people's positions ----------
    // Live positions are not collected (phone locations stay on the phone), so this view runs on simulated
    // people placed inside the fence (Simulate > Area crowd).
    const fenceRings = () => !fence ? [] : (fence.type === 'MultiPolygon' ? fence.coordinates.map((polygon) => polygon[0]) : [fence.coordinates[0]]);
    const inFence = (lat, lng) => fenceRings().some((ring) => insidePolygon({ coordinates: [ring] }, lat, lng));
    const metersToLat = (m) => m / 111320;
    const metersToLng = (m, lat) => m / (111320 * Math.cos(lat * Math.PI / 180));
    const gaussian = () => { let u = 0, v = 0; while (!u) u = Math.random(); while (!v) v = Math.random(); return Math.sqrt(-2 * Math.log(u)) * Math.cos(2 * Math.PI * v); };
    function scatterPeople(count, pattern) {
        const corners = fenceRings().flat();
        if (!corners.length) return [];
        const lngs = corners.map((p) => p[0]), lats = corners.map((p) => p[1]);
        const box = { minLat: Math.min(...lats), maxLat: Math.max(...lats), minLng: Math.min(...lngs), maxLng: Math.max(...lngs) };
        const anywhere = () => {
            for (let i = 0; i < 300; i++) {
                const lat = box.minLat + Math.random() * (box.maxLat - box.minLat), lng = box.minLng + Math.random() * (box.maxLng - box.minLng);
                if (inFence(lat, lng)) return [lat, lng];
            }
            return null;
        };
        const out = [];
        if (pattern === 'even') {
            for (let i = 0; i < count; i++) { const p = anywhere(); if (p) out.push(p); }
            return out;
        }
        // Hotspots: 2–4 gathering spots of different sizes, plus some people spread out everywhere.
        const spots = Array.from({ length: 2 + Math.floor(Math.random() * 3) }, () => ({ at: anywhere(), size: 8 + Math.random() * 20, share: 0.4 + Math.random() }));
        const live = spots.filter((spot) => spot.at);
        const shares = live.reduce((sum, spot) => sum + spot.share, 0);
        for (let i = 0; i < count; i++) {
            if (!live.length || Math.random() < 0.18) { const p = anywhere(); if (p) out.push(p); continue; }
            let pick = Math.random() * shares, spot = live[0];
            for (const candidate of live) { if ((pick -= candidate.share) <= 0) { spot = candidate; break; } }
            for (let tries = 0; tries < 30; tries++) {
                const lat = spot.at[0] + metersToLat(gaussian() * spot.size), lng = spot.at[1] + metersToLng(gaussian() * spot.size, spot.at[0]);
                if (inFence(lat, lng)) { out.push([lat, lng]); break; }
            }
        }
        return out;
    }
    /** The most crowded spot: the person with the most others within 20 m (sampled for big crowds). */
    function busiestSpot(points) {
        if (points.length < 3) return null;
        const sample = points.length > 400 ? points.filter((_, i) => i % Math.ceil(points.length / 400) === 0) : points;
        let best = null;
        sample.forEach(([lat, lng]) => {
            const near = points.filter(([la, ln]) => Math.abs(la - lat) < metersToLat(20) && Math.abs(ln - lng) < metersToLng(20, lat) && L.latLng(lat, lng).distanceTo([la, ln]) <= 20);
            if (!best || near.length > best.count) best = { count: near.length, at: [near.reduce((s, p) => s + p[0], 0) / near.length, near.reduce((s, p) => s + p[1], 0) / near.length] };
        });
        return best;
    }
    function drawArea() {
        areaLayer = L.layerGroup().addTo(map);
        if (!areaPoints.length) { drawRealArea(); return; }
        const radius = heatRadius();
        // "Show" narrows the crowd to one group (by sex, or needing assistance); the glow is that group only.
        const shown = areaPoints.filter((p) => matchWho(p[2] || {}));
        // Density, relative to the most crowded spot: it is full red, and everywhere else is shaded against it
        // (so a big crowd doesn't turn the whole campus red). At least 3 people close together are needed for red.
        const spot = busiestSpot(shown);
        const glow = L.heatLayer(shown.map(([lat, lng]) => [lat, lng, 1]), { radius, blur: Math.round(radius * 0.75), max: Math.max(3, (spot ? spot.count : 3) * 0.8), minOpacity: 0.12, maxZoom: map.getZoom(), gradient: HEAT_STYLES[heatPrefs.style].stops }).addTo(areaLayer);
        if (glow._canvas) glow._canvas.style.opacity = heatPrefs.opacity / 100;
        if (areaDots) {
            // Coloured by sex, with a ring in the need's colour for someone needing assistance (or plain dark dots).
            const dots = L.canvas({ padding: 0.2 });
            shown.forEach((p) => {
                const person = p[2] || {};
                const need = needsOf(person)[0];
                const style = colourDots
                    ? { renderer: dots, radius: need ? 3.6 : 2.6, stroke: !!need, color: need ? NEED_INFO[need][1] : undefined, weight: 2, fillColor: SEX_COLOURS[sexOf(person)], fillOpacity: 0.9, interactive: false }
                    : { renderer: dots, radius: 2, stroke: false, fillColor: '#1d1c21', fillOpacity: 0.55, interactive: false };
                L.circleMarker([p[0], p[1]], style).addTo(areaLayer);
            });
        }
    }
    /** Live Area heat: people per ~25 m square, from phones that opened the app on campus (counts only, no names). */
    function drawRealArea() {
        // Each cell: [lat, lng, people, {"sex|needs": count}]; the Show checkmarks pick which of those count.
        const cells = (snapshot.areaCells || []).map((cell) => { const counts = cellCounts(cell[3]); return [cell[0], cell[1], filtered() ? counts.shown : cell[2], counts, cell[2]]; }).filter((cell) => cell[2] > 0);
        if (!cells.length) return;
        const radius = heatRadius();
        const most = Math.max(...cells.map((cell) => cell[2]));
        const glow = L.heatLayer(cells.map((cell) => cell.slice(0, 3)), { radius, blur: Math.round(radius * 0.75), max: Math.max(2, most), minOpacity: 0.15, maxZoom: map.getZoom(), gradient: HEAT_STYLES[heatPrefs.style].stops }).addTo(areaLayer);
        if (glow._canvas) glow._canvas.style.opacity = heatPrefs.opacity / 100;
        // Counts only for an area (never who is in it); click one for its breakdown in the window.
        if (areaDots) cells.forEach(([lat, lng, count, counts, total]) => {
            const { male, female, other, assist } = counts;
            const fill = !colourDots ? '#1d1c21' : male > female && male > other ? SEX_COLOURS.male : female > male && female > other ? SEX_COLOURS.female : SEX_COLOURS.other;
            L.circleMarker([lat, lng], { radius: Math.min(9, 3 + count), stroke: colourDots && assist > 0, color: NEED_INFO.pwd[1], weight: 2, fillColor: fill, fillOpacity: colourDots ? 0.85 : 0.5 })
                .bindTooltip(`${total} ${total === 1 ? 'person' : 'people'} in this area · ${male} male · ${female} female${other ? ` · ${other} not given` : ''}${seeNeeds && assist ? ` · ${assist} needing assistance` : ''}${filtered() ? ` · ${count} shown` : ''}<br><small>Click for details</small>`)
                .on('click', () => openGroup({ kind: 'area', counts: { total, male, female, other, assist, needs: counts.needs, pwd: {} } }))
                .addTo(areaLayer);
        });
    }
    const areaCount = $('[data-area-count]');
    $('[data-area-scatter]').addEventListener('click', () => {
        const count = Math.max(0, Math.min(3000, Math.round(Number(areaCount.value) || 0)));
        areaPoints = scatterPeople(count, document.querySelector('input[name="occ_area_pattern"]:checked').value).map(([lat, lng]) => [lat, lng, newSimPerson('area')]);
        if (!fence) say('Draw the campus fence in the Map Manager first: people are placed inside it.');
        if (view !== 'area') setView('area'); else { drawMap(); say(statusText()); }
    });
    $('[data-area-clear]').addEventListener('click', () => { areaPoints = []; drawMap(); say(statusText()); });
    $('[data-area-dots]').addEventListener('change', (event) => { areaDots = event.target.checked; drawMap(); });

    // ---------- simulation: try made-up crowds on the map (nothing is saved) ----------
    const simButton = $('[data-occ-simulate]'), simPanel = $('[data-occ-sim]'), simRows = $('[data-occ-sim-rows]');
    const simMax = (b) => Math.max(20, Math.ceil((b.capacity || 60) * 1.5));
    const SIM_LIMIT = 5000; // people per building or area in a simulation
    // People mix: shares used when making simulated people (sex, and how many need assistance). Remembered here.
    let mix = { female: 50, preferNot: 5, assist: 8 };
    try { mix = { ...mix, ...JSON.parse(localStorage.getItem('occ-sim-mix') || '{}') }; } catch (_) { /* storage blocked or bad data */ }
    const FIRST_NAMES = {
        male: ['Juan', 'Jose', 'Mark', 'John', 'Paolo', 'Carlo', 'Miguel', 'Rafael', 'Kenneth', 'Jerome', 'Christian', 'Angelo', 'Ramon', 'Luis', 'Noel', 'Adrian'],
        female: ['Maria', 'Ana', 'Kristine', 'Angela', 'Joy', 'Camille', 'Patricia', 'Bea', 'Erika', 'Jasmine', 'Grace', 'Nicole', 'Liza', 'Rose', 'Hannah', 'Mae'],
    };
    const LAST_NAMES = ['Santos', 'Reyes', 'Cruz', 'Bautista', 'Garcia', 'Mendoza', 'Torres', 'Flores', 'Gonzales', 'Ramos', 'Villanueva', 'Castillo', 'Aquino', 'Navarro', 'Dela Cruz', 'Tan', 'Lim', 'Pascual', 'Morales', 'Rivera'];
    const SIM_COURSES = ['BSIT', 'BSEd – Mathematics', 'BSEd – Science', 'BEEd', 'BSHM', 'BSCE', 'BSEE', 'BSME', 'BIT – Electronics', 'BPEd'];
    const pick = (list) => list[Math.floor(Math.random() * list.length)];
    const weighted = (options) => { let roll = Math.random() * options.reduce((sum, [, w]) => sum + w, 0); for (const [value, w] of options) { if ((roll -= w) <= 0) return value; } return options[0][0]; };
    /** A random sex and, for some, a need for assistance (PWD with a type or two, pregnant for women, senior…). */
    function randomProfile() {
        const sex = Math.random() * 100 < mix.preferNot ? 'prefer_not' : (Math.random() * 100 < mix.female ? 'female' : 'male');
        const needs = [], pwd = [];
        if (Math.random() * 100 < mix.assist) {
            const options = [['pwd', 45], ['senior', 18], ['mobility_temp', 20], ['other', 6], ...(sex === 'female' ? [['pregnant', 14]] : [])];
            needs.push(weighted(options));
            if (Math.random() < 0.15) { const extra = weighted(options); if (!needs.includes(extra)) needs.push(extra); }
            if (needs.includes('pwd')) {
                const types = Object.keys(pwdTypes);
                pwd.push(pick(types));
                if (Math.random() < 0.2) { const extra = pick(types); if (!pwd.includes(extra)) pwd.push(extra); }
            }
        }
        return { sex, needs, pwd };
    }
    let simSerial = 0;
    function newSimPerson(key) {
        const profile = randomProfile();
        const first = pick(FIRST_NAMES[profile.sex === 'prefer_not' ? pick(['male', 'female']) : profile.sex]);
        const student = Math.random() < 0.85;
        return { id: -(++simSerial), name: `${first} ${pick(LAST_NAMES)}`, username: '', idNumber: '', role: student ? 'Student' : 'Employee',
            department: student ? pick(SIM_COURSES) : 'Campus offices & administration', buildingId: key === 'grounds' || key === 'area' ? null : Number(key),
            seenAt: new Date().toISOString(), reader: 'Simulation', ...profile };
    }
    // Simulated people per building ('grounds' for the rest): the list grows or shrinks with the count, keeping who
    // was already there, so a building's window doesn't reshuffle at every slider step.
    let simPeopleBy = {};
    function simPeopleFor(key, count) {
        const list = simPeopleBy[key] || (simPeopleBy[key] = []);
        const wanted = Math.min(SIM_LIMIT, count);
        while (list.length < wanted) list.push(newSimPerson(key));
        list.length = wanted;
        return list;
    }
    function simSnapshot() {
        const byBuilding = {};
        buildings.forEach((b) => { byBuilding[b.id] = simCounts[b.id] || 0; });
        const inBuildings = Object.values(byBuilding).reduce((sum, n) => sum + n, 0);
        const people = [...buildings.flatMap((b) => simPeopleFor(b.id, byBuilding[b.id])), ...simPeopleFor('grounds', simGrounds)];
        return { ...realSnapshot, byBuilding, inBuildings, grounds: simGrounds, total: inBuildings + simGrounds,
            overCapacity: buildings.filter((b) => b.capacity && byBuilding[b.id] > b.capacity).length, people, phones: 0 };
    }
    function applySim() { snapshot = simSnapshot(); renderAll(); $('[data-occ-sim-total]').textContent = `${snapshot.total} people`; }
    function renderSimRows() {
        const row = (key, name, note, value, max) => `<label class="occ-sim-row"><span class="occ-sim-name"><strong>${esc(name)}</strong><small>${esc(note)}</small></span>
            <input type="range" min="0" max="${max}" value="${value}" data-sim-key="${key}" aria-label="${esc(name)} people">
            <input type="number" min="0" max="${SIM_LIMIT}" value="${value}" data-sim-key="${key}" aria-label="${esc(name)} people (number)"></label>`;
        simRows.innerHTML = buildings.length
            ? buildings.map((b) => row(b.id, b.name, b.capacity ? `Capacity ${b.capacity}` : 'No limit set', simCounts[b.id] || 0, simMax(b))).join('')
                + row('grounds', 'On the grounds', 'Entered campus, not in a building', simGrounds, 500)
            : '<p class="occ-panel-note">Set up buildings first, then simulate crowds in them.</p>';
    }
    simRows.addEventListener('input', (event) => {
        const key = event.target.dataset.simKey;
        if (key === undefined) return;
        const value = Math.max(0, Math.min(SIM_LIMIT, Math.round(Number(event.target.value) || 0)));
        if (key === 'grounds') simGrounds = value; else simCounts[Number(key)] = value;
        simRows.querySelectorAll(`[data-sim-key="${key}"]`).forEach((input) => { if (input !== event.target) input.value = value; });
        applySim();
    });
    const presets = {
        random: (b) => Math.round(Math.random() * (b.capacity || 60) * 1.1),
        busy: (b) => b.capacity ? Math.round(b.capacity * (0.6 + Math.random() * 0.35)) : Math.round(20 + Math.random() * 40),
        over: (b) => b.capacity ? Math.round(b.capacity * (0.9 + Math.random() * 0.4)) : Math.round(50 + Math.random() * 60),
        empty: () => 0,
    };
    document.querySelectorAll('[data-sim-preset]').forEach((button) => button.addEventListener('click', () => {
        const pick = presets[button.dataset.simPreset];
        buildings.forEach((b) => { simCounts[b.id] = pick(b); });
        simGrounds = button.dataset.simPreset === 'empty' ? 0 : Math.round(Math.random() * 80);
        renderSimRows();
        applySim();
    }));
    function setSimulating(on) {
        if (on === simulating) return;
        if (on && lookBack) setLookBack(false); // one mode at a time
        simulating = on;
        simButton.setAttribute('aria-pressed', String(on));
        simButton.querySelector('span').textContent = on ? 'Stop simulation' : 'Simulate';
        simPanel.hidden = !on;
        document.body.classList.toggle('occ-simulating', on);
        if (on) {
            simWindow.fold(false);
            if (setupMode && setupButton) setupButton.click(); // one mode at a time
            realSnapshot = snapshot;
            simCounts = Object.fromEntries(buildings.map((b) => [b.id, realSnapshot.byBuilding[b.id] || 0]));
            simGrounds = realSnapshot.grounds || 0;
            renderSimRows();
            applySim();
            say('Simulation on: drag the sliders or pick a quick crowd. Nothing is saved.');
        } else {
            snapshot = realSnapshot;
            realSnapshot = null;
            areaPoints = [];
            simPeopleBy = {};
            renderAll();
            say(statusText());
            refresh();
        }
    }
    simButton.addEventListener('click', () => setSimulating(!simulating));
    document.querySelectorAll('[data-occ-sim-stop]').forEach((button) => button.addEventListener('click', () => setSimulating(false)));

    // The window: drag by its title bar, Hide folds it (the simulation keeps running), resize from the corner.
    const simWindow = SimWindow.attach(simPanel);
    if (setupButton) setupButton.addEventListener('click', () => { if (setupMode && simulating) setSimulating(false); });

    // ---------- People mix (simulation) ----------
    const mixInputs = [...document.querySelectorAll('[data-mix]')];
    function syncMix() {
        mixInputs.forEach((input) => { input.value = mix[input.dataset.mix]; });
        document.querySelectorAll('[data-mix-out]').forEach((out) => { out.textContent = `${mix[out.dataset.mixOut]}%`; });
    }
    mixInputs.forEach((input) => input.addEventListener('input', () => {
        mix[input.dataset.mix] = Number(input.value);
        try { localStorage.setItem('occ-sim-mix', JSON.stringify(mix)); } catch (_) { /* storage blocked */ }
        syncMix();
    }));
    // New shares apply to people added from now on; Re-roll gives everyone a fresh profile with them.
    $('[data-mix-reroll]').addEventListener('click', () => {
        simPeopleBy = {};
        areaPoints = areaPoints.map(([lat, lng]) => [lat, lng, newSimPerson('area')]);
        if (simulating) applySim(); else drawMap();
        say('Profiles re-rolled with the new mix.');
    });
    $('[data-mix-colour]').addEventListener('change', (event) => { colourDots = event.target.checked; drawMap(); });
    syncMix();

    // ---------- Heat settings > Show people: checkmarks for who the heat maps count ----------
    function showSummary() {
        const sexes = Object.keys(show.sex).filter((key) => show.sex[key]).map((key) => SEX_LABELS[key].toLowerCase());
        const needs = Object.keys(show.needs).filter((key) => show.needs[key]);
        if (!sexes.length || !needs.length) return 'nobody';
        const sexText = sexes.length === 3 ? '' : sexes.join(' and ');
        const allNeeds = needs.length === Object.keys(show.needs).length;
        const needText = allNeeds ? '' : needs.length === Object.keys(show.needs).length - 1 && !show.needs.none ? 'needing assistance'
            : needs.map((key) => (key === 'none' ? 'no assistance' : NEED_INFO[key][0])).join(', ');
        return [sexText, needText].filter(Boolean).join(' · ') || 'everyone';
    }
    function syncShow() {
        document.querySelectorAll('[data-show-sex]').forEach((box) => { box.checked = !!show.sex[box.dataset.showSex]; });
        document.querySelectorAll('[data-show-need]').forEach((box) => { box.checked = !!show.needs[box.dataset.showNeed]; });
        const text = showSummary();
        $('[data-occ-show-summary]').textContent = text.charAt(0).toUpperCase() + text.slice(1);
        $('[data-occ-filtered]').hidden = !filtered();
        $('[data-occ-strip-filtered]').hidden = !filtered();
    }
    function applyShow() {
        try { localStorage.setItem('occ-show', JSON.stringify(show)); } catch (_) { /* storage blocked */ }
        syncShow();
        drawMap();
        if (!setupMode) say(statusText());
    }
    $('[data-occ-show]').addEventListener('change', (event) => {
        const box = event.target;
        if (box.dataset.showSex) show.sex[box.dataset.showSex] = box.checked;
        if (box.dataset.showNeed) show.needs[box.dataset.showNeed] = box.checked;
        applyShow();
    });
    document.querySelectorAll('[data-show-preset]').forEach((button) => button.addEventListener('click', () => {
        show = JSON.parse(JSON.stringify(SHOW_DEFAULT));
        if (button.dataset.showPreset === 'assist') show.needs.none = false;
        applyShow();
    }));
    syncShow();

    // ---------- People window: who is in a building (a list), or the counts for an area ----------
    // Opens from a building (list row, shape or label), "On the grounds", or an Area heat spot. Drag it anywhere;
    // it follows live updates and the simulation while open.
    const groupWin = $('[data-occ-group]');
    const groupWindow = SimWindow.attach(groupWin);
    let group = null, groupFilter = 'all';
    function needBadges(p) {
        return needsOf(p).map((need) => `<i class="occ-need" style="--c:${NEED_INFO[need][1]}" title="${need === 'pwd' && p.pwd?.length ? esc(p.pwd.map((type) => pwdTypes[type] || type).join(', ')) : NEED_INFO[need][0]}">${NEED_INFO[need][0]}</i>`).join('');
    }
    /** "Jerome Castillo" → "J**** C****": first letters only, the same number of stars for every name. */
    const censorName = (name) => String(name || '').trim().split(/\s+/).filter(Boolean).map((part) => `${part[0].toUpperCase()}****`).join(' ') || '****';
    function tally(people) {
        const counts = { total: people.length, male: 0, female: 0, other: 0, assist: 0, needs: {}, pwd: {} };
        people.forEach((p) => {
            counts[sexOf(p)]++;
            const needs = needsOf(p);
            if (needs.length) counts.assist++;
            needs.forEach((need) => { counts.needs[need] = (counts.needs[need] || 0) + 1; });
            (p.pwd || []).forEach((type) => { counts.pwd[type] = (counts.pwd[type] || 0) + 1; });
        });
        return counts;
    }
    function openGroup(spec) {
        group = spec;
        groupFilter = 'all';
        if (spec.kind === 'area' && spec.points) group.counts = tally(spec.points);
        groupWindow.open();
        renderGroup();
    }
    $('[data-occ-group-close]').addEventListener('click', () => { group = null; groupWindow.close(); });
    function renderGroup() {
        if (!group || groupWin.hidden) return;
        const building = group.kind === 'building' ? buildings.find((b) => b.id === group.id) : null;
        if (group.kind === 'building' && !building) { group = null; groupWindow.close(); return; }
        const people = group.kind === 'area' ? null : (snapshot.people || []).filter((p) => (building ? p.buildingId === building.id : p.buildingId === null));
        const counts = people ? tally(people) : group.counts;
        const total = building ? (snapshot.byBuilding[building.id] || 0) : group.kind === 'grounds' ? (snapshot.grounds || 0) : counts.total;
        $('[data-occ-group-title]').textContent = building ? building.name : group.kind === 'grounds' ? 'On the grounds' : 'Area';
        $('[data-occ-group-sub]').textContent = `${total}${building && building.capacity ? ` of ${building.capacity}` : ''} ${total === 1 ? 'person' : 'people'}${simulating ? ' · simulated' : snapshot.history ? ` · ${new Date(snapshot.at).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })}` : ''}`;
        // One row of count tiles (each is also the list's filter), a bar with the sex split, and, when someone needs
        // assistance, one line with the kinds and the PWD types.
        const showNeeds = seeNeeds || simulating;
        const tiles = [['all', 'All', counts.total, 'var(--accent)'], ['male', 'Male', counts.male, SEX_COLOURS.male], ['female', 'Female', counts.female, SEX_COLOURS.female],
            ['other', 'Not given', counts.other, SEX_COLOURS.other], ...(showNeeds ? [['assist', 'Assistance', counts.assist, NEED_INFO.pwd[1]]] : [])];
        const listed = people && !snapshot.history; // history has counts only, never who
        const tileHtml = tiles.map(([key, label, n, colour]) => `<button type="button" class="occ-tile${key === 'assist' ? ' is-ring' : ''}" style="--c:${colour}" data-group-filter="${key}" aria-pressed="${!!listed && groupFilter === key}" ${listed ? '' : 'disabled'} title="${key === 'assist' ? 'Needs accessibility or special assistance' : label}"><b>${n}</b><span><i></i>${label}</span></button>`).join('');
        const bar = counts.total ? `<div class="occ-mixbar" aria-hidden="true">${['male', 'female', 'other'].map((key) => counts[key] ? `<i style="--c:${SEX_COLOURS[key]};flex:${counts[key]}"></i>` : '').join('')}</div>` : '';
        const needLine = showNeeds && counts.assist ? `<p class="occ-needs-line">${Object.entries(NEED_INFO).filter(([key]) => counts.needs && counts.needs[key]).map(([key, [label, colour]]) => `<span><i style="--c:${colour}"></i>${label} <b>${counts.needs[key]}</b></span>`).join('')}</p>` : '';
        const pwdLine = counts.pwd && Object.keys(counts.pwd).length ? `<p class="occ-group-pwd">PWD: ${Object.entries(counts.pwd).map(([type, n]) => `${esc(pwdTypes[type] || type)} (${n})`).join(', ')}</p>` : '';
        $('[data-occ-group-summary]').innerHTML = `<div class="occ-tiles" style="--n:${tiles.length}">${tileHtml}</div>${bar}${needLine}${pwdLine}`;
        const list = $('[data-occ-group-list]');
        if (!people) {
            list.innerHTML = '<li class="occ-empty occ-group-empty"><span>Counts only: for an area of the grounds, names are never shown, so where each person is stays private.</span></li>';
            return;
        }
        if (!listed) {
            list.innerHTML = '<li class="occ-empty occ-group-empty"><span>Counts only: history saves how many people were here, never who.</span></li>';
            return;
        }
        const shown = people.filter((p) => groupFilter === 'all' || (groupFilter === 'assist' ? needsOf(p).length > 0 : sexOf(p) === groupFilter));
        // People needing assistance first, so responders see them at the top.
        shown.sort((a, b) => needsOf(b).length - needsOf(a).length || a.name.localeCompare(b.name));
        list.innerHTML = !shown.length ? `<li class="occ-empty occ-group-empty"><span>${people.length ? 'Nobody in this group.' : 'Nobody here right now.'}</span></li>`
            : shown.slice(0, 300).map((p) => {
                // Private: censored name, no photo or ID number (the full roll call is in Advanced settings' locked area).
                return `<li class="occ-group-person"><i class="occ-dot" style="--c:${SEX_COLOURS[sexOf(p)]}" title="${SEX_LABELS[sexOf(p)]}"></i>
                    <span class="occ-person-main"><strong class="occ-censored">${esc(censorName(p.name))}</strong><small>${esc(p.role)}${p.department ? ` · ${esc(p.department)}` : ''}</small>
                    ${needsOf(p).length ? `<span class="occ-need-row">${needBadges(p)}${p.pwd?.length ? `<small>${esc(p.pwd.map((type) => pwdTypes[type] || type).join(', '))}</small>` : ''}</span>` : ''}</span></li>`;
            }).join('') + (shown.length > 300 ? `<li class="occ-empty"><span>Showing 300 of ${shown.length}. Use the filters to narrow down.</span></li>` : '');
    }
    $('[data-occ-group-summary]').addEventListener('click', (event) => {
        const chip = event.target.closest('[data-group-filter]:not(:disabled)');
        if (!chip) return;
        groupFilter = chip.dataset.groupFilter;
        renderGroup();
    });
    // Simulated Area heat: click near the dots for the counts of the people within about 25 m.
    if (map) map.on('click', (event) => {
        if (view !== 'area' || !areaPoints.length) return;
        const near = areaPoints.filter((p) => matchWho(p[2] || {}) && event.latlng.distanceTo([p[0], p[1]]) <= 25).map((p) => p[2]);
        if (near.length) openGroup({ kind: 'area', points: near });
    });

    // ---------- Look back: replay a saved day (counts saved every 15 minutes, every 5 during an emergency) ----------
    const timebar = $('[data-occ-history]'), histSlider = $('[data-occ-hist-slider]'), histDate = $('[data-occ-hist-date]');
    let histFirstDay = null; // the first day with saved counts
    const histToggles = [...document.querySelectorAll('[data-occ-history-toggle]')];
    const localDay = (date = new Date()) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
    const timeText = (iso) => new Date(iso).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    let playTimer = 0, histRequest = 0;
    /** A saved sample as a snapshot the map and lists can draw. People are anonymous stand-ins (sex and needs only). */
    function historySnapshot(sample) {
        const people = [];
        const add = (buildingId, mixByKind) => Object.entries(mixByKind || {}).forEach(([kind, n]) => {
            const [sex, list] = kind.split('|');
            const needs = list ? list.split(',') : [];
            for (let i = 0; i < n; i++) people.push({ id: 0, name: '', role: '', buildingId, sex, needs, pwd: [] });
        });
        const byBuilding = {};
        buildings.forEach((b) => {
            const mixByKind = (sample.buildingMix || {})[b.id] || {};
            byBuilding[b.id] = Object.values(mixByKind).reduce((sum, n) => sum + n, 0);
            add(b.id, mixByKind);
        });
        add(null, sample.groundsMix);
        return { ...sample, byBuilding, people, hourly: lookBack.hourly, hourIndex: new Date(sample.at).getHours(), history: true };
    }
    function emptyHistorySnapshot(date) {
        return { at: `${date}T12:00:00`, total: 0, inBuildings: 0, grounds: 0, overCapacity: 0, offCampus: 0, offByRole: { Student: 0, Employee: 0 }, byRole: { Student: 0, Employee: 0 },
            phones: 0, areaCells: [], areaMissing: 0, byBuilding: Object.fromEntries(buildings.map((b) => [b.id, 0])), people: [], hourly: lookBack.hourly, hourIndex: -1, history: true };
    }
    function showSample(index) {
        if (!lookBack) return;
        const { samples } = lookBack;
        lookBack.index = Math.max(0, Math.min(samples.length - 1, index));
        const sample = samples[lookBack.index];
        snapshot = sample ? historySnapshot(sample) : emptyHistorySnapshot(lookBack.date);
        histSlider.value = lookBack.index;
        histSlider.disabled = samples.length < 2;
        timebar.querySelector('[data-occ-hist-step="-1"]').disabled = !sample || lookBack.index === 0;
        timebar.querySelector('[data-occ-hist-step="1"]').disabled = !sample || lookBack.index >= samples.length - 1;
        $('[data-occ-hist-play]').disabled = samples.length < 2;
        $('[data-occ-hist-when]').textContent = sample ? `${timeText(sample.at)} · ${sample.total} on campus` : 'Nothing saved on this day';
        $('[data-occ-hist-emerg]').hidden = !(sample && sample.emergency);
        renderAll();
        if (sample) say(`${new Date(sample.at).toLocaleDateString([], { weekday: 'long', month: 'short', day: 'numeric' })}, ${timeText(sample.at)}: ${sample.total} on campus, ${sample.inBuildings} in buildings. Counts only, never names.`);
    }
    async function loadDay(date, pick) {
        const request = ++histRequest;
        stopPlay();
        $('[data-occ-hist-when]').textContent = 'Loading…';
        try {
            const response = await fetch(`occupancy.php?history=${encodeURIComponent(date)}`, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error(String(response.status));
            const data = await response.json();
            if (request !== histRequest || !lookBack) return; // a newer day was picked meanwhile
            const samples = data.samples || [];
            const hourly = Array.from({ length: 24 }, () => undefined);
            samples.forEach((s) => { const h = new Date(s.at).getHours(); hourly[h] = Math.max(hourly[h] ?? 0, s.total); });
            lookBack = { ...lookBack, date: data.date, samples, hourly, index: 0 };
            lookBack.traffic = data.traffic || null;
            setDateLabel(data.date);
            if (data.range && data.range.first) histFirstDay = data.range.first;
            histSlider.max = Math.max(0, samples.length - 1);
            // Today opens at the latest saved time; another day at its busiest moment.
            const busiest = samples.reduce((best, s, i) => (s.total > samples[best].total ? i : best), 0);
            const index = typeof pick === 'number' ? pick : pick === 'last' ? samples.length - 1 : busiest;
            $('[data-occ-hist-note]').textContent = samples.length
                ? `${samples.length} saved time${samples.length === 1 ? '' : 's'} · busiest ${timeText(samples[busiest].at)} (${samples[busiest].total})`
                : `Counts are saved every 15 minutes from ${data.range && data.range.first ? new Date(`${data.range.first}T00:00:00`).toLocaleDateString([], { month: 'short', day: 'numeric' }) : 'today'} on.`;
            syncExport();
            showSample(index);
        } catch (_) {
            if (request === histRequest) $('[data-occ-hist-when]').textContent = 'Could not load this day. Try again.';
        }
    }
    function syncExport() {
        if (!lookBack) return;
        $('[data-occ-hist-export]').href = `occupancy.php?history_export=csv&date=${encodeURIComponent(lookBack.date)}&days=${$('[data-occ-hist-days]').value}`;
    }
    function stopPlay() {
        clearInterval(playTimer);
        playTimer = 0;
        const play = $('[data-occ-hist-play]');
        play.setAttribute('aria-pressed', 'false');
        play.title = play.ariaLabel = 'Play the day';
        play.querySelector('[data-play-icon]').setAttribute('d', 'M8 5v14l11-7z');
    }
    function setLookBack(on) {
        if (on === !!lookBack) return;
        if (on) {
            if (simulating) setSimulating(false); // one mode at a time
            if (setupMode && setupButton) setupButton.click();
            liveSnapshot = snapshot;
            lookBack = { date: localDay(), samples: [], index: 0, hourly: Array.from({ length: 24 }, () => undefined) };
            timebar.hidden = false;
            document.body.classList.add('occ-looking-back');
            loadDay(lookBack.date, 'last');
        } else {
            stopPlay();
            histRequest++;
            lookBack = null;
            timebar.hidden = true;
            document.body.classList.remove('occ-looking-back');
            snapshot = liveSnapshot || snapshot;
            liveSnapshot = null;
            renderAll();
            say(statusText());
            refresh();
        }
        histToggles.forEach((button) => button.setAttribute('aria-pressed', String(on)));
    }
    histToggles.forEach((button) => button.addEventListener('click', () => setLookBack(!lookBack)));
    $('[data-occ-hist-close]').addEventListener('click', () => setLookBack(false));
    histSlider.addEventListener('input', () => { stopPlay(); showSample(Number(histSlider.value)); });
    // ---------- Look back calendar: days with activity (people counted or gate taps) are highlighted ----------
    const calendar = $('[data-occ-cal]'), calGrid = $('[data-occ-cal-grid]'), calMonths = {};
    let calMonth = null; // first day of the month on show
    // Short, so the bar's top row stays on one line: the year only for another year.
    const dayLabel = (date) => date === localDay() ? 'Today' : new Date(`${date}T12:00:00`).toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric', ...(date.slice(0, 4) === localDay().slice(0, 4) ? {} : { year: 'numeric' }) });
    function setDateLabel(date) { $('[data-occ-hist-date-label]').textContent = dayLabel(date); }
    const monthKey = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
    async function monthDays(key) {
        if (calMonths[key] && key !== monthKey(new Date())) return calMonths[key]; // this month may still change
        try {
            const response = await fetch(`occupancy.php?history_month=${key}`, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            calMonths[key] = (await response.json()).days || {};
        } catch (_) { calMonths[key] = calMonths[key] || {}; }
        return calMonths[key];
    }
    async function renderCalendar() {
        const shown = new Date(calMonth), key = monthKey(shown);
        $('[data-occ-cal-month]').textContent = shown.toLocaleDateString([], { month: 'long', year: 'numeric' });
        const today = localDay(), thisMonth = monthKey(new Date());
        calendar.querySelector('[data-occ-cal-step="1"]').disabled = key >= thisMonth;
        calendar.querySelector('[data-occ-cal-step="-1"]').disabled = !!histFirstDay && key <= histFirstDay.slice(0, 7);
        const days = await monthDays(key);
        if (monthKey(new Date(calMonth)) !== key) return; // moved on meanwhile
        const busiest = Math.max(1, ...Object.values(days).map((d) => d.peak));
        const start = new Date(shown); start.setDate(1 - shown.getDay()); // the Sunday before the 1st
        let html = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map((d) => `<span class="occ-cal-dow">${d}</span>`).join('');
        const weeks = Math.ceil((shown.getDay() + new Date(shown.getFullYear(), shown.getMonth() + 1, 0).getDate()) / 7); // only the weeks this month needs
        for (let i = 0; i < weeks * 7; i++) {
            const day = new Date(start); day.setDate(start.getDate() + i);
            const date = localDay(day), info = days[date], inMonth = day.getMonth() === shown.getMonth();
            const future = date > today;
            const active = inMonth && info && (info.peak > 0 || info.taps > 0);
            // Brighter for busier days: the busiest on campus at once, against the month's busiest day.
            const level = active ? Math.max(0.3, info.peak / busiest) : 0;
            const tip = !inMonth ? '' : future ? 'Not yet' : info ? `${info.peak} on campus at the busiest · ${info.taps} gate tap${info.taps === 1 ? '' : 's'}` : 'No activity saved';
            html += `<button type="button" class="occ-cal-day${inMonth ? '' : ' is-other'}${active ? ' has-activity' : ''}${date === today ? ' is-today' : ''}${lookBack && date === lookBack.date ? ' is-selected' : ''}"
                data-cal-day="${date}" ${future || !inMonth ? 'disabled' : ''} style="--lvl:${level.toFixed(2)}" title="${esc(tip)}" aria-label="${esc(day.toLocaleDateString([], { weekday: 'long', month: 'long', day: 'numeric' }))}${tip ? '. ' + esc(tip) : ''}">${day.getDate()}</button>`;
        }
        calGrid.innerHTML = html;
    }
    function openCalendar(open) {
        calendar.hidden = !open;
        histDate.setAttribute('aria-expanded', String(open));
        if (!open) return;
        // Near the top of the map (the bar was moved up): open below the bar instead.
        calendar.classList.toggle('is-below', timebar.offsetTop < 290);
        const picked = new Date(`${lookBack ? lookBack.date : localDay()}T12:00:00`);
        calMonth = new Date(picked.getFullYear(), picked.getMonth(), 1);
        renderCalendar();
        calendar.querySelector('.is-selected, [data-occ-cal-step]')?.focus?.();
    }
    histDate.addEventListener('click', () => openCalendar(calendar.hidden));
    calendar.querySelectorAll('[data-occ-cal-step]').forEach((button) => button.addEventListener('click', () => {
        calMonth = new Date(calMonth.getFullYear(), calMonth.getMonth() + Number(button.dataset.occCalStep), 1);
        renderCalendar();
    }));
    calGrid.addEventListener('click', (event) => {
        const day = event.target.closest('[data-cal-day]');
        if (!day || day.disabled) return;
        openCalendar(false);
        loadDay(day.dataset.calDay, day.dataset.calDay === localDay() ? 'last' : 'busiest');
    });
    $('[data-occ-cal-today]').addEventListener('click', () => { openCalendar(false); loadDay(localDay(), 'last'); });
    document.addEventListener('click', (event) => { if (!calendar.hidden && !event.target.closest('.occ-cal-wrap')) openCalendar(false); });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !calendar.hidden) { openCalendar(false); histDate.focus(); } });

    // ---------- Day summary: busiest times, gate traffic and an hour-by-hour heat map of the day ----------
    const summary = document.createElement('dialog');
    summary.className = 'report-sheet occ-summary';
    summary.setAttribute('aria-labelledby', 'occ-summary-title');
    document.body.appendChild(summary);
    summary.addEventListener('click', (event) => {
        if (event.target === summary || event.target.closest('[data-summary-close]')) summary.close();
        if (event.target.closest('[data-summary-heat]')) { summary.close(); showDayHeat(); }
        const cell = event.target.closest('[data-summary-hour]');
        if (cell) {
            const hour = Number(cell.dataset.summaryHour);
            let best = -1;
            lookBack.samples.forEach((s, i) => { if (new Date(s.at).getHours() === hour && (best < 0 || s.total > lookBack.samples[best].total)) best = i; });
            if (best >= 0) { summary.close(); stopPlay(); showSample(best); }
        }
    });
    const hourName = (h) => new Date(2000, 0, 1, h).toLocaleTimeString([], { hour: 'numeric' });
    const buildingCount = (sample, id) => Object.values((sample.buildingMix || {})[id] || {}).reduce((sum, n) => sum + n, 0);
    function openSummary() {
        if (!lookBack) return;
        const { samples, date } = lookBack, traffic = lookBack.traffic || { entries: 0, exits: 0, unknown: 0, flagged: 0, people: 0, hourEntries: [], hourExits: [] };
        const dayName = new Date(`${date}T12:00:00`).toLocaleDateString([], { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' });
        const open = samples.filter((s) => s.total > 0);
        const peak = samples.reduce((best, s) => (!best || s.total > best.total ? s : best), null);
        const average = open.length ? Math.round(open.reduce((sum, s) => sum + s.total, 0) / open.length) : 0;
        const hoursWithPeople = new Set(open.map((s) => new Date(s.at).getHours())).size;
        // Places (rows) by hour (columns): the most people seen there at one saved time in that hour.
        const places = [{ name: 'Whole campus', count: (s) => s.total, campus: true }, { name: 'On the grounds', count: (s) => s.grounds || 0 },
            ...buildings.map((b) => ({ name: b.name, count: (s) => buildingCount(s, b.id), capacity: Number(b.capacity) || 0 }))];
        const sampleHours = samples.map((s) => new Date(s.at).getHours());
        const trafficHours = (traffic.hourEntries || []).map((n, h) => (n || traffic.hourExits[h] ? h : -1)).filter((h) => h >= 0);
        const allHours = [...sampleHours, ...trafficHours];
        const first = allHours.length ? Math.min(...allHours) : 6, last = allHours.length ? Math.max(...allHours) : 18;
        const hours = Array.from({ length: last - first + 1 }, (_, i) => first + i);
        const rows = places.map((place) => {
            const byHour = hours.map((h) => samples.filter((s) => new Date(s.at).getHours() === h).reduce((most, s) => Math.max(most, place.count(s)), -1));
            const best = samples.reduce((top, s) => (!top || place.count(s) > place.count(top) ? s : top), null);
            return { ...place, byHour, peak: best ? place.count(best) : 0, peakAt: best && place.count(best) > 0 ? best.at : null };
        }).filter((row) => row.campus || row.peak > 0);
        const placeMost = Math.max(1, ...rows.filter((r) => !r.campus).flatMap((r) => r.byHour));
        const campusMost = Math.max(1, ...rows[0].byHour);
        const gateMost = Math.max(1, ...hours.map((h) => Math.max(traffic.hourEntries[h] || 0, traffic.hourExits[h] || 0)));
        const cell = (value, most, kind, h) => value < 0 ? '<td class="is-none" title="Nothing saved">·</td>'
            : `<td class="is-${kind}" style="--lvl:${value ? Math.max(0.12, value / most).toFixed(2) : 0}"${kind === 'gate' ? '' : ` data-summary-hour="${h}"`} title="${hourName(h)}: ${value}">${value || ''}</td>`;
        const busiestBuilding = rows.filter((r) => r.capacity !== undefined).sort((a, b) => b.peak - a.peak)[0];
        const busiestGate = hours.reduce((best, h) => ((traffic.hourEntries[h] || 0) + (traffic.hourExits[h] || 0) > (traffic.hourEntries[best] || 0) + (traffic.hourExits[best] || 0) ? h : best), hours[0]);
        const gateBusy = (traffic.hourEntries[busiestGate] || 0) + (traffic.hourExits[busiestGate] || 0);
        const stat = (label, value, note = '') => `<div class="occ-sum-stat"><small>${label}</small><strong>${value}</strong>${note ? `<em>${note}</em>` : ''}</div>`;
        summary.innerHTML = `
            <header class="report-sheet-head"><div class="report-sheet-title"><h2 id="occ-summary-title">Day summary</h2><p>${esc(dayName)} · counts only, never names</p></div>
                <button type="button" class="user-manage-close" data-summary-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
            <div class="report-sheet-body">
                <div class="occ-sum-stats">
                    ${stat('Busiest moment', peak && peak.total ? `${peak.total} on campus` : 'Nobody counted', peak && peak.total ? `at ${timeText(peak.at)}` : '')}
                    ${stat('Average on campus', open.length ? average : '—', open.length ? `over ${hoursWithPeople} hour${hoursWithPeople === 1 ? '' : 's'} with people` : '')}
                    ${stat('Gate entries · exits', `${traffic.entries} · ${traffic.exits}`, `${traffic.people} ${traffic.people === 1 ? 'person' : 'people'} scanned`)}
                    ${stat('Busiest gate hour', gateBusy ? hourName(busiestGate) : '—', gateBusy ? `${gateBusy} tap${gateBusy === 1 ? '' : 's'}` : '')}
                    ${stat('Busiest building', busiestBuilding && busiestBuilding.peak ? esc(busiestBuilding.name) : '—', busiestBuilding && busiestBuilding.peak ? `${busiestBuilding.peak}${busiestBuilding.capacity ? ` of ${busiestBuilding.capacity}` : ''} at ${timeText(busiestBuilding.peakAt)}` : '')}
                    ${stat('Unknown · flagged taps', `${traffic.unknown} · ${traffic.flagged}`)}
                </div>
                <h3 class="occ-sum-h">Hour by hour <small>The most people at one saved time in each hour. Click a cell to see that moment on the map.</small></h3>
                ${samples.length || trafficHours.length ? `<div class="occ-sum-heat-wrap"><table class="occ-sum-heat">
                    <thead><tr><th scope="col">Place</th>${hours.map((h) => `<th scope="col">${hourName(h)}</th>`).join('')}<th scope="col">Peak</th></tr></thead>
                    <tbody>
                        ${rows.map((r) => `<tr${r.campus ? ' class="is-campus"' : ''}><th scope="row">${esc(r.name)}${r.capacity ? `<small>of ${r.capacity}</small>` : ''}</th>${r.byHour.map((v, i) => cell(v, r.campus ? campusMost : placeMost, r.campus ? 'campus' : 'place', hours[i])).join('')}<td class="occ-sum-peak">${r.peak}</td></tr>`).join('')}
                        <tr class="is-gate"><th scope="row">Gate entries</th>${hours.map((h) => cell(traffic.hourEntries[h] || 0, gateMost, 'gate', h)).join('')}<td class="occ-sum-peak">${traffic.entries}</td></tr>
                        <tr class="is-gate is-exit"><th scope="row">Gate exits</th>${hours.map((h) => cell(traffic.hourExits[h] || 0, gateMost, 'gate', h)).join('')}<td class="occ-sum-peak">${traffic.exits}</td></tr>
                    </tbody></table></div>` : '<p class="muted">Nothing was saved and no cards were tapped on this day.</p>'}
            </div>
            <footer class="report-sheet-foot"><span class="muted">${samples.length} saved time${samples.length === 1 ? '' : 's'}</span><div class="report-sheet-actions">
                <button type="button" class="btn-outline" data-summary-close>Close</button>
                <button type="button" data-summary-heat${samples.length ? '' : ' disabled'}>Show the day's heat on the map</button></div></footer>`;
        summary.showModal();
    }
    /** The whole day at once: each building, the grounds and each area square at the busiest it reached. */
    function showDayHeat() {
        if (!lookBack || !lookBack.samples.length) return;
        stopPlay();
        const { samples } = lookBack;
        const busiest = (count) => samples.reduce((best, s) => (count(s) > count(best) ? s : best), samples[0]);
        const buildingMix = {};
        buildings.forEach((b) => { buildingMix[b.id] = (busiest((s) => buildingCount(s, b.id)).buildingMix || {})[b.id] || {}; });
        const groundsSample = busiest((s) => s.grounds || 0);
        const cells = {};
        samples.forEach((s) => (s.areaCells || []).forEach((c) => { const key = `${c[0]},${c[1]}`; if (!cells[key] || c[2] > cells[key][2]) cells[key] = c; }));
        const byBuilding = buildings.map((b) => Object.values(buildingMix[b.id]).reduce((sum, n) => sum + n, 0));
        const inBuildings = byBuilding.reduce((sum, n) => sum + n, 0), grounds = groundsSample.grounds || 0;
        const sample = { at: `${lookBack.date}T12:00:00`, total: inBuildings + grounds, inBuildings, grounds, offCampus: 0, offByRole: {}, byRole: {}, phones: 0, areaMissing: 0,
            overCapacity: buildings.filter((b, i) => Number(b.capacity) > 0 && byBuilding[i] > Number(b.capacity)).length,
            buildingMix, groundsMix: groundsSample.groundsMix || {}, areaCells: Object.values(cells), emergency: samples.some((s) => s.emergency) };
        snapshot = { ...historySnapshot(sample), hourIndex: -1, dayHeat: true };
        if (view === 'status') setView('heat');
        $('[data-occ-hist-when]').textContent = 'Whole day · each place at its busiest';
        $('[data-occ-hist-emerg]').hidden = !sample.emergency;
        renderAll();
        say(`Whole day heat: each building at the busiest it reached. ${inBuildings} in buildings at their busiest, ${grounds} on the grounds.`);
    }
    $('[data-occ-hist-summary]').addEventListener('click', openSummary);

    // ---------- The replay bar can be moved anywhere on the map (grip) and minimized; both remembered here ----------
    const barKey = 'campus-occ-replay-bar';
    let barPrefs = {};
    try { barPrefs = JSON.parse(localStorage.getItem(barKey) || '{}') || {}; } catch (_) { barPrefs = {}; }
    const saveBar = () => { try { localStorage.setItem(barKey, JSON.stringify(barPrefs)); } catch (_) {} };
    const barHome = timebar.offsetParent || timebar.parentElement;
    /** The map's box inside the bar's container, less an 8 px margin. */
    const barArea = () => {
        const home = barHome.getBoundingClientRect(), box = (document.getElementById('occ-map') || barHome).getBoundingClientRect();
        return { left: box.left - home.left + 8, top: box.top - home.top + 8, width: box.width - 16, height: box.height - 16 };
    };
    function placeBar() {
        if (!barPrefs.pos || timebar.hidden) { timebar.style.left = timebar.style.top = timebar.style.bottom = timebar.style.transform = ''; timebar.classList.remove('is-moved'); return; }
        // Kept inside the map itself (not over the tool strip), 8 px from its edges, however its size changes.
        const area = barArea();
        timebar.classList.add('is-moved');
        timebar.style.transform = 'none';
        timebar.style.bottom = 'auto';
        timebar.style.left = `${Math.round(area.left + barPrefs.pos[0] * Math.max(0, area.width - timebar.offsetWidth))}px`;
        timebar.style.top = `${Math.round(area.top + barPrefs.pos[1] * Math.max(0, area.height - timebar.offsetHeight))}px`;
    }
    function setMinimized(min) {
        barPrefs.min = min;
        timebar.classList.toggle('is-min', min);
        const button = $('[data-occ-tb-min]');
        button.setAttribute('aria-pressed', String(min));
        button.title = button.ariaLabel = min ? 'Expand the replay bar' : 'Minimize the replay bar';
        button.querySelector('[data-min-icon]').setAttribute('d', min ? 'M6 15l6-6 6 6' : 'M6 12h12');
        if (min) openCalendar(false);
        placeBar();
    }
    $('[data-occ-tb-min]').addEventListener('click', () => { setMinimized(!barPrefs.min); saveBar(); });
    const grip = $('[data-occ-tb-grip]');
    grip.addEventListener('pointerdown', (event) => {
        event.preventDefault();
        grip.setPointerCapture(event.pointerId);
        const start = timebar.getBoundingClientRect(), home = barHome.getBoundingClientRect(), area = barArea();
        const dx = event.clientX - start.left, dy = event.clientY - start.top;
        openCalendar(false);
        const move = (e) => {
            const maxX = Math.max(1, area.width - start.width), maxY = Math.max(1, area.height - start.height);
            barPrefs.pos = [Math.min(1, Math.max(0, (e.clientX - home.left - area.left - dx) / maxX)), Math.min(1, Math.max(0, (e.clientY - home.top - area.top - dy) / maxY))];
            placeBar();
        };
        const stop = () => { grip.removeEventListener('pointermove', move); saveBar(); };
        grip.addEventListener('pointermove', move);
        grip.addEventListener('pointerup', stop, { once: true });
        grip.addEventListener('pointercancel', stop, { once: true });
    });
    grip.addEventListener('dblclick', () => { delete barPrefs.pos; saveBar(); placeBar(); });
    // Arrow keys move it too (keyboard users), 5% a press.
    grip.addEventListener('keydown', (event) => {
        const step = { ArrowLeft: [-0.05, 0], ArrowRight: [0.05, 0], ArrowUp: [0, -0.05], ArrowDown: [0, 0.05] }[event.key];
        if (!step) return;
        event.preventDefault();
        const pos = barPrefs.pos || [0.5, 1];
        barPrefs.pos = [Math.min(1, Math.max(0, pos[0] + step[0])), Math.min(1, Math.max(0, pos[1] + step[1]))];
        placeBar();
        saveBar();
    });
    new ResizeObserver(() => placeBar()).observe(barHome);
    setMinimized(!!barPrefs.min);
    histToggles.forEach((button) => button.addEventListener('click', () => requestAnimationFrame(placeBar)));
    timebar.querySelectorAll('[data-occ-hist-step]').forEach((button) => button.addEventListener('click', () => { stopPlay(); showSample(lookBack.index + Number(button.dataset.occHistStep)); }));
    $('[data-occ-hist-days]').addEventListener('change', syncExport);
    $('[data-occ-hist-play]').addEventListener('click', () => {
        if (playTimer) { stopPlay(); return; }
        if (!lookBack || lookBack.samples.length < 2) return;
        if (lookBack.index >= lookBack.samples.length - 1) showSample(0);
        const play = $('[data-occ-hist-play]');
        play.setAttribute('aria-pressed', 'true');
        play.title = play.ariaLabel = 'Pause';
        play.querySelector('[data-play-icon]').setAttribute('d', 'M7 5h4v14H7zM13 5h4v14h-4z');
        playTimer = setInterval(() => {
            if (!lookBack || lookBack.index >= lookBack.samples.length - 1) { stopPlay(); return; }
            showSample(lookBack.index + 1);
        }, 700);
    });
    // The day's chart: click an hour to see its busiest saved moment.
    $('[data-occ-chart]').addEventListener('click', (event) => {
        const column = event.target.closest('[data-hour]');
        if (!lookBack || !column) return;
        const hour = Number(column.dataset.hour);
        let best = -1;
        lookBack.samples.forEach((s, i) => { if (new Date(s.at).getHours() === hour && (best < 0 || s.total > lookBack.samples[best].total)) best = i; });
        if (best >= 0) { stopPlay(); showSample(best); }
    });
    // The bar keeps its clicks off the map, so its Print / PDF button calls the printer itself.
    timebar.querySelector('[data-print-page]').addEventListener('click', () => window.campusPrint());
    if (map) { L.DomEvent.disableClickPropagation(timebar); L.DomEvent.disableScrollPropagation(timebar); }

    // Printing (assets/js/print.js): the map takes the paper's width and shows the whole campus; back after.
    document.addEventListener('campus:print', () => {
        if (!map) return;
        map.invalidateSize({ pan: false });
        const all = [fence, ...buildings.map((b) => b.polygon)].filter(Boolean);
        if (all.length) map.fitBounds(L.geoJSON({ type: 'FeatureCollection', features: all.map((g) => ({ type: 'Feature', geometry: g, properties: {} })) }).getBounds(), { padding: [16, 16], animate: false });
        drawMap();
    });
    document.addEventListener('campus:print-done', () => { fitMapHeight(); drawMap(); });

    renderAll();
    setView(view);
})();
</script>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
