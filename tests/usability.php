<?php
// Checks the usability survey (System Usability Scale, includes/usability.php): scoring, the form rules, one answer
// per person, the Analytics summary and both portals' pages, against synthetic accounts in a rolled-back transaction.
// Usage: php tests/usability.php            (runs every scenario in its own process)
//        php tests/usability.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['scoring', 'favorite_feature', 'classic_answers_still_count', 'parse_rules', 'one_answer_per_person', 'summary_groups_and_items', 'user_page_saves', 'staff_page_saves', 'scanner_cannot_open', 'analytics_shows_score'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} usability check(s) failed.\n" : "All usability checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzsus' . bin2hex(random_bytes(3));
// Start from no answers (rolled back at the end).
$conn->query('DELETE FROM usability_responses');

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

$makeUser = static function (string $name, string $role = 'student') use ($conn, $prefix): int {
    $username = "{$prefix}-{$name}";
    $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role, email_verified_at) VALUES ('{$username}', 'x', 'Sus', 'Tester', '{$username}@example.test', '09170000000', 'BSIT', '{$role}', NOW())");
    return (int) $conn->insert_id;
};
$makeStaff = static function (string $name, string $role) use ($conn, $prefix): int {
    $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-{$name}', 'x', 0, '{$role}', 1)");
    return (int) $conn->insert_id;
};
// Best possible answers (score 100: every statement is positive) and the most neutral (score 50).
$best = array_fill(1, 10, 5);
// The same opinions given to the classic wording (version 1, even statements negative).
$classicBest = [1 => 5, 2 => 1, 3 => 5, 4 => 1, 5 => 5, 6 => 1, 7 => 5, 8 => 1, 9 => 5, 10 => 1];
$neutral = array_fill(1, 10, 3);
$post = static function (array $answers, string $comment = ''): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['action' => 'save_usability', 'q' => array_map('strval', $answers), 'comment' => $comment, '_csrf' => csrf_token()];
};
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];
$page = null;

