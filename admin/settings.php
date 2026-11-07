<?php
require_once __DIR__ . '/../includes/init.php';
require_admin();

$adminId = (int) current_admin()['id'];
$profileStmt = $conn->prepare('SELECT id, username, first_name, last_name, email, profile_picture, cover_picture, ui_theme, email_2fa_enabled FROM admins WHERE id = ? LIMIT 1');
$profileStmt->bind_param('i', $adminId);
$profileStmt->execute();
$profile = $profileStmt->get_result()->fetch_assoc();
$profileStmt->close();

$error = flash('error');
$ok = flash('ok');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') === 'separate_user_profile') {
        $problem = staff_user_detach($conn);
        if ($problem) { flash('error', $problem); redirect('settings.php'); }
        redirect('user_portal.php');
    }
    // ---------- Two-step sign-in (emailed codes): its own small form, separate from the profile ----------
    $twoStep = (string) ($_POST['action'] ?? '');
    if (in_array($twoStep, ['twofa_start', 'twofa_confirm', 'twofa_cancel', 'twofa_off', 'twofa_require'], true)) {
        $accountQuery = $conn->prepare('SELECT password_hash, email, email_2fa_enabled FROM admins WHERE id = ? LIMIT 1');
        $accountQuery->bind_param('i', $adminId);
        $accountQuery->execute();
        $account = $accountQuery->get_result()->fetch_assoc() ?: [];
        $accountQuery->close();
        $passwordOk = static function () use ($conn, $profile, $account): ?string {
            $typed = (string) ($_POST['twofa_password'] ?? '');
            if ($typed === '') return 'Enter your current password first.';
            return verify_current_password($conn, 'admin', (string) $profile['username'], (string) ($account['password_hash'] ?? ''), $typed);
        };
        if ($twoStep === 'twofa_start') {
            $email = trim((string) ($account['email'] ?? ''));
            if ($email === '') { flash('error', 'Add your email in Profile and save it first: that is where the codes go.'); redirect('settings.php#security'); }
            if (!campus_mail_ready()) { flash('error', 'Email is not set up on this server yet, so codes can\'t be sent.'); redirect('settings.php#security'); }
            if ($problem = $passwordOk()) { flash('error', $problem); redirect('settings.php#security'); }
            // Prove the address works before switching it on, so nobody locks themselves out with a mistyped email.
            $challengeId = campus_admin_email_code($conn, $adminId, $email, 'enable', 'Confirm two-step sign-in', 'You are turning on two-step sign-in for your Campus Presence staff account.');
            if (!$challengeId) { flash('error', 'We could not send the code. Wait a minute and try again.'); redirect('settings.php#security'); }
            $_SESSION['admin_2fa_challenge'] = $challengeId;
            flash('ok', 'We emailed a 6-digit code to ' . campus_mask_email($email) . '. Enter it below to finish.');
        } elseif ($twoStep === 'twofa_confirm') {
            $challengeId = (int) ($_SESSION['admin_2fa_challenge'] ?? 0);
            $code = preg_replace('/\s+/', '', (string) ($_POST['twofa_code'] ?? ''));
            if (!$challengeId || !campus_admin_check_code($conn, $challengeId, $adminId, 'enable', $code)) {
                flash('error', 'That code is wrong or has expired. Check the newest email, or start again.');
                redirect('settings.php#security');
            }
            unset($_SESSION['admin_2fa_challenge']);
            $on = $conn->prepare('UPDATE admins SET email_2fa_enabled = 1 WHERE id = ?');
            $on->bind_param('i', $adminId);
            $on->execute();
            $on->close();
            admin_audit_log($conn, 'admin_two_step_on', 'admin', $adminId, []);
            flash('ok', 'Two-step sign-in is on. Next time you sign in, we will email you a code after your password.');
        } elseif ($twoStep === 'twofa_cancel') {
            unset($_SESSION['admin_2fa_challenge']);
        } elseif ($twoStep === 'twofa_off') {
            if ($problem = $passwordOk()) { flash('error', $problem); redirect('settings.php#security'); }
            $off = $conn->prepare('UPDATE admins SET email_2fa_enabled = 0 WHERE id = ?');
            $off->bind_param('i', $adminId);
            $off->execute();
            $off->close();
            admin_audit_log($conn, 'admin_two_step_off', 'admin', $adminId, []);
            flash('ok', system_setting($conn, 'auth.staff_email_codes') === '1'
                ? 'Turned off for your account, but codes are still required for all staff (see below).'
                : 'Two-step sign-in is off.');
        } elseif ($twoStep === 'twofa_require') {
            if (staff_role() !== 'admin') { flash('error', 'Only Admins can change this.'); redirect('settings.php#security'); }
            if ($problem = $passwordOk()) { flash('error', $problem); redirect('settings.php#security'); }
            $required = !empty($_POST['twofa_require_all']) ? '1' : '0';
            system_settings_save($conn, ['auth.staff_email_codes' => $required], $adminId);
            admin_audit_log($conn, 'staff_two_step_required', 'system', null, ['required' => $required === '1']);
            flash('ok', $required === '1' ? 'Every staff account with an email now signs in with an emailed code.' : 'Emailed codes are now each staff member\'s own choice.');
        }
        redirect('settings.php#security');
    }

    if (($_POST['action'] ?? '') === 'save_theme') {
        $theme = $_POST['ui_theme'] ?? 'light';
        if (!in_array($theme, ['light', 'dark'], true)) {
            flash('error', 'Choose a valid appearance.');
        } else {
            $themeUpdate = $conn->prepare('UPDATE admins SET ui_theme = ? WHERE id = ?');
            $themeUpdate->bind_param('si', $theme, $adminId);
            $themeUpdate->execute();
            $themeUpdate->close();
            admin_audit_log($conn, 'admin_theme_changed', 'admin', $adminId, ['theme' => $theme]);
            flash('ok', 'Appearance preference saved.');
        }
        redirect('settings.php');
    }
    $firstName = trim($_POST['first_name'] ?? '');
    $lastName = trim($_POST['last_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if ($firstName === '' || $lastName === '' || $email === '') {
        flash('error', 'Please complete all required profile fields.');
        redirect('settings.php');
    }
    if (strlen($firstName) > 80 || strlen($lastName) > 80 || strlen($email) > 120) {
        flash('error', 'Name or email is too long.');
        redirect('settings.php');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash('error', 'Enter a valid email address.');
        redirect('settings.php');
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
        $accountQuery = $conn->prepare('SELECT password_hash FROM admins WHERE id = ? LIMIT 1');
        $accountQuery->bind_param('i', $adminId);
        $accountQuery->execute();
        $currentHash = (string) ($accountQuery->get_result()->fetch_assoc()['password_hash'] ?? '');
        $accountQuery->close();
        $passwordProblem = verify_current_password($conn, 'admin', (string) $profile['username'], $currentHash, (string) ($_POST['current_password'] ?? ''));
        if ($passwordProblem !== null) {
            flash('error', $passwordProblem);
            redirect('settings.php#security');
        }
    }
    if (!empty(current_admin()['must_change_password']) && $newPassword === '') {
        flash('error', 'Set a new password of at least 8 characters to finish securing this admin account.');
        redirect('settings.php#security');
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

    // Appearance is saved with the rest of the profile (the old separate "save_theme" form still works).
    $theme = in_array($_POST['ui_theme'] ?? '', ['light', 'dark'], true) ? $_POST['ui_theme'] : ($profile['ui_theme'] ?? 'light');
    $update = $conn->prepare('UPDATE admins SET first_name = ?, last_name = ?, email = ?, profile_picture = ?, cover_picture = ?, ui_theme = ? WHERE id = ?');
    $update->bind_param('ssssssi', $firstName, $lastName, $email, $profilePicture, $coverPicture, $theme, $adminId);
    $update->execute();
    $update->close();

    if ($newPassword !== '') {
        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $passwordUpdate = $conn->prepare('UPDATE admins SET password_hash = ?, must_change_password = 0 WHERE id = ?');
        $passwordUpdate->bind_param('si', $passwordHash, $adminId);
        $passwordUpdate->execute();
        $passwordUpdate->close();
        $_SESSION['admin']['must_change_password'] = 0;
        staff_remember_forget_all($conn, $adminId, true);
        admin_audit_log($conn, 'admin_password_changed', 'admin', $adminId, []);
    }

    admin_audit_log($conn, 'admin_profile_updated', 'admin', $adminId, [
        'first_name' => $firstName,
        'last_name' => $lastName,
        'email' => $email,
    ]);
    flash('ok', 'Admin settings saved.');
    redirect('settings.php');
}

$activeNav = 'settings';
$pageTitle = 'Profile | Campus Presence';
$pageHeading = 'Profile';
require __DIR__ . '/../includes/admin_layout_start.php';
$mustChange = !empty(current_admin()['must_change_password']);
$fullName = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''));
$initials = strtoupper(substr($profile['first_name'] ?? 'A', 0, 1) . substr($profile['last_name'] ?? '', 0, 1));
$icons = [
    'person' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    'lock' => '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3M12 15v2"/>',
    'sliders' => '<path d="M4 7h10M18 7h2M4 17h4M12 17h8"/><circle cx="16" cy="7" r="2"/><circle cx="10" cy="17" r="2"/>',
    'camera' => '<path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/>',
    'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
    'shield' => '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/>',
];
$icon = static fn(string $name): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $icons[$name] . '</svg>';
?>
<div class="settings-page">
<?php if ($mustChange): ?><div class="alert alert-error" role="alert"><strong>Set a new password to continue.</strong> This account still uses an old password. Choose a new one of at least 8 characters in Security below.</div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($ok): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>

