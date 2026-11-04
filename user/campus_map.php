<?php
require_once __DIR__ . '/../includes/init.php';
require_user();
require_user_permission('user.campus_map');

$profile = user_profile($conn);
$setupResult = $conn->query('SELECT south_lat, west_lng, north_lat, east_lng, boundary_geojson, pathway_geojson, osm_features_geojson FROM campus_geofences WHERE id = 1 LIMIT 1');
$mapSetup = $setupResult->fetch_assoc() ?: null;
$userFence = $mapSetup && !empty($mapSetup['boundary_geojson']) ? json_decode($mapSetup['boundary_geojson'], true) : null;
$campusPathway = $mapSetup && !empty($mapSetup['pathway_geojson']) ? json_decode($mapSetup['pathway_geojson'], true) : null;
$savedOsmFeatures = $mapSetup && !empty($mapSetup['osm_features_geojson']) ? json_decode($mapSetup['osm_features_geojson'], true) : null;
$hasSavedArea = $mapSetup && $mapSetup['south_lat'] !== null && $mapSetup['west_lng'] !== null && $mapSetup['north_lat'] !== null && $mapSetup['east_lng'] !== null;
$userArea = $hasSavedArea ? [[(float) $mapSetup['south_lat'], (float) $mapSetup['west_lng']], [(float) $mapSetup['north_lat'], (float) $mapSetup['east_lng']]] : null;
$safetyMarkers = safety_markers($conn, true);
$safetyHazards = safety_hazards($conn);
$mapEmergency = safety_emergency($conn);
$mapHotlines = array_slice(array_values(array_filter(hotlines_list($conn, true), static fn($h) => $h['is_pinned'])), 0, 4);
$canTestPoint = user_can('user.map_test_point');
$markersByType = [];
foreach ($safetyMarkers as $marker) $markersByType[$marker['type']][] = $marker;
$activeNav = 'campus-map';
$pageTitle = 'Campus Map | Campus Presence';
$pageHeading = 'Campus Map';
// The map library's stylesheet goes in <head>, so the map never shows unstyled while loading.
$layoutHead = page_head_leaflet('../', false);
require __DIR__ . '/../includes/user_layout_start.php';
$jsonFlags = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<div class="dashboard-head">
    <div><h2>Campus map</h2><p class="page-subtitle"><?php echo $mapEmergency['active'] ? 'Emergency view · open places to go and areas to avoid' : 'Safety places, exits and the campus layout'; ?></p></div>
    <div class="dashboard-head-actions campus-map-head-actions">
        <span class="map-offline-chip" data-offline-chip hidden><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>Saved for offline</span>
        <button type="button" class="btn-outline" id="print-map"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 9V3h10v6M7 17H5a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2M7 14h10v7H7z"/></svg>Print</button>
    </div>
</div>

