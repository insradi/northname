#!/bin/bash
# P00: application stack on server. Idempotent: safe to re-run.
#
# Installs nginx, PHP 8.4-FPM (one pool per environment), Composer, git, Node.js, MariaDB 11.8,
# Redis, certbot. Creates the deploy user (root's key), app users nn-production / nn-staging,
# /srv/northname layout with placeholder releases, bootstrap .env files, Horizon + scheduler units,
# staging basic auth and limited sudo for the deploy pipeline.
#
# Layout:
#   /srv/northname/source                      git history of pushed code (P01)
#   /srv/northname/<env>/releases/<id>          one directory per release
#   /srv/northname/<env>/current -> releases/<id>
#   /srv/northname/<env>/shared/{.env,storage}  kept across releases
#
# Generated secrets live in /etc/northname/secrets and are never printed.
# TLS: not requested here: 11 does, once DNS points at server.
# A vhost switches to HTTPS automatically on re-run once /etc/letsencrypt/live/<name>/ exists.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
[ "$ROLE" = server ] || { echo "This script is for server, and this host is $ROLE" >&2; exit 1; }

PHP=8.4
ROOT=/srv/northname
SECRETS=/etc/northname/secrets
ENVS="production staging"

# put <path> <mode> <owner:group>: write stdin to path only if it differs. Sets PUT_CHANGED=1/0.
PUT_CHANGED=0
put() {
  local path=$1 mode=$2 owner=$3 tmp
  tmp=$(mktemp)
  cat > "$tmp"
  if [ -f "$path" ] && cmp -s "$tmp" "$path"; then
    PUT_CHANGED=0
    rm -f "$tmp"
  else
    install -m "$mode" -o "${owner%%:*}" -g "${owner##*:}" "$tmp" "$path"
    rm -f "$tmp"
    PUT_CHANGED=1
    echo "updated $path"
  fi
  chmod "$mode" "$path"
  chown "$owner" "$path"
}

# secret <name> [group]: create a random secret once; prints its path. Readable by root (and group if given).
secret() {
  local f="$SECRETS/$1"
  if [ ! -s "$f" ]; then
    ( umask 077; openssl rand -hex 24 > "$f" )
  fi
  if [ -n "${2:-}" ]; then chown "root:$2" "$f"; chmod 640 "$f"; else chown root:root "$f"; chmod 600 "$f"; fi
  printf '%s' "$f"
}

sec "standby"
# A new server starts in standby: Horizon, the scheduler and the backups wait until 24-go-live.sh. A copy being built
# from a backup must never renew a domain or send an email while the old server still runs.
if [ ! -e "$ROOT" ]; then
  echo "new server, set up $(date -u '+%Y-%m-%d %H:%M UTC')" > /etc/northname/standby
fi
if [ -e /etc/northname/standby ]; then echo "in standby: $(cat /etc/northname/standby)"; else echo "live"; fi

sec "packages"
# Only what is missing: this also runs during a switch between servers, which must not depend on Debian's mirrors.
need=()
for p in nginx "php$PHP-fpm" "php$PHP-cli" "php$PHP-mysql" "php$PHP-redis" "php$PHP-mbstring" "php$PHP-xml" \
  "php$PHP-curl" "php$PHP-zip" "php$PHP-intl" "php$PHP-bcmath" "php$PHP-gd" "php$PHP-opcache" \
  "php$PHP-gmp" "php$PHP-sqlite3" "php$PHP-readline" composer git unzip nodejs npm \
  mariadb-server mariadb-client redis-server certbot sudo openssl ca-certificates curl; do
  [ "$(dpkg-query -W -f='${db:Status-Status}' "$p" 2>/dev/null)" = installed ] || need+=("$p")
