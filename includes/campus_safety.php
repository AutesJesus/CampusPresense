<?php
// Emergency map data: safety markers, temporary hazard areas and campus-wide emergency mode.
// Everything lives in this app's database; OpenStreetMap only supplies the background map.

const SAFETY_MARKER_TYPES = [
    'assembly' => ['label' => 'Assembly point', 'plural' => 'Assembly points', 'color' => '#1f8a5b', 'capacity' => true, 'public' => true,
        'icon' => 'M9 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm7.5 0a2.5 2.5 0 1 0 0-5M3.5 20a5.5 5.5 0 0 1 11 0m2.5-5.5c2.2.4 3.5 2.4 3.5 5.5'],
    'exit' => ['label' => 'Emergency exit', 'plural' => 'Emergency exits', 'color' => '#0f7f86', 'capacity' => false, 'public' => true,
        'icon' => 'M14 4h5v16h-5M10 8l-4 4 4 4m-4-4h11'],
    'first_aid' => ['label' => 'First aid', 'plural' => 'First aid', 'color' => '#cf3646', 'capacity' => false, 'public' => true,
        'icon' => 'M12 5v14M5 12h14'],
    'fire' => ['label' => 'Fire equipment', 'plural' => 'Fire equipment', 'color' => '#e0592a', 'capacity' => false, 'public' => true,
        'icon' => 'M12 3c.8 3.6 5 5 5 10a5 5 0 0 1-10 0c0-2.8 1.6-4 2-6.5 1.4 1 2 2.2 2 3.5 1.2-1.8 1.4-4.2 1-7Z'],
    'shelter' => ['label' => 'Safe shelter', 'plural' => 'Safe shelters', 'color' => '#2f6fd1', 'capacity' => true, 'public' => true,
        'icon' => 'M3 11.5 12 4l9 7.5M5.5 9.5V20h13V9.5M10 20v-5h4v5'],
    'hazard' => ['label' => 'Known hazard', 'plural' => 'Known hazards', 'color' => '#c98a00', 'capacity' => false, 'public' => true,
        'icon' => 'M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5'],
    'command' => ['label' => 'Command post', 'plural' => 'Command posts', 'color' => '#5b4bc4', 'capacity' => false, 'public' => false,
        'icon' => 'M12 3 20 6v6c0 4.8-3.4 8-8 9-4.6-1-8-4.2-8-9V6l8-3Z'],
    'utility' => ['label' => 'Utility', 'plural' => 'Utilities', 'color' => '#5f6672', 'capacity' => false, 'public' => false,
        'icon' => 'M13 3 5 14h6l-1 7 8-11h-6l1-7Z'],
];
const SAFETY_MARKER_STATUSES = [
    'open' => ['label' => 'Available', 'tone' => 'ok'],
    'full' => ['label' => 'Full', 'tone' => 'warn'],
    'closed' => ['label' => 'Closed', 'tone' => 'danger'],
];
const SAFETY_HAZARD_TYPES = [
    'flood' => 'Flooding',
    'fire' => 'Fire',
    'structural' => 'Structural damage',
    'debris' => 'Falling debris',
    'electrical' => 'Electrical danger',
    'chemical' => 'Chemical spill',
    'other' => 'Other danger',
];

function safety_text(mixed $value, int $max): string
{
    return mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $value) ?? ''), 0, $max);
}

/**
 * Cleans a submitted marker. Returns [fields, null] or [null, error message].
 */
function safety_marker_input(array $input): array
{
    $type = (string) ($input['marker_type'] ?? '');
    $status = (string) ($input['status'] ?? 'open');
    $name = safety_text($input['name'] ?? '', 120);
    $lat = filter_var($input['lat'] ?? null, FILTER_VALIDATE_FLOAT);
    $lng = filter_var($input['lng'] ?? null, FILTER_VALIDATE_FLOAT);
    if (!isset(SAFETY_MARKER_TYPES[$type])) return [null, 'Choose what kind of place this is.'];
    if (!isset(SAFETY_MARKER_STATUSES[$status])) return [null, 'Choose a status.'];
    if ($name === '') return [null, 'Give the place a name people will recognize.'];
    if ($lat === false || $lng === false || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) return [null, 'The marker position is not valid.'];
    $capacityRaw = trim((string) ($input['capacity'] ?? ''));
    $capacity = null;
    if (SAFETY_MARKER_TYPES[$type]['capacity'] && $capacityRaw !== '') {
        $capacity = filter_var($capacityRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        if ($capacity === false) return [null, 'Capacity must be a whole number of people.'];
    }
    $description = mb_substr(trim((string) ($input['description'] ?? '')), 0, 500);
    return [[
        'marker_type' => $type,
        'name' => $name,
        'status' => $status,
        'lat' => round((float) $lat, 7),
        'lng' => round((float) $lng, 7),
        'capacity' => $capacity,
        'contact' => safety_text($input['contact'] ?? '', 120),
        'description' => $description,
        'is_public' => !empty($input['is_public']) ? 1 : 0,
    ], null];
}

function safety_marker_row(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'type' => $row['marker_type'],
        'name' => $row['name'],
        'status' => $row['status'],
        'lat' => (float) $row['lat'],
        'lng' => (float) $row['lng'],
        'capacity' => $row['capacity'] === null ? null : (int) $row['capacity'],
        'contact' => (string) $row['contact'],
        'description' => (string) $row['description'],
        'isPublic' => (bool) $row['is_public'],
        'updatedAt' => $row['updated_at'],
    ];
}

