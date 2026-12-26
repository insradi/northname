#!/bin/bash
# P02: PowerDNS public secondary on ns1 / ns2. Idempotent: safe to re-run.
#
# - PowerDNS 4.9 with the gsqlite3 backend, secondary only.
# - Accepts NOTIFY only from server, and only TSIG-signed.
# - The shop's own zone is created explicitly as a secondary zone that uses TSIG key "northname-xfr".
# - P41: customer zones come from the catalog zone catalog.northname.invalid (a consumer of server's producer,
#   transferred with TSIG): PowerDNS creates each member zone here and deletes it when it leaves the catalog.
#   Autosecondary is off, because a zone it created first would never be adopted by the catalog, and so never
#   deleted. Members transfer without TSIG (4.9 gives them no key); server allows ns1/ns2 by address.
# - Serves nothing by AXFR, no API, no webserver.
#
# The TSIG secret is read from STDIN on first run (/etc/northname/secrets/tsig-northname-xfr on server, piped through
# by ./northname and never stored on the PC). Later runs reuse the copy in the same place here.
#
# Follows the server in use (SERVER_V4 in hosts.conf). After server has moved, running this again points every zone at
# the new one.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
case "$ROLE" in ns1|ns2) me=$ROLE ;; *) echo "This script is for ns1 and ns2, and this host is $ROLE" >&2; exit 1 ;; esac

PRIMARY_V4=$SERVER_V4
PRIMARY_V6=$SERVER_V6
ZONE=$SHOP_DOMAIN
CATALOG=catalog.northname.invalid
TSIG_NAME=northname-xfr
SECRETS=/etc/northname/secrets
DB=/var/lib/powerdns/pdns.sqlite3

sec "tsig secret"
install -d -m 755 -o root -g root /etc/northname
install -d -m 700 -o root -g root "$SECRETS"
piped=""
if [ ! -t 0 ]; then
  IFS= read -r -t 10 piped || true
  # Keep only base64 characters: drops CR/LF and the UTF-8 BOM that Windows PowerShell may add when piping.
  piped=$(printf '%s' "$piped" | LC_ALL=C tr -cd 'A-Za-z0-9+/=')
fi
if [ -n "$piped" ]; then
  if [ "${#piped}" -ne 44 ] || ! printf '%s' "$piped" | base64 -d >/dev/null 2>&1; then
    echo "ABORT: piped TSIG secret is not a 44-character base64 key (got ${#piped} characters)" >&2
    exit 1
  fi
  ( umask 077; printf '%s\n' "$piped" > "$SECRETS/tsig-$TSIG_NAME" )
  echo "received TSIG secret on stdin (saved, not printed)"
fi
[ -s "$SECRETS/tsig-$TSIG_NAME" ] || { echo "ABORT: no TSIG secret (pipe it in from server, see header)" >&2; exit 1; }
chmod 600 "$SECRETS/tsig-$TSIG_NAME"
tsig_secret=$(tr -d '\n' < "$SECRETS/tsig-$TSIG_NAME")

# Some providers' images run systemd-resolved, whose own listener holds port 53.
if systemctl is-active --quiet systemd-resolved; then
  sec "systemd-resolved"
  install -d -m 755 /etc/systemd/resolved.conf.d
  printf '# Managed by infra/scripts/06-powerdns-secondary.sh\n[Resolve]\nDNSStubListener=no\n' > /etc/systemd/resolved.conf.d/northname.conf
  ln -sfn /run/systemd/resolve/resolv.conf /etc/resolv.conf
  systemctl restart systemd-resolved
  echo "it no longer listens on port 53"
fi

sec "packages"
# Only what is missing: this also runs during a switch between servers, which must not depend on Debian's mirrors.
need=()
for p in pdns-server pdns-backend-sqlite3 sqlite3 bind9-dnsutils; do
  [ "$(dpkg-query -W -f='${db:Status-Status}' "$p" 2>/dev/null)" = installed ] || need+=("$p")
