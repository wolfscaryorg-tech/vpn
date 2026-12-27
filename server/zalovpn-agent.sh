#!/usr/bin/env bash
# AllCraft VPN server agent — run on each WireGuard server (systemd timer, ~60s).
#
# It does two things against the website backend (vpn/api.php):
#   1. Sync peers: fetch the desired peer list for this server
#      (GET /api/vpn/agent/peers) and make wg0 match it — add new paid
#      devices, remove cancelled/refunded ones. Only peers the backend
#      manages are touched; manual peerctl peers are left alone.
#   2. Report load: POST /api/vpn/agent/report with CPU, peer count and
#      bandwidth so the backend can pick the best (nearest + least loaded)
#      server for each user.
#
# Config: /etc/allcraft/agent.env (root-only, never committed):
#   ALLCRAFT_API_BASE=https://allcraftstudio.com
#   ALLCRAFT_SERVER_SLUG=frankfurt        # frankfurt|london|tel-aviv|new-jersey|los-angeles|singapore
#   ALLCRAFT_AGENT_TOKEN=<long random secret, same as WG_AGENT_TOKEN in site config>
#   ALLCRAFT_CAPACITY=200                 # max peers this box should take
set -euo pipefail

die() { echo "ERROR: $*" >&2; exit 1; }
[ "$(id -u)" -eq 0 ] || die "Run as root (it manages wg0)."
# Legacy pre-rebrand config lived in /etc/zalovpn with ZALOVPN_* names; it is
# still read so already-deployed servers keep working after the rebrand.
CONF_DIR=/etc/allcraft
[ -r "$CONF_DIR/agent.env" ] || CONF_DIR=/etc/zalovpn
[ -r "$CONF_DIR/server.env" ] || die "Missing $CONF_DIR/server.env — run install-wireguard.sh first."
[ -r "$CONF_DIR/agent.env" ] || die "Missing $CONF_DIR/agent.env — see the header of this script."
# shellcheck disable=SC1091
. "$CONF_DIR/server.env"
# shellcheck disable=SC1091
. "$CONF_DIR/agent.env"
ALLCRAFT_API_BASE="${ALLCRAFT_API_BASE:-${ZALOVPN_API_BASE:-}}"
ALLCRAFT_SERVER_SLUG="${ALLCRAFT_SERVER_SLUG:-${ZALOVPN_SERVER_SLUG:-}}"
ALLCRAFT_AGENT_TOKEN="${ALLCRAFT_AGENT_TOKEN:-${ZALOVPN_AGENT_TOKEN:-}}"
ALLCRAFT_CAPACITY="${ALLCRAFT_CAPACITY:-${ZALOVPN_CAPACITY:-}}"
ALLCRAFT_FREE_SPEED_MBPS="${ALLCRAFT_FREE_SPEED_MBPS:-${ZALOVPN_FREE_SPEED_MBPS:-}}"

: "${ALLCRAFT_API_BASE:?set ALLCRAFT_API_BASE in /etc/allcraft/agent.env}"
: "${ALLCRAFT_SERVER_SLUG:?set ALLCRAFT_SERVER_SLUG in /etc/allcraft/agent.env}"
: "${ALLCRAFT_AGENT_TOKEN:?set ALLCRAFT_AGENT_TOKEN in /etc/allcraft/agent.env}"
CAPACITY="${ALLCRAFT_CAPACITY:-200}"
STATE_DIR="$CONF_DIR"
MANAGED_FILE="${STATE_DIR}/managed-peers.txt"
touch "$MANAGED_FILE"; chmod 600 "$MANAGED_FILE"

api() { # api <method> <path> [json-body]
  local method="$1" path="$2" body="${3:-}"
  if [ -n "$body" ]; then
    curl -fsS --max-time 15 -X "$method" \
      -H "Authorization: Bearer ${ALLCRAFT_AGENT_TOKEN}" \
      -H "Content-Type: application/json" \
      --data "$body" "${ALLCRAFT_API_BASE}/api.php?path=${path}"
  else
    curl -fsS --max-time 15 -X "$method" \
      -H "Authorization: Bearer ${ALLCRAFT_AGENT_TOKEN}" \
      "${ALLCRAFT_API_BASE}/api.php?path=${path}"
  fi
}

# --- 1. Sync desired peers ----------------------------------------------------
DESIRED_JSON="$(api GET "/api/vpn/agent/peers&server=${ALLCRAFT_SERVER_SLUG}")" \
  || die "Could not fetch peer list from backend (check API base/token/site is live)."

# Emit "publickey tunnelip presharedkey speedtier speedmbps" lines.
# Free-tier peers are rate-limited with tc (HTB) per tunnel IP; premium
# peers have no class/filter. ALLCRAFT_FREE_SPEED_MBPS in agent.env can
# override the backend value (default 10).
DESIRED_FILE="$(mktemp)"; trap 'rm -f "$DESIRED_FILE"' EXIT
echo "$DESIRED_JSON" | python3 -c '
import json, sys
data = json.load(sys.stdin)
for peer in data.get("peers", []):
    print(peer["publicKey"], peer["tunnelIp"], peer.get("presharedKey") or "-",
          peer.get("speedTier") or "premium", peer.get("speedLimitMbps") or "-")
