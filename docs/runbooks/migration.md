# Runbook: installing, updating, moving and rebuilding

One program does it, at any hosting provider: `./northname` in the project's folder. It asks for what it needs, lists the steps and
does them. It stops where only you can act: at your registrar, at Dynadot, at Traficom. You can stop it at any time (`q`, or close the
window); the next `./northname` goes on where it was.

**Where it runs:**

- **On the server itself.** Log in, get the project (README), run it. One server needs nothing else. It reaches the other servers over
  ssh when you logged in with `ssh -A`, which lends your key to the server while you are there.
- **On your own computer:** Linux, a Mac, or Windows with WSL. It reaches every server over ssh with your own key, and nothing is
  lent to anybody. For several servers this is the better place, and **for a shop with node the right one** (§ 10).
- **On Windows without WSL:** `.\northname.ps1` with the same words. It sends the project to the server, lets `./northname` work there
  (your key is lent while it does), and brings back what has changed. If Windows doesn't run scripts:
  `powershell -ExecutionPolicy Bypass -File northname.ps1 …`. The key can be in Windows' own ssh-agent, in PuTTY's Pageant, or in
  your `.ssh` folder; a key that has to be lent needs one of the first two.

If the connection drops or the computer falls asleep, the script that was running on a server still goes on to its end, and the next
run waits for it.

## 1. Which case is it?

| Case | Run |
|---|---|
| A new shop, or a demo | `./northname install` (README) |
| A new version | `./northname update` (§ 12) |
| Another provider, and the old servers still run | `./northname restore`, "still running": **y** |
| The old servers are lost | `./northname restore`, "still running": **n** |
| Only one server has to move or be replaced | `./northname move server` (or `node`, `ns1`, `ns2`, `box`) |
| One more server | `./northname add ns1` (brings ns2 along), `add box` or `add node` |
| Your computer is lost, the servers are fine | § 6 |
| Everything is lost | § 7 |

In the rehearsals of 2026-12-25 a demo took four minutes, a whole shop from its backup seven. Real servers can be slower, and what you have to do elsewhere comes on top.

## 2. What to have ready

**Servers,** at one provider or several, each a KVM virtual machine with a fresh Debian 13, an IPv4 and preferably an IPv6 address:

| | vCPU | Memory | Disk | For |
|---|---|---|---|---|
| server | 2, better 4 | 4 GB, better 8 | 30 GB | The app, the database, the DNS |
| node | 1 | 1 GB | 10 GB | Only for registrars of .fi: the worker that talks to Traficom |
| ns1 | 1 | 1 GB | 10 GB | Public nameserver |
| ns2 | 1 | 1 GB | 10 GB | Public nameserver, best at **another provider or in another city than ns1** |
| box | 1 | 2 GB | 10 GB | Optional: web forwarding, parked pages, incoming mail |

- **Your SSH key for root.** Give the provider your public key. If it only hands out a password, `ssh-copy-id root@ADDRESS` puts the
  key there; if it gives you another user (`debian`, `admin`), the program says how root gets the same key.
- The provider must leave **port 587 outgoing** open, or no email leaves. Containers (OpenVZ, LXC) don't work.
- **For the box, ask the provider before you order:** may mail come *in* on **port 25**, and can you set the **reverse name (PTR)** of
  the address? Many close port 25 until you ask. Look the address up at a blocklist checker once you have it, and ask for another one
  if it is listed.

**Logins:** the registrar of your domain, Dynadot or OVH, Traficom's e-service and EPP accounts if you have them, the admin with your
authenticator app, the provider's panel. For a backup from off-site storage also the recovery kit and the storage account's keys.

## 3. What only you can do

The program stops at each of these and says exactly what to enter.

| When | Where | What |
|---|---|---|
| A shop on one server | Where the domain's DNS is looked after | `A` records for the domain, `www.` and `staging.` |
| Nameservers added or moved | The registrar of the shop's domain (for .fi: Traficom's e-service) | The addresses of ns1 and ns2 (glue). It asks the registry until it has them |
| New nameservers | The same place | The DNSSEC key (DS record) it shows |
| Before the switch | Dynadot, Tools > API | Allow the new server's address |
| Before the switch | Traficom, both EPP accounts | Allow the new node's address |
| node added or moved | Traficom, both EPP accounts | Upload the new client certificates from `docs/traficom/certs` |
| node added or moved | Admin > Settings > Registries | Enter the EPP password: it is sealed to the new worker's key |
| box added or moved | The box's provider | The reverse name of its addresses: `mx1.` and the shop's domain |
| box added | Admin > Settings > Email | The support address, `support@` and the shop's domain, once the box takes its mail |
| At the end | Admin > Settings > Backups | The storage, the recovery kit, the switch (§ 8) |

