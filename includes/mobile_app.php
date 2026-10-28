<?php
/**
 * The Android app (a WebView of the user portal) offered as a download from this site.
 *
 * An administrator uploads the signed APK on Advanced settings. It is kept in uploads/app/, which campus-deploy and
 * git both leave alone, so a new code deploy never removes it. People get it from download.php (public): the file is
 * sent by PHP with the Android package type, so it needs no server config, and direct links to the folder are refused.
 */

const MOBILE_APP_FILE = 'campus-presense.apk';
const MOBILE_APP_MAX_BYTES = 150 * 1024 * 1024;
const MOBILE_APP_NOTES_MAX = 500;

/** Where the APK and its details live (tests point this somewhere else). */
function mobile_app_dir(): string
{
    return $GLOBALS['mobile_app_dir_override'] ?? dirname(__DIR__) . '/uploads/app';
}

/**
 * The release on offer, or null when none was uploaded:
 * ['version', 'notes', 'size', 'sha256', 'uploaded_at' (Y-m-d H:i:s), 'uploaded_by', 'path'].
 */
function mobile_app_release(): ?array
{
    $path = mobile_app_dir() . '/' . MOBILE_APP_FILE;
    if (!is_file($path)) return null;
    $meta = json_decode((string) @file_get_contents(mobile_app_dir() . '/release.json'), true);
    if (!is_array($meta)) $meta = [];
    // Copied in by hand (no details saved, or a different file): fill them in from the file itself, once.
    if (($meta['size'] ?? null) !== filesize($path) || !preg_match('/^[0-9a-f]{64}$/', (string) ($meta['sha256'] ?? ''))) {
        $meta = ['version' => (string) ($meta['version'] ?? ''), 'notes' => (string) ($meta['notes'] ?? ''), 'size' => filesize($path), 'sha256' => hash_file('sha256', $path), 'uploaded_at' => date('Y-m-d H:i:s', filemtime($path)), 'uploaded_by' => (string) ($meta['uploaded_by'] ?? '')];
        @file_put_contents(mobile_app_dir() . '/release.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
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
function mobile_app_save(string $tmpPath, string $originalName, int $uploadError, string $version, string $notes, string $uploadedBy): array
{
    if ($uploadError === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Choose the APK file first.');
    if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) throw new RuntimeException('The file is larger than this server accepts (' . mobile_app_size_text(mobile_app_upload_limit()) . '). Raise upload_max_filesize and post_max_size, or copy the file to the server by hand.');
    if ($uploadError !== UPLOAD_ERR_OK || !is_file($tmpPath)) throw new RuntimeException('The upload did not finish. Try again.');
    $version = trim($version);
    if (!preg_match('/^[0-9A-Za-z][0-9A-Za-z.\- ]{0,19}$/', $version)) throw new RuntimeException('Enter the version, for example 1.0.3.');
    $notes = trim(str_replace("\r\n", "\n", $notes));
    if (mb_strlen($notes) > MOBILE_APP_NOTES_MAX) throw new RuntimeException('Keep "What\'s new" under ' . MOBILE_APP_NOTES_MAX . ' characters.');
    if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'apk') throw new RuntimeException('Choose an .apk file (Android Studio: Build → Generate Signed Bundle / APK → APK).');
    $size = (int) filesize($tmpPath);
    if ($size < 1024 || $size > MOBILE_APP_MAX_BYTES) throw new RuntimeException('That file is not a usable APK (size ' . mobile_app_size_text($size) . ').');
    // An APK is a zip archive with an Android manifest inside.
    $handle = fopen($tmpPath, 'rb');
    $magic = $handle ? (string) fread($handle, 4) : '';
    if ($handle) fclose($handle);
    if ($magic !== "PK\x03\x04") throw new RuntimeException('That file is not an APK.');
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        $opened = $zip->open($tmpPath, ZipArchive::RDONLY) === true;
        $hasManifest = $opened && $zip->locateName('AndroidManifest.xml') !== false;
        if ($opened) $zip->close();
        if (!$hasManifest) throw new RuntimeException('That file is not an Android app (no AndroidManifest.xml inside).');
    }

    $dir = mobile_app_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new RuntimeException('The server could not create uploads/app/. Check its folder permissions.');
    mobile_app_protect_dir($dir);
    // Copy beside the old file, then swap, so a download in progress never gets half a file.
    $staging = $dir . '/.incoming-' . bin2hex(random_bytes(6));
    if (!@copy($tmpPath, $staging)) throw new RuntimeException('The server could not save the file. Check the permissions of uploads/app/.');
    if (!@rename($staging, $dir . '/' . MOBILE_APP_FILE)) {
        @unlink($staging);
        throw new RuntimeException('The server could not replace the old APK. Try again.');
    }
    $meta = ['version' => $version, 'notes' => $notes, 'size' => $size, 'sha256' => hash_file('sha256', $dir . '/' . MOBILE_APP_FILE), 'uploaded_at' => date('Y-m-d H:i:s'), 'uploaded_by' => $uploadedBy];
    file_put_contents($dir . '/release.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    return mobile_app_release();
}

/** Stops the download offer (the website keeps working). */
function mobile_app_remove(): void
{
    @unlink(mobile_app_dir() . '/' . MOBILE_APP_FILE);
    @unlink(mobile_app_dir() . '/release.json');
}

/** Files here are only handed out by download.php; no listing and no direct links (the folder is outside git and deploys). */
function mobile_app_protect_dir(string $dir): void
{
    if (is_file($dir . '/.htaccess')) return;
    @file_put_contents($dir . '/.htaccess', "# Written by includes/mobile_app.php: the APK is sent by download.php.\nOptions -Indexes\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n");
}

/** Sends the APK as a download and stops (download.php?get=apk). */
function mobile_app_send(array $release): void
{
    while (ob_get_level() > 0) ob_end_clean();
    $name = 'campus-presense' . ($release['version'] !== '' ? '-' . preg_replace('/[^0-9A-Za-z.\-]/', '', $release['version']) : '') . '.apk';
    header('Content-Type: application/vnd.android.package-archive');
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
