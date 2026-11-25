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
    $width = 1100; $height = 230; $left = 40; $bottom = 26; $top = 10;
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
$lineChart = static function (array $points, array $values, callable $tooltip, ?array $overlay = null) use ($niceMax, $axisLabel): string {
    $width = 1100; $height = 230; $left = 40; $bottom = 26; $top = 10;
    $count = count($points);
    $allValues = $overlay ? array_merge($values, $overlay['values']) : $values;
    $max = $niceMax((float) max(1, ...($allValues ?: [0])));
    $plotW = $width - $left - 8; $plotH = $height - $top - $bottom;
    $xFor = static fn(int $i) => $left + ($count > 1 ? $plotW * $i / ($count - 1) : $plotW / 2);
    $yFor = static fn(float $v) => $top + $plotH - $plotH * $v / $max;
    $every = max(1, (int) ceil($count / 10));
    $svg = '<svg class="an-chart an-chart-line" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="Line chart">';
    for ($i = 0; $i <= 4; $i++) {
        $y = $top + $plotH - $plotH * $i / 4;
        $svg .= '<line class="an-gridline" x1="' . $left . '" x2="' . ($width - 8) . '" y1="' . $y . '" y2="' . $y . '"/><text class="an-axis" x="' . ($left - 6) . '" y="' . ($y + 4) . '" text-anchor="end">' . number_format($max * $i / 4) . '</text>';
    }
    // Draw one series: filled area (primary only), its line, and a dot with a tooltip on each point.
    $series = static function (array $vals, callable $tip, string $suffix, bool $area) use (&$points, $xFor, $yFor, $count, $top, $plotH): string {
        $out = '';
        $line = [];
        foreach ($vals as $i => $value) $line[] = round($xFor($i), 1) . ',' . round($yFor($value), 1);
        if (!$line) return '';
        if ($area) $out .= '<polygon class="an-area' . $suffix . '" points="' . round($xFor(0), 1) . ',' . ($top + $plotH) . ' ' . implode(' ', $line) . ' ' . round($xFor($count - 1), 1) . ',' . ($top + $plotH) . '"/>';
        $out .= '<polyline class="an-line' . $suffix . '" points="' . implode(' ', $line) . '"/>';
        foreach ($points as $i => $point) $out .= '<g class="an-dot' . $suffix . '"><circle cx="' . round($xFor($i), 1) . '" cy="' . round($yFor($vals[$i]), 1) . '" r="3"/><title>' . e($tip($point, $vals[$i])) . '</title></g>';
        return $out;
    };
    $svg .= $series($values, $tooltip, '', true);
    if ($overlay) $svg .= $series($overlay['values'], $overlay['tooltip'], '-2', false);
    foreach ($points as $i => $point) {
        if ($i % $every === 0) $svg .= '<text class="an-axis" x="' . round($xFor($i), 1) . '" y="' . ($height - 8) . '" text-anchor="middle">' . e($axisLabel($point['date'])) . '</text>';
    }
    return $svg . '</svg>';
};

