<?php if (admin_can('users.manage')): ?>
<dialog class="report-sheet history-report-sheet assign-card-dialog" id="temporary-user-dialog" aria-labelledby="temporary-user-title">
    <form method="post" action="<?php echo e($temporaryFormAction ?? 'scan_history.php'); ?>" enctype="multipart/form-data" data-native>
        <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="save_temporary">
        <input type="hidden" name="scan_id" data-temporary-scan-id>
        <header class="report-sheet-head"><div class="report-sheet-title"><h2 id="temporary-user-title">Temporary RFID details</h2><p>Identify this card until its owner registers an account.</p></div></header>
        <div class="report-sheet-body">
            <label>Full name<input name="full_name" maxlength="200" required autocomplete="name" data-temporary-full-name></label>
            <label>Student ID<input name="student_id" maxlength="30" required data-temporary-student-id></label>
            <div>
                <img data-temporary-photo-preview alt="Temporary profile preview" width="80" height="80" style="object-fit:cover;border-radius:50%;margin-bottom:12px" hidden>
                <label>Profile picture <span class="muted">(optional)</span><input type="file" name="temporary_photo" accept="image/jpeg,image/png,image/webp" data-temporary-photo></label>
                <small class="muted">JPG, PNG or WebP, up to 5 MB. Leave empty to keep the current picture.</small>
                <label data-temporary-remove-label hidden><input type="checkbox" name="remove_temporary_photo" value="1" data-temporary-remove> Remove current picture</label>
            </div>
            <p class="muted">Future taps record entry and exit under these temporary details. You can assign this card to a registered account later.</p>
        </div>
        <footer class="report-sheet-foot"><button type="button" class="btn-outline" data-temporary-close>Cancel</button><button type="submit">Save temporary info</button></footer>
    </form>
</dialog>
<script>
(() => {
    window.campusTemporaryDialogController?.abort();
    const controller = new AbortController();
    window.campusTemporaryDialogController = controller;
    const dialog = document.getElementById('temporary-user-dialog');
    const photo = dialog.querySelector('[data-temporary-photo]');
    const preview = dialog.querySelector('[data-temporary-photo-preview]');
    const remove = dialog.querySelector('[data-temporary-remove]');
    let currentPhoto = '', objectUrl = '';
    const showPhoto = (src) => {
        preview.hidden = !src;
        if (src) preview.src = src; else preview.removeAttribute('src');
    };
    const clearObjectUrl = () => { if (objectUrl) URL.revokeObjectURL(objectUrl); objectUrl = ''; };
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-temporary-scan]');
        if (!button) return;
        dialog.querySelector('[data-temporary-scan-id]').value = button.dataset.temporaryScan;
        dialog.querySelector('[data-temporary-full-name]').value = button.dataset.temporaryName || '';
        dialog.querySelector('[data-temporary-student-id]').value = button.dataset.temporaryStudent || '';
        clearObjectUrl();
        photo.value = '';
        remove.checked = false;
        currentPhoto = button.dataset.temporaryPhoto ? '../' + button.dataset.temporaryPhoto : '';
        dialog.querySelector('[data-temporary-remove-label]').hidden = !currentPhoto;
        showPhoto(currentPhoto);
        dialog.showModal();
        dialog.querySelector('[data-temporary-full-name]').focus();
    }, { signal: controller.signal });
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
})();
</script>
<?php endif; ?>
