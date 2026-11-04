<?php
require_once __DIR__ . '/../includes/init.php';
require_user();
require_user_permission('user.history');

$userId = (int) current_user()['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $scanId = filter_input(INPUT_POST, 'scan_id', FILTER_VALIDATE_INT) ?: filter_var($_POST['scan_id'] ?? null, FILTER_VALIDATE_INT);
    $note = trim($_POST['note'] ?? '');
    $back = 'history.php' . (preg_match('/^\d{4}-\d{2}$/', (string) ($_POST['month'] ?? '')) ? '?month=' . $_POST['month'] : '');
    if (!$scanId || $note === '' || strlen($note) > 2000) {
        flash('error', 'Add a note of up to 2,000 characters to submit a report.');
        redirect($back);
    }
    $check = $conn->prepare('SELECT s.rfid_number FROM rfid_scans s WHERE s.id = ? AND (s.user_id = ? OR s.rfid_number IN (SELECT rfid_number FROM security_reports WHERE user_id = ? AND report_type = \'lost_id\')) LIMIT 1');
    $check->bind_param('iii', $scanId, $userId, $userId);
    $check->execute();
    $scan = $check->get_result()->fetch_assoc();
    $check->close();
    if (!$scan) {
        flash('error', 'That scan could not be found in your history.');
        redirect($back);
    }
    $type = 'unauthorized_scan';
    $insert = $conn->prepare('INSERT INTO security_reports (user_id, scan_id, report_type, rfid_number, details) VALUES (?, ?, ?, ?, ?)');
    $insert->bind_param('iisss', $userId, $scanId, $type, $scan['rfid_number'], $note);
    $insert->execute();
    $insert->close();
    flash('ok', 'Your scan report was sent to the administrator.');
    redirect($back);
}

// ---------- which month, and which scans are shown in the log ----------
$monthInput = $_GET['month'] ?? date('Y-m');
$monthFilter = is_string($monthInput) && preg_match('/^\d{4}-\d{2}$/', $monthInput) && checkdate((int) substr($monthInput, 5, 2), 1, (int) substr($monthInput, 0, 4)) ? $monthInput : date('Y-m');
$monthStartDate = new DateTimeImmutable($monthFilter . '-01');
$monthStart = $monthStartDate->format('Y-m-d 00:00:00');
$monthEnd = $monthStartDate->modify('+1 month')->format('Y-m-d 00:00:00');
$thisMonth = date('Y-m');
$isCurrentMonth = $monthFilter === $thisMonth;
$prevMonth = $monthStartDate->modify('-1 month')->format('Y-m');
$nextMonth = $monthStartDate->modify('+1 month')->format('Y-m');

// "type" filters the log; the older "result" links (recognized/flagged/unrecognized) still work.
$typeInput = (string) ($_GET['type'] ?? '');
$legacyResult = (string) ($_GET['result'] ?? '');
$typeFilter = in_array($typeInput, ['all', 'entry', 'exit', 'flagged', 'unrecognized'], true) ? $typeInput
    : (in_array($legacyResult, ['recognized', 'flagged', 'unrecognized'], true) ? $legacyResult : 'all');
$searchInput = $_GET['q'] ?? '';
$search = is_string($searchInput) ? trim($searchInput) : '';

