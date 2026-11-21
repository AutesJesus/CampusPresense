<?php
/**
 * Building occupancy and campus monitoring.
 *
 * Readers (the "reader location" a scan was made at) can be assigned to a building as its door readers.
 * Every other reader is a campus gate. Replaying the recent scans of each person then tells us whether
 * they're on campus and, if they last scanned into a building, which one:
 *   gate entry      → on campus, on the grounds        gate exit     → off campus
 *   building entry  → on campus, inside that building  building exit → on campus, back on the grounds
 * Without any building readers this matches the "on campus now" rule used elsewhere (latest scan an
 * entry within ALERT_PRESENCE_HOURS).
 */

const OCCUPANCY_WINDOW_HOURS = 16;

/** Configured buildings, with their door readers decoded. */
function occupancy_buildings(mysqli $conn): array
{
    $rows = $conn->query('SELECT id, name, capacity, readers_json, polygon_geojson, updated_at FROM campus_buildings ORDER BY name')->fetch_all(MYSQLI_ASSOC);
    return array_map(static fn($row) => [
        'id' => (int) $row['id'],
        'name' => $row['name'],
        'capacity' => (int) $row['capacity'],
        'readers' => array_values(array_filter((array) json_decode((string) $row['readers_json'], true), 'is_string')),
        'polygon' => json_decode((string) $row['polygon_geojson'], true),
        'updatedAt' => $row['updated_at'],
    ], $rows);
}

/** Reader location → building id, for readers that are building doors. */
function occupancy_reader_map(array $buildings): array
{
    $map = [];
    foreach ($buildings as $building) foreach ($building['readers'] as $reader) $map[mb_strtolower(trim($reader))] = $building['id'];
    return $map;
}

