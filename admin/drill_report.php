<?php
// Drill report: how an emergency or a drill went, from saved Occupancy counts and campus alert delivery. Counts only.
// Pick a past emergency, or any time window (a drill run without emergency mode). See includes/drill_report.php.
require_once __DIR__ . '/../includes/init.php';
require_admin();
require_permission('occupancy.view');
$canRecord = admin_can_any(['emergency.control', 'map.manage']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canRecord) { flash('error', 'Your role can\'t change recording.'); redirect('drill_report.php'); }
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'headcount_add' || $action === 'headcount_delete') {
        // Back to the same report: only the report's own filters are kept.
        $back = 'drill_report.php';
        $query = array_intersect_key((array) ($_POST['view'] ?? []), array_flip(['ev', 'date', 'from', 'to']));
        if ($query) $back .= '?' . http_build_query(array_map('strval', $query));
        if ($action === 'headcount_delete') {
            drill_headcount_delete($conn, (int) ($_POST['id'] ?? 0));
            admin_audit_log($conn, 'drill_headcount_deleted', 'drill_headcount', (int) ($_POST['id'] ?? 0));
            flash('ok', 'Headcount removed.');
            redirect($back);
        }
        $date = (string) ($_POST['date'] ?? '');
        $time = (string) ($_POST['time'] ?? '');
        $place = (string) ($_POST['place'] ?? '');
        $counted = filter_var($_POST['counted'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
        $at = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && preg_match('/^\d{2}:\d{2}$/', $time) ? strtotime("{$date} {$time}") : false;
        $buildingIds = array_map('intval', array_column(occupancy_buildings($conn), 'id'));
        $validPlace = in_array($place, ['campus', 'grounds'], true) || (preg_match('/^b:(\d+)$/', $place, $m) && in_array((int) $m[1], $buildingIds, true));
        if ($at === false || !$validPlace || $counted === false) {
            flash('error', 'Enter the time, the place and how many people you counted.');
            redirect($back);
        }
        drill_headcount_add($conn, $at, $place, $counted, (int) ($_SESSION['admin']['id'] ?? 0) ?: null);
        admin_audit_log($conn, 'drill_headcount_added', 'drill_headcount', null, ['place' => $place, 'counted' => $counted, 'at' => date('c', $at)]);
        flash('ok', 'Headcount saved.');
        redirect($back);
    }
    $on = $action === 'fast_on';
    drill_set_fast($conn, $on ? DRILL_FAST_MINUTES : 0);
    admin_audit_log($conn, $on ? 'occupancy_drill_recording_on' : 'occupancy_drill_recording_off', 'campus_building', null, ['minutes' => $on ? DRILL_FAST_MINUTES : 0]);
    flash('ok', $on ? 'Occupancy now saves counts every 5 minutes for the next ' . (DRILL_FAST_MINUTES / 60) . ' hours. Nothing is sent to anyone.' : 'Back to saving counts every 15 minutes.');
    redirect('drill_report.php');
}

$emergencies = drill_emergencies($conn);
$fastUntil = drill_fast_until($conn);
// Which window: ?ev=<start> (an emergency), or ?date=&from=&to= (a chosen window), else the latest emergency.
$from = $to = null;
$picked = isset($_GET['ev']) ? (int) $_GET['ev'] : null;
if (isset($_GET['date'], $_GET['from'], $_GET['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $_GET['date'])) {
    $from = strtotime($_GET['date'] . ' ' . $_GET['from']) ?: null;
    $to = strtotime($_GET['date'] . ' ' . $_GET['to']) ?: null;
    if ($from && $to && $to <= $from) $to = $from + 3600;
    $picked = null;
} else {
    foreach ($emergencies as $emergency) {
        if ($picked === null || $emergency['start'] === $picked) { $from = $emergency['start']; $to = $emergency['end'] ?? time(); $picked = $emergency['start']; break; }
    }
}
$report = $from && $to ? drill_report($conn, occupancy_buildings($conn), $from, $to) : null;

$minutes = static fn(?int $seconds): string => $seconds === null ? '—' : ($seconds < 60 ? '<1 min' : intdiv($seconds, 60) . ' min');
$svg = static fn(string $paths): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $paths . '</svg>';
$activeNav = 'occupancy';
$pageTitle = 'Drill report | Campus Presence';
$pageHeading = 'Drill report';
require __DIR__ . '/../includes/admin_layout_start.php';
?>
<div class="dashboard-head">
    <div><h2>Drill report</h2><p class="page-subtitle">How an emergency or drill went: buildings emptying, people at the assembly area, and alert reach. Counts only, never names.</p></div>
    <div class="dashboard-head-actions"><a class="btn btn-outline" href="occupancy.php">Back to Occupancy</a><button type="button" class="btn-outline" onclick="window.print()"><?php echo $svg('<path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2M6 14h12v7H6z"/>'); ?>Print / PDF</button></div>
</div>

<section class="settings-card drill-pick no-print" aria-label="Choose the emergency or drill">
    <div class="drill-pick-row">
        <form method="get" class="drill-pick-form">
            <label for="drill-ev">Emergency</label>
            <select id="drill-ev" name="ev" onchange="this.form.submit()">
                <?php if (!$emergencies): ?><option value="">No emergencies recorded yet</option><?php endif; ?>
                <?php foreach ($emergencies as $emergency): ?>
                <option value="<?php echo $emergency['start']; ?>" <?php echo $picked === $emergency['start'] ? 'selected' : ''; ?>><?php echo e(date('M j, Y · g:i A', $emergency['start']) . ' · ' . ($emergency['end'] ? $minutes($emergency['end'] - $emergency['start']) : 'still on')); ?></option>
                <?php endforeach; ?>
            </select>
        </form>
        <form method="get" class="drill-pick-form">
            <label for="drill-date">Or a time window <small>(a drill without emergency mode)</small></label>
            <div class="drill-window">
                <input id="drill-date" type="date" name="date" required value="<?php echo e($picked === null && $from ? date('Y-m-d', $from) : date('Y-m-d')); ?>">
                <input type="time" name="from" required aria-label="From" value="<?php echo e($picked === null && $from ? date('H:i', $from) : '08:00'); ?>">
                <span>to</span>
                <input type="time" name="to" required aria-label="To" value="<?php echo e($picked === null && $to ? date('H:i', $to) : '09:00'); ?>">
                <button type="submit" class="btn-sm">Show</button>
            </div>
        </form>
    </div>
    <div class="drill-record">
        <span><strong>Record every 5 minutes</strong><small><?php echo $fastUntil > time() ? 'On until ' . e(date('g:i A', $fastUntil)) . '. Keep a staff page such as Occupancy open, so counts are saved on time.' : 'For a drill without emergency mode: saves Occupancy counts every 5 minutes (not 15) for ' . (DRILL_FAST_MINUTES / 60) . ' hours. Sends nothing to anyone.'; ?></small></span>
        <?php if ($canRecord): ?>
        <form method="post"><input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="<?php echo $fastUntil > time() ? 'fast_off' : 'fast_on'; ?>"><button type="submit" class="<?php echo $fastUntil > time() ? 'btn-outline' : ''; ?> btn-sm"><?php echo $fastUntil > time() ? 'Stop' : 'Start'; ?></button></form>
        <?php endif; ?>
    </div>
</section>

<div class="drill-report">
<?php if (!$report): ?>
<section class="settings-card"><p class="mobile-app-empty">Pick an emergency or a time window to see its report.</p></section>
<?php elseif (!$report['atStart']): ?>
<section class="settings-card"><p class="mobile-app-empty">No counts were saved around <?php echo e(date('M j, Y g:i A', $report['from'])); ?>. Counts are saved while staff pages are open (or by the cron job), every 15 minutes, or every 5 during an emergency or with Record every 5 minutes on.</p></section>
<?php else: $start = $report['atStart']; $end = $report['atEnd']; ?>
<p class="drill-when"><strong><?php echo e(date('l, M j, Y', $report['from'])); ?></strong> · <?php echo e(date('g:i A', $report['from']) . ' – ' . date('g:i A', $report['to'])); ?> (<?php echo $minutes($report['to'] - $report['from']); ?>) · <?php echo (int) $report['samples']; ?> saved counts<?php echo $report['every'] ? ', about every ' . (int) $report['every'] . ' min, so times are rounded to that' : ''; ?></p>

<section class="settings-card drill-summary" aria-labelledby="drill-summary-title">
    <header class="drill-card-head"><h3 id="drill-summary-title">Summary</h3><button type="button" class="btn-outline btn-sm no-print" data-drill-copy>Copy</button></header>
    <p id="drill-summary-text"><?php echo e(drill_summary_text($report)); ?></p>
</section>
<script>
document.querySelector('[data-drill-copy]')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    try { await navigator.clipboard.writeText(document.getElementById('drill-summary-text').textContent.trim()); button.textContent = 'Copied'; }
    catch (_) { const range = document.createRange(); range.selectNodeContents(document.getElementById('drill-summary-text')); getSelection().removeAllRanges(); getSelection().addRange(range); button.textContent = 'Selected: press Ctrl+C'; }
    setTimeout(() => { button.textContent = 'Copy'; }, 2500);
});
</script>

<section class="drill-tiles" aria-label="Summary numbers">
    <div><small>On campus at the start</small><strong><?php echo (int) $start['total']; ?></strong><span><?php echo (int) $start['inBuildings']; ?> in buildings · <?php echo (int) $start['grounds']; ?> on the grounds</span></div>
    <div><small>All buildings empty after</small><strong><?php echo $start['inBuildings'] === 0 ? '—' : ($report['allClear'] !== null ? (int) $report['allClear'] . ' min' : 'Not empty'); ?></strong><span><?php echo $start['inBuildings'] === 0 ? 'Nobody was in a building' : ($report['allClear'] !== null ? 'from the start of the drill' : (int) $end['inBuildings'] . ' still inside at the end'); ?></span></div>
    <?php if ($report['assembly']): $asm = $report['assembly']; ?>
    <div><small>Most at the assembly points</small><strong><?php echo (int) $asm['peak']['count']; ?></strong><span><?php echo $asm['peak']['count'] > 0 ? 'at ' . e(date('g:i A', $asm['peak']['at'])) . ($asm['firstAfter'] !== null ? ' · first after ' . (int) $asm['firstAfter'] . ' min' : '') : 'Nobody with location near one'; ?></span></div>
    <?php else: ?>
    <div><small>Most outside buildings</small><strong><?php echo (int) ($report['peakGrounds']['count'] ?? 0); ?></strong><span><?php echo $report['peakGrounds'] ? 'on the grounds at ' . e(date('g:i A', $report['peakGrounds']['at'])) . ' · no assembly points mapped' : '—'; ?></span></div>
    <?php endif; ?>
    <div><small>Still in buildings at the end</small><strong><?php echo (int) $end['inBuildings']; ?></strong><span><?php echo (int) $end['total']; ?> on campus in all</span></div>
</section>
<?php if ($ev = $report['evacuation']): ?>
<section class="drill-tiles" aria-label="Evacuation">
    <div><small>Out of buildings by the end</small><strong><?php echo (int) $ev['percent']; ?>%</strong><span><?php echo (int) $ev['outAtEnd']; ?> of <?php echo (int) $ev['atStart']; ?> who were inside at the start</span></div>
    <div><small>Half out after</small><strong><?php echo $ev['halfAfter'] !== null ? (int) $ev['halfAfter'] . ' min' : '—'; ?></strong><span><?php echo $ev['halfAfter'] !== null ? 'from the start' : 'not reached'; ?></span></div>
    <div><small>90% out after</small><strong><?php echo $ev['ninetyAfter'] !== null ? (int) $ev['ninetyAfter'] . ' min' : '—'; ?></strong><span><?php echo $ev['ninetyAfter'] !== null ? 'from the start' : 'not reached'; ?></span></div>
    <div><small>All out after</small><strong><?php echo $report['allClear'] !== null ? (int) $report['allClear'] . ' min' : '—'; ?></strong><span><?php echo $report['allClear'] !== null ? 'every building empty' : 'not reached'; ?></span></div>
</section>
<?php endif; ?>

<?php // Timeline: people in buildings and on the grounds, with the drill shaded.
$points = $report['timeline'];
$max = max(1, ...array_map(static fn($p) => max($p['inBuildings'], $p['grounds']), $points));
$t0 = $points[0]['t']; $t1 = max($t0 + 60, end($points)['t']);
$x = static fn(int $t) => round(40 + ($t - $t0) / ($t1 - $t0) * 640, 1);
$y = static fn(int $v) => round(200 - $v / $max * 170, 1);
$line = static fn(string $key) => implode(' ', array_map(static fn($p) => $x($p['t']) . ',' . $y($p[$key]), $points)); ?>
<section class="settings-card drill-chart-card" aria-labelledby="drill-chart-title">
    <header class="drill-card-head"><h3 id="drill-chart-title">Over time</h3><span class="drill-legend"><i class="is-buildings"></i>In buildings <i class="is-grounds"></i>On the grounds (assembly)</span></header>
    <svg class="drill-chart" viewBox="0 0 700 230" role="img" aria-label="People in buildings and on the grounds over time">
        <rect x="<?php echo $x(max($t0, $report['from'])); ?>" y="20" width="<?php echo max(2, $x(min($t1, $report['to'])) - $x(max($t0, $report['from']))); ?>" height="180" class="drill-chart-window"/>
        <line x1="40" y1="200" x2="680" y2="200" class="drill-chart-axis"/>
        <text x="34" y="<?php echo $y($max) + 4; ?>" text-anchor="end"><?php echo $max; ?></text><text x="34" y="204" text-anchor="end">0</text>
        <text x="40" y="222"><?php echo e(date('g:i A', $t0)); ?></text><text x="680" y="222" text-anchor="end"><?php echo e(date('g:i A', $t1)); ?></text>
        <polyline points="<?php echo $line('inBuildings'); ?>" class="drill-line is-buildings"/>
        <polyline points="<?php echo $line('grounds'); ?>" class="drill-line is-grounds"/>
    </svg>
    <p class="drill-note">Shaded: the emergency or drill window.</p>
</section>

<section class="settings-card" aria-labelledby="drill-buildings-title">
    <header class="drill-card-head"><h3 id="drill-buildings-title">Buildings</h3></header>
    <?php if (!$report['buildings']): ?>
    <p class="mobile-app-empty">Nobody was counted inside a building at the start. Buildings are counted from door readers, and from phones that report which building they're in.</p>
    <?php else: ?>
    <div class="app-users-list"><table>
        <thead><tr><th>Building</th><th>Inside at the start</th><th>Empty after</th><th>Still inside at the end</th></tr></thead>
        <tbody>
        <?php foreach ($report['buildings'] as $row): ?>
            <tr><td><strong><?php echo e($row['name']); ?></strong></td><td><?php echo (int) $row['atStart']; ?></td><td><?php echo $row['clearedAfter'] !== null ? (int) $row['clearedAfter'] . ' min' : '<span class="drill-bad">Not empty</span>'; ?></td><td><?php echo (int) $row['atEnd']; ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<?php if ($report['assembly']): ?>
<section class="settings-card" aria-labelledby="drill-assembly-title">
    <header class="drill-card-head"><h3 id="drill-assembly-title">Assembly points</h3></header>
    <div class="app-users-list"><table>
        <thead><tr><th>Assembly point</th><th>Most there at one time</th><th>When</th></tr></thead>
        <tbody>
        <?php foreach ($report['assembly']['points'] as $point): ?>
            <tr><td><strong><?php echo e($point['name']); ?></strong></td><td><?php echo (int) $point['most']; ?></td><td><?php echo $point['at'] ? e(date('g:i A', $point['at'])) : '—'; ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <p class="drill-note">People whose phone was within <?php echo (int) DRILL_ASSEMBLY_METRES; ?> m of an assembly point mapped in the Map Manager. Only phones with location on are placed, so people counted by card taps alone aren't in these numbers.</p>
</section>
<?php endif; ?>

<section class="settings-card" aria-labelledby="drill-alerts-title">
    <header class="drill-card-head"><h3 id="drill-alerts-title">Alerts sent</h3></header>
    <p class="drill-note">Only people on campus when each alert was sent are counted. People off campus aren't part of the drill.</p>
    <?php if (!$report['alerts']): ?>
    <p class="mobile-app-empty">No campus alerts were sent during this window.</p>
    <?php else: ?>
    <div class="app-users-list"><table>
        <thead><tr><th>Alert</th><th>Sent</th><th>Reached</th><th>Phone notifications</th><th>Opened in the app</th></tr></thead>
        <tbody>
        <?php foreach ($report['alerts'] as $alert): ?>
            <tr>
                <td><strong><?php echo e($alert['title']); ?></strong><?php echo $alert['type'] === 'emergency' ? ' <small class="drill-bad">Emergency</small>' : ''; ?></td>
                <td><?php echo e(date('g:i A', $alert['at'])); ?></td>
                <td><?php echo (int) $alert['recipients']; ?> of <?php echo (int) $alert['onCampus']; ?> on campus</td>
                <td><?php echo (int) $alert['pushArrived']; ?> of <?php echo (int) $alert['pushSent']; ?> arrived<?php echo $alert['pushSeconds'] !== null ? ' · ' . e(number_format($alert['pushSeconds'], 1)) . ' s on average' : ''; ?></td>
                <td><?php echo (int) $alert['opened']; ?><?php echo $alert['recipients'] ? ' (' . round($alert['opened'] / $alert['recipients'] * 100) . '%)' : ''; ?> · <?php echo (int) $alert['openedFast']; ?> within 5 min</td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>
<?php $hc = $report['headcounts']; $hs = $hc['summary'];
$view = $picked !== null ? ['ev' => $picked] : ['date' => date('Y-m-d', $report['from']), 'from' => date('H:i', $report['from']), 'to' => date('H:i', $report['to'])];
$defaultTime = time() >= $report['from'] && time() <= $report['to'] + 1200 ? time() : $report['from']; ?>
<section class="settings-card" aria-labelledby="drill-headcount-title">
    <header class="drill-card-head"><h3 id="drill-headcount-title">Headcount check</h3><?php if ($hs['compared']): ?><span class="drill-legend"><?php echo (int) $hs['compared']; ?> compared · <?php echo (int) $hs['exact']; ?> exact · average difference <?php echo e(number_format((float) $hs['mae'], 2)); ?> people<?php echo $hs['accuracy'] !== null ? ' · ' . e(number_format((float) $hs['accuracy'], 1)) . '% accurate' : ''; ?></span><?php endif; ?></header>
    <p class="drill-note">Count the people at a place by hand during the drill and enter it here. The report puts it next to the system's count from the nearest saved count (within 10 minutes).</p>
    <?php if ($hc['rows']): ?>
    <div class="app-users-list"><table>
        <thead><tr><th>Time</th><th>Place</th><th>Counted by hand</th><th>System count</th><th>Difference</th><?php if ($canRecord): ?><th class="no-print"></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($hc['rows'] as $row): ?>
            <tr>
                <td><?php echo e(date('g:i A', $row['at'])); ?></td>
                <td><strong><?php echo e($row['place']); ?></strong></td>
                <td><?php echo (int) $row['counted']; ?></td>
                <td><?php echo $row['system'] !== null ? (int) $row['system'] . ' <small>(' . e(date('g:i A', $row['systemAt'])) . ')</small>' : '<span class="drill-bad">No saved count nearby</span>'; ?></td>
                <td><?php echo $row['diff'] === null ? '—' : ($row['diff'] === 0 ? 'Exact' : ($row['diff'] > 0 ? '+' : '') . (int) $row['diff']); ?></td>
                <?php if ($canRecord): ?><td class="no-print"><form method="post"><input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="headcount_delete"><input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>"><?php foreach ($view as $k => $v): ?><input type="hidden" name="view[<?php echo e($k); ?>]" value="<?php echo e((string) $v); ?>"><?php endforeach; ?><button type="submit" class="btn-outline btn-sm">Remove</button></form></td><?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
    <?php if ($canRecord): ?>
    <form method="post" class="drill-window no-print">
        <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="action" value="headcount_add">
        <?php foreach ($view as $k => $v): ?><input type="hidden" name="view[<?php echo e($k); ?>]" value="<?php echo e((string) $v); ?>"><?php endforeach; ?>
        <input type="hidden" name="date" value="<?php echo e(date('Y-m-d', $defaultTime)); ?>">
        <input type="time" name="time" required aria-label="Time counted" value="<?php echo e(date('H:i', $defaultTime)); ?>">
        <select name="place" required aria-label="Place">
            <option value="grounds">Grounds (assembly area)</option>
            <option value="campus">Whole campus</option>
            <?php foreach (occupancy_buildings($conn) as $b): ?><option value="b:<?php echo (int) $b['id']; ?>"><?php echo e($b['name']); ?></option><?php endforeach; ?>
        </select>
        <input type="number" name="counted" min="0" max="100000" required placeholder="People counted" aria-label="People counted">
        <button type="submit" class="btn-sm">Add headcount</button>
    </form>
    <?php endif; ?>
</section>
<p class="drill-note">Counts only: who was where is never shown. Counts come from gate and door taps and from phones with "Count me on campus" on, so people without either aren't counted.</p>
<?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
