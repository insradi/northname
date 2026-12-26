#!/bin/bash
# Base hardening for every Northname host. Idempotent: safe to re-run.
# Sets hostname + /etc/hosts, UTC, full upgrade, unattended-upgrades (security only),
# chrony, fail2ban (sshd), 1 GB swap on hosts with <2 GB RAM. Works on any provider's Debian 13 image: the host's role
# comes from /etc/northname/hosts.conf, which the northname tool writes.
# Does NOT touch sshd config, the firewall, or reboot.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
short=$ROLE
fqdn="$short.$SHOP_DOMAIN"
# The addresses on this host's own interface: behind a provider's NAT they differ from the public ones in hosts.conf.
ipv4=$(ip -4 route get 1.1.1.1 2>/dev/null | sed -nE 's/.* src ([0-9.]+).*/\1/p' | head -n1)
ipv6=$(ip -6 -o addr show scope global | awk '{print $4}' | cut -d/ -f1 | head -n1 || true)

sec "hostname ($fqdn)"
# Images made for cloud platforms reset the hostname and /etc/hosts at every boot unless told not to. When the provider
# moves or copies the machine, they also turn root's login off and make new SSH host keys.
if [ -d /etc/cloud/cloud.cfg.d ]; then
  printf 'preserve_hostname: true\nmanage_etc_hosts: false\ndisable_root: false\nssh_deletekeys: false\n' > /etc/cloud/cloud.cfg.d/99-northname.cfg
  echo "cloud-init leaves the hostname, /etc/hosts, root's key and the host keys alone"
fi
if [ "$(hostnamectl --static)" != "$fqdn" ]; then hostnamectl set-hostname "$fqdn"; fi
hosts_tmp=$(mktemp)
grep -v '# northname-managed' /etc/hosts | grep -Ev '^127\.0\.1\.1[[:space:]]' > "$hosts_tmp" || true
{
  echo "$ipv4 $fqdn $short # northname-managed"
  if [ -n "$ipv6" ]; then echo "$ipv6 $fqdn $short # northname-managed"; fi
} >> "$hosts_tmp"
if ! cmp -s "$hosts_tmp" /etc/hosts; then cat "$hosts_tmp" > /etc/hosts; fi
rm -f "$hosts_tmp"
hostname -f; grep northname-managed /etc/hosts

sec "timezone"
[ "$(timedatectl show -p Timezone --value)" = "UTC" ] || timedatectl set-timezone UTC
timedatectl show -p Timezone --value

sec "what the kernel believes and shows"
# One packet from a neighbour on the provider's network (an ICMP redirect) could otherwise send this host's traffic another
# way, and a program somebody took over could look into the memory of the others of its user (P51). A "-" in front: go on where
# that can't be set, as in a container. systemd's own tool understands the *, and sets it for networks that come later too.
cat > /etc/sysctl.d/60-northname-hardening.conf <<'EOF'
# Managed by infra/scripts/01-base.sh
-net.ipv4.conf.*.accept_redirects = 0
-net.ipv4.conf.*.send_redirects = 0
-net.ipv6.conf.*.accept_redirects = 0
-kernel.yama.ptrace_scope = 1
-kernel.kptr_restrict = 1
EOF
/usr/lib/systemd/systemd-sysctl /etc/sysctl.d/60-northname-hardening.conf || true
echo "believes a neighbour's word for a better way: $(if cat /proc/sys/net/ipv4/conf/*/accept_redirects /proc/sys/net/ipv6/conf/*/accept_redirects 2>/dev/null | grep -q 1; then echo yes; else echo no; fi)"

sec "leftovers of the provider's installer"
# Some leave an empty /etc/rc.local that is marked as a program: systemd can't run it, so every start ends with a failed
# service. One with something in it is left alone.
if [ -x /etc/rc.local ] && [ ! -s /etc/rc.local ]; then
  chmod a-x /etc/rc.local
  systemctl daemon-reload
  systemctl reset-failed rc-local.service 2>/dev/null || true
  echo "/etc/rc.local is empty: no longer run at every start"
else
  echo "none"
fi

sec "full upgrade"
apt-get update -q
apt-get -q -y -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold full-upgrade

