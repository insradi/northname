# shellcheck shell=bash
# Shared by ./northname: this installation's facts (hosts.conf), talking to whoever runs it, and running scripts on the
# hosts. A host is reached over plain ssh, with whatever key ssh itself would use, or directly when it is this very
# machine. Nothing here knows or stores a password.
#
# Host names: server, node, ns1, ns2, box, and while one is being replaced also server-spare and so on (hosts.conf).
#
# It has to run on a Mac too, whose bash is 3.2 and whose tools are BSD's: no associative arrays, no ${x^^}, no mapfile,
# no sed -i, no readlink -f, no date -d, and inside $( ) every pattern of a case has both its brackets: in (*-spare) ... ;; What runs on the hosts themselves (infra/scripts) is Debian's, and free to use all that.

NN_INFRA=$NN_ROOT/infra
# A rehearsal has a hosts file, known hosts, logs and a state of its own.
NN_HOSTS=${NORTHNAME_HOSTS_FILE:-$NN_INFRA/hosts.conf}
NN_KNOWN=${NORTHNAME_KNOWN_HOSTS:-$NN_INFRA/known_hosts}
NN_STATE_DIR=$NN_INFRA/state
NN_LOGS=$NN_INFRA/logs
NN_ROLES='server node ns1 ns2 box'
NN_SHOP_KEYS='SHOP_NAME SHOP_DOMAIN SHOP_COUNTRY ADMIN_EMAIL STAGING_USER ACME_CA SES_DKIM DEMO IPV6_GATEWAY IPV6_GATEWAY_MAC'
NN_VERBOSE=${NN_VERBOSE:-no}
NN_ANSWERS=${NN_ANSWERS:-}
NN_HERE=${NN_HERE:-}

# --- talking to you ---------------------------------------------------------------------------------------------------
if [ -t 1 ]; then BOLD=$(printf '\033[1m'); GREEN=$(printf '\033[32m'); YELLOW=$(printf '\033[33m'); RED=$(printf '\033[31m'); GREY=$(printf '\033[90m'); PLAIN=$(printf '\033[0m')
else BOLD=''; GREEN=''; YELLOW=''; RED=''; GREY=''; PLAIN=''; fi

say()  { printf '%s\n' "$*"; }
good() { printf '%s%s%s\n' "$GREEN" "$*" "$PLAIN"; }
warn() { printf '%s%s%s\n' "$YELLOW" "$*" "$PLAIN"; }
bad()  { printf '%s%s%s\n' "$RED" "$*" "$PLAIN" >&2; }
grey() { printf '%s%s%s\n' "$GREY" "$*" "$PLAIN"; }
stop() { bad "$*"; exit 1; }
title() { printf '\n%s%s%s\n' "$BOLD" "$1" "$PLAIN"; }

trim() { local t=$1; t=${t#"${t%%[![:space:]]*}"}; t=${t%"${t##*[![:space:]]}"}; printf '%s' "$t"; }

# A rehearsal answers from a file (--answers), one answer a line; lines that start with # are remarks.
open_answers() { if [ -n "$NN_ANSWERS" ]; then [ -r "$NN_ANSWERS" ] || stop "No such file: $NN_ANSWERS"; exec 7< <(grep -v '^#' "$NN_ANSWERS" | tr -d '\r'); fi; }

# ask <question> [default] [check]: the answer is in $ANSWER. A check is a function that prints what is wrong with it.
ask() {
  local prompt=$1 problem
  if [ -n "${2:-}" ]; then prompt="$1 [$2]"; fi
  while :; do
    ANSWER=''
    if [ -n "$NN_ANSWERS" ]; then
      IFS= read -r ANSWER <&7 || [ -n "$ANSWER" ] || stop "The answers file has no answer for: $1"
      grey "$prompt: $ANSWER"
    else
      IFS= read -r -p "$prompt: " ANSWER < /dev/tty || { echo; exit 1; }
    fi
    ANSWER=$(trim "$ANSWER")
    if [ -z "$ANSWER" ]; then ANSWER=${2:-}; fi
    if [ -z "${3:-}" ]; then return 0; fi
    problem=$("$3" "$ANSWER")
    if [ -z "$problem" ]; then return 0; fi
    warn "  $problem"
    if [ -n "$NN_ANSWERS" ]; then exit 1; fi
  done
}

yes_or_no() { case "$1" in y|n|yes|no|Y|N) ;; *) echo 'Please answer y or n.' ;; esac; }
# ask_yes <question> [y|n]: whether the answer was yes
ask_yes() { ask "$1 (y/n)" "${2:-y}" yes_or_no; case "$ANSWER" in y*|Y*) return 0 ;; *) return 1 ;; esac; }
choice_of() { local n; for n in $CHOICES; do if [ "$1" = "$n" ]; then return 0; fi; done; echo "Please choose from the list: $CHOICES"; }
# ask_choice <question> <default> <choices...>
ask_choice() { local question=$1 default=$2; shift 2; CHOICES="$*"; ask "$question" "$default" choice_of; }

