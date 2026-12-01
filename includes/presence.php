<?php
/**
 * Anonymous "on campus now" counts from the phone app (opt-in).
 * - A signed-in person turns it on in the app; the app gets a signed token (presence_issue_token) that holds a
 *   random device ID, not the account. Nothing links the token to a person on the server.
 * - While the phone is inside the campus fence, the app sends "still here" about once a minute
 *   (presence_ping). The server keeps only a daily-changing fingerprint of the device and when it was last
 *   heard; a phone counts as on campus for PRESENCE_WINDOW_MINUTES after its last ping.
 * - No location, name or account is ever sent or stored. Staff see totals only.
 * Linked to the account (opt-in, users.presence_linked_at): when someone turns the switch on in app 1.7+, the token
 * also names their account, and each ping keeps whether they are inside or outside the fence and since when
 * (user_geo_events, never a location). That counts as a gate scan for "on campus now": the newer of the last scan
 * and the phone's side wins, so a missed exit scan, or walking in without scanning, is still counted right.
 * The campus_presence and user_geo_events tables are created in db.php.
 */
const PRESENCE_GEO_KEEP_DAYS = 2;
const PRESENCE_TAP_GRACE_SECONDS = 120; // after a card tap, ignore a phone reading that says the opposite for this long
const PRESENCE_FLIP_SECONDS = 300; // a phone side change that reverses within this long is a GPS blip: both are forgotten
// Buffer zone: a band outside the fence, the fence pushed out this far with the same corners (assets/js/fence-buffer.js).
// Inside the fence counts as inside; a phone in the band can't tell, so its last side is kept. Stops GPS drift near the
// fence flipping people in and out. Sent to the app; drawn in Map Manager only (users never see it).
const PRESENCE_FENCE_BUFFER_METRES = 20;
const PRESENCE_WINDOW_MINUTES = 3;
const PRESENCE_TOKEN_DAYS = 30;
const PRESENCE_MIN_SECONDS = 40; // pings closer together than this are ignored
// Readings saved on the phone while it had no data are sent later with when they happened (at=unix seconds):
// accepted up to this old, so an exit made offline is logged at the real time, not when the phone got signal again.
const PRESENCE_READING_MAX_AGE = 86400;
// Safety net: "on campus" that rests only on the phone (no card tap since) lasts this long after the phone last
// checked in. The app checks in every minute while inside, so silence this long means the phone or the person left
// (a "left" that never arrived, an app stopped by Android). Card taps still count for ALERT_PRESENCE_HOURS.
const PRESENCE_PHONE_FRESH_HOURS = 2;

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

/**
 * A token for one device: "<device id>.<expires>.<signature>", or "<device id>.u<user id>.<expires>.<signature>"
 * when it is linked to an account. Pass the old device ID to renew it.
 */
function presence_issue_token(?string $deviceId = null, ?int $userId = null): array
{
    $deviceId = $deviceId !== null && preg_match('/^[a-f0-9]{32}$/', $deviceId) ? $deviceId : bin2hex(random_bytes(16));
    $expires = time() + PRESENCE_TOKEN_DAYS * 86400;
    $payload = $deviceId . ($userId ? '.u' . $userId : '') . '.' . $expires;
    return ['token' => $payload . '.' . hash_hmac('sha256', $payload, presence_key()), 'expires' => $expires, 'device' => $deviceId];
}

/** ['device' => id, 'user' => account id or null] from a valid, unexpired token, or null. */
function presence_token_parse(string $token): ?array
{
    if (!preg_match('/^([a-f0-9]{32})(?:\.u(\d{1,10}))?\.(\d{9,11})\.([a-f0-9]{64})$/', $token, $m)) return null;
    $payload = substr($token, 0, -65);
    if (!hash_equals(hash_hmac('sha256', $payload, presence_key()), $m[4])) return null;
    if ((int) $m[3] < time()) return null;
    return ['device' => $m[1], 'user' => $m[2] !== '' ? (int) $m[2] : null, 'expires' => (int) $m[3]];
}

