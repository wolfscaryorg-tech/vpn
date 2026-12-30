<?php

declare(strict_types=1);

date_default_timezone_set('UTC');
ini_set('display_errors', '0'); 

$configPath = dirname(__DIR__) . '/zalovpn-config.php';
if (!is_file($configPath)) { $configPath = dirname(__DIR__) . '/vpnpro-config.php'; }
if (!is_file($configPath)) {
    http_response_code(503);
    exit('Admin is not configured. See the hosting setup instructions.');
}
$config = require $configPath;
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fail(int $status, string $message): void
{
    http_response_code($status);
    exit(h($message));
}

function db(): PDO
{
    global $config;
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection;
    }

    $settings = $config['database'] ?? [];
    foreach (['host', 'name', 'user', 'password'] as $key) {
        if (!isset($settings[$key]) || !is_string($settings[$key])) {
            fail(503, 'Database settings are incomplete. Check your private config file.');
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
        initialize_tables($connection);
    } catch (Throwable $error) {
        error_log('Zalo VPN admin database error: ' . $error->getMessage());
        fail(503, 'The account database is unavailable. Check your hosting setup.');
    }
    return $connection;
}

function initialize_tables(PDO $connection): void
{
    $tables = [
        "CREATE TABLE IF NOT EXISTS users (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(80) NOT NULL,
            email VARCHAR(254) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            membership ENUM('free', 'premium') NOT NULL DEFAULT 'free',
            role ENUM('user', 'admin') NOT NULL DEFAULT 'user',
            created_at DATETIME NOT NULL,
            last_login_at DATETIME NULL,
            disabled TINYINT(1) NOT NULL DEFAULT 0,
            UNIQUE KEY users_email_unique (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS account_sessions (
            token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            last_seen_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL,
            KEY sessions_user_expiry (user_id, expires_at),
            CONSTRAINT sessions_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS membership_audit (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            actor_user_id BIGINT UNSIGNED NOT NULL,
            target_user_id BIGINT UNSIGNED NOT NULL,
            old_membership ENUM('free', 'premium') NOT NULL,
            new_membership ENUM('free', 'premium') NOT NULL,
            changed_at DATETIME NOT NULL,
            KEY audit_changed_at (changed_at),
            CONSTRAINT audit_actor_fk FOREIGN KEY (actor_user_id) REFERENCES users(id),
            CONSTRAINT audit_target_fk FOREIGN KEY (target_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS login_attempts (
            ip_address VARCHAR(45) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            email VARCHAR(254) NOT NULL,
            attempt_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
            window_started_at DATETIME NOT NULL,
            blocked_until DATETIME NULL,
            PRIMARY KEY (ip_address, email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS app_meta (
            meta_key VARCHAR(64) NOT NULL PRIMARY KEY,
            meta_value VARCHAR(255) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    $tables[] = "CREATE TABLE IF NOT EXISTS stripe_webhook_events (
        stripe_event_id VARCHAR(64) NOT NULL PRIMARY KEY,
        event_type VARCHAR(100) NOT NULL,
        received_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $tables[] = "CREATE TABLE IF NOT EXISTS sent_emails (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $tables[] = "CREATE TABLE IF NOT EXISTS points_lots (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $tables[] = "CREATE TABLE IF NOT EXISTS points_ledger (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        delta_points INT NOT NULL,
        reason VARCHAR(64) NOT NULL,
        source_key VARCHAR(128) NOT NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY points_ledger_source (source_key),
        KEY points_ledger_user (user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $tables[] = "CREATE TABLE IF NOT EXISTS points_reservations (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $tables[] = "CREATE TABLE IF NOT EXISTS plan_seats (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $tables[] = "CREATE TABLE IF NOT EXISTS seat_audit (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        seat_id BIGINT UNSIGNED NULL,
        owner_user_id BIGINT UNSIGNED NOT NULL,
        actor VARCHAR(64) NOT NULL,
        event VARCHAR(64) NOT NULL,
        detail VARCHAR(500) NULL,
        created_at DATETIME NOT NULL,
        KEY seat_audit_owner (owner_user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $tables[] = "CREATE TABLE IF NOT EXISTS presence_sessions (
        session_hash CHAR(64) NOT NULL PRIMARY KEY,
        user_id BIGINT UNSIGNED NULL,
        page VARCHAR(128) NULL,
        first_seen_at DATETIME NOT NULL,
        last_seen_at DATETIME NOT NULL,
        KEY presence_last_seen (last_seen_at),
        KEY presence_user (user_id, last_seen_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    foreach ($tables as $sql) {
        $connection->exec($sql);
    }
    $existing = [];
    foreach ($connection->query("SHOW COLUMNS FROM users")->fetchAll() as $row) {
        $existing[$row['Field']] = true;
    }
    foreach ([
        'username' => 'VARCHAR(64) NULL',
        'stripe_customer_id' => 'VARCHAR(64) NULL',
        'google_sub' => 'VARCHAR(64) NULL',
        'facebook_id' => 'VARCHAR(64) NULL',
        'plan' => 'VARCHAR(32) NULL',
        'plan_interval' => 'VARCHAR(16) NULL',
        'subscription_status' => 'VARCHAR(32) NULL',
        'stripe_subscription_id' => 'VARCHAR(64) NULL',
        'current_period_end' => 'DATETIME NULL',
        'cancel_at_period_end' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'canceled_at' => 'DATETIME NULL',
    ] as $name => $definition) {
        if (!isset($existing[$name])) {
            $connection->exec("ALTER TABLE users ADD COLUMN $name $definition");
        }
    }
    $indexes = [];
    foreach ($connection->query("SHOW INDEX FROM users")->fetchAll() as $row) {
        $indexes[$row['Key_name']] = true;
    }
    if (!isset($indexes['users_username_unique'])) {
        $connection->exec("ALTER TABLE users ADD UNIQUE KEY users_username_unique (username)");
    }
    $connection->exec(
        "INSERT IGNORE INTO app_meta (meta_key, meta_value) VALUES ('setup_complete', '0')"
    );
}

function allowed_ip(): bool
{
    // Optional extra lock, same rule as api.php: no valid IPs configured =
    // allowlist OFF (admin password + setup key + throttling still apply).
    // Set real IPs only with a static IP; phone IPs change and lock Jude out.
    global $config;
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    $allowed = $config['admin_allowed_ips'] ?? [];
    if (!is_array($allowed)) {
        return true;
    }
    $valid = [];
    foreach ($allowed as $address) {
        if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP)) {
            $valid[] = $address;
        }
    }
    if ($valid === []) {
        return true;
    }
    if (!is_string($remote)) {
        return false;
    }
    foreach ($valid as $address) {
        if (hash_equals($address, $remote)) {
            return true;
        }
    }
    return false;
}

function check_origin(): void
{
    global $config;
    $expected = $config['app_origin'] ?? '';
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowedOrigins = ['https://zalovpn.com', 'https://app.zalovpn.com'];
    if (is_string($expected) && preg_match('~^https://[^/]+$~D', $expected)) {
        $allowedOrigins[] = $expected;
    }
    $originOk = false;
    if (is_string($origin)) {
        foreach ($allowedOrigins as $allowedOrigin) {
            if (hash_equals($allowedOrigin, $origin)) { $originOk = true; break; }
        }
    }
    if (!$originOk) {
        fail(403, 'Request origin is not allowed.');
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function check_csrf(): void
{
    $provided = $_POST['csrf'] ?? '';
    if (!is_string($provided) || !isset($_SESSION['csrf'])
        || !hash_equals($_SESSION['csrf'], $provided)) {
        fail(403, 'This form expired. Reload the page and try again.');
    }
}

function setup_complete(PDO $connection): bool
{
    $statement = $connection->query(
        "SELECT meta_value FROM app_meta WHERE meta_key = 'setup_complete'"
    );
    return (string)$statement->fetchColumn() === '1';
}

function signed_in_admin(PDO $connection): ?array
{
    $token = ($_COOKIE['zalovpn_session'] ?? $_COOKIE['vpnpro_session'] ?? '') ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        return null;
    }
    $statement = $connection->prepare(
        "SELECT users.*, account_sessions.token_hash
         FROM account_sessions JOIN users ON users.id = account_sessions.user_id
         WHERE account_sessions.token_hash = ? AND account_sessions.expires_at > UTC_TIMESTAMP()
           AND users.disabled = 0 AND users.role = 'admin'"
    );
    $statement->execute([hash('sha256', $token)]);
    $user = $statement->fetch();
    if (!$user) {
        return null;
    }
    $touch = $connection->prepare(
        'UPDATE account_sessions SET last_seen_at = UTC_TIMESTAMP() WHERE token_hash = ?'
    );
    $touch->execute([$user['token_hash']]);
    return $user;
}

function create_admin_session(PDO $connection, int $userId): void
{
    $token = bin2hex(random_bytes(32));
    $insert = $connection->prepare(
        'INSERT INTO account_sessions (token_hash, user_id, created_at, last_seen_at, expires_at)
         VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 12 HOUR))'
    );
    $insert->execute([hash('sha256', $token), $userId]);
    $connection->exec('DELETE FROM account_sessions WHERE expires_at <= UTC_TIMESTAMP()');
    setcookie('zalovpn_session', $token, [
        'expires' => time() + 43200,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

function redirect_admin(string $message = ''): void
{
    $target = 'admin.php';
    if ($message !== '') {
        $target .= '?message=' . rawurlencode($message);
    }
    header('Location: ' . $target, true, 303);
    exit;
}

function valid_admin_input($name, $email, $password): ?string
{
    if (!is_string($name) || !is_string($email) || !is_string($password)) {
        return 'Enter your name, email, and password.';
    }
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    $email = strtolower(trim($email));
    if ($name === '' || strlen($name) > 80) {
        return 'Name must be between 1 and 80 characters.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        return 'Enter a valid email address.';
    }
    if (strlen($password) < 16 || strlen($password) > 72) {
        return 'Admin password must be 16–72 characters.';
    }
    return null;
}

// Jude's admin sign-in username; password set by Jude in setup, hash only.
const ADMIN_USERNAME = 'zaloadmin1';

function attempt_login(PDO $connection, string $username, string $password): ?array
{
    $email = 'admin:' . $username; // throttling key in login_attempts
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    if (!is_string($ip) || strlen($ip) > 45) {
        $ip = 'unknown';
    }

    $connection->beginTransaction();
    try {
        $insert = $connection->prepare(
            'INSERT INTO login_attempts (ip_address, email, attempt_count, window_started_at)
             VALUES (?, ?, 0, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE ip_address = VALUES(ip_address)'
        );
        $insert->execute([$ip, $email]);
        $query = $connection->prepare(
            'SELECT attempt_count, blocked_until FROM login_attempts
             WHERE ip_address = ? AND email = ? FOR UPDATE'
        );
        $query->execute([$ip, $email]);
        $attempt = $query->fetch();
        if ($attempt['blocked_until'] !== null
            && strtotime($attempt['blocked_until'] . ' UTC') > time()) {
            $connection->rollBack();
            return null;
        }
        if ($attempt['blocked_until'] !== null) {
            $reset = $connection->prepare(
                'UPDATE login_attempts SET attempt_count = 0, blocked_until = NULL,
                 window_started_at = UTC_TIMESTAMP() WHERE ip_address = ? AND email = ?'
            );
            $reset->execute([$ip, $email]);
            $attempt['attempt_count'] = 0;
        }

        $find = $connection->prepare(
            "SELECT * FROM users WHERE username = ? AND role = 'admin' AND disabled = 0 LIMIT 1"
        );
        $find->execute([$username]);
        $user = $find->fetch();
        if (!$user && $username === ADMIN_USERNAME) {
            $legacy = $connection->prepare(
                "SELECT * FROM users WHERE role = 'admin' AND disabled = 0
                 AND (username IS NULL OR username = '') LIMIT 1"
            );
            $legacy->execute();
            $user = $legacy->fetch();
        }
        if (!$user || !password_verify($password, $user['password_hash'])) {
            $count = (int)$attempt['attempt_count'] + 1;
            $failed = $connection->prepare(
                'UPDATE login_attempts SET attempt_count = ?,
                 blocked_until = IF(? >= 8, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE), NULL)
                 WHERE ip_address = ? AND email = ?'
            );
            $failed->execute([$count, $count, $ip, $email]);
            $connection->commit();
            return null;
        }
        $clear = $connection->prepare(
            'DELETE FROM login_attempts WHERE ip_address = ? AND email = ?'
        );
        $clear->execute([$ip, $email]);
        if (empty($user['username'])) {
            $claim = $connection->prepare('UPDATE users SET username = ? WHERE id = ?');
            $claim->execute([ADMIN_USERNAME, $user['id']]);
            $user['username'] = ADMIN_USERNAME;
        }
        $update = $connection->prepare(
            'UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = ?'
        );
        $update->execute([$user['id']]);
        $connection->commit();
        $user['last_login_at'] = gmdate('Y-m-d H:i:s');
        return $user;
    } catch (Throwable $error) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
        throw $error;
    }
}

if (!allowed_ip()) {
    fail(403, 'Admin access is restricted to the configured private IP address.');
}

try {
    $connection = db();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        check_origin();
        check_csrf();
        $action = $_POST['action'] ?? '';

        if ($action === 'setup') {
            $expectedKey = $config['setup_key'] ?? '';
            $providedKey = $_POST['setup_key'] ?? '';
            if (!is_string($expectedKey) || strlen($expectedKey) < 32
                || strpos($expectedKey, 'REPLACE_') === 0
                || !is_string($providedKey) || !hash_equals($expectedKey, $providedKey)) {
                fail(403, 'Setup key is incorrect or has not been configured.');
            }
            $error = valid_admin_input(
                $_POST['name'] ?? null,
                $_POST['email'] ?? null,
                $_POST['password'] ?? null
            );
            if ($error !== null) {
                fail(400, $error);
            }
            $username = is_string($_POST['username'] ?? null)
                ? strtolower(trim($_POST['username'])) : '';
            if ($username !== ADMIN_USERNAME) {
                fail(400, 'Admin username must be ' . ADMIN_USERNAME . '.');
            }
            $connection->beginTransaction();
            try {
                $state = $connection->query(
                    "SELECT meta_value FROM app_meta WHERE meta_key = 'setup_complete' FOR UPDATE"
                );
                if ((string)$state->fetchColumn() === '1') {
                    $connection->rollBack();
                    fail(409, 'Admin setup has already been completed.');
                }
                $insert = $connection->prepare(
                    "INSERT INTO users (name, email, username, password_hash, role, created_at)
                     VALUES (?, ?, ?, ?, 'admin', UTC_TIMESTAMP())"
                );
                $insert->execute([
                    trim(preg_replace('/\s+/u', ' ', $_POST['name'])),
                    strtolower(trim($_POST['email'])),
                    ADMIN_USERNAME,
                    password_hash($_POST['password'], PASSWORD_DEFAULT),
                ]);
                $userId = (int)$connection->lastInsertId();
                $connection->exec(
                    "UPDATE app_meta SET meta_value = '1' WHERE meta_key = 'setup_complete'"
                );
                $connection->commit();
            } catch (Throwable $error) {
                if ($connection->inTransaction()) {
                    $connection->rollBack();
                }
                if ($error instanceof PDOException && $error->getCode() === '23000') {
                    fail(409, 'That email or username is already in use.');
                }
                throw $error;
            }
            session_regenerate_id(true);
            create_admin_session($connection, $userId);
            redirect_admin('Admin account created.');
        }

        if ($action === 'login') {
            $username = is_string($_POST['username'] ?? null)
                ? strtolower(trim($_POST['username']))
                : '';
            $password = is_string($_POST['password'] ?? null)
                ? $_POST['password']
                : '';
            if ($username === '' || strlen($username) > 64 || strlen($password) > 72) {
                fail(400, 'Enter your admin username and password.');
            }
            $user = attempt_login($connection, $username, $password);
            if (!$user) {
                redirect_admin('Sign-in failed. Check your details or wait 15 minutes.');
            }
            session_regenerate_id(true);
            create_admin_session($connection, (int)$user['id']);
            redirect_admin('Signed in.');
        }

        if ($action === 'logout') {
            $token = ($_COOKIE['zalovpn_session'] ?? $_COOKIE['vpnpro_session'] ?? '') ?? '';
            if (is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)) {
                $delete = $connection->prepare(
                    'DELETE FROM account_sessions WHERE token_hash = ?'
                );
                $delete->execute([hash('sha256', $token)]);
            }
            setcookie('zalovpn_session', '', [
                'expires' => time() - 3600,
                'path' => '/',
                'secure' => true,
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
            $_SESSION = [];
            session_destroy();
            redirect_admin('Signed out.');
        }

        if ($action === 'membership') {
            $admin = signed_in_admin($connection);
            if (!$admin) {
                fail(401, 'Sign in with the super-admin account.');
            }
            $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            $membership = $_POST['membership'] ?? '';
            if (!$targetId || !in_array($membership, ['free', 'premium'], true)) {
                fail(400, 'Invalid membership request.');
            }
            if (($_POST['confirmed'] ?? '') !== 'yes') {
                fail(400, 'Confirm the membership change before applying it.');
            }
            $connection->beginTransaction();
            try {
                $find = $connection->prepare(
                    'SELECT * FROM users WHERE id = ? AND disabled = 0 FOR UPDATE'
                );
                $find->execute([$targetId]);
                $target = $find->fetch();
                if (!$target) {
                    $connection->rollBack();
                    fail(404, 'That account does not exist or is disabled.');
                }
                if ($target['membership'] !== $membership) {
                    $update = $connection->prepare(
                        'UPDATE users SET membership = ? WHERE id = ?'
                    );
                    $update->execute([$membership, $targetId]);
                    $audit = $connection->prepare(
                        'INSERT INTO membership_audit
                         (actor_user_id, target_user_id, old_membership, new_membership, changed_at)
                         VALUES (?, ?, ?, ?, UTC_TIMESTAMP())'
                    );
                    $audit->execute([
                        $admin['id'],
                        $targetId,
                        $target['membership'],
                        $membership,
                    ]);
                }
                $connection->commit();
            } catch (Throwable $error) {
                if ($connection->inTransaction()) {
                    $connection->rollBack();
                }
                throw $error;
            }
            redirect_admin('Membership updated and recorded.');
        }
        fail(400, 'Unknown admin action.');
    }

    $complete = setup_complete($connection);
    $admin = $complete ? signed_in_admin($connection) : null;
    $message = is_string($_GET['message'] ?? null) ? $_GET['message'] : '';
    $csrf = csrf_token();
    $users = [];
    $audit = [];
    if ($admin) {
        $statement = $connection->query(
            'SELECT users.*,
                (SELECT COUNT(*) FROM account_sessions
                 WHERE account_sessions.user_id = users.id
                   AND account_sessions.expires_at > UTC_TIMESTAMP()) AS active_sessions
             FROM users
             ORDER BY COALESCE(last_login_at, created_at) DESC, id DESC
             LIMIT 500'
        );
        $users = $statement->fetchAll();
        $audit = $connection->query(
            'SELECT audit.old_membership, audit.new_membership, audit.changed_at,
                    actor.email AS actor_email, target.email AS target_email
             FROM membership_audit AS audit
             JOIN users AS actor ON actor.id = audit.actor_user_id
             JOIN users AS target ON target.id = audit.target_user_id
             ORDER BY audit.id DESC LIMIT 100'
        )->fetchAll();
    }
} catch (Throwable $error) {
    error_log('Zalo VPN admin request failed: ' . $error->getMessage());
    fail(500, 'The admin page could not be loaded. Check the hosting error log.');
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Zalo VPN · Admin</title>
  <style>
    :root{color-scheme:dark;font:14px system-ui,sans-serif;background:#0b0c0f;color:#f5f5f6;--line:#303137;--muted:#a4a6ad;--orange:#ff922b}
    *{box-sizing:border-box}body{margin:0}a{color:inherit;text-decoration:none}
    header{display:flex;justify-content:space-between;align-items:center;padding:16px max(18px,calc((100% - 1120px)/2));border-bottom:1px solid #ffffff14}
    main{width:min(1120px,calc(100% - 32px));margin:32px auto 60px}.brand{font-weight:800;font-size:18px}
    h1{font-size:clamp(28px,5vw,40px);margin:10px 0}.muted{color:var(--muted);line-height:1.6}
    .notice,.panel,.auth{border:1px solid var(--line);border-radius:14px;background:#15161a;padding:16px;margin:14px 0}
    .notice{color:#ecd9c5;background:#21190f}.auth{max-width:480px;margin:45px auto;padding:24px}
    label{display:block;margin:14px 0 6px;font-weight:650}input{width:100%;padding:11px;border:1px solid #414248;border-radius:8px;background:#0d0e11;color:white;font:inherit}
    button{padding:10px 14px;border:0;border-radius:8px;background:var(--orange);color:#241306;font:inherit;font-weight:750;cursor:pointer}
    button.secondary{background:#25262c;color:white;border:1px solid #45464c}form.inline{display:inline}
    .stats{display:grid;grid-template-columns:repeat(4,1fr);gap:10px}.stat{padding:14px;border:1px solid var(--line);border-radius:12px;background:#15161a}
    .stat span{color:var(--muted);font-size:12px}.stat strong{display:block;font-size:24px;margin-top:8px}
    .scroll{overflow:auto}table{width:100%;border-collapse:collapse;min-width:720px}th,td{text-align:left;padding:11px 9px;border-bottom:1px solid #303137}
    th{font-size:11px;color:var(--muted);text-transform:uppercase}td{font-size:13px}.message{color:#ffd18d;min-height:1.4em}
    .pill{display:inline-block;padding:4px 8px;border-radius:20px;background:#27282d}.premium{color:#ffc078;background:#332212}
    @media(max-width:700px){.stats{grid-template-columns:repeat(2,1fr)}header{padding-inline:14px}}
  </style>
</head>
<body>
  <header>
    <a class="brand" href="index.html">Zalo VPN · Admin</a>
    <?php if ($admin): ?>
      <form class="inline" method="post">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="logout">
        <button class="secondary" type="submit">Sign out</button>
      </form>
    <?php endif; ?>
  </header>
  <main>
    <p class="notice"><strong>Private admin.</strong> Admin access requires your allowlisted IP and admin account. Premium is a demo setting only; this does not charge users or start a VPN.</p>
    <p class="message" role="status"><?= h($message) ?></p>

    <?php if (!$complete): ?>
      <section class="auth">
        <h1>Set up the super-admin</h1>
        <p class="muted">One-time setup. Use a unique password with at least 16 characters. Delete or disable this setup path after setup.</p>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="setup">
          <label for="setup-key">One-time setup key</label>
          <input id="setup-key" type="password" name="setup_key" autocomplete="off" required>
          <label for="username">Admin username</label>
          <input id="username" name="username" value="zaloadmin1" autocomplete="username" readonly required>
          <label for="name">Admin name</label>
          <input id="name" name="name" maxlength="80" autocomplete="name" required>
          <label for="email">Admin email</label>
          <input id="email" name="email" type="email" maxlength="254" autocomplete="email" required>
          <label for="password">New admin password (16–72 characters)</label>
          <input id="password" name="password" type="password" minlength="16" maxlength="72" autocomplete="new-password" required>
          <p><button type="submit">Create admin account</button></p>
        </form>
      </section>
    <?php elseif (!$admin): ?>
      <section class="auth">
        <h1>Admin sign in</h1>
        <p class="muted">Sign in with your admin username and special admin password.</p>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="login">
          <label for="username">Admin username</label>
          <input id="username" name="username" maxlength="64" autocomplete="username" required>
          <label for="password">Password</label>
          <input id="password" name="password" type="password" maxlength="72" autocomplete="current-password" required>
          <p><button type="submit">Sign in</button></p>
        </form>
      </section>
    <?php else: ?>
      <?php
        $premiumCount = count(array_filter($users, static function ($user) {
            return $user['membership'] === 'premium';
        }));
      ?>
      <h1>Account management</h1>
      <p class="muted">Signed in as <?= h($admin['username'] ?? $admin['email']) ?>. Review activity and confirm membership changes.</p>
      <section class="stats">
        <div class="stat"><span>Total accounts</span><strong><?= count($users) ?></strong></div>
        <div class="stat"><span>Premium</span><strong><?= $premiumCount ?></strong></div>
        <div class="stat"><span>Free</span><strong><?= count($users) - $premiumCount ?></strong></div>
        <div class="stat"><span>Active sessions</span><strong><?php
          $sessionCount = 0;
          foreach ($users as $user) {
              $sessionQuery = $connection->prepare(
                  'SELECT COUNT(*) FROM account_sessions WHERE user_id = ? AND expires_at > UTC_TIMESTAMP()'
              );
              $sessionQuery->execute([$user['id']]);
              $sessionCount += (int)$sessionQuery->fetchColumn();
          }
          echo $sessionCount;
        ?></strong></div>
      </section>
      <section class="panel">
        <h2>Accounts and sign-in activity</h2>
        <p class="muted">Showing up to 500 accounts. Passwords are never displayed.</p>
        <div class="scroll"><table>
          <thead><tr><th>Member</th><th>Role</th><th>Membership</th><th>Last sign-in</th><th>Session</th><th>Action</th></tr></thead>
          <tbody>
          <?php foreach ($users as $user): ?>
            <tr>
              <td><?= h($user['name']) ?><br><span class="muted"><?= h($user['email']) ?></span></td>
              <td><?= $user['role'] === 'admin' ? 'Super-admin' : 'Member' ?></td>
              <td><span class="pill<?= $user['membership'] === 'premium' ? ' premium' : '' ?>"><?= h(ucfirst($user['membership'])) ?></span></td>
              <td><?= h($user['last_login_at'] ?? 'Never') ?></td>
              <td><?php
                $sessionQuery = $connection->prepare(
                    'SELECT COUNT(*) FROM account_sessions WHERE user_id = ? AND expires_at > UTC_TIMESTAMP()'
                );
                $sessionQuery->execute([$user['id']]);
                echo (int)$sessionQuery->fetchColumn() > 0 ? 'Active' : 'Signed out';
              ?></td>
              <td>
                <?php if (!$user['disabled']): ?>
                  <form class="inline membership-form" method="post">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="membership">
                    <input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>">
                    <input type="hidden" name="membership" value="<?= $user['membership'] === 'premium' ? 'free' : 'premium' ?>">
                    <input type="hidden" name="confirmed" value="yes">
                    <button class="secondary" type="submit"><?= $user['membership'] === 'premium' ? 'Remove Premium' : 'Make Premium' ?></button>
                  </form>
                <?php else: ?>
                  Disabled
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$users): ?><tr><td colspan="6">No accounts yet.</td></tr><?php endif; ?>
          </tbody>
        </table></div>
      </section>
      <section class="panel">
        <h2>Recent membership changes</h2>
        <div class="scroll"><table>
          <thead><tr><th>Changed by</th><th>Member</th><th>Change</th><th>Date (UTC)</th></tr></thead>
          <tbody>
          <?php foreach ($audit as $change): ?>
            <tr>
              <td><?= h($change['actor_email']) ?></td>
              <td><?= h($change['target_email']) ?></td>
              <td><?= h($change['old_membership']) ?> → <?= h($change['new_membership']) ?></td>
              <td><?= h($change['changed_at']) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$audit): ?><tr><td colspan="4">No membership changes yet.</td></tr><?php endif; ?>
          </tbody>
        </table></div>
      </section>
    <?php endif; ?>
  </main>
  <script>
    document.querySelectorAll(".membership-form").forEach((form) => {
      form.addEventListener("submit", (event) => {
        const grant = form.elements.membership.value === "premium";
        const member = form.closest("tr").querySelector("td").textContent.trim();
        if (!confirm(`${grant ? "Grant Premium to" : "Remove Premium from"} ${member}?`)) {
          event.preventDefault();
        }
      });
    });
  </script>
</body>
</html>
