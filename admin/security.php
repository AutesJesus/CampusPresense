<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/admin_ui.php';
require_admin();
require_permission('security.view');

const SECURITY_LIST_DEFAULTS = ['tab' => 'reports', 'q' => '', 'type' => 'all', 'status' => 'all', 'from' => '', 'to' => ''];

function security_valid_date($value): string
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return '';
    return checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)) ? $value : '';
}

function security_list_params(array $source): array
{
    $tab = $source['tab'] ?? 'reports';
    $type = $source['type'] ?? 'all';
    $status = $source['status'] ?? 'all';
    $from = security_valid_date($source['from'] ?? '');
    $to = security_valid_date($source['to'] ?? '');
    if ($from !== '' && $to !== '' && $from > $to) [$from, $to] = [$to, $from];
    return [
        'tab' => in_array($tab, ['reports', 'flagged', 'unrecognized'], true) ? $tab : 'reports',
        'q' => is_string($source['q'] ?? null) ? substr(trim($source['q']), 0, 100) : '',
        'type' => in_array($type, ['all', 'lost_id', 'unauthorized_scan'], true) ? $type : 'all',
        'status' => in_array($status, ['all', 'open', 'resolved'], true) ? $status : 'all',
        'from' => $from,
        'to' => $to,
    ];
}

function security_url(array $params, array $extra = []): string
{
    $query = non_default_query($params, SECURITY_LIST_DEFAULTS, $extra);
    return 'security.php' . ($query ? '?' . http_build_query($query) : '');
}

function report_type_label(string $type): string
{
    return $type === 'lost_id' ? 'Missing ID' : 'Unauthorized scan';
}

/** WHERE clauses for the reports list; scans use security_scan_filter(). */
function security_report_filter(array $params): array
{
    $where = ['1 = 1'];
    $types = '';
    $values = [];
    if ($params['q'] !== '') {
        $where[] = "CONCAT_WS(' ', u.username, u.first_name, u.last_name, CONCAT(u.first_name, ' ', u.last_name), r.rfid_number, r.details) LIKE ?";
        $types .= 's';
        $values[] = '%' . addcslashes($params['q'], '%_\\') . '%';
    }
    if ($params['type'] !== 'all') { $where[] = 'r.report_type = ?'; $types .= 's'; $values[] = $params['type']; }
    if ($params['status'] !== 'all') { $where[] = 'r.status = ?'; $types .= 's'; $values[] = $params['status']; }
    if ($params['from'] !== '') { $where[] = 'r.created_at >= ?'; $types .= 's'; $values[] = $params['from'] . ' 00:00:00'; }
    if ($params['to'] !== '') { $where[] = 'r.created_at < ? + INTERVAL 1 DAY'; $types .= 's'; $values[] = $params['to']; }
    return [implode(' AND ', $where), $types, $values];
}

function security_scan_filter(array $params, string $result): array
{
    $where = ['s.result = ?'];
    $types = 's';
    $values = [$result];
    if ($params['q'] !== '') {
        $like = '%' . addcslashes($params['q'], '%_\\') . '%';
        $where[] = '(s.rfid_number LIKE ? OR s.reader_location LIKE ?)';
        $types .= 'ss';
        array_push($values, $like, $like);
    }
    if ($params['from'] !== '') { $where[] = 's.scanned_at >= ?'; $types .= 's'; $values[] = $params['from'] . ' 00:00:00'; }
    if ($params['to'] !== '') { $where[] = 's.scanned_at < ? + INTERVAL 1 DAY'; $types .= 's'; $values[] = $params['to']; }
    return [implode(' AND ', $where), $types, $values];
}

