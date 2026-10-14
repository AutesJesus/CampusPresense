<?php
// Checks encrypted backups and restores in a rolled-back transaction.
// Usage: php tests/backup_restore.php            (runs every scenario in its own process)
//        php tests/backup_restore.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['encrypt_roundtrip', 'wrong_password', 'tampered_file', 'restore_replaces_data', 'restore_rejects_bad_backup', 'page_download', 'page_restore_wrong_account_password', 'page_restore', 'page_restore_without_current_admin'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} backup check(s) failed.\n" : "All backup checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/backup.php';

$conn->begin_transaction();
// App code nests savepoints inside this instead of committing it (see db_begin()).
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzbackup' . bin2hex(random_bytes(3));
$password = 'Backup password 42!';
$accountPassword = 'Account password 42!';
// Safety copies that existed before the test; any new ones are removed at the end.
$copiesBefore = array_column(backup_safety_copies(), 'name');
$tempFiles = [];

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, &$tempFiles, $conn, $copiesBefore): void {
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
    $conn->query('SET FOREIGN_KEY_CHECKS = 1');
    $conn->rollback();
    foreach (backup_safety_copies() as $copy) if (!in_array($copy['name'], $copiesBefore, true)) unlink(backup_safety_dir() . '/' . $copy['name']);
    foreach ($tempFiles as $file) @unlink($file);
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

$makeAdmin = static function (string $username) use ($conn, $accountPassword): int {
    $hash = password_hash($accountPassword, PASSWORD_DEFAULT);
    $stmt = $conn->prepare('INSERT INTO admins (username, password_hash, must_change_password) VALUES (?, ?, 0)');
    $stmt->bind_param('ss', $username, $hash);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$makeUser = static function (string $username) use ($conn): int {
    $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$username}', 'x', 'Zz', 'Backup', '{$username}@example.test', '0', 'Test')");
    return (int) $conn->insert_id;
};
$userExists = static fn(string $username): bool => (bool) $conn->query("SELECT id FROM users WHERE username = '" . $conn->real_escape_string($username) . "'")->fetch_assoc();
// Backups in tests skip photos and use the lowest allowed key cost to stay quick.
$makeFile = static fn(array $payload, string $pass): string => backup_encrypt($payload, $pass, 100000);
$upload = static function (string $contents) use (&$tempFiles): void {
    $path = tempnam(sys_get_temp_dir(), 'zzbk');
    file_put_contents($path, $contents);
    $tempFiles[] = $path;
    $_FILES['backup_file'] = ['name' => 'test.cpbackup', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($contents)];
};

$adminId = $makeAdmin("{$prefix}-admin");
$_SESSION['admin'] = ['id' => $adminId, 'username' => "{$prefix}-admin", 'must_change_password' => 0];
$_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/backup.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];
$page = false;

