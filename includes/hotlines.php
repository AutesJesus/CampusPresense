<?php
/**
 * Emergency hotlines: admins keep the list, users see it (call, text, copy) — also offline.
 */

/** Categories: label, colour and an icon (24×24 stroke paths). */
const HOTLINE_CATEGORIES = [
    'police' => ['label' => 'Police', 'color' => '#2f5fd0', 'icon' => '<path d="M12 3 4.5 6v5.5c0 4.6 3.2 8.2 7.5 9.5 4.3-1.3 7.5-4.9 7.5-9.5V6L12 3Z"/><path d="m12 8.2 1.2 2.4 2.6.4-1.9 1.8.5 2.6-2.4-1.3-2.4 1.3.5-2.6-1.9-1.8 2.6-.4L12 8.2Z"/>'],
    'fire' => ['label' => 'Fire department', 'color' => '#e2531e', 'icon' => '<path d="M12 21c-3.9 0-6.5-2.6-6.5-6.2 0-3.5 2.6-5.6 3.9-8.3.6 1.7 1.6 2.8 2.8 3.4C12.6 7.4 13.6 5 15.6 3c.4 3.2 2.9 5.4 2.9 9.6 0 5-2.9 8.4-6.5 8.4Z"/><path d="M12 21c-1.6 0-2.8-1.2-2.8-2.9 0-1.9 1.6-2.7 2.3-4.3 1.3 1 3.3 2.4 3.3 4.4 0 1.6-1.2 2.8-2.8 2.8Z"/>'],
    'hospital' => ['label' => 'Hospital & medical', 'color' => '#d2344a', 'icon' => '<path d="M4 21V7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v14M2.5 21h19"/><path d="M12 8.5v5M9.5 11h5M10 21v-3.5h4V21"/>'],
    'ambulance' => ['label' => 'Ambulance & rescue', 'color' => '#c2410c', 'icon' => '<path d="M3 16.5V8a1 1 0 0 1 1-1h10v9.5M14 10h3.5l3.5 3.5v3h-1.5M3 16.5h1.5M9.5 16.5h5"/><circle cx="7" cy="17" r="2"/><circle cx="17" cy="17" r="2"/><path d="M8.5 9.5v4M6.5 11.5h4"/>'],
    'disaster' => ['label' => 'Disaster response', 'color' => '#c98500', 'icon' => '<path d="M12 3.5 21 20H3L12 3.5Z"/><path d="M12 10v4.5M12 17.2v.3"/>'],
    'campus' => ['label' => 'Campus security & clinic', 'color' => '#6b4fd8', 'icon' => '<path d="M3 9.5 12 4l9 5.5-9 5.5-9-5.5Z"/><path d="M7 12v4.5c1.4 1.3 3.1 2 5 2s3.6-.7 5-2V12M21 9.5V15"/>'],
    'utility' => ['label' => 'Power & water', 'color' => '#0f8f8a', 'icon' => '<path d="M13 2.5 5 13.5h6l-1 8 8-11h-6l1-8Z"/>'],
    'other' => ['label' => 'Other', 'color' => '#5b6472', 'icon' => '<path d="M5 4h3.5l1.7 4.3-2.2 1.4a11 11 0 0 0 6.3 6.3l1.4-2.2L20 15.5V19a1.5 1.5 0 0 1-1.6 1.5A16.5 16.5 0 0 1 3.5 5.6 1.5 1.5 0 0 1 5 4Z"/>'],
];
const HOTLINE_PHONE_ICON = '<path d="M5 4h3.5l1.7 4.3-2.2 1.4a11 11 0 0 0 6.3 6.3l1.4-2.2L20 15.5V19a1.5 1.5 0 0 1-1.6 1.5A16.5 16.5 0 0 1 3.5 5.6 1.5 1.5 0 0 1 5 4Z"/>';
const HOTLINE_SMS_ICON = '<path d="M4 5h16a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1h-9l-5 4v-4H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Z"/><path d="M8 10h8M8 13h5"/>';
const HOTLINE_COPY_ICON = '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h2"/>';

