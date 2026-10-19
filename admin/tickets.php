<?php
// Tickets inbox: concerns sent by students and employees to an office. Security and DRRM staff see their own
// office's tickets; Admins see the Admin office by default and can switch to the others.
require_once __DIR__ . '/../includes/init.php';
require_admin();

$adminId = (int) current_admin()['id'];
$teams = ticket_teams_for_staff();
if (!$teams) {
    http_response_code(403);
    exit('Your role has no tickets inbox.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ticket = ticket_find($conn, (int) ($_POST['ticket_id'] ?? 0));
    if (!$ticket || !in_array($ticket['team'], $teams, true)) {
        flash('error', 'That ticket isn\'t in your inbox.');
        redirect('tickets.php');
    }
    $back = 'tickets.php?team=' . urlencode($ticket['team']) . '&id=' . (int) $ticket['id'];
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'reply') {
        $problem = ticket_reply($conn, $ticket, 'staff', $adminId, (string) ($_POST['body'] ?? ''));
        if (!$problem && isset(TICKET_STATUSES[$_POST['status'] ?? ''])) $problem = ticket_set_status($conn, ticket_find($conn, (int) $ticket['id']), (string) $_POST['status'], $adminId);
        if (!$problem) admin_audit_log($conn, 'ticket_replied', 'support_ticket', (int) $ticket['id'], ['team' => $ticket['team']]);
        flash($problem ? 'error' : 'ok', $problem ?: 'Reply sent. ' . (trim($ticket['first_name']) ?: 'The sender') . ' will get a notification.');
    } elseif ($action === 'status') {
        $problem = ticket_set_status($conn, $ticket, (string) ($_POST['status'] ?? ''), $adminId);
        if (!$problem) admin_audit_log($conn, 'ticket_status_changed', 'support_ticket', (int) $ticket['id'], ['from' => $ticket['status'], 'to' => (string) $_POST['status']]);
        flash($problem ? 'error' : 'ok', $problem ?: 'Status updated.');
    }
    redirect($back);
}

$team = in_array($_GET['team'] ?? '', $teams, true) ? (string) $_GET['team'] : (ticket_home_team() ?? $teams[0]);
$statusFilter = in_array($_GET['status'] ?? '', ['open', 'in_progress', 'resolved', 'all'], true) ? (string) $_GET['status'] : 'active';
$search = trim((string) ($_GET['q'] ?? ''));

// Counts for the tabs.
$counts = ['active' => 0, 'open' => 0, 'in_progress' => 0, 'resolved' => 0, 'all' => 0];
$countStmt = $conn->prepare('SELECT status, COUNT(*) AS n FROM support_tickets WHERE team = ? GROUP BY status');
$countStmt->bind_param('s', $team);
$countStmt->execute();
foreach ($countStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
    $counts[$row['status']] = (int) $row['n'];
    $counts['all'] += (int) $row['n'];
}
$countStmt->close();
$counts['active'] = $counts['open'] + $counts['in_progress'];
$teamWaiting = [];
foreach ($teams as $key) {
    $w = $conn->prepare("SELECT COUNT(*) FROM support_tickets WHERE team = ? AND (status = 'open' OR (staff_unread = 1 AND status <> 'resolved'))");
    $w->bind_param('s', $key);
    $w->execute();
    $teamWaiting[$key] = (int) $w->get_result()->fetch_row()[0];
    $w->close();
}