// ---------- every scan of the month that belongs to this person ----------
// Theirs by account, by their current card, or by a card they reported missing.
$monthQuery = $conn->prepare("
    SELECT s.id, s.rfid_number, s.result, s.direction, s.scanned_at, s.reader_location,
           (SELECT COUNT(*) FROM security_reports r WHERE r.scan_id = s.id AND r.user_id = ?) AS reported
    FROM rfid_scans s
    WHERE (s.user_id = ?
       OR s.rfid_number IN (
            SELECT u.rfid_number FROM users u WHERE u.id = ? AND u.rfid_number IS NOT NULL
            UNION
            SELECT rfid_number FROM security_reports WHERE user_id = ? AND report_type = 'lost_id' AND rfid_number IS NOT NULL
       ))
       AND s.scanned_at >= ? AND s.scanned_at < ?
    ORDER BY s.scanned_at, s.id");
$monthQuery->bind_param('iiiiss', $userId, $userId, $userId, $userId, $monthStart, $monthEnd);
$monthQuery->execute();
$monthScans = $monthQuery->get_result()->fetch_all(MYSQLI_ASSOC);
$monthQuery->close();

$kindOf = static function (array $scan): string {
    if ($scan['result'] === 'recognized') return ($scan['direction'] ?? 'entry') === 'exit' ? 'exit' : 'entry';
    return $scan['result'] === 'flagged' ? 'flagged' : 'unrecognized';
};
$kindLabels = ['entry' => 'In', 'exit' => 'Out', 'flagged' => 'Flagged', 'unrecognized' => 'Unrecognized'];
$kindTitles = ['entry' => 'Checked in', 'exit' => 'Checked out', 'flagged' => 'Flagged scan (card reported missing)', 'unrecognized' => 'Unrecognized card'];
$maskCard = static fn(?string $rfid): string => $rfid === null || $rfid === '' ? '—' : (strlen($rfid) <= 4 ? $rfid : '•••• ' . substr($rfid, -4));
$formatMinutes = static function (int $minutes): string {
    if ($minutes <= 0) return '0m';
    $hours = intdiv($minutes, 60);
    return $hours ? $hours . 'h' . ($minutes % 60 ? ' ' . ($minutes % 60) . 'm' : '') : $minutes . 'm';
};
$shortTime = static fn(int $ts): string => date('g:i', $ts) . strtolower(substr(date('A', $ts), 0, 1));

// ---------- per-day summaries: first in, last out, time on campus ----------
$today = date('Y-m-d');
$days = [];
foreach ($monthScans as $scan) {
    $ts = strtotime($scan['scanned_at']);
    $key = date('Y-m-d', $ts);
    $kind = $kindOf($scan);
    $days[$key] ??= ['events' => [], 'firstIn' => null, 'lastOut' => null, 'minutes' => 0, 'openSince' => null, 'alerts' => 0, 'entries' => 0, 'exits' => 0, 'missingExit' => false];
    $day = &$days[$key];
    $day['events'][] = [
        'id' => (int) $scan['id'], 'kind' => $kind, 'label' => $kindTitles[$kind], 'time' => date('g:i A', $ts),
        'reader' => $scan['reader_location'] ?: 'Main Gate', 'card' => $maskCard($scan['rfid_number']), 'reported' => (int) $scan['reported'] > 0,
    ];
    if ($kind === 'entry') {
        $day['entries']++;
        $day['firstIn'] ??= $ts;
        $day['openSince'] ??= $ts; // a second "in" without an "out" keeps the earlier one
    } elseif ($kind === 'exit') {
        $day['exits']++;
        $day['lastOut'] = $ts;
        if ($day['openSince'] !== null) { $day['minutes'] += intdiv($ts - $day['openSince'], 60); $day['openSince'] = null; }
    } else {
        $day['alerts']++;
    }
    unset($day);
}
foreach ($days as $key => &$day) {
    // Still inside: count up to now if it is today, otherwise the exit scan is missing.
    if ($day['openSince'] !== null) {
        if ($key === $today) $day['minutes'] += max(0, intdiv(time() - $day['openSince'], 60));
        else $day['missingExit'] = true;
    }
    $day['onCampus'] = $key === $today && $day['openSince'] !== null;
}
unset($day);

$presentDays = array_filter($days, static fn(array $d): bool => $d['firstIn'] !== null);
$totalMinutes = array_sum(array_column($presentDays, 'minutes'));
$arrivals = array_map(static fn(array $d): int => (int) date('G', $d['firstIn']) * 60 + (int) date('i', $d['firstIn']), $presentDays);
$avgArrival = $arrivals ? (int) round(array_sum($arrivals) / count($arrivals)) : null;
$alertCount = array_sum(array_column($days, 'alerts'));
$reportCountQuery = $conn->prepare("SELECT COUNT(*) AS total FROM security_reports WHERE user_id = ? AND report_type = 'unauthorized_scan' AND created_at >= ? AND created_at < ?");
$reportCountQuery->bind_param('iss', $userId, $monthStart, $monthEnd);
$reportCountQuery->execute();
$monthReportCount = (int) $reportCountQuery->get_result()->fetch_assoc()['total'];
$reportCountQuery->close();

// ---------- the log: filter, then group by day, newest first ----------
$typeCounts = ['all' => count($monthScans), 'entry' => 0, 'exit' => 0, 'flagged' => 0, 'unrecognized' => 0];
foreach ($monthScans as $scan) $typeCounts[$kindOf($scan)]++;
// Weeks of the month (Monday to Sunday, clipped to the month) for the week picker.
$monthWeeks = [];
for ($cursor = $monthStartDate, $lastDay = $monthStartDate->modify('last day of this month'); $cursor <= $lastDay; ) {
    $weekEnd = min($cursor->modify('sunday this week'), $lastDay);
    $monthWeeks[count($monthWeeks) + 1] = ['from' => $cursor->format('Y-m-d'), 'to' => $weekEnd->format('Y-m-d'),
        'label' => $cursor->format('M j') . ($weekEnd > $cursor ? '–' . $weekEnd->format('j') : '')];
    $cursor = $weekEnd->modify('+1 day');
}
$weekInput = filter_var($_GET['week'] ?? null, FILTER_VALIDATE_INT);
$weekFilter = $weekInput && isset($monthWeeks[$weekInput]) ? $weekInput : 0;
$sortOldest = ($_GET['sort'] ?? '') === 'oldest';

$logScans = array_values(array_filter($sortOldest ? $monthScans : array_reverse($monthScans), static function (array $scan) use ($typeFilter, $search, $kindOf, $weekFilter, $monthWeeks): bool {
    $kind = $kindOf($scan);
    if ($typeFilter === 'recognized' && $scan['result'] !== 'recognized') return false;
    if (!in_array($typeFilter, ['all', 'recognized'], true) && $kind !== $typeFilter) return false;
    if ($search !== '' && stripos((string) $scan['rfid_number'], $search) === false && stripos((string) $scan['reader_location'], $search) === false) return false;
    if ($weekFilter) {
        $day = substr($scan['scanned_at'], 0, 10);
        if ($day < $monthWeeks[$weekFilter]['from'] || $day > $monthWeeks[$weekFilter]['to']) return false;
    }
    return true;
}));

// The log shows one collapsible row per day, a page of days at a time.
const HISTORY_DAYS_PER_PAGE = 7;
$logDays = [];
foreach ($logScans as $scan) $logDays[substr($scan['scanned_at'], 0, 10)][] = $scan;
$dayPages = max(1, (int) ceil(count($logDays) / HISTORY_DAYS_PER_PAGE));
$pageInput = filter_var($_GET['page'] ?? null, FILTER_VALIDATE_INT);
$logPage = $pageInput && $pageInput >= 1 ? min($pageInput, $dayPages) : 1;
$pageDays = array_slice($logDays, ($logPage - 1) * HISTORY_DAYS_PER_PAGE, HISTORY_DAYS_PER_PAGE, true);
$isFiltering = $typeFilter !== 'all' || $search !== '' || $weekFilter;

// ---------- CSV download of the log as filtered ----------
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="attendance-' . $monthFilter . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date', 'Time', 'Type', 'Reader', 'Card']);
    foreach ($logScans as $scan) {
        $ts = strtotime($scan['scanned_at']);
        fputcsv($out, [date('Y-m-d', $ts), date('H:i:s', $ts), $kindTitles[$kindOf($scan)], $scan['reader_location'] ?: 'Main Gate', $scan['rfid_number']]);
    }
    fclose($out);
    exit;
}

