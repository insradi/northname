#!/bin/bash
# Read-only inspection. Changes nothing on the server.
set -uo pipefail
sec() { printf '\n--- %s ---\n' "$1"; }
sec "identity";   hostname; hostname -f 2>/dev/null; systemd-detect-virt 2>/dev/null
sec "os";         grep PRETTY_NAME /etc/os-release; echo "debian_version: $(cat /etc/debian_version)"; uname -r
sec "cpu/ram";    echo "cpus: $(nproc)"; free -m
sec "disk";       df -h -x tmpfs -x devtmpfs
sec "swap";       swapon --show; echo "(end swap)"
sec "network";    ip -br addr; echo; ip route show default; ip -6 route show default
sec "dns resolver"; cat /etc/resolv.conf
sec "apt sources"; cat /etc/apt/sources.list 2>/dev/null; ls -1 /etc/apt/sources.list.d/ 2>/dev/null; for f in /etc/apt/sources.list.d/*.sources; do [ -f "$f" ] && { echo "# $f"; cat "$f"; }; done
sec "pending upgrades"; apt list --upgradable 2>/dev/null | tail -n +2 | wc -l
sec "ssh config"; sshd -T 2>/dev/null | grep -Ei '^(port|permitrootlogin|passwordauthentication|pubkeyauthentication|kbdinteractiveauthentication) '
sec "authorized keys"; ls -la /root/.ssh 2>/dev/null; awk '{print $1, $NF}' /root/.ssh/authorized_keys 2>/dev/null
sec "time";       timedatectl 2>/dev/null | grep -Ei 'time zone|synchronized|ntp service'
sec "firewall";   command -v nft >/dev/null && nft list ruleset 2>/dev/null | head -40; command -v ufw >/dev/null && ufw status; command -v iptables >/dev/null && iptables -S 2>/dev/null | head -20
sec "listening";  ss -tulpn
sec "services";   systemctl list-units --type=service --state=running --no-pager --no-legend | awk '{print $1}'
sec "users with shells"; awk -F: '$7 ~ /(bash|sh|zsh)$/ {print $1}' /etc/passwd
echo; echo "=== inspect done ==="
