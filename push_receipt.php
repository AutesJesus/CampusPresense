<?php
/**
 * The phone app confirming that an alert push arrived (for "How fast alerts go out" in Analytics).
 * POST aid, sent, sig (signed by the site when it sent the push) and the app's token. No sign-in needed:
 * the signature proves the push came from this site; each app install counts once per alert. JSON.
 */
define('CAMPUS_NO_CSRF', true);
require_once __DIR__ . '/includes/init.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}
$ok = campus_push_receipt($conn, (int) ($_POST['aid'] ?? 0), (int) ($_POST['sent'] ?? 0), (string) ($_POST['sig'] ?? ''), (string) ($_POST['token'] ?? ''));
http_response_code($ok ? 200 : 422);
echo json_encode(['ok' => $ok]);
