# Record of processing activities

What personal data the shop handles, why, and who gets it: the record that article 30 of the GDPR asks of whoever runs it. The
Data Protection Ombudsman may ask to see it. Being a small business doesn't free a registrar from keeping one, because handling
people's data is its everyday work, not an occasional thing (art. 30(5)).

**A template:** chapters 1 and 4 are yours to fill in. Written in December 2026 from the app as it is, table by table. It has to say the same as the privacy policy customers read
(`web/resources/legal`), so:

- **A new use of data, a new kind of data or a new recipient changes both,** in the same change as the code.
- **How long data is kept isn't repeated here.** Each activity names its rules from `App\Privacy\RetentionRules`. The privacy page
  shows their periods, and `php artisan retention:apply --dry-run` what they would remove today.
- Go through it once a year, together with `information-security.md`.

## 1. Who answers for it

| | |
|---|---|
| Controller | The seller, with name, address, email and phone as in Admin → Settings → Billing; the contact page shows the same |
| Representative in the EU (art. 27) | None needed while the seller is in the EU |
| Data protection officer (art. 37) | None. The shop isn't a public authority, doesn't watch people regularly and on a large scale, and its work isn't about sensitive data. Look at it again if the shop grows large |
| Requests about data | The support form and Account → Your data; what to do with them: `docs/runbooks/holder-requests.md` |

## 2. What the shop does for itself, as the controller

"Everybody's hosts" in the last column but one stands for the companies in chapter 4 that keep the servers and the backups, which hold all of it.

| # | Activity, and what for | Whose data | Which data | Legal basis (art. 6) | Goes to | Retention rules |
|---|---|---|---|---|---|---|
| 1 | **Accounts and sign-in:** letting people in and serving them, alone or as a team | Customers and the members of their accounts | Name, email address, language, password (hash only), two-factor secrets (encrypted), role, times and internet addresses of sign-ins | Contract (b) | Everybody's hosts | `closed_accounts`, `sessions`, `ip_addresses` |
| 2 | **Domains and their DNS:** registering, renewing, moving, changing, DNS hosting, health checks, WHOIS privacy | Customers and domain holders | Holder's name, organisation, business ID, address, phone, email; the domain's state, nameservers, records and their history; transfer codes and holder keys (encrypted) | Contract (b); a registrar's duties (c) | The registry or wholesaler of the ending; for most of them the public WHOIS, unless hidden | `unused_holders`, `domain_records`, `zone_history` |
| 3 | **Orders, payments and the books** | Customers, people who pay for them | What was ordered, prices, invoices, billing address, VAT ID, account credit, payment references, a payer's name and account number on bank statements | Contract (b); accounting and tax law (c) | The way to pay that was chosen, the bank, the VAT register of the EU (VIES, the VAT ID only), the bookkeeper and the tax authority | `billing_records`, `carts` |
| 4 | **Checking orders for fraud** | Customers and holders | Signs worked out from the order: kind of email address, amount, number of orders, country of the internet address, holder details used elsewhere | Legitimate interest (f): fraud costs customers and the shop. A person decides, never the program | Nobody | `order_evidence` |
| 5 | **Promo codes and invitations** | Customers | Which code or invitation was used by which account, whether two accounts look like one person | Contract (b); legitimate interest (f) against misuse | Nobody | `settled_invitations`, `billing_records` |
| 6 | **Names people have us watch** | Customers | The name, what was found, when they were told | Contract (b) | Nobody: registries are asked about the name only | `ended_watches` |
| 7 | **The customers' API and webhooks** | Customers, and holders named in what is sent | Tokens (hash only), what they may do, when and from where they were used; what webhooks were sent (encrypted) | Contract (b) | The server the customer names | `api_records`, `ip_addresses` |
| 8 | **Moving domains between customers, new holders** | Givers, takers, present and next holders | Email address of who gets the offer, holder's details, the consent and its time | Contract (b); a registrar's duties (c) | The other customer (never an identity code or birth date), the registry | `domain_records`, `technical_records` |
| 9 | **Support, and orders withdrawn** | Anybody who writes | Name, email address, internet address of the form, the conversation | Contract (b); legitimate interest (f) in answering; consumer law (c) for withdrawals | Nobody | `support_requests`, `ip_addresses` |
| 10 | **Reports of abuse, requests for registration data** | Reporters, and the holders reported | Name, email address, internet address, what was reported, what was decided. Reports of child sexual abuse are open to owners only | A registrar's duties (c); legitimate interest (f) in a clean service | The holder hears what was reported, never by whom; police and hotlines where the law says so | `abuse_reports`, `ip_addresses` |
| 11 | **Reminders and notices the rules require:** expiry, the yearly check of details, changes of the terms | Customers and holders | Email address, what was sent or shown and when, confirmations | A registrar's duties (c); legitimate interest (f) in being able to prove it | Nobody | `domain_records`, `customer_notices`, `email_records` |
| 12 | **Email the shop sends** | Everybody it writes to | Address, subject, time, whether it arrived; never the text | Contract (b); legitimate interest (f) | The outgoing mail server's company, with the message itself | `email_records` |
| 13 | **Security:** log, alerts, changes that wait, recovering an account | Customers, members, staff | Who did what, when, from which internet address (shortened later); what was checked before a second factor was removed | Legitimate interest (f) in secure accounts and domains | The owners of an account hear of changes in it | `security_log`, `security_records`, `ip_addresses` |
| 14 | **Web forwarding and parked pages** (with a service box) | Visitors of customers' domains | Nothing is written down. Their address passes through while the page is sent | Legitimate interest (f) | The box's host | none needed |
| 15 | **Email forwarding** (with a service box) | People who write to forwarded addresses, customers, owners of the mailboxes | Addresses, times, what became of each message. The message itself passes through and waits at most five days if it can't be delivered | Contract (b) with the customer; legitimate interest (f) towards the writer | The mailbox chosen by the customer, the outgoing mail server's company | `forwarded_mail` |
| 16 | **The free tools:** DNS, DNSSEC, email and WHOIS look-ups | Visitors | Nothing is kept of what is looked up. The internet address counts towards a limit for up to a day | Legitimate interest (f) | For most endings the reader's own browser asks the registry | none needed |
| 17 | **The website's log** | Visitors | Page (without what follows the "?"), time, internet address, browser. When a page fails, the whole address | Legitimate interest (f): faults and attacks | Nobody | `web_server_log` |
| 18 | **People who work here** | Staff | Name, email address, role, two-factor secret (encrypted), sign-ins, what they did, what they haven't read yet | The contract with them (b), legitimate interest (f) in knowing who changed what | Everybody's hosts | `security_log`, `technical_records`; the sign-in itself goes when an owner removes it |
| 19 | **Backups** | Everybody above | Everything above, encrypted before it leaves the server | Legal duty to protect it (c, art. 32) | The storage's company, which can't read it | `backups` |
| 20 | **Technical records:** failed tasks, notifications of the payment services, messages between the shop's own servers | Customers and holders, where one is named | Parts of the above | Legitimate interest (f): finding faults | Nobody | `technical_records` |

