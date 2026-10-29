<?php
/**
 * Terms and Conditions, Privacy Notice and About: the version people accept at sign-up, the team, and the
 * popup that shows all three (legal_dialog()). Change LEGAL_VERSION whenever either document changes meaningfully.
 */

const LEGAL_VERSION = '2026-10-28';
const LEGAL_UPDATED = 'October 27, 2026';

/** The capstone team shown on the About page. */
const PROJECT_TEAM = [
    ['key' => 'leader', 'name' => 'Cyrel Nieva', 'role' => 'Project Leader & QA', 'email' => 'cyrel.nieva@evsu.edu.ph'],
    ['key' => 'developer', 'name' => 'Jesus Autes', 'role' => 'Lead Programmer / Developer', 'email' => 'jesus.autes@evsu.edu.ph'],
    ['key' => 'designer', 'name' => 'Sidnhy Aviles Tuazon', 'role' => 'UX/UI Designer & Tester', 'email' => 'sidnhy.tuazon@evsu.edu.ph'],
];
const PROJECT_ADVISER = ['key' => 'adviser', 'name' => 'Joseph Jaymel Morpos', 'role' => 'Capstone Project Adviser'];
/** Team ANT-TEKK's ant (assets/img/ant-tekk-mark.svg), inline so it follows the theme colour (currentColor). */
function ant_tekk_mark(): string
{
    return '<svg viewBox="0 0 64 64" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">'
        . '<path d="M29.5 10.5 26 5.5l-4-1M34.5 10.5 38 5.5l4-1M28.5 24 21 19l-4.5 1M28 28h-9.5l-4 3.5M28.5 32 22 38l-1 5.5M35.5 24 43 19l4.5 1M36 28h9.5l4 3.5M35.5 32 42 38l1 5.5"/></g>'
        . '<g fill="currentColor"><circle cx="32" cy="14.5" r="5"/><ellipse cx="32" cy="28" rx="4.2" ry="6"/><ellipse cx="32" cy="46" rx="8" ry="11"/></g>'
        . '<path d="M32 38v8.5l-3.5 3.5M32 46.5l3.5 3.5" fill="none" stroke="var(--surface, #fff)" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>'
        . '<g fill="var(--surface, #fff)"><circle cx="28.5" cy="50" r="1.4"/><circle cx="35.5" cy="50" r="1.4"/><circle cx="32" cy="38" r="1.4"/></g></svg>';
}
/** Where team photos are stored (tests point this at a temporary folder). */
function team_photo_dir(): string
{
    return $GLOBALS['team_photo_dir'] ?? __DIR__ . '/../uploads/team';
}

/** Every About-page person keyed by photo key (team members and the adviser). */
function team_photo_keys(): array
{
    return array_merge(array_column(PROJECT_TEAM, 'key'), [PROJECT_ADVISER['key']]);
}

/** The person's photo URL (relative to the site root, cache-busted), or null when they have none. */
function team_photo_url(string $key): ?string
{
    foreach (['jpg', 'png', 'webp'] as $extension) {
        $file = team_photo_dir() . "/{$key}.{$extension}";
        if (is_file($file)) return "uploads/team/{$key}.{$extension}?v=" . filemtime($file);
    }
    return null;
}

/** Only an active administrator (checked against the database, not just the session) may change team photos. */
function team_photo_editor(mysqli $conn): bool
{
    $adminId = (int) (current_admin()['id'] ?? 0);
    if ($adminId <= 0) return false;
    $stmt = $conn->prepare('SELECT role, is_active FROM admins WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    $account = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $account && !empty($account['is_active']) && $account['role'] === 'admin';
}

/** Removes any saved photo for this person. */
function team_photo_delete(string $key): void
{
    foreach (['jpg', 'png', 'webp'] as $extension) {
        $file = team_photo_dir() . "/{$key}.{$extension}";
        if (is_file($file)) @unlink($file);
    }
}

/** Saves an uploaded JPG/PNG/WebP (max 5 MB) as this person's photo, replacing the old one. */
function team_photo_save(string $key, array $upload): void
{
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || ($upload['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new RuntimeException('Photos must be 5 MB or smaller.');
    }
    $mime = (@getimagesize($upload['tmp_name']))['mime'] ?? '';
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime])) {
        throw new RuntimeException('Choose a JPG, PNG or WebP image.');
    }
    if (!is_dir(team_photo_dir()) && !mkdir(team_photo_dir(), 0755, true) && !is_dir(team_photo_dir())) {
        throw new RuntimeException('The photo could not be saved.');
    }
    $target = team_photo_dir() . "/{$key}." . $extensions[$mime];
    $temporary = $target . '.uploading';
    $moved = is_uploaded_file($upload['tmp_name']) ? move_uploaded_file($upload['tmp_name'], $temporary) : (PHP_SAPI === 'cli' && copy($upload['tmp_name'], $temporary));
    if (!$moved) {
        throw new RuntimeException('The photo could not be saved.');
    }
    team_photo_delete($key);
    rename($temporary, $target);
}

/** "© 2026 Campus Presense · All rights reserved" line used at the bottom of public pages. */
function project_copyright(): string
{
    return '© ' . date('Y') . ' Campus Presense. All rights reserved.';
}

/**
 * The Terms / Privacy / About popup. Call once near the end of a page; $base is the path back to the site
 * root ('' or '../'). Links with data-info-open="terms|privacy|about" open it on that tab.
 */
function legal_dialog(string $base = ''): void
{
    global $conn;
    if (!empty($GLOBALS['legal_dialog_rendered'])) return;
    $GLOBALS['legal_dialog_rendered'] = true;
    $canEditPhotos = team_photo_editor($conn);
    // After an administrator changes a team photo, the popup reopens on About with the result.
    $notice = $canEditPhotos ? ($_SESSION['about_notice'] ?? null) : null;
    unset($_SESSION['about_notice']);
    $returnTo = (string) ($_SERVER['REQUEST_URI'] ?? '');
    include __DIR__ . '/legal/dialog.php';
}

/** "Terms · Privacy · About" links that open the popup (the href is the fallback page). */
function legal_links(string $base = '', bool $short = false): string
{
    $labels = $short ? ['terms' => 'Terms', 'privacy' => 'Privacy', 'about' => 'About'] : ['terms' => 'Terms and Conditions', 'privacy' => 'Privacy Notice', 'about' => 'About'];
    $links = [];
    foreach ($labels as $tab => $label) {
        $links[] = '<a href="' . e($base . $tab) . '.php" data-info-open="' . $tab . '">' . e($label) . '</a>';
    }
    return implode(' · ', $links);
}

/** Where the old terms.php / privacy.php / about.php addresses send people, with the popup opened on $tab. */
function legal_popup_home(string $tab): string
{
    if (current_admin()) return 'admin/settings.php#' . $tab;
    if (current_user()) return 'user/dashboard.php#' . $tab;
    return 'login.php#' . $tab;
}

/** A same-site path to return to after a photo change (anything else falls back to $fallback). */
function legal_safe_return(string $path, string $fallback): string
{
    return preg_match('#^/(?![/\\\\])[^\s\\\\]*$#', $path) ? $path : $fallback;
}

