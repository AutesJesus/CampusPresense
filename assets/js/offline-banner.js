// The bar along the top of every page:
// - "You're offline…" while the device has no connection (wording per page: <body data-offline-message="…">);
// - "You're viewing a copy saved at …" when the staff portal opened a page saved on this device
//   (admin-sw.js marks those with <meta name="campus-saved-copy">), with a Reload button once back online;
// - a short "Back online." when the connection returns.
(() => {
    if (window.campusOfflineBanner) return;
    window.campusOfflineBanner = true;
    const message = document.body.dataset.offlineMessage || "You're offline. Some features won't work until the connection is back.";
    const savedAt = document.querySelector('meta[name="campus-saved-copy"]')?.content;
    const bar = document.createElement('div');
    bar.className = 'offline-banner';
    bar.setAttribute('role', 'status');
    bar.setAttribute('aria-live', 'polite');
    bar.hidden = true;
    bar.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 8.8a15 15 0 0 1 4.2-2.6M9.5 5.2A15 15 0 0 1 22 8.8M5 12.4a10 10 0 0 1 3.4-2M12.6 9.4A10 10 0 0 1 19 12.4M8.5 15.9a5 5 0 0 1 7 0M12 20h.01M3 3l18 18"/></svg><span></span><a class="offline-banner-map" hidden>Map</a><button type="button" hidden>Reload</button>';
    document.body.prepend(bar);
    const text = bar.querySelector('span');
    const reload = bar.querySelector('button');
    // User portal: the campus map works offline, so the bar links to it (body data-offline-map).
    const mapLink = bar.querySelector('.offline-banner-map');
    const mapHref = document.body.dataset.offlineMap;
    if (mapHref) mapLink.href = mapHref;
    // Staff portal: the same button opens the Offline Scanner (body data-offline-map-label).
    if (document.body.dataset.offlineMapLabel) mapLink.textContent = document.body.dataset.offlineMapLabel;
    const showMap = (on) => { mapLink.hidden = !(on && mapHref && !location.pathname.endsWith('/' + mapHref)); };
    reload.addEventListener('click', () => location.reload());
    const savedTime = () => {
        const time = savedAt ? new Date(savedAt) : null;
        if (!time || Number.isNaN(time.getTime())) return '';
        const sameDay = time.toDateString() === new Date().toDateString();
        return ' (saved ' + (sameDay ? '' : time.toLocaleDateString([], { month: 'short', day: 'numeric' }) + ', ') + time.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }) + ')';
    };
    let hideTimer = 0;
    const open = (className, words, showReload) => {
        clearTimeout(hideTimer);
        bar.className = className;
        text.textContent = words;
        reload.hidden = !showReload;
        bar.hidden = false;
        requestAnimationFrame(() => { bar.classList.add('is-shown'); setHeight(); });
    };
    // The page moves down by the bar's height (it can wrap to two lines on a phone), so nothing hides under it.
    const setHeight = () => document.documentElement.style.setProperty('--offline-bar-h', bar.hidden ? '0px' : bar.offsetHeight + 'px');
    window.addEventListener('resize', setHeight);
    const show = (online, announce) => {
        document.documentElement.classList.toggle('is-offline', !online || Boolean(savedAt));
        showMap(!online || Boolean(savedAt));
        // The phone app has little room: one short line.
        if (!online && document.body.classList.contains('is-app')) return open('offline-banner', savedAt ? `Offline · saved copy${savedTime().replace(' (saved ', ' (')}` : 'Offline · most features need internet', false);
        if (!online) return open('offline-banner', savedAt ? `${message} Showing a saved copy${savedTime()}.` : message, false);
        if (savedAt) return open(announce ? 'offline-banner is-back' : 'offline-banner', announce ? `Back online. This page is a saved copy${savedTime()}.` : `The server didn't answer, so this is a copy saved on this device${savedTime()}. Most features need a connection.`, true);
        if (!announce || bar.hidden) { bar.hidden = true; setHeight(); return; }
        open('offline-banner is-back', 'Back online.', false);
        hideTimer = setTimeout(() => { bar.classList.remove('is-shown'); hideTimer = setTimeout(() => { bar.hidden = true; setHeight(); }, 300); }, 2500);
    };
    window.addEventListener('offline', () => show(false, true));
    window.addEventListener('online', () => show(true, true));
    show(navigator.onLine, false);
})();
