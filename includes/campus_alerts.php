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
];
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
    $lastScanAt = "(SELECT MAX(s2.scanned_at) FROM rfid_scans s2 WHERE s2.user_id = {$userAlias}.id AND s2.result = 'recognized')";
    $latestGeo = "(SELECT g2.id FROM user_geo_events g2 WHERE g2.user_id = {$userAlias}.id ORDER BY g2.started_at DESC, g2.id DESC LIMIT 1)";
    return "(EXISTS (SELECT 1 FROM rfid_scans latest
        WHERE latest.id = (SELECT s.id FROM rfid_scans s WHERE s.user_id = {$userAlias}.id AND s.result = 'recognized' ORDER BY s.scanned_at DESC, s.id DESC LIMIT 1)
        AND COALESCE(latest.direction, 'entry') = 'entry' AND latest.scanned_at >= NOW() - INTERVAL {$hours} HOUR
        AND NOT EXISTS (SELECT 1 FROM user_geo_events gout WHERE gout.user_id = {$userAlias}.id AND gout.inside = 0 AND gout.started_at > latest.scanned_at))
    OR EXISTS (SELECT 1 FROM user_geo_events gin WHERE gin.id = {$latestGeo} AND gin.inside = 1
        AND gin.last_seen_at >= NOW() - INTERVAL {$hours} HOUR AND gin.started_at >= COALESCE({$lastScanAt}, '1970-01-02')))";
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

function alert_audience_where(string $role, string $location, bool $emailOnly = false): string
{
    $where = [alert_active_where()];
    if ($emailOnly) $where[] = alert_email_where();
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
function alert_recipients(mysqli $conn, string $role, string $location): array
{
    $emails = [];
    $result = $conn->query('SELECT DISTINCT u.email FROM users u WHERE ' . alert_audience_where($role, $location, true));
    while ($row = $result->fetch_assoc()) $emails[] = $row['email'];
    return $emails;
}

/** Phone numbers for the chosen audience (the SMS module tidies and de-duplicates them). Emergencies ignore the opt-out. */
function alert_phone_numbers(mysqli $conn, string $role, string $location, bool $emergency = false): array
{
    $result = $conn->query('SELECT DISTINCT u.phone FROM users u WHERE ' . alert_audience_where($role, $location) . ' AND ' . alert_sms_where('u', $emergency));
    return array_column($result->fetch_all(MYSQLI_ASSOC), 'phone');
}

/** Firebase tokens (app installs) for the chosen audience. Emergencies ignore the push opt-out. */
function alert_push_tokens(mysqli $conn, string $role, string $location, bool $emergency = false): array
{
    $result = $conn->query('SELECT DISTINCT pt.token FROM users u JOIN user_push_tokens pt ON pt.user_id = u.id WHERE ' . alert_audience_where($role, $location) . ($emergency ? '' : ' AND u.receive_push_notifications = 1'));
    return array_column($result->fetch_all(MYSQLI_ASSOC), 'token');
}

/**
 * The text-message version of an alert: "[EMERGENCY] Title: message", kept short (texts over 160 characters
 * are split into several, each costing load), ending with where to read more.
 */
function alert_sms_text(string $type, string $title, string $message): string
{
    $text = trim(preg_replace('/\s+/u', ' ', (ALERT_TYPES[$type]['prefix'] ?? '') . $title . ': ' . $message));
    $suffix = ' - Campus Presense';
    $limit = 306 - mb_strlen($suffix);
    if (mb_strlen($text) > $limit) $text = rtrim(mb_substr($text, 0, $limit - 22)) . '... (see the portal)';
    return $text . $suffix;
}

/** User ids that receive the alert in the app. */
function alert_app_user_ids(mysqli $conn, string $role, string $location): array
{
    $result = $conn->query('SELECT u.id FROM users u WHERE ' . alert_audience_where($role, $location));
    return array_map(static fn($row) => (int) $row['id'], $result->fetch_all(MYSQLI_ASSOC));
}

/**
 * Record and deliver an alert: in-app to the whole audience, then email to opted-in users
 * when $sendEmail is given, and a text message to everyone with a phone number when $sendSms is given
 * (callable(array $numbers, string $text): array with 'numbers', 'accepted' and 'failed', like campus_send_sms_many),
 * and a push notification to phone-app installs when $sendPush is given (like campus_send_push_many).
 * Returns delivery numbers for the confirmation message.
 */
function alert_deliver(mysqli $conn, int $adminId, string $type, string $role, string $location, string $title, string $message, ?callable $sendEmail, ?callable $sendSms = null, ?callable $sendPush = null): array
{
    $started = microtime(true);
    $elapsed = static fn(): int => (int) round((microtime(true) - $started) * 1000);
    $userIds = alert_app_user_ids($conn, $role, $location);
    $emails = $sendEmail ? alert_recipients($conn, $role, $location) : [];
    $appCount = count($userIds);
    $emailCount = count($emails);

    // No transaction here on purpose: callers (and tests) may already be inside one, and
    // starting another would silently commit it.
    $zero = 0;
    $insert = $conn->prepare('INSERT INTO campus_announcements (admin_id, title, message, alert_type, recipient_role, location_scope, app_count, recipient_count, sent_count, failed_count) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $insert->bind_param('isssssiiii', $adminId, $title, $message, $type, $role, $location, $appCount, $emailCount, $zero, $zero);
    $insert->execute();
    $announcementId = (int) $conn->insert_id;
    $insert->close();
    if ($userIds) {
        $tone = ALERT_TYPES[$type]['tone'];
        $notify = $conn->prepare("INSERT INTO user_notifications (user_id, category, tone, title, body, announcement_id) SELECT u.id, 'announcement', ?, ?, ?, ? FROM users u WHERE " . alert_audience_where($role, $location));
        $notificationTitle = mb_substr(ALERT_TYPES[$type]['prefix'] . $title, 0, 200);
        $notify->bind_param('sssi', $tone, $notificationTitle, $message, $announcementId);
        $notify->execute();
        $notify->close();
    }
    $timing = ['app_ms' => $userIds ? $elapsed() : null, 'email_ms' => null, 'sms_ms' => null, 'push_ms' => null];

    // Push right after the in-app save: it is the quickest way to reach a phone.
    $push = ['tokens' => 0, 'accepted' => 0, 'failed' => 0, 'gone' => []];
    if ($sendPush) {
        $tokens = alert_push_tokens($conn, $role, $location, $type === 'emergency');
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
        $phones = alert_phone_numbers($conn, $role, $location, $type === 'emergency');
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
