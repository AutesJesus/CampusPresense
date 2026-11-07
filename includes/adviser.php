<?php
/**
 * The "Adviser (view only)" staff role: for a capstone adviser or evaluator to explore the staff console safely.
 * - Opens the viewing pages (RBAC_FIXED_ROLES['adviser']), but changes nothing: every POST is refused except on their
 *   own Settings page (password, theme), and downloads (CSV exports) are refused too.
 * - People stay private: every page and data reply is passed through adviser_mask(), which replaces students' and
 *   employees' names, usernames, ID and RFID numbers, emails and phone numbers with censored versions, and hides
 *   profile photos. Staff usernames are left as they are.
 * Called from require_admin() for every staff page (includes/init.php).
 */

const ADVISER_ALLOWED_POST_PAGES = ['settings.php', 'logout.php'];
const ADVISER_BLANK_IMAGE = 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';

/** Stops changes and downloads, then masks everything the page prints. */
function adviser_view_only_guard(): void
{
    $page = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $download = isset($_GET['export']) || isset($_GET['history_export']) || isset($_GET['download']);
    if (($method !== 'GET' && $method !== 'HEAD' && !in_array($page, ADVISER_ALLOWED_POST_PAGES, true)) || $download) {
        $message = 'View only: this account can look around but can\'t change, send or download anything.';
        $wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'json') || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== ''
            || str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'json') || (!$download && empty($_SERVER['HTTP_REFERER']));
        if ($wantsJson || ($method !== 'GET' && !isset($_POST['_csrf']))) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'message' => $message, 'error' => $message]);
            exit;
        }
        flash('error', $message);
        $back = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $sameSite = $back !== '' && parse_url($back, PHP_URL_HOST) === parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
        redirect($sameSite ? (string) parse_url($back, PHP_URL_PATH) . (parse_url($back, PHP_URL_QUERY) ? '?' . parse_url($back, PHP_URL_QUERY) : '') : '/CampusPresense_2.0/admin/dashboard.php');
    }
    ob_start('adviser_mask');
}

/** Censored versions of an identifier: "2023-30930" → "202*******", "mari@evsu.edu.ph" → "m****@evsu.edu.ph". */
function adviser_mask_value(string $kind, string $value): string
{
    if ($kind === 'name') return name_censored($value);
    if ($kind === 'email') {
        [$local, $domain] = explode('@', $value, 2) + ['', ''];
        return mb_substr($local, 0, 1) . '****@' . $domain;
    }
    return rfid_mask_text($value);
}

/**
 * Pairs to replace, longest first: each person's full name (also "Last, First" and with the middle name), username,
 * ID and RFID numbers, email and phone, as plain text, HTML-escaped and JSON-escaped. Built once per request.
 */
function adviser_mask_pairs(): array
{
    static $pairs = null;
    if ($pairs !== null) return $pairs;
    global $conn;
    $pairs = [];
    $add = static function (string $kind, ?string $value) use (&$pairs): void {
        $value = trim((string) $value);
        if (mb_strlen($value) < 4) return; // too short to replace safely
        $masked = adviser_mask_value($kind, $value);
        foreach (array_unique([$value, htmlspecialchars($value, ENT_QUOTES), substr(json_encode($value), 1, -1)]) as $form) $pairs[$form] = $masked;
    };
    $result = $conn->query('SELECT username, id_number, rfid_number, first_name, middle_name, last_name, email, phone FROM users');
    foreach ($result as $user) {
        $first = trim((string) $user['first_name']); $last = trim((string) $user['last_name']); $middle = trim((string) $user['middle_name']);
        if ($first !== '' && $last !== '') {
            $add('name', "{$first} {$last}");
            $add('name', "{$last}, {$first}");
            if ($middle !== '') { $add('name', "{$first} {$middle} {$last}"); $add('name', "{$first} " . mb_substr($middle, 0, 1) . ". {$last}"); }
        }
        // Usernames only as "@username" (how pages show them): a username can be an everyday word ("employee", "test")
        // that must not change ordinary text or the page's code.
        $username = trim((string) $user['username']);
        if (mb_strlen($username) >= 3) {
            $pairs['@' . $username] = '@' . rfid_mask_text($username);
            // In data, a whole quoted value that is a username with a digit, dot, underscore or dash ("jdelacruz.21"):
            // such a value can't be a word in the page's code.
            if (preg_match('/[^A-Za-z]/', $username)) foreach (['"', "'"] as $quote) $pairs[$quote . $username . $quote] = $quote . rfid_mask_text($username) . $quote;
        }
        $add('id', $user['id_number']);
        $add('id', $user['rfid_number']);
        $add('email', $user['email']);
        $add('id', $user['phone']);
    }
    foreach ($conn->query('SELECT full_name, student_id FROM temporary_rfid_profiles') as $temporary) {
        $add('name', $temporary['full_name']);
        $add('id', $temporary['student_id']);
    }
    // Longest first, so "Maria Clara Santos" is replaced before "Maria Santos" could match inside it.
    uksort($pairs, static fn($a, $b) => strlen($b) <=> strlen($a));
    return $pairs;
}

