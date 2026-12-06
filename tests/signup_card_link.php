<?php
// Sign-up links a temporary user's card when the new account's school ID number matches (temporary_card_claim_at_signup).
// Everything runs in one transaction that is rolled back, so no test data is left behind.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzsign' . bin2hex(random_bytes(4));
$failed = 0;
$check = static function (bool $ok, string $message) use (&$failed): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $message . "\n";
    if (!$ok) $failed++;
};
try {
    $hash = password_hash('Signup-link-test-42!', PASSWORD_DEFAULT);
    $stmt = $conn->prepare("INSERT INTO admins (username, password_hash, role) VALUES (?, ?, 'admin')");
    $stmt->bind_param('ss', $prefix, $hash); $stmt->execute();
    $adminId = (int) $conn->insert_id;
    $_SESSION['admin'] = ['id' => $adminId, 'username' => $prefix, 'role' => 'admin'];

    // A temporary user added at the gate: an unknown tap, then staff enter the name and school ID.
    $temporary = static function (string $card, string $name, string $schoolId) use ($conn, $adminId): array {
        $tap = scan_record($conn, $adminId, $card, 'auto', 'entry', 'Main Gate');
        temporary_card_save($conn, $tap['id'], $name, $schoolId);
        return temporary_card_profile($conn, $card);
    };
    // A new account as sign-up creates it (school ID number normalized, optional card).
    $signUp = static function (string $suffix, string $idNumber, string $card = '') use ($conn, $prefix, $hash): int {
        $username = "{$prefix}{$suffix}"; $email = "{$username}@example.test"; $number = id_number_normalize($idNumber);
        $stmt = $conn->prepare("INSERT INTO users (username, id_number, password_hash, first_name, last_name, email, phone, department_course, rfid_supported, rfid_number)
            VALUES (?, NULLIF(?, ''), ?, 'Juan', 'Cruz', ?, '0', 'Test', ?, NULLIF(?, ''))");
        $supported = $card === '' ? 0 : 1;
        $stmt->bind_param('ssssis', $username, $number, $hash, $email, $supported, $card);
        $stmt->execute();
        return (int) $conn->insert_id;
    };
    $cardOf = static fn(int $userId) => (string) ($conn->query("SELECT COALESCE(rfid_number, '') FROM users WHERE id = {$userId}")->fetch_row()[0]);

    // 1. Matching school ID: the card is linked, the temporary user's taps move to the account, the temporary user is gone.
    $card = "{$prefix}A";
    $profile = $temporary($card, 'Dela Cruz, Juan P.', "{$prefix}-001");
    $taps = (int) $conn->query("SELECT COUNT(*) FROM rfid_scans WHERE temporary_profile_id = {$profile['id']}")->fetch_row()[0];
    $userId = $signUp('a', strtolower("{$prefix}-001"));
    $linked = temporary_card_claim_at_signup($conn, $userId);
    temporary_cards_settle($conn);
    $moved = (int) $conn->query("SELECT COUNT(*) FROM rfid_scans WHERE user_id = {$userId}")->fetch_row()[0];
    $audit = $conn->query("SELECT details FROM admin_audit_logs WHERE action = 'rfid_linked_at_signup' AND entity_id = {$userId}")->fetch_assoc();
    $check($linked === $card && $cardOf($userId) === $card && temporary_card_profile($conn, $card) === null && $taps >= 1 && $moved === $taps && $audit !== null,
        'a matching school ID (any letter case) links the card; the taps move to the account and it is audit-logged');
    $next = scan_record($conn, $adminId, $card, 'auto', 'entry', 'Main Gate', ['scanned_at' => date('Y-m-d H:i:s', time() + 120)]);
    $check((int) ($next['user']['id'] ?? 0) === $userId && $next['user']['first_name'] === 'Juan', 'the next tap of that card is recognized as the new account');

    // 2. Spaces in the school ID typed by staff still match.
    $card = "{$prefix}B";
    $temporary($card, 'Someone', " {$prefix}-002 ");
    $userId = $signUp('b', "{$prefix}-002");
    $check(temporary_card_claim_at_signup($conn, $userId) === $card, 'spaces around the school ID still match');

    // 3. Two temporary users with the same school ID: nothing is linked (staff choose).
    $temporary("{$prefix}C1", 'Twin One', "{$prefix}-003");
    $temporary("{$prefix}C2", 'Twin Two', "{$prefix}-003");
    $userId = $signUp('c', "{$prefix}-003");
    $check(temporary_card_claim_at_signup($conn, $userId) === null && $cardOf($userId) === '', 'two temporary users with the same school ID: no card is linked');

    // 4. The person typed their own card at sign-up: it is kept.
    $temporary("{$prefix}D", 'Has Card', "{$prefix}-004");
    $userId = $signUp('d', "{$prefix}-004", "{$prefix}OWN");
    $check(temporary_card_claim_at_signup($conn, $userId) === null && $cardOf($userId) === "{$prefix}OWN", 'a card typed at sign-up is kept, not replaced');

    // 5. The temporary card was reported missing and blocked: not linked.
    $card = "{$prefix}E";
    $temporary($card, 'Blocked Card', "{$prefix}-005");
    $stmt = $conn->prepare("INSERT INTO security_reports (report_type, rfid_number, details, card_disabled) VALUES ('lost_id', ?, 'test', 1)");
    $stmt->bind_param('s', $card); $stmt->execute();
    $userId = $signUp('e', "{$prefix}-005");
    $check(temporary_card_claim_at_signup($conn, $userId) === null && $cardOf($userId) === '', 'a card reported missing (blocked) is not linked');

    // 6. No school ID at sign-up, or no temporary user with it: nothing happens.
    $check(temporary_card_claim_at_signup($conn, $signUp('f', '')) === null, 'no school ID number: nothing is linked');
    $check(temporary_card_claim_at_signup($conn, $signUp('g', "{$prefix}-999")) === null, 'no temporary user with that school ID: nothing is linked');

    // 7. Sign-up calls it only when no card was typed, before moving the taps, and tells the person.
    $register = (string) file_get_contents(__DIR__ . '/../register.php');
    $call = strpos($register, "temporary_card_claim_at_signup(\$conn, \$newUserId)");
    $check($call !== false && $call < strpos($register, 'temporary_cards_settle($conn);') && str_contains($register, "\$rfidNumber === '' ? temporary_card_claim_at_signup")
        && str_contains($register, 'it is now linked to your account'), 'sign-up links the card when none was typed, then moves the taps, and says so');
} catch (Throwable $error) {
    echo 'FAIL ' . $error->getMessage() . "\n";
    $failed++;
} finally {
    $conn->rollback();
}
echo $failed ? "{$failed} sign-up card link check(s) failed.\n" : "All sign-up card link checks passed.\n";
exit($failed ? 1 : 0);
