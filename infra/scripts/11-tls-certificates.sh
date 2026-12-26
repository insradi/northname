#!/bin/bash
# P00 (HTTPS): Let's Encrypt certificates for the shop's domain, www and staging under it (server only).
# Idempotent: existing certificates are kept until they are due for renewal.
#
# Running it accepts Let's Encrypt's terms of service (https://letsencrypt.org/repository/). The ACME account carries
# ADMIN_EMAIL from hosts.conf, which isn't shared with the EFF (--no-eff-email). Renewal is automatic.
# The shop's DNS can be here (ns1 and ns2) or with somebody else, where its owner has made the records. Then the names that
# lead to this server get their certificates, and the others when this runs again.
# Validation: HTTP-01 via the webroot /var/www/letsencrypt, served on port 80 by the vhosts from 04-app-stack.sh.
# Renewal: certbot.timer; nginx is reloaded after each renewal.
# After this script, re-run 04-app-stack.sh so the vhosts switch to HTTPS.
set -euo pipefail

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
[ "$ROLE" = server ] || { echo "This script is for server, and this host is $ROLE" >&2; exit 1; }

WEBROOT=/var/www/letsencrypt
case "$SHOP_DOMAIN" in *.test) echo "this shop has no domain yet, so there is nothing to have a certificate for"; exit 0 ;; esac
[ -n "${ADMIN_EMAIL:-}" ] || { echo "infra/hosts.conf has no ADMIN_EMAIL: Let's Encrypt wants an address to write to" >&2; exit 1; }
NAMES="$SHOP_DOMAIN www.$SHOP_DOMAIN staging.$SHOP_DOMAIN"

# Certificates that came along with a backup (20) are kept and renew by themselves, so there is nothing to ask for.
fresh=yes
for c in "$SHOP_DOMAIN" "staging.$SHOP_DOMAIN"; do
  openssl x509 -checkend 2592000 -noout -in "/etc/letsencrypt/live/$c/cert.pem" >/dev/null 2>&1 || fresh=no
done
if [ "$fresh" = yes ]; then
  systemctl enable --now certbot.timer >/dev/null 2>&1
  certbot certificates 2>/dev/null | grep -E 'Certificate Name|Domains|Expiry Date' | sed 's/^ */  /'
  echo "both certificates are valid for more than 30 days; certbot.timer renews them"
  exit 0
fi

sec "DNS pre-check"
if [ -z "$NS1_V4" ]; then
  # Without nameservers of our own the public DNS decides. A name that leads elsewhere would only cost a failed try.
  ready=""
  for n in $NAMES; do
    a=$(dig @1.1.1.1 +short +time=3 +tries=2 "$n" A 2>/dev/null | grep -E '^[0-9.]+$' | tail -n 1 || true)
    if [ "$a" = "$SERVER_V4" ]; then ready="$ready $n"; echo "$n leads here"; else echo "$n leads to ${a:-nowhere}, not to $SERVER_V4: no certificate for it yet"; fi
  done
  NAMES=$ready
  if [ -z "$NAMES" ]; then echo "make A records for these names at your DNS provider, and run this again"; exit 0; fi
else
# The authoritative servers (ns1/ns2) must answer correctly. Public resolvers are shown for information only:
# right after a delegation change their caches can lag for hours.
for n in $NAMES; do
  for ns in "$NS1_V4" "$NS2_V4"; do
    a=$(dig @"$ns" +norec +short "$n" A | tail -n 1)
    aaaa=$(dig @"$ns" +norec +short "$n" AAAA | tail -n 1)
    [ "$a" = "$SERVER_V4" ] || { echo "ABORT: $ns says $n A is '$a', expected $SERVER_V4" >&2; exit 1; }
    [ "$aaaa" = "$SERVER_V6" ] || { echo "ABORT: $ns says $n AAAA is '$aaaa', expected $SERVER_V6" >&2; exit 1; }
  done
  echo "$n authoritative (ns1, ns2): A=$SERVER_V4 AAAA=$SERVER_V6"
  for r in 1.1.1.1 8.8.8.8 9.9.9.9; do
    printf '  public %-8s A=%s AAAA=%s\n' "$r" "$(dig @"$r" +short "$n" A | tail -n 1)" "$(dig @"$r" +short "$n" AAAA | tail -n 1)"
  done
done
caa=$(dig @"$NS1_V4" +norec +short "$SHOP_DOMAIN" CAA)
echo "CAA $SHOP_DOMAIN (authoritative): $caa"
[[ "$caa" == *letsencrypt.org* ]] || { echo "ABORT: CAA does not allow letsencrypt.org" >&2; exit 1; }
fi

sec "challenge path reachable over IPv4 and IPv6"
install -d -m 755 "$WEBROOT/.well-known/acme-challenge"
probe="northname-probe-$(date +%s)"
echo "$probe" > "$WEBROOT/.well-known/acme-challenge/$probe"
for n in $NAMES; do
  for ip in "$SERVER_V4" ${SERVER_V6:+"[$SERVER_V6]"}; do
    got=$(curl -s --max-time 10 --resolve "$n:80:${ip}" "http://$n/.well-known/acme-challenge/$probe" || true)
    if [ "$got" = "$probe" ]; then echo "$n via $ip: ok"; else echo "ABORT: $n via $ip did not serve the challenge file (got '$got')" >&2; rm -f "$WEBROOT/.well-known/acme-challenge/$probe"; exit 1; fi
  done
done
rm -f "$WEBROOT/.well-known/acme-challenge/$probe"

sec "certificates"
# issue <cert name> -d <name> [-d <name>...]
issue() {
  local name=$1; shift
  certbot certonly --webroot -w "$WEBROOT" --cert-name "$name" "$@" \
    --non-interactive --agree-tos --email "$ADMIN_EMAIL" --no-eff-email --keep-until-expiring \
    --deploy-hook "systemctl reload nginx" 2>&1 | tail -n 8
}
main=()
for n in "$SHOP_DOMAIN" "www.$SHOP_DOMAIN"; do case " $NAMES " in *" $n "*) main+=(-d "$n") ;; esac; done
case " $NAMES " in *" $SHOP_DOMAIN "*) issue "$SHOP_DOMAIN" "${main[@]}" ;; esac
case " $NAMES " in *" staging.$SHOP_DOMAIN "*) issue "staging.$SHOP_DOMAIN" -d "staging.$SHOP_DOMAIN" ;; esac

sec "renewal"
systemctl enable --now certbot.timer >/dev/null 2>&1
echo "certbot.timer: $(systemctl is-enabled certbot.timer), $(systemctl is-active certbot.timer)"
certbot certificates 2>/dev/null | grep -E 'Certificate Name|Domains|Expiry Date' | sed 's/^ */  /'
echo
echo "=== tls certificates done on $(hostname -f); now re-run 04-app-stack.sh to switch the vhosts to HTTPS ==="
