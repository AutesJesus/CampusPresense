<?php
require_once __DIR__ . '/../includes/init.php';
require_user();
require_user_permission('user.hotlines');

$hotlines = hotlines_list($conn, true);
$pinned = array_values(array_filter($hotlines, static fn($h) => $h['is_pinned']));
$byCategory = [];
foreach ($hotlines as $hotline) if (!$hotline['is_pinned']) $byCategory[$hotline['category']][] = $hotline;
// Category order follows the list of categories, not the order hotlines were added.
$byCategory = array_replace(array_intersect_key(array_fill_keys(array_keys(HOTLINE_CATEGORIES), null), $byCategory), $byCategory);
$lastUpdated = $hotlines ? max(array_column($hotlines, 'updated_at')) : null;

$activeNav = 'hotlines';
$pageTitle = 'Emergency Hotlines | Campus Presense';
$pageHeading = 'Emergency Hotlines';
require __DIR__ . '/../includes/user_layout_start.php';

/** Call / text / copy buttons for one number. */
$numberActions = static function (array $hotline, string $number, bool $large = false, string $label = ''): string {
    $dial = hotline_dial($number);
    $html = '<div class="hotline-number' . ($large ? ' is-large' : '') . '">'
        . '<span class="hotline-digits">' . ($label !== '' ? '<small>' . e($label) . '</small>' : '') . e($number) . '</span>'
        . '<div class="hotline-actions">'
        . '<a class="hotline-action is-call" href="tel:' . e($dial) . '" aria-label="Call ' . e($hotline['name']) . ' at ' . e($number) . '">' . hotline_svg(HOTLINE_PHONE_ICON) . '<span>Call</span></a>';
    if ($hotline['sms']) {
        $html .= '<a class="hotline-action" href="sms:' . e($dial) . '" aria-label="Text ' . e($hotline['name']) . ' at ' . e($number) . '">' . hotline_svg(HOTLINE_SMS_ICON) . '<span>Text</span></a>';
    }
    $html .= '<button type="button" class="hotline-action" data-copy="' . e($number) . '" aria-label="Copy ' . e($number) . '">' . hotline_svg(HOTLINE_COPY_ICON) . '<span data-copy-label>Copy</span></button>'
        . '</div></div>';
    return $html;
};
$card = static function (array $hotline, bool $large = false) use ($numberActions): string {
    $meta = HOTLINE_CATEGORIES[$hotline['category']];
    $search = strtolower($hotline['name'] . ' ' . $meta['label'] . ' ' . $hotline['note'] . ' ' . $hotline['number'] . ' ' . $hotline['alt_number']);
    $html = '<li class="hotline-card' . ($large ? ' is-pinned' : '') . '" style="--hotline:' . $meta['color'] . '" data-hotline-card data-category="' . e($hotline['category']) . '" data-search="' . e($search) . '">'
        . '<div class="hotline-card-head">' . hotline_icon($hotline['category']) . '<div><strong>' . e($hotline['name']) . '</strong><small>' . e($meta['label']) . ($hotline['note'] !== '' ? ' · ' . e($hotline['note']) : '') . '</small></div></div>'
        . $numberActions($hotline, $hotline['number'], $large);
    if ($hotline['alt_number'] !== '') $html .= $numberActions($hotline, $hotline['alt_number'], false, 'Second number');
    return $html . '</li>';
};
?>
<div class="dashboard-head">
    <div><h2>Emergency hotlines</h2><p class="page-subtitle">Tap a number to call. Calls work even without mobile data or Wi-Fi.</p></div>
    <?php if ($hotlines): ?><div class="dashboard-head-actions"><button type="button" class="btn-outline" data-copy="<?php echo e(hotlines_plain_text($hotlines)); ?>" data-copy-done="All numbers copied"><?php echo hotline_svg(HOTLINE_COPY_ICON); ?><span data-copy-label>Copy all numbers</span></button></div><?php endif; ?>
</div>

