<?php
// Your name in the About page credits as a pilot tester (includes/credits.php): answers the phone app's thank-you
// question, and the "Credits" row in Profile. Names are public and administrators can edit or hide them.
require_once __DIR__ . '/../includes/init.php';
require_user();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('dashboard.php');
$userId = (int) current_user()['id'];
$back = ($_POST['return'] ?? '') === 'profile' ? 'settings.php#notification-settings' : 'dashboard.php';
$action = (string) ($_POST['action'] ?? '');

if ($action === 'skip') {
    credits_mark_prompted($conn, $userId);
    flash('ok', 'Thank you for testing Campus Presense! You can add your name to the credits any time in Profile.');
    redirect($back);
}
if ($action === 'remove') {
    credits_remove_user($conn, $userId);
    credits_mark_prompted($conn, $userId);
    flash('ok', 'Your name was taken out of the credits.');
    redirect($back);
}
if ($action === 'save') {
    $profile = user_profile($conn);
    $name = ($_POST['name_choice'] ?? '') === 'real'
        ? trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''))
        : (string) ($_POST['credit_name'] ?? '');
    try {
        credits_save_user($conn, $userId, $name);
        flash('ok', 'Thank you! "' . credits_clean_name($name) . '" is in the pilot tester credits on the About page.');
    } catch (InvalidArgumentException $error) {
        flash('error', $error->getMessage());
    }
    redirect($back);
}
redirect($back);
