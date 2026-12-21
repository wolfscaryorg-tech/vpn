<?php

declare(strict_types=1);

date_default_timezone_set('UTC');
ini_set('display_errors', '0');

$configPath = dirname(__DIR__) . '/vpnpro-config.php';
if (!is_file($configPath)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'The account service has not been configured.']);
    exit;
}

$config = require $configPath;

function respond(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function database(): PDO
{
    global $config;
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection; 
    }

    $settings = $config['database'] ?? [];
    foreach (['host', 'name', 'user', 'password'] as $key) {
        if (!isset($settings[$key]) || !is_string($settings[$key])) {
            respond(503, ['error' => 'Database settings are incomplete.']);
        }
    }

    try {
        $dsn = 'mysql:host=' . $settings['host'] . ';dbname=' . $settings['name'] . ';charset=utf8mb4';
        $connection = new PDO($dsn, $settings['user'], $settings['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $connection->exec("SET time_zone = '+00:00'");
    } catch (Throwable $error) {
        error_log('VPN Pro database connection failed: ' . $error->getMessage());
        respond(503, ['error' => 'The account database is unavailable. Check the hosting configuration.']);
    }
    return $connection;
}

function request_path(): string
{
    $path = $_GET['path'] ?? '';
    return is_string($path) ? $path : '';
}

function read_payload(): array
{
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length < 1 || $length > 8192) {
        respond(400, ['error' => 'Request body must be between 1 and 8192 bytes.']);
    }
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    try {
        $payload = json_decode($raw === false ? '' : $raw, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        respond(400, ['error' => 'Request body must be valid JSON.']);
    }
    if (!is_array($payload)) {
        respond(400, ['error' => 'Request body must be a JSON object.']);
    }
    return $payload;
}

function verify_origin(): void
{
    global $config;
    $origin = $config['app_origin'] ?? '';
    if (!is_string($origin) || !preg_match('~^https://[^/]+$~D', $origin)
        || !isset($_SERVER['HTTP_ORIGIN']) || !hash_equals($origin, $_SERVER['HTTP_ORIGIN'])) {
        respond(403, ['error' => 'Request origin is not allowed.']);
    }
}

function admin_ip_allowed(): bool
{
    global $config;
    $remoteAddress = $_SERVER['REMOTE_ADDR'] ?? '';
    $allowed = $config['admin_allowed_ips'] ?? [];
    if (!is_string($remoteAddress) || !is_array($allowed)) {
        return false;
    }
    foreach ($allowed as $address) {
        if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP)
            && hash_equals($address, $remoteAddress)) {
            return true;
        }
    }
    return false;
}

function require_admin_ip(): void
{
    if (!admin_ip_allowed()) {
        respond(403, ['error' => 'Admin access is restricted to the configured private IP address.']);
    }
}

function public_user(array $row): array
{
    return [
        'id' => (int)$row['id'],
        'name' => $row['name'],
        'email' => $row['email'],
        'membership' => $row['membership'],
        'role' => $row['role'],
        'createdAt' => $row['created_at'],
        'lastLoginAt' => $row['last_login_at'],
    ];
}

function current_user(): ?array
{
    $token = $_COOKIE['vpnpro_session'] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        return null;
    }

    $db = database();
    $tokenHash = hash('sha256', $token);
    $statement = $db->prepare(
        'SELECT users.*, account_sessions.token_hash
         FROM account_sessions JOIN users ON users.id = account_sessions.user_id
         WHERE account_sessions.token_hash = ? AND account_sessions.expires_at > UTC_TIMESTAMP()
           AND users.disabled = 0'
    );
    $statement->execute([$tokenHash]);
    $row = $statement->fetch();
    if (!$row) {
        $delete = $db->prepare('DELETE FROM account_sessions WHERE token_hash = ?');
        $delete->execute([$tokenHash]);
        return null;
    }
    $touch = $db->prepare('UPDATE account_sessions SET last_seen_at = UTC_TIMESTAMP() WHERE token_hash = ?');
    $touch->execute([$tokenHash]);
    return public_user($row);
}

function require_signed_in_admin(): array
{
    require_admin_ip();
    $user = current_user();
    if (!$user) {
        respond(401, ['error' => 'Sign in to continue.']);
    }
    if ($user['role'] !== 'admin') {
        respond(403, ['error' => 'Super-admin access is required.']);
    }
    return $user;
}

