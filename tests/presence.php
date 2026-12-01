<?php
// Checks the anonymous "on campus now" count from the phone app: tokens only for signed-in people, signatures
// and expiry enforced, pings counted once a minute at most, "left" removes the phone, old pings expire, the
// stored fingerprint changes daily and nothing about the person is stored. Also the opt-in account link: only with
// consent, the phone's inside / outside counts like a gate scan (newest sign wins), "lost" is not "left", turning it
// off forgets everything and old links are refused. Rolled-back transaction.
// Usage: php tests/presence.php            (runs every scenario in its own process)
//        php tests/presence.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['token_needs_sign_in', 'token_for_signed_in', 'forged_and_expired_refused', 'ping_counts_once', 'leaving_removes', 'old_pings_expire', 'daily_fingerprint', 'ping_endpoint_needs_no_session', 'occupancy_shows_total',
    'link_needs_consent', 'phone_out_beats_scan_in', 'phone_in_without_scan', 'newer_scan_beats_phone', 'lost_is_not_left', 'off_forgets', 'old_link_refused',
    'open_check_counts', 'open_check_needs_sign_in', 'open_check_rate_limited', 'out_again_after_scan',
    'phone_exit_logged_next_tap_entry', 'flip_flop_forgotten', 'dedicated_scanner_keeps_setting', 'grace_after_tap', 'phone_rows_not_gate_traffic', 'open_check_skip_reason',
    'area_from_phone', 'area_bad_values_ignored', 'area_moves_on_second_reading', 'area_jitter_does_not_hop', 'area_rough_reading_ignored', 'area_ping_endpoint_steadied', 'outside_clears_area', 'stale_area_not_shown', 'last_scan_is_a_card_tap',
    'background_ping_sends_area', 'config_needs_sign_in', 'config_has_fence_buildings_grid',
    'offline_exit_logged_at_real_time', 'offline_burst_in_order', 'late_reading_before_tap_ignored', 'reading_time_checked', 'late_reading_not_counted_now', 'ping_endpoint_reading_time', 'ping_endpoint_too_old',
    'silent_phone_stops_counting', 'card_entry_still_counts', 'first_reading_logs_nothing', 'new_user_first_check_logs_nothing'];
$scenario = $argv[1] ?? null;

if ($scenario === null) {
    $failed = 0;
    foreach ($scenarios as $name) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($name) . ' 2>&1', $output, $code);
        $line = trim(implode(' ', $output));
        $passed = $code === 0 && str_contains($line, 'PASS');
        if (!$passed) $failed++;
        fwrite(STDOUT, ($passed ? '  ok   ' : '  FAIL ') . $name . ($passed ? '' : ' — ' . substr($line, 0, 400)) . "\n");
    }
    fwrite($failed ? STDERR : STDOUT, $failed ? "{$failed} presence check(s) failed.\n" : "All presence checks passed.\n");
    exit($failed ? 1 : 0);
}

require_once __DIR__ . '/../includes/init.php';
$conn->begin_transaction();
$GLOBALS['campus_db_outer_transaction'] = true;
$conn->query('DELETE FROM campus_presence');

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
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS ' : 'FAIL ') . $message . ($passed ? '' : ' — page: ' . substr(trim($GLOBALS['page_output']), 0, 200)) . "\n");
    exit($passed ? 0 : 1);
});
$json = static fn(): array => json_decode($GLOBALS['page_output'] ?? '', true) ?: [];
$token = presence_issue_token()['token'];
// A person who linked "Count me on campus" a minute ago, and their phone's token.
$linkedUser = static function () use ($conn): array {
    $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role) VALUES ('zzgeo', 'x', 'Zz', 'Geo', 'zzgeo@example.test', '0', 'BSIT', 'student')");
    $id = (int) $conn->insert_id;
    $conn->query("UPDATE users SET presence_linked_at = NOW() - INTERVAL 1 MINUTE WHERE id = {$id}");
    return [$id, presence_issue_token(null, $id)['token']];
};
$scan = static fn(int $id, string $direction, int $minutesAgo) => $conn->query("INSERT INTO rfid_scans (user_id, rfid_number, result, direction, reader_location, scanned_at) VALUES ({$id}, 'ZZGEO1', 'recognized', '{$direction}', 'Main Gate', NOW() - INTERVAL {$minutesAgo} MINUTE)");
$onCampus = static fn(int $id): bool => (bool) $conn->query('SELECT ' . alert_on_campus_sql() . " AS inside FROM users u WHERE u.id = {$id}")->fetch_assoc()['inside'];

// Unix time of a user's newest phone-logged entry / exit and newest stretch (to compare with when the phone saw it).
$phoneRowAt = static fn(int $id, string $direction): int => (int) ($conn->query("SELECT UNIX_TIMESTAMP(MAX(scanned_at)) AS t FROM rfid_scans WHERE user_id = {$id} AND source = 'phone' AND direction = '{$direction}'")->fetch_assoc()['t'] ?? 0);
// The phone was already counting: a stretch on one side since $since minutes ago, last heard $last minutes ago.
$phoneWas = static fn(int $id, bool $inside, int $since, int $last) => $conn->query('INSERT INTO user_geo_events (user_id, inside, started_at, last_seen_at) VALUES (' . $id . ', ' . (int) $inside . ", NOW() - INTERVAL {$since} MINUTE, NOW() - INTERVAL {$last} MINUTE)");
$stretchAt = static fn(int $id): array => $conn->query("SELECT inside, UNIX_TIMESTAMP(started_at) AS t FROM user_geo_events WHERE user_id = {$id} ORDER BY started_at DESC, id DESC LIMIT 1")->fetch_assoc() ?? [];