# What you type isn't shown, saved or logged; it goes straight to your server.
ask_secret() {
  ANSWER=''
  if [ -n "$NN_ANSWERS" ]; then IFS= read -r ANSWER <&7 || true; return 0; fi
  IFS= read -r -s -p "$1 (not shown): " ANSWER < /dev/tty || exit 1
  echo
}

wait_you() { local text=${1:-Press Enter when that is done}; if [ -n "$NN_ANSWERS" ]; then grey "  ($text)"; else read -r -p "$text " _ < /dev/tty || exit 1; fi; }

# --- files of KEY=value lines: hosts.conf and the state of a run ---------------------------------------------------------
kv_get() { sed -n "s/^[[:space:]]*$2[[:space:]]*=[[:space:]]*//p" "$1" 2>/dev/null | tail -n 1 | tr -d '\r' | sed 's/[[:space:]]*$//'; }

# kv_set <file> <key> <value>: changes one line and leaves the rest alone, remarks included
kv_set() {
  local new
  new=$(NN_KEY=$2 NN_VALUE=$3 awk 'BEGIN { k = ENVIRON["NN_KEY"]; v = ENVIRON["NN_VALUE"] }
    $0 ~ "^[ \t]*" k "[ \t]*=" { if (!done) print k "=" v; done = 1; next } { sub(/\r$/, ""); print } END { if (!done) print k "=" v }' "$1" 2>/dev/null; echo x)
  new=${new%x}
  if [ -z "$new" ]; then new="$2=$3
"; fi
  if [ ! -f "$1" ] || [ "$(cat "$1"; echo x)" != "${new}x" ]; then printf '%s' "$new" > "$1"; fi
}

conf() { kv_get "$NN_HOSTS" "$1"; }
set_conf() { kv_set "$NN_HOSTS" "$1" "$2"; }
need_hosts() { [ -f "$NN_HOSTS" ] || stop "There is no shop here yet: ./northname install makes one ($NN_HOSTS is missing)."; }

# --- the hosts ----------------------------------------------------------------------------------------------------------
role_of() { printf '%s' "${1%-spare}"; }
prefix_of() { local p; p=$(role_of "$1" | tr '[:lower:]' '[:upper:]'); case "$1" in *-spare) p=${p}_SPARE ;; esac; printf '%s' "$p"; }
known_name() { case " $NN_ROLES " in *" $(role_of "$1") "*) return 0 ;; *) return 1 ;; esac; }

address_of() {
  known_name "$1" || stop "Unknown host '$1' (use: $NN_ROLES, or one of them with -spare)."
  conf "$(prefix_of "$1")_V4"
}
need_address() { local a; a=$(address_of "$1"); [ -n "$a" ] || stop "$NN_HOSTS has no address for $1."; printf '%s' "$a"; }

# The roles this installation has a host for.
present_roles() { local r out=''; for r in $NN_ROLES; do if [ -n "$(address_of "$r")" ]; then out="$out $r"; fi; done; printf '%s' "${out# }"; }

# Whether a host is this very machine. Behind a provider's NAT its public address isn't on it; then the installer has been
# told ($NN_HERE, and a note in /run: it is about this machine, so it can't be in the project's folder, which may move), or a
# script has run here and /etc/northname/hosts.conf says who this is.
is_here() {
  local address
  address=$(address_of "$1")
  if [ -z "$address" ] || [ "$(uname -s)" != Linux ] || [ "$(id -u)" != 0 ]; then return 1; fi
  if [ "$NN_HERE" = "$address" ] || [ "$(cat /run/northname-here 2>/dev/null)" = "$address" ]; then return 0; fi
  if [ -n "$(ip -4 -o addr show to "$address" 2>/dev/null)" ]; then return 0; fi
  [ "$(kv_get /etc/northname/hosts.conf MY_V4)" = "$address" ]
}

