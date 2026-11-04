<?php
/**
 * Usability survey: the System Usability Scale (SUS, Brooke 1996), ten statements answered from 1 (strongly disagree)
 * to 5 (strongly agree), scored 0 to 100. Students and employees answer it in the user portal, staff in the admin
 * portal. One answer per person (answering again replaces it), so the score reflects everyone's latest view.
 * Analytics shows the average, a grade, groups (students, employees, staff) and each statement; never who answered what.
 * The table is created in db.php.
 */

/**
 * The all-positive SUS (Sauro and Lewis 2011): the ten statements all say something good, so people who skim can't
 * answer a negative one the wrong way. Same order and meaning as the classic SUS, in everyday words; scored the same
 * 0–100. Answers given to the classic wording (version 1, half the statements negative) keep their own scoring.
 */
const SUS_VERSION = 2;
const SUS_QUESTIONS = [
    1 => 'I would like to use Campus Presence often.',
    2 => 'Campus Presence is simple, not complicated.',
    3 => 'Campus Presence is easy to use.',
    4 => 'I could use Campus Presence without anyone helping me.',
    5 => 'The parts of Campus Presence work well together.',
    6 => 'Campus Presence feels consistent: similar things work the same way.',
    7 => 'Most people would learn to use Campus Presence quickly.',
    8 => 'Campus Presence is smooth and comfortable to use.',
    9 => 'I feel confident using Campus Presence.',
    10 => 'I could start using Campus Presence without learning a lot first.',
];
/** A short example under each statement, so it is clear what it asks about. */
const SUS_HINTS = [
    1 => 'For example, checking your attendance, the campus map or alerts.',
    2 => 'Just the steps and options you need for simple things.',
    3 => 'You can do what you came to do without trouble.',
    4 => 'No friend, teacher or IT staff had to show you how.',
    5 => 'Attendance, the map, alerts and hotlines feel like one app.',
    6 => 'Buttons, words and screens behave the same on every page.',
    7 => 'Even someone using it for the first time.',
    8 => 'Easy to tap, find things and move around in.',
    9 => 'You know what to do and what will happen.',
    10 => 'It made sense without a lot of explaining.',
];
const SUS_SCALE = [1 => 'Strongly disagree', 2 => 'Disagree', 3 => 'Neutral', 4 => 'Agree', 5 => 'Strongly agree'];
const SUS_COMMENT_MAX = 500;
/** "Which feature do you like most?" (optional): the choices for students and employees, and for staff. */
const SUS_FEATURES = [
    'user' => [
        'attendance' => 'Attendance history', 'campus_id' => 'Campus ID', 'campus_map' => 'Campus map & route to safety',
        'alerts' => 'Alerts & notifications', 'hotlines' => 'Emergency hotlines', 'presence' => 'Count me on campus', 'concerns' => 'Sending concerns',
    ],
    'staff' => [
        'scanner' => 'RFID scanner', 'offline_scanner' => 'Offline scanner', 'occupancy' => 'Occupancy & heat map', 'map_manager' => 'Map Manager',
        'campus_alerts' => 'Campus alerts', 'analytics' => 'Analytics', 'security_logs' => 'Security logs', 'tickets' => 'Concerns (tickets)',
    ],
];

/** Every feature's label, students' and staff's together (for Analytics). */
function sus_feature_labels(): array
{
    return SUS_FEATURES['user'] + SUS_FEATURES['staff'];
}
/** Groups for the results: the answer's role is one of these keys (staff roles all count as Staff). */
const SUS_GROUPS = ['student' => 'Students', 'employee' => 'Employees', 'staff' => 'Staff'];

/**
 * The 0–100 score: each statement counts (answer − 1), the sum times 2.5. For the classic wording (version 1) the
 * even statements were negative and count (5 − answer).
 */
function sus_score(array $answers, int $version = SUS_VERSION): float
{
    $sum = 0;
    foreach (SUS_QUESTIONS as $number => $_) $sum += $version === 1 && $number % 2 === 0 ? (5 - (int) $answers[$number]) : ((int) $answers[$number] - 1);
    return $sum * 2.5;
}

/** An answer to statement $number as it reads in the all-positive wording (classic negative ones flip: 6 − answer). */
function sus_positive_answer(int $number, int $answer, int $version): int
{
    return $version === 1 && $number % 2 === 0 ? 6 - $answer : $answer;
}

/** An adjective for a score (Bangor, Kortum and Miller 2009); 68 is the usual average. */
function sus_grade(float $score): string
{
    return match (true) {
        $score >= 85 => 'Excellent',
        $score >= 72 => 'Good',
        $score >= 52 => 'OK',
        $score >= 38 => 'Poor',
        default => 'Awful',
    };
}

