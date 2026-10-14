<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/init.php';

function expect_page(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$conn->begin_transaction();

// App code nests savepoints inside this instead of committing it (see db_begin()).

$GLOBALS['campus_db_outer_transaction'] = true;
ob_start();
try {
    $username = 'audit-check-' . bin2hex(random_bytes(5));
    $passwordHash = password_hash(bin2hex(random_bytes(20)), PASSWORD_DEFAULT);
    $insertAdmin = $conn->prepare('INSERT INTO admins (username, password_hash, must_change_password) VALUES (?, ?, 0)');
    $insertAdmin->bind_param('ss', $username, $passwordHash);
    $insertAdmin->execute();
    $adminId = (int) $conn->insert_id;
    $insertAdmin->close();
    $_SESSION['admin'] = ['id' => $adminId, 'username' => $username, 'must_change_password' => 0];

    admin_audit_log($conn, 'smoke_check', 'test', null, ['status' => 'ok']);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/security.php';
    $_GET = ['q' => '', 'type' => 'all', 'status' => 'all', 'from' => '', 'to' => ''];
    require __DIR__ . '/../admin/security.php';
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/audit.php';
    $_GET = ['q' => 'smoke_check'];
    require __DIR__ . '/../admin/audit.php';
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/scanner.php';
    $_GET = [];
    require __DIR__ . '/../admin/scanner.php';

    $output = ob_get_contents();
    expect_page(is_string($output) && str_contains($output, 'Reports from users and unusual RFID activity'), 'Security Logs page should render its filtered queries.');
    expect_page(str_contains($output, 'smoke check'), 'Admin Audit page should show an audit action.');
    expect_page(str_contains($output, 'Reader location'), 'Scanner page should render the reader location field.');
    ob_end_clean();
    $conn->rollback();
    unset($_SESSION['admin']);
    fwrite(STDOUT, "Admin page checks passed: Security Logs filters, audit trail, and scanner reader details.\n");
} catch (Throwable $exception) {
    ob_end_clean();
    $conn->rollback();
    unset($_SESSION['admin']);
    fwrite(STDERR, 'Admin page check failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
