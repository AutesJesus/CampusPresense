// Live updates for the user portal, so nobody has to reload to see what changed.
// Every 15 seconds (and right away when the tab comes back into view) it asks user/live_status.php
// for a few small "versions". The bell, the sidebar count and the emergency banner are updated in
// place; when the data shown on the current page changed, the page content is quietly refreshed.

// "My location" on the emergency banner: an alternative to the campus map that also works offline. The phone's
// GPS finds where the person is, and the phone's maps app opens there (in the app through a geo: link).
(() => {
    if (window.campusMyLocation) return;
    window.campusMyLocation = true;
    const inApp = document.body.classList.contains('is-app');
    const open = (lat, lng) => {
        const here = lat === null ? '' : `${lat.toFixed(6)},${lng.toFixed(6)}`;
        location.href = inApp ? (here ? `geo:${here}?q=${here}(You are here)` : 'geo:0,0?q=my+location')
            : (here ? `https://www.google.com/maps/search/?api=1&query=${here}` : 'https://www.google.com/maps');
    };
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-my-location]');
        if (!button) return;
        if (!navigator.geolocation) { open(null, null); return; }
        const label = button.textContent;
        button.disabled = true;
        button.textContent = 'Finding you…';
        const done = () => { button.disabled = false; button.textContent = label; };
        navigator.geolocation.getCurrentPosition(
            (position) => { done(); open(position.coords.latitude, position.coords.longitude); },
            (error) => {
                done();
                if (error.code === error.PERMISSION_DENIED) alert('Location is off for Campus Presense. Turn it on in your phone settings, or open your maps app directly.');
                else open(null, null); // no GPS fix yet: the maps app finds the location itself
            },
            { enableHighAccuracy: true, timeout: 12000, maximumAge: 60000 }
        );
    });
})();

(() => {
    if (window.campusLiveUpdates) return;
    window.campusLiveUpdates = true;

    const INTERVAL = 15000;
    const page = location.pathname.split('/').pop() || 'dashboard.php';
    // Which pages show which data (and so need their content refreshed when it changes).
    const PAGE_DATA = {
        'dashboard.php': ['scansVersion', 'notificationsVersion'],
        'history.php': ['scansVersion'],
        'notifications.php': ['notificationsVersion'],
        'campus_map.php': ['mapVersion', 'emergencyVersion', 'hotlinesVersion'],
        'hotlines.php': ['hotlinesVersion'],
    };
    let last = null, timer = null, busy = false, pendingRefresh = false;

    function setNavCount(count) {
        const link = document.querySelector('.side-nav a[href="notifications.php"]');
        if (!link) return;
        let badge = link.querySelector('.nav-count');
        if (!count) { badge?.remove(); return; }
        if (!badge) { badge = document.createElement('span'); badge.className = 'nav-count'; link.appendChild(badge); }
        badge.textContent = count > 99 ? '99+' : String(count);
    }

    function syncBanner(emergency) {
        const main = document.querySelector('main.app-content');
        if (!main) return;
        let banner = main.querySelector('[data-emergency-banner]');
        if (!emergency.active) { banner?.remove(); return; }
        if (!banner) {
            banner = document.createElement('div');
            banner.className = 'emergency-banner is-new';
            banner.setAttribute('role', 'alert');
            banner.dataset.emergencyBanner = '';
            banner.innerHTML = '<span class="emergency-banner-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/></svg></span><div><strong>Emergency in effect</strong><p></p></div>'
                + '<div class="emergency-banner-actions">' + (page === 'campus_map.php' ? '' : '<a class="emergency-banner-link" href="campus_map.php">Open safety map</a>')
                + '<button type="button" class="emergency-banner-link is-alt" data-my-location>My location</button></div>';
            main.prepend(banner);
            if (navigator.vibrate) navigator.vibrate([200, 100, 200]);
        }
        banner.querySelector('p').textContent = emergency.message;
    }

    // Avoid swapping the page while someone is typing, has a dialog open, or is mid-route on the map.
    function safeToRefresh() {
        const active = document.activeElement;
        if (active && active.closest('main') && active.matches('input, textarea, select, [contenteditable="true"]')) return false;
        if (document.querySelector('main dialog[open]')) return false;
        return true;
    }
    async function refreshPage() {
        if (!window.campusRefreshPage) return;
        if (!safeToRefresh()) { pendingRefresh = true; return; }
        pendingRefresh = false;
        // On the campus map a route may be showing. New danger areas matter more than keeping it,
        // so refresh anyway and ask for a new route.
        const clearRoute = document.getElementById('clear-route');
        const hadRoute = Boolean(clearRoute && !clearRoute.hidden);
        try {
            await window.campusRefreshPage();
            const message = document.getElementById('map-message');
            if (message) message.textContent = hadRoute
                ? 'The safety map was just updated. Tap "Route to safety" again for an up-to-date route.'
                : 'The safety map was just updated.';
        } catch (_) { /* try again on the next change */ }
    }

    async function check() {
        if (busy || document.hidden) return;
        busy = true;
        try {
            const response = await fetch('live_status.php', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            if (!response.ok || !(response.headers.get('Content-Type') || '').includes('json')) return;
            const data = await response.json();
            data.emergencyVersion = data.emergency.version;

            document.dispatchEvent(new CustomEvent('campus:bell-count', { detail: { count: data.unread } }));
            setNavCount(data.unread);
            syncBanner(data.emergency);

            if (last) {
                const changed = (PAGE_DATA[page] || []).some((key) => data[key] !== last[key]);
                if (changed || pendingRefresh) await refreshPage();
            }
            last = data;
        } catch (_) {
            /* Offline for a moment: try again next time. */
        } finally {
            busy = false;
        }
    }

    function schedule() {
        clearInterval(timer);
        timer = setInterval(check, INTERVAL);
    }
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { check(); schedule(); } });
    window.addEventListener('focus', check);
    // The phone app calls this when a push notification arrives while it's open.
    window.campusCheckNow = check;
    // After the user saves something, start from the new state instead of refreshing again.
    document.addEventListener('campus:ajax-form-complete', () => { last = null; check(); });
    check();
    schedule();
})();
