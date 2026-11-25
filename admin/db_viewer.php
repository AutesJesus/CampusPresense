<?php
/**
 * Local-only database viewer (read-only). A convenience page for inspecting the live database and opening
 * encrypted backups during development. It NEVER runs on a deployed server (loopback / private LAN only) and
 * only Admin accounts may open it. Queries are read-only; sensitive columns (hashes, tokens) are masked.
 */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/backup.php';
require_admin();

// --- Hard local-only guard: this page must never expose the database on the public server. ---
$remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$isLoopbackOrLan = preg_match('/^(127\.|::1$|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|fe80:|fc00:|fd[0-9a-f]{2}:)/i', $remote) === 1;
$hostIsLocal = (bool) preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/i', (string) ($_SERVER['HTTP_HOST'] ?? ''));
if (!($isLoopbackOrLan || $hostIsLocal)) { http_response_code(404); exit; }
// Admin only.
if (staff_role() !== 'admin') { http_response_code(404); exit; }

$maskValue = static function (string $col): bool {
    $col = strtolower($col);
    foreach (['password', 'hash', 'token', 'secret', 'csrf', 'validator', 'private_key', 'service_account', 'code'] as $needle) {
        if (str_contains($col, $needle)) return true;
    }
    return false;
};
$cell = static function ($value, bool $masked) use ($maskValue): string {
    if ($value === null) return '<span class="dbv-null">NULL</span>';
    if ($masked) return '<span class="dbv-mask" title="Hidden for safety">••••••</span>';
    $text = (string) $value;
    $trim = mb_strimwidth(preg_replace('/\s+/u', ' ', $text), 0, 400, '…');
    return e($trim);
};

$view = ($_GET['view'] ?? 'live') === 'backup' ? 'backup' : 'live';
$perPage = 50;

// ---------- live database ----------
$dbName = $conn->query('SELECT DATABASE() AS d')->fetch_assoc()['d'] ?? '';
$tableList = array_map(static fn($r) => $r[array_key_first($r)], $conn->query('SHOW TABLES')->fetch_all(MYSQLI_ASSOC));
$tableCounts = [];
foreach ($tableList as $t) {
    try { $tableCounts[$t] = (int) $conn->query('SELECT COUNT(*) AS c FROM `' . $conn->real_escape_string($t) . '`')->fetch_assoc()['c']; }
    catch (Throwable $e) { $tableCounts[$t] = 0; }
}
$table = $_GET['table'] ?? ($tableList[0] ?? null);
if ($table !== null && !in_array($table, $tableList, true)) $table = $tableList[0] ?? null;
$page = max(1, (int) ($_GET['page'] ?? 1));
$columns = $rows = [];
$rowTotal = 0;
if ($table !== null) {
    $safe = '`' . $conn->real_escape_string($table) . '`';
    foreach ($conn->query("SHOW COLUMNS FROM {$safe}")->fetch_all(MYSQLI_ASSOC) as $c) $columns[] = $c['Field'];
    $rowTotal = $tableCounts[$table] ?? 0;
    $offset = ($page - 1) * $perPage;
    $rows = $conn->query("SELECT * FROM {$safe} ORDER BY 1 DESC LIMIT {$perPage} OFFSET {$offset}")->fetch_all(MYSQLI_ASSOC);
}

// Read-only query runner.
$sql = trim((string) ($_GET['q'] ?? ''));
$queryRows = null; $queryError = null; $queryCols = [];
if ($sql !== '') {
    if (!preg_match('/^(select|show|describe|desc|explain|with)\b/i', $sql) || str_contains($sql, ';')) {
        $queryError = 'Only a single read-only statement is allowed (SELECT, SHOW, DESCRIBE, EXPLAIN, WITH) and no semicolons.';
    } else {
        try {
            $result = $conn->query($sql);
            if ($result instanceof mysqli_result) {
                $queryRows = array_slice($result->fetch_all(MYSQLI_ASSOC), 0, 500);
                $queryCols = $queryRows ? array_keys($queryRows[0]) : [];
            } else {
                $queryError = 'That statement returned no result set.';
            }
        } catch (Throwable $e) {
            $queryError = $e->getMessage();
        }
    }
}

