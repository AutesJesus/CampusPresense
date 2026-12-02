<?php
// Checks syncing taps from the offline scanner (admin/scan_sync.php): saved once even if sent twice, kept at
// the time they were really made, auto direction worked out from the taps before them, bad taps refused,
// signed-out devices told so, and the card list never containing card numbers.
// Rolled-back transaction; synthetic data only.
// Usage: php tests/offline_sync.php            (runs every scenario in its own process)
//        php tests/offline_sync.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['sync_saves_once', 'keeps_real_time_and_direction', 'refuses_bad_taps', 'flagged_card_synced', 'signed_out_device', 'roster_has_no_card_numbers', 'live_scanner_unchanged', 'synced_repeat_cooldown', 'speed_is_recorded', 'analytics_reports_sync_speed', 'temporary_added_offline', 'temporary_offline_sent_twice', 'temporary_offline_refused'];
$scenario = $argv[1] ?? null;

if ($scenario === null) {
    $failed = 0;
    foreach ($scenarios as $name) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($name) . ' 2>&1', $output, $code);
        $line = trim(implode(' ', $output));
        $passed = $code === 0 && str_contains($line, 'PASS');
        if (!$passed) $failed++;
        fwrite(STDOUT, ($passed ? '  ok   ' : '  FAIL ') . $name . ($passed ? '' : ' — ' . substr($line, 0, 500)) . "\n");
    }
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} offline sync check(s) failed.\n" : "All offline sync checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';

$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$prefix = 'zzosc' . bin2hex(random_bytes(3));
$card = strtoupper($prefix) . 'CARD';

$testCheck = static fn(): array => [false, 'scenario did not finish'];
register_shutdown_function(static function () use (&$testCheck, $conn): void {
    $GLOBALS['page_output'] = '';
    while (ob_get_level() > 0) $GLOBALS['page_output'] = ob_get_clean() . $GLOBALS['page_output'];
    try {
        [$passed, $message] = $testCheck();
    } catch (Throwable $error) {
        [$passed, $message] = [false, get_class($error) . ': ' . $error->getMessage() . ' line ' . $error->getLine()];
    }
    $conn->rollback();
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . ($passed ? '' : ' — page said: ' . substr(trim($GLOBALS['page_output']), 0, 300)) . "\n");
    exit($passed ? 0 : 1);
});
$json = static fn(): array => json_decode($GLOBALS['page_output'] ?? '', true) ?: [];
$signIn = static function () use ($conn, $prefix): int {
    $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('{$prefix}-admin', 'x', 0, 'admin', 1)");
    $id = (int) $conn->insert_id;
    $_SESSION['admin'] = ['id' => $id, 'username' => "{$prefix}-admin", 'role' => 'admin'];
    return $id;
};
$makeUser = static function () use ($conn, $prefix, $card): int {
    $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, rfid_number) VALUES ('{$prefix}', 'x', 'Off', 'Line', '{$prefix}@example.test', '0', 'BSIT', '{$card}')");
    return (int) $conn->insert_id;
};
$uuid = static fn(): string => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
/** Sends taps like the device does. The endpoint ends the run, so set $testCheck first. */
$post = static function (array $scans) use ($conn): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/scan_sync.php';
    $_POST = ['_csrf' => csrf_token(), 'device' => 'test', 'scans' => json_encode($scans)];
    ob_start();
    require __DIR__ . '/../admin/scan_sync.php';
};
/** Sends temporary users added offline, like the device does before its taps. The endpoint ends the run. */
$postTemps = static function (array $items) use ($conn): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/admin/scan_sync.php';
    $_POST = ['_csrf' => csrf_token(), 'temporaries' => json_encode($items)];
    ob_start();
    require __DIR__ . '/../admin/scan_sync.php';
};
$tempItem = static fn(string $id, string $rfid): array => ['id' => $id, 'rfid' => $rfid, 'full_name' => 'Offline Temp', 'student_id' => '2026-OFF', 'course' => 'BSIT', 'year_level' => '2', 'sex' => 'female'];
$rows = static fn() => $conn->query("SELECT result, direction, scanned_at, client_uuid, synced_at FROM rfid_scans WHERE rfid_number = '{$card}' ORDER BY scanned_at, id")->fetch_all(MYSQLI_ASSOC);

