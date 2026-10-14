<?php
require_once __DIR__ . '/includes/init.php';
require_admin();

$smtpUsernameConfigured = trim((string) (getenv('CAMPUSPRESENSE_SES_SMTP_USER') ?: '')) !== '';
$smtpPasswordConfigured = trim((string) (getenv('CAMPUSPRESENSE_SES_SMTP_PASSWORD') ?: '')) !== '';
$senderEmailConfigured = filter_var(getenv('CAMPUSPRESENSE_SES_FROM_EMAIL') ?: '', FILTER_VALIDATE_EMAIL) !== false;
$mailerReady = $smtpUsernameConfigured && $smtpPasswordConfigured && $senderEmailConfigured;
$privateConfigStatus = $GLOBALS['campus_private_config_status'] ?? [];
$message = '';
$messageType = 'info';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $recipientInput = $_POST['recipient'] ?? '';
    $recipient = is_string($recipientInput) ? trim($recipientInput) : '';

    if (!$mailerReady) {
        $message = 'Mailer is not configured. Check the private SES settings and restart Apache.';
        $messageType = 'error';
    } elseif (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        $message = 'Enter a valid email address for the test message.';
        $messageType = 'error';
    } else {
        $sent = campus_send_email(
            $recipient,
            'Campus Presence mailer test',
            "This is a test email from Campus Presence.\n\nIf you received it, the SES mailer is working."
        );
        if ($sent) {
            $message = 'Test email sent. Check the recipient inbox and spam folder.';
        } else {
            $failure = $GLOBALS['campus_mail_last_error'] ?? [];
            $stage = (string) ($failure['stage'] ?? 'unknown');
            $code = (int) ($failure['code'] ?? 0);
            if ($code === 535) {
                $message = 'SES rejected SMTP authentication (535). The SMTP credentials must be correct and generated in the same region as the SES endpoint.';
            } elseif (in_array($code, [553, 554], true) || in_array($stage, ['sender acceptance', 'recipient acceptance'], true)) {
                $message = 'SES rejected the sender or recipient. Verify the sender identity in Sydney; if SES is still in its sandbox, verify the recipient address too.';
            } elseif ($stage === 'connection' || $stage === 'TLS handshake' || $code === 0) {
                $message = 'The server could not establish a secure connection to SES. Check outbound port 587 and the Apache/PHP error log.';
            } else {
                $message = 'SES rejected the request during ' . $stage . ' (SMTP ' . $code . '). Check the sender identity, recipient verification, and SES account status.';
            }
        }
        $messageType = $sent ? 'success' : 'error';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mailer Test | Campus Presence</title>
    <style>
        :root { color-scheme: light; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; color: #172033; background: #f3f6fb; }
        body { margin: 0; padding: 32px 16px; }
        main { max-width: 620px; margin: 0 auto; padding: 28px; background: #fff; border: 1px solid #dce3ee; border-radius: 16px; box-shadow: 0 12px 32px #15233a12; }
        h1 { margin: 0 0 8px; font-size: 1.6rem; }
        p { line-height: 1.5; }
        .muted { color: #596579; }
        .status { margin: 20px 0; padding: 12px 14px; border-radius: 10px; background: #fff4d6; color: #704d00; }
        .status.ready { background: #e8f7ee; color: #17633a; }
        .notice { margin: 16px 0; padding: 12px 14px; border-radius: 10px; background: #edf2f8; }
        .notice.success { background: #e8f7ee; color: #17633a; }
        .notice.error { background: #ffeded; color: #8b2020; }
        label { display: block; margin: 20px 0 7px; font-weight: 650; }
        input { box-sizing: border-box; width: 100%; padding: 12px; border: 1px solid #bbc6d6; border-radius: 8px; font: inherit; }
        button { margin-top: 14px; padding: 11px 18px; border: 0; border-radius: 8px; background: #1769aa; color: #fff; font: inherit; font-weight: 650; cursor: pointer; }
        button:disabled { background: #8b98a8; cursor: not-allowed; }
        a { color: #1769aa; }
    </style>
</head>
<body>
<main>
    <h1>Mailer test</h1>
    <p class="muted">Send one test email through the site's configured Amazon SES mailer. This page is available only to signed-in administrators.</p>

    <div class="status <?php echo $mailerReady ? 'ready' : ''; ?>" role="status">
        Mailer configuration: <strong><?php echo $mailerReady ? 'Ready' : 'Incomplete'; ?></strong>
    </div>

    <ul>
        <li>SMTP username: <strong><?php echo $smtpUsernameConfigured ? 'Configured' : 'Missing'; ?></strong></li>
        <li>SMTP password: <strong><?php echo $smtpPasswordConfigured ? 'Configured' : 'Missing'; ?></strong></li>
        <li>Valid sender email: <strong><?php echo $senderEmailConfigured ? 'Configured' : 'Missing'; ?></strong></li>
    </ul>

    <details>
        <summary>Private config diagnostics</summary>
        <ul>
            <li>Path visible to PHP: <strong><?php echo !empty($privateConfigStatus['path_detected']) ? 'Yes' : 'No'; ?></strong></li>
            <li>File exists: <strong><?php echo !empty($privateConfigStatus['file_exists']) ? 'Yes' : 'No'; ?></strong></li>
            <li>File readable: <strong><?php echo !empty($privateConfigStatus['file_readable']) ? 'Yes' : 'No'; ?></strong></li>
            <li>File returns settings array: <strong><?php echo !empty($privateConfigStatus['returned_array']) ? 'Yes' : 'No'; ?></strong></li>
            <li>Expected setting names are present: <strong><?php echo !empty($privateConfigStatus['expected_keys_present']) ? 'Yes' : 'No'; ?></strong></li>
        </ul>
    </details>

    <?php if ($message !== ''): ?>
        <div class="notice <?php echo e($messageType); ?>" role="status"><?php echo e($message); ?></div>
    <?php endif; ?>

    <form method="post" action="test_mailer.php">
        <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
        <label for="recipient">Test recipient email</label>
        <input id="recipient" name="recipient" type="email" maxlength="254" autocomplete="email" required placeholder="you@example.com" <?php echo !$mailerReady ? 'disabled' : ''; ?>>
        <button type="submit" <?php echo !$mailerReady ? 'disabled' : ''; ?>>Send test email</button>
    </form>

    <p class="muted">In the SES sandbox, the recipient may need to be verified.</p>
    <p><a href="admin/dashboard.php">Back to admin dashboard</a></p>
</main>
</body>
</html>
