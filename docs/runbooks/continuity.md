# Runbook: keeping the shop alive, and closing it properly

People's websites and email hang on their domains. They keep working only as long as somebody renews them, and that has to go
on when you can't. This runbook is for whoever runs the shop, for whoever stands in for them, and for the day it closes.

Fill in § 1 **before the first customer**. Everything else is for reading once now, and again when it is needed.

## 1. Who may act, and with what

Most small shops hang on one person. Find a second one, who needs no technical knowledge, only the will to open an envelope and
make phone calls. Better still: another registrar, with whom you agree that each of you takes over the other's customers.

**Write one sheet of paper** and keep it with the recovery kit, on paper, in a place your second person can get at. Don't keep it
in this file: the project may be public.

- [ ] Who may act for the shop, and how to reach them. Whether they may sign for the company, and what the bank needs
- [ ] Where the recovery kit is: the backup's password, where the storage is, `APP_KEY` (Admin → Settings → Backups → "Show
      recovery kit")
- [ ] Logins, with second factors and recovery codes: the servers' provider, the backup storage, each registry and reseller,
      the email provider, the payment providers, the bank, wherever the shop's own domain is registered
- [ ] The SSH key and its passphrase, and where a copy of this project is
- [ ] One admin account of the second person's own (Admin → Security → Staff; the role "owner" is what § 2 and § 4 need)
- [ ] Somebody technical who has agreed to help, and what they cost
- [ ] Your accountant, and where the books are

Test it with every recovery drill (`drills.md` § 1).

## 2. What goes on without you

| | Goes on by itself | Until |
|---|---|---|
| Renewals that customers pay from credit, reminders before a domain expires | Yes | Your prepaid balance at a registry is used up. Admin → Our renewals shows when that is |
| Websites, DNS, email forwarding of your customers | Yes | The servers aren't paid any more |
| Certificates, DNSSEC signatures, updates, backups | Yes | – |
| Orders paid by PayPal or bitcoin, or from credit | Yes | – |
| Orders paid by bank transfer | No: somebody has to import the bank's statement | |
| .ax registrations and renewals, and whatever a registry's API doesn't do | No: Admin → Registry → .ax tasks, and Registry operations | A customer can lose a domain over it |
| Orders held for a check, support, refunds | No | |
| Reports of abuse, requests from authorities | No, and some have a deadline of 24 hours | |

**Before you are away for more than a few days:**

- [ ] Our renewals: everything due while you are away is paid, prepaid balances reach a month further than you need
- [ ] Domains that somebody has to renew by hand (.ax) and expire while you are away: renewed now
- [ ] The second person knows, and can sign in
- [ ] "Monitoring alerts to" and the emails to staff reach somebody who is there
- [ ] Nobody there to answer at all? Stop new orders (§ 4), and write a notice that says until when

## 3. When you, or the servers, are suddenly gone

For whoever opens the envelope.

**In the first hours, change nothing.** As long as the servers run and are paid, customers notice nothing. Don't switch
anything off, and don't let a provider cancel anything.

1. Sign in to the admin at `https://<domain>/admin`, and see what the dashboard says needs somebody.
2. Read what customers and authorities have written: Support and Abuse. Answer that somebody is there.
3. Look at Admin → Our renewals: what has to be paid this month, in order of date. **The registries' prepaid balances and the
   servers come before everything else.**
4. Call the technical person if something doesn't work. If the servers are lost, `migration.md` brings the shop back at any
   provider from the backup, with the recovery kit, within hours.
5. Within a week or two, decide with the owner or their heirs: go on, hand the customers to another registrar, or close (§ 5).

If the shop itself can't be brought back, its customers still have their domains: they are registered to their holders at the
registries. What they need is somebody to tell them so. Their addresses are in the backup's database (the folder `databases` of a backup
made by hand, one gzipped SQL file for each environment; import it into any MariaDB):

```sql
SELECT DISTINCT users.email, users.locale FROM users
JOIN account_user ON account_user.user_id = users.id AND account_user.role = 'owner'
WHERE users.closed_at IS NULL AND users.is_staff = 0;
```

Tell them what § 5, step 6 says, from any mailbox you have.

## 4. Telling customers, and stopping new orders

**A notice** goes to every account's owners, once, each in their own language: Admin → Support → Notices. Only staff with the
role "owner" send one, with their authenticator code. There is a usual text for each kind; what stands in `{{two brackets}}` has
to be filled in. Send yourself a copy first. The list below the notice says which mailbox has it, and who couldn't be reached: try
those another way, by phone or at the holder's address.

| Kind | When |
|---|---|
| The shop closes down | At least 14 days before; § 5 says why more is better. It goes to holders who aren't customers, too |
| An authority has stopped our registrations | At once |
| The terms change | 30 days before (your own terms promise it) |
| Something free of charge ends | 30 days before |
| Maintenance | A few days before, when customers will notice it |
| A security incident | At once, to those it touches (`incidents.md` § 4) |