// ---------- backup file ----------
$backupTables = null; $backupError = null; $backupInfo = null; $backupName = '';
if ($view === 'backup' && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'open_backup') {
    $password = (string) ($_POST['password'] ?? '');
    $contents = null;
    if (!empty($_FILES['backup_file']['tmp_name']) && is_uploaded_file($_FILES['backup_file']['tmp_name'])) {
        if (($_FILES['backup_file']['size'] ?? 0) > 80 * 1024 * 1024) $backupError = 'That file is too large to open here (over 80 MB).';
        else { $contents = (string) file_get_contents($_FILES['backup_file']['tmp_name']); $backupName = basename((string) $_FILES['backup_file']['name']); }
    } else {
        $chosen = (string) ($_POST['safety_copy'] ?? '');
        $known = array_column(backup_safety_copies(), 'name');
        if ($chosen !== '' && in_array($chosen, $known, true)) { $contents = (string) file_get_contents(backup_safety_dir() . '/' . $chosen); $backupName = $chosen; }
        else $backupError = 'Choose a safety copy or upload a .cpbackup file.';
    }
    if ($contents !== null && $backupError === null) {
        try {
            $payload = backup_decrypt($contents, $password);
            $backupTables = $payload['tables'] ?? [];
            $backupInfo = ['created' => $payload['created'] ?? '', 'createdBy' => $payload['createdBy'] ?? '', 'files' => count($payload['files'] ?? [])];
        } catch (Throwable $e) {
            $backupError = 'Could not open the backup — wrong password, or the file is not a valid Campus Presence backup.';
        }
    }
}
$safetyCopies = backup_safety_copies();