sec "packages"
# chrony conflicts with systemd-timesyncd; apt removes timesyncd automatically.
apt-get -q -y --no-install-recommends install \
  unattended-upgrades apt-listchanges chrony fail2ban python3-systemd nftables

sec "unattended-upgrades (security only)"
cat > /etc/apt/apt.conf.d/20auto-upgrades <<'EOF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
APT::Periodic::AutocleanInterval "7";
EOF
cat > /etc/apt/apt.conf.d/52northname-unattended <<'EOF'
// Security updates only. No automatic reboots (reboots are done by hand).
Unattended-Upgrade::Origins-Pattern {
        "origin=Debian,codename=${distro_codename}-security,label=Debian-Security";
        "origin=Debian,codename=${distro_codename},label=Debian-Security";
};
Unattended-Upgrade::Automatic-Reboot "false";
Unattended-Upgrade::Remove-Unused-Kernel-Packages "true";
EOF
systemctl enable --now unattended-upgrades >/dev/null
unattended-upgrade --dry-run 2>&1 | tail -n 3 || true

sec "chrony"
systemctl enable --now chrony >/dev/null
chronyc -n tracking | grep -E 'Reference ID|Leap status' || true

sec "fail2ban (sshd)"
cat > /etc/fail2ban/jail.d/northname-sshd.conf <<'EOF'
[sshd]
enabled  = true
backend  = systemd
maxretry = 5
findtime = 10m
bantime  = 1h
EOF
systemctl enable fail2ban >/dev/null
systemctl restart fail2ban
sleep 2
fail2ban-client status sshd | grep -E 'Currently banned|Total failed' || true

sec "swap"
mem_mb=$(free -m | awk '/^Mem:/ {print $2}')
if [ "$mem_mb" -lt 2048 ]; then
  if [ -z "$(swapon --show=NAME --noheadings)" ]; then
    # (Re)create /swapfile if it is missing or not a valid swap area. It is not active here, so this is safe.
    if [ "$(blkid -p -s TYPE -o value /swapfile 2>/dev/null || true)" != "swap" ]; then
      rm -f /swapfile
      dd if=/dev/zero of=/swapfile bs=1M count=1024 status=none
      chmod 600 /swapfile
      mkswap /swapfile >/dev/null
    fi
    swapon /swapfile
  fi
  grep -qE '^/swapfile[[:space:]]' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
  echo 'vm.swappiness=10' > /etc/sysctl.d/60-northname-swap.conf
  sysctl -q -p /etc/sysctl.d/60-northname-swap.conf
else
  echo "RAM ${mem_mb} MB, no swap needed"
  # Remove a leftover /swapfile fstab entry from the provider image if the file is not a usable, active swap.
  if grep -qE '^/swapfile[[:space:]]' /etc/fstab \
     && ! grep -qx /swapfile <<< "$(swapon --show=NAME --noheadings)" \
     && [ "$(blkid -p -s TYPE -o value /swapfile 2>/dev/null || true)" != "swap" ]; then
    sed -i '\#^/swapfile[[:space:]]#d' /etc/fstab
    [ -f /swapfile ] && [ ! -s /swapfile ] && rm -f /swapfile
    systemctl daemon-reload
    systemctl reset-failed swapfile.swap 2>/dev/null || true
    echo "removed stale /swapfile entry from /etc/fstab"
  fi
fi
swapon --show

sec "cleanup"
apt-get -q -y autoremove --purge
apt-get -q clean

sec "result"
echo "debian_version: $(cat /etc/debian_version)"
echo "running kernel: $(uname -r)"
latest_kernel=$( (ls -1 /boot/vmlinuz-* 2>/dev/null || true) | sed 's#.*/vmlinuz-##' | sort -V | tail -n1)
echo "newest installed kernel: ${latest_kernel:-none (the host system provides it)}"
if [ -f /var/run/reboot-required ] || { [ -n "$latest_kernel" ] && [ "$latest_kernel" != "$(uname -r)" ]; }; then
  echo "REBOOT REQUIRED"
else
  echo "no reboot required"
fi
echo; echo "=== base done on $fqdn ==="
