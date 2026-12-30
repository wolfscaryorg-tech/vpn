-- Zalo VPN billing + points schema (MySQL). api.php/admin.php also create
-- these automatically; this file is for manual setup/review. Run once.
-- Existing tables (users, account_sessions, membership_audit, login_attempts,
-- app_meta) are created by admin.php initialize_tables().

ALTER TABLE users ADD COLUMN username VARCHAR(64) NULL;
ALTER TABLE users ADD UNIQUE KEY users_username_unique (username);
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
    free_eligible TINYINT(1) NOT NULL DEFAULT 0,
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
    speed_tier ENUM('free','premium') NOT NULL DEFAULT 'premium',
    created_at DATETIME NOT NULL,
    revoked_at DATETIME NULL,
    UNIQUE KEY vpn_peers_public_key (public_key),
    UNIQUE KEY vpn_peers_server_ip (server_id, tunnel_ip),
    KEY vpn_peers_user (user_id, status),
    KEY vpn_peers_server (server_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- Sham Cash (شام كاش) orders + audit log. api.php creates these
-- automatically. Unique transaction_id rejects duplicate/reused payments.
CREATE TABLE IF NOT EXISTS shamcash_orders (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS shamcash_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NULL,
    actor VARCHAR(64) NOT NULL,
    event VARCHAR(64) NOT NULL,
    detail VARCHAR(500) NULL,
    created_at DATETIME NOT NULL,
    KEY shamcash_audit_order (order_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Password reset tokens (hashed, 1-hour expiry, single use). api.php also
-- creates this automatically.
CREATE TABLE IF NOT EXISTS password_resets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY password_resets_token (token_hash),
    KEY password_resets_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Family/Business plan seats: owner adds people by email invite.
-- Singular 1 seat, Family 6 total, Business 20 total (owner included).
-- Invite tokens are stored hashed only; pending invites count toward the cap.
CREATE TABLE IF NOT EXISTS plan_seats (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS seat_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    seat_id BIGINT UNSIGNED NULL,
    owner_user_id BIGINT UNSIGNED NOT NULL,
    actor VARCHAR(64) NOT NULL,
    event VARCHAR(64) NOT NULL,
    detail VARCHAR(500) NULL,
    created_at DATETIME NOT NULL,
    KEY seat_audit_owner (owner_user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Free plan locations (default): Frankfurt + London are free_eligible=1
-- (api.php syncs this from FREE_SERVER_SLUGS config on schema ensure).

-- Live presence for admin stats (admin-live.html): hashed random visitor id
-- only, no IP/user-agent stored; rows pruned after 1 day by api.php.
CREATE TABLE IF NOT EXISTS presence_sessions (
    session_hash CHAR(64) NOT NULL PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,
    page VARCHAR(128) NULL,
    first_seen_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    KEY presence_last_seen (last_seen_at),
    KEY presence_user (user_id, last_seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- Usernames + admin team access (api.php also creates these automatically).
-- users.username is unique; owner admin is zaloadmin1.
CREATE TABLE IF NOT EXISTS team_members (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  team_role ENUM('admin','support','viewer') NOT NULL,
  added_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY team_members_user (user_id),
  KEY team_members_role (team_role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS team_audit (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  actor_user_id BIGINT UNSIGNED NULL,
  target_user_id BIGINT UNSIGNED NULL,
  action VARCHAR(64) NOT NULL,
  detail VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  KEY team_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- plan_seats.invite_username VARCHAR(64) NULL is added by api.php migration.

-- Admin account controls: suspend + free upgrade (api.php migration adds
-- these automatically; listed here for manual setup/review).
-- ALTER TABLE users ADD COLUMN suspended_at DATETIME NULL;
-- ALTER TABLE users ADD COLUMN suspended_reason VARCHAR(500) NULL;
-- ALTER TABLE users ADD COLUMN suspended_until DATETIME NULL;
-- ALTER TABLE users ADD COLUMN free_grant_plan VARCHAR(32) NULL;
-- ALTER TABLE users ADD COLUMN free_grant_until DATETIME NULL;
-- ALTER TABLE users ADD COLUMN free_grant_by BIGINT UNSIGNED NULL;
-- Free upgrade = membership premium + subscription_status 'comp' +
-- current_period_end = free_grant_until. No payment, no revenue.
CREATE TABLE IF NOT EXISTS account_audit (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  actor_user_id BIGINT UNSIGNED NULL,
  target_user_id BIGINT UNSIGNED NULL,
  action VARCHAR(64) NOT NULL,
  detail VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  KEY account_audit_created (created_at),
  KEY account_audit_target (target_user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
