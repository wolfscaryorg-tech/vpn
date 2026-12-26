<?php

declare(strict_types=1);

date_default_timezone_set('UTC');
ini_set('display_errors', '0');

$configPath = dirname(__DIR__) . '/zalovpn-config.php';
if (!is_file($configPath)) {
    $configPath = dirname(__DIR__) . '/vpnpro-config.php'; // legacy name
}
$config = is_file($configPath) ? require $configPath : [];
if (!is_array($config)) { $config = []; }
// Environment variables override the config file. Secrets live ONLY in env/config
// outside the web root and are never committed to Git.
$envMap = [
    'STRIPE_PUBLISHABLE_KEY' => ['stripe', 'publishable_key'],
    'STRIPE_SECRET_KEY' => ['stripe', 'secret_key'],
    'STRIPE_WEBHOOK_SECRET' => ['stripe', 'webhook_secret'],
    'GOOGLE_CLIENT_ID' => ['google', 'client_id'],
    'GOOGLE_CLIENT_SECRET' => ['google', 'client_secret'],
    'FACEBOOK_APP_ID' => ['facebook', 'app_id'],
    'FACEBOOK_APP_SECRET' => ['facebook', 'app_secret'],
    'FACEBOOK_REDIRECT_URI' => ['facebook', 'redirect_uri'],
    'GOOGLE_REDIRECT_URI' => ['google', 'redirect_uri'],
    'APP_ORIGIN' => ['app_origin', null],
    'MAIL_FROM' => ['mail', 'from'],
    'WG_AGENT_TOKEN' => ['wireguard', 'agent_token'],
];
foreach ($envMap as $envName => $target) {
    $value = getenv($envName);
    if (is_string($value) && $value !== '') {
        if ($target[1] === null) { $config[$target[0]] = $value; }
        else { $config[$target[0]][$target[1]] = $value; }
    }
}
if (empty($config['database'])) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'The account service has not been configured.']);
    exit;
}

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
        error_log('Zalo VPN database connection failed: ' . $error->getMessage());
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
        'plan' => $row['plan'] ?? null,
        'planInterval' => $row['plan_interval'] ?? null,
        'subscriptionStatus' => $row['subscription_status'] ?? null,
        'currentPeriodEnd' => $row['current_period_end'] ?? null,
        'cancelAtPeriodEnd' => !empty($row['cancel_at_period_end']),
        'canceledAt' => $row['canceled_at'] ?? null,
        'points' => isset($row['points_balance']) ? (int)$row['points_balance'] : 0,
    ];
}

function current_user(): ?array
{
    $token = ($_COOKIE['zalovpn_session'] ?? $_COOKIE['vpnpro_session'] ?? '') ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        return null;
    }

    $db = database();
    ensure_billing_schema($db);
    $tokenHash = hash('sha256', $token);
    $statement = $db->prepare(
        'SELECT users.*, account_sessions.token_hash, COALESCE((SELECT SUM(remaining_points) FROM points_lots WHERE user_id = users.id AND remaining_points > 0 AND expires_at > UTC_TIMESTAMP()),0) AS points_balance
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
    $publishableKey = $settings['publishable_key'] ?? '';
    if (!is_string($secretKey) || !preg_match('/^sk_test_[A-Za-z0-9_]+$/D', $secretKey)
        || !is_string($webhookSecret) || !preg_match('/^whsec_[A-Za-z0-9_]+$/D', $webhookSecret)) {
        respond(503, ['error' => 'Sandbox checkout is not configured. Live Stripe keys are not accepted.']);
    }
    return ['secret_key' => $secretKey, 'webhook_secret' => $webhookSecret, 'publishable_key' => is_string($publishableKey) ? $publishableKey : ''];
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
        error_log('Zalo VPN Stripe sandbox request failed: ' . curl_error($handle));
        curl_close($handle);
        respond(502, ['error' => 'Stripe sandbox could not be reached. Try again later.']);
    }
    curl_close($handle);

    try {
        $response = json_decode($rawResponse, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        error_log('Zalo VPN Stripe sandbox returned invalid JSON.');
        respond(502, ['error' => 'Stripe sandbox returned an invalid response.']);
    }
    if ($status < 200 || $status >= 300 || !is_array($response)) {
        error_log('Zalo VPN Stripe sandbox request returned HTTP ' . $status . '.');
        respond(502, ['error' => 'Stripe sandbox could not complete the request. Check its test-mode setup.']);
    }
    return $response;
}

function plan_catalog(): array
{
    global $config;
    // Stripe TEST-mode price IDs (renamed Zalo VPN test account). Override in
    // config['stripe']['prices'] after live onboarding recreates live prices.
    $defaults = [
        'singular' => ['seats' => 1,  'monthly' => ['price_id' => 'price_1UmzFdJCXyGBVCJtgr9xJGAF', 'amount' => 499,  'interval' => 'month'],
                                       'annual'  => ['price_id' => 'price_1UmzFkJCXyGBVCJtNUIy6nut', 'amount' => 3588, 'interval' => 'year']],
        'family'   => ['seats' => 6,  'monthly' => ['price_id' => 'price_1UmzFyJCXyGBVCJtrMIuU4n0', 'amount' => 999,  'interval' => 'month'],
                                       'annual'  => ['price_id' => 'price_1UmzG6JCXyGBVCJt4XBkrGjS', 'amount' => 7188, 'interval' => 'year']],
        'business' => ['seats' => 20, 'monthly' => ['price_id' => 'price_1UmzGJJCXyGBVCJt4vGKlLTu', 'amount' => 2499, 'interval' => 'month'],
                                       'annual'  => ['price_id' => 'price_1UmzGQJCXyGBVCJtPVHKUKMX', 'amount' => 17988,'interval' => 'year']],
    ];
    $override = $config['stripe']['prices'] ?? null;
    if (is_array($override)) {
        foreach ($override as $plan => $intervals) {
            if (!isset($defaults[$plan]) || !is_array($intervals)) { continue; }
            foreach ($intervals as $interval => $priceId) {
                if (isset($defaults[$plan][$interval]) && is_string($priceId) && $priceId !== '') {
                    $defaults[$plan][$interval]['price_id'] = $priceId;
                }
            }
        }
    }
    return $defaults;
}

