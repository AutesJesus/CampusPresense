<?php
// Checks emergency hotlines (admin editing, user viewing) in a rolled-back transaction.
// Usage: php tests/hotlines.php            (runs every scenario in its own process)
//        php tests/hotlines.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['admin_add', 'admin_rejects_bad_number', 'admin_edit', 'admin_delete', 'admin_move', 'admin_hide', 'user_page', 'user_cannot_edit', 'campus_map_pinned', 'live_version_changes'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} hotline check(s) failed.\n" : "All hotline checks passed.\n");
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
$prefix = 'zzhot' . bin2hex(random_bytes(3));
// Start from an empty list so the checks don't depend on real hotlines (rolled back at the end).
$conn->query('DELETE FROM emergency_hotlines');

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

$conn->query("INSERT INTO admins (username, password_hash, must_change_password) VALUES ('{$prefix}-admin', 'x', 0)");
$adminId = (int) $conn->insert_id;
$conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$prefix}-user', 'x', 'Zz', 'Hotline', '{$prefix}@example.test', '0', 'Test')");
$userId = (int) $conn->insert_id;
$asAdmin = static function () use ($adminId, $prefix): void { $_SESSION['admin'] = ['id' => $adminId, 'username' => "{$prefix}-admin", 'must_change_password' => 0]; };
$asUser = static function () use ($userId, $prefix): void { $_SESSION['user'] = ['id' => $userId, 'username' => "{$prefix}-user"]; };
$add = static function (string $name, string $number, array $extra = []) use ($conn): int {
    static $order = 0;
    $row = $extra + ['category' => 'police', 'alt_number' => '', 'note' => '', 'sms' => 0, 'is_pinned' => 0, 'is_visible' => 1];
    $order++;
    $stmt = $conn->prepare('INSERT INTO emergency_hotlines (category, name, number, alt_number, note, sms, is_pinned, is_visible, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('sssssiiii', $row['category'], $name, $number, $row['alt_number'], $row['note'], $row['sms'], $row['is_pinned'], $row['is_visible'], $order);
    $stmt->execute();
    return (int) $conn->insert_id;
};
$row = static fn(int $id): ?array => $conn->query("SELECT * FROM emergency_hotlines WHERE id = {$id}")->fetch_assoc() ?: null;
$post = static function (array $data): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $data + ['_csrf' => csrf_token()];
};
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];
$page = 'admin/hotlines.php';