/** Reader locations seen in the last 90 days (plus any assigned to a building), with today's counts. */
function occupancy_readers(mysqli $conn, array $buildings): array
{
    $rows = $conn->query("SELECT COALESCE(NULLIF(TRIM(reader_location), ''), 'Main Gate') AS reader,
            SUM(scanned_at >= CURDATE() AND result = 'recognized' AND COALESCE(direction, 'entry') = 'entry') AS entries_today,
            SUM(scanned_at >= CURDATE() AND result = 'recognized' AND direction = 'exit') AS exits_today,
            MAX(scanned_at) AS last_scan
        FROM rfid_scans WHERE source = 'card' AND scanned_at >= NOW() - INTERVAL 90 DAY GROUP BY reader ORDER BY reader")->fetch_all(MYSQLI_ASSOC); // card readers only: phone presence isn't a reader
    $readers = [];
    foreach ($rows as $row) $readers[mb_strtolower($row['reader'])] = ['name' => $row['reader'], 'entriesToday' => (int) $row['entries_today'], 'exitsToday' => (int) $row['exits_today'], 'lastScan' => $row['last_scan']];
    foreach ($buildings as $building) foreach ($building['readers'] as $reader) {
        $key = mb_strtolower(trim($reader));
        $readers[$key] ??= ['name' => trim($reader), 'entriesToday' => 0, 'exitsToday' => 0, 'lastScan' => null];
    }
    $map = occupancy_reader_map($buildings);
    $names = array_column($buildings, 'name', 'id');
    foreach ($readers as $key => &$reader) {
        $reader['buildingId'] = $map[$key] ?? null;
        $reader['kind'] = isset($map[$key]) ? 'building' : 'gate';
        $reader['buildingName'] = isset($map[$key]) ? $names[$map[$key]] : null;
    }
    unset($reader);
    usort($readers, static fn($a, $b) => [$a['kind'], $a['name']] <=> [$b['kind'], $b['name']]);
    return $readers;
}

/**
 * Who is on campus at $at (default now) and where. Also returns an hourly on-campus count for today.
 * People: user id, name, role, department, buildingId (null = on the grounds), last seen time and reader, and sex.
 * $withNeeds (campus safety staff only, accessibility_staff_can_see) adds each person's assistance needs and PWD types,
 * and the number needing assistance per ~25 m area; otherwise those stay empty.
 */
function occupancy_snapshot(mysqli $conn, array $buildings, ?int $at = null, bool $withNeeds = false): array
{
    $at ??= time();
    $readerMap = occupancy_reader_map($buildings);
    $dayStart = strtotime('today', $at);
    $from = date('Y-m-d H:i:s', min($dayStart, $at) - OCCUPANCY_WINDOW_HOURS * 3600);
    $until = date('Y-m-d H:i:s', $at);
    $stmt = $conn->prepare("SELECT s.user_id, s.direction, s.scanned_at, COALESCE(NULLIF(TRIM(s.reader_location), ''), 'Main Gate') AS reader
        FROM rfid_scans s WHERE s.result = 'recognized' AND s.user_id IS NOT NULL AND s.scanned_at >= ? AND s.scanned_at <= ?
        ORDER BY s.scanned_at, s.id");
    $stmt->bind_param('ss', $from, $until);
    $stmt->execute();
    $scans = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    // Linked phones going in or out of the fence count like gate scans (includes/presence.php); the newest sign wins.
    $stmt = $conn->prepare("SELECT user_id, IF(inside = 1, 'entry', 'exit') AS direction, started_at AS scanned_at, NULL AS reader, last_seen_at
        FROM user_geo_events WHERE started_at <= ? AND last_seen_at >= ?");
    $stmt->bind_param('ss', $until, $from);
    $stmt->execute();
    $phoneEvents = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    if ($phoneEvents) {
        $scans = array_merge($scans, $phoneEvents);
        usort($scans, static fn($a, $b) => strcmp($a['scanned_at'], $b['scanned_at']));
    }

    $state = [];
    $hourly = array_fill(0, (int) date('G', $at) + 1, 0);
    $nextHour = $dayStart + 3600;
    // Still counted: seen within the window (a linked phone that keeps pinging from inside stays fresh).
    // On campus by the phone alone (no card tap since): only while the phone keeps checking in (PRESENCE_PHONE_FRESH_HOURS).
    $fresh = static fn(array $person, int $moment): bool => $person['onCampus']
        && (!empty($person['phone'])
            ? $moment - min($person['aliveAt'] ?? $person['seenAt'], $moment) <= PRESENCE_PHONE_FRESH_HOURS * 3600
            : $moment - max($person['seenAt'], min($person['aliveAt'] ?? 0, $moment)) <= OCCUPANCY_WINDOW_HOURS * 3600);
    $countOnCampus = static function (array $state, int $moment) use ($fresh): int {
        $count = 0;
        foreach ($state as $person) if ($fresh($person, $moment)) $count++;
        return $count;
    };
    foreach ($scans as $scan) {
        $time = strtotime($scan['scanned_at']);
        // Hourly totals: the count at the end of each finished hour of today.
        while ($time >= $nextHour && $nextHour <= $at) {
            $hour = (int) date('G', $nextHour - 1);
            if ($nextHour - 1 >= $dayStart) $hourly[$hour] = $countOnCampus($state, $nextHour - 1);
            $nextHour += 3600;
        }
        $id = (int) $scan['user_id'];
        $isEntry = ($scan['direction'] ?? 'entry') !== 'exit';
        $person = $state[$id] ?? ['onCampus' => false, 'buildingId' => null];
        if ($scan['reader'] === null) {
            // Phone: inside the fence keeps the building they were last scanned into; outside means off campus.
            $person = ['onCampus' => $isEntry, 'buildingId' => $isEntry && $person['onCampus'] ? $person['buildingId'] : null];
            $person['seenAt'] = $time;
            $person['aliveAt'] = strtotime($scan['last_seen_at']);
            $person['phone'] = true;
            $person['reader'] = $isEntry ? 'Last seen inside (phone)' : 'Last seen outside (phone)';
            $state[$id] = $person;
            continue;
        }
        $buildingId = $readerMap[mb_strtolower($scan['reader'])] ?? null;
        if ($buildingId !== null) {
            // Going into a building means being on campus; leaving it means being back on the grounds.
            $person = ['onCampus' => $isEntry || $person['onCampus'], 'buildingId' => $isEntry ? $buildingId : null];
        } else {
            $person = ['onCampus' => $isEntry, 'buildingId' => null];
        }
        $person['seenAt'] = $time;
        $person['reader'] = $scan['reader'];
        // The phone's own entry / exit rows in the scan log ("Last seen … (phone)") are the phone, not a card tap.
        if (str_ends_with($scan['reader'], '(phone)')) { $person['phone'] = true; $person['aliveAt'] = $state[$id]['aliveAt'] ?? $time; }
        $state[$id] = $person;
    }
    while ($nextHour <= $at) {
        $hourly[(int) date('G', $nextHour - 1)] = $countOnCampus($state, $nextHour - 1);
        $nextHour += 3600;
    }
    $hourly[(int) date('G', $at)] = $countOnCampus($state, $at);

    $present = array_filter($state, static fn($p) => $fresh($p, $at));
    $people = [];
    $cells = [];
    $areaCells = []; // [lat, lng, people] per ~25 m square, from phones: counts only
    if ($present) {
        $ids = implode(',', array_map('intval', array_keys($present)));
        // fresh_area: the phone said where on campus it is (building / ~25 m square) recently (includes/presence.php).
        $freshMinutes = (int) PRESENCE_AREA_MINUTES;
        $users = $conn->query("SELECT id, username, id_number, first_name, last_name, account_role, department_course, profile_picture,
                presence_building_id, presence_cell, presence_area_at >= NOW() - INTERVAL {$freshMinutes} MINUTE AS fresh_area
            FROM users WHERE id IN ({$ids}) AND deleted_at IS NULL")->fetch_all(MYSQLI_ASSOC);
        $knownBuildings = array_flip(array_column($buildings, 'id'));
        $grid = presence_grid($conn);
        $profiles = accessibility_for_users($conn, array_column($users, 'id'));
        $mix = []; // per area square: how many people of each kind, "sex|needs" => count (e.g. "female|pwd,pregnant"); counts only
        foreach ($users as $user) {
            $profile = $profiles[(int) $user['id']] ?? ['sex' => null, 'needs' => [], 'pwd' => []];
            $needs = $withNeeds ? array_values(array_diff($profile['needs'], ['prefer_not'])) : [];
            $person = $present[(int) $user['id']];
            // No building door scan: the phone's building (if it reported one recently) places them.
            if ($person['buildingId'] === null && $user['fresh_area'] && $user['presence_building_id'] && isset($knownBuildings[(int) $user['presence_building_id']])) {
                $person['buildingId'] = (int) $user['presence_building_id'];
                $person['reader'] .= ' · building from phone';
            }
            if ($user['fresh_area'] && $user['presence_cell'] && ($centre = presence_cell_centre($grid, $user['presence_cell']))) {
                $key = implode(',', $centre);
                $cells[$key] = ($cells[$key] ?? 0) + 1;
                // The heat map's "Show" checkmarks filter these by sex and kind of assistance.
                $kind = (in_array($profile['sex'], ['male', 'female'], true) ? $profile['sex'] : 'other') . '|' . implode(',', $needs);
                $mix[$key][$kind] = ($mix[$key][$kind] ?? 0) + 1;
            }
            $people[] = [
                'id' => (int) $user['id'],
                'name' => trim($user['first_name'] . ' ' . $user['last_name']) ?: $user['username'],
                'username' => $user['username'],
                'idNumber' => (string) ($user['id_number'] ?? ''),
                'role' => $user['account_role'] === 'student' ? 'Student' : 'Employee',
                'department' => (string) $user['department_course'],
                'buildingId' => $person['buildingId'],
                'seenAt' => date('c', $person['seenAt']),
                'reader' => $person['reader'],
                'sex' => $profile['sex'],
                'needs' => $needs,
                'pwd' => $withNeeds && in_array('pwd', $needs, true) ? $profile['pwd'] : [],
            ];
        }
        foreach ($cells as $key => $count) {
            [$lat, $lng] = array_map('floatval', explode(',', $key));
            // [lat, lng, people, {"sex|needs": count}]: counts only, never who.
            $areaCells[] = [$lat, $lng, $count, $mix[$key] ?? []];
        }
        usort($people, static fn($a, $b) => strcmp($b['seenAt'], $a['seenAt']));
    }

    $byBuilding = array_fill_keys(array_column($buildings, 'id'), 0);
    $byRole = ['Student' => 0, 'Employee' => 0];
    $grounds = 0;
    foreach ($people as $person) {
        $byRole[$person['role']]++;
        if ($person['buildingId'] !== null && isset($byBuilding[$person['buildingId']])) $byBuilding[$person['buildingId']]++; else $grounds++;
    }
    $overCapacity = 0;
    foreach ($buildings as $building) if ($building['capacity'] > 0 && $byBuilding[$building['id']] > $building['capacity']) $overCapacity++;

    // Off campus: everyone else with an account (not deleted), by the same student / employee split.
    $accounts = ['Student' => 0, 'Employee' => 0];
    foreach ($conn->query("SELECT account_role = 'student' AS is_student, COUNT(*) AS total FROM users WHERE deleted_at IS NULL GROUP BY is_student") as $row) {
        $accounts[$row['is_student'] ? 'Student' : 'Employee'] += (int) $row['total'];
    }
    $offByRole = ['Student' => max(0, $accounts['Student'] - $byRole['Student']), 'Employee' => max(0, $accounts['Employee'] - $byRole['Employee'])];

    return [
        'at' => date('c', $at),
        'total' => count($people),
        'inBuildings' => count($people) - $grounds,
        'grounds' => $grounds,
        'overCapacity' => $overCapacity,
        'offCampus' => $offByRole['Student'] + $offByRole['Employee'],
        'offByRole' => $offByRole,
        // Opt-in phone app users heard on campus in the last few minutes (anonymous total).
        'phones' => presence_count($conn),
        // Area heat: people per ~25 m square (from phones), and how many on campus have no recent phone area.
        'areaCells' => $areaCells,
        'areaMissing' => max(0, count($people) - array_sum(array_column($areaCells, 2))),
        'byBuilding' => $byBuilding,
        'byRole' => $byRole,
        'hourly' => $hourly,
        'people' => $people,
    ];
}

/**
 * The snapshot as the Occupancy page gets it: names censored ("J**** G****"), no username or ID number. The full roll
 * call (names) is only in Advanced settings' locked area (admin/backup.php).
 */
function occupancy_snapshot_private(array $snapshot): array
{
    $snapshot['people'] = array_map(static function (array $person): array {
        $person['name'] = name_censored($person['name']);
        unset($person['username'], $person['idNumber']);
        return $person;
    }, $snapshot['people']);
    return $snapshot;
}

/** "1 student · 3 employees" for the Occupancy cards. */
function occupancy_people_text(array $byRole): string
{
    $students = (int) ($byRole['Student'] ?? 0);
    $employees = (int) ($byRole['Employee'] ?? 0);
    return $students . ' student' . ($students === 1 ? '' : 's') . ' · ' . $employees . ' employee' . ($employees === 1 ? '' : 's');
}

/** Checks a submitted building; returns [data, error or null]. */
function occupancy_building_input(array $post): array
{
    $name = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($post['name'] ?? ''))), 0, 100);
    $capacity = max(0, min(100000, (int) ($post['capacity'] ?? 0)));
    $readers = [];
    foreach ((array) ($post['readers'] ?? []) as $reader) {
        $reader = mb_substr(trim((string) $reader), 0, 120);
        if ($reader !== '' && !in_array(mb_strtolower($reader), array_map('mb_strtolower', $readers), true)) $readers[] = $reader;
    }
    $polygon = json_decode((string) ($post['polygon'] ?? ''), true);
    $ring = $polygon['coordinates'][0] ?? null;
    $validRing = ($polygon['type'] ?? '') === 'Polygon' && is_array($ring) && count($ring) >= 4 && count($ring) <= 2000
        && !array_filter($ring, static fn($p) => !is_array($p) || count($p) < 2 || !is_numeric($p[0]) || !is_numeric($p[1]) || abs($p[0]) > 180 || abs($p[1]) > 90);
    $data = ['name' => $name, 'capacity' => $capacity, 'readers' => $readers, 'polygon' => $validRing ? ['type' => 'Polygon', 'coordinates' => [array_map(static fn($p) => [(float) $p[0], (float) $p[1]], $ring)]] : null];
    if ($name === '') return [$data, 'Give the building a name.'];
    if (!$validRing) return [$data, 'Pick the building on the map first.'];
    return [$data, null];
}

/**
 * Dashboard headline: who is on campus now (last recognized gate scan is an entry, see alert_on_campus_sql) and
 * everyone else with an account, split into students and staff; temporary users are counted as students.
 * accountsInside: the same without temporary users (Map Studio's list). Counts only, never names.
 */
function campus_presence_counts(mysqli $conn): array
{
    $onCampus = alert_on_campus_sql('u');
    $row = $conn->query("SELECT COUNT(*) AS total, COALESCE(SUM(u.account_role = 'student'), 0) AS students,
            COALESCE(SUM({$onCampus}), 0) AS inside, COALESCE(SUM(u.account_role = 'student' AND {$onCampus}), 0) AS students_inside
        FROM users u WHERE u.deleted_at IS NULL")->fetch_assoc();
    // Temporary users (RFID only, not yet assigned to an account) count as students: inside when their latest tap is an
    // entry that hasn't expired (SCAN_ENTRY_EXPIRES_HOURS, the same rule as for accounts).
    $hours = (int) SCAN_ENTRY_EXPIRES_HOURS;
    $temporary = $conn->query("SELECT COUNT(*) AS total, COALESCE(SUM(EXISTS (SELECT 1 FROM rfid_scans s WHERE s.id = (SELECT s2.id FROM rfid_scans s2
                WHERE s2.temporary_profile_id = t.id AND s2.result = 'recognized' AND s2.direction IN ('entry', 'exit') ORDER BY s2.scanned_at DESC, s2.id DESC LIMIT 1)
            AND s.direction = 'entry' AND s.scanned_at >= NOW() - INTERVAL {$hours} HOUR)), 0) AS inside
        FROM temporary_rfid_profiles t WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)")->fetch_assoc();
    $temporaryIn = (int) $temporary['inside'];
    $temporaryOut = max(0, (int) $temporary['total'] - $temporaryIn);
    $accountsIn = (int) $row['inside'];
    $studentsOut = max(0, (int) $row['students'] - (int) $row['students_inside']) + $temporaryOut;
    $staffOut = max(0, ((int) $row['total'] - (int) $row['students']) - ($accountsIn - (int) $row['students_inside']));
    $studentsIn = (int) $row['students_inside'] + $temporaryIn;
    $inside = $accountsIn + $temporaryIn;
    return ['total' => (int) $row['total'] + (int) $temporary['total'], 'inside' => $inside, 'outside' => $studentsOut + $staffOut, 'studentsOutside' => $studentsOut, 'staffOutside' => $staffOut,
        'studentsInside' => $studentsIn, 'staffInside' => max(0, $accountsIn - (int) $row['students_inside']), 'accountsInside' => $accountsIn];
}

