<?php
// Overall data: every kind of data the system has gathered on one printable sheet (counts and summaries only, never
// names). Hidden page reached from the unlocked Advanced database settings, like Map Studio and the Test checklist.
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/data_reset.php';
require_once __DIR__ . '/../includes/overall_report.php';
require_admin();
require_permission('backup.manage');
$adminId = (int) current_admin()['id'];
if (!data_reset_unlocked($adminId)) {
    flash('error', 'Unlock Advanced database settings first.');
    redirect('backup.php#reset');
}

// The period: all time unless chosen (from the first record the system has to today).
$valid = static function (string $value): ?string {
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value && $value <= date('Y-m-d') ? $value : null;
};
$firstRecord = (string) ($conn->query('SELECT LEAST(COALESCE((SELECT MIN(scanned_at) FROM rfid_scans), NOW()), COALESCE((SELECT MIN(created_at) FROM users), NOW()))')->fetch_row()[0] ?? '');
$allFrom = $firstRecord !== '' ? date('Y-m-d', strtotime($firstRecord)) : date('Y-m-d');
$to = $valid((string) ($_GET['to'] ?? '')) ?? date('Y-m-d');
$from = $valid((string) ($_GET['from'] ?? '')) ?? $allFrom;
if ($from > $to) [$from, $to] = [$to, $from];
$isAllTime = $from === $allFrom && $to === date('Y-m-d');
$sections = overall_report($conn, $from, $to);
admin_audit_log($conn, 'overall_data_viewed', 'report', null, ['from' => $from, 'to' => $to]);

$activeNav = 'backup';
$pageTitle = 'Overall data | Campus Presence';
$pageHeading = 'Overall data';
require __DIR__ . '/../includes/admin_layout_start.php';
$svg = static fn(string $path): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $path . '</svg>';
$quick = [
    'All time' => [$allFrom, date('Y-m-d')],
    'This month' => [date('Y-m-01'), date('Y-m-d')],
    'Last 30 days' => [date('Y-m-d', strtotime('-29 days')), date('Y-m-d')],
    'Last 7 days' => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')],
];
?>
<div class="dashboard-head">
    <div><h2>Overall data</h2><p class="page-subtitle">Everything the system has gathered, on one sheet: counts and summaries only, never names. <?php echo $isAllTime ? 'All time' : 'From ' . e(date('M j, Y', strtotime($from))) . ' to ' . e(date('M j, Y', strtotime($to))); ?>.</p></div>
    <div class="dashboard-head-actions tc-head-actions">
        <a class="btn btn-outline" href="backup.php#reset"><?php echo $svg('<path d="m15 6-6 6 6 6"/>'); ?>Advanced settings</a>
        <button type="button" class="btn" data-print-page><?php echo $svg('<path d="M7 9V3h10v6M7 17H4.5A1.5 1.5 0 0 1 3 15.5v-5A1.5 1.5 0 0 1 4.5 9h15a1.5 1.5 0 0 1 1.5 1.5v5a1.5 1.5 0 0 1-1.5 1.5H17"/><path d="M7 14h10v7H7z"/>'); ?>Print / PDF</button>
    </div>
</div>

<form class="card ov-period" method="get" action="overall.php">
    <div class="ov-quick" aria-label="Quick periods">
        <?php foreach ($quick as $name => [$qf, $qt]): ?>
            <a class="ov-chip<?php echo $from === $qf && $to === $qt ? ' is-active' : ''; ?>" href="overall.php?<?php echo e(http_build_query(['from' => $qf, 'to' => $qt])); ?>"><?php echo e($name); ?></a>
        <?php endforeach; ?>
    </div>
    <label>From<input type="date" name="from" value="<?php echo e($from); ?>" max="<?php echo e(date('Y-m-d')); ?>"></label>
    <label>To<input type="date" name="to" value="<?php echo e($to); ?>" max="<?php echo e(date('Y-m-d')); ?>"></label>
    <button type="submit" class="btn btn-outline btn-sm">Show</button>
    <p class="muted ov-period-note">Accounts, staff, temporary users and the map are counted as they are now; everything that happens over time uses this period.</p>
</form>

<nav class="card ov-contents" aria-label="Sections">
    <strong>Contents</strong>
    <ol><?php foreach ($sections as $section): ?><li><a href="#ov-<?php echo e($section['id']); ?>"><?php echo e($section['title']); ?></a></li><?php endforeach; ?></ol>
</nav>

<?php foreach ($sections as $number => $section): ?>
<section class="card ov-section" id="ov-<?php echo e($section['id']); ?>" aria-labelledby="ov-<?php echo e($section['id']); ?>-title">
    <header class="ov-section-head">
        <h3 id="ov-<?php echo e($section['id']); ?>-title"><span><?php echo $number + 1; ?></span><?php echo e($section['title']); ?></h3>
        <p class="muted"><?php echo e($section['intro']); ?></p>
    </header>
    <?php if ($section['stats']): ?>
    <dl class="ov-stats">
        <?php foreach ($section['stats'] as [$label, $value, $note]): ?>
            <div><dt><?php echo e($label); ?></dt><dd><?php echo e((string) $value); ?></dd><?php if ($note !== ''): ?><small><?php echo e($note); ?></small><?php endif; ?></div>
        <?php endforeach; ?>
    </dl>
    <?php endif; ?>
    <?php foreach ($section['tables'] as $table): ?>
    <div class="ov-table">
        <h4><?php echo e($table['title']); ?></h4>
        <?php if (!$table['rows']): ?>
            <p class="muted ov-empty">No records for this yet.</p>
        <?php else: ?>
        <div class="table-wrap"><table class="users-table">
            <thead><tr><?php foreach ($table['head'] as $i => $head): ?><th<?php echo $i > 0 && !in_array($head, ['Statement', 'Program'], true) ? ' class="ov-num"' : ''; ?>><?php echo e($head); ?></th><?php endforeach; ?></tr></thead>
            <tbody><?php foreach ($table['rows'] as $row): ?><tr><?php foreach (array_values($row) as $i => $cell): ?><td<?php echo $i > 0 && preg_match('~^[\d.,%/ —-]+$~u', (string) $cell) ? ' class="ov-num"' : ''; ?>><?php echo e((string) $cell); ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
        <?php if (!empty($table['note'])): ?><p class="muted ov-note"><?php echo e($table['note']); ?></p><?php endif; ?>
    </div>
    <?php endforeach; ?>
</section>
<?php endforeach; ?>

<p class="muted ov-footer">Generated <?php echo e(date('M j, Y g:i A')); ?> from the Campus Presence database. Counts only: no names, ID numbers, card numbers or IP addresses.</p>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