`.fi` orders wait in the queue until node's two steps are done.

## 4. How a move works

- **The old server keeps running** while the new one is built and tested beside it. The new one is *in standby*: it has a copy of
  everything, credentials included, but its queue, scheduler and backups don't start and visitors would only see a maintenance page.
  Two servers must never be live at once: both would renew domains and send the same emails.
- **Every new server is restarted once** before anything depends on it. If one doesn't come back, look at it in the console of the
  provider's panel: an image that can't start by itself is the provider's to fix. Stop with `q`, get another image or server, and
  start that run again. (The machine the program itself runs on is left for you to restart when you have finished.)
- **The switch** took two to three minutes in the rehearsals; allow ten over your own line. The old server closes ("back shortly"), a
  last backup goes over, the new server opens, the nameservers follow it. Customers' own domains, websites and email aren't affected.
- **The nameservers** move first. The old ones go on answering, with every change, until the last resolver has the new addresses.
- **Nothing is lost on the way:** passwords, `APP_KEY`, the DNSSEC key (so the DS record at the registry stays right), the certificates,
  stored files and the push history all come over, and production gets back the very release it ran. New on purpose: node's EPP keys,
  the tunnel's keys, and the key for SFTP storage if the backups go there.
- **You can go on working meanwhile.** Orders, settings and updates on the old server are all in the last backup, and a newer version
  that was installed there gets built on the new server before the old one closes.
- **Afterwards** leave the old servers on for a week, then run `./northname retire`: it wipes the databases, keys and passwords. Only
  then cancel them at the provider.

`infra/hosts.conf` holds the shop's name, domain and country, and every address. While a server is being replaced it has two: the one in
use and the *spare* (the new one before the switch, the old one after it). Nothing else has an address in it.

## 5. Going back

- **Before "Close the old server"** nothing has changed for visitors. Stop with `q`.
- **From "Close the old server" on,** `b` at any failed step reopens the old server as it was. After you stopped with `q`, run
  `./northname` again and answer `b`.
- **After the new server has been open,** going back loses what customers did there. Fix it on the new server instead.

**To do without a service box again:** in `infra/hosts.conf`, move its two addresses from `BOX_V4` and `BOX_V6` to `BOX_SPARE_V4` and
`BOX_SPARE_V6`, and run `./northname retire`. It wipes the box, takes its names out of the DNS and closes its port on `server`. Customers'
forwarded names and parked pages stop with it, and their records leave the zones within five minutes; the forwards themselves are kept,
and work again once there is a box. **A box at another address** needs nothing by hand either: every zone on your DNS follows it. Only
customers whose DNS is elsewhere have to change the records they copied (Admin → DNS → Web forwarding lists the names).

**Forwarded email needs more care, because it is lost while nobody takes it.** Customers' zones keep an MX record that names `mx1.`
under the shop's domain. A box at another address changes nothing for them. Without any box their senders' messages come back within
minutes, so write to the owners of the domains in Admin → DNS → Email forwarding first. The shop's own domain takes no email then
either: `05-powerdns-primary.sh` says so in the DNS.

By hand, if the program itself can't: `./northname run 24-go-live.sh server` opens the server that `hosts.conf` calls `SERVER_V4`. It
refuses while another one is open.

## 6. Your computer is lost

The servers don't notice. If the program ran on the server itself, everything is still there. Otherwise, on the new computer:

1. Put your SSH key there (from your own offline copy). Without the key, use the provider's console to put a new public key into
   `/root/.ssh/authorized_keys` on every server.
2. Get the project again (README), and the one file that only your installation has:

```bash
ssh root@ADDRESS "cat /srv/northname/source/project/infra/hosts.conf" > infra/hosts.conf
```

Every installation, update and push has kept a copy of the project on `server`, in `/srv/northname/source`: also your own changes, if you
have made any.

## 7. Everything is lost

You need the **recovery kit** (the repository password and where the storage is), a login to the storage account and your SSH key.

Get a server for each role, and the project on the first of them (README). Then `./northname restore`. It asks for the shop's name, domain and
country, which have to be what they were; for the servers; and for the **off-site storage** with the backup.

