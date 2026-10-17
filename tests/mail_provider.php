<?php
// Checks the two mailers: mailer 1 (SMTP) is used by default, an Admin can switch to mailer 2 (Amazon SES) on
// Advanced settings only when it is set up, and then email settings come from the chosen mailer only.
// Rolled-back transaction; command-line runs never send real email.
// Usage: php tests/mail_provider.php            (runs every scenario in its own process)
//        php tests/mail_provider.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['default_is_mailer_one', 'unconfigured_mailer_refused', 'switch_to_ses', 'ses_settings_used_after_switch', 'unknown_choice_refused', 'code_email_has_html'];
$scenario = $argv[1] ?? null;

if ($scenario === null) {
    $failed = 0;
    foreach ($scenarios as $name) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($name) . ' 2>&1', $output, $code);
        $line = trim(implode(' ', $output));
        $passed = $code === 0 && str_contains($line, 'PASS');
        if (!$passed) $failed++;
        fwrite(STDOUT, ($passed ? '  ok   ' : '  FAIL ') . $name . ($passed ? '' : ' — ' . substr($line, 0, 400)) . "\n");
    }
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} mailer check(s) failed.\n" : "All mailer checks passed.\n");
    exit($failed ? 1 : 0);
}

// Known mailer settings for these checks (whatever the real private config says).
foreach (['HOST' => 'smtp.gmail.com', 'PORT' => '587', 'USER' => 'zz-smtp-user', 'PASSWORD' => 'zz-smtp-pass', 'FROM_EMAIL' => 'zz-smtp@example.test'] as $k => $v) putenv("CAMPUSPRESENSE_SMTP_{$k}={$v}");
foreach (['SMTP_USER', 'SMTP_PASSWORD', 'SMTP_HOST', 'SMTP_PORT', 'FROM_EMAIL', 'FROM_NAME'] as $k) putenv("CAMPUSPRESENSE_SES_{$k}=");
if (in_array($scenario, ['switch_to_ses', 'ses_settings_used_after_switch'], true)) {
    foreach (['SMTP_USER' => 'zz-ses-user', 'SMTP_PASSWORD' => 'zz-ses-pass', 'FROM_EMAIL' => 'noreply@campus-presence.test'] as $k => $v) putenv("CAMPUSPRESENSE_SES_{$k}={$v}");
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$conn->query("DELETE FROM system_settings WHERE name = 'mail.provider'");
unset($GLOBALS['system_settings_cache']);
$prefix = 'zzmail' . bin2hex(random_bytes(3));

$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, $conn): void {
    while (ob_get_level() > 0) ob_end_clean();
    unset($GLOBALS['system_settings_cache']);
    try {
        [$passed, $message] = $testCheck();
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage() . ' line ' . $error->getLine()];
    }
    $conn->rollback();
    if (!$passed) $message .= ' | flash: ' . json_encode($_SESSION['flash'] ?? null);
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

$stmt = $conn->prepare("INSERT INTO admins (username, password_hash, must_change_password, role, is_active, email) VALUES (?, 'x', 0, 'admin', 1, ?)");
$username = "{$prefix}-admin";
$email = "{$prefix}@example.test";
$stmt->bind_param('ss', $username, $email);
$stmt->execute();
$_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => $username, 'role' => 'admin'];
$page = null;

switch ($scenario) {
    case 'default_is_mailer_one':
        $testCheck = static fn() => [campus_mail_provider() === 'smtp' && campus_mail_setting('USER') === 'zz-smtp-user' && !campus_mail_ready('ses'), 'with nothing chosen, mailer 1 (SMTP) sends; an empty mailer 2 is not ready'];
        break;
    case 'unconfigured_mailer_refused':
        $_POST = ['_csrf' => csrf_token(), 'action' => 'mail_provider', 'mail_provider' => 'ses'];
        $testCheck = static fn() => [campus_mail_provider() === 'smtp' && str_contains($_SESSION['flash']['error'] ?? '', 'not set up'), 'a mailer that is not set up can\'t be chosen'];
        $page = 'admin/backup.php';
        break;
    case 'switch_to_ses':
        $_POST = ['_csrf' => csrf_token(), 'action' => 'mail_provider', 'mail_provider' => 'ses'];
        $testCheck = static fn() => [campus_mail_provider() === 'ses' && str_contains($_SESSION['flash']['ok'] ?? '', 'Amazon SES')
            && (int) $conn->query("SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'mail_provider_changed'")->fetch_row()[0] >= 1, 'an Admin can switch to a set-up mailer 2, and it is logged'];
        $page = 'admin/backup.php';
        break;
    case 'ses_settings_used_after_switch':
        system_settings_save($conn, ['mail.provider' => 'ses'], (int) $_SESSION['admin']['id']);
        campus_send_email('someone@example.test', 'Hello', 'Test.');
        $testCheck = static fn() => [campus_mail_setting('USER') === 'zz-ses-user' && campus_mail_setting('FROM_EMAIL') === 'noreply@campus-presence.test'
            && str_contains(campus_mail_setting('HOST'), 'amazonaws.com') && count($GLOBALS['campus_mail_outbox'] ?? []) === 1,
            'after switching, only mailer 2\'s settings are used (SES host by default), and mail still goes out'];
        break;
    case 'code_email_has_html':
        $GLOBALS['campus_mail_outbox'] = [];
        $stmt = $conn->prepare("INSERT INTO users (username, password_hash, first_name, last_name, middle_name, email, phone, department_course) VALUES (?, 'x', 'Zz', 'Mail', 'T', ?, '09170000000', 'BS Testing')");
        $u = "{$prefix}u"; $m = "{$prefix}u@example.test";
        $stmt->bind_param('ss', $u, $m);
        $stmt->execute();
        campus_email_code($conn, (int) $conn->insert_id, $m, 'login', 'Your sign-in code', 'A sign-in was started.');
        $testCheck = static function (): array {
            $mail = $GLOBALS['campus_mail_outbox'][0] ?? [];
            $code = preg_match('/code is (\d{6})/', $mail['body'] ?? '', $x) ? $x[1] : '';
            return [$code !== '' && str_contains($mail['html'] ?? '', implode('&nbsp;', str_split($code))) && str_contains($mail['html'], 'icon-192.png'),
                'a code email has a plain-text part with the code and a branded HTML part (logo, the same code in a box)'];
        };
        break;
    case 'unknown_choice_refused':
        $_POST = ['_csrf' => csrf_token(), 'action' => 'mail_provider', 'mail_provider' => 'carrier-pigeon'];
        $testCheck = static fn() => [campus_mail_provider() === 'smtp' && !empty($_SESSION['flash']['error']), 'an unknown choice is refused'];
        $page = 'admin/backup.php';
        break;
}
if ($page !== null) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    ob_start();
    require __DIR__ . '/../' . $page;
}