$where = 't.team = ?';
$types = 's';
$params = [$team];
if ($statusFilter === 'active') $where .= " AND t.status IN ('open', 'in_progress')";
elseif ($statusFilter !== 'all') { $where .= ' AND t.status = ?'; $types .= 's'; $params[] = $statusFilter; }
if ($search !== '') {
    $where .= ' AND (t.subject LIKE ? OR t.message LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR u.id_number LIKE ? OR t.id = ?)';
    $like = '%' . $search . '%';
    $types .= 'sssssi';
    array_push($params, $like, $like, $like, $like, $like, (int) $search);
}
$list = $conn->prepare("SELECT t.*, u.first_name, u.last_name, u.username, u.id_number FROM support_tickets t JOIN users u ON u.id = t.user_id WHERE {$where}
    ORDER BY (t.status = 'open') DESC, t.staff_unread DESC, t.updated_at DESC, t.id DESC LIMIT 200");
$list->bind_param($types, ...$params);
$list->execute();
$tickets = $list->get_result()->fetch_all(MYSQLI_ASSOC);
$list->close();

$selected = null;
$selectedId = (int) ($_GET['id'] ?? 0);
if ($selectedId) {
    $selected = ticket_find($conn, $selectedId);
    if ($selected && !in_array($selected['team'], $teams, true)) $selected = null;
    if ($selected && $selected['staff_unread']) {
        $read = $conn->prepare('UPDATE support_tickets SET staff_unread = 0 WHERE id = ?');
        $read->bind_param('i', $selectedId);
        $read->execute();
        $read->close();
    }
}

$error = flash('error');
$ok = flash('ok');
$link = static fn(array $changes): string => 'tickets.php?' . http_build_query(array_filter(array_merge(['team' => $team, 'status' => $statusFilter === 'active' ? null : $statusFilter, 'q' => $search ?: null], $changes), static fn($v) => $v !== null && $v !== ''));
$activeNav = 'tickets';
$pageTitle = 'Tickets | Campus Presense';
$pageHeading = 'Tickets';
require __DIR__ . '/../includes/admin_layout_start.php';
?>
<div class="dashboard-head">
    <div><h2>Tickets</h2><p class="page-subtitle">Concerns students and employees sent to <?php echo count($teams) > 1 ? 'the campus offices' : e(TICKET_TEAMS[$teams[0]]['label']); ?></p></div>
</div>
<?php if ($error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($ok): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>

<?php if (count($teams) > 1): ?>
<nav class="ticket-teams" aria-label="Office">
    <?php foreach ($teams as $key): ?>
    <a href="<?php echo e($link(['team' => $key, 'id' => null])); ?>" class="ticket-team-tab<?php echo $key === $team ? ' is-active' : ''; ?>" style="--team:<?php echo e(TICKET_TEAMS[$key]['color']); ?>" data-ajax-link><?php echo e(TICKET_TEAMS[$key]['label']); ?><?php if ($teamWaiting[$key]): ?><b><?php echo $teamWaiting[$key]; ?></b><?php endif; ?></a>
    <?php endforeach; ?>
</nav>
<?php endif; ?>

<div class="ticket-layout<?php echo $selected ? ' has-selection' : ''; ?>" data-ajax-region>
    <section class="card ticket-inbox" aria-label="Tickets">
        <div class="ticket-inbox-head">
            <nav class="ticket-filters" aria-label="Status">
                <?php foreach (['active' => 'Active', 'open' => 'Open', 'in_progress' => 'In progress', 'resolved' => 'Resolved', 'all' => 'All'] as $key => $label): ?>
                <a href="<?php echo e($link(['status' => $key === 'active' ? null : $key, 'id' => null])); ?>" class="ticket-filter<?php echo $statusFilter === $key ? ' is-active' : ''; ?>" data-ajax-link><?php echo e($label); ?> <span><?php echo $counts[$key]; ?></span></a>
                <?php endforeach; ?>
            </nav>
            <form class="history-search ticket-search" method="get" action="tickets.php" role="search">
                <input type="hidden" name="team" value="<?php echo e($team); ?>"><?php if ($statusFilter !== 'active'): ?><input type="hidden" name="status" value="<?php echo e($statusFilter); ?>"><?php endif; ?>
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg>
                <label class="visually-hidden" for="ticket-q">Search tickets</label><input id="ticket-q" type="search" name="q" value="<?php echo e($search); ?>" placeholder="Search subject, name, ID or #">
            </form>
        </div>
        <?php if (!$tickets): ?>
        <div class="ticket-none"><strong><?php echo $search !== '' ? 'No tickets match your search' : 'No tickets here'; ?></strong><span><?php echo $statusFilter === 'active' ? 'New concerns sent to ' . e(TICKET_TEAMS[$team]['label']) . ' will appear here.' : 'Try another status.'; ?></span></div>
        <?php else: ?>
        <ul class="ticket-rows">
            <?php foreach ($tickets as $row): $status = TICKET_STATUSES[$row['status']] ?? TICKET_STATUSES['open']; $name = trim($row['first_name'] . ' ' . $row['last_name']) ?: $row['username']; ?>
            <li><a class="ticket-row<?php echo $selected && (int) $selected['id'] === (int) $row['id'] ? ' is-selected' : ''; ?><?php echo $row['status'] === 'open' || $row['staff_unread'] ? ' is-unread' : ''; ?>" href="<?php echo e($link(['id' => (int) $row['id']])); ?>" data-ajax-link>
                <span class="ticket-row-top"><strong><?php echo e($row['subject']); ?></strong><time datetime="<?php echo e(date('c', strtotime($row['updated_at']))); ?>"><?php echo e(time_ago($row['updated_at'])); ?></time></span>
                <span class="ticket-row-meta"><?php echo e($name); ?> · <?php echo e(TICKET_CATEGORIES[$row['team']][$row['category']] ?? 'Concern'); ?> · #<?php echo (int) $row['id']; ?></span>
                <span class="ticket-row-bottom"><span class="pill tone-<?php echo e($status['tone']); ?>"><?php echo e($status['label']); ?></span><?php if ($row['staff_unread']): ?><span class="ticket-new">New reply</span><?php endif; ?></span>
            </a></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>

    <section class="card ticket-detail" aria-label="Ticket">
        <?php if (!$selected): ?>
        <div class="ticket-none"><strong>Choose a ticket</strong><span>Its messages and reply box show here.</span></div>
        <?php else: $status = TICKET_STATUSES[$selected['status']] ?? TICKET_STATUSES['open']; $name = trim($selected['first_name'] . ' ' . $selected['last_name']) ?: $selected['username']; ?>
        <header class="ticket-detail-head">
            <a class="ticket-back" href="<?php echo e($link(['id' => null])); ?>" data-ajax-link>← All tickets</a>
            <h3><?php echo e($selected['subject']); ?></h3>
            <p><span class="pill tone-<?php echo e($status['tone']); ?>"><?php echo e($status['label']); ?></span> #<?php echo (int) $selected['id']; ?> · <?php echo e(TICKET_CATEGORIES[$selected['team']][$selected['category']] ?? 'Concern'); ?> · sent <?php echo e(date('M j, Y g:i A', strtotime($selected['created_at']))); ?></p>
            <p class="ticket-sender"><strong><?php echo e($name); ?></strong> · <?php echo e(ucfirst((string) $selected['account_role'])); ?><?php echo $selected['id_number'] ? ' · ' . e($selected['id_number']) : ''; ?><?php echo $selected['department_course'] ? ' · ' . e($selected['department_course']) : ''; ?></p>
        </header>
        <ol class="ticket-thread">
            <?php foreach (ticket_thread($conn, $selected) as $message): ?>
            <li class="ticket-message is-<?php echo $message['from'] === 'staff' ? 'user' : 'staff'; ?>">
                <div class="ticket-bubble"><span class="ticket-author"><?php echo e($message['name']); ?> · <time datetime="<?php echo e(date('c', strtotime($message['at']))); ?>"><?php echo e(date('M j, g:i A', strtotime($message['at']))); ?></time></span><p><?php echo nl2br(e($message['body'])); ?></p></div>
            </li>
            <?php endforeach; ?>
        </ol>
        <form class="ticket-staff-reply" method="post" action="tickets.php">
            <input type="hidden" name="ticket_id" value="<?php echo (int) $selected['id']; ?>">
            <label for="ticket-reply-body">Reply to <?php echo e(trim($selected['first_name']) ?: 'the sender'); ?></label>
            <textarea id="ticket-reply-body" name="body" rows="3" maxlength="3000" placeholder="Your reply is sent to them as a notification"></textarea>
            <div class="ticket-staff-actions">
                <label class="ticket-status-pick"><span>Status</span>
                    <select name="status"><?php foreach (TICKET_STATUSES as $key => $s): ?><option value="<?php echo e($key); ?>"<?php echo $key === $selected['status'] ? ' selected' : ''; ?>><?php echo e($s['label']); ?></option><?php endforeach; ?></select>
                </label>
                <button type="submit" name="action" value="status" class="btn-outline btn-sm" formnovalidate>Update status only</button>
                <button type="submit" name="action" value="reply" class="btn-sm">Send reply</button>
            </div>
        </form>
        <?php endif; ?>
    </section>
</div>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
