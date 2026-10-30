<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/campus_alerts.php';
require_user();

$profile = user_profile($conn);
$userId = (int) current_user()['id'];
$activeReportQuery = $conn->prepare("SELECT id FROM security_reports WHERE user_id = ? AND report_type = 'lost_id' AND recovered_at IS NULL ORDER BY created_at DESC, id DESC LIMIT 1");
$activeReportQuery->bind_param('i', $userId);
$activeReportQuery->execute();
$activeMissingReport = $activeReportQuery->get_result()->fetch_assoc();
$activeReportQuery->close();

// Scans that belong to this person: by account, current card, or a card they reported missing.
$ownedScans = "(s.user_id = ? OR s.rfid_number IN (
        SELECT u.rfid_number FROM users u WHERE u.id = ? AND u.rfid_number IS NOT NULL
        UNION SELECT rfid_number FROM security_reports WHERE user_id = ? AND report_type = 'lost_id' AND rfid_number IS NOT NULL))";

// The last 31 days of scans: enough for this month, this week and the 30-day arrival average.
$windowStart = (new DateTimeImmutable('today'))->modify('-30 days');
$monthStart = new DateTimeImmutable('first day of this month 00:00');
$queryFrom = min($windowStart, $monthStart)->format('Y-m-d 00:00:00');
$scanQuery = $conn->prepare("SELECT s.id, s.result, s.direction, s.scanned_at, s.reader_location, TIMESTAMPDIFF(SECOND, s.scanned_at, NOW()) AS seconds_ago
    FROM rfid_scans s WHERE {$ownedScans} AND s.scanned_at >= ? ORDER BY s.scanned_at, s.id");
$scanQuery->bind_param('iiis', $userId, $userId, $userId, $queryFrom);
$scanQuery->execute();
$scans = $scanQuery->get_result()->fetch_all(MYSQLI_ASSOC);
$scanQuery->close();

// Per-day presence: first in, last out, minutes inside and the in→out intervals (for the week bars).
$todayKey = date('Y-m-d');
$days = [];
foreach ($scans as $scan) {
    $ts = strtotime($scan['scanned_at']);
    $key = date('Y-m-d', $ts);
    $days[$key] ??= ['firstIn' => null, 'lastOut' => null, 'minutes' => 0, 'open' => null, 'intervals' => [], 'alerts' => 0];
    $day = &$days[$key];
    if ($scan['result'] !== 'recognized') { $day['alerts']++; unset($day); continue; }
    if (($scan['direction'] ?? 'entry') === 'exit') {
        $day['lastOut'] = $ts;
        if ($day['open'] !== null) { $day['intervals'][] = [$day['open'], $ts]; $day['minutes'] += intdiv($ts - $day['open'], 60); $day['open'] = null; }
    } else {
        $day['firstIn'] ??= $ts;
        $day['open'] ??= $ts;
    }
    unset($day);
}
foreach ($days as $key => &$day) {
    if ($day['open'] !== null && $key === $todayKey) {
        $day['intervals'][] = [$day['open'], time(), true]; // still inside: runs until now
        $day['minutes'] += max(0, intdiv(time() - $day['open'], 60));
        $day['onCampus'] = true;
    }
    $day['onCampus'] ??= false;
    $day['missingExit'] = $day['open'] !== null && $key !== $todayKey;
}
unset($day);

$formatMinutes = static function (int $minutes): string {
    if ($minutes <= 0) return '0m';
    $hours = intdiv($minutes, 60);
    return $hours ? $hours . 'h' . ($minutes % 60 ? ' ' . ($minutes % 60) . 'm' : '') : $minutes . 'm';
};

// Summary numbers.
$monthKey = date('Y-m');
$daysThisMonth = count(array_filter($days, static fn($d, $k) => str_starts_with($k, $monthKey) && $d['firstIn'] !== null, ARRAY_FILTER_USE_BOTH));
$weekStartKey = date('Y-m-d', strtotime('-6 days'));
$weekMinutes = array_sum(array_map(static fn($d) => $d['minutes'], array_filter($days, static fn($k) => $k >= $weekStartKey, ARRAY_FILTER_USE_KEY)));
$arrivals = array_map(static fn($d) => (int) date('G', $d['firstIn']) * 60 + (int) date('i', $d['firstIn']), array_filter($days, static fn($d, $k) => $d['firstIn'] !== null && $k >= $windowStart->format('Y-m-d'), ARRAY_FILTER_USE_BOTH));
$avgArrival = $arrivals ? (int) round(array_sum($arrivals) / count($arrivals)) : null;

$lastScanQuery = $conn->prepare("SELECT s.result, s.direction, s.scanned_at, s.reader_location, TIMESTAMPDIFF(SECOND, s.scanned_at, NOW()) AS seconds_ago FROM rfid_scans s WHERE {$ownedScans} AND s.source = 'card' ORDER BY s.scanned_at DESC, s.id DESC LIMIT 1");
$lastScanQuery->bind_param('iii', $userId, $userId, $userId);
$lastScanQuery->execute();
$lastScan = $lastScanQuery->get_result()->fetch_assoc();
$lastScanQuery->close();

// Right now: on campus (same rule as the admin "On campus now" count) or not.
$presenceQuery = $conn->prepare('SELECT ' . alert_on_campus_sql() . ' AS inside FROM users u WHERE u.id = ?');
$presenceQuery->bind_param('i', $userId);
$presenceQuery->execute();
$isInside = (bool) $presenceQuery->get_result()->fetch_assoc()['inside'];
$presenceQuery->close();
$lastRecognized = null;
for ($i = count($scans) - 1; $i >= 0; $i--) { if ($scans[$i]['result'] === 'recognized') { $lastRecognized = $scans[$i]; break; } }
// Their linked phone's latest side of the fence, when it is newer than the last scan (it then decides, see alert_on_campus_sql).
$phoneQuery = $conn->prepare('SELECT inside, started_at FROM user_geo_events WHERE user_id = ? ORDER BY started_at DESC, id DESC LIMIT 1');
$phoneQuery->bind_param('i', $userId);
$phoneQuery->execute();
$phoneSide = $phoneQuery->get_result()->fetch_assoc();
$phoneQuery->close();
if ($phoneSide && $lastRecognized && strtotime($phoneSide['started_at']) < strtotime($lastRecognized['scanned_at'])) $phoneSide = null;
$todayInfo = $days[$todayKey] ?? null;

// The last seven days, oldest first, for the "My week" bars (06:00 to 22:00).
$timelineStart = 6 * 60;
$timelineEnd = 22 * 60;
$week = [];
for ($offset = 6; $offset >= 0; $offset--) {
    $date = new DateTimeImmutable("-{$offset} days");
    $key = $date->format('Y-m-d');
    $info = $days[$key] ?? null;
    $segments = [];
    foreach ($info['intervals'] ?? [] as $interval) {
        [$from, $to] = $interval;
        $isNow = !empty($interval[2]);
        $start = max($timelineStart, (int) date('G', $from) * 60 + (int) date('i', $from));
        $end = min($timelineEnd, date('Y-m-d', $to) === $key ? (int) date('G', $to) * 60 + (int) date('i', $to) : $timelineEnd);
        if ($end <= $start) $end = min($timelineEnd, $start + 10);
        $segments[] = ['left' => ($start - $timelineStart) / ($timelineEnd - $timelineStart) * 100, 'width' => max(1.2, ($end - $start) / ($timelineEnd - $timelineStart) * 100),
            'title' => date('g:i A', $from) . ' – ' . ($isNow ? 'now' : date('g:i A', $to))];
    }
    if ($info && $info['missingExit'] && $info['open']) {
        $start = max($timelineStart, (int) date('G', $info['open']) * 60 + (int) date('i', $info['open']));
        $segments[] = ['left' => ($start - $timelineStart) / ($timelineEnd - $timelineStart) * 100, 'width' => 1.2, 'title' => 'In at ' . date('g:i A', $info['open']) . ' · no exit scan', 'open' => true];
    }
    $week[] = ['key' => $key, 'label' => $offset === 0 ? 'Today' : $date->format('D'), 'date' => $date->format('M j'), 'info' => $info, 'segments' => $segments];
}

$recent = array_slice(array_reverse($scans), 0, 5);
$notifications = user_notification_items($conn, $userId, 3);
$unreadCount = user_unread_notification_count($conn, $userId);

$activeNav = 'home';
$pageTitle = 'Home | Campus Presense';
$pageHeading = 'Home'; // matches the menu and the app's tab
require __DIR__ . '/../includes/user_layout_start.php';

$hourNow = (int) date('G');
$greeting = $hourNow < 12 ? 'Good morning' : ($hourNow < 17 ? 'Good afternoon' : 'Good evening');
$hasCard = !empty($profile['rfid_number']);
if ($activeMissingReport) { $idChip = ['tone-danger', 'Card reported missing']; }
elseif (empty($profile['rfid_supported'])) { $idChip = ['tone-info', 'ID without RFID']; }
elseif ($hasCard) { $idChip = ['tone-ok', 'Card active']; }
else { $idChip = ['tone-warn', 'No card linked']; }
$svg = static fn(string $path): string => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $path . '</svg>';
$paths = [
    'in' => '<path d="M10 17l5-5-5-5M15 12H3M14 3h5a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-5"/>',
    'out' => '<path d="M14 17l5-5-5-5M19 12H7M10 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h5"/>',
    'flag' => '<path d="M5 21V4h11l-1.5 4L16 12H5"/>',
    'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 15l2.5 2.5L16 13"/>',
    'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    'history' => '<path d="M3 12a9 9 0 1 0 2.6-6.4L3 8"/><path d="M3 3v5h5m4-1v5l3 2"/>',
    'map' => '<path d="M9 4 3 6v14l6-2 6 2 6-2V4l-6 2-6-2Zm0 0v14m6-12v14"/>',
    'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    'scan' => '<path d="M4 7V4h3M17 4h3v3M20 17v3h-3M7 20H4v-3M7 12h10"/>',
];
$dayLabel = static function (string $at): string {
    $day = date('Y-m-d', strtotime($at));
    return $day === date('Y-m-d') ? 'Today' : ($day === date('Y-m-d', strtotime('-1 day')) ? 'Yesterday' : date('D, M j', strtotime($at)));
};
$kindOf = static fn(array $s): string => $s['result'] === 'recognized' ? (($s['direction'] ?? 'entry') === 'exit' ? 'out' : 'in') : 'flag';
$homeOk = flash('ok'); $homeError = flash('error'); // e.g. after answering the credits question (credit.php)
?>
<?php if ($homeError): ?><div class="alert alert-error" role="alert"><?php echo e($homeError); ?></div><?php endif; ?>
<?php if ($homeOk): ?><div class="alert alert-ok" role="status"><?php echo e($homeOk); ?></div><?php endif; ?>
<section class="me-hero<?php echo $isInside ? ' is-inside' : ''; ?>" aria-labelledby="me-greeting">
    <div class="me-hero-main">
        <p class="me-hero-date"><?php echo e(date('l, F j')); ?></p>
        <h2 id="me-greeting"><?php echo e($greeting . ', ' . ($profile['first_name'] ?: $profile['username'])); ?></h2>
        <div class="me-presence">
            <span class="me-presence-dot" aria-hidden="true"></span>
            <?php if ($isInside && $todayInfo && $todayInfo['firstIn']): ?>
                <p><strong>You're on campus</strong> since <?php echo e(date('g:i A', $todayInfo['firstIn'])); ?> · <?php echo e($formatMinutes($todayInfo['minutes'])); ?> so far</p>
            <?php elseif ($isInside && $phoneSide && $phoneSide['inside']): ?>
                <p><strong>You're on campus</strong> since <?php echo e(friendly_time($phoneSide['started_at'])); ?> · by your phone</p>
            <?php elseif (!$isInside && $phoneSide && !$phoneSide['inside']): ?>
                <p><strong>Off campus</strong> · left around <?php echo e(strtolower(friendly_time($phoneSide['started_at']))); ?> · by your phone</p>
            <?php elseif ($isInside && $lastRecognized): ?>
                <p><strong>You're on campus</strong> since <?php echo e(friendly_time($lastRecognized['scanned_at'])); ?></p>
            <?php elseif ($lastRecognized): ?>
                <p><strong>Off campus</strong> · last <?php echo ($lastRecognized['direction'] ?? 'entry') === 'exit' ? 'out' : 'in'; ?> <?php echo e(strtolower(friendly_time($lastRecognized['scanned_at']))); ?> at <?php echo e($lastRecognized['reader_location'] ?: 'Main Gate'); ?></p>
            <?php else: ?>
                <p><strong>No gate scans yet.</strong> Tap your card at a campus gate and it shows up here.</p>
            <?php endif; ?>
        </div>
    </div>
    <div class="me-hero-side">
        <a class="settings-status-chip <?php echo $idChip[0]; ?>" href="settings.php#campus-id"><i aria-hidden="true"></i><?php echo e($idChip[1]); ?></a>
        <nav class="me-actions" aria-label="Shortcuts">
            <?php if (user_can('user.history')): ?><a href="history.php"><?php echo $svg($paths['history']); ?>History</a><?php endif; ?>
            <?php if (user_can('user.campus_map')): ?><a href="campus_map.php"><?php echo $svg($paths['map']); ?>Campus map</a><?php endif; ?>
            <a href="settings.php"><?php echo $svg($paths['user']); ?>Profile</a>
        </nav>
    </div>
</section>
<?php if (!sus_load($conn, 'user', (int) current_user()['id'])): ?>
<!-- Until they answer: the usability survey that the system's evaluation uses (Rate Campus Presense). -->
<a class="card sus-prompt" href="feedback.php">
    <span class="sus-prompt-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1 6.2-5.5-2.9-5.5 2.9 1-6.2L3 9.6l6.2-.9Z"/></svg></span>
    <span><strong>Rate Campus Presense</strong><small>Ten quick statements, about two minutes. It helps us evaluate and improve the system.</small></span>
    <span class="sus-prompt-go" aria-hidden="true">›</span>
</a>
<?php endif; ?>

<section class="history-stats me-stats" aria-label="Your attendance summary">
    <div class="history-stat"><span class="history-stat-icon tone-ok" aria-hidden="true"><?php echo $svg($paths['calendar']); ?></span><div><small>Days on campus</small><strong><?php echo $daysThisMonth; ?></strong><em>This month</em></div></div>
    <div class="history-stat"><span class="history-stat-icon tone-info" aria-hidden="true"><?php echo $svg($paths['clock']); ?></span><div><small>Time on campus</small><strong><?php echo e($formatMinutes((int) $weekMinutes)); ?></strong><em>Past 7 days</em></div></div>
    <div class="history-stat"><span class="history-stat-icon tone-info" aria-hidden="true"><?php echo $svg($paths['in']); ?></span><div><small>Average arrival</small><strong><?php echo $avgArrival === null ? '—' : e(date('g:i A', mktime(intdiv($avgArrival, 60), $avgArrival % 60))); ?></strong><em>Past 30 days</em></div></div>
    <div class="history-stat"><span class="history-stat-icon <?php echo $lastScan && $lastScan['result'] !== 'recognized' ? 'tone-danger' : 'tone-info'; ?>" aria-hidden="true"><?php echo $svg($paths['scan']); ?></span><div><small>Last scan</small><strong><?php echo $lastScan ? e(time_ago($lastScan['scanned_at'], (int) $lastScan['seconds_ago'])) : '—'; ?></strong><em><?php echo $lastScan ? e(($lastScan['reader_location'] ?: 'Main Gate') . ' · ' . date('g:i A', strtotime($lastScan['scanned_at']))) : 'No scans yet'; ?></em></div></div>
</section>

<div class="me-grid">
    <section class="card dash-card me-week" aria-labelledby="week-title">
        <header class="dash-card-head"><div><h3 id="week-title">My week</h3><p>When you were on campus, 6 AM to 10 PM</p></div><a class="btn btn-outline btn-sm" href="history.php">Full history</a></header>
        <div class="me-week-scale" aria-hidden="true"><span>6a</span><span>10a</span><span>2p</span><span>6p</span><span>10p</span></div>
        <ul class="me-week-days">
            <?php foreach ($week as $day): $info = $day['info']; ?>
            <li class="<?php echo $day['key'] === $todayKey ? 'is-today' : ''; ?>">
                <a href="history.php?month=<?php echo e(substr($day['key'], 0, 7)); ?>&amp;day=<?php echo e($day['key']); ?>" class="me-week-label"><strong><?php echo e($day['label']); ?></strong><small><?php echo e($day['date']); ?></small></a>
                <span class="me-week-track" role="img" aria-label="<?php echo e($day['date'] . ': ' . ($info && $info['firstIn'] ? $formatMinutes($info['minutes']) . ' on campus' : 'not on campus')); ?>">
                    <?php foreach ($day['segments'] as $segment): ?><i class="<?php echo !empty($segment['open']) ? 'is-open' : ''; ?>" style="left:<?php echo round($segment['left'], 2); ?>%;width:<?php echo round($segment['width'], 2); ?>%" title="<?php echo e($segment['title']); ?>"></i><?php endforeach; ?>
                    <?php if ($info && $info['alerts']): ?><b class="me-week-alert" title="<?php echo (int) $info['alerts']; ?> flagged or unknown scan(s)">!</b><?php endif; ?>
                </span>
                <span class="me-week-hours"><?php echo $info && $info['firstIn'] ? e($info['onCampus'] ? 'Now' : ($info['missingExit'] && !$info['minutes'] ? 'No out' : $formatMinutes($info['minutes']))) : '—'; ?></span>
            </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="card dash-card me-id" aria-labelledby="id-title">
        <header class="dash-card-head"><div><h3 id="id-title">Campus ID</h3><p><?php echo e($profile['department_course'] ?: ucfirst($profile['account_role'] ?? 'student')); ?></p></div></header>
        <?php $idTarget = 'settings.php#' . ($activeMissingReport ? 'missing-id-settings' : 'campus-id'); ?>
        <a class="rfid-ticket rfid-ticket-link <?php echo $activeMissingReport ? 'rfid-ticket-missing' : ''; ?>" href="<?php echo e($idTarget); ?>" aria-label="<?php echo e($activeMissingReport ? 'Update your missing ID report' : ($hasCard ? 'Manage your campus ID card' : 'Add your RFID card')); ?>"><small>RFID campus pass</small><label>Cardholder</label><strong><?php echo e(trim($profile['first_name'] . ' ' . $profile['last_name'])); ?></strong><?php if (!empty($profile['id_number'])): ?><span class="rfid-ticket-id"><?php echo e(($profile['account_role'] ?? 'student') === 'student' ? 'Student no.' : 'Employee no.'); ?> <b><?php echo e($profile['id_number']); ?></b></span><?php endif; ?><div class="rfid-ticket-number"><span><?php echo e($hasCard ? '•••• ' . substr($profile['rfid_number'], -4) : 'No card linked'); ?></span><b><?php echo $activeMissingReport ? 'REPORTED' : ($hasCard ? 'ACTIVE' : 'SET UP'); ?></b></div></a>
        <p class="me-id-note"><?php echo $activeMissingReport ? 'Your card is blocked while it is reported missing.' : ($hasCard ? 'Tap your card at any campus gate. Tap the card here to manage it.' : 'Add your RFID card number in your profile to use the gates.'); ?></p>
    </section>
</div>

<div class="me-grid me-grid-even">
    <section class="card dash-card" aria-labelledby="recent-title">
        <header class="dash-card-head"><div><h3 id="recent-title">Recent activity</h3><p>Your last gate scans</p></div><a class="btn btn-outline btn-sm" href="history.php">View all</a></header>
        <?php if (!$recent): ?>
            <p class="dash-empty">No scans in the last month. Tap your card at a campus gate to get started.</p>
        <?php else: ?>
        <ol class="history-timeline me-timeline">
            <?php foreach ($recent as $scan): $kind = $kindOf($scan); ?>
            <li class="history-event is-<?php echo ['in' => 'entry', 'out' => 'exit', 'flag' => 'flagged'][$kind]; ?>">
                <span class="history-event-icon"><?php echo $svg($paths[$kind]); ?></span>
                <div><strong><?php echo ['in' => 'Checked in', 'out' => 'Checked out', 'flag' => $scan['result'] === 'flagged' ? 'Flagged scan' : 'Unrecognized scan'][$kind]; ?></strong><small><?php echo e(($scan['reader_location'] ?: 'Main Gate') . ' · ' . $dayLabel($scan['scanned_at']) . ((int) $scan['seconds_ago'] < 3600 ? ' · ' . time_ago($scan['scanned_at'], (int) $scan['seconds_ago']) : '')); ?></small></div>
                <time datetime="<?php echo e(date('c', strtotime($scan['scanned_at']))); ?>"><?php echo e(date('g:i A', strtotime($scan['scanned_at']))); ?></time>
            </li>
            <?php endforeach; ?>
        </ol>
        <?php endif; ?>
    </section>

    <section class="card dash-card" aria-labelledby="updates-title">
        <header class="dash-card-head"><div><h3 id="updates-title">Updates</h3><p><?php echo $unreadCount ? $unreadCount . ' unread' : 'You are all caught up'; ?></p></div><a class="btn btn-outline btn-sm" href="notifications.php">All notifications</a></header>
        <?php if (!$notifications): ?>
            <p class="dash-empty">Campus alerts and updates about your account show up here.</p>
        <?php else: ?>
        <ul class="me-updates">
            <?php foreach ($notifications as $item): ?>
            <li class="tone-<?php echo e($item['tone']); ?><?php echo $item['unread'] ? ' is-unread' : ''; ?>"><a href="<?php echo e($item['href']); ?>" data-notice data-id="<?php echo (int) $item['id']; ?>" data-category="<?php echo e(NOTIFICATION_CATEGORIES[$item['category']] ?? 'Notification'); ?>" data-when="<?php echo e(date('l, F j, Y · g:i A', strtotime($item['created_at']))); ?>" data-title="<?php echo e($item['title']); ?>" data-body="<?php echo e($item['detail']); ?>"<?php echo $item['has_link'] ? ' data-link="' . e($item['href']) . '"' : ''; ?>>
                <span class="bell-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><?php echo BELL_ICONS[$item['icon']] ?? BELL_ICONS['info']; ?></svg></span>
                <span class="me-update-copy"><strong><?php echo e($item['title']); ?></strong><?php if ($item['detail'] !== ''): ?><small><?php echo e(mb_strimwidth($item['detail'], 0, 110, '…')); ?></small><?php endif; ?><time datetime="<?php echo e(date('c', strtotime($item['created_at']))); ?>"><?php echo e(time_ago($item['created_at'])); ?></time></span>
            </a></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>
</div>
<?php // Tapping an update opens it here, in full (the same popup as the Notifications page). ?>
<?php echo user_notice_dialog('dashboard.php'); ?>
<script src="../assets/js/notice-dialog.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/notice-dialog.js'); ?>"></script>
<?php require __DIR__ . '/../includes/user_layout_end.php'; ?>
