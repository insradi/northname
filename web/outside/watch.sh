#!/usr/bin/env bash
# Looks at a Northname installation from outside, and tells somebody when it is down (P56).
#
# The installation watches itself (Admin > System > Monitoring), but a server that is gone tells nobody. This runs on any
# Linux machine that doesn't depend on it: a computer at home, a small server at another provider. The service box runs it
# by itself. It needs curl and dig (Debian, Ubuntu: apt install curl bind9-dnsutils).
#
#   watch.sh check <settings>   looks once and prints what it found; ends with 1 when something is wrong, 3 when it can't tell
#   watch.sh run <settings>     looks, remembers, and tells somebody about what has lasted: every five minutes, from cron
#   watch.sh test <settings>    sends a test message, to see that it arrives
#
# The settings are a file with one NAME=value on each line. Admin > System > Monitoring > "Look from another machine" writes
# it; docs/runbooks/monitoring.md explains every line. The file can hold a password: let nobody else read it.

set -uo pipefail
export LC_ALL=C
umask 077

# Two root nameservers for each family, asked only to learn what works from here.
ROOTS4='192.36.148.17 192.5.5.241'
ROOTS6='2001:7fe::53 2001:500:2f::f'

shop=Northname
watcher=outside
zone=''
dnssec=no
after=10
remind=6
control=https://www.iana.org/
smtp=''
smtp_user=''
smtp_password=''
mail_from=''
pages=() servers=() resolvers=() mail_to=() push=()

die() { printf '%s\n' "$*" >&2; exit 64; }

