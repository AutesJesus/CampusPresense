<?php
// Checks the Admin Audit page (wording, filters, paging, export) in a rolled-back transaction.
// Usage: php tests/admin_audit.php            (runs every scenario in its own process)
//        php tests/admin_audit.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['plain_language', 'legacy_record_type', 'category_filter', 'admin_filter', 'sensitive_filter', 'search_details', 'paging', 'csv_export'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} admin audit check(s) failed.\n" : "All admin audit checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
// App code nests savepoints inside this instead of committing it (see db_begin()).
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzaudit' . bin2hex(random_bytes(3));

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn): void {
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

$makeAdmin = static function (string $username, string $first) use ($conn): int {
    $hash = password_hash('unused password 123', PASSWORD_DEFAULT);
    $stmt = $conn->prepare("INSERT INTO admins (username, password_hash, must_change_password, first_name, last_name) VALUES (?, ?, 0, ?, 'Zztester')");
    $stmt->bind_param('sss', $username, $hash, $first);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$log = static function (int $adminId, string $action, string $type, ?int $id, array $details = [], string $when = 'NOW()') use ($conn): void {
    $json = json_encode($details);
    $stmt = $conn->prepare("INSERT INTO admin_audit_logs (admin_id, action, entity_type, entity_id, details, ip_address, created_at) VALUES (?, ?, ?, ?, ?, '10.0.0.9', {$when})");
    $stmt->bind_param('issis', $adminId, $action, $type, $id, $json);
    $stmt->execute();
};
$adminA = $makeAdmin("{$prefix}a", 'Zzalpha');
$adminB = $makeAdmin("{$prefix}b", 'Zzbravo');
$_SESSION['admin'] = ['id' => $adminA, 'username' => "{$prefix}a", 'must_change_password' => 0];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/audit.php';
// Every scenario narrows to the test admins' rows with a search on the unique prefix in the details.
$_GET = ['q' => $prefix];
$tag = ['tag' => $prefix];
$items = static fn(string $html): int => substr_count($html, '<li class="audit-item');

switch ($scenario) {
    case 'plain_language':
        $log($adminA, 'campus_emergency_started', 'campus_emergency', 3, $tag + ['notified' => 2, 'notify' => true]);
        $testCheck = static fn(string $html) => [str_contains($html, 'Zzalpha Zztester</strong> started emergency mode') && str_contains($html, '>Sensitive<')
            && str_contains($html, '<dt>Notified</dt><dd>2</dd>') && str_contains($html, '<dd>Yes</dd>') && str_contains($html, 'tone-danger'),
            'events read as sentences with the admin name, a sensitive tag and readable details'];
        break;
    case 'legacy_record_type':
        $log($adminA, 'security_report_status_changed', '0', 41, $tag);
        $testCheck = static fn(string $html) => [str_contains($html, 'href="security.php?report=41">Report #41</a>') && !str_contains($html, '>0 #41'),
            'old rows saved with record type "0" still name and link the record'];
        break;
    case 'category_filter':
        $log($adminA, 'admin_login', 'admin', $adminA, $tag);
        $log($adminA, 'scan_record_deleted', 'rfid_scan', 5, $tag);
        $log($adminA, 'campus_marker_added', 'campus_map_marker', 6, $tag);
        $_GET['category'] = 'scans';
        $testCheck = static fn(string $html) => [$items($html) === 1 && str_contains($html, 'deleted a scan record') && preg_match('/Sign-ins<span>1</', $html) && preg_match('/Safety &amp; map<span>1</', $html),
            'a category chip shows only its events while the other chips keep their counts'];
        break;
    case 'admin_filter':
        $log($adminA, 'admin_login', 'admin', $adminA, $tag);
        $log($adminB, 'admin_login', 'admin', $adminB, $tag);
        $_GET['admin'] = (string) $adminB;
        $testCheck = static fn(string $html) => [$items($html) === 1 && str_contains($html, 'Zzbravo Zztester</strong> signed in'), 'the admin filter shows one administrator\'s events'];
        break;
    case 'sensitive_filter':
        $log($adminA, 'admin_login', 'admin', $adminA, $tag);
        $log($adminA, 'users_exported', 'user', null, $tag);
        $_GET['sensitive'] = '1';
        $testCheck = static fn(string $html) => [$items($html) === 1 && str_contains($html, 'exported the user list'), 'the sensitive filter keeps only deletions, exports and similar'];
        break;
    case 'search_details':
        $log($adminA, 'campus_alert_sent', 'announcement', 9, $tag + ['title' => 'Zzfire drill notice']);
        $log($adminA, 'campus_alert_sent', 'announcement', 10, $tag + ['title' => 'Other']);
        $_GET['q'] = 'Zzfire drill';
        $testCheck = static fn(string $html) => [$items($html) === 1 && str_contains($html, 'Zzfire drill notice'), 'search looks inside the event details'];
        break;
    case 'paging':
        for ($i = 0; $i < 53; $i++) $log($adminA, 'admin_login', 'admin', $adminA, $tag, "NOW() - INTERVAL {$i} MINUTE");
        $_GET['page'] = '2';
        $testCheck = static fn(string $html) => [$items($html) === 3 && str_contains($html, 'Events 51–53 of 53') && str_contains($html, 'Page 2 of 2'), 'events are split into pages of 50'];
        break;
    case 'csv_export':
        $log($adminA, 'scan_history_exported', 'rfid_scan', null, $tag);
        $_GET['export'] = 'csv';
        $testCheck = static function (string $html) use ($conn, $adminA): array {
            $logged = (int) $conn->query("SELECT COUNT(*) AS c FROM admin_audit_logs WHERE admin_id = {$adminA} AND action = 'audit_log_exported'")->fetch_assoc()['c'];
            return [str_starts_with($html, 'Time,Administrator,Action') && str_contains($html, 'scan_history_exported') && $logged === 1, 'CSV export includes the filtered rows and is itself recorded'];
        };
        break;
}

ob_start();
require __DIR__ . '/../admin/audit.php';
