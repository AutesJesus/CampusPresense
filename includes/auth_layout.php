<?php
// Shared layout for the sign-in pages (login, registration, password reset, sign-in codes).
// A branded panel on one side and the form on the other; on phones the panel shrinks to a header.

/** SVG icons used on the sign-in pages. */
const AUTH_ICONS = [
    'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    'lock' => '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
    'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
    'phone' => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>',
    'school' => '<path d="m2 9 10-5 10 5-10 5-10-5Z"/><path d="M6 11v5c0 1.7 2.7 3 6 3s6-1.3 6-3v-5"/>',
    'card' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h4"/>',
    'shield' => '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/>',
    'scan' => '<path d="M4 7V4h3M17 4h3v3M20 17v3h-3M7 20H4v-3M7 12h10"/>',
    'bell' => '<path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/>',
    'map' => '<path d="M9 4 3 6v14l6-2 6 2 6-2V4l-6 2-6-2Zm0 0v14m6-12v14"/>',
    'chart' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
    'arrow' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
];

function auth_icon(string $name): string
{
    return '<svg viewBox="0 0 24 24" aria-hidden="true">' . (AUTH_ICONS[$name] ?? '') . '</svg>';
}

/**
 * Opens a sign-in page.
 *   base:   path prefix to the site root ('' or '../')
 *   portal: 'user' or 'admin' (changes the side panel)
 *   wide:   true for long forms such as registration
 */
function auth_page_start(string $title, array $options = []): void
{
    $base = $options['base'] ?? '';
    $portal = $options['portal'] ?? 'user';
    $wide = !empty($options['wide']);
    $stylesheet = $base . 'assets/css/style.css?v=' . (int) filemtime(__DIR__ . '/../assets/css/style.css');
    $features = $portal === 'admin'
        ? [['scan', 'Gate scanner and live activity'], ['shield', 'Security reports and flagged cards'], ['map', 'Emergency map and campus alerts']]
        : [['scan', 'Tap in and out with your campus ID'], ['chart', 'See your attendance, day by day'], ['bell', 'Campus alerts and safety updates']];
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="<?php echo is_user_app() ? 'width=device-width, initial-scale=0.88, minimum-scale=0.88' : 'width=device-width, initial-scale=1.0'; ?>">
    <meta name="csrf-token" content="<?php echo e(csrf_token()); ?>">
    <title><?php echo e($title); ?> | Campus Presense</title>
    <?php echo page_head_guard() . page_head_icons($base); ?>
    <link rel="preload" href="<?php echo e($base); ?>assets/fonts/plus-jakarta-sans-latin.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?php echo e($stylesheet); ?>">
</head>
<body class="auth-body page-enter<?php echo is_user_app() ? ' is-app' : ''; ?>">
<div class="auth-shell auth-<?php echo e($portal); ?><?php echo $wide ? ' is-wide' : ''; ?>">
    <aside class="auth-brand">
        <a class="auth-logo" href="<?php echo e($base); ?><?php echo is_staff_app() ? 'admin/login.php' : (is_user_app() ? 'login.php' : 'index.php'); ?>"><span class="brand-mark"><?php echo brand_logo(); ?></span><span><strong>Campus Presense</strong><small><?php echo $portal === 'admin' ? 'Admin console' : 'Campus access'; ?></small></span></a>
        <div class="auth-brand-copy">
            <h1><?php echo $portal === 'admin' ? 'Run campus gates with confidence.' : 'Your campus access, in one place.'; ?></h1>
            <p><?php echo $portal === 'admin' ? 'Monitor entries and exits, respond to reports, and keep everyone safe.' : 'Track your attendance, manage your campus ID and stay informed during emergencies.'; ?></p>
            <ul class="auth-features">
                <?php foreach ($features as [$icon, $text]): ?><li><span><?php echo auth_icon($icon); ?></span><?php echo e($text); ?></li><?php endforeach; ?>
            </ul>
        </div>
        <p class="auth-brand-foot">© <?php echo date('Y'); ?> Campus Presense · RFID gate access</p>
    </aside>
    <main class="auth-main">
        <div class="auth-panel">
            <div class="auth-mobile-brand" aria-hidden="true"><span class="auth-mobile-mark"><?php echo brand_logo_animated('is-intro'); ?></span><strong>Campus Presense</strong><small>Student &amp; employee portal</small></div>
    <?php
}