function require_signed_in_member(): array
{
    $user = current_user();
    if (!$user) {
        respond(401, ['error' => 'Sign in before starting a test checkout.']);
    }
    if ($user['role'] !== 'user') {
        respond(403, ['error' => 'Test checkout is available to member accounts only.']);
    }
    return $user;
}

function stripe_test_settings(): array
{
    global $config;
    $settings = $config['stripe'] ?? [];
    $secretKey = $settings['secret_key'] ?? '';
    $webhookSecret = $settings['webhook_secret'] ?? '';
    if (!is_string($secretKey) || !preg_match('/^sk_test_[A-Za-z0-9_]+$/D', $secretKey)
        || !is_string($webhookSecret) || !preg_match('/^whsec_[A-Za-z0-9_]+$/D', $webhookSecret)) {
        respond(503, ['error' => 'Sandbox checkout is not configured. Live Stripe keys are not accepted.']);
    }
    return ['secret_key' => $secretKey, 'webhook_secret' => $webhookSecret];
}

function stripe_api_request(string $method, string $endpoint, array $parameters, string $secretKey): array
{
    if (!function_exists('curl_init')) {
        respond(503, ['error' => 'The hosting server must enable PHP cURL for sandbox checkout.']);
    }

    $url = 'https://api.stripe.com/v1/' . ltrim($endpoint, '/');
    if ($method === 'GET') {
        $url .= '?' . http_build_query($parameters);
    }
    $handle = curl_init($url);
    if ($handle === false) {
        respond(503, ['error' => 'The sandbox checkout connection could not be initialized.']);
    }
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_USERPWD => $secretKey . ':',
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];
    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query($parameters);
        $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/x-www-form-urlencoded';
    }
    curl_setopt_array($handle, $options);
    $rawResponse = curl_exec($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    if ($rawResponse === false) {
        error_log('VPN Pro Stripe sandbox request failed: ' . curl_error($handle));
        curl_close($handle);
        respond(502, ['error' => 'Stripe sandbox could not be reached. Try again later.']);
    }
    curl_close($handle);

    try {
        $response = json_decode($rawResponse, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        error_log('VPN Pro Stripe sandbox returned invalid JSON.');
        respond(502, ['error' => 'Stripe sandbox returned an invalid response.']);
    }
    if ($status < 200 || $status >= 300 || !is_array($response)) {
        error_log('VPN Pro Stripe sandbox request returned HTTP ' . $status . '.');
        respond(502, ['error' => 'Stripe sandbox could not create the checkout. Check its test-price setup.']);
    }
    return $response;
}

function handle_checkout_session(array $payload): void
{
    global $config;
    $user = require_signed_in_member();
    $plan = $payload['plan'] ?? null;
    $interval = $payload['interval'] ?? null;
    $expectedPrices = [
        'individual' => [
            'monthly' => ['lookup_key' => 'vpnpro_individual_monthly', 'amount' => 298, 'interval' => 'month'],
            'annual' => ['lookup_key' => 'vpnpro_individual_annual', 'amount' => 3218, 'interval' => 'year'],
        ],
        'family' => [
            'monthly' => ['lookup_key' => 'vpnpro_family_monthly', 'amount' => 1499, 'interval' => 'month'],
            'annual' => ['lookup_key' => 'vpnpro_family_annual', 'amount' => 16189, 'interval' => 'year'],
        ],
        'business' => [
            'monthly' => ['lookup_key' => 'vpnpro_business_monthly', 'amount' => 3000, 'interval' => 'month'],
            'annual' => ['lookup_key' => 'vpnpro_business_annual', 'amount' => 32400, 'interval' => 'year'],
        ],
    ];
    if (!is_string($plan) || !is_string($interval)
        || !isset($expectedPrices[$plan][$interval])) {
        respond(400, ['error' => 'Choose a valid plan and billing interval.']);
    }

    $settings = stripe_test_settings();
    $priceSettings = $expectedPrices[$plan][$interval];
    $prices = stripe_api_request('GET', 'prices', [
        'lookup_keys[0]' => $priceSettings['lookup_key'],
        'active' => 'true',
        'limit' => 2,
    ], $settings['secret_key']);
    $priceList = $prices['data'] ?? null;
    $price = is_array($priceList) ? ($priceList[0] ?? null) : null;
    $recurring = is_array($price) ? ($price['recurring'] ?? null) : null;
    if (!is_array($priceList) || count($priceList) !== 1
        || !is_array($price)
        || ($price['active'] ?? false) !== true
        || ($price['currency'] ?? '') !== 'usd'
        || ($price['unit_amount'] ?? null) !== $priceSettings['amount']
        || !is_array($recurring)
        || ($recurring['interval'] ?? '') !== $priceSettings['interval']
        || ($recurring['interval_count'] ?? 1) !== 1
        || !is_string($price['id'] ?? null)) {
        respond(503, ['error' => 'The matching active USD recurring test price is missing or has the wrong amount.']);
    }

    $origin = $config['app_origin'] ?? '';
    if (!is_string($origin) || !preg_match('~^https://[^/]+$~D', $origin)) {
        respond(503, ['error' => 'The website HTTPS origin is not configured.']);
    }
    $metadata = [
        'vpnpro_user_id' => (string)$user['id'],
        'vpnpro_plan' => $plan,
        'vpnpro_interval' => $interval,
        'vpnpro_environment' => 'sandbox',
    ];
    $parameters = [
        'mode' => 'subscription',
        'line_items[0][price]' => $price['id'],
        'line_items[0][quantity]' => '1',
        'client_reference_id' => (string)$user['id'],
        'customer_email' => $user['email'],
        'success_url' => $origin . '/demo.html?checkout=returned',
        'cancel_url' => $origin . '/demo.html?checkout=cancelled',
    ];
    foreach ($metadata as $key => $value) {
        $parameters['metadata[' . $key . ']'] = $value;
        $parameters['subscription_data[metadata][' . $key . ']'] = $value;
    }
    $session = stripe_api_request('POST', 'checkout/sessions', $parameters, $settings['secret_key']);
    $checkoutUrl = $session['url'] ?? null;
    if (!is_string($checkoutUrl) || strpos($checkoutUrl, 'https://checkout.stripe.com/') !== 0) {
        error_log('VPN Pro Stripe sandbox returned a missing or unexpected Checkout URL.');
        respond(502, ['error' => 'Stripe sandbox did not return a valid hosted checkout link.']);
    }
    respond(200, ['url' => $checkoutUrl]);
}

function valid_stripe_signature(string $payload, string $signatureHeader, string $secret): bool
{
    if (strlen($signatureHeader) > 4096) {
        return false;
    }
    $timestamp = null;
    $signatures = [];
    foreach (explode(',', $signatureHeader) as $part) {
        $pieces = explode('=', trim($part), 2);
        if (count($pieces) !== 2) {
            continue;
        }
        if ($pieces[0] === 't' && ctype_digit($pieces[1])) {
            $timestamp = (int)$pieces[1];
        } elseif ($pieces[0] === 'v1' && preg_match('/^[a-f0-9]{64}$/iD', $pieces[1])) {
            $signatures[] = $pieces[1];
        }
    }
    if ($timestamp === null || abs(time() - $timestamp) > 300 || $signatures === []) {
        return false;
    }
    $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
    foreach ($signatures as $signature) {
        if (hash_equals($expected, $signature)) {
            return true;
        }
    }
    return false;
}

function handle_stripe_webhook(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        respond(405, ['error' => 'Method not allowed.']);
    }
    $settings = stripe_test_settings();
    $rawBody = file_get_contents('php://input', false, null, 0, 1048577);
    if (!is_string($rawBody) || $rawBody === '' || strlen($rawBody) > 1048576) {
        respond(413, ['error' => 'Webhook request body is missing or too large.']);
    }
    $signature = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
    if (!is_string($signature)
        || !valid_stripe_signature($rawBody, $signature, $settings['webhook_secret'])) {
        respond(400, ['error' => 'Stripe webhook signature is invalid or expired.']);
    }
    try {
        $event = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        respond(400, ['error' => 'Stripe webhook body is not valid JSON.']);
    }
    $eventId = is_array($event) ? ($event['id'] ?? null) : null;
    $eventType = is_array($event) ? ($event['type'] ?? null) : null;
    if (!is_string($eventId) || !preg_match('/^evt_[A-Za-z0-9]+$/D', $eventId)
        || !is_string($eventType) || strlen($eventType) > 100) {
        respond(400, ['error' => 'Stripe webhook event is malformed.']);
    }
    $statement = database()->prepare(
        'INSERT IGNORE INTO stripe_webhook_events (stripe_event_id, event_type, received_at)
         VALUES (?, ?, UTC_TIMESTAMP())'
    );
    $statement->execute([$eventId, $eventType]);
    respond(200, ['received' => true, 'duplicate' => $statement->rowCount() === 0]);
}

