<?php
/**
 * Text messages (SMS).
 *
 * Main route: an Android phone running "SMS Gateway for Android" (sms-gate.app). The site asks the gateway's
 * relay to send, and the phone sends a normal SMS with its own SIM. Settings (private config):
 *   CAMPUSPRESENSE_SMS_GATEWAY_URL       default https://api.sms-gate.app/3rdparty/v1 (cloud relay)
 *   CAMPUSPRESENSE_SMS_GATEWAY_USER      the "Cloud server" username shown in the app
 *   CAMPUSPRESENSE_SMS_GATEWAY_PASSWORD  the "Cloud server" password shown in the app
 * Fallback: Amazon SNS, used only when no gateway is set up and AWS keys are (AWS_ACCESS_KEY_ID / _SECRET_ACCESS_KEY).
 *
 * Command-line runs (the test suites) never send real texts: they are kept in $GLOBALS['campus_sms_outbox'].
 */

const CAMPUS_SMS_DEFAULT_GATEWAY = 'https://api.sms-gate.app/3rdparty/v1';
/** Numbers per gateway request; the phone itself sends them one after another. */
const CAMPUS_SMS_BATCH = 50;

function campus_sms_gateway_settings(): array
{
    $url = rtrim((string) (getenv('CAMPUSPRESENSE_SMS_GATEWAY_URL') ?: CAMPUS_SMS_DEFAULT_GATEWAY), '/');
    return ['url' => $url, 'user' => (string) (getenv('CAMPUSPRESENSE_SMS_GATEWAY_USER') ?: ''), 'password' => (string) (getenv('CAMPUSPRESENSE_SMS_GATEWAY_PASSWORD') ?: '')];
}

function campus_sms_gateway_ready(): bool
{
    $settings = campus_sms_gateway_settings();
    return $settings['user'] !== '' && $settings['password'] !== '' && str_starts_with($settings['url'], 'http') && function_exists('curl_init');
}

function campus_sms_aws_ready(): bool
{
    $region = getenv('CAMPUSPRESENSE_AWS_REGION') ?: 'ap-southeast-1';
    return (getenv('AWS_ACCESS_KEY_ID') ?: '') !== ''
        && (getenv('AWS_SECRET_ACCESS_KEY') ?: '') !== ''
        && (bool) preg_match('/^[a-z0-9-]+$/', $region)
        && function_exists('curl_init');
}

function campus_sms_ready(): bool
{
    return campus_sms_gateway_ready() || campus_sms_aws_ready();
}

/** Which way texts go out right now, for the admin pages. */
function campus_sms_provider(): string
{
    return campus_sms_gateway_ready() ? 'Phone gateway' : (campus_sms_aws_ready() ? 'Amazon SNS' : 'Not set up');
}

/**
 * A phone number in international form (+639171234567), or null if it can't be a real number.
 * Philippine numbers are accepted the way people type them: 09171234567, 9171234567, 639171234567, +63 917 123 4567.
 */
function campus_sms_number(string $phone): ?string
{
    $digits = preg_replace('/[^0-9+]/', '', trim($phone));
    if ($digits === '' || substr_count($digits, '+') > (str_starts_with($digits, '+') ? 1 : 0)) return null;
    if (preg_match('/^09\d{9}$/', $digits)) return '+63' . substr($digits, 1);
    if (preg_match('/^9\d{9}$/', $digits)) return '+63' . $digits;
    if (preg_match('/^639\d{9}$/', $digits)) return '+' . $digits;
    if (preg_match('/^\+[1-9]\d{7,14}$/', $digits)) return $digits;
    return null;
}

/** Sends one text. Accepts local Philippine formats (09…). Returns true when the gateway (or SNS) accepted it. */
function campus_send_sms(string $phoneNumber, string $message): bool
{
    $number = campus_sms_number($phoneNumber);
    $GLOBALS['campus_sms_last_error'] = null;
    if ($number === null || trim($message) === '' || !mb_check_encoding($message, 'UTF-8') || mb_strlen($message, 'UTF-8') > 1600) {
        $GLOBALS['campus_sms_last_error'] = 'Enter a valid phone number and a message of up to 1,600 characters.';
        return false;
    }
    return campus_send_sms_many([$number], $message)['accepted'] === 1;
}

/**
 * Sends the same text to many numbers (alerts). Numbers are tidied and de-duplicated; invalid ones are skipped.
 * Returns ['numbers' => valid numbers, 'accepted' => how many the gateway took, 'failed' => how many it refused,
 * 'batches' => [[gateway message ID, numbers in it], …] for checking delivery later (phone gateway only)].
 */
