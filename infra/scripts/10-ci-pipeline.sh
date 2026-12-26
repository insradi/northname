#!/bin/bash
# P01: push / CI / deploy pipeline on server. Idempotent: safe to re-run.
#
# Installs /srv/northname/bin/{lib,ci-deploy,ci-audit,version,promote,rebuild,rollback}.sh (root-owned, run by
# deploy), creates the source git repository and the upload folder, and lets deploy hand bootstrap/cache to the app users.
# Requires 04-app-stack.sh. The northname tool runs them: push (ci-deploy), install and update (version), promote, rollback.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

sec() { printf '\n--- %s ---\n' "$1"; }

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
[ "$ROLE" = server ] || { echo "This script is for server, and this host is $ROLE" >&2; exit 1; }
id deploy >/dev/null 2>&1 || { echo "Run 04-app-stack.sh first (no deploy user)" >&2; exit 1; }

ROOT=/srv/northname
BIN=$ROOT/bin

# put <path> <mode>: write stdin to path (root-owned) only if it differs
put() {
  local tmp; tmp=$(mktemp)
  cat > "$tmp"
  if [ -f "$1" ] && cmp -s "$tmp" "$1"; then rm -f "$tmp"; else install -m "$2" -o root -g root "$tmp" "$1"; rm -f "$tmp"; echo "updated $1"; fi
}

sec "packages and groups"
apt-get -q -y --no-install-recommends install rsync git bc
usermod -aG nn-staging,nn-production deploy
id deploy

sec "directories"
install -d -m 755 -o root -g root "$BIN"
install -d -m 755 -o deploy -g deploy "$ROOT/ci"
install -d -m 700 -o deploy -g deploy /home/deploy/incoming
# The databases as they were before a release changed them (lib.sh). They hold customers' data, so they go after two weeks.
for e in staging production; do
  printf 'd %s/%s/before 0700 deploy deploy 14d\n' "$ROOT" "$e"
done | put /etc/tmpfiles.d/northname.conf 644
systemd-tmpfiles --create /etc/tmpfiles.d/northname.conf

sec "source repository"
install -d -m 755 -o deploy -g deploy "$ROOT/source"
if [ ! -d "$ROOT/source/.git" ]; then
  sudo -H -u deploy git -C "$ROOT/source" init -q -b main
  echo "initialised $ROOT/source"
fi
# -H: write deploy's own ~/.gitconfig, not root's
sudo -H -u deploy git config --global user.name "Northname push"
sudo -H -u deploy git config --global user.email "deploy@server.$SHOP_DOMAIN"
sudo -H -u deploy git config --global init.defaultBranch main
if [ ! -f "$ROOT/source/.gitignore" ]; then
  printf '/*/vendor/\n/*/node_modules/\n/*/storage/\n/*/.env\n/*/.phpunit.cache/\n' | sudo -u deploy tee "$ROOT/source/.gitignore" >/dev/null
  echo "wrote $ROOT/source/.gitignore"
fi

sec "pipeline scripts"
put "$BIN/lib.sh" 644 <<'LIB'
# Shared helpers for the Northname pipeline scripts. Managed by infra/scripts/10-ci-pipeline.sh.
ROOT=/srv/northname

say() { printf '\n==> %s\n' "$*"; }
die() { printf '\n!! %s\n' "$*" >&2; exit 1; }

php_as()          { local env=$1; shift; sudo -n -u "nn-$env" /usr/bin/php "$@"; }
reload_php()      { sudo -n /usr/bin/systemctl reload php8.4-fpm; }
restart_horizon() { sudo -n /usr/bin/systemctl restart "northname-horizon@$1.service"; }

# The shop's domain comes from hosts.conf, like everything about this installation (P75).
host_for() {
  local domain
  domain=$(. /etc/northname/hosts.conf && printf '%s' "$SHOP_DOMAIN")
  case "$1" in
    staging) echo "staging.$domain" ;;
    production) echo "$domain" ;;
  esac
}

