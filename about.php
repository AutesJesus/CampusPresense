<?php
// About lives in the Terms / Privacy / About popup (includes/legal/about.php). This address opens it,
// and saves team photo changes made from it (active administrators only).
require_once __DIR__ . '/includes/init.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(legal_popup_home('about'));
}

$key = (string) ($_POST['photo_key'] ?? '');
if (!team_photo_editor($conn) || !in_array($key, team_photo_keys(), true)) {
    http_response_code(403);
    exit('Not allowed.');
}
$people = array_column(array_merge(PROJECT_TEAM, [PROJECT_ADVISER]), 'name', 'key');
try {
    if (($_POST['photo_action'] ?? '') === 'remove') {
        team_photo_delete($key);
        admin_audit_log($conn, 'admin_team_photo_removed', 'admin', null, ['person' => $people[$key]]);
        $_SESSION['about_notice'] = ['ok', 'Photo removed for ' . $people[$key] . '.'];
    } else {
        team_photo_save($key, $_FILES['photo'] ?? []);
        admin_audit_log($conn, 'admin_team_photo_updated', 'admin', null, ['person' => $people[$key]]);
        $_SESSION['about_notice'] = ['ok', 'Photo updated for ' . $people[$key] . '.'];
    }
} catch (RuntimeException $error) {
    $_SESSION['about_notice'] = ['error', $error->getMessage()];
}
redirect(legal_safe_return((string) ($_POST['return_to'] ?? ''), legal_popup_home('about')));
