# Zalo VPN site setup

Stack: PHP + MySQL + plain HTML/JS. Design unchanged (dark/orange, Play
auto-connect). Servers are not live yet; checkout is Stripe **test mode** only
until live onboarding is done.

## Plans (agreed)
- Singular: 1 person, 1 device — $4.99/month or $35.88/year
- Family Pack: up to 6 people, 1 device each — $9.99/month or $71.88/year
- Business Pack: up to 20 people, 1 device each — $24.99/month or $179.88/year
- All locations, automatic best-server switching.
- Points: earn 10 per $1 paid, 100 points = $1 off renewal, automatic earn on
  `invoice.paid`, automatic apply on renewal `invoice.created` (one-time
  Stripe coupon for the points amount, Stripe charges only the remainder),
  12-month expiry, reversal on refund. Idempotent via webhook event table +
  unique source keys.

## Config / secrets
Copy `config.example.php` to `zalovpn-config.php` **one folder above** the
web root (never commit real values), or set environment variables:
`STRIPE_PUBLISHABLE_KEY`, `STRIPE_SECRET_KEY`, `STRIPE_WEBHOOK_SECRET`,
`GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `FACEBOOK_APP_ID`,
`FACEBOOK_APP_SECRET`, `FACEBOOK_REDIRECT_URI`, `GOOGLE_REDIRECT_URI`,
`APP_ORIGIN=https://zalovpn.com`, `MAIL_FROM=support@zalovpn.com` (optional),
`WG_AGENT_TOKEN` (WireGuard server agent secret, below).
`api.php` rejects live Stripe keys on purpose until onboarding is finished.

## Stripe (test mode)
1. Use the renamed **Zalo VPN** test account that already holds Singular /
   Family Pack / Business Pack test prices (ignore the empty second account).
2. Developers → API keys: copy the **test** publishable + secret keys into
   config/env.
3. Developers → Webhooks → Add endpoint:
   `https://zalovpn.com/api.php?path=%2Fapi%2Fwebhooks%2Fstripe`
   Events: `invoice.created`, `invoice.paid`, `invoice.voided`,
   `invoice.payment_failed`, `charge.refunded`,
   `checkout.session.completed`, `customer.subscription.updated`,
   `customer.subscription.deleted`. Copy the signing secret (`whsec_...`)
   into config/env.
4. Checkout is Embedded Checkout: card is entered on zalovpn.com inside
   Stripe's iframe. Test card: `4242 4242 4242 4242`, any future date/CVC.
5. Live mode later: finish business/identity/bank onboarding in that same
   account, recreate the 3 plans/prices in live mode, put live price IDs in
   `config['stripe']['prices']`, switch keys, and remove the test-only key
   check in `stripe_test_settings()`.

## Purchase thank-you email
On Stripe `invoice.paid` (first purchase and every renewal), `api.php`
automatically emails the customer a branded Zalo VPN thank-you: plan name,
amount paid, renewal date, points earned, logo, social links
(Instagram/X/Facebook/YouTube @zalovpn) and the support address. Renewals
say "Thank you for renewing". HTML + plain-text multipart, sent with PHP
`mail()` from `MAIL_FROM` (default `support@zalovpn.com`, also used as
Reply-To/support contact). Idempotent: a `sent_emails` row keyed by invoice
is claimed before sending, so webhook retries never double-send; if `mail()`
fails the claim is released and the webhook returns 500 so Stripe retries.

For real delivery the hosting must be able to send mail as zalovpn.com:
create the `support@zalovpn.com` mailbox, and set up SPF, DKIM and DMARC DNS
records for the domain (your mail host gives the exact values). Without
them, thank-you emails will land in spam or be rejected. No SMTP credentials
are stored in the code; if the host requires authenticated SMTP instead of
PHP `mail()`, switch the sender in `send_purchase_thank_you_email()` then.

## Cancel your plan
Signed-in members with an active paid plan see **Cancel your plan** on
`account.html` (deep link: `https://zalovpn.com/account.html#cancel`, which
scrolls to and highlights the cancel section; sign-in is required first).
Cancelling calls `POST /api/subscription/cancel`, which sets Stripe
`cancel_at_period_end=true` — the member keeps Premium access and their
points until the end of the paid period, then the plan ends with no further
charge. The account page then shows "Cancels on <date>" with a **Keep my
plan** button (`POST /api/subscription/resume`, sets
`cancel_at_period_end=false`). State is stored on `users`
(`cancel_at_period_end`, `canceled_at`, `current_period_end`) and kept in
sync by the `customer.subscription.updated` / `customer.subscription.deleted`
webhooks. No active subscription / already-cancelled requests are handled
gracefully (idempotent responses, no double Stripe calls).

**Downloaded macOS app:** the repo only contains the compiled
`VPN-Pro-macOS-arm64.dmg` — there is no app source (no Electron/Swift/etc.)
to modify, and the binary must not be edited, so no Settings screen could be
added to it from here. In the app source on Jude's computer, add a
**Settings** screen/section containing: Account (email, plan name, renewal
date, points balance), **Settings → Cancel your plan / Keep my plan**,
Auto-connect on app start, Kill switch, Launch at login, Notifications
(toggles), Protocol (WireGuard/OpenVPN), Server location (Auto best / manual
list: Frankfurt, London, Tel Aviv, New Jersey, Los Angeles, Singapore),
Support (support@zalovpn.com), Follow Zalo VPN social links
(Instagram/X/Facebook/YouTube @zalovpn), App version / Check for updates, and
Sign out. Toggles that cannot work until the servers/app wiring exist must be
stored as preferences only and marked "coming soon" — never fake VPN
functionality. The website account page (`account.html#settings`) already
implements this Settings list with device-local preferences. The app's
Cancel your plan button opens
`https://zalovpn.com/account.html#cancel` in the browser (the app cannot
share the website login session), or calls the same
`POST /api/subscription/cancel` endpoint if the app gains its own signed-in
session. Until then, cancelling from inside the downloaded app is not
possible; the website account page (and Settings → Cancel your plan in the
installable web app, `preview.html`) is the route.

