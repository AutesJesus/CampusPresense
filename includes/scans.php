<?php
/**
 * Recording a gate scan: the one place that decides recognized / unrecognized / flagged and entry / exit.
 * Used by the RFID Scanner page (live taps) and by the offline scanner when its saved taps sync.
 */

/** How far back an offline tap may be synced, and how far ahead of the server clock one may claim to be. */
const SCAN_SYNC_MAX_AGE_DAYS = 30;
const SCAN_SYNC_FUTURE_SECONDS = 300;
/**
 * Cooldown: the same card again within this many seconds is not saved again (no extra entry / exit, no repeat alert).
 * Raised from 5 s to 60 s on Dec 3, 2026: the pilot still stored 26 repeat taps 6-10 s apart (people tapping again to be sure).
 */
const SCAN_REPEAT_COOLDOWN_SECONDS = 60;
/** An entry with no exit counts as inside for this long (as OCCUPANCY_WINDOW_HOURS and ALERT_PRESENCE_HOURS). After it,
 * the entry has expired: the person forgot to tap out, so their next tap in auto mode is an entry again, not an exit. */
const SCAN_ENTRY_EXPIRES_HOURS = 16;

/**
 * The direction of a tap at $scannedAt after the person's last recognized tap $last (['direction', 'scanned_at'] or null):
 * the opposite of it, but an entry that has expired (no exit tapped within SCAN_ENTRY_EXPIRES_HOURS) is followed by an entry.
 */
function scan_direction_after(?array $last, string $scannedAt): string
{
    if (($last['direction'] ?? '') !== 'entry') return 'entry';
    return strtotime($scannedAt) - strtotime((string) $last['scanned_at']) > SCAN_ENTRY_EXPIRES_HOURS * 3600 ? 'entry' : 'exit';
}

/**
 * Scan History: an entry ($row: id, scanned_at, scan_user_id, rfid_number) whose person did not tap out within
 * SCAN_ENTRY_EXPIRES_HOURS, so it expired ("No exit recorded"). False while the entry is still within that time.
 */
