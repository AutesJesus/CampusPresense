<?php
// Exercises admin/users.php against synthetic accounts inside a transaction that is always rolled back.
// Usage: php tests/user_management.php            (runs every scenario in its own process)
//        php tests/user_management.php <scenario> (internal: one page request per process)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['update_claimed_rfid', 'create_claimed_rfid', 'filter_temporary', 'update_temporary', 'add_temporary', 'add_temporary_back_to_page', 'delete_temporary', 'add_temporary_logs_entry', 'add_temporary_later_uses_todays_taps', 'add_temporary_refused', 'assign_temporary_moves_taps', 'delete_scan_removes_tap', 'list_search', 'filter_role', 'filter_no_rfid', 'filter_banned', 'sort_last_scan', 'sort_newest', 'dialog', 'update_profile', 'bulk_flag', 'set_status', 'delete_guard', 'create_user', 'create_user_duplicate'];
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
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} user management check(s) failed.\n" : "All user management checks passed.\n");
    exit($failed ? 1 : 0);
}

if (!in_array($scenario, $scenarios, true)) {
    fwrite(STDERR, "Unknown scenario {$scenario}\n");
    exit(2);
}

require_once __DIR__ . '/../includes/init.php';

$testPrefix = 'zz-uitest-' . bin2hex(random_bytes(3));
$conn->begin_transaction();
// App code nests savepoints inside this instead of committing it (see db_begin()).
$GLOBALS['campus_db_outer_transaction'] = true;

$testHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
$insertAdmin = $conn->prepare('INSERT INTO admins (username, password_hash, must_change_password) VALUES (?, ?, 0)');
$testAdminName = $testPrefix . '-admin';
$insertAdmin->bind_param('ss', $testAdminName, $testHash);
$insertAdmin->execute();
$_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => $testAdminName, 'must_change_password' => 0];
$insertAdmin->close();

$testUserIds = [];
$insertUser = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, rfid_number, account_role) VALUES (?, ?, ?, ?, ?, '0000000000', 'Test Department', ?, ?)");
foreach ([['alpha', 'Alpha', 'student', true], ['bravo', 'Bravo', 'employee', false]] as [$suffix, $first, $role, $hasCard]) {
    $username = $testPrefix . '-' . $suffix;
    $email = $username . '@example.test';
    $rfid = $hasCard ? strtoupper($testPrefix) . '-CARD' : null;
    $last = 'Tester';
    $insertUser->bind_param('sssssss', $username, $testHash, $first, $last, $email, $rfid, $role);
    $insertUser->execute();
    $testUserIds[$suffix] = (int) $conn->insert_id;
}
$insertUser->close();

