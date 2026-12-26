#!/bin/bash
# P25: the Traficom EPP worker on node. Idempotent: safe to re-run.
#
# Installs PHP CLI, the `epp` system user, the hardened systemd template northname-epp-worker@<instance>, the release
# installer used by `./northname push epp-worker`, and 90-day journal retention. Hands the client certificates made by
# 14-epp-client-certs.sh to `epp`.
#
# Instances (node protocol §2, §9): one per environment, each with its own config, state and certificate.
#   staging    -> node API http://10.77.0.1:8082, Traficom test,       /etc/northname/epp/test/
#   production -> node API http://10.77.0.1:8080, Traficom production, /etc/northname/epp/production/
#
# Writing an instance's config needs that environment's node API secret, which lives on server. It is piped in from
# server together with the instance name and never printed ("staging <secret>" on stdin); ./northname does it.
# Without piped input the script only installs and updates everything else. An instance is enabled and started once
# its config exists and a release is installed.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
[ "$ROLE" = node ] || { echo "This script is for node, and this host is $ROLE" >&2; exit 1; }

BASE=/opt/northname/epp-worker
CONF=/etc/northname/epp-worker
STATE=/var/lib/northname/epp-worker
CERTS=/etc/northname/epp

# put <path> <mode> <owner>: write stdin to path only if it differs
put() {
  local tmp; tmp=$(mktemp)
  cat > "$tmp"
  if [ -f "$1" ] && cmp -s "$tmp" "$1"; then rm -f "$tmp"; else install -m "$2" -o "${3%%:*}" -g "${3##*:}" "$tmp" "$1"; rm -f "$tmp"; echo "updated $1"; fi
}

sec "piped instance secret"
instance=""; secret=""
if [ ! -t 0 ]; then
  IFS= read -r -t 10 piped || true
  # Drop CR/LF and the UTF-8 BOM that Windows PowerShell may add when piping.
  piped=$(printf '%s' "${piped:-}" | LC_ALL=C tr -cd 'a-z0-9 ')
  instance=${piped%% *}
  secret=${piped#* }
  secret=${secret// /}
  unset piped
fi
if [ -n "$instance" ]; then
  case "$instance" in staging|production) ;; *) echo "Unknown instance '$instance' (staging or production)" >&2; exit 1 ;; esac
  [[ "$secret" =~ ^[0-9a-f]{64}$ ]] || { echo "The piped node API secret for $instance is not 64 hex characters" >&2; exit 1; }
  echo "received the $instance node API secret (not printed)"
else
  echo "none: installing without writing an instance config"
fi

sec "packages"
need=()
for pkg in php8.4-cli php8.4-curl php8.4-mbstring php8.4-xml; do
  dpkg -s "$pkg" >/dev/null 2>&1 || need+=("$pkg")
