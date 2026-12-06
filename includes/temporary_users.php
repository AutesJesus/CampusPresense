<?php
/** Temporary card identities never create login accounts or reserve a registered user's RFID. */
function temporary_card_profile(mysqli $conn, string $card): ?array
{
    $stmt = $conn->prepare('SELECT * FROM temporary_rfid_profiles WHERE rfid_number = ? LIMIT 1');
    $stmt->bind_param('s', $card);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

/** "BSIT · 2nd year", or '' when neither is known. */
function temporary_course_label(array $profile): string
{
    $year = (int) ($profile['year_level'] ?? 0);
    $suffix = [1 => 'st', 2 => 'nd', 3 => 'rd'][$year] ?? 'th';
    return implode(' · ', array_filter([(string) ($profile['course'] ?? ''), $year ? "{$year}{$suffix} year" : '']));
}

function temporary_scan_identity(array $profile): array
{
    $course = temporary_course_label($profile);
    return ['id' => null, 'username' => 'Temporary user', 'first_name' => $profile['full_name'], 'last_name' => '',
        'id_number' => $profile['student_id'], 'department_course' => $course !== '' ? 'Temporary user · ' . $course : 'Temporary user', 'profile_picture' => $profile['profile_picture'] ?? null];
}

/**
 * The details form, cleaned up: [details, error]. $withCourse: course, year level and sex are asked too
 * (the full form); without it only the name and school ID are checked and the others are left as they are.
 */
function temporary_details(array $input, bool $withCourse = true): array
{
    $details = ['full_name' => trim((string) ($input['full_name'] ?? '')), 'student_id' => trim((string) ($input['student_id'] ?? '')),
        'course' => null, 'year_level' => null, 'sex' => null];
    if ($details['full_name'] === '' || mb_strlen($details['full_name']) > 200 || $details['student_id'] === '' || mb_strlen($details['student_id']) > 30) {
        return [$details, 'Enter a full name (up to 200 characters) and school ID number (up to 30 characters).'];
    }
    if (!$withCourse) return [$details, null];
    $details['course'] = trim((string) ($input['course'] ?? ''));
    $details['year_level'] = (int) ($input['year_level'] ?? 0);
    $details['sex'] = (string) ($input['sex'] ?? '');
    if ($details['course'] === '' || mb_strlen($details['course']) > 150) return [$details, 'Choose a course.'];
    if ($details['year_level'] < 1 || $details['year_level'] > 5) return [$details, 'Choose a year level.'];
    if (!isset(SEX_OPTIONS[$details['sex']])) return [$details, 'Choose a gender.'];
    return [$details, null];
}

/**
 * Saves the details for a card (new or existing profile) and tags the card's earlier unknown taps.
 * $firstEntry: log a new temporary user's first entry here (false when the device that added it offline has queued it).
 */
function temporary_card_store(mysqli $conn, string $card, array $details, bool $removePhoto = false, bool $firstEntry = true): ?string
{
    try {
        $photo = save_profile_image_upload('temporary_photo');
    } catch (RuntimeException $error) {
        return $error->getMessage();
    }
    $remove = $removePhoto && $photo === null ? 1 : 0;
    $adminId = (int) current_admin()['id'];
    $isNew = temporary_card_profile($conn, $card) === null;
    $stmt = $conn->prepare('INSERT INTO temporary_rfid_profiles (rfid_number, full_name, student_id, course, year_level, sex, created_by, profile_picture) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), student_id = VALUES(student_id), course = COALESCE(VALUES(course), course),
        year_level = COALESCE(VALUES(year_level), year_level), sex = COALESCE(VALUES(sex), sex), profile_picture = IF(? = 1, NULL, COALESCE(VALUES(profile_picture), profile_picture))');
    $stmt->bind_param('ssssisisi', $card, $details['full_name'], $details['student_id'], $details['course'], $details['year_level'], $details['sex'], $adminId, $photo, $remove);
    $stmt->execute();
    $profile = temporary_card_profile($conn, $card);
    // Attach earlier unknown taps for context; their original result and direction stay unchanged.
    $stmt = $conn->prepare('UPDATE rfid_scans SET temporary_profile_id = ? WHERE rfid_number = ? AND user_id IS NULL AND temporary_profile_id IS NULL');
    $stmt->bind_param('is', $profile['id'], $card);
    $stmt->execute();
    // A new temporary user is usually added at the gate while the person is coming in: log their first entry.
    $logged = $isNew && $firstEntry ? temporary_first_entry($conn, (int) $profile['id'], $card) : null;
    admin_audit_log($conn, 'temporary_rfid_saved', 'temporary_rfid_profile', (int) $profile['id'], ['card' => rfid_mask_text($card)] + ($logged ? ['first_entry' => $logged] : []));
    return null;
}

/** Seconds within which another refused tap of the same card is the person trying again, not a new entry or exit. */
const TEMPORARY_RETRY_SECONDS = 120;

/**
 * The first entry of a new temporary user. Staff often add the person later in the day (the card was refused at the
 * gate and only the ID was photographed), so the card's unknown taps from today become theirs, in order: the first is
 * the entry, the next an exit, and so on, each with its own time and reader. A tap within TEMPORARY_RETRY_SECONDS of
 * another is the person trying again and stays as it was. With no tap today, an entry is logged now at the reader this
 * staff member's scanner last used. Returns 'from_tap' or 'new'.
 */
function temporary_first_entry(mysqli $conn, int $profileId, string $card): string
{
    $stmt = $conn->prepare("SELECT id, scanned_at FROM rfid_scans WHERE rfid_number = ? AND result = 'unrecognized' AND user_id IS NULL AND source = 'card'
        AND scanned_at >= CURDATE() ORDER BY scanned_at, id");
    $stmt->bind_param('s', $card);
    $stmt->execute();
    $taps = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $update = $conn->prepare("UPDATE rfid_scans SET result = 'recognized', direction = ?, temporary_profile_id = ? WHERE id = ?");
    $direction = null;
    $previous = null;
    foreach ($taps as $tap) {
        $at = strtotime((string) $tap['scanned_at']);
        $retry = $previous !== null && $at - $previous <= TEMPORARY_RETRY_SECONDS;
        $previous = $at;
        if ($retry) continue;
        $direction = $direction === 'entry' ? 'exit' : 'entry';
        $tapId = (int) $tap['id'];
        $update->bind_param('sii', $direction, $profileId, $tapId);
        $update->execute();
    }
    if ($direction !== null) return 'from_tap';
    $reader = trim((string) ($_SESSION['scanner_location'] ?? '')) ?: 'Main Gate';
    scan_record($conn, (int) current_admin()['id'], $card, 'entry', 'entry', $reader);
    return 'new';
}

/** From Scan History: details for the card of an unknown (or temporary) tap. $more: the course, year and sex form fields. */
function temporary_card_save(mysqli $conn, int $scanId, string $name, string $studentId, bool $removePhoto = false, ?array $more = null): ?string
{
    [$details, $problem] = temporary_details(['full_name' => $name, 'student_id' => $studentId] + ($more ?? []), $more !== null);
    if ($problem) return $problem;
    $stmt = $conn->prepare("SELECT s.rfid_number FROM rfid_scans s WHERE s.id = ? AND s.user_id IS NULL
        AND NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = s.rfid_number AND u.deleted_at IS NULL) LIMIT 1");
    $stmt->bind_param('i', $scanId);
    $stmt->execute();
    $card = $stmt->get_result()->fetch_assoc()['rfid_number'] ?? '';
    if ($card === '') return 'This card is already registered, or the scan no longer exists.';
    return temporary_card_store($conn, $card, $details, $removePhoto);
}

/**
 * Add temporary user (Dashboard, User Management, or synced from a device that added it offline): a card number and its
 * holder's details. $firstEntry false: the offline device queued the first entry itself, so none is logged here.
 */
function temporary_user_create(mysqli $conn, string $card, array $input, bool $firstEntry = true): ?string
{
    $card = trim($card);
    if ($card === '' || strlen($card) > 64) return 'Tap the card on the reader or type its number (up to 64 characters).';
    [$details, $problem] = temporary_details($input);
    if ($problem) return $problem;
    $stmt = $conn->prepare("SELECT (SELECT id FROM users WHERE rfid_number = ? AND deleted_at IS NULL LIMIT 1) AS owner,
        (SELECT id FROM temporary_rfid_profiles WHERE rfid_number = ? LIMIT 1) AS temporary,
        (SELECT card_disabled FROM security_reports WHERE rfid_number = ? AND report_type = 'lost_id' ORDER BY created_at DESC, id DESC LIMIT 1) AS blocked");
    $stmt->bind_param('sss', $card, $card, $card);
    $stmt->execute();
    $check = $stmt->get_result()->fetch_assoc();
    if ($check['owner']) return 'This card already belongs to a registered account.';
    if ($check['temporary']) return 'This card already has a temporary user. Find it in User Management › Temporary Users to edit it.';
    if (!empty($check['blocked'])) return 'This card was reported missing or flagged, so it is blocked.';
    return temporary_card_store($conn, $card, $details, false, $firstEntry);
}

/** Edit from the Temporary Users list. */
function temporary_user_update(mysqli $conn, int $profileId, array $input, bool $removePhoto = false): ?string
{
    [$details, $problem] = temporary_details($input);
    if ($problem) return $problem;
    $stmt = $conn->prepare('SELECT t.rfid_number FROM temporary_rfid_profiles t WHERE t.id = ?
        AND NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL) LIMIT 1');
    $stmt->bind_param('i', $profileId);
    $stmt->execute();
    $card = $stmt->get_result()->fetch_assoc()['rfid_number'] ?? '';
    if ($card === '') return 'This temporary user was already assigned to an account, or no longer exists.';
    return temporary_card_store($conn, $card, $details, $removePhoto);
}

/**
 * Delete from the Temporary Users list (added by mistake, or no longer needed). The card becomes unknown again at the
 * gate. Its past taps stay in Scan History as taps of that card, so gate records and counts are not rewritten.
 */
function temporary_user_delete(mysqli $conn, int $profileId): ?string
{
    $stmt = $conn->prepare('SELECT t.id, t.rfid_number, t.full_name, t.profile_picture FROM temporary_rfid_profiles t WHERE t.id = ?
        AND NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL) LIMIT 1');
    $stmt->bind_param('i', $profileId);
    $stmt->execute();
    $profile = $stmt->get_result()->fetch_assoc();
    if (!$profile) return 'This temporary user was already assigned to an account, or no longer exists.';
    $stmt = $conn->prepare('UPDATE rfid_scans SET temporary_profile_id = NULL WHERE temporary_profile_id = ?');
    $stmt->bind_param('i', $profileId);
    $stmt->execute();
    $taps = $stmt->affected_rows;
    $stmt = $conn->prepare('DELETE FROM temporary_rfid_profiles WHERE id = ?');
    $stmt->bind_param('i', $profileId);
    $stmt->execute();
    $photo = (string) ($profile['profile_picture'] ?? '');
    if (preg_match('~^uploads/profile/[0-9a-f]{32}\.(jpg|png|webp)$~', $photo)) @unlink(__DIR__ . '/../' . $photo);
    admin_audit_log($conn, 'temporary_rfid_deleted', 'temporary_rfid_profile', $profileId, ['card' => rfid_mask_text($profile['rfid_number']), 'taps_kept' => $taps]);
    return null;
}

/**
 * A temporary card now belongs to a registered account (assigned by staff, added at sign-up or in Profile):
 * its taps move to that account, so the owner's history and on-campus status carry on, and the temporary
 * user is removed. Called right after each place that saves a card to an account. Returns how many moved.
 */
function temporary_cards_settle(mysqli $conn): int
{
    $owned = $conn->query("SELECT t.id, t.rfid_number, t.profile_picture, u.id AS user_id FROM temporary_rfid_profiles t
        JOIN users u ON u.rfid_number = t.rfid_number AND u.deleted_at IS NULL")->fetch_all(MYSQLI_ASSOC);
    foreach ($owned as $row) {
        $stmt = $conn->prepare('UPDATE rfid_scans SET user_id = ?, temporary_profile_id = NULL WHERE temporary_profile_id = ?');
        $stmt->bind_param('ii', $row['user_id'], $row['id']);
        $stmt->execute();
        $moved = $stmt->affected_rows;
        $stmt = $conn->prepare('DELETE FROM temporary_rfid_profiles WHERE id = ?');
        $stmt->bind_param('i', $row['id']);
        $stmt->execute();
        $photo = (string) ($row['profile_picture'] ?? '');
        if (preg_match('~^uploads/profile/[0-9a-f]{32}\.(jpg|png|webp)$~', $photo)) @unlink(__DIR__ . '/../' . $photo);
        admin_audit_log($conn, 'temporary_rfid_transferred', 'user', (int) $row['user_id'], ['card' => rfid_mask_text($row['rfid_number']), 'taps_moved' => $moved]);
    }
    return count($owned);
}

/**
 * Sign-up: a new account with no card whose school ID number matches exactly one temporary user gets that card.
 * Only the number is compared (names are typed differently at the gate and at sign-up). If more than one temporary
 * user has the number, staff choose (Temporary users). A card that is already someone's or reported missing (blocked)
 * is left alone. Call temporary_cards_settle() afterwards: the temporary user's taps then move to the account.
 * Returns the linked card, or null.
 */
function temporary_card_claim_at_signup(mysqli $conn, int $userId): ?string
{
    $stmt = $conn->prepare("SELECT id_number, COALESCE(rfid_number, '') AS rfid_number FROM users WHERE id = ? AND deleted_at IS NULL");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $number = id_number_normalize((string) ($user['id_number'] ?? ''));
    if (!$user || $number === '' || $user['rfid_number'] !== '') return null;

    $candidates = $conn->query("SELECT t.id, t.rfid_number, t.student_id FROM temporary_rfid_profiles t
        WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)")->fetch_all(MYSQLI_ASSOC);
    $sameNumber = array_values(array_filter($candidates, static fn(array $row): bool => id_number_normalize((string) $row['student_id']) === $number));
    if (count($sameNumber) !== 1) return null; // none, or more than one card for this ID: staff choose (Temporary users)

    $profile = $sameNumber[0];
    $card = (string) $profile['rfid_number'];
    $blocked = $conn->prepare("SELECT card_disabled FROM security_reports WHERE rfid_number = ? AND report_type = 'lost_id' ORDER BY created_at DESC, id DESC LIMIT 1");
    $blocked->bind_param('s', $card);
    $blocked->execute();
    $report = $blocked->get_result()->fetch_assoc();
    $blocked->close();
    if ($report && (int) $report['card_disabled'] === 1) return null;

    $link = $conn->prepare("UPDATE users SET rfid_number = ?, rfid_supported = 1 WHERE id = ? AND COALESCE(rfid_number, '') = ''");
    $link->bind_param('si', $card, $userId);
    if (!rfid_claim_execute($link) || $link->affected_rows !== 1) { $link->close(); return null; }
    $link->close();
    admin_audit_log($conn, 'rfid_linked_at_signup', 'user', $userId, ['card' => rfid_mask_text($card), 'temporary_user' => (int) $profile['id'], 'matched' => 'school ID']);
    return $card;
}

/** Registered accounts without a card whose ID number matches the temporary user's school ID: [profile id => user row]. */
function temporary_account_matches(mysqli $conn, array $profiles): array
{
    $matches = [];
    $stmt = $conn->prepare("SELECT id, username, first_name, last_name FROM users WHERE id_number = ? AND deleted_at IS NULL AND COALESCE(rfid_number, '') = '' LIMIT 1");
    foreach ($profiles as $profile) {
        $number = id_number_normalize((string) $profile['student_id']);
        if ($number === '') continue;
        $stmt->bind_param('s', $number);
        $stmt->execute();
        if ($user = $stmt->get_result()->fetch_assoc()) $matches[(int) $profile['id']] = $user;
    }
    return $matches;
}
