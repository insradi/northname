#!/bin/bash
# 27-fetch-offsite.sh: server only, new or in standby. Fetches the latest off-site backup (22-backups.sh) into
# /root/restore, where 20-restore-backup.sh takes it from. Run before 04.
#
# ./northname asks for the storage and pipes it in, one KEY=value per line. The password and keys live in this
# process only: they are never written down, printed or logged.
#   RESTIC_PASSWORD                                          the backup repository password (recovery kit)
#   RESTIC_REPOSITORY, AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY, AWS_DEFAULT_REGION      S3-compatible storage
#   NN_SFTP_HOST, NN_SFTP_PORT, NN_SFTP_USER, NN_SFTP_PATH, NN_SFTP_HOST_KEY             SFTP storage
#
# With the line KEY_ONLY=1 it only prints this server's public SFTP key, to add at the storage first.
set -euo pipefail
umask 077

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname" >&2; exit 1; }
[ "$ROLE" = server ] || { echo "This script is for server, and this host is $ROLE" >&2; exit 1; }
if [ -e /srv/northname ] && [ ! -e /etc/northname/standby ]; then echo "REFUSED: this server is live" >&2; exit 1; fi

KEY=/etc/northname/backup/sftp_ed25519
IN=/root/restore
key_only=
while IFS= read -r -t 20 line; do
  line=${line%$'\r'}; line=${line#$'\xef\xbb\xbf'}
  name=${line%%=*}
  case "$name" in
    RESTIC_PASSWORD|RESTIC_REPOSITORY|AWS_ACCESS_KEY_ID|AWS_SECRET_ACCESS_KEY|AWS_DEFAULT_REGION|NN_SFTP_HOST|NN_SFTP_PORT|NN_SFTP_USER|NN_SFTP_PATH|NN_SFTP_HOST_KEY)
      export "$name=${line#*=}" ;;
    KEY_ONLY) key_only=1 ;;
    END) break ;;
  esac
done || true

if ! command -v restic >/dev/null 2>&1 || ! command -v jq >/dev/null 2>&1; then
  apt-get update -q >/dev/null
  DEBIAN_FRONTEND=noninteractive apt-get install -y -q restic jq openssh-client >/dev/null
fi
install -d -m 700 /etc/northname/backup
if [ ! -s "$KEY" ]; then ssh-keygen -q -t ed25519 -N '' -C "northname-backup@server.$SHOP_DOMAIN" -f "$KEY"; fi
if [ -n "$key_only" ]; then echo "SFTP_KEY=$(cat "$KEY.pub")"; exit 0; fi

[ -n "${RESTIC_PASSWORD:-}" ] || { echo "No repository password came in" >&2; exit 1; }
restic=(restic)
if [ -n "${NN_SFTP_HOST:-}" ]; then
  # Checked, because they end up in the ssh command line restic runs: the same rules as in 22.
  usable() { if [[ "$2" =~ $3 ]]; then return 0; fi; echo "The $1 isn't usable: it takes $4" >&2; exit 1; }
  usable "SFTP host" "$NN_SFTP_HOST" '^[A-Za-z0-9][A-Za-z0-9.-]*$' 'letters, digits, dots and dashes'
  usable "SFTP username" "${NN_SFTP_USER:-}" '^[A-Za-z0-9._][A-Za-z0-9._@-]*$' 'letters, digits, dots, dashes, _ and @'
  usable "SFTP port" "${NN_SFTP_PORT:-22}" '^[0-9]+$' 'a number'
  usable "SFTP path" "${NN_SFTP_PATH:-}" '^[A-Za-z0-9._/~][A-Za-z0-9._/~-]*$' 'letters, digits, dots, dashes, slashes, _ and ~'
  usable "SFTP server host key" "${NN_SFTP_HOST_KEY:-}" '^(ssh-|ecdsa-|sk-)[A-Za-z0-9@.-]+ [A-Za-z0-9+/=]+$' 'one line like "ssh-ed25519 AAAA..."'
  known=$(mktemp)
  trap 'rm -f "$known"' EXIT
  if [ "${NN_SFTP_PORT:-22}" = 22 ]; then printf '%s %s\n' "$NN_SFTP_HOST" "$NN_SFTP_HOST_KEY" > "$known"; else printf '[%s]:%s %s\n' "$NN_SFTP_HOST" "$NN_SFTP_PORT" "$NN_SFTP_HOST_KEY" > "$known"; fi
  restic+=(-o "sftp.command=ssh -i $KEY -p ${NN_SFTP_PORT:-22} -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$known $NN_SFTP_USER@$NN_SFTP_HOST -s sftp")
  export RESTIC_REPOSITORY="sftp:$NN_SFTP_USER@$NN_SFTP_HOST:$NN_SFTP_PATH"
fi
[ -n "${RESTIC_REPOSITORY:-}" ] || { echo "No storage location came in" >&2; exit 1; }

# restic goes on trying for a quarter of an hour when a storage gives no usable answer, as after a mistyped address.
rc=0
tried=$(timeout -k 5 60 "${restic[@]}" --no-cache cat config 2>&1 >/dev/null) || rc=$?
if [ "$rc" -eq 124 ] || [ "$rc" -eq 137 ]; then
  echo "The storage gave no usable answer within a minute. $(grep 'retrying after' <<< "$tried" | tail -n 1 | sed -E 's/^.*retrying after [^:]*: //')" >&2
  exit 1
elif [ "$rc" -ne 0 ]; then
  tail -n 5 <<< "$tried" >&2
  exit 1
fi

found=$("${restic[@]}" --no-cache snapshots --json --host "server.$SHOP_DOMAIN" --tag northname)
[ "$(jq length <<< "$found")" -gt 0 ] || { echo "The storage has no backup of server" >&2; exit 1; }
echo "backups there: $(jq length <<< "$found"); the latest is from $(jq -r 'max_by(.time).time' <<< "$found" | cut -c1-16 | tr T ' ') UTC"

work=$(mktemp -d /root/fetch.XXXXXX)
"${restic[@]}" --no-cache restore latest --quiet --host "server.$SHOP_DOMAIN" --tag northname --target "$work" >/dev/null
[ -d "$work/var/backups/northname/collect/databases" ] || { echo "The latest backup isn't laid out as expected" >&2; rm -rf "$work"; exit 1; }
rm -rf "$IN"
mv "$work/var/backups/northname/collect" "$IN"
rm -rf "$work"
chmod 700 "$IN"
echo "fetched into $IN: $(find "$IN" -type f | wc -l) files, $(du -sh --apparent-size "$IN" | cut -f1)"
echo "=== off-site backup fetched ==="
