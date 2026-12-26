#!/bin/bash
# P60: the service box: web forwarding, parked pages and incoming mail, on a server of its own so that the app's server
# never hosts customers' traffic or takes mail. Idempotent: safe to re-run.
#
# - nginx answers for the names in the app's configuration, over HTTP until a name has its certificate and over HTTPS
#   after that: it sends visitors to another address (web forwarding) or shows a page of ours (parked, for sale,
#   suspended). Nothing is logged about visitors, as the privacy policy says.
# - Certificates: dehydrated, as the user nn-acme, for every name that leads here (ACME HTTP-01). Kept in
#   /var/lib/northname-box/certs, and renewed 30 days before they end.
# - Postfix takes mail for the domains and addresses in the configuration, and Rspamd looks at each message first (with
#   Redis): clear spam is refused while it is being delivered, so the sender hears of it. What is taken goes to mail.php
#   (web/service-box/mail.php) as the user nn-mail, once for every way it goes (P62): on to a customer's mailbox, only
#   through the mail server of the shop's settings, or to the app when it is for the shop itself. No mail is kept here:
#   Postfix holds a message only until it has gone on, for five days at most.
# - unbound looks names up, for this host only.
# - The agent (web/service-box/agent.php) fetches the configuration through the link to server (16-service-box-link.sh)
#   every half minute, checks it, switches to it, looks after the certificates and says how the box is.
# - Every five minutes the box looks at the shop from outside, as the user nn-watch (web/outside/watch.sh, P56): a server
#   that is gone tells nobody. It writes to the addresses that get the shop's monitoring alerts, through the same mail server.
# - Logs go to the journal, which keeps 30 days.
#
# The API secret (/etc/northname/secrets/box-api on server) is piped in and never printed; ./northname does it.
# Later runs reuse the stored one.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
[ "$ROLE" = box ] || { echo "This script is for box, and this host is $ROLE" >&2; exit 1; }

BOX=/var/lib/northname-box
CONF=/etc/northname/service-box
MX=mx1.$SHOP_DOMAIN

# put <path> <mode> <owner>: write stdin to path only if it differs; PUT_CHANGED says whether it did
PUT_CHANGED=0
put() {
  local tmp; tmp=$(mktemp)
  cat > "$tmp"
  if [ -f "$1" ] && cmp -s "$tmp" "$1"; then rm -f "$tmp"; PUT_CHANGED=0; else install -m "$2" -o "${3%%:*}" -g "${3##*:}" "$tmp" "$1"; rm -f "$tmp"; PUT_CHANGED=1; echo "updated $1"; fi
}

sec "API secret"
piped=""
if [ ! -t 0 ]; then IFS= read -r -t 10 piped || true; piped=$(printf '%s' "$piped" | LC_ALL=C tr -cd '0-9a-f'); fi
install -d -m 755 -o root -g root /etc/northname
install -d -m 755 -o root -g root "$CONF"   # its files each say who may read them
if [ -z "$piped" ] && [ -s "$CONF/agent.env" ]; then piped=$(sed -n 's/^API_SECRET=//p' "$CONF/agent.env"); echo "kept the stored one"; fi
[[ "$piped" =~ ^[0-9a-f]{64}$ ]] || { echo "Pipe in the API secret of server (/etc/northname/secrets/box-api), 64 hex characters" >&2; exit 1; }
for user in nn-mail nn-watch; do
  if ! id "$user" >/dev/null 2>&1; then useradd --system --home-dir /nonexistent --no-create-home --shell /usr/sbin/nologin "$user"; echo "created $user"; fi
done
# The same for both, each with its own reader: the agent is root, and mail.php must not be.
for reader in agent:600:root:root mail:640:root:nn-mail; do
  IFS=: read -r name mode owner group <<< "$reader"
  put "$CONF/$name.env" "$mode" "$owner:$group" <<EOF
