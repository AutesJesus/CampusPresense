<?php
/**
 * Offline scanner: a gate kiosk that keeps working without internet. Every tap is saved first on this
 * device (SQLite, in the browser) and sent to the server when there is a connection; each tap shows
 * green (synced), yellow (waiting) or red (failed, retried automatically). It can be installed as an app.
 * The page and its files are kept on the device by scanner-sw.js, so it also opens with no connection.
 */
require_once __DIR__ . '/../includes/init.php';
require_admin();
require_permission('scanner.use');
$asset = static fn(string $path): string => '../' . $path . '?v=' . (int) filemtime(__DIR__ . '/../' . $path);
$operator = (string) current_admin()['username'];
$themeQuery = $conn->prepare('SELECT ui_theme FROM admins WHERE id = ? LIMIT 1');
$adminId = (int) current_admin()['id'];
$themeQuery->bind_param('i', $adminId);
$themeQuery->execute();
$uiTheme = ($themeQuery->get_result()->fetch_assoc()['ui_theme'] ?? 'light') === 'dark' ? 'dark' : 'light';
$themeQuery->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#b4505a">
    <title>Offline Scanner | Campus Presence</title>
    <link rel="manifest" href="offline_scanner.webmanifest">
    <?php echo page_head_guard() . page_head_icons('../'); ?>
    <link rel="stylesheet" href="<?php echo e($asset('assets/css/style.css')); ?>">
</head>
<body class="osc-body page-enter" data-theme="<?php echo $uiTheme; ?>" data-offline-message="No internet connection. You can keep recording gate taps and adding temporary users here; they sync when the connection is back. Other features need internet.">
<div class="osc" data-osc data-sqljs="<?php echo e('../assets/vendor/sqljs/'); ?>" data-sync-url="scan_sync.php" data-operator="<?php echo e($operator); ?>">
    <header class="osc-head">
        <a class="osc-brand" href="scanner.php" title="Back to the portal"><span class="brand-mark"><?php echo brand_logo(); ?></span><span><strong>Offline scanner</strong><small>Campus Presence</small></span></a>
        <div class="osc-head-status">
            <span class="osc-pill" data-osc-net><i></i><span>Checking…</span></span>
            <span class="osc-pill osc-pill-sync" data-osc-summary title="Taps on this device">
                <span class="osc-count is-synced"><b data-count="synced">0</b> synced</span>
                <span class="osc-count is-pending"><b data-count="pending">0</b> waiting</span>
                <span class="osc-count is-failed"><b data-count="failed">0</b> failed</span>
            </span>
            <button type="button" class="btn-outline btn-sm osc-sync-button" data-osc-sync><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12a8 8 0 1 1-2.3-5.6L20 8M20 3v5h-5"/></svg><span>Sync now</span></button>
            <?php echo staff_tutorial('offline', '../', 'btn-outline btn-sm osc-tutorial'); ?>
            <a class="btn btn-outline btn-sm osc-portal" href="scanner.php">Portal</a>
        </div>
    </header>
    <p class="osc-autosync" data-osc-autosync aria-live="polite"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12a8 8 0 1 1-2.3-5.6L20 8M20 3v5h-5"/></svg><span data-osc-autosync-text>Auto-sync is on: taps are sent by themselves whenever there is internet.</span></p>
    <p class="osc-signin" data-osc-signin hidden>You're signed out, so scans can't sync yet. They're safe on this device. <a href="login.php">Sign in again</a></p>
    <p class="osc-signin" data-osc-locked hidden>The offline scanner is already open in another tab or window. Use that one, so taps are saved in one place.</p>

    <main class="osc-main<?php echo staff_scanner_only() ? ' is-scan-only' : ''; ?>">
        <section class="card osc-scan" aria-labelledby="osc-scan-title">
            <div class="osc-clock" aria-hidden="true"><strong data-osc-time>--:--</strong><span data-osc-date></span></div>
            <div class="osc-controls">
                <div class="osc-modes" role="radiogroup" aria-label="Direction">
                    <?php foreach (['auto' => 'Auto', 'entry' => 'Entry', 'exit' => 'Exit'] as $mode => $label): ?>
                        <button type="button" role="radio" aria-checked="<?php echo $mode === 'auto' ? 'true' : 'false'; ?>" data-osc-mode="<?php echo $mode; ?>"><?php echo $label; ?></button>
                    <?php endforeach; ?>
                </div>
                <label class="osc-reader"><span>Reader</span><input type="text" maxlength="120" value="Main Gate" data-osc-reader autocomplete="off"></label>
            </div>
            <form class="osc-form" data-osc-form autocomplete="off">
                <label for="osc-card" id="osc-scan-title"><span class="osc-scan-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 7V4h3M17 4h3v3M20 17v3h-3M7 20H4v-3M7 12h10M9 9v6m6-6v6"/></svg></span>Tap a campus ID</label>
                <div><input id="osc-card" type="text" maxlength="64" inputmode="numeric" placeholder="Waiting for a card…" data-osc-card autofocus><button type="submit">Record</button></div>
            </form>
            <div class="osc-result" data-osc-result data-state="idle" aria-live="polite">
                <span class="osc-result-icon" aria-hidden="true"><?php echo brand_logo(); ?></span>
                <div><strong data-osc-result-title>Ready</strong><span data-osc-result-detail>Taps are saved on this device first, then synced.</span></div>
                <span class="osc-dot" data-osc-result-dot hidden></span>
            </div>
            <?php if (admin_can('users.manage')): ?><button type="button" class="btn-sm osc-add-unknown" data-osc-add-unknown hidden>Add as temporary user</button><?php endif; ?>
            <p class="osc-roster" data-osc-roster>Card list not downloaded yet.</p>
            <?php if (admin_can('users.manage')): ?>
            <div class="osc-temp-actions"><button type="button" class="btn-outline btn-sm" data-osc-temp-open>Add temporary user</button><small class="muted">Works without internet: saved here, synced when the connection is back.</small></div>
            <section class="osc-temps" data-osc-temps hidden aria-labelledby="osc-temps-title">
                <h3 id="osc-temps-title">Temporary users added here</h3>
                <ul class="osc-list" data-osc-temp-list></ul>
            </section>
            <?php endif; ?>
        </section>

        <!-- Scanner accounts (gate stations, IoT devices) see no tap log: taps still queue and sync. -->
        <section class="card osc-log" aria-labelledby="osc-log-title"<?php echo staff_scanner_only() ? ' hidden' : ''; ?>>
            <header class="osc-log-head">
                <h2 id="osc-log-title">Taps on this device</h2>
                <div class="osc-filter" role="tablist" aria-label="Show taps">
                    <?php foreach (['all' => 'All', 'pending' => 'Waiting', 'failed' => 'Failed', 'synced' => 'Synced'] as $key => $label): ?>
                        <button type="button" role="tab" aria-selected="<?php echo $key === 'all' ? 'true' : 'false'; ?>" data-osc-filter="<?php echo $key; ?>"><?php echo $label; ?></button>
                    <?php endforeach; ?>
                </div>
            </header>
            <ul class="osc-list" data-osc-list></ul>
            <p class="osc-empty" data-osc-empty><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7V4h3M17 4h3v3M20 17v3h-3M7 20H4v-3M7 12h10M9 9v6m6-6v6"/></svg><strong>No taps yet</strong><span>Taps made on this device show here with their sync status.</span></p>
            <footer class="osc-legend"><span><i class="is-synced"></i>Synced</span><span><i class="is-pending"></i>Waiting to sync</span><span><i class="is-failed"></i>Failed, trying again</span></footer>
        </section>
    </main>
