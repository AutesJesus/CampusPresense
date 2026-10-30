<?php
require_once __DIR__ . '/includes/init.php';
// People who are already signed in go straight to their portal.
if (current_admin()) redirect('admin/dashboard.php');
if (current_user()) redirect('user/dashboard.php');
// The phone app has no landing page: straight to the sign-in.
if (is_user_app()) redirect('login.php');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Campus Presense | Campus access &amp; safety</title>
    <?php echo page_head_guard() . page_head_icons(); ?>
    <link rel="preload" href="assets/fonts/plus-jakarta-sans-latin.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo (int) filemtime(__DIR__ . '/assets/css/style.css'); ?>">
</head>
<body class="landing-body page-enter">
<canvas class="landing-bg" data-landing-bg aria-hidden="true"></canvas>
<main class="landing">
    <section class="landing-hero">
        <span class="landing-mark"><?php echo brand_logo_animated('is-intro'); ?></span>
        <h1>Campus Presense</h1>
        <p class="landing-tagline">Tap in at the gate, see your attendance, and stay safe with live campus alerts and an emergency map.</p>
        <span class="landing-pill">Capstone project · Pilot testing</span>
    </section>

    <section class="landing-choices" aria-label="Sign in">
        <a class="landing-choice" href="login.php">
            <span class="landing-choice-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></span>
            <span class="landing-choice-text"><strong>Students &amp; employees</strong><small>Your attendance, campus ID, map and hotlines</small></span>
            <span class="landing-choice-go" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 12h14m-6-6 6 6-6 6"/></svg></span>
        </a>
        <a class="landing-choice" href="admin/login.php">
            <span class="landing-choice-icon is-staff" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/></svg></span>
            <span class="landing-choice-text"><strong>Campus staff</strong><small>Admin, security and DRRM console</small></span>
            <span class="landing-choice-go" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 12h14m-6-6 6 6-6 6"/></svg></span>
        </a>
        <p class="landing-register">New here? <a href="register.php">Create an account</a></p>
        <?php echo app_download_buttons(); ?>
    </section>

    <footer class="landing-foot">
        <p><?php echo legal_links(); ?></p>
        <p><?php echo e(project_copyright()); ?></p>
    </footer>
</main>
<script src="assets/js/offline-banner.js?v=<?php echo (int) filemtime(__DIR__ . '/assets/js/offline-banner.js'); ?>"></script>
<script src="assets/js/motion.js?v=<?php echo (int) filemtime(__DIR__ . '/assets/js/motion.js'); ?>"></script>
<script src="assets/js/landing-bg.js?v=<?php echo (int) filemtime(__DIR__ . '/assets/js/landing-bg.js'); ?>"></script>
<?php legal_dialog(); ?>
</body>
</html>
