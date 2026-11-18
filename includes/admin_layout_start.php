<?php
$activeNav = $activeNav ?? 'home';
$pageTitle = $pageTitle ?? 'Admin | Campus Presence';
$pageHeading = $pageHeading ?? 'Admin';
// Repair any staff photo whose file went missing before showing one (see staff_photos_heal()).
staff_photos_heal($conn);
$themeQuery = $conn->prepare('SELECT username, ui_theme, first_name, last_name, profile_picture FROM admins WHERE id = ? LIMIT 1');
$themeAdminId = (int) current_admin()['id'];
$themeQuery->bind_param('i', $themeAdminId);
$themeQuery->execute();
// Prefixed name: this layout is required into page scope.
$layoutAdmin = $themeQuery->get_result()->fetch_assoc() ?: ['username' => current_admin()['username']];
$uiTheme = $layoutAdmin['ui_theme'] ?? 'light';
$themeQuery->close();
// Only counts load with every page (for the bell badge and sidebar); the list loads when the bell is opened.
// Scanner accounts get no bell or search (they would show flagged scans, reports and people).
$layoutScannerOnly = staff_scanner_only();
$notificationCounts = $layoutScannerOnly ? ['roles' => 0, 'scans' => 0, 'reports' => 0, 'total' => 0] : admin_notification_counts($conn, (int) current_admin()['id']);
$pendingRoleCount = $notificationCounts['roles'];
$flaggedScanCount = $notificationCounts['scans'];
$userReportCount = $notificationCounts['reports'];
$ticketWaitingCount = $layoutScannerOnly ? 0 : ticket_waiting_count($conn);
$notificationTotal = $notificationCounts['total'];
// The sidebar group a page sits in, shown above its title in the top bar.
$layoutSection = [
    'home' => 'Overview', 'analytics' => 'Overview', 'scanner' => 'Overview', 'scan-history' => 'Overview',
    'map-manager' => 'Safety & emergency', 'occupancy' => 'Safety & emergency', 'announcements' => 'Safety & emergency', 'hotlines' => 'Safety & emergency', 'tickets' => 'Safety & emergency',
    'security' => 'Security', 'audit' => 'Security', 'users' => 'People', 'role-requests' => 'People',
    'settings' => 'System', 'feedback' => 'System', 'backup' => 'System', 'rbac' => 'System',
][$activeNav] ?? 'Staff portal';
// Printing (assets/js/print.js): maps and wide tables print in landscape, everything else in portrait.
$layoutPrint = in_array($activeNav, ['map-manager', 'occupancy', 'analytics', 'scan-history', 'security', 'audit', 'users'], true) ? 'landscape' : 'portrait';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo e(csrf_token()); ?>">
    <title><?php echo e($pageTitle); ?></title>
    <?php echo page_head_guard($uiTheme === 'dark' ? 'dark' : 'light') . page_head_icons('../'); ?>
    <link rel="preload" href="../assets/fonts/plus-jakarta-sans-latin.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?php echo (int) filemtime(__DIR__ . '/../assets/css/style.css'); ?>">
    <?php echo $layoutHead ?? ''; ?>
