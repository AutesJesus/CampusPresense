<?php
// Checks the sign-in pages (login, admin login, registration, password reset, codes) in a rolled-back transaction.
// Usage: php tests/auth_pages.php            (runs every scenario in its own process)
//        php tests/auth_pages.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['register_claimed_rfid', 'register_shared_email', 'register_verified_email', 'register_email_case', 'register_staff_email', 'pages_render', 'login_success', 'login_wrong_password', 'admin_login_success', 'register_student', 'register_employee_with_card', 'register_keeps_input', 'reset_link_invalid', 'register_skips_code', 'unverified_login_signs_in', 'verify_code_signs_in', 'verify_wrong_code', 'code_reused_within_a_minute', 'unverified_sees_banner', 'verified_has_no_banner', 'verify_page_sends_code', 'verify_page_accepts_code', 'verify_page_refuses_wrong_code', 'register_needs_robot_check', 'register_honeypot_refused', 'register_too_fast_refused', 'login_check_after_two_wrong', 'register_saves_student_number', 'register_needs_student_number', 'register_student_number_taken', 'register_number_equal_to_username', 'login_with_student_number', 'student_number_login_keeps_typed_value', 'register_needs_terms', 'legal_pages_render',
    'register_saves_sex_and_assistance', 'register_needs_sex', 'register_photo_checked', 'register_pwd_needs_a_type', 'register_keeps_assistance_on_error', 'register_without_phone'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} sign-in page check(s) failed.\n" : "All sign-in page checks passed.\n");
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
$prefix = 'zzauth' . bin2hex(random_bytes(3));
$password = 'Correct horse battery 42!';
$hash = password_hash($password, PASSWORD_DEFAULT);

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn): void {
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
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

$userRow = static fn(string $username): ?array => $conn->query("SELECT * FROM users WHERE username = '" . $conn->real_escape_string($username) . "'")->fetch_assoc() ?: null;
$page = 'login.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];
$registration = static fn(array $overrides = []): array => $overrides + [
    'username' => "{$prefix}-new", 'password' => $password, 'first_name' => 'Reg', 'last_name' => 'Tester', 'middle_name' => 'Middle',
    'email' => "{$prefix}-new@example.test", 'phone' => '09170000000', 'department_course' => 'BSIT', 'requested_role' => 'student', 'year_level' => '2', 'rfid_supported' => '0',
    'cf-turnstile-response' => CAPTCHA_TEST_TOKEN, 'accept_terms' => '1', 'sex' => 'female',
    'id_number' => '2026-' . strtoupper(substr($prefix, -6)),
];

switch ($scenario) {
    case 'register_claimed_rfid':
        $card = strtoupper($prefix) . '-CARD';
        $existingName = $prefix . '-owner';
        $existingEmail = $existingName . '@example.test';
        $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, rfid_number) VALUES (?, ?, 'Card', 'Owner', ?, '', 'BSIT', ?)");
        $stmt->bind_param('ssss', $existingName, $hash, $existingEmail, $card);
        $stmt->execute();
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration(['rfid_supported' => '1', 'rfid_number' => '  ' . strtolower($card) . '  ']);
        $testCheck = static function () use ($userRow, $prefix, $existingName, $card): array {
            return [$userRow($prefix . '-new') === null && $userRow($existingName)['rfid_number'] === $card
                && ($_SESSION['flash']['error'] ?? '') === RFID_CLAIMED_MESSAGE,
                'registration refuses a claimed card without changing its owner'];
        };
        break;
    case 'register_shared_email':
    case 'register_verified_email':
    case 'register_email_case':
    case 'register_staff_email':
        $sharedEmail = $prefix . '-shared@example.test';
        $existingName = $prefix . '-existing';
        $existingHash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES (?, ?, 'Existing', 'Person', ?, '', 'BSIT')");
        $stmt->bind_param('sss', $existingName, $existingHash, $sharedEmail); $stmt->execute();
        if ($scenario === 'register_verified_email') $conn->query("UPDATE users SET email_verified_at = NOW() WHERE username = '{$existingName}'");
        if ($scenario === 'register_staff_email') {
            $conn->query("DELETE FROM users WHERE username = '{$existingName}'");
            $stmt = $conn->prepare("INSERT INTO admins (username, password_hash, email) VALUES (?, ?, ?)");
            $stmt->bind_param('sss', $existingName, $existingHash, $sharedEmail); $stmt->execute();
        }
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration(['email' => $scenario === 'register_email_case' ? strtoupper($sharedEmail) : $sharedEmail]);
        $testCheck = static function () use ($userRow, $prefix): array {
            $created = $userRow($prefix . '-new');
            return [$created === null && str_contains($_SESSION['flash']['error'] ?? '', 'email is already registered'), 'registration rejects an email already used by a campus or staff account'];
        };
        break;
    case 'pages_render':
        // Render each page into its own buffer (pages are plain PHP templates without exits on GET).
        $outputs = [];
        foreach (['login.php', 'register.php', 'forgot_password.php', 'reset_password.php', 'admin/login.php'] as $file) {
            $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $file;
            ob_start();
            (static function () use ($file, $conn): void { require __DIR__ . '/../' . $file; })();
            $outputs[$file] = (string) ob_get_clean();
        }
        $testCheck = static function () use ($outputs): array {
            $ok = str_contains($outputs['login.php'], 'name="username"') && str_contains($outputs['login.php'], 'name="password"') && str_contains($outputs['login.php'], 'auth-shell')
                && str_contains($outputs['register.php'], 'name="requested_role" value="employee"') && str_contains($outputs['register.php'], 'name="rfid_supported" value="1"') && str_contains($outputs['register.php'], 'name="year_level"')
                && str_contains($outputs['forgot_password.php'], 'name="email"') && str_contains($outputs['reset_password.php'], 'invalid or has expired')
                && str_contains($outputs['admin/login.php'], 'auth-admin') && str_contains($outputs['admin/login.php'], 'name="_csrf"')
                && !str_contains(implode('', $outputs), '<!doctype html><html');
            return [$ok, 'every sign-in page renders the new layout with its form fields'];
        };
        $page = null;
        break;
    case 'login_success':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, email_verified_at) VALUES ('{$prefix}', '{$hash}', 'Log', 'In', '{$prefix}@example.test', '0', 'Test', NOW())");
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['username' => $prefix, 'password' => $password];
        $testCheck = static fn() => [($_SESSION['user']['username'] ?? '') === $prefix, 'the right username and password sign the user in'];
        break;
    case 'login_wrong_password':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$prefix}', '{$hash}', 'Log', 'In', '{$prefix}@example.test', '0', 'Test')");
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['username' => $prefix, 'password' => 'wrong password here'];
        $testCheck = static fn() => [empty($_SESSION['user']) && str_contains($_SESSION['flash']['error'] ?? '', 'Invalid username or password'), 'a wrong password is refused with a clear message'];
        break;
    case 'admin_login_success':
        $conn->query("INSERT INTO admins (username, password_hash, must_change_password) VALUES ('{$prefix}-admin', '{$hash}', 0)");
        $page = 'admin/login.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['username' => "{$prefix}-admin", 'password' => $password];
        $testCheck = static fn() => [($_SESSION['admin']['username'] ?? '') === "{$prefix}-admin", 'an administrator can sign in to the console'];
        break;
    case 'register_student':
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration();
        $testCheck = static function () use ($userRow, $prefix): array {
            $user = $userRow("{$prefix}-new");
            return [$user && $user['account_role'] === 'student' && $user['role_request_status'] === 'approved' && (int) $user['year_level'] === 2 && $user['rfid_number'] === null && str_contains($_SESSION['flash']['ok'] ?? '', 'student account is ready')
                && $user['terms_version'] === LEGAL_VERSION && $user['terms_accepted_at'] !== null,
                'a student registers without a card and can sign in right away (and their terms acceptance is recorded)'];
        };
        break;
    case 'register_without_phone':
        // The phone number is optional: an account without one is created (texts just aren't sent to it).
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration(['phone' => '']);
        $testCheck = static function () use ($userRow, $prefix): array {
            $user = $userRow("{$prefix}-new");
            return [$user !== null && $user['phone'] === '' && str_contains($_SESSION['flash']['ok'] ?? '', 'account is ready'), 'signing up without a phone number works'];
        };
        break;
    case 'register_employee_with_card':
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $card = strtoupper($prefix) . 'CARD';
        $_POST = $registration(['requested_role' => 'employee', 'department_course' => 'Engineering', 'year_level' => '', 'rfid_supported' => '1', 'rfid_number' => $card, 'no_middle_name' => '1', 'middle_name' => '']);
        $testCheck = static function () use ($userRow, $prefix, $card): array {
            $user = $userRow("{$prefix}-new");
            return [$user && $user['requested_role'] === 'employee' && $user['role_request_status'] === 'pending' && $user['rfid_number'] === $card && (int) $user['has_middle_name'] === 0,
                'an employee registration with a card number waits for approval'];
        };
        break;
    case 'register_saves_sex_and_assistance':
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration(['sex' => 'male', 'assistance' => '1', 'needs' => ['pwd', 'other', 'nonsense'], 'pwd_types' => ['visual', 'deaf', 'bogus'], 'assistance_other' => '  Needs   help on stairs ']);
        $testCheck = static function () use ($userRow, $prefix, $conn): array {
            $user = $userRow("{$prefix}-new");
            $data = $user ? accessibility_load($conn, (int) $user['id']) : null;
            return [$data && $data['sex'] === 'male' && $data['needs'] === ['pwd', 'other'] && $data['pwd'] === ['visual', 'deaf'] && $data['other'] === 'Needs help on stairs',
                'sign-up saves sex, the assistance needs, several disability types and the "Other" text (unknown values dropped)'];
        };
        break;
    case 'register_photo_checked':
        // A photo that is not an image is refused (nothing is created); the form takes files and shows the picker.
        $fake = tempnam(sys_get_temp_dir(), 'zzph');
        file_put_contents($fake, 'not an image');
        $_FILES = ['profile_picture' => ['name' => 'me.jpg', 'type' => 'image/jpeg', 'tmp_name' => $fake, 'error' => UPLOAD_ERR_OK, 'size' => 12]];
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration();
        $form = (string) file_get_contents(__DIR__ . '/../register.php');
        $testCheck = static fn() => [$userRow("{$prefix}-new") === null && str_contains($_SESSION['flash']['error'] ?? '', 'Choose a JPG, PNG, or WebP image')
            && str_contains($form, 'enctype="multipart/form-data"') && str_contains($form, 'name="profile_picture"'),
            'sign-up has an optional profile photo; a file that is not a picture is refused and no account is made'];
        break;
    case 'register_needs_sex':
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration(['sex' => '']);
        $testCheck = static fn() => [$userRow("{$prefix}-new") === null && str_contains($_SESSION['flash']['error'] ?? '', 'Male, Female or Prefer not to say'), 'sign-up asks for sex (Male, Female or Prefer not to say)'];
        break;
    case 'register_pwd_needs_a_type':
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration(['assistance' => '1', 'needs' => ['pwd']]);
        $testCheck = static fn() => [$userRow("{$prefix}-new") === null && str_contains($_SESSION['flash']['error'] ?? '', 'type of disability'), 'ticking PWD needs at least one type of disability'];
        break;
    case 'register_keeps_assistance_on_error':
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration(['password' => 'short', 'sex' => 'prefer_not', 'assistance' => '1', 'needs' => ['pregnant', 'senior']]);
        $testCheck = static function (): array {
            $kept = $_SESSION['old']['accessibility'] ?? [];
            return [($kept['sex'] ?? '') === 'prefer_not' && ($kept['needs'] ?? []) === ['pregnant', 'senior'], 'after a mistake elsewhere, the sex and assistance choices are kept for the next try'];
        };
        break;
    case 'register_keeps_input':
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration(['password' => 'short']);
        $testCheck = static function () use ($userRow, $prefix): array {
            return [$userRow("{$prefix}-new") === null && str_contains($_SESSION['flash']['error'] ?? '', '8 and 72') && ($_SESSION['old']['email'] ?? '') === "{$prefix}-new@example.test",
                'a too-short password is refused and the other entries are kept for the next try'];
        };
        break;
    case 'reset_link_invalid':
        $page = 'reset_password.php';
        $_GET = ['token' => str_repeat('a', 64)];
        $testCheck = static fn() => [str_contains($GLOBALS['testHtml'], 'invalid or has expired') && str_contains($GLOBALS['testHtml'], 'Request a new link'), 'an unknown reset link explains itself and offers a new one'];
        break;
    case 'register_skips_code':
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration();
        $testCheck = static function () use ($userRow, $prefix): array {
            $user = $userRow("{$prefix}-new");
            return [$user && $user['email_verified_at'] === null && empty($_SESSION['pending_verify_user']) && ($GLOBALS['campus_mail_outbox'] ?? []) === []
                && str_contains($_SESSION['flash']['ok'] ?? '', 'You can now sign in'),
                'signing up sends no code: the account is ready to sign in, with its email still unverified'];
        };
        break;
    case 'unverified_login_signs_in':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$prefix}', '{$hash}', 'Log', 'In', '{$prefix}@example.test', '0', 'Test')");
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['username' => $prefix, 'password' => $password];
        $testCheck = static fn() => [($_SESSION['user']['username'] ?? '') === $prefix && empty($_SESSION['pending_verify_user']) && ($GLOBALS['campus_mail_outbox'] ?? []) === [],
            'an unverified email no longer stops sign-in (the portal asks to verify instead)'];
        break;
    case 'unverified_sees_banner':
    case 'verified_has_no_banner':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, email_verified_at) VALUES ('{$prefix}', '{$hash}', 'Ban', 'Ner', '{$prefix}@example.test', '0', 'Test', " . ($scenario === 'verified_has_no_banner' ? 'NOW()' : 'NULL') . ")");
        $_SESSION['user'] = ['id' => (int) $conn->insert_id, 'username' => $prefix, 'first_name' => 'Ban', 'last_name' => 'Ner'];
        $page = 'user/dashboard.php';
        $testCheck = $scenario === 'unverified_sees_banner'
            ? static fn() => [str_contains($GLOBALS['testHtml'], 'class="verify-banner"') && str_contains($GLOBALS['testHtml'], 'verify_email.php?purpose=verify'), 'signed in with an unverified email: a bar at the top links to "Verify now"']
            : static fn() => [str_contains($GLOBALS['testHtml'], 'Good ') && !str_contains($GLOBALS['testHtml'], 'class="verify-banner"'), 'a verified email shows no bar'];
        break;
    case 'verify_page_sends_code':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$prefix}', '{$hash}', 'Ver', 'Ify', '{$prefix}@example.test', '0', 'Test')");
        $_SESSION['user'] = ['id' => (int) $conn->insert_id, 'username' => $prefix];
        $_GET = ['purpose' => 'verify'];
        $page = 'user/verify_email.php';
        $testCheck = static fn() => [count($GLOBALS['campus_mail_outbox'] ?? []) === 1 && preg_match('/code is \d{6}/', $GLOBALS['campus_mail_outbox'][0]['body'])
            && str_contains($_SESSION['flash']['ok'] ?? '', '6-digit code'), 'opening "Verify now" emails a 6-digit code (captured, not really sent)'];
        break;
    case 'verify_page_accepts_code':
    case 'verify_page_refuses_wrong_code':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$prefix}', '{$hash}', 'Ver', 'Ify', '{$prefix}@example.test', '0', 'Test')");
        $id = (int) $conn->insert_id;
        $_SESSION['user'] = ['id' => $id, 'username' => $prefix];
        campus_email_code($conn, $id, "{$prefix}@example.test", 'verify_email', 'Verify', 'Verify');
        preg_match('/code is (\d{6})/', $GLOBALS['campus_mail_outbox'][0]['body'] ?? '', $match);
        $code = $match[1] ?? '000000';
        $_GET = ['purpose' => 'verify'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['_csrf' => csrf_token(), 'code' => $scenario === 'verify_page_accepts_code' ? $code : str_pad((string) (((int) $code + 1) % 1000000), 6, '0', STR_PAD_LEFT)];
        $page = 'user/verify_email.php';
        $testCheck = $scenario === 'verify_page_accepts_code'
            ? static fn() => [$userRow($prefix)['email_verified_at'] !== null && str_contains($_SESSION['flash']['ok'] ?? '', 'verified'), 'the right code verifies the email']
            : static fn() => [$userRow($prefix)['email_verified_at'] === null && str_contains($_SESSION['flash']['error'] ?? '', 'invalid or expired'), 'a wrong code is refused and nothing is verified'];
        break;
    case 'verify_code_signs_in':
    case 'verify_wrong_code':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$prefix}', '{$hash}', 'Ver', 'Ify', '{$prefix}@example.test', '0', 'Test')");
        $id = (int) $conn->insert_id;
        campus_start_email_verification($conn, $id, "{$prefix}@example.test");
        preg_match('/code is (\d{6})/', $GLOBALS['campus_mail_outbox'][0]['body'] ?? '', $match);
        $code = $match[1] ?? '000000';
        $page = 'verify_account.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'verify', 'code' => $scenario === 'verify_code_signs_in' ? $code : str_pad((string) (((int) $code + 1) % 1000000), 6, '0', STR_PAD_LEFT)];
        $testCheck = $scenario === 'verify_code_signs_in'
            ? static fn() => [($_SESSION['user']['id'] ?? 0) === $id && $userRow($prefix)['email_verified_at'] !== null && empty($_SESSION['pending_verify_user']), 'the right code verifies the email and signs the user in']
            : static fn() => [empty($_SESSION['user']) && $userRow($prefix)['email_verified_at'] === null && str_contains($_SESSION['flash']['error'] ?? '', "isn't right"), 'a wrong code is refused and nothing is verified'];
        break;
    case 'register_needs_robot_check':
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration(['cf-turnstile-response' => '']);
        $testCheck = static fn() => [$userRow("{$prefix}-new") === null && str_contains($_SESSION['flash']['error'] ?? '', 'not a robot') && ($_SESSION['old']['email'] ?? '') === "{$prefix}-new@example.test",
            'registering without the robot check is refused, and the typed details are kept'];
        break;
    case 'register_honeypot_refused':
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration(['cp_hp' => 'http://spam.example']);
        $testCheck = static fn() => [$userRow("{$prefix}-new") === null && !empty($_SESSION['flash']['error']), 'a bot that fills in the hidden field is refused'];
        break;
    case 'register_too_fast_refused':
        $_SESSION['captcha_form_shown']['register'] = time();
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration();
        $testCheck = static fn() => [$userRow("{$prefix}-new") === null && str_contains($_SESSION['flash']['error'] ?? '', 'very fast'), 'a form sent back within 2 seconds of being shown is refused'];
        break;
    case 'login_check_after_two_wrong':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, email_verified_at) VALUES ('{$prefix}', '{$hash}', 'Log', 'In', '{$prefix}@example.test', '0', 'Test', NOW())");
        $_SERVER['REMOTE_ADDR'] = '203.0.113.77';
        $wrong = $conn->prepare("INSERT INTO authentication_attempts (account_type, username, ip_address, succeeded) VALUES ('user', ?, '203.0.113.77', 0)");
        foreach ([1, 2] as $n) { $wrong->bind_param('s', $prefix); $wrong->execute(); }
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['username' => $prefix, 'password' => $password];
        $testCheck = static fn() => [empty($_SESSION['user']) && !empty($_SESSION['captcha_login']['user']) && str_contains($_SESSION['flash']['error'] ?? '', 'not a robot')
            && auth_guard_status($conn, 'user', $prefix)['failures'] === 2, 'after 2 wrong passwords, signing in needs the robot check (and a missing check is not counted as a wrong password)'];
        break;
    case 'register_saves_student_number':
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration(['id_number' => ' 2026 - ab12 ']);
        $testCheck = static fn() => [($userRow("{$prefix}-new")['id_number'] ?? null) === '2026-AB12', 'the student number is saved, tidied up (no spaces, capitals)'];
        break;
    case 'register_needs_student_number':
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration(['id_number' => '']);
        $testCheck = static fn() => [$userRow("{$prefix}-new") === null && str_contains($_SESSION['flash']['error'] ?? '', 'student number'), 'students must give their student number'];
        break;
    case 'register_student_number_taken':
        $conn->query("INSERT INTO users (username, id_number, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$prefix}-other', '2026-TAKEN1', 'x', 'Oth', 'Er', '{$prefix}-other@example.test', '0', 'Test')");
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration(['id_number' => '2026-taken1']);
        $testCheck = static fn() => [$userRow("{$prefix}-new") === null && str_contains($_SESSION['flash']['error'] ?? '', 'already registered'), 'a student number can only belong to one account'];
        break;
    case 'register_number_equal_to_username':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$prefix}-other', 'x', 'Oth', 'Er', '{$prefix}-other@example.test', '0', 'Test')");
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration(['id_number' => strtoupper("{$prefix}-other")]);
        $testCheck = static fn() => [$userRow("{$prefix}-new") === null && !empty($_SESSION['flash']['error']), "a student number may not equal someone's username (both work for sign-in)"];
        break;
    case 'login_with_student_number':
        $conn->query("INSERT INTO users (username, id_number, password_hash, first_name, last_name, email, phone, department_course, email_verified_at) VALUES ('{$prefix}', '2026-LOG1N', '{$hash}', 'Log', 'In', '{$prefix}@example.test', '0', 'Test', NOW())");
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['username' => ' 2026-log1n ', 'password' => $password];
        $testCheck = static fn() => [($_SESSION['user']['username'] ?? '') === $prefix, 'signing in with the student number works (spaces and letter case ignored)'];
        break;
    case 'student_number_login_keeps_typed_value':
        $conn->query("INSERT INTO users (username, id_number, password_hash, first_name, last_name, email, phone, department_course, email_verified_at) VALUES ('{$prefix}', '2026-K33P', '{$hash}', 'Kee', 'P', '{$prefix}@example.test', '0', 'Test', NOW())");
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['username' => '2026-K33P', 'password' => 'wrong password here'];
        $testCheck = static fn() => [($_SESSION['auth_last_username']['user'] ?? '') === '2026-K33P' && auth_guard_status($conn, 'user', $prefix)['failures'] === 1,
            'a wrong password typed with a student number refills the student number (never revealing the username) and counts against the account'];
        break;
    case 'register_needs_terms':
        $page = 'register.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $registration();
        unset($_POST['accept_terms']);
        $testCheck = static fn() => [$userRow("{$prefix}-new") === null && str_contains($_SESSION['flash']['error'] ?? '', 'Terms and Conditions') && ($_SESSION['old']['username'] ?? '') === "{$prefix}-new",
            'registering without accepting the terms is refused, and the typed details are kept'];
        break;
    case 'legal_pages_render':
        $outputs = [];
        ob_start();
        require __DIR__ . '/../register.php';
        $outputs['register.php'] = (string) ob_get_clean();
        $page = null;
        $testCheck = static fn() => [substr_count($outputs['register.php'], 'id="info-dialog"') === 1
            && str_contains($outputs['register.php'], 'Terms and Conditions') && str_contains($outputs['register.php'], LEGAL_VERSION)
            && str_contains($outputs['register.php'], 'RA 10173') && str_contains($outputs['register.php'], 'Cyrel Nieva')
            && str_contains($outputs['register.php'], 'name="accept_terms"') && str_contains($outputs['register.php'], 'data-info-open="terms"') && str_contains($outputs['register.php'], 'data-info-open="privacy"'),
            'registration has a required checkbox whose links open the Terms / Privacy / About popup (included once)'];
        break;
    case 'code_reused_within_a_minute':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('{$prefix}', '{$hash}', 'Re', 'Use', '{$prefix}@example.test', '0', 'Test')");
        $id = (int) $conn->insert_id;
        $first = campus_start_email_verification($conn, $id, "{$prefix}@example.test");
        $second = campus_start_email_verification($conn, $id, "{$prefix}@example.test");
        $page = null;
        $testCheck = static fn() => [$first && $second && count($GLOBALS['campus_mail_outbox'] ?? []) === 1, 'signing in right after signing up reuses the code instead of failing the one-minute limit'];
        break;
}
if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
