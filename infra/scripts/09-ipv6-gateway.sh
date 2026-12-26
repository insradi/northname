#!/bin/bash
# A workaround for a provider whose IPv6 gateway is unreliable. Idempotent: safe to re-run. Without IPV6_GATEWAY and
# IPV6_GATEWAY_MAC in infra/hosts.conf, or where the default route goes elsewhere, it does nothing.
#
# Seen in 2026: a gateway that forwards traffic but rarely answers neighbour solicitations, and sends ICMPv6 redirects to
# link-local routers that never answer. About 1 in 30 new IPv6 connections timed out while the neighbour entry was FAILED.
#
# What it does:
#   - a permanent neighbour entry for the gateway (restored at boot and on ifup)
#   - ignore IPv6 redirects
# If the gateway's link-layer address ever changes, IPv6 breaks on these hosts (IPv4 and SSH don't):
#   remove with: systemctl disable --now northname-ipv6-gateway; rm /etc/network/if-up.d/northname-ipv6-gateway
set -euo pipefail

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
GW=${IPV6_GATEWAY:-}
MAC=${IPV6_GATEWAY_MAC:-}
echo "host: $ROLE"
if [ -z "$GW" ] || [ -z "$MAC" ]; then echo "no gateway to pin (IPV6_GATEWAY in infra/hosts.conf): nothing to do"; exit 0; fi
IFACE=$(ip -6 route show default | sed -nE "s/^default via $GW dev ([^ ]+).*/\1/p" | head -n 1)
if [ -z "$IFACE" ]; then echo "the default IPv6 route isn't through $GW here: nothing to work around"; exit 0; fi
if [ "$ROLE" = server ]; then target=$NS1_V6; port=53; tname=ns1; else target=$SERVER_V6; port=22; tname=server; fi

sec "safety check"
learned=$(ip -6 neigh show "$GW" dev "$IFACE" | awk '/lladdr/ {for (i = 1; i <= NF; i++) if ($i == "lladdr") print $(i+1)}' | sed -n 1p)
if [ -n "$learned" ] && [ "$learned" != "$MAC" ]; then
  echo "ABORT: $GW currently resolves to $learned, expected $MAC. Not pinning." >&2
  exit 1
fi
echo "gateway $GW on $IFACE, learned lladdr: ${learned:-none right now}, expected $MAC"

sec "ignore IPv6 redirects"
sysctl_file=/etc/sysctl.d/60-northname-ipv6.conf
sysctl_tmp=$(mktemp)
cat > "$sysctl_tmp" <<EOF
# Managed by infra/scripts/09-ipv6-gateway.sh: the upstream gateway redirects to unreachable routers.
net.ipv6.conf.all.accept_redirects = 0
net.ipv6.conf.default.accept_redirects = 0
net.ipv6.conf.$IFACE.accept_redirects = 0
EOF
if ! cmp -s "$sysctl_tmp" "$sysctl_file" 2>/dev/null; then install -m 644 "$sysctl_tmp" "$sysctl_file"; echo "updated $sysctl_file"; fi
rm -f "$sysctl_tmp"
sysctl -q -p "$sysctl_file"
echo "accept_redirects: all=$(sysctl -n net.ipv6.conf.all.accept_redirects) $IFACE=$(sysctl -n net.ipv6.conf.$IFACE.accept_redirects)"

sec "persistent neighbour entry"
cmd="/usr/sbin/ip -6 neigh replace $GW lladdr $MAC dev $IFACE nud permanent"
unit=/etc/systemd/system/northname-ipv6-gateway.service
unit_tmp=$(mktemp)
cat > "$unit_tmp" <<EOF
# Managed by infra/scripts/09-ipv6-gateway.sh
[Unit]
Description=Pin the upstream IPv6 gateway's link-layer address (it rarely answers neighbour solicitations)
Wants=network-online.target
After=network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=$cmd
ExecStop=-/usr/sbin/ip -6 neigh del $GW dev $IFACE

[Install]
WantedBy=multi-user.target
EOF
if ! cmp -s "$unit_tmp" "$unit" 2>/dev/null; then install -m 644 "$unit_tmp" "$unit"; systemctl daemon-reload; echo "updated $unit"; fi
rm -f "$unit_tmp"
systemctl enable northname-ipv6-gateway.service >/dev/null 2>&1

if [ -d /etc/network/if-up.d ]; then
  hook=/etc/network/if-up.d/northname-ipv6-gateway
  hook_tmp=$(mktemp)
  cat > "$hook_tmp" <<EOF
#!/bin/sh
# Managed by infra/scripts/09-ipv6-gateway.sh: re-pin the IPv6 gateway whenever $IFACE comes up.
[ "\$IFACE" = "$IFACE" ] || exit 0
$cmd || true
EOF
  if ! cmp -s "$hook_tmp" "$hook" 2>/dev/null; then install -m 755 "$hook_tmp" "$hook"; echo "updated $hook"; fi
  rm -f "$hook_tmp"
fi

$cmd
systemctl restart northname-ipv6-gateway.service
ip -6 neigh flush dev "$IFACE" nud failed 2>/dev/null || true
ip -6 route flush cache 2>/dev/null || true
echo "neighbours now:"; ip -6 neigh show dev "$IFACE" | sed 's/^/  /'

sec "verify"
echo "ping gateway:  $(ping -6 -c 3 -W 2 "$GW" 2>&1 | grep -oE '[0-9]+% packet loss')"
echo "ping internet: $(ping -6 -c 3 -W 2 2606:4700:4700::1111 2>&1 | grep -oE '[0-9]+% packet loss')"
fails=0
for i in $(seq 1 30); do
  timeout 4 bash -c "exec 3<>/dev/tcp/$target/$port" 2>/dev/null || fails=$((fails + 1))
  sleep 0.5
done
echo "tcp6 -> $tname:$port: 30 attempts, $fails failed"
echo "gateway entry: $(ip -6 neigh show "$GW" dev "$IFACE")"
echo "=== ipv6 gateway workaround done on $(hostname -f) ==="
