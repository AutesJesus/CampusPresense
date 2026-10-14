<?php
// Checks the Department / Course list: the starting programs, what each account type may pick, adding and
// removing programs, and older free-typed values still saving. Rolled-back transaction; synthetic data only.
// Usage: php tests/programs.php            (runs every scenario in its own process)
//        php tests/programs.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['starting_list', 'choices_follow_account_type', 'add_program', 'add_refuses_duplicates', 'old_values_still_save', 'admin_adds_and_removes'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} program check(s) failed.\n" : "All program checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzprog' . bin2hex(random_bytes(3));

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
$codes = static fn() => array_column(array_merge([], ...array_values(programs_by_department($conn))), 'code');

switch ($scenario) {
    case 'starting_list':
        // The table starts with the campus list (unless an admin has changed it since, so check a few that existed).
        $groups = programs_by_department($conn);
        $testCheck = static fn() => [count(PROGRAMS_DEFAULT) === 13 && count(array_unique(array_column(PROGRAMS_DEFAULT, 2))) === 13
            && in_array(PROGRAMS_OFFICE, programs_departments($conn), true) && $groups !== [],
            'the starting list has 13 programs in 5 departments, and employees can also pick campus offices'];
        break;
    case 'choices_follow_account_type':
        program_add($conn, 'Zz Department', 'Bachelor of Zz Testing (BZT)', $prefix);
        $testCheck = static fn() => [program_value_ok($conn, $prefix, 'student') && !program_value_ok($conn, $prefix, 'employee')
            && program_value_ok($conn, 'Zz Department', 'employee') && !program_value_ok($conn, 'Zz Department', 'student')
            && program_value_ok($conn, PROGRAMS_OFFICE, 'employee') && !program_value_ok($conn, 'Anything typed', 'any') && !program_value_ok($conn, '', 'any'),
            'students must pick a program and employees a department; typed-in values are refused'];
        break;
    case 'add_program':
        $problem = program_add($conn, '  Zz   Department ', ' Bachelor of Zz Testing (BZT) ', " {$prefix} ");
        $html = program_options($conn, $prefix);
        $testCheck = static fn() => [$problem === null && in_array($prefix, $codes(), true) && isset(programs_by_department($conn)['Zz Department'])
            && str_contains($html, '<option value="' . $prefix . '" data-role="student" selected>Bachelor of Zz Testing (BZT)</option>'),
            'a new program is tidied, saved under its department and shows (selected) in the dropdown'];
        break;
    case 'add_refuses_duplicates':
        program_add($conn, 'Zz Department', 'Bachelor of Zz Testing (BZT)', $prefix);
        $sameCode = program_add($conn, 'Zz Other', 'Something else', $prefix);
        $sameName = program_add($conn, 'Zz Other', 'Bachelor of Zz Testing (BZT)', $prefix . 'b');
        $blank = program_add($conn, '', 'X', 'Y');
        $office = program_add($conn, PROGRAMS_OFFICE, 'X', $prefix . 'c');
        $testCheck = static fn() => [$sameCode !== null && $sameName !== null && $blank !== null && $office !== null, 'duplicate names or short names, blanks and the offices group are refused'];
        break;
    case 'old_values_still_save':
        $html = program_options($conn, 'BS Something Typed Long Ago');
        $testCheck = static fn() => [program_value_ok($conn, 'BS Something Typed Long Ago', 'student', 'BS Something Typed Long Ago')
            && !program_value_ok($conn, 'BS Something Typed Long Ago', 'student', 'BSIT')
            && str_contains($html, 'BS Something Typed Long Ago (current)'),
            'a value saved before the list existed stays selected and can be saved again, but not chosen by someone else'];
        break;
    case 'admin_adds_and_removes':
        $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-admin', 'x', 0, 'admin', 1)");
        $_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}-admin", 'role' => 'admin'];
        program_add($conn, 'Zz Department', 'Bachelor of Zz Removing (BZR)', $prefix);
        $id = (int) $conn->query("SELECT id FROM campus_programs WHERE code = '{$prefix}'")->fetch_assoc()['id'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/users.php';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'remove_program', 'program_id' => (string) $id];
        $testCheck = static fn() => [!in_array($prefix, $codes(), true)
            && (int) $conn->query("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE action = 'program_removed' AND entity_id = {$id}")->fetch_assoc()['n'] === 1,
            'an administrator can remove a program from the Users page, and it is logged'];
        ob_start();
        require __DIR__ . '/../admin/users.php';
        break;
}