<div class="campus-safety-layout<?php echo $mapEmergency['active'] ? ' is-emergency' : ''; ?>">
    <section class="card geo-map-card campus-map-card">
        <div class="map-offline-banner" data-offline-banner role="status" hidden></div>
        <div class="campus-map-stage">
            <div class="map-status" data-map-status data-tone="info" role="status" aria-live="polite">
                <span class="map-status-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 8h.01M11 12h1v5h1"/></svg></span>
                <span class="map-status-text" id="map-message"><?php echo $mapSetup || $safetyMarkers ? 'Tap a pin for details, or press Route to safety.' : 'The campus map has not been set up yet.'; ?></span>
                <button type="button" class="map-status-close" id="clear-route" hidden>Clear route</button>
            </div>
            <div id="campus-map" class="campus-map geo-map<?php echo $mapEmergency['active'] ? ' is-emergency' : ''; ?>" role="application" aria-label="Campus map"></div>
            <!-- Layer settings: map style and what to show. Saved on this device. -->
            <div class="map-layers" data-map-layers>
                <button type="button" class="map-tool" data-map-layers-toggle aria-expanded="false" aria-controls="map-layers-panel" title="Map layers">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 13 9 5 9-5"/></svg><span>Layers</span>
                </button>
                <div class="map-layers-panel" id="map-layers-panel" data-map-layers-panel hidden>
                    <h3>Map style</h3>
                    <div class="map-styles" role="radiogroup" aria-label="Map style">
                        <?php foreach (['standard' => 'Standard', 'soft' => 'Soft', 'night' => 'Night', 'plain' => 'Plain'] as $style => $label): ?>
                        <label class="map-style"><input type="radio" name="campus-map-style" value="<?php echo $style; ?>"<?php echo $style === 'soft' ? ' checked' : ''; ?>><span class="map-style-swatch is-<?php echo $style; ?>" aria-hidden="true"></span><span><?php echo $label; ?></span></label>
                        <?php endforeach; ?>
                    </div>
                    <h3>Show on the map</h3>
                    <ul class="map-layer-list">
                        <?php foreach ([
                            'fence' => ['Campus outline', 'The fenced campus area'],
                            'dim' => ['Dim outside campus', 'Greys out everything past the fence'],
                            'buildings' => ['Buildings', 'Mapped campus buildings'],
                            'walkways' => ['Walkways', 'Paths, covered walks and roads'],
                            'places' => ['Safety places', 'Assembly points, exits, first aid'],
                            'hazards' => ['Danger areas', 'Places to stay away from'],
                        ] as $key => [$label, $hint]): ?>
                        <li><label class="map-layer-row"><span class="map-legend is-<?php echo $key; ?>" aria-hidden="true"></span><span class="map-layer-copy"><strong><?php echo $label; ?></strong><small><?php echo $hint; ?></small></span><input type="checkbox" role="switch" data-map-layer="<?php echo $key; ?>" checked></label></li>
                        <?php endforeach; ?>
                    </ul>
                    <button type="button" class="btn-outline btn-sm map-layers-reset" data-map-layers-reset>Reset to default</button>
                </div>
            </div>
            <button type="button" class="map-tool map-places-toggle" data-map-places aria-expanded="false" aria-controls="campus-safety-panel" title="Map key and safety places"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 6h13M8 12h13M8 18h13"/><circle cx="3.5" cy="6" r="1"/><circle cx="3.5" cy="12" r="1"/><circle cx="3.5" cy="18" r="1"/></svg><span class="visually-hidden">Map key and safety places</span></button>
            <button type="button" class="map-tool map-recenter" data-map-recenter title="Show the whole campus"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10.5 12 4l9 6.5"/><path d="M5.5 9v10h13V9M10 19v-5h4v5"/></svg><span>Campus</span></button>
            <button type="button" class="map-tool map-locate" data-map-locate aria-pressed="false" title="Show where I am"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3.5"/><path d="M12 2.5v3M12 18.5v3M2.5 12h3M18.5 12h3"/><circle cx="12" cy="12" r="7"/></svg><span class="visually-hidden">My location</span></button>
            <!-- The main actions float on the map, within thumb reach on phones. -->
            <div class="campus-map-dock">
                <button type="button" id="find-nearest" class="campus-route-button campus-dock-primary"<?php echo $safetyMarkers ? '' : ' disabled'; ?>><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="13.5" cy="4.5" r="1.8"/><path d="M8 21l2.5-6.5L14 17v4M10.5 14.5 12 9l-3.5 1.5L7 13M12 9l2.5 2.5L18 12"/></svg>Route to safety</button>
                <div class="campus-route-tools" data-route-tools hidden>
                    <button type="button" class="campus-route-tool" data-route-relocate title="Find my location again and re-route"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3.5"/><path d="M12 2.5v3M12 18.5v3M2.5 12h3M18.5 12h3"/><circle cx="12" cy="12" r="7"/></svg><span>Relocate me</span></button>
                    <button type="button" class="campus-route-tool" data-route-pick aria-pressed="false" title="The blue dot is wrong: tap the map where you are"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s-6.5-5.6-6.5-11a6.5 6.5 0 0 1 13 0c0 5.4-6.5 11-6.5 11Z"/><path d="m9.5 7.5 5 5M14.5 7.5l-5 5"/></svg><span>Not my location</span></button>
                    <button type="button" class="campus-route-tool is-clear" data-route-clear title="Clear the route"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg><span>Clear</span></button>
                </div>
                <?php if ($canTestPoint): ?><button type="button" class="campus-route-button campus-dock-secondary" id="test-point" aria-pressed="false" title="Place a pin anywhere to practise the route to safety"<?php echo $safetyMarkers ? '' : ' disabled'; ?>><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s-6.5-5.6-6.5-11a6.5 6.5 0 0 1 13 0c0 5.4-6.5 11-6.5 11Z"/><circle cx="12" cy="10" r="2.4"/></svg><span data-test-label>Test point</span></button><?php endif; ?>
            </div>
        </div>
        <?php ob_start(); ?>
            <?php foreach ($markersByType as $typeKey => $typeMarkers): ?><li><?php echo safety_icon($typeKey, 'safety-icon safety-icon-xs'); ?><?php echo e(SAFETY_MARKER_TYPES[$typeKey]['label']); ?></li><?php endforeach; ?>
            <li><span class="map-legend is-walkways" aria-hidden="true"></span>Walkway</li>
            <?php if ($safetyHazards): ?><li><span class="map-legend is-hazards" aria-hidden="true"></span>Danger area</li><?php endif; ?>
            <li><span class="map-legend is-fence" aria-hidden="true"></span>Campus</li>
        <?php $mapKeyItems = ob_get_clean(); ?>
        <ul class="map-key" aria-label="Map key"><?php echo $mapKeyItems; ?></ul>
        <details class="campus-map-help">
            <summary>How routes work</summary>
            <p><strong>Route to safety</strong> uses your location only on this device; it is never sent or saved. If the blue dot is wrong, press <strong>Not my location</strong> and tap where you are; <strong>Relocate me</strong> tries your location again.<?php if ($canTestPoint): ?> <strong>Test point</strong> lets you practise: drag the pin or tap the map to see the route from any spot.<?php endif; ?> Routes follow mapped walkways and avoid danger areas, but always follow staff instructions. <strong>Layers</strong> (top right of the map) changes the map style and what's shown.</p>
            <p class="muted">Map © OpenStreetMap contributors.</p>
        </details>
    </section>

    <!-- Phone app: the map fills the screen, and this panel opens as a sheet from the "Map key" button. -->
    <div class="campus-sheet-scrim" data-map-places-close hidden></div>
    <aside class="card campus-safety-panel" id="campus-safety-panel" aria-label="Map key and safety places">
        <div class="campus-sheet-head">
            <span class="campus-sheet-grip" aria-hidden="true"></span>
            <strong>Map key &amp; safety places</strong>
            <button type="button" class="campus-sheet-close" data-map-places-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </div>
        <section class="campus-safety-section campus-sheet-key">
            <h3 class="campus-safety-title">What's on the map</h3>
            <ul class="map-key is-sheet" aria-label="Map key"><?php echo $mapKeyItems; ?></ul>
        </section>
        <?php if ($mapHotlines): ?>
        <section class="campus-safety-section">
            <h3 class="campus-safety-title">Emergency hotlines <a href="hotlines.php" class="campus-safety-more">All</a></h3>
            <ul class="map-hotlines">
                <?php foreach ($mapHotlines as $hotline): ?>
                <li><a class="map-hotline" href="tel:<?php echo e(hotline_dial($hotline['number'])); ?>" aria-label="Call <?php echo e($hotline['name']); ?> at <?php echo e($hotline['number']); ?>">
                    <?php echo hotline_icon($hotline['category'], 'hotline-icon hotline-icon-sm'); ?>
                    <span><strong><?php echo e($hotline['name']); ?></strong><small><?php echo e($hotline['number']); ?></small></span>
                    <span class="map-hotline-call"><?php echo hotline_svg(HOTLINE_PHONE_ICON); ?>Call</span>
                </a></li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endif; ?>
        <?php if ($safetyHazards): ?>
        <section class="campus-safety-section">
            <h3 class="campus-safety-title is-danger">Areas to avoid <span><?php echo count($safetyHazards); ?></span></h3>
            <ul class="safety-list">
                <?php foreach ($safetyHazards as $hazard): ?>
                <li><button type="button" class="safety-row" data-hazard-id="<?php echo (int) $hazard['id']; ?>">
                    <span class="safety-hazard-swatch" aria-hidden="true"></span>
                    <span class="safety-row-copy"><strong><?php echo e($hazard['name']); ?></strong><small><?php echo e(SAFETY_HAZARD_TYPES[$hazard['type']] ?? 'Danger'); ?><?php echo $hazard['note'] !== '' ? ' · ' . e($hazard['note']) : ''; ?></small></span>
                </button></li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endif; ?>

        <section class="campus-safety-section">
            <h3 class="campus-safety-title">Safety places <span><?php echo count($safetyMarkers); ?></span></h3>
            <?php if (!$safetyMarkers): ?>
            <p class="safety-empty">No safety places have been added yet. Follow staff instructions during an emergency.</p>
            <?php else: ?>
            <label class="safety-search"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg><span class="visually-hidden">Find a place</span><input type="search" placeholder="Find a place" autocomplete="off" data-place-search></label>
            <p class="safety-none" data-place-none hidden>No place matches that name.</p>
            <div class="safety-chips" role="group" aria-label="Show on map">
                <?php foreach ($markersByType as $typeKey => $typeMarkers): ?>
                <button type="button" class="safety-chip" data-type-filter="<?php echo e($typeKey); ?>" aria-pressed="true"><?php echo safety_icon($typeKey, 'safety-icon safety-icon-xs'); ?><?php echo e(SAFETY_MARKER_TYPES[$typeKey]['plural']); ?></button>
                <?php endforeach; ?>
            </div>
            <?php foreach ($markersByType as $typeKey => $typeMarkers): ?>
            <div class="campus-safety-group" data-type-group="<?php echo e($typeKey); ?>">
                <h4><?php echo e(SAFETY_MARKER_TYPES[$typeKey]['plural']); ?></h4>
                <ul class="safety-list">
                    <?php foreach ($typeMarkers as $marker): $status = SAFETY_MARKER_STATUSES[$marker['status']] ?? SAFETY_MARKER_STATUSES['open']; ?>
                    <li><button type="button" class="safety-row<?php echo $marker['status'] === 'closed' ? ' is-closed' : ''; ?>" data-marker-id="<?php echo (int) $marker['id']; ?>">
                        <?php echo safety_icon($marker['type']); ?>
                        <span class="safety-row-copy"><strong><?php echo e($marker['name']); ?></strong><small><?php echo e(implode(' · ', array_filter([$marker['capacity'] ? 'Fits about ' . number_format($marker['capacity']) : '', $marker['contact'], $marker['description']]))) ?: e(SAFETY_MARKER_TYPES[$marker['type']]['label']); ?></small><em class="safety-distance" data-distance-for="<?php echo (int) $marker['id']; ?>"></em></span>
                        <span class="pill tone-<?php echo e($status['tone']); ?> safety-status"><?php echo e($status['label']); ?></span>
                    </button></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endforeach; ?>
            <?php endif; ?>
        </section>
    </aside>
