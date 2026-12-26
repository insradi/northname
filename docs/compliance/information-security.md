# Information security: a template

**Fill this in for your own shop.** It describes the software as this project sets it up, so most of it is true from the first day; what
stands in [square brackets] is yours, and so are the risks in § 9. A registrar of .fi or .ax has to keep such a description (M68 § 5), a DNS
service provider has to manage its risks in writing (Cybersecurity Act 124/2025, §§ 7–10), and Traficom's self-assessment tool asks for it.

- **Scope:** the servers (server, node, ns1, ns2, the service box), the web app and its admin, the EPP worker, the administrators' computers,
  and the outside services Northname depends on (§ 13).
- **Owner:** [who runs the shop].
- **Kept current:** reviewed once a year, when a service is added or changed, and after every incident (§ 9). The
  history is the project's own.

Written [date], last gone through [date]. Approval is in § 14.

## 1. Principles

- **Least privilege:** every person, service and key gets only what it needs. The EPP connection lives on a server of
  its own that accepts no connections at all.
- **Secrets stay secret:** never in code, logs, error messages, tickets or chat; entered once in Admin → Settings,
  stored encrypted, never shown again.
- **Every change is written down and repeatable:** server changes are numbered scripts, code changes go through the
  test pipeline and staging before production.
- **Customers' data only for what they bought:** registering and renewing domains, DNS, billing, and what the law
  requires.
- **Never guess the alarming answer:** a check that can't reach something says so, rather than reporting a failure
  or a success it didn't see.

## 2. What runs where

| Part | Where | What it holds and does |
|---|---|---|
| server | [provider, place] | The web app (storefront, client area, admin), MariaDB, Redis, queues and schedule, PowerDNS hidden primary, the node API (over WireGuard only) |
| node | [provider, place] | The EPP worker, the only thing that talks to Traficom. No inbound ports; it reaches server over WireGuard |
| ns1, ns2 | [two providers, places] | Public secondary nameservers for the shop's own domain and customers' zones |
| box | [provider, place] | The service box (web forwarding, certificates, mail). It holds the login to the outgoing mail server, its own keys, and for customers' forwarded and parked domains their names, where they lead and the keys of their certificates. For email forwarding (P62) also the forwarded addresses with the mailboxes they go to, messages on their way (gone within seconds as a rule, after five days at most), and a journal of who wrote to whom, for 30 days. Otherwise nothing about the customers, and no log of their visitors. Mail is handled by a user without rights of its own (`nn-mail`), and the spam filter can't reach anything outside but its resolver. It reaches server through a WireGuard link of its own |
| The administrator's computer | [where] | The project, the SSH key (with a passphrase, in an agent), backups made by hand |

Each server is a virtual machine on another physical host, which the provider is asked for. Architecture details: `docs/internals.md`
and `docs/node-protocol.md`.

## 3. Administrative security

- **Documents:** this file; `docs/compliance/obligations.md` (every rule and how it is met); `docs/compliance/processing-record.md`
  (personal data: what, why, who gets it); `docs/security-review.md` and `docs/katakri-node.md`; the runbooks in
  `docs/runbooks` (incidents, continuity, recovery drills, monitoring, holder requests, account recovery, migration and
  rebuilding); `docs/internals.md` (how everything is built, and why).
- **Processes:** orders, payments, registry work, renewals, abuse reports, support requests (P58) and holder requests
  each run through one audited path in the app, described in `docs/internals.md`.
- **Continuity:** a backup rebuilds everything at any provider with one command (`docs/runbooks/migration.md`).
  `docs/runbooks/continuity.md` says who acts when the owner can't, what
  goes on by itself, how customers are told, and how the shop is closed properly.
- **Audits and exercises:** the yearly review (§ 9); a recovery drill twice a year, with a record of each (Admin → System →
  Drills, `docs/runbooks/drills.md`); Traficom may audit registrars.

## 4. Personnel security

- **One person?** Then they hold every role and every credential, and that is the biggest single risk (§ 9, R10). The
  continuity runbook says what a second person needs.
- **When there are staff:** they are invited with a one-time link as read-only (`northname:staff-invite`) and given
  only the role they need: support, finance or owner (P55). Staff must use an authenticator app to sign in. Every
  change they make is audited with their role at the time.
- **When someone leaves:** take their staff role and sign-in away the same day, and replace any shared credential they
  could have seen.
