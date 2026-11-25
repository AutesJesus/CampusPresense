<?php
/**
 * Analytics for the pilot: totals and trends only, never lists of people.
 *
 * - Breakdowns by department or year level hide any group with fewer than ANALYTICS_MIN_GROUP people
 *   (they are merged into "Smaller groups"), so nobody can be singled out.
 * - Feature use comes from usage_events: user-portal page opens and a few buttons (hotline call / text /
 *   copy, route to safety, test point), recorded by analytics_track().
 * - Every function takes a period [$from, $to) of 'Y-m-d H:i:s' strings ($to is exclusive).
 */

require_once __DIR__ . '/campus_alerts.php';

const ANALYTICS_MIN_GROUP = 5;
/** Two taps of the same card at the same gate, same direction, within this many seconds count as a repeat tap. */
const ANALYTICS_REPEAT_SECONDS = 120;
/** A stay longer than this is treated as a missed exit scan rather than a real visit. */
const ANALYTICS_MAX_STAY_SECONDS = 16 * 3600;
/** Events the user portal may record, with readable labels (in display order). */
const ANALYTICS_EVENTS = [
    'view.home' => 'Opened the dashboard',
    'view.history' => 'Opened attendance history',
    'view.campus-map' => 'Opened the campus map',
    'view.hotlines' => 'Opened emergency hotlines',
    'view.notifications' => 'Opened notifications',
    'view.profile' => 'Opened their profile',
    'map.route' => 'Used "Route to safety"',
    'map.test_point' => 'Practised with the test point',
    'hotline.call' => 'Tapped Call on a hotline',
    'hotline.text' => 'Tapped Text on a hotline',
    'hotline.copy' => 'Copied a hotline number',
];
const ANALYTICS_REPORT_TYPES = ['lost_id' => 'Lost or missing ID', 'unauthorized_scan' => "Scan they didn't make"];

/** Records one use of a portal feature. Never throws: analytics must not break a page. */
function analytics_track(mysqli $conn, string $event, ?int $userId): bool
{
    if (!isset(ANALYTICS_EVENTS[$event])) return false;
    try {
        $stmt = $conn->prepare('INSERT INTO usage_events (event, user_id) VALUES (?, ?)');
        $stmt->bind_param('si', $event, $userId);
        $stmt->execute();
        $stmt->close();
        return true;
    } catch (Throwable $error) {
        error_log('Usage tracking failed: ' . $error->getMessage());
        return false;
    }
}

/** Runs a prepared query and returns every row. */
function analytics_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if ($types !== '') $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** The value at percentile $p (0–100) of a list of numbers, or null for an empty list. */
function analytics_percentile(array $values, float $p): ?float
{
    if (!$values) return null;
    sort($values);
    $index = ($p / 100) * (count($values) - 1);
    $low = (int) floor($index);
    $high = (int) ceil($index);
    return (float) $values[$low] + ((float) $values[$high] - (float) $values[$low]) * ($index - $low);
}

/** "3h 57m", "45m", "under 1m". */
function analytics_duration(?float $seconds): string
{
    if ($seconds === null) return '—';
    $minutes = (int) round($seconds / 60);
    if ($minutes < 1) return 'under 1m';
    return $minutes >= 60 ? intdiv($minutes, 60) . 'h ' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) . 'm' : $minutes . 'm';
}

/** A share as "84%" (or "—" when there is nothing to divide). */
function analytics_percent(float $part, float $whole, int $decimals = 0): string
{
    return $whole > 0 ? number_format($part / $whole * 100, $decimals) . '%' : '—';
}

/**
 * The period to report on, from the page's query string: preset 7 / 30 / 90 days, "all" (since the first
 * gate tap or sign-up), or custom from–to dates. Periods over 92 days are grouped by week.
 */
function analytics_range(mysqli $conn, array $query): array
{
    $today = new DateTimeImmutable('today');
    $preset = (string) ($query['range'] ?? '30');
    $from = null;
    $to = $today;
    if ($preset === 'custom') {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($query['from'] ?? ''));
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($query['to'] ?? ''));
        if ($start && $end && $start <= $end && $start->diff($end)->days <= 731) {
            [$from, $to] = [$start, $end];
        } else {
            $preset = '30';
        }
    }
    if ($preset === 'all') {
        $first = $conn->query('SELECT LEAST(COALESCE((SELECT MIN(scanned_at) FROM rfid_scans), NOW()), COALESCE((SELECT MIN(created_at) FROM users WHERE deleted_at IS NULL), NOW())) AS first_day')->fetch_assoc()['first_day'] ?? null;
        $from = $first ? new DateTimeImmutable(substr((string) $first, 0, 10)) : $today;
        if ($from->diff($today)->days > 731) $from = $today->modify('-731 days');
    }
    if (!$from) {
        if (!in_array($preset, ['7', '30', '90'], true)) $preset = '30';
        $from = $today->modify('-' . ((int) $preset - 1) . ' days');
    }
    $days = $from->diff($to)->days + 1;
    $label = $preset === 'all' ? 'Since ' . $from->format('M j, Y') : $from->format('M j') . ' – ' . $to->format('M j, Y');
    return [
        'preset' => $preset,
        'from' => $from->format('Y-m-d 00:00:00'),
        'to' => $to->modify('+1 day')->format('Y-m-d 00:00:00'),
        'fromDate' => $from->format('Y-m-d'),
        'toDate' => $to->format('Y-m-d'),
        'days' => $days,
        'weekly' => $days > 92,
        'label' => $label,
    ];
}

