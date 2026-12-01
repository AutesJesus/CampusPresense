<?php
require_once __DIR__ . '/../includes/init.php';
require_user();

$profile = user_profile($conn);
$employeeIdOptional = ($profile['account_role'] ?? 'student') === 'employee';
$usingStaffLogin = !empty($_SESSION['staff_user_admin_id']);
$error = flash('error');
$ok = flash('ok');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($usingStaffLogin && (in_array($_POST['action'] ?? '', ['send_reset_link', 'set_email_2fa'], true) || !empty($_POST['new_password']) || !empty($_POST['confirm_password']))) {
        flash('ok', 'Your staff password works in both portals. Manage your password and two-step sign-in in your staff Profile.');
        redirect(staff_user_route('password'));
    }
    if (($_POST['action'] ?? '') === 'save_theme') {
        $theme = $_POST['ui_theme'] ?? 'light';
        if (!in_array($theme, ['light', 'dark'], true)) {
            flash('error', 'Choose a valid appearance.');
        } else {
            $themeUpdate = $conn->prepare('UPDATE users SET ui_theme = ? WHERE id = ?');
            $themeUserId = (int) current_user()['id'];
            $themeUpdate->bind_param('si', $theme, $themeUserId);
            $themeUpdate->execute();
            $themeUpdate->close();
            flash('ok', 'Appearance preference saved.');
        }
        redirect('settings.php');
    }
    if (($_POST['action'] ?? '') === 'send_reset_link') {
        // "Forgot your password?" while signed in: a reset link to the account's own email (no form, no robot check).
        // Counted like the public "Forgot password" page, so it can't be used to flood an inbox.
        $resetEmail = strtolower((string) ($profile['email'] ?? ''));
        $resetGuard = auth_guard_status($conn, 'reset', $resetEmail);
        if ($resetGuard['locked']) {
            flash('error', 'Too many reset requests. Try again in ' . auth_wait_text((int) $resetGuard['retryAfter']) . '.');
        } elseif (!campus_mail_ready() || !filter_var($resetEmail, FILTER_VALIDATE_EMAIL)) {
            flash('error', "Email isn't set up on this server, so we can't send a reset link. Ask an administrator.");
        } else {
            record_auth_attempt($conn, 'reset', $resetEmail, false);
            if (campus_send_password_reset($conn, (int) current_user()['id'], $resetEmail)) {
                flash('ok', 'We emailed a password reset link to ' . campus_mask_email($resetEmail) . '. It works for one hour; check Spam if you don\'t see it.');
            } else {
                flash('error', "We couldn't send the reset email right now. Try again in a few minutes.");
            }
        }
        redirect('settings.php#security');
    }
    if (($_POST['action'] ?? '') === 'save_notifications') {
        $enabled = isset($_POST['receive_email_notifications']) ? 1 : 0;
        $texts = isset($_POST['receive_sms_notifications']) ? 1 : 0;
        $pushes = isset($_POST['receive_push_notifications']) ? 1 : 0;
        $save = $conn->prepare('UPDATE users SET receive_email_notifications = ?, receive_sms_notifications = ?, receive_push_notifications = ? WHERE id = ?');
        $uid = (int) current_user()['id']; $save->bind_param('iiii', $enabled, $texts, $pushes, $uid); $save->execute(); $save->close();
        flash('ok', 'Notification settings saved.'); redirect('settings.php');
    }
    if (($_POST['action'] ?? '') === 'set_email_2fa') {
        $uid = (int) current_user()['id'];
        if (!isset($_POST['enable_email_2fa'])) {
            $off = $conn->prepare('UPDATE users SET email_2fa_enabled = 0 WHERE id = ?'); $off->bind_param('i', $uid); $off->execute(); $off->close();
            flash('ok', 'Email two-step sign-in disabled.'); redirect('settings.php');
        }
        if (!empty($profile['email_2fa_enabled'])) { flash('ok', 'Email two-step sign-in is already enabled.'); redirect('settings.php'); }
        if (!campus_mail_ready()) { flash('error', 'Email delivery is not set up yet, so two-step sign-in is unavailable for now. Ask an administrator.'); redirect('settings.php'); }
        if (campus_email_code($conn, $uid, $profile['email'], 'enable_2fa', 'Confirm two-step sign-in', 'Use this code to enable email two-step sign-in.')) {
            $_SESSION['pending_2fa_setup_user'] = $uid; flash('ok', 'We sent a verification code to your account email.'); redirect('verify_email.php?purpose=enable');
        }
        flash('error', 'A code was recently sent, or the email could not be delivered. Wait a minute and try again.'); redirect('settings.php');
    }
    if (($_POST['action'] ?? '') === 'recover_lost_id') {
        $userId = (int) current_user()['id'];
        $reportId = filter_input(INPUT_POST, 'report_id', FILTER_VALIDATE_INT);
        $choice = $_POST['recovery_choice'] ?? '';
        $newRfid = trim($_POST['replacement_rfid_number'] ?? '');
        if (!$reportId || !in_array($choice, ['previous', 'replace'], true)) {
            flash('error', 'Choose how you want to use your ID.');
            redirect('settings.php');
        }
        db_begin($conn);
        try {
            $reportQuery = $conn->prepare("SELECT id, rfid_number FROM security_reports WHERE id = ? AND user_id = ? AND report_type = 'lost_id' AND recovered_at IS NULL LIMIT 1 FOR UPDATE");
            $reportQuery->bind_param('ii', $reportId, $userId);
            $reportQuery->execute();
            $lostReport = $reportQuery->get_result()->fetch_assoc();
            $reportQuery->close();
            if (!$lostReport) {
                throw new RuntimeException('This missing ID report is no longer active.');
            }
            if ($choice === 'previous') {
                $rfidToUse = (string) ($lostReport['rfid_number'] ?? '');
                if ($rfidToUse === '') {
                    throw new RuntimeException('There is no previous RFID number to restore. Enter a replacement number.');
                }
                $replacementNumber = null;
                $disableOldCard = 0;
            } else {
                if ($newRfid === '' || strlen($newRfid) > 64 || $newRfid === (string) ($lostReport['rfid_number'] ?? '')) {
                    throw new RuntimeException('Enter a different replacement RFID number (up to 64 characters).');
                }
                $rfidToUse = $newRfid;
                $replacementNumber = $newRfid;
                $disableOldCard = 1;
            }
            $duplicate = $conn->prepare('SELECT id FROM users WHERE rfid_number = ? AND id <> ? LIMIT 1');
            $duplicate->bind_param('si', $rfidToUse, $userId);
            $duplicate->execute();
            $rfidInUse = (bool) $duplicate->get_result()->fetch_assoc();
            $duplicate->close();
            if ($rfidInUse) {
                throw new RuntimeException(RFID_CLAIMED_MESSAGE);
            }

            $updateUser = $conn->prepare('UPDATE users SET rfid_number = ? WHERE id = ?');
            $updateUser->bind_param('si', $rfidToUse, $userId);
            if (!rfid_claim_execute($updateUser)) {
                throw new RuntimeException(RFID_CLAIMED_MESSAGE);
            }
            $updateUser->close();
            temporary_cards_settle($conn); // A card that had a temporary user: its taps move to this account.
            $updateReport = $conn->prepare("UPDATE security_reports SET status = 'resolved', resolved_at = CURRENT_TIMESTAMP, recovered_at = CURRENT_TIMESTAMP, card_disabled = ?, replacement_rfid_number = ? WHERE id = ? AND user_id = ?");
            $updateReport->bind_param('isii', $disableOldCard, $replacementNumber, $reportId, $userId);
            $updateReport->execute();
            $updateReport->close();
            db_commit($conn);
        } catch (Throwable $exception) {
            db_rollback($conn);
            flash('error', $exception instanceof RuntimeException ? $exception->getMessage() : 'The ID status could not be updated. Please try again.');
            redirect('settings.php');
        }
        flash('ok', $choice === 'previous' ? 'Your previous RFID number is active again.' : 'Your replacement RFID number is active. The reported missing number remains blocked.');
        redirect('settings.php');
    }

    if (($_POST['action'] ?? '') === 'report_lost_id') {
        $userId = (int) current_user()['id'];
        $details = trim($_POST['lost_id_note'] ?? '');
        $lostDate = trim($_POST['lost_date'] ?? '');
        $disableCard = isset($_POST['disable_card']) ? 1 : 0;
        $parsedLostDate = DateTimeImmutable::createFromFormat('!Y-m-d', $lostDate);
        if (!$parsedLostDate || $parsedLostDate->format('Y-m-d') !== $lostDate || $lostDate > date('Y-m-d')) {
            flash('error', 'Enter a valid date when the ID was lost.');
            redirect('settings.php');
        }
        if ($details === '' || strlen($details) > 2000) {
            flash('error', 'Add a note of up to 2,000 characters explaining the missing ID.');
            redirect('settings.php');
        }
        $activeReportCheck = $conn->prepare("SELECT id FROM security_reports WHERE user_id = ? AND report_type = 'lost_id' AND recovered_at IS NULL ORDER BY created_at DESC, id DESC LIMIT 1");
        $activeReportCheck->bind_param('i', $userId);
        $activeReportCheck->execute();
        $hasActiveReport = (bool) $activeReportCheck->get_result()->fetch_assoc();
        $activeReportCheck->close();
        if ($hasActiveReport) {
            flash('error', 'You already have a missing ID report. Use “Found the ID?” to update it.');
            redirect('settings.php');
        }
        $type = 'lost_id';
        $rfidNumber = $profile['rfid_number'];
        $note = $details;
        db_begin($conn);
        try {
            $report = $conn->prepare('INSERT INTO security_reports (user_id, report_type, rfid_number, details, lost_date, card_disabled) VALUES (?, ?, ?, ?, ?, ?)');
            $report->bind_param('issssi', $userId, $type, $rfidNumber, $note, $lostDate, $disableCard);
            $report->execute();
            $report->close();
            if ($disableCard) {
                $unlink = $conn->prepare('UPDATE users SET rfid_number = NULL WHERE id = ?');
                $unlink->bind_param('i', $userId);
                $unlink->execute();
                $unlink->close();
            }
            db_commit($conn);
        } catch (Throwable $exception) {
            db_rollback($conn);
            flash('error', 'The missing ID report could not be saved. Please try again.');
            redirect('settings.php');
        }
        flash('ok', $disableCard ? 'Missing ID reported. The card has been disabled on your account.' : 'Missing ID reported. The card remains active.');
        redirect('settings.php');
    }

    $firstName = trim($_POST['first_name'] ?? '');
    $lastName = trim($_POST['last_name'] ?? '');
    $noMiddleName = isset($_POST['no_middle_name']);
    $middleName = $noMiddleName ? '' : trim($_POST['middle_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $department = trim($_POST['department_course'] ?? '');
    $rfidSupportedInput = $_POST['rfid_supported'] ?? '';
    if (!in_array($rfidSupportedInput, ['0', '1'], true)) {
        flash('error', 'Choose whether your ID supports RFID.');
        redirect('settings.php');
    }
    $rfidSupported = (int) $rfidSupportedInput;
    $rfidNumber = trim($_POST['rfid_number'] ?? '');
    if (!$rfidSupported) {
        $rfidNumber = '';
    }
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';
    $theme = $_POST['ui_theme'] ?? 'light';
    $receiveNotifications = isset($_POST['receive_email_notifications']) ? 1 : 0;
    $receiveTexts = isset($_POST['receive_sms_notifications']) ? 1 : 0;
    $receivePushes = isset($_POST['receive_push_notifications']) ? 1 : 0;
    $wantsEmail2fa = $usingStaffLogin ? !empty($profile['email_2fa_enabled']) : isset($_POST['enable_email_2fa']);

    if (!in_array($theme, ['light', 'dark'], true)) {
        flash('error', 'Choose a valid appearance.');
        redirect('settings.php');
    }

    if ($firstName === '' || $lastName === '' || $email === '' || $department === '') { // the phone number is optional
        flash('error', 'Please complete all required fields.');
        redirect('settings.php');
    }
    if (!program_value_ok($conn, $department, ($profile['account_role'] ?? 'student') === 'employee' ? 'employee' : 'student', (string) $profile['department_course'])) {
        flash('error', 'Choose your program or department from the list.');
        redirect('settings.php');
    }
    // Students keep their year level up to date (1st to 5th year, as at sign-up); employees have none.
    $isStudentAccount = ($profile['account_role'] ?? 'student') !== 'employee';
    $yearLevelInput = (string) ($_POST['year_level'] ?? '');
    if ($isStudentAccount && !in_array($yearLevelInput, ['1', '2', '3', '4', '5'], true)) {
        flash('error', 'Choose your year level.');
        redirect('settings.php');
    }

    if (!$noMiddleName && $middleName === '') {
        flash('error', 'Enter a middle name or check that you do not have one.');
        redirect('settings.php');
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash('error', 'Enter a valid email address.');
        redirect('settings.php');
    }
    $accessibility = accessibility_parse($_POST, false);
    if ($accessibility['error'] !== null) {
        flash('error', $accessibility['error']);
        redirect('settings.php#personal');
    }

    $userId = (int) current_user()['id'];
    // Students and employees can correct their own school / employee ID.
    $newIdNumber = (string) ($profile['id_number'] ?? '');
    if (array_key_exists('id_number', $_POST)) {
        $newIdNumber = id_number_normalize((string) $_POST['id_number']);
        $idLabel = 'School / Employee ID';
        if (($newIdNumber === '' && !empty($profile['id_number']) && !$employeeIdOptional) || ($newIdNumber !== '' && !id_number_valid($newIdNumber))) {
            flash('error', $idLabel . ' should be 4–30 letters, numbers or dashes, as printed on your school or employee ID.');
            redirect('settings.php');
        }
        if ($newIdNumber !== '' && id_number_conflict($conn, $newIdNumber, $userId)) {
            flash('error', 'That ' . strtolower($idLabel) . ' is already registered to another account. Ask an administrator for help.');
            redirect('settings.php');
        }
    }
    if ($newPassword !== '' || $confirmPassword !== '') {
        if ($newPassword !== $confirmPassword) {
            flash('error', 'New password and confirmation do not match.');
            redirect('settings.php#security');
        }
        if (strlen($newPassword) < 8 || strlen($newPassword) > 72) {
            flash('error', 'Password must be between 8 and 72 characters.');
            redirect('settings.php#security');
        }
        // A new password needs the current one first (wrong guesses count like failed sign-ins).
        $accountQuery = $conn->prepare('SELECT username, password_hash FROM users WHERE id = ? LIMIT 1');
        $accountId = (int) current_user()['id'];
        $accountQuery->bind_param('i', $accountId);
        $accountQuery->execute();
        $account = $accountQuery->get_result()->fetch_assoc();
        $accountQuery->close();
        $passwordProblem = verify_current_password($conn, 'user', (string) ($account['username'] ?? ''), (string) ($account['password_hash'] ?? ''), (string) ($_POST['current_password'] ?? ''));
        if ($passwordProblem !== null) {
            flash('error', $passwordProblem);
            redirect('settings.php#security');
        }
    }

    if (strlen($rfidNumber) > 64) {
        flash('error', 'RFID number must be 64 characters or fewer.');
        redirect('settings.php');
    }

    $userId = (int) current_user()['id'];
    if ($rfidNumber !== '') {
        $rfidCheck = $conn->prepare('SELECT id FROM users WHERE rfid_number = ? AND id != ? LIMIT 1');
        $rfidCheck->bind_param('si', $rfidNumber, $userId);
        $rfidCheck->execute();
        $rfidCheck->store_result();
        if ($rfidCheck->num_rows > 0) {
            $rfidCheck->close();
            flash('error', RFID_CLAIMED_MESSAGE);
            redirect('settings.php');
        }
        $rfidCheck->close();
        $retiredCard = $conn->prepare("SELECT card_disabled FROM security_reports WHERE rfid_number = ? AND report_type = 'lost_id' ORDER BY created_at DESC, id DESC LIMIT 1");
        $retiredCard->bind_param('s', $rfidNumber);
        $retiredCard->execute();
        $cardStatus = $retiredCard->get_result()->fetch_assoc();
        $retiredCard->close();
        if ($cardStatus && !empty($cardStatus['card_disabled'])) {
            flash('error', 'That RFID number is blocked because it was reported missing. Use “Found the ID?” to reactivate it.');
            redirect('settings.php');
        }
    }

    $profilePicture = $profile['profile_picture'] ?? null;
    $coverPicture = $profile['cover_picture'] ?? null;
    try {
        $profilePicture = save_profile_image_upload('profile_picture') ?? $profilePicture;
        $coverPicture = save_profile_image_upload('cover_picture') ?? $coverPicture;
    } catch (RuntimeException $uploadError) {
        flash('error', $uploadError->getMessage());
        redirect('settings.php');
    }

    $hasMiddle = $noMiddleName ? 0 : 1;
    $emailChanged = $email !== (string) $profile['email'];
    if ($usingStaffLogin && $emailChanged) $wantsEmail2fa = false;
    $savedEmail2fa = $wantsEmail2fa && !empty($profile['email_2fa_enabled']) && !$emailChanged ? 1 : 0;
    $update = $conn->prepare('
        UPDATE users
        SET first_name = ?, last_name = ?, middle_name = ?, has_middle_name = ?, email = ?, phone = ?, department_course = ?, rfid_supported = ?, rfid_number = NULLIF(?, \'\'), profile_picture = ?, cover_picture = ?, ui_theme = ?, receive_email_notifications = ?, receive_sms_notifications = ?, receive_push_notifications = ?, email_2fa_enabled = ?, id_number = NULLIF(?, \'\')
        WHERE id = ?
    ');
    $update->bind_param(
        'sssisssissssiiiisi',
        $firstName,
        $lastName,
        $middleName,
        $hasMiddle,
        $email,
        $phone,
        $department,
        $rfidSupported,
        $rfidNumber,
        $profilePicture,
        $coverPicture,
        $theme,
        $receiveNotifications,
        $receiveTexts,
        $receivePushes,
        $savedEmail2fa,
        $newIdNumber,
        $userId
    );
    if (!rfid_claim_execute($update)) {
        flash('error', RFID_CLAIMED_MESSAGE);
        redirect('settings.php');
    }
    $update->close();
    temporary_cards_settle($conn); // A card that had a temporary user: its taps move to this account.
    accessibility_save($conn, $userId, $accessibility);
    if ($isStudentAccount) {
        $yearLevel = (int) $yearLevelInput;
        $yearUpdate = $conn->prepare('UPDATE users SET year_level = ? WHERE id = ?');
        $yearUpdate->bind_param('ii', $yearLevel, $userId); $yearUpdate->execute(); $yearUpdate->close();
    }
    if ($emailChanged) {
        $securityUpdate = $conn->prepare('UPDATE users SET email_verified_at = NULL WHERE id = ?');
        $securityUpdate->bind_param('i', $userId); $securityUpdate->execute(); $securityUpdate->close();
    }

    if ($newPassword !== '') {
        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
        $passUpdate = $conn->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?');
        $passUpdate->bind_param('si', $hash, $userId);
        $passUpdate->execute();
        $passUpdate->close();
        // Other remembered devices must sign in again with the new password; this one stays remembered.
        remember_forget_all($conn, $userId);
    }

    $_SESSION['user']['first_name'] = $firstName;
    $_SESSION['user']['last_name'] = $lastName;

    if ($wantsEmail2fa && !$savedEmail2fa) {
        if (!campus_mail_ready()) {
            flash('error', 'Your profile changes were saved. Two-step sign-in needs email, which is not set up yet. Ask an administrator.');
            redirect('settings.php');
        }
        if (campus_email_code($conn, $userId, $email, 'enable_2fa', 'Confirm two-step sign-in', 'Use this code to enable email two-step sign-in.')) {
            $_SESSION['pending_2fa_setup_user'] = $userId;
            flash('ok', 'Your profile changes were saved. We sent a verification code to enable email two-step sign-in.');
            redirect('verify_email.php?purpose=enable');
        }
        flash('error', 'Your profile changes were saved, but a verification code could not be sent. Wait a minute and try again.');
        redirect('settings.php');
    }

    flash('ok', 'Your changes have been saved.');
    redirect('settings.php');
}

$userId = (int) current_user()['id'];
$activeLostQuery = $conn->prepare("SELECT id, rfid_number, details, lost_date, card_disabled, created_at FROM security_reports WHERE user_id = ? AND report_type = 'lost_id' AND recovered_at IS NULL ORDER BY created_at DESC, id DESC LIMIT 1");
$activeLostQuery->bind_param('i', $userId);
$activeLostQuery->execute();
$activeMissingReport = $activeLostQuery->get_result()->fetch_assoc();
$activeLostQuery->close();

$activeNav = 'profile';
$pageTitle = 'Profile | Campus Presence';
$pageHeading = 'Profile';
require __DIR__ . '/../includes/user_layout_start.php';
$fullName = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''));
$initials = strtoupper(substr($profile['first_name'] ?? 'U', 0, 1) . substr($profile['last_name'] ?? '', 0, 1));
$rfidSupported = !empty($profile['rfid_supported']);
if ($activeMissingReport) {
    $cardChip = ['tone-danger', 'Card reported missing'];
} elseif (!empty($profile['rfid_number'])) {
    $cardChip = ['tone-ok', 'RFID card linked'];
} elseif ($rfidSupported) {
    $cardChip = ['tone-warn', 'Card number missing'];
} else {
    $cardChip = ['tone-info', 'ID without RFID'];
}
$icons = [
    'person' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    'card' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h4"/>',
    'lock' => '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3M12 15v2"/>',
    'sliders' => '<path d="M4 7h10M18 7h2M4 17h4M12 17h8"/><circle cx="16" cy="7" r="2"/><circle cx="10" cy="17" r="2"/>',
    'alert' => '<path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/>',
    'camera' => '<path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/>',
    'a11y' => '<circle cx="12" cy="4.5" r="1.8"/><path d="M5 8.5l7 1.5 7-1.5M12 10v4.5m0 0-3.5 6m3.5-6 3.5 6"/>',
];
// Assistance the person declared (Personal info), as short chips in the header; "Prefer not to say" shows nothing.
$assistShort = ['pwd' => 'PWD', 'pregnant' => 'Pregnant', 'senior' => 'Senior citizen', 'mobility_temp' => 'Temporary mobility limit', 'other' => 'Other assistance'];
$assistLabels = array_values(array_intersect_key($assistShort, array_flip(accessibility_load($conn, (int) current_user()['id'])['needs'])));
$icon = static fn(string $name): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $icons[$name] . '</svg>';
?>
<div class="settings-page">
<?php if ($error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($ok): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>
<?php if (($profile['role_request_status'] ?? 'approved') === 'pending'): ?>
    <div class="role-request-notice role-request-pending" role="status"><strong>Requested role pending approval</strong><p>Your request for the <?php echo e(ucfirst($profile['requested_role'])); ?> role is being reviewed by an administrator. Until it is approved, your account remains a Student account.</p></div>
<?php elseif (($profile['role_request_status'] ?? '') === 'rejected'): ?>
    <div class="role-request-notice role-request-rejected" role="status"><strong>Role request not approved</strong><p>Your request for the <?php echo e(ucfirst($profile['requested_role'])); ?> role was rejected. Your account is set to Student. Contact an administrator if you have questions.</p></div>
<?php endif; ?>

<?php if (current_admin() && staff_user_role_allowed(staff_role()) && empty($_SESSION['staff_user_admin_id'])): ?>
<p><a class="btn btn-outline" href="<?php echo e(staff_user_route('profile')); ?>">Link my staff login</a></p>
<?php endif; ?>
<form id="profile-settings-form" class="settings-form" method="post" action="settings.php" enctype="multipart/form-data" data-settings-form>
    <input type="hidden" name="action" value="save_profile">

    <section class="settings-hero" aria-labelledby="profile-settings-heading">
        <div class="settings-cover" data-crop-preview="cover_picture"><?php if (!empty($profile['cover_picture'])): ?><img src="../<?php echo e($profile['cover_picture']); ?>" alt="Your cover photo"><?php endif; ?></div>
        <label class="settings-cover-button" for="cover_picture"><?php echo $icon('camera'); ?><span><?php echo !empty($profile['cover_picture']) ? 'Change cover' : 'Add cover'; ?></span></label>
        <input class="profile-crop-input" id="cover_picture" name="cover_picture" type="file" accept="image/jpeg,image/png,image/webp" data-crop-kind="cover">
        <div class="settings-hero-body">
            <div class="settings-avatar">
                <div class="settings-avatar-image" data-crop-preview="profile_picture"><?php if (!empty($profile['profile_picture'])): ?><img src="../<?php echo e($profile['profile_picture']); ?>" alt="Your profile photo"><?php else: ?><span><?php echo e($initials); ?></span><?php endif; ?></div>
                <label class="settings-avatar-button" for="profile_picture" title="Change profile photo"><?php echo $icon('camera'); ?><span class="visually-hidden">Change profile photo</span></label>
                <input class="profile-crop-input" id="profile_picture" name="profile_picture" type="file" accept="image/jpeg,image/png,image/webp" data-crop-kind="avatar">
            </div>
            <div class="settings-identity">
                <h2 id="profile-settings-heading"><?php echo e($fullName !== '' ? $fullName : $profile['username']); ?></h2>
                <p><span class="settings-role"><?php echo e(ucfirst($profile['account_role'] ?? 'student')); ?></span><?php echo staff_user_badge($profile['staff_role'] ?? null); ?><span>@<?php echo e($profile['username']); ?></span><?php if (!empty($profile['department_course'])): ?><span><?php echo e($profile['department_course']); ?></span><?php endif; ?></p>
            </div>
            <div class="settings-hero-chips">
                <a class="settings-status-chip <?php echo $cardChip[0]; ?>" href="#campus-id"><i aria-hidden="true"></i><?php echo e($cardChip[1]); ?></a>
                <?php if ($assistLabels): ?><a class="settings-status-chip tone-a11y" href="#personal" title="Shown to campus safety staff during emergencies"><?php echo $icon('a11y'); ?><?php echo e(implode(' · ', $assistLabels)); ?></a><?php endif; ?>
            </div>
        </div>
    </section>
    <p class="settings-photo-help">Photos: JPG, PNG or WebP up to 5 MB. You can drag and zoom to position them before saving.</p>

    <div class="settings-layout">
        <nav class="settings-nav" aria-label="Profile sections" data-settings-nav>
            <a href="#personal"><?php echo $icon('person'); ?><span>Personal<span class="settings-nav-more"> info</span></span></a>
            <a href="#campus-id"><?php echo $icon('card'); ?>Campus ID</a>
            <a href="#security"><?php echo $icon('lock'); ?>Security</a>
            <a href="#notification-settings"><?php echo $icon('sliders'); ?>Settings</a>
            <a href="#missing-id-settings"><?php echo $icon('alert'); ?>Missing ID</a>
        </nav>

        <div class="settings-sections">
            <section class="settings-card" id="personal" aria-labelledby="personal-title">
                <header class="settings-card-head"><span class="settings-card-icon"><?php echo $icon('person'); ?></span><div><h3 id="personal-title">Personal information</h3><p>Your name and contact details, as administrators see them.</p></div></header>
                <div class="settings-fields">
                    <div class="settings-field-wide"><span class="settings-label">Username</span><div class="settings-readonly">@<?php echo e($profile['username']); ?><small>Usernames can't be changed</small></div></div>
                    <div class="settings-field-wide"><label for="id_number">School / Employee ID<?php if ($employeeIdOptional): ?> <span class="settings-optional">optional</span><?php endif; ?></label><input id="id_number" name="id_number" type="text" maxlength="30" autocomplete="off" autocapitalize="characters" spellcheck="false" class="settings-mono" value="<?php echo e($profile['id_number'] ?? ''); ?>" <?php echo !$employeeIdOptional && !empty($profile['id_number']) ? 'required' : ''; ?> placeholder="As printed on your school or employee ID"><small class="settings-hint"><?php echo $employeeIdOptional ? 'Optional for employees. You can leave this blank or update it later.' : 'You can update your school / employee ID here. Use the saved ID number to sign in.'; ?></small></div>
                    <div><label for="first_name">First name</label><input id="first_name" name="first_name" type="text" required autocomplete="given-name" value="<?php echo e($profile['first_name']); ?>"></div>
                    <div><label for="last_name">Last name</label><input id="last_name" name="last_name" type="text" required autocomplete="family-name" value="<?php echo e($profile['last_name']); ?>"></div>
                    <div class="settings-field-wide">
                        <label for="middle_name">Middle name</label>
                        <input id="middle_name" name="middle_name" type="text" autocomplete="additional-name" value="<?php echo e($profile['middle_name'] ?? ''); ?>">
                        <label class="settings-check" for="no_middle_name"><input id="no_middle_name" name="no_middle_name" type="checkbox" <?php echo empty($profile['has_middle_name']) ? 'checked' : ''; ?>> I don't have a middle name</label>
                    </div>
                    <div><label for="email">Email</label><input id="email" name="email" type="email" required autocomplete="email" value="<?php echo e($profile['email']); ?>" placeholder="yourname@evsu.edu.ph" data-evsu-email><small class="settings-help">Use your EVSU email (<b>@evsu.edu.ph</b>) instead of a personal one, if you have it. Changing it means verifying the new address.</small><small class="settings-help evsu-note" data-evsu-note hidden>That looks like a personal email. It works, but your EVSU email is recommended.</small><script>(() => { const input = document.querySelector('[data-evsu-email]'), note = document.querySelector('[data-evsu-note]'); if (!input || !note) return; const check = () => { const value = input.value.trim().toLowerCase(); note.hidden = !/@[^@\s]+\.[^@\s]+$/.test(value) || /@([a-z0-9-]+\.)*evsu\.edu\.ph$/.test(value); }; input.addEventListener('input', check); check(); })();</script></div>
                    <div><label for="phone">Phone number <span class="settings-optional">optional</span></label><input id="phone" name="phone" type="tel" autocomplete="tel" value="<?php echo e($profile['phone']); ?>"></div>
                    <?php $isEmployee = ($profile['account_role'] ?? 'student') === 'employee'; ?>
                    <div class="settings-field-wide"><label for="department_course"><?php echo $isEmployee ? 'Department' : 'Program'; ?></label><select id="department_course" name="department_course" required><?php echo program_options($conn, (string) $profile['department_course'], [$isEmployee ? 'employee' : 'student']); ?></select></div>
                    <?php if (!$isEmployee): $currentYear = (string) ($profile['year_level'] ?? ''); ?>
                    <div><label for="year_level">Year level</label><select id="year_level" name="year_level" required><option value="" disabled<?php echo in_array($currentYear, ['1', '2', '3', '4', '5'], true) ? '' : ' selected'; ?>>Choose your year</option><?php foreach ([1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th', 5 => '5th'] as $year => $label): ?><option value="<?php echo $year; ?>"<?php echo $currentYear === (string) $year ? ' selected' : ''; ?>><?php echo $label; ?> year</option><?php endforeach; ?></select><small class="settings-help">Update it when you move up a year.</small></div>
                    <?php endif; ?>
                    <!-- Sex and accessibility / special assistance, at the bottom of Personal info (includes/accessibility.php). -->
                    <div class="settings-field-wide settings-a11y" id="accessibility"><?php echo accessibility_fields(accessibility_load($conn, (int) current_user()['id']), '../', false); ?></div>
                </div>
            </section>

            <section class="settings-card" id="campus-id" aria-labelledby="campus-id-title">
                <header class="settings-card-head"><span class="settings-card-icon"><?php echo $icon('card'); ?></span><div><h3 id="campus-id-title">Campus ID</h3><p>The RFID card you tap at the campus gates.</p></div></header>
                <fieldset class="settings-options">
                    <legend>Does your ID have RFID?</legend>
                    <label class="settings-option"><input type="radio" name="rfid_supported" value="1" <?php echo $rfidSupported ? 'checked' : ''; ?>><span><strong>Yes, it has RFID</strong><small>I tap it at the gates</small></span></label>
                    <label class="settings-option"><input type="radio" name="rfid_supported" value="0" <?php echo $rfidSupported ? '' : 'checked'; ?>><span><strong>No RFID</strong><small>My ID can't be scanned</small></span></label>
                </fieldset>
                <div class="settings-fields">
                    <div class="settings-field-wide" id="rfid-number-field" <?php echo $rfidSupported ? '' : 'hidden'; ?>>
                        <label for="rfid_number">RFID card number</label>
                        <input id="rfid_number" name="rfid_number" type="text" maxlength="64" autocomplete="off" spellcheck="false" class="settings-mono" value="<?php echo e($profile['rfid_number'] ?? ''); ?>" placeholder="Your RFID number">
                    </div>
                    <p class="settings-note settings-field-wide" id="rfid-status" <?php echo $rfidSupported ? 'hidden' : ''; ?>>Your ID isn't linked to the gate scanners. You can add a card number here later.</p>
                </div>
            </section>

            <section class="settings-card" id="security" aria-labelledby="security-title">
                <header class="settings-card-head"><span class="settings-card-icon"><?php echo $icon('lock'); ?></span><div><h3 id="security-title">Security</h3><p>Your password and how you sign in.</p></div></header>
                <?php if ($usingStaffLogin): ?>
                <p>Your staff username and password work in both the user portal and staff console.</p>
                <a class="btn btn-outline" href="<?php echo e(staff_user_route('password')); ?>"><?php echo is_user_app() ? 'Change staff password' : 'Manage staff password and sign-in'; ?></a>
                <?php else: ?>
                <?php if (!empty($profile['must_change_password'])): ?><div class="alert alert-error" role="alert">An administrator made this account with a temporary password. Choose your own password here to start using the portal.</div><?php endif; ?>
                <h4 class="settings-subhead">Change password</h4>
                <div class="settings-fields">
                    <div class="settings-field-wide">
                        <div class="settings-label-row"><label for="current_password">Current password</label><button type="submit" class="settings-inline-link" form="send-reset-form">Forgot your password?</button></div>
                        <input id="current_password" name="current_password" type="password" maxlength="72" autocomplete="current-password" placeholder="Needed to set a new password" data-password-current>
                    </div>
                    <div><label for="new_password">New password</label><input id="new_password" name="new_password" type="password" minlength="8" maxlength="72" autocomplete="new-password" placeholder="At least 8 characters" data-password></div>
                    <div><label for="confirm_password">Confirm new password</label><input id="confirm_password" name="confirm_password" type="password" maxlength="72" autocomplete="new-password" data-password-confirm></div>
                    <div class="settings-field-wide settings-password-feedback">
                        <div class="settings-meter" data-password-meter data-level="0" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
                        <small data-password-hint aria-live="polite"></small><small class="settings-match" data-password-match aria-live="polite"></small>
                    </div>
                </div>
                <div class="settings-divider"></div>
                <label class="settings-switch" for="enable_email_2fa">
                    <span><strong>Two-step sign-in by email</strong><small><?php echo !empty($profile['email_2fa_enabled']) ? 'On. A one-time code is emailed each time you sign in.' : 'Off. Turning it on sends a verification code when you save.'; ?></small></span>
                    <input id="enable_email_2fa" name="enable_email_2fa" type="checkbox" role="switch" value="1" <?php echo !empty($profile['email_2fa_enabled']) ? 'checked' : ''; ?>>
                </label>
                <?php endif; ?>
            </section>

            <section class="settings-card" id="notification-settings" aria-labelledby="preferences-title">
                <header class="settings-card-head"><span class="settings-card-icon"><?php echo $icon('sliders'); ?></span><div><h3 id="preferences-title">Settings</h3><p>How the portal looks, and how we notify you.</p></div></header>
                <fieldset class="settings-options settings-theme-options">
                    <legend>Appearance</legend>
                    <label class="settings-option settings-theme"><input type="radio" name="ui_theme" value="light" <?php echo user_ui_theme($profile['ui_theme'] ?? '') === 'light' ? 'checked' : ''; ?>><span class="settings-theme-preview is-light" aria-hidden="true"><i></i><i></i><i></i></span><span><strong>Light</strong><small>Bright and neutral</small></span></label>
                    <label class="settings-option settings-theme"><input type="radio" name="ui_theme" value="dark" <?php echo user_ui_theme($profile['ui_theme'] ?? '') === 'dark' ? 'checked' : ''; ?>><span class="settings-theme-preview is-dark" aria-hidden="true"><i></i><i></i><i></i></span><span><strong>Dark</strong><small>Easier on the eyes at night</small></span></label>
                </fieldset>
                <div class="settings-divider"></div>
                <label class="settings-switch" for="receive_email_notifications">
                    <span><strong>Email notifications</strong><small>Campus alerts, security notices and emergencies, sent to <?php echo e($profile['email']); ?>. Sign-in codes and password resets are always sent.</small></span>
                    <input id="receive_email_notifications" name="receive_email_notifications" type="checkbox" role="switch" value="1" <?php echo !empty($profile['receive_email_notifications']) ? 'checked' : ''; ?>>
                </label>
                <?php $textNumber = campus_sms_number((string) ($profile['phone'] ?? '')); ?>
                <label class="settings-switch" for="receive_sms_notifications">
                    <span><strong>Text message (SMS) alerts</strong><small><?php if ($textNumber): ?>Off unless you turn it on: other campus alerts by text to <?php echo e($profile['phone']); ?>. <?php else: ?>Add a mobile number above to get texts. <?php endif; ?>Emergency alerts are always texted, even when this is off.</small></span>
                    <input id="receive_sms_notifications" name="receive_sms_notifications" type="checkbox" role="switch" value="1" <?php echo !empty($profile['receive_sms_notifications']) ? 'checked' : ''; ?>>
                </label>
                <label class="settings-switch" for="receive_push_notifications">
                    <span><strong>Push notifications</strong><small>Campus alerts and updates pop up on phones where you're signed in to the Campus Presence app. Emergency alerts always come through, even when this is off.</small><small class="settings-push-blocked" data-push-blocked hidden>Android is blocking notifications from this app. <button type="button" class="settings-inline-link" data-push-allow>Allow notifications</button></small></span>
                    <input id="receive_push_notifications" name="receive_push_notifications" type="checkbox" role="switch" value="1" <?php echo !isset($profile['receive_push_notifications']) || !empty($profile['receive_push_notifications']) ? 'checked' : ''; ?>>
                </label>
                <label class="settings-switch" for="map-buffer">
                    <span><strong>Show the buffer zone on the campus map</strong><small>See the small area just outside the campus fence where your status stays the same, so you're never switched on or off campus by mistake.</small></span>
                    <input id="map-buffer" type="checkbox" role="switch" data-no-dirty>
                </label>
                <script>
                    (() => {
                        const box = document.getElementById('map-buffer');
                        try { box.checked = localStorage.getItem('cp-map-buffer') === '1'; } catch (_) { /* storage blocked */ }
                        box.addEventListener('change', () => { try { localStorage.setItem('cp-map-buffer', box.checked ? '1' : '0'); } catch (_) { /* storage blocked */ } });
                    })();
                </script>
                <?php if (is_user_app()): ?>
                <script>
                    (() => {
                        // In the app: say so when Android itself blocks this app's notifications, and offer to allow them.
                        const app = window.CampusApp, note = document.querySelector('[data-push-blocked]');
                        if (!app || !app.notificationsAllowed || !note) return;
                        const update = () => { note.hidden = app.notificationsAllowed() || !document.getElementById('receive_push_notifications').checked; };
                        note.querySelector('[data-push-allow]').addEventListener('click', () => app.allowNotifications());
                        document.getElementById('receive_push_notifications').addEventListener('change', update);
                        document.addEventListener('visibilitychange', () => { if (!document.hidden) update(); });
                        window.campusNotificationsChanged = update;
                        update();
                    })();
                </script>
                <label class="settings-switch" for="campus-presence" data-presence-row>
                    <span><strong>Count me on campus</strong><small>Your attendance stays right, even if you forget to tap your ID at the gate. Your exact location stays private on your phone: only "on campus" or "off campus" is shared. You can turn this off anytime. <a href="#location-guide" data-location-guide>How to allow location</a></small></span>
                    <input id="campus-presence" type="checkbox" role="switch" data-no-dirty>
                </label>
                <script>
                    (() => {
                        const box = document.getElementById('campus-presence');
                        if (!box) return;
                        if (!window.CampusApp) { box.closest('[data-presence-row]').hidden = true; return; }
                        box.checked = window.CampusApp.presenceOn();
                        const apply = (on) => { box.checked = on; box.disabled = true; window.CampusApp.setPresence(on); };
                        // Turning it on is when Android asks for location: show the "Allow all the time" guide first.
                        box.addEventListener('change', () => {
                            if (!box.checked || !window.campusLocationGuide) { apply(box.checked); return; }
                            box.checked = false;
                            window.campusLocationGuide(() => apply(true));
                        });
                        window.campusPresenceChanged = (on) => { box.checked = on; box.disabled = false; };
                    })();
                </script>
                <div class="settings-app-version" data-count-note hidden>
                    <span><strong>Hide the On-campus note</strong><small>Prefer a cleaner notification bar? Hide the small "On campus" note. Everything keeps working, and you'll still get campus alerts.</small><b class="settings-app-installed" data-count-note-state></b></span>
                    <button type="button" class="btn-outline btn-sm" data-count-note-open>Hide note</button>
                </div>
                <script>
                    (() => {
                        // App 1.13+: whether the note shows, and a shortcut to Android's setting for just that note.
                        const row = document.querySelector('[data-count-note]'), app = window.CampusApp;
                        if (!row || !app || typeof app.countNoteShown !== 'function') return;
                        const button = row.querySelector('[data-count-note-open]'), state = row.querySelector('[data-count-note-state]');
                        const show = () => {
                            const shown = app.countNoteShown();
                            state.textContent = shown ? 'Note: showing' : 'Note: hidden';
                            button.textContent = shown ? 'Hide note' : 'Show note';
                        };
                        row.hidden = false;
                        button.addEventListener('click', () => app.countNoteSettings());
                        document.addEventListener('visibilitychange', () => { if (!document.hidden) show(); }); // back from Android's settings
                        show();
                    })();
                </script>
                <?php endif; ?>
                <?php if (is_user_app()): // the app's version, and where to update it
                    $appInstalled = user_app_version();
                    $appRelease = mobile_app_release('android');
                    $appNewer = $appRelease && $appRelease['version'] !== '' && $appInstalled !== null && version_compare($appRelease['version'], $appInstalled, '>');
                    // Apps before 1.11 always said 1.0 whatever their version.
                    $appShown = $appInstalled === null ? 'unknown' : ($appInstalled === '1.0' ? '1.10 or older' : $appInstalled); ?>
                <div class="settings-divider"></div>
                <div class="settings-app-version" data-app-version data-release="<?php echo e($appRelease['version'] ?? ''); ?>">
                    <span><strong>App version</strong><b class="settings-app-installed" data-app-installed>Installed: <?php echo e($appShown); ?></b><small><?php echo $appNewer ? 'Version ' . e($appRelease['version']) . ' is available: download it and tap Update. Your account and settings stay.' : 'This is the newest version.'; ?></small></span>
                    <?php if ($appNewer): ?><a class="btn btn-sm" href="../download.php">Update</a><?php else: ?><span class="settings-app-ok" data-app-ok>Up to date</span><?php endif; ?>
                </div>
                <?php if ($appInstalled === null): ?>
                <script>
                    (() => {
                        // This page came from the app's saved copy, which doesn't say the version: read it on the phone.
                        const row = document.querySelector('[data-app-version]'), found = navigator.userAgent.match(/CampusPresenseUser\/([0-9][0-9A-Za-z.\-]*)/);
                        if (!row || !found) return;
                        const installed = found[1] === '1.0' ? '1.10 or older' : found[1];
                        row.querySelector('[data-app-installed]').textContent = `Installed: ${installed}`;
                        const newer = (a, b) => { const x = a.split('.').map(Number), y = b.split('.').map(Number); for (let i = 0; i < Math.max(x.length, y.length); i++) { if ((x[i] || 0) !== (y[i] || 0)) return (x[i] || 0) > (y[i] || 0); } return false; };
                        const release = row.dataset.release;
                        if (release && newer(release, found[1])) {
                            row.querySelector('small').textContent = `Version ${release} is available: download it and tap Update. Your account and settings stay.`;
                            row.querySelector('[data-app-ok]')?.replaceWith(Object.assign(document.createElement('a'), { className: 'btn btn-sm', href: '../download.php', textContent: 'Update' }));
                        }
                    })();
                </script>
                <?php endif; ?>
                <?php endif; ?>
                <?php $myCredit = credits_for_user($conn, (int) $profile['id']); ?>
                <div class="settings-divider"></div>
                <div class="settings-credit">
                    <span><strong>Pilot tester credit</strong><small><?php if ($myCredit): ?>You're thanked as <b><?php echo e($myCredit['display_name']); ?></b> on the About page<?php echo $myCredit['is_hidden'] ? ' (hidden by an administrator for now)' : ''; ?>. Anyone can see it.<?php else: ?>Add your name, or a nickname, to the pilot testers thanked on the About page. Anyone can see it.<?php endif; ?></small></span>
                    <div class="settings-credit-row">
                        <input type="text" name="credit_name" form="credit-form" maxlength="<?php echo CREDIT_NAME_MAX; ?>" value="<?php echo e($myCredit['display_name'] ?? ''); ?>" placeholder="Name in the credits" aria-label="Name in the credits" required data-no-dirty>
                        <button type="submit" form="credit-form" name="action" value="save" class="btn-outline btn-sm"><?php echo $myCredit ? 'Update' : 'Add me'; ?></button>
                        <?php if ($myCredit): ?><button type="submit" form="credit-form" name="action" value="remove" class="btn-outline btn-sm" formnovalidate>Remove</button><?php endif; ?>
                    </div>
                </div>
            </section>

            <section class="settings-card settings-card-danger" id="missing-id-settings" aria-labelledby="missing-id-title">
                <header class="settings-card-head"><span class="settings-card-icon"><?php echo $icon('alert'); ?></span><div><h3 id="missing-id-title"><?php echo $activeMissingReport ? 'Missing ID report' : 'Lost your ID?'; ?></h3>
                    <p><?php if ($activeMissingReport): ?>Reported <?php echo e(friendly_time($activeMissingReport['created_at'])); ?>. <?php echo !empty($activeMissingReport['card_disabled']) ? 'The card is blocked, so any scan of it is flagged.' : 'The card is still active.'; ?><?php elseif (!empty($profile['rfid_number'])): ?>Report it so nobody else can use your card at the gates.<?php else: ?>No card is linked, but you can still let an administrator know.<?php endif; ?></p></div></header>
                <?php // Report a missing ID (or, once reported, update it): a card matching "Need a new ID?" below. ?>
                <div class="id-report<?php echo $activeMissingReport ? ' is-reported' : ''; ?>">
                    <div class="id-request-head">
                        <span class="id-request-icon" aria-hidden="true"><?php if ($activeMissingReport): ?><svg viewBox="0 0 24 24"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3M12 15v2"/></svg><?php else: ?><svg viewBox="0 0 24 24"><path d="M10.3 4.2 2.6 17.5A2 2 0 0 0 4.3 20.5h15.4a2 2 0 0 0 1.7-3L13.7 4.2a2 2 0 0 0-3.4 0Z"/><path d="M12 9.5v4M12 17h.01"/></svg><?php endif; ?></span>
                        <div>
                            <strong><?php echo $activeMissingReport ? 'Your ID is reported missing' : 'Lost or stolen card?'; ?></strong>
                            <p><?php if ($activeMissingReport): ?>Reported <?php echo e(friendly_time($activeMissingReport['created_at'])); ?>.<?php elseif (!empty($profile['rfid_number'])): ?>Report it so nobody else can use your card at the gates.<?php else: ?>No card is linked, but you can still let an administrator know.<?php endif; ?></p>
                        </div>
                    </div>
                    <?php if ($activeMissingReport): ?>
                    <div class="id-report-chips">
                        <?php if (!empty($activeMissingReport['rfid_number'])): ?><span class="id-report-chip settings-mono"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2.5"/><path d="M3 10h18"/></svg>Card <?php echo e($activeMissingReport['rfid_number']); ?></span><?php endif; ?>
                        <span class="id-report-chip <?php echo !empty($activeMissingReport['card_disabled']) ? 'is-blocked' : 'is-active'; ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><?php echo !empty($activeMissingReport['card_disabled']) ? '<circle cx="12" cy="12" r="9"/><path d="m5.7 5.7 12.6 12.6"/>' : '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>'; ?></svg><?php echo !empty($activeMissingReport['card_disabled']) ? 'Blocked at the gates' : 'Still active'; ?></span>
                    </div>
                    <button type="button" class="id-report-button is-recover" id="open-recovery-dialog">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12a8 8 0 1 1-2.3-5.6M20 4v5h-5"/></svg>
                        <span>Found it or got a new one?<small>Unblock your card or switch to a replacement</small></span>
                        <svg class="id-request-button-go" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
                    </button>
                    <p class="id-request-hint"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg><?php echo !empty($activeMissingReport['card_disabled']) ? 'Any scan of this card is flagged, so nobody else can use it.' : 'The card still works at the gates.'; ?></p>
                    <?php else: ?>
                    <button type="button" class="id-report-button" id="open-lost-id-dialog">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 4.5 6v5.5c0 4.5 3.2 8.2 7.5 9.5 4.3-1.3 7.5-5 7.5-9.5V6L12 3Z"/><path d="M12 8v4.5M12 16h.01"/></svg>
                        <span>Report missing ID<small>An administrator is notified right away</small></span>
                        <svg class="id-request-button-go" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
                    </button>
                    <p class="id-request-hint"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12a8 8 0 1 1-2.3-5.6M20 4v5h-5"/></svg>Quick to do, and you can undo it when you find your card.</p>
                    <?php endif; ?>
                </div>
                <?php // Requesting a replacement ID is done on a separate site (not Campus Presence): the app opens it in the phone's browser. ?>
                <div class="id-request">
                    <div class="id-request-head">
                        <span class="id-request-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2.5"/><circle cx="9" cy="11" r="2"/><path d="M6.5 16c.5-1.5 1.5-2.2 2.5-2.2s2 .7 2.5 2.2M14 10h4M14 13.5h3"/></svg></span>
                        <div>
                            <strong>Need a new ID?</strong>
                            <p>Request a replacement on the EVSU ID System website.</p>
                        </div>
                    </div>
                    <a class="id-request-button" href="https://evsu-id-system.onrender.com/" target="_blank" rel="noopener noreferrer external" data-native>
                        <svg class="id-request-button-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18Z"/><path d="M3.6 9h16.8M3.6 15h16.8M12 3c2.3 2.4 3.5 5.4 3.5 9s-1.2 6.6-3.5 9c-2.3-2.4-3.5-5.4-3.5-9s1.2-6.6 3.5-9Z"/></svg>
                        <span>Request ID<small>evsu-id-system.onrender.com</small></span>
                        <svg class="id-request-button-go" viewBox="0 0 24 24" aria-hidden="true"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg>
                    </a>
                    <p class="id-request-hint"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 7h10v10M17 7 7 17"/></svg>Opens in your phone's browser, outside the app.</p>
                    <div class="id-request-credit">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
                        <p>The EVSU ID System is <strong>not part of Campus Presence</strong> and is not associated with it. It was made by another team, <strong>LARP</strong>, and all credit goes to them.</p>
                    </div>
                </div>
            </section>
        </div>
    </div>

    <div class="settings-savebar<?php echo $error ? ' is-error' : ($ok ? ' is-ok' : ''); ?>" data-save-bar>
        <span class="settings-save-status" id="profile-change-status" role="status" aria-live="polite" data-save-status><?php echo e($error ?: ($ok ?: 'All changes saved')); ?></span>
        <button type="button" class="btn-outline" data-discard hidden>Discard</button>
        <button type="submit" id="save-profile-changes" data-save-button disabled>Save changes</button>
    </div>
</form>
<form id="credit-form" method="post" action="credit.php" hidden data-native><input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="return" value="profile"><input type="hidden" name="name_choice" value="custom"></form>
<form id="send-reset-form" method="post" action="settings.php" hidden><input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="send_reset_link"></form>
<?php // Log out (the app and browsers have no sidebar with it) ?>
<form class="app-logout-row" method="post" action="/CampusPresense_2.0/logout.php"><button class="sidebar-logout app-logout-button" type="submit"><svg class="nav-icon" aria-hidden="true"><use href="#icon-logout"/></svg>Log out</button></form>
</div>

<?php if ($activeMissingReport): ?>
<dialog id="recovery-dialog" class="report-sheet settings-dialog" aria-labelledby="recovery-title">
    <form method="post" action="settings.php">
        <input type="hidden" name="action" value="recover_lost_id"><input type="hidden" name="report_id" value="<?php echo (int) $activeMissingReport['id']; ?>">
        <header class="report-sheet-head"><span class="settings-card-icon"><?php echo $icon('card'); ?></span><div class="report-sheet-title"><h2 id="recovery-title">Update your ID</h2><p>Use the card you found, or switch to a replacement. A replaced card stays blocked.</p></div></header>
        <div class="report-sheet-body">
            <fieldset class="settings-options">
                <legend>Which card will you use?</legend>
                <?php if (!empty($activeMissingReport['rfid_number'])): ?><label class="settings-option"><input type="radio" name="recovery_choice" value="previous" checked><span><strong>I found my card</strong><small>Unblock <?php echo e($activeMissingReport['rfid_number']); ?></small></span></label><?php endif; ?>
                <label class="settings-option"><input type="radio" name="recovery_choice" value="replace" <?php echo empty($activeMissingReport['rfid_number']) ? 'checked' : ''; ?>><span><strong>I have a new card</strong><small>The old one stays blocked</small></span></label>
            </fieldset>
            <div id="replacement-rfid-field" <?php echo !empty($activeMissingReport['rfid_number']) ? 'hidden' : ''; ?>><label for="replacement_rfid_number">New card number</label><input id="replacement_rfid_number" name="replacement_rfid_number" type="text" maxlength="64" autocomplete="off" class="settings-mono" placeholder="Enter the new card number"></div>
        </div>
        <footer class="report-sheet-foot"><span></span><div class="report-sheet-actions"><button type="button" class="btn-outline" id="cancel-recovery">Cancel</button><button type="submit">Update ID</button></div></footer>
    </form>
</dialog>
<?php else: ?>
<dialog id="lost-id-dialog" class="report-sheet settings-dialog" aria-labelledby="lost-id-dialog-title">
    <form method="post" action="settings.php">
        <input type="hidden" name="action" value="report_lost_id">
        <header class="report-sheet-head"><span class="settings-card-icon settings-card-icon-danger"><?php echo $icon('alert'); ?></span><div class="report-sheet-title"><h2 id="lost-id-dialog-title">Report a missing ID</h2><p>An administrator is notified. You can undo this when you find it.</p></div></header>
        <div class="report-sheet-body">
            <div><label for="lost_date">When did you lose it?</label><input id="lost_date" name="lost_date" type="date" max="<?php echo e(date('Y-m-d')); ?>" value="<?php echo e(date('Y-m-d')); ?>" required></div>
            <div><label for="lost_id_note">What happened?</label><textarea id="lost_id_note" name="lost_id_note" rows="3" maxlength="2000" required placeholder="Example: Probably left it in the library around noon."></textarea></div>
            <label class="settings-switch" for="disable_card"><span><strong>Block the card now</strong><small>Recommended. Anyone who taps it will be flagged.</small></span><input id="disable_card" name="disable_card" type="checkbox" role="switch" value="1" checked></label>
        </div>
        <footer class="report-sheet-foot"><span></span><div class="report-sheet-actions"><button type="button" class="btn-outline" id="cancel-lost-id">Cancel</button><button type="submit" class="btn-danger">Report missing ID</button></div></footer>
    </form>
</dialog>
<?php endif; ?>
<?php echo profile_photo_dialogs(); ?>
<script>
(() => {
    const noMiddle = document.getElementById('no_middle_name');
    const middle = document.getElementById('middle_name');
    function syncMiddleName() {
        middle.disabled = noMiddle.checked;
        middle.required = !noMiddle.checked;
        if (noMiddle.checked) middle.value = '';
    }
    noMiddle.addEventListener('change', syncMiddleName);
    syncMiddleName();

    const rfidNumberField = document.getElementById('rfid-number-field');
    const rfidNumberInput = document.getElementById('rfid_number');
    const rfidStatus = document.getElementById('rfid-status');
    function syncRfidSupport() {
        const supported = document.querySelector('input[name="rfid_supported"]:checked')?.value === '1';
        rfidNumberField.hidden = !supported;
        rfidNumberInput.disabled = !supported;
        rfidStatus.hidden = supported;
        if (!supported) rfidNumberInput.value = '';
    }
    document.querySelectorAll('input[name="rfid_supported"]').forEach((input) => input.addEventListener('change', syncRfidSupport));
    syncRfidSupport();

    const lostIdDialog = document.getElementById('lost-id-dialog');
    if (lostIdDialog) {
        document.getElementById('open-lost-id-dialog').addEventListener('click', () => lostIdDialog.showModal());
        document.getElementById('cancel-lost-id').addEventListener('click', () => lostIdDialog.close());
    }
    const recoveryDialog = document.getElementById('recovery-dialog');
    if (recoveryDialog) {
        const replacementField = document.getElementById('replacement-rfid-field');
        const replacementInput = document.getElementById('replacement_rfid_number');
        function syncReplacementField() {
            const needsReplacement = recoveryDialog.querySelector('input[name="recovery_choice"]:checked')?.value === 'replace';
            replacementField.hidden = !needsReplacement;
            replacementInput.required = needsReplacement;
        }
        recoveryDialog.querySelectorAll('input[name="recovery_choice"]').forEach((input) => input.addEventListener('change', syncReplacementField));
        syncReplacementField();
        document.getElementById('open-recovery-dialog').addEventListener('click', () => recoveryDialog.showModal());
        document.getElementById('cancel-recovery').addEventListener('click', () => recoveryDialog.close());
    }
})();
</script>
<script src="../assets/js/settings-page.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/settings-page.js'); ?>"></script>
<script src="../assets/js/profile-crop.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/profile-crop.js'); ?>"></script>
<?php require __DIR__ . '/../includes/user_layout_end.php'; ?>
