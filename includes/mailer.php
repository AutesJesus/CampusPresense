<?php
/**
 * Outgoing email over SMTP. Two mailers can be set up in the private config, and an Admin picks which one is
 * used (Campus Alerts > Email service; system setting mail.provider). Only one sends at a time.
 *   Mailer 1 "smtp": CAMPUSPRESENSE_SMTP_HOST / _PORT / _USER / _PASSWORD / _FROM_EMAIL / _FROM_NAME (e.g. Gmail, Brevo)
 *   Mailer 2 "ses":  CAMPUSPRESENSE_SES_SMTP_HOST / _SMTP_PORT / _SMTP_USER / _SMTP_PASSWORD, CAMPUSPRESENSE_SES_FROM_EMAIL / _FROM_NAME
 *                    (Amazon SES; the host defaults to email-smtp.<CAMPUSPRESENSE_AWS_REGION>.amazonaws.com)
 */
const CAMPUS_MAIL_PROVIDERS = ['smtp', 'ses'];

/** The mailer in use: the one an Admin picked (defaults to mailer 1). */
function campus_mail_provider(): string
{
    $conn = $GLOBALS['conn'] ?? null;
    $picked = $conn instanceof mysqli && function_exists('system_setting') ? system_setting($conn, 'mail.provider') : 'smtp';
    return in_array($picked, CAMPUS_MAIL_PROVIDERS, true) ? $picked : 'smtp';
}

/** One setting of a mailer (the one in use unless $provider is given): HOST, PORT, USER, PASSWORD, FROM_EMAIL, FROM_NAME. */
function campus_mail_setting(string $name, ?string $provider = null): string
{
    $provider = $provider ?? campus_mail_provider();
    if ($provider === 'ses') {
        $key = in_array($name, ['FROM_EMAIL', 'FROM_NAME'], true) ? 'CAMPUSPRESENSE_SES_' . $name : 'CAMPUSPRESENSE_SES_SMTP_' . $name;
        $value = getenv($key);
        if (($value === false || $value === '') && $name === 'HOST') return 'email-smtp.' . (getenv('CAMPUSPRESENSE_AWS_REGION') ?: 'ap-southeast-1') . '.amazonaws.com';
    } else {
        $value = getenv('CAMPUSPRESENSE_SMTP_' . $name);
    }
    return $value === false ? '' : (string) $value;
}

function campus_mail_ready(?string $provider = null): bool
{
    return campus_mail_setting('USER', $provider) !== ''
        && campus_mail_setting('PASSWORD', $provider) !== ''
        && campus_mail_setting('HOST', $provider) !== ''
        && filter_var(campus_mail_setting('FROM_EMAIL', $provider), FILTER_VALIDATE_EMAIL) !== false;
}

/** Both mailers, for the picker: label (from the host), whether set up, and where mail comes from. */
function campus_mail_providers(): array
{
    $out = [];
    foreach (CAMPUS_MAIL_PROVIDERS as $i => $provider) {
        $host = strtolower(campus_mail_setting('HOST', $provider));
        $label = str_contains($host, 'gmail') ? 'Gmail' : (str_contains($host, 'brevo') || str_contains($host, 'sendinblue') ? 'Brevo'
            : (str_contains($host, 'amazonaws') ? 'Amazon SES' : ($host !== '' ? $host : ($provider === 'ses' ? 'Amazon SES' : 'SMTP'))));
        $out[$provider] = ['number' => $i + 1, 'label' => $label, 'ready' => campus_mail_ready($provider), 'host' => campus_mail_setting('HOST', $provider), 'from' => campus_mail_setting('FROM_EMAIL', $provider)];
    }
    return $out;
}

/**
 * Whether the email server answers right now (connects and reads its greeting; signs in to nothing, sends
 * nothing). Returns ['ok' => bool, 'message' => text for the admin].
 */
function campus_mail_check(): array
{
    if (!campus_mail_ready()) return ['ok' => false, 'message' => 'Email is not set up.'];
    $host = campus_mail_setting('HOST');

    $port = (int) (campus_mail_setting('PORT') ?: 587);
    $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 6);
    if (!$socket) return ['ok' => false, 'message' => "The email server ({$host}) can't be reached right now."];
    stream_set_timeout($socket, 6);
    $greeting = (string) fgets($socket, 515);
    fwrite($socket, "QUIT\r\n");
    fclose($socket);
    return str_starts_with($greeting, '220') ? ['ok' => true, 'message' => 'Ready'] : ['ok' => false, 'message' => 'The email server did not answer normally.'];
}

