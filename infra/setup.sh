# shellcheck shell=bash
# The installer behind `northname install`, `restore`, `add`, `move`, `storage` and `retire`: asks what it needs, lists the
# steps, does them one by one, and stops where only you can act (at your registrar, at Traficom, at Dynadot). Any provider
# will do. Stop it whenever you like: the next `northname` goes on where it was.
#
# Everything that has to last from one step to the next is in a file (infra/state/setup, infra/hosts.conf), because each step
# runs in a shell of its own with set -e. Passwords and keys you type go straight to your server: nothing here saves, shows
# or logs them. Needs lib.sh. Background: docs/runbooks/migration.md.

ST=$NN_STATE_DIR/setup
if [ -n "$(conf JUMP)" ] || [ -n "${NORTHNAME_REHEARSAL:-}" ]; then REHEARSAL=yes; else REHEARSAL=no; fi

st() { kv_get "$ST" "$1"; }
set_st() { kv_set "$ST" "$1" "$2"; }
roles() { st roles; }
in_run() { case " $(roles) " in *" $1 "*) return 0 ;; *) return 1 ;; esac; }
is_done() { case " $(st 'done') " in *" $1 "*) return 0 ;; *) return 1 ;; esac; }
in_use() { [ -n "$(conf "$1_V4")" ]; }

# The new host of a role, by the name it has before the switch.
new_name() {
  [ -n "$(roles)" ] || stop "The state of this run is lost: it can't tell the new $1 from the old one."
  if [ "$(st old)" = yes ]; then printf '%s-spare' "$1"; else printf '%s' "$1"; fi
}
new_names() { local r out=''; for r in $(roles); do out="$out $(new_name "$r")"; done; printf '%s' "${out# }"; }
# The name the new host of a role has at this moment, before or after the switch.
present_name() { if [ "$(st old)" = yes ] && [ "$(address_of "$1")" != "$(st "new_$1")" ]; then printf '%s-spare' "$1"; else printf '%s' "$1"; fi; }

# switch_to <role> [back]: makes the new host of a role the one in use and the old one the spare, or the other way round.
# Again is no harm.
switch_to() {
  local r new kind a b now=no
  [ "$(st old)" = yes ] || return 0
  r=$(prefix_of "$1"); new=$(st "new_$1")
  if [ "$(conf "${r}_V4")" = "$new" ]; then now=yes; fi
  if [ "${2:-}" = back ]; then [ "$now" = yes ] || return 0; else [ "$now" = no ] || return 0; fi
  for kind in V4 V6; do a=$(conf "${r}_$kind"); b=$(conf "${r}_SPARE_$kind"); set_conf "${r}_$kind" "$b"; set_conf "${r}_SPARE_$kind" "$a"; done
  good "$1 is now $(conf "${r}_V4") (it was $(conf "${r}_SPARE_V4"))"
}

# --- questions about servers ------------------------------------------------------------------------------------------------
is_v4() { printf '%s' "$1" | grep -qE '^((25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])\.){3}(25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])$'; }
is_v6() { printf '%s' "$1" | grep -qE '^[0-9a-fA-F:]*:[0-9a-fA-F:]*$' && printf '%s' "$1" | grep -qE '[0-9a-fA-F]'; }

needs_of() {
  case "$1" in
    server) echo 'the app, the database and the DNS             2 vCPU, 4 GB memory, 30 GB disk; 4 vCPU and 8 GB for a shop with customers' ;;
    node)   echo 'the Traficom EPP worker, nothing else         1 vCPU, 1 GB memory, 10 GB disk' ;;
    ns1)    echo 'public nameserver                             1 vCPU, 1 GB memory, 10 GB disk' ;;
    ns2)    echo 'public nameserver, best in another network    1 vCPU, 1 GB memory, 10 GB disk' ;;
    box)    echo 'web forwarding and incoming mail, port 25     1 vCPU, 2 GB memory, 10 GB disk' ;;
  esac
}

# Logs in with your key, and helps with what goes wrong the first time.
confirm_login() {
  local name=$1 address said
  address=$(need_address "$name")
  if is_here "$name"; then return 0; fi
  while :; do
    ssh_options "$name"
    said=$(ssh "${SSH_OPTIONS[@]}" -o BatchMode=yes "root@$address" 'echo nn-login-ok' 2>&1 < /dev/null)
    case "$said" in
      *nn-login-ok*) good "  logged in to $address with your key"; return 0 ;;
      *'IDENTIFICATION HAS CHANGED'*)
        warn "  Your computer remembers another server at $address. That is right if this one was installed anew, or somebody else had"
        warn '  the address before. Then forget the old one, in another window:'
        say "      ssh-keygen -R $address"
        if [ -f "$NN_KNOWN" ]; then say "      ssh-keygen -R $address -f $NN_KNOWN"; fi ;;
      *'Host key verification failed'*|*'key is known'*)
        [ -z "$NN_ANSWERS" ] || stop "$address isn't among the known hosts: $said"
        say '  This server is new to your computer. ssh shows its fingerprint now: compare it with the one your provider shows, or in'
        say '  the console there with: ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub'
        ssh "${SSH_OPTIONS[@]}" "root@$address" true < /dev/tty || true
        continue ;;
      *'Permission denied'*|*'login as'*)
        warn "  $address doesn't accept your key for root. If it has a password for root, put your key there with it, in another window:"
        say "      ssh-copy-id root@$address"
        warn "  If your provider gave you another user (debian, admin...), let root in with the same key:"
        say "      ssh debian@$address 'sudo cp ~/.ssh/authorized_keys /root/.ssh/'" ;;
      *) warn "  $address doesn't answer: $said" ;;
    esac
    [ -z "$NN_ANSWERS" ] || return 1
    ask_yes '  Try again?' || return 1
  done
}

check_v4() {
  local k a
  if ! is_v4 "$1"; then echo "That isn't an IPv4 address."; return; fi
  for k in SERVER NODE NS1 NS2 BOX; do
    for a in "${k}_V4" "${k}_SPARE_V4"; do
      case " ${ASKING}_V4 $FORGOTTEN " in *" $a "*) continue ;; esac
      if [ "$(conf "$a")" = "$1" ]; then echo 'hosts.conf already has that address, for another server.'; return; fi
    done
  done
}
check_v6() { if [ "$1" != - ] && ! is_v6 "$1"; then echo "That isn't an IPv6 address."; fi; }

# read_server <role> <spare: yes|no> <label>
read_server() {
  local role=$1 name v4='' v6
  if [ "$2" = yes ]; then name=$role-spare; else name=$role; fi
  ASKING=$(prefix_of "$name")
  printf '\n%s%s%s\n' "$BOLD" "$3" "$PLAIN"
  say "  $(needs_of "$role")"
  if [ "$REHEARSAL" = yes ] || [ "$name" = "${NN_THIS:-}" ]; then v4=$(conf "${ASKING}_V4"); fi
  # Behind a provider's NAT this machine doesn't know its public address.
  if [ "$name" = "${NN_THIS:-}" ] && [ -z "$v4" ]; then
    v4=$(ip -4 route get 1.1.1.1 2>/dev/null | sed -nE 's/.* src ([0-9.]+).*/\1/p' | head -n 1)
    if printf '%s' "$v4" | grep -qE '^(10|127|192\.168|172\.(1[6-9]|2[0-9]|3[01])|100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7]))\.'; then v4=''; warn '  This machine has a private address. Which public one does your provider show for it?'; fi
  fi
  ask '  IPv4 address' "$v4" check_v4; v4=$ANSWER
  v6=''; if [ "$REHEARSAL" = yes ]; then v6=$(conf "${ASKING}_V6"); fi
  set_conf "${ASKING}_V4" "$v4"
  FORGOTTEN=$(printf ' %s ' "$FORGOTTEN" | sed "s/ ${ASKING}_V4 / /")
  if [ "$name" = "${NN_THIS:-}" ]; then NN_HERE=$v4; printf '%s\n' "$v4" > /run/northname-here; fi
  confirm_login "$name" || stop "$v4 can't be reached."
  if [ -z "$v6" ]; then v6=$(there "$name" "ip -6 -o addr show scope global | grep -v ' temporary ' | awk '{print \$4}' | cut -d/ -f1 | grep -v '^f[cd]' | head -n 1" || true); fi
  ask '  IPv6 address (- for none)' "${v6:--}" check_v6
  if [ "$ANSWER" = - ]; then set_conf "${ASKING}_V6" ''; else set_conf "${ASKING}_V6" "$(printf '%s' "$ANSWER" | tr '[:upper:]' '[:lower:]')"; fi
}