</div>

<script src="../assets/vendor/leaflet/leaflet.js"></script>
<script src="../assets/js/fence-buffer.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/fence-buffer.js'); ?>"></script>
<script src="../assets/js/safety-map.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/safety-map.js'); ?>"></script>
<script src="../assets/js/evac-route.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/evac-route.js'); ?>"></script>
<script src="../assets/js/user-location.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/user-location.js'); ?>"></script>
<script>
(() => {
    const message = document.getElementById('map-message');
    const statusCard = document.querySelector('[data-map-status]');
    // quiet: update the words without the "new message" bounce (location progress, re-routes while walking).
    const say = (text, { quiet = false } = {}) => {
        if (message.textContent === text) return;
        message.textContent = text;
        statusCard.dataset.tone = /^(Walk |Test point: walk)/.test(text) ? 'route' : /couldn't|cannot|No open|Every open|unavailable|off or|away from campus|not be set up|could not load|is rough|Location is off/i.test(text) ? 'warn' : 'info';
        if (quiet) return;
        statusCard.classList.remove('is-new');
        void statusCard.offsetWidth;
        statusCard.classList.add('is-new');
    };
    document.getElementById('print-map').addEventListener('click', () => window.print());

    // Phone app: the map fills the space between the top bar and the tab bar (their heights differ per phone),
    // and the key / safety places open as a sheet from the button under Layers.
    const inApp = document.body.classList.contains('is-app');
    if (inApp) {
        const fit = () => {
            const top = document.querySelector('.app-top'), tabs = document.querySelector('.app-tabbar');
            document.documentElement.style.setProperty('--app-top-h', `${top ? top.offsetHeight : 52}px`);
            document.documentElement.style.setProperty('--app-tabs-h', `${tabs ? tabs.offsetHeight : 64}px`);
        };
        fit();
        window.removeEventListener('resize', window.campusMapFit || (() => {}));
        window.campusMapFit = fit;
        window.addEventListener('resize', fit);
    }
    const placesPanel = document.getElementById('campus-safety-panel');
    const placesButton = document.querySelector('[data-map-places]');
    const scrim = document.querySelector('.campus-sheet-scrim');
    const showPlaces = (open) => {
        placesPanel.classList.toggle('is-open', open);
        placesButton.setAttribute('aria-expanded', String(open));
        scrim.hidden = !open;
        if (open) placesPanel.scrollTop = 0;
    };
    placesButton.addEventListener('click', (event) => { event.stopPropagation(); showPlaces(!placesPanel.classList.contains('is-open')); });
    document.querySelectorAll('[data-map-places-close]').forEach((close) => close.addEventListener('click', () => showPlaces(false)));
    // Picking a place shows it on the map, so get the sheet out of the way.
    placesPanel.addEventListener('click', (event) => { if (inApp && event.target.closest('.safety-row')) showPlaces(false); });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && placesPanel.classList.contains('is-open')) showPlaces(false); });

    // ---------- offline copy (saved on this device by user/offline-sw.js) ----------
    const savedAt = <?php echo time() * 1000; ?>; // when the server made this page
    const offlineBanner = document.querySelector('[data-offline-banner]');
    const offlineChip = document.querySelector('[data-offline-chip]');
    const timeText = (ms) => new Date(ms).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    function showConnection() {
        // A page made minutes ago is the saved copy (opened offline, or the connection was too slow).
        const fromSaved = Date.now() - savedAt > 3 * 60 * 1000;
        const offline = !navigator.onLine;
        offlineBanner.hidden = !offline && !fromSaved;
        if (!offlineBanner.hidden) {
            offlineBanner.innerHTML = `<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 8.8a15 15 0 0 1 20 0M5.5 12.4a10 10 0 0 1 13 0M9 16a5 5 0 0 1 6 0M12 19.5h.01M3 3l18 18"/></svg>`
                + `<span><strong>${offline ? "You're offline." : 'Weak connection.'}</strong> Showing the map saved on this device ${timeText(savedAt)}. Places and danger areas may have changed since then; follow staff instructions.</span>`;
        }
        if (offline || fromSaved) offlineChip.hidden = true;
    }
    async function showSaved(at) {
        if (!navigator.onLine || !window.caches) return;
        const saved = at || (await caches.match('campus_map.php') ? Date.now() : 0);
        offlineChip.hidden = !saved || !offlineBanner.hidden;
        offlineChip.title = 'This map opens on this device even without internet.';
    }
    // Pages are swapped without reloads, so replace the previous page's handlers instead of adding more.
    ['online', 'offline'].forEach((type) => { if (window.campusMapConnection) window.removeEventListener(type, window.campusMapConnection); });
    if (window.campusMapSaved) document.removeEventListener('campus:map-saved', window.campusMapSaved);
    window.campusMapConnection = () => { if (document.body.contains(offlineBanner)) { showConnection(); showSaved(); } };
    window.campusMapSaved = (event) => { if (document.body.contains(offlineChip)) showSaved(event.detail.at); };
    ['online', 'offline'].forEach((type) => window.addEventListener(type, window.campusMapConnection));
    document.addEventListener('campus:map-saved', window.campusMapSaved);
    showConnection();
    if (window.isSecureContext) showSaved().catch(() => {});

    if (!window.L || !window.SafetyMap || !window.EvacRoute) {
        say('The map could not load (no internet?). The list of safety places still works.');
        document.getElementById('campus-map').classList.add('is-offline');
        document.getElementById('find-nearest').disabled = true;
        document.querySelector('[data-map-locate]').hidden = true;
        const testPointButton = document.getElementById('test-point');
        if (testPointButton) testPointButton.disabled = true;
        return;
    }
    const fence = <?php echo $userFence ? json_encode($userFence, $jsonFlags) : 'null'; ?>;
    const pathway = <?php echo $campusPathway ? json_encode($campusPathway, $jsonFlags) : 'null'; ?>;
    const cachedOsmFeatures = <?php echo $savedOsmFeatures ? json_encode($savedOsmFeatures, $jsonFlags) : 'null'; ?>;
    const viewArea = <?php echo $userArea ? json_encode($userArea, JSON_UNESCAPED_SLASHES) : 'null'; ?>;
    const safetyConfig = <?php echo json_encode(safety_client_config(), $jsonFlags); ?>;
    const markers = <?php echo json_encode($safetyMarkers, $jsonFlags); ?>;
    const hazards = <?php echo json_encode($safetyHazards, $jsonFlags); ?>;
    const emergencyActive = <?php echo $mapEmergency['active'] ? 'true' : 'false'; ?>;
    const safety = SafetyMap.create(safetyConfig);
    // Phones (and the app): smaller pins and thinner lines, so the map itself stays visible.
    const compact = document.body.classList.contains('is-app') || window.matchMedia('(max-width: 760px)').matches;
    const w = (weight) => compact ? Math.max(1.5, Math.round(weight * 5.5) / 10) : weight;

    const map = L.map('campus-map', { zoomControl: false, maxZoom: 21 }).setView([12.8797, 121.7740], 5);
    L.control.zoom({ position: 'topleft' }).addTo(map);
    // crossOrigin lets the offline copy keep tiles compactly (see user/offline-sw.js).
    // Map pictures: OpenStreetMap first. If its pictures keep failing while online (some phones and networks),
    // try again without the offline-saving mode, then switch to a second provider (CARTO) so the map isn't blank.
    const osmAttribution = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';
    const tileSources = [
        ['https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 21, maxNativeZoom: 19, crossOrigin: true, attribution: osmAttribution }],
        ['https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 21, maxNativeZoom: 19, attribution: osmAttribution }],
        ['https://{s}.basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}{r}.png', { maxZoom: 21, maxNativeZoom: 20, subdomains: 'abcd', attribution: osmAttribution + ' &copy; <a href="https://carto.com/attributions">CARTO</a>' }],
    ];
    let tileSource = 0, sourceErrors = 0, sourceLoads = 0;
    let tiles = L.tileLayer(...tileSources[0]).addTo(map);
    function watchTiles(layer) {
        layer.on('tileload', () => { sourceLoads++; });
        layer.on('tileerror', () => {
            if (++tileErrors >= 3) drawOfflineBase();
            if (!navigator.onLine || sourceLoads > 0 || ++sourceErrors < 4 || tileSource >= tileSources.length - 1) return;
            map.removeLayer(layer);
            tileSource++;
            sourceErrors = 0;
            tiles = L.tileLayer(...tileSources[tileSource]).addTo(map);
            tiles.setOpacity(mapBoxStyleOpacity());
            watchTiles(tiles);
        });
    }
    // The map must know its real size: in the phone app the screen can still be settling when the map starts,
    // and a map that thinks it's 0 px tall loads no pictures. Redraw whenever its box changes size.
    if (window.ResizeObserver) new ResizeObserver(() => map.invalidateSize()).observe(document.getElementById('campus-map'));
    // Phone app: the map fills exactly the space between whatever is above it (the emergency banner, an offline note)
    // and the tab bar, so its buttons at the bottom are always on screen. Re-fitted when the banner comes or goes.
    function fitAppMap() {
        if (!document.body.classList.contains('is-app')) return;
        const box = document.getElementById('campus-map');
        const tabbar = document.querySelector('.app-tabbar');
        const top = box.getBoundingClientRect().top;
        const bottom = tabbar ? tabbar.getBoundingClientRect().top : (window.visualViewport ? window.visualViewport.height : window.innerHeight);
        const height = Math.max(300, Math.floor(bottom - top - 6));
        if (Math.abs(box.offsetHeight - height) > 2) { box.style.height = `${height}px`; map.invalidateSize(); }
    }
    fitAppMap();
    // The tab bar is added after this script, so fit again once the page is complete.
    if (document.readyState === 'complete') requestAnimationFrame(fitAppMap); else window.addEventListener('load', fitAppMap);
    document.addEventListener('DOMContentLoaded', fitAppMap);
    window.addEventListener('resize', fitAppMap);
    const contentBox = document.querySelector('main.app-content');
    if (contentBox && window.MutationObserver) new MutationObserver(() => requestAnimationFrame(fitAppMap)).observe(contentBox, { childList: true });
    window.addEventListener('load', () => map.invalidateSize());
    map.createPane('maskPane'); map.getPane('maskPane').style.zIndex = 390; map.getPane('maskPane').style.pointerEvents = 'none';
    map.createPane('fencePane'); map.getPane('fencePane').style.zIndex = 395; map.getPane('fencePane').style.pointerEvents = 'none';
    map.createPane('buildingPane'); map.getPane('buildingPane').style.zIndex = 420;
    map.createPane('osmRoutesPane'); map.getPane('osmRoutesPane').style.zIndex = 450;
    map.createPane('hazardPane'); map.getPane('hazardPane').style.zIndex = 460;
    if (viewArea) { map.options.maxBoundsViscosity = 1; map.setMaxBounds(L.latLngBounds(viewArea).pad(0.15)); }
    const groups = {
        dim: L.layerGroup(), fence: L.layerGroup(), buildings: L.featureGroup(), walkways: L.featureGroup(), places: L.featureGroup(), hazards: L.featureGroup(),
    };
    const detailLayer = groups.walkways; // walkways drawn from the saved map data
    const fenceRings = fence ? (fence.type === 'MultiPolygon' ? fence.coordinates.map((polygon) => polygon[0]) : fence.type === 'Polygon' ? [fence.coordinates[0]] : []) : [];
    if (fenceRings.length) {
        // Everything outside the fence is greyed out: a world-sized shape with the campus cut out of it.
        const world = [[-89, -179.9], [-89, 179.9], [89, 179.9], [89, -179.9]];
        const holes = fenceRings.map((ring) => ring.map(([lng, lat]) => [lat, lng]));
        L.polygon([world, ...holes], { pane: 'maskPane', stroke: false, fillColor: '#16151a', fillOpacity: emergencyActive ? 0.5 : 0.42, interactive: false, className: 'campus-outside-mask' }).addTo(groups.dim);
        // The fence: a soft halo, a white edge and the campus colour on top.
        L.geoJSON(fence, { pane: 'fencePane', style: { color: '#b4505a', weight: w(12), opacity: 0.18, fill: false, interactive: false } }).addTo(groups.fence);
        L.geoJSON(fence, { pane: 'fencePane', style: { color: '#ffffff', weight: w(6), opacity: 0.95, fill: false, interactive: false } }).addTo(groups.fence);
        L.geoJSON(fence, { pane: 'fencePane', style: { color: '#b4505a', weight: w(3), opacity: 1, fillColor: '#ffffff', fillOpacity: 0.04, interactive: false } }).addTo(groups.fence);
        // The buffer zone (Profile > Settings, off by default): a band just outside the fence where the phone keeps
        // its last side, so GPS drift doesn't switch you to off campus.
        let showBuffer = false;
        try { showBuffer = localStorage.getItem('cp-map-buffer') === '1'; } catch (_) { /* storage blocked */ }
        if (showBuffer && window.fenceBufferRing) holes.forEach((ring) => L.polygon([fenceBufferRing(ring, <?php echo PRESENCE_FENCE_BUFFER_METRES; ?>), ring], { pane: 'fencePane', color: '#d08a1e', weight: 1.5, opacity: 0.85, dashArray: '6 5', fillColor: '#e0a43a', fillOpacity: 0.22, interactive: false }).addTo(groups.fence));
    }
    if (pathway) {
        L.geoJSON(pathway, { pane: 'osmRoutesPane', style: { color: '#ffffff', weight: w(9), opacity: 1 }, interactive: false }).addTo(detailLayer);
        L.geoJSON(pathway, { pane: 'osmRoutesPane', style: { color: '#1677ff', weight: w(5), opacity: 1 } }).addTo(detailLayer).bindPopup('Campus pathway');
    }

    // Danger areas and safety places.
    const hazardLayers = new Map();
    hazards.forEach((hazard) => hazardLayers.set(hazard.id, safety.hazardLayer(hazard, 'hazardPane').addTo(groups.hazards)));
    const markerLayers = new Map();
    markers.forEach((marker) => {
        const layer = L.marker([marker.lat, marker.lng], { icon: safety.markerIcon(marker, { large: emergencyActive, small: compact }), title: marker.name, riseOnHover: true })
            .bindPopup(safety.popupHtml(marker, { directions: true }), { maxWidth: 260 });
        markerLayers.set(marker.id, layer.addTo(groups.places));
    });

    // ---------- layer settings (saved on this device) ----------
    const LAYER_KEY = 'campus-map-layers-v2'; // v2: new defaults (Night, buildings and walkways off) apply once to everyone
    const defaults = { style: 'night', fence: true, dim: true, buildings: false, walkways: false, places: true, hazards: true };
    let settings = { ...defaults };
    try { settings = { ...defaults, ...JSON.parse(localStorage.getItem(LAYER_KEY) || '{}') }; } catch (_) { /* private mode: defaults */ }
    const mapBoxEl = document.getElementById('campus-map');
    const layersPanel = document.querySelector('[data-map-layers-panel]');
    const layersToggle = document.querySelector('[data-map-layers-toggle]');
    function mapBoxStyleOpacity() { return settings.style === 'plain' ? 0 : 1; }
    function applyLayers() {
        mapBoxEl.dataset.mapStyle = settings.style;
        tiles.setOpacity(mapBoxStyleOpacity());
        for (const [key, group] of Object.entries(groups)) {
            if (settings[key] && !map.hasLayer(group)) group.addTo(map);
            if (!settings[key] && map.hasLayer(group)) map.removeLayer(group);
        }
        layersPanel.querySelectorAll('[data-map-layer]').forEach((input) => { input.checked = !!settings[input.dataset.mapLayer]; });
        layersPanel.querySelectorAll('input[name="campus-map-style"]').forEach((input) => { input.checked = input.value === settings.style; });
    }
    const saveLayers = () => { try { localStorage.setItem(LAYER_KEY, JSON.stringify(settings)); } catch (_) {} };
    layersPanel.addEventListener('change', (event) => {
        const input = event.target;
        if (input.name === 'campus-map-style') settings.style = input.value;
        else if (input.dataset.mapLayer) settings[input.dataset.mapLayer] = input.checked;
        applyLayers();
        saveLayers();
    });
    document.querySelector('[data-map-layers-reset]').addEventListener('click', () => { settings = { ...defaults }; applyLayers(); saveLayers(); });
    const setPanel = (open) => { layersPanel.hidden = !open; layersToggle.setAttribute('aria-expanded', String(open)); };
    layersToggle.addEventListener('click', (event) => { event.stopPropagation(); setPanel(layersPanel.hidden); });
    layersPanel.addEventListener('click', (event) => event.stopPropagation());
    L.DomEvent.disableClickPropagation(document.querySelector('[data-map-layers]'));
    L.DomEvent.disableScrollPropagation(layersPanel);
    map.on('click', () => setPanel(false));
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !layersPanel.hidden) { setPanel(false); layersToggle.focus(); } });
    applyLayers();
    const recenter = () => {
        if (fence) map.flyToBounds(L.geoJSON(fence).getBounds(), { ...campusPadding, duration: 0.6 });
        else if (viewArea) map.flyToBounds(viewArea, { padding: [12, 12], duration: 0.6 });
    };
    // Find a place by name in the list.
    const placeSearch = document.querySelector('[data-place-search]');
    if (placeSearch) placeSearch.addEventListener('input', () => {
        const words = placeSearch.value.trim().toLowerCase();
        let shown = 0;
        document.querySelectorAll('.campus-safety-group').forEach((group) => {
            let inGroup = 0;
            group.querySelectorAll('[data-marker-id]').forEach((row) => {
                const match = !words || row.textContent.toLowerCase().includes(words);
                row.closest('li').hidden = !match;
                if (match) inGroup++;
            });
            group.classList.toggle('is-empty', inGroup === 0);
            shown += inGroup;
        });
        document.querySelector('[data-place-none]').hidden = shown > 0;
    });
    const recenterButton = document.querySelector('[data-map-recenter]');
    L.DomEvent.disableClickPropagation(recenterButton);
    recenterButton.addEventListener('click', recenter);

    const everything = L.featureGroup([...markerLayers.values(), ...hazardLayers.values()]);
    // Open on the campus itself (the fence), so it fills the map; the wider saved area still limits panning.
    // Room at the top for the status card and at the bottom for the Route to safety button.
    const campusPadding = compact ? { paddingTopLeft: [10, 46], paddingBottomRight: [10, 96] } : { paddingTopLeft: [30, 64], paddingBottomRight: [30, 84] };
    if (fence) map.fitBounds(L.geoJSON(fence).getBounds(), campusPadding);
    else if (viewArea) map.fitBounds(viewArea, { padding: [12, 12] });
    else if (everything.getLayers().length) map.fitBounds(everything.getBounds(), { padding: [40, 40], maxZoom: 18 });

    // List ↔ map.
    document.querySelectorAll('[data-marker-id]').forEach((row) => row.addEventListener('click', () => {
        const layer = markerLayers.get(Number(row.dataset.markerId));
        if (!layer) return;
        if (!settings.places) { settings.places = true; applyLayers(); saveLayers(); }
        if (!groups.places.hasLayer(layer)) groups.places.addLayer(layer);
        map.flyTo(layer.getLatLng(), Math.max(map.getZoom(), 18), { duration: 0.6 });
        layer.openPopup();
        if (window.matchMedia('(max-width: 900px)').matches) document.getElementById('campus-map').scrollIntoView({ behavior: 'smooth', block: 'center' });
    }));
    document.querySelectorAll('[data-hazard-id]').forEach((row) => row.addEventListener('click', () => {
        const layer = hazardLayers.get(Number(row.dataset.hazardId));
        if (!layer) return;
        if (!settings.hazards) { settings.hazards = true; applyLayers(); saveLayers(); }
        map.flyToBounds(layer.getBounds(), { padding: [60, 60], maxZoom: 18, duration: 0.6 });
        layer.openTooltip(layer.getBounds().getCenter());
    }));
    document.querySelectorAll('[data-type-filter]').forEach((chip) => chip.addEventListener('click', () => {
        const on = chip.getAttribute('aria-pressed') !== 'true';
        chip.setAttribute('aria-pressed', String(on));
        const type = chip.dataset.typeFilter;
        markers.filter((marker) => marker.type === type).forEach((marker) => {
            const layer = markerLayers.get(marker.id);
            if (on) groups.places.addLayer(layer); else groups.places.removeLayer(layer);
        });
        const group = document.querySelector(`[data-type-group="${type}"]`);
        if (group) group.hidden = !on;
    }));

    // ---------- walkways: the saved copy when there is one, otherwise live from OpenStreetMap ----------
    // They are drawn only outside an emergency (to keep the emergency map calm), but always used for routes.
    const walkData = (() => {
        if (cachedOsmFeatures) return Promise.resolve(cachedOsmFeatures);
        const ring = fence && fence.coordinates && fence.coordinates[0];
        if (!ring) return Promise.resolve(null);
        const polygon = ring.map(([lng, lat]) => `${lat} ${lng}`).join(' ');
        const query = `[out:json][timeout:25];(way[building](poly:"${polygon}");way[highway~"^(footway|path|pedestrian|steps|cycleway|track|residential|service|unclassified|living_street|road|tertiary|tertiary_link|secondary|secondary_link|primary|primary_link)$"](poly:"${polygon}"););out geom;`;
        return (async () => {
            for (const endpoint of ['https://overpass-api.de/api/interpreter', 'https://overpass.private.coffee/api/interpreter', 'https://maps.mail.ru/osm/tools/overpass/api/interpreter']) {
                try {
                    const response = await fetch(endpoint, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' }, body: `data=${encodeURIComponent(query)}` });
                    if (response.ok) return EvacRoute.featuresFromOverpass((await response.json()).elements);
                } catch (_) { /* Try the next public Overpass instance. */ }
            }
            return null;
        })();
    })().catch(() => null);

    function drawDetails(featureCollection) {
        const buildingRings = [], ways = [];
        (featureCollection.features || []).forEach((feature) => {
            const tags = feature.properties || {}, geometry = feature.geometry || {};
            if (tags.building && geometry.type === 'Polygon') {
                const points = geometry.coordinates[0].map(([lng, lat]) => [lat, lng]);
                buildingRings.push(points);
                const building = L.polygon(points, { pane: 'buildingPane', color: '#c9874a', weight: 1.2, fillColor: '#f2c48d', fillOpacity: 0.55, className: 'campus-building' }).addTo(groups.buildings);
                building.on('click', (event) => { if (!routeMode && !testPin) L.popup().setLatLng(event.latlng).setContent(SafetyMap.esc(tags.name || 'Building')).openOn(map); });
            } else if (tags.highway && geometry.type === 'LineString') {
                ways.push({ tags, points: geometry.coordinates.map(([lng, lat]) => [lat, lng]) });
            }
        });
        const insideBuilding = ([lat, lng]) => buildingRings.some((buildingRing) => {
            let inside = false;
            for (let i = 0, j = buildingRing.length - 1; i < buildingRing.length; j = i++) {
                const [yi, xi] = buildingRing[i], [yj, xj] = buildingRing[j];
                if (((xi > lng) !== (xj > lng)) && lat < (yj - yi) * (lng - xi) / (xj - xi) + yi) inside = !inside;
            }
            return inside;
        });
        ways.forEach(({ tags, points }) => {
            const isPath = /^(footway|path|pedestrian|steps|cycleway|track)$/.test(tags.highway);
            for (let i = 1; i < points.length; i++) {
                const segment = [points[i - 1], points[i]];
                const samples = [0.2, 0.4, 0.5, 0.6, 0.8].map((t) => [segment[0][0] + (segment[1][0] - segment[0][0]) * t, segment[0][1] + (segment[1][1] - segment[0][1]) * t]);
                const covered = samples.some(insideBuilding);
                L.polyline(segment, { pane: 'osmRoutesPane', color: covered ? '#00d9ff' : '#ffffff', weight: w(covered ? (isPath ? 11 : 12) : (isPath ? 7 : 8)), opacity: 1, interactive: false }).addTo(detailLayer);
                if (covered) L.polyline(segment, { pane: 'osmRoutesPane', color: '#ffffff', weight: w(isPath ? 8 : 9), opacity: 1, interactive: false }).addTo(detailLayer);
                L.polyline(segment, { pane: 'osmRoutesPane', color: covered ? '#082b55' : '#008cff', weight: w(covered ? 5 : (isPath ? 4 : 5)), opacity: 1, dashArray: isPath && !covered ? (compact ? '5 4' : '8 5') : null })
                    .bindPopup(SafetyMap.esc(tags.name || 'Path')).addTo(detailLayer);
            }
        });
    }
    walkData.then((featureCollection) => { if (featureCollection && !emergencyActive) drawDetails(featureCollection); });

    // Without map pictures (offline and not saved yet), draw the saved buildings and walkways plainly
    // so the campus is still recognisable. Outside an emergency they are already drawn in colour.
    let offlineBaseDrawn = false, tileErrors = 0;
    function drawOfflineBase() {
        if (offlineBaseDrawn) return;
        offlineBaseDrawn = true;
        document.getElementById('campus-map').classList.add('is-offline-base');
        if (!emergencyActive) return;
        walkData.then((featureCollection) => {
            (featureCollection && featureCollection.features || []).forEach((feature) => {
                const tags = feature.properties || {}, geometry = feature.geometry || {};
                if (tags.building && geometry.type === 'Polygon') {
                    L.polygon(geometry.coordinates[0].map(([lng, lat]) => [lat, lng]), { color: '#a99f92', weight: 1, fillColor: '#d6cfc4', fillOpacity: 0.9, interactive: false }).addTo(map);
                } else if (tags.highway && geometry.type === 'LineString') {
                    L.polyline(geometry.coordinates.map(([lng, lat]) => [lat, lng]), { pane: 'osmRoutesPane', color: '#ffffff', weight: 5, opacity: 1, interactive: false }).addTo(map);
                }
            });
        });
    }
    watchTiles(tiles);
    if (!navigator.onLine) drawOfflineBase();

    // ---------- route to safety, computed on this device only ----------
    map.createPane('routePane'); map.getPane('routePane').style.zIndex = 470;
    const routeLayer = L.layerGroup().addTo(map);
    const routeButton = document.getElementById('find-nearest'), clearButton = document.getElementById('clear-route');
    const mapBox = document.getElementById('campus-map');
    let routeMode = false; // while on, tapping the map routes from the tapped spot
    const testButton = document.getElementById('test-point');
    let testPin = null; // the draggable practice pin, while test mode is on
    let routeRequest = 0; // ignores older results when the pin moves again before a route is ready
    let destination = null; // a place picked with "Directions"; null routes to the nearest open safe place
    const FAR_FROM_CAMPUS = 2000;
    // Routes are drawn only from inside the campus fence (the walkways stop at it); no fence saved: within 2 km.
    const insideCampus = (latlng) => fenceRings.length
        ? fenceRings.some((ring) => {
            let inside = false;
            for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
                const [xi, yi] = ring[i], [xj, yj] = ring[j];
                if (((yi > latlng.lat) !== (yj > latlng.lat)) && latlng.lng < (xj - xi) * (latlng.lat - yi) / (yj - yi) + xi) inside = !inside;
            }
            return inside;
        })
        : !markers.length || Math.min(...markers.map((marker) => latlng.distanceTo([marker.lat, marker.lng]))) <= FAR_FROM_CAMPUS;

    function showDistances(here) {
        markers.forEach((marker) => {
            const label = document.querySelector(`[data-distance-for="${marker.id}"]`);
            if (label) label.textContent = `${safety.distanceText(here.distanceTo([marker.lat, marker.lng]))} away`;
        });
    }
    const routeTools = document.querySelector('[data-route-tools]');
    const pickButton = document.querySelector('[data-route-pick]');
    let picking = false; // "Not my location": the next tap on the map is where the person is
    function setRouteMode(on) {
        routeMode = on;
        routeTools.hidden = !on || !!testPin;
        routeButton.hidden = on && !testPin;
        if (testButton) testButton.hidden = on && !testPin;
        if (!on) setPicking(false);
    }
    function setPicking(on) {
        picking = on;
        mapBox.classList.toggle('is-picking', on);
        pickButton.setAttribute('aria-pressed', String(on));
    }
    // live: the start is the phone's own location (the blue dot marks it). follow: a re-route as the person walks,
    // which keeps the view and the message steady.
    async function routeFrom(here, { test = false, live = false, follow = false } = {}) {
        const request = ++routeRequest;
        const plan = EvacRoute.planFromMarkers(markers);
        if (destination) plan.targets = [{ id: destination.id, marker: destination, point: [destination.lat, destination.lng] }];
        setRouteMode(true);
        showDistances(here);
        if (!plan.targets.length) { routeLayer.clearLayers(); say('No open assembly point or shelter is listed right now. Follow staff instructions.'); return; }
        if (!follow) say('Finding the safest walking route…');
        const featureCollection = await walkData;
        if (request !== routeRequest) return;
        const lines = EvacRoute.linesFromFeatures(featureCollection, pathway);
        const buildings = EvacRoute.buildingsFromFeatures(featureCollection);
        const result = EvacRoute.create({ lines, hazards, blocked: plan.blocked, buildings, boundary: fence }).route([here.lat, here.lng], plan.targets);
        if (!result) { routeLayer.clearLayers(); say(destination ? `${destination.name} is inside a danger area right now. Choose another place or follow staff instructions.` : 'Every open safe place is inside a danger area right now. Follow staff instructions.'); return; }
        EvacRoute.draw(routeLayer, result, 'routePane', { start: !live });
        const name = result.target.marker.name;
        const nearestText = destination ? `${name} is` : `The nearest open safe place is ${name},`;
        if (result.noRoute) {
            // Never guess a line through buildings: point people to the map and to staff instead.
            const target = markerLayers.get(result.target.marker.id);
            const focus = [here, result.target.point].concat(result.nearestWalkway ? [result.nearestWalkway] : []);
            if (!test && !follow) map.fitBounds(L.latLngBounds(focus), { padding: [70, 70], maxZoom: 18 });
            if (target) target.addTo(map);
            if (test) { say(`Test point: no mapped walking route from this spot. ${nearestText} about ${EvacRoute.describe(result).distance} away${result.nearestWalkway ? '; the grey dot is the nearest mapped path' : ''}. Drag the pin to try another spot.`); return; }
            say(`We couldn't find a mapped walking route from here. ${nearestText} about ${EvacRoute.describe(result).distance} away${result.nearestWalkway ? '; the grey dot is the nearest mapped path' : ''}. Follow signs and staff instructions.`);
            return;
        }
        const target = markerLayers.get(result.target.marker.id);
        if (target) { target.addTo(map); if (!test && !follow) target.openPopup(); }
        // A moving test pin (or a person walking) keeps the view still unless the route runs off screen.
        const routeBounds = L.latLngBounds(result.path);
        if ((!test && !follow) || !map.getBounds().contains(routeBounds)) map.fitBounds(routeBounds, { padding: [70, 70], maxZoom: 18 });
        const summary = EvacRoute.describe(result);
        if (test) { say(`Test point: walk ${summary.distance} (about ${summary.minutes} min) to ${name}.${result.avoided ? ' The route goes around danger areas.' : ''} Drag the pin or tap the map to try another spot.`); return; }
        const rough = live ? locator.last() : null;
        const tail = !live ? ' Wrong start? Press Not my location and tap where you are.'
            : rough && rough.accuracy > 50 ? ` Your location is rough (within about ${Math.round(rough.accuracy)} m): if the start looks wrong, press Not my location and tap where you are.`
            : ' The route updates as you walk.';
        say(`Walk ${summary.distance} (about ${summary.minutes} min) to ${name}.${result.avoided ? ' The route goes around danger areas.' : ''}${tail}`, { quiet: follow });
    }

    // ---------- test point: a draggable practice pin ----------
    const testIcon = L.divIcon({ className: 'route-test-pin', html: '<span><b>Test</b></span>', iconSize: [34, 34], iconAnchor: [17, 41] });
    function stopTest() {
        if (!testPin) return;
        map.removeLayer(testPin);
        testPin = null;
        testButton.setAttribute('aria-pressed', 'false');
        testButton.querySelector('[data-test-label]').textContent = 'Test point';
    }
    function startTest() {
        // Start in the middle of the view when that is on campus, otherwise in the middle of campus.
        let start = map.getCenter();
        const campus = fence ? L.geoJSON(fence).getBounds() : (viewArea ? L.latLngBounds(viewArea) : null);
        if (campus && !campus.contains(start)) start = campus.getCenter();
        testPin = L.marker(start, { icon: testIcon, draggable: true, autoPan: true, zIndexOffset: 1000, title: 'Test point: drag to move' }).addTo(map);
        testPin.on('dragend', () => routeFrom(testPin.getLatLng(), { test: true }));
        testButton.setAttribute('aria-pressed', 'true');
        testButton.querySelector('[data-test-label]').textContent = 'Stop test';
        routeFrom(start, { test: true });
    }
    if (testButton) testButton.addEventListener('click', () => {
        following = false;
        if (!testPin) { startTest(); return; }
        stopTest();
        routeRequest++;
        routeLayer.clearLayers();
        setRouteMode(false);
        say('Test stopped.');
    });

    // ---------- live location: blue dot with a facing beam, refined as GPS locks on ----------
    // The first reading on a phone often comes from Wi-Fi or cell towers (tens to hundreds of metres off), so
    // positions are watched and the route waits briefly for a precise fix, then follows the person as they walk.
    window.campusMapLocator?.stop(); // a previous visit to this page (pages swap in place)
    const locator = window.UserLocation && navigator.geolocation ? UserLocation.create(map) : null;
    window.campusMapLocator = locator;
    const locateButton = document.querySelector('[data-map-locate]');
    let following = false, followedFrom = null, lastFollow = 0;
    const within = (fix) => `within about ${Math.round(fix.accuracy)} m`;
    const locationProblem = (error) => error && error.code === 1
        ? 'Location is off for Campus Presence. Turn it on in your phone or browser settings, or tap the map where you are.'
        : 'Your location is off or unavailable. Tap the map where you are to see a route.';
    const setLocating = (on) => locateButton.setAttribute('aria-pressed', String(on));
    function stopLocating() {
        following = false;
        locator?.stop();
        setLocating(false);
    }
    locator?.onFix((fix) => {
        // Re-route after real movement only, with a usable fix, at most every few seconds.
        if (!following || testPin || fix.accuracy > 50) return;
        if (followedFrom && fix.latlng.distanceTo(followedFrom) < 12) return;
        if (Date.now() - lastFollow < 3000) return;
        lastFollow = Date.now();
        followedFrom = fix.latlng;
        // Walked out through the gate: the route ends there.
        if (!insideCampus(fix.latlng)) { stopLocating(); routeRequest++; routeLayer.clearLayers(); setRouteMode(false); say('You left the campus, so the route was cleared. Directions work inside the campus fence only.'); return; }
        routeFrom(fix.latlng, { live: true, follow: true });
    });

    L.DomEvent.disableClickPropagation(locateButton);
    locateButton.hidden = !locator;
    locateButton.addEventListener('click', () => {
        if (locator.watching()) { stopLocating(); say(routeMode ? 'Stopped following your location. The route stays on the map.' : 'Stopped showing your location.'); return; }
        setLocating(true);
        say('Finding your location…');
        locator.locate({ good: 30, wait: 6000, progress: (fix) => say(`Getting a precise location… (${within(fix)})`, { quiet: true }) }).then((fix) => {
            map.setView(fix.latlng, Math.max(map.getZoom(), 18));
            say(fix.accuracy > 100
                ? `Your location is rough (${within(fix)}). Go outdoors, or turn on Precise location for this app, for a better fix.`
                : `You are here (${within(fix)}). The blue beam shows which way you're facing.`);
        }, (error) => { stopLocating(); say(locationProblem(error)); });
    });

    routeButton.addEventListener('click', () => startLiveRoute());
    // to: a place from its "Directions" button; none: the nearest open safe place.
    function startLiveRoute(to = null) {
        destination = to;
        stopTest();
        setPicking(false);
        if (!locator) { setRouteMode(true); setPicking(true); say('This browser cannot share your location. Tap the map where you are.'); return; }
        routeButton.disabled = true;
        setLocating(true);
        say('Finding your location…');
        locator.locate({ good: 25, wait: 8000, progress: (fix) => say(`Getting a precise location… (${within(fix)})`, { quiet: true }) }).then((fix) => {
            routeButton.disabled = false;
            const here = fix.latlng;
            // Paths are shown only to someone inside the campus fence.
            if (!insideCampus(here)) {
                stopLocating();
                routeRequest++;
                routeLayer.clearLayers();
                setRouteMode(false);
                say(`You're outside the campus, so no path is shown. Directions${destination ? ` to ${destination.name}` : ''} work once you're inside the campus fence.`);
                return;
            }
            following = true;
            followedFrom = here;
            lastFollow = Date.now();
            routeFrom(here, { live: true });
        }, (error) => {
            routeButton.disabled = false;
            stopLocating();
            setRouteMode(true);
            setPicking(true);
            say(locationProblem(error));
        });
    }
    document.querySelector('[data-route-relocate]').addEventListener('click', () => { stopLocating(); routeRequest++; startLiveRoute(destination); });
    pickButton.addEventListener('click', () => {
        setPicking(!picking);
        say(picking ? 'Tap the map where you are. The route will start from there.' : 'Using your location again when you press Relocate me.');
    });
    document.querySelector('[data-route-clear]').addEventListener('click', () => clearButton.click());
    // The emergency banner's "Route to safety" (on this page), and arriving with ?route=1 from another page.
    document.addEventListener('click', (event) => { if (event.target.closest('[data-route-to-safety]')) { event.preventDefault(); startLiveRoute(); } });
    // "Directions" in a place's popup: a walking route to that place, from where the person is on campus.
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-directions-to]');
        if (!button) return;
        const place = markers.find((marker) => String(marker.id) === button.dataset.directionsTo);
        if (!place) return;
        map.closePopup();
        startLiveRoute(place);
    });
    // During an emergency (or when sent here to be routed) find the person and show their route straight away.
    if (markers.length && (emergencyActive || new URLSearchParams(location.search).has('route'))) setTimeout(() => { if (!routeMode && !testPin) startLiveRoute(); }, 400);
    map.on('click', (event) => {
        if (testPin) { testPin.setLatLng(event.latlng); routeFrom(event.latlng, { test: true }); return; }
        // "Not my location" (or no location): the tapped spot is where they are; it replaces the live start.
        if (picking) {
            if (!insideCampus(event.latlng)) { say('Tap a spot inside the campus fence. Paths are shown only on campus.'); return; }
            following = false; locator?.stop(); setLocating(false); setPicking(false); routeFrom(event.latlng);
        }
    });
    clearButton.addEventListener('click', () => {
        stopLocating();
        stopTest();
        routeRequest++;
        routeLayer.clearLayers();
        destination = null;
        setRouteMode(false);
        say('Route cleared.');
    });
})();
</script>
<?php require __DIR__ . '/../includes/user_layout_end.php'; ?>
