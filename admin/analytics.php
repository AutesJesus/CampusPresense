<?php
require_once __DIR__ . '/../includes/init.php';
require_admin();
require_permission('analytics.view');

$range = analytics_range($conn, $_GET);
// Collect the phone gateway's delivery reports for recent alert texts first, so the numbers below are current.
alert_sms_track_delivery($conn);
$report = analytics_report($conn, $range, accessibility_staff_can_see()); // assistance numbers: campus safety staff only
$rangeParams = $range['preset'] === 'custom' ? ['range' => 'custom', 'from' => $range['fromDate'], 'to' => $range['toDate']] : ['range' => $range['preset']];

// ---------- CSV export: totals only, ready for a thesis appendix ----------
if (($_GET['export'] ?? '') === 'csv') {
    admin_audit_log($conn, 'analytics_exported', 'admin', null, ['period' => $range['label']]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="campus-presense-analytics-' . $range['fromDate'] . '-to-' . $range['toDate'] . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // so Excel reads the file as UTF-8
    foreach (analytics_csv_rows($range, $report) as $row) fputcsv($out, $row);
    fclose($out);
    exit;
}

$summary = $report['summary'];
$visits = $report['visits'];
$adoption = $report['adoption'];
$alerts = $report['alerts'];
$delivery = $report['delivery'];
$people = $report['people'];
/** A delivery time: "240 ms", "3.4 s", "2m 05s". */
$speed = static function (?float $ms): string {
    if ($ms === null) return '—';
    if ($ms < 1000) return number_format($ms) . ' ms';
    if ($ms < 60000) return number_format($ms / 1000, $ms < 10000 ? 1 : 0) . ' s';
    $seconds = (int) round($ms / 1000);
    if ($seconds >= 3600) return intdiv($seconds, 3600) . 'h ' . str_pad((string) intdiv($seconds % 3600, 60), 2, '0', STR_PAD_LEFT) . 'm';
    return intdiv($seconds, 60) . 'm ' . str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT) . 's';
};
$features = $report['features'];
$timeline = $report['timeline'];
$num = static fn($value): string => number_format((float) $value);
$ms = static fn(?float $value): string => $value === null ? '—' : number_format($value, $value < 10 ? 1 : 0) . ' ms';
/** A round number at or above $value for a chart's top line (1, 2, 5 × 10ⁿ). */
$niceMax = static function (float $value): float {
    if ($value <= 4) return 4;
    $power = 10 ** floor(log10($value));
    foreach ([1, 2, 2.5, 5, 10] as $step) if ($step * $power >= $value) return $step * $power;
    return 10 * $power;
};
$pointLabel = static fn(string $date): string => $range['weekly'] ? 'Week of ' . date('M j', strtotime($date)) : date('D, M j', strtotime($date));
$axisLabel = static fn(string $date): string => $range['weekly'] || $range['days'] > 14 ? date('M j', strtotime($date)) : date('D j', strtotime($date));

