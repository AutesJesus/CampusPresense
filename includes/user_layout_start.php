<?php
$activeNav = $activeNav ?? 'home';
$pageTitle = $pageTitle ?? 'User | Campus Presence';
$profile = $profile ?? user_profile($conn);
$displayName = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''));
$themeQuery = $conn->prepare('SELECT ui_theme FROM users WHERE id = ? LIMIT 1');
$themeUserId = (int) current_user()['id'];
$themeQuery->bind_param('i', $themeUserId);
$themeQuery->execute();
$uiTheme = user_ui_theme($themeQuery->get_result()->fetch_assoc()['ui_theme'] ?? '');
$themeQuery->close();
// Prefixed names: this layout is required into page scope, so it must not reuse page variable names.
$userBellUnread = user_unread_notification_count($conn, $themeUserId);
// Feature use for Analytics: one count per real page open (background refreshes and filter updates
// arrive with X-Requested-With and are not counted).
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
    analytics_track($conn, 'view.' . $activeNav, $themeUserId);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="<?php echo is_user_app() ? 'width=device-width, initial-scale=0.88, minimum-scale=0.88' : 'width=device-width, initial-scale=1.0'; ?>">
    <meta name="csrf-token" content="<?php echo e(csrf_token()); ?>">
    <title><?php echo e($pageTitle); ?></title>
    <?php echo page_head_guard($uiTheme === 'dark' ? 'dark' : 'light') . page_head_icons('../'); ?>
    <link rel="preload" href="../assets/fonts/plus-jakarta-sans-latin.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?php echo (int) filemtime(__DIR__ . '/../assets/css/style.css'); ?>">
    <?php echo $layoutHead ?? ''; ?>
<?php // Browsers on a phone-sized screen get the same look as the phone app (top bar, tab bar along the bottom); a
// computer gets the full layout with the sidebar. The app-only parts (location check, push, Android prompts) stay in
// includes/user_layout_end.php.
$layoutWebApp = !is_user_app(); ?>
    <!-- Phone app look: keep the old screen until the next one is ready (no blank flash between tabs), with the top
         bar and tab bar staying put; start loading a tab as soon as it's touched. -->
    <style>@view-transition { navigation: auto; } .app-tabbar { view-transition-name: app-tabbar; } .app-top { view-transition-name: app-top; } ::view-transition-group(*), ::view-transition-old(*), ::view-transition-new(*) { animation-duration: .16s; }</style>
    <script type="speculationrules">{"prefetch": [{"source": "document", "where": {"selector_matches": ".app-tabbar a, .me-actions a"}, "eagerness": "moderate"}]}</script>