# Managed by infra/scripts/15-service-box.sh. Holds the API secret.
API_URL=http://10.77.1.1:8090/internal/box/v1/
API_SECRET=$piped
EOF
done
unset piped

sec "packages"
need=()
for p in nginx postfix rspamd redis-server unbound dns-root-data dehydrated php8.4-cli bind9-dnsutils openssl ca-certificates libsasl2-modules curl; do
  [ "$(dpkg-query -W -f='${db:Status-Status}' "$p" 2>/dev/null)" = installed ] || need+=("$p")
done
if [ ${#need[@]} -gt 0 ]; then
  # Postfix must not start with somebody's idea of a mail server: this script writes its configuration.
  debconf-set-selections <<< "postfix postfix/main_mailer_type select No configuration"
  apt-get update -q
  apt-get -q -y --no-install-recommends install "${need[@]}"
else
  echo "all there"
fi

sec "folders and the user for certificates"
if ! id nn-acme >/dev/null 2>&1; then useradd --system --home-dir "$BOX/acme" --no-create-home --shell /usr/sbin/nologin nn-acme; echo "created nn-acme"; fi
install -d -m 755 -o root -g root "$BOX" "$BOX/versions" "$BOX/tls"
install -d -m 750 -o root -g www-data "$BOX/tls/names"   # nginx's workers open these when a visitor comes
install -d -m 700 -o nn-acme -g nn-acme "$BOX/acme" "$BOX/certs"
install -d -m 755 -o nn-acme -g nn-acme "$BOX/challenges"
install -d -m 750 -o nn-mail -g nn-mail "$BOX/mail" "$BOX/mail/counts"   # what mail.php tells the agent
for f in events lock; do [ -e "$BOX/mail/$f" ] || install -m 640 -o nn-mail -g nn-mail /dev/null "$BOX/mail/$f"; done
install -d -m 755 -o root -g root "$BOX/limits"
[ -e "$BOX/limits/over" ] || install -m 644 /dev/null "$BOX/limits/over"
# Something for nginx and Postfix to start with, until the first configuration arrives.
if [ ! -e "$BOX/live" ]; then
  install -d -m 755 "$BOX/versions/empty/nginx/pages" "$BOX/versions/empty/postfix"
  touch "$BOX/versions/empty/nginx/kinds.map" "$BOX/versions/empty/postfix/domains" "$BOX/versions/empty/postfix/aliases"
  ( umask 077; : > "$BOX/versions/empty/postfix/relay_password" )
  echo '* retry:4.3.0 This server has no configuration yet' > "$BOX/versions/empty/postfix/transport"
  ln -s versions/empty "$BOX/live"
fi
# Newer than the configuration in place, perhaps: nginx needs them to exist.
for f in nginx/targets.map nginx/names.map nginx/languages.map postfix/access mail/ways.map rspamd/lists-off.map watch/settings; do
  install -d -m 755 "$BOX/live/${f%/*}"
  [ -e "$BOX/live/$f" ] || install -m 644 /dev/null "$BOX/live/$f"
done
for f in secure.map servers.conf; do [ -e "$BOX/tls/$f" ] || install -m 644 /dev/null "$BOX/tls/$f"; done
if [ ! -s "$BOX/tls/mail.pem" ]; then
  tmp=$(mktemp -d)
  openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 3650 -subj "/CN=$MX" -keyout "$tmp/key" -out "$tmp/crt" 2>/dev/null
  ( umask 077; cat "$tmp/key" "$tmp/crt" > "$BOX/tls/mail.pem" ); rm -rf "$tmp"
  echo "the mail server shows a certificate of its own making until $MX has one"
fi
echo ok

sec "certificates"
put "$CONF/dehydrated.conf" 644 root:root <<EOF
# Managed by infra/scripts/15-service-box.sh
CA="${ACME_CA:-letsencrypt}"
CONTACT_EMAIL="${ADMIN_EMAIL:-}"
BASEDIR="$BOX/acme"
CERTDIR="$BOX/certs"
WELLKNOWN="$BOX/challenges"
CHALLENGETYPE="http-01"
KEY_ALGO="secp384r1"
RENEW_DAYS="30"
AUTO_CLEANUP="yes"
EOF

sec "nginx"
rm -f /etc/nginx/sites-enabled/default
sed -i -E 's/^(\s*)#?\s*server_tokens\s.*/\1server_tokens off;/' /etc/nginx/nginx.conf
v6=""; v6_tls=""
if [ -f /proc/net/if_inet6 ]; then v6="    listen [::]:80 default_server;"; v6_tls="listen [::]:443 ssl;"; fi
install -d -m 755 /etc/nginx/northname-box
put /etc/nginx/northname-box/site.conf 644 root:root <<'EOF'
# What a name shows (inside a location). Managed by infra/scripts/15-service-box.sh.
root /var/lib/northname-box/live/nginx/pages;
charset utf-8;
add_header X-Content-Type-Options nosniff always;
# The pages are text with their styles in them: they run and load nothing, and nobody shows them in a frame (P51).
add_header Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'" always;
add_header Referrer-Policy "no-referrer" always;
# Customers change where a name leads: no browser may remember even a permanent redirect for long.
add_header Cache-Control "max-age=300" always;
if ($nn_kind = f301) { return 301 $nn_target; }
if ($nn_kind = f302) { return 302 $nn_target; }
# The page names the domain that was asked for: all of them share one file for each language.
ssi on;
try_files /$nn_kind-$nn_language.html /$nn_kind.html =404;
EOF
put /etc/nginx/northname-box/https.conf 644 root:root <<EOF
# Inside the HTTPS server the agent writes. Managed by infra/scripts/15-service-box.sh.
listen 443 ssl;
$v6_tls
http2 on;
ssl_protocols TLSv1.2 TLSv1.3;
ssl_session_cache shared:northname_tls:10m;
ssl_session_timeout 1d;
ssl_session_tickets off;
limit_req zone=northname burst=60 nodelay;
# No HSTS: the domain is the customer's, and may move to a host without HTTPS tomorrow.
location / {
    if (\$nn_kind = "") { return 404; }
    include /etc/nginx/northname-box/site.conf;
}
EOF
put /etc/nginx/conf.d/northname-box.conf 644 root:root <<EOF
# Managed by infra/scripts/15-service-box.sh. The names come from the app's configuration (northname-box).
# Nothing about visitors is logged, also when a request goes wrong. nginx's own troubles still go to its error log.
access_log off;
error_log /dev/null crit;
# Room for the longest name there can be (253 characters), and for a great many of them.
map_hash_max_size 65536;
map_hash_bucket_size 512;
server_names_hash_max_size 65536;
server_names_hash_bucket_size 512;
# One visitor is an IPv4 address, or the /64 network that one subscriber has of IPv6 (P51).
map \$remote_addr \$nn_visitor {
    default \$remote_addr;
    "~^(?<visitor_net>[0-9a-f]+:[0-9a-f]+:[0-9a-f]+:[0-9a-f]+):" \$visitor_net;
    "~^(?<visitor_start>[0-9a-f:]+?)::" \$visitor_start;
}
limit_req_zone \$nn_visitor zone=northname:10m rate=20r/s;

# What a name shows; empty for a name nobody told us about.
map \$host \$nn_kind {
    default "";
    include $BOX/live/nginx/kinds.map;
}
# Where a forwarded name leads. Its front page leads to exactly the address the customer wrote.
map \$request_uri \$nn_path {
    / "";
    default \$request_uri;
}
map \$host \$nn_target {
    default "";
    include $BOX/live/nginx/targets.map;
}
# The domain a page of ours names, in its own letters, and the visitor's language.
map \$host \$nn_name {
    default \$host;
    include $BOX/live/nginx/names.map;
}
map \$http_accept_language \$nn_language {
    include $BOX/live/nginx/languages.map;
}
# Names with a certificate, and which one a browser asks for while it connects.
map \$host \$nn_secure {
    default 0;
    include $BOX/tls/secure.map;
}
map \$ssl_server_name \$nn_certificate {
    default none;
    include $BOX/tls/secure.map;
}

server {
    listen 80 default_server;
$v6
    server_name _;
    limit_req zone=northname burst=60 nodelay;

    location ^~ /.well-known/acme-challenge/ {
        alias $BOX/challenges/;
        default_type text/plain;
    }
    location / {
        if (\$nn_kind = "") { return 444; }
        if (\$nn_secure) { return 301 https://\$host\$request_uri; }
        include /etc/nginx/northname-box/site.conf;
    }
}

# A name without a certificate gets no handshake, rather than somebody else's certificate.
server {
    listen 443 ssl default_server;
    ${v6_tls:+listen [::]:443 ssl default_server;}
    server_name _;
    ssl_reject_handshake on;
}

include $BOX/tls/servers.conf;
EOF
nginx -t 2>&1 | tail -n 1
systemctl enable nginx >/dev/null 2>&1
#@include infra/scripts/parts/reload-nginx.sh
reload_nginx

sec "redis"
put /etc/redis/northname.conf 640 redis:redis <<'EOF'
# Managed by infra/scripts/15-service-box.sh: only Rspamd's notes, which may be lost.
maxmemory 64mb
maxmemory-policy volatile-ttl
EOF
grep -qxF 'include /etc/redis/northname.conf' /etc/redis/redis.conf || { printf '\n# Northname overrides (last value wins)\ninclude /etc/redis/northname.conf\n' >> /etc/redis/redis.conf; PUT_CHANGED=1; }
systemctl enable redis-server >/dev/null 2>&1
if [ "$PUT_CHANGED" = 1 ]; then systemctl restart redis-server; fi
systemctl is-active redis-server

sec "a resolver of its own"
# It asks every domain's own nameservers and forgets the answer within a minute, as Let's Encrypt does. A provider's
# resolver may remember for an hour that a name didn't exist, and that long the name would wait for its certificate. And
# the blocklists Rspamd asks don't answer the big public resolvers.
put /etc/unbound/unbound.conf.d/northname.conf 644 root:root <<'EOF'
# Managed by infra/scripts/15-service-box.sh: for this host only.
server:
    interface: 127.0.0.1
    cache-max-ttl: 60
    cache-max-negative-ttl: 30
    hide-identity: yes
    hide-version: yes
EOF
unbound-checkconf >/dev/null
systemctl enable unbound >/dev/null 2>&1
if [ "$PUT_CHANGED" = 1 ] || ! systemctl is-active --quiet unbound; then systemctl restart unbound; fi
found=""
for _ in $(seq 1 5); do found=$(dig +short +time=4 +tries=1 @127.0.0.1 "$SHOP_DOMAIN" A 2>/dev/null | grep -v '^;' || true); if [ -n "$found" ]; then break; fi; sleep 1; done
echo "unbound: $(systemctl is-active unbound)"
if [ -n "$found" ]; then echo "$SHOP_DOMAIN is at $found"; else echo "WARNING: it can't find $SHOP_DOMAIN. Does the provider block DNS (port 53) on the way out? Its own resolver is asked instead." >&2; fi

sec "rspamd"
rspamd_changed=0
rs() { put "/etc/rspamd/local.d/$1" 644 root:root; if [ "$PUT_CHANGED" = 1 ]; then rspamd_changed=1; fi; }
install -d -m 755 /etc/rspamd/local.d
rs worker-proxy.inc <<'EOF'
# Managed by infra/scripts/15-service-box.sh. Postfix asks here about every message; one process does it all.
bind_socket = "127.0.0.1:11332";
milter = yes;
timeout = 120s;
count = 1;
upstream "local" {
  default = yes;
  self_scan = yes;
}
EOF
rs worker-normal.inc <<'EOF'
enabled = false;
EOF
rs worker-controller.inc <<'EOF'
bind_socket = "127.0.0.1:11334";
EOF
rs redis.conf <<'EOF'
servers = "127.0.0.1:6379";
EOF
rs options.inc <<'EOF'
dns {
  nameserver = ["127.0.0.1"];
}
# It would look every few minutes whether each list is there, also those it may not ask.
disable_monitoring = true;
# Its makers' own lists come with the package, and newer ones can't be had from here: one try a day is enough. Files, such as
# the one that says which lists it may not ask, every minute.
map_watch_interval = 1d;
map_file_watch_multiplier = 0.0007;
EOF
rs logging.inc <<'EOF'
type = "console";
systemd = true;
level = "notice";
# One line for each message: the agent reads from it what was refused, which Postfix never took and nobody else knows.
log_format = 'nn-mail action=[$action] score=$scores from=<$smtp_from> rcpts=<$smtp_rcpts> qid=<$qid>';
EOF
rs actions.conf <<'EOF'
# Refused, forwarded with a mark, and asked to come back in a few minutes, which a spammer's program seldom does.
reject = 10;
add_header = 6;
greylist = 4;
EOF
rs milter_headers.conf <<'EOF'
# What mail.php reads (Verdict): whether the sender is proven, and whether it looks like spam. What others wrote under
# these names comes out. For senders in a private network too: a provider's may stand between the world and this host.
use = ["authentication-results", "x-spam-status"];
skip_local = false;
routines {
  authentication-results {
    add_smtp_user = false;
    remove = 0;
  }
  x-spam-status {
    remove = 0;
  }
}
EOF
rs dmarc.conf <<'EOF'
# The sender's domain says itself what should become of mail that only pretends to come from it.
actions = {
  quarantine = "add_header";
  reject = "reject";
}
EOF
rs rbl.conf <<EOF
# Which lists it may not ask: Settings -> Email forwarding in the shop's admin.
disabled_rbl_suffixes_map = "$BOX/live/rspamd/lists-off.map";
EOF
# Rspamd's makers lend their own feeds for non-commercial use only: nothing here asks them, nor could it (below).
rs phishing.conf <<'EOF'
phishtank_enabled = false;
openphish_enabled = false;
EOF
for module in fuzzy_check asn; do rs "$module.conf" <<<'enabled = false;'; done
# It would remember who wrote to whom, and about what, for its own web page, which nobody opens here.
rs history_redis.conf <<<'enabled = false;'
for key in $(redis-cli --scan --pattern 'rs_history*' 2>/dev/null); do redis-cli del "$key" >/dev/null; echo "forgot the messages it remembered"; done
install -d -m 755 /etc/systemd/system/rspamd.service.d
put /etc/systemd/system/rspamd.service.d/northname.conf 644 root:root <<'EOF'
# Managed by infra/scripts/15-service-box.sh. It asks this host's own resolver and Redis, and talks to nobody outside.
[Service]
IPAddressDeny=any
IPAddressAllow=localhost
EOF
if [ "$PUT_CHANGED" = 1 ]; then systemctl daemon-reload; rspamd_changed=1; fi
rspamadm configtest 2>&1 | tail -n 1
systemctl enable rspamd >/dev/null 2>&1
if [ "$rspamd_changed" = 1 ] || ! systemctl is-active --quiet rspamd; then systemctl restart rspamd; fi
for _ in $(seq 1 30); do if grep -q 11332 <<< "$(ss -ltnH)"; then break; fi; sleep 1; done
echo "rspamd: $(systemctl is-active rspamd)"

sec "what looks after the mail and the configuration"
# Before Postfix: it starts mail.php for the first message it takes.
install -d -m 755 -o root -g root /usr/local/lib/northname-box
put /usr/local/lib/northname-box/agent.php 644 root:root <<'AGENT'
#@include web/service-box/agent.php
AGENT
put /usr/local/lib/northname-box/mail.php 644 root:root <<'MAIL'
#@include web/service-box/mail.php
MAIL
for f in agent mail; do php -l "/usr/local/lib/northname-box/$f.php"; done
put /usr/local/lib/northname-box/watch.sh 755 root:root <<'WATCH'
#@include web/outside/watch.sh
WATCH
bash -n /usr/local/lib/northname-box/watch.sh
runuser -u nn-mail -- test -r "$CONF/mail.env" || { echo "ABORT: nn-mail can't read its settings" >&2; exit 1; }

sec "postfix"
[ -f /etc/postfix/master.cf ] || cp /usr/share/postfix/master.cf.dist /etc/postfix/master.cf
postfix_changed=0
# Nobody outside may speak in this server's name: such a header goes before the spam filter sees the message, and only the
# filter's own, which come after it, reach mail.php.
put /etc/postfix/northname-headers 644 root:root <<EOF
/^Authentication-Results:[[:space:]]*${MX//./\\.}([^a-z0-9.-]|\$)/ IGNORE
/^X-Spam/ IGNORE
EOF
if [ "$PUT_CHANGED" = 1 ]; then postfix_changed=1; fi
put /etc/postfix/main.cf 644 root:root <<EOF
# Managed by infra/scripts/15-service-box.sh. Domains, addresses and the way out come from the app (northname-box).
compatibility_level = 3.9
myhostname = $MX
mydomain = $SHOP_DOMAIN
myorigin = $SHOP_DOMAIN
smtpd_banner = \$myhostname ESMTP
inet_interfaces = all
inet_protocols = $([ -f /proc/net/if_inet6 ] && echo all || echo ipv4)

# Nothing is delivered here: mail is forwarded or refused.
mydestination =
local_recipient_maps =
local_transport = error:5.1.1 No mailbox here
alias_maps =
alias_database =
mynetworks = 127.0.0.0/8 [::1]/128
virtual_alias_domains = texthash:$BOX/live/postfix/domains
# info@customer.example becomes r12@forward.invalid, one of its ways (App\\MailForwarding\\BoxMail in the app).
virtual_alias_maps = texthash:$BOX/live/postfix/aliases
recipient_delimiter = +
smtputf8_enable = no
message_size_limit = 26214400
biff = no
append_dot_mydomain = no
notify_classes =

# Coming in: only for our domains and their addresses, from hosts that behave.
smtpd_helo_required = yes
disable_vrfy_command = yes
strict_rfc821_envelopes = yes
smtpd_relay_restrictions = permit_mynetworks, reject_unauth_destination
# Addresses that are switched off or paused, and domains that have had their share of the day, before what isn't there.
smtpd_recipient_restrictions = permit_mynetworks, reject_non_fqdn_recipient, reject_unauth_destination, check_recipient_access texthash:$BOX/live/postfix/access, check_recipient_access texthash:$BOX/limits/over, reject_unlisted_recipient, reject_non_fqdn_sender, reject_unknown_sender_domain
smtpd_data_restrictions = reject_unauth_pipelining
smtpd_client_connection_count_limit = 20
smtpd_client_connection_rate_limit = 120
smtpd_client_message_rate_limit = 120
smtpd_error_sleep_time = 1s
smtpd_soft_error_limit = 5
smtpd_hard_error_limit = 10
smtpd_tls_security_level = may
smtpd_tls_chain_files = $BOX/tls/mail.pem
smtpd_tls_loglevel = 1

header_checks = regexp:/etc/postfix/northname-headers
nested_header_checks =
mime_header_checks =

# Rspamd sees every message first. While it is down, senders are asked to try again later.
smtpd_milters = inet:127.0.0.1:11332
non_smtpd_milters = inet:127.0.0.1:11332
milter_default_action = tempfail
milter_protocol = 6

# What was taken goes to mail.php, one message and one way at a time. One that has to wait keeps no other waiting.
transport_maps = inline:{ {forward.invalid = nn-forward:}, {shop.invalid = nn-shop:} }, texthash:$BOX/live/postfix/transport
nn-forward_destination_recipient_limit = 1
nn-forward_destination_concurrency_failed_cohort_limit = 0
nn-forward_time_limit = 600s
nn-shop_destination_recipient_limit = 1
nn-shop_destination_concurrency_failed_cohort_limit = 0
nn-shop_time_limit = 600s

# Going out from here (northname-box test-mail): only through the shop's own SMTP connection, with its certificate checked.
smtp_sasl_auth_enable = yes
smtp_sasl_password_maps = texthash:$BOX/live/postfix/relay_password
smtp_sasl_security_options = noanonymous
smtp_tls_security_level = secure
smtp_tls_CAfile = /etc/ssl/certs/ca-certificates.crt
smtp_tls_loglevel = 1
maximal_queue_lifetime = 5d
bounce_queue_lifetime = 1d
EOF
if [ "$PUT_CHANGED" = 1 ]; then postfix_changed=1; fi
# The same, for a connection with TLS from the start (port 465).
if [ -z "$(postconf -M relay465/unix 2>/dev/null)" ]; then
  postconf -M 'relay465/unix=relay465 unix - - y - - smtp'
  postconf -P 'relay465/unix/smtp_tls_wrappermode=yes'
  postfix_changed=1
fi
# service <name> <the rest of its line in master.cf>: written only when it differs
service() {
  local line="$1 unix $2"
  if [ "$(postconf -M "$1/unix" 2>/dev/null | tr -s '[:space:]' ' ' | sed 's/ $//')" != "$line" ]; then postconf -M "$1/unix=$line"; postfix_changed=1; echo "master.cf: $1"; fi
}
# As a user without rights of its own, and at most as many at once as a small server can take. Debian lets nothing that
# Postfix starts make programs of its own in memory, which PHP's regular expressions would (pcre.jit).
service nn-forward '- n n - 10 pipe user=nn-mail null_sender=<> argv=/usr/bin/php -d pcre.jit=0 /usr/local/lib/northname-box/mail.php forward ${sender} ${user} ${original_recipient}'
service nn-shop '- n n - 4 pipe user=nn-mail null_sender=<> argv=/usr/bin/php -d pcre.jit=0 /usr/local/lib/northname-box/mail.php shop ${sender} ${original_recipient}'
postfix check
systemctl enable postfix >/dev/null 2>&1
if [ "$postfix_changed" = 1 ] || ! postfix status >/dev/null 2>&1; then systemctl restart postfix; fi
if postfix status 2>/dev/null; then echo "postfix: running"; else echo "ABORT: postfix does not run" >&2; exit 1; fi

sec "journal retention"
install -d -m 755 -o root -g root /etc/systemd/journald.conf.d
put /etc/systemd/journald.conf.d/60-northname.conf 644 root:root <<'EOF'
# Managed by infra/scripts/15-service-box.sh: who wrote to whom is kept for 30 days, and no longer.
[Journal]
Storage=persistent
MaxRetentionSec=30day
MaxFileSec=1day
SystemMaxUse=1G
EOF
if [ "$PUT_CHANGED" = 1 ]; then install -d -m 2755 -o root -g systemd-journal /var/log/journal; systemctl restart systemd-journald; fi

sec "agent"
put /usr/local/sbin/northname-box 755 root:root <<'EOF'
#!/bin/sh
# The service box's agent. Managed by infra/scripts/15-service-box.sh.
exec /usr/bin/php -d display_errors=stderr /usr/local/lib/northname-box/agent.php "$@"
EOF
put /etc/systemd/system/northname-box.service 644 root:root <<'EOF'
# Managed by infra/scripts/15-service-box.sh.
[Unit]
Description=Northname service box: configuration, certificates, report
After=network-online.target wg-quick@wg-nn-box.service nginx.service postfix.service
Wants=network-online.target

[Service]
Type=oneshot
ExecStart=/usr/local/sbin/northname-box sync
TimeoutStartSec=600
# Only what the agent itself has to say, not that it started and stopped twice a minute.
SyslogLevel=notice
LogLevelMax=notice
ProtectSystem=strict
# "nginx -t" opens its logs and makes its folders like a real start; Postfix's check looks after its queue.
ReadWritePaths=/var/lib/northname-box /var/log/nginx /var/lib/nginx /var/spool/postfix /var/lib/postfix /run /tmp
ProtectHome=yes
PrivateDevices=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
ProtectClock=yes
RestrictNamespaces=yes
RestrictRealtime=yes
LockPersonality=yes
SystemCallArchitectures=native
InaccessiblePaths=-/etc/wireguard -/etc/ssh
MemoryMax=512M
EOF
put /etc/systemd/system/northname-box.timer 644 root:root <<'EOF'
# Managed by infra/scripts/15-service-box.sh.
[Unit]
Description=Northname service box, every half minute

[Timer]
OnBootSec=20s
OnUnitInactiveSec=30s
AccuracySec=2s

[Install]
WantedBy=timers.target
EOF
systemctl daemon-reload
systemctl enable --now northname-box.timer >/dev/null 2>&1

sec "looking at the shop from outside"
put /etc/systemd/system/northname-watch.service 644 root:root <<'EOF'
# Managed by infra/scripts/15-service-box.sh.
[Unit]
Description=Northname service box: looks at the shop from outside
After=network-online.target unbound.service
Wants=network-online.target
# Empty while the shop has nobody to tell or no way to: Settings > Email in its admin.
ConditionFileNotEmpty=/var/lib/northname-box/live/watch/settings

[Service]
Type=oneshot
User=nn-watch
StateDirectory=northname-watch
StateDirectoryMode=0700
ExecStart=/bin/bash /usr/local/lib/northname-box/watch.sh run /var/lib/northname-box/live/watch/settings
TimeoutStartSec=240
# Only what it has to say, not that it started and stopped.
SyslogLevel=notice
LogLevelMax=notice
NoNewPrivileges=yes
CapabilityBoundingSet=
ProtectSystem=strict
ProtectHome=yes
PrivateTmp=yes
PrivateDevices=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
ProtectClock=yes
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK
RestrictNamespaces=yes
RestrictRealtime=yes
LockPersonality=yes
SystemCallArchitectures=native
InaccessiblePaths=-/etc/wireguard -/etc/ssh -/etc/northname/service-box -/etc/northname/secrets
MemoryMax=256M
EOF
put /etc/systemd/system/northname-watch.timer 644 root:root <<'EOF'
# Managed by infra/scripts/15-service-box.sh.
[Unit]
Description=Northname service box looks at the shop every five minutes

[Timer]
OnCalendar=*:2/5
AccuracySec=10s

[Install]
WantedBy=timers.target
EOF
systemctl daemon-reload
systemctl enable --now northname-watch.timer >/dev/null 2>&1
echo "northname-watch.timer: $(systemctl is-active northname-watch.timer)"

sec "first call"
# Something may have failed because of what this run has just put right: no waiting before it is tried again.
northname-box retry >/dev/null 2>&1 || true
if systemctl start northname-box.service; then
  northname-box status
else
  journalctl -u northname-box.service -n 5 --no-pager -o cat
  echo "WARNING: server didn't answer yet (16-service-box-link.sh on both sides); the timer keeps trying" >&2
fi

echo; echo "=== service box done on $(hostname -f) ==="