# It ends up in web pages, configuration files and shell scripts, so nothing in it may mean anything there.
check_name() {
  if [ -z "$1" ] || printf '%s' "$1" | LC_ALL=C grep -q "[]\"'\`\$\\\\<>|;=#/{}[]"; then echo 'Letters, digits, spaces and . & + - only.'
  elif [ ${#1} -gt 40 ]; then echo '40 characters at most.'; fi
}
check_domain() { printf '%s' "$1" | grep -qE '^[A-Za-z0-9][A-Za-z0-9-]*(\.[A-Za-z0-9-]+)+$' || echo 'A domain like example.com, without https:// or www.'; }
check_domain_or_none() { if [ "$1" != none ]; then check_domain "$1"; fi; }
check_country() { printf '%s' "$1" | grep -qE '^[A-Za-z]{2}$' || echo 'Two letters, like FI or DE.'; }
check_mail() { printf '%s' "$1" | grep -qE "^[^ @']+@[^ @']+\.[^ @']+\$" || echo "That isn't an email address."; }

# What a new shop is called and where it lives. Kept in hosts.conf, where the scripts and the app read it.
read_shop() {
  local before domain
  before=$(conf SHOP_DOMAIN)
  title 'The shop'
  ask '  Its name, as customers see it' "$(conf SHOP_NAME)" check_name; set_conf SHOP_NAME "$ANSWER"
  if [ "$(conf DEMO)" = yes ]; then
    say "  A demo needs no domain: without one it answers at the server's address."
    ask '  A domain of yours for it, or none' none check_domain_or_none; domain=$ANSWER
  else
    if [ "$before" = northname.test ]; then before=''; fi
    ask '  Its domain, which you have registered already' "$before" check_domain; domain=$ANSWER
  fi
  # .test exists nowhere (RFC 6761), so it stands for "no domain yet".
  if [ "$domain" = none ]; then domain=northname.test; fi
  domain=$(printf '%s' "$domain" | tr '[:upper:]' '[:lower:]')
  set_conf SHOP_DOMAIN "$domain"
  if [ "$domain" != northname.test ]; then
    say "  The shop will be at $domain and www.$domain; new versions are tried at staging.$domain first."
    ask "  Your own email address, for Let's Encrypt (customers never see it)" "$(conf ADMIN_EMAIL)" check_mail; set_conf ADMIN_EMAIL "$ANSWER"
  fi
  ask '  The country you sell from, two letters' "$(conf SHOP_COUNTRY)" check_country; set_conf SHOP_COUNTRY "$(printf '%s' "$ANSWER" | tr '[:lower:]' '[:upper:]')"
  # What belonged to the shop that was in the file: the DKIM tokens of its domain, and its user name for staging.
  if [ "$domain" != "$before" ]; then set_conf SES_DKIM ''; set_conf STAGING_USER staging; fi
}

# --- things several steps do --------------------------------------------------------------------------------------------------
# Restarts hosts that nothing depends on yet, and waits until each is back with everything that ran before. One that doesn't
# come back by itself has to show now, not at the provider's next restart.
LOOK='echo "boot: $(cat /proc/sys/kernel/random/boot_id) $(cut -d" " -f22 /proc/1/stat)"; echo "state: $(timeout 60 systemctl is-system-running --wait 2>/dev/null)"; echo "failed: $(systemctl --failed --no-legend --plain | cut -d" " -f1 | paste -sd" ")"; echo "runs: $(systemctl list-units --type=service,timer --state=active --no-legend --plain | cut -d" " -f1 | grep -E "^(ssh|nftables|fail2ban|chrony|unattended|nginx|php|mariadb|redis|pdns|wg-quick|certbot|postfix|rspamd|unbound|northname)" | sort | paste -sd" ")"'
restart_hosts() {
  local name dir now missing failed unit i far=''
  dir=$(mktemp -d)
  for name in "$@"; do
    if is_here "$name"; then say "$name is this very machine: restart it when you have finished here (reboot). Everything comes back by itself."; continue; fi
    far="$far $name"
    there "$name" "$LOOK" > "$dir/$name" || return 1
  done
  for name in $far; do there "$name" 'systemd-run --quiet --on-active=2s --timer-property=AccuracySec=100ms systemctl reboot' > /dev/null || return 1; say "$name restarts"; done
  for name in $far; do
    missing=everything; failed=''
    for i in $(seq 1 60); do
      sleep 5
      now=$(there "$name" "$LOOK" 2>/dev/null || true)
      if [ -z "$(printf '%s\n' "$now" | sed -n 's/^boot: //p')" ] || [ "$(printf '%s\n' "$now" | sed -n 's/^boot: //p')" = "$(sed -n 's/^boot: //p' "$dir/$name")" ]; then continue; fi
      missing=''
      for unit in $(sed -n 's/^runs: //p' "$dir/$name"); do case " $(printf '%s\n' "$now" | sed -n 's/^runs: //p') " in *" $unit "*) ;; *) missing="$missing $unit" ;; esac; done
      failed=$(printf '%s\n' "$now" | sed -n 's/^failed: //p')
      if [ -z "$missing$failed" ]; then break; fi
    done
    if [ "$missing" = everything ]; then bad "$name didn't come back within five minutes. Look at its console at your provider: docs/runbooks/migration.md, section 4."; return 1; fi
    if [ -n "$missing$failed" ]; then bad "$name is back, but not everything runs. Missing:$missing. Failed: $failed"; return 1; fi
    good "$name is back, and everything runs"
  done
  rm -rf "$dir"
}

nameservers() { local n; for n in ns1 ns2 ns1-spare ns2-spare; do if [ -n "$(address_of "$n")" ]; then printf '%s ' "$n"; fi; done; }
# ns1 before ns2, never both at once: one of them always answers.
follow_server() {
  local n tsig
  if [ -z "$(nameservers)" ]; then return 0; fi
  tsig=$(there server 'cat /etc/northname/secrets/tsig-northname-xfr') || return 1
  for n in $(nameservers); do run "$n" 06-powerdns-secondary.sh "$tsig" || return 1; done
}

# connect <script> <key file> <address of server in the tunnel> <server> <other>: a tunnel between the two. Only public keys
# pass through here.
connect() {
  local script=$1 file=$2 inside=$3 server=$4 other=$5 server_key other_key
  run "$server" "$script" || return 1
  run "$other" "$script" || return 1
  server_key=$(there "$server" "cat $file") && other_key=$(there "$other" "cat $file") || return 1
  run "$server" "$script" "$other_key" || return 1
  run "$other" "$script" "$server_key" || return 1
  if ! there "$other" "for i in 1 2 3 4 5; do ping -c 1 -W 2 $inside >/dev/null && exit 0; sleep 2; done; exit 1"; then
    bad "$other doesn't reach $server through the tunnel. Does the provider of $server let UDP 51820 (node) and 51821 (service box) in?"; return 1
  fi
  good 'the tunnel works'
}
connect_node() { connect 07-wireguard.sh /etc/wireguard/northname.pub 10.77.0.1 "$1" "$2"; }
connect_box() { connect 16-service-box-link.sh /etc/wireguard/nn-box.pub 10.77.1.1 "$1" "$2"; }

# New EPP client keys on node. The private halves never leave it; the public certificates are for Traficom, and for Our
# renewals in the admin, which reads them from the app's release.
new_epp_keys() {
  local env folder
  run "$1" 14-epp-client-certs.sh || return 1
  if [ "$REHEARSAL" = yes ]; then return 0; fi
  for env in test production; do for folder in docs/traficom/certs web/resources/certificates; do bring "$1" "/etc/northname/epp/$env/client.crt" "$NN_ROOT/$folder/northname-epp-$env.crt"; done; done
  say 'the public certificates are in docs/traficom/certs, ready for Traficom'
}

# install_worker <server> <node>: takes the release that server has built last to node. Server has no way into node.
install_worker() {
  local file name secret
  run "$2" 08-epp-worker.sh || return 1
  file=$(there "$1" 'ls -1t /srv/northname/ci/artifacts/epp-worker-*.tgz 2>/dev/null | head -n 1')
  [ -n "$file" ] || { bad 'server has built no release of the EPP worker yet'; return 1; }
  name=$(basename "$file")
  say "taking $name to $2"
  there "$1" "cat $file" | there_with "$2" "install -d -m 700 /root/incoming && cat > /root/incoming/$name" || return 1
  there "$2" "/usr/local/sbin/northname-epp-worker-install /root/incoming/$name" || return 1
  if [ -z "$(there "$2" 'ls /etc/northname/epp-worker/staging.env 2>/dev/null' || true)" ]; then
    secret=$(there "$1" 'cat /etc/northname/secrets/node-api-staging') || return 1
    run "$2" 08-epp-worker.sh "staging $secret" || return 1
  fi
}

# deploy_version <name> [words]: this folder's version, built there from the files here
deploy_version() {
  local name=$1 file sent
  shift
  file=$(mktemp -d)/northname-$(date +%Y%m%d-%H%M%S).tgz
  pack "$file" all || return 1
  sent=$(hand_in "$name" "$file") || return 1
  rm -rf "$(dirname "$file")"
  pipeline "$name" "/srv/northname/bin/version.sh $sent $(version) $*"
}

# Production gets back the very release it ran: only you decide when it gets another one.
restore_production() {
  local ran
  ran=$(there "$1" "sed -n 's/^production=//p' /etc/northname/releases-restored 2>/dev/null || true")
  if [ -n "$ran" ]; then pipeline "$1" "/srv/northname/bin/rebuild.sh production $ran"; fi
}

# --- backups --------------------------------------------------------------------------------------------------------------------
BACKUP_PARTS='databases secrets/etc-northname secrets/staging.env source-history.bundle'
check_backup_folder() { local need; for need in $BACKUP_PARTS; do if [ ! -e "$1/$need" ]; then echo "$1 is no complete Northname backup: $need is missing."; return; fi; done; }

