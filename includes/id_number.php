<?php
/**
 * School ID numbers: a student number (students) or employee number (employees).
 * Stored in users.id_number (unique). People can sign in with it instead of their username, so an ID
 * number may never equal someone's username (and a username may never equal an ID number).
 */

/** " 2023 - 12345 " → "2023-12345"; letters in capitals. */
function id_number_normalize(string $value): string
{
    return strtoupper(preg_replace('/\s+/', '', trim($value)));
}

/** 4–30 letters, numbers or dashes, starting and ending with a letter or number. */
function id_number_valid(string $value): bool
{
    return (bool) preg_match('/^[A-Z0-9][A-Z0-9-]{2,28}[A-Z0-9]$/', $value);
}

function id_number_label(string $role): string
{
    return $role === 'student' ? 'Student number' : 'Employee number';
}

/**
 * Why this ID number can't be used (null when it can): already someone's ID number, or someone's
 * username. $exceptUserId skips the person it belongs to.
 */
function id_number_conflict(mysqli $conn, string $idNumber, int $exceptUserId = 0): ?string
{
    $stmt = $conn->prepare('SELECT id FROM users WHERE (id_number = ? OR username = ?) AND id <> ? LIMIT 1');
    $stmt->bind_param('ssi', $idNumber, $idNumber, $exceptUserId);
    $stmt->execute();
    $taken = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $taken ? 'That ID number is already registered to another account.' : null;
}