Without this program the backup can be read on any computer with [restic](https://restic.net):

```bash
export RESTIC_REPOSITORY='s3:https://<endpoint>/<bucket>'
export AWS_ACCESS_KEY_ID='<key id>' AWS_SECRET_ACCESS_KEY='<secret>'
restic restore latest --target northname
git clone northname/var/backups/northname/collect/source-history.bundle northname-files
```

restic asks for the password. `northname-files` has `project`, `web` and `epp-worker`: put the last two inside `project`, and that is the
project as it was last installed, `infra/hosts.conf` included.

The off-site backup leaves out node's EPP keys and the EPP password on purpose; § 3 covers both.

## 8. Off-site backups

Until an installation has storage of its own, the only backups are those you make with `./northname backup`. The storage must be outside
the servers' provider. It takes little: a few MB for a new shop.

**With SFTP storage,** in the admin under Settings > Backups (or with `./northname storage`, which asks the same):

1. **Show the server's SFTP key** and add that line to the storage account's SSH keys. The server never uses a password.
2. Fill in the host, port and username (`user@domain` is fine). **SFTP path** is a folder in the account's own home folder, such as
   `northname`. With a slash in front it would start at the top of the storage server's disk, where most accounts may not write.
3. **SFTP server host key:** the line `ssh-keyscan -p PORT HOST` prints. Compare its fingerprint with the provider's.
4. Fill in a long repository password and save. Then show the recovery kit, save it offline and confirm it.
5. **Test connection.** Once it passes, switch **Backups enabled** on and save: the first backup starts within five minutes and the test
   restore follows. Both are listed under System > Backups.

**With Amazon S3,** if you have an account there anyway, for sending email:

1. **S3 > Create bucket,** in a region near you. Leave "Block all public access" on and turn **Bucket Versioning** on.
2. **The bucket > Management > Create lifecycle rule:** the whole bucket, *Permanently delete noncurrent versions* after 30 days, and
   *Delete expired object delete markers*. A thief with the server's key could then delete backups, but not beyond recovery for 30 days.
3. **IAM > Policies > Create policy > JSON,** with your bucket's name in both places:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    { "Effect": "Allow", "Action": ["s3:ListBucket", "s3:GetBucketLocation"], "Resource": "arn:aws:s3:::BUCKET" },
    { "Effect": "Allow", "Action": ["s3:GetObject", "s3:PutObject", "s3:DeleteObject"], "Resource": "arn:aws:s3:::BUCKET/*" }
  ]
}
```

4. **IAM > Users > Create user** `northname-backup`, without console access, with that policy attached directly. Then **Security
   credentials > Create access key** ("Application running outside AWS"). The secret is shown once.
5. **Run `./northname storage`:** the endpoint of your region (`https://s3.eu-north-1.amazonaws.com` for Stockholm), the bucket, the two
   keys, and an empty password so it makes a strong one. It tests the storage at once.
6. **In the admin,** Settings > Backups: show the recovery kit, save it offline, confirm it, switch backups on. System > Backups >
   **Back up now** makes the first one.

From then on it runs every night at 03:30 UTC. Once a month the latest backup is restored into scratch databases to prove that it works,
and a failure is emailed to Settings > Email > "Monitoring alerts to", once that is filled in.

A copy on your own computer now and then (`./northname backup`) is still worth it: a second copy, at another place, that needs no storage
account.

## 9. Rehearsing

`infra/scripts/28-rehearsal.sh` puts `northname-rehearsal` on `server`. It makes throwaway hosts on a private network there, for trying all
of this without renting anything:

- `northname-rehearsal up` makes the hosts and prints a hosts file for them, `northname-rehearsal known` their host keys. Save both, and set
  `NORTHNAME_HOSTS_FILE` and `NORTHNAME_KNOWN_HOSTS` to their full paths; `./northname` then works on those hosts only.
- `northname-rehearsal plug server node ns1 ns2` lets them reach the internet for packages.
- `northname-rehearsal up storage` adds an S3 storage to try the backups with. It prints what to enter.
- `northname-rehearsal up box outside` adds a host for a service box, and one that plays the world around it: a test certificate authority
  and a mail server that keeps what it gets. § 11 says how to use them.
- `northname-rehearsal down` deletes everything again, `northname-rehearsal down ns1` only that host. It is the way to a fresh one: `up`
  makes it anew.

A copy that got a backup holds the real credentials, so the program cuts the rehearsal off from the internet before it opens one, and `plug`
refuses a host that is live. Offline, every lookup of an outside name takes half a minute: the checks are slower than they will be, and say
that the registry has no addresses. A demo or an empty shop has nothing that could do harm outside, and stays online.

Answers can come from a file, one a line: `./northname restore --answers <file>`. Rehearse after changing `northname`, `infra/*.sh` or the scripts
they run; `bash infra/test.sh` tries what can be tried without any server, in a second.

