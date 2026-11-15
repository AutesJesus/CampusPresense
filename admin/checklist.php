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
if (isset($_GET['detail'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $valid = static fn(string $v) => ($d = DateTime::createFromFormat('!Y-m-d', $v)) && $d->format('Y-m-d') === $v ? $v : null;
    $df = $valid((string) ($_GET['from'] ?? '')); $dt = $valid((string) ($_GET['to'] ?? ''));
    $detail = $df && $dt && $df <= $dt ? test_checklist_detail($conn, (string) $_GET['detail'], $df, $dt) : null;
    if (!$detail) { http_response_code(404); echo json_encode(['ok' => false, 'message' => 'Those records could not be found.']); exit; }
    admin_audit_log($conn, 'test_checklist_records_viewed', 'test_checklist', null, ['list' => (string) $_GET['detail'], 'from' => $df, 'to' => $dt, 'rows' => count($detail['rows'])]);
    echo json_encode(['ok' => true] + $detail, JSON_UNESCAPED_UNICODE);
    exit;
}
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
    <div><h2>Test checklist</h2><p class="page-subtitle">Plan each test, run it, then record what happened. A ✓ means the data was recorded, not that the test passed.</p></div>
    <div class="dashboard-head-actions tc-head-actions">
        <a class="btn btn-outline" href="backup.php#reset"><?php echo $svg('<path d="m15 6-6 6 6 6"/>'); ?>Advanced settings</a>
        <a class="btn btn-outline" href="checklist.php?export=csv" data-native><?php echo $svg('<path d="M12 3v12m0 0-4.5-4.5M12 15l4.5-4.5M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/>'); ?>Manual records (CSV)</a>
        <button type="button" class="btn" data-print-page><?php echo $svg('<path d="M7 9V3h10v6M7 17H4.5A1.5 1.5 0 0 1 3 15.5v-5A1.5 1.5 0 0 1 4.5 9h15a1.5 1.5 0 0 1 1.5 1.5v5a1.5 1.5 0 0 1-1.5 1.5H17"/><path d="M7 14h10v7H7z"/>'); ?>Print / PDF</button>
    </div>
</div>

<nav class="tc-tabs" aria-label="Kind of evidence">
    <a href="checklist.php" class="<?php echo $tab === 'manual' ? 'is-active' : ''; ?>"<?php echo $tab === 'manual' ? ' aria-current="page"' : ''; ?>><?php echo $svg('<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13.5 6.5 4 4"/>'); ?><span><strong>1 · Manual input</strong><small>Run each test and type what you saw</small></span><b><?php echo $doneCount; ?> / <?php echo $total; ?> recorded</b></a>
    <a href="checklist.php?<?php echo e(http_build_query(['tab' => 'database', 'from' => $from, 'to' => $to])); ?>" class="<?php echo $tab === 'database' ? 'is-active' : ''; ?>"<?php echo $tab === 'database' ? ' aria-current="page"' : ''; ?>><?php echo $svg('<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v6c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 11v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>'); ?><span><strong>2 · From the database</strong><small>Numbers and findings written for you</small></span></a>
</nav>

<div class="tc-legend" aria-label="Where each test's evidence comes from">
    <span class="tc-kind is-db">● From the database</span><small>the system measures it</small>
    <span class="tc-kind is-both">◐ Partly</span><small>the database helps; you observe the rest</small>
    <span class="tc-kind is-manual">○ Needs manual input</span><small>people, a phone or a stopwatch</small>
</div>

<?php if ($tab === 'manual'):
    $pass = (int) ($resultCounts['pass'] ?? 0); $fail = (int) ($resultCounts['fail'] ?? 0); ?>
<section class="card tc-card" data-tc-item="meta">
    <div class="tc-card-head">
        <h3>Test details</h3>
        <div class="tc-score"><span class="is-pass"><?php echo $pass; ?> pass</span><span class="is-fail"><?php echo $fail; ?> fail</span><span><?php echo (int) ($resultCounts['not_run'] ?? 0); ?> not run</span><span><?php echo (int) ($resultCounts['na'] ?? 0); ?> N/A</span></div>
    </div>
    <div class="tc-meta-grid">
        <?php foreach (['researcher' => 'Researcher / team', 'build' => 'Build / version', 'dates' => 'Test dates', 'environment' => 'Environment / server', 'devices' => 'Devices / reader / browser'] as $key => $label): ?>
            <label><?php echo e($label); ?><input data-tc-field="<?php echo $key; ?>" maxlength="300" value="<?php echo e($meta[$key] ?? ''); ?>"></label>
        <?php endforeach; ?>
    </div>
    <fieldset class="tc-evidence-types"><legend>Evidence types used</legend>
        <?php foreach (['software' => 'Software simulation', 'physical' => 'Physical equipment', 'participants' => 'Participant tasks'] as $key => $label): ?>
            <label class="tc-chip-check"><input type="checkbox" data-tc-field="evidence" value="<?php echo $key; ?>"<?php echo in_array($key, $meta['evidence'] ?? [], true) ? ' checked' : ''; ?>><span><?php echo e($label); ?></span></label>
        <?php endforeach; ?>
    </fieldset>
    <p class="tc-tip"><?php echo $svg('<circle cx="12" cy="12" r="9"/><path d="M12 8h.01M11 12h1v5h1"/>'); ?><span><strong>Before each test:</strong> write down what you expect to happen, use test accounts only, and keep your own list of the taps or events you make.</span></p>
</section>

<?php foreach ($sections as $key => [$title, $sop, $prepare, $interpretation, $scenarios]):
    $ids = array_keys($scenarios);
    $sectionDone = count(array_filter($ids, static fn($id) => !empty($items[$id]['done'])));
    $sectionPass = count(array_filter($ids, static fn($id) => ($items[$id]['result'] ?? '') === 'pass'));
    $sectionFail = count(array_filter($ids, static fn($id) => ($items[$id]['result'] ?? '') === 'fail'));
    $notes = $items["notes:{$key}"] ?? []; ?>
<details class="card tc-section" id="tc-<?php echo e(strtolower($key)); ?>">
    <summary>
        <span class="tc-section-name"><strong><?php echo e($title); ?></strong><small><?php echo e($sop); ?> · <?php echo count($scenarios); ?> tests</small></span>
        <span class="tc-progress" title="<?php echo $sectionDone; ?> recorded · <?php echo $sectionPass; ?> pass · <?php echo $sectionFail; ?> fail">
            <span class="tc-progress-bar"><i class="is-pass" style="width:<?php echo round($sectionPass * 100 / count($scenarios)); ?>%"></i><i class="is-fail" style="width:<?php echo round($sectionFail * 100 / count($scenarios)); ?>%"></i><i class="is-other" style="width:<?php echo round(max(0, $sectionDone - $sectionPass - $sectionFail) * 100 / count($scenarios)); ?>%"></i></span>
            <b><?php echo $sectionDone; ?>/<?php echo count($scenarios); ?></b>
        </span>
        <span class="tc-chevron" aria-hidden="true"><?php echo $svg('<path d="m6 9 6 6 6-6"/>'); ?></span>
    </summary>
    <div class="tc-callout is-prepare"><?php echo $svg('<path d="M9 11l2 2 4-4"/><rect x="4" y="4" width="16" height="16" rx="3"/>'); ?><div><strong>Prepare first</strong><p><?php echo e($prepare); ?></p></div></div>
    <div class="tc-run" data-tc-item="notes:<?php echo e($key); ?>">
        <label>Run / date<input data-tc-field="run" maxlength="120" placeholder="e.g. Run 1 · Nov 18" value="<?php echo e($notes['run'] ?? ''); ?>"></label>
        <label>Tester / device<input data-tc-field="tester" maxlength="120" placeholder="e.g. Ana · gate PC, Chrome" value="<?php echo e($notes['tester'] ?? ''); ?>"></label>
    </div>
    <ol class="tc-list">
        <?php foreach ($scenarios as $id => [$name, $steps, $required, $kind]):
            $saved = $items[$id] ?? [];
            $result = $saved['result'] ?? '';
            $stepList = preg_split('/(?<=\.)\s+(?=[A-Z])/', trim($steps));
            $recordList = array_filter(array_map('trim', explode(';', rtrim($required, '.')))); ?>
        <li class="tc-row is-<?php echo e($kind); ?><?php echo !empty($saved['done']) ? ' is-done' : ''; ?><?php echo $result ? ' has-' . e($result) : ''; ?>" data-tc-item="<?php echo e($id); ?>" id="tc-<?php echo e(strtolower($id)); ?>">
            <div class="tc-row-head">
                <span class="tc-id"><?php echo e($id); ?></span>
                <h4><?php echo e($name); ?></h4>
                <span class="tc-kind <?php echo $kindLabel[$kind][1]; ?>"><?php echo $kindLabel[$kind][0]; ?></span>
                <span class="tc-status" data-tc-status><?php echo $result ? e(TEST_CHECKLIST_RESULTS[$result]) : (!empty($saved['done']) ? 'Recorded' : 'Not tested yet'); ?></span>
            </div>
            <div class="tc-row-body">
                <div class="tc-how">
                    <h5>How to test</h5>
                    <ol class="tc-steps"><?php foreach ($stepList as $step): ?><li><?php echo e($step); ?></li><?php endforeach; ?></ol>
                    <div class="tc-record"><h5>Record this</h5><ul><?php foreach ($recordList as $thing): ?><li><?php echo e(ucfirst($thing)); ?></li><?php endforeach; ?></ul></div>
                </div>
                <div class="tc-result">
                    <h5>Your result</h5>
                    <div class="tc-verdict" role="radiogroup" aria-label="Result for <?php echo e($id); ?>">
                        <?php foreach (['pass' => '✓ Pass', 'fail' => '✕ Fail', 'not_run' => 'Not run', 'na' => 'N/A'] as $value => $label): ?>
                            <label class="is-<?php echo $value; ?>"><input type="radio" name="result-<?php echo e($id); ?>" data-tc-field="result" value="<?php echo $value; ?>"<?php echo $result === $value ? ' checked' : ''; ?>><span><?php echo $label; ?></span></label>
                        <?php endforeach; ?>
                    </div>
                    <div class="tc-result-grid">
                        <label>Date tested<input type="date" data-tc-field="date" value="<?php echo e($saved['date'] ?? ''); ?>" max="<?php echo date('Y-m-d'); ?>"></label>
                        <label>Evidence ID<input data-tc-field="evidence" maxlength="200" placeholder="<?php echo e($id); ?>-R1" value="<?php echo e($saved['evidence'] ?? ''); ?>"></label>
                    </div>
                    <label class="tc-actual">What happened <small>(numbers with units)</small><textarea data-tc-field="actual" rows="3" maxlength="4000" placeholder="e.g. Entry recorded at 8:02:15 AM, saved in 9 ms, status changed to On campus"><?php echo e($saved['actual'] ?? ''); ?></textarea></label>
                    <div class="tc-result-foot">
                        <label class="tc-done"><input type="checkbox" data-tc-field="done"<?php echo !empty($saved['done']) ? ' checked' : ''; ?>><span>Data recorded</span></label>
                        <span class="tc-saved" data-tc-saved><?php echo !empty($saved['_at']) ? 'Saved ' . e(date('M j, g:i A', strtotime($saved['_at']))) : ''; ?></span>
                    </div>
                </div>
            </div>
        </li>
        <?php endforeach; ?>
    </ol>
    <div class="tc-notes" data-tc-item="notes:<?php echo e($key); ?>">
        <label>Notes for this section <small>conditions, expected data, repeated runs, open issues</small><textarea data-tc-field="notes" rows="3" maxlength="6000"><?php echo e($notes['notes'] ?? ''); ?></textarea></label>
    </div>
    <div class="tc-callout is-keep"><?php echo $svg('<path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/>'); ?><div><strong>Keep in mind</strong><p><?php echo e($interpretation); ?></p></div></div>
</details>
<?php endforeach; ?>

<?php else:
    // Numbers in a findings paragraph stand out (not ones inside test IDs like RFID-01 or HTML entities).
    // Dates (Nov 16, 2026) are left plain.
    $bold = static fn(string $text): string => preg_replace('/(?<![\w\-#&;])(?<!Jan |Feb |Mar |Apr |May |Jun |Jul |Aug |Sep |Oct |Nov |Dec )(?<!\d, )\d{1,3}(?:,\d{3})*(?:\.\d+)?(?:\s?(?:ms|min|s|h|%))?(?![\w\-]|,\s\d{4})/u', '<strong>$0</strong>', e($text));
    $toneText = ['good' => ['✓', 'Good'], 'warn' => ['!', 'Check'], 'bad' => ['✕', 'Problem']];
    $preset = static fn(int $days) => 'checklist.php?' . http_build_query(['tab' => 'database', 'from' => date('Y-m-d', strtotime('-' . ($days - 1) . ' days')), 'to' => date('Y-m-d')]); ?>
<form class="card tc-period" method="get" action="checklist.php">
    <?php echo $keepPeriods(null); ?>
    <span class="tc-period-label"><?php echo $svg('<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>'); ?>Measuring</span>
    <label class="visually-hidden" for="tc-from">From</label><input id="tc-from" type="date" name="from" value="<?php echo e($from); ?>" max="<?php echo date('Y-m-d'); ?>" required>
    <span class="tc-arrow" aria-hidden="true">→</span>
    <label class="visually-hidden" for="tc-to">To</label><input id="tc-to" type="date" name="to" value="<?php echo e($to); ?>" max="<?php echo date('Y-m-d'); ?>" required>
    <button type="submit">Measure</button>
    <span class="tc-presets"><?php foreach ([1 => 'Today', 7 => '7 days', 30 => '30 days', TEST_CHECKLIST_MAX_DAYS => TEST_CHECKLIST_MAX_DAYS . ' days'] as $days => $label): ?><a href="<?php echo e($preset($days)); ?>"<?php echo $from === date('Y-m-d', strtotime('-' . ($days - 1) . ' days')) && $to === date('Y-m-d') ? ' class="is-active"' : ''; ?>><?php echo $label; ?></a><?php endforeach; ?></span>
    <small>Counts only, never names · each section can use its own dates · measured <?php echo date('M j, g:i A'); ?></small>
</form>

<section class="card tc-overall">
    <div class="tc-card-head"><h3>Overall findings</h3><span class="tc-period-tag"><?php echo e(date('M j, Y', strtotime($from)) . ($from === $to ? '' : ' – ' . date('M j, Y', strtotime($to)))); ?></span></div>
    <p class="tc-paragraph" data-tc-paragraph><?php echo $bold($measured['overall']); ?></p>
    <button type="button" class="btn-outline btn-sm" data-tc-copy-text><?php echo $svg('<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h8"/>'); ?>Copy paragraph</button>
</section>

<?php $detailKeys = test_checklist_detail_keys();
foreach ($sections as $key => [$title, $sop, , $interpretation, $scenarios]): $m = $measured[$key]; [$sf, $st, $own] = $periods[$key];
    $byKind = array_count_values(array_column($scenarios, 3)); ?>
<section class="card tc-db-section" id="tc-db-<?php echo e(strtolower($key)); ?>">
    <header class="tc-db-head">
        <div><h3><?php echo e($title); ?></h3><small><?php echo e($sop); ?></small></div>
        <form class="tc-section-period" method="get" action="checklist.php#tc-db-<?php echo e(strtolower($key)); ?>">
            <?php echo $keepPeriods($key); ?>
            <input type="date" name="sf[<?php echo e($key); ?>]" value="<?php echo e($sf); ?>" max="<?php echo date('Y-m-d'); ?>" required aria-label="From">
            <span class="tc-arrow" aria-hidden="true">→</span>
            <input type="date" name="st[<?php echo e($key); ?>]" value="<?php echo e($st); ?>" max="<?php echo date('Y-m-d'); ?>" required aria-label="To">
            <button type="submit" class="btn-outline btn-sm">Measure</button>
            <?php if ($own): ?><a class="tc-period-reset" href="checklist.php?<?php echo e(http_build_query(['tab' => 'database', 'from' => $from, 'to' => $to] + array_filter(['sf' => array_map(static fn($p) => $p[0], array_filter($periods, static fn($p, $k) => $p[2] && $k !== $key, ARRAY_FILTER_USE_BOTH)), 'st' => array_map(static fn($p) => $p[1], array_filter($periods, static fn($p, $k) => $p[2] && $k !== $key, ARRAY_FILTER_USE_BOTH))]))); ?>#tc-db-<?php echo e(strtolower($key)); ?>">Use the page's dates</a><?php endif; ?>
        </form>
    </header>
    <div class="tc-tiles">
        <?php foreach ($m['metrics'] as $index => $metric): [$label, $value, $ids] = $metric; $tone = $metric[3] ?? null; $detail = $detailKeys[$key][$index] ?? null; ?>
        <div class="tc-tile<?php echo $tone ? ' is-' . $tone : ''; ?><?php echo $detail ? ' is-clickable' : ''; ?>"<?php if ($detail): ?> role="button" tabindex="0" data-tc-detail="<?php echo e($detail); ?>" data-from="<?php echo e($sf); ?>" data-to="<?php echo e($st); ?>" data-label="<?php echo e($label); ?>" title="See the records behind this number"<?php endif; ?>>
            <?php if ($tone): ?><span class="tc-tone" title="<?php echo $toneText[$tone][1]; ?>"><?php echo $toneText[$tone][0]; ?> <?php echo $toneText[$tone][1]; ?></span><?php endif; ?>
            <strong class="tc-tile-value"><?php echo e((string) $value); ?></strong>
            <span class="tc-tile-label"><?php echo e($label); ?></span>
            <?php if ($detail): ?><span class="tc-tile-view" aria-hidden="true">View records ›</span><?php endif; ?>
            <span class="tc-tile-foot"><span class="tc-tile-tests"><?php echo e(implode(' · ', $ids)); ?></span>
                <button type="button" class="tc-tile-add" data-tc-append="<?php echo e($ids[0]); ?>" data-text="<?php echo e($label . ': ' . $value . ' (from the database, ' . $sf . ' to ' . $st . ')'); ?>" title="Add this number to <?php echo e($ids[0]); ?>'s result in Manual input">+ <?php echo e($ids[0]); ?></button></span>
        </div>
        <?php endforeach; ?>
    </div>
    <div class="tc-finding">
        <h4><?php echo $svg('<path d="M4 19h16M4 15l4-4 4 3 7-8"/>'); ?>Findings <small><?php echo e(date('M j', strtotime($sf)) . ($sf === $st ? '' : ' – ' . date('M j, Y', strtotime($st)))); ?></small></h4>
        <p class="tc-paragraph" data-tc-paragraph><?php echo $bold($m['finding']); ?></p>
        <div class="tc-finding-actions">
            <button type="button" class="btn-outline btn-sm" data-tc-copy-text><?php echo $svg('<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h8"/>'); ?>Copy paragraph</button>
            <button type="button" class="btn-outline btn-sm" data-tc-to-notes="notes:<?php echo e($key); ?>">Add to this section's notes</button>
        </div>
    </div>
    <details class="tc-coverage">
        <summary>Which tests this covers: <span class="tc-kind is-db"><?php echo (int) ($byKind['db'] ?? 0); ?> measured</span> <span class="tc-kind is-both"><?php echo (int) ($byKind['both'] ?? 0); ?> partly</span> <span class="tc-kind is-manual"><?php echo (int) ($byKind['manual'] ?? 0); ?> need manual input</span></summary>
        <ul>
            <?php foreach ($scenarios as $id => [$name, , , $kind]): ?>
                <li class="<?php echo $kindLabel[$kind][1]; ?>"><b><?php echo e($id); ?></b><span><?php echo e($name); ?></span><span class="tc-kind <?php echo $kindLabel[$kind][1]; ?>"><?php echo $kindLabel[$kind][0]; ?></span></li>
            <?php endforeach; ?>
        </ul>
    </details>
    <div class="tc-callout is-keep"><?php echo $svg('<path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/>'); ?><div><strong>Keep in mind</strong><p><?php echo e($interpretation); ?></p></div></div>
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
            else if (field.type === 'radio') { if (field.checked) data[key] = field.value; else if (data[key] === field.value) data[key] = ''; }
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
            const response = await fetch('checklist.php', { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } });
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
        if (field.dataset.tcField === 'done' || field.dataset.tcField === 'result') showStatus(field.closest('.tc-row'));
        clearTimeout(timers[item]);
        timers[item] = setTimeout(() => save(item), field.tagName === 'TEXTAREA' || field.type === 'text' || !field.type || field.type === 'search' ? 700 : 0);
    });
    // The status pill and colour of a test follow its result (and Data recorded).
    const resultNames = { pass: 'Pass', fail: 'Fail', not_run: 'Not run', na: 'Not applicable' };
    function showStatus(row) {
        if (!row) return;
        const result = row.querySelector('[data-tc-field="result"]:checked')?.value || '';
        const done = row.querySelector('[data-tc-field="done"]').checked;
        Object.keys(resultNames).forEach((key) => row.classList.toggle(`has-${key}`, key === result));
        row.classList.toggle('is-done', done);
        row.querySelector('[data-tc-status]').textContent = result ? resultNames[result] : done ? 'Recorded' : 'Not tested yet';
    }
    // Clicking the chosen result again clears it.
    document.addEventListener('click', (event) => {
        const radio = event.target.closest('.tc-verdict input');
        if (!radio) return;
        if (radio.dataset.was === '1') { radio.checked = false; radio.dataset.was = ''; radio.dispatchEvent(new Event('input', { bubbles: true })); return; }
        radio.closest('.tc-verdict').querySelectorAll('input').forEach((other) => { other.dataset.was = other === radio ? '1' : ''; });
    });
    document.querySelectorAll('.tc-verdict input:checked').forEach((radio) => { radio.dataset.was = '1'; });
    // The records behind a number: click (or Enter on) a tile.
    const records = document.createElement('dialog');
    records.className = 'report-sheet tc-records';
    records.setAttribute('aria-labelledby', 'tc-records-title');
    document.body.appendChild(records);
    const esc = (text) => String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const day = (value) => new Date(`${value}T12:00:00`).toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' });
    async function openRecords(tile) {
        const { tcDetail, from, to, label } = tile.dataset;
        records.innerHTML = `<header class="report-sheet-head"><div class="report-sheet-title"><h2 id="tc-records-title">${esc(label)}</h2><p>Loading…</p></div><button type="button" class="user-manage-close" data-records-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>`;
        records.showModal();
        try {
            const response = await fetch(`checklist.php?detail=${encodeURIComponent(tcDetail)}&from=${from}&to=${to}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const data = await response.json();
            if (!data.ok) throw new Error(data.message || 'Could not load the records.');
            const period = from === to ? day(from) : `${day(from)} – ${day(to)}`;
            records.innerHTML = `<header class="report-sheet-head"><div class="report-sheet-title"><h2 id="tc-records-title">${esc(data.title)}</h2><p>${esc(label)} · ${period} · <strong>${data.rows.length}</strong> record${data.rows.length === 1 ? '' : 's'}</p></div>`
                + `<button type="button" class="user-manage-close" data-records-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>`
                + `<div class="report-sheet-body">${data.note ? `<p class="tc-records-note">${esc(data.note)}</p>` : ''}`
                + (data.rows.length ? `<label class="user-filter-search tc-records-filter"><span class="visually-hidden">Filter</span><input type="search" placeholder="Filter these records" data-records-filter></label>`
                    + `<div class="tc-records-wrap"><table class="tc-records-table"><thead><tr><th>#</th>${data.columns.map((c) => `<th>${esc(c)}</th>`).join('')}</tr></thead><tbody>`
                    + data.rows.map((row, i) => `<tr><td>${i + 1}</td>${row.map((cell) => `<td>${esc(cell)}</td>`).join('')}</tr>`).join('') + '</tbody></table></div>'
                    : '<p class="tc-records-empty">No records for this number in this period.</p>')
                + `<p class="tc-records-privacy">Names are censored and card numbers masked. Opening this list is recorded in the audit log.</p></div>`;
            records.querySelector('[data-records-filter]')?.focus();
        } catch (error) {
            records.querySelector('.report-sheet-title p').textContent = error.message;
        }
    }
    document.addEventListener('click', (event) => {
        const tile = event.target.closest('[data-tc-detail]');
        if (tile && !event.target.closest('.tc-tile-add')) openRecords(tile);
        if (event.target.closest('[data-records-close]') || event.target === records) records.close();
    });
    document.addEventListener('keydown', (event) => {
        const tile = event.target.closest?.('[data-tc-detail]');
        if (tile && event.target === tile && (event.key === 'Enter' || event.key === ' ')) { event.preventDefault(); openRecords(tile); }
    });
    records.addEventListener('input', (event) => {
        if (!event.target.matches('[data-records-filter]')) return;
        const text = event.target.value.trim().toLowerCase();
        records.querySelectorAll('tbody tr').forEach((row) => { row.hidden = text !== '' && !row.textContent.toLowerCase().includes(text); });
    });
    // Printing: every section open, so the paper has all of them.
    const openAll = () => document.querySelectorAll('.tc-section, .tc-coverage').forEach((section) => { section.open = true; });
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