</head>
<body class="page-enter" data-theme="<?php echo $uiTheme === 'dark' ? 'dark' : 'light'; ?>" data-print="<?php echo $layoutPrint; ?>" data-offline-message="No internet connection. Other features need internet, but you can keep recording gate taps and adding temporary users in the Offline Scanner." data-offline-map="offline_scanner.php" data-offline-map-label="Open offline scanner">
<div class="app-shell">
    <aside class="sidebar" id="site-sidebar" aria-label="Admin navigation">
        <a class="brand sidebar-brand" href="<?php echo $layoutScannerOnly ? 'scanner.php' : 'dashboard.php'; ?>">
            <div class="brand-mark"><?php echo brand_logo(); ?></div>
            <div>
                <strong>Campus Presence</strong>
                <span>Admin portal</span>
            </div>
        </a>
        <nav class="side-nav" aria-label="Admin navigation">
            <?php if (admin_can_any(['dashboard.view', 'analytics.view', 'scanner.use', 'scans.view'])): ?><div class="side-nav-group-label">Overview</div><?php endif; ?>
            <?php if (admin_can('dashboard.view')): ?><a class="side-link <?php echo $activeNav === 'home' ? 'is-active' : ''; ?>" href="dashboard.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-home"/></svg><span>Dashboard</span></a><?php endif; ?>
            <?php if (admin_can('analytics.view')): ?><a class="side-link <?php echo $activeNav === 'analytics' ? 'is-active' : ''; ?>" href="analytics.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-chart"/></svg><span>Analytics</span></a><?php endif; ?>
            <?php if (admin_can('scanner.use')): ?><a class="side-link <?php echo $activeNav === 'scanner' ? 'is-active' : ''; ?>" href="scanner.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-scan"/></svg><span>RFID Scanner</span></a><?php endif; ?>
            <?php if (admin_can('scans.view')): ?><a class="side-link <?php echo $activeNav === 'scan-history' ? 'is-active' : ''; ?>" href="scan_history.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-history"/></svg><span>Scan History</span></a><?php endif; ?>
            <?php if (admin_can_any(['map.manage', 'emergency.control', 'occupancy.view', 'alerts.send', 'hotlines.manage'])): ?><div class="side-nav-group-label">Safety &amp; emergency</div><?php endif; ?>
            <?php if (admin_can_any(['map.manage', 'emergency.control'])): ?><a class="side-link <?php echo $activeNav === 'map-manager' ? 'is-active' : ''; ?>" href="map_manager.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-map"/></svg><span>Map Manager</span><span class="beta-badge">Beta</span></a><?php endif; ?>
            <?php if (admin_can('occupancy.view')): ?><a class="side-link <?php echo $activeNav === 'occupancy' ? 'is-active' : ''; ?>" href="occupancy.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-building"/></svg><span>Occupancy</span><span class="beta-badge">Beta</span></a><?php endif; ?>
            <?php if (admin_can('alerts.send')): ?><a class="side-link <?php echo $activeNav === 'announcements' ? 'is-active' : ''; ?>" href="announcements.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-megaphone"/></svg><span>Campus Alerts</span></a><?php endif; ?>
            <?php if (admin_can('hotlines.manage')): ?><a class="side-link <?php echo $activeNav === 'hotlines' ? 'is-active' : ''; ?>" href="hotlines.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-phone"/></svg><span>Emergency Hotlines</span></a><?php endif; ?>
            <?php if (ticket_teams_for_staff()): ?><a class="side-link <?php echo $activeNav === 'tickets' ? 'is-active' : ''; ?>" href="tickets.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-ticket"/></svg><span>Tickets</span><?php if ($ticketWaitingCount > 0): ?><span class="nav-count"><?php echo $ticketWaitingCount > 99 ? '99+' : $ticketWaitingCount; ?></span><?php endif; ?></a><?php endif; ?>
            <?php if (admin_can_any(['security.view', 'audit.view'])): ?><div class="side-nav-group-label">Security</div><?php endif; ?>
            <?php if (admin_can('security.view')): ?><a class="side-link <?php echo $activeNav === 'security' ? 'is-active' : ''; ?>" href="security.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-shield"/></svg><span>Security Logs</span><?php if ($userReportCount + $flaggedScanCount > 0): ?><span class="nav-count"><?php echo $userReportCount + $flaggedScanCount > 99 ? '99+' : $userReportCount + $flaggedScanCount; ?></span><?php endif; ?></a><?php endif; ?>
            <?php if (admin_can('audit.view')): ?><a class="side-link <?php echo $activeNav === 'audit' ? 'is-active' : ''; ?>" href="audit.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-clipboard"/></svg><span>Admin Audit</span></a><?php endif; ?>
            <?php if (admin_can_any(['users.view', 'users.manage'])): ?><div class="side-nav-group-label">People</div><?php endif; ?>
            <?php if (admin_can('users.view')): ?><a class="side-link <?php echo $activeNav === 'users' ? 'is-active' : ''; ?>" href="users.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-users"/></svg><span>User Management</span></a><?php endif; ?>
            <?php if (admin_can('users.manage')): ?><a class="side-link <?php echo $activeNav === 'role-requests' ? 'is-active' : ''; ?>" href="role_requests.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-user-check"/></svg><span>Role Requests</span><?php if ($pendingRoleCount > 0): ?><span class="nav-count"><?php echo $pendingRoleCount > 99 ? '99+' : $pendingRoleCount; ?></span><?php endif; ?></a><?php endif; ?>
            <div class="side-nav-group-label">System</div>
            <?php if (staff_user_role_allowed(staff_role())): ?><a class="side-link" href="user_portal.php" data-no-offline><svg class="nav-icon" aria-hidden="true"><use href="#icon-users"/></svg><span>My user portal</span></a><?php endif; ?>
            <a class="side-link <?php echo $activeNav === 'settings' ? 'is-active' : ''; ?>" href="settings.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-user"/></svg><span>Profile</span></a>
            <?php if (!$layoutScannerOnly): ?><a class="side-link <?php echo $activeNav === 'feedback' ? 'is-active' : ''; ?>" href="feedback.php"><svg class="nav-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1 6.2-5.5-2.9-5.5 2.9 1-6.2L3 9.6l6.2-.9Z"/></svg><span>Rate Campus Presence</span></a><?php endif; ?>
            <?php if (admin_can('backup.manage')): ?><a class="side-link <?php echo $activeNav === 'backup' ? 'is-active' : ''; ?>" href="backup.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-settings"/></svg><span>Advanced settings</span></a><?php endif; ?>
            <?php if (admin_can('rbac.manage')): ?><a class="side-link <?php echo $activeNav === 'rbac' ? 'is-active' : ''; ?>" href="rbac.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-key"/></svg><span>Roles &amp; access</span></a><?php endif; ?>
        </nav>
        <div class="sidebar-footer">
            <?php $layoutAdminName = trim(($layoutAdmin['first_name'] ?? '') . ' ' . ($layoutAdmin['last_name'] ?? '')) ?: ($layoutAdmin['username'] ?? 'Admin'); ?>
            <div class="sidebar-account">
                <a class="sidebar-account-link" href="settings.php" title="Your profile">
                    <span class="sidebar-avatar" aria-hidden="true"><?php if (!empty($layoutAdmin['profile_picture'])): ?><img src="../<?php echo e($layoutAdmin['profile_picture']); ?>" alt=""><?php else: ?><?php echo e(user_initials($layoutAdmin)); ?><?php endif; ?></span>
                    <span class="sidebar-account-copy"><strong><?php echo e($layoutAdminName); ?></strong><small><?php echo e(RBAC_STAFF_ROLES[staff_role()]['label'] === 'Admin' ? 'Administrator' : RBAC_STAFF_ROLES[staff_role()]['label'] . ' staff'); ?></small></span>
                </a>
                <form method="post" action="/CampusPresense_2.0/logout.php"><button class="btn-logout sidebar-logout" type="submit" aria-label="Log out" title="Log out"><svg class="nav-icon" aria-hidden="true"><use href="#icon-logout"/></svg></button></form>
            </div>
            <p class="sidebar-credits"><?php echo legal_links('../', true); ?><br>© <?php echo date('Y'); ?> Campus Presence</p>
        </div>
