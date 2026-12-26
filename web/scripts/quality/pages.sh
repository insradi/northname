#!/bin/bash
# The page checks (P72): fills an empty database with examples, serves the app with PHP's own server and opens every page in
# a browser. In the app's folder, built and with node_modules: bash scripts/quality/pages.sh. Every push to a shop's server does
# it, and so does GitHub. **It empties the database DB_DATABASE names,** so give it one of its own. CHROMIUM_PATH says where the
# browser is, unless it is Debian's.
set -euo pipefail
lanes=4
at=127.0.0.1:8123
# Links carry the shop's own address, whatever name a request comes in under.
export APP_URL="http://$at"
log=$(mktemp)
serve=""
stop() { if [ -n "$serve" ]; then pkill -s "$serve" 2>/dev/null || true; wait "$serve" 2>/dev/null || true; fi; rm -f "$log"; }
trap stop EXIT
# A server left from an earlier push would show that release's pages, and they would pass for this one's.
if curl -s -o /dev/null --max-time 5 "http://$at/"; then echo "something answers at $at already; stop it first (ss -ltnp)"; exit 1; fi
php artisan migrate:fresh --force --no-interaction --seed --seeder='Database\Seeders\QualitySeeder' >/dev/null
# All templates at once, so pages that load together never wait for, or see, a half-written one.
php artisan view:cache >/dev/null
# PHP's own server, in a session of its own (setsid), so it and its workers all stop together. Not `artisan serve`: since
# Laravel 13.49 that leaves the server running when it is stopped.
router=$PWD/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
(cd public && PHP_CLI_SERVER_WORKERS=$lanes exec setsid php -S "$at" "$router") > "$log" 2>&1 &
serve=$!
ready=0
for _ in $(seq 1 60); do
  if curl -sf -o /dev/null "http://$at/up"; then ready=1; break; fi
  sleep 0.5
done
if [ "$ready" != 1 ]; then echo "the server for the checks did not start:"; tail -n 20 "$log"; exit 1; fi
QUALITY_LANES=$lanes node scripts/quality/check.mjs "http://$at"
