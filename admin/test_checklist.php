<?php
// Test checklist: the simulation checklist and data collection for the capstone. Two kinds of evidence: Manual input
// (what testers observed, saved for the whole team) and From the database (measured from stored records, with a
// findings paragraph per section). Hidden page reached from the unlocked Advanced database settings, like Map Studio.
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/data_reset.php';
require_once __DIR__ . '/../includes/test_checklist.php';
require_admin();
$saving = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'save';
require_permission('backup.manage', $saving);
$adminId = (int) current_admin()['id'];

// Saving needs the permission but not a fresh unlock, so a long test session isn't lost when the unlock times out.
if ($saving) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $clean = test_checklist_save($conn, (string) ($_POST['item'] ?? ''), (array) json_decode((string) ($_POST['data'] ?? ''), true), $adminId);
    if ($clean === null) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => 'That checklist item does not exist. Reload the page.']);
        exit;
    }
    echo json_encode(['ok' => true, 'savedAt' => date('g:i A')]);
    exit;
}

if (!data_reset_unlocked($adminId)) {
    flash('error', 'Unlock Advanced database settings first.');
    redirect('backup.php#reset');
}

$sections = test_checklist_sections();
$items = test_checklist_load($conn);
$tab = ($_GET['tab'] ?? '') === 'database' ? 'database' : 'manual';
// The database period: the last 7 days unless chosen, at most TEST_CHECKLIST_MAX_DAYS.
$day = static function (string $value, string $fallback): string {
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value && $value <= date('Y-m-d') ? $value : $fallback;
};
$to = $day((string) ($_GET['to'] ?? ''), date('Y-m-d'));
$from = $day((string) ($_GET['from'] ?? ''), date('Y-m-d', strtotime($to . ' -6 days')));
if ($from > $to) [$from, $to] = [$to, $from];
if ((strtotime($to) - strtotime($from)) / 86400 >= TEST_CHECKLIST_MAX_DAYS) $from = date('Y-m-d', strtotime($to . ' -' . (TEST_CHECKLIST_MAX_DAYS - 1) . ' days'));
$measured = $tab === 'database' ? test_checklist_measure($conn, $from, $to) : null;
// Each section can have its own period (?sf[RFID]=…&st[RFID]=…); sections sharing a period are measured once.
$periods = [];
if ($measured) {
    $cache = ["{$from}|{$to}" => $measured];
    foreach (array_keys(test_checklist_sections()) as $key) {
        $sf = $day((string) ($_GET['sf'][$key] ?? ''), ''); $st = $day((string) ($_GET['st'][$key] ?? ''), '');
        if ($sf === '' || $st === '') { $periods[$key] = [$from, $to, false]; continue; }
        if ($sf > $st) [$sf, $st] = [$st, $sf];
        if ((strtotime($st) - strtotime($sf)) / 86400 >= TEST_CHECKLIST_MAX_DAYS) $sf = date('Y-m-d', strtotime($st . ' -' . (TEST_CHECKLIST_MAX_DAYS - 1) . ' days'));
        $cache["{$sf}|{$st}"] ??= test_checklist_measure($conn, $sf, $st);
        $measured[$key] = $cache["{$sf}|{$st}"][$key];
        $periods[$key] = [$sf, $st, true];
    }
}
/** Hidden fields that keep the page period and the other sections' periods when one form is sent. */
$keepPeriods = static function (?string $except) use ($from, $to, $periods): string {
    $html = '<input type="hidden" name="tab" value="database">';
    if ($except !== null) $html .= '<input type="hidden" name="from" value="' . e($from) . '"><input type="hidden" name="to" value="' . e($to) . '">';
    foreach ($periods as $key => [$sf, $st, $own]) {
        if (!$own || $key === $except) continue;
        $html .= '<input type="hidden" name="sf[' . e($key) . ']" value="' . e($sf) . '"><input type="hidden" name="st[' . e($key) . ']" value="' . e($st) . '">';
    }
    return $html;
};

// Manual records as CSV, for the appendix of the paper.
if (($_GET['export'] ?? '') === 'csv') {
    admin_audit_log($conn, 'test_checklist_exported', 'test_checklist', null, []);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="test-checklist-' . date('Y-m-d') . '.csv"');
    $csv = fopen('php://output', 'w');
    fputcsv($csv, ['Section', 'Scenario', 'Title', 'Evidence source', 'Date tested', 'Done', 'Result', 'Actual data', 'Evidence ID', 'Last saved']);
    $source = ['db' => 'From the database', 'both' => 'Database and manual', 'manual' => 'Manual input'];
    foreach ($sections as $key => [$title, , , , $scenarios]) {
        foreach ($scenarios as $id => [$name, , , $kind]) {
            $saved = $items[$id] ?? [];
            fputcsv($csv, [$title, $id, $name, $source[$kind], $saved['date'] ?? '', !empty($saved['done']) ? 'Yes' : 'No', TEST_CHECKLIST_RESULTS[$saved['result'] ?? ''] ?? '', $saved['actual'] ?? '', $saved['evidence'] ?? '', $saved['_at'] ?? '']);
        }
    }
    fclose($csv);
    exit;
}

