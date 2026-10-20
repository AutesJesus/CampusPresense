<?php
/**
 * The custom campus map drawn in Map Studio (admin/secret.php): our own map layer, traced inside the campus fence.
 * One JSON document (custom_map, id 1) holds every layer:
 *   layers[] = { id, name, kind: outdoor|interior, building, floor, minZoom, maxZoom, visible, locked, opacity, features[] }
 *   features[] = { id, type (a CUSTOM_MAP_TYPES key), name, geometry (GeoJSON Point / LineString / Polygon), style? }
 * Interior layers are floors of a building that show only when zoomed in (minZoom), one floor at a time.
 * assets/js/custom-map.js draws it on any Leaflet map; assets/js/map-studio.js edits it.
 */

require_once __DIR__ . '/geofence.php';

const CUSTOM_MAP_MAX_BYTES = 3 * 1024 * 1024;
const CUSTOM_MAP_MAX_LAYERS = 80;
const CUSTOM_MAP_MAX_FEATURES = 6000;
const CUSTOM_MAP_MAX_POINTS = 2000; // per shape
const CUSTOM_MAP_MIN_ZOOM = 14;
const CUSTOM_MAP_MAX_ZOOM = 23;

/**
 * Feature types: geometry (point / line / area), which layers offer them, and their look. The editor, the
 * renderer and the server check all read this list. 'glyph' is a short mark drawn on point markers.
 */