</head>
<body class="page-enter<?php echo $layoutWebApp ? ' is-web' : ' is-app'; ?>" data-theme="<?php echo $uiTheme === 'dark' ? 'dark' : 'light'; ?>" data-offline-message="You're offline. You can look around, but most features need internet."<?php echo user_can('user.campus_map') ? ' data-offline-map="campus_map.php"' : ''; ?>>
<?php if ($layoutWebApp): // the app look on phone-sized screens (the campus map always): set before anything is drawn, and again on resize ?>
<script>(() => { const always = true; const small = window.matchMedia('(max-width: 900px)'); const apply = () => document.body.classList.toggle('is-app', always || small.matches); apply(); small.addEventListener?.('change', apply); })();</script>
<?php endif; ?>
<div class="app-shell">
    <aside class="sidebar" id="site-sidebar" aria-label="User navigation">
        <a class="brand sidebar-brand" href="dashboard.php">
            <div class="brand-mark"><?php echo brand_logo(); ?></div>
            <div>
                <strong>Campus Presence</strong>
                <span>User portal</span>
            </div>
        </a>
        <nav class="side-nav" aria-label="User navigation">
            <?php if (current_admin() && staff_user_role_allowed(staff_role())): ?><?php if (!is_user_app()): ?><a class="side-link" href="../admin/dashboard.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-user"/></svg><span>Staff console</span></a><?php endif; ?><a class="side-link" href="<?php echo e(staff_user_route('profile')); ?>"><span><?php echo empty($_SESSION['staff_user_admin_id']) ? 'Link my staff login' : 'My user portal'; ?></span></a><?php endif; ?>
            <div class="side-nav-group-label">My attendance</div>
            <a class="side-link <?php echo $activeNav === 'home' ? 'is-active' : ''; ?>" href="dashboard.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-home"/></svg><span>Home</span></a>
            <?php if (user_can('user.history')): ?><a class="side-link <?php echo $activeNav === 'history' ? 'is-active' : ''; ?>" href="history.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-history"/></svg><span>Attendance History</span></a><?php endif; ?>
            <a class="side-link <?php echo $activeNav === 'notifications' ? 'is-active' : ''; ?>" href="notifications.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-bell"/></svg><span>Notifications</span><?php if ($userBellUnread > 0): ?><span class="nav-count"><?php echo $userBellUnread > 99 ? '99+' : $userBellUnread; ?></span><?php endif; ?></a>
            <?php if (user_can('user.campus_map') || user_can('user.hotlines')): ?><div class="side-nav-group-label">Safety</div><?php endif; ?>
            <?php if (user_can('user.campus_map')): ?><a class="side-link <?php echo $activeNav === 'campus-map' ? 'is-active' : ''; ?>" href="campus_map.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-map"/></svg><span>Campus Map</span><span class="beta-badge">Beta</span></a><?php endif; ?>
            <?php if (user_can('user.hotlines')): ?><a class="side-link <?php echo $activeNav === 'hotlines' ? 'is-active' : ''; ?>" href="hotlines.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-phone"/></svg><span>Emergency Hotlines</span></a><?php endif; ?>
            <div class="side-nav-group-label">Account</div>
            <a class="side-link <?php echo $activeNav === 'feedback' ? 'is-active' : ''; ?>" href="feedback.php"><svg class="nav-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1 6.2-5.5-2.9-5.5 2.9 1-6.2L3 9.6l6.2-.9Z"/></svg><span>Rate Campus Presence</span></a>
            <a class="side-link <?php echo $activeNav === 'profile' ? 'is-active' : ''; ?>" href="settings.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-users"/></svg><span>Profile</span></a>
        </nav>
        <div class="sidebar-footer">
            <?php $sidebarName = $displayName !== '' ? $displayName : ($profile['username'] ?? 'User'); ?>
            <div class="sidebar-account">
                <a class="sidebar-account-link" href="settings.php" title="Your profile">
                    <span class="sidebar-avatar" aria-hidden="true"><?php if (!empty($profile['profile_picture'])): ?><img src="../<?php echo e($profile['profile_picture']); ?>" alt=""><?php else: ?><?php echo e(strtoupper(substr($profile['first_name'] ?? $sidebarName, 0, 1) . substr($profile['last_name'] ?? '', 0, 1))); ?><?php endif; ?></span>
                    <span class="sidebar-account-copy"><strong><?php echo e($sidebarName); ?></strong><small><?php echo e(ucfirst($profile['account_role'] ?? 'Student')); ?></small></span>
                </a>
                <form method="post" action="/CampusPresense_2.0/logout.php"><button class="btn-logout sidebar-logout" type="submit" aria-label="Log out" title="Log out"><svg class="nav-icon" aria-hidden="true"><use href="#icon-logout"/></svg></button></form>
            </div>
            <p class="sidebar-credits"><?php echo legal_links('../', true); ?><br>© <?php echo date('Y'); ?> Campus Presence</p>
        </div>
<svg class="icon-defs" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><symbol id="icon-home" viewBox="0 0 24 24"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-6v-7h-4v7H4a1 1 0 0 1-1-1z"/></symbol><symbol id="icon-map" viewBox="0 0 24 24"><path d="M9 4 3 6v14l6-2 6 2 6-2V4l-6 2-6-2Zm0 0v14m6-12v14"/></symbol><symbol id="icon-bell" viewBox="0 0 24 24"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></symbol><symbol id="icon-settings" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="m19.4 15 .1.1 1.4 1.1-1.5 2.6-1.7-.6a8 8 0 0 1-1.5.9l-.3 1.8h-3l-.3-1.8a8 8 0 0 1-1.5-.9l-1.7.6-1.5-2.6 1.4-1.1a7 7 0 0 1 0-1.8l-1.4-1.1 1.5-2.6 1.7.6a8 8 0 0 1 1.5-.9l.3-1.8h3l.3 1.8a8 8 0 0 1 1.5.9l1.7-.6 1.5 2.6-1.4 1.1a7 7 0 0 1-.1 1.7Z" transform="translate(-1 -1)"/></symbol><symbol id="icon-history" viewBox="0 0 24 24"><path d="M3 12a9 9 0 1 0 2.6-6.4L3 8"/><path d="M3 3v5h5m4-1v5l3 2"/></symbol><symbol id="icon-scan" viewBox="0 0 24 24"><path d="M4 7V4h3M17 4h3v3M20 17v3h-3M7 20H4v-3M7 12h10M9 9v6m6-6v6"/></symbol><symbol id="icon-shield" viewBox="0 0 24 24"><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/></symbol><symbol id="icon-users" viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2m6-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm12 10v-2a4 4 0 0 0-3-3.9m-1-12a4 4 0 0 1 0 7.8"/></symbol><symbol id="icon-clipboard" viewBox="0 0 24 24"><rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4.5V3h6v1.5M9 10h6m-6 4h6m-6 4h3"/></symbol><symbol id="icon-phone" viewBox="0 0 24 24"><path d="M5 4h3.5l1.7 4.3-2.2 1.4a11 11 0 0 0 6.3 6.3l1.4-2.2L20 15.5V19a1.5 1.5 0 0 1-1.6 1.5A16.5 16.5 0 0 1 3.5 5.6 1.5 1.5 0 0 1 5 4Z"/></symbol><symbol id="icon-logout" viewBox="0 0 24 24"><path d="M10 17l5-5-5-5m5 5H3m9-9h6a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-6"/></symbol></svg>
    </aside>
    <div class="app-main">
        <header class="app-top">
            <button class="sidebar-toggle" type="button" aria-controls="site-sidebar" aria-expanded="true" aria-label="Hide navigation" title="Hide navigation"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg></button>
            <h1><?php echo e($pageHeading ?? 'Home'); ?></h1>
            <form class="topbar-search" method="get" action="history.php" role="search"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg><input type="search" name="q" aria-label="Search my scans" placeholder="Search my scans, locations…"></form>
            <span class="topbar-date"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg><?php echo e(date('D, M j, Y')); ?></span>
            <?php echo user_tutorial(); // the "?" Tutorial button, on pages that have one ?>
            <?php echo render_bell('user', $userBellUnread); ?>
        </header>
        <main class="app-content">