function hotline_svg(string $paths, string $class = ''): string
{
    return '<svg viewBox="0 0 24 24" aria-hidden="true"' . ($class !== '' ? ' class="' . $class . '"' : '') . '>' . $paths . '</svg>';
}

/** The category's icon in a coloured tile. */
function hotline_icon(string $category, string $class = 'hotline-icon'): string
{
    $meta = HOTLINE_CATEGORIES[$category] ?? HOTLINE_CATEGORIES['other'];
    return '<span class="' . $class . '" style="--hotline:' . $meta['color'] . '" aria-hidden="true">' . hotline_svg($meta['icon']) . '</span>';
}

/** The dialable form of a number (for tel: and sms: links): "+63 (53) 555-0101" → "+63535550101". */
function hotline_dial(string $number): string
{
    $digits = preg_replace('/\D+/', '', $number);
    return (str_starts_with(trim($number), '+') ? '+' : '') . $digits;
}

/** Checks a submitted hotline; returns [clean data, error message or null]. */
function hotline_input(array $post): array
{
    $text = static fn(string $key, int $max): string => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($post[$key] ?? ''))), 0, $max);
    $data = [
        'category' => isset(HOTLINE_CATEGORIES[$post['category'] ?? '']) ? $post['category'] : 'other',
        'name' => $text('name', 100),
        'number' => $text('number', 30),
        'alt_number' => $text('alt_number', 30),
        'note' => $text('note', 160),
        'sms' => !empty($post['sms']) ? 1 : 0,
        'is_pinned' => !empty($post['is_pinned']) ? 1 : 0,
        'is_visible' => !empty($post['is_visible']) ? 1 : 0,
    ];
    if ($data['name'] === '') return [$data, 'Give the hotline a name, like "City Police Station".'];
    $valid = static fn(string $number): bool => (bool) preg_match('/^\+?[0-9(][0-9 ()\-.]*$/', $number) && strlen(hotline_dial($number)) >= 3 && strlen(hotline_dial($number)) <= 16;
    if ($data['number'] === '' || !$valid($data['number'])) return [$data, 'Enter a phone number using digits (spaces, dashes, brackets and a leading + are fine).'];
    if ($data['alt_number'] !== '' && !$valid($data['alt_number'])) return [$data, 'The second number is not a valid phone number.'];
    return [$data, null];
}

/** Hotlines in display order (pinned first). */
function hotlines_list(mysqli $conn, bool $visibleOnly = true): array
{
    $where = $visibleOnly ? 'WHERE is_visible = 1' : '';
    $rows = $conn->query("SELECT id, category, name, number, alt_number, note, sms, is_pinned, is_visible, sort_order, updated_at FROM emergency_hotlines {$where} ORDER BY is_pinned DESC, sort_order, id")->fetch_all(MYSQLI_ASSOC);
    foreach ($rows as &$row) {
        foreach (['id', 'sms', 'is_pinned', 'is_visible', 'sort_order'] as $key) $row[$key] = (int) $row[$key];
        if (!isset(HOTLINE_CATEGORIES[$row['category']])) $row['category'] = 'other';
    }
    return $rows;
}

/** Changes whenever the list changes (for live updates on the user side). */
function hotlines_version(mysqli $conn): string
{
    $row = $conn->query("SELECT COUNT(*) AS c, COALESCE(MAX(updated_at), '') AS u, COALESCE(SUM(id * (sort_order + 1)), 0) AS s FROM emergency_hotlines")->fetch_assoc();
    return substr(md5(implode('|', $row)), 0, 12);
}

/** One line per hotline, for "Copy all". */
function hotlines_plain_text(array $hotlines): string
{
    $lines = [];
    foreach ($hotlines as $hotline) {
        $lines[] = $hotline['name'] . ': ' . $hotline['number'] . ($hotline['alt_number'] !== '' ? ' / ' . $hotline['alt_number'] : '');
    }
    return implode("\n", $lines);
}