done
if [ ${#need[@]} -gt 0 ]; then
  apt-get update -q
  apt-get -q -y --no-install-recommends install "${need[@]}"
else
  echo "all there"
fi

sec "users"
id deploy >/dev/null 2>&1 || useradd --create-home --shell /bin/bash deploy
for e in $ENVS; do
  id "nn-$e" >/dev/null 2>&1 || useradd --system --user-group --home-dir "$ROOT/$e" --no-create-home --shell /usr/sbin/nologin "nn-$e"
done
install -d -m 700 -o deploy -g deploy /home/deploy/.ssh
if [ -s /root/.ssh/authorized_keys ]; then
  put /home/deploy/.ssh/authorized_keys 600 deploy:deploy < /root/.ssh/authorized_keys
  echo "deploy: key-only login with the same key as root"
else
  echo "deploy: nobody can log in as deploy, because root has no key either"
fi

sec "directories and secrets"
install -d -m 755 -o root -g root /etc/northname
install -d -m 750 -o root -g deploy "$SECRETS"
install -d -m 755 -o root -g root "$ROOT"
install -d -m 755 -o deploy -g deploy "$ROOT/source"
install -d -m 755 -o root -g root /var/www/letsencrypt
for e in $ENVS; do
  install -d -m 755 -o deploy -g deploy "$ROOT/$e" "$ROOT/$e/releases" "$ROOT/$e/shared"
  for d in storage storage/app storage/app/public storage/framework storage/framework/cache \
           storage/framework/sessions storage/framework/views storage/logs; do
    install -d -m 2775 -o deploy -g "nn-$e" "$ROOT/$e/shared/$d"
  done
  secret "mariadb-$e" >/dev/null
done
secret mariadb-ci deploy >/dev/null
secret redis >/dev/null
secret staging-basic-auth >/dev/null
ls -l "$SECRETS" | awk 'NR>1 {print $1, $3, $4, $NF}'

sec "mariadb"
# 2 GB of cache on the usual 8 GB server, a quarter of the memory on a smaller one.
mem_mb=$(free -m | awk '/^Mem:/ {print $2}')
if [ "$mem_mb" -ge 7000 ]; then buffer=2G; else buffer=$((mem_mb / 4 / 128 * 128))M; fi
put /etc/mysql/mariadb.conf.d/60-northname.cnf 644 root:root <<EOF
# Managed by infra/scripts/04-app-stack.sh
[mysqld]
bind-address            = 127.0.0.1
skip-name-resolve
character-set-server    = utf8mb4
collation-server        = utf8mb4_unicode_ci
innodb_buffer_pool_size = $buffer
max_connections         = 200
EOF
mariadb_changed=$PUT_CHANGED
systemctl enable --now mariadb >/dev/null
if [ "$mariadb_changed" = 1 ]; then systemctl restart mariadb; fi

mariadb <<SQL
DROP USER IF EXISTS ''@'localhost';
DROP USER IF EXISTS ''@'server.$SHOP_DOMAIN';
DROP DATABASE IF EXISTS test;
SQL

# db_user <database> <user> <password file>. Password goes through stdin, never through arguments.
db_user() {
  local pw
  pw=$(cat "$3")
  mariadb <<SQL
CREATE DATABASE IF NOT EXISTS \`$1\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$2'@'localhost' IDENTIFIED BY '$pw';
ALTER USER '$2'@'localhost' IDENTIFIED BY '$pw';
GRANT ALL PRIVILEGES ON \`$1\`.* TO '$2'@'localhost';
SQL
}
db_user northname_production northname_production "$SECRETS/mariadb-production"
db_user northname_staging    northname_staging    "$SECRETS/mariadb-staging"
# CI runs its parts at the same time, so each has a database of its own (10-ci-pipeline.sh).
for db in northname_test northname_test_2 northname_test_pages; do db_user "$db" northname_ci "$SECRETS/mariadb-ci"; done
mariadb -N -e "SELECT CONCAT(User,'@',Host) FROM mysql.user WHERE User LIKE 'northname%' ORDER BY User"

sec "redis"
redis_pw=$(cat "$SECRETS/redis")
put /etc/redis/northname.conf 640 redis:redis <<EOF
# Managed by infra/scripts/04-app-stack.sh
bind 127.0.0.1 -::1
protected-mode yes
requirepass $redis_pw
maxmemory 768mb
maxmemory-policy noeviction
EOF
redis_changed=$PUT_CHANGED
if ! grep -qxF 'include /etc/redis/northname.conf' /etc/redis/redis.conf; then
  printf '\n# Northname overrides (last value wins)\ninclude /etc/redis/northname.conf\n' >> /etc/redis/redis.conf
  redis_changed=1
fi
systemctl enable --now redis-server >/dev/null
if [ "$redis_changed" = 1 ]; then systemctl restart redis-server; fi

sec "php-fpm"
put "/etc/php/$PHP/fpm/conf.d/90-northname.ini" 644 root:root <<'EOF'
; Managed by infra/scripts/04-app-stack.sh
expose_php = Off
date.timezone = UTC
opcache.enable = 1
opcache.memory_consumption = 192
opcache.interned_strings_buffer = 16
opcache.max_accelerated_files = 20000
realpath_cache_size = 4096K
realpath_cache_ttl = 600
EOF
fpm_changed=$PUT_CHANGED
if [ -f "/etc/php/$PHP/fpm/pool.d/www.conf" ]; then
  mv "/etc/php/$PHP/fpm/pool.d/www.conf" "/etc/php/$PHP/fpm/pool.d/www.conf.disabled"
  fpm_changed=1
fi
for e in $ENVS; do
  if [ "$e" = production ]; then max=20; start=2; spare=4; else max=5; start=1; spare=2; fi
  put "/etc/php/$PHP/fpm/pool.d/northname-$e.conf" 644 root:root <<EOF
; Managed by infra/scripts/04-app-stack.sh
[northname-$e]
user = nn-$e
group = nn-$e
listen = /run/php/northname-$e.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = dynamic
pm.max_children = $max
pm.start_servers = $start
pm.min_spare_servers = 1
pm.max_spare_servers = $spare
pm.max_requests = 500
security.limit_extensions = .php
php_admin_value[memory_limit] = 256M
php_admin_value[upload_max_filesize] = 10M
php_admin_value[post_max_size] = 12M
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_value[opcache.validate_timestamps] = 0
EOF
  if [ "$PUT_CHANGED" = 1 ]; then fpm_changed=1; fi
done
"php-fpm$PHP" -t 2>&1 | tail -n 1
systemctl enable --now "php$PHP-fpm" >/dev/null
if [ "$fpm_changed" = 1 ]; then systemctl restart "php$PHP-fpm"; fi

sec "bootstrap .env and placeholder releases"
env_changed=no
for e in $ENVS; do
  envfile="$ROOT/$e/shared/.env"
  if [ "$e" = production ]; then url=https://$SHOP_DOMAIN; else url=https://staging.$SHOP_DOMAIN; fi
  # No name under .test exists anywhere: a shop without a domain yet is reached at its address, without a certificate. Then
  # browsers must not be told to keep its cookies for HTTPS. Production has no such exception: it waits for a domain.
  secure=true
  case "$e:$SHOP_DOMAIN" in staging:*.test) url=http://$SERVER_V4; secure=false ;; esac
  if [ ! -f "$envfile" ]; then
    if [ "$e" = production ]; then rdb=0; rcache=1; else rdb=2; rcache=3; fi
    dbpw=$(cat "$SECRETS/mariadb-$e")
    appkey="base64:$(openssl rand -base64 32)"
    ( umask 077; cat > "$envfile" <<EOF
# Bootstrap values only, created by infra/scripts/04-app-stack.sh.
# Integration credentials belong in Admin -> Settings, not here.
APP_NAME=Northname
APP_ENV=$e
APP_KEY=$appkey
APP_DEBUG=false
APP_URL=$url

LOG_CHANNEL=daily
LOG_DAILY_DAYS=30
LOG_LEVEL=info

DB_CONNECTION=mariadb
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=northname_$e
DB_USERNAME=northname_$e
DB_PASSWORD=$dbpw

REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=$redis_pw
REDIS_DB=$rdb
REDIS_CACHE_DB=$rcache
REDIS_PREFIX=northname_${e}_
HORIZON_PREFIX=northname_${e}_horizon:

CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=redis
EOF
    )
    echo "created $envfile"
  fi
  # Session hardening (P11): added to existing .env files too, only if the key is missing.
  for kv in SESSION_ENCRYPT=true SESSION_SAME_SITE=lax; do
    if ! grep -qE "^${kv%%=*}=" "$envfile"; then
      printf '%s\n' "$kv" >> "$envfile"
      echo "$e: added $kv to .env"
    fi
  done
  # These two follow the shop's domain, which can change: a shop that is tried out gets one later.
  for kv in "APP_URL=$url" "SESSION_SECURE_COOKIE=$secure"; do
    if grep -qxF "$kv" "$envfile"; then continue; fi
    tmp=$(mktemp)
    grep -vE "^${kv%%=*}=" "$envfile" > "$tmp" || true
    printf '%s\n' "$kv" >> "$tmp"
    cat "$tmp" > "$envfile"
    rm -f "$tmp"
    env_changed=yes
    echo "$e: $kv"
  done
  chown "deploy:nn-$e" "$envfile"
  chmod 640 "$envfile"
  if [ "$env_changed" = yes ] && [ -f "$ROOT/$e/current/artisan" ]; then
    ( cd "$ROOT/$e/current" && runuser -u "nn-$e" -- /usr/bin/php artisan config:cache >/dev/null )
    if systemctl is-active --quiet "northname-horizon@$e"; then systemctl restart "northname-horizon@$e"; fi
    systemctl reload "php$PHP-fpm"
    echo "$e: configuration rebuilt"
  fi

  placeholder="$ROOT/$e/releases/00000000-placeholder"
  if [ ! -e "$ROOT/$e/current" ]; then
    install -d -m 755 -o deploy -g deploy "$placeholder" "$placeholder/public"
    # What visitors see until the first release.
    printf '<?php\nheader("Content-Type: text/plain; charset=utf-8");\necho "%s\\n\\nThis site is not open yet.\\n";\n' "$SHOP_NAME" \
      | put "$placeholder/public/index.php" 644 deploy:deploy
    ln -sfn "$placeholder" "$ROOT/$e/current"
    chown -h deploy:deploy "$ROOT/$e/current"
    echo "$e: current -> placeholder"
  fi
done

sec "nginx"
htpasswd=/etc/nginx/northname-staging.htpasswd
auth_user=${STAGING_USER:-staging}
auth_pw=$(cat "$SECRETS/staging-basic-auth")
current_hash=$(cut -d: -f2- "$htpasswd" 2>/dev/null || true)
current_salt=$(printf '%s' "$current_hash" | cut -d'$' -f3)
if [ -z "$current_hash" ] || [ "$(cut -d: -f1 "$htpasswd")" != "$auth_user" ] || [ "$(printf '%s' "$auth_pw" | openssl passwd -apr1 -salt "$current_salt" -stdin)" != "$current_hash" ]; then
  ( umask 027; printf '%s:%s\n' "$auth_user" "$(printf '%s' "$auth_pw" | openssl passwd -apr1 -stdin)" > "$htpasswd" )
  echo "updated $htpasswd"
fi
chown root:www-data "$htpasswd"
chmod 640 "$htpasswd"

# Debian's nginx.conf already has a server_tokens line (duplicates are fatal), so set it there instead of adding one.
if ! grep -qE '^\s*server_tokens off;' /etc/nginx/nginx.conf; then
  sed -i -E 's/^(\s*)#?\s*server_tokens\s+\S+;/\1server_tokens off;/' /etc/nginx/nginx.conf
  grep -qE '^\s*server_tokens off;' /etc/nginx/nginx.conf || sed -i -E 's/^(\s*http\s*\{)/\1\n\tserver_tokens off;/' /etc/nginx/nginx.conf
  echo "set server_tokens off in /etc/nginx/nginx.conf"
fi
rm -f /etc/nginx/conf.d/northname-common.conf
put /etc/nginx/conf.d/northname-http.conf 644 root:root <<'EOF'
# Managed by infra/scripts/04-app-stack.sh
# Debian compresses web pages only. Scripts, styles and the sitemap shrink to a third as well.
gzip_types text/css text/javascript application/javascript application/json application/xml application/manifest+json image/svg+xml;
gzip_vary on;
# What follows the "?" in an address can be a name somebody looks up, an email address, or the signature of a link that acts for
# a person. None of that belongs in a log, so ours has the pages only (P70). The privacy policy says so.
map $request_uri $northname_page { "~^(?<page>[^?]*)" $page; }
map $http_referer $northname_from { "~^(?<from>[^?]*)" $from; }
log_format northname '$remote_addr - $remote_user [$time_local] "$request_method $northname_page $server_protocol" $status $body_bytes_sent "$northname_from" "$http_user_agent"';
# One visitor (P51): an IPv4 address, or the /64 network that one subscriber has of IPv6. Fifteen pages a second, with room for a
# burst, is more than anybody reads, and keeps one of them from taking the whole server. The server itself isn't counted.
map $remote_addr $northname_visitor {
    default $remote_addr;
    "127.0.0.1" "";
    "::1" "";
    "~^(?<visitor_net>[0-9a-f]+:[0-9a-f]+:[0-9a-f]+:[0-9a-f]+):" $visitor_net;
    "~^(?<visitor_start>[0-9a-f:]+?)::" $visitor_start;
}
limit_req_zone $northname_visitor zone=northname_pages:10m rate=15r/s;
limit_conn_zone $northname_visitor zone=northname_open:10m;
limit_req_status 429;
limit_conn_status 429;
# The error log writes whole addresses, "?" and all. Whoever was too fast is in the other log anyway.
limit_req_log_level info;
limit_conn_log_level info;
# Whoever asks for a name that isn't ours gets no answer (P51). nginx would give them the first site it knows, and the app would
# be asked for under a name somebody made up.
server {
    listen 443 ssl default_server;
    listen [::]:443 ssl default_server;
    ssl_reject_handshake on;
    return 444;
}
EOF
put /etc/nginx/snippets/northname-laravel.conf 644 root:root <<'EOF'
# Managed by infra/scripts/04-app-stack.sh
index index.php;
charset utf-8;
client_max_body_size 12m;
add_header X-Content-Type-Options "nosniff" always;
add_header X-Frame-Options "DENY" always;
add_header Referrer-Policy "strict-origin-when-cross-origin" always;
location / { try_files $uri $uri/ /index.php?$query_string; }
location = /favicon.ico { access_log off; log_not_found off; }
# The web manifest (P46) needs its own type, or browsers ignore it.
location = /site.webmanifest { default_type application/manifest+json; access_log off; }
# The app writes it, because it names the sitemap's address (P70).
location = /robots.txt  { try_files $uri /index.php?$query_string; }
location ~ /\.(?!well-known).* { deny all; }
EOF

acme_block() {
  cat <<'EOF'
    location ^~ /.well-known/acme-challenge/ {
        auth_basic off;
        allow all;
        root /var/www/letsencrypt;
        default_type text/plain;
    }
EOF
}
# app_block <env> <basic auth yes|no>
app_block() {
  sed -e "s#@ENV@#$1#g" <<'EOF'
    root /srv/northname/@ENV@/current/public;
    include snippets/northname-laravel.conf;
    location ~ ^/index\.php(/|$) {
        limit_req zone=northname_pages burst=60 nodelay;
        limit_conn northname_open 40;
        fastcgi_pass unix:/run/php/northname-@ENV@.sock;
        fastcgi_split_path_info ^(.+\.php)(/.*)$;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ \.php$ { return 404; }
    # Payment gateway webhooks (P32): PayPal and the others can't pass staging's basic auth. Straight to Laravel,
    # which checks every delivery's signature with the gateway.
    location ^~ /payments/webhooks/ {
        satisfy any;
        allow all;
        auth_basic off;
        client_max_body_size 1m;
        fastcgi_pass unix:/run/php/northname-@ENV@.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        fastcgi_hide_header X-Powered-By;
    }
    # Domain Connect's public API (P63): services read a domain's settings from their own servers, which can't pass
    # staging's basic auth either. Public data only; Laravel answers GET and nothing else.
    location ^~ /domainconnect/ {
        satisfy any;
        allow all;
        auth_basic off;
        client_max_body_size 16k;
        fastcgi_pass unix:/run/php/northname-@ENV@.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        fastcgi_hide_header X-Powered-By;
    }
    # The customer API (P74): a program's token travels in the very header that basic auth uses, so it can't have both.
    # Laravel asks for the token. An order asks the registries about each of its names, which can take a minute.
    location ^~ /api/ {
        satisfy any;
        allow all;
        auth_basic off;
        client_max_body_size 1m;
        limit_req zone=northname_pages burst=60 nodelay;
        limit_conn northname_open 40;
        fastcgi_read_timeout 120s;
        fastcgi_pass unix:/run/php/northname-@ENV@.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        fastcgi_hide_header X-Powered-By;
    }
    # Email feedback (P44): Amazon SNS delivers SES's bounce, complaint and delivery notifications here and can't pass
    # staging's basic auth. Laravel acts only on messages that carry SNS's signature for the configured topic.
    location ^~ /mail/webhooks/ {
        satisfy any;
        allow all;
        auth_basic off;
        client_max_body_size 256k;
        fastcgi_pass unix:/run/php/northname-@ENV@.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        fastcgi_hide_header X-Powered-By;
    }
    # Monitoring's pulse (P56), for a machine that looks at the shop from outside. It says "OK" or "Not OK", and why only to
    # those the app has given an address of their own.
    location = /up/monitoring {
        satisfy any;
        allow all;
        auth_basic off;
        fastcgi_pass unix:/run/php/northname-@ENV@.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        fastcgi_hide_header X-Powered-By;
    }
    # Brand images (P44): every email shows the logo from here, and a mail client can't pass staging's basic auth.
    # Public files, as in production; no add_header here, so the server's security headers still apply.
    location ^~ /brand/ {
        satisfy any;
        allow all;
        auth_basic off;
        access_log off;
        try_files $uri =404;
    }
EOF
  if [ "$2" = yes ]; then
    # Requests from the server itself (deploy health checks) skip basic auth; everyone else must log in.
    printf '    satisfy any;\n    allow 127.0.0.1;\n    allow ::1;\n    deny all;\n    auth_basic "%s staging";\n    auth_basic_user_file %s;\n' "$SHOP_NAME" "$htpasswd"
  fi
}
# In standby (a new server before 24-go-live.sh, or one closed by 23-standby.sh) visitors get the maintenance page. The
# server itself still gets through: the deploy's health check comes from 127.0.0.1.
closed_block() {
  cat <<'EOF'
    set $nn_closed "";
    if (-f /etc/northname/standby) { set $nn_closed 1; }
    if ($remote_addr = 127.0.0.1) { set $nn_closed ""; }
    if ($remote_addr = "::1") { set $nn_closed ""; }
    if ($nn_closed) { return 503; }
    error_page 503 @maintenance;
    location @maintenance {
        satisfy any;
        allow all;
        auth_basic off;
        root /srv/northname/maintenance;
        default_type text/html;
        add_header Retry-After 300 always;
        add_header Cache-Control "no-store" always;
        try_files /index.html =503;
    }
EOF
}
# vhost_conf <env> <basic auth yes|no> <default_server yes|no> <server names...>
vhost_conf() {
  local e=$1 auth=$2 def=$3 d=""
  shift 3
  local names="$*" main=$1 others="${*:2}" cert="/etc/letsencrypt/live/$1"
  if [ "$def" = yes ]; then d=" default_server"; fi
  echo "# Managed by infra/scripts/04-app-stack.sh"
  printf 'server {\n    listen 80%s;\n    listen [::]:80%s;\n    server_name %s;\n    access_log /var/log/nginx/access.log northname;\n' "$d" "$d" "$names"
  acme_block
  if [ -s "$cert/fullchain.pem" ]; then
    printf '    location / { return 301 https://%s$request_uri; }\n}\n' "$main"
    # One address for each site, the one its links carry: its other names lead there (P51). An address in digits has no certificate.
    case "$others" in *[a-z]*)
      printf 'server {\n    listen 443 ssl;\n    listen [::]:443 ssl;\n    http2 on;\n    server_name %s;\n    access_log /var/log/nginx/access.log northname;\n' "$others"
      printf '    ssl_certificate %s/fullchain.pem;\n    ssl_certificate_key %s/privkey.pem;\n' "$cert" "$cert"
      printf '    add_header Strict-Transport-Security "max-age=31536000" always;\n    return 301 https://%s$request_uri;\n}\n' "$main" ;;
    esac
    printf 'server {\n    listen 443 ssl;\n    listen [::]:443 ssl;\n    http2 on;\n    server_name %s;\n    access_log /var/log/nginx/access.log northname;\n' "$main"
    printf '    ssl_certificate %s/fullchain.pem;\n    ssl_certificate_key %s/privkey.pem;\n' "$cert" "$cert"
    printf '    add_header Strict-Transport-Security "max-age=31536000" always;\n'
  fi
  closed_block
  app_block "$e" "$auth"
  printf '}\n'
}

install -d -m 755 -o root -g root "$ROOT/maintenance"
shop_html=$(sed 's/&/\&amp;/g' <<< "$SHOP_NAME")
put "$ROOT/maintenance/index.html" 644 root:root <<EOF
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>$shop_html: back shortly</title>
<style>
:root { color-scheme: light dark; }
body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 1.05rem/1.6 system-ui, sans-serif; }
main { max-width: 34rem; padding: 2rem; }
h1 { font-size: 1.5rem; margin: 0 0 1rem; }
</style>
</head>
<body>
<main>
<h1>$shop_html</h1>
<p>We are moving to another server and will be back shortly. Your domains, websites and email work as usual.</p>
<p lang="fi">Vaihdamme palvelinta ja palaamme pian. Verkkotunnuksesi, sivustosi ja sähköpostisi toimivat normaalisti.</p>
<p lang="sv">Vi byter server och är snart tillbaka. Dina domäner, webbplatser och din e-post fungerar som vanligt.</p>
</main>
</body>
</html>
EOF

nginx_changed=0
# Process substitution (not a pipe) so put runs in this shell and PUT_CHANGED is visible here.
put /etc/nginx/sites-available/northname-staging.conf 644 root:root < <(vhost_conf staging yes yes "staging.$SHOP_DOMAIN" "$MY_V4")
if [ "$PUT_CHANGED" = 1 ]; then nginx_changed=1; fi
put /etc/nginx/sites-available/northname-production.conf 644 root:root < <(vhost_conf production no no "$SHOP_DOMAIN" "www.$SHOP_DOMAIN")
if [ "$PUT_CHANGED" = 1 ]; then nginx_changed=1; fi
for e in $ENVS; do
  if [ ! -L "/etc/nginx/sites-enabled/northname-$e.conf" ]; then
    ln -sfn "/etc/nginx/sites-available/northname-$e.conf" "/etc/nginx/sites-enabled/northname-$e.conf"
    nginx_changed=1
  fi
done
if [ -L /etc/nginx/sites-enabled/default ]; then rm -f /etc/nginx/sites-enabled/default; nginx_changed=1; fi
nginx -t 2>&1 | tail -n 1
systemctl enable --now nginx >/dev/null
# Always reload after a passing test: a previous run may have written files and failed before reloading,
# in which case nothing looks "changed" now. A reload is graceful.
if [ "$nginx_changed" = 1 ]; then echo "nginx config changed"; fi
#@include infra/scripts/parts/reload-nginx.sh
reload_nginx

sec "systemd units (Horizon, scheduler)"
units_changed=0
put /etc/systemd/system/northname-horizon@.service 644 root:root <<'EOF'
# Managed by infra/scripts/04-app-stack.sh
[Unit]
Description=Northname Horizon (%i)
After=network.target mariadb.service redis-server.service
ConditionPathExists=/srv/northname/%i/current/artisan
ConditionPathExists=!/etc/northname/standby

[Service]
User=nn-%i
Group=nn-%i
WorkingDirectory=/srv/northname/%i/current
ExecStart=/usr/bin/php artisan horizon
Restart=always
RestartSec=5
KillSignal=SIGTERM
TimeoutStopSec=120
NoNewPrivileges=yes
PrivateTmp=yes
ProtectSystem=full

[Install]
WantedBy=multi-user.target
EOF
if [ "$PUT_CHANGED" = 1 ]; then units_changed=1; fi
put /etc/systemd/system/northname-schedule@.service 644 root:root <<'EOF'
# Managed by infra/scripts/04-app-stack.sh
[Unit]
Description=Northname scheduler run (%i)
ConditionPathExists=/srv/northname/%i/current/artisan
ConditionPathExists=!/etc/northname/standby

[Service]
Type=oneshot
User=nn-%i
Group=nn-%i
WorkingDirectory=/srv/northname/%i/current
ExecStart=/usr/bin/php artisan schedule:run
NoNewPrivileges=yes
PrivateTmp=yes
ProtectSystem=full
EOF
if [ "$PUT_CHANGED" = 1 ]; then units_changed=1; fi
put /etc/systemd/system/northname-schedule@.timer 644 root:root <<'EOF'
# Managed by infra/scripts/04-app-stack.sh
[Unit]
Description=Northname scheduler every minute (%i)

[Timer]
OnCalendar=minutely
AccuracySec=1s

[Install]
WantedBy=timers.target
EOF
if [ "$PUT_CHANGED" = 1 ]; then units_changed=1; fi
if [ "$units_changed" = 1 ]; then systemctl daemon-reload; fi
for e in $ENVS; do
  systemctl enable "northname-horizon@$e.service" >/dev/null 2>&1
  systemctl enable --now "northname-schedule@$e.timer" >/dev/null 2>&1
done
echo "Horizon and scheduler enabled; they stay idle until a release with artisan is deployed"

sec "sudo for deploy"
sudo_tmp=$(mktemp)
cat > "$sudo_tmp" <<EOF
# Managed by infra/scripts/04-app-stack.sh: what the deploy pipeline may run with elevated rights.
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php$PHP-fpm, /usr/bin/systemctl reload nginx, /usr/bin/systemctl restart northname-horizon@staging.service, /usr/bin/systemctl restart northname-horizon@production.service
deploy ALL=(nn-staging) NOPASSWD: /usr/bin/php
deploy ALL=(nn-production) NOPASSWD: /usr/bin/php
EOF
visudo -cf "$sudo_tmp" >/dev/null
put /etc/sudoers.d/northname-deploy 440 root:root < "$sudo_tmp"
rm -f "$sudo_tmp"
visudo -c >/dev/null && echo "sudoers valid"

sec "verify"
nginx -v 2>&1
php -v | sed -n 1p
COMPOSER_ALLOW_SUPERUSER=1 composer --version 2>/dev/null | sed -n 1p
echo "node $(node -v), npm $(npm -v)"
mariadb --version
redis-server --version | awk '{print $1, $2, $3}'
echo "services: $(systemctl is-active nginx "php$PHP-fpm" mariadb redis-server | paste -sd' ' || true)"
echo "redis ping: $(REDISCLI_AUTH="$redis_pw" redis-cli ping)"
for e in $ENVS; do
  cnf=$(mktemp)
  printf '[client]\nuser=northname_%s\npassword=%s\n' "$e" "$(cat "$SECRETS/mariadb-$e")" > "$cnf"
  echo "db login northname_$e: $(mariadb --defaults-extra-file="$cnf" -N -e 'SELECT DATABASE()' "northname_$e" >/dev/null && echo ok)"
  rm -f "$cnf"
done
# at <ip> <url> [curl args]: request a URL by its name but connect to <ip>, following the HTTP -> HTTPS redirect
# (certificates are verified against the name).
at() {
  local ip=$1 url=$2 host
  shift 2
  host=$(printf '%s' "$url" | sed -E 's#^https?://([^/]+).*#\1#')
  curl -s -L --max-redirs 2 --max-time 15 --resolve "$host:80:$ip" --resolve "$host:443:$ip" "$@" "$url" || true
}
code() { at "$1" "$2" -o /dev/null -w '%{http_code}'; }
echo "staging from localhost, no auth (expect 200): $(code 127.0.0.1 "http://staging.$SHOP_DOMAIN/")"
# This host's own address: behind a provider's NAT the public one may not be reachable from inside.
local_v4=$(ip -4 route get 1.1.1.1 2>/dev/null | sed -nE 's/.* src ([0-9.]+).*/\1/p' | head -n1)
echo "staging by its own IP, no auth (expect 401): $(code "$local_v4" "http://staging.$SHOP_DOMAIN/")"
echo "bare IP on port 80 (401 without TLS, 301 with): $(curl -s -o /dev/null -w '%{http_code}' "http://$local_v4/" || true)"
# curl drops the password when a redirect goes from http to https, so this asks for the final address at once.
scheme=http; if [ -s "/etc/letsencrypt/live/staging.$SHOP_DOMAIN/fullchain.pem" ]; then scheme=https; fi
echo "staging with the password (expect 200):      $(printf 'user = "%s:%s"\n' "$auth_user" "$auth_pw" | at "$local_v4" "$scheme://staging.$SHOP_DOMAIN/" -K - -o /dev/null -w '%{http_code}')"
echo "production:                        $(at 127.0.0.1 "http://$SHOP_DOMAIN/")"
echo "dotfile blocked (expect 403):      $(code 127.0.0.1 "http://$SHOP_DOMAIN/.env")"
echo "production served over:            $(at 127.0.0.1 "http://$SHOP_DOMAIN/" -o /dev/null -w '%{url_effective}')"
systemctl list-timers 'northname-*' --no-pager --no-legend | awk '{print $NF}' | paste -sd' '
echo
echo "Staging basic auth: user '$auth_user', password in $SECRETS/staging-basic-auth (root only)."
echo "=== app stack done on $(hostname -f) ==="
