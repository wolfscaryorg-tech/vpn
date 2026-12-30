<?php
// Copy this file OUTSIDE the web root as zalovpn-config.php (one folder above
// the vpn/ folder) and fill in real values there. NEVER commit real secrets.
// Environment variables with the same names override this file:
// STRIPE_PUBLISHABLE_KEY, STRIPE_SECRET_KEY, STRIPE_WEBHOOK_SECRET,
// GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET, FACEBOOK_APP_ID,
// FACEBOOK_APP_SECRET, FACEBOOK_REDIRECT_URI, GOOGLE_REDIRECT_URI, APP_ORIGIN,
// MAIL_FROM, WG_AGENT_TOKEN, SHAMCASH_MERCHANT_ACCOUNT,
// SHAMCASH_MERCHANT_NAME, SHAMCASH_SYP_PER_USD, SHAMCASH_API_BASE,
// SHAMCASH_API_TOKEN, SHAMCASH_ACCOUNT_ID, SHAMCASH_WEBHOOK_SECRET,
// SHAMCASH_ORDER_EXPIRY_MINUTES.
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
    'shamcash' => [
        // Sham Cash (شام كاش) for Syria customers without credit cards.
        // Jude: put YOUR OWN Sham Cash account number here. Until then the
        // Sham Cash button honestly says checkout is launching soon.
        'merchant_account' => 'REPLACE_YOUR_SHAMCASH_ACCOUNT',
        'merchant_name' => 'Zalo VPN',
        // PLACEHOLDER exchange rate (SYP per 1 USD) — set the real rate you
        // want to charge at and keep it updated; orders lock the rate in.
        'syp_per_usd' => 15000,
        // Automatic verification via shamcash-api.com (INDEPENDENT platform,
        // not official ShamCash) is OFF until api_token + account_id are set
        // here or in env. Jude: link your ShamCash account by QR in their
        // dashboard, activate its plan, ROTATE the API key, and put the fresh
        // token ONLY in this server config/env — never in chat or Git.
        // account_id is the linked account's id from their dashboard/API.
        // webhook_secret is the signing_secret returned when registering
        // https://zalovpn.com/api/shamcash/webhook (see SETUP.md).
        'api_base' => 'https://api.shamcash-api.com/v1',
        'api_token' => 'REPLACE_SHAMCASH_API_TOKEN',
        'account_id' => 'REPLACE_SHAMCASH_ACCOUNT_ID',
        'webhook_secret' => 'REPLACE_SHAMCASH_WEBHOOK_SECRET',
        'order_expiry_minutes' => 60,
    ],
    'free' => [
        // Free plan: real connection, slower, limited locations, ads.
        'speed_mbps' => 10,
        'server_slugs' => 'frankfurt,london',
    ],
    'ads' => [
        // NO ad network is signed up yet. After Jude chooses one (e.g.
        // Google AdSense needs the live domain + approval), put the
        // provider name + publisher ID here. Until then free users see a
        // clearly marked ad placeholder; Premium never sees ads.
        'provider' => 'REPLACE_AD_PROVIDER',
        'publisher_id' => 'REPLACE_AD_PUBLISHER_ID',
    ],
    'facebook' => [
        'app_id' => 'REPLACE_FACEBOOK_APP_ID',
        'app_secret' => 'REPLACE_FACEBOOK_APP_SECRET',
        'redirect_uri' => 'https://zalovpn.com/api.php?path=%2Fapi%2Fauth%2Ffacebook%2Fcallback',
    ],
];
