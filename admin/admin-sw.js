// Keeps the staff portal usable without internet (scope: admin/).
// - Pages: fresh from the server when it answers within a few seconds; a copy of each page is kept, so
//   with no connection the last saved copy opens instead (marked so the page can say it's a saved copy).
//   Sidebar pages are also saved ahead of time (the page asks; see admin-offline.js).
// - Files (styles, scripts, the SQLite engine, pictures): fresh when online, the saved copy when not.
// - Actions (forms that change something) need the server: offline they get a short "needs internet" page.
//   Gate scans are the exception: the scanner pages keep them on the device (scan-queue.js).
// - Live data (notifications, live counts, sync calls) always goes to the network.
// Saved pages are deleted when someone signs out or reaches the sign-in page.
const PAGES = 'campus-admin-pages-v1';
const FILES = 'campus-admin-files-v1';
const KEEP = [PAGES, FILES];
const SCOPE = self.registration.scope; // …/admin/
const SITE = new URL('../', SCOPE).href; // …/CampusPresense_2.0/
const TIMEOUT = 20000;
const WARM_EVERY = 15 * 60 * 1000;
const NOT_PAGES = /\/(logout|login|user_portal|scan_sync|scan_events|live_status|dashboard_live|notifications_feed|notification_panel|notification_action)\.php$/;
const NOT_WARMED = /\/analytics\.php$/; // slow to build; saved when opened instead
const PRECACHE = [
    'assets/css/style.css', 'assets/js/scan-queue.js', 'assets/js/scan-queue-ui.js', 'assets/js/offline-banner.js', 'assets/js/admin-offline.js',
    'assets/js/offline-scanner.js', 'assets/js/ajax-forms.js', 'assets/js/motion.js', 'assets/js/sidebar.js',
    'assets/vendor/sqljs/sql-wasm.js', 'assets/vendor/sqljs/sql-wasm.wasm',
    'assets/img/favicon.svg', 'assets/img/favicon-32.png', 'assets/img/icon-192.png', 'assets/img/icon-512.png',
].map((path) => SITE + path);

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const cache = await caches.open(FILES);
        await Promise.all(PRECACHE.map((url) => fetch(url, { cache: 'reload' }).then((r) => r.ok && cache.put(url, r)).catch(() => {})));
        await self.skipWaiting();
    })());
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        for (const key of await caches.keys()) if ((key.startsWith('campus-admin-') || key.startsWith('campus-offline-scanner-')) && !KEEP.includes(key)) await caches.delete(key);
        await self.clients.claim();
    })());
});

// Online, a slow server gets 20 s before the saved copy is used; with no connection the saved copy shows at once.
const withTimeout = (promise) => Promise.race([promise, new Promise((_, reject) => setTimeout(() => reject(new Error('slow')), self.navigator.onLine === false ? 1500 : TIMEOUT))]);
const fileKey = (url) => url.origin + url.pathname; // files ignore ?v=… so a new version replaces the old one
const pageKey = (url) => url.href.split('#')[0];
const isFile = (url) => url.href.startsWith(SITE + 'assets/') || url.href.startsWith(SITE + 'uploads/');
const isPage = (url) => url.href.startsWith(SCOPE) && url.pathname.endsWith('.php') && !NOT_PAGES.test(url.pathname) && !url.searchParams.has('export');
const isSignIn = (url) => /\/(admin\/)?login\.php$/.test(url.pathname);