function selected_ids_from_post(): array
{
    $ids = $_POST['selected_ids'] ?? [];
    if (!is_array($ids)) return [];
    $ids = array_filter(array_map(static fn($id) => filter_var($id, FILTER_VALIDATE_INT), $ids), static fn($id) => $id !== false && $id > 0);
    return array_slice(array_values(array_unique($ids)), 0, 200);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    parse_str((string) ($_POST['return_query'] ?? ''), $returnQuery);
    $params = security_list_params($returnQuery);
    $adminId = (int) current_admin()['id'];
    $action = $_POST['action'] ?? 'change_status';
    require_permission(in_array($action, ['bulk_delete_scans', 'delete_scan', 'update_scan'], true) ? 'scans.edit' : 'security.manage');
    $reportId = (int) (filter_var($_POST['report_id'] ?? null, FILTER_VALIDATE_INT) ?: 0);
    $backToList = static fn() => redirect(security_url($params));
    $backToReport = static fn() => redirect(security_url($params, ['report' => $reportId ?: null]));

    if ($action === 'bulk_reports' || $action === 'bulk_delete_reports') {
        $operation = $action === 'bulk_delete_reports' ? 'delete' : ($_POST['bulk_op'] ?? '');
        $ids = selected_ids_from_post();
        if (!$ids || !in_array($operation, ['close', 'reopen', 'delete'], true)) {
            flash('error', 'Select at least one report and choose an action.');
            $backToList();
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        db_begin($conn);
        try {
            if ($operation === 'delete') {
                $changed = 0;
                foreach ($ids as $id) {
                    $before = run_query($conn, 'SELECT * FROM security_reports WHERE id = ?', 'i', [$id])->fetch_assoc();
                    if (!$before) continue;
                    $delete = $conn->prepare('DELETE FROM security_reports WHERE id = ?');
                    $delete->bind_param('i', $id);
                    $delete->execute();
                    if ($delete->affected_rows === 1) {
                        admin_audit_log($conn, 'security_report_bulk_deleted', 'security_report', $id, $before);
                        $changed++;
                    }
                    $delete->close();
                }
            } else {
                $newStatus = $operation === 'close' ? 'resolved' : 'open';
                $toChange = [];
                $current = run_query($conn, "SELECT id FROM security_reports WHERE status <> ? AND id IN ({$placeholders})", 's' . str_repeat('i', count($ids)), array_merge([$newStatus], $ids));
                while ($row = $current->fetch_assoc()) $toChange[] = (int) $row['id'];
                if ($toChange) {
                    $changePlaceholders = implode(',', array_fill(0, count($toChange), '?'));
                    $sql = $newStatus === 'resolved'
                        ? "UPDATE security_reports SET resolved_at = CURRENT_TIMESTAMP, resolved_by_admin_id = ?, status = 'resolved' WHERE id IN ({$changePlaceholders})"
                        : "UPDATE security_reports SET resolved_at = NULL, resolved_by_admin_id = NULL, status = 'open' WHERE id IN ({$changePlaceholders})";
                    $bind = $newStatus === 'resolved' ? array_merge([$adminId], $toChange) : $toChange;
                    $update = $conn->prepare($sql);
                    $update->bind_param(str_repeat('i', count($bind)), ...$bind);
                    $update->execute();
                    $update->close();
                    foreach ($toChange as $id) {
                        admin_audit_log($conn, 'security_report_status_changed', 'security_report', $id, ['after' => ['status' => $newStatus], 'bulk' => true]);
                        notify_report_status($conn, $id, $newStatus);
                    }
                }
                $changed = count($toChange);
            }
            db_commit($conn);
        } catch (Throwable $exception) {
            db_rollback($conn);
            throw $exception;
        }
        $verb = ['close' => 'closed', 'reopen' => 'reopened', 'delete' => 'deleted'][$operation];
        flash('ok', $changed === 0 ? 'No reports needed changing.' : sprintf('%d report%s %s.', $changed, $changed === 1 ? '' : 's', $verb));
        $backToList();
    }

    if ($action === 'bulk_delete_scans') {
        $ids = selected_ids_from_post();
        if (!$ids) {
            flash('error', 'Select at least one scan log to delete.');
            $backToList();
        }
        db_begin($conn);
        try {
            $deletedCount = 0;
            foreach ($ids as $id) {
                $before = run_query($conn, 'SELECT * FROM rfid_scans WHERE id = ?', 'i', [$id])->fetch_assoc();
                if (!$before) continue;
                $delete = $conn->prepare('DELETE FROM rfid_scans WHERE id = ?');
                $delete->bind_param('i', $id);
                $delete->execute();
                if ($delete->affected_rows === 1) {
                    admin_audit_log($conn, 'scan_record_bulk_deleted', 'rfid_scan', $id, $before);
                    $deletedCount++;
                }
                $delete->close();
            }
            db_commit($conn);
        } catch (Throwable $exception) {
            db_rollback($conn);
            throw $exception;
        }
        flash('ok', $deletedCount . ' scan log' . ($deletedCount === 1 ? '' : 's') . ' deleted.');
        $backToList();
    }

    if ($action === 'delete_scan' || $action === 'update_scan') {
        $scanId = (int) (filter_var($_POST['scan_id'] ?? null, FILTER_VALIDATE_INT) ?: 0);
        $before = $scanId ? run_query($conn, 'SELECT user_id, rfid_number, result, scanned_at, reader_location FROM rfid_scans WHERE id = ? LIMIT 1', 'i', [$scanId])->fetch_assoc() : null;
        if (!$before) {
            flash('error', 'That scan log no longer exists.');
            $backToList();
        }
        if ($action === 'delete_scan') {
            $delete = $conn->prepare('DELETE FROM rfid_scans WHERE id = ?'); $delete->bind_param('i', $scanId); $delete->execute(); $delete->close();
            admin_audit_log($conn, 'scan_record_deleted', 'rfid_scan', $scanId, $before);
            flash('ok', 'Scan log deleted.');
            $backToList();
        }
        $rfidNumber = trim($_POST['rfid_number'] ?? ''); $result = $_POST['result'] ?? ''; $readerLocation = trim($_POST['reader_location'] ?? ''); $localTime = trim($_POST['scanned_at'] ?? '');
        $parsedTime = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $localTime);
        if ($rfidNumber === '' || strlen($rfidNumber) > 64 || !in_array($result, ['recognized', 'unrecognized', 'flagged'], true) || strlen($readerLocation) > 120 || !$parsedTime || $parsedTime->format('Y-m-d\\TH:i') !== $localTime) {
            flash('error', 'Check the scan details and date/time.');
            $backToList();
        }
        $scanTime = $parsedTime->format('Y-m-d H:i:s');
        $update = $conn->prepare('UPDATE rfid_scans SET rfid_number = ?, result = ?, scanned_at = ?, reader_location = ? WHERE id = ?');
        $update->bind_param('ssssi', $rfidNumber, $result, $scanTime, $readerLocation, $scanId); $update->execute(); $update->close();
        admin_audit_log($conn, 'scan_record_updated', 'rfid_scan', $scanId, ['before' => $before, 'after' => ['rfid_number' => $rfidNumber, 'result' => $result, 'scanned_at' => $scanTime, 'reader_location' => $readerLocation]]);
        flash('ok', 'Scan log updated.');
        $backToList();
    }

    $before = $reportId ? run_query($conn, 'SELECT report_type, rfid_number, details, lost_date, status, admin_note FROM security_reports WHERE id = ? LIMIT 1', 'i', [$reportId])->fetch_assoc() : null;
    if (!$before) {
        flash('error', 'That report no longer exists.');
        $backToList();
    }

    if ($action === 'delete_report') {
        $delete = $conn->prepare('DELETE FROM security_reports WHERE id = ?'); $delete->bind_param('i', $reportId); $delete->execute(); $delete->close();
        admin_audit_log($conn, 'security_report_deleted', 'security_report', $reportId, $before);
        flash('ok', 'Report #' . $reportId . ' deleted.');
        $backToList();
    }

    if ($action === 'update_report') {
        $details = trim($_POST['details'] ?? '');
        $rfidNumber = trim($_POST['rfid_number'] ?? '');
        $lostDate = trim($_POST['lost_date'] ?? '');
        if ($details === '' || strlen($details) > 2000 || strlen($rfidNumber) > 64 || ($lostDate !== '' && security_valid_date($lostDate) === '')) {
            flash('error', 'Check the report details, RFID number and date.');
            $backToReport();
        }
        $lostDate = $lostDate !== '' ? $lostDate : null;
        $update = $conn->prepare("UPDATE security_reports SET details = ?, rfid_number = NULLIF(?, ''), lost_date = ? WHERE id = ?");
        $update->bind_param('sssi', $details, $rfidNumber, $lostDate, $reportId); $update->execute(); $update->close();
        admin_audit_log($conn, 'security_report_updated', 'security_report', $reportId, ['before' => array_intersect_key($before, array_flip(['details', 'rfid_number', 'lost_date'])), 'after' => ['details' => $details, 'rfid_number' => $rfidNumber, 'lost_date' => $lostDate]]);
        flash('ok', 'Report details updated.');
        $backToReport();
    }

    // Status changes and resolution notes ("change_status" is the legacy default action).
    $note = trim((string) ($_POST['admin_note'] ?? $before['admin_note'] ?? ''));
    if (strlen($note) > 2000) {
        flash('error', 'Keep the resolution note under 2,000 characters.');
        $backToReport();
    }
    $status = $action === 'save_report_note' ? $before['status'] : ($_POST['status'] ?? '');
    if (!in_array($status, ['open', 'resolved'], true)) {
        flash('error', 'Choose whether the report is open or resolved.');
        $backToReport();
    }
    // Assignments run left to right, so resolved_at/resolved_by read the old status before it changes.
    $update = $conn->prepare("UPDATE security_reports SET
        resolved_at = IF(? = 'resolved', IF(status = 'resolved', resolved_at, CURRENT_TIMESTAMP), NULL),
        resolved_by_admin_id = IF(? = 'resolved', IF(status = 'resolved' AND resolved_by_admin_id IS NOT NULL, resolved_by_admin_id, ?), NULL),
        status = ?, admin_note = NULLIF(?, '') WHERE id = ?");
    $update->bind_param('ssissi', $status, $status, $adminId, $status, $note, $reportId);
    $update->execute();
    $update->close();
    if ($status !== $before['status']) {
        admin_audit_log($conn, 'security_report_status_changed', 'security_report', $reportId, ['before' => ['status' => $before['status']], 'after' => ['status' => $status, 'report_type' => $before['report_type'], 'rfid_number' => $before['rfid_number']]]);
        notify_report_status($conn, $reportId, $status);
        flash('ok', $status === 'resolved' ? 'Report closed.' : 'Report reopened.');
    } elseif ($note !== (string) ($before['admin_note'] ?? '')) {
        admin_audit_log($conn, 'security_report_note_updated', 'security_report', $reportId, ['before' => $before['admin_note'], 'after' => $note]);
        flash('ok', 'Resolution note saved.');
    } else {
        flash('ok', 'No changes to save.');
    }
    $backToReport();
}

$params = security_list_params($_GET);
$selectedReportId = (int) (filter_var($_GET['report'] ?? null, FILTER_VALIDATE_INT) ?: 0);
$returnQuery = http_build_query(non_default_query($params, SECURITY_LIST_DEFAULTS));

$overview = $conn->query("SELECT
    (SELECT COUNT(*) FROM security_reports WHERE status = 'open') AS open_reports,
    (SELECT COUNT(*) FROM security_reports WHERE status = 'resolved') AS resolved_reports,
    (SELECT COUNT(*) FROM security_reports) AS total_reports,
    (SELECT AVG(TIMESTAMPDIFF(MINUTE, created_at, resolved_at)) FROM security_reports WHERE status = 'resolved' AND resolved_at >= NOW() - INTERVAL 30 DAY) AS avg_resolve_minutes,
    (SELECT COUNT(*) FROM rfid_scans WHERE result = 'flagged' AND scanned_at >= CURDATE()) AS flagged_today,
    (SELECT COUNT(*) FROM rfid_scans WHERE result = 'unrecognized' AND scanned_at >= CURDATE()) AS unknown_today,
    (SELECT COUNT(*) FROM rfid_scans WHERE result = 'flagged' AND scanned_at >= NOW() - INTERVAL 1 HOUR) AS flagged_last_hour")->fetch_assoc();
$avgResolve = $overview['avg_resolve_minutes'] !== null ? (int) round((float) $overview['avg_resolve_minutes']) : null;
$avgResolveLabel = $avgResolve === null ? null : ($avgResolve < 60 ? $avgResolve . ' min' : ($avgResolve < 2880 ? round($avgResolve / 60, 1) . ' h' : round($avgResolve / 1440, 1) . ' days'));

[$reportWhere, $reportTypes, $reportValues] = security_report_filter($params);
[$flaggedWhere, $flaggedTypes, $flaggedValues] = security_scan_filter($params, 'flagged');
[$unknownWhere, $unknownTypes, $unknownValues] = security_scan_filter($params, 'unrecognized');
$tabCounts = [
    'reports' => (int) run_query($conn, "SELECT COUNT(*) AS total FROM security_reports r LEFT JOIN users u ON u.id = r.user_id WHERE {$reportWhere}", $reportTypes, $reportValues)->fetch_assoc()['total'],
    'flagged' => (int) run_query($conn, "SELECT COUNT(*) AS total FROM rfid_scans s WHERE {$flaggedWhere}", $flaggedTypes, $flaggedValues)->fetch_assoc()['total'],
    'unrecognized' => (int) run_query($conn, "SELECT COUNT(*) AS total FROM rfid_scans s WHERE {$unknownWhere}", $unknownTypes, $unknownValues)->fetch_assoc()['total'],
];

$rows = null;
if ($params['tab'] === 'reports') {
    $rows = run_query($conn, "SELECT r.id, r.report_type, r.rfid_number, r.details, r.lost_date, r.card_disabled, r.status, r.admin_note, r.created_at, r.resolved_at,
        u.id AS user_id, u.username, u.first_name, u.last_name, u.profile_picture
        FROM security_reports r LEFT JOIN users u ON u.id = r.user_id WHERE {$reportWhere}
        ORDER BY (r.status = 'open') DESC, r.created_at DESC, r.id DESC LIMIT 200", $reportTypes, $reportValues);
} else {
    [$scanWhere, $scanTypes, $scanValues] = $params['tab'] === 'flagged' ? [$flaggedWhere, $flaggedTypes, $flaggedValues] : [$unknownWhere, $unknownTypes, $unknownValues];
    $rows = run_query($conn, "SELECT s.id, s.rfid_number, s.scanned_at, s.reader_location, s.result, a.username AS scanned_by,
        (SELECT COUNT(*) FROM rfid_scans x WHERE x.rfid_number = s.rfid_number AND x.scanned_at >= s.scanned_at - INTERVAL 24 HOUR AND x.scanned_at <= s.scanned_at) AS reads_24h,
        (SELECT r.id FROM security_reports r WHERE r.rfid_number = s.rfid_number AND r.report_type = 'lost_id' ORDER BY r.created_at DESC, r.id DESC LIMIT 1) AS report_id,
        (SELECT CONCAT(u.first_name, ' ', u.last_name) FROM security_reports r JOIN users u ON u.id = r.user_id WHERE r.rfid_number = s.rfid_number AND r.report_type = 'lost_id' ORDER BY r.created_at DESC, r.id DESC LIMIT 1) AS owner_name
        FROM rfid_scans s LEFT JOIN admins a ON a.id = s.scanned_by_admin_id WHERE {$scanWhere}
        ORDER BY s.scanned_at DESC, s.id DESC LIMIT 200", $scanTypes, $scanValues);
}

$report = $linkedScan = $cardActivity = $cardSummary = $timeline = null;
$otherReports = 0;
if ($selectedReportId) {
    $report = run_query($conn, "SELECT r.*, u.id AS reporter_id, u.username, u.first_name, u.last_name, u.email, u.department_course, u.profile_picture, u.is_banned, u.deleted_at AS reporter_deleted, a.username AS resolved_by
        FROM security_reports r LEFT JOIN users u ON u.id = r.user_id LEFT JOIN admins a ON a.id = r.resolved_by_admin_id WHERE r.id = ? LIMIT 1", 'i', [$selectedReportId])->fetch_assoc();
    if ($report) {
        $linkedScan = !empty($report['scan_id'])
            ? run_query($conn, 'SELECT s.scanned_at, s.reader_location, s.result, s.direction, s.rfid_number, a.username AS scanned_by FROM rfid_scans s LEFT JOIN admins a ON a.id = s.scanned_by_admin_id WHERE s.id = ?', 'i', [(int) $report['scan_id']])->fetch_assoc()
            : null;
        $cardActivity = null;
        $cardSummary = null;
        if (!empty($report['rfid_number'])) {
            $cardActivity = run_query($conn, 'SELECT scanned_at, reader_location, result, direction FROM rfid_scans WHERE rfid_number = ? ORDER BY scanned_at DESC, id DESC LIMIT 6', 's', [$report['rfid_number']]);
            $cardSummary = run_query($conn, "SELECT COUNT(*) AS total, COALESCE(SUM(result = 'flagged'), 0) AS flagged FROM rfid_scans WHERE rfid_number = ? AND scanned_at >= ?", 'ss', [$report['rfid_number'], $report['created_at']])->fetch_assoc();
        }
        $otherReports = !empty($report['reporter_id'])
            ? (int) run_query($conn, 'SELECT COUNT(*) AS total FROM security_reports WHERE user_id = ? AND id <> ?', 'ii', [(int) $report['reporter_id'], $selectedReportId])->fetch_assoc()['total']
            : 0;
        $timeline = run_query($conn, "SELECT l.action, l.details, l.created_at, a.username FROM admin_audit_logs l LEFT JOIN admins a ON a.id = l.admin_id
            WHERE l.entity_id = ? AND (l.entity_type = 'security_report' OR (l.entity_type = '0' AND l.action LIKE 'security\\_report\\_%'))
            ORDER BY l.created_at DESC, l.id DESC LIMIT 20", 'i', [$selectedReportId]);
        // entity_type = '0' matches entries written before the admin_audit_log() type-binding fix.
    }
}

$error = flash('error');
$ok = flash('ok');
$activeNav = 'security';
$pageTitle = 'Security Logs | Campus Presense';
$pageHeading = 'Security Logs';
require __DIR__ . '/../includes/admin_layout_start.php';
$hasFilters = $params['q'] !== '' || $params['type'] !== 'all' || $params['status'] !== 'all' || $params['from'] !== '' || $params['to'] !== '';
$tabInfo = [
    'reports' => ['Reports', 'User-submitted incidents'],
    'flagged' => ['Flagged scans', 'Reads of cards reported missing'],
    'unrecognized' => ['Unrecognized reads', 'Cards not linked to any account'],
];
$timelineLabel = static function (array $entry): string {
    $details = json_decode((string) $entry['details'], true) ?: [];
    switch ($entry['action']) {
        case 'security_report_status_changed': return (($details['after']['status'] ?? '') === 'resolved' ? 'Closed the report' : 'Reopened the report') . (!empty($details['bulk']) ? ' (bulk action)' : '');
        case 'security_report_note_updated': return 'Updated the resolution note';
        case 'security_report_updated': return 'Edited the report details';
        default: return ucfirst(str_replace('_', ' ', preg_replace('/^security_report_/', '', $entry['action'])));
    }
};
?>
<div class="dashboard-head">
    <div><h2>Security Logs</h2><p class="page-subtitle">Reports from users and unusual RFID activity across campus</p></div>
</div>
<?php if (!$report): ?>
<?php if ($error): ?><div class="alert alert-error"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($ok): ?><div class="alert alert-ok"><?php echo e($ok); ?></div><?php endif; ?>
<?php if ($selectedReportId): ?><div class="alert alert-error">Report #<?php echo $selectedReportId; ?> could not be found. It may have been deleted.</div><?php endif; ?>
<?php endif; ?>
<?php if ((int) $overview['flagged_last_hour'] > 0): ?>
<a class="security-alert-banner" href="<?php echo e(security_url(['tab' => 'flagged'] + SECURITY_LIST_DEFAULTS)); ?>"><span class="security-alert-symbol" aria-hidden="true">!</span><strong><?php echo (int) $overview['flagged_last_hour']; ?> flagged scan<?php echo (int) $overview['flagged_last_hour'] === 1 ? '' : 's'; ?> in the last hour</strong><span>Review now →</span></a>
<?php endif; ?>

<div class="security-overview">
    <a class="security-tile security-tile-danger" href="<?php echo e(security_url(['status' => 'open'] + SECURITY_LIST_DEFAULTS)); ?>"><i class="security-tile-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5Z"/><path d="M14 3v5h5M9 13h6M9 17h4"/></svg></i><span>Open reports</span><strong><?php echo number_format((int) $overview['open_reports']); ?></strong><small>Awaiting review</small></a>
    <a class="security-tile security-tile-ok" href="<?php echo e(security_url(['status' => 'resolved'] + SECURITY_LIST_DEFAULTS)); ?>"><i class="security-tile-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.5 2.5 4.5-5"/></svg></i><span>Resolved</span><strong><?php echo number_format((int) $overview['resolved_reports']); ?></strong><small><?php echo (int) $overview['total_reports'] > 0 ? (int) round((int) $overview['resolved_reports'] / (int) $overview['total_reports'] * 100) . '% of all reports' : 'No reports yet'; ?><?php echo $avgResolveLabel ? ' · avg. ' . e($avgResolveLabel) : ''; ?></small></a>
    <a class="security-tile security-tile-warn" href="<?php echo e(security_url(['tab' => 'flagged'] + SECURITY_LIST_DEFAULTS)); ?>"><i class="security-tile-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 21V4m0 0h11l-2 4 2 4H5"/></svg></i><span>Flagged today</span><strong><?php echo number_format((int) $overview['flagged_today']); ?></strong><small>Missing cards that were read</small></a>
    <a class="security-tile" href="<?php echo e(security_url(['tab' => 'unrecognized'] + SECURITY_LIST_DEFAULTS)); ?>"><i class="security-tile-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="6" width="18" height="12" rx="2"/><path d="M10.2 10a1.9 1.9 0 1 1 2.6 1.8c-.5.2-.8.6-.8 1.1v.3M12 15.6v.1"/></svg></i><span>Unknown cards today</span><strong><?php echo number_format((int) $overview['unknown_today']); ?></strong><small>Not linked to any account</small></a>
</div>

<section class="card security-board">
    <nav class="security-tabs" aria-label="Security log categories">
        <?php // The same icons as the tiles above.
        $tabIcons = ['reports' => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5Z"/><path d="M14 3v5h5M9 13h6M9 17h4"/>', 'flagged' => '<path d="M5 21V4m0 0h11l-2 4 2 4H5"/>',
            'unrecognized' => '<rect x="3" y="6" width="18" height="12" rx="2"/><path d="M10.2 10a1.9 1.9 0 1 1 2.6 1.8c-.5.2-.8.6-.8 1.1v.3M12 15.6v.1"/>'];
        foreach ($tabInfo as $tabKey => [$tabLabel]): ?>
            <a class="security-tab <?php echo $params['tab'] === $tabKey ? 'is-active' : ''; ?>" href="<?php echo e(security_url($params, ['tab' => $tabKey, 'type' => null, 'status' => null])); ?>" <?php echo $params['tab'] === $tabKey ? 'aria-current="page"' : ''; ?>><svg viewBox="0 0 24 24" aria-hidden="true"><?php echo $tabIcons[$tabKey] ?? ''; ?></svg><?php echo e($tabLabel); ?><span><?php echo number_format($tabCounts[$tabKey]); ?></span></a>
        <?php endforeach; ?>
    </nav>

    <form class="security-filters" method="get" action="security.php" role="search">
        <?php if ($params['tab'] !== 'reports'): ?><input type="hidden" name="tab" value="<?php echo e($params['tab']); ?>"><?php endif; ?>
        <?php if ($params['status'] !== 'all'): ?><input type="hidden" name="status" value="<?php echo e($params['status']); ?>"><?php endif; ?>
        <label class="user-filter-search"><span class="visually-hidden">Search</span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg><input type="search" name="q" value="<?php echo e($params['q']); ?>" placeholder="<?php echo $params['tab'] === 'reports' ? 'Search person, card number or report text' : 'Search card number or reader'; ?>"></label>
        <?php if ($params['tab'] === 'reports'): ?>
        <label><span class="visually-hidden">Report type</span><select name="type" data-auto-submit><option value="all">All report types</option><option value="lost_id" <?php echo $params['type'] === 'lost_id' ? 'selected' : ''; ?>>Missing ID</option><option value="unauthorized_scan" <?php echo $params['type'] === 'unauthorized_scan' ? 'selected' : ''; ?>>Unauthorized scan</option></select></label>
        <?php endif; ?>
        <label class="security-date"><span>From</span><input type="date" name="from" value="<?php echo e($params['from']); ?>"></label>
        <label class="security-date"><span>To</span><input type="date" name="to" value="<?php echo e($params['to']); ?>"></label>
        <button type="submit">Apply</button>
        <?php if ($hasFilters): ?><a class="btn btn-outline" href="<?php echo e(security_url(['tab' => $params['tab']] + SECURITY_LIST_DEFAULTS)); ?>">Reset</a><?php endif; ?>
    </form>

    <div class="security-list-meta">
        <?php if ($params['tab'] === 'reports'): ?>
        <div class="segmented" role="group" aria-label="Report status">
            <?php foreach (['all' => 'All', 'open' => 'Open', 'resolved' => 'Resolved'] as $statusKey => $statusLabel): ?>
                <a class="<?php echo $params['status'] === $statusKey ? 'is-active' : ''; ?>" href="<?php echo e(security_url($params, ['status' => $statusKey])); ?>" <?php echo $params['status'] === $statusKey ? 'aria-current="true"' : ''; ?>><?php echo $statusLabel; ?></a>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <span class="muted"><?php echo e($tabInfo[$params['tab']][1]); ?></span>
        <?php endif; ?>
        <span class="muted"><?php echo $tabCounts[$params['tab']] > 200 ? 'Showing newest 200 of ' . number_format($tabCounts[$params['tab']]) : number_format($tabCounts[$params['tab']]) . ' shown'; ?><?php echo $params['tab'] === 'reports' && $rows->num_rows ? ' · Click a report to open it' : ''; ?></span>
    </div>

    <?php if ($rows->num_rows === 0): ?>
        <div class="empty-state security-empty"><i class="security-empty-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/></svg></i><strong><?php echo $params['tab'] === 'reports' ? 'No reports found' : ($params['tab'] === 'flagged' ? 'No flagged scans' : 'No unrecognized reads'); ?></strong><p><?php echo $hasFilters ? 'Try different filters or clear them.' : ($params['tab'] === 'reports' ? 'Reports submitted by users will appear here.' : 'Nothing suspicious has been read. All clear.'); ?></p></div>
    <?php elseif ($params['tab'] === 'reports'): ?>
    <div class="table-wrap">
        <table class="security-table">
            <thead><tr><th class="cell-check"><input type="checkbox" data-select-all aria-label="Select all reports"></th><th>Report</th><th>Reported by</th><th>Card</th><th>Submitted</th><th>Status</th><th><span class="visually-hidden">Open</span></th></tr></thead>
            <tbody>
            <?php while ($row = $rows->fetch_assoc()): $reportUrl = security_url($params, ['report' => (int) $row['id']]); $reporterName = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')); ?>
                <tr id="report-<?php echo (int) $row['id']; ?>" class="security-row <?php echo $row['status'] === 'open' ? 'is-open' : ''; ?> <?php echo (int) $row['id'] === $selectedReportId ? 'is-current' : ''; ?>" data-report-href="<?php echo e($reportUrl); ?>">
                    <td class="cell-check"><input type="checkbox" class="row-select" name="selected_ids[]" value="<?php echo (int) $row['id']; ?>" form="bulk-reports" aria-label="Select report #<?php echo (int) $row['id']; ?>"></td>
                    <td>
                        <div class="report-summary">
                            <span class="report-type-icon report-type-<?php echo e($row['report_type']); ?>" aria-hidden="true"><?php echo $row['report_type'] === 'lost_id' ? '?' : '!'; ?></span>
                            <div><a class="report-title" href="<?php echo e($reportUrl); ?>" data-report-open><?php echo e(report_type_label($row['report_type'])); ?> <span class="muted">#<?php echo (int) $row['id']; ?></span></a><p class="report-excerpt"><?php echo e($row['details']); ?></p></div>
                        </div>
                    </td>
                    <td><?php if ($row['user_id']): ?><div class="user-identity user-identity-sm"><?php echo user_avatar($row); ?><div><strong><?php echo e($reporterName ?: $row['username']); ?></strong><small>@<?php echo e($row['username']); ?></small></div></div><?php else: ?><span class="muted">Deleted user</span><?php endif; ?></td>
                    <td><?php if (!empty($row['rfid_number'])): ?><?php echo rfid_masked($row['rfid_number']); ?><?php if ($row['report_type'] === 'lost_id'): ?><small class="muted"><?php echo !empty($row['card_disabled']) ? 'Card disabled' : 'Card still active'; ?></small><?php endif; ?><?php else: ?><span class="muted">—</span><?php endif; ?></td>
                    <td class="cell-nowrap"><?php echo e(friendly_time($row['created_at'])); ?></td>
                    <td><span class="scan-badge <?php echo $row['status'] === 'resolved' ? 'scan-badge-ok' : 'scan-badge-error'; ?>"><?php echo $row['status'] === 'resolved' ? 'Resolved' : 'Open'; ?></span><?php if (!empty($row['admin_note'])): ?><small class="muted" title="<?php echo e($row['admin_note']); ?>">Has note</small><?php endif; ?></td>
                    <td class="cell-actions"><a class="row-chevron" href="<?php echo e($reportUrl); ?>" data-report-open aria-label="Open report #<?php echo (int) $row['id']; ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></a></td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="table-wrap">
        <table class="security-table security-scans">
            <thead><tr><th class="cell-check"><input type="checkbox" data-select-all aria-label="Select all scans"></th><th>Time</th><th>Card</th><th>Reader</th><th>Operator</th><th>Last 24 h</th><?php if ($params['tab'] === 'flagged'): ?><th>Card owner</th><?php endif; ?><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php $scanDay = null; $scanColumns = $params['tab'] === 'flagged' ? 8 : 7;
            while ($row = $rows->fetch_assoc()): $repeated = (int) $row['reads_24h'] >= 3; $rowDay = date('Y-m-d', strtotime($row['scanned_at'])); ?>
                <?php if ($rowDay !== $scanDay): $scanDay = $rowDay; // one heading per day instead of the date on every row ?>
                <tr class="day-row"><th colspan="<?php echo $scanColumns; ?>" scope="colgroup"><?php echo e($rowDay === date('Y-m-d') ? 'Today' : ($rowDay === date('Y-m-d', strtotime('-1 day')) ? 'Yesterday' : date('l, M j, Y', strtotime($rowDay)))); ?></th></tr>
                <?php endif; ?>
                <tr class="security-row">
                    <td class="cell-check"><input type="checkbox" class="row-select" name="selected_ids[]" value="<?php echo (int) $row['id']; ?>" form="bulk-scans" aria-label="Select scan from <?php echo e(date('M j g:i A', strtotime($row['scanned_at']))); ?>"></td>
                    <td class="cell-nowrap"><strong class="security-time"><?php echo e(date('g:i A', strtotime($row['scanned_at']))); ?></strong></td>
                    <td><?php echo rfid_masked($row['rfid_number']); ?></td>
                    <td><span class="security-reader"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 21V8l8-5 8 5v13M9 21v-6h6v6"/></svg><?php echo e($row['reader_location'] ?: 'Main Gate'); ?></span></td>
                    <td class="muted"><?php echo e($row['scanned_by'] ?: '—'); ?></td>
                    <td><?php if ($repeated): ?><span class="scan-badge scan-badge-warn">Repeated ×<?php echo (int) $row['reads_24h']; ?></span><?php else: ?><?php echo (int) $row['reads_24h']; ?> read<?php echo (int) $row['reads_24h'] === 1 ? '' : 's'; ?><?php endif; ?></td>
                    <?php if ($params['tab'] === 'flagged'): ?><td><?php echo e($row['owner_name'] ?: '—'); ?></td><?php endif; ?>
                    <td class="cell-actions"><div class="row-actions">
                        <?php if (!empty($row['report_id'])): ?><a class="btn btn-outline btn-sm" href="<?php echo e(security_url($params, ['report' => (int) $row['report_id']])); ?>" data-report-open>View report</a><?php endif; ?>
                        <button type="button" class="btn-icon-quiet open-scan-editor" title="Edit scan log" aria-label="Edit scan log" data-id="<?php echo (int) $row['id']; ?>" data-time="<?php echo e(date('Y-m-d\\TH:i', strtotime($row['scanned_at']))); ?>" data-reader="<?php echo e($row['reader_location'] ?: 'Main Gate'); ?>" data-rfid="<?php echo e($row['rfid_number']); ?>" data-result="<?php echo e($row['result']); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4Z"/><path d="m13.5 6.5 4 4"/></svg></button>
                        <form method="post" action="<?php echo e(security_url($params)); ?>" onsubmit="return confirm('Delete this scan log?');"><input type="hidden" name="action" value="delete_scan"><input type="hidden" name="scan_id" value="<?php echo (int) $row['id']; ?>"><input type="hidden" name="return_query" value="<?php echo e($returnQuery); ?>"><button class="btn-icon-danger" type="submit" aria-label="Delete scan log" title="Delete scan log"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6m4-6v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg></button></form>
                    </div></td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php if ($params['tab'] === 'reports'): ?>
<form class="bulk-bar" id="bulk-reports" method="post" action="<?php echo e(security_url($params)); ?>" data-bulk-noun="report" hidden>
    <input type="hidden" name="action" value="bulk_reports"><input type="hidden" name="return_query" value="<?php echo e($returnQuery); ?>">
    <strong data-selected-count>0 selected</strong>
    <label><span class="visually-hidden">Bulk action</span><select name="bulk_op" required><option value="">Choose action…</option><option value="close">Close reports</option><option value="reopen">Reopen reports</option><option value="delete">Delete reports</option></select></label>
    <button type="submit">Apply</button>
    <button type="button" class="bulk-bar-clear" data-clear-selection>Clear</button>
</form>
<?php else: ?>
<form class="bulk-bar" id="bulk-scans" method="post" action="<?php echo e(security_url($params)); ?>" data-bulk-noun="scan log" hidden>
    <input type="hidden" name="action" value="bulk_delete_scans"><input type="hidden" name="bulk_op" value="delete"><input type="hidden" name="return_query" value="<?php echo e($returnQuery); ?>">
    <strong data-selected-count>0 selected</strong>
    <button type="submit" class="btn-danger">Delete selected</button>
    <button type="button" class="bulk-bar-clear" data-clear-selection>Clear</button>
</form>
<?php endif; ?>

<dialog class="record-editor-dialog" id="scan-editor" aria-labelledby="scan-editor-title"><form method="post" action="<?php echo e(security_url($params)); ?>" class="record-editor-form"><input type="hidden" name="action" value="update_scan"><input type="hidden" name="scan_id"><input type="hidden" name="return_query" value="<?php echo e($returnQuery); ?>"><h2 id="scan-editor-title">Edit scan log</h2><label>Date and time<input type="datetime-local" name="scanned_at" required></label><label>Reader location<input name="reader_location" maxlength="120"></label><label>RFID number<input name="rfid_number" maxlength="64" required></label><label>Result<select name="result"><option value="recognized">Recognized</option><option value="unrecognized">Unrecognized</option><option value="flagged">Flagged</option></select></label><div class="dialog-actions"><button type="button" class="btn btn-outline close-record-editor">Cancel</button><button type="submit">Save changes</button></div></form></dialog>

<div id="report-detail-root">
<?php if ($report):
    $reportAction = e(security_url($params, ['report' => $selectedReportId]));
    $isOpen = $report['status'] === 'open';
    $isLost = $report['report_type'] === 'lost_id';
    $reporterName = trim(($report['first_name'] ?? '') . ' ' . ($report['last_name'] ?? '')) ?: ($report['username'] ?? 'Deleted user');
    $reads = $cardActivity ? $cardActivity->fetch_all(MYSQLI_ASSOC) : [];
    $readsSince = $cardSummary ? (int) $cardSummary['total'] : 0;
    $flaggedSince = $cardSummary ? (int) $cardSummary['flagged'] : 0;
    [$cardStateLabel, $cardStateTone] = !empty($report['recovered_at']) ? ['Recovered', 'ok'] : (!empty($report['card_disabled']) ? ['Disabled', 'warn'] : ['Still active', 'exit']);
    $timelineRows = $timeline->fetch_all(MYSQLI_ASSOC);
    $readLabel = static fn(array $read): string => $read['result'] === 'recognized' ? ucfirst($read['direction'] ?? 'entry') : ucfirst($read['result']);
?>
<dialog class="report-sheet" id="report-detail-dialog" tabindex="-1" data-close-href="<?php echo e(security_url($params)); ?>" aria-labelledby="report-detail-title">
    <header class="report-sheet-head">
        <span class="report-type-icon report-type-<?php echo e($report['report_type']); ?>" aria-hidden="true"><?php echo $isLost ? '?' : '!'; ?></span>
        <div class="report-sheet-title">
            <h2 id="report-detail-title"><?php echo e(report_type_label($report['report_type'])); ?> <span>#<?php echo $selectedReportId; ?></span></h2>
            <p><span class="scan-badge <?php echo $isOpen ? 'scan-badge-error' : 'scan-badge-ok'; ?>"><?php echo $isOpen ? 'Open' : 'Resolved'; ?></span>Reported <?php echo e(friendly_time($report['created_at'])); ?></p>
        </div>
        <button type="button" class="user-manage-close" data-dialog-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
    </header>

    <div class="report-sheet-body">
        <?php if ($error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
        <?php if ($ok): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>
        <?php if (!$isOpen): ?>
            <p class="report-resolved-line"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 5 5L20 7"/></svg><span>Resolved<?php echo $report['resolved_by'] ? ' by <strong>' . e($report['resolved_by']) . '</strong>' : ''; ?><?php echo $report['resolved_at'] ? ' · ' . e(friendly_time($report['resolved_at'])) : ''; ?></span></p>
        <?php endif; ?>

        <div class="report-message">
            <?php echo user_avatar($report, 'user-avatar user-avatar-md'); ?>
            <div class="report-message-main">
                <div class="report-message-meta">
                    <strong><?php echo e($reporterName); ?></strong>
                    <?php if (!empty($report['reporter_id'])): ?>
                        <span>@<?php echo e($report['username']); ?><?php echo $report['department_course'] ? ' · ' . e($report['department_course']) : ''; ?></span>
                        <a href="users.php?id=<?php echo (int) $report['reporter_id']; ?>">View profile</a>
                    <?php else: ?><span>Account deleted</span><?php endif; ?>
                </div>
                <div class="report-bubble"><?php echo e($report['details']); ?></div>
                <?php if (!empty($report['reporter_id']) && ($otherReports > 0 || !empty($report['is_banned']))): ?>
                    <p class="report-message-note"><?php echo $otherReports > 0 ? 'Has filed ' . $otherReports . ' other report' . ($otherReports === 1 ? '' : 's') : ''; ?><?php echo $otherReports > 0 && !empty($report['is_banned']) ? ' · ' : ''; ?><?php echo !empty($report['is_banned']) ? '<span class="text-danger">Account is banned</span>' : ''; ?></p>
                <?php endif; ?>
            </div>
        </div>

        <dl class="report-facts">
            <div><dt>Card</dt><dd><?php echo !empty($report['rfid_number']) ? rfid_masked($report['rfid_number']) : 'Not given'; ?></dd></div>
            <?php if ($isLost): ?>
                <div><dt>Lost on</dt><dd><?php echo $report['lost_date'] ? e(date('M j, Y', strtotime($report['lost_date']))) : 'Not given'; ?></dd></div>
                <div><dt>Card status</dt><dd><span class="scan-badge scan-badge-<?php echo $cardStateTone; ?>"><?php echo $cardStateLabel; ?></span></dd></div>
                <?php if (!empty($report['replacement_rfid_number'])): ?><div><dt>New card</dt><dd><?php echo rfid_masked($report['replacement_rfid_number']); ?></dd></div><?php endif; ?>
            <?php elseif ($linkedScan): ?>
                <div><dt>Disputed scan</dt><dd><?php echo e(($linkedScan['reader_location'] ?: 'Main Gate') . ' · ' . $readLabel($linkedScan)); ?></dd></div>
                <div><dt>Scanned</dt><dd><?php echo e(date('M j, Y · g:i A', strtotime($linkedScan['scanned_at']))); ?></dd></div>
            <?php elseif (!empty($report['scan_id'])): ?>
                <div><dt>Disputed scan</dt><dd class="muted">Scan record was deleted</dd></div>
            <?php endif; ?>
        </dl>

        <?php if ($isLost && $readsSince > 0 && $reads): ?>
            <details class="report-callout report-callout-danger">
                <summary>
                    <span class="report-callout-icon" aria-hidden="true">!</span>
                    <span><strong>This card was scanned <?php echo $readsSince; ?> time<?php echo $readsSince === 1 ? '' : 's'; ?> after it was reported missing</strong><small>Last seen at <?php echo e(($reads[0]['reader_location'] ?: 'Main Gate') . ' · ' . friendly_time($reads[0]['scanned_at'])); ?><?php echo $flaggedSince > 0 ? ' · ' . $flaggedSince . ' flagged' : ''; ?></small></span>
                    <span class="report-callout-toggle">Show</span>
                </summary>
                <ul class="mini-list"><?php foreach ($reads as $read): ?><li><span class="scan-badge <?php echo $read['result'] === 'recognized' ? 'scan-badge-entry' : 'scan-badge-error'; ?>"><?php echo e($readLabel($read)); ?></span><span><?php echo e($read['reader_location'] ?: 'Main Gate'); ?></span><time><?php echo e(friendly_time($read['scanned_at'])); ?></time></li><?php endforeach; ?></ul>
            </details>
        <?php elseif ($isLost && !empty($report['rfid_number'])): ?>
            <p class="report-callout report-callout-calm"><span class="report-callout-icon" aria-hidden="true">✓</span>No scans of this card since it was reported.</p>
        <?php elseif ($reads): ?>
            <details class="report-callout">
                <summary><span><strong>Recent reads of this card</strong><small>Last seen at <?php echo e(($reads[0]['reader_location'] ?: 'Main Gate') . ' · ' . friendly_time($reads[0]['scanned_at'])); ?></small></span><span class="report-callout-toggle">Show</span></summary>
                <ul class="mini-list"><?php foreach ($reads as $read): ?><li><span class="scan-badge <?php echo $read['result'] === 'recognized' ? (($read['direction'] ?? 'entry') === 'exit' ? 'scan-badge-exit' : 'scan-badge-entry') : 'scan-badge-error'; ?>"><?php echo e($readLabel($read)); ?></span><span><?php echo e($read['reader_location'] ?: 'Main Gate'); ?></span><time><?php echo e(friendly_time($read['scanned_at'])); ?></time></li><?php endforeach; ?></ul>
            </details>
        <?php endif; ?>

        <form id="report-edit-form" class="report-edit-panel" method="post" action="<?php echo $reportAction; ?>" hidden>
            <input type="hidden" name="action" value="update_report"><input type="hidden" name="report_id" value="<?php echo $selectedReportId; ?>"><input type="hidden" name="return_query" value="<?php echo e($returnQuery); ?>">
            <p class="report-section-label">Correct the report</p>
            <label for="edit-report-details">What the user reported</label>
            <textarea id="edit-report-details" name="details" rows="4" maxlength="2000" required><?php echo e($report['details']); ?></textarea>
            <div class="report-edit-row">
                <div><label for="edit-report-card">Card number</label><input id="edit-report-card" name="rfid_number" maxlength="64" value="<?php echo e($report['rfid_number'] ?? ''); ?>"></div>
                <?php if ($isLost): ?><div><label for="edit-report-date">Lost on</label><input id="edit-report-date" name="lost_date" type="date" value="<?php echo e($report['lost_date'] ?? ''); ?>"></div><?php endif; ?>
            </div>
            <div class="report-edit-actions"><button type="button" class="btn-outline" data-edit-cancel>Cancel</button><button type="submit">Save changes</button></div>
        </form>

        <form id="report-status-form" class="report-note-form" method="post" action="<?php echo $reportAction; ?>">
            <input type="hidden" name="report_id" value="<?php echo $selectedReportId; ?>"><input type="hidden" name="return_query" value="<?php echo e($returnQuery); ?>"><input type="hidden" name="status" value="<?php echo $isOpen ? 'resolved' : 'open'; ?>">
            <label for="report-note">Admin note <span class="optional">Only admins can see this</span></label>
            <textarea id="report-note" name="admin_note" rows="2" maxlength="2000" placeholder="<?php echo $isOpen ? 'What did you do? e.g. Returned the card to its owner at the guard house.' : 'Add context for other admins'; ?>"><?php echo e($report['admin_note'] ?? ''); ?></textarea>
        </form>

        <details class="report-history">
            <summary>Activity <span><?php echo count($timelineRows) + 1; ?></span></summary>
            <ol class="timeline">
                <?php foreach ($timelineRows as $entry): ?>
                    <li><span class="timeline-dot"></span><div><strong><?php echo e($timelineLabel($entry)); ?></strong><small><?php echo e(($entry['username'] ?: 'An administrator') . ' · ' . friendly_time($entry['created_at'])); ?></small></div></li>
                <?php endforeach; ?>
                <li><span class="timeline-dot timeline-dot-start"></span><div><strong>Report submitted</strong><small><?php echo e($reporterName . ' · ' . friendly_time($report['created_at'])); ?></small></div></li>
            </ol>
        </details>
    </div>

    <footer class="report-sheet-foot">
        <button type="submit" form="report-delete-form" class="btn-link-danger">Delete</button>
        <div class="report-sheet-actions">
            <button type="button" class="btn-outline" data-edit-toggle>Edit</button>
            <button type="submit" form="report-status-form" name="action" value="save_report_note" class="btn-outline">Save note</button>
            <button type="submit" form="report-status-form" name="action" value="set_report_status" class="<?php echo $isOpen ? 'report-primary-close' : 'btn-outline'; ?>"><?php echo $isOpen ? 'Close report' : 'Reopen report'; ?></button>
        </div>
    </footer>
    <form id="report-delete-form" method="post" action="<?php echo $reportAction; ?>" hidden onsubmit="return confirm('Permanently delete report #<?php echo $selectedReportId; ?>? This cannot be undone.');">
        <input type="hidden" name="action" value="delete_report"><input type="hidden" name="report_id" value="<?php echo $selectedReportId; ?>"><input type="hidden" name="return_query" value="<?php echo e($returnQuery); ?>">
    </form>
</dialog>
<?php endif; ?>
</div>
<script>
(() => {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    const addCsrf = (container) => {
        if (!csrf || !container) return;
        container.querySelectorAll('form').forEach((form) => {
            if ((form.getAttribute('method') || '').toLowerCase() !== 'post' || form.querySelector('input[name="_csrf"]')) return;
            const input = document.createElement('input');
            input.type = 'hidden'; input.name = '_csrf'; input.value = csrf;
            form.appendChild(input);
        });
    };

    function setupReportDialog() {
        const dialog = document.getElementById('report-detail-dialog');
        if (!dialog) return;
        addCsrf(document.getElementById('report-detail-root'));
        dialog.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => dialog.close()));
        dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
        const editPanel = dialog.querySelector('#report-edit-form');
        const editToggle = dialog.querySelector('[data-edit-toggle]');
        if (editPanel && editToggle) {
            const setEditing = (editing) => {
                editPanel.hidden = !editing;
                editToggle.textContent = editing ? 'Stop editing' : 'Edit';
                editToggle.setAttribute('aria-expanded', String(editing));
                if (editing) {
                    editPanel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                    editPanel.querySelector('textarea')?.focus({ preventScroll: true });
                }
            };
            editToggle.addEventListener('click', () => setEditing(editPanel.hidden));
            dialog.querySelector('[data-edit-cancel]')?.addEventListener('click', () => setEditing(false));
        }
        dialog.addEventListener('close', () => {
            if (!dialog.isConnected) return;
            history.replaceState({}, '', dialog.dataset.closeHref || 'security.php');
            document.querySelectorAll('.security-row.is-current').forEach((row) => row.classList.remove('is-current'));
        });
        if (!dialog.open) {
            dialog.showModal();
            dialog.focus();
        }
    }

    function setupBoard() {
        const bulkForm = document.querySelector('.bulk-bar[data-bulk-noun]');
        const boxes = [...document.querySelectorAll('.row-select')];
        const selectAll = document.querySelector('[data-select-all]');
        if (bulkForm) {
            const counter = bulkForm.querySelector('[data-selected-count]');
            const sync = () => {
                const selected = boxes.filter((box) => box.checked).length;
                bulkForm.hidden = selected === 0;
                counter.textContent = `${selected} selected`;
                if (selectAll) {
                    selectAll.checked = selected > 0 && selected === boxes.length;
                    selectAll.indeterminate = selected > 0 && selected < boxes.length;
                }
                boxes.forEach((box) => box.closest('tr').classList.toggle('is-selected', box.checked));
            };
            boxes.forEach((box) => box.addEventListener('change', sync));
            selectAll?.addEventListener('change', () => { boxes.forEach((box) => { box.checked = selectAll.checked; }); sync(); });
            bulkForm.querySelector('[data-clear-selection]').addEventListener('click', () => { boxes.forEach((box) => { box.checked = false; }); sync(); });
            bulkForm.addEventListener('submit', (event) => {
                const operation = bulkForm.elements.bulk_op?.value;
                const selected = boxes.filter((box) => box.checked).length;
                const noun = `${bulkForm.dataset.bulkNoun}${selected === 1 ? '' : 's'}`;
                if (operation === 'delete' && !confirm(`Permanently delete ${selected} ${noun}? This cannot be undone.`)) event.preventDefault();
            });
            sync();
        }
        document.querySelectorAll('[data-auto-submit]').forEach((select) => select.addEventListener('change', () => select.form.requestSubmit()));

        const scanEditor = document.getElementById('scan-editor');
        if (scanEditor) {
            const form = scanEditor.querySelector('form');
            document.querySelectorAll('.open-scan-editor').forEach((button) => button.addEventListener('click', () => {
                form.elements.scan_id.value = button.dataset.id;
                form.elements.scanned_at.value = button.dataset.time;
                form.elements.reader_location.value = button.dataset.reader;
                form.elements.rfid_number.value = button.dataset.rfid;
                form.elements.result.value = button.dataset.result;
                scanEditor.showModal();
            }));
            scanEditor.querySelector('.close-record-editor').addEventListener('click', () => scanEditor.close());
            scanEditor.addEventListener('click', (event) => { if (event.target === scanEditor) scanEditor.close(); });
        }
    }

    // Opening a report swaps in just the detail dialog, so the list and filters stay where they were.
    if (!window.campusSecurityPageReady) {
        window.campusSecurityPageReady = true;
        document.addEventListener('click', async (event) => {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            const link = event.target.closest('a[data-report-open]');
            const row = link ? null : event.target.closest('tr[data-report-href]');
            if (!link && !row) return;
            if (row && event.target.closest('a, button, input, label, select, textarea')) return;
            const root = document.getElementById('report-detail-root');
            if (!root) return;
            event.preventDefault();
            const href = new URL(link ? link.getAttribute('href') : row.dataset.reportHref, location.href).href;
            const sourceRow = link ? link.closest('tr') : row;
            sourceRow?.classList.add('is-loading');
            try {
                const response = await fetch(href, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' } });
                if (!response.ok) throw new Error(String(response.status));
                const nextDocument = new DOMParser().parseFromString(await response.text(), 'text/html');
                const nextRoot = nextDocument.getElementById('report-detail-root');
                if (!nextRoot || !nextRoot.querySelector('dialog')) throw new Error('missing dialog');
                document.getElementById('report-detail-dialog')?.close();
                root.replaceChildren(...nextRoot.childNodes);
                document.querySelectorAll('.security-row.is-current').forEach((current) => current.classList.remove('is-current'));
                if (sourceRow?.dataset.reportHref) sourceRow.classList.add('is-current');
                history.pushState({}, '', href);
                setupReportDialog();
            } catch (_) {
                location.assign(href);
            } finally {
                sourceRow?.classList.remove('is-loading');
            }
        });
    }

    setupBoard();
    setupReportDialog();
})();
</script>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