$activeNav = '';
$pageTitle = 'Database viewer | Campus Presence';
$pageHeading = 'Database viewer';
require __DIR__ . '/../includes/admin_layout_start.php';
?>
<style>
    .dbv-wrap { display: grid; gap: 16px; }
    .dbv-note { margin: 0; padding: 10px 14px; border-radius: 10px; border: 1px dashed var(--line); background: var(--surface-soft); color: var(--muted); font-size: 12.5px; }
    .dbv-tabs { display: flex; gap: 8px; }
    .dbv-tabs a { padding: 7px 14px; border-radius: 999px; border: 1px solid var(--line-strong); color: var(--text); text-decoration: none; font-size: 13px; font-weight: 600; }
    .dbv-tabs a[aria-current] { background: var(--accent); border-color: var(--accent); color: #fff; }
    .dbv-main { display: grid; grid-template-columns: 240px 1fr; gap: 16px; align-items: start; }
    @media (max-width: 820px) { .dbv-main { grid-template-columns: 1fr; } }
    .dbv-tables { max-height: 70vh; overflow: auto; display: grid; gap: 2px; }
    .dbv-tables a { display: flex; justify-content: space-between; gap: 8px; padding: 6px 10px; border-radius: 8px; color: var(--text); text-decoration: none; font-size: 12.5px; }
    .dbv-tables a:hover { background: var(--surface-soft); }
    .dbv-tables a[aria-current] { background: var(--accent-soft); color: var(--accent); font-weight: 700; }
    .dbv-tables b { color: var(--muted); font-variant-numeric: tabular-nums; font-weight: 600; }
    .dbv-grid-wrap { overflow: auto; border: 1px solid var(--line); border-radius: 10px; }
    table.dbv-grid { width: 100%; border-collapse: collapse; font-size: 12px; }
    table.dbv-grid th, table.dbv-grid td { padding: 6px 9px; border-bottom: 1px solid var(--line); text-align: left; white-space: nowrap; max-width: 420px; overflow: hidden; text-overflow: ellipsis; }
    table.dbv-grid th { position: sticky; top: 0; background: var(--surface); color: var(--muted); font-weight: 700; text-transform: uppercase; font-size: 10.5px; letter-spacing: .03em; }
    table.dbv-grid tr:hover td { background: var(--surface-soft); }
    .dbv-null { color: var(--muted); font-style: italic; }
    .dbv-mask { color: var(--muted); letter-spacing: 1px; }
    .dbv-sql { width: 100%; min-height: 70px; font-family: ui-monospace, monospace; font-size: 12.5px; padding: 10px; border-radius: 8px; border: 1px solid var(--line-strong); background: var(--surface); color: var(--text); }
    .dbv-pager { display: flex; gap: 8px; align-items: center; margin-top: 10px; font-size: 12.5px; }
    .dbv-err { color: var(--danger); font-size: 12.5px; }
    .dbv-meta { color: var(--muted); font-size: 12px; margin: 4px 0 10px; }
</style>

<div class="dbv-wrap">
    <p class="dbv-note">🔒 Local-only, read-only viewer for <strong><?php echo e($dbName); ?></strong>. This page is blocked on the live server and only you (Admin) can open it. Sensitive columns (password hashes, tokens) are hidden.</p>
    <div class="dbv-tabs">
        <a href="db_viewer.php?view=live" <?php echo $view === 'live' ? 'aria-current="page"' : ''; ?>>Live database</a>
        <a href="db_viewer.php?view=backup" <?php echo $view === 'backup' ? 'aria-current="page"' : ''; ?>>Backup file</a>
    </div>

    <?php if ($view === 'live'): ?>
    <section class="card">
        <form method="get" action="db_viewer.php" style="display:grid;gap:8px;">
            <label style="font-size:12.5px;color:var(--muted);">Read-only query (SELECT / SHOW / DESCRIBE / EXPLAIN)</label>
            <textarea class="dbv-sql" name="q" placeholder="SELECT * FROM users LIMIT 20"><?php echo e($sql); ?></textarea>
            <div><button type="submit">Run query</button> <?php if ($sql !== ''): ?><a class="btn-outline btn-sm" href="db_viewer.php?view=live">Clear</a><?php endif; ?></div>
        </form>
        <?php if ($queryError !== null): ?><p class="dbv-err" style="margin-top:10px;"><?php echo e($queryError); ?></p><?php endif; ?>
        <?php if ($queryRows !== null): ?>
            <p class="dbv-meta"><?php echo count($queryRows); ?> row<?php echo count($queryRows) === 1 ? '' : 's'; ?><?php echo count($queryRows) === 500 ? ' (showing first 500)' : ''; ?></p>
            <div class="dbv-grid-wrap"><table class="dbv-grid"><thead><tr><?php foreach ($queryCols as $c): ?><th><?php echo e($c); ?></th><?php endforeach; ?></tr></thead><tbody>
                <?php foreach ($queryRows as $r): ?><tr><?php foreach ($queryCols as $c): ?><td><?php echo $cell($r[$c], $maskValue($c)); ?></td><?php endforeach; ?></tr><?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    </section>

    <div class="dbv-main">
        <nav class="card dbv-tables" aria-label="Tables">
            <?php foreach ($tableList as $t): ?>
            <a href="db_viewer.php?view=live&table=<?php echo e(urlencode($t)); ?>" <?php echo $t === $table ? 'aria-current="page"' : ''; ?>><span><?php echo e($t); ?></span><b><?php echo number_format($tableCounts[$t]); ?></b></a>
            <?php endforeach; ?>
        </nav>
        <section class="card">
            <?php if ($table === null): ?><p class="dbv-meta">No tables.</p><?php else: ?>
            <h3 style="margin:0 0 2px;"><?php echo e($table); ?></h3>
            <p class="dbv-meta"><?php echo number_format($rowTotal); ?> row<?php echo $rowTotal === 1 ? '' : 's'; ?> · <?php echo count($columns); ?> columns · newest first</p>
            <div class="dbv-grid-wrap"><table class="dbv-grid"><thead><tr><?php foreach ($columns as $c): ?><th><?php echo e($c); ?></th><?php endforeach; ?></tr></thead><tbody>
                <?php if (!$rows): ?><tr><td colspan="<?php echo max(1, count($columns)); ?>" style="color:var(--muted);">No rows.</td></tr><?php endif; ?>
                <?php foreach ($rows as $r): ?><tr><?php foreach ($columns as $c): ?><td><?php echo $cell($r[$c] ?? null, $maskValue($c)); ?></td><?php endforeach; ?></tr><?php endforeach; ?>
            </tbody></table></div>
            <?php $pages = (int) ceil($rowTotal / $perPage); if ($pages > 1): ?>
            <div class="dbv-pager">
                <?php if ($page > 1): ?><a class="btn-outline btn-sm" href="db_viewer.php?view=live&table=<?php echo e(urlencode($table)); ?>&page=<?php echo $page - 1; ?>">← Prev</a><?php endif; ?>
                <span>Page <?php echo $page; ?> of <?php echo $pages; ?></span>
                <?php if ($page < $pages): ?><a class="btn-outline btn-sm" href="db_viewer.php?view=live&table=<?php echo e(urlencode($table)); ?>&page=<?php echo $page + 1; ?>">Next →</a><?php endif; ?>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </section>
    </div>

    <?php else: /* backup view */ ?>
    <section class="card">
        <h3 style="margin:0 0 4px;">Open an encrypted backup</h3>
        <p class="dbv-meta">Backups are <code>.cpbackup</code> files (AES-256 encrypted). Pick an automatic safety copy or upload one you downloaded, then enter its password to read its tables.</p>
        <form method="post" action="db_viewer.php?view=backup" enctype="multipart/form-data" style="display:grid;gap:12px;max-width:560px;">
            <input type="hidden" name="_csrf" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="open_backup">
            <?php if ($safetyCopies): ?>
            <label style="font-size:12.5px;color:var(--muted);">Safety copy on this machine
                <select name="safety_copy" style="display:block;width:100%;margin-top:4px;padding:8px;border-radius:8px;border:1px solid var(--line-strong);background:var(--surface);color:var(--text);">
                    <option value="">— none —</option>
                    <?php foreach ($safetyCopies as $copy): ?><option value="<?php echo e($copy['name']); ?>"><?php echo e($copy['name']); ?> · <?php echo e(backup_size_text((int) $copy['size'])); ?> · <?php echo e(date('M j, Y g:i A', (int) $copy['time'])); ?></option><?php endforeach; ?>
                </select>
            </label>
            <?php else: ?><p class="dbv-meta">No automatic safety copies on this machine yet.</p><?php endif; ?>
            <label style="font-size:12.5px;color:var(--muted);">…or upload a .cpbackup file
                <input type="file" name="backup_file" accept=".cpbackup" style="display:block;margin-top:4px;">
            </label>
            <label style="font-size:12.5px;color:var(--muted);">Backup password
                <input type="password" name="password" autocomplete="off" style="display:block;width:100%;margin-top:4px;padding:8px;border-radius:8px;border:1px solid var(--line-strong);background:var(--surface);color:var(--text);">
            </label>
            <div><button type="submit">Open backup</button></div>
        </form>
        <?php if ($backupError !== null): ?><p class="dbv-err" style="margin-top:12px;"><?php echo e($backupError); ?></p><?php endif; ?>
    </section>

    <?php if ($backupTables !== null): ?>
    <section class="card">
        <h3 style="margin:0 0 2px;">Backup: <?php echo e($backupName); ?></h3>
        <p class="dbv-meta">Created <?php echo e($backupInfo['created'] ? date('M j, Y g:i A', strtotime($backupInfo['created'])) : 'unknown'); ?><?php echo $backupInfo['createdBy'] ? ' by ' . e($backupInfo['createdBy']) : ''; ?> · <?php echo count($backupTables); ?> tables · <?php echo (int) $backupInfo['files']; ?> files</p>
        <?php foreach ($backupTables as $tname => $trows): $bcols = $trows ? array_keys($trows[0]) : []; ?>
        <details <?php echo $trows ? '' : ''; ?> style="margin-bottom:10px;">
            <summary style="cursor:pointer;font-weight:700;font-size:13px;padding:6px 0;"><?php echo e($tname); ?> <b style="color:var(--muted);font-weight:600;">(<?php echo number_format(count($trows)); ?>)</b></summary>
            <?php if ($trows): ?>
            <div class="dbv-grid-wrap" style="margin-top:6px;"><table class="dbv-grid"><thead><tr><?php foreach ($bcols as $c): ?><th><?php echo e($c); ?></th><?php endforeach; ?></tr></thead><tbody>
                <?php foreach (array_slice($trows, 0, 200) as $r): ?><tr><?php foreach ($bcols as $c): ?><td><?php echo $cell($r[$c] ?? null, $maskValue($c)); ?></td><?php endforeach; ?></tr><?php endforeach; ?>
            </tbody></table></div>
            <?php if (count($trows) > 200): ?><p class="dbv-meta">Showing first 200 of <?php echo number_format(count($trows)); ?>.</p><?php endif; ?>
            <?php else: ?><p class="dbv-meta">Empty.</p><?php endif; ?>
        </details>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/admin_layout_end.php'; ?>
