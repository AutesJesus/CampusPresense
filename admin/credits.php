<?php
// Saves Credits changes from Advanced settings > Manage credits (includes/credits.php, credits_admin_panel): add
// "Special thanks", and edit, hide or remove the names pilot testers chose (they're public, so fix one here if needed).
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
    $anchor = '?credits=open#' . (($credit['kind'] ?? ($_POST['kind'] ?? 'special')) === 'tester' ? 'testers' : 'special');
    $name = credits_clean_name((string) ($_POST['display_name'] ?? ''));
    $note = trim((string) preg_replace('/\s+/u', ' ', (string) ($_POST['note'] ?? '')));
    if (mb_strlen($note) > CREDIT_NOTE_MAX) $note = mb_substr($note, 0, CREDIT_NOTE_MAX);

    if ($action === 'add_special') {
        if ($name === null) { flash('error', 'Use 2 to ' . CREDIT_NAME_MAX . ' letters, numbers and spaces for the name.'); redirect('backup.php?credits=open#special'); }
        $stmt = $conn->prepare("INSERT INTO credits (kind, display_name, note, sort_order) SELECT 'special', ?, NULLIF(?, ''), COALESCE(MAX(sort_order), 0) + 1 FROM credits WHERE kind = 'special'");
        $stmt->bind_param('ss', $name, $note);
        $stmt->execute();
        $newId = (int) $conn->insert_id;
        $stmt->close();
        admin_audit_log($conn, 'credit_added', 'credit', $newId, ['name' => $name, 'kind' => 'special']);
        flash('ok', "{$name} was added to Special thanks.");
        redirect('backup.php?credits=open#special');
    }
    if (!$credit) { flash('error', 'That credit no longer exists.'); redirect('backup.php?credits=open'); }
    if ($action === 'save') {
        if ($name === null) { flash('error', 'Use 2 to ' . CREDIT_NAME_MAX . ' letters, numbers and spaces for the name.'); redirect('backup.php' . $anchor); }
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
    redirect('backup.php' . $anchor);
}

// Credits are managed in Advanced settings > Manage credits (a popup); this page only saves, then goes back there.
redirect('backup.php?credits=open');
