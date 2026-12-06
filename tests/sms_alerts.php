<?php
// Checks text messages (SMS): number formats, the alert's text version, and sending alerts by email and/or SMS.
// Rolled-back transaction; command-line runs never send real texts or emails (they go to an outbox).
// Usage: php tests/sms_alerts.php            (runs every scenario in its own process)
//        php tests/sms_alerts.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['number_formats', 'sms_text_is_short', 'alert_by_sms_only', 'alert_by_email_only', 'alert_by_both', 'sms_skips_people_without_numbers', 'test_text_needs_valid_number', 'opted_out_only_get_emergencies', 'new_accounts_texts_off', 'delivery_is_timed', 'delivery_reports_are_collected', 'analytics_shows_delivery', 'test_history_tab', 'failed_test_email_is_logged', 'sms_hidden_when_switched_off'];
$scenario = $argv[1] ?? null;

if ($scenario === null) {
    $failed = 0;
    foreach ($scenarios as $name) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($name) . ' 2>&1', $output, $code);
        $line = trim(implode(' ', $output));
        $passed = $code === 0 && str_contains($line, 'PASS');
        if (!$passed) $failed++;
        fwrite(STDOUT, ($passed ? '  ok   ' : '  FAIL ') . $name . ($passed ? '' : ' — ' . substr($line, 0, 400)) . "\n");
    }
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} SMS check(s) failed.\n" : "All SMS checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/campus_alerts.php';

$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzsms' . bin2hex(random_bytes(3));
// Only this test's people are in the audience.
$conn->query("UPDATE users SET is_banned = 1 WHERE username NOT LIKE 'zzsms%'");
// SMS in Campus Alerts is experimental and off by default; these checks run with it switched on.
$conn->query("INSERT INTO system_settings (name, value) VALUES ('alerts.sms_experimental', '1') ON DUPLICATE KEY UPDATE value = '1'");
unset($GLOBALS['system_settings_cache']);

$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, $conn): void {
    while (ob_get_level() > 0) ob_end_clean();
    try {
        [$passed, $message] = $testCheck();
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage() . ' line ' . $error->getLine()];
    }
    $conn->rollback();
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

$makeUser = static function (string $suffix, string $phone, bool $emailAlerts = true) use ($conn, $prefix): void {
    $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, receive_email_notifications) VALUES (?, 'x', 'Zz', 'Sms', ?, ?, 'Test', ?)");
    $username = $prefix . $suffix;
    $email = $username . '@example.test';
    $optIn = $emailAlerts ? 1 : 0;
    $stmt->bind_param('sssi', $username, $email, $phone, $optIn);
    $stmt->execute();
};
/** Posts the alert form as an admin. The page redirects (ends the run), so set $testCheck first. */
$sendAlert = static function (array $channels) use ($conn, $prefix): void {
    $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-admin', 'x', 0, 'admin', 1)");
    $_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}-admin", 'role' => 'admin'];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/announcements.php';
    $_POST = ['alert_type' => 'emergency', 'recipient_role' => 'all', 'location_scope' => 'all', 'title' => 'Evacuate the test hall', 'message' => 'Leave now.', 'channels' => $channels];
    ob_start();
    require __DIR__ . '/../admin/announcements.php';
};
$texts = static fn(): array => array_column($GLOBALS['campus_sms_outbox'] ?? [], 'to');
$emails = static fn(): array => array_column($GLOBALS['campus_mail_outbox'] ?? [], 'to');
$latest = static fn(): array => $conn->query('SELECT sms_count, sms_sent, recipient_count FROM campus_announcements ORDER BY id DESC LIMIT 1')->fetch_assoc() ?: [];