/**
 * The output filter: masks people's details and hides their photos. Page text is masked as a whole; inside scripts and
 * data (JSON) replies only quoted text values are, so the page's code itself is never changed.
 */
function adviser_mask(string $buffer): string
{
    if ($buffer === '') return $buffer;
    // Large pages (Occupancy, Map Manager) carry big scripts and map data: give the pattern matcher room for them.
    ini_set('pcre.backtrack_limit', '20000000');
    $start = ltrim(substr($buffer, 0, 64));
    if ($start !== '' && ($start[0] === '{' || $start[0] === '[')) {
        $buffer = adviser_mask_strings($buffer); // a data reply
    } else {
        $parts = preg_split('~(<script\b[^>]*>.*?</script>)~si', $buffer, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) return 'This page could not be shown in view-only mode.';
        foreach ($parts as $i => $part) $parts[$i] = $i % 2 ? adviser_mask_strings($part) : adviser_mask_text($part);
        $buffer = implode('', $parts);
    }
    // Profile and cover photos of students and employees: shown as blank images.
    return (string) preg_replace('~(["\'(])((?:\.\./)?uploads/(?:profile|cover)[^"\')\s]*)~', '$1' . ADVISER_BLANK_IMAGE, $buffer);
}

/** Masks only inside quoted strings ("…", '…' and `…`), for scripts and JSON. */
function adviser_mask_strings(string $code): string
{
    // "Unrolled" patterns (runs of ordinary characters, then one escaped character at a time, possessive): one pass with
    // no backtracking, so even Occupancy's large script and its data stay within PCRE's limits.
    $masked = preg_replace_callback('~"[^"\\\\\n]*+(?:\\\\.[^"\\\\\n]*+)*+"|\'[^\'\\\\\n]*+(?:\\\\.[^\'\\\\\n]*+)*+\'|`[^`\\\\]*+(?:\\\\.[^`\\\\]*+)*+`~s', static fn($m) => adviser_mask_text($m[0]), $code);
    return $masked ?? 'This page could not be shown in view-only mode.';
}

/** Replaces people's details, whole words only. */
function adviser_mask_text(string $buffer): string
{
    if ($buffer === '') return $buffer;
    $pairs = adviser_mask_pairs();
    // Whole words only (a username "mari" must not change "summarize" or the page's code), in chunks so each pattern
    // stays small. Byte-based boundaries: no UTF-8 check that could fail on a page and leave it unmasked.
    foreach (array_chunk(array_keys($pairs), 250) as $chunk) {
        $pattern = '~(?<![A-Za-z0-9_])(?:' . implode('|', array_map(static fn($key) => preg_quote($key, '~'), $chunk)) . ')(?![A-Za-z0-9_])~';
        $masked = preg_replace_callback($pattern, static fn($m) => $pairs[$m[0]] ?? $m[0], $buffer);
        if ($masked === null) return 'This page could not be shown in view-only mode.'; // never fall back to unmasked
        $buffer = $masked;
    }
    // IP addresses (audit log, security logs, sign-ins): IPv4, and IPv6 starting with a hex digit with at least three
    // colons or "::" (so a time like 10:30:00, or CSS like ::before, is left alone).
    $masked = preg_replace(['~(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?![\w.])~', '~(?<![\w:])(?=[0-9A-Fa-f:]*::|(?:[0-9A-Fa-f]{1,4}:){3})[0-9A-Fa-f]{1,4}(?::[0-9A-Fa-f]{0,4}){2,7}(?![\w:])~'],
        ['•••.•••.•••.•••', '••••:••••'], $buffer);
    return $masked ?? 'This page could not be shown in view-only mode.';
}