/** Bar chart (SVG) of one series; every bar has a tooltip. */
$barChart = static function (array $points, string $key, callable $tooltip, string $class) use ($niceMax, $axisLabel): string {
    $width = 720; $height = 230; $left = 40; $bottom = 26; $top = 10;
    $count = max(1, count($points));
    $max = $niceMax((float) max(1, ...array_map(static fn($p) => $p[$key], $points ?: [[$key => 0]])));
    $plotW = $width - $left - 8; $plotH = $height - $top - $bottom;
    $slot = $plotW / $count; $barW = max(2, min(34, $slot * .68));
    $every = max(1, (int) ceil($count / 10));
    $svg = '<svg class="an-chart ' . $class . '" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="Bar chart">';
    for ($i = 0; $i <= 4; $i++) {
        $y = $top + $plotH - $plotH * $i / 4;
        $svg .= '<line class="an-gridline" x1="' . $left . '" x2="' . ($width - 8) . '" y1="' . $y . '" y2="' . $y . '"/><text class="an-axis" x="' . ($left - 6) . '" y="' . ($y + 4) . '" text-anchor="end">' . number_format($max * $i / 4) . '</text>';
    }
    foreach ($points as $i => $point) {
        $h = $point[$key] > 0 ? max(2, $plotH * $point[$key] / $max) : 0;
        $x = $left + $slot * $i + ($slot - $barW) / 2;
        $svg .= '<g class="an-bar"><rect x="' . round($x, 1) . '" y="' . round($top + $plotH - $h, 1) . '" width="' . round($barW, 1) . '" height="' . round($h, 1) . '" rx="3"/>'
            . '<rect class="an-hit" x="' . round($left + $slot * $i, 1) . '" y="' . $top . '" width="' . round($slot, 1) . '" height="' . $plotH . '"/><title>' . e($tooltip($point)) . '</title></g>';
        if ($i % $every === 0) $svg .= '<text class="an-axis" x="' . round($left + $slot * $i + $slot / 2, 1) . '" y="' . ($height - 8) . '" text-anchor="middle">' . e($axisLabel($point['date'])) . '</text>';
    }
    return $svg . '</svg>';
};
/** Area/line chart (SVG) of a running total. */
$lineChart = static function (array $points, array $values, callable $tooltip) use ($niceMax, $axisLabel): string {
    $width = 720; $height = 230; $left = 40; $bottom = 26; $top = 10;
    $count = count($points);
    $max = $niceMax((float) max(1, ...($values ?: [0])));
    $plotW = $width - $left - 8; $plotH = $height - $top - $bottom;
    $xFor = static fn(int $i) => $left + ($count > 1 ? $plotW * $i / ($count - 1) : $plotW / 2);
    $yFor = static fn(float $v) => $top + $plotH - $plotH * $v / $max;
    $every = max(1, (int) ceil($count / 10));
    $svg = '<svg class="an-chart an-chart-line" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="Line chart">';
    for ($i = 0; $i <= 4; $i++) {
        $y = $top + $plotH - $plotH * $i / 4;
        $svg .= '<line class="an-gridline" x1="' . $left . '" x2="' . ($width - 8) . '" y1="' . $y . '" y2="' . $y . '"/><text class="an-axis" x="' . ($left - 6) . '" y="' . ($y + 4) . '" text-anchor="end">' . number_format($max * $i / 4) . '</text>';
    }
    $line = [];
    foreach ($values as $i => $value) $line[] = round($xFor($i), 1) . ',' . round($yFor($value), 1);
    if ($line) {
        $svg .= '<polygon class="an-area" points="' . round($xFor(0), 1) . ',' . ($top + $plotH) . ' ' . implode(' ', $line) . ' ' . round($xFor($count - 1), 1) . ',' . ($top + $plotH) . '"/>';
        $svg .= '<polyline class="an-line" points="' . implode(' ', $line) . '"/>';
    }
    foreach ($points as $i => $point) {
        $svg .= '<g class="an-dot"><circle cx="' . round($xFor($i), 1) . '" cy="' . round($yFor($values[$i]), 1) . '" r="3"/><title>' . e($tooltip($point, $values[$i])) . '</title></g>';
        if ($i % $every === 0) $svg .= '<text class="an-axis" x="' . round($xFor($i), 1) . '" y="' . ($height - 8) . '" text-anchor="middle">' . e($axisLabel($point['date'])) . '</text>';
    }
    return $svg . '</svg>';
};

// Running total of accounts across the period.
$running = $adoption['beforePeriod'];
$accountTotals = array_map(static function ($point) use (&$running) { $running += $point['signups']; return $running; }, $timeline);
// Heat map hours: the busiest span, at least 6 AM – 8 PM.
$heatHours = [];
foreach ($report['heatmap'] as $hours) foreach ($hours as $hour => $count) if ($count) $heatHours[] = $hour;
$firstHour = min(6, $heatHours ? min($heatHours) : 6);
$lastHour = max(20, $heatHours ? max($heatHours) : 20);
$heatMax = max(1, ...array_map('max', $report['heatmap']));
$weekdays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
$hourLabel = static fn(int $h): string => $h === 0 ? '12a' : ($h < 12 ? $h . 'a' : ($h === 12 ? '12p' : ($h - 12) . 'p'));
$alertTotals = ['app' => array_sum(array_column($alerts['types'], 'delivered')), 'read' => array_sum(array_column($alerts['types'], 'read')),
    'emails' => array_sum(array_column($alerts['types'], 'emails')), 'sent' => array_sum(array_column($alerts['types'], 'sent')), 'failed' => array_sum(array_column($alerts['types'], 'failed'))];