/**
 * The form's answers, checked: ['answers' => [1..10 => 1..5], 'comment' => text, 'favorite' => [feature keys]] or
 * ['error' => message]. $type ('user' or 'staff') decides which favourite features are allowed; several can be picked.
 */
function sus_parse(array $input, string $type = 'user'): array
{
    $answers = [];
    foreach (SUS_QUESTIONS as $number => $_) {
        $value = (int) ($input['q'][$number] ?? 0);
        if ($value < 1 || $value > 5) return ['error' => 'Answer all ten statements (pick one option on each line).'];
        $answers[$number] = $value;
    }
    $comment = trim((string) ($input['comment'] ?? ''));
    if (mb_strlen($comment) > SUS_COMMENT_MAX) return ['error' => 'Keep the comment under ' . SUS_COMMENT_MAX . ' characters.'];
    $allowed = SUS_FEATURES[$type === 'staff' ? 'staff' : 'user'];
    $favorite = array_values(array_intersect(array_keys($allowed), array_map('strval', (array) ($input['favorite_feature'] ?? []))));
    return ['answers' => $answers, 'comment' => $comment, 'favorite' => $favorite];
}

/** Saves (or replaces) one person's answers. $type: 'user' or 'staff'; $role: their role now. */
function sus_save(mysqli $conn, string $type, int $id, string $role, array $answers, string $comment, array $favorite = []): float
{
    $score = sus_score($answers);
    $digits = implode('', array_map('intval', $answers));
    $commentValue = $comment === '' ? null : $comment;
    $favoriteValue = $favorite ? implode(',', $favorite) : null;
    $version = SUS_VERSION;
    $stmt = $conn->prepare('INSERT INTO usability_responses (respondent_type, respondent_id, role, answers, version, score, comment, favorite_feature) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE role = VALUES(role), answers = VALUES(answers), version = VALUES(version), score = VALUES(score), comment = VALUES(comment), favorite_feature = VALUES(favorite_feature), updated_at = NOW()');
    $stmt->bind_param('sissidss', $type, $id, $role, $digits, $version, $score, $commentValue, $favoriteValue);
    $stmt->execute();
    $stmt->close();
    return $score;
}

/**
 * This person's saved answers, or null: ['answers' => [1..10 => n], 'comment', 'score', 'updated_at']. Answers given
 * to the classic wording come back as they read in today's all-positive wording, so the form shows the same opinion.
 */
function sus_load(mysqli $conn, string $type, int $id): ?array
{
    $stmt = $conn->prepare('SELECT answers, version, comment, favorite_feature, score, COALESCE(updated_at, created_at) AS updated_at FROM usability_responses WHERE respondent_type = ? AND respondent_id = ?');
    $stmt->bind_param('si', $type, $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) return null;
    $answers = [];
    foreach (str_split((string) $row['answers']) as $index => $digit) $answers[$index + 1] = sus_positive_answer($index + 1, (int) $digit, (int) $row['version']);
    return ['answers' => $answers, 'comment' => (string) ($row['comment'] ?? ''), 'favorite' => array_values(array_filter(explode(',', (string) ($row['favorite_feature'] ?? '')))), 'score' => (float) $row['score'], 'updated_at' => $row['updated_at']];
}

/**
 * Results for answers given (or last changed) in [$from, $to): responses, mean, median, standard deviation, share at
 * or above 68, grade bands, each group (hidden below ANALYTICS_MIN_GROUP answers) and each statement's average answer.
 */
