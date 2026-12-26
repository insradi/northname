<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="web/public/brand/logo-horizontal-dark.svg">
    <img src="web/public/brand/logo-horizontal.svg" alt="Northname" width="300">
  </picture>
</p>

<h3 align="center">Run your own domain registrar.</h3>

<p align="center">
  The shop, your customers' own pages, your admin, the nameservers and the connections to the registries:<br>
  one piece of software, on servers that are yours.
</p>

<p align="center">
  <a href="https://github.com/insradi/northname/actions/workflows/checks.yml"><img src="https://github.com/insradi/northname/actions/workflows/checks.yml/badge.svg" alt="Checks"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/licence-MIT-1f5c8b" alt="MIT licence"></a>
  <img src="https://img.shields.io/badge/PHP-8.4-1f5c8b" alt="PHP 8.4">
  <img src="https://img.shields.io/badge/Laravel-13-1f5c8b" alt="Laravel 13">
  <img src="https://img.shields.io/badge/runs%20on-Debian%2013-1f5c8b" alt="Runs on Debian 13">
</p>

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/search-dark.webp">
    <img src="docs/screenshots/search-light.webp" alt="The shop's front page: a name typed into the search, and the endings it is free under with their prices for the first year and the next" width="100%">
  </picture>
</p>

Somebody types a name, sees where it is free and what it costs, this year and the next, and buys it. Northname does everything that has to
happen then: it takes the payment, registers the domain, writes the invoice, answers for the domain on your nameservers, watches over it,
renews it in time, and tells the owner before anything can go wrong.

There is nothing to plug together. Billing, DNS, support, fraud checks, backups and monitoring are parts of it, made for each other. It speaks
English, Finnish and Swedish. One command installs it, and a demo to look around in is ready in a quarter of an hour.

## What it does

**For your customers**

- **Find and order domains,** many at once, with every price said beforehand: the first year, the years after, moving here, getting an expired one back
- **Keep them:** automatic renewal from account credit, reminders that stop when they should, and an email the minute a name they watch becomes free
- **DNS hosting** with DNSSEC at the press of a button, 55 ready-made services from Google Workspace to Shopify, a history of every change, and undo
- **Web and email forwarding,** parked pages, "this domain is for sale"
- **A health check** for each domain, in plain words: nameservers, DNSSEC, certificates, SPF and DMARC
- **Safety:** two-factor sign-in, a warning when somebody asks for a transfer code, and changes that can be made to wait a day for the owner's word
- **An API** with webhooks and its own documentation, several people in one account, moving domains to somebody else, WHOIS privacy

**For you**