const CUSTOM_MAP_TYPES = [
    // Outdoor areas
    'ground'     => ['label' => 'Campus ground', 'geom' => 'area', 'kind' => 'outdoor', 'fill' => '#eef0e4', 'stroke' => '#c9cdb8', 'weight' => 1, 'fillOpacity' => 1, 'z' => 0],
    'green'      => ['label' => 'Grass / garden', 'geom' => 'area', 'kind' => 'outdoor', 'fill' => '#cfe5c1', 'stroke' => '#a9cd98', 'weight' => 1, 'fillOpacity' => 1, 'z' => 1],
    'field'      => ['label' => 'Sports field', 'geom' => 'area', 'kind' => 'outdoor', 'fill' => '#b9dca6', 'stroke' => '#ffffff', 'weight' => 2, 'fillOpacity' => 1, 'z' => 2],
    'plaza'      => ['label' => 'Plaza / open area', 'geom' => 'area', 'kind' => 'outdoor', 'fill' => '#f0e8da', 'stroke' => '#d8cbb5', 'weight' => 1, 'fillOpacity' => 1, 'z' => 2],
    'parking'    => ['label' => 'Parking', 'geom' => 'area', 'kind' => 'outdoor', 'fill' => '#e4e4ea', 'stroke' => '#c4c4ce', 'weight' => 1, 'fillOpacity' => 1, 'z' => 2],
    'water'      => ['label' => 'Water', 'geom' => 'area', 'kind' => 'outdoor', 'fill' => '#b8d7ef', 'stroke' => '#93bfe0', 'weight' => 1, 'fillOpacity' => 1, 'z' => 2],
    'restricted' => ['label' => 'Restricted area', 'geom' => 'area', 'kind' => 'outdoor', 'fill' => '#f3cfcf', 'stroke' => '#d77a7a', 'weight' => 2, 'dash' => '6 4', 'fillOpacity' => 0.8, 'z' => 3],
    'building'   => ['label' => 'Building', 'geom' => 'area', 'kind' => 'outdoor', 'fill' => '#dccfc2', 'stroke' => '#a38f80', 'weight' => 1.5, 'fillOpacity' => 1, 'z' => 5],
    'covered'    => ['label' => 'Covered walk / shed', 'geom' => 'area', 'kind' => 'outdoor', 'fill' => '#e8ddd0', 'stroke' => '#bfae9c', 'weight' => 1, 'dash' => '3 3', 'fillOpacity' => 1, 'z' => 4],
    // Outdoor lines
    'road'       => ['label' => 'Road', 'geom' => 'line', 'kind' => 'outdoor', 'stroke' => '#fdfcf8', 'casing' => '#cdc6b8', 'weight' => 7, 'z' => 6],
    'walkway'    => ['label' => 'Walkway', 'geom' => 'line', 'kind' => 'outdoor', 'stroke' => '#bba891', 'weight' => 2.5, 'dash' => '5 4', 'z' => 7],
    'fence'      => ['label' => 'Fence / wall', 'geom' => 'line', 'kind' => 'outdoor', 'stroke' => '#7d7068', 'weight' => 2, 'z' => 7],
    // Outdoor points
    'gate'       => ['label' => 'Gate', 'geom' => 'point', 'kind' => 'outdoor', 'fill' => '#b4505a', 'glyph' => 'G', 'z' => 9],
    'entrance'   => ['label' => 'Building entrance', 'geom' => 'point', 'kind' => 'outdoor', 'fill' => '#8a6d5a', 'glyph' => '↧', 'z' => 9],
    'tree'       => ['label' => 'Tree', 'geom' => 'point', 'kind' => 'outdoor', 'fill' => '#5f9b52', 'glyph' => '', 'z' => 8],
    'landmark'   => ['label' => 'Landmark', 'geom' => 'point', 'kind' => 'outdoor', 'fill' => '#3f6fa8', 'glyph' => '★', 'z' => 9],
    // Interior areas
    'room'       => ['label' => 'Room', 'geom' => 'area', 'kind' => 'interior', 'fill' => '#fbf8f2', 'stroke' => '#8d7d70', 'weight' => 1.5, 'fillOpacity' => 1, 'z' => 12],
    'classroom'  => ['label' => 'Classroom', 'geom' => 'area', 'kind' => 'interior', 'fill' => '#f6eedf', 'stroke' => '#8d7d70', 'weight' => 1.5, 'fillOpacity' => 1, 'z' => 12],
    'office'     => ['label' => 'Office', 'geom' => 'area', 'kind' => 'interior', 'fill' => '#ecf0f7', 'stroke' => '#7d8597', 'weight' => 1.5, 'fillOpacity' => 1, 'z' => 12],
    'lab'        => ['label' => 'Laboratory', 'geom' => 'area', 'kind' => 'interior', 'fill' => '#e5f2ec', 'stroke' => '#6f9283', 'weight' => 1.5, 'fillOpacity' => 1, 'z' => 12],
    'restroom'   => ['label' => 'Restroom', 'geom' => 'area', 'kind' => 'interior', 'fill' => '#e3eef7', 'stroke' => '#7e9bb3', 'weight' => 1.5, 'fillOpacity' => 1, 'z' => 12],
    'hallway'    => ['label' => 'Hallway', 'geom' => 'area', 'kind' => 'interior', 'fill' => '#f2efe9', 'stroke' => '#c9c0b4', 'weight' => 1, 'fillOpacity' => 1, 'z' => 11],
    'stairs'     => ['label' => 'Stairs', 'geom' => 'area', 'kind' => 'interior', 'fill' => '#e7e1f1', 'stroke' => '#8f84a8', 'weight' => 1.5, 'fillOpacity' => 1, 'z' => 13],
    'elevator'   => ['label' => 'Elevator', 'geom' => 'area', 'kind' => 'interior', 'fill' => '#dfe6f1', 'stroke' => '#7b8aa6', 'weight' => 1.5, 'fillOpacity' => 1, 'z' => 13],
    'storage'    => ['label' => 'Storage / utility', 'geom' => 'area', 'kind' => 'interior', 'fill' => '#ececec', 'stroke' => '#a3a3a3', 'weight' => 1, 'fillOpacity' => 1, 'z' => 12],
    // Interior lines
    'wall'       => ['label' => 'Wall', 'geom' => 'line', 'kind' => 'interior', 'stroke' => '#5f544d', 'weight' => 3, 'z' => 14],
    // Interior points
    'door'       => ['label' => 'Door', 'geom' => 'point', 'kind' => 'interior', 'fill' => '#8a6d5a', 'glyph' => '▯', 'z' => 15],
    'exit'       => ['label' => 'Emergency exit', 'geom' => 'point', 'kind' => 'interior', 'fill' => '#2f8a57', 'glyph' => 'EX', 'z' => 16],
    'extinguisher' => ['label' => 'Fire extinguisher', 'geom' => 'point', 'kind' => 'interior', 'fill' => '#c8432f', 'glyph' => 'F', 'z' => 16],
    'firstaid'   => ['label' => 'First aid', 'geom' => 'point', 'kind' => 'interior', 'fill' => '#d24b5a', 'glyph' => '+', 'z' => 16],
    // Both
    'label'      => ['label' => 'Text label', 'geom' => 'point', 'kind' => 'any', 'fill' => '#3b3330', 'glyph' => 'T', 'z' => 20],
    'area'       => ['label' => 'Other area', 'geom' => 'area', 'kind' => 'any', 'fill' => '#efe9df', 'stroke' => '#a99a8b', 'weight' => 1, 'fillOpacity' => 0.9, 'z' => 3],
    'line'       => ['label' => 'Other line', 'geom' => 'line', 'kind' => 'any', 'stroke' => '#8a7c70', 'weight' => 2, 'z' => 7],
];