- **Know-how:** the runbooks are written for someone who hasn't done the task before.

## 5. Hardware, software and communications security

- **Servers:** Debian 13, security updates installed automatically (`unattended-upgrades`), time from `chrony`,
  `fail2ban` on SSH. SSH by key only, root included, with nothing nobody uses (forwarding only on server, where the tool needs
  it). The kernel ignores route changes from neighbours. Only root can change what root runs, which `./northname check` looks at on
  every host. nftables denies everything inbound by default:
  - server: SSH, HTTP/HTTPS, DNS only from ns1/ns2, WireGuard only from node, the node API only through the tunnel;
  - node: SSH only; and out, the worker may connect only to the registry, a resolver and server's API;
  - ns1/ns2: SSH and DNS;
  - box: SSH, SMTP and HTTP/HTTPS; server lets only the box's address into its link, and its API only through it.

  All base settings are scripts in `infra/scripts` (01–03, 09, 12).
- **Inside server:** MariaDB and Redis listen on localhost only, with passwords; the PowerDNS API on 127.0.0.1 only.
  Each environment runs as its own system user (`nn-production`, `nn-staging`).
- **Between server and node:** WireGuard, started by node. Every request and answer is signed (HMAC); jobs and their
  results are encrypted and removed once read.
- **To Traficom:** EPP over TLS from node only, with a client certificate whose key never leaves node, and Traficom's
  server certificate always verified. The EPP password is sealed to node's key; server keeps only a fingerprint.
  Node is built for Katakri IV (communications and information-system security): `docs/katakri-node.md` goes through it point by point.
- **DNS:** a hidden primary signs zones with DNSSEC (ECDSA P-256). ns1 and ns2 take zones only from it, with TSIG,
  serve no zone transfers and hide their software version.
- **The web:** HTTPS only, with HSTS for a year; certificates from Let's Encrypt, renewed by themselves; staging behind
  a password. The pages load nothing from other hosts, which a test enforces on every push, and since P51 browsers are told so as well
  (Content-Security-Policy): no scripts in customers' pages, nothing from or to elsewhere, no frames. Requests for a name that isn't the
  shop's get no answer, and one visitor can't ask for more than fifteen pages a second.
- **The app:** staff sign in with a password and an authenticator app; customers may add one (P11). Holders get
  alerts on security changes, can deny transfers away, and can have sensitive changes wait 24 hours (P49). Whatever could take an
  account away (its email address, its team) asks for the password again and is told to the owners, and a new password ends every
  other session (P51). Links in emails are signed and personal, and always lead to the shop's own address. Forms are rate-limited.
- **Customers' programs (P74):** an API with tokens that do only what they were made for, end with their maker's membership, can
  be tied to addresses, and are kept as hashes only. Calls are limited for each token and account. Orders are paid from credit
  the customer already has. Webhooks go only to public addresses over HTTPS, are signed, and never follow a redirect, so
  nobody can use them to reach our own network.
- **Vulnerabilities:** the operating system patches itself (security updates). The app's packages are locked and
  updated deliberately, and every push looks them up in the published lists of security problems (Composer's
  and npm's) and fails on a serious one. One that can't be helped yet is accepted in `composer.json` or `package.json` with the
  reason. The server looks once more every night, because a problem can be published months after a push; a new one is emailed
  (P56). The software itself was gone through by its authors in December 2026: `docs/security-review.md` has what was found, what is accepted and
  the rules that follow for new code.
- **The free tools (P70)** let strangers have server ask other people's nameservers and registries. They are limited for each
  visitor and for everybody together, ask only public addresses, and keep nothing of what is looked up.
- **Detecting attacks:** § 10.
- **Changes:** § 12.

## 6. Data and its classification

| Class | What | How it is handled |
|---|---|---|
| **Public** | The storefront, prices, rules, published DNS, what the registries' whois shows | Anyone may see it |
| **Internal** | Your own changes, `infra/hosts.conf`, logs without personal data, configuration without secrets | On the administrators' computers and the servers |
| **Confidential** | Customers' and holders' details, orders, invoices, payments, audit and mail logs, abuse reports, support conversations, IP addresses. Held encrypted besides: identity codes and birth dates (`contacts.registry_data`), transfer codes (`domains.auth_code`), payment details (`payments.raw`), the secrets of customers' webhooks and the answers kept for repeated API calls | Only in the app's database and the backups; shown to the customer's own account members and to staff, never in logs or error messages. Identity codes are never shown back once stored. Sent only to the registries that need them and to the customers themselves |
| **Secret** | `APP_KEY`; `/etc/northname/secrets` (database, Redis, node API, PowerDNS API, TSIG, staging password); integration credentials in Settings; the EPP keys and password (node only); DNSSEC keys; WireGuard keys; the administrators' SSH keys; the `secrets/` folder of a backup | Root-only files or encrypted settings; entered once, never shown again, never printed; changes audited by key name only. A backup holds them in the clear, so backups stay offline and off cloud drives |

- **Who may do what:**
  - root on the servers: [whose keys];
  - `deploy`: the same key, allowed only to reload services and run PHP as the app's users;
  - staff: by role (P55);
  - customers: their own accounts, by role (P40);
  - outside accounts (the registries, payment services, email, servers): [who], with two-factor sign-in
    wherever the service offers it.
- **Logs:** the audit log (append-only, with the actor and their role), the mail log (never message bodies), the EPP
  worker's journal (90 days; events, IDs and codes only, never secrets or XML), the registry operations (summaries
  only).
