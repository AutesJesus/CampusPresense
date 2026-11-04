<?php
/**
 * The apps offered as downloads from this site:
 *   android  the user app (a WebView of the user portal), an APK, on download.php
 *   windows  the Campus Presence Staff app for Windows, on download_windows.php. One .exe: its file name picks the
 *            mode, so the same upload is handed out as "...Staff Setup.exe" (installs) and "...Staff Portable.exe".
 *
 * An administrator uploads them on Advanced settings. They are kept in uploads/app/, which campus-deploy and git both
 * leave alone, so a code deploy never removes them. PHP sends the files, so they need no server config, and direct
 * links to the folder are refused.
 */

const MOBILE_APPS = [
    'android' => ['file' => 'campus-presense.apk', 'meta' => 'release.json', 'ext' => 'apk', 'label' => 'Android app'],
    'windows' => ['file' => 'campus-presense-staff.exe', 'meta' => 'release-windows.json', 'ext' => 'exe', 'label' => 'Windows staff app'],
];
const MOBILE_APP_FILE = 'campus-presense.apk';
const MOBILE_APP_MAX_BYTES = 150 * 1024 * 1024;
const MOBILE_APP_NOTES_MAX = 500;
// What people download for each way of running the Windows app (the app reads its own file name).
const WINDOWS_APP_NAMES = ['setup' => 'Campus Presence Staff Setup.exe', 'portable' => 'Campus Presence Staff Portable.exe'];

/** Where the apps and their details live (tests point this somewhere else). */
function mobile_app_dir(): string
{
    return $GLOBALS['mobile_app_dir_override'] ?? dirname(__DIR__) . '/uploads/app';
}

/**
 * The release on offer, or null when none was uploaded:
 * ['version', 'notes', 'size', 'sha256', 'uploaded_at' (Y-m-d H:i:s), 'uploaded_by', 'path'].
 */
