// Shared drawing helpers for the emergency map (Map Manager and the user Campus Map).
(() => {
    const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    function create(config) {
        const types = config.types, statuses = config.statuses, hazardTypes = config.hazardTypes;
        const typeOf = (key) => types[key] || types.hazard;

        function iconSvg(type) {
            return `<svg viewBox="0 0 24 24" aria-hidden="true"><path d="${esc(typeOf(type).icon)}"/></svg>`;
        }
        function markerIcon(marker, options = {}) {
            const size = options.small ? (options.large ? 30 : 26) : (options.large ? 40 : 34);
            // A teardrop: a square with one sharp corner, turned so the point sits under the center.
            const height = Math.round(size * 1.21);
            return L.divIcon({
                className: 'safety-pin',
                html: `<span class="safety-pin-wrap is-${esc(marker.status)}" style="--marker:${esc(typeOf(marker.type).color)};--pin:${size}px"><span class="safety-pin-body">${iconSvg(marker.type)}</span></span>`,
                iconSize: [size, height],
                iconAnchor: [size / 2, height],
                popupAnchor: [0, -height + 4],
                tooltipAnchor: [0, -height + 4],
            });
        }
        function statusPill(status) {
            const meta = statuses[status] || statuses.open;
            return `<span class="pill tone-${esc(meta.tone)} safety-status">${esc(meta.label)}</span>`;
        }
        function capacityText(marker) {
            return marker.capacity ? `Fits about ${Number(marker.capacity).toLocaleString()} people` : '';
        }
        function popupHtml(marker, options = {}) {
            const type = typeOf(marker.type);
            const lines = [
                `<div class="safety-popup-head"><span class="safety-icon" style="--marker:${esc(type.color)}">${iconSvg(marker.type)}</span><div><strong>${esc(marker.name)}</strong><small>${esc(type.label)}</small></div></div>`,
                `<p class="safety-popup-meta">${statusPill(marker.status)}${capacityText(marker) ? `<span>${esc(capacityText(marker))}</span>` : ''}</p>`,
            ];
            if (marker.description) lines.push(`<p class="safety-popup-text">${esc(marker.description)}</p>`);
            if (marker.contact) lines.push(`<p class="safety-popup-text"><b>Contact:</b> ${esc(marker.contact)}</p>`);
            // The page routes in-app (campus walkways, around danger areas) when this is pressed.
            if (options.directions) lines.push(`<button type="button" class="safety-popup-link" data-directions-to="${esc(marker.id)}">Directions</button>`);
            return `<div class="safety-popup">${lines.join('')}</div>`;
        }
        const hazardStyle = { color: '#c62f3a', weight: 2, dashArray: '6 5', fillColor: '#e2434f', fillOpacity: 0.24 };
        function hazardLayer(hazard, pane = 'overlayPane') {
            return L.geoJSON(hazard.geometry, { style: hazardStyle, pane })
                .bindTooltip(`<strong>${esc(hazard.name)}</strong><br>${esc(hazardTypes[hazard.type] || 'Danger area')}`, { sticky: true, className: 'safety-hazard-tip' });
        }
        function distanceText(meters) {
            return meters >= 1000 ? `${(meters / 1000).toFixed(1)} km` : `${Math.max(1, Math.round(meters / 10) * 10)} m`;
        }
        return { esc, iconSvg, markerIcon, statusPill, capacityText, popupHtml, hazardStyle, hazardLayer, distanceText, typeOf };
    }

    window.SafetyMap = { create, esc };
})();
