<?php
// Checks the Android app download (includes/mobile_app.php): the file checks on upload, the release details, the
// public download page, the "Get the app" bar on the web portal and the admin card. Files go to a temporary folder,
// never uploads/app/; database rows are rolled back.
// Usage: php tests/mobile_app.php            (runs every scenario in its own process)
//        php tests/mobile_app.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['theme_dark_in_app_by_default', 'none_without_file', 'rejects_bad_files', 'saves_and_describes', 'hand_copied_file', 'remove', 'download_page_offers_file', 'download_page_without_file', 'download_page_iphone', 'banner_on_web_portal', 'banner_hidden_in_app_or_dismissed', 'admin_card',
    'windows_rejects_non_programs', 'windows_saves_separately', 'windows_page_offers_both', 'windows_page_without_file', 'sign_in_buttons', 'sign_in_buttons_hidden', 'staff_console_bar',
    'welcome_choice_after_sign_up', 'welcome_choice_not_due', 'update_bar_in_older_app', 'update_bar_not_due', 'download_page_offers_update', 'download_page_up_to_date'];
$scenario = $argv[1] ?? null;

if ($scenario === null) {
    $failed = 0;
    foreach ($scenarios as $name) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($name) . ' 2>&1', $output, $code);
        $line = trim(implode(' ', $output));
        $passed = $code === 0 && str_starts_with($line, 'PASS');
        if (!$passed) $failed++;
        fwrite(STDOUT, ($passed ? '  ok   ' : '  FAIL ') . $name . ($passed ? '' : ' — ' . substr($line, 0, 400)) . "\n");
    }
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} mobile app check(s) failed.\n" : "All mobile app checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzapp' . bin2hex(random_bytes(3));
$dir = sys_get_temp_dir() . '/' . $prefix;
$GLOBALS['mobile_app_dir_override'] = $dir;

$testHtml = '';
$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, &$testHtml, $conn, $dir): void {
    while (ob_get_level() > 0) $testHtml .= (string) ob_get_clean();
    try {
        [$passed, $message] = $testCheck($testHtml);
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage() . ' line ' . $error->getLine()];
    }
    $lastError = error_get_last();
    if ($lastError && in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        [$passed, $message] = [false, 'Fatal: ' . $lastError['message'] . ' line ' . $lastError['line']];
    }
    $conn->rollback();
    foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) if (is_file($file)) @unlink($file);
    @rmdir($dir);
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . "\n");
    exit($passed ? 0 : 1);
});

// A small stand-in APK: a zip with an Android manifest (and some padding so it is over the 1 KB minimum).
$makeApk = static function (bool $manifest = true) use ($prefix): string {
    $path = sys_get_temp_dir() . "/{$prefix}-" . bin2hex(random_bytes(3)) . '.zip';
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);
    if ($manifest) $zip->addFromString('AndroidManifest.xml', str_repeat('m', 200));
    $zip->addFromString('classes.dex', random_bytes(4096));
    $zip->close();
    return $path;
};
$tryError = static function (callable $save): string {
    try { $save(); return ''; } catch (RuntimeException $error) { return $error->getMessage(); }
};
$publish = static function (string $version = '1.0.3', string $notes = 'Faster start-up') use ($makeApk): array {
    return mobile_app_save($makeApk(), 'app-release.apk', UPLOAD_ERR_OK, $version, $notes, 'admin');
};
// A small stand-in Windows program: "MZ", the PE header pointer at byte 60, and "PE\0\0" where it points.
$makeExe = static function () use ($prefix): string {
    $path = sys_get_temp_dir() . "/{$prefix}-" . bin2hex(random_bytes(3)) . '.exe';
    $bytes = 'MZ' . str_repeat("\0", 58) . pack('V', 128) . str_repeat("\0", 64) . "PE\0\0" . random_bytes(4000);
    file_put_contents($path, $bytes);
    return $path;
};
$publishWindows = static function (string $version = '1.0.0') use ($makeExe): array {
    return mobile_app_save($makeExe(), 'Campus Presence Staff Setup.exe', UPLOAD_ERR_OK, $version, 'First release', 'admin', 'windows');
};
$makeUser = static function () use ($conn, $prefix): int {
    $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role, email_verified_at) VALUES ('{$prefix}', 'x', 'App', 'Tester', '{$prefix}@example.test', '09170000000', 'BSIT', 'student', NOW())");
    return (int) $conn->insert_id;
};
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36';
$_SERVER['HTTP_HOST'] = 'campus.example.test';
$_GET = [];
$_POST = [];
$_COOKIE = [];
$page = null;