function sus_summary(mysqli $conn, string $from, string $to): array
{
    $stmt = $conn->prepare('SELECT role, answers, version, score, favorite_feature FROM usability_responses WHERE COALESCE(updated_at, created_at) >= ? AND COALESCE(updated_at, created_at) < ?');
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $scores = array_map(static fn($row) => (float) $row['score'], $rows);
    $count = count($scores);
    $mean = $count ? array_sum($scores) / $count : null;
    $sd = $count > 1 ? sqrt(array_sum(array_map(static fn($score) => ($score - $mean) ** 2, $scores)) / ($count - 1)) : null;
    $bands = array_fill_keys(['Excellent', 'Good', 'OK', 'Poor', 'Awful'], 0);
    foreach ($scores as $score) $bands[sus_grade($score)]++;
    $groups = [];
    foreach ($rows as $row) {
        $group = in_array($row['role'], ['student', 'employee'], true) ? $row['role'] : 'staff';
        $groups[$group][] = (float) $row['score'];
    }
    $groupRows = [];
    foreach (SUS_GROUPS as $key => $label) {
        $groupScores = $groups[$key] ?? [];
        if (!$groupScores) continue;
        $groupRows[] = ['key' => $key, 'label' => $label, 'responses' => count($groupScores), 'small' => count($groupScores) < ANALYTICS_MIN_GROUP,
            'mean' => array_sum($groupScores) / count($groupScores)];
    }
    $items = [];
    foreach (SUS_QUESTIONS as $number => $text) {
        // Every statement as it reads today (all positive), so older answers to the classic wording count the same way.
        $values = array_map(static fn($row) => sus_positive_answer($number, (int) substr((string) $row['answers'], $number - 1, 1), (int) $row['version']), $rows);
        $items[] = ['number' => $number, 'text' => $text, 'positive' => true, 'mean' => $values ? array_sum($values) / count($values) : null];
    }
    // Favourite features: how many people picked each (several per person), most picked first; and how many answered.
    $labels = sus_feature_labels();
    $favorites = [];
    $favoritePeople = 0;
    foreach ($rows as $row) {
        $keys = array_unique(array_filter(explode(',', (string) ($row['favorite_feature'] ?? '')), static fn($key) => isset($labels[$key])));
        if ($keys) $favoritePeople++;
        foreach ($keys as $key) $favorites[$key] = ($favorites[$key] ?? 0) + 1;
    }
    arsort($favorites);
    $favoriteRows = [];
    foreach ($favorites as $key => $picked) $favoriteRows[] = ['key' => $key, 'label' => $labels[$key], 'count' => $picked];
    $histogram = array_fill(0, 10, 0); // 0–9.9, 10–19.9 … 90–100
    foreach ($scores as $score) $histogram[min(9, (int) floor($score / 10))]++;
    return ['histogram' => $histogram, 'responses' => $count, 'mean' => $mean, 'median' => analytics_percentile($scores, 50), 'sd' => $sd,
        'aboveAverage' => count(array_filter($scores, static fn($score) => $score >= 68)), 'bands' => $bands, 'groups' => $groupRows, 'items' => $items,
        'favorites' => $favoriteRows, 'favoriteAnswers' => $favoritePeople];
}

/** The survey form (both portals): ten statements with five choices each, an optional comment and Save. */
function sus_form(?array $saved, string $action, string $type = 'user'): string
{
    $html = '<form class="sus-form" method="post" action="' . e($action) . '" data-native>'
        . '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '"><input type="hidden" name="action" value="save_usability">'
        . '<div class="sus-scale-head" aria-hidden="true"><span></span>' . implode('', array_map(static fn($label) => '<span>' . e($label) . '</span>', SUS_SCALE)) . '</div><ol class="sus-list">';
    foreach (SUS_QUESTIONS as $number => $text) {
        $html .= '<li class="sus-item"><div class="sus-row" role="radiogroup" aria-labelledby="sus-q' . $number . '"><p class="sus-text" id="sus-q' . $number . '"><b>' . $number . '</b><span>' . e($text) . (isset(SUS_HINTS[$number]) ? '<small class="sus-hint">' . e(SUS_HINTS[$number]) . '</small>' : '') . '</span></p><div class="sus-choices">';
        foreach (SUS_SCALE as $value => $label) {
            $checked = ($saved['answers'][$number] ?? 0) === $value ? ' checked' : '';
            $html .= '<label title="' . e($label) . '"><input type="radio" name="q[' . $number . ']" value="' . $value . '" required' . $checked . '><span><b>' . $value . '</b><small>' . e($label) . '</small></span></label>';
        }
        $html .= '</div></div></li>';
    }
    // Optional: the feature they like most, as tappable chips.
    $html .= '</ol><fieldset class="sus-favorite"><legend>Which features do you like most? <small>Optional · pick as many as you like</small></legend><div class="sus-favorite-options">';
    foreach (SUS_FEATURES[$type === 'staff' ? 'staff' : 'user'] as $key => $label) {
        $html .= '<label><input type="checkbox" name="favorite_feature[]" value="' . e($key) . '"' . (in_array($key, $saved['favorite'] ?? [], true) ? ' checked' : '') . '><span>' . e($label) . '</span></label>';
    }
    $html .= '</div></fieldset>';
    return $html . '<label class="sus-comment">Anything else? <small>Optional</small><textarea name="comment" rows="3" maxlength="' . SUS_COMMENT_MAX . '" placeholder="What worked well, what was confusing, what you would change">'
        . e($saved['comment'] ?? '') . '</textarea></label><div class="sus-actions"><button type="submit">' . ($saved ? 'Update my answers' : 'Send my answers') . '</button></div></form>';
}
