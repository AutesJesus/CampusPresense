<?php
/**
 * Sex and accessibility / special assistance: chosen at sign-up and changed any time in Profile.
 * Kept so campus safety staff (Admin, DRRM, Security) know who may need help in an emergency, and for counts on the
 * occupancy and heat maps (numbers per building, never names on a map). Disability and pregnancy are sensitive
 * personal information under the Data Privacy Act (RA 10173): see the Privacy notice.
 * Stored as users.sex and one user_accessibility row per need ('need') or type of disability ('pwd'), so counts are
 * simple joins (e.g. people needing assistance per building). Tables are created in db.php.
 */

const SEX_OPTIONS = ['male' => 'Male', 'female' => 'Female', 'prefer_not' => 'Prefer not to say'];
const ASSISTANCE_NEEDS = [
    'pwd' => 'Person with Disability (PWD)',
    'pregnant' => 'Pregnant',
    'senior' => 'Senior Citizen',
    'mobility_temp' => 'Temporary Mobility Limitation',
    'other' => 'Other',
    'prefer_not' => 'Prefer not to say',
];
// Types of disability as listed by the National Council on Disability Affairs (with RA 11215 and RA 10747).
const PWD_TYPES = [
    'visual' => 'Visual disability',
    'deaf' => 'Deaf or hard of hearing',
    'speech' => 'Speech and language impairment',
    'physical' => 'Physical (orthopedic) disability',
    'intellectual' => 'Intellectual disability',
    'learning' => 'Learning disability',
    'mental' => 'Mental disability',
    'psychosocial' => 'Psychosocial disability',
    'cancer' => 'Cancer (RA 11215)',
    'rare' => 'Rare disease (RA 10747)',
];
const ASSISTANCE_OTHER_MAX = 120;

/**
 * The form's sex and assistance choices, cleaned up: ['sex' => key|null, 'needs' => [...], 'pwd' => [...],
 * 'other' => text, 'error' => message|null]. "Prefer not to say" stands alone; PWD needs at least one type.
 */
function accessibility_parse(array $input, bool $requireSex): array
{
    $list = static fn($value, array $allowed): array => array_values(array_intersect(array_keys($allowed), array_map('strval', is_array($value) ? $value : [])));
    $sex = (string) ($input['sex'] ?? '');
    $data = ['sex' => isset(SEX_OPTIONS[$sex]) ? $sex : null, 'needs' => [], 'pwd' => [], 'other' => '', 'error' => null];
    if ($requireSex && $data['sex'] === null) {
        $data['error'] = 'Choose Male, Female or Prefer not to say.';
        return $data;
    }
    if (($input['assistance'] ?? '') !== '1') return $data;
    $needs = $list($input['needs'] ?? [], ASSISTANCE_NEEDS);
    if (in_array('prefer_not', $needs, true)) $needs = ['prefer_not'];
    if (!$needs) {
        $data['error'] = 'Choose the assistance that applies to you, or "Prefer not to say".';
        return $data;
    }
    $data['needs'] = $needs;
    if (in_array('pwd', $needs, true)) {
        $data['pwd'] = $list($input['pwd_types'] ?? [], PWD_TYPES);
        if (!$data['pwd']) $data['error'] = 'Choose the type of disability (you can choose more than one).';
    }
    if (in_array('other', $needs, true)) {
        $other = trim(preg_replace('/\s+/u', ' ', (string) ($input['assistance_other'] ?? '')));
        if (mb_strlen($other) > ASSISTANCE_OTHER_MAX) $data['error'] = 'Keep "Other" to ' . ASSISTANCE_OTHER_MAX . ' characters.';
        $data['other'] = mb_substr($other, 0, ASSISTANCE_OTHER_MAX);
    }
    return $data;
}