<svg class="icon-defs" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><symbol id="icon-chart" viewBox="0 0 24 24"><path d="M4 20V10m6 10V4m6 16v-7m4 7H2"/></symbol><symbol id="icon-home" viewBox="0 0 24 24"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-6v-7h-4v7H4a1 1 0 0 1-1-1z"/></symbol><symbol id="icon-megaphone" viewBox="0 0 24 24"><path d="M3 11v2a1 1 0 0 0 1 1h2l5 4V6L6 10H4a1 1 0 0 0-1 1Zm12-3a5 5 0 0 1 0 8m3-11a9 9 0 0 1 0 14"/></symbol><symbol id="icon-user-check" viewBox="0 0 24 24"><path d="M15 21v-2a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm7 0 2 2 4-4"/></symbol><symbol id="icon-map" viewBox="0 0 24 24"><path d="M9 4 3 6v14l6-2 6 2 6-2V4l-6 2-6-2Zm0 0v14m6-12v14"/></symbol><symbol id="icon-user" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></symbol><symbol id="icon-ticket" viewBox="0 0 24 24"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><path d="M8 9h8M8 13h5"/></symbol><symbol id="icon-settings" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="m19 15 2 1-2 3-2-1-2 1v2h-4v-2l-2-1-2 1-2-3 2-1v-2l-2-1 2-3 2 1 2-1V7h4v2l2 1 2-1 2 3-2 1z" transform="translate(-1 -1)"/></symbol><symbol id="icon-history" viewBox="0 0 24 24"><path d="M3 12a9 9 0 1 0 2.6-6.4L3 8"/><path d="M3 3v5h5m4-1v5l3 2"/></symbol><symbol id="icon-scan" viewBox="0 0 24 24"><path d="M4 7V4h3M17 4h3v3M20 17v3h-3M7 20H4v-3M7 12h10M9 9v6m6-6v6"/></symbol><symbol id="icon-shield" viewBox="0 0 24 24"><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/></symbol><symbol id="icon-users" viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2m6-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm12 10v-2a4 4 0 0 0-3-3.9m-1-12a4 4 0 0 1 0 7.8"/></symbol><symbol id="icon-clipboard" viewBox="0 0 24 24"><rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4.5V3h6v1.5M9 10h6m-6 4h6m-6 4h3"/></symbol><symbol id="icon-database" viewBox="0 0 24 24"><ellipse cx="12" cy="5.5" rx="8" ry="2.5"/><path d="M4 5.5v13c0 1.4 3.6 2.5 8 2.5s8-1.1 8-2.5v-13M4 12c0 1.4 3.6 2.5 8 2.5s8-1.1 8-2.5"/></symbol><symbol id="icon-phone" viewBox="0 0 24 24"><path d="M5 4h3.5l1.7 4.3-2.2 1.4a11 11 0 0 0 6.3 6.3l1.4-2.2L20 15.5V19a1.5 1.5 0 0 1-1.6 1.5A16.5 16.5 0 0 1 3.5 5.6 1.5 1.5 0 0 1 5 4Z"/></symbol><symbol id="icon-key" viewBox="0 0 24 24"><circle cx="8" cy="15" r="4"/><path d="m10.8 12.2 8.7-8.7M16 7l2.5 2.5M14 9l2 2"/></symbol><symbol id="icon-building" viewBox="0 0 24 24"><path d="M4 21V5a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v16M15 10h4a1 1 0 0 1 1 1v10M2.5 21h19M8 8h3M8 12h3M8 16h3"/></symbol><symbol id="icon-logout" viewBox="0 0 24 24"><path d="M10 17l5-5-5-5m5 5H3m9-9h6a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-6"/></symbol></svg>
    </aside>
    <div class="app-main">
        <header class="app-top">
            <button class="sidebar-toggle" type="button" aria-controls="site-sidebar" aria-expanded="true" aria-label="Hide navigation" title="Hide navigation"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg></button>
            <div class="topbar-title"><span class="topbar-crumb"><?php echo e($layoutSection); ?></span><h1><?php echo e($pageHeading); ?></h1></div>
            <?php if (!$layoutScannerOnly): ?><form class="topbar-search" method="get" action="security.php" role="search"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg><input type="search" name="q" aria-label="Search users, logs, or RFID tags" placeholder="Search users, logs, RFID tags…" data-topbar-search><kbd class="topbar-kbd" title="Press / to search">/</kbd></form><?php endif; ?>
            <span class="topbar-date"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg><span><?php echo e(date('D, M j')); ?></span><time class="topbar-clock" data-topbar-clock><?php echo e(date('g:i A')); ?></time></span>
            <?php if (($layoutTutorial = staff_tutorial_for((string) $activeNav)) !== null) echo staff_tutorial($layoutTutorial); ?>
            <button type="button" class="topbar-icon" data-print-page title="Print or save as PDF (Ctrl+P)" aria-label="Print or save as PDF"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 9V3h10v6M7 17H4.5A1.5 1.5 0 0 1 3 15.5v-5A1.5 1.5 0 0 1 4.5 9h15a1.5 1.5 0 0 1 1.5 1.5v5a1.5 1.5 0 0 1-1.5 1.5H17"/><path d="M7 14h10v7H7z"/></svg></button>
            <?php if (!$layoutScannerOnly) echo render_bell('admin', $notificationTotal); ?>
        </header>
        <main class="app-content">
            <!-- Only on paper (assets/js/print.js): who we are, what this is, and when and by whom it was printed. -->
            <div class="print-brand" aria-hidden="true">
                <span class="print-brand-mark"><?php echo brand_logo(); ?></span>
                <span class="print-brand-name"><strong>Campus Presence</strong><small>EVSU – Ormoc City Campus · Staff portal</small></span>
                <span class="print-brand-meta"><strong><?php echo e($pageHeading); ?></strong><small>Printed <time data-print-time><?php echo e(date('M j, Y, g:i A')); ?></time> by <?php echo e($layoutAdminName ?? (current_admin()['username'] ?? 'staff')); ?></small></span>
            </div>
