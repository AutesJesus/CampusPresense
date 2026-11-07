<?php
/**
 * Password-encrypted backups of the database (and profile photos).
 *
 * File layout: one header line, then a JSON envelope. Only the envelope's creation time is readable without
 * the password; the data is gzip-compressed JSON encrypted with AES-256-GCM, using a key derived from the
 * password with PBKDF2-SHA256. GCM's tag means a wrong password or any edit to the file is detected before
 * anything is restored.
 */

const BACKUP_MAGIC = 'CAMPUS-PRESENSE-BACKUP 1';
const BACKUP_EXTENSION = 'cpbackup';
const BACKUP_ITERATIONS = 600000;
/** Largest backup file accepted for restore (the server's PHP upload limit must also allow it). */
const BACKUP_MAX_BYTES = 1024 * 1024 * 1024;
const BACKUP_MIN_PASSWORD = 12;
/** Tables saved in a backup, parents first. */
const BACKUP_TABLES = [
    'admins', 'role_permissions', 'system_settings', 'users', 'temporary_rfid_profiles', 'rfid_scans', 'security_reports', 'support_tickets', 'support_ticket_replies', 'user_notifications', 'usage_events', 'admin_notification_dismissals',
    'campus_announcements', 'campus_geofences', 'campus_map_markers', 'campus_hazard_zones', 'campus_emergency_state',
    'campus_emergency_presets', 'emergency_hotlines', 'campus_buildings', 'custom_map', 'campus_programs', 'admin_audit_logs',
];
/** Short-lived data (sign-in codes, phone inside / outside): never saved, and cleared on restore so nothing old points at restored accounts. */
const BACKUP_CLEARED_TABLES = ['password_reset_tokens', 'user_email_challenges', 'admin_email_challenges', 'authentication_attempts', 'user_geo_events'];
/** Uploaded files that may be restored (generated names only, so nothing else can be written). */
const BACKUP_FILE_PATTERN = '#^uploads/profile/[a-f0-9]{32}\.(jpg|png|webp)$#';

final class BackupError extends RuntimeException {}

function backup_root(): string
{
    return dirname(__DIR__);
}

/** Folder for the automatic copies taken before a restore; blocked from the web and encrypted anyway. */
function backup_safety_dir(): string
{
    // Tests point this at a temporary folder so real safety copies are never pruned.
    if (!empty($GLOBALS['backup_safety_dir'])) {
        if (!is_dir($GLOBALS['backup_safety_dir'])) mkdir($GLOBALS['backup_safety_dir'], 0700, true);
        return $GLOBALS['backup_safety_dir'];
    }
    $dir = backup_root() . '/storage/backups';
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $htaccess = backup_root() . '/storage/.htaccess';
    if (!is_file($htaccess)) file_put_contents($htaccess, "Require all denied\nDeny from all\n");
    return $dir;
}

/** Everything a backup holds, as a plain array (before encryption). */
function backup_collect(mysqli $conn, bool $includeFiles, string $createdBy): array
{
    $tables = [];
    foreach (BACKUP_TABLES as $table) {
        $tables[$table] = $conn->query("SELECT * FROM `{$table}`")->fetch_all(MYSQLI_ASSOC);
    }
    $files = [];
    if ($includeFiles) {
        foreach (glob(backup_root() . '/uploads/profile/*') ?: [] as $path) {
            $relative = 'uploads/profile/' . basename($path);
            if (is_file($path) && preg_match(BACKUP_FILE_PATTERN, $relative)) $files[$relative] = base64_encode((string) file_get_contents($path));
        }
    }
    return [
        'app' => 'Campus Presence',
        'created' => date('c'),
        'createdBy' => $createdBy,
        'tables' => $tables,
        'files' => $files,
    ];
}

function backup_key(string $password, string $salt, int $iterations): string
{
    return hash_pbkdf2('sha256', $password, $salt, $iterations, 32, true);
}

/** The envelope fields that are authenticated (but not hidden) alongside the data. */
function backup_aad(array $envelope): string
{
    return implode('|', [$envelope['format'], $envelope['version'], $envelope['created'], $envelope['kdf'], $envelope['iterations'], $envelope['salt'], $envelope['cipher']]);
}