/** Saves parsed choices (accessibility_parse) for a person, replacing what they had. */
function accessibility_save(mysqli $conn, int $userId, array $data): void
{
    $other = $data['other'] !== '' ? $data['other'] : null;
    $stmt = $conn->prepare('UPDATE users SET sex = ?, assistance_other = ?, accessibility_updated_at = NOW() WHERE id = ?');
    $stmt->bind_param('ssi', $data['sex'], $other, $userId);
    $stmt->execute();
    $stmt->close();
    $stmt = $conn->prepare('DELETE FROM user_accessibility WHERE user_id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
    $insert = $conn->prepare('INSERT INTO user_accessibility (user_id, kind, code) VALUES (?, ?, ?)');
    foreach (['need' => $data['needs'], 'pwd' => $data['pwd']] as $kind => $codes) {
        foreach ($codes as $code) {
            $insert->bind_param('iss', $userId, $kind, $code);
            $insert->execute();
        }
    }
    $insert->close();
}

/** What a person chose: ['sex' => key|null, 'needs' => [...], 'pwd' => [...], 'other' => text]. */
function accessibility_load(mysqli $conn, int $userId): array
{
    $data = ['sex' => null, 'needs' => [], 'pwd' => [], 'other' => ''];
    $stmt = $conn->prepare('SELECT sex, assistance_other FROM users WHERE id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) return $data;
    $data['sex'] = isset(SEX_OPTIONS[$row['sex'] ?? '']) ? $row['sex'] : null;
    $data['other'] = (string) ($row['assistance_other'] ?? '');
    $stmt = $conn->prepare('SELECT kind, code FROM user_accessibility WHERE user_id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $item) {
        if ($item['kind'] === 'need' && isset(ASSISTANCE_NEEDS[$item['code']])) $data['needs'][] = $item['code'];
        if ($item['kind'] === 'pwd' && isset(PWD_TYPES[$item['code']])) $data['pwd'][] = $item['code'];
    }
    $stmt->close();
    // Keep the list order, not the database's.
    $data['needs'] = array_values(array_intersect(array_keys(ASSISTANCE_NEEDS), $data['needs']));
    $data['pwd'] = array_values(array_intersect(array_keys(PWD_TYPES), $data['pwd']));
    return $data;
}

/** Assistance details are for campus safety staff only (Privacy notice): Admin, DRRM and Security, whatever else a role may open. */
function accessibility_staff_can_see(): bool
{
    return in_array(staff_role(), ['admin', 'drrm', 'security'], true);
}

/** Sex and assistance for many people at once: [user id => ['sex' => key|null, 'needs' => [...], 'pwd' => [...]]]. */
function accessibility_for_users(mysqli $conn, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    $list = implode(',', $ids);
    $out = [];
    foreach ($conn->query("SELECT id, sex FROM users WHERE id IN ({$list})") as $row) {
        $out[(int) $row['id']] = ['sex' => isset(SEX_OPTIONS[$row['sex'] ?? '']) ? $row['sex'] : null, 'needs' => [], 'pwd' => []];
    }
    foreach ($conn->query("SELECT user_id, kind, code FROM user_accessibility WHERE user_id IN ({$list})") as $row) {
        $id = (int) $row['user_id'];
        if (!isset($out[$id])) continue;
        if ($row['kind'] === 'need' && isset(ASSISTANCE_NEEDS[$row['code']])) $out[$id]['needs'][] = $row['code'];
        if ($row['kind'] === 'pwd' && isset(PWD_TYPES[$row['code']])) $out[$id]['pwd'][] = $row['code'];
    }
    foreach ($out as &$person) {
        $person['needs'] = array_values(array_intersect(array_keys(ASSISTANCE_NEEDS), $person['needs']));
        $person['pwd'] = array_values(array_intersect(array_keys(PWD_TYPES), $person['pwd']));
    }
    unset($person);
    return $out;
}

/** One line for staff, e.g. "PWD: Visual disability, Deaf or hard of hearing · Pregnant", or "None given". */
function accessibility_summary(array $data): string
{
    if (!$data['needs']) return 'None given';
    $parts = [];
    foreach ($data['needs'] as $need) {
        if ($need === 'pwd') $parts[] = 'PWD' . ($data['pwd'] ? ': ' . implode(', ', array_map(static fn($type) => PWD_TYPES[$type], $data['pwd'])) : '');
        elseif ($need === 'other') $parts[] = 'Other' . ($data['other'] !== '' ? ': ' . $data['other'] : '');
        else $parts[] = ASSISTANCE_NEEDS[$need];
    }
    return implode(' · ', $parts);
}

/**
 * The sex choice and the "accessibility / special assistance" section, for sign-up and Profile (same fields, same
 * script: assets/js/accessibility-fields.js). $base is the path to the site root from the page ('' or '../').
 */
function accessibility_fields(array $data, string $base, bool $requireSex): string
{
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $open = $data['needs'] !== [];
    $html = '<div class="a11y-fields" data-a11y>';
    $html .= '<fieldset class="a11y-sex"><legend>Sex' . ($requireSex ? '' : ' <span class="settings-optional">optional</span>') . '</legend><div class="settings-options a11y-sex-options">';
    foreach (SEX_OPTIONS as $key => $label) {
        $html .= '<label class="settings-option"><input type="radio" name="sex" value="' . $e($key) . '"' . ($data['sex'] === $key ? ' checked' : '') . ($requireSex ? ' required' : '') . '><span><strong>' . $e($label) . '</strong></span></label>';
    }
    $html .= '</div></fieldset>';
    // One card: the checkbox is its header, and the choices open inside it.
    $html .= '<div class="a11y-box">';
    $html .= '<label class="a11y-toggle"><input type="checkbox" name="assistance" value="1" data-a11y-toggle' . ($open ? ' checked' : '') . '><span><strong>I need accessibility / special assistance</strong><small>Optional · helps campus safety staff assist you in an emergency</small></span></label>';
    $html .= '<div class="a11y-panel" data-a11y-panel' . ($open ? '' : ' hidden') . '>';
    $html .= '<div class="a11y-needs" role="group" aria-label="Accessibility or special assistance">';
    foreach (ASSISTANCE_NEEDS as $key => $label) {
        $html .= '<label class="a11y-option"><input type="checkbox" name="needs[]" value="' . $e($key) . '" data-a11y-need' . (in_array($key, $data['needs'], true) ? ' checked' : '') . '><span>' . $e($label) . '</span></label>';
    }
    $html .= '</div>';
    $html .= '<div class="a11y-pwd" data-a11y-pwd' . (in_array('pwd', $data['needs'], true) ? '' : ' hidden') . '><span class="a11y-label" id="a11y-pwd-label">Type of disability <small>choose all that apply</small></span>';
    $html .= '<details class="a11y-multi" data-a11y-multi><summary aria-labelledby="a11y-pwd-label"><span data-a11y-multi-summary>Choose the type</span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary><div class="a11y-multi-list">';
    foreach (PWD_TYPES as $key => $label) {
        $html .= '<label><input type="checkbox" name="pwd_types[]" value="' . $e($key) . '"' . (in_array($key, $data['pwd'], true) ? ' checked' : '') . '><span>' . $e($label) . '</span></label>';
    }
    $html .= '</div></details></div>';
    $html .= '<div class="a11y-other" data-a11y-other' . (in_array('other', $data['needs'], true) ? '' : ' hidden') . '><label for="assistance_other">What would help? <span class="settings-optional">optional</span></label><input id="assistance_other" name="assistance_other" type="text" maxlength="' . ASSISTANCE_OTHER_MAX . '" value="' . $e($data['other']) . '" placeholder="e.g. Uses a wheelchair, needs help on stairs"></div>';
    $html .= '<p class="a11y-note">Choose all that apply. Only Admin, DRRM and Security can see this; maps show counts, never names. You can change it any time in your profile.</p>';
    $html .= '</div></div></div>';
    $html .= '<script src="' . $e($base) . 'assets/js/accessibility-fields.js?v=' . (int) @filemtime(__DIR__ . '/../assets/js/accessibility-fields.js') . '" defer></script>';
    return $html;
}

/**
 * Counts by sex and by assistance need for active accounts matching $where (an SQL condition on users u, e.g. "on
 * campus now"), for the dashboard and analytics. Numbers only, never names. Assistance numbers ($withNeeds) are for
 * campus safety staff only (accessibility_staff_can_see()).
 * Returns total, sex (male / female / unspecified), sexAnswered, needsAnswered (said yes or no in their profile), and
 * with needs: anyNeed (people with at least one need other than "Prefer not to say"), needs (per code) and pwd (per type).
 */
function accessibility_mix(mysqli $conn, string $where = '1 = 1', bool $withNeeds = true): array
{
    $row = $conn->query("SELECT COUNT(*) AS total, COALESCE(SUM(u.sex = 'male'), 0) AS male, COALESCE(SUM(u.sex = 'female'), 0) AS female,
            COALESCE(SUM(u.sex IN ('male', 'female', 'prefer_not')), 0) AS sex_answered, COALESCE(SUM(u.accessibility_updated_at IS NOT NULL), 0) AS needs_answered
        FROM users u WHERE u.deleted_at IS NULL AND ({$where})")->fetch_assoc();
    $total = (int) $row['total'];
    $mix = ['total' => $total, 'sex' => ['male' => (int) $row['male'], 'female' => (int) $row['female'], 'unspecified' => max(0, $total - (int) $row['male'] - (int) $row['female'])],
        'sexAnswered' => (int) $row['sex_answered'], 'needsAnswered' => (int) $row['needs_answered']];
    if (!$withNeeds) return $mix;
    $mix['needs'] = array_fill_keys(array_keys(array_diff_key(ASSISTANCE_NEEDS, ['prefer_not' => true])), 0);
    $mix['pwd'] = array_fill_keys(array_keys(PWD_TYPES), 0);
    $result = $conn->query("SELECT ua.kind, ua.code, COUNT(DISTINCT u.id) AS people FROM users u INNER JOIN user_accessibility ua ON ua.user_id = u.id
        WHERE u.deleted_at IS NULL AND ({$where}) GROUP BY ua.kind, ua.code");
    while ($need = $result->fetch_assoc()) {
        if ($need['kind'] === 'need' && isset($mix['needs'][$need['code']])) $mix['needs'][$need['code']] = (int) $need['people'];
        if ($need['kind'] === 'pwd' && isset($mix['pwd'][$need['code']])) $mix['pwd'][$need['code']] = (int) $need['people'];
    }
    $mix['anyNeed'] = (int) $conn->query("SELECT COUNT(DISTINCT u.id) AS c FROM users u INNER JOIN user_accessibility ua ON ua.user_id = u.id AND ua.kind = 'need' AND ua.code <> 'prefer_not'
        WHERE u.deleted_at IS NULL AND ({$where})")->fetch_assoc()['c'];
    return $mix;
}

/** Labels for accessibility_mix()'s sex keys. */
const ACCESSIBILITY_SEX_LABELS = ['male' => 'Male', 'female' => 'Female', 'unspecified' => 'Not given'];