/**
 * Command-line runs (the test suites) never send real email: messages are kept in
 * $GLOBALS['campus_mail_outbox'] instead. Set CAMPUSPRESENSE_MAIL_ALLOW_CLI=1 to really send from a script.
 */
function campus_mail_captured(string $to, string $subject, string $body, ?string $html = null): bool
{
    if (PHP_SAPI !== 'cli' || getenv('CAMPUSPRESENSE_MAIL_ALLOW_CLI') === '1') return false;
    $GLOBALS['campus_mail_outbox'][] = ['to' => $to, 'subject' => $subject, 'body' => $body, 'html' => $html];
    return true;
}

/** Sends one email. With $html it goes out as multipart/alternative: the HTML version plus $body as plain text. */
function campus_send_email(string $to, string $subject, string $body, ?string $html = null): bool
{
    $GLOBALS['campus_mail_last_error'] = null;
    if (!campus_mail_ready() || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $GLOBALS['campus_mail_last_error'] = ['stage' => 'configuration', 'code' => 0];
        error_log('Campus mail: Configuration or recipient validation failed');
        return false;
    }
    if (campus_mail_captured($to, $subject, $body, $html)) return true;
    $host = campus_mail_setting('HOST');
    $port = (int) (campus_mail_setting('PORT') ?: 587);
    $user = campus_mail_setting('USER');
    $pass = campus_mail_setting('PASSWORD');
    $from = campus_mail_setting('FROM_EMAIL');
    $name = campus_mail_setting('FROM_NAME') ?: 'Campus Presense';

    $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 15, STREAM_CLIENT_CONNECT);
    if (!$socket) {
        $GLOBALS['campus_mail_last_error'] = ['stage' => 'connection', 'code' => 0];
        error_log('Campus mail: connection to ' . $host . ' failed (errno: ' . $errno . ').');
        return false;
    }
    stream_set_timeout($socket, 15);
    $lastCode = 0;
    $read = static function (int $expected) use ($socket, &$lastCode): bool {
        $response = '';
        do {
            $line = fgets($socket, 515);
            if ($line === false) {
                $lastCode = 0;
                return false;
            }
            $response .= $line;
        } while (strlen($line) > 3 && $line[3] === '-');
        $lastCode = (int) substr($response, 0, 3);
        return $lastCode === $expected;
    };
    $send = static function (string $command, int $expected) use ($socket, $read): bool {
        fwrite($socket, $command . "\r\n"); 
        return $read($expected); 
    };

    $stage = 'server greeting';
    $ok = $read(220);
    $hello = 'EHLO ' . (parse_url(getenv('CAMPUSPRESENSE_BASE_URL') ?: '', PHP_URL_HOST) ?: 'localhost');
    if ($ok) { $stage = 'initial EHLO'; $ok = $send($hello, 250); }
    if ($ok) { $stage = 'STARTTLS'; $ok = $send('STARTTLS', 220); }
    if ($ok) { $stage = 'TLS handshake'; $ok = (bool) stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT); }
    if ($ok) { $stage = 'secure EHLO'; $ok = $send($hello, 250); }
    if ($ok) { $stage = 'authentication start'; $ok = $send('AUTH LOGIN', 334); }
    if ($ok) { $stage = 'SMTP username authentication'; $ok = $send(base64_encode($user), 334); }
    if ($ok) { $stage = 'SMTP password authentication'; $ok = $send(base64_encode($pass), 235); }
    if ($ok) { $stage = 'sender acceptance'; $ok = $send('MAIL FROM:<' . $from . '>', 250); }
    if ($ok) { $stage = 'recipient acceptance'; $ok = $send('RCPT TO:<' . $to . '>', 250); }
    if ($ok) { $stage = 'message start'; $ok = $send('DATA', 354); }
    if ($ok) {
        $stage = 'message acceptance';
        $safeSubject = trim(str_replace(["\r", "\n"], '', $subject));
        $safeName = str_replace(["\r", "\n", '"'], '', $name);
        // Date and Message-ID are expected by providers like Brevo and Gmail; missing ones look like spam.
        // The ID names our own site, not the sender's mail provider (a gmail.com ID not sent by Gmail looks forged).
        $messageId = bin2hex(random_bytes(12)) . '@' . (parse_url(getenv('CAMPUSPRESENSE_BASE_URL') ?: '', PHP_URL_HOST) ?: 'campuspresense.local');
        $headers = 'Date: ' . date(DATE_RFC2822) . "\r\nMessage-ID: <{$messageId}>\r\nFrom: \"" . $safeName . '" <' . $from . ">\r\nTo: <{$to}>\r\nSubject: =?UTF-8?B?" . base64_encode($safeSubject) . "?=\r\nMIME-Version: 1.0\r\n";
        // Base64 parts: no line can start with a dot or run past SMTP's line limit.
        $plain = chunk_split(base64_encode(preg_replace('/\r?\n/', "\r\n", $body)), 76, "\r\n");
        if ($html === null) {
            $data = $headers . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $plain;
        } else {
            $boundary = '=_campus_' . bin2hex(random_bytes(12));
            $data = $headers . "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n\r\n"
                . "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $plain
                . "--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html), 76, "\r\n")
                . "--{$boundary}--\r\n";
        }
        $data = preg_replace('/(?m)^\./', '..', $data);
        fwrite($socket, $data . "\r\n.\r\n");
        $ok = $read(250);
    }
    $failure = $ok ? null : ['stage' => $stage, 'code' => $lastCode];
    $send('QUIT', 221);
    fclose($socket);
    if ($failure !== null) {
        $GLOBALS['campus_mail_last_error'] = $failure;
        error_log('Campus mail failed at ' . $failure['stage'] . ' (SMTP code ' . $failure['code'] . ').');
    }
    return (bool) $ok;
}

