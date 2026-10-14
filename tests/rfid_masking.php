<?php
// Checks that card numbers are hidden on admin pages ("124*******") and only revealed by holding the eye button.
// Usage: php tests/rfid_masking.php            (runs every scenario in its own process)
//        php tests/rfid_masking.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['mask_format', 'scan_history_hides_numbers', 'users_page_hides_numbers'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} card masking check(s) failed.\n" : "All card masking checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzrf' . bin2hex(random_bytes(3));
$card = '9876543210' . random_int(10, 99);

$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, $conn): void {
    $html = '';
    while (ob_get_level() > 0) $html .= (string) ob_get_clean();
    try {
        [$passed, $message] = $testCheck($html);
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage()];
    }
    $conn->rollback();
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

/** The page's visible text: tags and attributes (like the button's data-rfid) removed. */
$visibleText = static fn(string $html): string => html_entity_decode(strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', '', $html)));
$signIn = static function () use ($conn, $prefix): void {
    $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-admin', 'x', 0, 'admin', 1)");
    $_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}-admin", 'role' => 'admin'];
};
$_SERVER['REQUEST_METHOD'] = 'GET';
$page = null;

switch ($scenario) {
    case 'mask_format':
        $testCheck = static fn() => [rfid_mask_text('1243520261') === '124*******' && rfid_mask_text('ABCD') === 'A***' && rfid_mask_text('12') === '1***',
            'numbers keep their first 3 characters (short ones keep 1) and hide the rest'];
        break;
    case 'scan_history_hides_numbers':
        $signIn();
        $conn->query("INSERT INTO rfid_scans (rfid_number, result, reader_location) VALUES ('{$card}', 'unrecognized', 'Zz Gate')");
        $page = 'admin/scan_history.php';
        $testCheck = static fn(string $html) => [!str_contains($visibleText($html), $card) && str_contains($html, rfid_mask_text($card)) && str_contains($html, 'data-rfid="' . $card . '"'),
            'Scan History shows the card masked; the full number is only on the hold-to-show button'];
        break;
    case 'users_page_hides_numbers':
        $signIn();
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, rfid_number) VALUES ('{$prefix}u', 'x', 'Zz', 'Card', '{$prefix}@example.test', '0', 'Test', '{$card}')");
        $_GET = ['q' => $prefix];
        $page = 'admin/users.php';
        $testCheck = static fn(string $html) => [!str_contains($visibleText($html), $card) && str_contains($html, rfid_mask_text($card)),
            'User Management shows linked cards masked'];
        break;
}
if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
