#!/usr/bin/env bash
# AllCraft VPN — WireGuard server installer for Ubuntu/Debian (e.g. a Vultr VPS).
#
# Idempotent: safe to re-run. It never regenerates existing server keys and
# never deletes existing peers. Server private key is generated ON this
# server, stored root-only in /etc/wireguard/, and never printed.
#
# Usage:
#   sudo ./install-wireguard.sh [--subnet 10.8.0.0/24] [--port 51820]
#                               [--interface wg0] [--dns 1.1.1.1]
#                               [--endpoint vpn-fra.allcraftstudio.com]
set -euo pipefail

SUBNET="10.8.0.0/24"
PORT="51820"
IFACE="wg0"
DNS="1.1.1.1"
ENDPOINT=""

usage() {
  cat <<'EOF'
AllCraft VPN WireGuard server installer (Ubuntu/Debian)

Usage: sudo ./install-wireguard.sh [options]
  --subnet CIDR     Tunnel subnet            (default 10.8.0.0/24, server takes .1)
  --port N          UDP listen port          (default 51820)
  --interface NAME  WireGuard interface      (default wg0)
  --dns IP          DNS handed to clients    (default 1.1.1.1)
  --endpoint HOST   Public hostname/IP clients dial (default: auto-detect public IP)
  -h, --help        Show this help

After install: open UDP <port> in the Vultr firewall, then add a test peer
with ./peerctl.sh add <name> and scan/print the config into the WireGuard app.
EOF
}

while [ $# -gt 0 ]; do
  case "$1" in
    --subnet) SUBNET="${2:?--subnet needs a value}"; shift 2 ;;
    --port) PORT="${2:?--port needs a value}"; shift 2 ;;
    --interface) IFACE="${2:?--interface needs a value}"; shift 2 ;;
    --dns) DNS="${2:?--dns needs a value}"; shift 2 ;;
    --endpoint) ENDPOINT="${2:?--endpoint needs a value}"; shift 2 ;;
    -h|--help) usage; exit 0 ;;
    *) echo "Unknown option: $1" >&2; usage >&2; exit 2 ;;
  esac
done

die() { echo "ERROR: $*" >&2; exit 1; }
log() { echo "[allcraft] $*"; }

[ "$(id -u)" -eq 0 ] || die "Run as root: sudo ./install-wireguard.sh"
command -v apt-get >/dev/null 2>&1 || die "This installer is for Ubuntu/Debian (apt-get not found)."
echo "$SUBNET" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+\.0/24$' \
  || die "--subnet must look like 10.8.0.0/24 (a /24; server takes .1, clients .2-.254)."
echo "$PORT" | grep -Eq '^[0-9]+$' && [ "$PORT" -ge 1 ] && [ "$PORT" -le 65535 ] \
  || die "--port must be 1-65535."
echo "$IFACE" | grep -Eq '^[A-Za-z0-9_-]{1,15}$' || die "--interface name is invalid."

SERVER_IP="$(echo "$SUBNET" | sed 's/\.0\/24$/.1/')"
NET_PREFIX="$(echo "$SUBNET" | sed 's/\.0\/24$//')"

# --- Packages ---------------------------------------------------------------
export DEBIAN_FRONTEND=noninteractive
if ! command -v wg >/dev/null 2>&1 || ! command -v curl >/dev/null 2>&1 \
   || ! command -v python3 >/dev/null 2>&1; then
  log "Installing wireguard, curl, python3, qrencode (optional)..."
  apt-get update -qq
  apt-get install -y -qq wireguard wireguard-tools curl python3 iptables nftables || \
    die "apt-get install failed. Check network / apt sources."
  apt-get install -y -qq qrencode 2>/dev/null || log "qrencode not installed (optional, skipping)."
else
  log "WireGuard tools already installed."
fi
command -v wg >/dev/null 2>&1 || die "wg still not found after install."

# --- Keys (generated on this server only, never printed/committed) ----------
install -d -m 700 /etc/wireguard /etc/allcraft
umask 077
if [ ! -s "/etc/wireguard/${IFACE}-private.key" ]; then
  wg genkey > "/etc/wireguard/${IFACE}-private.key"
  log "Generated new server keypair on this server."
else
  log "Keeping existing server keypair."
fi
chmod 600 "/etc/wireguard/${IFACE}-private.key"
wg pubkey < "/etc/wireguard/${IFACE}-private.key" > "/etc/wireguard/${IFACE}-public.key"
chmod 644 "/etc/wireguard/${IFACE}-public.key"
SERVER_PRIVATE_KEY="$(cat "/etc/wireguard/${IFACE}-private.key")"

# --- Outbound interface + NAT backend ---------------------------------------
WAN_IFACE="$(ip -4 route show default | awk '{print $5; exit}')"
[ -n "$WAN_IFACE" ] || die "Could not detect the default-route network interface."
log "Outbound interface: $WAN_IFACE"

