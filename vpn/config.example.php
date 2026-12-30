<?php
// Copy this file OUTSIDE the web root as zalovpn-config.php (one folder above
// the vpn/ folder) and fill in real values there. NEVER commit real secrets.
// Environment variables with the same names override this file:
// STRIPE_PUBLISHABLE_KEY, STRIPE_SECRET_KEY, STRIPE_WEBHOOK_SECRET,
// GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET, FACEBOOK_APP_ID,
// FACEBOOK_APP_SECRET, FACEBOOK_REDIRECT_URI, GOOGLE_REDIRECT_URI,
// AUTH0_DOMAIN, AUTH0_CLIENT_ID, AUTH0_CLIENT_SECRET, AUTH0_CALLBACK_URL,
// APP_ORIGIN,
// MAIL_FROM, WG_AGENT_TOKEN, SHAMCASH_MERCHANT_ACCOUNT,
// SHAMCASH_MERCHANT_NAME, SHAMCASH_SYP_PER_USD, SHAMCASH_API_BASE,
// SHAMCASH_API_TOKEN, SHAMCASH_ORDER_EXPIRY_MINUTES.
return [
    // Backend origin. Use https://app.zalovpn.com when the PHP backend lives
    // on the app subdomain (homepage stays on zalovpn.com). Both origins are
    // allowed to call the API either way.
    'app_origin' => 'https://app.zalovpn.com',
    // From/support address for purchase thank-you emails (MAIL_FROM env).
    'mail' => ['from' => 'support@zalovpn.com'],
    'database' => [
        'host' => 'localhost',
        'name' => 'REPLACE_DB_NAME',
        'user' => 'REPLACE_DB_USER',
        'password' => 'REPLACE_DB_PASSWORD',
    ],
    // OPTIONAL extra admin lock. Empty = OFF (recommended for Jude: phone IPs
    // change). Admin is still protected by the special admin password (16+
    // characters, chosen by Jude in one-time setup), login throttling, and
    // the admin role check. Only add IPs here with a static IP address.
    'admin_allowed_ips' => [],
    // One-time setup key (32+ random chars, e.g. openssl rand -hex 32).
    // Jude pastes it once into the admin setup form together with the special
    // admin password he chooses. Never put the admin password itself here,
    // in chat, or in Git.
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
        // Automatic verification is OFF until these are set. Official Sham
        // Cash API is by request via shamcash.sy (not self-serve). A
        // third-party gateway Jude chooses can also fill these in — the
        // expected contract is documented in SETUP.md. Never commit tokens.
        'api_base' => 'REPLACE_SHAMCASH_API_BASE',
        'api_token' => 'REPLACE_SHAMCASH_API_TOKEN',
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
    'auth0' => [
        // Auth0 (manage.auth0.com) application "Zalo VPN", Regular Web App.
        // Domain is the tenant domain, e.g. dev-xxxx.us.auth0.com.
        // Client secret goes ONLY here (outside web root) or in the
        // AUTH0_CLIENT_SECRET env var — never in chat, never in Git.
        // Dashboard must allow callback https://zalovpn.com/auth/callback
        // (and http://localhost:3000/auth/callback for local dev) and
        // logout https://zalovpn.com (and http://localhost:3000).
        'domain' => 'REPLACE_AUTH0_DOMAIN.auth0.com',
        'client_id' => 'REPLACE_AUTH0_CLIENT_ID',
        'client_secret' => 'REPLACE_AUTH0_CLIENT_SECRET',
        'callback_url' => 'https://zalovpn.com/auth/callback',
    ],
    'facebook' => [
        'app_id' => 'REPLACE_FACEBOOK_APP_ID',
        'app_secret' => 'REPLACE_FACEBOOK_APP_SECRET',
        'redirect_uri' => 'https://zalovpn.com/api.php?path=%2Fapi%2Fauth%2Ffacebook%2Fcallback',
    ],
];
