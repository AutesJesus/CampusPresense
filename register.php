<?php
require_once __DIR__ . '/includes/init.php';

if (current_user()) {
    redirect('user/dashboard.php');
}

$error = flash('error');
$old = $_SESSION['old'] ?? [];
unset($_SESSION['old']);
// Lockdown (Advanced settings): administrators can close new sign-ups.
$registrationClosed = lockdown_on($conn, 'lockdown.registration');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $registrationClosed) {
    flash('error', 'New sign-ups are closed right now. Please try again later.');
    redirect('register.php');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $firstName = trim($_POST['first_name'] ?? '');
    $lastName = trim($_POST['last_name'] ?? '');
    $noMiddleName = isset($_POST['no_middle_name']);
    $middleName = $noMiddleName ? '' : trim($_POST['middle_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $department = trim($_POST['department_course'] ?? '');
    $requestedRole = $_POST['requested_role'] ?? 'student';
    $yearLevelInput = $_POST['year_level'] ?? '';
    $rfidSupportedInput = $_POST['rfid_supported'] ?? '';
    $rfidNumber = trim($_POST['rfid_number'] ?? '');
    $idNumber = id_number_normalize((string) ($_POST['id_number'] ?? ''));
    $acceptedTerms = ($_POST['accept_terms'] ?? '') === '1';
    $accessibility = accessibility_parse($_POST, true);

    [$humanOk, $humanMessage] = captcha_verify('register');
    $_SESSION['old'] = [
        'username' => $username,
        'first_name' => $firstName,
        'last_name' => $lastName,
        'middle_name' => $middleName,
        'email' => $email,
        'phone' => $phone,
        'department_course' => $department,
        'requested_role' => $requestedRole,
        'year_level' => $yearLevelInput,
        'rfid_supported' => $rfidSupportedInput,
        'rfid_number' => $rfidNumber,
        'id_number' => $idNumber,
        'no_middle_name' => $noMiddleName,
        'accept_terms' => $acceptedTerms,
        'accessibility' => $accessibility,
    ];
    if (!$humanOk) {
        flash('error', $humanMessage);
        redirect('register.php');
    }
    if (!$acceptedTerms) {
        flash('error', 'Please read and accept the Terms and Conditions and the Privacy Notice to create an account.');
        redirect('register.php');
    }

    if ($username === '' || $password === '' || $firstName === '' || $lastName === '' || $email === '' || $department === '') { // the phone number is optional
        flash('error', 'Please complete all required fields.');
        redirect('register.php');
    }
    if ($accessibility['error'] !== null) {
        flash('error', $accessibility['error']);
        redirect('register.php');
    }
    if (!in_array($requestedRole, ['student', 'employee'], true)) {
        flash('error', 'Choose a valid account type.');
        redirect('register.php');
    }
    if (!program_value_ok($conn, $department, $requestedRole)) {
        flash('error', $requestedRole === 'student' ? 'Choose your program from the list.' : 'Choose your department from the list.');
        redirect('register.php');
    }
    if ($requestedRole === 'student' && !in_array($yearLevelInput, ['1', '2', '3', '4', '5'], true)) {
        flash('error', 'Choose your current year level.');
        redirect('register.php');
    }
    $yearLevel = $requestedRole === 'student' ? (int) $yearLevelInput : 0;
    // Students must give their student number; for employees the employee number is optional.
    if ($requestedRole === 'student' && $idNumber === '') {
        flash('error', 'Enter your student number.');
        redirect('register.php');
    }
    if ($idNumber !== '' && !id_number_valid($idNumber)) {
        flash('error', id_number_label($requestedRole) . ' should be 4–30 letters, numbers or dashes, as printed on your school ID.');
        redirect('register.php');
    }
    if ($idNumber !== '' && ($idNumberProblem = id_number_conflict($conn, $idNumber))) {
        flash('error', str_replace('That ID number', 'That ' . strtolower(id_number_label($requestedRole)), $idNumberProblem));
        redirect('register.php');
    }
    if (!in_array($rfidSupportedInput, ['0', '1'], true)) {
        flash('error', 'Choose whether your campus ID supports RFID, or skip RFID setup for now.');
        redirect('register.php');
    }
    $rfidSupported = (int) $rfidSupportedInput;
    if (!$rfidSupported) {
        $rfidNumber = '';
    } elseif ($rfidNumber === '') {
        flash('error', 'Enter your RFID number, or skip RFID setup for now.');
        redirect('register.php');
    }
    if (strlen($rfidNumber) > 64) {
        flash('error', 'RFID number must be 64 characters or fewer.');
        redirect('register.php');
    }

    if (!$noMiddleName && $middleName === '') {
        flash('error', 'Enter a middle name or check that you do not have one.');
        redirect('register.php');
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash('error', 'Enter a valid email address.');
        redirect('register.php');
    }

    if (strlen($password) < 8 || strlen($password) > 72) {
        flash('error', 'Password must be between 8 and 72 characters.');
        redirect('register.php');
    }

    // A registered contact address is reserved even before verification. Never infer account identity from it.
    $emailCheck = $conn->prepare('SELECT 1 FROM users WHERE email = ? UNION ALL SELECT 1 FROM admins WHERE email = ? LIMIT 1');
    $emailCheck->bind_param('ss', $email, $email);
    $emailCheck->execute();
    $emailTaken = (bool) $emailCheck->get_result()->fetch_row();
    $emailCheck->close();
    if ($emailTaken) {
        flash('error', 'That email is already registered. Sign in or use a different email address.');
        redirect('register.php');
    }

    $check = $conn->prepare('SELECT id FROM users WHERE username = ? OR id_number = ? LIMIT 1');
    $check->bind_param('ss', $username, $username);
    $check->execute();
    $check->store_result();
    if ($check->num_rows > 0) {
        $check->close();
        flash('error', 'That username is already registered or used as an ID number.');
        redirect('register.php');
    }
    $check->close();

    if ($rfidNumber !== '') {
        $rfidCheck = $conn->prepare('SELECT id FROM users WHERE rfid_number = ? LIMIT 1');
        $rfidCheck->bind_param('s', $rfidNumber);
        $rfidCheck->execute();
        $rfidCheck->store_result();
        if ($rfidCheck->num_rows > 0) {
            $rfidCheck->close();
            flash('error', RFID_CLAIMED_MESSAGE);
            redirect('register.php');
        }
        $rfidCheck->close();
        $retiredCard = $conn->prepare("SELECT card_disabled FROM security_reports WHERE rfid_number = ? AND report_type = 'lost_id' ORDER BY created_at DESC, id DESC LIMIT 1");
        $retiredCard->bind_param('s', $rfidNumber);
        $retiredCard->execute();
        $cardStatus = $retiredCard->get_result()->fetch_assoc();
        $retiredCard->close();
        if ($cardStatus && !empty($cardStatus['card_disabled'])) {
            flash('error', 'That RFID number is blocked because it was reported missing. Use your profile to resolve the card status.');
            redirect('register.php');
        }
    }

    // Profile photo (optional): saved only once everything else checks out. Guards see it when the card is tapped.
    try {
        $profilePicture = save_profile_image_upload('profile_picture') ?? '';
    } catch (RuntimeException $photoError) {
        flash('error', $photoError->getMessage() . ' Your photo was not added; choose it again, or add it later in your profile.');
        redirect('register.php');
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $hasMiddle = $noMiddleName ? 0 : 1;
    $middleValue = $noMiddleName ? '' : $middleName;

    $roleStatus = $requestedRole === 'student' ? 'approved' : 'pending';
    $insert = $conn->prepare("
        INSERT INTO users (username, id_number, password_hash, first_name, last_name, middle_name, has_middle_name, email, phone, department_course, year_level, rfid_supported, rfid_number, account_role, requested_role, role_request_status, terms_accepted_at, terms_version, profile_picture)
        VALUES (?, NULLIF(?, ''), ?, ?, ?, ?, ?, ?, ?, ?, NULLIF(?, 0), ?, NULLIF(?, ''), 'student', ?, ?, NOW(), ?, NULLIF(?, ''))
    ");
    $termsVersion = LEGAL_VERSION;
    $insert->bind_param(
        'ssssssisssiisssss',
        $username,
        $idNumber,
        $hash,
        $firstName,
        $lastName,
        $middleValue,
        $hasMiddle,
        $email,
        $phone,
        $department,
        $yearLevel,
        $rfidSupported,
        $rfidNumber,
        $requestedRole,
        $roleStatus,
        $termsVersion,
        $profilePicture
    );
    if (!rfid_claim_execute($insert)) {
        flash('error', RFID_CLAIMED_MESSAGE);
        redirect('register.php');
    }
    $newUserId = (int) $conn->insert_id;
    $insert->close();
    // No card typed in, but staff added this person as a temporary user with the same school ID: that card is theirs now.
    $linkedCard = $rfidNumber === '' ? temporary_card_claim_at_signup($conn, $newUserId) : null;
    temporary_cards_settle($conn); // A card that had a temporary user: its taps move to this account.
    accessibility_save($conn, $newUserId, $accessibility);
    unset($_SESSION['old']);
    // On their first portal page (on the web), offer the Android app or the web version (app_choice_dialog()).
    $_SESSION['app_choice_for'] = $newUserId;

    $accountNote = $roleStatus === 'pending' ? 'Registration successful. Your requested role is pending administrator approval.' : 'Registration successful. Your student account is ready.';
    // No code at sign-up: people sign in right away, and the portal asks them to verify their email
    // (a bar at the top of every page) until they do.
    if ($linkedCard !== null) $accountNote .= ' Your school ID card was already registered at the gate, so it is now linked to your account.';
    flash('ok', $accountNote . ' You can now sign in.');
    redirect('login.php');
}
?>
<?php
require_once __DIR__ . '/includes/auth_layout.php';
auth_page_start('Create an account', ['wide' => true]);
$oldRole = ($old['requested_role'] ?? 'student') === 'employee' ? 'employee' : 'student';
$oldRfid = in_array($old['rfid_supported'] ?? '', ['0', '1'], true) ? $old['rfid_supported'] : '';
?>
<header class="auth-head">
    <h2>Create your account</h2>
    <p>It takes about two minutes. Fields marked optional can be added later in your profile.</p>
</header>
<?php auth_alerts($error); ?>
<?php if ($registrationClosed): ?>
<div class="auth-note"><?php echo auth_icon('lock'); ?><p><strong>New sign-ups are closed right now.</strong> The campus administrators have paused registration. Please try again later, or contact the campus office if you need an account.</p></div>
<p class="auth-switch">Already have an account? <a href="login.php">Sign in</a></p>
<?php else: ?>
<form class="auth-form auth-register" method="post" action="register.php" id="register-form" enctype="multipart/form-data">
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">

    <fieldset class="auth-step">
        <legend><span>1</span>Account</legend>
        <div class="auth-field">
            <label for="username">Username</label>
            <div class="auth-input"><?php echo auth_icon('user'); ?><input id="username" name="username" type="text" maxlength="50" autocomplete="username" autocapitalize="none" spellcheck="false" required value="<?php echo e($old['username'] ?? ''); ?>" placeholder="e.g. jdelacruz"></div>
            <small class="auth-hint">You'll use this to sign in.</small>
        </div>
        <div class="auth-grid">
            <div class="auth-field">
                <label for="password">Password</label>
                <div class="auth-input"><?php echo auth_icon('lock'); ?><input id="password" name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required placeholder="At least 8 characters"></div>
            </div>
            <div class="auth-field">
                <label for="confirm_password">Confirm password</label>
                <div class="auth-input"><?php echo auth_icon('lock'); ?><input id="confirm_password" type="password" maxlength="72" autocomplete="new-password" required placeholder="Type it again"></div>
            </div>
        </div>
        <div class="settings-password-feedback auth-password-feedback">
            <div class="settings-meter" id="password-meter" data-level="0" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
            <small id="password-hint" aria-live="polite">Use 8 or more characters. A short sentence works well.</small>
            <small class="settings-match" id="password-match" aria-live="polite"></small>
        </div>
    </fieldset>

    <fieldset class="auth-step">
        <legend><span>2</span>About you</legend>
        <div class="auth-photo" data-photo-picker>
            <div class="auth-photo-avatar">
                <label class="auth-photo-preview" for="profile_picture" data-photo-preview data-crop-preview="profile_picture" title="Add a profile photo"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg></label>
                <label class="auth-photo-badge" for="profile_picture" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg></label>
            </div>
            <div class="auth-photo-copy">
                <strong>Profile photo <span class="settings-optional">optional</span></strong>
                <small data-photo-note>Guards see it when you tap your ID, so use an ID-style photo.</small>
                <ul class="auth-photo-tips" aria-label="A good photo">
                    <li><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>Face clearly visible</li>
                    <li><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>Plain background</li>
                    <li><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>No filters</li>
                </ul>
                <div class="auth-photo-actions">
                    <label class="btn-outline btn-sm auth-photo-choose" for="profile_picture"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg><span data-photo-choose-text>Add a photo</span></label>
                    <button type="button" class="btn-outline btn-sm" data-photo-remove hidden>Remove</button>
                </div>
            </div>
            <input class="profile-crop-input" id="profile_picture" name="profile_picture" type="file" accept="image/jpeg,image/png,image/webp" data-crop-kind="avatar" data-photo-input>
        </div>
        <div class="auth-grid">
            <div class="auth-field"><label for="first_name">First name</label><input id="first_name" name="first_name" type="text" autocomplete="given-name" required value="<?php echo e($old['first_name'] ?? ''); ?>"></div>
            <div class="auth-field"><label for="last_name">Last name</label><input id="last_name" name="last_name" type="text" autocomplete="family-name" required value="<?php echo e($old['last_name'] ?? ''); ?>"></div>
        </div>
        <div class="auth-field">
            <label for="middle_name">Middle name</label>
            <input id="middle_name" name="middle_name" type="text" autocomplete="additional-name" value="<?php echo e($old['middle_name'] ?? ''); ?>">
            <label class="settings-check" for="no_middle_name"><input id="no_middle_name" name="no_middle_name" type="checkbox" <?php echo !empty($old['no_middle_name']) ? 'checked' : ''; ?>> I don't have a middle name</label>
        </div>
        <div class="auth-grid">
            <div class="auth-field">
                <label for="email">Email</label>
                <div class="auth-input"><?php echo auth_icon('mail'); ?><input id="email" name="email" type="email" autocomplete="email" required value="<?php echo e($old['email'] ?? ''); ?>" placeholder="yourname@evsu.edu.ph" data-evsu-email></div>
                <small class="auth-hint">Recommended: your EVSU email (<b>@evsu.edu.ph</b>) instead of a personal one.</small>
                <small class="auth-hint evsu-note" data-evsu-note hidden>That looks like a personal email. It works, but your EVSU email is recommended so you're recognized as part of the campus.</small>
                <script>(() => { const input = document.querySelector('[data-evsu-email]'), note = document.querySelector('[data-evsu-note]'); if (!input || !note) return; const check = () => { const value = input.value.trim().toLowerCase(); note.hidden = !/@[^@\s]+\.[^@\s]+$/.test(value) || /@([a-z0-9-]+\.)*evsu\.edu\.ph$/.test(value); }; input.addEventListener('input', check); check(); })();</script>
            </div>
            <div class="auth-field">
                <label for="phone">Phone number <em class="auth-optional">optional</em></label>
                <div class="auth-input"><?php echo auth_icon('phone'); ?><input id="phone" name="phone" type="tel" autocomplete="tel" value="<?php echo e($old['phone'] ?? ''); ?>" placeholder="09XX XXX XXXX"></div>
            </div>
        </div>
        <?php echo accessibility_fields($old['accessibility'] ?? ['sex' => null, 'needs' => [], 'pwd' => [], 'other' => ''], '', true); ?>
    </fieldset>

    <fieldset class="auth-step">
        <legend><span>3</span>Campus role</legend>
        <div class="settings-options">
            <label class="settings-option"><input type="radio" name="requested_role" value="student" <?php echo $oldRole === 'student' ? 'checked' : ''; ?>><span><strong>Student</strong><small>Ready right away</small></span></label>
            <label class="settings-option"><input type="radio" name="requested_role" value="employee" <?php echo $oldRole === 'employee' ? 'checked' : ''; ?>><span><strong>Employee</strong><small>Needs administrator approval</small></span></label>
        </div>
        <p class="auth-hint" id="employee-note" <?php echo $oldRole === 'employee' ? '' : 'hidden'; ?>>Until an administrator approves it, your account works as a student account.</p>
        <div class="auth-grid auth-grid-year">
            <div class="auth-field" id="student-year-field" <?php echo $oldRole === 'student' ? '' : 'hidden'; ?>>
                <label for="year_level">Year level</label>
                <select id="year_level" name="year_level">
                    <option value="" disabled <?php echo !in_array($old['year_level'] ?? '', ['1', '2', '3', '4', '5'], true) ? 'selected' : ''; ?>>Choose your year</option>
                    <?php foreach ([1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th', 5 => '5th'] as $year => $label): ?><option value="<?php echo $year; ?>" <?php echo ($old['year_level'] ?? '') === (string) $year ? 'selected' : ''; ?>><?php echo $label; ?> year</option><?php endforeach; ?>
                </select>
            </div>
            <div class="auth-field">
                <label for="department_course" id="department-label"><?php echo $oldRole === 'student' ? 'Program' : 'Department'; ?></label>
                <select id="department_course" name="department_course" required data-program-select><?php echo program_options($conn, (string) ($old['department_course'] ?? '')); ?></select>
            </div>
        </div>
        <div class="auth-field">
            <label for="id_number"><span id="id-number-label"><?php echo $oldRole === 'student' ? 'Student number' : 'Employee number'; ?></span> <em class="auth-optional" id="id-number-optional" <?php echo $oldRole === 'student' ? 'hidden' : ''; ?>>optional</em></label>
            <div class="auth-input"><?php echo auth_icon('card'); ?><input id="id_number" name="id_number" type="text" maxlength="30" autocomplete="off" autocapitalize="characters" spellcheck="false" class="settings-mono" <?php echo $oldRole === 'student' ? 'required' : ''; ?> value="<?php echo e($old['id_number'] ?? ''); ?>" placeholder="As printed on your school ID, e.g. 2023-12345"></div>
            <small class="auth-hint">You can also sign in with it instead of your username.</small>
        </div>
    </fieldset>

    <fieldset class="auth-step">
        <legend><span>4</span>Campus ID <em>optional</em></legend>
        <p class="auth-hint">The newest EVSU IDs have a built-in RFID chip that you tap at the campus gates.</p>
        <div class="settings-options">
            <label class="settings-option"><input type="radio" name="rfid_supported" value="1" required <?php echo $oldRfid === '1' ? 'checked' : ''; ?>><span><strong>Add my card now</strong><small>I'm using the newest EVSU ID with built-in RFID</small></span></label>
            <label class="settings-option"><input type="radio" name="rfid_supported" value="0" <?php echo $oldRfid === '0' ? 'checked' : ''; ?>><span><strong>Later</strong><small>My ID doesn't support RFID yet, or I'll add it in my profile</small></span></label>
        </div>
        <div class="auth-field" id="register-rfid-field" <?php echo $oldRfid === '1' ? '' : 'hidden'; ?>>
            <label for="rfid_number">RFID card number</label>
            <div class="auth-input"><?php echo auth_icon('card'); ?><input id="rfid_number" name="rfid_number" type="text" maxlength="64" autocomplete="off" spellcheck="false" class="settings-mono" value="<?php echo e($old['rfid_number'] ?? ''); ?>" placeholder="Your RFID number"></div>
        </div>
    </fieldset>

    <div class="auth-terms">
        <p class="auth-terms-summary">In short: your gate taps are recorded for attendance and campus safety, your location on the safety map stays on your device, and we only email or text you about your account and campus alerts.</p>
        <label class="auth-terms-check" for="accept_terms">
            <input id="accept_terms" name="accept_terms" type="checkbox" value="1" required <?php echo !empty($old['accept_terms']) ? 'checked' : ''; ?>>
            <span>I have read and agree to the <a href="terms.php" target="_blank" rel="noopener" data-info-open="terms">Terms and Conditions</a> and the <a href="privacy.php" target="_blank" rel="noopener" data-info-open="privacy">Privacy Notice</a>, and I consent to the processing of my personal data as described there.</span>
        </label>
    </div>
    <?php echo captcha_fields('register'); ?>
<button type="submit" class="auth-submit">Create account <?php echo auth_icon('arrow'); ?></button>
</form>
<p class="auth-switch">Already have an account? <a href="login.php">Sign in</a></p>
<script>
(() => {
    const $ = (id) => document.getElementById(id);
    // Middle name
    const noMiddle = $('no_middle_name'), middle = $('middle_name');
    const syncMiddle = () => { middle.disabled = noMiddle.checked; middle.required = !noMiddle.checked; if (noMiddle.checked) middle.value = ''; };
    noMiddle.addEventListener('change', syncMiddle); syncMiddle();
    // Role: students choose a year level; employees need approval
    const syncRole = () => {
        const student = document.querySelector('input[name="requested_role"]:checked')?.value !== 'employee';
        $('student-year-field').hidden = !student;
        $('year_level').disabled = !student;
        $('year_level').required = student;
        $('employee-note').hidden = student;
        $('id-number-label').textContent = student ? 'Student number' : 'Employee number';
        $('id-number-optional').hidden = student;
        $('id_number').required = student;
        // Students pick a program, employees their department; the other kind of option is hidden.
        const program = $('department_course');
        $('department-label').textContent = student ? 'Program' : 'Department';
        program.querySelectorAll('[data-role]').forEach((item) => {
            const show = item.dataset.role === (student ? 'student' : 'employee');
            item.hidden = !show;
            item.disabled = !show;
        });
        if (program.selectedOptions[0]?.disabled) program.value = '';
        program.querySelector('option[value=""]').textContent = student ? 'Choose your program' : 'Choose your department';
    };
    document.querySelectorAll('input[name="requested_role"]').forEach((input) => input.addEventListener('change', syncRole)); syncRole();
    // RFID now or later
    const syncRfid = () => {
        const now = document.querySelector('input[name="rfid_supported"]:checked')?.value === '1';
        $('register-rfid-field').hidden = !now;
        $('rfid_number').disabled = !now;
        $('rfid_number').required = now;
    };
    document.querySelectorAll('input[name="rfid_supported"]').forEach((input) => input.addEventListener('change', syncRfid)); syncRfid();
    // Password strength and confirmation
    const password = $('password'), confirm = $('confirm_password');
    const strength = (value) => {
        if (!value) return 0;
        if (value.length < 8) return 1;
        let score = 1;
        if (value.length >= 12) score++;
        if (/[a-z]/.test(value) && /[A-Z]/.test(value)) score++;
        if (/\d/.test(value) && /[^A-Za-z0-9]/.test(value)) score++;
        return Math.min(4, score);
    };
    const syncPassword = () => {
        const level = strength(password.value);
        $('password-meter').dataset.level = String(level);
        $('password-hint').textContent = ['Use 8 or more characters. A short sentence works well.', 'Too short: use at least 8 characters.', 'Fair: add capitals, numbers or symbols.', 'Good password.', 'Strong password.'][level];
        const match = $('password-match');
        if (!confirm.value) { match.textContent = ''; match.dataset.state = ''; confirm.setCustomValidity(''); return; }
        const same = confirm.value === password.value;
        match.textContent = same ? 'Passwords match' : "Passwords don't match";
        match.dataset.state = same ? 'ok' : 'error';
        confirm.setCustomValidity(same ? '' : 'The passwords do not match.');
    };
    password.addEventListener('input', syncPassword); confirm.addEventListener('input', syncPassword);
    // Profile photo: "Add a photo" shows the photo guide, then the adjuster (drag and zoom), the same as Profile
    // (assets/js/profile-crop.js). The adjusted picture lands in the round preview; Remove or Cancel puts it back.
    const photoInput = document.querySelector('[data-photo-input]'), photoPreview = document.querySelector('[data-photo-preview]');
    const photoNote = document.querySelector('[data-photo-note]'), photoRemove = document.querySelector('[data-photo-remove]'), photoText = document.querySelector('[data-photo-choose-text]');
    const photoDefault = photoPreview.innerHTML, noteDefault = photoNote.textContent;
    const resetPhoto = (message) => {
        photoInput.value = '';
        photoPreview.innerHTML = photoDefault;
        photoPreview.classList.remove('has-photo');
        photoRemove.hidden = true;
        photoText.textContent = 'Add a photo';
        photoNote.textContent = message || noteDefault;
        photoNote.classList.toggle('is-error', !!message);
    };
    photoInput.addEventListener('change', () => {
        const file = photoInput.files[0];
        if (!file) { resetPhoto(); return; }
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) { resetPhoto('Choose a JPG, PNG or WebP image.'); return; }
        if (file.name !== 'avatar-photo.png') return; // the picture as chosen: the adjuster opens and hands back the framed one
        photoPreview.classList.add('has-photo');
        photoRemove.hidden = false;
        photoText.textContent = 'Change photo';
        photoNote.textContent = 'Looks good. You can change it later in your profile.';
        photoNote.classList.remove('is-error');
    });
    photoInput.addEventListener('photo-crop-cancel', () => resetPhoto());
    photoRemove.addEventListener('click', () => resetPhoto());
    // Show the first problem clearly instead of only the browser bubble.
    $('register-form').addEventListener('submit', (event) => {
        syncPassword();
        if (!event.target.checkValidity()) { event.preventDefault(); event.target.reportValidity(); }
    });
})();
</script>
<?php echo profile_photo_dialogs(); // the photo guide and the adjuster, the same as Profile ?>
<script src="assets/js/profile-crop.js?v=<?php echo (int) filemtime(__DIR__ . '/assets/js/profile-crop.js'); ?>"></script>
<?php endif; ?>
<?php auth_page_end(); ?>
