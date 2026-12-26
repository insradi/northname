#!/usr/bin/env bash
#
# 19-collect-backup.sh — gathers everything that exists **only on the server** into one archive, for
# `./northname backup` to pull down to the PC.
#
# What that is, and why each part matters:
#   - the push history (`/srv/northname/source`): every version of the code, as a git bundle
#   - the databases: both app databases (their `settings` tables hold every integration credential, encrypted with
#     APP_KEY) and PowerDNS
#   - the shop's own zone and **its DNSSEC private key**: without that key a rebuilt DNS server signs with a
#     new key, and the DS record at Traficom has to be replaced and waited out
#   - the secrets in `/etc/northname/secrets` and the two `.env` files, **including APP_KEY** — without APP_KEY
#     every credential in the `settings` table is unreadable for ever
#   - each environment's storage/app, and /etc/letsencrypt with its ACME account
#
# The collecting itself is `northname-backup collect` (22-backups.sh), the same the nightly off-site backup uses, so
# both have one layout and 20-restore-backup.sh restores either.
#
# The archive therefore contains secrets in the clear. It is written to /root, pulled down, and deleted here.
# Nothing is printed: the script says what it collected, never what is in it.
#
# The one thing it cannot collect is node's EPP client private key (`/etc/northname/epp/*/client.key`). That is
# deliberate — Katakri separation, it never leaves node. Recreating it is one run of 14-epp-client-certs.sh plus
# uploading the new certificate to Traficom.
#
# Run: ./northname backup   (which calls this, pulls the archive and unpacks it)
set -euo pipefail

# A folder of its own each time. A fixed name would sooner or later be somebody's folder of backups, and this one is deleted.
WORK=$(mktemp -d /root/northname-collect.XXXXXX)
trap 'rm -rf "$WORK"' EXIT
OUT=$WORK/northname-backup
ARCHIVE=/root/northname-backup.tar.gz
COLLECT=/srv/northname/bin/northname-backup

[ -x "$COLLECT" ] || { echo "$COLLECT is missing: run ./northname run 22-backups.sh server first" >&2; exit 1; }

rm -f "$ARCHIVE"
"$COLLECT" collect "$OUT"

echo "==> push history"
echo "    $(wc -l < "$OUT/source-history.txt") commits"
echo "==> databases"
du -h --apparent-size "$OUT"/databases/* | sed 's/^/    /'
echo "==> DNS"
ls -1 "$OUT/dns" | sed 's/^/    /'
echo "==> secrets"
ls -1 "$OUT/secrets" "$OUT/secrets/etc-northname" | sed 's/^/    /'
echo "==> storage"
du -sh --apparent-size "$OUT"/storage/* 2>/dev/null | sed 's/^/    /' || true

(umask 077; tar -czf "$ARCHIVE" -C "$WORK" northname-backup)

echo "==> archive ready: $ARCHIVE ($(du -h --apparent-size "$ARCHIVE" | cut -f1))"
