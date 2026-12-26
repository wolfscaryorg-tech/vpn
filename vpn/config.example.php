<?php
// Copy this file OUTSIDE the web root as zalovpn-config.php (one folder above
// the vpn/ folder) and fill in real values there. NEVER commit real secrets.
// Environment variables with the same names override this file:
// STRIPE_PUBLISHABLE_KEY, STRIPE_SECRET_KEY, STRIPE_WEBHOOK_SECRET,
// GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET, FACEBOOK_APP_ID,
// FACEBOOK_APP_SECRET, FACEBOOK_REDIRECT_URI, GOOGLE_REDIRECT_URI, APP_ORIGIN,
// MAIL_FROM, WG_AGENT_TOKEN.
return [
    'app_origin' => 'https://zalovpn.com',
    // From/support address for purchase thank-you emails (MAIL_FROM env).
    'mail' => ['from' => 'support@zalovpn.com'],
    'database' => [
        'host' => 'localhost',
        'name' => 'REPLACE_DB_NAME',
        'user' => 'REPLACE_DB_USER',
        'password' => 'REPLACE_DB_PASSWORD',
    ],
    'admin_allowed_ips' => ['REPLACE_YOUR_IP'],
    'setup_key' => 'REPLACE_WITH_32_PLUS_RANDOM_CHARS',
    'stripe' => [
        // TEST keys only until live onboarding is finished. Live keys are
        // rejected by api.php on purpose.
        'publishable_key' => 'pk_test_REPLACE_ME',
        'secret_key' => 'sk_test_REPLACE_ME',
        'webhook_secret' => 'whsec_REPLACE_ME',
        // Optional: override price IDs after recreating plans in live mode.
        // 'prices' => ['singular' => ['monthly' => 'price_...', 'annual' => 'price_...']],
    ],
    'google' => [
        'client_id' => 'REPLACE_GOOGLE_CLIENT_ID.apps.googleusercontent.com',
        'client_secret' => 'REPLACE_GOOGLE_CLIENT_SECRET',
        'redirect_uri' => 'https://zalovpn.com/account.html',
    ],
    'wireguard' => [
        // Shared secret between this site and each VPN server's agent
        // (server/zalovpn-agent.sh). 32+ random chars, e.g. openssl rand -hex 32.
        // Env override: WG_AGENT_TOKEN. Never commit the real value.
        'agent_token' => 'REPLACE_WITH_32_PLUS_RANDOM_CHARS',
    ],
    'facebook' => [
        'app_id' => 'REPLACE_FACEBOOK_APP_ID',
        'app_secret' => 'REPLACE_FACEBOOK_APP_SECRET',
        'redirect_uri' => 'https://zalovpn.com/api.php?path=%2Fapi%2Fauth%2Ffacebook%2Fcallback',
    ],
];