function mobile_app_release(string $kind = 'android'): ?array
{
    $app = MOBILE_APPS[$kind];
    $path = mobile_app_dir() . '/' . $app['file'];
    if (!is_file($path)) return null;
    $metaPath = mobile_app_dir() . '/' . $app['meta'];
    $meta = json_decode((string) @file_get_contents($metaPath), true);
    if (!is_array($meta)) $meta = [];
    // Copied in by hand (no details saved, or a different file): fill them in from the file itself, once.
    if (($meta['size'] ?? null) !== filesize($path) || !preg_match('/^[0-9a-f]{64}$/', (string) ($meta['sha256'] ?? ''))) {
        $meta = ['version' => (string) ($meta['version'] ?? ''), 'notes' => (string) ($meta['notes'] ?? ''), 'size' => filesize($path), 'sha256' => hash_file('sha256', $path), 'uploaded_at' => date('Y-m-d H:i:s', filemtime($path)), 'uploaded_by' => (string) ($meta['uploaded_by'] ?? '')];
        @file_put_contents($metaPath, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
    return [
        'version' => (string) ($meta['version'] ?? ''),
        'notes' => (string) ($meta['notes'] ?? ''),
        'size' => (int) $meta['size'],
        'sha256' => (string) $meta['sha256'],
        'uploaded_at' => (string) ($meta['uploaded_at'] ?? ''),
        'uploaded_by' => (string) ($meta['uploaded_by'] ?? ''),
        'path' => $path,
    ];
}

/** "12.4 MB". */
function mobile_app_size_text(int $bytes): string
{
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
}

/** The largest file this server accepts in one upload (the smaller of PHP's two limits). */
function mobile_app_upload_limit(): int
{
    $bytes = static function (string $value): int {
        $value = trim($value);
        if ($value === '' || $value === '-1' || $value === '0') return PHP_INT_MAX;
        $number = (float) $value;
        return (int) match (strtolower(substr($value, -1))) { 'g' => $number * 1073741824, 'm' => $number * 1048576, 'k' => $number * 1024, default => $number };
    };
    return min($bytes((string) ini_get('upload_max_filesize')), $bytes((string) ini_get('post_max_size')), MOBILE_APP_MAX_BYTES);
}

/** Checks an uploaded file and makes it the release on offer. Throws RuntimeException with a message for the admin. */
function mobile_app_save(string $tmpPath, string $originalName, int $uploadError, string $version, string $notes, string $uploadedBy, string $kind = 'android'): array
{
    $app = MOBILE_APPS[$kind];
    $isApk = $app['ext'] === 'apk';
    if ($uploadError === UPLOAD_ERR_NO_FILE) throw new RuntimeException($isApk ? 'Choose the APK file first.' : 'Choose the .exe file first.');
    if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) throw new RuntimeException('The file is larger than this server accepts (' . mobile_app_size_text(mobile_app_upload_limit()) . '). Raise upload_max_filesize and post_max_size, or copy the file to the server by hand.');
    if ($uploadError !== UPLOAD_ERR_OK || !is_file($tmpPath)) throw new RuntimeException('The upload did not finish. Try again.');
    $version = trim($version);
    if (!preg_match('/^[0-9A-Za-z][0-9A-Za-z.\- ]{0,19}$/', $version)) throw new RuntimeException('Enter the version, for example 1.0.3.');
    $notes = trim(str_replace("\r\n", "\n", $notes));
    if (mb_strlen($notes) > MOBILE_APP_NOTES_MAX) throw new RuntimeException('Keep "What\'s new" under ' . MOBILE_APP_NOTES_MAX . ' characters.');
    if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== $app['ext']) {
        throw new RuntimeException($isApk ? 'Choose an .apk file (Android Studio: Build → Generate Signed Bundle / APK → APK).' : 'Choose the .exe file (either "Campus Presence Staff Setup.exe" or "...Portable.exe": they are the same program).');
    }
    $size = (int) filesize($tmpPath);
    if ($size < 1024 || $size > MOBILE_APP_MAX_BYTES) throw new RuntimeException('That file is not a usable app (size ' . mobile_app_size_text($size) . ').');
    $handle = fopen($tmpPath, 'rb');
    $head = $handle ? (string) fread($handle, 4096) : '';
    if ($handle) fclose($handle);
    if ($isApk) {
        // An APK is a zip archive with an Android manifest inside.
        if (substr($head, 0, 4) !== "PK\x03\x04") throw new RuntimeException('That file is not an APK.');
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            $opened = $zip->open($tmpPath, ZipArchive::RDONLY) === true;
            $hasManifest = $opened && $zip->locateName('AndroidManifest.xml') !== false;
            if ($opened) $zip->close();
            if (!$hasManifest) throw new RuntimeException('That file is not an Android app (no AndroidManifest.xml inside).');
        }
    } else {
        // A Windows program: "MZ", then a pointer to the "PE" header.
        $peAt = strlen($head) >= 64 ? unpack('V', substr($head, 60, 4))[1] : 0;
        if (substr($head, 0, 2) !== 'MZ' || $peAt < 64 || $peAt > 4000 || substr($head, $peAt, 4) !== "PE\0\0") throw new RuntimeException('That file is not a Windows program.');
    }

    $dir = mobile_app_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new RuntimeException('The server could not create uploads/app/. Check its folder permissions.');
    mobile_app_protect_dir($dir);
    // Copy beside the old file, then swap, so a download in progress never gets half a file.
    $staging = $dir . '/.incoming-' . bin2hex(random_bytes(6));
    if (!@copy($tmpPath, $staging)) throw new RuntimeException('The server could not save the file. Check the permissions of uploads/app/.');
    if (!@rename($staging, $dir . '/' . $app['file'])) {
        @unlink($staging);
        throw new RuntimeException('The server could not replace the old file. Try again.');
    }
    $meta = ['version' => $version, 'notes' => $notes, 'size' => $size, 'sha256' => hash_file('sha256', $dir . '/' . $app['file']), 'uploaded_at' => date('Y-m-d H:i:s'), 'uploaded_by' => $uploadedBy];
    file_put_contents($dir . '/' . $app['meta'], json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    return mobile_app_release($kind);
}

/** Stops the download offer (the website keeps working). */
function mobile_app_remove(string $kind = 'android'): void
{
    @unlink(mobile_app_dir() . '/' . MOBILE_APPS[$kind]['file']);
    @unlink(mobile_app_dir() . '/' . MOBILE_APPS[$kind]['meta']);
}

