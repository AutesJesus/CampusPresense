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
    ['select', 'Select and edit points', 'V', '<path d="M5 3l14 8-6.5 1.8L10 19z"/>'],
    ['move', 'Move a shape', 'M', '<path d="M12 3v18M3 12h18M12 3 9.5 5.5M12 3l2.5 2.5M12 21l-2.5-2.5M12 21l2.5-2.5M3 12l2.5-2.5M3 12l2.5 2.5M21 12l-2.5-2.5M21 12l-2.5 2.5"/>'],
    ['area', 'Draw an area', 'P', '<path d="M5 9l7-5 7 5-2.7 10H7.7z"/><circle cx="12" cy="4" r="1.3"/><circle cx="5" cy="9" r="1.3"/><circle cx="19" cy="9" r="1.3"/>'],
    ['rect', 'Draw a rectangle', 'R', '<rect x="4" y="6" width="16" height="12" rx="1"/>'],
    ['line', 'Draw a line', 'L', '<path d="M4 18l6-9 5 5 5-8"/>'],
    ['point', 'Place a point', 'K', '<path d="M12 21s-6-5.5-6-11a6 6 0 0 1 12 0c0 5.5-6 11-6 11z"/><circle cx="12" cy="10" r="2.2"/>'],
    ['label', 'Add a text label', 'T', '<path d="M5 6h14M12 6v13M9 19h6"/>'],
    ['erase', 'Delete shapes by clicking', 'E', '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>'],
];
?>
<div class="ms" data-map-studio>
    <header class="ms-bar">
        <div class="ms-title"><h3>Map Studio</h3><span class="ms-beta">Beta</span><span class="ms-status" data-ms-status><?php echo e($config['savedNote']); ?></span></div>
        <div class="ms-actions">
            <button type="button" class="ms-icon-btn" data-ms-undo title="Undo (Ctrl+Z)" aria-label="Undo" disabled><?php echo $svg('<path d="M9 14 4 9l5-5M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>'); ?></button>
            <button type="button" class="ms-icon-btn" data-ms-redo title="Redo (Ctrl+Y)" aria-label="Redo" disabled><?php echo $svg('<path d="m15 14 5-5-5-5M20 9H9.5a5.5 5.5 0 0 0 0 11H13"/>'); ?></button>
            <span class="ms-sep" aria-hidden="true"></span>
            <button type="button" class="ms-btn" data-ms-preview aria-pressed="false" title="See the map as people will (zoom rules and floors)"><?php echo $svg('<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>'); ?><span>Preview</span></button>
            <label class="ms-btn" title="Import a GeoJSON file or a Map Studio export"><?php echo $svg('<path d="M12 15V3M7 8l5-5 5 5M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"/>'); ?><span>Import</span><input type="file" accept=".json,.geojson,application/json,application/geo+json" data-ms-import hidden></label>
            <button type="button" class="ms-btn" data-ms-export title="Download the map as GeoJSON"><?php echo $svg('<path d="M12 3v12M7 10l5 5 5-5M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"/>'); ?><span>Export</span></button>
            <button type="button" class="btn btn-sm ms-save" data-ms-save title="Save (Ctrl+S)"><?php echo $svg('<path d="M5 3h11l3 3v13a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M8 3v5h7V3M7 21v-7h10v7"/>'); ?><span>Save</span></button>
        </div>
    </header>
    <div class="ms-body">
        <nav class="ms-tools" role="toolbar" aria-label="Tools" aria-orientation="vertical">
            <?php foreach ($tools as [$key, $label, $keyName, $icon]): ?>
            <button type="button" data-ms-tool="<?php echo $key; ?>" title="<?php echo e($label . ' (' . $keyName . ')'); ?>" aria-label="<?php echo e($label); ?>" aria-pressed="<?php echo $key === 'select' ? 'true' : 'false'; ?>"><?php echo $svg($icon); ?><kbd><?php echo $keyName; ?></kbd></button>
            <?php endforeach; ?>
            <span class="ms-tools-sep" aria-hidden="true"></span>
            <button type="button" data-ms-snap aria-pressed="true" title="Snap to the fence and to other shapes' corners and edges (S)" aria-label="Snap"><?php echo $svg('<path d="M6 3v7a6 6 0 0 0 12 0V3h-4v7a2 2 0 0 1-4 0V3z"/><path d="M6 7h4M14 7h4"/>'); ?><kbd>S</kbd></button>
            <button type="button" data-ms-fill-fence title="Add the whole fenced area as Campus ground" aria-label="Fill the fenced area"><?php echo $svg('<path d="M4 8l4-4h8l4 4v8l-4 4H8l-4-4z" stroke-dasharray="3 2"/><path d="M8 12h8M12 8v8"/>'); ?></button>
            <button type="button" data-ms-fit title="Zoom to the fence" aria-label="Zoom to the fence"><?php echo $svg('<path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/>'); ?></button>
        </nav>
        <div class="ms-stage">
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
            <div class="ms-readout" data-ms-readout aria-live="off"></div>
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
</div>
<script type="application/json" id="ms-config"><?php echo json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
<script src="../assets/vendor/leaflet/leaflet.js"></script>
<script src="../assets/vendor/leaflet-draw/leaflet.draw.js"></script>
<script src="../assets/js/custom-map.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/custom-map.js'); ?>"></script>
<script src="../assets/js/map-studio.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/map-studio.js'); ?>"></script>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
