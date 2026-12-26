# For the lawyer who checks the legal texts

The texts in this project are drafts, written in December 2026 with the sources in `obligations.md` and no lawyer. Until one has checked them for
your shop, every page says "This is a draft". Give them this page: it says what to read and what we weren't sure of.

## What to read

| Text | Page | Files (English, Finnish, Swedish) |
|---|---|---|
| Terms of service | `/terms` | `web/resources/legal/{en,fi,sv}/terms.md` |
| Refunds and right of withdrawal | `/refunds` | `refunds.md` |
| Privacy policy | `/privacy` | `privacy.md` |
| Cookies | `/cookies` | `cookies.md` |
| Abuse policy | `/abuse-policy` | `abuse-policy.md` |
| Contact, complaints, authorities | `/contact` | in the app's own texts |
| Domain rules (Traficom, M68) | `/domain-rules` | written for P53 |
| The usual texts of notices to every customer: new terms, a shop that closes, a ban by an authority, an incident (P56) | sent by email, and shown on the site | `web/resources/notices/{en,fi,sv}/*.md` |

Your staging has the pages, behind a password. `/terms` and `/refunds` are also one PDF, attached to every order
confirmation. Words like `:seller_name` or `:answer_time` in the files are filled in from the shop's settings.

The instructions on withdrawal and the withdrawal form are the official Finnish and Swedish texts of decree 110/2014 as
amended by 165/2026, and the English ones of Directive 2011/83/EU as amended by Directive (EU) 2023/2673.

**Who the seller is:** the texts were written for a private person in Finland who runs the registrar as a business of their own, without VAT.
Customers are consumers and companies in any country.

## Questions, most important first

1. **When is a domain registration "carried out in full"?** The texts say: when the registry has registered the name for the
   period ordered. From then on there is no right of withdrawal (Consumer Protection Act 6:16 § 1), because the customer
   asked for an immediate start and accepted this at checkout (6:15 §). Hosting its DNS, reminders and support go on for the
   whole period. Is it right to treat them as secondary, or does the customer keep a right of withdrawal, with a
   proportionate payment under 6:19 §?
2. **Refund to account credit first.** When a paid name can't be registered, its price goes to account credit at once, and to
   the customer's own account on request. Is that enough for a consumer, or must it go back the way it was paid unasked?
3. **Automatic renewal is on from the start.** It only ever uses credit the customer has already paid in, and is mentioned
   right above the order button. Is that enough, or must the customer switch it on themselves?
4. **The seller's name, address and phone number are public,** because 6:9 § and Act 917/2014 § 176 ask for them. The seller is
   a private person. Is there an acceptable alternative to a home address?
5. **Liability** (terms, section 13): for businesses limited to 12 months' payments and no indirect losses.
6. **Ending the contract and changing the terms** (sections 14 and 15): 30 days' notice, and the right to leave.
7. **Dynadot's terms prevail** for the endings registered through it, as Dynadot requires of resellers (its terms of
   2026-10-02, part I, 3.1). The texts except a consumer's mandatory rights. Is that exception clear enough?
8. **Finnish law and Finnish courts** (section 16), without naming a court for business customers.
9. **Privacy:** the legal bases in the table, and GDPR art. 49(1)(b) for sending a holder's details to Dynadot and to registries
   outside the EU.
10. **The Digital Services Act:** Traficom says it covers registrars. The contact points (art. 11 and 12) are on `/contact` and
    the restrictions and how they are applied (art. 14) in the terms and the abuse policy. Does DNS hosting, or sending a
    domain's visitors to another address, make the shop a "hosting service" with the duties of art. 16-18 as well?