function scan_entry_expired(mysqli $conn, array $row): bool
{
    if (time() - strtotime((string) $row['scanned_at']) <= SCAN_ENTRY_EXPIRES_HOURS * 3600) return false;
    $userId = (int) ($row['scan_user_id'] ?? 0);
    $who = $userId ? 'user_id = ?' : 'user_id IS NULL AND rfid_number = ?';
    $stmt = $conn->prepare("SELECT direction, scanned_at FROM rfid_scans WHERE {$who} AND result = 'recognized'
        AND (scanned_at > ? OR (scanned_at = ? AND id > ?)) ORDER BY scanned_at, id LIMIT 1");
    $key = $userId ? (string) $userId : (string) $row['rfid_number'];
    $id = (int) $row['id'];
    $stmt->bind_param('sssi', $key, $row['scanned_at'], $row['scanned_at'], $id);
    $stmt->execute();
    $next = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return !$next || $next['direction'] !== 'exit' || strtotime($next['scanned_at']) - strtotime((string) $row['scanned_at']) > SCAN_ENTRY_EXPIRES_HOURS * 3600;
}

/**
 * Records one tap and returns what happened:
 * ['id', 'result' => recognized|unrecognized|flagged, 'direction' => entry|exit, 'user' => matched account row or null,
 *  'missing' => lost-ID report row or null, 'duration_ms' => save time (live taps only), 'duplicate' => already synced,
 *  'repeat' => seconds since the same card's last tap when inside the cooldown (nothing new saved), else null].
 * $options: 'scanned_at' (Y-m-d H:i:s, app time zone; default now) for taps made earlier offline,
 *           'client_uuid' so a tap sent twice is saved once, 'started' (hrtime) to time the save,
 *           'from_device' => true for taps synced from a device's queue (then 'device_save_ms' is how long
 *           saving it on the device took; the server time goes to sync_server_ms, not the live save time).
 * In auto mode the direction is the opposite of the person's last recognized tap before this one, except that an entry
 * older than SCAN_ENTRY_EXPIRES_HOURS (no exit was tapped) is followed by an entry.
 */
function scan_record(mysqli $conn, int $adminId, string $rfidNumber, string $directionMode, string $direction, string $readerLocation, array $options = []): array
{
    $clientUuid = $options['client_uuid'] ?? null;
    $scannedAt = $options['scanned_at'] ?? date('Y-m-d H:i:s');
    $started = $options['started'] ?? null;
    if ($clientUuid !== null) {
        $existing = $conn->prepare('SELECT id, result, direction, user_id, temporary_profile_id, rfid_number FROM rfid_scans WHERE client_uuid = ? LIMIT 1');
        $existing->bind_param('s', $clientUuid);
        $existing->execute();
        $row = $existing->get_result()->fetch_assoc();
        $existing->close();
        if ($row) {
            $temporaryRow = $row['temporary_profile_id'] ? temporary_card_profile($conn, $row['rfid_number']) : null;
            return ['id' => (int) $row['id'], 'result' => $row['result'], 'direction' => $row['direction'] ?: $direction,
                'user' => $row['user_id'] ? scan_user_row($conn, (int) $row['user_id']) : ($temporaryRow ? temporary_scan_identity($temporaryRow) : null), 'missing' => null, 'duration_ms' => null, 'duplicate' => true, 'repeat' => null];
        }
    }

    $missingLookup = $conn->prepare("SELECT r.id, r.card_disabled, u.id AS user_id, u.username, u.first_name, u.last_name, u.department_course, u.profile_picture, u.email, u.receive_email_notifications FROM security_reports r LEFT JOIN users u ON u.id = r.user_id WHERE r.rfid_number = ? AND r.report_type = 'lost_id' ORDER BY r.created_at DESC, r.id DESC LIMIT 1");
    $missingLookup->bind_param('s', $rfidNumber);
    $missingLookup->execute();
    $missing = $missingLookup->get_result()->fetch_assoc() ?: null;
    $missingLookup->close();

    // Cooldown: a card tapped again moments later (a double tap, or held on the reader) answers with its last tap.
    $cooldown = SCAN_REPEAT_COOLDOWN_SECONDS;
    $recent = $conn->prepare("SELECT id, result, direction, user_id, temporary_profile_id, TIMESTAMPDIFF(SECOND, scanned_at, ?) AS age FROM rfid_scans
        WHERE rfid_number = ? AND source = 'card' AND scanned_at BETWEEN ? - INTERVAL ? SECOND AND ? ORDER BY scanned_at DESC, id DESC LIMIT 1");
    $recent->bind_param('sssis', $scannedAt, $rfidNumber, $scannedAt, $cooldown, $scannedAt);
    $recent->execute();
    $row = $recent->get_result()->fetch_assoc();
    $recent->close();
    if ($row) {
        $temporaryRow = $row['temporary_profile_id'] ? temporary_card_profile($conn, $rfidNumber) : null;
        return ['id' => (int) $row['id'], 'result' => $row['result'], 'direction' => $row['direction'] ?: $direction,
            'user' => $row['user_id'] ? scan_user_row($conn, (int) $row['user_id']) : ($temporaryRow ? temporary_scan_identity($temporaryRow) : null),
            'missing' => $row['result'] === 'flagged' ? $missing : null, 'duration_ms' => null, 'duplicate' => true, 'repeat' => max(0, (int) $row['age'])];
    }

    $nextDirection = static function (?int $userId) use ($conn, $scannedAt, $rfidNumber): string {
        if (!$userId) return 'entry';
        $last = $conn->prepare("SELECT direction, scanned_at FROM rfid_scans WHERE (user_id = ? OR (rfid_number = ? AND temporary_profile_id IS NOT NULL)) AND result = 'recognized' AND direction IN ('entry', 'exit') AND scanned_at <= ? ORDER BY scanned_at DESC, id DESC LIMIT 1");
        $last->bind_param('iss', $userId, $rfidNumber, $scannedAt);
        $last->execute();
        $row = $last->get_result()->fetch_assoc();
        $last->close();
        return scan_direction_after($row, $scannedAt);
    };

    $user = null;
    $temporary = null;
    if ($missing && !empty($missing['card_disabled'])) {
        $result = 'flagged';
        if (empty($missing['user_id'])) {
            $temporary = temporary_card_profile($conn, $rfidNumber);
            if ($temporary) $missing = array_merge($missing, array_diff_key(temporary_scan_identity($temporary), ['id' => true]));
        }
        if ($directionMode === 'auto') $direction = $nextDirection(isset($missing['user_id']) ? (int) $missing['user_id'] : null);
    } else {
        $missing = null;
        $lookup = $conn->prepare('SELECT id, username, id_number, first_name, last_name, department_course, profile_picture FROM users WHERE rfid_number = ? AND deleted_at IS NULL AND is_banned = 0 LIMIT 1');
        $lookup->bind_param('s', $rfidNumber);
        $lookup->execute();
        $user = $lookup->get_result()->fetch_assoc() ?: null;
        $lookup->close();
        $result = $user ? 'recognized' : 'unrecognized';
        if ($user && $directionMode === 'auto') $direction = $nextDirection((int) $user['id']);
        if (!$user) {
            // A banned account must never regain recognized access via a temporary identity.
            $reserved = $conn->prepare('SELECT id FROM users WHERE rfid_number = ? AND deleted_at IS NULL LIMIT 1');
            $reserved->bind_param('s', $rfidNumber);
            $reserved->execute();
            if (!$reserved->get_result()->fetch_assoc()) $temporary = temporary_card_profile($conn, $rfidNumber);
            if ($temporary) {
                $result = 'recognized';
                if ($directionMode === 'auto') {
                    $last = $conn->prepare("SELECT direction, scanned_at FROM rfid_scans WHERE rfid_number = ? AND result = 'recognized' AND scanned_at <= ? ORDER BY scanned_at DESC, id DESC LIMIT 1");
                    $last->bind_param('ss', $rfidNumber, $scannedAt);
                    $last->execute();
                    $direction = scan_direction_after($last->get_result()->fetch_assoc(), $scannedAt);
                }
            }
        }
    }

    // Only recognized taps keep a direction (as before); the others are recorded for review.
    $userId = $user ? (int) $user['id'] : null;
    $savedDirection = $result === 'recognized' ? $direction : null;
    $fromDevice = !empty($options['from_device']);
    $syncedAt = $fromDevice ? date('Y-m-d H:i:s') : null;
    $deviceSaveMs = $fromDevice && isset($options['device_save_ms']) ? (float) $options['device_save_ms'] : null;
    $insert = $conn->prepare('INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_by_admin_id, scanned_at, client_uuid, synced_at, device_save_ms) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $insert->bind_param('issssisssd', $userId, $rfidNumber, $result, $savedDirection, $readerLocation, $adminId, $scannedAt, $clientUuid, $syncedAt, $deviceSaveMs);
    $insert->execute();
    $scanId = (int) $conn->insert_id;
    $insert->close();
    if ($temporary) {
        $attach = $conn->prepare('UPDATE rfid_scans SET temporary_profile_id = ? WHERE id = ?');
        $attach->bind_param('ii', $temporary['id'], $scanId);
        $attach->execute();
        if ($result === 'recognized') $user = temporary_scan_identity($temporary);
    }

    $durationMs = null;
    if ($started !== null) {
        $durationMs = (hrtime(true) - $started) / 1_000_000;
        $timing = $conn->prepare('UPDATE rfid_scans SET ' . ($fromDevice ? 'sync_server_ms' : 'processing_duration_ms') . ' = ? WHERE id = ?');
        $timing->bind_param('di', $durationMs, $scanId);
        $timing->execute();
        $timing->close();
    }

    if ($result === 'flagged') {
        $when = date('M j, Y g:i A', strtotime($scannedAt));
        if (!empty($missing['user_id'])) {
            notify_user($conn, (int) $missing['user_id'], 'security', 'danger', 'Your missing ID was scanned', 'The card you reported missing was scanned at ' . $readerLocation . ' (' . $when . '). Campus security recorded it for review. If you found your ID, update its status in your profile.', 'settings.php#missing-id-settings');
        }
        if (!empty($missing['receive_email_notifications']) && !empty($missing['email'])) {
            campus_send_email($missing['email'], 'Security alert: missing ID scan detected', 'A scan of an RFID number you reported missing was detected at ' . $scannedAt . ' (' . $readerLocation . '). Campus security has recorded it for review. If you have recovered your ID, update its status in your account settings.');
        }
    }
    return ['id' => $scanId, 'result' => $result, 'direction' => $direction, 'user' => $user, 'missing' => $missing, 'duration_ms' => $durationMs, 'duplicate' => false, 'repeat' => null];
}

function scan_user_row(mysqli $conn, int $userId): ?array
{
    $stmt = $conn->prepare('SELECT id, username, id_number, first_name, last_name, department_course, profile_picture FROM users WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

/**
 * Turns an offline tap's time (ISO 8601 with its offset, e.g. 2026-10-12T08:01:05+08:00) into app time,
 * or null when it can't be right: unreadable, in the future, or older than SCAN_SYNC_MAX_AGE_DAYS.
 */
function scan_sync_time(string $iso): ?string
{
    try {
        $time = new DateTimeImmutable($iso);
    } catch (Exception) {
        return null;
    }
    $unix = $time->getTimestamp();
    if ($unix > time() + SCAN_SYNC_FUTURE_SECONDS || $unix < time() - SCAN_SYNC_MAX_AGE_DAYS * 86400) return null;
    return date('Y-m-d H:i:s', min($unix, time()));
}