read_settings() {
  local line name value fits number=0
  local web='^https?://[A-Za-z0-9.-]+(:[0-9]+)?(/[A-Za-z0-9._~/?=&%+:@,;-]*)?$' status='^[1-5][0-9][0-9]$' number_like='^[0-9]{1,4}$'
  local host='^[A-Za-z0-9_]([A-Za-z0-9_-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)+$' addresses='^[0-9A-Fa-f.:]+( [0-9A-Fa-f.:]+)*$'
  local mail='^[A-Za-z0-9.!#$%&*+/=?^_{|}~][A-Za-z0-9.!#$%&*+/=?^_{|}~-]*@[A-Za-z0-9.-]+$' mailer='^smtps?://[A-Za-z0-9.-]+(:[0-9]+)?$'
  [ -r "$1" ] || die "Can't read the settings in $1"
  while IFS= read -r line || [ -n "$line" ]; do
    number=$((number + 1)) line=${line%$'\r'} fits=yes
    case "$line" in ''|'#'*) continue ;; *=*) ;; *) die "$1, line $number: this isn't NAME=value" ;; esac
    name=${line%%=*} value=${line#*=}
    [ -n "$value" ] || continue   # nobody has filled it in
    case "$name" in
      SHOP) shop=$value ;;
      WATCHER) watcher=$value ;;
      PAGE) if [[ "${value% *}" =~ $web && "${value##* }" =~ $status ]]; then pages+=("$value"); else fits=no; fi ;;
      ZONE) if [[ "$value" =~ $host ]]; then zone=$value; else fits=no; fi ;;
      NAMESERVER) if [[ "${value%% *}" =~ $host && "${value#* }" =~ $addresses ]]; then servers+=("$value"); else fits=no; fi ;;
      DNSSEC) case "$value" in yes|no) dnssec=$value ;; *) fits=no ;; esac ;;
      RESOLVER) if [[ "$value" =~ $addresses && "$value" != *' '* ]]; then resolvers+=("$value"); else fits=no; fi ;;
      CONTROL) if [[ "$value" =~ $web ]]; then control=$value; else fits=no; fi ;;
      AFTER_MINUTES) if [[ "$value" =~ $number_like ]]; then after=$((10#$value)); else fits=no; fi ;;
      REMIND_HOURS) if [[ "$value" =~ $number_like ]]; then remind=$((10#$value)); else fits=no; fi ;;
      MAIL_TO) if [[ "$value" =~ $mail ]]; then mail_to+=("$value"); else fits=no; fi ;;
      MAIL_FROM) if [[ "$value" =~ $mail ]]; then mail_from=$value; else fits=no; fi ;;
      SMTP) if [[ "$value" =~ $mailer ]]; then smtp=$value; else fits=no; fi ;;
      SMTP_USER) smtp_user=$value ;;
      SMTP_PASSWORD) smtp_password=$value ;;
      PUSH) if [[ "$value" =~ $web ]]; then push+=("$value"); else fits=no; fi ;;
      *) die "$1, line $number: there is no setting $name" ;;
    esac
    [ "$fits" = yes ] || die "$1, line $number: $name isn't written right"
  done < "$1"
  if [ -n "$zone" ]; then :; elif [ ${#servers[@]} -gt 0 ] || [ "$dnssec" = yes ]; then die "$1: NAMESERVER and DNSSEC need a ZONE"; fi
  [ ${#resolvers[@]} -gt 0 ] || resolvers=(9.9.9.9 1.1.1.1)
}

# --- What it looks at. Every check runs at the same time as the others and leaves one line: how it is, what it is, and why.

found() { printf '%s\t%s\t%s\n' "$1" "$2" "$3" > "$work/found.$n"; }
start() { n=$((n + 1)); ( "$@" ) & }
marks() { local all=("$work/$1".*); if [ -e "${all[0]}" ]; then echo ${#all[@]}; else echo 0; fi; }

# ask <nameserver> <udp|tcp> <name> <type> [options of dig]
ask() {
  local server=$1 how=+notcp name=$3 type=$4
  if [ "$2" = tcp ]; then how=+tcp; fi
  shift 4
  dig "@$server" "$how" +time=4 +tries=2 +noall +comments +answer "$@" -q "$name" -t "$type" 2> /dev/null
}
status_of() { grep -m1 -oE 'status: [A-Z]+' <<< "$1" | cut -d' ' -f2; }
has_flag() { grep -qE "^;; flags:[^;]* $2[ ;]" <<< "$1"; }

# Which ways of asking work from here at all: a network without IPv6, or one that blocks DNS, is no fault of the shop.
root_answers() { # <4|6> <udp|tcp>
  local roots=ROOTS$1 root
  for root in ${!roots}; do
    if [ "$(status_of "$(ask "$root" "$2" . NS +norecurse)")" = NOERROR ]; then : > "$work/works.$2$1"; return; fi
  done
}
resolver_answers() { if [ "$(status_of "$(dig +time=4 +tries=2 +noall +comments -q . -t NS 2> /dev/null)")" = NOERROR ]; then : > "$work/works.resolver"; fi; }
works() { [ -e "$work/works.$1" ]; }

page() { # <address> <the status it must have> <4|6>
  # What follows the "?" in the pulse's address is this machine's signature, and nobody else's business.
  local what="${1%%\?*} over IPv$3" host=${1#*://} said code type why
  host=${host%%[/:?]*}
  if [ "$3" = 6 ]; then
    if ! works udp6 && ! works tcp6; then found skipped "$what" 'this machine has no IPv6'; return; fi
    if [ -z "$(dig +short +time=4 +tries=2 -q "$host" -t AAAA 2> /dev/null | grep -E '^[0-9a-f]*:')" ]; then found skipped "$what" 'it has no IPv6 address'; return; fi
  fi
  : > "$work/asked.$n"
  said=$(curl "-$3" --silent --show-error --connect-timeout 10 --max-time 20 --user-agent northname-watch \
    --output "$work/body.$n" --write-out '%{http_code} %{time_total} %{content_type}' --url "$1" 2> "$work/error.$n")
  read -r code said type <<< "$said"
  if [ "$code" = "$2" ]; then
    found fine "$what" "$code in $said s"
  elif [ "${code:-000}" = 000 ]; then
    : > "$work/silent.$n"
    why=$(sed -nE '1s/^curl: (\([0-9]+\) )?//p' "$work/error.$n" | tr -cd '[:print:]')
    found wrong "$what" "${why:-no answer}"
  else
    why=''
    if [[ "$type" == text/plain* ]]; then why=$(head -c 300 "$work/body.$n" 2> /dev/null | sed -n 1p | tr -cd '[:print:]'); fi
    found wrong "$what" "it answers $code instead of $2${why:+: $why}"
  fi
}

nameserver() { # <name> <address> <udp|tcp>
  local family=4 how=UDP answer status
  if [[ "$2" == *:* ]]; then family=6; fi
  if [ "$3" = tcp ]; then how=TCP; fi
  local what="$1 at $2 over $how"
  if ! works "$3$family"; then found skipped "$what" "this machine can't ask nameservers over IPv$family and $how"; return; fi
  answer=$(ask "$2" "$3" "$zone" SOA +norecurse)
  status=$(status_of "$answer")
  if [ -z "$status" ]; then found wrong "$what" 'no answer'
  elif [ "$status" != NOERROR ]; then found wrong "$what" "it answers $status for $zone"
  elif ! has_flag "$answer" aa; then found wrong "$what" "it doesn't have $zone"
  else found fine "$what" "serial $(awk '$4 == "SOA" {print $7; exit}' <<< "$answer")"
  fi
}

# Whether the world can check the domain's signatures: resolvers that do are asked. One that says yes is enough, because
# another may remember an old answer. It takes one that has the answer, but not when it checks, to call them broken.
signatures() {
  local what="DNSSEC of $zone" resolver answer status broken='' unsigned=''
  for resolver in "${resolvers[@]}"; do
    answer=$(ask "$resolver" udp "$zone" SOA +dnssec)
    status=$(status_of "$answer")
    if [ "$status" = NOERROR ] && has_flag "$answer" ad; then
      if [ -n "$memory" ]; then : > "$memory/signed"; fi
      found fine "$what" "checked by $resolver"; return
    fi
    if [ "$status" = SERVFAIL ] && [ "$(status_of "$(ask "$resolver" udp "$zone" SOA +cd)")" = NOERROR ]; then broken=$resolver
    elif [ "$status" = NOERROR ] && has_flag "$(ask "$resolver" udp . SOA +dnssec)" ad; then unsigned=$resolver
    fi
  done
  if [ -n "$broken" ]; then found wrong "$what" "the signatures don't hold, says $broken: whoever checks them can't open the domain"
  # A shop that never had a DS record at its registry isn't told that it is gone.
  elif [ -n "$unsigned" ] && [ -e "${memory:-}/signed" ]; then found wrong "$what" "$unsigned finds no signatures up to the root any more: is the DS record gone?"
  elif [ -n "$unsigned" ]; then found unknown "$what" "$unsigned finds no signatures up to the root: there is no DS record at the registry"
  else found unknown "$what" "none of these could say: ${resolvers[*]}"
  fi
}

# Looks at everything. Fails when nothing can be said from here.
look() {
  local entry address how family asked
  for family in 4 6; do for how in udp tcp; do root_answers "$family" "$how" & done; done
  resolver_answers &
  wait
  if ! works resolver || [ "$(marks works)" -lt 2 ]; then return 1; fi
  for entry in ${pages[@]+"${pages[@]}"}; do for family in 4 6; do start page "${entry% *}" "${entry##* }" "$family"; done; done
  for entry in ${servers[@]+"${servers[@]}"}; do for address in ${entry#* }; do for how in udp tcp; do start nameserver "${entry%% *}" "$address" "$how"; done; done; done
  if [ "$dnssec" = yes ]; then start signatures; fi
  wait
  # No page answers at all: is the shop gone, or this machine's way to the web?
  asked=$(marks asked)
  if [ "$asked" -gt 0 ] && [ "$(marks silent)" -eq "$asked" ]; then curl --silent --max-time 20 --output /dev/null --url "$control"; fi
}

# --- Whom it tells.

quoted() { local v=${1//\\/\\\\}; printf '"%s"' "${v//\"/\\\"}"; }

mail() { # <address> <subject> <text>
  local subject=$2
  if grep -q '[^ -~]' <<< "$subject"; then subject="=?UTF-8?B?$(printf '%s' "$subject" | base64 | tr -d '\n')?="; fi
  printf '%s\n' "From: <$mail_from>" "To: <$1>" "Subject: $subject" "Date: $(printf '%(%a, %d %b %Y %H:%M:%S %z)T' -1)" \
    "Message-ID: <$RANDOM$RANDOM$RANDOM.$$@${mail_from#*@}>" 'Auto-Submitted: auto-generated' 'MIME-Version: 1.0' \
    'Content-Type: text/plain; charset=utf-8' 'Content-Transfer-Encoding: 8bit' '' "$3" | sed 's/$/\r/' > "$work/mail"
  # Through its standard input: everybody on this machine can read what stands on a command line.
  {
    printf 'url = %s\nmail-from = %s\nmail-rcpt = %s\nupload-file = %s\n' "$(quoted "$smtp")" "$(quoted "$mail_from")" "$(quoted "$1")" "$(quoted "$work/mail")"
    if [ -n "$smtp_user" ]; then printf 'user = %s\n' "$(quoted "$smtp_user:$smtp_password")"; fi
  } | curl --silent --show-error --ssl-reqd --connect-timeout 15 --max-time 60 --config -
}

# tell <subject> <text>: every way there is. Fails when none of them took it.
tell() {
  local to where problem taken=1
  if [ -n "$smtp" ] && [ -n "$mail_from" ]; then
    for to in ${mail_to[@]+"${mail_to[@]}"}; do
      if problem=$(mail "$to" "$1" "$2" 2>&1); then echo "told $to"; taken=0; else echo "$to not told: ${problem:-$smtp gave no answer}" >&2; fi
    done
  fi
  printf '%s\n' "$2" > "$work/push"
  for to in ${push[@]+"${push[@]}"}; do
    where=$(cut -d/ -f1-3 <<< "$to")
    if problem=$(curl --silent --show-error --fail --max-time 30 --output /dev/null --header "Title: $1" --header 'Content-Type: text/plain; charset=utf-8' --data-binary "@$work/push" --url "$to" 2>&1); then
      echo "told $where"; taken=0
    else echo "$where not told: ${problem:-no answer}" >&2; fi
  done
  return "$taken"
}

moment() { TZ=UTC printf '%(%Y-%m-%d %H:%M)T UTC' "$1"; }

check() {
  local i state what why wrong=0
  look || { echo "This machine is offline, or its resolver doesn't work: nothing can be said from here." >&2; exit 3; }
  for ((i = 1; i <= n; i++)); do
    IFS=$'\t' read -r state what why < "$work/found.$i" || { state=unknown what="check $i" why='it broke off'; }
    case "$state" in fine) state=OK ;; wrong) state=WRONG wrong=$((wrong + 1)) ;; skipped) state=- ;; *) state='?' ;; esac
    printf '%-6s %s: %s\n' "$state" "$what" "$why"
  done
  [ "$wrong" -eq 0 ]
}

run() {
  local now i state what why at said failed=0
  memory=${STATE_DIRECTORY:-${XDG_STATE_HOME:-${HOME:-/var/tmp}/.local/state}/northname-watch}
  # What is wrong, by its name: since when, when somebody was last told (0: not yet), and why. What stays in "open" is remembered.
  local -A since=() told=() reason=() open=()
  local new=() again=() ended=() wrong=0 subject text
  command -v flock > /dev/null || die 'This needs flock (util-linux).'
  mkdir -p "$memory" && exec 9> "$memory/lock" || die "Can't write in $memory"
  flock -n 9 || exit 0
  while IFS=$'\t' read -r at said what why; do
    if [ -n "$what" ] && [[ "$at$said" =~ ^[0-9]+$ ]]; then since[$what]=$at told[$what]=$said reason[$what]=$why; fi
  done < <(cat "$memory/wrong" 2> /dev/null)
  look || { echo 'This machine is offline, or its resolver is: nothing can be said from here.' >&2; exit 0; }
  now=$(date +%s)
  for ((i = 1; i <= n; i++)); do
    IFS=$'\t' read -r state what why < "$work/found.$i" || continue
    if [ "$state" = wrong ]; then
      wrong=$((wrong + 1)) open[$what]=1 since[$what]=${since[$what]:-$now} told[$what]=${told[$what]:-0} reason[$what]=$why
      if [ "${told[$what]}" -gt 0 ]; then
        if [ $((now - ${told[$what]})) -ge $((remind * 3600)) ]; then again+=("$what"); fi
      elif [ $((now - ${since[$what]})) -ge $((after * 60)) ]; then new+=("$what")
      fi
    elif [ -n "${since[$what]:-}" ]; then
      # Not knowing isn't being fixed. And what ended before anybody was told is forgotten.
      if [ "$state" != fine ]; then open[$what]=1
      elif [ "${told[$what]}" -gt 0 ]; then open[$what]=1 ended+=("$what")
      fi
    fi
  done
  if [ $((${#new[@]} + ${#again[@]} + ${#ended[@]})) -gt 0 ]; then
    text="$shop, looked at from $watcher:"
    for what in ${new[@]+"${new[@]}"}; do text+=$'\n\n'"NOT WORKING: $what"$'\n'"${reason[$what]} (since $(moment "${since[$what]}"))"; done
    for what in ${again[@]+"${again[@]}"}; do text+=$'\n\n'"STILL NOT WORKING: $what"$'\n'"${reason[$what]} (since $(moment "${since[$what]}"))"; done
    for what in ${ended[@]+"${ended[@]}"}; do text+=$'\n\n'"WORKING AGAIN: $what"$'\n'"It hadn't been since $(moment "${since[$what]}")."; done
    subject="[$shop] Seen from outside: $wrong thing(s) not working"
    if [ "$wrong" -eq 0 ]; then subject="[$shop] Seen from outside: working again"; text+=$'\n\n'"Everything answers."; fi
    text+=$'\n\n'"Looked at $(moment "$now"). What to do: docs/runbooks/monitoring.md"
    printf '%s\n' "$text"
    if tell "$subject" "$text"; then
      for what in ${new[@]+"${new[@]}"} ${again[@]+"${again[@]}"}; do told[$what]=$now; done
      for what in ${ended[@]+"${ended[@]}"}; do open[$what]=0; done
    else
      echo 'Nobody could be told. The next round tries again.' >&2; failed=1
    fi
  fi
  # What the settings no longer name is forgotten.
  for what in "${!open[@]}"; do
    if [ "${open[$what]}" = 1 ]; then printf '%s\t%s\t%s\t%s\n' "${since[$what]}" "${told[$what]}" "$what" "${reason[$what]:-}"; fi
  done > "$memory/wrong.new"
  mv -f "$memory/wrong.new" "$memory/wrong"
  return "$failed"
}

case "${1:-}" in check|run|test) ;; *) sed -nE '2,/^$/s/^# ?//p' "$0"; exit 64 ;; esac
[ $# -eq 2 ] || die "Which settings? $0 $1 <file>"
[ "${BASH_VERSINFO[0]}" -ge 5 ] || [ "${BASH_VERSINFO[0]}${BASH_VERSINFO[1]}" -ge 44 ] || die 'This needs bash 4.4 or newer.'
for tool in curl dig; do command -v "$tool" > /dev/null || die "This needs $tool."; done
read_settings "$2"
work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT
memory=''   # where "run" keeps what it found the last time
n=0
case "$1" in
  check) check ;;
  run) run ;;
  test)
    tell "[$shop] Test from $watcher" "This is a test of the check from outside. If you read this, its messages reach you."$'\n\n'"Sent by $watcher, which looks after $shop." \
      || { echo 'Nobody was told: fill in MAIL_TO, MAIL_FROM and SMTP, or PUSH.' >&2; exit 1; } ;;
esac