<?php if (!in_array($activeNav, ['map-manager', 'occupancy'], true) && windows_app_banner_due()): // console in a Windows browser (not over the full-screen maps); "Not now" hides it for 30 days on this browser ?>
            <?php echo app_banner('cp_staff_app_banner_off', '../download_windows.php', 'Get the Windows app', 'Run the console in its own window from the Start menu, with the offline scanner ready when the internet drops.', '<rect x="3" y="4" width="18" height="13" rx="2"/><path d="M8 21h8M12 17v4"/>'); ?>
<?php endif; ?>
<?php if (staff_role() === 'adviser'): // view-only account (includes/adviser.php) ?>
            <div class="adviser-note" role="status"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg><span><strong>View only.</strong> Look around freely: nothing you press is saved or sent, and people's names and ID numbers are hidden.</span></div>
<?php endif; ?>
<?php $layoutEmergency = safety_emergency($conn); if ($layoutEmergency['active'] && $activeNav !== 'map-manager'): ?>
            <div class="emergency-banner emergency-banner-compact" role="status">
                <span class="emergency-banner-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/></svg></span>
                <?php $onFor = $layoutEmergency['startedAt'] ? intdiv(max(0, time() - strtotime($layoutEmergency['startedAt'])), 60) : 0; ?>
                <div><strong>Emergency mode is on<?php echo $onFor ? ' · ' . e(emergency_duration_text($onFor)) : ''; ?></strong><p><?php echo $onFor >= EMERGENCY_REMINDER_MINUTES && admin_can('emergency.control')
                    ? 'Still needed? It stays on until someone ends it. End it when it is over so everyone gets the all-clear.'
                    : 'Users see the emergency banner and safety map. It stays on until someone ends it.'; ?></p></div>
                <?php if (!$layoutScannerOnly): ?><a class="emergency-banner-link" href="map_manager.php?tab=safety"><?php echo admin_can('emergency.control') ? 'Keep or end' : 'Manage'; ?></a><?php endif; ?>
            </div>
<?php endif; ?>
