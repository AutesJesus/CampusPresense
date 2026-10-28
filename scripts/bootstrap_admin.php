<?php
/**
 * Server setup for administrator accounts. Command line only (never reachable from the web).
 *
 * Create the first administrator (only works while there are no admins yet):
 *   CAMPUSPRESENSE_ADMIN_USERNAME=yourname CAMPUSPRESENSE_ADMIN_PASSWORD='a long password' php scripts/bootstrap_admin.php
 *
 * Reset a locked-out administrator's password (they must choose a new one at their next sign-in):
 *   CAMPUSPRESENSE_ADMIN_USERNAME=yourname CAMPUSPRESENSE_ADMIN_PASSWORD='a temporary password' php scripts/bootstrap_admin.php --reset
 *
 * Starting a command with a space keeps it out of the shell history on most servers.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$reset = in_array('--reset', $argv ?? [], true);
$username = trim(getenv('CAMPUSPRESENSE_ADMIN_USERNAME') ?: '');
$password = getenv('CAMPUSPRESENSE_ADMIN_PASSWORD') ?: '';
if ($username === '' || strlen($username) > 50 || strlen($password) < 8 || strlen($password) > 72) {
    fwrite(STDERR, "Set CAMPUSPRESENSE_ADMIN_USERNAME and a CAMPUSPRESENSE_ADMIN_PASSWORD between 8 and 72 characters, then rerun this script.\n");
    exit(1);
}
if (in_array(strtolower($password), ['admin', 'password', 'administrator', strtolower($username)], true)) {
    fwrite(STDERR, "Choose a password that isn't the username or a common default.\n");
    exit(1);
}

// Load the private config first: on the server the database password lives there, not in this project.
require_once __DIR__ . '/../includes/env_config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/remember.php';

$check = $conn->prepare('SELECT id FROM admins WHERE username = ? LIMIT 1');
$check->bind_param('s', $username);
$check->execute();
$existing = $check->get_result()->fetch_assoc();
$check->close();
$hash = password_hash($password, PASSWORD_DEFAULT);

if ($reset) {
    if (!$existing) {
        fwrite(STDERR, "No administrator is named {$username}.\n");
        exit(1);
    }
    $update = $conn->prepare("UPDATE admins SET password_hash = ?, must_change_password = 1, is_active = 1 WHERE id = ?");
    $id = (int) $existing['id'];
    $update->bind_param('si', $hash, $id);
    $update->execute();
    $update->close();
    staff_remember_forget_all($conn, $id); // devices remembered with the old password are signed out
    $conn->query("DELETE FROM authentication_attempts WHERE account_type = 'admin' AND username = '" . $conn->real_escape_string($username) . "'");
    fwrite(STDOUT, "Password reset for {$username}. Sign in with the temporary password; you'll be asked to choose a new one.\n");
    exit(0);
}

if ($existing) {
    fwrite(STDOUT, "That administrator already exists. Use --reset to give it a new password.\n");
    exit(0);
}
$count = (int) $conn->query('SELECT COUNT(*) AS total FROM admins')->fetch_assoc()['total'];
if ($count > 0) {
    fwrite(STDERR, "An administrator already exists. Sign in and add more staff on the Roles & access page.\n");
    exit(1);
}

$insert = $conn->prepare("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES (?, ?, 0, 'admin', 1)");
$insert->bind_param('ss', $username, $hash);
$insert->execute();
$insert->close();
fwrite(STDOUT, "Administrator account created.\n");
