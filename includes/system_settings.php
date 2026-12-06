<?php
/**
 * System-wide settings: sign-in protection and lockdown switches, stored in system_settings. There is no page
 * for them yet; anything not saved uses SYSTEM_SETTING_DEFAULTS, which match the original fixed behaviour.
 */

const SYSTEM_SETTING_DEFAULTS = [
    'auth.attempts' => '5',            // wrong passwords before a sign-in pause
    'auth.pauses' => 'standard',       // pause lengths (AUTH_PAUSE_PRESETS)
    'auth.captcha_after' => '2',       // wrong passwords before the robot check; 0 = always
    'lockdown.registration' => '0',    // 1 = no new sign-ups
    'lockdown.user_signin' => '0',     // 1 = students and employees can't sign in (and are signed out)
    'lockdown.staff_admins_only' => '0', // 1 = only Admins can use the staff console
    'auth.staff_email_codes' => '0',   // 1 = every staff account with an email signs in with an emailed code
    'mail.provider' => 'smtp',         // which mailer sends email: smtp (mailer 1) or ses (mailer 2), see includes/mailer.php
    'alerts.sms_experimental' => '0',  // 1 = Campus Alerts shows Text (SMS); experimental, switched in Advanced settings' locked area
];
const AUTH_ATTEMPT_CHOICES = [3, 5, 7, 10];
const AUTH_CAPTCHA_CHOICES = [0 => 'Always, on every sign-in', 1 => 'After 1 wrong password', 2 => 'After 2 wrong passwords', 3 => 'After 3 wrong passwords'];
/** Pause lengths in seconds; each pause in a row is longer than the last. */
const AUTH_PAUSE_PRESETS = [
    'relaxed' => ['label' => 'Relaxed', 'steps' => [60, 300, 900, 1800]],
    'standard' => ['label' => 'Standard', 'steps' => [300, 900, 1800, 3600]],
    'strict' => ['label' => 'Strict', 'steps' => [900, 1800, 3600, 7200]],
];
const LOCKDOWN_SWITCHES = [
    'lockdown.registration' => ['label' => 'Close new sign-ups', 'hint' => 'The registration page stays visible but no one can create an account.'],
    'lockdown.user_signin' => ['label' => 'Pause student & employee sign-in', 'hint' => 'Students and employees can\'t sign in, and anyone signed in is signed out. Saved offline maps and hotlines still open on their phones.'],
    'lockdown.staff_admins_only' => ['label' => 'Staff console: Admins only', 'hint' => 'Security and DRRM staff can\'t sign in (anyone signed in is signed out). Use it if a staff account may be compromised.'],
];

/** One setting's current value (as text). Cached per request. */
function system_setting(mysqli $conn, string $name): string
{
    if (!isset($GLOBALS['system_settings_cache'])) {
        $GLOBALS['system_settings_cache'] = [];
        try {
            foreach ($conn->query('SELECT name, value FROM system_settings')->fetch_all(MYSQLI_ASSOC) as $row) {
                $GLOBALS['system_settings_cache'][$row['name']] = (string) $row['value'];
            }
        } catch (Throwable $error) {
            // Table not created yet (first request after an update): use the defaults.
        }
    }
    return $GLOBALS['system_settings_cache'][$name] ?? (SYSTEM_SETTING_DEFAULTS[$name] ?? '');
}

/** Saves settings (only known names) and forgets the cache. */
function system_settings_save(mysqli $conn, array $values, int $adminId): void
{
    $stmt = $conn->prepare('INSERT INTO system_settings (name, value, updated_by_admin_id) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by_admin_id = VALUES(updated_by_admin_id)');
    foreach ($values as $name => $value) {
        if (!array_key_exists($name, SYSTEM_SETTING_DEFAULTS)) continue;
        $text = (string) $value;
        $stmt->bind_param('ssi', $name, $text, $adminId);
        $stmt->execute();
    }
    $stmt->close();
    unset($GLOBALS['system_settings_cache']);
}

function auth_attempts_per_step(mysqli $conn): int
{
    $value = (int) system_setting($conn, 'auth.attempts');
    return in_array($value, AUTH_ATTEMPT_CHOICES, true) ? $value : 5;
}

function auth_cooldowns(mysqli $conn): array
{
    return (AUTH_PAUSE_PRESETS[system_setting($conn, 'auth.pauses')] ?? AUTH_PAUSE_PRESETS['standard'])['steps'];
}

/** Wrong passwords before the robot check (0 = it is always shown). */
function auth_captcha_after(mysqli $conn): int
{
    $value = (int) system_setting($conn, 'auth.captcha_after');
    return array_key_exists($value, AUTH_CAPTCHA_CHOICES) ? $value : 2;
}

/** Experimental: Campus Alerts offers Text (SMS) only while this is on. */
function sms_experimental_on(mysqli $conn): bool
{
    return system_setting($conn, 'alerts.sms_experimental') === '1';
}

function lockdown_on(mysqli $conn, string $name): bool
{
    return system_setting($conn, $name) === '1';
}

/** "1 minute", "5 minutes", "1 hour", "2 hours" for the pause presets. */
function system_duration_text(int $seconds): string
{
    return $seconds >= 3600 ? ($seconds / 3600) . ' hour' . ($seconds === 3600 ? '' : 's') : ($seconds / 60) . ' minute' . ($seconds === 60 ? '' : 's');
}
