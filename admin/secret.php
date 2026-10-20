<?php
// A hidden page reached from the unlocked Advanced database settings. A placeholder for now.
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/data_reset.php';
require_admin();
require_permission('backup.manage');

if (!data_reset_unlocked((int) current_admin()['id'])) {
    flash('error', 'Unlock Advanced database settings first.');
    redirect('backup.php#reset');
}

$activeNav = 'backup';
$pageTitle = 'Secret | Campus Presense';
$pageHeading = 'Advanced settings';
require __DIR__ . '/../includes/admin_layout_start.php';
?>
<section class="card secret-page" aria-labelledby="secret-title">
    <span class="secret-page-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3l1.9 5.6L19.5 10l-5.6 1.9L12 17.5l-1.9-5.6L4.5 10l5.6-1.4z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/></svg></span>
    <h3 id="secret-title">Hello</h3>
    <p>We are going to use this page for something.</p>
    <a class="btn btn-outline btn-sm" href="backup.php#reset">Back to Advanced settings</a>
</section>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