/**
 * The branded HTML version of an email: the logo and name on top, a heading, a short message and either a
 * 6-digit code in a box or a button, then a quiet footer. Table layout with inline styles so it looks the same in
 * Gmail, Outlook and phone mail apps. Every email also has a plain-text version (see campus_send_email).
 *   $o: title, intro, code (optional), button_label + button_url (optional), note (optional), preheader (optional)
 */
function campus_email_html(array $o): string
{
    $e = static fn($text): string => htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    $base = rtrim(getenv('CAMPUSPRESENSE_BASE_URL') ?: 'http://localhost/CampusPresense_2.0', '/');
    $accent = '#b85f66';
    $ink = '#2a292e';
    $muted = '#6f6a73';
    $font = "font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
    $block = '';
    if (!empty($o['code'])) {
        $digits = implode('&nbsp;', str_split($e($o['code'])));
        $block .= '<tr><td style="padding:8px 32px 6px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:20px 12px;background:#f7eff0;border:1px solid #ecd8da;border-radius:14px;">'
            . '<div style="' . $font . 'font-size:12px;letter-spacing:2px;text-transform:uppercase;color:' . $muted . ';margin-bottom:8px;">Your code</div>'
            . '<div style="font-family:Consolas,\'Courier New\',monospace;font-size:34px;font-weight:700;letter-spacing:6px;color:' . $ink . ';">' . $digits . '</div>'
            . '<div style="' . $font . 'font-size:12.5px;color:' . $muted . ';margin-top:10px;">Expires in 10 minutes &middot; never share it with anyone</div>'
            . '</td></tr></table></td></tr>';
    }
    if (!empty($o['button_url'])) {
        $block .= '<tr><td align="center" style="padding:10px 32px 6px;"><a href="' . $e($o['button_url']) . '" style="' . $font . 'display:inline-block;padding:13px 28px;background:' . $accent . ';border-radius:10px;color:#ffffff;font-size:15px;font-weight:600;text-decoration:none;">' . $e($o['button_label'] ?? 'Open') . '</a></td></tr>'
            . '<tr><td style="padding:12px 32px 0;' . $font . 'font-size:12px;line-height:1.5;color:' . $muted . ';word-break:break-all;">If the button doesn\'t work, copy this link into your browser:<br><a href="' . $e($o['button_url']) . '" style="color:' . $accent . ';">' . $e($o['button_url']) . '</a></td></tr>';
    }
    $note = !empty($o['note']) ? '<tr><td style="padding:18px 32px 0;' . $font . 'font-size:13px;line-height:1.55;color:' . $muted . ';">' . $e($o['note']) . '</td></tr>' : '';
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><title>' . $e($o['title'] ?? 'Campus Presense') . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f4f1f3;">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . $e($o['preheader'] ?? '') . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f1f3;"><tr><td align="center" style="padding:32px 14px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border-radius:18px;border:1px solid #e8e2e6;overflow:hidden;">'
        . '<tr><td style="height:5px;background:' . $accent . ';font-size:0;line-height:0;">&nbsp;</td></tr>'
        . '<tr><td style="padding:26px 32px 8px;"><table role="presentation" cellpadding="0" cellspacing="0"><tr>'
        . '<td style="padding-right:12px;"><img src="' . $e($base) . '/assets/img/icon-192.png" width="40" height="40" alt="" style="display:block;border:0;border-radius:10px;"></td>'
        . '<td style="' . $font . 'font-size:16px;font-weight:700;color:' . $ink . ';">Campus Presense<div style="font-size:12px;font-weight:400;color:' . $muted . ';">EVSU – Ormoc City Campus</div></td>'
        . '</tr></table></td></tr>'
        . '<tr><td style="padding:18px 32px 6px;' . $font . 'font-size:22px;font-weight:700;line-height:1.3;color:' . $ink . ';">' . $e($o['title'] ?? '') . '</td></tr>'
        . '<tr><td style="padding:4px 32px 14px;' . $font . 'font-size:15px;line-height:1.6;color:#45414a;">' . nl2br($e($o['intro'] ?? '')) . '</td></tr>'
        . $block . $note
        . '<tr><td style="padding:26px 32px 28px;"><div style="border-top:1px solid #eee8ec;padding-top:16px;' . $font . 'font-size:12px;line-height:1.55;color:#9a949e;">'
        . 'Sent by Campus Presense, the attendance and campus safety system of EVSU – Ormoc City Campus. This is an automatic message; replies aren\'t read.'
        . '</div></td></tr>'
        . '</table></td></tr></table></body></html>';
}

