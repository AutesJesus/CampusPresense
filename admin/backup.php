<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/backup.php';
require_admin();
require_permission('backup.manage');

$adminId = (int) current_admin()['id'];
$adminUsername = (string) current_admin()['username'];
$action = $_POST['action'] ?? '';

// Roll call (CSV): everyone on campus now, by name. Only from the unlocked Advanced database settings.
if (($_GET['export'] ?? '') === 'rollcall' && data_reset_unlocked($adminId)) {
    $rollBuildings = occupancy_buildings($conn);
    $seeNeeds = accessibility_staff_can_see();
    $snapshot = occupancy_snapshot($conn, $rollBuildings, null, $seeNeeds);
    $names = array_column($rollBuildings, 'name', 'id');
    admin_audit_log($conn, 'occupancy_roll_call_exported', 'campus_building', null, ['people' => $snapshot['total'], 'with_assistance' => $seeNeeds]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="on-campus-roll-call-' . date('Y-m-d-Hi') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fputcsv($out, array_merge(['Name', 'Username', 'Student / employee number', 'Role', 'Department / course', 'Sex', 'Where', 'Last scan', 'Reader'], $seeNeeds ? ['Needs assistance'] : []));
    foreach ($snapshot['people'] as $person) {
        fputcsv($out, array_merge([$person['name'], $person['username'], $person['idNumber'], $person['role'], $person['department'], $person['sex'] ? SEX_OPTIONS[$person['sex']] : 'Not given',
            $person['buildingId'] ? ($names[$person['buildingId']] ?? 'Building') : 'On the grounds', date('Y-m-d H:i', strtotime($person['seenAt'])), $person['reader']],
            $seeNeeds ? [$person['needs'] ? accessibility_summary(['needs' => $person['needs'], 'pwd' => $person['pwd'], 'other' => '']) : ''] : []));
    }
    fclose($out);
    exit;
}

/** Sends a file to the browser as a download and stops. */
function backup_send(string $contents, string $filename): void
{
    // Drop anything printed before the file (a stray notice would corrupt it).
    if (ob_get_level() > 0) ob_clean();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($contents));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $contents;
    exit;
}

