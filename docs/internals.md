# How Northname works, part by part

The working notes of the project: where each part is, how it behaves, and the rules it keeps to. Written for whoever changes the code,
people and programs alike. **Read the part before you change it, and change the note together with the code.** Sentences in bold are mostly
there because somebody got it wrong once.

- "server", "node", "ns1", "ns2" and "box" are the roles a machine can have ([migration.md](runbooks/migration.md) says which a shop needs).
- "(P62)" names the piece of work something came with: [milestones.md](milestones.md).
- For everything around the code, see [make-it-yours.md](make-it-yours.md) and the [runbooks](runbooks).

## Servers and pipeline

### The shop's own facts

*Where:* P75, `infra/hosts.conf`, `App\Support\Brand`, guide `docs/make-it-yours.md`

- **One file:** `SHOP_NAME`, `SHOP_DOMAIN`, `SHOP_COUNTRY`, `ADMIN_EMAIL`, `STAGING_USER` and `SES_DKIM` stand beside the addresses in `infra/hosts.conf`. The tool puts them on every host with each script, the scripts use `$SHOP_DOMAIN`, and `config/northname.php` reads them when the configuration is cached (`northname.shop.*`, the nameservers `ns1`/`ns2` under the domain, monitoring, Our renewals, Domain Connect). A hosts file without `SHOP_DOMAIN` stops the deploy instead of guessing. `app.name` follows `SHOP_NAME`; `.env`'s `APP_NAME` is only for cache prefixes.
- **Customers' texts say `:brand`,** never the name: `BrandTranslator` fills it in in every `__()`, `LegalDocuments` in the legal texts. In code use `Brand::name()`, `domain()`, `country()`, `nameservers()`, `tagline()`, `fileName()`. **Never write "Northname" or a domain into anything a customer reads:** `TranslationsTest` and `AnotherShopTest` fail on it. "Northname" in namespaces, config keys, paths, services and staff texts is the software's name and stays.
- **Finnish never inflects the name:** join it to a word (`:brand-tili`, `:brand-palvelussa`). `Brand::inText()` puts a space before that hyphen when the name has several words. In Swedish avoid its genitive.
- **What the shop registers itself** (`App\Storefront\Registrars`): active endings with the backend `fi_epp` or `ax_manual`. The front page, footer, domain rules and contact page say only what is true of them; without any, the shop is nobody's registrar. **A new shop starts with nothing on sale that it can't deliver** (`CatalogueSeeder`, P73): .fi only with a node, .ax and .ovh off.
- **Without `NODE_V4` there is no node:** its three monitoring checks and its dashboard figures disappear (`northname.node_api.in_use`).
- **Logos follow the name:** `npm run build` ends with `scripts/brand/ensure.mjs`, which draws the brand files again when `resources/brand/made-for.json` names another shop.

### The northname tool

*Where:* P59, P76: `northname`, `infra/{lib,setup}.sh`, `northname.ps1` with `infra/remote.sh`, runbook `docs/runbooks/migration.md`

- **One bash program for everything:** install (a demo or a shop, on one server or several), restore, add, move, retire, update, check, status, owner, storage, backup, demo off, push, promote, rollback, run. It runs on the server itself or on a Linux, Mac or WSL computer, and reaches a host directly or over plain ssh (`is_here`, `there`, `run`). **It has to work with bash 3.2 and BSD tools** (a Mac): no associative arrays, no `sed -i`, no `readlink -f`, and inside `$( )` both brackets around every pattern of a `case`. GitHub runs `infra/test.sh` on a Mac with every change; a whole installation from one hasn't been tried yet.
- **On Windows** `northname.ps1` sends the project to `/opt/northname` on the server, lets the tool work there with the key lent (`ssh -A`, only where other hosts are needed), and brings back what changed. Pageant works: ssh.exe talks to its pipe through `SSH_AUTH_SOCK`.
- **Packing goes by a list of files, never by `tar --exclude`** (and `.gitignore` names whole paths): BSD's and Windows' tar take "vendor" for any folder of that name, and `resources/views/vendor`, the emails' templates, was left out three times in one night. `infra/test.sh` checks both.
- **Steps** (`build_steps` in `setup.sh`, tried for every kind of installation in `infra/test.sh`): each runs in a shell of its own with `set -e`, so what has to last goes into a file (`infra/state/setup`, `infra/hosts.conf`). Stopped anywhere, it goes on there. **Its questions for passwords, storage keys and a host's fingerprint are for a person,** and so is `northname owner`: it prints a one-time link.
- **A script goes on when the connection drops** (`wrapped`: a session and a log of its own on the host), and the next one waits for it. What a host has run stands in `/etc/northname/ran/<script>`, by the script's checksum; `northname update` runs only those that changed.
- **Updating** (`northname update`): the newest `v…` tag of `origin`, checked out; changed server scripts; `/srv/northname/bin/version.sh` builds it without tests, staging first, then production if that runs the app, then node's worker. `--here` installs what is in the folder. The version is `web/VERSION`, what is new comes from `CHANGELOG.md` (**one heading `## 1.2.3` for each version**).
- **`activate` in the pipeline's `lib.sh`** puts every release in place, whoever brings it: with migrations pending it closes the environment, puts a copy of the database aside (`<env>/before`, two weeks), migrates, switches, and looks at the front page with a secret that gets past the maintenance page. When any of that fails, the old release returns **with the old database**. After closing, every command there handles its own failure: nothing may leave the shop closed.
- **A release built without tests must work too.** PDFs didn't: dompdf writes its font files into the release, where only the tests' leftovers had saved it (`App\Support\Pdf` keeps them in the storage now).
- **`infra/hosts.conf`:** per role the address in use (`SERVER_V4`) and, while one is being replaced, a spare (`SERVER_SPARE_V4`; the tool calls that host `server-spare`). A copy with the host's ROLE goes to it before each script, which refuses a host that already has another role. `web/config/northname.php` reads that copy when the configuration is cached; `05` rebuilds it after a change. **Never write an address anywhere else.** It isn't part of the project (`.gitignore`); `hosts.example.conf` is.
- **One server is enough:** without `NS1_V4` it answers for its domains itself (03, 05), without `NODE_V4` nothing asks for node. A shop without a domain is `northname.test`: HTTP at its address, no certificates, no production.
- **A script that changes nginx** has the line `#@include infra/scripts/parts/reload-nginx.sh` and calls `reload_nginx`: a running nginx refuses some changes that
  `nginx -t` passes, and `systemctl reload` calls that a success.
- **Two runs from a Windows computer at once** would replace each other's files on server: `remote.sh` lets only one in. Wait for a push to end before another run.
- **New scripts in `infra/scripts`:** any provider (no fixed address, interface or disk), every address but the server's may be missing, install only missing packages (a switch must not wait for Debian's mirrors), and `set -euo pipefail` on a line of its own, or the tool refuses to run them. With pipefail, `… | grep -q` can fail at random: use a here-string.
- **Standby** (`/etc/northname/standby`): a new server until it is opened, or one closed for a move. Visitors get a maintenance page (503), Horizon, the scheduler and backups don't start, and only then may `20` replace data. `23-standby.sh` closes a server, `24-go-live.sh` opens one, and refuses while another is open: **two live servers would both renew domains and email customers.**
- **Production gets its own release back:** a backup's `releases.txt` says which one it ran, and `/srv/northname/bin/rebuild.sh production <id>` builds exactly that from the push history. **So no commit may ever leave that history** (`20` joins the old server's pushes with a new one's); `promote.sh`, `25-verify` and the monthly restore check all look for production's. When P52 turns on the production EPP worker, `install_worker` in `setup.sh` has to write its config too.
- **Rehearsals** (`28-rehearsal.sh`, `northname-rehearsal` on server): throwaway containers on a private network (and `storage`, an S3 storage), used with `NORTHNAME_HOSTS_FILE`, `NORTHNAME_KNOWN_HOSTS` and `--answers <file>`. The copies hold real credentials: the tool cuts them off from the internet before one goes live. **`northname-rehearsal down` when finished.** Rehearse after changing the tool or the scripts it runs.

### App stack on server

*Where:* P00, `infra/scripts/04-app-stack.sh`

- **Software:** nginx 1.26, PHP 8.4-FPM (pools `northname-production` / `northname-staging`, running as `nn-production` / `nn-staging`), Composer 2.8, Node 20.19, MariaDB 11.8 (DBs `northname_production`, `northname_staging`, and for CI `northname_test`, `northname_test_2` and `northname_test_pages`, one per part that runs side by side), Redis 8.0 (localhost, password, `noeviction`), certbot.
- **Layout:** `/srv/northname/source` (push history) and `/srv/northname/<env>/{releases,shared,current}`. Bootstrap `.env` in `shared/`, owned `deploy:nn-<env>` 0640.
- **Secrets:** generated on server in `/etc/northname/secrets` (root only; `mariadb-ci` also readable by `deploy`). Never print them.
- **`deploy` user:** same key as root. Limited sudo: reload php-fpm/nginx, restart Horizon, run `php` as `nn-<env>`.
- **Staging:** `staging.` under the shop's domain, behind basic auth (`STAGING_USER` in `hosts.conf`, the password in `/etc/northname/secrets/staging-basic-auth`). Only requests from the server itself (127.0.0.1/::1, used for deploy health checks) skip the password. A shop without a domain (`SHOP_DOMAIN=northname.test`) answers at its address only, over HTTP (P76).
- **nginx (P51):** a name that isn't the shop's gets no answer on 443, and the site's other names (www) lead to the main one. One visitor (IPv4, or the /64
  of IPv6) gets 15 pages a second with a burst of 60, and 40 at a time (429, and no line in the error log, which would have the whole address).
- **Systemd:** `northname-horizon@<env>` and `northname-schedule@<env>.timer` are enabled and idle until a release contains `artisan`.
- **TLS:** Let's Encrypt certificates for the domain (+ `www`) and `staging.`, issued by `infra/scripts/11-tls-certificates.sh` (webroot `/var/www/letsencrypt`). `certbot.timer` renews them and reloads nginx. With a certificate present, `04-app-stack.sh` serves HTTPS with HTTP → HTTPS redirects and HSTS (1 year).

### Web app

*Where:* `web/`, P10, 2026-09-15

- **Stack:** Laravel 13, Filament 5 (panel `admin` at `/admin`), Livewire 4, Horizon 5, brick/money, Pest 4, Larastan 3 (level 6 on `app`, `database`, `routes`), Pint (Laravel preset). The versions are in `composer.lock`, all updated on 2026-12-24.
- **Horizon:** `config/horizon.php` names an environment for staging and one for production. `/horizon` is for owners.
- **CI specifics for Laravel:**
  - throwaway `APP_KEY` and an empty `.env` during tests
  - `storage/` skeleton created in the release
  - `phpunit.xml` takes DB settings from CI (MariaDB `northname_test`)
  - tests fail on warnings
  - `package-lock.json` and `composer.lock` are kept in line with their manifests on server and copied back to the PC

### Quality checks in CI

*Where:* P72, `web/scripts/quality`, `infra/scripts/17-ci-browser.sh`

- **Two places run the same checks:** a shop's own server with every `northname push` (`infra/scripts/10-ci-pipeline.sh`), and GitHub with every change (`.github/workflows/checks.yml`: Debian 13 in containers, the tests in four parts, and `infra/test.sh` on a Mac as well). A check that is added goes into both.
- **Every push** (`scripts/quality/pages.sh`, beside the tests) seeds the release (`QualitySeeder`), serves it with PHP's own server (`php -S`, not `artisan serve`, which leaves its server running when it is stopped) and opens each page in Debian's chromium through `playwright-core`: axe-core WCAG 2.2 AA in light and dark mode, plus budgets for bytes, requests, DOM size and **no third-party requests**. A serious or critical finding, text in the very colour of its background, or a busted budget fails the push before anything is deployed.
- **Checks don't press buttons** (P65), except those of a phone's menu (`checkMenu()`, P73): look at a new page in a browser and use it. `LivewireNamesTest` fails on a component method named like one of Livewire's own (`watch`, `set`, `dispatch`, …): its script would never call it.
- **Pages and budgets** live in `scripts/quality/pages.mjs`; add a new page there when one is added to the site. The same run holds `/api/v1/openapi.json` to OpenAPI 3.1's own schema (P74), and tries the script of the WHOIS lookup against a made-up registry (P70).
- **Packages** (`ci-audit.sh`, since 2026-12-24): a push fails while a package in `composer.lock` or `package-lock.json` has a published security problem, for npm a high or critical one. **Update it** (`composer update` / `npm update` in a scratch copy on server, then copy the lock files back), or accept it with the reason: `config.audit.ignore` in `composer.json`, `audit.ignore` in `package.json`. When a list can't be asked, the check says so and lets the push through.
- **Renewal prices:** every registration price is shown with "then €X/yr" (search, cart, checkout, order page, order email). An ending without a renewal price can't be sold, like one without a registration price.

### Authoritative DNS

*Where:* P02, `infra/scripts/05-powerdns-primary.sh` on server, `06-powerdns-secondary.sh` on ns1/ns2

PowerDNS 4.9.17.

- **server = hidden primary:** gmysql backend (DB `powerdns`), online DNSSEC signing (ECDSA P-256), API on `127.0.0.1:8081` (key in `/etc/northname/secrets/pdns-api`). Port 53 is reachable only from ns1/ns2 (firewall + `allow-axfr-ips`).
- **ns1 / ns2 = public secondaries:** gsqlite3 backend. They accept only TSIG-signed NOTIFY from server, and serve no AXFR. **Since P41 they take every customer zone from the catalog zone `catalog.northname.invalid`** (RFC 9432, producer on server, consumer on each secondary; 05 and 06 set it up). A zone appears within a minute and is **deleted when it leaves the catalog**. Autosecondary is off, because a zone it creates first is never adopted by the catalog. The shop's own domain is not a member: the secondaries know it by name. Member zones transfer without TSIG (PowerDNS 4.9 gives catalog members no key), which server's `allow-axfr-ips` and the firewall limit to ns1/ns2.
- **Transfers** use TSIG key `northname-xfr` (hmac-sha256); the secret is in `/etc/northname/secrets/tsig-northname-xfr` on all three. On a fresh secondary, run 06 with the secret piped from server, as the script header shows; later runs reuse the stored copy.
- **Zone cache:** zones created with `pdnsutil` aren't served until the 300 s zone-cache refresh or a pdns restart. Zones created through the API are served immediately. The app must use the API.
- **Signature freshness:** `SOA-EDIT=INCEPTION-EPOCH` and `SOA-EDIT-API=EPOCH`, so the presigned secondaries get fresh signatures at least weekly.
- **The shop's own zone** is made by 05 from `hosts.conf`:
  - **Nameservers:** `ns1` and `ns2` with their IPv4 and IPv6 addresses
  - **Web:** apex, `www` and `staging` → server
  - **Certificates:** CAA `letsencrypt.org`
  - **Mail (P44):** Amazon SES's three Easy DKIM CNAMEs where `SES_DKIM` has them, DMARC `p=none`, SPF `-all` (SES sends with its own MAIL FROM domain), and an MX to the service box, `mx1` (a null MX without one)
- **Delegation:** glue and the DS record are entered at the registry of the shop's domain; the installer says what. `delv <domain> SOA` shows whether it validates. **Before any DNSSEC key change,** publish the new DS at the registry first and wait at least the DS TTL plus the DNSKEY TTL (3600 s) before removing the old key.
- **Validating a zone before its DS exists:** `delv @<ns1's address> -a anchor.conf +root=<zone> <name> A`, where `anchor.conf` holds `trust-anchors { "<zone>." static-key 257 3 13 "<key>"; };`. It works with BIND 9.20 (checked in P41).

### Backups and monitoring

*Where:* P04, `app/Backups`, `app/Monitoring`, `infra/scripts/22-backups.sh`, Admin → System → Backups / Monitoring

