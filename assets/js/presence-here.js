/*
 * Phone app: when it is opened (and when it comes back to the front, at most every 30 seconds), check once whether
 * this phone is inside or outside the campus fence and tell the server only "inside" or "outside" (user/presence_here.php).
 * The location is checked here on the phone and never sent. Inside the fence counts as inside. A reading in the buffer
 * zone (outside the fence but within window.campusFenceBuffer metres, assets/js/fence-buffer.js) or closer to the fence
 * than its own accuracy is skipped and the last side is kept, so GPS drift near the fence can't flip someone in and out. The fence comes from the page (window.campusFence).
 * Inside, it also sends which mapped building it is in and its ~25 m square of the campus grid (worked out here, never
 * coordinates), for Occupancy's heat maps (window.campusBuildings, window.campusGrid). Re-checked every 5 minutes while open.
 */
(function () {
    'use strict';
    const fence = window.campusFence;
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (!Array.isArray(fence) || !fence.length || !meta || !navigator.geolocation) return;
    const KEY = 'campus-presence-here-at';
    const EVERY_MS = 30 * 1000;
    const BUFFER = Number(window.campusFenceBuffer) || 0;
    const outer = window.fenceBufferRing ? fence.map((ring) => window.fenceBufferRing(ring, BUFFER)) : [];
    const url = new URL('presence_here.php', document.baseURI || location.href).href;

    const due = () => { try { return Date.now() - Number(sessionStorage.getItem(KEY) || 0) > EVERY_MS; } catch (_) { return true; } };
    const mark = () => { try { sessionStorage.setItem(KEY, String(Date.now())); } catch (_) { /* storage blocked */ } };

    /** Rings are [[lat, lng], …]. */
    function insideRing(ring, lat, lng) {
        let hit = false;
        for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
            const [yi, xi] = ring[i]; const [yj, xj] = ring[j];
            if ((xi > lng) !== (xj > lng) && lat < (yj - yi) * (lng - xi) / (xj - xi) + yi) hit = !hit;
        }
        return hit;
    }
    function inside(lat, lng) {
        return fence.some((ring) => {
            let hit = false;
            for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
                const [yi, xi] = ring[i]; const [yj, xj] = ring[j];
                if ((xi > lng) !== (xj > lng) && lat < (yj - yi) * (lng - xi) / (xj - xi) + yi) hit = !hit;
            }
            return hit;
        });
    }
    function metresToFence(lat, lng) {
        const kx = 111320 * Math.cos(lat * Math.PI / 180); const ky = 110574;
        let best = Infinity;
        fence.forEach((ring) => {
            for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
                const ax = (ring[j][1] - lng) * kx; const ay = (ring[j][0] - lat) * ky;
                const dx = (ring[i][1] - ring[j][1]) * kx; const dy = (ring[i][0] - ring[j][0]) * ky;
                const len = dx * dx + dy * dy;
                const t = len ? Math.max(0, Math.min(1, -(ax * dx + ay * dy) / len)) : 0;
                best = Math.min(best, Math.hypot(ax + t * dx, ay + t * dy));
            }
        });
        return best;
    }

    /** Tells the server why this check didn't count (no location): shown to Admins in the In / out view. */
    function skipped(reason, accuracy) {
        const body = new FormData();
        body.set('_csrf', meta.content);
        body.set('skip', reason);
        if (accuracy) body.set('accuracy', String(Math.round(accuracy)));
        fetch(url, { method: 'POST', body, credentials: 'same-origin' }).catch(() => {});
    }

    function check() {
        if (document.hidden || !due()) return;
        mark();
        navigator.geolocation.getCurrentPosition((position) => {
            const { latitude, longitude, accuracy } = position.coords;
            const isInside = inside(latitude, longitude);
            const inBuffer = !isInside && outer.some((ring) => insideRing(ring, latitude, longitude));
            if (inBuffer || (accuracy && metresToFence(latitude, longitude) <= accuracy)) { skipped('near', accuracy); return; } // buffer zone or a rough fix: keep the last side
            const body = new FormData();
            body.set('_csrf', meta.content);
            body.set('inside', isInside ? '1' : '0');
            if (isInside) {
                const building = (window.campusBuildings || []).find((b) => insideRing(b.ring, latitude, longitude));
                if (building) body.set('building', String(building.id));
                const grid = window.campusGrid;
                if (Array.isArray(grid)) body.set('cell', `${Math.floor((latitude - grid[0]) / grid[2])}:${Math.floor((longitude - grid[1]) / grid[3])}`);
            }
            if (accuracy) body.set('accuracy', String(Math.round(accuracy)));
            fetch(url, { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then((response) => response.json())
                .then((data) => {
                    // The page was drawn before this reading: if it shows the other side (Home: "You're on campus" / "Off campus"),
                    // load it again once so it shows where the person really is.
                    const shown = document.querySelector('.me-hero');
                    if (!data || !data.ok || data.result === 'ignored' || !shown || !document.querySelector('.me-presence')) return;
                    if ((data.result === 'inside') === shown.classList.contains('is-inside')) return;
                    let recent = false;
                    try { recent = Date.now() - Number(sessionStorage.getItem(KEY + '-reload') || 0) < 15000; sessionStorage.setItem(KEY + '-reload', String(Date.now())); } catch (_) { /* storage blocked */ }
                    if (!recent) location.reload();
                })
                .catch(() => { /* offline: next time */ });
        }, (error) => skipped(['', 'denied', 'unavailable', 'timeout'][error && error.code] || 'unavailable'), { enableHighAccuracy: true, timeout: 20000, maximumAge: 15000 });
    }

    check();
    document.addEventListener('visibilitychange', () => { if (!document.hidden) check(); });
    setInterval(check, 5 * 60 * 1000);
})();