/** Markers in display order; $publicOnly hides staff-only places such as utility shutoffs. */
function safety_markers(mysqli $conn, bool $publicOnly = false): array
{
    $order = "FIELD(marker_type, '" . implode("','", array_keys(SAFETY_MARKER_TYPES)) . "')";
    $result = $conn->query('SELECT id, marker_type, name, status, lat, lng, capacity, contact, description, is_public, updated_at FROM campus_map_markers'
        . ($publicOnly ? ' WHERE is_public = 1' : '') . " ORDER BY {$order}, name");
    return array_map('safety_marker_row', $result->fetch_all(MYSQLI_ASSOC));
}

function safety_marker(mysqli $conn, int $id): ?array
{
    $stmt = $conn->prepare('SELECT id, marker_type, name, status, lat, lng, capacity, contact, description, is_public, updated_at FROM campus_map_markers WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? safety_marker_row($row) : null;
}

function safety_hazard_row(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'type' => $row['hazard_type'],
        'name' => $row['name'],
        'note' => (string) $row['note'],
        'geometry' => json_decode($row['geometry_geojson'], true),
        'createdAt' => $row['created_at'],
    ];
}

function safety_hazards(mysqli $conn): array
{
    $result = $conn->query('SELECT id, hazard_type, name, note, geometry_geojson, created_at FROM campus_hazard_zones ORDER BY created_at DESC, id DESC');
    return array_map('safety_hazard_row', $result->fetch_all(MYSQLI_ASSOC));
}

/** The single emergency-mode row. canRestore: the map as it was before the emergency was saved. */
function safety_emergency(mysqli $conn): array
{
    $row = $conn->query('SELECT is_active, message, started_at, preset_name, restore_snapshot_json IS NOT NULL AS can_restore FROM campus_emergency_state WHERE id = 1')->fetch_assoc();
    $active = $row && $row['is_active'];
    return [
        'active' => (bool) $active,
        'message' => $row ? (string) $row['message'] : '',
        'startedAt' => $active ? $row['started_at'] : null,
        'presetName' => $active ? $row['preset_name'] : null,
        'canRestore' => $active && $row['can_restore'],
    ];
}

/** Emergency mode never ends by itself; staff who run emergencies are reminded every this many minutes while it is on. */
const EMERGENCY_REMINDER_MINUTES = 60;

/** "45 min", "2 h", "1 h 20 min". */
function emergency_duration_text(int $minutes): string
{
    if ($minutes < 60) return max(1, $minutes) . ' min';
    $hours = intdiv($minutes, 60);
    return $hours . ' h' . ($minutes % 60 ? ' ' . ($minutes % 60) . ' min' : '');
}

/**
 * The reminder due now while emergency mode is on, or null: ['id' => one per emergency and hour, 'minutes' => how
 * long it has been on, 'due' => when this reminder became due]. Dismissing it ("Keep it on") hides it until the next hour.
 */
function emergency_reminder(mysqli $conn): ?array
{
    $emergency = safety_emergency($conn);
    if (!$emergency['active'] || !$emergency['startedAt']) return null;
    $started = strtotime($emergency['startedAt']);
    $minutes = intdiv(max(0, time() - $started), 60);
    $round = intdiv($minutes, EMERGENCY_REMINDER_MINUTES);
    if ($round < 1) return null;
    return ['id' => $started * 100 + min($round, 99), 'minutes' => $minutes, 'due' => date('Y-m-d H:i:s', $started + $round * EMERGENCY_REMINDER_MINUTES * 60)];
}

/**
 * Turns emergency mode on or off. Starting saves the map as it is now (or $before, when a setup
 * was applied first) so ending can put it back. Returns how many users got an in-app alert.
 */
