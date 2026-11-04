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

/** "Maria Santos" → "M**** S****": who it is stays private on screens other people can see. */
function name_censored(string $name): string
{
    $parts = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);
    return $parts ? implode(' ', array_map(static fn($part) => mb_strtoupper(mb_substr($part, 0, 1)) . '****', $parts)) : '****';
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

/** Short tutorial videos for staff pages (assets/video/tutorial-<key>.mp4), opened from the "?" button. */
const STAFF_TUTORIALS = [
    'scanner' => 'RFID Scanner', 'offline' => 'Offline scanner', 'history' => 'Scan History', 'map' => 'Map Manager',
    'occupancy' => 'Occupancy, heat map and simulation', 'alerts' => 'Campus Alerts', 'security' => 'Security Logs',
    'tickets' => 'Tickets', 'analytics' => 'Analytics',
];
/** The page's tutorial key for a sidebar page ($activeNav), or null. */
function staff_tutorial_for(string $activeNav): ?string
{
    $key = ['scanner' => 'scanner', 'scan-history' => 'history', 'map-manager' => 'map', 'occupancy' => 'occupancy', 'announcements' => 'alerts',
        'security' => 'security', 'tickets' => 'tickets', 'analytics' => 'analytics'][$activeNav] ?? null;
    return $key !== null && is_file(__DIR__ . '/../assets/video/tutorial-' . $key . '.mp4') ? $key : null;
}
/** The staff page's "?" Tutorial button and its video popup ($base: path to the site root). */
function staff_tutorial(string $key, string $base = '../', string $buttonClass = 'topbar-icon topbar-tutorial'): string
{
    return isset(STAFF_TUTORIALS[$key]) ? tutorial_popup('assets/video/tutorial-' . $key . '.mp4', STAFF_TUTORIALS[$key], $base, $buttonClass) : '';
}

/** App tutorials for students and employees (assets/video/app-<key>.mp4), by page file. */
const USER_TUTORIALS = [
    'dashboard.php' => ['home', 'Getting started and Home'], 'history.php' => ['history', 'Attendance history'], 'notifications.php' => ['notifications', 'Notifications'],
    'campus_map.php' => ['map', 'Campus map and emergencies'], 'hotlines.php' => ['hotlines', 'Emergency hotlines'], 'settings.php' => ['profile', 'Your profile'],
    'tickets.php' => ['tickets', 'Concerns'], 'feedback.php' => ['feedback', 'Rate Campus Presense'],
];
/** The current user page's "?" Tutorial button and popup, or '' when it has none. */
function user_tutorial(string $base = '../'): string
{
    [$key, $title] = USER_TUTORIALS[basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''))] ?? [null, null];
    return $key ? tutorial_popup('assets/video/app-' . $key . '.mp4', $title, $base, 'topbar-tutorial is-round', true) : '';
}

/** A "?" Tutorial button and its video popup ($portrait: a phone-shaped 9:16 video). The video loads only when opened; nothing shows if the file is missing. */
function tutorial_popup(string $file, string $title, string $base, string $buttonClass, bool $portrait = false): string
{
    if (!is_file(__DIR__ . '/../' . $file)) return '';
    $src = e($base . $file) . '?v=' . (int) filemtime(__DIR__ . '/../' . $file);
    $title = e($title);
    return '<button type="button" class="' . e($buttonClass) . '" data-tutorial-open title="Tutorial: how to use ' . $title . '" aria-label="Tutorial: how to use ' . $title . '">'
        . '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M9.6 9.3a2.5 2.5 0 1 1 3.4 2.3c-.6.3-1 .8-1 1.5v.4M12 16.8v.1"/></svg><span>Tutorial</span></button>'
        . '<dialog class="tutorial-dialog' . ($portrait ? ' is-portrait' : '') . '" data-tutorial aria-label="Tutorial: ' . $title . '">'
        . '<header><span class="tutorial-badge">Tutorial</span><strong>' . $title . '</strong><button type="button" class="tutorial-close" data-tutorial-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>'
        . '<video controls playsinline preload="none" data-src="' . $src . '"></video>'
        . '<p>Watch how this page works, step by step. Sound effects only, no narration.</p>'
        . '</dialog>'
        . '<script>(() => { const button = document.currentScript.parentElement.querySelector("[data-tutorial-open]") || document.querySelector("[data-tutorial-open]");'
        . ' const dialog = document.querySelector("[data-tutorial]"); if (!button || !dialog) return; const video = dialog.querySelector("video");'
        . ' button.addEventListener("click", () => { if (!video.src) video.src = video.dataset.src; dialog.showModal(); video.currentTime = 0; video.play().catch(() => {}); });'
        . ' const close = () => { video.pause(); dialog.close(); };'
        . ' dialog.querySelector("[data-tutorial-close]").addEventListener("click", close);'
        . ' dialog.addEventListener("click", (event) => { if (event.target === dialog) close(); });'
        . ' dialog.addEventListener("close", () => video.pause()); })();</script>';
}
