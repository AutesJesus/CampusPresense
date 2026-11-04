        </main>
    </div>
</div>
<?php // The main places as a tab bar along the bottom, within thumb reach (the app and browsers alike).
    $appTabs = [['home', 'dashboard.php', 'icon-home', 'Home', true], ['history', 'history.php', 'icon-history', 'History', user_can('user.history')],
        ['campus-map', 'campus_map.php', 'icon-map', 'Map', user_can('user.campus_map')], ['hotlines', 'hotlines.php', 'icon-phone', 'Hotlines', user_can('user.hotlines')],
        ['profile', 'settings.php', 'icon-users', 'Profile', true]]; ?>
<nav class="app-tabbar" aria-label="Main">
    <?php foreach ($appTabs as [$key, $href, $icon, $label, $allowed]): if (!$allowed) continue; ?>
    <a href="<?php echo $href; ?>" class="<?php echo ($activeNav ?? '') === $key ? 'is-active' : ''; ?>"<?php echo ($activeNav ?? '') === $key ? ' aria-current="page"' : ''; ?>><svg class="nav-icon" aria-hidden="true"><use href="#<?php echo $icon; ?>"/></svg><span><?php echo $label; ?></span></a>
    <?php endforeach; ?>
</nav>
<script>
    (() => {
        // Tab bar: a line slides to the tab that is open, and the tapped icon gives a little bounce. On the next page
        // the line starts from the tab you came from, so it looks like one motion. The tapped tab lights up at once.
        const tabbar = document.querySelector('.app-tabbar');
        if (tabbar) {
            const tabs = [...tabbar.querySelectorAll('a')];
            const ink = document.createElement('span');
            ink.className = 'app-tabbar-ink';
            ink.setAttribute('aria-hidden', 'true');
            tabbar.append(ink);
            const place = (tab, animate) => {
                if (!tab) { ink.hidden = true; return; }
                ink.hidden = false;
                ink.classList.toggle('is-still', !animate);
                const box = tab.getBoundingClientRect(), bar = tabbar.getBoundingClientRect();
                ink.style.transform = `translateX(${box.left - bar.left + box.width / 2 - 16}px)`;
            };
            const active = tabbar.querySelector('a.is-active');
            let from = -1;
            try { from = Number(sessionStorage.getItem('cp-tab-from') ?? -1); sessionStorage.removeItem('cp-tab-from'); } catch (_) { /* storage blocked */ }
            place(tabs[from] && tabs[from] !== active ? tabs[from] : active, false);
            requestAnimationFrame(() => requestAnimationFrame(() => place(active, true)));
            window.addEventListener('resize', () => place(tabbar.querySelector('a.is-active'), false));
            tabs.forEach((tab) => tab.addEventListener('click', () => {
                try { sessionStorage.setItem('cp-tab-from', String(tabs.indexOf(tabbar.querySelector('a.is-active')))); } catch (_) { /* storage blocked */ }
                tabs.forEach((other) => other.classList.toggle('is-active', other === tab));
                tab.classList.remove('is-pressed');
                void tab.offsetWidth; // restart the bounce
                tab.classList.add('is-pressed');
                place(tab, true);
            }));
        }
<?php if (!is_user_app()): ?>
        // A phone browser opens the full Notifications page from the bell, like the app; a computer keeps the drop-down.
        document.addEventListener('click', (event) => {
            if (!event.target.closest('.notification-bell') || !window.matchMedia('(max-width: 900px)').matches) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            location.href = 'notifications.php';
        }, true);
<?php endif; ?>
    })();
</script>
<?php if (is_user_app()): // the phone app only: the location check, push and Android prompts ?>
<?php // Opening the app checks once (on the phone) whether it is inside or outside the fence: assets/js/presence-here.js ?>
<script>window.campusFence = <?php echo json_encode(presence_fence($conn)); ?>; window.campusFenceBuffer = <?php echo PRESENCE_FENCE_BUFFER_METRES; ?>;
window.campusGrid = <?php echo json_encode(presence_grid($conn)); ?>;
window.campusBuildings = <?php echo json_encode(array_values(array_filter(array_map(static fn($b) => isset($b['polygon']['coordinates'][0]) ? ['id' => $b['id'], 'ring' => array_map(static fn($p) => [round((float) $p[1], 7), round((float) $p[0], 7)], $b['polygon']['coordinates'][0])] : null, occupancy_buildings($conn))))); ?>;</script>
<script src="../assets/js/fence-buffer.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/fence-buffer.js'); ?>" defer></script>
<script src="../assets/js/presence-here.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/presence-here.js'); ?>" defer></script>
<script>
    (() => {
        // On a phone the bell opens the full Notifications page (easier to read than a pop-up).
        document.addEventListener('click', (event) => {
            if (!event.target.closest('.notification-bell')) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            location.href = 'notifications.php';
        }, true);
        // Push notifications: link this phone to the account once per app launch (the app calls campusPushReady
        // again when Firebase hands it a token later), and ask Android for permission if push is on.
        const app = window.CampusApp;
        if (app && app.pushToken) {
            window.campusPushReady = () => {
                const token = app.pushToken();
                if (!token || !navigator.onLine) return;
                const body = new URLSearchParams({ _csrf: document.querySelector('meta[name="csrf-token"]').content, token });
                fetch('push_register.php', { method: 'POST', body, credentials: 'same-origin' })
                    .then((response) => response.ok ? response.json() : null)
                    .then((data) => { if (data && data.ok) app.pushRegistered(); })
                    .catch(() => {});
            };
            window.campusPushReady();
            <?php if (!isset($profile['receive_push_notifications']) || !empty($profile['receive_push_notifications'])): ?>if (app.askNotificationsOnce) app.askNotificationsOnce();<?php endif; ?>
        }
    })();
</script>
<?php endif; ?>
<script>
    const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
    document.querySelectorAll('form[method="post" i]').forEach((form) => {
        if (!form.querySelector('input[name="_csrf"]')) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = '_csrf';
            input.value = csrfToken;
            form.appendChild(input);
        }
    });
</script>
<script src="../assets/js/notification-bell.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/notification-bell.js'); ?>"></script>
<script src="../assets/js/sidebar.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/sidebar.js'); ?>"></script>
<script src="../assets/js/password-toggle.js"></script>
<script src="../assets/js/ajax-forms.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/ajax-forms.js'); ?>"></script>
<script src="../assets/js/offline-banner.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/offline-banner.js'); ?>"></script>
<script src="../assets/js/motion.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/motion.js'); ?>"></script>
<script src="../assets/js/live-updates.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/live-updates.js'); ?>"></script>
<script src="../assets/js/offline-map.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/offline-map.js'); ?>"></script>
<script src="../assets/js/usage.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/usage.js'); ?>"></script>
<script src="../assets/js/table-cards.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/table-cards.js'); ?>"></script>
<?php legal_dialog('../'); ?>
<?php logout_dialog($sidebarName ?? 'your account', true); ?>
</body>
</html>