$total = array_sum(array_map(static fn($s) => count($s[4]), $sections));
$doneCount = count(array_filter($items, static fn($v, $k) => !empty($v['done']) && !str_contains($k, ':') && $k !== 'meta', ARRAY_FILTER_USE_BOTH));
$resultCounts = array_count_values(array_filter(array_map(static fn($v) => $v['result'] ?? '', array_filter($items, static fn($k) => !str_contains($k, ':') && $k !== 'meta', ARRAY_FILTER_USE_KEY))));
$meta = $items['meta'] ?? [];
$kindLabel = ['db' => ['From the database', 'is-db'], 'both' => ['Partly from the database', 'is-both'], 'manual' => ['Needs manual input', 'is-manual']];

$activeNav = 'backup';
$pageTitle = 'Test checklist | Campus Presence';
$pageHeading = 'Test checklist';
require __DIR__ . '/../includes/admin_layout_start.php';
$svg = static fn(string $path): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $path . '</svg>';
?>
<div class="dashboard-head">
    <div><h2>Test checklist</h2><p class="page-subtitle">Simulation checklist and data collection · a check means the data was recorded, not that the test passed</p></div>
    <div class="dashboard-head-actions tc-head-actions">
        <a class="btn btn-outline" href="backup.php#reset"><?php echo $svg('<path d="m15 6-6 6 6 6"/>'); ?>Advanced settings</a>
        <a class="btn btn-outline" href="test_checklist.php?export=csv" data-native><?php echo $svg('<path d="M12 3v12m0 0-4.5-4.5M12 15l4.5-4.5M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/>'); ?>Manual records (CSV)</a>
        <button type="button" class="btn btn-outline" data-print-page><?php echo $svg('<path d="M7 9V3h10v6M7 17H4.5A1.5 1.5 0 0 1 3 15.5v-5A1.5 1.5 0 0 1 4.5 9h15a1.5 1.5 0 0 1 1.5 1.5v5a1.5 1.5 0 0 1-1.5 1.5H17"/><path d="M7 14h10v7H7z"/>'); ?>Print / PDF</button>
    </div>
</div>

<nav class="tc-tabs" aria-label="Kind of evidence">
    <a href="test_checklist.php" class="<?php echo $tab === 'manual' ? 'is-active' : ''; ?>"<?php echo $tab === 'manual' ? ' aria-current="page"' : ''; ?>><?php echo $svg('<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13.5 6.5 4 4"/>'); ?><span><strong>1 · Manual input</strong><small>What testers observed</small></span><b><?php echo $doneCount; ?> / <?php echo $total; ?></b></a>
    <a href="test_checklist.php?<?php echo e(http_build_query(['tab' => 'database', 'from' => $from, 'to' => $to])); ?>" class="<?php echo $tab === 'database' ? 'is-active' : ''; ?>"<?php echo $tab === 'database' ? ' aria-current="page"' : ''; ?>><?php echo $svg('<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v6c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 11v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>'); ?><span><strong>2 · From the database</strong><small>Measured from stored records, with findings</small></span></a>
</nav>

<p class="tc-legend"><span class="tc-kind is-db">From the database</span><span class="tc-kind is-both">Partly from the database</span><span class="tc-kind is-manual">Needs manual input</span><small>Each scenario shows where its evidence comes from.</small></p>

