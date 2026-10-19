<?php
// Checks concerns (tickets): a user sends one to an office, only that office's staff (and Admins) can see and answer
// it, staff replies and resolving notify the user, and the bell and sidebar count only the staff member's office.
// Rolled-back transaction; command-line runs never send real email or push.
// Usage: php tests/tickets.php            (runs every scenario in its own process)
//        php tests/tickets.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['user_sends_concern', 'bad_category_refused', 'hourly_limit', 'security_sees_only_security', 'admin_sees_every_office',
    'other_office_cannot_reply', 'staff_reply_notifies_user', 'resolving_notifies_user', 'user_cannot_reply_to_others', 'user_cannot_reply_when_resolved', 'bell_counts_own_office'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} ticket check(s) failed.\n" : "All ticket checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zztk' . bin2hex(random_bytes(3));

$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, $conn): void {
    while (ob_get_level() > 0) $GLOBALS['zz_out'] = ($GLOBALS['zz_out'] ?? '') . (string) ob_get_clean();
    try {
        [$passed, $message] = $testCheck();
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage() . ' line ' . $error->getLine()];
    }
    $conn->rollback();
    if (!$passed) $message .= ' | flash: ' . json_encode($_SESSION['flash'] ?? null) . ' | out: ' . substr(trim(strip_tags($GLOBALS['zz_out'] ?? '')), 0, 200);
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