function auth_page_end(string $base = ''): void
{
    ?>
            <p class="auth-legal-links"><?php echo legal_links($base); ?><br><?php echo e(project_copyright()); ?> Capstone project, pilot testing.</p>
        </div>
    </main>
</div>
<div class="auth-loader" data-auth-loader hidden>
    <div class="auth-loader-card" role="status" aria-live="polite">
        <span class="auth-loader-mark"><?php echo brand_logo_animated('is-loading'); ?></span>
        <strong data-auth-loader-title>Signing you in</strong>
        <span class="auth-loader-bar" aria-hidden="true"><i></i></span>
    </div>
</div>
<script>
    // Sign-in loading screen: after a sign-in form is sent (and passed the browser's checks), show the
    // drawing logo until the next page arrives. Hidden again if the person comes back with the Back button.
    (() => {
        const loader = document.querySelector('[data-auth-loader]');
        if (!loader) return;
        const hide = () => { loader.classList.remove('is-visible'); loader.hidden = true; };
        document.querySelectorAll('form[data-login-loader]').forEach((form) => form.addEventListener('submit', () => {
            setTimeout(() => {
                const title = form.dataset.loginLoader;
                if (title) loader.querySelector('[data-auth-loader-title]').textContent = title;
                loader.hidden = false;
                requestAnimationFrame(() => loader.classList.add('is-visible'));
            }, 0);
        }));
        window.addEventListener('pageshow', (event) => { if (event.persisted) hide(); });
    })();
    // Sign-in pause countdown: keeps the button disabled until the pause ends, then re-enables it.
    (() => {
        const notice = document.querySelector('[data-lock-seconds]');
        if (!notice) return;
        const end = Date.now() + Number(notice.dataset.lockSeconds) * 1000;
        const buttons = document.querySelectorAll('.auth-submit');
        const clock = notice.querySelector('[data-lock-clock]');
        const tick = () => {
            const left = Math.max(0, Math.ceil((end - Date.now()) / 1000));
            clock.textContent = `${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`;
            buttons.forEach((button) => { button.disabled = left > 0; });
            if (left > 0) return setTimeout(tick, 500);
            notice.classList.add('is-over');
            notice.querySelector('p').innerHTML = '<strong>You can sign in again</strong><span>Check your username and password carefully.</span>';
            document.querySelectorAll('.auth-alert.is-error').forEach((alert) => alert.remove());
        };
        tick();
    })();
</script>
<script src="<?php echo e($base); ?>assets/js/offline-banner.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/offline-banner.js'); ?>"></script>
<script src="<?php echo e($base); ?>assets/js/motion.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/motion.js'); ?>"></script>
<script src="<?php echo e($base); ?>assets/js/password-toggle.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/password-toggle.js'); ?>"></script>
<?php legal_dialog($base); ?>
</body>
</html>
    <?php
}

/** Error / success messages at the top of a sign-in form. */
/** While sign-in is paused: a live countdown, and the page's submit button stays disabled until it ends. */
function auth_lock_notice(int $seconds): void
{
    if ($seconds <= 0) return;
    $clock = sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    echo '<div class="auth-lock" role="status" data-lock-seconds="' . $seconds . '"><span class="auth-lock-icon" aria-hidden="true">' . auth_icon('lock') . '</span>'
        . '<p><strong>Sign-in paused</strong><span>You can try again in <b data-lock-clock>' . $clock . '</b></span></p></div>';
}

function auth_alerts(?string $error, ?string $ok = null): void
{
    if ($error) echo '<div class="auth-alert is-error" role="alert"><span aria-hidden="true">!</span><p>' . e($error) . '</p></div>';
    if ($ok) echo '<div class="auth-alert is-ok" role="status"><span aria-hidden="true">✓</span><p>' . e($ok) . '</p></div>';
}
