<?php
// Public page for the Campus Presense Staff app for Windows (includes/mobile_app.php): the installer and the portable
// copy (download_windows.php?get=setup|portable, the same program under the name that picks its mode), what it needs
// and how to install it. No sign-in needed, so it can be shared with staff as a link.
require_once __DIR__ . '/includes/init.php';

$release = mobile_app_release('windows');
$get = (string) ($_GET['get'] ?? '');
if (isset(WINDOWS_APP_NAMES[$get])) {
    if (!$release) redirect('download_windows.php');
    windows_app_send($release, $get);
}

$inApp = is_staff_app();
$onWindows = windows_app_is_windows();
$signedIn = current_admin() !== null;
$back = $signedIn ? 'admin/dashboard.php' : 'admin/login.php';
$icon = static fn(string $path): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $path . '</svg>';
$downloadIcon = $icon('<path d="M12 3v12m0 0-4.5-4.5M12 15l4.5-4.5M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/>');
$perks = [
    ['<rect x="3" y="4" width="18" height="13" rx="2"/><path d="M8 21h8M12 17v4"/>', 'Its own window', 'The console opens like any program, from the Start menu or the desktop, without browser tabs and address bars in the way.'],
    ['<path d="M2 8.8a15 15 0 0 1 20 0M5 12.5a10 10 0 0 1 14 0M8.5 16a5 5 0 0 1 7 0"/><path d="M12 19.5h.01"/>', 'Keeps scanning offline', 'If the internet drops, it opens the Offline Scanner: gate taps are saved on the PC and sync when the connection is back.'],
    ['<path d="M4 7V5a1 1 0 0 1 1-1h3M16 4h3a1 1 0 0 1 1 1v2M20 17v2a1 1 0 0 1-1 1h-3M8 20H5a1 1 0 0 1-1-1v-2M7 12h10"/>', 'Ready for the gate PC', 'Keeps the scanner and offline scanner one click away on the computer at the gate.'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff app for Windows | Campus Presense</title>
    <meta name="description" content="Download Campus Presense Staff for Windows: the admin, security and DRRM console in its own window.">
    <?php echo page_head_guard() . page_head_icons(); ?>
    <link rel="preload" href="assets/fonts/plus-jakarta-sans-latin.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo (int) filemtime(__DIR__ . '/assets/css/style.css'); ?>">
</head>
<body class="landing-body page-enter">
<main class="landing dl-page dl-page-wide">
    <section class="landing-hero">
        <span class="landing-mark"><?php echo brand_logo_animated('is-intro'); ?></span>
        <h1>Campus Presense Staff for Windows</h1>
        <p class="landing-tagline">The admin, security and DRRM console in its own window on your PC.</p>
    </section>

    <section class="dl-card" aria-label="Download">
        <?php if ($inApp): ?>
            <p class="dl-state"><strong>You're already using the Windows app.</strong> Updates to the console reach it on their own.</p>
            <a class="dl-button is-quiet" href="<?php echo $back; ?>">Back to the console</a>
        <?php elseif (!$release): ?>
            <p class="dl-state"><strong>The Windows app isn't ready to download yet.</strong> The console works in any browser in the meantime.</p>
            <a class="dl-button is-quiet" href="<?php echo $back; ?>"><?php echo $signedIn ? 'Back to the console' : 'Staff sign in'; ?></a>
        <?php else: ?>
            <?php if (!$onWindows): ?><p class="dl-state dl-warn"><strong>This app is for Windows 10 and 11 PCs.</strong> On this device, use the staff console in your browser, or download it here and copy it to a Windows PC.</p><?php endif; ?>
            <div class="dl-choices">
                <div class="dl-choice is-main">
                    <span class="dl-choice-tag">Recommended</span>
                    <strong>Installer</strong>
                    <small>Adds the app to the Start menu and the desktop. No administrator rights needed; remove it any time from Settings › Apps.</small>
                    <a class="dl-button" href="download_windows.php?get=setup" download data-app-download><?php echo $downloadIcon; ?>Download installer</a>
                </div>
                <div class="dl-choice">
                    <strong>Portable</strong>
                    <small>Nothing is installed: run it from any folder or a USB drive. It keeps its data in a folder next to itself.</small>
                    <a class="dl-button is-quiet" href="download_windows.php?get=portable" download data-app-download><?php echo $downloadIcon; ?>Download portable</a>
                </div>
            </div>
            <p class="dl-meta"><?php echo e(implode(' · ', array_filter([$release['version'] !== '' ? 'Version ' . $release['version'] : '', mobile_app_size_text($release['size']), 'Windows 10 and 11, 64-bit', $release['uploaded_at'] !== '' ? 'Updated ' . date('M j, Y', strtotime($release['uploaded_at'])) : '']))); ?></p>
        <?php endif; ?>
    </section>

    <section class="dl-section" aria-labelledby="dl-why">
        <h2 id="dl-why">Why use the Windows app</h2>
        <ul class="dl-perks">
            <?php foreach ($perks as [$path, $title, $text]): ?>
            <li><span class="dl-perk-icon"><?php echo $icon($path); ?></span><span><strong><?php echo e($title); ?></strong><small><?php echo e($text); ?></small></span></li>
            <?php endforeach; ?>
        </ul>
    </section>

    <?php if ($release && !$inApp): ?>
    <section class="dl-section" id="install" aria-labelledby="dl-how">
        <h2 id="dl-how">How to install</h2>
        <ol class="dl-steps">
            <li><strong>Download the installer</strong> (or the portable copy) above.</li>
            <li><strong>Open the downloaded file.</strong> If Windows says "Windows protected your PC", see below.</li>
            <li><strong>Installer: press OK.</strong> The app is added to the Start menu and the desktop and opens. Portable: it opens straight away.</li>
            <li><strong>Sign in with your staff account</strong>, the same one you use in the browser.</li>
        </ol>
        <p class="dl-note">The app uses Microsoft Edge WebView2, which Windows 11 and up-to-date Windows 10 already have; if it's missing, the app offers to get it.</p>
    </section>

    <section class="dl-section" id="smartscreen" aria-labelledby="dl-smartscreen">
        <h2 id="dl-smartscreen">If Windows blocks it</h2>
        <div class="dl-guide is-wide">
            <figure>
                <img src="assets/img/install/smartscreen-step1.jpg" width="640" height="611" loading="lazy" alt="Windows protected your PC: Microsoft Defender SmartScreen prevented an unrecognized app from starting. The More info link is highlighted.">
                <figcaption><span>1</span><p>Click <b>More info</b> under the message.</p></figcaption>
            </figure>
            <figure>
                <img src="assets/img/install/smartscreen-step2.jpg" width="640" height="628" loading="lazy" alt="The expanded message shows App: Campus Presense Staff Setup.exe and Publisher: Unknown publisher, with Run anyway highlighted next to Don't run.">
                <figcaption><span>2</span><p>Check the app is <b>Campus Presense Staff</b>, then click <b>Run anyway</b>. <b>Don't run</b> cancels it.</p></figcaption>
            </figure>
        </div>
        <div class="dl-why-blocked">
            <p><strong>Why this happens:</strong> Campus Presense is a student capstone project, so the app isn't from the Microsoft Store and isn't signed with a paid certificate; that's why Windows shows "Unknown publisher". Microsoft Defender SmartScreen warns about any new program that few people have run yet. It doesn't mean a virus was found.</p>
            <p>The app is the same staff console you use in the browser, in its own window. To be sure your copy is the real one, download it only from this page; you can also compare its fingerprint below.</p>
        </div>
        <?php if ($release['notes'] !== ''): ?>
        <div class="dl-new"><h3>What's new<?php echo $release['version'] !== '' ? ' in ' . e($release['version']) : ''; ?></h3><p><?php echo nl2br(e($release['notes'])); ?></p></div>
        <?php endif; ?>
        <details class="dl-check">
            <summary>Check the file (SHA-256)</summary>
            <p>Both downloads are the same program, so both have this fingerprint:</p>
            <code><?php echo e($release['sha256']); ?></code>
        </details>
    </section>
    <?php endif; ?>

    <footer class="landing-foot">
        <p><a href="<?php echo $back; ?>"><?php echo $signedIn ? 'Back to the console' : 'Staff sign in'; ?></a> · <?php echo legal_links(); ?></p>
        <p><?php echo e(project_copyright()); ?></p>
    </footer>
</main>
<?php if ($release && !$inApp) echo app_download_thanks([
    'Open the downloaded file from your browser\'s downloads.',
    'If Windows says "Windows protected your PC", click <b>More info</b>, then <b>Run anyway</b>.',
    'Installer: press <b>OK</b> to add it to the Start menu. Portable: it opens straight away.',
    'Sign in with your staff account.',
], '#smartscreen', 'Show the Windows guide'); ?>
<script src="assets/js/motion.js?v=<?php echo (int) filemtime(__DIR__ . '/assets/js/motion.js'); ?>"></script>
<?php legal_dialog(); ?>
</body>
</html>