<?php if ($tab === 'manual'): ?>
<section class="card tc-card" data-tc-item="meta">
    <h3>Test details</h3>
    <div class="tc-meta-grid">
        <?php foreach (['researcher' => 'Researcher / team', 'build' => 'Test build / version', 'dates' => 'Test dates', 'environment' => 'Test environment / server', 'devices' => 'Devices / reader / browser'] as $key => $label): ?>
            <label><?php echo e($label); ?><input data-tc-field="<?php echo $key; ?>" maxlength="300" value="<?php echo e($meta[$key] ?? ''); ?>"></label>
        <?php endforeach; ?>
        <fieldset><legend>Evidence types used</legend>
            <?php foreach (['software' => 'Software simulation', 'physical' => 'Physical equipment', 'participants' => 'Participant tasks'] as $key => $label): ?>
                <label class="tc-check"><input type="checkbox" data-tc-field="evidence" value="<?php echo $key; ?>"<?php echo in_array($key, $meta['evidence'] ?? [], true) ? ' checked' : ''; ?>><?php echo e($label); ?></label>
            <?php endforeach; ?>
        </fieldset>
    </div>
    <p class="tc-hint">Set the expected result and acceptance criteria before each run. Use synthetic accounts and an independent expected-event list. Results: <?php echo (int) ($resultCounts['pass'] ?? 0); ?> pass · <?php echo (int) ($resultCounts['fail'] ?? 0); ?> fail · <?php echo (int) ($resultCounts['not_run'] ?? 0); ?> not run · <?php echo (int) ($resultCounts['na'] ?? 0); ?> not applicable.</p>
</section>

<?php foreach ($sections as $key => [$title, $sop, $prepare, $interpretation, $scenarios]):
    $sectionDone = count(array_filter(array_keys($scenarios), static fn($id) => !empty($items[$id]['done'])));
    $notes = $items["notes:{$key}"] ?? []; ?>
<details class="card tc-section" id="tc-<?php echo e(strtolower($key)); ?>">
    <summary><span><strong><?php echo e($title); ?></strong><small><?php echo e($sop); ?></small></span><b><?php echo $sectionDone; ?> / <?php echo count($scenarios); ?> recorded</b></summary>
    <p class="tc-prepare"><strong>Prepare first.</strong> <?php echo e($prepare); ?></p>
    <div class="tc-run" data-tc-item="notes:<?php echo e($key); ?>">
        <label>Run / date<input data-tc-field="run" maxlength="120" value="<?php echo e($notes['run'] ?? ''); ?>"></label>
        <label>Tester / device<input data-tc-field="tester" maxlength="120" value="<?php echo e($notes['tester'] ?? ''); ?>"></label>
    </div>
    <ol class="tc-list">
        <?php foreach ($scenarios as $id => [$name, $steps, $required, $kind]): $saved = $items[$id] ?? []; ?>
        <li class="tc-row<?php echo !empty($saved['done']) ? ' is-done' : ''; ?>" data-tc-item="<?php echo e($id); ?>" id="tc-<?php echo e(strtolower($id)); ?>">
            <label class="tc-done" title="Data recorded (not the same as passing)"><input type="checkbox" data-tc-field="done"<?php echo !empty($saved['done']) ? ' checked' : ''; ?>><span class="visually-hidden">Data recorded for <?php echo e($id); ?></span></label>
            <div class="tc-what">
                <p class="tc-title"><b><?php echo e($id); ?></b> <?php echo e($name); ?> <span class="tc-kind <?php echo $kindLabel[$kind][1]; ?>"><?php echo $kindLabel[$kind][0]; ?></span></p>
                <p class="tc-steps"><?php echo e($steps); ?></p>
                <p class="tc-required"><span>Data required:</span> <?php echo e($required); ?></p>
            </div>
            <div class="tc-entry">
                <label class="visually-hidden" for="tc-actual-<?php echo e($id); ?>">Actual data for <?php echo e($id); ?></label>
                <textarea id="tc-actual-<?php echo e($id); ?>" data-tc-field="actual" rows="2" maxlength="4000" placeholder="Actual data / measurements (with units)"><?php echo e($saved['actual'] ?? ''); ?></textarea>
                <div class="tc-entry-row">
                    <input type="date" data-tc-field="date" value="<?php echo e($saved['date'] ?? ''); ?>" max="<?php echo date('Y-m-d'); ?>" aria-label="Date tested for <?php echo e($id); ?>" title="Date tested">
                    <select data-tc-field="result" aria-label="Result for <?php echo e($id); ?>"><?php foreach (TEST_CHECKLIST_RESULTS as $value => $label): ?><option value="<?php echo $value; ?>"<?php echo ($saved['result'] ?? '') === $value ? ' selected' : ''; ?>><?php echo $label; ?></option><?php endforeach; ?></select>
                    <input data-tc-field="evidence" maxlength="200" placeholder="Evidence ID, e.g. <?php echo e($id); ?>-R1" value="<?php echo e($saved['evidence'] ?? ''); ?>" aria-label="Evidence ID for <?php echo e($id); ?>">
                    <span class="tc-saved" data-tc-saved><?php echo !empty($saved['_at']) ? 'Saved ' . e(date('M j, g:i A', strtotime($saved['_at']))) : ''; ?></span>
                </div>
            </div>
        </li>
        <?php endforeach; ?>
    </ol>
    <div class="tc-notes" data-tc-item="notes:<?php echo e($key); ?>">
        <label>Conditions / expected dataset / repeated runs / unresolved issues<textarea data-tc-field="notes" rows="3" maxlength="6000"><?php echo e($notes['notes'] ?? ''); ?></textarea></label>
    </div>
    <p class="tc-interpret"><strong>Interpretation.</strong> <?php echo e($interpretation); ?></p>