11. **Our page on a customer's domain** (only in a shop with a service box). While a domain on our nameservers has no website,
    its visitors see a page of ours. It is on from the start; the customer can change what it says or switch it off (terms,
    section 10, and the domain's own page). Is that enough, or must the customer switch it on themselves?
12. **Messages to the owner of a domain that is for sale** are passed on by email with the writer's name and address, and no
    copy is kept. The form says so, and so does the privacy policy under its first table. Is anything else owed to the writer?
13. **Email forwarding** (only in a shop with a service box). Messages to a customer's addresses are passed on to mailboxes the
    customer names, once the reader of each has agreed by a link. A program refuses clear spam and marks the rest that looks
    like it, asking public blocklists about addresses in the message; no copy is kept, and who wrote to which address is
    logged for 30 days (terms, section 10; privacy policy, under its first table).
    - Is the shop then a provider of electronic communications services (Act 917/2014, section 3, 7 §), with the duties of
      confidentiality and of notice that go with it, and is the filtering covered by what that act allows for security?
    - Is the shop a processor for its customer here, and does it need a data processing agreement with business customers?
14. **Domains given to another customer, and new holders** (P66; terms, sections 5 and 9). The receiver accepts the terms and
    the registries' when they take the domains over; what the two have agreed on is left to them. The giver's account may hold
    a domain for somebody else: the terms say that whoever moves a domain to us needs the holder's consent. When a domain
    changes accounts and keeps its holder, the holder isn't asked but told, by email, if they are in neither account. The
    receiver sees the holder's name, address, email and phone number from then on (privacy policy, under "Who else gets your
    data").
    - Is telling them enough, or does the holder have to agree?
15. **WHOIS privacy** (P67; terms, section 7; privacy policy, under "Who else gets your data"; `/domain-rules#privacy`). For the
    endings that leave it to the holder, the customer decides at checkout whether everyone can look up the holder. The box that
    hides them is ticked from the start for a person. For an organisation it isn't, and the sentence below it says that its
    name and contact details will be public, and to give general ones. Later only the account's owner can make a holder
    public, by ticking that the holder agrees; a person who isn't in the account is told by email.
    - Is an unticked box, with that sentence beside it, enough to publish an organisation's contact person (GDPR art. 6), or
      must an organisation be hidden from the start as well?
    - Is the owner's word enough for a holder who isn't in the account, when we tell the holder afterwards?
16. **Orders by a customer's program** (P74; terms, sections 2, 3 and 10; privacy policy, under its first table). A program orders
    through our API with a token its owner made. It has to send the price and the keys of the terms it accepts, the request to
    start at once among them; the confirmation goes to the customer by email like any other. Webhooks tell a server the customer
    names what happens in the account, holders' names included.
    - Is that acceptance binding on a consumer whose program sends it, and does it end the right of withdrawal as a tick at
      checkout does (question 1)?
    - Is the customer alone responsible for what their own server gets?

17. **Credit for inviting others** (P71; terms, section 4; privacy policy, "Invitations" and "A person decides, not a program").
    Off until the seller switches it on. Whoever opens an account through a customer's link, and that customer, get account credit
    once an order has stayed paid for 30 days. It pays for orders and is never paid out, and it goes when the account is closed.
    - Is that clear enough in the terms, and may such credit end with the account?
    - A program refuses the credit by itself when both accounts have the same member, email address, phone number or business. The
      policy says so and offers that a person looks again. Is that a decision under GDPR art. 22, and is the offer enough?
    - Who invited whom is kept for a year after the credit, and neither side learns who the other is. Is our legitimate interest
      in preventing fraud the right basis for comparing the two accounts?
18. **Promo codes** (P71; terms, section 4). The cart shows the regular price beside the new one. A code for every renewal keeps its
    discount for as long as the domain stays, also after the code has ended. Is anything owed under the rules on announcing price
    reductions, which seem to cover goods and not services?

## Times and limits the texts set themselves

None of these comes from a law, so they can be changed: a decision on a complaint within 14 days; a new look at an abuse
decision within 14 days; 30 days' notice of changed terms, of a closed feature and before ending a contract; customers of at
least 18, or with a guardian's consent; account credit that never expires.

## Before the texts are true

- **Data processing agreements** (GDPR art. 28) are needed with the hosting provider, with whoever runs the backup storage and with
  the email provider (Amazon's comes with its terms). The privacy policy says that these companies use the data only for the shop.
- **Settings → Billing** needs the seller's name, address, email and phone number.
- **When VAT is switched on,** VAT IDs are checked in the European Commission's VIES: add it to the privacy policy's table.

## After the review

1. Change the texts in all three languages, raise `version` in each, and seal them (`web/scripts/legal/seal.ps1`).
2. Set `northname.legal.reviewed` to `true` in `web/config/northname.php`: the draft notice goes.
3. Push. New orders accept the new version; each earlier customer has the version they accepted as a PDF in their order
   email, and the history of your releases has every version.