- **The app decides, root does the work.** `northname-backup.timer` (every 5 min) runs `/srv/northname/bin/northname-backup`, which asks the environment that owns the server (`App\Support\ServerRole`: production once its release runs the app, staging until then) `artisan backup:next-task`, takes restic's settings for that one run from `backup:restic-env` and reports with `backup:report`. **`backup:restic-env` prints secrets: never run it by hand or log it.** The owner's Settings → Backups drive it, so **production enters its own when promoted** (backups switched off in production is a failing check).
- **A backup** is what `19-collect-backup.sh` gathers too (it calls `northname-backup collect`): both app DBs (ip_country_ranges structure only), PowerDNS with the shop's own signing key, `/etc/northname/secrets`, both `.env` (APP_KEY), each environment's `storage/app`, the certificates, which release each environment runs, and the push history with `infra/` and `docs/` in it, so a backup alone rebuilds everything. restic encrypts it with the repository password before it leaves; after each backup snapshots older than "Keep backups for" (30 days) are forgotten. Daily at "Daily at" (03:30 UTC; a missed one runs at once). Storage: S3-compatible (`s3:<endpoint>/<bucket>`), or SFTP with the server's own key (`/etc/northname/backup/sftp_ed25519`; `northname-backup key` and Settings → Backups → "Show the server's SFTP key" show its public half; a replaced server has a new one) and the storage's host key pinned from the setting. An SFTP folder without a slash in front is in the login's home.
- **The restore check** (monthly after a good backup; after the next good backup when one failed) restores the latest snapshot under `/var/backups/northname`, imports each dump into a scratch `restorecheck_*` database, compares tables with the live one, clones the history bundle and looks production's release up in it, checks the `.env` files, secrets and DNSSEC key, runs `restic check`, and drops it all. A run that never reports back counts as failed after 3 h. **`northname-backup selftest`** does backup and restore check against a throwaway local repository, with no credentials.
- **Monitoring:** `monitor:check` every 5 min from the scheduler (not queued, so a stopped queue is still seen). The checks are in `App\Monitoring\Checks`: backups, disk, failed systemd units, the websites over HTTPS (asked from server), errors people run into (below), ns1/ns2 SOA over IPv4 and IPv6 (IPv6 there goes through the upstream gateway, so it also watches the pin), certificates and DNSSEC signatures (Our renewals' dates), the WireGuard handshake, node's heartbeat, the EPP connection (after 60 min), Horizon, email delivery, margins. Server-wide ones run only in the owner environment. Root's view comes from `northname-facts` (every minute, `/var/lib/northname/monitor/facts.json`: handshake and failed units, nothing secret).
- **Alerts:** a failure that lasts its check's confirmation time is emailed at once (not queued) to Settings → Email → "Monitoring alerts to" (delivered even on staging) and shown to owners in the admin, again every 6 h (24 for certificates and margins), and its end too. Warnings and unknowns only show in the admin, and **an unknown never closes a failure**. "Send a test alert" on the monitoring page, or `monitor:test-alert`.
- **Errors people run into** (P73): `ErrorPages` writes down every answer of 500 and up except 503, for a page, a button or a program's call (`bootstrap/app.php`), and `Checks\AppErrors` tells: the first at once, another kind within the hour, the rest once a day. It reads `failed_jobs` too, except for email that a mail server refused. **Only where and what kind is kept, never the error's own words:** they can hold whatever somebody typed. A `TypeError` behind a button ends as a 419 in Livewire, so those are counted when they are reported. What should be no error is a refusal with a status under 500, or a 503.
- **Adding a check:** a class extending `App\Monitoring\BaseCheck`, listed in `Monitor::CHECKS`, answering unknown when it can't find out; test it in `MonitoringTest`, where `healthyServer()` builds a world to break one part at a time.
- **Monitoring can't see its own death** (scheduler, server or SES down): somebody outside does (P56, below).

### Looking from outside

*Where:* P56, `web/outside/watch.sh`, `App\Monitoring\{OutsideWatch,Pulse}`, runbook `docs/runbooks/monitoring.md`

- **One bash script for any Linux machine** (curl, dig): pages with the status each must answer, the nameservers over UDP, TCP, IPv4 and IPv6, DNSSEC. It learns first what works from where it stands (two root nameservers, a page elsewhere), so it never blames the shop for its own network. It tells after ten minutes, by email or push message, reminds, and says when it is over.
- **The service box runs it by itself** (`northname-watch.timer`, user `nn-watch`) as soon as Settings → Email has SMTP and "Monitoring alerts to". Its settings are a file of the box's configuration (`watch/settings`, `OutsideWatch::forBox()`), so **what it looks at is changed in `OutsideWatch::pages()`**, never on the box. Other machines take theirs from System → Monitoring → "Look from another machine".
- **The pulse** `/up/monitoring` (nginx lets it past staging's password) is 200 only while `monitor:check` runs and its alerts leave. With a signed name (`?watch=`) it says why not, and notes who looked; `Checks\SeenFromOutside` fails when nobody has for half an hour.
- **`Checks\ScheduledWork`** knows how every scheduled command ended (`ScheduledRuns`, table `scheduled_runs`): one failure warns, a command that hasn't ended well since the time before last is told. **So a scheduled command ends with an error only when it couldn't do its work.** What it found out is no error: give it `--scheduled` (as `monitor:check` and `payments:reconcile` have), and a registry nobody has set up is none either.
- **`Checks\Packages`** reads what `packages:check` (05:45, `composer audit`) learned last night.
- **Tests:** `tests/Feature/Monitoring/OutsideWatchTest.php` runs the real script in `Tests\Support\OutsideWorld`.

### Drills and continuity

*Where:* P56, `app/Drills`, Admin → System → Drills, runbooks `drills.md` and `continuity.md`

Every rebuild from a backup is written down, for practice or for real; the tool does it itself at its end (`drill:record`). Our renewals reminds half a year after the last one that worked. The record can't be changed. **A shop that closes** switches off "Take orders for new domains" (Settings → Billing, `App\Checkout\NewOrders`): no registrations and no transfers in, from the site or the API, while renewals go on. A new way to order a new domain has to ask it.

### Demo mode

*Where:* P76, `app/Demo`, `App\Providers\DemoServiceProvider`, `DemoController`, `/{locale}/demo`

- **`DEMO=yes` in `hosts.conf`** makes staging a demo. `Demo::on()` is the one question to ask; production is never one, by the configuration and by the class.
- **Everything that reaches a company outside is replaced:** every registry by `DemoRegistry` (the tests' `FakeBackend`, kept in `demo_registry`), every way to pay by the test payment, all email by `DemoMailbox` (`demo_emails`, read on the site). **A new registry, gateway or outside service has to stay out of a demo too.**
- **Every page, email and PDF says that it is a demo** (`demo.mark`). A new kind of document does the same.
- `demo:start` fills an empty shop only, `demo:end` empties only what was a demo and keeps the staff's sign-in; both refuse in production.
- **Tests:** `tests/Feature/Demo`, with `asDemo()`.

## The .fi worker

### WireGuard server ↔ node

*Where:* P03, `infra/scripts/07-wireguard.sh`, 2026-09-16

- **Tunnel:** interface `wg-northname`. server `10.77.0.1`, listening on UDP 51820. node `10.77.0.2`, dialling server over IPv4 with a 25 s keepalive.
- **Keys:** private keys stay on their host (`/etc/wireguard/northname.key`, 0600, not in the config). The peer's public key is piped in on stdin, as in the script header.
- **Direction:** node always initiates (leases jobs from server). Nothing on node accepts connections, not even over the tunnel. Services for node bind to `10.77.0.1` only and get a firewall rule for `iifname "wg-northname"` (from P24).
- **Check:** `wg show wg-northname` (latest handshake) and `ping 10.77.0.1` from node.

### Node API

*Where:* P24, `infra/scripts/13-node-api.sh`; protocol `docs/node-protocol.md` + `/protocol` schemas; app code `app/Node`, `app/Registry/Node`

- **Endpoints:** `http://10.77.0.1:8080` (production) / `:8082` (staging), path `/internal/node/v1/{heartbeat,jobs/lease,jobs/{id}/result,poll-messages}`. Only through the tunnel from node; nginx sets the FastCGI marker `NORTHNAME_NODE_API=1`, which the app requires.
- **Auth:** HMAC-signed requests and responses with `NODE_API_SECRET` (per environment, `/etc/northname/secrets/node-api-<env>`, bootstrap value in shared `.env`). Never print it.
- **`.fi` registry calls:** `FiEppBackend` → `NodeDispatcher` → a `node_jobs` row → the worker leases it and reports the result. Create, renew and transfer are never handed out twice. Payloads and results are encrypted and removed once read.
- **EPP password:** staff enter it in Settings → Registries. It is sealed to the worker's X25519 key and server keeps only a salted fingerprint node confirms. Requires node online.
- **Alerts:** `node:maintenance` every minute sends a Filament database notification when the heartbeat is older than 5 min.
- **After changing shared `.env` or cached config by hand:** run `artisan config:cache` as `nn-<env>` and reload `php8.4-fpm` (opcache doesn't check timestamps).
- **Tests:** `simulatedNode()` in `tests/Pest.php` gives a simulated worker speaking the real protocol.

### EPP worker on node

*Where:* P25, `/epp-worker`, `infra/scripts/08-epp-worker.sh`

- **What it is:** a standalone PHP 8.4 CLI daemon (no framework, no DB), namespace `Northname\EppWorker`. It heartbeats to server every 30 s and leases one job at a time over the signed node API, verifying every answer's signature. It keeps a single TLS EPP session with the client certificate, and runs the job.
- **Commands (P26):** every protocol command except `domain.list`, which Traficom can't do. The code is in `src/Epp/Commands/{Domains,Contacts,DomainCheck,PollQueue}.php`, contacts in `src/Epp/Traficom/FiContact.php`. **Traficom's quirks** are listed in `docs/node-protocol.md` §6 and were tested against its registry: one kind of change per update, registry-assigned contact IDs, locked = no transfer key, registrant change with a different business ID needs a key emailed to the holder. Read that section before changing a command.
- **Contacts:** the worker creates a registrant record once, remembers its Traficom ID and a fingerprint of the data (`contact-records.json` in the state directory, no personal data), and updates it only when the contact changed. Results carry `contact_handles`; server stores them in `contact_registry_handles` and sends `registry_handle` back. Finnish people need `registry_data.fi_identity`, people outside Finland `fi_birth_date`, organisations `registration_number`. Anything missing stops the job as `contact_incomplete` before Traficom sees it.
- **Readiness check (P27):** `php artisan registry:fi-acceptance` on staging runs 35 steps through node against Traficom's **test** registry and writes a report. Run it after any worker change. It refuses production. Server waits 70 s for node jobs (`NODE_OPERATION_TIMEOUT`), because in a burst a job can queue behind the 25-messages-a-minute limit.
- **Poll queue:** the worker forwards Traficom's poll messages to server (`POST poll-messages`) and acknowledges them only once stored. Server (`App\Registry\Node\PollMessages`) keeps them in `registry_poll_messages`; anything that isn't an echo of Northname's own change alerts staff and checks the domain against the registry at once (P43), so whatever differs lands in the drift report instead of being copied over unseen.
- **Where it may connect to (P51):** the registry on port 700, a resolver, and server's API through the tunnel. `/etc/northname/epp-worker.nft` says so for the
  user `epp`, in a table of its own that the service loads before every start; without it the worker doesn't start. **A worker that needs to reach anything else
  needs a line there** (08). Node against Katakri, point by point: `docs/katakri-node.md`; update it when 01, 02, 03, 07, 08 or 14 change.
- **Session:** a hello after 2 idle minutes (Traficom's test registry dropped quiet connections after about 5). A command whose write failed is logged in again and sent once more; a command whose answer was lost is never repeated. At most 25 EPP messages a minute, and poll forwarding uses at most half of that.
- **Instances:** systemd `northname-epp-worker@<instance>`, one per environment, as user `epp`, hardened (systemd exposure 1.5). **staging** → node API `:8082`, `EPP_ENVIRONMENT=test`, test certificate. **production** isn't configured by anything yet: 08 refuses to write it until somebody confirms Traficom's production EPP host with Traficom and adds it there, and `install_worker` in `setup.sh` then has to write that instance's config too.
- **Files:**
  - config `/etc/northname/epp-worker/<instance>.env`: 0600 `epp`, holds the node API secret; the worker refuses a group- or world-readable one
  - state `/var/lib/northname/epp-worker/<instance>/`: the X25519 `config.keypair`, and `epp.password` once staff send it
  - releases in `/opt/northname/epp-worker/releases`, `current` symlink
- **Safety rails:** it won't log in when the Settings environment differs from the instance's, or when the host isn't in the instance's `EPP_ALLOWED_HOSTS` (staging: `epptest.ficora.fi`). It backs off after failed logins (15 min after an authentication refusal) and starts a new session after 40 h (limit 45 h). The server's certificate is always verified: system CAs, or `EPP_CA_FILE`; Traficom's test certificate verifies with system CAs.
- **Logs:** JSON lines in the journal, kept 90 days (`journalctl -u northname-epp-worker@staging`). Events, job IDs, commands, codes and durations only; secrets, payloads and EPP XML are never logged.
- **Deploy:** `./northname push epp-worker "msg"`. Server CI runs Pint, PHPStan and Pest (a mock EPP server over real TLS with a client certificate, plus a fake node API that checks every request against the `/protocol` schemas), then builds a release. The tool takes it to node with the administrator's key, because server has none of its own for node. `northname-epp-worker-install` smoke-tests it (version, `check-config` per instance), switches, restarts enabled instances and switches back if one doesn't stay up. `composer.json` lists every PHP extension with `platform-check`, so a missing one fails before the switch.
- **Writing an instance config:** the secret goes from server straight into `08-epp-worker.sh`'s standard input and is never printed (`install_worker` in `infra/setup.sh`).
- **Check from server:** `NodeStatus::current()` on staging has the heartbeat, worker version, environment, `epp_connected` and `epp_error`, which explains why it isn't connected.

### EPP client certificates

*Where:* `infra/scripts/14-epp-client-certs.sh`, node, 2026-09-16

- **Why:** Traficom authorises every EPP request by account **and** TLS client certificate, and allows only the caller's registered IP (its *EPP interface* document, 2.1). Limits from the same document: 30 messages a minute per user, max 4 sessions, idle cut after 30 min, session max 45 h.
- **Files:** `/etc/northname/epp/{test,production}/client.key` (RSA 4096, 0600, **never leaves node, never printed**) and `client.crt` (self-signed, `clientAuth`, two years). One pair per environment because the EPP accounts are separate. The script never replaces an existing key.
- **Public copies** for uploading to Traficom come to `docs/traficom/certs` and `web/resources/certificates` when node is installed. They belong to the installation, and git leaves them alone.
- **Rotation:** before they end, move the directory aside, re-run 14, upload the new certificate, and replace the public copy in `web/resources/certificates` (Our renewals reads it, P55). `08-epp-worker.sh` hands the files to the `epp` user.

## Registries

### Registry pipeline

*Where:* P20, `app/Registry`, `app/Orders`

- **Contract:** backends implement `App\Registry\RegistryBackend` and throw only `RegistryError` (retryable / permanent / needs human; the message is shown to staff, so never secrets or URLs with keys). `info()` must throw `object_not_found` for domains outside the account. Adapters register with `BackendManager::extend()`. A backend without an adapter parks its operations for staff.
- **Starting work:** only `OperationQueue::queue()`, with an idempotency key for order items (`order_item:<id>:<action>`). Paid orders go through `OrderFulfilment::start()`. The `request` holds summaries only; transfer auth codes are read from the encrypted `domains.auth_code`.
- **Running:** `RunRegistryOperation` on queue `registry` (Horizon `supervisor-registry`, 1 process). The runner claims under a row lock. Backoff 1 min to 2 h, 7 attempts, then needs human. Repeated register/renew/transfer attempts check the registry first. `registry:sweep` runs every minute.
- **Waiting:** a backend may also throw `RegistryError::waiting()`, which parks the operation in the **waiting** status until a person reports the result (the .ax queue, P23). It is not an error and never refunds.
- **Outcomes:** `OperationCompletion` updates domain, order item and order. A failed or cancelled register/renew/transfer calls `RefundsFailedOrderItems` (`CreditRefunds`: back to account credit, P31). Staff retry or cancel waiting operations in Admin → Registry operations (audited).
- **Tests:** `app(BackendManager::class)->fake()` returns the shared `FakeBackend`.
- **Larastan:** it ignores enum casts, so add `@property SomeEnum $column` to a model before app code compares that attribute.

### Dynadot

*Where:* P21, `app/Registry/Dynadot`

Every ending that isn't .fi or .ax.

- **Key and mode:** Admin → Settings → Registries (sandbox switch). Allow only server's address at Dynadot; node and the nameservers never call it.
- **The URL carries the API key**, so it must never reach a log, an exception or an error message. `DynadotApi` builds its own messages; Dynadot's own `Error` texts are safe and are passed through.
- **Tier limits (regular):** one request a second, one thread, and **one domain per search**. `DynadotApi` serialises every call with a cache lock; `check()` works through a `search_budget_seconds` budget and leaves the rest unknown ("Try later" in the storefront).
- **Answers are always HTTP 200**: success is `ResponseCode` 0 in the body. Errors map to RegistryError kinds in `DynadotApi::error()`.
- **Contacts (P22):** `DynadotContacts` creates a Dynadot contact record the first time a customer contact is used and keeps the ID in `contact_registry_handles`, so whois shows the customer. The phone is split into `phonecc`/`phonenum` with libphonenumber; an unreadable number stops the order with a clear message. Contact changes go through `set_whois`; **`edit_contact` needs every field**, so P40 must send the whole contact or make a new record.
- **Letting a domain go (P74):** there is no command that unlocks. `get_transfer_auth_code` with `unlock_domain_for_transfer=1` does it on the way; where Dynadot refuses that, the operation waits for a person. A transfer away is denied with `authorize=deny`. Both had been guessed wrong, and the fixtures with them: **try a command in the sandbox before writing its fixture.**
- **DNSSEC (P22):** `set_dnssec` / `clear_dnssec`, one DS set per domain, and **both take `domain_name`** (the documentation says `domain` for clear; it doesn't work).
- **This is Dynadot's old API:** its documentation calls it "legacy, scheduled for retirement", without a date (2026-12-23). The successor is a REST API whose version 2 is in beta.
- **Transfers (P22):** `get_transfer_status` (`transfer_type=in`); `registry:poll-transfers` asks hourly about every domain waiting, and flags one still waiting after `northname.registry.transfer_stale_days` (10) for staff. Locking is idempotent: "already locked" counts as done.
- **Premium names** are flagged from the search price text and are **not ordered automatically**; Dynadot refuses them without a premium flag, which becomes a "needs human" operation.
- **Balance:** Dynadot pays from a prepaid balance. `dynadot:check-balance` runs daily and warns staff below the limit in Settings → Registries (default €50).
- **Costs:** `dynadot:sync-prices` nightly at 03:30 fills `tld_costs` in EUR for the Dynadot endings **already in the catalogue**. `dynadot:import-tlds` (P29, also a button on Admin → Catalogue → Endings) puts every ending Dynadot sells into the catalogue, active; it never changes an ending that is already there, and never touches one whose backend isn't Dynadot. Restore is a one-off row; other actions are priced per period. It fills empty registry facts (grace, redemption, periods), never overwrites, and runs the margin check afterwards.

### OVH

*Where:* P28, `app/Registry/Ovh`

`.ovh` and any other OVH ending the catalogue lists (`tlds.backend = ovh`).

- **Credentials:** Admin → Settings → Registries → OVH (application key, secret, consumer key, API host, subsidiary, account NIC, low-balance limit). Every request is signed with OVH's own clock (`/auth/time`, cached as an offset). **Keys, the consumer key and the signature never reach a message, a log or an exception**; OVH's `message` and `class` are safe and are passed through. `registry:ovh-check` prints the consumer key's rights and names what is missing.
- **Ordering is the cart:** create → add the domain → configure (owner contact, conditions, DNS, account roles) → `GET …/checkout` for the price → `POST …/checkout`. **A quote more than €1 from the catalogue cost stops the order** (`ovh_price_changed`); nothing is bought at a surprise price.
- **No offer at all is no answer** (P65): a name somebody has comes with an offer to transfer it, so an empty list says neither "free" nor "taken". `check()` leaves such a name out, and the search shows "Try later". **OVH has stopped creating new .ovh names** (its own page, 2026-12-23); existing ones are renewed as before, so .ovh has "New registrations" off (see "Pricing and catalogue").
- **OVH finishes the work asynchronously.** Register, renew and transfer park the operation as **waiting** and `registry:poll-ovh-tasks` (hourly) completes it, like the .ax queue. A task OVH abandons fails the operation and refunds; one running over 24 h warns staff.
- **Contacts:** a `/me/contact` record per customer contact, kept in `contact_registry_handles`, so whois shows the customer. The shop's own NIC is only for the roles OVH forces through an account. **Changing to a different holder is a trade at OVH:** a person makes it in OVH's panel and reports it with "Done by hand" (P66).
- **DNSSEC:** OVH publishes from the **DNSKEY**, not the DS record, so `addDs()` asks for a person; removing works. P41 has the keys and should close this.
- **Money:** `ovh:sync-prices` (03:45) fills `tld_costs` then checks margins. OVH's catalogue quotes in **micro-units** (100 000 000 = €1), gives periods as an interval plus a unit, and puts **registration and renewal both under `create-default`**, told apart by `phase` (0 = the first period, 1 = every one after). It publishes only a one-year price, so longer periods are worked out as the first year plus renewals. `ovh:check-balance` (07:15) warns when the account can no longer pay. `.ovh` **needs a markup rule before it can be sold**.
- **OVH's `status` filter only takes upper case.** `?status=valid` answers 400 "isn't formatted correctly". `OvhBalance` therefore reads the list unfiltered and checks each method's own `status`, and **a question OVH would not answer is reported as unanswered, never as "there is no way to pay"**: the opposite once sent somebody looking for a card that was there all along.
- **Tests:** `Tests\Support\FakeOvh` answers every endpoint from state (`FakeOvh::install()`).

### .ax manual queue

*Where:* P23, `app/Registry/Ax`, Admin → Registry → .ax tasks

- **How it works:** the .ax registry has no API, so `AxManualBackend` turns every change into an `ax_tasks` row and parks the operation in the new status **waiting** (`RegistryErrorKind::Waiting`, not a failure — "needs human" still means something is wrong). Staff do the work at portal.whois.ax and report the result, which is handed to the pipeline as if a registry had answered: domain, order item and order finish exactly as for .fi or Dynadot.
- **One task per operation.** A repeated attempt or "Retry now" finds the open task. Cancelling the operation closes the task (`RegistryOperationObserver`), so the queue never shows work nobody wants any more.
- **Which operation the task belongs to:** backends get domain names, not operations, so the runner records the operation in `CurrentOperation` for the length of one run.
- **The task page** has the steps to follow and the exact data to enter (`AxTaskInstructions`, English only like the rest of the admin). The transfer key is not on the page: "Show the transfer key" reveals it and writes an audit entry (`domain.auth_code_shown`).
- **Reporting:** "Mark as done" asks for the expiry date the registry shows (register, renew, transfer) or the transfer key (auth code); "Could not do it" asks for a reason, fails the operation and refunds the order item. The customer is emailed in their own language (`DomainReady`, or `OrderFinished` when an order they placed is over with it; `DomainRequestFailed`).
- **Reminders:** a task not reported within Settings → Registries → "Hours to complete a manual .ax task" (default 24) is overdue; `ax:remind` runs hourly and warns staff again every `reminder_every_hours` (12).
- **whois.ax is the only automatic source** (`AxWhois`, TCP port 43, one query a second, cached 5 min; an answer that is neither a record nor "not found" is an error, never "free"): availability for the storefront, expiry, nameservers and the registrar name. A domain whose whois registrar isn't `northname.ax.registrar_name` counts as **not in our account**, so a repeated registration is never mistaken for one that already went through, and `registry:poll-transfers` can see an .ax transfer arrive without making a task. **Check that name after the first real .ax registration.**

### Reconciliation with the registries

*Where:* P43, `app/Registry/Reconciliation`, `App\Jobs\ReconcileRegistry`, Admin → Registry → Registry drift

- **What it does:** `registry:reconcile` (nightly 01:30) asks each registry about the domains Northname holds there (active, expired, in redemption) through the adapter's read-only `snapshot()`. Every difference becomes a `registry_drifts` row and every run a `registry_checks` row. **Nothing changes by itself**, neither at a registry nor in Northname's records. `--domain=<name>` checks one domain now and prints what differs; `--backend=<name>` limits the run to one registry.
- **How each registry is asked:**
  - **Dynadot and OVH** list their whole account (`northname.reconciliation.list_accounts`), so a domain Northname doesn't know shows up too.
  - **Traficom:** `domain.info` per domain through node (it has no list command), with no lock to compare.
  - **.ax:** read from whois.ax (expiry, status, nameservers; no DS).
  - **DS at Dynadot isn't compared:** `get_dnssec` is undocumented.
- **What is compared** (`DriftField`):
  - missing from the registry account, or not in Northname;
  - expiry, by date;
  - status, only where it means something: renewed there but lapsed here, redemption or deletion there;
  - nameservers, by hostname;
  - DS records and the lock;
  - whether the holder is hidden (P67). Where nobody knew it here, it is learned from the registry instead: the one thing a check writes by itself;
  - **renewed by the registry itself** (Dynadot's renew option, OVH's automatic renewal, Traficom's `autoRenew` status).
- **Never the alarming guess:**
  - **Missing** means only the registry's own "not in our account". A domain it couldn't answer for is `unreadable`, and the run counts and names it.
  - **A registry that can't be asked** fails the run, and staff are told nothing was marked missing or changed. For .fi that includes node offline, not connected, or on the wrong environment; for Dynadot, an account listing that stopped before its end (100 pages).
  - **One not set up** is skipped quietly.
- **Runs in pieces:** each job asks for `budget_seconds` (30), then hands the rest to the next job, one after another (default queue). A .fi answer waits `node_timeout_seconds` (20).
- **Staff** (`RegistryDrifts`, audited as `registry_drift.accepted` / `.dismissed`):
  - **Accept the registry's value:** expiry keeps Northname's time of day; nameservers may adopt a zone; a missing domain is recorded as moved away (P49 alert) or deleted, as staff choose. An open expiry difference and status difference are accepted together.
  - **Dismiss** with a reason. It stays quiet while unchanged; once the two agree it is resolved, so a recurrence is raised again.
  - **Dismiss only:** unknown names (there is no import) and a registry renewing by itself (switch it off there).
  - **Per row and page:** "Check again" on each row, "Check all registries now" in the header.
- **Alerts:** staff get an admin notification for new differences or a failed run. A new nameserver difference also sends the owners P49's `nameservers_changed` alert, with source `registry`.
- **Tests:** `tests/Feature/Registry/RegistryReconciliationTest.php`. `FakeBackend::moveExpiry()`, `drop()`, `renewsByItself()` and `withoutAccountListing()` change the registry behind Northname's back.

## The shop

### Data model

*Where:* P13

- **Where it's defined:** migrations `2026_09_16_*`; enums in `app/Enums` (backed string values, labels via `HasHeadlineLabel`).
- **Money:** always integer `*_cents` plus `currency`. `order_items` snapshot price and cost.
- **Ledger:** `ledger_entries` is append-only with a running `balance_after_cents` (`Account::creditBalanceCents()`).
- **Encrypted columns:** `domains.auth_code`, `contacts.registry_data`, `payments.raw`. Never display them in admin or logs.
- **`registry_operations`:** has a `uuid`. Its `request`/`response` hold summaries only, never secrets.
- **Catalogue:** `tlds.backend` is `fi_epp` / `ax_manual` / `dynadot` / `ovh`. `tld_costs` are per action and period (whole-period cost). `price_rules` with `tld_id` and `action` both null is the default.
- **Seeding:** `CatalogueSeeder` is idempotent and never creates users. Run it manually per environment. Which endings are sold is only its word for a new shop; staff's stays.
- **Admin:** the Filament resources for domains, orders, payments, payment requests, accounts and registry operations are read-only (`can*` all return `false`); changes happen only through audited actions (record bank payment, refund to PayPal/BTCPay, freeze, retry/cancel).

### Settings

*Where:* P16

- **Storage and access:** integration credentials live only in the `settings` table (all values encrypted). Read them through typed group classes in `App\Settings\Groups` (`RegistrySettings`, `PaymentSettings`, `EmailSettings`, `BackupSettings`, `BillingSettings`), never via `config()`/`.env`.
- **Adding a setting:** add a `SettingDefinition` to the group; the admin page, validation and `missingRequired()` pick it up.
- **Missing values:** throw or propagate `MissingSettingException`; don't invent fallbacks for credentials.
- **Admin pages** (`App\Filament\Pages\Settings`, `/admin/settings/*`):
  - a save needs an authenticator code, asked for only once the page's own fields are valid
  - a save stores only the fields changed on that page, so one left open puts nothing back
  - secrets are write-only
  - sandbox → live needs confirmation
  - audits carry key names only
- **Integrations:** override `testConnection()` on their page with a real connection test.
- **Traficom EPP password:** `SettingType::NodeSecret`, never stored on server (forwarded to node from P24).
- **Mail:** settings apply when the mail manager is first resolved. Saving Email settings runs `queue:restart`, so workers pick them up after their current job (P44); other groups still need a Horizon restart.

### Languages

*Where:* P12, `app/Support/Localization`

- **Where each language applies:** EN / FI / SV (`config/northname.php` `locales`). Public pages live under `/{locale}` (`Route::prefix('{locale}')` + `SetLocaleFromUrl`), with hreflang alternates and x-default `/`. `/` redirects to the visitor's language.
- **How the language is picked:** pages without a prefix (Fortify auth, `/account`) use `ResolveLocale` (web group): cookie `locale`, then `users.locale`, then `Accept-Language`, then `en`. The admin panel stays English.
- **Switching:** `/language/{locale}?redirect=/path` sets the cookie and, for a signed-in user, `users.locale`. It only redirects to local paths. `User::preferredLocale()` makes emails and notifications use that language.
- **Translations:** `lang/{fi,sv}.json` (English sentence as key) and `lang/{fi,sv}/{auth,passwords,pagination,validation}.php`. `TranslationsTest` fails CI when a customer-facing text or framework/Fortify string lacks fi/sv or loses a `:placeholder`. Scanned paths: `TranslationAudit::SCAN_PATHS`. Admin code (Filament, Node, Settings, Registry) isn't scanned. **When adding customer-facing text, add fi and sv in the same change.** Somebody who speaks neither may leave them to others: in a pull request the check lists what is missing and passes (`TRANSLATIONS_MAY_COME_LATER`), and `php artisan translations:missing [language]` shows the same list. Nothing of the kind goes into a version.
- **Formatting:** `LocaleFormat::money($cents)` (en_IE `€1,234.50`, fi/sv `1 234,50 €`), `date`/`dateTime` (its own Finnish formats: Carbon's put the weekday before a date and leave the year out of a time), `domain()` (show Unicode) and `domainToAscii()` (store and send ASCII, validates hostname rules). Blade: `@money`, `@date`, `@dateTime`, `@domain`.

### Pricing and catalogue

*Where:* P15, `app/Pricing`, `app/Filament/Resources/{Tlds,TldCosts,PriceRules}`

- **Price:** `PriceQuoter::quote($tld, $action, $years)` (one period) and `quotes()` (every period with a cost). Price = wholesale cost + the most specific active rule (TLD+action > TLD > action > default, then priority), at least the rule's minimum margin, rounded up. **No active rule = no price**, so nothing is sold at cost by accident; costs are per whole period, so prices are too.
- **An ending without new names** (`tlds.new_registrations` off, P73): its registry goes on renewing, and gives out nothing new. `is_active` alone decides about renewals, transfers and the price list. **Whatever is about a new name asks for `Tld::OPEN` or `isOpen()`:** the search, watched names, the endings' pages, availability in the API. A registration there has no price, so nothing can order one by another way. Switching an ending off altogether stops the renewals too.
- **Snapshots:** `PriceSnapshot::forCartItem()` prices a cart item today and `hasChanged()` compares it with the price stored when it was added. Order items keep price and cost at checkout (P30).
- **Admin → Catalogue:** Endings (TLDs), Wholesale costs (euros in the form, cents in the database) and Markup rules (markup in %, stored in basis points). **Every catalogue change is audited** by `CatalogueObserver`, whoever makes it: admin, seeder or a cost sync. The nightly Dynadot sync writes one entry for all of its costs instead (`catalogue.dynadot_price_sync`, with the old and new prices), and finding the same price again is no change.
- **Margins:** Admin → Catalogue → Margins lists cost, price and margin per ending, action and period. `pricing:check-margins` runs daily and warns staff (admin notification + audit) about endings with no active rule, a margin under `northname.pricing.thin_margin_share`, or a price at or below cost. **P21's cost sync must run it after syncing.**

### Storefront

*Where:* P14, `app/Storefront`, `app/Livewire/Storefront`, `resources/views/storefront`

- **Pages** (inside the `{locale}` group): home `/{locale}`, cart `/{locale}/cart`, and the legal texts and contact page of P50. Design ported from `storefront/index.html` into `layouts/storefront.blade.php` + `resources/css/storefront.css` (plain CSS, no Tailwind) and `resources/js/storefront.js` (hero contour lines). Since P40 the sign-in and account pages use the same layout (`layouts/auth`, `layouts/account`); the Tailwind `layouts/guest.blade.php` is gone.
- **The header** has three parts that move into a menu (`<details data-menu>`) as the window gets narrower: the shop's pages, the way to sign in, the languages. Each is written once, in `storefront/partials`, and shown in one of the two places by the style sheet. **A new link goes into both, and a narrow window has no room beside the name:** `checkMenu()` opens the menu at four widths, in three languages, and looks for each link.
- **Fonts** are downloaded at build time by the Vite fonts plugin and served from our own domain. **Never add a font CDN link**: visitors' browsers must not call fonts.googleapis.com, fonts.gstatic.com or fonts.bunny.net (privacy, and a test enforces it).
- **Search** (`DomainSearchService`): parses what people type (name, domain or URL), refuses labels that can't be domains, offers å/ä/ö only for endings whose `idn_characters` allow them, and checks availability in bulk per backend. Results are cached 60 s; the Livewire component allows 30 searches a minute per IP, **and "More endings" costs the same as a search**. Endings are ordered: typed ending, direct (.fi/.ax), `northname.storefront.featured_tlds`, then name.
- **Paged and progressive** (P29, ~700 endings): `search(..., ask: false)` draws a page of `search_page_size` (12) from the database alone — no registry is asked, so the page is there in milliseconds — and every row starts as **`checking`**. `wire:poll` then calls `resolve()` every second until nothing is pending. **`checking` and `unknown` are different**: a registry that refuses says "Try later" at once, a slow one is asked again until `search_max_polls` (15). When adding a search test, call `resolve()` after `search()` or the statuses will still be `checking`.
- **A link can search at once:** `/{locale}?q=name` (P65). A taken name has "Watch" where a free one has "Add".
- **Prices** (`App\Pricing`): `PriceQuoter::quote()` = cost + the most specific active `price_rules` markup, rounded. **No active rule means no price**, so nothing is ever sold at cost by accident: the storefront shows "Price soon" and the item can't be added. P15 extends this (admin, snapshots, margin report).
- **Cart** (`CartManager`): a `carts` row found through `session('cart_id')` for guests and through the account for customers; `MergeGuestCart` moves a guest cart into the account at sign-in. Items keep the price shown when added, and the cart page flags a change.
- **Adding pages or text:** put them in the `{locale}` group, link with `route()`, and add the fi/sv translations in the same change.

### Checkout

*Where:* P30, `app/Checkout`, `app/Livewire/Storefront/CheckoutPage.php`, `/{locale}/checkout`, signed-in and verified only

- **Placing an order** (`Checkout::place`): nothing is saved unless, at that moment, the following all hold. Otherwise the customer gets a `CheckoutProblem` in their language.
  - the holder's details meet every registry's rules (`ContactRules`)
  - the terms for each registry in the cart are accepted
  - the payment method is set up
  - every price still matches the cart (a changed price updates the cart and asks again)
  - every registry confirms again, without the search cache, that each name is free (a taken name is removed from the cart)
- **What it creates:**
  - an order `pending_payment` with `contact_id`, and items with price and cost snapshots (VAT 0 until P35)
  - `order_agreements` rows: key, version, URL, time, IP
  - one open `payment_request`
  - then it empties the cart and emails `OrderPlaced`
- **Holder rules:** .fi needs a valid Finnish identity code (`FinnishIds`, checksum and date) for people in Finland, a birth date for people elsewhere, and a business ID for organisations (checksum when Finnish) plus the holder type. A Finnish postcode has five digits, and phones are stored as E.164 via libphonenumber. The identity code goes to `contacts.registry_data` and is never sent back to the browser ("already on file"). The form is `ChoosesHolder` (P66): another person's name written over a holder whose domains are with us makes a new holder.
- **Terms:** `config('northname.checkout.agreements')`: Northname's terms and the request to start at once (all, P50), Dynadot terms of use and ICANN registrants' benefits (Dynadot endings), Traficom M68 (.fi), .ax M68 (.ax). **Bump a version whenever somebody else's document changes**; our own texts carry their version themselves.
- **Payment methods** (`PaymentMethods`): only those with a gateway adapter (P31 below) whose settings are complete, in the order the law wants (P50), and none chosen in advance. Account credit only when the balance covers the order. With none, checkout says payment isn't open yet. Deadline: the bank payment term for bank transfer, otherwise `payment_hours` (24).
- **Order numbers** (`Order::numberFrom()`, `OrderPlaced::number()`) are the **end** of the order's UUID, which is random. Its start is the time: every order of the same minute shares it, so never shorten an ID from the front. MariaDB finds an ID only in small letters: search with `strtolower()` or `forceSearchCaseInsensitive()`.
- **Expiry:** `orders:expire` every 15 minutes: an unpaid order past its deadline becomes `expired`, its items `cancelled` and its payment request `expired`. A part payment already received goes to account credit, and the customer gets `OrderExpired`.
- **Customer pages:** `/account/orders/{uuid}` (404 for other accounts, shows payment instructions while waiting). `OrderFulfilment` registers domains to the order's contact. Since P40 the order page is part of the client area.

### Guides, a page for each ending, and free tools

*Where:* P70, `app/Guides`, `app/Tools`, `resources/guides`, `GuideController`, `ToolController`, `/{locale}/{guides,tools}` and `/{locale}/domains/{ending}`

- **The guides** are Markdown, one file per language, read like the legal texts (`App\Support\Text\MarkdownFile` says how they are written): `resources/guides/{en,fi,sv}/{transfer,email}.md`, and `endings/{fi,ax,com,…}.md` for endings somebody has written about. **Never a price or the shop's name in them:** prices are drawn from the catalogue as the page opens, what depends on the shop comes from `GuideFacts`. A new guide is three files and its name in `Guides::GENERAL`; a text about an ending is three files called after it. A test holds the three languages to the same sections, facts and links.
- **Every ending on sale has a page** (`EndingPages`) with the prices of the price list (`EndingPrices`) and only what the app itself goes by (`EndingTexts`): where the catalogue doesn't know something, the page is silent. An ending without new names has none. Config `northname.guides`: `open_to_anyone`, `https_only`.
- **Search engines:** `/sitemap.xml` (`App\Storefront\Sitemap`; **a new public page goes in there**), `/robots.txt` (a route, so no such file may stand in `public/`), and on each page its description, its address (`canonical`), the other languages (`Locales::addresses()`) and `StructuredData`. A page nobody should find has `@section('noindex')`.
- **The tools** (`/tools/{dns,dnssec,email,whois}?name=…`) need no sign-in. DNSSEC and email are P64's checks on anybody's domain (`DomainChecks`; `HealthContext` without a domain of ours). **Strangers' nameservers are asked only at public addresses** (`Zones::nameservers()`), or somebody could have us knock on our own network.
- **WHOIS: the reader's own browser asks the registry** (`resources/js/whois.js`), so the answer doesn't pass through us and the registry's terms are between those two. Our server asks only for registries that refuse web pages (`northname.tools.rdap_by_us`, .fi among them) and whois.ax. `WhoisRecord` and `whois.js` read the same out of an answer: change both.
- **Limits** (`LookupLimits`, `northname.tools`): 20 look-ups a minute and 300 a day for one visitor (an IPv4 address, or the network of an IPv6 one), 5 at the same time for everybody, and so many questions for each registry we ask ourselves.
- **What people look up is kept nowhere:** nginx's log leaves out everything after the "?" (`04-app-stack.sh`), which also keeps signed links out of it. The privacy policy says so and names the log (`WebServerLog`).
- **DNSSEC of an ending** (`tlds.supports_dnssec`) is yes, no or **null, "not so far"**. Dynadot's list doesn't say it, so `dynadot:learn-dnssec` (daily 03:40) asks the DNS whether the zone that holds the ending's names is signed. It writes down only a yes; what isn't signed yet is looked at again the next night, and what staff have set is never touched.
- **Questions to `dig` and `delv`** put the name after `-q` and the type after `-t` (`DigLookup`): `dig in DS` and `dig mx DS` ask about something else, because dig has those words for itself. `Zones::ofEnding()` gives the zone an ending's names stand in: .co.uk is one, .co.at is a part of .at. **Try new look-ups with .in, .ch, .mx and .co.at.**
- **Tests:** `tests/Feature/{Guides,Tools}`; `readable()` in `tests/Pest.php` gives a page as people read it.

### Brand assets

*Where:* P46, `web/scripts/brand`, `App\Support\Brand`, `docs/brand/README.md`

- **Generated, never hand-edited:** `npm run brand` builds logos, favicons, app icons, link previews and social covers from `scripts/brand/spec.mjs` (the arrow path, the storefront colours, Familjen Grotesk 700). Run it on server after `npm run build` (it needs the downloaded fonts), then copy `public/brand`, `public/favicon.*`, `public/apple-touch-icon.png`, `public/site.webmanifest`, `resources/brand` and `docs/brand/contact-sheet.html` back to the PC.
- **Published SVGs carry no text and no outside URL:** the wordmark is outlined, and a test enforces it.
- **Using them:** `App\Support\Brand` (logo, mark, emailLogo, socialImage per locale, theme colours); `<x-brand-head>` in the storefront and account layouts adds icons, manifest, theme colour and the link-preview tags; the mail header override shows the logo in every customer email; `AdminPanelProvider` sets the panel logo and favicon; `resources/brand/invoice-logo.*` is for P35's PDFs.
- **nginx** serves `/site.webmanifest` as `application/manifest+json` (04-app-stack.sh).

## Money

### Payments and account credit

*Where:* P31, `app/Payments`, `app/Billing`

- **Gateways:** each way to pay implements `App\Payments\Contracts\Gateway` and registers with `Gateways::extend()` in `AppServiceProvider` (the `PaymentGateway` enum is only the stored key).
  - A gateway provides: availability, payment time, `prepare()` when a request opens (bank: the RF reference), customer `instructions()` and whether it can top up credit.
  - Only methods with an adapter are ever offered. Today that is bank transfer, account credit, PayPal (P32) and BTCPay (P33). WebMoney was dropped (2026-09-23).
  - Requests are opened only through `PaymentRequests::open()`.
- **All money arriving goes through `PaymentSettlement::receive()`** (idempotent per gateway + reference):
  - the full amount → request and order paid → `IssuesInvoices` (stub `PendingInvoices` until P35) → `OrderFulfilment::start`
  - less → the request stays open and the customer is told what is still due
  - more → the difference goes to credit
  - a request that is no longer open → everything goes to credit
  - customer emails are sent after commit
- **Paying from credit:** `payFromCredit()` runs inside checkout's transaction.
- **Ledger:** write only through `App\Billing\Ledger` (`credit`/`debit`). It locks the account row and throws `InsufficientCredit` rather than go below zero. Never create `ledger_entries` directly.
- **Refunds:** `CreditRefunds` refunds a failed paid item to credit once (a `refunds` row, a ledger entry, the `OrderItemRefunded` email). Refunds staff make themselves are P36's `ManualRefunds`; refunds back to PayPal and BTCPay are P32/P33.
- **Top-ups:** `CreditTopUps`, from `POST /account/credit`. An order with one `credit_topup` item; `OrderFulfilment` credits it when paid. Limits are in `northname.credit`.
- **Bank transfer:**
  - **References:** RF references (`RfReference`, ISO 11649 on a Finnish 7-3-1 reference) = request ID + 100000.
  - **Recording:** staff record arrivals in Admin → Billing → Payment requests → "Record bank payment", with the bank's archive ID as the reference, or import the bank's `camt.053` statement (P36), which matches on the reference and books the same way.
  - **Details:** the bank details and payment term come from Settings → Payments.

### PayPal

*Where:* P32, `app/Payments/PayPal`, `PayPalController`

- **Credentials:** client ID, secret, webhook ID and sandbox switch in Settings → Payments; `PayPalApi` picks `api-m.sandbox.paypal.com` or `api-m.paypal.com`. Errors (`PayPalError`) carry PayPal's error name, issue and debug ID only; never log tokens or request bodies. Only `paypal_order_id`, `capture_id` and status go into `payments.raw`, no payer data.
- **Flow:** `GET /payments/paypal/{request}/start` (signed in, own account) creates the PayPal order for what is still due and redirects to PayPal; `GET /payments/paypal/return?token=` captures and calls `PaymentSettlement::receive()` with the **capture ID as reference**; `/cancel` goes back to the order. Create/capture/refund send `PayPal-Request-Id`.
- **Webhooks:** `POST /payments/webhooks/paypal` (routes/webhooks.php, prefix `payments/webhooks`, no web middleware). `PayPalWebhooks` verifies each delivery with PayPal (raw body passed on unchanged), dedupes by event ID in `gateway_events` and handles capture completed/refunded/reversed/denied and dispute created. **nginx exempts `/payments/webhooks/` from staging basic auth** (04-app-stack.sh), for P33/P34 too. No webhook ID → 503 so PayPal retries.
- **Refunds:** `PayPalRefunds::refund()` (Admin → Billing → Payments → refund action) and `record()` (webhook), once per PayPal refund ID. Updates payment status, calls `IssuesInvoices::creditNoteFor()`, emails `PaymentRefunded`; a refunded credit top-up debits the ledger (refused if the credit is spent).
- **Chargebacks:** a reversal marks the payment `reversed` and calls `AccountFreeze::freeze()`: `accounts.frozen_at`, registry locks queued for active domains, staff alert. While frozen, `OperationQueue` refuses `auth_code` and `set_lock` with `locked=false`. Staff lift it in Admin → Billing → Accounts.
- **Tests:** `tests/Feature/Payments/PayPalTest.php` fakes PayPal with `Http::fake` (`fakePayPal()`).

### BTCPay Server

*Where:* P33, `app/Payments/BtcPay`, `BtcPayController`

- **Settings:** server URL, store ID, Greenfield API key (permissions: view store settings, create and view invoices, create pull payments; nothing else) and webhook secret in Settings → Payments. Give staging a store of its own: BTCPay has no test money unless your server runs on testnet. `BtcPayError` messages carry BTCPay's code and message only.
- **Flow:** `GET /payments/btcpay/{request}/start` (signed in, own account) creates an EUR invoice for what is due (`metadata.paymentRequestId`) or reuses the open one, then redirects to BTCPay's checkout; `GET /payments/btcpay/{request}/return` reads the invoice.
- **Recording money: only `BtcPayCheckout::sync($invoiceId)`,** which reads invoice + payment methods from the API (never the webhook payload). A settled invoice counts at its euro amount; otherwise confirmed payments × rate, rounded down (brick/math). The increment since the last look is recorded with reference `invoiceId:paidCents`, so underpaid, topped-up, late and overpaid invoices all go through `PaymentSettlement` once.
- **Webhook:** `POST /payments/webhooks/btcpay`, `BTCPay-Sig` = `sha256=` HMAC of the raw body; other store IDs ignored; deduped by delivery ID in `gateway_events`; invalid invoices alert staff.
- **Refunds:** `BtcPayRefunds` creates a pull payment (`refundVariant` Custom, EUR) and records a **pending** refund; the customer claims it from the emailed link and staff approve the payout in BTCPay. Shared refund bookkeeping for PayPal and BTCPay is `App\Payments\OriginalMethodRefunds` (guard, record, status, credit note, top-up take-back); the admin action is `RefundToPaymentMethod`.
- **Tests:** `tests/Feature/Payments/BtcPayTest.php` fakes the Greenfield API (`fakeBtcPay()`).

### Invoices and VAT

*Where:* P35, `app/Billing/Invoices`, `app/Billing/Vat`

- **An invoice exists only for a paid order.** `InvoiceIssuer` (the `IssuesInvoices` binding) writes one per order under a row lock, with gap-free numbers from `number_sequences` (`NN-2026-000001`, credit notes `CN-…`). It stores the seller's and buyer's details, the VAT decision and its evidence, and the customer's language, and **nothing is ever edited afterwards**: a correction is a credit note. Missing seller details in Settings → Billing mean no invoice, a staff alert and an `invoice.not_issued` audit entry — the payment and the registration still go ahead.
- **VAT** is decided once per order by `VatEngine`: off → no VAT and VIES is never called; the seller's own country (`SHOP_COUNTRY`, P75) → its rate; EU business with a VIES-confirmed ID → reverse charge; other EU → the customer's rate through OSS; outside the EU → out of scope. A seller outside the EU is refused. **VIES unreachable never zero-rates**, it falls back to OSS. Rates come from `vat_rates` (Admin → Billing → VAT rates), each row with a validity period; **check them before switching VAT on**, and add a new row rather than editing an old one.
- **Documents:** `InvoicePdf` renders `billing.invoice` with dompdf in the invoice's language, using P46's logo and `resources/brand/fonts` (nothing is fetched while rendering). `EInvoice` builds Finvoice 3.0 and Peppol BIS Billing 3.0 from the same stored data.
- **E-invoices are off by default** (Settings → Billing: switch, our address, operator, Peppol ID). **While the switch is off nothing about them is shown** anywhere. They are generated for staff to download; delivery through an operator or access point isn't built.
- **OSS:** Admin → Billing → OSS report and `billing:oss-export --year --quarter [--path]` give a quarter's figures per country and rate, credit notes subtracted in the quarter they were issued. Nothing is filed automatically.
- **Customers:** `/account/invoices` (PDF; another account's number is a 404) and `/account/billing` (VAT ID, and the e-invoice address while the switch is on). Checkout asks organisations for the same and saves the VAT ID before placing the order, because it decides that order's VAT.

### Refunds, bank import, reconciliation

*Where:* P36, `app/Billing/ManualRefunds.php`, `app/Payments/Bank`, `app/Payments/Reconciliation.php`

- **Domains are not refundable**: a registered name is already paid for at the registry. There is **no customer-facing refund path anywhere**; every refund is a staff decision, for a failed registration, an overpayment, unused credit or goodwill. The terms say so (P50). The one exception is the law's: a consumer who withdraws before the order is carried out.
- **Manual refunds** (`ManualRefunds`): to **account credit** (immediate, no credit note — the money stays here), **by bank transfer** (waits `pending` until staff confirm the transfer in Admin → Billing → Refunds, then completes, writes its credit note and emails), and **paying out credit** on request from Admin → Billing → Accounts (the balance leaves the ledger at once; cancelling puts it back). What is left of a payment counts **every** refund against it, whatever its method. Payments from credit, and those that added credit, leave only as paid-out credit (`canGoToBank()`, `canGoToCredit()`): there the balance goes down and a bonus (P71) stays behind.
- **Bank import** (Admin → Billing → Bank statements): camt.053, read by element local name so any version works. Matching is on the RF reference, its Finnish national form, or a reference in the message; matches go through `PaymentSettlement`, so part payments and overpayments behave as always. The same file (SHA-256) and the same bank line (archive ID = gateway reference) can't be booked twice. Unplaced lines wait under **Bank lines**. Also `bank:import <file>`.
- **Reconciliation** (`payments:reconcile`, daily 05:15, Admin → Billing → Reconciliation): a day of PayPal and BTCPay against `payments`; reports what is on one side only or differs in amount, adds up the parts of one BTCPay invoice first, and records a gateway it couldn't ask as **failed**, never balanced. Staff are told; **nothing is corrected automatically**. PayPal needs the **Transaction Search** permission on its app.

### Promo codes and invitations

*Where:* P71, `app/Promotions`, `app/Invitations`, `App\Billing\BonusCredit`, Admin → Catalogue → Promo codes, Admin → Billing → Invitations

- **Amounts:** `amount_cents` and `total_cents` are what the customer pays, as before. `discount_cents` beside them says what was taken off, and `order_item_discounts` by which code.
- **Worked out in one place,** `Discounts::apply()`, from `PricedLine`s at the regular price; `Quote::less()` carries the discount and `listCents()` the regular price. A domain gets the best its codes allow: all that combine together, or a single other one. Limits count domains, and an item that failed, was cancelled or refunded gives its use back (`PromoCode::uses()`).
- **An order claims its codes first:** `Discounts::claim()` locks them and has to be the first thing in the order's transaction, before anything is read; then `record()`. The total the customer has seen goes along (`$shownCents`), and another one orders nothing.
- **Codes for every year stay with the domain** (`domain_promo_codes`, `Discounts::keep()`): each renewal has them, automatic ones and the year in a restore too, whatever became of the code. So what a used code gives can't change (`PromoCode::PROMISED`). A name that left and comes back starts without.
- **A renewal's price** comes from `DomainRenewals::options()`, `Discounts::yearly()` or `renewalOf()`, never from `PriceQuoter` alone: the domain may keep a discount.
- **Where codes are typed:** `TakesPromoCodes` (cart, checkout), `ReadsPromoCodes` (`?code=` on the pages for renewals, which show the price before anybody can order with it), `promo_codes` in the API. Ten tries a minute from one address.
- **Below cost** is allowed and told (`PromoLosses`): when a code is saved, on the margins page, by `pricing:check-margins`. The monitoring only warns of it: somebody wanted it, and a failure that lasts a whole campaign would hide a real one.
- **Invitations are off until a shop switches them on** (Settings → Billing); the pages, the menu, the terms and the line for guests follow `Invitations::offered()`. `/r/{code}` puts the code into the session (no cookie of its own), and `CreateNewUser` writes down what was promised that day. `invitations:reward` (daily 06:45) pays both sides once an order was carried out, has stayed paid for `hold_days` (30) and is still worth the least amount.
- **Nobody is paid for inviting themselves** (`SamePerson`): the same member, email address, phone or business refuses it; the same internet address, or more than `most_a_year`, waits for staff. **Neither side may learn who the other is:** no names on pages, in emails or in the texts of ledger entries.
- **Bonus credit** (`LedgerEntryType::Bonus`) pays for orders and is used first, but is never paid out. **Whatever turns credit into money asks `BonusCredit::payable()`,** not the balance.
- **Tests:** `tests/Feature/{Promotions,Invitations}`.

### Income watch and tax export

*Where:* P54, `app/Billing/Income`, Admin → Billing → Income

- **What the sums mean** (`IncomeReport`, one place for all of them):
  - **Sales** are the domains in paid orders, on the day the order was paid. **Account credit top-ups are not sales**: they are prepayments and become sales when the credit is spent. Promo codes are off the sales already; what they took off and the bonus credit given (P71) are reported beside the sums.
  - **Refunds** are completed refunds of those orders (to credit, to the payment method or by bank), on the day they completed. Credit paid out on request and refunded top-ups are not refunds of sales. Pending refunds and chargebacks are reported beside the sums, never subtracted.
  - **Wholesale cost** is `order_items.cost_cents` of what was delivered, in the month the order was paid. Days are UTC, like the invoices; amounts are as charged (VAT-free while VAT is off).
- **Threshold watch** (`IncomeWatch`, `billing:income-watch` hourly): this year's sales less refunds against Settings → Billing → VAT registration threshold (default €20 000). Staff get a database notification and a `billing.vat_threshold` audit entry once per level and year, at 75 %, 90 % and 100 % (`income_threshold_alerts`), with the advice to ask an accountant. Nothing is sent while VAT is charged. The dashboard widget `IncomeWatchOverview` shows this year and last.
- **Yearly export:** Admin → Billing → Income (CSV, and a PDF for the accountant) and `billing:income-export [--year] [--format=csv|pdf] [--path]` (default last year; a PDF needs `--path`). Besides the months: money received per payment method, account credit held at the start and end, and what is not in the sums yet. **Gateway fees are not recorded anywhere** in the app. Sums only, never tax advice.

## What customers have

### Auth

*Where:* P11

- **Customers use Laravel Fortify:** required email verification, optional TOTP 2FA, `/account`.
- **Staff (`users.is_staff`) sign in only at `/admin`:** Filament, with required app 2FA. Fortify rejects staff credentials. `/horizon` is open only to owners (P55) whose 2FA is set up.
- **Accounts:** users belong to `accounts` via `account_user.role` (owner/billing/technical).
- **Audit log:** security events go to append-only `audit_logs` through `App\Support\Audit::record()`. Never put secrets or tokens in its context.
- **Creating staff:** `northname owner you@example.com`, or `artisan northname:staff-invite <email>` as `nn-<env>`. It prints a one-time password link, which is only for the person it is made for.

### Client area

*Where:* P40, `app/ClientArea`, `app/Http/Controllers/Account*Controller`, `resources/views/account`, `layouts/{account,auth}.blade.php`

- **The account being worked in:** always `CurrentAccount::for($user)`, never `$user->accounts()->first()`. It is the account chosen in the session (the switch shows for people in several), else one they own, else any. Cart, checkout, credit, billing details and every page use it. Opening a domain or order of another of the customer's accounts switches to it. A customer left in no account gets a new personal one.
- **Roles** (`AccountRole`): owners do everything; **technical** members change nameservers, DNSSEC, the lock and transfer codes (`managesDomains()`); **billing** members renew, switch automatic renewal, add credit, edit billing details and check out (`managesMoney()`); only owners change the team (`managesTeam()`). Everyone in the account sees everything.
- **Domain changes only through `DomainActions`**, which checks role, that the domain is active and that the same kind of change isn't already on its way, audits (`domain.*_requested`), and queues a `RegistryOperation`. Nameservers are checked first by `NameserverInput` (at least 2, per-registry maximum in `northname.client_area.max_nameservers`, glue only for hosts inside the domain and only public addresses). Dynadot keeps one DS record; `.ax` has no DNSSEC; **.fi has no lock**: its transfer key is asked for, and "cancel" is `set_lock` locked.
- **Transfer codes:** asked from the registry (`auth_code` op, stored encrypted on the domain), then shown on a page of its own only after the password (and the authenticator code when 2FA is on), `Cache-Control: no-store`, never in the session or a redirect; every showing is audited (`domain.auth_code_shown`). Locking again hides the old code. A frozen account gets none.
- **Renew now** (`DomainRenewals`): an order with one renew item for a period that has a renewal cost (never past ten years ahead), paid like any order; from credit it renews at once. One unpaid renewal per domain. Not fraud-screened. `OrderPlaced`/`PaymentReceived` say "renew", not "registration".
- **Automatic renewal** (`domains.auto_renew`, audited) is carried out by P42 (see "Renewals and expiry").
- **Team** (`TeamMembers`): only people who already have a verified Northname account can be added (they get `AddedToAccount`); an account always keeps an owner; anyone may leave.
- **Staff have no client area.** The admin panel and the storefront share one sign-in, so a staff member signed in at `/admin` who opens a client-area page or checkout gets `account.staff` from `EnsureCustomer` (403, with links to `/admin` and to sign out), and the storefront header shows "Admin" instead of "Your account". To see the client area as a customer, use a customer account in a private window.

### Renewals and expiry

*Where:* P42, `app/Renewals`, `App\ClientArea\{DomainRestores,RenewalOrders}`, `DomainExpiryNotice`

- **One hourly run** (`domains:renewals`, `Renewals`), in this order:
  1. `ExpiryWatch` moves domains along their calendar;
  2. `AutoRenewals` pays what is due from credit;
  3. `RenewalNotices` sends the emails.
- **The calendar** (`ExpiryDates`) comes from the ending's `grace_period_days` and `redemption_period_days`: active → expired on the expiry date → redemption after grace (if the ending has one) → deleted. Only ever forward; a renewal or restore that succeeds brings the domain back (`OperationCompletion`).
  - **.fi and .ax:** 30 days of grace and no redemption, by law (Act 917/2014 §§ 163, 169).
  - **Unknown periods:** the domain stays "expired" and staff are told once. **Never guess a deletion.**
  - **Paid renewal on its way:** never marked deleted.
  - **Renewed at the registry some other way:** P43's reconciliation finds it (an expiry and a status difference, accepted together).
- **Automatic renewal** is tried `northname.renewals.lead_days` before expiry (14 days; 21 for .ax). It places a renewal order with **no user**, paid from credit.
  - **Credit short:** one `credit_short` notice with a link per payment method (`?pay=<gateway>` preselects it on the domain page) and to add credit. It retries hourly until the grace period ends.
  - **Once per expiry date** (the `auto_renewed` notice is the claim): a registry refusal is refunded and not retried.
  - **Never restores automatically.**
  - **Orders with no user:** the refund email and the invoice language go to the account's first owner (`Account::firstOwner()`).
- **Notices** are recorded in `domain_notices`, one per kind and expiry date:
  - before expiry `before_60/30/7/1`, only the latest one due;
  - after it `expired`, `redemption`, `last_chance` (the last week) and `deleted`;
  - `credit_short` and `auto_renewed`;
  - staff notices.

  They go to the account's **owners and billing members**, plus the **holder's email** when no member has it (the law, § 170); the holder's copy has no payment links. Prices always say "at today's price". **Nothing is sent while a renewal or restore is on its way.**
- **Restore** (`DomainRestores`): for a domain in redemption, the price is the restore fee plus a year's renewal, at today's price. It is paid like a renewal (`RenewalOrders`) and runs as a `restore` operation that carries the old expiry.
  - **Dynadot and OVH:** `needsHuman`, because their APIs aren't confirmed. Staff restore by hand, then "Retry now" finishes it.
  - **.fi:** refused, since it has no redemption.
  - **.ax:** a manual task.
  - **Fake:** `FakeBackend::inRedemption()`.

### Portfolio tools

*Where:* P66, `app/Portfolio`, `app/Orders`, `AccountBulkController`, `AccountMoveController`, `AccountHolderChangeController`, `App\Livewire\ClientArea\{TransferIn,BulkProgress,OrderItems,TakeDomains,NewHolder}`, Admin → Registry → Moves between accounts / Holder changes

- **Transfers in** (`/account/transfer-in`, `TransferList` → `CartManager::addTransfer()`): one domain a line with its code. A cart holds registrations and transfers, and checkout asks for the terms of both.
  - **The code** is encrypted on the cart and order item (`transfer_code`), then on the domain (`auth_code`), and forgotten once the domain is here or has been refused. **It never reaches a page, a log or an operation.**
  - **.fi and .ax charge nothing and add no time** (`years` null, cost 0); other endings come with a year. An order of €0 has no payment and no invoice (`PaymentSettlement::nothingToPay()`).
  - `registry:poll-transfers` finishes the order. An arrived domain is read from the registry (`OperationCompletion::settleIn()`); for .fi our holder record then takes the place of the other registrar's.
- **A name has one record.** One that left another account makes way when somebody orders it (`FormerDomain`), unless its zone is still on our DNS.
- **`OrderFinished`** is the email at an order's end. `DomainReady` is only for work whose order isn't over, or that nobody ordered (`OrderItemProgress::isToldWithOrder()`).
- **Bulk runs** (`BulkRuns`, `bulk_runs`): the domains ticked in the list become a draft at `/account/bulk/{uuid}`; the page asks what is missing, `WorkThroughBulkRun` goes through them with the same `DomainActions` as one domain's page. **What can't be done to one is written beside it and stops none of the others.** Renewing several is one order (`DomainRenewals::startMany()`), giving several away is one move. New nameservers send one alert for all. `portfolio:close` (hourly) starts a run again whose job died.
- **Moves between accounts** (`DomainMoves`, `Handover`): an owner offers domains to an email address, whoever signs in with it takes them into an account they own. **All or none.** The zone, web forwarding, forwarded email if the giver says so, and automatic renewal go along; codes and the lock's open state don't, nor who changed the DNS before. The holder is copied (`contacts.came_with_domain`: never offered for new orders, anonymised when no domain needs it). Offers run out after 14 days. A holder who is in neither account is told (`HolderOfMovedDomains`).
- **A new holder** (`HolderChanges`, `holder_changes`, operation `change_holder`): **the domain keeps its holder here until the registry has made the change.** `RegistryBackend::changeHolder()` answers done or key sent.
  - **.fi:** Traficom emails a key to the present holder (`pwregistranttransfer`), good for a month. They enter it through their own signed link (`/holder-key/{uuid}`), or an owner does. `holder_key` is encrypted and goes once the registry has answered.
  - **.ax and OVH:** by hand; staff report an .ax task, or press "Done by hand" on the operation (`OperationControl::finishByHand()`).
  - **Correcting the same holder** stays with `HolderDetails`. `HolderUse` counts open changes, so retention leaves the next holder alone.
- **The change delay** holds a new holder, a move, and nameservers or unlocking for many as one change (`DelayedChangeKind::{Holder,MoveDomains,Bulk}`); those records wait as `held` until `release()` or `drop()`.
- **Forms:** who holds a domain is `App\Livewire\Concerns\ChoosesHolder` with `livewire/partials/holder` (checkout, moves, new holder); a DNS template's fields are `account/partials/template-fields`. A table with the class `rows` (and the roles) stacks on a phone, as every list in the client area does.
- **Limits:** `northname.portfolio` (200 domains at once, 100 transfers, 14 days for an offer, 30 for a key).
- **Tests:** `tests/Feature/Portfolio`; `FakeBackend::needsHolderKey()` and `transferable()`.

### DNS hosting

*Where:* P41, `app/Dns`, `AccountDnsController`, `resources/views/account/dns*.blade.php`, `infra/scripts/21-dns-hosting.sh`

- **Records live in the app's database** (`dns_records`, content exactly as published), except those that lead a name to the service box (P61), which `ZonePublisher` adds. A queued `PublishDnsZone` makes the provider match the whole zone after every change, and `dns:publish` (every five minutes) catches up anything behind. **Never call the provider while a page loads, and never change a zone except through `DnsZones` / `DnsHosting`**, so the version counter and the publish job follow.
- **Providers** (`DnsProvider`, `DnsProviders::extend()`, stored per zone in `dns_zones.provider`):
  - **PowerDNS**, through its API on 127.0.0.1:8081. `PDNS_API_KEY` is a bootstrap value in both shared `.env` files, written by `21-dns-hosting.sh`; never print it.
  - **Bunny DNS**, a stub that refuses to publish.
  - **The fake** in tests: `fakeDns()`.
- **Every zone the app makes carries** catalog membership, SOA-EDIT INCEPTION-EPOCH / SOA-EDIT-API EPOCH, TSIG for AXFR and NOTIFY, hostmaster under the shop's domain, and **its environment's owner mark** (`northname-staging` / `northname-production`: the two share one PowerDNS). A zone with another mark or none (the shop's own domain, anything made by hand) is never changed or deleted, and `northname.dns.reserved_zones` are refused outright. **Create zones only through the API**, never `pdnsutil` (zone cache).
- **Customers:** set up a zone, which gets NS plus the "no email" defaults (null MX, SPF -all, DMARC reject), then "Use Northname DNS". That is a nameserver change through `DomainActions`, so the change delay applies. Records are checked by `RecordInput` (syntax, per type) and `RecordRules` (CNAME alone, delegation, null MX, one SPF, duplicates, 500 at most); records of one name and type share a TTL. A domain that lands on ns1/ns2 without a zone gets one automatically (`DnsZones::adopt`, from `OperationCompletion`).
- **DNSSEC** (`DnssecProgress`, `dns:dnssec` every five minutes): sign with one ECDSA CSK, then wait until **ns1 and ns2 serve the key** (`NameserverProbe`, `dig` straight at them) **and** `publish_after_minutes` (60) have passed, then send the DS record as an `add_ds` operation. The DS carries its DNSKEY, which OVH needs. Off: `remove_ds` first, unsign `unsign_after_hours` (48) later. **While a zone's DS is at the registry or on its way, its nameservers can't leave Northname DNS, and typed DS records are refused for it** (`DomainActions`). `DnskeyData` computes key tags and DS digests (checked against RFC 6605's example).
- **Staff** are told (admin notifications) when a zone can't be published, when a DS isn't published or removed, and when a key isn't served within six hours. Customers only ever see "Publishing".

### DNS templates and Domain Connect

*Where:* P63, `app/Dns/Templates`, `app/Dns/DomainConnect`, `resources/dns-templates`, `AccountDnsTemplateController`, `AccountDomainConnectController`, `DomainConnectController`

- **Built-in templates:** one JSON file per service in `resources/dns-templates`, in Domain Connect's format plus a `northname` block (category, docs link, `checked` date, variables with a `kind`). **Customer-facing text is in PHP** (`TemplateTexts`, translated), never in the files. Adding one: write the file (named after its `serviceId`), and the tests check both schemas, the declared variables, and apply/undo on an empty and a conflicting zone.
- **Applying:** only through `TemplatePlanner` (plan) and `TemplateApplier` (apply under the zone lock, refused if the zone changed after the preview; undo). The rules are Domain Connect's (conflicts per type, TXT modes, SPFM merges into the one SPF record, `-all` → `~all`, TTLs rounded), and the zone left behind must pass `RecordRules`. Each application keeps what it added and removed (`dns_template_applications`).
- **Domain Connect (sync flow):** every zone publishes `_domainconnect` → the API host (`northname.dns.domain_connect`; off in phpunit.xml unless a test turns it on, so exact zone assertions stay put). Public API `/domainconnect/v2/…` (no session, CORS, past staging basic auth in nginx); consent page `/account/domain-connect/v2/…/apply`, which checks approval, signature (`SignatureVerifier`, key from the service's DNS), the return address and the customer's role before showing anything. **`SignInKeepingLink` must stay ahead of `auth`** (`bootstrap/app.php` priority list): the signature covers the parameters in the service's order.
- **Domain Connect templates are imported by staff** (Admin → DNS → Domain Connect templates), only pinned to a commit of Domain-Connect/Templates or pasted, then approved. **That repository has no licence: never copy its templates into this repo**; tests use templates written here.

### Domain health check and DNS history

*Where:* P64, `app/Health`, `App\Dns\DnsHistory`, `AccountDnsHistoryController`, `App\Livewire\ClientArea\DomainHealthPanel`

- **The checks** (`App\Health\Checks`, run in order by `DomainHealth`): delegation, nameservers, DNSSEC, website, certificate, email records, expiry. Each returns `Finding`s: a code such as `mail.spf_missing`, a `HealthSeverity`, and facts.
  - **Wording:** a finding is never stored as words. `HealthTexts` gives the title, the explanation and the "fix it" link in the reader's language. **A new code needs its text there** (and fi/sv); the scenario test fails on a code shown as itself.
  - **Real DNS and TLS:** `DigLookup` (dig for questions, delv for DNSSEC from the root) and `StreamTlsProbe`, which never connects to private or reserved addresses. Tests bind `FakeDnsLookup` and `FakeTlsProbe`; `healthyDomain()` in `tests/Feature/Health` builds a healthy world to break one thing at a time.
- **Never the alarming guess:** if our resolver or the registry's servers don't answer, the finding is `unknown`, not a fault. A run stays inside 45 s (`northname.health.budget_seconds`, the default queue's 60 s limit); what it doesn't reach is "not checked".
- **Runs:** nightly `domains:check-health` (02:40, spread over three hours), "Check now" on the domain page (once per two minutes per domain), and `domains:check-health <domain>` to check one now and print the findings. Only the latest result per domain is kept (`domain_health_checks`).
- **History:** every change to a zone goes through `DnsHistory::record()` with what it removed and added: zone set-up, record add/change/remove (including TTLs forced on siblings), templates, web forwarding (P61), undos. **New code that changes records must record a change too**, or undo and the history miss it. `DnsHistory::undo()` works on any change and is itself a change; P63's template undo goes through it. Kept 12 months (the `zone_history` retention rule, P57; `dns:prune-history` runs it on its own).

### Watched names

*Where:* P65, `app/NameWatch`, `AccountNameWatchController` at `/account/watched-names`, `App\Livewire\ClientArea\WatchedNames`, Admin → Registry → Watched names

- **What customers have:** "Watch" on a taken search result (guests sign in and come back to it) or the page itself. One `name_watches` row per account and name, 25 an account (Settings → Registries), for a year unless they go on with it (`names:remind`, daily 08:00, asks 14 days before).
- **Emails** (`WatchedNameNews`) go to whoever asked (`NameWatch::reader()`), once of each kind, which `name_watch_notices` makes sure of: expired, in redemption, being deleted, **free** with a link that searches for the name at once (`/{locale}?q=name`), and "kept after all" if one of the first three went out. Free ends the watch. The first look writes to nobody unless the name is free.
- **How a name is looked at** (`NameLookup`): first the public record (RDAP, servers from IANA's list; whois for .ax), then our own connection (`check()`), only when the record no longer has the name, its time has come, or there is no record to ask. **"Free" is never a guess:** our connection has to say it, and the record agree or the next look repeat it (`Sighting::$sure`). What can't be learned changes nothing (`vague`, `NothingLearned`).
- **An expired .com looks like any other** in Verisign's record, because registries renew every name by themselves. Only the registrar's own RDAP says that it ran out (`lapsed()`), and some registrars copy the registry's date.
- **.fi names become free a month after they expire, to the minute,** and we look at that minute.
- **Not every RDAP server may be asked:** `northname.name_watch.rdap_left_out` are those whose terms forbid keeping or using even one answer (CentralNic with 60 endings, Nominet, GMO, .ovh and others, read 2026-12-23). For those customers see "free or not", without dates. Only status and dates are read, **never who has the name**.
- **Budgets** (`QuestionBudget`, `northname.name_watch.budgets`): no source is asked without `take()`, which waits for its turn. A server that turns a question down is left alone for as long as it says, or an hour.
- **When** (`WatchSchedule`): every night at a minute of its own between 22 and 04 UTC, every hour while a name is being deleted. `names:look` runs every minute and starts `LookAtWatchedNames` when something is due; `names:look <name>` looks at any name now and prints what it sees.
- **While a connection is in its sandbox** (staging: Traficom and Dynadot) the public record isn't asked, because it speaks of another world.
- **Nothing about watches goes into the audit log:** what somebody would like to have is nobody's business. One the customer stops is deleted at once, an ended one after 30 days (`ended_watches`).
- **Tests:** `tests/Feature/NameWatch`, on `watchedWorld()`: `FakeRdap` and a clock that jumps where the code would wait, so a whole year or a night of hundreds of names runs in a second.

### WHOIS privacy

*Where:* P67, `app/Whois`, `App\Registry\HidesHolders`, `DomainActions::setPrivacy()`, `/domain-rules#privacy`

- **Three columns:** `tlds.supports_privacy` (whether the ending allows it, from Dynadot's `tld_price` every night; null = nothing to switch, or not known), `orders.whois_privacy` (what was chosen at checkout) and `domains.whois_privacy` (**what the registrar has confirmed**: true hidden, false public, null not known). Never write the last one from a wish.
- **A new domain at Dynadot is read back** (`DynadotBackend::register()` ends with `info()`), so its lock, nameservers and privacy are recorded as they are.
- **At Dynadot** it is `set_privacy` with two settings: `option` (`full` / `off`; `partial` leaves the name public, so it counts as public) and `whois_privacy_option`, the holder's consent to being shown (`no` = consent). It is free, a new domain starts with it on, and `domain_info` and `list_domain` say how it stands.
- **When it is set:** by `WhoisPrivacy::settle()` as soon as a domain is registered or has arrived: as ordered, else hidden for a person and public for an organisation. Later by the customer (operation `set_privacy`), or by staff, who can only hide (`hideHolder`).
- **Nobody becomes public by accident.** Showing a holder takes an owner and their "The holder agrees" (`holder_agrees` in the audit log); a person who isn't in the account is told (`HolderMadePublic`). A person who gets a domain whose holder was public is hidden **before** the registrar hears their name (`WhoisPrivacy::hidesFirst()`, in `OperationExecutor`). **A new way to change a holder or to register must keep to this.**
- **.fi, .ax and OVH** have rules of their own: `PrivacyTexts` says what their registries publish. Change it when they do.
- **Mail to hidden holders** goes to the email address of the Dynadot account; `holder-requests.md` § 7 says how it is passed on. ICANN's specification for such services is met on `/domain-rules#privacy` (`obligations.md`, B24): keep the points there.
- **Tests:** `tests/Feature/Whois`; `FakeBackend::hides()` changes it behind our back, `isHidden()` asks.

### Customer API and webhooks

*Where:* P74, `app/Api`, `app/Http/{Controllers,Middleware}/Api`, `routes/api.php`, `/account/api`, `/{locale}/developers`

- **`App\Api\Spec\Endpoints` is the one list of calls:** address, scopes, fields (`Shape`), answers (`Shapes`), reasons to refuse. The routes, the check of what comes in, `/api/v1/openapi.json` and the documentation are all made from it. **A new call** is an entry there, a controller, and a line in `apiTour()` (`ApiContractTest`). `callApi()` holds every answer in every test to its description.
- **Controllers only call the client area's services.** What those refuse gets a code for programs: `ClientAreaProblem`, `SecurityProblem`, `CheckoutProblem` and `TemplateProblem` take an `ApiErrorCode` as the reason (`refused` without one). **Codes, fields and scopes are a promise:** add, never rename or take away.
- **Tokens** (`ApiTokens`; Sanctum, table `api_tokens`, only the hash is kept): one member, one account, scopes (`ApiScope`, no more than the role allows), a last day and addresses if wanted. They end with the membership and with a closed account; staff can revoke one on the account's admin page (`StopApiAccess`). `TokenUse` tells the owners of a new address. The audit log names the token (`api_token`).
- **Every call passes** `StartApiCall` (request ID, English), `AuthenticateApiToken`, `LimitApiCalls` (`northname.api`; one order of an account at a time), `CheckApiCall`, `KeepApiAnswer` (`Idempotency-Key`, a day; a call that broke off is never run again).
- **Orders** (`ApiOrders`) go through `Checkout` and `DomainRenewals`, from credit only. The call names the price it expects and what it accepts (`total_cents`, `accept`), or nothing is bought.
- **Left out on purpose:** giving domains away and new holders (they ask for the password), restores.
- **Webhooks** (`App\Api\Webhooks`): `WebhookEvents` hears of things where they happen, `Deliveries` signs (Standard Webhooks) and sends (queue `webhooks`, its own Horizon supervisor), nine tries in a day; three days without success switch one off. **Never connect to an address a customer gave any other way than through `WebhookAddress` and `WebhookTransport`:** they let only public addresses through and connect to exactly the one that was checked. A new event needs a case in `WebhookEventType` and its shape in `Shapes::events()`.
- **nginx** lets `/api/` past staging's password (04), because a token travels in the header the password would need.
- **Limits on buttons:** `throttle:10,1` counts each route by itself (`ThrottleEachRoute`; Laravel's own counts all of a person's together). Wrong passwords are counted together for every page that asks for one (`IdentityCheck`, 5 a minute), so guesses can't be spread over pages.
- **Tests:** `tests/Feature/Api`, on `apiWorld()`; `FakeWebhookTransport`, and a real HTTPS server for the sender (`tests/Support/web-server.php`).

### Support

*Where:* P58, `app/Helpdesk`, `AccountSupportController`, `SupportController`, Admin → Support

- **Where requests come from:**
  - the client area, `/account/support`: the request carries the account, and a domain or an order if the customer picks one ("Ask us about this domain/order" pre-fill them);
  - the public form `/{locale}/support`, for anyone not signed in: no captcha, as for the abuse form, and at most `requests_per_email_per_day` from one email address, so nobody floods someone's mailbox through us;
  - new email to the support address or any other of the shop's (P62).
- **Who sees them:** everyone in the request's account, nobody else (404). **A request without an account stays apart from every account**, whatever address it gives; its emails carry a signed link instead (`SupportLinks`, `guest_link_days`), and they never repeat what was written.
- **`SupportDesk` runs every step:** acknowledgement (`SupportRequestReceived`), answers (`SupportRequestAnswered`, to everyone in the account who wrote in it), staff notes (never shown or emailed), taking and giving (only to staff with `SupportCustomers`), closing (staff, the customer's "Solved", or by itself `close_after_days` after an answer) and reopening (writing again). Staff steps are audited under `support_ticket`. `support:remind` (hourly) reminds staff past `response_hours` (24), again every six hours, and does the quiet close.
- **Numbers and subjects:** `SR-000042` (`SupportTicket::reference()`); every email of a request has the same subject.
- **Replies by email** (`App\Helpdesk\Inbound`): `SupportMailbox::receive($raw)` (also `support:receive-mail`) finds the request by the token in `support+token@…`, or by the number in the subject when it comes from the customer's own address.
  - **Settings → Email → Support address** is set once the service box takes the shop's mail (P62). While it is empty, answers carry the general reply-to address and say to answer through the link, and staff put emailed answers in with "Add the customer's message".
  - From anyone else, a reply is kept as a staff note. Machines (auto-replies, bounces, lists), our own addresses and repeats (same Message-ID) are ignored. Anything else opens a new request.
  - `ReplyText` cuts at our reply line (`##- … -##`, `SupportEmails::MARKER`: **every translation keeps the hashes and dashes**) and at quoted history. Attachments are counted, never kept.
- **Canned replies** (Admin → Support → Canned replies, `CannedReplyPolicy`): English, Finnish and Swedish; picking one fills the answer in the request's language, with `{name}`, `{reference}` and `{domain}` filled in.
- **Retention:** the `support_requests` rule deletes a request 3 years after it closed; form addresses are shortened after 12 months; an anonymised account's open requests close. The data export has them, without notes.

### Service box

*Where:* P60, `infra/scripts/{15-service-box,16-service-box-link}.sh`, `app/ServiceBox`, `web/service-box/agent.php`, Admin → System → Service box

- **Optional.** `BOX_V4` empty in `hosts.conf` means there is none (`northname.service_box.in_use` is false): no page, no check, no DNS names, and nothing that needs a box may be offered. Add one with `northname add box`.
- **The app decides, the box carries out.** `BoxConfiguration::bundle()` makes finished files for the box's nginx and Postfix, a list of names that need a certificate, and a version. The agent calls `POST /internal/box/v1/sync` every half minute, says how the box is, and gets the files only when the version differs. It writes them beside the old ones, runs `nginx -t` and `postfix check`, and goes back when either refuses; the error shows in the admin and the monitoring. **New features add to `BoxConfiguration`, never to files on the box.**
- **Whatever goes into those files must pass `BoxConfiguration::hostName()` or `emailAddress()` first:** they are configuration, so anything else could be an instruction.
- **Link:** its own WireGuard interface `wg-nn-box` (server 10.77.1.1, UDP 51821; box 10.77.1.2), so box and node never meet. The API listens on port 8090 for the box only, signed like node's (`VerifyNodeRequest:service_box`, `BOX_API_SECRET`), and answers for the environment that owns the server (`ServerRole`).
- **Certificates:** `dehydrated` as the user `nn-acme`, ACME HTTP-01, for every name that leads to the box and to nothing else; otherwise the name waits. At most three a round and 250 in three hours (Let's Encrypt allows 300), longer waits after each refusal, renewal 30 days before the end. A new name is looked at every round for a quarter of an hour, then every five minutes. `ACME_CA` in `hosts.conf` names another authority.
- **A resolver of its own:** `unbound` on 127.0.0.1, which asks the domains' nameservers and forgets within a minute. **Never ask the provider's resolver where a name leads:** it may remember for an hour that the name didn't exist, and the certificate waits that long. The agent falls back to it only when unbound can't tell. Rspamd asks unbound too.
- **One round at a time:** `sync` and `retry` take turns (`/var/lib/northname-box/lock`), and the agent reads its notes only once it has its turn. A real certificate takes some ten seconds, so rounds do meet.
- **nginx:** `kinds.map` says what each name shows: `own` (the box's page on `fwd.`, `park.` and `mx1.`), `f301`/`f302` (sent to `targets.map`) or one of the pages of P61. One HTTPS server for all names opens the certificate of the one asked for (`tls/names/`, copies nginx's workers may read). Unknown names get no answer, names without a certificate no TLS handshake. **Nothing about visitors is logged**, errors included (the privacy policy says so), and no HSTS on customers' domains.
- **What it reports:** its own names always, customers' only when something is wrong (500 at most), and how many names have a certificate. A customer's name that leads elsewhere is no fault of the box (`ServiceBoxHealth`).
- **Mail:** see "Email forwarding and the shop's own mail" (P62). Port 587 is closed: nobody hands in mail here. The journal keeps 30 days.
- **On the box:** `northname-box status`, `northname-box retry` (at once, without the waits), `northname-box test-mail <address>`; `journalctl -u northname-box`, and `-u northname-watch` for what it sees of the shop. **After changing `agent.php` or `outside/watch.sh`** run `./northname run 15-service-box.sh box`: a push of the app doesn't update the box (`northname update` does). A line `#@include <file>` in a script stands for that file of the project (`lib.sh`).
- **Tests:** `tests/Feature/ServiceBox` runs the real agent against the real API (`Tests\Support\FakeBoxMachine` plays nginx, Postfix, DNS and the certificate authority). The scripts are rehearsed with `northname-rehearsal up … box outside`; `outside` is a test certificate authority and a mail server that keeps what it gets.

### Web forwarding and parked pages

*Where:* P61, `app/Forwarding`, `AccountWebController` at `/account/domains/{domain}/web`, `ForSaleController`, Admin → DNS → Web forwarding

All of it only where there is a service box (`WebForwards::offered()`).

- **Forwarding:** one `web_forwards` row per name, made only by `WebForwards::set()` / `remove()`: the address, 301 or 302, with or without what comes after the name, 25 names a domain (`northname.forwarding`). `ForwardTarget` checks and escapes the address, because it becomes nginx's configuration. A name can't lead to itself or round in a circle.
- **The records are worked out, never stored:** `BoxRecords::sets()` adds the A and AAAA records of forwarded and parked names each time a zone is published. `dns_zones.box_addresses` keeps where the box was then, so `dns:publish` publishes every zone again when it moves, appears or goes. A forwarded name takes no A, AAAA, CNAME or NS record of its own (`RecordRules`); those it had go into the history, and the forwards themselves too (`dns_zone_changes.forwards_before/_after`), so **an undo brings either back, and so does undoing the undo**.
- **The parked page:** a domain on our nameservers with no website shows our page at its own name and www (`domains.parked_page`, on by default; `for_sale` changes what it says). `WebHosts` is the one place that decides which names the box answers for and what each shows: forwarded, parked, for sale, or suspended (P48) for all of a suspended domain. "A website" is `WebHosts::website()`.
- **The pages** are drawn by the app, one file per kind and language (`service-box/page.blade.php`, nothing to load); nginx puts the domain's name in (server-side includes). Browsers keep a page or a redirect for five minutes, also a permanent one.
- **The live check** (`LiveCheck`, `WebStatusPanel` on the page) asks ns1 where a name leads (a resolver, where the DNS isn't ours) and opens it at the box as a visitor would. It never connects to any other address.
- **For sale:** the page leads to `/{locale}/for-sale/{domain}` in the app, open only while that page is shown. The message goes to the account's owners by email (`MessageToOwner`), is kept nowhere, and their address is never shown. Limits a day for each domain and each writer, no captcha.
- **Also there:** the health check (`web.forwarded`, `web.parked`), the data export, retention (`zone_history` deletes the forwards of domains that left), and the terms and privacy policy, which speak of it only where there is a box (`forwarding_note`, `visitors_note` in `LegalFacts`).
- **Tests:** `tests/Feature/Forwarding` (`boxAt()` gives the app a box, or takes it away); the agent's side in `tests/Feature/ServiceBox`.

### Email forwarding and the shop's own mail

*Where:* P62, `app/MailForwarding`, `web/service-box/mail.php`, `App\Mail\Inbound`, `AccountEmailController` at `/account/domains/{domain}/email`, Admin → Settings → Email forwarding, Admin → DNS → Email forwarding

Only where there is a service box (`EmailForwards::offered()`).

- **What customers have:** a `mail_aliases` row per address (`*` for every other name), `mail_routes` to `mail_destinations`. Changed only through `EmailForwards`.
  - **A mailbox says yes first**, by a signed link without an end (`Destinations`, `/forwarded-mail/{uuid}`); with the same link its reader says no, years later too. Confirmed sign-in addresses of the account count as a yes. Three links a day to one mailbox, whoever asks.
  - **The records** are ordinary ones, put in like a template (`MailRecords`, P63): an MX to `mx1.`; SPF `-all` and DMARC only where the zone shows that nobody sends for the domain.
- **On the box:** Rspamd refuses clear spam while it is being delivered (10 points), marks from 6. Postfix turns each address into its ways (`r12@forward.invalid`) and starts `mail.php` as `nn-mail` for each. **Postfix keeps the message until the outgoing server has taken it** (exit code 75 = come back later); nothing else keeps it.
  - **Rewritten, because SES only takes verified senders** (`Rewriter`): from "Anna via (shop)" `<forwarded@…>`, answers to Anna, sent from `bounces+token@…`, a new Message-ID with the old one among the references. With "The outgoing mail server takes any sender" the message stays as it is and only the envelope is ours (`Returning`).
  - **`mail.php` and `agent.php` run without mbstring** and without anything of the app. After changing either: `./northname run 15-service-box.sh box`.
  - **An older agent gets no mail files** (`BoxConfiguration::AGENT_WITH_MAIL`). A new kind of file means raising that version.
- **`BoxMail` makes the files:** `postfix/{domains,aliases,access}`, `mail/ways.map`, `mail/settings.json` (holds the SMTP password, for `nn-mail` only), `rspamd/lists-off.map`. Off = 550, paused or not confirmed = 450, suspended domain = 550.
- **What became of it** (`ForwardLog`, `mail_forward_events`, 30 days): the box tells with every call, refusals read from Rspamd's journal line `nn-mail …`; bounces and complaints come from SES by the token in the sender's address (`ForwardFeedback`), or as an email (`DeliveryReport`).
- **Paused by itself:** a mailbox after one permanent bounce, 5 others in a day or 3 complaints in a month; an address whose mail is mostly spam (30 a day, 60 %). The owners and technical members hear of it and switch it on again. What staff pause stays paused.
- **Limits:** messages a day per domain and all together (Settings). The agent closes the door with a 450 (`limits/over`), so senders come back by themselves.
- **Staging** forwards only to "Deliver only to" and Amazon's simulator (`northname.mail.simulators`); the rest is logged as held.
- **Blocklists** (`SpamLists`): only those whose terms allow a small shop are on. **Rspamd's own feeds are for non-commercial use:** switched off, and systemd lets Rspamd reach nothing but this host.
- **The shop's own mail:** support@, abuse@, postmaster@, hostmaster@, security@, `bounces@` and the From address go to the app (`POST /internal/box/v1/mail` → `ShopMail`): bounces first, abuse@ to `AbuseMailbox` when it names a domain of ours, the rest to `SupportMailbox`. **A sender counts as a customer only when SPF, DKIM or DMARC prove the address** (`Verdict`, from the `Authentication-Results` Rspamd adds; Postfix takes out any that came with the message in this server's name, and Rspamd looks at private addresses too). Other addresses of the shop: Settings → Email forwarding → Your own addresses.
- **Tests:** `tests/Feature/MailForwarding`: `BoxMailTest` runs `mail.php` itself, also against a mail server with TLS (`tests/Support/mail-server.php`); `withServiceBox()` and `forwardedAddress()` in `tests/Pest.php`.

## Protection and duties

### Security rules

*Where:* P51, `docs/security-review.md`: what was found, what is accepted and why, and the rules for new code

- **Browsers' policy** (`App\Http\Middleware\SecurityHeaders`): customers' pages run no script that stands in the page and load nothing from elsewhere; every style and
  script tag there carries a nonce, and Livewire uses its build without eval. **No `style=""`, no inline script, no `<style>` without the nonce.** A page that needs
  more asks for exactly that: `SecurityHeaders::allow('connect-src', SecurityHeaders::ANYWHERE)`. Under `/account` forms may also lead to the payment services that are
  set up. The admin and Horizon may run scripts in the page (Filament needs them). The page checks fail a push on anything the policy stops.
- **Livewire:** what the browser may not change is `#[Locked]`. **Prices and names are matched on the server:** `Tld::gives()` says whether a name has that ending, and cart,
  checkout and orders ask it. A new way to order has to.
- **Database:** READ COMMITTED, so what is read after waiting for a lock is true now. Money decisions read under the lock (`lockForUpdate()`).
- **Links** always carry `APP_URL`, never the name of the request.
- **Taking an account over is told and asked for:** email address, team and password changes ask for the password (`IdentityCheck`, or `password.confirm` on `/account/team`), and
  `SecurityAlerts` tells the owners and the old address. A new password ends the other sessions. Mail that goes elsewhere (new mailbox, other MX) is told too.
- **Limits** count `IpAddress::subscriber()` (a /64 for IPv6). **Addresses somebody else chose** go through `PublicAddress::is()`, the one check.
- **Patterns** that let something into a file, a command or DNS end with `/D`. **IBANs** are checked with `ValidIban`.
- **Error pages:** one view, `errors/minimal.blade.php`, in the reader's language.
- **On servers:** root runs nothing from, writes nothing into and follows no link out of a folder of somebody else's. What root unpacks gets `--no-same-owner --no-same-permissions`.
  git in `/srv/northname/source` runs as `deploy`. `northname check` tells when others than root could change what root runs.
- **Tests:** `tests/Feature/Security/{PriceOfAnotherEnding,CreditOnce,SecurityHeaders,SignInHardening}Test.php`.

### Hijack protection and account recovery

*Where:* P49, `app/Security`, `SecurityLinkController`, `resources/views/security`, runbook `docs/runbooks/account-recovery.md`

- **Alerts** (`SecurityAlerts` → `SecurityAlert` email) go to the account's **owners and technical members**, never billing members, after the DB commit: transfer code shown, transfer away requested (with a personal deny link) or completed (`DomainObserver` on `transferred_out`), nameservers changed (through us, or seen at the registry by a sync), holder details changed, and 2FA turned off (listener `AlertOnTwoFactorDisabled`, and recoveries). **New places that change these must go through the same hooks** (`OperationCompletion`, `DomainActions::revealTransferCode`).
- **Transfers away** (`TransfersAwayWatch`, `registry:poll-transfers-away` hourly): only backends in `northname.security.transfer_away_backends` that implement `App\Registry\TransfersAway` (Dynadot, the fake). Operation types `transfer_away_status` and `deny_transfer_away`; a deny also queues a lock. A domain missing from the account without a request only warns staff.
- **Change delay** (`ChangeDelay`, `accounts.change_delay`, `security:apply-delayed-changes` every five minutes): nameservers, transfer code, unlock, removing a member, demoting an owner and turning the delay off, and P66's new holders, moves and bulk runs, wait 24 h (`northname.security.change_delay_hours`), sooner if every owner confirms by email, cancelled by any owner or the requester. `DomainActions` and `TeamMembers` return a `DelayedChange` instead of acting; controllers show `ChangeDelay::heldMessage()`. Locking and leaving are never delayed.
- **Signed links** (`SecurityLinks`): per person, expiring with what they act on; opening one changes nothing, the page's button does (it posts to the same signed URL).
- **2FA recovery** (Admin → Security → 2FA recoveries, `AccountRecoveries`): both identity checks, one waiting recovery per customer, notices with cancel links to every email on the customer's accounts, completion refused before 72 h (`northname.security.recovery_wait_hours`). Staff sign-ins are not covered.
- **Design:** storefront layout with `@section('private')` (noindex, no link preview), CSS in `storefront.css` under "Sign-in pages and the client area". Status badges come from `App\ClientArea\Labels` as [label, tone] (ok / busy / bad / muted). `--ok-ink` is the green that passes contrast on `--ok-soft`. Each form has its own error bag (`nameservers`, `ds`, `lock`, `transferCode`, `renew`, `autoRenew`, `addMember`, `team`). **New client-area pages go into `scripts/quality/pages.mjs`.**

### Fraud screening

*Where:* P47, `app/Checkout/FraudScreening.php`, `app/Checkout/Fraud`, `app/Checkout/OrderReview.php`

- **Every order is scored when it is placed**, with the evidence kept on it (`orders.risk_score`, `risk_signals`, `risk_status`): throwaway mailbox, large first order, order velocity, recent unpaid orders, holder/IP country mismatch, brand lookalike, holder details reused across accounts, a promo code meant for each customer used again from another account (P71).
- **It never refuses an order, never blocks checkout, and never asks anybody about a customer.** Above the threshold the order is paid and invoiced as usual but **`OrderFulfilment` is not called**: `PaymentSettlement` hands it to `OrderReview::hold()`, staff are notified and Billing → Orders shows a badge.
- **Approve** registers it as it would have been; **reject** cancels the items and refunds — to the payment method where the gateway can (`Gateways::refundsFor()`), otherwise to credit, and to credit anyway if the gateway refuses. Both audited. The customer sees "being checked" and hears again only on rejection; the reasons are never shown to them.
- **Country data** is local: `ip_country_ranges`, filled by `geoip:import` from DB-IP's IP-to-Country Lite, refreshed monthly by `infra/scripts/18-geoip-data.sh`. `ZZ` (private and reserved ranges) means unknown, not a country. **Behind a proxy, `request()->ip()` must be the customer's address** or the signal stops working.
- **Settings → Billing → Fraud screening:** the switch, the score that needs a person (40), the first-order limit, the velocity limits and the brand list. **Adding a signal:** add a method to `FraudScreening::signals()` returning a `RiskSignal`; it must say what it saw, and its detail is shown to staff, so never put an identity code or a card number in it.

### Abuse reports and suspension

*Where:* P48, `App\Abuse`, `AbuseReportController`, `resources/views/storefront/abuse.blade.php`, Admin → Abuse

- **Intake:** the public form `/{locale}/abuse` (text only, no uploads; no captcha: the hidden `website` field, `min_form_seconds`, `throttle:5,60`; robots are thanked and nothing is stored) and staff's "Add a report". Mail to **abuse@** becomes a report by itself when it names a domain of ours (P62), with a receipt only to a proven sender.
- **`AbuseReports`** handles every step: `receive` (receipt to the reporter at once, staff alert, review deadline from `northname.abuse.review_hours`), `take`, `notifyHolder`, `recordHotline`, `close` (general outcome to the reporter) and `remindOverdue` (`abuse:remind` hourly, again every 6 h). All audited under `abuse_report` (UUID) and `domain`.
- **Who is told:** `HolderNotices` sends to the account's owners and technical members plus the holder's own email when none of them has it. **The reporter is never named to the holder.**
- **Suspension** (`DomainSuspensions`): `set_hold` operations for backends implementing `App\Registry\HoldsDomains` (only the Fake today), otherwise staff hold it in the registry's panel and confirm. `domains.suspended_at` is set when the hold is in place (`OperationCompletion`). **A suspended domain can't be changed, unlocked or given a transfer code** (`DomainActions`, `OperationQueue`). Its names that lead to the service box show a page saying so (P61).
- **Child sexual abuse material:** only in `RestrictedAbuseReportResource` (`StaffAbility::HandleRestrictedReports`, owners). Its evidence is never a link, and the holder is never notified (`notifyHolder` refuses). The police or hotline reference is recorded (Nettivihje, INHOPE: `northname.abuse.csam_hotlines`).
- **Requests for registration data** (P53) are the category `data_request`: 48 hours to review (the law allows 72), outcomes "given"/"refused", never a holder notice or a suspension.

### Registry obligations

*Where:* P53, `docs/compliance/obligations.md`, `App\ClientArea\{HolderDetails,HolderDataReminders,HolderEmails}`, `HolderLinkController`, `AccountHolderController`, `PricesController`

- **The list:** `docs/compliance/obligations.md` holds every duty from Dynadot's reseller agreement, ICANN, Act 917/2014, M68 (2025, which covers **.fi and .ax**), Traficom's registrar guide and the Cybersecurity Act, and how each is met. **Change its row when you change how a duty is met.** Also:
  - `docs/compliance/information-security.md`: M68 § 5 and the risk register;
  - runbooks `holder-requests.md` and `incidents.md`.
- **Northname is a DNS service provider** (Cybersecurity Act) because it hosts customers' zones (P41). Incidents go to Traficom within 24 hours (`incidents.md`).
- **Yearly details check** (`details:yearly`, daily 09:00): once a year per account whose domain is a year old.
  - `ConfirmYourDetails` goes to owners (every holder) and to holders who aren't owners (their own only), with one signed link (60 days).
  - `data_confirmations` keeps exactly what was shown, never identity data.
- **Corrections:**
  - **Owners** change the address and phone in Account → Holder details.
  - **Staff** change the name, email and country on request: the domain's admin page → "Correct holder details" (`correctHolder`, SupportCustomers).
  - **Both** go through `HolderDetails` (`ContactRules` first), queue `set_contacts` for every live domain, and audit `contact.corrected`.
  - **A new holder is not a correction:** that is `App\Portfolio\HolderChanges` (P66, `holder-requests.md` § 4).
- **Holder email** (M68 § 3.4): `HolderEmails` sends a signed link (30 days) after a .fi/.ax order when the holder's email isn't the customer's verified one, and after staff change it (`contacts.email_verified_at`).
- **`updated_at` on contacts:** confirming leaves it alone (`withoutTimestamps`), because `DynadotContacts` resends a contact whose `updated_at` is newer than its `synced_at` (`edit_contact`, the whole record).
- **Public pages:** `/{locale}/prices` (every ending, 50 a page, cached 10 min; restore = restore fee + a year) and `/{locale}/domain-rules`, both in the footer and linked from checkout.
- **Blade:** a view can't mix a one-line `@php(...)` with a `@php … @endphp` block: Blade reads from the one-liner to the end of the block.

### Data retention

*Where:* P57, `app/Privacy`, `config('northname.retention')`, `AccountPrivacyController`

- **One list of rules:** `App\Privacy\RetentionRules`. Each rule (`app/Privacy/Rules`) knows its data, period and reason in the reader's language and enforces itself.
  - `retention:apply` runs them nightly (04:20) and audits the counts (`retention.applied`); `--dry-run` rolls back and prints what would go.
  - The privacy page's table (`storefront/partials/retention`) is drawn from the same rules.
  - **New table with someone's details** → a rule, and its line in `tests/Feature/Privacy/RetentionTest.php`.
- **Periods** (config, each with its reason):
  - closed accounts: 30 days;
  - carts: 30 days;
  - names a customer had us watch: 30 days after the watch ended (P65);
  - who invited whom: 12 months after the credit was given or it came to nothing (P71);
  - .fi identity data: 30 days after the holder's last .fi domain left;
  - unused holders: 12 months;
  - IP addresses: 12 months, then shortened to `/24` or `/48` (`IpAddress`);
  - order evidence (agreement IPs, fraud signals): 3 years;
  - the security log: 3 years;
  - domain records (registry work, drifts, poll messages, yearly checks): 3 years;
  - abuse reports: 2 years after closing;
  - security records: 2 years;
  - the mail log and bounced addresses: 2 years;
  - email forwarding: 30 days for the log and for mailboxes nothing goes to any more (shown in the policy only where there is a service box);
  - the customer API (P74): 30 days for what webhooks were sent and for tokens that ended, a day for the answers kept for repeated calls;
  - technical records: 90 days;
  - the website's log (P70): 15 days, by Debian's logrotate; the `web_server_log` rule only states it;
  - which account was told a notice (P56): 3 years; what was said stays;
  - bookkeeping: 10 years after the end of the year, then anonymised (proposed; vouchers may need only 6).
  - DNS history keeps its own 12 months, now run as the `zone_history` rule.
  - the off-site backups (P04): Settings → Backups → "Keep backups for" (30 days), so what a rule deletes lingers there that long; restic forgets them on server, and the `backups` rule only states it.
- **`domains.left_at`** is stamped by the model when a domain moves away, is deleted or fails (`Domain::GONE`), and cleared if it comes back. Rules count from it.
- **Closing an account** (Account → Your data, `AccountClosing`):
  - Asks for the password and authenticator code (`IdentityCheck`, shared with the transfer-code reveal).
  - Waits for live domains, unfinished orders, credit, pending refunds, a freeze, zones on Northname DNS, and sole ownership of an account others work in.
  - The customer leaves shared accounts; an account only they are in closes. `users.closed_at` stops sign-in (Fortify, `EnsureCustomer`) and team invitations.
  - The `closed_accounts` rule anonymises through `Anonymiser` 30 days later. Rows others point to stay: contacts are anonymised and soft-deleted, never deleted.
- **Export** (`DataExport`): one JSON file of everything the client area shows, the security log about them, the emails sent to them and the reports they sent. Never identity codes, birth dates, transfer codes, passwords or secrets. Audited (`account.data_exported`).
- **By query only:** the audit log refuses model updates and deletes, so rules shorten and remove its rows by query. Clearing order evidence also goes by query, so `orders.updated_at` still tells when an order was last in use (`HolderUse`).

### Legal texts and the right of withdrawal

*Where:* P50, `app/Legal`, `web/resources/legal`, `App\Checkout\Withdrawals`, `WithdrawalController`

- **Drafts until a lawyer has checked them:** `northname.legal.reviewed` is false, and every page says so. `docs/compliance/legal-review.md` is the lawyer's brief, with what Northname proposed itself.
- **The texts** are Markdown, one file per language: `resources/legal/{en,fi,sv}/{terms,refunds,privacy,cookies,abuse-policy}.md`. A test holds the three languages to the same sections (`{#id}`), facts, links, table rows and points.
  - **Facts:** `:seller_name`, `:answer_time` and the like come from Settings → Billing and the config (`LegalFacts`). **Never write into a text a name or a time the app already knows.**
  - **Links and tables:** `[x](route:prices#reminders-heading)` is a page of ours in the reader's language; `[[retention]]` and `[[cookies]]` are drawn from the app.
- **Versions:** customers accept a version. A changed text gets a new `version` in all three languages, then `web\scripts\legal\seal.ps1`; a test fails until `versions.json` matches.
- **Keep them true:** a new cookie goes into `CookieList` (a test compares it with what the site sets); a new company that sees personal data, or a new use of it, goes into the privacy policy in the same change.
- **Ordering, as the Consumer Protection Act (ch. 6) wants it:**
  - **`start_now`** is accepted whenever a customer orders a domain, a transfer, a renewal or a restore: do it at once, and the right of withdrawal ends when it is done. **Any new way to order must ask for it** and store it with `Agreements::record()`; without it a registered domain could still be withdrawn from. Added credit and automatic renewals don't ask.
  - The button says that ordering means paying ("Order and pay"); no payment method is chosen in advance; PayPal comes last, because it can offer credit (`PaymentMethods::ORDER`).
  - `OrderPlaced` carries the terms and the withdrawal instructions as a PDF (`LegalPdf`): a link isn't enough.
- **Withdrawing:** `/{locale}/withdraw`, in every footer and on the order's page while the right runs, with or without signing in. `Withdrawals::receive()` keeps the notice as a support request of the kind **withdrawal**, confirms it by email at once with its content and time (`WithdrawalReceived`), and cancels an order nobody has paid. **Paid orders are for staff:** `docs/runbooks/withdrawals.md`, money back within 14 days.
- **The contact page** has the seller's details, complaints and the authorities' contact point (Digital Services Act). The law asks for a phone number: Settings → Billing → Seller phone.

## Staff

### Staff roles

*Where:* P55, `App\Enums\{StaffRole,StaffAbility}`, `App\Support\StaffAccess`, `App\Filament\StaffActions`, Admin → Security → Staff

- **Roles** (`users.staff_role`): owner (everything); support (customers, orders, registry work; no refunds, settings or freezes); finance (payments, refunds, freezes, our renewals; no settings); read-only. **Everyone reads everything; the role decides what they may change.** No role counts as read-only.
- **Every custom admin action** is authorised by the ability `StaffActions::ABILITIES` names for it (`Action::configureUsing` in `AdminPanelProvider`). **A new action needs its name there**, or `StaffRolesTest` fails. Don't name one `cancel` or `save`: Filament's own buttons use those names.
- **Pages and resources:** settings pages (`SettingsPage::canAccess`) and Horizon are for `Configure` (owners); the catalogue, VAT rates and our renewals change through model policies (`app/Policies`, `StaffPolicy`). **Filament's own create, edit and delete buttons follow policies, not the resource's `can*()` methods**, so a resource with those buttons needs one. Check abilities with `StaffAccess::allows()`, never with `is_staff` alone.
- **Changing roles:** owners in Admin → Security → Staff (`StaffRoles::change`, the last owner can't be demoted, audited). `northname:staff-invite <email> --role=<role>` (new staff default to read-only).
- **Audit:** `Audit::record()` stores the actor's role at the time (`audit_logs.actor_role`), and the audit trail shows it.

### Admin design and dashboard

*Where:* P45, `resources/css/filament/admin/theme.css`, `app/Filament/{NorthnameColors,InitialsAvatarProvider,AuditTrail}.php`, `app/Filament/Dashboard`, `AdminPanelProvider`

- **Theme:** Filament's `viteTheme` with the storefront's colours (`NorthnameColors`; warning stays Filament's amber) and fonts (Hanken Grotesk, Familjen Grotesk for headings, IBM Plex Mono), light and dark.
  - **Local only:** fonts go through `LocalFontProvider` and `Vite::fonts()`, avatars through `InitialsAvatarProvider`. **Never use Filament's default font provider (Bunny Fonts) or avatar provider (ui-avatars.com).**
  - **Test:** `AdminDesignTest` opens every list and page and fails on anything loaded from another host.
- **Buttons:** Filament makes a button solid 600 with light text only when its hover shade, 500, also takes light text; otherwise it goes pale. Keep every palette's 500 dark enough; the test checks primary, success and danger.
- **Formats:**
  - **Dates:** `Y-m-d` / `Y-m-d H:i` in every table and infolist, set once in `AdminPanelProvider::boot()`.
  - **Money:** `->money('EUR', divideBy: 100)`.
  - **Mono face:** by column name, from `AdminPanelProvider::MONO_FIELDS` (domains, references, IDs). Add a name there, not `fontFamily()` on each column.
- **Badges:** status enums implement `HasColor` and `HasLabel`: success = done, paid or active; info = under way; warning = waiting on someone; danger = failed or frozen; gray = closed. A new status enum does the same; don't set `->color()` on the column.
- **Dashboard:**
  - **Counts:** from `DashboardFigures`, tested with exact numbers in `DashboardTest`.
  - **Widgets:** NeedsAttention, BillingAttention, TodayActivity (UTC), SystemHealth, IncomeWatchOverview.
  - **Dynadot balance and pricing problems** are the daily jobs' last readings (`DashboardFigures::remember*()`, called by `dynadot:check-balance` and `pricing:check-margins`). **A dashboard load never calls a registry.**
- **Detail pages:** order, payment, payment request, account and domain are laid out in sections, each ending with `AuditTrail::section()` (the latest 25 audit entries naming the record).
- **Read-only lists:** DNS → Zones (published or behind, errors, DNSSEC) and a Health column and filter on the domains list.

### Our renewals

*Where:* P55, `App\OwnRenewals`, `own_renewals`, Admin → Our renewals, `own-renewals:check` daily 07:30

- **Found automatically** (`Detection`): the shop's domain's expiry from its registry's whois; the TLS certificates of `northname.own_renewals.tls_hosts`; the EPP client certificates from the public copies in `web/resources/certificates` (**replace them when node's certificates are rotated**); the expiry of the DNSSEC signatures ns1/ns2 serve (`dig`); when the Dynadot balance stops covering a year of Dynadot renewals.
- **Never guesses:** a row that can't be read keeps its last date and says why (`problem`).
- **Entered by staff:** fees, agreements, servers, API keys. Audited by `OwnRenewalObserver`; "Renewed" moves one to its next date.
- **Reminders** (`OwnRenewals::remind`): admin notifications to roles with `ManageOwnRenewals`, at `northname.own_renewals.remind_days` (60/30/7/0), only the latest one due, once per level and due date (`own_renewal_reminders`). Things that renew themselves warn only when late (TLS 7 days, signatures 5 days: they normally have 7 to 14 left).

### Transactional email

*Where:* P44, `app/Mail`, Admin → Email, Settings → Email

- **How it leaves:** Amazon SES over SMTP (port 587, STARTTLS), configured in Settings → Email. SMTP works with any provider; there is no API transport. **Production needs its own SMTP connection when a release is promoted.**
- **Every email goes through `GuardedTransport`** (mailer `northname`, set up in `SettingsServiceProvider` when the mail manager is first resolved). Underneath is SMTP, or `.env`'s `MAIL_MAILER` (the log on the servers, the array transport in tests).
- **The mail log:** one `mail_logs` row per message, never the body. It holds:
  - who it went to, the subject and the template (notification class);
  - the language and the status (sent / logged / held / failed, later delivered / bounced / complained);
  - SES's message ID;
  - any error, with the SMTP account name removed.
- **Staging holds email** (`northname.mail.restricted_environments`): only addresses or @domains in Settings → Email → "Deliver only to" get it, and the rest is logged as **held**. An empty list delivers nothing. Production delivers to everyone unless the list is filled. The staff test email always goes.
- **Reply-To** is Settings → Email → "Reply-to address". Without a service box the shop's domain takes no email, and a reply to the From address bounces; with one it becomes a support request (P62). Support emails use `support+token@…` instead once the Support address is set (P58).
- **Checks:**
  - "Test connection" connects, starts TLS and signs in without sending (`SmtpProbe`, also `mail:check`);
  - "Send a test email" (also `mail:test <address> [--locale=fi]`) sends `TestEmail` at once, in the chosen language.
- **Bounces** (`App\Mail\Ses\SesFeedback`, `POST /mail/webhooks/ses`, let past staging's basic auth by nginx): SES reports to an SNS topic whose ARN is in Settings → Email. The HTTPS subscription confirms itself.
  - **Only verified messages count:** each needs SNS's signature (`SnsVerifier`, certificates only from `sns.<region>.amazonaws.com`). Another topic is refused (403); no topic set gives 503, so SNS retries.
  - **Permanent bounces and complaints** flag the address in `undeliverable_emails` (Email → Undeliverable addresses, and "Email bounces" on the account page) and tell staff once. Staff clear it when the address works; a new bounce reopens it.
  - **Temporary bounces** only go in the log.
- **What somebody typed is only text in an email** (P66): emails are Markdown, and `Markdown::withSecuredEncoding()` keeps names from becoming links. A link we mean in a line is an `HtmlString` (`DomainExpiryNotice::link()`), a stranger's whole message goes through `SupportEmails::paragraphs()`.
- **Templates:** `tests/Feature/Mail/EmailTemplatesTest.php` renders a sample of every notification in EN/FI/SV and fails on English left in fi/sv or an unfilled placeholder. **A new notification needs a sample there.** It makes them as the queue does, where links have no language of their own: in an email, `route()` to a page under `/{locale}` needs `['locale' => app()->getLocale()]`.

### Notices to customers

*Where:* P56, `app/Notices`, `App\Models\{CustomerNotice,CustomerNoticeDelivery}`, Admin → Support → Notices, `/{locale}/notices/{uuid}`

- **Written once, in every language of the shop,** and sent by an owner (`StaffAbility::NotifyCustomers`) with their authenticator code. The usual text of each kind is in `resources/notices/{en,fi,sv}`, written like the legal texts; what stands in `{{two brackets}}` stops it from leaving until somebody fills it in. What customers were told can't be changed or deleted afterwards.
- **Kinds** (`CustomerNoticeKind`) decide how long before the day it has to go (`northname.notices.least_days`: terms and lost features 30, a closure 14), which members hear of it, and whether holders outside the account do.
- **Nobody hears twice, nobody is left out:** `NoticeSender` claims a delivery row before it sends, retries, finds in the mail log what a dead job had sent, writes one email to somebody who is in several accounts, and goes on (`notices:send`, every minute) for accounts opened before the day. **Send notices only through it.**
- **On the site** (`SiteNotices`): a line on every page until a time staff give, also while email is down.
- **Tests:** `tests/Feature/Notices`; a new kind needs its three usual texts and a sample in `EmailTemplatesTest`.

### Emails to staff

*Where:* P56, `app/StaffMail`, `staff:mail` every five minutes

Whatever a staff member hasn't seen under the bell within five minutes goes to their own address, all in one email, at most every half hour unless something is red. Settings → Email switches it off, Security → Staff for one person. Staging holds them like all email. **Only titles are sent, so the title of an admin notification never names a customer or holds what one wrote: that belongs in its body.**.