/** The headline numbers for the period. */
function analytics_summary(mysqli $conn, string $from, string $to): array
{
    $scan = analytics_rows($conn, "SELECT COUNT(*) AS taps, COALESCE(SUM(result = 'recognized'), 0) AS recognized,
            COALESCE(SUM(result = 'unrecognized'), 0) AS unrecognized, COALESCE(SUM(result = 'flagged'), 0) AS flagged,
            COUNT(DISTINCT CASE WHEN result = 'recognized' THEN COALESCE(CONCAT('u', user_id), CONCAT('t', temporary_profile_id)) END) AS people
        FROM rfid_scans WHERE source = 'card' AND scanned_at >= ? AND scanned_at < ?", 'ss', [$from, $to])[0];
    $timings = array_map('floatval', array_column(analytics_rows($conn, 'SELECT processing_duration_ms AS ms FROM rfid_scans WHERE scanned_at >= ? AND scanned_at < ? AND processing_duration_ms IS NOT NULL', 'ss', [$from, $to]), 'ms'));
    $count = static fn(string $sql) => (int) (analytics_rows($conn, $sql, 'ss', [$from, $to])[0]['n'] ?? 0);
    return [
        'taps' => (int) $scan['taps'],
        'recognized' => (int) $scan['recognized'],
        'unrecognized' => (int) $scan['unrecognized'],
        'flagged' => (int) $scan['flagged'],
        'people' => (int) $scan['people'],
        'signups' => $count('SELECT COUNT(*) AS n FROM users WHERE deleted_at IS NULL AND created_at >= ? AND created_at < ?'),
        'signedIn' => $count("SELECT COUNT(DISTINCT username) AS n FROM authentication_attempts WHERE account_type = 'user' AND succeeded = 1 AND attempted_at >= ? AND attempted_at < ?"),
        'portalUsers' => $count('SELECT COUNT(DISTINCT user_id) AS n FROM usage_events WHERE user_id IS NOT NULL AND created_at >= ? AND created_at < ?'),
        'alerts' => $count('SELECT COUNT(*) AS n FROM campus_announcements WHERE created_at >= ? AND created_at < ?'),
        'scanMedianMs' => analytics_percentile($timings, 50),
        'scanP95Ms' => analytics_percentile($timings, 95),
        'timedScans' => count($timings),
    ];
}

/** Activity per day (or per week for long periods): people, taps, entries, exits, sign-ups, portal users. */
function analytics_timeline(mysqli $conn, array $range): array
{
    [$from, $to] = [$range['from'], $range['to']];
    $bucket = static fn(string $column) => $range['weekly'] ? "DATE(DATE_SUB({$column}, INTERVAL WEEKDAY({$column}) DAY))" : "DATE({$column})";
    $series = [];
    $cursor = new DateTimeImmutable($range['fromDate']);
    if ($range['weekly']) $cursor = $cursor->modify('-' . ((int) $cursor->format('N') - 1) . ' days');
    $end = new DateTimeImmutable($range['toDate']);
    while ($cursor <= $end) {
        $series[$cursor->format('Y-m-d')] = ['date' => $cursor->format('Y-m-d'), 'people' => 0, 'taps' => 0, 'recognized' => 0, 'entries' => 0, 'exits' => 0, 'signups' => 0, 'tempSignups' => 0, 'portal' => 0, 'scanMs' => null];
        $cursor = $cursor->modify($range['weekly'] ? '+7 days' : '+1 day');
    }
    $merge = static function (array $rows) use (&$series): void {
        foreach ($rows as $row) {
            if (!isset($series[$row['bucket']])) continue;
            foreach ($row as $key => $value) if ($key !== 'bucket') $series[$row['bucket']][$key] = (int) $value;
        }
    };
    $merge(analytics_rows($conn, 'SELECT ' . $bucket('scanned_at') . " AS bucket, COUNT(*) AS taps,
            COUNT(DISTINCT CASE WHEN result = 'recognized' THEN COALESCE(CONCAT('u', user_id), CONCAT('t', temporary_profile_id)) END) AS people, COALESCE(SUM(result = 'recognized'), 0) AS recognized,
            COALESCE(SUM(result = 'recognized' AND direction = 'entry'), 0) AS entries, COALESCE(SUM(result = 'recognized' AND direction = 'exit'), 0) AS exits
        FROM rfid_scans WHERE source = 'card' AND scanned_at >= ? AND scanned_at < ? GROUP BY bucket", 'ss', [$from, $to]));
    $merge(analytics_rows($conn, 'SELECT ' . $bucket('created_at') . ' AS bucket, COUNT(*) AS signups FROM users WHERE deleted_at IS NULL AND created_at >= ? AND created_at < ? GROUP BY bucket', 'ss', [$from, $to]));
    $merge(analytics_rows($conn, 'SELECT ' . $bucket('created_at') . ' AS bucket, COUNT(*) AS tempSignups FROM temporary_rfid_profiles WHERE created_at >= ? AND created_at < ? GROUP BY bucket', 'ss', [$from, $to]));
    $merge(analytics_rows($conn, 'SELECT ' . $bucket('created_at') . ' AS bucket, COUNT(DISTINCT user_id) AS portal FROM usage_events WHERE user_id IS NOT NULL AND created_at >= ? AND created_at < ? GROUP BY bucket', 'ss', [$from, $to]));
    // Typical (median) time to save a tap, per day or week: the scan speed trend.
    $saveTimes = [];
    foreach (analytics_rows($conn, 'SELECT ' . $bucket('scanned_at') . " AS bucket, processing_duration_ms AS ms FROM rfid_scans
        WHERE source = 'card' AND processing_duration_ms IS NOT NULL AND scanned_at >= ? AND scanned_at < ?", 'ss', [$from, $to]) as $row) $saveTimes[$row['bucket']][] = (float) $row['ms'];
    foreach ($saveTimes as $bucketKey => $times) if (isset($series[$bucketKey])) $series[$bucketKey]['scanMs'] = analytics_percentile($times, 50);
    return array_values($series);
}

/** Arrivals (entry taps) by weekday (0 = Monday) and hour. */
function analytics_heatmap(mysqli $conn, string $from, string $to): array
{
    $grid = array_fill(0, 7, array_fill(0, 24, 0));
    foreach (analytics_rows($conn, "SELECT WEEKDAY(scanned_at) AS wd, HOUR(scanned_at) AS hr, COUNT(*) AS n FROM rfid_scans
        WHERE source = 'card' AND result = 'recognized' AND direction = 'entry' AND scanned_at >= ? AND scanned_at < ? GROUP BY wd, hr", 'ss', [$from, $to]) as $row) {
        $grid[(int) $row['wd']][(int) $row['hr']] = (int) $row['n'];
    }
    return $grid;
}

/**
 * Visits, counted the same way as the dashboard: one visit per person per day; time between each entry and
 * the next exit adds to it; a repeat tap (same person, direction and gate within ANALYTICS_REPEAT_SECONDS)
 * is ignored; a past day that ends on an entry is a missing exit scan. Returns overall stay figures and
 * stays grouped by department and by year level (small groups merged).
 */
function analytics_visits(mysqli $conn, string $from, string $to): array
{
    // Temporary users count too: a person is their account, or their temporary-user record when they have no account.
    $rows = analytics_rows($conn, "SELECT COALESCE(CONCAT('u', s.user_id), CONCAT('t', s.temporary_profile_id)) AS person, s.direction, s.reader_location, UNIX_TIMESTAMP(s.scanned_at) AS ts, DATE(s.scanned_at) AS day,
            COALESCE(NULLIF(TRIM(u.department_course), ''), NULLIF(TRIM(tp.course), ''), 'Not set') AS department,
            COALESCE(u.year_level, tp.year_level) AS year_level, COALESCE(u.account_role, 'student') AS account_role, COALESCE(u.sex, tp.sex) AS sex
        FROM rfid_scans s LEFT JOIN users u ON u.id = s.user_id LEFT JOIN temporary_rfid_profiles tp ON tp.id = s.temporary_profile_id
        WHERE s.result = 'recognized' AND (s.user_id IS NOT NULL OR s.temporary_profile_id IS NOT NULL) AND s.scanned_at >= ? AND s.scanned_at < ?
        ORDER BY person, s.scanned_at, s.id", 'ss', [$from, $to]);
    $today = date('Y-m-d');
    $days = [];
    $previous = null;
    foreach ($rows as $row) {
        $direction = ($row['direction'] ?? 'entry') === 'exit' ? 'exit' : 'entry';
        $ts = (int) $row['ts'];
        if ($previous && $previous['user'] === $row['person'] && $previous['direction'] === $direction
            && $previous['reader'] === $row['reader_location'] && $ts - $previous['ts'] <= ANALYTICS_REPEAT_SECONDS) {
            $previous['ts'] = $ts;
            continue;
        }
        $previous = ['user' => $row['person'], 'direction' => $direction, 'reader' => $row['reader_location'], 'ts' => $ts];
        $key = $row['person'] . '|' . $row['day'];
        $days[$key] ??= ['user' => $row['person'], 'day' => $row['day'], 'open' => null, 'seconds' => 0, 'paired' => false, 'last' => null,
            'department' => $row['department'], 'sex' => ['male' => 'Male', 'female' => 'Female'][$row['sex'] ?? ''] ?? 'Not given',
            'year' => $row['account_role'] === 'employee' ? 'Employees' : ($row['year_level'] ? analytics_year_label((int) $row['year_level']) : 'Not set')];
        $visit = &$days[$key];
        if ($direction === 'entry') {
            $visit['open'] ??= $ts;
        } elseif ($visit['open'] !== null) {
            $stay = $ts - $visit['open'];
            if ($stay <= ANALYTICS_MAX_STAY_SECONDS) { $visit['seconds'] += $stay; $visit['paired'] = true; }
            $visit['open'] = null;
        }
        $visit['last'] = $direction;
        unset($visit);
    }
    $stays = array_values(array_filter($days, static fn($v) => $v['paired']));
    $missingExits = count(array_filter($days, static fn($v) => $v['day'] !== $today && $v['last'] === 'entry'));
    $entryDays = count(array_filter($days, static fn($v) => $v['paired'] || $v['last'] === 'entry'));
    $seconds = array_column($stays, 'seconds');
    return [
        'entries' => $entryDays,
        'visits' => count($stays),
        'missingExits' => $missingExits,
        'avgStay' => $seconds ? array_sum($seconds) / count($seconds) : null,
        'medianStay' => analytics_percentile($seconds, 50),
        'byDepartment' => analytics_group_stays($stays, 'department'),
        'byYear' => analytics_group_stays($stays, 'year'),
        'bySex' => analytics_group_stays($stays, 'sex'),
        'stayBuckets' => analytics_stay_buckets($seconds),
    ];
}

/**
 * Who the accounts and visitors are (by sex and, for campus safety staff, by assistance need), how many answered
 * those profile questions, and how each group read alerts. Counts and rates only; the page and CSV show groups under
 * ANALYTICS_MIN_GROUP people as "fewer than" (analytics_small()).
 */
function analytics_people(mysqli $conn, string $from, string $to, bool $withNeeds): array
{
    [$fromSql, $toSql] = [$conn->real_escape_string($from), $conn->real_escape_string($to)];
    $accounts = accessibility_mix($conn, "u.created_at < '{$toSql}'", $withNeeds);
    $visitors = accessibility_mix($conn, "EXISTS (SELECT 1 FROM rfid_scans s WHERE s.user_id = u.id AND s.result = 'recognized' AND s.direction = 'entry'
        AND s.scanned_at >= '{$fromSql}' AND s.scanned_at < '{$toSql}')", $withNeeds);
    // Temporary users who came to campus count among "came to campus" by sex (no account, no assistance data).
    $tempVisitors = $conn->query("SELECT COALESCE(SUM(t.sex = 'male'), 0) AS male, COALESCE(SUM(t.sex = 'female'), 0) AS female, COUNT(*) AS total,
            COALESCE(SUM(t.sex IN ('male', 'female', 'prefer_not')), 0) AS answered
        FROM temporary_rfid_profiles t
        WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)
          AND EXISTS (SELECT 1 FROM rfid_scans s WHERE s.temporary_profile_id = t.id AND s.result = 'recognized' AND s.direction = 'entry'
              AND s.scanned_at >= '{$fromSql}' AND s.scanned_at < '{$toSql}')")->fetch_assoc();
    $tMale = (int) $tempVisitors['male']; $tFemale = (int) $tempVisitors['female']; $tTotal = (int) $tempVisitors['total'];
    // Keep the account-only and temporary breakdowns so the page can show "accounts / temporary / total" side by side.
    $visitors['accountSex'] = $visitors['sex'];
    $visitors['accountTotal'] = (int) $visitors['total'];
    $visitors['tempSex'] = ['male' => $tMale, 'female' => $tFemale, 'unspecified' => max(0, $tTotal - $tMale - $tFemale)];
    $visitors['tempTotal'] = $tTotal;
    $visitors['sex']['male'] += $tMale;
    $visitors['sex']['female'] += $tFemale;
    $visitors['sex']['unspecified'] += max(0, $tTotal - $tMale - $tFemale);
    $visitors['total'] += $tTotal;
    $visitors['sexAnswered'] += (int) $tempVisitors['answered'];
    $groups = [];
    $add = static function (string $key, string $label, array $row) use (&$groups): void {
        $groups[$key] ??= ['label' => $label, 'people' => [], 'delivered' => 0, 'seen' => 0, 'opened' => 0, 'seconds' => []];
        $groups[$key]['people'][$row['user_id']] = true;
        $groups[$key]['delivered']++;
        if ($row['seconds'] !== null) { $groups[$key]['seen']++; $groups[$key]['seconds'][] = max(0, (int) $row['seconds']); }
        if ($row['opened']) $groups[$key]['opened']++;
    };
    foreach (analytics_rows($conn, "SELECT n.user_id, u.sex, TIMESTAMPDIFF(SECOND, n.created_at, n.seen_at) AS seconds, n.opened_at IS NOT NULL AS opened,
            EXISTS (SELECT 1 FROM user_accessibility ua WHERE ua.user_id = u.id AND ua.kind = 'need' AND ua.code <> 'prefer_not') AS needs
        FROM user_notifications n INNER JOIN campus_announcements a ON a.id = n.announcement_id INNER JOIN users u ON u.id = n.user_id
        WHERE a.created_at >= ? AND a.created_at < ?", 'ss', [$from, $to]) as $row) {
        $sex = in_array($row['sex'], ['male', 'female'], true) ? $row['sex'] : 'unspecified';
        $add('sex:' . $sex, ACCESSIBILITY_SEX_LABELS[$sex], $row);
        if ($withNeeds) $add('needs:' . ($row['needs'] ? 'yes' : 'no'), $row['needs'] ? 'Needs assistance' : 'No assistance needed', $row);
    }
    $order = ['sex:male', 'sex:female', 'sex:unspecified', 'needs:yes', 'needs:no'];
    $reading = [];
    foreach ($order as $key) {
        if (!isset($groups[$key])) continue;
        $group = $groups[$key];
        $reading[] = ['key' => $key, 'label' => $group['label'], 'people' => count($group['people']), 'delivered' => $group['delivered'], 'seen' => $group['seen'], 'opened' => $group['opened'],
            'medianSeenSeconds' => analytics_percentile($group['seconds'], 50), 'small' => count($group['people']) < ANALYTICS_MIN_GROUP];
    }
    return ['accounts' => $accounts, 'visitors' => $visitors, 'reading' => $reading, 'withNeeds' => $withNeeds];
}

/** A count for a group of people: "fewer than 5" when it could point to someone (1 to ANALYTICS_MIN_GROUP - 1). */
function analytics_small(int $count): string
{
    return $count > 0 && $count < ANALYTICS_MIN_GROUP ? 'fewer than ' . ANALYTICS_MIN_GROUP : number_format($count);
}

/** Completed visits by length, for the "How long people stay" chart. */
const ANALYTICS_STAY_BUCKETS = [['Under 30 min', 1800], ['30 min–1 h', 3600], ['1–2 h', 7200], ['2–4 h', 14400], ['4–6 h', 21600], ['6–8 h', 28800], ['8 h or more', PHP_INT_MAX]];

function analytics_stay_buckets(array $seconds): array
{
    $counts = array_fill(0, count(ANALYTICS_STAY_BUCKETS), 0);
    foreach ($seconds as $value) foreach (ANALYTICS_STAY_BUCKETS as $index => [, $limit]) if ($value < $limit) { $counts[$index]++; break; }
    return array_map(static fn($bucket, $count) => ['label' => $bucket[0], 'count' => $count], ANALYTICS_STAY_BUCKETS, $counts);
}

function analytics_year_label(int $year): string
{
    return [1 => '1st year', 2 => '2nd year', 3 => '3rd year', 4 => '4th year', 5 => '5th year'][$year] ?? 'Not set';
}

/**
 * Stays grouped by one field. Groups with fewer than ANALYTICS_MIN_GROUP different people are merged into
 * "Smaller groups"; if even that is too small it is left out and only counted in 'hiddenPeople'.
 */
function analytics_group_stays(array $stays, string $field): array
{
    $groups = [];
    foreach ($stays as $stay) {
        $groups[$stay[$field]]['people'][$stay['user']] = true;
        $groups[$stay[$field]]['seconds'][] = $stay['seconds'];
    }
    $shown = [];
    $small = ['people' => [], 'seconds' => []];
    foreach ($groups as $name => $group) {
        if (count($group['people']) >= ANALYTICS_MIN_GROUP) {
            $shown[] = analytics_group_row((string) $name, $group['people'], $group['seconds']);
        } else {
            $small['people'] += $group['people'];
            $small['seconds'] = array_merge($small['seconds'], $group['seconds']);
        }
    }
    usort($shown, static fn($a, $b) => $b['visits'] <=> $a['visits'] ?: strcmp($a['name'], $b['name']));
    $hiddenPeople = 0;
    if ($small['people']) {
        if (count($small['people']) >= ANALYTICS_MIN_GROUP) $shown[] = analytics_group_row('Smaller groups', $small['people'], $small['seconds']) + ['merged' => true];
        else $hiddenPeople = count($small['people']);
    }
    return ['rows' => $shown, 'hiddenPeople' => $hiddenPeople];
}

function analytics_group_row(string $name, array $people, array $seconds): array
{
    return ['name' => $name, 'people' => count($people), 'visits' => count($seconds), 'avgStay' => array_sum($seconds) / max(1, count($seconds)), 'medianStay' => analytics_percentile($seconds, 50)];
}

/** Sign-up funnel and account mix as of the end of the period, plus the account count before it began. */
function analytics_adoption(mysqli $conn, string $from, string $to): array
{
    $row = analytics_rows($conn, "SELECT COUNT(*) AS registered, COALESCE(SUM(email_verified_at IS NOT NULL), 0) AS verified,
            COALESCE(SUM(rfid_number IS NOT NULL AND rfid_number <> ''), 0) AS card_linked,
            COALESCE(SUM(account_role = 'employee'), 0) AS employees, COALESCE(SUM(role_request_status = 'pending'), 0) AS pending_roles,
            COALESCE(SUM(EXISTS (SELECT 1 FROM rfid_scans s WHERE s.source = 'card' AND s.user_id = u.id AND s.result = 'recognized' AND s.scanned_at < ?)), 0) AS tapped,
            COALESCE(SUM(created_at < ?), 0) AS before_period
        FROM users u WHERE deleted_at IS NULL AND created_at < ?", 'sss', [$to, $from, $to])[0];
    $activeIds = analytics_rows($conn, "SELECT COUNT(*) AS n FROM users u WHERE u.deleted_at IS NULL AND u.created_at < ? AND (
            EXISTS (SELECT 1 FROM usage_events e WHERE e.user_id = u.id AND e.created_at >= ? AND e.created_at < ?)
            OR EXISTS (SELECT 1 FROM authentication_attempts a WHERE a.account_type = 'user' AND a.succeeded = 1 AND a.username = u.username AND a.attempted_at >= ? AND a.attempted_at < ?))",
        'sssss', [$to, $from, $to, $from, $to])[0]['n'] ?? 0;
    // Temporary cards: a card given a profile before it was registered, not (yet) linked to an account.
    $tempCards = (int) (analytics_rows($conn, "SELECT COUNT(*) AS n FROM temporary_rfid_profiles t
        WHERE t.created_at < ? AND NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)", 's', [$to])[0]['n'] ?? 0);
    $tempTapped = (int) (analytics_rows($conn, "SELECT COUNT(*) AS n FROM temporary_rfid_profiles t
        WHERE t.created_at < ? AND NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)
          AND EXISTS (SELECT 1 FROM rfid_scans s WHERE s.temporary_profile_id = t.id AND s.result = 'recognized' AND s.scanned_at < ?)", 'ss', [$to, $to])[0]['n'] ?? 0);
    $registered = (int) $row['registered'];
    return [
        'registered' => $registered,
        'verified' => (int) $row['verified'],
        'cardLinked' => (int) $row['card_linked'],
        'tapped' => (int) $row['tapped'],
        'active' => (int) $activeIds,
        'employees' => (int) $row['employees'],
        'students' => $registered - (int) $row['employees'],
        'pendingRoles' => (int) $row['pending_roles'],
        'beforePeriod' => (int) $row['before_period'],
        'tempCards' => $tempCards,
        'tempTapped' => $tempTapped,
    ];
}

/** Per gate reader: taps, recognition, repeat taps and how long saving a scan took. */
function analytics_readers(mysqli $conn, string $from, string $to): array
{
    $rows = analytics_rows($conn, "SELECT COALESCE(NULLIF(TRIM(reader_location), ''), 'Unnamed reader') AS reader, result, processing_duration_ms AS ms,
            TIMESTAMPDIFF(SECOND, LAG(scanned_at) OVER (PARTITION BY rfid_number, reader_location, COALESCE(direction, '') ORDER BY scanned_at, id), scanned_at) AS since_previous
        FROM rfid_scans WHERE source = 'card' AND scanned_at >= ? AND scanned_at < ?", 'ss', [$from, $to]);
    $readers = [];
    foreach ($rows as $row) {
        $reader = &$readers[$row['reader']];
        $reader['name'] = $row['reader'];
        $reader['taps'] = ($reader['taps'] ?? 0) + 1;
        foreach (['recognized', 'unrecognized', 'flagged'] as $result) $reader[$result] = ($reader[$result] ?? 0) + ($row['result'] === $result ? 1 : 0);
        $reader['repeats'] = ($reader['repeats'] ?? 0) + ($row['since_previous'] !== null && (int) $row['since_previous'] <= ANALYTICS_REPEAT_SECONDS ? 1 : 0);
        if ($row['ms'] !== null) $reader['ms'][] = (float) $row['ms'];
        unset($reader);
    }
    foreach ($readers as &$reader) {
        $reader['medianMs'] = analytics_percentile($reader['ms'] ?? [], 50);
        $reader['p95Ms'] = analytics_percentile($reader['ms'] ?? [], 95);
        unset($reader['ms']);
    }
    unset($reader);
    usort($readers, static fn($a, $b) => $b['taps'] <=> $a['taps']);
    return $readers;
}

/**
 * Offline scanning speed: taps saved on a device (SQLite in the browser) and synced to the database later.
 * deviceSave = how long saving a tap on the device took (ms); delay = from the tap until it was in the
 * database (seconds, includes any time without internet); serverSave = the server's save time per synced tap (ms).
 */
function analytics_offline_scans(mysqli $conn, string $from, string $to): array
{
    $device = $server = $delay = [];
    foreach (analytics_rows($conn, 'SELECT device_save_ms, sync_server_ms, TIMESTAMPDIFF(SECOND, scanned_at, synced_at) AS delay_seconds
        FROM rfid_scans WHERE synced_at IS NOT NULL AND scanned_at >= ? AND scanned_at < ?', 'ss', [$from, $to]) as $row) {
        if ($row['device_save_ms'] !== null) $device[] = (float) $row['device_save_ms'];
        if ($row['sync_server_ms'] !== null) $server[] = (float) $row['sync_server_ms'];
        $delay[] = max(0, (int) $row['delay_seconds']);
    }
    $stats = static fn(array $values): array => ['median' => analytics_percentile($values, 50), 'p95' => analytics_percentile($values, 95), 'max' => $values ? (float) max($values) : null];
    return [
        'scans' => count($delay),
        'withinMinute' => count(array_filter($delay, static fn($seconds) => $seconds <= 60)),
        'deviceSave' => $stats($device),
        'serverSave' => $stats($server),
        'delaySeconds' => $stats($delay),
    ];
}

/**
 * Alerts by type with delivery, how many were seen (shown in the notification list or bell) and opened (clicked), and how
 * fast; emergencies and safety reports. "Mark all as read" counts as neither.
 */
function analytics_alerts(mysqli $conn, string $from, string $to): array
{
    $types = [];
    foreach (analytics_rows($conn, 'SELECT alert_type, COUNT(*) AS alerts, COALESCE(SUM(app_count), 0) AS app, COALESCE(SUM(recipient_count), 0) AS emails,
            COALESCE(SUM(sent_count), 0) AS sent, COALESCE(SUM(failed_count), 0) AS failed,
            COALESCE(SUM(sms_count), 0) AS texts, COALESCE(SUM(sms_sent), 0) AS textsSent, COALESCE(SUM(sms_failed), 0) AS textsFailed
        FROM campus_announcements WHERE created_at >= ? AND created_at < ? GROUP BY alert_type', 'ss', [$from, $to]) as $row) {
        $type = (string) $row['alert_type'];
        $types[$type] = ['alert_type' => $type, 'label' => ALERT_TYPES[$type]['label'] ?? ucfirst($type), 'seen' => 0, 'opened' => 0, 'delivered' => 0]
            + array_map('intval', array_diff_key($row, ['alert_type' => true]));
    }
    foreach (analytics_rows($conn, 'SELECT a.alert_type, COUNT(*) AS delivered, COALESCE(SUM(n.seen_at IS NOT NULL), 0) AS seen_count, COALESCE(SUM(n.opened_at IS NOT NULL), 0) AS opened_count
        FROM user_notifications n INNER JOIN campus_announcements a ON a.id = n.announcement_id
        WHERE a.created_at >= ? AND a.created_at < ? GROUP BY a.alert_type', 'ss', [$from, $to]) as $row) {
        if (!isset($types[$row['alert_type']])) continue;
        $types[$row['alert_type']]['delivered'] = (int) $row['delivered'];
        $types[$row['alert_type']]['seen'] = (int) $row['seen_count'];
        $types[$row['alert_type']]['opened'] = (int) $row['opened_count'];
    }
    $seenSeconds = $openSeconds = [];
    foreach (analytics_rows($conn, 'SELECT TIMESTAMPDIFF(SECOND, n.created_at, n.seen_at) AS seen, TIMESTAMPDIFF(SECOND, n.created_at, n.opened_at) AS opened
        FROM user_notifications n INNER JOIN campus_announcements a ON a.id = n.announcement_id
        WHERE a.created_at >= ? AND a.created_at < ? AND (n.seen_at IS NOT NULL OR n.opened_at IS NOT NULL)', 'ss', [$from, $to]) as $row) {
        if ($row['seen'] !== null) $seenSeconds[] = max(0, (int) $row['seen']);
        if ($row['opened'] !== null) $openSeconds[] = max(0, (int) $row['opened']);
    }
    $order = array_keys(ALERT_TYPES);
    uasort($types, static fn($a, $b) => array_search($a['alert_type'], $order, true) <=> array_search($b['alert_type'], $order, true));

    // Emergency mode: each start paired with the next end.
    $emergencies = 0;
    $durations = [];
    $startedAt = null;
    foreach (analytics_rows($conn, "SELECT action, created_at FROM admin_audit_logs WHERE action IN ('campus_emergency_started', 'campus_emergency_ended')
        AND created_at >= ? AND created_at < ? ORDER BY created_at, id", 'ss', [$from, $to]) as $row) {
        if ($row['action'] === 'campus_emergency_started') { $emergencies++; $startedAt = $row['created_at']; continue; }
        if ($startedAt) { $durations[] = strtotime($row['created_at']) - strtotime($startedAt); $startedAt = null; }
    }

    $reports = [];
    foreach (analytics_rows($conn, 'SELECT report_type, status, COUNT(*) AS n FROM security_reports WHERE created_at >= ? AND created_at < ? GROUP BY report_type, status', 'ss', [$from, $to]) as $row) {
        $type = $row['report_type'];
        $reports[$type] ??= ['label' => ANALYTICS_REPORT_TYPES[$type] ?? ucfirst(str_replace('_', ' ', $type)), 'open' => 0, 'resolved' => 0, 'total' => 0];
        $reports[$type][$row['status'] === 'open' ? 'open' : 'resolved'] += (int) $row['n'];
        $reports[$type]['total'] += (int) $row['n'];
    }
    return [
        'types' => array_values($types),
        'medianSeenSeconds' => analytics_percentile($seenSeconds, 50),
        'medianOpenSeconds' => analytics_percentile($openSeconds, 50),
        'emergencies' => $emergencies,
        'emergencyMedianSeconds' => analytics_percentile($durations, 50),
        'reports' => array_values($reports),
    ];
}

/**
 * How fast and how well alerts went out on each channel (in the app, push, email, text), timed from pressing Send,
 * plus how many active accounts each channel can reach right now. Totals and times only.
 */
function analytics_delivery(mysqli $conn, string $from, string $to): array
{
    $times = ['app' => [], 'push' => [], 'pushReach' => [], 'email' => [], 'sms' => [], 'out' => [], 'reach' => []];
    $totals = array_fill_keys(['app', 'pushes', 'pushSent', 'pushReached', 'emails', 'sent', 'failed', 'texts', 'textsSent', 'textsFailed', 'reached', 'lost', 'tracking'], 0);
    foreach (analytics_rows($conn, 'SELECT app_count, recipient_count, sent_count, failed_count, sms_count, sms_sent, sms_failed, sms_reached, sms_lost, push_count, push_sent,
            app_ms, push_ms, email_ms, sms_ms, sms_out_seconds, sms_reach_seconds, sms_track IS NOT NULL AS tracking
        FROM campus_announcements WHERE created_at >= ? AND created_at < ?', 'ss', [$from, $to]) as $row) {
        foreach (['app' => 'app_count', 'emails' => 'recipient_count', 'sent' => 'sent_count', 'failed' => 'failed_count', 'texts' => 'sms_count', 'textsSent' => 'sms_sent',
                  'textsFailed' => 'sms_failed', 'reached' => 'sms_reached', 'lost' => 'sms_lost', 'pushes' => 'push_count', 'pushSent' => 'push_sent'] as $key => $column) $totals[$key] += (int) $row[$column];
        if ($row['tracking']) $totals['tracking'] += max(0, (int) $row['sms_sent'] - (int) $row['sms_reached'] - (int) $row['sms_lost']);
        foreach (['app' => 'app_ms', 'push' => 'push_ms', 'email' => 'email_ms', 'sms' => 'sms_ms'] as $key => $column) if ($row[$column] !== null) $times[$key][] = (float) $row[$column];
        if ($row['sms_out_seconds'] !== null) $times['out'][] = (float) $row['sms_out_seconds'] * 1000;
        if ($row['sms_reach_seconds'] !== null) $times['reach'][] = (float) $row['sms_reach_seconds'] * 1000;
    }
    // Push receipts: phones confirming an alert arrived, and how long after sending.
    foreach (analytics_rows($conn, 'SELECT r.delay_ms FROM push_receipts r JOIN campus_announcements c ON c.id = r.announcement_id WHERE c.created_at >= ? AND c.created_at < ?', 'ss', [$from, $to]) as $row) {
        $totals['pushReached']++;
        $times['pushReach'][] = (float) $row['delay_ms'];
    }
    $speed = [];
    foreach ($times as $key => $values) $speed[$key] = ['median' => analytics_percentile($values, 50), 'p95' => analytics_percentile($values, 95), 'alerts' => count($values)];

    // Reach right now: active accounts, those with email alerts on, and those with a usable mobile number.
    $people = $emailOn = $phones = $app = 0;
    foreach (analytics_rows($conn, 'SELECT u.phone, ' . alert_email_where() . ' AS email_on, ' . alert_push_where() . ' AS push_on FROM users u WHERE ' . alert_active_where()) as $row) {
        $people++;
        if ($row['email_on']) $emailOn++;
        if ($row['push_on']) $app++;
        if (campus_sms_number((string) $row['phone']) !== null) $phones++;
    }
    return ['totals' => $totals, 'speed' => $speed, 'coverage' => ['people' => $people, 'push' => $app, 'email' => $emailOn, 'sms' => $phones]];
}

/** Uses of each tracked portal feature, and when tracking began. */
function analytics_features(mysqli $conn, string $from, string $to): array
{
    $counts = [];
    foreach (analytics_rows($conn, 'SELECT event, COUNT(*) AS uses, COUNT(DISTINCT user_id) AS people FROM usage_events WHERE created_at >= ? AND created_at < ? GROUP BY event', 'ss', [$from, $to]) as $row) {
        $counts[$row['event']] = ['uses' => (int) $row['uses'], 'people' => (int) $row['people']];
    }
    $events = [];
    foreach (ANALYTICS_EVENTS as $key => $label) $events[] = ['event' => $key, 'label' => $label] + ($counts[$key] ?? ['uses' => 0, 'people' => 0]);
    $since = $conn->query('SELECT MIN(created_at) AS first_event FROM usage_events')->fetch_assoc()['first_event'] ?? null;
    return ['events' => $events, 'trackingSince' => $since];
}

/** Everything the Analytics page shows, for one period. */
function analytics_report(mysqli $conn, array $range, bool $withNeeds = false): array
{
    [$from, $to] = [$range['from'], $range['to']];
    return [
        'summary' => analytics_summary($conn, $from, $to),
        'timeline' => analytics_timeline($conn, $range),
        'heatmap' => analytics_heatmap($conn, $from, $to),
        'visits' => analytics_visits($conn, $from, $to),
        'adoption' => analytics_adoption($conn, $from, $to),
        'readers' => analytics_readers($conn, $from, $to),
        'offline' => analytics_offline_scans($conn, $from, $to),
        'alerts' => analytics_alerts($conn, $from, $to),
        'delivery' => analytics_delivery($conn, $from, $to),
        'features' => analytics_features($conn, $from, $to),
        'people' => analytics_people($conn, $from, $to, $withNeeds),
        'usability' => sus_summary($conn, $from, $to),
        'geofence' => analytics_geofence($conn, $from, $to),
    ];
}

/**
 * Automatic phone presence at the campus boundary: each linked phone that crosses the geofence records an
 * "inside" (entry) or "outside" (exit) event (includes/presence.php). Counts only, no location.
 */
function analytics_geofence(mysqli $conn, string $from, string $to): array
{
    $row = analytics_rows($conn, 'SELECT COUNT(*) AS events, COALESCE(SUM(inside = 1), 0) AS entries, COALESCE(SUM(inside = 0), 0) AS exits, COUNT(DISTINCT user_id) AS people
        FROM user_geo_events WHERE started_at >= ? AND started_at < ?', 'ss', [$from, $to])[0] ?? [];
    return ['events' => (int) ($row['events'] ?? 0), 'entries' => (int) ($row['entries'] ?? 0), 'exits' => (int) ($row['exits'] ?? 0), 'people' => (int) ($row['people'] ?? 0)];
}

/** The report as CSV rows (section, item, measure, value): totals only, ready for a thesis appendix. */
function analytics_csv_rows(array $range, array $report): array
{
    $rows = [['Campus Presence analytics', $range['label'], 'Generated ' . date('Y-m-d H:i'), 'Groups under ' . ANALYTICS_MIN_GROUP . ' people are merged or hidden']];
    $add = static function (string $section, string $item, string $measure, $value) use (&$rows): void { $rows[] = [$section, $item, $measure, $value === null ? '' : $value]; };
    $s = $report['summary'];
    foreach (['people' => 'Different people on campus', 'taps' => 'Gate taps', 'recognized' => 'Taps matching a registered card', 'unrecognized' => 'Unregistered-card taps', 'flagged' => 'Flagged (missing ID) taps',
              'signups' => 'New sign-ups', 'signedIn' => 'Accounts that signed in', 'portalUsers' => 'Accounts that used the portal', 'alerts' => 'Alerts sent'] as $key => $label) $add('Overview', $label, 'count', $s[$key]);
    $add('Overview', 'Scan save time', 'median ms', $s['scanMedianMs'] !== null ? round($s['scanMedianMs'], 1) : null);
    $add('Overview', 'Scan save time', '95th percentile ms', $s['scanP95Ms'] !== null ? round($s['scanP95Ms'], 1) : null);
    foreach ($report['timeline'] as $point) {
        foreach (['people' => 'Different people', 'taps' => 'Gate taps', 'entries' => 'Entries', 'exits' => 'Exits', 'signups' => 'Sign-ups', 'tempSignups' => 'Temporary cards added', 'portal' => 'Portal users'] as $key => $label) {
            $add($range['weekly'] ? 'Weekly activity' : 'Daily activity', $point['date'], $label, $point[$key]);
        }
    }
    $days = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    foreach ($report['heatmap'] as $day => $hours) foreach ($hours as $hour => $count) if ($count) $add('Arrivals by day and hour', $days[$day] . ' ' . str_pad((string) $hour, 2, '0', STR_PAD_LEFT) . ':00', 'entries', $count);
    $v = $report['visits'];
    $add('Visits', 'Completed visits', 'count', $v['visits']);
    $add('Visits', 'Entries without a matching exit', 'count', $v['missingExits']);
    $add('Visits', 'Average stay', 'minutes', $v['avgStay'] !== null ? round($v['avgStay'] / 60, 1) : null);
    $add('Visits', 'Median stay', 'minutes', $v['medianStay'] !== null ? round($v['medianStay'] / 60, 1) : null);
    foreach ($v['stayBuckets'] as $bucket) $add('Visit length', $bucket['label'], 'visits', $bucket['count']);
    foreach ($report['timeline'] as $point) {
        if ($point['taps']) $add($range['weekly'] ? 'Weekly scan quality' : 'Daily scan quality', $point['date'], 'card-match %', round($point['recognized'] / $point['taps'] * 100, 1));
        if ($point['scanMs'] !== null) $add($range['weekly'] ? 'Weekly scan quality' : 'Daily scan quality', $point['date'], 'median save ms', round($point['scanMs'], 1));
    }
    foreach (['byDepartment' => 'Stay by department', 'byYear' => 'Stay by year level', 'bySex' => 'Stay by sex'] as $key => $section) {
        foreach ($v[$key]['rows'] as $group) {
            $add($section, $group['name'], 'people', $group['people']);
            $add($section, $group['name'], 'visits', $group['visits']);
            $add($section, $group['name'], 'average stay minutes', round($group['avgStay'] / 60, 1));
        }
    }
    $people = $report['people'];
    $small = static fn(int $n) => $n > 0 && $n < ANALYTICS_MIN_GROUP ? '<' . ANALYTICS_MIN_GROUP : $n;
    foreach (['accounts' => 'accounts', 'visitors' => 'people who came to campus'] as $set => $measure) {
        foreach (ACCESSIBILITY_SEX_LABELS as $key => $label) $add('People by sex', $label, $measure, $people[$set]['sex'][$key]);
        if ($people['withNeeds']) {
            $add('People needing assistance', 'Any assistance need', $measure, $small($people[$set]['anyNeed']));
            foreach ($people[$set]['needs'] as $code => $count) $add('People needing assistance', ASSISTANCE_NEEDS[$code], $measure, $small($count));
            foreach ($people[$set]['pwd'] as $code => $count) $add('PWD types', PWD_TYPES[$code], $measure, $small($count));
        }
    }
    // Came to campus, split into account holders and temporary users (cards that worked before registering).
    foreach (ACCESSIBILITY_SEX_LABELS as $key => $label) {
        $add('Came to campus by sex', $label, 'account holders', $people['visitors']['accountSex'][$key]);
        $add('Came to campus by sex', $label, 'temporary users', $people['visitors']['tempSex'][$key]);
    }
    $add('Came to campus totals', 'Everyone who came', 'account holders', $people['visitors']['accountTotal']);
    $add('Came to campus totals', 'Everyone who came', 'temporary users', $people['visitors']['tempTotal']);
    $add('Came to campus totals', 'Everyone who came', 'total', $people['visitors']['total']);
    $add('Profile answers', 'Said their sex (or prefer not to say)', 'accounts', $people['accounts']['sexAnswered']);
    $add('Profile answers', 'Answered the assistance question', 'accounts', $people['accounts']['needsAnswered']);
    foreach ($people['reading'] as $group) {
        if ($group['small']) { $add('Alert reading by group', $group['label'], 'people', '<' . ANALYTICS_MIN_GROUP); continue; }
        $add('Alert reading by group', $group['label'], 'alerts delivered in the app', $group['delivered']);
        $add('Alert reading by group', $group['label'], 'alerts seen', $group['seen']);
        $add('Alert reading by group', $group['label'], 'alerts opened', $group['opened']);
        $add('Alert reading by group', $group['label'], 'median minutes until seen', $group['medianSeenSeconds'] !== null ? round($group['medianSeenSeconds'] / 60, 1) : null);
    }
    $u = $report['usability'];
    $add('Usability (SUS)', 'All answers', 'responses', $u['responses']);
    if ($u['responses']) {
        $add('Usability (SUS)', 'All answers', 'mean score (0-100)', round($u['mean'], 1));
        $add('Usability (SUS)', 'All answers', 'median score', round($u['median'], 1));
        $add('Usability (SUS)', 'All answers', 'standard deviation', $u['sd'] !== null ? round($u['sd'], 1) : null);
        $add('Usability (SUS)', 'All answers', 'grade', sus_grade($u['mean']));
        $add('Usability (SUS)', 'All answers', 'responses at or above 68 (average)', $u['aboveAverage']);
        foreach ($u['bands'] as $band => $count) $add('Usability (SUS)', 'Grade ' . $band, 'responses', $count);
        foreach ($u['groups'] as $group) {
            $add('Usability (SUS)', $group['label'], 'responses', $group['small'] ? '<' . ANALYTICS_MIN_GROUP : $group['responses']);
            if (!$group['small']) $add('Usability (SUS)', $group['label'], 'mean score', round($group['mean'], 1));
        }
        foreach ($u['items'] as $item) $add('Usability (SUS) statements', 'Q' . $item['number'] . ': ' . $item['text'], 'average answer (1-5)', round($item['mean'], 2));
    }
    foreach (['registered' => 'Registered accounts', 'verified' => 'Verified their email', 'cardLinked' => 'Linked an RFID card', 'tapped' => 'Tapped at a gate at least once',
              'active' => 'Active in this period', 'students' => 'Student accounts', 'employees' => 'Employee accounts', 'pendingRoles' => 'Role requests waiting',
              'tempCards' => 'Temporary cards (not yet registered)', 'tempTapped' => 'Temporary cards that tapped in'] as $key => $label) $add('Adoption', $label, 'count', $report['adoption'][$key]);
    foreach ($report['readers'] as $reader) {
        foreach (['taps' => 'taps', 'recognized' => 'recognized', 'unrecognized' => 'unrecognized', 'flagged' => 'flagged', 'repeats' => 'repeat taps'] as $key => $label) $add('Gate readers', $reader['name'], $label, $reader[$key]);
        $add('Gate readers', $reader['name'], 'median save ms', $reader['medianMs'] !== null ? round($reader['medianMs'], 1) : null);
        $add('Gate readers', $reader['name'], '95th percentile save ms', $reader['p95Ms'] !== null ? round($reader['p95Ms'], 1) : null);
    }
    foreach ($report['alerts']['types'] as $type) {
        foreach (['alerts' => 'alerts sent', 'app' => 'in-app recipients', 'seen' => 'seen in the app', 'opened' => 'opened in the app', 'emails' => 'emails attempted', 'sent' => 'emails delivered', 'failed' => 'emails failed',
                  'texts' => 'texts attempted', 'textsSent' => 'texts sent', 'textsFailed' => 'texts failed'] as $key => $label) $add('Alerts', $type['label'], $label, $type[$key]);
    }
    $o = $report['offline'];
    $add('Offline scanning', 'Taps saved on a device and synced', 'count', $o['scans']);
    $add('Offline scanning', 'Taps synced within a minute (device was already online)', 'count', $o['withinMinute']);
    foreach (['deviceSave' => ['Saving a tap on the device (SQLite)', 'ms', 1], 'delaySeconds' => ['How long offline before syncing', 'seconds', 1], 'serverSave' => ['Server saving a synced tap', 'ms', 1]] as $key => [$label, $unit, $round]) {
        foreach (['median' => 'median', 'p95' => '95th percentile', 'max' => 'slowest'] as $stat => $statLabel) {
            $add('Offline scanning', $label, $statLabel . ' ' . $unit, $o[$key][$stat] !== null ? round($o[$key][$stat], $round) : null);
        }
    }
    $g = $report['geofence'];
    $add('Phone geofence', 'Entries (phone crossed into campus)', 'count', $g['entries']);
    $add('Phone geofence', 'Exits (phone crossed out)', 'count', $g['exits']);
    $add('Phone geofence', 'Linked phones', 'count', $g['people']);
    $d = $report['delivery'];
    foreach (['app' => 'In the app', 'email' => 'Email (last one sent)', 'sms' => 'Text (handed to the phone)', 'out' => 'Text (left the phone)', 'reach' => 'Text (reached the last phone)'] as $key => $label) {
        $add('Delivery speed', $label, 'median ms from pressing Send', $d['speed'][$key]['median'] !== null ? round($d['speed'][$key]['median']) : null);
        $add('Delivery speed', $label, '95th percentile ms', $d['speed'][$key]['p95'] !== null ? round($d['speed'][$key]['p95']) : null);
        $add('Delivery speed', $label, 'alerts timed', $d['speed'][$key]['alerts']);
    }
    foreach (['reached' => 'texts reached phones', 'lost' => 'texts failed on the phone', 'tracking' => 'texts still waiting for a report'] as $key => $label) $add('Delivery', 'Text messages', $label, $d['totals'][$key]);
    $add('Reach', 'Active accounts', 'count', $d['coverage']['people']);
    $add('Reach', 'Email alerts on', 'count', $d['coverage']['email']);
    $add('Reach', 'Valid mobile number', 'count', $d['coverage']['sms']);
    $add('Alerts', 'All alerts', 'median minutes until seen', $report['alerts']['medianSeenSeconds'] !== null ? round($report['alerts']['medianSeenSeconds'] / 60, 1) : null);
    $add('Alerts', 'All alerts', 'median minutes until opened', $report['alerts']['medianOpenSeconds'] !== null ? round($report['alerts']['medianOpenSeconds'] / 60, 1) : null);
    $add('Emergencies', 'Emergency mode', 'times started', $report['alerts']['emergencies']);
    $add('Emergencies', 'Emergency mode', 'median minutes active', $report['alerts']['emergencyMedianSeconds'] !== null ? round($report['alerts']['emergencyMedianSeconds'] / 60, 1) : null);
    foreach ($report['alerts']['reports'] as $type) {
        $add('Safety reports', $type['label'], 'open', $type['open']);
        $add('Safety reports', $type['label'], 'resolved', $type['resolved']);
    }
    foreach ($report['features']['events'] as $event) {
        $add('Feature use', $event['label'], 'uses', $event['uses']);
        $add('Feature use', $event['label'], 'different people', $event['people']);
    }
    return $rows;
}
