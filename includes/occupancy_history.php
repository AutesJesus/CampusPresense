<?php
/**
 * Occupancy history: the heat map's counts saved automatically so staff can look back at any day and hour.
 *
 * Every 15 minutes (every 5 during an emergency) the first request after the slot starts saves one sample
 * (occupancy_history_tick, run at the end of each web request; scripts/occupancy_history.php does the same from
 * a cron job). A sample holds counts only, never who: totals, people per building and on the grounds, and people
 * per ~25 m area square, each split as {"sex|needs": count}. The Area heat's squares can't be worked out again
 * later (a phone's square is overwritten), so these samples are the only record of them.
 *
 * Kept: every sample for OCCUPANCY_HISTORY_DETAIL_DAYS, then the busiest sample of each hour, for
 * OCCUPANCY_HISTORY_KEEP_DAYS in all.
 */

const OCCUPANCY_HISTORY_MINUTES = 15;
const OCCUPANCY_HISTORY_EMERGENCY_MINUTES = 5;
const OCCUPANCY_HISTORY_DETAIL_DAYS = 90;
const OCCUPANCY_HISTORY_KEEP_DAYS = 730;
const OCCUPANCY_HISTORY_EXPORT_DAYS = 31;

/** The slot to save now ([slot start, emergency?]), or null when this slot is already saved. */
function occupancy_history_due(mysqli $conn, ?int $now = null): ?array
{
    $now ??= time();
    $last = (int) (($conn->query("SELECT value FROM system_settings WHERE name = 'occupancy.history_slot'")->fetch_assoc())['value'] ?? 0);
    $short = OCCUPANCY_HISTORY_EMERGENCY_MINUTES * 60;
    if (intdiv($now, $short) * $short <= $last) return null; // nothing new can be due before the next 5 minutes
    $emergency = safety_emergency($conn)['active'];
    // Every 5 minutes during an emergency, or while "Record every 5 minutes" is on for a drill (includes/drill_report.php).
    $fast = $emergency || drill_fast_until($conn) > $now;
    $step = ($fast ? OCCUPANCY_HISTORY_EMERGENCY_MINUTES : OCCUPANCY_HISTORY_MINUTES) * 60;
    $slot = intdiv($now, $step) * $step;
    return $slot > $last ? [$slot, $emergency] : null;
}