# ssh_options <name>: into $SSH_OPTIONS. A rehearsal's hosts are behind another one (JUMP), unless this is one of them. (Not
# with -J, which forgets the known hosts on the way.)
ssh_options() {
  SSH_OPTIONS=(-o ConnectTimeout=15 -o ServerAliveInterval=15 -o ServerAliveCountMax=8 -o "UserKnownHostsFile=\"$NN_KNOWN\" \"$NN_INFRA/known_hosts\" ~/.ssh/known_hosts")
  local jump; jump=$(conf JUMP)
  if [ -n "$jump" ] && ! is_one_of_them; then SSH_OPTIONS+=(-o "ProxyCommand=ssh -o UserKnownHostsFile='$NN_INFRA/known_hosts' -W %h:%p $jump"); fi
}
# Whether this machine is one of the hosts, whichever.
is_one_of_them() { local r; for r in $NN_ROLES; do if is_here "$r" || is_here "$r-spare"; then return 0; fi; done; return 1; }

# On this very machine things run with the environment an ssh login would give them, and nothing of this program's: the app
# would take NORTHNAME_HOSTS_FILE for its own.
clean() {
  env -i HOME=/root USER=root LOGNAME=root SHELL=/bin/bash PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin LANG="${LANG:-C.UTF-8}" \
    SSH_CLIENT="${SSH_CLIENT:-}" SSH_CONNECTION="${SSH_CONNECTION:-}" "$@"
}

# there <name> <command>: runs a few lines of shell on a host as root and gives back what they print. there_with takes
# standard input along, so that a value can go from one host to another without being shown or kept.
there_with() {
  if is_here "$1"; then clean bash -c "$2"; return; fi
  ssh_options "$1"
  ssh "${SSH_OPTIONS[@]}" -o BatchMode=yes "root@$(need_address "$1")" "$2"
}
there() { there_with "$1" "$2" < /dev/null; }

# In front of every script: refreshes /etc/northname/hosts.conf there, tells the host which role it has, and refuses when it
# already has another one (a mistyped address must not turn ns1 into server). One script at a time: one that was running
# when a connection dropped goes on, and the next waits for it.
prelude() {
  local name=$1 role domain key value r kind prefix
  role=$(role_of "$name"); prefix=$(prefix_of "$name"); domain=$(conf SHOP_DOMAIN)
  printf '%s' "$domain" | grep -qE '^[a-z0-9-]+(\.[a-z0-9-]+)+$' || stop "$NN_HOSTS has no SHOP_DOMAIN (the shop's domain, in small letters), or it isn't a domain: '$domain'."
  cat <<EOF
exec 8>/run/northname-tools.lock
if ! flock -n 8; then echo "An earlier script is still at work on this host: waiting for it (15 minutes at most)"; flock -w 900 8 || { echo 'It is still at work. Try again later.' >&2; exit 1; }; fi
nn_now=\$(sed -n 's/^ROLE=//p' /etc/northname/hosts.conf 2>/dev/null || true)
if [ -z "\$nn_now" ]; then case "\$(hostname -f 2>/dev/null)" in server.$domain|node.$domain|ns1.$domain|ns2.$domain|box.$domain) nn_now=\$(hostname -s) ;; esac; fi
if [ -n "\$nn_now" ] && [ "\$nn_now" != '$role' ]; then echo "This host is already \$nn_now, not $role. Check the addresses in infra/hosts.conf." >&2; exit 1; fi
install -d -m 755 -o root -g root /etc/northname && cat > /etc/northname/hosts.conf.new <<'NN_HOSTS_END' && chmod 644 /etc/northname/hosts.conf.new || exit 1
# Written by the northname tool on every run; the original is infra/hosts.conf in the project's folder.
EOF
  # In quotes, because a name may have spaces; so it can't have a quote itself.
  for key in $NN_SHOP_KEYS; do
    value=$(conf "$key")
    case "$value" in *"'"*) stop "$NN_HOSTS: $key can't have a ' in it." ;; esac
    printf "%s='%s'\n" "$key" "$value"
  done
  for r in SERVER NODE NS1 NS2 BOX; do for kind in V4 V6 SPARE_V4 SPARE_V6; do printf '%s=%s\n' "${r}_$kind" "$(conf "${r}_$kind")"; done; done
  printf 'ROLE=%s\nSPARE=%s\nMY_V4=%s\nMY_V6=%s\nNN_HOSTS_END\n' "$role" "$(case "$name" in (*-spare) echo yes ;; (*) echo no ;; esac)" "$(conf "${prefix}_V4")" "$(conf "${prefix}_V6")"
  cat <<'EOF'
