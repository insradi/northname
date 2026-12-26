#!/bin/bash
# P60: the WireGuard link between server and the service box, and on server the API the box calls through it.
# Idempotent: safe to re-run.
#
# A link of its own, so that the box and node never meet: node's is wg-northname (07-wireguard.sh).
# - server: 10.77.1.1/30 on wg-nn-box, listens on UDP 51821. The firewall (03-firewall-apply.sh) opens that port to the
#   box's IPv4 address only, and port 8090 only on wg-nn-box.
# - box:    10.77.1.2/30, dials server over IPv4 with a 25 s keepalive. Nothing on the box listens for server.
# - The API: nginx on server, port 8090, only /internal/box/v1/*, only from the box and from server itself: how the box
#   is and what it should do (sync), and mail to the shop itself (mail, P62). It goes to
#   the environment that owns the server (App\Support\ServerRole): production once its release runs the app, staging
#   until then. Calls and answers are signed with /etc/northname/secrets/box-api (never printed), which both
#   environments have in their .env as BOX_API_SECRET.
# - Private keys are made on each host and never leave it.
#
# The peer's PUBLIC key is piped in on stdin, as for 07; ./northname does it: a first run on each host makes its key
# pair, then /etc/wireguard/nn-box.pub of each goes to the other one. Later runs reuse the stored peer key.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
case "$ROLE" in server|box) me=$ROLE ;; *) echo "This script is for server and box, and this host is $ROLE" >&2; exit 1 ;; esac

IF=wg-nn-box
PORT=51821
API_PORT=8090
endpoint=$SERVER_V4
DIR=/etc/wireguard
KEY=$DIR/nn-box.key
PUB=$DIR/nn-box.pub
PEER=$DIR/nn-box-peer.pub
CONF=$DIR/$IF.conf
ROOT=/srv/northname
SECRETS=/etc/northname/secrets

#@include infra/scripts/parts/reload-nginx.sh

sec "key pair"
if ! command -v wg >/dev/null 2>&1; then
  apt-get update -q
  apt-get -q -y --no-install-recommends install wireguard-tools
fi
install -d -m 700 -o root -g root "$DIR"
if [ ! -s "$KEY" ]; then
  ( umask 077; wg genkey > "$KEY" )
  echo "generated a new private key (not printed)"
fi
chmod 600 "$KEY"
wg pubkey < "$KEY" > "$PUB"
chmod 644 "$PUB"
echo "$me public key: $(cat "$PUB")"

if [ "$me" = server ]; then
  sec "the box's API"
  f="$SECRETS/box-api"
  if [ ! -s "$f" ]; then ( umask 077; openssl rand -hex 32 > "$f" ); echo "made $f (not printed)"; fi
  chown root:root "$f"; chmod 600 "$f"
  secret=$(tr -d '\n' < "$f")
  for e in production staging; do
    envfile="$ROOT/$e/shared/.env"
    if ! grep -qxF "BOX_API_SECRET=$secret" "$envfile"; then
      tmp=$(mktemp)
      grep -vE '^BOX_API_SECRET=' "$envfile" > "$tmp" || true
      printf 'BOX_API_SECRET=%s\n' "$secret" >> "$tmp"
      cat "$tmp" > "$envfile"; rm -f "$tmp"
      chown "deploy:nn-$e" "$envfile"; chmod 640 "$envfile"
      echo "$e: BOX_API_SECRET written to .env"
    fi
    # The cached configuration has neither the secret nor the box's address until it is made again.
    cached="$ROOT/$e/current/bootstrap/cache/config.php"
    if [ -f "$cached" ] && { [ "$envfile" -nt "$cached" ] || [ /etc/northname/hosts.conf -nt "$cached" ]; }; then
      ( cd "$ROOT/$e/current" && runuser -u "nn-$e" -- /usr/bin/php artisan config:cache >/dev/null )
      if systemctl is-active --quiet "northname-horizon@$e"; then systemctl restart "northname-horizon@$e"; fi
      echo "$e: configuration rebuilt"
    fi
  done
  unset secret
  systemctl reload php8.4-fpm

  conf=/etc/nginx/sites-available/northname-box-api.conf
  tmp=$(mktemp)
  cat > "$tmp" <<EOF
