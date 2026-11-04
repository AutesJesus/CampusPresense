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
    if ($action === 'reply' || $action === 'reply_resolve') {
        $problem = ticket_reply($conn, $ticket, 'staff', $adminId, (string) ($_POST['body'] ?? ''));
        $newStatus = $action === 'reply_resolve' ? 'resolved' : (string) ($_POST['status'] ?? '');
        if (!$problem && isset(TICKET_STATUSES[$newStatus])) $problem = ticket_set_status($conn, ticket_find($conn, (int) $ticket['id']), $newStatus, $adminId);
        if (!$problem) admin_audit_log($conn, 'ticket_replied', 'support_ticket', (int) $ticket['id'], ['team' => $ticket['team']]);
        flash($problem ? 'error' : 'ok', $problem ?: 'Reply sent. ' . (trim($ticket['first_name']) ?: 'The sender') . ' will get a notification.');
    } elseif ($action === 'delete') {
        ticket_delete($conn, $ticket);
        admin_audit_log($conn, 'ticket_deleted', 'support_ticket', (int) $ticket['id'], ['team' => $ticket['team'], 'subject' => mb_substr((string) $ticket['subject'], 0, 120)]);
        flash('ok', 'Ticket #' . (int) $ticket['id'] . ' deleted.');
        redirect('tickets.php?team=' . urlencode($ticket['team']));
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
$pageTitle = 'Tickets | Campus Presence';
$pageHeading = 'Tickets';
require __DIR__ . '/../includes/admin_layout_start.php';
?>
<div class="dashboard-head">
    <div><h2>Tickets</h2><p class="page-subtitle">Concerns students and employees sent to <?php echo count($teams) > 1 ? 'the campus offices' : e(TICKET_TEAMS[$teams[0]]['label']); ?></p></div>
</div>
<?php if ($error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($ok): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>

<?php $officeStats = ticket_office_stats($conn, $team); $teamInfo = TICKET_TEAMS[$team]; ?>
<?php if (count($teams) > 1): ?>
<nav class="ticket-offices" aria-label="Office">
    <?php foreach ($teams as $key): $info = TICKET_TEAMS[$key]; ?>
    <a href="<?php echo e($link(['team' => $key, 'id' => null, 'status' => null, 'q' => null])); ?>" class="ticket-office<?php echo $key === $team ? ' is-active' : ''; ?>" style="--team:<?php echo e($info['color']); ?>"<?php echo $key === $team ? ' aria-current="page"' : ''; ?> data-ajax-link>
        <span class="ticket-office-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><?php echo TICKET_TEAM_ICONS[$key]; ?></svg></span>
        <span class="ticket-office-text"><strong><?php echo e($info['label']); ?></strong><small><?php echo $teamWaiting[$key] ? $teamWaiting[$key] . ' waiting' : 'All caught up'; ?></small></span>
        <?php if ($teamWaiting[$key]): ?><b class="ticket-office-count"><?php echo $teamWaiting[$key]; ?></b><?php endif; ?>
    </a>
    <?php endforeach; ?>
</nav>
<?php endif; ?>

<section class="ticket-stats" aria-label="<?php echo e($teamInfo['label']); ?> inbox at a glance" style="--team:<?php echo e($teamInfo['color']); ?>">
    <div class="ticket-stat"><span class="ticket-stat-dot tone-warn" aria-hidden="true"></span><small>Open</small><strong><?php echo $counts['open']; ?></strong></div>
    <div class="ticket-stat"><span class="ticket-stat-dot tone-info" aria-hidden="true"></span><small>In progress</small><strong><?php echo $counts['in_progress']; ?></strong></div>
    <div class="ticket-stat"><span class="ticket-stat-dot tone-ok" aria-hidden="true"></span><small>Resolved this week</small><strong><?php echo $officeStats['resolvedWeek']; ?></strong></div>
    <div class="ticket-stat" title="Average time from a concern being sent to the first staff reply, last 30 days"><small>Avg. first reply</small><strong><?php echo e(ticket_duration_text($officeStats['firstReply'])); ?></strong></div>
    <div class="ticket-stat<?php echo ($officeStats['longestWait'] ?? 0) > 1440 ? ' is-late' : ''; ?>" title="How long the oldest unanswered concern has been waiting"><small>Longest waiting</small><strong><?php echo e(ticket_duration_text($officeStats['longestWait'])); ?></strong></div>
</section>

<div class="ticket-layout<?php echo $selected ? ' has-selection' : ''; ?><?php echo !$tickets && !$selected ? ' is-empty' : ''; ?>" data-ajax-region>
    <section class="card ticket-inbox" aria-label="Tickets">
        <form class="ticket-inbox-head" method="get" action="tickets.php" role="search">
            <input type="hidden" name="team" value="<?php echo e($team); ?>">
            <div class="history-search ticket-search">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg>
                <label class="visually-hidden" for="ticket-q">Search tickets</label><input id="ticket-q" type="search" name="q" value="<?php echo e($search); ?>" placeholder="Search subject, name, ID or #">
            </div>
            <label class="visually-hidden" for="ticket-status">Status</label>
            <select id="ticket-status" name="status" class="ticket-status-select" onchange="this.form.requestSubmit()">
                <?php foreach (['active' => 'Active', 'open' => 'Open', 'in_progress' => 'In progress', 'resolved' => 'Resolved', 'all' => 'All'] as $key => $label): ?>
                <option value="<?php echo $key === 'active' ? '' : e($key); ?>"<?php echo $statusFilter === $key ? ' selected' : ''; ?>><?php echo e($label); ?> (<?php echo $counts[$key]; ?>)</option>
                <?php endforeach; ?>
            </select>
        </form>
        <?php if (!$tickets): ?>
        <div class="ticket-none">
            <span class="ticket-none-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/></svg></span>
            <strong><?php echo $search !== '' ? 'No tickets match your search' : ($statusFilter === 'active' ? 'Inbox zero' : 'Nothing here'); ?></strong>
            <span><?php echo $search !== '' ? 'Try a name, student number or ticket #.' : ($statusFilter === 'active' ? 'No concerns are waiting for ' . e($teamInfo['label']) . '. New ones appear here and in your notification bell.' : 'Try another status.'); ?></span>
        </div>
        <?php else: ?>
        <ul class="ticket-rows">
            <?php foreach ($tickets as $row): $status = TICKET_STATUSES[$row['status']] ?? TICKET_STATUSES['open']; $name = trim($row['first_name'] . ' ' . $row['last_name']) ?: $row['username'];
                $initials = strtoupper(mb_substr((string) $row['first_name'], 0, 1) . mb_substr((string) $row['last_name'], 0, 1)) ?: '?'; ?>
            <li><a class="ticket-row<?php echo $selected && (int) $selected['id'] === (int) $row['id'] ? ' is-selected' : ''; ?><?php echo $row['status'] === 'open' || $row['staff_unread'] ? ' is-unread' : ''; ?>" href="<?php echo e($link(['id' => (int) $row['id']])); ?>" data-ajax-link>
                <span class="ticket-row-avatar" aria-hidden="true"><?php echo e($initials); ?></span>
                <span class="ticket-row-body">
                    <span class="ticket-row-top"><strong><?php echo e($name); ?></strong><time datetime="<?php echo e(date('c', strtotime($row['updated_at']))); ?>"><?php echo e(time_ago($row['updated_at'])); ?></time></span>
                    <span class="ticket-row-subject"><?php echo e($row['subject']); ?></span>
                    <span class="ticket-row-snippet"><?php echo e(mb_strimwidth(preg_replace('/\s+/u', ' ', (string) $row['message']), 0, 90, '…')); ?></span>
                    <span class="ticket-row-bottom"><span class="pill tone-<?php echo e($status['tone']); ?>"><?php echo e($status['label']); ?></span><span class="ticket-row-cat"><?php echo e(TICKET_CATEGORIES[$row['team']][$row['category']] ?? 'Concern'); ?> · #<?php echo (int) $row['id']; ?></span><?php if ($row['staff_unread']): ?><span class="ticket-new">New reply</span><?php endif; ?></span>
                </span>
            </a></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>

    <section class="card ticket-detail" aria-label="Ticket">
        <?php if (!$selected): ?>
        <div class="ticket-none"><span class="ticket-none-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></span><strong>Choose a ticket</strong><span>Its messages, the sender and a reply box show here.</span></div>
        <?php else: $status = TICKET_STATUSES[$selected['status']] ?? TICKET_STATUSES['open']; $name = trim($selected['first_name'] . ' ' . $selected['last_name']) ?: $selected['username'];
            $initials = strtoupper(mb_substr((string) $selected['first_name'], 0, 1) . mb_substr((string) $selected['last_name'], 0, 1)) ?: '?';
            $first = trim((string) $selected['first_name']) ?: 'there';
            $quickReplies = [
                'Received' => "Hi {$first}, thanks for letting us know. We received your concern and are looking into it.",
                'Need details' => "Hi {$first}, could you tell us more? When and where did this happen, and is there anything else we should know?",
                'Visit office' => "Hi {$first}, please visit the " . TICKET_TEAMS[$selected['team']]['label'] . ' office during office hours (8 AM–5 PM) so we can help you in person.',
                'Resolved' => "Hi {$first}, this has been taken care of. Thank you for reporting it! Send a new concern if anything else comes up.",
            ]; ?>
        <header class="ticket-detail-head">
            <a class="ticket-back" href="<?php echo e($link(['id' => null])); ?>" data-ajax-link>← All tickets</a>
            <div class="ticket-detail-title">
                <h3><?php echo e($selected['subject']); ?></h3>
                <p><span class="pill tone-<?php echo e($status['tone']); ?>"><?php echo e($status['label']); ?></span><span>#<?php echo (int) $selected['id']; ?></span><span><?php echo e(TICKET_CATEGORIES[$selected['team']][$selected['category']] ?? 'Concern'); ?></span><span>sent <?php echo e(date('M j, g:i A', strtotime($selected['created_at']))); ?></span></p>
            </div>
            <form class="ticket-status-steps" method="post" action="tickets.php" aria-label="Status">
                <input type="hidden" name="ticket_id" value="<?php echo (int) $selected['id']; ?>"><input type="hidden" name="action" value="status">
                <?php foreach (TICKET_STATUSES as $key => $s): ?>
                <button type="submit" name="status" value="<?php echo e($key); ?>" class="ticket-step tone-<?php echo e($s['tone']); ?><?php echo $key === $selected['status'] ? ' is-current' : ''; ?>"<?php echo $key === $selected['status'] ? ' aria-current="step" disabled' : ''; ?>><?php echo e($s['label']); ?></button>
                <?php endforeach; ?>
            </form>
        </header>
        <div class="ticket-sender-card">
            <span class="ticket-avatar" aria-hidden="true"><?php echo e($initials); ?></span>
            <span class="ticket-sender-info"><strong><?php echo e($name); ?></strong><small><?php echo e(ucfirst((string) $selected['account_role'])); ?><?php echo $selected['id_number'] ? ' · ' . e($selected['id_number']) : ''; ?><?php echo $selected['department_course'] ? ' · ' . e($selected['department_course']) : ''; ?></small></span>
            <form method="post" action="tickets.php" class="ticket-delete" data-confirm="Delete ticket #<?php echo (int) $selected['id']; ?> and its whole conversation? This can't be undone."><input type="hidden" name="ticket_id" value="<?php echo (int) $selected['id']; ?>"><input type="hidden" name="action" value="delete"><button type="submit" class="btn-outline btn-sm ticket-delete-button" title="Delete this ticket"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>Delete</button></form>
            <?php if (admin_can('users.view')): ?><a class="btn btn-outline btn-sm" href="users.php?q=<?php echo urlencode((string) ($selected['id_number'] ?: $selected['username'])); ?>">View account</a><?php endif; ?>
        </div>
        <ol class="ticket-thread">
            <?php foreach (ticket_thread($conn, $selected) as $message): ?>
            <li class="ticket-message is-<?php echo $message['from'] === 'staff' ? 'user' : 'staff'; ?>">
                <div class="ticket-bubble"><span class="ticket-author"><?php echo e($message['name']); ?> · <time datetime="<?php echo e(date('c', strtotime($message['at']))); ?>"><?php echo e(date('M j, g:i A', strtotime($message['at']))); ?></time></span><p><?php echo nl2br(e($message['body'])); ?></p></div>
            </li>
            <?php endforeach; ?>
        </ol>
        <form class="ticket-staff-reply" method="post" action="tickets.php" data-ticket-reply>
            <input type="hidden" name="ticket_id" value="<?php echo (int) $selected['id']; ?>">
            <div class="ticket-quick" role="group" aria-label="Quick replies">
                <span>Quick reply:</span>
                <?php foreach ($quickReplies as $label => $text): ?><button type="button" class="ticket-quick-chip" data-quick-reply="<?php echo e($text); ?>"><?php echo e($label); ?></button><?php endforeach; ?>
            </div>
            <label class="visually-hidden" for="ticket-reply-body">Reply to <?php echo e($first); ?></label>
            <textarea id="ticket-reply-body" name="body" rows="3" maxlength="3000" required placeholder="Write a reply to <?php echo e($first); ?>. They get it as a notification on their phone."></textarea>
            <div class="ticket-staff-actions">
                <small class="muted">Ctrl + Enter to send</small>
                <?php if ($selected['status'] !== 'resolved'): ?><button type="submit" name="action" value="reply_resolve" class="btn-outline btn-sm">Send &amp; mark resolved</button><?php endif; ?>
                <button type="submit" name="action" value="reply" class="btn-sm">Send reply</button>
            </div>
        </form>
        <script>
        (() => {
            const form = document.querySelector('[data-ticket-reply]');
            if (!form) return;
            const box = form.querySelector('textarea');
            form.querySelectorAll('[data-quick-reply]').forEach((chip) => chip.addEventListener('click', () => { box.value = chip.dataset.quickReply; box.focus(); }));
            box.addEventListener('keydown', (event) => { if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) { event.preventDefault(); form.querySelector('button[value="reply"]').click(); } });
            const thread = document.querySelector('.ticket-detail .ticket-thread');
            if (thread) thread.scrollTop = thread.scrollHeight; // newest message in view
        })();
        </script>
        <?php endif; ?>
    </section>
</div>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
