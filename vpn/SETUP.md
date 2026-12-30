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

## Family / Business seats (add your people)
The buyer adds people on their account page (**Your people**,
`account.html#people`): Singular = 1 seat (owner only), Family Pack = 6
seats total, Business Pack = 20 seats total, owner included in both.
Each person has their own account and 1 device (1 WireGuard peer).
Pending invites count toward the cap, so it is a hard limit.

Flow: owner enters an email -> branded invite email ("You've been invited
to a Zalo VPN Family Pack" / "...Business Pack", owner name, logo, Follow
Zalo VPN social links, Made by Zalo) with an accept link valid 7 days
(token stored hashed only) -> invitee signs up or signs in (email, Google
or Facebook) with that exact email -> seat activates Premium inherited
from the owner's plan/period, no separate payment. Points stay with the
owner. Owner can resend/cancel invites and remove members (removal
revokes Premium + the WireGuard peer immediately, agent sync ~60s).
Members can leave their seat; they cannot invite others or cancel the
owner's plan.

Propagation (`sync_owner_seats()` in `api.php`, audit in `seat_audit`):
renewal extends members; cancel-at-period-end keeps everyone until period
end, then `customer.subscription.deleted` ends seats; full refund ends
owner + seats; Sham Cash period passing ends seats lazily on next account
load / VPN config request; downgrade (e.g. Business -> Family) cancels
newest pending invites first, then removes newest members, until the new
cap fits; upgrade simply raises the cap. Admin account list shows seats
used/total and whose plan a member is on. Invite emails need the same
mailbox + SPF/DKIM/DMARC setup as the thank-you email; if sending fails
the seat stays reserved and the owner can resend.

## Free plan + ads + Upgrade chart
Free really connects (at server launch): 1 device, free-eligible locations
only (default Frankfurt + London, `FREE_SERVER_SLUGS`), speed capped
(default 10 Mbps, `FREE_SPEED_MBPS`; agent applies `tc` HTB per free peer,
upgrade removes it next sync), ads, daily free points, no seats, standard support.
Free points: signed-in Free users claim 5/day (`POST /api/points/free-daily-claim`,
account page button), once per UTC day server-side, idempotent via
`points_lots.source_key = free-daily:<user>:<date>`, free-earned balance
capped at 300 ($3), same 12-month expiry and 100 = $1 redemption as paid
points (Stripe first-upgrade `subscription_create` + renewal invoices,
Sham Cash orders). Premium users cannot claim daily points.
Premium: all 6 locations, full speed, no ads, auto best-server, points (10/$1),
seats on Family/Business, priority support (Jude must actually answer
Premium first for that claim to stay truthful). Pressing **Upgrade** (Free
card / account page / ad slot) opens the Free vs Premium chart with ✕/✓
rows. Backend: `/api/vpn/config` returns `tier`, `speedLimitMbps`, `ads`;
agent peers carry `speedTier`/`speedLimitMbps`.

**Ads decision still needed:** no ad network is signed up. Site/app show a
clearly marked placeholder to Free users only. Options: Google AdSense
(needs live zalovpn.com + approval, ads.txt, privacy disclosure — ad
networks collect cookie/device data, so the "no selling data" line must be
reworded before enabling), or direct/sponsor ads Jude sells himself (no
third-party tracking). Fill `ads.provider`/`ads.publisher_id` in config
only after choosing; update privacy.html first. Abuse: 1 account = 1
device; add email verification before public free launch.

## Sham Cash (شام كاش) checkout — Syria, no credit card
Second checkout option beside Stripe, for customers in Syria. Each plan card
has **Pay with Sham Cash**: it creates a pending order with the exact SYP
amount (USD price × configured exchange rate, points discount on renewals),
shows Jude's merchant Sham Cash account, and asks for the transaction ID +
sender number.

**Automatic verification — honest status:** Sham Cash's official API is by
request via shamcash.sy (not self-serve, no public docs found 2026-12-26).
Third-party gateways exist that verify a transaction ID against the
merchant's own Sham Cash account, but none is official and none is signed up
or recommended here. So the code has two modes:
- **No API configured (default):** submitted payments go to the admin manual
  queue in `admin.html` ("Sham Cash payments"). Confirm only after seeing the
  exact SYP amount arrive with that transaction ID; confirming activates the
  plan + points + thank-you email. Reject wrong/partial amounts.