switch ($scenario) {
    case 'admin_add':
        $asAdmin();
        $post(['action' => 'save', 'id' => '0', 'category' => 'fire', 'name' => 'Zz Fire Station', 'number' => '+63 (53) 555-0101', 'note' => '24/7', 'sms' => '1', 'is_visible' => '1']);
        $testCheck = static function () use ($conn, $adminId): array {
            $saved = $conn->query("SELECT * FROM emergency_hotlines WHERE name = 'Zz Fire Station'")->fetch_assoc();
            $logged = (int) $conn->query("SELECT COUNT(*) AS c FROM admin_audit_logs WHERE admin_id = {$adminId} AND action = 'hotline_added'")->fetch_assoc()['c'];
            return [$saved && $saved['category'] === 'fire' && (int) $saved['sms'] === 1 && (int) $saved['is_visible'] === 1 && (int) $saved['is_pinned'] === 0 && $logged === 1, 'an admin adds a hotline and it is recorded in the audit log'];
        };
        break;
    case 'admin_rejects_bad_number':
        $asAdmin();
        $post(['action' => 'save', 'id' => '0', 'category' => 'police', 'name' => 'Zz Police', 'number' => 'call me', 'is_visible' => '1']);
        $testCheck = static fn() => [(int) $conn->query('SELECT COUNT(*) AS c FROM emergency_hotlines')->fetch_assoc()['c'] === 0 && str_contains($_SESSION['flash']['error'] ?? '', 'phone number'), 'a number with letters is refused with a clear message'];
        break;
    case 'admin_edit':
        $id = $add('Zz Old Name', '117');
        $asAdmin();
        $post(['action' => 'save', 'id' => (string) $id, 'category' => 'hospital', 'name' => 'Zz City Hospital', 'number' => '0917 123 4567', 'alt_number' => '(053) 555 0199', 'is_pinned' => '1', 'is_visible' => '1']);
        $testCheck = static function () use ($row, $id): array {
            $saved = $row($id);
            return [$saved['name'] === 'Zz City Hospital' && $saved['category'] === 'hospital' && $saved['alt_number'] === '(053) 555 0199' && (int) $saved['is_pinned'] === 1, 'an admin edits a hotline in place'];
        };
        break;
    case 'admin_delete':
        $id = $add('Zz Delete Me', '911');
        $asAdmin();
        $post(['action' => 'delete', 'id' => (string) $id]);
        $testCheck = static fn() => [$row($id) === null && str_contains($_SESSION['flash']['ok'] ?? '', 'Deleted'), 'an admin deletes a hotline'];
        break;
    case 'admin_move':
        $a = $add('Zz A', '111'); $b = $add('Zz B', '222'); $c = $add('Zz C', '333');
        $asAdmin();
        $post(['action' => 'move', 'id' => (string) $c, 'direction' => 'up']);
        $testCheck = static fn() => [array_column(hotlines_list($conn, false), 'name') === ['Zz A', 'Zz C', 'Zz B'], 'moving a hotline up swaps it with the one above'];
        break;
    case 'admin_hide':
        $id = $add('Zz Hidden Line', '444');
        $asAdmin();
        $post(['action' => 'toggle_visible', 'id' => (string) $id]);
        $testCheck = static fn() => [(int) $row($id)['is_visible'] === 0 && hotlines_list($conn, true) === [], 'a hidden hotline is kept but not shown to users'];
        break;
    case 'user_page':
        $add('Zz Rescue', '+63 917 555 0101', ['category' => 'ambulance', 'sms' => 1, 'is_pinned' => 1, 'alt_number' => '(053) 555-0102']);
        $add('Zz Landline Police', '(053) 555-0103');
        $add('Zz Secret', '999', ['is_visible' => 0]);
        $asUser();
        $page = 'user/hotlines.php';
        $testCheck = static function (string $html): array {
            $ok = str_contains($html, 'href="tel:+639175550101"') && str_contains($html, 'href="sms:+639175550101"') && str_contains($html, 'href="tel:0535550102"')
                && str_contains($html, 'href="tel:0535550103"') && !str_contains($html, 'href="sms:0535550103"') && !str_contains($html, 'Zz Secret')
                && str_contains($html, 'class="hotline-pinned"') && str_contains($html, 'data-copy="+63 917 555 0101"') && str_contains($html, 'Copy all numbers')
                && !preg_match('/name="action" value="(?!create")/', $html); // the concern form (action=create) is the only form allowed
            return [$ok, 'users see call, text (only where allowed) and copy buttons, but no editing and no hidden hotlines'];
        };
        break;
    case 'user_cannot_edit':
        $id = $add('Zz Keep Me', '555');
        unset($_SESSION['admin']);
        $asUser();
        $post(['action' => 'delete', 'id' => (string) $id]);
        $testCheck = static fn() => [$row($id) !== null, 'a signed-in user cannot change hotlines through the admin page'];
        break;
    case 'campus_map_pinned':
        $add('Zz Pinned Clinic', '0917 000 0001', ['category' => 'campus', 'is_pinned' => 1]);
        $add('Zz Not Pinned', '0917 000 0002');
        $asUser();
        $page = 'user/campus_map.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'href="tel:09170000001"') && str_contains($html, 'Zz Pinned Clinic') && !str_contains($html, 'Zz Not Pinned'), 'pinned hotlines appear on the user Campus Map'];
        break;
    case 'live_version_changes':
        $before = hotlines_version($conn);
        $id = $add('Zz Version', '666');
        $afterAdd = hotlines_version($conn);
        $conn->query("DELETE FROM emergency_hotlines WHERE id = {$id}");
        $afterDelete = hotlines_version($conn);
        $page = null;
        $testCheck = static fn() => [$before !== $afterAdd && $afterAdd !== $afterDelete, 'the live-update version changes when hotlines are added or removed'];
        break;
}

if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