function issue_session(int $userId): void
{
    $db = database();
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $statement = $db->prepare(
        'INSERT INTO account_sessions (token_hash, user_id, created_at, last_seen_at, expires_at)
         VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 12 HOUR))'
    );
    $statement->execute([$hash, $userId]);
    $db->exec('DELETE FROM account_sessions WHERE expires_at <= UTC_TIMESTAMP()');
    setcookie('vpnpro_session', $token, [
        'expires' => time() + 43200,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

function setup_is_complete(PDO $db): bool
{
    $statement = $db->query("SELECT meta_value FROM app_meta WHERE meta_key = 'setup_complete'");
    return (string)$statement->fetchColumn() === '1';
}

function valid_account_fields($name, $email, $password, bool $isAdmin = false): ?string
{
    if (!is_string($name) || !is_string($email) || !is_string($password)) {
        return 'Enter your name, email, and password.';
    }
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    $email = strtolower(trim($email));
    if ($name === '' || strlen($name) > 80) {
        return 'Name must be between 1 and 80 characters.';
    }
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'Enter a valid email address.';
    }
    $minimum = $isAdmin ? 16 : 12;
    if (strlen($password) < $minimum || strlen($password) > 72) {
        return $isAdmin
            ? 'Admin password must be 16–72 characters.'
            : 'Password must be 12–72 characters.';
    }
    return null;
}

function handle_login(array $payload): void
{
    $email = is_string($payload['email'] ?? null) ? strtolower(trim($payload['email'])) : '';
    $password = is_string($payload['password'] ?? null) ? $payload['password'] : '';
    if ($email === '' || strlen($email) > 254 || strlen($password) > 72) {
        respond(400, ['error' => 'Enter your email and password.']);
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    if (!is_string($ip) || strlen($ip) > 45) {
        $ip = 'unknown';
    }
    $db = database();
    $db->beginTransaction();
    try {
        $upsert = $db->prepare(
            'INSERT INTO login_attempts (ip_address, email, attempt_count, window_started_at)
             VALUES (?, ?, 0, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE ip_address = VALUES(ip_address)'
        );
        $upsert->execute([$ip, $email]);
        $attempt = $db->prepare(
            'SELECT attempt_count, blocked_until FROM login_attempts
             WHERE ip_address = ? AND email = ? FOR UPDATE'
        );
        $attempt->execute([$ip, $email]);
        $row = $attempt->fetch();
        if ($row['blocked_until'] !== null && strtotime($row['blocked_until'] . ' UTC') > time()) {
            $db->rollBack();
            respond(429, ['error' => 'Too many sign-in attempts. Try again in 15 minutes.']);
        }
        if ($row['blocked_until'] !== null) {
            $reset = $db->prepare(
                'UPDATE login_attempts
                 SET attempt_count = 0, window_started_at = UTC_TIMESTAMP(), blocked_until = NULL
                 WHERE ip_address = ? AND email = ?'
            );
            $reset->execute([$ip, $email]);
            $row['attempt_count'] = 0;
        }

        $find = $db->prepare('SELECT * FROM users WHERE email = ? AND disabled = 0 LIMIT 1');
        $find->execute([$email]);
        $user = $find->fetch();
        $valid = $user && password_verify($password, $user['password_hash']);
        if (!$valid) {
            $count = (int)$row['attempt_count'] + 1;
            $failed = $db->prepare(
                'UPDATE login_attempts SET attempt_count = ?, window_started_at = UTC_TIMESTAMP(),
                 blocked_until = IF(? >= 8, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE), NULL)
                 WHERE ip_address = ? AND email = ?'
            );
            $failed->execute([$count, $count, $ip, $email]);
            $db->commit();
            respond(401, ['error' => 'Email or password is incorrect.']);
        }

        $clear = $db->prepare('DELETE FROM login_attempts WHERE ip_address = ? AND email = ?');
        $clear->execute([$ip, $email]);
        $update = $db->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = ?');
        $update->execute([$user['id']]);
        $db->commit();
        issue_session((int)$user['id']);
        $find->execute([$email]);
        respond(200, ['user' => public_user($find->fetch())]);
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('VPN Pro login request failed: ' . $error->getMessage());
        respond(500, ['error' => 'Sign-in could not be completed.']);
    }
}

function handle_signup(array $payload): void
{
    $error = valid_account_fields($payload['name'] ?? null, $payload['email'] ?? null, $payload['password'] ?? null);
    if ($error !== null) {
        respond(400, ['error' => $error]);
    }
    $db = database();
    if (!setup_is_complete($db)) {
        respond(503, ['error' => 'The account service is being set up. Try again later.']);
    }
    $name = trim(preg_replace('/\s+/u', ' ', $payload['name']));
    $email = strtolower(trim($payload['email']));
    try {
        $statement = $db->prepare(
            "INSERT INTO users (name, email, password_hash, role, created_at)
             VALUES (?, ?, ?, 'user', UTC_TIMESTAMP())"
        );
        $statement->execute([$name, $email, password_hash($payload['password'], PASSWORD_DEFAULT)]);
    } catch (PDOException $error) {
        if ($error->getCode() === '23000') {
            respond(409, ['error' => 'An account with that email already exists.']);
        }
        throw $error;
    }
    $userId = (int)$db->lastInsertId();
    issue_session($userId);
    $find = $db->prepare('SELECT * FROM users WHERE id = ?');
    $find->execute([$userId]);
    respond(201, ['user' => public_user($find->fetch())]);
}

function handle_admin_setup(array $payload): void
{
    global $config;
    require_admin_ip();
    $expectedKey = $config['setup_key'] ?? '';
    $providedKey = $payload['setupKey'] ?? '';
    if (!is_string($expectedKey) || strlen($expectedKey) < 32
        || strpos($expectedKey, 'REPLACE_') === 0
        || !is_string($providedKey) || !hash_equals($expectedKey, $providedKey)) {
        respond(403, ['error' => 'Setup key is incorrect or has not been configured.']);
    }
    $error = valid_account_fields($payload['name'] ?? null, $payload['email'] ?? null, $payload['password'] ?? null, true);
    if ($error !== null) {
        respond(400, ['error' => $error]);
    }
    $db = database();
    $db->beginTransaction();
    try {
        $state = $db->query("SELECT meta_value FROM app_meta WHERE meta_key = 'setup_complete' FOR UPDATE");
        if ((string)$state->fetchColumn() === '1') {
            $db->rollBack();
            respond(409, ['error' => 'Admin setup has already been completed.']);
        }
        $statement = $db->prepare(
            "INSERT INTO users (name, email, password_hash, role, created_at)
             VALUES (?, ?, ?, 'admin', UTC_TIMESTAMP())"
        );
        $statement->execute([
            trim(preg_replace('/\s+/u', ' ', $payload['name'])),
            strtolower(trim($payload['email'])),
            password_hash($payload['password'], PASSWORD_DEFAULT),
        ]);
        $userId = (int)$db->lastInsertId();
        $db->exec("UPDATE app_meta SET meta_value = '1' WHERE meta_key = 'setup_complete'");
        $db->commit();
    } catch (PDOException $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($error->getCode() === '23000') {
            respond(409, ['error' => 'That email address is already in use.']);
        }
        throw $error;
    }
    issue_session($userId);
    $find = $db->prepare('SELECT * FROM users WHERE id = ?');
    $find->execute([$userId]);
    respond(201, ['user' => public_user($find->fetch())]);
}

function handle_admin_users(): void
{
    require_signed_in_admin();
    $db = database();
    $statement = $db->query(
        'SELECT users.*,
            (SELECT COUNT(*) FROM account_sessions
             WHERE account_sessions.user_id = users.id
               AND account_sessions.expires_at > UTC_TIMESTAMP()) AS active_sessions
         FROM users
         ORDER BY COALESCE(last_login_at, created_at) DESC, id DESC
         LIMIT 500'
    );
    $users = [];
    foreach ($statement->fetchAll() as $row) {
        $users[] = array_merge(public_user($row), [
            'activeSessions' => (int)$row['active_sessions'],
            'disabled' => (bool)$row['disabled'],
        ]);
    }
    respond(200, ['users' => $users]);
}

function handle_membership_audit(): void
{
    require_signed_in_admin();
    $statement = database()->query(
        'SELECT audit.old_membership, audit.new_membership, audit.changed_at,
                actor.email AS actor_email, target.email AS target_email
         FROM membership_audit AS audit
         JOIN users AS actor ON actor.id = audit.actor_user_id
         JOIN users AS target ON target.id = audit.target_user_id
         ORDER BY audit.id DESC LIMIT 100'
    );
    $changes = [];
    foreach ($statement->fetchAll() as $row) {
        $changes[] = [
            'actorEmail' => $row['actor_email'],
            'targetEmail' => $row['target_email'],
            'oldMembership' => $row['old_membership'],
            'newMembership' => $row['new_membership'],
            'changedAt' => $row['changed_at'],
        ];
    }
    respond(200, ['changes' => $changes]);
}

function handle_membership_change(array $payload, string $path): void
{
    $admin = require_signed_in_admin();
    if (!preg_match('~^/api/admin/users/([0-9]+)/membership$~D', $path, $matches)) {
        respond(404, ['error' => 'Not found.']);
    }
    $membership = $payload['membership'] ?? null;
    if (($payload['confirmed'] ?? null) !== true) {
        respond(400, ['error' => 'Confirm the membership change before applying it.']);
    }
    if (!is_string($membership) || !in_array($membership, ['free', 'premium'], true)) {
        respond(400, ['error' => 'Membership must be free or premium.']);
    }

    $db = database();
    $db->beginTransaction();
    try {
        $find = $db->prepare('SELECT * FROM users WHERE id = ? AND disabled = 0 FOR UPDATE');
        $find->execute([(int)$matches[1]]);
        $target = $find->fetch();
        if (!$target) {
            $db->rollBack();
            respond(404, ['error' => 'That account does not exist or is disabled.']);
        }
        $old = $target['membership'];
        if ($old !== $membership) {
            $update = $db->prepare('UPDATE users SET membership = ? WHERE id = ?');
            $update->execute([$membership, $target['id']]);
            $audit = $db->prepare(
                'INSERT INTO membership_audit
                 (actor_user_id, target_user_id, old_membership, new_membership, changed_at)
                 VALUES (?, ?, ?, ?, UTC_TIMESTAMP())'
            );
            $audit->execute([$admin['id'], $target['id'], $old, $membership]);
        }
        $db->commit();
        $find->execute([(int)$matches[1]]);
        respond(200, ['user' => public_user($find->fetch())]);
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function handle_request(): void
{
    $path = request_path();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($path === '/api/webhooks/stripe') {
        handle_stripe_webhook();
    }

    if ($method === 'POST') {
        verify_origin();
        $payload = read_payload();
        if ($path === '/api/checkout/session') {
            handle_checkout_session($payload);
        }
        if ($path === '/api/auth/signup') {
            handle_signup($payload);
        }
        if ($path === '/api/auth/login') {
            handle_login($payload);
        }
        if ($path === '/api/auth/logout') {
            $token = $_COOKIE['vpnpro_session'] ?? '';
            if (is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)) {
                $statement = database()->prepare('DELETE FROM account_sessions WHERE token_hash = ?');
                $statement->execute([hash('sha256', $token)]);
            }
            setcookie('vpnpro_session', '', [
                'expires' => time() - 3600,
                'path' => '/',
                'secure' => true,
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
            respond(200, ['message' => 'Signed out.']);
        }
        if ($path === '/api/setup-admin') {
            handle_admin_setup($payload);
        }
        if (preg_match('~^/api/admin/users/[0-9]+/membership$~D', $path)) {
            handle_membership_change($payload, $path);
        }
        respond(404, ['error' => 'Not found.']);
    }

    if ($method !== 'GET') {
        header('Allow: GET, POST');
        respond(405, ['error' => 'Method not allowed.']);
    }
    if ($path === '/api/auth/config') {
        respond(200, ['googleEnabled' => false, 'googleClientId' => null]);
    }
    if ($path === '/api/auth/me') {
        respond(200, ['user' => current_user()]);
    }
    if ($path === '/api/admin/users') {
        handle_admin_users();
    }
    if ($path === '/api/admin/membership-audit') {
        handle_membership_audit();
    }
    if ($path === '/api/setup-status') {
        respond(200, ['setupComplete' => setup_is_complete(database())]);
    }
    respond(404, ['error' => 'Not found.']);
}

try {
    handle_request();
} catch (Throwable $error) {
    error_log('VPN Pro account request failed: ' . $error->getMessage());
    respond(500, ['error' => 'The account request could not be completed.']);
}
