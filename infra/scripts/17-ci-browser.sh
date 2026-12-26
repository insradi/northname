#!/bin/bash
# P72: a headless browser on server, for the accessibility and page-weight checks in CI (server only).
#
# Debian's own chromium package is used on purpose: no downloads from Google at build time, and it is updated by
# unattended-upgrades like everything else. CI drives it with playwright-core, which never downloads a browser.
# Idempotent: safe to re-run.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
[ "$ROLE" = server ] || { echo "This script is for server, and this host is $ROLE" >&2; exit 1; }

sec "packages"
apt-get -q -y update
# chromium plus the fonts a page needs to lay out text the way a visitor sees it.
apt-get -q -y --no-install-recommends install chromium fonts-liberation fonts-dejavu-core

sec "verify"
chromium --version
echo "path: $(command -v chromium)"
# A quick headless run as deploy, who runs CI. Chromium complains about the desktop that isn't there, so its messages
# only show when the run fails.
if noise=$(cd / && sudo -n -u deploy chromium --headless --no-sandbox --disable-gpu --dump-dom about:blank 2>&1 >/dev/null); then
  echo "headless run ok"
else
  echo "ABORT: chromium doesn't run as deploy:" >&2
  tail -n 15 <<< "$noise" >&2
  exit 1
fi
echo "=== ci browser installed on $(hostname -f) ==="
