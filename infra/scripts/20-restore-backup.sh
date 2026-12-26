#!/bin/bash
# 20-restore-backup.sh: server only. Puts back a backup of Northname that lies in /root/restore. ./northname puts
# it there, from a folder ./northname backup made on the PC or from off-site storage (27-fetch-offsite.sh), and runs this
# at the right moments. Idempotent.
#
# On a live server it never overwrites anything: every part checks first and says what it did, or why not. A server in
# standby (new, or stopped by 23-standby.sh) only holds a copy, so there the backup replaces the databases, the zones,
# the stored files and the certificates, and its pushes join the history. That is how the last data moves over at the
# switch.
#
# Parts, each done as soon as what it needs exists. Run it BEFORE 04, again AFTER 04, and it has done everything:
#   secrets  /etc/northname/secrets. Before 04, so 04, 05 and 13 reuse the old passwords and keys instead of making
#            new ones. A secret that already exists with a different value is never replaced.
#   tls      /etc/letsencrypt with its ACME account, so HTTPS works before DNS points here and renewals carry on.
#            Before 04, which then sets the sites up with HTTPS. Backups made before 2026-12-22 lack it: use 11.
#   env      /srv/northname/<env>/shared/.env, after 04. The old APP_KEY is the only key that decrypts the integration
#            credentials in the `settings` table.
#   app db   northname_staging and northname_production (when the backup has it). A backup has only the structure of
#            ip_country_ranges; /srv/northname/bin/northname-geoip-update (18) fills it, and what it put there stays when
#            a later backup replaces the rest.
#   storage  each environment's storage/app, after 04.
#   dns db   powerdns; run 05 after it. The dump holds the shop's own zone AND its DNSSEC signing key, so the DS at
#            Traficom stays valid. Don't also `pdnsutil import-zone-key` the backup's .private file: that would add the
#            same key a second time. It is only compared with the restored key.
#   history  /srv/northname/source from source-history.bundle, before 10 (which would start an empty repository).
#
# Not restored, on purpose: node's EPP client key (it never left node: 14 makes a new one, and its certificate must be
# uploaded to Traficom), the WireGuard keys (07 makes new ones) and Redis (cache, sessions and queues only).
#
# Once every part is restored it deletes /root/restore, which holds secrets in the clear. Nothing secret is printed.
set -euo pipefail

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
[ "$ROLE" = server ] || { echo "This script is for server, and this host is $ROLE" >&2; exit 1; }

IN=/root/restore
ROOT=/srv/northname
SECRETS=/etc/northname/secrets
ENVS="production staging"
[ -d "$IN" ] || { echo "Nothing to restore: $IN is missing (./northname puts the backup there)" >&2; exit 1; }

# A host that never ran 04 is new: nothing on it can be live.
standby=no
if [ -e /etc/northname/standby ] || [ ! -e "$ROOT" ]; then standby=yes; fi
if [ "$standby" = yes ]; then echo "in standby: the backup replaces what is here"; else echo "live server: nothing that exists is overwritten"; fi

pending=()   # parts waiting for a later step
problems=()  # parts refused because live data is in the way