**On every page of the site,** a notice stands until the time you give it. That works while email doesn't.

**While the whole server is down,** none of this works. That is what the second person's own mailbox and the addresses in § 3 are
for.

**Stopping new orders:** Admin → Settings → Billing → "Take orders for new domains". Nobody can register a domain or move one to
you any more, and the site says so. What customers have is renewed, restored and changed as before.

## 5. Closing the shop

Take three months if you can. The law gives your customers two weeks at the least (in Finland § 165 of the Act on Electronic
Communications Services, for .fi and .ax; look up your own registry's rules), but a transfer alone takes up to a week, and
people are on holiday.

| | When | What |
|---|---|---|
| 1 | Three months before | **Stop new orders** (§ 4), promo codes and invitations. **Look for a registrar** that offers your customers a good way over |
| 2 | The same week | **Tell the registries:** Traficom by email to fi-domain-tech@traficom.fi, for .ax the Government of Åland, Dynadot, OVH. Ask Dynadot what it does with the customers of a reseller that ends: its agreement lets it take them over (4.1). Ask Traficom for what is left of a prepaid balance when all is over |
| 3 | The same week | **Write to every customer:** the notice "The shop closes down", with the day, and put it on the site until then. Whoever signs up later hears of it by itself |
| 4 | From then on | **Help them leave.** They unlock their domains and get the transfer codes themselves, and it costs them nothing. For what comes in writing: five working days for .fi and .ax, five days for the others (`holder-requests.md`) |
| 5 | Until the last day | **Go on renewing.** Nobody should lose a domain because they were moving it. One that expires within a month after the last day is better renewed before |
| 6 | One month and one week before | **Write again to those who are still here** (Admin → Registry → Domains shows whose domains are active): a notice to "Only the accounts that have these domains". Say what happens if they do nothing (below) |
| 7 | The last day | Close the shop's doors: switch the payment methods off. Pay **unused credit** back (Admin → Billing → Accounts → the account → "Pay out credit"), carry out open refunds |
| 8 | Three months longer, if you host DNS | **Keep the nameservers running,** and the service box if there is one. They cost little, and a zone that disappears takes a website and its email with it. Then see who is still there: `dig NS` for each domain |
| 9 | Then | **The books:** save every invoice, the yearly exports (Admin → Billing → Income) and a last backup, offline, for as long as your country's law says (in Finland six years, ten for the books themselves). Delete everything else; the privacy policy says what customers were promised |
| 10 | Then | Wipe the servers (`infra/scripts/26-retire.sh`) before you give them back. Close the accounts at the providers, the registries last. End the registrations with the authorities: the registrar's, the DNS service provider's, VAT |

**What becomes of a domain whose customer did nothing:**

- **.fi:** it stays registered to its holder until it expires. The holder can choose another registrar at any time, and if you no
  longer answer, that registrar can ask Traficom to send the holder the code. Unless somebody renews it, it is removed a month
  after it expired.
- **.ax:** the same; the registry is the Government of Åland's.
- **At Dynadot:** it stays registered at Dynadot, in your account there. Move it into an account of the holder's own (Dynadot
  calls that a push), or leave it to Dynadot if it takes your customers over. Don't close your account while anybody's domain is
  in it.
- **At OVH:** the same, with a change of contacts to the holder's own OVH account.

**Keep the shop's own domain for years.** Whoever registers it after you gets your customers' answers to old emails, and can
write to them in your name. Leave a page there that says the shop has closed, and since when.

## 6. When an authority forbids the shop something

Traficom can forbid a registrar to register new .fi names, or also to maintain old ones, for up to a year (Act § 171). It asks
first, and gives time to put things right: use it. If the ban comes all the same, tell every customer it touches **at once**: the
notice "An authority has stopped our registrations". Their domains go on working, and they may move them to another registrar.

## 7. Where the rules are

For Finland, read on 2026-12-24. Another country has others.

| Rule | Says |
|---|---|
| Act on Electronic Communications Services 917/2014, § 165 | Tell Traficom and your customers at least two weeks before you stop, and at once when you are forbidden to go on |
| § 168 | A holder can change registrar at any time. If the old one doesn't do its part in reasonable time, Traficom does |
| § 169 | A name that has expired is removed, and is free again a month later |
| § 171 | Traficom's reminder, and its ban |
| Regulation M68, 3.2 and its explanatory memorandum | Notices go to each customer: the website alone isn't enough. Tell them of interruptions too |
| Traficom's registrar guide 2.0, 1.7 and 1.8 | The plan for all this must be written down: it is this file |
| Dynadot's reseller agreement, 4.1 | Dynadot may take your customers over when the agreement ends |
