#!/bin/bash
# 23-standby.sh: server only. Closes the registrar on this server so its data can move to another one: visitors get a
# maintenance page (503), and nothing writes any more: no orders, no renewals, no registry calls, no emails. The backup
# taken right after this is complete. 24-go-live.sh on the same host opens it again. Idempotent.
#
# DNS goes on: ns1 and ns2 answer as before, and this server stays their primary until 06 points them elsewhere.
#
# /etc/northname/standby is the switch: nginx closes the sites while it exists (04), and Horizon, the scheduler and the
# backup timer don't start.
set -euo pipefail

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
[ "$ROLE" = server ] || { echo "This script is for server, and this host is $ROLE" >&2; exit 1; }

ROOT=/srv/northname
ENVS=()
for e in production staging; do if [ -f "$ROOT/$e/current/artisan" ]; then ENVS+=("$e"); fi; done
artisan() { local e=$1; shift; ( cd "$ROOT/$e/current" && runuser -u "nn-$e" -- /usr/bin/php artisan "$@" ); }

# wait_for <seconds> <unit>: until a oneshot that is running has finished
wait_for() {
  local left=$1
  while [ "$(systemctl show -p ActiveState --value "$2")" = activating ] && [ "$left" -gt 0 ]; do sleep 2; left=$((left - 2)); done
  if [ "$(systemctl show -p ActiveState --value "$2")" = activating ]; then echo "$2 is still running" >&2; return 1; fi
}

sec "closing"
if [ ! -e /etc/northname/standby ]; then echo "closed to move its data, $(date -u '+%Y-%m-%d %H:%M UTC')" > /etc/northname/standby; fi
cat /etc/northname/standby
for e in "${ENVS[@]}"; do artisan "$e" down --retry=300 | sed 's/^ */  /' | grep . || true; done

sec "scheduler and backups"
systemctl stop northname-backup.timer 2>/dev/null || true
for e in "${ENVS[@]}"; do systemctl stop "northname-schedule@$e.timer"; done
for e in "${ENVS[@]}"; do wait_for 300 "northname-schedule@$e.service"; done
wait_for 1800 northname-backup.service
echo "stopped"

sec "work already queued"
# setting <env> <key>: from the shared .env
setting() { sed -n "s/^$2=//p" "$ROOT/$1/shared/.env" | tail -n1; }
# queued <env>: jobs waiting or in progress, and jobs put off until later
queued() {
  local db prefix key now=0 later=0 n
  db=$(setting "$1" REDIS_DB); prefix=$(setting "$1" REDIS_PREFIX)
  while IFS= read -r key; do
    case "$key" in
      *:notify) ;;
      *:delayed) n=$(redis-cli -n "$db" ZCARD "$key"); later=$((later + n)) ;;
      *:reserved) n=$(redis-cli -n "$db" ZCARD "$key"); now=$((now + n)) ;;
      *) n=$(redis-cli -n "$db" LLEN "$key"); now=$((now + n)) ;;
    esac
  done < <(redis-cli -n "$db" --scan --pattern "${prefix}queues:*")
  echo "$now $later"
}
REDISCLI_AUTH=$(tr -d '\n' < /etc/northname/secrets/redis); export REDISCLI_AUTH
for e in "${ENVS[@]}"; do
  if ! systemctl is-active --quiet "northname-horizon@$e"; then echo "$e: Horizon wasn't running"; continue; fi
  for _ in $(seq 1 100); do
    read -r now later <<< "$(queued "$e")"
    if [ "$now" -eq 0 ]; then break; fi
    sleep 3
  done
  systemctl stop "northname-horizon@$e"
  if [ "$now" -gt 0 ]; then echo "$e: WARNING: $now job(s) were still waiting after 5 minutes and stay behind on this server"; else echo "$e: all jobs done, Horizon stopped"; fi
  if [ "$later" -gt 0 ]; then echo "$e: $later job(s) put off until later stay behind; the hourly and five-minute runs queue that work again"; fi
done

sec "result"
for e in "${ENVS[@]}"; do echo "$e: Horizon $(systemctl is-active "northname-horizon@$e" || true), scheduler $(systemctl is-active "northname-schedule@$e.timer" || true)"; done
echo "visitors get: HTTP $(curl -sk -o /dev/null -w '%{http_code}' --resolve "$SHOP_DOMAIN:443:$(ip -4 route get 1.1.1.1 | sed -nE 's/.* src ([0-9.]+).*/\1/p' | head -n1)" "https://$SHOP_DOMAIN/" || true)"
echo "=== closed on $(hostname -f); 24-go-live.sh opens it again ==="
