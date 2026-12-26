#!/bin/bash
# Is this host fit for its role? Changes nothing. ./northname runs it on every new host first; any provider will do.
# One line per requirement: OK, WARN (works, but know it) or FAIL (`northname` stops there).
set -uo pipefail

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }

fails=0
ok()   { printf 'OK    %s\n' "$*"; }
warn() { printf 'WARN  %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; fails=$((fails + 1)); }
# tcp <host> <port>: can this host open a connection there?
tcp()  { timeout 6 bash -c "exec 3<>/dev/tcp/$1/$2" 2>/dev/null; }

# Least that works, and what the role is comfortable with (MB of memory, GB of disk).
case "$ROLE" in
  server) cpu=2; cpu_good=4; ram=3500; ram_good=7000; disk=30 ;;
  box)    cpu=1; cpu_good=1; ram=900;  ram_good=1800; disk=10 ;;
  *)      cpu=1; cpu_good=1; ram=430;  ram_good=900;  disk=8 ;;
esac

. /etc/os-release
if [ "${ID:-}" = debian ] && [ "${VERSION_ID:-}" = 13 ]; then ok "Debian $(cat /etc/debian_version)"; else fail "needs Debian 13, this is ${PRETTY_NAME:-unknown}"; fi
case "$(uname -m)" in x86_64) ok "x86_64" ;; *) warn "$(uname -m): everything was built and tested on x86_64" ;; esac

virt=$(systemd-detect-virt 2>/dev/null || true)
case "$virt" in
  openvz|lxc|lxc-libvirt|docker|podman|wsl) fail "$virt shares the provider's kernel: WireGuard and the firewall need a real virtual machine (KVM)" ;;
  systemd-nspawn) warn "a container: fine for a rehearsal, not for the real thing" ;;
  *) ok "virtualisation: ${virt:-none}" ;;
esac
if [ "$(ps -p 1 -o comm=)" = systemd ]; then ok "systemd"; else fail "systemd doesn't run this host"; fi
# Only node and a service box are reached through a tunnel.
if [ "$ROLE" = node ] || [ "$ROLE" = box ] || { [ "$ROLE" = server ] && [ -n "$NODE_V4$NODE_SPARE_V4${BOX_V4:-}${BOX_SPARE_V4:-}" ]; }; then
  # Making an interface (and removing it at once) is the only proof that holds on every kind of host.
  if ip link add nn-check type wireguard 2>/dev/null; then ip link del nn-check; ok "WireGuard works"; else fail "WireGuard doesn't work here: the kernel has no support for it"; fi
fi

have=$(nproc)
if [ "$have" -ge "$cpu_good" ]; then ok "$have vCPU"; elif [ "$have" -ge "$cpu" ]; then warn "$have vCPU: works, $cpu_good is better"; else fail "$have vCPU, needs at least $cpu"; fi
have=$(free -m | awk '/^Mem:/ {print $2}')
if [ "$have" -ge "$ram_good" ]; then ok "$have MB memory"; elif [ "$have" -ge "$ram" ]; then warn "$have MB memory: tight, $ram_good is better"; else fail "$have MB memory, needs at least $ram"; fi
have=$(df -BG --output=avail / | tail -n1 | tr -dc 0-9)
if [ "$have" -ge "$disk" ]; then ok "$have GB of disk free"; else fail "$have GB of disk free, needs at least $disk"; fi

if [ -n "$(ip -4 -o addr show to "$MY_V4" 2>/dev/null)" ]; then
  ok "$MY_V4 is this host's own address"
else
  warn "$MY_V4 reaches this host through the provider's NAT: the provider must pass every port on (22, 80, 443; 53 for DNS; UDP 51820 for node and 51821 for a box; for the box itself 22, 25, 80, 443)"
fi
if [ -z "$MY_V6" ]; then
  warn "no IPv6 address: this host will be reachable over IPv4 only"
elif [ -z "$(ip -6 -o addr show to "$MY_V6" 2>/dev/null)" ]; then
  fail "$MY_V6 isn't on this host: switch IPv6 on at the provider, or leave it out"
elif ping -6 -c 2 -W 3 2606:4700:4700::1111 >/dev/null 2>&1; then
  ok "$MY_V6 reaches the internet"
else
  warn "$MY_V6 doesn't reach the internet (yet)"
fi

if getent hosts deb.debian.org >/dev/null; then ok "looks up names"; else fail "can't look up deb.debian.org: check /etc/resolv.conf"; fi
if [ "$ROLE" = box ]; then
  # Incoming mail can only be tried from outside, but a provider that closes port 25 closes it both ways.
  if tcp gmail-smtp-in.l.google.com 25; then ok "port 25 (mail) is open"; else warn "port 25 is closed on the way out: ask the provider whether mail may come IN on it, or this box can't take mail"; fi
fi
if [ "$ROLE" = server ] || [ "$ROLE" = box ]; then
  if tcp email-smtp.eu-north-1.amazonaws.com 587; then ok "outgoing email (port 587) is open"; else warn "port 587 to Amazon SES is closed: ask the provider to open it, or no email leaves"; fi
fi
if [ "$ROLE" = node ]; then
  if tcp epptest.ficora.fi 700; then ok "reaches Traficom's EPP test service"; else warn "can't reach Traficom's EPP service (port 700): expected until Traficom allows $MY_V4"; fi
fi

# A new host should listen on SSH only; something the provider put on these ports would be in the way.
if [ ! -e /srv/northname ] && [ ! -e /etc/powerdns ]; then
  for port in 25 53 80 443; do
    who=$(ss -Hltnp "sport = :$port" 2>/dev/null | grep -oP 'users:\(\("\K[^"]+' | sort -u | paste -sd, -)
    if [ "$port" = 53 ] && [ "$who" = systemd-resolve ]; then continue; fi  # 06 switches its listener off
    if [ -n "$who" ]; then warn "$who already uses port $port: remove it first"; fi
  done
fi

if [ "$fails" -gt 0 ]; then echo; echo "$fails requirement(s) not met for $ROLE"; exit 1; fi
echo; echo "=== fit to be $ROLE ==="
