<?php
/**
 * Overall data: one printable sheet of everything the system has gathered, for the capstone write-up and the defense.
 * Counts and summaries only, never names, card numbers or IP addresses. Accounts, staff and map setup are "as of
 * now"; everything that happens over time (taps, alerts, reports, surveys, sign-ins…) is for the chosen period.
 * Shown on admin/overall.php, behind the Advanced settings unlock (like Map Studio and the Test checklist).
 *
 * Each section: ['id', 'title', 'intro', 'stats' => [[label, value, note]], 'tables' => [['title', 'head' => [...], 'rows' => [[...]], 'note']]].
 */
require_once __DIR__ . '/admin_ui.php';
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/usability.php';

/** How many days the "by day" table lists at most (newest first); the totals always cover the whole period. */
const OVERALL_DAY_ROWS = 62;

function overall_report(mysqli $conn, string $from, string $to): array
{
    $start = $from . ' 00:00:00';
    $end = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
    $one = static fn(string $sql, string $types = '', array $values = []) => run_query($conn, $sql, $types, $values)->fetch_row()[0] ?? null;
    $all = static fn(string $sql, string $types = '', array $values = []) => run_query($conn, $sql, $types, $values)->fetch_all(MYSQLI_ASSOC);
    $inPeriod = static fn(string $sql) => run_query($conn, $sql, 'ss', [$start, $end]);
    $n = static fn($value): string => number_format((int) $value);
    $pct = static fn($part, $whole): string => (int) $whole > 0 ? round((int) $part * 100 / (int) $whole, 1) . '%' : '—';
    $label = static fn(string $key): string => ucfirst(str_replace('_', ' ', $key));
    $sections = [];

    // ---------- 1. overview ----------
    $firstScan = $one('SELECT MIN(scanned_at) FROM rfid_scans');
    $lastScan = $one('SELECT MAX(scanned_at) FROM rfid_scans');
    $periodScans = (int) $inPeriod('SELECT COUNT(*) FROM rfid_scans WHERE scanned_at >= ? AND scanned_at < ?')->fetch_row()[0];
    $activeDays = (int) $inPeriod('SELECT COUNT(DISTINCT DATE(scanned_at)) FROM rfid_scans WHERE scanned_at >= ? AND scanned_at < ?')->fetch_row()[0];
    $sections[] = ['id' => 'overview', 'title' => 'Overview', 'intro' => 'The period of this report and the size of the data behind it.', 'stats' => [
        ['Period', date('M j, Y', strtotime($from)) . ' – ' . date('M j, Y', strtotime($to)), ''],
        ['First gate tap ever', $firstScan ? date('M j, Y g:i A', strtotime($firstScan)) : '—', ''],
        ['Latest gate tap', $lastScan ? date('M j, Y g:i A', strtotime($lastScan)) : '—', ''],
        ['Gate taps in the period', $n($periodScans), ''],
        ['Days with taps', $n($activeDays), ''],
        ['Accounts now', $n($one('SELECT COUNT(*) FROM users WHERE deleted_at IS NULL')), 'students and employees'],
        ['Temporary users now', $n($one('SELECT COUNT(*) FROM temporary_rfid_profiles t WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)')), 'cards without an account yet'],
        ['Staff accounts', $n($one('SELECT COUNT(*) FROM admins')), ''],
    ], 'tables' => []];

    // ---------- 2. accounts (as of now) ----------
    $u = $all("SELECT COUNT(*) AS total, COALESCE(SUM(account_role = 'student'), 0) AS students, COALESCE(SUM(account_role = 'employee'), 0) AS employees,
            COALESCE(SUM(COALESCE(rfid_number, '') <> ''), 0) AS cards, COALESCE(SUM(email_verified_at IS NOT NULL), 0) AS verified,
            COALESCE(SUM(email_2fa_enabled = 1), 0) AS twostep, COALESCE(SUM(is_banned = 1), 0) AS banned, COALESCE(SUM(is_flagged = 1), 0) AS flagged,
            COALESCE(SUM(presence_linked_at IS NOT NULL), 0) AS presence, COALESCE(SUM(receive_email_notifications = 1), 0) AS email,
            COALESCE(SUM(receive_push_notifications = 1), 0) AS push
        FROM users WHERE deleted_at IS NULL")[0];
    $deleted = $one('SELECT COUNT(*) FROM users WHERE deleted_at IS NOT NULL');
    $newAccounts = $inPeriod('SELECT COUNT(*) FROM users WHERE created_at >= ? AND created_at < ?')->fetch_row()[0];
    $phones = $one('SELECT COUNT(DISTINCT user_id) FROM user_push_tokens');
    $programs = array_map(static fn($r) => [$r['program'], $n($r['students']), $n($r['employees']), $n($r['total'])],
        $all("SELECT COALESCE(NULLIF(TRIM(department_course), ''), 'Not set') AS program, SUM(account_role = 'student') AS students, SUM(account_role = 'employee') AS employees, COUNT(*) AS total
            FROM users WHERE deleted_at IS NULL GROUP BY program ORDER BY total DESC, program"));
    $years = [];
    foreach ($all("SELECT year_level, COUNT(*) AS c FROM users WHERE deleted_at IS NULL AND account_role = 'student' GROUP BY year_level") as $r) {
        $years[in_array((int) $r['year_level'], [1, 2, 3, 4, 5], true) ? (int) $r['year_level'] : 0] = (int) $r['c'];
    }
    $yearRows = [];
    foreach ([1 => '1st year', 2 => '2nd year', 3 => '3rd year', 4 => '4th year', 5 => '5th year', 0 => 'Not set'] as $year => $name) $yearRows[] = [$name, $n($years[$year] ?? 0), $pct($years[$year] ?? 0, $u['students'])];
    $sexes = array_column($all("SELECT COALESCE(sex, '') AS sex, COUNT(*) AS c FROM users WHERE deleted_at IS NULL GROUP BY sex"), 'c', 'sex');
    $sexRows = [];
    foreach (['male' => 'Male', 'female' => 'Female', 'prefer_not' => 'Prefer not to say', '' => 'Not given'] as $key => $name) $sexRows[] = [$name, $n($sexes[$key] ?? 0), $pct($sexes[$key] ?? 0, $u['total'])];
    $needCounts = array_column($all("SELECT a.code, COUNT(DISTINCT a.user_id) AS c FROM user_accessibility a JOIN users u ON u.id = a.user_id AND u.deleted_at IS NULL WHERE a.kind = 'need' GROUP BY a.code"), 'c', 'code');
    $pwdCounts = array_column($all("SELECT a.code, COUNT(DISTINCT a.user_id) AS c FROM user_accessibility a JOIN users u ON u.id = a.user_id AND u.deleted_at IS NULL WHERE a.kind = 'pwd' GROUP BY a.code"), 'c', 'code');
    $needRows = [];
    foreach (ASSISTANCE_NEEDS as $key => $name) $needRows[] = [$name, $n($needCounts[$key] ?? 0)];
    foreach (PWD_TYPES as $key => $name) if (!empty($pwdCounts[$key])) $needRows[] = ['  PWD · ' . $name, $n($pwdCounts[$key])];
    $sections[] = ['id' => 'accounts', 'title' => 'Accounts', 'intro' => 'Students and employees with an account, as of now (deleted accounts are left out).', 'stats' => [
        ['Accounts', $n($u['total']), ''], ['Students', $n($u['students']), $pct($u['students'], $u['total'])], ['Employees', $n($u['employees']), $pct($u['employees'], $u['total'])],
        ['New in the period', $n($newAccounts), ''], ['With an RFID card', $n($u['cards']), $pct($u['cards'], $u['total'])], ['Email verified', $n($u['verified']), $pct($u['verified'], $u['total'])],
        ['Two-step sign-in on', $n($u['twostep']), $pct($u['twostep'], $u['total'])], ['"Count me on campus" linked', $n($u['presence']), $pct($u['presence'], $u['total'])],
        ['Phones with the app (push)', $n($phones), ''], ['Email alerts on', $n($u['email']), $pct($u['email'], $u['total'])],
        ['Banned', $n($u['banned']), ''], ['Flagged', $n($u['flagged']), ''], ['Deleted', $n($deleted), 'not counted above'],
    ], 'tables' => [
        ['title' => 'By program or department', 'head' => ['Program', 'Students', 'Employees', 'Total'], 'rows' => $programs],
        ['title' => 'Students by year level', 'head' => ['Year level', 'Students', 'Share'], 'rows' => $yearRows],
        ['title' => 'By sex', 'head' => ['Sex', 'People', 'Share'], 'rows' => $sexRows],
        ['title' => 'Assistance needs (sensitive: counts only)', 'head' => ['Need', 'People'], 'rows' => $needRows, 'note' => 'A person can choose more than one.'],
    ]];

    // ---------- 3. staff ----------
    $staffRows = array_map(static fn($r) => [$label($r['role']), $n($r['total']), $n($r['active']), $n($r['linked']), $n($r['twostep'])],
        $all("SELECT role, COUNT(*) AS total, SUM(is_active = 1) AS active, SUM(linked_user_id IS NOT NULL) AS linked, SUM(email_2fa_enabled = 1) AS twostep FROM admins GROUP BY role ORDER BY total DESC, role"));
    $sections[] = ['id' => 'staff', 'title' => 'Staff accounts', 'intro' => 'Accounts that open the staff console, as of now.', 'stats' => [], 'tables' => [
        ['title' => 'By role', 'head' => ['Role', 'Accounts', 'Active', 'Linked to a personal profile', 'Two-step on'], 'rows' => $staffRows],
    ]];

    // ---------- 4. temporary users ----------
    $audit = static fn(string $action) => (int) run_query($conn, 'SELECT COUNT(*) FROM admin_audit_logs WHERE action = ? AND created_at >= ? AND created_at < ?', 'sss', [$action, $start, $end])->fetch_row()[0];
    $moved = (int) run_query($conn, "SELECT COALESCE(SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(details, '$.taps_moved')) AS UNSIGNED)), 0) FROM admin_audit_logs WHERE action = 'temporary_rfid_transferred' AND created_at >= ? AND created_at < ?", 'ss', [$start, $end])->fetch_row()[0];
    $tempCourses = array_map(static fn($r) => [$r['course'], $n($r['c'])], $all("SELECT COALESCE(NULLIF(TRIM(course), ''), 'Not set') AS course, COUNT(*) AS c FROM temporary_rfid_profiles t
        WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL) GROUP BY course ORDER BY c DESC, course"));
    $sections[] = ['id' => 'temporary', 'title' => 'Temporary users', 'intro' => 'Cards that work at the gate before their owner has an account (RFID only).', 'stats' => [
        ['Temporary users now', $n($one('SELECT COUNT(*) FROM temporary_rfid_profiles t WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)')), ''],
        ['Added in the period', $n($inPeriod('SELECT COUNT(*) FROM temporary_rfid_profiles WHERE created_at >= ? AND created_at < ?')->fetch_row()[0]), 'still waiting for an account'],
        ['Moved to an account', $n($audit('temporary_rfid_transferred')), $n($moved) . ' taps moved with them'],
        ['Deleted', $n($audit('temporary_rfid_deleted')), ''],
        ['Taps by temporary users', $n($inPeriod("SELECT COUNT(*) FROM rfid_scans WHERE temporary_profile_id IS NOT NULL AND result = 'recognized' AND scanned_at >= ? AND scanned_at < ?")->fetch_row()[0]), 'in the period'],
    ], 'tables' => [['title' => 'Temporary users now, by course', 'head' => ['Course', 'People'], 'rows' => $tempCourses]]];

    // ---------- 5. gate taps ----------
    $s = $inPeriod("SELECT COUNT(*) AS total, COALESCE(SUM(result = 'recognized'), 0) AS recognized, COALESCE(SUM(result = 'unrecognized'), 0) AS unknown,
            COALESCE(SUM(result = 'flagged'), 0) AS flagged, COALESCE(SUM(result = 'recognized' AND direction = 'entry'), 0) AS entries,
            COALESCE(SUM(result = 'recognized' AND direction = 'exit'), 0) AS exits, COALESCE(SUM(COALESCE(source, 'card') = 'phone'), 0) AS phone,
            COALESCE(SUM(synced_at IS NOT NULL), 0) AS synced, COUNT(DISTINCT user_id) AS people, COUNT(DISTINCT temporary_profile_id) AS temps,
            AVG(processing_duration_ms) AS save_ms, MAX(processing_duration_ms) AS save_max, AVG(device_save_ms) AS device_ms
        FROM rfid_scans WHERE scanned_at >= ? AND scanned_at < ?")->fetch_assoc();
    $cardTaps = (int) $s['total'] - (int) $s['phone'];
    // Each entry: the same person's next recognized tap. An exit within the expiry time is a visit (its length counts
    // toward the average stay); anything else, once the expiry has passed, is an entry with no exit recorded.
    $hours = (int) SCAN_ENTRY_EXPIRES_HOURS;
    $visits = $inPeriod("SELECT e.scanned_at < NOW() - INTERVAL {$hours} HOUR AS expired,
            (SELECT CONCAT(n.direction, '|', TIMESTAMPDIFF(SECOND, e.scanned_at, n.scanned_at)) FROM rfid_scans n
                WHERE n.result = 'recognized' AND ((e.user_id IS NOT NULL AND n.user_id = e.user_id) OR (e.user_id IS NULL AND n.user_id IS NULL AND n.rfid_number = e.rfid_number))
                AND (n.scanned_at > e.scanned_at OR (n.scanned_at = e.scanned_at AND n.id > e.id)) ORDER BY n.scanned_at, n.id LIMIT 1) AS next_tap
        FROM rfid_scans e WHERE e.result = 'recognized' AND e.direction = 'entry' AND e.scanned_at >= ? AND e.scanned_at < ?")->fetch_all(MYSQLI_ASSOC);
    $stays = [];
    $noExit = 0;
    foreach ($visits as $visit) {
        [$dir, $secs] = array_pad(explode('|', (string) $visit['next_tap'], 2), 2, null);
        if ($dir === 'exit' && (int) $secs <= $hours * 3600) $stays[] = (int) $secs;
        elseif ($visit['expired']) $noExit++;
    }
    $duration = static function (?float $seconds): string {
        if ($seconds === null) return '—';
        $minutes = (int) round($seconds / 60);
        return $minutes >= 60 ? intdiv($minutes, 60) . 'h ' . ($minutes % 60) . 'm' : $minutes . ' min';
    };
    $byReader = array_map(static fn($r) => [$r['reader'], $n($r['total']), $n($r['entries']), $n($r['exits']), $n($r['unknown'])],
        $inPeriod("SELECT COALESCE(NULLIF(TRIM(reader_location), ''), 'Main Gate') AS reader, COUNT(*) AS total, SUM(result = 'recognized' AND direction = 'entry') AS entries,
            SUM(result = 'recognized' AND direction = 'exit') AS exits, SUM(result = 'unrecognized') AS unknown FROM rfid_scans WHERE scanned_at >= ? AND scanned_at < ? GROUP BY reader ORDER BY total DESC")->fetch_all(MYSQLI_ASSOC));
    $hourly = array_column($inPeriod("SELECT HOUR(scanned_at) AS h, COUNT(*) AS total, SUM(result = 'recognized' AND direction = 'entry') AS entries, SUM(result = 'recognized' AND direction = 'exit') AS exits
        FROM rfid_scans WHERE scanned_at >= ? AND scanned_at < ? GROUP BY h")->fetch_all(MYSQLI_ASSOC), null, 'h');
    $hourRows = [];
    $busiest = null;
    foreach ($hourly as $h => $row) if ($busiest === null || (int) $row['total'] > (int) $hourly[$busiest]['total']) $busiest = $h;
    for ($h = 0; $h < 24; $h++) if (isset($hourly[$h])) $hourRows[] = [date('g A', mktime($h, 0, 0)) . ' – ' . date('g A', mktime(($h + 1) % 24, 0, 0)), $n($hourly[$h]['total']), $n($hourly[$h]['entries']), $n($hourly[$h]['exits'])];
    $daily = $inPeriod("SELECT DATE(scanned_at) AS d, COUNT(*) AS total, SUM(result = 'recognized' AND direction = 'entry') AS entries, SUM(result = 'recognized' AND direction = 'exit') AS exits,
            SUM(result = 'unrecognized') AS unknown, SUM(result = 'flagged') AS flagged, COUNT(DISTINCT COALESCE(user_id, CONCAT('t', temporary_profile_id))) AS people
        FROM rfid_scans WHERE scanned_at >= ? AND scanned_at < ? GROUP BY d ORDER BY d DESC")->fetch_all(MYSQLI_ASSOC);
    $busiestDay = $daily ? array_reduce($daily, static fn($best, $r) => $best === null || (int) $r['total'] > (int) $best['total'] ? $r : $best) : null;
    $dayRows = array_map(static fn($r) => [date('D, M j, Y', strtotime($r['d'])), $n($r['total']), $n($r['entries']), $n($r['exits']), $n($r['unknown']), $n($r['flagged']), $n($r['people'])], array_slice($daily, 0, OVERALL_DAY_ROWS));
    $byProgram = array_map(static fn($r) => [$r['program'], $n($r['entries']), $n($r['people'])],
        $inPeriod("SELECT COALESCE(NULLIF(TRIM(u.department_course), ''), 'Not set') AS program, COUNT(*) AS entries, COUNT(DISTINCT s.user_id) AS people
            FROM rfid_scans s JOIN users u ON u.id = s.user_id WHERE s.result = 'recognized' AND s.direction = 'entry' AND s.scanned_at >= ? AND s.scanned_at < ?
            GROUP BY program ORDER BY entries DESC")->fetch_all(MYSQLI_ASSOC));
    $sections[] = ['id' => 'taps', 'title' => 'Gate taps', 'intro' => 'Every card tap (and phone arrival or departure) recorded in the period.', 'stats' => [
        ['Taps', $n($s['total']), ''], ['Recognized', $n($s['recognized']), $pct($s['recognized'], $s['total'])], ['Unknown card', $n($s['unknown']), $pct($s['unknown'], $s['total'])],
        ['Flagged (missing ID)', $n($s['flagged']), $pct($s['flagged'], $s['total'])], ['Entries', $n($s['entries']), ''], ['Exits', $n($s['exits']), ''],
        ['From a card', $n($cardTaps), ''], ['From a phone', $n($s['phone']), '"Count me on campus"'], ['Saved offline, synced later', $n($s['synced']), $pct($s['synced'], $s['total'])],
        ['People tapped', $n((int) $s['people'] + (int) $s['temps']), $n($s['temps']) . ' of them temporary users'],
        ['Visits (entry then exit)', $n(count($stays)), ''], ['Average stay', $duration($stays ? array_sum($stays) / count($stays) : null), 'per visit'],
        ['Entries with no exit recorded', $n($noExit), $pct($noExit, $noExit + count($stays)) . ' of finished visits'],
        ['Server save time', $s['save_ms'] !== null ? round((float) $s['save_ms'], 1) . ' ms average' : '—', $s['save_max'] !== null ? 'slowest ' . round((float) $s['save_max']) . ' ms' : ''],
        ['Device save time (offline)', $s['device_ms'] !== null ? round((float) $s['device_ms'], 1) . ' ms average' : '—', ''],
        ['Busiest hour', $busiest !== null ? date('g A', mktime((int) $busiest, 0, 0)) : '—', $busiest !== null ? $n($hourly[$busiest]['total']) . ' taps' : ''],
        ['Busiest day', $busiestDay ? date('M j, Y', strtotime($busiestDay['d'])) : '—', $busiestDay ? $n($busiestDay['total']) . ' taps' : ''],
    ], 'tables' => [
        ['title' => 'By gate or reader', 'head' => ['Reader', 'Taps', 'Entries', 'Exits', 'Unknown'], 'rows' => $byReader],
        ['title' => 'By hour of day', 'head' => ['Hour', 'Taps', 'Entries', 'Exits'], 'rows' => $hourRows],
        ['title' => 'Entries by program', 'head' => ['Program', 'Entries', 'People'], 'rows' => $byProgram],
        ['title' => 'By day', 'head' => ['Day', 'Taps', 'Entries', 'Exits', 'Unknown', 'Flagged', 'People'], 'rows' => $dayRows,
            'note' => count($daily) > OVERALL_DAY_ROWS ? 'The newest ' . OVERALL_DAY_ROWS . ' of ' . count($daily) . ' days are listed; the totals above cover the whole period.' : ''],
    ]];

    // ---------- 6. phone presence ----------
    $geo = $inPeriod('SELECT COUNT(*) AS total, COALESCE(SUM(inside = 1), 0) AS arrivals, COALESCE(SUM(inside = 0), 0) AS departures, COUNT(DISTINCT user_id) AS people
        FROM user_geo_events WHERE started_at >= ? AND started_at < ?')->fetch_assoc();
    $checks = array_map(static fn($r) => [$r['note'], $n($r['c'])], $all("SELECT COALESCE(NULLIF(presence_check_note, ''), 'No problem reported') AS note, COUNT(*) AS c FROM users
        WHERE deleted_at IS NULL AND presence_linked_at IS NOT NULL GROUP BY note ORDER BY c DESC"));
    $sections[] = ['id' => 'presence', 'title' => 'Phone presence ("Count me on campus")', 'intro' => 'Inside / outside readings from the Android app. Phones send no coordinates; readings are kept for two days, so older periods show fewer.', 'stats' => [
        ['People linked now', $n($u['presence']), ''], ['Phone readings', $n($geo['total']), 'in the period'], ['Arrivals', $n($geo['arrivals']), ''],
        ['Departures', $n($geo['departures']), ''], ['People with readings', $n($geo['people']), ''],
    ], 'tables' => [['title' => 'Latest phone check, people linked now', 'head' => ['Phone check', 'People'], 'rows' => $checks]]];

    // ---------- 7. occupancy and map ----------
    $occ = $inPeriod('SELECT COUNT(*) AS samples, COALESCE(SUM(is_emergency = 1), 0) AS emergency, MAX(total) AS peak, AVG(total) AS average FROM occupancy_history WHERE slot_at >= ? AND slot_at < ?')->fetch_assoc();
    $peakAt = $occ['peak'] !== null ? run_query($conn, 'SELECT slot_at FROM occupancy_history WHERE slot_at >= ? AND slot_at < ? AND total = ? ORDER BY slot_at LIMIT 1', 'ssi', [$start, $end, (int) $occ['peak']])->fetch_row()[0] : null;
    $buildings = $all('SELECT COUNT(*) AS total, COALESCE(SUM(capacity), 0) AS capacity, COALESCE(SUM(JSON_LENGTH(COALESCE(readers_json, \'[]\')) > 0), 0) AS readers FROM campus_buildings')[0];
    $markers = array_map(static fn($r) => [$label($r['marker_type']), $n($r['total']), $n($r['open']), $n($r['closed'])],
        $all("SELECT marker_type, COUNT(*) AS total, SUM(COALESCE(status, 'open') <> 'closed') AS open, SUM(status = 'closed') AS closed FROM campus_map_markers GROUP BY marker_type ORDER BY total DESC"));
    $sections[] = ['id' => 'occupancy', 'title' => 'Occupancy and the campus map', 'intro' => 'Saved occupancy counts (no names) and how the safety map is set up now.', 'stats' => [
        ['Occupancy samples saved', $n($occ['samples']), 'in the period'], ['Saved during an emergency or drill', $n($occ['emergency']), ''],
        ['Most people on campus', $occ['peak'] !== null ? $n($occ['peak']) : '—', $peakAt ? date('M j, Y g:i A', strtotime($peakAt)) : ''],
        ['Average on campus', $occ['average'] !== null ? $n(round((float) $occ['average'])) : '—', 'per saved sample'],
        ['Campus fence drawn', (int) $one("SELECT COUNT(*) FROM campus_geofences WHERE COALESCE(boundary_geojson, '') <> ''") > 0 ? 'Yes' : 'No', ''],
        ['Buildings mapped', $n($buildings['total']), $n($buildings['capacity']) . ' total capacity'], ['Buildings with door readers', $n($buildings['readers']), ''],
        ['Danger areas', $n($one('SELECT COUNT(*) FROM campus_hazard_zones')), ''], ['Emergency hotlines shown', $n($one('SELECT COUNT(*) FROM emergency_hotlines WHERE is_visible = 1')), ''],
    ], 'tables' => [['title' => 'Map places', 'head' => ['Kind', 'Places', 'Open', 'Closed'], 'rows' => $markers]]];

    // ---------- 8. emergencies and alerts ----------
    $active = (int) $one('SELECT COUNT(*) FROM campus_emergency_state WHERE is_active = 1') > 0;
    $alerts = $inPeriod("SELECT alert_type, COUNT(*) AS sent, COALESCE(SUM(recipient_count), 0) AS people, COALESCE(SUM(push_sent), 0) AS push_ok, COALESCE(SUM(push_failed), 0) AS push_failed,
            COALESCE(SUM(sent_count), 0) AS email_ok, COALESCE(SUM(failed_count), 0) AS email_failed FROM campus_announcements WHERE created_at >= ? AND created_at < ? GROUP BY alert_type")->fetch_all(MYSQLI_ASSOC);
    $alertRows = array_map(static fn($r) => [ALERT_TYPES[$r['alert_type']]['label'] ?? $label((string) $r['alert_type']), $n($r['sent']), $n($r['people']), $n($r['push_ok']) . ' / ' . $n($r['push_failed']), $n($r['email_ok']) . ' / ' . $n($r['email_failed'])], $alerts);
    $notes = $inPeriod('SELECT COUNT(*) AS total, COALESCE(SUM(seen_at IS NOT NULL), 0) AS seen, COALESCE(SUM(opened_at IS NOT NULL), 0) AS opened FROM user_notifications WHERE created_at >= ? AND created_at < ?')->fetch_assoc();
    $sections[] = ['id' => 'alerts', 'title' => 'Emergencies, drills and alerts', 'intro' => 'Emergency mode and the campus alerts sent in the period.', 'stats' => [
        ['Emergency mode now', $active ? 'ON' : 'Off', ''], ['Emergencies started', $n($audit('campus_emergency_started')), 'emergency mode or a drill'], ['Emergencies ended', $n($audit('campus_emergency_ended')), ''],
        ['Campus alerts sent', $n(array_sum(array_column($alerts, 'sent'))), ''], ['People reached by alerts', $n(array_sum(array_column($alerts, 'people'))), 'counted per alert'],
        ['In-app notifications', $n($notes['total']), ''], ['Seen', $n($notes['seen']), $pct($notes['seen'], $notes['total'])], ['Opened', $n($notes['opened']), $pct($notes['opened'], $notes['total'])],
    ], 'tables' => [['title' => 'Campus alerts by type', 'head' => ['Type', 'Alerts', 'Audience', 'Push sent / failed', 'Email sent / failed'], 'rows' => $alertRows]]];

    // ---------- 9. concerns and security reports ----------
    $tickets = array_map(static fn($r) => [$label((string) $r['team']), $n($r['total']), $n($r['open']), $n($r['resolved'])],
        $inPeriod("SELECT team, COUNT(*) AS total, SUM(status <> 'resolved' AND status <> 'closed') AS open, SUM(status IN ('resolved', 'closed')) AS resolved FROM support_tickets
            WHERE created_at >= ? AND created_at < ? GROUP BY team ORDER BY total DESC")->fetch_all(MYSQLI_ASSOC));
    $reports = array_map(static fn($r) => [$label((string) $r['report_type']), $n($r['total']), $n($r['open']), $n($r['disabled']), $n($r['recovered'])],
        $inPeriod("SELECT report_type, COUNT(*) AS total, SUM(COALESCE(status, 'open') = 'open') AS open, SUM(card_disabled = 1) AS disabled, SUM(recovered_at IS NOT NULL) AS recovered
            FROM security_reports WHERE created_at >= ? AND created_at < ? GROUP BY report_type ORDER BY total DESC")->fetch_all(MYSQLI_ASSOC));
    $sections[] = ['id' => 'reports', 'title' => 'Concerns and security reports', 'intro' => 'Tickets users sent, and security reports such as lost IDs, in the period.', 'stats' => [
        ['Tickets', $n($inPeriod('SELECT COUNT(*) FROM support_tickets WHERE created_at >= ? AND created_at < ?')->fetch_row()[0]), ''],
        ['Ticket replies', $n($inPeriod('SELECT COUNT(*) FROM support_ticket_replies WHERE created_at >= ? AND created_at < ?')->fetch_row()[0]), ''],
        ['Security reports', $n($inPeriod('SELECT COUNT(*) FROM security_reports WHERE created_at >= ? AND created_at < ?')->fetch_row()[0]), ''],
    ], 'tables' => [
        ['title' => 'Tickets by team', 'head' => ['Team', 'Tickets', 'Open', 'Resolved'], 'rows' => $tickets],
        ['title' => 'Security reports by type', 'head' => ['Type', 'Reports', 'Open', 'Card disabled', 'Recovered'], 'rows' => $reports],
    ]];

    // ---------- 10. usability survey ----------
    $sus = sus_summary($conn, $start, $end);
    $sections[] = ['id' => 'survey', 'title' => 'Usability survey (SUS)', 'intro' => 'The System Usability Scale survey inside the system (0–100; the usual average is 68).', 'stats' => [
        ['Responses', $n($sus['responses']), ''], ['Average score', $sus['mean'] !== null ? round($sus['mean'], 1) : '—', $sus['mean'] !== null ? sus_grade($sus['mean']) : ''],
        ['Median', $sus['median'] !== null ? round($sus['median'], 1) : '—', ''], ['Standard deviation', $sus['sd'] !== null ? round($sus['sd'], 1) : '—', ''],
        ['68 or higher', $n($sus['aboveAverage']), $pct($sus['aboveAverage'], $sus['responses'])],
    ], 'tables' => [
        ['title' => 'By group', 'head' => ['Group', 'Responses', 'Average'], 'rows' => array_map(static fn($g) => [$g['label'], $n($g['responses']), round($g['mean'], 1) . ($g['small'] ? ' (small group)' : '')], $sus['groups'])],
        ['title' => 'Grades', 'head' => ['Grade', 'Responses'], 'rows' => array_map(static fn($k, $v) => [$k, $n($v)], array_keys($sus['bands']), $sus['bands'])],
        ['title' => 'Each statement (1 = strongly disagree, 5 = strongly agree)', 'head' => ['#', 'Statement', 'Average'], 'rows' => array_map(static fn($i) => [$i['number'], $i['text'], $i['mean'] !== null ? round($i['mean'], 2) : '—'], $sus['items'])],
        ['title' => 'Favorite features', 'head' => ['Feature', 'Picked by'], 'rows' => array_map(static fn($f) => [$f['label'], $n($f['count'])], $sus['favorites']), 'note' => $n($sus['favoriteAnswers']) . ' people chose at least one.'],
    ]];

    // ---------- 11. sign-ins, staff actions and usage ----------
    $signIns = array_map(static fn($r) => [$label((string) $r['account_type']), $n($r['total']), $n($r['ok']), $n($r['failed'])],
        $inPeriod('SELECT account_type, COUNT(*) AS total, SUM(succeeded = 1) AS ok, SUM(succeeded = 0) AS failed FROM authentication_attempts WHERE attempted_at >= ? AND attempted_at < ? GROUP BY account_type ORDER BY total DESC')->fetch_all(MYSQLI_ASSOC));
    $actions = array_map(static fn($r) => [$label((string) $r['action']), $n($r['c'])],
        $inPeriod('SELECT action, COUNT(*) AS c FROM admin_audit_logs WHERE created_at >= ? AND created_at < ? GROUP BY action ORDER BY c DESC, action')->fetch_all(MYSQLI_ASSOC));
    $usage = array_map(static fn($r) => [$label((string) $r['event']), $n($r['c']), $n($r['people'])],
        $inPeriod('SELECT event, COUNT(*) AS c, COUNT(DISTINCT user_id) AS people FROM usage_events WHERE created_at >= ? AND created_at < ? GROUP BY event ORDER BY c DESC')->fetch_all(MYSQLI_ASSOC));
    $sections[] = ['id' => 'activity', 'title' => 'Sign-ins, staff actions and usage', 'intro' => 'Sign-in attempts, the staff audit log and what people used, in the period.', 'stats' => [
        ['Staff actions logged', $n(array_sum(array_map(static fn($r) => (int) str_replace(',', '', $r[1]), $actions))), ''],
    ], 'tables' => [
        ['title' => 'Sign-in attempts', 'head' => ['Account', 'Attempts', 'Succeeded', 'Failed'], 'rows' => $signIns, 'note' => 'Failed sign-ins are kept for a limited time, so older periods show fewer.'],
        ['title' => 'Staff actions (audit log)', 'head' => ['Action', 'Times'], 'rows' => $actions],
        ['title' => 'Feature usage', 'head' => ['Event', 'Times', 'People'], 'rows' => $usage],
    ]];

    return $sections;
}
