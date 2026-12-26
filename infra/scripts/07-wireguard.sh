#!/bin/bash
# P03: WireGuard link server <-> node. Idempotent: safe to re-run.
#
# - server: 10.77.0.1/30 on wg-northname, listens on UDP 51820. The firewall (03-firewall-apply.sh) allows that
#   port from node's IPv4 only.
# - node:   10.77.0.2/30, connects to server over IPv4 with a 25 s keepalive. It exposes no listening port.
# - Underlay is IPv4 on purpose: IPv6 here depends on the upstream gateway workaround (09-ipv6-gateway.sh).
# - Private keys are generated on each host and never leave it; the config file holds no key (PostUp loads it).
#
# The peer's PUBLIC key is piped in on stdin (public keys are not secret); ./northname does it:
#   first run on each host without a key: it only creates that host's key pair
#   then /etc/wireguard/northname.pub of each host goes to the other one. Later runs reuse the stored peer key.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
case "$ROLE" in server|node) me=$ROLE ;; *) echo "This script is for server and node, and this host is $ROLE" >&2; exit 1 ;; esac

IF=wg-northname
PORT=51820
# When server and node are replaced together, the two new hosts pair up with each other, and so do the two old ones.
endpoint=$SERVER_V4
if [ "$SPARE" = yes ] && [ -n "$SERVER_SPARE_V4" ]; then endpoint=$SERVER_SPARE_V4; fi
SERVER_WG=10.77.0.1
NODE_WG=10.77.0.2
DIR=/etc/wireguard
KEY=$DIR/northname.key
PUB=$DIR/northname.pub
PEER=$DIR/northname-peer.pub
CONF=$DIR/$IF.conf

sec "packages"
if ! command -v wg >/dev/null 2>&1; then
  apt-get update -q
  apt-get -q -y --no-install-recommends install wireguard-tools
fi
wg --version

sec "key pair"
install -d -m 700 -o root -g root "$DIR"
if [ ! -s "$KEY" ]; then
  ( umask 077; wg genkey > "$KEY" )
  echo "generated a new private key (not printed)"
fi
chmod 600 "$KEY"
wg pubkey < "$KEY" > "$PUB"
chmod 644 "$PUB"
echo "$me public key: $(cat "$PUB")"

sec "peer public key"
piped=""
if [ ! -t 0 ]; then
  IFS= read -r -t 10 piped || true
  # Keep only base64 characters: drops CR/LF and the UTF-8 BOM that Windows PowerShell may add when piping.
  piped=$(printf '%s' "$piped" | LC_ALL=C tr -cd 'A-Za-z0-9+/=')
fi
if [ -n "$piped" ]; then
  if [ "${#piped}" -ne 44 ] || [ "$(printf '%s' "$piped" | base64 -d 2>/dev/null | wc -c)" -ne 32 ]; then
    echo "ABORT: piped peer key is not a WireGuard public key (got ${#piped} characters)" >&2
    exit 1
  fi
  if [ "$piped" = "$(cat "$PUB")" ]; then
    echo "ABORT: piped key is this host's own public key; pipe in the OTHER host's key" >&2
    exit 1
  fi
  printf '%s\n' "$piped" > "$PEER"
  chmod 644 "$PEER"
  echo "stored peer public key: $piped"
fi
if [ ! -s "$PEER" ]; then
  echo "No peer public key yet. Run again with the other host's public key piped in (see header)."
  exit 0
fi
peer=$(tr -d '\n' < "$PEER")

sec "config"
candidate=$(mktemp)
if [ "$me" = server ]; then
  cat > "$candidate" <<EOF
# Managed by infra/scripts/07-wireguard.sh (server)
[Interface]
Address = $SERVER_WG/30
ListenPort = $PORT
PostUp = wg set %i private-key $KEY

[Peer]
# node
PublicKey = $peer
AllowedIPs = $NODE_WG/32
EOF
else
  cat > "$candidate" <<EOF
# Managed by infra/scripts/07-wireguard.sh (node)
[Interface]
Address = $NODE_WG/30
PostUp = wg set %i private-key $KEY

[Peer]
# server
PublicKey = $peer
AllowedIPs = $SERVER_WG/32
Endpoint = $endpoint:$PORT
PersistentKeepalive = 25
EOF
fi

changed=no
if ! cmp -s "$candidate" "$CONF" 2>/dev/null; then
  install -m 600 -o root -g root "$candidate" "$CONF"
  changed=yes
  echo "wrote $CONF"
else
  echo "$CONF unchanged"
fi
rm -f "$candidate"

sec "service"
systemctl enable "wg-quick@$IF" >/dev/null
if systemctl is-active --quiet "wg-quick@$IF"; then
  if [ "$changed" = yes ]; then
    systemctl restart "wg-quick@$IF"
    echo "restarted wg-quick@$IF"
  fi
else
  systemctl start "wg-quick@$IF"
  echo "started wg-quick@$IF"
fi
systemctl is-enabled "wg-quick@$IF"
systemctl is-active "wg-quick@$IF"

if [ "$me" = server ] && ! grep -q "udp dport $PORT" <<< "$(nft list ruleset 2>/dev/null)"; then
  echo "WARNING: the firewall does not allow UDP $PORT yet; apply and confirm 03-firewall-apply.sh on server" >&2
fi

sec "status"
# Shows the peer, endpoint and latest handshake; the private key is never printed by 'wg show'.
wg show "$IF"
if [ "$me" = node ]; then
  if ping -c 3 -W 2 "$SERVER_WG" >/dev/null 2>&1; then
    echo "node -> server over the tunnel ($SERVER_WG): OK"
  else
    echo "node -> server over the tunnel ($SERVER_WG): NO REPLY (yet)"
  fi
fi

echo; echo "=== WireGuard on $me done ==="