$funnel = [
    ['Registered', $adoption['registered'], 'Accounts created (not deleted)'],
    ['Verified their email', $adoption['verified'], 'Confirmed the code we emailed'],
    ['Linked an RFID card', $adoption['cardLinked'], 'Can tap in at the gates'],
    ['Tapped at a gate', $adoption['tapped'], 'At least once, ever'],
    ['Active in this period', $adoption['active'], 'Signed in or used the portal'],
];
$featureMax = max(1, ...array_column($features['events'], 'uses'));
$staySection = static function (string $title, array $groups) use ($num): string {
    $maxStay = max(1, ...array_map(static fn($g) => $g['avgStay'], $groups['rows'] ?: [['avgStay' => 1]]));
    $html = '<article class="card an-card"><header class="an-card-head"><h3>' . e($title) . '</h3><p>Average time on campus per visit</p></header>';
    if (!$groups['rows']) {
        $html .= '<p class="an-empty">' . ($groups['hiddenPeople'] ? 'Too few people yet to show without identifying anyone.' : 'No completed visits in this period.') . '</p>';
    } else {
        $html .= '<div class="an-table-wrap"><table class="an-table"><thead><tr><th>Group</th><th class="num">People</th><th class="num">Visits</th><th>Average stay</th></tr></thead><tbody>';
        foreach ($groups['rows'] as $group) {
            $html .= '<tr' . (!empty($group['merged']) ? ' class="is-merged"' : '') . '><td>' . e($group['name']) . '</td><td class="num">' . $num($group['people']) . '</td><td class="num">' . $num($group['visits']) . '</td>'
                . '<td><span class="an-meter"><i style="width:' . round($group['avgStay'] / $maxStay * 100, 1) . '%"></i></span><b>' . e(analytics_duration($group['avgStay'])) . '</b></td></tr>';
        }
        $html .= '</tbody></table></div>';
    }
    if ($groups['hiddenPeople']) $html .= '<p class="an-note">' . $num($groups['hiddenPeople']) . ($groups['hiddenPeople'] === 1 ? ' person is in a group' : ' people are in groups') . ' too small to show.</p>';
    return $html . '</article>';
};

$activeNav = 'analytics';
$pageTitle = 'Analytics | Campus Presense';
$pageHeading = 'Analytics';
require __DIR__ . '/../includes/admin_layout_start.php';
?>
<section class="an-head">
    <div>
        <h2>Analytics</h2>
        <p>How the pilot is going: trends and totals only, never individual records.</p>
    </div>
    <div class="an-head-actions">
        <a class="btn-outline" href="analytics.php?<?php echo e(http_build_query($rangeParams + ['export' => 'csv'])); ?>" download><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 19h16"/></svg>Export CSV</a>
        <button type="button" class="btn-outline" data-an-print><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 9V3h10v6M7 17H4v-7h16v7h-3M7 14h10v7H7z"/></svg>Print / PDF</button>
    </div>
</section>

<form class="an-range card" method="get" action="analytics.php">
    <div class="an-presets" role="group" aria-label="Period">
        <?php foreach (['7' => '7 days', '30' => '30 days', '90' => '90 days', 'all' => 'Whole pilot'] as $key => $label): ?>
            <a href="analytics.php?range=<?php echo e((string) $key); ?>" <?php echo $range['preset'] === (string) $key ? 'aria-current="true"' : ''; ?>><?php echo e($label); ?></a>
        <?php endforeach; ?>
    </div>
    <div class="an-custom">
        <input type="hidden" name="range" value="custom">
        <label><span class="visually-hidden">From</span><input type="date" name="from" value="<?php echo e($range['fromDate']); ?>" max="<?php echo e(date('Y-m-d')); ?>" required></label>
        <span aria-hidden="true">–</span>
        <label><span class="visually-hidden">To</span><input type="date" name="to" value="<?php echo e($range['toDate']); ?>" max="<?php echo e(date('Y-m-d')); ?>" required></label>
        <button type="submit" class="btn-outline">Apply</button>
    </div>
    <p class="an-period"><strong><?php echo e($range['label']); ?></strong> · <?php echo $num($range['days']); ?> day<?php echo $range['days'] === 1 ? '' : 's'; ?><?php echo $range['weekly'] ? ' · charts grouped by week' : ''; ?></p>
</form>

<nav class="an-nav" aria-label="Sections">
    <a href="#an-overview">Overview</a><a href="#an-attendance">Attendance</a><a href="#an-people">People</a><a href="#an-adoption">Adoption</a><a href="#an-gates">Gate readers</a><a href="#an-alerts">Alerts &amp; safety</a><a href="#an-features">Feature use</a>
</nav>

<section class="an-section" id="an-overview" aria-labelledby="an-overview-title">
    <h3 class="an-section-title" id="an-overview-title">Overview</h3>
    <div class="an-kpis">
        <?php foreach ([
            ['People on campus', $num($summary['people']), 'different people tapped in'],
            ['Gate taps', $num($summary['taps']), $num($summary['recognized']) . ' recognized · ' . $num($summary['unrecognized']) . ' unknown cards'],
            ['Recognition rate', analytics_percent($summary['recognized'], $summary['taps']), $num($summary['flagged']) . ' flagged (reported missing)'],
            ['Average stay', analytics_duration($visits['avgStay']), 'median ' . analytics_duration($visits['medianStay']) . ' · ' . $num($visits['visits']) . ' visits'],
            ['Active accounts', $num($adoption['active']), 'signed in or used the portal'],
            ['New sign-ups', $num($summary['signups']), $num($adoption['registered']) . ' accounts in total'],
            ['Scan save time', $ms($summary['scanMedianMs']), $summary['scanP95Ms'] !== null ? '95% saved within ' . $ms($summary['scanP95Ms']) : 'no timed scans yet'],
            ['Alerts sent', $num($summary['alerts']), $alertTotals['app'] ? analytics_percent($alertTotals['read'], $alertTotals['app']) . ' read in the app' : 'none delivered in the app'],
        ] as [$label, $value, $hint]): ?>
            <article class="card an-kpi"><span><?php echo e($label); ?></span><strong><?php echo e($value); ?></strong><small><?php echo e($hint); ?></small></article>
        <?php endforeach; ?>
    </div>
