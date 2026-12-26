#!/bin/bash
# 24-go-live.sh: server only. Ends standby: opens the sites and starts Horizon, the scheduler and the backups. For a new
# server once its data is in, and for undoing 23-standby.sh. Idempotent.
#
# Two servers must never be live at once: both would renew domains and send the same emails. So it first looks at the
# server the world is sent to (the shop's domain in ns1/ns2's DNS), and refuses while that is another host that still answers.
set -euo pipefail

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
[ "$ROLE" = server ] || { echo "This script is for server, and this host is $ROLE" >&2; exit 1; }
[ "$SPARE" = no ] || { echo "hosts.conf calls this host the spare. Make it SERVER_V4 first: only the server in use goes live" >&2; exit 1; }

ROOT=/srv/northname
ENVS=()
for e in production staging; do if [ -f "$ROOT/$e/current/artisan" ]; then ENVS+=("$e"); fi; done
[ ${#ENVS[@]} -gt 0 ] || { echo "No release on this server yet: push one first" >&2; exit 1; }
artisan() { local e=$1; shift; ( cd "$ROOT/$e/current" && runuser -u "nn-$e" -- /usr/bin/php artisan "$@" ); }

sec "is another server live?"
# other_live <address>: does a server there serve the shop? 503 is the maintenance page; no answer means it is gone.
other_live() {
  local code
  code=$(curl -sk --max-time 10 -o /dev/null -w '%{http_code}' --resolve "$SHOP_DOMAIN:443:$1" "https://$SHOP_DOMAIN/up" || true)
  echo "$1 answers HTTP $code"
  [ "$code" != 000 ] && [ "$code" != 503 ]
}
# Without a nameserver of its own the shop may be new, and its domain still lead to whatever was there before.
sent_to=""
if [ -n "$NS1_V4" ]; then sent_to=$(dig +short +time=3 +tries=1 @"$NS1_V4" "$SHOP_DOMAIN" A 2>/dev/null | tail -n1); fi
others=$(printf '%s\n' "$SERVER_SPARE_V4" "$sent_to" | grep -E '^[0-9.]+$' | grep -vxF "$MY_V4" | sort -u || true)
if [ -e /etc/northname/standby ]; then
  for address in $others; do
    if other_live "$address"; then echo "ABORT: that server is still open. Close it first (23-standby.sh), or its orders and renewals would happen twice." >&2; exit 1; fi
  done
  echo "no other server is open"
else
  echo "this server is live already"
fi

sec "data"
tables_in() { mariadb -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='northname_$1'"; }
# Production's customers must not find the placeholder page because only its data came along.
for e in production staging; do
  if [ ! -f "$ROOT/$e/current/artisan" ] && [ "$(tables_in "$e")" -gt 0 ]; then echo "ABORT: $e has data here but no release (rebuild.sh $e <release>, or ./northname promote)" >&2; exit 1; fi
done
for e in "${ENVS[@]}"; do
  tables=$(tables_in "$e")
  [ "$tables" -gt 0 ] || { echo "ABORT: northname_$e is empty" >&2; exit 1; }
  artisan "$e" migrate --force --no-interaction | grep -vE '^\s*$' | sed 's/^ */  /'
  # The credentials in Settings open only with the APP_KEY they were saved with.
  artisan "$e" settings:check
  # The data came with the old server's SFTP key; the storage for backups has to know this one's.
  if [ -s /etc/northname/backup/sftp_ed25519.pub ]; then artisan "$e" backup:sftp-key "$(cat /etc/northname/backup/sftp_ed25519.pub)" >/dev/null; fi
  artisan "$e" optimize >/dev/null
  echo "$e: $tables tables, configuration rebuilt"
done
systemctl reload php8.4-fpm

sec "opening"
rm -f /etc/northname/standby
for e in "${ENVS[@]}"; do
  artisan "$e" up | grep . | sed 's/^ */  /' || true
  systemctl start "northname-horizon@$e" "northname-schedule@$e.timer"
done
if [ -f /etc/systemd/system/northname-backup.timer ]; then systemctl start northname-backup.timer; fi
sleep 5

sec "result"
bad=0
for e in "${ENVS[@]}"; do
  host=$SHOP_DOMAIN; [ "$e" = staging ] && host=staging.$SHOP_DOMAIN
  code=$(curl -skL -o /dev/null -w '%{http_code}' --resolve "$host:80:127.0.0.1" --resolve "$host:443:127.0.0.1" "http://$host/up" || true)
  horizon=$(systemctl is-active "northname-horizon@$e" || true)
  echo "$e: HTTP $code, Horizon $horizon, scheduler $(systemctl is-active "northname-schedule@$e.timer" || true)"
  if [ "$code" != 200 ] || [ "$horizon" != active ]; then bad=1; fi
done
[ "$bad" = 0 ] || { echo "Not everything came up: see above" >&2; exit 1; }
echo "=== live on $(hostname -f) ==="
