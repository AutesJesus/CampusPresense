<?php
require_once __DIR__ . '/../includes/init.php';
require_admin();
require_permission('hotlines.manage');

$adminId = (int) current_admin()['id'];

/** The hotline with this id, or null. */
$findHotline = static function (int $id) use ($conn): ?array {
    $stmt = $conn->prepare('SELECT id, name, number, is_pinned, is_visible FROM emergency_hotlines WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id = (int) ($_POST['id'] ?? 0);

    if ($action === 'save') {
        [$data, $error] = hotline_input($_POST);
        if ($error) {
            flash('error', $error);
            redirect('hotlines.php');
        }
        if ($id > 0) {
            if (!$findHotline($id)) { flash('error', 'That hotline no longer exists.'); redirect('hotlines.php'); }
            $stmt = $conn->prepare('UPDATE emergency_hotlines SET category = ?, name = ?, number = ?, alt_number = ?, note = ?, sms = ?, is_pinned = ?, is_visible = ?, updated_by_admin_id = ? WHERE id = ?');
            $stmt->bind_param('sssssiiiii', $data['category'], $data['name'], $data['number'], $data['alt_number'], $data['note'], $data['sms'], $data['is_pinned'], $data['is_visible'], $adminId, $id);
            $stmt->execute();
            $stmt->close();
            admin_audit_log($conn, 'hotline_updated', 'emergency_hotline', $id, ['name' => $data['name'], 'number' => $data['number']]);
            flash('ok', "Saved \"{$data['name']}\".");
        } else {
            $order = (int) $conn->query('SELECT COALESCE(MAX(sort_order), 0) + 1 AS next FROM emergency_hotlines')->fetch_assoc()['next'];
            $stmt = $conn->prepare('INSERT INTO emergency_hotlines (category, name, number, alt_number, note, sms, is_pinned, is_visible, sort_order, updated_by_admin_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->bind_param('sssssiiiii', $data['category'], $data['name'], $data['number'], $data['alt_number'], $data['note'], $data['sms'], $data['is_pinned'], $data['is_visible'], $order, $adminId);
            $stmt->execute();
            $newId = (int) $conn->insert_id;
            $stmt->close();
            admin_audit_log($conn, 'hotline_added', 'emergency_hotline', $newId, ['name' => $data['name'], 'number' => $data['number']]);
            flash('ok', "Added \"{$data['name']}\"." . ($data['is_visible'] ? ' Users can see it now.' : ''));
        }
        redirect('hotlines.php');
    }

    $hotline = $id > 0 ? $findHotline($id) : null;
    if (!$hotline) {
        flash('error', 'That hotline no longer exists.');
        redirect('hotlines.php');
    }

    if ($action === 'delete') {
        $stmt = $conn->prepare('DELETE FROM emergency_hotlines WHERE id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
        admin_audit_log($conn, 'hotline_deleted', 'emergency_hotline', $id, ['name' => $hotline['name'], 'number' => $hotline['number']]);
        flash('ok', "Deleted \"{$hotline['name']}\".");
    } elseif ($action === 'toggle_visible' || $action === 'toggle_pinned') {
        $column = $action === 'toggle_visible' ? 'is_visible' : 'is_pinned';
        $value = $hotline[$column] ? 0 : 1;
        $stmt = $conn->prepare("UPDATE emergency_hotlines SET {$column} = ?, updated_by_admin_id = ? WHERE id = ?");
        $stmt->bind_param('iii', $value, $adminId, $id);
        $stmt->execute();
        $stmt->close();
        $event = $column === 'is_visible' ? ($value ? 'hotline_shown' : 'hotline_hidden') : ($value ? 'hotline_pinned' : 'hotline_unpinned');
        admin_audit_log($conn, $event, 'emergency_hotline', $id, ['name' => $hotline['name']]);
        flash('ok', sprintf('"%s" is now %s.', $hotline['name'], $column === 'is_visible' ? ($value ? 'visible to users' : 'hidden from users') : ($value ? 'pinned to the top' : 'unpinned')));
    } elseif ($action === 'move') {
        // Swap with the neighbour in the list as shown (pinned and unpinned hotlines move within their own group).
        $direction = ($_POST['direction'] ?? '') === 'up' ? 'up' : 'down';
        $ordered = hotlines_list($conn, false);
        $index = array_search($id, array_column($ordered, 'id'), true);
        $neighbour = $index + ($direction === 'up' ? -1 : 1);
        if (isset($ordered[$neighbour]) && $ordered[$neighbour]['is_pinned'] === $ordered[$index]['is_pinned']) {
            [$ordered[$index], $ordered[$neighbour]] = [$ordered[$neighbour], $ordered[$index]];
            $stmt = $conn->prepare('UPDATE emergency_hotlines SET sort_order = ? WHERE id = ?');
            foreach ($ordered as $position => $row) {
                $order = $position + 1;
                $stmt->bind_param('ii', $order, $row['id']);
                $stmt->execute();
            }
            $stmt->close();
            admin_audit_log($conn, 'hotline_reordered', 'emergency_hotline', $id, ['name' => $hotline['name'], 'direction' => $direction]);
        }
    }
    redirect('hotlines.php');
}

$error = flash('error');
$ok = flash('ok');
$hotlines = hotlines_list($conn, false);
$visibleCount = count(array_filter($hotlines, static fn($h) => $h['is_visible']));
$pinnedCount = count(array_filter($hotlines, static fn($h) => $h['is_pinned'] && $h['is_visible']));

$activeNav = 'hotlines';
$pageTitle = 'Emergency Hotlines | Campus Presence';
$pageHeading = 'Emergency Hotlines';
require __DIR__ . '/../includes/admin_layout_start.php';
$ui = [
    'up' => '<path d="m6 15 6-6 6 6"/>', 'down' => '<path d="m6 9 6 6 6-6"/>',
    'edit' => '<path d="M4 20h4L19 9l-4-4L4 16v4Z"/><path d="m13.5 6.5 4 4"/>', 'trash' => '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>',
    'eye' => '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
    'eye-off' => '<path d="M3 3l18 18M10.6 5.1A10 10 0 0 1 12 5c6.4 0 10 7 10 7a17 17 0 0 1-3.2 4.1M6.6 6.6C3.6 8.5 2 12 2 12s3.6 7 10 7a9.6 9.6 0 0 0 4.2-.9M9.9 9.9a3 3 0 0 0 4.2 4.2"/>',
    'pin' => '<path d="M9 4h6l-1 6 3 3H7l3-3-1-6ZM12 13v7"/>', 'plus' => '<path d="M12 5v14M5 12h14"/>',
];
$csrf = '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
$rowForm = static fn(int $id, string $action, string $inner, string $title, string $extra = '') =>
    '<form method="post" action="hotlines.php">' . $csrf . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="id" value="' . $id . '">' . $extra
    . '<button type="submit" class="hotline-tool" title="' . e($title) . '" aria-label="' . e($title) . '">' . $inner . '</button></form>';
$smsCount = count(array_filter($hotlines, static fn($h) => $h['sms'] && $h['is_visible']));
$hiddenCount = count($hotlines) - $visibleCount;
$coveredCategories = array_unique(array_column(array_filter($hotlines, static fn($h) => $h['is_visible']), 'category'));
// The numbers every campus list should have, in the order they're usually needed.
$recommended = ['campus', 'police', 'fire', 'hospital', 'ambulance', 'disaster'];
$mapPreview = array_slice(array_values(array_filter($hotlines, static fn($h) => $h['is_pinned'] && $h['is_visible'])), 0, 4);
$sections = [
    ['title' => 'Pinned', 'hint' => 'Shown first, and on the user Campus Map', 'rows' => array_filter($hotlines, static fn($h) => $h['is_pinned'])],
    ['title' => 'Other hotlines', 'hint' => 'Grouped by type on the user page', 'rows' => array_filter($hotlines, static fn($h) => !$h['is_pinned'])],
];
?>
<div class="dashboard-head">
    <div><h2>Emergency hotlines</h2><p class="page-subtitle">Numbers users can call, text or copy from their portal, even when they're offline</p></div>
    <div class="dashboard-head-actions"><button type="button" data-hotline-new><?php echo hotline_svg($ui['plus']); ?>Add hotline</button></div>
</div>
<?php if ($error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($ok): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>

<?php if (!$hotlines): ?>
<section class="card hotline-admin-card">
    <div class="hotline-empty">
        <?php echo hotline_icon('other', 'hotline-icon hotline-icon-lg'); ?>
        <strong>No hotlines yet</strong>
        <p>Add your campus security office and clinic, the local police and fire stations, and the nearest hospital.</p>
        <div class="hotline-empty-actions">
            <button type="button" data-hotline-new><?php echo hotline_svg($ui['plus']); ?>Add hotline</button>
            <form method="post" action="hotlines.php"><?php echo $csrf; ?><input type="hidden" name="action" value="save"><input type="hidden" name="category" value="disaster"><input type="hidden" name="name" value="National Emergency Hotline"><input type="hidden" name="number" value="911"><input type="hidden" name="note" value="Police, fire and medical emergencies · 24/7"><input type="hidden" name="is_pinned" value="1"><input type="hidden" name="is_visible" value="1"><button type="submit" class="btn-outline">Add 911 (national emergency)</button></form>
        </div>
    </div>
</section>
<?php else: ?>
<section class="history-stats hotline-stats" aria-label="Summary">
    <div class="history-stat"><span class="history-stat-icon tone-ok" aria-hidden="true"><?php echo hotline_svg($ui['eye']); ?></span><div><small>Shown to users</small><strong><?php echo $visibleCount; ?></strong><em>of <?php echo count($hotlines); ?> hotlines</em></div></div>
    <div class="history-stat"><span class="history-stat-icon tone-info" aria-hidden="true"><?php echo hotline_svg($ui['pin']); ?></span><div><small>Pinned</small><strong><?php echo $pinnedCount; ?></strong><em>Top of the list and the map</em></div></div>
    <div class="history-stat"><span class="history-stat-icon tone-info" aria-hidden="true"><?php echo hotline_svg(HOTLINE_SMS_ICON); ?></span><div><small>Accept texts</small><strong><?php echo $smsCount; ?></strong><em>Show a Text button</em></div></div>
    <div class="history-stat"><span class="history-stat-icon tone-warn" aria-hidden="true"><?php echo hotline_svg($ui['eye-off']); ?></span><div><small>Hidden</small><strong><?php echo $hiddenCount; ?></strong><em>Kept here only</em></div></div>
</section>

<div class="hotline-admin-layout">
    <section class="card hotline-admin-card" aria-label="Hotlines">
        <?php foreach ($sections as $section): if (!$section['rows']) continue; $rows = array_values($section['rows']); ?>
        <header class="hotline-section-head"><h3><?php echo e($section['title']); ?> <span><?php echo count($rows); ?></span></h3><small><?php echo e($section['hint']); ?></small></header>
        <ol class="hotline-admin-list">
            <?php foreach ($rows as $index => $hotline): $meta = HOTLINE_CATEGORIES[$hotline['category']]; ?>
            <li class="hotline-admin-row<?php echo $hotline['is_visible'] ? '' : ' is-hidden'; ?>" id="hotline-<?php echo $hotline['id']; ?>" style="--hotline:<?php echo $meta['color']; ?>">
                <div class="hotline-move">
                    <?php echo $index > 0 ? $rowForm($hotline['id'], 'move', hotline_svg($ui['up']), 'Move up', '<input type="hidden" name="direction" value="up">') : '<span class="hotline-tool is-placeholder"></span>'; ?>
                    <?php echo $index < count($rows) - 1 ? $rowForm($hotline['id'], 'move', hotline_svg($ui['down']), 'Move down', '<input type="hidden" name="direction" value="down">') : '<span class="hotline-tool is-placeholder"></span>'; ?>
                </div>
                <?php echo hotline_icon($hotline['category']); ?>
                <div class="hotline-admin-body">
                    <p class="hotline-admin-name"><strong><?php echo e($hotline['name']); ?></strong>
                        <?php if (!$hotline['is_visible']): ?><span class="hotline-badge">Hidden</span><?php endif; ?>
                        <?php if ($hotline['sms']): ?><span class="hotline-badge is-sms">Texts</span><?php endif; ?>
                    </p>
                    <p class="hotline-admin-numbers"><span><?php echo hotline_svg(HOTLINE_PHONE_ICON) . e($hotline['number']); ?></span><?php if ($hotline['alt_number'] !== ''): ?><span><?php echo hotline_svg(HOTLINE_PHONE_ICON) . e($hotline['alt_number']); ?></span><?php endif; ?></p>
                    <p class="hotline-admin-meta"><span class="hotline-type"><?php echo e($meta['label']); ?></span><?php echo $hotline['note'] !== '' ? '<span>' . e($hotline['note']) . '</span>' : ''; ?></p>
                </div>
                <div class="hotline-admin-tools">
                    <?php $pinTool = $rowForm($hotline['id'], 'toggle_pinned', hotline_svg($ui['pin']), $hotline['is_pinned'] ? 'Unpin' : 'Pin to the top'); echo $hotline['is_pinned'] ? str_replace('class="hotline-tool"', 'class="hotline-tool is-on" aria-pressed="true"', $pinTool) : $pinTool; ?>
                    <?php echo $rowForm($hotline['id'], 'toggle_visible', hotline_svg($hotline['is_visible'] ? $ui['eye'] : $ui['eye-off']), $hotline['is_visible'] ? 'Hide from users' : 'Show to users'); ?>
                    <button type="button" class="hotline-tool" title="Edit" aria-label="Edit <?php echo e($hotline['name']); ?>" data-hotline-edit="<?php echo e(json_encode($hotline)); ?>"><?php echo hotline_svg($ui['edit']); ?></button>
                    <form method="post" action="hotlines.php" data-hotline-delete><?php echo $csrf; ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?php echo $hotline['id']; ?>"><button type="submit" class="hotline-tool is-danger" title="Delete" aria-label="Delete <?php echo e($hotline['name']); ?>"><?php echo hotline_svg($ui['trash']); ?><span data-delete-label hidden>Delete?</span></button></form>
                </div>
            </li>
            <?php endforeach; ?>
        </ol>
        <?php endforeach; ?>
    </section>

    <aside class="hotline-admin-side">
        <section class="card hotline-side-card" aria-labelledby="hotline-checklist-title">
            <h3 id="hotline-checklist-title">Recommended numbers</h3>
            <p class="muted">What people usually need in an emergency.</p>
            <ul class="hotline-checklist">
                <?php foreach ($recommended as $category): $has = in_array($category, $coveredCategories, true); ?>
                <li class="<?php echo $has ? 'is-done' : ''; ?>">
                    <?php echo hotline_icon($category, 'hotline-icon hotline-icon-sm'); ?>
                    <span><?php echo e(HOTLINE_CATEGORIES[$category]['label']); ?></span>
                    <?php if ($has): ?><span class="hotline-check" aria-label="Added"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg></span>
                    <?php else: ?><button type="button" class="btn-outline btn-sm" data-hotline-new="<?php echo e($category); ?>">Add</button><?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <section class="card hotline-side-card" aria-labelledby="hotline-preview-title">
            <h3 id="hotline-preview-title">On the user Campus Map</h3>
            <p class="muted">Pinned hotlines appear above the safety places.</p>
            <?php if ($mapPreview): ?>
            <ul class="map-hotlines">
                <?php foreach ($mapPreview as $hotline): ?>
                <li><span class="map-hotline"><?php echo hotline_icon($hotline['category'], 'hotline-icon hotline-icon-sm'); ?><span><strong><?php echo e($hotline['name']); ?></strong><small><?php echo e($hotline['number']); ?></small></span><span class="map-hotline-call"><?php echo hotline_svg(HOTLINE_PHONE_ICON); ?>Call</span></span></li>
                <?php endforeach; ?>
            </ul>
            <?php else: ?>
            <p class="hotline-side-empty">Nothing pinned yet. Use the pin button on a hotline to show it here.</p>
            <?php endif; ?>
        </section>
    </aside>
</div>
<?php endif; ?>

<dialog class="report-sheet hotline-dialog" id="hotline-dialog" aria-labelledby="hotline-dialog-title">
    <form method="post" action="hotlines.php" class="hotline-form">
        <?php echo $csrf; ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="0">
        <header class="report-sheet-head">
            <span data-dialog-icon><?php echo hotline_icon('other'); ?></span>
            <div class="report-sheet-title"><h2 id="hotline-dialog-title">Add hotline</h2><p>Users can call, text or copy it from their portal.</p></div>
            <button type="button" class="user-manage-close" data-dialog-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </header>
        <div class="report-sheet-body">
            <fieldset class="hotline-categories">
                <legend>Type</legend>
                <?php foreach (HOTLINE_CATEGORIES as $key => $meta): ?>
                <label class="hotline-category"><input type="radio" name="category" value="<?php echo $key; ?>" <?php echo $key === 'other' ? 'checked' : ''; ?>><?php echo hotline_icon($key); ?><span><?php echo e($meta['label']); ?></span></label>
                <?php endforeach; ?>
            </fieldset>
            <div class="settings-fields">
                <div class="settings-field-wide"><label for="hotline-name">Name</label><input id="hotline-name" name="name" type="text" maxlength="100" required placeholder="e.g. City Police Station"></div>
                <div><label for="hotline-number">Phone number</label><input id="hotline-number" name="number" type="tel" maxlength="30" required inputmode="tel" pattern="\+?[0-9\(][0-9 \(\)\-\.]*" placeholder="e.g. 911 or 0917 123 4567"></div>
                <div><label for="hotline-alt">Second number <span class="settings-optional">optional</span></label><input id="hotline-alt" name="alt_number" type="tel" maxlength="30" inputmode="tel" pattern="\+?[0-9\(][0-9 \(\)\-\.]*" placeholder="Landline or backup"></div>
                <div class="settings-field-wide"><label for="hotline-note">Note <span class="settings-optional">optional</span></label><input id="hotline-note" name="note" type="text" maxlength="160" placeholder="e.g. 24/7 · Ask for the duty officer"></div>
            </div>
            <div class="hotline-switches">
                <label class="backup-check"><input type="checkbox" name="sms" value="1"><span><strong>Accepts text messages</strong><small>Shows a "Text" button. Leave off for landlines.</small></span></label>
                <label class="backup-check"><input type="checkbox" name="is_pinned" value="1"><span><strong>Pin to the top</strong><small>Shown first, and on the user Campus Map.</small></span></label>
                <label class="backup-check"><input type="checkbox" name="is_visible" value="1" checked><span><strong>Show to users</strong><small>Turn off to keep it here without showing it.</small></span></label>
            </div>
        </div>
        <footer class="report-sheet-foot">
            <span class="muted">Check the number before saving: people will call it in an emergency.</span>
            <div class="report-sheet-actions"><button type="button" class="btn-outline" data-dialog-close>Cancel</button><button type="submit">Save hotline</button></div>
        </footer>
    </form>
</dialog>

<script>
(() => {
    const dialog = document.getElementById('hotline-dialog');
    if (!dialog) return;
    const form = dialog.querySelector('form');
    const icons = <?php echo json_encode(array_map(static fn($key) => hotline_icon($key), array_combine(array_keys(HOTLINE_CATEGORIES), array_keys(HOTLINE_CATEGORIES))), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    // form.elements, because form.name and form.id are the form's own attributes.
    const field = form.elements;
    const setIcon = () => { dialog.querySelector('[data-dialog-icon]').innerHTML = icons[field.category.value] || icons.other; };
    function open(hotline, category) {
        form.reset();
        field.id.value = hotline ? hotline.id : 0;
        if (category) field.category.value = category;
        if (hotline) {
            field.category.value = hotline.category;
            field.name.value = hotline.name;
            field.number.value = hotline.number;
            field.alt_number.value = hotline.alt_number;
            field.note.value = hotline.note;
            field.sms.checked = !!hotline.sms;
            field.is_pinned.checked = !!hotline.is_pinned;
            field.is_visible.checked = !!hotline.is_visible;
        }
        dialog.querySelector('#hotline-dialog-title').textContent = hotline ? 'Edit hotline' : 'Add hotline';
        setIcon();
        dialog.showModal();
        field.name.focus();
    }
    document.querySelectorAll('[data-hotline-new]').forEach((button) => button.addEventListener('click', () => open(null, button.dataset.hotlineNew)));
    document.querySelectorAll('[data-hotline-edit]').forEach((button) => button.addEventListener('click', () => open(JSON.parse(button.dataset.hotlineEdit))));
    form.addEventListener('change', (event) => { if (event.target.name === 'category') setIcon(); });
    dialog.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
    form.addEventListener('submit', () => { if (form.checkValidity()) dialog.close(); });

    // Deleting takes two clicks: the first one asks "Delete?".
    document.querySelectorAll('[data-hotline-delete]').forEach((deleteForm) => {
        const button = deleteForm.querySelector('button');
        const label = deleteForm.querySelector('[data-delete-label]');
        let timer = null;
        deleteForm.addEventListener('submit', (event) => {
            if (button.classList.contains('is-armed')) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            button.classList.add('is-armed');
            label.hidden = false;
            clearTimeout(timer);
            timer = setTimeout(() => { button.classList.remove('is-armed'); label.hidden = true; }, 3500);
        }, true);
    });
})();
</script>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
