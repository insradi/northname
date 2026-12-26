#!/usr/bin/env bash
# The northname tool tried on itself, in a second and without any server: bash infra/test.sh. `northname push` runs it first.
# What it does on real machines is for a rehearsal (infra/scripts/28-rehearsal.sh).
set -uo pipefail
REAL=$(cd "$(dirname "$0")/.." && pwd)
work=$(mktemp -d); trap 'rm -rf "$work"' EXIT
failed=0
# is <what> <got> <wanted>
is() { if [ "$2" = "$3" ]; then echo "ok    $1"; else echo "FAIL  $1: got '$2', wanted '$3'"; failed=1; fi; }

for file in "$REAL/northname" "$REAL"/infra/*.sh "$REAL"/infra/scripts/*.sh "$REAL"/infra/scripts/parts/*.sh; do bash -n "$file" || failed=1; done
is 'every script can be read' "$failed" 0
is 'every numbered script stops at an error' "$(grep -LE '^set -e?uo pipefail$' "$REAL"/infra/scripts/*.sh | wc -l | tr -d ' ')" 0
is 'no Windows line ends' "$(grep -lI "$(printf '\r')" "$REAL/northname" "$REAL"/infra/*.sh "$REAL"/infra/scripts/*.sh "$REAL"/infra/scripts/parts/*.sh 2>/dev/null | wc -l | tr -d ' ')" 0
is 'what root unpacks is only root'"'"'s to change' "$(grep -hE 'tar .*-xz?f' "$REAL/infra/remote.sh" "$REAL/infra/setup.sh" "$REAL/infra/scripts/08-epp-worker.sh" | grep -v -e '--no-same-owner --no-same-permissions' -e 'tar -xzf "\$work/' | wc -l | tr -d ' ')" 0
is 'root never runs git in the pipeline'"'"'s folder' "$(grep -lE 'safe\.directory=' "$REAL"/infra/scripts/*.sh | wc -l | tr -d ' ')" 0
# bash 3.2 takes the bracket after a pattern for the end of $( ), and only when it gets there: a run on a Mac doesn't find them all.
is 'a Mac can read every case inside $( )' "$(awk '
function open(s,   i, a, b) { while ((i = index(s, "$("))) { s = substr(s, i + 2); a = s; b = s; if (gsub(/\(/, "", a) >= gsub(/\)/, "", b)) return 1 } return 0 }
!/^[[:space:]]*#/ {
  at = 1
  while (match(substr($0, at), /[ ;(]case /)) {
    before = substr($0, 1, at + RSTART - 1); after = substr($0, at + RSTART + RLENGTH - 1); at += RSTART + RLENGTH - 1
    if (open(before) && match(after, / in /) && substr(after, RSTART + RLENGTH, 1) != "(") print FILENAME ":" FNR
  }
}' "$REAL/northname" "$REAL/infra/lib.sh" "$REAL/infra/setup.sh")" ''
is 'every included file is there' "$(sed -n 's/^#@include //p' "$REAL"/infra/scripts/*.sh | while read -r file; do [ -f "$REAL/$file" ] || echo "$file"; done)" ''

# A small project of its own, with traps in it.
NN_ROOT=$work/project
mkdir -p "$NN_ROOT"/infra/scripts "$NN_ROOT"/web/vendor/big "$NN_ROOT"/web/resources/views/vendor/mail "$NN_ROOT"/web/storage "$NN_ROOT"/web/tests/storage "$NN_ROOT"/epp-worker/src "$NN_ROOT"/protocol "$NN_ROOT"/infra/logs "$NN_ROOT/docs"
cp "$REAL/infra/lib.sh" "$REAL/infra/setup.sh" "$REAL/infra/hosts.example.conf" "$NN_ROOT/infra/"
echo 1.4.2 > "$NN_ROOT/web/VERSION"
for file in web/artisan web/vendor/big/file.php web/resources/views/vendor/mail/header.blade.php web/storage/secret.txt web/tests/storage/kept.php web/.env epp-worker/src/a.php protocol/a.json infra/logs/a.log infra/known_hosts "docs/with a space.md"; do echo x > "$NN_ROOT/$file"; done
export NORTHNAME_HOSTS_FILE=$work/hosts.conf
# shellcheck source=lib.sh
. "$NN_ROOT/infra/lib.sh"
# shellcheck source=setup.sh
. "$NN_ROOT/infra/setup.sh"

inside() { pack "$work/$1.tgz" "$1" && tar -tzf "$work/$1.tgz" | grep -v '/$' | sed 's#^\./##' | LC_ALL=C sort | tr '\n' ' '; }
is 'web: what is made elsewhere stays out, folders of the same name further down come along' "$(inside web)" 'VERSION artisan protocol/a.json resources/views/vendor/mail/header.blade.php tests/storage/kept.php '
is 'epp-worker brings the protocol' "$(inside epp-worker)" 'protocol/a.json src/a.php '
is 'project is the rest' "$(inside project)" 'docs/with a space.md infra/hosts.example.conf infra/lib.sh infra/setup.sh protocol/a.json '
is 'all is everything' "$(inside all | wc -w | tr -d ' ')" 12
if command -v git >/dev/null 2>&1; then
  cp "$REAL/.gitignore" "$NN_ROOT/"
  git -C "$NN_ROOT" init -q 2>/dev/null; git -C "$NN_ROOT" add -A
  is 'git keeps the same files as the packer' "$(git -C "$NN_ROOT" ls-files | LC_ALL=C sort | tr '\n' ' ')" "$(inside all)"
  rm -rf "$NN_ROOT/.git" "$NN_ROOT/.gitignore"
fi
printf 'a\r\n' > "$NN_ROOT/infra/bad.sh"
is 'Windows line ends are refused' "$(pack "$work/x.tgz" project >/dev/null 2>&1; echo $?)" 1
rm "$NN_ROOT/infra/bad.sh"
is 'the version' "$(version)" 1.4.2

cp "$NN_ROOT/infra/hosts.example.conf" "$NN_HOSTS"
set_conf SHOP_NAME 'Anna & Söner / 100%'; set_conf SHOP_DOMAIN example.org; set_conf SERVER_V4 192.0.2.1; set_conf NEW_KEY yes
is 'a value with signs in it' "$(conf SHOP_NAME)" 'Anna & Söner / 100%'
is 'a key that was not there' "$(conf NEW_KEY)" yes
is 'remarks stay' "$(grep -c '^#' "$NN_HOSTS")" "$(grep -c '^#' "$NN_ROOT/infra/hosts.example.conf")"
is 'which servers there are' "$(present_roles)" server
printf 'SHOP_NAME=One\r\nSHOP_DOMAIN=example.org\r\n' > "$work/windows.conf"
is 'a hosts file saved on Windows' "$(kv_get "$work/windows.conf" SHOP_NAME)" One
is 'who a host is told that it is' "$(prelude server | sed -n "s/^SHOP_NAME=//p; s/^ROLE=//p; s/^MY_V4=//p; s/^SPARE=//p" | tr '\n' ' ')" "'Anna & Söner / 100%' server no 192.0.2.1 "
is 'a spare has its own address' "$(set_conf SERVER_SPARE_V4 192.0.2.9; prelude server-spare | sed -n 's/^MY_V4=//p; s/^SPARE=//p' | tr '\n' ' ')" 'yes 192.0.2.9 '

printf '#!/bin/bash\nset -euo pipefail\n#@include docs/with\nread -r word || true\necho "--- one ---"; echo "--- two ---"; echo "WARN careful"; echo "--- three ---"; echo "heard $word"; exit ${word:-0}\n' > "$NN_ROOT/infra/scripts/99-try.sh"
echo '# included' > "$NN_ROOT/docs/with"
is 'an included file' "$(script_body 99-try.sh | grep -c '# included')" 1
is 'what is shown of a script' "$(printf -- '--- one ---\nnoise\n--- two ---\nWARN careful\n==> built\n--- three ---\n' | brief | tr '\n' '|')" '    one · two|    WARN careful|    built|    three|'
is 'an unknown script is refused' "$( (script_body 98-none.sh) >/dev/null 2>&1; echo $?)" 1

for pair in '192.0.2.1:yes' '256.1.1.1:no' '1.2.3:no' '1.2.3.4.5:no'; do is "address ${pair%%:*}" "$(is_v4 "${pair%%:*}" && echo yes || echo no)" "${pair##*:}"; done
is 'IPv6 addresses' "$(for a in 2001:db8::1 ::1 abc 1.2.3.4; do is_v6 "$a" && printf 'y' || printf 'n'; done)" yynn
is 'names that would break a page or a script' "$(for n in 'Lakeside Domains' 'A & B' 'Töölö 1.2' "O'Neil" 'a"b' 'a;b' '<b>' 'a$b' ''; do if [ -z "$(check_name "$n")" ]; then printf y; else printf n; fi; done)" yyynnnnnn
is 'domains' "$(for n in example.com a.co.uk example https://example.com 'a b.com'; do if [ -z "$(check_domain "$n")" ]; then printf y; else printf n; fi; done)" yynnn
is 'what may stand in a message' "$(clean_message 'P76: tool "x" $(rm) `y`; done')" 'P76: tool x (rm) y done'

# The steps of a run, for the installations there are
mkdir -p "$NN_STATE_DIR"
steps() { printf 'roles=%s\nold=%s\nsource=%s\ndone=\n' "$1" "$2" "$3" > "$ST"; build_steps; printf '%s ' "${STEP_IDS[@]}"; }
set_conf DEMO yes; set_conf SHOP_DOMAIN northname.test
is 'the steps of a demo' "$(steps server no none)" 'check base ssh quirks firewall stack primary pipeline deploy seed jobs restart golive verify record staff '
set_conf DEMO ''; set_conf SHOP_DOMAIN example.org
is 'the steps of a shop on one server' "$(steps server no none)" 'check base ssh quirks firewall stack primary pipeline deploy seed jobs restart names allow golive https verify record storage staff '
for r in NODE NS1 NS2 BOX; do set_conf "${r}_V4" 192.0.2.7; done
is 'the steps of a whole shop from a backup' "$(steps 'server node ns1 ns2' no offsite)" 'check base ssh quirks firewall restore1 stack restore2 primary pipeline eppkeys deploy jobs tunnel worker secondaries restart glue allow golive boxlink epp https verify record storage '
is 'the steps of a move of the server' "$(steps server yes now)" 'check base ssh quirks firewall backup restore1 stack restore2 primary pipeline deploy jobs restart allow close final golive follow tunnel boxlink https verify record storage '
is 'the steps of a new nameserver' "$(steps ns1 yes none)" 'check base ssh quirks firewall allowns secondaries restart publishns glue verify record '
is 'the steps of two first nameservers' "$(steps 'ns1 ns2' no none)" 'check base ssh quirks firewall allowns secondaries restart glue newkey verify record '
is 'the steps of a first service box' "$(steps box no none)" 'check base ssh quirks firewall boxlink box restart boxnames boxptr verify record '
is 'every step has something that does it' "$(for f in $(sed -nE 's/^ *(if .* then )?.*step [a-z0-9]+ (auto|you) .* (do_[a-z0-9_]+).*/\3/p' "$REAL/infra/setup.sh" | sort -u); do command -v "$f" >/dev/null || printf '%s ' "$f"; done)" ''

if [ $failed = 0 ]; then echo '=== the tool works on itself ==='; else echo '=== something is wrong with the tool ==='; exit 1; fi