switch ($scenario) {
    case 'encrypt_roundtrip':
        $makeUser("{$prefix}-kept");
        $file = $makeFile(backup_collect($conn, false, 'tester'), $password);
        $payload = backup_decrypt($file, $password);
        $testCheck = static fn() => [str_starts_with($file, BACKUP_MAGIC) && !str_contains($file, "{$prefix}-kept") && in_array("{$prefix}-kept", array_column($payload['tables']['users'], 'username'), true),
            'a backup holds the data but none of it is readable without the password'];
        break;
    case 'wrong_password':
        $file = $makeFile(['created' => date('c'), 'tables' => ['admins' => []]], $password);
        $testCheck = static function () use ($file): array {
            try { backup_decrypt($file, 'not the password'); } catch (BackupError $e) { return [str_contains($e->getMessage(), 'Wrong backup password'), 'a wrong password is refused']; }
            return [false, 'a wrong password opened the backup'];
        };
        break;
    case 'tampered_file':
        $file = $makeFile(['created' => date('c'), 'tables' => ['admins' => [['id' => 1]]]], $password);
        // Change the iterations in the readable envelope: authentication must fail even with the right password.
        $tampered = str_replace('"iterations":100000', '"iterations":100001', $file);
        $testCheck = static function () use ($tampered, $password): array {
            try { backup_decrypt($tampered, $password); } catch (BackupError $e) { return [true, 'an edited backup file is rejected']; }
            return [false, 'an edited backup file was accepted'];
        };
        break;
    case 'restore_replaces_data':
        $makeUser("{$prefix}-kept");
        $payload = backup_collect($conn, false, 'tester');
        $extraUser = $makeUser("{$prefix}-added-later");
        $conn->query("INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES ({$extraUser}, '" . hash('sha256', $prefix) . "', NOW() + INTERVAL 1 HOUR)");
        backup_restore($conn, backup_decrypt($makeFile($payload, $password), $password));
        $testCheck = static fn() => [$userExists("{$prefix}-kept") && !$userExists("{$prefix}-added-later")
            && (int) $conn->query('SELECT COUNT(*) AS c FROM password_reset_tokens')->fetch_assoc()['c'] === 0,
            'restoring brings back the saved data, removes later additions and clears reset links'];
        break;
    case 'restore_rejects_bad_backup':
        $makeUser("{$prefix}-kept");
        $outcomes = [];
        foreach ([['created' => date('c'), 'tables' => ['admins' => [['id' => 1]], 'mysql_user' => []]], ['created' => date('c'), 'tables' => ['users' => []]]] as $bad) {
            try { backup_restore($conn, $bad); $outcomes[] = 'restored'; } catch (BackupError $e) { $outcomes[] = 'refused'; }
        }
        $testCheck = static fn() => [$outcomes === ['refused', 'refused'] && $userExists("{$prefix}-kept"), 'backups with unknown tables or no administrators are refused and change nothing'];
        break;
    case 'page_download':
        $makeUser("{$prefix}-kept");
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'create', 'backup_password' => $password, 'backup_password_confirm' => $password];
        $page = true;
        $testCheck = static function (string $html) use ($conn, $adminId, $password, $prefix): array {
            $payload = backup_decrypt($html, $password);
            $logged = (int) $conn->query("SELECT COUNT(*) AS c FROM admin_audit_logs WHERE admin_id = {$adminId} AND action = 'backup_created'")->fetch_assoc()['c'];
            return [in_array("{$prefix}-kept", array_column($payload['tables']['users'], 'username'), true) && $payload['files'] === [] && $logged === 1,
                'the page downloads an encrypted backup (without photos when unticked) and records it'];
        };
        break;
    case 'page_restore_wrong_account_password':
        $makeUser("{$prefix}-kept");
        $upload($makeFile(backup_collect($conn, false, 'tester'), $password));
        $makeUser("{$prefix}-added-later");
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'restore', 'backup_password' => $password, 'account_password' => 'wrong', 'confirm_replace' => '1'];
        $page = true;
        $testCheck = static fn() => [$userExists("{$prefix}-added-later") && str_contains($_SESSION['flash']['error'] ?? '', 'account password') && !array_diff(array_column(backup_safety_copies(), 'name'), $copiesBefore),
            'a restore needs the administrator\'s own password and changes nothing without it'];
        break;
    case 'page_restore':
        $makeUser("{$prefix}-kept");
        $upload($makeFile(backup_collect($conn, false, 'tester'), $password));
        $makeUser("{$prefix}-added-later");
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'restore', 'backup_password' => $password, 'account_password' => $accountPassword, 'confirm_replace' => '1'];
        $page = true;
        $testCheck = static function () use ($userExists, $prefix, $copiesBefore, $password, $conn, $adminId): array {
            $newCopies = array_values(array_diff(array_column(backup_safety_copies(), 'name'), $copiesBefore));
            $copy = $newCopies ? backup_decrypt((string) file_get_contents(backup_safety_dir() . '/' . $newCopies[0]), $password) : null;
            $logged = (int) $conn->query("SELECT COUNT(*) AS c FROM admin_audit_logs WHERE admin_id = {$adminId} AND action = 'backup_restored'")->fetch_assoc()['c'];
            return [$userExists("{$prefix}-kept") && !$userExists("{$prefix}-added-later") && ($_SESSION['admin']['id'] ?? null) === $adminId && $logged === 1
                && $copy && in_array("{$prefix}-added-later", array_column($copy['tables']['users'], 'username'), true),
                'a restore replaces the data, keeps the admin signed in and saves an encrypted safety copy of what was there'];
        };
        break;
    case 'page_restore_without_current_admin':
        $upload($makeFile(backup_collect($conn, false, 'tester'), $password));
        // An administrator created after the backup is not in it.
        $laterAdmin = $makeAdmin("{$prefix}-later");
        $_SESSION['admin'] = ['id' => $laterAdmin, 'username' => "{$prefix}-later", 'must_change_password' => 0];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'restore', 'backup_password' => $password, 'account_password' => $accountPassword, 'confirm_replace' => '1'];
        $page = true;
        $testCheck = static fn() => [empty($_SESSION['admin']) && str_contains($_SESSION['flash']['ok'] ?? '', 'not in it'), 'an administrator missing from the restored data is signed out'];
        break;
}

if ($page) {
    ob_start();
    require __DIR__ . '/../admin/backup.php';
}
