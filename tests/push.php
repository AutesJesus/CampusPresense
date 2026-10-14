<?php
// Checks push notifications to the phone app: linking app installs to accounts, the push opt-out (emergencies
// still come through), alerts and account notifications as pushes, and forgetting dead tokens.
// Rolled-back transaction; command-line runs never send real pushes (they go to an outbox).
// Usage: php tests/push.php            (runs every scenario in its own process)
//        php tests/push.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['register_moves_between_accounts', 'bad_tokens_are_refused', 'installs_per_account_are_capped', 'message_shape', 'opted_out_only_get_emergencies',
    'alert_form_push_channel', 'notify_user_pushes', 'dead_tokens_are_forgotten', 'register_endpoint', 'logout_unlinks_phone', 'settings_saves_push_switch',
    'alert_pushes_carry_receipt', 'receipts_are_counted_once', 'forged_receipts_are_refused', 'analytics_shows_push_speed'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} push check(s) failed.\n" : "All push checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/campus_alerts.php';

$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzpush' . bin2hex(random_bytes(3));
// Only this test's people are in the audience.
$conn->query("UPDATE users SET is_banned = 1 WHERE username NOT LIKE 'zzpush%'");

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

$makeUser = static function (string $suffix) use ($conn, $prefix): int {
    $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES (?, 'x', 'Zz', 'Push', ?, '', 'Test')");
    $username = $prefix . $suffix;
    $email = $username . '@example.test';
    $stmt->bind_param('ss', $username, $email);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$token = static fn(string $name): string => 'zzTok_' . $name . str_repeat('x', 40);
$owner = static fn(string $tok): ?int => ($row = $conn->query("SELECT user_id FROM user_push_tokens WHERE token_hash = '" . hash('sha256', $tok) . "'")->fetch_assoc()) ? (int) $row['user_id'] : null;
$pushed = static fn(): array => array_column($GLOBALS['campus_push_outbox'] ?? [], 'token');
$makeAdmin = static function () use ($conn, $prefix): int {
    $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-admin', 'x', 0, 'admin', 1)");
    return (int) $conn->insert_id;
};

switch ($scenario) {
    case 'register_moves_between_accounts':
        $a = $makeUser('a');
        $b = $makeUser('b');
        campus_push_register($conn, $a, $token('phone'));
        $first = $owner($token('phone'));
        campus_push_register($conn, $b, $token('phone'));
        $rows = (int) $conn->query("SELECT COUNT(*) FROM user_push_tokens WHERE token_hash = '" . hash('sha256', $token('phone')) . "'")->fetch_row()[0];
        $testCheck = static fn() => [$first === $a && $owner($token('phone')) === $b && $rows === 1, 'a phone belongs to whoever signed in on it last (one row, moved between accounts)'];
        break;
    case 'bad_tokens_are_refused':
        $a = $makeUser('a');
        $results = [campus_push_register($conn, $a, 'short'), campus_push_register($conn, $a, str_repeat('x', 30) . '<script>'), campus_push_register($conn, 0, $token('ok'))];
        $testCheck = static fn() => [$results === [false, false, false] && $owner($token('ok')) === null, 'tokens that are too short, contain odd characters, or have no account are refused'];
        break;
    case 'installs_per_account_are_capped':
        $a = $makeUser('a');
        for ($i = 0; $i < CAMPUS_PUSH_TOKENS_PER_USER + 3; $i++) {
            campus_push_register($conn, $a, $token('p' . $i));
            $conn->query("UPDATE user_push_tokens SET last_seen = NOW() - INTERVAL " . (100 - $i) . " MINUTE WHERE token_hash = '" . hash('sha256', $token('p' . $i)) . "'");
        }
        $count = (int) $conn->query("SELECT COUNT(*) FROM user_push_tokens WHERE user_id = {$a}")->fetch_row()[0];
        $testCheck = static fn() => [$count === CAMPUS_PUSH_TOKENS_PER_USER && $owner($token('p0')) === null && $owner($token('p' . (CAMPUS_PUSH_TOKENS_PER_USER + 2))) === $a,
            'an account keeps only its newest ' . CAMPUS_PUSH_TOKENS_PER_USER . ' app installs'];
        break;
    case 'message_shape':
        $emergency = campus_push_message($token('a'), '[EMERGENCY] Evacuate', "Leave\n\nnow.", 'notifications.php', 'danger')['message'];
        $normal = campus_push_message($token('a'), 'Classes resume', 'Back tomorrow.', 'settings.php#missing-id-settings', 'info')['message'];
        $testCheck = static fn() => [$emergency['data']['channel'] === 'campus_emergency' && $emergency['android']['priority'] === 'high'
            && $emergency['data']['body'] === 'Leave now.' && !isset($emergency['notification']) && $normal['data']['channel'] === 'campus_alerts'
            && $normal['data']['link'] === 'settings.php#missing-id-settings' && $normal['token'] === $token('a'),
            'data messages (the app shows them): emergencies use the urgent channel; they carry the page to open and a one-line body'];
        break;
    case 'opted_out_only_get_emergencies':
        $a = $makeUser('a');
        $b = $makeUser('b');
        $makeUser('c'); // no app: in-app only
        campus_push_register($conn, $a, $token('a'));
        campus_push_register($conn, $b, $token('b'));
        $conn->query("UPDATE users SET receive_push_notifications = 0 WHERE id = {$b}");
        $adminId = $makeAdmin();
        $first = alert_deliver($conn, $adminId, 'announcement', 'all', 'all', 'Classes resume', 'Back tomorrow.', null, null, 'campus_send_push_many');
        $announcementPushes = $pushed();
        $GLOBALS['campus_push_outbox'] = [];
        alert_deliver($conn, $adminId, 'emergency', 'all', 'all', 'Evacuate', 'Leave now.', null, null, 'campus_send_push_many');
        $emergencyPushes = $pushed();
        sort($emergencyPushes);
        $row = $conn->query("SELECT push_count, push_sent, push_ms FROM campus_announcements WHERE id = {$first['id']}")->fetch_assoc();
        $cells = alert_audience_counts($conn);
        $expected = [$token('a'), $token('b')];
        sort($expected);
        $testCheck = static fn() => [$announcementPushes === [$token('a')] && $emergencyPushes === $expected && (int) $row['push_count'] === 1 && (int) $row['push_sent'] === 1 && $row['push_ms'] !== null
            && $first['app'] === 3 && alert_count_for($cells, 'all', 'all', 'push') === 1 && alert_count_for($cells, 'all', 'all', 'push_all') === 2,
            'people who turned push off get no announcement pushes, but emergencies still reach them; counts and timing are saved'];
        break;
    case 'alert_form_push_channel':
        $a = $makeUser('a');
        campus_push_register($conn, $a, $token('a'));
        $_SESSION['admin'] = ['id' => $makeAdmin(), 'username' => "{$prefix}-admin", 'role' => 'admin'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/announcements.php';
        $_POST = ['_csrf' => csrf_token(), 'alert_type' => 'announcement', 'recipient_role' => 'all', 'location_scope' => 'all', 'title' => 'Library hours', 'message' => 'Open till 9.', 'channels' => ['push']];
        $testCheck = static fn() => [campus_push_ready() ? ($pushed() === [$token('a')] && str_contains($_SESSION['flash']['ok'] ?? '', 'Pushed to 1 of 1 phone'))
            : ($pushed() === [] && str_contains($_SESSION['flash']['ok'] ?? '', 'delivered in the app')),
            'ticking Push on Campus Alerts pushes to the audience\'s phones and says how many (nothing when push is not set up)'];
        ob_start();
        require __DIR__ . '/../admin/announcements.php';
        break;
    case 'notify_user_pushes':
        $a = $makeUser('a');
        $b = $makeUser('b');
        campus_push_register($conn, $a, $token('a'));
        campus_push_register($conn, $b, $token('b'));
        $conn->query("UPDATE users SET receive_push_notifications = 0 WHERE id = {$b}");
        notify_user($conn, $a, 'report', 'ok', 'Your report was resolved', 'All done.', 'settings.php#missing-id-settings');
        notify_user($conn, $b, 'report', 'ok', 'Your report was resolved', 'All done.', 'settings.php');
        notify_user($conn, $a, 'account', 'info', 'Odd link', null, 'https://evil.example/');
        $outbox = $GLOBALS['campus_push_outbox'] ?? [];
        $testCheck = static fn() => [count($outbox) === 2 && $outbox[0]['token'] === $token('a') && $outbox[0]['data']['link'] === 'settings.php#missing-id-settings'
            && str_starts_with($outbox[1]['data']['link'], 'notifications.php#notification-'),
            'account notifications also push (not to people who turned push off), and links outside the portal are replaced'];
        break;
    case 'dead_tokens_are_forgotten':
        $a = $makeUser('a');
        campus_push_register($conn, $a, $token('alive'));
        campus_push_register($conn, $a, $token('gone'));
        $sender = static fn(array $tokens): array => ['tokens' => count($tokens), 'accepted' => count($tokens) - 1, 'failed' => 1, 'gone' => [$token('gone')]];
        $result = alert_deliver($conn, $makeAdmin(), 'announcement', 'all', 'all', 'Hi', 'Hello.', null, null, $sender);
        $testCheck = static fn() => [$owner($token('gone')) === null && $owner($token('alive')) === $a && $result['push'] === 2 && $result['push_failed'] === 1,
            'tokens Firebase says are gone (app uninstalled) are deleted; the failure is counted'];
        break;
    case 'register_endpoint':
        $a = $makeUser('a');
        $_SESSION['user'] = ['id' => $a, 'username' => $prefix . 'a'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['_csrf' => csrf_token(), 'token' => $token('a')];
        $testCheck = static fn() => [$owner($token('a')) === $a && ($_SESSION['push_token'] ?? '') === $token('a'), 'the app links its token to the signed-in account and the session remembers it'];
        ob_start();
        require __DIR__ . '/../user/push_register.php';
        break;
    case 'logout_unlinks_phone':
        $a = $makeUser('a');
        campus_push_register($conn, $a, $token('a'));
        campus_push_register($conn, $a, $token('other'));
        $_SESSION['user'] = ['id' => $a, 'username' => $prefix . 'a'];
        $_SESSION['push_token'] = $token('a');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['_csrf' => csrf_token()];
        $testCheck = static fn() => [$owner($token('a')) === null && $owner($token('other')) === $a, 'signing out stops pushes to this phone only'];
        ob_start();
        require __DIR__ . '/../logout.php';
        break;
    case 'settings_saves_push_switch':
        $a = $makeUser('a');
        $_SESSION['user'] = ['id' => $a, 'username' => $prefix . 'a'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/user/settings.php';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'save_notifications', 'receive_sms_notifications' => '1'];
        $testCheck = static fn() => [(int) $conn->query("SELECT receive_push_notifications FROM users WHERE id = {$a}")->fetch_row()[0] === 0
            && (int) $conn->query("SELECT receive_sms_notifications FROM users WHERE id = {$a}")->fetch_row()[0] === 1,
            'turning the Push notifications switch off in Settings is saved'];
        ob_start();
        require __DIR__ . '/../user/settings.php';
        break;
    case 'alert_pushes_carry_receipt':
        $a = $makeUser('a');
        campus_push_register($conn, $a, $token('a'));
        $result = alert_deliver($conn, $makeAdmin(), 'announcement', 'all', 'all', 'Hi', 'Hello.', null, null, 'campus_send_push_many');
        $data = $GLOBALS['campus_push_outbox'][0]['data'] ?? [];
        $testCheck = static fn() => [(int) ($data['aid'] ?? 0) === $result['id'] && campus_push_receipt_sig((int) $data['aid'], (int) $data['sent']) === ($data['sig'] ?? '') && is_string($data['sent']),
            'alert pushes carry the alert id, send time and a signature (all strings, as Firebase requires)'];
        break;
    case 'receipts_are_counted_once':
        $a = $makeUser('a');
        campus_push_register($conn, $a, $token('a'));
        $result = alert_deliver($conn, $makeAdmin(), 'announcement', 'all', 'all', 'Hi', 'Hello.', null, null, 'campus_send_push_many');
        $data = $GLOBALS['campus_push_outbox'][0]['data'];
        usleep(50000);
        $first = campus_push_receipt($conn, (int) $data['aid'], (int) $data['sent'], $data['sig'], $token('a'));
        $again = campus_push_receipt($conn, (int) $data['aid'], (int) $data['sent'], $data['sig'], $token('a'));
        $rows = $conn->query("SELECT COUNT(*) AS n, MIN(delay_ms) AS delay FROM push_receipts WHERE announcement_id = {$result['id']}")->fetch_assoc();
        $testCheck = static fn() => [$first && $again && (int) $rows['n'] === 1 && (int) $rows['delay'] >= 40, 'a phone\'s receipt is counted once per alert, with the delay since sending'];
        break;
    case 'forged_receipts_are_refused':
        $a = $makeUser('a');
        campus_push_register($conn, $a, $token('a'));
        $result = alert_deliver($conn, $makeAdmin(), 'announcement', 'all', 'all', 'Hi', 'Hello.', null, null, 'campus_send_push_many');
        $data = $GLOBALS['campus_push_outbox'][0]['data'];
        $results = [
            campus_push_receipt($conn, (int) $data['aid'], (int) $data['sent'], str_repeat('0', 32), $token('a')),
            campus_push_receipt($conn, (int) $data['aid'], (int) $data['sent'] - 1000, $data['sig'], $token('a')),
            campus_push_receipt($conn, (int) $data['aid'] + 1, (int) $data['sent'], $data['sig'], $token('a')),
            campus_push_receipt($conn, (int) $data['aid'], (int) $data['sent'], $data['sig'], 'bad'),
        ];
        $rows = (int) $conn->query("SELECT COUNT(*) FROM push_receipts WHERE announcement_id = {$result['id']}")->fetch_row()[0];
        $testCheck = static fn() => [$results === [false, false, false, false] && $rows === 0, 'receipts with a wrong signature, changed time, other alert or bad token are refused'];
        break;
    case 'analytics_shows_push_speed':
        $a = $makeUser('a');
        $b = $makeUser('b');
        campus_push_register($conn, $a, $token('a'));
        campus_push_register($conn, $b, $token('b'));
        alert_deliver($conn, $makeAdmin(), 'announcement', 'all', 'all', 'Hi', 'Hello.', null, null, 'campus_send_push_many');
        $data = $GLOBALS['campus_push_outbox'][0]['data'];
        campus_push_receipt($conn, (int) $data['aid'], (int) $data['sent'], $data['sig'], $token('a'));
        $delivery = analytics_delivery($conn, date('Y-m-d 00:00:00'), date('Y-m-d 00:00:00', strtotime('+1 day')));
        $testCheck = static fn() => [$delivery['totals']['pushes'] === 2 && $delivery['totals']['pushSent'] === 2 && $delivery['totals']['pushReached'] === 1
            && $delivery['speed']['push']['alerts'] === 1 && $delivery['speed']['pushReach']['alerts'] === 1 && $delivery['coverage']['push'] === 2,
            'Analytics counts pushes sent, phones that confirmed, the timings, and how many people have the app with push on'];
        break;
}
