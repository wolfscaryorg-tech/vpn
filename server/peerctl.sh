#!/usr/bin/env bash
# AllCraft VPN — manual WireGuard peer management on one server.
#
#   sudo ./peerctl.sh add <name> [--public-key <client-public-key>]
#   sudo ./peerctl.sh remove <name|public-key>
#   sudo ./peerctl.sh list
#
# Two ways to add:
#  * Preferred (apps): the client device generates its own keypair and sends
#    only the PUBLIC key (--public-key). The private key never leaves the
#    device. This is what the website/app API flow does.
#  * Manual test: without --public-key this script generates a client
#    keypair and prints the full client config ONCE. Save it then; the
#    server keeps only the public key, so it cannot be shown again.
#
# One device per person is enforced by the backend (one active peer per
# account); peerctl is the manual/admin tool for testing and emergencies.
set -euo pipefail

ENV_FILE="/etc/allcraft/server.env"
die() { echo "ERROR: $*" >&2; exit 1; }

usage() {
  cat <<'EOF'
Usage:
  sudo ./peerctl.sh add <name> [--public-key <client-public-key>]
  sudo ./peerctl.sh remove <name|public-key>
  sudo ./peerctl.sh list

add prints the client config (and a QR code if qrencode is installed).
Without --public-key a client keypair is generated and shown ONCE.
EOF
}

case "${1:-}" in -h|--help|"") usage; exit 0 ;; esac
[ "$(id -u)" -eq 0 ] || die "Run as root: sudo ./peerctl.sh ..."
[ -r "$ENV_FILE" ] || die "Missing $ENV_FILE — run install-wireguard.sh first."
# shellcheck disable=SC1090
. "$ENV_FILE"
CONF="/etc/wireguard/${WG_INTERFACE}.conf"
[ -s "$CONF" ] || die "Missing $CONF — run install-wireguard.sh first."
command -v wg >/dev/null 2>&1 || die "wg not found — run install-wireguard.sh first."

# Tunnel IPs already in use (from the persisted config).
used_ips() {
  grep -E '^AllowedIPs' "$CONF" 2>/dev/null | grep -oE '[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+' || true
}

next_ip() {
  local used n ip
  used=" $(used_ips | tr '\n' ' ') "
  for n in $(seq 2 254); do
    ip="${WG_NET_PREFIX}.${n}"
    case "$used" in *" $ip "*) continue ;; esac
    echo "$ip"; return 0
  done
  die "No free tunnel IPs left in ${WG_SUBNET} (253 clients max per /24). Add another server or a bigger subnet."
}

peer_block_exists() { grep -q "^# peer: $1\$" "$CONF"; }

apply_live() {
  # Push the persisted config into the running interface without a restart.
  if ip link show "$WG_INTERFACE" >/dev/null 2>&1; then
    wg syncconf "$WG_INTERFACE" <(wg-quick strip "$WG_INTERFACE") \
      || die "wg syncconf failed; config is saved, restart with: systemctl restart wg-quick@${WG_INTERFACE}"
  else
    systemctl start "wg-quick@${WG_INTERFACE}" \
      || die "Could not start wg-quick@${WG_INTERFACE}."
  fi
}

cmd_add() {
  local name="${1:-}" client_pub="" client_priv=""
  [ -n "$name" ] || { usage >&2; exit 2; }
  shift
  while [ $# -gt 0 ]; do
    case "$1" in
      --public-key) client_pub="${2:?--public-key needs a value}"; shift 2 ;;
      *) die "Unknown option: $1" ;;
    esac
  done
  echo "$name" | grep -Eq '^[A-Za-z0-9._-]{1,64}$' \
    || die "Name may use letters, numbers, dot, dash, underscore (max 64)."
  peer_block_exists "$name" && die "Peer '$name' already exists. Remove it first: ./peerctl.sh remove $name"

  if [ -n "$client_pub" ]; then
    echo "$client_pub" | grep -Eq '^[A-Za-z0-9+/]{43}=$' \
      || die "--public-key does not look like a WireGuard public key."
  else
    client_priv="$(wg genkey)"
    client_pub="$(echo "$client_priv" | wg pubkey)"
  fi
  grep -q "^PublicKey = ${client_pub}\$" "$CONF" \
    && die "That public key is already a peer on this server (one device = one peer)."

  local ip preshared
  ip="$(next_ip)"
  preshared="$(wg genpsk)"

  umask 077
  {
    echo ""
    echo "# peer: ${name}"
    echo "[Peer]"
    echo "PublicKey = ${client_pub}"
    echo "PresharedKey = ${preshared}"
    echo "AllowedIPs = ${ip}/32"
  } >> "$CONF"
  chmod 600 "$CONF"
  apply_live

  echo "Added peer '${name}' at ${ip}/32 on ${WG_INTERFACE}."
  echo ""
  echo "----- client config (save it now; shown once) -----"
  cat <<EOF
