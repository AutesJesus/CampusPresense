<?php
// Keep credentials in Apache/system environment variables, never in this file.
$privateConfigPath = getenv('CAMPUSPRESENSE_PRIVATE_CONFIG') ?: ($_SERVER['CAMPUSPRESENSE_PRIVATE_CONFIG'] ?? '');
if ($privateConfigPath === '' && function_exists('apache_getenv')) {
    $apachePrivateConfigPath = apache_getenv('CAMPUSPRESENSE_PRIVATE_CONFIG');
    if (is_string($apachePrivateConfigPath)) {
        $privateConfigPath = $apachePrivateConfigPath;
    }
}
// Local XAMPP fallback: mod_php may not expose Apache SetEnv through getenv() or $_SERVER.
if ($privateConfigPath === '' && DIRECTORY_SEPARATOR === '\\') {
    $localPrivateConfigPath = 'C:/xampp/private/campus-presence-secrets.php';
    if (is_file($localPrivateConfigPath) && is_readable($localPrivateConfigPath)) {
        $privateConfigPath = $localPrivateConfigPath;
    }
}
$privateConfigKeys = [
    // Server settings can all live in the private file (handy on hosts where Apache's SetEnv
    // doesn't reach PHP's getenv()); real environment variables still win when set.
    'CAMPUSPRESENSE_DB_HOST',
    'CAMPUSPRESENSE_DB_USER',
    'CAMPUSPRESENSE_DB_PASSWORD',
    'CAMPUSPRESENSE_DB_NAME',
    'CAMPUSPRESENSE_BASE_URL',
    'CAMPUSPRESENSE_AWS_REGION',
    'CAMPUSPRESENSE_TIMEZONE',
    'CAMPUSPRESENSE_TURNSTILE_SITE_KEY',
    'CAMPUSPRESENSE_TURNSTILE_SECRET_KEY',
    'CAMPUSPRESENSE_SMTP_HOST',
    'CAMPUSPRESENSE_SMTP_PORT',
    'CAMPUSPRESENSE_SMTP_USER',
    'CAMPUSPRESENSE_SMTP_PASSWORD',
    'CAMPUSPRESENSE_SMTP_FROM_EMAIL',
    'CAMPUSPRESENSE_SMTP_FROM_NAME',
    'CAMPUSPRESENSE_SMS_GATEWAY_URL',
    'CAMPUSPRESENSE_SMS_GATEWAY_USER',
    'CAMPUSPRESENSE_SMS_GATEWAY_PASSWORD',
    'CAMPUSPRESENSE_FCM_SERVICE_ACCOUNT',
    'CAMPUSPRESENSE_SES_SMTP_USER',
    'CAMPUSPRESENSE_SES_SMTP_PASSWORD',
    'CAMPUSPRESENSE_SES_FROM_EMAIL',
    'CAMPUSPRESENSE_SES_FROM_NAME',
    'CAMPUSPRESENSE_SES_SMTP_HOST',
    'CAMPUSPRESENSE_SES_SMTP_PORT',
    'AWS_ACCESS_KEY_ID',
    'AWS_SECRET_ACCESS_KEY',
    'AWS_SESSION_TOKEN',
];
$privateConfigStatus = [
    'path_detected' => $privateConfigPath !== '',
    'file_exists' => $privateConfigPath !== '' && is_file($privateConfigPath),
    'file_readable' => $privateConfigPath !== '' && is_file($privateConfigPath) && is_readable($privateConfigPath),
    'returned_array' => false,
    'expected_keys_present' => false,
];

if ($privateConfigStatus['file_readable']) {
    $privateConfig = require $privateConfigPath;
    if (is_array($privateConfig)) {
        $privateConfigStatus['returned_array'] = true;
        $privateConfigStatus['expected_keys_present'] = isset($privateConfig['CAMPUSPRESENSE_SES_SMTP_USER'], $privateConfig['CAMPUSPRESENSE_SES_SMTP_PASSWORD'], $privateConfig['CAMPUSPRESENSE_SES_FROM_EMAIL']);
        foreach ($privateConfigKeys as $key) {
            if (getenv($key) === false && isset($privateConfig[$key]) && is_string($privateConfig[$key])) {
                putenv($key . '=' . $privateConfig[$key]);
            }
        }
    }
}
$GLOBALS['campus_private_config_status'] = $privateConfigStatus;

if (getenv('CAMPUSPRESENSE_BASE_URL') === false) {
    putenv('CAMPUSPRESENSE_BASE_URL=http://localhost/CampusPresense_2.0');
}