switch ($scenario) {
    case 'number_formats':
        $results = array_map('campus_sms_number', ['09171234567', '0917 123 4567', '9171234567', '639171234567', '+63 917-123-4567', '+14155550123', '12345', '', 'abc']);
        $testCheck = static fn() => [$results === ['+639171234567', '+639171234567', '+639171234567', '+639171234567', '+639171234567', '+14155550123', null, null, null],
            'Philippine numbers are accepted the way people type them and turned into +63…; bad numbers are rejected'];
        break;
    case 'sms_text_is_short':
        $short = alert_sms_text('emergency', 'Evacuate now', "Leave now.\n\nGo to the field.");
        $long = alert_sms_text('announcement', 'Notice', str_repeat('word ', 300));
        $testCheck = static fn() => [$short === '[EMERGENCY] Evacuate now: Leave now. Go to the field. - Campus Presence' && mb_strlen($long) <= 306 && str_contains($long, '(see the portal)'),
            'the text version is one line, labelled, and long alerts are cut to about two texts'];
        break;
    case 'alert_by_sms_only':
        $makeUser('a', '09171111111');
        $makeUser('b', '+639172222222');
        $makeUser('c', '0917 111 1111'); // same number as a, written differently: one text
        $testCheck = static function () use ($texts, $emails, $latest): array {
            $to = $texts();
            sort($to);
            $row = $latest();
            return [$to === ['+639171111111', '+639172222222'] && $emails() === [] && (int) $row['sms_count'] === 2 && (int) $row['sms_sent'] === 2,
                'SMS-only alerts text each mobile number once, send no email, and record the text counts'];
        };
        $sendAlert(['sms']);
        break;
    case 'alert_by_email_only':
        $makeUser('a', '09171111111');
        $testCheck = static fn() => [$texts() === [] && count($emails()) === (campus_mail_ready() ? 1 : 0), 'email-only alerts send no texts'];
        $sendAlert(['email']);
        break;
    case 'alert_by_both':
        $makeUser('a', '09171111111');
        $testCheck = static fn() => [$texts() === ['+639171111111'] && count($emails()) === (campus_mail_ready() ? 1 : 0), 'ticking both sends an email and a text'];
        $sendAlert(['email', 'sms']);
        break;
    case 'sms_skips_people_without_numbers':
        $makeUser('a', '');
        $makeUser('b', 'not a number');
        $makeUser('c', '09173333333');
        $testCheck = static fn() => [$texts() === ['+639173333333'] && (int) $conn->query("SELECT COUNT(*) AS n FROM user_notifications n JOIN users u ON u.id = n.user_id WHERE u.username LIKE '{$prefix}%'")->fetch_assoc()['n'] === 3,
            'people without a valid number still get the alert in the app, just no text'];
        $sendAlert(['sms']);
        break;
    case 'test_text_needs_valid_number':
        $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-admin', 'x', 0, 'admin', 1)");
        $_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}-admin", 'role' => 'admin'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/announcements.php';
        $_POST = ['action' => 'test_sms', 'test_phone' => '12345'];
        $testCheck = static fn() => [$texts() === [] && str_contains($_SESSION['flash']['error'] ?? '', campus_sms_ready() ? 'Enter a mobile number' : 'not set up'), 'the test text refuses a number that can\'t be real'];
        ob_start();
        require __DIR__ . '/../admin/announcements.php';
        break;
    case 'new_accounts_texts_off':
        $makeUser('new', '09173333333');
        $row = $conn->query("SELECT receive_sms_notifications AS texts, " . alert_sms_where('u') . " AS announcement, " . alert_sms_where('u', true) . " AS emergency FROM users u WHERE username = '{$prefix}new'")->fetch_assoc();
        $testCheck = static fn() => [(int) $row['texts'] === 0 && !(int) $row['announcement'] && (int) $row['emergency'] === 1,
            'a new account with a phone number has text alerts off until they turn them on; emergencies still text them'];
        break;
    case 'opted_out_only_get_emergencies':
        $makeUser('a', '09171111111');
        $makeUser('b', '09172222222');
        $conn->query("UPDATE users SET receive_sms_notifications = 1 WHERE username = '{$prefix}a'"); // texts start off: a turned them on
        $conn->query("UPDATE users SET receive_sms_notifications = 0 WHERE username = '{$prefix}b'");
        $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-admin', 'x', 0, 'admin', 1)");
        $adminId = (int) $conn->insert_id;
        alert_deliver($conn, $adminId, 'announcement', 'all', 'all', 'Classes resume', 'Back tomorrow.', null, 'campus_send_sms_many');
        $announcementTexts = $texts();
        $GLOBALS['campus_sms_outbox'] = [];
        alert_deliver($conn, $adminId, 'emergency', 'all', 'all', 'Evacuate', 'Leave now.', null, 'campus_send_sms_many');
        $emergencyTexts = $texts();
        sort($emergencyTexts);
        $cells = alert_audience_counts($conn);
        $testCheck = static fn() => [$announcementTexts === ['+639171111111'] && $emergencyTexts === ['+639171111111', '+639172222222']
            && alert_count_for($cells, 'all', 'all', 'sms') === 1 && alert_count_for($cells, 'all', 'all', 'sms_all') === 2,
            'people who turned texts off get no announcement texts, but emergencies still reach them; the counts show both'];
        break;
    case 'delivery_is_timed':
        $makeUser('a', '09171111111');
        $testCheck = static function () use ($conn): array {
            $row = $conn->query('SELECT app_ms, email_ms, sms_ms, sms_track FROM campus_announcements ORDER BY id DESC LIMIT 1')->fetch_assoc();
            return [$row['app_ms'] !== null && $row['sms_ms'] !== null && (int) $row['sms_ms'] >= (int) $row['app_ms'] && ($row['email_ms'] !== null) === campus_mail_ready() && $row['sms_track'] === null,
                'each channel is timed from pressing Send (texts captured on the command line have nothing to track)'];
        };
        $sendAlert(['email', 'sms']);
        break;
    case 'delivery_reports_are_collected':
        // Two alerts waiting for reports: one fully delivered (2 batches), one still on its way.
        $start = time() - 120;
        $insert = static function (array $batches) use ($conn, $start): int {
            $track = json_encode(['start' => $start, 'batches' => $batches]);
            $stmt = $conn->prepare("INSERT INTO campus_announcements (title, message, alert_type, sms_count, sms_sent, sms_track) VALUES ('zz', 'zz', 'emergency', 3, 3, ?)");
            $stmt->bind_param('s', $track);
            $stmt->execute();
            return (int) $conn->insert_id;
        };
        $done = $insert([['zzA', 2], ['zzB', 1]]);
        $waiting = $insert([['zzC', 3]]);
        $reports = [
            'zzA' => ['final' => true, 'reached' => 2, 'lost' => 0, 'outAt' => $start + 3, 'reachedAt' => $start + 9],
            'zzB' => ['final' => true, 'reached' => 0, 'lost' => 1, 'outAt' => $start + 4, 'reachedAt' => null],
            'zzC' => ['final' => false, 'reached' => 1, 'lost' => 0, 'outAt' => $start + 2, 'reachedAt' => null],
        ];
        $checked = alert_sms_track_delivery($conn, 50, static fn(string $id) => $reports[$id] ?? ['final' => true, 'reached' => 0, 'lost' => 0, 'outAt' => null, 'reachedAt' => null]);
        $again = alert_sms_track_delivery($conn, 50, static fn(string $id) => throw new RuntimeException('checked again within a minute'));
        $row = static fn(int $id) => $conn->query("SELECT sms_reached, sms_lost, sms_out_seconds, sms_reach_seconds, sms_track IS NULL AS finished FROM campus_announcements WHERE id = {$id}")->fetch_assoc();
        $a = $row($done);
        $b = $row($waiting);
        $testCheck = static fn() => [$checked >= 2 && $again === 0
            && [(int) $a['sms_reached'], (int) $a['sms_lost'], (int) $a['sms_out_seconds'], (int) $a['sms_reach_seconds'], (int) $a['finished']] === [2, 1, 4, 9, 1]
            && [(int) $b['sms_reached'], (int) $b['finished']] === [1, 0] && $b['sms_reach_seconds'] === null,
            'delivery reports add up per alert, use the slowest batch, stop when final, and are not re-asked within a minute'];
        break;
    case 'analytics_shows_delivery':
        $makeUser('a', '09171111111');
        $makeUser('b', 'no phone', false);
        $stmt = $conn->prepare("INSERT INTO campus_announcements (title, message, alert_type, app_count, recipient_count, sent_count, sms_count, sms_sent, sms_reached, app_ms, email_ms, sms_ms, sms_reach_seconds) VALUES ('zz', 'zz', 'emergency', 2, 1, 1, 1, 1, 1, 40, 900, 1500, 12)");
        $stmt->execute();
        $report = analytics_delivery($conn, date('Y-m-d 00:00:00'), date('Y-m-d 00:00:00', strtotime('+1 day')));
        $testCheck = static fn() => [$report['speed']['app']['median'] >= 0 && $report['totals']['reached'] >= 1 && $report['speed']['reach']['median'] !== null
            && $report['coverage']['people'] === 2 && $report['coverage']['sms'] === 1 && $report['coverage']['email'] === 1,
            'Analytics reports delivery times, texts that reached phones, and how many accounts each channel can reach'];
        break;
    case 'test_history_tab':
        $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-admin', 'x', 0, 'admin', 1)");
        $_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}-admin", 'role' => 'admin'];
        admin_audit_log($conn, 'campus_alert_sms_test', 'announcement', null, ['ok' => true, 'to' => '•••• 4567', 'provider' => 'Phone gateway']);
        admin_audit_log($conn, 'campus_alert_email_test', 'announcement', null, ['ok' => false, 'to' => 'zz•••t@example.test', 'host' => 'smtp.example.test', 'stage' => 'SMTP password authentication', 'code' => 535]);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/announcements.php';
        ob_start();
        require __DIR__ . '/../admin/announcements.php';
        $html = (string) ob_get_clean();
        $testCheck = static fn() => [str_contains($html, 'data-history-view="tests"') && str_contains($html, 'to •••• 4567') && str_contains($html, 'Sent to the phone gateway')
            && str_contains($html, 'Failed at &quot;SMTP password authentication&quot; (SMTP 535)') && str_contains($html, 'class="ca-test-list"'),
            'Campus Alerts has a Test messages tab listing each test with a masked recipient, the result and the failing step'];
        break;
    case 'sms_hidden_when_switched_off':
        // Switched off in Advanced settings: the SMS choice is gone and a forged "sms" channel sends nothing.
        $conn->query("UPDATE system_settings SET value = '0' WHERE name = 'alerts.sms_experimental'");
        unset($GLOBALS['system_settings_cache']);
        $makeUser('a', '09171234567');
        $testCheck = static fn() => [!sms_experimental_on($conn) && $texts() === [] && (int) ($latest()['sms_count'] ?? -1) === 0,
            'with the experimental SMS switch off, Campus Alerts sends no texts even if "sms" is posted'];
        $sendAlert(['sms']);
        break;
    case 'failed_test_email_is_logged':
        // A closed local port: sending really fails, and nothing can leave this computer.
        putenv('CAMPUSPRESENSE_MAIL_ALLOW_CLI=1');
        putenv('CAMPUSPRESENSE_SMTP_HOST=127.0.0.1');
        putenv('CAMPUSPRESENSE_SMTP_PORT=9');
        $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-admin', 'x', 0, 'admin', 1)");
        $_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}-admin", 'role' => 'admin'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/announcements.php';
        $_POST = ['action' => 'test_email', 'test_email' => "{$prefix}@example.test"];
        $testCheck = static function () use ($conn, $prefix): array {
            $row = $conn->query("SELECT details FROM admin_audit_logs WHERE action = 'campus_alert_email_test' ORDER BY id DESC LIMIT 1")->fetch_assoc();
            $raw = (string) ($row['details'] ?? '');
            $details = json_decode($raw, true) ?: [];
            return [($details['ok'] ?? null) === false && ($details['stage'] ?? '') === 'connection' && str_contains((string) ($details['to'] ?? ''), '•••') && !str_contains($raw, "{$prefix}@example.test"),
                'a failed test email is logged with the failing step and a masked address (never the full address)'];
        };
        ob_start();
        require __DIR__ . '/../admin/announcements.php';
        break;
}
