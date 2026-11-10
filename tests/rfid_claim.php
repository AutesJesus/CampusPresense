<?php
// Exercise the database ownership guard directly: a prior availability lookup
// cannot protect against a claim committed before the final INSERT or UPDATE.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$prefix = 'zzclaim' . bin2hex(random_bytes(5));
$failed = false;
try {
    $insert = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, rfid_number) VALUES (?, 'x', 'Test', 'Owner', ?, '', 'BSIT', ?)");
    $name = $prefix . '-owner'; $email = $name . '@example.test'; $card = strtoupper($prefix) . '-CARD';
    $insert->bind_param('sss', $name, $email, $card);
    if (!rfid_claim_execute($insert)) throw new RuntimeException('Initial claim failed');
    $ownerId = (int) $conn->insert_id;
    $name = $prefix . '-other'; $email = $name . '@example.test';
    if (rfid_claim_execute($insert)) throw new RuntimeException('Duplicate INSERT succeeded');
    $card = null;
    if (!rfid_claim_execute($insert)) throw new RuntimeException('Empty card refused');
    $otherId = (int) $conn->insert_id;
    $card = strtoupper($prefix) . '-CARD';
    $update = $conn->prepare('UPDATE users SET rfid_number = ? WHERE id = ?');
    $update->bind_param('si', $card, $otherId);
    if (rfid_claim_execute($update)) throw new RuntimeException('Duplicate UPDATE succeeded');
    $saved = $conn->query("SELECT rfid_number FROM users WHERE id = {$otherId}")->fetch_row()[0];
    if ($saved !== null) throw new RuntimeException('Rejected assignment changed the other account');
    $update->bind_param('si', $card, $ownerId);
    if (!rfid_claim_execute($update)) throw new RuntimeException('Saving own card refused');
    // Other integrity failures must propagate, rather than display an RFID error.
    $card = null;
    $raised = false;
    try { rfid_claim_execute($insert); } catch (mysqli_sql_exception $error) { $raised = (int) $error->getCode() === 1062; }
    if (!$raised) throw new RuntimeException('Unrelated duplicate username was hidden');
    fwrite(STDOUT, "PASS database refuses duplicate RFID inserts and updates, permits own card, and preserves other errors\n");
} catch (Throwable $error) {
    $failed = true;
    fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");
} finally {
    $conn->rollback();
}
exit($failed ? 1 : 0);
