<?php
// Public page for the Android app (includes/mobile_app.php): what it adds, how to install it, and the file itself
// (download.php?get=apk). No sign-in needed, so it can be shared as a link or a QR code.
require_once __DIR__ . '/includes/init.php';

$release = mobile_app_release();
if (($_GET['get'] ?? '') === 'apk') {
    if (!$release) {
        http_response_code(404);
        redirect('download.php');
    }
    mobile_app_send($release);
}

$inApp = is_user_app();
$update = $inApp ? app_update_due() : null; // inside an older app: offer the newer version
$ios = mobile_app_is_ios();
$signedIn = current_user() !== null;
$icon = static fn(string $path): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $path . '</svg>';
$perks = [
    ['<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>', 'Alerts that reach you', 'Campus alerts and emergencies arrive as phone notifications, even when the app is closed.'],
    ['<path d="M12 21s-6.5-5.6-6.5-11a6.5 6.5 0 0 1 13 0c0 5.4-6.5 11-6.5 11Z"/><circle cx="12" cy="10" r="2.5"/>', 'Count me on campus', 'Your phone can mark you on campus when you arrive, and the map shows your way to safety.'],
    ['<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h4"/>', 'Always one tap away', 'Stays signed in, opens straight to your ID, attendance and hotlines, and works on a weak signal.'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Get the app | Campus Presence</title>
    <?php $pageDescription = 'Download the Campus Presence Android app: campus alerts, your campus ID and the emergency map on your phone.'; echo page_head_guard() . page_head_icons(); ?>
    <link rel="preload" href="assets/fonts/plus-jakarta-sans-latin.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo (int) filemtime(__DIR__ . '/assets/css/style.css'); ?>">
</head>
<body class="landing-body page-enter">
<main class="landing dl-page">
    <section class="landing-hero">
        <span class="landing-mark"><?php echo brand_logo_animated('is-intro'); ?></span>
        <h1>Get the Campus Presence app</h1>
        <p class="landing-tagline">Your campus ID, attendance, live alerts and the emergency map, in one app on your Android phone.</p>
    </section>

    <section class="dl-card" aria-label="Download">
        <?php if ($update): ?>
            <p class="dl-state"><strong>Version <?php echo e($update['version']); ?> is ready.</strong> Your app is out of date: update it for the latest fixes. Your account and settings stay.</p>
            <a class="dl-button" href="download.php?get=apk" data-update-download><?php echo $icon('<path d="M12 3v12m0 0-4.5-4.5M12 15l4.5-4.5M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/>'); ?>Download update</a>
            <p class="dl-meta"><?php echo e(implode(' · ', array_filter(['Version ' . $update['version'], mobile_app_size_text($update['size'])]))); ?></p>
            <ol class="dl-update-steps">
                <li>Tap <b>Download update</b> and wait for <b>Download complete</b>.</li>
                <li>Tap the downloaded file in your notifications (or open <b>Files › Downloads</b>).</li>
                <li>Tap <b>Update</b>. If your phone asks, allow installing from this source, then go back and tap <b>Update</b>.</li>
            </ol>
        <?php elseif ($inApp): ?>
            <p class="dl-state"><strong>Your app is up to date.</strong> Updates to the website reach it on their own.</p>
            <a class="dl-button is-quiet" href="user/dashboard.php">Back to the app</a>
        <?php elseif (!$release): ?>
            <p class="dl-state"><strong>The app isn't ready to download yet.</strong> Everything works on the website in the meantime.</p>
            <a class="dl-button is-quiet" href="<?php echo $signedIn ? 'user/dashboard.php' : 'login.php'; ?>"><?php echo $signedIn ? 'Back to your portal' : 'Sign in on the website'; ?></a>
        <?php elseif ($ios): ?>
            <p class="dl-state"><strong>The app is for Android phones.</strong> On iPhone, use the website: open it in Safari, tap <b>Share</b>, then <b>Add to Home Screen</b> to keep it one tap away.</p>
            <a class="dl-button is-quiet" href="<?php echo $signedIn ? 'user/dashboard.php' : 'login.php'; ?>"><?php echo $signedIn ? 'Back to your portal' : 'Sign in on the website'; ?></a>
        <?php else: ?>
            <a class="dl-button" href="download.php?get=apk" download data-app-download><?php echo $icon('<path d="M12 3v12m0 0-4.5-4.5M12 15l4.5-4.5M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/>'); ?>Download for Android</a>
            <p class="dl-meta"><?php echo e(implode(' · ', array_filter([$release['version'] !== '' ? 'Version ' . $release['version'] : '', mobile_app_size_text($release['size']), $release['uploaded_at'] !== '' ? 'Updated ' . date('M j, Y', strtotime($release['uploaded_at'])) : '']))); ?></p>
        <?php endif; ?>
    </section>

    <section class="dl-section" aria-labelledby="dl-why">
        <h2 id="dl-why">Why get the app</h2>
        <ul class="dl-perks">
            <?php foreach ($perks as [$path, $title, $text]): ?>
            <li><span class="dl-perk-icon"><?php echo $icon($path); ?></span><span><strong><?php echo e($title); ?></strong><small><?php echo e($text); ?></small></span></li>
            <?php endforeach; ?>
        </ul>
    </section>

    <?php if ($release && !$inApp && !$ios): ?>
    <section class="dl-section" aria-labelledby="dl-how">
        <h2 id="dl-how">How to install</h2>
        <ol class="dl-steps">
            <li><strong>Tap Download for Android.</strong> Your phone saves the file.</li>
            <li><strong>Open the downloaded file</strong> from the notification or your Downloads folder.</li>
            <li><strong>If asked, allow "Install unknown apps"</strong> for your browser, then go back.</li>
            <li><strong>Tap Install</strong>, open Campus Presence and sign in with your usual account. If Google Play Protect stops it, see below.</li>
            <li><strong>Set location to "Allow all the time"</strong> so your time on campus is recorded accurately. <a href="#allow-location">See how</a>.</li>
        </ol>
    </section>

    <section class="dl-section" id="play-protect" aria-labelledby="dl-protect">
        <h2 id="dl-protect">If Google Play Protect blocks it</h2>
        <div class="dl-guide">
            <figure>
                <img src="assets/img/install/play-protect-step1.jpg" width="480" height="1067" loading="lazy" alt="Google Play Protect: App blocked to protect your device. The More details link under the message is highlighted.">
                <figcaption><span>1</span><p>Tap <b>More details</b> under the message.</p></figcaption>
            </figure>
            <figure>
                <img src="assets/img/install/play-protect-step2.jpg" width="480" height="1067" loading="lazy" alt="The expanded Play Protect message, with Install anyway highlighted above the Got it button.">
                <figcaption><span>2</span><p>Tap <b>Install anyway</b>. Don't tap <b>Got it</b>: that cancels the install.</p></figcaption>
            </figure>
        </div>
        <div class="dl-why-blocked">
            <p><strong>Why this happens:</strong> Campus Presence is a student capstone project, so it isn't on the Play Store yet; it's shared directly from this site. Play Protect warns about <em>any</em> app from a developer it hasn't seen before, and "App blocked to protect your device" is that warning. It doesn't mean a virus was found.</p>
            <p>The app is the same Campus Presence you use on the website, in its own app. To be sure your copy is the real one, download it only from this page; you can also compare its fingerprint below.</p>
        </div>
        <p class="dl-note">If Play Protect later asks to scan or send the app for review, you can allow it; it doesn't remove the app.</p>
        <?php if ($release['notes'] !== ''): ?>
        <div class="dl-new"><h3>What's new<?php echo $release['version'] !== '' ? ' in ' . e($release['version']) : ''; ?></h3><p><?php echo nl2br(e($release['notes'])); ?></p></div>
        <?php endif; ?>
        <details class="dl-check">
            <summary>Check the file (SHA-256)</summary>
            <p>The file you download should have this fingerprint:</p>
            <code><?php echo e($release['sha256']); ?></code>
        </details>
    </section>

    <section class="dl-section" id="allow-location" aria-labelledby="dl-location">
        <h2 id="dl-location">After installing: allow location "all the time"</h2>
        <p class="dl-lead">To record your time on campus accurately, please set Campus Presence's location permission to <b>Allow all the time</b>, and keep the app on your phone for about a week while we pilot test it. Thank you!</p>
        <div class="dl-guide dl-guide-single">
            <figure>
                <img src="assets/img/install/location-allow-all.jpg?v=<?php echo (int) @filemtime(__DIR__ . '/assets/img/install/location-allow-all.jpg'); ?>" width="540" height="1062" loading="lazy" alt="Android's Location permission screen for Campus Presence, with Allow all the time selected and highlighted.">
                <figcaption><span>1</span><p>On your phone, open <b>Settings</b> › <b>Apps</b> › <b>Campus Presence</b> › <b>Permissions</b> › <b>Location</b>, then choose <b>Allow all the time</b>.</p></figcaption>
            </figure>
        </div>
        <div class="dl-why-blocked dl-location-why">
            <p><strong>Your location stays private.</strong> Your exact location never leaves your phone; Campus Presence only learns whether you're inside or outside the campus.</p>
            <p><strong>It's only about the campus.</strong> The check uses the campus fence: when you're away, it simply notes that you're off campus, nothing more.</p>
            <p><strong>You're in control.</strong> You can turn it off anytime in the app under Profile › Count me on campus.</p>
        </div>
    </section>
    <?php endif; ?>

    <footer class="landing-foot">
        <p><a href="<?php echo $signedIn ? 'user/dashboard.php' : 'index.php'; ?>"><?php echo $signedIn ? 'Back to your portal' : 'Campus Presence home'; ?></a> · <?php echo legal_links(); ?></p>
        <p><?php echo e(project_copyright()); ?></p>
    </footer>
</main>
<?php if ($update): // inside an older app: a popup while the update downloads ?>
<dialog class="dl-progress" data-update-progress aria-labelledby="dl-progress-title">
    <h2 id="dl-progress-title" data-progress-title>Downloading the update…</h2>
    <div class="dl-progress-bar is-moving" data-progress-bar role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-labelledby="dl-progress-title"><i></i></div>
    <p class="dl-progress-text" data-progress-text>Version <?php echo e($update['version']); ?> · <?php echo e(mobile_app_size_text($update['size'])); ?>. Keep the app open.</p>
    <ol class="dl-update-steps" data-progress-steps hidden>
        <li>Pull down your notifications and tap <b>Download complete</b> (or open <b>Files › Downloads</b>).</li>
        <li>Tap <b>Update</b>.</li>
        <li>If your phone asks, allow installing from this source, then go back and tap <b>Update</b>.</li>
    </ol>
    <div class="dl-progress-actions">
        <button type="button" class="dl-button" data-progress-install hidden>Install now</button>
        <button type="button" class="dl-button is-quiet" data-progress-close>Close</button>
    </div>
</dialog>
<script>
    (() => {
        // The app downloads the file itself (Android's download manager). App 1.11+ tells this page how far along it is
        // (CampusApp.downloadProgress) and can open the file to install it; older apps can't, so the bar just moves.
        const link = document.querySelector('[data-update-download]'), dialog = document.querySelector('[data-update-progress]');
        if (!link || !dialog) return;
        const bar = dialog.querySelector('[data-progress-bar]'), fill = bar.querySelector('i'), title = dialog.querySelector('[data-progress-title]');
        const text = dialog.querySelector('[data-progress-text]'), install = dialog.querySelector('[data-progress-install]');
        const steps = dialog.querySelector('[data-progress-steps]'), close = dialog.querySelector('[data-progress-close]');
        const startText = text.textContent;
        let timer = null, app = null, waited = 0;
        const show = (percent) => {
            bar.classList.toggle('is-moving', percent < 0);
            fill.style.width = percent < 0 ? '' : `${percent}%`;
            if (percent >= 0) bar.setAttribute('aria-valuenow', String(percent)); else bar.removeAttribute('aria-valuenow');
        };
        const poll = () => {
            const progress = app.downloadProgress();
            if (progress === 100) {
                clearInterval(timer); show(100);
                title.textContent = 'Download complete';
                if (typeof app.installDownload === 'function') { // only test builds 1.12–1.13 had it (it made Play Protect flag the app)
                    text.textContent = 'Tap Install now, then Update. If your phone asks, allow installing from Campus Presence first.';
                    install.hidden = false;
                } else {
                    text.textContent = 'Now install it:';
                    steps.hidden = false;
                    close.textContent = 'OK';
                }
            } else if (progress === -2) {
                clearInterval(timer); show(0);
                title.textContent = 'The download didn\'t finish';
                text.textContent = 'Check your connection and tap Download update again.';
            } else if (progress >= 0) {
                show(progress);
                title.textContent = `Downloading the update… ${progress}%`;
            } else if (progress === -3 && (waited += 400) > 6000) {
                // The app never started a download (6 s): say so instead of spinning forever.
                clearInterval(timer); show(0);
                title.textContent = 'The download didn\'t start';
                text.textContent = 'Close this and tap Download update again.';
            }
        };
        // Older apps can't say how the download is going: after a moment, stop the bar and show what to do.
        const handOver = () => {
            show(0); bar.hidden = true;
            title.textContent = 'Check your notifications';
            text.textContent = 'Your phone is downloading the update in the background. When it finishes:';
            steps.hidden = false; close.textContent = 'OK';
        };
        link.addEventListener('click', () => {
            // The link itself starts the download; this only shows the popup.
            app = window.CampusApp;
            title.textContent = 'Downloading the update…'; install.hidden = true; // a fresh start each time it opens
            text.textContent = startText; steps.hidden = true; bar.hidden = false; close.textContent = 'Close'; waited = 0;
            const tracked = !!(app && typeof app.downloadProgress === 'function');
            dialog.showModal();
            show(-1);
            clearInterval(timer); clearTimeout(timer);
            timer = tracked ? setInterval(poll, 400) : setTimeout(handOver, 3000);
        });
        install.addEventListener('click', () => app.installDownload());
        close.addEventListener('click', () => { clearInterval(timer); clearTimeout(timer); dialog.close(); });
    })();
</script>
<?php endif; ?>
<?php if ($release && !$inApp && !$ios) echo app_download_thanks([
    'Open the downloaded file from the notification or your <b>Downloads</b> folder.',
    'If asked, allow <b>Install unknown apps</b> for your browser.',
    'If Google Play Protect blocks it, tap <b>More details</b>, then <b>Install anyway</b>.',
    'Open Campus Presence and sign in with your usual account.',
    'Set location to <b>Allow all the time</b> (see the guide on this page) so your time on campus is recorded accurately.',
], '#play-protect', 'Show the Play Protect guide'); ?>
<script src="assets/js/motion.js?v=<?php echo (int) filemtime(__DIR__ . '/assets/js/motion.js'); ?>"></script>
<?php legal_dialog(); ?>
</body>
</html>