/** The device ID inside a valid, unexpired token, or null. */
function presence_token_device(string $token): ?string
{
    return presence_token_parse($token)['device'] ?? null;
}

/**
 * When a phone reading happened, from the app's at=<unix seconds>: now when it isn't given; a time a little ahead (the
 * phone's clock) counts as now; false when it is older than PRESENCE_READING_MAX_AGE or not a number (then it is ignored).
 */
function presence_reading_time($raw): int|false
{
    if ($raw === null || $raw === '') return time();
    if (!is_numeric($raw)) return false;
    $at = (int) $raw;
    if ($at > time()) return time();
    return $at >= time() - PRESENCE_READING_MAX_AGE ? $at : false;
}

/**
 * Keeps which side of the fence a linked account's phone is on: a new row only when the side changes (then returns true).
 * $at: when the phone saw it (unix seconds, default now), for readings sent late after being offline. A late reading
 * older than something already known (a newer reading or a card tap) is ignored.
 */
function presence_geo_record(mysqli $conn, int $userId, bool $inside, ?int $at = null): bool
{
    $at ??= time();
    // Right after a card tap the person is still passing the gate, which sits on the fence: a phone reading that
    // says the opposite of the tap is ignored for a few minutes. A reading from before the last tap is out of date.
    $stmt = $conn->prepare("SELECT direction, TIMESTAMPDIFF(SECOND, scanned_at, FROM_UNIXTIME(?)) AS age FROM rfid_scans
        WHERE user_id = ? AND source = 'card' AND result = 'recognized' AND direction IN ('entry', 'exit') ORDER BY scanned_at DESC, id DESC LIMIT 1");
    $stmt->bind_param('ii', $at, $userId);
    $stmt->execute();
    $tap = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($tap && (int) $tap['age'] < 0) return false;
    if ($tap && (int) $tap['age'] < PRESENCE_TAP_GRACE_SECONDS && ($tap['direction'] === 'entry') !== $inside) return false;

    // scan_newer: a card tap since this stretch began. Then the phone's reading starts a new stretch, so it is newer
    // than the tap (scanned in, then the phone says outside again = outside). Phone-logged rows don't count here.
    $stmt = $conn->prepare("SELECT g.id, g.inside, g.started_at, TIMESTAMPDIFF(SECOND, g.started_at, FROM_UNIXTIME(?)) AS age,
            COALESCE((SELECT MAX(s.scanned_at) FROM rfid_scans s WHERE s.user_id = g.user_id AND s.result = 'recognized' AND s.source = 'card') > g.started_at, 0) AS scan_newer
        FROM user_geo_events g WHERE g.user_id = ? ORDER BY g.started_at DESC, g.id DESC LIMIT 2");
    $stmt->bind_param('ii', $at, $userId);
    $stmt->execute();
    [$latest, $before] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC) + [null, null];
    $stmt->close();
    if ($latest && (int) $latest['age'] < 0) return false; // a late reading from before the latest one: already superseded
    $same = $latest && (bool) $latest['inside'] === $inside && !(int) $latest['scan_newer'];
    // A flip that flips back within PRESENCE_FLIP_SECONDS (GPS jumping across the fence, or readings arriving
    // together) was never real: forget that stretch and the entry / exit it logged, and carry on the one before.
    if (!$same && $latest && $before && !(int) $latest['scan_newer'] && (int) $latest['age'] < PRESENCE_FLIP_SECONDS
        && (bool) $before['inside'] === $inside && !(int) $before['scan_newer']) {
        $stmt = $conn->prepare("DELETE FROM rfid_scans WHERE user_id = ? AND source = 'phone' AND scanned_at >= ?");
        $stmt->bind_param('is', $userId, $latest['started_at']);
        $stmt->execute();
        $stmt->close();
        $stmt = $conn->prepare('DELETE FROM user_geo_events WHERE id = ?');
        $stmt->bind_param('i', $latest['id']);
        $stmt->execute();
        $stmt->close();
        $stmt = $conn->prepare('UPDATE user_geo_events SET last_seen_at = GREATEST(last_seen_at, FROM_UNIXTIME(?)) WHERE id = ?');
        $stmt->bind_param('ii', $at, $before['id']);
        $stmt->execute();
        $stmt->close();
        return false;
    }
    if ($same) {
        $stmt = $conn->prepare('UPDATE user_geo_events SET last_seen_at = GREATEST(last_seen_at, FROM_UNIXTIME(?)) WHERE id = ?');
        $stmt->bind_param('ii', $at, $latest['id']);
    } else {
        $flag = (int) $inside;
        $stmt = $conn->prepare('INSERT INTO user_geo_events (user_id, inside, started_at, last_seen_at) VALUES (?, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?))');
        $stmt->bind_param('iiii', $userId, $flag, $at, $at);
    }
    $stmt->execute();
    $stmt->close();
    // An entry / exit goes in the scan log only when the phone saw itself cross: a change from its own previous reading.
    // The first reading (a new account, signing in again, or "Count me on campus" turned back on) only sets the status:
    // the phone doesn't know when the person arrived or left, so it mustn't log one at sign-in time.
    if (!$same && $latest !== null) presence_log_side($conn, $userId, $inside, $at);
    if (random_int(1, 50) === 1) $conn->query('DELETE FROM user_geo_events WHERE last_seen_at < NOW() - INTERVAL ' . PRESENCE_GEO_KEEP_DAYS . ' DAY');
    return !$same;
}

/**
 * Writes what the phone saw into the scan log when it differs from the last recorded direction: an exit
 * "Last seen outside (phone)" after an entry tap with no exit tap, or an entry "Last seen inside (phone)" after an exit
 * (or for someone who never tapped). So a scanner on Auto reads the next tap the right way round (single scanner),
 * attendance has the time they left, and admins see why. Marked source = 'phone': not counted as gate traffic.
 */
function presence_log_side(mysqli $conn, int $userId, bool $inside, ?int $at = null): void
{
    $stmt = $conn->prepare("SELECT direction FROM rfid_scans WHERE user_id = ? AND result = 'recognized' AND direction IN ('entry', 'exit') ORDER BY scanned_at DESC, id DESC LIMIT 1");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $last = $stmt->get_result()->fetch_assoc()['direction'] ?? null;
    $stmt->close();
    $direction = $inside ? 'entry' : 'exit';
    if ($last === $direction || (!$inside && $last === null)) return; // already that way (or outside with nothing to close)
    $reader = $inside ? 'Last seen inside (phone)' : 'Last seen outside (phone)';
    $stmt = $conn->prepare("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at, source)
        SELECT u.id, COALESCE(u.rfid_number, ''), 'recognized', ?, ?, FROM_UNIXTIME(?), 'phone' FROM users u WHERE u.id = ?");
    $at ??= time();
    $stmt->bind_param('ssii', $direction, $reader, $at, $userId);
    $stmt->execute();
    $stmt->close();
}

// ---------- where on campus (Occupancy): building and ~25 m square, worked out on the phone ----------
const PRESENCE_CELL_METRES = 25;
const PRESENCE_AREA_MINUTES = 30; // an area older than this isn't shown
const PRESENCE_AREA_MAX_ACCURACY = 30; // metres: a rougher reading doesn't move someone to another square or building

/** The campus grid the phone uses for its ~25 m square: [lat0, lng0, dLat, dLng] from the fence's south-west corner, or null. */
function presence_grid(mysqli $conn): ?array
{
    $rings = presence_fence($conn);
    if (!$rings) return null;
    $lats = array_merge(...array_map(static fn($ring) => array_column($ring, 0), $rings));
    $lngs = array_merge(...array_map(static fn($ring) => array_column($ring, 1), $rings));
    $lat0 = min($lats);
    return [round($lat0, 7), round(min($lngs), 7), PRESENCE_CELL_METRES / 110574, PRESENCE_CELL_METRES / (111320 * cos(deg2rad($lat0)))];
}

/** The mapped Occupancy buildings as [{id, ring: [[lat, lng], …]}], for the phone to tell which one it is in. */
function presence_buildings_for_phone(mysqli $conn): array
{
    $out = [];
    foreach (occupancy_buildings($conn) as $building) {
        $ring = $building['polygon']['coordinates'][0] ?? null;
        if (is_array($ring)) $out[] = ['id' => $building['id'], 'ring' => array_map(static fn($p) => [round((float) $p[1], 7), round((float) $p[0], 7)], $ring)];
    }
    return $out;
}

/** The middle of a grid square "i:j" as [lat, lng], or null for a bad id. */
function presence_cell_centre(?array $grid, string $cell): ?array
{
    if (!$grid || !preg_match('/^(-?\d{1,4}):(-?\d{1,4})$/', $cell, $m)) return null;
    return [round($grid[0] + ((int) $m[1] + 0.5) * $grid[2], 7), round($grid[1] + ((int) $m[2] + 0.5) * $grid[3], 7)];
}

/** A building id that exists, or null. */
function presence_valid_building(mysqli $conn, ?int $building): ?int
{
    if (!$building || $building < 1) return null;
    $stmt = $conn->prepare('SELECT id FROM campus_buildings WHERE id = ?');
    $stmt->bind_param('i', $building);
    $stmt->execute();
    $found = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    return $found ? $building : null;
}

/** A grid square "i:j" near campus, or null (anything else, like coordinates, is refused). */
function presence_valid_cell(?string $cell): ?string
{
    if ($cell === null || !preg_match('/^(-?\d{1,3}):(-?\d{1,3})$/', $cell, $m) || abs((int) $m[1]) > 400 || abs((int) $m[2]) > 400) return null;
    return (int) $m[1] . ':' . (int) $m[2];
}

/** Keeps where on campus the phone is (latest only), or clears it (null building and cell). */
function presence_area_record(mysqli $conn, int $userId, ?int $buildingId, ?string $cell): void
{
    if ($cell === null && $buildingId === null) {
        $stmt = $conn->prepare('UPDATE users SET presence_building_id = NULL, presence_cell = NULL, presence_area_at = NULL, presence_area_pending = NULL WHERE id = ?');
        $stmt->bind_param('i', $userId);
    } else {
        $stmt = $conn->prepare('UPDATE users SET presence_building_id = ?, presence_cell = ?, presence_area_at = NOW(), presence_area_pending = NULL WHERE id = ?');
        $stmt->bind_param('isi', $buildingId, $cell, $userId);
    }
    $stmt->execute();
    $stmt->close();
    if (random_int(1, 50) === 1) $conn->query('UPDATE users SET presence_building_id = NULL, presence_cell = NULL, presence_area_at = NULL WHERE presence_area_at < NOW() - INTERVAL 2 HOUR');
}

/**
 * A live "where on campus" reading (building and ~25 m square), steadied against GPS jitter: phones jump 5-30 m even
 * standing still, which would hop people between squares and in and out of buildings. The kept area only changes when
 * the reading is accurate enough (PRESENCE_AREA_MAX_ACCURACY, when the phone says) and the next reading agrees; until
 * then the kept one stays (and stays fresh). With no fresh area yet, the first reading is kept straight away.
 * Null building and cell clears it (leaving campus still clears at once).
 */
function presence_area_update(mysqli $conn, int $userId, ?int $buildingId, ?string $cell, ?int $accuracy = null): void
{
    if ($buildingId === null && $cell === null) {
        presence_area_record($conn, $userId, null, null);
        return;
    }
    $minutes = (int) PRESENCE_AREA_MINUTES;
    $stmt = $conn->prepare("SELECT presence_building_id, presence_cell, presence_area_pending, presence_area_at >= NOW() - INTERVAL {$minutes} MINUTE AS fresh FROM users WHERE id = ?");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $now = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $key = ($buildingId ?? '') . '|' . ($cell ?? '');
    if (!$now || !$now['fresh'] || ($now['presence_building_id'] === null && $now['presence_cell'] === null)) {
        presence_area_record($conn, $userId, $buildingId, $cell);
        return;
    }
    $kept = ($now['presence_building_id'] ?? '') . '|' . ($now['presence_cell'] ?? '');
    $rough = $accuracy !== null && $accuracy > PRESENCE_AREA_MAX_ACCURACY;
    if ($key !== $kept && !$rough && $now['presence_area_pending'] === $key) {
        presence_area_record($conn, $userId, $buildingId, $cell); // the second reading in a row there: move
        return;
    }
    // Same place (forget any half-seen move), a rough reading (keep what was half-seen), or a first sighting (remember it).
    $pending = $key === $kept ? null : ($rough ? $now['presence_area_pending'] : $key);
    $stmt = $conn->prepare('UPDATE users SET presence_area_at = NOW(), presence_area_pending = ? WHERE id = ?');
    $stmt->bind_param('si', $pending, $userId);
    $stmt->execute();
    $stmt->close();
}

/** Turns the account link off and forgets every inside / outside record for that person. */
function presence_unlink(mysqli $conn, int $userId): void
{
    foreach (['DELETE FROM user_geo_events WHERE user_id = ?', 'UPDATE users SET presence_linked_at = NULL, presence_building_id = NULL, presence_cell = NULL, presence_area_at = NULL WHERE id = ?'] as $sql) {
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    }
}

/** Today's fingerprint for a device: changes every day, so days can't be linked together. */
function presence_device_day(string $deviceId, ?string $day = null): string
{
    return hash_hmac('sha256', $deviceId . '|' . ($day ?? date('Y-m-d')), presence_key());
}

/**
 * Records a ping. $inside false means the phone stopped counting. $why says why (app 1.7+): 'left' (it is outside
 * the fence), 'lost' (no fresh location, e.g. deep inside a building) or 'off' (the switch was turned off).
 * Only 'left' marks a linked account as outside; 'off' forgets the link.
 * Returns 'ok', 'left', 'ignored' (too soon after the last one) or 'invalid'.
 */
function presence_ping(mysqli $conn, string $token, bool $inside, string $why = '', ?int $building = null, ?string $cell = null, ?int $at = null, ?int $accuracy = null): string
{
    $parsed = presence_token_parse($token);
    if ($parsed === null) return 'invalid';
    $at ??= time();
    // A reading sent late (saved while offline): its side is logged at its own time; it says nothing about now.
    $late = $at < time() - PRESENCE_WINDOW_MINUTES * 60;
    $deviceId = $parsed['device'];
    if ($parsed['user'] !== null) {
        // A linked token works only for the link it was made for: not after signing out of the app or a newer link.
        $issuedAt = date('Y-m-d H:i:s', $parsed['expires'] - PRESENCE_TOKEN_DAYS * 86400 + 60);
        $stmt = $conn->prepare('SELECT 1 FROM users WHERE id = ? AND deleted_at IS NULL AND presence_linked_at IS NOT NULL AND presence_linked_at <= ?');
        $stmt->bind_param('is', $parsed['user'], $issuedAt);
        $stmt->execute();
        $linked = (bool) $stmt->get_result()->fetch_row();
        $stmt->close();
        if (!$linked) return 'invalid';
        if ($why === 'off') {
            presence_unlink($conn, $parsed['user']);
        } elseif ($inside || $why === 'left') {
            presence_geo_record($conn, $parsed['user'], $inside, $at);
            // App 1.10+: where on campus (building / ~25 m square), worked out on the phone; leaving clears it.
            if ($late) { /* where on campus is only kept for live readings */ }
            elseif (!$inside) presence_area_record($conn, $parsed['user'], null, null);
            elseif ($building !== null || $cell !== null) presence_area_update($conn, $parsed['user'], presence_valid_building($conn, $building), presence_valid_cell($cell), $accuracy);
        }
    }
    if ($late) return 'logged'; // the anonymous "on campus now" count only takes live readings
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
