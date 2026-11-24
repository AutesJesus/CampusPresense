<?php
// Analytics for the admin dashboard (shared by admin/dashboard.php and admin/dashboard_live.php).

require_once __DIR__ . '/campus_alerts.php';

/** Repeated taps closer together than this (same card, same direction, same gate) count as one. */
const DASHBOARD_REPEAT_SECONDS = 120;
/** In the live feed, repeated taps within this window are folded into one row with a count. */
const DASHBOARD_FEED_GROUP_SECONDS = 300;

/**
 * The live activity feed: the latest scans, with bursts of repeated taps folded into one row.
 * Returns up to $limit rows ready for display.
 */
function dashboard_feed(mysqli $conn, int $limit = 6): array
{
    $result = $conn->query("SELECT s.rfid_number, s.result, s.direction, s.scanned_at, s.reader_location, u.id AS user_id, u.first_name, u.last_name, u.profile_picture,
            tp.id AS temp_id, tp.full_name AS temp_name, tp.profile_picture AS temp_picture,
            a.username AS scanned_by, TIMESTAMPDIFF(SECOND, s.scanned_at, NOW()) AS seconds_ago
        FROM rfid_scans s LEFT JOIN users u ON u.id = s.user_id
            LEFT JOIN temporary_rfid_profiles tp ON tp.id = s.temporary_profile_id
            LEFT JOIN admins a ON a.id = s.scanned_by_admin_id
        WHERE s.source = 'card'
        ORDER BY s.scanned_at DESC, s.id DESC LIMIT " . max(1, $limit * 8));
    $rows = [];
    while ($scan = $result->fetch_assoc()) {
        $kind = $scan['result'] !== 'recognized' ? ($scan['result'] === 'flagged' ? 'flagged' : 'unknown') : (($scan['direction'] ?? 'entry') === 'exit' ? 'exit' : 'entry');
        $reader = $scan['reader_location'] ?: 'Main Gate';
        $previous = $rows ? $rows[count($rows) - 1] : null;
        // Newest first: fold this (older) scan into the row above when it is the same tap repeated.
        if ($previous && $previous['card'] === $scan['rfid_number'] && $previous['kind'] === $kind && $previous['reader'] === $reader
            && (int) $scan['seconds_ago'] - $previous['oldest_seconds'] <= DASHBOARD_FEED_GROUP_SECONDS) {
            $rows[count($rows) - 1]['count']++;
            $rows[count($rows) - 1]['oldest_seconds'] = (int) $scan['seconds_ago'];
            continue;
        }
        if (count($rows) === $limit) break;
        $registeredName = trim(($scan['first_name'] ?? '') . ' ' . ($scan['last_name'] ?? ''));
        $temporaryName = trim((string) ($scan['temp_name'] ?? ''));
        // A temporary user's tap shows their name, not "Unknown card".
        if ($scan['result'] === 'flagged') $name = 'Card reported missing';
        elseif ($registeredName !== '') $name = $registeredName;
        elseif ($temporaryName !== '') $name = $temporaryName;
        else $name = 'Unknown card';
        $temporaryWords = $temporaryName !== '' ? preg_split('/\s+/', $temporaryName) : [];
        $temporaryInitials = $temporaryWords ? strtoupper(mb_substr($temporaryWords[0], 0, 1) . (count($temporaryWords) > 1 ? mb_substr((string) end($temporaryWords), 0, 1) : '')) : '';
        $photo = '';
        if ($scan['result'] === 'recognized') {
            if ($scan['user_id'] && $scan['profile_picture']) $photo = '../' . $scan['profile_picture'];
            elseif ($temporaryName !== '' && $scan['temp_picture']) $photo = '../' . $scan['temp_picture'];
        }
        $rows[] = [
            'kind' => $kind,
            'card' => $scan['rfid_number'],
            'reader' => $reader,
            'user_id' => $scan['user_id'] ? (int) $scan['user_id'] : null,
            'user_name' => $name,
            'initials' => $scan['user_id'] ? user_initials($scan) : ($scan['result'] === 'recognized' ? $temporaryInitials : ''),
            'picture' => $photo,
            'scanned_by' => $scan['scanned_by'] ?: '',
            'ago' => time_ago($scan['scanned_at'], (int) $scan['seconds_ago']),
            'scanned_iso' => date('c', strtotime($scan['scanned_at'])),
            'scanned_label' => date('M j · g:i A', strtotime($scan['scanned_at'])),
            'count' => 1,
            'oldest_seconds' => (int) $scan['seconds_ago'],
        ];
    }
    return $rows;
}

/**
 * How many people were on campus at the end of each hour today (same rule as "On campus now":
 * their latest recognized scan is an entry from the last 16 hours). Returns [hour => count]
 * from 6 AM to the current hour, plus the peak.
 */
function dashboard_occupancy_today(mysqli $conn): array
{
    $hours = (int) ALERT_PRESENCE_HOURS;
    $result = $conn->query("SELECT user_id, direction, UNIX_TIMESTAMP(scanned_at) AS ts FROM rfid_scans
        WHERE result = 'recognized' AND user_id IS NOT NULL AND scanned_at >= CURDATE() - INTERVAL {$hours} HOUR ORDER BY scanned_at, id");
    $scans = $result->fetch_all(MYSQLI_ASSOC);
    $midnight = strtotime('today');
    $nowHour = (int) date('G');
    $series = [];
    $last = []; // user id => [direction, timestamp]
    $index = 0;
    for ($hour = 6; $hour <= max(6, $nowHour); $hour++) {
        $boundary = min(time(), $midnight + ($hour + 1) * 3600);
        while ($index < count($scans) && (int) $scans[$index]['ts'] <= $boundary) {
            $last[(int) $scans[$index]['user_id']] = [$scans[$index]['direction'] ?? 'entry', (int) $scans[$index]['ts']];
            $index++;
        }
        $series[$hour] = count(array_filter($last, static fn($state) => $state[0] !== 'exit' && $boundary - $state[1] <= $hours * 3600));
        if ($hour >= 23) break;
    }
    $peak = $series ? max($series) : 0;
    return ['series' => $series, 'peak' => $peak, 'peakHour' => $peak ? array_search($peak, $series, true) : null];
}

/**
 * Behaviour in a period: average stay, turnout, missing exit scans and repeat taps.
 */
function dashboard_insights(mysqli $conn, string $from, string $to): array
{
    $stmt = $conn->prepare("SELECT user_id, rfid_number, direction, reader_location, UNIX_TIMESTAMP(scanned_at) AS ts, DATE(scanned_at) AS day FROM rfid_scans
        WHERE result = 'recognized' AND user_id IS NOT NULL AND scanned_at >= ? AND scanned_at < ? ORDER BY user_id, scanned_at, id");
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $scans = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $today = date('Y-m-d');
    $visits = [];   // "user|day" => ['open' => ts|null, 'minutes' => int, 'last' => direction]
    $repeatTaps = 0;
    $previous = null;
    $visitors = [];
    foreach ($scans as $scan) {
        $direction = ($scan['direction'] ?? 'entry') === 'exit' ? 'exit' : 'entry';
        $ts = (int) $scan['ts'];
        // A repeat tap: same person, same direction, same gate, moments after the previous one.
        if ($previous && $previous['user_id'] === $scan['user_id'] && $previous['direction'] === $direction
            && $previous['reader'] === $scan['reader_location'] && $ts - $previous['ts'] <= DASHBOARD_REPEAT_SECONDS) {
            $repeatTaps++;
            $previous['ts'] = $ts;
            continue;
        }
        $previous = ['user_id' => $scan['user_id'], 'direction' => $direction, 'reader' => $scan['reader_location'], 'ts' => $ts];
        $key = $scan['user_id'] . '|' . $scan['day'];
        $visits[$key] ??= ['open' => null, 'minutes' => 0, 'last' => null, 'day' => $scan['day'], 'paired' => false];
        if ($direction === 'entry') {
            $visits[$key]['open'] ??= $ts;
            $visitors[$scan['user_id']] = true;
        } elseif ($visits[$key]['open'] !== null) {
            $visits[$key]['minutes'] += intdiv($ts - $visits[$key]['open'], 60);
            $visits[$key]['open'] = null;
            $visits[$key]['paired'] = true;
        }
        $visits[$key]['last'] = $direction;
    }
    $paired = array_filter($visits, static fn($v) => $v['paired']);
    $missingExit = count(array_filter($visits, static fn($v) => $v['day'] !== $today && $v['last'] === 'entry'));
    $entryVisits = count(array_filter($visits, static fn($v) => $v['last'] !== null && ($v['paired'] || $v['last'] === 'entry')));
    $activeUsers = (int) $conn->query('SELECT COUNT(*) AS total FROM users WHERE deleted_at IS NULL AND is_banned = 0')->fetch_assoc()['total'];
    return [
        'avgStayMinutes' => $paired ? (int) round(array_sum(array_column($paired, 'minutes')) / count($paired)) : null,
        'visits' => count($visits),
        'turnout' => $activeUsers ? (int) round(count($visitors) / $activeUsers * 100) : 0,
        'visitors' => count($visitors),
        'activeUsers' => $activeUsers,
        'missingExit' => $missingExit,
        'missingExitShare' => $entryVisits ? (int) round($missingExit / $entryVisits * 100) : 0,
        'repeatTaps' => $repeatTaps,
        'totalTaps' => count($scans),
    ];
}

/** Scans per gate in a period, with the entry/exit split. */
function dashboard_gates(mysqli $conn, string $from, string $to, int $limit = 6): array
{
    $stmt = $conn->prepare("SELECT COALESCE(NULLIF(reader_location, ''), 'Main Gate') AS gate, COUNT(*) AS total,
            COALESCE(SUM(result = 'recognized' AND direction = 'entry'), 0) AS entries, COALESCE(SUM(result = 'recognized' AND direction = 'exit'), 0) AS exits,
            COALESCE(SUM(result <> 'recognized'), 0) AS alerts
        FROM rfid_scans WHERE source = 'card' AND scanned_at >= ? AND scanned_at < ? GROUP BY gate ORDER BY total DESC, gate LIMIT ?");
    $stmt->bind_param('ssi', $from, $to, $limit);
    $stmt->execute();
    $rows = array_map(static fn($row) => ['gate' => $row['gate'], 'total' => (int) $row['total'], 'entries' => (int) $row['entries'], 'exits' => (int) $row['exits'], 'alerts' => (int) $row['alerts']],
        $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
    $stmt->close();
    return $rows;
}

function dashboard_minutes(int $minutes): string
{
    $hours = intdiv($minutes, 60);
    return $hours ? $hours . 'h' . ($minutes % 60 ? ' ' . ($minutes % 60) . 'm' : '') : $minutes . 'm';
}
