<?php
// Checks the Test checklist (admin/checklist.php, includes/test_checklist.php): the page opens only after
// unlocking Advanced database settings and only for staff with the Admin permission; manual records save (cleaned,
// unknown items refused, result changes audited) without a fresh unlock; the database tab measures known synthetic
// taps correctly and writes findings; scenarios that need people are marked "Needs manual input".
// Rolled-back transaction.
// Usage: php tests/test_checklist.php            (runs every scenario in its own process)
//        php tests/test_checklist.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['page_needs_unlock', 'manual_tab_opens', 'save_and_audit', 'save_refuses_unknown_item', 'security_staff_refused', 'database_measures_known_taps', 'database_tab_renders', 'section_has_own_period', 'records_need_unlock', 'records_behind_a_number', 'every_number_has_its_records', 'button_in_advanced_settings'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} test checklist check(s) failed.\n" : "All test checklist checks passed.\n");
    exit($failed ? 1 : 0);
}
if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/test_checklist.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zztc' . bin2hex(random_bytes(3));

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn): void {
    while (ob_get_level() > 0) $testHtml .= (string) ob_get_clean();
    try {
        [$passed, $message] = $testCheck($testHtml);
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage() . ' line ' . $error->getLine()];
    }
    $lastError = error_get_last();
    if ($lastError && in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        [$passed, $message] = [false, 'Fatal: ' . $lastError['message'] . ' line ' . $lastError['line']];
    }
    $conn->rollback();
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . ($passed ? '' : ' — page: ' . substr(trim(strip_tags($testHtml)), 0, 200)) . "\n");
    exit($passed ? 0 : 1);
});

$signInStaff = static function (string $role) use ($conn, $prefix): int {
    $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-{$role}', 'x', 0, '{$role}', 1)");
    $id = (int) $conn->insert_id;
    $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-{$role}", 'role' => $role];
    return $id;
};
$unlock = static function (int $adminId): void { $_SESSION['data_reset_unlock'] = ['admin' => $adminId, 'until' => time() + 300]; };
$post = static function (array $fields): void { $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $fields + ['_csrf' => csrf_token()]; };
$json = static fn(string $html): array => json_decode($html, true) ?: [];
$page = 'admin/checklist.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/checklist.php';
$_GET = [];
$_POST = [];

