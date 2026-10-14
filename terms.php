<?php
// The terms text lives in the Terms / Privacy / About popup (includes/legal/terms.php); this address opens it.
require_once __DIR__ . '/includes/init.php';

redirect(legal_popup_home('terms'));
