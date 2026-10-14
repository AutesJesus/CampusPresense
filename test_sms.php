<?php
require_once __DIR__ . '/includes/init.php';
require_admin();

$awsAccessConfigured = trim((string) (getenv('AWS_ACCESS_KEY_ID') ?: '')) !== '';
$awsSecretConfigured = trim((string) (getenv('AWS_SECRET_ACCESS_KEY') ?: '')) !== '';
$curlAvailable = function_exists('curl_init');
$region = getenv('CAMPUSPRESENSE_AWS_REGION') ?: 'ap-southeast-1';
$smsReady = campus_sms_ready();
$message = '';
$messageType = 'info';
$phone = '';
$smsText = 'Campus Presence SNS test message.';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $phoneInput = $_POST['phone'] ?? '';
    $messageInput = $_POST['message'] ?? '';
    $phone = is_string($phoneInput) ? trim($phoneInput) : '';
    $smsText = is_string($messageInput) ? trim($messageInput) : '';

    if (!$smsReady) {
        $message = 'SNS is not configured. Add the AWS API credentials to the private config file and restart Apache.';
        $messageType = 'error';
    } elseif (!preg_match('/^\+[1-9][0-9]{7,14}$/', $phone)) {
        $message = 'Enter the phone number in international E.164 format, such as +639XXXXXXXXX.';
        $messageType = 'error';
    } elseif ($smsText === '' || !mb_check_encoding($smsText, 'UTF-8') || mb_strlen($smsText, 'UTF-8') > 1600) {
        $message = 'Enter a message from 1 to 1,600 characters.';
        $messageType = 'error';
    } else {
        $sent = campus_send_sms($phone, $smsText);
        $message = $sent
            ? 'SNS accepted the SMS request. Delivery to the phone can take additional time.'
            : 'SNS did not accept the request. Check the PHP error log for the HTTP status, IAM permission, SMS account settings, and destination country setup.';
        $messageType = $sent ? 'success' : 'error';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SNS SMS Test | Campus Presence</title>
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
        input, textarea { box-sizing: border-box; width: 100%; padding: 12px; border: 1px solid #bbc6d6; border-radius: 8px; font: inherit; }
        textarea { min-height: 120px; resize: vertical; }
        button { margin-top: 14px; padding: 11px 18px; border: 0; border-radius: 8px; background: #1769aa; color: #fff; font: inherit; font-weight: 650; cursor: pointer; }
        button:disabled { background: #8b98a8; cursor: not-allowed; }
        a { color: #1769aa; }
    </style>
</head>
<body>
<main>
    <h1>SNS SMS test</h1>
    <p class="muted">Send one transactional SMS through Amazon SNS. This page is available only to signed-in administrators.</p>

    <div class="status <?php echo $smsReady ? 'ready' : ''; ?>" role="status">
        SNS configuration: <strong><?php echo $smsReady ? 'Ready' : 'Incomplete'; ?></strong>
    </div>

    <ul>
        <li>AWS access key: <strong><?php echo $awsAccessConfigured ? 'Configured' : 'Missing'; ?></strong></li>
        <li>AWS secret key: <strong><?php echo $awsSecretConfigured ? 'Configured' : 'Missing'; ?></strong></li>
        <li>PHP cURL: <strong><?php echo $curlAvailable ? 'Available' : 'Missing'; ?></strong></li>
        <li>AWS region: <strong><?php echo e($region); ?></strong></li>
    </ul>

    <?php if ($message !== ''): ?>
        <div class="notice <?php echo e($messageType); ?>" role="status"><?php echo e($message); ?></div>
    <?php endif; ?>

    <form method="post" action="test_sms.php">
        <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
        <label for="phone">Test phone number</label>
        <input id="phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="16" required value="<?php echo e($phone); ?>" placeholder="+639XXXXXXXXX" <?php echo !$smsReady ? 'disabled' : ''; ?>>
        <label for="message">SMS message</label>
        <textarea id="message" name="message" maxlength="1600" required <?php echo !$smsReady ? 'disabled' : ''; ?>><?php echo e($smsText); ?></textarea>
        <button type="submit" <?php echo !$smsReady ? 'disabled' : ''; ?>>Send test SMS</button>
    </form>

    <p class="muted">Each send can incur SMS charges. Use a number you control and check AWS SMS account and country requirements before sending.</p>
    <p><a href="admin/dashboard.php">Back to admin dashboard</a></p>
</main>
</body>
</html>