/** Takes a slot so only one request saves it. True for the request that got it. */
function occupancy_history_claim(mysqli $conn, int $slot): bool
{
    $value = (string) $slot;
    $stmt = $conn->prepare("INSERT INTO system_settings (name, value) VALUES ('occupancy.history_slot', ?)
        ON DUPLICATE KEY UPDATE value = IF(CAST(value AS UNSIGNED) < CAST(VALUES(value) AS UNSIGNED), VALUES(value), value)");
    $stmt->bind_param('s', $value);
    $stmt->execute();
    $claimed = $stmt->affected_rows > 0;
    $stmt->close();
    return $claimed;
}

/** "sex|needs" for one person of a snapshot (sex: male, female or other; needs comma-separated). */
function occupancy_history_kind(array $person): string
{
    $sex = in_array($person['sex'] ?? null, ['male', 'female'], true) ? $person['sex'] : 'other';
    return $sex . '|' . implode(',', $person['needs'] ?? []);
}

/** A snapshot (occupancy_snapshot with needs) turned into a sample: counts only. */
function occupancy_history_sample(array $snapshot): array
{
    $byBuilding = [];
    $grounds = [];
    foreach ($snapshot['people'] as $person) {
        $kind = occupancy_history_kind($person);
        if ($person['buildingId'] !== null) {
            $byBuilding[$person['buildingId']][$kind] = ($byBuilding[$person['buildingId']][$kind] ?? 0) + 1;
        } else {
            $grounds[$kind] = ($grounds[$kind] ?? 0) + 1;
        }
    }
    return [
        'total' => (int) $snapshot['total'],
        'inBuildings' => (int) $snapshot['inBuildings'],
        'grounds' => (int) $snapshot['grounds'],
        'overCapacity' => (int) $snapshot['overCapacity'],
        'offCampus' => (int) $snapshot['offCampus'],
        'offByRole' => $snapshot['offByRole'],
        'byRole' => $snapshot['byRole'],
        'phones' => (int) $snapshot['phones'],
        'areaMissing' => (int) $snapshot['areaMissing'],
        'buildingMix' => (object) $byBuilding,
        'groundsMix' => (object) $grounds,
        'areaCells' => $snapshot['areaCells'],
    ];
}

/** Saves the counts at $now for the slot starting at $slot. Returns the sample's id, or null if that slot is saved. */
function occupancy_history_record(mysqli $conn, ?int $now = null, ?int $slot = null, bool $emergency = false): ?int
{
    $now ??= time();
    $slot ??= intdiv($now, OCCUPANCY_HISTORY_MINUTES * 60) * OCCUPANCY_HISTORY_MINUTES * 60;
    $snapshot = occupancy_snapshot($conn, occupancy_buildings($conn), $now, true);
    $data = json_encode(occupancy_history_sample($snapshot), JSON_UNESCAPED_UNICODE);
    $slotAt = date('Y-m-d H:i:s', $slot);
    $sampledAt = date('Y-m-d H:i:s', $now);
    $flag = $emergency ? 1 : 0;
    $total = (int) $snapshot['total'];
    $stmt = $conn->prepare('INSERT IGNORE INTO occupancy_history (slot_at, sampled_at, is_emergency, total, data_json) VALUES (?, ?, ?, ?, ?)');
    $stmt->bind_param('ssiis', $slotAt, $sampledAt, $flag, $total, $data);
    $stmt->execute();
    $id = $stmt->affected_rows > 0 ? (int) $conn->insert_id : null;
    $stmt->close();
    return $id;
}

/** Once a day: keep the busiest sample of each hour after the detail period, and drop samples past the keep period. */
function occupancy_history_prune(mysqli $conn, ?int $now = null): void
{
    $now ??= time();
    $today = date('Y-m-d', $now);
    $stmt = $conn->prepare("INSERT INTO system_settings (name, value) VALUES ('occupancy.history_pruned', ?)
        ON DUPLICATE KEY UPDATE value = IF(value < VALUES(value), VALUES(value), value)");
    $stmt->bind_param('s', $today);
    $stmt->execute();
    $due = $stmt->affected_rows > 0;
    $stmt->close();
    if (!$due) return;
    $detailFrom = date('Y-m-d H:i:s', strtotime("-" . OCCUPANCY_HISTORY_DETAIL_DAYS . " days", $now));
    $keepFrom = date('Y-m-d H:i:s', strtotime("-" . OCCUPANCY_HISTORY_KEEP_DAYS . " days", $now));
    $stmt = $conn->prepare('DELETE FROM occupancy_history WHERE slot_at < ?');
    $stmt->bind_param('s', $keepFrom);
    $stmt->execute();
    $stmt->close();
    // In each older hour, every sample except the busiest one (the earliest of equals).
    $stmt = $conn->prepare("DELETE h FROM occupancy_history h
        JOIN occupancy_history k ON k.slot_at >= DATE_FORMAT(h.slot_at, '%Y-%m-%d %H:00:00') AND k.slot_at < DATE_FORMAT(h.slot_at, '%Y-%m-%d %H:00:00') + INTERVAL 1 HOUR
            AND (k.total > h.total OR (k.total = h.total AND k.slot_at < h.slot_at))
        WHERE h.slot_at < ?");
    $stmt->bind_param('s', $detailFrom);
    $stmt->execute();
    $stmt->close();
}

/** Run at the end of a request: saves the current slot if nobody has yet. Never lets a problem reach the visitor. */
function occupancy_history_tick(mysqli $conn, ?int $now = null): ?int
{
    try {
        $due = occupancy_history_due($conn, $now);
        if (!$due || !occupancy_history_claim($conn, $due[0])) return null;
        $id = occupancy_history_record($conn, $now, $due[0], $due[1]);
        occupancy_history_prune($conn, $now);
        return $id;
    } catch (Throwable $error) {
        error_log('Occupancy history: ' . $error->getMessage());
        return null;
    }
}

/** {"female|pwd": 2, "male|": 1} without the needs part, for staff who may not see assistance needs. */
function occupancy_history_hide_needs(array $mix): array
{
    $out = [];
    foreach ($mix as $kind => $count) {
        $sex = explode('|', (string) $kind, 2)[0] . '|';
        $out[$sex] = ($out[$sex] ?? 0) + (int) $count;
    }
    return $out;
}

/** One stored row as the page reads it. */
function occupancy_history_row(array $row, bool $withNeeds): array
{
    $data = json_decode((string) $row['data_json'], true) ?: [];
    $data['buildingMix'] = (array) ($data['buildingMix'] ?? []);
    $data['groundsMix'] = (array) ($data['groundsMix'] ?? []);
    $data['areaCells'] = (array) ($data['areaCells'] ?? []);
    if (!$withNeeds) {
        foreach ($data['buildingMix'] as $id => $mix) $data['buildingMix'][$id] = occupancy_history_hide_needs((array) $mix);
        $data['groundsMix'] = occupancy_history_hide_needs($data['groundsMix']);
        foreach ($data['areaCells'] as $i => $cell) $data['areaCells'][$i][3] = occupancy_history_hide_needs((array) ($cell[3] ?? []));
    }
    $data['buildingMix'] = (object) $data['buildingMix'];
    $data['groundsMix'] = (object) $data['groundsMix'];
    return ['at' => date('c', strtotime($row['slot_at'])), 'sampledAt' => date('c', strtotime($row['sampled_at'])), 'emergency' => (bool) $row['is_emergency']] + $data;
}

/** Every sample saved on a day (Y-m-d), oldest first. */
function occupancy_history_day(mysqli $conn, string $date, bool $withNeeds): array
{
    $from = $date . ' 00:00:00';
    $stmt = $conn->prepare('SELECT slot_at, sampled_at, is_emergency, data_json FROM occupancy_history WHERE slot_at >= ? AND slot_at < ? + INTERVAL 1 DAY ORDER BY slot_at');
    $stmt->bind_param('ss', $from, $from);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return array_map(static fn(array $row): array => occupancy_history_row($row, $withNeeds), $rows);
}

/** The first and last days with samples (Y-m-d), or nulls. */
function occupancy_history_range(mysqli $conn): array
{
    $row = $conn->query('SELECT DATE(MIN(slot_at)) AS first_day, DATE(MAX(slot_at)) AS last_day FROM occupancy_history')->fetch_assoc();
    return ['first' => $row['first_day'] ?? null, 'last' => $row['last_day'] ?? null];
}

/**
 * Hour by hour from $fromDate to $toDate (Y-m-d, inclusive): the average and the busiest count of each building,
 * the grounds and the whole campus. Rows: [hour start, place, average, peak, capacity, samples].
 */
function occupancy_history_hours(mysqli $conn, array $buildings, string $fromDate, string $toDate): array
{
    $from = $fromDate . ' 00:00:00';
    $to = $toDate . ' 00:00:00';
    $stmt = $conn->prepare('SELECT slot_at, total, data_json FROM occupancy_history WHERE slot_at >= ? AND slot_at < ? + INTERVAL 1 DAY ORDER BY slot_at');
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $result = $stmt->get_result();
    $hours = []; // hour => place => [sum, peak, samples]
    $add = static function (array &$hours, string $hour, string $place, int $count): void {
        $cell = $hours[$hour][$place] ?? [0, 0, 0];
        $hours[$hour][$place] = [$cell[0] + $count, max($cell[1], $count), $cell[2] + 1];
    };
    while ($row = $result->fetch_assoc()) {
        $hour = substr($row['slot_at'], 0, 13) . ':00';
        $data = json_decode((string) $row['data_json'], true) ?: [];
        $add($hours, $hour, 'campus', (int) $row['total']);
        $add($hours, $hour, 'grounds', (int) ($data['grounds'] ?? 0));
        foreach ($buildings as $building) {
            $add($hours, $hour, 'b' . $building['id'], (int) array_sum((array) ($data['buildingMix'][$building['id']] ?? [])));
        }
    }
    $stmt->close();
    $places = ['campus' => ['Whole campus', 0], 'grounds' => ['On the grounds', 0]];
    foreach ($buildings as $building) $places['b' . $building['id']] = [$building['name'], (int) $building['capacity']];
    $rows = [];
    foreach ($hours as $hour => $byPlace) {
        foreach ($places as $key => [$name, $capacity]) {
            if (!isset($byPlace[$key])) continue;
            [$sum, $peak, $samples] = $byPlace[$key];
            $rows[] = [$hour, $name, round($sum / $samples, 1), $peak, $capacity, $samples];
        }
    }
    return $rows;
}

/**
 * Days of a month (Y-m) with activity, for the Look back calendar: [Y-m-d => ['peak' => most on campus at one
 * saved time, 'saved' => saved times, 'taps' => gate card taps]]. Days with nothing saved and no taps are left out.
 */
function occupancy_history_month(mysqli $conn, string $month): array
{
    $from = $month . '-01 00:00:00';
    $days = [];
    $stmt = $conn->prepare('SELECT DATE(slot_at) AS day, MAX(total) AS peak, COUNT(*) AS saved FROM occupancy_history WHERE slot_at >= ? AND slot_at < ? + INTERVAL 1 MONTH GROUP BY day');
    $stmt->bind_param('ss', $from, $from);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) $days[$row['day']] = ['peak' => (int) $row['peak'], 'saved' => (int) $row['saved'], 'taps' => 0];
    $stmt = $conn->prepare("SELECT DATE(scanned_at) AS day, COUNT(*) AS taps FROM rfid_scans WHERE source = 'card' AND scanned_at >= ? AND scanned_at < ? + INTERVAL 1 MONTH GROUP BY day");
    $stmt->bind_param('ss', $from, $from);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $days[$row['day']] = ['peak' => $days[$row['day']]['peak'] ?? 0, 'saved' => $days[$row['day']]['saved'] ?? 0, 'taps' => (int) $row['taps']];
    }
    ksort($days);
    return $days;
}

/** A day's gate traffic (card taps, counts only): totals and, per hour, entries and exits. */
function occupancy_day_traffic(mysqli $conn, string $date): array
{
    $from = $date . ' 00:00:00';
    $traffic = ['entries' => 0, 'exits' => 0, 'unknown' => 0, 'flagged' => 0, 'people' => 0, 'hourEntries' => array_fill(0, 24, 0), 'hourExits' => array_fill(0, 24, 0)];
    $stmt = $conn->prepare("SELECT HOUR(scanned_at) AS hour, result, direction, COUNT(*) AS n FROM rfid_scans
        WHERE source = 'card' AND scanned_at >= ? AND scanned_at < ? + INTERVAL 1 DAY GROUP BY hour, result, direction");
    $stmt->bind_param('ss', $from, $from);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $hour = (int) $row['hour'];
        $n = (int) $row['n'];
        if ($row['result'] === 'recognized' && $row['direction'] === 'exit') { $traffic['exits'] += $n; $traffic['hourExits'][$hour] += $n; }
        elseif ($row['result'] === 'recognized') { $traffic['entries'] += $n; $traffic['hourEntries'][$hour] += $n; }
        elseif ($row['result'] === 'flagged') $traffic['flagged'] += $n;
        else $traffic['unknown'] += $n;
    }
    $stmt = $conn->prepare("SELECT COUNT(DISTINCT COALESCE(CONCAT('u', user_id), CONCAT('t', temporary_profile_id))) FROM rfid_scans
        WHERE source = 'card' AND result = 'recognized' AND scanned_at >= ? AND scanned_at < ? + INTERVAL 1 DAY");
    $stmt->bind_param('ss', $from, $from);
    $stmt->execute();
    $traffic['people'] = (int) $stmt->get_result()->fetch_row()[0];
    return $traffic;
}