# health <env> <release dir> [secret]: HTTP status of the app through nginx. Follows the HTTP -> HTTPS redirect; the
# certificate is verified against the site name. First the app's own check, then the front page as a visitor gets it,
# which needs the database, the settings and the built files. While the app is closed for a moment, the secret lets this
# one visitor in.
#
# It asks for the address the app itself puts in its links, a number for a shop without a domain (P51). Wherever that leads,
# the connection goes to this very machine: staging asks nobody here for its password, and a shop that is still being set
# up is closed to everybody else.
health() {
  local address jar code
  address=$(setting "$1" APP_URL); address=${address#*://}; address=${address%/}
  [ -n "$address" ] || address=$(host_for "$1")
  jar=$(mktemp)
  look() {
    curl -s -L --max-redirs 4 -b "$jar" -c "$jar" -o /dev/null -w '%{http_code}' --max-time 30 --connect-to ::127.0.0.1: "http://$address$1" || true
  }
  if [ -f "$2/artisan" ]; then
    code=$(look /up)
    if [ "$code" = 200 ] && [ -n "${3:-}" ]; then look "/$3" >/dev/null; fi
    if [ "$code" = 200 ]; then code=$(look /); fi
  else
    code=$(look /)
  fi
  rm -f "$jar"
  printf '%s' "$code"
}

# setting <env> <KEY>: from the environment's .env
setting() { sed -n "s/^$2=//p" "$ROOT/$1/shared/.env" | tail -n 1; }

# db_client <env> <program> [args]: mariadb or mariadb-dump as the environment's own user. The password goes through a
# file that only this user can read, never through the arguments.
db_client() {
  local env=$1 program=$2 conf code=0
  shift 2
  conf=$(mktemp)
  printf '[client]\nuser=%s\npassword=%s\n' "$(setting "$env" DB_USERNAME)" "$(setting "$env" DB_PASSWORD)" > "$conf"
  "$program" --defaults-extra-file="$conf" "$@" || code=$?
  rm -f "$conf"
  return "$code"
}

# keep_database <env> <file>, restore_database <env> <release dir> <file>
keep_database() {
  mkdir -p "$(dirname "$2")"
  (umask 077; db_client "$1" mariadb-dump --single-transaction --no-tablespaces "$(setting "$1" DB_DATABASE)" | gzip -1 > "$2")
}
restore_database() {
  (cd "$2" && php_as "$1" artisan db:wipe --force --drop-views >/dev/null) || return 1
  gunzip -c "$3" | db_client "$1" mariadb "$(setting "$1" DB_DATABASE)"
}

# switch_to <env> <release dir>: atomic symlink switch
switch_to() {
  ln -sfn "$2" "$ROOT/$1/current.new"
  mv -Tf "$ROOT/$1/current.new" "$ROOT/$1/current"
}

# link_shared <env> <release dir>: shared .env and storage, writable bootstrap/cache for the app user
link_shared() {
  local env=$1 rel=$2
  ln -sfn "$ROOT/$env/shared/.env" "$rel/.env"
  if [ -f "$rel/artisan" ]; then
    rm -rf "$rel/storage"
    ln -sfn "$ROOT/$env/shared/storage" "$rel/storage"
  fi
  if [ -d "$rel/bootstrap/cache" ]; then
    # Files created by deploy during composer (packages.php, services.php) must be writable by the app user too. In a
    # release that has run before (rollback) the rest are the app user's own, and deploy may not change those.
    (cd "$rel" && find bootstrap/cache -user "$(id -un)" -exec chgrp "nn-$env" {} + -exec chmod g+w {} +)
    chmod 2775 "$rel/bootstrap/cache"
  fi
}

# activate <env> <release dir>: optimize, migrate, switch, reload, health check; everything goes back when one of them fails.
# A release that changes the database closes the environment for those seconds: visitors get "back shortly", the workers
# finish what they have and rest, and a copy of the database is put aside. So what comes back is the shop as it was, and
# nobody's order can be lost on the way.
activate() {
  local env=$1 rel=$2 prev code="" pending=0 secret="" copy="" why="" closed=no
  prev=$(readlink -f "$ROOT/$env/current" || true)
  if [ -f "$rel/artisan" ]; then
    (cd "$rel" && php_as "$env" artisan optimize) || die "artisan optimize failed on $env; it still runs $(basename "$prev")"
    # 3 = some are pending, 1 = there are no tables yet
    (cd "$rel" && php_as "$env" artisan migrate:status --pending=3 >/dev/null 2>&1) || pending=$?
  fi

  if [ "$pending" = 3 ] && [ -f "$prev/artisan" ] && [ ! -e "$ROOT/$env/shared/storage/framework/down" ]; then
    secret=$(openssl rand -hex 16)
    copy=$ROOT/$env/before/$(basename "$rel").sql.gz
    say "$env closes for a moment: this release changes the database"
    (cd "$prev" && php_as "$env" artisan down --retry=60 --secret="$secret" >/dev/null) || die "$env can't be closed; it still runs $(basename "$prev")"
    # From here to the end every step says for itself what happens when it fails: nothing may leave the shop closed.
    closed=yes
    restart_horizon "$env" || true
    keep_database "$env" "$copy" || why="its database couldn't be copied first"
  fi

  if [ -z "$why" ] && [ "$pending" != 0 ]; then
    (cd "$rel" && php_as "$env" artisan migrate --force --no-interaction) || why="its changes to the database failed"
  fi
  if [ -z "$why" ]; then
    { switch_to "$env" "$rel" && reload_php; } || why="PHP didn't take it"
    if [ -f "$rel/artisan" ]; then restart_horizon "$env" || why="its workers don't start"; fi
    sleep 1
  fi
  if [ -z "$why" ]; then
    code=$(health "$env" "$rel" "$secret")
    if [ "$code" != 200 ]; then why="its front page answered HTTP $code"; fi
  fi

  if [ -n "$why" ]; then
    if [ -z "$prev" ] || [ ! -d "$prev" ] || [ "$prev" = "$rel" ]; then die "$(basename "$rel") doesn't work on $env: $why (there is no earlier release to go back to)"; fi
    if [ "$(readlink -f "$ROOT/$env/current")" != "$prev" ]; then
      switch_to "$env" "$prev" || true
      reload_php || true
      if [ -f "$prev/artisan" ]; then restart_horizon "$env" || true; fi
    fi
    if [ "$closed" = yes ]; then
      if [ -s "$copy" ]; then
        restore_database "$env" "$rel" "$copy" || die "$(basename "$rel") doesn't work on $env: $why. THE DATABASE COULD NOT BE PUT BACK: $env stays closed. Its copy is $copy"
        rm -f "$copy"
      fi
      (cd "$prev" && php_as "$env" artisan up >/dev/null) || die "$(basename "$rel") doesn't work on $env: $why. It runs $(basename "$prev") again but STAYS CLOSED: artisan up failed"
    fi
    # Or a later rollback would take it for the release before.
    remove_release "$env" "$rel" >/dev/null
    die "$(basename "$rel") doesn't work on $env: $why. It runs $(basename "$prev") again$([ "$closed" = no ] || printf ', and its database is as it was')"
  fi

  if [ "$closed" = yes ]; then (cd "$rel" && php_as "$env" artisan up >/dev/null) || die "$env runs $(basename "$rel") but STAYS CLOSED: artisan up failed"; fi
  echo "$env now runs $(basename "$rel") (front page HTTP $code)"
}

# build_web <commit> <release dir>: the app of that commit, as it is to run: no development packages, no tests. Its lock
# files give the same packages as when it was tested. (&& throughout: bash forgets set -e in a function whose failure
# somebody handles.)
build_web() {
  mkdir -p "$2" && git -C "$ROOT/source" archive "$1:web" | tar -x -C "$2" || return 1
  (
    cd "$2" \
      && mkdir -p storage/app/public storage/framework/{cache/data,sessions,testing,views} storage/logs bootstrap/cache \
      && composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-progress --quiet \
      && npm ci --no-audit --no-fund --silent \
      && npm run build >/dev/null \
      && rm -rf node_modules
  )
}

# build_worker <commit> <id>: the release of the EPP worker that node runs. Prints where it is, for whoever takes it there:
# server has no way into node (node only ever calls server, through the tunnel).
build_worker() {
  local rel=$ROOT/ci/epp-worker-$2 art_dir=$ROOT/ci/artifacts artifact
  artifact=$art_dir/epp-worker-$2.tgz
  rm -rf "$rel"
  mkdir -p "$rel" "$art_dir" && git -C "$ROOT/source" archive "$1:epp-worker" | tar -x -C "$rel" || return 1
  (
    cd "$rel" \
      && composer install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction --prefer-dist --no-progress --quiet \
      && echo "$1" > REVISION \
      && php bin/epp-worker --version
  ) || return 1
  tar -czf "$artifact" -C "$rel" bin src vendor composer.json REVISION protocol || return 1
  { ls -1t "$art_dir"/epp-worker-*.tgz 2>/dev/null || true; } | tail -n +6 | xargs -r rm -f
  rm -rf "$rel"
  echo "EPP_WORKER_ARTIFACT=$artifact"
}

# to_production <release dir>: production gets a copy of a release that staging runs, and switches to it. Staging's .env link,
# storage link and every cache under bootstrap/cache (incl. nested Filament caches) must not travel along: production
# makes its own.
to_production() {
  local dst=$ROOT/production/releases/$(basename "$1")
  case "$(host_for production)" in *.test) die "production needs a domain: this shop has none yet (SHOP_DOMAIN in infra/hosts.conf)" ;; esac
  if [ -d "$dst" ]; then
    echo "production already has a copy of $(basename "$1"); reusing it"
  else
    rsync -a --exclude=/.env --exclude=/storage --exclude='/bootstrap/cache/*' "$1/" "$dst/"
  fi
  link_shared production "$dst"
  activate production "$dst"
  prune production
}