send_backup() {
  local name=$1 folder part list=''
  folder=$(st folder)
  for part in databases dns storage source-history.bundle releases.txt secrets/etc-northname secrets/staging.env secrets/production.env secrets/letsencrypt.tgz; do if [ -e "$folder/$part" ]; then list="$list $part"; fi; done
  say "copying $folder to $name"
  # shellcheck disable=SC2086
  COPYFILE_DISABLE=1 tar -czf - -C "$folder" $list | there_with "$name" 'rm -rf /root/restore && install -d -m 700 /root/restore && tar --no-same-owner --no-same-permissions --warning=no-unknown-keyword -xzf - -C /root/restore && chmod -R go-rwx /root/restore'
}

# take_backup <folder> [name]: everything of the installation in one folder on this computer. Secrets in the clear.
take_backup() {
  local folder=$1 name=${2:-server} work
  if [ -e "$folder" ]; then bad "$folder is there already. Nothing was touched."; return 1; fi
  work=$folder.incomplete
  rm -rf "$work" && mkdir -p "$work/project" && chmod 700 "$work" || return 1
  say 'the project'
  pack "$work/project.tgz" all && tar -xzf "$work/project.tgz" -C "$work/project" && rm -f "$work/project.tgz" || return 1
  run "$name" 19-collect-backup.sh || return 1
  there "$name" 'cat /root/northname-backup.tar.gz' > "$work/server.tgz" && there "$name" 'rm -f /root/northname-backup.tar.gz' || return 1
  tar -xzf "$work/server.tgz" -C "$work" && mv "$work"/northname-backup/* "$work/" && rm -rf "$work/northname-backup" "$work/server.tgz" || return 1
  [ -z "$(check_backup_folder "$work")" ] || { check_backup_folder "$work" >&2; return 1; }

  cat > "$work/README-FIRST.txt" <<EOF
A FULL BACKUP OF $(conf SHOP_NAME) ($(conf SHOP_DOMAIN)), $(date +%Y-%m-%d)

To bring it back on new servers, at any provider: copy project/ somewhere and run ./northname restore in it, with this folder
as the backup. project/docs/runbooks/migration.md has the background.

  project/             every file of the source, as it stands
  source-history.*     every version of it that was pushed or installed (a git bundle, and a readable log)
  databases/           the app's databases and PowerDNS's
  dns/                 the shop's own zone and its DNSSEC signing key
  storage/             each environment's stored files
  secrets/             *** KEEP THIS OFFLINE *** API keys, passwords, TLS certificates, APP_KEY
  server-facts.txt     what was running, and where

APP_KEY, in secrets/staging.env and production.env, is the only thing that opens the credentials stored in the databases.
Don't put this folder on a drive that syncs to a cloud. A copy on a USB stick in a drawer is the point.
EOF
  mv "$work" "$folder" || return 1
  good "Done: $folder, $(du -sh "$folder" | cut -f1)"
  warn 'secrets/ holds real credentials: keep the folder offline.'
}

backups_folder() { printf '%s' "${NORTHNAME_BACKUPS:-$HOME/northname-backups}"; }
new_backup() { local folder; folder=$(backups_folder)/$(date +%Y-%m-%d-%H%M)-move; mkdir -p "$(dirname "$folder")"; take_backup "$folder" && set_st folder "$folder"; }

# --- off-site storage -------------------------------------------------------------------------------------------------------------
check_kind() { case "$1" in 1|2) ;; *) echo 'Please answer 1 or 2.' ;; esac; }
check_endpoint() { printf '%s' "$1" | grep -qE '^https://[A-Za-z0-9.-]+(:[0-9]+)?/?$' || echo 'It looks like https://s3.example.com'; }
check_bucket() { printf '%s' "$1" | grep -qE '^[a-z0-9][A-Za-z0-9./-]+$' || echo "That isn't a bucket name."; }
check_filled() { [ -n "$1" ] || echo 'This is needed.'; }
check_host() { printf '%s' "$1" | grep -qE '^[A-Za-z0-9.-]+$' || echo "That isn't a host name."; }
check_number() { printf '%s' "$1" | grep -qE '^[0-9]+$' || echo 'A number, please.'; }
check_user() { printf '%s' "$1" | grep -qE '^[A-Za-z0-9._][A-Za-z0-9._@-]*$' || echo 'Letters, digits, dots, dashes, _ and @ only.'; }
check_path() { printf '%s' "$1" | grep -qE '^[A-Za-z0-9._/~-]+$' || echo 'Letters, digits, dots, dashes and slashes only.'; }

# SFTP storage lets a server in by the server's own key, so it has to know that first.
show_storage_key() {
  local key
  if [ "$2" = new ]; then key=$(there "$1" '/srv/northname/bin/northname-backup key'); else key=$(fetch_offsite "$1" 'KEY_ONLY=1' | sed -n 's/^.*SFTP_KEY=//p'); fi
  warn "  This server signs in with a key of its own. Add this line to the storage account's SSH keys (authorized_keys):"
  say "  $key"
  wait_you '  Press Enter when it is added'
}

# The lines go to the script's standard input and nowhere else.
fetch_offsite() { local file; file=$(mktemp); { prelude "$1"; script_body 27-fetch-offsite.sh; } > "$file"; printf '%s\nEND\n' "$2" | there_with "$1" "$(cat "$file")" 2>&1; rm -f "$file"; }

# read_storage <name> <new|old>: asks where the storage is. FETCH has the lines for 27-fetch-offsite.sh, SAVE those for
# `backup:configure`. Neither is ever written down.
read_storage() {
  local name=$1 endpoint region bucket id address port user path line key
  say '  1  S3-compatible (AWS, Backblaze, Hetzner, OVH...)'
  say '  2  SFTP'
  ask '  Which kind' 1 check_kind
  if [ "$ANSWER" = 1 ]; then
    ask '  Endpoint' 'https://s3.eu-north-1.amazonaws.com' check_endpoint; endpoint=${ANSWER%/}
    region=$(printf '%s' "$endpoint" | sed -nE 's#^https://s3\.([a-z0-9-]+)\..*#\1#p')
    ask '  Region (- for none)' "${region:--}"; region=$ANSWER
    ask '  Bucket' '' check_bucket; bucket=$ANSWER
    ask '  Access key ID' '' check_filled; id=$ANSWER
    ask_secret '  Secret access key'
    FETCH="RESTIC_REPOSITORY=s3:$endpoint/$bucket
AWS_ACCESS_KEY_ID=$id
AWS_SECRET_ACCESS_KEY=$ANSWER"
    SAVE="TARGET=s3
S3_ENDPOINT=$endpoint
S3_REGION=$region
S3_BUCKET=$bucket
S3_ACCESS_KEY=$id
S3_SECRET_KEY=$ANSWER"
    if [ "$region" != - ]; then FETCH="$FETCH
AWS_DEFAULT_REGION=$region"; fi
  else
    ask '  SFTP host' '' check_host; address=$ANSWER
    ask '  Port' 22 check_number; port=$ANSWER
    ask '  Username' '' check_user; user=$ANSWER
    ask '  Folder for the backups' northname check_path; path=$ANSWER
    show_storage_key "$name" "$2"
    line=$(there "$name" "ssh-keyscan -T 10 -p $port -t ed25519 $address 2>/dev/null | grep -v '^#' | head -n 1" || true)
    [ -n "$line" ] || { bad "$address doesn't answer on port $port."; return 1; }
    say "  The storage server says it is: $(there "$name" "printf '%s\n' '$line' | ssh-keygen -lf -")"
    ask_yes '  Is that the fingerprint your storage provider publishes?' n || { bad 'Stopped: a backup must not go to a server that could be an impostor.'; return 1; }
    key=${line#* }
    FETCH="NN_SFTP_HOST=$address
NN_SFTP_PORT=$port
NN_SFTP_USER=$user
NN_SFTP_PATH=$path
NN_SFTP_HOST_KEY=$key"
    SAVE="TARGET=sftp
SFTP_HOST=$address
SFTP_PORT=$port
SFTP_USERNAME=$user
SFTP_PATH=$path
SFTP_HOST_KEY=$key"
  fi
  if [ "$2" = new ]; then
    say '  The backups are encrypted with a password. A storage that already holds this shop'"'"'s backups needs the same one.'
    ask_secret '  Password for the backups (empty: make a strong one)'
    if [ -z "$ANSWER" ]; then ANSWER=$(there "$name" 'openssl rand -base64 30 | tr +/ xy'); say '  Made one. The recovery kit in the admin shows it: save that offline.'; fi
  else
    ask_secret '  Password of the backups (from your recovery kit)'
  fi
  FETCH="$FETCH
RESTIC_PASSWORD=$ANSWER"; SAVE="$SAVE
RESTIC_PASSWORD=$ANSWER"
}

# storage_works <what the app said>: waits for the test the app has just asked the server for (its answer names the run)
storage_works() {
  local number result i
  say "$1"
  number=$(printf '%s' "$1" | sed -nE 's/.*run ([0-9]+).*/\1/p' | head -n 1)
  if [ -z "$number" ]; then return 1; fi
  say 'testing the storage...'
  result=''
  # The server does one run at a time, so a backup that is busy goes first.
  for i in $(seq 1 60); do
    there server '/srv/northname/bin/northname-backup run' > /dev/null 2>&1 || true
    result=$(artisan server "backup:status $number")
    if ! printf '%s' "$result" | grep -qE "last run: $number storage_test (requested|running)"; then break; fi
    sleep 5
  done
  if printf '%s' "$result" | grep -q "last run: $number storage_test succeeded"; then good 'The storage works.'; return 0; fi
  bad "$(printf '%s\n' "$result" | grep -E '^(last run|error)' || true)"
  return 1
}

