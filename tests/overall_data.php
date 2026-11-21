<?php
// Overall data (admin/overall.php): the printable sheet of everything gathered. Only behind the Advanced settings
// unlock, counts only (no names or card numbers), and every section shows. Synthetic data, rolled back.
// Usage: php tests/overall_data.php            (runs every scenario in its own process)
//        php tests/overall_data.php <scenario> (internal)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$scenarios = ['unlocked_shows_every_section', 'locked_goes_to_settings', 'no_names_or_cards', 'counts_match_records'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} overall data check(s) failed.\n" : "All overall data checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/overall_report.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzovr' . bin2hex(random_bytes(3));
$testCheck = static fn(string $html): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, $conn): void {
    $html = '';
    while (ob_get_level() > 0) $html = ob_get_clean() . $html;
    try {
        [$passed, $message] = $testCheck($html);
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage() . ' line ' . $error->getLine()];
    }
    $conn->rollback();
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});
$conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-admin', 'x', 0, 'admin', 1)");
$adminId = (int) $conn->insert_id;
$_SESSION['admin'] = ['id' => $adminId, 'username' => "{$prefix}-admin", 'role' => 'admin'];
if ($scenario !== 'locked_goes_to_settings') $_SESSION['data_reset_unlock'] = ['admin' => $adminId, 'until' => time() + 600];
$_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/overall.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$card = strtoupper($prefix) . 'CARD';
$conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role, year_level, rfid_number)
    VALUES ('{$prefix}', 'x', 'Zelda', 'Overall', '{$prefix}@example.test', '0', 'BSIT', 'student', 2, '{$card}')");
$userId = (int) $conn->insert_id;
$today = date('Y-m-d');

switch ($scenario) {
    case 'unlocked_shows_every_section':
        $testCheck = static fn(string $html): array => [substr_count($html, 'class="card ov-section"') === 11 && str_contains($html, 'data-print-page') && str_contains($html, 'Usability survey (SUS)'),
            'the unlocked page shows all 11 sections and a Print button'];
        break;
    case 'locked_goes_to_settings':
        $testCheck = static fn(string $html): array => [!str_contains($html, 'ov-section') && ($_SESSION['flash']['error'] ?? '') === 'Unlock Advanced database settings first.',
            'without the Advanced settings unlock the page shows nothing and asks to unlock'];
        break;
    case 'no_names_or_cards':
        scan_record($conn, $adminId, $card, 'auto', 'entry', 'Main Gate');
        $testCheck = static fn(string $html): array => [!str_contains($html, 'Zelda') && !str_contains($html, $card) && !str_contains($html, "{$prefix}@example.test"),
            'counts only: no names, card numbers or emails on the sheet'];
        break;
    case 'counts_match_records':
        // Today: an entry and an exit for our person, and one unknown card. The period is today only.
        $_GET = ['from' => $today, 'to' => $today];
        $before = overall_report($conn, $today, $today);
        $at = static fn(int $minutes) => date('Y-m-d H:i:s', time() - $minutes * 60);
        scan_record($conn, $adminId, $card, 'auto', 'entry', 'Main Gate', ['scanned_at' => $at(30)]);
        scan_record($conn, $adminId, $card, 'auto', 'entry', 'Main Gate', ['scanned_at' => $at(10)]);
        scan_record($conn, $adminId, $card . 'X', 'auto', 'entry', 'Main Gate', ['scanned_at' => $at(5)]);
        $stat = static function (array $sections, string $id, string $label): int {
            foreach ($sections as $section) if ($section['id'] === $id) foreach ($section['stats'] as [$name, $value]) if ($name === $label) return (int) str_replace(',', '', (string) $value);
            return -1;
        };
        $testCheck = static function () use ($conn, $today, $before, $stat): array {
            $after = overall_report($conn, $today, $today);
            $diff = static fn(string $label) => $stat($after, 'taps', $label) - $stat($before, 'taps', $label);
            return [$diff('Taps') === 3 && $diff('Entries') === 1 && $diff('Exits') === 1 && $diff('Unknown card') === 1 && $diff('Visits (entry then exit)') === 1,
                'tap counts match the records: 3 taps, 1 entry, 1 exit, 1 unknown card, 1 visit'];
        };
        break;
}
ob_start();
require __DIR__ . '/../admin/overall.php';
