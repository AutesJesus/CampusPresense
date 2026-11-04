<?php
// Audience rules and delivery for campus alerts, shared by the admin page and its tests.
// Every alert is delivered in the app to the whole audience; email goes only to the
// people in that audience who turned on email notifications; a text message (SMS) goes to
// everyone in the audience with a phone number when the admin ticks SMS.

const ALERT_TYPES = [
    'announcement' => ['label' => 'Announcement', 'prefix' => '', 'hint' => 'General news and reminders', 'tone' => 'info'],
    'event' => ['label' => 'Event', 'prefix' => '[Event] ', 'hint' => 'Activities, schedules and gatherings', 'tone' => 'info'],
    'security' => ['label' => 'Security advisory', 'prefix' => '[Security] ', 'hint' => 'Safety notices and warnings', 'tone' => 'warn'],
    'emergency' => ['label' => 'Emergency', 'prefix' => '[EMERGENCY] ', 'hint' => 'Urgent action required now', 'tone' => 'danger'],
];
// A person counts as on campus when their latest gate scan is an entry from the last 16 hours.
// A rolling window (not "today") keeps late-evening entries on campus past midnight, while
// people who forgot to scan out stop counting as present overnight.
const ALERT_PRESENCE_HOURS = 16;
const ALERT_LOCATIONS = [
    'all' => ['label' => 'Everyone', 'hint' => 'On and off campus'],
    'on_campus' => ['label' => 'On campus now', 'hint' => 'Scanned in (or seen inside by their phone) within the last 16 hours and not out since'],
    'off_campus' => ['label' => 'Off campus', 'hint' => 'Everyone not on campus now'],
    'custom' => ['label' => 'Custom', 'hint' => 'Choose by course, year level, role, place or building, or pick specific people'],
];
const ALERT_CUSTOM_MAX_PEOPLE = 500;
const ALERT_ROLES = [
    'all' => 'All roles',
    'student' => 'Students',
    'employee' => 'Employees',
];
const ALERT_EMAIL_FOOTER = "\n\n—\nYou are receiving this because campus notifications are turned on for your Campus Presence account. You can change this in your profile settings.";

/**
 * SQL that is true when a user is on campus right now (see ALERT_PRESENCE_HOURS). The newest sign wins:
 * - the last recognized gate scan is an entry within the window, and their phone (if linked, see includes/presence.php)
 *   hasn't been outside the fence since; or
 * - their linked phone's latest side is inside, it got there no earlier than their last scan (walked in without
 *   scanning, or after scanning out) and was heard within the window.
 * So a missed exit scan is fixed by the phone leaving the fence, and a missed entry scan by the phone arriving.
 */
function alert_on_campus_sql(string $userAlias = 'u'): string
{
    $hours = (int) ALERT_PRESENCE_HOURS;
    $phoneHours = (int) PRESENCE_PHONE_FRESH_HOURS; // on campus by the phone alone: only while it keeps checking in
    $lastScanAt = "(SELECT MAX(s2.scanned_at) FROM rfid_scans s2 WHERE s2.user_id = {$userAlias}.id AND s2.result = 'recognized')";
    $latestGeo = "(SELECT g2.id FROM user_geo_events g2 WHERE g2.user_id = {$userAlias}.id ORDER BY g2.started_at DESC, g2.id DESC LIMIT 1)";
    return "(EXISTS (SELECT 1 FROM rfid_scans latest
        WHERE latest.id = (SELECT s.id FROM rfid_scans s WHERE s.user_id = {$userAlias}.id AND s.result = 'recognized' ORDER BY s.scanned_at DESC, s.id DESC LIMIT 1)
        AND COALESCE(latest.direction, 'entry') = 'entry' AND latest.scanned_at >= NOW() - INTERVAL {$hours} HOUR
        AND NOT EXISTS (SELECT 1 FROM user_geo_events gout WHERE gout.user_id = {$userAlias}.id AND gout.inside = 0 AND gout.started_at > latest.scanned_at)
        AND (COALESCE(latest.source, 'card') <> 'phone' OR EXISTS (SELECT 1 FROM user_geo_events gfresh WHERE gfresh.user_id = {$userAlias}.id
            AND gfresh.inside = 1 AND gfresh.last_seen_at >= NOW() - INTERVAL {$phoneHours} HOUR)))
    OR EXISTS (SELECT 1 FROM user_geo_events gin WHERE gin.id = {$latestGeo} AND gin.inside = 1
        AND gin.last_seen_at >= NOW() - INTERVAL {$phoneHours} HOUR AND gin.started_at >= COALESCE({$lastScanAt}, '1970-01-02')))";
}