function campus_send_sms_many(array $phoneNumbers, string $message): array
{
    $numbers = array_values(array_unique(array_filter(array_map(static fn($phone) => campus_sms_number((string) $phone), $phoneNumbers))));
    $result = ['numbers' => count($numbers), 'accepted' => 0, 'failed' => 0, 'batches' => []];
    if (!$numbers) return $result;
    if (PHP_SAPI === 'cli' && getenv('CAMPUSPRESENSE_MAIL_ALLOW_CLI') !== '1') {
        foreach ($numbers as $number) $GLOBALS['campus_sms_outbox'][] = ['to' => $number, 'message' => $message];
        $result['accepted'] = count($numbers);
        return $result;
    }
    if (campus_sms_gateway_ready()) {
        foreach (array_chunk($numbers, CAMPUS_SMS_BATCH) as $batch) {
            $ok = campus_sms_gateway_send($batch, $message);
            $result[$ok ? 'accepted' : 'failed'] += count($batch);
            if ($ok && ($GLOBALS['campus_sms_last_id'] ?? '') !== '') $result['batches'][] = [$GLOBALS['campus_sms_last_id'], count($batch)];
        }
        return $result;
    }
    if (campus_sms_aws_ready()) {
        foreach ($numbers as $number) $result[campus_sms_aws_send($number, $message) ? 'accepted' : 'failed']++;
        return $result;
    }
    $GLOBALS['campus_sms_last_error'] = 'Text messages are not set up.';
    $result['failed'] = count($numbers);
    return $result;
}