# remove_release <env> <release dir>: the app user owns caches it created under bootstrap/cache (Filament creates
# 2755 subfolders there), so it deletes those first; deploy removes the rest. Never fails a deploy.
remove_release() {
  local env=$1 rel=$2
  if [ -d "$rel/bootstrap/cache" ]; then
    (cd "$rel" && sudo -n -u "nn-$env" /usr/bin/php -r '
      $it = new RecursiveIteratorIterator(
          new RecursiveDirectoryIterator("bootstrap/cache", FilesystemIterator::SKIP_DOTS),
          RecursiveIteratorIterator::CHILD_FIRST
      );
      foreach ($it as $f) {
          if ($f->getOwner() === posix_geteuid()) {
              $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
          }
      }
    ') || true
  fi
  if rm -rf "$rel" 2>/dev/null; then
    echo "pruned $(basename "$rel")"
  else
    echo "warning: could not fully remove $(basename "$rel")"
  fi
}

# prune <env>: keep the 5 newest releases, never the current one
prune() {
  local env=$1 cur d
  cur=$(readlink -f "$ROOT/$env/current" || true)
  for d in $(ls -1d "$ROOT/$env/releases"/*/ 2>/dev/null | sed 's#/$##' | sort -r | tail -n +6); do
    if [ "$d" = "$cur" ]; then continue; fi
    remove_release "$env" "$d"
  done
}
LIB

put "$BIN/ci-deploy.sh" 755 <<'CI'
#!/bin/bash
# Northname CI + staging deploy. Managed by infra/scripts/10-ci-pipeline.sh. Run as deploy by `northname push`:
#   ci-deploy.sh <web|epp-worker|project> <archive name in ~/incoming> <message>
# project is the rest of Northname's folder (infra, docs, protocol...): no CI, only kept in the push history, so a
# backup of this server holds everything a rebuild needs.
set -euo pipefail
. /srv/northname/bin/lib.sh

project=${1:-}; archive_name=${2:-}; message=${3:-push}
case "$project" in web|epp-worker|project) ;; *) die "usage: ci-deploy.sh <web|epp-worker|project> <archive> <message>" ;; esac
[ "$(id -un)" = deploy ] || die "run as deploy"
archive="$HOME/incoming/$(basename "$archive_name")"
[ -f "$archive" ] || die "archive not found: $archive"

exec 9>/tmp/northname-ci.lock
flock -n 9 || die "another pipeline run is in progress"

started=$(date +%s)
step() { say "$1 ($(( $(date +%s) - started ))s)"; }
SRC=$ROOT/source

step "sync $project into source history"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
# Windows tar marks file names with accents in a way GNU tar doesn't know, and reads them correctly all the same.
tar --no-same-owner --warning=no-unknown-keyword -xzf "$archive" -C "$tmp"
rm -f "$archive"
mkdir -p "$SRC/$project"
rsync -a --delete --exclude=/composer.lock --exclude=/package-lock.json --exclude=.git "$tmp/" "$SRC/$project/"
for lock in composer.lock package-lock.json; do
  if [ -f "$tmp/$lock" ]; then cp "$tmp/$lock" "$SRC/$project/$lock"; fi
done
cd "$SRC"
git add -A "$project"
if git diff --cached --quiet; then echo "no source changes since last push"; else git commit -q -m "$project: $message"; fi
commit=$(git rev-parse --short HEAD)
git log --oneline -n 1
if [ "$project" = project ]; then say "kept in the push history at commit $commit"; exit 0; fi

id="$(date -u +%Y%m%d-%H%M%S)-$commit"
if [ "$project" = web ]; then rel=$ROOT/staging/releases/$id; else rel=$ROOT/ci/epp-worker-$id; fi
mkdir -p "$rel"
git archive "HEAD:$project" | tar -x -C "$rel"
worlds=$(mktemp -d)
trap 'rm -rf "$tmp" "$worlds"' EXIT
fail() { rm -rf "$rel"; die "CI FAILED at: $1. Nothing was deployed."; }
cd "$rel"
if [ -f artisan ]; then
  # storage/ is never pushed; Laravel's composer scripts and tests need its skeleton. Deploy links the shared one.
  mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions \
           storage/framework/testing storage/framework/views storage/logs bootstrap/cache
fi

# composer_quiet <args>: run composer without the per-package lines. The pipeline's status is composer's own,
# because the filter never fails (pipefail then reports composer's exit code).
composer_quiet() {
  composer "$@" 2>&1 | { grep -vE '^\s+- (Locking|Downloading|Installing|Removing|Upgrading|Updating) ' || true; }
}

locks_changed=0
if [ -f composer.json ]; then
  step "composer install"
  dry=$(composer install --dry-run --no-interaction 2>&1 || true)
  if [ ! -f composer.lock ] || [[ "$dry" == *"not up to date"* ]]; then
    composer_quiet update --no-interaction --prefer-dist --no-progress || fail "composer update"
    locks_changed=1
  else
    composer_quiet install --no-interaction --prefer-dist --no-progress || fail "composer install"
  fi
fi

if [ -f package.json ]; then
  step "npm"
  # Bring package-lock.json in line with package.json first: npm ci tolerates some drift (e.g. a removed package).
  lock_before=$(sha256sum package-lock.json 2>/dev/null || true)
  npm install --package-lock-only --no-audit --no-fund >/dev/null || fail "npm install --package-lock-only"
  if [ "$(sha256sum package-lock.json 2>/dev/null || true)" != "$lock_before" ]; then
    locks_changed=1
    echo "package-lock.json updated to match package.json"
  fi
  npm ci --no-audit --no-fund || fail "npm ci"
  if grep -q '"build"' package.json; then npm run build || fail "npm run build"; fi
  # node_modules stays until after the browser checks below; it is deleted before the release is deployed.
fi

if [ "$locks_changed" = 1 ]; then
  for lock in composer.lock package-lock.json; do
    if [ -f "$lock" ]; then cp "$lock" "$SRC/$project/$lock"; fi
  done
  (cd "$SRC" && git add -A "$project" && { git diff --cached --quiet || git commit -q -m "$project: update lock files"; })
  echo "lock files updated in source history (northname push copies them back into the project)"
fi

export APP_ENV=testing DB_CONNECTION=mariadb DB_HOST=localhost DB_PORT=3306 DB_DATABASE=northname_test DB_USERNAME=northname_ci
DB_PASSWORD=$(tr -d '\n' < /etc/northname/secrets/mariadb-ci)
# There is no .env during CI; tests that touch sessions/cookies need a key. Throwaway, for this run only.
APP_KEY="base64:$(openssl rand -base64 32)"
export DB_PASSWORD APP_KEY
# Laravel's dotenv loader reads .env even when it is absent; PHPUnit reports that (suppressed) read as a warning.
# An empty .env during the checks avoids it. Real values come from the exported variables and phpunit.xml.
ci_env_created=0
if [ -f artisan ] && [ ! -e .env ]; then : > .env; ci_env_created=1; fi

# Style, static analysis, the tests (in two halves) and the page checks don't depend on each other, so they run side by
# side. Their results are shown one after the other, the quickest first, and the first failure stops the rest. They
# give way to the live sites (nice).
checks=$(mktemp -d)
names=()
start_check() { local name=$1; shift; names+=("$name"); setsid nice -n 10 "$@" > "$checks/$name.log" 2>&1 9>&- & printf '%s' "$!" > "$checks/$name.pid"; }
# world <database>: parts that run at the same time must not touch each other's data, so each gets a database (04) and
# a storage folder of its own. Prints the folder.
world() {
  mkdir -p "$worlds/$1"/app/public "$worlds/$1"/logs "$worlds/$1"/framework/{cache/data,sessions,testing,views}
  printf '%s' "$worlds/$1"
}
finish_checks() {
  local name other
  for name in "${names[@]}"; do
    if wait "$(cat "$checks/$name.pid")"; then step "$name: passed"; cat "$checks/$name.log"; continue; fi
    step "$name: FAILED"; cat "$checks/$name.log"
    for other in "${names[@]}"; do kill -- "-$(cat "$checks/$other.pid")" 2>/dev/null || true; done
    wait || true
    rm -rf "$checks"
    fail "$name"
  done
}
step "packages, code style, static analysis, tests and pages, side by side"
start_check "security problems in packages" /srv/northname/bin/ci-audit.sh
# -v prints the diff Pint would apply, so style problems can be fixed from the log without local PHP.
if [ -x vendor/bin/pint ]; then start_check "code style (pint)" vendor/bin/pint --test -v; fi
if [ -x vendor/bin/phpstan ] && ls phpstan.neon* >/dev/null 2>&1; then
  start_check "static analysis (phpstan)" vendor/bin/phpstan analyse --no-progress --memory-limit=1G
fi
# P72: accessibility (WCAG 2.2 AA) and page weight, in a real browser against a real server. It needs chromium
# (infra/scripts/17-ci-browser.sh) and node_modules; neither reaches the deployed release.
if [ "$project" = web ] && [ -f scripts/quality/pages.sh ] && command -v chromium >/dev/null 2>&1; then
  start_check "accessibility and page budgets" env DB_DATABASE=northname_test_pages LARAVEL_STORAGE_PATH="$(world northname_test_pages)" bash scripts/quality/pages.sh
fi
# Warnings (e.g. PHP warnings raised during a test) fail the run: a test that warns has not really passed.
pest=(vendor/bin/pest --colors=never --display-warnings --fail-on-warning --do-not-cache-result)
if [ -x vendor/bin/pest ] && [ -f artisan ]; then
  start_check "tests, first half (pest)" env DB_DATABASE=northname_test LARAVEL_STORAGE_PATH="$(world northname_test)" "${pest[@]}" --shard=1/2
  start_check "tests, second half (pest)" env DB_DATABASE=northname_test_2 LARAVEL_STORAGE_PATH="$(world northname_test_2)" "${pest[@]}" --shard=2/2
elif [ -x vendor/bin/pest ]; then
  start_check "tests (pest)" "${pest[@]}"
elif [ -x vendor/bin/phpunit ]; then
  start_check "tests (phpunit)" vendor/bin/phpunit --colors=never --display-warnings --fail-on-warning
fi
finish_checks
# Proof that the two halves together were all of the tests.
if [ -f "$checks/tests, second half (pest).log" ]; then
  written=$(vendor/bin/pest --list-tests --colors=never | grep -c '^ - ' || true)
  ran=$(cat "$checks"/tests*.log | sed -nE 's/^ *Tests: +(.*) \([0-9]+ assertions\).*/\1/p' | grep -oE '[0-9]+' | paste -sd+ - | bc)
  echo "tests: $ran of $written ran"
  [ "$written" -gt 0 ] && [ "$ran" -ge "$written" ] || fail "tests: some were left out"
fi
rm -rf "$checks"
find . -maxdepth 1 -name node_modules -type d -exec rm -rf {} +

# Clear the test environment so nothing below (composer scripts, deploy) sees testing values.
unset APP_ENV APP_KEY DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD
if [ "$ci_env_created" = 1 ]; then rm -f .env; fi

if [ "$project" = epp-worker ]; then
  # The release node runs: no dev packages, no tests.
  step "build epp-worker release"
  cd "$SRC"
  build_worker "$(git rev-parse --short HEAD)" "$id" || fail "building the worker"
  say "CI passed for epp-worker at commit $commit in $(( $(date +%s) - started ))s"
  exit 0
fi

if [ -f composer.json ]; then
  step "composer install --no-dev"
  composer_quiet install --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-progress || fail "composer --no-dev"
fi

step "deploy to staging"
link_shared staging "$rel"
activate staging "$rel"
prune staging
say "DONE in $(( $(date +%s) - started ))s: staging runs $id (commit $commit)"
CI

put "$BIN/ci-audit.sh" 755 <<'AUDIT'
#!/bin/bash
# Security problems published about the packages in the lock files. Started by ci-deploy.sh in the release's folder. A
# serious one (high, critical, or not rated) stops the push, smaller ones are only shown. One that can't be helped yet is
# accepted with its reason: in composer.json (config.audit.ignore), or in package.json (scripts/quality/audit.mjs).
# Managed by infra/scripts/10-ci-pipeline.sh.
set -uo pipefail
bad=0
if [ -f composer.lock ]; then
  code=0
  composer audit --locked --no-interaction --no-ansi --no-plugins --abandoned=report --format=plain --ignore-severity=low --ignore-severity=medium 2>&1 || code=$?
  case "$code" in
    0) ;;
    1) bad=1; echo "Update the packages (composer update), or accept it in composer.json (config.audit.ignore) with the reason." ;;
    # A fault of theirs says nothing about our packages, so it neither passes for a clean list nor stops the push.
    *) echo "composer: the list of security problems couldn't be asked (exit $code), so the packages weren't checked this time." ;;
  esac