<div class="map-offline-banner" data-hotline-offline role="status" hidden><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 8.8a15 15 0 0 1 20 0M5.5 12.4a10 10 0 0 1 13 0M9 16a5 5 0 0 1 6 0M12 19.5h.01M3 3l18 18"/></svg><span><strong>You're offline.</strong> These numbers were saved on this device <span data-hotline-saved></span>. Calls still work without data.</span></div>

<section class="hotline-911" aria-label="National emergency number">
    <span class="hotline-911-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/></svg></span>
    <div class="hotline-911-text"><strong>Life-threatening emergency?</strong><p>Call the national emergency hotline. It's free, and it's answered day and night.</p></div>
    <a class="hotline-911-call" href="tel:911" aria-label="Call 911, the national emergency hotline"><?php echo hotline_svg(HOTLINE_PHONE_ICON); ?>Call 911</a>
</section>

<?php
$ticketError = flash('error');
$myOpenTickets = (int) $conn->query('SELECT COUNT(*) FROM support_tickets WHERE user_id = ' . (int) current_user()['id'] . " AND (status <> 'resolved' OR user_unread = 1)")->fetch_row()[0];
?>
<section class="concern-bar" id="send-concern" aria-label="Send a concern">
    <span class="concern-bar-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><path d="M8 9h8M8 13h5"/></svg></span>
    <div class="concern-bar-text"><strong>Not an emergency?</strong><p>Send a concern to Admin, DRRM or Security. They reply here in the app.</p></div>
    <div class="concern-bar-actions">
        <button type="button" class="concern-icon-btn is-send" data-open-concern aria-label="Send a concern" title="Send a concern"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><path d="M12 7v6M9 10h6"/></svg><span class="concern-icon-label">Send</span></button>
        <a class="concern-icon-btn" href="tickets.php" aria-label="My concerns<?php echo $myOpenTickets ? ' (' . $myOpenTickets . ')' : ''; ?>" title="My concerns"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/></svg><span class="concern-icon-label">My concerns</span><?php if ($myOpenTickets): ?><b class="concern-icon-count"><?php echo $myOpenTickets; ?></b><?php endif; ?></a>
    </div>
</section>

