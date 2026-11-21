<?php
// Checks sex and accessibility / special assistance (includes/accessibility.php): the rules, saving in Profile, and
// what staff see, against synthetic users in a rolled-back transaction.
// Usage: php tests/accessibility.php            (runs every scenario in its own process)
//        php tests/accessibility.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['parse_rules', 'save_and_load_replace', 'summary_for_staff', 'profile_saves_and_clears', 'profile_year_level', 'profile_year_refused', 'profile_page_shows_year', 'profile_page_shows_fields', 'staff_see_summary', 'adviser_does_not_see_summary', 'counts_by_building'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} accessibility check(s) failed.\n" : "All accessibility checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zza11y' . bin2hex(random_bytes(3));

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn): void {
    while (ob_get_level() > 0) $testHtml .= (string) ob_get_clean();
    try {
        [$passed, $message] = $testCheck();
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

$makeUser = static function (string $name) use ($conn, $prefix): int {
    $username = "{$prefix}-{$name}";
    $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, email_verified_at) VALUES ('{$username}', 'x', 'Acc', 'Tester', '{$username}@example.test', '09170000000', 'BSIT', NOW())");
    return (int) $conn->insert_id;
};
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];
$page = null;

switch ($scenario) {
    case 'parse_rules':
        $cases = [
            'sex required at sign-up' => [accessibility_parse([], true)['error'] !== null, true],
            'sex optional in profile' => [accessibility_parse([], false)['error'], null],
            'box unticked keeps nothing' => [accessibility_parse(['sex' => 'male', 'needs' => ['pregnant']], true)['needs'], []],
            'ticked needs a choice' => [str_contains((string) accessibility_parse(['sex' => 'male', 'assistance' => '1'], true)['error'], 'Prefer not to say'), true],
            'prefer not stands alone' => [accessibility_parse(['sex' => 'female', 'assistance' => '1', 'needs' => ['pregnant', 'prefer_not']], true)['needs'], ['prefer_not']],
            'pwd needs a type' => [str_contains((string) accessibility_parse(['sex' => 'female', 'assistance' => '1', 'needs' => ['pwd']], true)['error'], 'type of disability'), true],
            'types only with pwd' => [accessibility_parse(['sex' => 'female', 'assistance' => '1', 'needs' => ['senior'], 'pwd_types' => ['visual']], true)['pwd'], []],
            'other text only with other' => [accessibility_parse(['sex' => 'female', 'assistance' => '1', 'needs' => ['senior'], 'assistance_other' => 'x'], true)['other'], ''],
            'other text too long' => [accessibility_parse(['sex' => 'female', 'assistance' => '1', 'needs' => ['other'], 'assistance_other' => str_repeat('a', ASSISTANCE_OTHER_MAX + 1)], true)['error'] !== null, true],
            'unknown sex refused' => [accessibility_parse(['sex' => 'robot'], true)['error'] !== null, true],
        ];
        $wrong = array_keys(array_filter($cases, static fn($case) => $case[0] !== $case[1]));
        $testCheck = static fn() => [!$wrong, 'parse rules: sex at sign-up, prefer-not alone, PWD needs a type, Other text only with Other' . ($wrong ? ' — wrong: ' . implode(', ', $wrong) : '')];
        break;
    case 'save_and_load_replace':
        $id = $makeUser('a');
        accessibility_save($conn, $id, accessibility_parse(['sex' => 'female', 'assistance' => '1', 'needs' => ['pwd', 'pregnant'], 'pwd_types' => ['physical', 'visual']], true));
        $first = accessibility_load($conn, $id);
        accessibility_save($conn, $id, accessibility_parse(['sex' => 'female', 'assistance' => '1', 'needs' => ['senior']], true));
        $second = accessibility_load($conn, $id);
        $rows = (int) $conn->query("SELECT COUNT(*) AS n FROM user_accessibility WHERE user_id = {$id}")->fetch_assoc()['n'];
        $testCheck = static fn() => [$first['needs'] === ['pwd', 'pregnant'] && $first['pwd'] === ['visual', 'physical'] && $second['needs'] === ['senior'] && $second['pwd'] === [] && $rows === 1,
            'saving replaces the old choices (no leftover rows) and loads them in list order'];
        break;
    case 'summary_for_staff':
        $summary = accessibility_summary(['sex' => 'male', 'needs' => ['pwd', 'other'], 'pwd' => ['deaf', 'speech'], 'other' => 'Uses a cane']);
        $none = accessibility_summary(['sex' => null, 'needs' => [], 'pwd' => [], 'other' => '']);
        $testCheck = static fn() => [$summary === 'PWD: Deaf or hard of hearing, Speech and language impairment · Other: Uses a cane' && $none === 'None given', 'staff see one readable line'];
        break;
    case 'profile_saves_and_clears':
        $id = $makeUser('p');
        accessibility_save($conn, $id, accessibility_parse(['sex' => 'male', 'assistance' => '1', 'needs' => ['mobility_temp']], true));
        $_SESSION['user'] = ['id' => $id, 'username' => "{$prefix}-p"];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        // The whole Profile form, with the assistance box now unticked: the needs are removed, sex changes.
        $_POST = ['first_name' => 'Acc', 'last_name' => 'Tester', 'no_middle_name' => '1', 'email' => "{$prefix}-p@example.test", 'phone' => '09170000000',
            'department_course' => 'BSIT', 'year_level' => '2', 'rfid_supported' => '0', 'ui_theme' => 'light', 'sex' => 'prefer_not'];
        $page = 'user/settings.php';
        $testCheck = static function () use ($conn, $id): array {
            $data = accessibility_load($conn, $id);
            return [$data['sex'] === 'prefer_not' && $data['needs'] === [] && empty($_SESSION['flash']['error']), 'Profile saves sex, and unticking the assistance box removes the needs'];
        };
        break;
    case 'profile_year_level':
    case 'profile_year_refused':
        // Students update their year level in Profile (1st to 5th year, as at sign-up); anything else is refused.
        $id = $makeUser('y');
        $conn->query("UPDATE users SET year_level = 1 WHERE id = {$id}");
        $_SESSION['user'] = ['id' => $id, 'username' => "{$prefix}-y"];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $year = $scenario === 'profile_year_level' ? '3' : '7';
        $_POST = ['first_name' => 'Acc', 'last_name' => 'Tester', 'no_middle_name' => '1', 'email' => "{$prefix}-y@example.test", 'phone' => '09170000000',
            'department_course' => 'BSIT', 'year_level' => $year, 'rfid_supported' => '0', 'ui_theme' => 'light', 'sex' => 'prefer_not'];
        $page = 'user/settings.php';
        $testCheck = static function () use ($conn, $id, $scenario): array {
            $saved = (int) $conn->query("SELECT year_level FROM users WHERE id = {$id}")->fetch_row()[0];
            return $scenario === 'profile_year_level'
                ? [$saved === 3 && empty($_SESSION['flash']['error']), 'a student moves up to 3rd year in Profile']
                : [$saved === 1 && ($_SESSION['flash']['error'] ?? '') === 'Choose your year level.', 'a year level outside 1st to 5th is refused and nothing changes'];
        };
        break;
    case 'profile_page_shows_year':
        $id = $makeUser('w');
        $conn->query("UPDATE users SET year_level = 4 WHERE id = {$id}");
        $_SESSION['user'] = ['id' => $id, 'username' => "{$prefix}-w"];
        $page = 'user/settings.php';
        $testCheck = static fn(): array => [str_contains($GLOBALS['testHtml'], 'name="year_level"') && str_contains($GLOBALS['testHtml'], '<option value="4" selected>4th year</option>'),
            "Profile shows the student's saved year level"];
        break;
    case 'profile_page_shows_fields':
        $id = $makeUser('v');
        accessibility_save($conn, $id, accessibility_parse(['sex' => 'female', 'assistance' => '1', 'needs' => ['pwd'], 'pwd_types' => ['learning']], true));
        $_SESSION['user'] = ['id' => $id, 'username' => "{$prefix}-v"];
        $page = 'user/settings.php';
        $testCheck = static function (): array {
            $html = $GLOBALS['testHtml'];
            return [str_contains($html, 'id="accessibility"') && str_contains($html, 'name="sex" value="female" checked') && str_contains($html, 'name="pwd_types[]" value="learning" checked')
                && str_contains($html, 'accessibility-fields.js'), 'Profile shows the saved sex and assistance choices'];
        };
        break;
    case 'staff_see_summary':
        $id = $makeUser('s');
        accessibility_save($conn, $id, accessibility_parse(['sex' => 'male', 'assistance' => '1', 'needs' => ['senior']], true));
        $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-admin', 'x', 0, 'admin', 1)");
        $_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}-admin", 'role' => 'admin'];
        $_GET = ['id' => (string) $id];
        $page = 'admin/users.php';
        $testCheck = static fn() => [str_contains($GLOBALS['testHtml'], 'Sex and assistance') && str_contains($GLOBALS['testHtml'], 'Senior Citizen') && str_contains($GLOBALS['testHtml'], '>Male<'),
            'staff see the person\'s sex and assistance on the Users page'];
        break;
    case 'adviser_does_not_see_summary':
        // Privacy notice: only Admin, DRRM and Security see a person's sex and assistance; the adviser may open Users.
        $id = $makeUser('v');
        accessibility_save($conn, $id, accessibility_parse(['sex' => 'female', 'assistance' => '1', 'needs' => ['pregnant']], true));
        $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-adv', 'x', 0, 'adviser', 1)");
        $_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}-adv", 'role' => 'adviser'];
        $_GET = ['id' => (string) $id];
        $page = 'admin/users.php';
        $testCheck = static fn() => [str_contains($GLOBALS['testHtml'], 'user-manage-form') && !str_contains($GLOBALS['testHtml'], 'Sex and assistance') && !str_contains($GLOBALS['testHtml'], 'Pregnant'),
            'the adviser opens the person on the Users page without their sex and assistance'];
        break;
    case 'counts_by_building':
        // The data is ready for the heat maps: people needing assistance per building is one join.
        $conn->query("INSERT INTO campus_buildings (name, capacity, polygon_geojson) VALUES ('{$prefix} hall', 50, '{\"type\":\"Polygon\",\"coordinates\":[]}')");
        $building = (int) $conn->insert_id;
        foreach (['b1' => ['pwd'], 'b2' => ['pregnant'], 'b3' => ['prefer_not'], 'b4' => []] as $name => $needs) {
            $id = $makeUser($name);
            $conn->query("UPDATE users SET presence_building_id = {$building}, presence_area_at = NOW() WHERE id = {$id}");
            if ($needs) accessibility_save($conn, $id, accessibility_parse(['sex' => 'female', 'assistance' => '1', 'needs' => $needs, 'pwd_types' => ['physical']], true));
        }
        $count = (int) $conn->query("SELECT COUNT(DISTINCT u.id) AS n FROM users u JOIN user_accessibility a ON a.user_id = u.id AND a.kind = 'need' AND a.code <> 'prefer_not'
            WHERE u.presence_building_id = {$building}")->fetch_assoc()['n'];
        $testCheck = static fn() => [$count === 2, "people needing assistance in a building can be counted with one join (got {$count})"];
        break;
}

if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