fi
if [ -f scripts/quality/audit.mjs ]; then node scripts/quality/audit.mjs || bad=1; fi
exit "$bad"
AUDIT

# The page checks are part of the app since P73 (web/scripts/quality/pages.sh), so that GitHub runs the same.
rm -f "$BIN/ci-pages.sh"

put "$BIN/version.sh" 755 <<'VERSION'
#!/bin/bash
# Installs a published version, or the first one of a new shop. Managed by infra/scripts/10-ci-pipeline.sh. Run as deploy by
# `northname install` and `northname update`:
#   version.sh <archive of the whole project in ~/incoming> <version> [production] [worker]
# Its tests ran before it was published, so nothing is tested here again: it is built, staging gets it first, then
# production where that is asked for, and each goes back by itself when it doesn't work (lib.sh). "worker" builds the EPP
# worker's release too. The files join the push history, so that every backup of this server can build this version again.
set -euo pipefail
. /srv/northname/bin/lib.sh
[ "$(id -un)" = deploy ] || die "run as deploy"
archive="$HOME/incoming/$(basename "${1:-}")"; version=${2:-}
[ -f "$archive" ] || die "archive not found: $archive"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || die "not a version: '$version'"
shift 2
production=no; worker=no
for word in "$@"; do case "$word" in production) production=yes ;; worker) worker=yes ;; *) die "unknown word: $word" ;; esac; done
exec 9>/tmp/northname-ci.lock
flock -n 9 || die "a pipeline run is in progress"
started=$(date +%s)
step() { say "$1 ($(( $(date +%s) - started ))s)"; }
SRC=$ROOT/source