# Managed by infra/scripts/16-service-box-link.sh
server {
    listen $API_PORT;
    server_name _;
    # Two calls a minute say nothing worth keeping.
    access_log off;
    allow 10.77.1.2;
    allow 127.0.0.1;
    deny all;
    # Mail to the shop comes this way, at most 5 MB of it (web/service-box/mail.php), written in base64.
    client_max_body_size 8m;

    # The environment that owns the server (App\Support\ServerRole).
    set \$nn_env staging;
    if (-f $ROOT/production/current/artisan) { set \$nn_env production; }
    root $ROOT/\$nn_env/current/public;

    location ^~ /internal/box/v1/ {
        fastcgi_pass unix:/run/php/northname-\$nn_env.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$realpath_root/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param DOCUMENT_ROOT \$realpath_root;
        fastcgi_param NORTHNAME_BOX_API 1;
        fastcgi_read_timeout 30s;
        fastcgi_hide_header X-Powered-By;
    }

    location / {
        return 404;
    }
}
EOF
  if ! cmp -s "$tmp" "$conf" 2>/dev/null; then install -m 644 -o root -g root "$tmp" "$conf"; echo "updated $conf"; fi
  rm -f "$tmp"
  ln -sfn "$conf" /etc/nginx/sites-enabled/northname-box-api.conf
  nginx -t 2>&1 | tail -n 1
  reload_nginx
  for _ in $(seq 1 20); do if grep -q nginx <<< "$(ss -ltnpH "( sport = :$API_PORT )")"; then break; fi; sleep 0.5; done
  code() { curl -s -o /dev/null -w '%{http_code}' "$@" || true; }
  echo "API, unsigned (expect 401; 404 until the app knows it): $(code -X POST -H 'Accept: application/json' "http://127.0.0.1:$API_PORT/internal/box/v1/sync")"
  echo "API, other path (expect 404):                          $(code "http://127.0.0.1:$API_PORT/")"
  echo "public site, API path (expect 404):                    $(code -k -X POST -H "Host: staging.$SHOP_DOMAIN" -H 'Accept: application/json' https://127.0.0.1/internal/box/v1/sync)"
fi

sec "peer public key"
piped=""
if [ ! -t 0 ]; then
  IFS= read -r -t 10 piped || true
  # Keep only base64 characters: drops CR/LF and the UTF-8 BOM that Windows PowerShell may add when piping.
  piped=$(printf '%s' "$piped" | LC_ALL=C tr -cd 'A-Za-z0-9+/=')
fi
if [ -n "$piped" ]; then
  if [ "${#piped}" -ne 44 ] || [ "$(printf '%s' "$piped" | base64 -d 2>/dev/null | wc -c)" -ne 32 ]; then
    echo "ABORT: the piped peer key is not a WireGuard public key (got ${#piped} characters)" >&2; exit 1
  fi
  if [ "$piped" = "$(cat "$PUB")" ]; then echo "ABORT: that is this host's own public key; pipe in the OTHER host's" >&2; exit 1; fi
  printf '%s\n' "$piped" > "$PEER"; chmod 644 "$PEER"
  echo "stored peer public key: $piped"
fi
if [ ! -s "$PEER" ]; then echo "No peer public key yet. Run again with the other host's public key piped in (see the header)."; exit 0; fi
peer=$(tr -d '\n' < "$PEER")

sec "link"
candidate=$(mktemp)
if [ "$me" = server ]; then
  cat > "$candidate" <<EOF
# Managed by infra/scripts/16-service-box-link.sh (server)
[Interface]
Address = 10.77.1.1/30
ListenPort = $PORT
PostUp = wg set %i private-key $KEY

[Peer]
# service box
PublicKey = $peer
AllowedIPs = 10.77.1.2/32
EOF
else
  cat > "$candidate" <<EOF
# Managed by infra/scripts/16-service-box-link.sh (box)
[Interface]
Address = 10.77.1.2/30
PostUp = wg set %i private-key $KEY

[Peer]
# server
PublicKey = $peer
AllowedIPs = 10.77.1.1/32
Endpoint = $endpoint:$PORT
PersistentKeepalive = 25
EOF
fi
changed=no
if ! cmp -s "$candidate" "$CONF" 2>/dev/null; then install -m 600 -o root -g root "$candidate" "$CONF"; changed=yes; echo "wrote $CONF"; else echo "$CONF unchanged"; fi
rm -f "$candidate"

systemctl enable "wg-quick@$IF" >/dev/null 2>&1
if ! systemctl is-active --quiet "wg-quick@$IF"; then systemctl start "wg-quick@$IF"; elif [ "$changed" = yes ]; then systemctl restart "wg-quick@$IF"; fi
echo "wg-quick@$IF: $(systemctl is-enabled "wg-quick@$IF"), $(systemctl is-active "wg-quick@$IF")"
if [ "$me" = server ] && ! grep -q "udp dport $PORT" <<< "$(nft list ruleset 2>/dev/null)"; then
  echo "WARNING: the firewall doesn't let the box in yet; apply and confirm 03-firewall-apply.sh on server" >&2
fi
wg show "$IF"
if [ "$me" = box ]; then
  if ping -c 3 -W 2 10.77.1.1 >/dev/null 2>&1; then echo "box -> server over the link: OK"; else echo "box -> server over the link: NO REPLY (yet)"; fi
fi

echo; echo "=== service box link on $me done ==="
