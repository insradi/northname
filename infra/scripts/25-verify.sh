#!/bin/bash
# 25-verify.sh: does this host do its job? For every role, at any time; changes nothing. After an installation or a move,
# ./northname runs it on all hosts. One line per check: OK, WARN or FAIL; exit code 1 when something fails.
set -uo pipefail

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }

fails=0
ok()   { printf 'OK    %s\n' "$*"; }
warn() { printf 'WARN  %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; fails=$((fails + 1)); }
# is <what> <actual> <expected>
is()   { if [ "$2" = "$3" ]; then ok "$1: $2"; else fail "$1: ${2:-nothing}, expected $3"; fi; }
units() { local u; for u in "$@"; do if systemctl is-active --quiet "$u"; then ok "$u runs"; else fail "$u isn't running"; fi; done; }
first() { grep -v '^;' | head -n1; }

local_v4=$(ip -4 route get 1.1.1.1 2>/dev/null | sed -nE 's/.* src ([0-9.]+).*/\1/p' | head -n1)
standby=no; [ -e /etc/northname/standby ] && standby=yes
echo "$ROLE at $MY_V4$([ "$SPARE" = yes ] && echo ' (spare)')$([ "$standby" = yes ] && echo ", in standby: $(cat /etc/northname/standby)")"

broken=$(systemctl list-units --state=failed --no-legend --plain | awk '{print $1}' | paste -sd' ' -)
if [ -z "$broken" ]; then ok "no failed services"; else fail "failed services: $broken"; fi
newest=$(ls /boot/vmlinuz-* 2>/dev/null | sed 's#.*/vmlinuz-##' | sort -V | tail -n1)
if [ -n "$newest" ] && [ "$newest" != "$(uname -r)" ]; then warn "a newer kernel waits for a restart: $newest is installed, $(uname -r) runs"
elif [ -f /var/run/reboot-required ]; then warn "an update waits for a restart"
else ok "no restart is waiting"; fi
if nft list table inet northname >/dev/null 2>&1 && systemctl is-enabled --quiet nftables; then ok "firewall loaded, and at boot"; else fail "the firewall isn't in place (03-firewall-apply.sh, then 03-firewall-confirm.sh)"; fi
password=$(sshd -T 2>/dev/null | awk '$1 == "passwordauthentication" {print $2}')
# Somebody whose provider hands out only a password: the installer leaves it on, or nobody could get in any more.
if [ "$password" = yes ] && [ ! -s /root/.ssh/authorized_keys ]; then warn "SSH lets people in with a password, because there is no key here yet. Put yours on it (ssh-copy-id), log in with it, and run: ./northname run 02-ssh.sh"
else is "SSH with a password" "$password" no; fi
# Root runs what is in these folders, so whoever could change a file there would be root the next time (P51).
loose=$(find /opt/northname /srv/northname/bin /usr/local/bin /usr/local/sbin /usr/local/lib -xdev \( -type f -o -type d \) \( ! -user root -o -perm -002 -o \( -perm -020 ! -group root ! -group staff \) \) 2>/dev/null)
if [ -z "$loose" ]; then ok "only root can change what root runs"; else fail "others can change what root runs: $(head -n 3 <<< "$loose" | paste -sd' ' -) ($(wc -l <<< "$loose") in all)"; fi
# Monitoring watches the disks of server and the service box; the others are only looked at here.
read -r full left <<< "$(df -h --output=pcent,avail / | tail -n1 | tr -d '%')"
if [ "$full" -ge 90 ]; then fail "the disk is $full % full ($left left)"; elif [ "$full" -ge 80 ]; then warn "the disk is $full % full ($left left)"; else ok "the disk is $full % full ($left left)"; fi

if [ "$ROLE" = server ]; then
  units nginx php8.4-fpm mariadb redis-server pdns
  for e in production staging; do
    [ -f "/srv/northname/$e/current/artisan" ] || { [ "$e" = production ] && ok "production runs the placeholder"; continue; }
    if [ "$standby" = yes ]; then
      systemctl is-active --quiet "northname-horizon@$e" && fail "$e: Horizon runs although this server is in standby" || ok "$e: Horizon waits"
      systemctl is-active --quiet "northname-schedule@$e.service" && fail "$e: the scheduler runs in standby" || ok "$e: the scheduler waits"
    else
      units "northname-horizon@$e.service" "northname-schedule@$e.timer"
    fi
    if out=$(cd "/srv/northname/$e/current" && runuser -u "nn-$e" -- /usr/bin/php artisan settings:check 2>&1); then ok "$e: $out"; else fail "$e: $out"; fi
    # A new server builds production's release again from the push history (rebuild.sh); staging gets a new push.
    release=$(basename "$(readlink -f "/srv/northname/$e/current")")
    if (cd / && runuser -u deploy -- git -C /srv/northname/source cat-file -e "${release##*-}:web/artisan" 2>/dev/null); then
      ok "$e runs $release, and the push history can build it again"
    elif [ "$e" = production ]; then
      fail "production runs $release, which the push history doesn't have: no backup could bring it back (push the app again and promote that)"
    else
      warn "staging runs $release, which the push history doesn't have: push the app again before promoting it"
    fi
    if [ "$(mariadb -N -e "SELECT EXISTS(SELECT 1 FROM northname_$e.ip_country_ranges)" 2>/dev/null)" = 1 ]; then ok "$e: country data is there"; else warn "$e: no country data for the fraud checks (/srv/northname/bin/northname-geoip-update)"; fi
  done
  case "$SHOP_DOMAIN" in *.test) named=no; ok "no domain yet: the shop answers at http://$MY_V4/ only" ;; *) named=yes ;; esac
  if [ "$named" = no ] && [ -f /srv/northname/staging/current/artisan ]; then
    is "the shop from inside" "$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $MY_V4" http://127.0.0.1/up)" 200
    is "the shop as a stranger" "$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $MY_V4" "http://$local_v4/up")" "$([ "$standby" = yes ] && echo 503 || echo 401)"
  fi
  for site in "$SHOP_DOMAIN" "staging.$SHOP_DOMAIN"; do
    [ "$named" = yes ] || continue
    if [ ! -s "/etc/letsencrypt/live/$site/fullchain.pem" ]; then warn "$site has no certificate yet (11-tls-certificates.sh)"; continue; fi
    if openssl x509 -checkend 1209600 -noout -in "/etc/letsencrypt/live/$site/cert.pem" >/dev/null; then ok "$site: certificate valid until $(openssl x509 -noout -enddate -in "/etc/letsencrypt/live/$site/cert.pem" | cut -d= -f2)"; else fail "$site: certificate has less than 14 days left"; fi
    is "$site from inside" "$(curl -s -o /dev/null -w '%{http_code}' --resolve "$site:443:127.0.0.1" "https://$site/up")" 200
    want=200; [ "$site" = "staging.$SHOP_DOMAIN" ] && want=401; [ "$standby" = yes ] && want=503
    is "$site as a visitor" "$(curl -s -o /dev/null -w '%{http_code}' --resolve "$site:443:$local_v4" "https://$site/up")" "$want"
  done
  serial=$(dig +norec +short @127.0.0.1 "$SHOP_DOMAIN" SOA | first | awk '{print $3}')
  if [ -n "$serial" ]; then ok "PowerDNS serves $SHOP_DOMAIN, serial $serial"; else fail "PowerDNS doesn't serve $SHOP_DOMAIN (05-powerdns-primary.sh)"; fi
  if [ "$SPARE" = no ]; then
    for address in "$NS1_V4" "$NS1_V6" "$NS2_V4" "$NS2_V6"; do
      [ -n "$address" ] || continue
      is "nameserver $address has serial" "$(dig +norec +short +time=3 +tries=2 @"$address" "$SHOP_DOMAIN" SOA 2>/dev/null | first | awk '{print $3}')" "$serial"
      is "nameserver $address sends visitors to" "$(dig +norec +short +time=3 +tries=2 @"$address" "$SHOP_DOMAIN" A 2>/dev/null | first)" "$SERVER_V4"
      is "nameserver $address sends mail to" "$(dig +norec +short +time=3 +tries=2 @"$address" "$SHOP_DOMAIN" MX 2>/dev/null | first)" "$([ -n "${BOX_V4:-}" ] && echo "10 mx1.$SHOP_DOMAIN." || echo "0 .")"
    done
    if [ -n "$NODE_V4" ]; then
      age=$(( $(date +%s) - $(wg show wg-northname latest-handshakes 2>/dev/null | awk '{print $2}' | sort -n | tail -n1 | grep . || echo 0) ))
      if [ "$age" -lt 200 ]; then ok "tunnel to node: last handshake $age s ago"; else fail "tunnel to node: no recent handshake (07-wireguard.sh)"; fi
    fi
    if [ -z "$NS1_V4" ]; then ok "no nameservers of their own: this server answers for its domains itself"; fi
    # What the rest of the world is told, from the registry down: one of its own nameservers is asked.
    registry=$(timeout 10 dig +short +time=3 +tries=2 "${SHOP_DOMAIN#*.}." NS 2>/dev/null | first)
    for n in $([ -z "$NS1_V4" ] || echo 1 2); do
      name=ns$n.$SHOP_DOMAIN; v4=NS${n}_V4
      glue=$(timeout 10 dig +norec +time=3 +tries=2 @"${registry:-a.fi}" "$SHOP_DOMAIN" NS 2>/dev/null | awk -v n="$name." '$1 == n && $4 == "A" {print $5}' | head -n1)
      if [ "$glue" = "${!v4}" ]; then ok "the registry sends the world to $name at $glue"; else warn "the registry says $name is ${glue:-unknown}, hosts.conf says ${!v4}: change the glue there"; fi
    done
    if [ -n "$NS1_V4" ]; then
      trust=$(timeout 20 delv "$SHOP_DOMAIN" SOA 2>&1 | grep -m1 -E '^; (fully validated|unsigned|.*resolution failed)' || true)
      if [ "$trust" = "; fully validated" ]; then ok "DNSSEC validates from the root"; else warn "DNSSEC: ${trust:-no answer} (delv $SHOP_DOMAIN SOA)"; fi
    fi
  fi
  is "node API refuses unsigned requests" "$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Accept: application/json' http://127.0.0.1:8082/internal/node/v1/heartbeat)" "$([ "$standby" = yes ] && [ -f /srv/northname/staging/shared/storage/framework/down ] && echo 503 || echo 401)"
  if [ "$standby" = no ] && [ -f /srv/northname/staging/current/artisan ]; then
    echo; echo "What the app's own monitoring says:"
    e=staging; [ -f /srv/northname/production/current/artisan ] && e=production
    (cd "/srv/northname/$e/current" && timeout 90 runuser -u "nn-$e" -- /usr/bin/php artisan monitor:check) | sed 's/^/  /'
  fi