- **API configured:** set `SHAMCASH_API_BASE` + `SHAMCASH_API_TOKEN` and the
  provider is called as `POST {base}/verify` with Bearer token and
  `{transaction_id, amount_syp, recipient_account, sender_number}`, expecting
  `{verified, amount_syp, recipient_account, timestamp, reason?}`. Amount,
  recipient and timestamp window are re-checked server-side; only an exact
  match auto-activates. Provider down = order parks in the manual queue.
  To get the official API: contact Sham Cash via shamcash.sy, ask for
  merchant/API access for Zalo VPN, and adapt the field names in
  `shamcash_verify_with_provider()` if their contract differs.

Config (env or `config['shamcash']`): `SHAMCASH_MERCHANT_ACCOUNT` (Jude's own
account — placeholder until set, button says launching soon),
`SHAMCASH_MERCHANT_NAME`, `SHAMCASH_SYP_PER_USD` (**placeholder rate in
config.example.php — set the real rate and keep it updated**; each order
locks its rate), `SHAMCASH_API_BASE`, `SHAMCASH_API_TOKEN`,
`SHAMCASH_ORDER_EXPIRY_MINUTES` (default 60).

Rules enforced: exact amount only (paying $1 toward a $4.99 plan stays
pending, no activation, clear message), duplicate/reused transaction IDs
rejected, expired orders cannot be paid, every step audit-logged in
`shamcash_audit`. **No auto-recurring:** Sham Cash cannot charge again by
itself, so the plan ends at period end and the customer pays again to renew
(points discount applies then). Send renewal reminders by email a few days
before `current_period_end` (not built yet — manual for now).

Test flow: set merchant account + rate in config, sign in as a member, tap
Pay with Sham Cash on Singular, check the SYP amount, submit a fake
transaction ID, then confirm/reject it in `admin.html` and verify plan,
points and thank-you email. Never test-confirm a payment you did not receive.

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

## Auth0 sign-in (application "Zalo VPN", Regular Web App, PHP)
Tenant in use for testing: `dev-c02ghft76urb6fd7` (DEVELOPMENT — fine for
testing, create/use a production tenant before real launch). In
manage.auth0.com → Applications → Zalo VPN → Settings:
- Allowed Callback URLs:
  `https://zalovpn.com/auth/callback, http://localhost:3000/auth/callback`
- Allowed Logout URLs: `https://zalovpn.com, http://localhost:3000`
- Allowed Web Origins: `https://zalovpn.com, http://localhost:3000`
Fill config/env (outside web root / hosting env only, never chat or Git):
`AUTH0_DOMAIN` (tenant domain, e.g. `dev-c02ghft76urb6fd7.us.auth0.com` —
copy the exact domain shown in the dashboard), `AUTH0_CLIENT_ID`,
`AUTH0_CLIENT_SECRET`, `AUTH0_CALLBACK_URL`
(`https://zalovpn.com/auth/callback`; locally
`http://localhost:3000/auth/callback`). Until all four hold real values the
account page button honestly says "coming soon".
Flow: `/auth/login` → Auth0 (state + nonce + PKCE S256) → `/auth/callback`
exchanges the code server-side, verifies the ID token's RS256 signature
against the tenant JWKS plus issuer/audience/expiry/nonce, requires a
verified email, creates/links the user by `auth0_sub`/email, starts the
normal Zalo VPN session. `/auth/logout` clears the local session and
redirects through Auth0 logout. Locally `router.php` maps `/auth/*`;
production hosting must rewrite `/auth/login|callback|logout` to
`api.php?path=/api/auth/auth0/start|callback|logout` (or point
`AUTH0_CALLBACK_URL` and the dashboard at the api.php form).
Google through Auth0: the dashboard Google connection with Auth0 developer
keys is testing-only; production needs Jude's own Google OAuth client keys
in that connection (no Google Cloud billing/trial needed for OAuth).

