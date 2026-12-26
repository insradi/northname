#!/bin/bash
# 28-rehearsal.sh: installs /usr/local/sbin/northname-rehearsal on server: throwaway Debian 13 hosts (systemd-nspawn
# containers) on a private network of their own, to practise ./northname on without buying servers. The live
# installation isn't touched: other addresses, other data directories, no route in from outside.
#
#   northname-rehearsal up [name...]     makes the hosts (default: server node ns1 ns2 server2) and prints the hosts file
#                                        for $NORTHNAME_HOSTS_FILE. The host "storage" is an S3 storage with
#                                        an empty bucket (in memory: gone when it restarts); every host trusts it. The
#                                        host "outside" is what a service box needs of the world: a certificate authority
#                                        (Pebble, Let's Encrypt's own test server) that looks names up at ns1, and a mail
#                                        server at relay.<your domain>, port 587, user and password "rehearsal", which
#                                        keeps what it gets in /var/mail/outside
#   northname-rehearsal known            their host keys, for $NORTHNAME_KNOWN_HOSTS
#   northname-rehearsal plug <name...>   lets only these hosts out to the internet (packages, CI)
#   northname-rehearsal unplug           cuts all of them off
#   northname-rehearsal status
#   northname-rehearsal down <name...>   deletes only these hosts ("up" then makes them new)
#   northname-rehearsal down             deletes the hosts with everything in them, the network and the packages
#
# A rehearsal server that got a backup holds the real credentials. In standby it does nothing with them; once live it would
# renew domains and send email, so it must be unplugged first. ./northname does that before it opens one, and "plug" refuses
# for a host that is live. A shop that was installed empty, or a demo, has nothing that could do harm outside.
set -euo pipefail

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run" >&2; exit 1; }
[ "$ROLE" = server ] || { echo "This script is for server, and this host is $ROLE" >&2; exit 1; }

cat > /usr/local/sbin/northname-rehearsal.new <<'TOOL'
#!/bin/bash
# Managed by infra/scripts/28-rehearsal.sh; see its header.
set -euo pipefail
M=/var/lib/machines
BRIDGE=nn-reh0
declare -A HOST=([server]=10 [node]=11 [ns1]=12 [ns2]=13 [box]=14 [server2]=20 [node2]=21 [ns1b]=22 [ns2b]=23 [box2]=24 [storage]=30 [outside]=31)
SHOP_DOMAIN=$(. /etc/northname/hosts.conf && printf '%s' "$SHOP_DOMAIN")
BUCKET=northname-rehearsal

v4() { echo "10.99.0.${HOST[$1]}"; }
v6() { echo "fd99::${HOST[$1]}"; }
known() { for n in "$@"; do [ -n "${HOST[$n]:-}" ] || { echo "unknown host $n (use: ${!HOST[*]})" >&2; exit 1; }; done; }
made() { for n in "${!HOST[@]}"; do if [ -d "$M/nn-$n" ]; then echo "$n"; fi; done | sort; }

network() {
  if ! ip link show "$BRIDGE" >/dev/null 2>&1; then
    ip link add "$BRIDGE" type bridge
    ip addr add 10.99.0.1/24 dev "$BRIDGE"
    ip -6 addr add fd99::1/64 dev "$BRIDGE" nodad
    ip link set "$BRIDGE" up
  fi
}

# The internet, for named hosts only. The live firewall drops forwarded traffic, so the way out is opened in its table.
unplug() {
  nft flush chain inet northname forward
  nft delete table ip nn_rehearsal 2>/dev/null || true
  sysctl -q net.ipv4.ip_forward=0
}
plug() {
  local n sources=""
  for n in "$@"; do
    if [ -e "$M/nn-$n/etc/northname/releases-restored" ] && [ ! -e "$M/nn-$n/etc/northname/standby" ]; then
      echo "REFUSED: $n is a live copy with real credentials; it stays offline" >&2; exit 1
    fi
    sources="${sources:+$sources, }$(v4 "$n")"
  done
  unplug
  local out; out=$(ip -4 route show default | sed -nE 's/.* dev ([^ ]+).*/\1/p' | sed -n 1p)
  nft add table ip nn_rehearsal
  nft add chain ip nn_rehearsal postrouting '{ type nat hook postrouting priority srcnat; }'
  nft add rule ip nn_rehearsal postrouting ip saddr "{ $sources }" oifname "$out" masquerade
  nft add rule inet northname forward iifname "$BRIDGE" oifname "$out" ip saddr "{ $sources }" accept
  nft add rule inet northname forward iifname "$out" oifname "$BRIDGE" ct state established,related accept
  sysctl -q net.ipv4.ip_forward=1
  echo "online: $*"
}