/** $audience: who gets the emergency alert (a custom audience, alert_custom_parse), or null for everyone. The banner always shows to all. */
function safety_set_emergency(mysqli $conn, int $adminId, bool $active, string $message, bool $notify, ?string $presetName = null, ?array $before = null, ?array $audience = null): int
{
    $wasActive = safety_emergency($conn)['active'];
    if ($active && $message === '') $message = 'An emergency is in effect. Follow staff instructions and go to the nearest open assembly point.';
    $isActive = $active ? 1 : 0;
    $restoreJson = $active && !$wasActive ? json_encode($before ?? safety_snapshot($conn), JSON_UNESCAPED_SLASHES) : null;
    $presetName = $presetName === null ? null : mb_substr($presetName, 0, 80);
    // Columns that depend on the old state are assigned before is_active changes.
    $stmt = $conn->prepare('INSERT INTO campus_emergency_state (id, is_active, message, started_at, preset_name, restore_snapshot_json, updated_by_admin_id) VALUES (1, ?, ?, IF(? = 1, NOW(), NULL), ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            started_at = IF(VALUES(is_active) = 1, IF(is_active = 1, started_at, NOW()), NULL),
            restore_snapshot_json = IF(VALUES(is_active) = 1, IF(is_active = 1, restore_snapshot_json, VALUES(restore_snapshot_json)), NULL),
            preset_name = IF(VALUES(is_active) = 1, IF(is_active = 1 AND VALUES(preset_name) IS NULL, preset_name, VALUES(preset_name)), NULL),
            is_active = VALUES(is_active),
            message = IF(VALUES(is_active) = 1, VALUES(message), message),
            updated_by_admin_id = VALUES(updated_by_admin_id)');
    $stmt->bind_param('isissi', $isActive, $message, $isActive, $presetName, $restoreJson, $adminId);
    $stmt->execute();
    $stmt->close();
    if (!$active || $wasActive || !$notify) return 0;
    require_once __DIR__ . '/campus_alerts.php';
    // The pointer to the map is added only when users can be routed somewhere. With every assembly point, shelter
    // and exit closed (a lockdown: stay where you are) it would contradict the message, so the alert is the message alone.
    $body = safety_has_open_safe_place($conn) ? $message . "\n\nOpen the Campus Map to see open assembly points and areas to avoid." : $message;
    $delivery = alert_deliver($conn, $adminId, 'emergency', 'all', $audience ? 'custom' : 'all', 'Emergency mode is on', $body, null, null, 'campus_send_push_many', $audience ?? []);
    return $delivery['app'];
}

/** Whether users' "Route to safety" has somewhere to go: an open assembly point, shelter or exit they can see (as in assets/js/evac-route.js). */
function safety_has_open_safe_place(mysqli $conn): bool
{
    return (bool) $conn->query("SELECT 1 FROM campus_map_markers WHERE is_public = 1 AND status = 'open' AND marker_type IN ('assembly', 'shelter', 'exit') LIMIT 1")->fetch_row();
}

/** The map's emergency state right now: every place's status plus every danger area. */
function safety_snapshot(mysqli $conn): array
{
    $statuses = [];
    foreach ($conn->query('SELECT id, status FROM campus_map_markers ORDER BY id')->fetch_all(MYSQLI_ASSOC) as $row) {
        $statuses[] = ['id' => (int) $row['id'], 'status' => $row['status']];
    }
    $hazards = array_map(static fn(array $hazard): array => ['type' => $hazard['type'], 'name' => $hazard['name'], 'note' => $hazard['note'], 'geometry' => $hazard['geometry']], safety_hazards($conn));
    return ['statuses' => $statuses, 'hazards' => $hazards];
}

/**
 * Puts a saved snapshot on the map: place statuses are set, and the danger areas are replaced.
 * Places added after the snapshot was saved keep their current status.
 */
function safety_apply_snapshot(mysqli $conn, array $snapshot, int $adminId): void
{
    require_once __DIR__ . '/geofence.php';
    db_begin($conn);
    try {
        $update = $conn->prepare('UPDATE campus_map_markers SET status = ?, updated_by_admin_id = ? WHERE id = ? AND status <> ?');
        foreach ($snapshot['statuses'] ?? [] as $entry) {
            $status = (string) ($entry['status'] ?? '');
            $id = (int) ($entry['id'] ?? 0);
            if (!isset(SAFETY_MARKER_STATUSES[$status]) || $id < 1) continue;
            $update->bind_param('siis', $status, $adminId, $id, $status);
            $update->execute();
        }
        $update->close();
        $conn->query('DELETE FROM campus_hazard_zones');
        $insert = $conn->prepare('INSERT INTO campus_hazard_zones (hazard_type, name, note, geometry_geojson, created_by_admin_id) VALUES (?, ?, ?, ?, ?)');
        foreach ($snapshot['hazards'] ?? [] as $hazard) {
            $type = (string) ($hazard['type'] ?? '');
            $name = safety_text($hazard['name'] ?? '', 120);
            $note = mb_substr((string) ($hazard['note'] ?? ''), 0, 500);
            if (!isset(SAFETY_HAZARD_TYPES[$type]) || $name === '' || !geofence_valid_polygon($hazard['geometry'] ?? null)) continue;
            $geometry = json_encode($hazard['geometry'], JSON_UNESCAPED_SLASHES);
            $insert->bind_param('ssssi', $type, $name, $note, $geometry, $adminId);
            $insert->execute();
        }
        $insert->close();
        db_commit($conn);
    } catch (Throwable $error) {
        db_rollback($conn);
        throw $error;
    }
}

/** Saved emergency setups, the default first. */
function safety_presets(mysqli $conn): array
{
    $result = $conn->query('SELECT id, name, message, notify, is_default, snapshot_json, updated_at FROM campus_emergency_presets ORDER BY is_default DESC, name');
    return array_map(static function (array $row): array {
        return [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'message' => (string) $row['message'],
            'notify' => (bool) $row['notify'],
            'isDefault' => (bool) $row['is_default'],
            'snapshot' => json_decode($row['snapshot_json'], true) ?: ['statuses' => [], 'hazards' => []],
            'updatedAt' => $row['updated_at'],
        ];
    }, $result->fetch_all(MYSQLI_ASSOC));
}

function safety_preset(mysqli $conn, int $id): ?array
{
    foreach (safety_presets($conn) as $preset) {
        if ($preset['id'] === $id) return $preset;
    }
    return null;
}

/**
 * Ready-made names and messages offered when saving a setup (each at most 255 characters, the message limit).
 * The message only tells people what to do: the route still follows which places are open, so a Lockdown
 * setup must be saved with every assembly point, shelter and exit closed.
 */
const SAFETY_PRESET_TEMPLATES = [
    'Earthquake' => 'EARTHQUAKE: Drop, cover and hold on. When the shaking stops, leave the building calmly using the stairs. Stay away from walls, glass and power lines. Go to the nearest open assembly point and wait for campus staff. Expect aftershocks.',
    'Fire' => 'FIRE: Fire on campus. Leave the building now by the nearest safe exit. Do not use elevators and do not go back for belongings. Stay low if there is smoke. Go to the nearest open assembly point and wait for campus staff.',
    'Flood' => 'FLOOD: Floodwater on campus. Go to the upper floor of the nearest open shelter. Do not walk or drive through floodwater and stay away from power lines and drainage canals. Avoid the marked danger areas and wait for campus staff.',
    'Typhoon' => 'TYPHOON: Typhoon warning for Ormoc. Stay indoors or go to the nearest open shelter. Keep away from windows, trees and power lines. Do not cross flooded areas. Classes and activities may be suspended; wait for campus staff instructions.',
    'Lockdown' => 'LOCKDOWN: Armed intruder reported on campus. Do NOT go outside or to assembly points. Lock or block the door, turn off lights, silence your phone and stay out of sight. Wait for the all-clear from campus security.',
    'Bomb threat' => 'BOMB THREAT: Leave the building calmly now and go to the nearest open assembly point. Do not touch suspicious items and do not use radios near them. Keep away from parked vehicles. Wait for the all-clear from campus security.',
    'Gas leak' => 'GAS OR CHEMICAL LEAK: Leave the area now and move upwind. Do not switch lights or devices on or off near the leak and do not smoke. Avoid the marked danger area and go to the nearest open assembly point. Wait for campus staff.',
];

/** Escaped inline SVG for a marker type, for server-rendered lists. */
function safety_icon(string $type, string $class = 'safety-icon'): string
{
    $meta = SAFETY_MARKER_TYPES[$type] ?? SAFETY_MARKER_TYPES['hazard'];
    return '<span class="' . e($class) . '" style="--marker:' . e($meta['color']) . '" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="' . e($meta['icon']) . '"/></svg></span>';
}

/** JSON-ready type/status/hazard tables for the map scripts. */
function safety_client_config(): array
{
    return ['types' => SAFETY_MARKER_TYPES, 'statuses' => SAFETY_MARKER_STATUSES, 'hazardTypes' => SAFETY_HAZARD_TYPES, 'templates' => SAFETY_PRESET_TEMPLATES];
}
