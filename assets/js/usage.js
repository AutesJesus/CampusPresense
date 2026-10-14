// Counts uses of a few user-portal features for the Analytics page (totals only): hotline Call / Text /
// Copy, "Route to safety" and the test point. One small background request per tap; never blocks the tap.
(() => {
    if (window.campusUsage || !navigator.sendBeacon) return;
    window.campusUsage = true;
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    if (!token) return;
    const endpoint = new URL('usage.php', document.currentScript?.dataset.base || location.href).href;
    const send = (event) => {
        const data = new FormData();
        data.append('_csrf', token);
        data.append('event', event);
        navigator.sendBeacon(endpoint, data);
    };
    document.addEventListener('click', (event) => {
        const target = event.target.closest('a[href^="tel:"], a[href^="sms:"], [data-copy], #find-nearest, #test-point');
        if (!target || target.disabled) return;
        const href = target.getAttribute('href') || '';
        if (href.startsWith('tel:')) send('hotline.call');
        else if (href.startsWith('sms:')) send('hotline.text');
        else if (target.hasAttribute('data-copy')) send('hotline.copy');
        else if (target.id === 'find-nearest') send('map.route');
        else if (target.id === 'test-point' && target.getAttribute('aria-pressed') !== 'true') send('map.test_point');
    }, true);
})();