# An S3 server (moto) with the certificate that the other hosts trust. It takes any access key.
make_storage() {
  systemd-nspawn --quiet --register=no --pipe --directory="$1" --resolv-conf=off --setenv=DEBIAN_FRONTEND=noninteractive \
    sh -c 'apt-get update -q && apt-get install -y -q --no-install-recommends python3-moto python3-flask python3-flask-cors' >/dev/null 2>&1
  install -d -m 700 "$1/opt/s3"
  install -m 600 "$M/storage.key" "$M/storage.crt" "$1/opt/s3/"
  cat > "$1/etc/systemd/system/rehearsal-s3.service" <<EOF
[Service]
ExecStart=/usr/bin/python3 -m moto.server -H 0.0.0.0 -p 443 -s -c /opt/s3/storage.crt -k /opt/s3/storage.key
ExecStartPost=/usr/bin/curl -s -o /dev/null --retry 30 --retry-delay 1 --retry-connrefused -X PUT https://$(v4 storage)/$BUCKET
Restart=always
[Install]
WantedBy=multi-user.target
EOF
  chroot "$1" systemctl enable -q rehearsal-s3 2>/dev/null
}

make_outside() {
  systemd-nspawn --quiet --register=no --pipe --directory="$1" --resolv-conf=off --setenv=DEBIAN_FRONTEND=noninteractive \
    sh -c 'apt-get update -q && apt-get install -y -q --no-install-recommends pebble python3-aiosmtpd swaks bind9-dnsutils' >/dev/null 2>&1
  install -d -m 700 "$1/opt/outside" "$1/var/mail/outside"
  install -m 600 "$M/outside.key" "$M/outside.crt" "$1/opt/outside/"
  cat > "$1/opt/outside/pebble.json" <<EOF
{"pebble": {"listenAddress": "0.0.0.0:14000", "managementListenAddress": "127.0.0.1:15000", "certificate": "/opt/outside/outside.crt",
  "privateKey": "/opt/outside/outside.key", "httpPort": 80, "tlsPort": 443, "ocspResponderURL": "", "externalAccountBindingRequired": false}}
EOF
  cat > "$1/opt/outside/relay.py" <<'EOF'
import ssl, time
from aiosmtpd.controller import Controller
from aiosmtpd.smtp import SMTP, AuthResult, LoginPassword

class Keep:
    async def handle_DATA(self, server, session, envelope):
        with open('/var/mail/outside/%d.eml' % time.time_ns(), 'wb') as mail:
            mail.write(('X-Envelope-From: %s\nX-Envelope-To: %s\n' % (envelope.mail_from, ', '.join(envelope.rcpt_tos))).encode() + envelope.content)
        return '250 2.0.0 kept'

def check(server, session, envelope, mechanism, data):
    return AuthResult(success=isinstance(data, LoginPassword) and data.login == b'rehearsal' and data.password == b'rehearsal')

tls = ssl.create_default_context(ssl.Purpose.CLIENT_AUTH)
tls.load_cert_chain('/opt/outside/outside.crt', '/opt/outside/outside.key')

class Relay(Controller):
    def factory(self):
        return SMTP(self.handler, tls_context=tls, require_starttls=True, auth_required=True, authenticator=check, hostname='relay')

Relay(Keep(), hostname='0.0.0.0', port=587).start()
while True:
    time.sleep(3600)
EOF
  printf '[Service]\nEnvironment=PEBBLE_VA_NOSLEEP=1 PEBBLE_WFE_NONCEREJECT=0\nExecStart=/usr/bin/pebble -config /opt/outside/pebble.json -dnsserver %s:53\nRestart=always\n[Install]\nWantedBy=multi-user.target\n' "$(v4 ns1)" > "$1/etc/systemd/system/rehearsal-acme.service"
  printf '[Service]\nExecStart=/usr/bin/python3 /opt/outside/relay.py\nRestart=always\n[Install]\nWantedBy=multi-user.target\n' > "$1/etc/systemd/system/rehearsal-relay.service"
  chroot "$1" systemctl enable -q rehearsal-acme rehearsal-relay 2>/dev/null
}

