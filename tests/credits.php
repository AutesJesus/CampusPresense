<?php
// Checks the About page credits (includes/credits.php): name rules, the phone app's one-time thank-you question,
// Profile, the About page (special thanks and pilot testers, hidden ones left out) and the admin Credits page.
// Synthetic accounts in a rolled-back transaction.
// Usage: php tests/credits.php            (runs every scenario in its own process)
//        php tests/credits.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['name_rules', 'no_placeholder_thanks', 'asked_once_in_the_app', 'answer_with_own_or_custom_name', 'skip_and_remove', 'about_shows_credits', 'profile_row', 'admin_edits_hides_removes', 'admin_adds_special', 'admin_page_needs_permission', 'managed_in_advanced_settings'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} credits check(s) failed.\n" : "All credits checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzcr' . bin2hex(random_bytes(3));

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
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

$makeUser = static function (string $name, string $first = 'Mari', string $last = 'Santos') use ($conn, $prefix): int {
    $username = "{$prefix}-{$name}";
    $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role, email_verified_at) VALUES ('{$username}', 'x', '{$first}', '{$last}', '{$username}@example.test', '09170000000', 'BSIT', 'student', NOW())");
    return (int) $conn->insert_id;
};
$makeStaff = static function (string $role) use ($conn, $prefix): int {
    $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-{$role}', 'x', 0, '{$role}', 1)");
    return (int) $conn->insert_id;
};
$signIn = static function (int $id) use ($prefix): void { $_SESSION['user'] = ['id' => $id, 'username' => "{$prefix}-u"]; };
$post = static function (array $fields): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $fields + ['_csrf' => csrf_token()];
};
$inApp = static function (): void { $_COOKIE['campus_app'] = 'user'; };
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) Chrome/130.0 Mobile';
$_GET = [];
$_POST = [];
$_COOKIE = [];
$page = null;