<dialog class="report-sheet concern-sheet" id="concern-dialog" aria-labelledby="concern-title">
    <form method="post" action="tickets.php" data-native>
        <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="create">
        <header class="report-sheet-head">
            <span class="concern-sheet-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></span>
            <div class="report-sheet-title"><h2 id="concern-title">Send a concern</h2><p>For emergencies, call a hotline instead.</p></div>
            <button type="button" class="user-manage-close" data-close-concern aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </header>
        <div class="report-sheet-body">
            <?php if ($ticketError): ?><div class="alert alert-error" role="alert"><?php echo e($ticketError); ?></div><?php endif; ?>
            <fieldset class="concern-teams"><legend>Send to</legend>
                <div class="concern-team-row">
                <?php $teamIcons = ['admin' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M15 9h3M15 13h3M6 16a3 3 0 0 1 6 0"/>', 'security' => '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/>', 'drrm' => '<path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/>'];
                foreach (TICKET_TEAMS as $key => $team): ?>
                <label class="concern-team" style="--team:<?php echo e($team['color']); ?>" title="<?php echo e($team['hint']); ?>"><input type="radio" name="team" value="<?php echo e($key); ?>" data-hint="<?php echo e($team['hint']); ?>" required><svg viewBox="0 0 24 24" aria-hidden="true"><?php echo $teamIcons[$key] ?? ''; ?></svg><strong><?php echo e($team['label']); ?></strong></label>
                <?php endforeach; ?>
                </div>
                <p class="concern-team-hint" data-team-hint>Pick the office that handles your concern.</p>
            </fieldset>
            <div><label for="concern-category">What is it about?</label>
                <select id="concern-category" name="category" required disabled><option value="">Choose who to send it to first</option></select></div>
            <div><label for="concern-subject">Subject</label><input id="concern-subject" name="subject" maxlength="120" required placeholder="e.g. My RFID card isn't scanning"></div>
            <div><label for="concern-message">Details</label><textarea id="concern-message" name="message" rows="4" minlength="10" maxlength="3000" required placeholder="What happened, where and when? Add anything that helps them help you."></textarea></div>
        </div>
        <footer class="report-sheet-foot"><a class="concern-sheet-mine" href="tickets.php">My concerns</a><div class="report-sheet-actions"><button type="button" class="btn-outline" data-close-concern>Cancel</button><button type="submit">Send concern</button></div></footer>
    </form>
</dialog>
<script>
(() => {
    const dialog = document.getElementById('concern-dialog');
    if (!dialog) return;
    const categories = <?php echo json_encode(TICKET_CATEGORIES, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
    const select = dialog.querySelector('#concern-category');
    dialog.querySelectorAll('input[name="team"]').forEach((radio) => radio.addEventListener('change', () => {
        select.replaceChildren(new Option('Choose a category', ''), ...Object.entries(categories[radio.value] || {}).map(([key, label]) => new Option(label, key)));
        select.disabled = false;
        dialog.querySelector('[data-team-hint]').textContent = radio.dataset.hint;
    }));
    document.querySelectorAll('[data-open-concern]').forEach((button) => button.addEventListener('click', () => dialog.showModal()));
    dialog.querySelectorAll('[data-close-concern]').forEach((button) => button.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
    // Coming back with an error (or from "Send a concern" elsewhere): open the form again.
    if (<?php echo $ticketError ? 'true' : 'false'; ?> || location.hash === '#send-concern') dialog.showModal();
})();
</script>

<?php if (!$hotlines): ?>
<section class="card hotline-empty">
    <?php echo hotline_icon('other', 'hotline-icon hotline-icon-lg'); ?>
    <strong>No hotlines have been added yet</strong>
    <p>Your campus administrators haven't listed any numbers. In an emergency, follow staff instructions.</p>
</section>
<?php else: ?>

<?php if ($pinned): ?>
<section class="hotline-section" aria-labelledby="hotline-pinned-title">
    <h3 class="hotline-section-title" id="hotline-pinned-title"><?php echo hotline_svg(HOTLINE_PHONE_ICON); ?>Call first</h3>
    <ul class="hotline-pinned">
        <?php foreach ($pinned as $hotline) echo $card($hotline, true); ?>
    </ul>
</section>
<?php endif; ?>

<?php if ($byCategory): ?>
<section class="card hotline-directory" aria-labelledby="hotline-all-title">
    <header class="hotline-directory-head">
        <h3 class="hotline-section-title" id="hotline-all-title">All hotlines <span><?php echo array_sum(array_map('count', $byCategory)); ?></span></h3>
        <?php if (is_user_app()): // the phone app has no page header here, so "Copy all" sits by this heading ?><button type="button" class="hotline-copy-all" data-copy="<?php echo e(hotlines_plain_text($hotlines)); ?>" data-copy-done="Copied"><?php echo hotline_svg(HOTLINE_COPY_ICON); ?><span data-copy-label>Copy all</span></button><?php endif; ?>
        <div class="history-search">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg>
            <label for="hotline-search" class="visually-hidden">Search hotlines</label>
            <input id="hotline-search" type="search" placeholder="Search by name or number" data-hotline-search autocomplete="off">
        </div>
    </header>
    <?php if (count($byCategory) > 1): ?>
    <nav class="hotline-tabs" aria-label="Filter by type">
        <button type="button" class="hotline-tab is-active" data-hotline-filter="" aria-pressed="true">All</button>
        <?php foreach ($byCategory as $category => $items): ?>
        <button type="button" class="hotline-tab" data-hotline-filter="<?php echo e($category); ?>" aria-pressed="false" style="--hotline:<?php echo HOTLINE_CATEGORIES[$category]['color']; ?>"><?php echo hotline_svg(HOTLINE_CATEGORIES[$category]['icon']); ?><?php echo e(HOTLINE_CATEGORIES[$category]['label']); ?><span><?php echo count($items); ?></span></button>
        <?php endforeach; ?>
    </nav>
    <?php endif; ?>
    <div class="hotline-grid">
    <?php foreach ($byCategory as $category => $items): ?>
    <div class="hotline-group" data-hotline-group="<?php echo e($category); ?>">
        <h3><?php echo hotline_icon($category, 'hotline-icon hotline-icon-sm'); ?><?php echo e(HOTLINE_CATEGORIES[$category]['label']); ?></h3>
        <ul class="hotline-list"><?php foreach ($items as $hotline) echo $card($hotline); ?></ul>
    </div>
    <?php endforeach; ?>
    </div>
    <p class="history-empty" data-hotline-none hidden><strong>No hotline matches your search</strong></p>
</section>
<?php endif; ?>
<p class="hotline-footnote">Kept by your campus administrators<?php echo $lastUpdated ? ' · last updated ' . e(friendly_time($lastUpdated)) : ''; ?> · saved on this device for offline use. Calls work even without mobile data or Wi-Fi. If a number doesn't connect, try its second number or the national emergency number 911.</p>
<?php endif; ?>

<script>
(() => {
    // Offline (or opened from the saved copy): say how current the numbers are.
    const savedAt = <?php echo time() * 1000; ?>;
    const offlineNote = document.querySelector('[data-hotline-offline]');
    const showOffline = () => {
        if (!document.body.contains(offlineNote)) return;
        offlineNote.hidden = navigator.onLine && Date.now() - savedAt < 3 * 60 * 1000;
        offlineNote.querySelector('strong').textContent = navigator.onLine ? 'Saved copy.' : "You're offline.";
        offlineNote.querySelector('[data-hotline-saved]').textContent = new Date(savedAt).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    };
    ['online', 'offline'].forEach((type) => { if (window.campusHotlineConnection) window.removeEventListener(type, window.campusHotlineConnection); });
    window.campusHotlineConnection = showOffline;
    ['online', 'offline'].forEach((type) => window.addEventListener(type, showOffline));
    showOffline();

    // Copy works without HTTPS too (older method as a fallback).
    async function copyText(text) {
        try { await navigator.clipboard.writeText(text); return true; } catch (_) {
            const area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.cssText = 'position:fixed;opacity:0;top:0;left:0';
            document.body.appendChild(area);
            area.select();
            let done = false;
            try { done = document.execCommand('copy'); } catch (_) { done = false; }
            area.remove();
            return done;
        }
    }
    document.querySelectorAll('[data-copy]').forEach((button) => button.addEventListener('click', async () => {
        const label = button.querySelector('[data-copy-label]');
        const original = label.dataset.original || (label.dataset.original = label.textContent);
        const ok = await copyText(button.dataset.copy);
        label.textContent = ok ? (button.dataset.copyDone || 'Copied') : 'Press and hold to copy';
        button.classList.toggle('is-copied', ok);
        clearTimeout(button.copyTimer);
        button.copyTimer = setTimeout(() => { label.textContent = original; button.classList.remove('is-copied'); }, 2000);
    }));

    const search = document.querySelector('[data-hotline-search]');
    if (!search) return;
    let category = '';
    function filter() {
        const words = search.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
        let shown = 0;
        document.querySelectorAll('.hotline-directory [data-hotline-card]').forEach((card) => {
            const match = (!category || card.dataset.category === category) && words.every((word) => card.dataset.search.includes(word));
            card.hidden = !match;
            if (match) shown++;
        });
        document.querySelectorAll('[data-hotline-group]').forEach((group) => { group.hidden = !group.querySelector('[data-hotline-card]:not([hidden])'); });
        document.querySelector('[data-hotline-none]').hidden = shown > 0;
    }
    search.addEventListener('input', filter);
    document.querySelectorAll('[data-hotline-filter]').forEach((chip) => chip.addEventListener('click', () => {
        category = chip.dataset.hotlineFilter;
        document.querySelectorAll('[data-hotline-filter]').forEach((other) => { other.classList.toggle('is-active', other === chip); other.setAttribute('aria-pressed', String(other === chip)); });
        filter();
    }));
})();
</script>
<?php require __DIR__ . '/../includes/user_layout_end.php'; ?>