switch ($scenario) {
    case 'first_reading_logs_nothing':
        // Tapped in this morning, went home, then signed in to the app (or turned counting on) at home: the phone's first
        // reading says outside, but it never saw them leave. Off campus now, with no exit logged at sign-in time.
        [$id, $token] = $linkedUser();
        $scan($id, 'entry', 300);
        presence_ping($conn, $token, false, 'left');
        $phoneRows = (int) $conn->query("SELECT COUNT(*) FROM rfid_scans WHERE user_id = {$id} AND source = 'phone'")->fetch_row()[0];
        $inside = $onCampus($id);
        // Coming back later: on campus again (the card's entry is still the last row, so no duplicate entry is added).
        $conn->query("UPDATE user_geo_events SET started_at = NOW() - INTERVAL 30 MINUTE WHERE user_id = {$id}");
        presence_ping($conn, $token, true);
        $back = $onCampus($id);
        $testCheck = static fn() => [$phoneRows === 0 && !$inside && $back,
            'the first reading after signing in sets "off campus" without logging an exit; coming back counts as on campus'];
        break;
    case 'new_user_first_check_logs_nothing':
        // A new user opens the app (or the map) on campus: on campus now, but nothing in their scan history.
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role, presence_linked_at) VALUES ('zzgeonew', 'x', 'Zz', 'New', 'zzgeonew@example.test', '', 'BSIT', 'student', NOW() - INTERVAL 1 MINUTE)");
        $id = (int) $conn->insert_id;
        presence_geo_record($conn, $id, true);
        $rows = (int) $conn->query("SELECT COUNT(*) FROM rfid_scans WHERE user_id = {$id}")->fetch_row()[0];
        $testCheck = static fn() => [$rows === 0 && $onCampus($id), 'a new user\'s first check marks them on campus without an entry in their scan history'];
        break;
    case 'silent_phone_stops_counting':
        // On campus by the phone alone, then the phone went quiet 3 hours ago (its "left" never arrived): not on campus
        // any more, on the dashboard / alerts rule and in Occupancy.
        [$id, $token] = $linkedUser();
        presence_geo_record($conn, $id, true);
        $conn->query("UPDATE user_geo_events SET started_at = NOW() - INTERVAL 4 HOUR, last_seen_at = NOW() - INTERVAL 3 HOUR WHERE user_id = {$id}");
        $conn->query("UPDATE rfid_scans SET scanned_at = NOW() - INTERVAL 4 HOUR WHERE user_id = {$id}");
        $inside = $onCampus($id);
        $listed = in_array($id, array_column(occupancy_snapshot($conn, [])['people'], 'id'), true);
        // Still checking in recently: still counted.
        $conn->query("UPDATE user_geo_events SET last_seen_at = NOW() - INTERVAL 10 MINUTE WHERE user_id = {$id}");
        $freshInside = $onCampus($id);
        $freshListed = in_array($id, array_column(occupancy_snapshot($conn, [])['people'], 'id'), true);
        $testCheck = static fn() => [!$inside && !$listed && $freshInside && $freshListed,
            'a phone silent for 3 hours stops counting as on campus (alerts and Occupancy); one that checked in 10 min ago still counts'];
        break;
    case 'card_entry_still_counts':
        // A card tap in 3 hours ago (no phone): still on campus, as before.
        [$id, $token] = $linkedUser();
        $scan($id, 'entry', 180);
        $listed = in_array($id, array_column(occupancy_snapshot($conn, [])['people'], 'id'), true);
        $testCheck = static fn() => [$onCampus($id) && $listed, 'a card entry 3 hours ago still counts (the phone safety net only applies to the phone)'];
        break;
    case 'offline_exit_logged_at_real_time':
        // Inside since this morning (tapped in), then the phone left the fence with no data an hour ago and only now
        // gets signal: the exit is logged at the time it happened, not now.
        [$id, $token] = $linkedUser();
        $scan($id, 'entry', 180);
        $phoneWas($id, true, 170, 61);
        $leftAt = time() - 3600;
        $result = presence_ping($conn, $token, false, 'left', null, null, $leftAt);
        $exitAt = $phoneRowAt($id, 'exit');
        $stretch = $stretchAt($id);
        $testCheck = static fn() => [$result === 'logged' && abs($exitAt - $leftAt) <= 2 && (int) ($stretch['inside'] ?? 1) === 0 && abs((int) $stretch['t'] - $leftAt) <= 2,
            'an exit saved offline and sent an hour later is logged at the hour-old time (got ' . ($exitAt ? date('H:i:s', $exitAt) : 'none') . ', expected ' . date('H:i:s', $leftAt) . ')'];
        break;
    case 'offline_burst_in_order':
        // Offline for a while: out 50 min ago, back in 20 min ago, sent together when signal returns, then a live ping.
        [$id, $token] = $linkedUser();
        $scan($id, 'entry', 240);
        $phoneWas($id, true, 230, 51);
        $out = time() - 50 * 60; $in = time() - 20 * 60;
        presence_ping($conn, $token, false, 'left', null, null, $out);
        presence_ping($conn, $token, true, '', null, null, $in);
        presence_ping($conn, $token, true);
        $rows = $conn->query("SELECT direction, UNIX_TIMESTAMP(scanned_at) AS t FROM rfid_scans WHERE user_id = {$id} AND source = 'phone' ORDER BY scanned_at")->fetch_all(MYSQLI_ASSOC);
        $inside = $onCampus($id);
        $testCheck = static fn() => [count($rows) === 2 && $rows[0]['direction'] === 'exit' && abs((int) $rows[0]['t'] - $out) <= 2 && $rows[1]['direction'] === 'entry' && abs((int) $rows[1]['t'] - $in) <= 2 && $inside,
            'readings sent together after being offline are logged at their own times, in order (exit 50 min ago, entry 20 min ago); on campus now'];
        break;
    case 'late_reading_before_tap_ignored':
        // A reading from before the person's last card tap is out of date: the tap wins.
        [$id, $token] = $linkedUser();
        $scan($id, 'entry', 120);
        presence_ping($conn, $token, true, '', null, null, time() - 100 * 60);
        $scan($id, 'exit', 10); // tapped out at the gate 10 min ago
        presence_ping($conn, $token, true, '', null, null, time() - 30 * 60); // an older "inside" arriving late
        $phoneEntries = (int) $conn->query("SELECT COUNT(*) AS n FROM rfid_scans WHERE user_id = {$id} AND source = 'phone'")->fetch_assoc()['n'];
        $inside = $onCampus($id);
        $testCheck = static fn() => [$phoneEntries === 0 && !$inside, 'a late reading from before the last card tap changes nothing (the exit tap stands)'];
        break;
    case 'reading_time_checked':
        $now = time();
        $checks = [
            'none = now' => abs(presence_reading_time(null) - $now) <= 1,
            'empty = now' => abs(presence_reading_time('') - $now) <= 1,
            'an hour ago kept' => presence_reading_time((string) ($now - 3600)) === $now - 3600,
            'ahead = now' => abs(presence_reading_time((string) ($now + 600)) - $now) <= 1,
            'two days old refused' => presence_reading_time((string) ($now - 2 * 86400)) === false,
            'not a number refused' => presence_reading_time('yesterday') === false,
        ];
        $testCheck = static fn() => [!in_array(false, $checks, true), 'reading times: missing = now, a clock ahead = now, older than a day or not a number refused; ' . json_encode($checks)];
        break;
    case 'late_reading_not_counted_now':
        // An old "inside" reading must not add a phone to the anonymous "on campus now" count.
        [$id, $token] = $linkedUser();
        $before = presence_count($conn);
        $result = presence_ping($conn, $token, true, '', null, null, time() - 40 * 60);
        $after = presence_count($conn);
        $testCheck = static fn() => [$result === 'logged' && $after === $before, 'a late reading is logged but not counted as "on campus now"'];
        break;
    case 'ping_endpoint_reading_time':
        // The endpoint passes at= through (no sign-in, like the app in the background).
        [$id, $token] = $linkedUser();
        $scan($id, 'entry', 180);
        $phoneWas($id, true, 170, 31);
        $leftAt = time() - 1800;
        unset($_SESSION['user'], $_SESSION['_csrf_token']);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['token' => $token, 'inside' => '0', 'why' => 'left', 'at' => (string) $leftAt];
        $testCheck = static fn() => [($json()['result'] ?? '') === 'logged' && abs($phoneRowAt($id, 'exit') - $leftAt) <= 2, 'presence_ping.php logs the exit at the at= time'];
        ob_start();
        require __DIR__ . '/../presence_ping.php';
        break;
    case 'ping_endpoint_too_old':
        // A reading older than a day is answered too_old and changes nothing.
        [$id, $token] = $linkedUser();
        $scan($id, 'entry', 180);
        unset($_SESSION['user'], $_SESSION['_csrf_token']);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['token' => $token, 'inside' => '0', 'why' => 'left', 'at' => (string) (time() - 3 * 86400)];
        $testCheck = static fn() => [($json()['result'] ?? '') === 'too_old' && $phoneRowAt($id, 'exit') === 0 && $onCampus($id), 'a reading older than a day is refused (too_old) and the person stays on campus'];
        ob_start();
        require __DIR__ . '/../presence_ping.php';
        break;
    case 'token_needs_sign_in':
        unset($_SESSION['user']);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $testCheck = static fn() => [http_response_code() === 401 && ($json()['ok'] ?? true) === false, 'a token is only given to someone signed in'];
        ob_start();
        require __DIR__ . '/../user/presence_token.php';
        break;
    case 'token_for_signed_in':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('zzpresence', 'x', 'Zz', 'Here', 'zzpresence@example.test', '0', 'BSIT')");
        $_SESSION['user'] = ['id' => (int) $conn->insert_id, 'username' => 'zzpresence'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $testCheck = static function () use ($json): array {
            $data = $json();
            return [($data['ok'] ?? false) && presence_token_device($data['token'] ?? '') === ($data['device'] ?? '') && is_array($data['fence'] ?? null) && ($data['everySeconds'] ?? 0) === 60
                && !str_contains($GLOBALS['page_output'], 'zzpresence'),
                'a signed-in person gets a signed device token and the fence; the token says nothing about the account'];
        };
        ob_start();
        require __DIR__ . '/../user/presence_token.php';
        break;
    case 'forged_and_expired_refused':
        [$device, $expires] = explode('.', $token);
        $forged = $device . '.' . $expires . '.' . str_repeat('a', 64);
        $old = $device . '.' . (time() - 10);
        $expired = $old . '.' . hash_hmac('sha256', $old, presence_key());
        $testCheck = static fn() => [presence_ping($conn, $forged, true) === 'invalid' && presence_ping($conn, $expired, true) === 'invalid' && presence_ping($conn, 'nonsense', true) === 'invalid' && presence_count($conn) === 0,
            'forged, expired and garbled tokens are refused and not counted'];
        break;
    case 'ping_counts_once':
        $first = presence_ping($conn, $token, true);
        $again = presence_ping($conn, $token, true);
        $other = presence_ping($conn, presence_issue_token()['token'], true);
        $testCheck = static fn() => [$first === 'ok' && $again === 'ignored' && $other === 'ok' && presence_count($conn) === 2,
            'each phone counts once; pings closer than 40 seconds are ignored'];
        break;
    case 'leaving_removes':
        presence_ping($conn, $token, true);
        $left = presence_ping($conn, $token, false);
        $testCheck = static fn() => [$left === 'left' && presence_count($conn) === 0, 'a phone that leaves the fence stops counting at once'];
        break;
    case 'old_pings_expire':
        presence_ping($conn, $token, true);
        $conn->query('UPDATE campus_presence SET last_seen = NOW() - INTERVAL ' . (PRESENCE_WINDOW_MINUTES + 1) . ' MINUTE');
        $testCheck = static fn() => [presence_count($conn) === 0, 'a phone not heard for ' . PRESENCE_WINDOW_MINUTES . ' minutes no longer counts'];
        break;
    case 'daily_fingerprint':
        $device = presence_token_device($token);
        presence_ping($conn, $token, true);
        $stored = $conn->query('SELECT device_day FROM campus_presence')->fetch_all(MYSQLI_ASSOC);
        $columns = array_column($conn->query('SHOW COLUMNS FROM campus_presence')->fetch_all(MYSQLI_ASSOC), 'Field');
        $testCheck = static fn() => [presence_device_day($device, '2026-01-01') !== presence_device_day($device, '2026-01-02')
            && count($stored) === 1 && !str_contains($stored[0]['device_day'], $device) && $columns === ['device_day', 'last_seen'],
            'only a daily-changing fingerprint and a time are stored: no device ID, account, name or location'];
        break;
    case 'ping_endpoint_needs_no_session':
        unset($_SESSION['user'], $_SESSION['_csrf_token']);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['token' => $token, 'inside' => '1'];
        $testCheck = static fn() => [($json()['result'] ?? '') === 'ok' && presence_count($conn) === 1, 'the app can ping in the background without a sign-in or form token'];
        ob_start();
        require __DIR__ . '/../presence_ping.php';
        break;
    case 'occupancy_shows_total':
        presence_ping($conn, $token, true);
        presence_ping($conn, presence_issue_token()['token'], true);
        $snapshot = occupancy_snapshot($conn, []);
        $testCheck = static fn() => [($snapshot['phones'] ?? null) === 2, 'Occupancy shows the total of phones on campus'];
        break;
    case 'link_needs_consent':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('zzpresence', 'x', 'Zz', 'Here', 'zzpresence@example.test', '0', 'BSIT')");
        $id = (int) $conn->insert_id;
        $_SESSION['user'] = ['id' => $id, 'username' => 'zzpresence'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['consent' => '1'];
        $plain = presence_token_parse(presence_issue_token()['token']);
        $testCheck = static function () use ($json, $conn, $id, $plain): array {
            $data = $json();
            $linkedAt = $conn->query("SELECT presence_linked_at FROM users WHERE id = {$id}")->fetch_assoc()['presence_linked_at'];
            return [$plain['user'] === null && ($data['linked'] ?? false) === true && (presence_token_parse($data['token'] ?? '')['user'] ?? null) === $id && $linkedAt !== null,
                'without consent the token stays anonymous; with consent=1 it names the account and the link time is kept'];
        };
        ob_start();
        require __DIR__ . '/../user/presence_token.php';
        break;
    case 'phone_out_beats_scan_in':
        [$id, $linked] = $linkedUser();
        $scan($id, 'entry', 120);
        $before = $onCampus($id);
        $result = presence_ping($conn, $linked, false, 'left');
        $counts = campus_presence_counts($conn);
        $snapshot = occupancy_snapshot($conn, []);
        $testCheck = static fn() => [$before && $result === 'left' && !$onCampus($id) && !in_array($id, array_column($snapshot['people'], 'id'), true)
            && $counts['inside'] === (int) $conn->query('SELECT COUNT(*) AS c FROM users u WHERE u.deleted_at IS NULL AND ' . alert_on_campus_sql())->fetch_assoc()['c'],
            'scanned in but the phone left the fence (missed exit scan): counted outside everywhere'];
        break;
    case 'phone_in_without_scan':
        [$id, $linked] = $linkedUser();
        $scan($id, 'exit', 90);
        $result = presence_ping($conn, $linked, true);
        $snapshot = occupancy_snapshot($conn, []);
        $person = array_values(array_filter($snapshot['people'], static fn($p) => $p['id'] === $id))[0] ?? null;
        $rows = $conn->query("SELECT * FROM user_geo_events WHERE user_id = {$id}")->fetch_all(MYSQLI_ASSOC);
        $testCheck = static fn() => [$result === 'ok' && $onCampus($id) && $person && str_starts_with($person['reader'], 'Last seen inside')
            && count($rows) === 1 && array_keys($rows[0]) === ['id', 'user_id', 'inside', 'started_at', 'last_seen_at'],
            'walked back in without scanning: the phone counts them inside; only inside / outside and times are stored'];
        break;
    case 'newer_scan_beats_phone':
        [$id, $linked] = $linkedUser();
        presence_ping($conn, $linked, false, 'left');
        $conn->query("UPDATE user_geo_events SET started_at = NOW() - INTERVAL 60 MINUTE, last_seen_at = NOW() - INTERVAL 60 MINUTE WHERE user_id = {$id}");
        $scan($id, 'entry', 5);
        $inAfterScan = $onCampus($id);
        $scan($id, 'exit', 1);
        $testCheck = static fn() => [$inAfterScan && !$onCampus($id), 'a gate scan newer than the phone decides'];
        break;
    case 'lost_is_not_left':
        [$id, $linked] = $linkedUser();
        presence_ping($conn, $linked, true);
        presence_ping($conn, $linked, false, 'lost');
        presence_ping($conn, $linked, false);
        $testCheck = static fn() => [$onCampus($id) && (int) $conn->query("SELECT COUNT(*) AS c FROM user_geo_events WHERE user_id = {$id}")->fetch_assoc()['c'] === 1,
            'no fresh location (or an older app) stops the anonymous count but does not mark the person outside'];
        break;
    case 'off_forgets':
        [$id, $linked] = $linkedUser();
        presence_ping($conn, $linked, true);
        presence_ping($conn, $linked, false, 'off');
        $after = presence_ping($conn, $linked, true);
        $testCheck = static fn() => [$after === 'invalid'
            && (int) $conn->query("SELECT COUNT(*) AS c FROM user_geo_events WHERE user_id = {$id}")->fetch_assoc()['c'] === 0
            && $conn->query("SELECT presence_linked_at FROM users WHERE id = {$id}")->fetch_assoc()['presence_linked_at'] === null,
            'turning it off deletes every inside / outside record and the token stops working'];
        break;
    case 'old_link_refused':
        [$id, $linked] = $linkedUser();
        $conn->query("UPDATE users SET presence_linked_at = NOW() + INTERVAL 5 MINUTE WHERE id = {$id}"); // agreed again later, on another phone
        $relinked = presence_ping($conn, $linked, true);
        $conn->query("UPDATE users SET presence_linked_at = NOW() - INTERVAL 1 MINUTE WHERE id = {$id}");
        presence_unlink($conn, $id); // signed out of the app
        $signedOut = presence_ping($conn, $linked, true);
        $testCheck = static fn() => [$relinked === 'invalid' && $signedOut === 'invalid' && !$onCampus($id), 'a token from before a newer link, or after signing out of the app, is refused'];
        break;
    case 'open_check_counts':
        // Opening the app (no "Count me on campus" needed): scanned in, but the phone says outside.
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, account_role) VALUES ('zzopen', 'x', 'Zz', 'Open', 'zzopen@example.test', '0', 'BSIT', 'student')");
        $id = (int) $conn->insert_id;
        $scan($id, 'entry', 120);
        $before = $onCampus($id);
        $_SESSION['user'] = ['id' => $id, 'username' => 'zzopen'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['inside' => '0'];
        $testCheck = static function () use ($json, $onCampus, $id, $before, $conn): array {
            $columns = array_column($conn->query('SHOW COLUMNS FROM user_geo_events')->fetch_all(MYSQLI_ASSOC), 'Field');
            return [$before && ($json()['result'] ?? '') === 'outside' && !$onCampus($id) && $columns === ['id', 'user_id', 'inside', 'started_at', 'last_seen_at'],
                'opening the app outside the fence counts the person outside even after an entry scan; only inside / outside is stored'];
        };
        ob_start();
        require __DIR__ . '/../user/presence_here.php';
        break;
    case 'open_check_needs_sign_in':
        unset($_SESSION['user']);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['inside' => '0'];
        $testCheck = static fn() => [http_response_code() === 401 && (int) $conn->query('SELECT COUNT(*) AS n FROM user_geo_events')->fetch_assoc()['n'] >= 0, 'only a signed-in person can report where they are'];
        ob_start();
        require __DIR__ . '/../user/presence_here.php';
        break;
    case 'open_check_rate_limited':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('zzopen2', 'x', 'Zz', 'Open', 'zzopen2@example.test', '0', 'BSIT')");
        $id = (int) $conn->insert_id;
        $_SESSION['user'] = ['id' => $id, 'username' => 'zzopen2'];
        $_SESSION['presence_here_at'] = time() - 5;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['inside' => '1'];
        $testCheck = static fn() => [($json()['result'] ?? '') === 'ignored' && (int) $conn->query("SELECT COUNT(*) AS n FROM user_geo_events WHERE user_id = {$id}")->fetch_assoc()['n'] === 0,
            'a second reading within 20 seconds is ignored'];
        ob_start();
        require __DIR__ . '/../user/presence_here.php';
        break;
    case 'out_again_after_scan':
        // Phone said outside last night, scanned in this morning, now outside again: the new reading must win.
        [$id, $linked] = $linkedUser();
        $conn->query("INSERT INTO user_geo_events (user_id, inside, started_at, last_seen_at) VALUES ({$id}, 0, NOW() - INTERVAL 12 HOUR, NOW() - INTERVAL 11 HOUR)");
        $scan($id, 'entry', 120);
        $inAfterScan = $onCampus($id);
        $changed = presence_geo_record($conn, $id, false);
        $testCheck = static fn() => [$inAfterScan && $changed && !$onCampus($id), 'outside again after an entry scan counts as outside (the same side is not ignored after a scan)'];
        break;
    case 'flip_flop_forgotten':
        // Inside since this morning, then readings that jump across the fence within seconds (the bug in the log:
        // exit, entry, exit, entry… one second apart). Only a change that holds is logged.
        [$id, $linked] = $linkedUser();
        $phoneWas($id, false, 120, 60); // away earlier, counting
        presence_geo_record($conn, $id, true);
        $conn->query("UPDATE user_geo_events SET started_at = NOW() - INTERVAL 30 MINUTE WHERE user_id = {$id} AND inside = 1");
        $conn->query("UPDATE rfid_scans SET scanned_at = NOW() - INTERVAL 30 MINUTE WHERE user_id = {$id}");
        foreach ([false, true, false, true, false, true] as $inside) presence_geo_record($conn, $id, $inside);
        $phoneRows = $conn->query("SELECT direction FROM rfid_scans WHERE user_id = {$id} AND source = 'phone' ORDER BY id")->fetch_all(MYSQLI_ASSOC);
        $stretches = (int) $conn->query("SELECT COUNT(*) AS n FROM user_geo_events WHERE user_id = {$id}")->fetch_assoc()['n'];
        $stillIn = $onCampus($id);
        // A real exit that holds is still logged straight away.
        presence_geo_record($conn, $id, false);
        $exitRows = (int) $conn->query("SELECT COUNT(*) AS n FROM rfid_scans WHERE user_id = {$id} AND source = 'phone' AND direction = 'exit'")->fetch_assoc()['n'];
        $testCheck = static fn() => [array_column($phoneRows, 'direction') === ['entry'] && $stretches === 2 && $stillIn && $exitRows === 1 && !$onCampus($id),
            'readings that flip back within 5 minutes leave no entry / exit rows; a change that holds is logged at once'];
        break;
    case 'phone_exit_logged_next_tap_entry':
        // Single scanner on Auto: tapped in, the phone saw them outside, so their next tap must be an entry.
        require_once __DIR__ . '/../includes/scans.php';
        [$id, $linked] = $linkedUser();
        $conn->query("UPDATE users SET rfid_number = 'ZZGEO1' WHERE id = {$id}");
        $scan($id, 'entry', 120);
        $phoneWas($id, true, 110, 5); // on campus, counting
        presence_geo_record($conn, $id, false);
        $logged = $conn->query("SELECT direction, reader_location, source FROM rfid_scans WHERE user_id = {$id} ORDER BY id DESC LIMIT 1")->fetch_assoc();
        $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('zzgeo-guard', 'x', 0, 'security', 1)");
        $tap = scan_record($conn, (int) $conn->insert_id, 'ZZGEO1', 'auto', 'exit', 'Main Gate', ['started' => hrtime(true)]);
        $testCheck = static fn() => [$logged['direction'] === 'exit' && $logged['source'] === 'phone' && $logged['reader_location'] === 'Last seen outside (phone)' && $tap['direction'] === 'entry' && $onCampus($id),
            'the phone logs "Last seen outside (phone)" as an exit, so the next tap on an Auto scanner is an entry'];
        break;
    case 'dedicated_scanner_keeps_setting':
        require_once __DIR__ . '/../includes/scans.php';
        [$id, $linked] = $linkedUser();
        $conn->query("UPDATE users SET rfid_number = 'ZZGEO1' WHERE id = {$id}");
        $scan($id, 'entry', 120);
        presence_geo_record($conn, $id, false);
        $conn->query("INSERT INTO admins (username, password_hash, must_change_password, role, is_active) VALUES ('zzgeo-guard', 'x', 0, 'security', 1)");
        $tap = scan_record($conn, (int) $conn->insert_id, 'ZZGEO1', 'manual', 'exit', 'Exit Gate', ['started' => hrtime(true)]);
        $testCheck = static fn() => [$tap['direction'] === 'exit', 'a scanner set to Exit (or Entry) records what it is set to, whatever the phone saw'];
        break;
    case 'grace_after_tap':
        // Just tapped in at the gate (on the fence): a phone reading of "outside" right after is ignored.
        [$id, $linked] = $linkedUser();
        $scan($id, 'entry', 1);
        $changed = presence_geo_record($conn, $id, false);
        $phoneRows = (int) $conn->query("SELECT COUNT(*) AS n FROM rfid_scans WHERE user_id = {$id} AND source = 'phone'")->fetch_assoc()['n'];
        $testCheck = static fn() => [!$changed && $phoneRows === 0 && $onCampus($id), 'for a few minutes after a tap, a phone reading that says the opposite is ignored'];
        break;
    case 'phone_rows_not_gate_traffic':
        require_once __DIR__ . '/../includes/dashboard_analytics.php';
        [$id, $linked] = $linkedUser();
        $scan($id, 'entry', 120);
        presence_geo_record($conn, $id, false);
        $gates = array_column(dashboard_gates($conn, date('Y-m-d 00:00:00', time() - 86400), date('Y-m-d H:i:s', time() + 60)), 'gate');
        $feed = array_column(dashboard_feed($conn, 20), 'reader');
        $testCheck = static fn() => [!in_array('Last seen outside (phone)', $gates, true) && !in_array('Last seen outside (phone)', $feed, true) && !$onCampus($id),
            'phone-logged exits count for attendance but not as gate traffic (gates chart, live activity)'];
        break;
    case 'open_check_skip_reason':
        // The phone couldn't tell (too close to the fence for its accuracy): nothing is counted, the reason is kept for Admins.
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('zzskip', 'x', 'Zz', 'Skip', 'zzskip@example.test', '0', 'BSIT')");
        $id = (int) $conn->insert_id;
        $_SESSION['user'] = ['id' => $id, 'username' => 'zzskip'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['skip' => 'near', 'accuracy' => '850'];
        $testCheck = static function () use ($json, $conn, $id): array {
            $row = $conn->query("SELECT presence_check_note, presence_check_at FROM users WHERE id = {$id}")->fetch_assoc();
            $geo = (int) $conn->query("SELECT COUNT(*) AS n FROM user_geo_events WHERE user_id = {$id}")->fetch_assoc()['n'];
            return [($json()['result'] ?? '') === 'skipped' && $row['presence_check_note'] === 'too close to the fence to tell (±850 m)' && $row['presence_check_at'] !== null && $geo === 0,
                'a check the phone could not decide is not counted, and why is kept (with its accuracy, never a location)'];
        };
        ob_start();
        require __DIR__ . '/../user/presence_here.php';
        break;
    case 'area_from_phone':
        // A known fence and building, so the grid and the building are predictable.
        $conn->query("INSERT INTO campus_geofences (id, boundary_geojson) VALUES (1, '{\"type\":\"Polygon\",\"coordinates\":[[[124.6040,11.0090],[124.6070,11.0090],[124.6070,11.0120],[124.6040,11.0120],[124.6040,11.0090]]]}') ON DUPLICATE KEY UPDATE boundary_geojson = VALUES(boundary_geojson)");
        $conn->query("INSERT INTO campus_buildings (name, capacity, readers_json, polygon_geojson) VALUES ('Zz Hall', 50, '[]', '{\"type\":\"Polygon\",\"coordinates\":[[[124.6050,11.0100],[124.6055,11.0100],[124.6055,11.0105],[124.6050,11.0105],[124.6050,11.0100]]]}')");
        $bid = (int) $conn->insert_id;
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('zzarea', 'x', 'Zz', 'Area', 'zzarea@example.test', '0', 'BSIT')");
        $id = (int) $conn->insert_id;
        $_SESSION['user'] = ['id' => $id, 'username' => 'zzarea'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['inside' => '1', 'building' => (string) $bid, 'cell' => '5:7', 'accuracy' => '12'];
        $testCheck = static function () use ($conn, $id, $bid): array {
            $row = $conn->query("SELECT presence_building_id, presence_cell, presence_area_at FROM users WHERE id = {$id}")->fetch_assoc();
            $snap = occupancy_snapshot($conn, occupancy_buildings($conn));
            $me = array_values(array_filter($snap['people'], static fn($p) => $p['id'] === $id))[0] ?? null;
            $columns = array_column($conn->query('SHOW COLUMNS FROM users')->fetch_all(MYSQLI_ASSOC), 'Field');
            $noCoordinates = !array_intersect(['latitude', 'longitude', 'lat', 'lng'], $columns);
            return [(int) $row['presence_building_id'] === $bid && $row['presence_cell'] === '5:7' && $me && $me['buildingId'] === $bid
                && $snap['byBuilding'][$bid] === 1 && count($snap['areaCells']) === 1 && $snap['areaCells'][0][2] === 1 && $noCoordinates,
                'the phone places the person in a building and a ~25 m square; Occupancy counts them there (no coordinates stored)'];
        };
        ob_start();
        require __DIR__ . '/../user/presence_here.php';
        break;
    case 'area_bad_values_ignored':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('zzarea2', 'x', 'Zz', 'Area', 'zzarea2@example.test', '0', 'BSIT')");
        $id = (int) $conn->insert_id;
        $_SESSION['user'] = ['id' => $id, 'username' => 'zzarea2'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['inside' => '1', 'building' => '99999999', 'cell' => '12.5,124.6'];
        $testCheck = static function () use ($conn, $id): array {
            $row = $conn->query("SELECT presence_building_id, presence_cell FROM users WHERE id = {$id}")->fetch_assoc();
            return [$row['presence_building_id'] === null && $row['presence_cell'] === null, 'an unknown building or anything that is not a grid square (like coordinates) is not kept'];
        };
        ob_start();
        require __DIR__ . '/../user/presence_here.php';
        break;
    case 'area_moves_on_second_reading':
        [$id] = $linkedUser();
        presence_area_update($conn, $id, null, '1:1', 10);           // first reading: kept at once
        $first = $conn->query("SELECT presence_cell FROM users WHERE id = {$id}")->fetch_assoc()['presence_cell'];
        presence_area_update($conn, $id, null, '1:2', 10);           // a move, seen once: not yet
        $once = $conn->query("SELECT presence_cell, presence_area_pending FROM users WHERE id = {$id}")->fetch_assoc();
        presence_area_update($conn, $id, null, '1:2', 10);           // seen again: moves
        $twice = $conn->query("SELECT presence_cell, presence_area_pending FROM users WHERE id = {$id}")->fetch_assoc();
        $testCheck = static fn() => [$first === '1:1' && $once === ['presence_cell' => '1:1', 'presence_area_pending' => '|1:2'] && $twice === ['presence_cell' => '1:2', 'presence_area_pending' => null],
            'the first reading is kept at once; a new square needs a second reading that agrees'];
        break;
    case 'area_jitter_does_not_hop':
        [$id] = $linkedUser();
        $conn->query("INSERT INTO campus_buildings (name, capacity, readers_json, polygon_geojson) VALUES ('Zz Lib', 50, '[]', '{\"type\":\"Polygon\",\"coordinates\":[[[124.6,11.0],[124.601,11.0],[124.601,11.001],[124.6,11.0]]]}')");
        $bid = (int) $conn->insert_id;
        // Sitting in the library; GPS jumps out to the grounds and back, again and again.
        foreach ([[$bid, '4:4'], [null, '4:5'], [$bid, '4:4'], [null, '5:5'], [$bid, '4:4'], [null, '4:5']] as [$b, $c]) presence_area_update($conn, $id, $b, $c, 15);
        $row = $conn->query("SELECT presence_building_id, presence_cell FROM users WHERE id = {$id}")->fetch_assoc();
        $testCheck = static fn() => [(int) $row['presence_building_id'] === $bid && $row['presence_cell'] === '4:4', 'single jumps out of the building and back never move the person'];
        break;
    case 'area_rough_reading_ignored':
        [$id] = $linkedUser();
        presence_area_update($conn, $id, null, '2:2', 8);
        presence_area_update($conn, $id, null, '3:3', 60);
        presence_area_update($conn, $id, null, '3:3', 60);
        $rough = $conn->query("SELECT presence_cell FROM users WHERE id = {$id}")->fetch_assoc()['presence_cell'];
        presence_area_update($conn, $id, null, '3:3', 12);
        presence_area_update($conn, $id, null, '3:3', 12);
        $good = $conn->query("SELECT presence_cell FROM users WHERE id = {$id}")->fetch_assoc()['presence_cell'];
        presence_area_update($conn, $id, null, null);
        $cleared = $conn->query("SELECT presence_cell, presence_area_pending FROM users WHERE id = {$id}")->fetch_assoc();
        $testCheck = static fn() => [$rough === '2:2' && $good === '3:3' && $cleared === ['presence_cell' => null, 'presence_area_pending' => null],
            'readings rougher than 30 m never move someone (even twice); accurate ones do; clearing still works at once'];
        break;
    case 'area_ping_endpoint_steadied':
        [$id, $linked] = $linkedUser();
        presence_ping($conn, $linked, true, '', null, '7:7', null, 10);
        presence_ping($conn, $linked, true, '', null, '7:8', null, 10);
        $once = $conn->query("SELECT presence_cell FROM users WHERE id = {$id}")->fetch_assoc()['presence_cell'];
        presence_ping($conn, $linked, true, '', null, '7:8', null, 10);
        $twice = $conn->query("SELECT presence_cell FROM users WHERE id = {$id}")->fetch_assoc()['presence_cell'];
        $testCheck = static fn() => [$once === '7:7' && $twice === '7:8', 'the background ping is steadied the same way'];
        break;
    case 'outside_clears_area':
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course, presence_cell, presence_area_at) VALUES ('zzarea3', 'x', 'Zz', 'Area', 'zzarea3@example.test', '0', 'BSIT', '1:1', NOW())");
        $id = (int) $conn->insert_id;
        $_SESSION['user'] = ['id' => $id, 'username' => 'zzarea3'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['inside' => '0'];
        $testCheck = static fn() => [$conn->query("SELECT presence_cell, presence_area_at FROM users WHERE id = {$id}")->fetch_assoc() === ['presence_cell' => null, 'presence_area_at' => null], 'leaving campus clears the area'];
        ob_start();
        require __DIR__ . '/../user/presence_here.php';
        break;
    case 'stale_area_not_shown':
        [$id, $linked] = $linkedUser();
        presence_geo_record($conn, $id, true);
        $conn->query("UPDATE users SET presence_cell = '2:2', presence_area_at = NOW() - INTERVAL 45 MINUTE WHERE id = {$id}");
        $snap = occupancy_snapshot($conn, []);
        $testCheck = static fn() => [$snap['areaCells'] === [] && $snap['areaMissing'] >= 1, 'an area older than 30 minutes is not shown on the heat map'];
        break;
    case 'last_scan_is_a_card_tap':
        // Home's "Last scan" is the last tap of a card, not an entry or exit the phone logged.
        [$id, $linked] = $linkedUser();
        $conn->query("UPDATE users SET rfid_number = 'ZZGEO1', email_verified_at = NOW() WHERE id = {$id}");
        $scan($id, 'exit', 180);
        $phoneWas($id, false, 170, 5);
        presence_geo_record($conn, $id, true); // logs "Last seen inside (phone)" now
        $_SESSION['user'] = ['id' => $id, 'username' => 'zzgeo'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['SCRIPT_NAME'] = '/CampusPresense_2.0/user/dashboard.php';
        $testCheck = static function () use ($conn, $id): array {
            preg_match('#<small>Last scan</small><strong>(.*?)</strong>#s', $GLOBALS['page_output'], $m);
            $phoneRows = (int) $conn->query("SELECT COUNT(*) FROM rfid_scans WHERE user_id = {$id} AND source = 'phone'")->fetch_row()[0];
            return [$phoneRows === 1 && isset($m[1]) && str_contains($m[1], '3'), 'Home "Last scan" shows the card tap 3 h ago, not the phone-logged entry just now (got: ' . ($m[1] ?? 'none') . ')'];
        };
        ob_start();
        require __DIR__ . '/../user/dashboard.php';
        break;
    case 'background_ping_sends_area':
        // App 1.10's background "still here" carries the building and ~25 m square; "left" clears them.
        $conn->query("INSERT INTO campus_buildings (name, capacity, readers_json, polygon_geojson) VALUES ('Zz Lab', 30, '[]', '{\"type\":\"Polygon\",\"coordinates\":[[[124.6050,11.0100],[124.6055,11.0100],[124.6055,11.0105],[124.6050,11.0105],[124.6050,11.0100]]]}')");
        $bid = (int) $conn->insert_id;
        [$id, $linked] = $linkedUser();
        presence_ping($conn, $linked, true, '', $bid, '4:9');
        $after = $conn->query("SELECT presence_building_id, presence_cell FROM users WHERE id = {$id}")->fetch_assoc();
        $conn->query("UPDATE user_geo_events SET started_at = NOW() - INTERVAL 5 MINUTE WHERE user_id = {$id}");
        presence_ping($conn, $linked, false, 'left');
        $cleared = $conn->query("SELECT presence_building_id, presence_cell FROM users WHERE id = {$id}")->fetch_assoc();
        presence_ping($conn, $linked, true, '', 99999999, '51.5,-0.1');
        $bad = $conn->query("SELECT presence_building_id, presence_cell FROM users WHERE id = {$id}")->fetch_assoc();
        $testCheck = static fn() => [(int) $after['presence_building_id'] === $bid && $after['presence_cell'] === '4:9' && $cleared === ['presence_building_id' => null, 'presence_cell' => null]
            && $bad === ['presence_building_id' => null, 'presence_cell' => null],
            'the background count keeps the building and square, leaving clears them, and bad values (coordinates) are refused'];
        break;
    case 'config_needs_sign_in':
        unset($_SESSION['user']);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $testCheck = static fn() => [http_response_code() === 401 && ($json()['ok'] ?? true) === false, 'the map settings for the app need a sign-in'];
        ob_start();
        require __DIR__ . '/../user/presence_config.php';
        break;
    case 'config_has_fence_buildings_grid':
        $conn->query("INSERT INTO campus_geofences (id, boundary_geojson) VALUES (1, '{\"type\":\"Polygon\",\"coordinates\":[[[124.6040,11.0090],[124.6070,11.0090],[124.6070,11.0120],[124.6040,11.0120],[124.6040,11.0090]]]}') ON DUPLICATE KEY UPDATE boundary_geojson = VALUES(boundary_geojson)");
        $conn->query("INSERT INTO campus_buildings (name, capacity, readers_json, polygon_geojson) VALUES ('Zz Hall', 50, '[]', '{\"type\":\"Polygon\",\"coordinates\":[[[124.6050,11.0100],[124.6055,11.0100],[124.6055,11.0105],[124.6050,11.0105],[124.6050,11.0100]]]}')");
        $conn->query("INSERT INTO users (username, password_hash, first_name, last_name, email, phone, department_course) VALUES ('zzcfg', 'x', 'Zz', 'Cfg', 'zzcfg@example.test', '0', 'BSIT')");
        $_SESSION['user'] = ['id' => (int) $conn->insert_id, 'username' => 'zzcfg'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $testCheck = static function () use ($json): array {
            $data = $json();
            $hall = array_values(array_filter($data['buildings'] ?? [], static fn($b) => count($b['ring']) === 5 && abs($b['ring'][0][0] - 11.0100) < 1e-6 && abs($b['ring'][0][1] - 124.6050) < 1e-6));
            return [($data['ok'] ?? false) && count($data['fence'][0] ?? []) === 5 && count($data['grid'] ?? []) === 4 && $hall,
                'signed in, the app gets the fence, the buildings (as [lat, lng] rings) and the area grid'];
        };
        ob_start();
        require __DIR__ . '/../user/presence_config.php';
        break;
}
