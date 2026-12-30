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
    'SITE_ORIGIN' => ['site_origin', null],
    'MAIL_FROM' => ['mail', 'from'],
    'WG_AGENT_TOKEN' => ['wireguard', 'agent_token'],
    'SHAMCASH_MERCHANT_ACCOUNT' => ['shamcash', 'merchant_account'],
    'SHAMCASH_MERCHANT_NAME' => ['shamcash', 'merchant_name'],
    'SHAMCASH_SYP_PER_USD' => ['shamcash', 'syp_per_usd'],
    'SHAMCASH_API_BASE' => ['shamcash', 'api_base'],
    'SHAMCASH_API_TOKEN' => ['shamcash', 'api_token'],
    'SHAMCASH_ORDER_EXPIRY_MINUTES' => ['shamcash', 'order_expiry_minutes'],
    'FREE_SPEED_MBPS' => ['free', 'speed_mbps'],
    'FREE_SERVER_SLUGS' => ['free', 'server_slugs'],
    'ADS_PROVIDER' => ['ads', 'provider'],
    'ADS_PUBLISHER_ID' => ['ads', 'publisher_id'],
];
foreach ($envMap as $envName => $target) {
    $value = getenv($envName);
    if (is_string($value) && $value !== '') {
        if ($target[1] === null) { $config[$target[0]] = $value; }
        else { $config[$target[0]][$target[1]] = $value; }
    }
}
function allowed_cors_origins(): array
{
    global $config;
    // Exact origins only (never "*"): the static site on zalovpn.com calls
    // this backend cross-site with credentials, so each origin is named.
    $origins = ['https://zalovpn.com', 'https://www.zalovpn.com', 'https://app.zalovpn.com'];
    $appOrigin = $config['app_origin'] ?? '';
    if (is_string($appOrigin) && preg_match('~^(https://[^/]+)~D', $appOrigin, $m)) {
        $origins[] = $m[1];
    }
    return array_values(array_unique($origins));
}

function cors_origin_allowed(string $requestOrigin): bool
{
    foreach (allowed_cors_origins() as $allowed) {
        if (hash_equals($allowed, $requestOrigin)) {
            return true;
        }
    }
    // Local development only, mirroring verify_origin().
    global $config;
    $origin = $config['app_origin'] ?? '';
    $productionConfigured = is_string($origin) && preg_match('~^https://[^/]+~D', $origin)
        && !str_contains($origin, 'localhost') && !str_contains($origin, '127.0.0.1');
    return !$productionConfigured
        && (bool)preg_match('~^http://(localhost|127\.0\.0\.1)(:\d+)?$~D', $requestOrigin);
}

function send_cors_headers(): void
{
    $requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (!is_string($requestOrigin) || $requestOrigin === '' || !cors_origin_allowed($requestOrigin)) {
        return;
    }
    header('Access-Control-Allow-Origin: ' . $requestOrigin);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 600');
    header('Vary: Origin');
}

// CORS preflight: answered before auth/DB so browsers can send the real
// cross-site request from zalovpn.com. Only exact allowed origins pass.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    $preflightOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (is_string($preflightOrigin) && cors_origin_allowed($preflightOrigin)) {
        send_cors_headers();
        http_response_code(204);
        header('Content-Length: 0');
        exit;
    }
    http_response_code(403);
    exit;
}

// Health check answers even before the database is configured.
$healthPath = $_GET['path'] ?? parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if ($healthPath === '/api/health') {
    send_cors_headers();
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => true, 'service' => 'Zalo VPN', 'configured' => !empty($config['database'])]);
    exit;
}
if (empty($config['database'])) {
    send_cors_headers();
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'The account service has not been configured.']);
    exit;
}

function respond(int $status, array $payload): void
{
    send_cors_headers();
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
    if (is_string($path) && $path !== '') {
        return $path;
    }
    // Clean-URL form (/api/auth/me) via router.php or a rewrite rule.
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    return is_string($uri) && str_starts_with($uri, '/api/') ? $uri : '';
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
    $requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (is_string($requestOrigin) && $requestOrigin !== '' && cors_origin_allowed($requestOrigin)) {
        return;
    }
    respond(403, ['error' => 'Request origin is not allowed.']);
}

function admin_ip_allowed(): bool
{
    global $config;
    $remoteAddress = $_SERVER['REMOTE_ADDR'] ?? '';
    $allowed = $config['admin_allowed_ips'] ?? [];
    if (!is_array($allowed)) {
        return true; // Misconfigured allowlist must not lock Jude out forever.
    }
    $valid = [];
    foreach ($allowed as $address) {
        if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP)) {
            $valid[] = $address;
        }
    }
    if ($valid === []) {
        // Optional extra lock: no IPs configured = allowlist OFF. The admin
        // account, its 16+ character password, login throttling, and the
        // admin role check still protect every admin endpoint. Set real IPs
        // only if Jude has a static IP (phone IPs change and would lock him out).
        return true;
    }
    if (!is_string($remoteAddress)) {
        return false;
    }
    foreach ($valid as $address) {
        if (hash_equals($address, $remoteAddress)) {
            return true;
        }
    }
    return false;
}

function session_cookie_samesite(): string
{
    return session_cookie_secure() ? 'None' : 'Lax';
}

function session_cookie_secure(): bool
{
    // Secure everywhere except local http development, where a Secure cookie
    // would silently never be stored and sign-in would look broken.
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host) ?? $host;
    return !in_array($host, ['localhost', '127.0.0.1'], true);
}

function require_admin_ip(): void
{
    if (!admin_ip_allowed()) {
        respond(403, ['error' => 'Admin access is restricted to the configured private IP address.']);
    }
}

// ---- Account controls: suspend + free upgrade (admin page) --------------
// Owner/Admin suspend a customer (reason + optional days) or grant a plan
// free for chosen months. Suspended = no login, no VPN, no checkout,
// sessions + VPN peers revoked. Free grant = subscription_status 'comp'
// (no payment, no revenue counted), auto-expires to Free.

function suspension_active(array $row): bool
{
    if (empty($row['suspended_at'])) { return false; }
    $until = $row['suspended_until'] ?? null;
    return !is_string($until) || $until === '' || strtotime($until . ' UTC') > time();
}

function suspension_message(array $row): string
{
    $msg = 'Your account is suspended.';
    $until = $row['suspended_until'] ?? null;
    if (is_string($until) && $until !== '') {
        $msg .= ' You can sign in again after ' . gmdate('F j, Y', strtotime($until . ' UTC')) . '.';
    }
    $reason = trim((string)($row['suspended_reason'] ?? ''));
    if ($reason !== '') { $msg .= ' Reason: ' . $reason; }
    $msg .= ' Contact support@zalovpn.com if you think this is a mistake.';
    return $msg;
}

function account_audit(PDO $db, ?int $actorId, ?int $targetId, string $action, string $detail = ''): void
{
    $stmt = $db->prepare(
        'INSERT INTO account_audit (actor_user_id, target_user_id, action, detail, created_at)
         VALUES (?, ?, ?, ?, UTC_TIMESTAMP())'
    );
    $stmt->execute([$actorId, $targetId, $action, substr($detail, 0, 500)]);
}

// Lazy expiry: timed suspension ends, free grant ends -> back to Free.
function expire_account_controls(PDO $db, array $row): array
{
    $id = (int)($row['id'] ?? 0);
    if ($id <= 0) { return $row; }
    if (!empty($row['suspended_at']) && !suspension_active($row)) {
        $db->prepare('UPDATE users SET suspended_at = NULL, suspended_reason = NULL, suspended_until = NULL WHERE id = ?')
            ->execute([$id]);
        account_audit($db, null, $id, 'suspension_expired', 'Timed suspension ended');
        $row['suspended_at'] = $row['suspended_reason'] = $row['suspended_until'] = null;
    }
    if (($row['subscription_status'] ?? '') === 'comp') {
        $until = $row['free_grant_until'] ?? ($row['current_period_end'] ?? null);
        if (is_string($until) && $until !== '' && strtotime($until . ' UTC') <= time()) {
            $db->prepare(
                "UPDATE users SET membership = 'free', plan = NULL, plan_interval = NULL,
                 subscription_status = 'comp_ended', current_period_end = NULL,
                 cancel_at_period_end = 0, canceled_at = NULL,
                 free_grant_plan = NULL, free_grant_until = NULL, free_grant_by = NULL
                 WHERE id = ? AND subscription_status = 'comp'"
            )->execute([$id]);
            account_audit($db, null, $id, 'free_grant_expired', 'Free upgrade ended, back to Free');
            revoke_user_vpn_peers($db, $id);
            sync_owner_seats($db, $id, 'system');
            $row['membership'] = 'free';
            $row['plan'] = $row['plan_interval'] = $row['current_period_end'] = null;
            $row['subscription_status'] = 'comp_ended';
            $row['free_grant_plan'] = $row['free_grant_until'] = $row['free_grant_by'] = null;
        }
    }
    return $row;
}

