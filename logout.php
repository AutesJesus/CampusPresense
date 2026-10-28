<?php
require_once __DIR__ . '/includes/init.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/CampusPresense_2.0/index.php');
}
if (current_admin()) {
    admin_audit_log($conn, 'admin_logout', 'admin', (int) current_admin()['id'], []);
}
if (current_user() && !current_admin()) {
    // Removes the offline copy of the Campus Map (and its service worker) from this device.
    header('Clear-Site-Data: "cache", "storage"');
}
remember_forget_current($conn);
staff_remember_forget_current($conn);
// This phone stops getting the account's push notifications.
if (!empty($_SESSION['push_token'])) campus_push_unregister($conn, (string) $_SESSION['push_token']);
// Signing out of the app also stops "Count me on campus" for this account, so the phone never reports for whoever
// signs in next (the app's linked token is refused from now on). Signing out on a computer leaves the phone alone.
if (current_user() && is_user_app()) presence_unlink($conn, (int) current_user()['id']);
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}
session_destroy();
// The staff Windows app has no student side: back to the staff sign-in.
redirect(is_staff_app() ? '/CampusPresense_2.0/admin/login.php' : (is_user_app() ? '/CampusPresense_2.0/login.php' : '/CampusPresense_2.0/index.php'));
