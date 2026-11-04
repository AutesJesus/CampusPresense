<?php
// Checks the Adviser (view only) staff role (includes/adviser.php): it opens the console's pages, changes and downloads
// nothing, and sees people's names, usernames and ID numbers masked. Rolled-back transaction; synthetic people only.
// Usage: php tests/adviser.php            (runs every scenario in its own process)
//        php tests/adviser.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$pages = ['dashboard', 'analytics', 'scan_history', 'occupancy', 'drill_report', 'map_manager', 'announcements', 'hotlines', 'security', 'audit', 'users', 'tickets'];
$scenarios = array_merge(array_map(static fn($page) => "opens_{$page}", $pages),
    ['locked_pages_closed', 'post_refused', 'json_post_refused', 'export_refused', 'own_settings_allowed', 'names_masked', 'masking_whole_words', 'admin_not_masked',
        'username_word_keeps_code', 'map_manager_script_intact', 'occupancy_script_intact', 'ips_hidden', 'audit_details_hidden']);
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} adviser check(s) failed.\n" : "All adviser checks passed.\n");
    exit($failed ? 1 : 0);
}
if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzadv' . bin2hex(random_bytes(3));

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn): void {
    // The page's own buffers (the adviser's masking filter among them) are flushed into the test's outer buffer, as
    // in a real request, so what is checked is what a browser would get.
    while (ob_get_level() > 1) ob_end_flush();
    while (ob_get_level() > 0) $testHtml .= (string) ob_get_clean();
    try {
        [$passed, $message] = $testCheck($testHtml);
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

// A made-up student with a scan, so pages have someone to show.
$conn->query("INSERT INTO users (username, password_hash, first_name, last_name, id_number, rfid_number, email, phone, department_course, account_role)
    VALUES ('{$prefix}stud', 'x', 'Zzalpha', 'Zzbeta', 'ZZ-77001', 'ZZRF55001', '{$prefix}@example.test', '09170007001', 'BSIT', 'student')");
$studentId = (int) $conn->insert_id;
$conn->query("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES ({$studentId}, 'ZZRF55001', 'recognized', 'entry', 'Main Gate', NOW() - INTERVAL 5 MINUTE)");
$staff = static function (string $role) use ($conn, $prefix): int {
    $conn->query("INSERT INTO admins (username, role, is_active, password_hash, must_change_password) VALUES ('{$prefix}-{$role}', '{$role}', 1, 'x', 0)");
    $id = (int) $conn->insert_id;
    $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-{$role}", 'must_change_password' => 0, 'role' => $role];
    return $id;
};
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = 'localhost';
$_GET = [];
$_POST = [];
$page = null;
// Private details of the made-up student that must never reach the adviser.
$leaks = static fn(string $html): array => array_values(array_filter(['Zzalpha Zzbeta', 'ZZ-77001', 'ZZRF55001', "{$prefix}stud", "{$prefix}@example.test", '09170007001'], static fn($secret) => str_contains($html, $secret)));

if (str_starts_with($scenario, 'opens_')) {
    $name = substr($scenario, 6);
    $staff('adviser');
    $page = "admin/{$name}.php";
    $testCheck = static fn(string $html) => [str_contains($html, '</html>') && str_contains($html, 'View only.') && !$leaks($html) && !str_contains($html, 'could not be shown in view-only mode'),
        "the adviser opens {$name}.php, sees the View only note, and no private detail leaks" . ($leaks($html) ? ' (leaked: ' . implode(', ', $leaks($html)) . ')' : '')
        . (str_contains($html, '</html>') ? '' : ' (page did not finish: ' . substr(strip_tags($html), 0, 160) . ')')];
}

switch ($scenario) {
    case 'locked_pages_closed':
        $staff('adviser');
        $checks = ['backup.manage' => admin_can('backup.manage'), 'rbac.manage' => admin_can('rbac.manage'), 'users.manage' => admin_can('users.manage'), 'scanner.use' => admin_can('scanner.use'), 'scans.export' => admin_can('scans.export')];
        $testCheck = static fn() => [!in_array(true, $checks, true) && admin_can('occupancy.view') && admin_can('map.manage'),
            'no Advanced settings, Roles & access, user management, scanner or exports; the viewing pages are open; ' . json_encode($checks)];
        break;
    case 'post_refused':
        // Sending a campus alert from the form: refused, nothing sent or saved.
        $staff('adviser');
        $before = (int) $conn->query('SELECT COUNT(*) AS n FROM admin_audit_logs')->fetch_assoc()['n'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_REFERER'] = 'http://localhost/CampusPresense_2.0/admin/announcements.php';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'send', 'title' => 'Zz test', 'message' => 'Zz test'];
        $page = 'admin/announcements.php';
        $testCheck = static function () use ($conn, $before): array {
            $after = (int) $conn->query('SELECT COUNT(*) AS n FROM admin_audit_logs')->fetch_assoc()['n'];
            return [$after === $before && str_contains($_SESSION['flash']['error'] ?? '', 'View only'), 'a form post (sending an alert) is refused with a View only message; nothing is recorded'];
        };
        break;
    case 'json_post_refused':
        // Map Manager's background save: refused with a 403 JSON reply.
        $staff('adviser');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'emergency_start'];
        $page = 'admin/map_manager.php';
        $testCheck = static fn(string $html) => [http_response_code() === 403 && (json_decode($html, true)['ok'] ?? true) === false && !safety_emergency($conn)['active'],
            'a background request (start emergency) gets 403 and changes nothing'];
        break;
    case 'export_refused':
        $staff('adviser');
        $_GET = ['export' => 'csv'];
        $_SERVER['HTTP_REFERER'] = 'http://localhost/CampusPresense_2.0/admin/scan_history.php';
        $page = 'admin/scan_history.php';
        $testCheck = static fn(string $html) => [!str_contains($html, 'ZZRF55001') && str_contains($_SESSION['flash']['error'] ?? '', 'View only'),
            'a CSV download is refused'];
        break;
    case 'own_settings_allowed':
        // Their own Settings (password, theme) is the one place a form may be sent.
        $staff('adviser');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/settings.php';
        $levels = ob_get_level();
        adviser_view_only_guard();
        $passedThrough = ob_get_level() === $levels + 1; // not stopped: the masking filter was started
        $testCheck = static fn() => [$passedThrough, 'the adviser can still change their own password and theme'];
        break;
    case 'names_masked':
        $staff('adviser');
        $masked = adviser_mask("<p>Zzalpha Zzbeta · ZZ-77001 · @{$prefix}stud · {$prefix}@example.test</p><img src=\"../uploads/profile/a.jpg\">"
            . "<script>const people = [{\"name\":\"Zzalpha Zzbeta\",\"username\":\"{$prefix}stud\",\"id\":\"ZZ-77001\"}];</script>");
        $testCheck = static fn() => [str_contains($masked, 'Z**** Z****') && !$leaks($masked) && !str_contains($masked, 'uploads/profile'),
            'names, ID numbers, usernames and emails are masked, and profile photos hidden: ' . $masked];
        break;
    case 'masking_whole_words':
        // Only whole words, and usernames only as "@username": a username inside another word is left alone.
        $conn->query("UPDATE users SET username = 'summ' WHERE id = {$studentId}");
        $staff('adviser');
        $masked = adviser_mask('<script>const summary = 1;</script> summary @summ');
        $testCheck = static fn() => [str_contains($masked, 'const summary = 1;') && str_contains($masked, ' summary ') && str_ends_with($masked, '@s***'),
            'only whole words are masked, usernames as @username (got: ' . $masked . ')'];
        break;
    case 'username_word_keeps_code':
        // A student whose username is a word in the page's code ("fence", "employee"): the code and normal text stay as
        // they are (this blanked Map Manager), the "@fence" shown on pages is still masked.
        $conn->query("UPDATE users SET username = 'fence' WHERE id = {$studentId}");
        $staff('adviser');
        $masked = adviser_mask("<p>The fence is saved. @fence</p><script>const fence = {\"type\": \"fence\"}; if (fence) draw(fence);</script>");
        $testCheck = static fn() => [str_contains($masked, 'The fence is saved.') && str_contains($masked, 'const fence = {"type": "fence"}; if (fence) draw(fence);') && str_contains($masked, '@f***'),
            'a username that is an everyday word changes neither the page\'s code nor its text (got: ' . $masked . ')'];
        break;
    case 'map_manager_script_intact':
        // Map Manager for the adviser, with a student named like its code: the page's script is the same as an Admin's.
        $conn->query("UPDATE users SET username = 'fence' WHERE id = {$studentId}");
        $staff('adviser');
        $page = 'admin/map_manager.php';
        $testCheck = static fn(string $html) => [str_contains($html, "const fenceLayer = new L.FeatureGroup()") && str_contains($html, 'function setFence(geometryOrLayer)') && !str_contains($html, 'f*** '),
            'Map Manager\'s script is unchanged for the adviser'];
        break;
    case 'occupancy_script_intact':
        // Occupancy's large script must come through whole (the masking once gave up on it and the map was blank).
        $staff('adviser');
        $page = 'admin/occupancy.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'const fence = ') && str_contains($html, 'function renderBuildings()') && !str_contains($html, 'could not be shown in view-only mode'),
            'Occupancy\'s script is whole for the adviser'];
        break;
    case 'ips_hidden':
        // IP addresses never reach the adviser (text or data); times like 10:30:00 and versions in code are left alone.
        $staff('adviser');
        $masked = adviser_mask('<p>IP 126.209.110.154 · IP 2001:db8:85a3::8a2e:370:7334 · at 10:30:00</p><script>const v = "1.2"; const ip = "203.0.113.9";</script>');
        $testCheck = static fn() => [!str_contains($masked, '126.209.110.154') && !str_contains($masked, '2001:db8') && !str_contains($masked, '203.0.113.9') && str_contains($masked, '10:30:00') && str_contains($masked, 'const v = "1.2"'),
            'IP addresses are hidden from the adviser (got: ' . $masked . ')'];
        break;
    case 'audit_details_hidden':
        // The audit log's "Details" (old and new values of a change) aren't shown to the adviser.
        $adviserId = $staff('adviser');
        admin_audit_log($conn, 'user_updated', 'user', $studentId, ['email' => ['from' => 'old-private@example.test', 'to' => 'new@example.test']]);
        $page = 'admin/audit.php';
        $testCheck = static fn(string $html) => [str_contains($html, '</html>') && !str_contains($html, 'old-private@example.test') && !preg_match('~\b\d{1,3}(?:\.\d{1,3}){3}\b~', strip_tags($html)),
            'the adviser sees the audit log without details or IP addresses'];
        break;
    case 'admin_not_masked':
        // Admins keep seeing real details.
        $staff('admin');
        $page = 'admin/scan_history.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'Zzalpha Zzbeta') && !str_contains($html, 'View only.'), 'an Admin still sees real names (no view-only filter)'];
        break;
}

if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