step "version $version into the push history"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
tar --no-same-owner --warning=no-unknown-keyword -xzf "$archive" -C "$tmp"
rm -f "$archive"
[ -f "$tmp/web/artisan" ] || die "the archive has no app in it"
# As a push lays it out: the app, the worker, and the rest. The message schemas go along with the first two.
for part in web epp-worker; do
  [ -d "$tmp/$part" ] || continue
  rm -rf "$tmp/$part/protocol"
  cp -r "$tmp/protocol" "$tmp/$part/protocol"
  mkdir -p "$SRC/$part"
  rsync -a --delete --exclude=.git "$tmp/$part/" "$SRC/$part/"
done
mkdir -p "$SRC/project"
rsync -a --delete --exclude=.git --exclude=/web --exclude=/epp-worker "$tmp/" "$SRC/project/"
cd "$SRC"
git add -A web epp-worker project
if git diff --cached --quiet; then echo "nothing in it is new"; else git commit -q -m "version $version"; fi
commit=$(git rev-parse --short HEAD)
id="$(date -u +%Y%m%d-%H%M%S)-$commit"

step "build $version"
rel=$ROOT/staging/releases/$id
if ! build_web "$commit" "$rel"; then rm -rf "$rel"; die "building $version failed. Nothing has changed."; fi
if [ "$worker" = yes ]; then build_worker "$commit" "$id"; fi