<form class="settings-form" id="admin-profile-form" method="post" action="settings.php" enctype="multipart/form-data" data-settings-form>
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
                <p><?php if (staff_user_role_allowed(staff_role())): ?><span class="settings-role">Employee</span><?php echo staff_user_badge(staff_role()); ?><?php else: ?><span class="settings-role"><?php echo e(staff_role() === 'admin' ? 'Administrator' : RBAC_STAFF_ROLES[staff_role()]['label'] . ' staff'); ?></span><?php endif; ?><span>@<?php echo e($profile['username']); ?></span><?php if (!empty($profile['email'])): ?><span><?php echo e($profile['email']); ?></span><?php endif; ?></p>
            </div>
            <span class="settings-status-chip <?php echo $mustChange ? 'tone-danger' : 'tone-ok'; ?>"><i aria-hidden="true"></i><?php echo $mustChange ? 'Password change required' : 'Account secured'; ?></span>
        </div>
    </section>
    <p class="settings-photo-help">Photos: JPG, PNG or WebP up to 5 MB. You can drag and zoom to position them before saving.</p>

    <div class="settings-layout">
        <nav class="settings-nav" aria-label="Settings sections" data-settings-nav>
            <a href="#profile"><?php echo $icon('person'); ?>Profile</a>
            <a href="#security"><?php echo $icon('lock'); ?>Security</a>
            <a href="#appearance"><?php echo $icon('sliders'); ?>Appearance</a>
        </nav>

        <div class="settings-sections">
            <section class="settings-card" id="profile" aria-labelledby="profile-title">
                <header class="settings-card-head"><span class="settings-card-icon"><?php echo $icon('person'); ?></span><div><h3 id="profile-title">Profile</h3><p>Shown in the audit log and on changes you make.</p></div></header>
                <div class="settings-fields">
                    <div class="settings-field-wide"><span class="settings-label">Username</span><div class="settings-readonly">@<?php echo e($profile['username']); ?><small>Used to sign in · can't be changed</small></div></div>
                    <div><label for="first_name">First name</label><input id="first_name" name="first_name" type="text" maxlength="80" required autocomplete="given-name" value="<?php echo e($profile['first_name'] ?? ''); ?>"></div>
                    <div><label for="last_name">Last name</label><input id="last_name" name="last_name" type="text" maxlength="80" required autocomplete="family-name" value="<?php echo e($profile['last_name'] ?? ''); ?>"></div>
                    <div class="settings-field-wide"><label for="email">Email</label><input id="email" name="email" type="email" maxlength="120" required autocomplete="email" value="<?php echo e($profile['email'] ?? ''); ?>"></div>
                </div>
            </section>

            <section class="settings-card<?php echo $mustChange ? ' settings-card-attention' : ''; ?>" id="security" aria-labelledby="security-title">
                <header class="settings-card-head"><span class="settings-card-icon"><?php echo $icon('shield'); ?></span><div><h3 id="security-title">Security</h3><p><?php echo $mustChange ? 'A new password is required before you can use the admin portal.' : 'Leave blank to keep your current password.'; ?></p></div></header>
                <h4 class="settings-subhead">Change password</h4>
                <div class="settings-fields">
                    <div class="settings-field-wide">
                        <div class="settings-label-row"><label for="current_password">Current password</label><button type="button" class="settings-inline-link" data-open-dialog="staff-forgot-dialog">Forgot your password?</button></div>
                        <input id="current_password" name="current_password" type="password" maxlength="72" autocomplete="current-password" placeholder="<?php echo $mustChange ? 'The temporary password you signed in with' : 'Needed to set a new password'; ?>" data-password-current <?php echo $mustChange ? 'required' : ''; ?>>
                    </div>
                    <div><label for="new_password">New password<?php echo $mustChange ? '' : ' <span class="settings-optional">optional</span>'; ?></label><input id="new_password" name="new_password" type="password" minlength="8" maxlength="72" autocomplete="new-password" placeholder="At least 8 characters" data-password <?php echo $mustChange ? 'required' : ''; ?>></div>
                    <div><label for="confirm_password">Confirm new password</label><input id="confirm_password" name="confirm_password" type="password" maxlength="72" autocomplete="new-password" data-password-confirm <?php echo $mustChange ? 'required' : ''; ?>></div>
                    <div class="settings-field-wide settings-password-feedback">
                        <div class="settings-meter" data-password-meter data-level="0" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
                        <small data-password-hint aria-live="polite"></small><small class="settings-match" data-password-match aria-live="polite"></small>
                    </div>
                </div>

            <?php
            $twoStepRequired = system_setting($conn, 'auth.staff_email_codes') === '1';
            $twoStepOn = !empty($profile['email_2fa_enabled']);
            $twoStepPending = !empty($_SESSION['admin_2fa_challenge']);
            $hasEmail = trim((string) ($profile['email'] ?? '')) !== '';
            $twoStepActive = $hasEmail && ($twoStepOn || $twoStepRequired);
            ?>
            <div class="twofa-block" id="two-step">
                <h4 class="settings-subhead">Two-step sign-in</h4>
                <p class="twofa-intro">After your password, a 6-digit code is emailed to you. Someone who learns your password still can't get in.</p>
                <div class="twofa-status">
                    <span class="settings-status-chip <?php echo $twoStepActive ? 'tone-ok' : 'tone-muted'; ?>"><i aria-hidden="true"></i><?php echo $twoStepActive ? 'On' : 'Off'; ?></span>
                    <span><?php echo $twoStepActive ? 'Codes go to <strong>' . e(campus_mask_email((string) $profile['email'])) . '</strong>' . ($twoStepRequired && !$twoStepOn ? ' · required for all staff' : '') : ($hasEmail ? 'Only your password is needed to sign in.' : 'Add your email in Profile and save it first: that is where the codes go.'); ?></span>
                </div>
                <?php if ($twoStepPending): ?>
                <div class="settings-fields">
                    <div class="settings-field-wide"><label for="twofa_code">Code from the email</label><input id="twofa_code" name="twofa_code" form="admin-2fa-form" class="twofa-code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" placeholder="000000" data-no-dirty></div>
                </div>
                <div class="twofa-actions"><button type="submit" form="admin-2fa-form" name="action" value="twofa_confirm">Confirm and turn on</button><button type="submit" form="admin-2fa-form" name="action" value="twofa_cancel" class="btn-outline" formnovalidate>Cancel</button></div>
                <?php elseif ($hasEmail): ?>
                <div class="settings-fields">
                    <div class="settings-field-wide"><label for="twofa_password">Confirm with your current password</label><input id="twofa_password" name="twofa_password" form="admin-2fa-form" type="password" maxlength="72" autocomplete="current-password" placeholder="Needed to change two-step sign-in" data-no-dirty></div>
                </div>
                <div class="twofa-actions">
                    <?php if ($twoStepOn): ?><button type="submit" form="admin-2fa-form" name="action" value="twofa_off" class="btn-outline is-danger-text">Turn off for my account</button>
                    <?php else: ?><button type="submit" form="admin-2fa-form" name="action" value="twofa_start"<?php echo campus_mail_ready() ? '' : ' disabled title="Email is not set up on this server"'; ?>>Turn on (we'll email a code to confirm)</button><?php endif; ?>
                </div>
                <?php endif; ?>
                <?php if (staff_role() === 'admin'): ?>
                <div class="twofa-require">
                    <h4 class="settings-subhead">For all staff</h4>
                    <label class="twofa-require-row"><input type="checkbox" name="twofa_require_all" value="1" form="admin-2fa-form" data-no-dirty <?php echo $twoStepRequired ? 'checked' : ''; ?>><span><strong>Require emailed codes for every staff account</strong><small>Applies to every Admin, Security and DRRM account that has an email. Accounts without one keep signing in with just their password.</small></span></label>
                    <div class="twofa-actions"><button type="submit" form="admin-2fa-form" name="action" value="twofa_require" class="btn-outline">Save for all staff</button><small class="muted">Uses the current password above.</small></div>
                </div>
                <?php endif; ?>
            </div>
            </section>

            <section class="settings-card" id="appearance" aria-labelledby="appearance-title">
                <header class="settings-card-head"><span class="settings-card-icon"><?php echo $icon('sliders'); ?></span><div><h3 id="appearance-title">Appearance</h3><p>How the admin portal looks for you.</p></div></header>
                <fieldset class="settings-options settings-theme-options">
                    <legend class="visually-hidden">Theme</legend>
                    <label class="settings-option settings-theme"><input type="radio" name="ui_theme" value="light" <?php echo ($profile['ui_theme'] ?? 'light') === 'light' ? 'checked' : ''; ?>><span class="settings-theme-preview is-light" aria-hidden="true"><i></i><i></i><i></i></span><span><strong>Light</strong><small>Bright and neutral</small></span></label>
                    <label class="settings-option settings-theme"><input type="radio" name="ui_theme" value="dark" <?php echo ($profile['ui_theme'] ?? 'light') === 'dark' ? 'checked' : ''; ?>><span class="settings-theme-preview is-dark" aria-hidden="true"><i></i><i></i><i></i></span><span><strong>Dark</strong><small>Easier on the eyes at night</small></span></label>
                </fieldset>
            </section>
        </div>
    </div>

    <div class="settings-savebar<?php echo $error ? ' is-error' : ($ok ? ' is-ok' : ''); ?>" data-save-bar>
        <span class="settings-save-status" role="status" aria-live="polite" data-save-status><?php echo e($error ?: ($ok ?: 'All changes saved')); ?></span>
        <button type="button" class="btn-outline" data-discard hidden>Discard</button>
        <button type="submit" data-save-button disabled>Save changes</button>
    </div>
</form>
</div>
<!-- Two-step sign-in buttons in the card above submit through this form (separate from the profile form). -->
<?php if (staff_user_role_allowed(staff_role()) && staff_user_account($conn, $adminId)): ?>
<section class="card"><h3>Personal campus profile</h3><p>If this staff login was linked to a different person's campus account, create a separate profile. Their account, RFID card and history will be kept.</p>
<form method="post" data-native><input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="separate_user_profile"><button type="submit" class="btn btn-outline">Create separate campus profile</button></form></section>
<?php endif; ?>
<form id="admin-2fa-form" method="post" action="settings.php" data-native hidden><input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"></form>
<dialog class="logout-dialog" id="staff-forgot-dialog" aria-labelledby="staff-forgot-title">
    <div class="logout-dialog-body">
        <span class="logout-dialog-icon" aria-hidden="true"><?php echo $icon('lock'); ?></span>
        <h2 id="staff-forgot-title">Forgot your password?</h2>
        <p>For security, staff passwords aren't reset by email. Ask another administrator to open <strong>Roles &amp; access</strong>, find your account and choose <strong>Reset password</strong>. They'll give you a temporary password, and you'll pick a new one when you sign in.</p>
        <p class="logout-dialog-note">If you're the only administrator, the server owner can reset it with the setup script (scripts/bootstrap_admin.php --reset).</p>
        <div class="logout-dialog-actions"><button type="button" class="btn-outline" data-dialog-close>Got it</button></div>
    </div>
</dialog>
<dialog class="image-crop-dialog" id="profile-image-crop" aria-labelledby="image-crop-title"><div class="image-crop-content"><div><p class="kicker">Photo adjustment</p><h2 id="image-crop-title">Position your photo</h2><p class="muted">Drag the image to choose what appears in the frame.</p></div><div class="image-crop-frame" data-crop-frame><img alt="Image crop preview" draggable="false"></div><label class="image-crop-zoom">Zoom <input type="range" min="1" max="3" step="0.01" value="1" data-crop-zoom data-no-dirty></label><div class="dialog-actions"><button type="button" class="btn btn-outline" data-crop-cancel>Cancel</button><button type="button" data-crop-apply>Use this crop</button></div></div></dialog>
<script src="../assets/js/settings-page.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/settings-page.js'); ?>"></script>
<script src="../assets/js/profile-crop.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/profile-crop.js'); ?>"></script>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