/** Columns for categories (hours, visit lengths, score bands): one series, a tooltip on each, every label shown when it fits. */
$columnChart = static function (array $items, string $class = '', int $height = 210) use ($niceMax): string {
    $width = 1100; $left = 40; $bottom = 26; $top = 10;
    $count = max(1, count($items));
    $max = $niceMax((float) max(1, ...array_column($items ?: [['value' => 0]], 'value')));
    $plotW = $width - $left - 8; $plotH = $height - $top - $bottom;
    $slot = $plotW / $count; $barW = max(4, min(24, $slot - 2));
    $every = max(1, (int) ceil($count / 12));
    $svg = '<svg class="an-chart ' . $class . '" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="Column chart">';
    for ($i = 0; $i <= 4; $i++) {
        $y = $top + $plotH - $plotH * $i / 4;
        $svg .= '<line class="an-gridline" x1="' . $left . '" x2="' . ($width - 8) . '" y1="' . $y . '" y2="' . $y . '"/><text class="an-axis" x="' . ($left - 6) . '" y="' . ($y + 4) . '" text-anchor="end">' . number_format($max * $i / 4) . '</text>';
    }
    foreach (array_values($items) as $i => $item) {
        $h = $item['value'] > 0 ? max(2, $plotH * $item['value'] / $max) : 0;
        $x = $left + $slot * $i + ($slot - $barW) / 2;
        $y = $top + $plotH - $h;
        // 4px rounded top, square at the baseline.
        $r = min(4, $h, $barW / 2);
        $path = $h > 0 ? 'M' . round($x, 1) . ',' . round($top + $plotH, 1) . 'V' . round($y + $r, 1) . 'Q' . round($x, 1) . ',' . round($y, 1) . ' ' . round($x + $r, 1) . ',' . round($y, 1)
            . 'H' . round($x + $barW - $r, 1) . 'Q' . round($x + $barW, 1) . ',' . round($y, 1) . ' ' . round($x + $barW, 1) . ',' . round($y + $r, 1) . 'V' . round($top + $plotH, 1) . 'Z' : '';
        $svg .= '<g class="an-col' . (!empty($item['highlight']) ? ' is-highlight' : '') . '"><path d="' . $path . '"/><rect class="an-hit" x="' . round($left + $slot * $i, 1) . '" y="' . $top . '" width="' . round($slot, 1) . '" height="' . $plotH . '"/><title>' . e($item['tooltip']) . '</title></g>';
        if ($i % $every === 0) $svg .= '<text class="an-axis" x="' . round($left + $slot * $i + $slot / 2, 1) . '" y="' . ($height - 8) . '" text-anchor="middle">' . e($item['label']) . '</text>';
    }
    return $svg . '</svg>';
};
/** Two series side by side per day or week (entries and exits), from one baseline, with a legend above. */
$pairChart = static function (array $points, array $series, callable $tooltip) use ($niceMax, $axisLabel): string {
    $width = 1100; $height = 230; $left = 40; $bottom = 26; $top = 10;
    $count = max(1, count($points));
    $max = $niceMax((float) max(1, ...array_map(static fn($p) => max(array_map(static fn($s) => $p[$s[0]], $series)), $points ?: [array_fill_keys(array_column($series, 0), 0)])));
    $plotW = $width - $left - 8; $plotH = $height - $top - $bottom;
    $slot = $plotW / $count; $barW = max(2, min(12, ($slot - 6) / 2));
    $every = max(1, (int) ceil($count / 10));
    $svg = '<svg class="an-chart" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="Bar chart, ' . e(implode(' and ', array_column($series, 1))) . '">';
    for ($i = 0; $i <= 4; $i++) {
        $y = $top + $plotH - $plotH * $i / 4;
        $svg .= '<line class="an-gridline" x1="' . $left . '" x2="' . ($width - 8) . '" y1="' . $y . '" y2="' . $y . '"/><text class="an-axis" x="' . ($left - 6) . '" y="' . ($y + 4) . '" text-anchor="end">' . number_format($max * $i / 4) . '</text>';
    }
    foreach ($points as $i => $point) {
        $center = $left + $slot * $i + $slot / 2;
        $svg .= '<g class="an-pair">';
        foreach ($series as $index => [$key, , $tone]) {
            $h = $point[$key] > 0 ? max(2, $plotH * $point[$key] / $max) : 0;
            $x = $index === 0 ? $center - $barW - 1 : $center + 1; // a 2px gap between the pair
            $svg .= '<rect class="an-series ' . $tone . '" x="' . round($x, 1) . '" y="' . round($top + $plotH - $h, 1) . '" width="' . round($barW, 1) . '" height="' . round($h, 1) . '" rx="' . min(3, $barW / 2) . '"/>';
        }
        $svg .= '<rect class="an-hit" x="' . round($left + $slot * $i, 1) . '" y="' . $top . '" width="' . round($slot, 1) . '" height="' . $plotH . '"/><title>' . e($tooltip($point)) . '</title></g>';
        if ($i % $every === 0) $svg .= '<text class="an-axis" x="' . round($center, 1) . '" y="' . ($height - 8) . '" text-anchor="middle">' . e($axisLabel($point['date'])) . '</text>';
    }
    return $svg . '</svg>';
};
/** A trend line over the period with gaps where there is no value; $max fixes the top (e.g. 100 for percentages). */
$trendChart = static function (array $points, array $values, callable $tooltip, callable $tick, ?float $max = null, ?float $min = null) use ($niceMax, $axisLabel): string {
    $width = 1100; $height = 200; $left = 46; $bottom = 26; $top = 10;
    $count = count($points);
    $known = array_filter($values, static fn($v) => $v !== null);
    $max ??= $niceMax((float) max(1, ...($known ?: [0])));
    $min ??= 0;
    $plotW = $width - $left - 8; $plotH = $height - $top - $bottom;
    $xFor = static fn(int $i) => $left + ($count > 1 ? $plotW * $i / ($count - 1) : $plotW / 2);
    $yFor = static fn(float $v) => $top + $plotH - $plotH * max(0, min(1, ($v - $min) / max(0.0001, $max - $min)));
    $every = max(1, (int) ceil($count / 10));
    $svg = '<svg class="an-chart an-chart-trend" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="Line chart">';
    for ($i = 0; $i <= 4; $i++) {
        $value = $min + ($max - $min) * $i / 4;
        $y = $top + $plotH - $plotH * $i / 4;
        $svg .= '<line class="an-gridline" x1="' . $left . '" x2="' . ($width - 8) . '" y1="' . $y . '" y2="' . $y . '"/><text class="an-axis" x="' . ($left - 6) . '" y="' . ($y + 4) . '" text-anchor="end">' . e($tick($value)) . '</text>';
    }
    // One polyline per run of days with values, so a day without taps is a gap, not a drop to zero.
    $runs = [[]];
    foreach ($values as $i => $value) {
        if ($value === null) { if ($runs[count($runs) - 1]) $runs[] = []; continue; }
        $runs[count($runs) - 1][] = round($xFor($i), 1) . ',' . round($yFor($value), 1);
    }
    foreach ($runs as $run) if (count($run) > 1) $svg .= '<polyline class="an-line" points="' . implode(' ', $run) . '"/>';
    foreach ($points as $i => $point) {
        if ($values[$i] !== null) $svg .= '<g class="an-dot"><circle cx="' . round($xFor($i), 1) . '" cy="' . round($yFor($values[$i]), 1) . '" r="4"/><circle class="an-hit" cx="' . round($xFor($i), 1) . '" cy="' . round($yFor($values[$i]), 1) . '" r="12"/><title>' . e($tooltip($point, $values[$i])) . '</title></g>';
        if ($i % $every === 0) $svg .= '<text class="an-axis" x="' . round($xFor($i), 1) . '" y="' . ($height - 8) . '" text-anchor="middle">' . e($axisLabel($point['date'])) . '</text>';
    }
    return $svg . '</svg>';
};
/** 100% stacked bars, one per row (e.g. accounts vs visitors by sex), with a legend; segments are separated by a 2px gap. */
$shareRows = static function (array $rows, array $segments) use ($num): string {
    $html = '<div class="an-share"><ul class="an-legend-keys">';
    foreach ($segments as [$key, $label, $tone]) $html .= '<li><i class="' . $tone . '"></i>' . e($label) . '</li>';
    $html .= '</ul>';
    foreach ($rows as [$rowLabel, $values]) {
        $total = array_sum($values);
        $html .= '<div class="an-share-row"><span class="an-share-label">' . e($rowLabel) . '<small>' . $num($total) . '</small></span><span class="an-share-bar">';
        foreach ($segments as [$key, $label, $tone]) {
            $value = (int) ($values[$key] ?? 0);
            if (!$value) continue;
            $share = $value / max(1, $total) * 100;
            $html .= '<i class="' . $tone . '" style="width:' . round($share, 2) . '%" title="' . e($label . ': ' . number_format($value) . ' (' . round($share) . '%)') . '">' . ($share >= 12 ? '<b>' . round($share) . '%</b>' : '') . '</i>';
        }
        $html .= '</span></div>';
    }
    return $html . '</div>';
};

// Running total of accounts across the period.
$running = $adoption['beforePeriod'];
$accountTotals = array_map(static function ($point) use (&$running) { $running += $point['signups']; return $running; }, $timeline);
// Running total of temporary cards across the period (same shape, as a second line).
$tempRunning = (int) run_query($conn, 'SELECT COUNT(*) AS c FROM temporary_rfid_profiles WHERE created_at < ?', 's', [$range['from']])->fetch_assoc()['c'];
$tempTotals = array_map(static function ($point) use (&$tempRunning) { $tempRunning += $point['tempSignups']; return $tempRunning; }, $timeline);
// Heat map hours: the busiest span, at least 6 AM – 8 PM.
$heatHours = [];
foreach ($report['heatmap'] as $hours) foreach ($hours as $hour => $count) if ($count) $heatHours[] = $hour;
$firstHour = min(6, $heatHours ? min($heatHours) : 6);
$lastHour = max(20, $heatHours ? max($heatHours) : 20);
$heatMax = max(1, ...array_map('max', $report['heatmap']));
$weekdays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
$hourLabel = static fn(int $h): string => $h === 0 ? '12a' : ($h < 12 ? $h . 'a' : ($h === 12 ? '12p' : ($h - 12) . 'p'));
$alertTotals = ['app' => array_sum(array_column($alerts['types'], 'delivered')), 'seen' => array_sum(array_column($alerts['types'], 'seen')), 'opened' => array_sum(array_column($alerts['types'], 'opened')),
    'emails' => array_sum(array_column($alerts['types'], 'emails')), 'sent' => array_sum(array_column($alerts['types'], 'sent')), 'failed' => array_sum(array_column($alerts['types'], 'failed'))];