**Custom macOS installer:** `macos/` (repo root) has the branded DMG
setup — dark/orange background ("Drag Zalo VPN to Applications"),
`generate_background.py` to redraw it, and `make-dmg.sh` to build
`Zalo-VPN.dmg` from the built `.app` on Jude's Mac
(`brew install create-dmg` once, then `./make-dmg.sh "/path/to/Zalo VPN.app"`).
Unsigned builds need right-click → Open on first launch; signing +
notarization needs the Apple Developer Program ($99/yr). Full steps in
`macos/README.md`. The old `VPN-Pro-macOS-arm64.dmg` binary is untouched.

## WireGuard VPN servers
Full backend is in `server/` (repo root): `install-wireguard.sh` (idempotent
Ubuntu/Debian install, NAT, keys generated on-server only), `peerctl.sh`
(manual add/remove/list peers + client config/QR for testing), and
`zalovpn-agent.sh` + systemd timer (syncs paid peers from this site to wg0
every minute, removes cancelled/refunded peers, reports load). Exact
per-location steps (Vultr firewall UDP 51820, SSH, install, phone test,
agent token/slug) are in `server/README.md`.

Site API (`api.php`): `GET /api/vpn/servers` (locations + load + best pick),
`POST /api/vpn/config` (signed-in paid member sends the device-generated
public key; 1 active peer per account = 1 device per person; returns tunnel
config), `POST /api/vpn/revoke`, plus agent-only
`GET /api/vpn/agent/peers` and `POST /api/vpn/agent/report` guarded by
`WG_AGENT_TOKEN`. Best server = nearest + least loaded; a location is
"launching soon" until its agent reports in (stale >5 min = excluded).
Set the same token in site config/env and `/etc/zalovpn/agent.env` on each
server. No servers are bought yet, so nothing here is live.

## Google sign-in (Jude must do this in Google Cloud Console)
1. console.cloud.google.com → create/select a project (e.g. "Zalo VPN").
2. APIs & Services → OAuth consent screen: External, app name "Zalo VPN",
   support email, app domain `zalovpn.com`, privacy policy + terms URLs.
   Add scopes `openid`, `email`, `profile`. Publish the app (or add test
   users while in Testing).
3. APIs & Services → Credentials → Create credentials → OAuth client ID →
   Web application.
   - Authorized JavaScript origins: `https://zalovpn.com`
     (and `http://localhost:3000` for local dev if needed).
   - Authorized redirect URIs: `https://zalovpn.com/account.html`
     (used by the authorization-code flow; the on-page Google button uses
     Google Identity Services with the JS origin above).
4. Copy Client ID + Client secret into config/env
   (`GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`). Never paste them in chat.
5. Server verifies the ID token with Google (audience, issuer, expiry,
   verified email) and creates/links the account by verified email.

## Facebook sign-in (Jude must do this in Meta for Developers)
1. developers.facebook.com → My Apps → Create App → type "Consumer"
   (or "Authenticate and request data from users with Facebook Login").
   App name "Zalo VPN", contact email.
2. Add product **Facebook Login** → Settings.
3. Valid OAuth Redirect URIs — add exactly:
   `https://zalovpn.com/api.php?path=%2Fapi%2Fauth%2Ffacebook%2Fcallback`
   (must match `FACEBOOK_REDIRECT_URI` character for character).
4. Settings → Basic: App Domains `zalovpn.com`, Privacy Policy URL,
   Terms of Service URL, app icon. Copy App ID + App Secret into config/env
   (`FACEBOOK_APP_ID`, `FACEBOOK_APP_SECRET`). Never paste them in chat.
5. App Review: `email` + `public_profile` are default permissions; switch
   the app to **Live** mode when ready for real users.
6. Flow: button → Facebook dialog (state-checked) → code exchanged
   server-side → profile email verified by Facebook → account created/linked
   by email, same as Google.

GitHub sign-in was intentionally **not** added for customers (most VPN
customers don't have GitHub). Apple sign-in can be added later in the same
`social_sign_in()` pattern.

## Database
MySQL. `admin.php` creates base tables; `api.php`/`admin.php` add billing +
points tables/columns automatically (`schema.sql` is the same DDL for manual
setup). First run: open `admin.php` from an allowed IP, create the admin with
the setup key, then member signup/Google/Facebook open up.

## Still needed before real launch
- Buy/connect zalovpn.com + hosting with HTTPS + PHP cURL + MySQL.
- Stripe live onboarding (above) — test mode cannot take real money.
- Google + Facebook app credentials (above).
- VPN servers (none bought yet): backend + agent are built (`server/`),
  but locations stay "launching soon" until servers exist and agents report
  in; app tunnel wiring (wireguard-android etc.) still to do, Play button
  is still a preview and says so.
- Rename the downloadable app files (`VPN-Pro-*.dmg/.exe`) when rebuilding
  the apps; filenames were left untouched.

## Privacy Policy & Terms URLs (for stores / Meta)
Once the site is live on zalovpn.com, use these exact URLs:
- Privacy Policy: `https://zalovpn.com/privacy.html`
- Terms of Service: `https://zalovpn.com/terms.html`

Use them for: Google Play Console (privacy policy), Uptodown listing,
Meta for Developers app settings (Privacy Policy URL + Terms of Service URL),
and any other store. Pages are `vpn/privacy.html` and `vpn/terms.html`,
linked from the site and account footers.
