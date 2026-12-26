#!/bin/bash
# P02: PowerDNS hidden primary on server. Idempotent: safe to re-run.
#
# - PowerDNS 4.9 with the gmysql backend (DB "powerdns" in the local MariaDB), DNSSEC enabled.
# - Hidden primary: not listed in any NS set. Only ns1/ns2 may transfer (IP ACL + firewall), with TSIG key "northname-xfr".
#   A shop on a single server has no ns1 and ns2 yet: then both names lead to this server, and it answers the world.
# - NOTIFY goes only to ns1/ns2. HTTP API on 127.0.0.1:8081 for the app (key in /etc/northname/secrets/pdns-api).
# - Maintains the zone of the shop's own domain (signed; the DS is NOT published at its registry by this script).
# - P41: the producer catalog zone catalog.northname.invalid. Customer zones the app creates are its members, and
#   ns1/ns2 (consumers, 06) create and delete them from it. The shop's own zone is not a member: the secondaries know it
#   by name. Member zones transfer without TSIG (PowerDNS 4.9 consumers give members no key), which allow-axfr-ips
#   and the firewall limit to ns1/ns2; the catalog itself transfers with TSIG.
# Secrets are generated in /etc/northname/secrets and never printed.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
[ "$ROLE" = server ] || { echo "This script is for server, and this host is $ROLE" >&2; exit 1; }

SECRETS=/etc/northname/secrets
# The addresses this host can listen on: its public ones or, behind a provider's NAT, the one its default route uses.
local_v4=$MY_V4
[ -n "$(ip -4 -o addr show to "$MY_V4")" ] || local_v4=$(ip -4 route get 1.1.1.1 | sed -nE 's/.* src ([0-9.]+).*/\1/p' | head -n1)
local_v6=""
if [ -n "$MY_V6" ] && [ -n "$(ip -6 -o addr show to "$MY_V6")" ]; then local_v6=$MY_V6; fi
# each <suffix> <values...>: the ones that are set, comma separated, each with the suffix.
each() { local suffix=$1 out="" v; shift; for v in "$@"; do if [ -n "$v" ]; then out="${out:+$out, }$v$suffix"; fi; done; printf '%s' "$out"; }
# ns1 and ns2, and whichever of them is being replaced: both the new and the old one follow this primary meanwhile.
NS_V4=("$NS1_V4" "$NS2_V4" "$NS1_SPARE_V4" "$NS2_SPARE_V4")
NS_V6=("$NS1_V6" "$NS2_V6" "$NS1_SPARE_V6" "$NS2_SPARE_V6")
# Where their names lead while there are none.
if [ -z "$NS1_V4" ]; then NS1_V4=$SERVER_V4; NS1_V6=$SERVER_V6; fi
if [ -z "$NS2_V4" ]; then NS2_V4=$SERVER_V4; NS2_V6=$SERVER_V6; fi
ZONE=$SHOP_DOMAIN
CATALOG=catalog.northname.invalid
TSIG_NAME=northname-xfr

secret() { # secret <name> <openssl rand args...>: create once, print path
  local f="$SECRETS/$1"; shift
  if [ ! -s "$f" ]; then ( umask 077; openssl rand "$@" > "$f" ); fi
  chown root:root "$f"; chmod 600 "$f"
  printf '%s' "$f"
}

sec "packages"
# Only what is missing: this also runs during a switch between servers, which must not depend on Debian's mirrors.
# bind9-utils provides dnssec-verify, used below to check the signed zone exactly as the secondaries receive it.
need=()
for p in pdns-server pdns-backend-mysql bind9-dnsutils bind9-utils; do
  [ "$(dpkg-query -W -f='${db:Status-Status}' "$p" 2>/dev/null)" = installed ] || need+=("$p")
