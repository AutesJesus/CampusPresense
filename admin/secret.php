<?php
// Map Studio (Beta): draw our own campus map layer inside the campus fence, with indoor floors that show when
// zoomed in. Hidden page reached from the unlocked Advanced database settings. See includes/custom_map.php.
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/data_reset.php';
require_once __DIR__ . '/../includes/custom_map.php';
require_once __DIR__ . '/../includes/occupancy.php';
require_admin();
$savingMap = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'save_map';
require_permission('backup.manage', $savingMap); // a refused save gets a JSON answer, not a page
$adminId = (int) current_admin()['id'];

// Saving needs the same permission but not a fresh unlock, so a long drawing session isn't lost when it times out.
if ($savingMap) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    [$doc, $error] = custom_map_clean(json_decode((string) ($_POST['doc'] ?? ''), true), custom_map_bounds($conn));
    $version = null;
    if (!$error) [$version, $error] = custom_map_save($conn, $doc, (int) ($_POST['version'] ?? -1), $adminId);
    if ($error) {
        http_response_code(str_starts_with($error, 'Someone saved') ? 409 : 422);
        echo json_encode(['ok' => false, 'message' => $error]);
        exit;
    }
    $shapes = array_sum(array_map(static fn($layer) => count($layer['features']), $doc['layers']));
    admin_audit_log($conn, 'custom_map_saved', 'admin', $adminId, ['version' => $version, 'layers' => count($doc['layers']), 'shapes' => $shapes]);
    echo json_encode(['ok' => true, 'version' => $version, 'savedAt' => date('g:i A')]);
    exit;
}

