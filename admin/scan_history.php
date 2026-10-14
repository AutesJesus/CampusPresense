<?php
require_once __DIR__ . '/../includes/init.php';
require_admin();
require_permission('scans.view');

const SCAN_HISTORY_PER_PAGE = 50;
const SCAN_HISTORY_DEFAULTS = ['type' => 'all', 'q' => '', 'from' => '', 'to' => '', 'reader' => '', 'page' => 1];

function scan_history_date($value): string
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return '';
    return checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)) ? $value : '';
}

function scan_history_params(array $source): array
{
    // "direction" is the parameter name older links (e.g. notifications) still use.
    $type = $source['type'] ?? ($source['direction'] ?? 'all');
    $from = scan_history_date($source['from'] ?? '');
    $to = scan_history_date($source['to'] ?? '');
    if ($from !== '' && $to !== '' && $from > $to) [$from, $to] = [$to, $from];
    return [
        'type' => in_array($type, ['all', 'entry', 'exit', 'flagged', 'unrecognized'], true) ? $type : 'all',
        'q' => is_string($source['q'] ?? null) ? substr(trim($source['q']), 0, 100) : '',
        'from' => $from,
        'to' => $to,
        'reader' => is_string($source['reader'] ?? null) ? substr(trim($source['reader']), 0, 120) : '',
        'page' => filter_var($source['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1,
    ];
}

function scan_history_url(array $params, array $extra = []): string
{
    $query = non_default_query($params, SCAN_HISTORY_DEFAULTS, $extra);
    return 'scan_history.php' . ($query ? '?' . http_build_query($query) : '');
}

$params = scan_history_params($_GET);

// Flagged scans have no user_id, so the card owner comes from the latest missing-ID report for that card.
$fromSql = "FROM rfid_scans s
    LEFT JOIN users u ON u.id = s.user_id
    LEFT JOIN users mu ON s.user_id IS NULL AND mu.id = (SELECT mr.user_id FROM security_reports mr WHERE mr.rfid_number = s.rfid_number AND mr.report_type = 'lost_id' ORDER BY mr.id DESC LIMIT 1)
    LEFT JOIN admins a ON a.id = s.scanned_by_admin_id";
$where = ['1 = 1'];
$types = '';
$values = [];
if ($params['type'] === 'entry' || $params['type'] === 'exit') {
    $where[] = "s.result = 'recognized' AND s.direction = ?";
    $types .= 's';
    $values[] = $params['type'];
} elseif ($params['type'] !== 'all') {
    $where[] = 's.result = ?';
    $types .= 's';
    $values[] = $params['type'];
}
if ($params['q'] !== '') {
    $like = '%' . addcslashes($params['q'], '%_\\') . '%';
    $where[] = "(s.rfid_number LIKE ? OR CONCAT_WS(' ', u.first_name, u.last_name, u.username, u.id_number, mu.first_name, mu.last_name, mu.id_number) LIKE ? OR s.reader_location LIKE ? OR a.username LIKE ?)";
    $types .= 'ssss';
    array_push($values, $like, $like, $like, $like);
}
if ($params['from'] !== '') { $where[] = 's.scanned_at >= ?'; $types .= 's'; $values[] = $params['from'] . ' 00:00:00'; }
if ($params['to'] !== '') { $where[] = 's.scanned_at < ? + INTERVAL 1 DAY'; $types .= 's'; $values[] = $params['to']; }
if ($params['reader'] !== '') { $where[] = "COALESCE(NULLIF(s.reader_location, ''), 'Main Gate') = ?"; $types .= 's'; $values[] = $params['reader']; }
$whereSql = implode(' AND ', $where);
$columns = "s.id, s.rfid_number, s.client_uuid, s.synced_at, s.result, s.direction, s.scanned_at, s.reader_location, s.processing_duration_ms,
    COALESCE(u.id, mu.id) AS person_id, COALESCE(u.first_name, mu.first_name) AS first_name, COALESCE(u.last_name, mu.last_name) AS last_name,
    COALESCE(u.username, mu.username) AS username, COALESCE(u.id_number, mu.id_number) AS id_number, COALESCE(u.department_course, mu.department_course) AS department_course,
    COALESCE(u.profile_picture, mu.profile_picture) AS profile_picture, a.username AS scanned_by,
    (SELECT mr.id FROM security_reports mr WHERE s.result = 'flagged' AND mr.rfid_number = s.rfid_number AND mr.report_type = 'lost_id' ORDER BY mr.id DESC LIMIT 1) AS report_id";

if (($_GET['export'] ?? '') === 'csv') {
    require_permission('scans.export');
    $export = run_query($conn, "SELECT {$columns} {$fromSql} WHERE {$whereSql} ORDER BY s.scanned_at DESC, s.id DESC LIMIT 10000", $types, $values);
    admin_audit_log($conn, 'scan_history_exported', 'rfid_scan', null, ['filters' => non_default_query($params, SCAN_HISTORY_DEFAULTS, ['page' => null]), 'rows' => $export->num_rows]);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="scan-history-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Date and time', 'Result', 'Name', 'Username', 'Student / employee number', 'Department / Course', 'RFID number', 'Reader', 'Operator']);
    while ($row = $export->fetch_assoc()) {
        $result = $row['result'] === 'recognized' ? ucfirst($row['direction'] ?? 'entry') : ($row['result'] === 'flagged' ? 'Flagged (missing ID)' : 'Unrecognized');
        fputcsv($out, [$row['scanned_at'], $result, trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')), $row['username'] ?? '', $row['id_number'] ?? '', $row['department_course'] ?? '', $row['rfid_number'], $row['reader_location'] ?: 'Main Gate', $row['scanned_by'] ?? '']);
    }
    fclose($out);
    exit;
}

$total = (int) run_query($conn, "SELECT COUNT(*) AS total {$fromSql} WHERE {$whereSql}", $types, $values)->fetch_assoc()['total'];
$pageCount = max(1, (int) ceil($total / SCAN_HISTORY_PER_PAGE));
$params['page'] = min($params['page'], $pageCount);
$offset = ($params['page'] - 1) * SCAN_HISTORY_PER_PAGE;
$rows = run_query($conn, "SELECT {$columns} {$fromSql} WHERE {$whereSql} ORDER BY s.scanned_at DESC, s.id DESC LIMIT " . SCAN_HISTORY_PER_PAGE . " OFFSET {$offset}", $types, $values)->fetch_all(MYSQLI_ASSOC);

$today = $conn->query("SELECT
    COALESCE(SUM(result = 'recognized' AND direction = 'entry'), 0) AS entry,
    COALESCE(SUM(result = 'recognized' AND direction = 'exit'), 0) AS `exit`,
    COALESCE(SUM(result = 'flagged'), 0) AS flagged,
    COALESCE(SUM(result = 'unrecognized'), 0) AS unrecognized
    FROM rfid_scans WHERE scanned_at >= CURDATE()")->fetch_assoc();
// The two most recent people through each direction: the first is featured, the second is listed under it.
$latest = [];
foreach (['entry', 'exit'] as $direction) {
    $latest[$direction] = run_query($conn, "SELECT s.id, s.scanned_at, TIMESTAMPDIFF(SECOND, s.scanned_at, NOW()) AS seconds_ago, s.rfid_number, s.reader_location, u.id AS person_id, u.first_name, u.last_name, u.username, u.department_course, u.profile_picture, a.username AS scanned_by
        FROM rfid_scans s LEFT JOIN users u ON u.id = s.user_id LEFT JOIN admins a ON a.id = s.scanned_by_admin_id
        WHERE s.result = 'recognized' AND s.direction = ? ORDER BY s.scanned_at DESC, s.id DESC LIMIT 2", 's', [$direction])->fetch_all(MYSQLI_ASSOC);
}
$readers = $conn->query("SELECT COALESCE(NULLIF(reader_location, ''), 'Main Gate') AS reader, COUNT(*) AS total FROM rfid_scans GROUP BY reader ORDER BY total DESC LIMIT 50")->fetch_all(MYSQLI_ASSOC);

$historyScanMode = $_SESSION['scanner_direction_mode'] ?? 'auto';
if (!in_array($historyScanMode, ['auto', 'manual'], true)) $historyScanMode = 'auto';
$historyScanDirection = $_SESSION['scanner_direction'] ?? 'entry';
if (!in_array($historyScanDirection, ['entry', 'exit'], true)) $historyScanDirection = 'entry';
$historySelectedMode = $historyScanMode === 'auto' ? 'auto' : $historyScanDirection;
$scanStatus = flash('scan_status');
$scanMessage = flash('scan_result');
unset($_SESSION['scan_preview']);

$activeNav = 'scan-history';
$pageTitle = 'Scan History | Campus Presense';
$pageHeading = 'Scan History';
require __DIR__ . '/../includes/admin_layout_start.php';
$hasFilters = $params['type'] !== 'all' || $params['q'] !== '' || $params['from'] !== '' || $params['to'] !== '' || $params['reader'] !== '';
$tiles = [
    'entry' => ['Entries today', 'ok', 'Recognized scans in'],
    'exit' => ['Exits today', 'info', 'Recognized scans out'],
    'flagged' => ['Flagged today', 'danger', 'Cards reported missing'],
    'unrecognized' => ['Unknown cards today', 'warn', 'Not linked to an account'],
];
$typeLabels = ['all' => 'All', 'entry' => 'Entries', 'exit' => 'Exits', 'flagged' => 'Flagged', 'unrecognized' => 'Unknown'];
// The "Latest entry / exit" cards can be folded away; the choice is remembered (cookie) so the page loads that way.
$latestHidden = ($_COOKIE['scan_latest_hidden'] ?? '') === '1';
?>
<div class="dashboard-head">
    <div><h2>Scan History</h2><p class="page-subtitle">Every card read at campus gates</p></div>
    <div class="dashboard-head-actions">
        <div class="listen-control" data-listen-control>
            <button type="button" class="listen-toggle is-active" data-history-scanner-toggle aria-pressed="true" title="When on, a card scanned while this page is open is recorded without opening the scanner">
                <span class="listen-dot" aria-hidden="true"></span><span data-listen-label>Listening for cards</span>
            </button>
            <div class="listen-modes" role="group" aria-label="Direction for cards scanned on this page">
                <?php foreach (['auto' => 'Auto', 'entry' => 'Entry', 'exit' => 'Exit'] as $mode => $label): ?>
                    <button type="button" data-history-scan-mode="<?php echo $mode; ?>" aria-pressed="<?php echo $historySelectedMode === $mode ? 'true' : 'false'; ?>" class="<?php echo $historySelectedMode === $mode ? 'is-selected' : ''; ?>"><?php echo $label; ?></button>
                <?php endforeach; ?>
            </div>
        </div>
        <button type="button" class="btn btn-outline latest-gate-toggle" data-latest-toggle aria-controls="latest-gate-panel" aria-expanded="<?php echo $latestHidden ? 'false' : 'true'; ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg><span data-latest-toggle-label><?php echo $latestHidden ? 'Show latest' : 'Hide latest'; ?></span>
        </button>
        <a class="btn btn-outline" href="<?php echo e(scan_history_url($params, ['export' => 'csv', 'page' => null])); ?>">Export CSV</a>
        <a class="btn btn-primary" href="scanner.php"><svg class="nav-icon" aria-hidden="true"><use href="#icon-scan"/></svg>Open scanner</a>
    </div>
</div>
<form class="scan-history-capture" method="post" action="scanner.php" aria-label="Background RFID scanner" data-scan-queue-form>
    <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="direction_mode" value="<?php echo e($historyScanMode); ?>" data-history-direction-mode>
    <input type="hidden" name="direction" value="<?php echo e($historyScanDirection); ?>" data-history-direction>
    <input type="hidden" name="reader_location" value="<?php echo e($_SESSION['scanner_location'] ?? 'Main Gate'); ?>" data-history-reader-location>
    <input type="hidden" name="return_to" value="scan_history.php">
    <label for="history-rfid-capture">RFID scanner input</label>
    <input id="history-rfid-capture" name="rfid_number" type="text" maxlength="64" autocomplete="off" tabindex="-1" required>
</form>
<?php if ($scanMessage): ?><div class="alert <?php echo $scanStatus === 'ok' ? 'alert-ok' : 'alert-error'; ?>" role="status"><?php echo e($scanMessage); ?></div><?php endif; ?>

<div class="latest-gate-panel<?php echo $latestHidden ? ' is-collapsed' : ''; ?>" id="latest-gate-panel" data-latest-panel<?php echo $latestHidden ? ' inert' : ''; ?>><div class="latest-gate-panel-inner">
<div class="latest-gate-grid">
    <?php foreach (['entry' => ['Latest entry', 'ok', '↘', 'No one has scanned in yet.'], 'exit' => ['Latest exit', 'info', '↗', 'No one has scanned out yet.']] as $direction => [$heading, $tone, $arrow, $emptyText]):
        $people = $latest[$direction];
        $first = $people[0] ?? null;
        $firstName = $first ? trim(($first['first_name'] ?? '') . ' ' . ($first['last_name'] ?? '')) : ''; ?>
        <section class="card latest-gate tone-<?php echo $tone; ?>" aria-label="<?php echo e($heading); ?>">
            <header class="latest-gate-head">
                <span class="latest-gate-arrow" aria-hidden="true"><?php echo $arrow; ?></span>
                <h2><?php echo e($heading); ?></h2>
                <a class="latest-gate-count" href="<?php echo e(scan_history_url(SCAN_HISTORY_DEFAULTS, ['type' => $direction, 'from' => date('Y-m-d'), 'to' => date('Y-m-d')])); ?>"><?php echo number_format((int) $today[$direction]); ?> today</a>
            </header>
            <?php if (!$first): ?>
                <p class="latest-gate-empty"><?php echo e($emptyText); ?></p>
            <?php else: ?>
                <div class="latest-gate-person">
                    <?php echo user_avatar($first, 'user-avatar latest-gate-avatar'); ?>
                    <div class="latest-gate-identity">
                        <?php if ($first['person_id']): ?><a class="user-name-link" href="users.php?id=<?php echo (int) $first['person_id']; ?>"><?php echo e($firstName ?: '@' . $first['username']); ?></a><?php else: ?><strong>Deleted account</strong><?php endif; ?>
                        <span><?php echo e($first['department_course'] ?: '@' . ($first['username'] ?? '')); ?></span>
                    </div>
                    <div class="latest-gate-when"><strong><?php echo e(time_ago($first['scanned_at'], (int) $first['seconds_ago'])); ?></strong><span><?php echo e(date('g:i A', strtotime($first['scanned_at']))); ?></span></div>
                </div>
                <dl class="latest-gate-facts">
                    <div><dt>Card</dt><dd><?php echo rfid_masked($first['rfid_number']); ?></dd></div>
                    <div><dt>Reader</dt><dd><?php echo e($first['reader_location'] ?: 'Main Gate'); ?></dd></div>
                    <div><dt>Operator</dt><dd><?php echo e($first['scanned_by'] ?: '—'); ?></dd></div>
                </dl>
                <?php if (count($people) > 1): ?>
                    <p class="latest-gate-label">Before that</p>
                    <ul class="latest-gate-list">
                        <?php foreach (array_slice($people, 1) as $person): $personName = trim(($person['first_name'] ?? '') . ' ' . ($person['last_name'] ?? '')); ?>
                            <li>
                                <?php echo user_avatar($person); ?>
                                <span class="latest-gate-list-name"><?php if ($person['person_id']): ?><a class="user-name-link" href="users.php?id=<?php echo (int) $person['person_id']; ?>"><?php echo e($personName ?: '@' . $person['username']); ?></a><?php else: ?>Deleted account<?php endif; ?></span>
                                <span class="latest-gate-list-reader"><?php echo e($person['reader_location'] ?: 'Main Gate'); ?></span>
                                <time><?php echo e(time_ago($person['scanned_at'], (int) $person['seconds_ago'])); ?></time>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</div>
</div></div>

<div class="security-overview scan-overview">
    <?php foreach ($tiles as $key => [$label, $tone, $hint]): ?>
        <a class="security-tile security-tile-<?php echo $tone; ?> <?php echo $params['type'] === $key ? 'is-current' : ''; ?>" href="<?php echo e(scan_history_url(SCAN_HISTORY_DEFAULTS, ['type' => $key, 'from' => date('Y-m-d'), 'to' => date('Y-m-d')])); ?>">
            <span><?php echo e($label); ?></span><strong><?php echo number_format((int) $today[$key]); ?></strong><small><?php echo e($hint); ?></small>
        </a>
    <?php endforeach; ?>
</div>

<section class="card security-board">
    <form class="security-filters" method="get" action="scan_history.php" role="search">
        <?php if ($params['type'] !== 'all'): ?><input type="hidden" name="type" value="<?php echo e($params['type']); ?>"><?php endif; ?>
        <label class="user-filter-search"><span class="visually-hidden">Search scans</span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg><input type="search" name="q" value="<?php echo e($params['q']); ?>" placeholder="Search name, card number, reader or operator"></label>
        <label><span class="visually-hidden">Reader</span><select name="reader" data-auto-submit><option value="">All readers</option><?php foreach ($readers as $reader): ?><option value="<?php echo e($reader['reader']); ?>" <?php echo $params['reader'] === $reader['reader'] ? 'selected' : ''; ?>><?php echo e($reader['reader']); ?></option><?php endforeach; ?></select></label>
        <label class="security-date"><span>From</span><input type="date" name="from" value="<?php echo e($params['from']); ?>"></label>
        <label class="security-date"><span>To</span><input type="date" name="to" value="<?php echo e($params['to']); ?>"></label>
        <button type="submit">Apply</button>
        <?php if ($hasFilters): ?><a class="btn btn-outline" href="scan_history.php">Reset</a><?php endif; ?>
    </form>
    <div class="security-list-meta">
        <div class="segmented" role="group" aria-label="Scan type">
            <?php foreach ($typeLabels as $key => $label): ?>
                <a class="<?php echo $params['type'] === $key ? 'is-active' : ''; ?>" href="<?php echo e(scan_history_url($params, ['type' => $key, 'page' => null])); ?>" <?php echo $params['type'] === $key ? 'aria-current="true"' : ''; ?>><?php echo $label; ?></a>
            <?php endforeach; ?>
        </div>
        <span class="muted"><?php echo $total === 0 ? 'No matching scans' : sprintf('Showing %s–%s of %s', number_format($offset + 1), number_format($offset + count($rows)), number_format($total)); ?></span>
    </div>

    <?php if (!$rows): ?>
        <div class="empty-state"><strong>No scans found</strong><p><?php echo $hasFilters ? 'Try a different search or clear the filters.' : 'Card reads will appear here as soon as someone scans in.'; ?></p></div>
    <?php else: ?>
    <div class="table-wrap">
        <table class="security-table scan-table">
            <thead><tr><th>Time</th><th>Person</th><th>Result</th><th>Card</th><th>Reader</th><th>Operator</th></tr></thead>
            <tbody<?php echo $params['page'] === 1 ? ' data-scan-queue-table' : ''; ?>>
            <?php $currentDay = null; foreach ($rows as $row):
                $day = date('Y-m-d', strtotime($row['scanned_at']));
                $isRecognized = $row['result'] === 'recognized';
                $isFlagged = $row['result'] === 'flagged';
                $direction = ($row['direction'] ?? 'entry') === 'exit' ? 'exit' : 'entry';
                $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
                if ($day !== $currentDay): $currentDay = $day; ?>
                <tr class="day-row"><th colspan="6" scope="colgroup"><?php echo e($day === date('Y-m-d') ? 'Today' : ($day === date('Y-m-d', strtotime('-1 day')) ? 'Yesterday' : date('l, M j, Y', strtotime($day)))); ?></th></tr>
            <?php endif; ?>
                <tr id="scan-<?php echo (int) $row['id']; ?>" class="scan-row scan-row-<?php echo $isRecognized ? $direction : $row['result']; ?>"<?php echo $row['client_uuid'] ? ' data-client-uuid="' . e($row['client_uuid']) . '"' : ''; ?>>
                    <td class="cell-nowrap"><span class="sync-dot is-synced" title="Saved in the database<?php echo $row['client_uuid'] && $row['synced_at'] ? ' (synced from a device ' . e(date('M j, g:i A', strtotime($row['synced_at']))) . ')' : ''; ?>"></span><strong><?php echo e(date('g:i:s A', strtotime($row['scanned_at']))); ?></strong></td>
                    <td>
                        <?php if ($name !== ''): ?>
                            <div class="user-identity user-identity-sm"><?php echo user_avatar($row); ?><div><?php if ($row['person_id']): ?><a class="user-name-link" href="users.php?id=<?php echo (int) $row['person_id']; ?>"><?php echo e($name); ?></a><?php else: ?><strong><?php echo e($name); ?></strong><?php endif; ?><small><?php echo e($isFlagged ? 'Card owner · reported missing' : ($row['department_course'] ?: '@' . $row['username'])); ?></small></div></div>
                        <?php else: ?>
                            <div class="user-identity user-identity-sm"><span class="user-avatar user-avatar-unknown" aria-hidden="true">?</span><div><strong>Unknown card</strong><small>Not linked to any account</small></div></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="scan-badge <?php echo $isRecognized ? 'scan-badge-' . $direction : ($isFlagged ? 'scan-badge-error' : 'scan-badge-warn'); ?>"><?php echo $isRecognized ? ucfirst($direction) : ($isFlagged ? 'Flagged · Missing ID' : 'Unrecognized'); ?></span>
                        <?php if ($isFlagged && $row['report_id']): ?><a class="scan-row-link" href="security.php?report=<?php echo (int) $row['report_id']; ?>">View report</a><?php endif; ?>
                    </td>
                    <td><?php echo rfid_masked($row['rfid_number']); ?></td>
                    <td><?php echo e($row['reader_location'] ?: 'Main Gate'); ?></td>
                    <td><?php echo e($row['scanned_by'] ?: '—'); ?><?php if ($row['processing_duration_ms'] !== null): ?><small class="muted" title="Time from scan until the record was saved"><?php echo e(number_format((float) $row['processing_duration_ms'], 0)); ?> ms</small><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($pageCount > 1): ?>
    <nav class="pagination" aria-label="Scan history pages">
        <?php if ($params['page'] > 1): ?><a class="btn btn-outline btn-sm" href="<?php echo e(scan_history_url($params, ['page' => $params['page'] - 1])); ?>">Newer</a><?php else: ?><span class="btn btn-outline btn-sm" aria-disabled="true">Newer</span><?php endif; ?>
        <span>Page <?php echo $params['page']; ?> of <?php echo $pageCount; ?></span>
        <?php if ($params['page'] < $pageCount): ?><a class="btn btn-outline btn-sm" href="<?php echo e(scan_history_url($params, ['page' => $params['page'] + 1])); ?>">Older</a><?php else: ?><span class="btn btn-outline btn-sm" aria-disabled="true">Older</span><?php endif; ?>
    </nav>
    <?php endif; ?>
    <?php endif; ?>
</section>
<script>
    (() => {
        // Fold the latest entry/exit cards away (or back) with a slide; the button stays so they can come back.
        const button = document.querySelector('[data-latest-toggle]');
        const panel = document.querySelector('[data-latest-panel]');
        if (!button || !panel) return;
        button.addEventListener('click', () => {
            const hide = !panel.classList.contains('is-collapsed');
            panel.classList.toggle('is-collapsed', hide);
            panel.inert = hide;
            button.setAttribute('aria-expanded', String(!hide));
            button.querySelector('[data-latest-toggle-label]').textContent = hide ? 'Show latest' : 'Hide latest';
            document.cookie = `scan_latest_hidden=${hide ? 1 : 0}; path=/; max-age=31536000; SameSite=Lax`;
        });
    })();
    (() => {
        const form = document.querySelector('.scan-history-capture');
        const input = form?.querySelector('input[name="rfid_number"]');
        const toggle = document.querySelector('[data-history-scanner-toggle]');
        if (!input || !toggle) return;
        document.querySelectorAll('[data-auto-submit]').forEach((select) => select.addEventListener('change', () => select.form.requestSubmit()));
        const directionModeInput = form.querySelector('[data-history-direction-mode]');
        const directionInput = form.querySelector('[data-history-direction]');
        const locationInput = form.querySelector('[data-history-reader-location]');
        document.querySelectorAll('[data-history-scan-mode]').forEach((button) => button.addEventListener('click', () => {
            const mode = button.dataset.historyScanMode;
            const isAuto = mode === 'auto';
            directionModeInput.value = isAuto ? 'auto' : 'manual';
            directionInput.value = isAuto ? 'entry' : mode;
            locationInput.value = mode === 'exit' ? 'Exit Gate' : (mode === 'entry' ? 'Entry Gate' : 'Main Gate');
            document.querySelectorAll('[data-history-scan-mode]').forEach((option) => {
                const selected = option === button;
                option.classList.toggle('is-selected', selected);
                option.setAttribute('aria-pressed', String(selected));
            });
        }));
        let scannerActive = true;
        try { scannerActive = localStorage.getItem('campus-history-listening') !== 'off'; } catch (_) {}
        const editable = (element) => element instanceof HTMLElement && (element.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(element.tagName));
        const focusCapture = () => { if (scannerActive && !editable(document.activeElement)) input.focus({ preventScroll: true }); };
        const render = () => {
            toggle.classList.toggle('is-active', scannerActive);
            toggle.setAttribute('aria-pressed', String(scannerActive));
            toggle.querySelector('[data-listen-label]').textContent = scannerActive ? 'Listening for cards' : 'Not listening';
            document.querySelector('[data-listen-control]').classList.toggle('is-off', !scannerActive);
        };
        render();
        focusCapture();
        document.addEventListener('click', () => window.setTimeout(focusCapture, 0));
        input.addEventListener('blur', () => window.setTimeout(focusCapture, 100));
        toggle.addEventListener('click', () => {
            scannerActive = !scannerActive;
            try { localStorage.setItem('campus-history-listening', scannerActive ? 'on' : 'off'); } catch (_) {}
            render();
            if (scannerActive) focusCapture(); else input.blur();
        });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                if (scannerActive && input.value.trim()) form.requestSubmit();
            }
        });
    })();
</script>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
