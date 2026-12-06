<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/geofence.php';
require_once __DIR__ . '/../includes/campus_alerts.php';
require_admin();
require_permission(['map.manage', 'emergency.control']);

$adminId = (int) current_admin()['id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === '') {
        http_response_code(413); header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'message' => 'The request was too large for the server or did not include an action. Try loading a smaller fenced area.']); exit;
    }

    // Running an emergency (and marking danger areas) is separate from editing the map itself.
    $emergencyActions = ['set_emergency', 'start_preset', 'apply_preset', 'save_hazard', 'clear_hazard'];
    require_permission(in_array($action, $emergencyActions, true) ? 'emergency.control' : 'map.manage', !in_array($action, ['save_fence', 'delete_fence'], true));

    // Lock / unlock the map (the Lock button at the top). JSON.
    if ($action === 'set_map_lock') {
        header('Content-Type: application/json');
        $lock = ($_POST['locked'] ?? '') === '1';
        $who = (string) (current_admin()['username'] ?? 'admin');
        map_lock_set($conn, $lock, $who);
        admin_audit_log($conn, $lock ? 'campus_map_locked' : 'campus_map_unlocked', 'campus_geofence', 1);
        echo json_encode(['ok' => true, 'lock' => map_lock_state($conn)]);
        exit;
    }
    // While the map is locked nothing on it changes (emergency mode and danger areas still work: see includes/map_lock.php).
    if (in_array($action, MAP_LOCKED_ACTIONS, true) && map_lock_state($conn)) {
        if (in_array($action, ['save_fence', 'delete_fence'], true)) { flash('error', MAP_LOCK_MESSAGE); redirect('map_manager.php'); }
        http_response_code(423); header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'locked' => true, 'message' => MAP_LOCK_MESSAGE]);
        exit;
    }

    // ---------- emergency map: places, danger areas and emergency mode (JSON replies) ----------
    if (in_array($action, ['save_marker', 'move_marker', 'delete_marker', 'save_hazard', 'clear_hazard', 'set_emergency', 'save_preset', 'default_preset', 'delete_preset', 'apply_preset', 'start_preset'], true)) {
        header('Content-Type: application/json');
        $reply = static function (array $data, int $status = 200): void {
            http_response_code($status);
            echo json_encode($data + ['ok' => $status < 400], JSON_UNESCAPED_SLASHES);
            exit;
        };
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($action === 'save_marker') {
            [$marker, $error] = safety_marker_input($_POST);
            if ($error) $reply(['message' => $error], 422);
            if ($id) {
                if (!safety_marker($conn, $id)) $reply(['message' => 'That place no longer exists. Reload the page.'], 404);
                $stmt = $conn->prepare('UPDATE campus_map_markers SET marker_type = ?, name = ?, status = ?, lat = ?, lng = ?, capacity = ?, contact = ?, description = ?, is_public = ?, updated_by_admin_id = ? WHERE id = ?');
                $stmt->bind_param('sssddissiii', $marker['marker_type'], $marker['name'], $marker['status'], $marker['lat'], $marker['lng'], $marker['capacity'], $marker['contact'], $marker['description'], $marker['is_public'], $adminId, $id);
            } else {
                $stmt = $conn->prepare('INSERT INTO campus_map_markers (marker_type, name, status, lat, lng, capacity, contact, description, is_public, updated_by_admin_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $stmt->bind_param('sssddissii', $marker['marker_type'], $marker['name'], $marker['status'], $marker['lat'], $marker['lng'], $marker['capacity'], $marker['contact'], $marker['description'], $marker['is_public'], $adminId);
            }
            $stmt->execute();
            $savedId = $id ?: (int) $conn->insert_id;
            $stmt->close();
            admin_audit_log($conn, $id ? 'campus_marker_updated' : 'campus_marker_added', 'campus_map_marker', $savedId, ['type' => $marker['marker_type'], 'name' => $marker['name'], 'status' => $marker['status']]);
            $reply(['marker' => safety_marker($conn, $savedId)]);
        }
        if ($action === 'move_marker') {
            $lat = filter_var($_POST['lat'] ?? null, FILTER_VALIDATE_FLOAT);
            $lng = filter_var($_POST['lng'] ?? null, FILTER_VALIDATE_FLOAT);
            if (!$id || $lat === false || $lng === false || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) $reply(['message' => 'That position is not valid.'], 422);
            $lat = round($lat, 7); $lng = round($lng, 7);
            $stmt = $conn->prepare('UPDATE campus_map_markers SET lat = ?, lng = ?, updated_by_admin_id = ? WHERE id = ?');
            $stmt->bind_param('ddii', $lat, $lng, $adminId, $id);
            $stmt->execute();
            $stmt->close();
            $marker = safety_marker($conn, $id);
            if (!$marker) $reply(['message' => 'That place no longer exists. Reload the page.'], 404);
            admin_audit_log($conn, 'campus_marker_moved', 'campus_map_marker', $id);
            $reply(['marker' => $marker]);
        }
        if ($action === 'delete_marker') {
            $marker = $id ? safety_marker($conn, $id) : null;
            if (!$marker) $reply(['message' => 'That place no longer exists. Reload the page.'], 404);
            $stmt = $conn->prepare('DELETE FROM campus_map_markers WHERE id = ?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
            admin_audit_log($conn, 'campus_marker_deleted', 'campus_map_marker', $id, ['name' => $marker['name']]);
            $reply(['id' => $id]);
        }
        if ($action === 'save_hazard') {
            $type = (string) ($_POST['hazard_type'] ?? '');
            $name = safety_text($_POST['name'] ?? '', 120);
            $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 500);
            $geometry = json_decode((string) ($_POST['geometry'] ?? ''), true);
            if (!isset(SAFETY_HAZARD_TYPES[$type])) $reply(['message' => 'Choose what kind of danger this is.'], 422);
            if ($name === '') $reply(['message' => 'Name the area, for example "Flooded parking lot".'], 422);
            if (!geofence_valid_polygon($geometry)) $reply(['message' => 'The danger area shape is not valid. Draw it again.'], 422);
            $geometryJson = json_encode($geometry, JSON_UNESCAPED_SLASHES);
            $stmt = $conn->prepare('INSERT INTO campus_hazard_zones (hazard_type, name, note, geometry_geojson, created_by_admin_id) VALUES (?, ?, ?, ?, ?)');
            $stmt->bind_param('ssssi', $type, $name, $note, $geometryJson, $adminId);
            $stmt->execute();
            $hazardId = (int) $conn->insert_id;
            $stmt->close();
            admin_audit_log($conn, 'campus_hazard_added', 'campus_hazard_zone', $hazardId, ['type' => $type, 'name' => $name]);
            $row = $conn->query('SELECT id, hazard_type, name, note, geometry_geojson, created_at FROM campus_hazard_zones WHERE id = ' . $hazardId)->fetch_assoc();
            $reply(['hazard' => safety_hazard_row($row)]);
        }
        if ($action === 'clear_hazard') {
            if (!$id) $reply(['message' => 'That area no longer exists.'], 404);
            $stmt = $conn->prepare('DELETE FROM campus_hazard_zones WHERE id = ?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $removed = $stmt->affected_rows > 0;
            $stmt->close();
            if (!$removed) $reply(['message' => 'That area was already cleared.'], 404);
            admin_audit_log($conn, 'campus_hazard_cleared', 'campus_hazard_zone', $id);
            $reply(['id' => $id]);
        }
        // Who gets the emergency alert: everyone (default), or a custom audience picked beside the Emergency button
        // (needs the Send campus alerts permission, like Campus Alerts' Custom). The banner always shows to everyone.
        $audience = null;
        if (in_array($action, ['set_emergency', 'start_preset'], true) && admin_can('alerts.send')) {
            $raw = json_decode((string) ($_POST['audience'] ?? ''), true);
            if (is_array($raw) && ($raw['scope'] ?? 'everyone') === 'custom') {
                $audience = alert_custom_parse($raw);
                if ($audience['mode'] === 'people' && !$audience['people']) $reply(['message' => 'Pick at least one person to alert, or choose Everyone.'], 422);
                if (!alert_app_user_ids($conn, 'all', 'custom', $audience)) $reply(['message' => 'No one matches the chosen people right now. Choose a wider audience or Everyone.'], 422);
            }
        }
        if ($action === 'set_emergency') {
            $active = ($_POST['active'] ?? '') === '1' ? 1 : 0;
            $restored = false;
            if (!$active && ($_POST['restore'] ?? '') === '1') {
                $saved = $conn->query('SELECT restore_snapshot_json FROM campus_emergency_state WHERE id = 1 AND is_active = 1')->fetch_assoc();
                $before = $saved && $saved['restore_snapshot_json'] ? json_decode($saved['restore_snapshot_json'], true) : null;
                if (is_array($before)) { safety_apply_snapshot($conn, $before, $adminId); $restored = true; }
            }
            $notified = safety_set_emergency($conn, $adminId, (bool) $active, safety_text($_POST['message'] ?? '', 255), ($_POST['notify'] ?? '') === '1', null, null, $active ? $audience : null);
            admin_audit_log($conn, $active ? 'campus_emergency_started' : 'campus_emergency_ended', 'campus_emergency', 1, ['notified' => $notified, 'restored' => $restored, 'audience' => $active && $audience ? alert_custom_label($conn, $audience) : null]);
            $reply(['emergency' => safety_emergency($conn), 'notified' => $notified, 'markers' => safety_markers($conn), 'hazards' => safety_hazards($conn), 'restored' => $restored]);
        }

        // ---------- saved emergency setups ----------
        $preset = $id ? safety_preset($conn, $id) : null;
        if (in_array($action, ['apply_preset', 'start_preset', 'delete_preset', 'default_preset'], true) && !$preset && !($action === 'start_preset' && ($_POST['use_default'] ?? '') === '1')) {
            $reply(['message' => 'That saved setup no longer exists. Reload the page.'], 404);
        }
        if ($action === 'save_preset') {
            $name = safety_text($_POST['name'] ?? '', 80);
            if ($name === '') $reply(['message' => 'Name the setup, for example "Earthquake".'], 422);
            if ($id && !$preset) $reply(['message' => 'That saved setup no longer exists. Reload the page.'], 404);
            $message = safety_text($_POST['message'] ?? '', 255);
            $notify = ($_POST['notify'] ?? '') === '1' ? 1 : 0;
            $snapshot = !$id || ($_POST['replace_map'] ?? '') === '1' ? safety_snapshot($conn) : $preset['snapshot'];
            $snapshotJson = json_encode($snapshot, JSON_UNESCAPED_SLASHES);
            if ($id) {
                $stmt = $conn->prepare('UPDATE campus_emergency_presets SET name = ?, message = ?, notify = ?, snapshot_json = ?, updated_by_admin_id = ? WHERE id = ?');
                $stmt->bind_param('ssisii', $name, $message, $notify, $snapshotJson, $adminId, $id);
            } else {
                $stmt = $conn->prepare('INSERT INTO campus_emergency_presets (name, message, notify, snapshot_json, updated_by_admin_id) VALUES (?, ?, ?, ?, ?)');
                $stmt->bind_param('ssisi', $name, $message, $notify, $snapshotJson, $adminId);
            }
            $stmt->execute();
            $savedId = $id ?: (int) $conn->insert_id;
            $stmt->close();
            if (($_POST['make_default'] ?? '') === '1') {
                $conn->query('UPDATE campus_emergency_presets SET is_default = (id = ' . $savedId . ')');
            } elseif ($preset && $preset['isDefault']) {
                $conn->query('UPDATE campus_emergency_presets SET is_default = 0 WHERE id = ' . $savedId);
            }
            admin_audit_log($conn, $id ? 'emergency_setup_updated' : 'emergency_setup_saved', 'campus_emergency_preset', $savedId, ['name' => $name]);
            $reply(['presets' => safety_presets($conn), 'id' => $savedId]);
        }
        if ($action === 'default_preset') {
            $makeDefault = ($_POST['make_default'] ?? '') === '1';
            $conn->query($makeDefault ? 'UPDATE campus_emergency_presets SET is_default = (id = ' . $id . ')' : 'UPDATE campus_emergency_presets SET is_default = 0 WHERE id = ' . $id);
            admin_audit_log($conn, $makeDefault ? 'emergency_setup_made_default' : 'emergency_setup_default_removed', 'campus_emergency_preset', $id);
            $reply(['presets' => safety_presets($conn)]);
        }
        if ($action === 'delete_preset') {
            $stmt = $conn->prepare('DELETE FROM campus_emergency_presets WHERE id = ?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
            admin_audit_log($conn, 'emergency_setup_deleted', 'campus_emergency_preset', $id, ['name' => $preset['name']]);
            $reply(['presets' => safety_presets($conn)]);
        }
        if ($action === 'apply_preset') {
            safety_apply_snapshot($conn, $preset['snapshot'], $adminId);
            admin_audit_log($conn, 'emergency_setup_applied', 'campus_emergency_preset', $id, ['name' => $preset['name']]);
            $reply(['markers' => safety_markers($conn), 'hazards' => safety_hazards($conn)]);
        }
        if ($action === 'start_preset') {
            if (!$preset) {
                foreach (safety_presets($conn) as $candidate) {
                    if ($candidate['isDefault']) { $preset = $candidate; break; }
                }
                if (!$preset) $reply(['message' => 'There is no default setup yet. Save one and mark it as the default.'], 404);
            }
            $before = safety_emergency($conn)['active'] ? null : safety_snapshot($conn);
            safety_apply_snapshot($conn, $preset['snapshot'], $adminId);
            $notified = safety_set_emergency($conn, $adminId, true, $preset['message'], $preset['notify'], $preset['name'], $before, $audience);
            admin_audit_log($conn, 'campus_emergency_started', 'campus_emergency', 1, ['setup' => $preset['name'], 'notified' => $notified, 'audience' => $audience ? alert_custom_label($conn, $audience) : null]);
            $reply(['emergency' => safety_emergency($conn), 'notified' => $notified, 'markers' => safety_markers($conn), 'hazards' => safety_hazards($conn)]);
        }
    }

    if ($action === 'save_osm_data') {
        // Stamped with the saved fence it was loaded for, so a later fence change shows "fence changed, reload".
        $fenceRow = $conn->query('SELECT boundary_geojson FROM campus_geofences WHERE id = 1')->fetch_assoc();
        $osmRaw = trim((string) ($_POST['osm_features_geojson'] ?? ''));
        $osmData = json_decode($osmRaw, true);
        if (strlen($osmRaw) > 5000000 || !is_array($osmData) || ($osmData['type'] ?? '') !== 'FeatureCollection' || !is_array($osmData['features'] ?? null)) {
            http_response_code(400); header('Content-Type: application/json'); echo json_encode(['ok' => false, 'message' => 'OSM map data is invalid or too large.']); exit;
        }
        $osmSave = $conn->prepare('INSERT INTO campus_geofences (id, osm_features_geojson, updated_by_admin_id) VALUES (1, ?, ?) ON DUPLICATE KEY UPDATE osm_features_geojson = VALUES(osm_features_geojson), updated_by_admin_id = VALUES(updated_by_admin_id)');
        $osmData['fence'] = geofence_fingerprint($fenceRow['boundary_geojson'] ?? null);
        $osmRaw = json_encode($osmData, JSON_UNESCAPED_SLASHES);
        $osmSave->bind_param('si', $osmRaw, $adminId); $osmSave->execute();
        $saved = $osmSave->affected_rows >= 0; $osmSave->close();
        admin_audit_log($conn, 'campus_map_details_saved', 'campus_geofence', 1, ['features' => count($osmData['features'])]);
        header('Content-Type: application/json'); echo json_encode(['ok' => $saved]); exit;
    }
    if ($action === 'delete_fence') {
        $delete = $conn->prepare('DELETE FROM campus_geofences WHERE id = 1');
        $delete->execute();
        $delete->close();
        admin_audit_log($conn, 'campus_geofence_deleted', 'campus_geofence', 1);
        flash('ok', 'Campus fence, map area and path removed. Safety places and danger areas were kept.');
        redirect('map_manager.php');
    }
    if ($action === 'save_fence') {
        $south = filter_var($_POST['south_lat'] ?? null, FILTER_VALIDATE_FLOAT);
        $west = filter_var($_POST['west_lng'] ?? null, FILTER_VALIDATE_FLOAT);
        $north = filter_var($_POST['north_lat'] ?? null, FILTER_VALIDATE_FLOAT);
        $east = filter_var($_POST['east_lng'] ?? null, FILTER_VALIDATE_FLOAT);
        $viewEmpty = trim((string) ($_POST['south_lat'] ?? '')) === '' && trim((string) ($_POST['west_lng'] ?? '')) === '' && trim((string) ($_POST['north_lat'] ?? '')) === '' && trim((string) ($_POST['east_lng'] ?? '')) === '';
        $viewIsValid = $viewEmpty || ($south !== false && $west !== false && $north !== false && $east !== false
            && is_finite((float) $south) && is_finite((float) $west) && is_finite((float) $north) && is_finite((float) $east)
            && $south >= -90 && $north <= 90 && $west >= -180 && $east <= 180
            && $south < $north && $west < $east);
        $boundaryRaw = trim((string) ($_POST['boundary_geojson'] ?? ''));
        $boundary = $boundaryRaw === '' ? null : json_decode($boundaryRaw, true);
        $pathRaw = trim((string) ($_POST['pathway_geojson'] ?? ''));
        $pathway = $pathRaw === '' ? null : json_decode($pathRaw, true);
        $fenceIsValid = $boundaryRaw === '' || geofence_valid_polygon($boundary);
        $pathIsValid = $pathRaw === '' || geofence_valid_linestring($pathway);
        if (!$viewIsValid || !$fenceIsValid || !$pathIsValid || ($viewEmpty && $boundary === null)) {
            flash('error', 'Keep at least a fence or a map area, and make sure each shape is valid.');
            redirect('map_manager.php');
        }
        $boundaryJson = $boundary === null ? null : json_encode($boundary, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $pathwayJson = $pathway === null ? null : json_encode($pathway, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($viewEmpty) { $south = $west = $north = $east = null; }
        // When the fence changes, the buildings and roads saved for the old fence are kept (so the campus map isn't
        // left empty if OpenStreetMap is down) and the editor asks for a reload.
        $previous = $conn->query('SELECT boundary_geojson FROM campus_geofences WHERE id = 1')->fetch_assoc();
        $fenceChanged = !$previous || json_decode((string) $previous['boundary_geojson'], true) != $boundary;
        $save = $conn->prepare('INSERT INTO campus_geofences (id, south_lat, west_lng, north_lat, east_lng, boundary_geojson, pathway_geojson, updated_by_admin_id) VALUES (1, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE south_lat = VALUES(south_lat), west_lng = VALUES(west_lng), north_lat = VALUES(north_lat), east_lng = VALUES(east_lng), boundary_geojson = VALUES(boundary_geojson), pathway_geojson = VALUES(pathway_geojson), updated_by_admin_id = VALUES(updated_by_admin_id)');
        $save->bind_param('ddddssi', $south, $west, $north, $east, $boundaryJson, $pathwayJson, $adminId);
        $save->execute();
        $save->close();
        admin_audit_log($conn, 'campus_geofence_saved', 'campus_geofence', 1, ['fence_vertices' => $boundary ? count($boundary['coordinates'][0]) : 0, 'has_user_map_area' => !$viewEmpty, 'has_path' => $pathway !== null]);
        flash('ok', 'Campus map setup saved.' . ($fenceChanged && $boundary ? ' The fence changed: the saved buildings and roads stay until you load them again to match it.' : ''));
        redirect('map_manager.php');
    }
}

$setupQuery = $conn->query('SELECT south_lat, west_lng, north_lat, east_lng, boundary_geojson, pathway_geojson, osm_features_geojson, updated_at, a.username AS updated_by FROM campus_geofences g LEFT JOIN admins a ON a.id = g.updated_by_admin_id WHERE g.id = 1 LIMIT 1');
$mapSetup = $setupQuery->fetch_assoc() ?: null;
$legacyBounds = $mapSetup && $mapSetup['south_lat'] !== null && $mapSetup['west_lng'] !== null && $mapSetup['north_lat'] !== null && $mapSetup['east_lng'] !== null ? [[(float) $mapSetup['south_lat'], (float) $mapSetup['west_lng']], [(float) $mapSetup['north_lat'], (float) $mapSetup['east_lng']]] : null;
$savedFence = $mapSetup && !empty($mapSetup['boundary_geojson']) ? json_decode($mapSetup['boundary_geojson'], true) : null;
$savedPathway = $mapSetup && !empty($mapSetup['pathway_geojson']) ? json_decode($mapSetup['pathway_geojson'], true) : null;
$savedOsmFeatures = $mapSetup && !empty($mapSetup['osm_features_geojson']) ? json_decode($mapSetup['osm_features_geojson'], true) : null;
// Buildings and roads saved for an older fence (kept until they are loaded again).
$savedOsmOutdated = is_array($savedOsmFeatures) && isset($savedOsmFeatures['fence']) && $savedOsmFeatures['fence'] !== geofence_fingerprint($mapSetup['boundary_geojson'] ?? null);
$safetyMarkers = safety_markers($conn);
// Who gets the emergency alert (beside the Emergency button): only for staff who may also send campus alerts.
$canPickAudience = admin_can('emergency.control') && admin_can('alerts.send');
$mapLock = map_lock_state($conn); // includes/map_lock.php
$canLockMap = admin_can('map.manage');
$audienceCourses = $canPickAudience ? array_column(run_query($conn, "SELECT DISTINCT u.department_course FROM users u WHERE " . alert_active_where() . " AND u.department_course <> '' ORDER BY u.department_course")->fetch_all(MYSQLI_ASSOC), 'department_course') : [];
$audienceBuildings = $canPickAudience ? run_query($conn, 'SELECT id, name FROM campus_buildings ORDER BY name')->fetch_all(MYSQLI_ASSOC) : [];
$safetyHazards = safety_hazards($conn);
$emergency = safety_emergency($conn);
$presets = safety_presets($conn);
$defaultPreset = null;
foreach ($presets as $candidate) {
    if ($candidate['isDefault']) { $defaultPreset = $candidate; break; }
}
$requestedTab = (string) ($_GET['tab'] ?? '');
$openTab = $emergency['active'] && $requestedTab === '' ? 'safety' : (in_array($requestedTab, ['places', 'safety'], true) ? $requestedTab : 'setup');
$flashOk = flash('ok');
$flashError = flash('error');
$activeNav = 'map-manager';
$pageTitle = 'Map Manager | Campus Presence';
$pageHeading = 'Map Manager';
// The map library's stylesheet goes in <head>, so the map never shows unstyled while loading.
$layoutHead = page_head_leaflet('../', true);
require __DIR__ . '/../includes/admin_layout_start.php';
$jsonFlags = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$trashIcon = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6m4-6v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>';
?>
<script>
// Compact (editor) or Classic layout, chosen with the switch at the top. Set before the page draws, so it doesn't jump.
try { if (localStorage.getItem('mm-ui') !== 'classic') document.body.classList.add('mm-pro'); } catch (_) { document.body.classList.add('mm-pro'); }
</script>
<div class="dashboard-head geo-head">
    <div><h2>Map Manager</h2><p class="page-subtitle">Campus geofence, safety places and emergency mode<?php echo $mapSetup ? ' · Fence saved ' . e(friendly_time($mapSetup['updated_at'])) . ($mapSetup['updated_by'] ? ' by ' . e($mapSetup['updated_by']) : '') : ''; ?></p></div>
    <div class="dashboard-head-actions">
        <?php // Map lock: while on, nothing on the map can be dragged or edited (emergency mode and danger areas still work). ?>
        <button type="button" class="mm-lock<?php echo $mapLock ? ' is-locked' : ''; ?>" id="map-lock" aria-pressed="<?php echo $mapLock ? 'true' : 'false'; ?>"<?php echo $canLockMap ? '' : ' disabled'; ?> data-tip="<?php echo $mapLock ? 'Map locked' : 'Lock the map'; ?>" data-tip-desc="<?php echo $mapLock ? e('Nothing on the map can be dragged or edited' . ($mapLock['by'] ? ' (locked by ' . $mapLock['by'] . ')' : '') . '. Emergency mode and danger areas still work. Click to unlock.') : 'Stops anything on the map (fence, places, paths, building areas) from being dragged or edited by accident. Emergency mode and danger areas still work.'; ?>">
            <svg class="mm-lock-closed" viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
            <svg class="mm-lock-open" viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 7.5-2"/></svg>
            <span id="map-lock-label"><?php echo $mapLock ? 'Locked' : 'Unlocked'; ?></span>
        </button>
        <div class="mm-ui-switch" role="group" aria-label="Layout">
            <button type="button" data-mm-ui="pro" data-tip="Compact layout" data-tip-desc="Editor style: tools on the left, details on the right, more room for the map. Hover a tool to see what it does.">Compact</button>
            <button type="button" data-mm-ui="classic" data-tip="Classic layout" data-tip-desc="The original layout with step-by-step cards on the left.">Classic</button>
        </div>
        <button type="button" class="geo-emergency-chip<?php echo $emergency['active'] ? ' is-active' : ''; ?>" id="emergency-chip" data-open-tab="safety">
            <span class="geo-emergency-chip-dot" aria-hidden="true"></span><span id="emergency-chip-label"><?php echo $emergency['active'] ? 'Emergency active' : 'No emergency'; ?></span>
        </button>
        <?php if ($canPickAudience): ?><button type="button" class="geo-alert-audience" id="alert-audience-button" aria-haspopup="dialog" title="Who gets the emergency alert"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M7 12h10M10 18h4"/></svg><span data-audience-label>Alert: Everyone</span></button><?php endif; ?>
        <button type="button" class="geo-panic<?php echo $emergency['active'] ? ' is-active' : ''; ?>" id="panic-button"<?php echo admin_can('emergency.control') ? '' : ' hidden'; ?> title="<?php echo $emergency['active'] ? 'End emergency mode' : 'Start emergency mode'; ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/></svg><span id="panic-label" aria-live="polite"><?php echo $emergency['active'] ? 'End emergency' : 'Emergency'; ?></span></button>
    </div>
</div>
<?php if ($flashOk): ?><div class="alert alert-ok" role="status"><?php echo e($flashOk); ?></div><?php endif; ?>
<?php if (!admin_can('map.manage') || !admin_can('emergency.control')): ?><div class="alert alert-info geo-access-note" role="note"><?php echo admin_can('map.manage') ? 'Your role can edit the map but not start or end emergencies.' : 'Your role can run emergencies (emergency mode, danger areas and saved setups) but not edit the campus map or safety places.'; ?></div><?php endif; ?>
<?php if ($flashError): ?><div class="alert alert-error" role="alert"><?php echo e($flashError); ?></div><?php endif; ?>

<div class="geo-layout">
    <?php
    // Compact layout: a tool strip (like an image editor's). Each tool presses the matching button in the panel, so both
    // layouts behave the same; data-tip / data-tip-desc / data-key feed the hover tooltip (see the script below).
    $stripTools = [
        ['Campus', [
            ['for' => 'draw-fence', 'tab' => 'setup', 'key' => 'F', 'tip' => 'Draw campus fence', 'desc' => 'Click around the campus boundary, then click the first point to close it. This is the geofence.', 'icon' => '<path d="M5 7.5 11 4l8 3-1.5 10L9 20l-5-5.5L5 7.5Z"/><circle cx="11" cy="4" r="1.2"/><circle cx="19" cy="7" r="1.2"/><circle cx="9" cy="20" r="1.2"/>'],
            ['for' => 'edit-fence', 'tab' => 'setup', 'key' => 'E', 'tip' => 'Edit fence points', 'desc' => 'Drag points to move them, drag a faded middle point to add one, right-click a point to delete it. Press again to finish.', 'icon' => '<path d="M4 20h4L19 9l-4-4L4 16v4Z"/><path d="m13 7 4 4"/>'],
            ['for' => 'draw-user-area', 'tab' => 'setup', 'key' => 'A', 'tip' => 'Draw user map area', 'desc' => 'Drag a rectangle: the part of the map people can move around in on their campus map.', 'icon' => '<path d="M4 9V4h5M15 4h5v5M20 15v5h-5M9 20H4v-5"/>'],
            ['for' => 'draw-path', 'tab' => 'setup', 'key' => 'P', 'tip' => 'Draw campus path', 'desc' => 'Click along a walking route, then double-click to finish. Shown highlighted on the campus map.', 'icon' => '<circle cx="6" cy="18" r="2"/><circle cx="18" cy="6" r="2"/><path d="M8 18h7a3 3 0 0 0 0-6H9a3 3 0 0 1 0-6h7"/>'],
            ['for' => 'load-osm', 'tab' => 'setup', 'key' => 'B', 'tip' => 'Load buildings & roads', 'desc' => 'Fetches building outlines and roads inside the fence from OpenStreetMap. Save them so the map loads instantly.', 'icon' => '<path d="M3 21h18M5 21V8l7-4v17M12 21V10l7 3v8"/>'],
        ]],
        ['Places', [
            ['tab' => 'places', 'key' => 'M', 'tip' => 'Safety places', 'desc' => 'Opens the places list: drag a type (assembly point, clinic, exit…) onto the map, or click a pin to edit it.', 'icon' => '<path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11Z"/><circle cx="12" cy="10" r="2.5"/>'],
        ]],
        ['Emergency', [
            ['for' => 'draw-hazard', 'tab' => 'safety', 'key' => 'D', 'tip' => 'Mark danger area', 'desc' => 'Click around an area people must avoid, then click the first point. Evacuation routes go around it.', 'icon' => '<path d="M12 4 21 20H3L12 4Z"/><path d="M12 10v4.5M12 17v.5"/>', 'tone' => 'danger'],
            ['tab' => 'safety', 'key' => 'G', 'tip' => 'Emergency mode', 'desc' => 'Start or end emergency mode, and save setups for a one-click start.', 'icon' => '<path d="M5 21V4h11l-2 4 2 4H5"/>'],
        ]],
        ['Test', [
            ['for' => 'test-point', 'tab' => 'setup', 'key' => 'T', 'tip' => 'Test geofence', 'desc' => 'Click any spot on the map to see whether it counts as on campus.', 'icon' => '<path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11Z"/><path d="m9.5 10 2 2 3.5-3.5"/>'],
            ['for' => 'test-route', 'tab' => 'setup', 'key' => 'R', 'tip' => 'Test evacuation route', 'desc' => 'Click a spot to see the walking route from there to the nearest safe place.', 'icon' => '<circle cx="13.5" cy="4.5" r="1.8"/><path d="M8 21l2.5-6.5L14 17v4M10.5 14.5 12 9l-3.5 1.5L7 13M12 9l2.5 2.5L18 12"/>'],
            ['for' => 'sim-evac', 'tab' => 'setup', 'tip' => 'Evacuation drill', 'desc' => 'Simulates a crowd walking to the assembly points and how it shares out between them.', 'icon' => '<circle cx="7" cy="6" r="2"/><circle cx="17" cy="6" r="2"/><circle cx="12" cy="11" r="2"/><path d="M4 21v-3a3 3 0 0 1 3-3M20 21v-3a3 3 0 0 0-3-3M8 21v-2a4 4 0 0 1 8 0v2"/>'],
        ]],
    ];
    ?>
    <nav class="mm-strip" aria-label="Map tools">
        <?php foreach ($stripTools as [$group, $tools]): ?>
        <div class="mm-strip-group" role="group" aria-label="<?php echo e($group); ?>">
            <?php foreach ($tools as $tool): ?>
            <button type="button" class="mm-strip-tool<?php echo !empty($tool['tone']) ? ' is-' . e($tool['tone']) : ''; ?>"<?php echo !empty($tool['for']) ? ' data-mm-for="' . e($tool['for']) . '"' : ''; ?> data-mm-tab="<?php echo e($tool['tab']); ?>" data-tip="<?php echo e($tool['tip']); ?>" data-tip-desc="<?php echo e($tool['desc']); ?>"<?php echo !empty($tool['key']) ? ' data-key="' . e($tool['key']) . '"' : ''; ?> aria-label="<?php echo e($tool['tip']); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><?php echo $tool['icon']; ?></svg></button>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
        <!-- The map's own buttons (search, fit, layers, full screen, hide panel); in Compact they leave the map. -->
        <div class="mm-strip-group" role="group" aria-label="View">
            <button type="button" class="mm-strip-tool" data-mm-search aria-expanded="false" aria-controls="place-search" data-tip="Search" data-tip-desc="Find a place or address and fly the map there." data-key="/" aria-label="Search for a place"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg></button>
            <button type="button" class="mm-strip-tool" data-mm-for="reset-view" data-tip="Fit view" data-tip-desc="Zooms to show the whole campus and everything on it." aria-label="Fit view"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M12 2v4M12 18v4M2 12h4M18 12h4"/></svg></button>
            <button type="button" class="mm-strip-tool" data-mm-for="layers-toggle" data-tip="Layers" data-tip-desc="Map style (soft, standard, dark, satellite) and what to show on the map." aria-label="Layers"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 13 9 5 9-5"/></svg></button>
            <button type="button" class="mm-strip-tool" data-mm-for="fullscreen-map" data-tip="Full screen" data-tip-desc="Fills the screen with the map and its tools. Press again, or Esc, to leave." aria-label="Full screen"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg></button>
            <button type="button" class="mm-strip-tool" data-mm-for="panel-toggle" data-tip="Hide panel" data-tip-desc="More room for the map; the panel on the right folds away." aria-label="Hide panel"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M15 4v16"/></svg></button>
        </div>
        <div class="mm-strip-group mm-strip-end">
            <button type="button" class="mm-strip-tool" data-mm-for="undo-map-change" data-tip="Undo" data-tip-desc="Undo the last change to the fence, map area or path." aria-label="Undo"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/></svg></button>
            <button type="button" class="mm-strip-tool is-save" data-mm-for="save-fence" data-tip="Save campus changes" data-tip-desc="Saves the fence, map area and path. Lights up when there is something to save." aria-label="Save campus changes"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4h11l3 3v13H5V4Z"/><path d="M8 4v5h7V4M8 20v-6h8v6"/></svg></button>
        </div>
    </nav>
    <aside class="card geo-panel" id="geo-panel">
        <div class="panel-resize" data-panel-resize role="separator" aria-orientation="vertical" aria-label="Resize the panel (drag, or use the arrow keys; double-click to reset)" title="Drag to resize · double-click to reset" tabindex="0"></div>
        <div class="geo-tabs" role="tablist" aria-label="Map Manager sections">
            <button type="button" role="tab" id="geo-tab-setup" aria-controls="geo-panel-setup" aria-selected="<?php echo $openTab === 'setup' ? 'true' : 'false'; ?>" data-geo-tab="setup">Campus<span class="geo-tab-dot" id="geo-tab-dirty" title="Unsaved changes" hidden></span></button>
            <button type="button" role="tab" id="geo-tab-places" aria-controls="geo-panel-places" aria-selected="<?php echo $openTab === 'places' ? 'true' : 'false'; ?>" data-geo-tab="places">Places<span class="geo-tab-count" id="geo-tab-places-count"><?php echo count($safetyMarkers) ?: ''; ?></span></button>
            <button type="button" role="tab" id="geo-tab-safety" aria-controls="geo-panel-safety" aria-selected="<?php echo $openTab === 'safety' ? 'true' : 'false'; ?>" data-geo-tab="safety">Emergency<span class="geo-tab-alert" id="geo-tab-alert" <?php echo $emergency['active'] ? '' : 'hidden'; ?>>Live</span></button>
        </div>

        <!-- Campus: the geofence and what users see -->
        <div class="geo-tab-panel" id="geo-panel-setup" role="tabpanel" aria-labelledby="geo-tab-setup" <?php echo $openTab === 'setup' ? '' : 'hidden'; ?>>
            <div class="geo-panel-scroll">
                <p class="geo-panel-intro">Draw the campus outline used for the geofence, then choose what users see on their campus map.</p>
                <ol class="geo-steps">
                    <li class="geo-step" data-step="fence">
                        <div class="geo-step-head"><span class="geo-step-icon" style="--step:#b85f66" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 7.5 11 4l8 3-1.5 10L9 20l-5-5.5L5 7.5Z"/><circle cx="11" cy="4" r="1.2"/><circle cx="19" cy="7" r="1.2"/><circle cx="9" cy="20" r="1.2"/></svg><b>1</b></span><div><h3>Campus fence</h3><p class="geo-step-status" id="fence-status">Not drawn</p></div></div>
                        <p class="geo-step-help">Click around the campus boundary, then click the first point to close it. The shaded band outside it is the <?php echo PRESENCE_FENCE_BUFFER_METRES; ?> m buffer zone: inside the fence counts as on campus, and a phone in the band keeps its last side, so GPS drift near the fence doesn't flip people in and out. Only staff see it.</p>
                        <div class="geo-step-actions"><button type="button" class="btn-outline btn-sm" id="draw-fence">Draw</button><button type="button" class="btn-outline btn-sm" id="edit-fence" disabled>Edit points</button><button type="button" class="btn-icon-danger" id="delete-fence" disabled aria-label="Delete fence" title="Delete fence"><?php echo $trashIcon; ?></button></div>
                    </li>
                    <li class="geo-step" data-step="area">
                        <div class="geo-step-head"><span class="geo-step-icon" style="--step:#3b82a0" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 9V4h5M15 4h5v5M20 15v5h-5M9 20H4v-5"/><path d="M9 12h6M12 9v6"/></svg><b>2</b></span><div><h3>User map area <span class="geo-step-optional">Optional</span></h3><p class="geo-step-status" id="area-status">Fits the fence</p></div></div>
                        <p class="geo-step-help">The rectangle people can move around in on their campus map.</p>
                        <div class="geo-step-actions"><button type="button" class="btn-outline btn-sm" id="draw-user-area">Draw</button><button type="button" class="btn-outline btn-sm" id="edit-user-area" disabled>Resize</button><button type="button" class="btn-icon-danger" id="delete-user-area" disabled aria-label="Delete map area" title="Delete map area"><?php echo $trashIcon; ?></button></div>
                    </li>
                    <li class="geo-step" data-step="path">
                        <div class="geo-step-head"><span class="geo-step-icon" style="--step:#1677ff" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="6" cy="18" r="2"/><circle cx="18" cy="6" r="2"/><path d="M8 18h7a3 3 0 0 0 0-6H9a3 3 0 0 1 0-6h7"/></svg><b>3</b></span><div><h3>Campus path <span class="geo-step-optional">Optional</span></h3><p class="geo-step-status" id="path-status">None</p></div></div>
                        <p class="geo-step-help">A highlighted walking route. Double-click to finish drawing.</p>
                        <div class="geo-step-actions"><button type="button" class="btn-outline btn-sm" id="draw-path">Draw</button><button type="button" class="btn-outline btn-sm" id="edit-path" disabled>Edit points</button><button type="button" class="btn-icon-danger" id="clear-path" disabled aria-label="Clear path" title="Clear path"><?php echo $trashIcon; ?></button></div>
                    </li>
                    <li class="geo-step" data-step="details">
                        <div class="geo-step-head"><span class="geo-step-icon" style="--step:#e98b35" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M3 21h18M5 21V8l7-4v17M12 21V10l7 3v8M8 10v.01M8 13v.01M8 16v.01M15 15v.01M15 18v.01"/></svg><b>4</b></span><div><h3>Buildings &amp; roads</h3><p class="geo-step-status" id="details-status">Not loaded</p></div></div>
                        <p class="geo-step-help">Outlines from OpenStreetMap inside the fence, saved so the campus map loads instantly.</p>
                        <div class="geo-step-actions"><button type="button" class="btn-outline btn-sm" id="load-osm">Load from OSM</button><button type="button" class="btn-outline btn-sm" id="save-map-data" disabled>Save details</button></div>
                    </li>
                </ol>
                <section class="geo-testing" aria-labelledby="geo-testing-title">
                    <h3 class="geo-testing-title" id="geo-testing-title">Testing</h3>
                    <div class="geo-test-row">
                        <span class="geo-step-icon geo-step-icon-quiet" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11Z"/><path d="m9.5 10 2 2 3.5-3.5"/></svg></span>
                        <div><strong>Geofence</strong><p class="geo-step-status" id="test-status">Is a spot on campus?</p></div>
                        <button type="button" class="btn-outline btn-sm" id="test-point" aria-pressed="false" title="Click a spot on the map to check it">Test</button>
                    </div>
                    <div class="geo-test-row">
                        <span class="geo-step-icon geo-step-icon-quiet" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="13.5" cy="4.5" r="1.8"/><path d="M8 21l2.5-6.5L14 17v4M10.5 14.5 12 9l-3.5 1.5L7 13M12 9l2.5 2.5L18 12"/></svg></span>
                        <div><strong>Evacuation route</strong><p class="geo-step-status" id="route-status">Walking route to the nearest safe place</p></div>
                        <button type="button" class="btn-outline btn-sm" id="test-route" aria-pressed="false" title="Click a spot on the map to see its route">Test</button>
                    </div>
                    <div class="geo-test-row">
                        <span class="geo-step-icon geo-step-icon-quiet" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="7" cy="6" r="2"/><circle cx="17" cy="6" r="2"/><circle cx="12" cy="11" r="2"/><path d="M4 21v-3a3 3 0 0 1 3-3M20 21v-3a3 3 0 0 0-3-3M8 21v-2a4 4 0 0 1 8 0v2"/></svg></span>
                        <div><strong>Evacuation drill</strong><p class="geo-step-status">Simulate a crowd and how it shares out</p></div>
                        <button type="button" class="btn-outline btn-sm" id="sim-evac" title="Simulate many people walking to the assembly points">Simulate</button>
                    </div>
                </section>
                <?php if ($mapSetup): ?>
                <form method="post" class="geo-remove" data-native onsubmit="return confirm('Remove the campus fence, map area, path and saved buildings? Safety places and danger areas are kept.')">
                    <input type="hidden" name="action" value="delete_fence"><button type="submit" class="btn-link-danger">Remove campus setup</button>
                </form>
                <?php endif; ?>
            </div>
            <div class="geo-panel-foot">
                <span class="geo-save-state" data-save-state>All changes saved</span>
                <button type="submit" form="fence-form" id="save-fence" disabled>Save</button>
            </div>
        </div>

        <!-- Places: safety markers -->
        <div class="geo-tab-panel" id="geo-panel-places" role="tabpanel" aria-labelledby="geo-tab-places" <?php echo $openTab === 'places' ? '' : 'hidden'; ?>>
            <div class="geo-panel-scroll">
                <section class="geo-section">
                    <div class="geo-section-head"><h3>Add a place</h3><p id="place-hint">Drag a type onto the map, or pick it and click its spot.</p></div>
                    <div class="safety-type-grid">
                        <?php foreach (SAFETY_MARKER_TYPES as $typeKey => $typeMeta): ?>
                        <button type="button" class="safety-type" data-place-type="<?php echo e($typeKey); ?>" aria-pressed="false" title="Add <?php echo e(strtolower($typeMeta['label'])); ?>"><?php echo safety_icon($typeKey); ?><span><?php echo e($typeMeta['label']); ?></span></button>
                        <?php endforeach; ?>
                    </div>
                </section>
                <section class="geo-section">
                    <div class="geo-section-head geo-section-head-row">
                        <div><h3>On the map</h3><p id="marker-count">None yet</p></div>
                        <label for="marker-filter" class="visually-hidden">Show</label>
                        <select id="marker-filter" class="safety-filter"><option value="">All types</option><?php foreach (SAFETY_MARKER_TYPES as $typeKey => $typeMeta): ?><option value="<?php echo e($typeKey); ?>"><?php echo e($typeMeta['plural']); ?></option><?php endforeach; ?></select>
                    </div>
                    <ul class="safety-list" id="marker-list"></ul>
                </section>
            </div>
            <div class="geo-panel-foot geo-panel-foot-quiet">
                <span>Click a pin to edit it, or drag it to move it.</span>
                <button type="button" class="btn-outline btn-sm" id="print-safety">Print / PDF</button>
            </div>
        </div>

        <!-- Emergency: emergency mode, danger areas and saved setups -->
        <div class="geo-tab-panel" id="geo-panel-safety" role="tabpanel" aria-labelledby="geo-tab-safety" <?php echo $openTab === 'safety' ? '' : 'hidden'; ?>>
            <div class="geo-panel-scroll">
                <section class="safety-emergency<?php echo $emergency['active'] ? ' is-active' : ''; ?>" id="emergency-card">
                    <div class="safety-emergency-head">
                        <span class="safety-emergency-dot" aria-hidden="true"></span>
                        <div><h3>Emergency mode</h3><p id="emergency-status"><?php echo $emergency['active'] ? 'On' . ($emergency['startedAt'] ? ' for ' . e(emergency_duration_text(intdiv(max(0, time() - strtotime($emergency['startedAt'])), 60))) : '') . ' · users see the emergency banner · it stays on until someone ends it' : 'Off · the campus map looks normal'; ?></p></div>
                    </div>
                    <div id="emergency-off" <?php echo $emergency['active'] ? 'hidden' : ''; ?>>
                        <?php // One start button per saved setup (the default first); the script redraws them when setups change. ?>
                        <div class="safety-quick-list" id="emergency-quick-list">
                            <?php foreach ($presets as $quickPreset): ?>
                            <button type="button" class="safety-quick-start" data-quick-preset="<?php echo (int) $quickPreset['id']; ?>">
                                <span class="safety-quick-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/></svg></span>
                                <span><strong>Start emergency: <?php echo e($quickPreset['name']); ?></strong><small><?php echo $quickPreset['isDefault'] ? 'Default (red button) · ' : ''; ?><?php echo $quickPreset['notify'] ? 'Shows the banner · sends the alert' : 'Shows the banner · no alert'; ?></small></span>
                            </button>
                            <?php endforeach; ?>
                        </div>
                        <p class="safety-quick-hint" id="emergency-no-default" <?php echo $presets ? 'hidden' : ''; ?>>No saved setups yet. Save one below for a one-click start.</p>
                        <details class="safety-custom-start" <?php echo $presets ? '' : 'open'; ?>>
                            <summary>Start with a custom message</summary>
                            <div class="safety-custom-body">
                                <label for="emergency-message">Message for users</label>
                                <textarea id="emergency-message" rows="2" maxlength="255" placeholder="Example: Earthquake. Go to the nearest open assembly point."></textarea>
                                <label class="safety-check"><input type="checkbox" id="emergency-notify" checked> Also send an emergency alert<?php echo $canPickAudience ? ' (to who you chose beside the Emergency button)' : ' to everyone'; ?></label>
                                <button type="button" class="btn-danger" id="emergency-start">Start emergency mode</button>
                            </div>
                        </details>
                    </div>
                    <div id="emergency-on" <?php echo $emergency['active'] ? '' : 'hidden'; ?>>
                        <p class="safety-emergency-setup" id="emergency-setup" <?php echo $emergency['presetName'] ? '' : 'hidden'; ?>>Setup in use: <strong><?php echo e((string) $emergency['presetName']); ?></strong></p>
                        <p class="safety-emergency-message" id="emergency-current"><?php echo e($emergency['message']); ?></p>
                        <label class="safety-check" id="emergency-restore-row" <?php echo $emergency['canRestore'] ? '' : 'hidden'; ?>><input type="checkbox" id="emergency-restore" checked> Put places and danger areas back to how they were before</label>
                        <button type="button" class="btn-outline" id="emergency-end">End emergency mode</button>
                    </div>
                </section>

                <section class="geo-section">
                    <div class="geo-section-head geo-section-head-row">
                        <div><h3>Danger areas</h3><p id="hazard-count">None</p></div>
                        <button type="button" class="btn-outline btn-sm safety-hazard-btn" id="draw-hazard"><span class="safety-hazard-swatch" aria-hidden="true"></span>Mark area</button>
                    </div>
                    <ul class="safety-list" id="hazard-list"></ul>
                </section>

                <section class="geo-section">
                    <div class="geo-section-head geo-section-head-row">
                        <div><h3>Saved setups</h3><p id="preset-count">None yet</p></div>
                        <button type="button" class="btn-outline btn-sm" id="preset-new">Save current</button>
                    </div>
                    <ul class="safety-list" id="preset-list"></ul>
                </section>
            </div>
        </div>
    </aside>

    <section class="card geo-map-card">
        <div class="geo-map-frame">
            <div id="campus-map" class="campus-map geo-map mm-map<?php echo $emergency['active'] ? ' is-emergency' : ''; ?>" role="application" aria-label="Campus geofence and emergency map editor"></div>

            <div class="geo-overlay geo-overlay-search">
                <div class="geo-search-row">
                <button type="button" class="geo-tool geo-panel-toggle" id="panel-toggle" aria-controls="geo-panel" aria-pressed="false" aria-label="Hide tools" title="Hide tools"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16"/><path class="geo-panel-toggle-arrow" d="m15 10-2 2 2 2"/></svg></button>
                <form class="geo-search" id="place-search" role="search" data-native>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg>
                    <label for="place-query" class="visually-hidden">Find a place</label>
                    <input id="place-query" type="search" placeholder="Search for a place or address" autocomplete="off">
                </form>
                </div>
                <ul class="geo-search-results" id="place-results" hidden></ul>
            </div>

            <div class="geo-overlay geo-overlay-tools" role="toolbar" aria-label="Map tools">
                <button type="button" class="geo-tool" id="undo-map-change" disabled title="Undo the last shape change" aria-label="Undo"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/></svg></button>
                <button type="button" class="geo-tool" id="reset-view" title="Fit everything in view" aria-label="Fit view"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M12 2v4M12 18v4M2 12h4M18 12h4"/></svg></button>
                <button type="button" class="geo-tool" id="fullscreen-map" aria-pressed="false" title="Full screen (Esc to leave)" aria-label="Full screen"><svg viewBox="0 0 24 24" aria-hidden="true"><path data-fs-icon d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg></button>
                <div class="geo-layers">
                    <button type="button" class="geo-tool geo-tool-wide" id="layers-toggle" aria-expanded="false" aria-controls="layers-menu"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 13 9 5 9-5"/></svg><span>Layers</span></button>
                    <div class="geo-layers-menu" id="layers-menu" hidden>
                        <p class="geo-layers-title">Map style</p>
                        <div class="occ-base-options geo-base-options" role="radiogroup" aria-label="Map style">
                            <?php foreach (['soft' => 'Soft', 'standard' => 'Standard', 'dark' => 'Dark', 'satellite' => 'Satellite'] as $key => $label): ?>
                            <label><input type="radio" name="mm_base" value="<?php echo $key; ?>"><span class="occ-base-swatch is-<?php echo $key; ?>" aria-hidden="true"></span><span><?php echo $label; ?></span></label>
                            <?php endforeach; ?>
                        </div>
                        <hr>
                        <p class="geo-layers-title">Show on map</p>
                        <button type="button" class="geo-layer" data-layer="fence" aria-pressed="true"><i style="--swatch:#b85f66"></i>Fence, buffer zone &amp; map area</button>
                        <button type="button" class="geo-layer" data-layer="details" aria-pressed="true"><i style="--swatch:#e98b35"></i>Buildings, roads &amp; path</button>
                        <button type="button" class="geo-layer" data-layer="markers" aria-pressed="true"><i style="--swatch:#1f8a5b"></i>Safety places</button>
                        <button type="button" class="geo-layer" data-layer="hazards" aria-pressed="true"><i style="--swatch:#c62f3a"></i>Danger areas</button>
                        <hr>
                        <button type="button" class="geo-layer geo-layer-switch" data-layer="emergency" aria-pressed="<?php echo $emergency['active'] ? 'true' : 'false'; ?>"><i style="--swatch:#6b6f7b"></i>Emergency view<small>Grey map, like users see in an emergency</small></button>
                        <p class="geo-layers-note">Places and danger areas are stored in this system, not on OpenStreetMap. Nobody's location is tracked.</p>
                    </div>
                </div>
            </div>

            <div class="geo-overlay geo-overlay-status" role="status" aria-live="polite">
                <span id="map-position"><?php echo $mapSetup ? 'Your saved setup is shown.' : 'Search for your campus, then draw the fence.'; ?></span>
                <button type="button" class="geo-status-action" id="undo-move" hidden>Undo move</button>
                <button type="button" class="geo-status-action" id="cancel-mode" hidden>Cancel</button>
            </div>
        </div>
    </section>
</div>

<form method="post" id="fence-form" data-native hidden>
    <input type="hidden" name="action" value="save_fence"><input type="hidden" name="south_lat" id="south-lat"><input type="hidden" name="west_lng" id="west-lng"><input type="hidden" name="north_lat" id="north-lat"><input type="hidden" name="east_lng" id="east-lng"><input type="hidden" name="boundary_geojson" id="boundary-geojson"><input type="hidden" name="pathway_geojson" id="pathway-geojson">
</form>

<dialog class="report-sheet safety-sheet" id="marker-dialog" aria-labelledby="marker-dialog-title">
    <form id="marker-form" data-native novalidate>
        <header class="report-sheet-head">
            <span class="safety-icon safety-icon-lg" id="marker-dialog-icon" aria-hidden="true"></span>
            <div class="report-sheet-title"><h2 id="marker-dialog-title">New place</h2><p id="marker-dialog-position"></p></div>
            <button type="button" class="user-manage-close" data-close-dialog aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </header>
        <div class="report-sheet-body">
            <p class="alert alert-error" id="marker-error" role="alert" hidden></p>
            <input type="hidden" name="id"><input type="hidden" name="lat"><input type="hidden" name="lng">
            <div class="safety-form-row">
                <div><label for="marker-type">Type</label><select id="marker-type" name="marker_type"><?php foreach (SAFETY_MARKER_TYPES as $typeKey => $typeMeta): ?><option value="<?php echo e($typeKey); ?>"><?php echo e($typeMeta['label']); ?></option><?php endforeach; ?></select></div>
                <div><label for="marker-name">Name</label><input id="marker-name" name="name" maxlength="120" required placeholder="Example: Main field"></div>
            </div>
            <fieldset class="safety-status-field">
                <legend>Status right now</legend>
                <div class="safety-status-options">
                    <?php foreach (SAFETY_MARKER_STATUSES as $statusKey => $statusMeta): ?>
                    <label class="tone-<?php echo e($statusMeta['tone']); ?>"><input type="radio" name="status" value="<?php echo e($statusKey); ?>"<?php echo $statusKey === 'open' ? ' checked' : ''; ?>><span><?php echo e($statusMeta['label']); ?></span></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <div class="safety-form-row">
                <div id="marker-capacity-field"><label for="marker-capacity">Capacity <small>(people)</small></label><input id="marker-capacity" name="capacity" type="number" min="1" max="100000" inputmode="numeric" placeholder="Optional"></div>
                <div><label for="marker-contact">Contact person or number</label><input id="marker-contact" name="contact" maxlength="120" placeholder="Optional"></div>
            </div>
            <div><label for="marker-description">Notes</label><textarea id="marker-description" name="description" rows="3" maxlength="500" placeholder="Optional. Example: Enter through Gate 2. Wheelchair accessible."></textarea></div>
            <label class="safety-check"><input type="checkbox" name="is_public" value="1" id="marker-public"> <span>Show to users on the campus map <small id="marker-public-hint"></small></span></label>
        </div>
        <footer class="report-sheet-foot">
            <button type="button" class="btn-link-danger" id="marker-delete" hidden>Delete place</button>
            <div class="report-sheet-actions"><button type="button" class="btn-outline" data-close-dialog>Cancel</button><button type="submit" id="marker-save">Save place</button></div>
        </footer>
    </form>
</dialog>

<dialog class="report-sheet safety-sheet" id="hazard-dialog" aria-labelledby="hazard-dialog-title">
    <form id="hazard-form" data-native novalidate>
        <header class="report-sheet-head">
            <span class="safety-icon safety-icon-lg safety-icon-hazard" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="<?php echo e(SAFETY_MARKER_TYPES['hazard']['icon']); ?>"/></svg></span>
            <div class="report-sheet-title"><h2 id="hazard-dialog-title">New danger area</h2><p>People will be told to stay away from it.</p></div>
            <button type="button" class="user-manage-close" data-close-dialog aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </header>
        <div class="report-sheet-body">
            <p class="alert alert-error" id="hazard-error" role="alert" hidden></p>
            <input type="hidden" name="geometry">
            <div class="safety-form-row">
                <div><label for="hazard-type">Kind of danger</label><select id="hazard-type" name="hazard_type"><?php foreach (SAFETY_HAZARD_TYPES as $hazardKey => $hazardLabel): ?><option value="<?php echo e($hazardKey); ?>"><?php echo e($hazardLabel); ?></option><?php endforeach; ?></select></div>
                <div><label for="hazard-name">Name</label><input id="hazard-name" name="name" maxlength="120" required placeholder="Example: Flooded parking lot"></div>
            </div>
            <div><label for="hazard-note">What people should do</label><textarea id="hazard-note" name="note" rows="3" maxlength="500" placeholder="Optional. Example: Use the north gate instead."></textarea></div>
        </div>
        <footer class="report-sheet-foot">
            <span></span>
            <div class="report-sheet-actions"><button type="button" class="btn-outline" data-close-dialog>Cancel</button><button type="submit" class="btn-danger" id="hazard-save">Save danger area</button></div>
        </footer>
    </form>
</dialog>

<dialog class="report-sheet safety-sheet" id="preset-save-dialog" aria-labelledby="preset-save-title">
    <form id="preset-save-form" data-native novalidate>
        <header class="report-sheet-head">
            <span class="safety-icon safety-icon-lg safety-icon-preset" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 3h12v18l-6-4-6 4V3Z"/></svg></span>
            <div class="report-sheet-title"><h2 id="preset-save-title">Save current setup</h2><p id="preset-save-sub">Saves each place's status and the danger areas as they are on the map now.</p></div>
            <button type="button" class="user-manage-close" data-close-dialog aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </header>
        <div class="report-sheet-body">
            <p class="alert alert-error" id="preset-save-error" role="alert" hidden></p>
            <input type="hidden" name="id">
            <div>
                <label for="preset-name">Name</label>
                <input id="preset-name" name="name" maxlength="80" required placeholder="Example: Earthquake">
                <div class="safety-templates" id="preset-templates" role="group" aria-label="Quick names">
                    <?php foreach (array_keys(SAFETY_PRESET_TEMPLATES) as $templateName): ?><button type="button" class="safety-chip" data-template="<?php echo e($templateName); ?>"><?php echo e($templateName); ?></button><?php endforeach; ?>
                </div>
            </div>
            <div><label for="preset-message">Message for users</label><textarea id="preset-message" name="message" rows="3" maxlength="255" placeholder="Shown in the red banner while this setup is in use."></textarea></div>
            <p class="safety-summary" id="preset-save-summary"></p>
            <label class="safety-check" id="preset-replace-row" hidden><input type="checkbox" name="replace_map" value="1"> <span>Replace the saved places and danger areas with the current map <small id="preset-replace-hint"></small></span></label>
            <label class="safety-check"><input type="checkbox" name="notify" value="1" checked> Send an emergency alert to everyone when this setup is started</label>
            <label class="safety-check"><input type="checkbox" name="make_default" value="1"> <span>Make this the default setup <small>(used by the one-click start)</small></span></label>
        </div>
        <footer class="report-sheet-foot">
            <span></span>
            <div class="report-sheet-actions"><button type="button" class="btn-outline" data-close-dialog>Cancel</button><button type="submit" id="preset-save-button">Save setup</button></div>
        </footer>
    </form>
</dialog>

<dialog class="report-sheet safety-sheet" id="preset-dialog" aria-labelledby="preset-title">
    <header class="report-sheet-head">
        <span class="safety-icon safety-icon-lg safety-icon-preset" id="preset-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 3h12v18l-6-4-6 4V3Z"/></svg></span>
        <div class="report-sheet-title"><h2 id="preset-title"></h2><p id="preset-sub"></p></div>
        <button type="button" class="user-manage-close" data-close-dialog aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
    </header>
    <div class="report-sheet-body">
        <p class="alert alert-error" id="preset-error" role="alert" hidden></p>
        <div class="safety-preset-block"><h4>Message for users</h4><p id="preset-message-view"></p></div>
        <div class="safety-preset-block"><h4>Places that are not available</h4><ul class="safety-preset-items" id="preset-places"></ul></div>
        <div class="safety-preset-block"><h4>Danger areas</h4><ul class="safety-preset-items" id="preset-hazards"></ul></div>
        <div class="safety-preset-tools">
            <button type="button" class="btn-outline btn-sm" id="preset-edit">Edit</button>
            <button type="button" class="btn-outline btn-sm" id="preset-default"></button>
            <button type="button" class="btn-link-danger" id="preset-delete">Delete</button>
        </div>
    </div>
    <footer class="report-sheet-foot">
        <span class="safety-foot-note">Replaces the current danger areas.</span>
        <div class="report-sheet-actions"><button type="button" class="btn-outline" id="preset-apply">Show on map only</button><button type="button" class="btn-danger" id="preset-start">Start emergency</button></div>
    </footer>
</dialog>

<section class="safety-print" id="safety-print" aria-hidden="true"></section>


<!-- Evacuation drill: a floating window. Made-up people only; nothing is saved. -->
<section class="sim-window evac-sim" id="evac-sim" role="dialog" aria-modal="false" aria-labelledby="evac-sim-title" hidden>
    <header class="occ-sim-bar" data-sim-drag title="Drag to move">
        <span class="occ-sim-badge">Simulation</span>
        <strong id="evac-sim-title">Evacuation drill</strong>
        <span class="occ-sim-total"></span>
        <button type="button" class="occ-sim-win" data-sim-hide aria-expanded="true" title="Hide"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 12h12"/></svg><span class="visually-hidden">Hide</span></button>
        <button type="button" class="occ-sim-win is-close" data-evac-close title="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg><span class="visually-hidden">Close</span></button>
    </header>
    <div class="occ-sim-body">
        <p class="occ-sim-note">Places made-up people on campus and walks each one to an open assembly point, sharing them out by distance and space left. Nothing is saved.</p>
        <div class="evac-sim-controls">
            <label class="evac-sim-field"><span>People</span><input type="number" min="1" max="1000" step="1" value="100" data-evac-count></label>
            <fieldset class="evac-sim-field"><legend>Where they are</legend>
                <div class="ca-segment" role="radiogroup">
                    <label><input type="radio" name="evac_spread" value="campus" checked><span>Across campus</span></label>
                    <label><input type="radio" name="evac_spread" value="buildings"><span>Inside buildings</span></label>
                </div>
            </fieldset>
            <fieldset class="evac-sim-field evac-sim-capacity"><legend>Assembly point capacity</legend>
                <label><input type="radio" name="evac_capacity" value="own" checked><span>Each point's own capacity</span></label>
                <label><input type="radio" name="evac_capacity" value="same"><span>Same for every point:</span><input type="number" min="1" max="100000" value="10" data-evac-capacity disabled aria-label="People per assembly point"></label>
            </fieldset>
        </div>
        <div class="evac-sim-actions">
            <button type="button" class="btn btn-sm" data-evac-run>Run</button>
            <button type="button" class="btn-outline btn-sm" data-evac-shuffle title="Place the people somewhere else and run again">New positions</button>
            <button type="button" class="btn-outline btn-sm" data-evac-clear>Clear</button>
        </div>
        <p class="evac-sim-status" data-evac-status role="status" aria-live="polite"></p>
        <div class="evac-sim-results" data-evac-results hidden>
            <div class="evac-sim-summary" data-evac-summary></div>
            <ul class="evac-sim-points" data-evac-points></ul>
            <p class="evac-sim-key"><span><i class="is-placed"></i>Placed</span><span><i class="is-full"></i>No space left</span><span><i class="is-none"></i>No route</span></p>
        </div>
    </div>
</section>

<script src="../assets/vendor/leaflet/leaflet.js"></script>
<script src="../assets/vendor/leaflet-draw/leaflet.draw.js"></script>
<script src="../assets/js/safety-map.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/safety-map.js'); ?>"></script>
<script src="../assets/js/fence-buffer.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/fence-buffer.js'); ?>"></script>
<script src="../assets/js/evac-route.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/evac-route.js'); ?>"></script>
<script src="../assets/js/sim-window.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/sim-window.js'); ?>"></script>
<script src="../assets/js/panel-resize.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/panel-resize.js'); ?>"></script>
<script src="../assets/js/evac-sim.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/evac-sim.js'); ?>"></script>
<script>
(() => {
    const $ = (id) => document.getElementById(id);
    const say = (text) => { $('map-position').textContent = text; };

    // Tabs work even when the map library cannot load.
    function openTab(name) {
        document.querySelectorAll('[data-geo-tab]').forEach((tab) => {
            const selected = tab.dataset.geoTab === name;
            tab.setAttribute('aria-selected', String(selected));
            $(`geo-panel-${tab.dataset.geoTab}`).hidden = !selected;
        });
        const url = new URL(window.location.href);
        if (name === 'setup') url.searchParams.delete('tab'); else url.searchParams.set('tab', name);
        history.replaceState(null, '', url);
    }
    // Hide or show the tools panel so the map can use the full width. The choice is remembered.
    const geoLayout = document.querySelector('.geo-layout'), panelToggle = $('panel-toggle');
    let mapApi = null; // set once the map has loaded
    function setPanelHidden(hidden) {
        geoLayout.classList.toggle('is-panel-hidden', hidden);
        panelToggle.setAttribute('aria-pressed', String(hidden));
        panelToggle.setAttribute('aria-label', hidden ? 'Show tools' : 'Hide tools');
        panelToggle.title = hidden ? 'Show tools' : 'Hide tools';
        try { localStorage.setItem('mapManagerToolsHidden', hidden ? '1' : '0'); } catch (_) { /* storage unavailable */ }
        if (mapApi) mapApi.resize();
    }
    panelToggle.addEventListener('click', () => setPanelHidden(!geoLayout.classList.contains('is-panel-hidden')));
    // The panel's inner edge can be dragged wider or narrower; Compact and Classic each remember their own width.
    const panelHandle = document.querySelector('[data-panel-resize]');
    const compactUi = () => document.body.classList.contains('mm-pro');
    const panelSize = window.panelResize({ handle: panelHandle, layout: geoLayout, panel: $('geo-panel'), max: 560, onResize: () => mapApi?.invalidate(),
        cssVar: () => (compactUi() ? '--mm-panel-w' : '--geo-panel-w'), storageKey: () => (compactUi() ? 'mm-panel-w' : 'mm-classic-panel-w'),
        min: () => (compactUi() ? 240 : 260), edge: () => (compactUi() ? 'left' : 'right') });
    panelSize?.restore('--mm-panel-w', 'mm-panel-w');
    panelSize?.restore('--geo-panel-w', 'mm-classic-panel-w');
    try { if (localStorage.getItem('mapManagerToolsHidden') === '1') setPanelHidden(true); } catch (_) { /* storage unavailable */ }

    document.querySelectorAll('[data-geo-tab]').forEach((tab) => tab.addEventListener('click', () => openTab(tab.dataset.geoTab)));
    document.querySelectorAll('[data-open-tab]').forEach((button) => button.addEventListener('click', () => { setPanelHidden(false); openTab(button.dataset.openTab); }));
    // Arrow keys move between tabs, as in other tab lists.
    $('geo-tab-setup').parentElement.addEventListener('keydown', (event) => {
        if (!['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
        const tabs = [...document.querySelectorAll('[data-geo-tab]')];
        const next = tabs[(tabs.indexOf(document.activeElement) + (event.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
        next.focus(); openTab(next.dataset.geoTab);
    });

    // ---------- Compact layout: layout switch, tool strip and hover tips ----------
    const setUi = (mode) => {
        const pro = mode !== 'classic';
        document.body.classList.toggle('mm-pro', pro);
        document.querySelectorAll('[data-mm-ui]').forEach((button) => button.setAttribute('aria-pressed', String((button.dataset.mmUi === 'pro') === pro)));
        try { localStorage.setItem('mm-ui', pro ? 'pro' : 'classic'); } catch (_) { /* storage unavailable */ }
        fitWorkspace();
    };
    // The Compact workspace fills the window below the page header, however tall the header is (--mm-top in style.css).
    function fitWorkspace() {
        document.documentElement.style.setProperty('--mm-top', `${Math.round(geoLayout.getBoundingClientRect().top + window.scrollY)}px`);
        if (mapApi) mapApi.resize();
    }
    window.addEventListener('resize', fitWorkspace);
    setUi(document.body.classList.contains('mm-pro') ? 'pro' : 'classic');
    document.querySelectorAll('[data-mm-ui]').forEach((button) => button.addEventListener('click', () => setUi(button.dataset.mmUi)));

    // Each strip tool presses its panel button (same code path as Classic) and shows the matching panel tab.
    const stripTools = [...document.querySelectorAll('.mm-strip-tool')];
    let armedTool = null; // a draw tool waiting for clicks on the map; cleared when the map's Cancel goes away
    stripTools.forEach((tool) => {
        const target = tool.dataset.mmFor ? $(tool.dataset.mmFor) : null;
        // The panel's own buttons get the same tips, so hovering "Draw" in either layout says what it does.
        if (target && !target.dataset.tip) { target.dataset.tip = tool.dataset.tip; target.dataset.tipDesc = tool.dataset.tipDesc; }
        tool.addEventListener('click', () => {
            if (tool.dataset.mmTab) {
                const opensPanel = !target; // tab-only tools (Places, Emergency) need the panel
                if (opensPanel) setPanelHidden(false);
                openTab(tool.dataset.mmTab);
            }
            if (!target) return;
            target.click();
            armedTool = /^draw-/.test(target.id) ? tool : null;
            syncStrip();
        });
    });
    function syncStrip() {
        const cancelShown = !$('cancel-mode').hidden;
        if (!cancelShown) armedTool = null;
        stripTools.forEach((tool) => {
            const target = tool.dataset.mmFor ? $(tool.dataset.mmFor) : null;
            if (!target) { if (tool.dataset.mmTab) tool.classList.toggle('is-active', !$(`geo-panel-${tool.dataset.mmTab}`).hidden && !geoLayout.classList.contains('is-panel-hidden')); return; }
            tool.disabled = target.disabled;
            const label = target.textContent.trim();
            tool.classList.toggle('is-active', tool === armedTool || target.getAttribute('aria-pressed') === 'true' || target.getAttribute('aria-expanded') === 'true' || label === 'Done' || label === 'Stop');
            if (target === panelToggle) tool.dataset.tip = tool.ariaLabel = target.getAttribute('aria-pressed') === 'true' ? 'Show panel' : 'Hide panel';
        });
    }
    // Panel buttons change state from many places (drawing, editing, testing, saving), so watch them instead.
    const stripWatch = new MutationObserver(syncStrip);
    [...stripTools.map((tool) => tool.dataset.mmFor && $(tool.dataset.mmFor)), $('cancel-mode'), ...document.querySelectorAll('.geo-tab-panel'), geoLayout].filter(Boolean)
        .forEach((node) => stripWatch.observe(node, { attributes: true, attributeFilter: ['disabled', 'aria-pressed', 'aria-expanded', 'hidden', 'class'], childList: true, characterData: true, subtree: node.tagName === 'BUTTON' }));
    syncStrip();

    // Keyboard shortcuts for strip tools (Compact layout only), like an image editor: one letter, no modifier keys.
    document.addEventListener('keydown', (event) => {
        if (!document.body.classList.contains('mm-pro') || event.ctrlKey || event.metaKey || event.altKey || event.repeat) return;
        if (event.target.closest('input, textarea, select, [contenteditable], dialog')) return;
        const tool = stripTools.find((item) => item.dataset.key && item.dataset.key.toLowerCase() === event.key.toLowerCase());
        if (tool && !tool.disabled) { event.preventDefault(); tool.click(); }
    });

    const panelTips = {
        'edit-user-area': ['Resize map area', 'Drag the corners to resize the area, or its middle to move it. Press again to finish.'],
        'edit-path': ['Edit path points', 'Drag points to reshape the path. Press again to finish.'],
        'delete-fence': ['Delete fence', 'Removes the campus fence (after you save).'],
        'delete-user-area': ['Delete map area', 'Removes the rectangle; the user map then fits the fence.'],
        'clear-path': ['Clear path', 'Removes the highlighted walking route.'],
        'save-map-data': ['Save buildings & roads', 'Stores the loaded outlines so the campus map loads instantly, even offline.'],
        'print-safety': ['Print / PDF', 'Prints the map on a landscape page, then every safety place and danger area. Choose Save as PDF in the print window for a file.'],
        'preset-new': ['Save current setup', 'Saves places and danger areas as they are now, for a one-click emergency start later.'],
        'emergency-start': ['Start emergency mode', 'Shows the emergency banner to everyone, with your message.'],
        'emergency-end': ['End emergency mode', 'Removes the banner; the campus map goes back to normal.'],
        'reset-view': ['Fit view', 'Zooms to show the whole campus and everything on it.'],
        'fullscreen-map': ['Full screen', 'Fills the screen with the map and its tools. Press again, or Esc, to leave.'],
        'layers-toggle': ['Layers', 'Map style (soft, standard, dark, satellite) and what to show on the map.'],
    };
    Object.entries(panelTips).forEach(([id, [name, desc]]) => { const el = $(id); if (el) { el.dataset.tip = name; el.dataset.tipDesc = desc; el.removeAttribute('title'); } });
    document.querySelectorAll('[data-place-type]').forEach((button) => { button.dataset.tipDesc = 'Drag it onto the map, or click it and then click the spot.'; });

    // Hover tips: a name and what it will do, shown quickly (the browser's own title tip is slow and plain).
    // Buttons with only a title get the same tip; the title is moved so the two don't both appear.
    const tip = document.createElement('div');
    tip.className = 'mm-tip'; tip.setAttribute('role', 'tooltip'); tip.hidden = true;
    document.body.append(tip);

    // Full screen: the whole editor (tools on the left, map, panel), so drawing works the same. The hover tip moves
    // into the full-screen part, or it would be hidden behind it.
    const fsButton = $('fullscreen-map');
    fsButton.hidden = !geoLayout.requestFullscreen;
    fsButton.addEventListener('click', () => {
        if (document.fullscreenElement) document.exitFullscreen(); else geoLayout.requestFullscreen().catch(() => say('Full screen is not available in this browser.'));
    });
    document.addEventListener('fullscreenchange', () => {
        const on = document.fullscreenElement === geoLayout;
        geoLayout.classList.toggle('is-fullscreen', on);
        fsButton.setAttribute('aria-pressed', String(on));
        fsButton.dataset.tip = on ? 'Exit full screen' : 'Full screen';
        fsButton.querySelector('[data-fs-icon]').setAttribute('d', on ? 'M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5' : 'M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5');
        (document.fullscreenElement || document.body).append(tip);
        setTimeout(() => { if (mapApi) mapApi.resize(); }, 50);
    });
    let tipFor = null, tipTimer = 0, tipWarm = 0;
    const tipScope = '.geo-layout, .geo-head';
    function showTip(el) {
        if (el.title) { el.dataset.tip = el.title; el.removeAttribute('title'); }
        if (!el.dataset.tip) return;
        tipFor = el;
        tip.innerHTML = '';
        const head = document.createElement('strong'); head.textContent = el.dataset.tip;
        if (el.dataset.key) { const key = document.createElement('kbd'); key.textContent = el.dataset.key; head.append(key); }
        tip.append(head);
        if (el.dataset.tipDesc) { const desc = document.createElement('span'); desc.textContent = el.dataset.tipDesc; tip.append(desc); }
        if (el.disabled) { const note = document.createElement('em'); note.textContent = 'Not available yet'; tip.append(note); }
        tip.hidden = false;
        const box = el.getBoundingClientRect(), size = tip.getBoundingClientRect(), gap = 8;
        let left, top;
        if (el.closest('.mm-strip')) { left = box.right + gap; top = box.top + box.height / 2 - size.height / 2; }
        else { left = box.left + box.width / 2 - size.width / 2; top = box.bottom + gap; if (top + size.height > window.innerHeight - 8) top = box.top - size.height - gap; }
        tip.style.left = `${Math.round(Math.max(8, Math.min(left, window.innerWidth - size.width - 8)))}px`;
        tip.style.top = `${Math.round(Math.max(8, top))}px`;
    }
    function hideTip() { clearTimeout(tipTimer); if (tipFor) tipWarm = Date.now(); tipFor = null; tip.hidden = true; }
    const tipTarget = (node) => {
        const el = node instanceof Element ? node.closest('[data-tip], [title]') : null;
        return el && el.closest(tipScope) && !el.closest('.leaflet-container') ? el : null;
    };
    document.addEventListener('pointerover', (event) => {
        const el = tipTarget(event.target);
        if (el === tipFor) return;
        hideTip();
        if (!el || event.pointerType === 'touch') return;
        // Right after another tip, show at once (moving along the tool strip); otherwise after a short pause.
        tipTimer = setTimeout(() => showTip(el), Date.now() - tipWarm < 600 ? 0 : 350);
    });
    document.addEventListener('focusin', (event) => { const el = tipTarget(event.target); if (el && event.target.matches(':focus-visible')) showTip(el); });
    document.addEventListener('focusout', hideTip);
    document.addEventListener('pointerdown', hideTip);
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape') hideTip(); });
    window.addEventListener('scroll', hideTip, true);

    // Layers menu and search results close when clicking elsewhere or pressing Esc.
    const layersMenu = $('layers-menu'), layersToggle = $('layers-toggle');
    const setLayersMenu = (open) => { layersMenu.hidden = !open; layersToggle.setAttribute('aria-expanded', String(open)); };
    // Compact: search is a flyout from the strip (in Classic it stays on the map, and this class does nothing).
    const searchTool = document.querySelector('[data-mm-search]');
    function setSearchOpen(open) {
        geoLayout.classList.toggle('is-search-open', open);
        searchTool.setAttribute('aria-expanded', String(open));
        searchTool.classList.toggle('is-active', open);
        if (open) { setLayersMenu(false); $('place-query').focus(); } else $('place-results').hidden = true;
    }
    searchTool.addEventListener('click', () => setSearchOpen(!geoLayout.classList.contains('is-search-open')));
    layersToggle.addEventListener('click', () => { if (layersMenu.hidden) setSearchOpen(false); setLayersMenu(layersMenu.hidden); });
    document.addEventListener('click', (event) => {
        // The strip's Layers and Search buttons open these, so a click on them isn't "elsewhere".
        if (!event.target.closest('.geo-layers, [data-mm-for="layers-toggle"]')) setLayersMenu(false);
        if (!event.target.closest('.geo-overlay-search, [data-mm-search]')) {
            $('place-results').hidden = true;
            if (!$('place-query').value.trim()) setSearchOpen(false);
        }
    });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape') { setLayersMenu(false); setSearchOpen(false); } });

    // ---------- shared state (the emergency controls below work even if the map library fails to load) ----------
    const safetyConfig = <?php echo json_encode(safety_client_config(), $jsonFlags); ?>;
    let markers = <?php echo json_encode($safetyMarkers, $jsonFlags); ?>;
    let hazards = <?php echo json_encode($safetyHazards, $jsonFlags); ?>;
    let emergency = <?php echo json_encode($emergency, $jsonFlags); ?>;
    let presets = <?php echo json_encode($presets, $jsonFlags); ?>;
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const esc = window.SafetyMap ? SafetyMap.esc : (value) => String(value ?? '').replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
    const safety = window.SafetyMap ? SafetyMap.create(safetyConfig) : null;
    function takeSafetyData(result) {
        if (result.markers) markers = result.markers;
        if (result.hazards) hazards = result.hazards;
        if (mapApi) mapApi.refresh();
        renderPrintSheet();
    }

    // ---------- talking to the server ----------
    async function send(action, fields) {
        const body = new FormData();
        body.set('_csrf', csrfToken);
        body.set('action', action);
        Object.entries(fields).forEach(([key, value]) => body.set(key, value ?? ''));
        // Starting an emergency: who gets the alert (the picker beside the Emergency button; everyone if not set).
        if ((action === 'set_emergency' || action === 'start_preset') && window.mmEmergencyAudience) body.set('audience', window.mmEmergencyAudience());
        let response;
        try {
            response = await fetch('map_manager.php', { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } });
        } catch (_) { throw new Error('Could not reach the server. Check your connection and try again.'); }
        let result = null;
        try { result = await response.json(); } catch (_) { /* handled below */ }
        if (!result) {
            if (response.redirected && /\/admin\/login\.php/.test(response.url)) throw new Error('Your session expired. Sign in again, then retry.');
            throw new Error(response.status === 419 ? 'The page expired. Reload it and try again.' : 'The server could not save this. Try again.');
        }
        if (!response.ok || !result.ok) throw new Error(result.message || 'Could not save this.');
        return result;
    }

    // ---------- small UI helpers ----------
    function showError(id, message) { const box = $(id); box.textContent = message; box.hidden = false; }
    const confirmTimers = new WeakMap();
    function armConfirm(button, prompt) {
        if (button.dataset.armed === '1') { resetConfirm(button); return true; }
        button.dataset.armed = '1';
        button.dataset.label = button.dataset.label || button.textContent;
        button.textContent = prompt;
        clearTimeout(confirmTimers.get(button));
        confirmTimers.set(button, setTimeout(() => resetConfirm(button), 4000));
        return false;
    }
    function resetConfirm(button, label) {
        clearTimeout(confirmTimers.get(button));
        if (label) button.dataset.label = label;
        if (button.dataset.label) button.textContent = button.dataset.label;
        delete button.dataset.armed;
    }
    document.querySelectorAll('[data-close-dialog]').forEach((button) => button.addEventListener('click', () => button.closest('dialog').close()));
    const plural = (count, word) => `${count} ${word}${count === 1 ? '' : 's'}`;

    // ---------- emergency mode ----------
    function renderEmergency() {
        $('emergency-card').classList.toggle('is-active', emergency.active);
        $('emergency-off').hidden = emergency.active;
        $('emergency-on').hidden = !emergency.active;
        $('geo-tab-alert').hidden = !emergency.active;
        $('emergency-chip').classList.toggle('is-active', emergency.active);
        $('emergency-chip-label').textContent = emergency.active ? 'Emergency active' : 'No emergency';
        $('emergency-status').textContent = emergency.active ? 'On · users see the emergency banner' : 'Off · the campus map looks normal';
        $('emergency-current').textContent = emergency.message;
        $('emergency-setup').hidden = !emergency.presetName;
        $('emergency-setup').querySelector('strong').textContent = emergency.presetName || '';
        $('emergency-restore-row').hidden = !emergency.canRestore;
        $('emergency-restore').checked = true;
        resetConfirm($('emergency-start'), 'Start emergency mode');
        disarmQuickStart();
        resetPanic();
        const view = document.querySelector('[data-layer="emergency"]');
        if (mapApi && (view.getAttribute('aria-pressed') === 'true') !== emergency.active) view.click();
    }
    function emergencyStarted(result, label) {
        emergency = result.emergency;
        takeSafetyData(result);
        renderEmergency();
        say(`${label}${result.notified ? ` Alert sent to ${result.notified.toLocaleString()} people.` : ''}`);
    }
    $('emergency-start').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        if (!armConfirm(button, 'Click again to start now')) return;
        button.disabled = true;
        try {
            emergencyStarted(await send('set_emergency', { active: '1', message: $('emergency-message').value, notify: $('emergency-notify').checked ? '1' : '' }), 'Emergency mode is on.');
        } catch (error) { say(error.message); } finally { button.disabled = false; }
    });
    // One start button per saved setup: the first click arms that button, a second click on it within 5 seconds starts it.
    let quickTimer = null;
    function renderQuickStarts() {
        clearTimeout(quickTimer);
        $('emergency-quick-list').innerHTML = presets.map((preset) => `<button type="button" class="safety-quick-start" data-quick-preset="${preset.id}">
            <span class="safety-quick-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/></svg></span>
            <span><strong>Start emergency: ${esc(preset.name)}</strong><small>${preset.isDefault ? 'Default (red button) · ' : ''}${preset.notify ? 'Shows the banner · sends the alert' : 'Shows the banner · no alert'}</small></span>
        </button>`).join('');
        $('emergency-no-default').hidden = presets.length > 0;
    }
    function disarmQuickStart() {
        clearTimeout(quickTimer);
        document.querySelectorAll('#emergency-quick-list .safety-quick-start.is-armed').forEach((button) => {
            const preset = presets.find((item) => item.id === Number(button.dataset.quickPreset));
            button.classList.remove('is-armed');
            button.querySelector('strong').textContent = preset ? `Start emergency: ${preset.name}` : '';
        });
    }
    $('emergency-quick-list').addEventListener('click', async (event) => {
        const button = event.target.closest('[data-quick-preset]');
        if (!button || button.disabled) return;
        const preset = presets.find((item) => item.id === Number(button.dataset.quickPreset));
        if (!preset) return;
        if (!button.classList.contains('is-armed')) {
            disarmQuickStart();
            button.classList.add('is-armed');
            button.querySelector('strong').textContent = `Click again to start: ${preset.name}`;
            quickTimer = setTimeout(disarmQuickStart, 5000);
            return;
        }
        clearTimeout(quickTimer);
        button.disabled = true;
        button.querySelector('strong').textContent = 'Starting…';
        try {
            emergencyStarted(await send('start_preset', { id: preset.id }), `Emergency mode is on with the "${preset.name}" setup.`);
        } catch (error) { say(error.message); disarmQuickStart(); } finally { button.disabled = false; }
    });
    async function endEmergency(restore) {
        const result = await send('set_emergency', { active: '0', restore: emergency.canRestore && restore ? '1' : '' });
        emergency = result.emergency;
        takeSafetyData(result);
        renderEmergency();
        say(result.restored ? 'Emergency mode ended. Places and danger areas are back to how they were before.'
            : hazards.length ? 'Emergency mode ended. Remember to clear danger areas that are safe again.' : 'Emergency mode ended. The campus map is back to normal.');
    }
    $('emergency-end').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        button.disabled = true;
        try { await endEmergency($('emergency-restore').checked); } catch (error) { say(error.message); } finally { button.disabled = false; }
    });

    // ---------- the red quick button in the page header ----------
    // First click arms it, a second click within 5 seconds acts: start with the default setup (or
    // the standard message and an alert to everyone when there is none), or end the emergency.
    let panicTimer = null;
    function resetPanic() {
        const button = $('panic-button'), preset = presets.find((item) => item.isDefault);
        clearTimeout(panicTimer);
        button.classList.remove('is-armed');
        button.classList.toggle('is-active', emergency.active);
        $('panic-label').textContent = emergency.active ? 'End emergency' : 'Emergency';
        button.title = emergency.active ? 'End emergency mode'
            : preset ? `Start emergency mode with the "${preset.name}" setup` : 'Start emergency mode and alert everyone';
    }
    $('panic-button').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        if (!button.classList.contains('is-armed')) {
            button.classList.add('is-armed');
            $('panic-label').textContent = emergency.active ? 'Click again to end' : 'Click again to start';
            panicTimer = setTimeout(resetPanic, 5000);
            return;
        }
        clearTimeout(panicTimer);
        button.disabled = true;
        $('panic-label').textContent = emergency.active ? 'Ending…' : 'Starting…';
        try {
            if (emergency.active) {
                await endEmergency(true);
            } else {
                const preset = presets.find((item) => item.isDefault);
                const result = preset ? await send('start_preset', { use_default: '1' }) : await send('set_emergency', { active: '1', message: '', notify: '1' });
                emergencyStarted(result, preset ? `Emergency mode is on with the "${preset.name}" setup.` : 'Emergency mode is on with the standard message.');
                setPanelHidden(false);
                openTab('safety');
            }
        } catch (error) { say(error.message); } finally { button.disabled = false; resetPanic(); }
    });

    // ---------- saved setups ----------
    const presetIconSvg = (isDefault) => `<svg viewBox="0 0 24 24"><path d="${isDefault ? 'M12 3.5l2.6 5.3 5.9.9-4.3 4.1 1 5.8-5.2-2.7-5.2 2.7 1-5.8-4.3-4.1 5.9-.9L12 3.5Z' : 'M6 3h12v18l-6-4-6 4V3Z'}"/></svg>`;
    const currentSnapshot = () => ({ statuses: markers.map((marker) => ({ id: marker.id, status: marker.status })), hazards });
    function setupSummary(snapshot) {
        const known = new Set(markers.map((marker) => marker.id));
        const statuses = (snapshot.statuses || []).filter((entry) => known.has(entry.id));
        const closed = statuses.filter((entry) => entry.status === 'closed').length;
        const full = statuses.filter((entry) => entry.status === 'full').length;
        const areas = (snapshot.hazards || []).length;
        return [closed ? `${closed} closed` : '', full ? `${full} full` : '', areas ? plural(areas, 'danger area') : ''].filter(Boolean).join(' · ') || 'Every place available, no danger areas';
    }
    function renderPresets() {
        $('preset-count').textContent = presets.length ? `${presets.length} saved` : 'None yet';
        $('preset-list').innerHTML = presets.length ? presets.map((preset) => `<li><button type="button" class="safety-row" data-preset-id="${preset.id}">
            <span class="safety-icon safety-icon-preset${preset.isDefault ? ' is-default' : ''}" aria-hidden="true">${presetIconSvg(preset.isDefault)}</span>
            <span class="safety-row-copy"><strong>${esc(preset.name)}</strong><small>${preset.isDefault ? 'Default · ' : ''}${esc(setupSummary(preset.snapshot))}</small></span>
        </button></li>`).join('')
            : '<li class="safety-empty">Set the map up for each kind of emergency (earthquake, fire, typhoon), then save it here. Make one the default so a real emergency can be started in one click.</li>';
        renderQuickStarts();
        resetPanic();
    }
    $('preset-list').addEventListener('click', (event) => {
        const row = event.target.closest('[data-preset-id]');
        if (row) openPreset(Number(row.dataset.presetId));
    });

    const presetDialog = $('preset-dialog');
    let currentPreset = null;
    function openPreset(id) {
        currentPreset = presets.find((item) => item.id === id);
        if (!currentPreset) return;
        const snapshot = currentPreset.snapshot;
        $('preset-error').hidden = true;
        $('preset-title').textContent = currentPreset.name;
        $('preset-icon').classList.toggle('is-default', currentPreset.isDefault);
        $('preset-icon').innerHTML = presetIconSvg(currentPreset.isDefault);
        $('preset-sub').textContent = `${currentPreset.isDefault ? 'Default setup · ' : ''}${currentPreset.notify ? 'Alerts everyone when started' : 'No alert when started'}`;
        $('preset-message-view').textContent = currentPreset.message || 'No message saved. The standard emergency message will be used.';
        const byId = new Map(markers.map((marker) => [marker.id, marker]));
        const unavailable = (snapshot.statuses || []).filter((entry) => entry.status !== 'open' && byId.has(entry.id));
        $('preset-places').innerHTML = unavailable.length ? unavailable.map((entry) => `<li><span>${esc(byId.get(entry.id).name)}</span>${safety ? safety.statusPill(entry.status) : esc(entry.status)}</li>`).join('') : '<li class="safety-empty">Every place is available.</li>';
        $('preset-hazards').innerHTML = (snapshot.hazards || []).length ? snapshot.hazards.map((hazard) => `<li><span>${esc(hazard.name)}</span><small>${esc(safetyConfig.hazardTypes[hazard.type] || 'Danger')}</small></li>`).join('') : '<li class="safety-empty">None.</li>';
        $('preset-default').textContent = currentPreset.isDefault ? 'Remove as default' : 'Make default';
        $('preset-start').textContent = emergency.active ? 'Switch to this setup' : 'Start emergency';
        ['preset-delete', 'preset-apply', 'preset-start'].forEach((buttonId) => resetConfirm($(buttonId), $(buttonId).textContent));
        if (!presetDialog.open) presetDialog.showModal();
    }
    $('preset-apply').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        if (!armConfirm(button, 'Click again to apply')) return;
        try {
            takeSafetyData(await send('apply_preset', { id: currentPreset.id }));
            presetDialog.close();
            say(`"${currentPreset.name}" is on the map.${emergency.active ? '' : ' Emergency mode is still off.'}`);
        } catch (error) { showError('preset-error', error.message); }
    });
    $('preset-start').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        if (!armConfirm(button, 'Click again to confirm')) return;
        button.disabled = true;
        try {
            const wasActive = emergency.active;
            emergencyStarted(await send('start_preset', { id: currentPreset.id }), wasActive ? `Switched to the "${currentPreset.name}" setup.` : `Emergency mode is on with the "${currentPreset.name}" setup.`);
            presetDialog.close();
        } catch (error) { showError('preset-error', error.message); } finally { button.disabled = false; }
    });
    $('preset-default').addEventListener('click', async () => {
        try {
            presets = (await send('default_preset', { id: currentPreset.id, make_default: currentPreset.isDefault ? '' : '1' })).presets;
            renderPresets();
            openPreset(currentPreset.id);
        } catch (error) { showError('preset-error', error.message); }
    });
    $('preset-delete').addEventListener('click', async (event) => {
        if (!armConfirm(event.currentTarget, 'Click again to delete')) return;
        try {
            presets = (await send('delete_preset', { id: currentPreset.id })).presets;
            renderPresets();
            presetDialog.close();
            say(`Deleted the "${currentPreset.name}" setup.`);
        } catch (error) { showError('preset-error', error.message); }
    });
    $('preset-edit').addEventListener('click', () => { presetDialog.close(); openPresetSave(currentPreset); });
    $('preset-new').addEventListener('click', () => openPresetSave(null));

    const presetSaveDialog = $('preset-save-dialog'), presetSaveForm = $('preset-save-form');
    function openPresetSave(preset) {
        presetSaveForm.reset();
        $('preset-save-error').hidden = true;
        const fields = presetSaveForm.elements;
        fields.id.value = preset ? preset.id : '';
        fields.name.value = preset ? preset.name : '';
        fields.message.value = preset ? preset.message : '';
        fields.notify.checked = preset ? preset.notify : true;
        fields.make_default.checked = preset ? preset.isDefault : !presets.some((item) => item.isDefault);
        $('preset-save-title').textContent = preset ? `Edit "${preset.name}"` : 'Save current setup';
        $('preset-save-sub').textContent = preset ? 'Change the name, message or alert. The saved map stays the same unless you replace it.' : "Saves each place's status and the danger areas as they are on the map now.";
        $('preset-save-summary').textContent = preset ? `Saved map: ${setupSummary(preset.snapshot)}` : `Will save: ${setupSummary(currentSnapshot())}`;
        $('preset-replace-row').hidden = !preset;
        $('preset-replace-hint').textContent = `(now: ${setupSummary(currentSnapshot())})`;
        $('preset-templates').hidden = Boolean(preset);
        presetSaveDialog.showModal();
        fields.name.focus();
    }
    $('preset-templates').addEventListener('click', (event) => {
        const chip = event.target.closest('[data-template]');
        if (!chip) return;
        const fields = presetSaveForm.elements, templates = safetyConfig.templates;
        fields.name.value = chip.dataset.template;
        if (!fields.message.value.trim() || Object.values(templates).includes(fields.message.value)) fields.message.value = templates[chip.dataset.template];
    });
    presetSaveForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const fields = Object.fromEntries(new FormData(presetSaveForm));
        if (!fields.name.trim()) { showError('preset-save-error', 'Name the setup, for example "Earthquake".'); presetSaveForm.elements.name.focus(); return; }
        const button = $('preset-save-button');
        button.disabled = true; button.textContent = 'Saving…';
        try {
            const result = await send('save_preset', fields);
            presets = result.presets;
            renderPresets();
            presetSaveDialog.close();
            const saved = presets.find((item) => item.id === result.id);
            say(`Saved the "${saved ? saved.name : fields.name}" setup.${saved && saved.isDefault ? ' It is the default for the one-click start.' : ''}`);
        } catch (error) {
            showError('preset-save-error', error.message);
        } finally {
            button.disabled = false; button.textContent = 'Save setup';
        }
    });

    // ---------- printable list (works without map tiles) ----------
    function renderPrintSheet() {
        const typeLabel = (type) => (safetyConfig.types[type] || safetyConfig.types.hazard).label;
        const rows = markers.map((marker) => `<tr><td>${esc(typeLabel(marker.type))}</td><td>${esc(marker.name)}${marker.isPublic ? '' : ' (staff only)'}</td><td>${esc(safetyConfig.statuses[marker.status].label)}</td><td>${marker.capacity ?? ''}</td><td>${esc(marker.contact)}</td><td>${Number(marker.lat).toFixed(5)}, ${Number(marker.lng).toFixed(5)}</td><td>${esc(marker.description)}</td></tr>`).join('');
        const hazardRows = hazards.map((hazard) => `<li><strong>${esc(hazard.name)}</strong> (${esc(safetyConfig.hazardTypes[hazard.type] || 'Danger')})${hazard.note ? `: ${esc(hazard.note)}` : ''}</li>`).join('');
        $('safety-print').innerHTML = `<h2>Campus safety places</h2><p>Printed ${esc(new Date().toLocaleString())}${emergency.active ? ` · Emergency in effect: ${esc(emergency.message)}` : ''}</p>
            ${hazardRows ? `<h3>Areas to avoid</h3><ul>${hazardRows}</ul>` : ''}
            <table><thead><tr><th>Type</th><th>Name</th><th>Status</th><th>Capacity</th><th>Contact</th><th>Location</th><th>Notes</th></tr></thead><tbody>${rows || '<tr><td colspan="7">No safety places yet.</td></tr>'}</tbody></table>`;
    }
    $('print-safety').addEventListener('click', () => window.campusPrint());
    // Printing (assets/js/print.js): the map fills a landscape page with everything in view, then the list.
    document.addEventListener('campus:print', () => { renderPrintSheet(); map.invalidateSize({ pan: false }); fitAll(); });
    document.addEventListener('campus:print-done', () => map.invalidateSize({ pan: false }));
    renderPresets();
    renderPrintSheet();

    // ---------- Map lock (the Lock button at the top; includes/map_lock.php) ----------
    // While locked, every control that changes the map is turned off here and refused by the server too.
    // Emergency mode, applying a saved setup and danger areas stay usable.
    let mapLock = <?php echo json_encode($mapLock, $jsonFlags); ?>;
    let mapLockHook = null; // set once the map is ready: stops dragging places
    const LOCKED_CONTROLS = ['#draw-fence', '#edit-fence', '#delete-fence', '#draw-user-area', '#edit-user-area', '#delete-user-area', '#draw-path', '#edit-path', '#clear-path',
        '#load-osm', '#save-map-data', '#save-fence', '#undo-map-change', '#undo-move', '#marker-save', '#marker-delete', '[data-place-type]',
        '#preset-save-button', '#preset-delete', '#preset-default', '.geo-remove button',
        '[data-mm-for="draw-fence"]', '[data-mm-for="edit-fence"]', '[data-mm-for="draw-user-area"]', '[data-mm-for="draw-path"]', '[data-mm-for="load-osm"]'].join(', ');
    const lockedSay = () => say('The map is locked. Unlock it at the top to make changes.');
    function applyMapLock() {
        const on = Boolean(mapLock);
        document.body.classList.toggle('mm-locked', on);
        const button = $('map-lock');
        if (button) {
            button.classList.toggle('is-locked', on);
            button.setAttribute('aria-pressed', on ? 'true' : 'false');
            $('map-lock-label').textContent = on ? 'Locked' : 'Unlocked';
            button.dataset.tip = on ? 'Map locked' : 'Lock the map';
            button.dataset.tipDesc = on
                ? `Nothing on the map can be dragged or edited${mapLock.by ? ` (locked by ${mapLock.by})` : ''}. Emergency mode and danger areas still work. Click to unlock.`
                : 'Stops anything on the map (fence, places, paths, building areas) from being dragged or edited by accident. Emergency mode and danger areas still work.';
        }
        if (mapLockHook) mapLockHook(on);
    }
    // Caught before the controls' own handlers (and the tool strip and keyboard shortcuts, which press them).
    ['click', 'pointerdown'].forEach((type) => document.addEventListener(type, (event) => {
        if (!mapLock || !event.target.closest || !event.target.closest(LOCKED_CONTROLS)) return;
        event.preventDefault(); event.stopImmediatePropagation();
        if (type === 'click') lockedSay();
    }, true));
    document.addEventListener('submit', (event) => {
        if (!mapLock || !event.target.matches('#fence-form, .geo-remove, #marker-form, #preset-save-form')) return;
        event.preventDefault(); event.stopImmediatePropagation(); lockedSay();
    }, true);
    $('map-lock')?.addEventListener('click', async () => {
        const button = $('map-lock');
        button.disabled = true;
        try {
            const result = await send('set_map_lock', { locked: mapLock ? '0' : '1' });
            mapLock = result.lock || null;
            applyMapLock();
            say(mapLock ? 'Map locked: nothing can be dragged or edited. Emergency mode and danger areas still work.' : 'Map unlocked: you can edit it again.');
        } catch (error) { say(error.message); }
        finally { button.disabled = !<?php echo $canLockMap ? 'true' : 'false'; ?>; }
    });
    applyMapLock();

    if (!window.L || !L.Draw || !window.SafetyMap) {
        say('The map could not load (no internet?). Emergency mode and saved setups still work.');
        return;
    }
    const initialFence = <?php echo $savedFence ? json_encode($savedFence, $jsonFlags) : 'null'; ?>;
    const initialPathway = <?php echo $savedPathway ? json_encode($savedPathway, $jsonFlags) : 'null'; ?>;
    let cachedOsmFeatures = <?php echo $savedOsmFeatures ? json_encode($savedOsmFeatures, $jsonFlags) : 'null'; ?>;
    const initialArea = <?php echo $legacyBounds ? json_encode($legacyBounds, JSON_UNESCAPED_SLASHES) : 'null'; ?>;

    const STYLE = {
        fence: { color: '#b85f66', weight: 3, fillOpacity: 0.18 },
        buffer: { pane: 'bufferPane', color: '#d08a1e', weight: 1.5, opacity: 0.8, dashArray: '6 5', fillColor: '#e0a43a', fillOpacity: 0.24, interactive: false },
        area: { color: '#3b82a0', weight: 2, dashArray: '7 6', fillOpacity: 0.04 },
        path: { pane: 'osmRoutesPane', color: '#1677ff', weight: 5, opacity: 1 },
    };
    const map = L.map('campus-map', { zoomControl: false, maxZoom: 22 }).setView([12.8797, 121.7740], 5);
    L.control.zoom({ position: 'bottomright' }).addTo(map);
    // Map style (Layers menu): OpenStreetMap shown soft, standard or dark (CSS filters, see .mm-map.base-*), or Esri
    // satellite imagery. Remembered in this browser.
    const osmTiles = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 22, maxNativeZoom: 19, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors' });
    const satelliteTiles = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: 22, maxNativeZoom: 18, attribution: 'Imagery &copy; Esri, Maxar, Earthstar Geographics' });
    const setBase = (name) => {
        const base = ['soft', 'standard', 'dark', 'satellite'].includes(name) ? name : 'standard';
        ['soft', 'standard', 'dark', 'satellite'].forEach((key) => map.getContainer().classList.toggle(`base-${key}`, key === base));
        if (base === 'satellite') { map.removeLayer(osmTiles); satelliteTiles.addTo(map); } else { map.removeLayer(satelliteTiles); osmTiles.addTo(map); }
        try { localStorage.setItem('mm-basemap', base); } catch (_) { /* storage blocked */ }
        document.querySelectorAll('input[name="mm_base"]').forEach((radio) => { radio.checked = radio.value === base; });
    };
    let savedBase = 'standard';
    try { savedBase = localStorage.getItem('mm-basemap') || 'standard'; } catch (_) { /* storage blocked */ }
    setBase(savedBase);
    document.querySelectorAll('input[name="mm_base"]').forEach((radio) => radio.addEventListener('change', () => setBase(radio.value)));
    map.createPane('osmRoutesPane'); map.getPane('osmRoutesPane').style.zIndex = 450;
    map.createPane('bufferPane'); map.getPane('bufferPane').style.zIndex = 390; map.getPane('bufferPane').style.pointerEvents = 'none';
    map.createPane('hazardPane'); map.getPane('hazardPane').style.zIndex = 460;
    const FENCE_BUFFER = <?php echo PRESENCE_FENCE_BUFFER_METRES; ?>; // metres outside the fence (includes/presence.php)
    const bufferLayer = new L.FeatureGroup().addTo(map);
    const fenceLayer = new L.FeatureGroup().addTo(map), areaLayer = new L.FeatureGroup().addTo(map), buildingLayer = new L.FeatureGroup().addTo(map), osmPathLayer = new L.FeatureGroup().addTo(map), pathLayer = new L.FeatureGroup().addTo(map), testLayer = new L.FeatureGroup().addTo(map);
    const hazardGroup = new L.FeatureGroup().addTo(map), markerGroup = new L.FeatureGroup().addTo(map);
    let fenceShape = null, userArea = null, pathShape = null, pathHalo = null;
    let dirty = false, osmNeedsSaving = false, osmOutdated = <?php echo $savedOsmOutdated ? 'true' : 'false'; ?>, editing = null, testing = false;
    let placingType = null, drawingHazard = false, pendingHazardLayer = null, lastMove = null, routeTesting = false;
    map.createPane('routePane'); map.getPane('routePane').style.zIndex = 470;

    // ---------- shape helpers ----------
    /** The buffer zone: a band outside the fence, the fence pushed out FENCE_BUFFER metres with the same corners
     * (assets/js/fence-buffer.js, shared with the phone's check). Staff only; users never see it. */
    let bufferRing = null;
    function drawBuffer() {
        bufferLayer.clearLayers(); bufferRing = null;
        if (!fenceShape) return;
        const ring = fenceShape.getLatLngs()[0].map((point) => [point.lat, point.lng]);
        if (ring.length < 3) return;
        bufferRing = fenceBufferRing(ring, FENCE_BUFFER);
        L.polygon([bufferRing, ring], STYLE.buffer).addTo(bufferLayer);
    }
    function setFence(geometryOrLayer) {
        fenceLayer.clearLayers(); fenceShape = null;
        if (!geometryOrLayer) { drawBuffer(); return; }
        fenceShape = geometryOrLayer instanceof L.Layer ? geometryOrLayer : L.geoJSON(geometryOrLayer).getLayers()[0];
        fenceShape.setStyle(STYLE.fence);
        fenceShape.on('edit', () => { markDirty(); osmOutdated = Boolean(cachedOsmFeatures); drawBuffer(); });
        fenceLayer.addLayer(fenceShape);
        drawBuffer();
    }
    function setArea(bounds) {
        areaLayer.clearLayers(); userArea = null;
        if (!bounds) return;
        userArea = L.rectangle(bounds, STYLE.area);
        userArea.on('edit', markDirty);
        areaLayer.addLayer(userArea);
    }
    function setPath(latlngs) {
        pathLayer.clearLayers(); pathShape = null; pathHalo = null;
        if (!latlngs || latlngs.length < 2) return;
        pathHalo = L.polyline(latlngs, { pane: 'osmRoutesPane', color: '#ffffff', weight: 9, opacity: 1, interactive: false });
        pathShape = L.polyline(latlngs, STYLE.path);
        pathShape.on('edit editdrag', () => { pathHalo.setLatLngs(pathShape.getLatLngs()); markDirty(); });
        pathLayer.addLayer(pathHalo); pathLayer.addLayer(pathShape);
    }
    const geometryToLatLngs = (geometry) => geometry.coordinates.map(([lng, lat]) => [lat, lng]);

    if (initialFence) setFence(initialFence);
    if (initialArea) setArea(initialArea);
    if (initialPathway) setPath(geometryToLatLngs(initialPathway));
    function fitAll() {
        if (userArea) return map.fitBounds(userArea.getBounds(), { padding: [24, 24] });
        if (fenceShape) return map.fitBounds(fenceShape.getBounds(), { padding: [36, 36] });
        const safetyBounds = L.featureGroup([...markerGroup.getLayers(), ...hazardGroup.getLayers()]).getBounds();
        if (safetyBounds.isValid()) return map.fitBounds(safetyBounds, { padding: [48, 48], maxZoom: 18 });
        map.setView([12.8797, 121.7740], 5);
    }

    // ---------- status, saving and unsaved-change guard ----------
    function formatArea(squareMeters) {
        if (squareMeters >= 10000) return `${(squareMeters / 10000).toFixed(squareMeters >= 1000000 ? 0 : 1)} ha`;
        return `${Math.round(squareMeters).toLocaleString()} m²`;
    }
    function pathLength(latlngs) {
        let meters = 0;
        for (let i = 1; i < latlngs.length; i++) meters += latlngs[i - 1].distanceTo(latlngs[i]);
        return meters >= 1000 ? `${(meters / 1000).toFixed(2)} km` : `${Math.round(meters)} m`;
    }
    function refresh() {
        const fencePoints = fenceShape ? fenceShape.getLatLngs()[0] : [];
        $('fence-status').textContent = fenceShape ? `${fencePoints.length} points · ${formatArea(L.GeometryUtil.geodesicArea(fencePoints))}` : 'Not drawn';
        $('area-status').textContent = userArea ? 'Custom rectangle set' : (fenceShape ? 'Fits the fence' : 'Not set');
        $('path-status').textContent = pathShape ? `${pathShape.getLatLngs().length} points · ${pathLength(pathShape.getLatLngs())}` : 'None';
        const buildings = buildingLayer.getLayers().length;
        const roads = osmPathLayer.getLayers().filter((layer) => layer.options.interactive !== false && layer.getPopup()).length;
        $('details-status').textContent = !cachedOsmFeatures ? 'Not loaded'
            : `${buildings} buildings · ${roads} road segments${osmOutdated ? ' · fence changed, reload' : osmNeedsSaving ? ' · not saved yet' : ' · saved'}`;
        $('details-status').classList.toggle('is-warning', osmOutdated || osmNeedsSaving);
        ['edit-fence', 'delete-fence'].forEach((id) => { $(id).disabled = !fenceShape; });
        ['edit-user-area', 'delete-user-area'].forEach((id) => { $(id).disabled = !userArea; });
        ['edit-path', 'clear-path'].forEach((id) => { $(id).disabled = !pathShape; });
        $('save-map-data').disabled = !osmNeedsSaving || osmOutdated;
        $('test-point').disabled = !fenceShape;
        const canSave = Boolean(fenceShape || userArea);
        $('save-fence').disabled = !dirty || !canSave;
        const state = document.querySelector('[data-save-state]');
        state.textContent = !dirty ? 'All changes saved' : canSave ? 'Unsaved changes' : 'Draw a fence or map area to save';
        state.classList.toggle('is-dirty', dirty);
        $('geo-tab-dirty').hidden = !dirty;
        const done = { fence: Boolean(fenceShape), area: Boolean(userArea), path: Boolean(pathShape), details: Boolean(cachedOsmFeatures) && !osmNeedsSaving && !osmOutdated };
        Object.entries(done).forEach(([step, isDone]) => document.querySelector(`[data-step="${step}"]`).classList.toggle('is-done', isDone));

        if (userArea) {
            const bounds = userArea.getBounds(), sw = bounds.getSouthWest(), ne = bounds.getNorthEast();
            $('south-lat').value = sw.lat; $('west-lng').value = sw.lng; $('north-lat').value = ne.lat; $('east-lng').value = ne.lng;
        } else { ['south-lat', 'west-lng', 'north-lat', 'east-lng'].forEach((id) => { $(id).value = ''; }); }
        $('boundary-geojson').value = fenceShape ? JSON.stringify(fenceShape.toGeoJSON().geometry) : '';
        $('pathway-geojson').value = pathShape ? JSON.stringify(pathShape.toGeoJSON().geometry) : '';
    }
    function markDirty() { dirty = true; refresh(); }
    let submitting = false;
    $('fence-form').addEventListener('submit', () => { stopEditing(); refresh(); submitting = true; });
    window.addEventListener('beforeunload', (event) => { if (dirty && !submitting) { event.preventDefault(); event.returnValue = ''; } });

    // ---------- undo ----------
    const undoStack = [];
    function snapshot() {
        undoStack.push({
            fence: fenceShape ? fenceShape.toGeoJSON().geometry : null,
            area: userArea ? userArea.getBounds() : null,
            path: pathShape ? pathShape.getLatLngs().map((point) => [point.lat, point.lng]) : null,
        });
        if (undoStack.length > 30) undoStack.shift();
        $('undo-map-change').disabled = false;
    }
    $('undo-map-change').addEventListener('click', () => {
        const previous = undoStack.pop();
        if (!previous) return;
        stopEditing();
        setFence(previous.fence); setArea(previous.area); setPath(previous.path);
        $('undo-map-change').disabled = undoStack.length === 0;
        markDirty();
        say('Last change undone.');
    });

    // ---------- drawing and editing ----------
    function stopEditing() {
        if (!editing) return;
        editing.layer.editing.disable();
        $(editing.button).textContent = editing.label;
        editing = null;
        refresh();
    }
    function toggleEditing(layer, buttonId, label, hint) {
        if (editing && editing.layer === layer) { stopEditing(); say('Editing finished.'); return; }
        stopEditing();
        if (!layer) return;
        snapshot();
        layer.editing.enable();
        editing = { layer, button: buttonId, label };
        $(buttonId).textContent = 'Done';
        say(hint);
    }
    $('edit-fence').addEventListener('click', () => toggleEditing(fenceShape, 'edit-fence', 'Edit points', 'Drag the white squares to move points. Drag a faded middle square to add a point; right-click a point to delete it.'));
    $('edit-user-area').addEventListener('click', () => toggleEditing(userArea, 'edit-user-area', 'Resize', 'Drag the corners to resize the map area, or the center to move it.'));
    $('edit-path').addEventListener('click', () => toggleEditing(pathShape, 'edit-path', 'Edit points', 'Drag points to reshape the path; right-click a point to delete it.'));

    // Right-click a point while editing the fence or path: a small menu to delete just that point.
    const pointMenu = document.createElement('div');
    pointMenu.className = 'mm-point-menu';
    pointMenu.hidden = true;
    pointMenu.innerHTML = '<button type="button" data-delete-point><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M10 11v6M14 11v6M6 7l1 12h10l1-12M9 7V4h6v3"/></svg>Delete point</button><small></small>';
    map.getContainer().append(pointMenu);
    let menuMarker = null;
    const closePointMenu = () => { pointMenu.hidden = true; menuMarker = null; };
    map.getContainer().addEventListener('contextmenu', (event) => {
        const icon = event.target.closest('.leaflet-editing-icon');
        const handlers = editing && editing.layer.editing && editing.layer.editing._verticesHandlers;
        if (!icon || !handlers) return;
        let found = null;
        handlers.forEach((handler) => (handler._markers || []).forEach((marker) => { if (marker._icon === icon) found = { marker, handler }; }));
        event.preventDefault();
        if (!found) { closePointMenu(); return; } // a faded middle square: nothing to delete yet
        const minPoints = found.handler._poly instanceof L.Polygon ? 4 : 3;
        const canDelete = found.handler._defaultShape().length >= minPoints;
        menuMarker = canDelete ? found.marker : null;
        pointMenu.querySelector('button').disabled = !canDelete;
        pointMenu.querySelector('small').textContent = canDelete ? '' : `Keep at least ${minPoints - 1} points`;
        const box = map.getContainer().getBoundingClientRect();
        pointMenu.style.left = `${Math.min(event.clientX - box.left, box.width - 170)}px`;
        pointMenu.style.top = `${Math.min(event.clientY - box.top, box.height - 70)}px`;
        pointMenu.hidden = false;
        pointMenu.querySelector('button').focus();
    });
    pointMenu.querySelector('[data-delete-point]').addEventListener('click', () => {
        if (menuMarker) { menuMarker.fire('click'); say('Point deleted. Save to keep this change.'); }
        closePointMenu();
    });
    document.addEventListener('pointerdown', (event) => { if (!pointMenu.hidden && !pointMenu.contains(event.target)) closePointMenu(); });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape') closePointMenu(); });
    map.on('movestart zoomstart', closePointMenu);

    let activeDraw = null;
    // The Cancel button in the map's status bar is shown while drawing, placing or testing.
    const syncCancel = () => { $('cancel-mode').hidden = !(activeDraw || placingType || testing || routeTesting); };
    $('cancel-mode').addEventListener('click', () => {
        if (activeDraw) activeDraw.disable();
        stopPlacing(); stopTesting(); stopRouteTesting();
        syncCancel();
        say('Cancelled.');
    });
    function startDrawing(handler, hint, forHazard = false) {
        stopEditing(); stopPlacing(); stopTesting(); stopRouteTesting();
        if (activeDraw) activeDraw.disable(); // fires DRAWSTOP, which resets drawingHazard
        activeDraw = handler;
        handler.enable();
        drawingHazard = forHazard;
        syncCancel();
        say(hint);
    }
    $('draw-fence').addEventListener('click', () => startDrawing(new L.Draw.Polygon(map, { allowIntersection: false, showArea: true, metric: true, shapeOptions: STYLE.fence }), 'Click points around the campus, then click the first point to close the fence.'));
    $('draw-user-area').addEventListener('click', () => startDrawing(new L.Draw.Rectangle(map, { shapeOptions: STYLE.area }), 'Drag a rectangle over the area people should be able to see.'));
    $('draw-path').addEventListener('click', () => startDrawing(new L.Draw.Polyline(map, { shapeOptions: STYLE.path }), 'Click along the route, then double-click to finish the path.'));
    $('draw-hazard').addEventListener('click', () => { showLayer('hazards'); startDrawing(new L.Draw.Polygon(map, { allowIntersection: false, showArea: true, metric: true, shapeOptions: safety.hazardStyle }), 'Click around the danger area, then click the first point to close it.', true); });
    map.on(L.Draw.Event.DRAWSTOP, () => { drawingHazard = false; activeDraw = null; syncCancel(); });
    map.on(L.Draw.Event.CREATED, (event) => {
        if (drawingHazard && event.layerType === 'polygon') { openHazardDialog(event.layer); return; }
        snapshot();
        if (event.layerType === 'polygon') { setFence(event.layer); osmOutdated = Boolean(cachedOsmFeatures); say('Fence drawn. Use Edit points to fine-tune it, then save.'); }
        if (event.layerType === 'rectangle') { setArea(event.layer.getBounds()); say('Map area set.'); }
        if (event.layerType === 'polyline') { setPath(event.layer.getLatLngs()); say('Path drawn.'); }
        markDirty();
    });
    $('delete-fence').addEventListener('click', () => { if (!fenceShape) return; stopEditing(); snapshot(); setFence(null); testLayer.clearLayers(); markDirty(); say('Fence deleted. Save to keep this change.'); });
    $('delete-user-area').addEventListener('click', () => { if (!userArea) return; stopEditing(); snapshot(); setArea(null); markDirty(); say('Map area deleted. The campus map will fit the fence.'); });
    $('clear-path').addEventListener('click', () => { if (!pathShape) return; stopEditing(); snapshot(); setPath(null); markDirty(); say('Path cleared. Save to keep this change.'); });
    $('reset-view').addEventListener('click', fitAll);

    // ---------- layer toggles ----------
    const layerSets = { fence: [fenceLayer, bufferLayer, areaLayer], details: [buildingLayer, osmPathLayer, pathLayer], markers: [markerGroup], hazards: [hazardGroup] };
    document.querySelectorAll('[data-layer]').forEach((button) => button.addEventListener('click', () => {
        const on = button.getAttribute('aria-pressed') !== 'true';
        button.setAttribute('aria-pressed', String(on));
        if (button.dataset.layer === 'emergency') { map.getContainer().classList.toggle('is-emergency', on); return; }
        layerSets[button.dataset.layer].forEach((layer) => (on ? layer.addTo(map) : map.removeLayer(layer)));
    }));
    const showLayer = (name) => {
        const button = document.querySelector(`[data-layer="${name}"]`);
        if (button.getAttribute('aria-pressed') !== 'true') button.click();
    };

    // ---------- geofence test ----------
    function insideFence(latlng) {
        if (!fenceShape) return false;
        const ring = fenceShape.getLatLngs()[0];
        let inside = false;
        for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
            const a = ring[i], b = ring[j];
            if (((a.lng > latlng.lng) !== (b.lng > latlng.lng)) && latlng.lat < (b.lat - a.lat) * (latlng.lng - a.lng) / (b.lng - a.lng) + a.lat) inside = !inside;
        }
        return inside;
    }
    function stopTesting() {
        if (!testing) return;
        testing = false;
        $('test-point').setAttribute('aria-pressed', 'false');
        $('test-point').textContent = 'Test';
        map.getContainer().classList.remove('is-testing');
        testLayer.clearLayers();
        syncCancel();
    }
    $('test-point').addEventListener('click', () => {
        if (testing) { stopTesting(); say('Testing stopped.'); return; }
        stopPlacing(); stopRouteTesting();
        testing = true;
        $('test-point').setAttribute('aria-pressed', 'true');
        $('test-point').textContent = 'Stop';
        map.getContainer().classList.add('is-testing');
        syncCancel();
        say('Click anywhere on the map to check whether that spot is inside the campus fence.');
    });

    // ---------- evacuation route test ----------
    // Uses the same routing as the user Campus Map, with the places, statuses and danger areas on the map now.
    function stopRouteTesting() {
        if (!routeTesting) return;
        routeTesting = false;
        $('test-route').setAttribute('aria-pressed', 'false');
        $('test-route').textContent = 'Test';
        map.getContainer().classList.remove('is-testing');
        testLayer.clearLayers();
        syncCancel();
    }
    $('test-route').addEventListener('click', () => {
        if (routeTesting) { stopRouteTesting(); say('Route testing stopped.'); return; }
        stopEditing(); stopPlacing(); stopTesting();
        if (activeDraw) activeDraw.disable();
        routeTesting = true;
        $('test-route').setAttribute('aria-pressed', 'true');
        $('test-route').textContent = 'Stop';
        map.getContainer().classList.add('is-testing');
        showLayer('markers'); showLayer('hazards');
        syncCancel();
        say('Click where someone might be standing to see their walking route to safety.');
    });
    // ---------- evacuation drill: a simulated crowd shared out between the assembly points ----------
    const evacSim = EvacSim.attach({
        map, pane: 'routePane', root: $('evac-sim'),
        context: () => ({ markers, hazards, osmFeatures: cachedOsmFeatures, pathGeometry: pathShape ? pathShape.toGeoJSON().geometry : null, fenceGeometry: fenceShape ? fenceShape.toGeoJSON().geometry : null }),
        onOpen: () => { stopEditing(); stopPlacing(); stopTesting(); stopRouteTesting(); if (activeDraw) activeDraw.disable(); showLayer('markers'); showLayer('hazards'); },
    });
    $('sim-evac').addEventListener('click', () => evacSim.open());

    function testRouteFrom(latlng) {
        const plan = EvacRoute.planFromMarkers(markers);
        const status = $('route-status');
        status.dataset.result = '';
        if (!plan.targets.length) {
            testLayer.clearLayers();
            status.textContent = 'No open assembly point, shelter or exit';
            say('Add an open assembly point or shelter in the Places tab first.');
            return;
        }
        const lines = EvacRoute.linesFromFeatures(cachedOsmFeatures, pathShape ? pathShape.toGeoJSON().geometry : null);
        const buildings = EvacRoute.buildingsFromFeatures(cachedOsmFeatures);
        const result = EvacRoute.create({ lines, hazards, blocked: plan.blocked, buildings, boundary: fenceShape ? fenceShape.toGeoJSON().geometry : null }).route([latlng.lat, latlng.lng], plan.targets);
        if (!result) { testLayer.clearLayers(); status.textContent = 'Every safe place is inside a danger area'; say('Every open safe place is inside a danger area.'); return; }
        EvacRoute.draw(testLayer, result, 'routePane');
        if (result.noRoute) {
            status.textContent = 'No walking route from this spot';
            status.dataset.result = 'outside';
            say(!cachedOsmFeatures ? 'No walkways are loaded yet. Load buildings & roads (step 4), or draw a campus path (step 3).'
                : result.reason === 'no-walkway' ? 'No mapped path is near this spot. Draw a campus path (step 3) from here to the walkways.'
                : `The nearest path (grey) does not connect to ${result.target.marker.name}. Draw a campus path (step 3) to join the gap.`);
            return;
        }
        const summary = EvacRoute.describe(result);
        status.textContent = `${summary.distance} to ${result.target.marker.name}`;
        status.dataset.result = 'inside';
        const notes = [];
        if (result.avoided) notes.push(`avoids ${plural(result.avoided, 'danger area')}`);
        if (plan.blocked.length) notes.push(`skips ${plural(plan.blocked.length, 'closed gate')}`);
        say(`${summary.text} to ${result.target.marker.name}${notes.length ? ` · ${notes.join(' · ')}` : ''}.`);
    }

    // ---------- placing safety markers ----------
    function stopPlacing() {
        if (!placingType) return;
        placingType = null;
        document.querySelectorAll('[data-place-type]').forEach((button) => button.setAttribute('aria-pressed', 'false'));
        map.getContainer().classList.remove('is-placing');
        $('place-hint').textContent = 'Drag a type onto the map, or pick it and click its spot.';
        syncCancel();
    }
    document.querySelectorAll('[data-place-type]').forEach((button) => button.addEventListener('click', () => {
        if (placingType === button.dataset.placeType) { stopPlacing(); say('Adding cancelled.'); return; }
        stopEditing(); stopTesting(); stopRouteTesting(); stopPlacing();
        placingType = button.dataset.placeType;
        button.setAttribute('aria-pressed', 'true');
        map.getContainer().classList.add('is-placing');
        showLayer('markers');
        const label = safetyConfig.types[placingType].label;
        $('place-hint').textContent = `Now click the map to place the ${label.toLowerCase()}.`;
        syncCancel();
        say(`Click the exact spot of the ${label.toLowerCase()}.`);
    }));
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && placingType) { stopPlacing(); say('Adding cancelled.'); } });

    // Hold a place type and drag it onto the map: its pin follows the pointer and the drop spot opens the details.
    // A plain click still works as before (pick the type, then click the map).
    let placeDrag = null;
    const mapBox = map.getContainer();
    const overMap = (event) => { const r = mapBox.getBoundingClientRect(); return event.clientX >= r.left && event.clientX <= r.right && event.clientY >= r.top && event.clientY <= r.bottom; };
    document.querySelectorAll('[data-place-type]').forEach((button) => {
        button.addEventListener('pointerdown', (event) => {
            if (event.button !== 0) return;
            placeDrag = { button, type: button.dataset.placeType, x: event.clientX, y: event.clientY, pointerId: event.pointerId, ghost: null };
        });
    });
    document.addEventListener('pointermove', (event) => {
        if (!placeDrag || event.pointerId !== placeDrag.pointerId) return;
        if (!placeDrag.ghost) {
            if (Math.hypot(event.clientX - placeDrag.x, event.clientY - placeDrag.y) < 6) return;
            stopEditing(); stopTesting(); stopRouteTesting(); stopPlacing();
            showLayer('markers');
            const icon = safety.markerIcon({ type: placeDrag.type, status: 'open' }, { large: true });
            const ghost = icon.createIcon();
            ghost.classList.add('place-drag-ghost');
            ghost.style.cssText += `;position:fixed;left:0;top:0;width:${icon.options.iconSize[0]}px;height:${icon.options.iconSize[1]}px;margin:0;z-index:5000;pointer-events:none;`;
            document.body.appendChild(ghost);
            placeDrag.ghost = ghost;
            placeDrag.anchor = icon.options.iconAnchor;
            placeDrag.button.setAttribute('aria-pressed', 'true');
            document.body.classList.add('is-place-dragging');
            try { placeDrag.button.setPointerCapture(event.pointerId); } catch (_) { /* not capturable */ }
            $('place-hint').textContent = `Drop the ${safetyConfig.types[placeDrag.type].label.toLowerCase()} on its exact spot.`;
        }
        placeDrag.ghost.style.transform = `translate(${event.clientX - placeDrag.anchor[0]}px, ${event.clientY - placeDrag.anchor[1]}px)`;
        const inside = overMap(event);
        mapBox.classList.toggle('is-drop-target', inside);
        placeDrag.ghost.classList.toggle('is-off-map', !inside);
    });
    const endPlaceDrag = (event, dropped) => {
        if (!placeDrag || (event && event.pointerId !== placeDrag.pointerId)) return;
        const drag = placeDrag;
        placeDrag = null;
        if (!drag.ghost) return; // a plain click: the click handler takes it from here
        drag.ghost.remove();
        drag.button.setAttribute('aria-pressed', 'false');
        document.body.classList.remove('is-place-dragging');
        mapBox.classList.remove('is-drop-target');
        $('place-hint').textContent = 'Drag a type onto the map, or pick it and click its spot.';
        // The click that follows the drag must not start click-to-place too.
        const swallow = (e) => { e.stopImmediatePropagation(); e.preventDefault(); };
        drag.button.addEventListener('click', swallow, { capture: true, once: true });
        setTimeout(() => drag.button.removeEventListener('click', swallow, { capture: true }), 60);
        if (!dropped || !event || !overMap(event)) { say('Not added: drop it on the map.'); return; }
        const latlng = map.mouseEventToLatLng(event);
        openMarkerDialog({ id: null, type: drag.type, name: '', status: 'open', lat: latlng.lat, lng: latlng.lng, capacity: null, contact: '', description: '', isPublic: safetyConfig.types[drag.type].public });
    };
    document.addEventListener('pointerup', (event) => endPlaceDrag(event, true));
    document.addEventListener('pointercancel', (event) => endPlaceDrag(event, false));


    map.on('click', (event) => {
        if (placingType) {
            const type = placingType;
            stopPlacing();
            openMarkerDialog({ id: null, type, name: '', status: 'open', lat: event.latlng.lat, lng: event.latlng.lng, capacity: null, contact: '', description: '', isPublic: safetyConfig.types[type].public });
            return;
        }
        if (routeTesting) { testRouteFrom(event.latlng); return; }
        if (!testing || !fenceShape) return;
        const inside = insideFence(event.latlng);
        const inBuffer = !inside && Boolean(bufferRing) && fenceRingHas(bufferRing, event.latlng.lat, event.latlng.lng);
        testLayer.clearLayers();
        L.circleMarker(event.latlng, { radius: 8, color: '#fff', weight: 2, fillColor: inBuffer ? '#d08a1e' : inside ? '#2e7a57' : '#b3404a', fillOpacity: 1 }).addTo(testLayer)
            .bindTooltip(inBuffer ? 'Buffer zone: phones keep their last side' : inside ? 'Inside the campus fence' : 'Outside the campus fence', { permanent: true, direction: 'top', offset: [0, -8] }).openTooltip();
        $('test-status').textContent = inBuffer ? 'Last point: buffer zone, keeps the last side' : inside ? 'Last point: inside campus' : 'Last point: outside campus';
        $('test-status').dataset.result = inBuffer ? 'buffer' : inside ? 'inside' : 'outside';
    });

    // ---------- safety markers on the map and in the list ----------
    const markerLayers = new Map();
    function renderMarkers() {
        markerGroup.clearLayers(); markerLayers.clear();
        markers.forEach((marker) => {
            const layer = L.marker([marker.lat, marker.lng], { icon: safety.markerIcon(marker), draggable: !mapLock, title: marker.name, riseOnHover: true, autoPan: true });
            layer.bindTooltip(`<strong>${esc(marker.name)}</strong> · ${esc(safetyConfig.statuses[marker.status].label)}`, { direction: 'top', className: 'safety-tip' });
            layer.on('click', () => openMarkerDialog(marker));
            layer.on('dragstart', () => layer.closeTooltip());
            layer.on('dragend', async () => {
                const from = { lat: marker.lat, lng: marker.lng };
                const to = layer.getLatLng();
                try {
                    const result = await send('move_marker', { id: marker.id, lat: to.lat, lng: to.lng });
                    Object.assign(marker, result.marker);
                    lastMove = { marker, from };
                    $('undo-move').hidden = false;
                    say(`Moved "${marker.name}".`);
                } catch (error) {
                    layer.setLatLng(from);
                    say(error.message);
                }
            });
            markerGroup.addLayer(layer);
            markerLayers.set(marker.id, layer);
        });
        renderMarkerList();
        renderPrintSheet();
    }
    $('undo-move').addEventListener('click', async () => {
        if (!lastMove) return;
        const { marker, from } = lastMove;
        lastMove = null;
        $('undo-move').hidden = true;
        try {
            const result = await send('move_marker', { id: marker.id, lat: from.lat, lng: from.lng });
            Object.assign(marker, result.marker);
            markerLayers.get(marker.id)?.setLatLng([marker.lat, marker.lng]);
            say(`"${marker.name}" is back where it was.`);
        } catch (error) { say(error.message); }
    });
    function renderMarkerList() {
        const filter = $('marker-filter').value;
        const shown = markers.filter((marker) => !filter || marker.type === filter);
        const closed = markers.filter((marker) => marker.status !== 'open').length;
        $('marker-count').textContent = markers.length ? `${plural(markers.length, 'place')}${closed ? ` · ${closed} full or closed` : ''}` : 'None yet';
        $('geo-tab-places-count').textContent = markers.length || '';
        const list = $('marker-list');
        if (!shown.length) {
            list.innerHTML = `<li class="safety-empty">${markers.length ? 'No places of this type yet.' : 'Add assembly points, exits and first aid stations so people know where to go.'}</li>`;
            return;
        }
        list.innerHTML = shown.map((marker) => {
            const type = safety.typeOf(marker.type);
            const meta = [safetyConfig.statuses[marker.status].label, marker.capacity ? `${Number(marker.capacity).toLocaleString()} people` : '', marker.isPublic ? '' : 'Staff only'].filter(Boolean).join(' · ');
            return `<li><button type="button" class="safety-row" data-marker-id="${marker.id}">
                <span class="safety-icon" style="--marker:${esc(type.color)}">${safety.iconSvg(marker.type)}</span>
                <span class="safety-row-copy"><strong>${esc(marker.name)}</strong><small>${esc(type.label)}</small></span>
                <span class="safety-dot is-${esc(marker.status)}" title="${esc(meta)}"></span>
            </button></li>`;
        }).join('');
    }
    $('marker-filter').addEventListener('change', renderMarkerList);
    $('marker-list').addEventListener('click', (event) => {
        const row = event.target.closest('[data-marker-id]');
        if (!row) return;
        const marker = markers.find((item) => item.id === Number(row.dataset.markerId));
        if (!marker) return;
        showLayer('markers');
        map.flyTo([marker.lat, marker.lng], Math.max(map.getZoom(), 18), { duration: 0.6 });
        openMarkerDialog(marker);
    });

    // ---------- marker dialog ----------
    const markerDialog = $('marker-dialog'), markerForm = $('marker-form');
    let editingMarker = null;
    function syncMarkerDialog() {
        const typeKey = markerForm.elements.marker_type.value;
        const type = safetyConfig.types[typeKey];
        $('marker-dialog-icon').style.setProperty('--marker', type.color);
        $('marker-dialog-icon').innerHTML = safety.iconSvg(typeKey);
        $('marker-capacity-field').hidden = !type.capacity;
        $('marker-public-hint').textContent = type.public ? '' : `(${type.plural.toLowerCase()} are usually kept staff-only)`;
        if (!editingMarker.id) $('marker-dialog-title').textContent = `New ${type.label.toLowerCase()}`;
    }
    function openMarkerDialog(marker) {
        editingMarker = marker;
        markerForm.reset();
        $('marker-error').hidden = true;
        const fields = markerForm.elements;
        fields.id.value = marker.id || '';
        fields.lat.value = marker.lat; fields.lng.value = marker.lng;
        fields.marker_type.value = marker.type;
        fields.name.value = marker.name;
        fields.status.value = marker.status;
        fields.capacity.value = marker.capacity ?? '';
        fields.contact.value = marker.contact;
        fields.description.value = marker.description;
        fields.is_public.checked = marker.isPublic;
        $('marker-dialog-title').textContent = marker.id ? marker.name : '';
        $('marker-dialog-position').textContent = marker.id ? 'Drag the pin on the map to move it' : `${Number(marker.lat).toFixed(5)}, ${Number(marker.lng).toFixed(5)}`;
        $('marker-delete').hidden = !marker.id;
        resetConfirm($('marker-delete'), 'Delete place');
        syncMarkerDialog();
        markerDialog.showModal();
        fields.name.focus();
    }
    markerForm.elements.marker_type.addEventListener('change', syncMarkerDialog);
    markerForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const fields = Object.fromEntries(new FormData(markerForm));
        fields.is_public = markerForm.elements.is_public.checked ? '1' : '';
        if (!fields.name.trim()) { showError('marker-error', 'Give the place a name people will recognize.'); markerForm.elements.name.focus(); return; }
        const button = $('marker-save');
        button.disabled = true; button.textContent = 'Saving…';
        try {
            const result = await send('save_marker', fields);
            const index = markers.findIndex((item) => item.id === result.marker.id);
            if (index >= 0) markers[index] = result.marker; else markers.push(result.marker);
            const order = Object.keys(safetyConfig.types);
            markers.sort((a, b) => order.indexOf(a.type) - order.indexOf(b.type) || a.name.localeCompare(b.name));
            renderMarkers();
            markerDialog.close();
            say(`Saved "${result.marker.name}". It is on the campus map now.`);
        } catch (error) {
            showError('marker-error', error.message);
        } finally {
            button.disabled = false; button.textContent = 'Save place';
        }
    });
    $('marker-delete').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        if (!armConfirm(button, 'Click again to delete')) return;
        try {
            await send('delete_marker', { id: editingMarker.id });
            markers = markers.filter((item) => item.id !== editingMarker.id);
            renderMarkers();
            markerDialog.close();
            say(`Deleted "${editingMarker.name}".`);
        } catch (error) { showError('marker-error', error.message); }
    });

    // ---------- danger areas ----------
    function renderHazards() {
        hazardGroup.clearLayers();
        hazards.forEach((hazard) => hazardGroup.addLayer(safety.hazardLayer(hazard, 'hazardPane')));
        $('hazard-count').textContent = hazards.length ? `${hazards.length} active` : 'None right now';
        $('hazard-count').classList.toggle('is-danger', hazards.length > 0);
        $('hazard-list').innerHTML = hazards.length ? hazards.map((hazard) => `<li class="safety-hazard-row">
            <button type="button" class="safety-row" data-hazard-zoom="${hazard.id}"><span class="safety-hazard-swatch" aria-hidden="true"></span><span class="safety-row-copy"><strong>${esc(hazard.name)}</strong><small>${esc(safetyConfig.hazardTypes[hazard.type] || 'Danger')}</small></span></button>
            <button type="button" class="btn-outline btn-sm" data-hazard-clear="${hazard.id}">Clear</button>
        </li>`).join('') : '<li class="safety-empty">Mark flooded, burning or damaged areas here during an emergency. Clear them when they are safe again.</li>';
        renderPrintSheet();
    }
    $('hazard-list').addEventListener('click', async (event) => {
        const zoom = event.target.closest('[data-hazard-zoom]');
        if (zoom) {
            const hazard = hazards.find((item) => item.id === Number(zoom.dataset.hazardZoom));
            if (hazard) { showLayer('hazards'); map.flyToBounds(L.geoJSON(hazard.geometry).getBounds(), { padding: [60, 60], maxZoom: 18, duration: 0.6 }); }
            return;
        }
        const clear = event.target.closest('[data-hazard-clear]');
        if (!clear || !armConfirm(clear, 'Confirm')) return;
        const id = Number(clear.dataset.hazardClear);
        try {
            await send('clear_hazard', { id });
            const hazard = hazards.find((item) => item.id === id);
            hazards = hazards.filter((item) => item.id !== id);
            renderHazards();
            say(`"${hazard ? hazard.name : 'Danger area'}" cleared.`);
        } catch (error) { say(error.message); }
    });
    const hazardDialog = $('hazard-dialog'), hazardForm = $('hazard-form');
    function openHazardDialog(layer) {
        pendingHazardLayer = layer.setStyle(safety.hazardStyle).addTo(map);
        hazardForm.reset();
        $('hazard-error').hidden = true;
        hazardForm.elements.geometry.value = JSON.stringify(layer.toGeoJSON().geometry);
        hazardDialog.showModal();
        hazardForm.elements.name.focus();
    }
    hazardDialog.addEventListener('close', () => { if (pendingHazardLayer) { map.removeLayer(pendingHazardLayer); pendingHazardLayer = null; } });
    hazardForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const fields = Object.fromEntries(new FormData(hazardForm));
        if (!fields.name.trim()) { showError('hazard-error', 'Name the area so people know which place to avoid.'); hazardForm.elements.name.focus(); return; }
        const button = $('hazard-save');
        button.disabled = true; button.textContent = 'Saving…';
        try {
            const result = await send('save_hazard', fields);
            hazards.unshift(result.hazard);
            renderHazards();
            showLayer('hazards');
            hazardDialog.close();
            say(`Danger area "${result.hazard.name}" is on the campus map now.`);
        } catch (error) {
            showError('hazard-error', error.message);
        } finally {
            button.disabled = false; button.textContent = 'Save danger area';
        }
    });


    // ---------- place search ----------
    $('place-search').addEventListener('submit', async (event) => {
        event.preventDefault();
        const query = $('place-query').value.trim();
        const results = $('place-results');
        if (!query) return;
        results.hidden = false;
        results.innerHTML = '<li class="geo-search-note">Searching…</li>';
        try {
            const response = await fetch(`https://nominatim.openstreetmap.org/search?format=json&limit=5&q=${encodeURIComponent(query)}`, { headers: { Accept: 'application/json' } });
            const places = response.ok ? await response.json() : [];
            results.replaceChildren();
            if (!places.length) { results.innerHTML = '<li class="geo-search-note">No places found. Try a different name.</li>'; return; }
            places.forEach((place) => {
                const item = document.createElement('li');
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = place.display_name;
                button.addEventListener('click', () => {
                    const [south, north, west, east] = place.boundingbox.map(Number);
                    map.fitBounds([[south, west], [north, east]], { maxZoom: 18 });
                    results.hidden = true;
                    say('Place found.');
                });
                item.appendChild(button);
                results.appendChild(item);
            });
        } catch (_) {
            results.innerHTML = '<li class="geo-search-note">Search is unavailable right now. Pan and zoom the map instead.</li>';
        }
    });

    // ---------- OpenStreetMap buildings and roads ----------
    function renderOsmFeatures(featureCollection) {
        buildingLayer.clearLayers(); osmPathLayer.clearLayers();
        const buildingRings = [], osmWays = [];
        (featureCollection.features || []).forEach((feature) => {
            if (!feature || !feature.geometry || !feature.properties) return;
            const tags = feature.properties, geometry = feature.geometry;
            if (tags.highway && geometry.type === 'LineString' && Array.isArray(geometry.coordinates)) { osmWays.push({ tags, points: geometry.coordinates.map(([lng, lat]) => [lat, lng]) }); return; }
            if (!tags.building || geometry.type !== 'Polygon' || !Array.isArray(geometry.coordinates?.[0])) return;
            const points = geometry.coordinates[0].map(([lng, lat]) => [lat, lng]);
            if (points.length < 4) return;
            buildingRings.push(points);
            L.polygon(points, { color: '#e98b35', weight: 1.5, fillColor: '#f3b76e', fillOpacity: 0.48 }).bindPopup(esc(tags.name || 'Building')).addTo(buildingLayer);
        });
        const insideBuilding = ([lat, lng]) => buildingRings.some((ring) => {
            let inside = false;
            for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
                const [yi, xi] = ring[i], [yj, xj] = ring[j];
                if (((xi > lng) !== (xj > lng)) && lat < (yj - yi) * (lng - xi) / (xj - xi) + yi) inside = !inside;
            }
            return inside;
        });
        osmWays.forEach(({ tags, points }) => {
            const isPath = /^(footway|path|pedestrian|steps|cycleway|track)$/.test(tags.highway);
            for (let i = 1; i < points.length; i++) {
                const segment = [points[i - 1], points[i]];
                const samples = [0.2, 0.4, 0.5, 0.6, 0.8].map((t) => [segment[0][0] + (segment[1][0] - segment[0][0]) * t, segment[0][1] + (segment[1][1] - segment[0][1]) * t]);
                const covered = samples.some(insideBuilding);
                L.polyline(segment, { pane: 'osmRoutesPane', color: covered ? '#00d9ff' : '#ffffff', weight: covered ? (isPath ? 11 : 12) : (isPath ? 7 : 8), opacity: 1, interactive: false }).addTo(osmPathLayer);
                if (covered) L.polyline(segment, { pane: 'osmRoutesPane', color: '#ffffff', weight: isPath ? 8 : 9, opacity: 1, interactive: false }).addTo(osmPathLayer);
                L.polyline(segment, { pane: 'osmRoutesPane', color: covered ? '#082b55' : '#008cff', weight: covered ? 5 : (isPath ? 4 : 5), opacity: 1, dashArray: isPath && !covered ? '8 5' : null })
                    .bindPopup(esc(`OSM ${tags.highway}${tags.name ? `: ${tags.name}` : ''}`)).addTo(osmPathLayer);
            }
        });
        refresh();
    }
    async function loadOsmFromServer() {
        if (!fenceShape) { say('Draw the campus fence before loading buildings and roads.'); return; }
        const button = $('load-osm');
        button.disabled = true; button.textContent = 'Loading…';
        say('Loading buildings and roads from OpenStreetMap…');
        try {
            const ring = fenceShape.toGeoJSON().geometry.coordinates[0];
            const polygon = ring.map(([lng, lat]) => `${lat} ${lng}`).join(' ');
            const HIGHWAYS = '^(footway|path|pedestrian|steps|cycleway|track|residential|service|unclassified|living_street|road|tertiary|tertiary_link|secondary|secondary_link|primary|primary_link)$';
            const query = `[out:json][timeout:25];(way[building](poly:"${polygon}");way[highway~"${HIGHWAYS}"](poly:"${polygon}"););out geom;`;
            // All sources are asked at once and the first good answer wins (the others are cancelled): the public Overpass
            // servers are often overloaded (30 s+ or errors), while OpenStreetMap's own map API answers a small area in seconds.
            const overpass = (endpoint, signal) => fetch(endpoint, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' }, body: `data=${encodeURIComponent(query)}`, signal })
                .then((response) => (response.ok ? response.json() : Promise.reject(new Error(response.status)))).then((json) => json.elements || []);
            // OpenStreetMap's map API: everything in the fence's box as XML; keep buildings and roads with a point inside the fence.
            const osmApi = (signal) => {
                const box = fenceShape.getBounds();
                const highway = new RegExp(HIGHWAYS);
                return fetch(`https://api.openstreetmap.org/api/0.6/map?bbox=${box.getWest()},${box.getSouth()},${box.getEast()},${box.getNorth()}`, { signal })
                    .then((response) => (response.ok ? response.text() : Promise.reject(new Error(response.status)))).then((text) => {
                        const xml = new DOMParser().parseFromString(text, 'application/xml');
                        const nodes = new Map();
                        xml.querySelectorAll('node').forEach((node) => nodes.set(node.getAttribute('id'), { lat: Number(node.getAttribute('lat')), lon: Number(node.getAttribute('lon')) }));
                        return [...xml.querySelectorAll('way')].map((way) => {
                            const tags = {};
                            way.querySelectorAll('tag').forEach((tag) => { tags[tag.getAttribute('k')] = tag.getAttribute('v'); });
                            return { type: 'way', tags, geometry: [...way.querySelectorAll('nd')].map((nd) => nodes.get(nd.getAttribute('ref'))).filter(Boolean) };
                        }).filter((way) => (way.tags.building || highway.test(way.tags.highway || '')) && way.geometry.some((point) => insideFence(L.latLng(point.lat, point.lon))));
                    });
            };
            const endpoints = ['https://overpass-api.de/api/interpreter', 'https://overpass.private.coffee/api/interpreter', 'https://overpass.kumi.systems/api/interpreter', 'https://maps.mail.ru/osm/tools/overpass/api/interpreter'];
            const slow = setTimeout(() => say('Still loading: OpenStreetMap is slow right now…'), 8000);
            let data = null;
            for (let round = 0; round < 2 && !data; round++) {
                if (round) {
                    say('OpenStreetMap is busy. Trying again in 5 seconds…');
                    await new Promise((resolve) => setTimeout(resolve, 5000));
                }
                const controller = new AbortController();
                const timer = setTimeout(() => controller.abort(), 45000);
                try {
                    data = { elements: await Promise.any([osmApi(controller.signal), ...endpoints.map((endpoint) => overpass(endpoint, controller.signal))]) };
                } catch (_) { /* every source failed or timed out */ } finally { clearTimeout(timer); controller.abort(); }
            }
            clearTimeout(slow);
            if (!data) throw new Error(`OpenStreetMap's servers are busy right now${cachedOsmFeatures ? ', so the buildings and roads you saved before are kept' : ''}.`);
            cachedOsmFeatures = { type: 'FeatureCollection', features: (data.elements || []).filter((way) => way.type === 'way' && Array.isArray(way.geometry) && way.geometry.length >= 2 && way.tags && (way.tags.building || way.tags.highway)).map((way) => {
                const coordinates = way.geometry.map((point) => [point.lon, point.lat]);
                const closed = coordinates.length >= 4 && coordinates[0][0] === coordinates[coordinates.length - 1][0] && coordinates[0][1] === coordinates[coordinates.length - 1][1];
                return { type: 'Feature', properties: way.tags, geometry: way.tags.building && closed ? { type: 'Polygon', coordinates: [coordinates] } : { type: 'LineString', coordinates } };
            }) };
            osmNeedsSaving = true;
            osmOutdated = false;
            renderOsmFeatures(cachedOsmFeatures);
            showLayer('details');
            say(dirty ? 'Buildings and roads loaded. Save the campus setup first, then save the details.' : 'Buildings and roads loaded. Click Save details to keep them.');
        } catch (error) {
            say(`${error.message} Try again in a moment.`);
        } finally {
            button.disabled = false; button.textContent = 'Load from OSM';
        }
    }
    $('load-osm').addEventListener('click', loadOsmFromServer);
    $('save-map-data').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        if (!cachedOsmFeatures) return;
        if (dirty) { say('Save the campus setup first, so the details match the saved fence.'); return; }
        button.disabled = true; button.textContent = 'Saving…';
        try {
            const body = new FormData();
            body.set('_csrf', csrfToken);
            body.set('action', 'save_osm_data');
            body.set('osm_features_geojson', JSON.stringify(cachedOsmFeatures));
            const response = await fetch('map_manager.php', { method: 'POST', body, credentials: 'same-origin' });
            const text = await response.text();
            let result;
            try { result = JSON.parse(text); } catch (_) {
                if (response.redirected && /\/admin\/login\.php/.test(response.url)) throw new Error('Your session expired. Sign in again, then retry.');
                throw new Error(response.status === 419 ? 'The page expired. Reload it and try again.' : 'The server could not save the details. The area may be too large.');
            }
            if (!response.ok || !result.ok) throw new Error(result.message || 'Could not save the details.');
            osmNeedsSaving = false;
            refresh();
            say('Buildings and roads saved. The campus map will load them instantly.');
        } catch (error) {
            say(error.message);
        } finally {
            button.textContent = 'Save details';
            refresh();
        }
    });
    if (cachedOsmFeatures) renderOsmFeatures(cachedOsmFeatures);
    // Leaflet must re-measure the map when the tools panel is hidden or shown.
    mapApi = { refresh: () => { renderHazards(); renderMarkers(); }, invalidate: () => map.invalidateSize({ pan: false }), resize: () => {
        // Panels slide (CSS, about 0.35 s): keep the map filling its space every frame until they settle.
        const until = performance.now() + 420;
        const follow = () => { map.invalidateSize({ pan: false }); if (performance.now() < until) requestAnimationFrame(follow); };
        requestAnimationFrame(follow);
    } };
    mapApi.refresh();
    refresh();
    fitAll();
    // Map lock: places can't be dragged, and any editing, drawing or placing in progress stops.
    mapLockHook = (on) => {
        markerLayers.forEach((layer) => { if (layer.dragging) { if (on) layer.dragging.disable(); else layer.dragging.enable(); } });
        if (on) { stopEditing(); stopPlacing(); if (activeDraw && !drawingHazard) activeDraw.disable(); }
    };
    applyMapLock();
})();
</script>
<?php if ($canPickAudience): ?>
<dialog class="report-sheet eaud-dialog" id="alert-audience" aria-labelledby="eaud-title">
    <header class="report-sheet-head">
        <span class="ca-confirm-icon ca-custom-dialog-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 6h16M7 12h10M10 18h4"/></svg></span>
        <div class="report-sheet-title"><h2 id="eaud-title">Who gets the emergency alert</h2><p>The emergency banner and map show to everyone in the app. This chooses who also gets the alert notification.</p></div>
        <button type="button" class="user-manage-close" data-eaud-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
    </header>
    <div class="report-sheet-body eaud-body">
        <div class="ca-segment eaud-scope" role="radiogroup" aria-label="Audience">
            <label><input type="radio" name="eaud_scope" value="everyone" checked><span>Everyone</span></label>
            <label><input type="radio" name="eaud_scope" value="custom"><span>Custom</span></label>
        </div>
        <div class="eaud-custom" data-eaud-custom hidden>
            <div class="ca-segment eaud-mode" role="radiogroup" aria-label="Choose people">
                <label><input type="radio" name="eaud_mode" value="filters" checked><span>By filters</span></label>
                <label><input type="radio" name="eaud_mode" value="people"><span>Pick people</span></label>
            </div>
            <div class="eaud-filters" data-eaud-filters>
                <fieldset><legend>Who</legend>
                    <label class="eaud-check"><input type="checkbox" name="eaud_roles" value="student"> Students</label>
                    <label class="eaud-check"><input type="checkbox" name="eaud_roles" value="employee"> Employees</label>
                    <small>None ticked: both.</small>
                </fieldset>
                <fieldset><legend>Where</legend>
                    <label class="eaud-check"><input type="radio" name="eaud_where" value="all" checked> Anywhere</label>
                    <label class="eaud-check"><input type="radio" name="eaud_where" value="on_campus"> On campus now</label>
                    <label class="eaud-check"><input type="radio" name="eaud_where" value="off_campus"> Off campus</label>
                </fieldset>
                <label class="eaud-field">Course / department <small>(hold Ctrl to pick several; none = every course)</small>
                    <select multiple size="5" data-eaud-courses><?php foreach ($audienceCourses as $course): ?><option value="<?php echo e($course); ?>"><?php echo e($course); ?></option><?php endforeach; ?></select>
                </label>
                <?php if ($audienceBuildings): ?>
                <label class="eaud-field">In a building now <small>(placed by their phone)</small>
                    <select data-eaud-building><option value="0">Any building</option><?php foreach ($audienceBuildings as $building): ?><option value="<?php echo (int) $building['id']; ?>"><?php echo e($building['name']); ?></option><?php endforeach; ?></select>
                </label>
                <?php endif; ?>
                <?php if (accessibility_staff_can_see()): ?>
                <label class="eaud-check"><input type="checkbox" data-eaud-needs> Only people who need assistance</label>
                <?php endif; ?>
            </div>
            <div class="eaud-people" data-eaud-people hidden>
                <input type="search" placeholder="Search a name, ID number or username" data-eaud-search aria-label="Search people">
                <ul class="eaud-results" data-eaud-results></ul>
                <p class="eaud-picked-title">Picked</p>
                <ul class="eaud-picked" data-eaud-picked><li class="eaud-none">Nobody yet.</li></ul>
            </div>
            <p class="eaud-count" data-eaud-count aria-live="polite"></p>
        </div>
    </div>
    <footer class="report-sheet-foot">
        <button type="button" class="btn-outline" data-eaud-reset>Back to Everyone</button>
        <div class="report-sheet-actions"><button type="button" data-eaud-done>Done</button></div>
    </footer>