</section>

<section class="an-section" id="an-attendance" aria-labelledby="an-attendance-title">
    <h3 class="an-section-title" id="an-attendance-title">Attendance</h3>
    <div class="an-grid">
        <article class="card an-card an-span-2">
            <header class="an-card-head"><h3>People on campus per <?php echo $range['weekly'] ? 'week' : 'day'; ?></h3><p>Different people with a recognized tap. Hover a bar for taps, entries and exits.</p></header>
            <?php if ($summary['taps']): ?>
                <?php echo $barChart($timeline, 'people', static fn($p) => $pointLabel($p['date']) . ': ' . $p['people'] . ' people · ' . $p['taps'] . ' taps · ' . $p['entries'] . ' in / ' . $p['exits'] . ' out', 'an-chart-people'); ?>
            <?php else: ?><p class="an-empty">No gate taps in this period.</p><?php endif; ?>
        </article>
        <article class="card an-card an-span-2">
            <header class="an-card-head"><h3>When people arrive</h3><p>Entry taps by day of the week and hour. Darker means busier.</p></header>
            <?php if (array_sum(array_map('array_sum', $report['heatmap']))): ?>
                <div class="an-heat-wrap">
                    <div class="an-heat" style="--hours: <?php echo $lastHour - $firstHour + 1; ?>">
                        <span></span>
                        <?php for ($h = $firstHour; $h <= $lastHour; $h++): ?><span class="an-heat-hour"><?php echo e($hourLabel($h)); ?></span><?php endfor; ?>
                        <?php foreach ($report['heatmap'] as $day => $hours): ?>
                            <span class="an-heat-day"><?php echo $weekdays[$day]; ?></span>
                            <?php for ($h = $firstHour; $h <= $lastHour; $h++): $count = $hours[$h]; ?>
                                <span class="an-heat-cell" style="--level: <?php echo round($count / $heatMax, 3); ?>" title="<?php echo e($weekdays[$day] . ' ' . $hourLabel($h) . ': ' . $count . ' arrival' . ($count === 1 ? '' : 's')); ?>"></span>
                            <?php endfor; ?>
                        <?php endforeach; ?>
                    </div>
                </div>
                <p class="an-legend"><span>Fewer</span><i style="--level:.1"></i><i style="--level:.35"></i><i style="--level:.6"></i><i style="--level:.85"></i><i style="--level:1"></i><span>More</span></p>
            <?php else: ?><p class="an-empty">No arrivals in this period.</p><?php endif; ?>
        </article>
        <?php echo $staySection('Stay by department / course', $visits['byDepartment']); ?>
        <?php echo $staySection('Stay by year level', $visits['byYear']); ?>
        <?php echo $staySection('Stay by sex', $visits['bySex']); ?>
    </div>
    <p class="an-note">Visits are counted once per person per day, the same way as the dashboard. <?php echo $num($visits['missingExits']); ?> past day<?php echo $visits['missingExits'] === 1 ? '' : 's'; ?> ended on an entry with no exit scan (<?php echo e(analytics_percent($visits['missingExits'], $visits['entries'])); ?> of visits); those aren't included in stay times.</p>
</section>

