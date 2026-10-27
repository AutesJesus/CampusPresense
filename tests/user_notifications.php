<?php
// Checks in-app notifications end to end against synthetic records in a rolled-back transaction.
// Synthetic users have email notifications off, so no scenario sends email.
// Usage: php tests/user_notifications.php            (runs every scenario in its own process)
//        php tests/user_notifications.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['report_resolved', 'report_bulk_reopened', 'role_approved', 'flagged_scan', 'bell_shows_unread', 'user_bell_panel', 'admin_bell_panel', 'admin_bell_dismiss', 'user_bell_mark_read', 'page_filters', 'open_marks_read', 'cannot_open_others', 'mark_all_read', 'user_bell_delete', 'clear_all', 'unsafe_link_blocked', 'page_marks_seen', 'bell_marks_seen'];
$scenario = $argv[1] ?? null;

if ($scenario === null) {
    $failed = 0;
    foreach ($scenarios as $name) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($name) . ' 2>&1', $output, $code);
        $line = trim(implode(' ', $output));
        $passed = $code === 0 && str_starts_with($line, 'PASS');
        if (!$passed) $failed++;
        fwrite(STDOUT, ($passed ? '  ok   ' : '  FAIL ') . $name . ($passed ? '' : ' — ' . substr($line, 0, 400)) . "\n");
    }
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} notification check(s) failed.\n" : "All notification checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';

$testPrefix = 'zz-notetest-' . bin2hex(random_bytes(3));
$conn->begin_transaction();
// App code nests savepoints inside this instead of committing it (see db_begin()).
$GLOBALS['campus_db_outer_transaction'] = true;
$testHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
$insertAdmin = $conn->prepare('INSERT INTO admins (username, password_hash, must_change_password) VALUES (?, ?, 0)');
$testAdminName = $testPrefix . '-admin';
$insertAdmin->bind_param('ss', $testAdminName, $testHash);
$insertAdmin->execute();
$testAdminId = (int) $conn->insert_id;

$insertUser = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, receive_email_notifications, role_request_status, requested_role) VALUES (?, ?, 'Note', 'Tester', ?, '0000000000', 'Test Department', 0, 'pending', 'employee')");
$testUsers = [];
foreach (['owner', 'other'] as $name) {
    $username = $testPrefix . '-' . $name;
    $email = $username . '@example.test';
    $insertUser->bind_param('sss', $username, $testHash, $email);
    $insertUser->execute();
    $testUsers[$name] = (int) $conn->insert_id;
}
$testCard = strtoupper($testPrefix) . '-CARD';
$report = $conn->prepare("INSERT INTO security_reports (user_id, report_type, rfid_number, details, card_disabled, status) VALUES (?, 'lost_id', ?, 'Lost near the gym', 1, ?)");
$reportIds = [];
foreach (['open', 'resolved'] as $status) {
    $report->bind_param('iss', $testUsers['owner'], $testCard, $status);
    $report->execute();
    $reportIds[$status] = (int) $conn->insert_id;
}

function test_notifications_for(mysqli $conn, int $userId): array
{
    $stmt = $conn->prepare('SELECT id, category, tone, title, body, link, read_at, seen_at, opened_at FROM user_notifications WHERE user_id = ? ORDER BY id');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn): void {
    while (ob_get_level() > 0) $testHtml .= (string) ob_get_clean();
    try {
        [$passed, $message] = $testCheck();
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage()];
    }
    $lastError = error_get_last();
    if ($lastError && in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        [$passed, $message] = [false, 'Fatal: ' . $lastError['message'] . ' line ' . $lastError['line']];
    }
    $conn->rollback();
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

$asAdmin = static function () use ($testAdminId, $testAdminName): void {
    $_SESSION['admin'] = ['id' => $testAdminId, 'username' => $testAdminName, 'must_change_password' => 0];
};
$asUser = static function (string $name) use ($testUsers, $testPrefix): void {
    $_SESSION['user'] = ['id' => $testUsers[$name], 'username' => $testPrefix . '-' . $name, 'first_name' => 'Note', 'last_name' => 'Tester'];
};
$request = static function (string $script, string $method, array $data = []): void {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $script;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    $_SERVER['REQUEST_METHOD'] = $method;
    if ($method === 'POST') { $_GET = []; $_POST = $data; } else { $_GET = $data; $_POST = []; }
};
$page = null;
$owner = $testUsers['owner'];

