<?php
/**
 * For the phone app: links this app install's Firebase token to the signed-in account so campus alerts can be
 * pushed to it (POST token, with the page's CSRF token). JSON. Signing out unlinks it again (logout.php).
 */
require_once __DIR__ . '/../includes/init.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !current_user() || current_admin()) {
    http_response_code(current_user() ? 405 : 401);
    echo json_encode(['ok' => false]);
    exit;
}
$token = campus_push_clean_token((string) ($_POST['token'] ?? ''));
if ($token === null) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'message' => 'Not a valid app token.']);
    exit;
}
campus_push_register($conn, (int) current_user()['id'], $token);
// Remembered so signing out on this phone stops its pushes.
$_SESSION['push_token'] = $token;
echo json_encode(['ok' => true]);
