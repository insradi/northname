# Runbook: practising a recovery

A backup nobody has restored from is a hope. Practise twice a year; the shop reminds you in Admin → Our renewals, half a
year after the last time. Allow an afternoon for the first one and an hour for the others, most of it waiting.

What runs by itself is no substitute: once a month the server restores its latest backup into scratch databases and compares
them. That proves the backup is whole. It doesn't prove that **you** can bring the shop back, with the passwords you have, on
a day when the server is gone.

## 1. The drill

### First: open the recovery kit

Before anything else, and without looking anything up on the server. You need, from the places where you keep them:

- [ ] the kit itself: the backup's password, where the storage is, `APP_KEY`
- [ ] a login to the storage account
- [ ] your SSH key and its passphrase
- [ ] the logins of the registries and of the servers' provider, with their second factors
- [ ] this project, on a computer that isn't the one you always use

**If something is missing or no longer right, that is the most important thing you can find today.** Put it right before you go
on.

### Then: rebuild the shop on throwaway hosts

It costs nothing and touches nothing: the hosts are containers on `server`, on a private network, and they are cut off from the
internet before the copy of the shop starts to work.

1. Install the tool and make the hosts, those your shop has (about three minutes):

```bash
./northname run 28-rehearsal.sh server
```

```bash
ssh root@SERVER "northname-rehearsal up server node ns1 ns2; northname-rehearsal plug server node ns1 ns2"
```

2. Save what `up` has printed, from `SHOP_NAME=` on, as a file, and the hosts' keys as another. Then tell the program to use them,
   in this window only:

```bash
ssh root@SERVER "northname-rehearsal known" > /full/path/to/rehearsal-known
export NORTHNAME_HOSTS_FILE=/full/path/to/rehearsal.conf NORTHNAME_KNOWN_HOSTS=/full/path/to/rehearsal-known
```

   In PowerShell: `$env:NORTHNAME_HOSTS_FILE = 'C:\full\path\to\rehearsal.conf'`, the other one the same way, and
   `.\northname.ps1` below.

3. Rebuild:

```bash
./northname restore
```

   Answer "still running" with **n** and press Enter for the addresses. Take the backup from **off-site storage** and type in
   what your recovery kit says: that is the drill. (A folder made by `./northname backup` works too, and proves less.) For SFTP
   storage it shows a key: add that to the storage account for today, and take it out again afterwards. Then watch. It stops
   where you would have to act at a registry; press Enter there.

4. Look at the end of it. Every host has to say "does its job". Two things are right in a rehearsal and would be wrong in
   life: the registry still names your real nameservers, and nothing outside answers.

5. It asks what was learned and writes the drill down in Admin → System → Drills, with how long it took.

6. Throw the hosts away. They hold a copy of everything:

```bash
ssh root@SERVER "northname-rehearsal down"
```

   and close the window, so that no tool works on them again.

**The service box isn't part of it.** It holds nothing of its own: a new one fills itself from the shop. Practise it on an empty
installation (`migration.md` § 11), never beside a copy of the real one: with the internet and the real login to your mail server
it would write to the people who get your alerts.

### Last: see that you would be told

`monitoring.md` § 4: a test alert from the shop, and one from whoever looks from outside. Ask the others on the list whether
they got it.

## 2. Questions to talk through

One of them each time, with whoever would be there on the day. Ten minutes; write down what nobody knew (Admin → System →
Drills → "Record a drill" → "Talked through").

1. The servers' provider closes your account tonight. What do customers notice, and when? In what order do you act?
2. The backup storage is gone too. What do you still have, and how old is it?
3. You are in hospital for a month. Who notices? What can they do with what they have? (`continuity.md` §§ 1 to 3)
4. Your email provider suspends you. How do customers hear about expiring domains, and how do you hear about anything?
5. Somebody has read the server's secrets. What do you replace, in what order, and whom do you have to tell within 24 hours?
   (`incidents.md`)
6. The registry refuses your logins on a Friday evening, and forty domains expire on Sunday.
7. A customer says that somebody has moved their domain away. (`account-recovery.md`, `incidents.md` § 3)
8. You want to stop in three months. What is the first thing you do? (`continuity.md` § 5)

## 3. The record

Admin → System → Drills keeps every one: the day, what was done, how it went, how long it took, and what has to change. The
authorities can ask how you test your backups and your plans; this is the answer. Nothing in it can be changed afterwards, so
a mistake is corrected with another entry.

**What has to change is the point.** Do it, or write down who does and by when. A recovery for real belongs there too;
`./northname restore` writes it down by itself.

## 4. After changing the tools

Whoever changes `northname`, `infra/*.sh`, the scripts they run, or `web/service-box` rehearses before anybody needs them. For that
the answers can come from a file, one a line: `./northname restore --answers <file>`.