switch ($scenario) {
    case 'scoring':
        $worst = array_fill(1, 10, 1);
        $testCheck = static fn() => [sus_score($best) === 100.0 && sus_score($worst) === 0.0 && sus_score($classicBest, 1) === 100.0 && sus_score(array_fill(1, 10, 3), 1) === 50.0 && count(array_filter(SUS_QUESTIONS, static fn($text) => preg_match('/\b(not|need someone|awkward|inconsistent|complicated than)\b/i', $text) && !str_contains($text, 'not complicated'))) === 0 && sus_score($neutral) === 50.0 && sus_grade(90) === 'Excellent' && sus_grade(68) === 'OK' && sus_grade(75) === 'Good' && sus_grade(20) === 'Awful',
            'all-positive SUS scores 0 to 100 (each answer − 1, × 2.5), classic answers keep their own scoring, with the usual grades'];
        break;
    case 'classic_answers_still_count':
        // An answer saved before the wording became all positive: same score, shown and averaged as today's wording.
        $id = $makeUser('classic');
        $conn->query("INSERT INTO usability_responses (respondent_type, respondent_id, role, answers, version, score) VALUES ('user', {$id}, 'student', '5151515151', 1, 100)");
        $saved = sus_load($conn, 'user', $id);
        $summary = sus_summary($conn, date('Y-m-d 00:00:00'), date('Y-m-d 00:00:00', strtotime('+1 day')));
        $testCheck = static fn() => [$saved['answers'] === array_fill(1, 10, 5) && $summary['mean'] === 100.0 && abs($summary['items'][1]['mean'] - 5) < 0.001 && $summary['items'][1]['positive'] === true,
            'answers to the old mixed wording keep their score, and read as today\'s all-positive wording in the form and the averages'];
        break;
    case 'favorite_feature':
        // The optional favourite: only the right list's choices count; it is saved, loaded and counted.
        $ok = sus_parse(['q' => $best, 'favorite_feature' => ['campus_map', 'alerts']], 'user');
        $wrongList = sus_parse(['q' => $best, 'favorite_feature' => ['occupancy', 'nonsense']], 'user');
        $staffOk = sus_parse(['q' => $best, 'favorite_feature' => ['occupancy']], 'staff');
        $a = $makeUser('fa');
        $b = $makeUser('fb');
        sus_save($conn, 'user', $a, 'student', $best, '', ['campus_map', 'alerts']);
        sus_save($conn, 'user', $b, 'student', $best, '', ['campus_map']);
        sus_save($conn, 'user', $makeUser('fc'), 'student', $best, '');
        $saved = sus_load($conn, 'user', $a);
        $summary = sus_summary($conn, date('Y-m-d 00:00:00'), date('Y-m-d 00:00:00', strtotime('+1 day')));
        $form = sus_form(null, 'feedback.php', 'user');
        $testCheck = static fn() => [$ok['favorite'] === ['campus_map', 'alerts'] && $wrongList['favorite'] === [] && $staffOk['favorite'] === ['occupancy'] && $saved['favorite'] === ['campus_map', 'alerts']
            && $summary['favoriteAnswers'] === 2 && $summary['favorites'][0]['label'] === 'Campus map & route to safety' && $summary['favorites'][0]['count'] === 2
            && count($summary['favorites']) === 2 && str_contains($form, 'Which features do you like most?') && str_contains($form, 'type="checkbox" name="favorite_feature[]"') && str_contains($form, 'value="campus_map"') && !str_contains($form, 'value="occupancy"'),
            'the optional favourite feature is checked against the right list, saved, loaded and counted for Analytics'];
        break;
    case 'parse_rules':
        $missing = sus_parse(['q' => [1 => 5]]);
        $outOfRange = sus_parse(['q' => array_replace($best, [3 => 9])]);
        $long = sus_parse(['q' => $best, 'comment' => str_repeat('a', SUS_COMMENT_MAX + 1)]);
        $ok = sus_parse(['q' => array_map('strval', $best), 'comment' => '  Nice  ']);
        $testCheck = static fn() => [isset($missing['error'], $outOfRange['error'], $long['error']) && $ok['answers'] === $best && $ok['comment'] === 'Nice',
            'all ten answers (1 to 5) are required and the comment has a limit'];
        break;
    case 'one_answer_per_person':
        $id = $makeUser('a');
        sus_save($conn, 'user', $id, 'student', $neutral, 'first');
        sus_save($conn, 'user', $id, 'student', $best, '');
        $rows = (int) $conn->query("SELECT COUNT(*) AS c FROM usability_responses WHERE respondent_type = 'user' AND respondent_id = {$id}")->fetch_assoc()['c'];
        $saved = sus_load($conn, 'user', $id);
        $testCheck = static fn() => [$rows === 1 && $saved['score'] === 100.0 && $saved['answers'] === $best && $saved['comment'] === '', 'answering again replaces the earlier answer (one per person)'];
        break;
    case 'summary_groups_and_items':
        foreach (range(1, 5) as $i) sus_save($conn, 'user', $makeUser("s{$i}"), 'student', $best, '');
        sus_save($conn, 'user', $makeUser('e1', 'employee'), 'employee', $neutral, '');
        $summary = sus_summary($conn, date('Y-m-d 00:00:00'), date('Y-m-d 00:00:00', strtotime('+1 day')));
        $groups = array_column($summary['groups'], null, 'key');
        $testCheck = static fn() => [$summary['responses'] === 6 && abs($summary['mean'] - (500 + 50) / 6) < 0.01 && $summary['median'] === 100.0 && $summary['aboveAverage'] === 5
            && $groups['student']['small'] === false && $groups['student']['mean'] === 100.0 && $groups['employee']['small'] === true && $summary['bands']['Excellent'] === 5 && $summary['bands']['Awful'] === 0
            && abs($summary['items'][0]['mean'] - (25 + 3) / 6) < 0.01 && $summary['sd'] !== null,
            'the summary has the mean, median, spread, grades, groups (small ones hidden) and each statement; got ' . json_encode([$summary['responses'], $summary['mean'], $summary['groups']])];
        break;
    case 'user_page_saves':
        $id = $makeUser('page');
        $_SESSION['user'] = ['id' => $id, 'username' => "{$prefix}-page"];
        $post($best, 'Easy to use');
        $page = 'user/feedback.php';
        $testCheck = static function () use ($conn, $id): array {
            $saved = sus_load($conn, 'user', $id);
            $role = (string) $conn->query("SELECT role FROM usability_responses WHERE respondent_type = 'user' AND respondent_id = {$id}")->fetch_assoc()['role'];
            return [$saved && $saved['score'] === 100.0 && $saved['comment'] === 'Easy to use' && $role === 'student' && str_contains($_SESSION['flash']['ok'] ?? '', 'Thank you'), 'a student answers the survey in the portal'];
        };
        break;
    case 'staff_page_saves':
        $id = $makeStaff('drrm', 'drrm');
        $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-drrm", 'role' => 'drrm', 'must_change_password' => 0];
        $post($neutral);
        $page = 'admin/feedback.php';
        $testCheck = static function () use ($conn, $id): array {
            $row = $conn->query("SELECT role, score FROM usability_responses WHERE respondent_type = 'staff' AND respondent_id = {$id}")->fetch_assoc();
            return [$row && $row['role'] === 'drrm' && (float) $row['score'] === 50.0, 'staff answer the survey in the admin portal'];
        };
        break;
    case 'scanner_cannot_open':
        $id = $makeStaff('gate', 'scanner');
        $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-gate", 'role' => 'scanner', 'must_change_password' => 0];
        $page = 'admin/feedback.php';
        $testCheck = static fn(string $html) => [trim($html) === '', 'a Scanner account is sent back to the scanner, not the survey'];
        break;
    case 'analytics_shows_score':
        foreach (range(1, 5) as $i) sus_save($conn, 'user', $makeUser("a{$i}"), 'student', $best, '');
        $_SESSION['admin'] = ['id' => $makeStaff('admin', 'admin'), 'username' => "{$prefix}-admin", 'role' => 'admin', 'must_change_password' => 0];
        $page = 'admin/analytics.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'System Usability Scale') && str_contains($html, '100.0') && str_contains($html, 'Excellent') && str_contains($html, 'Usability (SUS): 100.0 out of 100'),
            'Analytics shows the SUS score, its grade and a key finding'];
        break;
}
if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
