<?php
/**
 * Bot protection for registration, sign-in and password reset.
 *
 * Three layers, checked together by captcha_verify():
 *   1. Honeypot: a field hidden from people that simple bots fill in.
 *   2. Timing: a form sent back within 2 seconds of being shown was filled in by a script.
 *   3. Cloudflare Turnstile: usually invisible, sometimes a single checkbox (free, no puzzles).
 *
 * Keys: CAMPUSPRESENSE_TURNSTILE_SITE_KEY and CAMPUSPRESENSE_TURNSTILE_SECRET_KEY (private config).
 * Without keys, only the honeypot and timing checks run. Cloudflare's test keys
 * (site 1x00000000000000000000AA, secret 1x0000000000000000000000000000000AA) always pass.
 * Command-line runs (the test suites) never contact Cloudflare: the test token passes, anything else fails.
 */

const CAPTCHA_TEST_TOKEN = 'XXXX.DUMMY.TOKEN.XXXX';
const CAPTCHA_MIN_SECONDS = 2;

function captcha_site_key(): string
{
    return (string) (getenv('CAMPUSPRESENSE_TURNSTILE_SITE_KEY') ?: '');
}

function captcha_enabled(): bool
{
    return captcha_site_key() !== '' && (string) (getenv('CAMPUSPRESENSE_TURNSTILE_SECRET_KEY') ?: '') !== '';
}

/**
 * The hidden bot traps and (when $challenge) the Turnstile check, for inside a form.
 * $form names the form, so the timing check knows when this one was shown.
 */
function captcha_fields(string $form, bool $challenge = true): string
{
    $_SESSION['captcha_form_shown'][$form] = time();
    // Honeypot: off-screen and skipped by keyboards and screen readers; people never fill it in.
    $html = '<div class="captcha-trap" aria-hidden="true"><label>Leave this empty<input type="text" name="cp_hp" tabindex="-1" autocomplete="off" data-lpignore="true" data-1p-ignore></label></div>';
    if ($challenge && captcha_enabled()) {
        $html .= '<div class="captcha-box"><div class="cf-turnstile" data-sitekey="' . e(captcha_site_key()) . '" data-action="' . e($form) . '" data-size="flexible" data-theme="light" data-callback="campusCaptchaDone" data-expired-callback="campusCaptchaExpired" data-error-callback="campusCaptchaError"></div>'
            . '<p class="captcha-note" data-captcha-note>Checking that you\'re not a robot…</p></div>'
            . '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>'
            . '<script>'
            . 'window.campusCaptchaDone=()=>{const n=document.querySelector("[data-captcha-note]");if(n){n.textContent="Verified";n.classList.add("is-done");}};'
            . 'window.campusCaptchaExpired=()=>{const n=document.querySelector("[data-captcha-note]");if(n){n.textContent="The check expired. Please confirm again.";n.classList.remove("is-done");}};'
            // Cloudflare's error code helps support: 110200 = this web address isn't allowed for the key, 300xxx/600xxx = the browser failed the check.
            . 'window.campusCaptchaError=(code)=>{const n=document.querySelector("[data-captcha-note]");if(n){n.textContent="The robot check could not load"+(code?" (code "+code+")":"")+". Check your connection and reload the page; if it keeps happening, tell the campus admin the code.";}};'
            . '</script>';
    }
    return $html;
}

/**
 * Checks a submitted form. Returns [passed, message for the person].
 * $challenge: whether the Turnstile check was required on this form.
 * $allowIfUnreachable: when Cloudflare can't be reached, let the person through (used for sign-in,
 * which still has its attempt limits) instead of refusing (registration, password reset).
 * $minSeconds: the timing check (0 for sign-in, where password managers can submit instantly).
 */
function captcha_verify(string $form, bool $challenge = true, bool $allowIfUnreachable = false, int $minSeconds = CAPTCHA_MIN_SECONDS): array
{
    $shownAt = (int) ($_SESSION['captcha_form_shown'][$form] ?? 0);
    unset($_SESSION['captcha_form_shown'][$form]);
    if (trim((string) ($_POST['cp_hp'] ?? '')) !== '') {
        return [false, 'Something went wrong. Please reload the page and try again.'];
    }
    // Only when we know when the form was shown (an expired session shouldn't block anyone).
    if ($minSeconds > 0 && $shownAt && time() - $shownAt < $minSeconds) {
        return [false, 'That was very fast. Please wait a moment and try again.'];
    }
    if (!$challenge || !captcha_enabled()) {
        return [true, ''];
    }

    $token = (string) ($_POST['cf-turnstile-response'] ?? '');
    if ($token === '') {
        return [false, "Please confirm you're not a robot (the check above the button), then try again."];
    }
    if (PHP_SAPI === 'cli') {
        return $token === CAPTCHA_TEST_TOKEN ? [true, ''] : [false, "We couldn't confirm you're not a robot. Please try again."];
    }

    $curl = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['secret' => getenv('CAMPUSPRESENSE_TURNSTILE_SECRET_KEY'), 'response' => $token, 'remoteip' => auth_client_ip()]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 8,
    ]);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $result = is_string($response) ? json_decode($response, true) : null;
    if (!is_array($result) || $status >= 500 || $status === 0) {
        error_log('Campus captcha: Cloudflare Turnstile could not be reached (HTTP ' . $status . ').');
        return $allowIfUnreachable ? [true, ''] : [false, "We couldn't reach the robot check right now. Please try again in a moment."];
    }
    if (empty($result['success'])) {
        return [false, "We couldn't confirm you're not a robot. Please try the check again."];
    }
    return [true, ''];
}

/** Sign-in asks for the check once this browser has 2 or more recent wrong passwords for the username. */
function captcha_needed_for_login(array $guardStatus): bool
{
    global $conn;
    // Adjustable on the Advanced settings page (0 = the robot check is always required).
    $after = auth_captcha_after($conn);
    return $after === 0 || $guardStatus['failures'] >= $after;
}

/** Whether the sign-in forms show the robot check from the start (Advanced settings: "Always"). */
function captcha_always_for_login(): bool
{
    global $conn;
    return auth_captcha_after($conn) === 0;
}