set_storage() {
  local status there_now
  status=$(artisan server backup:status)
  say "$status"
  there_now=$(printf '%s\n' "$status" | sed -n 's/^storage: //p')
  case "$there_now" in ''|'not set up'*) there_now='' ;; esac
  if [ -n "$there_now" ]; then
    # A rehearsal's copy is cut off from the internet by now. Only a storage of the rehearsal's own can be tried.
    if [ "$REHEARSAL" = yes ] && ! printf '%s' "$there_now" | grep -q '10\.99\.'; then grey 'This copy is offline, so the real storage is not tried.'; return 0; fi
    # It came along with the data, so this server still has to prove that it gets in.
    if storage_works "$(artisan server 'backup:configure --test')"; then ask_yes 'Use other storage instead?' n || return 0
    else
      case "$there_now" in sftp:*) show_storage_key server new; if storage_works "$(artisan server 'backup:configure --test')"; then return 0; fi ;; esac
      ask_yes 'It does not work. Enter other details?' || { bad 'The nightly backups have no working storage.'; return 1; }
    fi
  else
    say "The nightly backups need storage outside your servers' provider: a few hundred MB is plenty."
    if ! ask_yes 'Do you have it at hand? (docs/runbooks/migration.md, section 8, says how to make it)'; then
      warn 'Until then nothing is backed up at night. Run ./northname storage when you have it.'
      if [ -f "$ST" ]; then set_st skipped "$(st skipped)|Off-site backups (./northname storage when you have the storage)"; fi
      return 0
    fi
  fi
  while :; do
    read_storage server new || return 1
    if storage_works "$(printf '%s\n' "$SAVE" | artisan_with server backup:configure)"; then break; fi
    ask_yes 'That did not work. Try other details?' || { bad 'The nightly backups have no working storage.'; return 1; }
  done
  warn 'Two things in the admin (they need your authenticator app), and then it runs by itself every night:'
  say '  1. Settings > Backups > Show recovery kit. Save it offline, then confirm that you have.'
  say '  2. Switch "Backups enabled" on and save. System > Backups > Back up now makes the first one.'
}

restore_offsite() {
  local answer
  title 'The off-site storage that holds the backup'
  while :; do
    if read_storage "$1" old; then
      answer=$(fetch_offsite "$1" "$FETCH")
      say "$answer"
      if printf '%s' "$answer" | grep -q 'off-site backup fetched'; then return 0; fi
    fi
    ask_yes 'That did not work. Try again?' || { bad 'No backup to restore.'; return 1; }
  done
}

# --- the steps where you act ------------------------------------------------------------------------------------------------------
# The registry above the shop's own domain: one of its nameservers, and where its owner changes things there.
registry() { local s; s=$(there server "dig +short +time=3 +tries=2 ${1#*.}. NS | grep -v '^;' | head -n 1" 2>/dev/null | sed 's/\.$//'); printf '%s' "${s:-a.${1#*.}}"; }
at_registry() { case "$(conf SHOP_DOMAIN)" in *.fi) echo 'In the Traficom e-service' ;; *) echo 'At the registrar of your domain' ;; esac; }

# confirm_registry <what> <function that prints what is still to do>
confirm_registry() {
  local todo
  while :; do
    todo=$("$2")
    if [ -z "$todo" ]; then good "The registry has it right: $1."; return 0; fi
    warn "$todo"
    if [ -n "$NN_ANSWERS" ]; then grey '  (a rehearsal changes nothing at a registry)'; return 0; fi
    ask 'Enter = look again, g = go on now and let it settle by itself' ''
    if [ "$ANSWER" = g ]; then return 0; fi
  done
}

glue_todo() {
  local domain answer n r kind type want there_now wrong=''
  domain=$(conf SHOP_DOMAIN)
  answer=$(there server "dig +norec +time=3 +tries=2 @$(registry "$domain") $domain NS 2>/dev/null" || true)
  for n in ns1 ns2; do
    r=$(prefix_of $n)
    for kind in V4 V6; do
      want=$(conf "${r}_$kind"); type=A; if [ $kind = V6 ]; then type=AAAA; fi
      there_now=$(printf '%s\n' "$answer" | awk -v n="$n.$domain." -v t=$type '$1 == n && $4 == t { print $5; exit }')
      if [ "$there_now" != "$want" ]; then wrong="$wrong
    $n.$domain  $type  ${there_now:-(none)}  ->  ${want:-(none)}"; fi
    done
  done
  if [ -n "$wrong" ]; then printf "%s, %s, nameservers: change these addresses.%s\nUntil then nothing changes for anybody. The registry usually follows within the hour." "$(at_registry)" "$domain" "$wrong"; fi
}

old_key_todo() {
  local domain at ours old
  domain=$(conf SHOP_DOMAIN)
  at=$(there server "dig +norec +short +time=3 +tries=2 @$(registry "$domain") $domain DS 2>/dev/null" | grep -E '^[0-9]+ [0-9]+ [0-9]+ ' || true)
  ours=$(there server "pdnsutil export-zone-ds $domain 2>/dev/null | sed -nE 's/.* IN DS ([0-9]+) .*/\1/p' | sort -u" || true)
  old=$(printf '%s\n' "$at" | while read -r tag rest; do if [ -n "$tag" ] && ! printf '%s\n' "$ours" | grep -qx "$tag"; then printf '\n    %s %s' "$tag" "$rest"; fi; done)
  if [ -n "$old" ]; then printf 'The registry still has a DNSSEC key (DS record) that is not this shop'"'"'s:%s\n%s, remove it, and wait 15 minutes after that: with it, %s stops working for most people once the new nameservers take over.' "$old" "$(at_registry)" "$domain"; fi
}

new_key_todo() {
  local domain at ours
  domain=$(conf SHOP_DOMAIN)
  ours=$(there server "pdnsutil export-zone-ds $domain 2>/dev/null | sed -nE 's/.* IN DS ([0-9]+ 13 2 [0-9A-Fa-f]+).*/\1/p' | head -n 1" || true)
  at=$(there server "dig +norec +short +time=3 +tries=2 @$(registry "$domain") $domain DS 2>/dev/null" | tr -d ' \n' || true)
  if [ -z "$ours" ] || ! printf '%s' "$at" | grep -qiF "$(printf '%s' "$ours" | tr -d ' ')"; then printf '%s, %s, DNSSEC: add this DS record (key tag, algorithm, digest type, digest):\n    %s' "$(at_registry)" "$domain" "$ours"; fi
}

# A shop without nameservers of its own: its names are made wherever its domain is looked after.
names_todo() {
  local domain n at wrong='' server
  domain=$(conf SHOP_DOMAIN); server=$(conf SERVER_V4)
  for n in "$domain" "www.$domain" "staging.$domain"; do
    at=$(there server "dig @1.1.1.1 +short +time=3 +tries=2 $n A | grep -E '^[0-9.]+\$' | tail -n 1" || true)
    if [ "$at" != "$server" ]; then wrong="$wrong
    $n  A  $server$(if [ -n "$at" ]; then echo "   (now $at)"; fi)"; fi
  done
  if [ -n "$wrong" ]; then printf 'Where the DNS of %s is looked after, make these records:%s' "$domain" "$wrong"; fi
}

show_allowlists() {
  local answer
  if in_run server; then warn 'Dynadot, Tools > API: add this address, if Dynadot sells your domains:'; say "    $(address_of "$(present_name server)")"; fi
  if in_run node; then warn 'Traficom, both EPP accounts (test and production): add this address:'; say "    $(address_of "$(present_name node)")"; fi
  wait_you
  # The new server's copy of the app reads the balance, so a wrong address shows now and not after the switch.
  while in_run server && [ "$(st source)" != none ] && [ "$REHEARSAL" = no ]; do
    answer=$(artisan "$(present_name server)" dynadot:check-balance)
    if printf '%s' "$answer" | grep -qE 'Dynadot (balance:|reported|is not set up)'; then good "$answer"; return 0; fi
    warn "$answer"
    ask_yes 'Ask Dynadot again? (n = go on, and look at it later)' || return 0
  done
}

show_epp_steps() {
  warn '1. Traficom, EPP account (test): upload docs/traficom/certs/northname-epp-test.crt'
  warn '   Traficom, EPP account (production): upload docs/traficom/certs/northname-epp-production.crt'
  warn "2. Admin > Settings > Registries: enter the EPP password. It is sealed to the new worker's own key."
  warn '3. Admin > Catalogue > Endings: switch .fi on, if it is off there.'
  say ".fi orders wait in the queue until this is done; nothing is lost. The worker of this version reaches Traficom's test registry only (README, Where it stands)."
  wait_you
}

