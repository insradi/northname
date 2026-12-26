#!/bin/bash
# SSH: key-only login. Disables password and keyboard-interactive auth; root may log in with a key only.
# Lockout guard: refuses to change anything unless THIS session logged in with a public key.
# Idempotent: safe to re-run.
set -euo pipefail

sec() { printf '\n--- %s ---\n' "$1"; }
conf=/etc/ssh/sshd_config.d/00-northname.conf
. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }

sec "lockout guard"
[ -s /root/.ssh/authorized_keys ] || { echo "ABORT: /root/.ssh/authorized_keys is empty" >&2; exit 1; }
read -r client_ip client_port _ <<< "${SSH_CLIENT:-}"
[ -n "${client_port:-}" ] || { echo "ABORT: not running over SSH (SSH_CLIENT unset)" >&2; exit 1; }
if grep -qF "Accepted publickey for root from $client_ip port $client_port " <<< "$(journalctl -u ssh --since "-1h" --no-pager -o cat)"; then
  echo "OK: this session ($client_ip:$client_port) authenticated with a public key"
else
  echo "ABORT: could not confirm public-key login for this session ($client_ip:$client_port)" >&2
  exit 1
fi

sec "other sshd_config.d files (first value wins; 00- is read first)"
ls -1 /etc/ssh/sshd_config.d/ 2>/dev/null || true
grep -n -i 'Include' /etc/ssh/sshd_config || true

sec "write $conf"
new=$(mktemp)
cat > "$new" <<'EOF'
# Managed by infra/scripts/02-ssh.sh
PubkeyAuthentication yes
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin prohibit-password
PermitEmptyPasswords no
LoginGraceTime 60
# Nobody uses these here, and each is one more thing a stolen session could (P51). The two checksums are the old ones.
X11Forwarding no
PermitTunnel no
MACs -hmac-sha1*,umac-64*
EOF
# The tool works from server with your key lent to it (ssh -A), and reaches a rehearsal's hosts through it. No other host is a
# way to somewhere else.
if [ "$ROLE" != server ]; then printf 'AllowAgentForwarding no\nAllowTcpForwarding no\n' >> "$new"; fi
if ! cmp -s "$new" "$conf" 2>/dev/null; then
  install -m 644 "$new" "$conf"
  echo "written"
else
  echo "unchanged"
fi
rm -f "$new"

sec "validate and reload"
sshd -t
systemctl reload ssh
sshd -T | grep -Ei '^(permitrootlogin|passwordauthentication|pubkeyauthentication|kbdinteractiveauthentication|x11forwarding|allowtcpforwarding|allowagentforwarding) '

echo; echo "=== ssh done on $(hostname -f) ==="