// A day opened straight away in the popup (a ?day= link), if any.
$dayInput = (string) ($_GET['day'] ?? '');
$selectedDay = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dayInput) && str_starts_with($dayInput, $monthFilter) ? $dayInput : null;

$dayData = [];
foreach ($days as $key => $day) {
    $dayData[$key] = [
        'events' => $day['events'],
        'firstIn' => $day['firstIn'] ? date('g:i A', $day['firstIn']) : null,
        'lastOut' => $day['lastOut'] ? date('g:i A', $day['lastOut']) : null,
        'duration' => $day['minutes'] ? $formatMinutes($day['minutes']) : null,
        'onCampus' => $day['onCampus'],
        'missingExit' => $day['missingExit'],
        'counts' => ['entry' => $day['entries'], 'exit' => $day['exits'], 'alert' => $day['alerts']],
    ];
}

$error = flash('error');
$ok = flash('ok');
// Link builder: keeps the current filters, applies $changes (null removes one). Pages reset unless given.
$queryFor = static function (array $changes) use ($monthFilter, $typeFilter, $search, $weekFilter, $sortOldest): string {
    $params = array_filter(['month' => $monthFilter, 'type' => $typeFilter === 'all' ? '' : $typeFilter, 'week' => $weekFilter ?: '', 'sort' => $sortOldest ? 'oldest' : '', 'q' => $search], static fn($v) => $v !== '');
    foreach ($changes as $key => $value) { if ($value === null || $value === '') unset($params[$key]); else $params[$key] = $value; }
    return 'history.php' . ($params ? '?' . http_build_query($params) : '');
};

