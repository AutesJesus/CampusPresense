<?php if (admin_can('users.manage')):
// Temporary user (RFID only, no sign-in): add one from a card number ([data-temporary-add], Dashboard and User
// Management), or add / edit the details of a tapped card ([data-temporary-scan], Scan History) or of a listed
// temporary user ([data-temporary-profile]). Adding always posts to users.php, which lists them afterwards.
$temporaryOld = $_SESSION['temporary_old'] ?? [];
unset($_SESSION['temporary_old']);
$temporaryOpenAdd = isset($_GET['add_temporary']);
// Added from the Dashboard, RFID Scanner or Scan History: users.php sends staff back here with the result.
$temporaryNotice = $_SESSION['temporary_notice'] ?? null;
unset($_SESSION['temporary_notice']);
?>
<?php if (is_array($temporaryNotice)): ?>
<div class="alert alert-<?php echo $temporaryNotice[0] === 'ok' ? 'ok' : 'error'; ?> temporary-notice" role="<?php echo $temporaryNotice[0] === 'ok' ? 'status' : 'alert'; ?>" data-temporary-notice style="position:fixed;right:20px;bottom:20px;z-index:1000;max-width:380px;box-shadow:0 8px 24px rgba(0,0,0,.18)"><?php echo e($temporaryNotice[1]); ?></div>
<?php endif; ?>
<dialog class="report-sheet history-report-sheet assign-card-dialog temporary-user-dialog" id="temporary-user-dialog" aria-labelledby="temporary-user-title"<?php echo $temporaryOpenAdd ? ' data-open-add' : ''; ?>>
    <form method="post" action="<?php echo e($temporaryFormAction ?? 'scan_history.php'); ?>" enctype="multipart/form-data" data-native data-temporary-form>
        <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="save_temporary" data-temporary-action>
        <input type="hidden" name="scan_id" data-temporary-scan-id>
        <input type="hidden" name="profile_id" data-temporary-profile-id>
        <input type="hidden" name="temporary_back" value="<?php echo e(basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''))); ?>">
        <header class="report-sheet-head"><div class="report-sheet-title"><h2 id="temporary-user-title" data-temporary-title>Temporary user</h2><p data-temporary-intro>For RFID only: their card works at the gate without an account. When they register, their taps move to them.</p></div></header>
        <div class="report-sheet-body temporary-user-fields">
            <label class="is-wide" data-temporary-card-field hidden>RFID card number<input name="rfid_number" maxlength="64" autocomplete="off" spellcheck="false" class="settings-mono" placeholder="Tap the card on the reader, or type its number" value="<?php echo e($temporaryOld['rfid_number'] ?? ''); ?>" data-temporary-card></label>
            <label class="is-wide">Full name<input name="full_name" maxlength="200" required autocomplete="off" data-temporary-full-name value="<?php echo e($temporaryOld['full_name'] ?? ''); ?>"></label>
            <label>School ID number<input name="student_id" maxlength="30" required autocomplete="off" data-temporary-student-id value="<?php echo e($temporaryOld['student_id'] ?? ''); ?>"></label>
            <label>Gender<select name="sex" required data-temporary-sex><option value="" disabled<?php echo empty($temporaryOld['sex']) ? ' selected' : ''; ?>>Choose…</option><?php foreach (SEX_OPTIONS as $key => $label): ?><option value="<?php echo e($key); ?>"<?php echo ($temporaryOld['sex'] ?? '') === $key ? ' selected' : ''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select></label>
            <label>Course<select name="course" required data-temporary-course><?php echo program_options($conn, (string) ($temporaryOld['course'] ?? ''), ['student']); ?></select></label>
            <label>Year level<select name="year_level" required data-temporary-year><option value="" disabled<?php echo empty($temporaryOld['year_level']) ? ' selected' : ''; ?>>Choose…</option><?php foreach ([1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th', 5 => '5th'] as $year => $label): ?><option value="<?php echo $year; ?>"<?php echo ($temporaryOld['year_level'] ?? '') === (string) $year ? ' selected' : ''; ?>><?php echo $label; ?> year</option><?php endforeach; ?></select></label>
            <div class="is-wide">
                <img data-temporary-photo-preview alt="Temporary profile preview" width="80" height="80" style="object-fit:cover;border-radius:50%;margin-bottom:12px" hidden>
                <label>Profile picture <span class="muted">(optional)</span><input type="file" name="temporary_photo" accept="image/jpeg,image/png,image/webp" data-temporary-photo></label>
                <small class="muted">JPG, PNG or WebP, up to 5 MB. Leave empty to keep the current picture.</small>
                <label data-temporary-remove-label hidden><input type="checkbox" name="remove_temporary_photo" value="1" data-temporary-remove> Remove current picture</label>
            </div>
        </div>
        <footer class="report-sheet-foot"><button type="button" class="btn-outline" data-temporary-close>Cancel</button><button type="submit" data-temporary-submit>Save temporary info</button></footer>
    </form>
</dialog>
<script>
(() => {
    window.campusTemporaryDialogController?.abort();
    const controller = new AbortController();
    window.campusTemporaryDialogController = controller;
    const dialog = document.getElementById('temporary-user-dialog');
    const form = dialog.querySelector('[data-temporary-form]');
    const savePath = form.getAttribute('action');
    const field = (name) => dialog.querySelector(`[data-temporary-${name}]`);
    const photo = field('photo'), preview = field('photo-preview'), remove = field('remove'), card = field('card');
    let currentPhoto = '', objectUrl = '';
    const showPhoto = (src) => {
        preview.hidden = !src;
        if (src) preview.src = src; else preview.removeAttribute('src');
    };
    const clearObjectUrl = () => { if (objectUrl) URL.revokeObjectURL(objectUrl); objectUrl = ''; };
    const choose = (select, value) => { select.value = value || ''; if (select.value !== (value || '')) select.selectedIndex = 0; };
    // adding: a new temporary user from a card number; otherwise the details of a tap or a listed temporary user.
    const open = (data, adding, keepTyped = false) => {
        form.setAttribute('action', adding ? 'users.php' : savePath);
        field('action').value = adding ? 'add_temporary' : 'save_temporary';
        field('scan-id').value = data.temporaryScan || '';
        field('profile-id').value = data.temporaryProfile || '';
        field('card-field').hidden = !adding;
        card.required = adding;
        field('title').textContent = adding ? 'Add temporary user' : 'Temporary user details';
        field('submit').textContent = adding ? 'Add temporary user' : 'Save temporary info';
        if (!keepTyped) {
            card.value = '';
            field('full-name').value = data.temporaryName || '';
            field('student-id').value = data.temporaryStudent || '';
            choose(field('course'), data.temporaryCourse);
            choose(field('year'), data.temporaryYear);
            choose(field('sex'), data.temporarySex);
        }
        clearObjectUrl();
        photo.value = '';
        remove.checked = false;
        currentPhoto = data.temporaryPhoto ? '../' + data.temporaryPhoto : '';
        field('remove-label').hidden = !currentPhoto;
        showPhoto(currentPhoto);
        dialog.showModal();
        (adding ? card : field('full-name')).focus();
    };
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-temporary-scan], [data-temporary-profile], [data-temporary-add]');
        if (!button) return;
        open(button.dataset, button.hasAttribute('data-temporary-add'));
    }, { signal: controller.signal });
    // Card readers type the number and press Enter: go on to the name instead of sending the form.
    card.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        if (card.value.trim()) field('full-name').focus();
    });
    dialog.querySelector('[data-temporary-close]').addEventListener('click', () => dialog.close());
    photo.addEventListener('change', () => {
        clearObjectUrl();
        if (photo.files[0]) {
            remove.checked = false;
            objectUrl = URL.createObjectURL(photo.files[0]);
        }
        showPhoto(objectUrl || (remove.checked ? '' : currentPhoto));
    });
    remove.addEventListener('change', () => {
        if (remove.checked) { photo.value = ''; clearObjectUrl(); }
        showPhoto(remove.checked ? '' : currentPhoto);
    });
    dialog.addEventListener('close', clearObjectUrl);
    controller.signal.addEventListener('abort', clearObjectUrl, { once: true });
    // Not saved last time: open again with what was typed.
    if (dialog.hasAttribute('data-open-add')) open({}, true, true);
    // Delete (Temporary Users list): ask first. The list is reloaded by AJAX, so listen on the document.
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-temporary-delete]');
        if (button && !confirm(`Delete the temporary user ${button.dataset.temporaryDelete}?\n\nTheir card will be unknown at the gate again. Past taps stay in Scan History.`)) event.preventDefault();
    }, { signal: controller.signal });
    // The "added" message fades on its own; an error stays until the form is closed.
    const notice = document.querySelector('[data-temporary-notice]');
    if (notice && notice.classList.contains('alert-ok')) setTimeout(() => notice.remove(), 5000);
    dialog.addEventListener('close', () => notice?.remove(), { signal: controller.signal });
})();
</script>
<?php endif; ?>