function campus_email_code(mysqli $conn, int $userId, string $email, string $purpose, string $subject, string $intro): bool
{
    $recent = $conn->prepare('SELECT id FROM user_email_challenges WHERE user_id = ? AND purpose = ? AND created_at > NOW() - INTERVAL 60 SECOND LIMIT 1');
    $recent->bind_param('is', $userId, $purpose); $recent->execute();
    $blocked = (bool) $recent->get_result()->fetch_assoc(); $recent->close();
    if ($blocked) {
        return false;
    }
    $code = (string) random_int(100000, 999999);
    $hash = password_hash($code, PASSWORD_DEFAULT);
    $expires = date('Y-m-d H:i:s', time() + 600);
    $insert = $conn->prepare('INSERT INTO user_email_challenges (user_id, purpose, code_hash, expires_at) VALUES (?, ?, ?, ?)');
    $insert->bind_param('isss', $userId, $purpose, $hash, $expires); $insert->execute(); $insert->close();
    return campus_send_email($email, $subject, "{$intro}\n\nYour verification code is {$code}. It expires in 10 minutes. If you did not request this, you can ignore this email.",
        campus_email_html(['title' => $subject, 'intro' => $intro, 'code' => $code, 'preheader' => "Your code is {$code}",
            'note' => 'If you didn\'t ask for this code, you can ignore this email. Your account stays safe.']));
}

/**
 * Staff two-step sign-in: emails a 6-digit code (10 minutes, 5 tries) to a staff account and returns the
 * challenge id, or null if it could not be sent. A code sent in the last minute is reused instead of a new one.
 */
function campus_admin_email_code(mysqli $conn, int $adminId, string $email, string $purpose, string $subject, string $intro): ?int
{
    $recent = $conn->prepare('SELECT id FROM admin_email_challenges WHERE admin_id = ? AND purpose = ? AND attempts < 5 AND expires_at > NOW() AND created_at > NOW() - INTERVAL 60 SECOND ORDER BY id DESC LIMIT 1');
    $recent->bind_param('is', $adminId, $purpose);
    $recent->execute();
    $recentId = $recent->get_result()->fetch_assoc()['id'] ?? null;
    $recent->close();
    if ($recentId) return (int) $recentId;
    if (!campus_mail_ready() || $email === '') return null;
    $code = (string) random_int(100000, 999999);
    $hash = password_hash($code, PASSWORD_DEFAULT);
    $expires = date('Y-m-d H:i:s', time() + 600);
    $insert = $conn->prepare('INSERT INTO admin_email_challenges (admin_id, purpose, code_hash, expires_at) VALUES (?, ?, ?, ?)');
    $insert->bind_param('isss', $adminId, $purpose, $hash, $expires);
    $insert->execute();
    $challengeId = (int) $insert->insert_id;
    $insert->close();
    if (!campus_send_email($email, $subject, "{$intro}\n\nYour code is {$code}. It expires in 10 minutes. If this wasn't you, change your password and tell another administrator.",
        campus_email_html(['title' => $subject, 'intro' => $intro, 'code' => $code, 'preheader' => "Your code is {$code}",
            'note' => 'If this wasn\'t you, someone may know your password: change it in Profile and tell another administrator.']))) {
        $drop = $conn->prepare('DELETE FROM admin_email_challenges WHERE id = ?');
        $drop->bind_param('i', $challengeId);
        $drop->execute();
        $drop->close();
        return null;
    }
    return $challengeId;
}