/** Everyone who can see in-app alerts: active, not banned, not deleted. */
function alert_active_where(string $userAlias = 'u'): string
{
    return "{$userAlias}.is_banned = 0 AND {$userAlias}.deleted_at IS NULL";
}

/** Extra conditions for also sending the alert by text message (anyone with a phone number). */
function alert_sms_where(string $userAlias = 'u', bool $emergency = false): string
{
    // People can turn text alerts off in their settings; emergencies still reach every mobile number.
    return "{$userAlias}.phone <> ''" . ($emergency ? '' : " AND {$userAlias}.receive_sms_notifications = 1");
}

/** People who get the alert as a push notification: they use the phone app and allow push (emergencies ignore that). */
function alert_push_where(string $userAlias = 'u', bool $emergency = false): string
{
    return "EXISTS (SELECT 1 FROM user_push_tokens pt WHERE pt.user_id = {$userAlias}.id)" . ($emergency ? '' : " AND {$userAlias}.receive_push_notifications = 1");
}

/** Extra conditions for also sending the alert by email. */
function alert_email_where(string $userAlias = 'u'): string
{
    return "{$userAlias}.receive_email_notifications = 1 AND {$userAlias}.email <> ''";
}

function alert_role_group_sql(string $userAlias = 'u'): string
{
    return "CASE WHEN {$userAlias}.account_role = 'student' THEN 'student' WHEN {$userAlias}.account_role IN ('employee', 'instructor', 'professor') THEN 'employee' ELSE 'other' END";
}

/**
 * A "Custom" audience from the form or a saved alert, cleaned up: either filters (any mix of course, year level,
 * role, on/off campus and the building a phone last placed them in) or a hand-picked list of people.
 * Empty filters mean "anyone", so a filter left blank never shrinks the audience.
 */
/** Custom audience: sex (users.sex; "not given" is Prefer not to say or blank) and assistance needs (user_accessibility). */
const ALERT_CUSTOM_SEX = ['male' => 'Male', 'female' => 'Female', 'unspecified' => 'Not given'];
const ALERT_CUSTOM_NEEDS = ['any' => 'Anyone needing assistance', 'pwd' => 'PWD', 'pregnant' => 'Pregnant', 'senior' => 'Senior citizen', 'mobility_temp' => 'Temporary mobility', 'other' => 'Other'];

function alert_custom_parse(array $input): array
{
    $list = static fn($value): array => array_values(array_filter(array_map('strval', is_array($value) ? $value : []), static fn($item) => trim($item) !== ''));
    $courses = array_slice(array_values(array_unique(array_map(static fn($course) => mb_substr(trim($course), 0, 150), $list($input['courses'] ?? [])))), 0, 50);
    $years = array_values(array_unique(array_filter(array_map('intval', $list($input['years'] ?? [])), static fn($year) => $year >= 1 && $year <= 6)));
    sort($years);
    $roles = array_values(array_intersect(['student', 'employee'], $list($input['roles'] ?? [])));
    $where = in_array($input['where'] ?? '', ['on_campus', 'off_campus'], true) ? $input['where'] : 'all';
    $people = array_slice(array_values(array_unique(array_filter(array_map('intval', $list($input['people'] ?? [])), static fn($id) => $id > 0))), 0, ALERT_CUSTOM_MAX_PEOPLE);
    $sex = array_values(array_intersect(array_keys(ALERT_CUSTOM_SEX), $list($input['sex'] ?? [])));
    // Assistance needs are sensitive (Privacy notice): only campus safety staff may filter by them.
    $needs = accessibility_staff_can_see() ? array_values(array_intersect(array_keys(ALERT_CUSTOM_NEEDS), $list($input['needs'] ?? []))) : [];
    return ['mode' => ($input['mode'] ?? '') === 'people' ? 'people' : 'filters', 'courses' => $courses, 'years' => $years, 'roles' => $roles,
        'sex' => $sex, 'needs' => $needs, 'where' => $where, 'building' => max(0, (int) ($input['building'] ?? 0)), 'people' => $people];
}