# Prefer nftables when present; fall back to iptables. Rules are added by
# PostUp and removed by PostDown so they survive reboots via wg-quick.
if command -v nft >/dev/null 2>&1; then
  POST_UP="nft add table inet allcraft 2>/dev/null || true; nft 'add chain inet allcraft forward { type filter hook forward priority 0; policy accept; }' 2>/dev/null || true; nft add rule inet allcraft forward iifname \"$IFACE\" accept; nft add rule inet allcraft forward oifname \"$IFACE\" ct state established,related accept; nft 'add chain inet allcraft postrouting { type nat hook postrouting priority 100; }' 2>/dev/null || true; nft add rule inet allcraft postrouting ip saddr $SUBNET oifname \"$WAN_IFACE\" masquerade"
  POST_DOWN="nft delete table inet allcraft 2>/dev/null || true"
  NAT_BACKEND="nftables"
else
  POST_UP="iptables -A FORWARD -i $IFACE -j ACCEPT; iptables -A FORWARD -o $IFACE -m conntrack --ctstate RELATED,ESTABLISHED -j ACCEPT; iptables -t nat -A POSTROUTING -s $SUBNET -o $WAN_IFACE -j MASQUERADE"
  POST_DOWN="iptables -D FORWARD -i $IFACE -j ACCEPT 2>/dev/null || true; iptables -D FORWARD -o $IFACE -m conntrack --ctstate RELATED,ESTABLISHED -j ACCEPT 2>/dev/null || true; iptables -t nat -D POSTROUTING -s $SUBNET -o $WAN_IFACE -j MASQUERADE 2>/dev/null || true"
  NAT_BACKEND="iptables"
fi
log "NAT backend: $NAT_BACKEND"

# --- IP forwarding ------------------------------------------------------------
cat > /etc/sysctl.d/99-allcraft-wireguard.conf <<'EOF'
net.ipv4.ip_forward = 1
net.ipv6.conf.all.forwarding = 1
EOF
sysctl -p /etc/sysctl.d/99-allcraft-wireguard.conf >/dev/null
log "IP forwarding enabled."

# --- wg-quick config (preserve existing peers on re-run) ----------------------
CONF="/etc/wireguard/${IFACE}.conf"
PEERS_BACKUP=""
if [ -s "$CONF" ]; then
  PEERS_BACKUP="$(mktemp)"
  # Everything from the first [Peer] section onward is kept as-is.
  awk '/^\[Peer\]/{found=1} found{print}' "$CONF" > "$PEERS_BACKUP" || true
fi
{
  echo "# AllCraft VPN WireGuard server — managed by install-wireguard.sh / peerctl.sh"
  echo "[Interface]"
  echo "Address = ${SERVER_IP}/24"
  echo "ListenPort = ${PORT}"
  echo "PrivateKey = ${SERVER_PRIVATE_KEY}"
  echo "PostUp = ${POST_UP}"
  echo "PostDown = ${POST_DOWN}"
  echo ""
  if [ -n "$PEERS_BACKUP" ] && [ -s "$PEERS_BACKUP" ]; then
    cat "$PEERS_BACKUP"
  fi
} > "${CONF}.tmp"
chmod 600 "${CONF}.tmp"
mv "${CONF}.tmp" "$CONF"
[ -n "$PEERS_BACKUP" ] && rm -f "$PEERS_BACKUP"

# --- Server metadata for peerctl/agent (no secrets) ---------------------------
if [ -z "$ENDPOINT" ]; then
  ENDPOINT="$(curl -fsS --max-time 5 https://api.ipify.org 2>/dev/null || hostname -I | awk '{print $1}')"
fi
cat > /etc/allcraft/server.env <<EOF
# AllCraft VPN server metadata — no secrets in this file.
WG_INTERFACE=${IFACE}
WG_SUBNET=${SUBNET}
WG_NET_PREFIX=${NET_PREFIX}
WG_SERVER_IP=${SERVER_IP}
WG_PORT=${PORT}
WG_ENDPOINT=${ENDPOINT}
WG_DNS=${DNS}
WG_PUBLIC_KEY=$(cat "/etc/wireguard/${IFACE}-public.key")
EOF
chmod 644 /etc/allcraft/server.env

# --- Firewall hint + service --------------------------------------------------
if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q "Status: active"; then
  ufw allow "${PORT}/udp" >/dev/null 2>&1 || true
  log "ufw: allowed ${PORT}/udp."
else
  log "NOTE: also open UDP ${PORT} in the Vultr cloud firewall for this server."
fi

systemctl enable "wg-quick@${IFACE}" >/dev/null 2>&1 || true
if systemctl is-active --quiet "wg-quick@${IFACE}"; then
  # Apply config changes without dropping the interface name; peers persist.
  wg syncconf "$IFACE" <(wg-quick strip "$IFACE") 2>/dev/null \
    || systemctl restart "wg-quick@${IFACE}"
else
  systemctl start "wg-quick@${IFACE}" || die "wg-quick@${IFACE} failed to start. Check: journalctl -u wg-quick@${IFACE}"
fi

log "Done. ${IFACE} is up on ${SERVER_IP}/24, UDP ${PORT}, endpoint ${ENDPOINT}:${PORT}"
log "Server public key: $(cat "/etc/wireguard/${IFACE}-public.key")"
log "Next: sudo ./peerctl.sh add test-phone   # prints a client config (+ QR if qrencode is installed)"
wg show "$IFACE" || true
