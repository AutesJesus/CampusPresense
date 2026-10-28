<?php
/**
 * Credits on the About page, besides the team and adviser (includes/legal/about.php):
 *   special  "Special thanks", added by administrators
 *   tester   pilot testers who chose to be named: the phone app asks once after signing in (credits_prompt_due()),
 *            and people can change or remove their name in Profile. One per account.
 * Names are public, so administrators can edit or hide any of them on admin/credits.php.
 */

const CREDIT_KINDS = ['special' => 'Special thanks', 'tester' => 'Pilot testers'];
const CREDIT_NAME_MAX = 40;
const CREDIT_NOTE_MAX = 80;

/** A tidy display name, or null when it can't be used (2 to 40 letters, numbers, spaces and simple punctuation). */
function credits_clean_name(string $name): ?string
{
    $name = trim((string) preg_replace('/\s+/u', ' ', $name));
    if (mb_strlen($name) < 2 || mb_strlen($name) > CREDIT_NAME_MAX) return null;
    return preg_match("/^[\\p{L}\\p{M}\\p{N} .,'’\\-_&()!]+$/u", $name) ? $name : null;
}

/** Credits of one kind, in display order. Hidden ones only for the admin page. */
function credits_list(mysqli $conn, string $kind, bool $withHidden = false): array
{
    $sql = 'SELECT c.id, c.kind, c.user_id, c.display_name, c.note, c.is_hidden, c.created_at, u.username
        FROM credits c LEFT JOIN users u ON u.id = c.user_id WHERE c.kind = ?' . ($withHidden ? '' : ' AND c.is_hidden = 0')
        . ' ORDER BY c.sort_order, c.created_at, c.id';
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('s', $kind);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** This person's tester credit, if they have one. */
function credits_for_user(mysqli $conn, int $userId): ?array
{
    $stmt = $conn->prepare("SELECT id, display_name, is_hidden FROM credits WHERE kind = 'tester' AND user_id = ? LIMIT 1");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** Adds or renames this person's tester credit. A credit hidden by an administrator stays hidden. */
function credits_save_user(mysqli $conn, int $userId, string $name): void
{
    $clean = credits_clean_name($name);
    if ($clean === null) throw new InvalidArgumentException('Use 2 to ' . CREDIT_NAME_MAX . ' letters, numbers and spaces for your name in the credits.');
    $stmt = $conn->prepare("INSERT INTO credits (kind, user_id, display_name) VALUES ('tester', ?, ?) ON DUPLICATE KEY UPDATE display_name = VALUES(display_name), updated_at = NOW()");
    $stmt->bind_param('is', $userId, $clean);
    $stmt->execute();
    $stmt->close();
    credits_mark_prompted($conn, $userId);
}

function credits_remove_user(mysqli $conn, int $userId): void
{
    $stmt = $conn->prepare("DELETE FROM credits WHERE kind = 'tester' AND user_id = ?");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
}

/** Asked (answered or skipped): the phone app won't ask again. */
function credits_mark_prompted(mysqli $conn, int $userId): void
{
    $stmt = $conn->prepare('UPDATE users SET credit_prompted_at = NOW() WHERE id = ? AND credit_prompted_at IS NULL');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
}

/** The phone app's thank-you and "name in the credits?" question: once per account, inside the app only. */
function credits_prompt_due(mysqli $conn, int $userId): bool
{
    if (!is_user_app() || $userId <= 0) return false;
    $stmt = $conn->prepare('SELECT credit_prompted_at FROM users WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row !== null && $row['credit_prompted_at'] === null && credits_for_user($conn, $userId) === null;
}

/**
 * The phone app's one-time thank-you for pilot testing, which offers a place in the credits: their own name, another
 * name, or no thanks (user/credit.php). Empty when it isn't due.
 */
function credits_prompt_dialog(mysqli $conn, array $profile): string
{
    if (!credits_prompt_due($conn, (int) ($profile['id'] ?? 0))) return '';
    $realName = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''));
    $realOk = credits_clean_name($realName) !== null;
    return '<dialog class="dl-thanks credit-ask" id="credit-ask" aria-labelledby="credit-ask-title">'
        . '<span class="dl-thanks-mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 20.5s-7.5-4.6-7.5-10.2A4.3 4.3 0 0 1 12 7.4a4.3 4.3 0 0 1 7.5 2.9c0 5.6-7.5 10.2-7.5 10.2Z"/></svg></span>'
        . '<h2 id="credit-ask-title" tabindex="-1">Thank you for joining the pilot test!</h2>'
        . '<p class="dl-thanks-lead">You\'re one of the first people using Campus Presense, our capstone project at EVSU – Ormoc City Campus. '
        . 'Every scan, report and bit of feedback helps us make it better. We truly appreciate your time.</p>'
        . '<form method="post" action="credit.php" class="credit-ask-form" data-native>'
        . '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">'
        . '<fieldset><legend>May we thank you in the credits?</legend>'
        . '<p class="credit-ask-hint">Your name appears with the pilot testers on the About page, where anyone can see it.</p>'
        . ($realOk ? '<label class="credit-ask-option"><input type="radio" name="name_choice" value="real" checked><span><strong>' . e($realName) . '</strong><small>Your name</small></span></label>' : '')
        . '<label class="credit-ask-option"><input type="radio" name="name_choice" value="custom"' . ($realOk ? '' : ' checked') . '><span><strong>Another name</strong><small>A nickname or how you\'d like to be credited</small></span></label>'
        . '<input class="credit-ask-input" type="text" name="credit_name" maxlength="' . CREDIT_NAME_MAX . '" placeholder="e.g. Moka" autocomplete="nickname" aria-label="Name in the credits"' . ($realOk ? ' hidden' : '') . '>'
        . '</fieldset>'
        . '<div class="dl-thanks-actions"><button type="submit" name="action" value="skip" class="dl-button is-quiet" formnovalidate>No thanks</button><button type="submit" name="action" value="save" class="dl-button">Add me to the credits</button></div>'
        . '<p class="app-choice-foot">You can change or remove it any time in Profile.</p>'
        . '</form></dialog>'
        . "<script>(() => { const dialog = document.getElementById('credit-ask'); if (!dialog || !dialog.showModal) return;"
        . " const input = dialog.querySelector('.credit-ask-input');"
        . " const sync = () => { const custom = dialog.querySelector('input[name=name_choice]:checked')?.value === 'custom'; input.hidden = !custom; input.required = custom; if (custom) input.focus(); };"
        . " dialog.querySelectorAll('input[name=name_choice]').forEach((radio) => radio.addEventListener('change', sync));"
        . " dialog.showModal(); dialog.querySelector('h2').focus(); input.required = !input.hidden; })();</script>";
}
