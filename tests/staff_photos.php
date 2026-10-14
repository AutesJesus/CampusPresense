<?php
// Checks that staff photos never break: a user made staff gets their own copy of the photo, broken staff
// photos repair themselves, and a data reset in a test never deletes real files. Rolled-back transaction;
// the test's own image files are removed afterwards.
// Usage: php tests/staff_photos.php            (runs every scenario in its own process)
//        php tests/staff_photos.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['new_staff_gets_own_photo_copy', 'user_photo_change_keeps_staff_photo', 'missing_staff_photo_repaired_from_user', 'missing_photo_without_user_cleared', 'reset_in_tests_keeps_files'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} staff photo check(s) failed.\n" : "All staff photo checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzph' . bin2hex(random_bytes(3));
$root = dirname(__DIR__) . '/';
$created = []; // image files this test made (removed at the end)

$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$created, $conn, $root): void {
    while (ob_get_level() > 0) ob_end_clean();
    try {
        [$passed, $message] = $testCheck();
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage() . ' line ' . $error->getLine()];
    }
    $lastError = error_get_last();
    if ($lastError && in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        [$passed, $message] = [false, 'Fatal: ' . $lastError['message'] . ' line ' . $lastError['line']];
    }
    // Every image path this test's rows point to (copies included) is ours to remove.
    foreach (['users', 'admins'] as $table) {
        foreach ($conn->query("SELECT profile_picture, cover_picture FROM {$table} WHERE username LIKE 'zzph%'")->fetch_all(MYSQLI_ASSOC) as $row) {
            foreach ($row as $path) if ($path) $created[] = $path;
        }
    }
    $conn->rollback();
    foreach (array_unique($created) as $path) if (preg_match('#^uploads/profile/[a-f0-9]{32}\.png$#', $path)) @unlink($root . $path);
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

/** A real 1x1 PNG in uploads/profile, like an uploaded photo. */
$makePhoto = static function () use (&$created, $root): string {
    $path = 'uploads/profile/' . bin2hex(random_bytes(16)) . '.png';
    file_put_contents($root . $path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    $created[] = $path;
    return $path;
};
$makeUser = static function (?string $photo) use ($conn, $prefix): int {
    $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, profile_picture) VALUES (?, 'x', 'Zz', 'Photo', ?, '0', 'Test', ?)");
    $username = $prefix . 'u';
    $email = $username . '@example.test';
    $stmt->bind_param('sss', $username, $email, $photo);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$makeAdmin = static function (string $suffix, ?string $photo, ?int $linkedUser = null) use ($conn, $prefix): int {
    $stmt = $conn->prepare("INSERT INTO admins (username, password_hash, must_change_password, role, is_active, profile_picture, linked_user_id) VALUES (?, 'x', 0, 'security', 1, ?, ?)");
    $username = $prefix . $suffix;
    $stmt->bind_param('ssi', $username, $photo, $linkedUser);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$adminPhoto = static fn(int $id): ?string => $conn->query("SELECT profile_picture FROM admins WHERE id = {$id}")->fetch_assoc()['profile_picture'] ?? null;

switch ($scenario) {
    case 'new_staff_gets_own_photo_copy':
        $photo = $makePhoto();
        $userId = $makeUser($photo);
        $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}boss', 'x', 0, 'admin', 1)");
        $_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}boss", 'role' => 'admin'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/rbac.php';
        $_POST = ['action' => 'create_staff', 'user_id' => $userId, 'username' => "{$prefix}staff", 'first_name' => 'Zz', 'last_name' => 'Photo', 'email' => '', 'role' => 'security', 'password' => 'Temporary pass 1234'];
        $testCheck = static function () use ($conn, $prefix, $photo, $root): array {
            $copy = $conn->query("SELECT profile_picture FROM admins WHERE username = '{$prefix}staff'")->fetch_assoc()['profile_picture'] ?? null;
            return [$copy !== null && $copy !== $photo && is_file($root . $copy) && md5_file($root . $copy) === md5_file($root . $photo),
                'a user made staff gets their own copy of the photo file (not a shared one)'];
        };
        ob_start();
        require __DIR__ . '/../admin/rbac.php';
        break;
    case 'user_photo_change_keeps_staff_photo':
        $photo = $makePhoto();
        $userId = $makeUser($photo);
        $staffId = $makeAdmin('staff', profile_image_copy($photo), $userId);
        @unlink($root . $photo); // the user's old photo goes away (e.g. replaced)
        $conn->query("UPDATE users SET profile_picture = NULL WHERE id = {$userId}");
        $staffPhoto = $adminPhoto($staffId);
        $testCheck = static fn() => [$staffPhoto !== null && is_file($root . $staffPhoto), "the staff photo keeps working after the user's old photo is gone"];
        break;
    case 'missing_staff_photo_repaired_from_user':
        $userPhoto = $makePhoto();
        $userId = $makeUser($userPhoto);
        $staffId = $makeAdmin('staff', 'uploads/profile/' . str_repeat('0', 32) . '.png', $userId); // points at a missing file
        staff_photos_heal($conn, $prefix);
        $healed = $adminPhoto($staffId);
        $testCheck = static fn() => [$healed !== null && $healed !== $userPhoto && is_file($root . $healed), "a staff photo whose file is missing is replaced by a copy of the user's current photo"];
        break;
    case 'missing_photo_without_user_cleared':
        $staffId = $makeAdmin('staff', 'uploads/profile/' . str_repeat('1', 32) . '.png');
        staff_photos_heal($conn, $prefix);
        $testCheck = static fn() => [$adminPhoto($staffId) === null, 'a missing staff photo with no user to copy from is cleared (initials show instead of a broken image)'];
        break;
    case 'reset_in_tests_keeps_files':
        $photo = $makePhoto();
        $makeUser($photo);
        data_reset_run($conn, data_reset_expand(['accounts']));
        $testCheck = static fn() => [is_file($root . $photo), 'a data reset inside a rolled-back test never deletes real photo files'];
        break;
}
