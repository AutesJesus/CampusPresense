<?php
require_once __DIR__ . '/../includes/init.php';
require_user();

$profile = user_profile($conn);
$userId = (int) current_user()['id'];
$filter = (string) ($_GET['filter'] ?? 'all');
if (!in_array($filter, ['all', 'unread', 'announcement', 'report', 'security', 'account'], true)) $filter = 'all';

$counts = run_query($conn, "SELECT COUNT(*) AS all_items, COALESCE(SUM(read_at IS NULL), 0) AS unread,
    COALESCE(SUM(category = 'announcement'), 0) AS announcement, COALESCE(SUM(category = 'report'), 0) AS report,
    COALESCE(SUM(category = 'security'), 0) AS security, COALESCE(SUM(category = 'account'), 0) AS account
    FROM user_notifications WHERE user_id = ?", 'i', [$userId])->fetch_assoc();

$where = 'user_id = ?';
$types = 'i';
$values = [$userId];
if ($filter === 'unread') {
    $where .= ' AND read_at IS NULL';
} elseif ($filter !== 'all') {
    $where .= ' AND category = ?';
    $types .= 's';
    $values[] = $filter;
}
$items = run_query($conn, "SELECT id, category, tone, title, body, link, read_at, created_at FROM user_notifications WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT 100", $types, $values)->fetch_all(MYSQLI_ASSOC);

// Group under friendly day headings.
$groups = [];
foreach ($items as $item) {
    $day = date('Y-m-d', strtotime($item['created_at']));
    $label = $day === date('Y-m-d') ? 'Today' : ($day === date('Y-m-d', strtotime('-1 day')) ? 'Yesterday' : date('l, M j' . ($day < date('Y') . '-01-01' ? ', Y' : ''), strtotime($day)));
    $groups[$label][] = $item;
}

$ok = flash('ok');
$activeNav = 'notifications';
$pageTitle = 'Notifications | Campus Presense';
$pageHeading = 'Notifications';
require __DIR__ . '/../includes/user_layout_start.php';
$filters = ['all' => 'All', 'unread' => 'Unread'] + NOTIFICATION_CATEGORIES;
$countKeys = ['all' => 'all_items', 'unread' => 'unread', 'announcement' => 'announcement', 'report' => 'report', 'security' => 'security', 'account' => 'account'];
?>
<div class="dashboard-head">
    <div><h2>Notifications</h2><p class="page-subtitle"><?php echo (int) $counts['unread'] > 0 ? number_format((int) $counts['unread']) . ' unread' : 'You’re all caught up'; ?> · Campus alerts and updates about your account</p></div>
    <?php if ((int) $counts['unread'] > 0): ?>
        <form method="post" action="notification_action.php" data-native><input type="hidden" name="action" value="mark_all_read"><input type="hidden" name="return_to" value="notifications.php"><input type="hidden" name="filter" value="<?php echo e($filter); ?>"><button type="submit" class="btn-outline">Mark all as read</button></form>
    <?php endif; ?>
</div>
<?php if ($ok): ?><div class="alert alert-ok"><?php echo e($ok); ?></div><?php endif; ?>

<nav class="notice-filters" aria-label="Filter notifications">
    <?php foreach ($filters as $key => $label): $count = (int) $counts[$countKeys[$key]]; ?>
        <a class="<?php echo $filter === $key ? 'is-active' : ''; ?>" href="notifications.php<?php echo $key === 'all' ? '' : '?filter=' . $key; ?>" <?php echo $filter === $key ? 'aria-current="page"' : ''; ?>><?php echo e($label); ?><?php if ($count > 0): ?><span><?php echo number_format($count); ?></span><?php endif; ?></a>
    <?php endforeach; ?>
</nav>

<?php if (!$items): ?>
    <section class="card empty-state notice-empty">
        <span aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg></span>
        <strong><?php echo $filter === 'unread' ? 'No unread notifications' : 'Nothing here yet'; ?></strong>
        <p><?php echo $filter === 'all' ? 'Campus alerts, updates on your reports and security notices will appear here.' : 'Try another filter to see more.'; ?></p>
    </section>
<?php else: ?>
    <?php foreach ($groups as $label => $groupItems): ?>
        <section class="notice-group" aria-label="<?php echo e($label); ?>">
            <h3 class="notice-day"><?php echo e($label); ?></h3>
            <div class="card notice-list">
                <?php foreach ($groupItems as $item): $isUnread = !$item['read_at']; $body = trim((string) $item['body']); ?>
                    <article class="notice-card tone-<?php echo e($item['tone']); ?> <?php echo $isUnread ? 'is-unread' : ''; ?>" id="notification-<?php echo (int) $item['id']; ?>">
                        <span class="notice-icon" aria-hidden="true"><?php echo e(notification_icon($item['category'], $item['tone'])); ?></span>
                        <div class="notice-main">
                            <div class="notice-meta"><span><?php echo e(NOTIFICATION_CATEGORIES[$item['category']] ?? 'Notification'); ?></span><time datetime="<?php echo e(date('c', strtotime($item['created_at']))); ?>"><?php echo e(date('g:i A', strtotime($item['created_at']))); ?></time><?php if ($isUnread): ?><span class="notice-new">New</span><?php endif; ?></div>
                            <h4><?php echo e($item['title']); ?></h4>
                            <?php if ($body !== ''): ?><p class="notice-body" data-notice-body><?php echo e($body); ?></p><button type="button" class="notice-more" data-notice-more hidden>Show more</button><?php endif; ?>
                            <div class="notice-actions">
                                <?php if (!empty($item['link'])): ?><a class="notice-link" href="notification_open.php?id=<?php echo (int) $item['id']; ?>">View details →</a><?php endif; ?>
                                <form method="post" action="notification_action.php" data-native><input type="hidden" name="action" value="<?php echo $isUnread ? 'mark_read' : 'mark_unread'; ?>"><input type="hidden" name="id" value="<?php echo (int) $item['id']; ?>"><input type="hidden" name="return_to" value="notifications.php"><input type="hidden" name="filter" value="<?php echo e($filter); ?>"><button type="submit" class="notice-action"><?php echo $isUnread ? 'Mark as read' : 'Mark as unread'; ?></button></form>
                                <form method="post" action="notification_action.php" data-native><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?php echo (int) $item['id']; ?>"><input type="hidden" name="return_to" value="notifications.php"><input type="hidden" name="filter" value="<?php echo e($filter); ?>"><button type="submit" class="notice-action notice-action-muted">Remove</button></form>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
    <?php if (count($items) === 100): ?><p class="muted notice-limit">Showing your 100 most recent notifications.</p><?php endif; ?>
<?php endif; ?>
<script>
    // Long messages (e.g. campus alerts) start collapsed with a "Show more" toggle.
    document.querySelectorAll('[data-notice-body]').forEach((body) => {
        const toggle = body.nextElementSibling;
        if (!toggle || !toggle.matches('[data-notice-more]')) return;
        if (body.scrollHeight <= body.clientHeight + 2) return;
        toggle.hidden = false;
        toggle.addEventListener('click', () => {
            const expanded = body.classList.toggle('is-expanded');
            toggle.textContent = expanded ? 'Show less' : 'Show more';
        });
    });
</script>
<?php require __DIR__ . '/../includes/user_layout_end.php'; ?>