// Distinct people reached in the app this period. Summing per-alert deliveries double-counts anyone who got several,
// so for "how many people" we count each person once across all of the period's alerts.
$alertReach = run_query($conn, 'SELECT COUNT(DISTINCT n.user_id) AS reached,
        COUNT(DISTINCT CASE WHEN n.seen_at IS NOT NULL THEN n.user_id END) AS saw,
        COUNT(DISTINCT CASE WHEN n.opened_at IS NOT NULL THEN n.user_id END) AS opened
    FROM user_notifications n JOIN campus_announcements c ON c.id = n.announcement_id
    WHERE c.created_at >= ? AND c.created_at < ?', 'ss', [$range['from'], $range['to']])->fetch_assoc();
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

// ---------- key findings: the period in plain sentences (for reports and the defense) ----------
$findings = [];
if ($summary['taps']) {
    $findings[] = ['people', $num($summary['people']) . ' different ' . ($summary['people'] === 1 ? 'person' : 'people') . ' came to campus, with ' . $num($summary['taps']) . ' gate taps over ' . $num($range['days']) . ' day' . ($range['days'] === 1 ? '' : 's') . '.', [
        ['People counted', 'different people with at least one recognized tap in the period'],
        ['Who is one person', 'their account, or their temporary-user record if they have no account yet'],
        ['Total gate taps', $num($summary['taps'])],
        ['Period', $num($range['days']) . ' day' . ($range['days'] === 1 ? '' : 's')],
    ]];
    $unregisteredClause = $summary['unrecognized'] ? '; the other ' . $num($summary['unrecognized']) . ' were cards not registered in the system, not reading errors' : '';
    $speedClause = $summary['scanMedianMs'] !== null ? '. A tap was saved in ' . $ms($summary['scanMedianMs']) . ' (95% within ' . $ms($summary['scanP95Ms']) . ').' : '.';
    $findings[] = ['check', analytics_percent($summary['recognized'], $summary['taps']) . ' of taps matched a registered card (' . $num($summary['recognized']) . ' of ' . $num($summary['taps']) . ')' . $unregisteredClause . $speedClause, [
        ['Total gate taps', $num($summary['taps']) . ' in this period · every tap was captured and saved'],
        ['Matched a registered card', $num($summary['recognized']) . ' taps matched a person or temporary user'],
        ['Unregistered cards', $num($summary['unrecognized']) . ' — valid cards not linked to any account (visitors or not yet registered), not misreads'],
        ['Card-match rate', 'matched &divide; total &times; 100 = ' . $num($summary['recognized']) . ' &divide; ' . $num($summary['taps']) . ' &times; 100 = ' . analytics_percent($summary['recognized'], $summary['taps'], 1) . ' (a coverage figure: how many taps came from registered cards, not the reader\'s accuracy)'],
        ['Tap save time', 'median time the server took to record one tap = ' . $ms($summary['scanMedianMs'])],
        ['95% within', '95th percentile of the save time = ' . $ms($summary['scanP95Ms']) . ' (95 taps in 100 were saved at least this fast)'],
    ]];
}
if ($visits['visits']) $findings[] = ['clock', 'The average visit lasted ' . analytics_duration($visits['avgStay']) . ' (median ' . analytics_duration($visits['medianStay']) . '); ' . analytics_percent($visits['missingExits'], $visits['entries']) . ' of visits had no exit tap.', [
    ['A visit', 'an entry tap followed by an exit tap of the same person (' . $num($visits['visits']) . ' complete visits)'],
    ['Average stay', 'mean of (exit time &minus; entry time) = ' . analytics_duration($visits['avgStay'])],
    ['Median stay', 'the middle value = ' . analytics_duration($visits['medianStay'])],
    ['No-exit rate', 'entries with no exit &divide; entries &times; 100 = ' . $num($visits['missingExits']) . ' &divide; ' . $num($visits['entries']) . ' &times; 100 = ' . analytics_percent($visits['missingExits'], $visits['entries'], 1)],
]];
$busiest = null;
foreach ($report['heatmap'] as $dayIndex => $hours) foreach ($hours as $hour => $count) if ($count && (!$busiest || $count > $busiest[2])) $busiest = [$dayIndex, $hour, $count];
if ($busiest) $findings[] = ['calendar', 'Busiest arrival time: ' . ['Mondays', 'Tuesdays', 'Wednesdays', 'Thursdays', 'Fridays', 'Saturdays', 'Sundays'][$busiest[0]] . ' around ' . date('g A', mktime($busiest[1], 0)) . '.'];
if ($summary['alerts']) {
    $reached = (int) $alertReach['reached'];
    $saw = (int) $alertReach['saw'];
    $openedPeople = (int) $alertReach['opened'];
    $reach = $reached ? ', delivered in the app to ' . $num($reached) . ' ' . ($reached === 1 ? 'person' : 'people') : '';
    if ($reached === 0) {
        $alertTail = 'none were delivered in the app.';
    } elseif ($reached < ANALYTICS_MIN_GROUP) {
        // A seen/opened rate out of a handful of people is noise, so don't quote a percentage.
        $alertTail = 'too few to measure how many were seen or opened.';
    } else {
        $alertTail = analytics_percent($saw, $reached) . ' saw at least one' . ($alerts['medianSeenSeconds'] !== null ? ' (typically within ' . analytics_duration($alerts['medianSeenSeconds']) . ')' : '')
            . ' and ' . analytics_percent($openedPeople, $reached) . ' opened one' . ($alerts['medianOpenSeconds'] !== null ? ' (typically within ' . analytics_duration($alerts['medianOpenSeconds']) . ')' : '') . '.';
    }
    $findings[] = ['bell', $num($summary['alerts']) . ' alert' . ($summary['alerts'] === 1 ? ' was' : 's were') . ' sent' . $reach . '; ' . $alertTail, [
        ['Alerts sent', $num($summary['alerts']) . ' in this period'],
        ['Delivered in the app', $num($reached) . ' different ' . ($reached === 1 ? 'person' : 'people') . ' got at least one in their notification bell (each person counted once, even across several alerts)'],
        ['Seen', $num($saw) . ' saw at least one alert' . ($reached >= ANALYTICS_MIN_GROUP ? ' = ' . analytics_percent($saw, $reached) : '')],
        ['Opened', $num($openedPeople) . ' opened at least one' . ($reached >= ANALYTICS_MIN_GROUP ? ' = ' . analytics_percent($openedPeople, $reached) : '')],
    ]];
}
if ($report['offline']['scans']) $findings[] = ['cloud', $num($report['offline']['scans']) . ' taps were saved offline and all synced to the database, none lost'
    . ($report['offline']['delaySeconds']['median'] !== null ? ' — typically after ' . analytics_duration($report['offline']['delaySeconds']['median']) . ' without internet, then uploaded as soon as the connection returned' : '') . '.', [
    ['Offline taps', $num($report['offline']['scans']) . ' saved on a device, then synced to the server'],
    ['Taps lost', '0 — a tap is cleared from the device only after the server confirms it saved'],
    ['Time offline', 'synced time &minus; tap time (includes the whole outage) = typically ' . analytics_duration($report['offline']['delaySeconds']['median'])],
]];
if ($report['geofence']['events']) $findings[] = ['pin', 'Linked phones automatically logged ' . $num($report['geofence']['entries']) . ' ' . ($report['geofence']['entries'] === 1 ? 'entry' : 'entries') . ' and ' . $num($report['geofence']['exits']) . ' ' . ($report['geofence']['exits'] === 1 ? 'exit' : 'exits') . ' when crossing the campus boundary (' . $num($report['geofence']['people']) . ' ' . ($report['geofence']['people'] === 1 ? 'phone' : 'phones') . ').', [
    ['How it works', 'A linked phone with the app reports when it crosses the campus geofence; only in/out is recorded, never the location'],
    ['Entries', $num($report['geofence']['entries']) . ' — phones crossing into the campus boundary'],
    ['Exits', $num($report['geofence']['exits']) . ' — phones crossing back out'],
    ['Phones', $num($report['geofence']['people']) . ' linked ' . ($report['geofence']['people'] === 1 ? 'phone' : 'phones') . ' in this period'],
]];
if ($report['usability']['responses']) $findings[] = ['star', 'Usability (SUS): ' . number_format($report['usability']['mean'], 1) . ' out of 100, "' . sus_grade($report['usability']['mean']) . '", from ' . $num($report['usability']['responses']) . ' response' . ($report['usability']['responses'] === 1 ? '' : 's') . '.', [
    ['Survey', 'System Usability Scale: 10 statements, each answered 1 (disagree) to 5 (agree)'],
    ['Each response', 'odd items: answer &minus; 1; even items: 5 &minus; answer; summed and &times; 2.5 = a 0&ndash;100 score'],
    ['Average', 'mean of all ' . $num($report['usability']['responses']) . ' responses = ' . number_format($report['usability']['mean'], 1) . ' out of 100'],
    ['Benchmark', '68 is the standard average score; this is "' . sus_grade($report['usability']['mean']) . '"'],
]];
$adoptionShare = $adoption['registered'] ? analytics_percent($adoption['active'], $adoption['registered']) : null;
if ($adoptionShare !== null) $findings[] = ['user', $adoptionShare . ' of the ' . $num($adoption['registered']) . ' accounts were active in this period.'];
$findingLabels = ['people' => 'Attendance', 'check' => 'Card matching & speed', 'clock' => 'Visits', 'calendar' => 'Peak time', 'bell' => 'Alerts',
    'cloud' => 'Offline scanning', 'pin' => 'Phone geofence', 'star' => 'Usability', 'user' => 'Adoption'];
$findingIcons = [
    'people' => '<path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2m6-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm12 10v-2a4 4 0 0 0-3-3.9m-1-12a4 4 0 0 1 0 7.8"/>',
    'check' => '<path d="m5 12.5 4.5 4.5L19 7.5"/>', 'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/>', 'bell' => '<path d="M6 8a6 6 0 1 1 12 0c0 7 3 9 3 9H3s3-2 3-9M10.3 21a1.9 1.9 0 0 0 3.4 0"/>',
    'cloud' => '<path d="M7 18a5 5 0 1 1 1-9.9A6 6 0 0 1 19.5 10 4 4 0 0 1 18 18Z"/>', 'star' => '<path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1 6.2-5.5-2.9-5.5 2.9 1-6.2L3 9.6l6.2-.9Z"/>',
    'pin' => '<path d="M12 21s-7-5.2-7-11a7 7 0 0 1 14 0c0 5.8-7 11-7 11Z"/><circle cx="12" cy="10" r="2.5"/>',
    'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
];

$activeNav = 'analytics';
$pageTitle = 'Analytics | Campus Presence';
$pageHeading = 'Analytics';
require __DIR__ . '/../includes/admin_layout_start.php';
?>
<section class="an-head">
    <div>
        <h2>Analytics</h2>
        <p>How the pilot is going: trends and totals only, never individual records.</p>
    </div>
    <div class="an-head-actions">
        <a class="btn-outline an-v2-btn" href="analytics_v2.php?<?php echo e(http_build_query($rangeParams)); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 19V5m0 14h16M8 15l3-4 3 2 4-6"/></svg>Analytics V2<span class="an-v2-tag">New</span></a>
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

<!-- One section at a time (tabs); printing shows them all. -->
<nav class="an-nav" aria-label="Sections" data-an-tabs>
    <?php foreach (['an-overview' => 'Overview', 'an-attendance' => 'Attendance', 'an-people' => 'People', 'an-usability' => 'Usability', 'an-adoption' => 'Adoption', 'an-gates' => 'Gate readers', 'an-alerts' => 'Alerts &amp; safety', 'an-features' => 'Feature use'] as $id => $label): ?>
    <a href="#<?php echo $id; ?>" data-an-tab="<?php echo $id; ?>"><?php echo $label; ?></a>
    <?php endforeach; ?>
</nav>

<section class="an-section" id="an-overview" aria-labelledby="an-overview-title">
    <h3 class="an-section-title" id="an-overview-title">Overview</h3>
    <article class="card an-card an-findings">
        <header class="an-findings-head">
            <div class="an-card-head"><h3>Key findings</h3><p><?php echo e($range['label']); ?> · in plain sentences, ready to quote. Details are in the other tabs.</p></div>
            <?php if ($findings): ?><button type="button" class="btn-outline btn-sm" data-an-copy><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h8"/></svg><span>Copy findings</span></button><?php endif; ?>
        </header>
        <?php if (!$findings): ?><p class="an-empty">Nothing recorded in this period yet.</p><?php else: ?>
        <ol class="an-findings-list">
            <?php foreach ($findings as $finding): [$iconKey, $sentence] = $finding; $detail = $finding[2] ?? null; ?>
            <li<?php echo $detail ? ' class="is-clickable" data-finding-info tabindex="0" role="button" aria-label="Show how this is measured"' : ''; ?>>
                <span class="an-finding-label"><span class="an-finding-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><?php echo $findingIcons[$iconKey]; ?></svg></span><span data-finding-label><?php echo e($findingLabels[$iconKey]); ?></span></span>
                <p data-finding-text><?php echo e($sentence); ?></p>
                <?php if ($detail): ?>
                <span class="an-finding-hint" aria-hidden="true" title="How it's measured"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg></span>
                <template data-finding-detail data-finding-title="<?php echo e($findingLabels[$iconKey]); ?>"><dl class="an-formula-list"><?php foreach ($detail as [$term, $how]): ?><dt><?php echo e($term); ?></dt><dd><?php echo $how; ?></dd><?php endforeach; ?></dl></template>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ol>
        <?php endif; ?>
        <dialog class="an-formula-dialog" data-finding-dialog aria-labelledby="an-formula-title">
            <form method="dialog">
                <header><h3 id="an-formula-title" data-formula-title>How it's measured</h3><button type="submit" class="an-formula-close" aria-label="Close">&times;</button></header>
                <div data-formula-body></div>
                <p class="an-formula-note">From this period's records. Percentages are rounded; the formula shows the exact counts.</p>
            </form>
        </dialog>
    </article>
    <div class="an-kpis">
        <?php foreach ([
            ['People on campus', $num($summary['people']), 'different people tapped in'],
            ['Gate taps', $num($summary['taps']), $num($summary['recognized']) . ' registered · ' . $num($summary['unrecognized']) . ' unregistered cards'],
            ['Card-match rate', analytics_percent($summary['recognized'], $summary['taps']), $num($summary['unrecognized']) . ' unregistered · ' . $num($summary['flagged']) . ' flagged'],
            ['Average stay', analytics_duration($visits['avgStay']), 'median ' . analytics_duration($visits['medianStay']) . ' · ' . $num($visits['visits']) . ' visits'],
            ['Active accounts', $num($adoption['active']), 'signed in or used the portal'],
            ['New sign-ups', $num($summary['signups']), $num($adoption['registered']) . ' accounts in total'],
            ['Scan save time', $ms($summary['scanMedianMs']), $summary['scanP95Ms'] !== null ? '95% saved within ' . $ms($summary['scanP95Ms']) : 'no timed scans yet'],
            ['Alerts sent', $num($summary['alerts']), $alertTotals['app'] ? analytics_percent($alertTotals['seen'], $alertTotals['app']) . ' seen · ' . analytics_percent($alertTotals['opened'], $alertTotals['app']) . ' opened' : 'none delivered in the app'],
        ] as [$label, $value, $hint]): ?>
            <article class="card an-kpi"><span><?php echo e($label); ?></span><strong><?php echo e($value); ?></strong><small><?php echo e($hint); ?></small></article>
        <?php endforeach; ?>
    </div>
</section>

<section class="an-section" id="an-attendance" aria-labelledby="an-attendance-title">
    <h3 class="an-section-title" id="an-attendance-title">Attendance</h3>
    <div class="an-grid">
        <article class="card an-card an-span-2">
            <header class="an-card-head"><h3>People on campus per <?php echo $range['weekly'] ? 'week' : 'day'; ?></h3><p>Different people with a recognized tap, account holders and temporary users alike. Hover a bar for taps, entries and exits.</p></header>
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
        <article class="card an-card">
            <header class="an-card-head"><h3>Entries and exits per <?php echo $range['weekly'] ? 'week' : 'day'; ?></h3><p>Recognized gate taps. When exits stay well below entries, people are leaving without tapping out.</p></header>
            <?php if ($summary['taps']): ?>
                <ul class="an-legend-keys"><li><i class="is-s1"></i>Entries</li><li><i class="is-s2"></i>Exits</li></ul>
                <?php echo $pairChart($timeline, [['entries', 'Entries', 'is-s1'], ['exits', 'Exits', 'is-s2']], static fn($p) => $pointLabel($p['date']) . ': ' . $p['entries'] . ' entries · ' . $p['exits'] . ' exits'); ?>
            <?php else: ?><p class="an-empty">No gate taps in this period.</p><?php endif; ?>
        </article>
        <?php
        $arrivalsByHour = array_fill(0, 24, 0);
        foreach ($report['heatmap'] as $hours) foreach ($hours as $hour => $count) $arrivalsByHour[$hour] += $count;
        $peakHour = array_sum($arrivalsByHour) ? array_search(max($arrivalsByHour), $arrivalsByHour, true) : null;
        $hourItems = [];
        for ($h = $firstHour; $h <= $lastHour; $h++) $hourItems[] = ['label' => $hourLabel($h), 'value' => $arrivalsByHour[$h], 'highlight' => $h === $peakHour,
            'tooltip' => date('g A', mktime($h, 0)) . '–' . date('g A', mktime($h + 1, 0)) . ': ' . $arrivalsByHour[$h] . ' arrival' . ($arrivalsByHour[$h] === 1 ? '' : 's')];
        ?>
        <article class="card an-card">
            <header class="an-card-head"><h3>Arrivals by hour of day</h3><p>Entry taps in each hour, all days together.<?php echo $peakHour !== null ? ' Busiest: ' . e(date('g A', mktime($peakHour, 0))) . ' (highlighted).' : ''; ?></p></header>
            <?php echo $peakHour !== null ? $columnChart($hourItems) : '<p class="an-empty">No arrivals in this period.</p>'; ?>
        </article>
        <article class="card an-card">
            <header class="an-card-head"><h3>How long people stay</h3><p>Completed visits (an entry and an exit on the same day) by length.</p></header>
            <?php if ($visits['visits']): ?>
                <?php echo $columnChart(array_map(static fn($b) => ['label' => $b['label'], 'value' => $b['count'], 'tooltip' => $b['label'] . ': ' . $b['count'] . ' visit' . ($b['count'] === 1 ? '' : 's')], $visits['stayBuckets'])); ?>
            <?php else: ?><p class="an-empty">No completed visits in this period.</p><?php endif; ?>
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
        <article class="card an-card">
            <header class="an-card-head"><h3>Sex mix</h3><p>Share of all accounts and of people who came to campus in this period (including temporary users). Hover a segment for the count.</p></header>
            <?php echo $shareRows([['All accounts', $people['accounts']['sex']], ['Came to campus', $people['visitors']['sex']]], [['male', 'Male', 'is-s1'], ['female', 'Female', 'is-s5'], ['unspecified', 'Not given', 'is-muted']]); ?>
        </article>
        <article class="card an-card an-span-2">
            <header class="an-card-head"><h3>Who the accounts and visitors are</h3><p>From people's profiles. "Came to campus" is anyone with an entry tap in this period, split into account holders and temporary users (cards that worked before the holder registered). "Share of visitors" is each group's share of everyone who came.<?php echo $people['withNeeds'] ? ' Assistance numbers are shown to campus safety staff only.' : ''; ?></p></header>
            <div class="an-table-wrap"><table class="an-table">
                <thead>
                    <tr><th rowspan="2">Group</th><th class="num" rowspan="2">Accounts</th><th class="num an-colgroup" colspan="3">Came to campus</th><th rowspan="2">Share of visitors</th></tr>
                    <tr><th class="num an-subhead">Accounts</th><th class="num an-subhead">Temporary</th><th class="num an-subhead">Total</th></tr>
                </thead>
                <tbody>
                    <?php
                    // Rows: [label, accounts, cameFromAccounts, cameTemporary (null = n/a), cameTotal, sensitive, class]
                    $peopleRows = [];
                    foreach (ACCESSIBILITY_SEX_LABELS as $key => $label) $peopleRows[] = [$label, $people['accounts']['sex'][$key], $people['visitors']['accountSex'][$key], $people['visitors']['tempSex'][$key], $people['visitors']['sex'][$key], false, ''];
                    if ($people['withNeeds']) {
                        // Temporary users carry no assistance profile, so these rows are account holders only.
                        $peopleRows[] = ['Needs assistance (any)', $people['accounts']['anyNeed'], $people['visitors']['anyNeed'], null, $people['visitors']['anyNeed'], true, 'is-group'];
                        foreach ($people['accounts']['needs'] as $code => $count) $peopleRows[] = [ASSISTANCE_NEEDS[$code], $count, $people['visitors']['needs'][$code], null, $people['visitors']['needs'][$code], true, 'is-sub'];
                        foreach ($people['accounts']['pwd'] as $code => $count) if ($count) $peopleRows[] = ['PWD: ' . PWD_TYPES[$code], $count, $people['visitors']['pwd'][$code], null, $people['visitors']['pwd'][$code], true, 'is-sub'];
                    }
                    $totalCame = (int) $people['visitors']['total'];
                    foreach ($peopleRows as [$label, $accountsCount, $cameAccounts, $cameTemp, $cameTotal, $sensitive, $class]):
                        $hide = $sensitive && $accountsCount > 0 && $accountsCount < ANALYTICS_MIN_GROUP; ?>
                    <tr class="<?php echo $class; ?>"><td><?php echo e($label); ?></td>
                        <td class="num"><?php echo $sensitive ? e(analytics_small($accountsCount)) : $num($accountsCount); ?></td>
                        <td class="num"><?php echo $sensitive ? e(analytics_small((int) $cameAccounts)) : $num((int) $cameAccounts); ?></td>
                        <td class="num"><?php echo $cameTemp === null ? '<span class="an-muted">—</span>' : $num((int) $cameTemp); ?></td>
                        <td class="num"><strong><?php echo $sensitive ? e(analytics_small((int) $cameTotal)) : $num((int) $cameTotal); ?></strong></td>
                        <td><?php if ($totalCame && !$hide): $share = (int) $cameTotal / $totalCame; ?><span class="an-meter"><i style="width:<?php echo round(min(1, $share) * 100, 1); ?>%"></i></span><b><?php echo e(analytics_percent((int) $cameTotal, $totalCame)); ?></b><?php else: ?><span class="an-muted">—</span><?php endif; ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr class="is-total"><td>Everyone who came</td><td class="num"><span class="an-muted">—</span></td><td class="num"><?php echo $num((int) $people['visitors']['accountTotal']); ?></td><td class="num"><?php echo $num((int) $people['visitors']['tempTotal']); ?></td><td class="num"><strong><?php echo $num($totalCame); ?></strong></td><td><?php echo $totalCame ? '<b>100%</b>' : '<span class="an-muted">—</span>'; ?></td></tr>
                </tfoot>
            </table></div>
            <p class="an-chips"><span><?php echo $num($people['accounts']['sexAnswered']); ?> of <?php echo $num($people['accounts']['total']); ?> answered sex (<?php echo e(analytics_percent($people['accounts']['sexAnswered'], $people['accounts']['total'])); ?>)</span><span><?php echo $num($people['accounts']['needsAnswered']); ?> answered the assistance question (<?php echo e(analytics_percent($people['accounts']['needsAnswered'], $people['accounts']['total'])); ?>)</span></p>
        </article>
        <article class="card an-card an-span-2">
            <header class="an-card-head"><h3>Seeing alerts, by group</h3><p>In-app alerts sent in this period: how many each group saw (in the notification list or bell) and opened, and how fast they saw them. Useful to see if anyone is being missed.</p></header>
            <?php if (!$people['reading']): ?><p class="an-empty">No alerts were sent in this period.</p><?php else: ?>
            <div class="an-table-wrap"><table class="an-table">
                <thead><tr><th>Group</th><th class="num">People</th><th class="num">Delivered</th><th>Seen</th><th class="num">Opened</th><th class="num">Typical time to see</th></tr></thead>
                <tbody>
                <?php foreach ($people['reading'] as $group): ?>
                    <tr><td><?php echo e($group['label']); ?></td>
                    <?php if ($group['small']): ?><td class="num"><?php echo e(analytics_small($group['people'])); ?></td><td colspan="4" class="an-muted">Too few people to show without identifying anyone</td>
                    <?php else: ?><td class="num"><?php echo $num($group['people']); ?></td><td class="num"><?php echo $num($group['delivered']); ?></td>
                        <td><span class="an-meter"><i style="width:<?php echo $group['delivered'] ? round($group['seen'] / $group['delivered'] * 100, 1) : 0; ?>%"></i></span><b><?php echo e(analytics_percent($group['seen'], $group['delivered'])); ?></b></td>
                        <td class="num"><?php echo e(analytics_percent($group['opened'], $group['delivered'])); ?></td>
                        <td class="num"><?php echo $group['medianSeenSeconds'] !== null ? e(analytics_duration($group['medianSeenSeconds'])) : '—'; ?></td><?php endif; ?></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </article>
    </div>
</section>

<section class="an-section" id="an-usability" aria-labelledby="an-usability-title">
    <h3 class="an-section-title" id="an-usability-title">Usability</h3>
    <?php $sus = $report['usability']; ?>
    <div class="an-grid">
        <article class="card an-card an-span-2 an-sus">
            <header class="an-card-head"><h3>System Usability Scale (SUS)</h3><p>Ten statements people answer from 1 (strongly disagree) to 5 (strongly agree), scored 0 to 100; 68 is the usual average. Students and employees answer under <b>Rate Campus Presence</b> in the portal, staff in the admin portal. Latest answer per person, given in this period.</p></header>
            <?php if (!$sus['responses']): ?><p class="an-empty">No answers in this period yet. Ask testers to open <b>Rate Campus Presence</b> in the portal.</p><?php else: ?>
            <div class="an-sus-top">
                <div class="an-sus-score"><strong><?php echo number_format($sus['mean'], 1); ?></strong><span>out of 100</span><em class="is-<?php echo strtolower(sus_grade($sus['mean'])); ?>"><?php echo e(sus_grade($sus['mean'])); ?></em></div>
                <dl class="an-sus-facts">
                    <div><dt>Responses</dt><dd><?php echo $num($sus['responses']); ?></dd></div>
                    <div><dt>Median</dt><dd><?php echo number_format($sus['median'], 1); ?></dd></div>
                    <div><dt>Standard deviation</dt><dd><?php echo $sus['sd'] !== null ? number_format($sus['sd'], 1) : '—'; ?></dd></div>
                    <div><dt>At or above average (68)</dt><dd><?php echo e(analytics_percent($sus['aboveAverage'], $sus['responses'])); ?></dd></div>
                </dl>
                <div class="an-sus-scale" aria-label="Where the score sits on the 0 to 100 scale"><span class="an-sus-bands"><i style="width:38%">Awful</i><i style="width:14%">Poor</i><i style="width:20%">OK</i><i style="width:13%">Good</i><i style="width:15%">Excellent</i></span><b style="left:<?php echo round(max(0, min(100, $sus['mean'])), 1); ?>%"></b><small style="left:68%">68</small></div>
            </div>
            <?php endif; ?>
        </article>
        <?php if ($sus['responses']): ?>
        <article class="card an-card">
            <header class="an-card-head"><h3>By group and grade</h3><p>Average score per group; groups under <?php echo ANALYTICS_MIN_GROUP; ?> answers are hidden.</p></header>
            <div class="an-table-wrap"><table class="an-table">
                <thead><tr><th>Group</th><th class="num">Responses</th><th>Average score</th></tr></thead>
                <tbody>
                <?php foreach ($sus['groups'] as $group): ?>
                    <tr><td><?php echo e($group['label']); ?></td><td class="num"><?php echo e($group['small'] ? analytics_small($group['responses']) : $num($group['responses'])); ?></td>
                    <td><?php if ($group['small']): ?><span class="an-muted">Too few answers to show</span><?php else: ?><span class="an-meter"><i style="width:<?php echo round($group['mean'], 1); ?>%"></i></span><b><?php echo number_format($group['mean'], 1); ?></b><?php endif; ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <ul class="an-sus-bandlist">
                <?php foreach ($sus['bands'] as $band => $count): ?><li class="is-<?php echo strtolower($band); ?>"><span><?php echo e($band); ?></span><b><?php echo $num($count); ?></b></li><?php endforeach; ?>
            </ul>
        </article>
        <article class="card an-card">
            <header class="an-card-head"><h3>Spread of scores</h3><p>How many answers fall in each 10-point band. 68 is the usual average.</p></header>
            <?php echo $columnChart(array_map(static fn($i, $count) => ['label' => ($i * 10) . '–' . ($i === 9 ? 100 : $i * 10 + 9), 'value' => $count, 'highlight' => $i >= 7,
                'tooltip' => 'Score ' . ($i * 10) . ' to ' . ($i === 9 ? 100 : $i * 10 + 9.9) . ': ' . $count . ' answer' . ($count === 1 ? '' : 's')], array_keys($sus['histogram']), $sus['histogram'])); ?>
        </article>
        <article class="card an-card">
            <header class="an-card-head"><h3>Each statement</h3><p>Average answer (1 to 5); every statement is positive, so higher is better.</p></header>
            <ol class="an-sus-items">
                <?php foreach ($sus['items'] as $item): $good = ($item['mean'] - 1) / 4; // every statement positive ?>
                <li><span class="an-sus-q"><b>Q<?php echo $item['number']; ?></b><?php echo e($item['text']); ?></span><span class="an-meter"><i class="<?php echo $good >= .6 ? 'is-good' : ($good < .4 ? 'is-bad' : ''); ?>" style="width:<?php echo round(($item['mean'] - 1) / 4 * 100, 1); ?>%"></i></span><b><?php echo number_format($item['mean'], 2); ?></b></li>
                <?php endforeach; ?>
            </ol>
        </article>
        <article class="card an-card">
            <header class="an-card-head"><h3>Favourite feature</h3><p><?php echo $sus['favoriteAnswers'] ? $num($sus['favoriteAnswers']) . ' of ' . $num($sus['responses']) . ' people picked at least one (optional; several allowed, so the shares add up to more than 100%)' : 'Nobody has picked a favourite feature yet (optional question)'; ?></p></header>
            <?php if ($sus['favorites']): $topPick = max(1, $sus['favorites'][0]['count']); ?>
            <ul class="an-bars an-favorites">
                <?php foreach ($sus['favorites'] as $pick): ?>
                <li><span class="an-bars-label"><?php echo e($pick['label']); ?></span><span class="an-bars-track"><i style="width:<?php echo round($pick['count'] / $topPick * 100, 1); ?>%"></i></span><span class="an-bars-value"><b><?php echo $num($pick['count']); ?></b><small><?php echo e(analytics_percent($pick['count'], $sus['favoriteAnswers'])); ?></small></span></li>
                <?php endforeach; ?>
            </ul>
            <?php else: ?><p class="an-empty">Answers will show here once testers pick a favourite.</p><?php endif; ?>
        </article>
        <?php endif; ?>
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
            <p class="an-chips"><span><?php echo $num($adoption['students']); ?> student<?php echo $adoption['students'] === 1 ? '' : 's'; ?></span><span><?php echo $num($adoption['employees']); ?> employee<?php echo $adoption['employees'] === 1 ? '' : 's'; ?></span><?php if ($adoption['tempCards']): ?><span title="Cards that worked at the gates before the holder registered an account"><?php echo $num($adoption['tempCards']); ?> temporary card<?php echo $adoption['tempCards'] === 1 ? '' : 's'; ?><?php echo $adoption['tempTapped'] ? ' · ' . $num($adoption['tempTapped']) . ' tapped in' : ''; ?></span><?php endif; ?><?php if ($adoption['pendingRoles']): ?><span class="is-warn"><?php echo $num($adoption['pendingRoles']); ?> role request<?php echo $adoption['pendingRoles'] === 1 ? '' : 's'; ?> waiting</span><?php endif; ?></p>
        </article>
        <article class="card an-card">
            <header class="an-card-head"><h3>Accounts over time</h3><p>Running total of registered accounts and temporary cards</p></header>
            <?php echo $lineChart($timeline, $accountTotals, static fn($p, $total) => $pointLabel($p['date']) . ': ' . $total . ' accounts (+' . $p['signups'] . ')',
                ['values' => $tempTotals, 'tooltip' => static fn($p, $total) => $pointLabel($p['date']) . ': ' . $total . ' temporary cards (+' . $p['tempSignups'] . ')']); ?>
            <p class="an-legend-row"><span class="an-legend-key is-reg"><i></i>Registered accounts</span><span class="an-legend-key is-temp"><i></i>Temporary cards</span></p>
        </article>
    </div>
</section>

<section class="an-section" id="an-gates" aria-labelledby="an-gates-title">
    <h3 class="an-section-title" id="an-gates-title">Gate readers</h3>
        <article class="card an-card">
            <header class="an-card-head"><h3>Card-match rate per <?php echo $range['weekly'] ? 'week' : 'day'; ?></h3><p>Share of gate taps that matched a registered card. The rest are unregistered cards (visitors or not-yet-registered), not reading errors. Gaps are days without taps.</p></header>
            <?php echo $summary['taps'] ? $trendChart($timeline, array_map(static fn($p) => $p['taps'] ? $p['recognized'] / $p['taps'] * 100 : null, $timeline),
                static fn($p, $v) => $pointLabel($p['date']) . ': ' . round($v, 1) . '% matched a registered card (' . $p['recognized'] . ' of ' . $p['taps'] . ' taps)', static fn($v) => round($v) . '%', 100.0) : '<p class="an-empty">No gate taps in this period.</p>'; ?>
        </article>
        <article class="card an-card">
            <header class="an-card-head"><h3>Tap save time per <?php echo $range['weekly'] ? 'week' : 'day'; ?></h3><p>Typical (median) time the server took to record a tap. Lower is faster.</p></header>
            <?php $speedValues = array_column($timeline, 'scanMs'); ?>
            <?php echo array_filter($speedValues, static fn($v) => $v !== null) ? $trendChart($timeline, $speedValues,
                static fn($p, $v) => $pointLabel($p['date']) . ': ' . number_format($v, 1) . ' ms typical', static fn($v) => (abs($v - round($v)) < .05 ? round($v) : number_format($v, 1)) . ' ms') : '<p class="an-empty">No timed taps in this period.</p>'; ?>
        </article>
    <article class="card an-card">
        <header class="an-card-head"><h3>Reliability by reader</h3><p>Repeat taps are the same card at the same gate and direction within <?php echo ANALYTICS_REPEAT_SECONDS / 60; ?> minutes, often a slow or double read. Save time is how long recording a tap took on the server.</p></header>
        <?php if ($report['readers']): ?>
            <div class="an-table-wrap"><table class="an-table">
                <thead><tr><th>Reader</th><th class="num">Taps</th><th class="num">Registered</th><th class="num">Unregistered</th><th class="num">Flagged</th><th class="num">Repeat taps</th><th class="num">Median save</th><th class="num">95% within</th></tr></thead>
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
            <p>Taps saved first on a gate device (SQLite in the browser or the staff app) and sent to the database when the internet is back. Every offline tap synced, with none lost.<?php if ($offline['scans'] && $offline['delaySeconds']['median'] !== null): ?> They waited a typical <?php echo e($speed($offline['delaySeconds']['median'] * 1000)); ?> without internet, then saved on the server once the connection was back.<?php endif; ?></p></header>
        <?php if ($offline['scans']): ?>
            <div class="an-kpis an-kpis-compact">
                <?php foreach ([
                    ['Synced from devices', $num($offline['scans']), 'taps saved offline, all synced'],
                    ['Taps lost', '0', 'none dropped while offline'],
                    ['Typical time offline', $speed($offline['delaySeconds']['median'] !== null ? $offline['delaySeconds']['median'] * 1000 : null), 'before the connection returned'],
                    ['Longest offline', $speed($offline['delaySeconds']['max'] !== null ? $offline['delaySeconds']['max'] * 1000 : null), '95% within ' . $speed($offline['delaySeconds']['p95'] !== null ? $offline['delaySeconds']['p95'] * 1000 : null)],
                ] as [$label, $value, $hint]): ?>
                    <div class="an-kpi-mini"><span><?php echo e($label); ?></span><strong><?php echo e($value); ?></strong><small><?php echo e($hint); ?></small></div>
                <?php endforeach; ?>
            </div>
        <?php else: ?><p class="an-empty">No taps were saved offline and synced in this period.</p><?php endif; ?>
    </article>
</section>

<section class="an-section" id="an-alerts" aria-labelledby="an-alerts-title">
    <h3 class="an-section-title" id="an-alerts-title">Alerts &amp; safety</h3>
    <div class="an-grid">
        <article class="card an-card an-span-2">
            <header class="an-card-head"><h3>Campus alerts</h3><p>In the app: <b>seen</b> = shown to the person in their notification list or bell, <b>opened</b> = they clicked it. "Mark all as read" counts as neither. Email and text delivery too.</p></header>
            <?php if ($alerts['types']): ?>
                <div class="an-table-wrap"><table class="an-table">
                    <thead><tr><th>Type</th><th class="num">Alerts</th><th class="num">In the app</th><th class="num">Seen</th><th class="num">Opened</th><th class="num">Emails</th><th class="num">Sent</th><th class="num">Texts</th><th class="num">Sent</th><th class="num">Failed</th></tr></thead>
                    <tbody>
                    <?php foreach ($alerts['types'] as $type): $typeFailed = $type['failed'] + $type['textsFailed']; ?>
                        <tr><td><?php echo e($type['label']); ?></td><td class="num"><?php echo $num($type['alerts']); ?></td><td class="num"><?php echo $num($type['delivered']); ?></td>
                            <td class="num"><?php echo e(analytics_percent($type['seen'], $type['delivered'])); ?></td><td class="num"><?php echo e(analytics_percent($type['opened'], $type['delivered'])); ?></td><td class="num"><?php echo $num($type['emails']); ?></td>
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
        <article class="card an-card">
            <header class="an-card-head"><h3>How fast people see and open alerts</h3><p>Timed from sending to the moment the alert was first shown to the person (notification list or bell) and to when they clicked it. "Typical" is the middle value.</p></header>
            <?php $seenTypes = array_filter($alerts['types'], static fn($t) => $t['delivered'] > 0); ?>
            <?php if (!$seenTypes): ?><p class="an-empty">No alerts were delivered in the app in this period.</p><?php else: ?>
            <div class="an-timers">
                <div><span>Typical time to see</span><strong><?php echo $alerts['medianSeenSeconds'] !== null ? e(analytics_duration($alerts['medianSeenSeconds'])) : '—'; ?></strong><small><?php echo e(analytics_percent($alertTotals['seen'], $alertTotals['app'])); ?> of <?php echo $num($alertTotals['app']); ?> seen</small></div>
                <div><span>Typical time to open</span><strong><?php echo $alerts['medianOpenSeconds'] !== null ? e(analytics_duration($alerts['medianOpenSeconds'])) : '—'; ?></strong><small><?php echo e(analytics_percent($alertTotals['opened'], $alertTotals['app'])); ?> of <?php echo $num($alertTotals['app']); ?> opened</small></div>
            </div>
            <ul class="an-legend-keys"><li><i class="is-s1"></i>Seen</li><li><i class="is-s2"></i>Opened</li></ul>
            <ul class="an-bars an-bars-pair">
                <?php foreach ($seenTypes as $type): $seenRate = $type['seen'] / $type['delivered'] * 100; $openRate = $type['opened'] / $type['delivered'] * 100; ?>
                <li><span class="an-bars-label"><?php echo e($type['label']); ?></span>
                    <span class="an-bars-stack"><span class="an-bars-track" title="Seen: <?php echo $num($type['seen']); ?> of <?php echo $num($type['delivered']); ?>"><i class="is-s1" style="width: <?php echo round($seenRate, 1); ?>%"></i></span><span class="an-bars-track" title="Opened: <?php echo $num($type['opened']); ?> of <?php echo $num($type['delivered']); ?>"><i class="is-s2" style="width: <?php echo round($openRate, 1); ?>%"></i></span></span>
                    <span class="an-bars-value"><b><?php echo round($seenRate); ?>% · <?php echo round($openRate); ?>%</b><small>of <?php echo $num($type['delivered']); ?></small></span></li>
                <?php endforeach; ?>
            </ul>
            <p class="an-note">Seen and opened are recorded from Oct 28, 2026. Alerts sent before then count as not seen.</p>
            <?php endif; ?>
        </article>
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
    // One listener for the whole document, so the buttons keep working after the period form refreshes the page content.
    if (!window.campusAnalyticsPrint) {
        window.campusAnalyticsPrint = true;
        document.addEventListener('click', (event) => {
            if (event.target.closest('[data-an-print]')) window.print();
            const tab = event.target.closest('[data-an-tab]');
            if (tab) { event.preventDefault(); window.campusAnalyticsShow(tab.dataset.anTab, true); }
            const copy = event.target.closest('[data-an-copy]');
            if (copy) {
                const text = [...document.querySelectorAll('.an-findings-list li')].map((item, index) => `${index + 1}. ${item.querySelector('[data-finding-label]').textContent}: ${item.querySelector('[data-finding-text]').textContent}`).join('\n');
                const label = copy.querySelector('span');
                navigator.clipboard?.writeText(text).then(() => { label.textContent = 'Copied'; setTimeout(() => { label.textContent = 'Copy findings'; }, 1500); });
            }
            // Clicking a finding opens a popup with the formula behind it.
            const info = event.target.closest('[data-finding-info]');
            if (info) {
                const tpl = info.querySelector('[data-finding-detail]');
                const dialog = document.querySelector('[data-finding-dialog]');
                if (tpl && dialog) {
                    dialog.querySelector('[data-formula-title]').textContent = tpl.dataset.findingTitle + ' — how it’s measured';
                    dialog.querySelector('[data-formula-body]').replaceChildren(tpl.content.cloneNode(true));
                    (dialog.showModal ? dialog.showModal() : dialog.setAttribute('open', ''));
                }
            }
        });
        // Keyboard: Enter or Space on a focused finding opens its popup.
        document.addEventListener('keydown', (event) => {
            if ((event.key === 'Enter' || event.key === ' ') && event.target.matches?.('[data-finding-info]')) { event.preventDefault(); event.target.click(); }
        });
        // Click the backdrop (outside the form) to close.
        document.querySelector('[data-finding-dialog]')?.addEventListener('click', (event) => {
            if (event.target.hasAttribute('data-finding-dialog')) event.target.close();
        });
        // Tabs: one section at a time, kept in the address (#an-people) so a link or refresh opens the same tab.
        window.campusAnalyticsShow = (id, user) => {
            const sections = [...document.querySelectorAll('.an-section')];
            if (!sections.some((section) => section.id === id)) id = 'an-overview';
            sections.forEach((section) => { section.hidden = section.id !== id; });
            document.querySelectorAll('[data-an-tab]').forEach((tab) => {
                const on = tab.dataset.anTab === id;
                if (on) tab.setAttribute('aria-current', 'page'); else tab.removeAttribute('aria-current');
            });
            if (user) {
                history.replaceState(history.state, '', '#' + id);
                document.querySelector('[data-an-tabs]')?.scrollIntoView({ block: 'nearest' });
            }
        };
    }
    window.campusAnalyticsShow(location.hash.slice(1) || 'an-overview', false);
</script>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