/** Saves a page response with when it was saved (shown on the saved copy). */
const savePage = async (key, response) => {
    if (!response.ok || response.redirected || !(response.headers.get('Content-Type') || '').includes('text/html')) return;
    const headers = new Headers(response.headers);
    headers.set('X-Campus-Saved-At', new Date().toISOString());
    const body = await response.clone().arrayBuffer();
    await (await caches.open(PAGES)).put(key, new Response(body, { status: 200, headers }));
};
/** A saved page, marked as a saved copy so the page shows "you're viewing a saved copy". */
const savedPage = async (url) => {
    const cache = await caches.open(PAGES);
    const hit = (await cache.match(pageKey(url))) || (await cache.match(url.origin + url.pathname, { ignoreSearch: true }));
    if (!hit) return null;
    const html = (await hit.text()).replace(/<head>/i, `<head><meta name="campus-saved-copy" content="${hit.headers.get('X-Campus-Saved-At') || ''}">`);
    return new Response(html, { headers: { 'Content-Type': 'text/html; charset=UTF-8' } });
};
const offlinePage = async (title, text) => {
    const saved = [];
    for (const request of await (await caches.open(PAGES)).keys()) {
        const url = new URL(request.url);
        const name = url.pathname.split('/').pop().replace('.php', '').replace(/_/g, ' ');
        if (!url.search) saved.push(`<li><a href="${url.href}">${name.charAt(0).toUpperCase() + name.slice(1)}</a></li>`);
    }
    return new Response(`<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>${title} | Campus Presence</title>
<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#1f1d22;color:#ecebee;font:15px 'Segoe UI',system-ui,sans-serif}.box{max-width:480px;padding:28px}h1{margin:0 0 8px;font-size:21px}
p{color:#b9b3bc;line-height:1.55}a,button{color:#f0b9bd}ul{padding-left:18px;line-height:1.9}button{margin:6px 8px 0 0;padding:10px 16px;border:0;border-radius:10px;background:#b4505a;color:#fff;font:600 14px 'Segoe UI',system-ui,sans-serif;cursor:pointer}
.alt{background:#2f2c33;color:#ecebee}</style></head><body><div class="box"><h1>${title}</h1><p>${text}</p>
<button onclick="history.length > 1 ? history.back() : location.href='dashboard.php'">Go back</button><button class="alt" onclick="location.href='offline_scanner.php'">Offline scanner</button>
${saved.length ? `<p>Pages saved on this device:</p><ul>${saved.join('')}</ul>` : ''}</div></body></html>`, { status: 503, headers: { 'Content-Type': 'text/html; charset=UTF-8' } });
};

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;
    // Videos (tutorials) load in pieces and are large: always straight from the network, never through this cache.
    if (url.pathname.includes('/assets/video/')) return;

    // Styles, scripts, pictures: fresh when online, saved copy when not.
    if (request.method === 'GET' && isFile(url)) {
        event.respondWith((async () => {
            const cache = await caches.open(FILES);
            try {
                const response = await withTimeout(fetch(request));
                if (response.ok) cache.put(fileKey(url), response.clone());
                return response;
            } catch (error) {
                return (await cache.match(fileKey(url))) || Response.error();
            }
        })());
        return;
    }
    if (!url.href.startsWith(SCOPE)) return;
    const isNavigation = request.mode === 'navigate';
    const isPageFetch = request.method === 'GET' && (isNavigation || request.headers.get('X-Requested-With') === 'XMLHttpRequest');

    // Pages (opened directly, or loaded by the portal's filters).
    if (isPageFetch && isPage(url)) {
        event.respondWith((async () => {
            const network = fetch(request).then((response) => {
                if (isSignIn(new URL(response.url))) return caches.delete(PAGES).then(() => response);
                event.waitUntil(savePage(pageKey(url), response.clone()));
                return response;
            });
            event.waitUntil(network.catch(() => {}));
            try {
                return await withTimeout(network);
            } catch (error) {
                // Slow or no answer: the saved copy if there is one. Otherwise keep waiting for a slow page
                // (some pages take a while to build); only a real network failure shows the offline page.
                const saved = await savedPage(url);
                if (saved) return saved;
                try {
                    return await network;
                } catch (networkError) {
                    return isNavigation ? offlinePage("This page isn't saved on this device", "You're offline, and this page wasn't opened on this device before. Open it once while online and it will work offline too.") : Response.error();
                }
            }
        })());
        return;
    }
    if (isNavigation && request.method === 'GET' && isSignIn(url)) {
        event.respondWith(fetch(request).then((response) => { event.waitUntil(caches.delete(PAGES)); return response; })
            .catch(() => offlinePage("You're offline", "Signing in needs internet. Gate scans can still be recorded with the Offline Scanner if it was opened on this device before.")));
        return;
    }
    // Actions that change something need the server.
    if (isNavigation && request.method !== 'GET') {
        event.respondWith(fetch(request).catch(() => offlinePage('That needs internet', "You're offline, so this wasn't saved. Try again when the connection is back. Gate scans are different: the scanner keeps them on this device and syncs them later.")));
    }
});

// Saving sidebar pages ahead of time, so they open offline even if they weren't visited yet.
let warming = false;
self.addEventListener('message', (event) => {
    if (event.data?.type === 'warm' && Array.isArray(event.data.urls) && !warming) {
        warming = true;
        event.waitUntil((async () => {
            try {
                const cache = await caches.open(PAGES);
                for (const href of event.data.urls.slice(0, 25)) {
                    const url = new URL(href, SCOPE);
                    if (!isPage(url) || NOT_WARMED.test(url.pathname)) continue;
                    const hit = await cache.match(pageKey(url));
                    if (hit && Date.now() - Date.parse(hit.headers.get('X-Campus-Saved-At') || 0) < WARM_EVERY) continue;
                    try {
                        const response = await withTimeout(fetch(url.href, { credentials: 'same-origin' }));
                        if (isSignIn(new URL(response.url))) break;
                        await savePage(pageKey(url), response);
                    } catch (error) { break; }
                }
            } finally {
                warming = false;
            }
        })());
    }
    if (event.data?.type === 'forget-pages') event.waitUntil(caches.delete(PAGES));
});