/** One request to the phone gateway; the phone queues the texts and sends them with its SIM. */
function campus_sms_gateway_send(array $numbers, string $message): bool
{
    $settings = campus_sms_gateway_settings();
    $request = static function (string $path, array $payload) use ($settings): array {
        $curl = curl_init($settings['url'] . $path);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_USERPWD => $settings['user'] . ':' . $settings['password'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 25,
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_errno($curl);
        return [$status, $error, is_string($body) ? $body : ''];
    };
    [$status, $error, $body] = $request('/messages', ['textMessage' => ['text' => $message], 'phoneNumbers' => $numbers]);
    // Older gateway versions use the original message format.
    if ($status === 400 || $status === 404) [$status, $error, $body] = $request('/message', ['message' => $message, 'phoneNumbers' => $numbers]);
    if ($error !== 0 || $status < 200 || $status >= 300) {
        $GLOBALS['campus_sms_last_error'] = $status === 401 ? 'The SMS gateway refused the username or password.' : 'The SMS gateway could not be reached (HTTP ' . $status . ').';
        error_log('Campus SMS gateway: request failed (HTTP ' . $status . ', cURL ' . $error . ').');
        return false;
    }
    $GLOBALS['campus_sms_last_id'] = (string) (json_decode($body, true)['id'] ?? '');
    return true;
}

/**
 * The phone's report on one batch of texts: ['final' => no more changes expected, 'reached' => recipients the
 * texts were delivered to, 'lost' => recipients they failed for, 'outAt' / 'reachedAt' => Unix times the phone
 * sent them / they were delivered, when the gateway reports them]. Null when the gateway can't be asked.
 */
function campus_sms_gateway_status(string $messageId): ?array
{
    $settings = campus_sms_gateway_settings();
    if (!campus_sms_gateway_ready() || $messageId === '') return null;
    $curl = curl_init($settings['url'] . '/messages/' . rawurlencode($messageId));
    curl_setopt_array($curl, [CURLOPT_USERPWD => $settings['user'] . ':' . $settings['password'], CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 6]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    if ($status === 404) return ['final' => true, 'reached' => 0, 'lost' => 0, 'outAt' => null, 'reachedAt' => null]; // expired on the gateway
    $data = is_string($body) && $status >= 200 && $status < 300 ? json_decode($body, true) : null;
    if (!is_array($data)) return null;
    $state = strtolower((string) ($data['state'] ?? ''));
    $recipients = is_array($data['recipients'] ?? null) ? $data['recipients'] : [];
    $states = array_map(static fn($recipient) => strtolower((string) ($recipient['state'] ?? $state)), $recipients) ?: [$state];
    $time = static function (string $name) use ($data): ?int {
        foreach ((array) ($data['states'] ?? []) as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0 && is_string($value) && ($unix = strtotime($value)) !== false) return $unix;
        }
        return null;
    };
    return [
        'final' => !in_array($state, ['pending', 'processed', 'sent', ''], true) || !array_diff($states, ['delivered', 'failed']),
        'reached' => count(array_keys($states, 'delivered', true)),
        'lost' => count(array_keys($states, 'failed', true)),
        'outAt' => $time('Sent'),
        'reachedAt' => $time('Delivered'),
    ];
}

/**
 * Whether the gateway accepts our login, and when the phone was last online. Sends nothing.
 * Returns ['ok' => bool, 'message' => text for the admin, 'device' => name, 'lastSeen' => ISO time or null].
 */
function campus_sms_gateway_check(): array
{
    if (!campus_sms_gateway_ready()) return ['ok' => false, 'message' => 'The SMS gateway is not set up.', 'device' => null, 'lastSeen' => null];
    $settings = campus_sms_gateway_settings();
    $curl = curl_init($settings['url'] . '/devices');
    curl_setopt_array($curl, [CURLOPT_USERPWD => $settings['user'] . ':' . $settings['password'], CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    if ($status === 401) return ['ok' => false, 'message' => 'The gateway refused the username or password. Copy them again from the phone app.', 'device' => null, 'lastSeen' => null];
    if ($status < 200 || $status >= 300) return ['ok' => false, 'message' => 'The SMS gateway could not be reached (HTTP ' . $status . ').', 'device' => null, 'lastSeen' => null];
    $devices = json_decode((string) $body, true) ?: [];
    usort($devices, static fn($a, $b) => strcmp((string) ($b['lastSeen'] ?? ''), (string) ($a['lastSeen'] ?? '')));
    $device = $devices[0] ?? null;
    if (!$device) return ['ok' => false, 'message' => 'The login works, but no phone is connected. Open the app and start the service.', 'device' => null, 'lastSeen' => null];
    return ['ok' => true, 'message' => 'Connected.', 'device' => (string) ($device['name'] ?? 'Android phone'), 'lastSeen' => $device['lastSeen'] ?? null];
}

/** Amazon SNS fallback (kept for when SNS production access is available). */
function campus_sms_aws_send(string $phoneNumber, string $message): bool
{
    $accessKey = getenv('AWS_ACCESS_KEY_ID') ?: '';
    $secretKey = getenv('AWS_SECRET_ACCESS_KEY') ?: '';
    $sessionToken = getenv('AWS_SESSION_TOKEN') ?: '';
    $region = getenv('CAMPUSPRESENSE_AWS_REGION') ?: 'ap-southeast-1';
    if (!preg_match('/^[a-z0-9-]+$/', $region)) return false;

    $host = "sns.{$region}.amazonaws.com";
    $now = time();
    $amzDate = gmdate('Ymd\THis\Z', $now);
    $date = gmdate('Ymd', $now);
    $parameters = [
        'Action' => 'Publish',
        'Message' => $message,
        'MessageAttributes.entry.1.Name' => 'AWS.SNS.SMS.SMSType',
        'MessageAttributes.entry.1.Value.DataType' => 'String',
        'MessageAttributes.entry.1.Value.StringValue' => 'Transactional',
        'PhoneNumber' => $phoneNumber,
        'Version' => '2010-03-31',
    ];
    ksort($parameters, SORT_STRING);
    $body = http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    $headers = ['content-type' => 'application/x-www-form-urlencoded; charset=utf-8', 'host' => $host, 'x-amz-date' => $amzDate];
    if ($sessionToken !== '') $headers['x-amz-security-token'] = $sessionToken;
    ksort($headers, SORT_STRING);
    $canonicalHeaders = '';
    foreach ($headers as $name => $value) $canonicalHeaders .= $name . ':' . trim($value) . "\n";
    $signedHeaders = implode(';', array_keys($headers));
    $canonicalRequest = "POST\n/\n\n" . $canonicalHeaders . "\n" . $signedHeaders . "\n" . hash('sha256', $body);
    $scope = "{$date}/{$region}/sns/aws4_request";
    $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$scope}\n" . hash('sha256', $canonicalRequest);
    $signingKey = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 'sns', hash_hmac('sha256', $region, hash_hmac('sha256', $date, 'AWS4' . $secretKey, true), true), true), true);
    $headers['authorization'] = "AWS4-HMAC-SHA256 Credential={$accessKey}/{$scope}, SignedHeaders={$signedHeaders}, Signature=" . hash_hmac('sha256', $stringToSign, $signingKey);

    $curl = curl_init("https://{$host}/");
    $requestHeaders = [];
    foreach ($headers as $name => $value) $requestHeaders[] = $name . ': ' . $value;
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $requestHeaders, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20]);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    if ($response === false || $status < 200 || $status >= 300) {
        error_log('Campus SMS: AWS SNS request failed (HTTP ' . $status . ').');
        return false;
    }
    return true;
}
