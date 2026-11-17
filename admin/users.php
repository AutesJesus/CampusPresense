<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/admin_ui.php';
require_admin();
require_permission('users.view');

const USERS_PER_PAGE = 25;
const USER_LIST_DEFAULTS = ['q' => '', 'status' => 'all', 'role' => 'all', 'dept' => '', 'sort' => 'name', 'page' => 1];

/** Normalise directory filters from a request array so every query and link uses the same safe values. */
function user_list_params(array $source): array
{
    $status = $source['status'] ?? 'all';
    $role = $source['role'] ?? 'all';
    $sort = $source['sort'] ?? 'name';
    return [
        'q' => substr(trim((string) ($source['q'] ?? '')), 0, 100),
        'status' => in_array($status, ['all', 'active', 'flagged', 'banned', 'no_rfid', 'temporary'], true) ? $status : 'all',
        'role' => in_array($role, ['all', 'student', 'employee'], true) ? $role : 'all',
        'dept' => substr(trim((string) ($source['dept'] ?? '')), 0, 150),
        'sort' => in_array($sort, ['name', 'newest', 'last_scan'], true) ? $sort : 'name',
        'page' => filter_var($source['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1,
    ];
}

function user_list_query(array $params, array $extra = []): array
{
    return non_default_query($params, USER_LIST_DEFAULTS, $extra);
}

function users_url(array $params, array $extra = []): string
{
    $query = user_list_query($params, $extra);
    return 'users.php' . ($query ? '?' . http_build_query($query) : '');
}

/** Build the WHERE clause shared by the directory list, its count and the CSV export. */
function user_list_filter(array $params): array
{
    $where = ['u.deleted_at IS NULL'];
    $types = '';
    $values = [];
    if ($params['q'] !== '') {
        $like = '%' . addcslashes($params['q'], '%_\\') . '%';
        $where[] = "(u.username LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR u.email LIKE ? OR u.rfid_number LIKE ? OR u.department_course LIKE ? OR u.id_number LIKE ?)";
        $types .= str_repeat('s', 8);
        array_push($values, ...array_fill(0, 8, $like));
    }
    $statusFilters = [
        'active' => 'u.is_banned = 0',
        'flagged' => 'u.is_flagged = 1',
        'banned' => 'u.is_banned = 1',
        'no_rfid' => "(u.rfid_number IS NULL OR u.rfid_number = '')",
    ];
    if (isset($statusFilters[$params['status']])) $where[] = $statusFilters[$params['status']];
    if ($params['role'] !== 'all') {
        $where[] = 'u.account_role = ?';
        $types .= 's';
        $values[] = $params['role'];
    }
    if ($params['dept'] !== '') {
        $where[] = 'u.department_course = ?';
        $types .= 's';
        $values[] = $params['dept'];
    }
    return [implode(' AND ', $where), $types, $values];
}

$selectedId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) ?: filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
$selectedId = $selectedId ? (int) $selectedId : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    parse_str((string) ($_POST['return_query'] ?? ''), $returnQuery);
    $params = user_list_params($returnQuery);
    $backToUser = static fn() => redirect(users_url($params, ['id' => $selectedId]));
    $action = $_POST['action'] ?? '';
    require_permission(in_array($action, ['update_scan', 'delete_scan'], true) ? 'scans.edit' : 'users.manage');

    if ($action === 'save_temporary') {
        $problem = !empty($_POST['profile_id'])
            ? temporary_user_update($conn, (int) $_POST['profile_id'], $_POST, !empty($_POST['remove_temporary_photo']))
            : temporary_card_save($conn, (int) ($_POST['scan_id'] ?? 0), (string) ($_POST['full_name'] ?? ''), (string) ($_POST['student_id'] ?? ''), !empty($_POST['remove_temporary_photo']), $_POST);
        flash($problem ? 'error' : 'ok', $problem ?? 'Temporary details updated.');
        redirect('users.php?status=temporary');
    }
    if ($action === 'delete_temporary') {
        $problem = temporary_user_delete($conn, (int) ($_POST['profile_id'] ?? 0));
        flash($problem ? 'error' : 'ok', $problem ?? 'Temporary user deleted. Their card is unknown at the gate again; past taps stay in Scan History.');
        redirect('users.php?status=temporary');
    }
    // Add temporary user (from here, the Dashboard, the RFID Scanner or Scan History): RFID only, no sign-in. Their taps
    // move to them when they register. Staff go back to the page they added it from, so they can add the next one.
    if ($action === 'add_temporary') {
        $problem = temporary_user_create($conn, (string) ($_POST['rfid_number'] ?? ''), $_POST);
        // Not saved: the form opens again with what was typed.
        if ($problem) $_SESSION['temporary_old'] = array_map('strval', array_intersect_key($_POST, array_flip(['rfid_number', 'full_name', 'student_id', 'course', 'year_level', 'sex'])));
        $message = $problem ?? 'Temporary user added. Their card is recognized at the gate from the next tap.';
        $from = basename((string) ($_POST['temporary_back'] ?? ''));
        if (in_array($from, ['dashboard.php', 'scanner.php', 'scan_history.php'], true)) {
            $_SESSION['temporary_notice'] = [$problem ? 'error' : 'ok', $message];
            redirect($from . ($problem ? '?add_temporary=1' : ''));
        }
        flash($problem ? 'error' : 'ok', $message);
        redirect('users.php?status=temporary' . ($problem ? '&add_temporary=1' : ''));
    }
    if ($action === 'bulk_status') {
        $operations = ['flag' => ['is_flagged', 1, 'flagged'], 'unflag' => ['is_flagged', 0, 'unflagged'], 'ban' => ['is_banned', 1, 'banned'], 'unban' => ['is_banned', 0, 'unbanned']];
        $operation = $_POST['bulk_op'] ?? '';
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['user_ids'] ?? [])), static fn($id) => $id > 0)));
        if (!$ids || !isset($operations[$operation]) || count($ids) > 200) {
            flash('error', 'Select at least one user and choose a bulk action.');
            redirect(users_url($params));
        }
        [$column, $value, $label] = $operations[$operation];
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $clearNote = $operation === 'unflag' ? ', flag_note = NULL' : '';
        $bindValues = array_merge([$value], $ids);
        $bulk = $conn->prepare("UPDATE users SET {$column} = ?{$clearNote} WHERE deleted_at IS NULL AND id IN ({$placeholders})");
        $bulk->bind_param(str_repeat('i', count($bindValues)), ...$bindValues);
        $bulk->execute();
        $changed = max(0, $bulk->affected_rows);
        $bulk->close();
        admin_audit_log($conn, 'users_bulk_status_updated', 'user', null, ['operation' => $operation, 'user_ids' => $ids, 'changed' => $changed]);
        flash('ok', $changed === 0 ? 'No changes were needed for the selected users.' : sprintf('%d %s %s.', $changed, $changed === 1 ? 'user was' : 'users were', $label));
        redirect(users_url($params));
    }

    // Programs list (the Department / Course dropdown): add or remove one.
    if ($action === 'add_program') {
        $problem = program_add($conn, (string) ($_POST['program_department'] ?? ''), (string) ($_POST['program_name'] ?? ''), (string) ($_POST['program_code'] ?? ''));
        if ($problem === null) admin_audit_log($conn, 'program_added', 'program', (int) $conn->insert_id, ['department' => trim((string) $_POST['program_department']), 'code' => trim((string) $_POST['program_code'])]);
        flash($problem === null ? 'ok' : 'error', $problem ?? 'Program added. It now shows in the sign-up and profile lists.');
        redirect(users_url($params, ['programs' => 1]));
    }
    if ($action === 'remove_program') {
        $programId = (int) ($_POST['program_id'] ?? 0);
        $find = $conn->prepare('SELECT department, code FROM campus_programs WHERE id = ? LIMIT 1');
        $find->bind_param('i', $programId);
        $find->execute();
        $program = $find->get_result()->fetch_assoc();
        $find->close();
        if ($program) {
            $remove = $conn->prepare('DELETE FROM campus_programs WHERE id = ?');
            $remove->bind_param('i', $programId);
            $remove->execute();
            $remove->close();
            admin_audit_log($conn, 'program_removed', 'program', $programId, $program);
        }
        flash('ok', $program ? 'Program removed from the list. People already in it keep it on their profile.' : 'That program was already removed.');
        redirect(users_url($params, ['programs' => 1]));
    }

    if ($action === 'create_user') {
        // A new student or employee account made by staff, with a temporary password they must change at first sign-in.
        $fields = [];
        foreach (['username', 'first_name', 'middle_name', 'last_name', 'email', 'phone', 'department_course', 'rfid_number', 'account_role', 'year_level'] as $key) $fields[$key] = trim((string) ($_POST[$key] ?? ''));
        $fields['id_number'] = id_number_normalize((string) ($_POST['id_number'] ?? ''));
        $password = (string) ($_POST['temp_password'] ?? '');
        $_SESSION['add_user_old'] = $fields;
        $back = static function (string $message) use ($params): void { flash('error', $message); redirect(users_url($params, ['add' => 1])); };
        if (!in_array($fields['account_role'], ['student', 'employee'], true)) $back('Choose Student or Employee.');
        $yearLevel = $fields['account_role'] === 'student' && in_array($fields['year_level'], ['1', '2', '3', '4', '5'], true) ? (int) $fields['year_level'] : null;
        if ($fields['username'] === '' || strlen($fields['username']) > 50 || $fields['first_name'] === '' || strlen($fields['first_name']) > 80 || $fields['last_name'] === '' || strlen($fields['last_name']) > 80
            || strlen($fields['middle_name']) > 80 || strlen($fields['phone']) > 30 || $fields['department_course'] === '' || strlen($fields['department_course']) > 150 || strlen($fields['rfid_number']) > 64) {
            $back('Fill in the required fields (within their maximum lengths).');
        }
        if (!filter_var($fields['email'], FILTER_VALIDATE_EMAIL) || strlen($fields['email']) > 190) $back('Enter a valid email address.');
        if (strlen($password) < 8 || strlen($password) > 72) $back('The temporary password must be 8 to 72 characters.');
        if (!program_value_ok($conn, $fields['department_course'], $fields['account_role'])) $back('Choose a program or department from the list.');
        if ($fields['id_number'] !== '' && !id_number_valid($fields['id_number'])) $back('The student / employee number should be 4–30 letters, numbers or dashes.');
        if ($fields['id_number'] !== '' && id_number_conflict($conn, $fields['id_number'], 0)) $back("That student / employee number is already used by another account (or is someone's username).");
        $taken = $conn->prepare('SELECT id FROM users WHERE username = ? OR id_number = ? LIMIT 1');
        $taken->bind_param('ss', $fields['username'], $fields['username']);
        $taken->execute();
        $isTaken = (bool) $taken->get_result()->fetch_assoc();
        $taken->close();
        if ($isTaken) $back('That username is already used by another account or as an ID number.');
        if ($fields['rfid_number'] !== '') {
            $card = $conn->prepare("SELECT (SELECT COUNT(*) FROM users WHERE rfid_number = ?) AS used,
                (SELECT card_disabled FROM security_reports WHERE rfid_number = ? AND report_type = 'lost_id' ORDER BY created_at DESC, id DESC LIMIT 1) AS blocked");
            $card->bind_param('ss', $fields['rfid_number'], $fields['rfid_number']);
            $card->execute();
            $cardRow = $card->get_result()->fetch_assoc();
            $card->close();
            if ((int) $cardRow['used'] > 0) $back(RFID_CLAIMED_MESSAGE);
            if (!empty($cardRow['blocked'])) $back('That RFID number is blocked because it was reported missing.');
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $hasMiddle = $fields['middle_name'] !== '' ? 1 : 0;
        $rfidSupported = $fields['rfid_number'] !== '' ? 1 : 0;
        // Terms are not marked accepted: the person hasn't seen them yet (staff made the account).
        $insert = $conn->prepare("INSERT INTO users (username, id_number, password_hash, must_change_password, first_name, middle_name, has_middle_name, last_name, email, phone, department_course, year_level, rfid_supported, rfid_number, account_role, requested_role, role_request_status)
            VALUES (?, NULLIF(?, ''), ?, 1, ?, NULLIF(?, ''), ?, ?, ?, ?, ?, ?, ?, NULLIF(?, ''), ?, ?, 'approved')");
        $insert->bind_param('sssssissssiisss', $fields['username'], $fields['id_number'], $hash, $fields['first_name'], $fields['middle_name'], $hasMiddle, $fields['last_name'], $fields['email'], $fields['phone'],
            $fields['department_course'], $yearLevel, $rfidSupported, $fields['rfid_number'], $fields['account_role'], $fields['account_role']);
        if (!rfid_claim_execute($insert)) $back(RFID_CLAIMED_MESSAGE);
        $newId = (int) $conn->insert_id;
        $insert->close();
        temporary_cards_settle($conn); // A card that had a temporary user: its taps move to this account.
        unset($_SESSION['add_user_old']);
        admin_audit_log($conn, 'user_created', 'user', $newId, ['username' => $fields['username'], 'account_role' => $fields['account_role'], 'department_course' => $fields['department_course']]);
        flash('ok', "Added @{$fields['username']}. Share the temporary password with them privately; they choose their own when they first sign in.");
        redirect(users_url($params, ['id' => $newId]));
    }

    if (!$selectedId) {
        flash('error', 'Choose a user before editing their information.');
        redirect(users_url($params));
    }
    $userCheck = $conn->prepare('SELECT id, username, id_number, first_name, middle_name, last_name, phone, department_course, year_level, account_role, rfid_number, is_banned, is_flagged, flag_note FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1');
    $userCheck->bind_param('i', $selectedId);
    $userCheck->execute();
    $userBefore = $userCheck->get_result()->fetch_assoc();
    $userCheck->close();
    if (!$userBefore) {
        flash('error', 'That user could not be found.');
        redirect(users_url($params));
    }

    if ($action === 'update_user') {
        $username = trim($_POST['username'] ?? '');
        $firstName = trim($_POST['first_name'] ?? '');
        $middleName = trim($_POST['middle_name'] ?? '');
        $lastName = trim($_POST['last_name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $department = trim($_POST['department_course'] ?? '');
        $rfidNumber = trim($_POST['rfid_number'] ?? '');
        $idNumber = id_number_normalize((string) ($_POST['id_number'] ?? ''));
        $accountRole = $_POST['account_role'] ?? (string) $userBefore['account_role'];
        if (staff_user_linked_role($conn, $selectedId)) $accountRole = 'employee';
        $yearInput = (string) ($_POST['year_level'] ?? '');
        if (!in_array($accountRole, ['student', 'employee'], true)) {
            flash('error', 'Choose a valid account role.');
            $backToUser();
        }
        $yearLevel = $accountRole === 'student' && in_array($yearInput, ['1', '2', '3', '4', '5'], true) ? (int) $yearInput : null;
        if ($username === '' || strlen($username) > 50 || $firstName === '' || strlen($firstName) > 80 || $lastName === '' || strlen($lastName) > 80 || strlen($middleName) > 80 || strlen($phone) > 30 || $department === '' || strlen($department) > 150 || strlen($rfidNumber) > 64) {
            flash('error', 'Check the required fields and their maximum lengths.');
            $backToUser();
        }
        if (!program_value_ok($conn, $department, 'any', (string) $userBefore['department_course'])) {
            flash('error', 'Choose a program or department from the list.');
            $backToUser();
        }
        $duplicate = $conn->prepare('SELECT id FROM users WHERE username = ? AND id <> ? LIMIT 1');
        $duplicate->bind_param('si', $username, $selectedId);
        $duplicate->execute();
        $usernameTaken = (bool) $duplicate->get_result()->fetch_assoc();
        $duplicate->close();
        if ($usernameTaken) {
            flash('error', 'That username is already in use.');
            $backToUser();
        }
        // People sign in with either, so a username may not equal anyone's ID number (and the reverse).
        $clash = $conn->prepare('SELECT id FROM users WHERE id_number = ? AND id <> ? LIMIT 1');
        $clash->bind_param('si', $username, $selectedId);
        $clash->execute();
        $usernameIsIdNumber = (bool) $clash->get_result()->fetch_assoc();
        $clash->close();
        if ($usernameIsIdNumber) {
            flash('error', "That username is another person's student or employee number.");
            $backToUser();
        }
        if ($idNumber !== '' && !id_number_valid($idNumber)) {
            flash('error', 'The student / employee number should be 4–30 letters, numbers or dashes.');
            $backToUser();
        }
        if ($idNumber !== '' && id_number_conflict($conn, $idNumber, $selectedId)) {
            flash('error', "That student / employee number is already used by another account (or is someone's username).");
            $backToUser();
        }
        if ($rfidNumber !== '') {
            $duplicate = $conn->prepare('SELECT id FROM users WHERE rfid_number = ? AND id <> ? LIMIT 1');
            $duplicate->bind_param('si', $rfidNumber, $selectedId);
            $duplicate->execute();
            $rfidTaken = (bool) $duplicate->get_result()->fetch_assoc();
            $duplicate->close();
            if ($rfidTaken) {
                flash('error', RFID_CLAIMED_MESSAGE);
                $backToUser();
            }
            $retiredCard = $conn->prepare("SELECT card_disabled FROM security_reports WHERE rfid_number = ? AND report_type = 'lost_id' ORDER BY created_at DESC, id DESC LIMIT 1");
            $retiredCard->bind_param('s', $rfidNumber);
            $retiredCard->execute();
            $cardStatus = $retiredCard->get_result()->fetch_assoc();
            $retiredCard->close();
            if ($cardStatus && !empty($cardStatus['card_disabled'])) {
                flash('error', 'That RFID number is blocked because it was reported missing. The user must recover it through their Settings first.');
                $backToUser();
            }
        }
        $hasMiddleName = $middleName !== '' ? 1 : 0;
        $update = $conn->prepare('UPDATE users SET username = ?, id_number = NULLIF(?, \'\'), first_name = ?, middle_name = NULLIF(?, \'\'), has_middle_name = ?, last_name = ?, phone = ?, department_course = ?, year_level = ?, account_role = ?, rfid_number = NULLIF(?, \'\') WHERE id = ?');
        $update->bind_param('ssssisssissi', $username, $idNumber, $firstName, $middleName, $hasMiddleName, $lastName, $phone, $department, $yearLevel, $accountRole, $rfidNumber, $selectedId);
        if (!rfid_claim_execute($update)) {
            flash('error', RFID_CLAIMED_MESSAGE);
            $backToUser();
        }
        $update->close();
        temporary_cards_settle($conn); // A card that had a temporary user: its taps move to this account.
        $auditFields = ['username', 'id_number', 'first_name', 'middle_name', 'last_name', 'phone', 'department_course', 'year_level', 'account_role', 'rfid_number'];
        admin_audit_log($conn, 'user_profile_updated', 'user', $selectedId, [
            'before' => array_intersect_key($userBefore, array_flip($auditFields)),
            'after' => ['username' => $username, 'id_number' => $idNumber, 'first_name' => $firstName, 'middle_name' => $middleName, 'last_name' => $lastName, 'phone' => $phone, 'department_course' => $department, 'year_level' => $yearLevel, 'account_role' => $accountRole, 'rfid_number' => $rfidNumber],
        ]);
        flash('ok', 'Profile saved. Email and password were not changed.');
        $backToUser();
    }

    if ($action === 'update_scan') {
        $scanId = filter_var($_POST['scan_id'] ?? null, FILTER_VALIDATE_INT);
        $rfidNumber = trim($_POST['rfid_number'] ?? '');
        $result = $_POST['result'] ?? '';
        $localTime = trim($_POST['scanned_at'] ?? '');
        $parsedTime = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $localTime);
        if (!$scanId || strlen($rfidNumber) > 64 || $rfidNumber === '' || !in_array($result, ['recognized', 'unrecognized'], true) || !$parsedTime || $parsedTime->format('Y-m-d\\TH:i') !== $localTime) {
            flash('error', 'Check the RFID number, scan result, and date/time.');
            $backToUser();
        }
        $beforeScanQuery = $conn->prepare('SELECT rfid_number, result, scanned_at FROM rfid_scans WHERE id = ? AND user_id = ? LIMIT 1');
        $beforeScanQuery->bind_param('ii', $scanId, $selectedId);
        $beforeScanQuery->execute();
        $beforeScan = $beforeScanQuery->get_result()->fetch_assoc();
        $beforeScanQuery->close();
        if (!$beforeScan) {
            flash('error', 'That scan record was not found for this user.');
            $backToUser();
        }
        $scanTime = $parsedTime->format('Y-m-d H:i:s');
        $update = $conn->prepare('UPDATE rfid_scans SET rfid_number = ?, result = ?, scanned_at = ? WHERE id = ? AND user_id = ?');
        $update->bind_param('sssii', $rfidNumber, $result, $scanTime, $scanId, $selectedId);
        $update->execute();
        $changed = $update->affected_rows;
        $update->close();
        if ($changed >= 0) {
            admin_audit_log($conn, 'scan_record_updated', 'rfid_scan', (int) $scanId, [
                'user_id' => $selectedId,
                'before' => $beforeScan,
                'after' => ['rfid_number' => $rfidNumber, 'result' => $result, 'scanned_at' => $scanTime],
            ]);
        }
        flash('ok', $changed >= 0 ? 'Scan history entry updated.' : 'The scan could not be updated.');
        $backToUser();
    }

    if ($action === 'delete_scan') {
        $scanId = filter_var($_POST['scan_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$scanId) { flash('error', 'Choose a scan log to delete.'); $backToUser(); }
        $beforeQuery = $conn->prepare('SELECT rfid_number, result, scanned_at FROM rfid_scans WHERE id = ? AND user_id = ? LIMIT 1');
        $beforeQuery->bind_param('ii', $scanId, $selectedId); $beforeQuery->execute(); $beforeScan = $beforeQuery->get_result()->fetch_assoc(); $beforeQuery->close();
        if (!$beforeScan) { flash('error', 'That scan record was not found for this user.'); $backToUser(); }
        $delete = $conn->prepare('DELETE FROM rfid_scans WHERE id = ? AND user_id = ?'); $delete->bind_param('ii', $scanId, $selectedId); $delete->execute(); $delete->close();
        admin_audit_log($conn, 'scan_record_deleted', 'rfid_scan', (int) $scanId, ['user_id' => $selectedId, 'before' => $beforeScan]);
        flash('ok', 'Scan history entry deleted.');
        $backToUser();
    }

    if ($action === 'set_status') {
        $isBanned = isset($_POST['is_banned']) ? 1 : 0;
        $isFlagged = isset($_POST['is_flagged']) ? 1 : 0;
        $flagNote = trim($_POST['flag_note'] ?? '');
        if (strlen($flagNote) > 255) {
            flash('error', 'The flag note must be 255 characters or fewer.');
            $backToUser();
        }
        if (!$isFlagged) {
            $flagNote = '';
        }
        $status = $conn->prepare('UPDATE users SET is_banned = ?, is_flagged = ?, flag_note = NULLIF(?, \'\') WHERE id = ?');
        $status->bind_param('iisi', $isBanned, $isFlagged, $flagNote, $selectedId);
        $status->execute();
        $status->close();
        admin_audit_log($conn, 'user_status_updated', 'user', $selectedId, [
            'before' => ['is_banned' => (int) $userBefore['is_banned'], 'is_flagged' => (int) $userBefore['is_flagged'], 'flag_note' => $userBefore['flag_note']],
            'after' => ['is_banned' => $isBanned, 'is_flagged' => $isFlagged, 'flag_note' => $flagNote],
        ]);
        flash('ok', 'Access and status saved.');
        $backToUser();
    }

    if ($action === 'delete_user') {
        if (trim((string) ($_POST['confirm_username'] ?? '')) !== (string) $userBefore['username']) {
            flash('error', 'Type the username exactly to confirm deletion.');
            $backToUser();
        }
        db_begin($conn);
        try {
            // Remove user-owned history explicitly; these tables intentionally use
            // SET NULL so their records normally survive when a user is removed.
            foreach (['rfid_scans', 'security_reports'] as $table) {
                $removeRelated = $conn->prepare("DELETE FROM {$table} WHERE user_id = ?");
                $removeRelated->bind_param('i', $selectedId);
                $removeRelated->execute();
                $removeRelated->close();
            }
            $removeAttempts = $conn->prepare("DELETE FROM authentication_attempts WHERE account_type = 'user' AND username = ?");
            $removeAttempts->bind_param('s', $userBefore['username']);
            $removeAttempts->execute();
            $removeAttempts->close();

            $delete = $conn->prepare('DELETE FROM users WHERE id = ?');
            $delete->bind_param('i', $selectedId);
            $delete->execute();
            $deleted = $delete->affected_rows === 1;
            $delete->close();
            if (!$deleted) {
                throw new RuntimeException('User account was not deleted.');
            }
            admin_audit_log($conn, 'user_deleted', 'user', $selectedId, [
                'username' => $userBefore['username'],
                'name' => trim($userBefore['first_name'] . ' ' . $userBefore['last_name']),
            ]);
            db_commit($conn);
        } catch (Throwable $e) {
            db_rollback($conn);
            throw $e;
        }
        flash('ok', '@' . $userBefore['username'] . ' and their scan history and security reports were permanently deleted.');
        redirect(users_url($params));
    }

    flash('error', 'Unknown user management action.');
    $backToUser();
}

$params = user_list_params($_GET);
[$whereSql, $whereTypes, $whereValues] = user_list_filter($params);
$orderSql = [
    'name' => 'u.last_name, u.first_name, u.id',
    'newest' => 'u.created_at DESC, u.id DESC',
    'last_scan' => 'last_scan_at IS NULL, last_scan_at DESC, u.id DESC',
][$params['sort']];
$listColumns = "u.id, u.username, u.id_number, u.first_name, u.last_name, u.email, u.phone, u.department_course, u.year_level, u.account_role, u.rfid_number, u.profile_picture, u.is_banned, u.is_flagged, u.flag_note, u.role_request_status, u.created_at, (SELECT a.role FROM admins a WHERE a.linked_user_id = u.id AND a.is_active = 1 AND a.role IN ('admin', 'security', 'drrm') LIMIT 1) AS staff_role,
    (SELECT MAX(s.scanned_at) FROM rfid_scans s WHERE s.user_id = u.id AND s.source = 'card') AS last_scan_at";

if (($_GET['export'] ?? '') === 'csv') {
    $export = run_query($conn, "SELECT {$listColumns} FROM users u WHERE {$whereSql} ORDER BY {$orderSql} LIMIT 5000", $whereTypes, $whereValues);
    admin_audit_log($conn, 'users_exported', 'user', null, ['filters' => user_list_query($params, ['page' => null]), 'rows' => $export->num_rows]);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="campus-users-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Username', 'Student / employee number', 'First name', 'Last name', 'Email', 'Phone', 'Department / Course', 'Year level', 'Role', 'RFID number', 'Status', 'Flagged', 'Flag note', 'Last scan', 'Registered']);
    while ($row = $export->fetch_assoc()) {
        fputcsv($out, [$row['username'], $row['id_number'] ?? '', $row['first_name'], $row['last_name'], $row['email'], $row['phone'], $row['department_course'], $row['year_level'] ?? '', ucfirst((string) $row['account_role']), $row['rfid_number'] ?? '', $row['is_banned'] ? 'Banned' : 'Active', $row['is_flagged'] ? 'Yes' : 'No', $row['flag_note'] ?? '', $row['last_scan_at'] ?? '', $row['created_at']]);
    }
    fclose($out);
    exit;
}

$summary = $conn->query("SELECT COUNT(*) AS total, COALESCE(SUM(is_banned = 0), 0) AS active, COALESCE(SUM(is_flagged = 1), 0) AS flagged, COALESCE(SUM(is_banned = 1), 0) AS banned,
    COALESCE(SUM(rfid_number IS NULL OR rfid_number = ''), 0) AS no_rfid, COALESCE(SUM(role_request_status = 'pending'), 0) AS pending
    FROM users WHERE deleted_at IS NULL")->fetch_assoc();
$filteredTotal = (int) run_query($conn, "SELECT COUNT(*) AS total FROM users u WHERE {$whereSql}", $whereTypes, $whereValues)->fetch_assoc()['total'];
$pageCount = max(1, (int) ceil($filteredTotal / USERS_PER_PAGE));
$params['page'] = min($params['page'], $pageCount);
$offset = ($params['page'] - 1) * USERS_PER_PAGE;
$users = run_query($conn, "SELECT {$listColumns} FROM users u WHERE {$whereSql} ORDER BY {$orderSql} LIMIT " . USERS_PER_PAGE . " OFFSET {$offset}", $whereTypes, $whereValues);
$departments = $conn->query("SELECT department_course, COUNT(*) AS total FROM users WHERE deleted_at IS NULL AND department_course <> '' GROUP BY department_course ORDER BY department_course LIMIT 200");
$hasFilters = $params['q'] !== '' || $params['status'] !== 'all' || $params['role'] !== 'all' || $params['dept'] !== '';
$returnQuery = http_build_query(user_list_query($params));

$selectedUser = null;
$history = null;
$userStats = null;
if ($selectedId) {
    $profileQuery = $conn->prepare("SELECT id, username, id_number, first_name, middle_name, has_middle_name, last_name, email, phone, department_course, year_level, account_role, role_request_status, rfid_number, rfid_supported, profile_picture, is_banned, is_flagged, flag_note, email_verified_at, email_2fa_enabled, created_at, (SELECT a.role FROM admins a WHERE a.linked_user_id = users.id AND a.is_active = 1 AND a.role IN ('admin', 'security', 'drrm') LIMIT 1) AS staff_role FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1");
    $profileQuery->bind_param('i', $selectedId);
    $profileQuery->execute();
    $selectedUser = $profileQuery->get_result()->fetch_assoc();
    $profileQuery->close();
    if ($selectedUser) {
        $userStats = run_query($conn, "SELECT COUNT(*) AS total, COALESCE(SUM(result = 'recognized'), 0) AS recognized, MAX(scanned_at) AS last_scan,
            (SELECT COUNT(*) FROM security_reports r WHERE r.user_id = ? AND r.status = 'open') AS open_reports
            FROM rfid_scans WHERE user_id = ? AND source = 'card'", 'ii', [$selectedId, $selectedId])->fetch_assoc();
        $history = run_query($conn, 'SELECT id, rfid_number, result, direction, reader_location, scanned_at FROM rfid_scans WHERE user_id = ? ORDER BY scanned_at DESC, id DESC LIMIT 100', 'i', [$selectedId]);
    }
}

$error = flash('error');
$ok = flash('ok');
$activeNav = 'users';
$pageTitle = 'User Management | Campus Presence';
$pageHeading = 'User Management';
require __DIR__ . '/../includes/admin_layout_start.php';
$statusChips = [
    'all' => ['All users', (int) $summary['total'], ''],
    'active' => ['Active', (int) $summary['active'], 'ok'],
    'flagged' => ['Flagged', (int) $summary['flagged'], 'warn'],
    'banned' => ['Banned', (int) $summary['banned'], 'danger'],
    'no_rfid' => ['No RFID linked', (int) $summary['no_rfid'], 'muted'],
    'temporary' => ['Temporary Users', (int) $conn->query("SELECT COUNT(*) AS n FROM temporary_rfid_profiles t WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)")->fetch_assoc()['n'], ''],
];
?>
<div class="dashboard-head">
    <div><h2>Users</h2><p class="page-subtitle"><?php echo number_format((int) $summary['total']); ?> registered accounts · Email addresses and passwords are read-only here</p></div>
    <div class="dashboard-head-actions">
        <?php if ((int) $summary['pending'] > 0): ?><a class="btn btn-outline" href="role_requests.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-user-check"/></svg>Role requests <span class="nav-count"><?php echo (int) $summary['pending']; ?></span></a><?php endif; ?>
        <?php if (admin_can('users.manage')): ?><button type="button" class="btn btn-outline" data-programs-open><svg class="nav-icon" aria-hidden="true"><use href="#icon-building"/></svg>Programs</button><?php endif; ?>
        <a class="btn btn-outline" href="<?php echo e(users_url($params, ['export' => 'csv', 'page' => null, 'status' => $params['status'] === 'temporary' ? 'all' : $params['status']])); ?>"><svg class="nav-icon" aria-hidden="true"><use href="#icon-clipboard"/></svg><?php echo $params['status'] === 'temporary' ? 'Export registered CSV' : 'Export CSV'; ?></a>
        <?php if (admin_can('users.manage')): ?><button type="button" class="btn btn-outline" data-temporary-add title="RFID only: a card that works at the gate before its owner registers"><svg class="nav-icon" aria-hidden="true" viewBox="0 0 24 24"><rect x="3" y="6" width="18" height="12" rx="2"/><path d="M7 12h4M15 10v4"/></svg>Add temporary user</button><?php endif; ?>
        <?php if (admin_can('users.manage')): ?><button type="button" class="btn" data-add-user-open><svg class="nav-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>Add user</button><?php endif; ?>
    </div>
</div>
<?php if (admin_can('users.manage')):
    $addOld = isset($_GET['add']) ? (array) ($_SESSION['add_user_old'] ?? []) : [];
    $addRole = ($addOld['account_role'] ?? 'student') === 'employee' ? 'employee' : 'student';
    // A readable temporary password to start from (the admin can change it): three short chunks and a number.
    $tempPassword = implode('-', array_map(static fn() => substr(str_shuffle('abcdefghjkmnpqrstuvwxyz'), 0, 4), [1, 2, 3])) . '-' . random_int(10, 99);
?>
<dialog class="record-editor-dialog add-user-dialog" id="add-user-dialog" aria-labelledby="add-user-title"<?php echo isset($_GET['add']) ? ' data-open-on-load' : ''; ?>>
    <form class="record-editor-form add-user-form" method="post" action="<?php echo e(users_url($params)); ?>" data-native>
        <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="create_user">
        <header class="add-user-head">
            <div><h2 id="add-user-title">Add a user</h2><p>A student or employee account. They sign in with the temporary password below and choose their own first.</p></div>
            <button type="button" class="btn-outline btn-sm" data-add-user-close aria-label="Close">&#x2715;</button>
        </header>
        <?php if (isset($_GET['add']) && $error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
        <div class="ca-segment add-user-role" role="radiogroup" aria-label="Account type">
            <label><input type="radio" name="account_role" value="student" <?php echo $addRole === 'student' ? 'checked' : ''; ?>><span>Student</span></label>
            <label><input type="radio" name="account_role" value="employee" <?php echo $addRole === 'employee' ? 'checked' : ''; ?>><span>Employee</span></label>
            <?php if (admin_can('rbac.manage')): ?><label title="A staff account that can only use the RFID scanner (gate stations, IoT readers)"><input type="radio" name="account_role" value="scanner"><span>Scanner</span></label><?php endif; ?>
        </div>
        <?php if (admin_can('rbac.manage')): ?>
        <!-- Scanner: a staff account (Roles & access makes it), so the form posts there instead. -->
        <input type="hidden" name="role" value="scanner" data-scanner-only disabled>
        <p class="add-user-note" data-scanner-only hidden>A scanner account only records card taps on the RFID scanner: no history, people lists or other pages. Name it after its place, e.g. "Main Gate" "Scanner".</p>
        <?php endif; ?>
        <fieldset class="add-user-group">
            <legend>Name</legend>
            <div class="add-user-grid is-three">
                <label>First name<input name="first_name" maxlength="80" required value="<?php echo e($addOld['first_name'] ?? ''); ?>"></label>
                <label data-person-only><span>Middle name <small>optional</small></span><input name="middle_name" maxlength="80" value="<?php echo e($addOld['middle_name'] ?? ''); ?>"></label>
                <label>Last name<input name="last_name" maxlength="80" required value="<?php echo e($addOld['last_name'] ?? ''); ?>"></label>
            </div>
        </fieldset>
        <fieldset class="add-user-group" data-person-only>
            <legend>School</legend>
            <div class="add-user-grid">
                <label class="is-wide">Program / Department<select name="department_course" required data-add-program><?php echo program_options($conn, (string) ($addOld['department_course'] ?? '')); ?></select></label>
                <label data-add-year>Year level<select name="year_level"><option value="">Not set</option><?php foreach ([1, 2, 3, 4, 5] as $year): ?><option value="<?php echo $year; ?>" <?php echo (string) ($addOld['year_level'] ?? '') === (string) $year ? 'selected' : ''; ?>><?php echo $year . ([1 => 'st', 2 => 'nd', 3 => 'rd'][$year] ?? 'th'); ?> year</option><?php endforeach; ?></select></label>
                <label><span>Student / employee number <small>optional</small></span><input name="id_number" maxlength="30" value="<?php echo e($addOld['id_number'] ?? ''); ?>" placeholder="e.g. 2024-00123"></label>
                <label><span>RFID card number <small>optional</small></span><input name="rfid_number" maxlength="64" value="<?php echo e($addOld['rfid_number'] ?? ''); ?>" autocomplete="off"></label>
            </div>
        </fieldset>
        <fieldset class="add-user-group">
            <legend>Sign-in and contact</legend>
            <div class="add-user-grid">
                <label>Username<input name="username" maxlength="50" required autocapitalize="none" spellcheck="false" value="<?php echo e($addOld['username'] ?? ''); ?>" placeholder="e.g. jdelacruz"></label>
                <label data-person-only><span>Mobile number <small>optional</small></span><input name="phone" type="tel" maxlength="30" value="<?php echo e($addOld['phone'] ?? ''); ?>" placeholder="09XX XXX XXXX"></label>
                <label class="is-wide">Email <small data-scanner-only hidden>optional</small><input name="email" type="email" maxlength="190" required data-add-email value="<?php echo e($addOld['email'] ?? ''); ?>" placeholder="name@example.com"></label>
                <label class="is-wide">Temporary password<span class="add-user-password"><input name="temp_password" minlength="8" maxlength="72" required autocomplete="off" spellcheck="false" value="<?php echo e($tempPassword); ?>"><button type="button" class="btn-outline btn-sm" data-copy-password>Copy</button></span><small>Give this to them privately. They pick their own password the first time they sign in.</small></label>
            </div>
        </fieldset>
        <div class="dialog-actions"><button type="button" class="btn btn-outline" data-add-user-close>Cancel</button><button type="submit">Add user</button></div>
    </form>
</dialog>
<script>
    (() => {
        const dialog = document.getElementById('add-user-dialog');
        document.querySelector('[data-add-user-open]').addEventListener('click', () => dialog.showModal());
        dialog.querySelectorAll('[data-add-user-close]').forEach((button) => button.addEventListener('click', () => dialog.close()));
        if (dialog.hasAttribute('data-open-on-load')) dialog.showModal();
        // Students pick a program and a year; employees pick a department.
        const program = dialog.querySelector('[data-add-program]');
        const form = dialog.querySelector('form'), personAction = form.getAttribute('action');
        const syncRole = () => {
            const role = dialog.querySelector('input[name="account_role"]:checked').value;
            // Scanner: a staff account made by Roles & access (rbac.php), with only a name, username, email and password.
            const scanner = role === 'scanner';
            dialog.querySelectorAll('[data-person-only]').forEach((element) => {
                element.hidden = scanner;
                element.querySelectorAll('input, select').forEach((input) => { input.disabled = scanner; });
                if (element.matches('input, select')) element.disabled = scanner;
            });
            dialog.querySelectorAll('[data-scanner-only]').forEach((element) => { element.hidden = !scanner; if (element.matches('input')) element.disabled = !scanner; });
            form.setAttribute('action', scanner ? 'rbac.php' : personAction);
            form.querySelector('input[name="action"]').value = scanner ? 'create_staff' : 'create_user';
            form.querySelector('input[name="temp_password"], input[name="password"]').name = scanner ? 'password' : 'temp_password';
            form.querySelector('[data-add-email]').required = !scanner;
            if (scanner) return;
            dialog.querySelector('[data-add-year]').hidden = role !== 'student';
            program.querySelectorAll('option[data-role]').forEach((option) => { option.hidden = option.dataset.role !== role; option.disabled = option.hidden; });
            program.querySelectorAll('optgroup').forEach((group) => { group.hidden = ![...group.querySelectorAll('option')].some((option) => !option.hidden); });
            if (program.selectedOptions[0]?.disabled) program.value = '';
        };
        dialog.querySelectorAll('input[name="account_role"]').forEach((input) => input.addEventListener('change', syncRole));
        syncRole();
        dialog.querySelector('[data-copy-password]').addEventListener('click', async (event) => {
            const input = dialog.querySelector('.add-user-password input');
            try { await navigator.clipboard.writeText(input.value); event.target.textContent = 'Copied'; } catch (_) { input.select(); }
            setTimeout(() => { event.target.textContent = 'Copy'; }, 1500);
        });
    })();
</script>
<?php endif; ?>
<?php if (admin_can('users.manage')): $programGroups = programs_by_department($conn); $programCounts = program_member_counts($conn); ?>
<dialog class="record-editor-dialog programs-dialog" id="programs-dialog" aria-labelledby="programs-title"<?php echo isset($_GET['programs']) ? ' data-open-on-load' : ''; ?>>
    <div class="programs-dialog-body">
        <header class="programs-head">
            <div><h2 id="programs-title">Programs</h2><p>What people choose from at sign-up and in their profile. Students pick a program; employees pick a department.</p></div>
            <button type="button" class="btn-outline btn-sm" data-programs-close aria-label="Close">✕</button>
        </header>
        <?php if (isset($_GET['programs']) && ($error || $ok)): ?><div class="alert <?php echo $error ? 'alert-error' : 'alert-ok'; ?>"><?php echo e($error ?: $ok); ?></div><?php endif; ?>
        <form class="programs-add" method="post" action="<?php echo e(users_url($params)); ?>" data-native>
            <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="add_program">
            <h3>Add a program</h3>
            <div class="programs-add-grid">
                <label>Department<input name="program_department" list="program-departments" maxlength="80" required placeholder="Pick one or type a new department"></label>
                <datalist id="program-departments"><?php foreach (array_keys($programGroups) as $department): ?><option value="<?php echo e($department); ?>"><?php endforeach; ?></datalist>
                <label>Program name<input name="program_name" maxlength="150" required placeholder="e.g. Bachelor of Science in Information Systems (BSIS)"></label>
                <label>Short name<input name="program_code" maxlength="60" required placeholder="e.g. BSIS"><small>Saved on profiles and shown in lists</small></label>
            </div>
            <button type="submit" class="btn-sm">Add program</button>
        </form>
        <div class="programs-list">
            <?php foreach ($programGroups as $department => $programs): ?>
                <section>
                    <h3><?php echo e($department); ?><?php if (!empty($programCounts[$department])): ?> <small><?php echo number_format($programCounts[$department]); ?> employee<?php echo $programCounts[$department] === 1 ? '' : 's'; ?></small><?php endif; ?></h3>
                    <ul>
                        <?php foreach ($programs as $program): $members = $programCounts[$program['code']] ?? 0; ?>
                            <li>
                                <span><strong><?php echo e($program['code']); ?></strong><small><?php echo e($program['name']); ?></small></span>
                                <span class="programs-count"><?php echo number_format($members); ?> <?php echo $members === 1 ? 'person' : 'people'; ?></span>
                                <form method="post" action="<?php echo e(users_url($params)); ?>" data-native>
                                    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
                                    <input type="hidden" name="action" value="remove_program">
                                    <input type="hidden" name="program_id" value="<?php echo (int) $program['id']; ?>">
                                    <button type="submit" class="btn-outline btn-sm programs-remove" data-confirm-remove="<?php echo e($program['code']); ?>" data-members="<?php echo (int) $members; ?>">Remove</button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endforeach; ?>
            <p class="programs-note">Employees can also choose “<?php echo e(PROGRAMS_OFFICE); ?>”.</p>
        </div>
    </div>
</dialog>
<script>
    (() => {
        const dialog = document.getElementById('programs-dialog');
        if (!dialog) return;
        document.querySelector('[data-programs-open]')?.addEventListener('click', () => dialog.showModal());
        dialog.querySelector('[data-programs-close]').addEventListener('click', () => dialog.close());
        dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
        dialog.querySelectorAll('[data-confirm-remove]').forEach((button) => button.addEventListener('click', (event) => {
            const members = Number(button.dataset.members);
            const note = members ? `\n\n${members} ${members === 1 ? 'person keeps' : 'people keep'} it on their profile, but nobody new can choose it.` : '';
            if (!confirm(`Remove ${button.dataset.confirmRemove} from the list?${note}`)) event.preventDefault();
        }));
        if (dialog.hasAttribute('data-open-on-load')) dialog.showModal();
    })();
</script>
<?php endif; ?>
<?php if (!$selectedUser && !isset($_GET['programs'])): ?>
<?php if ($error): ?><div class="alert alert-error"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($ok): ?><div class="alert alert-ok"><?php echo e($ok); ?></div><?php endif; ?>
<?php endif; ?>

<nav class="user-status-chips" data-ajax-tabs aria-label="Filter by account status">
    <?php foreach ($statusChips as $key => [$label, $count, $tone]): ?>
        <a data-ajax-link class="user-status-chip <?php echo $tone ? 'user-status-chip-' . $tone : ''; ?> <?php echo $params['status'] === $key ? 'is-active' : ''; ?>" href="<?php echo e(users_url($params, ['status' => $key, 'page' => null])); ?>" <?php echo $params['status'] === $key ? 'aria-current="true"' : ''; ?>><span><?php echo e($label); ?></span><strong><?php echo number_format($count); ?></strong></a>
    <?php endforeach; ?>
</nav>

<?php if ($params['status'] === 'temporary'): ?>
<?php require __DIR__ . '/../includes/temporary_user_directory.php'; ?>
<?php else: ?>
<section class="card user-directory" data-ajax-region>
    <form class="user-filter-bar" method="get" action="users.php" role="search">
        <?php if ($params['status'] !== 'all'): ?><input type="hidden" name="status" value="<?php echo e($params['status']); ?>"><?php endif; ?>
        <label class="user-filter-search"><span class="visually-hidden">Search users</span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg><input type="search" name="q" value="<?php echo e($params['q']); ?>" placeholder="Search name, username, email, RFID or department"></label>
        <label><span class="visually-hidden">Role</span><select name="role" data-auto-submit><option value="all">All roles</option><option value="student" <?php echo $params['role'] === 'student' ? 'selected' : ''; ?>>Students</option><option value="employee" <?php echo $params['role'] === 'employee' ? 'selected' : ''; ?>>Employees</option></select></label>
        <label><span class="visually-hidden">Department</span><select name="dept" data-auto-submit><option value="">All departments</option><?php while ($department = $departments->fetch_assoc()): ?><option value="<?php echo e($department['department_course']); ?>" <?php echo $params['dept'] === $department['department_course'] ? 'selected' : ''; ?>><?php echo e($department['department_course']); ?> (<?php echo (int) $department['total']; ?>)</option><?php endwhile; ?></select></label>
        <label><span class="visually-hidden">Sort</span><select name="sort" data-auto-submit><option value="name">Sort: Name</option><option value="newest" <?php echo $params['sort'] === 'newest' ? 'selected' : ''; ?>>Sort: Newest</option><option value="last_scan" <?php echo $params['sort'] === 'last_scan' ? 'selected' : ''; ?>>Sort: Last scan</option></select></label>
        <button type="submit">Search</button>
        <?php if ($hasFilters): ?><a class="btn btn-outline" href="users.php" data-ajax-link>Reset</a><?php endif; ?>
    </form>

    <div class="user-list-meta">
        <span><?php echo $filteredTotal === 0 ? 'No matching users' : sprintf('Showing %s–%s of %s', number_format($offset + 1), number_format(min($offset + USERS_PER_PAGE, $filteredTotal)), number_format($filteredTotal)); ?></span>
        <span class="muted">Click a row to manage the account</span>
    </div>

    <?php if ($users->num_rows === 0): ?>
        <div class="empty-state user-empty"><span class="user-empty-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="10" cy="8" r="4"/><path d="M3 20a7 7 0 0 1 11-5.7M16 16l5 5M21 16l-5 5"/></svg></span><strong>No users found</strong><p><?php echo $hasFilters ? 'Try a different search or clear the filters.' : 'Registered accounts will appear here.'; ?></p><?php if ($hasFilters): ?><a class="btn btn-outline btn-sm" href="users.php" data-ajax-link>Clear filters</a><?php endif; ?></div>
    <?php else: ?>
    <div class="table-wrap">
        <table class="users-table">
            <thead><tr>
                <th class="cell-check"><input type="checkbox" id="select-all-users" aria-label="Select all users on this page"></th>
                <th>User</th><th>Department</th><th>Role</th><th>RFID</th><th>Last scan</th><th>Status</th><th><span class="visually-hidden">Actions</span></th>
            </tr></thead>
            <tbody>
            <?php while ($user = $users->fetch_assoc()): $manageUrl = users_url($params, ['id' => (int) $user['id']]); $fullName = trim($user['first_name'] . ' ' . $user['last_name']); ?>
                <tr class="user-row <?php echo (int) $user['id'] === $selectedId ? 'is-current' : ''; ?>" data-user-href="<?php echo e($manageUrl); ?>">
                    <td class="cell-check"><input type="checkbox" class="user-select" name="user_ids[]" value="<?php echo (int) $user['id']; ?>" form="bulk-users" aria-label="Select <?php echo e($fullName); ?>"></td>
                    <td><div class="user-identity"><?php echo user_avatar($user); ?><div><a class="user-name-link" href="<?php echo e($manageUrl); ?>" data-user-open><?php echo e($fullName); ?></a><small><?php echo $user['id_number'] ? '<span class="user-id-number">' . e($user['id_number']) . '</span> · ' : ''; ?>@<?php echo e($user['username']); ?> · <?php echo e($user['email']); ?></small></div></div></td>
                    <td><span class="user-dept"><?php echo e($user['department_course']); ?></span><?php if (!empty($user['year_level']) && $user['account_role'] === 'student'): ?><small class="muted">Year <?php echo (int) $user['year_level']; ?></small><?php endif; ?></td>
                    <td><span class="role-badge role-badge-<?php echo e($user['account_role']); ?>"><?php echo e(ucfirst((string) $user['account_role'])); ?></span><?php echo staff_user_badge($user['staff_role'] ?? null); ?><?php if ($user['role_request_status'] === 'pending'): ?><small class="role-pending">Request pending</small><?php endif; ?></td>
                    <td><?php if (!empty($user['rfid_number'])): ?><?php echo rfid_masked($user['rfid_number']); ?><?php else: ?><span class="muted">Not linked</span><?php endif; ?></td>
                    <td class="cell-nowrap <?php echo $user['last_scan_at'] ? '' : 'muted'; ?>"><?php echo e(friendly_time($user['last_scan_at'])); ?></td>
                    <td><div class="user-badges"><?php if (!empty($user['is_banned'])): ?><span class="scan-badge scan-badge-error">Banned</span><?php else: ?><span class="scan-badge scan-badge-ok">Active</span><?php endif; ?><?php if (!empty($user['is_flagged'])): ?><span class="scan-badge scan-badge-warn" <?php echo !empty($user['flag_note']) ? 'title="' . e($user['flag_note']) . '"' : ''; ?>>Flagged</span><?php endif; ?></div></td>
                    <td class="cell-actions"><a class="btn btn-outline btn-sm" href="<?php echo e($manageUrl); ?>" data-user-open>Manage</a></td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
    </div>
    <?php if ($pageCount > 1): ?>
    <nav class="pagination" aria-label="User list pages">
        <?php if ($params['page'] > 1): ?><a class="btn btn-outline btn-sm" href="<?php echo e(users_url($params, ['page' => $params['page'] - 1])); ?>" data-ajax-link>Previous</a><?php else: ?><span class="btn btn-outline btn-sm" aria-disabled="true">Previous</span><?php endif; ?>
        <span>Page <?php echo $params['page']; ?> of <?php echo $pageCount; ?></span>
        <?php if ($params['page'] < $pageCount): ?><a class="btn btn-outline btn-sm" href="<?php echo e(users_url($params, ['page' => $params['page'] + 1])); ?>" data-ajax-link>Next</a><?php else: ?><span class="btn btn-outline btn-sm" aria-disabled="true">Next</span><?php endif; ?>
    </nav>
    <?php endif; ?>
    <?php endif; ?>
</section>

<?php endif; ?>

<form class="bulk-bar" id="bulk-users" method="post" action="<?php echo e(users_url($params)); ?>" hidden>
    <input type="hidden" name="action" value="bulk_status"><input type="hidden" name="return_query" value="<?php echo e($returnQuery); ?>">
    <strong data-selected-count>0 selected</strong>
    <label><span class="visually-hidden">Bulk action</span><select name="bulk_op" required><option value="">Choose action…</option><option value="flag">Flag for review</option><option value="unflag">Remove flag</option><option value="ban">Ban from signing in</option><option value="unban">Lift ban</option></select></label>
    <button type="submit">Apply</button>
    <button type="button" class="bulk-bar-clear" data-clear-selection>Clear</button>
</form>

<div id="user-manage-root">
<?php if ($selectedUser): $selectedName = trim($selectedUser['first_name'] . ' ' . $selectedUser['last_name']); $formAction = e(users_url($params, ['id' => $selectedId])); ?>
<dialog class="user-manage-dialog" id="user-manage-dialog" tabindex="-1" autofocus data-close-href="<?php echo e(users_url($params)); ?>" aria-labelledby="user-manage-title">
    <header class="user-manage-head">
        <?php echo user_avatar($selectedUser, 'user-avatar user-avatar-lg'); ?>
        <div class="user-manage-identity">
            <h2 id="user-manage-title"><?php echo e($selectedName); ?></h2>
            <p>@<?php echo e($selectedUser['username']); ?> · <?php echo e($selectedUser['email']); ?></p>
            <div class="user-badges">
                <?php if (!empty($selectedUser['is_banned'])): ?><span class="scan-badge scan-badge-error">Banned</span><?php else: ?><span class="scan-badge scan-badge-ok">Active</span><?php endif; ?>
                <?php if (!empty($selectedUser['is_flagged'])): ?><span class="scan-badge scan-badge-warn">Flagged</span><?php endif; ?>
                <span class="role-badge role-badge-<?php echo e($selectedUser['account_role']); ?>"><?php echo e(ucfirst((string) $selectedUser['account_role'])); ?></span><?php echo staff_user_badge($selectedUser['staff_role'] ?? null); ?>
                <?php if (!empty($selectedUser['email_2fa_enabled'])): ?><span class="scan-badge scan-badge-exit">2-step sign-in</span><?php endif; ?>
                <?php if (empty($selectedUser['email_verified_at'])): ?><span class="scan-badge scan-badge-warn">Email unverified</span><?php endif; ?>
            </div>
        </div>
        <button type="button" class="user-manage-close" data-manage-close aria-label="Close">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
        </button>
    </header>
    <div class="user-manage-stats">
        <div><span>Total scans</span><strong><?php echo number_format((int) $userStats['total']); ?></strong></div>
        <div><span>Last scan</span><strong><?php echo e(friendly_time($userStats['last_scan'])); ?></strong></div>
        <div><span>Open reports</span><strong class="<?php echo (int) $userStats['open_reports'] > 0 ? 'text-danger' : ''; ?>"><?php if ((int) $userStats['open_reports'] > 0): ?><a href="security.php?tab=reports&amp;status=open&amp;q=<?php echo rawurlencode($selectedUser['username']); ?>"><?php echo (int) $userStats['open_reports']; ?> · Review</a><?php else: ?>0<?php endif; ?></strong></div>
        <div><span>Member since</span><strong><?php echo e(date('M j, Y', strtotime($selectedUser['created_at']))); ?></strong></div>
    </div>
    <?php if ($error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
    <?php if ($ok): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>
    <div class="user-manage-tabs" role="tablist" aria-label="Manage user">
        <button type="button" role="tab" id="user-tab-profile" data-tab="profile" aria-controls="user-panel-profile" aria-selected="true">Profile</button>
        <button type="button" role="tab" id="user-tab-access" data-tab="access" aria-controls="user-panel-access" aria-selected="false">Access &amp; status</button>
        <button type="button" role="tab" id="user-tab-history" data-tab="history" aria-controls="user-panel-history" aria-selected="false">Scan history <span class="tab-count"><?php echo number_format((int) $userStats['total']); ?></span></button>
    </div>
    <div class="user-manage-body">
        <section class="user-manage-panel" role="tabpanel" id="user-panel-profile" aria-labelledby="user-tab-profile">
            <form class="user-manage-form" method="post" action="<?php echo $formAction; ?>">
                <input type="hidden" name="user_id" value="<?php echo $selectedId; ?>"><input type="hidden" name="action" value="update_user"><input type="hidden" name="return_query" value="<?php echo e($returnQuery); ?>">
                <fieldset><legend>Identity</legend>
                    <div class="user-form-grid">
                        <div><label for="manage-first-name">First name</label><input id="manage-first-name" name="first_name" type="text" maxlength="80" required value="<?php echo e($selectedUser['first_name']); ?>"></div>
                        <div><label for="manage-middle-name">Middle name <span class="optional">Optional</span></label><input id="manage-middle-name" name="middle_name" type="text" maxlength="80" value="<?php echo e($selectedUser['middle_name'] ?? ''); ?>"></div>
                        <div><label for="manage-last-name">Last name</label><input id="manage-last-name" name="last_name" type="text" maxlength="80" required value="<?php echo e($selectedUser['last_name']); ?>"></div>
                        <div><label for="manage-username">Username</label><input id="manage-username" name="username" type="text" maxlength="50" required autocomplete="off" value="<?php echo e($selectedUser['username']); ?>"></div>
                        <div><label for="manage-id-number">Student / employee number <span class="optional">used to sign in</span></label><input id="manage-id-number" name="id_number" type="text" maxlength="30" autocomplete="off" class="settings-mono" value="<?php echo e($selectedUser['id_number'] ?? ''); ?>" placeholder="Not set"></div>
                    </div>
                </fieldset>
                <fieldset><legend>Contact</legend>
                    <div class="user-form-grid">
                        <div><label for="manage-email">Email <span class="optional">Read-only</span></label><input id="manage-email" type="email" value="<?php echo e($selectedUser['email']); ?>" disabled></div>
                        <div><label for="manage-phone">Phone <span class="settings-optional">optional</span></label><input id="manage-phone" name="phone" type="tel" maxlength="30" value="<?php echo e($selectedUser['phone']); ?>"></div>
                    </div>
                </fieldset>
                <fieldset><legend>Campus &amp; card</legend>
                    <div class="user-form-grid">
                        <div class="user-form-wide"><label for="manage-department">Program / Department</label><select id="manage-department" name="department_course" required><?php echo program_options($conn, (string) $selectedUser['department_course']); ?></select></div>
                        <div><label for="manage-role">Account role</label><select id="manage-role" name="account_role" data-role-select <?php echo staff_user_linked_role($conn, (int) $selectedUser['id']) ? 'disabled title="Staff profiles use the Employee role"' : ''; ?>><option value="student" <?php echo $selectedUser['account_role'] === 'student' ? 'selected' : ''; ?>>Student</option><option value="employee" <?php echo $selectedUser['account_role'] === 'employee' ? 'selected' : ''; ?>>Employee</option></select></div>
                        <div data-year-field><label for="manage-year">Year level</label><select id="manage-year" name="year_level"><option value="">Not set</option><?php for ($year = 1; $year <= 5; $year++): ?><option value="<?php echo $year; ?>" <?php echo (int) ($selectedUser['year_level'] ?? 0) === $year ? 'selected' : ''; ?>>Year <?php echo $year; ?></option><?php endfor; ?></select></div>
                        <div class="user-form-wide"><label for="manage-rfid">RFID number <span class="optional"><?php echo empty($selectedUser['rfid_supported']) ? 'User marked their ID as not RFID supported' : 'Leave blank to unlink'; ?></span></label><input id="manage-rfid" name="rfid_number" type="text" maxlength="64" autocomplete="off" value="<?php echo e($selectedUser['rfid_number'] ?? ''); ?>" placeholder="No card linked"></div>
                    </div>
                </fieldset>
                <?php if (accessibility_staff_can_see()): // Privacy notice: sex and assistance are for campus safety staff (Admin, DRRM, Security) only
                    $selectedAccess = accessibility_load($conn, $selectedId); ?>
                <fieldset><legend>Sex and assistance <span class="optional">Set by the user in their profile</span></legend>
                    <div class="user-form-grid">
                        <div><span class="user-readonly-label">Sex</span><p class="user-readonly"><?php echo e($selectedAccess['sex'] ? SEX_OPTIONS[$selectedAccess['sex']] : 'Not given'); ?></p></div>
                        <div class="user-form-wide"><span class="user-readonly-label">Accessibility / special assistance</span><p class="user-readonly<?php echo $selectedAccess['needs'] && $selectedAccess['needs'] !== ['prefer_not'] ? ' is-assist' : ''; ?>"><?php echo e(accessibility_summary($selectedAccess)); ?></p></div>
                    </div>
                </fieldset>
                <?php endif; ?>
                <div class="user-manage-actions"><span class="muted">Passwords are never shown or changed here.</span><button type="submit">Save profile</button></div>
            </form>
        </section>

        <section class="user-manage-panel" role="tabpanel" id="user-panel-access" aria-labelledby="user-tab-access" hidden>
            <form class="user-manage-form" method="post" action="<?php echo $formAction; ?>">
                <input type="hidden" name="user_id" value="<?php echo $selectedId; ?>"><input type="hidden" name="action" value="set_status"><input type="hidden" name="return_query" value="<?php echo e($returnQuery); ?>">
                <label class="switch-row"><span><strong>Ban from signing in</strong><small>The user is signed out and can't access the portal until the ban is lifted.</small></span><input type="checkbox" name="is_banned" value="1" <?php echo !empty($selectedUser['is_banned']) ? 'checked' : ''; ?>></label>
                <label class="switch-row"><span><strong>Flag for review</strong><small>Marks the account for other administrators. The user isn't notified.</small></span><input type="checkbox" name="is_flagged" value="1" data-flag-toggle <?php echo !empty($selectedUser['is_flagged']) ? 'checked' : ''; ?>></label>
                <div data-flag-note-field><label for="manage-flag-note">Flag note</label><textarea id="manage-flag-note" name="flag_note" maxlength="255" rows="2" placeholder="Why is this account flagged?"><?php echo e($selectedUser['flag_note'] ?? ''); ?></textarea></div>
                <div class="user-manage-actions"><span class="muted">Changes are recorded in the admin audit log.</span><button type="submit">Save access</button></div>
            </form>
            <div class="danger-zone">
                <div><strong>Delete this account</strong><p>Permanently removes the user with their scan history and security reports. This cannot be undone.</p></div>
                <form method="post" action="<?php echo $formAction; ?>" class="danger-zone-form">
                    <input type="hidden" name="user_id" value="<?php echo $selectedId; ?>"><input type="hidden" name="action" value="delete_user"><input type="hidden" name="return_query" value="<?php echo e($returnQuery); ?>">
                    <label for="confirm-delete-username">Type <code><?php echo e($selectedUser['username']); ?></code> to confirm</label>
                    <div class="danger-zone-row"><input id="confirm-delete-username" name="confirm_username" type="text" autocomplete="off" data-delete-confirm="<?php echo e($selectedUser['username']); ?>"><button class="btn-danger" type="submit" data-delete-submit disabled>Delete user</button></div>
                </form>
            </div>
        </section>

        <section class="user-manage-panel" role="tabpanel" id="user-panel-history" aria-labelledby="user-tab-history" hidden>
            <?php if ($history->num_rows === 0): ?>
                <div class="empty-state"><strong>No scans yet</strong><p>Card reads for this user will appear here.</p></div>
            <?php else: ?>
            <?php if ((int) $userStats['total'] > 100): ?><p class="muted">Showing the latest 100 of <?php echo number_format((int) $userStats['total']); ?> scans.</p><?php endif; ?>
            <div class="table-wrap"><table><thead><tr><th>Date &amp; time</th><th>Reader</th><th>RFID</th><th>Result</th><th><span class="visually-hidden">Actions</span></th></tr></thead><tbody>
            <?php while ($scan = $history->fetch_assoc()): ?><tr>
                <td class="cell-nowrap"><?php echo e(date('M j, Y · g:i A', strtotime($scan['scanned_at']))); ?></td>
                <td><?php echo e($scan['reader_location'] ?: 'Main Gate'); ?></td>
                <td><?php echo rfid_masked($scan['rfid_number']); ?></td>
                <td><span class="scan-badge <?php echo $scan['result'] !== 'recognized' ? 'scan-badge-error' : (($scan['direction'] ?? 'entry') === 'exit' ? 'scan-badge-exit' : 'scan-badge-entry'); ?>"><?php echo e($scan['result'] === 'recognized' ? ucfirst($scan['direction'] ?? 'entry') : ucfirst($scan['result'])); ?></span></td>
                <td class="cell-actions"><div class="row-actions"><button type="button" class="btn btn-outline btn-sm open-user-scan-editor" data-id="<?php echo (int) $scan['id']; ?>" data-time="<?php echo e(date('Y-m-d\\TH:i', strtotime($scan['scanned_at']))); ?>" data-rfid="<?php echo e($scan['rfid_number']); ?>" data-result="<?php echo e($scan['result']); ?>">Edit</button><form method="post" action="<?php echo $formAction; ?>" onsubmit="return confirm('Delete this scan history entry?');"><input type="hidden" name="user_id" value="<?php echo $selectedId; ?>"><input type="hidden" name="scan_id" value="<?php echo (int) $scan['id']; ?>"><input type="hidden" name="action" value="delete_scan"><input type="hidden" name="return_query" value="<?php echo e($returnQuery); ?>"><button class="btn-icon-danger" type="submit" aria-label="Delete scan" title="Delete scan"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6m4-6v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg></button></form></div></td>
            </tr><?php endwhile; ?>
            </tbody></table></div>
            <?php endif; ?>
        </section>
    </div>
</dialog>
<dialog class="record-editor-dialog" id="user-scan-editor" aria-labelledby="user-scan-editor-title"><form method="post" action="<?php echo $formAction; ?>" class="record-editor-form"><input type="hidden" name="user_id" value="<?php echo $selectedId; ?>"><input type="hidden" name="scan_id"><input type="hidden" name="action" value="update_scan"><input type="hidden" name="return_query" value="<?php echo e($returnQuery); ?>"><h2 id="user-scan-editor-title">Edit scan record</h2><label>Date and time<input type="datetime-local" name="scanned_at" required></label><label>RFID number<input name="rfid_number" maxlength="64" required></label><label>Result<select name="result"><option value="recognized">Recognized</option><option value="unrecognized">Unrecognized</option></select></label><div class="dialog-actions"><button type="button" class="btn btn-outline close-record-editor">Cancel</button><button type="submit">Save changes</button></div></form></dialog>
<?php elseif ($selectedId): ?>
<div class="alert alert-error">That user could not be found. They may have been deleted.</div>
<?php endif; ?>
</div>
<script>
(() => {
    const tabKey = 'campus-users-manage-tab';
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;

    function addCsrf(container) {
        if (!csrf) return;
        container.querySelectorAll('form').forEach((form) => {
            if ((form.getAttribute('method') || '').toLowerCase() !== 'post' || form.querySelector('input[name="_csrf"]')) return;
            const input = document.createElement('input');
            input.type = 'hidden'; input.name = '_csrf'; input.value = csrf;
            form.appendChild(input);
        });
    }

    function setupManageDialog() {
        const dialog = document.getElementById('user-manage-dialog');
        if (!dialog) return;
        addCsrf(document.getElementById('user-manage-root'));

        const tabs = [...dialog.querySelectorAll('[role="tab"]')];
        const showTab = (name) => {
            tabs.forEach((tab) => {
                const active = tab.dataset.tab === name;
                tab.setAttribute('aria-selected', String(active));
                tab.tabIndex = active ? 0 : -1;
                document.getElementById(tab.getAttribute('aria-controls')).hidden = !active;
            });
            try { sessionStorage.setItem(tabKey, name); } catch (_) {}
        };
        tabs.forEach((tab, index) => {
            tab.addEventListener('click', () => showTab(tab.dataset.tab));
            tab.addEventListener('keydown', (event) => {
                if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return;
                const next = tabs[(index + (event.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
                showTab(next.dataset.tab);
                next.focus();
            });
        });
        let initialTab = 'profile';
        try { initialTab = sessionStorage.getItem(tabKey) || 'profile'; } catch (_) {}
        showTab(tabs.some((tab) => tab.dataset.tab === initialTab) ? initialTab : 'profile');

        dialog.querySelectorAll('[data-manage-close]').forEach((button) => button.addEventListener('click', () => dialog.close()));
        dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
        dialog.addEventListener('close', () => {
            if (!dialog.isConnected) return;
            try { sessionStorage.removeItem(tabKey); } catch (_) {}
            history.replaceState({}, '', dialog.dataset.closeHref || 'users.php');
            document.querySelectorAll('.user-row.is-current').forEach((row) => row.classList.remove('is-current'));
        });

        const roleSelect = dialog.querySelector('[data-role-select]');
        const yearField = dialog.querySelector('[data-year-field]');
        if (roleSelect && yearField) {
            const syncYear = () => { yearField.hidden = roleSelect.value !== 'student'; };
            roleSelect.addEventListener('change', syncYear);
            syncYear();
        }
        const flagToggle = dialog.querySelector('[data-flag-toggle]');
        const flagNote = dialog.querySelector('[data-flag-note-field]');
        if (flagToggle && flagNote) {
            const syncFlag = () => { flagNote.hidden = !flagToggle.checked; };
            flagToggle.addEventListener('change', syncFlag);
            syncFlag();
        }
        const confirmInput = dialog.querySelector('[data-delete-confirm]');
        const deleteButton = dialog.querySelector('[data-delete-submit]');
        if (confirmInput && deleteButton) {
            const syncDelete = () => { deleteButton.disabled = confirmInput.value.trim() !== confirmInput.dataset.deleteConfirm; };
            confirmInput.addEventListener('input', syncDelete);
            syncDelete();
        }

        const scanEditor = document.getElementById('user-scan-editor');
        if (scanEditor) {
            const form = scanEditor.querySelector('form');
            dialog.querySelectorAll('.open-user-scan-editor').forEach((button) => button.addEventListener('click', () => {
                form.elements.scan_id.value = button.dataset.id;
                form.elements.scanned_at.value = button.dataset.time;
                form.elements.rfid_number.value = button.dataset.rfid;
                form.elements.result.value = button.dataset.result;
                scanEditor.showModal();
            }));
            scanEditor.querySelector('.close-record-editor').addEventListener('click', () => scanEditor.close());
            scanEditor.addEventListener('click', (event) => { if (event.target === scanEditor) scanEditor.close(); });
        }

        if (!dialog.open) {
            dialog.showModal();
            dialog.focus();
        }
    }

    function setupDirectory() {
        const bulkForm = document.getElementById('bulk-users');
        const boxes = [...document.querySelectorAll('.user-select')];
        const selectAll = document.getElementById('select-all-users');
        if (bulkForm) {
            const counter = bulkForm.querySelector('[data-selected-count]');
            const sync = () => {
                const selected = boxes.filter((box) => box.checked).length;
                bulkForm.hidden = selected === 0;
                counter.textContent = `${selected} selected`;
                if (selectAll) {
                    selectAll.checked = selected > 0 && selected === boxes.length;
                    selectAll.indeterminate = selected > 0 && selected < boxes.length;
                }
                boxes.forEach((box) => box.closest('tr').classList.toggle('is-selected', box.checked));
            };
            boxes.forEach((box) => box.addEventListener('change', sync));
            selectAll?.addEventListener('change', () => { boxes.forEach((box) => { box.checked = selectAll.checked; }); sync(); });
            bulkForm.querySelector('[data-clear-selection]').addEventListener('click', () => { boxes.forEach((box) => { box.checked = false; }); sync(); });
            bulkForm.addEventListener('submit', (event) => {
                const operation = bulkForm.elements.bulk_op.value;
                const selected = boxes.filter((box) => box.checked).length;
                if (operation === 'ban' && !confirm(`Ban ${selected} selected ${selected === 1 ? 'user' : 'users'} from signing in?`)) event.preventDefault();
            });
            sync();
        }
        document.querySelectorAll('[data-auto-submit]').forEach((select) => select.addEventListener('change', () => select.form.requestSubmit()));
        // Search filters as you type (after a short pause), keeping the cursor in the box.
        const searchBox = document.querySelector('.user-filter-search input[name="q"]');
        if (searchBox) {
            let typingTimer = 0;
            searchBox.addEventListener('input', () => {
                clearTimeout(typingTimer);
                typingTimer = setTimeout(() => {
                    const caret = searchBox.selectionStart;
                    searchBox.form.requestSubmit();
                    document.addEventListener('campus:ajax-updated', () => {
                        const box = document.querySelector('.user-filter-search input[name="q"]');
                        if (box) { box.focus(); box.setSelectionRange(caret, caret); }
                    }, { once: true });
                }, 450);
            });
        }
    }

    // Opening a user loads only the dialog markup, so the list, filters and selection stay in place.
    if (!window.campusUsersPageReady) {
        window.campusUsersPageReady = true;
        document.addEventListener('click', async (event) => {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            const link = event.target.closest('a[data-user-open]');
            const row = link ? null : event.target.closest('tr[data-user-href]');
            if (!link && !row) return;
            if (row && event.target.closest('a, button, input, label, select, textarea')) return;
            const root = document.getElementById('user-manage-root');
            if (!root) return;
            event.preventDefault();
            const href = new URL(link ? link.getAttribute('href') : row.dataset.userHref, location.href).href;
            const sourceRow = link ? link.closest('tr') : row;
            sourceRow?.classList.add('is-loading');
            try {
                const response = await fetch(href, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' } });
                if (!response.ok) throw new Error(String(response.status));
                const nextDocument = new DOMParser().parseFromString(await response.text(), 'text/html');
                const nextRoot = nextDocument.getElementById('user-manage-root');
                if (!nextRoot) throw new Error('missing dialog');
                document.getElementById('user-manage-dialog')?.close();
                root.replaceChildren(...nextRoot.childNodes);
                document.querySelectorAll('.user-row.is-current').forEach((current) => current.classList.remove('is-current'));
                sourceRow?.classList.add('is-current');
                history.pushState({}, '', href);
                try { sessionStorage.removeItem(tabKey); } catch (_) {}
                setupManageDialog();
            } catch (_) {
                location.assign(href);
            } finally {
                sourceRow?.classList.remove('is-loading');
            }
        });
    }

    setupDirectory();
    setupManageDialog();
})();
</script>
<?php
$temporaryFormAction = 'users.php?status=temporary';
require __DIR__ . '/../includes/temporary_user_dialog.php';
if (admin_can('users.manage')) { $assignReturnTo = 'temporary_users'; require __DIR__ . '/../includes/assign_card_dialog.php'; }
require __DIR__ . '/../includes/admin_layout_end.php'; ?>
