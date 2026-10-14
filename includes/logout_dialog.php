<?php
/**
 * "Log out?" confirmation. The sidebar log-out button keeps its own form (so it still works without
 * JavaScript); with JavaScript, clicking it opens this popup instead, and only "Log out" signs out.
 */
function logout_dialog(string $name, bool $userPortal): void
{
    ?>
<dialog class="logout-dialog" id="logout-dialog" aria-labelledby="logout-dialog-title" aria-describedby="logout-dialog-text">
    <form method="post" action="/CampusPresense_2.0/logout.php" data-native>
        <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
        <span class="logout-dialog-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10 17l5-5-5-5m5 5H3m9-9h6a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-6"/></svg></span>
        <h2 id="logout-dialog-title">Log out?</h2>
        <p id="logout-dialog-text">You're signed in as <strong><?php echo e($name); ?></strong>. You'll need your password to sign back in.</p>
        <?php if ($userPortal): ?><p class="logout-dialog-note">The offline copy of the campus map will also be removed from this device.</p><?php endif; ?>
        <div class="logout-dialog-actions">
            <button type="button" class="btn-outline" data-logout-cancel autofocus>Stay signed in</button>
            <button type="submit" class="btn-danger">Log out</button>
        </div>
    </form>
</dialog>
<script>
(() => {
    const dialog = document.getElementById('logout-dialog');
    if (!dialog || window.campusLogoutDialog) return;
    window.campusLogoutDialog = true;
    // The sidebar button opens the popup instead of signing out straight away.
    document.addEventListener('click', (event) => {
        const button = event.target.closest('.sidebar-logout');
        if (!button || dialog.contains(button)) return;
        event.preventDefault();
        dialog.showModal();
    });
    dialog.querySelector('[data-logout-cancel]').addEventListener('click', () => dialog.close());
    // A click on the dimmed backdrop closes it, like Esc.
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
    dialog.querySelector('form').addEventListener('submit', () => {
        const confirm = dialog.querySelector('[type="submit"]');
        confirm.disabled = true;
        confirm.textContent = 'Logging out…';
    });
})();
</script>
    <?php
}