<?php $layoutAppChoice = app_choice_dialog((string) (user_profile($conn)['first_name'] ?? '')); echo $layoutAppChoice; // once, right after signing up ?>
<?php if (($activeNav ?? '') !== 'campus-map') echo credits_prompt_dialog($conn, user_profile($conn) ?? []); // the app: thank-you and "name in the credits?", once ?> 
<?php echo location_guide_dialog(); // the app: please allow location "all the time", once per phone (and from Profile) ?>
<?php if (($activeNav ?? '') !== 'campus-map' && ($layoutUpdate = app_update_due())): // inside an older Android app: a newer version is uploaded ?>
            <?php echo app_banner(app_update_cookie($layoutUpdate['version']), '../download.php', 'Your app is out of date', 'Please update to version ' . $layoutUpdate['version'] . ($layoutUpdate['installed'] === '1.0' ? '' : ' (you have ' . $layoutUpdate['installed'] . ')') . ' for the latest fixes. Your account and settings stay.', '<path d="M12 3v12m0 0-4.5-4.5M12 15l4.5-4.5"/><path d="M5 20h14"/>', 'Update', 1, false); // no X: it stays until they update (apps before 1.11 always said 1.0) ?>
<?php endif; ?>
<?php if ($layoutAppChoice === '' && ($activeNav ?? '') !== 'campus-map' && mobile_app_banner_due()): // web portal only; "Not now" hides it for 30 days on this browser ?>
            <?php echo app_banner('cp_app_banner_off', '../download.php', 'Get the Campus Presence app', 'For the full experience: alerts as phone notifications, and your ID and the campus map one tap away.', '<rect x="6" y="2.5" width="12" height="19" rx="2.5"/><path d="M10.5 18.5h3"/>'); ?>
<?php endif; ?>
<?php $layoutVerified = array_key_exists('email_verified_at', $profile ?? []) ? $profile['email_verified_at'] : (user_profile($conn)['email_verified_at'] ?? null);
if (empty($layoutVerified) && ($activeNav ?? '') !== 'campus-map'): // not on the map: it needs the whole screen ?>
            <div class="verify-banner" role="status">
                <span class="verify-banner-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/></svg></span>
                <p><strong>Your email isn't verified.</strong> Verify it so password resets, sign-in codes and email alerts reach you.</p>
                <a class="verify-banner-link" href="verify_email.php?purpose=verify">Verify now</a>
            </div>
<?php endif; ?>
<?php $layoutEmergency = safety_emergency($conn); if ($layoutEmergency['active']): ?>
            <div class="emergency-banner" role="alert" data-emergency-banner>
                <span class="emergency-banner-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/></svg></span>
                <div><strong>Emergency</strong><p><span class="emergency-banner-text"><?php echo e($layoutEmergency['message']); ?></span></p></div>
                <?php if (user_can('user.campus_map')): // finds them and draws the walking route to the nearest open safe place ?>
                <?php if (($activeNav ?? '') === 'campus-map'): ?><button type="button" class="emergency-banner-link" data-route-to-safety>Route to safety</button><?php else: ?><a class="emergency-banner-link" href="campus_map.php?route=1">Route to safety</a><?php endif; ?>
                <?php endif; ?>
            </div>
<?php endif; ?>