switch ($scenario) {
    case 'temporary_added_offline':
        // Added on a device while offline: saved on sync without a server-side first entry (the device queued that tap),
        // and the queued entry tap that follows is recognized under the temporary name.
        $signIn();
        $id = $uuid();
        $testCheck = static function () use ($json, $conn, $card, $id): array {
            $answer = $json()['results'][0] ?? [];
            $profile = temporary_card_profile($conn, $card);
            $before = (int) $conn->query("SELECT COUNT(*) FROM rfid_scans WHERE rfid_number = '{$card}'")->fetch_row()[0];
            $tap = scan_record($conn, (int) $_SESSION['admin']['id'], $card, 'manual', 'entry', 'Main Gate', ['client_uuid' => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4)), 'from_device' => true]);
            return [($answer['id'] ?? '') === $id && ($answer['status'] ?? '') === 'synced' && $profile && $profile['course'] === 'BSIT' && (int) $profile['year_level'] === 2 && $profile['sex'] === 'female'
                && $before === 0 && $tap['result'] === 'recognized' && $tap['direction'] === 'entry' && $tap['user']['first_name'] === 'Offline Temp',
                'a temporary user added offline syncs without a duplicate entry, and their queued entry is recognized'];
        };
        $postTemps([$tempItem($id, $card)]);
        break;
    case 'temporary_offline_sent_twice':
        // The answer got lost and the device sends it again: still one temporary user, reported as synced.
        $signIn();
        temporary_user_create($conn, $card, $tempItem('x', $card), false);
        $id = $uuid();
        $testCheck = static function () use ($json, $conn, $card): array {
            $count = (int) $conn->query("SELECT COUNT(*) FROM temporary_rfid_profiles WHERE rfid_number = '{$card}'")->fetch_row()[0];
            return [($json()['results'][0]['status'] ?? '') === 'synced' && $count === 1, 'a temporary user sent twice is saved once and reported as synced'];
        };
        $postTemps([$tempItem($id, $card)]);
        break;
    case 'temporary_offline_refused':
        // A card that belongs to an account is refused for good (the device shows "Not accepted" and a Retry button).
        $signIn();
        $makeUser();
        $id = $uuid();
        $testCheck = static function () use ($json, $conn, $card): array {
            $answer = $json()['results'][0] ?? [];
            return [($answer['status'] ?? '') === 'rejected' && str_contains($answer['message'] ?? '', 'registered account') && !temporary_card_profile($conn, $card),
                "a card that belongs to an account is refused and adds no temporary user"];
        };
        $postTemps([$tempItem($id, $card)]);
        break;
    case 'sync_saves_once':
        $signIn();
        $makeUser();
        $id = $uuid();
        $tap = ['id' => $id, 'rfid' => $card, 'mode' => 'auto', 'reader' => 'Main Gate', 'at' => date(DATE_ATOM, time() - 600)];
        scan_record($conn, (int) $_SESSION['admin']['id'], $card, 'auto', 'entry', 'Main Gate', ['scanned_at' => date('Y-m-d H:i:s', time() - 600), 'client_uuid' => $id, 'from_device' => true]); // already sent once
        $testCheck = static function () use ($json, $rows, $id): array {
            $answer = $json()['results'][0] ?? [];
            $saved = $rows();
            return [count($saved) === 1 && $saved[0]['client_uuid'] === $id && $saved[0]['synced_at'] !== null && ($answer['status'] ?? '') === 'synced' && ($answer['name'] ?? '') === 'Off Line',
                'a tap sent twice (e.g. the answer got lost) is saved once and still reported as synced'];
        };
        $post([$tap]);
        break;
    case 'keeps_real_time_and_direction':
        $adminId = $signIn();
        $userId = $makeUser();
        // On the server already: entry at 07:00. Offline device: taps at 08:00 and 12:00 (auto). Expected: exit, entry.
        $base = strtotime('today 07:00') - 86400;
        $conn->query("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES ({$userId}, '{$card}', 'recognized', 'entry', 'Main Gate', '" . date('Y-m-d H:i:s', $base) . "')");
        $taps = [
            ['id' => $uuid(), 'rfid' => $card, 'mode' => 'auto', 'reader' => 'Main Gate', 'at' => date(DATE_ATOM, $base + 3600)],
            ['id' => $uuid(), 'rfid' => $card, 'mode' => 'auto', 'reader' => 'Main Gate', 'at' => date(DATE_ATOM, $base + 5 * 3600)],
        ];
        $testCheck = static function () use ($rows, $base, $json): array {
            $saved = $rows();
            return [count($saved) === 3 && $saved[1]['direction'] === 'exit' && $saved[2]['direction'] === 'entry'
                && $saved[1]['scanned_at'] === date('Y-m-d H:i:s', $base + 3600) && $saved[2]['scanned_at'] === date('Y-m-d H:i:s', $base + 5 * 3600)
                && array_column($json()['results'], 'direction') === ['exit', 'entry'],
                'offline taps keep the time they were made, and auto mode follows the taps before each one'];
        };
        $post($taps);
        break;
    case 'refuses_bad_taps':
        $signIn();
        $makeUser();
        $taps = [
            ['id' => $uuid(), 'rfid' => $card, 'mode' => 'auto', 'reader' => 'Main Gate', 'at' => date(DATE_ATOM, time() + 3600)],
            ['id' => $uuid(), 'rfid' => $card, 'mode' => 'auto', 'reader' => 'Main Gate', 'at' => date(DATE_ATOM, time() - 40 * 86400)],
            ['id' => 'not-a-uuid', 'rfid' => $card, 'mode' => 'auto', 'reader' => 'Main Gate', 'at' => date(DATE_ATOM)],
            ['id' => $uuid(), 'rfid' => '', 'mode' => 'auto', 'reader' => 'Main Gate', 'at' => date(DATE_ATOM)],
            ['id' => $uuid(), 'rfid' => $card, 'mode' => 'sideways', 'reader' => 'Main Gate', 'at' => date(DATE_ATOM)],
        ];
        $testCheck = static fn() => [$rows() === [] && array_unique(array_column($json()['results'], 'status')) === ['rejected'],
            'taps from the future, too old, without an ID, without a card or with an unknown direction are refused and not saved'];
        $post($taps);
        break;
    case 'flagged_card_synced':
        $signIn();
        $userId = $makeUser();
        $conn->query("INSERT INTO security_reports (user_id, rfid_number, report_type, status, card_disabled, details) VALUES ({$userId}, '{$card}', 'lost_id', 'open', 1, 'Lost on the way to class')");
        $conn->query("UPDATE users SET rfid_number = NULL WHERE id = {$userId}");
        $tap = ['id' => $uuid(), 'rfid' => $card, 'mode' => 'auto', 'reader' => 'East Gate', 'at' => date(DATE_ATOM, time() - 120)];
        $testCheck = static function () use ($rows, $json, $conn, $userId): array {
            $saved = $rows();
            $notified = (int) $conn->query("SELECT COUNT(*) AS n FROM user_notifications WHERE user_id = {$userId} AND title = 'Your missing ID was scanned'")->fetch_assoc()['n'];
            return [count($saved) === 1 && $saved[0]['result'] === 'flagged' && ($json()['results'][0]['result'] ?? '') === 'flagged' && $notified === 1,
                'a reported-missing card tapped offline is flagged when it syncs, and the owner is told'];
        };
        $post([$tap]);
        break;
    case 'signed_out_device':
        unset($_SESSION['admin']);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['state' => '1'];
        $testCheck = static fn() => [http_response_code() === 401 && ($json()['signedOut'] ?? false) === true, 'a signed-out device is told so (its taps stay waiting on the device)'];
        ob_start();
        require __DIR__ . '/../admin/scan_sync.php';
        break;
    case 'roster_has_no_card_numbers':
        $signIn();
        $makeUser();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['roster' => '1'];
        $testCheck = static function () use ($json, $card): array {
            $people = $json()['people'] ?? [];
            $mine = array_values(array_filter($people, static fn($p) => $p['h'] === hash('sha256', 'campus-presense-card:' . $card)));
            return [count($mine) === 1 && $mine[0]['n'] === 'Off Line' && !str_contains($GLOBALS['page_output'], $card),
                'the card list for offline names has fingerprints of card numbers, never the numbers'];
        };
        ob_start();
        require __DIR__ . '/../admin/scan_sync.php';
        break;
    case 'live_scanner_unchanged':
        $adminId = $signIn();
        $makeUser();
        $first = scan_record($conn, $adminId, $card, 'auto', 'entry', 'Main Gate', ['started' => hrtime(true)]);
        $repeat = scan_record($conn, $adminId, $card, 'auto', 'entry', 'Main Gate', ['started' => hrtime(true)]);
        $conn->query("UPDATE rfid_scans SET scanned_at = scanned_at - INTERVAL " . (SCAN_REPEAT_COOLDOWN_SECONDS + 60) . " SECOND WHERE rfid_number = '{$card}'");
        $second = scan_record($conn, $adminId, $card, 'auto', 'entry', 'Main Gate', ['started' => hrtime(true)]);
        $unknown = scan_record($conn, $adminId, $card . 'X', 'manual', 'exit', 'Main Gate');
        $testCheck = static fn() => [$first['result'] === 'recognized' && $first['direction'] === 'entry' && $second['direction'] === 'exit' && $first['duration_ms'] !== null
            && $repeat['repeat'] !== null && $repeat['id'] === $first['id'] && $repeat['direction'] === 'entry'
            && $unknown['result'] === 'unrecognized' && $rows()[0]['client_uuid'] === null,
            'live taps still alternate entry/exit (a tap within the cooldown is not saved again), are timed, and have no device ID'];
        break;
    case 'synced_repeat_cooldown':
        // Offline taps of one card 4 seconds apart (a double tap) and then 2 minutes later: the double tap is saved once.
        $signIn();
        $makeUser();
        $base = time() - 900;
        $taps = [
            ['id' => $uuid(), 'rfid' => $card, 'mode' => 'auto', 'reader' => 'Main Gate', 'at' => date(DATE_ATOM, $base)],
            ['id' => $uuid(), 'rfid' => $card, 'mode' => 'auto', 'reader' => 'Main Gate', 'at' => date(DATE_ATOM, $base + 4)],
            ['id' => $uuid(), 'rfid' => $card, 'mode' => 'auto', 'reader' => 'Main Gate', 'at' => date(DATE_ATOM, $base + 120)],
        ];
        $testCheck = static function () use ($rows, $json): array {
            $saved = $rows();
            $answers = array_column($json()['results'] ?? [], 'status');
            return [count($saved) === 2 && $saved[0]['direction'] === 'entry' && $saved[1]['direction'] === 'exit' && $answers === ['synced', 'synced', 'synced'],
                'a synced double tap inside the cooldown is saved once (and still answered as synced); a later tap counts'];
        };
        $post($taps);
        break;
    case 'speed_is_recorded':
        $adminId = $signIn();
        $makeUser();
        // A live tap with a device ID (the scanner page sends one) is not a sync.
        scan_record($conn, $adminId, $card, 'auto', 'entry', 'Main Gate', ['started' => hrtime(true), 'client_uuid' => $uuid()]);
        $tap = ['id' => $uuid(), 'rfid' => $card, 'mode' => 'auto', 'reader' => 'Main Gate', 'at' => date(DATE_ATOM, time() - 90), 'saveMs' => 12.5];
        $testCheck = static function () use ($conn, $card): array {
            $rows = $conn->query("SELECT synced_at, device_save_ms, sync_server_ms, processing_duration_ms FROM rfid_scans WHERE rfid_number = '{$card}' ORDER BY scanned_at")->fetch_all(MYSQLI_ASSOC);
            [$synced, $live] = $rows + [[], []];
            return [count($rows) === 2 && (float) $synced['device_save_ms'] === 12.5 && $synced['sync_server_ms'] !== null && $synced['processing_duration_ms'] === null && $synced['synced_at'] !== null
                && $live['synced_at'] === null && $live['processing_duration_ms'] !== null && $live['device_save_ms'] === null,
                'a synced tap keeps its device save time and server time apart from live scans, and live taps are not counted as syncs'];
        };
        $post([$tap]);
        break;
    case 'analytics_reports_sync_speed':
        $userId = $makeUser();
        $at = strtotime('2001-03-05 08:00:00');
        foreach ([[10, 4.0, 20.0], [45, 6.0, 30.0], [600, 8.0, 40.0]] as $i => [$delay, $deviceMs, $serverMs]) {
            $conn->query(sprintf("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at, synced_at, client_uuid, device_save_ms, sync_server_ms) VALUES (%d, '%s', 'recognized', 'entry', 'Main Gate', '%s', '%s', '%s', %F, %F)",
                $userId, $card, date('Y-m-d H:i:s', $at + $i * 3600), date('Y-m-d H:i:s', $at + $i * 3600 + $delay), $uuid(), $deviceMs, $serverMs));
        }
        $report = analytics_offline_scans($conn, '2001-03-05 00:00:00', '2001-03-06 00:00:00');
        $testCheck = static fn() => [$report['scans'] === 3 && $report['withinMinute'] === 2 && $report['deviceSave']['median'] === 6.0 && $report['delaySeconds']['median'] === 45.0
            && $report['delaySeconds']['max'] === 600.0 && $report['serverSave']['median'] === 30.0,
            'Analytics reports device save time, time from tap to database, and server save time for synced taps'];
        break;
}