switch ($scenario) {
    case 'theme_dark_in_app_by_default':
        $web = user_ui_theme('');
        $_COOKIE['campus_app'] = 'user';
        $testCheck = static fn() => [$web === 'light' && user_ui_theme('') === 'dark' && user_ui_theme(null) === 'dark' && user_ui_theme('light') === 'light' && user_ui_theme('dark') === 'dark',
            'nobody chose a theme: dark in the phone app, light in a browser; a chosen theme always wins'];
        break;
    case 'none_without_file':
        $testCheck = static fn() => [mobile_app_release() === null && !mobile_app_banner_due(), 'no APK: nothing on offer and no "Get the app" bar'];
        break;
    case 'rejects_bad_files':
        $text = sys_get_temp_dir() . "/{$prefix}-text.apk";
        file_put_contents($text, str_repeat('not a zip ', 300));
        $errors = [
            'no file' => $tryError(fn() => mobile_app_save('', '', UPLOAD_ERR_NO_FILE, '1.0', '', 'admin')),
            'too big' => $tryError(fn() => mobile_app_save('', 'a.apk', UPLOAD_ERR_INI_SIZE, '1.0', '', 'admin')),
            'wrong type' => $tryError(fn() => mobile_app_save($makeApk(), 'photo.jpg', UPLOAD_ERR_OK, '1.0', '', 'admin')),
            'not a zip' => $tryError(fn() => mobile_app_save($text, 'a.apk', UPLOAD_ERR_OK, '1.0', '', 'admin')),
            'no manifest' => $tryError(fn() => mobile_app_save($makeApk(false), 'a.apk', UPLOAD_ERR_OK, '1.0', '', 'admin')),
            'no version' => $tryError(fn() => mobile_app_save($makeApk(), 'a.apk', UPLOAD_ERR_OK, '  ', '', 'admin')),
            'bad version' => $tryError(fn() => mobile_app_save($makeApk(), 'a.apk', UPLOAD_ERR_OK, '<b>1</b>', '', 'admin')),
            'long notes' => $tryError(fn() => mobile_app_save($makeApk(), 'a.apk', UPLOAD_ERR_OK, '1.0', str_repeat('x', MOBILE_APP_NOTES_MAX + 1), 'admin')),
        ];
        $testCheck = static fn() => [!in_array('', $errors, true) && mobile_app_release() === null && str_contains($errors['too big'], 'larger than this server accepts') && str_contains($errors['no manifest'], 'AndroidManifest'),
            'missing, oversized, non-APK, manifest-less files and a missing or odd version are refused, and nothing is offered: ' . json_encode(array_map(static fn($m) => $m !== '', $errors))];
        break;
    case 'saves_and_describes':
        $saved = $publish();
        $testCheck = static fn() => [$saved['version'] === '1.0.3' && $saved['notes'] === 'Faster start-up' && $saved['uploaded_by'] === 'admin' && $saved['size'] === filesize($dir . '/' . MOBILE_APP_FILE)
            && $saved['sha256'] === hash_file('sha256', $dir . '/' . MOBILE_APP_FILE) && str_contains((string) file_get_contents($dir . '/.htaccess'), 'Require all denied') && !glob($dir . '/.incoming-*') && mobile_app_banner_due(),
            'a valid APK is kept with its version, notes, size and SHA-256, the folder refuses direct links, and the bar is due'];
        break;
    case 'hand_copied_file':
        mkdir($dir, 0755, true);
        copy($makeApk(), $dir . '/' . MOBILE_APP_FILE);
        $release = mobile_app_release();
        $testCheck = static fn() => [$release && $release['version'] === '' && $release['size'] === filesize($dir . '/' . MOBILE_APP_FILE) && $release['sha256'] === hash_file('sha256', $dir . '/' . MOBILE_APP_FILE) && is_file($dir . '/release.json'),
            'an APK copied to the server by hand is offered, with its size and fingerprint worked out once'];
        break;
    case 'remove':
        $publish();
        mobile_app_remove();
        $testCheck = static fn() => [mobile_app_release() === null && !is_file($dir . '/' . MOBILE_APP_FILE) && !is_file($dir . '/release.json'), 'removing takes the APK and its details away'];
        break;
    case 'download_page_offers_file':
        $release = $publish('2.1.0', "Clearer map\nBetter alerts");
        $page = 'download.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'Download for Android') && str_contains($html, 'href="download.php?get=apk"') && str_contains($html, 'Version 2.1.0') && str_contains($html, 'Clearer map<br />')
            && str_contains($html, $release['sha256']) && str_contains($html, 'How to install') 
            && str_contains($html, 'id="play-protect"') && str_contains($html, 'play-protect-step1.jpg') && str_contains($html, 'play-protect-step2.jpg') && str_contains($html, 'Install anyway') && str_contains($html, 'Why this happens')
            && str_contains($html, 'data-app-download') && str_contains($html, 'Thank you for downloading') && str_contains($html, 'capstone project')
            && is_file(__DIR__ . '/../assets/img/install/play-protect-step1.jpg') && is_file(__DIR__ . '/../assets/img/install/play-protect-step2.jpg'),
            'the public page offers the file with its version, size, install steps, the Play Protect guide (why, and two screenshots), a thank-you for testers and the fingerprint'];
        break;
    case 'download_page_without_file':
        $page = 'download.php';
        $testCheck = static fn(string $html) => [str_contains($html, "The app isn't ready to download yet") && !str_contains($html, 'get=apk') && !str_contains($html, 'How to install') && !str_contains($html, 'Thank you for downloading'), 'with no APK the page says it is coming and offers no file'];
        break;
    case 'download_page_iphone':
        $publish();
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1';
        $page = 'download.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'The app is for Android phones') && str_contains($html, 'Add to Home Screen') && !str_contains($html, 'get=apk') && !mobile_app_banner_due(),
            'iPhones are told to use the website (Add to Home Screen), get no APK link and no bar'];
        break;
    case 'banner_on_web_portal':
        $publish();
        $_SESSION['user'] = ['id' => $makeUser(), 'username' => $prefix];
        $page = 'user/dashboard.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'data-app-banner') && str_contains($html, 'href="../download.php"') && str_contains($html, 'cp_app_banner_off'), 'a signed-in web user sees "Get the app" at the top of the portal'];
        break;
    case 'update_bar_in_older_app':
        // An older app (it says its version in its browser name) sees "Update available" with a link to the download page.
        $publish('1.2.0');
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) Chrome/130.0 Mobile CampusPresenseUser/1.1';
        $_SESSION['user'] = ['id' => $makeUser(), 'username' => $prefix];
        $page = 'user/dashboard.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'Your app is out of date') && str_contains($html, 'Please update to version 1.2.0 (you have 1.1)') && !preg_match('~data-app-banner="cp_app_update_off_1_2_0".{0,1500}class="app-banner-close"~s', $html) && !str_contains($html, 'cp_app_banner_off'),
            'an older app sees "Your app is out of date" with no X to dismiss it (and not "Get the app")'];
        break;
    case 'download_page_offers_update':
        // Inside an older app, the download page offers the new version and how to install it.
        $publish('1.2.0');
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) CampusPresenseUser/1.1';
        $page = 'download.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'Version 1.2.0 is ready') && str_contains($html, 'href="download.php?get=apk"') && str_contains($html, 'Download update') && !str_contains($html, 'already using the app'),
            'the download page in an older app has a Download update button and the steps'];
        break;
    case 'download_page_up_to_date':
        $publish('1.2.0');
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) CampusPresenseUser/1.2.0';
        $page = 'download.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'Your app is up to date') && !str_contains($html, 'Download update'), 'an up-to-date app is told so, with no download'];
        break;
    case 'update_bar_not_due':
        $publish('1.2.0');
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 CampusPresenseUser/1.2.0';
        $current = app_update_due();
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 CampusPresenseUser/1.10';
        $newer = app_update_due();
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 CampusPresenseUser/1.1';
        $_COOKIE[app_update_cookie('1.2.0')] = '1';
        $dismissed = app_update_due() === null ? 'hidden' : null; // an old "Not now" cookie no longer hides it
        $_COOKIE = [];
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Chrome/130.0';
        $browser = app_update_due();
        $testCheck = static fn() => [$current === null && $newer === null && $dismissed === null && $browser === null, // $dismissed null: an old cookie no longer hides it
            'no update bar for the same or a newer app (1.10 > 1.2.0), after "Not now", or in a browser'];
        break;
    case 'banner_hidden_in_app_or_dismissed':
        $publish();
        $_COOKIE['cp_app_banner_off'] = '1';
        $dismissed = mobile_app_banner_due();
        $_COOKIE = ['campus_app' => 'user'];
        $inApp = mobile_app_banner_due();
        $testCheck = static fn() => [!$dismissed && !$inApp, 'no bar after "Not now", and never inside the app'];
        break;
    case 'admin_card':
        $publish('3.0.0');
        $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-admin', 'x', 0, 'admin', 1)");
        $_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}-admin", 'role' => 'admin', 'must_change_password' => 0];
        $page = 'admin/backup.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'id="mobile-app"') && str_contains($html, 'Version 3.0.0') && str_contains($html, 'name="app_file"') && str_contains($html, 'Remove from download page'), 'Advanced settings shows the app on offer, with upload and remove'];
        break;
    case 'windows_rejects_non_programs':
        $errors = [
            'apk as exe' => $tryError(fn() => mobile_app_save($makeApk(), 'a.exe', UPLOAD_ERR_OK, '1.0', '', 'admin', 'windows')),
            'exe named apk' => $tryError(fn() => mobile_app_save($makeExe(), 'a.apk', UPLOAD_ERR_OK, '1.0', '', 'admin', 'windows')),
            'exe as android' => $tryError(fn() => mobile_app_save($makeExe(), 'a.apk', UPLOAD_ERR_OK, '1.0', '', 'admin', 'android')),
        ];
        $testCheck = static fn() => [!in_array('', $errors, true) && str_contains($errors['apk as exe'], 'not a Windows program') && mobile_app_release('windows') === null && mobile_app_release('android') === null,
            'only a real Windows program is taken for the Windows app, and never as the Android app: ' . json_encode(array_map(static fn($m) => $m !== '', $errors))];
        break;
    case 'windows_saves_separately':
        $android = $publish('1.10');
        $windows = $publishWindows('1.0.0');
        mobile_app_remove('windows');
        $testCheck = static fn() => [$windows['version'] === '1.0.0' && $android['sha256'] !== $windows['sha256'] && mobile_app_release('windows') === null && mobile_app_release('android')['version'] === '1.10',
            'the Windows app is kept and removed on its own, without touching the Android app'];
        break;
    case 'windows_page_offers_both':
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/130.0 Safari/537.36';
        $release = $publishWindows('1.0.0');
        $page = 'download_windows.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'href="download_windows.php?get=setup"') && str_contains($html, 'href="download_windows.php?get=portable"') && str_contains($html, 'Version 1.0.0') && str_contains($html, $release['sha256'])
            && str_contains($html, 'Run anyway') && str_contains($html, 'id="smartscreen"') && str_contains($html, 'smartscreen-step1.jpg') && str_contains($html, 'smartscreen-step2.jpg') && is_file(__DIR__ . '/../assets/img/install/smartscreen-step2.jpg') && !str_contains($html, 'This app is for Windows 10 and 11 PCs.') && str_contains($html, 'get=setup" download data-app-download') && str_contains($html, 'get=portable" download data-app-download') && str_contains($html, 'Thank you for downloading') && WINDOWS_APP_NAMES['setup'] === 'Campus Presence Staff Setup.exe' && WINDOWS_APP_NAMES['portable'] === 'Campus Presence Staff Portable.exe',
            'the Windows page offers the installer and the portable copy (the names that pick the mode), with version, steps and fingerprint'];
        break;
    case 'windows_page_without_file':
        $page = 'download_windows.php';
        $testCheck = static fn(string $html) => [str_contains($html, "The Windows app isn't ready to download yet") && !str_contains($html, 'get=setup'), 'with no .exe the Windows page says it is coming'];
        break;
    case 'sign_in_buttons':
        $publish();
        $publishWindows();
        $user = app_download_buttons();
        $staff = app_download_buttons('../', true);
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile/15E148 Safari/604.1';
        $iphone = app_download_buttons();
        $page = 'login.php';
        $testCheck = static fn(string $html) => [str_contains($user, 'href="download.php"') && str_contains($user, 'href="download_windows.php"') && strpos($user, 'Android') < strpos($user, 'Windows')
            && strpos($staff, 'Windows') < strpos($staff, 'Android') && str_contains($staff, 'href="../download_windows.php"') && !str_contains($iphone, 'download.php"') && str_contains($iphone, 'download_windows.php')
            && str_contains($html, 'class="auth-apps"'),
            'the sign-in pages link to both download pages (Windows first for staff); iPhones get no Android button'];
        break;
    case 'sign_in_buttons_hidden':
        $none = app_download_buttons();
        $publish();
        $publishWindows();
        $_COOKIE = ['campus_app' => 'user'];
        $inUserApp = app_download_buttons();
        $_COOKIE = [];
        $_SERVER['HTTP_USER_AGENT'] .= ' CampusPresenseStaff/1.0';
        $inStaffApp = app_download_buttons('../', true);
        $testCheck = static fn() => [$none === '' && $inUserApp === '' && $inStaffApp === '', 'no buttons before anything is uploaded, and none inside either app'];
        break;
    case 'staff_console_bar':
        $publishWindows();
        $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-sec', 'x', 0, 'security', 1)");
        $_SESSION['admin'] = ['id' => (int) $conn->insert_id, 'username' => "{$prefix}-sec", 'role' => 'security', 'must_change_password' => 0];
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/130.0 Safari/537.36';
        $_COOKIE['cp_staff_app_banner_off'] = '1';
        $dismissed = windows_app_banner_due();
        unset($_COOKIE['cp_staff_app_banner_off']);
        $page = 'admin/settings.php';
        $testCheck = static fn(string $html) => [str_contains($html, 'data-app-banner="cp_staff_app_banner_off"') && str_contains($html, 'href="../download_windows.php"') && !$dismissed,
            'staff using the console in a Windows browser see "Get the Windows app" (until "Not now")'];
        break;
    case 'welcome_choice_after_sign_up':
        $publish();
        $id = $makeUser();
        $_SESSION['user'] = ['id' => $id, 'username' => $prefix];
        $_SESSION['app_choice_for'] = $id;
        $page = 'user/dashboard.php';
        $testCheck = static function (string $html): array {
            return [str_contains($html, 'id="app-choice"') && str_contains($html, 'Welcome to Campus Presence, App!') && str_contains($html, 'href="../download.php"') && str_contains($html, 'Use the web version')
                && str_contains($html, 'Preview') && !str_contains($html, 'data-app-banner=') && !isset($_SESSION['app_choice_for']) && app_choice_dialog('App') === '',
                'right after signing up, the first portal page offers the app or the web version (preview) once, instead of the bar'];
        };
        break;
    case 'welcome_choice_not_due':
        $publish();
        $id = $makeUser();
        $_SESSION['user'] = ['id' => $id, 'username' => $prefix];
        $plain = app_choice_dialog('A');
        $_SESSION['app_choice_for'] = $id + 1;
        $otherAccount = app_choice_dialog('A');
        $_SESSION['app_choice_for'] = $id;
        $_COOKIE = ['campus_app' => 'user'];
        $inApp = app_choice_dialog('A');
        $_COOKIE = [];
        mobile_app_remove();
        $_SESSION['app_choice_for'] = $id;
        $noApk = app_choice_dialog('A');
        $testCheck = static fn() => [$plain === '' && $otherAccount === '' && $inApp === '' && $noApk === '' && !isset($_SESSION['app_choice_for']),
            'no welcome choice on later visits, for another account, inside the app, or when no APK is on offer'];
        break;
}
if ($page !== null) {
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/' . $page;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    ob_start();
    require __DIR__ . '/../' . $page;
}
