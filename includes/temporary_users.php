<?php
/** Temporary card identities never create login accounts or reserve a registered user's RFID. */
function temporary_card_profile(mysqli $conn, string $card): ?array
{
    $stmt = $conn->prepare('SELECT * FROM temporary_rfid_profiles WHERE rfid_number = ? LIMIT 1');
    $stmt->bind_param('s', $card);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

function temporary_scan_identity(array $profile): array
{
    return ['id' => null, 'username' => 'Temporary user', 'first_name' => $profile['full_name'], 'last_name' => '',
        'id_number' => $profile['student_id'], 'department_course' => 'Temporary user', 'profile_picture' => $profile['profile_picture'] ?? null];
}

function temporary_card_save(mysqli $conn, int $scanId, string $name, string $studentId, bool $removePhoto = false): ?string
{
    $name = trim($name);
    $studentId = trim($studentId);
    if ($name === '' || mb_strlen($name) > 200 || $studentId === '' || mb_strlen($studentId) > 30) {
        return 'Enter a full name (up to 200 characters) and student ID (up to 30 characters).';
    }
    $stmt = $conn->prepare("SELECT s.rfid_number FROM rfid_scans s WHERE s.id = ? AND s.user_id IS NULL
        AND NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = s.rfid_number AND u.deleted_at IS NULL) LIMIT 1");
    $stmt->bind_param('i', $scanId);
    $stmt->execute();
    $card = $stmt->get_result()->fetch_assoc()['rfid_number'] ?? '';
    if ($card === '') return 'This card is already registered, or the scan no longer exists.';
    try {
        $photo = save_profile_image_upload('temporary_photo');
    } catch (RuntimeException $error) {
        return $error->getMessage();
    }
    $remove = $removePhoto && $photo === null ? 1 : 0;
    $adminId = (int) current_admin()['id'];
    $stmt = $conn->prepare('INSERT INTO temporary_rfid_profiles (rfid_number, full_name, student_id, created_by, profile_picture) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), student_id = VALUES(student_id), profile_picture = IF(? = 1, NULL, COALESCE(VALUES(profile_picture), profile_picture))');
    $stmt->bind_param('sssisi', $card, $name, $studentId, $adminId, $photo, $remove);
    $stmt->execute();
    $profile = temporary_card_profile($conn, $card);
    // Attach earlier unknown taps for context; their original result and direction stay unchanged.
    $stmt = $conn->prepare('UPDATE rfid_scans SET temporary_profile_id = ? WHERE rfid_number = ? AND user_id IS NULL AND temporary_profile_id IS NULL');
    $stmt->bind_param('is', $profile['id'], $card);
    $stmt->execute();
    admin_audit_log($conn, 'temporary_rfid_saved', 'temporary_rfid_profile', (int) $profile['id'], ['card' => rfid_mask_text($card)]);
    return null;
}
