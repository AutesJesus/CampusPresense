<?php
/**
 * Drill report (admin/drill_report.php): how an emergency or drill went, from data already saved. Counts only, never who.
 * - When: a past emergency (started / ended in the audit log), or any time window (a drill run without emergency mode).
 * - Buildings: Occupancy history samples (includes/occupancy_history.php): how many were inside at the start, how long
 *   each building took to empty, the most people on the grounds (assembly), and who was still inside at the end.
 * - Alerts: campus alerts sent in the window, how many they reached and how many opened them (counts only).
 * "Record every 5 minutes" saves Occupancy samples every 5 minutes for a while without emergency mode, so a quiet drill
 * gets the same detail as an emergency (occupancy_history_due reads DRILL_FAST_SETTING).
 */

const DRILL_FAST_SETTING = 'occupancy.fast_until';
const DRILL_FAST_MINUTES = 180;

/** Until when Occupancy saves every 5 minutes (unix time), or 0. */
function drill_fast_until(mysqli $conn): int
{
    $row = $conn->query("SELECT value FROM system_settings WHERE name = '" . DRILL_FAST_SETTING . "'")->fetch_assoc();
    return (int) ($row['value'] ?? 0);
}

/** Turns "Record every 5 minutes" on for $minutes, or off with 0. */
function drill_set_fast(mysqli $conn, int $minutes): void
{
    $until = $minutes > 0 ? (string) (time() + $minutes * 60) : '0';
    $name = DRILL_FAST_SETTING;
    $stmt = $conn->prepare('INSERT INTO system_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
    $stmt->bind_param('ss', $name, $until);
    $stmt->execute();
    $stmt->close();
}

/** Past emergencies, newest first: [['start' => unix, 'end' => unix|null]] from the audit log. */
function drill_emergencies(mysqli $conn, int $limit = 30): array
{
    $rows = $conn->query("SELECT action, UNIX_TIMESTAMP(created_at) AS at FROM admin_audit_logs
        WHERE action IN ('campus_emergency_started', 'campus_emergency_ended') ORDER BY created_at, id")->fetch_all(MYSQLI_ASSOC);
    $list = [];
    $open = null;
    foreach ($rows as $row) {
        if ($row['action'] === 'campus_emergency_started') {
            if ($open !== null) $list[] = ['start' => $open, 'end' => (int) $row['at']]; // started again without an end
            $open = (int) $row['at'];
        } elseif ($open !== null) {
            $list[] = ['start' => $open, 'end' => (int) $row['at']];
            $open = null;
        }
    }
    if ($open !== null) $list[] = ['start' => $open, 'end' => null];
    return array_slice(array_reverse($list), 0, $limit);
}

/** Saves a hand headcount: $counted people at $place ('campus', 'grounds' or 'b:<id>') at $at (unix). */
function drill_headcount_add(mysqli $conn, int $at, string $place, int $counted, ?int $adminId): void
{
    $when = date('Y-m-d H:i:s', $at);
    $stmt = $conn->prepare('INSERT INTO drill_headcounts (counted_at, place, counted, admin_id) VALUES (?, ?, ?, ?)');
    $stmt->bind_param('ssii', $when, $place, $counted, $adminId);
    $stmt->execute();
    $stmt->close();
}

function drill_headcount_delete(mysqli $conn, int $id): void
{
    $stmt = $conn->prepare('DELETE FROM drill_headcounts WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();
}

/**
 * Hand headcounts in the window next to the system's count from the nearest saved sample (within 10 minutes).
 * Returns ['rows' => [...], 'summary' => compared, exact matches, average error, accuracy %] .
 */
function drill_headcount_compare(mysqli $conn, array $timeline, array $names, string $lo, string $hi): array
{
    $stmt = $conn->prepare('SELECT id, counted_at, place, counted FROM drill_headcounts WHERE counted_at >= ? AND counted_at <= ? ORDER BY counted_at, id');
    $stmt->bind_param('ss', $lo, $hi);
    $stmt->execute();
    $counts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $rows = [];
    foreach ($counts as $count) {
        $at = strtotime($count['counted_at']);
        $near = null;
        foreach ($timeline as $point) if (abs($point['t'] - $at) <= 600 && ($near === null || abs($point['t'] - $at) < abs($near['t'] - $at))) $near = $point;
        $place = (string) $count['place'];
        if ($place === 'campus') { $label = 'Whole campus'; $system = $near['total'] ?? null; }
        elseif ($place === 'grounds') { $label = 'Grounds (assembly area)'; $system = $near['grounds'] ?? null; }
        else { $id = (int) substr($place, 2); $label = $names[$id] ?? 'A building'; $system = $near ? (int) ($near['buildings'][$id] ?? 0) : null; }
        $rows[] = ['id' => (int) $count['id'], 'at' => $at, 'place' => $label, 'counted' => (int) $count['counted'],
            'system' => $system, 'systemAt' => $near['t'] ?? null, 'diff' => $system !== null ? $system - (int) $count['counted'] : null];
    }
    $compared = array_values(array_filter($rows, static fn($r) => $r['diff'] !== null));
    $errors = array_map(static fn($r) => abs($r['diff']), $compared);
    $people = array_sum(array_column($compared, 'counted'));
    return ['rows' => $rows, 'summary' => [
        'compared' => count($compared),
        'exact' => count(array_filter($errors, static fn($e) => $e === 0)),
        'mae' => $compared ? round(array_sum($errors) / count($compared), 2) : null,
        'accuracy' => $people > 0 ? max(0, round((1 - array_sum($errors) / $people) * 100, 1)) : null,
    ]];
}

/** People per building in a saved sample: [building id => count]. */
function drill_building_counts(array $sample): array
{
    $counts = [];
    foreach ((array) ($sample['buildingMix'] ?? []) as $id => $mix) $counts[(int) $id] = array_sum((array) $mix);
    return $counts;
}

/**
 * The report for $from–$to (unix). Samples a little before and after are included, for the starting point and the
 * timeline. Returns the timeline, the summary, buildings and alerts.
 */
function drill_report(mysqli $conn, array $buildings, int $from, int $to): array
{
    $lo = date('Y-m-d H:i:s', $from - 20 * 60);
    $hi = date('Y-m-d H:i:s', $to + 20 * 60);
    $stmt = $conn->prepare('SELECT slot_at, sampled_at, is_emergency, data_json FROM occupancy_history WHERE slot_at >= ? AND slot_at <= ? ORDER BY slot_at');
    $stmt->bind_param('ss', $lo, $hi);
    $stmt->execute();
    $samples = array_map(static fn(array $row): array => occupancy_history_row($row, false), $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
    $stmt->close();

    $timeline = [];
    foreach ($samples as $sample) {
        $timeline[] = ['t' => strtotime($sample['at']), 'total' => (int) $sample['total'], 'inBuildings' => (int) $sample['inBuildings'],
            'grounds' => (int) $sample['grounds'], 'buildings' => drill_building_counts($sample)];
    }
    $before = array_values(array_filter($timeline, static fn($p) => $p['t'] <= $from));
    $during = array_values(array_filter($timeline, static fn($p) => $p['t'] >= $from && $p['t'] <= $to));
    $start = $before ? end($before) : ($during[0] ?? null);
    $last = $during ? end($during) : $start;
    $gaps = [];
    for ($i = 1; $i < count($timeline); $i++) $gaps[] = $timeline[$i]['t'] - $timeline[$i - 1]['t'];
    sort($gaps);
    $every = $gaps ? (int) round($gaps[intdiv(count($gaps), 2)] / 60) : null; // typical minutes between samples

    // Buildings: who was in each at the start, and the first sample after the start with nobody left.
    $names = array_column($buildings, 'name', 'id');
    $rows = [];
    foreach (($start['buildings'] ?? []) as $id => $count) {
        if ($count <= 0) continue;
        $clearedAt = null;
        foreach ($during as $point) if ($point['t'] > $from && (int) ($point['buildings'][$id] ?? 0) === 0) { $clearedAt = $point['t']; break; }
        $rows[] = ['name' => $names[$id] ?? 'A building', 'atStart' => $count, 'clearedAfter' => $clearedAt !== null ? (int) ceil(($clearedAt - $from) / 60) : null,
            'atEnd' => (int) ($last['buildings'][$id] ?? 0)];
    }
    usort($rows, static fn($a, $b) => $b['atStart'] <=> $a['atStart']);
    $allClear = null;
    if (($start['inBuildings'] ?? 0) > 0) foreach ($during as $point) if ($point['t'] > $from && $point['inBuildings'] === 0) { $allClear = (int) ceil(($point['t'] - $from) / 60); break; }
    $peak = null;
    foreach ($during as $point) if ($peak === null || $point['grounds'] > $peak['grounds']) $peak = $point;

    // Campus alerts sent during the window: reach and how many opened them, counting only the people who were on campus
    // when the alert went out (people off campus aren't part of the drill).
    $alerts = [];
    $stmt = $conn->prepare("SELECT a.id, a.title, a.alert_type, a.sms_sent, a.created_at
        FROM campus_announcements a WHERE a.created_at >= FROM_UNIXTIME(?) AND a.created_at <= FROM_UNIXTIME(?) ORDER BY a.created_at");
    $alertFrom = $from - 60;
    $stmt->bind_param('ii', $alertFrom, $to);
    $stmt->execute();
    $rowsAlerts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($rowsAlerts as $row) {
        $at = strtotime($row['created_at']);
        $inside = array_map('intval', array_column(occupancy_snapshot($conn, $buildings, $at)['people'], 'id'));
        $counts = ['reached' => 0, 'opened' => 0, 'opened_fast' => 0, 'push_sent' => 0, 'push_arrived' => 0, 'push_seconds' => null];
        if ($inside) {
            $ids = implode(',', $inside);
            $announcement = (int) $row['id'];
            $counts = $conn->query("SELECT
                    (SELECT COUNT(DISTINCT n.user_id) FROM user_notifications n WHERE n.announcement_id = {$announcement} AND n.user_id IN ({$ids})) AS reached,
                    (SELECT COUNT(DISTINCT n.user_id) FROM user_notifications n WHERE n.announcement_id = {$announcement} AND n.user_id IN ({$ids}) AND n.read_at IS NOT NULL) AS opened,
                    (SELECT COUNT(DISTINCT n.user_id) FROM user_notifications n JOIN campus_announcements a ON a.id = n.announcement_id
                        WHERE n.announcement_id = {$announcement} AND n.user_id IN ({$ids}) AND n.read_at IS NOT NULL AND n.read_at <= a.created_at + INTERVAL 5 MINUTE) AS opened_fast,
                    (SELECT COUNT(*) FROM user_push_tokens t WHERE t.user_id IN ({$ids})
                        AND EXISTS (SELECT 1 FROM user_notifications n WHERE n.announcement_id = {$announcement} AND n.user_id = t.user_id)) AS push_sent,
                    (SELECT COUNT(*) FROM push_receipts r JOIN user_push_tokens t ON t.token_hash = r.token_hash WHERE r.announcement_id = {$announcement} AND t.user_id IN ({$ids})) AS push_arrived,
                    (SELECT ROUND(AVG(r.delay_ms) / 1000, 1) FROM push_receipts r JOIN user_push_tokens t ON t.token_hash = r.token_hash WHERE r.announcement_id = {$announcement} AND t.user_id IN ({$ids})) AS push_seconds")->fetch_assoc();
        }
        $alerts[] = ['title' => $row['title'], 'type' => $row['alert_type'], 'at' => $at, 'onCampus' => count($inside), 'recipients' => (int) $counts['reached'],
            'pushSent' => (int) $counts['push_sent'], 'pushArrived' => (int) $counts['push_arrived'], 'pushSeconds' => $counts['push_seconds'] !== null ? (float) $counts['push_seconds'] : null,
            'smsSent' => (int) $row['sms_sent'], 'opened' => (int) $counts['opened'], 'openedFast' => (int) $counts['opened_fast']];
    }

    return [
        'from' => $from, 'to' => $to, 'every' => $every, 'timeline' => $timeline, 'samples' => count($during),
        'atStart' => $start ? ['total' => $start['total'], 'inBuildings' => $start['inBuildings'], 'grounds' => $start['grounds']] : null,
        'atEnd' => $last ? ['total' => $last['total'], 'inBuildings' => $last['inBuildings'], 'grounds' => $last['grounds']] : null,
        'allClear' => $allClear, 'peakGrounds' => $peak ? ['count' => $peak['grounds'], 'at' => $peak['t']] : null,
        'buildings' => $rows, 'alerts' => $alerts,
        'headcounts' => drill_headcount_compare($conn, $timeline, $names, $lo, $hi),
    ];
}