[Interface]
PrivateKey = ${client_priv:-<generated on the device — never sent to the server>}
Address = ${ip}/32
DNS = ${WG_DNS}

[Peer]
PublicKey = ${WG_PUBLIC_KEY}
PresharedKey = ${preshared}
Endpoint = ${WG_ENDPOINT}:${WG_PORT}
AllowedIPs = 0.0.0.0/0, ::/0
PersistentKeepalive = 25
EOF
  echo "---------------------------------------------------"
  if [ -n "$client_priv" ] && command -v qrencode >/dev/null 2>&1; then
    echo "Scan with the WireGuard app:"
    cat <<EOF | qrencode -t ansiutf8
[Interface]
PrivateKey = ${client_priv}
Address = ${ip}/32
DNS = ${WG_DNS}
[Peer]
PublicKey = ${WG_PUBLIC_KEY}
PresharedKey = ${preshared}
Endpoint = ${WG_ENDPOINT}:${WG_PORT}
AllowedIPs = 0.0.0.0/0, ::/0
PersistentKeepalive = 25
EOF
  fi
}

cmd_remove() {
  local target="${1:-}"
  [ -n "$target" ] || { usage >&2; exit 2; }
  local tmp
  tmp="$(mktemp)"
  # Drop the "# peer: <name>" block, or the [Peer] block whose PublicKey
  # matches, whichever the target is.
  awk -v target="$target" '
    function flush(   i) {
      if (n == 0) return
      keep = 1
      if (name == target) keep = 0
      for (i = 1; i <= n; i++) if (lines[i] == "PublicKey = " target) keep = 0
      if (keep) for (i = 1; i <= n; i++) print lines[i]
      n = 0; name = ""
    }
    /^# peer: / { flush(); name = substr($0, 9); lines[++n] = $0; inpeer = 1; next }
    /^\[Peer\]/ { if (!inpeer) { flush(); inpeer = 1 } lines[++n] = $0; next }
    /^\[/ && !/^\[Peer\]/ { flush(); inpeer = 0; print; next }
    { if (inpeer) lines[++n] = $0; else print }
    END { flush() }
  ' "$CONF" > "$tmp"
  if cmp -s "$CONF" "$tmp"; then
    rm -f "$tmp"
    die "No peer named/keyed '$target' found. See: ./peerctl.sh list"
  fi
  chmod 600 "$tmp"
  mv "$tmp" "$CONF"
  apply_live
  echo "Removed peer '${target}'. Its tunnel access is revoked immediately."
}

cmd_list() {
  echo "Peers on ${WG_INTERFACE} (${WG_ENDPOINT}:${WG_PORT}):"
  awk '
    /^# peer: / { name = substr($0, 9) }
    /^AllowedIPs/ { print "  " (name ? name : "(unnamed)") "  " $3 }
  ' "$CONF"
  echo ""
  wg show "$WG_INTERFACE" peers 2>/dev/null | wc -l | xargs echo "Live peers:"
  wg show "$WG_INTERFACE" latest-handshakes 2>/dev/null || true
}

case "${1:-}" in
  add) shift; cmd_add "$@" ;;
  remove|rm|revoke) shift; cmd_remove "$@" ;;
  list|ls) cmd_list ;;
  -h|--help|"") usage ;;
  *) echo "Unknown command: $1" >&2; usage >&2; exit 2 ;;
esac