$activeNav = 'history';
$pageTitle = 'Attendance History | Campus Presence';
$pageHeading = 'Attendance History';
require __DIR__ . '/../includes/user_layout_start.php';
$arrow = [
    'entry' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 17l5-5-5-5M15 12H3M14 3h5a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-5"/></svg>',
    'exit' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 17l5-5-5-5M19 12H7M10 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h5"/></svg>',
    'flagged' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 21V4h11l-1.5 4L16 12H5"/></svg>',
    'unrecognized' => '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6v.6M12 17v.01"/></svg>',
];
?>
<?php if ($error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($ok): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>

<div class="dashboard-head">
    <div><h2>Attendance history</h2><p class="page-subtitle">Your campus entries and exits, day by day.</p></div>
    <div class="dashboard-head-actions history-month-nav">
        <a class="btn btn-outline history-nav-arrow" href="<?php echo e($queryFor(['month' => $prevMonth, 'day' => null, 'week' => null])); ?>" aria-label="Previous month" title="Previous month">‹</a>
        <form method="get" action="history.php" class="history-month-form">
            <label for="history-month" class="visually-hidden">Month</label>
            <input id="history-month" type="month" name="month" value="<?php echo e($monthFilter); ?>" max="<?php echo e($thisMonth); ?>" onchange="this.form.requestSubmit()">
            <?php if ($typeFilter !== 'all'): ?><input type="hidden" name="type" value="<?php echo e($typeFilter); ?>"><?php endif; ?>
        </form>
        <?php if ($monthFilter < $thisMonth): ?><a class="btn btn-outline history-nav-arrow" href="<?php echo e($queryFor(['month' => $nextMonth, 'day' => null, 'week' => null])); ?>" aria-label="Next month" title="Next month">›</a><?php else: ?><span class="btn btn-outline history-nav-arrow is-disabled" aria-hidden="true">›</span><?php endif; ?>
        <?php if (!$isCurrentMonth): ?><a class="btn btn-outline" href="history.php">This month</a><?php endif; ?>
    </div>
</div>

<section class="history-stats" aria-label="<?php echo e($monthStartDate->format('F Y')); ?> summary">
    <div class="history-stat"><span class="history-stat-icon tone-ok" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 15l2.5 2.5L16 13"/></svg></span><div><small>Days on campus</small><strong><?php echo count($presentDays); ?></strong></div></div>
    <div class="history-stat"><span class="history-stat-icon tone-info" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span><div><small>Time on campus</small><strong><?php echo e($formatMinutes((int) $totalMinutes)); ?></strong></div></div>
    <div class="history-stat"><span class="history-stat-icon tone-info" aria-hidden="true"><?php echo $arrow['entry']; ?></span><div><small>Average arrival</small><strong><?php echo $avgArrival === null ? '—' : e(date('g:i A', mktime(intdiv($avgArrival, 60), $avgArrival % 60))); ?></strong></div></div>
    <div class="history-stat"><span class="history-stat-icon <?php echo $alertCount ? 'tone-danger' : 'tone-ok'; ?>" aria-hidden="true"><?php echo $arrow['flagged']; ?></span><div><small>Alerts</small><strong><?php echo (int) $alertCount; ?></strong><em><?php echo $monthReportCount ? e($monthReportCount . ' reported by you') : ($alertCount ? 'Flagged or unknown scans' : 'Nothing unusual'); ?></em></div></div>
</section>

<div class="history-overview">
    <section class="card history-calendar-card" aria-labelledby="calendar-title">
        <header class="history-card-head"><h3 id="calendar-title"><?php echo e($monthStartDate->format('F Y')); ?></h3>
            <div class="history-legend" aria-hidden="true"><span><b class="is-entry">↘</b>Entry</span><span><b class="is-exit">↗</b>Exit</span><span><b class="is-flag">⚑</b>Flagged</span><span><i class="is-present"></i>On campus</span><span><i class="is-missing"></i>No exit scan</span></div></header>
        <p class="history-calendar-hint">Tap a day to see its scans.</p>
        <div class="history-calendar" role="grid" aria-label="Attendance calendar">
            <div class="history-weekdays" role="row"><?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $weekday): ?><span role="columnheader"><?php echo $weekday; ?></span><?php endforeach; ?></div>
            <div class="history-days">
                <?php for ($blank = 1; $blank < (int) $monthStartDate->format('N'); $blank++): ?><span class="history-day is-blank" aria-hidden="true"></span><?php endfor; ?>
                <?php for ($n = 1, $last = (int) $monthStartDate->format('t'); $n <= $last; $n++):
                    $key = $monthStartDate->format('Y-m-') . str_pad((string) $n, 2, '0', STR_PAD_LEFT);
                    $day = $days[$key] ?? null;
                    $classes = ['history-day'];
                    if ($day && $day['firstIn']) $classes[] = 'is-present';
                    if ($day && $day['alerts']) $classes[] = 'has-alert';
                    if ($day && $day['missingExit']) $classes[] = 'is-missing';
                    if ($key === $today) $classes[] = 'is-today';
                    if ($key > $today) $classes[] = 'is-future';
                    if ((int) date('N', strtotime($key)) >= 6) $classes[] = 'is-weekend';
                   $summary = date('l, F j', strtotime($key)) . ': ' . (!$day ? 'no scans' : $day['entries'] . ' entry, ' . $day['exits'] . ' exit, ' . $day['alerts'] . ' flagged scans') . '. Open details';
                ?>
                <button type="button" class="<?php echo implode(' ', $classes); ?>" data-day="<?php echo e($key); ?>" aria-label="<?php echo e($summary); ?>" aria-haspopup="dialog">
                    <span class="history-day-top">
                        <span class="history-day-num"><?php echo $n; ?></span>
                        <?php if ($day && ($day['onCampus'] || $day['minutes'] > 0)): ?><span class="history-day-hours"><?php echo e($day['onCampus'] ? 'Now' : $formatMinutes($day['minutes'])); ?></span><?php elseif ($day && $day['missingExit']): ?><span class="history-day-hours is-warn">No out</span><?php endif; ?>
                    </span>
                    <?php if ($day): ?>
                    <span class="history-day-counts">
                        <span class="is-entry<?php echo $day['entries'] ? '' : ' is-zero'; ?>" title="Entry scans"><i aria-hidden="true">↘</i><?php echo (int) $day['entries']; ?><em> in</em></span>
                        <span class="is-exit<?php echo $day['exits'] ? '' : ' is-zero'; ?>" title="Exit scans"><i aria-hidden="true">↗</i><?php echo (int) $day['exits']; ?><em> out</em></span>
                        <span class="is-flag<?php echo $day['alerts'] ? '' : ' is-zero'; ?>" title="Flagged or unknown scans"><i aria-hidden="true">⚑</i><?php echo (int) $day['alerts']; ?><em> flag</em></span>
                    </span>
                    <?php endif; ?>
                </button>
                <?php endfor; ?>
            </div>
        </div>
    </section>