# The link makes whoever opens it an owner, so it is for your eyes only.
make_owner() {
  local mail=$1
  title 'Your sign-in to the admin'
  if [ -n "$NN_ANSWERS" ]; then grey "  (a rehearsal makes no sign-in: ./northname owner you@example.com does)"; return 0; fi
  if [ -z "$mail" ]; then ask '  Your email address (it is your user name there)' "$(conf ADMIN_EMAIL)" check_mail; mail=$ANSWER; fi
  there server "${IN_OWNER}northname:staff-invite '$(printf '%s' "$mail" | tr -d "'")' --role=owner"
}

show_shop() {
  local domain address
  domain=$(conf SHOP_DOMAIN); address=http://$(conf SERVER_V4)/
  if [ "$domain" != northname.test ]; then address=https://staging.$domain/; if [ -z "$(there server "ls /etc/letsencrypt/live/staging.$domain/fullchain.pem 2>/dev/null" || true)" ]; then address=http://staging.$domain/; fi; fi
  title "$(conf SHOP_NAME) is at $address"
  say '  It has a door of its own, so that no stranger and no search engine finds it before you open it:'
  say "    user      $(v=$(conf STAGING_USER); echo "${v:-staging}")"
  if [ -n "$NN_ANSWERS" ]; then say '    password  (not shown in a rehearsal)'; else say "    password  $(there server 'cat /etc/northname/secrets/staging-basic-auth')"; fi
  if [ "$(conf DEMO)" = yes ]; then say "  \"What you can try\", at the top of every page, says what there is to do."; fi
  say "  The admin is at ${address}admin"
}

# --- the steps ------------------------------------------------------------------------------------------------------------------
# step <id> <auto|you> <title> <function>
step() { STEP_IDS+=("$1"); STEP_WHO+=("$2"); STEP_TITLES+=("$3"); STEP_DO+=("$4"); }

do_check() { run_all 00-check.sh $(new_names); }
do_base() { run_all 01-base.sh $(new_names); }
do_ssh() {
  local n
  for n in $(new_names); do
    if ! is_here "$n"; then run "$n" 02-ssh.sh || return 1; continue; fi
    # On this very machine it can only be done when you came in with a key.
    if [ -s /root/.ssh/authorized_keys ] && [ -n "${SSH_CLIENT:-}" ] && run "$n" 02-ssh.sh; then continue; fi
    warn 'This server still lets people in with a password. Put your key on it (ssh-copy-id), log in with it, and run: ./northname run 02-ssh.sh'
    set_st skipped "$(st skipped)|Logins with a key only (./northname run 02-ssh.sh, once you log in with a key)"
  done
}
do_quirks() { run_all 12-grub-bios-boot.sh $(new_names); run_all 09-ipv6-gateway.sh $(new_names); }
do_firewall() { firewall $(new_names); }

do_boxlink() { switch_to box; firewall server; connect_box server box; }
do_box() { run box 15-service-box.sh "$(there server 'cat /etc/northname/secrets/box-api')"; }
do_boxcerts() { there box-spare 'tar -C /var/lib/northname-box -cz certs acme' | there_with box 'tar -C /var/lib/northname-box -xz && northname-box retry' > /dev/null; }
do_boxnames() { run server 05-powerdns-primary.sh; there box 'northname-box retry' || true; }
do_boxptr() {
  local domain; domain=$(conf SHOP_DOMAIN)
  warn "At the provider of the box, set the reverse name (PTR) of $(conf BOX_V4)$(v=$(conf BOX_V6); [ -z "$v" ] || echo " and $v") to"
  say "    mx1.$domain"
  say 'Many mail servers want nothing to do with an address that has no name.'
  say "Mail to support@ and abuse@ at $domain now reaches the admin (Support, Abuse). Put support@$domain in Settings > Email > Support address, and customers can answer by email."
  if [ -z "$(conf NS1_V4)" ]; then warn "Where the DNS of $domain is looked after, make fwd, park and mx1 (A $(conf BOX_V4)) and an MX record: 10 mx1.$domain"; fi
  wait_you
}

do_backup() { new_backup; }
do_restore1() {
  local target; target=$(new_name server)
  if [ "$(st source)" = offsite ]; then restore_offsite "$target"; else send_backup "$target"; fi
  run "$target" 20-restore-backup.sh
}
do_restore2() { run "$(new_name server)" 20-restore-backup.sh; }
do_stack() { run "$(new_name server)" 04-app-stack.sh; }
do_primary() { run "$(new_name server)" 05-powerdns-primary.sh; }
do_pipeline() { local part target; target=$(new_name server); for part in 10-ci-pipeline 13-node-api 21-dns-hosting; do run "$target" $part.sh; done; }
do_eppkeys() { new_epp_keys "$(new_name node)"; }
do_deploy() {
  local target; target=$(new_name server)
  deploy_version "$target" "$(if in_run node || in_use NODE; then echo worker; fi)"
  if [ "$(st source)" != none ]; then restore_production "$target"; fi
}
do_seed() {
  there server "cd /srv/northname/staging/current && runuser -u nn-staging -- /usr/bin/php artisan db:seed --class='Database\\Seeders\\CatalogueSeeder' --force"
  if [ "$(conf DEMO)" = yes ]; then there server 'cd /srv/northname/staging/current && runuser -u nn-staging -- /usr/bin/php artisan demo:start'; fi
}
do_jobs() {
  local target; target=$(new_name server)
  run "$target" 22-backups.sh; run "$target" 18-geoip-data.sh
  # Only prepared here, so that connecting node after the switch needs nothing from the internet.
  if in_use NODE || in_run node; then run "$target" 07-wireguard.sh; fi
  there "$target" '/srv/northname/bin/northname-geoip-update >/dev/null 2>&1' || warn 'The country data for the fraud checks could not be fetched now; a timer tries again.'
}
do_tunnel_new() { connect_node "$(new_name server)" "$(new_name node)"; }
do_worker_new() { install_worker "$(new_name server)" "$(new_name node)"; }
do_allowns() { firewall server; run server 05-powerdns-primary.sh; }
do_secondaries() { local tsig n; tsig=$(there server 'cat /etc/northname/secrets/tsig-northname-xfr'); for n in $(roles); do case $n in ns*) run "$(new_name "$n")" 06-powerdns-secondary.sh "$tsig" ;; esac; done; }
do_restart() { local r names=''; for r in $(roles); do names="$names $(present_name "$r")"; done; restart_hosts $names; }
do_publishns() { local n; for n in $(roles); do case $n in ns*) switch_to "$n" ;; esac; done; firewall server; run server 05-powerdns-primary.sh; follow_server; }
do_oldkey() { confirm_registry 'no DNSSEC key of an earlier installation' old_key_todo; }
do_glue() { confirm_registry 'the addresses of both nameservers' glue_todo; }
do_newkey() { confirm_registry 'the DNSSEC key' new_key_todo; }
do_names() { confirm_registry "the shop's names" names_todo; }
do_allow() { show_allowlists; }

# What was pushed to the old server after the new one was built goes to the new one too: it must not run older code on the
# newest data. A move can take days, when it waits for you.
do_close() {
  warn 'From here until the new server is open (some ten minutes) visitors see "back shortly". Domains, and the websites and email of your customers, are not affected.'
  ask_yes 'Go on now?' || { bad 'Stopped before closing anything.'; return 1; }
  if [ "$(as_deploy server 'git -C /srv/northname/source log -1 --format=%ct')" -gt "$(as_deploy server-spare 'git -C /srv/northname/source log -1 --format=%ct')" ]; then
    warn 'Something was installed on the old server after the new one was built, so the new one gets it now.'
    deploy_version server-spare
  fi
  # Noted first: if closing stops halfway, visitors already see the maintenance page.
  set_st closing yes
  run server 23-standby.sh
}
do_final() { new_backup; send_backup server-spare; run server-spare 20-restore-backup.sh; restore_production server-spare; }
do_golive() {
  if [ "$(st old)" != yes ] && [ "$(st source)" != none ]; then
    warn 'Two servers must never run the same shop at once: both would renew domains and send emails.'
    ask_yes 'Is the old server gone for good (lost, switched off or wiped)?' n || { bad 'Switch the old server off first.'; return 1; }
  fi
  if [ "$(st old)" = yes ]; then ask_yes 'The new server has everything. Open it now?' || { bad 'Not opened yet.'; return 1; }; fi
  # A rehearsal's copy has real credentials: offline before it goes live. A new shop has none.
  if [ "$REHEARSAL" = yes ] && [ "$(st source)" != none ]; then rehearsal_offline || return 1; fi
  switch_to server; if in_run node; then switch_to node; fi
  run server 05-powerdns-primary.sh
  run server 24-go-live.sh
}
rehearsal_offline() {
  if [ -n "$(conf JUMP)" ]; then at_jump 'northname-rehearsal unplug' 2>/dev/null || true; fi
  # Seen from the copy itself: whether it can get out is what counts.
  if there "$(present_name server)" 'timeout 6 bash -c "exec 3<>/dev/tcp/1.1.1.1/443" 2>/dev/null'; then
    bad 'This copy holds real credentials and still reaches the internet. Cut it off first: northname-rehearsal unplug'; return 1
  fi
  say 'the copy is cut off from the internet'
}
at_jump() { ssh -o BatchMode=yes -o ConnectTimeout=15 -o "UserKnownHostsFile=\"$NN_KNOWN\" \"$NN_INFRA/known_hosts\" ~/.ssh/known_hosts" "$(conf JUMP)" "$1" < /dev/null; }
do_follow() { follow_server; }
do_tunnel_server() { connect_node server node; }
do_boxlink_server() { connect_box server box; }
do_tunnel_node() { switch_to node; firewall server; connect_node server node; }
do_worker_node() { deploy_worker server node; }
do_epp() { show_epp_steps; }
do_https() {
  # An empty rehearsal can't get certificates: to the rest of the world its names lead elsewhere.
  if [ "$REHEARSAL" = yes ] && [ "$(st source)" = none ]; then grey 'A rehearsal goes on without certificates.'; else run server 11-tls-certificates.sh; fi
  run server 04-app-stack.sh
}
do_staff() { make_owner ''; show_shop; if [ -z "$NN_ANSWERS" ]; then wait_you 'Note them down. Press Enter to go on'; fi; }
do_verify() { NN_VERBOSE=yes; run_all 25-verify.sh $(present_roles); }
do_record() {
  push_project 'the addresses of the servers'
  # Run on the server that has just been replaced? Then the project moves along, with its addresses, to where it is needed.
  if [ "$(st old)" = yes ] && in_run server && is_here server-spare; then
    say "taking the project's folder to the new server"
    tar -czf - -C "$NN_ROOT" --exclude=./infra/logs . | there_with server "umask 022; mkdir -p '$NN_ROOT' && tar --no-same-owner --no-same-permissions -xzf - -C '$NN_ROOT'; [ -e /usr/local/bin/northname ] || ln -s '$NN_ROOT/northname' /usr/local/bin/northname"
    warn "From now on ./northname belongs on the new server, in $NN_ROOT."
  fi
}
do_storage() { set_storage; }

