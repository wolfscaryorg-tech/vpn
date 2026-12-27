# AllCraft VPN — WireGuard servers

This is the real VPN backend. **Nothing here is live until servers are
bought** — the website/API honestly report every location as
"launching soon" until a server's agent checks in.

Planned launch locations (Vultr, $6/month each): Frankfurt, London,
Tel Aviv, New Jersey, Los Angeles, Singapore. Plans: Singular (1 person),
Family Pack (6 people), Business Pack (20 people) — **1 device per person**,
automatic best-server selection (nearest + least loaded).

## How it fits together

```
App (phone/PC)                Website backend (vpn/api.php)        VPN server
--------------                ------------------------------        ----------
generates keypair   ──public key + paid check──▶  allocates tunnel IP,
on-device, private                                stores peer (MySQL)
key never leaves                                  ▲            │
                                                  │ agent polls│ applies peers
GET /api/vpn/servers (list + load + best)         │ + reports  ▼ to wg0
POST /api/vpn/config  ──▶ config (endpoint,        │ load    zalovpn-agent.sh
                          server key, preshared,  │         (every ~60s)
                          tunnel IP, DNS)         │
Cancel/refund/expire ──▶ peer revoked ────────────┘ agent removes it from wg0
```

- Client **private keys never leave the device**. The backend and servers
  store only public keys (+ a per-peer preshared key).
- One active peer per account enforces 1 device per person. Moving to a new
  device sends `replace:true`, which revokes the old peer.
- Best server = shortest distance (app may send lat/lon) + load penalty
  (peer count/capacity and CPU). Servers whose agent hasn't reported in
  5 minutes are excluded from auto-selection.
- Cancel keeps access until the paid period ends (Stripe
  cancel-at-period-end); when the subscription actually ends, is refunded,
  or expires, peers are revoked and the agent removes them within ~60s.

## When a Vultr server exists — exact steps

Do this once per location. Ubuntu 24.04 (or Debian 12), smallest plan.

1. **Create the server** on Vultr in the location. Note its public IP.
2. **Firewall:** in Vultr's firewall for that server, allow **UDP 51820**
   inbound (and SSH 22 from your IP only).
3. **SSH in** and copy this `server/` folder up (or `git clone` the repo):
   ```bash
   ssh root@<server-ip>
   ```
4. **Install WireGuard** (idempotent — safe to re-run, keeps keys/peers):
   ```bash
   cd server
   chmod +x *.sh
   sudo ./install-wireguard.sh --endpoint vpn-fra.allcraftstudio.com
   ```
   Options: `--subnet 10.8.0.0/24` (default), `--port 51820`,
   `--interface wg0`, `--dns 1.1.1.1`. Server keys are generated on the
   server and never printed; only the public key is shown.
   Point a DNS record (e.g. `vpn-fra.allcraftstudio.com`) at the server IP, or pass
   the IP itself as `--endpoint`.
5. **Test with your phone first** (before connecting the website):
   ```bash
   sudo ./peerctl.sh add test-phone
   ```
   Scan the QR code with the official WireGuard app (or paste the printed
   config), turn it on, and check your IP/location changed and browsing
   works. Remove the test peer afterwards:
   ```bash
   sudo ./peerctl.sh remove test-phone
   sudo ./peerctl.sh list
   ```
6. **Connect it to the website** so paying users get peers automatically:
   - On the website host, set `WG_AGENT_TOKEN` (env) or
     `config['wireguard']['agent_token']` to a long random secret
     (32+ chars; generate with `openssl rand -hex 32`). Never commit it.
   - On the VPN server create `/etc/allcraft/agent.env` (root-only):
     ```bash
     sudo tee /etc/allcraft/agent.env >/dev/null <<'EOF'
     ALLCRAFT_API_BASE=https://allcraftstudio.com
     ALLCRAFT_SERVER_SLUG=frankfurt
     ALLCRAFT_AGENT_TOKEN=<same secret as WG_AGENT_TOKEN>
     ALLCRAFT_CAPACITY=200
     EOF
     sudo chmod 600 /etc/allcraft/agent.env
     ```
     Slugs: `frankfurt`, `london`, `tel-aviv`, `new-jersey`,
     `los-angeles`, `singapore`.
   - Install the agent timer so peers sync + load reports every minute:
     ```bash
     sudo cp zalovpn-agent.sh /usr/local/bin/
     sudo cp zalovpn-agent.service zalovpn-agent.timer /etc/systemd/system/
     sudo systemctl daemon-reload
     sudo systemctl enable --now zalovpn-agent.timer
     sudo /usr/local/bin/zalovpn-agent.sh   # run once now to check in
     ```
   The location flips from "launching soon" to online on the site/apps as
   soon as the first report lands.
