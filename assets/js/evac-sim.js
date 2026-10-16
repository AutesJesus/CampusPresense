/**
 * Evacuation drill simulation for the Map Manager: places made-up people on campus, routes each one along the
 * walkways (EvacRoute, the same routing as the user Campus Map) and shares them out between the open assembly
 * points by walking distance and space left. Nothing is saved; it only draws on the map in this browser.
 *
 * Sharing out: the shortest walks are placed first. When someone's nearest point is full, their route is
 * worked out again to the points that still have room. Points without a capacity take everyone.
 */
(() => {
    if (window.EvacSim) return;

    const COLOURS = ['#2f6fd1', '#1f8a5b', '#c2410c', '#7c3aed', '#0e7490', '#b45309', '#be185d', '#4d7c0f'];
    const esc = (text) => String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    // A small campus is crossed in under a minute, so short walks show seconds ("45 s", "1 min 20 s").
    const minutes = (seconds) => { const s = Math.round(seconds); if (s < 60) return `${Math.max(1, s)} s`; const m = Math.floor(s / 60), r = s % 60; return m >= 10 || !r ? `${Math.round(s / 60)} min` : `${m} min ${r} s`; };
    const distanceText = (m) => m >= 1000 ? `${(m / 1000).toFixed(1)} km` : `${Math.round(m / 10) * 10} m`;

    /** Tiny min-heap of [priority, value]. */
    class Queue {
        constructor() { this.items = []; }
        get size() { return this.items.length; }
        push(priority, value) {
            const items = this.items; items.push([priority, value]);
            for (let i = items.length - 1; i > 0;) { const p = (i - 1) >> 1; if (items[p][0] <= items[i][0]) break; [items[p], items[i]] = [items[i], items[p]]; i = p; }
        }
        pop() {
            const items = this.items, top = items[0], last = items.pop();
            if (items.length) {
                items[0] = last;
                for (let i = 0; ;) { const l = 2 * i + 1, r = l + 1; let m = i; if (l < items.length && items[l][0] < items[m][0]) m = l; if (r < items.length && items[r][0] < items[m][0]) m = r; if (m === i) break; [items[m], items[i]] = [items[i], items[m]]; i = m; }
            }
            return top;
        }
    }

    function inRing([lat, lng], ring) {
        let inside = false;
        for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
            const [yi, xi] = ring[i], [yj, xj] = ring[j];
            if (((yi > lat) !== (yj > lat)) && lng < (xj - xi) * (lat - yi) / (yj - yi) + xi) inside = !inside;
        }
        return inside;
    }
    function randomIn(ring, tries = 400) {
        const lats = ring.map((p) => p[0]), lngs = ring.map((p) => p[1]);
        const minLat = Math.min(...lats), maxLat = Math.max(...lats), minLng = Math.min(...lngs), maxLng = Math.max(...lngs);
        for (let i = 0; i < tries; i++) {
            const p = [minLat + Math.random() * (maxLat - minLat), minLng + Math.random() * (maxLng - minLng)];
            if (inRing(p, ring)) return p;
        }
        return null;
    }
    const ringArea = (ring) => { let a = 0; for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) a += (ring[j][1] + ring[i][1]) * (ring[j][0] - ring[i][0]); return Math.abs(a / 2); };

    /**
     * attach({ map, pane, root, context, onOpen })
     *   root: the window element; context(): { markers, hazards, osmFeatures, pathGeometry, fenceGeometry }
     */
    function attach({ map, pane = 'overlayPane', root, context, onOpen = () => {} }) {
        const win = SimWindow.attach(root);
        const $ = (selector) => root.querySelector(selector);
        const layer = L.layerGroup().addTo(map);
        let people = [], runId = 0;

        const status = (text) => { $('[data-evac-status]').textContent = text; };

        function placePeople(count, spread) {
            const { fenceGeometry, osmFeatures } = context();
            const fence = fenceGeometry?.type === 'Polygon' ? fenceGeometry.coordinates[0].map(([lng, lat]) => [lat, lng]) : null;
            if (!fence) return null;
            let rooms = [];
            if (spread === 'buildings') {
                rooms = EvacRoute.buildingsFromFeatures(osmFeatures).filter((ring) => ring.length >= 4 && ring.every((p) => inRing(p, fence)));
            }
            const areas = rooms.map(ringArea), total = areas.reduce((sum, a) => sum + a, 0);
            const out = [];
            for (let i = 0; i < count; i++) {
                let point = null;
                if (rooms.length && total > 0) {
                    let pick = Math.random() * total, k = 0;
                    while (k < rooms.length - 1 && pick > areas[k]) { pick -= areas[k]; k++; }
                    point = randomIn(rooms[k], 60);
                }
                out.push(point || randomIn(fence));
            }
            return out.filter(Boolean);
        }

        async function run({ reshuffle }) {
            const id = ++runId;
            const { markers, hazards, osmFeatures, pathGeometry, fenceGeometry } = context();
            const count = Math.max(1, Math.min(1000, Math.round(Number($('[data-evac-count]').value) || 100)));
            const spread = root.querySelector('input[name="evac_spread"]:checked').value;
            const sameCapacity = root.querySelector('input[name="evac_capacity"]:checked').value === 'same';
            const capacityEach = Math.max(1, Math.round(Number($('[data-evac-capacity]').value) || 10));

            const plan = EvacRoute.planFromMarkers(markers);
            if (!plan.targets.length) { status('Add an open assembly point or shelter in the Places tab first.'); return; }
            if (!fenceGeometry) { status('Draw the campus fence first (step 1), so people can be placed on campus.'); return; }
            if (reshuffle || !people.length || people.length !== count || people.spread !== spread) {
                people = placePeople(count, spread) || [];
                people.spread = spread;
            }
            if (!people.length) { status('Could not place people inside the fence.'); return; }

            const router = EvacRoute.create({ lines: EvacRoute.linesFromFeatures(osmFeatures, pathGeometry), hazards, blocked: plan.blocked,
                buildings: EvacRoute.buildingsFromFeatures(osmFeatures), boundary: fenceGeometry });
            const targets = plan.targets.map((target, i) => ({ ...target, colour: COLOURS[i % COLOURS.length],
                capacity: sameCapacity ? capacityEach : (Number(target.marker.capacity) > 0 ? Number(target.marker.capacity) : Infinity), assigned: [] }));
            const room = (target) => target.assigned.length < target.capacity;

            // 1) Everyone's route to their nearest point.
            const queue = new Queue(), results = new Array(people.length);
            for (let i = 0; i < people.length; i++) {
                if (i % 25 === 0) { status(`Working out routes… ${i} of ${people.length}`); await new Promise((resolve) => setTimeout(resolve)); if (id !== runId) return; }
                const result = router.route(people[i], targets);
                if (!result || result.noRoute) { results[i] = { state: 'no-route' }; continue; }
                queue.push(result.meters, [i, result]);
            }
            // 2) Shortest walks first; anyone whose point is full is routed again to the points with room.
            let rerouted = 0;
            while (queue.size) {
                const [, [i, result]] = queue.pop();
                const target = targets.find((t) => t.id === result.target.id);
                if (room(target)) { target.assigned.push(i); results[i] = { state: 'placed', result, target }; continue; }
                const open = targets.filter(room);
                if (!open.length) { results[i] = { state: 'no-space', near: target }; continue; }
                rerouted++;
                if (rerouted % 25 === 0) { status(`Sharing people out… ${rerouted} moved to another point`); await new Promise((resolve) => setTimeout(resolve)); if (id !== runId) return; }
                const again = router.route(people[i], open);
                if (!again || again.noRoute) { results[i] = { state: 'no-space', near: target }; continue; }
                queue.push(again.meters, [i, again]);
            }
            if (id !== runId) return;
            draw(targets, results);
            report(targets, results);
            // Show the whole crowd, leaving room for the window on the right.
            const box = root.getBoundingClientRect(), mapBox = map.getContainer().getBoundingClientRect();
            const covered = root.classList.contains("is-folded") ? 0 : Math.max(0, Math.min(mapBox.right, box.right) - Math.max(mapBox.left, box.left));
            map.fitBounds(L.latLngBounds(people.concat(targets.map((t) => t.point))), { paddingTopLeft: [40, 40], paddingBottomRight: [Math.min(covered + 30, mapBox.width / 2), 40], maxZoom: 19 });
        }

        function draw(targets, results) {
            layer.clearLayers();
            results.forEach((entry, i) => {
                const at = people[i];
                if (entry.state === 'placed') {
                    L.polyline(entry.result.path, { pane, interactive: false, color: entry.target.colour, weight: 2, opacity: 0.45, lineCap: 'round', lineJoin: 'round' }).addTo(layer);
                    L.circleMarker(at, { pane, radius: 3.5, color: '#fff', weight: 1, fillColor: entry.target.colour, fillOpacity: 1 })
                        .bindTooltip(`To ${esc(entry.target.marker.name)} · ${distanceText(entry.result.meters)}, ${minutes(entry.result.seconds)}`).addTo(layer);
                } else {
                    L.circleMarker(at, { pane, radius: 4.5, color: entry.state === 'no-space' ? '#b3261e' : '#6b6f7b', weight: 2, fillColor: '#fff', fillOpacity: 1 })
                        .bindTooltip(entry.state === 'no-space' ? `No space left (nearest: ${esc(entry.near.marker.name)})` : 'No walking route from here').addTo(layer);
                }
            });
            targets.forEach((target) => {
                const label = target.capacity === Infinity ? `${target.assigned.length}` : `${target.assigned.length}/${target.capacity}`;
                const full = target.capacity !== Infinity && target.assigned.length >= target.capacity;
                L.marker(target.point, { interactive: false, zIndexOffset: 1000, icon: L.divIcon({ className: 'evac-sim-label', html: `<span style="--c:${target.colour}" class="${full ? 'is-full' : ''}">${label}</span>`, iconSize: null }) }).addTo(layer);
            });
        }

        function report(targets, results) {
            const placed = results.filter((r) => r?.state === 'placed'), noSpace = results.filter((r) => r?.state === 'no-space').length, noRoute = results.filter((r) => r?.state === 'no-route').length;
            const longest = placed.reduce((max, r) => Math.max(max, r.result.seconds), 0);
            const average = placed.length ? placed.reduce((sum, r) => sum + r.result.seconds, 0) / placed.length : 0;
            $('[data-evac-summary]').innerHTML = [
                ['Placed', `${placed.length} of ${results.length}`, ''],
                ['No space left', noSpace, noSpace ? 'is-bad' : ''],
                ['No route', noRoute, noRoute ? 'is-warn' : ''],
                ['Everyone safe in', placed.length ? minutes(longest) : '—', ''],
                ['Average walk', placed.length ? minutes(average) : '—', ''],
            ].map(([label, value, tone]) => `<div class="evac-sim-stat ${tone}"><small>${label}</small><strong>${value}</strong></div>`).join('');
            $('[data-evac-points]').innerHTML = targets.map((target) => {
                const n = target.assigned.length, cap = target.capacity;
                const walks = target.assigned.map((i) => results[i].result.seconds);
                const width = cap === Infinity ? (n ? 100 : 0) : Math.min(100, Math.round(n / cap * 100));
                return `<li style="--c:${target.colour}"><span class="evac-sim-dot" aria-hidden="true"></span>
                    <span class="evac-sim-point"><strong>${esc(target.marker.name)}</strong><small>${walks.length ? `avg ${minutes(walks.reduce((a, b) => a + b, 0) / walks.length)} · longest ${minutes(Math.max(...walks))}` : 'Nobody sent here'}</small></span>
                    <span class="evac-sim-count"><b>${n}</b>${cap === Infinity ? '<small>no limit</small>' : `<small>/ ${cap}</small>`}</span>
                    <span class="evac-sim-bar" aria-hidden="true"><i style="width:${width}%"></i></span></li>`;
            }).join('');
            const totalCap = targets.reduce((sum, t) => sum + t.capacity, 0);
            status(noSpace ? `Not enough room: ${noSpace} ${noSpace === 1 ? 'person has' : 'people have'} no space (total capacity ${totalCap}). Raise capacities or add an assembly point.`
                : noRoute ? `${noRoute} ${noRoute === 1 ? 'person has' : 'people have'} no mapped walking route. Draw a campus path (step 3) to connect them.`
                : `Everyone reaches a safe place. The last person arrives in about ${minutes(Math.max(0, ...results.filter((r) => r?.state === 'placed').map((r) => r.result.seconds)))}.`);
            root.querySelector('[data-evac-results]').hidden = false;
        }

        function clear() { runId++; layer.clearLayers(); people = []; root.querySelector('[data-evac-results]').hidden = true; status('Set the crowd, then press Run.'); }

        $('[data-evac-run]').addEventListener('click', () => run({ reshuffle: false }));
        $('[data-evac-shuffle]').addEventListener('click', () => run({ reshuffle: true }));
        $('[data-evac-clear]').addEventListener('click', clear);
        root.querySelectorAll('[data-evac-close]').forEach((button) => button.addEventListener('click', () => { clear(); win.close(); }));
        root.querySelectorAll('input[name="evac_capacity"]').forEach((radio) => radio.addEventListener('change', () => { $('[data-evac-capacity]').disabled = !root.querySelector('input[name="evac_capacity"][value="same"]').checked; }));

        return {
            open() { onOpen(); win.open(); status('Set the crowd, then press Run.'); },
            isOpen: () => !root.hidden,
        };
    }

    window.EvacSim = { attach };
})();