- **An admin** that shows first what waits for a person, with roles for support, finance and those who only look
- **Money:** PayPal, bitcoin through your own [BTCPay Server](https://btcpayserver.org/), bank transfers matched from the statement, account credit, refunds, promo codes,
  gap-free invoices, EU VAT with reverse charge and OSS, e-invoices
- **Registries:** [Dynadot](https://www.dynadot.com/) and [OVH](https://www.ovhcloud.com/) as wholesalers for some 700 endings; .fi directly if you are a registrar at Traficom,
  so far in its test registry only ([where it stands](#where-it-stands)); .ax by hand
- **Fewer surprises:** a nightly comparison with every registry, fraud checks before a paid order goes out, abuse reports with their deadlines
- **Backups** off site that restore themselves once a month to see whether they work, and monitoring that looks from outside too and tells you when a customer runs into an error
- **The rules:** personal data that goes when its time is up, a customer's data in one file, a list of [what a registrar has to do](docs/compliance/obligations.md) and where it is done

<table>
  <tr>
    <td width="50%"><img src="docs/screenshots/domain.webp" alt="A domain's page: its record at the registry, and the health check"></td>
    <td width="50%"><img src="docs/screenshots/dns.webp" alt="A domain's DNS records, with DNSSEC on"></td>
  </tr>
  <tr>
    <td align="center"><sub>A customer's domain, and whether it is well</sub></td>
    <td align="center"><sub>Its DNS</sub></td>
  </tr>
  <tr>
    <td><img src="docs/screenshots/templates.webp" alt="Services whose DNS records are set up in one go"></td>
    <td><img src="docs/screenshots/developers.webp" alt="The API's documentation"></td>
  </tr>
  <tr>
    <td align="center"><sub>Services that set themselves up</sub></td>
    <td align="center"><sub>The API's own documentation</sub></td>
  </tr>
  <tr>
    <td><img src="docs/screenshots/admin.webp" alt="The admin's dashboard: what waits for a person, billing, and today"></td>
    <td><img src="docs/screenshots/admin-orders.webp" alt="The orders in the admin"></td>
  </tr>
  <tr>
    <td align="center"><sub>Your side of it: what waits for you, and how today goes</sub></td>
    <td align="center"><sub>Orders</sub></td>
  </tr>
  <tr>
    <td colspan="2"><img src="docs/screenshots/phones.webp" alt="Three phones: the search in dark colours, the list of domains, and a health check"></td>
  </tr>
  <tr>
    <td colspan="2" align="center"><sub>Everything works on a phone, and in the dark</sub></td>
  </tr>
</table>

<sub>From a demo: names, orders and prices are made up.</sub>

## Where it stands

**Everything described here is built, and nobody has run a business on it yet.** Two thousand tests and a real browser go over every change.

- **Tried for real:** at Traficom's test registry and in Dynadot's sandbox: registering and renewing, changing nameservers, holders, DNSSEC and locks,
  transfer codes. With real domains: nameservers, DNSSEC, certificates, web and email forwarding. On bare servers: installing, updating, moving,
  restoring.
- **Not yet:** a payment through PayPal or BTCPay Server, which are connected and tested against stand-ins only; an order at OVH; and a transfer from
  another registrar, which no test registry can finish. Try each with something small of your own before a customer does.
- **.fi can't be sold for real yet.** Everything about it works in Traficom's test registry, but nobody has confirmed the address of the real one with
  Traficom so far, and the worker refuses to guess it. If you are a registrar there, this is where you can help most.
- **Dynadot calls the API that Northname uses its old one.** It will be switched off some day, and Dynadot hasn't said when; the new one is still being tried
  out there. The move to it will come as an ordinary update.

If you are the first: begin small, and tell us how it goes.

**The software doesn't make you a registrar.** You need an account at a wholesaler such as Dynadot or OVH, or your own contract with a registry, and to
know the rules of your country. The legal texts are drafts for a seller in Finland that no lawyer has checked, and every page of them says so
until you have had it done.

## Try it

You need one new server with **Debian 13**: a virtual machine (KVM) from any provider, with 2 processors, 4 GB of memory and 30 GB of disk, that lets
you in as root with an SSH key. No domain, no contract and no account anywhere. It should be an empty one, because the installer takes the whole
machine.

Log in to it and run:

```bash
apt update && apt install -y git
git clone https://github.com/insradi/northname.git /opt/northname
/opt/northname/northname install
```

Choose **1, a demo**, and answer the few questions. A quarter of an hour later it tells you where the shop is, with a user name and a password that
keep strangers out, and gives you a link for your sign-in to the admin.

In a demo the registry, the payments and the emails are made up, and every page says so. Everything else is the real thing: buy a domain, pay
with the test payment, read the emails the shop would have sent, and see the order in the admin. The page "What you can try" has more.

Have you seen enough? Delete the server. Do you want to go on? `northname demo off` empties it, and it becomes your shop.

## A shop of your own

The same commands, and **2, a shop of your own**. What you need besides:

| What you need | Where it comes from |
|---|---|
| A domain for the shop | registered anywhere |
| Somebody who sells you domains | an account at Dynadot or OVH, or your own contract with a registry |
| A way to get paid | PayPal, BTCPay Server or a bank account |
| An outgoing mail server | any that speaks SMTP |
| Storage for backups | S3 or SFTP, at another provider than your servers |

All of that is entered in the admin, under Settings, once the shop runs. Nothing is sold until you say so: a new shop has no endings on sale. One
button fetches Dynadot's (Catalogue → Endings), and none has a price before you set your markup. New versions are tried on a copy of the shop (`staging.`
under your domain) before customers get them. It is called whatever you like, with your colours, languages and texts:
[docs/make-it-yours.md](docs/make-it-yours.md).

One server is enough to begin with. More can come at any time, and each can move to another provider with one command:

```mermaid
flowchart LR
  people((Customers)) --> server
  you((You)) --> server
  server["<b>server</b><br/>shop, client area, admin, API"]
  server -.-> ns["<b>ns1, ns2</b><br/>your own nameservers"]
  server -.- box["<b>box</b><br/>web and email forwarding"]
  node["<b>node</b><br/>the .fi worker"] -.-> server
  server --> sellers[("Dynadot, OVH")]
  server --> money[("PayPal, BTCPay, bank")]
  node --> fi[("Traficom, .fi")]
```

| Command | What it adds | What for |
|---|---|---|
| `northname add ns1` | two nameservers of your own | DNS hosting |
| `northname add box` | a small server for web forwarding and incoming mail | forwarding, parked pages, answers to support by email |
| `northname add node` | a server that talks to Traficom | registrars of .fi (its test registry for now) |

## Updating

```bash
northname update
```

It fetches the newest version, shows what is new in it, and asks. Then it builds it on your server and tries it on staging first. If a change to the
database fails, or the front page doesn't come up, everything goes back by itself, the database included, and your shop runs on with the version it
had.

`northname help` lists everything else: checking that everything works, moving to another provider, backups and putting them back. Stop it whenever you
like; the next `northname` goes on where it was.

**From your own computer.** `./northname` also runs on Linux, a Mac, or Windows with WSL, and then reaches your servers over ssh with your own key. That
suits an installation with several servers. On Windows without WSL, `.\northname.ps1` takes the same words.

## Documents

| Document | What is in it |
|---|---|
| [make-it-yours.md](docs/make-it-yours.md) | Name, colours, languages, texts, endings |
| [runbooks](docs/runbooks) | Moving, monitoring, incidents, recovery, withdrawals, and the other things that come up |
| [compliance](docs/compliance) | What a registrar has to do, and templates for the papers it needs |
| [internals.md](docs/internals.md) | How every part works, for whoever changes it |
| [extending.md](docs/extending.md) | Adding a registry, a payment method, a language |
| [node-protocol.md](docs/node-protocol.md) | How the .fi worker talks to the app, and what Traficom's EPP does differently (§ 6) |
| [security-review.md](docs/security-review.md) | What was looked at, what was found, and what is accepted and why |
| [CHANGELOG.md](CHANGELOG.md) | What changed in each version |

## Taking part

Reports, corrections, translations, registries and payment methods are welcome: [CONTRIBUTING.md](CONTRIBUTING.md). Found a hole? Please tell in private first:
[SECURITY.md](SECURITY.md).

Northname was written with [Claude Code](https://claude.com/product/claude-code): one person decided what it should do and how it should treat people, and a program
wrote the code. That is why there are so many tests, and why the notes on how things work are so thorough.

## Licence

[MIT](LICENSE): use it, change it, earn money with it. The two typefaces in `web/resources/brand/fonts` are under the
[SIL Open Font License](web/resources/brand/fonts/OFL.txt). Fraud checks use the [IP to Country Lite database by DB-IP](https://db-ip.com), which each installation
fetches for itself (CC BY 4.0). Built with Laravel, Filament, Livewire, PowerDNS, MariaDB, Redis, nginx, Postfix and Rspamd, whose authors deserve the thanks.