# deploy_worker <server> <node>: builds the worker's release from this folder and takes it to node
deploy_worker() {
  local file sent
  file=$(mktemp -d)/epp-worker-$(date +%Y%m%d-%H%M%S).tgz
  pack "$file" epp-worker || return 1
  sent=$(hand_in "$1" "$file") || return 1
  rm -rf "$(dirname "$file")"
  pipeline "$1" "/srv/northname/bin/ci-deploy.sh epp-worker $sent setup" || return 1
  install_worker "$1" "$2"
}
# push_project <message>: everything but the app and the worker into the push history, so that every backup has it
push_project() {
  local file sent
  file=$(mktemp -d)/project-$(date +%Y%m%d-%H%M%S).tgz
  pack "$file" project || return 1
  sent=$(hand_in server "$file") || return 1
  rm -rf "$(dirname "$file")"
  pipeline server "/srv/northname/bin/ci-deploy.sh project $sent \"$(clean_message "$1")\""
}
# What can stand in a message between double quotes in a shell command
clean_message() { local m; m=$(printf '%s' "$1" | LC_ALL=C tr -cd 'A-Za-z0-9 ._:#()/-' | cut -c 1-200); m=$(trim "$m"); printf '%s' "${m:-push}"; }

build_steps() {
  local r ns='' node=no box=no server=no restores=no old names=no domain
  STEP_IDS=(); STEP_WHO=(); STEP_TITLES=(); STEP_DO=()
  for r in $(roles); do case $r in ns*) ns="$ns $r" ;; node) node=yes ;; box) box=yes ;; server) server=yes ;; esac; done
  old=$(st old); if [ "$(st source)" != none ]; then restores=yes; fi
  domain=$(conf SHOP_DOMAIN); if [ "$domain" != northname.test ]; then names=yes; fi

  step check auto 'Check that everything needed is there' do_check
  step base auto 'Prepare: name, updates, clock, protection against password guessing' do_base
  step ssh auto 'Allow logins with a key only' do_ssh
  step quirks auto 'Work around known faults of providers (boot loader, IPv6 gateway)' do_quirks
  step firewall auto 'Close every port that is not needed' do_firewall

  if [ $box = yes ]; then
    step boxlink auto 'Connect it to server through a tunnel of its own' do_boxlink
    step box auto 'Install web forwarding, certificates and mail' do_box
    if [ "$old" = yes ]; then step boxcerts auto 'Bring the certificates over, so that no forwarded site is without one' do_boxcerts; fi
    step restart auto 'Restart it, to see that everything comes back by itself' do_restart
    step boxnames auto 'Publish its names, have the mail of your domain come to it, and get the certificates' do_boxnames
    step boxptr you 'At the provider: the reverse name of its addresses' do_boxptr
  fi

  if [ $server = yes ]; then
    if [ "$(st source)" = now ]; then step backup auto 'Take a full backup of the running server' do_backup; fi
    if [ $restores = yes ]; then step restore1 auto 'Put the backup there: passwords, keys and certificates first' do_restore1; fi
    step stack auto 'Install the web server, PHP, the database and Redis' do_stack
    if [ $restores = yes ]; then step restore2 auto 'Restore the databases, the DNS zones and the push history' do_restore2; fi
    step primary auto 'Set up the DNS server with its signing key' do_primary
    step pipeline auto 'Install the deploy pipeline and DNS hosting' do_pipeline
    if [ $node = yes ]; then step eppkeys auto 'Make the EPP client keys on node' do_eppkeys; fi
    step deploy auto "Build version $(version) and start it" do_deploy
    if [ $restores = no ]; then step seed auto "$(if [ "$(conf DEMO)" = yes ]; then echo 'Fill the demo: endings, prices, a customer with domains'; else echo 'Fill the catalogue with the first endings and their costs'; fi)" do_seed; fi
    step jobs auto 'Install backups, monitoring and the country data' do_jobs
  fi

  if [ $server = yes ] && [ $node = yes ]; then
    step tunnel auto 'Connect node to server through an encrypted tunnel' do_tunnel_new
    step worker auto 'Install the EPP worker on node' do_worker_new
  fi

  if [ -n "$ns" ]; then
    # A server that stays, or is still to be replaced, has to let the new nameservers in first.
    if [ "$old" = yes ] || [ $server = no ]; then step allowns auto 'Let the new nameservers copy the zones from the server in use' do_allowns; fi
    step secondaries auto 'Set up the nameservers with every zone' do_secondaries
    step restart auto 'Restart, to see that everything comes back by itself' do_restart
    if [ "$old" = yes ]; then step publishns auto 'Publish the new nameserver addresses' do_publishns; fi
    if [ $restores = no ] && [ $server = yes ]; then step oldkey you "$(at_registry): no DNSSEC key of an earlier installation" do_oldkey; fi
    step glue you "$(at_registry): the addresses of the nameservers" do_glue
    if [ $restores = no ] && { [ $server = yes ] || [ "$old" = no ]; }; then step newkey you "$(at_registry): the DNSSEC key" do_newkey; fi
  fi
  if [ $server = yes ] && [ -z "$ns" ]; then
    if ! is_here "$(present_name server)"; then step restart auto 'Restart, to see that everything comes back by itself' do_restart; fi
    if [ $names = yes ] && [ -z "$(conf NS1_V4)" ]; then step names you "Where your domain's DNS is looked after: the shop's names" do_names; fi
  fi

  if [ "$(conf DEMO)" != yes ] && { [ $server = yes ] || [ $node = yes ]; }; then step allow you 'At Dynadot and Traficom: let the new addresses in' do_allow; fi

  if [ $server = yes ]; then
    if [ "$old" = yes ]; then
      step close auto 'Close the old server: visitors get a maintenance page, nothing writes any more' do_close
      step final auto 'Take the last backup and bring its data to the new server' do_final
    fi
    step golive auto 'Open it' do_golive
    if [ -n "$(conf NS1_V4)" ] && { [ "$old" = yes ] || [ "$ns" != ' ns1 ns2' ]; }; then step follow auto 'Point the nameservers at the new server; every visitor follows within minutes' do_follow; fi
    if [ $node = no ] && in_use NODE; then step tunnel auto 'Connect node to the new server' do_tunnel_server; fi
    if in_use BOX; then step boxlink auto 'Connect the service box to the new server' do_boxlink_server; fi
  fi
  if [ $node = yes ] && [ $server = no ]; then
    step eppkeys auto 'Make the EPP client keys on the new node' do_eppkeys
    step tunnel auto 'Connect the new node to server; an old one is cut off' do_tunnel_node
    step worker auto 'Install the EPP worker on the new node' do_worker_node
    step restart auto 'Restart it, to see that everything comes back by itself' do_restart
  fi
  if [ $node = yes ]; then step epp you 'At Traficom and in the admin: the EPP certificates and password' do_epp; fi
  if [ $server = yes ] && [ $names = yes ]; then step https auto 'Make sure the sites have certificates' do_https; fi
  step verify auto 'Check everything, from inside and outside' do_verify
  step record auto 'Keep the addresses in the push history, so every backup has them' do_record
  if [ $server = yes ] && [ "$(conf DEMO)" != yes ]; then step storage you 'Off-site backups: check or enter the storage' do_storage; fi
  if [ $server = yes ] && [ $restores = no ]; then step staff you 'Your sign-in, and where everything is' do_staff; fi
}