7. **Repeat** for the other five locations (same steps, different slug).

## API (in `vpn/api.php`)

| Endpoint | Who | What |
|---|---|---|
| `GET /api/vpn/servers?lat=&lon=` | anyone | Locations, status, load %, distance, best pick |
| `POST /api/vpn/config` | signed-in paid member | Body `{publicKey, serverId:"auto"\|slug, deviceName?, lat?, lon?, replace?}` → tunnel config (address, DNS, server public key, preshared key, endpoint). 402 if no active paid plan, 409 if another device is already connected, 503 while launching soon/full |
| `POST /api/vpn/revoke` | signed-in member | Disconnect this account's device |
| `GET /api/vpn/agent/peers?server=<slug>` | agent (Bearer token) | Desired active peers for that server |
| `POST /api/vpn/agent/report` | agent (Bearer token) | Endpoint, public key, peers, capacity, CPU, bandwidth |

All paths go through `api.php?path=...` like the rest of the site API, e.g.
`https://allcraftstudio.com/api.php?path=%2Fapi%2Fvpn%2Fservers`.

Tables `vpn_servers` / `vpn_peers` are created automatically by `api.php`
(also in `vpn/schema.sql` for manual setup). The six locations are seeded
as `launching_soon`.

## Apps

- **Android:** replace the `AllCraftVpnService` skeleton's TODO with the official
  **wireguard-android** tunnel library (`com.wireguard.android:tunnel`):
  generate the keypair with its `KeyPair`, send the public key to
  `POST /api/vpn/config`, build a `Config` from the response, and run it via
  `GoBackend`/`Tunnel`. Keep the foreground notification + kill-switch
  behavior. Until a server is online the app must keep saying
  "servers launching soon" — never fake a tunnel.
- **Windows:** bundle **wireguard-windows** (or wireguard-go) as a service;
  same flow — on-device keypair, public key to the API, config back.
- **macOS:** the repo only has the compiled `.dmg`, no source. In the app
  source on Jude's Mac, use WireGuardKit (Network Extension; needs the Apple
  Developer Program + VPN entitlement) with the same API flow, or ship a
  downloadable `.conf` for the official WireGuard Mac app as a stopgap.

## Security notes

- Server private keys live only in `/etc/wireguard/` (root, 600) on each
  server. Client private keys live only on client devices. Nothing secret
  is in this repo; `agent.env` and `*.key`/`*.conf` are git-ignored here.
- Rotate `WG_AGENT_TOKEN` if a server is ever compromised; revoke that
  server's peers by setting its row offline and re-issuing configs.
- A /24 subnet = max 253 devices per server. At $6/month boxes, capacity
  200 peers/server is the sane default; add locations before raising it.
- Keep the OS patched (`unattended-upgrades`) and SSH key-only.


## Free plan speed limit
Free accounts connect for real, but only to free-eligible locations
(default Frankfurt + London, `FREE_SERVER_SLUGS` in site config) and are
rate-limited (default **10 Mbps**, `FREE_SPEED_MBPS` in site config or
`ALLCRAFT_FREE_SPEED_MBPS` in `/etc/allcraft/agent.env`). The backend sends
`speedTier`/`speedLimitMbps` per peer; `zalovpn-agent.sh` applies a `tc`
HTB class per free peer's tunnel IP and removes it when the user upgrades
to Premium (next agent sync, ~60s). This caps download to the device;
upload shaping needs an ingress/IFB setup if Jude wants it later. Manual
`peerctl.sh` peers are not rate-limited — do not hand free users manual
peers. Abuse controls: 1 account = 1 device/peer; add email verification
before public launch to slow throwaway-account farming.
