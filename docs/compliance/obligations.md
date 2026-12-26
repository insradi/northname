# What the rules ask of a registrar

What the registries, ICANN and the law ask of a shop that sells .fi and .ax itself and other endings through Dynadot and OVH, one row for
each duty, and how the software meets it or what is left to you. Written for a seller in Finland, from September to December 2026. **It is a
registrar's working list, not legal advice:** read the sources yourself, and again when they change. Update a row whenever you change how a duty is met.

## Sources read

| Short name | Document | Version read |
|---|---|---|
| DRA | Dynadot Reseller Agreement | dated 2023-08-15 |
| RAA | ICANN 2013 Registrar Accreditation Agreement, as it passes to resellers through the registrar (3.7.7, 3.7.10, 3.7.11, 3.12, 3.16, 3.18) | current |
| WDRP, ERRP, Transfer Policy, WAPS | ICANN consensus policies and specifications: Whois Data Reminder Policy, Expired Registration Recovery Policy, Transfer Policy, Whois Accuracy Program Specification | current |
| Dynadot terms | Dynadot's Terms of Use, part I (3: resale) and part II (privacy), read for P50 | 2026-10-02 |
| P/P spec, RDP | ICANN's Specification on Privacy and Proxy Registrations (in the RAA; it applies until ICANN's accreditation programme replaces it, whose draft was expected in December 2026) and its Registration Data Policy (in force 21.8.2025, revised 12.5.2026) | read 2026-12-23 (P67) |
| Act | Act on Electronic Communications Services 917/2014, chapter 21 (domain names) and the new chapter 21 a (registrars and resellers of other endings, act 442/2026, in force 1.6.2026) | §§ 164–171 and 172 a–d, read 2026-12-24 (P56) |
| M68 | Traficom regulation M68 on domain names, TRAFICOM/257467/03.04.05.00/2024, given 17.6.2025, in force 18.8.2025. It covers **.fi and .ax** (§ 1) | 2025 |
| Guide | Traficom, *Verkkotunnusvälittäjän opas* (registrar guide) | 2.0, June 2026 |
| Cyber Act | Cybersecurity Act 124/2025 (Finland's NIS2 act), for DNS service providers | in force 8.4.2025 |
| KSL | Consumer Protection Act 38/1978, chapter 6 (distance selling), with acts 31/2026 (the withdrawal function, in force 19.6.2026) and 573/2026, and decree 110/2014 with 165/2026 (instructions and form) | read 2026-12-22 (P50) |
| DSA | Digital Services Act, Regulation (EU) 2022/2065. Traficom says it covers registrars | articles 11, 12, 14, 15 |
| GDPR | Regulation (EU) 2016/679 | articles 13, 14, 28, 30, 49 |

.ax has no rules of its own beyond M68 and the whois.ax registrar terms: the rows for M68 apply to .ax too, with
the whois.ax portal as the interface and the place to notify.

## How to read the status

- **Done:** the software or a written procedure does it, as the row says, as long as you leave it switched on. "(P42)" and the like
  name the piece of work it came with ([milestones.md](../milestones.md)).
- **Dynadot:** Dynadot does it as the registrar of record.
- **N/A:** doesn't apply to such a shop, and the row says why.
- **You:** only you can do it: a notification, a signature, a decision, a mailbox somebody reads.

## Summary

107 duties: **85 done, 7 Dynadot's, 6 not applicable, 9 yours.**

What is left for you, in one place, before the first customer:

- **The registrar notification** in Traficom's e-service (C1, D1). If you host customers' DNS you are also a DNS service provider:
  say so, name your nameservers and a contact person, and return the self-assessment tool with
  `docs/compliance/information-security.md`, filled in, as its documentation.
- **Register as a DNS service provider** under the Cybersecurity Act (F1). Traficom takes it in the same e-service
  for a .fi registrar.
- **Ask Traficom whether that notification also covers the other endings** you resell (K1). The duty is new since 1.6.2026; the
  form Traficom has for it is for providers who aren't .fi registrars.
- **The sheet for whoever stands in** (`docs/runbooks/continuity.md` § 1): who may act, where the recovery kit is.
- **Fill in and approve** `docs/compliance/information-security.md` as the one who runs the shop (F3).
- **Give Traficom a process address somebody reads** (E3). An address at the shop's own domain, hostmaster@ among them
  (D13), works for as long as there is a service box.
- **Put ns2 at another provider than ns1** (D11): they have to be independent of each other.
- **A phone number for customers** (G1): Settings → Billing → Seller phone. The law asks every online shop for one.
- **Data processing agreements** (I3) with whoever hosts your servers, stores your backups and sends your email.
- **A lawyer's review of the legal texts:** `docs/compliance/legal-review.md` has what to read and ask.
- **Go through the Katakri checklist** (D21) for your own node, with the ministry's text beside it.

## A. Dynadot reseller agreement

| # | Duty | How Northname meets it | Status |
|---|---|---|---|
| A1 | 2.1 Follow the ICANN consensus policies that reach resellers | Section B | Done |
| A2 | 2.2 Don't use ICANN's logo or suggest ICANN accreditation | No ICANN logo anywhere. `/domain-rules` says that the shop resells Dynadot for those endings | Done |
| A3 | 2.3 The registration agreement carries the provisions the RAA requires, and names the sponsoring registrar or says where to find it | Checkout makes every order with a Dynadot ending accept Dynadot's own terms of use (`dynadot_terms` in `config/northname.php`), recorded in `order_agreements` with version, URL, time and IP. `/domain-rules#data` names Dynadot as the registrar | Done (the terms, section 6, repeat it, P50) |
| A4 | 2.4 Tell anyone who asks who the registrar is | `/domain-rules#data`. Dynadot's whois names it too | Done |
| A5 | 2.5 Privacy and proxy services only under ICANN's specification | Dynadot's own privacy service, passed on to customers (P67). B24 says how each point is met | Done |
| A6 | 2.6 Link to ICANN's registrant rights at least as visibly as the shop's own policies | "Registrant rights (ICANN)" in every storefront footer, beside Terms and Privacy | Done |
| A7 | 2.7 Link to ICANN's Registrants' Benefits and Responsibilities | A checkout agreement for every Dynadot ending (`icann_registrant_rights`), and `/domain-rules#rights` | Done |
| A8 | 3.1 The customer consents to the data use in Dynadot's terms (part II) | Given with Dynadot's terms at checkout (A3) | Done (the privacy policy describes it, P50) |
| A9 | 3.2 Give the customer's contact details within seven days to someone with reasonable evidence of actionable harm, or carry the liability | Requests come through the report form ("Request for registration data", reviewed within 48 hours) and are answered by `docs/runbooks/holder-requests.md` § 6, whether or not WHOIS privacy hides the holder. The domain is always registered to the customer's holder, never to the shop | Done |
| A10 | 4.1 When the agreement ends, Dynadot may take the customers over | `docs/runbooks/continuity.md` § 5: Dynadot is asked at the start of a closure, every customer is told, and no domain is left in a closed account | Done |

## B. ICANN rules that reach resellers (Dynadot's endings)

| # | Duty | How Northname meets it | Status |
|---|---|---|---|
| B1 | RAA 3.7.7: the registration agreement's terms (accurate details updated within seven days, answers to inquiries within 15 days, data notices, UDRP, indemnity) | In Dynadot's terms accepted at checkout. `/domain-rules#details` asks for changes within seven days | Done (Dynadot's terms prevail over the shop's for its endings: terms, section 6) |
| B2 | RAA 3.7.10: link to Registrants' Benefits and Responsibilities | A7 | Done |
| B3 | RAA 3.16: link to ICANN's information for registrants | Footer and `/domain-rules#rights` | Done |
| B4 | RAA 3.7.11: describe customer service and how to complain | Questions and complaints go in writing through the support form: Account → Support, or `/{locale}/support` for anyone, answered within 24 hours as a rule (P58). `/{locale}/contact#complaints` describes it: how, a decision within 14 days, and who can help after that (P50) | Done |
| B5 | RAA 3.18.1: an abuse contact | Dynadot publishes its abuse address as the registrar. The shop's form `/{locale}/abuse` is in every footer (P48), and mail to abuse@ at the shop's domain that names a domain it looks after becomes a report by itself (P62, with a service box) | Done |
| B6 | RAA 3.18.2: review reports from law enforcement and similar within 24 hours | `northname.abuse.review_hours.authority` = 24, hourly reminders (P48) | Done |
| B7 | RAA 3.18.3: publish how abuse reports are handled | `/{locale}/abuse-policy`, linked from the form: what counts, how a report is handled, the holder's side and how to object (P50) | Done |
| B8 | RAA 3.18.3: keep abuse records for two years | Closed reports are deleted two years after closing, not before (`retention:apply`, rule `abuse_reports`, P57) | Done |
| B9 | WDRP: at least once a year, show the registration data, say that false data can be grounds for cancellation, say how to correct it; keep a record of each notice (date, time, content) | `details:yearly` (daily at 09:00 UTC) sends `ConfirmYourDetails` a year after registration and every year after: owners see every holder of the account, a holder who isn't an owner sees only their own details. One link to confirm; corrections in Account → Holder details, or by staff. `data_confirmations` keeps the date, time, number of recipients and exactly what the email showed. Dynadot sends its own reminder too, as registrar | Done |
| B10 | ERRP 2.1.1: at least two notices before expiry, about a month (26–35 days) and a week (4–10 days) ahead | `before_30` and `before_7`, besides 60 and 1 days (P42), to owners, billing members and the holder | Done |
| B11 | ERRP 2.1.2: a notice within five days after expiry, with how to renew | `expired` on the expiry day, with the renewal link. P53 added what happens if it isn't renewed | Done |
| B12 | ERRP 2.1: notices in the language of the registration agreement, by a method that doesn't need the holder to do anything | Email, in each recipient's language (EN, FI, SV) | Done |
| B13 | ERRP 2.2: interrupt DNS resolution before a gTLD domain is deleted | The registrar's action | Dynadot |
| B14 | ERRP 3: restore from redemption where the registry has one | Dynadot restores. Staff order it in Dynadot's panel and finish the order in the admin (P42) | Dynadot |
| B15 | ERRP 4.1: renewal, renewal-after-expiry and restore fees on the website | `/{locale}/prices`: every ending, 50 a page, searchable, with register, renew, move-in and restore prices | Done |
| B16 | ERRP 4.1, 4.2: the registration agreement points to the fees and the notice methods | Terms, sections 4 and 8: links to `/prices` and to its reminder section (P50) | Done |
| B17 | ERRP 4.2: describe on the website how and when expiry notices are sent | "Renewal reminders" on `/{locale}/prices` | Done |
| B18 | Transfer Policy: give the transfer code within five days and unlock on request; refuse only for the listed reasons | The client area shows the code at once, after the password (P40); the customer unlocks. The optional change delay (P49) holds it 24 hours at most. Should Dynadot's API refuse to unlock, staff unlock the domain in its panel the same day | Done |
| B19 | Transfer Policy: confirmation emails for transfers and for a change of registrant, and the lock after one | The registrar's emails | Dynadot |
| B20 | WAPS: verify the registrant's email or phone within 15 days, suspend the domain if it isn't | Dynadot's verification email to the holder | Dynadot |
| B21 | Registration Data Policy and public whois (RDDS): details are published only with the holder's consent (9.2.4), and people can reach a holder without learning the address (9.2.3) | Dynadot's whois. The shop sends the consent only when the customer has given it: at checkout, or on the domain's page by an owner who says that the holder agrees (P67) | Dynadot |
| B22 | UDRP and URS decisions | Carried out by Dynadot; part of its terms | Dynadot |
| B23 | RAA 3.6: registration data escrow | Dynadot escrows. The shop gives Dynadot the customer's real details, never its own | Dynadot |
| B24 | ICANN's privacy and proxy specification: publish the terms and the price (2.1), a contact for abuse and infringement (2.2), who the provider is (2.3), and how reports, messages, the end of the service, disclosure and support work (2.4); escrow the customer's data (2.5) | `/domain-rules#privacy` has all of it, linked from every domain's page, the price list, the terms (section 7) and the privacy policy; Dynadot's contact page is linked there. Messages to a hidden holder are passed on by `docs/runbooks/holder-requests.md` § 7. Dynadot always has the holder's real details, and escrows them (B23) | Done |

## C. Act on Electronic Communications Services, chapter 21

| # | Duty | How Northname meets it | Status |
|---|---|---|---|
| C1 | § 165: registrar notification to Traficom (name, business ID, notification address, contact person, offices, IP ranges, member states served), changes without delay (the guide asks for three days) | Yours to file and to keep current in Traficom's e-service (D1) | You |
| C2 | § 165: tell Traficom and every customer at least two weeks before operations end, and at once when the shop is forbidden to go on | A notice to every customer (Admin → Support → Notices, P56), in each one's language: "The shop closes down" goes out at least 14 days before the day, also to holders who aren't customers. Each mailbox it went to is recorded. `docs/runbooks/continuity.md` §§ 4 to 6 has the steps, Traficom's among them | Done |
| C3 | § 167: the holder's details correct, current and identifying, with an email address that works (the process address) | `ContactRules` at checkout; holder email confirmed by link for .fi and .ax (`HolderEmails`); the yearly confirmation; corrections by owners (address, phone) and by staff (name, email, country) reach every registry | Done |
| C4 | § 168: transfers to another holder or registrar within a reasonable time | D8, D9 | Done |
| C5 | § 170(1)(1): information before registration on what a name may contain | `/domain-rules#before`, linked from the checkout for .fi and .ax | Done |
| C6 | § 170(1)(2): keep the registry's data current | C3 | Done |
| C7 | § 170(1)(3): the technical ability to use the registry | `php artisan registry:fi-acceptance` runs Traficom's own use cases against its test registry and writes a report; it passed on 2026-12-23. .ax goes through the portal (P23) | Done |
| C8 | § 170(1)(4): tell the holder in good time that a domain is expiring, how to renew, and what happens if it isn't | P42's notices, to the holder's own email as well; P53's line on the consequences | Done |
| C9 | § 170(1)(5): remove a domain when the holder asks, checking the requester's right | `docs/runbooks/holder-requests.md` § 5 | Done |
| C10 | § 170(1)(6): information security | Section D (M68 § 5), and the review in `docs/security-review.md` (P51) | Done |
| C11 | § 170(1)(7): report significant security incidents to Traficom without delay | `docs/runbooks/incidents.md` | Done |
| C12 | § 170(1)(8): publish how the data is kept correct | `/domain-rules#details` | Done |
| C13 | § 170(1)(9): publish the registration data that isn't personal data, promptly | whois.fi and whois.ax publish it from what the shop sends at registration | Done |
| C14 | § 170(1)(10): give registration data to lawful, justified requests within 72 hours | The report form's category, reviewed within 48 hours (`review_hours.data_request`); `docs/runbooks/holder-requests.md` § 6 | Done |
| C15 | § 170(1)(11): publish the disclosure policy | `/domain-rules#requests` | Done |
| C16 | § 164: resellers carry some of these duties too | The software has no reseller system | N/A |

### Chapter 21 a: other endings than .fi and .ax

New since 1.6.2026 (act 442/2026, which carries out NIS2's articles 27 and 28). It covers registrars **and resellers** of other
endings whose main establishment is in Finland, so also a shop that sells .com through Dynadot or .ovh through OVH.

| # | Duty | How Northname meets it | Status |
|---|---|---|---|
| K1 | § 172 b: a notice to Traficom: name, address, email, phone, the offices in the EU, IP ranges and the member states served; the first within three months of the act, changes within two weeks (offices: three months) | Traficom has a form for it (registry.domain.fi), meant for providers **who aren't .fi registrars**. It doesn't say whether a .fi registrar's own notification (C1) covers its other endings too: ask when C1 is brought up to date (fi-domain-tech@traficom.fi). The IP ranges are the addresses in `infra/hosts.conf` | You |
| K2 | § 172 c: registration data that is correct and complete, by procedures that are published | The same checks as for .fi (`ContactRules`, the yearly confirmation, corrections by owners and staff), described for all endings on `/domain-rules#details` | Done |
| K3 | § 172 d: publish what isn't personal data, and answer lawful and justified requests for the rest within 72 hours, by a published procedure | Dynadot and OVH publish it in WHOIS. `/domain-rules#requests` and the report form's category, reviewed within 48 hours; `docs/runbooks/holder-requests.md` § 6 | Done |

## D. M68: .fi and .ax

| # | Duty | How Northname meets it | Status |
|---|---|---|---|
| D1 | 3.1: the registrar notification through Traficom's e-service (.fi) and whois.ax (.ax), with the self-assessment tool and its documentation, whether it is also a DNS service provider, its nameservers, and a contact person's name, phone and email | Yours to file: DNS service provider or not, the nameservers, the contact person. `docs/compliance/information-security.md` is the documentation | You |
| D2 | 3.2: notices of ending operations, or of a prohibition, customer by customer; the memorandum adds that the website alone isn't enough, and that interruptions are worth telling too | C2: by email, one record for each account and mailbox (`customer_notice_deliveries`, kept 3 years), a list of those it didn't reach, and the same notice on the site. Kinds for a closure, a prohibition, maintenance and an incident | Done |
| D3 | 3.3: advice before registration: the name's form, the Finnish trade, association, foundation and party registers, Finnish and EU trademarks, EU geographical indications | `/domain-rules#before` with links to PRH, EUIPO and eAmbrosia; linked from the checkout | Done |
| D4 | 3.4: the holder's details in the registry: name, identity code or business ID (or other identifier), postal address, phone, email | `ContactRules` (P30), the worker's contact mapping (P26), the .ax task data (P23) | Done |
| D5 | 3.4: identify the holder, verify the details and that the email works | The account's email is confirmed before it can order; identity codes, business IDs and phone numbers are checked; the holder's email is confirmed by link (P53); the details are confirmed yearly (P53). Identity is not checked against an outside register: there is no strong electronic identification | Done |
| D6 | 3.5: resellers in the registry | No resellers | N/A |
| D7 | 3.6: an EPP client compatible with Traficom's interface and tested in its test system; .ax through whois.ax | P25–P27 (35-step acceptance run, last on 2026-12-23); the .ax queue (P23) | Done |
| D8 | 3.7: change of holder: check the right, have the registry send the holder transfer key to the holder, transfer within five working days of getting the key and the new holder's details, and say clearly how to get the key | The domain's page: an owner names the new holder with their password, Traficom emails the key to the present holder, and the change goes through the moment it is entered (P66). In writing: `/domain-rules#keys`, `docs/runbooks/holder-requests.md` § 4 | Done |
| D9 | 3.8: change of registrar: a written request, check the right, the registrar transfer key within five working days, and say clearly how to get it | The client area gives it at once, audited (P40); written requests by `holder-requests.md` § 3; `/domain-rules#keys` | Done |
| D10 | 4.1: the name's form (a–z, 0–9, the hyphen and the listed letters; no hyphen first or last; not starting with xn--) | `DomainSearchService` refuses names that break it; å, ä and ö are offered for .fi | Done |
| D11 | 4.2: 2 to 10 nameservers independent of each other (the guide, 2.10: different hardware, IP addresses and internet connections) | Customers must give at least two (`NameserverInput`). **Your own ns1 and ns2 are independent only if they stand at different providers,** or at least in different networks: every zone you host hangs on them | You (`northname move ns2` moves one at any time) |
| D12 | 4.2: SOA MNAME names the primary nameserver | The shop's ns1 in every zone; the real primary is hidden | Done |
| D13 | 4.2: SOA RNAME is a working email address | hostmaster@ at the shop's domain reaches Admin → Support through the service box (P62), for as long as there is one | Done |
| D14 | 5.1: a current description of how administrative, personnel, hardware/software/communications, data and physical security are taken into account | `docs/compliance/information-security.md`, a template that describes the software as it is set up | Done (you fill it in and approve it) |
| D15 | 5.2: identify the critical functions, data and systems; assess and treat the risks regularly; document it | `information-security.md` § 9, reviewed yearly | Done (you add your own risks and approve it) |
| D16 | 5.3: classification of information and how each class is handled | `information-security.md` § 6 | Done |
| D17 | 5.3: a backup policy: often enough, restored fast enough, restore tested regularly | Nightly encrypted off-site backups kept 30 days, with a monthly restore check into scratch databases (P04, `information-security.md` § 8); full backups to your own computer by hand (`northname backup`); restoring is one command at any provider (`docs/runbooks/migration.md`). Twice a year a whole rebuild is practised (`docs/runbooks/drills.md`); Our renewals reminds of it, and Admin → System → Drills keeps the record (P56) | Done |
| D18 | 5.4: continuous monitoring, documented | `information-security.md` § 10 and `docs/runbooks/monitoring.md`: checks every five minutes, failures emailed (P04), and somebody who looks from outside, which also notices when the monitoring itself stops (P56) | Done |
| D19 | 5.5: written incident procedures with roles and contacts | `docs/runbooks/incidents.md` | Done |
| D20 | 5.6: planned changes by documented processes; follow security advisories and install updates | `information-security.md` §§ 5, 12: every push checks the packages for published security problems, and so does the server every night (P56) | Done |
| D21 | 5.7: Katakri IV communications and information-system security for the EPP connection | Node is built for it (its own server, no inbound ports, WireGuard, client certificate, sealed password, hardened service), and its worker can connect to nothing but the registry and server. The 21 points one by one, with what isn't met and why: `docs/katakri-node.md`, the authors' own assessment | Done |
| D22 | 6: a significant security incident reported within 24 hours, with its cause if known, completed later (the guide: within three days, on Traficom's form or cert@traficom.fi) | `docs/runbooks/incidents.md` | Done |

## E. What Traficom's registrar guide adds

| # | Duty | How Northname meets it | Status |
|---|---|---|---|
| E1 | 1.3: a .fi name is registered to its real holder, never to a privacy or proxy service or to the registrar | The checkout registers to the customer's holder contact; there is no privacy service for .fi | Done |
| E2 | 1.3: on request, update the holder's details, cancel, transfer to another holder, change registrar, renew | Client area: address and phone, renewal, transfer code, and a new holder (P66). Staff: name, email and country (Admin → Registry → Domains → the domain → "Correct holder details", P53). The runbook for the rest | Done |
| E3 | 1.3.2: the registrar's own process address is read actively | Give Traficom an address somebody reads. One at the shop's domain reaches Admin → Support, while there is a service box (P62) | You |
| E4 | 1.2: a way to ask for either transfer key in writing | `/domain-rules#keys` says to ask in writing; the support form takes it (Account → Support, or `/{locale}/support`), with the whole conversation kept (P58). Replies to the shop's emails reach the reply-to address, and staff add them to the request. `/{locale}/contact#requests` says so too (P50) | Done |
| E5 | 1.5: cancel only for the holder or their agent; for an organisation, check the signing right | `holder-requests.md` §§ 1, 5 | Done |
| E6 | 2.8: Traficom controls the registry data and the registrar processes it for Traficom (GDPR art. 28); the registrar controls the rest | Retention removes a holder's identity code or birth date 30 days after their last .fi domain leaves, and holder details nobody uses after a year (P57). The privacy policy's first section says who controls what (P50) | Done |
| E7 | 2.8.1: registrars outside the EU/EEA may not register .fi names for private persons | The seller is in the EU, or can't sell .fi to private persons | N/A |
| E8 | 2.10.1 (advice): no zone transfers to outsiders, no software versions shown | ns1 and ns2 serve no AXFR, the primary only to them; `version-string=anonymous` | Done |
| E9 | 2.10.2 (advice): SOA timers 86400 / 7200 / 3600000 / 172800 and serials YYYYMMDDnn | Not followed. Serials are Unix time so ns1 and ns2 get fresh DNSSEC signatures (SOA-EDIT); the timers are PowerDNS's defaults, 10800 / 3600 / 604800 / 3600. The one-week expire is short if server were lost: bring it back within a week | N/A (advice) |

## F. Cybersecurity Act 124/2025

A shop that hosts customers' zones on nameservers of its own (P41) is a **DNS service provider**, which the act
covers whatever its size.

| # | Duty | How Northname meets it | Status |
|---|---|---|---|
| F1 | Registration with Traficom as a DNS service provider | For a .fi registrar, in Traficom's domain name e-service | You |
| F2 | §§ 7–9: a documented cybersecurity risk management model and measures: risk analysis, incident handling, continuity and backups, supply chain, secure development and vulnerabilities, cyber hygiene and training, cryptography, access control, multi-factor sign-in | `information-security.md` covers each. Backups run nightly with a restore check (P04), recovery is practised and recorded, and `docs/runbooks/continuity.md` says who acts and how (P56). The review of the whole software, what was found and what is accepted: `docs/security-review.md` (P51) | Done |
| F3 | § 10: the management approves the measures, oversees them and is trained | Whoever runs the shop signs `information-security.md` § 14 and takes cybersecurity training | You |
| F4 | § 11: early warning within 24 hours, incident notification within 72 hours | `docs/runbooks/incidents.md` | Done |
| F5 | §§ 12–13: an intermediate report when asked, a final report within a month | `docs/runbooks/incidents.md` | Done |
| F6 | § 14: tell the customers concerned about significant incidents and threats, and what they can do | `docs/runbooks/incidents.md` § 4: a notice of the kind "A security incident" (Admin → Support → Notices, P56), to every account or to those that have certain domains, and on the site | Done |

## G. Consumer Protection Act, chapter 6 (online sales)

A private person who sells as a business is a trader in the act's sense too. What a lawyer should look at is in
`docs/compliance/legal-review.md`.

| # | Duty | How Northname meets it | Status |
|---|---|---|---|
| G1 | 9 §: who the seller is (name, address, phone, email), prices, duration, the right of withdrawal, complaints, the Consumer Disputes Board, before the contract | `/contact`, `/terms` and `/refunds`, linked from every page and from checkout. **The phone number is in Settings → Billing** | You (fill it in) |
| G2 | 12 §: right before ordering, what is ordered, the total, the period and what renews by itself; and that the customer expressly accepts to pay | The checkout's summary, the note above the button, and the button **Order and pay** (renewals: **Renew and pay**, restores: **Restore and pay**, credit: **Add credit and pay**) | Done |
| G3 | 12 b §: payment methods without credit first, those that can involve credit after, and none chosen in advance | `PaymentMethods::ORDER` (PayPal last); every form starts with "Choose one". A link in a reminder email is the customer's own choice | Done |
| G4 | 13 §: the information, the instructions on withdrawal and the form in a form the customer can keep, before the work starts | A PDF of the terms and `/refunds` with every order confirmation (`LegalPdf`), in the order's language | Done |
| G5 | 14-17 §: 14 days to withdraw, the money back within 14 days the same way it was paid | `/refunds`, `docs/runbooks/withdrawals.md` | Done |
| G6 | 14 a §: a withdrawal function, easy to find on every page while the right runs, asking only for the name, the contract and where the confirmation goes, with a confirm button, and a confirmation at once with the content, date and time | `/{locale}/withdraw`, in every footer and on the order's page; no sign-in needed. `WithdrawalReceived` confirms it | Done |
| G7 | 15 § and 16 § 1: the work may start within the 14 days only at the customer's express request, and the right ends when it is done only if they accepted that | A box of its own at checkout and in the renewal and restore forms, kept in `order_agreements` as `start_now` | Done |

## H. Digital Services Act

| # | Duty | How Northname meets it | Status |
|---|---|---|---|
| H1 | Art. 11 and 12: one contact point for authorities and one for users, electronic, not only automated, and the languages | `/contact#authorities`: the support form and the email address; English, Finnish and Swedish | Done |
| H2 | Art. 13: a representative in the EU | The seller is in the EU | N/A |
| H3 | Art. 14: the terms say what use is restricted and how that is decided, applied and appealed; big changes are announced; fundamental rights are weighed | Terms, sections 11 and 15; `/abuse-policy`: a person decides, what can be done, the holder's reply and a new look within 14 days | Done |
| H4 | Art. 15: a yearly transparency report | Micro and small companies are exempt (art. 15(2)) | N/A |
| H5 | Art. 16-18: notices, statements of reasons, reporting crimes, for **hosting** services | The shop hosts DNS, not content. The report form, the notice to the holder and the police already work this way; the lawyer is asked whether the articles apply | Done |

## I. GDPR

| # | Duty | How Northname meets it | Status |
|---|---|---|---|
| I1 | Art. 13 and 14: a privacy policy | `/privacy` (P50), its retention table drawn from the rules that run (P57); linked from sign-up, checkout and every page | Done |
| I2 | Art. 15-21: access, correction, deletion, portability, objection | Account → Your data (P57), Holder details (P53), the support form | Done |
| I3 | Art. 28: agreements with those who process data for the shop | One each with whoever hosts the servers, stores the backups and sends the email. The big ones have it in their terms (Amazon does); ask the others | You |
| I4 | Art. 30: a record of processing activities | `docs/compliance/processing-record.md`: what the shop does as a controller, and for Traficom and the .ax registry as their processor (P51) | Done |
| I5 | Art. 33 and 34: breaches | `docs/runbooks/incidents.md` | Done |

## J. The records kept

Every notice the shop sends, and every step on a holder's details, leaves a record for audits:

| What | Where | What it holds |
|---|---|---|
| Yearly details check (WDRP, M68 3.4) | `data_confirmations`; audit `contact.details_reminder_sent` | Date and time, the account, how many were emailed, the holder contacts, **exactly what the email showed** (name, organisation, email, phone, address, country, domains; never identity data), when it was confirmed and by whom |
| Changes of holder, and moves between accounts (P66) | `holder_changes`, `domain_moves` and their audit entries (`domain.holder_*`, `domains.moved_*`), 3 years | Who asked, for which domains and when; who the holder was to become; when the key was sent and given (never the key); how it ended; the terms the receiver accepted |
| Holder email check | Audit `contact.email_check_sent` and `contact.email_verified`; `contacts.email_verified_at` | When the link went out and when it was opened |
| Corrections and confirmations | Audit `contact.corrected` (fields, domains, staff's note on the request) and `contact.details_confirmed`; `contacts.details_confirmed_at` | Who changed or confirmed what, and when |
| Expiry and renewal notices (ERRP, Act § 170(1)(4)) | `domain_notices` (P42) | Kind, expiry date, when sent |
| Notices to customers (Act § 165, M68 3.2, P56) | `customer_notices` (what was said, in every language: it can't be changed once sent) and `customer_notice_deliveries`, 3 years | Which account and mailbox was told, when, in which language, and what became of the email; who sent it (audit `notice.sent`) |
| Recovery drills (Cyber Act § 9, M68 5.3) | `drills` (P56) | The day, what was practised, how it went, how long it took, and what has to change |
| Every email | `mail_logs` (P44) | Recipient, subject, template, language, status, SES's message ID; never the body |
| Terms accepted | `order_agreements` (P30) | Document, version, URL, time, IP address |
| Abuse reports and data requests | `abuse_reports` and their audit entries (P48) | The report, the steps, the outcome |
| Support requests, holder requests in writing among them | `support_tickets`, `support_messages` and their audit entries (P58) | Every message, who wrote it, when and how it came; staff's notes; who answered, gave or closed it |
| Registry work | `registry_operations` | Summaries of every change sent to a registry |

How long each is kept is the privacy policy's table, drawn from the rules `retention:apply` enforces every night
(P57, `App\Privacy\RetentionRules`): the yearly checks and registry records 3 years, the mail log and abuse reports 2
years, support conversations 3 years after they close, the security log 3 years with its addresses shortened after 12
months, the bookkeeping 10 years after the end of the year. None goes before the rules above allow.