/** The uploaded backup file's contents, or an error message. */
function backup_uploaded_file(): string
{
    $upload = $_FILES['backup_file'] ?? null;
    $code = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($code === UPLOAD_ERR_NO_FILE) throw new BackupError('Choose a backup file first.');
    if ($code === UPLOAD_ERR_INI_SIZE) throw new BackupError('That file is larger than this server accepts (' . ini_get('upload_max_filesize') . 'B). Ask the server administrator to raise the PHP upload limit.');
    if ($code === UPLOAD_ERR_FORM_SIZE || ($upload['size'] ?? 0) > BACKUP_MAX_BYTES) throw new BackupError('That file is larger than ' . backup_size_text(BACKUP_MAX_BYTES) . '.');
    if ($code !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name']) && PHP_SAPI !== 'cli') throw new BackupError('The file did not upload completely. Please try again.');
    return (string) file_get_contents($upload['tmp_name']);
}

$checkAccountPassword = static function (string $password) use ($conn, $adminId): bool {
    $stmt = $conn->prepare('SELECT password_hash FROM admins WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    $hash = $stmt->get_result()->fetch_assoc()['password_hash'] ?? '';
    $stmt->close();
    return $hash !== '' && password_verify($password, $hash);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Large backups are built and read in memory and take a while: lift PHP's per-request limits for this page.
    @ini_set('memory_limit', '-1');
    set_time_limit(0);
    ignore_user_abort(true);

    // ---------- create and download ----------
    if ($action === 'create') {
        $password = (string) ($_POST['backup_password'] ?? '');
        if (strlen($password) < BACKUP_MIN_PASSWORD || strlen($password) > 200) {
            flash('error', 'Choose a backup password of at least ' . BACKUP_MIN_PASSWORD . ' characters.');
            redirect('backup.php');
        }
        if (!hash_equals($password, (string) ($_POST['backup_password_confirm'] ?? ''))) {
            flash('error', 'The two backup passwords do not match.');
            redirect('backup.php');
        }
        $includeFiles = !empty($_POST['include_files']);
        $payload = backup_collect($conn, $includeFiles, $adminUsername);
        $file = backup_encrypt($payload, $password);
        $summary = backup_summary($payload);
        admin_audit_log($conn, 'backup_created', 'backup', null, ['users' => $summary['tables']['users'], 'scans' => $summary['tables']['rfid_scans'], 'photos' => $summary['files'], 'size' => backup_size_text(strlen($file))]);
        backup_send($file, 'campus-presense-backup-' . date('Y-m-d-Hi') . '.' . BACKUP_EXTENSION);
    }

    // ---------- check a file without restoring (JSON for the page script) ----------
    if ($action === 'inspect') {
        header('Content-Type: application/json');
        try {
            $payload = backup_decrypt(backup_uploaded_file(), (string) ($_POST['backup_password'] ?? ''));
            echo json_encode(['ok' => true, 'summary' => backup_summary($payload)]);
        } catch (BackupError $error) {
            echo json_encode(['ok' => false, 'error' => $error->getMessage()]);
        }
        exit;
    }

    // ---------- restore ----------
    if ($action === 'restore') {
        try {
            if (empty($_POST['confirm_replace'])) throw new BackupError('Tick the box to confirm that the current data will be replaced.');
            if (auth_attempt_limited($conn, 'restore', $adminUsername)) throw new BackupError('Too many failed attempts. Wait 15 minutes and try again.');
            if (!$checkAccountPassword((string) ($_POST['account_password'] ?? ''))) {
                record_auth_attempt($conn, 'restore', $adminUsername, false);
                throw new BackupError('Your account password is not correct.');
            }
            $backupPassword = (string) ($_POST['backup_password'] ?? '');
            $payload = backup_decrypt(backup_uploaded_file(), $backupPassword);
            $safetyCopy = backup_save_safety_copy($conn, $backupPassword, $adminUsername);
            $summary = backup_restore($conn, $payload);
        } catch (BackupError $error) {
            flash('error', $error->getMessage());
            redirect('backup.php');
        }

        // The restored data may not contain this administrator (or may give the id to someone else).
        $stmt = $conn->prepare('SELECT id FROM admins WHERE id = ? AND username = ? LIMIT 1');
        $stmt->bind_param('is', $adminId, $adminUsername);
        $stmt->execute();
        $stillHere = (bool) $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $details = ['backup_made' => $summary['created'], 'users' => $summary['tables']['users'], 'scans' => $summary['tables']['rfid_scans'], 'photos' => $summary['files'], 'safety_copy' => $safetyCopy];
        if (!$stillHere) {
            $_SESSION['admin']['id'] = null;
            admin_audit_log($conn, 'backup_restored', 'backup', null, $details + ['restored_by' => $adminUsername]);
            unset($_SESSION['admin']);
            flash('ok', 'The backup was restored. Your account is not in it, so sign in with an account from the backup.');
            redirect('login.php');
        }
        admin_audit_log($conn, 'backup_restored', 'backup', null, $details);
        flash('ok', sprintf('Backup restored: %s users, %s scans and %s photos. The data from before the restore was saved as a safety copy below.', number_format($summary['tables']['users']), number_format($summary['tables']['rfid_scans']), number_format($summary['files'])));
        redirect('backup.php');
    }

    // ---------- data reset: unlock with the account password first ----------
    if ($action === 'reset_unlock') {
        // Wrong passwords count toward the usual sign-in pause, so this can't be used to guess.
        $guard = auth_guard_status($conn, 'data_reset', $adminUsername);
        if ($guard['locked']) {
            flash('error', auth_lock_message($guard, 'data_reset'));
            redirect('backup.php#reset');
        }
        if (!$checkAccountPassword((string) ($_POST['password'] ?? ''))) {
            record_auth_attempt($conn, 'data_reset', $adminUsername, false);
            flash('error', auth_failure_message($conn, 'data_reset', $adminUsername, 'That password is not correct.'));
            redirect('backup.php#reset');
        }
        record_auth_attempt($conn, 'data_reset', $adminUsername, true);
        $_SESSION['data_reset_unlock'] = ['admin' => $adminId, 'until' => time() + DATA_RESET_UNLOCK_SECONDS];
        admin_audit_log($conn, 'system_reset_unlocked', 'admin', $adminId, []);
        redirect('backup.php#reset');
    }
    if ($action === 'reset_lock') {
        unset($_SESSION['data_reset_unlock']);
        redirect('backup.php#reset');
    }
    // ---------- experimental: Text (SMS) in Campus Alerts (locked area only) ----------
    if ($action === 'sms_experimental') {
        if (!data_reset_unlocked($adminId)) {
            flash('error', 'Advanced database settings closed after ' . (DATA_RESET_UNLOCK_SECONDS / 60) . ' minutes. Enter your password again to change this.');
            redirect('backup.php#reset');
        }
        $on = ($_POST['enabled'] ?? '') === '1';
        if ($on !== sms_experimental_on($conn)) {
            system_settings_save($conn, ['alerts.sms_experimental' => $on ? '1' : '0'], $adminId);
            admin_audit_log($conn, 'sms_experimental_changed', 'system', null, ['sms_in_campus_alerts' => $on ? 'shown' : 'hidden']);
        }
        flash('ok', $on ? 'Text (SMS) is now shown in Campus Alerts (experimental).' : 'Text (SMS) is now hidden in Campus Alerts.');
        redirect('backup.php#adv-sms');
    }
    if ($action === 'reset') {
        if (!data_reset_unlocked($adminId)) {
            flash('error', 'Reset data closed after ' . (DATA_RESET_UNLOCK_SECONDS / 60) . ' minutes. Enter your password again to continue.');
            redirect('backup.php#reset');
        }
        $groups = data_reset_expand(array_map('strval', (array) ($_POST['groups'] ?? [])));
        $password = (string) ($_POST['password'] ?? '');
        if (!$groups) {
            flash('error', 'Choose at least one kind of data to reset.');
            redirect('backup.php#reset');
        }
        if (strtoupper(trim((string) ($_POST['confirm_text'] ?? ''))) !== DATA_RESET_PHRASE) {
            flash('error', 'Type ' . DATA_RESET_PHRASE . ' in the box to confirm the reset.');
            redirect('backup.php#reset');
        }
        $guard = auth_guard_status($conn, 'data_reset', $adminUsername);
        if ($guard['locked'] || !$checkAccountPassword($password)) {
            if (!$guard['locked']) record_auth_attempt($conn, 'data_reset', $adminUsername, false);
            flash('error', $guard['locked'] ? auth_lock_message($guard, 'data_reset') : auth_failure_message($conn, 'data_reset', $adminUsername, 'That password is not correct, so nothing was reset.'));
            redirect('backup.php#reset');
        }
        try {
            // A safety copy of everything comes first, encrypted with this admin's password.
            $safetyCopy = backup_save_safety_copy($conn, $password, $adminUsername, 'reset');
            $removed = data_reset_run($conn, $groups);
        } catch (Throwable $error) {
            error_log('Data reset failed: ' . $error->getMessage());
            flash('error', $error instanceof BackupError ? $error->getMessage() : 'The reset could not be finished, so nothing was changed. Try again, or check the server log.');
            redirect('backup.php#reset');
        }
        $labels = array_map(static fn($key) => DATA_RESET_GROUPS[$key]['label'], $groups);
        admin_audit_log($conn, 'system_data_reset', 'admin', $adminId, ['reset' => implode(', ', $labels), 'rows_removed' => array_sum($removed), 'safety_copy' => $safetyCopy]);
        flash('ok', 'Reset finished: ' . implode(', ', $labels) . ' (' . number_format(array_sum($removed)) . ' records removed). A safety copy was saved below, protected with your account password.');
        redirect('backup.php#reset');
    }

    // ---------- email service: which of the two mailers sends email ----------
    if ($action === 'mail_provider') {
        $picked = (string) ($_POST['mail_provider'] ?? '');
        $mailers = campus_mail_providers();
        if (!isset($mailers[$picked])) {
            flash('error', 'Choose an email service.');
        } elseif (!$mailers[$picked]['ready']) {
            flash('error', $mailers[$picked]['label'] . ' is not set up in the server\'s private config yet, so it can\'t be used.');
        } else {
            $before = campus_mail_provider();
            system_settings_save($conn, ['mail.provider' => $picked], $adminId);
            admin_audit_log($conn, 'mail_provider_changed', 'system', null, ['from' => $mailers[$before]['label'] ?? $before, 'to' => $mailers[$picked]['label']]);
            flash('ok', 'Email now goes out through ' . $mailers[$picked]['label'] . '. Send a test email from Campus Alerts to check it.');
        }
        redirect('backup.php#email-service');
    }

    // ---------- the Android app offered on download.php ----------
    if ($action === 'app_upload' || $action === 'app_remove') {
        $kind = isset(MOBILE_APPS[$_POST['app_kind'] ?? '']) ? (string) $_POST['app_kind'] : 'android';
        $label = MOBILE_APPS[$kind]['label'];
        $anchor = $kind === 'windows' ? '#windows-app' : '#mobile-app';
        if ($action === 'app_remove') {
            $old = mobile_app_release($kind);
            mobile_app_remove($kind);
            if ($old) admin_audit_log($conn, $kind === 'windows' ? 'windows_app_removed' : 'mobile_app_removed', 'system', null, ['version' => $old['version']]);
            flash('ok', "The {$label} was taken off its download page. The website keeps working as before.");
            redirect('backup.php' . $anchor);
        }
        $upload = $_FILES['app_file'] ?? [];
        $tmp = (string) ($upload['tmp_name'] ?? '');
        try {
            if ($tmp !== '' && !is_uploaded_file($tmp)) throw new RuntimeException('The upload did not finish. Try again.');
            $release = mobile_app_save($tmp, (string) ($upload['name'] ?? ''), (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE), (string) ($_POST['app_version'] ?? ''), (string) ($_POST['app_notes'] ?? ''), $adminUsername, $kind);
            admin_audit_log($conn, $kind === 'windows' ? 'windows_app_uploaded' : 'mobile_app_uploaded', 'system', null, ['version' => $release['version'], 'size' => mobile_app_size_text($release['size']), 'sha256' => $release['sha256']]);
            flash('ok', "{$label} version {$release['version']} is now on its download page and the sign-in pages.");
        } catch (RuntimeException $error) {
            flash('error', $error->getMessage());
        }
        redirect('backup.php' . $anchor);
    }

    // ---------- download a safety copy ----------
    if ($action === 'download_copy') {
        $name = (string) ($_POST['name'] ?? '');
        $copy = current(array_filter(backup_safety_copies(), static fn($c) => hash_equals($c['name'], $name)));
        if (!$copy) {
            flash('error', 'That safety copy no longer exists.');
            redirect('backup.php');
        }
        admin_audit_log($conn, 'backup_copy_downloaded', 'backup', null, ['file' => $copy['name']]);
        backup_send((string) file_get_contents(backup_safety_dir() . '/' . $copy['name']), $copy['name']);
    }
    redirect('backup.php');
}

$error = flash('error');
$ok = flash('ok');
$current = [];
foreach (BACKUP_TABLES as $table) $current[$table] = (int) $conn->query("SELECT COUNT(*) AS c FROM `{$table}`")->fetch_assoc()['c'];
$photoCount = count(glob(backup_root() . '/uploads/profile/*') ?: []);
$safetyCopies = backup_safety_copies();
$resetUnlocked = data_reset_unlocked($adminId);
$resetUntil = (int) ($_SESSION['data_reset_unlock']['until'] ?? 0);
$resetCounts = $resetUnlocked ? data_reset_counts($conn) : [];
$adminCount = (int) $conn->query('SELECT COUNT(*) AS n FROM admins')->fetch_assoc()['n'];
$databaseBytes = (int) ($conn->query('SELECT COALESCE(SUM(data_length + index_length), 0) AS bytes FROM information_schema.tables WHERE table_schema = DATABASE()')->fetch_assoc()['bytes'] ?? 0);
$latestReset = $conn->query("SELECT a.created_at, ad.username FROM admin_audit_logs a LEFT JOIN admins ad ON ad.id = a.admin_id WHERE a.action = 'system_data_reset' ORDER BY a.id DESC LIMIT 1")->fetch_assoc();
$lastBackup = $conn->query("SELECT a.created_at, ad.username, ad.first_name, ad.last_name FROM admin_audit_logs a LEFT JOIN admins ad ON ad.id = a.admin_id WHERE a.action = 'backup_created' ORDER BY a.created_at DESC, a.id DESC LIMIT 1")->fetch_assoc();
$tableLabels = [
    'users' => 'Users', 'rfid_scans' => 'Scans', 'admins' => 'Administrators', 'security_reports' => 'Security reports', 'user_notifications' => 'User notifications',
    'support_tickets' => 'Concerns', 'support_ticket_replies' => 'Concern replies', 'campus_announcements' => 'Campus alerts', 'campus_map_markers' => 'Safety places', 'campus_hazard_zones' => 'Danger areas', 'campus_emergency_presets' => 'Emergency setups', 'emergency_hotlines' => 'Emergency hotlines', 'role_permissions' => 'Role permissions', 'campus_buildings' => 'Buildings',
    'campus_geofences' => 'Campus map', 'campus_emergency_state' => 'Emergency status', 'admin_audit_logs' => 'Audit events', 'admin_notification_dismissals' => 'Dismissed alerts',
];

$activeNav = 'backup';
$pageTitle = 'Advanced Settings | Campus Presence';
$pageHeading = 'Advanced settings';
require __DIR__ . '/../includes/admin_layout_start.php';
$svg = static fn(string $path): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $path . '</svg>';
$icons = [
    'download' => '<path d="M12 3v12m0 0-4.5-4.5M12 15l4.5-4.5M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/>',
    'upload' => '<path d="M12 21V9m0 0-4.5 4.5M12 9l4.5 4.5M4 7V5a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v2"/>',
    'lock' => '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3M12 15v2"/>',
    'history' => '<path d="M3 12a9 9 0 1 0 2.6-6.4L3 8"/><path d="M3 3v5h5m4-1v5l3 2"/>',
    'file' => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5Z"/><path d="M14 3v5h5"/>',
    'trash' => '<path d="M4 7h16M10 11v6m4-6v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
    'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
    'shield' => '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/>',
];
?>
<div class="dashboard-head">
    <div><h2>Advanced settings</h2><p class="page-subtitle">Email service, the Android and Windows apps, encrypted backups and restore, and database tools</p></div>
</div>
<?php $creditsFlash = ($_GET['credits'] ?? '') === 'open'; // credits messages show in their popup ?>
<?php if ($error && !$creditsFlash): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($ok && !$creditsFlash): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>

<?php $mailers = campus_mail_providers(); $activeMailer = campus_mail_provider(); ?>
<section class="settings-card mail-service" id="email-service" aria-labelledby="mail-service-title">
    <header class="settings-card-head"><span class="settings-card-icon"><?php echo $svg($icons['mail']); ?></span><div><h3 id="mail-service-title">Email service</h3><p>Sign-up and sign-in codes, password resets and email alerts go out through one service. Pick which one.</p></div></header>
    <form method="post" action="backup.php" class="mail-service-form" data-native>
        <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="mail_provider">
        <div class="mail-service-options" role="radiogroup" aria-label="Email service">
            <?php foreach ($mailers as $key => $mailer): ?>
            <label class="mail-service-option<?php echo $mailer['ready'] ? '' : ' is-off'; ?>">
                <input type="radio" name="mail_provider" value="<?php echo e($key); ?>" <?php echo $key === $activeMailer ? 'checked' : ''; ?> <?php echo $mailer['ready'] ? '' : 'disabled'; ?>>
                <span class="mail-service-body">
                    <span class="mail-service-top"><strong>Mailer <?php echo (int) $mailer['number']; ?> · <?php echo e($mailer['label']); ?></strong><?php if ($key === $activeMailer): ?><span class="mail-service-chip is-on">In use</span><?php elseif (!$mailer['ready']): ?><span class="mail-service-chip">Not set up</span><?php endif; ?></span>
                    <small><?php echo $mailer['ready'] ? 'From ' . e(campus_mask_email($mailer['from'])) . ' · ' . e($mailer['host']) : 'Add its settings to the server\'s private config (' . ($key === 'ses' ? 'CAMPUSPRESENSE_SES_…' : 'CAMPUSPRESENSE_SMTP_…') . ') to use it.'; ?></small>
                </span>
            </label>
            <?php endforeach; ?>
        </div>
        <div class="mail-service-actions"><button type="submit" class="btn-outline btn-sm">Use selected service</button><small class="muted">Only one service sends at a time. Then send a test email from Campus Alerts.</small></div>
    </form>
</section>

<?php
$appLimit = mobile_app_upload_limit();
$appCards = [
    'android' => ['id' => 'mobile-app', 'title' => 'Android app', 'icon' => '<rect x="6" y="2.5" width="12" height="19" rx="2.5"/><path d="M10.5 18.5h3"/>', 'page' => '../download.php', 'file' => 'APK file', 'accept' => '.apk,application/vnd.android.package-archive',
        'intro' => 'Upload the signed APK to offer it on the public %s and the sign-in pages. Web users also see a "Get the app" bar; iPhone users are not offered it.',
        'hint' => 'Use a release build signed with the same key every time (Android refuses updates signed differently).', 'notes' => 'e.g. Faster start-up and a clearer campus map.'],
    'windows' => ['id' => 'windows-app', 'title' => 'Windows staff app', 'icon' => '<rect x="3" y="4" width="18" height="13" rx="2"/><path d="M8 21h8M12 17v4"/>', 'page' => '../download_windows.php', 'file' => '.exe file', 'accept' => '.exe',
        'intro' => 'Upload "Campus Presence Staff Setup.exe" or "...Portable.exe" (the same program) to offer both on the %s and the sign-in pages. Staff using the console in a Windows browser see a "Get the Windows app" bar.',
        'hint' => 'One upload serves both downloads: the installer and the portable copy are the same file under different names.', 'notes' => 'e.g. Opens the offline scanner faster.'],
];
foreach ($appCards as $kind => $card): $appRelease = mobile_app_release($kind); ?>
<section class="settings-card mobile-app-card" id="<?php echo $card['id']; ?>" aria-labelledby="<?php echo $card['id']; ?>-title">
    <header class="settings-card-head"><span class="settings-card-icon"><?php echo $svg($card['icon']); ?></span><div><h3 id="<?php echo $card['id']; ?>-title"><?php echo e($card['title']); ?></h3><p><?php echo sprintf(e($card['intro']), '<a href="' . $card['page'] . '" target="_blank" rel="noopener">download page</a>'); ?></p></div></header>
    <?php if ($appRelease): ?>
    <div class="mobile-app-current">
        <span class="mobile-app-chip">On offer</span>
        <strong><?php echo $appRelease['version'] !== '' ? 'Version ' . e($appRelease['version']) : 'Unnamed version'; ?></strong>
        <small><?php echo e(implode(' · ', array_filter([mobile_app_size_text($appRelease['size']), $appRelease['uploaded_at'] !== '' ? 'uploaded ' . date('M j, Y g:i A', strtotime($appRelease['uploaded_at'])) : '', $appRelease['uploaded_by'] !== '' ? 'by ' . $appRelease['uploaded_by'] : '']))); ?></small>
        <code title="SHA-256 fingerprint, shown on the download page"><?php echo e($appRelease['sha256']); ?></code>
        <form method="post" action="backup.php" data-native onsubmit="return confirm('Take the <?php echo e($card['title']); ?> off its download page? People who installed it keep it.');">
            <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="app_remove">
            <input type="hidden" name="app_kind" value="<?php echo $kind; ?>">
            <button type="submit" class="btn-outline btn-sm">Remove from download page</button>
        </form>
    </div>
    <?php else: ?>
    <p class="mobile-app-empty">Nothing uploaded yet, so its download page says it's coming and no download button is shown anywhere.</p>
    <?php endif; ?>
    <form method="post" action="backup.php" enctype="multipart/form-data" class="mobile-app-form" data-native>
        <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="app_upload">
        <input type="hidden" name="app_kind" value="<?php echo $kind; ?>">
        <div class="mobile-app-fields">
            <label><?php echo e($card['file']); ?><input type="file" name="app_file" accept="<?php echo e($card['accept']); ?>" required></label>
            <label>Version<input type="text" name="app_version" maxlength="20" required placeholder="e.g. 1.0.3" value="<?php echo e($appRelease['version'] ?? ''); ?>"></label>
        </div>
        <label><span>What's new <span class="settings-optional">optional, shown on the download page</span></span><textarea name="app_notes" rows="2" maxlength="<?php echo MOBILE_APP_NOTES_MAX; ?>" placeholder="<?php echo e($card['notes']); ?>"></textarea></label>
        <div class="mail-service-actions"><button type="submit" class="btn btn-sm"><?php echo $appRelease ? 'Upload new version' : 'Upload app'; ?></button><small class="muted"><?php echo e($card['hint']); ?> This server accepts up to <?php echo e(mobile_app_size_text($appLimit)); ?>.</small></div>
    </form>
</section>
<?php endforeach;
// Who has the phone app: installs that registered for push alerts (user_push_tokens). Names are censored.
$appUsers = run_query($conn, "SELECT u.first_name, u.last_name, u.account_role, u.presence_linked_at, MIN(t.created_at) AS since,
        MAX(COALESCE(t.last_seen, t.created_at)) AS last_seen, TIMESTAMPDIFF(SECOND, MAX(COALESCE(t.last_seen, t.created_at)), NOW()) AS seen_ago, COUNT(*) AS phones
    FROM user_push_tokens t JOIN users u ON u.id = t.user_id WHERE u.deleted_at IS NULL GROUP BY u.id ORDER BY last_seen DESC")->fetch_all(MYSQLI_ASSOC);
$appUsersWeek = count(array_filter($appUsers, static fn($row) => (int) $row['seen_ago'] < 7 * 86400));
$appUsersCounted = count(array_filter($appUsers, static fn($row) => $row['presence_linked_at'] !== null));
$accountsTotal = (int) $conn->query('SELECT COUNT(*) FROM users WHERE deleted_at IS NULL')->fetch_row()[0]; ?>
<section class="settings-card app-users-card" id="app-users" aria-labelledby="app-users-title">
    <header class="settings-card-head"><span class="settings-card-icon"><?php echo $svg('<rect x="7" y="2.5" width="10" height="19" rx="2.5"/><path d="M11 18.5h2"/><circle cx="12" cy="10" r="2.2"/><path d="M8.8 15a3.4 3.4 0 0 1 6.4 0"/>'); ?></span><div><h3 id="app-users-title">Who has the phone app</h3><p>People signed in to the Android app on a phone. Names are censored to keep them private.</p></div></header>
    <div class="credits-entry-row">
        <span class="credits-entry-stats"><strong><?php echo number_format(count($appUsers)); ?></strong> of <?php echo number_format($accountsTotal); ?> accounts · <strong><?php echo number_format($appUsersWeek); ?></strong> opened it this week · <strong><?php echo number_format($appUsersCounted); ?></strong> counted on campus</span>
        <button type="button" class="btn-outline btn-sm" data-app-users-open aria-haspopup="dialog"<?php echo $appUsers ? '' : ' disabled'; ?>>View list</button>
    </div>
</section>
<?php if ($appUsers): ?>
<dialog class="report-sheet app-users-sheet" id="app-users-dialog" aria-labelledby="app-users-dialog-title">
    <header class="report-sheet-head">
        <span class="occ-dialog-icon" aria-hidden="true"><?php echo $svg('<rect x="7" y="2.5" width="10" height="19" rx="2.5"/><path d="M11 18.5h2"/><circle cx="12" cy="10" r="2.2"/><path d="M8.8 15a3.4 3.4 0 0 1 6.4 0"/>'); ?></span>
        <div class="report-sheet-title"><h2 id="app-users-dialog-title">Who has the phone app</h2><p><?php echo number_format(count($appUsers)); ?> people, most recently opened first. Names are censored to keep them private.</p></div>
        <button type="button" class="user-manage-close" data-app-users-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
    </header>
    <div class="report-sheet-body">
        <div class="app-users-list">
            <table>
                <thead><tr><th>Person</th><th>Role</th><th>Has the app since</th><th>Last opened</th><th>Counted on campus</th></tr></thead>
                <tbody>
                <?php foreach ($appUsers as $row): ?>
                    <tr>
                        <td><strong class="occ-censored"><?php echo e(name_censored($row['first_name'] . ' ' . $row['last_name'])); ?></strong><?php echo (int) $row['phones'] > 1 ? ' <small class="muted">· ' . (int) $row['phones'] . ' phones</small>' : ''; ?></td>
                        <td><?php echo e(ucfirst((string) $row['account_role'])); ?></td>
                        <td><?php echo e(date('M j, Y', strtotime($row['since']))); ?></td>
                        <td><?php echo e(time_ago($row['last_seen'], (int) $row['seen_ago'])); ?></td>
                        <td><?php echo $row['presence_linked_at'] !== null ? '<span class="app-users-on">On</span>' : '<span class="muted">Off</span>'; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</dialog>
<script>
(() => {
    const dialog = document.getElementById('app-users-dialog');
    document.querySelector('[data-app-users-open]').addEventListener('click', () => dialog.showModal());
    dialog.querySelector('[data-app-users-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
})();
</script>
<?php endif; ?>

<?php if (admin_can('users.manage')): // Credits on the About page, edited in a popup (includes/credits.php)
    $creditsOpen = ($_GET['credits'] ?? '') === 'open';
    $creditTesters = credits_list($conn, 'tester', true);
    $creditSpecial = credits_list($conn, 'special', true); ?>
<section class="settings-card credits-entry" id="credits" aria-labelledby="credits-title">
    <header class="settings-card-head"><span class="settings-card-icon"><?php echo $svg('<path d="M12 20.5s-7.5-4.6-7.5-10.2A4.3 4.3 0 0 1 12 7.4a4.3 4.3 0 0 1 7.5 2.9c0 5.6-7.5 10.2-7.5 10.2Z"/>'); ?></span><div><h3 id="credits-title">Credits</h3><p>Who's thanked on the About page: Special thanks, and the names pilot testers chose in the phone app.</p></div></header>
    <div class="credits-entry-row">
        <span class="credits-entry-stats"><b><?php echo count($creditTesters); ?></b> pilot tester<?php echo count($creditTesters) === 1 ? '' : 's'; ?> · <b><?php echo count($creditSpecial); ?></b> special thanks<?php $hiddenCredits = count(array_filter(array_merge($creditTesters, $creditSpecial), static fn($c) => $c['is_hidden'])); echo $hiddenCredits ? ' · ' . $hiddenCredits . ' hidden' : ''; ?></span>
        <button type="button" class="btn-outline btn-sm" data-credits-open aria-haspopup="dialog">Manage credits</button>
    </div>
</section>
<dialog class="report-sheet credits-sheet" id="credits-dialog" aria-labelledby="credits-dialog-title"<?php echo $creditsOpen ? ' data-open-now' : ''; ?>>
    <header class="report-sheet-head">
        <span class="occ-dialog-icon" aria-hidden="true"><?php echo $svg('<path d="M12 20.5s-7.5-4.6-7.5-10.2A4.3 4.3 0 0 1 12 7.4a4.3 4.3 0 0 1 7.5 2.9c0 5.6-7.5 10.2-7.5 10.2Z"/>'); ?></span>
        <div class="report-sheet-title"><h2 id="credits-dialog-title">Credits</h2><p>Shown on the About page. Fix, hide or remove any name; changes are in the audit log.</p></div>
        <button type="button" class="user-manage-close" data-credits-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
    </header>
    <div class="report-sheet-body credits-sheet-body">
        <?php if ($creditsOpen && $error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
        <?php if ($creditsOpen && $ok): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>
        <?php echo credits_admin_panel($conn); ?>
    </div>
</dialog>
<script>
(() => {
    const dialog = document.getElementById('credits-dialog');
    document.querySelector('[data-credits-open]').addEventListener('click', () => dialog.showModal());
    dialog.querySelector('[data-credits-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
    // Back from saving a change: open again, at the list that changed, and tidy the address.
    if (dialog.hasAttribute('data-open-now')) {
        dialog.showModal();
        const target = location.hash && dialog.querySelector(location.hash);
        if (target) target.scrollIntoView({ block: 'start' });
        history.replaceState(null, '', 'backup.php#credits');
    }
})();
</script>
<?php endif; ?>

<div class="backup-layout">
    <div class="backup-column">
    <section class="settings-card" aria-labelledby="backup-create-title">
        <header class="settings-card-head"><span class="settings-card-icon"><?php echo $svg($icons['download']); ?></span><div><h3 id="backup-create-title">Create a backup</h3><p>Downloads one file to this computer. It can only be opened with the password you choose here.</p></div></header>
        <ul class="backup-contents">
            <li><strong><?php echo number_format($current['users']); ?></strong><span>users</span></li>
            <li><strong><?php echo number_format($current['rfid_scans']); ?></strong><span>scans</span></li>
            <li><strong><?php echo number_format($current['security_reports']); ?></strong><span>reports</span></li>
            <li><strong><?php echo number_format($current['admin_audit_logs']); ?></strong><span>audit log</span></li>
            <li><strong><?php echo number_format($photoCount); ?></strong><span>photos</span></li>
        </ul>
        <form method="post" action="backup.php" class="backup-form" data-native data-backup-create>
            <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="create">
            <div class="settings-fields">
                <div><label for="backup_password">Backup password</label><input id="backup_password" name="backup_password" type="password" minlength="<?php echo BACKUP_MIN_PASSWORD; ?>" maxlength="200" required autocomplete="new-password" placeholder="At least <?php echo BACKUP_MIN_PASSWORD; ?> characters"></div>
                <div><label for="backup_password_confirm">Confirm password</label><input id="backup_password_confirm" name="backup_password_confirm" type="password" maxlength="200" required autocomplete="new-password" data-backup-confirm></div>
                <label class="backup-check settings-field-wide"><input type="checkbox" name="include_files" value="1" checked><span><strong>Include profile and cover photos</strong><small>Makes the file larger (about <?php echo e(backup_size_text(array_sum(array_map('filesize', glob(backup_root() . '/uploads/profile/*') ?: [])) * 4 / 3)); ?>)</small></span></label>
            </div>
            <p class="backup-warning"><?php echo $svg($icons['lock']); ?><span>Write the password down somewhere safe. <strong>It cannot be recovered</strong> — without it, the backup can't be restored by anyone.</span></p>
            <div class="backup-actions">
                <small class="muted"><?php if ($lastBackup): ?>Last backup <?php echo e(friendly_time($lastBackup['created_at'])); ?> by <?php echo e(trim(($lastBackup['first_name'] ?? '') . ' ' . ($lastBackup['last_name'] ?? '')) ?: ($lastBackup['username'] ?? 'a deleted admin')); ?><?php else: ?>No backup has been made yet<?php endif; ?></small>
                <button type="submit"><?php echo $svg($icons['download']); ?>Download backup</button>
            </div>
        </form>
    </section>
    <section class="settings-card backup-copies" aria-labelledby="backup-copies-title">
    <header class="settings-card-head"><span class="settings-card-icon"><?php echo $svg($icons['history']); ?></span><div><h3 id="backup-copies-title">Safety copies</h3><p>Saved automatically before each restore or data reset; the newest five are kept. To use one, restore it like a backup with the password used at the time.</p></div></header>
    <?php if (!$safetyCopies): ?>
        <p class="muted backup-empty">None yet.</p>
    <?php else: ?>
    <ul class="backup-copy-list">
        <?php foreach ($safetyCopies as $copy): ?>
        <li><?php echo $svg($icons['file']); ?><div><strong><?php echo e(friendly_time(date('Y-m-d H:i:s', $copy['time']))); ?></strong><small><?php echo e($copy['name']); ?> · <?php echo e(backup_size_text($copy['size'])); ?></small></div>
            <form method="post" action="backup.php" data-native><input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="download_copy"><input type="hidden" name="name" value="<?php echo e($copy['name']); ?>"><button type="submit" class="btn-outline btn-sm">Download</button></form>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</section>
    </div>

    <section class="settings-card backup-restore-card" aria-labelledby="backup-restore-title">
        <header class="settings-card-head"><span class="settings-card-icon"><?php echo $svg($icons['upload']); ?></span><div><h3 id="backup-restore-title">Restore from a backup</h3><p>Replaces <strong>all</strong> current users, scans, reports, map and audit data with the backup's.</p></div></header>
        <form method="post" action="backup.php" enctype="multipart/form-data" class="backup-form" data-native data-backup-restore>
            <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="restore">
            <label class="backup-drop" data-backup-drop>
                <input type="file" name="backup_file" accept=".<?php echo BACKUP_EXTENSION; ?>" required data-backup-file>
                <?php echo $svg($icons['file']); ?>
                <span data-backup-file-name><strong>Choose a backup file</strong><small>.<?php echo BACKUP_EXTENSION; ?> file, up to <?php echo e(backup_size_text(BACKUP_MAX_BYTES)); ?> · or drop it here</small></span>
            </label>
            <div class="settings-fields">
                <div class="settings-field-wide"><label for="restore_backup_password">Backup password</label><input id="restore_backup_password" name="backup_password" type="password" maxlength="200" required autocomplete="new-password" data-lpignore="true" placeholder="The password used when the backup was made"></div>
            </div>
            <div class="backup-actions backup-actions-start"><button type="button" class="btn-outline" data-backup-inspect>Check file</button><small class="muted">Opens the backup and shows what's inside without changing anything.</small></div>
            <div class="backup-check-result" data-backup-result hidden></div>

            <fieldset class="backup-confirm">
                <legend>Confirm the restore</legend>
                <div class="settings-fields">
                    <div class="settings-field-wide"><label for="account_password">Your account password</label><input id="account_password" name="account_password" type="password" maxlength="200" required autocomplete="current-password"></div>
                    <label class="backup-check settings-field-wide"><input type="checkbox" name="confirm_replace" value="1" required><span><strong>Replace the current data with this backup</strong><small>A safety copy of the current data is saved on this server first, protected with the same backup password.</small></span></label>
                </div>
                <div class="backup-actions"><button type="submit" class="btn-danger"><?php echo $svg($icons['upload']); ?>Restore backup</button></div>
            </fieldset>
        </form>
    </section>
</div>



<section class="settings-card adv-danger" id="reset" aria-labelledby="adv-reset-title">
    <header class="settings-card-head"><span class="settings-card-icon"><?php echo $svg($icons['lock']); ?></span><div><h3 id="adv-reset-title">Advanced database settings</h3><p>Database tools that can permanently remove data, such as resetting it to start the pilot fresh. Admins only, and your admin password is required to open them.</p></div></header>
    <?php if (!$resetUnlocked): ?>
        <div class="adv-unlock">
            <span class="adv-unlock-icon"><?php echo $svg($icons['lock']); ?></span>
            <div class="adv-unlock-copy"><h3>Enter your admin password</h3><p>Stays open for <?php echo DATA_RESET_UNLOCK_SECONDS / 60; ?> minutes on this browser once you confirm it's you.</p></div>
            <form method="post" action="backup.php#reset" class="adv-unlock-form" data-native>
                <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="reset_unlock">
                <label for="adv-password" class="visually-hidden">Admin password</label>
                <input id="adv-password" name="password" type="password" required autocomplete="current-password" placeholder="Admin password">
                <button type="submit">Open</button>
            </form>
        </div>
    <?php else: ?>
        <div class="adv-session" role="status">
            <?php echo $svg($icons['shield']); ?>
            <span>Advanced database settings are open until <strong><?php echo e(date('g:i A', $resetUntil)); ?></strong>. Everything done here is recorded in the audit log.</span>
            <a class="adv-secret" href="secret.php" aria-label="Map Studio" title="Map Studio"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l1.9 5.6L19.5 10l-5.6 1.9L12 17.5l-1.9-5.6L4.5 10l5.6-1.4z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/></svg></a><a class="adv-secret" href="checklist.php" aria-label="Test checklist" title="Test checklist: data gathering for testing (manual and from the database)"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4V3h6v1M9 11l1.8 1.8L15 9M9 16.5h6"/></svg></a><a class="adv-secret" href="overall.php" aria-label="Overall data" title="Overall data: everything the system has gathered, on one printable sheet"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="4" width="16" height="16" rx="2"/><path d="M4 9.5h16M4 15h16M10 4v16"/></svg></a>
            <form method="post" action="backup.php#reset" data-native><input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="reset_lock"><button type="submit" class="btn-outline btn-sm">Lock now</button></form>
        </div>
        <ul class="adv-stats">
            <li><strong><?php echo number_format($resetCounts['accounts']); ?></strong><span>student &amp; employee accounts</span></li>
            <li><strong><?php echo number_format($adminCount); ?></strong><span>admin &amp; staff accounts (kept)</span></li>
            <li><strong><?php echo e(backup_size_text($databaseBytes)); ?></strong><span>database size</span></li>
        </ul>
        <?php // Roll call: everyone on campus now, by name. Hidden until the eye button is pressed.
        $rollBuildings = occupancy_buildings($conn);
        $rollNames = array_column($rollBuildings, 'name', 'id');
        $rollPeople = occupancy_snapshot($conn, $rollBuildings)['people']; ?>
        <div class="adv-subhead adv-roll-head"><span><?php echo $svg('<path d="M9 5h10M9 12h10M9 19h10"/><circle cx="4.5" cy="5" r="1.5"/><circle cx="4.5" cy="12" r="1.5"/><circle cx="4.5" cy="19" r="1.5"/>'); ?></span><div><h4>Roll call <span class="tab-count"><?php echo count($rollPeople); ?></span></h4><p>Everyone on campus now, by name, and where they were last seen. Hidden to keep it private.</p></div>
            <div class="adv-roll-actions">
                <button type="button" class="adv-roll-eye" data-roll-toggle aria-expanded="false" aria-controls="adv-roll" aria-label="Show the roll call" title="Show the roll call"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                <a class="adv-roll-eye" href="backup.php?export=rollcall" data-native aria-label="Download the roll call (CSV)" title="Download the roll call (CSV)"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0-4.5-4.5M12 15l4.5-4.5M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/></svg></a>
            </div>
        </div>
        <div class="adv-roll" id="adv-roll" hidden>
            <?php if (!$rollPeople): ?>
            <p class="mobile-app-empty">Nobody is on campus right now.</p>
            <?php else: ?>
            <div class="app-users-list">
                <table>
                    <thead><tr><th>Person</th><th>Role</th><th>Where</th><th>Last seen</th></tr></thead>
                    <tbody>
                    <?php foreach ($rollPeople as $person): ?>
                        <tr>
                            <td><strong><?php echo e($person['name']); ?></strong><?php echo $person['idNumber'] !== '' ? ' <small class="muted">· ' . e($person['idNumber']) . '</small>' : ''; ?></td>
                            <td><?php echo e($person['role']); ?><?php echo $person['department'] !== '' ? ' <small class="muted">· ' . e($person['department']) . '</small>' : ''; ?></td>
                            <td><?php echo e($person['buildingId'] ? ($rollNames[$person['buildingId']] ?? 'Building') : 'On the grounds'); ?></td>
                            <td><?php echo e(date('g:i A', strtotime($person['seenAt']))); ?> <small class="muted">· <?php echo e($person['reader']); ?></small></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
        <script>(() => { const toggle = document.querySelector('[data-roll-toggle]'), list = document.getElementById('adv-roll'); if (!toggle || !list) return;
            toggle.addEventListener('click', () => { const open = list.hidden; list.hidden = !open; toggle.setAttribute('aria-expanded', String(open)); toggle.classList.toggle('is-on', open);
                const label = open ? 'Hide the roll call' : 'Show the roll call'; toggle.setAttribute('aria-label', label); toggle.title = label; }); })();</script>
        <?php $smsExperimental = sms_experimental_on($conn); ?>
        <div class="adv-subhead" id="adv-sms"><span><?php echo $svg('<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12Z"/><path d="M8.5 12h.01M12 12h.01M15.5 12h.01"/>'); ?></span><div><h4>Experimental: Text (SMS) <span class="tab-count"><?php echo $smsExperimental ? 'On' : 'Off'; ?></span></h4><p>When ticked, Campus Alerts shows Text (SMS) as a way to send alerts. When not ticked, SMS is hidden there and no texts are sent.</p></div></div>
        <form method="post" action="backup.php#adv-sms" class="adv-sms-form" data-native>
            <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="sms_experimental">
            <input type="hidden" name="enabled" value="0">
            <label class="adv-group">
                <input type="checkbox" name="enabled" value="1" <?php echo $smsExperimental ? 'checked' : ''; ?> onchange="this.form.requestSubmit()">
                <span class="adv-group-text"><strong>Show Text (SMS) in Campus Alerts</strong><small>Experimental. Texts also need an SMS gateway or Amazon SNS login in the server's private config.</small></span>
            </label>
            <noscript><button type="submit" class="btn-outline btn-sm">Save</button></noscript>
        </form>
        <?php if ($latestReset): ?><p class="adv-note">Last reset <?php echo e(friendly_time($latestReset['created_at'])); ?> by <?php echo e($latestReset['username'] ?? 'a deleted admin'); ?>.</p><?php endif; ?>
        <div class="adv-subhead"><span><?php echo $svg($icons['trash']); ?></span><div><h4>Reset data</h4><p>Permanently remove the kinds of data you tick. <strong>Admin and staff accounts are always kept</strong>, so you can still sign in afterwards.</p></div></div>
        <form method="post" action="backup.php#reset" class="adv-reset-form" data-native data-adv-reset>
            <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="reset">
            <div class="adv-reset-tools">
                <button type="button" class="btn-outline btn-sm" data-adv-select="all">Select everything</button>
                <button type="button" class="btn-outline btn-sm" data-adv-select="none">Clear</button>
                <span class="muted" data-adv-summary aria-live="polite">Nothing selected</span>
            </div>
            <div class="adv-groups">
                <?php foreach (DATA_RESET_GROUPS as $key => $group): ?>
                    <label class="adv-group">
                        <input type="checkbox" name="groups[]" value="<?php echo e($key); ?>" data-adv-group data-requires="<?php echo e(implode(' ', $group['requires'] ?? [])); ?>" data-count="<?php echo (int) $resetCounts[$key]; ?>">
                        <span class="adv-group-text"><strong><?php echo e($group['label']); ?></strong><small><?php echo e($group['hint']); ?></small><em data-adv-required hidden>Included because of student &amp; employee accounts</em></span>
                        <span class="adv-group-count"><?php echo number_format($resetCounts[$key]); ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <fieldset class="adv-confirm">
                <legend>Confirm the reset</legend>
                <p class="adv-note"><?php echo $svg($icons['shield']); ?><span>Before anything is removed, a <strong>safety copy of all data</strong> is saved in Safety copies above, encrypted with your account password. Restore it like any backup if this was a mistake.</span></p>
                <div class="settings-fields">
                    <div><label for="adv-reset-password">Admin password</label><input id="adv-reset-password" name="password" type="password" required autocomplete="current-password"></div>
                    <div><label for="adv-confirm-text">Type <strong><?php echo DATA_RESET_PHRASE; ?></strong> to confirm</label><input id="adv-confirm-text" name="confirm_text" type="text" required autocomplete="off" spellcheck="false" autocapitalize="characters" pattern="[Rr][Ee][Ss][Ee][Tt]" placeholder="<?php echo DATA_RESET_PHRASE; ?>"></div>
                </div>
                <div class="backup-actions"><button type="submit" class="btn-danger" data-adv-submit disabled><?php echo $svg($icons['trash']); ?>Reset selected data</button></div>
            </fieldset>
        </form>
    <?php endif; ?>
</section>

<script>
(() => {
    // Reset data: groups that others need (accounts need their scans) are ticked and locked while required.
    const form = document.querySelector('[data-adv-reset]');
    if (!form || form.dataset.ready) return;
    form.dataset.ready = '1';
    const boxes = [...form.querySelectorAll('[data-adv-group]')];
    const summary = form.querySelector('[data-adv-summary]');
    const submit = form.querySelector('[data-adv-submit]');
    const sync = () => {
        const required = new Set();
        boxes.forEach((box) => { if (box.checked && !box.dataset.forced) box.dataset.requires.split(' ').filter(Boolean).forEach((key) => required.add(key)); });
        boxes.forEach((box) => {
            const forced = required.has(box.value);
            if (forced) { if (!box.checked) box.dataset.forced = '1'; box.checked = true; }
            else if (box.dataset.forced) { box.checked = false; delete box.dataset.forced; }
            box.disabled = forced && !!box.dataset.forced;
            box.closest('.adv-group').querySelector('[data-adv-required]').hidden = !(forced && box.dataset.forced);
            box.closest('.adv-group').classList.toggle('is-checked', box.checked);
        });
        const chosen = boxes.filter((box) => box.checked);
        const records = chosen.reduce((sum, box) => sum + Number(box.dataset.count || 0), 0);
        summary.textContent = chosen.length ? `${chosen.length} selected · about ${records.toLocaleString()} records` : 'Nothing selected';
        submit.disabled = !chosen.length;
    };
    boxes.forEach((box) => box.addEventListener('change', () => { delete box.dataset.forced; sync(); }));
    form.querySelectorAll('[data-adv-select]').forEach((button) => button.addEventListener('click', () => {
        boxes.forEach((box) => { box.checked = button.dataset.advSelect === 'all'; delete box.dataset.forced; });
        sync();
    }));
    // Locked (disabled) boxes aren't sent, so send them as hidden copies.
    form.addEventListener('submit', (event) => {
        if (!confirm('Permanently reset the selected data? A safety copy is saved first.')) { event.preventDefault(); return; }
        boxes.filter((box) => box.disabled && box.checked).forEach((box) => {
            const copy = document.createElement('input');
            copy.type = 'hidden'; copy.name = 'groups[]'; copy.value = box.value;
            form.appendChild(copy);
        });
    });
    sync();
})();
</script>

<script>
(() => {
    const createForm = document.querySelector('[data-backup-create]');
    const restoreForm = document.querySelector('[data-backup-restore]');
    if (!createForm || !restoreForm) return;
    const labels = <?php echo json_encode($tableLabels); ?>;
    const now = <?php echo json_encode($current + ['files' => $photoCount]); ?>;

    // Passwords must match; the fields are cleared once the download starts so the password isn't left on screen.
    const confirm = createForm.querySelector('[data-backup-confirm]');
    const check = () => confirm.setCustomValidity(confirm.value && confirm.value !== createForm.backup_password.value ? 'The passwords do not match.' : '');
    createForm.addEventListener('input', check);
    createForm.addEventListener('submit', () => { if (createForm.checkValidity()) setTimeout(() => { createForm.backup_password.value = ''; confirm.value = ''; }, 300); });

    const fileInput = restoreForm.querySelector('[data-backup-file]');
    const fileName = restoreForm.querySelector('[data-backup-file-name]');
    const drop = restoreForm.querySelector('[data-backup-drop]');
    const result = restoreForm.querySelector('[data-backup-result]');
    const escapeHtml = (text) => String(text).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const sizeText = (bytes) => bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';
    const showFile = () => {
        const file = fileInput.files[0];
        drop.classList.toggle('has-file', !!file);
        fileName.innerHTML = file ? `<strong>${escapeHtml(file.name)}</strong><small>${sizeText(file.size)} · choose another</small>` : '<strong>Choose a backup file</strong><small>or drop it here</small>';
        result.hidden = true;
    };
    fileInput.addEventListener('change', showFile);
    ['dragenter', 'dragover'].forEach((type) => drop.addEventListener(type, (event) => { event.preventDefault(); drop.classList.add('is-over'); }));
    ['dragleave', 'drop'].forEach((type) => drop.addEventListener(type, () => drop.classList.remove('is-over')));
    drop.addEventListener('drop', (event) => { event.preventDefault(); if (event.dataTransfer.files.length) { fileInput.files = event.dataTransfer.files; showFile(); } });

    const inspect = restoreForm.querySelector('[data-backup-inspect]');
    inspect.addEventListener('click', async () => {
        if (!fileInput.files[0]) { fileInput.reportValidity(); return; }
        if (!restoreForm.backup_password.value) { restoreForm.backup_password.reportValidity(); return; }
        const data = new FormData();
        data.append('_csrf', restoreForm._csrf.value);
        data.append('action', 'inspect');
        data.append('backup_file', fileInput.files[0]);
        data.append('backup_password', restoreForm.backup_password.value);
        inspect.disabled = true;
        inspect.textContent = 'Checking…';
        try {
            const response = await fetch('backup.php', { method: 'POST', body: data, credentials: 'same-origin' });
            const reply = await response.json();
            result.hidden = false;
            if (!reply.ok) {
                result.className = 'backup-check-result is-error';
                result.innerHTML = `<strong>${escapeHtml(reply.error)}</strong>`;
                return;
            }
            const s = reply.summary;
            const made = s.created ? new Date(s.created).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' }) : 'an unknown date';
            const rows = Object.entries(labels).filter(([table]) => (s.tables[table] || 0) + (now[table] || 0) > 0)
                .map(([table, label]) => `<tr><th>${label}</th><td>${(s.tables[table] || 0).toLocaleString()}</td><td>${(now[table] || 0).toLocaleString()}</td></tr>`).join('');
            result.className = 'backup-check-result is-ok';
            result.innerHTML = `<strong>Password correct · backup made ${escapeHtml(made)}${s.createdBy ? ' by @' + escapeHtml(s.createdBy) : ''}</strong>
                <div class="backup-compare"><table><thead><tr><th></th><th>In backup</th><th>Now</th></tr></thead><tbody>${rows}
                <tr><th>Photos</th><td>${s.files.toLocaleString()}</td><td>${now.files.toLocaleString()}</td></tr></tbody></table></div>`;
        } catch (error) {
            result.hidden = false;
            result.className = 'backup-check-result is-error';
            result.innerHTML = '<strong>The file could not be checked. Reload the page and try again.</strong>';
        } finally {
            inspect.disabled = false;
            inspect.textContent = 'Check file';
        }
    });
    restoreForm.addEventListener('submit', (event) => {
        if (!restoreForm.checkValidity()) return;
        const button = restoreForm.querySelector('button[type="submit"]');
        button.disabled = true;
        button.lastChild.textContent = 'Restoring…';
    });
})();
</script>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