- **Keeping and deleting** (P57): every kind of personal data has a retention rule (`App\Privacy\RetentionRules`),
  enforced every night by `retention:apply` and listed in the privacy policy from the same rules. Examples:
  - closed accounts are anonymised after 30 days;
  - IP addresses are shortened after 12 months;
  - the security log is kept 3 years, the mail log 2;
  - support conversations are kept 3 years after they close (P58);
  - the bookkeeping is kept 10 years after the end of its year.

  `retention:apply --dry-run` shows what the next run would remove. Customers download their data or close their
  account in Account → Your data.

## 7. Physical security

- **The servers** are in [provider]'s data centre in [place]; its physical security (access, power, fire) is
  the provider's. [The shop's own premises, if it has any.]
- **An administrator's computer** holds the SSH key and backups. It must have full-disk encryption and a screen lock,
  and the backup folder must stay off cloud-synced drives.

## 8. Backups and recovery

- **Every night, off-site (P04):** server collects what exists only there (both app databases, PowerDNS with the shop's own
  signing key, the secrets and APP_KEY, stored files, the history of releases) and sends it with restic to
  storage at another provider, encrypted with the repository password before it leaves. Snapshots are kept for Settings
  → Backups → "Keep backups for" (30 days). [Where the storage is.]
- **Restore checked monthly (P04):** the latest snapshot is restored on server, every database dump imported into a
  scratch database and compared with the live one, the history, secrets and DNSSEC key checked, and the repository
  verified (`restic check`). A failed check is retried after the next good backup, and staff are emailed.
- **By hand, to your own computer:** `northname backup` takes the same collection and the project folder. Run it after big
  changes. Either kind rebuilds everything on its own: the certificates, which release production ran, and the scripts
  and documents (`infra/`, `docs/`) are in both.
- **Restoring:** `northname restore` installs the shop on new servers at any provider from either kind, or moves a running
  installation there (`docs/runbooks/migration.md`). A server being prepared does nothing until it is opened, and it
  can't be opened while another one is.
- **Proved:** [when a whole rebuild last worked: Admin → System → Drills].
- **Practised twice a year** (`docs/runbooks/drills.md`): the whole installation is rebuilt from a backup on throwaway hosts, with
  the recovery kit, and every host is checked.
- **Targets:** lose at most one day of data; be back within one working day. [Yours, if they differ.]
- **The recovery kit** (APP_KEY, the repository password, where the storage is) is kept offline [by whom, where], apart from
  the storage account's keys.

## 9. Risk management

**How:** the owner goes through the register below once a year, when a service is added or changed, and after an incident.
Each risk is scored for likelihood and impact (1 low, 2 medium, 3 high), treated, and given an owner and a date when
something is still to do. Traficom names ISO/IEC 27005, NIST 800-30 and OCTAVE as suitable methods; this is a small
version of the same.

**The risks below come with the software.** "Built in" means that it does its part; your part is to leave it switched on and to add the risks
of your own shop. **What matters most for continuity:** the registry connections (EPP through node, Dynadot, OVH, the .ax portal), the
database of accounts, domains and holders, DNS for customers' zones and the shop's own domain, the ability to take payments and send email, and the people.

