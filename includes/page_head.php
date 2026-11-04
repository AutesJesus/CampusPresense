<?php
/**
 * Stops the "flash of a broken page" on slow connections. Some browsers (Firefox especially) can draw a
 * page before style.css has arrived, which shows giant icons and unstyled text for a moment.
 *
 * page_head_guard() goes in <head> BEFORE the style.css link:
 *  - the page background is painted in the right theme colour right away;
 *  - the page stays invisible until style.css has loaded (style.css turns it back on), and shows anyway
 *    after 3 seconds so a failed stylesheet can never leave a blank page;
 *  - icons without a size are capped at text size until style.css takes over (--cp-icon).
 */
function page_head_guard(string $theme = 'light'): string
{
    $background = $theme === 'dark' ? '#17161a' : '#f6f5f3';
    return '<meta name="color-scheme" content="' . ($theme === 'dark' ? 'dark' : 'light') . '">'
        . '<style id="cp-guard">html{background:' . $background . '}'
        . 'body{opacity:0;animation:cp-guard-show 0s 3s forwards}@keyframes cp-guard-show{to{opacity:1}}'
        . ':where(svg:not([width]):not([height])){width:var(--cp-icon,1.25em);height:var(--cp-icon,1.25em)}</style>';
}

/** Browser-tab and home-screen icons. The SVG (newer browsers) adapts to dark tab bars; the PNGs are fallbacks. */
function page_head_icons(string $base = ''): string
{
    $icon = static fn(string $file): string => e($base . 'assets/img/' . $file) . '?v=' . (int) @filemtime(__DIR__ . '/../assets/img/' . $file);
    return '<link rel="icon" href="' . $icon('favicon-32.png') . '" sizes="32x32" type="image/png">'
        . '<link rel="icon" href="' . $icon('favicon.svg') . '" type="image/svg+xml">'
        . '<link rel="apple-touch-icon" href="' . $icon('apple-touch-icon.png') . '">'
        . page_head_share();
}

/**
 * The link preview when the site is shared (Messenger, Facebook, Discord…): the logo card in assets/img/share.png.
 * Without it, those apps pick any picture on the page, such as a team photo from the About section.
 */
function page_head_share(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $host = preg_replace('/[^A-Za-z0-9.:-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'campus-presence.site'));
    $image = ($https ? 'https' : 'http') . '://' . $host . '/CampusPresense_2.0/assets/img/share.png?v=' . (int) @filemtime(__DIR__ . '/../assets/img/share.png');
    // A page can set its own text first ($GLOBALS['pageDescription']), e.g. the download pages.
    $text = (string) ($GLOBALS['pageDescription'] ?? 'RFID campus attendance and safety for EVSU - Ormoc City Campus: your attendance, campus ID, safety map and alerts.');
    return '<meta name="description" content="' . e($text) . '">'
        . '<meta property="og:type" content="website"><meta property="og:site_name" content="Campus Presence"><meta property="og:title" content="Campus Presence">'
        . '<meta property="og:description" content="' . e($text) . '">'
        . '<meta property="og:image" content="' . e($image) . '"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:image:alt" content="Campus Presence logo">'
        . '<meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="' . e($image) . '">';
}

/**
 * The Campus Presence mark (a campus building in a location pin), drawn inline so it appears instantly.
 * Used inside .brand-mark tiles; the full logo with the wordmark is assets/img/logo.svg.
 */
function brand_logo(): string
{
    return '<svg class="brand-logo" viewBox="4 7 98 98" width="40" height="40" aria-hidden="true" focusable="false">'
        . '<g fill="none" stroke-linecap="round" stroke-linejoin="round">'
        . '<path d="M53 12C34 12 19 27 19 46c0 25 34 55 34 55s34-30 34-55c0-19-15-34-34-34Z" stroke="#b4505a" stroke-width="6"/>'
        . '<path d="M35 59V43l18-12 18 12v16M42 59V48h22v11M52 59V49" stroke="#2a292e" stroke-width="5"/>'
        . '<path d="M43 72h20" stroke="#b4505a" stroke-width="5"/></g></svg>';
}

/**
 * The logo split into its strokes so CSS can draw it: the pin outline, the building, its door and the base
 * line. Each stroke has pathLength="1", so the drawing animation works the same whatever the stroke's real length.
 * $class adds a modifier: 'is-intro' draws once (landing page), 'is-loading' draws over and over (sign-in).
 */
function brand_logo_animated(string $class = 'is-intro'): string
{
    $path = static fn(string $part, string $d, string $color, int $width): string
        => '<path class="bl-' . $part . '" pathLength="1" d="' . $d . '" stroke="' . $color . '" stroke-width="' . $width . '"/>';
    return '<svg class="brand-logo brand-logo-animated ' . e($class) . '" viewBox="4 7 98 98" width="40" height="40" aria-hidden="true" focusable="false">'
        . '<g fill="none" stroke-linecap="round" stroke-linejoin="round">'
        . $path('pin', 'M53 12C34 12 19 27 19 46c0 25 34 55 34 55s34-30 34-55c0-19-15-34-34-34Z', '#b4505a', 6)
        . '<g class="bl-home">'
        . $path('roof', 'M35 59V43l18-12 18 12v16', '#2a292e', 5)
        . $path('door', 'M42 59V48h22v11', '#2a292e', 5)
        . $path('post', 'M52 59V49', '#2a292e', 5)
        . '</g>'
        . $path('base', 'M43 72h20', '#b4505a', 5)
        . '</g></svg>';
}

/** True inside the Campus Presence Staff Windows app (it adds "CampusPresenseStaff" to its browser name). */
function is_staff_app(): bool
{
    return str_contains((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 'CampusPresenseStaff/');
}

/**
 * True inside the Campus Presence Android app for students and employees: "CampusPresenseUser" in its browser
 * name, or its campus_app cookie (pages the app saves for offline use are fetched without the browser name).
 */
function is_user_app(): bool
{
    return str_contains((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 'CampusPresenseUser/') || ($_COOKIE['campus_app'] ?? '') === 'user';
}

/** <link> tags for the self-hosted map library (assets/vendor), for a page's <head>. $base is '' or '../'. */
function page_head_leaflet(string $base = '', bool $draw = false): string
{
    $link = static fn(string $path): string => '<link rel="stylesheet" href="' . e($base . 'assets/vendor/' . $path) . '">';
    return $link('leaflet/leaflet.css') . ($draw ? $link('leaflet-draw/leaflet.draw.css') : '');
}