/** SQL conditions for a parsed custom audience (see alert_custom_parse). Values are numbers or hex literals, never raw text. */
function alert_custom_where(array $custom, string $userAlias = 'u'): string
{
    if (($custom['mode'] ?? 'filters') === 'people') {
        $ids = array_map('intval', $custom['people'] ?? []);
        return $ids ? "{$userAlias}.id IN (" . implode(',', $ids) . ')' : '0 = 1';
    }
    $where = [];
    if (!empty($custom['courses'])) {
        // _utf8mb4 X'…': the text as hex (nothing to escape), taking on the column's collation when compared.
        $where[] = "{$userAlias}.department_course IN (" . implode(',', array_map(static fn($course) => "_utf8mb4 X'" . bin2hex((string) $course) . "'", $custom['courses'])) . ')';
    }
    if (!empty($custom['years'])) $where[] = "{$userAlias}.year_level IN (" . implode(',', array_map('intval', $custom['years'])) . ')';
    $sex = array_values(array_intersect(array_keys(ALERT_CUSTOM_SEX), $custom['sex'] ?? []));
    if ($sex && count($sex) < count(ALERT_CUSTOM_SEX)) {
        $sexParts = [];
        foreach ($sex as $key) $sexParts[] = $key === 'unspecified' ? "({$userAlias}.sex IS NULL OR {$userAlias}.sex NOT IN ('male', 'female'))" : "{$userAlias}.sex = '{$key}'";
        $where[] = '(' . implode(' OR ', $sexParts) . ')';
    }
    $needs = array_values(array_intersect(array_keys(ALERT_CUSTOM_NEEDS), $custom['needs'] ?? []));
    if ($needs) {
        // Codes come from the fixed list above, never from the request. "Anyone" means any need except "Prefer not to say".
        $codes = in_array('any', $needs, true) ? array_keys(array_diff_key(ASSISTANCE_NEEDS, ['prefer_not' => true])) : $needs;
        $where[] = "EXISTS (SELECT 1 FROM user_accessibility ua WHERE ua.user_id = {$userAlias}.id AND ua.kind = 'need' AND ua.code IN ('" . implode("', '", $codes) . "'))";
    }
    $roles = $custom['roles'] ?? [];
    if ($roles === ['student']) $where[] = "{$userAlias}.account_role = 'student'";
    if ($roles === ['employee']) $where[] = "{$userAlias}.account_role IN ('employee', 'instructor', 'professor')";
    if (($custom['where'] ?? 'all') === 'on_campus') $where[] = alert_on_campus_sql($userAlias);
    if (($custom['where'] ?? 'all') === 'off_campus') $where[] = 'NOT ' . alert_on_campus_sql($userAlias);
    if (!empty($custom['building'])) {
        // The building their phone placed them in recently (see includes/presence.php), the same data as the occupancy map.
        // Also on campus now: someone who tapped out at the gate since then has left the building.
        $where[] = "{$userAlias}.presence_building_id = " . (int) $custom['building'] . " AND {$userAlias}.presence_area_at >= NOW() - INTERVAL " . (int) PRESENCE_AREA_MINUTES . ' MINUTE';
        if (($custom['where'] ?? 'all') !== 'on_campus') $where[] = alert_on_campus_sql($userAlias);
    }
    return $where ? implode(' AND ', $where) : '1 = 1';
}

