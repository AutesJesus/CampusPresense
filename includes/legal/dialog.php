<?php /* The Terms / Privacy / About popup. Rendered once per page by legal_dialog(); opened by any [data-info-open] link. */ ?>
<dialog class="info-dialog" id="info-dialog" aria-labelledby="info-dialog-title"<?php echo $notice ? ' data-open-tab="about"' : ''; ?>>
    <div class="info-dialog-inner">
        <header class="info-dialog-head">
            <div class="info-dialog-brand"><span class="brand-mark"><?php echo brand_logo(); ?></span><span><strong id="info-dialog-title">Campus Presense</strong><small>Capstone project · Pilot testing</small></span></div>
            <button type="button" class="info-dialog-close" data-info-close aria-label="Close">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
            </button>
        </header>
        <div class="info-tabs" role="tablist" aria-label="Terms, privacy and about">
            <button type="button" role="tab" id="info-tab-terms" aria-controls="info-panel-terms" aria-selected="true" data-info-tab="terms">Terms</button>
            <button type="button" role="tab" id="info-tab-privacy" aria-controls="info-panel-privacy" aria-selected="false" tabindex="-1" data-info-tab="privacy">Privacy</button>
            <button type="button" role="tab" id="info-tab-about" aria-controls="info-panel-about" aria-selected="false" tabindex="-1" data-info-tab="about">About</button>
        </div>
        <div class="info-dialog-body" tabindex="-1" autofocus>
            <div class="legal-doc" role="tabpanel" id="info-panel-terms" aria-labelledby="info-tab-terms"><?php include __DIR__ . '/terms.php'; ?></div>
            <div class="legal-doc" role="tabpanel" id="info-panel-privacy" aria-labelledby="info-tab-privacy" hidden><?php include __DIR__ . '/privacy.php'; ?></div>
            <div class="legal-doc" role="tabpanel" id="info-panel-about" aria-labelledby="info-tab-about" hidden><?php include __DIR__ . '/about.php'; ?></div>
        </div>
        <footer class="info-dialog-foot"><?php echo e(project_copyright()); ?> Made with <span class="legal-heart" aria-label="love">♥</span> for capstone pilot testing.</footer>
    </div>
</dialog>
<script src="<?php echo e($base); ?>assets/js/info-dialog.js?v=<?php echo (int) filemtime(__DIR__ . '/../../assets/js/info-dialog.js'); ?>"></script>