<section class="an-section" id="an-people" aria-labelledby="an-people-title">
    <h3 class="an-section-title" id="an-people-title">People</h3>
    <div class="an-grid">
        <article class="card an-card an-span-2">
            <header class="an-card-head"><h3>Who the accounts and visitors are</h3><p>From people's profiles. "Came to campus" is anyone with an entry tap in this period.<?php echo $people['withNeeds'] ? ' Assistance numbers are shown to campus safety staff only.' : ''; ?></p></header>
            <div class="an-table-wrap"><table class="an-table">
                <thead><tr><th>Group</th><th class="num">Accounts</th><th class="num">Came to campus</th><th>Share who came</th></tr></thead>
                <tbody>
                    <?php
                    $peopleRows = [];
                    foreach (ACCESSIBILITY_SEX_LABELS as $key => $label) $peopleRows[] = [$label, $people['accounts']['sex'][$key], $people['visitors']['sex'][$key], false, ''];
                    if ($people['withNeeds']) {
                        $peopleRows[] = ['Needs assistance (any)', $people['accounts']['anyNeed'], $people['visitors']['anyNeed'], true, 'is-group'];
                        foreach ($people['accounts']['needs'] as $code => $count) $peopleRows[] = [ASSISTANCE_NEEDS[$code], $count, $people['visitors']['needs'][$code], true, 'is-sub'];
                        foreach ($people['accounts']['pwd'] as $code => $count) if ($count) $peopleRows[] = ['PWD: ' . PWD_TYPES[$code], $count, $people['visitors']['pwd'][$code], true, 'is-sub'];
                    }
                    foreach ($peopleRows as [$label, $accountsCount, $visitorsCount, $sensitive, $class]):
                        $hide = $sensitive && $accountsCount > 0 && $accountsCount < ANALYTICS_MIN_GROUP; ?>
                    <tr class="<?php echo $class; ?>"><td><?php echo e($label); ?></td>
                        <td class="num"><?php echo $sensitive ? e(analytics_small($accountsCount)) : $num($accountsCount); ?></td>
                        <td class="num"><?php echo $sensitive ? e(analytics_small($visitorsCount)) : $num($visitorsCount); ?></td>
                        <td><?php if ($accountsCount && !$hide): $share = $visitorsCount / $accountsCount; ?><span class="an-meter"><i style="width:<?php echo round(min(1, $share) * 100, 1); ?>%"></i></span><b><?php echo e(analytics_percent($visitorsCount, $accountsCount)); ?></b><?php else: ?><span class="an-muted">—</span><?php endif; ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
            <p class="an-chips"><span><?php echo $num($people['accounts']['sexAnswered']); ?> of <?php echo $num($people['accounts']['total']); ?> answered sex (<?php echo e(analytics_percent($people['accounts']['sexAnswered'], $people['accounts']['total'])); ?>)</span><span><?php echo $num($people['accounts']['needsAnswered']); ?> answered the assistance question (<?php echo e(analytics_percent($people['accounts']['needsAnswered'], $people['accounts']['total'])); ?>)</span></p>
        </article>
        <article class="card an-card an-span-2">
            <header class="an-card-head"><h3>Reading alerts, by group</h3><p>In-app alerts sent in this period: how many each group read and how fast. Useful to see if anyone is being missed.</p></header>
            <?php if (!$people['reading']): ?><p class="an-empty">No alerts were sent in this period.</p><?php else: ?>
            <div class="an-table-wrap"><table class="an-table">
                <thead><tr><th>Group</th><th class="num">People</th><th class="num">Delivered</th><th>Read</th><th class="num">Typical time to read</th></tr></thead>
                <tbody>
                <?php foreach ($people['reading'] as $group): ?>
                    <tr><td><?php echo e($group['label']); ?></td>
                    <?php if ($group['small']): ?><td class="num"><?php echo e(analytics_small($group['people'])); ?></td><td colspan="3" class="an-muted">Too few people to show without identifying anyone</td>
                    <?php else: ?><td class="num"><?php echo $num($group['people']); ?></td><td class="num"><?php echo $num($group['delivered']); ?></td>
                        <td><span class="an-meter"><i style="width:<?php echo $group['delivered'] ? round($group['read'] / $group['delivered'] * 100, 1) : 0; ?>%"></i></span><b><?php echo e(analytics_percent($group['read'], $group['delivered'])); ?></b></td>
                        <td class="num"><?php echo $group['medianReadSeconds'] !== null ? e(analytics_duration($group['medianReadSeconds'])) : '—'; ?></td><?php endif; ?></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </article>
    </div>
</section>