function handle_checkout_session(array $payload): void
{
    global $config;
    $user = require_signed_in_member();
    $plan = $payload['plan'] ?? null;
    $interval = $payload['interval'] ?? null;
    $catalog = plan_catalog();
    if (!is_string($plan) || !is_string($interval) || !isset($catalog[$plan][$interval])) {
        respond(400, ['error' => 'Choose a valid plan and billing interval.']);
    }
    $settings = stripe_test_settings();
    if (!preg_match('/^pk_test_[A-Za-z0-9_]+$/D', $settings['publishable_key'])) {
        respond(503, ['error' => 'Stripe test publishable key is not configured (STRIPE_PUBLISHABLE_KEY).']);
    }
    $origin = $config['app_origin'] ?? '';
    if (!is_string($origin) || !preg_match('~^https://[^/]+$~D', $origin)) {
        respond(503, ['error' => 'The website HTTPS origin is not configured.']);
    }
    ensure_billing_schema(database());
    // Reuse the user's Stripe customer so renewals/points map to one customer.
    $db = database();
    $find = $db->prepare('SELECT stripe_customer_id FROM users WHERE id = ?');
    $find->execute([$user['id']]);
    $customerId = $find->fetchColumn();
    if (!is_string($customerId) || $customerId === '') {
        $customer = stripe_api_request('POST', 'customers', [
            'email' => $user['email'],
            'name' => $user['name'],
            'metadata[zalovpn_user_id]' => (string)$user['id'],
        ], $settings['secret_key']);
        $customerId = is_string($customer['id'] ?? null) ? $customer['id'] : '';
        if ($customerId === '') {
            respond(502, ['error' => 'Stripe could not create the customer.']);
        }
        $save = $db->prepare('UPDATE users SET stripe_customer_id = ? WHERE id = ?');
        $save->execute([$customerId, $user['id']]);
    }
    $metadata = [
        'zalovpn_user_id' => (string)$user['id'],
        'zalovpn_plan' => $plan,
        'zalovpn_interval' => $interval,
        'zalovpn_environment' => 'test',
    ];
    // Embedded Checkout: card is entered on zalovpn.com (Stripe-hosted iframe),
    // never redirected to checkout.stripe.com and never touches our server.
    $parameters = [
        'ui_mode' => 'embedded',
        'mode' => 'subscription',
        'line_items[0][price]' => $catalog[$plan][$interval]['price_id'],
        'line_items[0][quantity]' => '1',
        'client_reference_id' => (string)$user['id'],
        'customer' => $customerId,
        'return_url' => $origin . '/account.html?checkout=returned&session_id={CHECKOUT_SESSION_ID}',
    ];
    foreach ($metadata as $key => $value) {
        $parameters['metadata[' . $key . ']'] = $value;
        $parameters['subscription_data[metadata][' . $key . ']'] = $value;
    }
    $session = stripe_api_request('POST', 'checkout/sessions', $parameters, $settings['secret_key']);
    $clientSecret = $session['client_secret'] ?? null;
    if (!is_string($clientSecret) || $clientSecret === '') {
        respond(502, ['error' => 'Stripe did not return an embedded checkout session.']);
    }
    respond(200, ['clientSecret' => $clientSecret, 'publishableKey' => $settings['publishable_key']]);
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

function ensure_billing_schema(PDO $db): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    $columns = [
        'stripe_customer_id' => "VARCHAR(64) NULL",
        'google_sub' => "VARCHAR(64) NULL",
        'facebook_id' => "VARCHAR(64) NULL",
        'plan' => "VARCHAR(32) NULL",
        'plan_interval' => "VARCHAR(16) NULL",
        'subscription_status' => "VARCHAR(32) NULL",
        'stripe_subscription_id' => "VARCHAR(64) NULL",
        'current_period_end' => "DATETIME NULL",
        'cancel_at_period_end' => "TINYINT(1) NOT NULL DEFAULT 0",
        'canceled_at' => "DATETIME NULL",
    ];
    $existing = [];
    foreach ($db->query("SHOW COLUMNS FROM users")->fetchAll() as $row) {
        $existing[$row['Field']] = true;
    }
    foreach ($columns as $name => $definition) {
        if (!isset($existing[$name])) {
            $db->exec("ALTER TABLE users ADD COLUMN $name $definition");
        }
    }
    $db->exec("CREATE TABLE IF NOT EXISTS stripe_webhook_events (
        stripe_event_id VARCHAR(64) NOT NULL PRIMARY KEY,
        event_type VARCHAR(100) NOT NULL,
        received_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sent_emails (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NULL,
        source_key VARCHAR(128) NOT NULL,
        recipient VARCHAR(254) NOT NULL,
        subject VARCHAR(255) NOT NULL,
        status ENUM('pending','sent') NOT NULL DEFAULT 'pending',
        created_at DATETIME NOT NULL,
        sent_at DATETIME NULL,
        UNIQUE KEY sent_emails_source (source_key),
        KEY sent_emails_user (user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS points_lots (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        source_key VARCHAR(128) NOT NULL,
        original_points INT NOT NULL,
        remaining_points INT NOT NULL,
        expires_at DATETIME NOT NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY points_lots_source (source_key),
        KEY points_lots_user (user_id, expires_at),
        CONSTRAINT points_lots_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS points_ledger (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        delta_points INT NOT NULL,
        reason VARCHAR(64) NOT NULL,
        source_key VARCHAR(128) NOT NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY points_ledger_source (source_key),
        KEY points_ledger_user (user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS points_reservations (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        stripe_invoice_id VARCHAR(64) NOT NULL,
        points INT NOT NULL,
        coupon_id VARCHAR(64) NULL,
        status ENUM('reserved','spent','released') NOT NULL DEFAULT 'reserved',
        allocations JSON NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY points_reservations_invoice (stripe_invoice_id),
        KEY points_reservations_user (user_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function points_balance(PDO $db, int $userId): int
{
    $stmt = $db->prepare('SELECT COALESCE(SUM(remaining_points),0) FROM points_lots WHERE user_id = ? AND remaining_points > 0 AND expires_at > UTC_TIMESTAMP()');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function user_id_for_customer(PDO $db, $customerId, $metadata): ?int
{
    if (is_array($metadata) && isset($metadata['zalovpn_user_id']) && ctype_digit((string)$metadata['zalovpn_user_id'])) {
        return (int)$metadata['zalovpn_user_id'];
    }
    if (is_string($customerId) && $customerId !== '') {
        $stmt = $db->prepare('SELECT id FROM users WHERE stripe_customer_id = ? LIMIT 1');
        $stmt->execute([$customerId]);
        $id = $stmt->fetchColumn();
        if ($id !== false) { return (int)$id; }
    }
    return null;
}

function earn_points(PDO $db, int $userId, int $amountPaidCents, string $sourceKey): void
{
    // 10 points per $1 paid; 100 points = $1 off. $4.99 -> 50, $35.88 -> 359.
    $points = intdiv($amountPaidCents + 5, 10);
    if ($points <= 0) { return; }
    $db->beginTransaction();
    try {
        $lot = $db->prepare('INSERT IGNORE INTO points_lots (user_id, source_key, original_points, remaining_points, expires_at, created_at) VALUES (?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 12 MONTH), UTC_TIMESTAMP())');
        $lot->execute([$userId, $sourceKey, $points, $points]);
        if ($lot->rowCount() > 0) {
            $ledger = $db->prepare('INSERT IGNORE INTO points_ledger (user_id, delta_points, reason, source_key, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())');
            $ledger->execute([$userId, $points, 'earn', $sourceKey]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

function mail_from_address(): string
{
    global $config;
    $from = $config['mail']['from'] ?? null;
    if (is_string($from)) {
        $from = trim(str_replace(["\r", "\n"], '', $from));
        if (filter_var($from, FILTER_VALIDATE_EMAIL)) { return $from; }
    }
    return 'support@zalovpn.com';
}

function plan_display_name(?string $plan): string
{
    return [
        'singular' => 'Singular',
        'family' => 'Family Pack',
        'business' => 'Business Pack',
    ][$plan] ?? 'Zalo VPN plan';
}

// Branded purchase thank-you email (HTML + plain text). Returns
// ['subject' => ..., 'html' => ..., 'text' => ...]. Pure builder so the
// design can be previewed/tested without sending anything.
function build_thank_you_email(array $details): array
{
    $name = trim((string)($details['name'] ?? ''));
    $planName = (string)($details['plan_name'] ?? 'Zalo VPN plan');
    $interval = (string)($details['interval'] ?? '');
    $amountPaid = (string)($details['amount_paid'] ?? '');
    $renewalDate = (string)($details['renewal_date'] ?? '');
    $points = (int)($details['points_earned'] ?? 0);
    $isRenewal = !empty($details['is_renewal']);
    $origin = rtrim((string)($details['origin'] ?? 'https://zalovpn.com'), '/');
    if (!preg_match('~^https://[^/]+$~D', $origin)) { $origin = 'https://zalovpn.com'; }
    $support = (string)($details['support_email'] ?? 'support@zalovpn.com');
    $logoUrl = $origin . '/logo.png';
    $accountUrl = $origin . '/account.html';
    $socials = [
        'Instagram' => 'https://instagram.com/zalovpn',
        'X' => 'https://x.com/zalovpn',
        'Facebook' => 'https://facebook.com/profile.php?id=61597507685344',
        'YouTube' => 'https://youtube.com/@zalovpn',
    ];

    $headline = $isRenewal ? 'Thank you for renewing Zalo VPN' : 'Thank you for purchasing Zalo VPN';
    $subject = $isRenewal
        ? 'Thank you for renewing your ' . $planName . ' plan — Zalo VPN'
        : 'Thank you for purchasing the ' . $planName . ' plan — Zalo VPN';
    $greeting = $name !== '' ? 'Hi ' . $name . ',' : 'Hi there,';
    $intervalLabel = $interval === 'annual' ? 'Yearly' : ($interval === 'monthly' ? 'Monthly' : '');

    $rows = [['Plan', $planName . ($intervalLabel !== '' ? ' (' . $intervalLabel . ')' : '')]];
    if ($amountPaid !== '') { $rows[] = ['Amount paid', $amountPaid]; }
    if ($renewalDate !== '') { $rows[] = ['Renews on', $renewalDate]; }
    if ($points > 0) { $rows[] = ['Points earned', number_format($points) . ' points (100 points = $1 off your renewal)']; }

    $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $rowsHtml = '';
    foreach ($rows as [$label, $value]) {
        $rowsHtml .= '<tr><td style="padding:10px 14px;color:#a4a6ad;font-size:13px;border-bottom:1px solid #292a30;">' . $esc($label)
            . '</td><td style="padding:10px 14px;color:#f5f5f6;font-size:14px;font-weight:700;text-align:right;border-bottom:1px solid #292a30;">' . $esc($value) . '</td></tr>';
    }
    $socialHtml = '';
    foreach ($socials as $label => $url) {
        $socialHtml .= '<a href="' . $esc($url) . '" style="display:inline-block;margin:4px;padding:9px 16px;border:1px solid #3a3b42;border-radius:999px;color:#ffb25c;font-size:13px;font-weight:700;text-decoration:none;">' . $esc($label) . '</a>';
    }

    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $esc($subject) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#0b0c0f;font-family:Inter,-apple-system,\'Segoe UI\',Roboto,Arial,sans-serif;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#0b0c0f;padding:32px 16px;"><tr><td align="center">'
        . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#141519;border:1px solid #292a30;border-radius:20px;overflow:hidden;">'
        . '<tr><td style="padding:28px 32px 8px;text-align:center;">'
        . '<img src="' . $esc($logoUrl) . '" alt="Zalo VPN" width="72" height="72" style="display:block;margin:0 auto 10px;border:0;">'
        . '<div style="color:#f5f5f6;font-size:22px;font-weight:800;letter-spacing:-0.5px;">Zalo VPN</div>'
        . '<div style="color:#ffb25c;font-size:11px;font-weight:800;letter-spacing:2px;text-transform:uppercase;margin-top:4px;">Fast &middot; Private &middot; Automatic</div>'
        . '</td></tr>'
        . '<tr><td style="padding:16px 32px 0;text-align:center;">'
        . '<h1 style="margin:0;color:#f5f5f6;font-size:26px;line-height:1.25;">' . $esc($headline) . '</h1>'
        . '<p style="margin:12px 0 0;color:#a4a6ad;font-size:15px;line-height:1.6;">' . $esc($greeting) . ' your <strong style="color:#ffb25c;">' . $esc($planName) . '</strong> plan is active. '
        . 'Zalo VPN automatically connects you to the best available server near you.</p>'
        . '</td></tr>'
        . '<tr><td style="padding:22px 32px 0;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#101114;border:1px solid #292a30;border-radius:14px;">' . $rowsHtml . '</table>'
        . '</td></tr>'
        . '<tr><td style="padding:24px 32px 0;text-align:center;">'
        . '<a href="' . $esc($accountUrl) . '" style="display:inline-block;padding:13px 28px;background:#ff922b;color:#241306;font-size:15px;font-weight:800;border-radius:999px;text-decoration:none;">Open my account</a>'
        . '<p style="margin:14px 0 0;color:#a4a6ad;font-size:13px;line-height:1.6;">Questions? Email us at <a href="mailto:' . $esc($support) . '" style="color:#ffb25c;">' . $esc($support) . '</a></p>'
        . '</td></tr>'
        . '<tr><td style="padding:24px 32px 30px;text-align:center;border-top:1px solid #292a30;margin-top:24px;">'
        . '<p style="margin:0 0 8px;color:#f5f5f6;font-size:13px;font-weight:800;">Follow Zalo VPN</p>'
        . $socialHtml
        . '<p style="margin:16px 0 0;color:#6f7178;font-size:11px;line-height:1.6;">You are receiving this because you purchased a Zalo VPN plan.<br>&copy; Zalo VPN</p>'
        . '</td></tr>'
        . '</table></td></tr></table></body></html>';

    $textLines = [
        'ZALO VPN',
        $headline,
        '',
        $greeting . ' your ' . $planName . ' plan is active.',
        'Zalo VPN automatically connects you to the best available server near you.',
        '',
    ];
    foreach ($rows as [$label, $value]) { $textLines[] = $label . ': ' . $value; }
    $textLines[] = '';
    $textLines[] = 'Open my account: ' . $accountUrl;
    $textLines[] = 'Questions? Email us at ' . $support;
    $textLines[] = '';
    $textLines[] = 'Follow Zalo VPN:';
    foreach ($socials as $label => $url) { $textLines[] = '- ' . $label . ': ' . $url; }
    $textLines[] = '';
    $textLines[] = 'You are receiving this because you purchased a Zalo VPN plan.';
    $text = implode("\n", $textLines) . "\n";

    return ['subject' => $subject, 'html' => $html, 'text' => $text];
}

// Send the thank-you email for a paid invoice, exactly once per invoice.
// The sent_emails row is claimed BEFORE sending, so Stripe webhook retries
// (or a duplicate invoice.paid event) never double-send. If mail() fails the
// claim is released and an exception is thrown so Stripe retries the webhook.
function send_purchase_thank_you_email(PDO $db, ?int $userId, array $invoice, $metadata): void
{
    global $config;
    $invoiceId = $invoice['id'] ?? null;
    if (!is_string($invoiceId) || $invoiceId === '') { return; }

    $recipient = null;
    $name = '';
    if ($userId !== null) {
        $stmt = $db->prepare('SELECT name, email FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if ($row) { $name = (string)$row['name']; $recipient = (string)$row['email']; }
    }
    if (($recipient === null || $recipient === '') && is_string($invoice['customer_email'] ?? null)) {
        $recipient = $invoice['customer_email'];
    }
    if (!is_string($recipient) || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        error_log('Zalo VPN thank-you email skipped: no valid recipient for invoice ' . $invoiceId);
        return;
    }

    $plan = is_array($metadata) ? ($metadata['zalovpn_plan'] ?? null) : null;
    $interval = is_array($metadata) ? ($metadata['zalovpn_interval'] ?? null) : null;
    $amountPaidCents = is_int($invoice['amount_paid'] ?? null) ? $invoice['amount_paid'] : 0;
    $currency = strtoupper(is_string($invoice['currency'] ?? null) ? $invoice['currency'] : 'usd');
    $periodEnd = $invoice['lines']['data'][0]['period']['end'] ?? null;
    $email = build_thank_you_email([
        'name' => $name,
        'plan_name' => plan_display_name(is_string($plan) ? $plan : null),
        'interval' => is_string($interval) ? $interval : '',
        'amount_paid' => $amountPaidCents > 0 ? '$' . number_format($amountPaidCents / 100, 2) . ' ' . $currency : '',
        'renewal_date' => is_int($periodEnd) ? gmdate('F j, Y', $periodEnd) : '',
        'points_earned' => $amountPaidCents > 0 ? intdiv($amountPaidCents + 5, 10) : 0,
        'is_renewal' => ($invoice['billing_reason'] ?? '') === 'subscription_cycle',
        'origin' => is_string($config['app_origin'] ?? null) ? $config['app_origin'] : 'https://zalovpn.com',
        'support_email' => mail_from_address(),
    ]);

    $sourceKey = 'thankyou:invoice:' . $invoiceId;
    $claim = $db->prepare('INSERT IGNORE INTO sent_emails (user_id, source_key, recipient, subject, status, created_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())');
    $claim->execute([$userId, $sourceKey, $recipient, $email['subject'], 'pending']);
    if ($claim->rowCount() === 0) { return; } // already sent/claimed for this invoice

    $from = mail_from_address();
    $boundary = 'zalovpn_' . bin2hex(random_bytes(16));
    $headers = [
        'From: Zalo VPN <' . $from . '>',
        'Reply-To: ' . $from,
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        'X-Mailer: Zalo VPN',
    ];
    $body = '--' . $boundary . "\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($email['text']))
        . '--' . $boundary . "\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($email['html']))
        . '--' . $boundary . "--\r\n";
    $subjectHeader = '=?UTF-8?B?' . base64_encode($email['subject']) . '?=';

    if (!mail($recipient, $subjectHeader, $body, implode("\r\n", $headers))) {
        $del = $db->prepare('DELETE FROM sent_emails WHERE source_key = ? AND status = ?');
        $del->execute([$sourceKey, 'pending']);
        throw new RuntimeException('Thank-you email could not be sent for invoice ' . $invoiceId);
    }
    $upd = $db->prepare("UPDATE sent_emails SET status = 'sent', sent_at = UTC_TIMESTAMP() WHERE source_key = ?");
    $upd->execute([$sourceKey]);
}

function reserve_points_for_invoice(PDO $db, array $invoice, array $settings): void
{
    $invoiceId = $invoice['id'] ?? null;
    $amountDue = $invoice['amount_due'] ?? null;
    if (!is_string($invoiceId) || !is_int($amountDue) || $amountDue <= 0) { return; }
    if (($invoice['billing_reason'] ?? '') !== 'subscription_cycle') { return; } // renewals only
    if (($invoice['status'] ?? '') !== 'draft') { return; }
    $userId = user_id_for_customer($db, $invoice['customer'] ?? null, $invoice['subscription_details']['metadata'] ?? ($invoice['metadata'] ?? null));
    if ($userId === null) { return; }
    $check = $db->prepare('SELECT id FROM points_reservations WHERE stripe_invoice_id = ?');
    $check->execute([$invoiceId]);
    if ($check->fetch()) { return; } // idempotent
    $balance = points_balance($db, $userId);
    $use = min($balance, $amountDue); // 1 point = 1 cent
    if ($use <= 0) { return; }
    // Reserve oldest lots first.
    $db->beginTransaction();
    try {
        $lots = $db->prepare('SELECT id, remaining_points FROM points_lots WHERE user_id = ? AND remaining_points > 0 AND expires_at > UTC_TIMESTAMP() ORDER BY expires_at ASC, id ASC FOR UPDATE');
        $lots->execute([$userId]);
        $allocations = [];
        $left = $use;
        foreach ($lots->fetchAll() as $lot) {
            if ($left <= 0) { break; }
            $take = min($left, (int)$lot['remaining_points']);
            $upd = $db->prepare('UPDATE points_lots SET remaining_points = remaining_points - ? WHERE id = ?');
            $upd->execute([$take, $lot['id']]);
            $allocations[] = ['lot_id' => (int)$lot['id'], 'points' => $take];
            $left -= $take;
        }
        $use -= $left;
        if ($use <= 0) { $db->rollBack(); return; }
        $res = $db->prepare('INSERT INTO points_reservations (user_id, stripe_invoice_id, points, status, allocations, created_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())');
        $res->execute([$userId, $invoiceId, $use, 'reserved', json_encode($allocations)]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
    // Attach a one-time coupon so Stripe charges only the remainder.
    $coupon = stripe_api_request('POST', 'coupons', [
        'amount_off' => (string)$use,
        'currency' => 'usd',
        'duration' => 'once',
        'max_redemptions' => '1',
        'name' => 'Zalo VPN points',
        'metadata[zalovpn_invoice_id]' => $invoiceId,
    ], $settings['secret_key']);
    $couponId = is_string($coupon['id'] ?? null) ? $coupon['id'] : null;
    if ($couponId !== null) {
        stripe_api_request('POST', 'invoices/' . $invoiceId, [
            'discounts[0][coupon]' => $couponId,
        ], $settings['secret_key']);
        $upd = $db->prepare('UPDATE points_reservations SET coupon_id = ? WHERE stripe_invoice_id = ?');
        $upd->execute([$couponId, $invoiceId]);
    }
}

function finalize_or_release_reservation(PDO $db, string $invoiceId, bool $spent): void
{
    $stmt = $db->prepare('SELECT * FROM points_reservations WHERE stripe_invoice_id = ? AND status = ? FOR UPDATE');
    $db->beginTransaction();
    try {
        $stmt->execute([$invoiceId, 'reserved']);
        $res = $stmt->fetch();
        if (!$res) { $db->commit(); return; }
        if ($spent) {
            $ledger = $db->prepare('INSERT IGNORE INTO points_ledger (user_id, delta_points, reason, source_key, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())');
            $ledger->execute([(int)$res['user_id'], -(int)$res['points'], 'redeem', 'redeem:' . $invoiceId]);
            $upd = $db->prepare("UPDATE points_reservations SET status = 'spent' WHERE id = ?");
            $upd->execute([$res['id']]);
        } else {
            foreach ((array)json_decode((string)$res['allocations'], true) as $alloc) {
                $back = $db->prepare('UPDATE points_lots SET remaining_points = remaining_points + ? WHERE id = ?');
                $back->execute([(int)$alloc['points'], (int)$alloc['lot_id']]);
            }
            $upd = $db->prepare("UPDATE points_reservations SET status = 'released' WHERE id = ?");
            $upd->execute([$res['id']]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

function reverse_points_for_refund(PDO $db, array $charge): void
{
    $invoiceId = $charge['invoice'] ?? null;
    $amountRefunded = $charge['amount_refunded'] ?? null;
    if (!is_string($invoiceId) || !is_int($amountRefunded) || $amountRefunded <= 0) { return; }
    $sourceKey = 'earn:invoice:' . $invoiceId;
    $stmt = $db->prepare('SELECT * FROM points_lots WHERE source_key = ? FOR UPDATE');
    $db->beginTransaction();
    try {
        $stmt->execute([$sourceKey]);
        $lot = $stmt->fetch();
        if (!$lot) { $db->commit(); return; }
        $remove = min((int)$lot['remaining_points'], intdiv($amountRefunded + 5, 10));
        if ($remove > 0) {
            $upd = $db->prepare('UPDATE points_lots SET remaining_points = remaining_points - ? WHERE id = ?');
            $upd->execute([$remove, $lot['id']]);
            $ledger = $db->prepare('INSERT IGNORE INTO points_ledger (user_id, delta_points, reason, source_key, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())');
            $ledger->execute([(int)$lot['user_id'], -$remove, 'refund', 'refund:' . ($charge['id'] ?? $invoiceId)]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

function activate_membership(PDO $db, ?int $userId, $metadata, $subscriptionId, string $status, $periodEnd, $cancelAtPeriodEnd = null, $canceledAt = null): void
{
    if ($userId === null) { return; }
    $plan = is_array($metadata) ? ($metadata['zalovpn_plan'] ?? null) : null;
    $interval = is_array($metadata) ? ($metadata['zalovpn_interval'] ?? null) : null;
    // A subscription set to cancel at period end is still active (premium)
    // until Stripe deletes it at the end of the paid period.
    $active = in_array($status, ['active', 'trialing'], true);
    $stmt = $db->prepare(
        'UPDATE users SET membership = ?, plan = COALESCE(?, plan), plan_interval = COALESCE(?, plan_interval),
         subscription_status = ?, stripe_subscription_id = COALESCE(?, stripe_subscription_id),
         current_period_end = COALESCE(?, current_period_end),
         cancel_at_period_end = COALESCE(?, cancel_at_period_end),
         canceled_at = COALESCE(?, canceled_at)
         WHERE id = ?'
    );
    $stmt->execute([
        $active ? 'premium' : 'free',
        is_string($plan) ? $plan : null,
        is_string($interval) ? $interval : null,
        $status,
        is_string($subscriptionId) ? $subscriptionId : null,
        is_int($periodEnd) ? gmdate('Y-m-d H:i:s', $periodEnd) : null,
        is_bool($cancelAtPeriodEnd) ? ($cancelAtPeriodEnd ? 1 : 0) : null,
        is_int($canceledAt) ? gmdate('Y-m-d H:i:s', $canceledAt) : null,
        $userId,
    ]);
    if (!$active) {
        revoke_user_vpn_peers($db, $userId);
    }
}

function subscription_state_payload(array $row): array
{
    return [
        'plan' => $row['plan'] ?? null,
        'planInterval' => $row['plan_interval'] ?? null,
        'subscriptionStatus' => $row['subscription_status'] ?? null,
        'currentPeriodEnd' => $row['current_period_end'] ?? null,
        'cancelAtPeriodEnd' => !empty($row['cancel_at_period_end']),
        'cancelsOn' => !empty($row['cancel_at_period_end']) ? ($row['current_period_end'] ?? null) : null,
    ];
}

// Cancel (or undo cancellation of) the signed-in member's plan. Cancellation
// is at period end: access and points remain until the paid period ends.
function handle_subscription_cancellation(bool $cancel): void
{
    $user = current_user();
    if (!$user) {
        respond(401, ['error' => 'Sign in to manage your plan.']);
    }
    $db = database();
    ensure_billing_schema($db);
    $stmt = $db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$user['id']]);
    $row = $stmt->fetch();
    if (!$row) {
        respond(401, ['error' => 'Sign in to manage your plan.']);
    }
    $subscriptionId = $row['stripe_subscription_id'] ?? null;
    if (!is_string($subscriptionId) || $subscriptionId === ''
        || in_array($row['subscription_status'] ?? '', ['canceled', 'incomplete_expired'], true)) {
        respond(409, [
            'error' => 'You do not have an active paid plan to cancel.',
            'subscription' => subscription_state_payload($row),
            'user' => current_user(),
        ]);
    }
    $alreadyCancelling = !empty($row['cancel_at_period_end']);
    if ($cancel === $alreadyCancelling) {
        // Idempotent: already in the requested state, no Stripe call needed.
        respond(200, [
            'message' => $cancel
                ? 'Your plan is already set to cancel at the end of the paid period.'
                : 'Your plan is not set to cancel, so it will renew as normal.',
            'subscription' => subscription_state_payload($row),
            'user' => current_user(),
        ]);
    }
    $settings = stripe_test_settings();
    $subscription = stripe_api_request(
        'POST',
        'subscriptions/' . rawurlencode($subscriptionId),
        ['cancel_at_period_end' => $cancel ? 'true' : 'false'],
        $settings['secret_key']
    );
    if (($subscription['id'] ?? null) !== $subscriptionId) {
        respond(502, ['error' => 'Stripe sandbox returned an unexpected subscription. Try again later.']);
    }
    $cancelAtPeriodEnd = !empty($subscription['cancel_at_period_end']);
    $periodEnd = $subscription['current_period_end'] ?? null;
    $status = is_string($subscription['status'] ?? null) ? $subscription['status'] : (string)($row['subscription_status'] ?? 'active');
    $upd = $db->prepare(
        'UPDATE users SET subscription_status = ?, cancel_at_period_end = ?,
         current_period_end = COALESCE(?, current_period_end),
         canceled_at = CASE WHEN ? = 1 THEN COALESCE(canceled_at, UTC_TIMESTAMP()) ELSE NULL END
         WHERE id = ?'
    );
    $upd->execute([
        $status,
        $cancelAtPeriodEnd ? 1 : 0,
        is_int($periodEnd) ? gmdate('Y-m-d H:i:s', $periodEnd) : null,
        $cancelAtPeriodEnd ? 1 : 0,
        $user['id'],
    ]);
    $stmt->execute([$user['id']]);
    $fresh = $stmt->fetch() ?: $row;
    respond(200, [
        'message' => $cancelAtPeriodEnd
            ? 'Your plan will cancel at the end of the paid period. You keep access and your points until then.'
            : 'Your plan will renew as normal. Thanks for staying with Zalo VPN.',
        'subscription' => subscription_state_payload($fresh),
        'user' => current_user(),
    ]);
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
    $db = database();
    ensure_billing_schema($db);
    $statement = $db->prepare(
        'INSERT IGNORE INTO stripe_webhook_events (stripe_event_id, event_type, received_at)
         VALUES (?, ?, UTC_TIMESTAMP())'
    );
    $statement->execute([$eventId, $eventType]);
    if ($statement->rowCount() === 0) {
        respond(200, ['received' => true, 'duplicate' => true]);
    }
    $object = $event['data']['object'] ?? [];
    if (!is_array($object)) { $object = []; }
    try {
        switch ($eventType) {
            case 'invoice.created':
                reserve_points_for_invoice($db, $object, $settings);
                break;
            case 'invoice.paid':
                $metadata = $object['subscription_details']['metadata'] ?? ($object['metadata'] ?? null);
                $userId = user_id_for_customer($db, $object['customer'] ?? null, $metadata);
                if (is_string($object['id'] ?? null)) {
                    finalize_or_release_reservation($db, $object['id'], true);
                    if ($userId !== null && is_int($object['amount_paid'] ?? null)) {
                        earn_points($db, $userId, $object['amount_paid'], 'earn:invoice:' . $object['id']);
                    }
                }
                activate_membership($db, $userId, $metadata, $object['subscription'] ?? null, 'active', $object['lines']['data'][0]['period']['end'] ?? null);
                // Branded thank-you email, once per paid invoice (idempotent).
                send_purchase_thank_you_email($db, $userId, $object, $metadata);
                break;
            case 'invoice.voided':
            case 'invoice.payment_failed':
                if (is_string($object['id'] ?? null)) {
                    finalize_or_release_reservation($db, $object['id'], false);
                }
                break;
            case 'charge.refunded':
                reverse_points_for_refund($db, $object);
                break;
            case 'checkout.session.completed':
                $userId = user_id_for_customer($db, $object['customer'] ?? null, $object['metadata'] ?? null);
                if ($userId !== null && is_string($object['customer'] ?? null)) {
                    $upd = $db->prepare('UPDATE users SET stripe_customer_id = ? WHERE id = ?');
                    $upd->execute([$object['customer'], $userId]);
                }
                // Membership activates on invoice.paid, not here.
                break;
            case 'customer.subscription.updated':
            case 'customer.subscription.deleted':
                $userId = user_id_for_customer($db, $object['customer'] ?? null, $object['metadata'] ?? null);
                $status = $eventType === 'customer.subscription.deleted' ? 'canceled' : (string)($object['status'] ?? 'unknown');
                activate_membership(
                    $db,
                    $userId,
                    $object['metadata'] ?? null,
                    $object['id'] ?? null,
                    $status,
                    $object['current_period_end'] ?? null,
                    $eventType === 'customer.subscription.deleted' ? false : (bool)($object['cancel_at_period_end'] ?? false),
                    $object['canceled_at'] ?? ($eventType === 'customer.subscription.deleted' ? time() : null)
                );
                break;
        }
    } catch (Throwable $error) {
        error_log('Zalo VPN Stripe webhook processing failed: ' . $error->getMessage());
        // Delete the dedupe row so Stripe's retry can reprocess.
        $del = $db->prepare('DELETE FROM stripe_webhook_events WHERE stripe_event_id = ?');
        $del->execute([$eventId]);
        respond(500, ['error' => 'Webhook processing failed.']);
    }
    respond(200, ['received' => true, 'duplicate' => false]);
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
    setcookie('zalovpn_session', $token, [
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
        error_log('Zalo VPN login request failed: ' . $error->getMessage());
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


// ---- Social sign-in (Google + Facebook; Apple can slot in the same way) ----

function http_get_json(string $url, array $headers = []): ?array
{
    if (!function_exists('curl_init')) { return null; }
    $handle = curl_init($url);
    if ($handle === false) { return null; }
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $raw = curl_exec($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    if (!is_string($raw) || $status < 200 || $status >= 300) { return null; }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function http_post_form_json(string $url, array $fields): ?array
{
    if (!function_exists('curl_init')) { return null; }
    $handle = curl_init($url);
    if ($handle === false) { return null; }
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $raw = curl_exec($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    if (!is_string($raw) || $status < 200 || $status >= 300) { return null; }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

/** Create or link a user by verified email + provider id, then sign in. */
function social_sign_in(string $provider, string $providerId, string $email, string $name): void
{
    $db = database();
    ensure_billing_schema($db);
    if (!setup_is_complete($db)) {
        respond(503, ['error' => 'The account service is being set up. Try again later.']);
    }
    $email = strtolower(trim($email));
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    if ($name === '') { $name = strstr($email, '@', true) ?: 'Zalo VPN member'; }
    $column = $provider === 'google' ? 'google_sub' : 'facebook_id';
    $find = $db->prepare("SELECT * FROM users WHERE $column = ? OR email = ? ORDER BY ($column = ?) DESC LIMIT 1");
    $find->execute([$providerId, $email, $providerId]);
    $user = $find->fetch();
    if ($user) {
        if ((int)$user['disabled'] === 1) {
            respond(403, ['error' => 'This account is disabled.']);
        }
        if (empty($user[$column])) {
            $link = $db->prepare("UPDATE users SET $column = ? WHERE id = ?");
            $link->execute([$providerId, $user['id']]);
        }
        $touch = $db->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = ?');
        $touch->execute([$user['id']]);
        $userId = (int)$user['id'];
    } else {
        // Random unusable password hash; social users can set one later.
        $insert = $db->prepare("INSERT INTO users (name, email, password_hash, role, $column, created_at, last_login_at) VALUES (?, ?, ?, 'user', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $insert->execute([$name, $email, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $providerId]);
        $userId = (int)$db->lastInsertId();
    }
    issue_session($userId);
    $find2 = $db->prepare('SELECT * FROM users WHERE id = ?');
    $find2->execute([$userId]);
    respond(200, ['user' => public_user($find2->fetch())]);
}

function handle_google_sign_in(array $payload): void
{
    global $config;
    $clientId = $config['google']['client_id'] ?? '';
    if (!is_string($clientId) || $clientId === '' || strpos($clientId, 'REPLACE_') === 0) {
        respond(503, ['error' => 'Google sign-in is not configured yet (GOOGLE_CLIENT_ID).']);
    }
    $claims = null;
    $credential = $payload['credential'] ?? null;
    $code = $payload['code'] ?? null;
    if (is_string($credential) && $credential !== '' && strlen($credential) < 8192) {
        // Google Identity Services ID token, verified server-side with Google.
        $claims = http_get_json('https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($credential));
    } elseif (is_string($code) && $code !== '') {
        // Authorization-code flow (needs GOOGLE_CLIENT_SECRET + redirect URI).
        $secret = $config['google']['client_secret'] ?? '';
        $redirect = $config['google']['redirect_uri'] ?? (($config['app_origin'] ?? '') . '/account.html');
        if (!is_string($secret) || $secret === '') {
            respond(503, ['error' => 'Google code flow is not configured (GOOGLE_CLIENT_SECRET).']);
        }
        $tokens = http_post_form_json('https://oauth2.googleapis.com/token', [
            'code' => $code,
            'client_id' => $clientId,
            'client_secret' => $secret,
            'redirect_uri' => $redirect,
            'grant_type' => 'authorization_code',
        ]);
        if (is_array($tokens) && is_string($tokens['id_token'] ?? null)) {
            $claims = http_get_json('https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($tokens['id_token']));
        }
    }
    if (!is_array($claims)
        || ($claims['aud'] ?? '') !== $clientId
        || !in_array($claims['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)
        || (int)($claims['exp'] ?? 0) < time()
        || ($claims['email_verified'] ?? '') !== 'true'
        || !is_string($claims['sub'] ?? null)
        || !is_string($claims['email'] ?? null)
        || !filter_var($claims['email'], FILTER_VALIDATE_EMAIL)) {
        respond(401, ['error' => 'Google sign-in could not be verified.']);
    }
    social_sign_in('google', $claims['sub'], $claims['email'], (string)($claims['name'] ?? ''));
}

function facebook_settings(): array
{
    global $config;
    $appId = $config['facebook']['app_id'] ?? '';
    $secret = $config['facebook']['app_secret'] ?? '';
    $redirect = $config['facebook']['redirect_uri'] ?? '';
    if (!is_string($redirect) || $redirect === '') {
        $origin = $config['app_origin'] ?? '';
        $redirect = (is_string($origin) ? $origin : '') . '/api.php?path=' . urlencode('/api/auth/facebook/callback');
    }
    return [
        'app_id' => is_string($appId) ? $appId : '',
        'app_secret' => is_string($secret) ? $secret : '',
        'redirect_uri' => $redirect,
    ];
}

function handle_facebook_start(): void
{
    $fb = facebook_settings();
    if ($fb['app_id'] === '' || strpos($fb['app_id'], 'REPLACE_') === 0) {
        respond(503, ['error' => 'Facebook sign-in is not configured yet (FACEBOOK_APP_ID).']);
    }
    $state = bin2hex(random_bytes(16));
    setcookie('zalovpn_fb_state', $state, [
        'expires' => time() + 600, 'path' => '/', 'secure' => true,
        'httponly' => true, 'samesite' => 'Lax',
    ]);
    $url = 'https://www.facebook.com/v21.0/dialog/oauth?' . http_build_query([
        'client_id' => $fb['app_id'],
        'redirect_uri' => $fb['redirect_uri'],
        'state' => $state,
        'scope' => 'email,public_profile',
        'response_type' => 'code',
    ]);
    header('Location: ' . $url, true, 302);
    exit;
}

function handle_facebook_callback(): void
{
    global $config;
    $fb = facebook_settings();
    $origin = is_string($config['app_origin'] ?? null) ? $config['app_origin'] : '';
    $fail = static function () use ($origin): void {
        header('Location: ' . $origin . '/account.html?facebook=failed', true, 302);
        exit;
    };
    $state = $_GET['state'] ?? '';
    $cookieState = $_COOKIE['zalovpn_fb_state'] ?? '';
    $code = $_GET['code'] ?? '';
    if (!is_string($state) || !is_string($cookieState) || $state === ''
        || !hash_equals($cookieState, $state) || !is_string($code) || $code === ''
        || $fb['app_secret'] === '') {
        $fail();
    }
    $tokens = http_get_json('https://graph.facebook.com/v21.0/oauth/access_token?' . http_build_query([
        'client_id' => $fb['app_id'],
        'client_secret' => $fb['app_secret'],
        'redirect_uri' => $fb['redirect_uri'],
        'code' => $code,
    ]));
    $accessToken = is_array($tokens) ? ($tokens['access_token'] ?? null) : null;
    if (!is_string($accessToken) || $accessToken === '') { $fail(); }
    $me = http_get_json('https://graph.facebook.com/v21.0/me?fields=id,name,email&access_token=' . urlencode($accessToken));
    if (!is_array($me) || !is_string($me['id'] ?? null)
        || !is_string($me['email'] ?? null)
        || !filter_var($me['email'], FILTER_VALIDATE_EMAIL)) {
        // Facebook only returns an email when the account has a confirmed one
        // and the user grants the email permission.
        $fail();
    }
    // social_sign_in responds JSON; for the redirect flow, sign in then bounce.
    $db = database();
    ensure_billing_schema($db);
    if (!setup_is_complete($db)) { $fail(); }
    $email = strtolower(trim($me['email']));
    $find = $db->prepare('SELECT * FROM users WHERE facebook_id = ? OR email = ? ORDER BY (facebook_id = ?) DESC LIMIT 1');
    $find->execute([$me['id'], $email, $me['id']]);
    $user = $find->fetch();
    if ($user && (int)$user['disabled'] === 1) { $fail(); }
    if ($user) {
        if (empty($user['facebook_id'])) {
            $link = $db->prepare('UPDATE users SET facebook_id = ? WHERE id = ?');
            $link->execute([$me['id'], $user['id']]);
        }
        $userId = (int)$user['id'];
    } else {
        $name = trim((string)($me['name'] ?? '')) ?: 'Zalo VPN member';
        $insert = $db->prepare("INSERT INTO users (name, email, password_hash, role, facebook_id, created_at, last_login_at) VALUES (?, ?, ?, 'user', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $insert->execute([$name, $email, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $me['id']]);
        $userId = (int)$db->lastInsertId();
    }
    issue_session($userId);
    header('Location: ' . $origin . '/account.html', true, 302);
    exit;
}

// ---------------------------------------------------------------------------
// WireGuard VPN backend.
//
// Flow: the app generates its own keypair on-device and sends only the
// PUBLIC key here. After a paid-plan check this API allocates a tunnel IP on
// the best server and stores the peer; the agent on that server
// (server/zalovpn-agent.sh) polls /api/vpn/agent/peers, applies peers to wg0,
// and reports load to /api/vpn/agent/report. Client private keys never reach
// the server or this backend. One active peer per account = 1 device per
// person (Singular 1 person, Family 6 people, Business 20 people — each
// person is their own account/seat).
// Servers are NOT live until bought and the agent reports in; until then the
// catalog honestly reports status "launching_soon".
// ---------------------------------------------------------------------------

function ensure_vpn_schema(PDO $db): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    $db->exec("CREATE TABLE IF NOT EXISTS vpn_servers (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        slug VARCHAR(64) NOT NULL,
        city VARCHAR(64) NOT NULL,
        country VARCHAR(64) NOT NULL,
        latitude DECIMAL(9,6) NOT NULL,
        longitude DECIMAL(9,6) NOT NULL,
        endpoint VARCHAR(255) NULL,
        port INT NOT NULL DEFAULT 51820,
        public_key VARCHAR(64) NULL,
        subnet VARCHAR(32) NOT NULL DEFAULT '10.8.0.0/24',
        capacity INT NOT NULL DEFAULT 200,
        peer_count INT NOT NULL DEFAULT 0,
        cpu_load DECIMAL(6,2) NOT NULL DEFAULT 0,
        rx_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
        tx_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
        status ENUM('launching_soon','online','offline') NOT NULL DEFAULT 'launching_soon',
        last_report_at DATETIME NULL,
        UNIQUE KEY vpn_servers_slug (slug)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS vpn_peers (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        server_id BIGINT UNSIGNED NOT NULL,
        device_name VARCHAR(64) NULL,
        public_key VARCHAR(64) NOT NULL,
        preshared_key VARCHAR(64) NOT NULL,
        tunnel_ip VARCHAR(45) NOT NULL,
        status ENUM('active','revoked') NOT NULL DEFAULT 'active',
        created_at DATETIME NOT NULL,
        revoked_at DATETIME NULL,
        UNIQUE KEY vpn_peers_public_key (public_key),
        UNIQUE KEY vpn_peers_server_ip (server_id, tunnel_ip),
        KEY vpn_peers_user (user_id, status),
        KEY vpn_peers_server (server_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Planned launch locations (Vultr). Rows flip to online only when a real
    // server's agent reports in with its endpoint + public key.
    $seed = [
        ['frankfurt', 'Frankfurt', 'Germany', 50.1109, 8.6821],
        ['london', 'London', 'United Kingdom', 51.5074, -0.1278],
        ['tel-aviv', 'Tel Aviv', 'Israel', 32.0853, 34.7818],
        ['new-jersey', 'New Jersey', 'United States', 40.7128, -74.0060],
        ['los-angeles', 'Los Angeles', 'United States', 34.0522, -118.2437],
        ['singapore', 'Singapore', 'Singapore', 1.3521, 103.8198],
    ];
    $stmt = $db->prepare(
        'INSERT IGNORE INTO vpn_servers (slug, city, country, latitude, longitude) VALUES (?, ?, ?, ?, ?)'
    );
    foreach ($seed as $row) { $stmt->execute($row); }
}

function haversine_km(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $earth = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return $earth * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

// Best = nearest + least loaded. Lower score wins. A server counts as online
// only if its agent reported within 5 minutes; stale servers are excluded
// from auto-selection so users are never sent to a dead box.
function vpn_server_rows(PDO $db, ?float $lat, ?float $lon): array
{
    ensure_vpn_schema($db);
    $rows = $db->query('SELECT * FROM vpn_servers ORDER BY city')->fetchAll();
    $now = time();
    foreach ($rows as &$row) {
        $last = $row['last_report_at'] ? strtotime($row['last_report_at'] . ' UTC') : 0;
        $online = $row['status'] === 'online' && $last > $now - 300
            && !empty($row['endpoint']) && !empty($row['public_key']);
        $row['_online'] = $online;
        $capacity = max(1, (int)$row['capacity']);
        $loadRatio = min(1.0, (int)$row['peer_count'] / $capacity);
        $cpuRatio = min(1.0, (float)$row['cpu_load'] / 4.0);
        $distance = ($lat !== null && $lon !== null)
            ? haversine_km($lat, $lon, (float)$row['latitude'], (float)$row['longitude'])
            : 5000.0; // unknown location: neutral distance, load decides
        // Distance dominates, load breaks ties and steers away from full boxes.
        $row['_score'] = $distance + ($loadRatio * 4000) + ($cpuRatio * 1500)
            + ($loadRatio >= 1.0 ? 100000 : 0);
        $row['_distance_km'] = ($lat !== null && $lon !== null) ? (int)round($distance) : null;
        $row['_load_percent'] = (int)round($loadRatio * 100);
    }
    unset($row);
    return $rows;
}

function public_vpn_server(array $row, bool $isBest): array
{
    return [
        'id' => $row['slug'],
        'city' => $row['city'],
        'country' => $row['country'],
        'status' => $row['_online'] ? 'online' : 'launching_soon',
        'loadPercent' => $row['_load_percent'],
        'distanceKm' => $row['_distance_km'],
        'best' => $isBest,
    ];
}

function best_vpn_server(array $rows): ?array
{
    $best = null;
    foreach ($rows as $row) {
        if (!$row['_online']) { continue; }
        if ($best === null || $row['_score'] < $best['_score']) { $best = $row; }
    }
    return $best;
}

function handle_vpn_servers(): void
{
    $lat = isset($_GET['lat']) && is_numeric($_GET['lat']) ? (float)$_GET['lat'] : null;
    $lon = isset($_GET['lon']) && is_numeric($_GET['lon']) ? (float)$_GET['lon'] : null;
    if (($lat !== null && ($lat < -90 || $lat > 90)) || ($lon !== null && ($lon < -180 || $lon > 180))) {
        respond(400, ['error' => 'Invalid coordinates.']);
    }
    $rows = vpn_server_rows(database(), $lat, $lon);
    $best = best_vpn_server($rows);
    respond(200, [
        'servers' => array_map(
            static fn(array $row): array => public_vpn_server($row, $best !== null && $row['slug'] === $best['slug']),
            $rows
        ),
        'bestServerId' => $best['slug'] ?? null,
        'live' => $best !== null,
    ]);
}

function revoke_user_vpn_peers(PDO $db, int $userId): void
{
    ensure_vpn_schema($db);
    $stmt = $db->prepare(
        "UPDATE vpn_peers SET status = 'revoked', revoked_at = UTC_TIMESTAMP()
         WHERE user_id = ? AND status = 'active'"
    );
    $stmt->execute([$userId]);
    // The server agent removes revoked peers from wg0 on its next sync (~60s).
}

// POST /api/vpn/config { publicKey, serverId?, deviceName?, lat?, lon?, replace? }
// Paid members only. Returns everything the app needs to build its tunnel
// config except the private key, which stays on the device.
function handle_vpn_config(array $payload): void
{
    $user = current_user();
    if (!$user) {
        respond(401, ['error' => 'Sign in to connect.']);
    }
    $db = database();
    ensure_billing_schema($db);
    ensure_vpn_schema($db);
    $stmt = $db->prepare('SELECT membership, plan, subscription_status FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$user['id']]);
    $account = $stmt->fetch();
    $paid = $account && $account['membership'] === 'premium'
        && in_array($account['subscription_status'] ?? '', ['active', 'trialing'], true);
    if (!$paid) {
        respond(402, ['error' => 'An active paid plan is required to connect. Choose Singular, Family Pack, or Business Pack.']);
    }
    $publicKey = $payload['publicKey'] ?? null;
    if (!is_string($publicKey) || !preg_match('~^[A-Za-z0-9+/]{43}=$~D', $publicKey)) {
        respond(400, ['error' => 'Send the device WireGuard public key (generated on the device).']);
    }
    $lat = isset($payload['lat']) && is_numeric($payload['lat']) ? (float)$payload['lat'] : null;
    $lon = isset($payload['lon']) && is_numeric($payload['lon']) ? (float)$payload['lon'] : null;
    $rows = vpn_server_rows($db, $lat, $lon);
    $server = null;
    $wanted = $payload['serverId'] ?? 'auto';
    if (is_string($wanted) && $wanted !== 'auto' && $wanted !== '') {
        foreach ($rows as $row) {
            if ($row['slug'] === $wanted) { $server = $row; break; }
        }
        if ($server === null) {
            respond(400, ['error' => 'Unknown server.']);
        }
        if (!$server['_online']) {
            respond(503, ['error' => $server['city'] . ' is launching soon and cannot accept connections yet.']);
        }
    } else {
        $server = best_vpn_server($rows);
        if ($server === null) {
            respond(503, ['error' => 'Servers are launching soon. No location is online yet.']);
        }
    }

    // 1 device per person: one active peer per account. Re-requesting with
    // the same key returns the same peer (idempotent app retries).
    $existing = $db->prepare(
        "SELECT * FROM vpn_peers WHERE user_id = ? AND status = 'active' LIMIT 1"
    );
    $existing->execute([$user['id']]);
    $peer = $existing->fetch();
    if ($peer && $peer['public_key'] !== $publicKey) {
        if (empty($payload['replace'])) {
            respond(409, ['error' => 'This account already has a device connected (1 device per person). Send replace:true to move it to this device.']);
        }
        revoke_user_vpn_peers($db, (int)$user['id']);
        $peer = null;
    }
    if (!$peer) {
        $prefix = preg_replace('/\.0\/24$/', '', (string)$server['subnet']);
        $usedStmt = $db->prepare(
            "SELECT tunnel_ip FROM vpn_peers WHERE server_id = ? AND status = 'active'"
        );
        $usedStmt->execute([$server['id']]);
        $used = array_flip($usedStmt->fetchAll(PDO::FETCH_COLUMN));
        $tunnelIp = null;
        for ($n = 2; $n <= 254; $n++) {
            if (!isset($used[$prefix . '.' . $n])) { $tunnelIp = $prefix . '.' . $n; break; }
        }
        if ($tunnelIp === null) {
            respond(503, ['error' => $server['city'] . ' is full right now. Try Auto best.']);
        }
        $deviceName = $payload['deviceName'] ?? null;
        $insert = $db->prepare(
            'INSERT INTO vpn_peers (user_id, server_id, device_name, public_key, preshared_key, tunnel_ip, created_at)
             VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
        );
        try {
            $insert->execute([
                $user['id'], $server['id'],
                is_string($deviceName) ? substr($deviceName, 0, 64) : null,
                $publicKey, base64_encode(random_bytes(32)), $tunnelIp,
            ]);
        } catch (PDOException $error) {
            respond(409, ['error' => 'That device key is already registered. Generate a fresh keypair on the device.']);
        }
        $existing->execute([$user['id']]);
        $peer = $existing->fetch();
    }

    respond(200, [
        'server' => public_vpn_server($server, true),
        'config' => [
            'address' => $peer['tunnel_ip'] . '/32',
            'dns' => '1.1.1.1',
            'serverPublicKey' => $server['public_key'],
            'presharedKey' => $peer['preshared_key'],
            'endpoint' => $server['endpoint'] . ':' . (int)$server['port'],
            'allowedIps' => '0.0.0.0/0, ::/0',
            'persistentKeepalive' => 25,
        ],
        'note' => 'The server agent applies new peers within about a minute.',
    ]);
}

function handle_vpn_revoke(): void
{
    $user = current_user();
    if (!$user) {
        respond(401, ['error' => 'Sign in to disconnect this device.']);
    }
    revoke_user_vpn_peers(database(), (int)$user['id']);
    respond(200, ['message' => 'Device disconnected. Tunnel access is revoked within about a minute.']);
}

// --- Server agent endpoints (Bearer WG_AGENT_TOKEN, no browser session) -----

function require_vpn_agent(): void
{
    global $config;
    $token = $config['wireguard']['agent_token'] ?? '';
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($token) || strlen($token) < 32 || !is_string($header)
        || !hash_equals('Bearer ' . $token, $header)) {
        respond(403, ['error' => 'Invalid agent token.']);
    }
}

function handle_vpn_agent_peers(): void
{
    require_vpn_agent();
    $slug = $_GET['server'] ?? '';
    if (!is_string($slug) || $slug === '') {
        respond(400, ['error' => 'Missing server slug.']);
    }
    $db = database();
    ensure_vpn_schema($db);
    $stmt = $db->prepare(
        "SELECT p.public_key, p.preshared_key, p.tunnel_ip
         FROM vpn_peers p JOIN vpn_servers s ON s.id = p.server_id
         WHERE s.slug = ? AND p.status = 'active'"
    );
    $stmt->execute([$slug]);
    $peers = array_map(static fn(array $row): array => [
        'publicKey' => $row['public_key'],
        'presharedKey' => $row['preshared_key'],
        'tunnelIp' => $row['tunnel_ip'],
    ], $stmt->fetchAll());
    respond(200, ['server' => $slug, 'peers' => $peers]);
}

function handle_vpn_agent_report(array $payload): void
{
    require_vpn_agent();
    $slug = $payload['server'] ?? null;
    $endpoint = $payload['endpoint'] ?? null;
    $publicKey = $payload['publicKey'] ?? null;
    if (!is_string($slug) || !is_string($endpoint) || $endpoint === ''
        || !is_string($publicKey) || !preg_match('~^[A-Za-z0-9+/]{43}=$~D', $publicKey)) {
        respond(400, ['error' => 'Report needs server, endpoint and publicKey.']);
    }
    $db = database();
    ensure_vpn_schema($db);
    $stmt = $db->prepare(
        "UPDATE vpn_servers SET endpoint = ?, port = ?, public_key = ?, peer_count = ?,
         capacity = ?, cpu_load = ?, rx_bytes = ?, tx_bytes = ?,
         status = 'online', last_report_at = UTC_TIMESTAMP()
         WHERE slug = ?"
    );
    $stmt->execute([
        substr($endpoint, 0, 255),
        max(1, min(65535, (int)($payload['port'] ?? 51820))),
        $publicKey,
        max(0, (int)($payload['peers'] ?? 0)),
        max(1, (int)($payload['capacity'] ?? 200)),
        max(0.0, (float)($payload['cpuLoad'] ?? 0)),
        max(0, (int)($payload['rxBytes'] ?? 0)),
        max(0, (int)($payload['txBytes'] ?? 0)),
        $slug,
    ]);
    if ($stmt->rowCount() === 0) {
        // Unknown slug: check it exists (rowCount is 0 for no-change updates too).
        $check = $db->prepare('SELECT COUNT(*) FROM vpn_servers WHERE slug = ?');
        $check->execute([$slug]);
        if ((int)$check->fetchColumn() === 0) {
            respond(404, ['error' => 'Unknown server slug. Use frankfurt, london, tel-aviv, new-jersey, los-angeles or singapore.']);
        }
    }
    respond(200, ['ok' => true, 'server' => $slug]);
}


function handle_request(): void
{
    global $config;
    $path = request_path();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($path === '/api/webhooks/stripe') {
        handle_stripe_webhook();
    }
    if ($method === 'POST' && $path === '/api/vpn/agent/report') {
        handle_vpn_agent_report(read_payload());
    }
    if ($method === 'POST' && $path === '/api/vpn/config') {
        handle_vpn_config(read_payload());
    }
    if ($method === 'POST' && $path === '/api/vpn/revoke') {
        handle_vpn_revoke();
    }

    if ($method === 'POST') {
        verify_origin();
        $payload = read_payload();
        if ($path === '/api/checkout/session') {
            handle_checkout_session($payload);
        }
        if ($path === '/api/subscription/cancel') {
            handle_subscription_cancellation(true);
        }
        if ($path === '/api/subscription/resume') {
            handle_subscription_cancellation(false);
        }
        if ($path === '/api/auth/signup') {
            handle_signup($payload);
        }
        if ($path === '/api/auth/login') {
            handle_login($payload);
        }
        if ($path === '/api/auth/google') {
            handle_google_sign_in($payload);
        }
        if ($path === '/api/auth/logout') {
            $token = ($_COOKIE['zalovpn_session'] ?? $_COOKIE['vpnpro_session'] ?? '') ?? '';
            if (is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)) {
                $statement = database()->prepare('DELETE FROM account_sessions WHERE token_hash = ?');
                $statement->execute([hash('sha256', $token)]);
            }
            setcookie('vpnpro_session', '', ['expires' => time() - 3600, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
            setcookie('zalovpn_session', '', [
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
    if ($path === '/api/auth/facebook/start') {
        handle_facebook_start();
    }
    if ($path === '/api/auth/facebook/callback') {
        handle_facebook_callback();
    }
    if ($path === '/api/auth/config') {
        $googleId = $config['google']['client_id'] ?? '';
        $fb = facebook_settings();
        respond(200, [
            'googleEnabled' => is_string($googleId) && $googleId !== '' && strpos($googleId, 'REPLACE_') !== 0,
            'googleClientId' => is_string($googleId) && $googleId !== '' ? $googleId : null,
            'facebookEnabled' => $fb['app_id'] !== '' && strpos($fb['app_id'], 'REPLACE_') !== 0,
        ]);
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
    if ($path === '/api/vpn/servers') {
        handle_vpn_servers();
    }
    if ($path === '/api/vpn/agent/peers') {
        handle_vpn_agent_peers();
    }
    if ($path === '/api/setup-status') {
        respond(200, ['setupComplete' => setup_is_complete(database())]);
    }
    respond(404, ['error' => 'Not found.']);
}

try {
    handle_request();
} catch (Throwable $error) {
    error_log('Zalo VPN account request failed: ' . $error->getMessage());
    respond(500, ['error' => 'The account request could not be completed.']);
}