done
if [ ${#need[@]} -gt 0 ]; then
  apt-get update -q
  apt-get -q -y --no-install-recommends install "${need[@]}"
fi
php -v | sed -n 1p
# The worker's composer.json lists the same extensions; its autoloader refuses to start without them.
for ext in curl dom libxml mbstring openssl pcntl sodium; do
  grep -qx "$ext" <<< "$(php -m)" || { echo "PHP extension $ext is missing" >&2; exit 1; }
done
echo "extensions: curl dom libxml mbstring openssl pcntl sodium"

sec "user and directories"
if ! id epp >/dev/null 2>&1; then
  useradd --system --home-dir "$STATE" --no-create-home --shell /usr/sbin/nologin epp
  echo "created system user epp"
fi
install -d -m 755 -o root -g root /opt/northname "$BASE" "$BASE/releases"
install -d -m 755 -o root -g root /etc/northname
install -d -m 750 -o root -g epp "$CONF"
install -d -m 755 -o root -g root /var/lib/northname
install -d -m 750 -o epp -g epp "$STATE"
install -d -m 700 -o root -g root /root/incoming

sec "client certificates"
# Made by 14-epp-client-certs.sh as root; the worker reads them as epp. Keys stay 0600.
for env in test production; do
  if [ -f "$CERTS/$env/client.key" ]; then
    chown epp:epp "$CERTS/$env" "$CERTS/$env/client.key" "$CERTS/$env/client.crt"
    chmod 700 "$CERTS/$env"; chmod 600 "$CERTS/$env/client.key"; chmod 644 "$CERTS/$env/client.crt"
    echo "$env: $(stat -c '%U %a' "$CERTS/$env/client.key") key, expires $(openssl x509 -in "$CERTS/$env/client.crt" -noout -enddate | cut -d= -f2)"
  else
    echo "$env: no certificate yet (run 14-epp-client-certs.sh)"
  fi
done
if [ -d "$CERTS" ]; then chmod 755 "$CERTS"; fi

sec "journal retention"
install -d -m 755 -o root -g root /etc/systemd/journald.conf.d
put /etc/systemd/journald.conf.d/60-northname.conf 644 root:root <<'JOURNAL'
# Managed by infra/scripts/08-epp-worker.sh: keep worker logs (and everything else on node) for 90 days.
[Journal]
Storage=persistent
MaxRetentionSec=90day
SystemMaxUse=1G
JOURNAL
install -d -m 2755 -o root -g systemd-journal /var/log/journal
systemctl restart systemd-journald

sec "where the worker may go"
worker_files() { cat /etc/northname/epp-worker.nft /etc/systemd/system/northname-epp-worker@.service 2>/dev/null | sha256sum || true; }
before=$(worker_files)
# Only what this user sends is looked at here; the host's own firewall is 03. Whoever took over the worker could then talk to the
# registry and to server's API, and carry nothing off to anywhere else (P51).
put /etc/northname/epp-worker.nft 644 root:root <<'NFT'
#!/usr/sbin/nft -f
# Managed by infra/scripts/08-epp-worker.sh. The worker's service loads this before every start, and doesn't start without it.
table inet northname_worker
delete table inet northname_worker
table inet northname_worker {
  chain output {
    type filter hook output priority filter; policy accept;
    # Told apart by the user: what the kernel sends for itself, the tunnel's own packets among it, belongs to none.
    meta skuid "epp" jump worker
  }
  chain worker {
    oif "lo" accept
    ct state established,related accept
    # The node API, through the tunnel (13-node-api.sh).
    ip daddr 10.77.0.1 tcp dport { 8080, 8082 } accept
    # Where the registry is, and the registry's EPP. Which host that may be is in the instance's EPP_ALLOWED_HOSTS.
    meta l4proto { tcp, udp } th dport 53 accept
    tcp dport 700 accept
    counter reject with icmpx admin-prohibited
  }
}
NFT
nft -c -f /etc/northname/epp-worker.nft
echo "the registry, a resolver, and server through the tunnel"

sec "systemd unit"
put /etc/systemd/system/northname-epp-worker@.service 644 root:root <<'UNIT'
# Managed by infra/scripts/08-epp-worker.sh. One instance per environment: staging (Traficom test), production.
[Unit]
Description=Northname EPP worker (%i)
After=network-online.target wg-quick@wg-northname.service nftables.service
Wants=network-online.target
# When the firewall starts anew, all rules go: then so does the worker, and brings back its own.
PartOf=nftables.service
ConditionPathExists=/etc/northname/epp-worker/%i.env
ConditionPathExists=/opt/northname/epp-worker/current/bin/epp-worker

[Service]
Type=simple
User=epp
Group=epp
ExecStartPre=+/usr/sbin/nft -f /etc/northname/epp-worker.nft
ExecStart=/usr/bin/php -d display_errors=stderr -d log_errors=0 /opt/northname/epp-worker/current/bin/epp-worker run --config=/etc/northname/epp-worker/%i.env
Restart=always
RestartSec=10
TimeoutStopSec=40
UMask=0077

# Hardening: the worker needs its config, its certificate, its state directory and outbound TCP. Nothing else.
NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=yes
PrivateTmp=yes
PrivateDevices=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectKernelLogs=yes
ProtectControlGroups=yes
ProtectClock=yes
ProtectHostname=yes
ProtectProc=invisible
ProcSubset=pid
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
RestrictNamespaces=yes
RestrictRealtime=yes
RestrictSUIDSGID=yes
LockPersonality=yes
RemoveIPC=yes
SystemCallArchitectures=native
SystemCallFilter=@system-service
CapabilityBoundingSet=
AmbientCapabilities=
ReadWritePaths=/var/lib/northname/epp-worker/%i
InaccessiblePaths=-/root -/etc/wireguard -/etc/ssh
MemoryMax=256M
TasksMax=16

[Install]
WantedBy=multi-user.target
UNIT
systemctl daemon-reload
if [ "$(worker_files)" != "$before" ]; then systemctl try-restart 'northname-epp-worker@*'; echo "changed: running workers were started anew"; fi

sec "release installer"
put /usr/local/sbin/northname-epp-worker-install 755 root:root <<'INSTALL'
#!/bin/bash
# Managed by infra/scripts/08-epp-worker.sh. Run by ./northname push as root:
#   northname-epp-worker-install /root/incoming/epp-worker-<id>.tgz
# Unpacks a CI-built release, smoke-tests it, switches /opt/northname/epp-worker/current, restarts every enabled
# instance and switches back if one doesn't stay up. Keeps the 5 newest releases.
set -euo pipefail
BASE=/opt/northname/epp-worker
tgz=${1:?usage: northname-epp-worker-install <release.tgz>}
[ -f "$tgz" ] || { echo "no such file: $tgz" >&2; exit 1; }
id=$(basename "$tgz" .tgz); id=${id#epp-worker-}
[[ "$id" =~ ^[0-9]{8}-[0-9]{6}-[0-9a-f]+$ ]] || { echo "unexpected release name: $tgz" >&2; exit 1; }
rel=$BASE/releases/$id

rm -rf "$rel.tmp"
install -d -m 755 "$rel.tmp"
tar --no-same-owner --no-same-permissions -xzf "$tgz" -C "$rel.tmp"
# It was built on server, and server isn't root here: a link in place of the program would have the chmod below change another file.
if [ -L "$rel.tmp/bin" ] || [ -L "$rel.tmp/bin/epp-worker" ]; then echo "the release has a link where the program should be; not installed" >&2; rm -rf "$rel.tmp"; exit 1; fi
chown -R root:root "$rel.tmp"
chmod -R u=rwX,go=rX "$rel.tmp"
chmod 755 "$rel.tmp/bin/epp-worker"
rm -rf "$rel"; mv "$rel.tmp" "$rel"

echo "release $id: $(runuser -u epp -- /usr/bin/php "$rel/bin/epp-worker" --version)"
for conf in /etc/northname/epp-worker/*.env; do
  [ -f "$conf" ] || continue
  runuser -u epp -- /usr/bin/php "$rel/bin/epp-worker" check-config --config="$conf" || { echo "check-config failed for $(basename "$conf"); not switching" >&2; exit 1; }
done

prev=$(readlink -f "$BASE/current" 2>/dev/null || true)
ln -sfn "$rel" "$BASE/current.new" && mv -Tf "$BASE/current.new" "$BASE/current"

instances=()
for conf in /etc/northname/epp-worker/*.env; do
  [ -f "$conf" ] || continue
  i=$(basename "$conf" .env)
  if systemctl is-enabled --quiet "northname-epp-worker@$i"; then instances+=("$i"); fi
done

for i in "${instances[@]}"; do systemctl restart "northname-epp-worker@$i"; done
sleep 6
failed=()
for i in "${instances[@]}"; do
  systemctl is-active --quiet "northname-epp-worker@$i" || failed+=("$i")
done

if [ ${#failed[@]} -gt 0 ]; then
  echo "!! not running after the update: ${failed[*]}" >&2
  for i in "${failed[@]}"; do journalctl -u "northname-epp-worker@$i" -n 15 --no-pager -o cat >&2 || true; done
  if [ -n "$prev" ] && [ -d "$prev" ] && [ "$prev" != "$rel" ]; then
    ln -sfn "$prev" "$BASE/current.new" && mv -Tf "$BASE/current.new" "$BASE/current"
    for i in "${instances[@]}"; do systemctl restart "northname-epp-worker@$i"; done
    echo "!! switched back to $(basename "$prev")" >&2
  fi
  exit 1
fi

cur=$(readlink -f "$BASE/current")
for d in $(ls -1d "$BASE"/releases/*/ 2>/dev/null | sed 's#/$##' | sort -r | tail -n +6); do
  [ "$d" = "$cur" ] || rm -rf "$d"
done
rm -f "$tgz"
echo "node runs epp-worker $id; instances restarted: ${instances[*]:-none enabled}"
INSTALL

sec "instance config"
if [ -n "$instance" ]; then
  # EPP_ALLOWED_HOSTS: the only hosts an instance connects to, whatever Settings say (a typo can't send the test worker
  # to production). Traficom's test host is epptest.ficora.fi. Confirm the production host with Traficom before
  # writing the production config, and add it here.
  case "$instance" in
    staging)    port=8082; env=test; hosts=epptest.ficora.fi ;;
    production) echo "The production EPP host isn't confirmed yet: add it to 08-epp-worker.sh first" >&2; exit 1 ;;
  esac
  install -d -m 700 -o epp -g epp "$STATE/$instance"
  put "$CONF/$instance.env" 600 epp:epp <<CONFIG