done
if [ ${#need[@]} -gt 0 ]; then
  apt-get update -q
  apt-get -q -y --no-install-recommends install "${need[@]}"
else
  echo "all there"
fi

sec "database"
[ -d "$SECRETS" ] || { echo "Run 04-app-stack.sh first ($SECRETS missing)" >&2; exit 1; }
db_pw=$(tr -d '\n' < "$(secret pdns-mariadb -hex 24)")
api_key=$(tr -d '\n' < "$(secret pdns-api -hex 32)")
tsig_secret=$(tr -d '\n' < "$(secret tsig-$TSIG_NAME -base64 32)")
mariadb <<SQL
CREATE DATABASE IF NOT EXISTS powerdns CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'powerdns'@'localhost' IDENTIFIED BY '$db_pw';
ALTER USER 'powerdns'@'localhost' IDENTIFIED BY '$db_pw';
GRANT SELECT, INSERT, UPDATE, DELETE ON powerdns.* TO 'powerdns'@'localhost';
SQL
if [ -z "$(mariadb -N -e "SHOW TABLES FROM powerdns LIKE 'domains'")" ]; then
  # Match the base schema only, not the upgrade scripts (e.g. 4.3.0_to_4.7.0_schema.mysql.sql).
  schema=$(dpkg -L pdns-backend-mysql | grep '/schema\.mysql\.sql$' | sed -n 1p)
  [ -n "$schema" ] || { echo "ABORT: base schema.mysql.sql not found in pdns-backend-mysql" >&2; exit 1; }
  mariadb powerdns < "$schema"
  echo "loaded schema $schema"
fi
mariadb -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='powerdns'" | sed 's/^/powerdns tables: /'

sec "pdns config"
if [ -f /etc/powerdns/pdns.d/bind.conf ]; then
  mv /etc/powerdns/pdns.d/bind.conf /etc/powerdns/pdns.d/bind.conf.disabled
  echo "disabled Debian's default bind backend"
fi
conf_tmp=$(mktemp)
cat > "$conf_tmp" <<EOF
# Managed by infra/scripts/05-powerdns-primary.sh
launch=gmysql
gmysql-socket=/run/mysqld/mysqld.sock
gmysql-dbname=powerdns
gmysql-user=powerdns
gmysql-password=$db_pw
gmysql-dnssec=yes

primary=yes
secondary=no
local-address=127.0.0.1, $local_v4${local_v6:+, $local_v6}
local-port=53
query-local-address=$local_v4${local_v6:+, $local_v6}

allow-axfr-ips=$(each "" 127.0.0.1/32 "$(each /32 "${NS_V4[@]}")" "$(each /128 "${NS_V6[@]}")")
also-notify=$(each "" "${NS_V4[@]}")
# NOTIFY over IPv4 only: the secondaries know this primary (zone primaries and autoprimary entries) by its IPv4
# address and refuse NOTIFY from its IPv6 address. Without this, the AAAA records of ns1/ns2 make pdns notify them over IPv6.
only-notify=$(each /32 "${NS_V4[@]}")
default-soa-content=ns1.$ZONE. hostmaster.@ 0 10800 3600 604800 3600

api=yes
api-key=$api_key
webserver=yes
webserver-address=127.0.0.1
webserver-port=8081
webserver-allow-from=127.0.0.1/32, ::1/128

version-string=anonymous
EOF
conf=/etc/powerdns/pdns.d/northname.conf
pdns_changed=0
if ! cmp -s "$conf_tmp" "$conf" 2>/dev/null; then
  install -m 640 -o root -g pdns "$conf_tmp" "$conf"
  pdns_changed=1
  echo "updated $conf"
fi
rm -f "$conf_tmp"
chown root:pdns "$conf"; chmod 640 "$conf"
systemctl enable pdns >/dev/null 2>&1
if [ "$pdns_changed" = 1 ] || ! systemctl is-active --quiet pdns; then systemctl restart pdns; fi
sleep 2
systemctl is-active pdns

sec "tsig key"
# Stored through SQL on stdin so the secret never appears in a process argument list.
mariadb powerdns <<SQL
INSERT INTO tsigkeys (name, algorithm, secret) VALUES ('$TSIG_NAME', 'hmac-sha256', '$tsig_secret')
  ON DUPLICATE KEY UPDATE secret = VALUES(secret);
SQL
mariadb -N -e "SELECT CONCAT('tsig key: ', name, ' ', algorithm) FROM powerdns.tsigkeys"

sec "zone $ZONE"
if ! grep -qxE "${ZONE//./\\.}\.?" <<< "$(pdnsutil list-all-zones)"; then
  pdnsutil create-zone "$ZONE"
  echo "created $ZONE"
fi
pdnsutil set-kind "$ZONE" primary >/dev/null

snapshot() { pdnsutil list-zone "$ZONE" | { grep -vE '^\$ORIGIN|[[:space:]](SOA|RRSIG|NSEC|NSEC3|DNSKEY|CDS|CDNSKEY)[[:space:]]' || true; } | sort; }
before=$(snapshot)

rr() { pdnsutil replace-rrset "$ZONE" "$@" >/dev/null; }
# rr6 <name> <ttl> <address>: the AAAA record, or none when the host has no IPv6.
rr6() { if [ -n "$3" ]; then rr "$1" AAAA "$2" "$3"; else pdnsutil delete-rrset "$ZONE" "$1" AAAA >/dev/null 2>&1 || true; fi; }
rr @        NS    3600 "ns1.$ZONE." "ns2.$ZONE."
# The addresses in use, never a spare's: hosts.conf decides, and this script publishes it.
rr ns1      A     3600 "$NS1_V4"
rr6 ns1           3600 "$NS1_V6"
rr ns2      A     3600 "$NS2_V4"
rr6 ns2           3600 "$NS2_V6"
rr @        A     300  "$SERVER_V4"
rr6 @             300  "$SERVER_V6"
rr www      A     300  "$SERVER_V4"
rr6 www           300  "$SERVER_V6"
rr staging  A     300  "$SERVER_V4"
rr6 staging       300  "$SERVER_V6"
# The service box's own names (P60), while there is one: what forwarded and parked domains point at, and its mail server.
for n in fwd park mx1; do
  if [ -n "${BOX_V4:-}" ]; then
    rr "$n" A 300 "$BOX_V4"; rr6 "$n" 300 "$BOX_V6"
  else
    for t in A AAAA; do pdnsutil delete-rrset "$ZONE" "$n" "$t" >/dev/null 2>&1 || true; done
  fi
done
rr @        CAA   3600 '0 issue "letsencrypt.org"'
# Mail to the shop itself (support@, abuse@ and the like, P62) comes to the service box, while there is one. Without one a
# null MX: mail to the domain fails at once instead of waiting in somebody's queue.
if [ -n "${BOX_V4:-}" ]; then rr @ MX 3600 "10 mx1.$ZONE."; else rr @ MX 3600 '0 .'; fi
# P44: email goes out through Amazon SES with SES's own MAIL FROM domain, so no server may use this domain as the
# envelope sender: SPF stays -all. SES signs with the domain's own DKIM keys (Easy DKIM), published by SES behind these
# CNAMEs (SES_DKIM in hosts.conf: the three tokens the SES console shows), and DMARC passes on that aligned signature.
# p=none only watches: raise it once the reports look right.
rr @        TXT   3600 '"v=spf1 -all"'
rr _dmarc   TXT   3600 '"v=DMARC1; p=none;"'
for token in ${SES_DKIM:-}; do rr "$token._domainkey" CNAME 3600 "$token.dkim.amazonses.com."; done

after=$(snapshot)

sec "dnssec"
if [ -z "$(pdnsutil export-zone-ds "$ZONE" 2>/dev/null || true)" ]; then
  pdnsutil secure-zone "$ZONE" >/dev/null
  echo "secured $ZONE (ECDSA P-256)"
  before="${before}#newly-signed"
fi
# Serial moves at least weekly with signature inception, so presigned secondaries refresh signatures in time.
pdnsutil set-meta "$ZONE" SOA-EDIT INCEPTION-EPOCH >/dev/null
pdnsutil set-meta "$ZONE" SOA-EDIT-API EPOCH >/dev/null
if [ -z "$(pdnsutil get-meta "$ZONE" TSIG-ALLOW-AXFR | grep -F "$TSIG_NAME" || true)" ]; then
  pdnsutil activate-tsig-key "$ZONE" "$TSIG_NAME" primary >/dev/null
  echo "activated TSIG $TSIG_NAME for AXFR of $ZONE"
fi

sec "serial"
old_serial=$(pdnsutil list-zone "$ZONE" | awk '$4 == "SOA" {print $7}' | tail -n 1)
if [ "$before" != "$after" ] || [ "${old_serial:-0}" -lt 1000000000 ]; then
  now=$(date +%s)
  new_serial=$(( now > old_serial ? now : old_serial + 1 ))
  rr @ SOA 3600 "ns1.$ZONE. hostmaster.$ZONE. $new_serial 10800 3600 604800 3600"
  echo "records changed: serial $old_serial -> $new_serial"
  zone_changed=yes
else
  zone_changed=no
  echo "no record changes (stored serial $old_serial)"
fi
pdnsutil rectify-zone "$ZONE" >/dev/null
pdnsutil check-zone "$ZONE" 2>&1 | tail -n 2

sec "catalog zone $CATALOG"
# RFC 9432 catalog: an SOA and "NS invalid." at the apex; PowerDNS generates the member list itself. The serial
# starts at 0 because PowerDNS sets a producer's serial to the epoch whenever its members change.
if ! grep -qxE "${CATALOG//./\\.}\.?" <<< "$(pdnsutil list-all-zones)"; then
  pdnsutil create-zone "$CATALOG" >/dev/null
  echo "created $CATALOG"
fi
pdnsutil replace-rrset "$CATALOG" @ NS 3600 invalid. >/dev/null
pdnsutil set-kind "$CATALOG" producer >/dev/null
if [ -z "$(pdnsutil get-meta "$CATALOG" TSIG-ALLOW-AXFR | grep -F "$TSIG_NAME" || true)" ]; then
  pdnsutil activate-tsig-key "$CATALOG" "$TSIG_NAME" primary >/dev/null
  echo "activated TSIG $TSIG_NAME for AXFR of $CATALOG"
fi
echo "catalog members: $(pdnsutil list-member-zones "$CATALOG" 2>/dev/null | grep -c . || true)"

# PowerDNS 4.9's zone cache only picks up zones created with pdnsutil after its refresh (default 300s);
# until then queries for the zone are REFUSED. Restart once if a zone is not being served.
if [ -z "$(dig +norec +short @127.0.0.1 "$ZONE" SOA)" ] || [ -z "$(dig +norec +short @127.0.0.1 "$CATALOG" SOA)" ]; then
  echo "zone not served yet (zone cache): restarting pdns"
  systemctl restart pdns
  sleep 2
fi

sec "the nameservers"
# By itself this server tells them once a minute. Now is better: whatever runs next may count on the new records. Before it is
# open they follow another one, and waiting for them would only keep the shop closed for longer.
if [ -e /etc/northname/standby ]; then
  echo "in standby: they take the zones from this server once they are pointed at it (06)"
elif [ "$zone_changed" = yes ]; then
  pdns_control purge "$ZONE" >/dev/null || true
  # PowerDNS looks its nameservers' names up first. Without the internet (a rehearsal) that takes minutes and the notice
  # is lost on the way, so there its own round, once a minute, does it.
  if [ -z "${NS_V4[0]}${NS_V4[1]}" ]; then echo "there are none: this server answers itself";
  elif timeout 5 getent ahostsv4 "ns1.$ZONE" >/dev/null 2>&1; then timeout 20 pdns_control notify "$ZONE" >/dev/null 2>&1 || true; else echo "no lookups here: they are told within the minute"; fi
  # No answer is an answer here: in a new installation ns1 and ns2 are still to come.
  # dig writes its own troubles where the answer would be, as lines that start with ";".
  serial_at() { { dig +norec +short +time=2 +tries=1 @"$1" "$ZONE" SOA 2>/dev/null || true; } | awk '!/^;/ && NF > 5 {print $3; exit}'; }
  want=""
  for _ in $(seq 1 20); do want=$(serial_at 127.0.0.1); if [ -n "$want" ]; then break; fi; sleep 1; done
  for ns in ${NS_V4[0]} ${NS_V4[1]}; do
    has=$(serial_at "$ns")
    if [ -z "$has" ]; then echo "$ns doesn't answer for $ZONE (yet)"; continue; fi
    for _ in $(seq 1 75); do if [ "$has" = "$want" ]; then break; fi; sleep 1; has=$(serial_at "$ns"); done
    echo "$ns has serial $has, this server $want"
  done
else
  echo "nothing new for them"
fi

sec "the app's copy of the addresses"
# The app reads hosts.conf when it caches its configuration (web/config/northname.php): what the shop is called, and the
# nameservers it asks for a new DNSSEC key and watches. Its workers keep what they started with.
rebuilt=no
for e in production staging; do
  app=/srv/northname/$e/current
  if [ ! -f "$app/bootstrap/cache/config.php" ] || [ ! /etc/northname/hosts.conf -nt "$app/bootstrap/cache/config.php" ]; then continue; fi
  ( cd "$app" && runuser -u "nn-$e" -- /usr/bin/php artisan config:cache >/dev/null )
  if systemctl is-active --quiet "northname-horizon@$e"; then systemctl restart "northname-horizon@$e"; fi
  rebuilt=yes
  echo "$e: configuration rebuilt"
done
if [ "$rebuilt" = yes ]; then systemctl reload php8.4-fpm; else echo "up to date"; fi

sec "verify (local)"
dig +norec +noall +comments +answer @127.0.0.1 "$ZONE" SOA | grep -E 'flags:|SOA' || true
dig +norec +short @127.0.0.1 "$ZONE" NS | sort | paste -sd' '
# Full output, not +short: +short prints only record data, so "RRSIG" would never appear.
echo "RRSIG on apex A: $(dig +dnssec +norec +noall +answer @127.0.0.1 "$ZONE" A | grep -c RRSIG || true)"
# Secrets go into 0600 temp files via the printf builtin, never into command-line arguments.
tmpdir=$(mktemp -d)
chmod 700 "$tmpdir"
printf 'X-API-Key: %s\n' "$api_key" > "$tmpdir/api-header"
printf 'key "%s" { algorithm hmac-sha256; secret "%s"; };\n' "$TSIG_NAME" "$tsig_secret" > "$tmpdir/tsig.key"
echo "api (expect 200): $(curl -s -o /dev/null -w '%{http_code}' -H @"$tmpdir/api-header" http://127.0.0.1:8081/api/v1/servers/localhost || true)"
dig +noall +answer -k "$tmpdir/tsig.key" @127.0.0.1 "$ZONE" AXFR > "$tmpdir/zone.axfr" || true
echo "axfr localhost with tsig: $(wc -l < "$tmpdir/zone.axfr") records"
# Verify every signature and the NSEC chain in exactly what the secondaries transfer.
# -z: the zone uses a single CSK (flags 257), so don't require a separate ZSK.
echo "dnssec-verify of the transferred zone:"
dnssec-verify -z -o "$ZONE" "$tmpdir/zone.axfr" 2>&1 | tail -n 4 | sed 's/^/  /' || true
rm -rf "$tmpdir"
ss -tulnp | grep -E 'pdns' | awk '{print $1, $5}' | sort -u | paste -sd' ' || true
echo
echo "DS for $ZONE (NOT to be sent to Traficom until secondaries validate):"
pdnsutil export-zone-ds "$ZONE" 2>/dev/null | grep -E 'IN DS [0-9]+ 13 2 ' || true
echo "=== powerdns primary done on $(hostname -f) ==="