function backup_encrypt(array $payload, string $password, int $iterations = BACKUP_ITERATIONS): string
{
    $plain = gzencode(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), 6);
    $salt = random_bytes(16);
    $nonce = random_bytes(12);
    $envelope = [
        'format' => 'campus-presense-backup', 'version' => 1, 'created' => $payload['created'] ?? date('c'),
        'kdf' => 'pbkdf2-sha256', 'iterations' => $iterations, 'salt' => base64_encode($salt), 'cipher' => 'aes-256-gcm', 'nonce' => base64_encode($nonce),
    ];
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', backup_key($password, $salt, $iterations), OPENSSL_RAW_DATA, $nonce, $tag, backup_aad($envelope), 16);
    if ($cipher === false) throw new BackupError('The backup could not be encrypted.');
    $envelope['tag'] = base64_encode($tag);
    $envelope['data'] = base64_encode($cipher);
    return BACKUP_MAGIC . "\n" . json_encode($envelope, JSON_UNESCAPED_SLASHES) . "\n";
}

/** Readable envelope details (without decrypting), or null when this isn't a backup file. */
function backup_envelope(string $file): ?array
{
    if (!str_starts_with($file, BACKUP_MAGIC . "\n")) return null;
    $envelope = json_decode(substr($file, strlen(BACKUP_MAGIC) + 1), true);
    $required = ['format', 'version', 'created', 'kdf', 'iterations', 'salt', 'cipher', 'nonce', 'tag', 'data'];
    if (!is_array($envelope) || array_diff($required, array_keys($envelope)) || $envelope['format'] !== 'campus-presense-backup') return null;
    return $envelope;
}

function backup_decrypt(string $file, string $password): array
{
    if (strlen($file) > BACKUP_MAX_BYTES * 1.05) throw new BackupError('This file is too large to be a backup.');
    $envelope = backup_envelope($file);
    if (!$envelope) throw new BackupError('This is not a Campus Presence backup file.');
    if ((int) $envelope['version'] !== 1 || $envelope['kdf'] !== 'pbkdf2-sha256' || $envelope['cipher'] !== 'aes-256-gcm') {
        throw new BackupError('This backup was made by a newer version of Campus Presence.');
    }
    $iterations = (int) $envelope['iterations'];
    // Bounds stop a crafted file from forcing a very slow (or a weak) key derivation.
    if ($iterations < 100000 || $iterations > 5000000) throw new BackupError('This backup file is damaged.');
    $salt = base64_decode((string) $envelope['salt'], true);
    $nonce = base64_decode((string) $envelope['nonce'], true);
    $tag = base64_decode((string) $envelope['tag'], true);
    $cipher = base64_decode((string) $envelope['data'], true);
    if ($salt === false || $nonce === false || $tag === false || $cipher === false || strlen($nonce) !== 12 || strlen($tag) !== 16) {
        throw new BackupError('This backup file is damaged.');
    }
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', backup_key($password, $salt, $iterations), OPENSSL_RAW_DATA, $nonce, $tag, backup_aad($envelope));
    if ($plain === false) throw new BackupError('Wrong backup password, or the file was changed after it was made.');
    $json = gzdecode($plain, 4 * BACKUP_MAX_BYTES); // cap stops a tiny file from unpacking into something huge
    $payload = $json === false ? null : json_decode($json, true);
    if (!is_array($payload) || !is_array($payload['tables'] ?? null)) throw new BackupError('This backup file is damaged.');
    return $payload;
}

/** Row counts per table, for showing what a backup holds. */
function backup_summary(array $payload): array
{
    $counts = [];
    foreach (BACKUP_TABLES as $table) $counts[$table] = is_array($payload['tables'][$table] ?? null) ? count($payload['tables'][$table]) : 0;
    return ['created' => $payload['created'] ?? null, 'createdBy' => $payload['createdBy'] ?? null, 'tables' => $counts, 'files' => count($payload['files'] ?? [])];
}

/** Columns the table has now, so rows from an older backup only fill columns that still exist. */
function backup_columns(mysqli $conn, string $table): array
{
    return array_column($conn->query("SHOW COLUMNS FROM `{$table}`")->fetch_all(MYSQLI_ASSOC), 'Field');
}

/**
 * Replaces the current data with a decrypted backup in one transaction (nothing changes if any step fails).
 * Returns the summary of what was restored.
 */