/** Files here are only handed out by the download pages; no listing and no direct links (the folder is outside git and deploys). */
function mobile_app_protect_dir(string $dir): void
{
    if (is_file($dir . '/.htaccess')) return;
    @file_put_contents($dir . '/.htaccess', "# Written by includes/mobile_app.php: the apps are sent by download.php and download_windows.php.\nOptions -Indexes\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n");
}

/** Sends the APK as a download and stops (download.php?get=apk). */
function mobile_app_send(array $release): void
{
    $name = 'campus-presense' . ($release['version'] !== '' ? '-' . preg_replace('/[^0-9A-Za-z.\-]/', '', $release['version']) : '') . '.apk';
    mobile_app_stream($release, $name, 'application/vnd.android.package-archive');
}

/** Sends the Windows app under the name that picks its mode ('setup' or 'portable') and stops. */
function windows_app_send(array $release, string $variant): void
{
    mobile_app_stream($release, WINDOWS_APP_NAMES[$variant] ?? WINDOWS_APP_NAMES['setup'], 'application/vnd.microsoft.portable-executable');
}

function mobile_app_stream(array $release, string $name, string $type): void
{
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: ' . $type);
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . $release['size']);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-cache');
    readfile($release['path']);
    exit;
}

/** iPhone and iPad cannot install an APK, so they are not offered one. */
function mobile_app_is_ios(): bool
{
    return (bool) preg_match('/iPhone|iPad|iPod/i', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
}

/** The "Get the app" bar on the web portal: an app is on offer, not inside the app, not an iPhone, not dismissed. */
function mobile_app_banner_due(): bool
{
    return !is_user_app() && !mobile_app_is_ios() && empty($_COOKIE['cp_app_banner_off']) && mobile_app_release() !== null;
}

/** The installed Android app's version, from its browser name ("CampusPresenseUser/1.10"), or null if it doesn't say. */
function user_app_version(): ?string
{
    return preg_match('~CampusPresenseUser/([0-9][0-9A-Za-z.\-]{0,19})~', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), $m) ? $m[1] : null;
}

/** Cookie that hides the "Update available" bar for one release (a newer upload shows it again). */
function app_update_cookie(string $version): string
{
    return 'cp_app_update_off_' . preg_replace('/[^0-9A-Za-z]/', '_', $version);
}

/**
 * The newer release to offer inside the Android app ("Your app is out of date"), or null: the app says its version
 * and an Android release is uploaded with a higher version. The bar can't be dismissed: it stays until they update.
 */
function app_update_due(): ?array
{
    $installed = user_app_version();
    $release = $installed !== null ? mobile_app_release('android') : null;
    if (!$release || $release['version'] === '' || version_compare($release['version'], $installed, '<=')) return null;
    return $release + ['installed' => $installed];
}