**As a recovery drill,** twice a year and with your own recovery kit: `drills.md` has the steps. At its end the program asks what was learned, and
writes the rehearsal down in Admin → System → Drills of the shop in use. It does the same after a recovery for real.

## 10. The scripts behind it

Each runs on its own too: `./northname run <script> <host>`. The hosts are `server`, `node`, `ns1`, `ns2`, `box`, and `-spare` for one being
replaced.

| Script | Does |
|---|---|
| `00-check` | Whether a host is fit for its role. Changes nothing |
| `01`, `02`, `03`, `09`, `12` | The base of every host: updates, SSH with keys only, firewall, faults of providers |
| `04`, `05`, `10`, `13`, `18`, `21`, `22` | server: the app stack, DNS, deploys, node API, country data, DNS hosting, backups |
| `06` | ns1, ns2: every zone from the server in use. Run it again when server has moved |
| `07`, `08`, `14` | The tunnel, the EPP worker, the EPP client keys |
| `15`, `16` | box: web, certificates, mail and email forwarding; its own tunnel to server, and the API behind it |
| `11` | Certificates, only when they are missing or about to expire |
| `17` | A browser for the page checks of `./northname push`. Only for those who change the code |
| `19`, `20`, `27` | Collect a backup, restore one, fetch the off-site one |
| `23`, `24` | Close a server for a move, open one |
| `25-verify` | Whether a host does its job, inside and out. Changes nothing |
| `26-retire` | Wipes a server that has been replaced |

**node is kept apart on purpose** (Traficom's requirements): it holds the key to the .fi registry, it only ever calls server, and server has no
way into it. Running the program on server with a lent key opens that way for as long as it runs. Whoever takes the separation at its word
runs it from their own computer.

## 11. Trying a service box in a rehearsal

After `northname-rehearsal up server node ns1 ns2 box outside`, take `BOX_V4` and `BOX_V6` out of the hosts file it prints: the box comes later,
as in life. Then `./northname install` and, when that is done, `./northname add box` with its address, `10.99.0.14`. **Not beside a copy of the real
shop:** the box needs the internet for its packages, and would then use the copy's login to your mail server.

The host `outside` stands for the rest of the world:

- **A certificate authority** (Pebble), named by `ACME_CA` in the hosts file. It looks names up at the rehearsal's ns1, and so must the box:
  `echo "nameserver 127.0.0.1" > /etc/resolv.conf` there, and restart `postfix`. Its own resolver asks ns1 for the shop's domain and the world
  for everything else. Without this the box sees the real shop.
- **An outgoing mail server** on port 587, user and password `rehearsal`, that keeps what it gets in `/var/mail/outside`. Give it a name on the
  rehearsal's server (`pdnsutil replace-rrset <domain> relay A 300 10.99.0.31`), because its certificate is for `relay.` and the shop's domain,
  and enter that in Settings → Email, with `@example.org` under "Deliver only to".
- **What the box sees of the shop:** with an address under "Monitoring alerts to" (`ops@example.org`) it looks every five minutes, as long as
  it is online (`northname-rehearsal plug box`). Stop nginx on the rehearsal's server, wait ten minutes, and the alert is in `/var/mail/outside`.
- **Any other mail server:** `swaks --server 10.99.0.14 --from … --to …` writes to the box from there. To forward something, give a domain an
  address in the app, and confirm its mailbox with the link in the mail log's email or in the database.

## 12. Updating

`./northname update` in a folder that was made with `git clone`:

1. It fetches the published versions, shows what `CHANGELOG.md` says since yours, and asks.
2. **Every server** runs those scripts again that have changed since they last ran there (`/etc/northname/ran` remembers).
3. **The app is built** on `server` and starts on staging. Then, if production runs the shop, there too; and node gets its worker.
4. It checks everything (`25-verify`).

**When a version doesn't work, it goes back by itself.** A version that changes the database closes the shop for those seconds: visitors get "back
shortly", the workers finish what they have, and a copy of the database is put aside. If a change fails, or the front page doesn't come up, the old
version returns with the old database, and since nobody could write anything in between, nothing is lost. The folder goes back to the old version
too. The copies stay in `/srv/northname/<environment>/before` for two weeks at most.

`./northname rollback production` is something else: one release back, days later perhaps, with the database as it is now.

**With changes of your own:** keep them in commits on a branch, merge the new version into it (`git merge v1.2.3`), and install the result with
`./northname update --here`. `./northname push web "what changed"` runs all the tests on the server first and stops at staging; `./northname promote`
takes staging's release to production.
