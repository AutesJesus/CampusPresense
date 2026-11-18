// Staff portal offline support (loaded on every staff page):
// - registers admin-sw.js, which keeps pages and files on this device so the portal opens without internet;
// - asks it to save the sidebar pages ahead of time (at most every 15 minutes, only while online);
// - deletes the saved pages before signing out, so the next person on this PC can't read them offline.
// Scans waiting on this device keep syncing in the background on any staff page (scan-queue-ui.js).
(() => {
    if (window.campusAdminOffline || !('serviceWorker' in navigator)) return;
    window.campusAdminOffline = true;
    const scope = new URL('./', location.href).pathname.endsWith('/admin/') ? './' : null;
    if (!scope) return;

    navigator.serviceWorker.register('admin-sw.js', { scope }).catch(() => {});
    // The first offline scanner kept its own helper; it's replaced by admin-sw.js.
    navigator.serviceWorker.getRegistrations().then((registrations) => {
        for (const registration of registrations) if (registration.scope.endsWith('/offline_scanner.php')) registration.unregister();
    }).catch(() => {});

    const warm = () => {
        if (!navigator.onLine || !navigator.serviceWorker.controller) return;
        const urls = [...document.querySelectorAll('.side-nav a[href]:not([data-no-offline]), .sidebar-account-link[href]')]
            .map((link) => new URL(link.getAttribute('href'), location.href))
            .filter((url) => url.origin === location.origin && url.pathname.endsWith('.php'))
            .map((url) => url.href);
        // The Offline Scanner is what works without internet (the offline bar and the desktop app open it): keep it ready.
        if (document.querySelector('.side-nav a[href$="scanner.php"]')) urls.unshift(new URL('offline_scanner.php', location.href).href);
        if (urls.length) navigator.serviceWorker.controller.postMessage({ type: 'warm', urls: [...new Set(urls)] });
    };
    window.addEventListener('load', () => setTimeout(warm, 4000));

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !/logout\.php$/.test(new URL(form.action, location.href).pathname) || form.dataset.pagesForgotten) return;
        event.preventDefault();
        form.dataset.pagesForgotten = '1';
        const forget = window.caches ? caches.delete('campus-admin-pages-v1') : Promise.resolve();
        Promise.race([forget, new Promise((resolve) => setTimeout(resolve, 1500))]).finally(() => form.submit());
    }, true);
})();