/** How many people a custom audience reaches by each channel, like one cell of alert_audience_counts. */
function alert_custom_counts(mysqli $conn, array $custom): array
{
    $row = $conn->query('SELECT COUNT(*) AS app, COALESCE(SUM(' . alert_email_where() . '), 0) AS email, COALESCE(SUM(' . alert_sms_where() . '), 0) AS sms, COALESCE(SUM(' . alert_sms_where('u', true) . '), 0) AS sms_all,
        COALESCE(SUM(' . alert_push_where() . '), 0) AS push, COALESCE(SUM(' . alert_push_where('u', true) . '), 0) AS push_all
        FROM users u WHERE ' . alert_active_where() . ' AND ' . alert_custom_where($custom))->fetch_assoc();
    return array_map('intval', $row);
}

/** Names for hand-picked people (for the page's chips and the sent-alert label), in the order given. */
function alert_custom_people(mysqli $conn, array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return [];
    $found = [];
    $result = $conn->query('SELECT u.id, u.first_name, u.last_name, u.id_number, u.account_role, u.department_course FROM users u WHERE u.id IN (' . implode(',', $ids) . ') AND ' . alert_active_where());
    while ($row = $result->fetch_assoc()) {
        $found[(int) $row['id']] = ['id' => (int) $row['id'], 'name' => trim($row['first_name'] . ' ' . $row['last_name']), 'idNumber' => (string) ($row['id_number'] ?? ''),
            'role' => $row['account_role'] === 'student' ? 'Student' : 'Employee', 'course' => (string) $row['department_course']];
    }
    return array_values(array_filter(array_map(static fn($id) => $found[$id] ?? null, $ids)));
}

/** A short description of a custom audience for the history list, e.g. "BSIT · 3rd year · students on campus now". */
function alert_custom_label(mysqli $conn, array $custom): string
{
    if ($custom['mode'] === 'people') {
        $names = array_column(alert_custom_people($conn, $custom['people']), 'name');
        if (count($names) <= 2) return implode(' and ', $names) ?: 'No one';
        return $names[0] . ', ' . $names[1] . ' and ' . (count($names) - 2) . ' more';
    }
    $parts = [];
    if ($custom['courses']) $parts[] = count($custom['courses']) <= 3 ? implode(', ', $custom['courses']) : count($custom['courses']) . ' courses';
    if ($custom['years']) $parts[] = implode(', ', array_map(static fn($year) => $year . ([1 => 'st', 2 => 'nd', 3 => 'rd'][$year] ?? 'th'), $custom['years'])) . ' year';
    if (!empty($custom['sex'])) $parts[] = implode(' or ', array_map(static fn($key) => strtolower(ALERT_CUSTOM_SEX[$key]), $custom['sex']));
    if (!empty($custom['needs'])) $parts[] = in_array('any', $custom['needs'], true) ? 'needing assistance' : 'needing assistance (' . implode(', ', array_map(static fn($key) => ALERT_CUSTOM_NEEDS[$key], $custom['needs'])) . ')';
    $who = $custom['roles'] === ['student'] ? 'students' : ($custom['roles'] === ['employee'] ? 'employees' : 'everyone');
    if ($custom['where'] === 'on_campus') $who .= ' on campus now';
    if ($custom['where'] === 'off_campus') $who .= ' off campus';
    if ($custom['building']) {
        $stmt = $conn->prepare('SELECT name FROM campus_buildings WHERE id = ?');
        $stmt->bind_param('i', $custom['building']);
        $stmt->execute();
        $who .= ' in ' . ($stmt->get_result()->fetch_assoc()['name'] ?? 'a building');
        $stmt->close();
    }
    $parts[] = $who;
    return mb_substr('Custom: ' . implode(' · ', $parts), 0, 255);
}

function alert_audience_where(string $role, string $location, bool $emailOnly = false, array $custom = []): string
{
    $where = [alert_active_where()];
    if ($emailOnly) $where[] = alert_email_where();
    // Custom audiences carry their own role and place filters.
    if ($location === 'custom') {
        $where[] = alert_custom_where($custom ?: alert_custom_parse([]));
        return implode(' AND ', $where);
    }
    if ($role === 'student') $where[] = "u.account_role = 'student'";
    if ($role === 'employee') $where[] = "u.account_role IN ('employee', 'instructor', 'professor')";
    if ($location === 'on_campus') $where[] = alert_on_campus_sql();
    if ($location === 'off_campus') $where[] = 'NOT ' . alert_on_campus_sql();
    return implode(' AND ', $where);
}

/** In-app and email counts for every role/location cell, so the page can total any combination instantly. */
function alert_audience_counts(mysqli $conn): array
{
    $cells = [];
    $result = $conn->query('SELECT ' . alert_role_group_sql() . ' AS role_group, ' . alert_on_campus_sql() . ' AS on_campus,
        COUNT(*) AS app, COALESCE(SUM(' . alert_email_where() . '), 0) AS email, COALESCE(SUM(' . alert_sms_where() . '), 0) AS sms, COALESCE(SUM(' . alert_sms_where('u', true) . '), 0) AS sms_all,
        COALESCE(SUM(' . alert_push_where() . '), 0) AS push, COALESCE(SUM(' . alert_push_where('u', true) . '), 0) AS push_all
        FROM users u WHERE ' . alert_active_where() . ' GROUP BY role_group, on_campus');
    while ($row = $result->fetch_assoc()) {
        $cells[] = ['role' => $row['role_group'], 'on_campus' => (bool) $row['on_campus'], 'app' => (int) $row['app'], 'email' => (int) $row['email'], 'sms' => (int) $row['sms'], 'sms_all' => (int) $row['sms_all'], 'push' => (int) $row['push'], 'push_all' => (int) $row['push_all']];
    }
    return $cells;
}

function alert_count_for(array $cells, string $role, string $location, string $channel = 'app'): int
{
    $total = 0;
    foreach ($cells as $cell) {
        if ($role !== 'all' && $cell['role'] !== $role) continue;
        if ($location === 'on_campus' && !$cell['on_campus']) continue;
        if ($location === 'off_campus' && $cell['on_campus']) continue;
        $total += $cell[$channel];
    }
    return $total;
}

/** Email addresses for the chosen audience (opted-in users only). */
function alert_recipients(mysqli $conn, string $role, string $location, array $custom = []): array
{
    $emails = [];
    $result = $conn->query('SELECT DISTINCT u.email FROM users u WHERE ' . alert_audience_where($role, $location, true, $custom));
    while ($row = $result->fetch_assoc()) $emails[] = $row['email'];
    return $emails;
}

/** Phone numbers for the chosen audience (the SMS module tidies and de-duplicates them). Emergencies ignore the opt-out. */
function alert_phone_numbers(mysqli $conn, string $role, string $location, bool $emergency = false, array $custom = []): array
{
    $result = $conn->query('SELECT DISTINCT u.phone FROM users u WHERE ' . alert_audience_where($role, $location, false, $custom) . ' AND ' . alert_sms_where('u', $emergency));
    return array_column($result->fetch_all(MYSQLI_ASSOC), 'phone');
}

/** Firebase tokens (app installs) for the chosen audience. Emergencies ignore the push opt-out. */
function alert_push_tokens(mysqli $conn, string $role, string $location, bool $emergency = false, array $custom = []): array
{
    $result = $conn->query('SELECT DISTINCT pt.token FROM users u JOIN user_push_tokens pt ON pt.user_id = u.id WHERE ' . alert_audience_where($role, $location, false, $custom) . ($emergency ? '' : ' AND u.receive_push_notifications = 1'));
    return array_column($result->fetch_all(MYSQLI_ASSOC), 'token');
}

/**
 * The text-message version of an alert: "[EMERGENCY] Title: message", kept short (texts over 160 characters
 * are split into several, each costing load), ending with where to read more.
 */
function alert_sms_text(string $type, string $title, string $message): string
{
    $text = trim(preg_replace('/\s+/u', ' ', (ALERT_TYPES[$type]['prefix'] ?? '') . $title . ': ' . $message));
    $suffix = ' - Campus Presence';
    $limit = 306 - mb_strlen($suffix);
    if (mb_strlen($text) > $limit) $text = rtrim(mb_substr($text, 0, $limit - 22)) . '... (see the portal)';
    return $text . $suffix;
}

/** User ids that receive the alert in the app. */
function alert_app_user_ids(mysqli $conn, string $role, string $location, array $custom = []): array
{
    $result = $conn->query('SELECT u.id FROM users u WHERE ' . alert_audience_where($role, $location, false, $custom));
    return array_map(static fn($row) => (int) $row['id'], $result->fetch_all(MYSQLI_ASSOC));
}

/**
 * Record and deliver an alert: in-app to the whole audience, then email to opted-in users
 * when $sendEmail is given, and a text message to everyone with a phone number when $sendSms is given
 * (callable(array $numbers, string $text): array with 'numbers', 'accepted' and 'failed', like campus_send_sms_many),
 * and a push notification to phone-app installs when $sendPush is given (like campus_send_push_many).
 * Returns delivery numbers for the confirmation message.
 */
function alert_deliver(mysqli $conn, int $adminId, string $type, string $role, string $location, string $title, string $message, ?callable $sendEmail, ?callable $sendSms = null, ?callable $sendPush = null, array $custom = []): array
{
    $started = microtime(true);
    $elapsed = static fn(): int => (int) round((microtime(true) - $started) * 1000);
    // A custom audience (alert_custom_parse) is saved with the alert, so the history can describe and reuse it.
    if ($location === 'custom') {
        $custom = $custom ?: alert_custom_parse([]);
        $role = 'all';
    }
    $customJson = $location === 'custom' ? json_encode($custom) : null;
    $customLabel = $location === 'custom' ? alert_custom_label($conn, $custom) : null;
    $userIds = alert_app_user_ids($conn, $role, $location, $custom);
    $emails = $sendEmail ? alert_recipients($conn, $role, $location, $custom) : [];
    $appCount = count($userIds);
    $emailCount = count($emails);

    // No transaction here on purpose: callers (and tests) may already be inside one, and
    // starting another would silently commit it.
    $zero = 0;
    $insert = $conn->prepare('INSERT INTO campus_announcements (admin_id, title, message, alert_type, recipient_role, location_scope, audience_custom, audience_label, app_count, recipient_count, sent_count, failed_count) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $insert->bind_param('isssssssiiii', $adminId, $title, $message, $type, $role, $location, $customJson, $customLabel, $appCount, $emailCount, $zero, $zero);
    $insert->execute();
    $announcementId = (int) $conn->insert_id;
    $insert->close();
    if ($userIds) {
        $tone = ALERT_TYPES[$type]['tone'];
        $notify = $conn->prepare("INSERT INTO user_notifications (user_id, category, tone, title, body, announcement_id) SELECT u.id, 'announcement', ?, ?, ?, ? FROM users u WHERE " . alert_audience_where($role, $location, false, $custom));
        $notificationTitle = mb_substr(ALERT_TYPES[$type]['prefix'] . $title, 0, 200);
        $notify->bind_param('sssi', $tone, $notificationTitle, $message, $announcementId);
        $notify->execute();
        $notify->close();
    }
    $timing = ['app_ms' => $userIds ? $elapsed() : null, 'email_ms' => null, 'sms_ms' => null, 'push_ms' => null];

    // Push right after the in-app save: it is the quickest way to reach a phone.
    $push = ['tokens' => 0, 'accepted' => 0, 'failed' => 0, 'gone' => []];
    if ($sendPush) {
        $tokens = alert_push_tokens($conn, $role, $location, $type === 'emergency', $custom);
        if ($tokens) {
            $push = $sendPush($tokens, ALERT_TYPES[$type]['prefix'] . $title, $message, 'notifications.php', ALERT_TYPES[$type]['tone'], campus_push_receipt_fields($announcementId));
            foreach ($push['gone'] ?? [] as $goneToken) campus_push_unregister($conn, $goneToken);
            $timing['push_ms'] = $elapsed();
        }
        $update = $conn->prepare('UPDATE campus_announcements SET push_count = ?, push_sent = ?, push_failed = ? WHERE id = ?');
        $update->bind_param('iiii', $push['tokens'], $push['accepted'], $push['failed'], $announcementId);
        $update->execute();
        $update->close();
    }

    // Email after the in-app delivery is saved, so a slow mail server never blocks it.
    $sent = 0;
    $failed = 0;
    if ($emails) {
        $subject = ALERT_TYPES[$type]['prefix'] . $title;
        $body = $message . ALERT_EMAIL_FOOTER;
        foreach ($emails as $to) {
            if ($sendEmail($to, $subject, $body)) $sent++; else $failed++;
        }
        $timing['email_ms'] = $elapsed();
        $update = $conn->prepare('UPDATE campus_announcements SET sent_count = ?, failed_count = ? WHERE id = ?');
        $update->bind_param('iii', $sent, $failed, $announcementId);
        $update->execute();
        $update->close();
    }
    // Text messages last: the phone gateway queues them and the phone sends them one after another.
    $sms = ['numbers' => 0, 'accepted' => 0, 'failed' => 0];
    if ($sendSms) {
        $phones = alert_phone_numbers($conn, $role, $location, $type === 'emergency', $custom);
        if ($phones) {
            $sms = $sendSms($phones, alert_sms_text($type, $title, $message));
            if ($sms['numbers'] > 0) $timing['sms_ms'] = $elapsed();
        }
        // The gateway's message IDs, to ask later whether the texts reached phones (see alert_sms_track_delivery).
        $track = !empty($sms['batches']) ? json_encode(['start' => (int) floor($started), 'batches' => $sms['batches']]) : null;
        $update = $conn->prepare('UPDATE campus_announcements SET sms_count = ?, sms_sent = ?, sms_failed = ?, sms_track = ? WHERE id = ?');
        $update->bind_param('iiisi', $sms['numbers'], $sms['accepted'], $sms['failed'], $track, $announcementId);
        $update->execute();
        $update->close();
    }
    $times = $conn->prepare('UPDATE campus_announcements SET app_ms = ?, email_ms = ?, sms_ms = ?, push_ms = ? WHERE id = ?');
    $times->bind_param('iiiii', $timing['app_ms'], $timing['email_ms'], $timing['sms_ms'], $timing['push_ms'], $announcementId);
    $times->execute();
    $times->close();
    return ['id' => $announcementId, 'app' => $appCount, 'email' => $emailCount, 'sent' => $sent, 'failed' => $failed,
        'sms' => $sms['numbers'], 'sms_sent' => $sms['accepted'], 'sms_failed' => $sms['failed'],
        'push' => $push['tokens'], 'push_sent' => $push['accepted'], 'push_failed' => $push['failed']];
}

/**
 * Asks the phone gateway how recent alert texts did: how many reached phones, how many failed, and how long
 * until they left the phone and reached the last phone. Alerts are re-checked at most once a minute and given
 * up on after 3 days; stops early if the gateway doesn't answer, so a page using this never hangs for long.
 * $status (for tests) replaces the gateway call: fn(string $messageId): ?array like campus_sms_gateway_status.
 */
function alert_sms_track_delivery(mysqli $conn, int $limit = 8, ?callable $status = null): int
{
    $status ??= 'campus_sms_gateway_status';
    if ($status === 'campus_sms_gateway_status' && !campus_sms_gateway_ready()) return 0;
    $rows = $conn->query('SELECT id, sms_track FROM campus_announcements WHERE sms_track IS NOT NULL
        AND (sms_checked_at IS NULL OR sms_checked_at < NOW() - INTERVAL 1 MINUTE) ORDER BY id DESC LIMIT ' . max(1, $limit))->fetch_all(MYSQLI_ASSOC);
    $checked = 0;
    foreach ($rows as $row) {
        $track = json_decode((string) $row['sms_track'], true);
        $start = (int) ($track['start'] ?? 0);
        $reached = $lost = 0;
        $final = true;
        $out = $reach = null;
        foreach ((array) ($track['batches'] ?? []) as [$messageId, $size]) {
            $report = $status((string) $messageId);
            if ($report === null) return $checked; // gateway not answering: try again on a later visit
            $reached += min((int) $size, $report['reached']);
            $lost += min((int) $size, $report['lost']);
            $final = $final && $report['final'];
            if ($report['outAt'] !== null) $out = max($out ?? 0, $report['outAt'] - $start);
            if ($report['reachedAt'] !== null) $reach = max($reach ?? 0, $report['reachedAt'] - $start);
        }
        $done = $final || ($start > 0 && time() - $start > 3 * 86400);
        $keep = $done ? null : (string) $row['sms_track'];
        $out = $out === null ? null : max(0, $out);
        $reach = $reach === null ? null : max(0, $reach);
        $id = (int) $row['id'];
        $update = $conn->prepare('UPDATE campus_announcements SET sms_reached = ?, sms_lost = ?, sms_out_seconds = ?, sms_reach_seconds = ?, sms_track = ?, sms_checked_at = NOW() WHERE id = ?');
        $update->bind_param('iiiisi', $reached, $lost, $out, $reach, $keep, $id);
        $update->execute();
        $update->close();
        $checked++;
    }
    return $checked;
}

function alert_audience_label(string $role, string $location): string
{
    $roleLabel = $role === 'all' ? 'everyone' : strtolower(ALERT_ROLES[$role] ?? 'everyone');
    if ($location === 'on_campus') return ucfirst($roleLabel) . ' on campus';
    if ($location === 'off_campus') return ucfirst($roleLabel) . ' off campus';
    return ucfirst($roleLabel);
}
