/*
 * Campus fence buffer zone (Map Manager and the phone's inside / outside check): the fence pushed out by a number of
 * metres, with sharp corners like the fence itself. Inside the fence counts as on campus; between the fence and this
 * outer ring is the buffer zone, where a phone keeps its last side so GPS drift can't flip people in and out.
 * Rings are [[lat, lng], …]; a closing point that repeats the first is allowed.
 */
(function () {
    'use strict';
    window.fenceBufferRing = function (ring, metres) {
        const points = ring.slice();
        const last = points[points.length - 1];
        if (points.length > 1 && points[0][0] === last[0] && points[0][1] === last[1]) points.pop();
        if (points.length < 3 || !(metres > 0)) return ring;
        // Local metres around the fence: x east, y north.
        const lat0 = points.reduce((sum, p) => sum + p[0], 0) / points.length;
        const kx = 111320 * Math.cos(lat0 * Math.PI / 180); const ky = 110574;
        const xy = points.map(([lat, lng]) => [lng * kx, lat * ky]);
        let area = 0;
        xy.forEach((p, i) => { const q = xy[(i + 1) % xy.length]; area += p[0] * q[1] - q[0] * p[1]; });
        const side = area > 0 ? 1 : -1; // counter-clockwise: outside is to the right of each edge
        const outward = (a, b) => { const dx = b[0] - a[0]; const dy = b[1] - a[1]; const len = Math.hypot(dx, dy) || 1; return [side * dy / len, -side * dx / len]; };
        return xy.map((p, i) => {
            const n1 = outward(xy[(i - 1 + xy.length) % xy.length], p); const n2 = outward(p, xy[(i + 1) % xy.length]);
            let mx = n1[0] + n2[0]; let my = n1[1] + n2[1];
            const ml = Math.hypot(mx, my);
            if (ml < 1e-9) { mx = n1[0]; my = n1[1]; } else { mx /= ml; my /= ml; }
            // A mitred corner: both edges move out by the full distance (capped so a very sharp corner can't spike).
            const d = metres / Math.max(0.35, mx * n1[0] + my * n1[1]);
            return [(p[1] + my * d) / ky, (p[0] + mx * d) / kx];
        });
    };
    /** Is [lat, lng] inside a ring of [lat, lng]? */
    window.fenceRingHas = function (ring, lat, lng) {
        let hit = false;
        for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
            const [yi, xi] = ring[i]; const [yj, xj] = ring[j];
            if ((xi > lng) !== (xj > lng) && lat < (yj - yi) * (lng - xi) / (xj - xi) + yi) hit = !hit;
        }
        return hit;
    };
})();