<section class="an-section" id="an-adoption" aria-labelledby="an-adoption-title">
    <h3 class="an-section-title" id="an-adoption-title">Adoption</h3>
    <div class="an-grid">
        <article class="card an-card">
            <header class="an-card-head"><h3>From sign-up to daily use</h3><p>Accounts as of <?php echo e(date('M j, Y', strtotime($range['toDate']))); ?></p></header>
            <ol class="an-funnel">
                <?php foreach ($funnel as [$label, $value, $hint]): ?>
                    <li><span class="an-funnel-text"><strong><?php echo e($label); ?></strong><small><?php echo e($hint); ?></small></span>
                        <span class="an-funnel-bar"><i style="width: <?php echo $adoption['registered'] ? round($value / $adoption['registered'] * 100, 1) : 0; ?>%"></i></span>
                        <span class="an-funnel-value"><b><?php echo $num($value); ?></b><small><?php echo e(analytics_percent($value, $adoption['registered'])); ?></small></span></li>
                <?php endforeach; ?>
            </ol>
            <p class="an-chips"><span><?php echo $num($adoption['students']); ?> student<?php echo $adoption['students'] === 1 ? '' : 's'; ?></span><span><?php echo $num($adoption['employees']); ?> employee<?php echo $adoption['employees'] === 1 ? '' : 's'; ?></span><?php if ($adoption['pendingRoles']): ?><span class="is-warn"><?php echo $num($adoption['pendingRoles']); ?> role request<?php echo $adoption['pendingRoles'] === 1 ? '' : 's'; ?> waiting</span><?php endif; ?></p>
        </article>
        <article class="card an-card">
            <header class="an-card-head"><h3>Accounts over time</h3><p>Running total of registered accounts</p></header>
            <?php echo $lineChart($timeline, $accountTotals, static fn($p, $total) => $pointLabel($p['date']) . ': ' . $total . ' accounts (+' . $p['signups'] . ')'); ?>
        </article>
    </div>
</section>

<section class="an-section" id="an-gates" aria-labelledby="an-gates-title">
    <h3 class="an-section-title" id="an-gates-title">Gate readers</h3>
    <article class="card an-card">
        <header class="an-card-head"><h3>Reliability by reader</h3><p>Repeat taps are the same card at the same gate and direction within <?php echo ANALYTICS_REPEAT_SECONDS / 60; ?> minutes, often a slow or double read. Save time is how long recording a tap took on the server.</p></header>
        <?php if ($report['readers']): ?>
            <div class="an-table-wrap"><table class="an-table">
                <thead><tr><th>Reader</th><th class="num">Taps</th><th class="num">Recognized</th><th class="num">Unknown cards</th><th class="num">Flagged</th><th class="num">Repeat taps</th><th class="num">Median save</th><th class="num">95% within</th></tr></thead>
                <tbody>
                <?php foreach ($report['readers'] as $reader): ?>
                    <tr><td><?php echo e($reader['name']); ?></td><td class="num"><?php echo $num($reader['taps']); ?></td>
                        <td class="num"><?php echo e(analytics_percent($reader['recognized'], $reader['taps'])); ?></td><td class="num"><?php echo $num($reader['unrecognized']); ?></td>
                        <td class="num"><?php echo $num($reader['flagged']); ?></td><td class="num"><?php echo $num($reader['repeats']); ?> <small class="muted">(<?php echo e(analytics_percent($reader['repeats'], $reader['taps'])); ?>)</small></td>
                        <td class="num"><?php echo e($ms($reader['medianMs'])); ?></td><td class="num"><?php echo e($ms($reader['p95Ms'])); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php else: ?><p class="an-empty">No gate taps in this period.</p><?php endif; ?>
    </article>
    <?php $offline = $report['offline']; ?>
    <article class="card an-card an-offline">
        <header class="an-card-head"><h3>Offline scanning &amp; sync</h3>
            <p>Taps saved first on a gate device (SQLite in the browser or the staff app) and sent to the database later. "From tap to database" includes any time the device had no internet.<?php if ($offline['scans']): ?> <?php echo e(analytics_percent($offline['withinMinute'], $offline['scans'])); ?> of them reached the database within a minute.<?php endif; ?></p></header>
        <?php if ($offline['scans']): ?>
            <div class="an-kpis an-kpis-compact">
                <?php foreach ([
                    ['Synced from devices', $num($offline['scans']), 'taps saved offline, then synced'],
                    ['Saved on the device', $speed($offline['deviceSave']['median']), 'typical · 95% within ' . $speed($offline['deviceSave']['p95'])],
                    ['Tap to database', $speed($offline['delaySeconds']['median'] !== null ? $offline['delaySeconds']['median'] * 1000 : null), 'typical · 95% within ' . $speed($offline['delaySeconds']['p95'] !== null ? $offline['delaySeconds']['p95'] * 1000 : null)],
                    ['Live scan save', $ms($summary['scanMedianMs']), 'on the server, for comparison'],
                ] as [$label, $value, $hint]): ?>
                    <div class="an-kpi-mini"><span><?php echo e($label); ?></span><strong><?php echo e($value); ?></strong><small><?php echo e($hint); ?></small></div>
                <?php endforeach; ?>
            </div>
            <div class="an-table-wrap"><table class="an-table">
                <thead><tr><th>Step</th><th class="num">Typical</th><th class="num">95% within</th><th class="num">Slowest</th></tr></thead>
                <tbody>
                    <?php foreach ([
                        ['Saving a tap on the device', 'Written to SQLite and stored, before any network', $offline['deviceSave'], 1],
                        ['From tap to database', 'Waiting for internet + sending', $offline['delaySeconds'], 1000],
                        ['Server saving a synced tap', 'Checking the card and recording it', $offline['serverSave'], 1],
                    ] as [$label, $hint, $values, $factor]): ?>
                        <tr><td><strong><?php echo e($label); ?></strong><br><small class="an-muted"><?php echo e($hint); ?></small></td>
                            <?php foreach (['median', 'p95', 'max'] as $stat): ?><td class="num"><?php echo e($speed($values[$stat] !== null ? $values[$stat] * $factor : null)); ?></td><?php endforeach; ?></tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php else: ?><p class="an-empty">No taps were saved offline and synced in this period.</p><?php endif; ?>
    </article>