switch ($scenario) {
    case 'name_rules':
        $testCheck = static fn() => [credits_clean_name('  Mari   Santos ') === 'Mari Santos' && credits_clean_name('Moka') === 'Moka' && credits_clean_name("Ma'am José-Luis") === "Ma'am José-Luis"
            && credits_clean_name('x') === null && credits_clean_name(str_repeat('a', CREDIT_NAME_MAX + 1)) === null && credits_clean_name('<b>hi</b>') === null && credits_clean_name('a@b.com') === null,
            'names are tidied, 2 to 40 characters, letters, numbers and simple punctuation only (no tags or emails)'];
        break;
    case 'no_placeholder_thanks':
        $names = array_column(credits_list($conn, 'special', true), 'display_name');
        $testCheck = static fn() => [!in_array('Chu Chu', $names, true), 'the placeholder special thanks is gone'];
        break;
    case 'asked_once_in_the_app':
        $id = $makeUser('ask');
        $web = credits_prompt_due($conn, $id);
        $inApp();
        $app = credits_prompt_due($conn, $id);
        $html = credits_prompt_dialog($conn, ['id' => $id, 'first_name' => 'Mari', 'last_name' => 'Santos']);
        credits_mark_prompted($conn, $id);
        $again = credits_prompt_due($conn, $id);
        $testCheck = static fn() => [!$web && $app && !$again && str_contains($html, 'Thank you for joining the pilot test') && str_contains($html, 'Mari Santos') && str_contains($html, 'Another name') && str_contains($html, 'No thanks'),
            'the thank-you and credits question shows once, in the app only, offering their own name or another'];
        break;
    case 'answer_with_own_or_custom_name':
        $own = $makeUser('own', 'Ana', 'Cruz');
        $signIn($own);
        $inApp();
        $post(['action' => 'save', 'name_choice' => 'real', 'credit_name' => 'ignored']);
        $page = 'user/credit.php';
        $testCheck = static function () use ($conn, $own): array {
            $credit = credits_for_user($conn, $own);
            $asked = $conn->query("SELECT credit_prompted_at FROM users WHERE id = {$own}")->fetch_assoc()['credit_prompted_at'];
            $other = (int) $conn->query("SELECT id FROM users WHERE id <> {$own} ORDER BY id DESC LIMIT 1")->fetch_assoc()['id'];
            credits_save_user($conn, $other, '  Moka  ');
            $custom = credits_for_user($conn, $other);
            $bad = '';
            try { credits_save_user($conn, $other, '<script>'); } catch (InvalidArgumentException $error) { $bad = $error->getMessage(); }
            return [$credit && $credit['display_name'] === 'Ana Cruz' && $asked !== null && !credits_prompt_due($conn, $own) && $custom['display_name'] === 'Moka' && $bad !== ''
                && str_contains($_SESSION['flash']['ok'] ?? '', 'Ana Cruz'), 'testers can be credited by their own name or a chosen one; odd names are refused'];
        };
        break;
    case 'skip_and_remove':
        $id = $makeUser('skip');
        $signIn($id);
        $inApp();
        $post(['action' => 'skip']);
        $page = 'user/credit.php';
        $testCheck = static function () use ($conn, $id): array {
            $skipped = !credits_prompt_due($conn, $id) && credits_for_user($conn, $id) === null;
            credits_save_user($conn, $id, 'Later Name');
            credits_remove_user($conn, $id);
            return [$skipped && credits_for_user($conn, $id) === null, '"No thanks" stops the question and adds nobody; a name can be removed later'];
        };
        break;
    case 'about_shows_credits':
        $shown = $makeUser('shown');
        $hidden = $makeUser('hidden');
        credits_save_user($conn, $shown, 'Visible Tester');
        credits_save_user($conn, $hidden, 'Hidden Tester');
        $conn->query("UPDATE credits SET is_hidden = 1 WHERE user_id = {$hidden}");
        $page = 'login.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'Made by ANT<b>-</b>TEKK') && str_contains($html, 'Capstone adviser') && str_contains($html, 'Project Leader &amp; QA') && str_contains($html, 'Special thanks') && str_contains($html, 'To our pilot testers') && str_contains($html, 'And <b>you</b>, for visiting our site.') && str_contains($html, '<li>Visible Tester</li>') && !str_contains($html, 'Hidden Tester') && !str_contains($html, 'Chu Chu'),
            'About shows Made by ANT-TEKK, the adviser on their own, and thanks the pilot testers by name, leaving out hidden names'];
        break;
    case 'profile_row':
        $id = $makeUser('prof');
        credits_save_user($conn, $id, 'Profile Name');
        $signIn($id);
        $page = 'user/settings.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'Pilot tester credit') && str_contains($html, '<b>Profile Name</b>') && str_contains($html, 'form="credit-form"') && str_contains($html, 'id="credit-form"') && str_contains($html, 'value="remove"'),
            'Profile shows your credit name with Update and Remove'];
        break;
    case 'admin_edits_hides_removes':
        $id = $makeUser('mod');
        credits_save_user($conn, $id, 'Rude Name');
        $creditId = (int) credits_for_user($conn, $id)['id'];
        $_SESSION['admin'] = ['id' => $makeStaff('admin'), 'username' => "{$prefix}-admin", 'role' => 'admin', 'must_change_password' => 0];
        $post(['action' => 'save', 'id' => $creditId, 'display_name' => 'Kind Name', 'is_hidden' => '1']);
        $page = 'admin/credits.php';
        $testCheck = static function () use ($conn, $id, $creditId): array {
            $credit = credits_for_user($conn, $id);
            $logged = (int) $conn->query("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE action = 'credit_updated' AND entity_id = {$creditId}")->fetch_assoc()['n'];
            credits_save_user($conn, $id, 'Rude Again'); // the tester renames it: still hidden
            $stillHidden = (int) credits_for_user($conn, $id)['is_hidden'] === 1;
            $conn->query("DELETE FROM credits WHERE id = {$creditId}");
            return [$credit['display_name'] === 'Kind Name' && (int) $credit['is_hidden'] === 1 && $logged === 1 && $stillHidden,
                'an admin can rename and hide a tester\'s credit (audit-logged); a hidden credit stays hidden if the tester renames it'];
        };
        break;
    case 'admin_adds_special':
        $_SESSION['admin'] = ['id' => $makeStaff('admin'), 'username' => "{$prefix}-admin", 'role' => 'admin', 'must_change_password' => 0];
        $post(['action' => 'add_special', 'display_name' => 'Ms. Helper', 'note' => 'for testing the gate']);
        $page = 'admin/credits.php';
        $testCheck = static function () use ($conn): array {
            $row = $conn->query("SELECT display_name, note FROM credits WHERE kind = 'special' AND display_name = 'Ms. Helper'")->fetch_assoc();
            return [$row && $row['note'] === 'for testing the gate', 'admins add Special thanks with an optional note'];
        };
        break;
    case 'admin_page_needs_permission':
        $_SESSION['admin'] = ['id' => $makeStaff('drrm'), 'username' => "{$prefix}-drrm", 'role' => 'drrm', 'must_change_password' => 0];
        $page = 'admin/credits.php';
        $testCheck = static fn(string $html) => [!str_contains($html, 'id="testers"'), 'staff without "Manage users" cannot open Credits'];
        break;
    case 'managed_in_advanced_settings':
        $id = $makeUser('adv');
        credits_save_user($conn, $id, 'Popup Name');
        $_SESSION['admin'] = ['id' => $makeStaff('admin'), 'username' => "{$prefix}-admin", 'role' => 'admin', 'must_change_password' => 0];
        $_SESSION['flash']['ok'] = 'Saved Popup Name.';
        $_GET = ['credits' => 'open'];
        $page = 'admin/backup.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'id="credits-dialog"') && str_contains($html, 'data-open-now') && str_contains($html, 'value="Popup Name"')
            && preg_match('~<dialog[^>]*id="credits-dialog".*Saved Popup Name\..*</dialog>~s', $html) && !str_contains($html, 'href="credits.php"') && str_contains($html, 'data-credits-open'),
            'Credits are managed in a popup in Advanced settings (no sidebar link); after saving it opens again with the message inside'];
        break;
}
if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
