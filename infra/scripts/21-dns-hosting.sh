#!/bin/bash
# P41: DNS hosting for the web app (server only). Idempotent: safe to re-run. Run after 04 (the shared .env files)
# and 05 (PowerDNS, its API key and the catalog zone).
#
# - Writes the PowerDNS API key (/etc/northname/secrets/pdns-api, made by 05, never printed) into each environment's
#   shared .env as PDNS_API_KEY, a bootstrap value like NODE_API_SECRET. Staging and production share the one
#   PowerDNS: each marks the zones it makes with its own account name (northname-<env>) and never touches another's.
# - Rebuilds the config cache, reloads PHP-FPM and restarts Horizon (the zone jobs run there), so both see the key.
# - Checks that the API answers with the key and that the catalog zone ns1/ns2 read their zones from is there.
set -euo pipefail

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
[ "$ROLE" = server ] || { echo "This script is for server, and this host is $ROLE" >&2; exit 1; }

ROOT=/srv/northname
SECRETS=/etc/northname/secrets
CATALOG=catalog.northname.invalid
API=http://127.0.0.1:8081/api/v1/servers/localhost

[ -s "$SECRETS/pdns-api" ] || { echo "ABORT: $SECRETS/pdns-api is missing: run 05-powerdns-primary.sh first" >&2; exit 1; }
key=$(tr -d '\n' < "$SECRETS/pdns-api")

sec "app settings"
for e in production staging; do
  envfile="$ROOT/$e/shared/.env"
  if [ ! -f "$envfile" ]; then
    echo "$e: no $envfile yet (run 04 first); skipped"
    continue
  fi

  changed=no
  # The key is compared through a file descriptor (printf is a builtin), so it never shows in a process list.
  if ! grep -qxF -f <(printf 'PDNS_API_KEY=%s\n' "$key") "$envfile"; then
    tmp=$(mktemp)
    grep -vE '^PDNS_API_KEY=' "$envfile" > "$tmp" || true
    printf 'PDNS_API_KEY=%s\n' "$key" >> "$tmp"
    cat "$tmp" > "$envfile"
    rm -f "$tmp"
    changed=yes
    echo "$e: PDNS_API_KEY written to .env"
  fi
  chown "deploy:nn-$e" "$envfile"
  chmod 640 "$envfile"

  if [ "$changed" = yes ] && [ -f "$ROOT/$e/current/artisan" ]; then
    ( cd "$ROOT/$e/current" && runuser -u "nn-$e" -- /usr/bin/php artisan config:cache >/dev/null )
    echo "$e: config cache rebuilt"
    if systemctl is-active --quiet "northname-horizon@$e"; then
      systemctl restart "northname-horizon@$e"
      echo "$e: Horizon restarted"
    fi
  fi
done
# The pools run with opcache.validate_timestamps=0, so PHP-FPM keeps the old cached config until reloaded.
systemctl reload php8.4-fpm
echo "php8.4-fpm reloaded"

sec "checks"
tmpdir=$(mktemp -d)
chmod 700 "$tmpdir"
trap 'rm -rf "$tmpdir"' EXIT
printf 'X-API-Key: %s\n' "$key" > "$tmpdir/header"
echo "PowerDNS API with the key (expect 200): $(curl -s -o /dev/null -w '%{http_code}' -H @"$tmpdir/header" "$API")"
catalog=$(curl -s -H @"$tmpdir/header" "$API/zones/$CATALOG." | grep -oE '"kind": *"[A-Za-z]+"' || true)
echo "catalog zone $CATALOG: ${catalog:-missing (run 05)}"
for e in production staging; do
  envfile="$ROOT/$e/shared/.env"
  [ -f "$envfile" ] && echo "$e: PDNS_API_KEY set: $(grep -cE '^PDNS_API_KEY=.+' "$envfile" || true)"
done

echo; echo "=== dns hosting done on $(hostname -f) ==="