function backup_restore(mysqli $conn, array $payload): array
{
    foreach (array_keys($payload['tables']) as $table) {
        if (!in_array($table, BACKUP_TABLES, true)) throw new BackupError('This backup contains data this version does not recognise.');
    }
    if (empty($payload['tables']['admins'])) throw new BackupError('This backup has no administrator accounts, so restoring it would lock everyone out.');

    $files = [];
    foreach ((array) ($payload['files'] ?? []) as $path => $content) {
        $bytes = is_string($content) ? base64_decode($content, true) : false;
        if (!is_string($path) || !preg_match(BACKUP_FILE_PATTERN, $path) || $bytes === false || !@getimagesizefromstring($bytes)) continue;
        $files[$path] = $bytes;
    }

    db_begin($conn);
    $conn->query('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach (array_merge(BACKUP_CLEARED_TABLES, array_reverse(BACKUP_TABLES)) as $table) $conn->query("DELETE FROM `{$table}`");
        foreach (BACKUP_TABLES as $table) {
            $rows = $payload['tables'][$table] ?? [];
            if (!is_array($rows) || !$rows) continue;
            $columns = array_values(array_intersect(backup_columns($conn, $table), array_keys((array) $rows[0])));
            if (!$columns) continue;
            $columnSql = implode(', ', array_map(static fn($c) => "`{$c}`", $columns));
            $rowSql = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
            foreach (array_chunk($rows, 200) as $chunk) {
                $values = [];
                foreach ($chunk as $row) {
                    if (!is_array($row)) throw new BackupError('This backup file is damaged.');
                    foreach ($columns as $column) {
                        $value = $row[$column] ?? null;
                        $values[] = $value === null ? null : (is_scalar($value) ? (string) $value : json_encode($value));
                    }
                }
                $stmt = $conn->prepare("INSERT INTO `{$table}` ({$columnSql}) VALUES " . implode(', ', array_fill(0, count($chunk), $rowSql)));
                $stmt->bind_param(str_repeat('s', count($values)), ...$values);
                $stmt->execute();
                $stmt->close();
            }
        }
        $conn->query('SET FOREIGN_KEY_CHECKS = 1');
        db_commit($conn);
    } catch (Throwable $error) {
        db_rollback($conn);
        $conn->query('SET FOREIGN_KEY_CHECKS = 1');
        if ($error instanceof BackupError) throw $error;
        throw new BackupError('The backup could not be restored, so nothing was changed. (' . $error->getMessage() . ')');
    }

    // Photos are added after the data is safely in; existing files are never removed or overwritten.
    foreach ($files as $path => $bytes) {
        $target = backup_root() . '/' . $path;
        if (!is_file($target)) {
            if (!is_dir(dirname($target))) mkdir(dirname($target), 0755, true);
            file_put_contents($target, $bytes);
        }
    }
    return backup_summary($payload);
}

/** Saves an encrypted copy of the current data before a restore or a data reset; keeps the newest five. */
function backup_save_safety_copy(mysqli $conn, string $password, string $createdBy, string $reason = 'restore'): string
{
    $dir = backup_safety_dir();
    $name = 'before-' . ($reason === 'reset' ? 'reset' : 'restore') . '-' . date('Y-m-d-His') . '-' . bin2hex(random_bytes(3)) . '.' . BACKUP_EXTENSION;
    if (file_put_contents($dir . '/' . $name, backup_encrypt(backup_collect($conn, true, $createdBy), $password)) === false) {
        throw new BackupError('A safety copy of the current data could not be saved, so the ' . ($reason === 'reset' ? 'reset' : 'restore') . ' was stopped.');
    }
    $copies = backup_safety_copies();
    foreach (array_slice($copies, 5) as $old) @unlink($dir . '/' . $old['name']);
    return $name;
}

/** The safety copies on this server, newest first. */
function backup_safety_copies(): array
{
    $copies = [];
    foreach (glob(backup_safety_dir() . '/*.' . BACKUP_EXTENSION) ?: [] as $path) {
        $copies[] = ['name' => basename($path), 'size' => filesize($path), 'time' => filemtime($path)];
    }
    usort($copies, static fn($a, $b) => $b['time'] <=> $a['time'] ?: strcmp($b['name'], $a['name']));
    return $copies;
}

function backup_size_text(int $bytes): string
{
    if ($bytes >= 1073741824) return rtrim(rtrim(number_format($bytes / 1073741824, 2), '0'), '.') . ' GB';
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 1) . ' MB';
    return max(1, (int) round($bytes / 1024)) . ' KB';
}