fi

if [ "$ROLE" = node ]; then
  ping -c 2 -W 3 10.77.0.1 >/dev/null 2>&1 && ok "reaches server through the tunnel" || fail "server doesn't answer through the tunnel (07-wireguard.sh)"
  found=no
  for conf in /etc/northname/epp-worker/*.env; do
    [ -f "$conf" ] || continue
    found=yes; units "northname-epp-worker@$(basename "$conf" .env)"
  done
  [ "$found" = yes ] || fail "no worker is configured (08-epp-worker.sh)"
  # Its user may go to the registry, a resolver and server's API, and nowhere else (08).
  if runuser -u epp -- timeout 8 bash -c 'exec 3<>/dev/tcp/deb.debian.org/80' 2>/dev/null; then fail "the worker's user can connect anywhere (08-epp-worker.sh)"; else ok "the worker can't connect anywhere but to the registry and server"; fi
  open=$(ss -Hltn | awk '{print $4}' | grep -vE '^(127\.|\[::1\])' | grep -vE ':22$' | paste -sd' ' -)
  if [ -z "$open" ]; then ok "nothing but SSH listens"; else fail "also listening: $open"; fi
fi

if [ "$ROLE" = ns1 ] || [ "$ROLE" = ns2 ]; then
  units pdns
  for address in "$MY_V4" "$MY_V6"; do
    [ -n "$address" ] || continue
    [ -n "$(ip -o addr show to "$address" 2>/dev/null)" ] || address=$local_v4
    s=$(dig +norec +short +time=3 @"$address" "$SHOP_DOMAIN" SOA 2>/dev/null | first | awk '{print $3}')
    if [ -n "$s" ]; then ok "answers for $SHOP_DOMAIN at $address, serial $s"; else fail "doesn't answer for $SHOP_DOMAIN at $address"; fi
  done
  is "signatures served" "$(dig +dnssec +norec +noall +answer @"$local_v4" "$SHOP_DOMAIN" A | grep -c RRSIG)" 1
  others=$(sqlite3 /var/lib/powerdns/pdns.sqlite3 "SELECT COUNT(*) FROM domains WHERE COALESCE(master,'') NOT IN ('', '$SERVER_V4')")
  is "zones that follow another primary" "$others" 0
  ok "$(sqlite3 /var/lib/powerdns/pdns.sqlite3 "SELECT COUNT(*) FROM domains WHERE type='SLAVE'") zone(s) served"
  is "records given to anyone who asks for the whole zone" "$(dig +noall +answer +time=3 @"$local_v4" "$SHOP_DOMAIN" AXFR 2>/dev/null | grep -c SOA)" 0
fi

if [ "$ROLE" = box ]; then
  units nginx rspamd redis-server unbound northname-box.timer northname-watch.timer
  is "its own resolver says $SHOP_DOMAIN is at" "$(dig +short +time=4 +tries=2 @127.0.0.1 "$SHOP_DOMAIN" A 2>/dev/null | first)" "$SERVER_V4"
  if postfix status >/dev/null 2>&1; then ok "postfix runs"; else fail "postfix isn't running"; fi
  ping -c 2 -W 3 10.77.1.1 >/dev/null 2>&1 && ok "reaches server through its own tunnel" || fail "server doesn't answer through the box's tunnel (16-service-box-link.sh)"
  for port in 25 80 443; do
    if grep -qvE ' (127\.0\.0\.1|\[::1\]):' <<< "$(ss -Hltn "sport = :$port")"; then ok "listens on port $port"; else fail "nothing listens on port $port"; fi
  done
  state=$(northname-box status 2>&1 || true)
  version=$(sed -n 's/^configuration: //p' <<< "$state")
  if [ -n "$version" ] && [ "$version" != "none yet" ]; then ok "runs on configuration $version"; else fail "has no configuration yet (journalctl -u northname-box)"; fi
  problem=$(sed -n 's/^last problem: *//p' <<< "$state")
  if [ "$problem" = none ]; then ok "nothing is wrong with it"; else fail "last problem: ${problem:-unknown}"; fi
  ok "certificates: $(sed -n 's/^certificates: *//p' <<< "$state")"
  sed -n '3,$p' <<< "$state" | { grep -vE '^(certificates|forwarded):' || true; } | while read -r host state rest; do if [ "$state" = ok ]; then ok "$host has a certificate until $rest"; else warn "$host has no certificate: $state, $rest"; fi; done
  # From this host's own address, which gets no favours: mail for somebody else's domain must be refused, mail to the
  # shop taken, and an answer to a forwarded message sent back to whoever should get it.
  answers=$(timeout 60 bash -c '
    exec 3<>"/dev/tcp/$1/25" || exit 1
    say() { printf "%s\r\n" "$1" >&3; }
    hear() { while IFS= read -r -t 20 line <&3; do case "$line" in ???-*) ;; *) break ;; esac; done; }
    hear; say "EHLO box.$2"; hear; say "MAIL FROM:<check@$2>"; hear
    for to in someone@example.com "postmaster@$2" "forwarded@$2"; do say "RCPT TO:<$to>"; hear; printf "%s " "${line%% *}"; done; say QUIT' _ "$local_v4" "$SHOP_DOMAIN" 2>/dev/null || true)
  is "answers to mail for elsewhere, for the shop, and to a forwarded message" "${answers% }" "554 250 550"
  if [ -n "$(postconf -M nn-forward/unix 2>/dev/null)" ] && runuser -u nn-mail -- test -r /etc/northname/service-box/mail.env; then ok "mail.php forwards what comes in"; else fail "nothing forwards mail (15-service-box.sh)"; fi
  waiting=$(postqueue -j 2>/dev/null | grep -c . || true)
  if [ "$waiting" -lt 20 ]; then ok "$waiting message(s) waiting to go on"; else warn "$waiting messages waiting to go on (postqueue -p)"; fi
  settings=/var/lib/northname-box/live/watch/settings
  if [ -s "$settings" ]; then
    seen=$(timeout 120 runuser -u nn-watch -- bash /usr/local/lib/northname-box/watch.sh check "$settings" 2>&1); code=$?
    case "$code" in
      0) ok "sees the shop from outside: $(grep -c '^OK' <<< "$seen") things looked at" ;;
      1) while IFS= read -r line; do fail "seen from outside: ${line#WRONG  }"; done < <(grep '^WRONG' <<< "$seen") ;;
      *) warn "can't look at the shop from outside: $(tail -n1 <<< "$seen")" ;;
    esac
  else warn "nobody looks at the shop from outside: the admin has no SMTP connection or no address for monitoring alerts yet (Settings, Email)"; fi
fi

echo
if [ "$fails" -gt 0 ]; then echo "$fails check(s) failed on $ROLE"; exit 1; fi
echo "=== $ROLE does its job ==="
