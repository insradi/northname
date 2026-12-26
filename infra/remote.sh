#!/bin/bash
# The server's side of northname.ps1, which sends the project here and lets ./northname do the work.
#   remote.sh run <words, base64, one a line>   puts the project in /opt/northname and runs ./northname there
#   remote.sh back                              packs what has been made or changed since, for the PC
#   remote.sh handover                          packs a backup the PC asked for, and deletes it here
set -euo pipefail
umask 022
HOME=/root; export HOME
APP=/opt/northname

case "${1:-}" in
  run)
    # What follows takes the place of what another run is working from.
    exec 9> /run/northname-remote.lock
    if ! flock -n 9; then echo "northname is still at work on the server, started from another window. Try again when that one is done." >&2; exit 1; fi
    if [ -d "$APP/.git" ]; then echo "$APP is a git clone, which is updated here: ssh in and run northname." >&2; exit 1; fi
    rm -rf "$APP.new"
    mkdir -p "$APP.new"
    # Windows' tar says of every file that everybody may write it, and root's tar would believe that. Root runs these files (P51).
    tar --no-same-owner --no-same-permissions --warning=no-unknown-keyword -xzf /root/northname-upload.tgz -C "$APP.new"
    rm -f /root/northname-upload.tgz
    # What was said in earlier runs stays here.
    if [ -d "$APP/infra/logs" ]; then rm -rf "$APP.new/infra/logs"; mv "$APP/infra/logs" "$APP.new/infra/logs"; fi
    rm -rf "$APP"
    mv "$APP.new" "$APP"
    cd "$APP"
    if [ -f /root/northname-restore.tgz ]; then rm -rf /root/northname-restore; mkdir -m 700 /root/northname-restore; tar --no-same-owner --no-same-permissions --warning=no-unknown-keyword -xzf /root/northname-restore.tgz -C /root/northname-restore; rm -f /root/northname-restore.tgz; fi
    # A rehearsal has a hosts file of its own, which must not end up in the project.
    if [ -f /root/northname-hosts.conf ]; then export NORTHNAME_HOSTS_FILE=/root/northname-hosts.conf; fi
    if [ -f /root/northname-known-hosts ]; then export NORTHNAME_KNOWN_HOSTS=/root/northname-known-hosts; fi
    touch .uploaded
    chmod 755 northname
    words=()
    if [ "${2:--}" != - ]; then mapfile -t words < <(base64 -d <<< "$2"; echo); fi
    if [ ${#words[@]} -gt 0 ] && [ -z "${words[-1]}" ]; then unset 'words[-1]'; fi
    rm -f /root/northname-back.tgz
    code=0
    ./northname "${words[@]}" 9>&- || code=$?
    # Nothing of a rehearsal may stay: the next run here could be about the real servers. Its addresses go back to the PC.
    if [ -f /root/northname-hosts.conf ]; then mv /root/northname-hosts.conf infra/state/rehearsal.conf; fi
    rm -f /root/northname-known-hosts
    # A recovery that stopped halfway still needs the backup it was sent.
    if [ ! -f infra/state/setup ]; then rm -rf /root/northname-restore; fi
    exit $code ;;
  back)
    cd "$APP"
    # Logs, and the state of a run that isn't finished, always; anything else when it is newer than the upload.
    { find . -newer .uploaded -type f ! -name .uploaded ! -path './infra/state/*'; if [ -d infra/state ]; then find ./infra/state -type f; fi; } | sort -u > /root/northname-back.txt
    if [ ! -s /root/northname-back.txt ]; then echo ./.uploaded > /root/northname-back.txt; fi
    tar -czf /root/northname-back.tgz -T /root/northname-back.txt
    rm -f /root/northname-back.txt ;;
  handover)
    tar -czf /root/northname-handover.tgz -C /root/northname-handover .
    rm -rf /root/northname-handover ;;
  *) echo "usage: remote.sh run|back|handover" >&2; exit 2 ;;
esac