mariadb_up() { command -v mariadb >/dev/null 2>&1 && mariadb -N -e 'SELECT 1' >/dev/null 2>&1; }
tables_in() { mariadb -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$1'"; }
appkey() { grep -m1 -E '^APP_KEY=' "$1" 2>/dev/null || true; }
# empty_db <name>: gone and made again; the grants on it stay.
empty_db() { mariadb -e "DROP DATABASE IF EXISTS \`$1\`; CREATE DATABASE \`$1\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"; }
# empty_app_db <name>: every table goes except the country data, which no backup holds.
empty_app_db() {
  { echo 'SET FOREIGN_KEY_CHECKS=0;'
    mariadb -N -e "SELECT CONCAT('DROP TABLE \`', table_name, '\`;') FROM information_schema.tables
      WHERE table_schema='$1' AND table_type='BASE TABLE' AND table_name<>'ip_country_ranges'"
  } | mariadb "$1"
}

sec "secrets ($SECRETS)"
if [ -d "$IN/secrets/etc-northname" ]; then
  install -d -m 755 -o root -g root /etc/northname
  if getent group deploy >/dev/null; then install -d -m 750 -o root -g deploy "$SECRETS"; else install -d -m 700 -o root -g root "$SECRETS"; fi
  for f in "$IN"/secrets/etc-northname/*; do
    name=$(basename "$f")
    [[ "$name" =~ ^[a-z0-9-]+$ ]] || { echo "skipped unexpected file: $name"; continue; }
    t="$SECRETS/$name"
    if [ ! -s "$t" ]; then
      install -m 600 -o root -g root "$f" "$t"
      echo "$name: restored"
    elif cmp -s "$f" "$t"; then
      echo "$name: already restored"
    else
      echo "$name: a DIFFERENT value already exists; kept it (a script made a new one before this ran?)"
      problems+=("secret $name")
    fi
    # Same rule as 04: CI (running as deploy) reads the test database password.
    if [ "$name" = mariadb-ci ] && getent group deploy >/dev/null; then chown root:deploy "$t"; chmod 640 "$t"; fi
  done
else
  echo "none in the backup"
fi

sec "TLS certificates (/etc/letsencrypt)"
if [ ! -f "$IN/secrets/letsencrypt.tgz" ]; then
  echo "none in the backup: run 11-tls-certificates.sh once DNS points here"
elif [ "$standby" = no ] && compgen -G '/etc/letsencrypt/live/*/fullchain.pem' >/dev/null; then
  echo "this server has certificates; not touched"
else
  rm -rf /etc/letsencrypt
  tar -xzpf "$IN/secrets/letsencrypt.tgz" -C /etc
  for c in /etc/letsencrypt/live/*/fullchain.pem; do echo "$(basename "$(dirname "$c")"): $(openssl x509 -noout -enddate -in "$c")"; done
  if systemctl is-active --quiet nginx 2>/dev/null; then systemctl reload nginx; fi
fi

sec ".env files"
for e in $ENVS; do
  src="$IN/secrets/$e.env"; dst="$ROOT/$e/shared/.env"
  if [ ! -f "$src" ]; then echo "$e: none in the backup"; continue; fi
  if ! id "nn-$e" >/dev/null 2>&1 || [ ! -d "$ROOT/$e/shared" ]; then
    echo "$e: waiting for 04-app-stack.sh"; pending+=("$e .env"); continue
  fi
  if [ -f "$dst" ] && [ -n "$(appkey "$src")" ] && [ "$(appkey "$src")" = "$(appkey "$dst")" ]; then
    echo "$e: already restored (same APP_KEY)"; continue
  fi
  cur=$(readlink -f "$ROOT/$e/current" 2>/dev/null || true)
  if [ "$standby" = no ] && [ -n "$cur" ] && [ -f "$cur/artisan" ]; then
    echo "$e: already runs release $(basename "$cur") with another APP_KEY; not replaced"; problems+=("$e .env"); continue
  fi
  install -m 640 -o deploy -g "nn-$e" "$src" "$dst"
  echo "$e: restored (the backup's APP_KEY and bootstrap values)"
done

for db in northname_staging northname_production; do
  sec "app database ($db)"
  dump="$IN/databases/$db.sql.gz"
  # The structure of ip_country_ranges; backups made before P04 named it without the database.
  structure="$IN/databases/$db.ip_country_ranges.structure.sql.gz"
  if [ ! -f "$structure" ] && [ "$db" = northname_staging ]; then structure="$IN/databases/ip_country_ranges.structure.sql.gz"; fi
  if [ ! -f "$dump" ]; then
    echo "none in the backup"
  elif ! mariadb_up || [ -z "$(mariadb -N -e "SHOW DATABASES LIKE '$db'")" ]; then
    echo "waiting for 04-app-stack.sh (MariaDB and the database)"; pending+=("$db")
  else
    n=$(tables_in "$db")
    if [ "$n" -gt 0 ] && [ "$standby" = no ]; then
      echo "already has $n tables; not touched"
    else
      if [ "$n" -gt 0 ]; then empty_app_db "$db"; echo "replacing the copy that was here ($n tables)"; fi
      if ! gunzip -c "$dump" | mariadb "$db"; then
        echo "RESTORE FAILED part-way: drop the tables in $db before running this again" >&2; exit 1
      fi
      if [ -f "$structure" ] && [ -z "$(mariadb -N -e "SHOW TABLES FROM \`$db\` LIKE 'ip_country_ranges'")" ]; then gunzip -c "$structure" | mariadb "$db"; fi
      echo "restored: $(tables_in "$db") tables"
    fi
    mariadb -N "$db" -e "SELECT 'settings', COUNT(*) FROM settings UNION ALL SELECT 'tlds', COUNT(*) FROM tlds
      UNION ALL SELECT 'tld_costs', COUNT(*) FROM tld_costs UNION ALL SELECT 'users', COUNT(*) FROM users
      UNION ALL SELECT 'domains', COUNT(*) FROM domains UNION ALL SELECT 'orders', COUNT(*) FROM orders" 2>/dev/null \
      | awk '{printf "  %-10s %s rows\n", $1, $2}' || true
  fi
done

# What Redis remembers (cached settings, sessions) belongs to the data that was just replaced.
if [ "$standby" = yes ] && systemctl is-active --quiet redis-server 2>/dev/null && [ -s "$SECRETS/redis" ]; then
  REDISCLI_AUTH=$(tr -d '\n' < "$SECRETS/redis") redis-cli FLUSHALL >/dev/null && echo "redis emptied"
fi

sec "storage/app"
for e in $ENVS; do
  src="$IN/storage/$e-app"
  dst="$ROOT/$e/shared/storage/app"
  if [ ! -d "$src" ]; then echo "$e: none in the backup"; continue; fi
  if ! id "nn-$e" >/dev/null 2>&1 || [ ! -d "$dst" ]; then
    echo "$e: waiting for 04-app-stack.sh"; pending+=("$e storage"); continue
  fi
  if [ -n "$(find "$dst" -type f -print -quit)" ]; then
    if [ "$standby" = no ]; then echo "$e: already has files; not touched"; continue; fi
    find "$dst" -mindepth 1 -delete
  fi
  cp -r "$src/." "$dst/"
  find "$dst" -mindepth 1 -exec chown "nn-$e:nn-$e" {} +
  find "$dst" -mindepth 1 -type d -exec chmod 2775 {} +
  echo "$e: restored $(find "$dst" -type f | wc -l) file(s)"
done

sec "dns database (powerdns)"
dump="$IN/databases/powerdns.sql.gz"
if [ ! -f "$dump" ]; then
  echo "none in the backup"
elif ! mariadb_up; then
  echo "waiting for 04-app-stack.sh (MariaDB)"; pending+=("powerdns")
else
  mariadb -e "CREATE DATABASE IF NOT EXISTS powerdns CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
  zones=0
  if [ -n "$(mariadb -N -e "SHOW TABLES FROM powerdns LIKE 'domains'")" ]; then zones=$(mariadb -N -e "SELECT COUNT(*) FROM powerdns.domains"); fi
  if [ "$zones" -gt 0 ] && [ "$standby" = no ]; then
    echo "already has $zones zone(s); not touched"
  else
    running=no
    if systemctl is-active --quiet pdns 2>/dev/null; then running=yes; systemctl stop pdns; fi
    if [ "$(tables_in powerdns)" -gt 0 ]; then empty_db powerdns; echo "replacing the copy that was here ($zones zones)"; fi
    if ! gunzip -c "$dump" | mariadb powerdns; then
      echo "RESTORE FAILED part-way: drop the tables in powerdns before running this again" >&2; exit 1
    fi
    echo "restored zones: $(mariadb -N -e "SELECT GROUP_CONCAT(name) FROM powerdns.domains")"
    if [ "$running" = yes ]; then systemctl start pdns; echo "pdns started again; now run 05-powerdns-primary.sh"; fi
  fi
  # The zone's signing keys must be exactly the backup's, or the DS published at Traficom no longer matches.
  # Compared inside the shell; no key material is printed.
  keys_db=$(mariadb -N -B --raw -e "SELECT c.content FROM powerdns.cryptokeys c JOIN powerdns.domains d ON d.id = c.domain_id
    WHERE d.name = '$SHOP_DOMAIN'" | grep '^PrivateKey:' | tr -d ' \r' | sort || true)
  keys_backup=$(cat "$IN/dns/$SHOP_DOMAIN".key-*.private 2>/dev/null | grep '^PrivateKey:' | tr -d ' \r' | sort || true)
  if [ -z "$keys_backup" ]; then
    echo "no key file in the backup to compare with"
  elif [ "$keys_db" = "$keys_backup" ]; then
    echo "DNSSEC signing key(s): identical to the backup ($(printf '%s\n' "$keys_db" | grep -c .) key)"
  else
    echo "DNSSEC signing keys DIFFER from the backup (in database: $(printf '%s\n' "$keys_db" | grep -c . || true))"
    problems+=("powerdns signing key")
  fi
fi

sec "releases"
# rebuild.sh (10) makes production's again from the push history; ./northname reads its name here.
if [ -f "$IN/releases.txt" ]; then
  install -m 644 -o root -g root "$IN/releases.txt" /etc/northname/releases-restored
  sed 's/^/ran /' /etc/northname/releases-restored
else
  echo "the backup doesn't say which ones ran"
fi

sec "push history ($ROOT/source)"
bundle="$IN/source-history.bundle"
src_git() { sudo -H -u deploy git -C "$ROOT/source" -c user.name='Northname push' -c user.email="deploy@server.$SHOP_DOMAIN" "$@"; }
# When the latest push of this part of the project was, on this side.
pushed_at() { local at; at=$(src_git log -1 --format=%ct "$1" -- "$2"); echo "${at:-0}"; }
# join_history <bundle>: the pushes to the old server and those to this one while it was being built all stay. The
# release this server runs came from a push here: once promoted, only its commit can build it again (rebuild.sh).
# Every part of the project keeps its newest version.
join_history() {
  local part
  # What a push that was broken off left behind.
  src_git reset -q --hard main
  src_git fetch -q "$1" '+refs/heads/main:refs/heads/from-backup'
  if src_git merge-base --is-ancestor from-backup main; then
    echo "the backup has no push that isn't here"
  elif src_git merge-base --is-ancestor main from-backup; then
    src_git merge -q --ff-only from-backup
    echo "added the backup's newer pushes"
  else
    src_git merge -q -s ours --allow-unrelated-histories -m "setup: the pushes to the old server and to this one" from-backup
    for part in $(src_git ls-tree --name-only from-backup); do
      if [ "$(pushed_at from-backup "$part")" -gt "$(pushed_at HEAD^1 "$part")" ]; then
        src_git restore --source=from-backup --staged --worktree -- "$part"
        echo "$part: the backup's is newer"
      fi
    done
    src_git commit -q --amend --no-edit
    echo "joined the pushes to the old server and to this one"
  fi
  src_git branch -q -D from-backup
}
if [ ! -f "$bundle" ]; then
  echo "none in the backup"
elif ! id deploy >/dev/null 2>&1 || [ ! -d "$ROOT/source" ] || ! command -v git >/dev/null 2>&1; then
  echo "waiting for 04-app-stack.sh (deploy user, $ROOT/source, git)"; pending+=("source history")
elif [ -d "$ROOT/source/.git" ] && [ "$standby" = no ]; then
  echo "already a repository with $(src_git rev-list --count HEAD 2>/dev/null || echo 0) commits; not touched"
elif [ ! -d "$ROOT/source/.git" ] && [ -n "$(ls -A "$ROOT/source")" ]; then
  echo "$ROOT/source has files but no repository; not touched"; problems+=("source history")
else
  tmpd=$(mktemp -d)
  chmod 755 "$tmpd"
  install -m 644 "$bundle" "$tmpd/source-history.bundle"
  if [ -d "$ROOT/source/.git" ] && src_git rev-parse -q --verify refs/heads/main >/dev/null; then
    join_history "$tmpd/source-history.bundle"
  else
    # 10 may have started an empty one.
    find "$ROOT/source" -mindepth 1 -delete
    # -c init.defaultBranch: 10 sets deploy's git defaults later; without it git prints a hint about "master".
    sudo -H -u deploy git -c init.defaultBranch=main clone -q --branch main "$tmpd/source-history.bundle" "$ROOT/source"
    src_git remote remove origin
  fi
  rm -rf "$tmpd"
  echo "$(src_git rev-list --count HEAD) commits; last: $(src_git log -1 --format='%h %ad %s' --date=short)"
fi

sec "result"
if [ ${#problems[@]} -gt 0 ]; then
  printf 'NOT restored: %s\n' "${problems[@]}"
  echo "$IN kept"
  exit 1
fi
if [ ${#pending[@]} -gt 0 ]; then
  echo "waiting: ${pending[*]}. Run this again after the step named above; $IN is kept until then."
else
  rm -rf "$IN"
  echo "everything is restored; deleted $IN (it held secrets in the clear)"
fi
echo "=== restore done on $(hostname -f) ==="
