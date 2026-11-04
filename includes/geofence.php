<?php
// Campus geofence helpers. GeoJSON order is [longitude, latitude].

function geofence_valid_point($point): bool
{
    return is_array($point) && count($point) >= 2 && is_numeric($point[0]) && is_numeric($point[1])
        && is_finite((float) $point[0]) && is_finite((float) $point[1])
        && (float) $point[0] >= -180 && (float) $point[0] <= 180 && (float) $point[1] >= -90 && (float) $point[1] <= 90;
}

/** A closed polygon ring with 3–500 distinct corners. */
function geofence_valid_polygon($geometry): bool
{
    if (!is_array($geometry) || ($geometry['type'] ?? '') !== 'Polygon') return false;
    $ring = $geometry['coordinates'][0] ?? null;
    if (!is_array($ring) || count($ring) < 4 || count($ring) > 501) return false;
    foreach ($ring as $point) {
        if (!geofence_valid_point($point)) return false;
    }
    $first = $ring[0];
    $last = $ring[count($ring) - 1];
    return (float) $first[0] === (float) $last[0] && (float) $first[1] === (float) $last[1];
}

function geofence_valid_linestring($geometry): bool
{
    if (!is_array($geometry) || ($geometry['type'] ?? '') !== 'LineString') return false;
    $points = $geometry['coordinates'] ?? null;
    if (!is_array($points) || count($points) < 2 || count($points) > 1000) return false;
    foreach ($points as $point) {
        if (!geofence_valid_point($point)) return false;
    }
    return true;
}

/** A short fingerprint of a saved fence (its GeoJSON), to tell whether data was made for the current fence. */
function geofence_fingerprint(?string $geojson): string
{
    $geometry = $geojson ? json_decode($geojson, true) : null;
    return $geometry ? substr(md5(json_encode($geometry)), 0, 16) : '';
}

/** Ray-casting test: is (lat, lng) inside the polygon ring? */
function geofence_point_in_ring(float $lat, float $lng, array $ring): bool
{
    $inside = false;
    $count = count($ring);
    for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
        [$xi, $yi] = [(float) $ring[$i][0], (float) $ring[$i][1]];
        [$xj, $yj] = [(float) $ring[$j][0], (float) $ring[$j][1]];
        if ((($yi > $lat) !== ($yj > $lat)) && $lng < ($xj - $xi) * ($lat - $yi) / ($yj - $yi) + $xi) {
            $inside = !$inside;
        }
    }
    return $inside;
}

/** The saved campus fence ring, or null when no fence is set. */
function campus_fence_ring(mysqli $conn): ?array
{
    $row = $conn->query('SELECT boundary_geojson FROM campus_geofences WHERE id = 1 LIMIT 1')->fetch_assoc();
    $fence = $row && $row['boundary_geojson'] ? json_decode($row['boundary_geojson'], true) : null;
    return geofence_valid_polygon($fence) ? $fence['coordinates'][0] : null;
}

/**
 * Whether a location is inside the campus geofence. Returns null when no fence is configured,
 * so callers can tell "outside" apart from "unknown".
 */
function point_in_campus_fence(mysqli $conn, float $lat, float $lng): ?bool
{
    $ring = campus_fence_ring($conn);
    return $ring === null ? null : geofence_point_in_ring($lat, $lng, $ring);
}
