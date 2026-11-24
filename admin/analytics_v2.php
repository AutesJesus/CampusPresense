<?php
require_once __DIR__ . '/../includes/init.php';
require_admin();
require_permission('analytics.view');

$range = analytics_range($conn, $_GET);
$report = analytics_v2_report($conn, $range);
$peak = $report['peak'];
$regulars = $report['regulars'];
$conversion = $report['conversion'];
$rangeParams = $range['preset'] === 'custom' ? ['range' => 'custom', 'from' => $range['fromDate'], 'to' => $range['toDate']] : ['range' => $range['preset']];

$num = static fn($value): string => number_format((float) $value);
$pct = static fn(float $part, float $whole): string => $whole > 0 ? round($part / $whole * 100) . '%' : '—';

/** A small inline-SVG bar chart; every bar has a tooltip. Mirrors the look of the main analytics charts. */
$barChart = static function (array $points, string $key, callable $tooltip): string {
    if (!$points) return '<p class="an-empty">No gate activity in this period.</p>';
    $width = 1100; $height = 230; $left = 36; $bottom = 26; $top = 10;
    $count = max(1, count($points));
    $peak = max(1, ...array_map(static fn($p) => (int) $p[$key], $points));
    $max = $peak <= 4 ? 4 : (int) (ceil($peak / 5) * 5);
    $plotW = $width - $left - 8; $plotH = $height - $top - $bottom;
    $slot = $plotW / $count; $barW = max(2, min(34, $slot * .68));
    $every = max(1, (int) ceil($count / 10));
    $svg = '<svg class="an-chart" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="Peak occupancy per day">';
    foreach ([0, .5, 1] as $frac) {
        $y = $top + $plotH * (1 - $frac);
        $svg .= '<line x1="' . $left . '" y1="' . round($y, 1) . '" x2="' . ($width - 8) . '" y2="' . round($y, 1) . '" class="an-gridline"/>';
        $svg .= '<text x="' . ($left - 6) . '" y="' . round($y + 3, 1) . '" class="an-axis" text-anchor="end">' . round($max * $frac) . '</text>';
    }
    foreach (array_values($points) as $i => $p) {
        $value = (int) $p[$key];
        $barH = $max > 0 ? $plotH * $value / $max : 0;
        $x = $left + $slot * $i + ($slot - $barW) / 2;
        $y = $top + $plotH - $barH;
        $svg .= '<g class="an-bar"><rect x="' . round($x, 1) . '" y="' . round($y, 1) . '" width="' . round($barW, 1) . '" height="' . round(max(0, $barH), 1) . '" rx="2"/>'
            . '<rect class="an-hit" x="' . round($left + $slot * $i, 1) . '" y="' . $top . '" width="' . round($slot, 1) . '" height="' . $plotH . '"/>'
            . '<title>' . e($tooltip($p)) . '</title></g>';
        if ($i % $every === 0) $svg .= '<text x="' . round($x + $barW / 2, 1) . '" y="' . ($height - 8) . '" class="an-axis" text-anchor="middle">' . e(date('M j', strtotime($p['date']))) . '</text>';
    }
    return $svg . '</svg>';
};
$pointLabel = static fn(string $date): string => date('D, M j', strtotime($date));

$activeNav = 'analytics';
$pageTitle = 'Analytics V2 | Campus Presence';
$pageHeading = 'Analytics V2';
require __DIR__ . '/../includes/admin_layout_start.php';
?>
<section class="an-head">
    <div>
        <h2>Analytics V2 <span class="an-v2-badge">Experimental</span></h2>
        <p>A deeper look at presence and onboarding — new views we're trying out. Trends and totals only, never individual records.</p>
    </div>
    <div class="an-head-actions">
        <a class="btn-outline" href="analytics.php?<?php echo e(http_build_query($rangeParams)); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>Back to analytics</a>
        <button type="button" class="btn-outline" data-an-print><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 9V3h10v6M7 17H4v-7h16v7h-3M7 14h10v7H7z"/></svg>Print / PDF</button>
    </div>
</section>

<form class="an-range card" method="get" action="analytics_v2.php">
    <div class="an-presets" role="group" aria-label="Period">
        <?php foreach (['7' => '7 days', '30' => '30 days', '90' => '90 days', 'all' => 'Whole pilot'] as $key => $label): ?>
            <a href="analytics_v2.php?range=<?php echo e((string) $key); ?>" <?php echo $range['preset'] === (string) $key ? 'aria-current="true"' : ''; ?>><?php echo e($label); ?></a>
        <?php endforeach; ?>
    </div>
    <div class="an-custom">
        <input type="hidden" name="range" value="custom">
        <label><span class="visually-hidden">From</span><input type="date" name="from" value="<?php echo e($range['fromDate']); ?>" max="<?php echo e(date('Y-m-d')); ?>" required></label>
        <span aria-hidden="true">–</span>
        <label><span class="visually-hidden">To</span><input type="date" name="to" value="<?php echo e($range['toDate']); ?>" max="<?php echo e(date('Y-m-d')); ?>" required></label>
        <button type="submit" class="btn-outline">Apply</button>
    </div>
    <p class="an-period"><strong><?php echo e($range['label']); ?></strong> · <?php echo $num($range['days']); ?> day<?php echo $range['days'] === 1 ? '' : 's'; ?></p>