done
if [ ${#need[@]} -gt 0 ]; then
  apt-get update -q
  apt-get -q -y --no-install-recommends install "${need[@]}"
else
  echo "all there"
fi

sec "database"
if [ ! -s "$DB" ]; then
  # Match the base schema only, not the upgrade scripts (e.g. 4.3.0_to_4.7.0_schema.sqlite3.sql).
  schema=$(dpkg -L pdns-backend-sqlite3 | grep '/schema\.sqlite3\.sql$' | sed -n 1p)
  [ -n "$schema" ] || { echo "ABORT: base schema.sqlite3.sql not found in pdns-backend-sqlite3" >&2; exit 1; }
  install -d -m 755 -o pdns -g pdns /var/lib/powerdns
  sqlite3 "$DB" < "$schema"
  echo "created $DB from $schema"
fi
chown pdns:pdns "$DB"; chmod 640 "$DB"

sec "pdns config"
if [ -f /etc/powerdns/pdns.d/bind.conf ]; then
  mv /etc/powerdns/pdns.d/bind.conf /etc/powerdns/pdns.d/bind.conf.disabled
  echo "disabled Debian's default bind backend"
fi
conf_tmp=$(mktemp)
cat > "$conf_tmp" <<EOF
# Managed by infra/scripts/06-powerdns-secondary.sh ($me)
launch=gsqlite3
gsqlite3-database=$DB
gsqlite3-dnssec=yes

primary=no
secondary=yes
autosecondary=no
allow-unsigned-notify=no
allow-notify-from=$PRIMARY_V4/32${PRIMARY_V6:+, $PRIMARY_V6/128}

local-address=0.0.0.0, ::
local-port=53
disable-axfr=yes
api=no
webserver=no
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

sec "tsig key"
# Written through sqlite on stdin so the secret never appears in a process argument list.
# The autoprimary entries of P02 are removed: zones now come only from the catalog (P41).
sqlite3 "$DB" <<SQL
INSERT OR REPLACE INTO tsigkeys (name, algorithm, secret) VALUES ('$TSIG_NAME', 'hmac-sha256', '$tsig_secret');
DELETE FROM supermasters;
SQL
sqlite3 "$DB" "SELECT 'tsig key: ' || name || ' ' || algorithm FROM tsigkeys; SELECT 'autoprimary entries: ' || COUNT(*) FROM supermasters;"

sec "primary $PRIMARY_V4"
# Every zone here follows server. After server has moved, the zones that still follow its old address, the catalog's
# members included, are pointed at the new one and fetched again below.
moved=$(sqlite3 "$DB" "UPDATE domains SET master='$PRIMARY_V4' WHERE COALESCE(master, '') NOT IN ('', '$PRIMARY_V4'); SELECT changes();")
if [ "$moved" -gt 0 ]; then echo "$moved zone(s) now follow $PRIMARY_V4"; pdns_changed=1; else echo "every zone follows it"; fi

systemctl enable pdns >/dev/null 2>&1
if [ "$pdns_changed" = 1 ] || ! systemctl is-active --quiet pdns; then systemctl restart pdns; fi
sleep 2
systemctl is-active pdns

sec "zone $ZONE"
if ! grep -qxE "${ZONE//./\\.}\.?" <<< "$(pdnsutil list-all-zones)"; then
  pdnsutil create-secondary-zone "$ZONE" "$PRIMARY_V4" >/dev/null
  echo "created secondary zone $ZONE (primary $PRIMARY_V4)"
fi
if [ -z "$(pdnsutil get-meta "$ZONE" AXFR-MASTER-TSIG | grep -F "$TSIG_NAME" || true)" ]; then
  pdnsutil activate-tsig-key "$ZONE" "$TSIG_NAME" secondary >/dev/null
  echo "zone $ZONE transfers with TSIG $TSIG_NAME"
fi
pdns_control retrieve "$ZONE" >/dev/null 2>&1 || true

sec "catalog $CATALOG"
if ! grep -qxE "${CATALOG//./\\.}\.?" <<< "$(pdnsutil list-all-zones)"; then
  pdnsutil create-secondary-zone "$CATALOG" "$PRIMARY_V4" >/dev/null
  echo "created consumer zone $CATALOG (primary $PRIMARY_V4)"
fi
pdnsutil set-kind "$CATALOG" consumer >/dev/null
if [ -z "$(pdnsutil get-meta "$CATALOG" AXFR-MASTER-TSIG | grep -F "$TSIG_NAME" || true)" ]; then
  pdnsutil activate-tsig-key "$CATALOG" "$TSIG_NAME" secondary >/dev/null
  echo "zone $CATALOG transfers with TSIG $TSIG_NAME"
fi
pdns_control retrieve "$CATALOG" >/dev/null 2>&1 || true
if [ "$moved" -gt 0 ]; then
  for z in $(pdnsutil list-all-zones 2>/dev/null | grep -E '^[A-Za-z0-9.-]+$'); do pdns_control retrieve "$z" >/dev/null 2>&1 || true; done
fi

sec "verify"
# Wait for the transfer to land in the database, then make sure the zone is served:
# PowerDNS 4.9's zone cache only picks up new zones after its refresh (default 300s).
for i in $(seq 1 20); do
  if grep -qE '[[:space:]]SOA[[:space:]]' <<< "$(pdnsutil list-zone "$ZONE" 2>/dev/null)"; then break; fi
  sleep 3
done
if [ -z "$(dig +norec +short @127.0.0.1 "$ZONE" SOA)" ]; then
  echo "zone not served yet (zone cache): restarting pdns"
  systemctl restart pdns
  sleep 2
fi
dig +norec +noall +comments +answer @127.0.0.1 "$ZONE" SOA | grep -E 'flags:|SOA' || echo "zone not loaded yet"
dig +norec +short @127.0.0.1 "$ZONE" NS | sort | paste -sd' '
echo "PRESIGNED: $(pdnsutil get-meta "$ZONE" PRESIGNED | sed -n 2p)"
# Full output, not +short: +short prints only record data, so "RRSIG" would never appear.
echo "RRSIG on apex A: $(dig +dnssec +norec +noall +answer @127.0.0.1 "$ZONE" A | grep -c RRSIG || true)"
echo "AXFR refused locally (expect failed): $(grep -q SOA <<< "$(dig +noall +answer @127.0.0.1 "$ZONE" AXFR 2>&1)" && echo 'NOT REFUSED' || echo failed)"
for i in $(seq 1 10); do
  if grep -qE '[[:space:]]SOA[[:space:]]' <<< "$(pdnsutil list-zone "$CATALOG" 2>/dev/null)"; then break; fi
  sleep 3
done
echo "catalog $CATALOG: $(pdnsutil list-zone "$CATALOG" 2>/dev/null | grep -cE '[[:space:]]SOA[[:space:]]' || true) SOA, $(pdnsutil list-member-zones "$CATALOG" 2>/dev/null | grep -c . || true) member zone(s)"
ss -tulnp | grep -E 'pdns' | awk '{print $1, $5}' | sort -u | paste -sd' ' || true
echo "=== powerdns secondary done on $(hostname -f) ==="
