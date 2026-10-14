<?php
/**
 * Push notifications to the Campus Presense phone app (Firebase Cloud Messaging, HTTP v1).
 *
 * Settings (private config):
 *   CAMPUSPRESENSE_FCM_SERVICE_ACCOUNT  path to the Firebase service-account JSON file (keep it outside the web folder)
 * The Firebase project id comes from that file. The site signs a short sign-in token with the file's private key,
 * trades it with Google for an access token (kept in storage/fcm-access.json for up to an hour), then sends.
 *
 * Each app install registers its Firebase token after sign-in (user/push_register.php); people can turn push
 * off in Settings (users.receive_push_notifications), except for emergencies.
 * Command-line runs (the test suites) never send real pushes: they are kept in $GLOBALS['campus_push_outbox'].
 */

const CAMPUS_PUSH_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
/** Requests sent to Firebase at the same time. */
const CAMPUS_PUSH_PARALLEL = 20;
/** App installs kept per account (the oldest are dropped). */
const CAMPUS_PUSH_TOKENS_PER_USER = 10;

/** The service account (project_id, client_email, private_key, token_uri), or null when push isn't set up. */
function campus_push_account(): ?array
{
    static $cache = [];
    $path = (string) (getenv('CAMPUSPRESENSE_FCM_SERVICE_ACCOUNT') ?: '');
    if ($path === '') return null;
    if (array_key_exists($path, $cache)) return $cache[$path];
    $account = is_file($path) && is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;
    $valid = is_array($account) && ($account['type'] ?? '') === 'service_account'
        && preg_match('/^[a-z0-9-]{4,40}$/', (string) ($account['project_id'] ?? ''))
        && !empty($account['client_email']) && !empty($account['private_key']);
    return $cache[$path] = $valid ? $account : null;
}

function campus_push_ready(): bool
{
    return campus_push_account() !== null && function_exists('curl_multi_init') && function_exists('openssl_sign');
}

function campus_push_project(): string
{
    return (string) (campus_push_account()['project_id'] ?? '');
}

function campus_push_b64(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/** A Google access token for sending, reused until five minutes before it runs out. */
function campus_push_access_token(): ?string
{
    $account = campus_push_account();
    if (!$account) return null;
    $cacheFile = dirname(__DIR__) . '/storage/fcm-access.json';
    $cached = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
    if (is_array($cached) && ($cached['account'] ?? '') === $account['client_email'] && ($cached['expires'] ?? 0) > time() + 300 && !empty($cached['token'])) {
        return $cached['token'];
    }
    $tokenUri = (string) ($account['token_uri'] ?? 'https://oauth2.googleapis.com/token');
    $now = time();
    $unsigned = campus_push_b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.'
        . campus_push_b64(json_encode(['iss' => $account['client_email'], 'scope' => CAMPUS_PUSH_SCOPE, 'aud' => $tokenUri, 'iat' => $now, 'exp' => $now + 3600]));
    $key = openssl_pkey_get_private((string) $account['private_key']);
    if (!$key || !openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
        $GLOBALS['campus_push_last_error'] = 'The Firebase service-account key could not be read.';
        return null;
    }
    $curl = curl_init($tokenUri);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned . '.' . campus_push_b64($signature)]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
    ]);
    $response = json_decode((string) curl_exec($curl), true);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($status !== 200 || empty($response['access_token'])) {
        $GLOBALS['campus_push_last_error'] = 'Google refused the Firebase service account (HTTP ' . $status . ').';
        return null;
    }
    $expires = $now + (int) ($response['expires_in'] ?? 3600);
    @file_put_contents($cacheFile, json_encode(['account' => $account['client_email'], 'token' => $response['access_token'], 'expires' => $expires]), LOCK_EX);
    @chmod($cacheFile, 0600);
    return $response['access_token'];
}

/** A Firebase registration token as the app sends it, or null when it doesn't look like one. */
function campus_push_clean_token(string $token): ?string
{
    $token = trim($token);
    return preg_match('/^[A-Za-z0-9_:\-.]{20,512}$/', $token) ? $token : null;
}

