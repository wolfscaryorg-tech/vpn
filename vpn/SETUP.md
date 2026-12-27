# AllCraft Studio / AllCraft VPN site setup

Stack: PHP + MySQL + plain HTML/JS. Design unchanged (dark/orange, Play
auto-connect). Servers are not live yet; checkout is Stripe **test mode** only
until live onboarding is done.

## Rebrand: AllCraft Studio (2026-12-27)
Parent brand **AllCraft Studio**, domain **allcraftstudio.com**, VPN product
**AllCraft VPN**, support email **support@allcraftstudio.com**, social handle
**@allcraftstudio** (Instagram/X/YouTube; Facebook Page id=61597507685344 link
unchanged; no TikTok). Subdomains planned: `vpn.allcraftstudio.com` (VPN),
`3d.allcraftstudio.com`, `edit.allcraftstudio.com`,
`sites.allcraftstudio.com` — the last three are **coming soon**, not live.
NOT done yet: domain not bought, handles not grabbed/renamed, support mailbox
not set up, Stripe account not renamed (statement descriptor suggestion:
**ALLCRAFT**, set during Stripe onboarding), social accounts not renamed.
Legacy compatibility kept on purpose: session cookie `zalovpn_session` and
config file `zalovpn-config.php` are still read, old Stripe metadata keys
(`zalovpn_*`) are still read, server agent files keep their
`zalovpn-agent.*` filenames and `/etc/zalovpn` + `ZALOVPN_*` env names still
work, and the Android package id stays `com.zalovpn.app` (changing it would
break app updates) even though the app now displays as AllCraft VPN.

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
Copy `config.example.php` to `allcraft-config.php` **one folder above** the
web root (never commit real values), or set environment variables:
`STRIPE_PUBLISHABLE_KEY`, `STRIPE_SECRET_KEY`, `STRIPE_WEBHOOK_SECRET`,
`GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `FACEBOOK_APP_ID`,
`FACEBOOK_APP_SECRET`, `FACEBOOK_REDIRECT_URI`, `GOOGLE_REDIRECT_URI`,
`APP_ORIGIN=https://allcraftstudio.com`, `MAIL_FROM=support@allcraftstudio.com` (optional),
`WG_AGENT_TOKEN` (WireGuard server agent secret, below).
`api.php` rejects live Stripe keys on purpose until onboarding is finished.

## Stripe (test mode)
1. Use the existing test account that already holds Singular /
   Family Pack / Business Pack test prices (ignore the empty second account).
   Rename that Stripe account to AllCraft Studio and set the statement
   descriptor to **ALLCRAFT** during onboarding; product/price IDs do not change.
2. Developers → API keys: copy the **test** publishable + secret keys into
   config/env.
3. Developers → Webhooks → Add endpoint:
   `https://allcraftstudio.com/api.php?path=%2Fapi%2Fwebhooks%2Fstripe`
   Events: `invoice.created`, `invoice.paid`, `invoice.voided`,
   `invoice.payment_failed`, `charge.refunded`,
   `checkout.session.completed`, `customer.subscription.updated`,
   `customer.subscription.deleted`. Copy the signing secret (`whsec_...`)
   into config/env.
4. Checkout is Embedded Checkout: card is entered on allcraftstudio.com inside
   Stripe's iframe. Test card: `4242 4242 4242 4242`, any future date/CVC.
5. Live mode later: finish business/identity/bank onboarding in that same
   account, recreate the 3 plans/prices in live mode, put live price IDs in
   `config['stripe']['prices']`, switch keys, and remove the test-only key
   check in `stripe_test_settings()`.

## Purchase thank-you email
On Stripe `invoice.paid` (first purchase and every renewal), `api.php`
automatically emails the customer a branded AllCraft VPN thank-you: plan name,
amount paid, renewal date, points earned, logo, social links
(Instagram/X/Facebook/YouTube @allcraftstudio) and the support address. Renewals
say "Thank you for renewing". HTML + plain-text multipart, sent with PHP
`mail()` from `MAIL_FROM` (default `support@allcraftstudio.com`, also used as
Reply-To/support contact). Idempotent: a `sent_emails` row keyed by invoice
is claimed before sending, so webhook retries never double-send; if `mail()`
fails the claim is released and the webhook returns 500 so Stripe retries.