</details>
<?php endforeach; ?>

<?php else: ?>
<form class="card tc-period" method="get" action="test_checklist.php">
    <?php echo $keepPeriods(null); ?>
    <label>From<input type="date" name="from" value="<?php echo e($from); ?>" max="<?php echo date('Y-m-d'); ?>" required></label>
    <label>To<input type="date" name="to" value="<?php echo e($to); ?>" max="<?php echo date('Y-m-d'); ?>" required></label>
    <button type="submit">Measure</button>
    <small>The period for every section and the overall findings; each section below can also have its own dates. Up to <?php echo TEST_CHECKLIST_MAX_DAYS; ?> days. Counts and timings only, never names. Measured <?php echo date('M j, Y g:i A'); ?>.</small>
</form>

<section class="card tc-finding tc-overall">
    <h3>Overall findings</h3>
    <p data-tc-paragraph><?php echo e($measured['overall']); ?></p>
    <button type="button" class="btn-outline btn-sm" data-tc-copy-text>Copy paragraph</button>
</section>

<?php foreach ($sections as $key => [$title, $sop, , $interpretation, $scenarios]): $m = $measured[$key]; [$sf, $st, $own] = $periods[$key]; ?>
<section class="card tc-db-section" id="tc-db-<?php echo e(strtolower($key)); ?>">
    <header><h3><?php echo e($title); ?></h3><small><?php echo e($sop); ?></small>
        <form class="tc-section-period" method="get" action="test_checklist.php#tc-db-<?php echo e(strtolower($key)); ?>">
            <?php echo $keepPeriods($key); ?>
            <label>From<input type="date" name="sf[<?php echo e($key); ?>]" value="<?php echo e($sf); ?>" max="<?php echo date('Y-m-d'); ?>" required></label>
            <label>To<input type="date" name="st[<?php echo e($key); ?>]" value="<?php echo e($st); ?>" max="<?php echo date('Y-m-d'); ?>" required></label>
            <button type="submit" class="btn-outline btn-sm">Measure</button>
            <?php if ($own): ?><a class="tc-period-reset" href="test_checklist.php?<?php echo e(http_build_query(['tab' => 'database', 'from' => $from, 'to' => $to] + array_filter(['sf' => array_map(static fn($p) => $p[0], array_filter($periods, static fn($p, $k) => $p[2] && $k !== $key, ARRAY_FILTER_USE_BOTH)), 'st' => array_map(static fn($p) => $p[1], array_filter($periods, static fn($p, $k) => $p[2] && $k !== $key, ARRAY_FILTER_USE_BOTH))]))); ?>#tc-db-<?php echo e(strtolower($key)); ?>">Use the page's dates</a><?php endif; ?>
        </form>
    </header>
    <table class="tc-metrics">
        <thead><tr><th scope="col">Measure</th><th scope="col">Value</th><th scope="col">Supports</th><th scope="col"><span class="visually-hidden">Copy</span></th></tr></thead>
        <tbody>
        <?php foreach ($m['metrics'] as [$label, $value, $ids]): ?>
            <tr><td><?php echo e($label); ?></td><td class="tc-value"><?php echo e((string) $value); ?></td><td><?php echo e(implode(', ', $ids)); ?></td>
                <td><button type="button" class="btn-outline btn-sm" data-tc-append="<?php echo e($ids[0]); ?>" data-text="<?php echo e($label . ': ' . $value . ' (from the database, ' . $sf . ' to ' . $st . ')'); ?>" title="Add this to <?php echo e($ids[0]); ?>'s actual data in Manual input">Add to <?php echo e($ids[0]); ?></button></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="tc-finding">
        <h4>Findings</h4>
        <p data-tc-paragraph><?php echo e($m['finding']); ?></p>
        <div class="tc-finding-actions">
            <button type="button" class="btn-outline btn-sm" data-tc-copy-text>Copy paragraph</button>
            <button type="button" class="btn-outline btn-sm" data-tc-to-notes="notes:<?php echo e($key); ?>">Add to this section's notes</button>
        </div>
    </div>
    <ul class="tc-coverage">
        <?php foreach ($scenarios as $id => [$name, , , $kind]): ?>
            <li class="<?php echo $kindLabel[$kind][1]; ?>"><b><?php echo e($id); ?></b> <?php echo e($name); ?><span class="tc-kind <?php echo $kindLabel[$kind][1]; ?>"><?php echo $kindLabel[$kind][0]; ?></span></li>
        <?php endforeach; ?>
    </ul>
    <p class="tc-interpret"><strong>Interpretation.</strong> <?php echo e($interpretation); ?></p>