$makeUser = static function (string $suffix = 'u') use ($conn, $prefix): int {
    $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, middle_name, email, phone, department_course) VALUES (?, 'x', 'Zz', 'Ticket', 'T', ?, '09170000000', 'BS Testing')");
    $username = $prefix . $suffix;
    $email = "{$prefix}{$suffix}@example.test";
    $stmt->bind_param('ss', $username, $email);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$makeStaff = static function (string $role) use ($conn, $prefix): int {
    $stmt = $conn->prepare("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES (?, 'x', 0, ?, 1)");
    $username = "{$prefix}-{$role}";
    $stmt->bind_param('ss', $username, $role);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$signInStaff = static function (int $id, string $role) use ($prefix): void { $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-{$role}", 'role' => $role]; };
$ticketFor = static function (int $userId, string $team) use ($conn): int {
    [$id] = ticket_create($conn, $userId, $team, array_key_first(TICKET_CATEGORIES[$team]), 'Test subject', 'A test concern with enough words.');
    return (int) $id;
};
$repliesOf = static fn(int $ticketId): int => (int) $conn->query("SELECT COUNT(*) FROM support_ticket_replies WHERE ticket_id = {$ticketId}")->fetch_row()[0];
$page = null;

switch ($scenario) {
    case 'user_sends_concern':
        $uid = $makeUser();
        $_SESSION['user'] = ['id' => $uid, 'username' => $prefix . 'u'];
        $_POST = ['_csrf' => csrf_token(), 'action' => 'create', 'team' => 'drrm', 'category' => 'hazard', 'subject' => 'Flooded walkway', 'message' => 'The walkway near the gym is flooded and slippery.'];
        $testCheck = static function () use ($conn, $uid): array {
            $row = $conn->query("SELECT team, category, status FROM support_tickets WHERE user_id = {$uid}")->fetch_assoc();
            return [$row && $row['team'] === 'drrm' && $row['category'] === 'hazard' && $row['status'] === 'open' && str_contains($_SESSION['flash']['ok'] ?? '', 'DRRM'), 'a user sends a concern to the office they choose'];
        };
        $page = 'user/tickets.php';
        break;
    case 'bad_category_refused':
        $uid = $makeUser();
        [$id, $problem] = ticket_create($conn, $uid, 'security', 'hazard', 'Wrong category', 'This category belongs to DRRM, not Security.');
        $testCheck = static fn() => [$id === null && str_contains((string) $problem, 'about'), 'a category from another office is refused'];
        break;
    case 'hourly_limit':
        $uid = $makeUser();
        for ($i = 0; $i < TICKET_HOURLY_LIMIT; $i++) $ticketFor($uid, 'admin');
        [$id, $problem] = ticket_create($conn, $uid, 'admin', 'other', 'One too many', 'Sending another concern in the same hour.');
        $testCheck = static fn() => [$id === null && str_contains((string) $problem, 'last hour'), 'after ' . TICKET_HOURLY_LIMIT . ' concerns in an hour, more are refused'];
        break;
    case 'security_sees_only_security':
        $signInStaff($makeStaff('security'), 'security');
        $testCheck = static fn() => [ticket_teams_for_staff() === ['security'], 'Security staff only have the Security inbox'];
        break;
    case 'admin_sees_every_office':
        $signInStaff($makeStaff('admin'), 'admin');
        $testCheck = static fn() => [ticket_teams_for_staff() === array_keys(TICKET_TEAMS) && ticket_home_team() === 'admin', 'Admins can open every office\'s inbox (their own is Admin)'];
        break;
    case 'other_office_cannot_reply':
        $ticket = $ticketFor($makeUser(), 'admin');
        $signInStaff($makeStaff('drrm'), 'drrm');
        $_POST = ['_csrf' => csrf_token(), 'action' => 'reply', 'ticket_id' => $ticket, 'body' => 'Should not be allowed.'];
        $testCheck = static fn() => [$repliesOf($ticket) === 0 && str_contains($_SESSION['flash']['error'] ?? '', 'isn\'t in your inbox'), 'DRRM staff can\'t answer a ticket sent to Admin'];
        $page = 'admin/tickets.php';
        break;
    case 'staff_reply_notifies_user':
        $uid = $makeUser();
        $ticket = $ticketFor($uid, 'security');
        $signInStaff($makeStaff('security'), 'security');
        $_POST = ['_csrf' => csrf_token(), 'action' => 'reply', 'ticket_id' => $ticket, 'body' => 'We are checking the CCTV now.', 'status' => 'in_progress'];
        $testCheck = static function () use ($conn, $uid, $ticket, $repliesOf): array {
            $note = $conn->query("SELECT link, title FROM user_notifications WHERE user_id = {$uid} ORDER BY id DESC LIMIT 1")->fetch_assoc();
            $row = $conn->query("SELECT status, user_unread FROM support_tickets WHERE id = {$ticket}")->fetch_assoc();
            return [$repliesOf($ticket) === 1 && $note && $note['link'] === "tickets.php#ticket-{$ticket}" && str_contains($note['title'], 'Security') && $row['status'] === 'in_progress' && (int) $row['user_unread'] === 1,
                'a staff reply is saved, moves the ticket to In progress and notifies the sender with a link to it'];
        };
        $page = 'admin/tickets.php';
        break;
    case 'resolving_notifies_user':
        $uid = $makeUser();
        $ticket = $ticketFor($uid, 'drrm');
        $signInStaff($makeStaff('drrm'), 'drrm');
        $_POST = ['_csrf' => csrf_token(), 'action' => 'status', 'ticket_id' => $ticket, 'status' => 'resolved'];
        $testCheck = static fn() => [$conn->query("SELECT status FROM support_tickets WHERE id = {$ticket}")->fetch_row()[0] === 'resolved'
            && (int) $conn->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = {$uid} AND title LIKE '%resolved%'")->fetch_row()[0] === 1, 'resolving a ticket tells the sender'];
        $page = 'admin/tickets.php';
        break;
    case 'user_cannot_reply_to_others':
        $ticket = $ticketFor($makeUser('a'), 'admin');
        $other = $makeUser('b');
        $_SESSION['user'] = ['id' => $other, 'username' => $prefix . 'b'];
        $_POST = ['_csrf' => csrf_token(), 'action' => 'reply', 'ticket_id' => $ticket, 'body' => 'Not my ticket.'];
        $testCheck = static fn() => [$repliesOf($ticket) === 0, 'a user can\'t add messages to someone else\'s concern'];
        $page = 'user/tickets.php';
        break;
    case 'user_cannot_reply_when_resolved':
        $uid = $makeUser();
        $ticket = $ticketFor($uid, 'admin');
        $conn->query("UPDATE support_tickets SET status = 'resolved' WHERE id = {$ticket}");
        $problem = ticket_reply($conn, ticket_find($conn, $ticket), 'user', $uid, 'One more thing');
        $testCheck = static fn() => [$problem !== null && $repliesOf($ticket) === 0, 'a resolved concern takes no more messages from the user'];
        break;
    case 'bell_counts_own_office':
        $uid = $makeUser();
        $mine = $ticketFor($uid, 'security');
        $ticketFor($uid, 'drrm');
        $staffId = $makeStaff('security');
        $signInStaff($staffId, 'security');
        $testCheck = static function () use ($conn, $staffId, $mine): array {
            $counts = admin_notification_counts($conn, $staffId);
            $items = array_values(array_filter(admin_notification_items($conn, $staffId), static fn($i) => $i['type'] === 'support_ticket'));
            return [$counts['tickets'] === 1 && count($items) === 1 && $items[0]['id'] === $mine && ticket_waiting_count($conn) === 1, 'the bell and sidebar count only new concerns for the staff member\'s own office'];
        };
        break;
}
if ($page !== null) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    ob_start();
    require __DIR__ . '/../' . $page;
}