switch ($scenario) {
    case 'report_resolved':
        $asAdmin();
        $request('admin/security.php', 'POST', ['action' => 'set_report_status', 'report_id' => (string) $reportIds['open'], 'status' => 'resolved', 'admin_note' => 'Internal note']);
        $page = 'admin/security.php';
        $testCheck = static function () use ($conn, $owner, $reportIds): array {
            $rows = test_notifications_for($conn, $owner);
            $last = end($rows) ?: [];
            return [count($rows) === 1 && $last['tone'] === 'ok' && $last['category'] === 'report' && str_contains($last['title'], 'missing ID report was resolved')
                && str_contains($last['body'], '#' . $reportIds['open']) && !str_contains($last['body'], 'Internal note') && $last['link'] === 'settings.php#missing-id-settings',
                'closing a report notifies its owner (without exposing the admin-only note)'];
        };
        break;
    case 'report_bulk_reopened':
        $asAdmin();
        $request('admin/security.php', 'POST', ['action' => 'bulk_reports', 'bulk_op' => 'reopen', 'selected_ids' => [(string) $reportIds['open'], (string) $reportIds['resolved']]]);
        $page = 'admin/security.php';
        $testCheck = static function () use ($conn, $owner): array {
            $rows = test_notifications_for($conn, $owner);
            return [count($rows) === 1 && $rows[0]['tone'] === 'warn' && str_contains($rows[0]['title'], 'reopened'), 'bulk reopen notifies only for reports that actually changed'];
        };
        break;
    case 'role_approved':
        $asAdmin();
        $request('admin/role_requests.php', 'POST', ['user_id' => (string) $owner, 'decision' => 'approve']);
        $page = 'admin/role_requests.php';
        $testCheck = static function () use ($conn, $owner): array {
            $rows = test_notifications_for($conn, $owner);
            return [count($rows) === 1 && $rows[0]['category'] === 'account' && $rows[0]['tone'] === 'ok' && str_contains($rows[0]['title'], 'approved'), 'approving a role request notifies the user'];
        };
        break;
    case 'flagged_scan':
        $asAdmin();
        $request('admin/scanner.php', 'POST', ['rfid_number' => $testCard, 'direction_mode' => 'manual', 'direction' => 'entry', 'reader_location' => 'Test Gate']);
        $page = 'admin/scanner.php';
        $testCheck = static function () use ($conn, $owner): array {
            $rows = test_notifications_for($conn, $owner);
            return [count($rows) === 1 && $rows[0]['category'] === 'security' && $rows[0]['tone'] === 'danger' && str_contains($rows[0]['body'], 'Test Gate'), 'scanning a disabled missing card notifies its owner'];
        };
        break;
    case 'bell_shows_unread':
        notify_user($conn, $owner, 'announcement', 'danger', '[EMERGENCY] Bell test alert', 'Leave the building.');
        notify_user($conn, $owner, 'report', 'ok', 'Already seen', null);
        $conn->query('UPDATE user_notifications SET read_at = NOW() WHERE user_id = ' . $owner . " AND title = 'Already seen'");
        $asUser('owner');
        // Any page other than the dashboard (which has its own Updates card) renders only the bell badge;
        // the list itself loads when the bell opens.
        $request('user/history.php', 'GET');
        $page = 'user/history.php';
        $testCheck = static fn() => [str_contains($GLOBALS['testHtml'], 'data-bell-badge>1</span>') && !str_contains($GLOBALS['testHtml'], 'Bell test alert') && str_contains($GLOBALS['testHtml'], 'data-panel-url="notification_panel.php"'), 'page shows the unread badge without loading the list'];
        break;
    case 'user_bell_panel':
        notify_user($conn, $owner, 'announcement', 'danger', '[EMERGENCY] Panel alert', 'Leave the building.');
        notify_user($conn, $owner, 'report', 'ok', 'Seen earlier', null);
        $conn->query('UPDATE user_notifications SET read_at = NOW() WHERE user_id = ' . $owner . " AND title = 'Seen earlier'");
        $asUser('owner');
        $request('user/notification_panel.php', 'GET');
        $page = 'user/notification_panel.php';
        $testCheck = static function (): array {
            $data = json_decode((string) strstr($GLOBALS['testHtml'], '{'), true) ?: [];
            $html = (string) ($data['html'] ?? '');
            return [($data['count'] ?? null) === 1 && str_contains($html, 'Panel alert') && str_contains($html, '>New</p>') && str_contains($html, '>Earlier</p>') && substr_count($html, 'data-bell-read') === 1 && substr_count($html, 'data-bell-delete') === 2, 'user panel lists new and earlier items, with mark-read only on unread ones and remove on every item'];
        };
        break;
    case 'admin_bell_panel':
        $asAdmin();
        $request('admin/notification_panel.php', 'GET');
        $page = 'admin/notification_panel.php';
        $testCheck = static function () use ($reportIds): array {
            $data = json_decode((string) strstr($GLOBALS['testHtml'], '{'), true) ?: [];
            $html = (string) ($data['html'] ?? '');
            return [isset($data['counts']['reports']) && str_contains($html, 'data-type="user_report" data-id="' . $reportIds['open'] . '"') && str_contains($html, 'reported a missing ID') && str_contains($html, 'data-bell-dismiss'), 'admin panel lists open reports with a dismiss button'];
        };
        break;
    case 'admin_bell_dismiss':
        $asAdmin();
        $before = admin_notification_counts($conn, $testAdminId)['reports'];
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $request('admin/notification_action.php', 'POST', ['action' => 'dismiss', 'notification_type' => 'user_report', 'entity_id' => (string) $reportIds['open']]);
        $page = 'admin/notification_action.php';
        $testCheck = static function () use ($before): array {
            $data = json_decode((string) strstr($GLOBALS['testHtml'], '{'), true) ?: [];
            return [($data['ok'] ?? false) === true && ($data['counts']['reports'] ?? -1) === $before - 1, 'dismissing from the bell answers with JSON and the new count'];
        };
        break;
    case 'user_bell_mark_read':
        $readId = notify_user($conn, $owner, 'report', 'ok', 'Read me', null);
        $asUser('owner');
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $request('user/notification_action.php', 'POST', ['action' => 'mark_read', 'id' => (string) $readId]);
        $page = 'user/notification_action.php';
        $testCheck = static function () use ($conn, $owner): array {
            $data = json_decode((string) strstr($GLOBALS['testHtml'], '{'), true) ?: [];
            $rows = test_notifications_for($conn, $owner);
            return [($data['ok'] ?? false) === true && ($data['count'] ?? -1) === 0 && $rows[0]['read_at'] !== null && $rows[0]['opened_at'] !== null, 'clicking a notification in the bell answers with JSON and the new unread count, and counts as opened'];
        };
        break;
    case 'page_filters':
        notify_user($conn, $owner, 'announcement', 'info', 'Filter announcement', 'Body');
        notify_user($conn, $owner, 'security', 'danger', 'Filter security', 'Body');
        $asUser('owner');
        $request('user/notifications.php', 'GET', ['filter' => 'security']);
        $page = 'user/notifications.php';
        $testCheck = static function (): array {
            // Only look at the page list; the bell dropdown always shows the latest items regardless of filter.
            $list = (string) strstr($GLOBALS['testHtml'], '<nav class="notice-filters"');
            return [str_contains($list, 'Filter security') && !str_contains($list, 'Filter announcement') && str_contains($GLOBALS['testHtml'], 'Mark all as read'), 'category filter shows only matching notifications'];
        };
        break;
    case 'open_marks_read':
        $openId = notify_user($conn, $owner, 'report', 'ok', 'Open me', 'Body', 'settings.php#missing-id-settings');
        $asUser('owner');
        $request('user/notification_open.php', 'GET', ['id' => (string) $openId]);
        $page = 'user/notification_open.php';
        $testCheck = static function () use ($conn, $owner): array {
            $rows = test_notifications_for($conn, $owner);
            return [count($rows) === 1 && $rows[0]['read_at'] !== null && $rows[0]['opened_at'] !== null && $rows[0]['seen_at'] !== null, 'opening a notification marks it as read, seen and opened'];
        };
        break;
    case 'cannot_open_others':
        $privateId = notify_user($conn, $owner, 'report', 'ok', 'Private', 'Body');
        $asUser('other');
        $request('user/notification_action.php', 'POST', ['action' => 'delete', 'id' => (string) $privateId, 'return_to' => 'notifications.php', '_csrf' => csrf_token()]);
        $page = 'user/notification_action.php';
        $testCheck = static function () use ($conn, $owner): array {
            $rows = test_notifications_for($conn, $owner);
            return [count($rows) === 1 && $rows[0]['read_at'] === null, "another user can't delete or read someone else's notification"];
        };
        break;
    case 'page_marks_seen':
        notify_user($conn, $owner, 'announcement', 'info', 'Shown on the page', 'Body');
        notify_user($conn, $testUsers['other'], 'announcement', 'info', 'Someone else', null);
        $asUser('owner');
        $request('user/notifications.php', 'GET');
        $page = 'user/notifications.php';
        $testCheck = static function () use ($conn, $owner, $testUsers): array {
            $mine = test_notifications_for($conn, $owner);
            $theirs = test_notifications_for($conn, $testUsers['other']);
            return [$mine[0]['seen_at'] !== null && $mine[0]['opened_at'] === null && $mine[0]['read_at'] === null && $theirs[0]['seen_at'] === null,
                'opening the Notifications page counts its alerts as seen (not opened or read), only for the signed-in user'];
        };
        break;
    case 'bell_marks_seen':
        notify_user($conn, $owner, 'announcement', 'info', 'In the bell', null);
        $asUser('owner');
        $request('user/notification_panel.php', 'GET');
        $page = 'user/notification_panel.php';
        $testCheck = static function () use ($conn, $owner): array {
            $rows = test_notifications_for($conn, $owner);
            return [$rows[0]['seen_at'] !== null && $rows[0]['opened_at'] === null, 'opening the bell counts what it shows as seen'];
        };
        break;
    case 'mark_all_read':
        notify_user($conn, $owner, 'announcement', 'info', 'One', null);
        notify_user($conn, $owner, 'announcement', 'info', 'Two', null);
        notify_user($conn, $testUsers['other'], 'announcement', 'info', 'Other person', null);
        $asUser('owner');
        $request('user/notification_action.php', 'POST', ['action' => 'mark_all_read', 'return_to' => 'notifications.php']);
        $page = 'user/notification_action.php';
        $testCheck = static function () use ($conn, $owner, $testUsers): array {
            $mine = test_notifications_for($conn, $owner);
            $theirs = test_notifications_for($conn, $testUsers['other']);
            return [count(array_filter($mine, static fn($r) => $r['read_at'] === null)) === 0 && $theirs[0]['read_at'] === null && !array_filter($mine, static fn($r) => $r['seen_at'] !== null || $r['opened_at'] !== null),
                'mark all as read only affects the signed-in user, and counts as neither seen nor opened for Analytics'];
        };
        break;
    case 'user_bell_delete':
        $removeId = notify_user($conn, $owner, 'report', 'ok', 'Remove me', null);
        notify_user($conn, $owner, 'report', 'ok', 'Keep me', null);
        $asUser('owner');
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $request('user/notification_action.php', 'POST', ['action' => 'delete', 'id' => (string) $removeId]);
        $page = 'user/notification_action.php';
        $testCheck = static function () use ($conn, $owner): array {
            $data = json_decode((string) strstr($GLOBALS['testHtml'], '{'), true) ?: [];
            $titles = array_column(test_notifications_for($conn, $owner), 'title');
            return [($data['ok'] ?? false) === true && ($data['count'] ?? -1) === 1 && $titles === ['Keep me'], 'the X in the bell removes just that notification and returns the new unread count'];
        };
        break;
    case 'clear_all':
        notify_user($conn, $owner, 'announcement', 'info', 'One', null);
        notify_user($conn, $owner, 'report', 'ok', 'Two', null);
        $conn->query('UPDATE user_notifications SET read_at = NOW() WHERE user_id = ' . $owner . " AND title = 'Two'");
        notify_user($conn, $testUsers['other'], 'announcement', 'info', 'Other person', null);
        $asUser('owner');
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $request('user/notification_action.php', 'POST', ['action' => 'clear_all']);
        $page = 'user/notification_action.php';
        $testCheck = static function () use ($conn, $owner, $testUsers): array {
            $data = json_decode((string) strstr($GLOBALS['testHtml'], '{'), true) ?: [];
            return [($data['count'] ?? -1) === 0 && test_notifications_for($conn, $owner) === [] && count(test_notifications_for($conn, $testUsers['other'])) === 1, 'Clear all removes read and unread notifications for the signed-in user only'];
        };
        break;
    case 'unsafe_link_blocked':
        $checks = [
            notification_safe_link('settings.php#missing-id-settings', 5) === 'settings.php#missing-id-settings',
            notification_safe_link('history.php', 5) === 'history.php',
            notification_safe_link('https://evil.example/phish', 5) === 'notifications.php#notification-5',
            notification_safe_link('//evil.example', 5) === 'notifications.php#notification-5',
            notification_safe_link('../admin/users.php', 5) === 'notifications.php#notification-5',
            notification_safe_link(null, 7) === 'notifications.php#notification-7',
        ];
        $testCheck = static fn() => [!in_array(false, $checks, true), 'notification links can only point to user portal pages'];
        break;
}

if ($page !== null) {
    ob_start();
    require __DIR__ . '/../' . $page;
}
