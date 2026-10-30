        </main>
    </div>
</div>
<script>
    const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
    document.querySelectorAll('form[method="post" i]').forEach((form) => {
        if (!form.querySelector('input[name="_csrf"]')) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = '_csrf';
            input.value = csrfToken;
            form.appendChild(input);
        }
    });
</script>
<script src="../assets/js/notification-bell.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/notification-bell.js'); ?>"></script>
<script src="../assets/js/sidebar.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/sidebar.js'); ?>"></script>
<script src="../assets/js/password-toggle.js"></script>
<script src="../assets/js/rfid-keyboard.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/rfid-keyboard.js'); ?>"></script>
<script src="../assets/js/dashboard-live.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/dashboard-live.js'); ?>"></script>
<script src="../assets/js/ajax-forms.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/ajax-forms.js'); ?>"></script>
<script src="../assets/js/scan-queue.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/scan-queue.js'); ?>"></script>
<script src="../assets/js/scan-queue-ui.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/scan-queue-ui.js'); ?>"></script>
<script src="../assets/js/admin-offline.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/admin-offline.js'); ?>"></script>
<script src="../assets/js/offline-banner.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/offline-banner.js'); ?>"></script>
<script src="../assets/js/motion.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/motion.js'); ?>"></script>
<script src="../assets/js/rfid-reveal.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/rfid-reveal.js'); ?>"></script>
<script src="../assets/js/table-cards.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/table-cards.js'); ?>"></script>
<script src="../assets/js/print.js?v=<?php echo (int) filemtime(__DIR__ . '/../assets/js/print.js'); ?>"></script>
<?php legal_dialog('../'); ?>
<?php logout_dialog($layoutAdminName ?? 'Admin', false); ?>
</body>
</html>
