// Evacuation routing: the shortest walk over campus walkways to the nearest open safe place.
//
// The walkways are the OpenStreetMap footways and roads saved in the Map Manager, plus the
// campus path drawn by an admin. They become a graph (points joined by segments), and Dijkstra's
// shortest-path search runs from the person's position until it reaches the first safe place.
// Segments that cross a danger area and points near a closed gate are left out, so routes go
// around them. Everything runs in the browser; no location is sent anywhere.
(() => {
    const EARTH = 6371000;
    const WALK_SPEED = 1.25; // metres per second, a brisk but safe walking pace
    const toRad = (deg) => deg * Math.PI / 180;

    /** Great-circle distance in metres between two [lat, lng] points. */
    function meters(a, b) {
        const dLat = toRad(b[0] - a[0]), dLng = toRad(b[1] - a[1]);
        const h = Math.sin(dLat / 2) ** 2 + Math.cos(toRad(a[0])) * Math.cos(toRad(b[0])) * Math.sin(dLng / 2) ** 2;
        return 2 * EARTH * Math.asin(Math.min(1, Math.sqrt(h)));
    }

    // Walking on big roads is allowed but slightly discouraged compared with footpaths.
    const WAY_COST = {
        campus: 0.95, footway: 1, path: 1, pedestrian: 1, cycleway: 1, living_street: 1, track: 1.05, service: 1.05, residential: 1.05,
        steps: 1.3, unclassified: 1.1, road: 1.1, tertiary: 1.15, tertiary_link: 1.15, secondary: 1.25, secondary_link: 1.25, primary: 1.35, primary_link: 1.35,
    };
    const OFF_PATH_COST = 1.35; // walking across open ground to reach the nearest walkway
    const LINK_RADIUS = 250;    // how far from a walkway a start point may be (metres)
    const TARGET_RADIUS = 150;  // how far from a walkway a safe place may be (metres)
    const DIRECT_RADIUS = 40;   // a safe place this close can be walked to directly
    const JOIN_RADIUS = 15;     // dead ends this close to another walkway are joined to it
    const PATH_JOIN_RADIUS = 30;// the admin-drawn campus path is joined to walkways within this
    const GATE_RADIUS = 12;     // walkway points this close to a closed gate are blocked

    class MinHeap {
        constructor() { this.items = []; }
        get size() { return this.items.length; }
        push(node, cost) {
            const items = this.items;
            items.push([cost, node]);
            let i = items.length - 1;
            while (i > 0) {
                const parent = (i - 1) >> 1;
                if (items[parent][0] <= items[i][0]) break;
                [items[parent], items[i]] = [items[i], items[parent]];
                i = parent;
            }
        }
        pop() {
            const items = this.items, top = items[0], last = items.pop();
            if (items.length) {
                items[0] = last;
                let i = 0;
                for (;;) {
                    const left = 2 * i + 1, right = left + 1;
                    let smallest = i;
                    if (left < items.length && items[left][0] < items[smallest][0]) smallest = left;
                    if (right < items.length && items[right][0] < items[smallest][0]) smallest = right;
                    if (smallest === i) break;
                    [items[smallest], items[i]] = [items[i], items[smallest]];
                    i = smallest;
                }
            }
            return top;
        }
    }

    /** Walkway lines from a saved OpenStreetMap FeatureCollection plus the campus path. */
    function linesFromFeatures(featureCollection, pathwayGeometry) {
        const lines = [];
        (featureCollection?.features || []).forEach((feature) => {
            const tags = feature?.properties || {}, geometry = feature?.geometry;
            if (!tags.highway || geometry?.type !== 'LineString' || !Array.isArray(geometry.coordinates)) return;
            lines.push({ kind: tags.highway, points: geometry.coordinates.map(([lng, lat]) => [lat, lng]) });
        });
        if (pathwayGeometry?.type === 'LineString') lines.push({ kind: 'campus', points: pathwayGeometry.coordinates.map(([lng, lat]) => [lat, lng]) });
        return lines;
    }

    /** Building outlines ([lat, lng] rings) from the same saved FeatureCollection. Short cuts never pass through them. */
    function buildingsFromFeatures(featureCollection) {
        return (featureCollection?.features || [])
            .filter((feature) => feature?.properties?.building && feature.geometry?.type === 'Polygon' && Array.isArray(feature.geometry.coordinates?.[0]))
            .map((feature) => feature.geometry.coordinates[0].map(([lng, lat]) => [lat, lng]));
    }

    /** Converts a live Overpass answer into the same FeatureCollection shape the Map Manager saves. */
    function featuresFromOverpass(elements) {
        return {
            type: 'FeatureCollection',
            features: (elements || []).filter((way) => way.type === 'way' && Array.isArray(way.geometry) && way.geometry.length >= 2 && way.tags).map((way) => {
                const coordinates = way.geometry.map((point) => [point.lon, point.lat]);
                const closed = coordinates.length >= 4 && coordinates[0][0] === coordinates[coordinates.length - 1][0] && coordinates[0][1] === coordinates[coordinates.length - 1][1];
                return { type: 'Feature', properties: way.tags, geometry: way.tags.building && closed ? { type: 'Polygon', coordinates: [coordinates] } : { type: 'LineString', coordinates } };
            }),
        };
    }

    /**
     * Where people should go and which gates are shut. Assembly points and shelters that are
     * open come first; open exits are used only when no assembly point or shelter is open.
     */
    function planFromMarkers(markers) {
        const open = (types) => markers.filter((marker) => types.includes(marker.type) && marker.status === 'open');
        let targets = open(['assembly', 'shelter']);
        if (!targets.length) targets = open(['exit']);
        return {
            targets: targets.map((marker) => ({ id: marker.id, marker, point: [marker.lat, marker.lng] })),
            blocked: markers.filter((marker) => marker.type === 'exit' && marker.status === 'closed').map((marker) => [marker.lat, marker.lng]),
        };
    }

    /**
     * Builds a router for the given walkways and current dangers.
     *   lines:   [{ kind, points: [[lat, lng], ...] }]
     *   hazards: [{ geometry: GeoJSON Polygon }]   (danger areas to go around)
     *   blocked: [[lat, lng], ...]                 (closed gates)
     *   buildings: [[[lat, lng], ...], ...]         (walls that short cuts off the walkways may not cross)
     *   boundary: GeoJSON Polygon                   (the campus fence: someone inside it is never routed outside it)
     */
    function create({ lines = [], hazards = [], blocked = [], buildings = [], boundary = null }) {
        const firstPoint = lines.find((line) => line.points.length)?.points[0] || hazards[0]?.geometry?.coordinates?.[0]?.[0]?.slice().reverse() || [0, 0];
        const lat0 = firstPoint[0], scale = Math.cos(toRad(lat0));
        const project = ([lat, lng]) => [toRad(lng) * EARTH * scale, toRad(lat) * EARTH];

        const hazardRings = hazards.map((hazard) => (hazard.geometry?.coordinates?.[0] || []).map(([lng, lat]) => project([lat, lng])));
        const blockedXY = blocked.map(project);

        function inRing([x, y], ring) {
            let inside = false;
            for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
                const [xi, yi] = ring[i], [xj, yj] = ring[j];
                if (((yi > y) !== (yj > y)) && x < (xj - xi) * (y - yi) / (yj - yi) + xi) inside = !inside;
            }
            return inside;
        }
        const cross = (o, a, b) => (a[0] - o[0]) * (b[1] - o[1]) - (a[1] - o[1]) * (b[0] - o[0]);
        function segmentsIntersect(a, b, c, d) {
            const d1 = cross(c, d, a), d2 = cross(c, d, b), d3 = cross(a, b, c), d4 = cross(a, b, d);
            return ((d1 > 0) !== (d2 > 0)) && ((d3 > 0) !== (d4 > 0));
        }
        /** Index of the first danger area the straight segment a→b touches, or -1. */
        function hazardOn(a, b, ignore = -1) {
            for (let h = 0; h < hazardRings.length; h++) {
                const ring = hazardRings[h];
                if (ring.length < 4 || h === ignore) continue;
                if (inRing(a, ring) || inRing(b, ring)) return h;
                for (let i = 1; i < ring.length; i++) if (segmentsIntersect(a, b, ring[i - 1], ring[i])) return h;
            }
            return -1;
        }
        const flatDistance = (a, b) => Math.hypot(a[0] - b[0], a[1] - b[1]);

        // The campus fence. Walkway pieces that leave it are marked, and skipped for anyone starting inside.
        const fenceRing = boundary?.type === 'Polygon' && Array.isArray(boundary.coordinates?.[0]) && boundary.coordinates[0].length >= 4
            ? boundary.coordinates[0].map(([lng, lat]) => project([lat, lng])) : null;
        const insideFence = (p) => !fenceRing || inRing(p, fenceRing);
        function leavesFence(a, b) {
            if (!fenceRing) return false;
            if (!inRing(a, fenceRing) || !inRing(b, fenceRing)) return true;
            for (let i = 1; i < fenceRing.length; i++) if (segmentsIntersect(a, b, fenceRing[i - 1], fenceRing[i])) return true;
            return false;
        }

        // Buildings, with bounding boxes so most of them are skipped quickly.
        const buildingShapes = buildings.filter((ring) => ring.length >= 4).map((ring) => {
            const points = ring.map(project), xs = points.map((p) => p[0]), ys = points.map((p) => p[1]);
            return { points, minX: Math.min(...xs), maxX: Math.max(...xs), minY: Math.min(...ys), maxY: Math.max(...ys) };
        });
        const buildingAt = (p) => buildingShapes.findIndex((b) => p[0] >= b.minX && p[0] <= b.maxX && p[1] >= b.minY && p[1] <= b.maxY && inRing(p, b.points));
        /** True when the straight walk a→b goes through a building (other than the ones listed in ignore). */
        function throughBuilding(a, b, ignore = []) {
            const minX = Math.min(a[0], b[0]), maxX = Math.max(a[0], b[0]), minY = Math.min(a[1], b[1]), maxY = Math.max(a[1], b[1]);
            return buildingShapes.some((shape, i) => {
                if (ignore.includes(i) || shape.maxX < minX || shape.minX > maxX || shape.maxY < minY || shape.minY > maxY) return false;
                const ring = shape.points;
                if (inRing(a, ring) || inRing(b, ring)) return true;
                for (let k = 1; k < ring.length; k++) if (segmentsIntersect(a, b, ring[k - 1], ring[k])) return true;
                return false;
            });
        }

        // ---------- graph: shared coordinates become shared nodes ----------
        const nodes = [], xy = [], lineOf = [], edges = [], index = new Map();
        const avoided = new Set();
        const isBlocked = (p) => blockedXY.some((gate) => flatDistance(gate, p) <= GATE_RADIUS);
        function nodeFor(point, lineId) {
            const key = `${point[0].toFixed(6)},${point[1].toFixed(6)}`;
            let id = index.get(key);
            if (id === undefined) {
                id = nodes.length;
                index.set(key, id);
                nodes.push(point); xy.push(project(point)); lineOf.push(lineId); edges.push([]);
            }
            return id;
        }
        const segments = []; // every usable walkway piece: { a, b, weight, cost, line }
        let onSegmentAdded = () => {};
        function connect(a, b, cost) {
            if (a === b || isBlocked(xy[a]) || isBlocked(xy[b])) return false;
            const hazard = hazardOn(xy[a], xy[b]);
            if (hazard >= 0) { avoided.add(hazard); return false; }
            const weight = meters(nodes[a], nodes[b]) * cost;
            const outside = leavesFence(xy[a], xy[b]);
            edges[a].push([b, weight, outside]); edges[b].push([a, weight, outside]);
            const segment = { a, b, weight, cost, line: lineOf[a], outside };
            segments.push(segment);
            onSegmentAdded(segment, segments.length - 1);
            return true;
        }
        function addPoint(point, lineId) {
            const id = nodes.length;
            nodes.push(point); xy.push(project(point)); lineOf.push(lineId); edges.push([]);
            return id;
        }
        lines.forEach((line, lineId) => {
            const cost = WAY_COST[line.kind] || 1.2;
            for (let i = 1; i < line.points.length; i++) connect(nodeFor(line.points[i - 1], lineId), nodeFor(line.points[i], lineId), cost);
        });

        // Coarse grids make "nearest point" and "nearest walkway" lookups fast.
        const CELL = 40;
        const cellOf = (v) => Math.floor(v / CELL);
        const segmentGrid = new Map();
        const addTo = (gridMap, key, value) => { if (!gridMap.has(key)) gridMap.set(key, []); gridMap.get(key).push(value); };
        function indexSegment(segment, i) {
            const [ax, ay] = xy[segment.a], [bx, by] = xy[segment.b];
            for (let cx = cellOf(Math.min(ax, bx)); cx <= cellOf(Math.max(ax, bx)); cx++) {
                for (let cy = cellOf(Math.min(ay, by)); cy <= cellOf(Math.max(ay, by)); cy++) addTo(segmentGrid, `${cx},${cy}`, i);
            }
        }
        function cellsAround(p, radius, gridMap) {
            const found = new Set(), reach = Math.ceil(radius / CELL), cx = cellOf(p[0]), cy = cellOf(p[1]);
            for (let dx = -reach; dx <= reach; dx++) for (let dy = -reach; dy <= reach; dy++) (gridMap.get(`${cx + dx},${cy + dy}`) || []).forEach((v) => found.add(v));
            return found;
        }
        /** Nearest points on walkway pieces within radius of p: [{ segment, t, point, distance }], closest first. */
        function pointsOnWalkways(p, radius, keep = () => true) {
            const found = [];
            cellsAround(p, radius, segmentGrid).forEach((i) => {
                const segment = segments[i];
                if (!keep(segment)) return;
                const a = xy[segment.a], b = xy[segment.b];
                const dx = b[0] - a[0], dy = b[1] - a[1], lengthSq = dx * dx + dy * dy;
                const t = lengthSq ? Math.max(0, Math.min(1, ((p[0] - a[0]) * dx + (p[1] - a[1]) * dy) / lengthSq)) : 0;
                const point = [a[0] + dx * t, a[1] + dy * t], distance = flatDistance(point, p);
                if (distance <= radius) found.push({ segment, t, point, distance });
            });
            return found.sort((x, y) => x.distance - y.distance);
        }
        segments.forEach(indexSegment);
        onSegmentAdded = indexSegment;

        // Join loose ends: walkways that stop just short of another (OpenStreetMap often leaves small
        // gaps), and the hand-drawn campus path. The end is joined to the nearest point on the other
        // walkway, splitting that piece there.
        const original = nodes.length;
        for (let id = 0; id < original; id++) {
            const line = lines[lineOf[id]].points, isCampusPath = lines[lineOf[id]].kind === 'campus';
            const isEnd = nodeFor(line[0], lineOf[id]) === id || nodeFor(line[line.length - 1], lineOf[id]) === id;
            if (!(edges[id].length <= 1 || (isCampusPath && isEnd))) continue;
            const hit = pointsOnWalkways(xy[id], isCampusPath ? PATH_JOIN_RADIUS : JOIN_RADIUS, (segment) => segment.line !== lineOf[id] && segment.a !== id && segment.b !== id)[0];
            if (!hit) continue;
            if (hit.t <= 0.001 || hit.t >= 0.999) { connect(id, hit.t <= 0.001 ? hit.segment.a : hit.segment.b, OFF_PATH_COST); continue; }
            const a = nodes[hit.segment.a], b = nodes[hit.segment.b];
            const split = addPoint([a[0] + (b[0] - a[0]) * hit.t, a[1] + (b[1] - a[1]) * hit.t], hit.segment.line);
            connect(split, hit.segment.a, hit.segment.cost);
            connect(split, hit.segment.b, hit.segment.cost);
            connect(id, split, OFF_PATH_COST);
        }

        /**
         * The closest points on nearby walkways to p: [{ segment, t, point, distance }]. Only walkways
         * almost as close as the nearest one are kept, so a route never cuts across a building to
         * reach a walkway far behind it.
         */
        function nearestOnWalkways(p, radius, isSafe, keep) {
            const found = pointsOnWalkways(p, radius, keep).filter((hit) => isSafe(hit.point));
            if (!found.length) return [];
            // Several nearby walkways (one per walkway line), so a dead-end fragment cannot trap the route.
            const seenLines = new Set();
            return found.filter((hit) => hit.distance <= found[0].distance + 40 && !seenLines.has(hit.segment.line) && seenLines.add(hit.segment.line)).slice(0, 4);
        }

        /**
         * Route from a [lat, lng] start to the nearest of the targets ([{ id, point }]).
         * Returns { path, meters, seconds, target, onWalkways, avoided } or null when no target exists.
         */
        function route(start, targets) {
            const startXY = project(start);
            const reachable = targets.filter((target) => { const p = project(target.point); return hazardOn(p, p) < 0; });
            if (!reachable.length) return null;

            // Ids: walkway points first, then the start, the targets, and finally the temporary points
            // where the start and the targets join their nearest walkways.
            const START = nodes.length, FIRST_TARGET = START + 1, LAST_TARGET = START + reachable.length;
            let nextId = LAST_TARGET + 1;
            const extra = new Map(), extraPoint = new Map();
            const link = (from, to, weight) => { if (!extra.has(from)) extra.set(from, []); extra.get(from).push([to, weight]); };
            const latLngAt = (segment, t) => { const a = nodes[segment.a], b = nodes[segment.b]; return [a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t]; };
            // Someone standing inside a danger area or a building must be able to walk out of it.
            const startHazard = hazardRings.findIndex((ring) => ring.length >= 4 && inRing(startXY, ring));
            const startBuilding = buildingAt(startXY);
            // Someone inside the campus fence stays inside it: walkway pieces and short cuts that
            // leave the fence are not used. (Someone outside may use outside streets to get in.)
            const stayInside = Boolean(fenceRing) && insideFence(startXY);
            const usableSegment = (segment) => !(stayInside && segment.outside);
            const fenceOk = (a, b) => !stayInside || !leavesFence(a, b);
            const clearFromStart = (q, extraIgnore = []) => hazardOn(startXY, q, startHazard) < 0 && !throughBuilding(startXY, q, [startBuilding, ...extraIgnore]) && fenceOk(startXY, q);

            const startJoins = nearestOnWalkways(startXY, LINK_RADIUS, (q) => clearFromStart(q), usableSegment).map((hit) => {
                const id = nextId++;
                extraPoint.set(id, latLngAt(hit.segment, hit.t));
                link(START, id, hit.distance * OFF_PATH_COST);
                link(id, hit.segment.a, hit.segment.weight * hit.t);
                link(id, hit.segment.b, hit.segment.weight * (1 - hit.t));
                return { id, hit };
            });
            reachable.forEach((target, i) => {
                const targetId = FIRST_TARGET + i, targetXY = project(target.point);
                const targetBuilding = buildingAt(targetXY); // a shelter can be inside a building
                // Gates sit on the fence line, so the last step to an exit may touch it.
                const lastStepOk = (q) => target.marker?.type === 'exit' || fenceOk(q, targetXY);
                nearestOnWalkways(targetXY, TARGET_RADIUS, (q) => hazardOn(q, targetXY) < 0 && !throughBuilding(q, targetXY, [targetBuilding]) && lastStepOk(q), usableSegment).forEach((hit) => {
                    const id = nextId++;
                    extraPoint.set(id, latLngAt(hit.segment, hit.t));
                    link(hit.segment.a, id, hit.segment.weight * hit.t);
                    link(hit.segment.b, id, hit.segment.weight * (1 - hit.t));
                    link(id, targetId, hit.distance * OFF_PATH_COST);
                    // Start and target on the same walkway piece: walk straight along it.
                    startJoins.filter((join) => join.hit.segment === hit.segment).forEach((join) => link(join.id, id, hit.segment.weight * Math.abs(join.hit.t - hit.t)));
                });
                const direct = flatDistance(startXY, targetXY);
                if (direct <= DIRECT_RADIUS && clearFromStart(targetXY, [targetBuilding]) && lastStepOk(startXY)) link(START, targetId, direct * OFF_PATH_COST);
            });

            // Dijkstra: always expand the closest unvisited point; the first safe place reached is the nearest by walking.
            const cost = new Map([[START, 0]]), previous = new Map(), heap = new MinHeap();
            heap.push(START, 0);
            let reached = -1;
            while (heap.size) {
                const [distance, node] = heap.pop();
                if (distance > (cost.get(node) ?? Infinity)) continue;
                if (node >= FIRST_TARGET && node <= LAST_TARGET) { reached = node; break; }
                const neighbours = node < START ? edges[node].concat(extra.get(node) || []) : (extra.get(node) || []);
                for (const [next, weight, outside] of neighbours) {
                    if (outside && stayInside) continue;
                    const total = distance + weight;
                    if (total < (cost.get(next) ?? Infinity)) { cost.set(next, total); previous.set(next, node); heap.push(next, total); }
                }
            }

            if (reached < 0) {
                // No walkway connects the start to any safe place. Never draw a straight line through
                // buildings: report it, with the closest safe place and the nearest walkway if there is one.
                const closest = reachable.map((target) => ({ target, distance: meters(start, target.point) })).sort((a, b) => a.distance - b.distance)[0];
                const walkway = startJoins[0] ? extraPoint.get(startJoins[0].id) : null;
                return { noRoute: true, reason: startJoins.length ? 'disconnected' : 'no-walkway', path: [start], meters: closest.distance, seconds: closest.distance / WALK_SPEED, target: closest.target, nearestWalkway: walkway, onWalkways: false, avoided: 0 };
            }
            const target = reachable[reached - FIRST_TARGET];
            const path = [];
            for (let node = reached; node !== undefined; node = previous.get(node)) {
                path.push(node === START ? start : node === reached ? target.point : node < START ? nodes[node] : extraPoint.get(node));
                if (node === START) break;
            }
            path.reverse();
            let length = 0;
            for (let i = 1; i < path.length; i++) length += meters(path[i - 1], path[i]);
            // Only mention danger areas the route actually had to go around: ones that cut a walkway
            // and overlap the area the route covers (its bounding box, plus a 30 m margin).
            const pathXY = path.map(project), margin = 30;
            const box = { minX: Math.min(...pathXY.map((p) => p[0])) - margin, maxX: Math.max(...pathXY.map((p) => p[0])) + margin, minY: Math.min(...pathXY.map((p) => p[1])) - margin, maxY: Math.max(...pathXY.map((p) => p[1])) + margin };
            const overlapsRoute = (ring) => {
                const xs = ring.map((p) => p[0]), ys = ring.map((p) => p[1]);
                return Math.max(...xs) >= box.minX && Math.min(...xs) <= box.maxX && Math.max(...ys) >= box.minY && Math.min(...ys) <= box.maxY;
            };
            const touched = [...avoided].filter((h) => overlapsRoute(hazardRings[h])).length;
            return { path, meters: length, seconds: length / WALK_SPEED, target, onWalkways: true, avoided: touched };
        }

        return { route, nodeCount: nodes.length, hasWalkways: edges.some((list) => list.length > 0) };
    }

    function describe(result) {
        const distance = result.meters >= 1000 ? `${(result.meters / 1000).toFixed(1)} km` : `${Math.max(10, Math.round(result.meters / 10) * 10)} m`;
        const minutes = Math.max(1, Math.round(result.seconds / 60));
        return { distance, minutes, text: `${distance} · about ${minutes} min walk` };
    }

    /**
     * Draws a route on a Leaflet layer group: a green line along the walkways and the start. When no
     * route exists, only the start is shown (plus the nearest mapped path, if any), never a guessed line.
     */
    function draw(group, result, pane = 'overlayPane', { start: showStart = true } = {}) {
        group.clearLayers();
        const start = result.path[0];
        if (result.noRoute) {
            if (result.nearestWalkway) {
                L.polyline([start, result.nearestWalkway], { pane, interactive: false, color: '#6b6f7b', weight: 3, dashArray: '4 6' }).addTo(group);
                L.circleMarker(result.nearestWalkway, { pane, radius: 6, color: '#6b6f7b', weight: 2, fillColor: '#ffffff', fillOpacity: 1 }).bindTooltip('Nearest mapped path').addTo(group);
            }
        } else {
            const style = { pane, interactive: false, lineCap: 'round', lineJoin: 'round' };
            L.polyline(result.path, { ...style, color: '#ffffff', weight: 11, opacity: 0.95 }).addTo(group);
            L.polyline(result.path, { ...style, color: '#1f8a5b', weight: 6, opacity: 1 }).addTo(group);
        }
        // A live "you are here" dot already marks the start, so callers can leave this one out.
        if (showStart) L.circleMarker(start, { pane, radius: 8, color: '#ffffff', weight: 3, fillColor: '#2f6fd1', fillOpacity: 1 }).bindTooltip('Start').addTo(group);
        return group;
    }

    window.EvacRoute = { create, linesFromFeatures, buildingsFromFeatures, featuresFromOverpass, planFromMarkers, describe, draw, meters };
})();
