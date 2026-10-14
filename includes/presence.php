<?php
/**
 * Anonymous "on campus now" counts from the phone app (opt-in).
 * - A signed-in person turns it on in the app; the app gets a signed token (presence_issue_token) that holds a
 *   random device ID, not the account. Nothing links the token to a person on the server.
 * - While the phone is inside the campus fence, the app sends "still here" about once a minute
 *   (presence_ping). The server keeps only a daily-changing fingerprint of the device and when it was last
 *   heard; a phone counts as on campus for PRESENCE_WINDOW_MINUTES after its last ping.
 * - No location, name or account is ever sent or stored. Staff see totals only.
 * The campus_presence table is created in db.php.
 */
const PRESENCE_WINDOW_MINUTES = 3;
const PRESENCE_TOKEN_DAYS = 30;
const PRESENCE_MIN_SECONDS = 40; // pings closer together than this are ignored

/** The server's private key for signing tokens (made once, kept in storage/, never shown). */
function presence_key(): string
{
    static $key = null;
    if ($key !== null) return $key;
    $file = __DIR__ . '/../storage/presence.key';
    if (!is_file($file)) {
        @file_put_contents($file, bin2hex(random_bytes(32)), LOCK_EX);
        @chmod($file, 0600);
    }
    $key = is_file($file) ? trim((string) file_get_contents($file)) : '';
    if ($key === '') $key = hash('sha256', (getenv('CAMPUSPRESENSE_DB_PASSWORD') ?: '') . __DIR__); // read-only disk fallback
    return $key;
}

/** A token for one device: "<device id>.<expires>.<signature>". Pass the old device ID to renew it. */
function presence_issue_token(?string $deviceId = null): array
{
    $deviceId = $deviceId !== null && preg_match('/^[a-f0-9]{32}$/', $deviceId) ? $deviceId : bin2hex(random_bytes(16));
    $expires = time() + PRESENCE_TOKEN_DAYS * 86400;
    $payload = $deviceId . '.' . $expires;
    return ['token' => $payload . '.' . hash_hmac('sha256', $payload, presence_key()), 'expires' => $expires, 'device' => $deviceId];
}

/** The device ID inside a valid, unexpired token, or null. */
function presence_token_device(string $token): ?string
{
    if (!preg_match('/^([a-f0-9]{32})\.(\d{9,11})\.([a-f0-9]{64})$/', $token, $m)) return null;
    if (!hash_equals(hash_hmac('sha256', $m[1] . '.' . $m[2], presence_key()), $m[3])) return null;
    if ((int) $m[2] < time()) return null;
    return $m[1];
}

/** Today's fingerprint for a device: changes every day, so days can't be linked together. */
function presence_device_day(string $deviceId, ?string $day = null): string
{
    return hash_hmac('sha256', $deviceId . '|' . ($day ?? date('Y-m-d')), presence_key());
}

/**
 * Records a ping. $inside false means the phone left campus (it stops counting at once).
 * Returns 'ok', 'left', 'ignored' (too soon after the last one) or 'invalid'.
 */
function presence_ping(mysqli $conn, string $token, bool $inside): string
{
    $deviceId = presence_token_device($token);
    if ($deviceId === null) return 'invalid';
    $key = presence_device_day($deviceId);
    if (!$inside) {
        $stmt = $conn->prepare('DELETE FROM campus_presence WHERE device_day = ?');
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $stmt->close();
        return 'left';
    }
    $stmt = $conn->prepare('SELECT TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS age FROM campus_presence WHERE device_day = ?');
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($row && (int) $row['age'] < PRESENCE_MIN_SECONDS) return 'ignored';
    $stmt = $conn->prepare('INSERT INTO campus_presence (device_day, last_seen) VALUES (?, NOW()) ON DUPLICATE KEY UPDATE last_seen = NOW()');
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $stmt->close();
    if (random_int(1, 50) === 1) $conn->query('DELETE FROM campus_presence WHERE last_seen < NOW() - INTERVAL 1 DAY');
    return 'ok';
}

/** Phones heard on campus in the last few minutes (opt-in app users; a total, never a list). */
function presence_count(mysqli $conn): int
{
    return (int) $conn->query('SELECT COUNT(*) AS n FROM campus_presence WHERE last_seen >= NOW() - INTERVAL ' . PRESENCE_WINDOW_MINUTES . ' MINUTE')->fetch_assoc()['n'];
}

/** The campus fence as rings of [lat, lng] for the app's inside/outside check. */
function presence_fence(mysqli $conn): array
{
    $row = $conn->query('SELECT boundary_geojson FROM campus_geofences WHERE id = 1 LIMIT 1')->fetch_assoc();
    $geo = $row && !empty($row['boundary_geojson']) ? json_decode($row['boundary_geojson'], true) : null;
    $polygons = !$geo ? [] : (($geo['type'] ?? '') === 'MultiPolygon' ? $geo['coordinates'] : (($geo['type'] ?? '') === 'Polygon' ? [$geo['coordinates']] : []));
    $rings = [];
    foreach ($polygons as $polygon) {
        if (!empty($polygon[0])) $rings[] = array_map(static fn($point) => [round((float) $point[1], 7), round((float) $point[0], 7)], $polygon[0]);
    }
    return $rings;
}
