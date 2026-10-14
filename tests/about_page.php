<?php
// Checks the About page and its admin-only team photo editing, in a rolled-back transaction with a temporary photo folder.
// Usage: php tests/about_page.php            (runs every scenario in its own process)
//        php tests/about_page.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['visitor_sees_no_controls', 'admin_sees_hidden_controls', 'security_staff_cannot_upload', 'admin_uploads_photo', 'admin_upload_rejects_non_image', 'admin_removes_photo', 'unknown_person_refused', 'notice_reopens_about', 'return_path_stays_on_site'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} About page check(s) failed.\n" : "All About page checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzabout' . bin2hex(random_bytes(3));
// Photos go to a throwaway folder so the real team photos are never touched.
$photoDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix;
$GLOBALS['team_photo_dir'] = $photoDir;

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn, $photoDir): void {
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
    foreach (glob($photoDir . '/*') ?: [] as $file) @unlink($file);
    if (is_dir($photoDir)) @rmdir($photoDir);
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

$signInStaff = static function (string $role) use ($conn, $prefix): int {
    $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-{$role}', 'x', 0, '{$role}', 1)");
    $id = (int) $conn->insert_id;
    $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-{$role}", 'role' => $role];
    return $id;
};
$makeImage = static function (): string {
    $file = tempnam(sys_get_temp_dir(), 'zzimg');
    // A real 1x1 PNG.
    file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    return $file;
};
$post = static function (array $fields, array $files = []): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $fields + ['_csrf' => csrf_token()];
    $_FILES = $files;
};
$auditCount = static fn(string $action): int => (int) $conn->query("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE action = '" . $conn->real_escape_string($action) . "' AND created_at > NOW() - INTERVAL 1 MINUTE")->fetch_assoc()['n'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/CampusPresense_2.0/user/dashboard.php';
$_POST = [];
$_FILES = [];
$popup = false; // true: render the popup instead of posting to about.php

switch ($scenario) {
    case 'visitor_sees_no_controls':
        $popup = true;
        $testCheck = static function () use (&$testHtml): array {
            return [str_contains($testHtml, 'Cyrel Nieva') && str_contains($testHtml, PROJECT_ADVISER['name']) && !str_contains($testHtml, 'name="photo"') && !str_contains($testHtml, 'about-photo-edit'),
                'visitors see the team but no photo controls at all'];
        };
        break;
    case 'admin_sees_hidden_controls':
        $signInStaff('admin');
        $popup = true;
        $testCheck = static function () use (&$testHtml): array {
            return [substr_count($testHtml, 'name="photo"') === count(team_photo_keys()) && str_contains($testHtml, 'about-photo-edit'),
                'an administrator gets a (hover-only) photo control for every person'];
        };
        break;
    case 'security_staff_cannot_upload':
        $signInStaff('security');
        $image = $makeImage();
        $post(['photo_key' => 'leader'], ['photo' => ['name' => 'a.png', 'tmp_name' => $image, 'size' => filesize($image), 'error' => UPLOAD_ERR_OK]]);
        $testCheck = static fn() => [http_response_code() === 403 && team_photo_url('leader') === null, 'staff who are not administrators cannot change team photos'];
        break;
    case 'admin_uploads_photo':
        $signInStaff('admin');
        $image = $makeImage();
        $post(['photo_key' => 'developer'], ['photo' => ['name' => 'a.png', 'tmp_name' => $image, 'size' => filesize($image), 'error' => UPLOAD_ERR_OK]]);
        $testCheck = static fn() => [str_starts_with((string) team_photo_url('developer'), 'uploads/team/developer.png?v=') && str_contains($_SESSION['about_notice'][1] ?? '', 'Jesus Autes')
            && $auditCount('admin_team_photo_updated') >= 1, 'an administrator can upload a team photo (and it is in the audit log)'];
        break;
    case 'admin_upload_rejects_non_image':
        $signInStaff('admin');
        $file = tempnam(sys_get_temp_dir(), 'zztxt');
        file_put_contents($file, '<?php echo "not an image";');
        $post(['photo_key' => 'designer'], ['photo' => ['name' => 'evil.php', 'tmp_name' => $file, 'size' => filesize($file), 'error' => UPLOAD_ERR_OK]]);
        $testCheck = static fn() => [team_photo_url('designer') === null && ($_SESSION['about_notice'][0] ?? '') === 'error' && str_contains($_SESSION['about_notice'][1] ?? '', 'JPG, PNG or WebP'), 'files that are not images are refused'];
        break;
    case 'admin_removes_photo':
        $signInStaff('admin');
        mkdir($photoDir, 0755, true);
        copy($makeImage(), $photoDir . '/adviser.png');
        $post(['photo_key' => 'adviser', 'photo_action' => 'remove']);
        $testCheck = static fn() => [team_photo_url('adviser') === null && $auditCount('admin_team_photo_removed') >= 1, 'an administrator can remove a photo'];
        break;
    case 'unknown_person_refused':
        $signInStaff('admin');
        $image = $makeImage();
        $post(['photo_key' => '../../evil'], ['photo' => ['name' => 'a.png', 'tmp_name' => $image, 'size' => filesize($image), 'error' => UPLOAD_ERR_OK]]);
        $testCheck = static fn() => [http_response_code() === 403 && !glob($photoDir . '/*'), 'only the listed people can get a photo (no path tricks)'];
        break;
    case 'notice_reopens_about':
        $signInStaff('admin');
        $_SESSION['about_notice'] = ['ok', 'Photo updated for Cyrel Nieva.'];
        $popup = true;
        $testCheck = static function () use (&$testHtml): array {
            return [str_contains($testHtml, 'data-open-tab="about"') && str_contains($testHtml, 'Photo updated for Cyrel Nieva.') && !isset($_SESSION['about_notice']),
                'after a photo change the popup reopens on About and shows the result once'];
        };
        break;
    case 'return_path_stays_on_site':
        $page = null;
        $popup = true;
        $results = [
            legal_safe_return('/CampusPresense_2.0/admin/users.php?page=2', 'x'),
            legal_safe_return('https://evil.example/', 'x'),
            legal_safe_return('//evil.example/', 'x'),
            legal_safe_return('/\\evil.example', 'x'),
            legal_safe_return("/ok\r\nLocation: https://evil.example", 'x'),
        ];
        $testCheck = static fn() => [$results === ['/CampusPresense_2.0/admin/users.php?page=2', 'x', 'x', 'x', 'x'], 'after a photo change people only return to a page on this site'];
        break;
}
ob_start();
if ($popup) {
    legal_dialog('');
} else {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/about.php';
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    require __DIR__ . '/../about.php';
}
