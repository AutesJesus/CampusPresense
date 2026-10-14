// Saves the Campus Map on this device so it opens without a connection (see user/offline-sw.js).
// Runs on every user portal page: the map is saved ahead of time, not only after someone opens it.
// Service workers need HTTPS (or localhost); elsewhere the portal simply works online only.
(() => {
    if (window.campusOfflineMap) return;
    window.campusOfflineMap = true;
    if (!('serviceWorker' in navigator) || !window.isSecureContext) return;

    navigator.serviceWorker.addEventListener('message', (event) => {
        if (event.data && event.data.type === 'campus-map-saved') {
            document.dispatchEvent(new CustomEvent('campus:map-saved', { detail: { at: event.data.at } }));
        }
    });
    const ask = (force) => navigator.serviceWorker.ready.then((registration) => registration.active && registration.active.postMessage({ type: 'save-map', force }));
    navigator.serviceWorker.register('offline-sw.js', { scope: './' })
        // At most every 10 minutes (opening the map itself already stores a fresh copy).
        .then(() => ask(false))
        .catch(() => { /* offline copy unavailable; the portal still works online */ });
    // Coming back online is a good moment to update the saved copy.
    window.addEventListener('online', () => ask(true));
    // Signing out removes the saved copy (logout.php also sends Clear-Site-Data, for browsers that support it).
    document.addEventListener('submit', (event) => {
        if (!(event.target instanceof HTMLFormElement) || !/logout\.php$/.test(event.target.getAttribute('action') || '')) return;
        caches.keys().then((keys) => keys.filter((key) => key.startsWith('campus-offline-')).forEach((key) => caches.delete(key)));
        navigator.serviceWorker.getRegistrations().then((list) => list.forEach((registration) => registration.unregister()));
    }, true);
})();
