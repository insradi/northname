---
title: How to set up email on your domain
summary: An address of your own takes three things: somewhere for the mail to go, the right records in the DNS, and a check that all is well.
---

## Decide where your email goes {#where}

A domain by itself has no mailboxes. These are the usual ways to get some:

- **A mailbox service,** such as Google Workspace or Microsoft 365. You pay the service for each mailbox, and read and write with your own address.
- **Your web host.** Many of them include mailboxes with the website.
- :forwarding_choice
- **No email at all.** Then let the DNS say so. Otherwise others can write in the domain’s name, and nobody can tell.

## Put the records in the DNS {#records}

| Record | What it says |
|---|---|
| **MX** | Which servers take the domain’s email |
| **SPF** | Which servers may send email in its name |
| **DKIM** | The key to the signature on each message |
| **DMARC** | What to do with a message that fails the checks, and where to send reports |

If the domain is on our nameservers, open its DNS page in your account and pick your service. We put in all the records it needs, show you first what changes, and you can take it back. These are the services we know:

[[mail-services]]

For any other service, enter the records it gives you one by one. If the domain is on somebody else’s nameservers, they go in there.

:forwarding_steps

## SPF: the usual mistakes {#spf}

- **Two records.** There may be only one, and with two both are ignored. If you use two services, put both into the same record: `v=spf1 include:_spf.google.com include:sendgrid.net ~all`.
- **Too many services.** The record may cost its reader only ten lookups in the DNS, and each service takes one or more. Take out those you no longer use.
- **An open end.** The record should end in `~all` or `-all`. With `+all` anybody may send in your name.

## DMARC: one step at a time {#dmarc}

1. Start by only watching: `v=DMARC1; p=none; rua=mailto:reports@example.com`. You get reports of who sends in your name, and nothing is refused.
2. Read them for a few weeks. If a service of yours fails the checks, put its SPF or DKIM right.
3. Change `none` to `quarantine`, and forgeries go to spam.
4. When all is well, change it to `reject`, and they are refused.

## Check it {#check}

- The [SPF and DMARC check](route:tools.email) reads the records and says what is missing or wrong.
- Send a message to a mailbox somewhere else and look at its details. In Gmail that is “Show original”, and it should say PASS for SPF, DKIM and DMARC.
- Changed something and see no difference? Others may still remember the old record, for an hour or two as a rule and at most for a few days.
