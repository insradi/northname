#!/bin/bash
# Firewall (nftables), default deny inbound. Applies the rules LIVE with a 3-minute automatic rollback.
# It does not make them permanent: run 03-firewall-confirm.sh from a NEW SSH connection to keep them.
# If that new connection fails, do nothing and the rollback restores the previous state.
# Uses its own table (inet northname) so fail2ban's tables are left alone.
set -euo pipefail

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
short=$ROLE

# join <values...>: the ones that are set, comma separated, as nftables takes them.
join() { local out="" v; for v in "$@"; do if [ -n "$v" ]; then out="${out:+$out, }$v"; fi; done; printf '%s' "$out"; }

# Spares too: a nameserver or node being replaced works from its new address before the old one is gone.
ns_v4=$(join "$NS1_V4" "$NS2_V4" "$NS1_SPARE_V4" "$NS2_SPARE_V4")
ns_v6=$(join "$NS1_V6" "$NS2_V6" "$NS1_SPARE_V6" "$NS2_SPARE_V6")
node_v4=$(join "$NODE_V4" "$NODE_SPARE_V4")
box_v4=$(join "${BOX_V4:-}" "${BOX_SPARE_V4:-}")

case "$short" in
  server)
    if [ -n "$ns_v4" ]; then
      dns_rules="    ip saddr { $ns_v4 } meta l4proto { tcp, udp } th dport 53 accept"
      if [ -n "$ns_v6" ]; then dns_rules="$dns_rules
    ip6 saddr { $ns_v6 } meta l4proto { tcp, udp } th dport 53 accept"; fi
    else
      dns_rules="    # No nameservers of their own yet: this server answers for its domains itself (05-powerdns-primary.sh).
    meta l4proto { tcp, udp } th dport 53 accept"
    fi
    node_rules=""
    if [ -n "$node_v4" ]; then node_rules="
    # WireGuard from node only (07-wireguard.sh).
    ip saddr { $node_v4 } udp dport 51820 accept
    # Node API over the tunnel only (13-node-api.sh): 8080 production, 8082 staging.
    iifname \"wg-northname\" ip saddr 10.77.0.2 tcp dport { 8080, 8082 } accept"; fi
    box_rules=""
    if [ -n "$box_v4" ]; then box_rules="
    # The service box (16-service-box-link.sh): its own tunnel, and its API on that tunnel only.
    ip saddr { $box_v4 } udp dport 51821 accept
    iifname \"wg-nn-box\" ip saddr 10.77.1.2 tcp dport 8090 accept"; fi
    host_rules="    tcp dport { 80, 443 } accept
$dns_rules$node_rules$box_rules" ;;
  node)   host_rules="    # SSH only" ;;
  ns1|ns2) host_rules="    meta l4proto { tcp, udp } th dport 53 accept" ;;
  box)    host_rules="    # Mail coming in, and the web. Nobody hands in mail here, so no 587.
    tcp dport { 25, 80, 443 } accept" ;;
esac

# The port SSH really listens on: some providers move it, and closing it would lock everybody out.
ssh_ports=$(sshd -T 2>/dev/null | awk '$1 == "port" {print $2}' | sort -un | paste -sd, -)

candidate=/etc/nftables.conf.northname-new
cat > "$candidate" <<EOF
#!/usr/sbin/nft -f
# Managed by infra/scripts/03-firewall-apply.sh ($short)
table inet northname
delete table inet northname

table inet northname {
  chain input {
    type filter hook input priority filter; policy drop;
    iif "lo" accept
    ct state established,related accept
    ct state invalid drop
    meta l4proto { icmp, ipv6-icmp } accept
    tcp dport { ${ssh_ports:-22} } accept
$host_rules
  }
  chain forward {
    type filter hook forward priority filter; policy drop;
  }
  chain output {
    type filter hook output priority filter; policy accept;
  }
}
EOF

sec "syntax check"
nft -c -f "$candidate"
echo ok

sec "schedule rollback in 180s"
systemctl stop nft-rollback.timer nft-rollback.service 2>/dev/null || true
systemctl reset-failed nft-rollback.service nft-rollback.timer 2>/dev/null || true
rm -f /root/nft-previous.nft
if nft list table inet northname >/root/nft-previous.nft 2>/dev/null; then
  echo "saved previous northname table"
else
  rm -f /root/nft-previous.nft
fi
systemd-run --quiet --unit=nft-rollback --on-active=180 /bin/sh -c \
  'nft delete table inet northname 2>/dev/null; if [ -s /root/nft-previous.nft ]; then nft -f /root/nft-previous.nft; fi; logger "northname firewall ROLLED BACK"'
systemctl list-timers nft-rollback.timer --no-pager --no-legend

sec "apply live"
nft -f "$candidate"
nft list table inet northname

echo; echo "=== firewall applied on $short; run 03-firewall-confirm.sh within 3 minutes ==="