function public_user(array $row): array
{
    return [
        'id' => (int)$row['id'],
        'name' => $row['name'],
        'email' => $row['email'],
        'membership' => $row['membership'],
        'role' => $row['role'],
        'username' => $row['username'] ?? null,
        'teamRole' => ($row['role'] ?? '') === 'admin' ? 'owner' : ($row['team_role'] ?? null),
        'isOwnerAdmin' => ($row['role'] ?? '') === 'admin',
        'createdAt' => $row['created_at'],
        'lastLoginAt' => $row['last_login_at'],
        'plan' => $row['plan'] ?? null,
        'planInterval' => $row['plan_interval'] ?? null,
        'subscriptionStatus' => $row['subscription_status'] ?? null,
        'currentPeriodEnd' => $row['current_period_end'] ?? null,
        'cancelAtPeriodEnd' => !empty($row['cancel_at_period_end']),
        'canceledAt' => $row['canceled_at'] ?? null,
        'suspended' => suspension_active($row),
        'suspendedAt' => $row['suspended_at'] ?? null,
        'suspendedReason' => $row['suspended_reason'] ?? null,
        'suspendedUntil' => $row['suspended_until'] ?? null,
        'freeGrantPlan' => $row['free_grant_plan'] ?? null,
        'freeGrantUntil' => $row['free_grant_until'] ?? null,
        'points' => isset($row['points_balance']) ? (int)$row['points_balance'] : 0,
        'freePoints' => [
            'balance' => isset($row['free_points_balance']) ? (int)$row['free_points_balance'] : 0,
            'perDay' => 5,
            'cap' => 300,
            'claimedToday' => !empty($row['free_claimed_today']),
        ],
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
    ensure_team_schema($db);
    $tokenHash = hash('sha256', $token);
    $statement = $db->prepare(
        'SELECT users.*, team_members.team_role, account_sessions.token_hash, COALESCE((SELECT SUM(remaining_points) FROM points_lots WHERE user_id = users.id AND remaining_points > 0 AND expires_at > UTC_TIMESTAMP()),0) AS points_balance,
         COALESCE((SELECT SUM(remaining_points) FROM points_lots WHERE user_id = users.id AND source_key LIKE \'free-daily:%\' AND remaining_points > 0 AND expires_at > UTC_TIMESTAMP()),0) AS free_points_balance,
         EXISTS(SELECT 1 FROM points_lots WHERE user_id = users.id AND source_key = CONCAT(\'free-daily:\', users.id, \':\', DATE_FORMAT(UTC_TIMESTAMP(), \'%Y-%m-%d\'))) AS free_claimed_today
         FROM account_sessions JOIN users ON users.id = account_sessions.user_id
         LEFT JOIN team_members ON team_members.user_id = users.id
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
    $row = expire_account_controls($db, $row);
    if (suspension_active($row)) {
        // Suspended: session is dead even if it predates the suspension.
        $delete = $db->prepare('DELETE FROM account_sessions WHERE user_id = ?');
        $delete->execute([(int)$row['id']]);
        return null;
    }
    $touch = $db->prepare('UPDATE account_sessions SET last_seen_at = UTC_TIMESTAMP() WHERE token_hash = ?');
    $touch->execute([$tokenHash]);
    return public_user($row);
}

function require_signed_in_admin(): array
{
    // Owner admin only (zaloadmin1 account, role=admin).
    require_admin_ip();
    $user = current_user();
    if (!$user) {
        respond(401, ['error' => 'Sign in to continue.']);
    }
    if ($user['role'] !== 'admin') {
        respond(403, ['error' => 'Owner admin access is required.']);
    }
    return $user;
}

// Team access: owner passes everything; team members pass only listed
// roles. Roles: admin (full except team management), support (view +
// ShamCash confirm), viewer (business stats only, no private details).
function require_team(array $roles): array
{
    require_admin_ip();
    $user = current_user();
    if (!$user) {
        respond(401, ['error' => 'Sign in to continue.']);
    }
    if ($user['role'] === 'admin') {
        return $user;
    }
    if (!in_array($user['teamRole'] ?? null, $roles, true)) {
        respond(403, ['error' => 'Team access is required for this.']);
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
    if (!empty($user['suspended'])) {
        respond(403, ['error' => suspension_message([
            'suspended_until' => $user['suspendedUntil'] ?? null,
            'suspended_reason' => $user['suspendedReason'] ?? null,
        ])]);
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
    // Public site origin for Stripe's return trips. The backend may live on
    // a different (app/free) domain, but customers always land back on
    // zalovpn.com/vpn/ — never on the backend address.
    $origin = $config['site_origin'] ?? 'https://zalovpn.com';
    if (!is_string($origin) || !preg_match('~^https://[^/]+$~D', $origin)) {
        respond(503, ['error' => 'The website HTTPS origin is not configured.']);
    }
    $device = $payload['device'] ?? null;
    if (!in_array($device, ['android', 'iphone', 'macos', 'windows'], true)) {
        respond(400, ['error' => 'Choose which device you will use Zalo VPN on first.']);
    }
    ensure_billing_schema(database());
    $seatCheck = database()->prepare("SELECT id FROM plan_seats WHERE member_user_id = ? AND status = 'active' LIMIT 1");
    $seatCheck->execute([$user['id']]);
    if ($seatCheck->fetch()) {
        respond(409, ['error' => 'You already have Premium through a Family/Business seat. Leave your seat first if you want your own plan.']);
    }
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
        'zalovpn_device' => $device,
    ];
    // Hosted Stripe Checkout (Jude's choice): card payment happens on
    // Stripe's own checkout page, then Stripe sends the customer back to
    // zalovpn.com/vpn/ — success shows their automatic device download,
    // cancel returns to the plans. Card details never touch our server.
    $parameters = [
        'ui_mode' => 'hosted',
        'mode' => 'subscription',
        'line_items[0][price]' => $catalog[$plan][$interval]['price_id'],
        'line_items[0][quantity]' => '1',
        'client_reference_id' => (string)$user['id'],
        'customer' => $customerId,
        'success_url' => $origin . '/vpn/checkout.html?checkout=success&device=' . $device . '&session_id={CHECKOUT_SESSION_ID}#checkout-download',
        'cancel_url' => $origin . '/vpn/checkout.html?checkout=cancelled&device=' . $device . '#checkout-panel',
    ];
    foreach ($metadata as $key => $value) {
        $parameters['metadata[' . $key . ']'] = $value;
        $parameters['subscription_data[metadata][' . $key . ']'] = $value;
    }
    $session = stripe_api_request('POST', 'checkout/sessions', $parameters, $settings['secret_key']);
    $checkoutUrl = $session['url'] ?? null;
    if (!is_string($checkoutUrl) || !str_starts_with($checkoutUrl, 'https://checkout.stripe.com/')) {
        respond(502, ['error' => 'Stripe did not return a hosted checkout page.']);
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
        'suspended_at' => "DATETIME NULL",
        'suspended_reason' => "VARCHAR(500) NULL",
        'suspended_until' => "DATETIME NULL",
        'free_grant_plan' => "VARCHAR(32) NULL",
        'free_grant_until' => "DATETIME NULL",
        'free_grant_by' => "BIGINT UNSIGNED NULL",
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
    $db->exec("CREATE TABLE IF NOT EXISTS account_audit (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        actor_user_id BIGINT UNSIGNED NULL,
        target_user_id BIGINT UNSIGNED NULL,
        action VARCHAR(64) NOT NULL,
        detail VARCHAR(500) NULL,
        created_at DATETIME NOT NULL,
        KEY account_audit_created (created_at),
        KEY account_audit_target (target_user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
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
    $db->exec("CREATE TABLE IF NOT EXISTS password_resets (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL,
        expires_at DATETIME NOT NULL,
        used_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY password_resets_token (token_hash),
        KEY password_resets_user (user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS plan_seats (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        owner_user_id BIGINT UNSIGNED NOT NULL,
        member_user_id BIGINT UNSIGNED NULL,
        invite_email VARCHAR(254) NOT NULL,
        token_hash CHAR(64) NULL,
        status ENUM('invited','active','removed','left','cancelled','expired','ended') NOT NULL DEFAULT 'invited',
        expires_at DATETIME NULL,
        accepted_at DATETIME NULL,
        removed_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY plan_seats_token (token_hash),
        KEY plan_seats_owner (owner_user_id, status),
        KEY plan_seats_member (member_user_id, status),
        KEY plan_seats_email (invite_email, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS seat_audit (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        seat_id BIGINT UNSIGNED NULL,
        owner_user_id BIGINT UNSIGNED NOT NULL,
        actor VARCHAR(64) NOT NULL,
        event VARCHAR(64) NOT NULL,
        detail VARCHAR(500) NULL,
        created_at DATETIME NOT NULL,
        KEY seat_audit_owner (owner_user_id, created_at)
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
    // Privacy-light presence for admin live stats: hashed random visitor id
    // only, no IP address / user-agent stored. Rows pruned after 1 day.
    $db->exec("CREATE TABLE IF NOT EXISTS presence_sessions (
        session_hash CHAR(64) NOT NULL PRIMARY KEY,
        user_id BIGINT UNSIGNED NULL,
        page VARCHAR(128) NULL,
        first_seen_at DATETIME NOT NULL,
        last_seen_at DATETIME NOT NULL,
        KEY presence_last_seen (last_seen_at),
        KEY presence_user (user_id, last_seen_at)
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
    // Renewals, plus first upgrade invoice so free-earned points discount it too.
    if (!in_array($invoice['billing_reason'] ?? '', ['subscription_cycle', 'subscription_create'], true)) { return; }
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
    // Family/Business seats follow the owner: renewal extends members,
    // downgrade trims excess seats, plan end revokes members + peers.
    sync_owner_seats($db, $userId, 'stripe');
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
    if (($row['subscription_status'] ?? '') === 'seat') {
        respond(403, [
            'error' => 'You are on someone else\'s plan, so you cannot cancel it. Only the plan owner can. You can leave your seat in Your people.',
            'subscription' => subscription_state_payload($row),
            'user' => current_user(),
        ]);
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
    sync_owner_seats($db, (int)$user['id'], 'owner:' . $user['id']);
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
                // Full refund ends access for the owner and every seat.
                $refunded = $object['amount_refunded'] ?? null;
                $charged = $object['amount'] ?? null;
                if (is_int($refunded) && is_int($charged) && $charged > 0 && $refunded >= $charged) {
                    $refundUserId = user_id_for_customer($db, $object['customer'] ?? null, $object['metadata'] ?? null);
                    if ($refundUserId !== null) {
                        $deactivate = $db->prepare(
                            "UPDATE users SET membership = 'free', subscription_status = 'refunded',
                             cancel_at_period_end = 0 WHERE id = ? AND subscription_status <> 'seat'"
                        );
                        $deactivate->execute([$refundUserId]);
                        revoke_user_vpn_peers($db, $refundUserId);
                        sync_owner_seats($db, $refundUserId, 'stripe:refund');
                    }
                }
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

function issue_session(int $userId, int $lifetimeHours = 12): void
{
    $lifetimeHours = max(1, min($lifetimeHours, 24 * 30));
    $db = database();
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $statement = $db->prepare(
        'INSERT INTO account_sessions (token_hash, user_id, created_at, last_seen_at, expires_at)
         VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? HOUR))'
    );
    $statement->execute([$hash, $userId, $lifetimeHours]);
    $db->exec('DELETE FROM account_sessions WHERE expires_at <= UTC_TIMESTAMP()');
    setcookie('zalovpn_session', $token, [
        'expires' => time() + $lifetimeHours * 3600,
        'path' => '/',
        'secure' => session_cookie_secure(),
        'httponly' => true,
        'samesite' => session_cookie_samesite(),
    ]);
}

// Jude's admin sign-in username (approved 2026-12-30). The password is set
// by Jude himself in the one-time setup form and stored only as a hash.
const ADMIN_USERNAME = 'zaloadmin1';

function ensure_admin_username_schema(PDO $db): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    $existing = [];
    foreach ($db->query("SHOW COLUMNS FROM users")->fetchAll() as $row) {
        $existing[$row['Field']] = true;
    }
    if (!isset($existing['username'])) {
        $db->exec("ALTER TABLE users ADD COLUMN username VARCHAR(64) NULL");
    }
    $indexes = [];
    foreach ($db->query("SHOW INDEX FROM users")->fetchAll() as $row) {
        $indexes[$row['Key_name']] = true;
    }
    if (!isset($indexes['users_username_unique'])) {
        $db->exec("ALTER TABLE users ADD UNIQUE KEY users_username_unique (username)");
    }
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

// ---- Usernames + admin team access -------------------------------------
// Every customer chooses a unique username at signup and can sign in with
// username OR email. The owner admin (zaloadmin1) adds team members by
// their existing username on the admin page; team members sign in to the
// admin page with their own username + own password.
// Roles: owner (full), admin (full except team management),
// support (view + ShamCash confirm only), viewer (stats only).

function normalize_username($value): string
{
    return is_string($value) ? strtolower(trim($value)) : '';
}

function username_error(string $username): ?string
{
    if (!preg_match('/^[a-z0-9_]{3,24}$/D', $username)) {
        return 'Username must be 3-24 characters: letters, numbers or underscore.';
    }
    $reserved = ['admin', 'zaloadmin1', 'zalovpn', 'zalo', 'support', 'owner',
        'team', 'system', 'root', 'help', 'billing', 'security', 'official'];
    if (in_array($username, $reserved, true)) {
        return 'That username is reserved. Choose another.';
    }
    return null;
}

function ensure_team_schema(PDO $db): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    ensure_admin_username_schema($db);
    $db->exec("CREATE TABLE IF NOT EXISTS team_members (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        team_role ENUM('admin','support','viewer') NOT NULL,
        added_by BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY team_members_user (user_id),
        KEY team_members_role (team_role)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS team_audit (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        actor_user_id BIGINT UNSIGNED NULL,
        target_user_id BIGINT UNSIGNED NULL,
        action VARCHAR(64) NOT NULL,
        detail VARCHAR(500) NULL,
        created_at DATETIME NOT NULL,
        KEY team_audit_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Username seat invites remember who they were sent to.
    $cols = [];
    foreach ($db->query("SHOW COLUMNS FROM plan_seats")->fetchAll() as $row) {
        $cols[$row['Field']] = true;
    }
    if (!isset($cols['invite_username'])) {
        $db->exec("ALTER TABLE plan_seats ADD COLUMN invite_username VARCHAR(64) NULL");
    }
}

function team_audit(PDO $db, ?int $actorId, ?int $targetId, string $action, string $detail = ''): void
{
    $stmt = $db->prepare(
        'INSERT INTO team_audit (actor_user_id, target_user_id, action, detail, created_at)
         VALUES (?, ?, ?, ?, UTC_TIMESTAMP())'
    );
    $stmt->execute([$actorId, $targetId, $action, substr($detail, 0, 500)]);
}

function handle_username_available(): void
{
    $username = normalize_username($_GET['username'] ?? null);
    $error = username_error($username);
    if ($error !== null) {
        respond(200, ['available' => false, 'message' => $error]);
    }
    $db = database();
    ensure_team_schema($db);
    $stmt = $db->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    $taken = (bool)$stmt->fetch();
    respond(200, [
        'available' => !$taken,
        'message' => $taken ? 'That username is taken.' : 'Username is available.',
    ]);
}

function team_member_payload(array $row): array
{
    return [
        'userId' => (int)$row['user_id'],
        'username' => $row['username'],
        'name' => $row['name'],
        'role' => $row['team_role'],
        'addedByUsername' => $row['added_by_username'] ?? null,
        'addedAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
        'lastLoginAt' => $row['last_login_at'] ?? null,
    ];
}

function team_list_payload(PDO $db): array
{
    $rows = $db->query(
        "SELECT t.*, u.username, u.name, u.last_login_at, a.username AS added_by_username
         FROM team_members t JOIN users u ON u.id = t.user_id
         LEFT JOIN users a ON a.id = t.added_by
         ORDER BY FIELD(t.team_role, 'admin','support','viewer'), u.username ASC"
    )->fetchAll();
    return array_map('team_member_payload', $rows);
}

function handle_admin_team_list(): void
{
    $actor = require_team(['admin', 'support', 'viewer']);
    $db = database();
    ensure_team_schema($db);
    $isOwner = ($actor['role'] ?? '') === 'admin';
    respond(200, [
        'teamRole' => $actor['teamRole'] ?? null,
        'isOwner' => $isOwner,
        // Only owner/admin see the full team list.
        'members' => ($isOwner || ($actor['teamRole'] ?? '') === 'admin')
            ? team_list_payload($db) : [],
    ]);
}

function handle_admin_team_search(): void
{
    require_signed_in_admin();
    $query = normalize_username($_GET['username'] ?? null);
    if (strlen($query) < 2) {
        respond(200, ['matches' => []]);
    }
    $db = database();
    ensure_team_schema($db);
    $stmt = $db->prepare(
        "SELECT username, name FROM users
         WHERE disabled = 0 AND role = 'user' AND username LIKE ?
         ORDER BY username ASC LIMIT 10"
    );
    $stmt->execute([$query . '%']);
    respond(200, ['matches' => $stmt->fetchAll()]);
}

function valid_team_role($role): ?string
{
    return is_string($role) && in_array($role, ['admin', 'support', 'viewer'], true)
        ? $role : null;
}

function handle_admin_team_add(array $payload): void
{
    $owner = require_signed_in_admin();
    $username = normalize_username($payload['username'] ?? null);
    $role = valid_team_role($payload['role'] ?? null);
    if ($role === null) {
        respond(400, ['error' => 'Choose a team role: Admin, Support or Viewer.']);
    }
    if (username_error($username) !== null && $username !== ADMIN_USERNAME) {
        respond(400, ['error' => 'Enter their exact username.']);
    }
    $db = database();
    ensure_team_schema($db);
    $stmt = $db->prepare(
        "SELECT * FROM users WHERE username = ? AND disabled = 0 LIMIT 1"
    );
    $stmt->execute([$username]);
    $target = $stmt->fetch();
    if (!$target) {
        respond(404, ['error' => 'No account with that username. They must create their account and username first.']);
    }
    if (($target['role'] ?? '') === 'admin') {
        respond(409, ['error' => 'That is the owner admin account.']);
    }
    $upsert = $db->prepare(
        "INSERT INTO team_members (user_id, team_role, added_by, created_at, updated_at)
         VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE team_role = VALUES(team_role),
            added_by = VALUES(added_by), updated_at = UTC_TIMESTAMP()"
    );
    $upsert->execute([(int)$target['id'], $role, (int)$owner['id']]);
    team_audit($db, (int)$owner['id'], (int)$target['id'], 'team_added',
        $username . ' as ' . $role . ' by ' . ($owner['username'] ?? 'owner'));
    respond(200, [
        'message' => '@' . $username . ' added to the team as ' . ucfirst($role)
            . '. They sign in on the admin page with their own username and password.',
        'members' => team_list_payload($db),
    ]);
}

function handle_admin_team_action(array $payload, string $path): void
{
    $owner = require_signed_in_admin();
    if (!preg_match('~^/api/admin/team/([0-9]+)/(role|remove)$~D', $path, $matches)) {
        respond(404, ['error' => 'Not found.']);
    }
    $targetId = (int)$matches[1];
    $db = database();
    ensure_team_schema($db);
    $stmt = $db->prepare(
        'SELECT t.*, u.username FROM team_members t JOIN users u ON u.id = t.user_id
         WHERE t.user_id = ? LIMIT 1'
    );
    $stmt->execute([$targetId]);
    $member = $stmt->fetch();
    if (!$member) {
        respond(404, ['error' => 'That person is not on the team.']);
    }
    if ($matches[2] === 'remove') {
        $del = $db->prepare('DELETE FROM team_members WHERE user_id = ?');
        $del->execute([$targetId]);
        team_audit($db, (int)$owner['id'], $targetId, 'team_removed',
            (string)$member['username'] . ' removed by ' . ($owner['username'] ?? 'owner'));
        respond(200, [
            'message' => '@' . $member['username'] . ' removed from the team. Admin access ends now.',
            'members' => team_list_payload($db),
        ]);
    }
    $role = valid_team_role($payload['role'] ?? null);
    if ($role === null) {
        respond(400, ['error' => 'Choose a team role: Admin, Support or Viewer.']);
    }
    $upd = $db->prepare(
        'UPDATE team_members SET team_role = ?, updated_at = UTC_TIMESTAMP() WHERE user_id = ?'
    );
    $upd->execute([$role, $targetId]);
    team_audit($db, (int)$owner['id'], $targetId, 'team_role_changed',
        (string)$member['username'] . ' ' . $member['team_role'] . ' -> ' . $role);
    respond(200, [
        'message' => '@' . $member['username'] . ' is now ' . ucfirst($role) . '.',
        'members' => team_list_payload($db),
    ]);
}

function handle_admin_team_audit(): void
{
    require_team(['admin']);
    $db = database();
    ensure_team_schema($db);
    $rows = $db->query(
        "SELECT a.action, a.detail, a.created_at,
                actor.username AS actor_username, target.username AS target_username
         FROM team_audit a
         LEFT JOIN users actor ON actor.id = a.actor_user_id
         LEFT JOIN users target ON target.id = a.target_user_id
         ORDER BY a.id DESC LIMIT 100"
    )->fetchAll();
    respond(200, ['changes' => array_map(static fn(array $row): array => [
        'actorUsername' => $row['actor_username'],
        'targetUsername' => $row['target_username'],
        'action' => $row['action'],
        'detail' => $row['detail'],
        'createdAt' => $row['created_at'],
    ], $rows)]);
}


function handle_login(array $payload, bool $adminOnly = false): void
{
    // Admin sign-in: username + own password (owner or team member).
    // Member sign-in: username OR email + password.
    $username = is_string($payload['username'] ?? null)
        ? strtolower(trim($payload['username'])) : '';
    $email = is_string($payload['email'] ?? null) ? strtolower(trim($payload['email'])) : '';
    $identifier = is_string($payload['identifier'] ?? null)
        ? strtolower(trim($payload['identifier'])) : '';
    if ($identifier !== '') {
        if (str_contains($identifier, '@')) { $email = $identifier; }
        else { $username = $identifier; }
    }
    if (!$adminOnly && $email !== '' && !str_contains($email, '@')) {
        $username = $email;
        $email = '';
    }
    $password = is_string($payload['password'] ?? null) ? $payload['password'] : '';
    if ($adminOnly) {
        if ($username === '' || strlen($username) > 64 || strlen($password) > 72) {
            respond(400, ['error' => 'Enter your admin username and password.']);
        }
        // Throttling key reuses the login_attempts.email column.
        $email = 'admin:' . $username;
    } elseif (($email === '' && $username === '') || strlen($email) > 254
        || strlen($username) > 64 || strlen($password) > 72) {
        respond(400, ['error' => 'Enter your username or email and password.']);
    }
    if (!$adminOnly && $email === '') {
        // Throttling key reuses the login_attempts.email column.
        $email = 'user:' . $username;
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    if (!is_string($ip) || strlen($ip) > 45) {
        $ip = 'unknown';
    }
    $db = database();
    ensure_billing_schema($db);
    ensure_team_schema($db);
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

        if ($adminOnly) {
            $find = $db->prepare(
                "SELECT users.*, team_members.team_role FROM users
                 LEFT JOIN team_members ON team_members.user_id = users.id
                 WHERE users.username = ? AND users.disabled = 0
                   AND (users.role = 'admin' OR team_members.user_id IS NOT NULL)
                 LIMIT 1"
            );
            $find->execute([$username]);
            $user = $find->fetch();
            if (!$user && $username === ADMIN_USERNAME) {
                // Admin created before usernames existed: claim the username
                // on first correct sign-in instead of locking Jude out.
                $legacy = $db->prepare(
                    "SELECT * FROM users WHERE role = 'admin' AND disabled = 0
                     AND (username IS NULL OR username = '') LIMIT 1"
                );
                $legacy->execute();
                $user = $legacy->fetch();
            }
        } else {
            if (str_starts_with($email, 'user:')) {
                $find = $db->prepare(
                    "SELECT users.*, team_members.team_role FROM users
                     LEFT JOIN team_members ON team_members.user_id = users.id
                     WHERE users.username = ? AND users.disabled = 0 LIMIT 1"
                );
                $find->execute([$username]);
            } else {
                $find = $db->prepare(
                    "SELECT users.*, team_members.team_role FROM users
                     LEFT JOIN team_members ON team_members.user_id = users.id
                     WHERE users.email = ? AND users.disabled = 0 LIMIT 1"
                );
                $find->execute([$email]);
            }
            $user = $find->fetch();
        }
        // Same password check and throttling for both; a correct member
        // password never gets an admin session here.
        $valid = $user && password_verify($password, $user['password_hash'])
            && (!$adminOnly || $user['role'] === 'admin' || !empty($user['team_role']));
        if (!$valid) {
            $count = (int)$row['attempt_count'] + 1;
            $failed = $db->prepare(
                'UPDATE login_attempts SET attempt_count = ?, window_started_at = UTC_TIMESTAMP(),
                 blocked_until = IF(? >= 8, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE), NULL)
                 WHERE ip_address = ? AND email = ?'
            );
            $failed->execute([$count, $count, $ip, $email]);
            $db->commit();
            respond(401, ['error' => $adminOnly
                ? 'Username or password is incorrect, or this username is not on the team.'
                : 'Username/email or password is incorrect.']);
        }

        $user = expire_account_controls($db, $user);
        if (suspension_active($user)) {
            $clear = $db->prepare('DELETE FROM login_attempts WHERE ip_address = ? AND email = ?');
            $clear->execute([$ip, $email]);
            $sessions = $db->prepare('DELETE FROM account_sessions WHERE user_id = ?');
            $sessions->execute([(int)$user['id']]);
            $db->commit();
            respond(403, ['error' => suspension_message($user), 'suspended' => true]);
        }
        $clear = $db->prepare('DELETE FROM login_attempts WHERE ip_address = ? AND email = ?');
        $clear->execute([$ip, $email]);
        if ($adminOnly && empty($user['username'])) {
            $claim = $db->prepare('UPDATE users SET username = ? WHERE id = ?');
            $claim->execute([ADMIN_USERNAME, $user['id']]);
            $user['username'] = ADMIN_USERNAME;
        }
        $update = $db->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = ?');
        $update->execute([$user['id']]);
        $db->commit();
        // "Stay signed in" (admin page checkbox): 30 days on Jude's own phone
        // instead of signing in every visit. Default stays 12 hours.
        $remember = $adminOnly && ($payload['remember'] ?? null) === true;
        issue_session((int)$user['id'], $remember ? 24 * 30 : 12);
        $reload = $db->prepare(
            'SELECT users.*, team_members.team_role FROM users
             LEFT JOIN team_members ON team_members.user_id = users.id
             WHERE users.id = ? LIMIT 1'
        );
        $reload->execute([$user['id']]);
        respond(200, ['user' => public_user($reload->fetch())]);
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
    $username = normalize_username($payload['username'] ?? null);
    $usernameError = username_error($username);
    if ($usernameError !== null) {
        respond(400, ['error' => $usernameError]);
    }
    $db = database();
    ensure_team_schema($db);
    if (!setup_is_complete($db)) {
        respond(503, ['error' => 'The account service is being set up. Try again later.']);
    }
    $name = trim(preg_replace('/\s+/u', ' ', $payload['name']));
    $email = strtolower(trim($payload['email']));
    try {
        $statement = $db->prepare(
            "INSERT INTO users (name, email, username, password_hash, role, created_at)
             VALUES (?, ?, ?, ?, 'user', UTC_TIMESTAMP())"
        );
        $statement->execute([$name, $email, $username, password_hash($payload['password'], PASSWORD_DEFAULT)]);
    } catch (PDOException $error) {
        if ($error->getCode() === '23000') {
            respond(409, ['error' => 'That email or username is already in use.']);
        }
        throw $error;
    }
    $userId = (int)$db->lastInsertId();
    issue_session($userId);
    $find = $db->prepare('SELECT * FROM users WHERE id = ?');
    $find->execute([$userId]);
    respond(201, ['user' => public_user($find->fetch())]);
}


function app_origin_url(): string
{
    global $config;
    $origin = $config['app_origin'] ?? '';
    if (is_string($origin) && preg_match('~^https://[^/]+$~D', $origin)) {
        return $origin;
    }
    return 'https://zalovpn.com';
}

// Customer-facing origin: reset links must land on zalovpn.com, never on
// the backend/free domain.
function site_origin_url(): string
{
    global $config;
    $origin = $config['site_origin'] ?? 'https://zalovpn.com';
    if (is_string($origin) && preg_match('~^https://[^/]+$~D', $origin)) {
        return $origin;
    }
    return 'https://zalovpn.com';
}

// Create a one-hour, single-use reset token (hashed in DB) and email the
// link. Returns true only if mail() accepted it. NOTE: sending needs a
// working support@zalovpn.com mailbox/SMTP — free hosts often disable
// mail(), in which case this returns false and no email arrives.
function send_password_reset_link(PDO $db, array $user): bool
{
    // Invalidate older unused links so only the newest works.
    $db->prepare('UPDATE password_resets SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL')
        ->execute([$user['id']]);
    $token = bin2hex(random_bytes(32));
    $db->prepare(
        'INSERT INTO password_resets (user_id, token_hash, expires_at, created_at)
         VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), UTC_TIMESTAMP())'
    )->execute([$user['id'], hash('sha256', $token)]);
    $link = site_origin_url() . '/vpn/account.html?reset=' . $token;
    $from = mail_from_address();
    $subject = 'Reset your Zalo VPN password';
    $text = "Hi {$user['name']},\n\n"
        . "Someone asked to reset the password for your Zalo VPN account.\n"
        . "Open this link within one hour to choose a new password:\n\n$link\n\n"
        . "The link works once. Resetting signs you out on every device.\n"
        . "If this was not you, ignore this email — your password stays the same.\n\n"
        . "Zalo VPN · support@zalovpn.com\n";
    $headers = "From: Zalo VPN <$from>\r\nReply-To: $from\r\n"
        . "Content-Type: text/plain; charset=utf-8\r\n";
    $sent = mail($user['email'], $subject, $text, $headers);
    if (!$sent) {
        error_log('Zalo VPN password reset email could not be sent (mail/SMTP not configured?).');
    }
    return $sent;
}

function handle_password_reset_request(array $payload): void
{
    // Always the same response, whether or not the account exists, so this
    // endpoint cannot be used to discover registered emails.
    $generic = ['message' => 'If an account exists for that email, a reset link is on its way. It works for one hour.'];
    $email = is_string($payload['email'] ?? null) ? strtolower(trim($payload['email'])) : '';
    if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond(200, $generic);
    }
    $db = database();
    ensure_billing_schema($db);
    $find = $db->prepare('SELECT id, name, email FROM users WHERE email = ? AND disabled = 0 LIMIT 1');
    $find->execute([$email]);
    $user = $find->fetch();
    if (!$user) {
        respond(200, $generic);
    }
    // Rate limit: at most 3 reset emails per account per hour.
    $recent = $db->prepare(
        'SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)'
    );
    $recent->execute([$user['id']]);
    if ((int)$recent->fetchColumn() >= 3) {
        respond(200, $generic);
    }
    send_password_reset_link($db, $user);
    respond(200, $generic);
}

function handle_password_reset_complete(array $payload): void
{
    $token = is_string($payload['token'] ?? null) ? $payload['token'] : '';
    $password = is_string($payload['password'] ?? null) ? $payload['password'] : '';
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
        respond(400, ['error' => 'This reset link is invalid. Request a new one.']);
    }
    if (strlen($password) < 12 || strlen($password) > 72) {
        respond(400, ['error' => 'Password must be 12–72 characters.']);
    }
    $db = database();
    ensure_billing_schema($db);
    $db->beginTransaction();
    try {
        $find = $db->prepare(
            'SELECT id, user_id FROM password_resets
             WHERE token_hash = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP() FOR UPDATE'
        );
        $find->execute([hash('sha256', $token)]);
        $reset = $find->fetch();
        if (!$reset) {
            $db->rollBack();
            respond(400, ['error' => 'This reset link has expired or was already used. Request a new one.']);
        }
        $update = $db->prepare('UPDATE users SET password_hash = ? WHERE id = ? AND disabled = 0');
        $update->execute([password_hash($password, PASSWORD_DEFAULT), $reset['user_id']]);
        $used = $db->prepare('UPDATE password_resets SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL');
        $used->execute([$reset['user_id']]);
        // Sign out every device after a reset.
        $sessions = $db->prepare('DELETE FROM account_sessions WHERE user_id = ?');
        $sessions->execute([$reset['user_id']]);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
    respond(200, ['message' => 'Password updated. Sign in with your new password.']);
}

function handle_change_password(array $payload): void
{
    $user = current_user();
    if (!$user) {
        respond(401, ['error' => 'Sign in to continue.']);
    }
    $current = is_string($payload['currentPassword'] ?? null) ? $payload['currentPassword'] : '';
    $new = is_string($payload['newPassword'] ?? null) ? $payload['newPassword'] : '';
    if (strlen($new) < 12 || strlen($new) > 72) {
        respond(400, ['error' => 'New password must be 12–72 characters.']);
    }
    if (hash_equals($current, $new)) {
        respond(400, ['error' => 'New password must be different from your current password.']);
    }
    $db = database();
    $find = $db->prepare('SELECT password_hash FROM users WHERE id = ? AND disabled = 0 LIMIT 1');
    $find->execute([$user['id']]);
    $hash = $find->fetchColumn();
    if (!is_string($hash) || !password_verify($current, $hash)) {
        respond(401, ['error' => 'Current password is incorrect.']);
    }
    $update = $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
    $update->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
    // Keep this session, sign out other devices.
    $token = ($_COOKIE['zalovpn_session'] ?? '') ?? '';
    if (is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)) {
        $sessions = $db->prepare('DELETE FROM account_sessions WHERE user_id = ? AND token_hash <> ?');
        $sessions->execute([$user['id'], hash('sha256', $token)]);
    }
    respond(200, ['message' => 'Password changed. Other devices have been signed out.']);
}

function handle_admin_setup(array $payload): void
{
    global $config;
    require_admin_ip();
    // Throttle setup-key guessing with the same login_attempts table
    // (8 failures from one IP = 15-minute block), before checking the key.
    $setupIp = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    if (!is_string($setupIp) || strlen($setupIp) > 45) { $setupIp = 'unknown'; }
    $setupDb = database();
    $setupDb->prepare(
        'INSERT INTO login_attempts (ip_address, email, attempt_count, window_started_at)
         VALUES (?, ?, 0, UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE ip_address = VALUES(ip_address)'
    )->execute([$setupIp, 'setup-admin@zalovpn.local']);
    $setupAttempt = $setupDb->prepare(
        'SELECT attempt_count, blocked_until FROM login_attempts WHERE ip_address = ? AND email = ?'
    );
    $setupAttempt->execute([$setupIp, 'setup-admin@zalovpn.local']);
    $setupRow = $setupAttempt->fetch();
    if ($setupRow && $setupRow['blocked_until'] !== null
        && strtotime($setupRow['blocked_until'] . ' UTC') > time()) {
        respond(429, ['error' => 'Too many setup attempts. Try again in 15 minutes.']);
    }
    $expectedKey = $config['setup_key'] ?? '';
    $providedKey = $payload['setupKey'] ?? '';
    if (!is_string($expectedKey) || strlen($expectedKey) < 32
        || strpos($expectedKey, 'REPLACE_') === 0
        || !is_string($providedKey) || !hash_equals($expectedKey, $providedKey)) {
        $setupCount = (int)($setupRow['attempt_count'] ?? 0) + 1;
        $setupDb->prepare(
            'UPDATE login_attempts SET attempt_count = ?, window_started_at = UTC_TIMESTAMP(),
             blocked_until = IF(? >= 8, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE), NULL)
             WHERE ip_address = ? AND email = ?'
        )->execute([$setupCount, $setupCount, $setupIp, 'setup-admin@zalovpn.local']);
        respond(403, ['error' => 'Setup key is incorrect or has not been configured.']);
    }
    $setupDb->prepare('DELETE FROM login_attempts WHERE ip_address = ? AND email = ?')
        ->execute([$setupIp, 'setup-admin@zalovpn.local']);
    $error = valid_account_fields($payload['name'] ?? null, $payload['email'] ?? null, $payload['password'] ?? null, true);
    if ($error !== null) {
        respond(400, ['error' => $error]);
    }
    $username = is_string($payload['username'] ?? null)
        ? strtolower(trim($payload['username'])) : '';
    if ($username !== ADMIN_USERNAME) {
        respond(400, ['error' => 'Admin username must be ' . ADMIN_USERNAME . '.']);
    }
    ensure_admin_username_schema($setupDb);
    $db = database();
    $db->beginTransaction();
    try {
        $state = $db->query("SELECT meta_value FROM app_meta WHERE meta_key = 'setup_complete' FOR UPDATE");
        if ((string)$state->fetchColumn() === '1') {
            $db->rollBack();
            respond(409, ['error' => 'Admin setup has already been completed.']);
        }
        $statement = $db->prepare(
            "INSERT INTO users (name, email, username, password_hash, role, created_at)
             VALUES (?, ?, ?, ?, 'admin', UTC_TIMESTAMP())"
        );
        $statement->execute([
            trim(preg_replace('/\s+/u', ' ', $payload['name'])),
            strtolower(trim($payload['email'])),
            ADMIN_USERNAME,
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
            respond(409, ['error' => 'That email or username is already in use.']);
        }
        throw $error;
    }
    issue_session($userId);
    $find = $db->prepare('SELECT * FROM users WHERE id = ?');
    $find->execute([$userId]);
    respond(201, ['user' => public_user($find->fetch())]);
}


// ---- Live presence + admin live stats (vpn/admin-live.html) ----
// Heartbeat from preview/account pages every ~30s. Signed-in users are
// linked by account id; anonymous visitors by a hashed random browser id.
// No IP address or user-agent is stored.
function handle_presence(array $payload): void
{
    $visitorId = $payload['visitorId'] ?? null;
    if (!is_string($visitorId) || !preg_match('/^[a-f0-9]{32,64}$/D', $visitorId)) {
        respond(400, ['error' => 'Invalid visitor id.']);
    }
    $page = $payload['page'] ?? null;
    $page = is_string($page) ? substr(preg_replace('/[^A-Za-z0-9\/._-]/', '', $page), 0, 128) : null;
    $user = current_user();
    $db = database();
    ensure_billing_schema($db);
    $stmt = $db->prepare(
        'INSERT INTO presence_sessions (session_hash, user_id, page, first_seen_at, last_seen_at)
         VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), page = VALUES(page), last_seen_at = UTC_TIMESTAMP()'
    );
    $stmt->execute([hash('sha256', $visitorId), $user['id'] ?? null, $page]);
    // Prune old presence rows (cheap, indexed by last_seen_at).
    $db->exec("DELETE FROM presence_sessions WHERE last_seen_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)");
    respond(200, ['ok' => true, 'signedIn' => $user !== null]);
}

function handle_admin_stats(): void
{
    $actor = require_team(['admin', 'support', 'viewer']);
    $db = database();
    ensure_billing_schema($db);
    ensure_vpn_schema($db);
    ensure_shamcash_schema($db);
    $one = static function (string $sql) use ($db): int {
        return (int)$db->query($sql)->fetchColumn();
    };
    $visitorsOnline = $one("SELECT COUNT(*) FROM presence_sessions WHERE last_seen_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)");
    $signedInOnline = $one("SELECT COUNT(DISTINCT user_id) FROM presence_sessions WHERE user_id IS NOT NULL AND last_seen_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)");
    $totalUsers = $one("SELECT COUNT(*) FROM users WHERE disabled = 0");
    $paidOwners = $db->query(
        "SELECT plan, plan_interval, COUNT(*) AS n FROM users
         WHERE disabled = 0 AND membership = 'premium' AND subscription_status IN ('active','trialing')
         GROUP BY plan, plan_interval"
    )->fetchAll();
    $catalog = plan_catalog();
    $byPlan = ['singular' => 0, 'family' => 0, 'business' => 0];
    $mrrCents = 0.0;
    $paidCount = 0;
    foreach ($paidOwners as $row) {
        $plan = (string)($row['plan'] ?? '');
        $interval = ($row['plan_interval'] ?? '') === 'annual' ? 'annual' : 'monthly';
        $n = (int)$row['n'];
        if (isset($byPlan[$plan])) { $byPlan[$plan] += $n; }
        $paidCount += $n;
        $amount = (int)($catalog[$plan][$interval]['amount'] ?? 0);
        $mrrCents += $n * ($interval === 'annual' ? $amount / 12 : $amount);
    }
    $seatMembers = $one("SELECT COUNT(*) FROM users WHERE disabled = 0 AND subscription_status = 'seat' AND membership = 'premium'");
    // Free upgrades (comp): premium access, zero revenue.
    $compOwners = $db->query(
        "SELECT plan, COUNT(*) AS n FROM users
         WHERE disabled = 0 AND membership = 'premium' AND subscription_status = 'comp'
           AND (free_grant_until IS NULL OR free_grant_until > UTC_TIMESTAMP())
         GROUP BY plan"
    )->fetchAll();
    $compCount = 0;
    foreach ($compOwners as $row) {
        if (isset($byPlan[(string)($row['plan'] ?? '')])) { $byPlan[(string)$row['plan']] += (int)$row['n']; }
        $compCount += (int)$row['n'];
    }
    $suspendedCount = $one("SELECT COUNT(*) FROM users WHERE disabled = 0 AND suspended_at IS NOT NULL AND (suspended_until IS NULL OR suspended_until > UTC_TIMESTAMP())");
    $premiumTotal = $paidCount + $seatMembers + $compCount;
    $points = $one("SELECT COALESCE(SUM(remaining_points),0) FROM points_lots WHERE remaining_points > 0 AND expires_at > UTC_TIMESTAMP()");
    $seatsUsed = $one("SELECT COUNT(*) FROM plan_seats WHERE status IN ('invited','active')");
    $seatCapacity = 0;
    foreach ($db->query("SELECT plan FROM users WHERE disabled = 0 AND membership = 'premium' AND subscription_status IN ('active','trialing','comp') AND plan IN ('family','business')")->fetchAll() as $row) {
        $seatCapacity += max(0, seat_capacity((string)$row['plan']) - 1);
    }
    // People list: every account with name/email/plan + live presence.
    $peopleRows = $db->query(
        "SELECT users.id, users.name, users.email, users.username, users.membership, users.role, users.plan,
                users.suspended_at, users.suspended_reason, users.suspended_until,
                users.plan_interval, users.subscription_status, users.created_at, users.last_login_at,
                (SELECT MAX(last_seen_at) FROM presence_sessions WHERE user_id = users.id) AS presence_at,
                (SELECT page FROM presence_sessions WHERE user_id = users.id ORDER BY last_seen_at DESC LIMIT 1) AS presence_page,
                (SELECT o.email FROM plan_seats s JOIN users o ON o.id = s.owner_user_id
                 WHERE s.member_user_id = users.id AND s.status = 'active' LIMIT 1) AS seat_owner_email
         FROM users WHERE users.disabled = 0
         ORDER BY (presence_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)) DESC,
                  COALESCE(presence_at, users.last_login_at, users.created_at) DESC
         LIMIT 500"
    )->fetchAll();
    $people = [];
    foreach ($peopleRows as $row) {
        $online = $row['presence_at'] !== null
            && strtotime($row['presence_at'] . ' UTC') >= time() - 300;
        $planLabel = 'Free';
        if (($row['subscription_status'] ?? '') === 'seat') {
            $planLabel = 'Seat member';
        } elseif (isset($byPlan[(string)($row['plan'] ?? '')])
            && in_array($row['subscription_status'] ?? '', ['active', 'trialing'], true)) {
            $planLabel = plan_display_name((string)$row['plan'])
                . ' (' . (($row['plan_interval'] ?? '') === 'annual' ? 'yearly' : 'monthly') . ')';
        } elseif (($row['subscription_status'] ?? '') === 'comp') {
            $planLabel = plan_display_name((string)($row['plan'] ?? '')) . ' (free upgrade)';
        } elseif (($row['membership'] ?? '') === 'premium') {
            $planLabel = 'Premium (manual)';
        }
        $people[] = [
            'id' => (int)$row['id'], 'name' => $row['name'], 'email' => $row['email'],
            'plan' => $planLabel, 'role' => $row['role'], 'online' => $online,
            'page' => $online ? $row['presence_page'] : null,
            'lastSeenAt' => $row['presence_at'] ?? $row['last_login_at'],
            'seatOwnerEmail' => $row['seat_owner_email'] ?? null,
            'createdAt' => $row['created_at'],
            'username' => $row['username'] ?? null,
            'suspended' => suspension_active($row),
            'suspendedReason' => $row['suspended_reason'] ?? null,
            'suspendedUntil' => $row['suspended_until'] ?? null,
        ];
    }
    $peerCounts = [];
    foreach ($db->query("SELECT server_id, COUNT(*) AS n FROM vpn_peers WHERE status = 'active' GROUP BY server_id")->fetchAll() as $row) {
        $peerCounts[(int)$row['server_id']] = (int)$row['n'];
    }
    $servers = [];
    foreach (vpn_server_rows($db, null, null) as $row) {
        $servers[] = [
            'slug' => $row['slug'], 'city' => $row['city'], 'country' => $row['country'],
            'status' => $row['_online'] ? 'online' : 'launching_soon',
            'activePeers' => $peerCounts[(int)$row['id']] ?? 0,
            'reportedPeers' => (int)$row['peer_count'], 'capacity' => (int)$row['capacity'],
            'loadPercent' => $row['_load_percent'], 'cpuLoad' => (float)$row['cpu_load'],
            'freeEligible' => !empty($row['free_eligible']),
            'lastReportAt' => $row['last_report_at'],
        ];
    }
    respond(200, [
        'generatedAt' => gmdate('Y-m-d H:i:s'),
        'visitorsOnline' => $visitorsOnline,
        'signedInOnline' => $signedInOnline,
        'anonymousOnline' => max(0, $visitorsOnline - $one("SELECT COUNT(*) FROM presence_sessions WHERE user_id IS NOT NULL AND last_seen_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)")),
        'totalUsers' => $totalUsers,
        'freeUsers' => max(0, $totalUsers - $premiumTotal),
        'paidUsers' => $paidCount,
        'freeGrantUsers' => $compCount,
        'suspendedUsers' => $suspendedCount,
        'seatMembers' => $seatMembers,
        'premiumTotal' => $premiumTotal,
        'byPlan' => $byPlan,
        'mrrCents' => (int)round($mrrCents),
        'arrCents' => (int)round($mrrCents * 12),
        'pointsOutstanding' => $points,
        'pointsValueCents' => $points, // 100 points = $1, so 1 point = 1 cent
        'pendingShamCash' => $one("SELECT COUNT(*) FROM shamcash_orders WHERE status IN ('pending','awaiting_review')"),
        'awaitingReviewShamCash' => $one("SELECT COUNT(*) FROM shamcash_orders WHERE status = 'awaiting_review'"),
        'seatsUsed' => $seatsUsed,
        'seatCapacity' => $seatCapacity,
        'newSignupsToday' => $one("SELECT COUNT(*) FROM users WHERE DATE(created_at) = UTC_DATE()"),
        'newSignups7d' => $one("SELECT COUNT(*) FROM users WHERE created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)"),
        'activePeers' => $one("SELECT COUNT(*) FROM vpn_peers WHERE status = 'active'"),
        'freePeers' => $one("SELECT COUNT(*) FROM vpn_peers WHERE status = 'active' AND speed_tier = 'free'"),
        'premiumPeers' => $one("SELECT COUNT(*) FROM vpn_peers WHERE status = 'active' AND speed_tier = 'premium'"),
        'servers' => $servers,
        // Viewer/Support see business score only: no people's accounts,
        // emails or private details.
        'people' => in_array($actor['teamRole'] ?? null, ['owner', 'admin'], true) ? $people : [],
        'teamRole' => $actor['teamRole'] ?? null,
    ]);
}

function handle_admin_users(): void
{
    require_team(['admin']);
    $db = database();
    ensure_billing_schema($db);
    ensure_team_schema($db);
    $statement = $db->query(
        'SELECT users.*,
            (SELECT COUNT(*) FROM account_sessions
             WHERE account_sessions.user_id = users.id
               AND account_sessions.expires_at > UTC_TIMESTAMP()) AS active_sessions,
            (SELECT COUNT(*) FROM plan_seats
             WHERE plan_seats.owner_user_id = users.id
               AND plan_seats.status IN (\'invited\', \'active\')) AS seats_taken,
            (SELECT o.email FROM plan_seats s JOIN users o ON o.id = s.owner_user_id
             WHERE s.member_user_id = users.id AND s.status = \'active\' LIMIT 1) AS seat_owner_email
         FROM users
         ORDER BY COALESCE(last_login_at, created_at) DESC, id DESC
         LIMIT 500'
    );
    $users = [];
    foreach ($statement->fetchAll() as $row) {
        $row = expire_account_controls($db, $row);
        $users[] = array_merge(public_user($row), [
            'activeSessions' => (int)$row['active_sessions'],
            'seatsUsed' => 1 + (int)($row['seats_taken'] ?? 0),
            'seatsTotal' => seat_capacity(is_string($row['plan'] ?? null) ? $row['plan'] : null),
            'seatOwnerEmail' => $row['seat_owner_email'] ?? null,
            'disabled' => (bool)$row['disabled'],
        ]);
    }
    respond(200, ['users' => $users]);
}

function handle_membership_audit(): void
{
    require_team(['admin']);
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
    $accountChanges = [];
    try {
        $stmt = database()->query(
            'SELECT audit.action, audit.detail, audit.created_at,
                    actor.email AS actor_email, actor.username AS actor_username,
                    target.email AS target_email, target.username AS target_username
             FROM account_audit AS audit
             LEFT JOIN users AS actor ON actor.id = audit.actor_user_id
             LEFT JOIN users AS target ON target.id = audit.target_user_id
             ORDER BY audit.id DESC LIMIT 100'
        );
        foreach ($stmt->fetchAll() as $row) {
            $accountChanges[] = [
                'actorEmail' => $row['actor_email'],
                'actorUsername' => $row['actor_username'] ?? null,
                'targetEmail' => $row['target_email'],
                'targetUsername' => $row['target_username'] ?? null,
                'action' => $row['action'],
                'detail' => $row['detail'],
                'changedAt' => $row['created_at'],
            ];
        }
    } catch (Throwable $ignored) {
        $accountChanges = [];
    }
    respond(200, ['changes' => $changes, 'accountChanges' => $accountChanges]);
}

function handle_membership_change(array $payload, string $path): void
{
    $admin = require_team(['admin']);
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
        if ($membership === 'free') {
            revoke_user_vpn_peers($db, (int)$target['id']);
        }
        sync_owner_seats($db, (int)$target['id'], 'team:' . ($admin['username'] ?? $admin['id']));
        $find->execute([(int)$matches[1]]);
        respond(200, ['user' => public_user($find->fetch())]);
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}



// POST /api/admin/users/{id}/suspend {reason, days?} — Owner/Admin only.
// days empty/0 = until unsuspended. Sessions + VPN peers revoked now.
function handle_admin_suspend(array $payload, string $path): void
{
    $actor = require_team(['admin']);
    if (!preg_match('~^/api/admin/users/([0-9]+)/suspend$~D', $path, $matches)) {
        respond(404, ['error' => 'Not found.']);
    }
    $reason = is_string($payload['reason'] ?? null) ? trim($payload['reason']) : '';
    if ($reason === '' || strlen($reason) > 500) {
        respond(400, ['error' => 'Write a reason for the suspension (the customer sees it).']);
    }
    $days = $payload['days'] ?? null;
    if ($days !== null && $days !== '' && (!is_numeric($days) || (int)$days < 0 || (int)$days > 3650)) {
        respond(400, ['error' => 'Days must be between 1 and 3650, or empty for until you unsuspend.']);
    }
    $days = ($days === null || $days === '') ? 0 : (int)$days;

    $db = database();
    ensure_billing_schema($db);
    ensure_team_schema($db);
    $db->beginTransaction();
    try {
        $find = $db->prepare('SELECT * FROM users WHERE id = ? FOR UPDATE');
        $find->execute([(int)$matches[1]]);
        $target = $find->fetch();
        if (!$target || (int)$target['disabled'] === 1) {
            $db->rollBack();
            respond(404, ['error' => 'That account does not exist or is disabled.']);
        }
        if (($target['role'] ?? '') === 'admin' || ($target['username'] ?? '') === ADMIN_USERNAME) {
            $db->rollBack();
            respond(403, ['error' => 'The owner account (zaloadmin1) cannot be suspended.']);
        }
        if ((int)$target['id'] === (int)$actor['id']) {
            $db->rollBack();
            respond(403, ['error' => 'You cannot suspend your own account.']);
        }
        $until = $days > 0 ? gmdate('Y-m-d H:i:s', time() + $days * 86400) : null;
        $db->prepare('UPDATE users SET suspended_at = UTC_TIMESTAMP(), suspended_reason = ?, suspended_until = ? WHERE id = ?')
            ->execute([$reason, $until, $target['id']]);
        $db->prepare('DELETE FROM account_sessions WHERE user_id = ?')->execute([(int)$target['id']]);
        account_audit($db, (int)$actor['id'], (int)$target['id'], 'suspended',
            $reason . ($days > 0 ? " ({$days} days, until {$until} UTC)" : ' (until unsuspended)'));
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $error;
    }
    revoke_user_vpn_peers($db, (int)$matches[1]);
    sync_owner_seats($db, (int)$matches[1], 'team:' . ($actor['username'] ?? $actor['id']));
    $find = $db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $find->execute([(int)$matches[1]]);
    respond(200, [
        'message' => 'Account suspended. They are signed out everywhere and cannot sign in, connect, or check out.',
        'user' => public_user($find->fetch()),
    ]);
}

// POST /api/admin/users/{id}/unsuspend — Owner/Admin only.
function handle_admin_unsuspend(array $payload, string $path): void
{
    $actor = require_team(['admin']);
    if (!preg_match('~^/api/admin/users/([0-9]+)/unsuspend$~D', $path, $matches)) {
        respond(404, ['error' => 'Not found.']);
    }
    $db = database();
    ensure_billing_schema($db);
    $find = $db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $find->execute([(int)$matches[1]]);
    $target = $find->fetch();
    if (!$target) {
        respond(404, ['error' => 'That account does not exist.']);
    }
    $db->prepare('UPDATE users SET suspended_at = NULL, suspended_reason = NULL, suspended_until = NULL WHERE id = ?')
        ->execute([(int)$target['id']]);
    account_audit($db, (int)$actor['id'], (int)$target['id'], 'unsuspended', 'Suspension removed by admin');
    sync_owner_seats($db, (int)$target['id'], 'team:' . ($actor['username'] ?? $actor['id']));
    $find->execute([(int)$matches[1]]);
    respond(200, [
        'message' => 'Account unsuspended. They can sign in again.',
        'user' => public_user($find->fetch()),
    ]);
}

// POST /api/admin/users/{id}/free-upgrade {plan, months} — Owner/Admin.
// Grant Singular/Family/Business free, no payment. months 1-36.
// POST /api/admin/users/{id}/free-downgrade — back to Free now.
function handle_admin_free_upgrade(array $payload, string $path): void
{
    $actor = require_team(['admin']);
    if (!preg_match('~^/api/admin/users/([0-9]+)/free-upgrade$~D', $path, $matches)) {
        respond(404, ['error' => 'Not found.']);
    }
    $plan = $payload['plan'] ?? null;
    $months = $payload['months'] ?? null;
    if (!is_string($plan) || !isset(plan_catalog()[$plan])) {
        respond(400, ['error' => 'Choose Singular, Family, or Business.']);
    }
    if (!is_numeric($months) || (int)$months < 1 || (int)$months > 36) {
        respond(400, ['error' => 'Months must be between 1 and 36.']);
    }
    $months = (int)$months;

    $db = database();
    ensure_billing_schema($db);
    ensure_team_schema($db);
    $db->beginTransaction();
    try {
        $find = $db->prepare('SELECT * FROM users WHERE id = ? FOR UPDATE');
        $find->execute([(int)$matches[1]]);
        $target = $find->fetch();
        if (!$target || (int)$target['disabled'] === 1) {
            $db->rollBack();
            respond(404, ['error' => 'That account does not exist or is disabled.']);
        }
        if (($target['role'] ?? '') === 'admin') {
            $db->rollBack();
            respond(403, ['error' => 'The owner account does not need a free upgrade.']);
        }
        $target = expire_account_controls($db, $target);
        if (in_array($target['subscription_status'] ?? '', ['active', 'trialing'], true)
            && ($target['membership'] ?? '') === 'premium') {
            $db->rollBack();
            respond(409, ['error' => 'They already have a paid plan. A free upgrade would overwrite it, so it was not applied.']);
        }
        if (($target['subscription_status'] ?? '') === 'seat') {
            $db->rollBack();
            respond(409, ['error' => 'They have Premium through a Family/Business seat. Remove them from that seat first, then grant their own free plan.']);
        }
        // Extend from current free-grant end if still running, else from now.
        $base = time();
        if (($target['subscription_status'] ?? '') === 'comp'
            && !empty($target['free_grant_until'])
            && strtotime($target['free_grant_until'] . ' UTC') > $base) {
            $base = strtotime($target['free_grant_until'] . ' UTC');
        }
        $until = gmdate('Y-m-d H:i:s', strtotime("+{$months} months", $base));
        $db->prepare(
            "UPDATE users SET membership = 'premium', plan = ?, plan_interval = 'monthly',
             subscription_status = 'comp', current_period_end = ?,
             cancel_at_period_end = 0, canceled_at = NULL,
             free_grant_plan = ?, free_grant_until = ?, free_grant_by = ?
             WHERE id = ?"
        )->execute([$plan, $until, $plan, $until, (int)$actor['id'], (int)$target['id']]);
        account_audit($db, (int)$actor['id'], (int)$target['id'], 'free_upgrade',
            plan_display_name($plan) . " free for {$months} month" . ($months === 1 ? '' : 's') . ", until {$until} UTC. No payment.");
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $error;
    }
    sync_owner_seats($db, (int)$matches[1], 'team:' . ($actor['username'] ?? $actor['id']));
    $find = $db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $find->execute([(int)$matches[1]]);
    respond(200, [
        'message' => plan_display_name($plan) . " granted free for {$months} month" . ($months === 1 ? '' : 's') . '. No payment taken.',
        'user' => public_user($find->fetch()),
    ]);
}

function handle_admin_free_downgrade(array $payload, string $path): void
{
    $actor = require_team(['admin']);
    if (!preg_match('~^/api/admin/users/([0-9]+)/free-downgrade$~D', $path, $matches)) {
        respond(404, ['error' => 'Not found.']);
    }
    $db = database();
    ensure_billing_schema($db);
    $db->beginTransaction();
    try {
        $find = $db->prepare('SELECT * FROM users WHERE id = ? FOR UPDATE');
        $find->execute([(int)$matches[1]]);
        $target = $find->fetch();
        if (!$target) {
            $db->rollBack();
            respond(404, ['error' => 'That account does not exist.']);
        }
        if (in_array($target['subscription_status'] ?? '', ['active', 'trialing'], true)
            && ($target['membership'] ?? '') === 'premium') {
            $db->rollBack();
            respond(409, ['error' => 'They have a paid plan, not a free upgrade. Paid plans end through subscription cancellation, not here.']);
        }
        if (($target['subscription_status'] ?? '') === 'seat') {
            $db->rollBack();
            respond(409, ['error' => 'Their Premium comes from a seat. The seat owner removes them, or they leave the seat.']);
        }
        $was = ($target['subscription_status'] ?? '') === 'comp'
            ? plan_display_name((string)($target['free_grant_plan'] ?? $target['plan'] ?? ''))
            : (($target['membership'] ?? '') === 'premium' ? 'Premium (manual)' : 'Free');
        $db->prepare(
            "UPDATE users SET membership = 'free', plan = NULL, plan_interval = NULL,
             subscription_status = 'comp_ended', current_period_end = NULL,
             cancel_at_period_end = 0, canceled_at = NULL,
             free_grant_plan = NULL, free_grant_until = NULL, free_grant_by = NULL
             WHERE id = ?"
        )->execute([(int)$target['id']]);
        account_audit($db, (int)$actor['id'], (int)$target['id'], 'free_downgrade',
            "Removed {$was}, back to Free");
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $error;
    }
    revoke_user_vpn_peers($db, (int)$matches[1]);
    sync_owner_seats($db, (int)$matches[1], 'team:' . ($actor['username'] ?? $actor['id']));
    $find = $db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $find->execute([(int)$matches[1]]);
    respond(200, [
        'message' => 'Back to Free. Premium access and seats ended.',
        'user' => public_user($find->fetch()),
    ]);
}



// POST /api/admin/users/{id}/reset-password — Owner/Admin only.
// Emails the customer a one-hour, single-use reset link. The admin never
// sees the link or any password. Audit-logged. Sending needs the
// support@zalovpn.com mailbox/SMTP; if mail fails we say so plainly.
function handle_admin_reset_password(array $payload, string $path): void
{
    $actor = require_team(['admin']);
    if (!preg_match('~^/api/admin/users/([0-9]+)/reset-password$~D', $path, $matches)) {
        respond(404, ['error' => 'Not found.']);
    }
    $db = database();
    ensure_billing_schema($db);
    $find = $db->prepare('SELECT id, name, email, username, role, disabled FROM users WHERE id = ? LIMIT 1');
    $find->execute([(int)$matches[1]]);
    $target = $find->fetch();
    if (!$target || (int)$target['disabled'] === 1) {
        respond(404, ['error' => 'That account does not exist or is disabled.']);
    }
    if (($target['role'] ?? '') === 'admin' || ($target['username'] ?? '') === ADMIN_USERNAME) {
        respond(403, ['error' => 'The owner password is reset only through the owner recovery flow, not this button.']);
    }
    $recent = $db->prepare(
        'SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)'
    );
    $recent->execute([$target['id']]);
    if ((int)$recent->fetchColumn() >= 3) {
        respond(429, ['error' => 'Three reset links were already sent to this account in the last hour. Wait before sending another.']);
    }
    $sent = send_password_reset_link($db, $target);
    account_audit($db, (int)$actor['id'], (int)$target['id'], 'password_reset_sent',
        $sent ? 'Reset link emailed (1 hour, single use)'
              : 'Reset link created but email could not be sent (support@ mailbox/SMTP not working yet)');
    respond(200, [
        'sent' => $sent,
        'message' => $sent
            ? 'Reset link emailed to ' . $target['email'] . '. It works once, for one hour.'
            : 'Reset link created, but the email could not be sent. Email sending needs the support@zalovpn.com mailbox/SMTP set up first — the customer will not receive it yet.',
    ]);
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
        $user = expire_account_controls($db, $user);
        if (suspension_active($user)) {
            respond(403, ['error' => suspension_message($user), 'suspended' => true]);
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
        $user = expire_account_controls($db, $user);
        if (suspension_active($user)) { $fail(); }
    }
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


function free_settings(): array
{
    global $config;
    $speed = $config['free']['speed_mbps'] ?? 10;
    $speed = is_numeric($speed) ? max(1, min(100, (int)$speed)) : 10;
    $slugs = $config['free']['server_slugs'] ?? 'frankfurt,london';
    if (is_array($slugs)) { $slugs = implode(',', $slugs); }
    $list = array_values(array_filter(array_map(
        static fn(string $v): string => trim($v),
        explode(',', is_string($slugs) ? $slugs : 'frankfurt,london')
    )));
    if ($list === []) { $list = ['frankfurt', 'london']; }
    $provider = $config['ads']['provider'] ?? null;
    $publisher = $config['ads']['publisher_id'] ?? null;
    $adsConfigured = is_string($provider) && $provider !== '' && strpos($provider, 'REPLACE_') !== 0
        && is_string($publisher) && $publisher !== '' && strpos($publisher, 'REPLACE_') !== 0;
    return [
        'speed_mbps' => $speed,
        'server_slugs' => $list,
        // No ad network is signed up yet: placeholders only until Jude
        // chooses one and fills provider + publisher ID in config.
        'ads_configured' => $adsConfigured,
        'ads_provider' => $adsConfigured ? $provider : null,
    ];
}

// Premium = active paid plan or active Family/Business seat. Everyone else
// with an account is Free: real connection, limited locations, speed cap,
// ads, daily free points (capped), no seats.
function user_tier(array $account): string
{
    $status = (string)($account['subscription_status'] ?? '');
    $active = ($account['membership'] ?? '') === 'premium'
        && in_array($status, ['active', 'trialing', 'seat', 'comp'], true)
        && !suspension_active($account)
        && seat_owner_is_active(array_merge($account, [
            'subscription_status' => $status === 'seat' ? 'active' : $status,
        ]));
    return $active ? 'premium' : 'free';
}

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
        free_eligible TINYINT(1) NOT NULL DEFAULT 0,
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
        speed_tier ENUM('free','premium') NOT NULL DEFAULT 'premium',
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
    // Columns for databases created before the free plan existed.
    foreach (['vpn_servers' => ['free_eligible' => 'TINYINT(1) NOT NULL DEFAULT 0'],
              'vpn_peers' => ['speed_tier' => "ENUM('free','premium') NOT NULL DEFAULT 'premium'"]] as $table => $cols) {
        $existingCols = [];
        foreach ($db->query("SHOW COLUMNS FROM $table")->fetchAll() as $col) { $existingCols[$col['Field']] = true; }
        foreach ($cols as $name => $definition) {
            if (!isset($existingCols[$name])) { $db->exec("ALTER TABLE $table ADD COLUMN $name $definition"); }
        }
    }
    $free = free_settings();
    $mark = $db->prepare('UPDATE vpn_servers SET free_eligible = ? WHERE slug = ?');
    foreach ($seed as $row) {
        $mark->execute([in_array($row[0], $free['server_slugs'], true) ? 1 : 0, $row[0]]);
    }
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
        'freeEligible' => !empty($row['free_eligible']),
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
    if (!empty($user['suspended'])) {
        respond(403, ['error' => suspension_message([
            'suspended_until' => $user['suspendedUntil'] ?? null,
            'suspended_reason' => $user['suspendedReason'] ?? null,
        ])]);
    }
    $db = database();
    ensure_billing_schema($db);
    ensure_vpn_schema($db);
    $stmt = $db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$user['id']]);
    $account = $stmt->fetch();
    if ($account && ($account['subscription_status'] ?? '') === 'seat') {
        // Lazy propagation if the owner's period ended (Sham Cash expiry).
        $ownerStmt = $db->prepare(
            "SELECT owner_user_id FROM plan_seats WHERE member_user_id = ? AND status = 'active' LIMIT 1"
        );
        $ownerStmt->execute([$user['id']]);
        $seatOwnerId = $ownerStmt->fetchColumn();
        if ($seatOwnerId) { sync_owner_seats($db, (int)$seatOwnerId); }
        $stmt->execute([$user['id']]);
        $account = $stmt->fetch();
    }
    if (!$account) {
        respond(401, ['error' => 'Sign in to connect.']);
    }
    $account = expire_account_controls($db, $account);
    if (suspension_active($account)) {
        revoke_user_vpn_peers($db, (int)$user['id']);
        respond(403, ['error' => suspension_message($account)]);
    }
    $tier = user_tier($account);
    $free = free_settings();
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
        if ($tier === 'free' && empty($server['free_eligible'])) {
            respond(403, ['error' => $server['city'] . ' is a Premium location. Free plan locations: '
                . implode(', ', $free['server_slugs']) . '. Upgrade for all 6 locations at full speed, no ads.']);
        }
        if (!$server['_online']) {
            respond(503, ['error' => $server['city'] . ' is launching soon and cannot accept connections yet.']);
        }
    } else {
        $eligibleRows = $tier === 'free'
            ? array_values(array_filter($rows, static fn(array $r): bool => !empty($r['free_eligible'])))
            : $rows;
        $server = best_vpn_server($eligibleRows);
        if ($server === null) {
            respond(503, ['error' => 'Servers are launching soon. No '
                . ($tier === 'free' ? 'free-plan ' : '') . 'location is online yet.']);
        }
    }

    // 1 device per person: one active peer per account. Re-requesting with
    // the same key returns the same peer (idempotent app retries).
    $existing = $db->prepare(
        "SELECT * FROM vpn_peers WHERE user_id = ? AND status = 'active' LIMIT 1"
    );
    $existing->execute([$user['id']]);
    $peer = $existing->fetch();
    if ($peer && $tier === 'free' && (int)$peer['server_id'] !== (int)$server['id']) {
        // Downgraded to Free while connected to a Premium-only location.
        revoke_user_vpn_peers($db, (int)$user['id']);
        $peer = null;
    }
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
            'INSERT INTO vpn_peers (user_id, server_id, device_name, public_key, preshared_key, tunnel_ip, speed_tier, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
        );
        try {
            $insert->execute([
                $user['id'], $server['id'],
                is_string($deviceName) ? substr($deviceName, 0, 64) : null,
                $publicKey, base64_encode(random_bytes(32)), $tunnelIp, $tier,
            ]);
        } catch (PDOException $error) {
            respond(409, ['error' => 'That device key is already registered. Generate a fresh keypair on the device.']);
        }
        $existing->execute([$user['id']]);
        $peer = $existing->fetch();
    }

    if ($peer && ($peer['speed_tier'] ?? 'premium') !== $tier) {
        $tierUpd = $db->prepare('UPDATE vpn_peers SET speed_tier = ? WHERE id = ?');
        $tierUpd->execute([$tier, $peer['id']]);
        $peer['speed_tier'] = $tier;
    }
    respond(200, [
        'tier' => $tier,
        'speedLimitMbps' => $tier === 'free' ? $free['speed_mbps'] : null,
        'ads' => $tier === 'free',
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
        "SELECT p.public_key, p.preshared_key, p.tunnel_ip, p.speed_tier
         FROM vpn_peers p JOIN vpn_servers s ON s.id = p.server_id
         WHERE s.slug = ? AND p.status = 'active'"
    );
    $stmt->execute([$slug]);
    $peers = array_map(static fn(array $row): array => [
        'publicKey' => $row['public_key'],
        'presharedKey' => $row['preshared_key'],
        'tunnelIp' => $row['tunnel_ip'],
        'speedTier' => $row['speed_tier'] ?? 'premium',
        'speedLimitMbps' => ($row['speed_tier'] ?? 'premium') === 'free' ? free_settings()['speed_mbps'] : null,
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



// ---- Family / Business plan seats --------------------------------------
// Buyer (owner) adds people on their account: Singular = 1 seat (owner),
// Family = 6 total, Business = 20 total, owner included. Each person has
// their own account and 1 device (1 WireGuard peer). Members inherit the
// owner's plan/period; points stay with the owner. Members cannot invite
// others or cancel the owner's plan.

function seat_capacity(?string $plan): int
{
    $catalog = plan_catalog();
    return isset($catalog[$plan]) ? (int)$catalog[$plan]['seats'] : 1;
}

function seat_owner_is_active(array $owner): bool
{
    if (($owner['membership'] ?? '') !== 'premium') { return false; }
    if (!in_array($owner['subscription_status'] ?? '', ['active', 'trialing', 'comp'], true)) { return false; }
    if (suspension_active($owner)) { return false; }
    $end = $owner['current_period_end'] ?? null;
    // Sham Cash has no auto-renew: a passed period end means access ended,
    // even though no webhook fires. Stripe cancel-at-period-end keeps
    // status active until period end, then subscription.deleted arrives.
    if (is_string($end) && $end !== '' && strtotime($end . ' UTC') <= time()) { return false; }
    return true;
}

function seat_audit(PDO $db, ?int $seatId, int $ownerId, string $actor, string $event, string $detail = ''): void
{
    $stmt = $db->prepare(
        'INSERT INTO seat_audit (seat_id, owner_user_id, actor, event, detail, created_at)
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())'
    );
    $stmt->execute([$seatId, $ownerId, $actor, $event, substr($detail, 0, 500)]);
}

function seat_expire_invites(PDO $db, ?int $ownerId = null): void
{
    $sql = "UPDATE plan_seats SET status = 'expired', token_hash = NULL, updated_at = UTC_TIMESTAMP()
            WHERE status = 'invited' AND expires_at <= UTC_TIMESTAMP()";
    if ($ownerId !== null) {
        $stmt = $db->prepare($sql . ' AND owner_user_id = ?');
        $stmt->execute([$ownerId]);
    } else {
        $db->exec($sql);
    }
}

// Seats used counts the owner + active members + pending (unexpired)
// invites, so the cap is a hard cap even before people accept.
function seat_used_count(PDO $db, int $ownerId): int
{
    seat_expire_invites($db, $ownerId);
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM plan_seats WHERE owner_user_id = ? AND status IN ('invited', 'active')"
    );
    $stmt->execute([$ownerId]);
    return 1 + (int)$stmt->fetchColumn();
}

function seat_downgrade_member(PDO $db, ?int $memberId): void
{
    if ($memberId === null) { return; }
    // Only touch accounts whose premium came from the seat; never strip a
    // member's own paid plan.
    $upd = $db->prepare(
        "UPDATE users SET membership = 'free', plan = NULL, plan_interval = NULL,
         subscription_status = 'seat_ended', current_period_end = NULL,
         cancel_at_period_end = 0, canceled_at = NULL
         WHERE id = ? AND subscription_status = 'seat'"
    );
    $upd->execute([$memberId]);
    revoke_user_vpn_peers($db, $memberId);
}

// Propagate owner state to seats: plan/period/cancel mirroring, downgrade
// trimming (newest invites cancelled first, then newest members removed),
// and full revocation when the owner's plan ends (subscription deleted,
// refund, Sham Cash period passed, admin removal, downgrade to Singular).
function sync_owner_seats(PDO $db, int $ownerId, string $actor = 'system'): void
{
    ensure_billing_schema($db);
    $stmt = $db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$ownerId]);
    $owner = $stmt->fetch();
    if (!$owner) { return; }
    seat_expire_invites($db, $ownerId);
    $capacity = seat_capacity(is_string($owner['plan'] ?? null) ? $owner['plan'] : null);
    $active = seat_owner_is_active($owner) && $capacity > 1;

    $seatsStmt = $db->prepare(
        "SELECT * FROM plan_seats WHERE owner_user_id = ? AND status IN ('invited', 'active')
         ORDER BY created_at ASC, id ASC"
    );
    $seatsStmt->execute([$ownerId]);
    $seats = $seatsStmt->fetchAll();

    if (!$active) {
        foreach ($seats as $seat) {
            $newStatus = $seat['status'] === 'active' ? 'ended' : 'cancelled';
            $upd = $db->prepare(
                'UPDATE plan_seats SET status = ?, token_hash = NULL, removed_at = UTC_TIMESTAMP(),
                 updated_at = UTC_TIMESTAMP() WHERE id = ?'
            );
            $upd->execute([$newStatus, $seat['id']]);
            if ($seat['status'] === 'active') {
                seat_downgrade_member($db, isset($seat['member_user_id']) ? (int)$seat['member_user_id'] : null);
            }
            seat_audit($db, (int)$seat['id'], $ownerId, $actor, 'seat_' . $newStatus, 'Owner plan no longer active');
        }
        return;
    }

    // Downgrade (e.g. Business -> Family): trim newest first, pending
    // invites before active members, until owner + seats fit the new cap.
    $excess = (1 + count($seats)) - $capacity;
    if ($excess > 0) {
        $newestFirst = array_reverse($seats);
        foreach (['invited', 'active'] as $trimStatus) {
            foreach ($newestFirst as $seat) {
                if ($excess <= 0) { break 2; }
                if ($seat['status'] !== $trimStatus) { continue; }
                $newStatus = $trimStatus === 'active' ? 'removed' : 'cancelled';
                $upd = $db->prepare(
                    'UPDATE plan_seats SET status = ?, token_hash = NULL, removed_at = UTC_TIMESTAMP(),
                     updated_at = UTC_TIMESTAMP() WHERE id = ?'
                );
                $upd->execute([$newStatus, $seat['id']]);
                if ($trimStatus === 'active') {
                    seat_downgrade_member($db, isset($seat['member_user_id']) ? (int)$seat['member_user_id'] : null);
                }
                seat_audit($db, (int)$seat['id'], $ownerId, $actor, 'seat_' . $newStatus, 'Plan downgrade seat limit');
                $excess--;
            }
        }
        $seatsStmt->execute([$ownerId]);
        $seats = $seatsStmt->fetchAll();
    }

    // Mirror owner plan/period/cancel state onto active members. Access
    // continues until period end when cancel-at-period-end is set; the
    // subscription.deleted webhook (or passed Sham Cash period) ends it.
    foreach ($seats as $seat) {
        if ($seat['status'] !== 'active' || empty($seat['member_user_id'])) { continue; }
        $upd = $db->prepare(
            "UPDATE users SET membership = 'premium', plan = ?, plan_interval = ?,
             subscription_status = 'seat', current_period_end = ?, cancel_at_period_end = ?
             WHERE id = ? AND subscription_status IN ('seat', 'seat_ended')"
        );
        $upd->execute([
            $owner['plan'], $owner['plan_interval'], $owner['current_period_end'],
            !empty($owner['cancel_at_period_end']) ? 1 : 0, (int)$seat['member_user_id'],
        ]);
    }
}

function public_seat(array $seat): array
{
    return [
        'id' => (int)$seat['id'],
        'email' => $seat['invite_email'],
        'name' => $seat['member_name'] ?? null,
        'username' => $seat['invite_username'] ?? ($seat['member_username'] ?? null),
        'status' => $seat['status'],
        'invitedAt' => $seat['created_at'],
        'expiresAt' => $seat['expires_at'] ?? null,
        'acceptedAt' => $seat['accepted_at'] ?? null,
    ];
}

function seat_state_payload(PDO $db, array $user): array
{
    ensure_billing_schema($db);
    ensure_team_schema($db);
    // Lazy propagation: a passed Sham Cash period / downgrade is applied
    // when the owner or a member next loads their account.
    sync_owner_seats($db, (int)$user['id']);
    $mySeatStmt = $db->prepare(
        "SELECT s.*, o.name AS owner_name, o.email AS owner_email, o.plan AS owner_plan
         FROM plan_seats s JOIN users o ON o.id = s.owner_user_id
         WHERE s.member_user_id = ? AND s.status = 'active' LIMIT 1"
    );
    $mySeatStmt->execute([$user['id']]);
    $mySeat = $mySeatStmt->fetch();
    if ($mySeat) {
        sync_owner_seats($db, (int)$mySeat['owner_user_id']);
        $mySeatStmt->execute([$user['id']]);
        $mySeat = $mySeatStmt->fetch() ?: null;
    }

    $stmt = $db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$user['id']]);
    $owner = $stmt->fetch() ?: [];
    $capacity = seat_capacity(is_string($owner['plan'] ?? null) ? $owner['plan'] : null);
    $canInvite = seat_owner_is_active($owner) && $capacity > 1 && !$mySeat;
    $seatsStmt = $db->prepare(
        "SELECT s.*, m.name AS member_name, m.username AS member_username FROM plan_seats s
         LEFT JOIN users m ON m.id = s.member_user_id
         WHERE s.owner_user_id = ? AND s.status IN ('invited', 'active')
         ORDER BY s.created_at ASC, s.id ASC"
    );
    $seatsStmt->execute([$user['id']]);
    $seats = array_map('public_seat', $seatsStmt->fetchAll());

    $message = null;
    if ($mySeat) {
        $message = 'You are on ' . ($mySeat['owner_name'] ?: $mySeat['owner_email']) . "'s "
            . plan_display_name($mySeat['owner_plan']) . ' plan. Points and billing stay with the plan owner.';
    } elseif (!seat_owner_is_active($owner)) {
        $message = 'Family Pack (6 people) and Business Pack (20 people) owners can add people here.';
    } elseif ($capacity <= 1) {
        $message = 'Singular is for 1 person. Upgrade to Family Pack or Business Pack to add people.';
    }
    $pendingStmt = $db->prepare(
        "SELECT s.id, s.expires_at, o.name AS owner_name, o.username AS owner_username, o.plan AS owner_plan
         FROM plan_seats s JOIN users o ON o.id = s.owner_user_id
         WHERE s.member_user_id = ? AND s.status = 'invited'
           AND (s.expires_at IS NULL OR s.expires_at > UTC_TIMESTAMP())
         ORDER BY s.created_at ASC"
    );
    $pendingStmt->execute([$user['id']]);
    $pendingInvites = array_map(static fn(array $row): array => [
        'id' => (int)$row['id'],
        'ownerName' => $row['owner_name'],
        'ownerUsername' => $row['owner_username'],
        'planName' => plan_display_name($row['owner_plan']),
        'expiresAt' => $row['expires_at'],
    ], $pendingStmt->fetchAll());
    return [
        'pendingInvites' => $pendingInvites,
        'plan' => $owner['plan'] ?? null,
        'planName' => plan_display_name(is_string($owner['plan'] ?? null) ? $owner['plan'] : null),
        'seatsTotal' => $capacity,
        'seatsUsed' => 1 + count($seats),
        'canInvite' => $canInvite,
        'message' => $message,
        'seats' => $seats,
        'mySeat' => $mySeat ? [
            'id' => (int)$mySeat['id'],
            'ownerName' => $mySeat['owner_name'],
            'ownerEmail' => $mySeat['owner_email'],
            'planName' => plan_display_name($mySeat['owner_plan']),
        ] : null,
    ];
}

function handle_seats_list(): void
{
    $user = current_user();
    if (!$user) { respond(401, ['error' => 'Sign in to see your people.']); }
    respond(200, ['seats' => seat_state_payload(database(), $user), 'user' => current_user()]);
}

function build_seat_invite_email(array $details): array
{
    $ownerName = trim((string)($details['owner_name'] ?? ''));
    $planName = (string)($details['plan_name'] ?? 'Zalo VPN plan');
    $acceptUrl = (string)($details['accept_url'] ?? 'https://zalovpn.com/account.html');
    $expires = (string)($details['expires'] ?? '7 days');
    $support = (string)($details['support_email'] ?? 'support@zalovpn.com');
    $origin = rtrim((string)($details['origin'] ?? 'https://zalovpn.com'), '/');
    if (!preg_match('~^https://[^/]+$~D', $origin)) { $origin = 'https://zalovpn.com'; }
    $who = $ownerName !== '' ? $ownerName : 'A Zalo VPN member';
    $subject = "You've been invited to a Zalo VPN " . $planName;
    $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $esc($subject) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#0b0c0f;font-family:Inter,-apple-system,\'Segoe UI\',Roboto,Arial,sans-serif;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#0b0c0f;padding:32px 16px;"><tr><td align="center">'
        . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#141519;border:1px solid #292a30;border-radius:20px;overflow:hidden;">'
        . '<tr><td style="padding:28px 32px 8px;text-align:center;">'
        . '<img src="' . $esc($origin . '/logo.png') . '" alt="Zalo VPN" width="72" height="72" style="display:block;margin:0 auto 10px;border:0;">'
        . '<div style="color:#f5f5f6;font-size:22px;font-weight:800;">Zalo VPN</div>'
        . '<div style="color:#ffb25c;font-size:11px;font-weight:800;letter-spacing:2px;text-transform:uppercase;margin-top:4px;">Fast &middot; Private &middot; Automatic</div>'
        . '</td></tr>'
        . '<tr><td style="padding:16px 32px 0;text-align:center;">'
        . '<h1 style="margin:0;color:#f5f5f6;font-size:26px;line-height:1.25;">You\'ve been invited to a Zalo VPN ' . $esc($planName) . '</h1>'
        . '<p style="margin:12px 0 0;color:#a4a6ad;font-size:15px;line-height:1.6;">' . $esc($who)
        . ' invited you to join their <strong style="color:#ffb25c;">Zalo VPN ' . $esc($planName) . '</strong>. '
        . 'Create your own account (or sign in) with this email address and accept — no payment needed. '
        . 'Your seat covers 1 device. This invite expires in ' . $esc($expires) . '.</p>'
        . '</td></tr>'
        . '<tr><td style="padding:24px 32px 30px;text-align:center;">'
        . '<a href="' . $esc($acceptUrl) . '" style="display:inline-block;padding:13px 28px;background:#ff922b;color:#241306;font-size:15px;font-weight:800;border-radius:999px;text-decoration:none;">Accept my seat</a>'
        . '<p style="margin:14px 0 0;color:#a4a6ad;font-size:13px;line-height:1.6;">Questions? Email <a href="mailto:' . $esc($support) . '" style="color:#ffb25c;">' . $esc($support) . '</a></p>'
        . '<p style="margin:22px 0 8px;color:#f5f5f6;font-size:13px;font-weight:800;">Follow Zalo VPN</p>'
        . '<a href="https://instagram.com/zalovpn" style="display:inline-block;margin:4px;padding:9px 16px;border:1px solid #3a3b42;border-radius:999px;color:#ffb25c;font-size:13px;font-weight:700;text-decoration:none;">Instagram</a>'
        . '<a href="https://x.com/zalovpn" style="display:inline-block;margin:4px;padding:9px 16px;border:1px solid #3a3b42;border-radius:999px;color:#ffb25c;font-size:13px;font-weight:700;text-decoration:none;">X</a>'
        . '<a href="https://facebook.com/profile.php?id=61597507685344" style="display:inline-block;margin:4px;padding:9px 16px;border:1px solid #3a3b42;border-radius:999px;color:#ffb25c;font-size:13px;font-weight:700;text-decoration:none;">Facebook</a>'
        . '<a href="https://youtube.com/@zalovpn" style="display:inline-block;margin:4px;padding:9px 16px;border:1px solid #3a3b42;border-radius:999px;color:#ffb25c;font-size:13px;font-weight:700;text-decoration:none;">YouTube</a>'
        . '<p style="margin:16px 0 0;color:#6f7178;font-size:11px;line-height:1.6;">You are receiving this because someone added this email to their Zalo VPN plan.<br>Made by Zalo</p>'
        . '</td></tr></table></td></tr></table></body></html>';
    $text = "ZALO VPN\nYou've been invited to a Zalo VPN " . $planName . "\n\n"
        . $who . ' invited you to join their Zalo VPN ' . $planName . ".\n"
        . "Create your own account (or sign in) with this email address and accept — no payment needed.\n"
        . 'Your seat covers 1 device. This invite expires in ' . $expires . ".\n\n"
        . 'Accept my seat: ' . $acceptUrl . "\n\n"
        . 'Questions? Email ' . $support . "\n\n"
        . "Follow Zalo VPN:\n- Instagram: https://instagram.com/zalovpn\n- X: https://x.com/zalovpn\n"
        . "- Facebook: https://facebook.com/profile.php?id=61597507685344\n- YouTube: https://youtube.com/@zalovpn\n\nMade by Zalo\n";
    return ['subject' => $subject, 'html' => $html, 'text' => $text];
}

function send_seat_invite_email(array $owner, string $inviteEmail, string $token): bool
{
    global $config;
    $origin = is_string($config['app_origin'] ?? null) ? rtrim($config['app_origin'], '/') : 'https://zalovpn.com';
    if (!preg_match('~^https://[^/]+$~D', $origin)) { $origin = 'https://zalovpn.com'; }
    $email = build_seat_invite_email([
        'owner_name' => (string)($owner['name'] ?? ''),
        'plan_name' => plan_display_name(is_string($owner['plan'] ?? null) ? $owner['plan'] : null),
        'accept_url' => $origin . '/account.html?seat=' . $token,
        'expires' => '7 days',
        'origin' => $origin,
        'support_email' => mail_from_address(),
    ]);
    $from = mail_from_address();
    $boundary = 'zalovpn_' . bin2hex(random_bytes(16));
    $headers = [
        'From: Zalo VPN <' . $from . '>',
        'Reply-To: ' . $from,
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        'X-Mailer: Zalo VPN',
    ];
    $body = '--' . $boundary . "\r\nContent-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($email['text']))
        . '--' . $boundary . "\r\nContent-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($email['html']))
        . '--' . $boundary . "--\r\n";
    $subjectHeader = '=?UTF-8?B?' . base64_encode($email['subject']) . '?=';
    return mail($inviteEmail, $subjectHeader, $body, implode("\r\n", $headers));
}

function handle_seat_invite(array $payload): void
{
    $user = current_user();
    if (!$user) { respond(401, ['error' => 'Sign in to add people.']); }
    $email = strtolower(trim((string)($payload['email'] ?? '')));
    $inviteUsername = normalize_username($payload['username'] ?? null);
    $dbEarly = database();
    ensure_team_schema($dbEarly);
    if ($inviteUsername !== '') {
        if (username_error($inviteUsername) !== null) {
            respond(400, ['error' => 'Enter their exact username.']);
        }
        $byUsername = $dbEarly->prepare(
            "SELECT * FROM users WHERE username = ? AND disabled = 0 AND role = 'user' LIMIT 1"
        );
        $byUsername->execute([$inviteUsername]);
        $found = $byUsername->fetch();
        if (!$found) {
            respond(404, ['error' => 'No account with that username. They must create their account first, or invite by email.']);
        }
        $email = strtolower((string)$found['email']);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        respond(400, ['error' => 'Enter a valid email address or username for the person you are adding.']);
    }
    if ($email === strtolower((string)$user['email'])) {
        respond(400, ['error' => 'That is your own email — your seat is already counted.']);
    }
    $db = database();
    ensure_billing_schema($db);
    sync_owner_seats($db, (int)$user['id']);
    $token = bin2hex(random_bytes(32));
    $owner = null;
    $seatId = null;
    $db->beginTransaction();
    try {
        $lock = $db->prepare('SELECT * FROM users WHERE id = ? FOR UPDATE');
        $lock->execute([$user['id']]);
        $owner = $lock->fetch();
        if (!$owner || !seat_owner_is_active($owner)) {
            $db->rollBack();
            respond(403, ['error' => 'Only an active Family Pack or Business Pack owner can add people.']);
        }
        $capacity = seat_capacity(is_string($owner['plan'] ?? null) ? $owner['plan'] : null);
        if ($capacity <= 1) {
            $db->rollBack();
            respond(403, ['error' => 'Singular is for 1 person. Upgrade to Family Pack or Business Pack to add people.']);
        }
        $mine = $db->prepare("SELECT id FROM plan_seats WHERE member_user_id = ? AND status = 'active' LIMIT 1");
        $mine->execute([$user['id']]);
        if ($mine->fetch()) {
            $db->rollBack();
            respond(403, ['error' => 'You are on someone else\'s plan, so you cannot add people. Only the plan owner can.']);
        }
        $dup = $db->prepare(
            "SELECT id, status FROM plan_seats WHERE owner_user_id = ? AND LOWER(invite_email) = ?
             AND status IN ('invited', 'active') LIMIT 1"
        );
        $dup->execute([$user['id'], $email]);
        if ($dup->fetch()) {
            $db->rollBack();
            respond(409, ['error' => 'That person is already invited or already has a seat on your plan.']);
        }
        $elsewhere = $db->prepare(
            "SELECT s.id FROM plan_seats s JOIN users m ON m.id = s.member_user_id
             WHERE s.status = 'active' AND LOWER(m.email) = ? LIMIT 1"
        );
        $elsewhere->execute([$email]);
        if ($elsewhere->fetch()) {
            $db->rollBack();
            respond(409, ['error' => 'That person already has a seat on another plan.']);
        }
        $invitee = $db->prepare('SELECT * FROM users WHERE LOWER(email) = ? LIMIT 1');
        $invitee->execute([$email]);
        $inviteeRow = $invitee->fetch();
        if ($inviteeRow && seat_owner_is_active($inviteeRow)) {
            $db->rollBack();
            respond(409, ['error' => 'That person already has their own active paid plan.']);
        }
        if (seat_used_count($db, (int)$user['id']) >= $capacity) {
            $db->rollBack();
            respond(409, ['error' => 'All ' . $capacity . ' seats are used (including pending invites). Remove someone first.']);
        }
        $insert = $db->prepare(
            "INSERT INTO plan_seats (owner_user_id, member_user_id, invite_email, invite_username, token_hash, status, expires_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 'invited', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())"
        );
        $insert->execute([$user['id'], $inviteeRow ? (int)$inviteeRow['id'] : null,
            $email, $inviteUsername !== '' ? $inviteUsername : null, hash('sha256', $token)]);
        $seatId = (int)$db->lastInsertId();
        seat_audit($db, $seatId, (int)$user['id'], 'owner:' . $user['id'], 'invited', $inviteUsername !== '' ? '@' . $inviteUsername : $email);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $error;
    }
    $sent = send_seat_invite_email($owner, $email, $token);
    respond(201, [
        'message' => $sent
            ? 'Invite sent to ' . $email . '. They accept with their own account — the seat is reserved for 7 days.'
            : 'Seat reserved for ' . $email . ', but the invite email could not be sent. Use Resend invite.',
        'emailSent' => $sent,
        'seats' => seat_state_payload($db, $user),
    ]);
}

function handle_seat_action(array $payload, string $path): void
{
    $user = current_user();
    if (!$user) { respond(401, ['error' => 'Sign in to manage your people.']); }
    if (!preg_match('~^/api/seats/([0-9]+)/(resend|cancel|remove)$~D', $path, $matches)) {
        respond(404, ['error' => 'Not found.']);
    }
    $seatId = (int)$matches[1];
    $action = $matches[2];
    $db = database();
    ensure_billing_schema($db);
    $stmt = $db->prepare('SELECT * FROM plan_seats WHERE id = ? AND owner_user_id = ? LIMIT 1');
    $stmt->execute([$seatId, $user['id']]);
    $seat = $stmt->fetch();
    if (!$seat) {
        respond(404, ['error' => 'That seat is not on your plan. Only the plan owner can manage seats.']);
    }
    if ($action === 'resend') {
        if ($seat['status'] !== 'invited') {
            respond(409, ['error' => 'Only a pending invite can be resent.']);
        }
        $ownerStmt = $db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $ownerStmt->execute([$user['id']]);
        $owner = $ownerStmt->fetch();
        if (!$owner || !seat_owner_is_active($owner) || seat_capacity($owner['plan'] ?? null) <= 1) {
            respond(403, ['error' => 'Your plan is not active, so invites cannot be resent.']);
        }
        $token = bin2hex(random_bytes(32));
        $upd = $db->prepare(
            "UPDATE plan_seats SET token_hash = ?, status = 'invited',
             expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY), updated_at = UTC_TIMESTAMP() WHERE id = ?"
        );
        $upd->execute([hash('sha256', $token), $seatId]);
        seat_audit($db, $seatId, (int)$user['id'], 'owner:' . $user['id'], 'invite_resent', (string)$seat['invite_email']);
        $sent = send_seat_invite_email($owner, (string)$seat['invite_email'], $token);
        respond(200, [
            'message' => $sent ? 'Invite resent to ' . $seat['invite_email'] . '.'
                : 'Invite renewed, but the email could not be sent. Try Resend again.',
            'emailSent' => $sent,
            'seats' => seat_state_payload($db, $user),
        ]);
    }
    if ($action === 'cancel') {
        if ($seat['status'] !== 'invited') {
            respond(409, ['error' => 'That invite is no longer pending.']);
        }
        $upd = $db->prepare(
            "UPDATE plan_seats SET status = 'cancelled', token_hash = NULL, removed_at = UTC_TIMESTAMP(),
             updated_at = UTC_TIMESTAMP() WHERE id = ?"
        );
        $upd->execute([$seatId]);
        seat_audit($db, $seatId, (int)$user['id'], 'owner:' . $user['id'], 'invite_cancelled', (string)$seat['invite_email']);
        respond(200, ['message' => 'Invite cancelled. The seat is free again.', 'seats' => seat_state_payload($db, $user)]);
    }
    // remove
    if ($seat['status'] !== 'active') {
        respond(409, ['error' => 'That person does not have an active seat.']);
    }
    $upd = $db->prepare(
        "UPDATE plan_seats SET status = 'removed', token_hash = NULL, removed_at = UTC_TIMESTAMP(),
         updated_at = UTC_TIMESTAMP() WHERE id = ?"
    );
    $upd->execute([$seatId]);
    seat_downgrade_member($db, isset($seat['member_user_id']) ? (int)$seat['member_user_id'] : null);
    seat_audit($db, $seatId, (int)$user['id'], 'owner:' . $user['id'], 'member_removed', (string)$seat['invite_email']);
    respond(200, [
        'message' => $seat['invite_email'] . ' was removed. Their Premium access and device connection are revoked.',
        'seats' => seat_state_payload($db, $user),
    ]);
}

function handle_seat_invite_preview(): void
{
    $token = (string)($_GET['token'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
        respond(400, ['error' => 'This invite link is not valid.']);
    }
    $db = database();
    ensure_billing_schema($db);
    seat_expire_invites($db);
    $stmt = $db->prepare(
        "SELECT s.*, o.name AS owner_name, o.plan AS owner_plan FROM plan_seats s
         JOIN users o ON o.id = s.owner_user_id WHERE s.token_hash = ? LIMIT 1"
    );
    $stmt->execute([hash('sha256', $token)]);
    $seat = $stmt->fetch();
    if (!$seat || $seat['status'] !== 'invited') {
        respond(404, ['error' => 'This invite is no longer valid. Ask the plan owner to resend it.']);
    }
    respond(200, ['invite' => [
        'email' => $seat['invite_email'],
        'ownerName' => $seat['owner_name'],
        'planName' => plan_display_name($seat['owner_plan']),
        'expiresAt' => $seat['expires_at'],
    ]]);
}

function handle_seat_accept(array $payload): void
{
    $user = current_user();
    if (!$user) { respond(401, ['error' => 'Sign in or create your account first, then accept your seat.']); }
    $token = (string)($payload['token'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
        respond(400, ['error' => 'This invite link is not valid.']);
    }
    $db = database();
    ensure_billing_schema($db);
    $already = $db->prepare(
        "SELECT s.id, o.name AS owner_name, o.plan AS owner_plan FROM plan_seats s
         JOIN users o ON o.id = s.owner_user_id
         WHERE s.member_user_id = ? AND s.status = 'active' LIMIT 1"
    );
    $already->execute([$user['id']]);
    if ($already->fetch()) {
        // Idempotent: double-clicks / re-opening the link after accepting.
        respond(200, [
            'message' => 'Your seat is already active. Welcome to Zalo VPN!',
            'seats' => seat_state_payload($db, $user),
            'user' => current_user(),
        ]);
    }
    seat_expire_invites($db);
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT * FROM plan_seats WHERE token_hash = ? FOR UPDATE');
        $stmt->execute([hash('sha256', $token)]);
        $seat = $stmt->fetch();
        if (!$seat || $seat['status'] !== 'invited') {
            $db->rollBack();
            respond(404, ['error' => 'This invite is no longer valid. Ask the plan owner to resend it.']);
        }
        if (strtolower((string)$seat['invite_email']) !== strtolower((string)$user['email'])) {
            $db->rollBack();
            respond(403, ['error' => 'This invite was sent to ' . $seat['invite_email']
                . '. Sign in with that email address to accept it.']);
        }
        $ownerStmt = $db->prepare('SELECT * FROM users WHERE id = ? FOR UPDATE');
        $ownerStmt->execute([$seat['owner_user_id']]);
        $owner = $ownerStmt->fetch();
        if (!$owner || !seat_owner_is_active($owner) || seat_capacity($owner['plan'] ?? null) <= 1) {
            $db->rollBack();
            respond(409, ['error' => 'The plan owner\'s plan is not active right now, so this seat cannot be accepted yet.']);
        }
        $meStmt = $db->prepare('SELECT * FROM users WHERE id = ? FOR UPDATE');
        $meStmt->execute([$user['id']]);
        $me = $meStmt->fetch();
        if ($me && seat_owner_is_active($me) && ($me['subscription_status'] ?? '') !== 'seat') {
            $db->rollBack();
            respond(409, ['error' => 'You already have your own active paid plan, so you do not need a seat.']);
        }
        $upd = $db->prepare(
            "UPDATE plan_seats SET status = 'active', member_user_id = ?, token_hash = NULL,
             accepted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'invited'"
        );
        $upd->execute([$user['id'], $seat['id']]);
        if ($upd->rowCount() === 0) {
            $db->rollBack();
            respond(409, ['error' => 'This invite was already used.']);
        }
        seat_audit($db, (int)$seat['id'], (int)$seat['owner_user_id'], 'member:' . $user['id'], 'accepted', (string)$user['email']);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $error;
    }
    sync_owner_seats($db, (int)$seat['owner_user_id']);
    respond(200, [
        'message' => 'Your seat is active. You have Premium on 1 device — no payment needed.',
        'seats' => seat_state_payload($db, $user),
        'user' => current_user(),
    ]);
}

function handle_seat_accept_username(array $payload): void
{
    $user = current_user();
    if (!$user) { respond(401, ['error' => 'Sign in first, then accept your seat.']); }
    $seatId = (int)($payload['seatId'] ?? 0);
    if ($seatId <= 0) { respond(400, ['error' => 'Choose an invite to accept.']); }
    $db = database();
    ensure_billing_schema($db);
    ensure_team_schema($db);
    seat_expire_invites($db);
    $db->beginTransaction();
    try {
        $stmt = $db->prepare(
            "SELECT * FROM plan_seats WHERE id = ? AND member_user_id = ? FOR UPDATE"
        );
        $stmt->execute([$seatId, $user['id']]);
        $seat = $stmt->fetch();
        if (!$seat || $seat['status'] !== 'invited') {
            $db->rollBack();
            respond(404, ['error' => 'This invite is no longer valid. Ask the plan owner to add you again.']);
        }
        $ownerStmt = $db->prepare('SELECT * FROM users WHERE id = ? FOR UPDATE');
        $ownerStmt->execute([$seat['owner_user_id']]);
        $owner = $ownerStmt->fetch();
        if (!$owner || !seat_owner_is_active($owner) || seat_capacity($owner['plan'] ?? null) <= 1) {
            $db->rollBack();
            respond(409, ['error' => 'The plan owner\'s plan is not active right now, so this seat cannot be accepted yet.']);
        }
        $already = $db->prepare(
            "SELECT id FROM plan_seats WHERE member_user_id = ? AND status = 'active' AND id <> ? LIMIT 1"
        );
        $already->execute([$user['id'], $seatId]);
        if ($already->fetch()) {
            $db->rollBack();
            respond(409, ['error' => 'You already have a seat on another plan.']);
        }
        $meStmt = $db->prepare('SELECT * FROM users WHERE id = ? FOR UPDATE');
        $meStmt->execute([$user['id']]);
        $me = $meStmt->fetch();
        if ($me && seat_owner_is_active($me) && ($me['subscription_status'] ?? '') !== 'seat') {
            $db->rollBack();
            respond(409, ['error' => 'You already have your own active paid plan, so you do not need a seat.']);
        }
        $upd = $db->prepare(
            "UPDATE plan_seats SET status = 'active', token_hash = NULL,
             accepted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
             WHERE id = ? AND status = 'invited'"
        );
        $upd->execute([$seatId]);
        if ($upd->rowCount() === 0) {
            $db->rollBack();
            respond(409, ['error' => 'This invite was already used.']);
        }
        seat_audit($db, $seatId, (int)$seat['owner_user_id'], 'member:' . $user['id'],
            'accepted', '@' . ($user['username'] ?? $user['email']));
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $error;
    }
    sync_owner_seats($db, (int)$seat['owner_user_id']);
    respond(200, [
        'message' => 'Your seat is active. You have Premium on 1 device — no payment needed.',
        'seats' => seat_state_payload($db, $user),
        'user' => current_user(),
    ]);
}


function handle_seat_leave(): void
{
    $user = current_user();
    if (!$user) { respond(401, ['error' => 'Sign in first.']); }
    $db = database();
    ensure_billing_schema($db);
    $stmt = $db->prepare("SELECT * FROM plan_seats WHERE member_user_id = ? AND status = 'active' LIMIT 1");
    $stmt->execute([$user['id']]);
    $seat = $stmt->fetch();
    if (!$seat) {
        respond(409, ['error' => 'You do not have a seat on someone else\'s plan.']);
    }
    $upd = $db->prepare(
        "UPDATE plan_seats SET status = 'left', removed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?"
    );
    $upd->execute([$seat['id']]);
    seat_downgrade_member($db, (int)$user['id']);
    seat_audit($db, (int)$seat['id'], (int)$seat['owner_user_id'], 'member:' . $user['id'], 'member_left', (string)$user['email']);
    respond(200, [
        'message' => 'You left the plan. Your Premium access and device connection are revoked.',
        'seats' => seat_state_payload($db, $user),
        'user' => current_user(),
    ]);
}


// ---------------------------------------------------------------------------
// Sham Cash (شام كاش) checkout — for Syria customers without credit cards.
// Stripe stays the worldwide card option; this is the second option.
//
// Reality check (researched 2026-12-26): Sham Cash's official API is by
// request via shamcash.sy — not self-serve, no public docs. Third-party
// gateways exist that verify a transaction ID against the merchant's own
// Sham Cash account, but none is "official" and none is wired in by default.
//
// So this is built as a verification layer with two modes:
//  * API configured (SHAMCASH_API_BASE + SHAMCASH_API_TOKEN): the provider
//    is asked to verify transaction ID, exact SYP amount, recipient and
//    timestamp; only an exact match auto-activates the plan.
//  * No API configured: orders land in the admin manual confirm/reject
//    queue (admin.html). Nothing auto-activates.
// Either way: duplicate transaction IDs are rejected, wrong/partial amounts
// stay pending with no activation, orders expire, everything is audit-logged.
// Sham Cash has no auto-recurring billing: the plan runs to its period end,
// then the customer pays again (points discount applies to that renewal).
// ---------------------------------------------------------------------------

function shamcash_settings(): array
{
    global $config;
    $cfg = $config['shamcash'] ?? [];
    $merchant = is_string($cfg['merchant_account'] ?? null) ? trim($cfg['merchant_account']) : '';
    $rate = is_numeric($cfg['syp_per_usd'] ?? null) ? (float)$cfg['syp_per_usd'] : 0.0;
    $apiBase = is_string($cfg['api_base'] ?? null) ? rtrim(trim($cfg['api_base']), '/') : '';
    $apiToken = is_string($cfg['api_token'] ?? null) ? trim($cfg['api_token']) : '';
    return [
        // Jude fills in his own Sham Cash account; placeholder = not live.
        'merchant_account' => $merchant,
        'merchant_name' => is_string($cfg['merchant_name'] ?? null) ? trim($cfg['merchant_name']) : '',
        'configured' => $merchant !== '' && strpos($merchant, 'REPLACE_') !== 0 && $rate > 0,
        // SYP per 1 USD. PLACEHOLDER default in config.example.php — Jude must
        // set the real rate he wants to charge at and keep it updated.
        'syp_per_usd' => $rate,
        'api_base' => $apiBase,
        'api_token' => $apiToken,
        'api_configured' => $apiBase !== '' && strpos($apiBase, 'REPLACE_') !== 0
            && $apiToken !== '' && strpos($apiToken, 'REPLACE_') !== 0,
        'expiry_minutes' => max(10, min(1440, (int)($cfg['order_expiry_minutes'] ?? 60))),
    ];
}

function ensure_shamcash_schema(PDO $db): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    $db->exec("CREATE TABLE IF NOT EXISTS shamcash_orders (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        order_code VARCHAR(32) NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        plan VARCHAR(32) NOT NULL,
        plan_interval VARCHAR(16) NOT NULL,
        amount_usd_cents INT NOT NULL,
        points_applied INT NOT NULL DEFAULT 0,
        amount_due_usd_cents INT NOT NULL,
        syp_per_usd DECIMAL(14,4) NOT NULL,
        amount_syp BIGINT NOT NULL,
        merchant_account VARCHAR(64) NOT NULL,
        transaction_id VARCHAR(128) NULL,
        sender_number VARCHAR(32) NULL,
        status ENUM('pending','awaiting_review','paid','rejected','expired') NOT NULL DEFAULT 'pending',
        status_reason VARCHAR(255) NULL,
        is_renewal TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        expires_at DATETIME NOT NULL,
        submitted_at DATETIME NULL,
        decided_at DATETIME NULL,
        decided_by VARCHAR(64) NULL,
        UNIQUE KEY shamcash_orders_code (order_code),
        UNIQUE KEY shamcash_orders_transaction (transaction_id),
        KEY shamcash_orders_user (user_id, status),
        KEY shamcash_orders_status (status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS shamcash_audit (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        order_id BIGINT UNSIGNED NULL,
        actor VARCHAR(64) NOT NULL,
        event VARCHAR(64) NOT NULL,
        detail VARCHAR(500) NULL,
        created_at DATETIME NOT NULL,
        KEY shamcash_audit_order (order_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function shamcash_audit(PDO $db, ?int $orderId, string $actor, string $event, string $detail = ''): void
{
    $stmt = $db->prepare(
        'INSERT INTO shamcash_audit (order_id, actor, event, detail, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())'
    );
    $stmt->execute([$orderId, $actor, $event, substr($detail, 0, 500)]);
}

function public_shamcash_order(array $order, array $settings): array
{
    return [
        'orderId' => (int)$order['id'],
        'orderCode' => $order['order_code'],
        'plan' => $order['plan'],
        'planName' => plan_display_name($order['plan']),
        'interval' => $order['plan_interval'],
        'amountUsd' => number_format(((int)$order['amount_usd_cents']) / 100, 2),
        'pointsApplied' => (int)$order['points_applied'],
        'amountDueUsd' => number_format(((int)$order['amount_due_usd_cents']) / 100, 2),
        'amountSyp' => (int)$order['amount_syp'],
        'sypPerUsd' => (float)$order['syp_per_usd'],
        'merchantAccount' => $order['merchant_account'],
        'merchantName' => $settings['merchant_name'],
        'status' => $order['status'],
        'statusReason' => $order['status_reason'],
        'expiresAt' => $order['expires_at'],
        'autoVerify' => $settings['api_configured'],
    ];
}

// POST /api/shamcash/order {plan, interval} — creates a pending order with
// the exact SYP amount to send. Points discount applies on renewals (same
// rule as Stripe: 100 points = $1 off), deducted only when payment confirms.
function handle_shamcash_order(array $payload): void
{
    $user = current_user();
    if (!$user) {
        respond(401, ['error' => 'Sign in before paying with Sham Cash.']);
    }
    if (!empty($user['suspended'])) {
        respond(403, ['error' => suspension_message([
            'suspended_until' => $user['suspendedUntil'] ?? null,
            'suspended_reason' => $user['suspendedReason'] ?? null,
        ])]);
    }
    $settings = shamcash_settings();
    if (!$settings['configured']) {
        respond(503, ['error' => 'Sham Cash checkout is launching soon. Card checkout is available above.']);
    }
    $plan = $payload['plan'] ?? null;
    $interval = $payload['interval'] ?? null;
    $catalog = plan_catalog();
    if (!is_string($plan) || !is_string($interval) || !isset($catalog[$plan][$interval])) {
        respond(400, ['error' => 'Choose a valid plan and billing interval.']);
    }
    $db = database();
    ensure_billing_schema($db);
    ensure_shamcash_schema($db);
    $seatCheck = $db->prepare("SELECT id FROM plan_seats WHERE member_user_id = ? AND status = 'active' LIMIT 1");
    $seatCheck->execute([$user['id']]);
    if ($seatCheck->fetch()) {
        respond(409, ['error' => 'You already have Premium through a Family/Business seat. Leave your seat first if you want your own plan.']);
    }

    $amountCents = (int)$catalog[$plan][$interval]['amount'];
    $stmt = $db->prepare('SELECT membership, current_period_end FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$user['id']]);
    $account = $stmt->fetch() ?: [];
    $isRenewal = ($account['membership'] ?? '') === 'premium';
    $pointsApplied = 0;
    if ($isRenewal) {
        $balance = points_balance($db, (int)$user['id']);
        // 100 points = $1; never discount below $0.50 due.
        $pointsApplied = min($balance, max(0, intdiv($amountCents - 50, 1)));
        $pointsApplied = intdiv($pointsApplied, 100) * 100;
    }
    $dueCents = $amountCents - intdiv($pointsApplied, 100) * 100;
    $amountSyp = (int)ceil(($dueCents / 100) * $settings['syp_per_usd']);
    $code = 'SC-' . strtoupper(bin2hex(random_bytes(5)));

    $insert = $db->prepare(
        'INSERT INTO shamcash_orders
         (order_code, user_id, plan, plan_interval, amount_usd_cents, points_applied,
          amount_due_usd_cents, syp_per_usd, amount_syp, merchant_account, is_renewal,
          created_at, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE))'
    );
    $insert->execute([
        $code, $user['id'], $plan, $interval, $amountCents, $pointsApplied,
        $dueCents, $settings['syp_per_usd'], $amountSyp,
        $settings['merchant_account'], $isRenewal ? 1 : 0, $settings['expiry_minutes'],
    ]);
    $orderId = (int)$db->lastInsertId();
    shamcash_audit($db, $orderId, 'user:' . $user['id'], 'order_created',
        $plan . '/' . $interval . ' due $' . number_format($dueCents / 100, 2) . ' = ' . $amountSyp . ' SYP');
    $fetch = $db->prepare('SELECT * FROM shamcash_orders WHERE id = ?');
    $fetch->execute([$orderId]);
    respond(201, [
        'order' => public_shamcash_order($fetch->fetch(), $settings),
        'instructions' => 'Send exactly ' . number_format($amountSyp) . ' SYP from your Sham Cash (شام كاش) '
            . 'to account ' . $settings['merchant_account']
            . ($settings['merchant_name'] !== '' ? ' (' . $settings['merchant_name'] . ')' : '')
            . ', then enter the transaction ID and your sender number below. '
            . 'Send the exact amount — a different amount cannot activate your plan. '
            . 'This order expires in ' . $settings['expiry_minutes'] . ' minutes. '
            . ($settings['api_configured']
                ? 'Payment is verified automatically.'
                : 'Payment is confirmed manually by our team until automatic verification is live.'),
    ]);
}

// Provider verification. Generic contract for the official Sham Cash API
// (by request) or a third-party gateway Jude chooses to sign up for:
//   POST {SHAMCASH_API_BASE}/verify   Authorization: Bearer {SHAMCASH_API_TOKEN}
//   {transaction_id, amount_syp, recipient_account, sender_number}
//   -> {verified: bool, amount_syp, recipient_account, timestamp, reason?}
// Returns ['outcome' => verified|mismatch|unavailable, 'reason' => string].
// A provider response is never trusted blindly: amount, recipient and
// timestamp window are all re-checked here.
function shamcash_verify_with_provider(array $order, string $transactionId, string $senderNumber, array $settings): array
{
    if (!function_exists('curl_init')) {
        return ['outcome' => 'unavailable', 'reason' => 'Server cannot reach the verification provider.'];
    }
    $handle = curl_init($settings['api_base'] . '/verify');
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $settings['api_token'],
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'transaction_id' => $transactionId,
            'amount_syp' => (int)$order['amount_syp'],
            'recipient_account' => $order['merchant_account'],
            'sender_number' => $senderNumber,
        ]),
    ]);
    $raw = curl_exec($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($data)) {
        return ['outcome' => 'unavailable', 'reason' => 'Verification provider did not answer. Your order stays pending — do not pay again.'];
    }
    if (empty($data['verified'])) {
        return ['outcome' => 'mismatch', 'reason' => is_string($data['reason'] ?? null)
            ? $data['reason'] : 'That transaction could not be verified for this order.'];
    }
    $paidSyp = isset($data['amount_syp']) && is_numeric($data['amount_syp']) ? (int)$data['amount_syp'] : null;
    if ($paidSyp !== (int)$order['amount_syp']) {
        return ['outcome' => 'mismatch', 'reason' => 'Amount received was '
            . ($paidSyp === null ? 'unknown' : number_format($paidSyp) . ' SYP')
            . ' but this order needs exactly ' . number_format((int)$order['amount_syp'])
            . ' SYP. Partial or wrong amounts cannot activate a plan — contact support with your transaction ID.'];
    }
    $recipient = is_string($data['recipient_account'] ?? null) ? trim($data['recipient_account']) : '';
    if ($recipient !== '' && $recipient !== (string)$order['merchant_account']) {
        return ['outcome' => 'mismatch', 'reason' => 'That payment went to a different Sham Cash account, not Zalo VPN.'];
    }
    $timestamp = isset($data['timestamp']) && is_numeric($data['timestamp']) ? (int)$data['timestamp'] : null;
    if ($timestamp !== null) {
        $created = strtotime($order['created_at'] . ' UTC');
        $expires = strtotime($order['expires_at'] . ' UTC');
        // Allow 10 minutes of clock skew before order creation.
        if ($timestamp < $created - 600 || $timestamp > $expires + 3600) {
            return ['outcome' => 'mismatch', 'reason' => 'That transaction is outside this order\'s time window. Create a new order and pay again, or contact support.'];
        }
    }
    return ['outcome' => 'verified', 'reason' => ''];
}

function deduct_points_fifo(PDO $db, int $userId, int $points, string $sourceKey): void
{
    if ($points <= 0) { return; }
    $lots = $db->prepare(
        'SELECT id, remaining_points FROM points_lots
         WHERE user_id = ? AND remaining_points > 0 AND expires_at > UTC_TIMESTAMP()
         ORDER BY expires_at ASC FOR UPDATE'
    );
    $lots->execute([$userId]);
    $remaining = $points;
    foreach ($lots->fetchAll() as $lot) {
        if ($remaining <= 0) { break; }
        $take = min($remaining, (int)$lot['remaining_points']);
        $upd = $db->prepare('UPDATE points_lots SET remaining_points = remaining_points - ? WHERE id = ?');
        $upd->execute([$take, $lot['id']]);
        $remaining -= $take;
    }
    $ledger = $db->prepare(
        'INSERT IGNORE INTO points_ledger (user_id, delta_points, reason, source_key, created_at)
         VALUES (?, ?, ?, ?, UTC_TIMESTAMP())'
    );
    $ledger->execute([$userId, -$points, 'shamcash_renewal_discount', $sourceKey]);
}

// Activate a paid Sham Cash order exactly once: plan + points + thank-you
// email, reusing the same rules as Stripe invoice.paid. No auto-recurring:
// period end is set and the customer pays again to renew.
function shamcash_activate_order(PDO $db, array $order, string $actor): bool
{
    $claim = $db->prepare(
        "UPDATE shamcash_orders SET status = 'paid', decided_at = UTC_TIMESTAMP(), decided_by = ?
         WHERE id = ? AND status IN ('pending','awaiting_review')"
    );
    $claim->execute([$actor, $order['id']]);
    if ($claim->rowCount() === 0) { return false; } // already decided

    $userId = (int)$order['user_id'];
    $stmt = $db->prepare('SELECT name, email, current_period_end FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $account = $stmt->fetch() ?: ['name' => '', 'email' => '', 'current_period_end' => null];
    $base = time();
    if (!empty($order['is_renewal']) && !empty($account['current_period_end'])) {
        $base = max($base, strtotime($account['current_period_end'] . ' UTC'));
    }
    $periodEnd = strtotime($order['plan_interval'] === 'annual' ? '+1 year' : '+1 month', $base);
    $upd = $db->prepare(
        "UPDATE users SET membership = 'premium', plan = ?, plan_interval = ?,
         subscription_status = 'active', current_period_end = ?,
         cancel_at_period_end = 0, canceled_at = NULL
         WHERE id = ?"
    );
    $upd->execute([$order['plan'], $order['plan_interval'], gmdate('Y-m-d H:i:s', $periodEnd), $userId]);

    sync_owner_seats($db, $userId, 'shamcash');
    deduct_points_fifo($db, $userId, (int)$order['points_applied'], 'shamcash:order:' . $order['id'] . ':points');
    earn_points($db, $userId, (int)$order['amount_due_usd_cents'], 'shamcash:order:' . $order['id']);
    shamcash_audit($db, (int)$order['id'], $actor, 'activated',
        plan_display_name($order['plan']) . ' until ' . gmdate('Y-m-d', $periodEnd));

    // Thank-you email (same branded builder as Stripe), once per order.
    global $config;
    $recipient = (string)($account['email'] ?? '');
    if (filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        $email = build_thank_you_email([
            'name' => (string)($account['name'] ?? ''),
            'plan_name' => plan_display_name($order['plan']),
            'interval' => $order['plan_interval'],
            'amount_paid' => number_format((int)$order['amount_syp']) . ' SYP (Sham Cash)',
            'renewal_date' => gmdate('F j, Y', $periodEnd),
            'points_earned' => intdiv((int)$order['amount_due_usd_cents'] + 5, 10),
            'is_renewal' => !empty($order['is_renewal']),
            'origin' => is_string($config['app_origin'] ?? null) ? $config['app_origin'] : 'https://zalovpn.com',
            'support_email' => mail_from_address(),
        ]);
        $sourceKey = 'thankyou:shamcash:' . $order['id'];
        $claimMail = $db->prepare(
            'INSERT IGNORE INTO sent_emails (user_id, source_key, recipient, subject, status, created_at)
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())'
        );
        $claimMail->execute([$userId, $sourceKey, $recipient, $email['subject'], 'pending']);
        if ($claimMail->rowCount() > 0) {
            $from = mail_from_address();
            $boundary = 'zalovpn_' . bin2hex(random_bytes(16));
            $headers = [
                'From: Zalo VPN <' . $from . '>',
                'Reply-To: ' . $from,
                'MIME-Version: 1.0',
                'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            ];
            $body = '--' . $boundary . "\r\nContent-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($email['text']))
                . '--' . $boundary . "\r\nContent-Type: text/html; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($email['html']))
                . '--' . $boundary . "--\r\n";
            if (mail($recipient, '=?UTF-8?B?' . base64_encode($email['subject']) . '?=', $body, implode("\r\n", $headers))) {
                $sent = $db->prepare("UPDATE sent_emails SET status = 'sent', sent_at = UTC_TIMESTAMP() WHERE source_key = ?");
                $sent->execute([$sourceKey]);
            } else {
                $del = $db->prepare('DELETE FROM sent_emails WHERE source_key = ?');
                $del->execute([$sourceKey]);
                error_log('Zalo VPN Sham Cash thank-you email failed for order ' . $order['id']);
            }
        }
    }
    return true;
}

// POST /api/shamcash/submit {orderId, transactionId, senderNumber}
function handle_shamcash_submit(array $payload): void
{
    $user = current_user();
    if (!$user) {
        respond(401, ['error' => 'Sign in before paying with Sham Cash.']);
    }
    if (!empty($user['suspended'])) {
        respond(403, ['error' => suspension_message([
            'suspended_until' => $user['suspendedUntil'] ?? null,
            'suspended_reason' => $user['suspendedReason'] ?? null,
        ])]);
    }
    $orderId = (int)($payload['orderId'] ?? 0);
    $transactionId = is_string($payload['transactionId'] ?? null) ? trim($payload['transactionId']) : '';
    $senderNumber = is_string($payload['senderNumber'] ?? null) ? trim($payload['senderNumber']) : '';
    if ($orderId <= 0 || $transactionId === '' || strlen($transactionId) > 128
        || !preg_match('/^[+0-9][0-9 ]{6,20}$/D', $senderNumber)) {
        respond(400, ['error' => 'Enter the Sham Cash transaction ID and the sender phone number you paid from.']);
    }
    $settings = shamcash_settings();
    $db = database();
    ensure_billing_schema($db);
    ensure_shamcash_schema($db);
    $stmt = $db->prepare('SELECT * FROM shamcash_orders WHERE id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$orderId, $user['id']]);
    $order = $stmt->fetch();
    if (!$order) {
        respond(404, ['error' => 'That Sham Cash order was not found on your account.']);
    }
    if ($order['status'] === 'paid') {
        respond(200, ['order' => public_shamcash_order($order, $settings),
                      'message' => 'This order is already paid and your plan is active.']);
    }
    if (in_array($order['status'], ['rejected', 'expired'], true)
        || strtotime($order['expires_at'] . ' UTC') < time()) {
        if ($order['status'] !== 'expired') {
            $exp = $db->prepare("UPDATE shamcash_orders SET status = 'expired' WHERE id = ? AND status IN ('pending','awaiting_review')");
            $exp->execute([$orderId]);
            shamcash_audit($db, $orderId, 'system', 'expired', 'Submitted after expiry window');
        }
        respond(410, ['error' => 'This order expired. Create a new order and pay the exact new amount — do not reuse an old transaction.']);
    }
    // Duplicate / reused transaction IDs are rejected across all orders.
    $dup = $db->prepare('SELECT id FROM shamcash_orders WHERE transaction_id = ? AND id <> ? LIMIT 1');
    $dup->execute([$transactionId, $orderId]);
    if ($dup->fetch()) {
        shamcash_audit($db, $orderId, 'user:' . $user['id'], 'duplicate_transaction_rejected', $transactionId);
        respond(409, ['error' => 'That transaction ID was already used for another order. Each payment can activate only one plan.']);
    }
    try {
        $upd = $db->prepare(
            'UPDATE shamcash_orders SET transaction_id = ?, sender_number = ?, submitted_at = UTC_TIMESTAMP() WHERE id = ?'
        );
        $upd->execute([$transactionId, $senderNumber, $orderId]);
    } catch (PDOException $error) {
        respond(409, ['error' => 'That transaction ID was already used. Each payment can activate only one plan.']);
    }
    $stmt->execute([$orderId, $user['id']]);
    $order = $stmt->fetch();
    shamcash_audit($db, $orderId, 'user:' . $user['id'], 'transaction_submitted', $transactionId);

    if (!$settings['api_configured']) {
        $queue = $db->prepare("UPDATE shamcash_orders SET status = 'awaiting_review' WHERE id = ? AND status = 'pending'");
        $queue->execute([$orderId]);
        $stmt->execute([$orderId, $user['id']]);
        respond(202, [
            'order' => public_shamcash_order($stmt->fetch(), $settings),
            'message' => 'Payment submitted. Sham Cash confirmation is manual right now, so your plan activates after our team checks the transaction — usually within a few hours. Do not pay again.',
        ]);
    }

    $result = shamcash_verify_with_provider($order, $transactionId, $senderNumber, $settings);
    shamcash_audit($db, $orderId, 'provider', 'verify_' . $result['outcome'], $result['reason']);
    if ($result['outcome'] === 'verified') {
        shamcash_activate_order($db, $order, 'provider:auto');
        $stmt->execute([$orderId, $user['id']]);
        respond(200, [
            'order' => public_shamcash_order($stmt->fetch(), $settings),
            'message' => 'Payment verified automatically. Your ' . plan_display_name($order['plan']) . ' plan is active.',
        ]);
    }
    if ($result['outcome'] === 'mismatch') {
        $reason = $db->prepare('UPDATE shamcash_orders SET status_reason = ? WHERE id = ?');
        $reason->execute([substr($result['reason'], 0, 255), $orderId]);
        respond(422, ['error' => $result['reason'] . ' Your plan has not been activated.']);
    }
    // Provider unavailable: park in the manual queue rather than losing the payment.
    $queue = $db->prepare("UPDATE shamcash_orders SET status = 'awaiting_review', status_reason = ? WHERE id = ?");
    $queue->execute([substr($result['reason'], 0, 255), $orderId]);
    $stmt->execute([$orderId, $user['id']]);
    respond(202, [
        'order' => public_shamcash_order($stmt->fetch(), $settings),
        'message' => $result['reason'] . ' Our team will confirm it manually. Do not pay again.',
    ]);
}

// --- Admin manual queue (until/unless automatic verification is live) -------

function handle_admin_shamcash_orders(): void
{
    require_team(['admin', 'support']);
    $db = database();
    ensure_shamcash_schema($db);
    $rows = $db->query(
        "SELECT o.*, u.email, u.name FROM shamcash_orders o JOIN users u ON u.id = o.user_id
         ORDER BY FIELD(o.status, 'awaiting_review','pending','paid','rejected','expired'), o.id DESC
         LIMIT 200"
    )->fetchAll();
    $settings = shamcash_settings();
    respond(200, [
        'autoVerify' => $settings['api_configured'],
        'configured' => $settings['configured'],
        'orders' => array_map(static fn(array $row): array => array_merge(
            public_shamcash_order($row, $settings),
            [
                'email' => $row['email'],
                'name' => $row['name'],
                'transactionId' => $row['transaction_id'],
                'senderNumber' => $row['sender_number'],
                'createdAt' => $row['created_at'],
                'submittedAt' => $row['submitted_at'],
            ]
        ), $rows),
    ]);
}

// POST /api/admin/shamcash/orders/{id}/decision {decision: confirm|reject, confirmed: true}
// Confirm only after seeing the exact SYP amount arrive in the merchant
// Sham Cash account with that transaction ID.
function handle_admin_shamcash_decision(array $payload, string $path): void
{
    $admin = require_team(['admin', 'support']);
    if (!preg_match('~^/api/admin/shamcash/orders/([0-9]+)/decision$~D', $path, $matches)) {
        respond(404, ['error' => 'Not found.']);
    }
    if (($payload['confirmed'] ?? null) !== true) {
        respond(400, ['error' => 'Confirm the decision before applying it.']);
    }
    $decision = $payload['decision'] ?? null;
    if (!in_array($decision, ['confirm', 'reject'], true)) {
        respond(400, ['error' => 'Decision must be confirm or reject.']);
    }
    $db = database();
    ensure_billing_schema($db);
    ensure_shamcash_schema($db);
    $stmt = $db->prepare('SELECT * FROM shamcash_orders WHERE id = ? LIMIT 1');
    $stmt->execute([(int)$matches[1]]);
    $order = $stmt->fetch();
    if (!$order) {
        respond(404, ['error' => 'That Sham Cash order does not exist.']);
    }
    if ($decision === 'reject') {
        $upd = $db->prepare(
            "UPDATE shamcash_orders SET status = 'rejected', decided_at = UTC_TIMESTAMP(), decided_by = ?
             WHERE id = ? AND status IN ('pending','awaiting_review')"
        );
        $upd->execute(['team:' . ($admin['username'] ?? $admin['id']), $order['id']]);
        if ($upd->rowCount() === 0) {
            respond(409, ['error' => 'That order was already decided.']);
        }
        shamcash_audit($db, (int)$order['id'], 'team:' . ($admin['username'] ?? $admin['id']), 'rejected', '');
        respond(200, ['message' => 'Order rejected. No plan was activated.']);
    }
    if (empty($order['transaction_id'])) {
        respond(409, ['error' => 'The customer has not submitted a transaction ID yet.']);
    }
    if (!shamcash_activate_order($db, $order, 'team:' . ($admin['username'] ?? $admin['id']))) {
        respond(409, ['error' => 'That order was already decided.']);
    }
    respond(200, ['message' => 'Payment confirmed. ' . plan_display_name($order['plan']) . ' plan activated, points added, thank-you email sent.']);
}



// Free-plan daily points: 5/day, free-earned balance capped at 300 ($3).
// Server-side once per UTC day; source_key unique in points_lots makes
// retries/double-taps idempotent. Same lots/ledger/expiry (12 months) and
// redemption (100 = $1) as paid points, so they discount first upgrade
// (Stripe subscription_create / Sham Cash order) and renewals.
function handle_free_daily_points_claim(): void
{
    $user = current_user();
    if (!$user) { respond(401, ['error' => 'Sign in to claim daily points.']); }
    $db = database();
    ensure_billing_schema($db);
    $db->beginTransaction();
    try {
        $lock = $db->prepare('SELECT * FROM users WHERE id = ? FOR UPDATE');
        $lock->execute([$user['id']]);
        $account = $lock->fetch();
        if (!$account) { $db->rollBack(); respond(401, ['error' => 'Sign in to claim daily points.']); }
        if (user_tier($account) !== 'free') {
            $db->rollBack();
            respond(403, ['error' => 'Daily points are for the Free plan. Premium earns 10 points per $1 paid.']);
        }
        $sourceKey = 'free-daily:' . (int)$user['id'] . ':' . gmdate('Y-m-d');
        $existing = $db->prepare('SELECT original_points FROM points_lots WHERE source_key = ?');
        $existing->execute([$sourceKey]);
        $freeBalanceStmt = $db->prepare("SELECT COALESCE(SUM(remaining_points),0) FROM points_lots WHERE user_id = ? AND source_key LIKE 'free-daily:%' AND remaining_points > 0 AND expires_at > UTC_TIMESTAMP()");
        $freeBalanceStmt->execute([$user['id']]);
        $freeBalance = (int)$freeBalanceStmt->fetchColumn();
        if ($existing->fetch()) {
            $db->commit();
            respond(200, ['awarded' => 0, 'alreadyClaimed' => true, 'freePointsBalance' => $freeBalance,
                'points' => points_balance($db, (int)$user['id']), 'cap' => 300, 'perDay' => 5,
                'message' => 'Already claimed today. Come back tomorrow for 5 more points.']);
        }
        $awarded = min(5, max(0, 300 - $freeBalance));
        if ($awarded > 0) {
            $lot = $db->prepare('INSERT IGNORE INTO points_lots (user_id, source_key, original_points, remaining_points, expires_at, created_at) VALUES (?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 12 MONTH), UTC_TIMESTAMP())');
            $lot->execute([$user['id'], $sourceKey, $awarded, $awarded]);
            if ($lot->rowCount() === 0) { $awarded = 0; }
            else {
                $ledger = $db->prepare('INSERT IGNORE INTO points_ledger (user_id, delta_points, reason, source_key, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())');
                $ledger->execute([$user['id'], $awarded, 'free_daily', $sourceKey]);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
    respond(200, ['awarded' => $awarded, 'alreadyClaimed' => $awarded === 0,
        'freePointsBalance' => min(300, $freeBalance + $awarded),
        'points' => points_balance($db, (int)$user['id']), 'cap' => 300, 'perDay' => 5,
        'message' => $awarded > 0 ? "You earned $awarded points. 100 points = \$1 off your first upgrade."
            : 'You reached the 300 free-points cap ($3 off). Upgrade to use them.']);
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
        if ($path === '/api/presence') {
            handle_presence($payload);
        }
        if ($path === '/api/points/free-daily-claim') {
            handle_free_daily_points_claim();
        }
        if ($path === '/api/checkout/session') {
            handle_checkout_session($payload);
        }
        if ($path === '/api/shamcash/order') {
            handle_shamcash_order($payload);
        }
        if ($path === '/api/shamcash/submit') {
            handle_shamcash_submit($payload);
        }
        if (preg_match('~^/api/admin/shamcash/orders/[0-9]+/decision$~D', $path)) {
            handle_admin_shamcash_decision($payload, $path);
        }
        if ($path === '/api/seats/invite') {
            handle_seat_invite($payload);
        }
        if ($path === '/api/seats/accept') {
            handle_seat_accept($payload);
        }
        if ($path === '/api/seats/accept-username') {
            handle_seat_accept_username($payload);
        }
        if ($path === '/api/admin/team/add') {
            handle_admin_team_add($payload);
        }
        if (preg_match('~^/api/admin/team/[0-9]+/(role|remove)$~D', $path)) {
            handle_admin_team_action($payload, $path);
        }
        if ($path === '/api/seats/leave') {
            handle_seat_leave();
        }
        if (preg_match('~^/api/seats/[0-9]+/(resend|cancel|remove)$~D', $path)) {
            handle_seat_action($payload, $path);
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
        if ($path === '/api/admin/login') {
            handle_login($payload, true);
        }
        if ($path === '/api/auth/password-reset/request') {
            handle_password_reset_request($payload);
        }
        if ($path === '/api/auth/password-reset/complete') {
            handle_password_reset_complete($payload);
        }
        if ($path === '/api/auth/change-password') {
            handle_change_password($payload);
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
            setcookie('vpnpro_session', '', ['expires' => time() - 3600, 'path' => '/', 'secure' => session_cookie_secure(), 'httponly' => true, 'samesite' => session_cookie_samesite()]);
            setcookie('zalovpn_session', '', [
                'expires' => time() - 3600,
                'path' => '/',
                'secure' => session_cookie_secure(),
                'httponly' => true,
                'samesite' => session_cookie_samesite(),
            ]);
            respond(200, ['message' => 'Signed out.']);
        }
        if ($path === '/api/setup-admin') {
            handle_admin_setup($payload);
        }
        if (preg_match('~^/api/admin/users/[0-9]+/membership$~D', $path)) {
            handle_membership_change($payload, $path);
        }
        if (preg_match('~^/api/admin/users/[0-9]+/suspend$~D', $path)) {
            handle_admin_suspend($payload, $path);
        }
        if (preg_match('~^/api/admin/users/[0-9]+/unsuspend$~D', $path)) {
            handle_admin_unsuspend($payload, $path);
        }
        if (preg_match('~^/api/admin/users/[0-9]+/free-upgrade$~D', $path)) {
            handle_admin_free_upgrade($payload, $path);
        }
        if (preg_match('~^/api/admin/users/[0-9]+/free-downgrade$~D', $path)) {
            handle_admin_free_downgrade($payload, $path);
        }
        if (preg_match('~^/api/admin/users/[0-9]+/reset-password$~D', $path)) {
            handle_admin_reset_password($payload, $path);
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
            'freeSpeedMbps' => free_settings()['speed_mbps'],
            'freeLocations' => free_settings()['server_slugs'],
            'adsConfigured' => free_settings()['ads_configured'],
            'freePointsPerDay' => 5,
            'freePointsCap' => 300,
        ]);
    }
    if ($path === '/api/seats') {
        handle_seats_list();
    }
    if ($path === '/api/seats/invite-preview') {
        handle_seat_invite_preview();
    }
    if ($path === '/api/auth/me') {
        respond(200, ['user' => current_user()]);
    }
    if ($path === '/api/admin/shamcash/orders') {
        handle_admin_shamcash_orders();
    }
    if ($path === '/api/admin/stats') {
        handle_admin_stats();
    }
    if ($path === '/api/admin/users') {
        handle_admin_users();
    }
    if ($path === '/api/admin/membership-audit') {
        handle_membership_audit();
    }
    if ($path === '/api/admin/team') {
        handle_admin_team_list();
    }
    if ($path === '/api/admin/team/search') {
        handle_admin_team_search();
    }
    if ($path === '/api/admin/team/audit') {
        handle_admin_team_audit();
    }
    if ($path === '/api/auth/username-available') {
        handle_username_available();
    }
    if ($path === '/api/vpn/servers') {
        handle_vpn_servers();
    }
    if ($path === '/api/vpn/agent/peers') {
        handle_vpn_agent_peers();
    }
    if ($path === '/api/health') {
        respond(200, ['ok' => true, 'service' => 'Zalo VPN']);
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