For real delivery the hosting must be able to send mail as allcraftstudio.com:
create the `support@allcraftstudio.com` mailbox, and set up SPF, DKIM and DMARC DNS
records for the domain (your mail host gives the exact values). Without
them, thank-you emails will land in spam or be rejected. No SMTP credentials
are stored in the code; if the host requires authenticated SMTP instead of
PHP `mail()`, switch the sender in `send_purchase_thank_you_email()` then.

## Cancel your plan
Signed-in members with an active paid plan see **Cancel your plan** on
`account.html` (deep link: `https://allcraftstudio.com/account.html#cancel`, which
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
Support (support@allcraftstudio.com), Follow AllCraft Studio social links
(Instagram/X/Facebook/YouTube @allcraftstudio), App version / Check for updates, and
Sign out. Toggles that cannot work until the servers/app wiring exist must be
stored as preferences only and marked "coming soon" — never fake VPN
functionality. The website account page (`account.html#settings`) already
implements this Settings list with device-local preferences. The app's
Cancel your plan button opens
`https://allcraftstudio.com/account.html#cancel` in the browser (the app cannot
share the website login session), or calls the same
`POST /api/subscription/cancel` endpoint if the app gains its own signed-in
session. Until then, cancelling from inside the downloaded app is not
possible; the website account page (and Settings → Cancel your plan in the
installable web app, `preview.html`) is the route.

**Custom macOS installer:** `macos/` (repo root) has the branded DMG
setup — dark/orange background ("Drag AllCraft VPN to Applications"),
`generate_background.py` to redraw it, and `make-dmg.sh` to build
`AllCraft-VPN.dmg` from the built `.app` on Jude's Mac
(`brew install create-dmg` once, then `./make-dmg.sh "/path/to/AllCraft VPN.app"`).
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
to an AllCraft VPN Family Pack" / "...Business Pack", owner name, logo, Follow
AllCraft VPN social links, Made by AllCraft Studio) with an accept link valid 7 days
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
(needs live allcraftstudio.com + approval, ads.txt, privacy disclosure — ad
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
  merchant/API access for AllCraft VPN, and adapt the field names in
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
Set the same token in site config/env and `/etc/allcraft/agent.env` on each
server. No servers are bought yet, so nothing here is live.

## Google sign-in (Jude must do this in Google Cloud Console)
1. console.cloud.google.com → create/select a project (e.g. "AllCraft VPN").
2. APIs & Services → OAuth consent screen: External, app name "AllCraft VPN",
   support email, app domain `allcraftstudio.com`, privacy policy + terms URLs.
   Add scopes `openid`, `email`, `profile`. Publish the app (or add test
   users while in Testing).
3. APIs & Services → Credentials → Create credentials → OAuth client ID →
   Web application.
   - Authorized JavaScript origins: `https://allcraftstudio.com`
     (and `http://localhost:3000` for local dev if needed).
   - Authorized redirect URIs: `https://allcraftstudio.com/account.html`
     (used by the authorization-code flow; the on-page Google button uses
     Google Identity Services with the JS origin above).
4. Copy Client ID + Client secret into config/env
   (`GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`). Never paste them in chat.
5. Server verifies the ID token with Google (audience, issuer, expiry,
   verified email) and creates/links the account by verified email.

## Facebook sign-in (Jude must do this in Meta for Developers)
1. developers.facebook.com → My Apps → Create App → type "Consumer"
   (or "Authenticate and request data from users with Facebook Login").
   App name "AllCraft VPN", contact email.
2. Add product **Facebook Login** → Settings.
3. Valid OAuth Redirect URIs — add exactly:
   `https://allcraftstudio.com/api.php?path=%2Fapi%2Fauth%2Ffacebook%2Fcallback`
   (must match `FACEBOOK_REDIRECT_URI` character for character).
4. Settings → Basic: App Domains `allcraftstudio.com`, Privacy Policy URL,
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
- Buy/connect allcraftstudio.com + hosting with HTTPS + PHP cURL + MySQL.
- Stripe live onboarding (above) — test mode cannot take real money.
- Google + Facebook app credentials (above).
- VPN servers (none bought yet): backend + agent are built (`server/`),
  but locations stay "launching soon" until servers exist and agents report
  in; app tunnel wiring (wireguard-android etc.) still to do, Play button
  is still a preview and says so.
- Host downloads under the new names: `downloads/allcraft-vpn.apk`,
  `downloads/allcraft-vpn-setup.exe`, `AllCraft-VPN.dmg` (the compiled
  `VPN-Pro-macOS-arm64.dmg` binary itself is untouched until rebuilt).

## Privacy Policy & Terms URLs (for stores / Meta)
Once the site is live on allcraftstudio.com, use these exact URLs:
- Privacy Policy: `https://allcraftstudio.com/privacy.html`
- Terms of Service: `https://allcraftstudio.com/terms.html`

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
  super-admin only (same IP restriction + admin account as `admin.html`):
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

## AllCraft Robot support chat (support-robot.js)

- `vpn/support-robot.js` adds a floating **Support chat** button (bottom
  right) to the homepage, account, privacy, and terms pages. It is clearly
  labeled **AllCraft Robot — automated support**; it is not a human or a live
  agent and never claims to be.
- Answers are built into the file (keyword matching in the visitor's
  browser): plans/prices, free plan, points, seat invites, cancelling,
  downloads, server locations, Sham Cash vs Stripe, sign-in, and the
  support email. There is **no external AI API and no API key**, and
  nothing a visitor types is sent anywhere or stored.
- To edit answers, change the text in `SUPPORT_KNOWLEDGE` at the top of
  `support-robot.js` and re-upload the file. Keep prices/facts in sync
  with `preview.html`. Quick-reply buttons are in `QUICK_REPLIES`.
- Human help stays email: `support@allcraftstudio.com` (mailbox + SPF/DKIM/DMARC
  still required, see the thank-you email section).

## AllCraft tools: Dashboard, 3D, Edit, Sites, Guide (2026-12-27)

Built for Jude after he reversed his build-it-himself instruction ("Yes, you
build everything for me") and delayed publishing until the tools are built.

- `vpn/dashboard.html` — links to all four tools, account/plan/points from
  `api.php?path=/api/auth/me` when signed in (honest sign-in prompt when
  not), recent projects from browser localStorage (`allcraft-recent`).
- `vpn/3d.html` — AllCraft 3D: Sharp3D-style precision (grid snapping,
  dimension readouts, numeric position/size/rotation inputs, CAD toolbar)
  plus Blender feel (orbit camera, G/R/S shortcuts). Add
  cube/sphere/cylinder/cone/torus, select/shift-select, move/rotate/scale,
  color + roughness/metalness, duplicate/delete, combine and boolean cut
  (three-bvh-csg from CDN when it loads; honest group/message fallback),
  save/load localStorage (`allcraft-3d-project`), export GLB + PNG.
  Three.js loads from a pinned CDN importmap — needs internet on first
  load; vendor it locally before launch if offline use matters.
- `vpn/edit.html` — AllCraft Edit: upload video (stays on device), trim,
  caption overlay, brightness/contrast/saturation, mute/volume, speed,
  export WebM via canvas captureStream + MediaRecorder in real time
  (best in Chrome/Edge). Settings in `allcraft-edit-project`.
- `vpn/sites.html` — AllCraft Sites: heading/text/button/image blocks,
  reorder/duplicate/delete, theme colors, live preview, export standalone
  HTML, save/load `allcraft-sites-project`.
- `vpn/guide.html` — step-by-step user guide for everything, linked from
  homepage nav/footer, account, dashboard, and robot answers.
- Homepage (`preview.html`) Studio section now links the real tools and
  explains AllCraft One (one subscription for everything, coming at
  launch; VPN-only plans unchanged). Service worker cache
  `allcraft-v4.2.0` includes the new pages.
- Subdomain mapping once the domain is bought: `vpn.` → preview/plans,
  `3d.` → `3d.html`, `edit.` → `edit.html`, `sites.` → `sites.html`
  (server rewrites or redirects; pages also work as plain paths).
- Limits, honestly: projects are localStorage-only per browser (no cloud
  sync, clearing browser data deletes them), 3D needs CDN internet,
  video export is real-time WebM, nothing is live until domain + hosting,
  and merge to main still needs Jude's approval.

## Templates + Build with AI (built-in generators, 2026-12-27)

Canva-style starting points for the three creative tools, plus an honest
in-browser "AI" generator. **There is no external AI API, no API key, and
nothing a visitor types is sent anywhere** — every generator is a small
dependency-free prompt parser running in the visitor's browser, labeled
**"AllCraft AI generator (built-in)"** in the UI with that exact honest
subtext. Do not market it as cloud AI.

- **Sites (`vpn/sites.html`)** — one-screen workspace on desktop (100dvh):
  left panel with Agent chat (prompt box "Type or use / for commands",
  history, status; commands `/help`, `/template <id>`, `/mobile`,
  `/desktop`, `/export`, `/share`, `/blocks`, `/templates`) plus
  Templates/Blocks tabs; right side is the big live preview with
  Desktop/Mobile width toggle and Share + Download HTML top-right. Mobile
  stacks. **Share honestly copies the exported HTML code** to the
  clipboard — there is no hosted link yet; Download HTML saves the file.
  Template gallery (CSS previews): Portfolio, Restaurant, Shop, Gym,
  Agency, Landing — one click loads a full themed block set + colors +
  title, editable after. Block types now: heading, text, button, image,
  divider, **hero, features grid (3 cols), pricing (3 tiers), gallery
  (image URLs, one per line), contact form (visual; `mailto:` action to
  the owner's email, no server), footer**. Font choices are system font
  stacks only (modern/classic/elegant/rounded/mono — exports stay
  offline), spacing compact/normal/roomy, mobile preview toggle narrows
  the preview iframe. Deep links: `sites.html?template=restaurant`,
  `sites.html?ai=<url-encoded prompt>`.
  `parsePromptSites(prompt)` is a pure, dependency-free function delimited
  in the file (`BEGIN/END parsePromptSites`) for Node tests: detects
  business type (pizza/restaurant/cafe, gym/fitness, shop/store,
  portfolio/photographer, agency, salon, bakery, plumber/local-service,
  landing fallback), extracts the name ("for Bella Pizza" / "called X" /
  quoted), reads color words + light/dark, and returns
  `{title, accent, bg, font, spacing, businessType, blocks}`.
  Export escaping/sanitization covers ALL block types: every text field
  is HTML-escaped, every URL goes through `safeUrl()` (http/https,
  relative, `#anchor`, image `data:image/...`; `javascript:` and other
  schemes are dropped, including per-line gallery URLs), the contact
  email is validated before it can become a `mailto:` action, and
  font/spacing/accent are whitelisted values, never raw user input.
  Sample gallery photos are picsum.photos seed URLs — users replace them
  with their own image links; the sample contact email is
  `hello@example.com` and must be replaced by the owner.
- **Dashboard (`vpn/dashboard.html`)** — template shortcut cards
  (`3d.html?template=car`, `edit.html?template=neon`,
  `sites.html?template=restaurant|portfolio|gym|shop`) and a Build with
  AI launcher: prompt input + tool select (3D/Edit/Sites) routing to
  `<tool>.html?ai=<encodeURIComponent(prompt)>`. Account panel and recent
  projects unchanged.
- **Guide (`vpn/guide.html`)** — Templates + Build with AI sections for
  the Dashboard and each tool, with the same honest built-in labeling.
- **Robot (`support-robot.js`)** — tools answer mentions templates + the
  built-in AI generator. Service worker cache bumped to
  `allcraft-v4.2.0` so updated pages replace the old cache.

Honest limits of the built-in parsers: keyword matching only (unknown
businesses get the generic landing page), English prompts, fixed copy
templates with the extracted name/colors swapped in, no image generation,
no layout invention beyond the block sets. It is a smart template picker,
not a model — the UI and guide say so.

### Plugging in a real AI API later

When a real model is wanted, add it **server-side only**:

1. Put the key in env/config **above the web root**, never in browser
   code, never committed: `ALLCRAFT_AI_API_KEY` (plus optional
   `ALLCRAFT_AI_MODEL`). A key in page JS is public the moment it ships.
2. Add an authenticated endpoint, e.g. `POST /api/ai/generate` in
   `api.php` with body `{tool: "sites"|"3d"|"edit", prompt: "..."}`.
   Require sign-in, rate-limit per user/IP, cap prompt length, and log
   usage (not prompt content) for cost control.
3. The server calls the provider with the key, asks for **strict JSON**
   matching the existing shapes (Sites: the same
   `{title, accent, bg, font, spacing, blocks[]}` object
   `parsePromptSites` returns; 3D/Edit: their scene/settings shapes),
   then validates it server-side: whitelist block types, fonts, spacing,
   hex colors; length-cap every string; drop unsafe URLs. Return the
   validated JSON; the browser applies it through the same
   `applySiteData()` path, so export escaping still protects the output
   even if the model returns hostile text.
4. Keep the built-in parser as the offline/no-key fallback, and only
   change the UI label from "built-in" once the endpoint is actually
   live. Budget guardrails: per-user daily generation cap tied to plan
   (e.g. Free = built-in only, Premium/AllCraft One = real AI), so API
   cost cannot run away.