/** Links this app install to the signed-in account (moving it from whoever used the phone before). */
function campus_push_register(mysqli $conn, int $userId, string $token): bool
{
    $token = campus_push_clean_token($token);
    if ($token === null || $userId <= 0) return false;
    $hash = hash('sha256', $token);
    $save = $conn->prepare('INSERT INTO user_push_tokens (user_id, token, token_hash, last_seen) VALUES (?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), token = VALUES(token), last_seen = NOW()');
    $save->bind_param('iss', $userId, $token, $hash);
    $save->execute();
    $save->close();
    // Keep only the newest installs for this account.
    $limit = CAMPUS_PUSH_TOKENS_PER_USER;
    $old = $conn->prepare('DELETE FROM user_push_tokens WHERE user_id = ? AND id NOT IN (SELECT id FROM (SELECT id FROM user_push_tokens WHERE user_id = ? ORDER BY COALESCE(last_seen, created_at) DESC, id DESC LIMIT ?) AS keep)');
    $old->bind_param('iii', $userId, $userId, $limit);
    $old->execute();
    $old->close();
    return true;
}

/** Stops pushes to one app install (signing out, or Firebase says the token is gone). */
function campus_push_unregister(mysqli $conn, string $token): void
{
    $hash = hash('sha256', trim($token));
    $delete = $conn->prepare('DELETE FROM user_push_tokens WHERE token_hash = ?');
    $delete->bind_param('s', $hash);
    $delete->execute();
    $delete->close();
}

/** Firebase tokens of the given users who allow push ($emergency ignores the opt-out). */
function campus_push_tokens_for_users(mysqli $conn, array $userIds, bool $emergency = false): array
{
    $ids = array_values(array_filter(array_map('intval', $userIds), static fn($id) => $id > 0));
    if (!$ids) return [];
    $result = $conn->query('SELECT t.token FROM user_push_tokens t JOIN users u ON u.id = t.user_id WHERE t.user_id IN (' . implode(',', $ids) . ')'
        . ($emergency ? '' : ' AND u.receive_push_notifications = 1'));
    return array_column($result->fetch_all(MYSQLI_ASSOC), 'token');
}

/**
 * The Firebase message for one token. $tone 'danger' uses the high-importance "Emergency alerts" channel.
 * $link is a user-portal page (e.g. "notifications.php") that the app opens when the notification is tapped.
 * A data message: the app always shows it itself (open or closed), so it can also send a delivery receipt.
 * $extra adds data, e.g. the receipt fields from campus_push_receipt_fields().
 */
function campus_push_message(string $token, string $title, string $body, string $link, string $tone, array $extra = []): array
{
    $channel = $tone === 'danger' ? 'campus_emergency' : 'campus_alerts';
    $title = mb_substr(trim($title), 0, 120);
    $body = mb_substr(trim(preg_replace('/\s+/u', ' ', $body)), 0, 400);
    return ['message' => [
        'token' => $token,
        'data' => array_map('strval', ['link' => $link, 'channel' => $channel, 'title' => $title, 'body' => $body] + $extra),
        'android' => ['priority' => 'high', 'ttl' => '86400s'],
    ]];
}

/** Data an alert push carries so the phone can confirm it arrived: the alert, when it was sent (ms), and a signature. */
function campus_push_receipt_fields(int $announcementId): array
{
    $sent = (int) round(microtime(true) * 1000);
    return ['aid' => $announcementId, 'sent' => $sent, 'sig' => campus_push_receipt_sig($announcementId, $sent)];
}

function campus_push_receipt_sig(int $announcementId, int $sent): string
{
    return substr(hash_hmac('sha256', 'push-receipt|' . $announcementId . '|' . $sent, presence_key()), 0, 32);
}

/**
 * A phone confirming an alert push arrived (push_receipt.php). Counted once per app install; the delay is from
 * sending until the receipt came in. Returns false for a bad signature or an old/unknown alert.
 */