step "staging"
link_shared staging "$rel"
activate staging "$rel"
prune staging
if [ "$production" = yes ]; then
  step "production"
  to_production "$rel"
fi
say "DONE in $(( $(date +%s) - started ))s: version $version is release $id"
VERSION

put "$BIN/promote.sh" 755 <<'PROMOTE'
#!/bin/bash
# Promote the release staging runs to production. Managed by infra/scripts/10-ci-pipeline.sh.
# Run as deploy by `northname promote`:  promote.sh <release id staging runs>
set -euo pipefail
. /srv/northname/bin/lib.sh
[ "$(id -un)" = deploy ] || die "run as deploy"
exec 9>/tmp/northname-ci.lock
flock -n 9 || die "a pipeline run is in progress"

src=$(readlink -f "$ROOT/staging/current")
id=$(basename "$src")
[ "${1:-}" = "$id" ] || die "staging runs $id; pass exactly that id to confirm (got '${1:-}')"
[ "$id" != 00000000-placeholder ] || die "staging still runs the placeholder release"
# A lost server's production is built again from the push history (rebuild.sh).
git -C "$ROOT/source" cat-file -e "${id##*-}:web/artisan" 2>/dev/null || die "the push history doesn't have $id, so no backup could bring it back: push the app again and promote that"

