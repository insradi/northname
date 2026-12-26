# Runbook: monitoring, and looking at the shop from outside

Three things watch the shop. Set up all three; the second takes ten minutes.

| Who watches | What it sees | Who hears of it |
|---|---|---|
| **The shop itself,** every five minutes (Admin → System → Monitoring) | Backups, disk, services, websites, errors people run into, nameservers, certificates, the tunnel and node, the queue, scheduled work, email, prices, security problems in the packages | By email: the addresses in Settings → Email → "Monitoring alerts to". In the admin: owners |
| **Somebody outside,** every five minutes | Whether the shop is there at all, seen from the internet, and whether the first one is alive | Whoever you enter there (§ 1) |
| **The admin,** about work that waits: an order to check, a request to answer, a balance running out | Everything that shows under the bell | Each staff member at their own address, unless they had seen it within five minutes. Settings → Email switches it off for all, Security → Staff for one |

The first can't report its own end: a server that is gone sends no email. That is what the second is for, and the two watch
each other. When nobody has looked from outside for half an hour, the shop tells you.

## 1. Somebody outside

One of these is enough. Two at different places are better.

### The service box does it by itself

A shop with a service box needs nothing more, as soon as Settings → Email has an SMTP connection and somebody under
"Monitoring alerts to". The box then looks every five minutes and writes to the same people through the same mail server.
If the box runs at the same provider as the shop, add one of the others: a provider can be down as a whole.

### Another Linux machine of yours

A Raspberry Pi at home will do. It needs `curl` and `dig` (Debian, Ubuntu: `apt install curl bind9-dnsutils`).

1. In the admin: System → Monitoring → **From outside** → "Look from another machine". Give it a name, such as `home`.
2. Copy `web/outside/watch.sh` from the project to that machine, and the settings the admin shows into `watch.conf` beside
   it. `chmod 600 watch.conf`: it can hold a password.
3. Fill in how it tells you (below), and try it:

```
bash watch.sh check watch.conf     # looks once and prints what it sees
bash watch.sh test watch.conf      # sends a test message
```

4. Let cron run it (`crontab -e`):

```
*/5 * * * * bash /home/me/watch.sh run /home/me/watch.conf
```

It tells you once something has been wrong for ten minutes, again every six hours, and when it works again. While that
machine is offline itself, it blames nobody.

### An uptime service

Enter these there. Take the last address from the admin ("Look from another machine", with a name such as `uptime`): the
part after `watch=` is a signature, and without it the shop can't tell who looked.

| Look at | Right is |
|---|---|
| `https://<domain>/en`, the front page | 200 |
| `https://<domain>/up`, the app and its database | 200 |
| `https://<domain>/payments/webhooks/paypal`, `/payments/webhooks/btcpay` and `/mail/webhooks/ses`, opened with GET | 405. Anything else, and payments or bounces may not reach the shop |
| `ns1.<domain>` and `ns2.<domain>`, each at its IPv4 and IPv6 address, over UDP and TCP: the SOA record of your domain | An answer with the flag `aa` |
| The SOA record of your domain, from a resolver that checks DNSSEC | An answer with the flag `ad`. SERVFAIL means broken signatures |
| `https://<domain>/up/monitoring?watch=…` | 200. 503 means that the shop's own monitoring has stopped or can't reach you; the text says why |

## 2. The settings of watch.sh

One `NAME=value` a line. What can be there several times is marked with *.