</div>

<dialog class="report-sheet history-day-dialog" id="day-panel" aria-labelledby="day-panel-title">
    <header class="report-sheet-head">
        <span class="history-day-dialog-date" id="day-panel-badge" aria-hidden="true"></span>
        <div class="report-sheet-title"><p class="history-day-eyebrow" id="day-panel-eyebrow"></p><h2 id="day-panel-title"></h2></div>
        <button type="button" class="user-manage-close" data-close-day aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
    </header>
    <div class="report-sheet-body">
        <div class="history-day-counts-row" id="day-panel-counts"></div>
        <div class="history-day-summary" id="day-panel-summary"></div>
        <ol class="history-timeline" id="day-panel-events"></ol>
    </div>
</dialog>

<section class="card history-log-card" aria-labelledby="log-title">
    <header class="history-log-head">
        <div><h3 id="log-title">Scan log</h3><p><?php echo count($logScans); ?> of <?php echo $typeCounts['all']; ?> scans in <?php echo e($monthStartDate->format('F')); ?><?php echo $logDays ? ' · ' . count($logDays) . ' day' . (count($logDays) === 1 ? '' : 's') : ''; ?></p></div>
        <a class="btn btn-outline btn-sm" href="<?php echo e($queryFor(['export' => 'csv'])); ?>" download>Download CSV</a>
    </header>

    <nav class="history-chips" aria-label="Filter by scan type">
        <?php foreach (['all' => 'All', 'entry' => 'In', 'exit' => 'Out', 'flagged' => 'Flagged', 'unrecognized' => 'Unrecognized'] as $key => $label): ?>
        <a href="<?php echo e($queryFor(['type' => $key === 'all' ? null : $key])); ?>" class="history-chip<?php echo $typeFilter === $key || ($key === 'all' && $typeFilter === 'recognized') ? ' is-active' : ''; ?>"<?php echo $typeFilter === $key ? ' aria-current="page"' : ''; ?>><?php echo e($label); ?><span><?php echo (int) $typeCounts[$key]; ?></span></a>
        <?php endforeach; ?>
    </nav>

    <form method="get" action="history.php" class="history-filterbar" role="search">
        <input type="hidden" name="month" value="<?php echo e($monthFilter); ?>"><?php if ($typeFilter !== 'all'): ?><input type="hidden" name="type" value="<?php echo e($typeFilter); ?>"><?php endif; ?>
        <label class="history-select"><span>Week</span>
            <select name="week" onchange="this.form.requestSubmit()">
                <option value="">All weeks</option>
                <?php foreach ($monthWeeks as $number => $week): ?><option value="<?php echo $number; ?>" <?php echo $weekFilter === $number ? 'selected' : ''; ?>><?php echo e($week['label']); ?></option><?php endforeach; ?>
            </select>
        </label>
        <label class="history-select"><span>Order</span>
            <select name="sort" onchange="this.form.requestSubmit()">
                <option value="">Newest first</option>
                <option value="oldest" <?php echo $sortOldest ? 'selected' : ''; ?>>Oldest first</option>
            </select>
        </label>
        <div class="history-search">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg>
            <label for="history-search-input" class="visually-hidden">Search by reader or card</label>
            <input id="history-search-input" type="search" name="q" value="<?php echo e($search); ?>" placeholder="Search reader or card">
        </div>
        <?php if ($isFiltering || $sortOldest): ?><a class="history-clear" href="<?php echo e($queryFor(['type' => null, 'q' => null, 'week' => null, 'sort' => null])); ?>">Clear filters</a><?php endif; ?>
        <?php if (count($pageDays) > 1): ?>
        <div class="history-expand"><button type="button" class="btn-link-plain" data-expand-days="1">Expand all</button><span aria-hidden="true">·</span><button type="button" class="btn-link-plain" data-expand-days="0">Collapse all</button></div>
        <?php endif; ?>
    </form>

    <?php if (!$logScans): ?>
        <div class="history-empty">
            <strong><?php echo $typeCounts['all'] ? 'No scans match these filters' : 'No scans in ' . e($monthStartDate->format('F Y')); ?></strong>
            <p><?php echo $typeCounts['all'] ? 'Try another week or filter, or clear the search.' : 'When you tap your card at a campus gate, it shows up here.'; ?></p>
            <?php if ($isFiltering): ?><a class="btn btn-outline btn-sm" href="<?php echo e($queryFor(['type' => null, 'q' => null, 'week' => null])); ?>">Clear filters</a><?php endif; ?>
        </div>
    <?php else: ?>
        <div class="history-log-days">
            <?php $dayIndex = 0; foreach ($pageDays as $key => $dayScans): $info = $days[$key]; $ts = strtotime($key . ' 12:00:00'); ?>
            <details class="history-log-day<?php echo $info['alerts'] ? ' has-alert' : ''; ?>" <?php echo $isFiltering || $dayIndex++ === 0 ? 'open' : ''; ?>>
                <summary>
                    <span class="history-log-date"><strong><?php echo e($key === $today ? 'Today' : date('D, M j', $ts)); ?></strong><small><?php echo count($dayScans); ?> scan<?php echo count($dayScans) === 1 ? '' : 's'; ?><?php echo $isFiltering && count($dayScans) !== count($info['events']) ? ' shown of ' . count($info['events']) : ''; ?></small></span>
                    <span class="history-log-io"><?php if ($info['firstIn']): ?><b><?php echo e(date('g:i A', $info['firstIn'])); ?></b><i aria-hidden="true">→</i><?php echo $info['onCampus'] ? '<em class="is-now">On campus</em>' : ($info['missingExit'] ? '<em class="is-warn">No exit</em>' : '<b>' . e(date('g:i A', (int) $info['lastOut'])) . '</b>'); ?><?php else: ?><em>No entry</em><?php endif; ?></span>
                    <span class="history-log-hours"><?php echo $info['minutes'] ? e($formatMinutes($info['minutes'])) : '—'; ?></span>
                    <span class="history-day-counts">
                        <span class="is-entry<?php echo $info['entries'] ? '' : ' is-zero'; ?>" title="Entry scans"><i aria-hidden="true">↘</i><?php echo (int) $info['entries']; ?></span>
                        <span class="is-exit<?php echo $info['exits'] ? '' : ' is-zero'; ?>" title="Exit scans"><i aria-hidden="true">↗</i><?php echo (int) $info['exits']; ?></span>
                        <span class="is-flag<?php echo $info['alerts'] ? '' : ' is-zero'; ?>" title="Flagged or unknown scans"><i aria-hidden="true">⚑</i><?php echo (int) $info['alerts']; ?></span>
                    </span>
                    <button type="button" class="history-log-details" data-day="<?php echo e($key); ?>">Details</button>
                    <svg class="history-log-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </summary>
                <ul class="history-log-scans">
                    <?php foreach ($dayScans as $scan): $scanTs = strtotime($scan['scanned_at']); $kind = $kindOf($scan); ?>
                    <li>
                        <span class="history-time"><?php echo e(date('g:i A', $scanTs)); ?></span>
                        <span class="history-kind is-<?php echo $kind; ?>"><?php echo $arrow[$kind]; ?><?php echo e($kindLabels[$kind]); ?></span>
                        <span class="history-reader"><?php echo e($scan['reader_location'] ?: 'Main Gate'); ?></span>
                        <span class="history-card-cell" title="<?php echo e((string) $scan['rfid_number']); ?>"><?php echo e($maskCard($scan['rfid_number'])); ?></span>
                        <span class="history-action"><?php if ((int) $scan['reported'] > 0): ?><span class="history-reported">Reported</span><?php else: ?><button type="button" class="history-report-open" data-scan-id="<?php echo (int) $scan['id']; ?>" data-scan-label="<?php echo e($kindLabels[$kind] . ' · ' . date('D, M j, g:i A', $scanTs) . ' · ' . ($scan['reader_location'] ?: 'Main Gate')); ?>">Not me?</button><?php endif; ?></span>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </details>
            <?php endforeach; ?>
        </div>
        <?php if ($dayPages > 1): $firstShown = ($logPage - 1) * HISTORY_DAYS_PER_PAGE + 1; ?>
        <nav class="history-pager" aria-label="Scan log pages">
            <span>Days <?php echo $firstShown; ?>–<?php echo $firstShown + count($pageDays) - 1; ?> of <?php echo count($logDays); ?></span>
            <div>
                <?php if ($logPage > 1): ?><a class="btn btn-outline btn-sm" href="<?php echo e($queryFor(['page' => $logPage - 1])); ?>">‹ <?php echo $sortOldest ? 'Earlier' : 'Newer'; ?></a><?php else: ?><span class="btn btn-outline btn-sm is-disabled">‹ <?php echo $sortOldest ? 'Earlier' : 'Newer'; ?></span><?php endif; ?>
                <span class="history-pager-page">Page <?php echo $logPage; ?> of <?php echo $dayPages; ?></span>
                <?php if ($logPage < $dayPages): ?><a class="btn btn-outline btn-sm" href="<?php echo e($queryFor(['page' => $logPage + 1])); ?>"><?php echo $sortOldest ? 'Later' : 'Older'; ?> ›</a><?php else: ?><span class="btn btn-outline btn-sm is-disabled"><?php echo $sortOldest ? 'Later' : 'Older'; ?> ›</span><?php endif; ?>
            </div>
        </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>