to_production "$src"
say "production runs $id"
PROMOTE

put "$BIN/rebuild.sh" 755 <<'REBUILD'
#!/bin/bash
# Builds a release that ran on an earlier server again, from the push history, and switches its environment to it.
# Managed by infra/scripts/10-ci-pipeline.sh. `northname restore` runs it as deploy on a new server, for production:
#   rebuild.sh <staging|production> <release id>
# Its code passed CI when it was pushed and the lock files give the same packages; the health check has the last word.
set -euo pipefail
. /srv/northname/bin/lib.sh
env=${1:-}; id=${2:-}
case "$env" in staging|production) ;; *) die "usage: rebuild.sh <staging|production> <release id>" ;; esac
[[ "$id" =~ ^[0-9]{8}-[0-9]{6}-([0-9a-f]{4,40})$ ]] || die "not a release id: $id"
commit=${BASH_REMATCH[1]}
[ "$(id -un)" = deploy ] || die "run as deploy"
exec 9>/tmp/northname-ci.lock
flock -n 9 || die "a pipeline run is in progress"

rel=$ROOT/$env/releases/$id
if [ "$(readlink -f "$ROOT/$env/current")" = "$rel" ] && [ -f "$rel/artisan" ]; then say "$env runs $id already"; exit 0; fi
cd "$ROOT/source"
git cat-file -e "$commit:web/artisan" 2>/dev/null || die "the push history has no app at commit $commit"
# When CI had to update the lock files, it kept them in the commit right after the push they belong to. After a move the
# history has two lines, joined by 20: only what follows this commit counts.
next=$(git rev-list --reverse --ancestry-path "$commit..HEAD" | sed -n 1p)
if [ -n "$next" ] && [ "$(git log -1 --format=%s "$next")" = "web: update lock files" ]; then commit=$next; fi