/** Checks a staff code against its challenge. Wrong codes count; a used code is deleted. Returns true when it matches. */
function campus_admin_check_code(mysqli $conn, int $challengeId, int $adminId, string $purpose, string $code): bool
{
    $q = $conn->prepare('SELECT code_hash, attempts, expires_at FROM admin_email_challenges WHERE id = ? AND admin_id = ? AND purpose = ? LIMIT 1');
    $q->bind_param('iis', $challengeId, $adminId, $purpose);
    $q->execute();
    $row = $q->get_result()->fetch_assoc();
    $q->close();
    if (!$row) return false;
    $good = (int) $row['attempts'] < 5 && strtotime($row['expires_at']) > time() && preg_match('/^\d{6}$/', $code) && password_verify($code, $row['code_hash']);
    if (!$good) {
        $bad = $conn->prepare('UPDATE admin_email_challenges SET attempts = attempts + 1 WHERE id = ?');
        $bad->bind_param('i', $challengeId);
        $bad->execute();
        $bad->close();
        return false;
    }
    $used = $conn->prepare('DELETE FROM admin_email_challenges WHERE admin_id = ? AND purpose = ?');
    $used->bind_param('is', $adminId, $purpose);
    $used->execute();
    $used->close();
    return true;
}

/** Whether a staff account signs in with an emailed code: turned on for it, or required for all staff (needs an email). */
function admin_two_step_on(mysqli $conn, array $admin): bool
{
    if (trim((string) ($admin['email'] ?? '')) === '') return false;
    return !empty($admin['email_2fa_enabled']) || system_setting($conn, 'auth.staff_email_codes') === '1';
}

/** Creates a one-hour password reset link for a user and emails it. Returns whether the email went out. */
function campus_send_password_reset(mysqli $conn, int $userId, string $email): bool
{
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $expires = date('Y-m-d H:i:s', time() + 3600);
    $insert = $conn->prepare('INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)');
    $insert->bind_param('iss', $userId, $hash, $expires);
    $insert->execute();
    $insert->close();
    $url = rtrim(getenv('CAMPUSPRESENSE_BASE_URL') ?: 'http://localhost/CampusPresense_2.0', '/') . '/reset_password.php?token=' . rawurlencode($token);
    return campus_send_email($email, 'Reset your Campus Presense password', "A password reset was requested for your account. Use this link within one hour:\n\n{$url}\n\nIf you did not request this, ignore this message.",
        campus_email_html(['title' => 'Reset your password', 'intro' => 'We got a request to reset the password for your Campus Presense account. The link works for one hour.',
            'button_label' => 'Choose a new password', 'button_url' => $url, 'preheader' => 'Reset your Campus Presense password',
            'note' => 'If you didn\'t ask for this, ignore this email: your password won\'t change.']));
}

/** "maria.reyes@gmail.com" → "ma•••s@gmail.com", to show where a code went without revealing the address. */
function campus_mask_email(string $email): string
{
    [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
    $shown = mb_strlen($name) <= 2 ? mb_substr($name, 0, 1) : mb_substr($name, 0, 2);
    return $shown . '•••' . (mb_strlen($name) > 3 ? mb_substr($name, -1) : '') . '@' . $domain;
}

/**
 * Emails a code that proves the person owns their email address (after sign-up, or at sign-in while
 * still unverified) and remembers who is verifying. A code sent in the last minute is reused instead of
 * sending another. Returns false when no code could be sent; then campus_mail_last_error is set if\n * delivery itself failed (as opposed to the one-minute limit).
 */
function campus_start_email_verification(mysqli $conn, int $userId, string $email): bool
{
    $recent = $conn->prepare("SELECT id FROM user_email_challenges WHERE user_id = ? AND purpose = 'verify_email' AND created_at > NOW() - INTERVAL 60 SECOND AND expires_at > NOW() LIMIT 1");
    $recent->bind_param('i', $userId);
    $recent->execute();
    $alreadySent = (bool) $recent->get_result()->fetch_assoc();
    $recent->close();
    $GLOBALS['campus_mail_last_error'] = null;
    if (!$alreadySent && !campus_email_code($conn, $userId, $email, 'verify_email', 'Verify your email for Campus Presense', 'Welcome to Campus Presense! Confirm this is your email address.')) {
        return false;
    }
    $_SESSION['pending_verify_user'] = $userId;
    $_SESSION['pending_verify_email'] = campus_mask_email($email);
    return true;
}