/** An empty map: one outdoor layer to start drawing on. */
function custom_map_blank(): array
{
    return ['layers' => [[
        'id' => 'campus', 'name' => 'Campus grounds', 'kind' => 'outdoor', 'building' => '', 'floor' => 0,
        'minZoom' => 15, 'maxZoom' => CUSTOM_MAP_MAX_ZOOM, 'visible' => true, 'locked' => false, 'opacity' => 1, 'features' => [],
    ]]];
}

/** ['doc' => map, 'version' => n, 'updatedAt' => time or null, 'updatedBy' => username or null]. */
function custom_map_load(mysqli $conn): array
{
    $row = $conn->query('SELECT m.doc_json, m.version, m.updated_at, a.username FROM custom_map m LEFT JOIN admins a ON a.id = m.updated_by_admin_id WHERE m.id = 1')->fetch_assoc();
    $doc = $row ? json_decode((string) $row['doc_json'], true) : null;
    return [
        'doc' => is_array($doc) && isset($doc['layers']) ? $doc : custom_map_blank(),
        'version' => (int) ($row['version'] ?? 0),
        'updatedAt' => $row['updated_at'] ?? null,
        'updatedBy' => $row['username'] ?? null,
    ];
}

/** A clean "#rrggbb", or null. */
function custom_map_color($value): ?string
{
    return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtolower($value) : null;
}

/** A clean position [lng, lat] near $bounds (the fence with a margin), or null. */
function custom_map_position($point, ?array $bounds): ?array
{
    if (!is_array($point) || count($point) < 2 || !is_numeric($point[0] ?? null) || !is_numeric($point[1] ?? null)) return null;
    $lng = round((float) $point[0], 8);
    $lat = round((float) $point[1], 8);
    if (abs($lat) > 90 || abs($lng) > 180) return null;
    if ($bounds && ($lat < $bounds[0] || $lat > $bounds[2] || $lng < $bounds[1] || $lng > $bounds[3])) return null;
    return [$lng, $lat];
}

/** A clean GeoJSON geometry of the kind $geom (point / line / area), or null. */
function custom_map_geometry($geometry, string $geom, ?array $bounds): ?array
{
    if (!is_array($geometry)) return null;
    $type = $geometry['type'] ?? '';
    $coordinates = $geometry['coordinates'] ?? null;
    if ($geom === 'point') {
        $point = $type === 'Point' ? custom_map_position($coordinates, $bounds) : null;
        return $point ? ['type' => 'Point', 'coordinates' => $point] : null;
    }
    $line = $geom === 'line' ? ($type === 'LineString' ? $coordinates : null) : ($type === 'Polygon' && is_array($coordinates) && count($coordinates) === 1 ? $coordinates[0] : null);
    if (!is_array($line) || count($line) > CUSTOM_MAP_MAX_POINTS) return null;
    $points = [];
    foreach ($line as $point) {
        $clean = custom_map_position($point, $bounds);
        if ($clean === null) return null;
        $points[] = $clean;
    }
    if ($geom === 'line') return count($points) >= 2 ? ['type' => 'LineString', 'coordinates' => $points] : null;
    if (count($points) >= 3 && $points[0] !== $points[count($points) - 1]) $points[] = $points[0];
    return count($points) >= 4 ? ['type' => 'Polygon', 'coordinates' => [$points]] : null;
}

/** Fence bounds widened by about 1 km: [south, west, north, east], or null without a fence. */
function custom_map_bounds(mysqli $conn): ?array
{
    $ring = campus_fence_ring($conn);
    if (!$ring) return null;
    $lats = array_map(static fn($p) => (float) $p[1], $ring);
    $lngs = array_map(static fn($p) => (float) $p[0], $ring);
    return [min($lats) - 0.01, min($lngs) - 0.01, max($lats) + 0.01, max($lngs) + 0.01];
}

/**
 * Checks a map sent by the editor. Returns [clean map, null] or [null, message].
 * Unknown fields are dropped; every value is limited to what the editor can make.
 */