show_steps() {
  local i mark
  for i in "${!STEP_IDS[@]}"; do
    mark='    '; if [ "${STEP_WHO[$i]}" = you ]; then mark='you '; fi
    if is_done "${STEP_IDS[$i]}"; then grey "$(printf '  %2d  done  %s' $((i + 1)) "${STEP_TITLES[$i]}")"; else printf '  %2d  %s  %s\n' $((i + 1)) "$mark" "${STEP_TITLES[$i]}"; fi
  done
}

# Whether the old server has closed, or has begun to.
can_go_back() { [ "$(st old)" = yes ] && [ "$(st closing)" = yes ]; }

# Undoes a move that can't be finished: the old server opens again as it was when it closed.
go_back() {
  if is_done golive; then ask_yes 'The new server has been open: what customers did there since is lost. Go back all the same?' n || return 1; fi
  if [ "$(conf SERVER_V4)" = "$(st new_server)" ]; then
    # Never two at once: the new server closes first.
    if ! run server 23-standby.sh; then ask_yes "The new server didn't close. Switch it off at its provider. Is it off?" n || return 1; fi
    switch_to server back; if in_run node; then switch_to node back; fi
  fi
  run server 24-go-live.sh && run server 05-powerdns-primary.sh && follow_server || return 1
  if ! in_run node && is_done tunnel; then connect_node server node || return 1; fi
  set_st closing no
  set_st "done" "$(for r in $(st 'done'); do case $r in (close|final|golive|follow|https|verify|record|storage) ;; (tunnel) if in_run node; then printf 'tunnel '; fi ;; (*) printf '%s ' "$r" ;; esac; done)"
  good 'The old server is in use again. The new one stays as it is, closed: run ./northname again to go on with the move.'
}

do_steps() {
  local i id code next maskip name
  for i in "${!STEP_IDS[@]}"; do
    id=${STEP_IDS[$i]}
    if is_done "$id"; then continue; fi
    title "Step $((i + 1)) of ${#STEP_IDS[@]}: ${STEP_TITLES[$i]}"
    while :; do
      # In a shell of its own, with set -e, and not as part of a condition, where bash would forget about set -e.
      ( set -e; "${STEP_DO[$i]}" )
      code=$?
      if [ $code = 0 ]; then break; fi
      bad "This step stopped."
      set_st trouble "$(st trouble)|Stopped at: ${STEP_TITLES[$i]}"
      if [ -n "$NN_ANSWERS" ]; then exit 1; fi
      # Without these the new server would open with old data, or beside the old one.
      maskip=yes; case $id in restore1|restore2|close|final|golive) maskip=no ;; esac
      ask "Enter = try this step again$([ $maskip = no ] || echo ', s = skip it'), q = stop here (./northname goes on later)$(if can_go_back; then echo ', b = back to the old server'; fi)" ''
      next=$ANSWER
      if [ "$next" = q ]; then say 'Stopped. Nothing is lost: the next ./northname goes on at this step.'; exit 1; fi
      if [ "$next" = b ] && can_go_back; then go_back; exit 1; fi
      if [ "$next" = s ] && [ $maskip = yes ]; then set_st skipped "$(st skipped)|${STEP_TITLES[$i]}"; break; fi
    done
    set_st 'done' "$(st 'done') $id"
  done
  title 'Done'
  for name in $(present_roles); do printf '  %-7s %-16s %s\n' "$name" "$(address_of "$name")" "$(conf "$(prefix_of "$name")_V6")"; done
  st skipped | tr '|' '\n' | sed '/^$/d; s/^/  skipped: /'
  if [ "$(st old)" = yes ]; then
    warn 'Leave what you have replaced running for a week. Then run ./northname retire: it wipes the keys and data, and you cancel at the provider.'
    if [ -n "$(st folder)" ]; then say "The last backup of the old server is in $(st folder). It holds secrets: keep it offline."; fi
  fi
  save_drill || true
  mv "$ST" "$ST-finished-$(date +%Y%m%d-%H%M)"
}

# A rehearsal, or bringing the shop back for real, goes into the record of drills (System > Drills in the admin, P56): how
# long it took and what went wrong. A rehearsal's own servers are thrown away, so its record is kept by the server in use.
save_drill() {
  local minutes kind from trouble result summary notes command jump
  if [ "$(st source)" = none ]; then return 0; fi
  minutes=$(( ($(date +%s) - $(st started)) / 60 + 1 ))
  if [ "$REHEARSAL" = no ]; then kind=move; elif in_run server; then kind=rebuild; else kind=other; fi
  case "$(st source)" in now) from='a backup taken from the running server' ;; offsite) from='the off-site backup' ;; *) from='a backup folder' ;; esac
  trouble=$(printf '%s|%s' "$(st trouble)" "$(st skipped)" | tr '|' '\n' | sed '/^$/d')
  if [ -z "$trouble" ]; then result=worked; else result=trouble; fi
  summary="$([ "$REHEARSAL" = no ] || printf 'Rehearsal: ')$(roles | sed 's/ /, /g') installed from $from"
  notes="Done with the northname tool, version $(version).
$trouble"
  if [ -z "$NN_ANSWERS" ]; then ask 'What was learned, or has to change? One line for the record of drills (Enter = nothing)' ''; notes="$notes
$ANSWER"; fi
  command="drill:record $kind $result $(printf '%s' "$summary" | base64 | tr -d '\n') --notes=$(printf '%s' "$notes" | base64 | tr -d '\n') --minutes=$minutes --encoded"
  jump=$(conf JUMP)
  if [ "$REHEARSAL" = no ]; then artisan server "$command"
  # From inside the rehearsal nothing gets out any more: northname.ps1 finds it here and hands it on.
  elif [ -n "$jump" ] && is_one_of_them; then printf '%s%s\n' "$IN_OWNER" "$command" > "$NN_STATE_DIR/drill"
  elif [ -n "$jump" ]; then at_jump "$IN_OWNER$command" || true; fi
}

# --- starting a run ---------------------------------------------------------------------------------------------------------------
# start_run: what was asked is in a draft of hosts.conf; it takes the place of the real one when you say so.
start_run() {
  local before=$1 draft=$NN_HOSTS
  build_steps
  title "The ${#STEP_IDS[@]} steps"
  show_steps
  say ''
  if printf '%s\n' "${STEP_WHO[@]}" | grep -q you; then say "The steps marked 'you' need you, here or at another website; the others run by themselves."; fi
  say 'If the connection drops or this computer falls asleep, run ./northname again: it goes on where it was.'
  if ! ask_yes 'Start?'; then rm -f "$draft" "$ST"; say 'Nothing was changed.'; exit 0; fi
  if [ -f "$before" ]; then cp "$before" "$NN_STATE_DIR/hosts-before-$(date +%Y%m%d-%H%M%S).conf"; set_st before "$(ls -1t "$NN_STATE_DIR"/hosts-before-*.conf | head -n 1)"; fi
  cat "$draft" > "$before"
  rm -f "$draft"
  NN_HOSTS=$before
  set_st started "$(date +%s)"
  do_steps
}

# begin <roles> <old: yes|no>: the draft, and an empty state
begin() {
  local r
  mkdir -p "$NN_STATE_DIR"
  REAL_HOSTS=$NN_HOSTS
  if [ -f "$NN_HOSTS" ]; then cat "$NN_HOSTS" > "$NN_STATE_DIR/hosts.draft"; else cat "$NN_INFRA/hosts.example.conf" > "$NN_STATE_DIR/hosts.draft"; fi
  NN_HOSTS=$NN_STATE_DIR/hosts.draft
  printf 'roles=%s\nold=%s\nsource=none\nfolder=\ndone=\nskipped=\ntrouble=\nclosing=no\n' "$1" "$2" > "$ST"
  # Addresses that are about to be replaced don't count as taken.
  FORGOTTEN=''; if [ "$2" = no ]; then for r in $1; do FORGOTTEN="$FORGOTTEN $(prefix_of "$r")_V4"; done; fi
}
finish_reading() { local r; for r in $(roles); do set_st "new_$r" "$(address_of "$(new_name "$r")")"; done; }

# An unfinished run comes first.
go_on() {
  local options='y n'
  [ -f "$ST" ] && [ -n "$(st started)" ] || { rm -f "$ST"; return 0; }
  build_steps
  title "A run is not finished yet"
  show_steps
  if can_go_back; then options='y n b'; fi
  ask_choice "Go on with it? (y = yes, n = no$(if can_go_back; then echo ', b = back to the old server'; fi))" y $options
  case "$ANSWER" in
    y) do_steps; exit 0 ;;
    b) go_back; exit $? ;;
  esac
  if can_go_back; then bad 'The old server is closed. Go on, or go back to it: neither can be left half done.'; exit 1; fi
  ask_yes 'Forget it? What it did on the servers stays' n || exit 0
  if ! is_done publishns && ! is_done golive && ! is_done tunnel && [ -f "$(st before)" ]; then cat "$(st before)" > "$NN_HOSTS"; say 'hosts.conf is as it was before that run.'; fi
  rm -f "$ST"
}

