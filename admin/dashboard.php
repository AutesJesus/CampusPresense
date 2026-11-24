<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/campus_alerts.php';
require_once __DIR__ . '/../includes/dashboard_analytics.php';
require_admin();
require_permission('dashboard.view');

// ---------- date range: presets (today / 7 / 30 days) or a custom range of up to 31 days ----------
$today = new DateTimeImmutable('today');
$parseDate = static function ($value): ?DateTimeImmutable {
    if (!is_string($value)) return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d') !== $value) return null;
    return $date;
};
$presets = ['today' => [0, 'Today'], '7d' => [6, '7 days'], '30d' => [29, '30 days']];
$rangeInput = (string) ($_GET['range'] ?? '');
$rangeWarning = false;
if (isset($presets[$rangeInput])) {
    $rangeKey = $rangeInput;
    $startDate = $today->modify('-' . $presets[$rangeKey][0] . ' days');
    $endDate = $today;
} else {
    $startDate = $parseDate($_GET['start_date'] ?? null) ?? $today->modify('-6 days');
    $endDate = $parseDate($_GET['end_date'] ?? null) ?? $today;
    if ($startDate > $endDate || $startDate->diff($endDate)->days > 30) {
        $rangeWarning = true;
        $startDate = $today->modify('-6 days');
        $endDate = $today;
    }
    $rangeKey = $endDate == $today ? (array_search((int) $startDate->diff($endDate)->days, array_map(static fn($p) => $p[0], $presets), true) ?: 'custom') : 'custom';
}
$startDateValue = $startDate->format('Y-m-d');
$endDateValue = $endDate->format('Y-m-d');
$periodStartAt = $startDateValue . ' 00:00:00';
$periodEndAt = $endDate->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
$periodDays = $startDate->diff($endDate)->days + 1;
$periodLabel = $periodDays === 1 ? $startDate->format('l, M j') : $startDate->format('M j') . ' – ' . $endDate->format('M j, Y');
// The period just before, of the same length, for "vs previous" comparisons.
$previousStartAt = $startDate->modify('-' . $periodDays . ' days')->format('Y-m-d') . ' 00:00:00';