say "building $id for $env"
if [ -d "$rel" ]; then remove_release "$env" "$rel"; fi
build_web "$commit" "$rel"
link_shared "$env" "$rel"
activate "$env" "$rel"
prune "$env"
REBUILD

put "$BIN/rollback.sh" 755 <<'ROLLBACK'
#!/bin/bash
# Roll an environment back one release. Managed by infra/scripts/10-ci-pipeline.sh.
# Run as deploy by `northname rollback`:  rollback.sh <staging|production>
# Database migrations are NOT rolled back: customers have used the shop since.
set -euo pipefail
. /srv/northname/bin/lib.sh
env=${1:-}
case "$env" in staging|production) ;; *) die "usage: rollback.sh <staging|production>" ;; esac
[ "$(id -un)" = deploy ] || die "run as deploy"
exec 9>/tmp/northname-ci.lock
flock -n 9 || die "a pipeline run is in progress"

cur=$(readlink -f "$ROOT/$env/current")
prev=""
for d in $(ls -1d "$ROOT/$env/releases"/*/ | sed 's#/$##' | sort); do
  if [ "$d" = "$cur" ]; then break; fi
  prev=$d
done
[ -n "$prev" ] || die "$env runs $(basename "$cur"); there is no older release to roll back to"
echo "$env: rolling back from $(basename "$cur") to $(basename "$prev")"
link_shared "$env" "$prev"
activate "$env" "$prev"
echo "note: database migrations were not rolled back"
ROLLBACK

for f in lib ci-deploy ci-audit version promote rebuild rollback; do bash -n "$BIN/$f.sh"; done
echo "syntax ok"

sec "verify"
ls -l "$BIN" | awk 'NR>1 {print $1, $3, $NF}'
sudo -H -u deploy git -C "$ROOT/source" status --short --branch | sed -n 1p
echo "deploy groups: $(id -nG deploy)"
echo "deploy git identity: $(sudo -H -u deploy git config --global user.name) <$(sudo -H -u deploy git config --global user.email)>"
echo "deploy sudo rule lines: $(sudo -u deploy sudo -n -l 2>/dev/null | grep -c NOPASSWD || true)"
echo "=== ci pipeline installed on $(hostname -f) ==="