function campus_push_receipt(mysqli $conn, int $announcementId, int $sent, string $sig, string $token): bool
{
    $now = (int) round(microtime(true) * 1000);
    if ($announcementId <= 0 || !hash_equals(campus_push_receipt_sig($announcementId, $sent), $sig) || $sent > $now + 5000 || $now - $sent > 3 * 86400000) return false;
    $token = campus_push_clean_token($token);
    if ($token === null) return false;
    $delay = max(0, $now - $sent);
    $hash = hash('sha256', $token);
    $save = $conn->prepare('INSERT IGNORE INTO push_receipts (announcement_id, token_hash, delay_ms) SELECT id, ?, ? FROM campus_announcements WHERE id = ?');
    $save->bind_param('sii', $hash, $delay, $announcementId);
    $save->execute();
    $save->close();
    return true;
}

/**
 * Sends the same notification to many app installs. Returns ['tokens' => how many, 'accepted' => taken by Firebase,
 * 'failed' => refused, 'gone' => tokens Firebase says no longer exist (callers delete them)].
 */
function campus_send_push_many(array $tokens, string $title, string $body, string $link = 'notifications.php', string $tone = 'info', array $extra = []): array
{
    $tokens = array_values(array_unique(array_filter(array_map(static fn($token) => campus_push_clean_token((string) $token), $tokens))));
    $result = ['tokens' => count($tokens), 'accepted' => 0, 'failed' => 0, 'gone' => []];
    if (!$tokens) return $result;
    if (PHP_SAPI === 'cli' && getenv('CAMPUSPRESENSE_MAIL_ALLOW_CLI') !== '1') {
        foreach ($tokens as $token) $GLOBALS['campus_push_outbox'][] = campus_push_message($token, $title, $body, $link, $tone, $extra)['message'];
        $result['accepted'] = count($tokens);
        return $result;
    }
    $accessToken = campus_push_ready() ? campus_push_access_token() : null;
    if ($accessToken === null) {
        $result['failed'] = count($tokens);
        return $result;
    }
    $url = 'https://fcm.googleapis.com/v1/projects/' . campus_push_project() . '/messages:send';
    foreach (array_chunk($tokens, CAMPUS_PUSH_PARALLEL) as $batch) {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($batch as $token) {
            $message = campus_push_message($token, $title, $body, $link, $tone, $extra);
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($message),
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json; charset=utf-8'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 10,
            ]);
            curl_multi_add_handle($multi, $curl);
            $handles[$token] = $curl;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) curl_multi_select($multi, 1.0);
        } while ($running && $status === CURLM_OK);
        foreach ($handles as $token => $curl) {
            $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($code === 200) {
                $result['accepted']++;
            } else {
                $result['failed']++;
                $error = json_decode((string) curl_multi_getcontent($curl), true);
                $reason = '';
                foreach ($error['error']['details'] ?? [] as $detail) $reason = $detail['errorCode'] ?? $reason;
                // The app was uninstalled or the token was replaced: stop sending to it.
                if ($code === 404 || $reason === 'UNREGISTERED' || ($code === 400 && $reason === 'INVALID_ARGUMENT' && str_contains((string) ($error['error']['message'] ?? ''), 'registration token'))) {
                    $result['gone'][] = $token;
                }
                $GLOBALS['campus_push_last_error'] = 'Firebase answered HTTP ' . $code . ($reason !== '' ? ' (' . $reason . ')' : '') . '.';
            }
            curl_multi_remove_handle($multi, $curl);
            curl_close($curl);
        }
        curl_multi_close($multi);
    }
    return $result;
}

/**
 * Sends to the given users' app installs and forgets tokens Firebase no longer knows. Same result as campus_send_push_many.
 * $emergency (emergency alerts only) also reaches people who turned push off.
 */
function campus_push_users(mysqli $conn, array $userIds, string $title, string $body, string $link = 'notifications.php', string $tone = 'info', bool $emergency = false): array
{
    $result = campus_send_push_many(campus_push_tokens_for_users($conn, $userIds, $emergency), $title, $body, $link, $tone);
    foreach ($result['gone'] as $token) campus_push_unregister($conn, $token);
    return $result;
}