// ---------- headline numbers ----------
$userCount = (int) $conn->query('SELECT COUNT(*) AS total FROM users WHERE deleted_at IS NULL')->fetch_assoc()['total'];
$rfidCount = (int) $conn->query("SELECT COUNT(*) AS total FROM users WHERE deleted_at IS NULL AND is_banned = 0 AND rfid_number IS NOT NULL AND rfid_number <> ''")->fetch_assoc()['total'];
$presence = campus_presence_counts($conn);
$insideCampusCount = $presence['inside'];
// Who is on campus now, by sex and (campus safety staff only) assistance needs: counts, never names.
$seeNeeds = accessibility_staff_can_see();
$mixNow = accessibility_mix($conn, alert_on_campus_sql('u'), $seeNeeds);
$periodStats = static function (string $from, string $to) use ($conn): array {
    $query = $conn->prepare("SELECT COUNT(*) AS scans, COALESCE(SUM(result = 'recognized'), 0) AS recognized, COALESCE(SUM(result IN ('unrecognized', 'flagged')), 0) AS unrecognized,
        COALESCE(SUM(result = 'flagged'), 0) AS flagged, COUNT(DISTINCT user_id) AS unique_users FROM rfid_scans WHERE source = 'card' AND scanned_at >= ? AND scanned_at < ?");
    $query->bind_param('ss', $from, $to);
    $query->execute();
    $row = array_map('intval', $query->get_result()->fetch_assoc());
    $query->close();
    return $row;
};
$scanMetrics = $periodStats($periodStartAt, $periodEndAt);
$previousMetrics = $periodStats($previousStartAt, $periodStartAt);
$openReports = (int) $conn->query("SELECT COUNT(*) AS total FROM security_reports WHERE status = 'open'")->fetch_assoc()['total'];
$pendingRoles = (int) $conn->query("SELECT COUNT(*) AS total FROM users WHERE deleted_at IS NULL AND role_request_status = 'pending'")->fetch_assoc()['total'];
$flaggedToday = (int) $conn->query("SELECT COUNT(*) AS total FROM rfid_scans WHERE result = 'flagged' AND scanned_at >= CURDATE()")->fetch_assoc()['total'];
$withoutCard = (int) $conn->query("SELECT COUNT(*) AS total FROM users WHERE deleted_at IS NULL AND is_banned = 0 AND rfid_supported = 1 AND (rfid_number IS NULL OR rfid_number = '')")->fetch_assoc()['total'];
$emergency = safety_emergency($conn);
$adminProfile = $conn->query('SELECT first_name FROM admins WHERE id = ' . (int) current_admin()['id'])->fetch_assoc();

/** "+12% vs previous 7 days" style comparison, or null when there is nothing to compare. */
$delta = static function (int $now, int $before): ?array {
    if ($before === 0) return $now === 0 ? null : ['up', 'New'];
    $change = (int) round(($now - $before) / $before * 100);
    if ($change >= 200) return ['up', round($now / $before) . '× more'];
    return $change === 0 ? ['flat', 'Same'] : [$change > 0 ? 'up' : 'down', ($change > 0 ? '+' : '') . $change . '%'];
};

// ---------- entries vs exits by day ----------
$trendQuery = $conn->prepare("SELECT DATE(scanned_at) AS scan_day, SUM(direction = 'entry') AS entries, SUM(direction = 'exit') AS exits FROM rfid_scans WHERE source = 'card' AND result = 'recognized' AND direction IN ('entry', 'exit') AND scanned_at >= ? AND scanned_at < ? GROUP BY DATE(scanned_at) ORDER BY scan_day");
$trendQuery->bind_param('ss', $periodStartAt, $periodEndAt);
$trendQuery->execute();
$trendResult = $trendQuery->get_result();
$dailyScans = [];
while ($day = $trendResult->fetch_assoc()) $dailyScans[$day['scan_day']] = ['entry' => (int) $day['entries'], 'exit' => (int) $day['exits']];
$trendQuery->close();
$chartDays = [];
$chartMax = 0;
for ($date = $startDate; $date <= $endDate; $date = $date->modify('+1 day')) {
    $key = $date->format('Y-m-d');
    $entries = $dailyScans[$key]['entry'] ?? 0;
    $exits = $dailyScans[$key]['exit'] ?? 0;
    $chartDays[] = ['label' => $periodDays > 7 ? $date->format('j') : $date->format('D'), 'date' => $date->format('D, M j'), 'entry' => $entries, 'exit' => $exits];
    $chartMax = max($chartMax, $entries, $exits);
}

// ---------- traffic patterns ----------
$departmentQuery = $conn->prepare("SELECT COALESCE(NULLIF(u.department_course, ''), NULLIF(tp.course, ''), 'Unspecified') AS department, COUNT(*) AS total FROM rfid_scans s LEFT JOIN users u ON u.id = s.user_id LEFT JOIN temporary_rfid_profiles tp ON tp.id = s.temporary_profile_id WHERE s.source = 'card' AND s.result = 'recognized' AND s.direction IN ('entry', 'exit') AND (s.user_id IS NOT NULL OR s.temporary_profile_id IS NOT NULL) AND s.scanned_at >= ? AND s.scanned_at < ? GROUP BY department ORDER BY total DESC, department LIMIT 6");
$departmentQuery->bind_param('ss', $periodStartAt, $periodEndAt);
$departmentQuery->execute();
$departmentScans = array_map(static fn($row) => ['label' => $row['department'], 'total' => (int) $row['total']], $departmentQuery->get_result()->fetch_all(MYSQLI_ASSOC));
$departmentQuery->close();
$maxDepartmentScans = $departmentScans ? max(1, ...array_column($departmentScans, 'total')) : 1;

$patternQuery = $conn->prepare("SELECT DAYOFWEEK(scanned_at) - 1 AS weekday_index, HOUR(scanned_at) AS scan_hour, COUNT(*) AS total FROM rfid_scans WHERE source = 'card' AND result = 'recognized' AND direction IN ('entry', 'exit') AND scanned_at >= ? AND scanned_at < ? GROUP BY weekday_index, scan_hour");
$patternQuery->bind_param('ss', $periodStartAt, $periodEndAt);
$patternQuery->execute();
$patternResult = $patternQuery->get_result();
$weekdayTotals = array_fill(0, 7, 0);
$hourTotals = array_fill(0, 24, 0);
while ($row = $patternResult->fetch_assoc()) {
    $weekdayTotals[(int) $row['weekday_index']] += (int) $row['total'];
    $hourTotals[(int) $row['scan_hour']] += (int) $row['total'];
}
$patternQuery->close();
$weekdays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
$maxWeekdayScans = max(1, ...$weekdayTotals);
$maxHourScans = max(1, ...$hourTotals);
$busiestHour = array_sum($hourTotals) ? array_search(max($hourTotals), $hourTotals, true) : null;

// ---------- feeds and behaviour ----------
$feed = dashboard_feed($conn, 6);
$occupancy = dashboard_occupancy_today($conn);
$insights = dashboard_insights($conn, $periodStartAt, $periodEndAt);
$gates = dashboard_gates($conn, $periodStartAt, $periodEndAt);
$maxGate = $gates ? max(array_column($gates, 'total')) : 1;
// New accounts and temporary users together, newest first.
$newUsers = $conn->query("
    SELECT id, username, first_name, last_name, department_course, account_role, profile_picture, created_at, 'account' AS kind
    FROM users WHERE deleted_at IS NULL
    UNION ALL
    SELECT t.id, t.full_name AS username, t.full_name AS first_name, '' AS last_name, t.course AS department_course,
        'temporary user' AS account_role, t.profile_picture, t.created_at, 'temporary' AS kind
    FROM temporary_rfid_profiles t WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)
    ORDER BY created_at DESC LIMIT 5")->fetch_all(MYSQLI_ASSOC);
$temporaryCount = (int) $conn->query('SELECT COUNT(*) AS total FROM temporary_rfid_profiles t WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)')->fetch_assoc()['total'];

$activeNav = 'home';
$pageTitle = 'Admin Dashboard | Campus Presence';
$pageHeading = 'Dashboard';
require __DIR__ . '/../includes/admin_layout_start.php';
$hourNow = (int) date('G');
$greeting = $hourNow < 12 ? 'Good morning' : ($hourNow < 17 ? 'Good afternoon' : 'Good evening');
$icon = static fn(string $path): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $path . '</svg>';
// Hourly bar chart with a y-axis on round numbers. $bars: [hour => value|null], null = later today.
$hourChart = static function (array $bars, string $tone, string $label, string $unit, ?int $peakHour, ?int $nowHour = null): string {
    $values = array_filter($bars, static fn($v) => $v !== null);
    $max = $values ? (int) max($values) : 0;
    $raw = max(1, $max / 4);
    $magnitude = 10 ** floor(log10($raw));
    $fraction = $raw / $magnitude;
    $step = (int) max(1, ($fraction <= 1 ? 1 : ($fraction <= 2 ? 2 : ($fraction <= 5 ? 5 : 10))) * $magnitude);
    $top = $step * max(2, (int) ceil($max / $step));
    $html = '<div class="dchart dchart-' . $tone . '" role="img" aria-label="' . e($label) . '"><div class="dchart-y" aria-hidden="true">';
    for ($tick = $top; $tick >= 0; $tick -= $step) {
        $html .= '<span style="bottom:' . round($tick / $top * 100, 2) . '%">' . number_format($tick) . '</span>';
    }
    $html .= '</div><div class="dchart-plot"><div class="dchart-grid" aria-hidden="true">';
    for ($tick = $top; $tick >= 0; $tick -= $step) {
        $html .= '<i style="bottom:' . round($tick / $top * 100, 2) . '%"></i>';
    }
    $html .= '</div><div class="dchart-bars" style="--cols:' . count($bars) . '">';
    foreach ($bars as $hour => $value) {
        $classes = 'dchart-col' . ($value === null ? ' is-future' : '') . ($value && $hour === $peakHour ? ' is-peak' : '') . ($hour === $nowHour ? ' is-now' : '');
        $title = date('g A', mktime($hour, 0)) . ($value === null ? ' · later today' : ' · ' . number_format($value) . ' ' . $unit);
        $html .= '<span class="' . $classes . '" title="' . e($title) . '">';
        if ($value) {
            $html .= '<i style="height:' . round($value / $top * 100, 2) . '%">' . ($hour === $peakHour ? '<b>' . number_format($value) . '</b>' : '') . '</i>';
        }
        $html .= '<small>' . ($hour % 3 === 0 ? e(date('ga', mktime($hour, 0))) : '') . '</small></span>';
    }
    return $html . '</div></div></div>';
};
$icons = [
    'people' => '<path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2m6-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm12 10v-2a4 4 0 0 0-3-3.9m-1-12a4 4 0 0 1 0 7.8"/>',
    'scan' => '<path d="M4 7V4h3M17 4h3v3M20 17v3h-3M7 20H4v-3M7 12h10"/>',
    'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    'alert' => '<path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/>',
    'shield' => '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="M12 8v4m0 3v.01"/>',
    'role' => '<path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="m17 11 2 2 4-4"/>',
    'card' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h4"/>',
    'flag' => '<path d="M5 21V4h11l-1.5 4L16 12H5"/>',
    'siren' => '<path d="M7 18v-6a5 5 0 0 1 10 0v6M5 21h14M12 3V1m7.8 3.2 1.4-1.4M4.2 4.2 2.8 2.8"/>',
    'chevron' => '<path d="m9 6 6 6-6 6"/>',
];
$kpis = [
    ['scans', 'Scans', $icons['scan'], $scanMetrics['scans'], $delta($scanMetrics['scans'], $previousMetrics['scans']), 'tone-info', null],
    ['unique', 'People scanned', $icons['user'], $scanMetrics['unique_users'], $delta($scanMetrics['unique_users'], $previousMetrics['unique_users']), 'tone-info', null],
    ['unrecognized', 'Unrecognized', $icons['alert'], $scanMetrics['unrecognized'], $delta($scanMetrics['unrecognized'], $previousMetrics['unrecognized']), $scanMetrics['unrecognized'] ? 'tone-danger' : 'tone-ok', 'scan_history.php?type=unrecognized'],
];
$attention = [
    ['Open reports', $openReports, 'security.php', $icons['shield'], 'tone-danger', 'reports'],
    ['Role requests waiting', $pendingRoles, 'role_requests.php', $icons['role'], 'tone-warn', null],
    ['Flagged scans today', $flaggedToday, 'scan_history.php?type=flagged', $icons['flag'], 'tone-danger', null],
    ['People without a card number', $withoutCard, 'users.php?status=no_rfid', $icons['card'], 'tone-info', null],
];
$attentionTotal = $openReports + $pendingRoles + $flaggedToday;
$chartTotalEntries = array_sum(array_column($chartDays, 'entry'));
$chartTotalExits = array_sum(array_column($chartDays, 'exit'));
?>
<div class="dashboard-head admin-dash-head" data-live-dashboard data-start-date="<?php echo e($startDateValue); ?>" data-end-date="<?php echo e($endDateValue); ?>">
    <div>
        <h2><?php echo e($greeting . (!empty($adminProfile['first_name']) ? ', ' . $adminProfile['first_name'] : '')); ?></h2>
        <p class="page-subtitle"><span class="live-dot" aria-hidden="true"></span><?php echo e($periodLabel); ?> · <span data-live-updated>Updated <?php echo e(date('g:i A')); ?></span></p>
    </div>
    <div class="dashboard-head-actions">
        <nav class="dash-range" aria-label="Date range">
            <?php foreach ($presets as $key => [, $label]): ?><a href="dashboard.php?range=<?php echo $key; ?>" class="<?php echo $rangeKey === $key ? 'is-active' : ''; ?>"<?php echo $rangeKey === $key ? ' aria-current="page"' : ''; ?>><?php echo e($label); ?></a><?php endforeach; ?>
            <details class="dash-range-custom<?php echo $rangeKey === 'custom' ? ' is-active' : ''; ?>">
                <summary><?php echo $rangeKey === 'custom' ? e($startDate->format('M j') . '–' . $endDate->format('M j')) : 'Custom'; ?></summary>
                <form method="get" action="dashboard.php" class="dash-range-form">
                    <label>From<input type="date" name="start_date" value="<?php echo e($startDateValue); ?>" max="<?php echo e($today->format('Y-m-d')); ?>" required></label>
                    <label>To<input type="date" name="end_date" value="<?php echo e($endDateValue); ?>" max="<?php echo e($today->format('Y-m-d')); ?>" required></label>
                    <small>Up to 31 days.</small>
                    <button type="submit" class="btn-sm">Apply</button>
                </form>
            </details>
        </nav>
        <?php if (admin_can('users.manage')): ?><button type="button" class="btn btn-outline" data-temporary-add title="RFID only: a card that works at the gate before its owner registers"><svg class="nav-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>Add temporary user</button><?php endif; ?>
        <a class="btn btn-primary" href="scanner.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-scan"/></svg>Open scanner</a>
    </div>
</div>
<?php if ($rangeWarning): ?><div class="alert alert-error dashboard-range-alert">Choose a valid date range of 31 days or less. Showing the last seven days instead.</div><?php endif; ?>

<section class="dash-kpis" aria-label="Key numbers">
    <a class="dash-kpi dash-kpi-hero" href="scan_history.php">
        <span class="dash-kpi-icon"><?php echo $icon($icons['people']); ?></span>
        <span class="dash-kpi-hero-main">
            <span class="dash-kpi-label"><span class="live-dot" aria-hidden="true"></span>On campus now</span>
            <strong data-live-metric="inside"><?php echo $insideCampusCount; ?></strong>
            <small>Scanned in and not out yet</small>
        </span>
        <span class="dash-kpi-off dash-kpi-in" aria-label="On campus now, by role">
            <span><b data-live-metric="students_inside"><?php echo number_format($presence['studentsInside']); ?></b><small>Students inside</small></span>
            <span><b data-live-metric="staff_inside"><?php echo number_format($presence['staffInside']); ?></b><small>Staff inside</small></span>
        </span>
        <span class="dash-kpi-off" aria-label="Off campus now">
            <span><b data-live-metric="students_outside"><?php echo number_format($presence['studentsOutside']); ?></b><small>Students outside</small></span>
            <span><b data-live-metric="staff_outside"><?php echo number_format($presence['staffOutside']); ?></b><small>Staff outside</small></span>
        </span>
    </a>
    <?php foreach ($kpis as [$metric, $label, $path, $value, $change, $tone, $href]): ?>
    <<?php echo $href ? 'a href="' . e($href) . '"' : 'div'; ?> class="dash-kpi <?php echo $tone; ?>">
        <span class="dash-kpi-icon"><?php echo $icon($path); ?></span>
        <span class="dash-kpi-label"><?php echo e($label); ?></span>
        <strong data-live-metric="<?php echo e($metric); ?>"><?php echo $value; ?></strong>
        <small><?php if ($change): ?><b class="dash-delta is-<?php echo $change[0]; ?><?php echo $metric === 'unrecognized' ? ' is-inverse' : ''; ?>"><?php echo e($change[1]); ?></b> vs previous <?php echo $periodDays === 1 ? 'day' : $periodDays . ' days'; ?><?php else: ?>No change<?php endif; ?></small>
    </<?php echo $href ? 'a' : 'div'; ?>>
    <?php endforeach; ?>
</section>

<section class="dash-insights" aria-label="How people use campus">
    <div class="dash-insight" title="Average time between someone's entry and exit on the same day">
        <span>Average stay</span><strong><?php echo $insights['avgStayMinutes'] === null ? '—' : e(dashboard_minutes($insights['avgStayMinutes'])); ?></strong>
        <small>per visit · <?php echo number_format($insights['visits']); ?> visits</small>
    </div>
    <div class="dash-insight" title="Share of active accounts that entered campus at least once in this range">
        <span>Turnout</span><strong><?php echo (int) $insights['turnout']; ?>%</strong>
        <small><?php echo number_format($insights['visitors']); ?> of <?php echo number_format($insights['activeUsers']); ?> people came in</small>
        <span class="dash-progress"><i style="width:<?php echo min(100, (int) $insights['turnout']); ?>%"></i></span>
    </div>
    <a class="dash-insight<?php echo $insights['missingExit'] ? ' is-warn' : ''; ?>" href="scan_history.php" title="Visits (not counting today) with an entry scan but no exit scan">
        <span>Missing exit scans</span><strong><?php echo number_format($insights['missingExit']); ?></strong>
        <small><?php echo $insights['missingExit'] ? (int) $insights['missingExitShare'] . '% of visits · people leaving without tapping out' : 'Everyone tapped out'; ?></small>
    </a>
    <div class="dash-insight<?php echo $insights['repeatTaps'] > max(5, $insights['totalTaps'] * 0.05) ? ' is-warn' : ''; ?>" title="Same card tapped again within 2 minutes at the same gate">
        <span>Repeat taps</span><strong><?php echo number_format($insights['repeatTaps']); ?></strong>
        <small><?php echo $insights['repeatTaps'] ? 'Taps repeated within 2 min · check slow readers' : 'Readers respond on the first tap'; ?></small>
    </div>
</section>

<div class="dash-grid dash-grid-main">
    <section class="card dash-card" aria-labelledby="trend-title">
        <header class="dash-card-head">
            <div><h3 id="trend-title">Entries and exits</h3><p>Recognized gate scans per day</p></div>
            <div class="dash-legend"><span><i class="is-entry"></i>Entries <b data-live-metric="entries"><?php echo $chartTotalEntries; ?></b></span><span><i class="is-exit"></i>Exits <b data-live-metric="exits"><?php echo $chartTotalExits; ?></b></span></div>
        </header>
        <?php
            $plotMax = max(4, (int) ceil(max(1, $chartMax) / 4) * 4);
            $count = count($chartDays);
            $xFor = static fn(int $i): float => $count === 1 ? 380.0 : 44 + $i * (676 / ($count - 1));
            $yFor = static fn(int $v): float => 216 - ($v / $plotMax) * 196;
            $line = static fn(string $kind): string => implode(' ', array_map(static fn($d, $i) => number_format($xFor($i), 1, '.', '') . ',' . number_format($yFor($d[$kind]), 1, '.', ''), $chartDays, array_keys($chartDays)));
            $area = static fn(string $kind): string => number_format($xFor(0), 1, '.', '') . ',216 ' . $line($kind) . ' ' . number_format($xFor($count - 1), 1, '.', '') . ',216';
        ?>
        <div class="dash-chart">
            <svg viewBox="0 0 760 250" role="img" aria-label="Entries and exits per day from <?php echo e($periodLabel); ?>">
                <defs>
                    <linearGradient id="dash-entry-fill" x1="0" x2="0" y1="0" y2="1"><stop offset="0" class="dash-stop-entry" stop-opacity=".24"/><stop offset="1" class="dash-stop-entry" stop-opacity="0"/></linearGradient>
                </defs>
                <?php for ($tick = 0; $tick <= 4; $tick++): $yTick = 216 - $tick * 49; ?>
                    <line x1="44" y1="<?php echo $yTick; ?>" x2="720" y2="<?php echo $yTick; ?>" class="dash-grid-line"/>
                    <text x="32" y="<?php echo $yTick + 4; ?>" text-anchor="end" class="dash-axis"><?php echo (int) round($plotMax * $tick / 4); ?></text>
                <?php endfor; ?>
                <polygon points="<?php echo e($area('entry')); ?>" class="dash-area dash-area-entry" fill="url(#dash-entry-fill)"/>
                <polygon points="<?php echo e($area('exit')); ?>" class="dash-area dash-area-exit" fill="url(#dash-exit-fill)"/>
                <polyline points="<?php echo e($line('entry')); ?>" class="dash-line dash-line-entry"/>
                <polyline points="<?php echo e($line('exit')); ?>" class="dash-line dash-line-exit"/>
                <?php foreach ($chartDays as $i => $day): $x = number_format($xFor($i), 1, '.', ''); ?>
                    <g class="dash-point-group">
                        <rect x="<?php echo $xFor($i) - ($count > 1 ? 338 / ($count - 1) : 40); ?>" y="10" width="<?php echo $count > 1 ? 676 / ($count - 1) : 80; ?>" height="210" class="dash-hit"/>
                        <circle cx="<?php echo $x; ?>" cy="<?php echo number_format($yFor($day['entry']), 1, '.', ''); ?>" r="4" class="dash-point dash-point-entry"/>
                        <circle cx="<?php echo $x; ?>" cy="<?php echo number_format($yFor($day['exit']), 1, '.', ''); ?>" r="4" class="dash-point dash-point-exit"/>
                        <title><?php echo e($day['date'] . ': ' . $day['entry'] . ' entries, ' . $day['exit'] . ' exits'); ?></title>
                    </g>
                    <?php if ($count <= 10 || $i % ($count > 20 ? 5 : 3) === 0 || $i === $count - 1): ?><text x="<?php echo $x; ?>" y="242" text-anchor="middle" class="dash-axis"><?php echo e($day['label']); ?></text><?php endif; ?>
                <?php endforeach; ?>
            </svg>
        </div>
    </section>

    <section class="card dash-card" aria-labelledby="attention-title">
        <header class="dash-card-head"><div><h3 id="attention-title">Needs attention</h3><p><?php echo $attentionTotal ? $attentionTotal . ' item' . ($attentionTotal === 1 ? '' : 's') . ' to review' : 'All clear right now'; ?></p></div></header>
        <?php if ($emergency['active']): ?>
            <a class="dash-attention-item is-emergency" href="map_manager.php?tab=safety"><span class="dash-attention-icon"><?php echo $icon($icons['siren']); ?></span><span><strong>Emergency mode is on</strong><small><?php echo e($emergency['message']); ?></small></span><?php echo $icon($icons['chevron']); ?></a>
        <?php endif; ?>
        <ul class="dash-attention">
            <?php foreach ($attention as [$label, $value, $href, $path, $tone, $liveMetric]): ?>
            <li><a class="dash-attention-item <?php echo $value ? $tone : 'is-clear'; ?>" href="<?php echo e($href); ?>">
                <span class="dash-attention-icon"><?php echo $icon($path); ?></span>
                <span><strong><?php echo e($label); ?></strong></span>
                <b class="dash-attention-count"<?php echo $liveMetric ? ' data-live-metric="' . $liveMetric . '"' : ''; ?>><?php echo $value; ?></b>
                <?php echo $icon($icons['chevron']); ?>
            </a></li>
            <?php endforeach; ?>
        </ul>
        <div class="dash-enrollment">
            <div><span>RFID enrollment</span><strong><?php echo $userCount ? (int) round($rfidCount / $userCount * 100) : 0; ?>%</strong></div>
            <span class="dash-progress"><i style="width:<?php echo $userCount ? (int) round($rfidCount / $userCount * 100) : 0; ?>%"></i></span>
            <small><?php echo number_format($rfidCount); ?> of <?php echo number_format($userCount); ?> people have a card linked</small>
        </div>
    </section>
</div>

<div class="dash-grid dash-grid-feed">
    <section class="card dash-card" aria-labelledby="live-title">
        <header class="dash-card-head"><div><h3 id="live-title"><span class="live-dot" aria-hidden="true"></span>Live activity</h3><p>The latest card scans at every gate</p></div><a class="btn btn-outline btn-sm" href="scan_history.php">View all</a></header>
        <ul class="dash-feed" data-live-recent-scans>
            <?php if (!$feed): ?><li class="dash-empty">No card scans recorded yet.</li><?php endif; ?>
            <?php foreach ($feed as $row): ?>
            <li class="dash-feed-item is-<?php echo e($row['kind']); ?>">
                <?php if ($row['picture']): ?><span class="dash-feed-avatar"><img src="<?php echo e($row['picture']); ?>" alt=""></span>
                <?php elseif ($row['kind'] === 'flagged' || $row['kind'] === 'unknown' || $row['initials'] === ''): ?><span class="dash-feed-avatar dash-feed-avatar-alert" aria-hidden="true"><?php echo $icon($icons['alert']); ?></span>
                <?php else: ?><span class="dash-feed-avatar" aria-hidden="true"><?php echo e($row['initials']); ?></span><?php endif; ?>
                <span class="dash-feed-copy"><strong><?php echo e($row['user_name']); ?></strong><small><?php echo e($row['reader'] . ($row['scanned_by'] ? ' · by ' . $row['scanned_by'] : '')); ?></small></span>
                <span class="dash-feed-kind"><?php echo ['entry' => 'In', 'exit' => 'Out', 'flagged' => 'Flagged', 'unknown' => 'Unknown'][$row['kind']]; ?><?php if ($row['count'] > 1): ?><b title="Tapped <?php echo (int) $row['count']; ?> times in a row">×<?php echo (int) $row['count']; ?></b><?php endif; ?></span>
                <time datetime="<?php echo e($row['scanned_iso']); ?>" title="<?php echo e($row['scanned_label']); ?>"><?php echo e($row['ago']); ?></time>
            </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="card dash-card" aria-labelledby="new-title">
        <header class="dash-card-head"><div><h3 id="new-title">New accounts</h3><p><?php echo number_format($userCount); ?> registered<?php echo $temporaryCount ? ' · ' . number_format($temporaryCount) . ' temporary' : ''; ?></p></div><a class="btn btn-outline btn-sm" href="users.php?sort=newest">Manage users</a></header>
        <?php if (!$newUsers): ?><p class="dash-empty">No users registered yet.</p><?php else: ?>
        <ul class="dash-people">
            <?php foreach ($newUsers as $person): ?>
            <li><a href="<?php echo ($person['kind'] ?? 'account') === 'temporary' ? 'users.php?status=temporary' : 'users.php?id=' . (int) $person['id']; ?>">
                <?php echo user_avatar($person, 'dash-feed-avatar'); ?>
                <span class="dash-feed-copy"><strong><?php echo e(trim($person['first_name'] . ' ' . $person['last_name']) ?: $person['username']); ?></strong><small><?php echo e(ucfirst((string) $person['account_role']) . ($person['department_course'] ? ' · ' . $person['department_course'] : '')); ?></small></span>
                <time datetime="<?php echo e(date('c', strtotime($person['created_at']))); ?>"><?php echo e(friendly_time($person['created_at'])); ?></time>
            </a></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>
</div>

<div class="dash-grid dash-grid-feed">
    <section class="card dash-card" aria-labelledby="patterns-title">
        <header class="dash-card-head">
            <div><h3 id="patterns-title">Traffic patterns</h3><p><?php echo $busiestHour !== null ? 'Busiest around ' . e(date('g A', mktime((int) $busiestHour, 0))) . ($gates ? ' · ' . e($gates[0]['gate']) . ' is the busiest gate' : '') : 'No recognized scans in this range'; ?></p></div>
            <div class="dash-tabs" role="tablist" aria-label="Traffic pattern view">
                <button type="button" role="tab" aria-selected="true" data-pattern-tab="hour">Hour</button><button type="button" role="tab" aria-selected="false" data-pattern-tab="weekday">Weekday</button><button type="button" role="tab" aria-selected="false" data-pattern-tab="gate">Gates</button><button type="button" role="tab" aria-selected="false" data-pattern-tab="department">Department</button>
            </div>
        </header>
        <div class="dash-pattern" data-pattern-panel="hour">
            <?php echo $hourChart(array_slice($hourTotals, 5, 18, true), 'accent', 'Recognized scans by hour of day', 'scans', $busiestHour !== null ? (int) $busiestHour : null); ?>
        </div>
        <div class="dash-pattern" data-pattern-panel="weekday" hidden>
            <?php foreach ([1, 2, 3, 4, 5, 6, 0] as $index): ?>
            <div class="dash-bar-row"><span><?php echo $weekdays[$index]; ?></span><span class="dash-progress"><i style="width:<?php echo (int) round($weekdayTotals[$index] / $maxWeekdayScans * 100); ?>%"></i></span><b><?php echo $weekdayTotals[$index]; ?></b></div>
            <?php endforeach; ?>
        </div>
        <div class="dash-pattern" data-pattern-panel="gate" hidden>
            <?php if (!$gates): ?><p class="dash-empty">No scans in this range.</p><?php endif; ?>
            <?php foreach ($gates as $gate): ?>
            <div class="dash-gate-row">
                <span class="dash-gate-name" title="<?php echo e($gate['gate']); ?>"><?php echo e($gate['gate']); ?></span>
                <span class="dash-gate-bar" style="width:<?php echo max(4, (int) round($gate['total'] / $maxGate * 100)); ?>%" title="<?php echo e($gate['entries'] . ' in · ' . $gate['exits'] . ' out' . ($gate['alerts'] ? ' · ' . $gate['alerts'] . ' alerts' : '')); ?>">
                    <?php if ($gate['total']): ?><i class="is-entry" style="flex:<?php echo $gate['entries']; ?>"></i><i class="is-exit" style="flex:<?php echo $gate['exits']; ?>"></i><i class="is-alert" style="flex:<?php echo $gate['alerts']; ?>"></i><?php endif; ?>
                </span>
                <b><?php echo number_format($gate['total']); ?></b>
            </div>
            <?php endforeach; ?>
            <?php if ($gates): ?><div class="dash-legend dash-gate-legend"><span><i class="is-entry"></i>In</span><span><i class="is-exit"></i>Out</span><span><i class="is-alert"></i>Unrecognized or flagged</span></div><?php endif; ?>
        </div>
        <div class="dash-pattern" data-pattern-panel="department" hidden>
            <?php if (!$departmentScans): ?><p class="dash-empty">No recognized scans in this range.</p><?php endif; ?>
            <?php foreach ($departmentScans as $department): ?>
            <div class="dash-bar-row is-wide"><span title="<?php echo e($department['label']); ?>"><?php echo e($department['label']); ?></span><span class="dash-progress"><i style="width:<?php echo (int) round($department['total'] / $maxDepartmentScans * 100); ?>%"></i></span><b><?php echo $department['total']; ?></b></div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="card dash-card" aria-labelledby="occupancy-title">
        <header class="dash-card-head"><div><h3 id="occupancy-title">On campus today</h3><p><?php echo $occupancy['peak'] ? 'Peak ' . number_format($occupancy['peak']) . ($occupancy['peak'] === 1 ? ' person' : ' people') . ' at ' . e(date('g A', mktime((int) $occupancy['peakHour'], 0))) : 'Nobody has scanned in yet today'; ?></p></div><span class="dash-chip"><span class="live-dot" aria-hidden="true"></span><b data-live-metric="inside"><?php echo $insideCampusCount; ?></b> now</span></header>
        <?php $occupancyBars = [];
        for ($hour = 6; $hour <= 22; $hour++) { $occupancyBars[$hour] = isset($occupancy['series'][$hour]) ? (int) $occupancy['series'][$hour] : null; }
        echo $hourChart($occupancyBars, 'ok', 'People on campus at the end of each hour today', 'on campus', $occupancy['peak'] ? (int) $occupancy['peakHour'] : null, (int) date('G')); ?>
        <p class="dash-footnote">People inside at the end of each hour, using the same rule as “On campus now”.</p>
    </section>

    <section class="card dash-card dash-card-wide" aria-labelledby="mix-title">
        <header class="dash-card-head"><div><h3 id="mix-title">Who is on campus now</h3><p><?php echo number_format($mixNow['total']); ?> <?php echo $mixNow['total'] === 1 ? 'person' : 'people'; ?> by sex<?php echo $seeNeeds ? ' and assistance needs' : ''; ?>, from their profiles</p></div><?php if (admin_can('occupancy.view')): ?><a class="btn btn-outline btn-sm" href="occupancy.php">Open occupancy</a><?php endif; ?></header>
        <div class="dash-mix">
            <div class="dash-mix-part">
                <h4>Sex</h4>
                <?php $mixTotal = max(1, $mixNow['total']); ?>
                <div class="dash-mix-bar" role="img" aria-label="<?php echo e(implode(', ', array_map(static fn($key) => ACCESSIBILITY_SEX_LABELS[$key] . ' ' . $mixNow['sex'][$key], array_keys($mixNow['sex'])))); ?>">
                    <?php foreach ($mixNow['sex'] as $key => $count): if (!$count) continue; ?><i class="is-<?php echo $key; ?>" style="width:<?php echo round($count / $mixTotal * 100, 2); ?>%"></i><?php endforeach; ?>
                </div>
                <ul class="dash-mix-legend">
                    <?php foreach ($mixNow['sex'] as $key => $count): ?>
                    <li><i class="is-<?php echo $key; ?>" aria-hidden="true"></i><span><?php echo e(ACCESSIBILITY_SEX_LABELS[$key]); ?></span><b><?php echo number_format($count); ?></b><small><?php echo $mixNow['total'] ? round($count / $mixNow['total'] * 100) . '%' : '—'; ?></small></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php if ($seeNeeds): ?>
            <div class="dash-mix-part">
                <h4>Needs assistance <span class="dash-chip<?php echo $mixNow['anyNeed'] ? ' is-warn' : ''; ?>"><?php echo number_format($mixNow['anyNeed']); ?></span></h4>
                <?php if (!$mixNow['anyNeed']): ?><p class="dash-empty">Nobody on campus now said they need assistance.</p><?php else: ?>
                <ul class="dash-mix-needs">
                    <?php foreach ($mixNow['needs'] as $code => $count): if (!$count) continue; ?>
                    <li><span><?php echo e(ASSISTANCE_NEEDS[$code]); ?></span><b><?php echo number_format($count); ?></b></li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
                <p class="dash-footnote">Shown to Admin, DRRM and Security only, for emergencies. <?php echo number_format($mixNow['total'] - $mixNow['needsAnswered']); ?> on campus haven't answered in their profile.</p>
            </div>
            <?php endif; ?>
        </div>
    </section>
</div>
<script>
(() => {
    document.querySelectorAll('[data-pattern-tab]').forEach((tab) => tab.addEventListener('click', () => {
        document.querySelectorAll('[data-pattern-tab]').forEach((other) => other.setAttribute('aria-selected', String(other === tab)));
        document.querySelectorAll('[data-pattern-panel]').forEach((panel) => { panel.hidden = panel.dataset.patternPanel !== tab.dataset.patternTab; });
    }));
})();
</script>
<?php $temporaryFormAction = 'users.php'; require __DIR__ . '/../includes/temporary_user_dialog.php'; ?>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