| # | Risk | L | I | Treatment | Status |
|---|---|---|---|---|---|
| R1 | server lost (hardware, provider, mistake) | 2 | 3 | Nightly off-site backups with a monthly restore check (P04), a rebuild that is practised twice a year (§ 8), and somebody outside who notices (§ 10) | Built in |
| R2 | ns1 and ns2 fail together: one provider, one network | 2 | 3 | Two providers, also for M68 4.2 (independent nameservers): `northname move ns2` moves one at any time | [Yours, before the first customer] |
| R3 | An administrator's computer stolen or infected: SSH key, backups with secrets | 2 | 3 | Full-disk encryption, a passphrase on the key, backups offline | [Yours] |
| R4 | A customer account taken over and domains stolen | 2 | 3 | Optional 2FA, security alerts, denying transfers, the change delay, holds (P49); account recovery only per the runbook | Built in |
| R5 | A staff account misused | 1 | 3 | Required 2FA, roles, audit trail (P55) | Built in |
| R6 | A registry or payment credential leaked | 1 | 3 | Encrypted, write-only settings; Dynadot allows only server's IP, if you enter it there; EPP only from node with a client certificate | Built in |
| R7 | Holder details wrong: Traficom can remove the domain | 2 | 2 | Checks at checkout, email confirmation, yearly confirmation, corrections (P30, P53) | Built in |
| R8 | A vulnerable package in the app | 2 | 3 | Locked dependencies, tests, and a look at the published security problems on every push and every night on server (P56) | Built in |
| R9 | Email stops (the provider suspends the account after bounces): legal notices not delivered | 1 | 3 | Bounce handling and flags (P44); any SMTP provider can take its place in Settings | Built in |
| R10 | The owner unavailable | 2 | 3 | Automatic renewal from credit keeps domains alive; `docs/runbooks/continuity.md` (P56) says what a second person needs and does | [Yours, before the first customer: somebody who may act, and the sheet of paper (§ 1 there)] |
| R11 | DNSSEC mistake takes customer domains offline | 1 | 3 | The DS goes to the registry only after both nameservers serve the key; digests checked; staff alerted (P41) | Built in |
| R12 | Prepaid balance at Dynadot or OVH runs out: renewals fail | 2 | 2 | Daily balance checks and the renewals calendar (P21, P28, P55) | Built in |
| R13 | Abuse on a customer's domain (phishing, malware) | 2 | 2 | Report form, deadlines, holds (P48) | Built in |
| R14 | Payment fraud and chargebacks | 2 | 2 | Fraud screening, freezes (P47, P32) | Built in |
| R15 | A provider's IPv6 gateway misbehaves | 2 | 1 | Route changes from neighbours are ignored (01); its address can be pinned (`infra/scripts/09`) | Built in |
| R16 | An EPP or TLS certificate expires unnoticed | 1 | 3 | The renewals calendar reads every expiry and reminds (P55) | Built in |
| R17 | A customer's API token leaks from one of their programs | 2 | 2 | Scopes, own addresses and a last day; emails to the owners for a new address and for every transfer key read; orders only from credit; the change delay holds for programs too; revoked at once (P74) | Built in |
| R18 | A hole in the software itself | 2 | 3 | The authors' review of December 2026 with its rules for new code (`docs/security-review.md`), limits on what a taken-over part can reach (its own user, its own network rules), updates that go back by themselves. **Nobody from outside has tested it** | [Yours: a test by somebody else before you open, and updates] |

## 10. Monitoring

