<?php
// HTTP regression for the installed Android app, which rejects all /admin/ navigation.
// Uses synthetic accounts in the dedicated feature-test database; never run against a live database.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!in_array(getenv('CAMPUSPRESENSE_DB_NAME'), ['campus_presense_feature_tests', 'campus_presense_ci'], true)) {
    fwrite(STDOUT, "SKIP mobile HTTP test: use the dedicated feature-test or CI database.\n");
    exit(0);
}
require_once __DIR__ . '/../includes/init.php';
$prefix = 'zzmobile' . bin2hex(random_bytes(5));
$password = 'Mobile staff old 123!';
$adminIds = [];
$userIds = [];
$clients = [];
$server = null;
$tmp = sys_get_temp_dir() . '/' . $prefix;
mkdir($tmp, 0700);
$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    fwrite(STDOUT, "PASS {$message}\n");
};
try {
    // This test exercises sign-in with no robot failures and never sends mail from the HTTP process.
    putenv('CAMPUSPRESENSE_TURNSTILE_SITE_KEY=');
    putenv('CAMPUSPRESENSE_TURNSTILE_SECRET_KEY=');
    $fixtures = [];
    foreach (['admin', 'security', 'drrm', 'setup', 'temporary', 'code'] as $kind) {
        $role = in_array($kind, ['admin', 'security', 'drrm'], true) ? $kind : 'admin';
        $username = $prefix . '-' . $kind;
        $email = $username . '@example.test';
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("INSERT INTO admins (username, password_hash, first_name, last_name, email, role, is_active, must_change_password) VALUES (?, ?, 'Mobile', 'Staff', ?, ?, 1, 0)");
        $stmt->bind_param('ssss', $username, $hash, $email, $role); $stmt->execute();
        $adminId = (int) $conn->insert_id;
        $adminIds[] = $adminId;
        $_SESSION['admin'] = ['id' => $adminId, 'username' => $username, 'role' => $role];
        if ($kind !== 'setup') {
            $error = staff_user_setup($conn, ['first_name' => 'Mobile', 'last_name' => 'Staff', 'email' => $email, 'department' => PROGRAMS_OFFICE]);
            if ($error) throw new RuntimeException($error);
            $userIds[] = (int) staff_user_account($conn, $adminId)['id'];
        }
        if ($kind === 'temporary') $conn->query("UPDATE admins SET must_change_password = 1 WHERE id = {$adminId}");
        $fixtures[$kind] = ['id' => $adminId, 'username' => $username, 'email' => $email];
    }
    // Seed a known second-step challenge and its browser session; the real code checker still verifies it.
    $code = '482619';
    $codeHash = password_hash($code, PASSWORD_DEFAULT);
    $codeAdminId = $fixtures['code']['id'];
    $stmt = $conn->prepare("INSERT INTO admin_email_challenges (admin_id, purpose, code_hash, expires_at) VALUES (?, 'login', ?, NOW() + INTERVAL 10 MINUTE)");
    $stmt->bind_param('is', $codeAdminId, $codeHash); $stmt->execute();
    $challengeId = (int) $conn->insert_id;
    session_write_close();
    session_save_path($tmp);
    $seedSession = bin2hex(random_bytes(16));
    session_id($seedSession);
    session_start();
    $seedSession = session_id();
    $_SESSION = ['pending_admin_id' => $codeAdminId, 'pending_admin_challenge' => $challengeId, 'pending_admin_portal' => 'user'];
    session_write_close();

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $reason);
    if (!$socket) throw new RuntimeException($reason);
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $base = 'http://' . $address;
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $tmp, '-S', $address, '-t', dirname(__DIR__), __DIR__ . '/support/mobile_staff_router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/server.log', 'a'], 2 => ['file', $tmp . '/server.log', 'a']], $pipes, dirname(__DIR__));
    if (!is_resource($server)) throw new RuntimeException('Could not start the local HTTP test server.');
    for ($i = 0; $i < 50; $i++) {
        $ready = @stream_socket_client('tcp://' . $address, $errno, $reason, 0.1);
        if ($ready) { fclose($ready); break; }
        usleep(50000);
    }
    $client = static function () use (&$clients) {
        $curl = curl_init();
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_USERAGENT => 'Mozilla/5.0 Android CampusPresenseUser/1.14', CURLOPT_TIMEOUT => 30]);
        $clients[] = $curl;
        return $curl;
    };
    $request = static function ($curl, string $path, ?array $post = null) use ($base): array {
        if (str_contains($path, '/admin/')) throw new RuntimeException('Android would block this redirect: ' . $path);
        curl_setopt_array($curl, [CURLOPT_URL => $base . $path, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_POST => $post !== null]);
        if ($post !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
        $raw = curl_exec($curl);
        if ($raw === false) throw new RuntimeException(curl_error($curl));
        $size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        $headers = substr($raw, 0, $size);
        preg_match('/^Location:\s*(.+)$/mi', $headers, $match);
        $next = trim($match[1] ?? '');
        if ($next !== '' && !str_starts_with($next, '/')) {
            $next = str_starts_with($next, '../user/') ? '/CampusPresense_2.0/user/' . substr($next, 8) : dirname($path) . '/' . $next;
        }
        return ['status' => curl_getinfo($curl, CURLINFO_HTTP_CODE), 'body' => substr($raw, $size), 'next' => $next];
    };
    $follow = static function ($curl, array $response) use ($request): array {
        for ($i = 0; $response['next'] !== '' && $i < 8; $i++) $response = $request($curl, $response['next']);
        if ($response['next'] !== '') throw new RuntimeException('Sign-in redirect loop.');
        return $response;
    };
    $csrf = static function (array $response): string {
        if (!preg_match('/name="_csrf" value="([a-f0-9]+)"/', $response['body'], $match)) throw new RuntimeException('No CSRF token on the sign-in form.');
        return $match[1];
    };
    foreach ($fixtures as $kind => $fixture) {
        $curl = $client();
        if ($kind === 'code') {
            curl_setopt($curl, CURLOPT_COOKIE, session_name() . '=' . $seedSession);
            $page = $request($curl, '/CampusPresense_2.0/user/staff_verify.php');
            $page = $follow($curl, $request($curl, '/CampusPresense_2.0/user/staff_verify.php', ['_csrf' => $csrf($page), 'code' => '000000']));
            $check($page['status'] === 200 && str_contains($page['body'], 'wrong or has expired'), 'mobile wrong sign-in code stays on an allowed verification screen');
            $response = $request($curl, '/CampusPresense_2.0/user/staff_verify.php', ['_csrf' => $csrf($page), 'code' => $code]);
            curl_setopt($curl, CURLOPT_COOKIE, '');
        } else {
            $page = $request($curl, '/CampusPresense_2.0/login.php');
            if ($kind === 'security') {
                $page = $follow($curl, $request($curl, '/CampusPresense_2.0/login.php', ['_csrf' => $csrf($page), 'username' => $fixture['username'], 'password' => 'wrong password']));
                $check($page['status'] === 200 && str_contains($page['body'], 'Invalid username or password'), 'mobile wrong staff password returns to the allowed sign-in page');
            }
            $response = $request($curl, '/CampusPresense_2.0/login.php', ['_csrf' => $csrf($page), 'username' => $fixture['username'], 'password' => $password, 'remember_me' => '1']);
        }
        $page = $follow($curl, $response);
        if ($kind === 'setup') {
            $check(str_contains($page['body'], 'Create my campus profile'), 'mobile first-time staff setup opens');
            $page = $follow($curl, $request($curl, '/CampusPresense_2.0/user/staff_profile.php', ['_csrf' => $csrf($page), 'action' => 'create', 'first_name' => 'Mobile', 'last_name' => 'Staff', 'email' => $fixture['email'], 'department' => PROGRAMS_OFFICE, 'phone' => '']));
        }
        if ($kind === 'temporary') {
            $check(str_contains($page['body'], 'Choose your own password'), 'mobile temporary password screen opens');
            $page = $follow($curl, $request($curl, '/CampusPresense_2.0/user/staff_password.php', ['_csrf' => $csrf($page), 'current_password' => $password, 'new_password' => 'Mobile changed password 456!', 'confirm_password' => 'Mobile changed password 456!']));
        }
        $check($page['status'] === 200 && str_contains($page['body'], 'Attendance History'), 'mobile ' . $kind . ' reaches its user dashboard without /admin/ redirects');
        $profile = $request($curl, '/CampusPresense_2.0/user/settings.php');
        $check(str_contains($profile['body'], 'staff-role-tag-') && !str_contains($profile['body'], 'href="../admin/'), 'mobile ' . $kind . ' profile has its staff tag and no blocked staff links');
        if ($kind === 'admin') {
            $remember = null;
            foreach (curl_getinfo($curl, CURLINFO_COOKIELIST) as $cookie) if (str_contains($cookie, "\t" . STAFF_REMEMBER_COOKIE . "\t")) $remember = $cookie;
            $check($remember !== null, 'mobile staff remember-me cookie is issued');
            curl_setopt($curl, CURLOPT_COOKIELIST, 'ALL');
            curl_setopt($curl, CURLOPT_COOKIELIST, $remember);
            $restored = $follow($curl, $request($curl, '/CampusPresense_2.0/login.php'));
            $check($restored['status'] === 200 && str_contains($restored['body'], 'Attendance History'), 'mobile remembered staff session returns to its user dashboard');
        }
    }
} catch (Throwable $failure) {
    fwrite(STDERR, 'FAIL ' . $failure->getMessage() . "\n");
    $failed = true;
} finally {
    foreach ($clients as $curl) curl_close($curl);
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    foreach ($adminIds as $id) {
        $linked = $conn->query("SELECT linked_user_id FROM admins WHERE id = {$id}")->fetch_assoc();
        if (!empty($linked['linked_user_id'])) $userIds[] = (int) $linked['linked_user_id'];
        $conn->query("DELETE FROM admin_audit_logs WHERE admin_id = {$id}");
        $conn->query("DELETE FROM admins WHERE id = {$id} AND username LIKE '{$prefix}%'");
    }
    foreach (array_unique($userIds) as $id) $conn->query("DELETE FROM users WHERE id = {$id} AND username LIKE '{$prefix}%'");
    $conn->query("DELETE FROM authentication_attempts WHERE username LIKE '{$prefix}%'");
    foreach (glob($tmp . '/*') ?: [] as $path) if (is_file($path)) unlink($path);
    rmdir($tmp);
}
exit(!empty($failed) ? 1 : 0);
