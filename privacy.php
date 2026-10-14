<?php
// The privacy text lives in the Terms / Privacy / About popup (includes/legal/privacy.php); this address opens it.
require_once __DIR__ . '/includes/init.php';

redirect(legal_popup_home('privacy'));