// Testing view: everyone inside and outside campus right now, and why (scan or phone). Needs the unlock; opening
// the panel is recorded in the audit log (refreshes are not).
if (isset($_GET['people'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    if (!data_reset_unlocked($adminId)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Unlock Advanced database settings again to see this.']);
        exit;
    }
    $people = campus_presence_people($conn);
    if (($_GET['opened'] ?? '') === '1') admin_audit_log($conn, 'presence_people_viewed', 'admin', $adminId, ['people' => count($people)]);
    $inside = count(array_filter($people, static fn($p) => $p['inside']));
    echo json_encode(['ok' => true, 'people' => $people, 'inside' => $inside, 'outside' => count($people) - $inside, 'at' => date('g:i:s A')]);
    exit;
}

if (!data_reset_unlocked($adminId)) {
    flash('error', 'Unlock Advanced database settings first.');
    redirect('backup.php#reset');
}

$saved = custom_map_load($conn);
$fence = campus_fence_ring($conn);
$setup = $conn->query('SELECT osm_features_geojson FROM campus_geofences WHERE id = 1')->fetch_assoc();
$osm = json_decode((string) ($setup['osm_features_geojson'] ?? ''), true);
$config = [
    'doc' => $saved['doc'],
    'version' => $saved['version'],
    'savedNote' => $saved['updatedAt'] ? 'Saved ' . friendly_time($saved['updatedAt']) . ($saved['updatedBy'] ? ' by ' . $saved['updatedBy'] : '') : 'Not saved yet',
    'types' => CUSTOM_MAP_TYPES,
    'fence' => $fence,
    'buildings' => array_map(static fn($b) => ['name' => $b['name'], 'polygon' => $b['polygon']], occupancy_buildings($conn)),
    'osm' => is_array($osm['features'] ?? null) ? $osm['features'] : [],
    'zoom' => ['min' => CUSTOM_MAP_MIN_ZOOM, 'max' => CUSTOM_MAP_MAX_ZOOM],
    'csrf' => csrf_token(),
];

$activeNav = 'backup';
$pageTitle = 'Map Studio | Campus Presense';
$pageHeading = 'Map Studio';
$layoutHead = page_head_leaflet('../', true);
require __DIR__ . '/../includes/admin_layout_start.php';
$svg = static fn(string $path): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $path . '</svg>';
$tools = [
    ['select', 'Select (V) · Shift+click or Shift+drag for more', 'V', '<path d="M5 3l14 8-6.5 1.8L10 19z"/>'],
    ['move', 'Move (M)', 'M', '<path d="M12 3v18M3 12h18M12 3 9.5 5.5M12 3l2.5 2.5M12 21l-2.5-2.5M12 21l2.5-2.5M3 12l2.5-2.5M3 12l2.5 2.5M21 12l-2.5-2.5M21 12l-2.5 2.5"/>'],
    ['rotate', 'Rotate (RO) · drag the handle or type an angle', 'RO', '<path d="M20 12a8 8 0 1 1-2.4-5.7"/><path d="M20 4v5h-5"/>'],
    ['scale', 'Scale (SC) · drag the handle or type a factor', 'SC', '<rect x="3" y="11" width="10" height="10" rx="1"/><path d="M13 3h8v8M21 3l-9 9"/>'],
    ['area', 'Area (P) · click corners or type @length<angle', 'P', '<path d="M5 9l7-5 7 5-2.7 10H7.7z"/><circle cx="12" cy="4" r="1.3"/><circle cx="5" cy="9" r="1.3"/><circle cx="19" cy="9" r="1.3"/>'],
    ['rect', 'Rectangle (REC) · drag, or type width,height', 'REC', '<rect x="4" y="6" width="16" height="12" rx="1"/>'],
    ['line', 'Line (L) · click points or type @length<angle', 'L', '<path d="M4 18l6-9 5 5 5-8"/>'],
    ['point', 'Point (PO)', 'PO', '<path d="M12 21s-6-5.5-6-11a6 6 0 0 1 12 0c0 5.5-6 11-6 11z"/><circle cx="12" cy="10" r="2.2"/>'],
    ['label', 'Text (T)', 'T', '<path d="M5 6h14M12 6v13M9 19h6"/>'],
    ['measure', 'Measure distance, angle and area (DI)', 'DI', '<path d="M3 17 17 3l4 4L7 21z"/><path d="m7 13 2 2M10 10l2 2M13 7l2 2"/>'],
    ['erase', 'Erase (E)', 'E', '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>'],
];
?>
<div class="ms" data-map-studio>
    <header class="ms-bar">
        <div class="ms-title"><h3>Map Studio</h3><span class="ms-beta">Beta</span><span class="ms-status" data-ms-status><?php echo e($config['savedNote']); ?></span></div>
        <div class="ms-actions">
            <button type="button" class="ms-icon-btn" data-ms-undo title="Undo (Ctrl+Z)" aria-label="Undo" disabled><?php echo $svg('<path d="M9 14 4 9l5-5M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>'); ?></button>
            <button type="button" class="ms-icon-btn" data-ms-redo title="Redo (Ctrl+Y)" aria-label="Redo" disabled><?php echo $svg('<path d="m15 14 5-5-5-5M20 9H9.5a5.5 5.5 0 0 0 0 11H13"/>'); ?></button>
            <span class="ms-sep" aria-hidden="true"></span>
            <button type="button" class="ms-btn" data-ms-people title="Testing: everyone inside and outside campus right now, and why"><?php echo $svg('<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"/>'); ?><span>In / out</span></button>
            <button type="button" class="ms-btn" data-ms-preview aria-pressed="false" title="See the map as people will (zoom rules and floors)"><?php echo $svg('<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>'); ?><span>Preview</span></button>
            <label class="ms-btn" title="Import a GeoJSON file or a Map Studio export"><?php echo $svg('<path d="M12 15V3M7 8l5-5 5 5M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"/>'); ?><span>Import</span><input type="file" accept=".json,.geojson,application/json,application/geo+json" data-ms-import hidden></label>
            <button type="button" class="ms-btn" data-ms-export title="Download the map as GeoJSON"><?php echo $svg('<path d="M12 3v12M7 10l5 5 5-5M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"/>'); ?><span>Export</span></button>
            <button type="button" class="btn btn-sm ms-save" data-ms-save title="Save (Ctrl+S)"><?php echo $svg('<path d="M5 3h11l3 3v13a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M8 3v5h7V3M7 21v-7h10v7"/>'); ?><span>Save</span></button>
        </div>
    </header>
    <div class="ms-body">
        <nav class="ms-tools" role="toolbar" aria-label="Tools" aria-orientation="vertical">
            <?php foreach ($tools as [$key, $label, $keyName, $icon]): ?>
            <button type="button" data-ms-tool="<?php echo $key; ?>" title="<?php echo e($label); ?>" aria-label="<?php echo e($label); ?>" aria-pressed="<?php echo $key === 'select' ? 'true' : 'false'; ?>"><?php echo $svg($icon); ?><kbd><?php echo $keyName; ?></kbd></button>
            <?php endforeach; ?>
            <span class="ms-tools-sep" aria-hidden="true"></span>
            <button type="button" data-ms-fill-fence title="Add the whole fenced area as Campus ground" aria-label="Fill the fenced area"><?php echo $svg('<path d="M4 8l4-4h8l4 4v8l-4 4H8l-4-4z" stroke-dasharray="3 2"/><path d="M8 12h8M12 8v8"/>'); ?></button>
            <button type="button" data-ms-fit title="Zoom to the fence" aria-label="Zoom to the fence"><?php echo $svg('<path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/>'); ?></button>
        </nav>
        <div class="ms-stage">
            <div class="ms-canvas">
            <div class="ms-hint" data-ms-hint hidden></div>
            <div id="ms-map" class="ms-map" aria-label="Map Studio canvas"></div>
            <div class="ms-base" role="group" aria-label="Background">
                <?php foreach (['satellite' => 'Satellite', 'street' => 'Street', 'plain' => 'Plain'] as $key => $label): ?>
                <button type="button" data-ms-base="<?php echo $key; ?>" aria-pressed="<?php echo $key === 'satellite' ? 'true' : 'false'; ?>"><?php echo e($label); ?></button>
                <?php endforeach; ?>
                <label class="ms-base-fade" title="Background strength"><span class="visually-hidden">Background strength</span><input type="range" min="0.1" max="1" step="0.05" value="0.85" data-ms-base-fade></label>
                <label class="ms-base-mask" title="Dim everything outside the fence"><input type="checkbox" data-ms-mask checked><span>Dim outside</span></label>
            </div>
            <div class="ms-floorbar" data-ms-floorbar hidden></div>
            </div>
            <div class="ms-statusbar">
                <div class="ms-cmd">
                    <span class="ms-cmd-log" data-ms-log aria-live="polite"></span>
                    <label class="ms-cmd-line"><span data-ms-prompt>Command:</span><input type="text" data-ms-cmd autocomplete="off" autocapitalize="characters" spellcheck="false" aria-label="Command line" placeholder="Type a command, e.g. REC, L, RO, AR"></label>
                    <ul class="ms-cmd-suggest" data-ms-suggest hidden></ul>
                </div>
                <div class="ms-toggles" role="group" aria-label="Drawing aids">
                    <button type="button" data-ms-toggle="snap" aria-pressed="true" title="Snap to corners and edges (F3)">SNAP</button>
                    <button type="button" data-ms-toggle="ortho" aria-pressed="false" title="Straight lines at 90° (F8)">ORTHO</button>
                    <button type="button" data-ms-toggle="grid" aria-pressed="false" title="Snap to a grid (F7)">GRID</button>
                    <select data-ms-grid-size aria-label="Grid size" title="Grid size">
                        <?php foreach (['0.25', '0.5', '1', '2', '5', '10'] as $size): ?><option value="<?php echo $size; ?>"<?php echo $size === '1' ? ' selected' : ''; ?>><?php echo $size; ?> m</option><?php endforeach; ?>
                    </select>
                </div>
                <div class="ms-readouts"><span data-ms-readout-extra></span><span data-ms-readout></span></div>
            </div>
        </div>
        <aside class="ms-panel" aria-label="Layers and shape">
            <div class="ms-tabs" role="tablist">
                <button type="button" role="tab" aria-selected="true" data-ms-tab="layers">Layers</button>
                <button type="button" role="tab" aria-selected="false" data-ms-tab="shape">Shape</button>
                <button type="button" role="tab" aria-selected="false" data-ms-tab="start">Start from</button>
            </div>
            <section class="ms-pane" data-ms-pane="layers"></section>
            <section class="ms-pane" data-ms-pane="shape" hidden></section>
            <section class="ms-pane" data-ms-pane="start" hidden></section>
        </aside>
    </div>
    <div class="ms-toast" data-ms-toast role="status" aria-live="polite" hidden></div>
    <dialog class="ms-people" data-ms-people-dialog aria-labelledby="ms-people-title">
        <header class="ms-people-head">
            <div><h3 id="ms-people-title">Who is inside and outside <span class="ms-beta">Testing</span></h3><p>Same rule as the dashboard counts: the newest gate scan or phone reading wins. <span data-ms-people-at></span></p></div>
            <button type="button" class="ms-icon-btn" data-ms-people-close aria-label="Close" title="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </header>
        <div class="ms-people-tools">
            <div class="ms-people-tabs" role="group" aria-label="Show">
                <button type="button" data-ms-people-filter="all" aria-pressed="true">All <b data-ms-count="all">0</b></button>
                <button type="button" data-ms-people-filter="inside" aria-pressed="false">Inside <b data-ms-count="inside">0</b></button>
                <button type="button" data-ms-people-filter="outside" aria-pressed="false">Outside <b data-ms-count="outside">0</b></button>
            </div>
            <label class="ms-people-search"><span class="visually-hidden">Search people</span><input type="search" placeholder="Search name, ID or department" data-ms-people-search></label>
            <select data-ms-people-source aria-label="Decided by">
                <option value="">Any reason</option><option value="scan">Gate scan</option><option value="phone">Phone</option><option value="expired">Old scan (expired)</option><option value="none">No records</option>
            </select>
            <label class="ms-people-auto"><input type="checkbox" data-ms-people-auto> Refresh every 15 s</label>
            <button type="button" class="ms-btn" data-ms-people-refresh>Refresh</button>
        </div>
        <div class="ms-people-list" data-ms-people-list aria-live="polite"></div>
        <p class="ms-people-foot">Admins only; opening this view is recorded in Admin Audit. "Phone" means the person turned on <em>Count me on campus</em> in app 1.7+: only inside or outside is known, never a location.</p>
    </dialog>
</div>
<script type="application/json" id="ms-config"><?php echo json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
<script src="../assets/vendor/leaflet/leaflet.js"></script>
<script src="../assets/vendor/leaflet-draw/leaflet.draw.js"></script>
<script src="../assets/js/custom-map.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/custom-map.js'); ?>"></script>
<script src="../assets/js/map-studio.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/map-studio.js'); ?>"></script>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