</section>

<section class="an-section" id="an-alerts" aria-labelledby="an-alerts-title">
    <h3 class="an-section-title" id="an-alerts-title">Alerts &amp; safety</h3>
    <div class="an-grid">
        <article class="card an-card an-span-2">
            <header class="an-card-head"><h3>Campus alerts</h3><p>In-app delivery and reading, and email and text delivery.<?php if ($alerts['medianReadSeconds'] !== null): ?> Half of the alerts that were read were opened within <?php echo e(analytics_duration($alerts['medianReadSeconds'])); ?>.<?php endif; ?></p></header>
            <?php if ($alerts['types']): ?>
                <div class="an-table-wrap"><table class="an-table">
                    <thead><tr><th>Type</th><th class="num">Alerts</th><th class="num">In the app</th><th class="num">Read</th><th class="num">Emails</th><th class="num">Sent</th><th class="num">Texts</th><th class="num">Sent</th><th class="num">Failed</th></tr></thead>
                    <tbody>
                    <?php foreach ($alerts['types'] as $type): $typeFailed = $type['failed'] + $type['textsFailed']; ?>
                        <tr><td><?php echo e($type['label']); ?></td><td class="num"><?php echo $num($type['alerts']); ?></td><td class="num"><?php echo $num($type['delivered']); ?></td>
                            <td class="num"><?php echo e(analytics_percent($type['read'], $type['delivered'])); ?></td><td class="num"><?php echo $num($type['emails']); ?></td>
                            <td class="num"><?php echo e(analytics_percent($type['sent'], $type['emails'])); ?></td><td class="num"><?php echo $num($type['texts']); ?></td>
                            <td class="num"><?php echo e(analytics_percent($type['textsSent'], $type['texts'])); ?></td><td class="num<?php echo $typeFailed ? ' is-bad' : ''; ?>"><?php echo $num($typeFailed); ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php else: ?><p class="an-empty">No alerts sent in this period.</p><?php endif; ?>
        </article>
        <?php $dt = $delivery['totals']; $ds = $delivery['speed']; ?>
        <article class="card an-card an-span-2">
            <header class="an-card-head"><h3>How fast alerts go out</h3><p>Timed from pressing Send. "Typical" is the middle alert; "95% within" leaves out the slowest few.
                Email can only be timed until the last email reaches the mail server, not until someone opens it. Push is timed until each phone confirms the notification arrived (phones that are off or offline confirm later, or not at all).</p></header>
            <?php if ($ds['app']['alerts'] || $ds['push']['alerts'] || $ds['email']['alerts'] || $ds['sms']['alerts']): ?>
            <div class="an-table-wrap"><table class="an-table">
                <thead><tr><th>Channel</th><th class="num">Messages</th><th class="num">Succeeded</th><th class="num">Typical</th><th class="num">95% within</th></tr></thead>
                <tbody>
                    <?php foreach ([
                        ['In the app', 'Shown in the portal and its notifications', $dt['app'], null, $ds['app']],
                        ['Push — sent to Firebase', 'Until Firebase took every phone notification', $dt['pushes'], analytics_percent($dt['pushSent'], $dt['pushes']), $ds['push']],
                        ['Push — reached phones', 'The phone app confirmed the notification arrived', $dt['pushSent'], analytics_percent($dt['pushReached'], $dt['pushSent']), $ds['pushReach']],
                        ['Email', 'Until the last email was accepted by the mail server', $dt['emails'], analytics_percent($dt['sent'], $dt['emails']), $ds['email']],
                        ['Text — sent to the phone', 'Until the gateway took every text', $dt['texts'], analytics_percent($dt['textsSent'], $dt['texts']), $ds['sms']],
                        ['Text — left the phone', 'Your phone sent them from its SIM', $dt['textsSent'], null, $ds['out']],
                        ['Text — reached phones', 'Delivery reports from the network', $dt['textsSent'], analytics_percent($dt['reached'], $dt['textsSent']), $ds['reach']],
                    ] as [$label, $hint, $count, $success, $time]): ?>
                        <tr><td><strong><?php echo e($label); ?></strong><br><small class="an-muted"><?php echo e($hint); ?></small></td><td class="num"><?php echo $num($count); ?></td>
                            <td class="num"><?php echo e($success ?? '—'); ?></td><td class="num"><?php echo e($speed($time['median'])); ?></td><td class="num"><?php echo e($speed($time['p95'])); ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($dt['lost'] || $dt['tracking']): ?><p class="an-note"><?php echo $dt['lost'] ? e($num($dt['lost'])) . ' text' . ($dt['lost'] === 1 ? '' : 's') . ' failed on the phone. ' : ''; ?><?php echo $dt['tracking'] ? e($num($dt['tracking'])) . ' text' . ($dt['tracking'] === 1 ? ' is' : 's are') . ' still waiting for a delivery report (checked each time this page opens).' : ''; ?></p><?php endif; ?>
            <?php else: ?><p class="an-empty">No timed alerts in this period. Times are recorded for alerts sent from now on.</p><?php endif; ?>
        </article>
        <?php $cov = $delivery['coverage']; ?>
        <article class="card an-card an-span-2">
            <header class="an-card-head"><h3>Who alerts can reach</h3><p>Active accounts right now</p></header>
            <ul class="an-bars an-bars-compact">
                <?php foreach ([['In the app', $cov['people']], ['Phone app, push on', $cov['push']], ['Email alerts on', $cov['email']], ['Valid mobile number', $cov['sms']]] as [$label, $count]): $share = $cov['people'] ? $count / $cov['people'] * 100 : 0; ?>
                    <li><span class="an-bars-label"><?php echo e($label); ?></span><span class="an-bars-track"><i style="width: <?php echo round($share, 1); ?>%"></i></span>
                        <span class="an-bars-value"><b><?php echo e(analytics_percent($count, $cov['people'])); ?></b><small><?php echo $num($count); ?> of <?php echo $num($cov['people']); ?></small></span></li>
                <?php endforeach; ?>
            </ul>
        </article>
        <article class="card an-card">
            <header class="an-card-head"><h3>Emergency mode</h3><p>From the admin audit log</p></header>
            <div class="an-pair"><div><strong><?php echo $num($alerts['emergencies']); ?></strong><span>time<?php echo $alerts['emergencies'] === 1 ? '' : 's'; ?> started</span></div><div><strong><?php echo e(analytics_duration($alerts['emergencyMedianSeconds'])); ?></strong><span>typical length</span></div></div>
        </article>
        <article class="card an-card">
            <header class="an-card-head"><h3>Safety reports</h3><p>Reported by users in this period</p></header>
            <?php if ($alerts['reports']): ?>
                <ul class="an-list">
                    <?php foreach ($alerts['reports'] as $type): ?><li><span><?php echo e($type['label']); ?></span><b><?php echo $num($type['total']); ?></b><small><?php echo $num($type['open']); ?> open · <?php echo $num($type['resolved']); ?> resolved</small></li><?php endforeach; ?>
                </ul>
            <?php else: ?><p class="an-empty">No reports in this period.</p><?php endif; ?>
        </article>
    </div>
