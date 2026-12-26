# Node and Katakri IV: the checklist

Traficom's regulation M68 (§ 5.7) wants the system that talks to the .fi registry to have communications and information-system
security at **Katakri's protection level IV**. In this project one server does that and nothing else: **node**, with the EPP
worker on it. This is the checklist for it (P51): the 21 points of Katakri 2020's subdivision I, how node meets each, and what it
doesn't meet and why that is accepted.

**What this is, and what it isn't**

- It is our own assessment, made on 2026-12-25 by going through node as it runs. Nobody accredited has looked at it.
- Katakri doesn't set absolute requirements: it is a tool for judging how well an organisation can protect an authority's
  classified information. Nothing on node is classified. M68 borrows the level as a yardstick for the registry's interface.
- **The points' subjects below are ours, in English. Read the ministry's own text beside them before you show this to anybody:**
  [Katakri at the Ministry for Foreign Affairs](https://um.fi/information-security-auditing-tool-for-authorities-katakri), in
  Finnish. What it asks at level IV, word for word, was not at hand when this was written (its site turns programs away). The list of
  points comes from a [self-assessment form of SecMeter](https://secmeter.com/files/SecMeter_TSAT_Katakri2020.pdf), and what auditors
  look for from an [article by DNV](https://dnv.com/cyber/insights/articles/how-to-survive-a-katakri-subdivision-i-audit).
- A shop that doesn't register .fi names itself has no node, and needs none of this.

## What is worth protecting on node

| What | Where | If it got out |
|---|---|---|
| The EPP client key | `/etc/northname/epp/<environment>/client.key`, made on node, never leaves it | With the password and from node's address: orders in the registrar's name. A new certificate and password in Traficom's e-service make the old ones worthless |
| The EPP password | `/var/lib/northname/epp-worker/<instance>/epp.password`. It comes sealed to node's own key; server keeps only a fingerprint | The same |
| The node API secret | `/etc/northname/epp-worker/<instance>.env` | Made-up results for jobs, as long as somebody is inside the tunnel too |
| The tunnel's key | `/etc/wireguard/northname.key` | A place inside the tunnel |
| Holders' details: names, addresses, identity codes, birth dates | In memory only, for the seconds a job takes. `contact-records.json` has the registry's numbers and a fingerprint, no personal data | Personal data of the holders of that moment |

## Who talks to whom (I-01, I-02, I-03)

Everything not in this table is refused on its way in. On its way out the worker's own user is held to its three lines; the
system itself (updates, time) isn't limited.

| From | To | How | Why | Kept by |
|---|---|---|---|---|
| The administrator, or server on their behalf | node | TCP 22, SSH with a key | Administration. The only open port | `03-firewall-apply.sh`, `02-ssh.sh`, fail2ban |
| Anybody | node | ICMP, ICMPv6 | Networks need it (packet sizes, neighbours) | `03-firewall-apply.sh` |
| node | server | UDP 51820, WireGuard, started by node | The tunnel | `07-wireguard.sh` |
| The worker | server, inside the tunnel | TCP 8080 (production), 8082 (staging), every request and answer signed | Fetches jobs, reports results | `epp-worker.nft` (08), HMAC in both directions |
| The worker | the registry | TCP 700, TLS with a client certificate, the registry's own certificate checked | EPP | `epp-worker.nft` (08), `EPP_ALLOWED_HOSTS` names the host |
| The worker, the system | the resolvers | UDP and TCP 53 | Names | `epp-worker.nft` for the worker |
| The system | time servers | UDP 123 | The clock | `chrony` |
| The system | Debian's mirrors | TCP 80, 443 | Updates, each package signed by Debian | `apt` |

- **Server can't get into node.** It has no login there; node calls server, never the other way round. The administrator's key
  is lent to the tool on server for one run and stays on the administrator's computer.
- **The rules are files in the project,** put in place by numbered scripts, and `./northname check` compares node with what should be:
  only SSH listens, passwords are off, the firewall is loaded, the worker can't connect elsewhere, and only root can change what root runs.
  Run it after every change and after an incident; it also belongs to the yearly review.

## The 21 points

**Met**, **In part** (what is missing is in the next chapter, by its letter) or **Doesn't apply**.

| # | Subject | On node | |
|---|---|---|---|
| I-01 | Structure of the network | A machine of its own for one task. No other service, no way through (forwarding is off), and a tunnel as the only link to the shop | Met |
| I-02 | Zones and filter rules | Everything inbound refused but SSH; the worker's own traffic limited to three destinations, see above | Met |
| I-03 | Looking after the filters | Rules in the project's scripts with their reasons, tried with an automatic way back, checked by `./northname check` | Met |
| I-04 | Connections for administration | SSH with a key only, no passwords, no forwarding, no X11. Each is logged with the key's fingerprint | In part: B |
| I-05 | Wireless | None. The administrator's own Wi-Fi counts as a strange network: SSH protects what goes over it | Doesn't apply |
| I-06 | Access rights | Root for the administrator; the worker runs as `epp`, which owns its state and certificates and nothing else, has no shell and no sudo. Who works in the shop's admin has no access to node at all | In part: B |
| I-07 | Knowing who is there | People: SSH keys. The worker to the registry: client certificate, password and node's address. The worker and server to each other: a tunnel key each, and a shared secret that signs every message | Met |
| I-08 | Hardening | Debian without anything it doesn't need, no database, no web server. The service has no privileges, sees a read-only system, no home folders and no devices, and is kept to a list of system calls (`systemd-analyze security`: 1.5, "OK"). The kernel ignores route changes from neighbours and hides its addresses (01) | Met |
| I-09 | Harmful programs | Nothing from outside is stored or run: no mail, no uploads, no browser. Programs come from Debian (signed) or as a release of the worker, which has no third-party packages. The registry's XML is read without fetching anything it names. There is no antivirus | In part: C |
| I-10 | Traces of what happened | The worker's log, SSH logins and system messages in the journal for 90 days; clock from time servers. Never secrets, EPP messages or personal data. Server has a record of its own of every job, for years | In part: D |
| I-11 | Noticing and recovering | Node reports every half minute; silence for five minutes and a registry connection that is down for an hour raise an alarm by email. What to do: `docs/runbooks/incidents.md`. A new node is one command (`./northname move node`), rehearsed twice a year | Met |
| I-12 | Encryption | TLS 1.2 or newer to the registry, WireGuard (Curve25519, ChaCha20-Poly1305) to server, SSH without its old checksums. Keys are made on node and never leave it; the EPP certificate is renewed before it ends (Admin → Our renewals reminds) | In part: E |
| I-13 | Protecting the software | Its messages are described by schemas and checked on both sides; a job is only taken when its signature is right and its time hasn't passed, and one that registers, renews or moves a domain is never handed out twice. Tests, static analysis and a look at published security problems run on every push | Met |
| I-14 | Stray radiation (TEMPEST) | Not looked at. It is a rented virtual server, and nothing on it is classified | Doesn't apply |
| I-15 | Sending protected information | Never leaves node unencrypted: the tunnel, TLS or SSH | Met |
| I-16 | Changes | Only through the project: a numbered script or a release that passed its tests. A release that doesn't start gives way to the one before. The history says what changed and why | In part: F |
| I-17 | The place it stands in | A provider's data centre, on hardware shared with others | In part: A |
| I-18 | Working from afar | All administration is from afar: SSH with a key, which should have a passphrase | In part: B |
| I-19 | Known weaknesses | Debian's security updates install themselves every day. The worker's packages are for its tests only, and are looked up on every push. A new kernel waits for a restart by hand, and `./northname check` says so | Met |
| I-20 | Backups | Nothing on node is backed up, on purpose: its keys never leave it. A lost node gets new ones, and Traficom the new certificate (`docs/runbooks/migration.md`) | Met |
| I-21 | Getting rid of it | `26-retire.sh` wipes keys, password, state and logs before a server is given back, and the certificate is withdrawn at Traficom | Met |

## What isn't met, and why that is accepted

- **A. A rented virtual server.** Whoever runs the hardware can read node's disk and memory: the disk isn't encrypted.
  - *Why accepted:* encrypting it would ask for a password at every start, typed into the provider's own console, and leave the memory open
    all the same. What could be taken are the keys to one registrar's account, which are replaced in Traficom's e-service, and never a
    classified document. Choose a provider in the EU, and ask for node on another physical machine than server.
  - *To do better:* node on a computer of your own in a locked room. The tool doesn't mind (`./northname move node`); it needs
    an address of its own that Traficom knows.
- **B. One administrator, one key, root.** There are no personal accounts and no second factor at login.
  - *Why accepted:* one person runs the shop. The key belongs on one computer, with a passphrase and in an agent; the journal
    names the key that logged in.
  - *To do better, and necessary with a second administrator:* a key for each person (`/root/.ssh/authorized_keys`, one line with a name), taken out the
    day somebody leaves; a key on a hardware token (`ssh-keygen -t ed25519-sk`) as a second factor.
  - An RSA key of 2048 bits is safe now, and short for a new one: make the next an Ed25519 key.
- **C. No antivirus.** *Why accepted:* it would be the one program on node that opens files from outside and asks the internet for updates, on a
  machine where neither happens otherwise. *To do better:* nothing, as long as node does only this.
- **D. Node keeps its own log.** Somebody who became root could change it.
  - *Why accepted:* what matters to the registry is recorded elsewhere too, by server for each job and by Traficom for each command.
  - *To do better:* send the journal to another machine (`systemd-journal-upload`).
- **E. Encryption that nobody has approved for this.** WireGuard, OpenSSH and PHP's TLS are sound and widely used, but we haven't compared
  them with the lists of approved products that the National Cyber Security Centre keeps for classified information.
  - *Why accepted:* nothing here is classified. The registry's own server settles what its connection uses (in its test
    environment TLS 1.2 with AES-256).
- **F. Server builds what node runs.** Somebody who had taken over server's pipeline could put something into the worker's next release.
  It would reach node only when the administrator pushes a worker, run without privileges, and be held to its three destinations; but
  it would have the EPP password and key.
  - *Why accepted:* the same person writes, pushes and installs it, and releases of the worker are rare.
  - *To do better:* build it on the administrator's computer and compare, or sign releases there and let node check the signature.

## Going through it again

Once a year with `docs/compliance/information-security.md`, whenever scripts 01, 02, 03, 07, 08 or 14 change, and after an incident.

| What | How |
|---|---|
| Everything the project can check by itself | `./northname check` |
| What listens | `ss -ltnup` on node: SSH, the tunnel, the clock on its own address |
| The rules | `nft list ruleset`: `northname` (inbound), `northname_worker` (the worker's own), fail2ban's |
| The service's confinement | `systemd-analyze security northname-epp-worker@production` |
| Who may log in | `ssh-keygen -lf /root/.ssh/authorized_keys`: a line for each administrator, nobody else's |
| Who did | `journalctl -u ssh \| grep Accepted` |
| Waiting updates, or a restart | `apt list --upgradable`; `/var/run/reboot-required` |
| When the EPP certificate ends | Admin → Our renewals |
