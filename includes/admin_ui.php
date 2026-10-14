<?php
// Small view and query helpers shared by the admin management pages.

function run_query(mysqli $conn, string $sql, string $types = '', array $values = []): mysqli_result
{
    $stmt = $conn->prepare($sql);
    if ($types !== '') $stmt->bind_param($types, ...$values);
    $stmt->execute();
    return $stmt->get_result();
}

/** Keep only non-default values so generated links stay short and readable. */
function non_default_query(array $params, array $defaults, array $extra = []): array
{
    $query = [];
    foreach (array_merge($params, $extra) as $key => $value) {
        if ($value === null || (array_key_exists($key, $defaults) && (string) $value === (string) $defaults[$key])) continue;
        $query[$key] = $value;
    }
    return $query;
}

function user_initials(array $user): string
{
    $initials = strtoupper(substr((string) ($user['first_name'] ?? ''), 0, 1) . substr((string) ($user['last_name'] ?? ''), 0, 1));
    return $initials !== '' ? $initials : strtoupper(substr((string) ($user['username'] ?? 'U'), 0, 1));
}

function user_avatar(array $user, string $class = 'user-avatar'): string
{
    if (!empty($user['profile_picture'])) {
        return '<span class="' . $class . '"><img src="../' . e($user['profile_picture']) . '" alt=""></span>';
    }
    return '<span class="' . $class . '" aria-hidden="true">' . e(user_initials($user)) . '</span>';
}

/**
 * Short relative label for recent events ("Just now", "5 min ago", "3 h ago"); older events fall back to friendly_time().
 * Pass $secondsAgo from SQL (TIMESTAMPDIFF(SECOND, column, NOW())) when possible, so the age is measured
 * with the database clock that wrote the timestamp, even if PHP's timezone differs.
 */
function time_ago(?string $value, ?int $secondsAgo = null, string $empty = 'Never'): string
{
    if (!$value) return $empty;
    $seconds = $secondsAgo ?? (time() - strtotime($value));
    if ($seconds < 0 || $seconds >= 86400) return friendly_time($value, $empty);
    if ($seconds < 60) return 'Just now';
    if ($seconds < 3600) return (int) floor($seconds / 60) . ' min ago';
    return (int) floor($seconds / 3600) . ' h ago';
}

function friendly_time(?string $value, string $empty = 'Never'): string
{
    if (!$value) return $empty;
    $time = strtotime($value);
    $day = date('Y-m-d', $time);
    if ($day === date('Y-m-d')) return 'Today · ' . date('g:i A', $time);
    if ($day === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday · ' . date('g:i A', $time);
    return date($day >= date('Y') . '-01-01' ? 'M j · g:i A' : 'M j, Y', $time);
}

/** "1243520261" → "124*******": the first three characters, the rest hidden (short numbers keep only one). */
function rfid_mask_text(string $number): string
{
    $number = trim($number);
    $length = mb_strlen($number);
    $keep = $length > 6 ? 3 : 1;
    return mb_substr($number, 0, $keep) . str_repeat('*', max(3, $length - $keep));
}

/**
 * A card number shown hidden, with an eye button to press and hold to see it (assets/js/rfid-reveal.js).
 * Keeps card numbers private on screens other people can see.
 */
function rfid_masked(?string $number): string
{
    $number = trim((string) $number);
    if ($number === '') return '<span class="muted">—</span>';
    return '<span class="rfid-masked"><code class="rfid-code" data-rfid-text>' . e(rfid_mask_text($number)) . '</code>'
        . '<button type="button" class="rfid-reveal" data-rfid="' . e($number) . '" aria-label="Press and hold to show the card number" title="Hold to show">'
        . '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button></span>';
}