| What watches | What it catches | Who hears |
|---|---|---|
| Monitoring (P04), every five minutes | Backups late, failed or not restorable; disk filling; failed services; the websites, errors people run into; ns1/ns2 (IPv4 and IPv6), certificates and DNSSEC signatures; the tunnel, node and the EPP connection; the queue; scheduled work that breaks or stops, retention among it; email; prices below cost; security problems in the packages; nobody looking from outside | By email to "Monitoring alerts to", and owners in the admin, until it ends |
| The service box, from another network, every five minutes (P56, `web/outside/watch.sh`; any other machine can) | The sites, the webhooks and the nameservers not answering, broken DNSSEC, and the shop's own monitoring having stopped or its alerts not leaving | The same addresses, by email of its own |
| Emails to staff (P56) | Whatever shows under the bell in the admin and nobody has seen within five minutes: the headlines only | Each staff member at their own address |
| Node heartbeat, every minute | The EPP worker or its link down for 5 minutes | Staff, in the admin |
| Dashboard health panel | Node, EPP connection, Dynadot, email | Staff, on opening the admin |
| Registry reconciliation, nightly, and Traficom's poll messages | Anything changed at a registry behind the shop's back | Staff; owners too for nameservers |
| Balances, daily (Dynadot, OVH) | Money running out for renewals | Staff |
| Our renewals, daily | Certificates, DNSSEC signatures, the shop's own domain, EPP certificates, fees | Owners and finance |
| DNS publishing and DNSSEC, every five minutes | A zone not published; a DS not accepted; a key not served | Staff |
| Mail bounces and complaints | Undeliverable addresses | Staff |
| Abuse deadlines, hourly | Reports nobody has taken | Staff |
| Support answer times, hourly (P58) | Requests waiting past their answer time | The staff member who has the request, else all support staff |
| Transfers away, hourly | A request to move a domain out | The account's owners and technical members |
| Payments reconciliation, daily | Money on one side only | Staff |
| fail2ban | SSH password guessing | Blocks by itself |
| The pipeline, every push | Broken code, accessibility, pages calling other hosts, packages with published security problems | Whoever pushed, before anything deploys |
| Deploy health check | A release that doesn't answer | Switches back by itself |

How to set up the second one elsewhere, and what each message means: `docs/runbooks/monitoring.md`. **The first two write through the same
mail provider.** If that stops, neither reaches anybody; a push message (`PUSH` in the settings of `watch.sh`, on a machine of your own)
would. The alert address must not depend on the shop's own servers.

## 11. Incidents

`docs/runbooks/incidents.md`: who runs them, containment, the notices to Traficom within 24 hours (and the
Cybersecurity Act's 24 hours, 72 hours and a month), to the Data Protection Ombudsman and to customers, and what is
learned.

## 12. Change management

- **Servers:** every change is a numbered, idempotent script in `infra/scripts`, run by the `northname` tool over ssh, after looking at
  the current state first. Firewall changes roll themselves back unless confirmed from a new connection. Anything
  destructive or hard to undo (reboots, upgrades, deleting data, DNS changes on live domains) waits for the owner's yes.
- **Code:** `northname push` sends a change to server, where the pipeline checks formatting, static analysis, the
  tests and accessibility, then deploys to **staging**. When the front page doesn't come up or a change to the database
  fails, the old release returns by itself, with the database as it was. **Production** changes only with
  `northname promote`; `northname rollback` goes back one release.
- **DNSSEC keys:** the new DS goes to the registry first, and the old key waits at least the DS and DNSKEY TTLs.
- **New versions** of the software: `northname update` shows what is new, and tries it on staging first.
- **Advisories:** Debian's security updates install themselves. Somebody follows Traficom's registrar notices and the
  National Cyber Security Centre's advisories, and the security releases of Laravel, Filament, Livewire and PowerDNS,
  and updates deliberately.

## 13. Suppliers

| Supplier | What it holds or does | How access is protected |
|---|---|---|
| [Provider of the servers] | The servers | The provider's panel, with a second factor; SSH keys |
| Traficom | The .fi registry | EPP from node only: account, client certificate, allowed IP |
| The .ax registry | .ax registrations | The whois.ax portal |
| Dynadot | gTLD registrations, the holders' details | API key allowed from server's IP only |
| OVH | .ovh registrations | Application and consumer keys, signed requests |
| PayPal, BTCPay Server | Payments | Keys in Settings; webhooks verified |
| Amazon SES and SNS | Outgoing email, bounces | SMTP credentials in Settings; SNS messages verified |
| [Backup storage] | The nightly backups, encrypted before they leave server | server's own SSH key; the repository password only in Settings and the recovery kit |
| Let's Encrypt | TLS certificates | Automatic renewal |
| DB-IP | The IP-to-country file for fraud screening | A downloaded file, no account |
| Composer and npm packages | The app's code | Lock files; tests, and a look at published security problems, on every push and every night |

## 14. Approval

Approved as the shop's information security description and cybersecurity risk management measures (Cybersecurity
Act § 10):

- Name: ______________________
- Date: ______________________
- Next review due: one year from the date above.