' > "$DESIRED_FILE"

# Add/update desired peers (wg set is idempotent for the same values).
while read -r pub ip psk tier mbps; do
  [ -n "$pub" ] || continue
  if [ "$psk" != "-" ]; then
    psk_file="$(mktemp)"; chmod 600 "$psk_file"; printf '%s' "$psk" > "$psk_file"
    wg set "$WG_INTERFACE" peer "$pub" preshared-key "$psk_file" allowed-ips "${ip}/32"
    rm -f "$psk_file"
  else
    wg set "$WG_INTERFACE" peer "$pub" allowed-ips "${ip}/32"
  fi
  # Speed tier: free = tc HTB class capped per tunnel IP (download to the
  # device). Class id from last IP octet (peers are .2-.254). Premium =
  # remove any class/filter so upgrades take effect on the next sync.
  if command -v tc >/dev/null 2>&1; then
    octet="${ip##*.}"
    tc qdisc add dev "$WG_INTERFACE" root handle 1: htb default 999 2>/dev/null || true
    if [ "$tier" = "free" ]; then
      rate="${ALLCRAFT_FREE_SPEED_MBPS:-$mbps}"; [ "$rate" = "-" ] && rate=10
      tc class replace dev "$WG_INTERFACE" parent 1: classid "1:${octet}" htb rate "${rate}mbit" ceil "${rate}mbit" 2>/dev/null || true
      tc filter replace dev "$WG_INTERFACE" protocol ip parent 1: prio 1 u32 match ip dst "${ip}/32" flowid "1:${octet}" 2>/dev/null || true
    else
      tc filter del dev "$WG_INTERFACE" protocol ip parent 1: prio 1 u32 match ip dst "${ip}/32" 2>/dev/null || true
      tc class del dev "$WG_INTERFACE" classid "1:${octet}" 2>/dev/null || true
    fi
  fi
done < "$DESIRED_FILE"

# Remove managed peers the backend no longer wants (cancel/refund/expired).
cut -d' ' -f1 "$DESIRED_FILE" | sort -u > "${DESIRED_FILE}.keys"
while read -r old_pub; do
  [ -n "$old_pub" ] || continue
  if ! grep -qxF "$old_pub" "${DESIRED_FILE}.keys"; then
    wg set "$WG_INTERFACE" peer "$old_pub" remove || true
    echo "[zalovpn-agent] revoked peer ${old_pub:0:12}…"
  fi
done < "$MANAGED_FILE"
cp "${DESIRED_FILE}.keys" "$MANAGED_FILE"; chmod 600 "$MANAGED_FILE"
rm -f "${DESIRED_FILE}.keys"

# Persist live state so peers survive reboot (wg-quick SaveConfig is off;
# wg-quick save writes current peers into the config file).
wg-quick save "$WG_INTERFACE" >/dev/null 2>&1 || true

# --- 2. Report load -------------------------------------------------------------
PEERS="$(wg show "$WG_INTERFACE" peers 2>/dev/null | wc -l | tr -d ' ')"
CPU="$(awk '{print $1}' /proc/loadavg)"
# Bandwidth since boot on the tunnel interface (bytes), for load scoring.
RX="$(cat "/sys/class/net/${WG_INTERFACE}/statistics/rx_bytes" 2>/dev/null || echo 0)"
TX="$(cat "/sys/class/net/${WG_INTERFACE}/statistics/tx_bytes" 2>/dev/null || echo 0)"
PUBLIC_KEY="$(cat "/etc/wireguard/${WG_INTERFACE}-public.key")"

REPORT="$(python3 - "$ALLCRAFT_SERVER_SLUG" "$WG_ENDPOINT" "$WG_PORT" "$PUBLIC_KEY" \
  "$PEERS" "$CAPACITY" "$CPU" "$RX" "$TX" <<'PY'
import json, sys
slug, endpoint, port, pub, peers, capacity, cpu, rx, tx = sys.argv[1:10]
print(json.dumps({
    "server": slug,
    "endpoint": endpoint,
    "port": int(port),
    "publicKey": pub,
    "peers": int(peers),
    "capacity": int(capacity),
    "cpuLoad": float(cpu),
    "rxBytes": int(rx),
    "txBytes": int(tx),
}))
PY
)"
api POST "/api/vpn/agent/report" "$REPORT" >/dev/null \
  || die "Load report failed (peers were still synced)."
echo "[zalovpn-agent] ${ALLCRAFT_SERVER_SLUG}: ${PEERS} peers, load ${CPU}, synced + reported."
