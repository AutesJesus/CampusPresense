/*
 * Map Studio (admin/secret.php): draws and edits the custom campus map (includes/custom_map.php), CAD style.
 * The map document is the single source of truth: every change goes through change(), which keeps undo / redo,
 * marks the map unsaved and redraws. Leaflet.draw supplies the drawing and corner-editing handles.
 * Geometry tools (rotate, scale, mirror, offset, array, square up, typed lengths) work in metres on a flat local
 * grid centred on the campus, which is exact enough at campus size.
 * Command line (bottom): type a command or its alias (RO, SC, MI, AR, O, DI, REC, L, …) and press Enter or Space.
 */
(function () {
    'use strict';
    const root = document.querySelector('[data-map-studio]');
    const configEl = document.getElementById('ms-config');
    if (!root || !configEl || !window.L || !L.Draw || !window.CampusCustomMap) return;

    const cfg = JSON.parse(configEl.textContent);
    const CM = window.CampusCustomMap;
    const types = cfg.types;
    const esc = CM.esc;
    const q = (selector) => root.querySelector(selector);
    const qa = (selector) => [...root.querySelectorAll(selector)];
    const GEOM_TOOL = { area: 'area', rect: 'area', line: 'line', point: 'point', label: 'point' };
    const DRAFT_KEY = 'map-studio-draft';

    let doc = cfg.doc;
    let version = cfg.version;
    let snapshot = JSON.stringify(doc);
    const undoStack = [];
    const redoStack = [];
    let dirty = false;
    let activeId = doc.layers.length ? doc.layers[doc.layers.length - 1].id : null;
    let selection = [];            // selected feature ids (last = the one the Shape panel shows)
    let basePoint = null;          // rotate / scale / mirror around this (null = centre of the selection)
    let tool = 'select';
    let preview = false;
    let snapOn = true;
    let orthoOn = false;
    let gridOn = false;
    let gridSize = 1;
    let floor = null;
    let shiftDown = false;
    let lastMouse = null;
    let clipboard = [];
    const lastType = { outdoor: { area: 'building', line: 'walkway', point: 'gate' }, interior: { area: 'room', line: 'wall', point: 'door' } };

    // ---------- small helpers ----------
    const uid = (prefix) => `${prefix}${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;
    const activeLayer = () => doc.layers.find((l) => l.id === activeId) || null;
    const findFeature = (id) => {
        for (const layer of doc.layers) { const feature = layer.features.find((f) => f.id === id); if (feature) return { layer, feature }; }
        return null;
    };
    const selected = () => selection.map(findFeature).filter(Boolean);
    const editable = () => selected().filter((s) => !s.layer.locked);
    const primary = () => (selection.length ? findFeature(selection[selection.length - 1]) : null);
    const typesFor = (geom, kind) => Object.entries(types).filter(([, t]) => t.geom === geom && (t.kind === kind || t.kind === 'any'));
    const round = (n) => Math.round(n * 1e8) / 1e8;
    const toLngLat = (ll) => [round(ll.lng), round(ll.lat)];
    const clone = (value) => JSON.parse(JSON.stringify(value));
    const floorName = CM.floorName;
    const fmtArea = (m2) => (m2 >= 10000 ? `${(m2 / 10000).toFixed(2)} ha` : `${m2 < 100 ? m2.toFixed(1) : Math.round(m2).toLocaleString()} m²`);
    const fmtLength = (m) => (m >= 1000 ? `${(m / 1000).toFixed(2)} km` : `${m.toFixed(2)} m`);
    const fmtAngle = (deg) => `${(((deg % 360) + 360) % 360).toFixed(1)}°`;
    const num = (text) => { const n = parseFloat(String(text).replace(',', '.')); return Number.isFinite(n) ? n : null; };
    let toastTimer = null;
    function toast(text) {
        const box = q('[data-ms-toast]');
        box.textContent = text;
        box.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { box.hidden = true; }, 3200);
    }

    // ---------- map, background, fence ----------
    const map = L.map('ms-map', { zoomControl: false, maxZoom: cfg.zoom.max, minZoom: 3, zoomSnap: 1, zoomDelta: 1, wheelPxPerZoomLevel: 90, boxZoom: false, doubleClickZoom: false });
    L.control.zoom({ position: 'bottomright' }).addTo(map);
    L.control.scale({ position: 'bottomleft', imperial: false, maxWidth: 140 }).addTo(map);
    map.createPane('ms-mask').style.zIndex = 390;
    map.createPane('ms-grid').style.zIndex = 395;
    map.createPane('ms-fence').style.zIndex = 450;
    map.createPane('ms-tools').style.zIndex = 460;
    ['ms-grid', 'ms-fence'].forEach((pane) => { map.getPane(pane).style.pointerEvents = 'none'; });
    const bases = {
        satellite: L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: cfg.zoom.max, maxNativeZoom: 18, attribution: 'Imagery &copy; Esri, Maxar, Earthstar Geographics' }),
        street: L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: cfg.zoom.max, maxNativeZoom: 19, attribution: '&copy; OpenStreetMap contributors' }),
        plain: null,
    };
    let base = 'satellite';
    let baseFade = 0.85;
    function setBase(key) {
        Object.values(bases).forEach((layer) => layer && map.hasLayer(layer) && map.removeLayer(layer));
        base = key;
        if (bases[key]) bases[key].setOpacity(baseFade).addTo(map);
        root.classList.toggle('is-plain', key === 'plain');
        qa('[data-ms-base]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.msBase === key)));
        try { localStorage.setItem('map-studio-base', key); } catch (_) { /* storage blocked */ }
    }
    try { base = localStorage.getItem('map-studio-base') || 'satellite'; } catch (_) { /* storage blocked */ }
    setBase(bases[base] !== undefined ? base : 'satellite');

    const fenceLatLngs = cfg.fence ? cfg.fence.map(([lng, lat]) => [lat, lng]) : null;
    let mask = null;
    if (fenceLatLngs) {
        L.polygon(fenceLatLngs, { pane: 'ms-fence', color: '#b4505a', weight: 2.5, dashArray: '7 6', fill: false, interactive: false }).addTo(map);
        const around = L.polygon(fenceLatLngs).getBounds().pad(8); // dims a few km around campus (a whole-world ring draws badly when zoomed in)
        mask = L.polygon([[around.getSouthWest(), around.getNorthWest(), around.getNorthEast(), around.getSouthEast()], fenceLatLngs], { pane: 'ms-mask', stroke: false, fillColor: '#10121a', fillOpacity: 0.42, interactive: false }).addTo(map);
        map.fitBounds(L.polygon(fenceLatLngs).getBounds(), { padding: [30, 30] });
    } else {
        map.setView([11.0105, 124.6055], 17);
        toast('No campus fence yet: draw it in Map Manager first so the map has a boundary.');
    }

    // ---------- metres: a flat local grid around campus (x east, y north) ----------
    const ORIGIN = fenceLatLngs ? { lat: fenceLatLngs[0][0], lng: fenceLatLngs[0][1] } : { lat: map.getCenter().lat, lng: map.getCenter().lng };
    const K_LAT = 110574;
    const K_LNG = 111320 * Math.cos(ORIGIN.lat * Math.PI / 180);
    const xy = (c) => [(c[0] - ORIGIN.lng) * K_LNG, (c[1] - ORIGIN.lat) * K_LAT];
    const lngLat = (p) => [round(ORIGIN.lng + p[0] / K_LNG), round(ORIGIN.lat + p[1] / K_LAT)];
    const llXY = (ll) => xy([ll.lng, ll.lat]);
    const xyLL = (p) => { const [lng, lat] = lngLat(p); return L.latLng(lat, lng); };
    const angleOf = (a, b) => Math.atan2(b[1] - a[1], b[0] - a[0]) * 180 / Math.PI;
    const dist = (a, b) => Math.hypot(b[0] - a[0], b[1] - a[1]);
    function mapCoords(geometry, f) {
        const each = (c) => lngLat(f(xy(c)));
        if (geometry.type === 'Point') return { type: 'Point', coordinates: each(geometry.coordinates) };
        if (geometry.type === 'LineString') return { type: 'LineString', coordinates: geometry.coordinates.map(each) };
        return { type: 'Polygon', coordinates: [geometry.coordinates[0].map(each)] };
    }
    const coordsOf = (g) => (g.type === 'Point' ? [g.coordinates] : g.type === 'LineString' ? g.coordinates : g.coordinates[0]);
    function boundsXY(list) {
        const b = [Infinity, Infinity, -Infinity, -Infinity];
        list.forEach(({ feature }) => coordsOf(feature.geometry).forEach((c) => { const [x, y] = xy(c); b[0] = Math.min(b[0], x); b[1] = Math.min(b[1], y); b[2] = Math.max(b[2], x); b[3] = Math.max(b[3], y); }));
        return b;
    }
    const pivotXY = (list) => (basePoint ? llXY(basePoint) : (() => { const b = boundsXY(list); return [(b[0] + b[2]) / 2, (b[1] + b[3]) / 2]; })());
    const rotateFn = (deg, p) => { const t = deg * Math.PI / 180; const c = Math.cos(t); const s = Math.sin(t); return ([x, y]) => [p[0] + (x - p[0]) * c - (y - p[1]) * s, p[1] + (x - p[0]) * s + (y - p[1]) * c]; };
    const scaleFn = (k, p) => ([x, y]) => [p[0] + (x - p[0]) * k, p[1] + (y - p[1]) * k];
    const mirrorFn = (axis, p) => ([x, y]) => (axis === 'v' ? [2 * p[0] - x, y] : [x, 2 * p[1] - y]);
    const signedArea = (pts) => pts.reduce((sum, a, i) => { const b = pts[(i + 1) % pts.length]; return sum + (a[0] * b[1] - b[0] * a[1]); }, 0) / 2;
    const openRing = (g) => g.coordinates[0].slice(0, -1).map(xy);
    const closeRing = (pts) => { const ring = pts.map(lngLat); ring.push(ring[0].slice()); return ring; };

    // ---------- drawing the document ----------
    const drawn = L.layerGroup().addTo(map);
    const index = new Map(); // feature id → { item, main, feature, layer }
    let editingMain = null;
    let handles = [];

    function layerShown(layer, zoom) {
        if (layer.visible === false) return false;
        if (!preview && layer.id === activeId) return true;
        if (layer.kind === 'interior' && floor !== null && layer.floor !== floor) return false;
        return zoom >= layer.minZoom && zoom <= layer.maxZoom;
    }

    function stopEditing() {
        if (editingMain) {
            try { if (editingMain.editing) editingMain.editing.disable(); if (editingMain.dragging) editingMain.dragging.disable(); } catch (_) { /* already gone */ }
            editingMain = null;
        }
        handles.forEach((h) => h.remove());
        handles = [];
    }

    function render() {
        stopEditing();
        drawn.clearLayers();
        index.clear();
        updateFloorbar();
        const zoom = map.getZoom();
        const items = [];
        doc.layers.forEach((layer, order) => {
            if (!layerShown(layer, zoom)) return;
            layer.features.forEach((feature) => { const type = types[feature.type]; if (type) items.push({ feature, type, layer, order }); });
        });
        items.sort((a, b) => ((a.layer.kind === 'interior') - (b.layer.kind === 'interior')) || (a.type.z - b.type.z) || (a.order - b.order));
        items.forEach(({ feature, type, layer }) => {
            const item = CM.featureLayer(feature, type, layer, { interactive: !preview });
            const main = item instanceof L.FeatureGroup ? item.getLayers()[1] : item;
            // Layers other than the one being edited are faded, so it's clear what the tools will change.
            if (!preview && layer.id !== activeId) {
                (item instanceof L.FeatureGroup ? item.getLayers() : [item]).forEach((part) => {
                    if (part.setStyle) part.setStyle({ opacity: (part.options.opacity != null ? part.options.opacity : 1) * 0.55, fillOpacity: (part.options.fillOpacity || 0) * 0.55 });
                    else if (part.setOpacity) part.setOpacity(0.6);
                });
            }
            if (feature.name && feature.type !== 'label') {
                main.bindTooltip(esc(feature.name), { permanent: type.geom === 'area', direction: 'center', className: 'cm-label', interactive: false });
            }
            if (!preview) {
                main.on('click', (e) => { L.DomEvent.stop(e); onFeatureClick(feature, layer, e); });
                main.on('mousedown', (e) => onFeatureMouseDown(e, feature, layer));
            }
            item.addTo(drawn);
            index.set(feature.id, { item, main, feature, layer });
        });
        applySelection();
        updateReadout();
    }

    function applySelection() {
        stopEditing();
        if (preview) return;
        selection.forEach((id) => {
            const entry = index.get(id);
            if (!entry) return;
            if (entry.main instanceof L.Marker) { const el = entry.main.getElement(); if (el) el.classList.add('is-selected'); return; }
            entry.main.setStyle({ color: '#e0a100', weight: Math.max(2.5, (entry.main.options.weight || 1) + 1), opacity: 1 });
            entry.main.bringToFront();
        });
        const only = selection.length === 1 ? index.get(selection[0]) : null;
        if (only && !only.layer.locked) {
            if (only.main instanceof L.Marker && (tool === 'select' || tool === 'move')) {
                only.main.dragging.enable();
                only.main.off('dragend').on('dragend', () => commitGeometry(only));
                editingMain = only.main;
            } else if (tool === 'select' && only.main.editing) {
                only.main.editing.enable();
                only.main.off('edit').on('edit', () => commitGeometry(only));
                editingMain = only.main;
            }
        }
        if ((tool === 'rotate' || tool === 'scale') && editable().length) showHandles();
    }

    function geometryOf(main, geom) {
        if (geom === 'point') return { type: 'Point', coordinates: toLngLat(main.getLatLng()) };
        let latlngs = main.getLatLngs();
        if (geom === 'line') return { type: 'LineString', coordinates: latlngs.map(toLngLat) };
        latlngs = Array.isArray(latlngs[0]) ? latlngs[0] : latlngs;
        const ring = latlngs.map(toLngLat);
        if (ring.length && (ring[0][0] !== ring[ring.length - 1][0] || ring[0][1] !== ring[ring.length - 1][1])) ring.push(ring[0].slice());
        return { type: 'Polygon', coordinates: [ring] };
    }

    function commitGeometry(entry) {
        const geom = types[entry.feature.type].geom;
        const geometry = geometryOf(entry.main, geom);
        // After Leaflet.draw finishes its own event, so the redraw doesn't pull the handles out from under it.
        setTimeout(() => change(() => { const found = findFeature(entry.feature.id); if (found) found.feature.geometry = geometry; }, { keepPanels: true }), 0);
    }

    /** Shows a geometry on the map without changing the document (live preview while dragging). */
    function previewGeometry(id, geometry) {
        const entry = index.get(id);
        if (!entry) return;
        if (geometry.type === 'Point') { entry.main.setLatLng([geometry.coordinates[1], geometry.coordinates[0]]); return; }
        const latlngs = coordsOf(geometry).map(([lng, lat]) => [lat, lng]);
        (entry.item instanceof L.FeatureGroup ? entry.item.getLayers() : [entry.item]).forEach((part) => part.setLatLngs(latlngs));
    }

    // ---------- changes, undo, redo, draft ----------
    function change(mutate, opts = {}) {
        undoStack.push(snapshot);
        if (undoStack.length > 150) undoStack.shift();
        redoStack.length = 0;
        mutate();
        snapshot = JSON.stringify(doc);
        selection = selection.filter((id) => findFeature(id));
        setDirty(true);
        render();
        if (!opts.keepPanels) renderPanels(); else renderShape();
        updateUndo();
    }
    function restore(json) {
        doc = JSON.parse(json);
        snapshot = json;
        if (!doc.layers.some((l) => l.id === activeId)) activeId = doc.layers.length ? doc.layers[doc.layers.length - 1].id : null;
        selection = selection.filter((id) => findFeature(id));
        setDirty(true);
        render();
        renderPanels();
        updateUndo();
    }
    function undo() { if (!undoStack.length) { log('Nothing to undo.'); return; } redoStack.push(snapshot); restore(undoStack.pop()); log('Undone.'); }
    function redo() { if (!redoStack.length) { log('Nothing to redo.'); return; } undoStack.push(snapshot); restore(redoStack.pop()); log('Redone.'); }
    function updateUndo() {
        q('[data-ms-undo]').disabled = !undoStack.length;
        q('[data-ms-redo]').disabled = !redoStack.length;
    }
    let draftTimer = null;
    function setDirty(value) {
        dirty = value;
        root.classList.toggle('is-dirty', dirty);
        if (dirty) q('[data-ms-status]').textContent = 'Unsaved changes';
        clearTimeout(draftTimer);
        draftTimer = setTimeout(() => {
            try {
                if (dirty) localStorage.setItem(DRAFT_KEY, JSON.stringify({ version, doc, at: Date.now() }));
                else localStorage.removeItem(DRAFT_KEY);
            } catch (_) { /* storage blocked or full */ }
        }, 600);
    }
    window.addEventListener('beforeunload', (e) => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

    // ---------- placing points: object snap, then ortho and grid ----------
    function snapInfo(latlng) {
        if (!snapOn) return null;
        const p = map.latLngToContainerPoint(latlng);
        let best = null;
        let bestDistance = 12; // px: corners first
        let bestEdge = null;
        let bestEdgeDistance = 8;
        const consider = (ring) => {
            const points = ring.map((ll) => map.latLngToContainerPoint(ll));
            points.forEach((pt, i) => {
                const d = pt.distanceTo(p);
                if (d < bestDistance) { bestDistance = d; best = ring[i]; }
                if (i === 0) return;
                const a = points[i - 1];
                const dx = pt.x - a.x; const dy = pt.y - a.y;
                const len = dx * dx + dy * dy;
                if (!len) return;
                const t = Math.max(0, Math.min(1, ((p.x - a.x) * dx + (p.y - a.y) * dy) / len));
                const proj = L.point(a.x + t * dx, a.y + t * dy);
                const de = proj.distanceTo(p);
                if (de < bestEdgeDistance) { bestEdgeDistance = de; bestEdge = map.containerPointToLatLng(proj); }
            });
        };
        if (fenceLatLngs) consider(fenceLatLngs.map(([lat, lng]) => L.latLng(lat, lng)));
        index.forEach(({ feature }) => consider(coordsOf(feature.geometry).map(([lng, lat]) => L.latLng(lat, lng))));
        if (basePoint) consider([basePoint]);
        return best ? L.latLng(best.lat, best.lng) : bestEdge;
    }
    /** Where a click really goes: a snapped corner or edge wins; otherwise grid, then ortho from the previous point. */
    function place(latlng, previous) {
        const snapped = snapInfo(latlng);
        if (snapped) return snapped;
        let p = llXY(latlng);
        if (gridOn) p = p.map((v) => Math.round(v / gridSize) * gridSize);
        if (orthoOn && previous) {
            const prev = llXY(previous);
            if (Math.abs(p[0] - prev[0]) >= Math.abs(p[1] - prev[1])) p[1] = prev[1]; else p[0] = prev[0];
        }
        return xyLL(p);
    }

    // ---------- grid ----------
    const gridLayer = L.layerGroup().addTo(map);
    function drawGrid() {
        gridLayer.clearLayers();
        if (!gridOn || preview) return;
        const b = map.getBounds();
        const sw = llXY(b.getSouthWest());
        const ne = llXY(b.getNorthEast());
        const pxPerMetre = map.getSize().x / Math.max(1e-6, ne[0] - sw[0]);
        let step = gridSize;
        while (step * pxPerMetre < 9) step *= step % 5 === 0 || String(step).startsWith('2') ? 2 : 5;
        const lines = Math.ceil((ne[0] - sw[0]) / step) + Math.ceil((ne[1] - sw[1]) / step);
        if (lines > 400) return;
        const style = (major) => ({ pane: 'ms-grid', color: '#ffffff', weight: major ? 1 : 0.6, opacity: major ? 0.35 : 0.18, interactive: false });
        for (let x = Math.floor(sw[0] / step) * step; x <= ne[0]; x += step) {
            L.polyline([xyLL([x, sw[1]]), xyLL([x, ne[1]])], style(Math.round(x / step) % 5 === 0)).addTo(gridLayer);
        }
        for (let y = Math.floor(sw[1] / step) * step; y <= ne[1]; y += step) {
            L.polyline([xyLL([sw[0], y]), xyLL([ne[0], y])], style(Math.round(y / step) % 5 === 0)).addTo(gridLayer);
        }
    }
    map.on('moveend zoomend', drawGrid);

    // ---------- tools ----------
    let drawer = null;
    let restartDrawing = false;
    let ignoreStop = false;

    /** Stops the drawing handler on purpose (its "stopped" event then changes nothing). */
    function cancelDrawer() {
        if (!drawer) return;
        const handler = drawer;
        drawer = null;
        restartDrawing = false;
        ignoreStop = true;
        try { handler.disable(); } finally { ignoreStop = false; }
    }

    function setTool(next) {
        if (preview && next !== 'select') setPreview(false);
        cancelDrawer();
        if (tool === 'measure' && next !== 'measure') clearMeasure();
        if (pending) endPrompt();
        tool = next;
        qa('[data-ms-tool]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.msTool === tool)));
        root.dataset.tool = tool;
        if (GEOM_TOOL[tool]) startDrawing();
        applySelection();
        updateHint();
        if ((tool === 'rotate' || tool === 'scale') && !editable().length) log(`${tool === 'rotate' ? 'ROTATE' : 'SCALE'}: select shapes (Shift+click adds more), then drag the handle or type ${tool === 'rotate' ? 'an angle' : 'a factor'}.`);
    }

    function lastVertex() {
        const markers = drawer && drawer._markers;
        return markers && markers.length ? markers[markers.length - 1].getLatLng() : null;
    }

    function startDrawing() {
        const layer = activeLayer();
        if (!layer) { toast('Add a layer first.'); setTool('select'); return; }
        if (layer.locked) { toast(`"${layer.name}" is locked. Unlock it in Layers to draw on it.`); tool = 'select'; qa('[data-ms-tool]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.msTool === 'select'))); updateHint(); return; }
        if (layer.visible === false) change(() => { layer.visible = true; });
        const geom = GEOM_TOOL[tool];
        const typeKey = tool === 'label' ? 'label' : currentType(geom, layer.kind);
        const type = types[typeKey];
        const shape = { color: type.stroke || type.fill, fillColor: type.fill || '#ccc', weight: 2, opacity: 1, fillOpacity: 0.55 };
        if (tool === 'area') drawer = new L.Draw.Polygon(map, { shapeOptions: shape, allowIntersection: false, showArea: true, metric: true, showLength: true, guidelineDistance: 12 });
        else if (tool === 'rect') drawer = new L.Draw.Rectangle(map, { shapeOptions: shape, showArea: true, metric: true });
        else if (tool === 'line') drawer = new L.Draw.Polyline(map, { shapeOptions: { color: type.stroke, weight: Math.max(2, Math.min(type.weight || 3, 6)), opacity: 0.9 }, metric: true, showLength: true, guidelineDistance: 12 });
        else drawer = new L.Draw.Marker(map, { icon: CM.pointIcon({ type: typeKey, name: 'Label' }, type, 'is-drawing') });
        if (drawer.addVertex) {
            const addVertex = drawer.addVertex.bind(drawer);
            drawer.rawAddVertex = addVertex;
            drawer.addVertex = (latlng) => addVertex(place(latlng, lastVertex()));
        }
        drawer.enable();
    }

    function currentType(geom, kind) {
        const remembered = lastType[kind] && lastType[kind][geom];
        if (remembered && types[remembered]) return remembered;
        return typesFor(geom, kind)[0][0];
    }

    function addFeature(geometry, typeKey, name) {
        const layer = activeLayer();
        const feature = { id: uid('f'), type: typeKey, name: name || '', geometry };
        restartDrawing = !!GEOM_TOOL[tool];
        change(() => { layer.features.push(feature); });
        selection = [feature.id];
        applySelection();
        renderShape();
        return feature;
    }

    map.on(L.Draw.Event.CREATED, (e) => {
        const layer = activeLayer();
        if (!layer) return;
        const geom = GEOM_TOOL[tool] || 'area';
        const typeKey = tool === 'label' ? 'label' : currentType(geom, layer.kind);
        let geometry;
        if (geom === 'point') geometry = { type: 'Point', coordinates: toLngLat(place(e.layer.getLatLng(), null)) };
        else if (tool === 'rect') {
            const b = e.layer.getBounds();
            const a = llXY(place(b.getSouthWest(), null));
            const c = llXY(place(b.getNorthEast(), null));
            geometry = { type: 'Polygon', coordinates: [closeRing([[a[0], a[1]], [c[0], a[1]], [c[0], c[1]], [a[0], c[1]]])] };
        } else geometry = geometryOf(e.layer, geom);
        addFeature(geometry, typeKey, tool === 'label' ? 'Label' : '');
        log(`${types[typeKey].label} added.`);
        if (tool === 'label') { showTab('shape'); setTimeout(() => { const input = q('[data-ms-field="name"]'); if (input) { input.focus(); input.select(); } }, 30); }
    });
    // Leaflet.draw stops after each shape: keep the tool going for the next one. Stopped by Esc: back to Select.
    map.on(L.Draw.Event.DRAWSTOP, () => {
        if (ignoreStop) return;
        drawer = null;
        if (restartDrawing && GEOM_TOOL[tool]) { restartDrawing = false; setTimeout(() => { if (GEOM_TOOL[tool] && !drawer) startDrawing(); }, 0); return; }
        restartDrawing = false;
        if (GEOM_TOOL[tool]) setTool('select');
    });

    function onFeatureClick(feature, layer, e) {
        if (tool === 'erase') {
            if (layer.locked) { toast(`"${layer.name}" is locked.`); return; }
            change(() => { layer.features = layer.features.filter((f) => f.id !== feature.id); });
            log('Erased 1 shape.');
            return;
        }
        if (GEOM_TOOL[tool] || tool === 'measure') return;
        const additive = (e && e.originalEvent && (e.originalEvent.shiftKey || e.originalEvent.ctrlKey)) || shiftDown;
        select(feature.id, layer, additive);
    }
    map.on('click', (e) => {
        if (tool === 'measure') { measureClick(e.latlng); return; }
        if (['select', 'move', 'rotate', 'scale'].includes(tool) && !boxJustEnded) select(null);
    });

    function select(id, layer, additive) {
        if (!id) { if (!selection.length) return; selection = []; basePoint = null; }
        else if (additive) { selection = selection.includes(id) ? selection.filter((s) => s !== id) : selection.concat(id); }
        else { if (selection.length !== 1 || selection[0] !== id) basePoint = null; selection = [id]; }
        if (layer && !additive && layer.id !== activeId) { activeId = layer.id; renderLayers(); }
        render();
        renderShape();
        if (selection.length) showTab('shape');
    }
    function selectMany(ids, additive) {
        selection = additive ? [...new Set(selection.concat(ids))] : ids;
        basePoint = null;
        render();
        renderShape();
        if (selection.length) showTab('shape');
        log(`${selection.length} shape${selection.length === 1 ? '' : 's'} selected.`);
    }

    // ---------- Move tool: drag the selection ----------
    let moving = null;
    function onFeatureMouseDown(e, feature, layer) {
        if (tool !== 'move' || layer.locked || feature.geometry.type === 'Point') return;
        L.DomEvent.stop(e);
        if (!selection.includes(feature.id)) { selection = [feature.id]; if (layer.id !== activeId) { activeId = layer.id; renderLayers(); } applySelection(); renderShape(); }
        map.dragging.disable();
        moving = { start: e.latlng, originals: editable().map((s) => ({ id: s.feature.id, geometry: clone(s.feature.geometry) })), moved: false };
    }
    map.on('mousemove', (e) => {
        lastMouse = e.latlng;
        updateReadout(e.latlng);
        if (tool === 'measure') measureMove(e.latlng);
        if (!moving) return;
        let d = [llXY(e.latlng)[0] - llXY(moving.start)[0], llXY(e.latlng)[1] - llXY(moving.start)[1]];
        if (orthoOn) d = Math.abs(d[0]) >= Math.abs(d[1]) ? [d[0], 0] : [0, d[1]];
        if (gridOn) d = d.map((v) => Math.round(v / gridSize) * gridSize);
        moving.moved = true;
        moving.results = moving.originals.map((o) => ({ id: o.id, geometry: mapCoords(o.geometry, ([x, y]) => [x + d[0], y + d[1]]) }));
        moving.results.forEach((r) => previewGeometry(r.id, r.geometry));
        setReadoutExtra(`Move ${fmtLength(Math.hypot(d[0], d[1]))} at ${fmtAngle(Math.atan2(d[1], d[0]) * 180 / Math.PI)}`);
    });
    const endMove = () => {
        if (!moving) return;
        const done = moving;
        moving = null;
        map.dragging.enable();
        setReadoutExtra('');
        if (done.moved && done.results) commitResults(done.results, `Moved ${done.results.length} shape${done.results.length === 1 ? '' : 's'}.`);
    };
    map.on('mouseup', endMove);
    document.addEventListener('mouseup', endMove);

    function commitResults(results, message) {
        change(() => results.forEach((r) => { const found = findFeature(r.id); if (found) found.feature.geometry = r.geometry; }), { keepPanels: true });
        if (message) log(message);
    }

    // ---------- box selection: Shift+drag. Left→right picks shapes fully inside, right→left anything touched ----------
    let box = null;
    let boxJustEnded = false;
    const mapEl = map.getContainer();
    mapEl.addEventListener('mousedown', (e) => {
        if (!e.shiftKey || e.button !== 0 || preview || !['select', 'move', 'rotate', 'scale'].includes(tool)) return;
        if (e.target.closest('.leaflet-interactive, .leaflet-marker-icon, .leaflet-control')) return;
        const rect = mapEl.getBoundingClientRect();
        box = { x0: e.clientX - rect.left, y0: e.clientY - rect.top, el: document.createElement('div') };
        box.el.className = 'ms-box';
        mapEl.appendChild(box.el);
        map.dragging.disable();
        e.preventDefault();
    });
    document.addEventListener('mousemove', (e) => {
        if (!box) return;
        const rect = mapEl.getBoundingClientRect();
        box.x1 = e.clientX - rect.left;
        box.y1 = e.clientY - rect.top;
        const crossing = box.x1 < box.x0;
        Object.assign(box.el.style, { left: `${Math.min(box.x0, box.x1)}px`, top: `${Math.min(box.y0, box.y1)}px`, width: `${Math.abs(box.x1 - box.x0)}px`, height: `${Math.abs(box.y1 - box.y0)}px` });
        box.el.classList.toggle('is-crossing', crossing);
    });
    document.addEventListener('mouseup', () => {
        if (!box) return;
        const done = box;
        box = null;
        done.el.remove();
        map.dragging.enable();
        if (done.x1 == null || Math.abs(done.x1 - done.x0) < 4) return;
        const minX = Math.min(done.x0, done.x1); const maxX = Math.max(done.x0, done.x1);
        const minY = Math.min(done.y0, done.y1); const maxY = Math.max(done.y0, done.y1);
        const crossing = done.x1 < done.x0;
        const ids = [];
        index.forEach(({ feature }) => {
            const pts = coordsOf(feature.geometry).map(([lng, lat]) => map.latLngToContainerPoint([lat, lng]));
            const inside = (p) => p.x >= minX && p.x <= maxX && p.y >= minY && p.y <= maxY;
            const fx0 = Math.min(...pts.map((p) => p.x)); const fx1 = Math.max(...pts.map((p) => p.x));
            const fy0 = Math.min(...pts.map((p) => p.y)); const fy1 = Math.max(...pts.map((p) => p.y));
            const hit = crossing ? (fx0 <= maxX && fx1 >= minX && fy0 <= maxY && fy1 >= minY) : pts.every(inside);
            if (hit) ids.push(feature.id);
        });
        boxJustEnded = true;
        setTimeout(() => { boxJustEnded = false; }, 0);
        selectMany(ids, true);
    });

    // ---------- rotate / scale handles ----------
    function showHandles() {
        const list = editable();
        if (!list.length) return;
        const pivot = pivotXY(list);
        const pivotLL = xyLL(pivot);
        const b = boundsXY(list);
        const pivotPx = map.latLngToContainerPoint(pivotLL);
        const topPx = map.latLngToContainerPoint(xyLL([b[0], b[3]])).y;
        const rightPx = map.latLngToContainerPoint(xyLL([b[2], b[3]])).x;
        const handlePx = tool === 'rotate' ? L.point(pivotPx.x, Math.min(topPx, pivotPx.y) - 34) : L.point(Math.max(rightPx, pivotPx.x + 20) + 16, Math.min(topPx, pivotPx.y) - 16);
        const pivotMarker = L.marker(pivotLL, { pane: 'ms-tools', draggable: true, zIndexOffset: 2000, keyboard: false, title: 'Base point: drag it to turn or scale around another spot',
            icon: L.divIcon({ className: 'ms-pivot', iconSize: [22, 22], iconAnchor: [11, 11], html: '<span></span>' }) }).addTo(map);
        pivotMarker.on('dragend', () => { basePoint = place(pivotMarker.getLatLng(), null); applySelection(); log('Base point moved.'); });
        const handle = L.marker(map.containerPointToLatLng(handlePx), { pane: 'ms-tools', draggable: true, zIndexOffset: 2100, keyboard: false, title: tool === 'rotate' ? 'Drag to rotate (Shift: 15° steps)' : 'Drag to scale',
            icon: L.divIcon({ className: `ms-handle is-${tool}`, iconSize: [22, 22], iconAnchor: [11, 11], html: '<span></span>' }) }).addTo(map);
        const guide = L.polyline([pivotLL, handle.getLatLng()], { pane: 'ms-tools', color: '#e0a100', weight: 1.5, dashArray: '4 4', interactive: false }).addTo(map);
        let start = null;
        handle.on('dragstart', () => {
            const h = llXY(handle.getLatLng());
            start = { angle: angleOf(pivot, h), length: dist(pivot, h), originals: list.map((s) => ({ id: s.feature.id, geometry: clone(s.feature.geometry) })) };
        });
        handle.on('drag', () => {
            if (!start) return;
            const h = llXY(handle.getLatLng());
            guide.setLatLngs([pivotLL, handle.getLatLng()]);
            let fn;
            if (tool === 'rotate') {
                let delta = angleOf(pivot, h) - start.angle;
                if (shiftDown) delta = Math.round(delta / 15) * 15;
                start.value = delta;
                fn = rotateFn(delta, pivot);
                setReadoutExtra(`Rotate ${delta.toFixed(1)}°`);
            } else {
                let k = Math.max(0.01, dist(pivot, h) / Math.max(1e-6, start.length));
                if (shiftDown) k = Math.round(k * 4) / 4 || 0.25;
                start.value = k;
                fn = scaleFn(k, pivot);
                setReadoutExtra(`Scale ×${k.toFixed(3)}`);
            }
            start.results = start.originals.map((o) => ({ id: o.id, geometry: mapCoords(o.geometry, fn) }));
            start.results.forEach((r) => previewGeometry(r.id, r.geometry));
        });
        handle.on('dragend', () => {
            setReadoutExtra('');
            if (pending) endPrompt();
            if (start && start.results) commitResults(start.results, tool === 'rotate' ? `Rotated ${start.results.length} shape(s) by ${start.value.toFixed(1)}°.` : `Scaled ${start.results.length} shape(s) ×${start.value.toFixed(3)}.`);
            start = null;
        });
        handles.push(pivotMarker, handle, guide);
    }

    // ---------- transforms (also used by the command line and the Shape panel) ----------
    function needSelection(name) {
        const list = editable();
        if (!list.length) { log(`${name}: select shapes first (click; Shift+click or Shift+drag for more).`); toast('Select shapes first.'); return null; }
        return list;
    }
    function transform(name, fn, message) {
        const list = needSelection(name);
        if (!list) return false;
        commitResults(list.map((s) => ({ id: s.feature.id, geometry: mapCoords(s.feature.geometry, fn(pivotXY(list))) })), message(list.length));
        return true;
    }
    const rotateBy = (deg) => transform('ROTATE', (p) => rotateFn(deg, p), (n) => `Rotated ${n} shape(s) by ${deg}°.`);
    const scaleBy = (k) => (k > 0 ? transform('SCALE', (p) => scaleFn(k, p), (n) => `Scaled ${n} shape(s) ×${k}.`) : (log('SCALE: the factor must be above 0.'), false));
    const mirror = (axis) => transform('MIRROR', (p) => mirrorFn(axis, p), (n) => `Mirrored ${n} shape(s) ${axis === 'v' ? 'left ↔ right' : 'top ↕ bottom'}.`);

    /** A copy of an area (or line) moved outward by d metres (negative = inward), corners kept sharp. */
    function offsetGeometry(geometry, d) {
        const line = geometry.type === 'LineString';
        const pts = line ? geometry.coordinates.map(xy) : openRing(geometry);
        const n = pts.length;
        if (n < 2) return null;
        // Lines: positive = to the left of the drawing direction. Areas: positive = outward, whichever way they were drawn.
        const ccw = signedArea(pts) > 0;
        const edges = [];
        for (let i = 0; i < (line ? n - 1 : n); i++) {
            const a = pts[i]; const b = pts[(i + 1) % n];
            const len = dist(a, b) || 1e-9;
            const left = [-(b[1] - a[1]) / len, (b[0] - a[0]) / len];
            const [nx, ny] = line || !ccw ? left : [-left[0], -left[1]];
            edges.push({ a: [a[0] + nx * d, a[1] + ny * d], b: [b[0] + nx * d, b[1] + ny * d] });
        }
        const meet = (e1, e2, fallback) => {
            const d1 = [e1.b[0] - e1.a[0], e1.b[1] - e1.a[1]]; const d2 = [e2.b[0] - e2.a[0], e2.b[1] - e2.a[1]];
            const cross = d1[0] * d2[1] - d1[1] * d2[0];
            if (Math.abs(cross) < 1e-9) return e2.a;
            const t = ((e2.a[0] - e1.a[0]) * d2[1] - (e2.a[1] - e1.a[1]) * d2[0]) / cross;
            const p = [e1.a[0] + t * d1[0], e1.a[1] + t * d1[1]];
            const far = dist(p, fallback);
            const limit = Math.abs(d) * 4;
            return far > limit ? [fallback[0] + (p[0] - fallback[0]) * limit / far, fallback[1] + (p[1] - fallback[1]) * limit / far] : p;
        };
        const out = [];
        if (line) {
            out.push(edges[0].a);
            for (let i = 1; i < edges.length; i++) out.push(meet(edges[i - 1], edges[i], pts[i]));
            out.push(edges[edges.length - 1].b);
            return { type: 'LineString', coordinates: out.map(lngLat) };
        }
        for (let i = 0; i < n; i++) out.push(meet(edges[(i - 1 + n) % n], edges[i], pts[i]));
        if (Math.sign(signedArea(out)) !== Math.sign(signedArea(pts)) || Math.abs(signedArea(out)) < 0.01) return null;
        return { type: 'Polygon', coordinates: [closeRing(out)] };
    }
    function offsetBy(d) {
        const list = needSelection('OFFSET');
        if (!list) return false;
        const copies = [];
        list.forEach(({ feature, layer }) => {
            if (feature.geometry.type === 'Point') return;
            const geometry = offsetGeometry(feature.geometry, d);
            if (geometry) copies.push({ layer, feature: { ...clone(feature), id: uid('f'), geometry } });
        });
        if (!copies.length) { log('OFFSET: nothing to offset (points can’t be offset, and an area can’t shrink past nothing).'); return false; }
        change(() => copies.forEach(({ layer, feature }) => { const target = doc.layers.find((l) => l.id === layer.id); if (target) target.features.push(feature); }));
        selection = copies.map((c) => c.feature.id);
        render(); renderShape();
        log(`Offset ${copies.length} shape(s) by ${d} m.`);
        return true;
    }

    /** Turns a rough outline into the smallest true rectangle around it (lined up with one of its edges). */
    function squareUp() {
        const list = needSelection('SQUARE');
        if (!list) return false;
        const results = [];
        list.forEach(({ feature }) => {
            if (feature.geometry.type !== 'Polygon') return;
            const pts = openRing(feature.geometry);
            let best = null;
            pts.forEach((a, i) => {
                const b = pts[(i + 1) % pts.length];
                const t = Math.atan2(b[1] - a[1], b[0] - a[0]);
                const c = Math.cos(-t); const s = Math.sin(-t);
                const r = pts.map(([x, y]) => [x * c - y * s, x * s + y * c]);
                const minX = Math.min(...r.map((p) => p[0])); const maxX = Math.max(...r.map((p) => p[0]));
                const minY = Math.min(...r.map((p) => p[1])); const maxY = Math.max(...r.map((p) => p[1]));
                const area = (maxX - minX) * (maxY - minY);
                if (!best || area < best.area) best = { area, t, box: [[minX, minY], [maxX, minY], [maxX, maxY], [minX, maxY]] };
            });
            if (!best) return;
            const c = Math.cos(best.t); const s = Math.sin(best.t);
            results.push({ id: feature.id, geometry: { type: 'Polygon', coordinates: [closeRing(best.box.map(([x, y]) => [x * c - y * s, x * s + y * c]))] } });
        });
        if (!results.length) { log('SQUARE: select areas (buildings, rooms…).'); return false; }
        commitResults(results, `Squared up ${results.length} area(s).`);
        return true;
    }

    /** Rows × columns of copies, spaced in metres (and optionally turned by an angle). */
    function arrayCopies(rows, cols, rowGap, colGap, angle = 0) {
        const list = needSelection('ARRAY');
        if (!list) return false;
        rows = Math.max(1, Math.round(rows)); cols = Math.max(1, Math.round(cols));
        if (rows * cols < 2) { log('ARRAY: ask for at least 2 copies in total.'); return false; }
        if ((rows * cols - 1) * list.length > 500) { log('ARRAY: that would make over 500 copies.'); return false; }
        const t = angle * Math.PI / 180;
        const along = [Math.cos(t), Math.sin(t)]; const across = [-Math.sin(t), Math.cos(t)];
        const copies = [];
        for (let r = 0; r < rows; r++) for (let c = 0; c < cols; c++) {
            if (!r && !c) continue;
            const dx = along[0] * c * colGap + across[0] * r * rowGap;
            const dy = along[1] * c * colGap + across[1] * r * rowGap;
            list.forEach(({ feature, layer }) => copies.push({ layer, feature: { ...clone(feature), id: uid('f'), geometry: mapCoords(feature.geometry, ([x, y]) => [x + dx, y + dy]) } }));
        }
        change(() => copies.forEach(({ layer, feature }) => { const target = doc.layers.find((l) => l.id === layer.id); if (target) target.features.push(feature); }));
        log(`Array: ${rows} × ${cols}, made ${copies.length} cop${copies.length === 1 ? 'y' : 'ies'}.`);
        return true;
    }

    function deleteSelected() {
        const list = editable();
        if (!list.length) { if (selection.length) toast('Those shapes are on a locked layer.'); return; }
        const ids = new Set(list.map((s) => s.feature.id));
        change(() => doc.layers.forEach((layer) => { if (!layer.locked) layer.features = layer.features.filter((f) => !ids.has(f.id)); }));
        selection = [];
        render(); renderShape();
        log(`Erased ${ids.size} shape(s).`);
    }
    function pxToMetres(px) {
        const c = map.getCenter();
        const moved = map.containerPointToLatLng(map.latLngToContainerPoint(c).add(L.point(px[0], px[1])));
        const a = llXY(c); const b = llXY(moved);
        return [b[0] - a[0], b[1] - a[1]];
    }
    function duplicateSelected() {
        const list = selected();
        if (!list.length) return;
        const [dx, dy] = pxToMetres([16, 16]);
        const copies = list.map(({ feature, layer }) => ({ layer, feature: { ...clone(feature), id: uid('f'), geometry: mapCoords(feature.geometry, ([x, y]) => [x + dx, y + dy]) } }));
        change(() => copies.forEach(({ layer, feature }) => doc.layers.find((l) => l.id === layer.id).features.push(feature)));
        selection = copies.map((c) => c.feature.id);
        render(); renderShape();
        log(`Copied ${copies.length} shape(s).`);
    }
    function nudge(px, py) {
        const list = editable();
        if (!list.length) return;
        const [dx, dy] = pxToMetres([px, py]);
        commitResults(list.map((s) => ({ id: s.feature.id, geometry: mapCoords(s.feature.geometry, ([x, y]) => [x + dx, y + dy]) })));
    }
    function copyToClipboard() {
        const list = selected();
        if (!list.length) return;
        clipboard = list.map(({ feature }) => clone(feature));
        log(`${clipboard.length} shape(s) copied. Ctrl+V pastes them at the pointer.`);
    }
    function paste() {
        const layer = activeLayer();
        if (!clipboard.length || !layer) return;
        if (layer.locked) { toast(`"${layer.name}" is locked.`); return; }
        const b = boundsXY(clipboard.map((feature) => ({ feature })));
        const target = lastMouse ? llXY(lastMouse) : llXY(map.getCenter());
        const dx = target[0] - (b[0] + b[2]) / 2; const dy = target[1] - (b[1] + b[3]) / 2;
        const copies = clipboard.map((feature) => {
            const t = types[feature.type];
            const type = t.kind === 'any' || t.kind === layer.kind ? feature.type : currentType(t.geom, layer.kind);
            return { ...clone(feature), id: uid('f'), type, geometry: mapCoords(feature.geometry, ([x, y]) => [x + dx, y + dy]) };
        });
        change(() => { layer.features.push(...copies); });
        selection = copies.map((c) => c.id);
        render(); renderShape();
        log(`Pasted ${copies.length} shape(s) on "${layer.name}".`);
    }
    function selectAll() {
        const layer = activeLayer();
        if (!layer) return;
        selectMany(layer.features.map((f) => f.id), false);
    }

    // ---------- measure (DIST): click points; shows each segment, the total and (3+ points) the area ----------
    const measureLayer = L.layerGroup().addTo(map);
    let measurePts = [];
    let measureDone = false;
    function clearMeasure() { measureLayer.clearLayers(); measurePts = []; measureDone = false; setReadoutExtra(''); }
    function drawMeasure(cursor) {
        measureLayer.clearLayers();
        const pts = cursor && !measureDone ? measurePts.concat([cursor]) : measurePts;
        if (!pts.length) return;
        L.polyline(pts, { pane: 'ms-tools', color: '#00a3c4', weight: 2, dashArray: '6 4', interactive: false }).addTo(measureLayer);
        if (measureDone && measurePts.length > 2) L.polygon(measurePts, { pane: 'ms-tools', color: '#00a3c4', weight: 0, fillOpacity: 0.12, interactive: false }).addTo(measureLayer);
        measurePts.forEach((p) => L.circleMarker(p, { pane: 'ms-tools', radius: 3.5, color: '#00a3c4', fillColor: '#fff', fillOpacity: 1, weight: 2, interactive: false }).addTo(measureLayer));
        let total = 0;
        for (let i = 1; i < pts.length; i++) {
            const a = llXY(pts[i - 1]); const b = llXY(pts[i]);
            const len = dist(a, b);
            total += len;
            if (len > 0.01) L.marker(L.latLng((pts[i - 1].lat + pts[i].lat) / 2, (pts[i - 1].lng + pts[i].lng) / 2), { pane: 'ms-tools', interactive: false, icon: L.divIcon({ className: 'ms-measure-tag', html: `<span>${fmtLength(len)} · ${fmtAngle(angleOf(a, b))}</span>`, iconSize: null }) }).addTo(measureLayer);
        }
        const area = pts.length > 2 ? Math.abs(signedArea(pts.map(llXY))) : 0;
        setReadoutExtra(`Distance ${fmtLength(total)}${area ? ` · area ${fmtArea(area)}` : ''}`);
    }
    function measureClick(latlng) {
        if (measureDone) clearMeasure();
        measurePts.push(place(latlng, measurePts[measurePts.length - 1] || null));
        drawMeasure();
    }
    function measureMove(latlng) { if (measurePts.length && !measureDone) drawMeasure(place(latlng, measurePts[measurePts.length - 1])); }
    function finishMeasure() { if (measurePts.length) { measureDone = true; drawMeasure(); log(q('[data-ms-readout-extra]').textContent); } }

    // ---------- typed input while drawing: @len<angle, @dx,dy, len (toward the pointer), w,h for rectangles ----------
    function typedPoint(text) {
        const prev = lastVertex();
        if (tool === 'rect') {
            const m = text.match(/^@?\s*(-?[\d.]+)\s*[,x×]\s*(-?[\d.]+)$/i);
            if (!m) { log('RECTANG: type width,height in metres, e.g. 20,10 (it starts at the pointer).'); return false; }
            const w = num(m[1]); const h = num(m[2]);
            const a = llXY(place(lastMouse || map.getCenter(), null));
            const ring = [[a[0], a[1]], [a[0] + w, a[1]], [a[0] + w, a[1] + h], [a[0], a[1] + h]];
            addFeature({ type: 'Polygon', coordinates: [closeRing(signedArea(ring) < 0 ? ring.reverse() : ring)] }, currentType('area', activeLayer().kind));
            log(`Rectangle ${Math.abs(w)} × ${Math.abs(h)} m added.`);
            return true;
        }
        if (!prev || !drawer || !drawer.rawAddVertex) { log('Click the first point on the map, then type lengths for the next ones.'); return false; }
        const p = llXY(prev);
        let next = null;
        let m = text.match(/^@\s*(-?[\d.]+)\s*<\s*(-?[\d.]+)$/);
        if (m) { const len = num(m[1]); const t = num(m[2]) * Math.PI / 180; next = [p[0] + len * Math.cos(t), p[1] + len * Math.sin(t)]; }
        m = !next && text.match(/^@\s*(-?[\d.]+)\s*,\s*(-?[\d.]+)$/);
        if (m) next = [p[0] + num(m[1]), p[1] + num(m[2])];
        m = !next && text.match(/^(-?[\d.]+)$/);
        if (m && lastMouse) {
            const c = llXY(lastMouse);
            let t = Math.atan2(c[1] - p[1], c[0] - p[0]);
            if (orthoOn) t = Math.round(t / (Math.PI / 2)) * (Math.PI / 2);
            next = [p[0] + num(m[1]) * Math.cos(t), p[1] + num(m[1]) * Math.sin(t)];
        }
        if (!next) { log('Type @length<angle (e.g. @12<90), @dx,dy (e.g. @5,0) or just a length toward the pointer.'); return false; }
        drawer.rawAddVertex(xyLL(next));
        log(`Point added ${fmtLength(dist(p, next))} at ${fmtAngle(angleOf(p, next))}.`);
        return true;
    }

    // ---------- floors ----------
    function interiorFloors() { return [...new Set(doc.layers.filter((l) => l.kind === 'interior').map((l) => l.floor))].sort((a, b) => a - b); }
    function updateFloorbar() {
        const bar = q('[data-ms-floorbar]');
        const floors = interiorFloors();
        bar.hidden = !floors.length;
        if (!floors.length) { floor = null; return; }
        const active = activeLayer();
        if (!preview && active && active.kind === 'interior') floor = active.floor;
        if (floor === null || !floors.includes(floor)) floor = floors.includes(1) ? 1 : floors[0];
        bar.innerHTML = `<span>Floor</span>${floors.slice().reverse().map((f) => `<button type="button" data-ms-floor="${f}" aria-pressed="${f === floor}" title="Show floor ${floorName(f)}">${floorName(f)}</button>`).join('')}`;
    }
    q('[data-ms-floorbar]').addEventListener('click', (e) => {
        const button = e.target.closest('[data-ms-floor]');
        if (!button) return;
        floor = Number(button.dataset.msFloor);
        const active = activeLayer();
        if (!preview && active && active.kind === 'interior' && active.floor !== floor) {
            const same = doc.layers.find((l) => l.kind === 'interior' && l.floor === floor && l.building === active.building) || doc.layers.find((l) => l.kind === 'interior' && l.floor === floor);
            if (same) { activeId = same.id; selection = []; renderPanels(); }
        }
        render();
    });

    // ---------- status bar readout and hint ----------
    function setReadoutExtra(text) { q('[data-ms-readout-extra]').textContent = text; }
    function updateReadout(latlng) {
        const zoom = map.getZoom();
        const parts = [`Zoom ${zoom}`];
        if (latlng) {
            const p = llXY(latlng);
            parts.push(`X ${p[0].toFixed(2)}  Y ${p[1].toFixed(2)} m`);
            const prev = lastVertex();
            if (prev && GEOM_TOOL[tool]) { const a = llXY(prev); parts.push(`${fmtLength(dist(a, p))} < ${fmtAngle(angleOf(a, p))}`); }
        }
        q('[data-ms-readout]').textContent = parts.join(' · ');
    }
    map.on('zoomend', () => { render(); });

    const HINTS = {
        select: 'Click to select, Shift+click to add, Shift+drag a box (→ inside, ← touching). Drag corners to reshape.',
        move: 'Drag a shape to move the selection. ORTHO keeps it straight; GRID moves in steps.',
        rotate: 'Drag the round handle to turn (Shift = 15° steps), or type an angle and press Enter. Drag the cross to move the base point.',
        scale: 'Drag the square handle to resize, or type a factor (e.g. 2 or 0.5) and press Enter.',
        area: 'Click corners, or type @length<angle / @dx,dy / a length. Enter or the first corner closes it.',
        rect: 'Drag a rectangle, or type width,height in metres (e.g. 20,10) to place one at the pointer.',
        line: 'Click points, or type @length<angle / @dx,dy / a length. Enter finishes.',
        point: 'Click where the point goes.',
        label: 'Click where the text goes, then type it in Shape.',
        measure: 'Click points to measure distances and angles. Enter finishes (3+ points also show the area); Esc clears.',
        erase: 'Click shapes to delete them. Undo brings them back.',
    };
    function updateHint() {
        const hint = q('[data-ms-hint]');
        const layer = activeLayer();
        if (preview) { hint.hidden = false; hint.innerHTML = '<strong>Preview</strong> · zoom in and out to see layers appear; pick a floor at the top left.'; return; }
        const geom = GEOM_TOOL[tool];
        let picker = '';
        if (geom && tool !== 'label' && layer) {
            const current = currentType(geom, layer.kind);
            picker = `<label class="ms-hint-type"><span>Drawing</span><select data-ms-draw-type>${typesFor(geom, layer.kind).map(([key, t]) => `<option value="${key}"${key === current ? ' selected' : ''}>${esc(t.label)}</option>`).join('')}</select></label>`;
        }
        hint.hidden = false;
        hint.innerHTML = `${picker}<span>${esc(HINTS[tool] || '')}</span>${layer ? `<em>on ${esc(layer.name)}</em>` : ''}`;
    }
    q('[data-ms-hint]').addEventListener('change', (e) => {
        if (!e.target.matches('[data-ms-draw-type]')) return;
        const layer = activeLayer();
        lastType[layer.kind][GEOM_TOOL[tool]] = e.target.value;
        cancelDrawer();
        startDrawing();
    });

    // ---------- toggles: SNAP, ORTHO, GRID ----------
    function setToggle(name, on) {
        if (name === 'snap') snapOn = on;
        if (name === 'ortho') orthoOn = on;
        if (name === 'grid') { gridOn = on; drawGrid(); }
        const button = q(`[data-ms-toggle="${name}"]`);
        if (button) button.setAttribute('aria-pressed', String(on));
        log(`${name.toUpperCase()} ${on ? 'on' : 'off'}.`);
    }
    q('.ms-toggles').addEventListener('click', (e) => { const b = e.target.closest('[data-ms-toggle]'); if (b) setToggle(b.dataset.msToggle, b.getAttribute('aria-pressed') !== 'true'); });
    q('[data-ms-grid-size]').addEventListener('change', (e) => { gridSize = num(e.target.value) || 1; if (!gridOn) setToggle('grid', true); else drawGrid(); });

    // ---------- command line ----------
    const cmdInput = q('[data-ms-cmd]');
    const promptEl = q('[data-ms-prompt]');
    const suggestEl = q('[data-ms-suggest]');
    const logEl = q('[data-ms-log]');
    let pending = null;
    let lastCommand = null;
    const history = [];
    let historyAt = -1;
    function log(text) { logEl.textContent = text; }
    function ask(label, def, apply) {
        pending = { label, def, apply };
        promptEl.textContent = `${label}${def != null ? ` <${def}>` : ''}:`;
        cmdInput.focus();
    }
    function endPrompt() { pending = null; promptEl.textContent = 'Command:'; }

    const COMMANDS = [
        ['SELECT', ['V', 'SEL'], 'Select shapes', () => setTool('select')],
        ['MOVE', ['M'], 'Move the selection', () => setTool('move')],
        ['ROTATE', ['RO'], 'Rotate the selection (handle, or type an angle)', () => { setTool('rotate'); if (editable().length) ask('ROTATE  Angle in degrees, counter-clockwise', 90, (t) => (num(t) === null ? (log('Type a number of degrees.'), false) : rotateBy(num(t)))); }],
        ['SCALE', ['SC'], 'Resize the selection (handle, or type a factor)', () => { setTool('scale'); if (editable().length) ask('SCALE  Factor', 2, (t) => (num(t) === null ? (log('Type a factor such as 2 or 0.5.'), false) : scaleBy(num(t)))); }],
        ['MIRROR', ['MI'], 'Flip the selection', () => { if (needSelection('MIRROR')) ask('MIRROR  [H]orizontal axis (flip up/down) or [V]ertical axis (flip left/right)', 'V', (t) => (/^h/i.test(t) ? mirror('h') : /^v/i.test(t) ? mirror('v') : (log('Type H or V.'), false))); }],
        ['COPY', ['CO', 'CP'], 'Copy the selection', () => duplicateSelected()],
        ['ARRAY', ['AR'], 'Rows × columns of copies', () => { if (needSelection('ARRAY')) ask('ARRAY  rows columns row-gap column-gap [angle] (metres)', '1 5 0 5', (t) => { const v = t.split(/[\s,]+/).map(num); if (v.length < 4 || v.slice(0, 4).some((x) => x === null)) { log('Example: 1 5 0 8 makes 5 copies in a row, 8 m apart.'); return false; } return arrayCopies(v[0], v[1], v[2], v[3], v[4] || 0); }); }],
        ['OFFSET', ['O'], 'Copy outward or inward by a distance', () => { if (needSelection('OFFSET')) ask('OFFSET  Distance in metres (negative = inward)', 1, (t) => (num(t) === null ? (log('Type a distance in metres.'), false) : offsetBy(num(t)))); }],
        ['SQUARE', ['SQ', 'ORTHOGONALIZE'], 'Make rough outlines true rectangles', () => squareUp()],
        ['AREA', ['P', 'PG', 'POLYGON'], 'Draw an area', () => setTool('area')],
        ['RECTANG', ['REC', 'R'], 'Draw a rectangle', () => setTool('rect')],
        ['LINE', ['L', 'PL', 'PLINE'], 'Draw a line', () => setTool('line')],
        ['POINT', ['PO', 'K'], 'Place a point', () => setTool('point')],
        ['TEXT', ['T', 'DT', 'MTEXT'], 'Add a text label', () => setTool('label')],
        ['DIST', ['DI', 'MEASURE', 'ME'], 'Measure distance, angle and area', () => setTool('measure')],
        ['ERASE', ['E', 'DEL'], 'Delete the selection (or click shapes)', () => { if (editable().length) deleteSelected(); else setTool('erase'); }],
        ['ORTHO', ['OR', 'F8'], 'Straight lines at 90° on / off', () => setToggle('ortho', !orthoOn)],
        ['SNAP', ['SN', 'OSNAP', 'OS', 'F3'], 'Snap to corners and edges on / off', () => setToggle('snap', !snapOn)],
        ['GRID', ['GR', 'F7'], 'Grid snap on / off', () => setToggle('grid', !gridOn)],
        ['BASE', ['BP'], 'Reset the base point to the centre of the selection', () => { basePoint = null; applySelection(); log('Base point: centre of the selection.'); }],
        ['SELECTALL', ['ALL'], 'Select everything on the layer', () => selectAll()],
        ['ZOOM', ['Z', 'ZE', 'EXTENTS'], 'Zoom to the fence', () => { if (fenceLatLngs) map.fitBounds(L.polygon(fenceLatLngs).getBounds(), { padding: [30, 30] }); }],
        ['UNDO', ['U'], 'Undo', () => undo()],
        ['REDO', ['RE'], 'Redo', () => redo()],
        ['PREVIEW', ['PV'], 'Preview on / off', () => setPreview(!preview)],
        ['SAVE', ['QSAVE'], 'Save', () => save()],
        ['HELP', ['?'], 'List the commands', () => { select(null); showTab('shape'); log('Commands are listed in the Shape tab.'); }],
    ];
    const findCommand = (word) => { const w = word.toUpperCase(); return COMMANDS.find(([name, aliases]) => name === w || aliases.includes(w)); };

    function execute(raw) {
        const text = raw.trim();
        if (text) { history.unshift(text); if (history.length > 50) history.pop(); }
        historyAt = -1;
        if (pending) {
            const current = pending;
            const value = text || (current.def != null ? String(current.def) : '');
            if (!value) { endPrompt(); return; }
            if (current.apply(value) !== false) endPrompt();
            return;
        }
        if (!text) {
            if (drawer && drawer.completeShape) { drawer.completeShape(); return; }
            if (tool === 'measure') { finishMeasure(); return; }
            if (lastCommand) { log(`Repeat ${lastCommand[0]}.`); lastCommand[3](); }
            return;
        }
        if (/^[@\-\d.]/.test(text)) {
            if (GEOM_TOOL[tool] && tool !== 'point' && tool !== 'label') { typedPoint(text); return; }
            if (tool === 'rotate' && num(text) !== null) { rotateBy(num(text)); return; }
            if (tool === 'scale' && num(text) !== null) { scaleBy(num(text)); return; }
            log('Numbers work while drawing, rotating or scaling.');
            return;
        }
        const command = findCommand(text);
        if (!command) { log(`Unknown command "${text.toUpperCase()}". Type ? for the list.`); return; }
        lastCommand = command;
        log(command[0]);
        command[3]();
    }

    function showSuggestions() {
        const value = cmdInput.value.trim().toUpperCase();
        if (pending || !value || /^[@\-\d.]/.test(value)) { suggestEl.hidden = true; return; }
        const matches = COMMANDS.filter(([name, aliases]) => name.startsWith(value) || aliases.some((a) => a.startsWith(value))).slice(0, 7);
        suggestEl.hidden = !matches.length;
        suggestEl.innerHTML = matches.map(([name, aliases, help], i) => `<li><button type="button" data-ms-suggestion="${name}" class="${i === 0 ? 'is-first' : ''}"><strong>${name}</strong>${aliases.length ? `<em>${aliases.filter((a) => !a.startsWith('F')).join(', ')}</em>` : ''}<span>${esc(help)}</span></button></li>`).join('');
    }
    suggestEl.addEventListener('mousedown', (e) => {
        const b = e.target.closest('[data-ms-suggestion]');
        if (!b) return;
        e.preventDefault();
        cmdInput.value = '';
        suggestEl.hidden = true;
        execute(b.dataset.msSuggestion);
    });
    cmdInput.addEventListener('input', showSuggestions);
    cmdInput.addEventListener('blur', () => setTimeout(() => { suggestEl.hidden = true; }, 120));
    cmdInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || (e.key === ' ' && !pending)) {
            e.preventDefault();
            const value = cmdInput.value;
            cmdInput.value = '';
            suggestEl.hidden = true;
            execute(value);
            return;
        }
        if (e.key === 'Escape') {
            e.preventDefault();
            if (cmdInput.value) { cmdInput.value = ''; suggestEl.hidden = true; return; }
            escape();
            cmdInput.blur();
            return;
        }
        if (e.key === 'Tab') {
            const first = suggestEl.querySelector('.is-first');
            if (first && !suggestEl.hidden) { e.preventDefault(); cmdInput.value = first.dataset.msSuggestion; showSuggestions(); }
            return;
        }
        if (e.key === 'ArrowUp' || e.key === 'ArrowDown') {
            if (!history.length) return;
            e.preventDefault();
            historyAt = Math.max(-1, Math.min(history.length - 1, historyAt + (e.key === 'ArrowUp' ? 1 : -1)));
            cmdInput.value = historyAt >= 0 ? history[historyAt] : '';
        }
    });

    function escape() {
        if (pending) { endPrompt(); log('Cancelled.'); return; }
        if (tool === 'measure' && measurePts.length) { clearMeasure(); return; }
        if (GEOM_TOOL[tool] || tool === 'measure' || tool === 'erase') { setTool('select'); return; }
        select(null);
    }

    // ---------- panels ----------
    function showTab(name) {
        qa('[data-ms-tab]').forEach((t) => t.setAttribute('aria-selected', String(t.dataset.msTab === name)));
        qa('[data-ms-pane]').forEach((p) => { p.hidden = p.dataset.msPane !== name; });
    }
    root.querySelector('.ms-tabs').addEventListener('click', (e) => { const tab = e.target.closest('[data-ms-tab]'); if (tab) showTab(tab.dataset.msTab); });

    const ICON = {
        eye: '<svg viewBox="0 0 24 24"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>',
        eyeOff: '<svg viewBox="0 0 24 24"><path d="M3 3l18 18M10.6 5.1A10 10 0 0 1 12 5c6.4 0 10 7 10 7a17 17 0 0 1-3.2 4M6.6 6.6C3.8 8.4 2 12 2 12s3.6 7 10 7c1.6 0 3-.4 4.3-1"/></svg>',
        lock: '<svg viewBox="0 0 24 24"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>',
        unlock: '<svg viewBox="0 0 24 24"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 7.5-2"/></svg>',
        outdoor: '<svg viewBox="0 0 24 24"><path d="M3 20h18M6 20V9l6-5 6 5v11M10 20v-5h4v5"/></svg>',
        interior: '<svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="1.5"/><path d="M3 12h8v9M11 3v5M15 12h6"/></svg>',
    };

    function renderPanels() { renderLayers(); renderShape(); renderStart(); updateHint(); }

    function renderLayers() {
        const pane = q('[data-ms-pane="layers"]');
        const active = activeLayer();
        const rows = doc.layers.slice().reverse().map((layer) => {
            const meta = layer.kind === 'interior' ? `${esc(layer.building || 'Building')} · Floor ${floorName(layer.floor)}` : 'Outdoor';
            return `<li class="ms-layer${layer.id === activeId ? ' is-active' : ''}${layer.visible === false ? ' is-hidden' : ''}" data-ms-layer="${esc(layer.id)}">
                <button type="button" class="ms-mini" data-ms-layer-eye title="${layer.visible === false ? 'Show' : 'Hide'}" aria-label="${layer.visible === false ? 'Show' : 'Hide'} ${esc(layer.name)}">${layer.visible === false ? ICON.eyeOff : ICON.eye}</button>
                <button type="button" class="ms-layer-main" data-ms-layer-pick><span class="ms-layer-kind">${ICON[layer.kind]}</span><span class="ms-layer-text"><strong>${esc(layer.name)}</strong><small>${meta} · zoom ${layer.minZoom}–${layer.maxZoom} · ${layer.features.length} shape${layer.features.length === 1 ? '' : 's'}</small></span></button>
                <button type="button" class="ms-mini" data-ms-layer-lock title="${layer.locked ? 'Unlock' : 'Lock'}" aria-label="${layer.locked ? 'Unlock' : 'Lock'} ${esc(layer.name)}" aria-pressed="${!!layer.locked}">${layer.locked ? ICON.lock : ICON.unlock}</button>
            </li>`;
        }).join('');
        const settings = active ? `
            <div class="ms-form" data-ms-layer-form>
                <h4>Layer settings</h4>
                <label>Name<input type="text" maxlength="60" value="${esc(active.name)}" data-ms-lf="name"></label>
                <div class="ms-row">
                    <label>Kind<select data-ms-lf="kind"><option value="outdoor"${active.kind === 'outdoor' ? ' selected' : ''}>Outdoor</option><option value="interior"${active.kind === 'interior' ? ' selected' : ''}>Indoor floor</option></select></label>
                    ${active.kind === 'interior' ? `<label>Floor<input type="number" min="-5" max="60" step="1" value="${active.floor}" data-ms-lf="floor"></label>` : ''}
                </div>
                ${active.kind === 'interior' ? `<label>Building<input type="text" maxlength="60" value="${esc(active.building)}" placeholder="e.g. Main Building" data-ms-lf="building" list="ms-building-names"></label>` : ''}
                <div class="ms-row">
                    <label>Show from zoom<input type="number" min="${cfg.zoom.min}" max="${cfg.zoom.max}" step="1" value="${active.minZoom}" data-ms-lf="minZoom"></label>
                    <label>to zoom<input type="number" min="${cfg.zoom.min}" max="${cfg.zoom.max}" step="1" value="${active.maxZoom}" data-ms-lf="maxZoom"></label>
                </div>
                <button type="button" class="ms-link" data-ms-layer-zoomhere>Start at the current zoom (${Math.floor(map.getZoom())})</button>
                <label>Strength <output>${Math.round(active.opacity * 100)}%</output><input type="range" min="0.1" max="1" step="0.05" value="${active.opacity}" data-ms-lf="opacity"></label>
                <div class="ms-buttons">
                    <button type="button" class="ms-btn" data-ms-layer-up title="Draw above the layer over it">Up</button>
                    <button type="button" class="ms-btn" data-ms-layer-down title="Draw under the layer below it">Down</button>
                    <button type="button" class="ms-btn" data-ms-layer-copy title="${active.kind === 'interior' ? 'Copy this floor to the next floor up (walls and rooms)' : 'Copy this layer'}">${active.kind === 'interior' ? 'Copy to next floor' : 'Duplicate'}</button>
                    <button type="button" class="ms-btn is-danger" data-ms-layer-delete>Delete</button>
                </div>
            </div>` : '';
        const buildingNames = [...new Set([...cfg.buildings.map((b) => b.name), ...doc.layers.flatMap((l) => l.features.filter((f) => f.type === 'building' && f.name).map((f) => f.name))])];
        pane.innerHTML = `
            <div class="ms-pane-head"><h4>Layers</h4><div class="ms-buttons">
                <button type="button" class="ms-btn" data-ms-add="outdoor" title="A new outdoor layer">${ICON.outdoor}<span>Outdoor</span></button>
                <button type="button" class="ms-btn" data-ms-add="interior" title="A new indoor floor (shows when zoomed in)">${ICON.interior}<span>Floor</span></button>
            </div></div>
            <p class="ms-note">Top of the list is drawn on top. Indoor floors show only when zoomed in past their start zoom, one floor at a time.</p>
            <ul class="ms-layers">${rows || '<li class="ms-empty">No layers yet.</li>'}</ul>
            ${settings}
            <datalist id="ms-building-names">${buildingNames.map((n) => `<option value="${esc(n)}">`).join('')}</datalist>`;
    }

    const layersPane = q('[data-ms-pane="layers"]');
    layersPane.addEventListener('click', (e) => {
        const add = e.target.closest('[data-ms-add]');
        if (add) { addLayer(add.dataset.msAdd); return; }
        const row = e.target.closest('[data-ms-layer]');
        const active = activeLayer();
        if (row) {
            const layer = doc.layers.find((l) => l.id === row.dataset.msLayer);
            if (!layer) return;
            if (e.target.closest('[data-ms-layer-eye]')) { change(() => { layer.visible = layer.visible === false; }); return; }
            if (e.target.closest('[data-ms-layer-lock]')) { change(() => { layer.locked = !layer.locked; }); return; }
            if (e.target.closest('[data-ms-layer-pick]')) {
                activeId = layer.id;
                selection = [];
                if (layer.kind === 'interior') floor = layer.floor;
                render();
                renderPanels();
                if (GEOM_TOOL[tool]) setTool(tool);
            }
            return;
        }
        if (!active) return;
        const i = doc.layers.indexOf(active);
        if (e.target.closest('[data-ms-layer-up]') && i < doc.layers.length - 1) change(() => { doc.layers.splice(i, 1); doc.layers.splice(i + 1, 0, active); });
        if (e.target.closest('[data-ms-layer-down]') && i > 0) change(() => { doc.layers.splice(i, 1); doc.layers.splice(i - 1, 0, active); });
        if (e.target.closest('[data-ms-layer-zoomhere]')) change(() => { active.minZoom = Math.max(cfg.zoom.min, Math.floor(map.getZoom())); active.maxZoom = Math.max(active.maxZoom, active.minZoom); });
        if (e.target.closest('[data-ms-layer-copy]')) {
            const copy = clone(active);
            copy.id = uid('l');
            copy.features.forEach((f) => { f.id = uid('f'); });
            if (copy.kind === 'interior') { copy.floor = Math.min(60, active.floor + 1); copy.name = `${active.building || 'Building'} · Floor ${floorName(copy.floor)}`; } else copy.name = `${active.name} copy`;
            change(() => { doc.layers.splice(i + 1, 0, copy); activeId = copy.id; if (copy.kind === 'interior') floor = copy.floor; });
            toast(`Made "${copy.name}".`);
        }
        if (e.target.closest('[data-ms-layer-delete]')) {
            if (active.features.length && !confirm(`Delete "${active.name}" and its ${active.features.length} shape(s)? You can undo this.`)) return;
            change(() => { doc.layers.splice(i, 1); activeId = doc.layers.length ? doc.layers[Math.max(0, i - 1)].id : null; selection = []; });
        }
    });
    layersPane.addEventListener('change', (e) => {
        const field = e.target.dataset.msLf;
        const active = activeLayer();
        if (!field || !active) return;
        const value = e.target.value;
        change(() => {
            if (field === 'name') active.name = value.trim().slice(0, 60) || 'Layer';
            if (field === 'building') active.building = value.trim().slice(0, 60);
            if (field === 'kind') {
                active.kind = value;
                if (value === 'interior') { active.floor = active.floor || 1; active.minZoom = Math.max(active.minZoom, 19); floor = active.floor; } else { active.floor = 0; active.building = ''; }
            }
            if (field === 'floor') { active.floor = Math.max(-5, Math.min(60, parseInt(value, 10) || 0)); floor = active.floor; }
            if (field === 'minZoom') { active.minZoom = Math.max(cfg.zoom.min, Math.min(cfg.zoom.max, parseInt(value, 10) || cfg.zoom.min)); active.maxZoom = Math.max(active.maxZoom, active.minZoom); }
            if (field === 'maxZoom') { active.maxZoom = Math.max(active.minZoom, Math.min(cfg.zoom.max, parseInt(value, 10) || cfg.zoom.max)); }
            if (field === 'opacity') active.opacity = Math.max(0.1, Math.min(1, parseFloat(value) || 1));
        });
    });
    layersPane.addEventListener('input', (e) => {
        if (e.target.dataset.msLf === 'opacity') { const out = e.target.closest('label').querySelector('output'); if (out) out.textContent = `${Math.round(e.target.value * 100)}%`; }
    });

    function addLayer(kind) {
        const floors = interiorFloors();
        const building = (activeLayer() && activeLayer().kind === 'interior' && activeLayer().building) || (cfg.buildings[0] && cfg.buildings[0].name) || '';
        const layer = kind === 'interior'
            ? { id: uid('l'), name: `${building || 'Building'} · Floor ${floorName(floors.length ? Math.max(...floors) + 1 : 1)}`, kind, building, floor: floors.length ? Math.max(...floors) + 1 : 1, minZoom: 19, maxZoom: cfg.zoom.max, visible: true, locked: false, opacity: 1, features: [] }
            : { id: uid('l'), name: 'Outdoor layer', kind, building: '', floor: 0, minZoom: 15, maxZoom: cfg.zoom.max, visible: true, locked: false, opacity: 1, features: [] };
        change(() => { doc.layers.push(layer); activeId = layer.id; selection = []; if (kind === 'interior') floor = layer.floor; });
        if (kind === 'interior' && map.getZoom() < layer.minZoom) toast(`Indoor floors show from zoom ${layer.minZoom}. While this layer is picked it always shows, so you can draw at any zoom.`);
    }

    function measureFeature(feature) {
        const g = feature.geometry;
        if (g.type === 'Point') return '';
        const pts = coordsOf(g).map(xy);
        let length = 0;
        for (let i = 1; i < pts.length; i++) length += dist(pts[i - 1], pts[i]);
        if (g.type === 'LineString') return `Length ${fmtLength(length)} · ${pts.length} points`;
        return `Area ${fmtArea(Math.abs(signedArea(pts.slice(0, -1))))} · perimeter ${fmtLength(length)} · ${pts.length - 1} corners`;
    }

    function transformPanel(list) {
        const hasPaths = list.some(({ feature }) => feature.geometry.type !== 'Point');
        const hasAreas = list.some(({ feature }) => feature.geometry.type === 'Polygon');
        return `
            <details class="ms-xform" open>
                <summary>Transform <small>${basePoint ? 'around the base point' : 'around the centre'}</small></summary>
                <div class="ms-xrow"><label>Rotate<input type="number" step="any" value="90" data-ms-x="angle"><i>°</i></label><button type="button" class="ms-btn" data-ms-xdo="rotate">Rotate</button><button type="button" class="ms-btn" data-ms-xdo="rot-left" title="90° counter-clockwise">⟲ 90</button><button type="button" class="ms-btn" data-ms-xdo="rot-right" title="90° clockwise">⟳ 90</button></div>
                <div class="ms-xrow"><label>Scale<input type="number" step="any" min="0.01" value="2" data-ms-x="factor"><i>×</i></label><button type="button" class="ms-btn" data-ms-xdo="scale">Scale</button></div>
                <div class="ms-xrow"><span class="ms-xlabel">Mirror</span><button type="button" class="ms-btn" data-ms-xdo="mirror-v" title="Flip left ↔ right">↔ Flip</button><button type="button" class="ms-btn" data-ms-xdo="mirror-h" title="Flip top ↕ bottom">↕ Flip</button></div>
                ${hasPaths ? '<div class="ms-xrow"><label>Offset<input type="number" step="any" value="1" data-ms-x="offset"><i>m</i></label><button type="button" class="ms-btn" data-ms-xdo="offset" title="A copy moved outward (negative: inward), e.g. wall thickness or a sidewalk">Offset copy</button></div>' : ''}
                ${hasAreas ? '<div class="ms-xrow"><span class="ms-xlabel">Shape</span><button type="button" class="ms-btn" data-ms-xdo="square" title="Make rough outlines true rectangles">Square up</button></div>' : ''}
                <div class="ms-xarray">
                    <span class="ms-xlabel">Array</span>
                    <label>Rows<input type="number" min="1" max="50" value="1" data-ms-x="rows"></label>
                    <label>Cols<input type="number" min="1" max="50" value="4" data-ms-x="cols"></label>
                    <label>Row gap<input type="number" step="any" value="0" data-ms-x="rowGap"></label>
                    <label>Col gap<input type="number" step="any" value="5" data-ms-x="colGap"></label>
                    <label>Angle<input type="number" step="any" value="0" data-ms-x="arrayAngle"></label>
                    <button type="button" class="ms-btn" data-ms-xdo="array">Make copies</button>
                </div>
                ${basePoint ? '<button type="button" class="ms-link" data-ms-xdo="base-reset">Turn around the centre again</button>' : '<p class="ms-note">Tip: in Rotate or Scale, drag the cross to set a base point (it snaps to corners).</p>'}
            </details>`;
    }

    function renderShape() {
        const pane = q('[data-ms-pane="shape"]');
        const list = selected();
        if (!list.length) {
            pane.innerHTML = `<div class="ms-empty-state"><strong>No shape selected</strong><span>Click a shape, Shift+click or Shift+drag a box for several. Then transform them here or with commands.</span></div>
                <h4>Commands</h4>
                <dl class="ms-keys">${COMMANDS.filter(([n]) => n !== 'HELP').map(([name, aliases, help]) => `<dt>${name}${aliases.length ? ` <em>${aliases.filter((a) => !a.startsWith('F') && a.length <= 3).join(' ')}</em>` : ''}</dt><dd>${esc(help)}</dd>`).join('')}</dl>
                <h4>Typing while drawing</h4>
                <dl class="ms-keys"><dt>@12&lt;90</dt><dd>Next point 12 m away at 90° (north)</dd><dt>@5,3</dt><dd>5 m east, 3 m north</dd><dt>8</dt><dd>8 m toward the pointer</dd><dt>20,10</dt><dd>Rectangle tool: 20 × 10 m at the pointer</dd></dl>
                <h4>Keys</h4>
                <dl class="ms-keys"><dt>F3 F8 F7</dt><dd>Snap, Ortho, Grid</dd><dt>Enter / Space</dt><dd>Run, finish, or repeat the last command</dd><dt>Esc</dt><dd>Cancel</dd><dt>Delete</dt><dd>Erase the selection</dd><dt>Ctrl+C / V / D / A</dt><dd>Copy, paste, duplicate, select all</dd><dt>Arrows</dt><dd>Nudge (Shift = 10×)</dd><dt>Ctrl+Z / Y / S</dt><dd>Undo, redo, save</dd></dl>`;
            return;
        }
        if (list.length > 1) {
            const locked = list.length - editable().length;
            pane.innerHTML = `
                <div class="ms-form">
                    <h4>${list.length} shapes selected${locked ? ` <small>· ${locked} on locked layers</small>` : ''}</h4>
                    <p class="ms-measure">${esc(selectionSummary(list))}</p>
                    <div class="ms-buttons">
                        <button type="button" class="ms-btn" data-ms-shape-copy title="Ctrl+D">Duplicate</button>
                        <button type="button" class="ms-btn" data-ms-shape-clear>Deselect</button>
                        <button type="button" class="ms-btn is-danger" data-ms-shape-delete>Delete</button>
                    </div>
                </div>
                ${transformPanel(list)}`;
            return;
        }
        const { feature, layer } = list[0];
        const type = types[feature.type];
        const options = typesFor(type.geom, layer.kind).map(([key, t]) => `<option value="${key}"${key === feature.type ? ' selected' : ''}>${esc(t.label)}</option>`).join('');
        const style = feature.style || {};
        const colorField = (key, label, fallback) => `<label class="ms-color">${label}<input type="color" value="${style[key] || fallback || '#999999'}" data-ms-sf="${key}"></label>`;
        const point = feature.geometry.type === 'Point' ? feature.geometry.coordinates : null;
        pane.innerHTML = `
            <div class="ms-form">
                <h4>${esc(type.label)} <small>on ${esc(layer.name)}${layer.locked ? ' · locked' : ''}</small></h4>
                <label>Type<select data-ms-sf="type"${layer.locked ? ' disabled' : ''}>${options}</select></label>
                <label>${feature.type === 'label' ? 'Text' : 'Name'}<input type="text" maxlength="80" value="${esc(feature.name)}" placeholder="${type.geom === 'area' ? 'Shown on the map, e.g. Room 101' : 'Optional'}" data-ms-field="name" data-ms-sf="name"${layer.locked ? ' disabled' : ''}></label>
                <div class="ms-row">
                    ${type.geom !== 'line' ? colorField('fill', type.geom === 'point' ? 'Colour' : 'Fill', type.fill) : ''}
                    ${type.geom !== 'point' ? colorField('stroke', 'Outline', type.stroke) : ''}
                </div>
                <label>Strength <output>${Math.round((style.opacity != null ? style.opacity : 1) * 100)}%</output><input type="range" min="0.05" max="1" step="0.05" value="${style.opacity != null ? style.opacity : 1}" data-ms-sf="opacity"></label>
                ${feature.style ? '<button type="button" class="ms-link" data-ms-shape-reset>Use the type’s colours</button>' : ''}
                ${point ? `<div class="ms-row"><label>Latitude<input type="number" step="any" value="${point[1]}" data-ms-sf="lat"></label><label>Longitude<input type="number" step="any" value="${point[0]}" data-ms-sf="lng"></label></div>` : `<p class="ms-measure">${esc(measureFeature(feature))}</p>`}
                <label>Layer<select data-ms-sf="layer">${doc.layers.map((l) => `<option value="${esc(l.id)}"${l.id === layer.id ? ' selected' : ''}>${esc(l.name)}</option>`).join('')}</select></label>
                <div class="ms-buttons">
                    <button type="button" class="ms-btn" data-ms-shape-copy title="Ctrl+D">Duplicate</button>
                    <button type="button" class="ms-btn" data-ms-shape-front title="Draw above other shapes of the same type">To front</button>
                    <button type="button" class="ms-btn" data-ms-shape-back>To back</button>
                    <button type="button" class="ms-btn is-danger" data-ms-shape-delete title="Delete">Delete</button>
                </div>
            </div>
            ${transformPanel(list)}`;
    }
    function selectionSummary(list) {
        let area = 0; let length = 0;
        list.forEach(({ feature }) => {
            const g = feature.geometry;
            if (g.type === 'Polygon') area += Math.abs(signedArea(openRing(g)));
            if (g.type === 'LineString') { const pts = g.coordinates.map(xy); for (let i = 1; i < pts.length; i++) length += dist(pts[i - 1], pts[i]); }
        });
        const b = boundsXY(list);
        return `${area ? `Areas ${fmtArea(area)} · ` : ''}${length ? `Lines ${fmtLength(length)} · ` : ''}Spans ${fmtLength(b[2] - b[0])} × ${fmtLength(b[3] - b[1])}`;
    }

    const shapePane = q('[data-ms-pane="shape"]');
    shapePane.addEventListener('change', (e) => {
        const key = e.target.dataset.msSf;
        const found = selection.length === 1 && findFeature(selection[0]);
        if (!key || !found) return;
        const { feature, layer } = found;
        const value = e.target.value;
        if (key === 'layer') {
            const target = doc.layers.find((l) => l.id === value);
            if (!target || target === layer) return;
            const geom = types[feature.type].geom;
            change(() => {
                layer.features = layer.features.filter((f) => f.id !== feature.id);
                if (types[feature.type].kind !== 'any' && types[feature.type].kind !== target.kind) feature.type = currentType(geom, target.kind);
                target.features.push(feature);
                activeId = target.id;
            });
            return;
        }
        if (layer.locked) { toast(`"${layer.name}" is locked.`); renderShape(); return; }
        change(() => {
            if (key === 'type') { feature.type = value; if (lastType[layer.kind]) lastType[layer.kind][types[value].geom] = value; }
            if (key === 'name') feature.name = value.trim().slice(0, 80);
            if (key === 'fill' || key === 'stroke') feature.style = { ...(feature.style || {}), [key]: value };
            if (key === 'opacity') feature.style = { ...(feature.style || {}), opacity: Math.max(0.05, Math.min(1, parseFloat(value) || 1)) };
            if ((key === 'lat' || key === 'lng') && num(value) !== null) feature.geometry.coordinates[key === 'lat' ? 1 : 0] = round(num(value));
        }, { keepPanels: key !== 'type' });
    });
    shapePane.addEventListener('input', (e) => {
        if (e.target.dataset.msSf === 'opacity') { const out = e.target.closest('label').querySelector('output'); if (out) out.textContent = `${Math.round(e.target.value * 100)}%`; }
    });
    shapePane.addEventListener('click', (e) => {
        const x = (name) => num((shapePane.querySelector(`[data-ms-x="${name}"]`) || {}).value);
        const action = e.target.closest('[data-ms-xdo]');
        if (action) {
            const what = action.dataset.msXdo;
            if (what === 'rotate' && x('angle') !== null) rotateBy(x('angle'));
            if (what === 'rot-left') rotateBy(90);
            if (what === 'rot-right') rotateBy(-90);
            if (what === 'scale' && x('factor') !== null) scaleBy(x('factor'));
            if (what === 'mirror-v') mirror('v');
            if (what === 'mirror-h') mirror('h');
            if (what === 'offset' && x('offset') !== null) offsetBy(x('offset'));
            if (what === 'square') squareUp();
            if (what === 'array') arrayCopies(x('rows') || 1, x('cols') || 1, x('rowGap') || 0, x('colGap') || 0, x('arrayAngle') || 0);
            if (what === 'base-reset') { basePoint = null; applySelection(); renderShape(); }
            return;
        }
        if (e.target.closest('[data-ms-shape-delete]')) { deleteSelected(); return; }
        if (e.target.closest('[data-ms-shape-copy]')) { duplicateSelected(); return; }
        if (e.target.closest('[data-ms-shape-clear]')) { select(null); return; }
        const found = selection.length === 1 && findFeature(selection[0]);
        if (!found) return;
        const { feature, layer } = found;
        if (e.target.closest('[data-ms-shape-reset]')) change(() => { delete feature.style; });
        if (e.target.closest('[data-ms-shape-front]')) change(() => { layer.features = layer.features.filter((f) => f !== feature).concat(feature); }, { keepPanels: true });
        if (e.target.closest('[data-ms-shape-back]')) change(() => { layer.features = [feature].concat(layer.features.filter((f) => f !== feature)); }, { keepPanels: true });
    });

    // ---------- "Start from": fence, Occupancy buildings, OpenStreetMap ----------
    function renderStart() {
        const pane = q('[data-ms-pane="start"]');
        const osmBuildings = cfg.osm.filter((f) => f && f.geometry && f.geometry.type === 'Polygon' && f.properties && f.properties.building).length;
        const osmWays = cfg.osm.filter((f) => f && f.geometry && f.geometry.type === 'LineString' && f.properties && f.properties.highway).length;
        pane.innerHTML = `
            <p class="ms-note">Quick starts, added to the layer you picked (<strong>${esc(activeLayer() ? activeLayer().name : 'none')}</strong>). Everything can be edited or undone afterwards.</p>
            <div class="ms-start">
                <button type="button" class="ms-start-item" data-ms-start="fence"${cfg.fence ? '' : ' disabled'}><strong>Campus ground from the fence</strong><span>${cfg.fence ? 'One area that follows the fence exactly.' : 'No fence yet. Draw it in Map Manager first.'}</span></button>
                <button type="button" class="ms-start-item" data-ms-start="occupancy"${cfg.buildings.length ? '' : ' disabled'}><strong>Buildings from Occupancy</strong><span>${cfg.buildings.length ? `${cfg.buildings.length} building outline(s), with their names.` : 'No buildings set up in Occupancy yet.'}</span></button>
                <button type="button" class="ms-start-item" data-ms-start="osm"${osmBuildings + osmWays ? '' : ' disabled'}><strong>Trace from OpenStreetMap</strong><span>${osmBuildings + osmWays ? `${osmBuildings} building(s) and ${osmWays} road(s) / path(s) saved in Map Manager.` : 'Load map details in Map Manager first.'}</span></button>
                <button type="button" class="ms-start-item" data-ms-start="floor"><strong>Indoor floor from a building</strong><span>Select a building shape first: makes an indoor floor with its outline as walls.</span></button>
            </div>`;
    }
    q('[data-ms-pane="start"]').addEventListener('click', (e) => {
        const button = e.target.closest('[data-ms-start]');
        if (!button) return;
        const what = button.dataset.msStart;
        const target = activeLayer();
        const ring = (coords) => { const r = coords.map(([lng, lat]) => [round(lng), round(lat)]); if (r.length && (r[0][0] !== r[r.length - 1][0] || r[0][1] !== r[r.length - 1][1])) r.push(r[0].slice()); return r; };
        if (what === 'floor') {
            const found = primary();
            if (!found || found.feature.geometry.type !== 'Polygon') { toast('Select a building (or any area) first.'); return; }
            const name = found.feature.name || 'Building';
            const layer = { id: uid('l'), name: `${name} · Floor 1`, kind: 'interior', building: name, floor: 1, minZoom: 19, maxZoom: cfg.zoom.max, visible: true, locked: false, opacity: 1,
                features: [{ id: uid('f'), type: 'hallway', name: '', geometry: clone(found.feature.geometry) }, { id: uid('f'), type: 'wall', name: '', geometry: { type: 'LineString', coordinates: found.feature.geometry.coordinates[0].slice() } }] };
            change(() => { doc.layers.push(layer); activeId = layer.id; selection = []; floor = 1; });
            map.fitBounds(L.polygon(found.feature.geometry.coordinates[0].map(([lng, lat]) => [lat, lng])).getBounds(), { padding: [60, 60], maxZoom: 21 });
            toast(`Made "${layer.name}". Draw rooms inside it.`);
            return;
        }
        if (!target) { toast('Add a layer first.'); return; }
        if (target.locked) { toast(`"${target.name}" is locked.`); return; }
        const added = [];
        if (what === 'fence' && cfg.fence) added.push({ id: uid('f'), type: target.kind === 'outdoor' ? 'ground' : 'area', name: '', geometry: { type: 'Polygon', coordinates: [ring(cfg.fence)] } });
        if (what === 'occupancy') cfg.buildings.forEach((b) => { if (b.polygon && b.polygon.coordinates) added.push({ id: uid('f'), type: target.kind === 'outdoor' ? 'building' : 'room', name: b.name, geometry: { type: 'Polygon', coordinates: [ring(b.polygon.coordinates[0])] } }); });
        if (what === 'osm') {
            cfg.osm.forEach((f) => {
                if (!f || !f.geometry || !f.properties) return;
                if (f.geometry.type === 'Polygon' && f.properties.building) added.push({ id: uid('f'), type: target.kind === 'outdoor' ? 'building' : 'room', name: String(f.properties.name || '').slice(0, 80), geometry: { type: 'Polygon', coordinates: [ring(f.geometry.coordinates[0])] } });
                if (f.geometry.type === 'LineString' && f.properties.highway && target.kind === 'outdoor') {
                    const path = ['footway', 'path', 'pedestrian', 'steps', 'corridor'].includes(f.properties.highway);
                    added.push({ id: uid('f'), type: path ? 'walkway' : 'road', name: String(f.properties.name || '').slice(0, 80), geometry: { type: 'LineString', coordinates: f.geometry.coordinates.map(([lng, lat]) => [round(lng), round(lat)]) } });
                }
            });
        }
        if (!added.length) { toast('Nothing to add.'); return; }
        change(() => { target.features.push(...added); });
        toast(`Added ${added.length} shape(s) to "${target.name}".`);
    });

    // ---------- preview ----------
    let previewView = null;
    function setPreview(on) {
        preview = on;
        root.classList.toggle('is-preview', on);
        q('[data-ms-preview]').setAttribute('aria-pressed', String(on));
        if (on) {
            cancelDrawer();
            clearMeasure();
            tool = 'select';
            qa('[data-ms-tool]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.msTool === 'select')));
            selection = [];
            stopEditing();
            drawn.clearLayers();
            index.clear();
            previewView = CM.render(map, clone(doc), types, { floorControl: true, floorPosition: 'topleft' });
            q('[data-ms-floorbar]').hidden = true;
        } else {
            if (previewView) { previewView.remove(); previewView = null; }
            render();
        }
        drawGrid();
        renderShape();
        updateHint();
    }
    q('[data-ms-preview]').addEventListener('click', () => setPreview(!preview));

    // ---------- import / export ----------
    q('[data-ms-export]').addEventListener('click', () => {
        const features = doc.layers.flatMap((layer) => layer.features.map((f) => ({
            type: 'Feature',
            geometry: f.geometry,
            properties: { id: f.id, type: f.type, name: f.name, style: f.style || null, layer: layer.name, layerId: layer.id, kind: layer.kind, building: layer.building, floor: layer.floor, minZoom: layer.minZoom, maxZoom: layer.maxZoom },
        })));
        const out = { type: 'FeatureCollection', mapStudio: doc, features };
        const blob = new Blob([JSON.stringify(out)], { type: 'application/geo+json' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = `campus-map-${new Date().toISOString().slice(0, 10)}.geojson`;
        document.body.appendChild(a);
        a.click();
        setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 500);
    });
    q('[data-ms-import]').addEventListener('change', async (e) => {
        const file = e.target.files && e.target.files[0];
        e.target.value = '';
        if (!file) return;
        if (file.size > 8 * 1024 * 1024) { toast('That file is too large (over 8 MB).'); return; }
        let data;
        try { data = JSON.parse(await file.text()); } catch (_) { toast('That file is not valid JSON / GeoJSON.'); return; }
        if (data && data.mapStudio && Array.isArray(data.mapStudio.layers)) {
            if (!confirm('This is a Map Studio export. Replace the whole map with it? You can undo this.')) return;
            change(() => { doc = clone(data.mapStudio); activeId = doc.layers.length ? doc.layers[doc.layers.length - 1].id : null; selection = []; });
            toast('Map imported. Save to keep it.');
            return;
        }
        const target = activeLayer();
        if (!target || target.locked) { toast('Pick an unlocked layer to import into.'); return; }
        const list = data && data.type === 'FeatureCollection' ? data.features : data && data.type === 'Feature' ? [data] : [];
        const added = [];
        const pickType = (props, geom) => { const t = props && types[props.type]; return t && t.geom === geom && (t.kind === 'any' || t.kind === target.kind) ? props.type : currentType(geom, target.kind); };
        (list || []).forEach((f) => {
            if (!f || !f.geometry) return;
            const props = f.properties || {};
            const name = String(props.name || '').slice(0, 80);
            const g = f.geometry;
            const polys = g.type === 'Polygon' ? [g.coordinates] : g.type === 'MultiPolygon' ? g.coordinates : [];
            polys.forEach((p) => { if (p && p[0] && p[0].length >= 4) added.push({ id: uid('f'), type: pickType(props, 'area'), name, geometry: { type: 'Polygon', coordinates: [p[0].map(([lng, lat]) => [round(lng), round(lat)])] } }); });
            const lines = g.type === 'LineString' ? [g.coordinates] : g.type === 'MultiLineString' ? g.coordinates : [];
            lines.forEach((l) => { if (l && l.length >= 2) added.push({ id: uid('f'), type: pickType(props, 'line'), name, geometry: { type: 'LineString', coordinates: l.map(([lng, lat]) => [round(lng), round(lat)]) } }); });
            if (g.type === 'Point') added.push({ id: uid('f'), type: pickType(props, 'point'), name, geometry: { type: 'Point', coordinates: [round(g.coordinates[0]), round(g.coordinates[1])] } });
        });
        if (!added.length) { toast('No points, lines or areas found in that file.'); return; }
        if (added.length > 3000) { toast('That file has too many shapes (over 3,000).'); return; }
        change(() => { target.features.push(...added); });
        toast(`Imported ${added.length} shape(s) into "${target.name}". Save to keep them.`);
    });

    // ---------- save ----------
    let saving = false;
    async function save() {
        if (saving) return;
        if (!dirty) { toast('Nothing new to save.'); return; }
        saving = true;
        const button = q('[data-ms-save]');
        button.disabled = true;
        q('[data-ms-status]').textContent = 'Saving…';
        try {
            const body = new FormData();
            body.set('_csrf', cfg.csrf);
            body.set('action', 'save_map');
            body.set('version', String(version));
            body.set('doc', JSON.stringify(doc));
            const response = await fetch('secret.php', { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } });
            let result = null;
            try { result = await response.json(); } catch (_) {
                throw new Error(response.status === 419 ? 'The page expired. Export your map, reload, then import it.' : response.redirected ? 'Your session ended. Export your map, sign in again, then import it.' : 'The server could not save the map.');
            }
            if (!response.ok || !result.ok) throw new Error(result.message || 'The map could not be saved.');
            version = result.version;
            setDirty(false);
            q('[data-ms-status]').textContent = `Saved ${result.savedAt}`;
            toast('Map saved.');
            log('Saved.');
        } catch (error) {
            q('[data-ms-status]').textContent = 'Not saved';
            toast(error.message);
        } finally {
            saving = false;
            button.disabled = false;
        }
    }
    q('[data-ms-save]').addEventListener('click', save);

    // ---------- toolbar, background, keys ----------
    q('.ms-tools').addEventListener('click', (e) => {
        const button = e.target.closest('button');
        if (!button) return;
        if (button.dataset.msTool) {
            // Rotate and Scale go through their commands, so they also ask for a typed angle / factor.
            if (button.dataset.msTool === 'rotate' || button.dataset.msTool === 'scale') execute(button.dataset.msTool.toUpperCase());
            else setTool(button.dataset.msTool);
            return;
        }
        if (button.hasAttribute('data-ms-fill-fence')) q('[data-ms-start="fence"]').click();
        if (button.hasAttribute('data-ms-fit') && fenceLatLngs) map.fitBounds(L.polygon(fenceLatLngs).getBounds(), { padding: [30, 30] });
    });
    q('[data-ms-undo]').addEventListener('click', undo);
    q('[data-ms-redo]').addEventListener('click', redo);
    q('.ms-base').addEventListener('click', (e) => { const b = e.target.closest('[data-ms-base]'); if (b) setBase(b.dataset.msBase); });
    q('[data-ms-base-fade]').addEventListener('input', (e) => { baseFade = parseFloat(e.target.value); if (bases[base]) bases[base].setOpacity(baseFade); });
    q('[data-ms-mask]').addEventListener('change', (e) => { if (mask) { if (e.target.checked) mask.addTo(map); else mask.remove(); } });

    window.addEventListener('keyup', (e) => { if (e.key === 'Shift') shiftDown = false; });
    window.addEventListener('blur', () => { shiftDown = false; });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Shift') shiftDown = true;
        if (e.target === cmdInput || q('[data-ms-people-dialog]').open) return;
        const typing = e.target.closest && e.target.closest('input, select, textarea, [contenteditable]');
        const ctrl = e.ctrlKey || e.metaKey;
        const key = e.key.toLowerCase();
        if (ctrl && key === 's') { e.preventDefault(); save(); return; }
        if (typing) return;
        if (e.key === 'F3' || e.key === 'F7' || e.key === 'F8') { e.preventDefault(); setToggle({ F3: 'snap', F7: 'grid', F8: 'ortho' }[e.key], !{ F3: snapOn, F7: gridOn, F8: orthoOn }[e.key]); return; }
        if (ctrl && key === 'z' && !e.shiftKey) { e.preventDefault(); undo(); return; }
        if (ctrl && (key === 'y' || (key === 'z' && e.shiftKey))) { e.preventDefault(); redo(); return; }
        if (ctrl && key === 'd') { e.preventDefault(); duplicateSelected(); return; }
        if (ctrl && key === 'c') { if (selection.length) { e.preventDefault(); copyToClipboard(); } return; }
        if (ctrl && key === 'v') { if (clipboard.length) { e.preventDefault(); paste(); } return; }
        if (ctrl && key === 'a') { e.preventDefault(); selectAll(); return; }
        if (ctrl || e.altKey) return;
        if (e.key === 'Escape') { escape(); return; }
        if ((e.key === 'Enter' || e.key === ' ') && !e.target.closest('button, a, summary, label')) { e.preventDefault(); execute(''); return; }
        if ((e.key === 'Delete' || e.key === 'Backspace') && selection.length) { e.preventDefault(); deleteSelected(); return; }
        if (e.key.startsWith('Arrow') && selection.length) {
            e.preventDefault();
            const step = e.shiftKey ? 10 : 1;
            nudge(e.key === 'ArrowLeft' ? -step : e.key === 'ArrowRight' ? step : 0, e.key === 'ArrowUp' ? -step : e.key === 'ArrowDown' ? step : 0);
            return;
        }
        // Anything else typed goes to the command line, AutoCAD style.
        if (e.key.length === 1 && /[\w@<.,\-?]/.test(e.key)) {
            e.preventDefault();
            cmdInput.focus();
            cmdInput.value += e.key;
            showSuggestions();
        }
    });

    // ---------- testing view: everyone inside and outside campus right now, and why ----------
    const peopleDialog = q('[data-ms-people-dialog]');
    const SOURCE = { scan: 'Gate scan', phone: 'Phone', expired: 'Old scan', none: 'No records' };
    let people = [];
    let peopleFilter = 'all';
    let peopleTimer = null;
    async function loadPeople(opened) {
        const list = q('[data-ms-people-list]');
        if (!people.length) list.innerHTML = '<p class="ms-people-empty">Loading…</p>';
        try {
            const response = await fetch(`secret.php?people=1${opened ? '&opened=1' : ''}`, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            const data = await response.json().catch(() => null);
            if (!response.ok || !data || !data.ok) throw new Error((data && data.message) || 'Could not load the list.');
            people = data.people;
            q('[data-ms-count="all"]').textContent = people.length;
            q('[data-ms-count="inside"]').textContent = data.inside;
            q('[data-ms-count="outside"]').textContent = data.outside;
            q('[data-ms-people-at]').textContent = `Updated ${data.at}.`;
            renderPeople();
        } catch (error) {
            list.innerHTML = `<p class="ms-people-empty">${esc(error.message)}</p>`;
            q('[data-ms-people-auto]').checked = false;
            clearInterval(peopleTimer);
        }
    }
    function renderPeople() {
        const search = q('[data-ms-people-search]').value.trim().toLowerCase();
        const source = q('[data-ms-people-source]').value;
        const shown = people.filter((p) => (peopleFilter === 'all' || (peopleFilter === 'inside') === p.inside)
            && (!source || p.source === source)
            && (!search || `${p.name} ${p.idNumber} ${p.department} ${p.role}`.toLowerCase().includes(search)));
        const rows = shown.slice(0, 500).map((p) => `
            <li class="ms-person${p.inside ? ' is-inside' : ''}">
                <span class="ms-person-state">${p.inside ? 'Inside' : 'Outside'}</span>
                <span class="ms-person-who"><strong>${esc(p.name)}</strong><small>${esc([p.role, p.department, p.idNumber].filter(Boolean).join(' · '))}</small></span>
                <span class="ms-person-why"><b class="is-${p.source}">${SOURCE[p.source]}</b>${esc(p.why || '')}${p.phoneCheck ? `<small>Last phone check: ${esc(p.phoneCheck)}</small>` : ''}</span>
                <span class="ms-person-has">${p.hasCard ? '<i title="Has an RFID card">Card</i>' : '<i class="is-off" title="No RFID card linked">No card</i>'}${p.phoneLinked ? '<i title="Count me on campus is linked to this account">Phone</i>' : ''}</span>
            </li>`).join('');
        q('[data-ms-people-list]').innerHTML = shown.length
            ? `<ul>${rows}</ul>${shown.length > 500 ? `<p class="ms-people-empty">Showing the first 500 of ${shown.length}. Search to narrow it down.</p>` : ''}`
            : '<p class="ms-people-empty">Nobody matches.</p>';
    }
    q('[data-ms-people]').addEventListener('click', () => {
        if (typeof peopleDialog.showModal === 'function') peopleDialog.showModal(); else peopleDialog.setAttribute('open', '');
        loadPeople(true);
    });
    q('[data-ms-people-close]').addEventListener('click', () => peopleDialog.close());
    peopleDialog.addEventListener('close', () => { clearInterval(peopleTimer); q('[data-ms-people-auto]').checked = false; });
    peopleDialog.addEventListener('click', (e) => {
        const tab = e.target.closest('[data-ms-people-filter]');
        if (tab) {
            peopleFilter = tab.dataset.msPeopleFilter;
            qa('[data-ms-people-filter]').forEach((b) => b.setAttribute('aria-pressed', String(b === tab)));
            renderPeople();
        }
        if (e.target.closest('[data-ms-people-refresh]')) loadPeople(false);
    });
    q('[data-ms-people-search]').addEventListener('input', renderPeople);
    q('[data-ms-people-source]').addEventListener('change', renderPeople);
    q('[data-ms-people-auto]').addEventListener('change', (e) => {
        clearInterval(peopleTimer);
        if (e.target.checked) peopleTimer = setInterval(() => loadPeople(false), 15000);
    });

    // ---------- start ----------
    function fitHeight() {
        document.documentElement.style.setProperty('--ms-top', `${Math.round(q('.ms-body').getBoundingClientRect().top + window.scrollY)}px`);
        map.invalidateSize();
    }
    window.addEventListener('resize', fitHeight);
    fitHeight();
    render();
    renderPanels();
    updateUndo();
    setTool('select');
    log('Type a command (e.g. REC, L, RO, SC, AR, O, DI) or ? for the list.');

    // An unsaved draft from this browser, newer than the saved map: offer it back.
    try {
        const draft = JSON.parse(localStorage.getItem(DRAFT_KEY) || 'null');
        if (draft && draft.doc && Array.isArray(draft.doc.layers) && draft.version === version && JSON.stringify(draft.doc) !== snapshot
            && confirm(`You have unsaved Map Studio changes from ${new Date(draft.at).toLocaleString()}. Bring them back?`)) {
            change(() => { doc = draft.doc; activeId = doc.layers.length ? doc.layers[doc.layers.length - 1].id : null; });
        } else if (draft && draft.version !== version) {
            localStorage.removeItem(DRAFT_KEY);
        }
    } catch (_) { /* storage blocked */ }
})();