There is no advertising, no analytics and no selling of data, and no decision about a person that a program makes alone, but one: an
invitation doesn't count when both accounts plainly belong to the same person. The privacy policy says how to have a person look at it.

**Special categories (art. 9) and children:** none are asked for. Support messages and abuse reports can hold anything a person
writes. Customers are at least 18, or have their guardian's consent.

## 3. What the shop does for the registries, as their processor

A record of its own is asked of a processor too (art. 30(2)).

| For whom | What | Which data | Ends |
|---|---|---|---|
| **Traficom,** controller of the .fi register ([traficom.fi](https://www.traficom.fi/en)) | Collecting the holder's details, checking them, sending, correcting and removing them, the yearly check, passing on transfer keys | Name, personal identity code or (outside Finland) date of birth, or business ID; address, email, phone | The identity code or birth date goes a month after the holder's last .fi domain (`identity_data`) |
| **The Government of Åland,** controller of the .ax register | The same, entered by hand at its portal | Name, business ID, address, email, phone | `unused_holders` |

- The legal basis is the registry's (Act 917/2014, chapter 21). Nothing leaves the EU on this path.
- Those who help with it: whoever hosts the servers and the backups (chapter 4).
- Dynadot, OVH and the registries behind them are controllers of what they receive, by their own terms, which customers accept when
  they order.

## 4. Who gets data, and in which role

What is in [square brackets] is yours to fill in. The privacy policy has the same table for customers.

| Who | Role | What | Where | Agreement (art. 28) |
|---|---|---|---|---|
| Traficom | Controller | .fi holders | Finland | The law |
| The Government of Åland | Controller | .ax holders | Finland | The law |
| Dynadot, and through it registries, an escrow agent and ICANN | Controllers | Holders of the endings sold through it | USA, and the registry's country | Reseller agreement |
| OVHcloud | Controller | .ovh holders | France | Its terms |
| PayPal | Controller | Amount and order number | Luxembourg | Its terms |
| The bank | Controller | Payments | EU | Its terms |
| [Who sends your email, such as Amazon SES] | Processor | Outgoing email | [where] | [with Amazon: part of its terms] |
| [Who hosts your servers] | Processor | The servers, with everything on them | [where] | [ask for one: `obligations.md`, I3] |
| [Who stores your backups] | Processor | Encrypted backups | [where] | [ask for one: I3] |
| A bookkeeper, a lawyer, the authorities | Controllers | What each case needs | EU | Confidentiality by law |

BTCPay Server is the shop's own: no payment company is told anything.

## 5. Data that leaves the EU

| What | Where to | On which ground |
|---|---|---|
| Holders of domains sold through Dynadot | USA, and the country of the ending's registry | Needed for the registration the customer ordered (art. 49(1)(b)) |
| What PayPal and the email provider move within their groups | USA, others | The EU–US Data Privacy Framework, or standard contractual clauses (theirs) |
| What a customer's webhook is told | Wherever the customer's server stands | At the customer's instruction, about their own account |

## 6. How it is protected (art. 32)

In short; `information-security.md` (§§ 5–8) and `docs/security-review.md` have the details, `docs/katakri-node.md` the server that talks to Traficom.

- Encrypted on every way: HTTPS, WireGuard between the servers, TLS to registries and mail servers.
- Identity codes, birth dates, transfer codes, payment details and every credential are encrypted in the database as well.
- Staff need a second factor and have only the rights of their role; everything they change is logged.
- Each part runs as a user of its own, and the servers let nothing in that isn't needed.
- Encrypted backups every night, restored on trial every month.
- Every rule of retention runs every night, and monitoring tells when one doesn't.
- What happens when something goes wrong, and who is told within 72 hours: `docs/runbooks/incidents.md`.