switch ($scenario) {
    case 'page_needs_unlock':
        $signInStaff('admin');
        $testCheck = static fn(string $html) => [!str_contains($html, 'data-tc-item') && str_contains($_SESSION['flash']['error'] ?? '', 'Unlock Advanced database settings'),
            'the test checklist stays shut until Advanced database settings are unlocked'];
        break;
    case 'manual_tab_opens':
        $unlock($signInStaff('admin'));
        $testCheck = static fn(string $html) => [substr_count($html, 'class="tc-row is-') === 115 && str_contains($html, 'RFID-01') && str_contains($html, 'PERF-10')
            && str_contains($html, 'Needs manual input') && str_contains($html, 'From the database') && substr_count($html, 'class="tc-verdict"') === 115 && str_contains($html, 'How to test') && str_contains($html, 'data-tc-item="meta"'),
            'unlocked, the manual tab lists all 115 scenarios, each marked by where its evidence comes from'];
        break;
    case 'save_and_audit':
        $adminId = $signInStaff('admin');
        $post(['action' => 'save', 'item' => 'RFID-01', 'data' => json_encode(['done' => true, 'result' => 'pass', 'actual' => 'Recognized entry, 12 ms', 'evidence' => 'RFID-01-R1', 'date' => '2026-11-10', 'extra' => 'x'])]);
        $testCheck = static function (string $html) use ($json, $conn, $adminId): array {
            $saved = test_checklist_load($conn)['RFID-01'] ?? [];
            $audit = (int) $conn->query("SELECT COUNT(*) FROM admin_audit_logs WHERE admin_id = {$adminId} AND action = 'test_checklist_saved'")->fetch_row()[0];
            return [($json($html)['ok'] ?? false) && $saved['done'] === true && $saved['result'] === 'pass' && $saved['evidence'] === 'RFID-01-R1' && $saved['date'] === '2026-11-10' && !isset($saved['extra']) && $audit === 1,
                'a record saves without a fresh unlock (cleaned of unknown fields) and its result is in the audit log'];
        };
        break;
    case 'save_refuses_unknown_item':
        $signInStaff('admin');
        $post(['action' => 'save', 'item' => 'NOPE-99', 'data' => json_encode(['done' => true])]);
        $testCheck = static fn(string $html) => [http_response_code() === 422 && !isset(test_checklist_load($conn)['NOPE-99']), 'an unknown checklist item is refused'];
        break;
    case 'security_staff_refused':
        $signInStaff('security');
        $post(['action' => 'save', 'item' => 'RFID-01', 'data' => json_encode(['done' => true])]);
        $testCheck = static fn(string $html) => [http_response_code() === 403 && !isset(test_checklist_load($conn)['RFID-01']), 'staff without the Admin permission cannot save checklist records'];
        break;
    case 'database_measures_known_taps':
        // A known synthetic ledger far in the past: 2 entries, 1 exit, 1 unknown, 1 flagged, one offline tap synced 10 minutes later.
        $page = null;
        $day = '2001-02-03';
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$prefix}', 'x', 'Zz', 'Ledger', '{$prefix}@example.test', '', 'Test')");
        $user = (int) $conn->insert_id;
        foreach ([['07:00:00', $user, 'recognized', 'entry', null, null], ['12:00:00', $user, 'recognized', 'exit', null, null], ['13:00:00', $user, 'recognized', 'entry', '13:10:00', 'aaaaaaaa-0000-4000-8000-000000000001'], ['09:00:00', null, 'unrecognized', null, null, null], ['10:00:00', null, 'flagged', null, null, null]] as [$time, $who, $result, $direction, $synced, $uuid]) {
            $at = "{$day} {$time}"; $syncedAt = $synced ? "{$day} {$synced}" : null; $card = $who ? "{$prefix}A" : "{$prefix}B";
            $stmt = $conn->prepare("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at, synced_at, client_uuid, processing_duration_ms) VALUES (?, ?, ?, ?, 'Main Gate', ?, ?, ?, 20)");
            $stmt->bind_param('issssss', $who, $card, $result, $direction, $at, $syncedAt, $uuid);
            $stmt->execute();
        }
        $measured = test_checklist_measure($conn, $day, $day);
        $metric = static function (string $section, string $label) use ($measured): string {
            foreach ($measured[$section]['metrics'] as [$name, $value]) if ($name === $label) return (string) $value;
            return 'missing';
        };
        $testCheck = static fn() => [$metric('RFID', 'Gate card taps stored') === '5' && $metric('RFID', 'Recognized entries · exits') === '2 · 1'
            && $metric('RFID', 'Flagged taps (missing or blocked cards)') === '1' && $metric('OFF', 'Taps saved offline and synced later') === '1'
            && $metric('OFF', 'Extra rows for the same tap ID (should be 0)') === '0' && str_contains($metric('OFF', 'Time between tap and sync: median · longest'), '10 min')
            && str_contains($measured['RFID']['finding'], '5 gate card taps') && str_contains($measured['RFID']['finding'], '2 recognized entries')
            && str_contains($measured['overall'], 'Feb 3, 2001') && !str_contains($measured['RFID']['finding'], 'Ledger'),
            'the database tab counts a known ledger exactly, keeps the offline tap time, and writes findings with counts but no names'];
        break;
    case 'database_tab_renders':
        $unlock($signInStaff('admin'));
        $_GET = ['tab' => 'database', 'from' => date('Y-m-d', strtotime('-6 days')), 'to' => date('Y-m-d')];
        $testCheck = static fn(string $html) => [str_contains($html, 'Overall findings') && substr_count($html, 'class="card tc-db-section"') === 12 && substr_count($html, 'class="tc-paragraph" data-tc-paragraph') === 13 && str_contains($html, 'class="tc-tiles"') && str_contains($html, 'tc-tile is-good')
            && str_contains($html, 'tc-coverage') && str_contains($html, 'is-manual'),
            'the database tab shows an overall paragraph and, for all 12 sections, measures, findings and which scenarios still need manual input'];
        break;
    case 'section_has_own_period':
        // RFID measured for its own day (a past ledger day), every other section for the page's last 7 days.
        $unlock($signInStaff('admin'));
        $conn->query("INSERT INTO rfid_scans (rfid_number, result, reader_location, scanned_at) VALUES ('{$prefix}X', 'unrecognized', 'Main Gate', '2001-02-03 09:00:00')");
        $_GET = ['tab' => 'database', 'from' => date('Y-m-d', strtotime('-6 days')), 'to' => date('Y-m-d'), 'sf' => ['RFID' => '2001-02-03'], 'st' => ['RFID' => '2001-02-03']];
        $testCheck = static function (string $html): array {
            preg_match('#id="tc-db-rfid".*?data-tc-paragraph>(.*?)</p>#s', $html, $rfid);
            preg_match('#id="tc-db-ana".*?data-tc-paragraph>(.*?)</p>#s', $html, $ana);
            $rfid[1] = strip_tags($rfid[1] ?? ''); $ana[1] = strip_tags($ana[1] ?? '');
            return [str_contains($rfid[1] ?? '', 'Feb 3, 2001') && str_contains($rfid[1] ?? '', '1 gate card taps') && !str_contains($ana[1] ?? '', 'Feb 3, 2001')
                && str_contains($html, 'name="sf[RFID]" value="2001-02-03"') && str_contains($html, "Use the page's dates"),
                'a section can be measured for its own dates while the others keep the page period'];
        };
        break;
    case 'records_need_unlock':
        $signInStaff('admin');
        $_GET = ['detail' => 'taps', 'from' => '2001-02-03', 'to' => '2001-02-03'];
        $testCheck = static fn(string $html) => [!str_contains($html, '"ok":true') && str_contains($_SESSION['flash']['error'] ?? '', 'Unlock'), 'the records behind a number need the unlock too'];
        break;
    case 'records_behind_a_number':
        // A known tap: the list shows it with the name censored and the card masked, and opening it is audited.
        $adminId = $signInStaff('admin');
        $unlock($adminId);
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$prefix}', 'x', 'Zelda', 'Quintero', '{$prefix}@example.test', '', 'Test')");
        $user = (int) $conn->insert_id;
        $conn->query("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES ({$user}, 'ZZCARD12345', 'recognized', 'entry', 'Main Gate', '2001-02-03 07:00:00')");
        $_GET = ['detail' => 'recognized', 'from' => '2001-02-03', 'to' => '2001-02-03'];
        $testCheck = static function (string $html) use ($json, $conn, $adminId): array {
            $data = $json($html);
            $row = implode(' | ', $data['rows'][0] ?? []);
            $audit = (int) $conn->query("SELECT COUNT(*) FROM admin_audit_logs WHERE admin_id = {$adminId} AND action = 'test_checklist_records_viewed'")->fetch_row()[0];
            return [($data['ok'] ?? false) && count($data['rows']) === 1 && str_contains($row, 'Recognized · Entry') && !str_contains($row, 'Zelda') && !str_contains($row, 'Quintero')
                && str_contains($row, 'Z') && !str_contains($row, 'ZZCARD12345') && str_contains($row, 'ZZC') && $audit === 1,
                'a number opens its records: the tap is listed with the name censored and the card masked, and viewing is audited'];
        };
        break;
    case 'every_number_has_its_records':
        $page = null;
        $measured = test_checklist_measure($conn, '2001-02-03', '2001-02-03');
        $problems = [];
        foreach (test_checklist_detail_keys() as $section => $keys) {
            if (count($keys) !== count($measured[$section]['metrics'])) $problems[] = "{$section} count";
            foreach (array_filter($keys) as $key) {
                $detail = test_checklist_detail($conn, $key, '2001-02-03', '2001-02-03');
                if (!$detail) { $problems[] = $key; continue; }
                foreach ($detail['rows'] as $row) if (count($row) !== count($detail['columns'])) { $problems[] = "{$key} columns"; break; }
            }
        }
        $testCheck = static fn() => [!$problems, 'every number on the database tab has a list of records with matching columns' . ($problems ? ' — ' . implode(', ', $problems) : '')];
        break;
    case 'button_in_advanced_settings':
        $unlock($signInStaff('admin'));
        $page = 'admin/backup.php';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/backup.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'href="checklist.php"') && str_contains($html, 'href="secret.php"'), 'the unlocked Advanced database settings show the test checklist button beside Map Studio'];
        break;
}
if ($page) {
    ob_start();
    require __DIR__ . '/../' . $page;
}
