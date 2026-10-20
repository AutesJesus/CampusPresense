/*
 * Draws the custom campus map from Map Studio (includes/custom_map.php) on any Leaflet map.
 *   const view = CampusCustomMap.render(map, doc, types, { floorControl: true });
 *   view.setFloor(2); view.refresh(); view.remove();
 * Layers show only between their minZoom and maxZoom. Interior layers are building floors: one floor shows at a
 * time, picked with the floor buttons that appear once you zoom in far enough.
 */
(function () {
    'use strict';

    const esc = (text) => String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    /** Leaflet path options for an area or line. */
    function pathStyle(feature, type, layer) {
        const custom = feature.style || {};
        const opacity = (layer && layer.opacity != null ? layer.opacity : 1) * (custom.opacity != null ? custom.opacity : 1);
        return {
            color: custom.stroke || type.stroke || '#8a7c70',
            weight: type.weight != null ? type.weight : 1.5,
            opacity,
            fillColor: custom.fill || type.fill || '#efe9df',
            fillOpacity: type.geom === 'area' ? (type.fillOpacity != null ? type.fillOpacity : 1) * opacity : 0,
            dashArray: type.dash || null,
            lineCap: type.geom === 'line' ? 'round' : 'butt',
            lineJoin: 'round',
        };
    }

    /** A small round marker with the type's mark, or plain text for a "Text label". */
    function pointIcon(feature, type, extraClass) {
        const fill = (feature.style && feature.style.fill) || type.fill || '#3b3330';
        if (feature.type === 'label') {
            return L.divIcon({ className: `cm-text${extraClass ? ' ' + extraClass : ''}`, html: `<span style="color:${fill}">${esc(feature.name || 'Label')}</span>`, iconSize: null });
        }
        const glyph = type.glyph || '';
        return L.divIcon({
            className: `cm-point${extraClass ? ' ' + extraClass : ''}`,
            html: `<span style="background:${fill}">${esc(glyph)}</span>`,
            iconSize: [20, 20],
            iconAnchor: [10, 10],
        });
    }

    /** "Ground", "B1", "2" for floor numbers. */
    const floorName = (floor) => (floor === 0 ? 'G' : floor < 0 ? `B${-floor}` : String(floor));

    /** One Leaflet layer for a feature (two for roads: a darker casing under the road). */
    function featureLayer(feature, type, layer, options) {
        const g = feature.geometry;
        const latlngs = (ring) => ring.map(([lng, lat]) => [lat, lng]);
        if (g.type === 'Point') {
            return L.marker([g.coordinates[1], g.coordinates[0]], { icon: pointIcon(feature, type), interactive: !!options.interactive, keyboard: false });
        }
        const style = pathStyle(feature, type, layer);
        if (g.type === 'LineString') {
            const line = L.polyline(latlngs(g.coordinates), { ...style, interactive: !!options.interactive });
            if (!type.casing) return line;
            const casing = L.polyline(latlngs(g.coordinates), { ...style, color: type.casing, weight: style.weight + 2.5, interactive: false });
            return L.featureGroup([casing, line]);
        }
        return L.polygon(latlngs(g.coordinates[0]), { ...style, interactive: !!options.interactive });
    }

    function render(map, doc, types, options = {}) {
        const group = L.layerGroup().addTo(map);
        const layers = (doc && doc.layers) || [];
        const floors = [...new Set(layers.filter((l) => l.kind === 'interior').map((l) => l.floor))].sort((a, b) => a - b);
        let floor = floors.includes(1) ? 1 : (floors[0] != null ? floors[0] : null);
        let control = null;

        const visibleNow = (layer, zoom) => layer.visible !== false && zoom >= layer.minZoom && zoom <= layer.maxZoom
            && (layer.kind !== 'interior' || layer.floor === floor);

        function draw() {
            group.clearLayers();
            const zoom = map.getZoom();
            const items = [];
            layers.forEach((layer, order) => {
                if (!visibleNow(layer, zoom)) return;
                (layer.features || []).forEach((feature) => {
                    const type = types[feature.type];
                    if (type) items.push({ feature, type, layer, order });
                });
            });
            // Interior always above outdoor; then by type (ground under buildings under roads), then layer order.
            items.sort((a, b) => ((a.layer.kind === 'interior') - (b.layer.kind === 'interior')) || (a.type.z - b.type.z) || (a.order - b.order));
            items.forEach(({ feature, type, layer }) => {
                const item = featureLayer(feature, type, layer, options);
                if (feature.name && feature.type !== 'label' && zoom >= layer.minZoom + (layer.kind === 'interior' ? 0 : 2)) {
                    const target = item instanceof L.FeatureGroup ? item.getLayers()[1] : item;
                    target.bindTooltip(esc(feature.name), { permanent: type.geom === 'area', direction: 'center', className: 'cm-label', interactive: false });
                }
                item.addTo(group);
            });
            updateControl(zoom);
        }

        function updateControl(zoom) {
            if (!control) return;
            const show = floors.length > 0 && layers.some((l) => l.kind === 'interior' && l.visible !== false && zoom >= l.minZoom && zoom <= l.maxZoom);
            control.getContainer().hidden = !show;
            control.getContainer().querySelectorAll('button').forEach((b) => b.setAttribute('aria-pressed', String(Number(b.dataset.floor) === floor)));
        }

        if (options.floorControl && floors.length) {
            const FloorControl = L.Control.extend({
                options: { position: options.floorPosition || 'topright' },
                onAdd() {
                    const box = L.DomUtil.create('div', 'cm-floors');
                    box.setAttribute('role', 'group');
                    box.setAttribute('aria-label', 'Floor');
                    box.innerHTML = floors.slice().reverse().map((f) => `<button type="button" data-floor="${f}" title="Floor ${floorName(f)}">${floorName(f)}</button>`).join('');
                    L.DomEvent.disableClickPropagation(box);
                    box.addEventListener('click', (e) => { const b = e.target.closest('button'); if (b) setFloor(Number(b.dataset.floor)); });
                    return box;
                },
            });
            control = new FloorControl().addTo(map);
        }

        function setFloor(value) { floor = value; draw(); if (options.onFloor) options.onFloor(floor); }
        map.on('zoomend', draw);
        draw();
        return {
            group,
            floors,
            get floor() { return floor; },
            setFloor,
            refresh: draw,
            remove() { map.off('zoomend', draw); group.remove(); if (control) control.remove(); },
        };
    }

    window.CampusCustomMap = { render, pathStyle, pointIcon, floorName, featureLayer, esc };
})();
