<?php
// "Rate Campus Presence": the usability survey (System Usability Scale, includes/usability.php) for staff (admin portal).
// One answer per person; answering again replaces it. Results show in Analytics as totals only.
require_once __DIR__ . '/../includes/init.php';
require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_usability') {
    $parsed = sus_parse($_POST, 'staff');
    if (isset($parsed['error'])) {
        flash('error', $parsed['error']);
    } else {
        $score = sus_save($conn, 'staff', (int) current_admin()['id'], staff_role(), $parsed['answers'], $parsed['comment'], $parsed['favorite']);
        flash('ok', 'Thank you! Your answers were saved (your score: ' . number_format($score, 1) . ' out of 100). You can change them any time.');
    }
    redirect('feedback.php');
}

$saved = sus_load($conn, 'staff', (int) current_admin()['id']);
$error = flash('error');
$ok = flash('ok');
$activeNav = 'feedback';
$pageTitle = 'Rate Campus Presence | Campus Presence';
$pageHeading = 'Rate Campus Presence';
require __DIR__ . '/../includes/admin_layout_start.php';
?>
<div class="dashboard-head">
    <div><h2>Rate Campus Presence</h2><p class="page-subtitle">Ten quick statements about using the system: about two minutes. Your answers help improve it and are only reported as totals.</p></div>
</div>
<?php if ($error): ?><div class="alert alert-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($ok): ?><div class="alert alert-ok" role="status"><?php echo e($ok); ?></div><?php endif; ?>
<section class="card sus-card">
    <?php if ($saved): ?><p class="sus-saved">You answered on <?php echo e(date('M j, Y', strtotime($saved['updated_at']))); ?>. Change any answer below and save again.</p><?php endif; ?>
    <p class="sus-intro">Read each sentence and pick how much you agree, from <b>1 (strongly disagree)</b> to <b>5 (strongly agree)</b>. Every sentence describes something good, so pick 5 when it is completely true for you. There are no right or wrong answers: think about Campus Presence as a whole (the pages you use for your work, like the scanner, the map, alerts and reports).</p>
    <?php echo sus_form($saved, 'feedback.php', 'staff'); ?>
</section>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
