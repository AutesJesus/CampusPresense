<?php
// My concerns: concerns this user sent to Admin, DRRM or Security (from the Hotlines page), with each office's replies.
require_once __DIR__ . '/../includes/init.php';
require_user();
require_user_permission('user.hotlines');

$userId = (int) current_user()['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'create') {
        [$ticketId, $problem] = ticket_create($conn, $userId, (string) ($_POST['team'] ?? ''), (string) ($_POST['category'] ?? ''), (string) ($_POST['subject'] ?? ''), (string) ($_POST['message'] ?? ''));
        if ($problem) {
            flash('error', $problem);
            redirect('hotlines.php#send-concern');
        }
        flash('ok', 'Your concern was sent to ' . TICKET_TEAMS[(string) $_POST['team']]['label'] . '. You\'ll get a notification when they reply.');
        redirect('tickets.php#ticket-' . $ticketId);
    }
    if ($action === 'reply') {
        $ticket = ticket_find($conn, (int) ($_POST['ticket_id'] ?? 0));
        if (!$ticket || (int) $ticket['user_id'] !== $userId) redirect('tickets.php');
        $problem = ticket_reply($conn, $ticket, 'user', $userId, (string) ($_POST['body'] ?? ''));
        flash($problem ? 'error' : 'ok', $problem ?: 'Reply sent.');
        redirect('tickets.php#ticket-' . (int) $ticket['id']);
    }
    if ($action === 'delete') {
        $ticket = ticket_find($conn, (int) ($_POST['ticket_id'] ?? 0));
        if ($ticket && (int) $ticket['user_id'] === $userId) {
            ticket_delete($conn, $ticket);
            flash('ok', 'Concern deleted.');
        }
        redirect('tickets.php');
    }
    redirect('tickets.php');
}

$error = flash('error');
$ok = flash('ok');
$stmt = $conn->prepare('SELECT t.*, u.first_name, u.last_name, u.username FROM support_tickets t JOIN users u ON u.id = t.user_id WHERE t.user_id = ? ORDER BY t.updated_at DESC, t.id DESC LIMIT 100');
$stmt->bind_param('i', $userId);
$stmt->execute();
$tickets = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
// Opening this page means the user has seen the replies.
$seen = $conn->prepare('UPDATE support_tickets SET user_unread = 0 WHERE user_id = ? AND user_unread = 1');
$seen->bind_param('i', $userId);
$seen->execute();
$seen->close();

$activeNav = 'hotlines';
$pageTitle = 'My concerns | Campus Presence';
$pageHeading = 'My concerns';
require __DIR__ . '/../includes/user_layout_start.php';
?>
<div class="dashboard-head">
    <div><h2>My concerns</h2><p class="page-subtitle">Concerns you sent to Admin, DRRM or Security, and their replies</p></div>
    <div class="dashboard-head-actions"><a class="btn btn-outline" href="hotlines.php#send-concern">Send a concern</a></div>
</div>
<?php if ($error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($ok): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>

<?php if (!$tickets): ?>
<section class="card ticket-empty">
    <strong>No concerns yet</strong>
    <p>Need help from the campus offices? Send a concern from the Hotlines page. For emergencies, call a hotline instead.</p>
    <a class="btn" href="hotlines.php#send-concern">Send a concern</a>
</section>
<?php else: ?>
<div class="ticket-list">
    <?php foreach ($tickets as $ticket): $status = TICKET_STATUSES[$ticket['status']] ?? TICKET_STATUSES['open']; $team = TICKET_TEAMS[$ticket['team']]; ?>
    <details class="card ticket-card" id="ticket-<?php echo (int) $ticket['id']; ?>" style="--team:<?php echo e($team['color']); ?>"<?php echo $ticket['user_unread'] ? ' data-unread' : ''; ?>>
        <summary>
            <span class="ticket-team"><?php echo e($team['label']); ?></span>
            <span class="ticket-main"><strong><?php echo e($ticket['subject']); ?><?php if ($ticket['user_unread']): ?><span class="ticket-new">New reply</span><?php endif; ?></strong>
                <small><?php echo e(TICKET_CATEGORIES[$ticket['team']][$ticket['category']] ?? 'Concern'); ?> · #<?php echo (int) $ticket['id']; ?> · <?php echo e(time_ago($ticket['updated_at'])); ?></small></span>
            <span class="pill tone-<?php echo e($status['tone']); ?>"><?php echo e($status['label']); ?></span>
        </summary>
        <ol class="ticket-thread">
            <?php foreach (ticket_thread($conn, $ticket) as $message): ?>
            <li class="ticket-message is-<?php echo e($message['from']); ?>">
                <div class="ticket-bubble"><span class="ticket-author"><?php echo e($message['from'] === 'user' ? 'You' : $message['name']); ?> · <time datetime="<?php echo e(date('c', strtotime($message['at']))); ?>"><?php echo e(date('M j, g:i A', strtotime($message['at']))); ?></time></span><p><?php echo nl2br(e($message['body'])); ?></p></div>
            </li>
            <?php endforeach; ?>
        </ol>
        <?php if ($ticket['status'] !== 'resolved'): ?>
        <form class="ticket-reply" method="post" action="tickets.php">
            <input type="hidden" name="action" value="reply"><input type="hidden" name="ticket_id" value="<?php echo (int) $ticket['id']; ?>">
            <label class="visually-hidden" for="reply-<?php echo (int) $ticket['id']; ?>">Add a message</label>
            <textarea id="reply-<?php echo (int) $ticket['id']; ?>" name="body" rows="1" maxlength="3000" required placeholder="Write a message…"></textarea>
            <button type="submit" class="ticket-send" aria-label="Send" title="Send"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 2 11 13M22 2l-7 20-4-9-9-4 20-7Z"/></svg></button>
        </form>
        <?php else: ?>
        <p class="ticket-closed">This concern is resolved. If you still need help, send a new concern.</p>
        <?php endif; ?>
        <form class="ticket-delete" method="post" action="tickets.php" data-confirm="Delete this concern and its messages? The office won't see it anymore.">
            <input type="hidden" name="action" value="delete"><input type="hidden" name="ticket_id" value="<?php echo (int) $ticket['id']; ?>">
            <button type="submit" class="ticket-delete-button"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>Delete concern</button>
        </form>
    </details>
    <?php endforeach; ?>
</div>
<script>
(() => {
    // Open the concern named in the link (from a notification).
    const target = location.hash && document.querySelector(location.hash);
    if (target && target.matches('details')) { target.open = true; target.scrollIntoView({ block: 'start' }); }
})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/user_layout_end.php'; ?>