</section>

<section class="an-section" id="an-features" aria-labelledby="an-features-title">
    <h3 class="an-section-title" id="an-features-title">Feature use</h3>
    <article class="card an-card">
        <header class="an-card-head"><h3>What people use in the portal</h3>
            <p><?php echo $features['trackingSince'] ? 'Counted since ' . e(date('M j, Y', strtotime($features['trackingSince']))) . '.' : 'Counting starts as soon as people use the portal.'; ?> Offline use of the saved map isn't counted.</p></header>
        <ul class="an-bars">
            <?php foreach ($features['events'] as $item): ?>
                <li><span class="an-bars-label"><?php echo e($item['label']); ?></span>
                    <span class="an-bars-track"><i style="width: <?php echo round($item['uses'] / $featureMax * 100, 1); ?>%"></i></span>
                    <span class="an-bars-value"><b><?php echo $num($item['uses']); ?></b><small><?php echo $num($item['people']); ?> <?php echo $item['people'] === 1 ? 'person' : 'people'; ?></small></span></li>
            <?php endforeach; ?>
        </ul>
    </article>
</section>

<p class="an-privacy"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/></svg>Totals only. Groups with fewer than <?php echo ANALYTICS_MIN_GROUP; ?> people are merged or hidden so nobody can be singled out, as promised in the Privacy Notice.</p>
<script>
    // One listener for the whole document, so the button keeps working after the period form refreshes the page content.
    if (!window.campusAnalyticsPrint) {
        window.campusAnalyticsPrint = true;
        document.addEventListener('click', (event) => { if (event.target.closest('[data-an-print]')) window.print(); });
    }
</script>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
