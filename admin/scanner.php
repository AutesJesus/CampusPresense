<?php
require_once __DIR__ . '/../includes/init.php';
require_admin();
require_permission('scanner.use');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $scanStartedAt = hrtime(true);
    $scanReturnTo = ($_POST['return_to'] ?? '') === 'scan_history.php' && !staff_scanner_only() ? 'scan_history.php' : 'scanner.php';
    $rfidNumber = trim($_POST['rfid_number'] ?? '');
    $directionMode = $_POST['direction_mode'] ?? 'auto';
    $direction = $_POST['direction'] ?? 'entry';
    if (!in_array($directionMode, ['auto', 'manual'], true) || !in_array($direction, ['entry', 'exit'], true)) {
        flash('scan_status', 'error');
        flash('scan_result', 'Choose the Entry or Exit scanner before scanning.');
        redirect($scanReturnTo);
    }
    $_SESSION['scanner_direction_mode'] = $directionMode;
    $_SESSION['scanner_direction'] = $direction;
    $readerLocation = trim($_POST['reader_location'] ?? ($_SESSION['scanner_location'] ?? 'Main Gate'));
    if ($readerLocation === '') {
        $readerLocation = 'Main Gate';
    }
    if (strlen($readerLocation) > 120) {
        flash('scan_status', 'error');
        flash('scan_result', 'Reader location must be 120 characters or fewer.');
        redirect($scanReturnTo);
    }
    $_SESSION['scanner_location'] = $readerLocation;
    $adminId = (int) current_admin()['id'];
    if ($rfidNumber === '') {
        flash('scan_status', 'error');
        flash('scan_result', 'Scan an RFID card or enter its number first.');
        redirect($scanReturnTo);
    }

    $clientUuid = strtolower((string) ($_POST['client_uuid'] ?? ''));
    $clientUuid = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $clientUuid) ? $clientUuid : null;
    $scan = scan_record($conn, $adminId, $rfidNumber, $directionMode, $direction, $readerLocation, ['started' => $scanStartedAt, 'client_uuid' => $clientUuid]);
    $direction = $scan['direction'];
    $preview = ['result' => $scan['result'], 'direction' => $direction, 'rfid_number' => $rfidNumber, 'reader_location' => $readerLocation,
        'scanned_at' => date('Y-m-d H:i:s'), 'save_duration_ms' => $scan['duration_ms'], 'repeat' => $scan['repeat']];
    $repeatNote = $scan['repeat'] !== null ? 'ALREADY RECORDED — this card was tapped ' . $scan['repeat'] . 's ago, so nothing new was saved. Wait ' . SCAN_REPEAT_COOLDOWN_SECONDS . ' seconds between taps.' : null;
    if ($scan['result'] === 'flagged') {
        $missingReport = $scan['missing'];
        $_SESSION['scan_preview'] = $preview + [
            'username' => $missingReport['username'] ?? '',
            'first_name' => $missingReport['first_name'] ?? '',
            'last_name' => $missingReport['last_name'] ?? '',
            'department_course' => $missingReport['department_course'] ?? '',
            'profile_picture' => $missingReport['profile_picture'] ?? '',
        ];
        flash('scan_status', 'error');
        flash('scan_result', $repeatNote ?? 'FLAGGED — this RFID was reported as a missing ID. The ' . strtoupper($direction) . ' scan was recorded for review.');
    } elseif ($scan['result'] === 'recognized') {
        $matchedUser = $scan['user'];
        $_SESSION['scan_preview'] = array_merge($matchedUser, $preview);
        flash('scan_status', 'ok');
        flash('scan_result', $repeatNote ?? strtoupper($direction) . ' RECORDED — ' . $matchedUser['first_name'] . ' ' . $matchedUser['last_name'] . ' ' . ($direction === 'entry' ? 'entered' : 'exited') . ' campus.');
    } else {
        $_SESSION['scan_preview'] = $preview;
        flash('scan_status', 'error');
        flash('scan_result', $repeatNote ?? 'RFID number not found. Check that the user has registered this card.');
    }
    redirect($scanReturnTo);
}