# Managed by infra/scripts/08-epp-worker.sh. Holds the node API secret: owner-only.
NODE_API_URL=http://10.77.0.1:$port/internal/node/v1/
NODE_API_SECRET=$secret
EPP_ENVIRONMENT=$env
EPP_CLIENT_CERT=$CERTS/$env/client.crt
EPP_CLIENT_KEY=$CERTS/$env/client.key
STATE_DIR=$STATE/$instance
EPP_ALLOWED_HOSTS=$hosts
CONFIG
  unset secret
  systemctl enable "northname-epp-worker@$instance" >/dev/null 2>&1
  systemctl try-restart "northname-epp-worker@$instance"
  echo "$instance: config written, instance enabled"
fi

sec "status"
if [ -e "$BASE/current" ]; then
  echo "installed release: $(basename "$(readlink -f "$BASE/current")")"
  for conf in "$CONF"/*.env; do
    [ -f "$conf" ] || continue
    i=$(basename "$conf" .env)
    systemctl is-active --quiet "northname-epp-worker@$i" || systemctl start "northname-epp-worker@$i" || true
    echo "$i: $(systemctl is-enabled "northname-epp-worker@$i" 2>/dev/null) / $(systemctl is-active "northname-epp-worker@$i" 2>/dev/null)"
  done
else
  echo "no release installed yet: run  ./northname push epp-worker \"...\"  from the PC"
fi