# Only a real change replaces it: its date tells 05 whether the app has read the present addresses.
if cmp -s /etc/northname/hosts.conf.new /etc/northname/hosts.conf; then rm -f /etc/northname/hosts.conf.new; else mv -f /etc/northname/hosts.conf.new /etc/northname/hosts.conf || exit 1; fi
unset nn_now
EOF
}

# script_body <script>: with "#@include <file>" lines standing for that file of the project
script_body() {
  local path=$NN_INFRA/scripts/$1
  [ -f "$path" ] || stop "There is no script $path"
  # Without that line a script runs on after an error, and nothing shows it.
  grep -qE '^set -e?uo pipefail$' "$path" || stop "$1 needs a line of its own with: set -euo pipefail"
  awk -v root="$NN_ROOT" '/^#@include [^ ]+$/ { file = root "/" $2; while ((getline line < file) > 0) print line; close(file); next } { print }' "$path"
}
hash_of() { { sha256sum 2>/dev/null || shasum -a 256; } | cut -c 1-20; }
script_hash() { script_body "$1" | hash_of; }

# wrapped <file> [script]: the command that runs a script on a host. It runs in a session of its own and writes to a file
# there, which is shown as it grows. So when the connection drops (a laptop that fell asleep), it goes on to its end. Once
# a script has done its work the host remembers which version of it that was (`northname update` asks).
wrapped() {
  printf 'nn_dir=$(mktemp -d /run/northname-run.XXXXXX) || exit 1\ncat > "$nn_dir/script" <<'\''NN_SCRIPT_END'\''\n'
  cat "$1"
  printf '\nNN_SCRIPT_END\n'
  cat <<'EOF'
: > "$nn_dir/log"
exec 3<&0
setsid bash -c 'bash "$1/script" <&3; echo "$?" > "$1/code"' nn "$nn_dir" > "$nn_dir/log" 2>&1 &
nn_pid=$!
tail -n +1 -f -s 0.2 --pid="$nn_pid" "$nn_dir/log" 2>/dev/null
wait "$nn_pid" 2>/dev/null
nn_code=$(cat "$nn_dir/code" 2>/dev/null || echo 255)
rm -rf "$nn_dir"
EOF
  if [ -n "${2:-}" ]; then printf 'if [ "$nn_code" = 0 ]; then mkdir -p /etc/northname/ran && echo %s > /etc/northname/ran/%s; fi\n' "$(script_hash "$2")" "${2%.sh}"; fi
  echo 'exit "$nn_code"'
}

# Of a script's output: the names of its parts as they begin, and its warnings. --verbose shows everything.
# (Not awk: Debian's holds back what it reads from a pipe, and nothing would show until the end.)
brief() {
  local line parts=0
  if [ "$NN_VERBOSE" = yes ]; then cat; return; fi
  while IFS= read -r line || [ -n "$line" ]; do
    case "$line" in
      '--- '*' ---')
        line=${line#--- }; line=${line% ---}
        if [ $parts = 0 ]; then printf '    %s' "$line"; else printf ' · %s' "$line"; fi
        parts=$((parts + 1)) ;;
      '==> '*|WARN*|FAIL*|ABORT*|REFUSED*|'!!'*|*'WARNING:'*)
        if [ $parts -gt 0 ]; then echo; parts=0; fi
        printf '    %s\n' "${line#==> }" ;;
    esac
  done
  if [ $parts -gt 0 ]; then echo; fi
}