GitHub sign-in was intentionally **not** added for customers (most VPN
customers don't have GitHub). Apple sign-in can be added later in the same
`social_sign_in()` pattern.

## Database
MySQL. `admin.php` creates base tables; `api.php`/`admin.php` add billing +
points tables/columns automatically (`schema.sql` is the same DDL for manual
setup). First run: open `admin.php` once (creates the tables), then create
the admin account on the admin page with the setup key (see "Comfortable
admin" below); member signup/Google/Facebook open up after that.

## Still needed before real launch
- Buy/connect zalovpn.com + hosting with HTTPS + PHP cURL + MySQL.
- Stripe live onboarding (above) — test mode cannot take real money.
- Google + Facebook app credentials (above), Auth0 config values (above).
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

## Site functionality audit (2026-12-26)

- Every page/button/link was audited: mobile menu, Features/How-it-works/
  Compare-plans sections, live server-status badges from `/api/vpn/servers`,
  download buttons that say "coming soon" instead of 404ing when a build is
  not uploaded yet, checkout close/copy buttons, Sham Cash input validation.
- Account page: show/hide password, **Forgot password** (emailed one-hour
  reset link, hashed token in `password_resets`, max 3/hour, generic
  response, all sessions signed out on reset), **Change password** in
  Settings (other devices signed out), terms checkbox on signup.
  Reset emails use PHP `mail()` from `MAIL_FROM` — same mailbox +
  SPF/DKIM/DMARC requirement as the thank-you email.
- API URLs are relative (`api.php?path=...`) so the site also works from a
  subfolder. Clean `/api/...` URLs work via `vpn/router.php` locally:
  `php -S localhost:3000 -t vpn vpn/router.php` (set `APP_ORIGIN` to your
  localhost origin, or leave it unset, for local POST testing; production
  https `APP_ORIGIN` disables the localhost allowance).
- `GET /api/health` returns `{"ok":true}` for uptime checks.
- Service worker is network-first and never caches API responses, so page
  updates show immediately and account data is never stored in the cache.
- Still not live until domain/hosting/keys/servers exist: Stripe live
  payments, Google/Facebook sign-in keys, Sham Cash merchant account + rate,
  WireGuard servers, hosted APK/Windows installer.

## Admin live stats (admin-live.html)

- `vpn/admin-live.html` (linked from admin as **Live stats**) shows, for the
  super-admin only (same admin account as `admin.html`; optional IP allowlist applies to both):
  visitors online now (heartbeat in last 5 minutes), signed-in vs anonymous,
  total/free/paid users by plan, seat members, MRR/ARR estimate from active
  subscriptions, points outstanding, pending Sham Cash orders, seats
  used/capacity, new signups today/7 days, active VPN peers per server with
  server status/load, and a people table (name, email, plan, online now,
  page, last seen). It auto-refreshes every 15 seconds.
- Data comes from `GET /api/admin/stats` (admin-only). Presence comes from
  `POST /api/presence` heartbeats on the homepage/account page every 30s:
  a random per-tab visitor id, stored hashed in `presence_sessions`, linked
  to the account when signed in. **No IP address or user-agent is stored**,
  and rows are pruned after 1 day.
- Numbers are only real once the site is hosted with the database (and
  servers reporting for peer/load numbers); before launch they read zero /
  launching soon, honestly.

## Zalo Robot support chat (support-robot.js)

- `vpn/support-robot.js` adds a floating **Support chat** button (bottom
  right) to the homepage, account, privacy, and terms pages. It is clearly
  labeled **Zalo Robot — automated support**; it is not a human or a live
  agent and never claims to be.
- Answers are built into the file (keyword matching in the visitor's
  browser): plans/prices, free plan, points, seat invites, cancelling,
  downloads, server locations, Sham Cash vs Stripe, sign-in, and the
  support email. There is **no external AI API and no API key**, and
  nothing a visitor types is sent anywhere or stored.
- To edit answers, change the text in `SUPPORT_KNOWLEDGE` at the top of
  `support-robot.js` and re-upload the file. Keep prices/facts in sync
  with `preview.html`. Quick-reply buttons are in `QUICK_REPLIES`.
- Human help stays email: `support@zalovpn.com` (mailbox + SPF/DKIM/DMARC
  still required, see the thank-you email section).


## Comfortable admin — app.zalovpn.com + special admin password

Jude's daily page is the admin page: Sham Cash payments waiting for manual
confirmation are first, with big Confirm/Reject buttons sized for a phone.
Sham Cash stays **manual** — Jude checks his Sham Cash app, then confirms on
the website. No automatic ShamCash API is connected.

### Where it lives
- Homepage stays on **zalovpn.com** (GitHub Pages preview for now).
- The PHP backend (login, checkout, admin) goes on **app.zalovpn.com**:
  1. Create the subdomain at the PHP/MySQL host and point DNS to it in
     Spaceship (the host shows the exact A/CNAME record; creating the
     subdomain itself is free).
  2. Upload the contents of `vpn/` into the subdomain's folder, including
     `.htaccess` (clean `/admin` and `/api/...` URLs on Apache hosts).
  3. Copy `config.example.php` to `zalovpn-config.php` **outside the web
     root** (one folder above the uploaded files) and fill in the database
     values, `setup_key`, Sham Cash merchant account + real SYP rate.
     Set `app_origin` to `https://app.zalovpn.com`. Secrets never go in
     chat or Git. (If the host forces the config inside the web root, the
     shipped `.htaccess` denies web access to it, and the file only returns
     an array so it prints nothing — still prefer outside the web root.)
  4. Enable HTTPS/SSL for app.zalovpn.com in the host panel (free on most
     hosts) — admin sign-in cookies are Secure + HttpOnly + SameSite=Strict.
  5. Open `https://app.zalovpn.com/admin.php` once to create the tables,
     then go to `https://app.zalovpn.com/admin`.

### Free PHP/MySQL host notes (e.g. InfinityFree) and limits
- Free tier is enough to launch/test: PHP + MySQL, own domain/subdomain,
  free SSL, no card. Verify the plan live in Jude's account/region before
  relying on it — free tiers change.
- Known InfinityFree-style limits: ~50,000 hits/day then the site is
  suspended ~24 hours, no email accounts/cron/SSH, small file-size caps,
  inactivity suspension, and a bot check that can break payment callbacks
  and API calls from other servers. Fine for manual Sham Cash confirmation;
  move to paid hosting once real customers depend on it.
- GitHub Pages cannot run this backend (static only) — that is why the
  backend needs the subdomain host above.

### Special admin password (Jude chooses it, once)
1. First visit to `/admin` shows **Create your admin account** (setup form).
2. Jude enters his name, admin email, the **special admin password he
   chooses (16–72 characters)**, and the `setup_key` from server config.
   The password is stored only as a secure hash in the database — never in
   chat, repo, or config. There is no default password. Setup works once.
3. After that, `/admin` is a simple sign-in: admin email + special admin
   password. **Stay signed in** keeps Jude signed in on his phone for
   30 days (uncheck it on a shared device; default session is 12 hours).
   Sign out is in the header.
4. Protections kept: admin-role check on every admin endpoint, login
   throttling (8 wrong tries from one IP = 15-minute lock, also applied to
   setup-key guessing), Secure/HttpOnly/SameSite=Strict session cookie.
5. `admin_allowed_ips` in config is an **optional** extra lock and is OFF
   when empty (recommended: phone IPs change and would lock Jude out).
   Only set it with a static IP.
6. Forgot the admin password: use the normal password-reset email flow for
   the admin email if mail is configured, or reset `password_hash` in the
   database from the host panel. Never send the password in chat.

### Daily Sham Cash flow (manual, Jude's side)
Customer pays Sham Cash → order appears at the top of `/admin` with exact
SYP amount, transaction ID, customer email, and plan → Jude sees the exact
amount arrive in his Sham Cash app with that transaction ID → taps
**Confirm paid** → confirmation prompt repeats the exact amount +
transaction ID → plan, points, and thank-you email activate. Wrong/partial
amount: **Reject**. Checking a few times a day keeps customers from waiting.