function test_fetch_user(mysqli $conn, int $id): ?array
{
    $stmt = $conn->prepare('SELECT first_name, account_role, year_level, is_banned, is_flagged, flag_note FROM users WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
// Saves end with redirect()'s exit, so verification and rollback happen in a shutdown hook.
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

$alphaName = $testPrefix . '-alpha';
$bravoName = $testPrefix . '-bravo';
$shows = static fn(string $needle): bool => str_contains($GLOBALS['testHtml'], $needle);
$_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/users.php';
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['q' => $testPrefix];
$_POST = [];
$testPost = static function (array $fields) use ($testPrefix): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_GET = [];
    $_POST = $fields + ['return_query' => 'q=' . $testPrefix];
};

switch ($scenario) {
    case 'update_claimed_rfid':
        $id = $testUserIds['bravo'];
        $card = strtoupper($testPrefix) . '-CARD';
        $testPost(['action' => 'update_user', 'user_id' => (string) $id, 'username' => $bravoName, 'first_name' => 'Changed', 'middle_name' => '', 'last_name' => 'Tester', 'phone' => '', 'department_course' => 'Test Department', 'rfid_number' => $card, 'account_role' => 'employee']);
        $testCheck = static function () use ($conn, $id): array {
            $saved = $conn->query("SELECT first_name, rfid_number FROM users WHERE id = {$id}")->fetch_assoc();
            return [$saved['first_name'] === 'Bravo' && $saved['rfid_number'] === null
                && ($_SESSION['flash']['error'] ?? '') === RFID_CLAIMED_MESSAGE,
                'staff cannot assign a claimed RFID or partially save the profile'];
        };
        break;
    case 'create_claimed_rfid':
        $newName = $testPrefix . '-new';
        $testPost(['action' => 'create_user', 'account_role' => 'employee', 'first_name' => 'Zz', 'middle_name' => '', 'last_name' => 'Added', 'department_course' => PROGRAMS_OFFICE,
            'id_number' => '', 'rfid_number' => strtoupper($testPrefix) . '-CARD', 'username' => $newName, 'phone' => '', 'email' => $newName . '@example.test', 'temp_password' => 'temp-pass-1234']);
        $testCheck = static function () use ($conn, $newName): array {
            return [(int) $conn->query("SELECT COUNT(*) FROM users WHERE username = '{$newName}'")->fetch_row()[0] === 0
                && ($_SESSION['flash']['error'] ?? '') === RFID_CLAIMED_MESSAGE,
                'staff account creation refuses an RFID already claimed by another user'];
        };
        break;
    case 'filter_temporary':
    case 'update_temporary':
        $temporaryCard = $testPrefix . 'TEMP';
        $temporaryScan = scan_record($conn, (int) current_admin()['id'], $temporaryCard, 'auto', 'entry', 'Main Gate');
        temporary_card_save($conn, $temporaryScan['id'], 'Temporary Directory Person', '2026-TEMP');
        $_GET['status'] = 'temporary';
        if ($scenario === 'update_temporary') {
            $testPost(['action' => 'save_temporary', 'scan_id' => $temporaryScan['id'], 'full_name' => 'Edited Temporary Person', 'student_id' => '2026-EDIT', 'course' => 'BSIT', 'year_level' => '2', 'sex' => 'female']);
            $_GET['status'] = 'temporary';
            $testCheck = static fn() => [temporary_card_profile($conn, $temporaryCard)['full_name'] === 'Edited Temporary Person' && temporary_card_profile($conn, $temporaryCard)['course'] === 'BSIT'
                && str_contains($_SESSION['flash']['ok'] ?? '', 'updated'), 'temporary edits use the shared User Management handler'];
        } else {
            $testCheck = static function () use ($shows, $alphaName): array {
                $html = $GLOBALS['testHtml'];
                preg_match('~<nav class="user-status-chips".*?</nav>~s', $html, $nav);
                return [$shows('Temporary Directory Person') && !$shows($alphaName)
                    && $shows('data-add-user-open') && $shows('data-programs-open')
                    && substr_count($html, 'class="user-status-chips"') === 1
                    && substr_count($nav[0] ?? '', 'data-ajax-link') === 6
                    && str_contains($nav[0] ?? '', 'is-active') && $shows('data-temporary-photo'),
                    'temporary users share the header, all six AJAX tabs and photo editor'];
            };
        }
        break;
    case 'add_temporary':
        // Add temporary user from a card number (Dashboard / User Management): RFID only, recognized from the next tap.
        $temporaryCard = $testPrefix . 'NEWTEMP';
        $testPost(['action' => 'add_temporary', 'rfid_number' => " {$temporaryCard} ", 'full_name' => 'Added Temporary Person', 'student_id' => '2026-NEW', 'course' => 'BSIT', 'year_level' => '3', 'sex' => 'male']);
        $_GET['status'] = 'temporary';
        $testCheck = static function () use ($conn, $temporaryCard): array {
            $profile = temporary_card_profile($conn, $temporaryCard);
            $tap = scan_record($conn, (int) current_admin()['id'], $temporaryCard, 'auto', 'entry', 'Main Gate');
            return [$profile && $profile['course'] === 'BSIT' && (int) $profile['year_level'] === 3 && $profile['sex'] === 'male' && str_contains($_SESSION['flash']['ok'] ?? '', 'Temporary user added')
                && $tap['result'] === 'recognized' && $tap['direction'] === 'entry' && $tap['user']['first_name'] === 'Added Temporary Person',
                'a temporary user added from a card number (course, year, gender) is recognized at the gate'];
        };
        break;
    case 'add_temporary_back_to_page':
        // Added from the RFID Scanner: staff go back there with the result, not to User Management.
        $fromScanner = $testPrefix . 'FROMSCAN';
        $testPost(['action' => 'add_temporary', 'rfid_number' => $fromScanner, 'full_name' => 'Scanner Added', 'student_id' => '2026-SCAN', 'course' => 'BSIT', 'year_level' => '2', 'sex' => 'female', 'temporary_back' => 'scanner.php']);
        $_GET['status'] = 'temporary';
        $testCheck = static function () use ($conn, $fromScanner): array {
            $notice = $_SESSION['temporary_notice'] ?? null;
            return [temporary_card_profile($conn, $fromScanner) && is_array($notice) && $notice[0] === 'ok' && str_contains($notice[1], 'Temporary user added')
                && !isset($_SESSION['flash']['ok']),
                'a temporary user added from the RFID Scanner sends staff back to the scanner with the result'];
        };
        break;
    case 'delete_temporary':
        // Delete from the Temporary Users list: the person is gone, the card is unknown again, past taps stay as taps of the card.
        $deleteCard = $testPrefix . 'DELTEMP';
        temporary_user_create($conn, $deleteCard, ['full_name' => 'Delete Me', 'student_id' => '2026-DEL', 'course' => 'BSIT', 'year_level' => '1', 'sex' => 'male']);
        $deleteId = (int) temporary_card_profile($conn, $deleteCard)['id'];
        $deleteTap = (int) scan_record($conn, (int) current_admin()['id'], $deleteCard, 'auto', 'entry', 'Main Gate')['id'];
        $testPost(['action' => 'delete_temporary', 'profile_id' => (string) $deleteId]);
        $_GET['status'] = 'temporary';
        $testCheck = static function () use ($conn, $deleteCard, $deleteId, $deleteTap): array {
            $tap = $conn->query("SELECT rfid_number, temporary_profile_id FROM rfid_scans WHERE id = {$deleteTap}")->fetch_assoc();
            $again = scan_record($conn, (int) current_admin()['id'], $deleteCard, 'auto', 'entry', 'Main Gate', ['scanned_at' => date('Y-m-d H:i:s', time() + 60)]); // a minute later, past the repeat-tap cooldown
            $logged = (int) $conn->query("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE action = 'temporary_rfid_deleted' AND entity_id = {$deleteId}")->fetch_assoc()['n'];
            return [!temporary_card_profile($conn, $deleteCard) && $tap && $tap['rfid_number'] === $deleteCard && $tap['temporary_profile_id'] === null
                && $again['result'] === 'unrecognized' && $logged === 1 && str_contains($_SESSION['flash']['ok'] ?? '', 'Temporary user deleted'),
                'deleting a temporary user keeps their past taps, makes the card unknown again and is audit-logged'];
        };
        break;
    case 'add_temporary_logs_entry':
        // Adding a temporary user with no tap today logs their first entry at the reader this staff member's scanner last
        // used. A refused tap from an earlier day is not theirs to take over, and editing the details logs nothing more.
        $entryCard = $testPrefix . 'FIRSTIN';
        $oldTap = (int) scan_record($conn, (int) current_admin()['id'], $entryCard, 'auto', 'entry', 'Back Gate', ['scanned_at' => date('Y-m-d 12:00:00', strtotime('-1 day'))])['id'];
        $_SESSION['scanner_location'] = 'Side Gate';
        $testPost(['action' => 'add_temporary', 'rfid_number' => $entryCard, 'full_name' => 'First Entry', 'student_id' => '2026-IN', 'course' => 'BSIT', 'year_level' => '1', 'sex' => 'female']);
        $_GET['status'] = 'temporary';
        $testCheck = static function () use ($conn, $entryCard, $oldTap): array {
            $profile = temporary_card_profile($conn, $entryCard);
            temporary_user_update($conn, (int) $profile['id'], ['full_name' => 'First Entry Edited', 'student_id' => '2026-IN', 'course' => 'BSIT', 'year_level' => '2', 'sex' => 'female']);
            $entries = $conn->query("SELECT direction, reader_location, temporary_profile_id FROM rfid_scans WHERE rfid_number = '{$entryCard}' AND result = 'recognized'")->fetch_all(MYSQLI_ASSOC);
            $old = $conn->query("SELECT result FROM rfid_scans WHERE id = {$oldTap}")->fetch_assoc();
            return [count($entries) === 1 && $entries[0]['direction'] === 'entry' && $entries[0]['reader_location'] === 'Side Gate'
                && (int) $entries[0]['temporary_profile_id'] === (int) $profile['id'] && $old['result'] === 'unrecognized',
                'adding a temporary user logs one entry at the last reader; an old refused tap and later edits add nothing'];
        };
        break;
    case 'add_temporary_later_uses_todays_taps':
        // Added hours after the gate refused the card: today's taps become entry, then exit; quick retries stay as they were.
        $laterCard = $testPrefix . 'LATERIN';
        $start = max(strtotime('today') + 1, time() - 5 * 3600);
        $taps = [];
        foreach ([0, 30, 3600] as $offset) { // arrives, tries again 30 s later, leaves an hour later
            $taps[] = (int) scan_record($conn, (int) current_admin()['id'], $laterCard, 'auto', 'entry', 'Main Gate', ['scanned_at' => date('Y-m-d H:i:s', $start + $offset)])['id'];
        }
        $testPost(['action' => 'add_temporary', 'rfid_number' => $laterCard, 'full_name' => 'Later Added', 'student_id' => '2026-LATER', 'course' => 'BSIT', 'year_level' => '1', 'sex' => 'female']);
        $_GET['status'] = 'temporary';
        $testCheck = static function () use ($conn, $laterCard, $taps): array {
            $rows = [];
            foreach ($conn->query("SELECT id, result, direction FROM rfid_scans WHERE rfid_number = '{$laterCard}' ORDER BY scanned_at, id") as $row) $rows[(int) $row['id']] = $row;
            return [count($rows) === 3 && $rows[$taps[0]]['direction'] === 'entry' && $rows[$taps[1]]['result'] === 'unrecognized'
                && $rows[$taps[2]]['direction'] === 'exit' && $rows[$taps[2]]['result'] === 'recognized',
                "a temporary user added later in the day gets today's taps as entry and exit, with no extra entry and retries left alone"];
        };
        break;
    case 'add_temporary_refused':
        // A card that belongs to a registered account, or with no course chosen: nothing is added.
        $owned = $testPrefix . 'OWNEDCARD';
        $conn->query("UPDATE users SET rfid_number = '{$owned}' WHERE username = '{$alphaName}'");
        $first = temporary_user_create($conn, $owned, ['full_name' => 'Should Not', 'student_id' => '1', 'course' => 'BSIT', 'year_level' => '1', 'sex' => 'female']);
        $second = temporary_user_create($conn, $testPrefix . 'NOCOURSE', ['full_name' => 'No Course', 'student_id' => '1', 'year_level' => '1', 'sex' => 'female']);
        $testCheck = static fn() => [$first !== null && str_contains($first, 'registered account') && $second === 'Choose a course.'
            && !temporary_card_profile($conn, $owned) && !temporary_card_profile($conn, $testPrefix . 'NOCOURSE'),
            "a registered person's card, or a form without a course, adds no temporary user"];
        break;
    case 'assign_temporary_moves_taps':
        // Assign to account: the temporary user's taps (and on-campus state) move to the registered person.
        $temporaryCard = $testPrefix . 'MOVE';
        temporary_user_create($conn, $temporaryCard, ['full_name' => 'Moving Person', 'student_id' => '2026-MOVE', 'course' => 'BSIT', 'year_level' => '1', 'sex' => 'female']);
        $profileId = (int) temporary_card_profile($conn, $temporaryCard)['id'];
        scan_record($conn, (int) current_admin()['id'], $temporaryCard, 'auto', 'entry', 'Main Gate');
        $conn->query("UPDATE rfid_scans SET scanned_at = scanned_at - INTERVAL 1 HOUR WHERE rfid_number = '{$temporaryCard}'");
        $ownerId = (int) $conn->query("SELECT id FROM users WHERE username = '{$alphaName}'")->fetch_row()[0];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/scan_history.php';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'assign_card', 'profile_id' => (string) $profileId, 'user_id' => (string) $ownerId, 'return_to' => 'temporary_users'];
        $testCheck = static function () use ($conn, $temporaryCard, $ownerId): array {
            $taps = $conn->query("SELECT user_id, temporary_profile_id FROM rfid_scans WHERE rfid_number = '{$temporaryCard}'")->fetch_all(MYSQLI_ASSOC);
            $next = scan_record($conn, (int) current_admin()['id'], $temporaryCard, 'auto', 'entry', 'Main Gate');
            return [count($taps) === 1 && (int) $taps[0]['user_id'] === $ownerId && $taps[0]['temporary_profile_id'] === null
                && !temporary_card_profile($conn, $temporaryCard) && (int) $next['user']['id'] === $ownerId && $next['direction'] === 'exit'
                && str_contains($_SESSION['flash']['ok'] ?? '', "taps are now in"),
                "assigning a temporary user's card moves their taps to the account, and the next tap continues as an exit"];
        };
        require __DIR__ . '/../admin/scan_history.php';
        break;
    case 'delete_scan_removes_tap':
        // Hidden delete (tap the time 20x): an Admin can remove one tap. It is gone from the records, no audit entry.
        $deleteScanCard = $testPrefix . 'DELSCAN';
        $deleteScanId = (int) scan_record($conn, (int) current_admin()['id'], $deleteScanCard, 'auto', 'entry', 'Main Gate')['id'];
        $auditBefore = (int) $conn->query("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE action = 'rfid_scan_deleted'")->fetch_assoc()['n'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/scan_history.php';
        $_POST = ['_csrf' => csrf_token(), 'action' => 'delete_scan', 'scan_id' => (string) $deleteScanId];
        $testCheck = static function () use ($conn, $deleteScanId, $auditBefore): array {
            $gone = $conn->query("SELECT COUNT(*) AS n FROM rfid_scans WHERE id = {$deleteScanId}")->fetch_assoc()['n'] === '0'
                || (int) $conn->query("SELECT COUNT(*) AS n FROM rfid_scans WHERE id = {$deleteScanId}")->fetch_assoc()['n'] === 0;
            $auditAfter = (int) $conn->query("SELECT COUNT(*) AS n FROM admin_audit_logs WHERE action = 'rfid_scan_deleted'")->fetch_assoc()['n'];
            return [$gone && $auditAfter === $auditBefore && str_contains($_SESSION['flash']['ok'] ?? '', 'deleted'),
                'deleting a tap removes it from the records and writes no audit entry'];
        };
        require __DIR__ . '/../admin/scan_history.php';
        break;
    case 'list_search':
        $testCheck = static fn() => [$shows($alphaName) && $shows($bravoName) && $shows('Showing 1–2 of 2') && !$shows('id="user-manage-dialog"'), 'search lists both synthetic users'];
        break;
    case 'filter_role':
        $_GET['role'] = 'employee';
        $testCheck = static fn() => [$shows($bravoName) && !$shows($alphaName), 'role filter keeps only employees'];
        break;
    case 'filter_no_rfid':
        $_GET['status'] = 'no_rfid';
        $testCheck = static fn() => [$shows($bravoName) && !$shows($alphaName), 'No RFID filter keeps only users without a card'];
        break;
    case 'filter_banned':
        $_GET['status'] = 'banned';
        $testCheck = static fn() => [$shows('No users found'), 'banned filter is empty for unbanned users'];
        break;
    case 'sort_last_scan':
        $_GET['sort'] = 'last_scan';
        $testCheck = static fn() => [$shows($alphaName) && $shows($bravoName), 'last-scan sort query runs'];
        break;
    case 'sort_newest':
        $_GET['sort'] = 'newest';
        $testCheck = static fn() => [$shows($alphaName) && strpos($GLOBALS['testHtml'], $bravoName) < strpos($GLOBALS['testHtml'], $alphaName), 'newest sort lists the later account first'];
        break;
    case 'dialog':
        $_GET['id'] = (string) $testUserIds['alpha'];
        $testCheck = static fn() => [$shows('id="user-manage-dialog"') && $shows('name="account_role"') && $shows('data-delete-confirm="' . $alphaName . '"') && $shows('id="user-panel-history"'), 'manage dialog renders all three tabs'];
        break;
    case 'update_profile':
        $id = $testUserIds['alpha'];
        $testPost(['action' => 'update_user', 'user_id' => (string) $id, 'username' => $alphaName, 'first_name' => 'Renamed', 'middle_name' => '', 'last_name' => 'Tester', 'phone' => '0000000000', 'department_course' => 'Test Department', 'rfid_number' => strtoupper($testPrefix) . '-CARD', 'account_role' => 'student', 'year_level' => '3']);
        $testCheck = static function () use ($conn, $id): array {
            $user = test_fetch_user($conn, $id);
            return [$user['first_name'] === 'Renamed' && $user['account_role'] === 'student' && (int) $user['year_level'] === 3, 'profile save updates name, role and year level'];
        };
        break;
    case 'bulk_flag':
        $ids = array_values($testUserIds);
        $testPost(['action' => 'bulk_status', 'bulk_op' => 'flag', 'user_ids' => array_map('strval', $ids)]);
        $testCheck = static function () use ($conn, $ids): array {
            $flagged = array_sum(array_map(static fn($id) => (int) test_fetch_user($conn, $id)['is_flagged'], $ids));
            return [$flagged === 2 && str_contains($_SESSION['flash']['ok'] ?? '', '2 users were flagged'), 'bulk action flags every selected user'];
        };
        break;
    case 'set_status':
        $id = $testUserIds['bravo'];
        $testPost(['action' => 'set_status', 'user_id' => (string) $id, 'is_banned' => '1', 'is_flagged' => '1', 'flag_note' => 'Needs review']);
        $testCheck = static function () use ($conn, $id): array {
            $user = test_fetch_user($conn, $id);
            return [(int) $user['is_banned'] === 1 && (int) $user['is_flagged'] === 1 && $user['flag_note'] === 'Needs review', 'access tab saves ban, flag and note'];
        };
        break;
    case 'create_user':
        $newName = $testPrefix . '-new';
        $testPost(['action' => 'create_user', 'account_role' => 'employee', 'first_name' => 'Zz', 'middle_name' => '', 'last_name' => 'Added', 'department_course' => PROGRAMS_OFFICE,
            'id_number' => '', 'rfid_number' => '', 'username' => $newName, 'phone' => '0000000000', 'email' => $newName . '@example.test', 'temp_password' => 'temp-pass-1234']);
        $testCheck = static function () use ($conn, $newName): array {
            $stmt = $conn->prepare('SELECT * FROM users WHERE username = ?');
            $stmt->bind_param('s', $newName);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc();
            $audited = (int) $conn->query("SELECT COUNT(*) AS c FROM admin_audit_logs WHERE action = 'user_created'")->fetch_assoc()['c'] > 0;
            return [$user && $user['account_role'] === 'employee' && (int) $user['must_change_password'] === 1 && password_verify('temp-pass-1234', $user['password_hash'])
                && $user['terms_accepted_at'] === null && $user['year_level'] === null && $audited && str_contains($_SESSION['flash']['ok'] ?? '', 'Added @'),
                'an admin adds an account with a temporary password that must be changed (audited)'];
        };
        break;
    case 'create_user_duplicate':
        $testPost(['action' => 'create_user', 'account_role' => 'employee', 'first_name' => 'Zz', 'last_name' => 'Dup', 'department_course' => PROGRAMS_OFFICE,
            'username' => $alphaName, 'phone' => '0000000000', 'email' => 'dup-' . $testPrefix . '@example.test', 'temp_password' => 'temp-pass-1234']);
        $testCheck = static function () use ($conn, $testPrefix): array {
            $count = (int) $conn->query("SELECT COUNT(*) AS c FROM users WHERE email = 'dup-{$testPrefix}@example.test'")->fetch_assoc()['c'];
            return [$count === 0 && str_contains($_SESSION['flash']['error'] ?? '', 'already used') && ($_SESSION['add_user_old']['last_name'] ?? '') === 'Dup',
                'a taken username is refused and the form keeps what was typed'];
        };
        break;
    case 'delete_guard':
        $id = $testUserIds['bravo'];
        $testPost(['action' => 'delete_user', 'user_id' => (string) $id, 'confirm_username' => 'wrong-name']);
        $testCheck = static function () use ($conn, $id): array {
            return [test_fetch_user($conn, $id) !== null && str_contains($_SESSION['flash']['error'] ?? '', 'Type the username'), 'delete is refused without the exact username'];
        };
        break;
}

ob_start();
require __DIR__ . '/../admin/users.php';
