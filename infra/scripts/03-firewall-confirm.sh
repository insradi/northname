#!/bin/bash
# Confirms the firewall from 03-firewall-apply.sh: cancels the rollback and makes the rules permanent.
# Run it over a NEW SSH connection, which proves SSH still works with the rules in place.
set -euo pipefail

candidate=/etc/nftables.conf.northname-new

if ! nft list table inet northname >/dev/null 2>&1; then
  echo "ABORT: northname table is not loaded (rollback already fired?). Re-run 03-firewall-apply.sh." >&2
  exit 1
fi

systemctl stop nft-rollback.timer nft-rollback.service 2>/dev/null || true
systemctl reset-failed nft-rollback.service nft-rollback.timer 2>/dev/null || true
echo "rollback cancelled"

if [ -f "$candidate" ]; then
  [ -f /etc/nftables.conf.debian-orig ] || cp -a /etc/nftables.conf /etc/nftables.conf.debian-orig
  install -m 755 "$candidate" /etc/nftables.conf
  rm -f "$candidate" /root/nft-previous.nft
fi
systemctl enable nftables >/dev/null
echo "rules saved to /etc/nftables.conf, nftables enabled at boot"

# fail2ban keeps its own table; make sure it is still running.
systemctl is-active fail2ban

echo; echo "=== firewall confirmed on $(hostname -f) ==="