/**
 * Everyone with an account, inside or outside campus right now (the same rule as campus_presence_counts, whose
 * accountsInside it matches; temporary users have no account and are counted only on the Dashboard), with why:
 * their latest gate scan and, for people who linked "Count me on campus", their phone's latest side of the fence.
 * For Map Studio's testing view (Admins, behind the Advanced settings unlock). No locations.
 */
function campus_presence_people(mysqli $conn, int $limit = 3000): array
{
    $onCampus = alert_on_campus_sql('u');
    $hours = (int) ALERT_PRESENCE_HOURS;
    $stmt = $conn->prepare("SELECT u.id, u.username, u.id_number, u.first_name, u.last_name, u.account_role, u.department_course, u.rfid_number,
            u.presence_linked_at IS NOT NULL AS linked, u.presence_check_at, u.presence_check_note, {$onCampus} AS inside,
            ls.direction AS scan_direction, ls.scanned_at, COALESCE(NULLIF(TRIM(ls.reader_location), ''), 'Main Gate') AS reader,
            g.inside AS phone_inside, g.started_at AS phone_since, g.last_seen_at AS phone_seen
        FROM users u
        LEFT JOIN rfid_scans ls ON ls.id = (SELECT s.id FROM rfid_scans s WHERE s.user_id = u.id AND s.result = 'recognized' ORDER BY s.scanned_at DESC, s.id DESC LIMIT 1)
        LEFT JOIN user_geo_events g ON g.id = (SELECT g2.id FROM user_geo_events g2 WHERE g2.user_id = u.id ORDER BY g2.started_at DESC, g2.id DESC LIMIT 1)
        WHERE u.deleted_at IS NULL
        ORDER BY inside DESC, u.last_name, u.first_name, u.id LIMIT ?");
    $stmt->bind_param('i', $limit);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $now = time();
    return array_map(static function (array $row) use ($now, $hours): array {
        $scanAt = $row['scanned_at'] ? strtotime($row['scanned_at']) : null;
        $phoneSince = $row['phone_since'] ? strtotime($row['phone_since']) : null;
        $phoneNewer = $phoneSince !== null && ($scanAt === null || $phoneSince >= $scanAt);
        $scanText = $scanAt ? (($row['scan_direction'] ?? 'entry') === 'exit' ? 'Scanned out' : 'Scanned in') . ' at ' . $row['reader'] . ', ' . friendly_time($row['scanned_at']) : null;
        // "Last seen outside (phone) · 3:42 PM · no exit scan": what the phone saw last, and the scan it stands in for.
        $hasCard = trim((string) $row['rfid_number']) !== '';
        $lastScanIn = $scanAt && ($row['scan_direction'] ?? 'entry') !== 'exit';
        $phoneText = static fn(bool $in): string => 'Last seen ' . ($in ? 'inside' : 'outside') . ' (phone) · ' . friendly_time($row['phone_seen'])
            . ($hasCard ? ($in ? ($lastScanIn ? '' : ' · no entry scan') : ($lastScanIn ? ' · no exit scan' : '')) : '');
        if ((bool) $row['inside']) {
            [$source, $why] = $phoneNewer && (int) $row['phone_inside'] === 1
                ? ['phone', $phoneText(true)]
                : ['scan', $scanText];
        } elseif ($phoneNewer && (int) $row['phone_inside'] === 0) {
            [$source, $why] = ['phone', $phoneText(false)];
        } elseif ($phoneNewer && (int) $row['phone_inside'] === 1) {
            [$source, $why] = ['phone', $phoneText(true) . ' (over ' . $hours . ' h ago, so no longer counted)'];
        } elseif ($scanAt && ($row['scan_direction'] ?? 'entry') !== 'exit') {
            [$source, $why] = ['expired', $scanText . ' (over ' . $hours . ' h ago, so no longer counted)'];
        } elseif ($scanAt) {
            [$source, $why] = ['scan', $scanText];
        } else {
            [$source, $why] = ['none', 'No gate scans' . ((bool) $row['linked'] ? ' or phone readings yet' : ' yet')];
        }
        return [
            'id' => (int) $row['id'],
            'name' => trim($row['first_name'] . ' ' . $row['last_name']) ?: $row['username'],
            'idNumber' => (string) ($row['id_number'] ?? ''),
            'role' => $row['account_role'] === 'student' ? 'Student' : 'Employee',
            'department' => (string) $row['department_course'],
            'hasCard' => trim((string) $row['rfid_number']) !== '',
            'phoneLinked' => (bool) $row['linked'],
            'inside' => (bool) $row['inside'],
            'source' => $source,
            'why' => $why,
            'at' => $source === 'phone' ? $row['phone_since'] : $row['scanned_at'],
            // The app's last check when opened, or why it didn't count ("too close to the fence to tell (±900 m)").
            'phoneCheck' => $row['presence_check_at'] ? $row['presence_check_note'] . ' · ' . friendly_time($row['presence_check_at']) : null,
        ];
    }, $rows);
}
