-- Zalo VPN billing + points schema (MySQL). api.php/admin.php also create
-- these automatically; this file is for manual setup/review. Run once.
-- Existing tables (users, account_sessions, membership_audit, login_attempts,
-- app_meta) are created by admin.php initialize_tables().

ALTER TABLE users ADD COLUMN stripe_customer_id VARCHAR(64) NULL;
ALTER TABLE users ADD COLUMN google_sub VARCHAR(64) NULL;
ALTER TABLE users ADD COLUMN facebook_id VARCHAR(64) NULL;
ALTER TABLE users ADD COLUMN plan VARCHAR(32) NULL;
ALTER TABLE users ADD COLUMN plan_interval VARCHAR(16) NULL;
ALTER TABLE users ADD COLUMN subscription_status VARCHAR(32) NULL;
ALTER TABLE users ADD COLUMN stripe_subscription_id VARCHAR(64) NULL;
ALTER TABLE users ADD COLUMN current_period_end DATETIME NULL;
-- Cancel-at-period-end state, synced from Stripe subscription webhooks.
ALTER TABLE users ADD COLUMN cancel_at_period_end TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN canceled_at DATETIME NULL;

CREATE TABLE IF NOT EXISTS stripe_webhook_events (
    stripe_event_id VARCHAR(64) NOT NULL PRIMARY KEY,
    event_type VARCHAR(100) NOT NULL,
    received_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Points: earn 10 per $1 paid, 100 points = $1 off renewal, expire 12 months.
CREATE TABLE IF NOT EXISTS points_lots (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS points_ledger (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    delta_points INT NOT NULL,
    reason VARCHAR(64) NOT NULL,
    source_key VARCHAR(128) NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY points_ledger_source (source_key),
    KEY points_ledger_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS points_reservations (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Purchase thank-you emails: one row per paid invoice, claimed before
-- sending so Stripe webhook retries never double-send.
CREATE TABLE IF NOT EXISTS sent_emails (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- WireGuard VPN backend: server catalog + per-device peers.
-- api.php creates these automatically and seeds the 6 launch locations as
-- launching_soon; a location goes online when its agent reports in.
CREATE TABLE IF NOT EXISTS vpn_servers (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One active row per account = 1 device per person. Client private keys are
-- generated on-device and never stored here (public key + preshared only).
CREATE TABLE IF NOT EXISTS vpn_peers (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