# run <name> <script> [input]: runs infra/scripts/<script> on a host as root. Everything it says goes into a log. The input
# (secrets from another host) goes to its standard input and is never shown or logged.
run() {
  local name=$1 script=$2 input=${3:-} address body file log code
  case "$script" in *.sh) ;; *) script=$script.sh ;; esac
  address=$(need_address "$name") || return 1
  mkdir -p "$NN_LOGS"
  log=$NN_LOGS/$(date +%Y%m%d-%H%M%S)-${script%.sh}-$name.log
  body=$(mktemp) && file=$(mktemp) || return 1
  { prelude "$name" && script_body "$script"; } > "$body" || { rm -f "$body" "$file"; return 1; }
  wrapped "$body" "$script" > "$file"
  printf '%s==> %s on %s (%s)%s\n' "$BOLD" "$script" "$name" "$(is_here "$name" && echo 'this machine' || echo "$address")" "$PLAIN"
  printf '### %s on %s (%s) at %s\n' "$script" "$name" "$address" "$(date '+%Y-%m-%d %H:%M:%S')" > "$log"
  # "if", because the steps run with set -e, which would end them here before the script's own exit code is known.
  code=0
  if is_here "$name"; then
    if { if [ -n "$input" ]; then printf '%s\n' "$input"; fi; } | clean bash "$file" 2>&1 | tee -a "$log" | brief; then :; else code=${PIPESTATUS[1]}; fi
  else
    ssh_options "$name"
    if { if [ -n "$input" ]; then printf '%s\n' "$input"; fi; } | ssh "${SSH_OPTIONS[@]}" -o BatchMode=yes "root@$address" "$(cat "$file")" 2>&1 | tee -a "$log" | brief; then :; else code=${PIPESTATUS[1]}; fi
  fi
  rm -f "$body" "$file"
  printf '\n[exit code: %s]\n' "$code" >> "$log"
  if [ "$code" = 0 ]; then return 0; fi
  if [ "$NN_VERBOSE" != yes ]; then bad "It stopped. The last it said:"; tail -n 27 "$log" | sed '$d' | sed 's/^/    /' >&2; fi
  bad "$script on $name didn't finish (exit code $code). Everything it said: $log"
  return 1
}

# run_all <script> <name...>: on several hosts at the same time, shown one after the other when all are done
run_all() {
  local script=$1 name out failed='' pids='' pid
  shift
  if [ $# -eq 1 ]; then run "$1" "$script"; return; fi
  say "${BOLD}==> $script on $*, at the same time${PLAIN}"
  out=$(mktemp -d)
  for name in "$@"; do ( set +e; run "$name" "$script" > "$out/$name" 2>&1 < /dev/null; echo $? > "$out/$name.code" ) & pids="$pids $!"; done
  for pid in $pids; do wait "$pid" || true; done
  for name in "$@"; do
    cat "$out/$name"
    if [ "$(cat "$out/$name.code" 2>/dev/null)" != 0 ]; then failed="$failed $name"; fi
  done
  rm -rf "$out"
  if [ -n "$failed" ]; then bad "$script didn't finish on:$failed"; return 1; fi
}

# The firewall undoes itself after three minutes unless a new connection comes in and confirms it. On this very machine you
# are that new connection.
firewall() {
  local name far='' here=''
  for name in "$@"; do if is_here "$name"; then here=$name; else far="$far $name"; fi; done
  # shellcheck disable=SC2086
  if [ -n "$far" ]; then run_all 03-firewall-apply.sh $far && run_all 03-firewall-confirm.sh $far || return 1; fi
  if [ -z "$here" ]; then return 0; fi
  run "$here" 03-firewall-apply.sh || return 1
  if [ -n "${SSH_CONNECTION:-}" ]; then
    say 'The firewall is up, and undoes itself in three minutes unless you can still get in.'
    if ! ask_yes 'Open another window and log in to this server once more. Did that work?'; then
      bad 'Then leave it: in three minutes it is as it was. Tell us what your provider does with SSH.'; return 1
    fi
  fi
  run "$here" 03-firewall-confirm.sh
}

# Runs artisan in the environment that owns the server: production once it has a release, staging until then (the same rule as
# ServerRole in the app). artisan <name> <command>; standard input goes along with artisan_with.
IN_OWNER='e=staging; [ -f /srv/northname/production/current/artisan ] && e=production; cd /srv/northname/$e/current && runuser -u nn-$e -- /usr/bin/php artisan '
artisan() { there "$1" "$IN_OWNER$2" 2>&1 || true; }
artisan_with() { there_with "$1" "$IN_OWNER$2" 2>&1 || true; }

# as_deploy <name> <command>: the pipeline's own user, with its own home. No single quotes in the command.
as_deploy() { there "$1" "runuser -l deploy -c '$2'"; }

# --- the project's files --------------------------------------------------------------------------------------------------
version() { tr -d '[:space:]' < "$NN_ROOT/web/VERSION"; }

# What is made elsewhere or belongs to this computer only, directly in the project, in web and in epp-worker. A folder of the
# same name further down (resources/views/vendor) is part of the project.
NN_LEAVE_OUT='vendor node_modules storage .env .phpunit.cache .phpunit.result.cache .git .idea .vscode .claude'
# pack <file> <all|web|epp-worker|project>: an archive as the pipeline on server takes it. web and epp-worker bring the
# message schemas (protocol) along; project is everything else; all is the whole folder.
#
# From a list of files, not with tar's --exclude: BSD's tar (a Mac's) takes "./vendor" for any folder of that name anywhere,
# and leaves out half the project without a word.
pack() {
  local out=$1 what=$2 dir=$NN_ROOT x crlf work
  local leave=()
  case "$what" in web|epp-worker) dir=$NN_ROOT/$what ;; esac
  for x in $NN_LEAVE_OUT; do leave+=(-path "./$x" -o -path "./web/$x" -o -path "./epp-worker/$x" -o); done
  for x in public/build web/public/build infra/logs infra/state infra/known_hosts .uploaded; do leave+=(-path "./$x" -o); done
  if [ "$what" = project ]; then leave+=(-path ./web -o -path ./epp-worker -o); fi
  leave+=(-name .DS_Store -o -name '*.swp')
  work=$(mktemp -d) || return 1
  ( cd "$dir" && find . \( "${leave[@]}" \) -prune -o -type f -print0 ) > "$work/files" || return 1
  # Windows line ends break shell scripts, and the code style check.
  crlf=$(cd "$dir" && LC_ALL=C xargs -0 grep -lI "$(printf '\r')" < "$work/files" 2>/dev/null | { if [ "$what" = project ]; then grep -E '\.(sh|conf)$|/northname$'; else grep -E '\.(sh|conf|php|js|mjs|ts|json|css|md|xml|yml|yaml|neon|html|lock)$|/northname$'; fi; } | head -n 5 || true)
  if [ -n "$crlf" ]; then bad "These files have Windows line ends (CRLF); save them with LF:"; printf '%s\n' "$crlf" >&2; rm -rf "$work"; return 1; fi
  mkdir "$work/tree" || return 1
  COPYFILE_DISABLE=1 tar -cf - -C "$dir" --null -T "$work/files" | tar -xf - -C "$work/tree" || return 1
  case "$what" in web|epp-worker) cp -R "$NN_ROOT/protocol" "$work/tree/protocol" || return 1 ;; esac
  COPYFILE_DISABLE=1 tar -czf "$out" -C "$work/tree" . || return 1
  rm -rf "$work"
}