</div>
<?php if (admin_can('users.manage')): ?>
<dialog class="report-sheet history-report-sheet assign-card-dialog temporary-user-dialog" data-osc-temp-dialog aria-labelledby="osc-temp-title">
    <form method="dialog" data-osc-temp-form>
        <header class="report-sheet-head"><div class="report-sheet-title"><h2 id="osc-temp-title">Add temporary user</h2><p>For RFID only. Saved on this device and synced when there's internet; their first entry is saved too.</p></div></header>
        <div class="report-sheet-body temporary-user-fields">
            <label class="is-wide">RFID card number<input name="rfid" maxlength="64" required autocomplete="off" spellcheck="false" class="settings-mono" placeholder="Tap the card on the reader, or type its number" data-osc-temp-card></label>
            <label class="is-wide">Full name<input name="full_name" maxlength="200" required autocomplete="off"></label>
            <label>School ID number<input name="student_id" maxlength="30" required autocomplete="off"></label>
            <label>Gender<select name="sex" required><option value="" disabled selected>Choose…</option><?php foreach (SEX_OPTIONS as $key => $label): ?><option value="<?php echo e($key); ?>"><?php echo e($label); ?></option><?php endforeach; ?></select></label>
            <label>Course<select name="course" required><?php echo program_options($conn, '', ['student']); ?></select></label>
            <label>Year level<select name="year_level" required><option value="" disabled selected>Choose…</option><?php foreach ([1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th', 5 => '5th'] as $year => $label): ?><option value="<?php echo $year; ?>"><?php echo $label; ?> year</option><?php endforeach; ?></select></label>
            <p class="is-wide osc-temp-error" data-osc-temp-error role="alert" hidden></p>
        </div>
        <footer class="report-sheet-foot"><button type="button" class="btn-outline" data-osc-temp-close>Cancel</button><button type="submit">Add temporary user</button></footer>
    </form>
</dialog>
<?php endif; ?>
<noscript><p class="osc-signin">The offline scanner needs JavaScript.</p></noscript>
<script src="<?php echo e($asset('assets/js/scan-queue.js')); ?>"></script>
<script src="<?php echo e($asset('assets/js/admin-offline.js')); ?>"></script>
<script src="<?php echo e($asset('assets/js/offline-banner.js')); ?>"></script>
<script src="<?php echo e($asset('assets/js/offline-scanner.js')); ?>"></script>
<script src="<?php echo e($asset('assets/js/motion.js')); ?>"></script>
<script>
    (() => {
        // Kiosk touches: a live clock, and the result card pops in its colour on every tap (offline-scanner.js sets data-state).
        const time = document.querySelector('[data-osc-time]'), date = document.querySelector('[data-osc-date]');
        const tick = () => {
            const now = new Date();
            time.textContent = now.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' });
            date.textContent = now.toLocaleDateString([], { weekday: 'long', month: 'long', day: 'numeric' });
        };
        tick();
        setInterval(tick, 1000);
        const result = document.querySelector('[data-osc-result]');
        if (result) new MutationObserver(() => {
            result.classList.remove('is-new');
            void result.offsetWidth; // restart the animation
            result.classList.add('is-new');
        }).observe(result.querySelector('[data-osc-result-title]'), { childList: true, characterData: true, subtree: true });
    })();
</script>
</body>
</html>