function custom_map_clean($doc, ?array $bounds): array
{
    if (!is_array($doc) || !is_array($doc['layers'] ?? null)) return [null, 'The map could not be read.'];
    if (count($doc['layers']) > CUSTOM_MAP_MAX_LAYERS) return [null, 'A map can have up to ' . CUSTOM_MAP_MAX_LAYERS . ' layers.'];
    $layers = [];
    $layerIds = [];
    $featureCount = 0;
    foreach ($doc['layers'] as $layer) {
        if (!is_array($layer)) return [null, 'A layer could not be read.'];
        $id = (string) ($layer['id'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id) || isset($layerIds[$id])) return [null, 'Each layer needs its own ID.'];
        $layerIds[$id] = true;
        $kind = ($layer['kind'] ?? '') === 'interior' ? 'interior' : 'outdoor';
        $minZoom = max(CUSTOM_MAP_MIN_ZOOM, min(CUSTOM_MAP_MAX_ZOOM, (int) ($layer['minZoom'] ?? CUSTOM_MAP_MIN_ZOOM)));
        $maxZoom = max($minZoom, min(CUSTOM_MAP_MAX_ZOOM, (int) ($layer['maxZoom'] ?? CUSTOM_MAP_MAX_ZOOM)));
        $features = [];
        $featureIds = [];
        foreach ((array) ($layer['features'] ?? []) as $feature) {
            if (++$featureCount > CUSTOM_MAP_MAX_FEATURES) return [null, 'A map can have up to ' . number_format(CUSTOM_MAP_MAX_FEATURES) . ' shapes.'];
            $type = is_array($feature) ? (string) ($feature['type'] ?? '') : '';
            $preset = CUSTOM_MAP_TYPES[$type] ?? null;
            if (!$preset) return [null, 'A shape has an unknown type.'];
            $featureId = (string) ($feature['id'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $featureId) || isset($featureIds[$featureId])) return [null, 'Each shape needs its own ID.'];
            $featureIds[$featureId] = true;
            $geometry = custom_map_geometry($feature['geometry'] ?? null, $preset['geom'], $bounds);
            if (!$geometry) return [null, 'A shape in "' . mb_substr((string) ($layer['name'] ?? 'a layer'), 0, 60) . '" is broken or too far from campus.'];
            $clean = ['id' => $featureId, 'type' => $type, 'name' => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($feature['name'] ?? ''))), 0, 80), 'geometry' => $geometry];
            $style = [];
            foreach (['fill', 'stroke'] as $key) if ($color = custom_map_color($feature['style'][$key] ?? null)) $style[$key] = $color;
            if (isset($feature['style']['opacity']) && is_numeric($feature['style']['opacity'])) $style['opacity'] = round(max(0.05, min(1, (float) $feature['style']['opacity'])), 2);
            if ($style) $clean['style'] = $style;
            $features[] = $clean;
        }
        $layers[] = [
            'id' => $id,
            'name' => mb_substr(trim((string) ($layer['name'] ?? '')), 0, 60) ?: 'Layer',
            'kind' => $kind,
            'building' => $kind === 'interior' ? mb_substr(trim((string) ($layer['building'] ?? '')), 0, 60) : '',
            'floor' => $kind === 'interior' ? max(-5, min(60, (int) ($layer['floor'] ?? 1))) : 0,
            'minZoom' => $minZoom,
            'maxZoom' => $maxZoom,
            'visible' => (bool) ($layer['visible'] ?? true),
            'locked' => (bool) ($layer['locked'] ?? false),
            'opacity' => round(max(0.1, min(1, is_numeric($layer['opacity'] ?? null) ? (float) $layer['opacity'] : 1)), 2),
            'features' => $features,
        ];
    }
    return [['layers' => $layers], null];
}

/**
 * Saves the map if nobody saved a newer one since $baseVersion. Returns [new version, null] or [null, message].
 */
function custom_map_save(mysqli $conn, array $doc, int $baseVersion, int $adminId): array
{
    $json = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || strlen($json) > CUSTOM_MAP_MAX_BYTES) return [null, 'The map is too large to save (over ' . (CUSTOM_MAP_MAX_BYTES / 1024 / 1024) . ' MB).'];
    $next = $baseVersion + 1;
    // Only replaces the version the editor started from, so two people saving at once can't overwrite each other.
    if ($baseVersion === 0) {
        $stmt = $conn->prepare('INSERT IGNORE INTO custom_map (id, doc_json, version, updated_by_admin_id) VALUES (1, ?, ?, ?)');
        $stmt->bind_param('sii', $json, $next, $adminId);
    } else {
        $stmt = $conn->prepare('UPDATE custom_map SET doc_json = ?, version = ?, updated_by_admin_id = ? WHERE id = 1 AND version = ?');
        $stmt->bind_param('siii', $json, $next, $adminId, $baseVersion);
    }
    $stmt->execute();
    $saved = $stmt->affected_rows === 1;
    $stmt->close();
    return $saved ? [$next, null] : [null, 'Someone saved this map after you opened it. Reload to get their changes, then make yours again.'];
}
