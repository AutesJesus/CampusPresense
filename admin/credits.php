<?php
// Credits on the About page (includes/credits.php): add and edit "Special thanks", and edit, hide or remove the
// names pilot testers chose for themselves (they're public, so this is the place to fix one if needed).
require_once __DIR__ . '/../includes/init.php';
require_admin();
require_permission('users.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    $stmt = $conn->prepare('SELECT id, kind, display_name, is_hidden FROM credits WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $credit = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $anchor = '#' . (($credit['kind'] ?? ($_POST['kind'] ?? 'special')) === 'tester' ? 'testers' : 'special');
    $name = credits_clean_name((string) ($_POST['display_name'] ?? ''));
    $note = trim((string) preg_replace('/\s+/u', ' ', (string) ($_POST['note'] ?? '')));
    if (mb_strlen($note) > CREDIT_NOTE_MAX) $note = mb_substr($note, 0, CREDIT_NOTE_MAX);

    if ($action === 'add_special') {
        if ($name === null) { flash('error', 'Use 2 to ' . CREDIT_NAME_MAX . ' letters, numbers and spaces for the name.'); redirect('credits.php#special'); }
        $stmt = $conn->prepare("INSERT INTO credits (kind, display_name, note, sort_order) SELECT 'special', ?, NULLIF(?, ''), COALESCE(MAX(sort_order), 0) + 1 FROM credits WHERE kind = 'special'");
        $stmt->bind_param('ss', $name, $note);
        $stmt->execute();
        $newId = (int) $conn->insert_id;
        $stmt->close();
        admin_audit_log($conn, 'credit_added', 'credit', $newId, ['name' => $name, 'kind' => 'special']);
        flash('ok', "{$name} was added to Special thanks.");
        redirect('credits.php#special');
    }
    if (!$credit) { flash('error', 'That credit no longer exists.'); redirect('credits.php'); }
    if ($action === 'save') {
        if ($name === null) { flash('error', 'Use 2 to ' . CREDIT_NAME_MAX . ' letters, numbers and spaces for the name.'); redirect('credits.php' . $anchor); }
        $hidden = !empty($_POST['is_hidden']) ? 1 : 0;
        $stmt = $conn->prepare("UPDATE credits SET display_name = ?, note = NULLIF(?, ''), is_hidden = ?, updated_at = NOW() WHERE id = ?");
        $stmt->bind_param('ssii', $name, $note, $hidden, $id);
        $stmt->execute();
        $stmt->close();
        admin_audit_log($conn, 'credit_updated', 'credit', $id, ['from' => $credit['display_name'], 'to' => $name, 'hidden' => $hidden ? 'yes' : 'no']);
        flash('ok', "Saved {$name}" . ($hidden ? ' (hidden from the About page).' : '.'));
    } elseif ($action === 'delete') {
        $stmt = $conn->prepare('DELETE FROM credits WHERE id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
        admin_audit_log($conn, 'credit_removed', 'credit', $id, ['name' => $credit['display_name'], 'kind' => $credit['kind']]);
        flash('ok', "{$credit['display_name']} was removed from the credits.");
    }
    redirect('credits.php' . $anchor);
}

$error = flash('error');
$ok = flash('ok');
$special = credits_list($conn, 'special', true);
$testers = credits_list($conn, 'tester', true);
$activeNav = 'credits';
$pageTitle = 'Credits | Campus Presense';
$pageHeading = 'Credits';
require __DIR__ . '/../includes/admin_layout_start.php';

$row = static function (array $credit, bool $withNote): string {
    $form = 'credit-' . (int) $credit['id'];
    return '<li class="credit-row' . ($credit['is_hidden'] ? ' is-hidden' : '') . '">'
        . '<form id="' . $form . '" method="post" action="credits.php" data-native><input type="hidden" name="_csrf" value="' . e(csrf_token()) . '"><input type="hidden" name="id" value="' . (int) $credit['id'] . '"></form>'
        . '<div class="credit-row-fields">'
        . '<label><span class="visually-hidden">Name</span><input form="' . $form . '" type="text" name="display_name" value="' . e($credit['display_name']) . '" maxlength="' . CREDIT_NAME_MAX . '" required></label>'
        . ($withNote ? '<label><span class="visually-hidden">Note</span><input form="' . $form . '" type="text" name="note" value="' . e((string) $credit['note']) . '" maxlength="' . CREDIT_NOTE_MAX . '" placeholder="Note (optional)"></label>' : '')
        . '<small>' . ($credit['username'] ? '@' . e($credit['username']) . ' · ' : '') . 'added ' . e(date('M j, Y', strtotime($credit['created_at']))) . '</small>'
        . '</div>'
        . '<label class="credit-row-hide"><input form="' . $form . '" type="checkbox" name="is_hidden" value="1"' . ($credit['is_hidden'] ? ' checked' : '') . '> Hidden</label>'
        . '<div class="credit-row-actions"><button form="' . $form . '" type="submit" name="action" value="save" class="btn-outline btn-sm">Save</button>'
        . '<button form="' . $form . '" type="submit" name="action" value="delete" class="btn-outline btn-sm is-danger" formnovalidate onclick="return confirm(\'Remove ' . e(addslashes($credit['display_name'])) . ' from the credits?\')">Remove</button></div>'
        . '</li>';
};
?>
<div class="dashboard-head">
    <div><h2>Credits</h2><p class="page-subtitle">Who's thanked on the About page. Pilot testers add their own names from the phone app or Profile; fix, hide or remove any name here.</p></div>
</div>
<?php if ($error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($ok): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>

<section class="settings-card credits-card" id="special" aria-labelledby="special-title">
    <header class="settings-card-head"><div><h3 id="special-title">Special thanks <span class="credits-count"><?php echo count($special); ?></span></h3><p>People who helped beyond the team, shown first under the adviser.</p></div></header>
    <?php if ($special): ?><ul class="credit-list"><?php foreach ($special as $credit) echo $row($credit, true); ?></ul><?php else: ?><p class="muted">No special thanks yet.</p><?php endif; ?>
    <form method="post" action="credits.php" class="credit-add" data-native>
        <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="add_special">
        <input type="text" name="display_name" maxlength="<?php echo CREDIT_NAME_MAX; ?>" placeholder="Name" aria-label="Name" required>
        <input type="text" name="note" maxlength="<?php echo CREDIT_NOTE_MAX; ?>" placeholder="Note (optional)" aria-label="Note">
        <button type="submit" class="btn btn-sm">Add</button>
    </form>
</section>

<section class="settings-card credits-card" id="testers" aria-labelledby="testers-title">
    <header class="settings-card-head"><div><h3 id="testers-title">Pilot testers <span class="credits-count"><?php echo count($testers); ?></span></h3><p>Names people chose for themselves. Hidden ones stay saved but don't show on the About page.</p></div></header>
    <?php if ($testers): ?><ul class="credit-list"><?php foreach ($testers as $credit) echo $row($credit, false); ?></ul><?php else: ?><p class="muted">No pilot testers have added their name yet. The phone app asks each person once after they sign in.</p><?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