</dialog>
<script>
(() => {
    // Who gets the emergency alert. Map Manager's send() adds window.mmEmergencyAudience() when it starts an emergency.
    const dialog = document.getElementById('alert-audience'), button = document.getElementById('alert-audience-button');
    if (!dialog || !button) return;
    const $ = (selector) => dialog.querySelector(selector), $$ = (selector) => [...dialog.querySelectorAll(selector)];
    let picked = [], countTimer = null, lastCount = null;
    const scope = () => $('input[name="eaud_scope"]:checked').value, mode = () => $('input[name="eaud_mode"]:checked').value;
    const audience = () => scope() !== 'custom' ? { scope: 'everyone' } : {
        scope: 'custom', mode: mode(),
        roles: $$('input[name="eaud_roles"]:checked').map((box) => box.value),
        where: $('input[name="eaud_where"]:checked').value,
        courses: [...$('[data-eaud-courses]').selectedOptions].map((option) => option.value),
        building: $('[data-eaud-building]') ? $('[data-eaud-building]').value : '0',
        needs: $('[data-eaud-needs]') && $('[data-eaud-needs]').checked ? ['any'] : [],
        people: picked.map((person) => person.id),
    };
    window.mmEmergencyAudience = () => JSON.stringify(audience());
    const esc = (text) => String(text).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const label = () => {
        const text = scope() !== 'custom' ? 'Alert: Everyone' : mode() === 'people' ? `Alert: ${picked.length} ${picked.length === 1 ? 'person' : 'people'}` : `Alert: Custom${lastCount !== null ? ` · ${lastCount}` : ''}`;
        button.querySelector('[data-audience-label]').textContent = text;
        button.classList.toggle('is-custom', scope() === 'custom');
    };
    // How many people the choice reaches (Campus Alerts' own count).
    const count = () => {
        clearTimeout(countTimer);
        if (scope() !== 'custom') { $('[data-eaud-count]').textContent = ''; label(); return; }
        countTimer = setTimeout(async () => {
            const a = audience(), params = new URLSearchParams({ custom_count: '1' });
            params.set('custom[mode]', a.mode); params.set('custom[where]', a.where); params.set('custom[building]', a.building);
            ['roles', 'courses', 'needs', 'people'].forEach((key) => a[key].forEach((value) => params.append(`custom[${key}][]`, value)));
            try {
                const result = await (await fetch(`announcements.php?${params}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })).json();
                lastCount = result.app;
                $('[data-eaud-count]').textContent = result.app ? `Reaches ${result.app} ${result.app === 1 ? 'person' : 'people'} in the app (${result.push} with phone alerts).` : 'No one matches yet. Widen the filters or pick people.';
            } catch (_) { $('[data-eaud-count]').textContent = ''; }
            label();
        }, 250);
    };
    const showParts = () => {
        $('[data-eaud-custom]').hidden = scope() !== 'custom';
        $('[data-eaud-filters]').hidden = mode() !== 'filters';
        $('[data-eaud-people]').hidden = mode() !== 'people';
        count();
    };
    const drawPicked = () => {
        $('[data-eaud-picked]').innerHTML = picked.length ? picked.map((p) => `<li><span><strong>${esc(p.name)}</strong><small>${esc([p.idNumber, p.role, p.course].filter(Boolean).join(' · '))}</small></span><button type="button" class="btn-outline btn-sm" data-eaud-remove="${p.id}">Remove</button></li>`).join('') : '<li class="eaud-none">Nobody yet.</li>';
        count();
    };
    let searchTimer = null;
    $('[data-eaud-search]').addEventListener('input', (event) => {
        clearTimeout(searchTimer);
        const query = event.target.value.trim();
        if (query.length < 2) { $('[data-eaud-results]').innerHTML = ''; return; }
        searchTimer = setTimeout(async () => {
            try {
                const result = await (await fetch(`announcements.php?people_search=${encodeURIComponent(query)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })).json();
                $('[data-eaud-results]').innerHTML = (result.people || []).map((p) => `<li><span><strong>${esc(p.name)}</strong><small>${esc([p.idNumber, p.role, p.course].filter(Boolean).join(' · '))}</small></span><button type="button" class="btn-sm" data-eaud-add='${esc(JSON.stringify(p))}'${picked.some((x) => x.id === p.id) ? ' disabled' : ''}>Add</button></li>`).join('') || '<li class="eaud-none">No one found.</li>';
            } catch (_) { /* offline: try again */ }
        }, 250);
    });
    dialog.addEventListener('click', (event) => {
        const add = event.target.closest('[data-eaud-add]'), remove = event.target.closest('[data-eaud-remove]');
        if (add) { const person = JSON.parse(add.dataset.eaudAdd); if (!picked.some((p) => p.id === person.id)) picked.push(person); add.disabled = true; drawPicked(); }
        if (remove) { picked = picked.filter((p) => p.id !== Number(remove.dataset.eaudRemove)); drawPicked(); }
        if (event.target === dialog) dialog.close();
    });
    dialog.addEventListener('change', showParts);
    $('[data-eaud-courses]').addEventListener('change', count);
    button.addEventListener('click', () => dialog.showModal());
    $('[data-eaud-close]').addEventListener('click', () => dialog.close());
    $('[data-eaud-done]').addEventListener('click', () => dialog.close());
    $('[data-eaud-reset]').addEventListener('click', () => { $('input[name="eaud_scope"][value="everyone"]').checked = true; showParts(); });
    dialog.addEventListener('close', label);
    label();
})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