<dialog id="history-report-dialog" class="report-sheet history-report-sheet" aria-labelledby="history-report-title">
    <form method="post" action="history.php">
        <input type="hidden" name="scan_id" id="history-report-scan-id"><input type="hidden" name="month" value="<?php echo e($monthFilter); ?>">
        <header class="report-sheet-head">
            <span class="settings-card-icon settings-card-icon-danger" aria-hidden="true"><?php echo $arrow['flagged']; ?></span>
            <div class="report-sheet-title"><h2 id="history-report-title">Report this scan</h2><p id="history-report-scan-label"></p></div>
            <button type="button" class="user-manage-close" data-close-report aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </header>
        <div class="report-sheet-body">
            <p class="history-report-help">If this wasn't you, someone may be using your card. An administrator will review it.</p>
            <div><label for="history-report-note">What happened?</label><textarea id="history-report-note" name="note" rows="4" maxlength="2000" required placeholder="Example: I was at home at this time and my card was with me."></textarea></div>
        </div>
        <footer class="report-sheet-foot"><span></span><div class="report-sheet-actions"><button type="button" class="btn-outline" data-close-report>Cancel</button><button type="submit" class="btn-danger">Send report</button></div></footer>
    </form>
</dialog>

<script>
(() => {
    const days = <?php echo json_encode($dayData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
    const today = <?php echo json_encode($today); ?>;
    const icons = <?php echo json_encode($arrow, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
    const $ = (id) => document.getElementById(id);
    const text = (tag, className, value) => { const node = document.createElement(tag); if (className) node.className = className; node.textContent = value; return node; };

    // ---------- day popup ----------
    const dayDialog = $('day-panel');
    function showDay(key) {
        const day = days[key];
        const date = new Date(`${key}T12:00:00`);
        $('day-panel-badge').replaceChildren(text('small', '', new Intl.DateTimeFormat(undefined, { month: 'short' }).format(date)), text('strong', '', String(date.getDate())));
        $('day-panel-eyebrow').textContent = key === today ? 'Today' : new Intl.DateTimeFormat(undefined, { weekday: 'long' }).format(date);
        $('day-panel-title').textContent = new Intl.DateTimeFormat(undefined, { month: 'long', day: 'numeric', year: 'numeric' }).format(date);
        const counts = $('day-panel-counts');
        counts.replaceChildren();
        const summary = $('day-panel-summary');
        summary.replaceChildren();
        const events = $('day-panel-events');
        events.replaceChildren();
        if (!day) {
            summary.append(text('p', 'history-day-none', key > today ? 'This day is still ahead.' : 'No scans this day.'));
        } else {
            [['entry', 'Entry scans', day.counts.entry], ['exit', 'Exit scans', day.counts.exit], ['flag', 'Flagged', day.counts.alert]].forEach(([kind, label, value]) => {
                const box = document.createElement('div');
                box.className = `history-count is-${kind}${value ? '' : ' is-zero'}`;
                box.append(text('strong', '', String(value)), text('small', '', label));
                counts.append(box);
            });
            const stat = (label, value, tone) => { const box = document.createElement('div'); box.className = `history-day-stat${tone ? ` ${tone}` : ''}`; box.append(text('small', '', label), text('strong', '', value)); summary.append(box); };
            stat('In', day.firstIn || '—');
            stat('Out', day.onCampus ? 'On campus' : (day.missingExit ? 'Not scanned' : (day.lastOut || '—')), day.missingExit ? 'tone-warn' : (day.onCampus ? 'tone-ok' : ''));
            stat('Time on campus', day.duration || '—');
            day.events.forEach((event) => {
                const item = document.createElement('li');
                item.className = `history-event is-${event.kind}`;
                const dot = document.createElement('span');
                dot.className = 'history-event-icon';
                dot.innerHTML = icons[event.kind];
                const body = document.createElement('div');
                body.append(text('strong', '', event.label), text('small', '', `${event.reader} · ${event.card}`));
                item.append(dot, body, text('time', '', event.time));
                if (!event.reported && event.kind !== 'unrecognized') {
                    const report = text('button', 'history-report-open', 'Not me?');
                    report.type = 'button';
                    report.dataset.scanId = event.id;
                    report.dataset.scanLabel = `${event.label} · ${event.time} · ${event.reader}`;
                    body.append(report);
                } else if (event.reported) {
                    body.append(text('span', 'history-reported', 'Reported'));
                }
                events.append(item);
            });
            if (day.missingExit) events.append(text('li', 'history-event-note', 'No exit scan was recorded. If you left through a gate without tapping, nothing else is needed.'));
        }
        if (!dayDialog.open) dayDialog.showModal();
    }
    // Listen on this page's own parts (not the document): live updates swap the page in place and
    // re-run this script, so document-level listeners would pile up.
    document.querySelectorAll('.history-overview, .history-log-card, #day-panel').forEach((section) => section.addEventListener('click', (event) => {
        const dayButton = event.target.closest('[data-day]');
        if (dayButton) {
            // The Details button sits in a day's summary row; don't also fold or unfold that row.
            if (dayButton.closest('summary')) event.preventDefault();
            showDay(dayButton.dataset.day);
            return;
        }
        const expand = event.target.closest('[data-expand-days]');
        if (expand) {
            document.querySelectorAll('.history-log-day').forEach((day) => { day.open = expand.dataset.expandDays === '1'; });
            return;
        }
        const report = event.target.closest('.history-report-open');
        if (report) openReport(report);
    }));
    dayDialog.querySelector('[data-close-day]').addEventListener('click', () => dayDialog.close());
    dayDialog.addEventListener('click', (event) => { if (event.target === dayDialog) dayDialog.close(); });
    const openFirst = <?php echo json_encode($selectedDay); ?>;
    if (openFirst) showDay(openFirst);

    // ---------- report dialog ----------
    const dialog = $('history-report-dialog');
    function openReport(button) {
        $('history-report-scan-id').value = button.dataset.scanId;
        $('history-report-scan-label').textContent = button.dataset.scanLabel;
        $('history-report-note').value = '';
        dialog.showModal();
        $('history-report-note').focus();
    }
    dialog.querySelectorAll('[data-close-report]').forEach((button) => button.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });

    // Phone app: long days show their first 6 scans, with a button for the rest.
    if (document.body.classList.contains('is-app')) {
        document.querySelectorAll('.history-log-scans').forEach((list) => {
            const total = list.children.length;
            if (total <= 6) return;
            list.classList.add('is-clipped');
            const more = document.createElement('button');
            more.type = 'button';
            more.className = 'history-show-more';
            more.textContent = `Show all ${total} scans`;
            more.addEventListener('click', () => { list.classList.remove('is-clipped'); more.remove(); });
            list.after(more);
        });
    }
})();
</script>
<?php require __DIR__ . '/../includes/user_layout_end.php'; ?>
