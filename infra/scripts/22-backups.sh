#!/usr/bin/env bash
#
# 22-backups.sh — off-site backups (P04) and the facts monitoring needs from root, on `server`.
#
# The app decides, root does the work. Every five minutes northname-backup.timer runs
# /srv/northname/bin/northname-backup, which asks the environment that owns the server (production once it runs the
# app, staging until then; App\Support\ServerRole) `artisan backup:next-task`. When there is work (the day's backup,
# the monthly restore check, a storage test, or a run staff asked for in Admin → System → Backups) it takes restic's
# settings from `artisan backup:restic-env` (Settings → Backups; they live only in that run's environment, never on
# disk), does the work and reports it with `artisan backup:report`. A failure is reported, not hidden: monitoring
# emails staff.
#
# A backup is what ./northname backup pulls to the PC, in the same layout (19 calls `northname-backup collect`), so
# 20-restore-backup.sh restores either: both app databases (ip_country_ranges as structure only), PowerDNS with the
# own domain's signing key, /etc/northname/secrets, both .env files with APP_KEY, each environment's storage/app,
# /etc/letsencrypt with its ACME account, and the push history (which has infra/ and docs/ too, so a backup alone can
# rebuild everything). restic encrypts it with the repository password before anything leaves the server, and forgets
# snapshots older than Settings → Backups → "Keep backups for".
#
# In standby (a new server, or one stopped for a move) the timer does nothing.
#
# A restore check restores the latest snapshot under /var/backups/northname, imports every database dump into a
# scratch database (restorecheck_*), compares its tables with the live database, clones the history bundle and looks
# production's release up in it, checks the .env files, the secrets and the DNSSEC key, runs `restic check`, then drops
# and deletes it all again.
#
# northname-facts.timer, every minute, writes /var/lib/northname/monitor/facts.json for the app's monitoring: the
# latest WireGuard handshake with node and the systemd units that failed. Nothing secret.
#
# Idempotent. The SFTP key (/etc/northname/backup/sftp_ed25519) is made once; its public half is registered with
# every environment that runs the app (`artisan backup:sftp-key`; one that takes the server over later is told by the
# timer), for Settings → Backups. The private key is never
# printed and never leaves the server.
#
# Without storage credentials:  /srv/northname/bin/northname-backup selftest
#   backs up to a throwaway local repository with a random password, checks the restore, and deletes everything.
#
# Run: ./northname run 22-backups.sh server
set -euo pipefail

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
[ "$ROLE" = server ] || { echo "This script is for server, and this host is $ROLE" >&2; exit 1; }

BIN=/srv/northname/bin
sec() { printf '\n--- %s ---\n' "$1"; }