/** A Windows browser (the staff app runs on Windows only). */
function windows_app_is_windows(): bool
{
    return str_contains((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 'Windows NT');
}

/** The "Get the Windows app" bar in the staff console: on offer, in a Windows browser, not the app itself, not dismissed. */
function windows_app_banner_due(): bool
{
    return !is_staff_app() && windows_app_is_windows() && empty($_COOKIE['cp_staff_app_banner_off']) && mobile_app_release('windows') !== null;
}

/**
 * "Get the app" buttons for the sign-in pages: Android (user app) and Windows (staff app), each opening its download
 * page. Only apps that are on offer; none inside either app; no Android button on an iPhone. $staffFirst on the
 * staff sign-in. $base is the path to the site root ('' or '../').
 */
function app_download_buttons(string $base = '', bool $staffFirst = false): string
{
    if (is_user_app() || is_staff_app()) return '';
    $buttons = [];
    if (!mobile_app_is_ios() && mobile_app_release('android')) {
        $buttons['android'] = '<a class="auth-app" href="' . e($base) . 'download.php"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17.6 9.48 19.44 6.3a.38.38 0 0 0-.66-.38l-1.86 3.22a11.5 11.5 0 0 0-9.84 0L5.22 5.92a.38.38 0 0 0-.66.38L6.4 9.48A10.8 10.8 0 0 0 1 18h22a10.8 10.8 0 0 0-5.4-8.52ZM7 15.25a1.25 1.25 0 1 1 0-2.5 1.25 1.25 0 0 1 0 2.5Zm10 0a1.25 1.25 0 1 1 0-2.5 1.25 1.25 0 0 1 0 2.5Z"/></svg><span><small>Get the app for</small><strong>Android</strong></span></a>';
    }
    if (mobile_app_release('windows')) {
        $buttons['windows'] = '<a class="auth-app" href="' . e($base) . 'download_windows.php"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5.1 10.4 4v7.1H3Zm8.4-1.2L21 2.5v8.6h-9.6ZM3 12.9h7.4V20L3 18.9Zm8.4 0H21v8.6l-9.6-1.4Z"/></svg><span><small>Staff app for</small><strong>Windows</strong></span></a>';
    }
    if (!$buttons) return '';
    if ($staffFirst) krsort($buttons);
    return '<div class="auth-apps"><div class="auth-divider"><span>Get the app</span></div><div class="auth-apps-row' . (count($buttons) === 1 ? ' is-single' : '') . '">' . implode('', $buttons) . '</div></div>';
}

/** The dismissible "Get the app" bar at the top of a portal. "Not now" sets $cookie for $days days on this browser. */
function app_banner(string $cookie, string $href, string $title, string $text, string $iconPath, string $linkLabel = 'Get the app', int $days = 30, bool $dismissable = true): string
{
    return '<div class="app-banner" role="region" aria-label="' . e($title) . '" data-app-banner="' . e($cookie) . '" data-app-banner-days="' . $days . '">'
        . '<span class="app-banner-icon" aria-hidden="true"><svg viewBox="0 0 24 24">' . $iconPath . '</svg></span>'
        . '<p><strong>' . e($title) . '</strong><span>' . e($text) . '</span></p>'
        . '<a class="app-banner-link" href="' . e($href) . '">' . e($linkLabel) . '</a>'
        . (!$dismissable ? '' : '<button type="button" class="app-banner-close" data-app-banner-close aria-label="Not now" title="Not now"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>')
        . "<script>if (!window.campusAppBanner) { window.campusAppBanner = true; document.addEventListener('click', (event) => { if (!event.target.closest('[data-app-banner-close]')) return; const banner = event.target.closest('[data-app-banner]'); document.cookie = banner.dataset.appBanner + '=1; max-age=' + (Number(banner.dataset.appBannerDays) || 30) * 86400 + '; path=/; SameSite=Lax'; banner.classList.add('is-leaving'); setTimeout(() => banner.remove(), 220); }); }</script>"
        . '</div>';
}

/**
 * The thank-you that opens when someone presses a download button (links marked data-app-download): the file still
 * downloads; this thanks them for testing the capstone and says what to do next. $steps: short next-step lines (HTML).
 */
function app_download_thanks(array $steps, string $guideHref, string $guideLabel): string
{
    $items = implode('', array_map(static fn(string $step): string => '<li>' . $step . '</li>', $steps));
    return '<dialog class="dl-thanks" id="dl-thanks" aria-labelledby="dl-thanks-title">'
        . '<span class="dl-thanks-mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 20.5s-7.5-4.6-7.5-10.2A4.3 4.3 0 0 1 12 7.4a4.3 4.3 0 0 1 7.5 2.9c0 5.6-7.5 10.2-7.5 10.2Z"/></svg></span>'
        . '<h2 id="dl-thanks-title">Thank you for downloading!</h2>'
        . '<p class="dl-thanks-lead">You\'re one of the first people trying Campus Presence, our capstone project at EVSU – Ormoc City Campus. '
        . 'Thank you for giving it your time: every tester helps us find what to fix and make it better for everyone on campus.</p>'
        . '<p class="dl-thanks-sub">Your download has started. Next:</p><ol class="dl-thanks-steps">' . $items . '</ol>'
        . '<p class="dl-thanks-sub">After using it for a while, please tell us how it went with <b>Rate Campus Presence</b> in the menu. It takes about two minutes.</p>'
        . '<div class="dl-thanks-actions"><a class="dl-button is-quiet" href="' . e($guideHref) . '" data-thanks-close>' . e($guideLabel) . '</a><button type="button" class="dl-button" data-thanks-close>Got it</button></div>'
        . '</dialog>'
        . "<script>(() => { const dialog = document.getElementById('dl-thanks'); if (!dialog || !dialog.showModal) return;"
        . " document.querySelectorAll('[data-app-download]').forEach((link) => link.addEventListener('click', () => setTimeout(() => { if (!dialog.open) dialog.showModal(); }, 350)));"
        . " dialog.addEventListener('click', (event) => { if (event.target === dialog || event.target.closest('[data-thanks-close]')) dialog.close(); }); })();</script>";
}

/**
 * The welcome choice after signing up (register.php marks the new account; the portal shows it once, on the web):
 * get the Android app, or carry on with the web version (a preview with fewer features). Empty when it isn't due.
 */
function app_choice_dialog(string $firstName): string
{
    $due = (int) ($_SESSION['app_choice_for'] ?? 0);
    if ($due === 0 || $due !== (int) (current_user()['id'] ?? 0)) return '';
    unset($_SESSION['app_choice_for']);
    if (is_user_app() || mobile_app_is_ios() || !mobile_app_release()) return '';
    $GLOBALS['app_choice_shown'] = true;
    $check = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>';
    $minus = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 12h12"/></svg>';
    $line = static fn(string $icon, string $text, string $class = ''): string => '<li' . ($class !== '' ? ' class="' . $class . '"' : '') . '>' . $icon . '<span>' . $text . '</span></li>';
    return '<dialog class="dl-thanks app-choice" id="app-choice" aria-labelledby="app-choice-title">'
        . '<span class="dl-thanks-mark" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="6" y="2.5" width="12" height="19" rx="2.5" fill="none" stroke="currentColor" stroke-width="2"/><path d="M10.5 18.5h3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>'
        . '<h2 id="app-choice-title" tabindex="-1">Welcome to Campus Presence' . ($firstName !== '' ? ', ' . e($firstName) : '') . '!</h2>'
        . '<p class="dl-thanks-lead">Your account is ready. For the best experience, get the Android app, or keep using the web version.</p>'
        . '<div class="app-choice-options">'
        . '<div class="app-choice-option is-main"><span class="dl-choice-tag">Recommended</span><strong>Android app</strong><ul>'
        . $line($check, 'Campus alerts and emergencies as phone notifications')
        . $line($check, '"Count me on campus" from your phone\'s location')
        . $line($check, 'Stays signed in; ID and map one tap away')
        . '</ul><a class="dl-button" href="../download.php">Get the app</a></div>'
        . '<div class="app-choice-option"><span class="dl-choice-tag is-preview">Preview</span><strong>Web version</strong><ul>'
        . $line($check, 'Your attendance, campus ID, map and hotlines')
        . $line($minus, 'No phone notifications (alerts come by email and the bell)', 'is-limited')
        . $line($minus, 'Not counted on campus automatically', 'is-limited')
        . '</ul><button type="button" class="dl-button is-quiet" data-app-choice-web>Use the web version</button></div>'
        . '</div>'
        . '<p class="app-choice-foot">You can get the app any time from the sign-in page.</p>'
        . '</dialog>'
        . "<script>(() => { const dialog = document.getElementById('app-choice'); if (!dialog || !dialog.showModal) return; dialog.showModal(); dialog.querySelector('h2').focus();"
        . " dialog.addEventListener('click', (event) => { if (!event.target.closest('[data-app-choice-web]')) return;"
        . " document.cookie = 'cp_app_banner_off=1; max-age=2592000; path=/; SameSite=Lax'; dialog.close(); }); })();</script>";
}

/** A student's or employee's theme: what they picked in Profile, otherwise dark in the phone app and light in a browser. */
function user_ui_theme(?string $saved): string
{
    return in_array($saved, ['light', 'dark'], true) ? $saved : (is_user_app() ? 'dark' : 'light');
}

/**
 * The phone app's location guide: please set location to "Allow all the time" for the pilot, with the Android
 * screen to look for and why it is safe. Shown once per phone (remembered on the device) and again from Profile >
 * Count me on campus ("How to allow location"). Phone app only.
 */
function location_guide_dialog(string $base = '../'): string
{
    if (!is_user_app()) return '';
    $image = 'assets/img/install/location-allow-all.jpg';
    $src = e($base . $image) . '?v=' . (int) @filemtime(__DIR__ . '/../' . $image);
    $point = static fn(string $icon, string $title, string $text): string => '<li><span class="location-guide-icon" aria-hidden="true"><svg viewBox="0 0 24 24">' . $icon . '</svg></span><span><strong>' . $title . '</strong>' . $text . '</span></li>';
    return '<dialog class="location-guide" id="location-guide" aria-labelledby="location-guide-title">'
        . '<div class="location-guide-body">'
        . '<p class="location-guide-kicker">One small favour for the pilot</p>'
        . '<h2 id="location-guide-title">Please allow location "all the time"</h2>'
        . '<p class="location-guide-lead">To record your time on campus accurately, please set Campus Presence\'s location permission to <b>Allow all the time</b>, and keep the app on your phone for about a week while we test it. Thank you!</p>'
        . '<figure class="location-guide-shot"><img src="' . $src . '" alt="Android\'s Location permission screen for Campus Presence, with Allow all the time selected" loading="lazy">'
        . '<figcaption>Phone <b>Settings</b> › <b>Apps</b> › <b>Campus Presence</b> › <b>Permissions</b> › <b>Location</b> › <b>Allow all the time</b></figcaption></figure>'
        . '<ul class="location-guide-points">'
        . $point('<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/>', 'Your location stays private.', ' Your exact location never leaves your phone. We only learn whether you\'re inside or outside the campus.')
        . $point('<path d="M12 21s-6.5-5.6-6.5-11a6.5 6.5 0 0 1 13 0c0 5.4-6.5 11-6.5 11Z"/><circle cx="12" cy="10" r="2.4"/>', 'It only counts you on campus.', ' The check is only about the campus fence. When you\'re away, it simply notes that you\'re off campus, nothing more.')
        . $point('<circle cx="12" cy="12" r="9"/><path d="M9 12h6"/>', 'You\'re in control.', ' Turn it off anytime in Profile › Count me on campus.')
        . '</ul>'
        . '<div class="location-guide-actions"><button type="button" class="btn-outline" data-location-guide-close>Maybe later</button><button type="button" data-location-guide-ok autofocus>Got it</button></div>'
        . '</div></dialog>'
        // window.campusLocationGuide(then): opens the guide; "Continue" runs then() (e.g. turning Count me on campus
        // on, which is when Android asks for location), "Maybe later" does not. Also opens once on its own per phone.
        . '<script>(() => { const guide = document.getElementById(\'location-guide\'); if (!guide) return;'
        . ' const ok = guide.querySelector(\'[data-location-guide-ok]\'); let after = null;'
        . ' const seen = () => { try { localStorage.setItem(\'cp-location-guide\', \'1\'); } catch (_) {} };'
        . ' const close = (go) => { seen(); guide.close(); const next = after; after = null; if (go && next) next(); };'
        . ' window.campusLocationGuide = (then) => { after = then || null; ok.textContent = then ? \'Continue\' : \'Got it\'; guide.showModal(); };'
        . ' ok.addEventListener(\'click\', () => close(true));'
        . ' guide.querySelector(\'[data-location-guide-close]\').addEventListener(\'click\', () => close(false));'
        . ' guide.addEventListener(\'click\', (event) => { if (event.target === guide) close(false); });'
        . ' guide.addEventListener(\'cancel\', () => { seen(); after = null; });'
        . ' document.addEventListener(\'click\', (event) => { if (event.target.closest(\'[data-location-guide]\')) { event.preventDefault(); window.campusLocationGuide(); } });'
        . ' let shown = false; try { shown = localStorage.getItem(\'cp-location-guide\') === \'1\'; } catch (_) { shown = true; }'
        . ' if (!shown) setTimeout(() => { if (!document.querySelector(\'dialog[open]\')) window.campusLocationGuide(); }, 900); })();</script>';
}