# hand_in <name> <file>: into the pipeline's upload folder there; prints the name it has
hand_in() {
  local to
  to=$(basename "$2")
  there_with "$1" "umask 077; cat > /home/deploy/incoming/$to && chown deploy:deploy /home/deploy/incoming/$to" < "$2" && printf '%s' "$to"
}

# bring <name> <file there> <file here>: only when it differs, so that a look at the dates tells what has changed
bring() {
  local new
  new=$(mktemp)
  if there "$1" "cat '$2' 2>/dev/null" > "$new" && [ -s "$new" ] && ! cmp -s "$new" "$3"; then mkdir -p "$(dirname "$3")"; cat "$new" > "$3"; say "    updated ${3#"$NN_ROOT"/}"; fi
  rm -f "$new"
}

# pipeline <name> <command>: one of the pipeline's own programs, as deploy, with a log. It prints what it does as it goes.
pipeline() {
  local name=$1 command=$2 log code file
  mkdir -p "$NN_LOGS"
  log=$NN_LOGS/$(date +%Y%m%d-%H%M%S)-$(printf '%s' "$command" | sed -E 's#^.*/bin/([a-z-]+)\.sh.*$#\1#')-$name.log
  file=$(mktemp)
  # In a file, so that it goes on by itself when the connection drops, as run's scripts do.
  printf "exec runuser -l deploy -c '%s'\n" "$command" > "$file"
  wrapped "$file" > "$file.run"
  code=0
  if is_here "$name"; then
    if clean bash "$file.run" < /dev/null 2>&1 | tee -a "$log" | brief; then :; else code=${PIPESTATUS[0]}; fi
  else
    ssh_options "$name"
    if ssh "${SSH_OPTIONS[@]}" -o BatchMode=yes "root@$(need_address "$name")" "$(cat "$file.run")" < /dev/null 2>&1 | tee -a "$log" | brief; then :; else code=${PIPESTATUS[0]}; fi
  fi
  rm -f "$file" "$file.run"
  LAST_LOG=$log
  if [ "$code" = 0 ]; then return 0; fi
  if [ "$NN_VERBOSE" != yes ]; then bad 'It stopped. The last it said:'; tail -n 25 "$log" | sed 's/^/    /' >&2; fi
  bad "Everything it said: $log"
  return 1
}