| Name | What it is |
|---|---|
| `SHOP`, `WATCHER` | What the messages call the shop, and the machine that looks |
| `PAGE` * | An address, a space, and the status it has to answer with |
| `ZONE`, `NAMESERVER` * | Your domain; a nameserver's name and its addresses |
| `DNSSEC` | `yes`: the signatures of `ZONE` have to hold. A domain that never had a DS record isn't reported |
| `RESOLVER` * | Who is asked about DNSSEC. Without any: 9.9.9.9 and 1.1.1.1 |
| `MAIL_TO` *, `MAIL_FROM`, `SMTP`, `SMTP_USER`, `SMTP_PASSWORD` | Whom it writes to and through which mail server: `smtp://host:587` (STARTTLS) or `smtps://host:465` |
| `PUSH` * | An address that takes a text in a POST. With [ntfy](https://ntfy.sh): `https://ntfy.sh/` and a topic nobody can guess, which you subscribe to in its app |
| `AFTER_MINUTES`, `REMIND_HOURS` | When it tells you first (10), and again (6) |
| `CONTROL` | A page elsewhere that is always there. It is opened only when no page of the shop answers, to tell whether this machine is offline |

**Use another mail provider than the shop, or push messages as well.** If the shop's provider suspends your account, its
alerts stop, and so would these.

## 3. What a message means

| It says | Look at |
|---|---|
| No page answers, and the nameservers do | The server: the provider's panel first. Not coming back: `migration.md` |
| Nothing answers, nameservers included | The provider as a whole. Its status page, then `continuity.md` § 3 |
| A page answers 503 | A server closed for a move, or an app that doesn't start: `journalctl -u php8.4-fpm`, and the app's own log for the day in `/srv/northname/<env>/shared/storage/logs` |
| A webhook doesn't answer 405 | nginx's configuration: run `04-app-stack.sh` again |
| "Monitoring stopped" | The scheduler: `systemctl status northname-schedule@production.timer`. With it stop renewals, reminders and backups |
| "Monitoring runs, but …" | Email: Settings → Email → Test connection |
| One nameserver doesn't answer | `systemctl status pdns` on it. The other one carries on alone; replace the dead one with `./northname move ns1` (or `ns2`) |
| Only IPv6 fails | The provider's IPv6 gateway (`infra/scripts/09-ipv6-gateway.sh`) |
| DNSSEC: the signatures don't hold | Urgent: many can't open the domain. `delv <domain> SOA` says what is wrong. Don't remove the DS record in a hurry (`incidents.md` § 3) |
| "Nobody has looked from outside" (from the shop) | The machine that looks: its cron, its network. One you no longer use: "Stop expecting a machine" |
| "The app itself is failing: somebody ran into an error" (from the shop) | A page, a button or a program's call that ended in an error, or work in the background that was given up. The message says where, what kind, how often and when; what was typed stays out of it. The app's log for that day has the rest (`/srv/northname/<env>/shared/storage/logs`). It is a mistake in the software: one of yours if you have changed something there, else please [report it](https://github.com/insradi/northname/issues), without your customers' details. "Fine again" a day later only means that nobody has run into it since |
| "Not done as it should" (from the shop) | A scheduled command that breaks. The app's log for that day has the reason (`/srv/northname/<env>/shared/storage/logs`); by hand: `php artisan <command>` |
| "A security problem has been published in …" (from the shop) | Update the packages and push. What you can't update yet, accept with the reason in `composer.json` (`config.audit.ignore`) |

## 4. See that it works

Twice a year, with the recovery drill (`drills.md`):

- **The shop's alerts:** System → Monitoring → "Send a test alert".
- **The one outside:** `bash watch.sh test watch.conf`. On the service box: `systemctl start northname-watch` looks at once,
  `journalctl -u northname-watch` shows what it said.
- **For real:** add a line to `watch.conf` for a page you control, stop that page, and wait ten minutes.

## 5. What nobody watches

- **The disks of node and the nameservers.** They hold almost nothing that grows. `./northname check` shows how full each
  one is.
- **Whether email arrives,** as opposed to leaves. Admin → Email shows what the provider reports back.

A person still has to look at these:

| How often | What |
|---|---|
| Every week | Admin → the dashboard, and the warnings in System → Monitoring: they aren't emailed |
| Every month | `./northname check`: every host, inside and out, disks included. Kernel updates wait for a restart (`needrestart`, or the file `/var/run/reboot-required`) |
| Every half year | The recovery drill (`drills.md`). Our renewals reminds you |
| Every year | The records in the built-in DNS templates (`web/resources/dns-templates`): each file has the day somebody last compared it with the service's own instructions (`checked`). The terms of the blocklists and of the registries' public records (`docs/make-it-yours.md` §§ 5 and 6). The risk register (`docs/compliance/information-security.md` § 9) |
