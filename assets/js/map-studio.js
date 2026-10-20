/*
 * Map Studio (admin/secret.php): draws and edits the custom campus map (includes/custom_map.php).
 * The map document is the single source of truth: every change goes through change(), which keeps undo / redo,
 * marks the map unsaved and redraws. Leaflet.draw supplies the drawing and point-editing handles.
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
    let selectedId = null;
    let tool = 'select';
    let preview = false;
    let snapOn = true;
    let floor = null;
    const lastType = { outdoor: { area: 'building', line: 'walkway', point: 'gate' }, interior: { area: 'room', line: 'wall', point: 'door' } };

    // ---------- small helpers ----------
    const uid = (prefix) => `${prefix}${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;
    const activeLayer = () => doc.layers.find((l) => l.id === activeId) || null;
    const findFeature = (id) => {
        for (const layer of doc.layers) { const feature = layer.features.find((f) => f.id === id); if (feature) return { layer, feature }; }
        return null;
    };
    const typesFor = (geom, kind) => Object.entries(types).filter(([, t]) => t.geom === geom && (t.kind === kind || t.kind === 'any'));
    const round = (n) => Math.round(n * 1e8) / 1e8;
    const toLngLat = (ll) => [round(ll.lng), round(ll.lat)];
    const floorName = CM.floorName;
    const fmtArea = (m2) => (m2 >= 10000 ? `${(m2 / 10000).toFixed(2)} ha` : `${Math.round(m2).toLocaleString()} m²`);
    const fmtLength = (m) => (m >= 1000 ? `${(m / 1000).toFixed(2)} km` : `${m.toFixed(1)} m`);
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
    map.createPane('ms-fence').style.zIndex = 450;
    map.getPane('ms-fence').style.pointerEvents = 'none';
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

    // ---------- drawing the document ----------
    const drawn = L.layerGroup().addTo(map);
    const index = new Map(); // feature id → { item, main, feature, layer }
    let editingMain = null;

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
            if (feature.name && feature.type !== 'label' && (zoom >= layer.minZoom + (layer.kind === 'interior' ? 0 : 1) || !preview)) {
                main.bindTooltip(esc(feature.name), { permanent: type.geom === 'area', direction: 'center', className: 'cm-label', interactive: false });
            }
            if (!preview) {
                main.on('click', (e) => { L.DomEvent.stop(e); onFeatureClick(feature, layer); });
                main.on('mousedown', (e) => onFeatureMouseDown(e, feature, layer, item));
            }
            item.addTo(drawn);
            index.set(feature.id, { item, main, feature, layer });
        });
        applySelection();
        updateReadout();
    }

    function applySelection() {
        stopEditing();
        const entry = selectedId && index.get(selectedId);
        if (!entry || preview) return;
        const { main, layer } = entry;
        const canEdit = !layer.locked && (tool === 'select' || tool === 'move');
        if (main instanceof L.Marker) {
            main.getElement() && main.getElement().classList.add('is-selected');
            if (canEdit) {
                main.dragging.enable();
                main.off('dragend').on('dragend', () => commitGeometry(entry));
                editingMain = main;
            }
            return;
        }
        main.setStyle({ color: '#e0a100', weight: Math.max(2.5, (main.options.weight || 1) + 1), opacity: 1 });
        main.bringToFront();
        if (canEdit && tool === 'select' && main.editing) {
            main.editing.enable();
            main.off('edit').on('edit', () => commitGeometry(entry));
            editingMain = main;
        }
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

    // ---------- changes, undo, redo, draft ----------
    function change(mutate, opts = {}) {
        undoStack.push(snapshot);
        if (undoStack.length > 150) undoStack.shift();
        redoStack.length = 0;
        mutate();
        snapshot = JSON.stringify(doc);
        setDirty(true);
        render();
        if (!opts.keepPanels) renderPanels(); else renderShape();
        updateUndo();
    }
    function restore(json) {
        doc = JSON.parse(json);
        snapshot = json;
        if (!doc.layers.some((l) => l.id === activeId)) activeId = doc.layers.length ? doc.layers[doc.layers.length - 1].id : null;
        if (selectedId && !findFeature(selectedId)) selectedId = null;
        setDirty(true);
        render();
        renderPanels();
        updateUndo();
    }
    function undo() { if (!undoStack.length) return; redoStack.push(snapshot); restore(undoStack.pop()); }
    function redo() { if (!redoStack.length) return; undoStack.push(snapshot); restore(redoStack.pop()); }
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
        tool = next;
        qa('[data-ms-tool]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.msTool === tool)));
        root.dataset.tool = tool;
        if (GEOM_TOOL[tool]) startDrawing();
        applySelection();
        updateHint();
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
            drawer.addVertex = (latlng) => addVertex(snap(latlng));
        }
        drawer.enable();
    }

    function currentType(geom, kind) {
        const remembered = lastType[kind] && lastType[kind][geom];
        if (remembered && types[remembered]) return remembered;
        return typesFor(geom, kind)[0][0];
    }

    map.on(L.Draw.Event.CREATED, (e) => {
        const layer = activeLayer();
        if (!layer) return;
        const geom = GEOM_TOOL[tool] || 'area';
        const typeKey = tool === 'label' ? 'label' : currentType(geom, layer.kind);
        let geometry;
        if (geom === 'point') geometry = { type: 'Point', coordinates: toLngLat(snap(e.layer.getLatLng())) };
        else geometry = geometryOf(e.layer, geom);
        const feature = { id: uid('f'), type: typeKey, name: tool === 'label' ? 'Label' : '', geometry };
        restartDrawing = true;
        change(() => { layer.features.push(feature); });
        selectedId = feature.id;
        renderShape();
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

    function onFeatureClick(feature, layer) {
        if (tool === 'erase') {
            if (layer.locked) { toast(`"${layer.name}" is locked.`); return; }
            change(() => { layer.features = layer.features.filter((f) => f.id !== feature.id); });
            if (selectedId === feature.id) selectedId = null;
            renderShape();
            return;
        }
        if (GEOM_TOOL[tool]) return;
        select(feature.id, layer);
    }
    map.on('click', () => { if (tool === 'select' || tool === 'move') select(null); });

    function select(id, layer) {
        selectedId = id;
        if (layer && layer.id !== activeId) { activeId = layer.id; render(); renderLayers(); }
        else applySelection();
        renderShape();
        if (id) showTab('shape');
    }

    // Move tool: drag a whole shape.
    let moving = null;
    function onFeatureMouseDown(e, feature, layer, item) {
        if (tool !== 'move' || layer.locked || feature.geometry.type === 'Point') return;
        L.DomEvent.stop(e);
        if (selectedId !== feature.id) { selectedId = feature.id; if (layer.id !== activeId) { activeId = layer.id; renderLayers(); } renderShape(); }
        map.dragging.disable();
        moving = { feature, item, start: e.latlng, original: JSON.parse(JSON.stringify(feature.geometry)), moved: false };
    }
    const shift = (geometry, dLat, dLng) => {
        const move = ([lng, lat]) => [round(lng + dLng), round(lat + dLat)];
        if (geometry.type === 'Point') return { type: 'Point', coordinates: move(geometry.coordinates) };
        if (geometry.type === 'LineString') return { type: 'LineString', coordinates: geometry.coordinates.map(move) };
        return { type: 'Polygon', coordinates: [geometry.coordinates[0].map(move)] };
    };
    map.on('mousemove', (e) => {
        updateReadout(e.latlng);
        if (!moving) return;
        const dLat = e.latlng.lat - moving.start.lat;
        const dLng = e.latlng.lng - moving.start.lng;
        moving.moved = true;
        const g = shift(moving.original, dLat, dLng);
        const latlngs = g.type === 'LineString' ? g.coordinates.map(([lng, lat]) => [lat, lng]) : g.coordinates[0].map(([lng, lat]) => [lat, lng]);
        (moving.item instanceof L.FeatureGroup ? moving.item.getLayers() : [moving.item]).forEach((p) => p.setLatLngs(latlngs));
        moving.last = g;
    });
    const endMove = () => {
        if (!moving) return;
        const done = moving;
        moving = null;
        map.dragging.enable();
        if (done.moved && done.last) change(() => { const found = findFeature(done.feature.id); if (found) found.feature.geometry = done.last; }, { keepPanels: true });
    };
    map.on('mouseup', endMove);
    document.addEventListener('mouseup', endMove);

    // ---------- snapping: to the fence and to other shapes' corners and edges ----------
    function snap(latlng) {
        if (!snapOn) return latlng;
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
        index.forEach(({ feature }) => {
            const g = feature.geometry;
            if (g.type === 'Point') consider([L.latLng(g.coordinates[1], g.coordinates[0])]);
            else consider((g.type === 'LineString' ? g.coordinates : g.coordinates[0]).map(([lng, lat]) => L.latLng(lat, lng)));
        });
        return best ? L.latLng(best.lat, best.lng) : (bestEdge || latlng);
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
            if (same) { activeId = same.id; selectedId = null; renderPanels(); }
        }
        render();
    });

    // ---------- readout and hint ----------
    function updateReadout(latlng) {
        const zoom = map.getZoom();
        const interiorFrom = Math.min(...doc.layers.filter((l) => l.kind === 'interior').map((l) => l.minZoom));
        const parts = [`Zoom ${zoom % 1 ? zoom.toFixed(1) : zoom}`];
        if (Number.isFinite(interiorFrom)) parts.push(zoom >= interiorFrom ? 'Indoor floors showing' : `Indoor floors from zoom ${interiorFrom}`);
        if (latlng) parts.push(`${latlng.lat.toFixed(6)}, ${latlng.lng.toFixed(6)}`);
        q('[data-ms-readout]').textContent = parts.join(' · ');
    }
    map.on('zoomend', () => { render(); });

    const HINTS = {
        select: 'Click a shape to select it, then drag its corner points. Arrow keys nudge it (Shift = farther).',
        move: 'Drag a shape to move it. Points can be dragged directly.',
        area: 'Click to add corners. Click the first corner (or press Finish) to close the area. Esc stops.',
        rect: 'Drag to draw a rectangle. Esc stops.',
        line: 'Click to add points. Click the last point again (or press Finish) to end the line. Esc stops.',
        point: 'Click where the point goes. Esc stops.',
        label: 'Click where the text goes, then type it in Shape.',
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
            const meta = layer.kind === 'interior'
                ? `${esc(layer.building || 'Building')} · Floor ${floorName(layer.floor)}`
                : 'Outdoor';
            return `<li class="ms-layer${layer.id === activeId ? ' is-active' : ''}${layer.visible === false ? ' is-hidden' : ''}" data-ms-layer="${esc(layer.id)}">
                <button type="button" class="ms-mini" data-ms-layer-eye title="${layer.visible === false ? 'Show' : 'Hide'}" aria-label="${layer.visible === false ? 'Show' : 'Hide'} ${esc(layer.name)}">${layer.visible === false ? ICON.eyeOff : ICON.eye}</button>
                <button type="button" class="ms-layer-main" data-ms-layer-pick><span class="ms-layer-kind">${ICON[layer.kind]}</span><span class="ms-layer-text"><strong>${esc(layer.name)}</strong><small>${meta} · zoom ${layer.minZoom}–${layer.maxZoom} · ${layer.features.length} shape${layer.features.length === 1 ? "" : "s"}</small></span></button>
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
                selectedId = null;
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
            const copy = JSON.parse(JSON.stringify(active));
            copy.id = uid('l');
            copy.features.forEach((f) => { f.id = uid('f'); });
            if (copy.kind === 'interior') { copy.floor = Math.min(60, active.floor + 1); copy.name = `${active.building || 'Building'} · Floor ${floorName(copy.floor)}`; } else copy.name = `${active.name} copy`;
            change(() => { doc.layers.splice(i + 1, 0, copy); activeId = copy.id; if (copy.kind === 'interior') floor = copy.floor; });
            toast(`Made "${copy.name}".`);
        }
        if (e.target.closest('[data-ms-layer-delete]')) {
            if (active.features.length && !confirm(`Delete "${active.name}" and its ${active.features.length} shape(s)? You can undo this.`)) return;
            change(() => { doc.layers.splice(i, 1); activeId = doc.layers.length ? doc.layers[Math.max(0, i - 1)].id : null; selectedId = null; });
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
        change(() => { doc.layers.push(layer); activeId = layer.id; selectedId = null; if (kind === 'interior') floor = layer.floor; });
        if (kind === 'interior' && map.getZoom() < layer.minZoom) toast(`Indoor floors show from zoom ${layer.minZoom}. While this layer is picked it always shows, so you can draw at any zoom.`);
    }

    function measure(feature) {
        const g = feature.geometry;
        if (g.type === 'Point') return `${g.coordinates[1].toFixed(7)}, ${g.coordinates[0].toFixed(7)}`;
        const latlngs = (g.type === 'LineString' ? g.coordinates : g.coordinates[0]).map(([lng, lat]) => L.latLng(lat, lng));
        let length = 0;
        for (let i = 1; i < latlngs.length; i++) length += latlngs[i - 1].distanceTo(latlngs[i]);
        if (g.type === 'LineString') return `Length ${fmtLength(length)} · ${latlngs.length} points`;
        const area = L.GeometryUtil && L.GeometryUtil.geodesicArea ? L.GeometryUtil.geodesicArea(latlngs.slice(0, -1)) : 0;
        return `Area ${fmtArea(area)} · edge ${fmtLength(length)} · ${latlngs.length - 1} corners`;
    }

    function renderShape() {
        const pane = q('[data-ms-pane="shape"]');
        const found = selectedId ? findFeature(selectedId) : null;
        if (!found) {
            pane.innerHTML = `<div class="ms-empty-state"><strong>No shape selected</strong><span>Pick a shape with the Select tool (V) to change its type, name and colour.</span></div>
                <h4>Shortcuts</h4>
                <dl class="ms-keys"><dt>V M P R L K T E</dt><dd>Tools</dd><dt>S</dt><dd>Snap on / off</dd><dt>Enter</dt><dd>Finish the shape</dd><dt>Esc</dt><dd>Stop drawing / deselect</dd><dt>Delete</dt><dd>Delete the selected shape</dd><dt>Ctrl+D</dt><dd>Duplicate it</dd><dt>Arrows</dt><dd>Nudge it (Shift = 10×)</dd><dt>Ctrl+Z / Ctrl+Y</dt><dd>Undo / redo</dd><dt>Ctrl+S</dt><dd>Save</dd></dl>`;
            return;
        }
        const { feature, layer } = found;
        const type = types[feature.type];
        const options = typesFor(type.geom, layer.kind).map(([key, t]) => `<option value="${key}"${key === feature.type ? ' selected' : ''}>${esc(t.label)}</option>`).join('');
        const style = feature.style || {};
        const colorField = (key, label, fallback) => `<label class="ms-color">${label}<input type="color" value="${style[key] || fallback || '#999999'}" data-ms-sf="${key}"></label>`;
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
                <p class="ms-measure">${esc(measure(feature))}</p>
                <label>Layer<select data-ms-sf="layer">${doc.layers.map((l) => `<option value="${esc(l.id)}"${l.id === layer.id ? ' selected' : ''}>${esc(l.name)}</option>`).join('')}</select></label>
                <div class="ms-buttons">
                    <button type="button" class="ms-btn" data-ms-shape-copy title="Ctrl+D">Duplicate</button>
                    <button type="button" class="ms-btn" data-ms-shape-front title="Draw above other shapes of the same type">To front</button>
                    <button type="button" class="ms-btn" data-ms-shape-back>To back</button>
                    <button type="button" class="ms-btn is-danger" data-ms-shape-delete title="Delete">Delete</button>
                </div>
            </div>`;
    }

    const shapePane = q('[data-ms-pane="shape"]');
    shapePane.addEventListener('change', (e) => {
        const key = e.target.dataset.msSf;
        const found = selectedId && findFeature(selectedId);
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
            if (key === 'type') { feature.type = value; lastType[layer.kind] && (lastType[layer.kind][types[value].geom] = value); }
            if (key === 'name') feature.name = value.trim().slice(0, 80);
            if (key === 'fill' || key === 'stroke') feature.style = { ...(feature.style || {}), [key]: value };
            if (key === 'opacity') feature.style = { ...(feature.style || {}), opacity: Math.max(0.05, Math.min(1, parseFloat(value) || 1)) };
        }, { keepPanels: key !== 'type' });
    });
    shapePane.addEventListener('input', (e) => {
        if (e.target.dataset.msSf === 'opacity') { const out = e.target.closest('label').querySelector('output'); if (out) out.textContent = `${Math.round(e.target.value * 100)}%`; }
    });
    shapePane.addEventListener('click', (e) => {
        const found = selectedId && findFeature(selectedId);
        if (!found) return;
        const { feature, layer } = found;
        if (e.target.closest('[data-ms-shape-delete]')) deleteSelected();
        if (e.target.closest('[data-ms-shape-copy]')) duplicateSelected();
        if (e.target.closest('[data-ms-shape-reset]')) change(() => { delete feature.style; });
        if (e.target.closest('[data-ms-shape-front]')) change(() => { layer.features = layer.features.filter((f) => f !== feature).concat(feature); }, { keepPanels: true });
        if (e.target.closest('[data-ms-shape-back]')) change(() => { layer.features = [feature].concat(layer.features.filter((f) => f !== feature)); }, { keepPanels: true });
    });

    function deleteSelected() {
        const found = selectedId && findFeature(selectedId);
        if (!found) return;
        if (found.layer.locked) { toast(`"${found.layer.name}" is locked.`); return; }
        change(() => { found.layer.features = found.layer.features.filter((f) => f.id !== selectedId); });
        selectedId = null;
        renderShape();
    }
    function offsetBy(px) {
        const center = map.getCenter();
        const moved = map.containerPointToLatLng(map.latLngToContainerPoint(center).add(L.point(px[0], px[1])));
        return [moved.lat - center.lat, moved.lng - center.lng];
    }
    function duplicateSelected() {
        const found = selectedId && findFeature(selectedId);
        if (!found) return;
        const [dLat, dLng] = offsetBy([16, 16]);
        const copy = { ...JSON.parse(JSON.stringify(found.feature)), id: uid('f') };
        copy.geometry = shift(copy.geometry, dLat, dLng);
        change(() => { found.layer.features.push(copy); });
        selectedId = copy.id;
        applySelection();
        renderShape();
    }
    function nudge(dx, dy) {
        const found = selectedId && findFeature(selectedId);
        if (!found || found.layer.locked) return;
        const [dLat, dLng] = offsetBy([dx, dy]);
        change(() => { found.feature.geometry = shift(found.feature.geometry, dLat, dLng); }, { keepPanels: true });
    }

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
            const found = selectedId && findFeature(selectedId);
            if (!found || found.feature.geometry.type !== 'Polygon') { toast('Select a building (or any area) first.'); return; }
            const name = found.feature.name || 'Building';
            const layer = { id: uid('l'), name: `${name} · Floor 1`, kind: 'interior', building: name, floor: 1, minZoom: 19, maxZoom: cfg.zoom.max, visible: true, locked: false, opacity: 1,
                features: [{ id: uid('f'), type: 'hallway', name: '', geometry: JSON.parse(JSON.stringify(found.feature.geometry)) }, { id: uid('f'), type: 'wall', name: '', geometry: { type: 'LineString', coordinates: found.feature.geometry.coordinates[0].slice() } }] };
            change(() => { doc.layers.push(layer); activeId = layer.id; selectedId = null; floor = 1; });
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
            tool = 'select';
            qa('[data-ms-tool]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.msTool === 'select')));
            selectedId = null;
            drawn.clearLayers();
            index.clear();
            previewView = CM.render(map, JSON.parse(JSON.stringify(doc)), types, { floorControl: true, floorPosition: 'topleft' });
            q('[data-ms-floorbar]').hidden = true;
        } else {
            if (previewView) { previewView.remove(); previewView = null; }
            render();
        }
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
            change(() => { doc = JSON.parse(JSON.stringify(data.mapStudio)); activeId = doc.layers.length ? doc.layers[doc.layers.length - 1].id : null; selectedId = null; });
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
        if (button.dataset.msTool) setTool(button.dataset.msTool);
        if (button.hasAttribute('data-ms-snap')) { snapOn = !snapOn; button.setAttribute('aria-pressed', String(snapOn)); toast(snapOn ? 'Snap on: new corners stick to the fence and other shapes.' : 'Snap off.'); }
        if (button.hasAttribute('data-ms-fill-fence')) q('[data-ms-start="fence"]').click();
        if (button.hasAttribute('data-ms-fit') && fenceLatLngs) map.fitBounds(L.polygon(fenceLatLngs).getBounds(), { padding: [30, 30] });
    });
    q('[data-ms-undo]').addEventListener('click', undo);
    q('[data-ms-redo]').addEventListener('click', redo);
    q('.ms-base').addEventListener('click', (e) => { const b = e.target.closest('[data-ms-base]'); if (b) setBase(b.dataset.msBase); });
    q('[data-ms-base-fade]').addEventListener('input', (e) => { baseFade = parseFloat(e.target.value); if (bases[base]) bases[base].setOpacity(baseFade); });
    q('[data-ms-mask]').addEventListener('change', (e) => { if (mask) { if (e.target.checked) mask.addTo(map); else mask.remove(); } });

    document.addEventListener('keydown', (e) => {
        const typing = e.target.closest && e.target.closest('input, select, textarea, [contenteditable]');
        const ctrl = e.ctrlKey || e.metaKey;
        if (ctrl && e.key.toLowerCase() === 's') { e.preventDefault(); save(); return; }
        if (typing) return;
        if (ctrl && e.key.toLowerCase() === 'z' && !e.shiftKey) { e.preventDefault(); undo(); return; }
        if (ctrl && (e.key.toLowerCase() === 'y' || (e.key.toLowerCase() === 'z' && e.shiftKey))) { e.preventDefault(); redo(); return; }
        if (ctrl && e.key.toLowerCase() === 'd') { e.preventDefault(); duplicateSelected(); return; }
        if (ctrl || e.altKey) return;
        if (e.key === 'Escape') { if (GEOM_TOOL[tool]) setTool('select'); else select(null); return; }
        if (e.key === 'Enter' && drawer && drawer.completeShape) { e.preventDefault(); drawer.completeShape(); return; }
        if ((e.key === 'Delete' || e.key === 'Backspace') && selectedId) { e.preventDefault(); deleteSelected(); return; }
        if (e.key.startsWith('Arrow') && selectedId) {
            e.preventDefault();
            const step = e.shiftKey ? 10 : 1;
            nudge(e.key === 'ArrowLeft' ? -step : e.key === 'ArrowRight' ? step : 0, e.key === 'ArrowUp' ? -step : e.key === 'ArrowDown' ? step : 0);
            return;
        }
        const keys = { v: 'select', m: 'move', p: 'area', r: 'rect', l: 'line', k: 'point', t: 'label', e: 'erase' };
        const key = e.key.toLowerCase();
        if (keys[key]) { setTool(keys[key]); return; }
        if (key === 's') q('[data-ms-snap]').click();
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
