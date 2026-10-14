<?php
// Checks the anonymous "on campus now" count from the phone app: tokens only for signed-in people, signatures
// and expiry enforced, pings counted once a minute at most, "left" removes the phone, old pings expire, the
// stored fingerprint changes daily and nothing about the person is stored. Rolled-back transaction.
// Usage: php tests/presence.php            (runs every scenario in its own process)
//        php tests/presence.php <scenario> (internal)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$scenarios = ['token_needs_sign_in', 'token_for_signed_in', 'forged_and_expired_refused', 'ping_counts_once', 'leaving_removes', 'old_pings_expire', 'daily_fingerprint', 'ping_endpoint_needs_no_session', 'occupancy_shows_total'];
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

switch ($scenario) {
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
}
