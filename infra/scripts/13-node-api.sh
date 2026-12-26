#!/bin/bash
# P24: internal API for the EPP worker on node (server only). Idempotent: safe to re-run.
#
# - Signing secret per environment in /etc/northname/secrets/node-api-<env> (never printed), written to that
#   environment's shared .env as NODE_API_SECRET (a bootstrap value). The worker on node gets the secret of the
#   environment it works for in P25, piped from server like the TSIG key.
# - nginx vhost northname-node-api: production on port 8080, staging on 8082. Only /internal/node/v1/* reaches
#   Laravel, and only with the FastCGI parameter NORTHNAME_NODE_API=1 that the app requires (the public sites never
#   set it). nginx allows 10.77.0.2 (node over WireGuard) and localhost.
# - The firewall (03-firewall-apply.sh) opens 8080/8082 only on wg-northname from 10.77.0.2.
set -euo pipefail

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
[ "$ROLE" = server ] || { echo "This script is for server, and this host is $ROLE" >&2; exit 1; }

ROOT=/srv/northname
SECRETS=/etc/northname/secrets
# 8081 is taken by the PowerDNS API (127.0.0.1:8081, 05-powerdns-primary.sh).
declare -A PORT=([production]=8080 [staging]=8082)

sec "signing secrets"
for e in production staging; do
  f="$SECRETS/node-api-$e"
  if [ ! -s "$f" ]; then
    ( umask 077; openssl rand -hex 32 > "$f" )
    echo "$e: generated $f (not printed)"
  fi
  chown root:root "$f"
  chmod 600 "$f"

  envfile="$ROOT/$e/shared/.env"
  secret=$(tr -d '\n' < "$f")
  changed=no
  if ! grep -qxF "NODE_API_SECRET=$secret" "$envfile"; then
    tmp=$(mktemp)
    grep -vE '^NODE_API_SECRET=' "$envfile" > "$tmp" || true
    printf 'NODE_API_SECRET=%s\n' "$secret" >> "$tmp"
    cat "$tmp" > "$envfile"
    rm -f "$tmp"
    changed=yes
    echo "$e: NODE_API_SECRET written to .env"
  fi
  chown "deploy:nn-$e" "$envfile"
  chmod 640 "$envfile"

  # A cached config wouldn't see the new value.
  if [ "$changed" = yes ] && [ -f "$ROOT/$e/current/artisan" ]; then
    ( cd "$ROOT/$e/current" && runuser -u "nn-$e" -- /usr/bin/php artisan config:cache >/dev/null )
    echo "$e: config cache rebuilt"
  fi
done
# The pools run with opcache.validate_timestamps=0, so PHP-FPM keeps serving the old cached config until reloaded.
# A reload is graceful; doing it on every run also covers a previous run that rebuilt the cache but didn't reload.
systemctl reload php8.4-fpm
echo "php8.4-fpm reloaded"

sec "nginx"
conf=/etc/nginx/sites-available/northname-node-api.conf
tmp=$(mktemp)
{
  echo "# Managed by infra/scripts/13-node-api.sh"
  for e in production staging; do
    cat <<EOF
server {
    listen ${PORT[$e]};
    server_name _;
    access_log /var/log/nginx/northname-node-api-$e.access.log;
    allow 10.77.0.2;
    allow 127.0.0.1;
    deny all;
    root $ROOT/$e/current/public;
    client_max_body_size 2m;

    location ^~ /internal/node/v1/ {
        fastcgi_pass unix:/run/php/northname-$e.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$realpath_root/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param DOCUMENT_ROOT \$realpath_root;
        fastcgi_param NORTHNAME_NODE_API 1;
        fastcgi_read_timeout 60s;
        fastcgi_hide_header X-Powered-By;
    }

    location / {
        return 404;
    }
}
EOF
  done
} > "$tmp"
if ! cmp -s "$tmp" "$conf" 2>/dev/null; then
  install -m 644 -o root -g root "$tmp" "$conf"
  echo "updated $conf"
fi
rm -f "$tmp"
ln -sfn "$conf" /etc/nginx/sites-enabled/northname-node-api.conf
nginx -t 2>&1 | tail -n 1
#@include infra/scripts/parts/reload-nginx.sh
reload_nginx

sec "checks"
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
listening() { grep -q nginx <<< "$(ss -ltnpH "( sport = :$1 )")"; }
for e in production staging; do
  # A reload returns before nginx has opened its new ports.
  for _ in $(seq 1 30); do if listening "${PORT[$e]}"; then break; fi; sleep 0.5; done
  if ! listening "${PORT[$e]}"; then
    echo "ABORT: nginx is not listening on ${PORT[$e]} ($e); see /var/log/nginx/error.log" >&2
    exit 1
  fi
done
echo "listening (nginx): ${PORT[production]} production, ${PORT[staging]} staging"
echo "staging API, unsigned (expect 401):    $(code -X POST -H 'Accept: application/json' "http://127.0.0.1:${PORT[staging]}/internal/node/v1/heartbeat")"
echo "staging API, other path (expect 404):  $(code "http://127.0.0.1:${PORT[staging]}/")"
echo "public site, API path (expect 404):    $(code -k -X POST -H "Host: staging.$SHOP_DOMAIN" -H 'Accept: application/json' https://127.0.0.1/internal/node/v1/heartbeat)"

echo; echo "=== node API done on $(hostname -f) ==="
