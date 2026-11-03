// Keeps the user Campus Map and Emergency Hotlines usable without a connection (common during disasters).
// Scope: the user portal only. What it saves on this device:
//   • the latest Campus Map and Emergency Hotlines pages (places, danger areas, campus outline,
//     walkways and phone numbers are inside them),
//   • the scripts and styles they need (including Leaflet),
//   • map pictures (tiles) the person has already looked at, up to MAX_TILES. Tiles are never
//     downloaded in bulk ahead of time, which OpenStreetMap's usage policy does not allow; the map
//     draws the saved campus outline instead where a picture is missing.
//   • a copy of the other portal pages the person opens (Home, History, Notifications, Profile), so they
//     can still look around offline; those copies say they're saved copies and most actions need internet.
// Everything is removed on sign-out (Clear-Site-Data, and offline-map.js deletes the caches).
const PAGES = 'campus-offline-pages-v1';
const ASSETS = 'campus-offline-assets-v1';
const TILES = 'campus-offline-tiles-v1';
const USER_PAGES = 'campus-offline-userpages-v1';
const KEEP = [PAGES, ASSETS, TILES, USER_PAGES];
/** Pages saved ahead of time too (the tabs of the phone app), besides any page the person opens. */
const BROWSE_PAGES = ['dashboard.php', 'history.php', 'notifications.php', 'settings.php'].map((page) => new URL(page, self.registration.scope).href);
/** Portal addresses that are data or actions, never pages to keep. */
const NOT_PAGES = /\/(live_status|notification_action|notification_open|notification_panel|usage|verify_email)\.php$/;
const SAVED_PAGES = ['campus_map.php', 'hotlines.php'].map((page) => new URL(page, self.registration.scope).href);
const OFFLINE_URL = new URL('offline.html', self.registration.scope).href;
const SAVED_AT_URL = new URL('__map-saved-at', self.registration.scope).href;
const PAGE_TIMEOUT = 6000; // on a weak connection, use the saved page instead of waiting
const SAVE_EVERY = 10 * 60 * 1000;
const MAX_TILES = 400;
const TILE_MAX_AGE = 7 * 24 * 60 * 60 * 1000;

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(PAGES).then((cache) => cache.add(new Request(OFFLINE_URL, { cache: 'reload' }))).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        for (const key of await caches.keys()) if (key.startsWith('campus-offline-') && !KEEP.includes(key)) await caches.delete(key);
        await self.clients.claim();
    })());
});

/** The saved-page key for a URL (query ignored), or null when the page isn't kept offline. */
const savedPageKey = (url) => {
    const key = url.origin + url.pathname;
    return url.origin === self.location.origin && SAVED_PAGES.includes(key) ? key : null;
};
/** A page response worth saving: a real page, not a redirect to sign-in. */
const goodPageResponse = (response) => response && response.ok && response.type === 'basic' && !response.redirected && savedPageKey(new URL(response.url));

async function notify(message) {
    for (const client of await self.clients.matchAll({ type: 'window' })) client.postMessage(message);
}

async function storePage(key, response) {
    const cache = await caches.open(PAGES);
    await cache.put(key, response);
    const at = Date.now();
    await cache.put(SAVED_AT_URL, new Response(String(at)));
    await notify({ type: 'campus-map-saved', at });
}

/** Saves a same-origin asset, replacing older versions of the same file (?v= changes). */
async function storeAsset(request, response) {
    const cache = await caches.open(ASSETS);
    const url = new URL(request.url);
    if (url.origin === self.location.origin) {
        for (const key of await cache.keys()) {
            const old = new URL(key.url);
            if (old.pathname === url.pathname && old.href !== url.href) await cache.delete(key);
        }
    }
    await cache.put(request, response);
}

// ---------- saved pages: network first, saved copy when offline or very slow ----------
async function savedPage(event, key) {
    const network = fetch(event.request).then(async (response) => {
        if (goodPageResponse(response)) await storePage(key, response.clone());
        return response;
    });
    event.waitUntil(network.catch(() => null));
    const timeout = new Promise((resolve) => setTimeout(resolve, PAGE_TIMEOUT, null));
    try {
        const response = await Promise.race([network, timeout]);
        if (response) return response;
    } catch (_) { /* offline: fall through to the saved copy */ }
    const saved = await caches.match(key, { cacheName: PAGES });
    if (saved) return saved;
    return network.catch(() => caches.match(OFFLINE_URL));
}

// ---------- scripts and styles: saved copy first, refreshed in the background ----------
async function asset(event) {
    const cache = await caches.open(ASSETS);
    const exact = await cache.match(event.request);
    const update = fetch(event.request).then(async (response) => {
        if (response.ok && response.type !== 'opaque') await storeAsset(event.request, response.clone());
        return response;
    });
    if (exact) { event.waitUntil(update.catch(() => null)); return exact; }
    try {
        return await update;
    } catch (error) {
        // Offline with a different ?v= than the saved one: an older copy of the same file is better than none.
        const similar = await cache.match(event.request, { ignoreSearch: true });
        if (similar) return similar;
        throw error;
    }
}

// ---------- map pictures: saved copy first, kept for a week, capped in number ----------
async function tile(event) {
    const cache = await caches.open(TILES);
    const saved = await cache.match(event.request);
    const refresh = async () => {
        const response = await fetch(event.request);
        // Only CORS responses: opaque ones count as several MB each against the device's storage.
        if (response.ok && response.type === 'cors') {
            await cache.put(event.request, response.clone());
            const keys = await cache.keys();
            for (const key of keys.slice(0, Math.max(0, keys.length - MAX_TILES))) await cache.delete(key);
        }
        return response;
    };
    if (saved) {
        const age = Date.now() - new Date(saved.headers.get('date') || 0).getTime();
        if (age > TILE_MAX_AGE) event.waitUntil(refresh().catch(() => null));
        return saved;
    }
    return refresh();
}

