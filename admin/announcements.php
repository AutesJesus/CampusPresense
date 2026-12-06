<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/admin_ui.php';
require_once __DIR__ . '/../includes/campus_alerts.php';
require_admin();
require_permission('alerts.send');

$mailReady = campus_mail_ready();
$smsShown = sms_experimental_on($conn); // experimental switch in Advanced settings' locked area
$smsReady = $smsShown && campus_sms_ready();
$pushReady = campus_push_ready();

// ---------- live status of each delivery channel (the page asks every minute) ----------
if (isset($_GET['channel_status'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $mail = campus_mail_check();
    $sms = ['state' => 'off', 'message' => 'Not set up', 'device' => null, 'lastSeen' => null];
    if (campus_sms_gateway_ready()) {
        $check = campus_sms_gateway_check();
        $seen = $check['lastSeen'] ? strtotime((string) $check['lastSeen']) : null;
        // The app checks in regularly while it runs; no word for 15 minutes (the app checks in every few minutes) means the phone is off or offline.
        $online = $check['ok'] && $seen && time() - $seen <= 900;
        $sms = ['state' => !$check['ok'] ? 'error' : ($online ? 'ok' : 'offline'), 'message' => $check['ok'] ? ($online ? 'Online' : 'Phone offline') : $check['message'],
            'device' => $check['device'], 'lastSeen' => $seen ? date('c', $seen) : null];
    } elseif (campus_sms_aws_ready()) {
        $sms = ['state' => 'ok', 'message' => 'Ready (Amazon SNS)', 'device' => null, 'lastSeen' => null];
    }
    // Push: can the site still sign in to Firebase with its service account?
    $push = ['state' => 'off', 'message' => 'Not set up'];
    if (campus_push_ready()) {
        $phones = (int) $conn->query('SELECT COUNT(*) FROM user_push_tokens')->fetch_row()[0];
        $push = campus_push_access_token() !== null ? ['state' => 'ok', 'message' => 'Ready · ' . $phones . ($phones === 1 ? ' phone' : ' phones')]
            : ['state' => 'error', 'message' => $GLOBALS['campus_push_last_error'] ?? 'Firebase sign-in failed'];
    }
    echo json_encode(['email' => ['state' => !campus_mail_ready() ? 'off' : ($mail['ok'] ? 'ok' : 'error'), 'message' => $mail['message']], 'sms' => $sms, 'push' => $push]);
    exit;
}

// ---------- Custom audience: how many people the chosen filters reach, and finding people to pick ----------
if (isset($_GET['custom_count'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(alert_custom_counts($conn, alert_custom_parse((array) ($_GET['custom'] ?? []))));
    exit;
}
if (isset($_GET['people_search'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $query = trim((string) $_GET['people_search']);
    $people = [];
    if (mb_strlen($query) >= 2) {
        // Name, ID number or username; only people who can receive alerts. No location or online status is shown.
        $like = '%' . addcslashes($query, '\\%_') . '%';
        $stmt = $conn->prepare("SELECT u.id FROM users u WHERE " . alert_active_where() . " AND (CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR u.id_number LIKE ? OR u.username LIKE ?) ORDER BY u.last_name, u.first_name LIMIT 20");
        $stmt->bind_param('sss', $like, $like, $like);
        $stmt->execute();
        $people = alert_custom_people($conn, array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id'));
        $stmt->close();
    }
    echo json_encode(['people' => $people]);
    exit;
}

/** "09171234567" → "•••• 4567": enough to recognise a test number in the history without storing it. */
function alert_test_mask_phone(string $phone): string
{
    $digits = preg_replace('/\D/', '', $phone);
    return strlen($digits) >= 4 ? '•••• ' . substr($digits, -4) : '••••';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'test_sms') {
    // One test text to a number the admin types in, to check the phone gateway works.
    $testNumber = (string) ($_POST['test_phone'] ?? '');
    if (!$smsReady) {
        flash('error', 'Text messages are not set up yet.');
    } elseif (campus_sms_number($testNumber) === null) {
        flash('error', 'Enter a mobile number like 09171234567 or +639171234567.');
    } elseif (campus_send_sms($testNumber, 'Campus Presence test message. If you got this, text alerts work.')) {
        admin_audit_log($conn, 'campus_alert_sms_test', 'announcement', null, ['ok' => true, 'to' => alert_test_mask_phone($testNumber), 'provider' => campus_sms_provider()]);
        flash('ok', 'Test text sent to the gateway. It should arrive within a minute; if not, check that the phone app shows Online and the SIM has load.');
    } else {
        $smsError = (string) ($GLOBALS['campus_sms_last_error'] ?? 'unknown error');
        admin_audit_log($conn, 'campus_alert_sms_test', 'announcement', null, ['ok' => false, 'to' => alert_test_mask_phone($testNumber), 'provider' => campus_sms_provider(), 'error' => mb_substr($smsError, 0, 200)]);
        flash('error', 'The test text could not be sent: ' . $smsError . '.');
    }
    redirect('announcements.php#ca-sms-test');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'test_email') {
    // One test email to an address the admin types in. On failure, says which step went wrong and what to check,
    // since sign-up codes, two-step sign-in and email alerts all go out this way.
    $testEmail = trim((string) ($_POST['test_email'] ?? ''));
    if (!filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
        flash('error', 'Enter a valid email address.');
    } elseif (!$mailReady) {
        flash('error', 'Email is not set up: the server\'s private config has no SMTP username, password or valid From address (CAMPUSPRESENSE_SMTP_USER, _PASSWORD, _FROM_EMAIL).');
    } elseif (campus_send_email($testEmail, 'Campus Presence test email', "This is a test from Campus Alerts.\n\nIf you got this, sign-up codes, two-step sign-in codes and email alerts can be delivered.",
        // Same design as the real code emails (with a sample code), so the test also shows how they look.
        campus_email_html(['title' => 'Test email', 'intro' => "This is a test from Campus Alerts. If you got this, sign-up codes, two-step sign-in codes and email alerts can be delivered.\n\nThis is how a sign-in code email looks:",
            'code' => '123456', 'preheader' => 'Campus Presence test email', 'note' => 'The code above is only a sample; it doesn\'t sign anyone in.']))) {
        admin_audit_log($conn, 'campus_alert_email_test', 'announcement', null, ['ok' => true, 'to' => campus_mask_email($testEmail), 'host' => campus_mail_setting('HOST')]);
        flash('ok', 'The email service accepted the test email. It should arrive within a minute; if it doesn\'t, look in Spam and in your email provider\'s delivery log.');
    } else {
        $failure = $GLOBALS['campus_mail_last_error'] ?? ['stage' => 'unknown', 'code' => 0];
        $hints = [
            'configuration' => 'the email settings are missing or incomplete.',
            'connection' => 'the server could not reach ' . campus_mail_setting('HOST') . ' on port ' . (campus_mail_setting('PORT') ?: '587') . '. Check the host and port, and that the server can make outgoing connections on that port.',
            'server greeting' => 'the email server did not answer normally.',
            'STARTTLS' => 'the email server refused a secure connection.',
            'TLS handshake' => 'the secure connection failed. Check that PHP\'s OpenSSL extension is installed and the server\'s CA certificates are up to date.',
            'SMTP username authentication' => 'the SMTP username was refused. Check CAMPUSPRESENSE_SMTP_USER.',
            'SMTP password authentication' => 'the SMTP login was refused. Check CAMPUSPRESENSE_SMTP_USER and _PASSWORD (in Brevo: SMTP & API > SMTP key).',
            'sender acceptance' => 'the From address was refused. Verify it as a sender in your email provider (Brevo: Senders, Domains & Dedicated IPs).',
            'recipient acceptance' => 'the recipient address was refused.',
            'message acceptance' => 'the email service refused the message. Your account may be paused, unactivated or over its daily limit; check your provider\'s dashboard.',
        ];
        admin_audit_log($conn, 'campus_alert_email_test', 'announcement', null, ['ok' => false, 'to' => campus_mask_email($testEmail), 'host' => campus_mail_setting('HOST'), 'stage' => $failure['stage'], 'code' => $failure['code']]);
        flash('error', 'The test email failed at "' . $failure['stage'] . '"' . ($failure['code'] ? ' (SMTP code ' . $failure['code'] . ')' : '') . ': ' . ($hints[$failure['stage']] ?? 'see the server error log.'));
    }
    redirect('announcements.php#ca-email-test');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'test_push') {
    // One test push to the phone app of the account the admin names (username or ID number).
    $who = trim((string) ($_POST['test_user'] ?? ''));
    $find = $conn->prepare('SELECT id FROM users WHERE (username = ? OR id_number = ?) AND deleted_at IS NULL LIMIT 1');
    $find->bind_param('ss', $who, $who);
    $find->execute();
    $target = $find->get_result()->fetch_assoc();
    $find->close();
    if (!$pushReady) {
        flash('error', 'Push notifications are not set up yet.');
    } elseif ($who === '' || !$target) {
        flash('error', 'No account matches that username or ID number.');
    } else {
        $tokens = campus_push_tokens_for_users($conn, [(int) $target['id']], true);
        if (!$tokens) {
            flash('error', 'That account has not signed in to the phone app yet, so there is no phone to push to.');
        } else {
            $test = campus_send_push_many($tokens, 'Campus Presence test', 'If you can see this, push notifications work.');
            foreach ($test['gone'] as $goneToken) campus_push_unregister($conn, $goneToken);
            admin_audit_log($conn, 'campus_alert_push_test', 'user', (int) $target['id'], ['ok' => $test['accepted'] > 0, 'to' => '@' . $who, 'phones' => $test['tokens'], 'accepted' => $test['accepted'], 'error' => $test['accepted'] > 0 ? null : ($GLOBALS['campus_push_last_error'] ?? null)]);
            if ($test['accepted'] > 0) flash('ok', sprintf('Test push sent to %d %s. It should appear within a few seconds.', $test['accepted'], $test['accepted'] === 1 ? 'phone' : 'phones'));
            else flash('error', 'The test push could not be sent: ' . ($GLOBALS['campus_push_last_error'] ?? 'unknown error'));
        }
    }
    redirect('announcements.php#ca-push-test');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_alert') {
    // Remove a sent alert and take it out of everyone's notifications too.
    $id = (int) ($_POST['id'] ?? 0);
    $row = null;
    if ($id > 0) {
        $find = $conn->prepare('SELECT title FROM campus_announcements WHERE id = ?');
        $find->bind_param('i', $id);
        $find->execute();
        $row = $find->get_result()->fetch_assoc();
        $find->close();
    }
    if (!$row) {
        flash('error', 'That alert could not be found — it may already have been deleted.');
    } else {
        $del = $conn->prepare('DELETE FROM user_notifications WHERE announcement_id = ?');
        $del->bind_param('i', $id);
        $del->execute();
        $removed = $del->affected_rows;
        $del->close();
        $del = $conn->prepare('DELETE FROM campus_announcements WHERE id = ?');
        $del->bind_param('i', $id);
        $del->execute();
        $del->close();
        admin_audit_log($conn, 'campus_alert_deleted', 'announcement', $id, ['title' => $row['title'], 'notifications_removed' => $removed]);
        flash('ok', 'Alert deleted. It was also removed from ' . number_format($removed) . ' notification' . ($removed === 1 ? '' : 's') . ' in the app.');
    }
    redirect('announcements.php#ca-history');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $type = (string) ($_POST['alert_type'] ?? 'announcement');
    $role = (string) ($_POST['recipient_role'] ?? 'all');
    $location = (string) ($_POST['location_scope'] ?? 'all');
    $title = trim((string) ($_POST['title'] ?? ''));
    $message = trim((string) ($_POST['message'] ?? ''));
    $channels = array_map('strval', (array) ($_POST['channels'] ?? []));
    $useEmail = $mailReady && in_array('email', $channels, true);
    $useSms = $smsReady && in_array('sms', $channels, true);
    $usePush = $pushReady && in_array('push', $channels, true);
    $custom = $location === 'custom' ? alert_custom_parse((array) ($_POST['custom'] ?? [])) : [];
    // Keep the draft so a validation problem never costs the admin their message.
    $_SESSION['alert_draft'] = compact('type', 'role', 'location', 'title', 'message', 'channels', 'custom');
    $fail = static function (string $text): void {
        flash('error', $text);
        redirect('announcements.php');
    };
    if (!isset(ALERT_TYPES[$type]) || !isset(ALERT_ROLES[$role]) || !isset(ALERT_LOCATIONS[$location])) $fail('Choose an alert type and audience.');
    if ($title === '' || strlen($title) > 160) $fail('Add a subject of up to 160 characters.');
    if ($message === '' || strlen($message) > 5000) $fail('Add a message of up to 5,000 characters.');
    if ($location === 'custom' && $custom['mode'] === 'people' && !$custom['people']) $fail('Pick at least one person to send to.');
    if (!alert_app_user_ids($conn, $role, $location, $custom)) $fail('No one matches this audience right now. Choose a wider audience and try again.');

    set_time_limit(0);
    ignore_user_abort(true);
    $result = alert_deliver($conn, (int) current_admin()['id'], $type, $role, $location, $title, $message, $useEmail ? 'campus_send_email' : null, $useSms ? 'campus_send_sms_many' : null, $usePush ? 'campus_send_push_many' : null, $custom);
    admin_audit_log($conn, 'campus_alert_sent', 'announcement', $result['id'], ['alert_type' => $type, 'recipient_role' => $role, 'location_scope' => $location, 'custom' => $custom ?: null,'app_count' => $result['app'], 'recipient_count' => $result['email'], 'sent_count' => $result['sent'], 'failed_count' => $result['failed'], 'sms_count' => $result['sms'], 'sms_sent' => $result['sms_sent'], 'sms_failed' => $result['sms_failed'], 'push_count' => $result['push'], 'push_sent' => $result['push_sent']]);
    unset($_SESSION['alert_draft']);
    $emailPart = !$useEmail ? ''
        : ($result['email'] === 0 ? ' Nobody in this audience has email notifications turned on.'
        : sprintf(' Emailed %d of %d%s.', $result['sent'], $result['email'], $result['failed'] ? " ({$result['failed']} failed)" : ''));
    $smsPart = !$useSms ? ''
        : ($result['sms'] === 0 ? ' Nobody in this audience has a mobile number saved.'
        : sprintf(' Texts queued for %d of %d %s%s; the phone sends them one by one.', $result['sms_sent'], $result['sms'], $result['sms'] === 1 ? 'number' : 'numbers', $result['sms_failed'] ? " ({$result['sms_failed']} failed)" : ''));
    $pushPart = !$usePush || $result['push'] === 0 ? ''
        : sprintf(' Pushed to %d of %d %s%s.', $result['push_sent'], $result['push'], $result['push'] === 1 ? 'phone' : 'phones', $result['push_failed'] ? " ({$result['push_failed']} failed)" : '');
    flash('ok', sprintf('%s delivered in the app to %d %s.%s%s%s', ALERT_TYPES[$type]['label'], $result['app'], $result['app'] === 1 ? 'person' : 'people', $pushPart, $emailPart, $smsPart));
    redirect('announcements.php');
}

$draft = $_SESSION['alert_draft'] ?? [];
unset($_SESSION['alert_draft']);
$draftType = isset(ALERT_TYPES[$draft['type'] ?? '']) ? $draft['type'] : 'announcement';
$draftRole = isset(ALERT_ROLES[$draft['role'] ?? '']) ? $draft['role'] : 'all';
$draftLocation = isset(ALERT_LOCATIONS[$draft['location'] ?? '']) ? $draft['location'] : 'all';
// Email and push are ticked by default; SMS only when chosen (the page ticks it for emergencies).
$draftChannels = $draft['channels'] ?? ['push']; // default: in the app + push; email and SMS are opt-in
$draftCustom = alert_custom_parse((array) ($draft['custom'] ?? []));
$draftCustom['peopleList'] = alert_custom_people($conn, $draftCustom['people']);
// Choices for the Custom audience: courses people actually have, and the mapped buildings.
$customCourses = array_column(run_query($conn, "SELECT DISTINCT u.department_course FROM users u WHERE " . alert_active_where() . " AND u.department_course <> '' ORDER BY u.department_course")->fetch_all(MYSQLI_ASSOC), 'department_course');
$customBuildings = run_query($conn, 'SELECT id, name FROM campus_buildings ORDER BY name')->fetch_all(MYSQLI_ASSOC);
$audienceCells = alert_audience_counts($conn);
// How many accounts currently have the mobile app (a saved push token): the real reach of a push.
$appInstalls = (int) run_query($conn, 'SELECT COUNT(DISTINCT user_id) AS c FROM user_push_tokens')->fetch_assoc()['c'];
$history = run_query($conn, 'SELECT c.id, c.title, c.message, c.alert_type, c.recipient_role, c.location_scope, c.audience_custom, c.audience_label, c.app_count, c.recipient_count, c.sent_count, c.failed_count, c.sms_count, c.sms_sent, c.sms_failed, c.push_count, c.push_sent, c.push_failed, c.created_at, a.username AS sent_by
    FROM campus_announcements c LEFT JOIN admins a ON a.id = c.admin_id ORDER BY c.id DESC LIMIT 30')->fetch_all(MYSQLI_ASSOC);
$historyForScript = array_map(static function (array $item) use ($conn): array {
    $role = in_array($item['recipient_role'], ['employee', 'instructor', 'professor'], true) ? 'employee' : (isset(ALERT_ROLES[$item['recipient_role']]) ? $item['recipient_role'] : 'all');
    $location = isset(ALERT_LOCATIONS[$item['location_scope'] ?? '']) ? $item['location_scope'] : 'all';
    $type = isset(ALERT_TYPES[$item['alert_type'] ?? '']) ? $item['alert_type'] : 'announcement';
    // A custom audience comes back with its filters (and picked people's names), so "Reuse" can set it up again.
    $custom = null;
    if ($location === 'custom') {
        $custom = alert_custom_parse((array) (json_decode((string) $item['audience_custom'], true) ?: []));
        $custom['peopleList'] = alert_custom_people($conn, $custom['people']);
    }
    return [
        'id' => (int) $item['id'],
        'title' => $item['title'], 'message' => $item['message'], 'type' => $type, 'typeLabel' => ALERT_TYPES[$type]['label'],
        'role' => $role, 'location' => $location, 'audience' => $location === 'custom' ? ($item['audience_label'] ?: 'Custom') : alert_audience_label($role, $location), 'custom' => $custom,
        'app' => (int) $item['app_count'], 'recipients' => (int) $item['recipient_count'], 'sent' => (int) $item['sent_count'], 'failed' => (int) $item['failed_count'],
        'sms' => (int) $item['sms_count'], 'smsSent' => (int) $item['sms_sent'], 'smsFailed' => (int) $item['sms_failed'],
        'push' => (int) $item['push_count'], 'pushSent' => (int) $item['push_sent'], 'pushFailed' => (int) $item['push_failed'],
        'when' => date('M j, Y · g:i A', strtotime($item['created_at'])), 'by' => $item['sent_by'] ?: 'An administrator',
    ];
}, $history);

// Test messages (email, text, push) from the admin audit log, newest first.
$testHistory = [];
foreach (run_query($conn, "SELECT l.action, l.details, l.created_at, a.username FROM admin_audit_logs l LEFT JOIN admins a ON a.id = l.admin_id
    WHERE l.action IN ('campus_alert_email_test', 'campus_alert_sms_test', 'campus_alert_push_test') ORDER BY l.id DESC LIMIT 50")->fetch_all(MYSQLI_ASSOC) as $row) {
    $details = json_decode((string) $row['details'], true) ?: [];
    $channel = ['campus_alert_email_test' => 'email', 'campus_alert_sms_test' => 'sms', 'campus_alert_push_test' => 'push'][$row['action']];
    // Older entries only logged successes (texts) or phone counts (push).
    $okay = array_key_exists('ok', $details) ? (bool) $details['ok'] : ($channel === 'push' ? (int) ($details['accepted'] ?? 0) > 0 : true);
    $result = $okay ? match ($channel) {
        'email' => 'Accepted by ' . ($details['host'] ?? 'the email service'),
        'sms' => 'Sent to the ' . strtolower((string) ($details['provider'] ?? 'gateway')),
        'push' => 'Sent to ' . (int) ($details['accepted'] ?? 0) . ' of ' . (int) ($details['phones'] ?? 0) . ' phone' . ((int) ($details['phones'] ?? 0) === 1 ? '' : 's'),
    } : match ($channel) {
        'email' => 'Failed at "' . ($details['stage'] ?? 'unknown') . '"' . (!empty($details['code']) ? ' (SMTP ' . (int) $details['code'] . ')' : ''),
        default => 'Failed' . (!empty($details['error']) ? ': ' . $details['error'] : ''),
    };
    $testHistory[] = ['channel' => $channel, 'ok' => $okay, 'to' => (string) ($details['to'] ?? ''), 'result' => $result,
        'by' => $row['username'] ?: 'An administrator', 'time' => strtotime($row['created_at'])];
}
$testFailures = count(array_filter($testHistory, static fn($test) => !$test['ok']));

$error = flash('error');
$ok = flash('ok');
$activeNav = 'announcements';
$pageTitle = 'Campus Alerts | Campus Presence';
$pageHeading = 'Campus Alerts';
require __DIR__ . '/../includes/admin_layout_start.php';
$emergencyState = safety_emergency($conn);
// Icons for the alert types (24×24 stroke paths).
$typeIcons = [
    'announcement' => '<path d="M3 11v2a1 1 0 0 0 1 1h2l5 4V6L6 10H4a1 1 0 0 0-1 1Zm12-3a5 5 0 0 1 0 8"/>',
    'event' => '<rect x="3.5" y="5" width="17" height="15" rx="2"/><path d="M16 3v4M8 3v4M3.5 10h17"/>',
    'security' => '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="M12 8v4m0 3v.01"/>',
    'emergency' => '<path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/>',
];
// One-tap alerts for emergencies: ready to send as they are (no [blanks] to fill in).
$quickAlerts = [
    'evacuate' => ['label' => 'Evacuate now', 'type' => 'emergency', 'audience' => 'on_campus', 'icon' => '<path d="M14 4.5a1.5 1.5 0 1 0 0-.01M8 21l2.5-6.5L14 17v4M10.5 14.5 12 9l-3.5 1.5L7 13M12 9l2.5 2.5L18 12"/>',
        'title' => 'Evacuate now', 'message' => "Leave the building now by the nearest safe exit and go to your assembly point.\n\nDo not use elevators. Follow security staff and do not go back inside until it is declared safe. Open the Campus Map in the portal for your route to safety."],
    'shelter' => ['label' => 'Shelter in place', 'type' => 'emergency', 'audience' => 'on_campus', 'icon' => '<path d="m3 11 9-7 9 7v9a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-9Z"/><path d="M10 21v-6h4v6"/>',
        'title' => 'Shelter in place', 'message' => "Stay where you are. Get inside the nearest room, lock or block the door, turn off the lights, silence your phone and keep away from windows.\n\nWait for the all-clear from campus security."],
    'earthquake' => ['label' => 'Earthquake', 'type' => 'emergency', 'audience' => 'on_campus', 'icon' => '<path d="M2 12h3l2-5 3 10 3-8 2 6 2-3h5"/>',
        'title' => 'Earthquake: drop, cover and hold on', 'message' => "Drop, cover and hold on until the shaking stops.\n\nThen leave the building calmly by the nearest safe exit and go to your assembly point. Watch for falling debris and expect aftershocks."],
    'fire' => ['label' => 'Fire', 'type' => 'emergency', 'audience' => 'on_campus', 'icon' => '<path d="M12 21c-3.9 0-6.5-2.6-6.5-6.2 0-3.5 2.6-5.6 3.9-8.3.6 1.7 1.6 2.8 2.8 3.4C12.6 7.4 13.6 5 15.6 3c.4 3.2 2.9 5.4 2.9 9.6 0 5-2.9 8.4-6.5 8.4Z"/>',
        'title' => 'Fire on campus: evacuate', 'message' => "A fire has been reported on campus. Leave the building now by the nearest safe exit, stay low if there is smoke, and go to your assembly point.\n\nDo not use elevators. Do not go back inside until it is declared safe."],
    'suspension' => ['label' => 'Classes suspended', 'type' => 'announcement', 'audience' => 'all', 'icon' => '<path d="M7 18a4.5 4.5 0 0 1-.6-9A6 6 0 0 1 18 8a4 4 0 0 1 0 8M8 21l1-2m3 2 1-2m3 2 1-2"/>',
        'title' => 'Classes suspended', 'message' => "Classes and office work are suspended until further notice.\n\nPlease stay safe and watch the portal for updates."],
    'allclear' => ['label' => 'All clear', 'type' => 'announcement', 'audience' => 'all', 'icon' => '<circle cx="12" cy="12" r="9"/><path d="m8 12.5 2.8 2.8L16 10"/>',
        'title' => 'All clear', 'message' => "The emergency is over and it is now safe to return.\n\nThank you for following instructions. Report anything unusual to campus security."],
];
$svg = static fn(string $paths): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $paths . '</svg>';
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$recentShown = 6;
?>
<div class="dashboard-head">
    <div><h2>Campus alerts</h2><p class="page-subtitle">Reach exactly the people who need to know: in the app, by email and by text message</p></div>
    <?php if ($emergencyState['active']): ?><div class="dashboard-head-actions"><a class="ca-emergency-chip" href="map_manager.php?tab=safety"><i aria-hidden="true"></i>Emergency mode is on</a></div><?php endif; ?>
</div>
<?php if ($error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($ok): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>

<section class="card ca-quick<?php echo $emergencyState['active'] ? ' is-live' : ''; ?>" aria-labelledby="ca-quick-title">
    <header class="ca-quick-head">
        <div>
            <h3 id="ca-quick-title"><?php echo $svg($typeIcons['emergency']); ?>Quick send</h3>
            <p>Ready-made alerts: tap one, check it, send. You can still edit it first.</p>
        </div>
        <div class="ca-segment ca-quick-audience" role="radiogroup" aria-label="Quick alerts go to">
            <span class="ca-segment-label">Send to</span>
            <label><input type="radio" name="quick_audience" value="on_campus" checked><span>On campus now <b data-quick-count="on_campus">0</b></span></label>
            <label><input type="radio" name="quick_audience" value="off_campus"><span>Off campus <b data-quick-count="off_campus">0</b></span></label>
            <label><input type="radio" name="quick_audience" value="all"><span>Everyone <b data-quick-count="all">0</b></span></label>
        </div>
        <div class="ca-segment ca-quick-audience" role="radiogroup" aria-label="Quick alerts go to these people">
            <span class="ca-segment-label">Who</span>
            <?php foreach (ALERT_ROLES as $key => $label): ?>
            <label><input type="radio" name="quick_role" value="<?php echo e($key); ?>" <?php echo $key === 'all' ? 'checked' : ''; ?>><span><?php echo e($key === 'all' ? 'All' : $label); ?></span></label>
            <?php endforeach; ?>
        </div>
    </header>
    <div class="ca-quick-grid">
        <?php foreach ($quickAlerts as $key => $quick): ?>
        <button type="button" class="ca-quick-button is-<?php echo e($quick['type']); ?>" data-quick="<?php echo e($key); ?>">
            <span class="ca-quick-icon"><?php echo $svg($quick['icon']); ?></span>
            <span><strong><?php echo e($quick['label']); ?></strong><small><?php echo $quick['type'] === 'emergency' ? 'Emergency' : 'Announcement'; ?></small></span>
        </button>
        <?php endforeach; ?>
    </div>
</section>

<div class="ca-workspace">
    <form id="alert-form" class="card ca-compose" method="post" action="announcements.php">
        <header class="ca-compose-head"><h3>Write an alert</h3><div class="ca-template"><label for="ca-template-select" class="visually-hidden">Start from a template</label>
            <select id="ca-template-select" data-template-select>
                <option value="">Start from a template…</option>
                <option value="suspension">Class suspension</option>
                <option value="event">Campus event</option>
                <option value="advisory">Security advisory</option>
                <option value="evacuation">Evacuation of a building</option>
            </select></div></header>

        <section class="ca-step" aria-labelledby="ca-step-type">
        <h4 class="ca-step-title" id="ca-step-type"><span aria-hidden="true">1</span>What kind of alert</h4>
        <fieldset class="ca-field">
            <legend class="visually-hidden">Type</legend>
            <div class="ca-types">
                <?php foreach (ALERT_TYPES as $key => $info): ?>
                <label class="ca-type is-<?php echo $key; ?>" title="<?php echo e($info['hint']); ?>">
                    <input type="radio" name="alert_type" value="<?php echo $key; ?>" <?php echo $draftType === $key ? 'checked' : ''; ?>>
                    <span><?php echo $svg($typeIcons[$key]); ?><?php echo e($info['label']); ?></span>
                </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        </section>

        <section class="ca-step" aria-labelledby="ca-step-who">
        <h4 class="ca-step-title" id="ca-step-who"><span aria-hidden="true">2</span>Who gets it</h4>
        <div class="ca-audience">
            <fieldset class="ca-field">
                <legend>Where they are</legend>
                <div class="ca-segment" role="radiogroup" aria-label="Location">
                    <?php foreach (ALERT_LOCATIONS as $key => $info): ?>
                    <?php if ($key === 'custom'): ?>
                    <label class="ca-custom-pill" title="<?php echo e($info['hint']); ?>"><input type="radio" name="location_scope" value="custom" <?php echo $draftLocation === 'custom' ? 'checked' : ''; ?>><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M7 12h10M10 18h4"/></svg><?php echo e($info['label']); ?> <b data-location-count="custom" hidden></b></span></label>
                    <?php continue; endif; ?>
                    <label title="<?php echo e($info['hint']); ?>"><input type="radio" name="location_scope" value="<?php echo $key; ?>" <?php echo $draftLocation === $key ? 'checked' : ''; ?>><span><?php echo e($info['label']); ?> <b data-location-count="<?php echo $key; ?>"><?php echo number_format(alert_count_for($audienceCells, $draftRole, $key)); ?></b></span></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <fieldset class="ca-field" data-role-field<?php echo $draftLocation === 'custom' ? ' hidden' : ''; ?>>
                <legend>Who they are</legend>
                <div class="ca-segment" role="radiogroup" aria-label="Role">
                    <?php foreach (ALERT_ROLES as $key => $label): ?>
                    <label><input type="radio" name="recipient_role" value="<?php echo $key; ?>" <?php echo $draftRole === $key ? 'checked' : ''; ?>><span><?php echo e($label); ?></span></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
        </div>

        <!-- Custom audience: chosen in a pop-up (filters, or hand-picked people, even just one); this row says who it is -->
        <div class="ca-custom-summary" data-custom-summary<?php echo $draftLocation === 'custom' ? '' : ' hidden'; ?>>
            <span class="ca-custom-summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 6h16M7 12h10M10 18h4"/></svg></span>
            <span class="ca-custom-summary-text"><strong data-custom-summary-text>Custom audience</strong><small data-custom-summary-count></small></span>
            <button type="button" class="btn-outline btn-sm" data-custom-edit>Edit</button>
        </div>
        <dialog class="report-sheet ca-custom-dialog" data-custom-dialog aria-labelledby="ca-custom-title">
            <header class="report-sheet-head">
                <span class="ca-confirm-icon ca-custom-dialog-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 6h16M7 12h10M10 18h4"/></svg></span>
                <div class="report-sheet-title"><h2 id="ca-custom-title">Custom audience</h2><p>Choose people by filters, or pick them by name (even just one person).</p></div>
                <button type="button" class="user-manage-close" data-custom-done aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
            </header>
        <section class="ca-custom report-sheet-body" data-custom-panel aria-label="Custom audience">
            <div class="ca-custom-head">
                <div class="ca-segment" role="radiogroup" aria-label="Choose people">
                    <label><input type="radio" name="custom[mode]" value="filters" checked><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M7 12h10M10 18h4"/></svg>By filters</span></label>
                    <label><input type="radio" name="custom[mode]" value="people"><span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/></svg>Pick people</span></label>
                </div>
                <p class="ca-custom-match" data-custom-match aria-live="polite"></p>
            </div>
            <div class="ca-custom-filters" data-custom-filters>
                <p class="ca-custom-group">Who</p>
                <div class="ca-custom-field">
                    <span class="ca-custom-label">Course / department</span>
                    <button type="button" class="ca-multi-button" data-course-open aria-haspopup="dialog"><span data-multi-summary>Any course</span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>
                    <!-- Its own small pop-up, so a long list never pushes the filters around. -->
                    <dialog class="report-sheet ca-course-picker" data-multi aria-labelledby="ca-course-title">
                        <header class="report-sheet-head">
                            <span class="ca-confirm-icon ca-custom-dialog-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M3 9.5 12 4l9 5.5-9 5.5-9-5.5Z"/><path d="M7 12v4.5c1.4 1.3 3.1 2 5 2s3.6-.7 5-2V12"/></svg></span>
                            <div class="report-sheet-title"><h2 id="ca-course-title">Course / department</h2><p>Pick one or more. None picked means every course.</p></div>
                            <button type="button" class="user-manage-close" data-course-done aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                        </header>
                        <div class="report-sheet-body ca-course-body">
                            <?php if (count($customCourses) > 6): ?><input type="search" class="ca-multi-find" placeholder="Find a course or department" data-multi-find aria-label="Find a course"><?php endif; ?>
                            <div class="ca-multi-list">
                                <?php foreach ($customCourses as $course): ?>
                                <label><input type="checkbox" name="custom[courses][]" value="<?php echo e($course); ?>"><span><?php echo e($course); ?></span></label>
                                <?php endforeach; ?>
                                <?php if (!$customCourses): ?><p class="ca-multi-none">No courses saved on accounts yet.</p><?php endif; ?>
                            </div>
                        </div>
                        <footer class="report-sheet-foot">
                            <button type="button" class="btn-outline" data-course-clear>Clear</button>
                            <div class="report-sheet-actions"><button type="button" data-course-done data-course-done-main>Done</button></div>
                        </footer>
                    </dialog>
                </div>
                <div class="ca-custom-field">
                    <span class="ca-custom-label">Year level</span>
                    <div class="ca-segment" role="group" aria-label="Year level">
                        <?php foreach ([1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th', 5 => '5th'] as $year => $label): ?>
                        <label><input type="checkbox" name="custom[years][]" value="<?php echo $year; ?>"><span><?php echo $label; ?></span></label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="ca-custom-field">
                    <span class="ca-custom-label">Role</span>
                    <div class="ca-segment" role="group" aria-label="Role">
                        <label><input type="checkbox" name="custom[roles][]" value="student"><span>Students</span></label>
                        <label><input type="checkbox" name="custom[roles][]" value="employee"><span>Employees</span></label>
                    </div>
                </div>
                <div class="ca-custom-field">
                    <span class="ca-custom-label">Sex</span>
                    <div class="ca-segment" role="group" aria-label="Sex">
                        <?php foreach (ALERT_CUSTOM_SEX as $key => $label): ?>
                        <label><input type="checkbox" name="custom[sex][]" value="<?php echo $key; ?>"><span><?php echo e($label); ?></span></label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php if (accessibility_staff_can_see()): ?>
                <div class="ca-custom-field">
                    <span class="ca-custom-label">Needs assistance</span>
                    <div class="ca-custom-control">
                        <div class="ca-segment ca-segment-wrap" role="group" aria-label="Needs assistance">
                            <?php foreach (ALERT_CUSTOM_NEEDS as $key => $label): ?>
                            <label><input type="checkbox" name="custom[needs][]" value="<?php echo $key; ?>"<?php echo $key === 'any' ? ' data-needs-any' : ''; ?>><span><?php echo e($key === 'any' ? 'Anyone' : $label); ?></span></label>
                            <?php endforeach; ?>
                        </div>
                        <small>From what people chose in their profile. Kept for campus safety staff only.</small>
                    </div>
                </div>
                <?php endif; ?>
                <p class="ca-custom-group">Where</p>
                <div class="ca-custom-field">
                    <span class="ca-custom-label">Where they are</span>
                    <div class="ca-segment" role="radiogroup" aria-label="Where they are">
                        <label><input type="radio" name="custom[where]" value="all" checked><span>Anywhere</span></label>
                        <label><input type="radio" name="custom[where]" value="on_campus"><span>On campus now</span></label>
                        <label><input type="radio" name="custom[where]" value="off_campus"><span>Off campus</span></label>
                    </div>
                </div>
                <div class="ca-custom-field">
                    <label class="ca-custom-label" for="ca-custom-building">In a building now</label>
                    <div class="ca-custom-control">
                        <select id="ca-custom-building" name="custom[building]">
                            <option value="0">Any building</option>
                            <?php foreach ($customBuildings as $building): ?><option value="<?php echo (int) $building['id']; ?>"><?php echo e($building['name']); ?></option><?php endforeach; ?>
                        </select>
                        <small>Placed there by their phone app in the last <?php echo (int) PRESENCE_AREA_MINUTES; ?> minutes</small>
                    </div>
                </div>
                <p class="ca-custom-note">Leave a filter empty to include everyone. Filters combine: a course and a year level means people in both.</p>
            </div>
            <div class="ca-custom-people" data-custom-people hidden>
                <div class="ca-people-find">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg>
                    <input type="search" placeholder="Search by name or ID number" autocomplete="off" data-people-find aria-label="Search people to send to" aria-controls="ca-people-results" aria-expanded="false">
                    <ul class="ca-people-results" id="ca-people-results" data-people-results role="listbox" hidden></ul>
                </div>
                <ul class="ca-people-chips" data-people-chips aria-label="People who will get this"></ul>
                <p class="ca-custom-note" data-people-empty>No one picked yet. Search above and pick one person or several.</p>
            </div>
        </section>
            <footer class="report-sheet-foot">
                <button type="button" class="btn-outline" data-custom-clear>Clear all</button>
                <div class="report-sheet-actions"><button type="button" data-custom-done data-custom-done-main>Done</button></div>
            </footer>
        </dialog>

        </section>

        <section class="ca-step" aria-labelledby="ca-step-message">
        <h4 class="ca-step-title" id="ca-step-message"><span aria-hidden="true">3</span>Message</h4>
        <div class="ca-field">
            <div class="ca-field-head"><label for="alert-title">Subject</label><span class="char-count" data-count-for="alert-title">0 / 160</span></div>
            <input id="alert-title" name="title" type="text" maxlength="160" required placeholder="e.g. Classes suspended this afternoon" value="<?php echo e($draft['title'] ?? ''); ?>">
        </div>
        <div class="ca-field">
            <div class="ca-field-head"><label for="alert-message">Message</label><span class="char-count" data-count-for="alert-message">0 / 5000</span></div>
            <textarea id="alert-message" name="message" rows="4" maxlength="5000" required placeholder="Say what is happening, who it affects, and what people should do next."><?php echo e($draft['message'] ?? ''); ?></textarea>
        </div>
        </section>

        <section class="ca-step" aria-labelledby="ca-step-send">
        <h4 class="ca-step-title" id="ca-step-send"><span aria-hidden="true">4</span>Send by</h4>
        <fieldset class="ca-field">
            <legend class="visually-hidden">Send by</legend>
            <div class="ca-channels">
                <label class="ca-channel is-fixed"><input type="checkbox" checked disabled><span><strong>In the app</strong><small>Always on · every account's notification bell</small></span></label>
                <label class="ca-channel<?php echo $mailReady ? '' : ' is-unavailable'; ?>" data-channel-label="email"<?php echo $mailReady ? '' : ' data-issue="Not set up: the server\'s private config has no email (SMTP) login yet."'; ?>><input type="checkbox" name="channels[]" value="email" <?php echo $mailReady && in_array('email', $draftChannels, true) ? 'checked' : ''; ?> <?php echo $mailReady ? '' : 'disabled'; ?>><span><strong>Email</strong><small><?php echo $mailReady ? 'People with email alerts on' : 'Not set up'; ?></small></span></label>
                <?php if ($smsShown): ?><label class="ca-channel<?php echo $smsReady ? '' : ' is-unavailable'; ?>" data-channel-label="sms"<?php echo $smsReady ? '' : ' data-issue="Not set up: the server\'s private config has no SMS gateway or Amazon SNS login yet."'; ?>><input type="checkbox" name="channels[]" value="sms" data-sms-channel <?php echo $smsReady && in_array('sms', $draftChannels, true) ? 'checked' : ''; ?> <?php echo $smsReady ? '' : 'disabled'; ?>><span><strong>Text (SMS)</strong><small><?php echo $smsReady ? 'Mobile numbers · costs load' : 'Not set up'; ?></small></span></label><?php endif; ?>
                <label class="ca-channel<?php echo $pushReady ? '' : ' is-unavailable'; ?>" data-channel-label="push"<?php echo $pushReady ? '' : ' data-issue="Not set up: the server\'s private config has no Firebase service account yet."'; ?>><input type="checkbox" name="channels[]" value="push" <?php echo $pushReady && in_array('push', $draftChannels, true) ? 'checked' : ''; ?> <?php echo $pushReady ? '' : 'disabled'; ?>><span><strong>Push</strong><small><?php echo $pushReady ? ($appInstalls . ' ' . ($appInstalls === 1 ? 'phone has' : 'phones have') . ' the app') : 'Not set up'; ?></small></span></label>
            </div>
        </fieldset>
        <details class="ca-more">
            <summary>How delivery works</summary>
            <p>“On campus now” means the person's latest gate scan is an entry from the last <?php echo (int) ALERT_PRESENCE_HOURS; ?> hours. Everyone in the audience sees the alert in their notifications. <?php if ($smsShown): ?>Text messages are shortened to fit about two texts, and SMS is ticked automatically for emergencies.<?php endif; ?></p>
        </details>
        </section>
    </form>

    <aside class="card ca-send" aria-labelledby="ca-send-title">
        <header class="ca-compose-head ca-send-head"><h3 id="ca-send-title">Send</h3></header>
        <div class="ca-send-total"><strong data-recipient-total>0</strong><span>people will see this in the app</span></div>
        <p class="ca-send-email" data-email-line></p>
        <p class="ca-send-email" data-sms-line<?php echo $smsShown ? '' : ' hidden'; ?>></p>
        <p class="ca-send-email" data-push-line></p>
        <button type="button" class="ca-send-button" data-review-send title="Review and send (Ctrl + Enter)"><?php echo $svg('<path d="M4 12 20 4l-4 16-4-7-8-1Z"/>'); ?>Review &amp; send</button>
        <p class="ca-send-hint" data-send-hint></p>
        <p class="ca-send-warn" data-sms-warning hidden></p>
        <div class="ca-preview alert-preview" data-type="<?php echo e($draftType); ?>">
            <p class="ca-preview-label">Preview</p>
            <p class="ca-preview-to">To <span data-preview-audience>everyone</span></p>
            <p class="ca-preview-subject" data-preview-subject></p>
            <div class="ca-preview-body" data-preview-body></div>
        </div>
        <div class="ca-status" data-channel-status aria-live="polite">
            <p class="ca-status-title">Delivery <button type="button" class="ca-status-refresh" data-status-refresh title="Check again" aria-label="Check delivery status again"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12a8 8 0 1 1-2.3-5.6L20 8M20 3v5h-5"/></svg></button></p>
            <ul>
                <li data-state="ok"><i aria-hidden="true"></i><span><strong>In the app</strong><small>Ready</small></span></li>
                <li data-status="email" data-state="<?php echo $mailReady ? 'checking' : 'off'; ?>"><i aria-hidden="true"></i><span><strong>Email</strong><small><?php echo $mailReady ? 'Checking…' : 'Not set up'; ?></small></span></li>
                <?php if ($smsShown): ?><li data-status="sms" data-state="<?php echo $smsReady ? 'checking' : 'off'; ?>"><i aria-hidden="true"></i><span><strong>Text (SMS)</strong><small><?php echo $smsReady ? 'Checking…' : 'Not set up'; ?></small></span></li><?php endif; ?>
                <li data-status="push" data-state="<?php echo $pushReady ? 'checking' : 'off'; ?>"><i aria-hidden="true"></i><span><strong>Push (app)</strong><small><?php echo $pushReady ? 'Checking…' : 'Not set up'; ?></small></span></li>
            </ul>
            <button type="button" class="ca-tests-open" data-tests-open><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12 20 4l-4 16-4-7-8-1Z"/></svg>Send a test…</button>
        </div>
    </aside>
</div>
        <!-- Test messages: one text, email or push to check a channel works (pop-up, so the column stays short). -->
        <dialog class="report-sheet ca-tests-dialog" data-tests-dialog aria-labelledby="ca-tests-title">
            <header class="report-sheet-head">
                <span class="ca-confirm-icon ca-custom-dialog-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 12 20 4l-4 16-4-7-8-1Z"/></svg></span>
                <div class="report-sheet-title"><h2 id="ca-tests-title">Send a test</h2><p>Check that a delivery channel works before a real alert. Only the person you enter gets it.</p></div>
                <button type="button" class="user-manage-close" data-tests-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
            </header>
            <div class="report-sheet-body ca-tests-body">
        <?php if ($smsReady): ?>
        <form class="ca-sms-test" id="ca-sms-test" method="post" action="announcements.php" data-native>
            <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="test_sms">
            <label for="ca-test-phone">Send a test text</label>
            <div><input id="ca-test-phone" name="test_phone" type="tel" inputmode="tel" autocomplete="off" maxlength="20" required placeholder="09XX XXX XXXX"><button type="submit" class="btn-outline btn-sm">Send test</button></div>
            <small>Sends one short message through the <?php echo e(strtolower(campus_sms_provider())); ?> to check texts work.</small>
        </form>
        <?php endif; ?>
        <form class="ca-sms-test" id="ca-email-test" method="post" action="announcements.php" data-native>
            <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="test_email">
            <label for="ca-test-email">Send a test email</label>
            <div><input id="ca-test-email" name="test_email" type="email" autocomplete="off" maxlength="190" required placeholder="you@example.com"><button type="submit" class="btn-outline btn-sm">Send test</button></div>
            <small>Checks that sign-up codes and email alerts can go out. If it fails, it says which step went wrong.</small>
        </form>
        <?php if ($pushReady): ?>
        <form class="ca-sms-test" id="ca-push-test" method="post" action="announcements.php" data-native>
            <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="test_push">
            <label for="ca-test-user">Send a test push</label>
            <div><input id="ca-test-user" name="test_user" type="text" autocomplete="off" maxlength="60" required placeholder="Username or ID number"><button type="submit" class="btn-outline btn-sm">Send test</button></div>
            <small>Sends a short notification to that person's phone app (they must have signed in to it once).</small>
        </form>
        <?php endif; ?>
            </div>
        </dialog>

<?php
// Sent alerts: the same alert (title, type and audience) sent again within 15 minutes is shown once, "×N".
$historyItems = [];
foreach ($historyForScript as $index => $item) {
    $time = strtotime($history[$index]['created_at']);
    $lastKey = array_key_last($historyItems);
    if ($lastKey !== null) {
        $last = $historyItems[$lastKey];
        if ($last['item']['title'] === $item['title'] && $last['item']['type'] === $item['type'] && $last['item']['audience'] === $item['audience'] && $last['oldest'] - $time <= 900) {
            $historyItems[$lastKey]['repeats']++;
            $historyItems[$lastKey]['oldest'] = $time;
            continue;
        }
    }
    $historyItems[] = ['index' => $index, 'item' => $item, 'time' => $time, 'oldest' => $time, 'repeats' => 1];
}
$historyTypeCounts = array_count_values(array_map(static fn($entry) => $entry['item']['type'], $historyItems));
$historyDay = static fn(int $time): string => date('Y-m-d', $time) === date('Y-m-d') ? 'Today' : (date('Y-m-d', $time) === date('Y-m-d', strtotime('-1 day')) ? 'Yesterday' : date('l, M j', $time));
$historyByDay = [];
foreach ($historyItems as $position => $entry) $historyByDay[$historyDay($entry['time'])][] = $entry + ['position' => $position];
$deliveryIcons = [
    'app' => '<rect x="6" y="3" width="12" height="18" rx="2.5"/><path d="M11 18h2"/>',
    'email' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/>',
    'sms' => '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12Z"/><path d="M8.5 12h.01M12 12h.01M15.5 12h.01"/>',
    'push' => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
];
?>
<section class="card ca-history" id="ca-history" aria-labelledby="ca-history-title">
    <header class="ca-history-head">
        <div>
            <h3 id="ca-history-title">Sent alerts</h3>
            <p data-history-caption>Click one to read it or send it again</p>
        </div>
    </header>
    <div class="ca-history-tabs" role="tablist" aria-label="Alert type">
        <button type="button" role="tab" aria-selected="true" data-history-filter="all">All <b><?php echo count($historyItems); ?></b></button>
        <?php foreach (ALERT_TYPES as $key => $info): if (empty($historyTypeCounts[$key])) continue; ?>
        <button type="button" role="tab" aria-selected="false" class="is-<?php echo e($key); ?>" data-history-filter="<?php echo e($key); ?>"><?php echo e($info['label']); ?> <b><?php echo (int) $historyTypeCounts[$key]; ?></b></button>
        <?php endforeach; ?>
        <button type="button" role="tab" aria-selected="false" aria-controls="ca-history-tests" class="is-tests" data-history-view="tests">Test messages <b<?php echo $testFailures ? ' class="is-bad" title="' . $testFailures . ' failed"' : ''; ?>><?php echo count($testHistory); ?></b></button>
    </div>
    <div id="ca-history-sent" data-history-panel="sent">
    <?php if (!$historyItems): ?>
        <div class="empty-state"><strong>No alerts sent yet</strong><p>Alerts you send will be listed here with their delivery results.</p></div>
    <?php else: ?>
    <div class="ca-history-tools">
        <label class="ca-history-search"><span class="visually-hidden">Search sent alerts</span><input type="search" placeholder="Search title or message" autocomplete="off" data-history-search></label>
        <label><span>Sent by</span><select data-history-channel>
            <option value="">Any way</option>
            <option value="email">Email</option>
            <?php if ($smsShown): ?><option value="sms">Text (SMS)</option><?php endif; ?>
            <option value="push">Push (app)</option>
            <option value="app">App only</option>
            <option value="failed">Had failures</option>
        </select></label>
        <label><span>Who</span><select data-history-role>
            <option value="">Anyone</option>
            <?php foreach (ALERT_ROLES as $key => $label): if ($key === 'all') continue; ?><option value="<?php echo e($key); ?>"><?php echo e($label); ?></option><?php endforeach; ?>
        </select></label>
        <label><span>Where</span><select data-history-location>
            <option value="">Anywhere</option>
            <option value="on_campus">On campus</option>
            <option value="off_campus">Off campus</option>
            <option value="custom">Custom</option>
        </select></label>
        <button type="button" class="btn-outline btn-sm" data-history-clear hidden>Clear</button>
    </div>
    <p class="ca-history-none" data-history-none hidden>No sent alerts match these filters.</p>
    <div class="ca-history-days">
        <?php foreach ($historyByDay as $day => $entries): ?>
        <div class="ca-history-day" data-history-day>
            <h4><?php echo e($day); ?></h4>
            <ul class="ca-history-list">
                <?php foreach ($entries as $entry): $item = $entry['item']; $failedEmail = $item['failed'] > 0; $failedSms = $item['smsFailed'] > 0; $failedPush = $item['pushFailed'] > 0; ?>
                <?php
                $channels = array_merge($item['recipients'] > 0 ? ['email'] : [], $item['sms'] > 0 ? ['sms'] : [], $item['push'] > 0 ? ['push'] : []) ?: ['app'];
                if ($failedEmail || $failedSms || $failedPush) $channels[] = 'failed';
                ?>
                <li data-history-item data-type="<?php echo e($item['type']); ?>" data-channels="<?php echo e(implode(' ', $channels)); ?>" data-role="<?php echo e($item['role']); ?>" data-location="<?php echo e($item['location']); ?>" data-text="<?php echo e(mb_strtolower($item['title'] . ' ' . $item['message'] . ' ' . $item['by'])); ?>"<?php echo $entry['position'] >= $recentShown ? ' hidden' : ''; ?>>
                    <button type="button" class="ca-history-row is-<?php echo e($item['type']); ?>" data-history-index="<?php echo (int) $entry['index']; ?>">
                        <span class="ca-history-icon"><?php echo $svg($typeIcons[$item['type']]); ?></span>
                        <span class="ca-history-main">
                            <span class="ca-history-title"><strong><?php echo e($item['title']); ?></strong><?php if ($entry['repeats'] > 1): ?><span class="ca-history-repeat" title="Sent <?php echo (int) $entry['repeats']; ?> times within a few minutes">×<?php echo (int) $entry['repeats']; ?></span><?php endif; ?></span>
                            <span class="ca-history-snippet"><?php echo e(mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $item['message'])), 0, 140, '…')); ?></span>
                            <span class="ca-history-tags"><span class="ca-history-tag is-type"><?php echo e($item['typeLabel']); ?></span><span class="ca-history-tag"><?php echo e($item['audience']); ?></span></span>
                        </span>
                        <span class="ca-history-delivery">
                            <span class="ca-history-stat" title="Shown in the app to <?php echo (int) $item['app']; ?> <?php echo $item['app'] === 1 ? 'person' : 'people'; ?>"><?php echo $svg($deliveryIcons['app']); ?><?php echo number_format($item['app']); ?></span>
                            <?php if ($item['recipients'] > 0): ?><span class="ca-history-stat <?php echo $failedEmail ? 'is-bad' : 'is-ok'; ?>" title="Emails: <?php echo (int) $item['sent']; ?> sent of <?php echo (int) $item['recipients']; ?><?php echo $failedEmail ? ', ' . (int) $item['failed'] . ' failed' : ''; ?>"><?php echo $svg($deliveryIcons['email']); ?><?php echo (int) $item['sent']; ?>/<?php echo (int) $item['recipients']; ?></span><?php endif; ?>
                            <?php if ($item['sms'] > 0): ?><span class="ca-history-stat <?php echo $failedSms ? 'is-bad' : 'is-ok'; ?>" title="Texts: <?php echo (int) $item['smsSent']; ?> sent of <?php echo (int) $item['sms']; ?><?php echo $failedSms ? ', ' . (int) $item['smsFailed'] . ' failed' : ''; ?>"><?php echo $svg($deliveryIcons['sms']); ?><?php echo (int) $item['smsSent']; ?>/<?php echo (int) $item['sms']; ?></span><?php endif; ?>
                            <?php if ($item['push'] > 0): ?><span class="ca-history-stat <?php echo $failedPush ? 'is-bad' : 'is-ok'; ?>" title="Push: <?php echo (int) $item['pushSent']; ?> sent of <?php echo (int) $item['push']; ?> phones<?php echo $failedPush ? ', ' . (int) $item['pushFailed'] . ' failed' : ''; ?>"><?php echo $svg($deliveryIcons['push']); ?><?php echo (int) $item['pushSent']; ?>/<?php echo (int) $item['push']; ?></span><?php endif; ?>
                        </span>
                        <span class="ca-history-when"><strong><?php echo e(date('g:i A', $entry['time'])); ?></strong><small>by <?php echo e($item['by']); ?></small></span>
                    </button>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endforeach; ?>
    </div>
    <button type="button" class="btn-outline btn-sm ca-history-more" data-history-toggle<?php echo count($historyItems) > $recentShown ? '' : ' hidden'; ?>>Show all <?php echo count($historyItems); ?></button>
    <?php endif; ?>
    </div>
    <div id="ca-history-tests" role="tabpanel" data-history-panel="tests" hidden>
        <?php if (!$testHistory): ?>
            <div class="empty-state"><strong>No test messages yet</strong><p>Use "Send a test email", "Send a test text" or "Send a test push" above; each try is listed here with its result.</p></div>
        <?php else: ?>
        <ul class="ca-test-list">
            <?php foreach ($testHistory as $test): ?>
            <li class="<?php echo $test['ok'] ? 'is-ok' : 'is-bad'; ?>">
                <span class="ca-test-icon" title="<?php echo e(['email' => 'Test email', 'sms' => 'Test text (SMS)', 'push' => 'Test push'][$test['channel']]); ?>"><?php echo $svg($deliveryIcons[$test['channel']]); ?></span>
                <span class="ca-test-main">
                    <strong><?php echo e(['email' => 'Test email', 'sms' => 'Test text', 'push' => 'Test push'][$test['channel']]); ?><?php if ($test['to'] !== ''): ?> <span>to <?php echo e($test['to']); ?></span><?php endif; ?></strong>
                    <small><?php echo e($test['result']); ?></small>
                </span>
                <span class="ca-test-status"><?php echo $test['ok'] ? 'Sent' : 'Failed'; ?></span>
                <span class="ca-history-when"><strong><?php echo e(date('M j, g:i A', $test['time'])); ?></strong><small>by <?php echo e($test['by']); ?></small></span>
            </li>
            <?php endforeach; ?>
        </ul>
        <p class="ca-footnote">"Sent" means the email service, phone gateway or Firebase accepted the message. It doesn't prove it reached the inbox or phone; check there too. Shows the latest 50 tests.</p>
        <?php endif; ?>
    </div>
</section>

<dialog class="report-sheet ca-confirm" id="alert-confirm" aria-labelledby="alert-confirm-title">
    <header class="report-sheet-head">
        <span class="ca-confirm-icon" data-confirm-icon aria-hidden="true"></span>
        <div class="report-sheet-title"><h2 id="alert-confirm-title">Send this alert?</h2><p>It's delivered immediately and can't be recalled.</p></div>
        <button type="button" class="user-manage-close" data-dialog-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
    </header>
    <div class="report-sheet-body">
        <dl class="confirm-summary">
            <div><dt>Goes to</dt><dd data-confirm-audience></dd></div>
            <div><dt>Recipients</dt><dd data-confirm-count></dd></div>
            <div><dt>Sent by</dt><dd data-confirm-channels></dd></div>
        </dl>
        <div class="ca-confirm-message"><strong data-confirm-subject></strong><p data-confirm-message></p></div>
        <p class="ca-confirm-note" data-confirm-note hidden></p>
        <p class="ca-confirm-type" data-confirm-type hidden></p>
    </div>
    <footer class="report-sheet-foot">
        <button type="button" class="btn-outline" data-confirm-edit>Edit first</button>
        <div class="report-sheet-actions"><button type="button" class="btn-outline" data-dialog-close>Cancel</button><button type="submit" form="alert-form" data-confirm-send>Send now</button></div>
    </footer>
</dialog>

<dialog class="report-sheet" id="alert-history-dialog" aria-labelledby="alert-history-title">
    <header class="report-sheet-head">
        <span class="ca-confirm-icon" data-history-icon aria-hidden="true"></span>
        <div class="report-sheet-title"><h2 id="alert-history-title" data-history-title></h2><p data-history-meta></p></div>
        <button type="button" class="user-manage-close" data-dialog-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
    </header>
    <div class="report-sheet-body">
        <dl class="report-facts report-facts-flush">
            <div><dt>Audience</dt><dd data-history-audience></dd></div>
            <div><dt>Delivered</dt><dd data-history-delivered></dd></div>
            <div><dt>Sent by</dt><dd data-history-by></dd></div>
        </dl>
        <div class="report-bubble" data-history-message></div>
    </div>
    <footer class="report-sheet-foot">
        <button type="button" class="btn-outline is-danger" data-history-delete>Delete</button>
        <div class="report-sheet-actions"><button type="button" class="btn-outline" data-dialog-close>Close</button><button type="button" data-history-reuse>Reuse this alert</button></div>
    </footer>
</dialog>
<form method="post" action="announcements.php" id="alert-delete-form" hidden>
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="action" value="delete_alert">
    <input type="hidden" name="id" value="">
</form>

<script>
(() => {
    const form = document.getElementById('alert-form');
    if (!form) return;
    const cells = <?php echo json_encode($audienceCells, $jsonFlags); ?>;
    const appInstalls = <?php echo (int) $appInstalls; ?>;
    const types = <?php echo json_encode(ALERT_TYPES, $jsonFlags); ?>;
    const roles = <?php echo json_encode(ALERT_ROLES, $jsonFlags); ?>;
    const history = <?php echo json_encode($historyForScript, $jsonFlags); ?>;
    const icons = <?php echo json_encode(array_map($svg, $typeIcons), $jsonFlags); ?>;
    const quickAlerts = <?php echo json_encode($quickAlerts, $jsonFlags); ?>;
    const mailReady = <?php echo $mailReady ? 'true' : 'false'; ?>;
    const smsReady = <?php echo $smsReady ? 'true' : 'false'; ?>;
    let smsState = smsReady ? 'checking' : 'off';
    const pushReady = <?php echo $pushReady ? 'true' : 'false'; ?>;
    const channelOn = (name) => !!form.querySelector(`input[name="channels[]"][value="${name}"]:checked`);
    const templates = {
        suspension: { type: 'announcement', title: 'Classes suspended today', message: 'Classes and office work are suspended today, [date], because of [reason].\n\nPlease stay safe and watch your email for further updates.' },
        event: { type: 'event', title: 'Join us: [event name]', message: '[Event name] will be held on [date] at [time] in [venue].\n\nAll students and employees are welcome. Bring your campus ID for entry.' },
        advisory: { type: 'security', title: 'Please stay alert on campus', message: 'We have received reports of [incident] near [location].\n\nKeep your belongings secure, walk in groups after dark, and report anything suspicious to the guard house right away.' },
        evacuation: { type: 'emergency', title: 'Evacuate [building] now', message: 'Please leave [building] immediately using the nearest safe exit and go to [assembly area].\n\nFollow instructions from security staff. Do not use elevators. Do not go back inside until it is declared safe.' },
    };
    const $ = (selector, root = document) => root.querySelector(selector);
    const number = new Intl.NumberFormat();
    const value = (name) => form.elements[name].value;
    const check = (name, val) => { const input = form.querySelector(`input[name="${name}"][value="${val}"]`); if (input) input.checked = true; };
    // Custom audiences are counted by the server as the filters change (see loadCustomCounts below).
    let customCounts = null;
    const countFor = (role, location, channel = 'app') => location === 'custom' ? (customCounts ? customCounts[channel] : 0) : cells.reduce((sum, cell) => {
        if (role !== 'all' && cell.role !== role) return sum;
        if (location === 'on_campus' && !cell.on_campus) return sum;
        if (location === 'off_campus' && cell.on_campus) return sum;
        return sum + cell[channel];
    }, 0);
    const audienceLabel = (role, location) => {
        if (location === 'custom') return customLabel();
        const who = role === 'all' ? 'everyone' : roles[role].toLowerCase();
        return location === 'on_campus' ? `${who} on campus now` : location === 'off_campus' ? `${who} off campus` : who;
    };
    const setIcon = (node, type) => { node.innerHTML = icons[type]; node.className = `ca-confirm-icon is-${type}`; };

    function refresh() {
        const role = value('recipient_role'), location = value('location_scope'), type = value('alert_type');
        const total = countFor(role, location);
        document.querySelectorAll('[data-location-count]').forEach((badge) => { badge.textContent = number.format(countFor(role, badge.dataset.locationCount)); });
        syncCustomPanel(location);
        // The counts on the quick "Send to" buttons follow the chosen people (All / Students / Employees).
        const quickRole = document.querySelector('input[name="quick_role"]:checked')?.value || 'all';
        document.querySelectorAll('[data-quick-count]').forEach((badge) => { badge.textContent = number.format(countFor(quickRole, badge.dataset.quickCount)); });
        $('[data-recipient-total]').textContent = number.format(total);
        $('[data-preview-audience]').textContent = audienceLabel(role, location);
        const subject = form.elements.title.value.trim(), body = form.elements.message.value.trim();
        $('[data-preview-subject]').textContent = subject ? types[type].prefix + subject : 'Your subject appears here';
        $('[data-preview-subject]').classList.toggle('is-placeholder', !subject);
        $('[data-preview-body]').textContent = body || 'Your message appears here as people will see it.';
        $('[data-preview-body]').classList.toggle('is-placeholder', !body);
        $('.ca-preview').dataset.type = type;
        const emailTotal = countFor(role, location, 'email');
        $('[data-email-line]').textContent = !mailReady ? 'Email is not set up.'
            : !channelOn('email') ? 'Not sending by email.'
            : emailTotal === 0 ? 'No one in this audience gets email alerts.'
            : `${number.format(emailTotal)} of them also get an email.`;
        const smsTotal = countFor(role, location, type === 'emergency' ? 'sms_all' : 'sms');
        const smsOptedOut = countFor(role, location, 'sms_all') - countFor(role, location, 'sms');
        $('[data-sms-line]').textContent = !smsReady ? 'Text messages are not set up.'
            : !channelOn('sms') ? 'Not sending text messages.'
            : smsTotal === 0 ? 'No one in this audience gets text alerts.'
            : `${number.format(smsTotal)} will get a text message.` + (type === 'emergency' && smsOptedOut ? ` Emergencies include the ${number.format(smsOptedOut)} who turned texts off.` : '');
        const pushTotal = countFor(role, location, type === 'emergency' ? 'push_all' : 'push');
        const pushOptedOut = countFor(role, location, 'push_all') - countFor(role, location, 'push');
        $('[data-push-line]').textContent = !pushReady ? 'Push notifications are not set up.'
            : !channelOn('push') ? 'Not sending push notifications.'
            : pushTotal === 0 ? 'No one in this audience has the app with push on.'
            : `${number.format(pushTotal)} get a push notification on the app.` + (type === 'emergency' && pushOptedOut ? ` Emergencies include the ${number.format(pushOptedOut)} who turned push off.` : '');
        const warning = $('[data-sms-warning]');
        const smsProblem = smsReady && channelOn('sms') && (smsState === 'offline' || smsState === 'error');
        warning.hidden = !smsProblem;
        warning.innerHTML = smsState === 'error' ? '<strong>Texts can\'t be sent right now.</strong> Check the SMS gateway login on the server.'
            : '<strong>The SMS phone is offline.</strong> Texts will wait and go out when the phone is back online. In-app and email alerts still go now.';
        let reason = '';
        if (location === 'custom' && customMode() === 'people' && !pickedPeople().length) reason = 'Pick at least one person to send to.';
        else if (location === 'custom' && !customCounts) reason = 'Counting who matches…';
        else if (total === 0) reason = 'No one matches this audience right now.';
        else if (!subject || !body) reason = 'Add a subject and message to continue.';
        $('[data-send-hint]').textContent = reason || `${types[type].label} to ${audienceLabel(role, location)}.`;
        $('[data-send-hint]').classList.toggle('is-blocked', reason !== '');
        $('[data-review-send]').disabled = reason !== '';
        $('[data-review-send]').classList.toggle('is-emergency', type === 'emergency');
        document.querySelectorAll('[data-count-for]').forEach((counter) => {
            const field = document.getElementById(counter.dataset.countFor);
            counter.textContent = `${number.format(field.value.length)} / ${number.format(field.maxLength)}`;
        });
    }
    form.addEventListener('input', refresh);
    form.addEventListener('change', refresh);
    document.querySelectorAll('input[name="quick_role"]').forEach((input) => input.addEventListener('change', refresh));

    // ---------- Custom audience: filters or hand-picked people ----------
    const roleField = $('[data-role-field]'), customSummary = $('[data-custom-summary]'), customDialog = $('[data-custom-dialog]');
    const openCustom = () => { if (!customDialog.open) customDialog.showModal(); };
    const closeCustom = () => { if (customDialog.open) customDialog.close(); };
    customDialog.addEventListener('close', () => { refresh(); $('[data-custom-edit]').focus({ preventScroll: true }); });
    customDialog.addEventListener('click', (event) => { if (event.target === customDialog) closeCustom(); });
    customDialog.querySelectorAll('[data-custom-done]').forEach((button) => button.addEventListener('click', closeCustom));
    $('[data-custom-edit]').addEventListener('click', openCustom);
    // Choosing Custom (or clicking it again while chosen) opens the pop-up.
    form.querySelector('input[name="location_scope"][value="custom"]').addEventListener('click', () => setTimeout(openCustom));
    $('[data-custom-clear]').addEventListener('click', () => {
        setCustom({ mode: customMode(), courses: [], years: [], roles: [], sex: [], needs: [], where: 'all', building: 0, peopleList: [] });
        refresh();
    });
    // Needs assistance: "Anyone" or specific needs, not both.
    form.addEventListener('change', (event) => {
        if (event.target.name !== 'custom[needs][]' || !event.target.checked) return;
        const any = event.target.matches('[data-needs-any]');
        form.querySelectorAll('input[name="custom[needs][]"]').forEach((input) => { if (input !== event.target && input.matches('[data-needs-any]') !== any) input.checked = false; });
    });
    const peopleFind = $('[data-people-find]'), peopleResults = $('[data-people-results]'), peopleChips = $('[data-people-chips]');
    const multi = $('[data-multi]');
    const customMode = () => form.querySelector('input[name="custom[mode]"]:checked')?.value || 'filters';
    const checkedValues = (name) => [...form.querySelectorAll(`input[name="${name}"]:checked`)].map((input) => input.value);
    const pickedPeople = () => [...peopleChips.querySelectorAll('[data-person]')].map((chip) => ({ id: chip.dataset.person, name: chip.dataset.name }));
    const ordinal = (n) => `${n}${{ 1: 'st', 2: 'nd', 3: 'rd' }[n] || 'th'}`;
    function customLabel() {
        if (customMode() === 'people') {
            const names = pickedPeople().map((person) => person.name);
            if (!names.length) return 'no one picked yet';
            return names.length <= 2 ? names.join(' and ') : `${names[0]}, ${names[1]} and ${names.length - 2} more`;
        }
        const parts = [];
        const courses = checkedValues('custom[courses][]'), years = checkedValues('custom[years][]'), roleList = checkedValues('custom[roles][]');
        if (courses.length) parts.push(courses.length <= 3 ? courses.join(', ') : `${courses.length} courses`);
        if (years.length) parts.push(`${years.map(ordinal).join(', ')} year`);
        const sexList = checkedValues('custom[sex][]'), needList = checkedValues('custom[needs][]');
        const sexNames = { male: 'male', female: 'female', unspecified: 'not given' };
        if (sexList.length) parts.push(sexList.map((key) => sexNames[key]).join(' or '));
        if (needList.length) parts.push(needList.includes('any') ? 'needing assistance' : `needing assistance (${needList.map((key) => form.querySelector(`input[name="custom[needs][]"][value="${key}"]`).nextElementSibling.textContent).join(', ')})`);
        let who = roleList.length === 1 ? (roleList[0] === 'student' ? 'students' : 'employees') : 'everyone';
        const where = form.querySelector('input[name="custom[where]"]:checked')?.value;
        if (where === 'on_campus') who += ' on campus now';
        if (where === 'off_campus') who += ' off campus';
        const building = form.elements['custom[building]'];
        if (building.value !== '0') who += ` in ${building.selectedOptions[0].textContent}`;
        parts.push(who);
        return parts.join(' · ');
    }
    function syncCustomPanel(location) {
        const custom = location === 'custom';
        roleField.hidden = custom;
        // The summary row under "Where they are" says who the custom audience is; Edit reopens the pop-up.
        customSummary.hidden = !custom;
        const label = customLabel();
        $('[data-custom-summary-text]').textContent = label.charAt(0).toUpperCase() + label.slice(1);
        $('[data-custom-summary-count]').textContent = !customCounts ? 'Counting…' : `${number.format(customCounts.app)} ${customCounts.app === 1 ? 'person' : 'people'}`;
        $('[data-custom-done-main]').textContent = !customCounts ? 'Done' : `Done · ${number.format(customCounts.app)} ${customCounts.app === 1 ? 'person' : 'people'}`;
        const people = customMode() === 'people';
        $('[data-custom-filters]').hidden = people;
        $('[data-custom-people]').hidden = !people;
        $('[data-people-empty]').hidden = pickedPeople().length > 0;
        const badge = $('[data-location-count="custom"]');
        badge.hidden = !custom || !customCounts;
        const count = customCounts ? customCounts.app : null;
        $('[data-custom-match]').textContent = !custom ? '' : count === null ? 'Counting…' : `${number.format(count)} ${count === 1 ? 'person matches' : 'people match'}`;
        const courses = checkedValues('custom[courses][]');
        $('[data-multi-summary]').textContent = !courses.length ? 'Any course' : courses.length <= 2 ? courses.join(', ') : `${courses[0]} and ${courses.length - 1} more`;
        $('[data-course-open]').classList.toggle('is-set', courses.length > 0);
        $('[data-course-done-main]').textContent = courses.length ? `Done · ${courses.length} picked` : 'Done';
    }
    // Ask the server how many people the custom choice reaches (by each channel); quick after the last change.
    let customTimer = 0, customRequest = null;
    function loadCustomCounts() {
        clearTimeout(customTimer);
        if (value('location_scope') !== 'custom') return;
        customTimer = setTimeout(async () => {
            customRequest?.abort();
            customRequest = new AbortController();
            const params = new URLSearchParams({ custom_count: '1' });
            new FormData(form).forEach((val, key) => { if (key.startsWith('custom[')) params.append(key, val); });
            try {
                const response = await fetch(`announcements.php?${params}`, { signal: customRequest.signal, headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error(String(response.status));
                customCounts = await response.json();
            } catch (error) {
                if (error.name === 'AbortError') return;
                customCounts = null;
                $('[data-custom-match]').textContent = 'Could not count right now. Check the connection.';
                return;
            }
            refresh();
        }, 180);
    }
    form.addEventListener('change', (event) => {
        if (event.target.name === 'location_scope' || event.target.name?.startsWith('custom[')) { customCounts = null; refresh(); loadCustomCounts(); }
    });
    // Course list: its own pop-up (open, Done, click outside), narrowed by typing; Done says how many are picked.
    const courseButton = $('[data-course-open]');
    courseButton.addEventListener('click', () => { multi.showModal(); multi.querySelector('[data-multi-find]')?.focus(); });
    multi.querySelectorAll('[data-course-done]').forEach((button) => button.addEventListener('click', () => multi.close()));
    multi.addEventListener('click', (event) => { if (event.target === multi) multi.close(); });
    multi.addEventListener('close', () => courseButton.focus({ preventScroll: true }));
    $('[data-course-clear]').addEventListener('click', () => {
        multi.querySelectorAll('input[type="checkbox"]:checked').forEach((input) => { input.checked = false; });
        multi.querySelector('input[type="checkbox"]')?.dispatchEvent(new Event('change', { bubbles: true })); // recounts like a tick does
    });
    multi.querySelector('[data-multi-find]')?.addEventListener('keydown', (event) => { if (event.key === 'Enter') event.preventDefault(); });
    multi.querySelector('[data-multi-find]')?.addEventListener('input', (event) => {
        const words = event.target.value.trim().toLowerCase();
        multi.querySelectorAll('.ca-multi-list label').forEach((label) => { label.hidden = words !== '' && !label.textContent.toLowerCase().includes(words); });
    });

    // Picking people: search by name or ID number, click (or Enter) to add a chip; × removes it.
    function addPerson(person) {
        if (peopleChips.querySelector(`[data-person="${CSS.escape(String(person.id))}"]`)) return;
        const chip = document.createElement('li');
        chip.dataset.person = person.id;
        chip.dataset.name = person.name;
        const text = document.createElement('span');
        const name = document.createElement('strong'); name.textContent = person.name;
        const meta = document.createElement('small'); meta.textContent = [person.idNumber, person.role, person.course].filter(Boolean).join(' · ');
        text.append(name, meta);
        const field = document.createElement('input');
        field.type = 'hidden'; field.name = 'custom[people][]'; field.value = person.id;
        const remove = document.createElement('button');
        remove.type = 'button'; remove.className = 'ca-chip-remove'; remove.setAttribute('aria-label', `Remove ${person.name}`); remove.title = `Remove ${person.name}`;
        remove.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>';
        remove.addEventListener('click', () => { chip.remove(); customCounts = null; refresh(); loadCustomCounts(); peopleFind.focus(); });
        chip.append(text, field, remove);
        peopleChips.append(chip);
    }
    const showResults = (open) => { peopleResults.hidden = !open; peopleFind.setAttribute('aria-expanded', String(open)); };
    function renderResults(people) {
        peopleResults.innerHTML = '';
        if (!people.length) {
            const none = document.createElement('li'); none.className = 'ca-people-none'; none.textContent = 'No one found';
            peopleResults.append(none);
        }
        people.forEach((person) => {
            const picked = !!peopleChips.querySelector(`[data-person="${CSS.escape(String(person.id))}"]`);
            const item = document.createElement('li');
            const button = document.createElement('button');
            button.type = 'button'; button.setAttribute('role', 'option'); button.disabled = picked;
            const name = document.createElement('strong'); name.textContent = person.name;
            const meta = document.createElement('small'); meta.textContent = [person.idNumber, person.role, person.course].filter(Boolean).join(' · ') + (picked ? ' · already added' : '');
            button.append(name, meta);
            button.addEventListener('click', () => {
                addPerson(person);
                peopleFind.value = ''; showResults(false); peopleFind.focus();
                customCounts = null; refresh(); loadCustomCounts();
            });
            item.append(button);
            peopleResults.append(item);
        });
        showResults(true);
    }
    let findTimer = 0, findRequest = null;
    peopleFind.addEventListener('input', () => {
        clearTimeout(findTimer);
        const query = peopleFind.value.trim();
        if (query.length < 2) { showResults(false); return; }
        findTimer = setTimeout(async () => {
            findRequest?.abort();
            findRequest = new AbortController();
            try {
                const response = await fetch(`announcements.php?people_search=${encodeURIComponent(query)}`, { signal: findRequest.signal, headers: { Accept: 'application/json' } });
                if (response.ok) renderResults((await response.json()).people || []);
            } catch (_) { /* aborted or offline: keep the last results */ }
        }, 200);
    });
    peopleFind.addEventListener('keydown', (event) => {
        // Enter adds the first match instead of submitting the form; Esc closes the list.
        if (event.key === 'Enter') { event.preventDefault(); peopleResults.querySelector('button:not(:disabled)')?.click(); }
        if (event.key === 'Escape' && !peopleResults.hidden) { event.preventDefault(); event.stopPropagation(); showResults(false); }
        if (event.key === 'ArrowDown' && !peopleResults.hidden) { event.preventDefault(); peopleResults.querySelector('button:not(:disabled)')?.focus(); }
    });
    peopleResults.addEventListener('keydown', (event) => {
        const buttons = [...peopleResults.querySelectorAll('button:not(:disabled)')];
        const index = buttons.indexOf(document.activeElement);
        if (event.key === 'ArrowDown') { event.preventDefault(); buttons[Math.min(index + 1, buttons.length - 1)]?.focus(); }
        if (event.key === 'ArrowUp') { event.preventDefault(); (index <= 0 ? peopleFind : buttons[index - 1]).focus(); }
        if (event.key === 'Escape') { event.preventDefault(); showResults(false); peopleFind.focus(); }
    });
    document.addEventListener('click', (event) => { if (!peopleResults.hidden && !event.target.closest('.ca-people-find')) showResults(false); });

    /** Puts a saved custom audience back on the form (a kept draft, or "Reuse this alert"). */
    function setCustom(custom) {
        const set = (name, values) => form.querySelectorAll(`input[name="${name}"]`).forEach((input) => { input.checked = values.includes(input.value); });
        check('custom[mode]', custom.mode === 'people' ? 'people' : 'filters');
        set('custom[courses][]', custom.courses || []);
        set('custom[years][]', (custom.years || []).map(String));
        set('custom[roles][]', custom.roles || []);
        set('custom[sex][]', custom.sex || []);
        set('custom[needs][]', custom.needs || []);
        check('custom[where]', custom.where || 'all');
        const building = form.elements['custom[building]'];
        building.value = String(custom.building || 0);
        if (building.selectedIndex < 0) building.value = '0';
        peopleChips.innerHTML = '';
        (custom.peopleList || []).forEach(addPerson);
        customCounts = null;
        loadCustomCounts();
    }
    setCustom(<?php echo json_encode($draftCustom, $jsonFlags); ?>);

    // ---------- review & send ----------
    const confirmDialog = document.getElementById('alert-confirm');
    const historyDialog = document.getElementById('alert-history-dialog');
    [confirmDialog, historyDialog].forEach((dialog) => {
        dialog.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => dialog.close()));
        dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
    });
    function review(note = '') {
        if (!form.reportValidity()) return;
        const type = value('alert_type'), role = value('recipient_role'), location = value('location_scope');
        const total = countFor(role, location);
        setIcon($('[data-confirm-icon]', confirmDialog), type);
        confirmDialog.classList.toggle('is-emergency', type === 'emergency');
        $('#alert-confirm-title').textContent = `Send this ${types[type].label.toLowerCase()}?`;
        $('[data-confirm-type]', confirmDialog).textContent = types[type].label;
        $('[data-confirm-audience]', confirmDialog).textContent = audienceLabel(role, location).replace(/^./, (c) => c.toUpperCase());
        const emailTotal = mailReady && channelOn('email') ? countFor(role, location, 'email') : 0;
        const smsTotal = smsReady && channelOn('sms') ? countFor(role, location, type === 'emergency' ? 'sms_all' : 'sms') : 0;
        const pushTotal = pushReady && channelOn('push') ? countFor(role, location, type === 'emergency' ? 'push_all' : 'push') : 0;
        $('[data-confirm-count]', confirmDialog).textContent = `${number.format(total)} in the app${emailTotal ? ` · ${number.format(emailTotal)} by email` : ''}${pushTotal ? ` · ${number.format(pushTotal)} by push` : ''}${smsTotal ? ` · ${number.format(smsTotal)} by text` : ''}`;
        $('[data-confirm-channels]', confirmDialog).textContent = ['In the app', channelOn('push') && pushReady ? 'push notification' : null, channelOn('email') && mailReady ? 'email' : null, channelOn('sms') && smsReady ? 'text message' : null].filter(Boolean).join(', ')
            + (channelOn('sms') && smsState === 'offline' ? ' (the SMS phone is offline; texts will wait)' : '');
        $('[data-confirm-subject]', confirmDialog).textContent = types[type].prefix + form.elements.title.value.trim();
        $('[data-confirm-message]', confirmDialog).textContent = form.elements.message.value.trim();
        const sendButton = $('[data-confirm-send]', confirmDialog);
        sendButton.textContent = total ? `Send to ${number.format(total)} ${total === 1 ? 'person' : 'people'}` : 'No one to send to';
        sendButton.classList.toggle('is-emergency', type === 'emergency');
        sendButton.disabled = total === 0;
        const noteBox = $('[data-confirm-note]', confirmDialog);
        noteBox.textContent = note;
        noteBox.hidden = !note;
        confirmDialog.showModal();
        sendButton.focus();
    }
    $('[data-review-send]').addEventListener('click', () => review());
    form.addEventListener('keydown', (event) => { if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && !$('[data-review-send]').disabled) { event.preventDefault(); review(); } });
    $('[data-confirm-edit]', confirmDialog).addEventListener('click', () => {
        confirmDialog.close();
        form.scrollIntoView({ behavior: 'smooth', block: 'start' });
        form.elements.message.focus({ preventScroll: true });
    });
    form.addEventListener('submit', (event) => {
        const sendButton = $('[data-confirm-send]', confirmDialog);
        // Only "Send now" in the review sends. Enter in a box submits the form through its default button (which
        // is that same Send now), so anything else opens the review instead of sending straight away.
        if (event.submitter !== sendButton || !confirmDialog.open) {
            event.preventDefault();
            if (!$('[data-review-send]').disabled) review();
            return;
        }
        sendButton.disabled = true;
        sendButton.textContent = 'Sending…';
    });

    // ---------- quick send: fill everything in and go straight to the review ----------
    const fill = (item, location, role = 'all') => {
        check('alert_type', item.type);
        check('location_scope', location);
        check('recipient_role', role);
        if (location === 'custom' && item.custom) setCustom(item.custom);
        form.elements.title.value = item.title;
        form.elements.message.value = item.message;
        refresh();
    };
    document.querySelectorAll('[data-quick]').forEach((button) => button.addEventListener('click', () => {
        const item = quickAlerts[button.dataset.quick];
        const chosen = document.querySelector('input[name="quick_audience"]:checked').value;
        const role = document.querySelector('input[name="quick_role"]:checked')?.value || 'all';
        // Emergencies go where the admin chose; announcements (suspension, all clear) go to everyone in that group.
        let location = item.type === 'emergency' ? chosen : 'all';
        let note = '';
        if (location !== 'all' && countFor(role, location) === 0) {
            note = `Nobody matches “${audienceLabel(role, location)}” right now, so this goes to ${audienceLabel(role, 'all')} instead.`;
            location = 'all';
        }
        fill(item, location, role);
        review(note);
    }));

    // ---------- templates (with blanks to fill in) ----------
    const templateSelect = $('[data-template-select]');
    templateSelect.addEventListener('change', () => {
        const template = templates[templateSelect.value];
        templateSelect.value = '';
        if (!template) return;
        const hasDraft = form.elements.title.value.trim() || form.elements.message.value.trim();
        if (hasDraft && !confirm('Replace your current subject and message with this template?')) return;
        check('alert_type', template.type);
        form.elements.title.value = template.title;
        form.elements.message.value = template.message;
        refresh();
        // Jump to the first [blank] to fill in.
        const field = form.elements.title.value.includes('[') ? form.elements.title : form.elements.message;
        const start = field.value.indexOf('[');
        field.focus();
        if (start >= 0) field.setSelectionRange(start, field.value.indexOf(']', start) + 1);
    });

    // ---------- sent alerts ----------
    const openHistory = (index) => {
        const item = history[index];
        if (!item) return;
        setIcon($('[data-history-icon]', historyDialog), item.type);
        $('[data-history-title]', historyDialog).textContent = item.title;
        $('[data-history-meta]', historyDialog).textContent = `${item.typeLabel} · ${item.when}`;
        $('[data-history-audience]', historyDialog).textContent = item.audience;
        $('[data-history-delivered]', historyDialog).textContent = `${item.app} in the app, i.e. the notification bell · ${item.recipients ? `email ${item.sent} of ${item.recipients}${item.failed ? ` (${item.failed} failed)` : ''}` : 'no emails'}`
            + (item.sms ? ` · texts ${item.smsSent} of ${item.sms}${item.smsFailed ? ` (${item.smsFailed} failed)` : ''}` : '')
            + (item.push ? ` · push ${item.pushSent} of ${item.push} phones${item.pushFailed ? ` (${item.pushFailed} failed)` : ''}` : '')
            + ` · ${appInstalls} ${appInstalls === 1 ? 'account has' : 'accounts have'} the mobile app now`;
        $('[data-history-by]', historyDialog).textContent = item.by;
        $('[data-history-message]', historyDialog).textContent = item.message;
        historyDialog.dataset.index = index;
        historyDialog.showModal();
    };
    document.querySelectorAll('[data-history-index]').forEach((row) => row.addEventListener('click', () => openHistory(Number(row.dataset.historyIndex))));
    // Delete a sent alert (also clears it from everyone's notifications).
    const deleteButton = $('[data-history-delete]', historyDialog);
    deleteButton?.addEventListener('click', () => {
        const item = history[Number(historyDialog.dataset.index)];
        if (!item) return;
        if (!confirm(`Delete "${item.title}"?\n\nThis removes the alert and takes it out of everyone's notifications in the app. This can't be undone.`)) return;
        const deleteForm = document.getElementById('alert-delete-form');
        deleteForm.elements.id.value = item.id;
        deleteForm.submit();
    });
    // Type tabs plus search / delivery / role / place filters; the first few show until "Show all",
    // and day headings hide when empty.
    const historyItems = [...document.querySelectorAll('[data-history-item]')];
    const moreButton = $('[data-history-toggle]');
    const recentShown = <?php echo (int) $recentShown; ?>;
    const historySearch = $('[data-history-search]'), historyChannel = $('[data-history-channel]');
    const historyRole = $('[data-history-role]'), historyLocation = $('[data-history-location]');
    const historyClear = $('[data-history-clear]'), historyNone = $('[data-history-none]');
    let historyFilter = 'all', showAllHistory = false;
    const syncHistory = () => {
        if (!historyItems.length) return;
        const words = historySearch.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
        const channel = historyChannel.value, role = historyRole.value, location = historyLocation.value;
        let shown = 0, matching = 0;
        historyItems.forEach((item) => {
            const match = (historyFilter === 'all' || item.dataset.type === historyFilter)
                && (!channel || item.dataset.channels.split(' ').includes(channel))
                && (!role || item.dataset.role === role)
                && (!location || item.dataset.location === location)
                && words.every((word) => item.dataset.text.includes(word));
            if (match) matching++;
            const visible = match && (showAllHistory || shown < recentShown);
            item.hidden = !visible;
            if (visible) shown++;
        });
        document.querySelectorAll('[data-history-day]').forEach((day) => { day.hidden = !day.querySelector('[data-history-item]:not([hidden])'); });
        historyNone.hidden = matching > 0;
        historyClear.hidden = !(words.length || channel || role || location);
        if (moreButton) {
            moreButton.hidden = matching <= recentShown;
            moreButton.textContent = showAllHistory ? 'Show fewer' : `Show all ${matching}`;
        }
    };
    // The last tab, "Test messages", swaps the alert list (and its filters) for the list of test messages.
    const showHistoryView = (view) => {
        document.querySelectorAll('[data-history-panel]').forEach((panel) => { panel.hidden = panel.dataset.historyPanel !== view; });
        const caption = document.querySelector('[data-history-caption]');
        if (caption) caption.textContent = view === 'tests' ? 'Every test email, text and push, with its result' : 'Click one to read it or send it again';
    };
    const historyTabs = document.querySelectorAll('[data-history-filter], [data-history-view]');
    const selectHistoryTab = (tab) => historyTabs.forEach((other) => other.setAttribute('aria-selected', String(other === tab)));
    document.querySelectorAll('[data-history-view]').forEach((tab) => tab.addEventListener('click', () => { selectHistoryTab(tab); showHistoryView('tests'); }));
    if (location.hash === '#test-history') document.querySelector('[data-history-view]')?.click();
    // "Send a test" pop-up; it opens again when coming back from a test, so the result sits next to its form.
    const testsDialog = document.querySelector('[data-tests-dialog]');
    document.querySelector('[data-tests-open]').addEventListener('click', () => testsDialog.showModal());
    document.querySelector('[data-tests-close]').addEventListener('click', () => testsDialog.close());
    testsDialog.addEventListener('click', (event) => { if (event.target === testsDialog) testsDialog.close(); });
    if (/^#ca-(sms|email|push)-test$/.test(location.hash)) testsDialog.showModal();
    document.querySelectorAll('[data-history-filter]').forEach((tab) => tab.addEventListener('click', () => {
        historyFilter = tab.dataset.historyFilter;
        selectHistoryTab(tab);
        showHistoryView('sent');
        if (historyItems.length) syncHistory();
    }));
    if (historyItems.length) {
        historySearch.addEventListener('input', syncHistory);
        [historyChannel, historyRole, historyLocation].forEach((select) => select.addEventListener('change', syncHistory));
        historyClear.addEventListener('click', () => {
            historySearch.value = '';
            [historyChannel, historyRole, historyLocation].forEach((select) => { select.value = ''; });
            syncHistory();
            historySearch.focus();
        });
    }
    if (moreButton) moreButton.addEventListener('click', () => { showAllHistory = !showAllHistory; syncHistory(); });
    syncHistory();
    $('[data-history-reuse]', historyDialog).addEventListener('click', () => {
        const item = history[Number(historyDialog.dataset.index)];
        fill(item, item.location, item.role);
        historyDialog.close();
        form.scrollIntoView({ behavior: 'smooth', block: 'start' });
        form.elements.title.focus({ preventScroll: true });
    });

    // ---------- delivery status: is email reachable, is the SMS phone online? (checked every minute) ----------
    const statusBox = $('[data-channel-status]');
    const ago = (iso) => {
        const minutes = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60000));
        if (minutes < 1) return 'just now';
        if (minutes < 60) return `${minutes} min ago`;
        const hours = Math.round(minutes / 60);
        return hours < 48 ? `${hours} h ago` : `${Math.round(hours / 24)} days ago`;
    };
    const setStatus = (name, state, text) => {
        const row = statusBox.querySelector(`[data-status="${name}"]`);
        if (!row) return;
        row.dataset.state = state;
        row.querySelector('small').textContent = text;
        // The matching option above is greyed out while its service has a problem, and says what on hover.
        // It can still be ticked: the check may be stale, and an offline SMS phone sends its texts when it is back.
        const option = form.querySelector(`[data-channel-label="${name}"]`);
        if (!option || option.classList.contains('is-unavailable')) return;
        const issue = state === 'error' || state === 'offline';
        option.classList.toggle('has-issue', issue);
        if (issue) option.dataset.issue = text; else delete option.dataset.issue;
    };
    async function checkStatus() {
        if (!mailReady && !smsReady && !pushReady) return;
        try {
            const response = await fetch('announcements.php?channel_status=1', { credentials: 'same-origin', cache: 'no-store' });
            const data = await response.json();
            if (mailReady) setStatus('email', data.email.state, data.email.state === 'ok' ? 'Ready' : data.email.message);
            if (smsReady) {
                const sms = data.sms;
                smsState = sms.state;
                const text = sms.state === 'ok' ? (sms.device ? `Online · ${sms.device}${sms.lastSeen ? ' · ' + ago(sms.lastSeen) : ''}` : sms.message)
                    : sms.state === 'offline' ? `Phone offline${sms.lastSeen ? ' · last seen ' + ago(sms.lastSeen) : ''}` : sms.message;
                setStatus('sms', sms.state, text);
            }
            if (pushReady) setStatus('push', data.push.state, data.push.message);
        } catch (error) {
            if (mailReady) setStatus('email', 'error', "Couldn't check right now");
            if (smsReady) { setStatus('sms', 'error', "Couldn't check right now"); smsState = 'error'; }
            if (pushReady) setStatus('push', 'error', "Couldn't check right now");
        }
        refresh();
    }
    $('[data-status-refresh]').addEventListener('click', () => {
        if (mailReady) setStatus('email', 'checking', 'Checking…');
        if (smsReady) setStatus('sms', 'checking', 'Checking…');
        if (pushReady) setStatus('push', 'checking', 'Checking…');
        checkStatus();
    });
    checkStatus();
    setInterval(() => { if (!document.hidden) checkStatus(); }, 60000);

    refresh();
})();
</script>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
