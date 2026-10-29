<?php
/* About text and the team, shown in the Terms / Privacy / About popup (see legal_dialog()).
   Uses $base (path to the site root), $canEditPhotos, $notice and $returnTo from legal_dialog(). */
$initials = static fn(string $name): string => implode('', array_map(static fn(string $part): string => strtoupper($part[0]), array_slice(preg_split('/\s+/', $name), 0, 2)));
/** A person's round photo (or initials). For administrators it doubles as a hidden "change photo" control. */
$avatar = static function (array $person) use ($base, $canEditPhotos, $returnTo, $initials): string {
    $photo = team_photo_url($person['key']);
    $face = $photo ? '<img src="' . e($base . $photo) . '" alt="" loading="lazy">' : e($initials($person['name']));
    if (!$canEditPhotos) {
        return '<span class="about-avatar' . ($photo ? ' has-photo' : '') . '" aria-hidden="true">' . $face . '</span>';
    }
    return '<span class="about-avatar is-editable' . ($photo ? ' has-photo' : '') . '">' . $face
        . '<form method="post" action="' . e($base) . 'about.php" enctype="multipart/form-data" data-native>'
        . '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '"><input type="hidden" name="photo_key" value="' . e($person['key']) . '"><input type="hidden" name="return_to" value="' . e($returnTo) . '">'
        . '<label class="about-photo-edit" title="Change photo"><span class="visually-hidden">Change photo of ' . e($person['name']) . '</span>'
        . '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg>'
        . '<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" onchange="this.form.submit()"></label>'
        . ($photo ? '<button class="about-photo-remove" type="submit" name="photo_action" value="remove" title="Remove photo" onclick="return confirm(\'Remove this photo?\')"><span class="visually-hidden">Remove photo of ' . e($person['name']) . '</span>×</button>' : '')
        . '</form></span>';
};
?>
<p class="legal-updated">Capstone project · Pilot testing</p>
<h2 class="legal-title">About Campus Presense</h2>
<?php if ($notice): ?><p class="about-notice is-<?php echo $notice[0] === 'ok' ? 'ok' : 'error'; ?>" role="status"><?php echo e($notice[1]); ?></p><?php endif; ?>
<p class="legal-lead">Campus Presense is an RFID campus attendance and safety system. Tap your campus ID at the gate to record your entry and exit, check your attendance, find the safest route on the campus map, reach emergency hotlines, and get campus alerts when it matters.</p>
<p class="legal-pilot"><strong>For capstone pilot testing.</strong> This system was built as a capstone project and is currently being pilot tested. It is not yet an official school system, so features may change. Thank you for helping us test it!</p>

<section class="about-people about-crew">
    <h2 class="about-team-name"><span class="about-team-logo" aria-hidden="true"><?php echo ant_tekk_mark(); ?></span><span>Made by ANT<b>-</b>TEKK</span></h2>
    <div class="about-team">
        <?php foreach (PROJECT_TEAM as $member): ?>
            <article class="about-card">
                <?php echo $avatar($member); ?>
                <div>
                    <h3><?php echo e($member['name']); ?></h3>
                    <p class="about-role"><?php echo e($member['role']); ?></p>
                    <a class="about-email" href="mailto:<?php echo e($member['email']); ?>"><?php echo e($member['email']); ?></a>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</section>

<section class="about-people about-crew about-advising">
    <h2>Capstone adviser</h2>
    <div class="about-team">
        <article class="about-card about-adviser">
            <?php echo $avatar(PROJECT_ADVISER); ?>
            <div>
                <h3><?php echo e(PROJECT_ADVISER['name']); ?></h3>
                <p class="about-role"><?php echo e(PROJECT_ADVISER['role']); ?></p>
            </div>
        </article>
    </div>
</section>

<?php
// Special thanks: the pilot testers who chose to be named, plus anyone an administrator adds (admin/credits.php).
$creditsConn = $GLOBALS['conn'] ?? null;
$specialThanks = $creditsConn ? credits_list($creditsConn, 'special') : [];
$pilotTesters = $creditsConn ? credits_list($creditsConn, 'tester') : [];
?>
<section class="about-people about-special">
    <h2><span class="about-thanks-heart" aria-hidden="true">♥</span> Special thanks</h2>
    <p class="about-testers-lead">To our pilot testers: thank you for trying Campus Presense first, for your time, and for every scan, report and bit of feedback that helped us make it better.</p>
    <?php if ($specialThanks || $pilotTesters): ?>
    <ul class="about-testers">
        <?php foreach ($specialThanks as $credit): ?><li class="is-special"<?php echo $credit['note'] ? ' title="' . e($credit['note']) . '"' : ''; ?>><?php echo e($credit['display_name']); ?></li><?php endforeach; ?>
        <?php foreach ($pilotTesters as $credit): ?><li><?php echo e($credit['display_name']); ?></li><?php endforeach; ?>
    </ul>
    <?php else: ?>
    <p class="about-testers-lead">Testing the phone app? You'll be asked if you'd like your name here.</p>
    <?php endif; ?>
</section>

<section>
    <h2>Questions or feedback</h2>
    <p>Found a bug or have an idea during the pilot? Email any member of the team, or read the <a href="<?php echo e($base); ?>terms.php" data-info-open="terms">Terms and Conditions</a> and <a href="<?php echo e($base); ?>privacy.php" data-info-open="privacy">Privacy Notice</a> to learn how your data is handled.</p>
    <p class="about-signoff">Made with <span class="legal-heart" aria-label="love">♥</span></p>
</section>