// ---------- other portal pages: fresh when online; offline, the copy saved the last time it was opened ----------
const browseKey = (url) => url.origin === self.location.origin && url.href.startsWith(self.registration.scope)
    && url.pathname.endsWith('.php') && !NOT_PAGES.test(url.pathname) && !url.searchParams.has('export') ? url.origin + url.pathname + url.search : null;
async function storeBrowsePage(key, response) {
    if (!response || !response.ok || response.redirected || !(response.headers.get('Content-Type') || '').includes('text/html')) return;
    const headers = new Headers(response.headers);
    headers.set('X-Campus-Saved-At', new Date().toISOString());
    await (await caches.open(USER_PAGES)).put(key, new Response(await response.arrayBuffer(), { status: 200, headers }));
}
/** A saved copy, marked so the page shows "you're offline, this is a saved copy" (offline-banner.js). */
async function savedBrowsePage(url) {
    const cache = await caches.open(USER_PAGES);
    const hit = (await cache.match(browseKey(url))) || (await cache.match(url.origin + url.pathname, { ignoreSearch: true }));
    if (!hit) return null;
    const html = (await hit.text()).replace(/<head>/i, `<head><meta name="campus-saved-copy" content="${hit.headers.get('X-Campus-Saved-At') || ''}">`);
    return new Response(html, { headers: { 'Content-Type': 'text/html; charset=UTF-8' } });
}
async function browsePage(event, key) {
    const network = fetch(event.request).then((response) => {
        event.waitUntil(storeBrowsePage(key, response.clone()).catch(() => null));
        return response;
    });
    event.waitUntil(network.catch(() => null));
    try {
        const response = await Promise.race([network, new Promise((_, reject) => setTimeout(() => reject(new Error('slow')), navigator.onLine === false ? 1500 : 15000))]);
        return response;
    } catch (_) {
        const saved = await savedBrowsePage(new URL(event.request.url));
        if (saved) return saved;
        try { return await network; } catch (error) { return (await caches.match(OFFLINE_URL)) || Response.error(); }
    }
}

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;
    // Videos (tutorials) load in pieces and are large: always straight from the network, never through this cache.
    if (new URL(request.url).pathname.includes('/assets/video/')) return;
    const url = new URL(request.url);
    const pageKey = savedPageKey(url);
    if (pageKey) { event.respondWith(savedPage(event, pageKey)); return; }
    const pageBrowseKey = browseKey(url);
    if (pageBrowseKey && (request.mode === 'navigate' || request.headers.get('X-Requested-With') === 'XMLHttpRequest')) { event.respondWith(browsePage(event, pageBrowseKey)); return; }
    if (url.origin === self.location.origin && url.pathname.includes('/assets/')) { event.respondWith(asset(event)); return; }
    if (url.hostname === 'unpkg.com' && url.pathname.startsWith('/leaflet@')) { event.respondWith(asset(event)); return; }
    if (url.hostname === 'tile.openstreetmap.org') { event.respondWith(tile(event)); return; }
    // Any other portal page while offline: offer the saved pages instead of the browser's error page.
    if (request.mode === 'navigate' && url.origin === self.location.origin) {
        event.respondWith(fetch(request).catch(async () => (await caches.match(OFFLINE_URL)) || Response.error()));
    }
});

// ---------- saving ahead of time (asked by every portal page, at most every 10 minutes) ----------
async function savePages(force) {
    const pages = await caches.open(PAGES);
    const last = await pages.match(SAVED_AT_URL);
    const lastAt = last ? Number(await last.text()) : 0;
    if (!force && Date.now() - lastAt < SAVE_EVERY) { await notify({ type: 'campus-map-saved', at: lastAt }); return; }
    const urls = new Set();
    for (const page of SAVED_PAGES) {
        const response = await fetch(page, { credentials: 'same-origin', cache: 'no-store' });
        if (!goodPageResponse(response)) continue;
        const html = await response.clone().text();
        await storePage(page, response);
        // Everything the page loads: same-origin assets and Leaflet.
        for (const match of html.matchAll(/\b(?:src|href)="([^"]+\.(?:js|css)(?:\?[^"]*)?)"/g)) {
            const url = new URL(match[1].replace(/&amp;/g, '&'), page);
            if ((url.origin === self.location.origin && url.pathname.includes('/assets/')) || (url.hostname === 'unpkg.com' && url.pathname.startsWith('/leaflet@'))) urls.add(url.href);
        }
    }
    for (const page of BROWSE_PAGES) {
        try {
            const response = await fetch(page, { credentials: 'same-origin', cache: 'no-store' });
            if (response.redirected) break; // signed out: nothing to save
            await storeBrowsePage(browseKey(new URL(page)), response);
        } catch (_) { break; }
    }
    const assets = await caches.open(ASSETS);
    await Promise.all([...urls].map(async (href) => {
        if (await assets.match(href)) return;
        const request = new Request(href, { mode: href.startsWith(self.location.origin) ? 'same-origin' : 'cors', credentials: 'same-origin' });
        try {
            const assetResponse = await fetch(request);
            if (assetResponse.ok) await storeAsset(request, assetResponse);
        } catch (_) { /* saved next time */ }
    }));
}

self.addEventListener('message', (event) => {
    if (event.data && event.data.type === 'save-map') event.waitUntil(savePages(Boolean(event.data.force)).catch(() => null));
});