</form>

<div class="an-kpis">
    <article class="card an-kpi"><span>Busiest moment</span><strong><?php echo $num($peak['peak']); ?></strong><small><?php echo $peak['peakDate'] ? 'most people inside at once · ' . e(date('M j', strtotime($peak['peakDate']))) : 'no gate activity yet'; ?></small></article>
    <article class="card an-kpi"><span>Regular visitors</span><strong><?php echo $num($regulars['regulars']); ?></strong><small><?php echo $num($regulars['oneTime']); ?> came only once · <?php echo $regulars['medianDays'] !== null ? 'median ' . $num(round($regulars['medianDays'])) . ' day' . (round($regulars['medianDays']) === 1.0 ? '' : 's') : 'no visits'; ?></small></article>
    <article class="card an-kpi"><span>Temporary → registered</span><strong><?php echo $pct($conversion['converted'], $conversion['total']); ?></strong><small><?php echo $num($conversion['converted']); ?> of <?php echo $num($conversion['total']); ?> temporary cards now have an account</small></article>
</div>

<section class="an-section">
    <div class="an-grid">
        <article class="card an-card an-span-2">
            <header class="an-card-head"><h3>Peak occupancy per day</h3><p>The most people inside at the same time each day, rebuilt from the order of entry and exit taps. This is the number that matters for room capacity and evacuation, not just how many came and went.</p></header>
            <?php echo $barChart($peak['series'], 'peak', static fn($p) => $pointLabel($p['date']) . ': ' . $p['peak'] . ' people at peak'); ?>
        </article>
        <article class="card an-card">
            <header class="an-card-head"><h3>How often people come</h3><p>Different days each person tapped in during this period. A steady campus has many regulars; a venue has mostly one-time visitors.</p></header>
            <?php if ($regulars['people']): ?>
            <div class="an-table-wrap"><table class="an-table">
                <thead><tr><th>Came on…</th><th class="num">People</th><th>Share</th></tr></thead>
                <tbody>
                    <?php foreach ($regulars['buckets'] as $bucket): ?>
                    <tr><td><?php echo e($bucket['label']); ?></td>
                        <td class="num"><?php echo $num($bucket['count']); ?></td>
                        <td><?php if ($regulars['people']): $share = $bucket['count'] / $regulars['people']; ?><span class="an-meter"><i style="width:<?php echo round($share * 100, 1); ?>%"></i></span><b><?php echo $pct($bucket['count'], $regulars['people']); ?></b><?php else: ?><span class="an-muted">—</span><?php endif; ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot><tr class="is-total"><td>Everyone who came</td><td class="num"><strong><?php echo $num($regulars['people']); ?></strong></td><td><b>100%</b></td></tr></tfoot>
            </table></div>
            <p class="an-chips"><span><?php echo $pct($regulars['regulars'], $regulars['people']); ?> came back on another day</span><span><?php echo $num($regulars['totalDays']); ?> person-days in total</span></p>
            <?php else: ?><p class="an-empty">No one tapped in during this period.</p><?php endif; ?>
        </article>
        <article class="card an-card">
            <header class="an-card-head"><h3>Temporary → registered</h3><p>Temporary cards work at the gate before the holder registers. This tracks how many of them later became real accounts — the onboarding funnel in reverse.</p></header>
            <?php if ($conversion['total']): ?>
            <ol class="an-funnel">
                <?php foreach ([
                    ['Temporary cards issued', $conversion['total'], 'given a profile so the card worked at the gate'],
                    ['Tapped in at least once', $conversion['tapped'], 'actually used at a gate'],
                    ['Now a registered account', $conversion['converted'], 'the same card is linked to a real account'],
                ] as [$label, $value, $hint]): ?>
                    <li><span class="an-funnel-text"><strong><?php echo e($label); ?></strong><small><?php echo e($hint); ?></small></span>
                        <span class="an-funnel-bar"><i style="width: <?php echo $conversion['total'] ? round($value / $conversion['total'] * 100, 1) : 0; ?>%"></i></span>
                        <span class="an-funnel-value"><b><?php echo $num($value); ?></b><small><?php echo $pct($value, $conversion['total']); ?></small></span></li>
                <?php endforeach; ?>
            </ol>
            <p class="an-chips"><span><?php echo $num($conversion['pending']); ?> still temporary</span></p>
            <?php else: ?><p class="an-empty">No temporary cards have been issued yet.</p><?php endif; ?>
        </article>
    </div>
</section>

<p class="an-v2-foot">More views are planned here — emergency roll-call (who's still inside), attendance streaks, and reader uptime. Tell us which would help most.</p>

<script>
    if (!window.campusAnalyticsV2) {
        window.campusAnalyticsV2 = true;
        document.addEventListener('click', (event) => { if (event.target.closest('[data-an-print]')) window.print(); });
    }
</script>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