# Whether this machine could be a server itself, by the look of it.
could_be_server() { [ "$(uname -s)" = Linux ] && [ "$(id -u)" = 0 ] && [ "$(sed -n 's/^ID=//p' /etc/os-release 2>/dev/null)" = debian ] && [ "$(ps -p 1 -o comm= 2>/dev/null)" = systemd ]; }

ask_this_machine() {
  NN_THIS=''
  if could_be_server; then
    if ask_yes "Is this machine ($(hostname)) the server to install on?"; then NN_THIS=server; fi
  elif [ "$(uname -s)" = Linux ] && [ "$(id -u)" != 0 ] && [ "$REHEARSAL" = no ]; then
    say "This computer reaches the servers over ssh. To install on this very machine, run it as root."
  fi
}

cmd_install() {
  local what=$1 roles=server r
  if [ -f "$NN_HOSTS" ] && [ "$REHEARSAL" = no ] && [ -n "$(conf SERVER_V4)" ]; then
    warn "This folder already looks after $(conf SHOP_NAME) at $(conf SERVER_V4). A new installation makes it forget that one."
    ask_yes 'Is that what you want? (To put a backup on new servers: ./northname restore)' n || exit 0
  fi
  if [ -z "$what" ]; then
    title 'What would you like?'
    say '  1  To look around: a demo. One server is enough; no domain and no account anywhere. Its registry, its payments and its'
    say '     emails are made up, and every page says so.'
    say '  2  A shop of your own.'
    ask_choice 'Choose' 1 1 2
    if [ "$ANSWER" = 1 ]; then what=demo; else what=shop; fi
  fi
  begin server no
  if [ "$REHEARSAL" = no ]; then for r in SERVER NODE NS1 NS2 BOX; do set_conf "${r}_V4" ''; set_conf "${r}_V6" ''; set_conf "${r}_SPARE_V4" ''; set_conf "${r}_SPARE_V6" ''; done; fi
  if [ "$what" = demo ]; then set_conf DEMO yes; else set_conf DEMO ''; fi
  read_shop
  if [ "$what" != demo ]; then
    title 'The servers'
    say 'One is enough to begin with: everything else can come later (./northname add ns1).'
    if ask_yes 'Do you have two more for nameservers of your own (ns1 and ns2)? Customers need them for DNS hosting' n; then roles="$roles ns1 ns2"; fi
    if ask_yes "Are you a registrar of .fi yourself, with an EPP account at Traficom? Then its worker needs one more (node). In this version it reaches Traficom's test registry only" n; then roles="$roles node"; fi
  fi
  if [ "$REHEARSAL" = yes ]; then for r in NODE NS1 NS2 BOX; do case " $roles " in *" $(printf '%s' $r | tr '[:upper:]' '[:lower:]') "*) ;; *) set_conf "${r}_V4" ''; set_conf "${r}_V6" '' ;; esac; done; fi
  set_st roles "$roles"
  ask_this_machine
  say 'Each needs Debian 13 on a virtual machine of its own (KVM), and your SSH key for root.'
  for r in $roles; do read_server "$r" no "$r"; done
  finish_reading
  start_run "$REAL_HOSTS"
}

# cmd_restore [folder]: the shop of a backup on new servers
cmd_restore() {
  local folder=$1 roles='' old=no r running
  title 'A shop from its backup, on new servers'
  if [ ! -f "$NN_HOSTS" ]; then say "There is no $NN_HOSTS here, so tell me about the shop first. It has to be what it was."; begin server no; read_shop; cat "$NN_HOSTS" > "$REAL_HOSTS"; NN_HOSTS=$REAL_HOSTS; rm -f "$ST"; fi
  for r in server node ns1 ns2; do if [ "$r" = server ] || in_use "$(prefix_of $r)"; then roles="$roles $r"; fi; done
  roles=${roles# }
  running=$(address_of server)
  if [ -n "$running" ] && [ -z "$folder" ] && ask_yes "Are the present servers ($running) still running?"; then old=yes; fi
  begin "$roles" $old
  ask_this_machine; if [ "$old" = yes ] && [ "$NN_THIS" = server ]; then NN_THIS=server-spare; fi
  for r in $roles; do read_server "$r" $old "The new $r"; done
  finish_reading
  if [ -n "$folder" ]; then set_st source folder
  else
    title 'Which backup?'
    if [ "$old" = yes ]; then say '  1  One taken now from the running server (best)'; fi
    say '  2  A folder on this machine, made by ./northname backup'
    say '  3  Off-site storage'
    if [ "$old" = yes ]; then ask_choice 'Choose' 1 1 2 3; else ask_choice 'Choose' 3 2 3; fi
    case "$ANSWER" in 1) set_st source now ;; 2) set_st source folder ;; 3) set_st source offsite ;; esac
  fi
  if [ "$(st source)" = folder ]; then
    if [ -z "$folder" ]; then ask '  Folder' "$(ls -1dt "$(backups_folder)"/*/ 2>/dev/null | head -n 1 | sed 's#/$##')" check_backup_folder; folder=$ANSWER; fi
    [ -z "$(check_backup_folder "$folder")" ] || stop "$(check_backup_folder "$folder")"
    set_st folder "$(cd "$folder" && pwd)"
  fi
  start_run "$REAL_HOSTS"
}

# cmd_replace <add|move> <role>
cmd_replace() {
  local verb=$1 role=$2 old=no r
  need_hosts
  if [ -z "$role" ]; then CHOICES=$NN_ROLES; ask 'Which one: server, node, ns1, ns2, or box (web forwarding and incoming mail)?' '' choice_of; role=$ANSWER; fi
  known_name "$role" || stop "Unknown: $role (use: $NN_ROLES)"
  r=$(prefix_of "$role")
  if [ "$verb" = add ] && in_use "$r"; then stop "There is a $role already ($(conf "${r}_V4")). ./northname move $role replaces it."; fi
  if [ "$verb" = move ] && ! in_use "$r"; then stop "There is no $role yet. ./northname add $role installs one."; fi
  if [ -n "$(conf "${r}_SPARE_V4")" ] && [ "$REHEARSAL" = no ]; then stop "hosts.conf still has a replaced $role ($(conf "${r}_SPARE_V4")): wipe it first (./northname retire)."; fi
  if [ "$verb" = move ] && ask_yes "Is the present $role ($(conf "${r}_V4")) still running?"; then old=yes; fi
  if [ "$role" = ns1 ] || [ "$role" = ns2 ]; then
    # A registry wants two, and with only one of them the other name would lead nowhere.
    if [ "$verb" = add ] && [ -z "$(conf NS1_V4)" ] && [ -z "$(conf NS2_V4)" ]; then say 'Nameservers come in pairs, so this adds ns1 and ns2.'; begin 'ns1 ns2' no; read_server ns1 no 'The new ns1'; read_server ns2 no 'The new ns2'; finish_reading; start_run "$REAL_HOSTS"; return; fi
  fi
  begin "$role" $old
  ask_this_machine_as "$role" $old
  read_server "$role" $old "The new $role"
  finish_reading
  if [ "$role" = server ]; then
    if [ $old = yes ]; then set_st source now
    else
      say '  1  A folder on this machine, made by ./northname backup'; say '  2  Off-site storage'
      ask_choice 'Which backup?' 2 1 2
      if [ "$ANSWER" = 2 ]; then set_st source offsite; else ask '  Folder' '' check_backup_folder; set_st source folder; set_st folder "$(cd "$ANSWER" && pwd)"; fi
    fi
  fi
  start_run "$REAL_HOSTS"
}
# When it runs on a server, the new host is another machine, unless a new server fetches the shop itself.
ask_this_machine_as() { NN_THIS=''; if [ "$1" = server ] && could_be_server && ! is_here server; then ask_this_machine; if [ "$2" = yes ] && [ "$NN_THIS" = server ]; then NN_THIS=server-spare; fi; fi; }

# Wipes what has been replaced: databases, keys, passwords, logs.
cmd_retire() {
  local role r address wiped=no found=no
  need_hosts
  for role in $NN_ROLES; do
    r=$(prefix_of "$role"); address=$(conf "${r}_SPARE_V4")
    [ -n "$address" ] || continue
    found=yes
    if is_here "$role-spare"; then bad "The old $role is this very machine, and wiping it would wipe this program too. Run it on the server in use, or on your own computer."; continue; fi
    warn "The old $role, $address: its databases, keys, passwords and logs are deleted for good. The $role in use is $(conf "${r}_V4")."
    ask "Type $address to wipe it, or Enter to leave it" ''
    if [ "$ANSWER" != "$address" ]; then say 'left alone'; continue; fi
    run "$role-spare" 26-retire.sh "RETIRE $address" || { bad 'It is NOT wiped: see that log, then run ./northname retire again.'; return 1; }
    set_conf "${r}_SPARE_V4" ''; set_conf "${r}_SPARE_V6" ''
    wiped=yes
  done
  if [ $found = no ]; then say 'hosts.conf has nothing that was replaced: nothing to wipe.'; return 0; fi
  if [ $wiped = yes ]; then
    say 'The server in use forgets the old addresses now:'
    firewall server && run server 05-powerdns-primary.sh || return 1
    warn 'Cancel the wiped servers at the provider, and remove their addresses at Dynadot and Traficom.'
  fi
}
