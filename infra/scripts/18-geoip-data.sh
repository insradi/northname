#!/usr/bin/env bash
#
# 18-geoip-data.sh — the IP-to-country database fraud screening uses (P47), on `server`.
#
# Why a local file: screening has to know roughly where an order was placed from, and the alternative is sending a
# customer's address to a lookup service on every checkout. DB-IP's **IP to Country Lite** is free, licensed CC BY
# 4.0, republished every month and downloadable without an account, so it is kept here instead.
#
# What it does, idempotently:
#   - downloads this month's file (falling back to last month's, which is what exists early in a month)
#   - keeps it in /var/lib/northname/geoip, with the previous copy kept until the new one imports
#   - imports it into every environment that has a release, replacing the table in one transaction
#   - installs a monthly systemd timer so the data does not quietly go stale
#
# Run: ./northname run 18-geoip-data server
set -euo pipefail

DATA_DIR=/var/lib/northname/geoip
BIN=/srv/northname/bin/northname-geoip-update

install -d -m 0755 "$DATA_DIR"

cat > "$BIN" <<'SCRIPT'
#!/usr/bin/env bash
# Downloads the current DB-IP country-lite file and imports it into every Northname environment.
set -euo pipefail

DATA_DIR=/var/lib/northname/geoip
cd "$DATA_DIR"

download() {
  local month="$1"
  local url="https://download.db-ip.com/free/dbip-country-lite-${month}.csv.gz"

  if curl -fsSL --max-time 300 -o "dbip-${month}.csv.gz" "$url"; then
    echo "$month"
    return 0
  fi

  return 1
}

MONTH="$(date -u +%Y-%m)"
LAST_MONTH="$(date -u -d '1 month ago' +%Y-%m)"

if ! FOUND="$(download "$MONTH")"; then
  # Early in the month the new file may not be published yet; last month's is still perfectly good.
  FOUND="$(download "$LAST_MONTH")"
fi

gzip -df "dbip-${FOUND}.csv.gz"
CSV="${DATA_DIR}/dbip-${FOUND}.csv"

if [ ! -s "$CSV" ]; then
  echo "The downloaded file is empty; nothing was imported." >&2
  exit 1
fi

for ENV in production staging; do
  CURRENT="/srv/northname/${ENV}/current"

  if [ -x "${CURRENT}/artisan" ] || [ -f "${CURRENT}/artisan" ]; then
    echo "==> ${ENV}"
    sudo -n -u "nn-${ENV}" /usr/bin/php "${CURRENT}/artisan" geoip:import "$CSV"
  fi
done

# Keep only the two newest files.
ls -1t "${DATA_DIR}"/dbip-*.csv 2>/dev/null | tail -n +3 | xargs -r rm -f
SCRIPT

chmod 0755 "$BIN"

cat > /etc/systemd/system/northname-geoip.service <<'UNIT'
[Unit]
Description=Refresh the Northname IP-to-country database
After=network-online.target
Wants=network-online.target

[Service]
Type=oneshot
ExecStart=/srv/northname/bin/northname-geoip-update
User=root
UNIT

cat > /etc/systemd/system/northname-geoip.timer <<'UNIT'
[Unit]
Description=Refresh the Northname IP-to-country database monthly

[Timer]
OnCalendar=*-*-05 04:20:00
RandomizedDelaySec=2h
Persistent=true

[Install]
WantedBy=timers.target
UNIT

systemctl daemon-reload
systemctl enable --now northname-geoip.timer

echo "GeoIP data: timer installed. Run $BIN once now to fill the table."
systemctl list-timers northname-geoip.timer --no-pager || true