up() {
  local names=("$@") n d
  if [ ${#names[@]} -eq 0 ]; then names=(server node ns1 ns2 server2); fi
  known "${names[@]}"
  if ! command -v debootstrap >/dev/null 2>&1 || ! command -v systemd-nspawn >/dev/null 2>&1; then
    apt-get update -q >/dev/null
    DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends systemd-container debootstrap >/dev/null
  fi
  install -d -m 700 "$M"
  if [ ! -e "$M/nn-base/ready" ]; then
    rm -rf "$M/nn-base"
    echo "making a plain Debian 13"
    debootstrap --variant=minbase --include=systemd,systemd-sysv,dbus,openssh-server,ca-certificates,iproute2,iputils-ping,procps,curl,apt-utils,netbase \
      trixie "$M/nn-base" http://deb.debian.org/debian >/dev/null
    printf 'deb http://deb.debian.org/debian trixie main\ndeb http://deb.debian.org/debian trixie-updates main\ndeb http://security.debian.org/debian-security trixie-security main\n' > "$M/nn-base/etc/apt/sources.list"
    install -d -m 700 "$M/nn-base/root/.ssh"
    install -m 600 /root/.ssh/authorized_keys "$M/nn-base/root/.ssh/authorized_keys"
    rm -f "$M"/nn-base/etc/ssh/ssh_host_*
    chroot "$M/nn-base" systemctl enable -q systemd-networkd ssh
    touch "$M/nn-base/ready"
  fi
  if [ ! -s "$M/storage.crt" ]; then
    openssl req -x509 -newkey rsa:2048 -nodes -days 60 -subj '/CN=rehearsal storage' -addext "subjectAltName=IP:$(v4 storage)" -keyout "$M/storage.key" -out "$M/storage.crt" 2>/dev/null
    install -m 644 "$M/storage.crt" "$M/nn-base/usr/local/share/ca-certificates/rehearsal-storage.crt"
    openssl req -x509 -newkey rsa:2048 -nodes -days 60 -subj '/CN=rehearsal outside' -addext "subjectAltName=IP:$(v4 outside),DNS:relay.$SHOP_DOMAIN" -keyout "$M/outside.key" -out "$M/outside.crt" 2>/dev/null
    install -m 644 "$M/outside.crt" "$M/nn-base/usr/local/share/ca-certificates/rehearsal-outside.crt"
    chroot "$M/nn-base" update-ca-certificates >/dev/null 2>&1
  fi
  network
  for n in "${names[@]}"; do
    d="$M/nn-$n"
    if [ -d "$d" ]; then echo "$n: already there"; else
      cp -a "$M/nn-base" "$d"; rm -f "$d/ready" "$d/etc/machine-id"; touch "$d/etc/machine-id"
      echo "vps-${HOST[$n]}" > "$d/etc/hostname"
      printf '127.0.0.1 localhost\n127.0.1.1 vps-%s\n::1 localhost\n' "${HOST[$n]}" > "$d/etc/hosts"
      ssh-keygen -q -t ed25519 -N '' -f "$d/etc/ssh/ssh_host_ed25519_key"
      grep -E '^nameserver [0-9.]+$' /etc/resolv.conf | grep -v ' 127\.' > "$d/etc/resolv.conf" || echo 'nameserver 1.1.1.1' > "$d/etc/resolv.conf"
      printf '[Match]\nName=host0\n[Network]\nAddress=%s/24\nGateway=10.99.0.1\nAddress=%s/64\nGateway=fd99::1\nIPv6AcceptRA=no\n' "$(v4 "$n")" "$(v6 "$n")" > "$d/etc/systemd/network/10-host0.network"
      if [ "$n" = storage ]; then make_storage "$d"; fi
      if [ "$n" = outside ]; then make_outside "$d"; fi
      # The box looks names up by itself (15-service-box.sh), and in a rehearsal the shop's domain has to lead there too.
      if [ "$n" = box ] || [ "$n" = box2 ]; then
        install -d -m 755 "$d/etc/unbound/unbound.conf.d"
        printf 'server:\n    domain-insecure: "%s"\nstub-zone:\n    name: "%s"\n    stub-addr: %s\n' "$SHOP_DOMAIN" "$SHOP_DOMAIN" "$(v4 ns1)" > "$d/etc/unbound/unbound.conf.d/rehearsal.conf"
      fi
      echo "$n: made"
    fi
    if ! systemctl is-active --quiet "nn-reh-$n"; then
      systemctl reset-failed "nn-reh-$n" 2>/dev/null || true
      # 133 is how systemd-nspawn says that the host inside wants to restart.
      systemd-run --quiet --collect --unit="nn-reh-$n" --property=RestartForceExitStatus=133 --property=SuccessExitStatus=133 --property=Delegate=yes --property=KillMode=mixed --property=MemoryMax=4G --property=CPUWeight=50 \
        systemd-nspawn --quiet --keep-unit --boot --machine="nn-$n" --directory="$d" --network-bridge="$BRIDGE" --link-journal=no --resolv-conf=off
    fi
  done
  for n in "${names[@]}"; do
    for _ in $(seq 1 30); do if timeout 2 bash -c "exec 3<>/dev/tcp/$(v4 "$n")/22" 2>/dev/null; then break; fi; sleep 1; done
  done
  hostsfile
}

hostsfile() {
  local role n key
  echo "# A rehearsal on containers (northname-rehearsal). Not real servers."
  if [ -d "$M/nn-storage" ]; then echo "# S3 storage: endpoint https://$(v4 storage), bucket $BUCKET, any region, any access key"; fi
  # The same shop as here, so that a backup of it can be restored there.
  sed -nE "s/^(SHOP_[A-Z]+|ADMIN_EMAIL|STAGING_USER|SES_DKIM)='(.*)'\$/\1=\2/p" /etc/northname/hosts.conf
  if [ -d "$M/nn-outside" ]; then echo "ACME_CA=https://$(v4 outside):14000/dir"; fi
  echo "JUMP=root@$(sed -n 's/^SERVER_V4=//p' /etc/northname/hosts.conf)"
  for role in server node ns1 ns2 box; do
    for n in "$role" "${role}2" "${role}b"; do
      key=${role^^}; [ "$n" = "$role" ] || key=${key}_SPARE
      if [ -n "${HOST[$n]:-}" ] && [ -d "$M/nn-$n" ]; then
        printf '%s_V4=%s\n%s_V6=%s\n' "$key" "$(v4 "$n")" "$key" "$(v6 "$n")"
      fi
    done
  done
}

known_hosts() { local n; for n in $(made); do printf '%s %s\n' "$(v4 "$n")" "$(cut -d' ' -f1,2 "$M/nn-$n/etc/ssh/ssh_host_ed25519_key.pub")"; done; }

status() {
  local n
  for n in $(made); do
    printf '%-8s %-12s %s%s\n' "$n" "$(v4 "$n")" "$(systemctl is-active "nn-reh-$n" || true)" "$([ -d "$M/nn-$n/srv/northname" ] && { [ -e "$M/nn-$n/etc/northname/standby" ] && echo ', in standby' || echo ', LIVE COPY'; })"
  done
  echo "internet: $(nft list table ip nn_rehearsal 2>/dev/null | grep -oE 'ip saddr [^o]+' || echo 'nobody')"
}

down() {
  local n
  if [ $# -gt 0 ]; then
    known "$@"
    for n in "$@"; do systemctl stop "nn-reh-$n" 2>/dev/null || true; rm -rf --one-file-system "$M/nn-$n"; echo "$n: deleted"; done
    return
  fi
  unplug
  for n in $(made); do systemctl stop "nn-reh-$n" 2>/dev/null || true; done
  for n in $(made) base; do rm -rf --one-file-system "$M/nn-$n"; done
  rm -f "$M/storage.key" "$M/storage.crt" "$M/outside.key" "$M/outside.crt"
  ip link del "$BRIDGE" 2>/dev/null || true
  # Stopped first: a machined that outlives its package is killed by its watchdog, and stays behind as a failed service.
  systemctl stop systemd-machined.service systemd-machined.socket 2>/dev/null || true
  DEBIAN_FRONTEND=noninteractive apt-get purge -y -q systemd-container debootstrap >/dev/null 2>&1 || true
  systemctl daemon-reload
  systemctl reset-failed systemd-machined.service 2>/dev/null || true
  rmdir "$M" 2>/dev/null || true
  echo "nothing is left of the rehearsal"
}

mode=${1:-status}; shift || true
case "$mode" in
  up) up "$@" ;;
  plug) known "$@"; [ $# -gt 0 ] || { echo "plug which?" >&2; exit 1; }; plug "$@" ;;
  unplug) unplug; echo "all rehearsal hosts are offline" ;;
  hosts) hostsfile ;;
  known) known_hosts ;;
  status) status ;;
  down) down "$@" ;;
  *) echo "usage: northname-rehearsal up|plug|unplug|hosts|known|status|down" >&2; exit 2 ;;
esac
TOOL
bash -n /usr/local/sbin/northname-rehearsal.new
chmod 755 /usr/local/sbin/northname-rehearsal.new
mv -f /usr/local/sbin/northname-rehearsal.new /usr/local/sbin/northname-rehearsal
echo "installed /usr/local/sbin/northname-rehearsal"