</section>
<?php endforeach; ?>
<?php endif; ?>

<script>
(() => {
    // Saves each record as it changes (the whole team shares them). Text waits until typing pauses.
    const csrf = <?php echo json_encode(csrf_token()); ?>;
    const saved = <?php echo json_encode(array_map(static fn($v) => array_diff_key($v, ['_at' => true]), $items), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    const timers = {};
    const collect = (item) => {
        const data = { ...(saved[item] || {}) };
        document.querySelectorAll(`[data-tc-item="${CSS.escape(item)}"] [data-tc-field]`).forEach((field) => {
            const key = field.dataset.tcField;
            if (key === 'evidence' && field.type === 'checkbox') { data.evidence = Array.isArray(data.evidence) ? data.evidence : []; data.evidence = data.evidence.filter((v) => v !== field.value); if (field.checked) data.evidence.push(field.value); }
            else if (field.type === 'checkbox') data[key] = field.checked;
            else data[key] = field.value;
        });
        return data;
    };
    const save = async (item, data = collect(item)) => {
        saved[item] = data;
        const stamp = document.querySelector(`[data-tc-item="${CSS.escape(item)}"] [data-tc-saved]`);
        if (stamp) stamp.textContent = 'Saving…';
        try {
            const body = new URLSearchParams({ _csrf: csrf, action: 'save', item, data: JSON.stringify(data) });
            const response = await fetch('test_checklist.php', { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const answer = await response.json();
            if (!answer.ok) throw new Error(answer.message || 'Not saved');
            if (stamp) stamp.textContent = `Saved ${answer.savedAt}`;
        } catch (error) {
            if (stamp) stamp.textContent = `Not saved: ${error.message}. Try again.`;
        }
    };
    document.addEventListener('input', (event) => {
        const field = event.target.closest('[data-tc-field]');
        const item = field?.closest('[data-tc-item]')?.dataset.tcItem;
        if (!item) return;
        if (field.dataset.tcField === 'done') field.closest('.tc-row')?.classList.toggle('is-done', field.checked);
        clearTimeout(timers[item]);
        timers[item] = setTimeout(() => save(item), field.tagName === 'TEXTAREA' || field.type === 'text' || !field.type || field.type === 'search' ? 700 : 0);
    });
    // Printing: every section open, so the paper has all of them.
    const openAll = () => document.querySelectorAll('.tc-section').forEach((section) => { section.open = true; });
    window.addEventListener('beforeprint', openAll);
    document.addEventListener('campus:print', openAll);
    // From the database: copy a paragraph, or put a measure / finding into the manual records.
    const flash = (button, text) => { const before = button.textContent; button.textContent = text; setTimeout(() => { button.textContent = before; }, 1600); };
    document.addEventListener('click', async (event) => {
        const copy = event.target.closest('[data-tc-copy-text]');
        if (copy) {
            const text = copy.closest('section, .tc-finding').querySelector('[data-tc-paragraph]').textContent.trim();
            try { await navigator.clipboard.writeText(text); flash(copy, 'Copied'); } catch (_) { flash(copy, 'Select and copy'); }
            return;
        }
        const append = event.target.closest('[data-tc-append]');
        if (append) {
            const item = append.dataset.tcAppend, data = { ...(saved[item] || {}) };
            if ((data.actual || '').includes(append.dataset.text)) { flash(append, 'Already there'); return; }
            data.actual = [data.actual, append.dataset.text].filter(Boolean).join('\n');
            await save(item, data);
            flash(append, 'Added');
            return;
        }
        const notes = event.target.closest('[data-tc-to-notes]');
        if (notes) {
            const item = notes.dataset.tcToNotes, data = { ...(saved[item] || {}) };
            const text = 'Findings (from the database): ' + notes.closest('.tc-finding').querySelector('[data-tc-paragraph]').textContent.trim();
            if ((data.notes || '').includes(text)) { flash(notes, 'Already there'); return; }
            data.notes = [data.notes, text].filter(Boolean).join('\n\n');
            await save(item, data);
            flash(notes, 'Added');
        }
    });
})();
</script>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
