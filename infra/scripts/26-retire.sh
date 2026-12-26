#!/bin/bash
# 26-retire.sh: wipes a host that has been replaced, before its server is cancelled at the provider. NOT REVERSIBLE.
# ./northname runs it, asks first, and pipes the confirmation in: "RETIRE <this host's IPv4>".
#
# It refuses unless hosts.conf calls this host the spare, and a server must also be closed (23-standby.sh). It stops
# everything Northname runs, overwrites and deletes every key and password, and deletes the databases, releases,
# certificates and logs. A provider's disk may keep old blocks: cancelling the server is what finally removes them.
set -euo pipefail

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname" >&2; exit 1; }
[ "$SPARE" = yes ] || { echo "REFUSED: hosts.conf says this host is the $ROLE in use, not a spare" >&2; exit 1; }
if [ "$ROLE" = server ] && [ ! -e /etc/northname/standby ]; then echo "REFUSED: this server is still live (23-standby.sh closes it)" >&2; exit 1; fi
IFS= read -r -t 30 word || true
word=$(printf '%s' "${word:-}" | LC_ALL=C tr -cd 'A-Z0-9. ')
[ "$word" = "RETIRE $MY_V4" ] || { echo "REFUSED: not confirmed" >&2; exit 1; }

sec "stopping"
# A host without any of these units makes systemctl fail, which is fine here.
{ systemctl list-unit-files --no-legend 'northname-*' 'wg-quick@*' 2>/dev/null || true; } | awk '{print $1}' | while read -r unit; do systemctl disable --now "$unit" >/dev/null 2>&1 || true; done
for unit in $(systemctl list-units --all --plain --no-legend 'northname-*' 'wg-quick@*' | awk '{print $1}') nginx php8.4-fpm redis-server mariadb pdns certbot.timer postfix rspamd unbound; do
  systemctl disable --now "$unit" >/dev/null 2>&1 || true
done
echo "done"

sec "keys and passwords"
# hosts.conf and the standby marker stay, so that a wipe that was cut off can be run again.
count=0
while IFS= read -r file; do shred -u -- "$file" 2>/dev/null || rm -f -- "$file"; count=$((count + 1)); done < <(
  find /etc/northname /etc/wireguard /etc/letsencrypt /etc/powerdns /var/lib/northname /var/lib/northname-box /var/spool/postfix /etc/redis /etc/nginx/northname-staging.htpasswd \
    /srv/northname/production/shared/.env /srv/northname/staging/shared/.env -type f ! -path /etc/northname/hosts.conf ! -path /etc/northname/standby 2>/dev/null || true
)
echo "$count file(s) overwritten and deleted"

sec "data"
rm -rf /srv/northname /var/lib/mysql /var/lib/redis /var/lib/powerdns /var/lib/northname /var/lib/northname-box /var/backups/northname /var/cache/northname \
  /var/spool/postfix /var/lib/rspamd /var/log/rspamd \
  /opt/northname /etc/letsencrypt /root/restore /root/northname-backup* /root/northname-collect.* /root/incoming /home/deploy/incoming \
  /var/log/nginx /var/log/mysql /var/log/letsencrypt
# Tools keep caches in /tmp that hold what they were started with (PHPStan: the test database's password).
find /tmp /var/tmp /root/.cache /home/deploy/.cache -mindepth 1 -maxdepth 1 ! -name 'systemd-private-*' -exec rm -rf {} + 2>/dev/null || true
journalctl --rotate >/dev/null 2>&1 || true
journalctl --vacuum-time=1s >/dev/null 2>&1 || true
echo "databases, releases, certificates and logs deleted"

echo "=== $ROLE at $MY_V4 is retired. Now cancel it at the provider. ==="