sec "packages"
missing=()
for p in restic jq; do dpkg -s "$p" >/dev/null 2>&1 || missing+=("$p"); done
if [ ${#missing[@]} -gt 0 ]; then
  apt-get update -q >/dev/null
  DEBIAN_FRONTEND=noninteractive apt-get install -y -q "${missing[@]}" >/dev/null
  echo "installed: ${missing[*]}"
fi
restic version
jq --version

sec "directories"
install -d -m 755 -o root -g root "$BIN" /var/lib/northname /var/lib/northname/monitor
install -d -m 700 -o root -g root /etc/northname/backup /var/backups/northname /var/cache/northname /var/cache/northname/restic
echo "ok"

sec "SFTP key"
if [ ! -s /etc/northname/backup/sftp_ed25519 ]; then
  ssh-keygen -q -t ed25519 -N '' -C "northname-backup@server.$SHOP_DOMAIN" -f /etc/northname/backup/sftp_ed25519
  echo "made a new key"
else
  echo "kept the existing key"
fi
chmod 600 /etc/northname/backup/sftp_ed25519
ssh-keygen -l -f /etc/northname/backup/sftp_ed25519.pub

sec "$BIN/northname-backup"
cat > "$BIN/northname-backup.new" <<'SCRIPT'
#!/usr/bin/env bash
# northname-backup — off-site backups for Northname (P04), installed by infra/scripts/22-backups.sh. Root only.
#   northname-backup run          what the timer runs: ask the app for work, do it, report how it went
#   northname-backup key          show this server's public SFTP key, for the storage account, and tell the app
#   northname-backup collect DIR  gather what exists only on this server into DIR (19-collect-backup.sh uses it)
#   northname-backup selftest     back up to a throwaway local repository, check the restore, delete it all
# restic's password and the storage keys come from the app for one run, live only in that run's process, and are
# removed from any error text before it is reported or logged.
set -euo pipefail
umask 077

ROOT=/srv/northname
WORK=/var/backups/northname
SFTP_KEY=/etc/northname/backup/sftp_ed25519
SHOP_DOMAIN=$(. /etc/northname/hosts.conf && printf '%s' "$SHOP_DOMAIN")
HOST_TAG=server.$SHOP_DOMAIN
LOCK=/run/northname-backup.lock
export RESTIC_CACHE_DIR=/var/cache/northname/restic

RESTIC=(restic)
SCRATCH=()
NN_FACTS=/dev/null
ERRFILE=

log() { printf '%s\n' "$*" >&2; }
fact() { printf '%s\t%s\n' "$1" "$2" >> "$NN_FACTS"; }

owner_env() { if [ -f "$ROOT/production/current/artisan" ]; then echo production; else echo staging; fi; }

# artisan ENV ARGS...: as the environment's app user, with a fresh environment, so nothing of this script's reaches
# the app. setpriv rather than sudo: no PAM session in the journal every five minutes.
artisan() {
  local env="$1"
  shift
  setpriv --reuid="nn-$env" --regid="nn-$env" --init-groups --reset-env /usr/bin/php "$ROOT/$env/current/artisan" "$@"
}

# The app needs this server's public SFTP key for SFTP storage. An environment that has just taken the server over
# (production, once promoted) doesn't have it yet. Told once per key: 24 does it again after a restore.
register_key() {
  local env="$1" told="$SFTP_KEY.told-$1"
  if cmp -s "$SFTP_KEY.pub" "$told"; then return 0; fi
  artisan "$env" backup:sftp-key "$(cat "$SFTP_KEY.pub")" >/dev/null
  cp "$SFTP_KEY.pub" "$told"
}

# The push history is the pipeline's own. git does what a repository's settings say, which can be to start a program, so it
# never runs there as root (P51).
history_git() { setpriv --reuid=deploy --regid=deploy --init-groups --reset-env git -C "$ROOT/source" "$@"; }

table_count() { mariadb -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$1'"; }

server_facts() {
  echo "Collected: $(date -u '+%Y-%m-%d %H:%M UTC') by northname-backup"
  echo
  echo "## Hosts"
  (
    . /etc/northname/hosts.conf
    printf '%-7s %-16s %s\n' server "$SERVER_V4" "app, MariaDB, Redis, PowerDNS primary   $SERVER_V6"
    printf '%-7s %-16s %s\n' node "$NODE_V4" "Traficom EPP worker (its client key is not in this backup)   $NODE_V6"
    printf '%-7s %-16s %s\n' ns1 "$NS1_V4" "public secondary DNS   $NS1_V6"
    printf '%-7s %-16s %s\n' ns2 "$NS2_V4" "public secondary DNS   $NS2_V6"
  )
  echo
  echo "## Versions on server"
  php -v 2>/dev/null | sed -n 1p || true
  mariadb --version || true
  nginx -v 2>&1 || true
  restic version || true
  echo
  local db
  for db in northname_production northname_staging; do
    if [ "$(table_count "$db")" -gt 0 ]; then
      echo "## Row counts in $db"
      mariadb -N -B "$db" -e "SELECT 'settings', COUNT(*) FROM settings UNION ALL SELECT 'users', COUNT(*) FROM users
        UNION ALL SELECT 'domains', COUNT(*) FROM domains UNION ALL SELECT 'orders', COUNT(*) FROM orders
        UNION ALL SELECT 'tlds', COUNT(*) FROM tlds" 2>/dev/null || true
      echo
    fi
  done
  echo "## Systemd units"
  systemctl list-units --type=service --all --no-pager --no-legend --plain 'northname*' | awk '{print $1, $4}' || true
  systemctl list-timers --all --no-pager --no-legend 'northname*' | awk '{print $NF}' || true
  echo
  echo "## Installed tools"
  ls -1 "$ROOT/bin" 2>/dev/null || true
}

# collect DIR: everything that exists only on this server, in the layout 20 restores.
collect() {
  local out="${1:?collect needs a directory}" db env id
  rm -rf "$out"
  install -d -m 700 "$out" "$out/databases" "$out/dns" "$out/secrets" "$out/secrets/etc-northname" "$out/storage"

  # Every version of the code.
  history_git bundle create - --all 2>/dev/null > "$out/source-history.bundle"
  history_git log --pretty='%h  %ad  %s' --date=short > "$out/source-history.txt"
  # Which of them each environment runs, so a new server gets production's back and not the newest.
  for env in staging production; do
    if [ -f "$ROOT/$env/current/artisan" ]; then echo "$env=$(basename "$(readlink -f "$ROOT/$env/current")")"; fi
  done > "$out/releases.txt"

  # The databases. ip_country_ranges is 700 000 rows anyone can download again (18): its structure only.
  for db in northname_production northname_staging; do
    if [ "$(table_count "$db")" -eq 0 ]; then continue; fi
    mariadb-dump --single-transaction --routines --events --ignore-table="$db.ip_country_ranges" "$db" | gzip -6 > "$out/databases/$db.sql.gz"
    if [ -n "$(mariadb -N -B -e "SHOW TABLES FROM \`$db\` LIKE 'ip_country_ranges'")" ]; then
      mariadb-dump --single-transaction --no-data "$db" ip_country_ranges | gzip -6 > "$out/databases/$db.ip_country_ranges.structure.sql.gz"
    fi
  done
  mariadb-dump --single-transaction powerdns | gzip -6 > "$out/databases/powerdns.sql.gz"

  # The shop's own zone and its DNSSEC signing key: without the key a rebuilt server signs with a new one and the DS at
  # the registry has to be replaced and waited out.
  pdnsutil list-zone "$SHOP_DOMAIN" > "$out/dns/$SHOP_DOMAIN.zone" 2>/dev/null || true
  pdnsutil show-zone "$SHOP_DOMAIN" > "$out/dns/$SHOP_DOMAIN.keys.txt" 2>/dev/null || true
  for id in $(pdnsutil show-zone "$SHOP_DOMAIN" 2>/dev/null | grep -oP '^ID = \K[0-9]+' || true); do
    pdnsutil export-zone-key "$SHOP_DOMAIN" "$id" > "$out/dns/$SHOP_DOMAIN.key-$id.private" 2>/dev/null || true
  done

  # The secrets and APP_KEY: without APP_KEY every credential in `settings` is unreadable for ever.
  cp -a /etc/northname/secrets/. "$out/secrets/etc-northname/"
  for env in staging production; do
    if [ -f "$ROOT/$env/shared/.env" ]; then cp "$ROOT/$env/shared/.env" "$out/secrets/$env.env"; fi
    if [ -d "$ROOT/$env/shared/storage/app" ]; then cp -a "$ROOT/$env/shared/storage/app" "$out/storage/$env-app"; fi
  done
  # The whole tree in one file, ACME account and links included: restored as it is, it serves HTTPS at once and renews.
  if [ -d /etc/letsencrypt/live ]; then tar -czpf "$out/secrets/letsencrypt.tgz" -C /etc letsencrypt; fi

  server_facts > "$out/server-facts.txt"
}

# The repository, made on first use. Exit code 10 is restic's "no repository there", 12 a wrong password. restic goes on
# trying for a quarter of an hour when a storage gives no usable answer: right for a backup at night, too long for
# somebody waiting for a test, who may only have mistyped the address.
open_repository() {
  local err="$WORK/open.err" rc=0 patience=()
  if [ "$1" = storage_test ]; then patience=(timeout -k 5 60); fi
  "${patience[@]}" "${RESTIC[@]}" cat config > /dev/null 2> "$err" || rc=$?
  if [ "$rc" -eq 0 ]; then
    rm -f "$err"
    return 0
  fi
  if [ "$rc" -eq 124 ] || [ "$rc" -eq 137 ]; then
    log "The storage gave no usable answer within a minute. $(grep 'retrying after' "$err" | tail -n 1 | sed -E 's/^.*retrying after [^:]*: //')"
    rm -f "$err"
    return "$rc"
  fi
  if [ "$rc" -eq 10 ] || grep -q 'Is there a repository at the following location' "$err"; then
    rm -f "$err"
    log "No repository at the storage yet: creating one."
    "${RESTIC[@]}" init >&2
    fact repository created
    return 0
  fi
  cat "$err" >&2
  rm -f "$err"
  if [ "$rc" -eq 12 ]; then log "The repository password is wrong (Settings → Backups → Backup repository password)."; fi
  return "$rc"
}

backup() {
  local dir="$WORK/collect" summary dumps
  collect "$dir"
  dumps=$(find "$dir/databases" -name '*.sql.gz' ! -name '*.structure.sql.gz' | wc -l)
  summary=$("${RESTIC[@]}" backup --json --host "$HOST_TAG" --tag northname "$dir" | jq -c 'select(.message_type == "summary")' | tail -n1)
  rm -rf "$dir"
  if [ -z "$summary" ]; then
    log "restic finished without a summary."
    return 1
  fi
  fact snapshot "$(jq -r '.snapshot_id // empty' <<< "$summary")"
  fact bytes "$(jq -r '.total_bytes_processed // empty' <<< "$summary")"
  fact files "$(jq -r '.total_files_processed // empty' <<< "$summary")"
  fact added_bytes "$(jq -r '.data_added // 0' <<< "$summary")"
  fact databases "$dumps"
  "${RESTIC[@]}" forget --quiet --host "$HOST_TAG" --tag northname --keep-within "${NN_KEEP_DAYS:-30}d" --prune >&2
  fact snapshots_kept "$("${RESTIC[@]}" snapshots --json --host "$HOST_TAG" --tag northname | jq length)"
}

restore_check() {
  local dir="$WORK/restore-check" base dump name scratch structure restored live dbs=0 tables=0 commits release envs=0 secrets keys
  rm -rf "$dir"
  install -d -m 700 "$dir"
  "${RESTIC[@]}" restore latest --quiet --host "$HOST_TAG" --tag northname --target "$dir" >&2
  base="$dir$WORK/collect"
  if [ ! -d "$base/databases" ]; then
    log "The latest snapshot has no $WORK/collect/databases."
    return 1
  fi

  for dump in "$base"/databases/*.sql.gz; do
    name=$(basename "$dump" .sql.gz)
    case "$name" in *.structure) continue ;; esac
    scratch="restorecheck_$name"
    mariadb -e "DROP DATABASE IF EXISTS \`$scratch\`; CREATE DATABASE \`$scratch\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    SCRATCH+=("$scratch")
    gunzip -c "$dump" | mariadb "$scratch"
    structure="$base/databases/$name.ip_country_ranges.structure.sql.gz"
    if [ -f "$structure" ]; then gunzip -c "$structure" | mariadb "$scratch"; fi
    restored=$(table_count "$scratch")
    live=$(table_count "$name")
    log "$name: $restored tables restored ($live in the live database)"
    if [ "$restored" -eq 0 ]; then
      log "$name came back without tables."
      return 1
    fi
    fact "${name}_tables" "$restored"
    dbs=$((dbs + 1))
    tables=$((tables + restored))
    mariadb -e "DROP DATABASE \`$scratch\`"
  done
  if [ "$dbs" -eq 0 ]; then
    log "The backup holds no database dump."
    return 1
  fi
  fact databases "$dbs"
  fact tables "$tables"

  git -c init.defaultBranch=main clone -q --mirror "$base/source-history.bundle" "$dir/history.git"
  commits=$(git -C "$dir/history.git" rev-list --all --count)
  fact commits "$commits"
  # A new server builds production's release again from this history (rebuild.sh).
  release=$(sed -n 's/^production=//p' "$base/releases.txt" 2>/dev/null || true)
  if [ -n "$release" ] && ! git -C "$dir/history.git" cat-file -e "${release##*-}:web/artisan" 2>/dev/null; then
    log "Production runs $release, but the push history doesn't have it. Push the app again and promote that."
    return 1
  fi

  for env_file in "$base"/secrets/*.env; do
    [ -e "$env_file" ] || continue
    if ! grep -q '^APP_KEY=base64:' "$env_file"; then
      log "$(basename "$env_file") has no APP_KEY."
      return 1
    fi
    envs=$((envs + 1))
  done
  secrets=$(find "$base/secrets/etc-northname" -type f | wc -l)
  keys=$(find "$base/dns" -name '*.private' | wc -l)
  fact env_files "$envs"
  fact secrets "$secrets"
  fact dnssec_keys "$keys"
  if [ "$envs" -eq 0 ] || [ "$secrets" -eq 0 ] || [ "$keys" -eq 0 ]; then
    log "Missing from the backup: .env files $envs, secrets $secrets, DNSSEC keys $keys."
    return 1
  fi

  "${RESTIC[@]}" check --quiet >&2
  fact repository checked
  rm -rf "$dir"
}

storage_test() {
  fact snapshots "$("${RESTIC[@]}" snapshots --json --host "$HOST_TAG" --tag northname | jq length)"
}

drop_scratch() {
  local scratch
  for scratch in "${SCRATCH[@]}"; do mariadb -e "DROP DATABASE IF EXISTS \`$scratch\`" || true; done
  rm -rf "$WORK/collect" "$WORK/restore-check"
}

# usable FIELD VALUE PATTERN ALLOWED: the value ends up in the ssh command line restic runs, so anything unexpected stops
# here. The message names the field but never repeats the value: a password may have been typed into the wrong one.
usable() {
  if [[ "$2" =~ $3 ]]; then return 0; fi
  log "The $1 has characters this script refuses. It takes $4 (Settings → Backups)."
  return 1
}

# The storage settings for one run, from the app, into this process's environment only.
load_environment() {
  local text line key value
  text=$(artisan "$(owner_env)" backup:restic-env "$1")
  while IFS= read -r line; do
    key=${line%%=*}
    value=${line#*=}
    case "$key" in
      RESTIC_PASSWORD|RESTIC_REPOSITORY|AWS_ACCESS_KEY_ID|AWS_SECRET_ACCESS_KEY|AWS_DEFAULT_REGION|NN_KEEP_DAYS|NN_SFTP_HOST|NN_SFTP_PORT|NN_SFTP_USER|NN_SFTP_PATH|NN_SFTP_HOST_KEY)
        export "$key=$value" ;;
      '') ;;
      *) log "backup:restic-env sent a line this script doesn't know; ignored." ;;
    esac
  done <<< "$text"
  text=

  if [ -z "${RESTIC_PASSWORD:-}" ]; then
    log "No repository password came from the app."
    return 1
  fi
  if [[ ! "${NN_KEEP_DAYS:-30}" =~ ^[0-9]+$ ]]; then
    log "\"Keep backups for\" isn't a number of days."
    return 1
  fi

  if [ -n "${NN_SFTP_HOST:-}" ]; then
    # The form has the same rules (web/app/Settings/Groups/BackupSettings.php), and so do 27 and `northname`. Hosting
    # panels often name their SFTP users user@domain. Nothing may start with a dash: ssh would take it for an option.
    usable "SFTP host" "$NN_SFTP_HOST" '^[A-Za-z0-9][A-Za-z0-9.-]*$' 'letters, digits, dots and dashes' || return 1
    usable "SFTP username" "${NN_SFTP_USER:-}" '^[A-Za-z0-9._][A-Za-z0-9._@-]*$' 'letters, digits, dots, dashes, _ and @' || return 1
    usable "SFTP port" "${NN_SFTP_PORT:-}" '^[0-9]+$' 'a number' || return 1
    usable "SFTP path" "${NN_SFTP_PATH:-}" '^[A-Za-z0-9._/~][A-Za-z0-9._/~-]*$' 'letters, digits, dots, dashes, slashes, _ and ~' || return 1
    if [[ ! "${NN_SFTP_HOST_KEY:-}" =~ ^(ssh-|ecdsa-|sk-)[A-Za-z0-9@.-]+\ [A-Za-z0-9+/=]+$ ]]; then
      log "The SFTP server host key isn't one line like \"ssh-ed25519 AAAA…\" (Settings → Backups)."
      return 1
    fi
    if [ "$NN_SFTP_PORT" = 22 ]; then
      printf '%s %s\n' "$NN_SFTP_HOST" "$NN_SFTP_HOST_KEY" > "$WORK/sftp_known_hosts"
    else
      printf '[%s]:%s %s\n' "$NN_SFTP_HOST" "$NN_SFTP_PORT" "$NN_SFTP_HOST_KEY" > "$WORK/sftp_known_hosts"
    fi
    RESTIC+=(-o "sftp.command=ssh -i $SFTP_KEY -p $NN_SFTP_PORT -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$WORK/sftp_known_hosts -o ServerAliveInterval=30 $NN_SFTP_USER@$NN_SFTP_HOST -s sftp")
    export RESTIC_REPOSITORY="sftp:$NN_SFTP_USER@$NN_SFTP_HOST:$NN_SFTP_PATH"
  elif [ -n "${RESTIC_REPOSITORY:-}" ]; then
    # For some kinds of address restic starts another program, as root. What the app says may only be a place on the web (P51).
    usable "S3 endpoint or bucket" "$RESTIC_REPOSITORY" '^s3:https?://[A-Za-z0-9][A-Za-z0-9.-]*(:[0-9]+)?(/[A-Za-z0-9][A-Za-z0-9._-]*)+/?$' 'an address like https://s3.example.com, and a bucket of letters, digits, dots and dashes' || return 1
  fi

  if [ -z "${RESTIC_REPOSITORY:-}" ]; then
    log "No storage location came from the app."
    return 1
  fi
}

# Error text without the secrets of this run, whatever printed them.
clean_errors() {
  local text secret
  [ -n "$ERRFILE" ] && [ -f "$ERRFILE" ] || return 0
  text=$(cat "$ERRFILE")
  for secret in "${RESTIC_PASSWORD:-}" "${AWS_SECRET_ACCESS_KEY:-}" "${AWS_ACCESS_KEY_ID:-}"; do
    if [ ${#secret} -ge 4 ]; then text=${text//"$secret"/[redacted]}; fi
  done
  printf '%s\n' "$text" > "$ERRFILE"
}

finish_task() {
  local rc=$?
  drop_scratch
  clean_errors
  exit "$rc"
}

# _task ID KIND FACTS ERRORS: one run, in a process of its own, so its secrets end with it.
cmd_task() {
  local id="$1" kind="$2"
  NN_FACTS="$3"
  ERRFILE="$4"
  exec 2>> "$ERRFILE"
  trap finish_task EXIT
  load_environment "$id"
  open_repository "$kind"
  case "$kind" in
    backup) backup ;;
    restore_check) restore_check ;;
    storage_test) storage_test ;;
    *) log "Unknown kind of run: $kind"; return 2 ;;
  esac
}

cmd_run() {
  local env task id kind facts errors start rc snapshot bytes files details error
  exec 9> "$LOCK"
  if ! flock -n 9; then
    log "Another run is still busy."
    return 0
  fi

  env=$(owner_env)
  if [ ! -f "$ROOT/$env/current/artisan" ]; then return 0; fi
  register_key "$env"
  task=$(artisan "$env" backup:next-task)
  if [ "$task" = none ]; then return 0; fi
  read -r id kind <<< "$task"
  if [[ ! "$id" =~ ^[0-9]+$ ]] || [[ ! "$kind" =~ ^[a-z_]+$ ]]; then
    log "backup:next-task gave an answer this script doesn't understand."
    return 1
  fi

  log "Run $id ($kind) for $env"
  facts=$(mktemp "$WORK/facts.XXXXXX")
  errors=$(mktemp "$WORK/errors.XXXXXX")
  start=$(date +%s)
  set +e
  "$0" _task "$id" "$kind" "$facts" "$errors"
  rc=$?
  set -e

  if [ -s "$errors" ]; then cat "$errors" >&2; fi
  snapshot=$(awk -F '\t' '$1 == "snapshot" {print $2}' "$facts" | tail -n1)
  bytes=$(awk -F '\t' '$1 == "bytes" {print $2}' "$facts" | tail -n1)
  files=$(awk -F '\t' '$1 == "files" {print $2}' "$facts" | tail -n1)
  details=$(jq -Rnc '[inputs | select(length > 0) | split("\t") | select(.[0] | IN("snapshot", "bytes", "files") | not) | {(.[0]): (.[1] | tonumber? // .)}] | add // {}' < "$facts")

  if [ "$rc" -eq 0 ]; then
    artisan "$env" backup:report "$id" succeeded --snapshot="$snapshot" --bytes="$bytes" --files="$files" \
      --seconds="$(( $(date +%s) - start ))" --details="$details" >/dev/null
    log "Run $id succeeded."
  else
    error=$(grep -v '^[[:space:]]*$' "$errors" | tail -n 30 | tail -c 1800 || true)
    if [ -z "$error" ]; then error="northname-backup stopped with exit code $rc and said nothing."; fi
    artisan "$env" backup:report "$id" failed --seconds="$(( $(date +%s) - start ))" --details="$details" --error="$error" >/dev/null
    log "Run $id failed; reported."
  fi
  rm -f "$facts" "$errors"
}

cmd_key() {
  local env
  env=$(owner_env)
  if [ -f "$ROOT/$env/current/artisan" ]; then register_key "$env"; fi
  cat "$SFTP_KEY.pub"
}

SELFTEST_DIR=

cmd_selftest() {
  exec 9> "$LOCK"
  flock -w 600 9
  SELFTEST_DIR=$(mktemp -d "$WORK/selftest.XXXXXX")
  trap 'drop_scratch; rm -rf "$SELFTEST_DIR"' EXIT
  export RESTIC_REPOSITORY="$SELFTEST_DIR/repository"
  RESTIC_PASSWORD=$(head -c 32 /dev/urandom | base64 | tr -d '\n')
  export RESTIC_PASSWORD
  export RESTIC_CACHE_DIR="$SELFTEST_DIR/cache"
  NN_FACTS="$SELFTEST_DIR/facts"
  NN_KEEP_DAYS=30
  : > "$NN_FACTS"

  "${RESTIC[@]}" init > /dev/null
  backup
  restore_check
  echo "selftest passed: collected, backed up, restored and checked (throwaway repository, now deleted)"
  awk -F '\t' '$1 != "snapshot" {printf "  %-28s %s\n", $1, $2}' "$NN_FACTS"
}

case "${1:-run}" in
  run) cmd_run ;;
  key) cmd_key ;;
  _task) shift; cmd_task "$@" ;;
  collect) shift; collect "$@" ;;
  selftest) cmd_selftest ;;
  *) log "usage: northname-backup [run|key|collect DIR|selftest]"; exit 2 ;;
esac
SCRIPT
chmod 755 "$BIN/northname-backup.new"
bash -n "$BIN/northname-backup.new"
mv -f "$BIN/northname-backup.new" "$BIN/northname-backup"
echo "installed"

sec "$BIN/northname-facts"
cat > "$BIN/northname-facts.new" <<'SCRIPT'
#!/usr/bin/env bash
# northname-facts — what only root sees, for the app's monitoring (P04), installed by infra/scripts/22-backups.sh:
# the latest WireGuard handshake with node and the systemd units that failed. Nothing secret; world-readable.
set -euo pipefail

OUT=/var/lib/northname/monitor/facts.json
handshake=$(wg show wg-northname latest-handshakes 2>/dev/null | awk '{print $2}' | sort -n | tail -n1 || true)
[[ "$handshake" =~ ^[0-9]+$ ]] || handshake=null
units=$(systemctl list-units --state=failed --no-legend --plain 2>/dev/null | awk '{print $1}' \
  | grep -E '^[A-Za-z0-9@._:-]+$' | awk '{printf "%s\"%s\"", (NR > 1 ? "," : ""), $0}' || true)

tmp=$(mktemp "$OUT.XXXXXX")
printf '{"written_at":%s,"wireguard_handshake":%s,"failed_units":[%s]}\n' "$(date +%s)" "$handshake" "$units" > "$tmp"
chmod 644 "$tmp"
mv -f "$tmp" "$OUT"
SCRIPT
chmod 755 "$BIN/northname-facts.new"
bash -n "$BIN/northname-facts.new"
mv -f "$BIN/northname-facts.new" "$BIN/northname-facts"
echo "installed"

sec "systemd units"
cat > /etc/systemd/system/northname-backup.service <<'UNIT'
[Unit]
Description=Northname off-site backups: do what the app asks for (P04)
After=network-online.target mariadb.service
Wants=network-online.target
ConditionPathExists=!/etc/northname/standby

[Service]
Type=oneshot
ExecStart=/srv/northname/bin/northname-backup run
Nice=10
IOSchedulingClass=idle
# The app counts a run that hasn't reported back after 3 hours as stuck.
TimeoutStartSec=3h
UNIT

cat > /etc/systemd/system/northname-backup.timer <<'UNIT'
[Unit]
Description=Ask the Northname app for backup work every five minutes

[Timer]
OnCalendar=*:0/5
AccuracySec=30s

[Install]
WantedBy=timers.target
UNIT

cat > /etc/systemd/system/northname-facts.service <<'UNIT'
[Unit]
Description=Write what root sees for Northname's monitoring (P04)

[Service]
Type=oneshot
ExecStart=/srv/northname/bin/northname-facts
# Every minute: keep "Starting/Finished" out of the journal.
LogLevelMax=notice
UNIT

cat > /etc/systemd/system/northname-facts.timer <<'UNIT'
[Unit]
Description=Write Northname's monitoring facts every minute

[Timer]
OnCalendar=minutely
AccuracySec=10s

[Install]
WantedBy=timers.target
UNIT

systemctl daemon-reload
systemctl enable --now northname-backup.timer northname-facts.timer >/dev/null 2>&1
systemctl start northname-facts.service
echo "timers enabled"

sec "the SFTP key in Settings → Backups"
pub=$(cat /etc/northname/backup/sftp_ed25519.pub)
for env in production staging; do
  if [ -f "/srv/northname/$env/current/artisan" ]; then
    if grep -q '^backup:sftp-key ' <<< "$(sudo -n -H -u "nn-$env" /usr/bin/php "/srv/northname/$env/current/artisan" list --raw 2>/dev/null)"; then
      sudo -n -H -u "nn-$env" /usr/bin/php "/srv/northname/$env/current/artisan" backup:sftp-key "$pub" >/dev/null
      echo "$env: registered"
    else
      echo "$env: its release has no backup:sftp-key yet (push the P04 app first, then run this again)"
    fi
  else
    echo "$env: doesn't run the app"
  fi
done

sec "result"
cat /var/lib/northname/monitor/facts.json
systemctl list-timers --no-pager --no-legend northname-backup.timer northname-facts.timer | awk '{print $NF, "next:", $1, $2, $3}'
echo "=== 22-backups done on $(hostname -f) ==="