$scanStatus = flash('scan_status');
$scanMessage = flash('scan_result');
$scanPreview = $_SESSION['scan_preview'] ?? null;
unset($_SESSION['scan_preview']);
$selectedDirectionMode = $_SESSION['scanner_direction_mode'] ?? 'auto';
$selectedDirection = $_SESSION['scanner_direction'] ?? 'entry';
if (!in_array($selectedDirectionMode, ['auto', 'manual'], true)) $selectedDirectionMode = 'auto';
if (!in_array($selectedDirection, ['entry', 'exit'], true)) $selectedDirection = 'entry';
$isAutoMode = $selectedDirectionMode === 'auto';
$isExitMode = !$isAutoMode && $selectedDirection === 'exit';
// Scanner accounts (gate stations, IoT devices) see the station and the card just tapped: no recent scans, no totals.
$scannerOnly = staff_scanner_only();
$recentScans = $scannerOnly ? null : $conn->query("SELECT s.rfid_number, s.client_uuid, s.result, s.direction, s.scanned_at, s.reader_location, s.processing_duration_ms,
    COALESCE(u.first_name, tp.full_name, (SELECT mu.first_name FROM security_reports mr JOIN users mu ON mu.id = mr.user_id WHERE mr.rfid_number = s.rfid_number AND mr.report_type = 'lost_id' ORDER BY mr.id DESC LIMIT 1)) AS first_name,
    COALESCE(u.last_name, IF(tp.id IS NOT NULL, '', NULL), (SELECT mu.last_name FROM security_reports mr JOIN users mu ON mu.id = mr.user_id WHERE mr.rfid_number = s.rfid_number AND mr.report_type = 'lost_id' ORDER BY mr.id DESC LIMIT 1)) AS last_name,
    COALESCE(u.department_course, IF(tp.id IS NOT NULL, 'Temporary user', NULL), (SELECT mu.department_course FROM security_reports mr JOIN users mu ON mu.id = mr.user_id WHERE mr.rfid_number = s.rfid_number AND mr.report_type = 'lost_id' ORDER BY mr.id DESC LIMIT 1)) AS department_course,
    COALESCE(u.profile_picture, tp.profile_picture, (SELECT mu.profile_picture FROM security_reports mr JOIN users mu ON mu.id = mr.user_id WHERE mr.rfid_number = s.rfid_number AND mr.report_type = 'lost_id' ORDER BY mr.id DESC LIMIT 1)) AS profile_picture,
    a.username AS scanned_by
    FROM rfid_scans s LEFT JOIN users u ON u.id = s.user_id LEFT JOIN temporary_rfid_profiles tp ON tp.id = s.temporary_profile_id LEFT JOIN admins a ON a.id = s.scanned_by_admin_id
    WHERE s.source = 'card'
    ORDER BY s.scanned_at DESC, s.id DESC LIMIT 6");
require_once __DIR__ . '/../includes/campus_alerts.php';
$todayStats = $scannerOnly ? null : $conn->query("SELECT
    COALESCE(SUM(result = 'recognized' AND direction = 'entry'), 0) AS entries,
    COALESCE(SUM(result = 'recognized' AND direction = 'exit'), 0) AS exits,
    COALESCE(SUM(result = 'flagged'), 0) AS flagged,
    COALESCE(SUM(result = 'unrecognized'), 0) AS unknown
    FROM rfid_scans WHERE source = 'card' AND scanned_at >= CURDATE()")->fetch_assoc();
$onCampusNow = $scannerOnly ? 0 : (int) $conn->query('SELECT COUNT(*) AS total FROM users u WHERE u.deleted_at IS NULL AND ' . alert_on_campus_sql())->fetch_assoc()['total'];
$activeNav = 'scanner';
$pageTitle = 'RFID Scanner | Campus Presence';
$pageHeading = 'RFID Scanner';
require __DIR__ . '/../includes/admin_layout_start.php';
$modeCopy = [
    'auto' => ['title' => 'Scan a campus ID', 'description' => 'Entry or exit is picked from the person’s last scan.', 'button' => 'Record scan', 'placeholder' => 'Waiting for a card…'],
    'entry' => ['title' => 'Scanning people in', 'description' => 'Every card is recorded as an entry.', 'button' => 'Record entry', 'placeholder' => 'Waiting for a card to enter…'],
    'exit' => ['title' => 'Scanning people out', 'description' => 'Every card is recorded as an exit.', 'button' => 'Record exit', 'placeholder' => 'Waiting for a card to exit…'],
];
$currentMode = $isAutoMode ? 'auto' : ($isExitMode ? 'exit' : 'entry');
?>
<div class="dashboard-head">
    <div><h2>RFID Scanner</h2><p class="page-subtitle">Scan a campus ID — the result shows here instantly</p></div>
    <div class="dashboard-head-actions"><button type="button" class="scan-sync-chip" data-scan-queue-status data-scan-queue-sync data-state="synced" title="Scans saved on this device"><span class="sync-dot" aria-hidden="true"></span><span data-scan-queue-text>All scans synced</span></button><a class="btn btn-outline" href="offline_scanner.php" title="Keeps recording taps without internet and syncs them later"><svg class="nav-icon" aria-hidden="true"><use href="#icon-scan"/></svg>Offline scanner</a><?php if (!$scannerOnly): ?><a class="btn btn-outline" href="scan_history.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-history"/></svg>Scan history</a><?php endif; ?><?php if (admin_can('users.manage')): ?><button type="button" class="btn btn-outline" data-temporary-add title="RFID only: a card that works at the gate before its owner registers"><svg class="nav-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>Add temporary user</button><?php endif; ?></div>
</div>

<div class="scanner-layout">
    <section class="card scanner-station scan-station <?php echo $isExitMode ? 'scanner-station-exit' : 'scanner-station-entry'; ?>" data-station="<?php echo $isExitMode ? 'Exit' : 'Entry'; ?>" data-mode="<?php echo $currentMode; ?>">
        <div class="scan-station-bar">
            <span class="scanner-station-status" data-station-status data-state="ready" aria-live="polite"><i></i>Ready to scan</span>
            <span class="scan-station-reader">Reader: <strong data-location-label>Main Gate</strong></span>
            <button type="button" class="btn-outline btn-sm scan-settings-button" data-open-settings><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="m19 15 2 1-2 3-2-1-2 1v2h-4v-2l-2-1-2 1-2-3 2-1v-2l-2-1 2-3 2 1 2-1V7h4v2l2 1 2-1 2 3-2 1z" transform="translate(-1 -1)"/></svg>Reader settings</button>
        </div>

        <div class="scan-mode-switch" role="radiogroup" aria-label="Scan direction">
            <?php foreach (['auto' => ['Auto', '⟳'], 'entry' => ['Entry', '↘'], 'exit' => ['Exit', '↗']] as $mode => [$label, $icon]): ?>
                <button type="button" role="radio" data-mode-choice="<?php echo $mode; ?>" aria-checked="<?php echo $currentMode === $mode ? 'true' : 'false'; ?>" class="<?php echo $currentMode === $mode ? 'is-active' : ''; ?>"><span aria-hidden="true"><?php echo $icon; ?></span><?php echo $label; ?></button>
            <?php endforeach; ?>
        </div>

        <div class="scan-target" aria-hidden="true"><span class="scan-target-ring"></span><svg viewBox="0 0 24 24"><path d="M4 7V4h3M17 4h3v3M20 17v3h-3M7 20H4v-3M7 12h10M9 9v6m6-6v6"/></svg></div>
        <h3 class="scan-station-title" data-direction-title><?php echo e($modeCopy[$currentMode]['title']); ?></h3>
        <p class="scan-station-description" data-direction-description><?php echo e($modeCopy[$currentMode]['description']); ?></p>

        <form class="station-scan-form" method="post" action="scanner.php" data-scan-queue-form>
            <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="direction" value="<?php echo e($selectedDirection); ?>" data-direction-input>
            <input type="hidden" name="direction_mode" value="<?php echo e($selectedDirectionMode); ?>" data-direction-mode>
            <input type="hidden" name="reader_location" data-reader-location-input value="Main Gate">
            <label for="rfid-scan" class="visually-hidden">RFID number</label>
            <div class="scan-input-row">
                <input id="rfid-scan" data-scanner-input name="rfid_number" type="text" maxlength="64" autocomplete="off" placeholder="<?php echo e($modeCopy[$currentMode]['placeholder']); ?>" autofocus required>
                <button type="submit" class="scanner-submit" data-submit-label><?php echo e($modeCopy[$currentMode]['button']); ?></button>
            </div>
            <p class="scan-input-hint">Card readers fill this in automatically. You can also type a card number and press Enter.</p>
        </form>

        <dialog class="report-sheet scanner-settings-sheet" data-settings-dialog aria-labelledby="scanner-settings-title">
            <header class="report-sheet-head">
                <div class="report-sheet-title"><h2 id="scanner-settings-title">Reader settings</h2><p>Saved on this computer for this browser.</p></div>
                <button type="button" class="user-manage-close" data-close-settings aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
            </header>
            <div class="report-sheet-body station-reader-config">
                <div><label for="reader-location">Reader location</label><input id="reader-location" type="text" data-reader-location value="Main Gate" maxlength="120"><small class="muted">Shown on every scan recorded from this computer.</small></div>
                <div><label for="reader-prefix">Keyboard reader prefix <span class="optional">Optional</span></label><input id="reader-prefix" type="text" data-keyboard-prefix maxlength="12" placeholder="e.g. ENTRY:"><small class="muted">Only needed if your reader adds text before the card number.</small></div>
                <fieldset class="reader-serial">
                    <legend>USB serial reader</legend>
                    <div class="reader-serial-row">
                        <div><label for="reader-port">Port</label><select id="reader-port" data-port-select><option value="">Keyboard scanner / no port</option></select></div>
                        <div><label for="reader-baud">Speed</label><select id="reader-baud" data-baud-select><option value="9600">9600 baud</option><option value="19200">19200 baud</option><option value="38400">38400 baud</option><option value="57600">57600 baud</option><option value="115200">115200 baud</option></select></div>
                    </div>
                    <div class="reader-serial-actions"><button type="button" class="btn-outline" data-connect-port>Connect reader</button><button type="button" class="btn-outline" data-disconnect-port hidden>Disconnect</button></div>
                    <small class="muted" data-port-status>Most USB card readers work like a keyboard and need no setup. Connect here only if yours uses a serial port.</small>
                </fieldset>
            </div>
            <footer class="report-sheet-foot"><span></span><div class="report-sheet-actions"><button type="button" data-save-settings>Done</button></div></footer>
        </dialog>
    </section>

    <section class="card scan-result <?php
        if (!$scanPreview) echo 'scan-result-idle';
        elseif ($scanPreview['result'] === 'recognized') echo 'tone-' . (($scanPreview['direction'] ?? 'entry') === 'exit' ? 'info' : 'ok');
        elseif ($scanPreview['result'] === 'flagged') echo 'tone-danger';
        else echo 'tone-warn';
    ?>" role="status" aria-live="polite">
        <?php if ($scanPreview):
            $previewName = trim(($scanPreview['first_name'] ?? '') . ' ' . ($scanPreview['last_name'] ?? ''));
            $previewDirection = ($scanPreview['direction'] ?? 'entry') === 'exit' ? 'exit' : 'entry';
            if ($scanPreview['result'] === 'recognized') {
                $headline = $previewDirection === 'exit' ? 'Exit recorded' : 'Entry recorded';
                $subline = ($previewDirection === 'exit' ? 'Goodbye, ' : 'Welcome, ') . ($scanPreview['first_name'] ?? '') . '!';
                $icon = $previewDirection === 'exit' ? '↗' : '✓';
            } elseif ($scanPreview['result'] === 'flagged') {
                $headline = 'Missing ID — stop';
                $subline = 'This card was reported missing. Keep the card and contact security.';
                $icon = '!';
            } else {
                $headline = 'Card not recognized';
                $subline = 'This card isn’t linked to any account. Ask the person to register it in their profile.';
                $icon = '?';
            }
            // Same card again within the cooldown: the earlier tap stands and nothing new was saved.
            if (isset($scanPreview['repeat'])) {
                $headline = $scanPreview['result'] === 'recognized' ? 'Already recorded · ' . ($previewDirection === 'exit' ? 'Exit' : 'Entry') : 'Already recorded';
                $subline = 'This card was tapped ' . (int) $scanPreview['repeat'] . 's ago, so it wasn’t saved again. Wait ' . SCAN_REPEAT_COOLDOWN_SECONDS . ' seconds between taps.';
                $icon = '↺';
            }
        ?>
            <div class="scan-result-banner"><span class="scan-result-icon" aria-hidden="true"><?php echo $icon; ?></span><div><strong><?php echo e($headline); ?></strong><span><?php echo e($subline); ?></span></div></div>
            <div class="scan-result-person">
                <?php if ($previewName !== ''): ?>
                    <?php echo user_avatar($scanPreview, 'user-avatar scan-result-avatar'); ?>
                    <div><h3><?php echo e($previewName); ?></h3><p><?php echo $scanPreview['result'] === 'flagged' ? 'Card owner' : '@' . e($scanPreview['username'] ?? ''); ?><?php echo !empty($scanPreview['id_number']) ? ' · ' . e($scanPreview['id_number']) : ''; ?><?php echo !empty($scanPreview['department_course']) ? ' · ' . e($scanPreview['department_course']) : ''; ?></p></div>
                <?php else: ?>
                    <span class="user-avatar scan-result-avatar user-avatar-unknown" aria-hidden="true">?</span>
                    <div><h3>Unknown card</h3><p>No account uses this card number</p></div>
                <?php endif; ?>
            </div>
            <dl class="scan-result-facts">
                <div><dt>Card</dt><dd><?php if ($scanPreview['result'] === 'unrecognized'): ?><strong class="scan-card-plain"><?php echo e($scanPreview['rfid_number']); ?></strong><?php else: echo rfid_masked($scanPreview['rfid_number']); endif; ?></dd></div>
                <div><dt>Time</dt><dd><?php echo e(date('g:i:s A', strtotime($scanPreview['scanned_at'] ?? 'now'))); ?></dd></div>
                <div><dt>Reader</dt><dd><?php echo e($scanPreview['reader_location'] ?? 'Main Gate'); ?></dd></div>
                <div><dt>Saved in</dt><dd><?php echo e(number_format((float) ($scanPreview['save_duration_ms'] ?? 0), 0)); ?> ms</dd></div>
            </dl>
        <?php else: ?>
            <?php if ($scanMessage): ?><div class="alert <?php echo $scanStatus === 'ok' ? 'alert-ok' : 'alert-error'; ?>"><?php echo e($scanMessage); ?></div><?php endif; ?>
            <div class="scan-result-waiting">
                <span class="scan-result-icon" aria-hidden="true">⌁</span>
                <strong>Waiting for a scan</strong>
                <p>The person's photo, name and whether they may enter will appear here.</p>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php if (!$scannerOnly): ?>
<div class="scan-today">
    <div class="scan-today-item tone-ok"><span>Entries today</span><strong><?php echo number_format((int) $todayStats['entries']); ?></strong></div>
    <div class="scan-today-item tone-info"><span>Exits today</span><strong><?php echo number_format((int) $todayStats['exits']); ?></strong></div>
    <div class="scan-today-item"><span>On campus now</span><strong><?php echo number_format($onCampusNow); ?></strong></div>
    <a class="scan-today-item tone-danger" href="scan_history.php?type=flagged&amp;from=<?php echo e(date('Y-m-d')); ?>&amp;to=<?php echo e(date('Y-m-d')); ?>"><span>Flagged today</span><strong><?php echo number_format((int) $todayStats['flagged']); ?></strong></a>
    <a class="scan-today-item tone-warn" href="scan_history.php?type=unrecognized&amp;from=<?php echo e(date('Y-m-d')); ?>&amp;to=<?php echo e(date('Y-m-d')); ?>"><span>Unknown cards today</span><strong><?php echo number_format((int) $todayStats['unknown']); ?></strong></a>
</div>

<section class="card scan-recent">
    <div class="section-heading"><div><h2>Recent scans</h2><p class="muted">The latest six card reads at any gate.</p></div><a class="btn btn-outline btn-sm" href="scan_history.php">View all</a></div>
    <?php if ($recentScans->num_rows === 0): ?>
        <ul class="scan-recent-list" data-scan-queue-list></ul>
        <div class="empty-state"><strong>No scans yet</strong><p>Scans will appear here as soon as the first card is read.</p></div>
    <?php else: ?>
        <ul class="scan-recent-list" data-scan-queue-list>
            <?php while ($scan = $recentScans->fetch_assoc()): $scanName = trim(($scan['first_name'] ?? '') . ' ' . ($scan['last_name'] ?? '')); $isRecognized = $scan['result'] === 'recognized'; $isFlagged = $scan['result'] === 'flagged'; $scanDirection = ($scan['direction'] ?? 'entry') === 'exit' ? 'exit' : 'entry'; ?>
                <li<?php echo $scan['client_uuid'] ? ' data-client-uuid="' . e($scan['client_uuid']) . '"' : ''; ?>>
                    <?php if ($scanName !== ''): ?><?php echo user_avatar($scan); ?><?php else: ?><span class="user-avatar user-avatar-unknown" aria-hidden="true">?</span><?php endif; ?>
                    <div class="scan-recent-who"><strong><?php echo e($scanName !== '' ? $scanName : 'Unknown card'); ?></strong><small><?php if ($scan['result'] === 'unrecognized'): ?><strong class="scan-card-plain"><?php echo e($scan['rfid_number']); ?></strong><?php else: echo rfid_masked($scan['rfid_number']); endif; ?> · <?php echo e($scan['reader_location'] ?: 'Main Gate'); ?></small></div>
                    <span class="scan-badge <?php echo $isRecognized ? 'scan-badge-' . $scanDirection : ($isFlagged ? 'scan-badge-error' : 'scan-badge-warn'); ?>"><?php echo $isRecognized ? ucfirst($scanDirection) : ($isFlagged ? 'Flagged' : 'Unknown'); ?></span>
                    <time><span class="sync-dot is-synced" title="Saved in the database"></span><?php echo e(friendly_time($scan['scanned_at'])); ?></time>
                </li>
            <?php endwhile; ?>
        </ul>
    <?php endif; ?>
</section>
<?php endif; ?>
<script>
    (() => {
        const serialAvailable = 'serial' in navigator;
        const connectedPorts = new Map();
        const stations = [...document.querySelectorAll('.scanner-station')];
        if (!stations.length) return;
        const keyboardStations = stations.map((station) => ({
            name: station.dataset.station,
            input: station.querySelector('[data-scanner-input]'),
            prefixInput: station.querySelector('[data-keyboard-prefix]'),
        }));
        const scanner = stations[0];
        const modeCopy = <?php echo json_encode($modeCopy, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const directionInput = scanner.querySelector('[data-direction-input]');
        const directionModeInput = scanner.querySelector('[data-direction-mode]');
        const scanInput = scanner.querySelector('[data-scanner-input]');
        const settingsDialog = scanner.querySelector('[data-settings-dialog]');
        const activeLocationInput = scanner.querySelector('[data-reader-location]');
        const activeLocationValue = scanner.querySelector('[data-reader-location-input]');
        const locationLabel = scanner.querySelector('[data-location-label]');
        const modeButtons = [...scanner.querySelectorAll('[data-mode-choice]')];

        const closeSettings = () => { settingsDialog.close(); scanInput.focus({ preventScroll: true }); };
        scanner.querySelector('[data-open-settings]').addEventListener('click', () => settingsDialog.showModal());
        scanner.querySelector('[data-close-settings]').addEventListener('click', closeSettings);
        scanner.querySelector('[data-save-settings]').addEventListener('click', closeSettings);
        settingsDialog.addEventListener('click', (event) => { if (event.target === settingsDialog) closeSettings(); });

        // Direction applies immediately; the choice is remembered on this computer.
        function applyDirection(choice) {
            const isAuto = choice === 'auto';
            const direction = isAuto ? 'entry' : choice;
            const isExit = direction === 'exit';
            directionInput.value = direction;
            directionModeInput.value = isAuto ? 'auto' : 'manual';
            scanner.classList.toggle('scanner-station-exit', isExit);
            scanner.classList.toggle('scanner-station-entry', !isExit);
            scanner.dataset.mode = choice;
            modeButtons.forEach((button) => {
                const active = button.dataset.modeChoice === choice;
                button.classList.toggle('is-active', active);
                button.setAttribute('aria-checked', String(active));
            });
            scanner.querySelector('[data-direction-title]').textContent = modeCopy[choice].title;
            scanner.querySelector('[data-direction-description]').textContent = modeCopy[choice].description;
            scanner.querySelector('[data-submit-label]').textContent = modeCopy[choice].button;
            scanInput.placeholder = modeCopy[choice].placeholder;
            if (!activeLocationInput.dataset.customized) activeLocationInput.value = isAuto ? 'Main Gate' : (isExit ? 'Exit Gate' : 'Entry Gate');
            activeLocationValue.value = activeLocationInput.value;
            locationLabel.textContent = activeLocationInput.value || 'Main Gate';
            activeLocationInput.dispatchEvent(new Event('input', { bubbles: true }));
            scanner.dataset.station = isExit ? 'Exit' : 'Entry';
        }
        modeButtons.forEach((button) => button.addEventListener('click', () => {
            applyDirection(button.dataset.modeChoice);
            try { localStorage.setItem('campus-rfid-scan-mode', button.dataset.modeChoice); } catch (_) {}
            scanInput.focus({ preventScroll: true });
        }));
        try {
            const savedMode = localStorage.getItem('campus-rfid-scan-mode');
            if (['auto', 'entry', 'exit'].includes(savedMode) && savedMode !== scanner.dataset.mode) applyDirection(savedMode);
        } catch (_) {}

        function portLabel(port, index) {
            const info = port.getInfo();
            const ids = [info.usbVendorId && `Vendor ${info.usbVendorId.toString(16)}`, info.usbProductId && `Product ${info.usbProductId.toString(16)}`].filter(Boolean);
            return `USB reader ${index + 1}${ids.length ? ` (${ids.join(' · ')})` : ''}`;
        }
        stations.forEach((station) => {
            const portSelect = station.querySelector('[data-port-select]');
            const baudSelect = station.querySelector('[data-baud-select]');
            const connectButton = station.querySelector('[data-connect-port]');
            const disconnectButton = station.querySelector('[data-disconnect-port]');
            const status = station.querySelector('[data-port-status]');
            const stationStatus = station.querySelector('[data-station-status]');
            const input = station.querySelector('[data-scanner-input]');
            const locationInput = station.querySelector('[data-reader-location]');
            const locationValue = station.querySelector('[data-reader-location-input]');
            const prefixInput = station.querySelector('[data-keyboard-prefix]');
            function setStationStatus(label, state = 'ready') {
                stationStatus.dataset.state = state;
                stationStatus.lastChild.textContent = label;
            }
            const configKey = `campus-rfid-station-${station.dataset.station.toLowerCase()}`;
            try {
                const saved = JSON.parse(localStorage.getItem(configKey) || '{}');
                if (saved.location) { locationInput.value = saved.location; locationInput.dataset.customized = '1'; }
                if (saved.baud) baudSelect.value = saved.baud;
                if (saved.prefix) prefixInput.value = saved.prefix;
            } catch (_) {}
            function saveStationConfig() {
                try { localStorage.setItem(configKey, JSON.stringify({ location: locationInput.value, baud: baudSelect.value, prefix: prefixInput.value })); } catch (_) {}
            }
            locationValue.value = locationInput.value;
            locationLabel.textContent = locationInput.value || 'Main Gate';
            locationInput.addEventListener('input', (event) => {
                if (event.isTrusted) locationInput.dataset.customized = '1';
                locationValue.value = locationInput.value;
                locationLabel.textContent = locationInput.value.trim() || 'Main Gate';
                saveStationConfig();
            });
            prefixInput.addEventListener('input', () => { prefixInput.dataset.customized = '1'; saveStationConfig(); });
            baudSelect.addEventListener('change', saveStationConfig);
            input.form.addEventListener('submit', () => {
                locationValue.value = locationInput.value.trim() || `${station.dataset.station} Gate`;
                setStationStatus('Recording…', 'active');
            });
            let ports = [];
            let activePort = null;
            let reading = false;
            let pendingText = '';
            let debounceTimer = null;
            async function refreshPorts() {
                if (!serialAvailable) return;
                ports = await navigator.serial.getPorts();
                const selectedPort = activePort || (portSelect.value !== '' ? ports[Number(portSelect.value)] : null);
                portSelect.replaceChildren(new Option('Keyboard scanner / no port', ''));
                ports.forEach((port, index) => portSelect.add(new Option(portLabel(port, index), String(index))));
                const selectedIndex = ports.indexOf(selectedPort);
                if (selectedIndex >= 0) portSelect.value = String(selectedIndex);
            }
            function submitValue(value) {
                if (!value) return;
                const temporaryForm = document.getElementById('temporary-user-dialog');
                const temporaryCard = temporaryForm?.open && !temporaryForm.querySelector('[data-temporary-card-field]').hidden ? temporaryForm.querySelector('[data-temporary-card]') : null;
                if (temporaryCard) { temporaryCard.value = value; temporaryForm.querySelector('[data-temporary-full-name]').focus(); return; }
                input.value = value;
                input.form.requestSubmit();
            }
            function consume(chunk, decoder) {
                pendingText += decoder.decode(chunk, { stream: true });
                if (/[\r\n]/.test(pendingText)) {
                    const cardNumber = pendingText.split(/[\r\n]+/).find(Boolean)?.trim();
                    pendingText = '';
                    if (cardNumber) submitValue(cardNumber);
                    return;
                }
                clearTimeout(debounceTimer);
                debounceTimer = setTimeout(() => { const cardNumber = pendingText.trim(); pendingText = ''; submitValue(cardNumber); }, 180);
            }
            async function readPort(port) {
                const decoder = new TextDecoder(); reading = true;
                try {
                    while (port.readable && reading) {
                        const reader = port.readable.getReader();
                        try { while (reading) { const { value, done } = await reader.read(); if (done) break; if (value) consume(value, decoder); } }
                        finally { reader.releaseLock(); }
                    }
                } catch (error) { status.textContent = `Reader stopped: ${error.message}`; setStationStatus('Reader issue', 'issue'); }
            }
            async function connectPort() {
                if (!serialAvailable) { status.textContent = 'This browser cannot access serial ports. Keyboard-style readers still work without setup.'; return; }
                try {
                    const port = portSelect.value !== '' ? ports[Number(portSelect.value)] : await navigator.serial.requestPort();
                    if (!port) return;
                    if (connectedPorts.has(port)) { status.textContent = `This reader is already assigned to ${connectedPorts.get(port)}.`; return; }
                    const baudRate = Number(baudSelect.value);
                    await port.open({ baudRate });
                    activePort = port; connectedPorts.set(port, station.dataset.station);
                    await refreshPorts();
                    connectButton.hidden = true; disconnectButton.hidden = false;
                    status.textContent = `Connected to ${portLabel(port, ports.indexOf(port))} at ${baudRate} baud.`;
                    setStationStatus('Reader connected', 'active');
                    readPort(port);
                } catch (error) { if (error.name !== 'NotFoundError') { status.textContent = `Could not connect: ${error.message}`; setStationStatus('Reader issue', 'issue'); } }
            }
            async function disconnectPort() {
                reading = false; clearTimeout(debounceTimer); pendingText = '';
                if (activePort) { connectedPorts.delete(activePort); try { await activePort.close(); } catch (_) {} }
                activePort = null; connectButton.hidden = false; disconnectButton.hidden = true; status.textContent = 'Reader disconnected.'; setStationStatus('Ready to scan', 'ready'); refreshPorts();
            }
            if (!serialAvailable) { portSelect.disabled = true; baudSelect.disabled = true; connectButton.disabled = true; status.textContent = 'This browser can’t use serial ports. Keyboard-style readers work without any setup.'; }
            else { refreshPorts(); navigator.serial.addEventListener('connect', refreshPorts); navigator.serial.addEventListener('disconnect', refreshPorts); }
            connectButton.addEventListener('click', connectPort);
            disconnectButton.addEventListener('click', disconnectPort);
        });
        window.campusRfidKeyboardStations = keyboardStations;
        scanInput.focus({ preventScroll: true });
    })();
</script>
<?php $temporaryFormAction = 'users.php'; require __DIR__ . '/../includes/temporary_user_dialog.php'; ?>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
