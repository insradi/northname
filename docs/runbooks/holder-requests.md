# Runbook: requests from holders, and requests for their data

What staff do when a domain's holder asks for something the client area doesn't do by itself, and when someone
asks for a holder's details. The rules behind each step are in `docs/compliance/obligations.md` (M68 §§ 3.4, 3.7,
3.8; Act 917/2014 §§ 168, 170; Traficom's registrar guide 1.3–1.7; ICANN's Transfer Policy; Dynadot's reseller
agreement 3.2).

**Requests come in writing:** a support request (Account → Support, or `/{locale}/support` for someone without an
account; Admin → Support → Requests, P58), or an answer to one of Northname's emails, which reaches the reply-to address
in Settings → Email. Put such an email into its request with **Add the customer's message**, so the request holds the
whole conversation, and answer from there. A request by phone is fine for talking it through, but act on the written
one. A request from the public form comes from an address nobody has confirmed: § 1 applies in full.

## 1. Before anything: who is asking?

A request that changes who holds a domain, removes it or moves it away is as dangerous as a lost second factor: done
for the wrong person, it gives the domain away. Check the requester the way `docs/runbooks/account-recovery.md` § 1
does:

1. **The holder's details.** Ask for the name, address and phone number of the holder, without saying what is on
   file, and compare with the holder on the domain's page (Admin → Registry → Domains).
2. **Order history.** One of their order numbers, roughly when, how much and how it was paid.

For an **organisation**, the person must also have the right to act for it: the signing right in the trade register
(prh.fi / ytj.fi), or a written authorisation from someone who has it. For an **agent**, a written authorisation from
the holder.

Write down how they contacted us and what matched, as a **note** on the support request (staff only; never emailed).
**Never** write an identity code or a birth date anywhere, notes included.

If anything doesn't match, stop, and don't say which detail was wrong.

## 2. Correct the details of the same holder

- **Address and phone:** the account's owners do it themselves in Account → Holder details.
- **Name, email address or country** (a corrected spelling, a new address, a move abroad): Admin → Registry →
  Domains → the domain → **Correct holder details**. Write the request and your check from § 1 in the note; it goes
  to the audit log.

What follows by itself: the new details go to the registry of every domain that holder has (one `set_contacts`
operation each), the owners and technical members get the "holder details changed" alert when the registries have
it (P49), and a new email address for a .fi or .ax domain gets a confirmation link (M68 § 3.4).

**Only for the same holder.** A different person or organisation, or another identity code or business ID, is a new
holder: § 4. The form refuses nothing, so this check is yours.

**A holder who wants to be hidden** (WHOIS privacy, P67): the account's owners and technical members do it on the domain's
page. A holder who isn't in the account can't, and may take back their yes at any time (GDPR art. 7), so do it for them the
same day: check § 1, then Admin → Registry → Domains → the domain → **Hide the holder**. It works for the endings that allow
it; for the others, tell them that the registry decides. Staff never make a holder public: only the account's owner can.

## 3. The transfer code, on request

The customer normally takes it from the domain's page in the client area: it is shown at once after their password
(and authenticator code), and every showing is audited and alerted (P40, P49).

If they ask in writing instead (they can't sign in, or a new registrar asks for them), check § 1, then give it
within **five working days** for .fi (M68 § 3.8; Traficom calls it the registrar transfer key) and **five calendar
days** for the other endings (ICANN's Transfer Policy). Read it from the registry's own panel and send it **only** to
the holder's email address on file, never to an address given in the request. For .ax, the task page's "Show the
transfer key" (P23); a code from whois.ax is valid for five days.

## 4. A new holder

**Customers do it themselves** (P66): an owner of the account opens the domain's page → "Give it to another holder", with
their password. Or they give the domain to the new holder's own account (tick it in the list of domains → "Move them to
another account"), where the receiver names the holder. Point them there first: most written requests end with that answer.
Admin → Registry → **Holder changes** shows every change, who holds the domain now, who is to, and what went wrong.
**Never use "Correct holder details" for a new holder.**

What happens at each registry, and what is left for staff:

- **.fi** (M68 § 3.7, guide 1.6): nothing for staff. Traficom emails the **holder transfer key** to the present holder's
  address in the registry, and the change waits for it up to a month. The holder enters it through their own link, or gives
  it to the account's owner. **If the holder no longer reads that address,** Traficom's record has to be corrected first
  (§ 2, with the checks of § 1), and then "Have another key sent".
- **.ax:** an .ax task. Check the right (§ 1), have both holders' agreement in writing, make the change at
  portal.whois.ax, and mark the task as done.
- **Dynadot's endings:** the app sends the new holder to Dynadot at once. Dynadot may email both holders to confirm
  (ICANN's Transfer Policy, part II). Afterwards the domain usually can't move to another registrar for up to 60 days.
- **.ovh and other OVH endings:** the operation waits as "needs human". Check the right (§ 1), make the change of owner
  ("trade") in OVH's panel, where OVH asks both parties, and press **Done by hand** on the operation. If it can't be done,
  cancel the operation: the holder stays, and the owners are told.

**A written request** from somebody who can't or won't use the account:

1. Check the right (§ 1).
2. Ask for the new holder's details, as at checkout: identity code or birth date for a person, business ID for an
   organisation.
3. The account's owner must agree. If they can't sign in, help them back in first (`account-recovery.md`).
4. For .fi, once we have the key and the new holder's details, finish within **five working days**.

## 5. Removing a domain

The holder may cancel a domain before it expires (Act § 170(1)(5), guide 1.5). Only the holder or their agent, and
for an organisation someone with the signing right (§ 1). Tell them first, in writing: **it can't be undone and
nothing is refunded** (domains are not refundable), and the name becomes free for anyone.

- **.fi:** delete it in Traficom's e-service.
- **.ax:** delete it at portal.whois.ax.
- **Dynadot and OVH:** delete it in their panel if they allow it; otherwise switch automatic renewal off and let it
  expire (it works until then).

Then record it: `php artisan registry:reconcile --domain=<name>` (as `nn-<env>` in `current`), and in Admin →
Registry → Registry drift accept the registry's answer as **deleted** (P43). The domain stops being renewed or
reminded about.

## 6. Someone asks for a holder's details

Authorities and others with a legitimate interest may ask (Act § 170(1)(10); Dynadot's reseller agreement 3.2). The
request arrives as a report in Admin → Abuse → Reports with the category **Request for registration data**, due for
review within 48 hours; **answer within 72 hours** of its arrival.

1. **Who is asking, and why.** An authority: from its official address or on its letterhead, with the law it acts
   under. Anyone else: who they are, which domain, what data and why (for example a legal claim against the
   domain's use, with evidence).
2. **What to give.** The report shows whether WHOIS privacy hides the holder (P67). If it doesn't, the details are in the
   public record: say so. If it does, nothing changes in what follows.
   - For an organisation holder: its name, business ID and address, which its own register publishes anyway. A contact
     person's name, email address and phone number are personal data, like a private person's.
   - A private person's details only when the law allows: to an authority with the power to ask, or to someone whose
     legitimate interest outweighs the holder's privacy (GDPR art. 6(1)(f)). In doubt, refuse and point them to the
     police or a court.
   - Never an identity code or a birth date, unless a court or an authority with that power requires it.
3. **Answer** by email, then close the report with the outcome **Registration data given** or **Registration data
   refused**;
   the closing email tells the requester in general terms. The report and its audit trail stay (at least two years,
   P57).
4. **Don't tell the holder** who asked, unless the law requires it.

## 7. A message for a hidden holder

Where WHOIS privacy hides a holder (P67), the public record shows an address of Dynadot's privacy service. Dynadot takes out
spam and sends the rest **to the email address of our Dynadot account**, not to the holder. We have promised customers to pass
these on (`/domain-rules#privacy`, terms, section 7):

1. **Which domain** is it about? Admin → Registry → Domains → the domain shows the holder.
2. **Forward it to the holder's own email address** within two working days, as it came. Leave out advertising and spam that
   got through.
3. **Tell the sender nothing** about the holder, not even that it has been passed on. Somebody who wants the details asks for
   them with the report form: § 6.
4. **A report of abuse, or of a name that infringes rights,** is entered in Admin → Abuse → "Add a report" as well.

## 8. Someone asks us to delete their data

- **A customer:** Account → Your data → **Close your account** does it. Closing waits until nothing is running: no
  domain still with us, no unfinished order, no credit or refund on its way, no zone on Northname DNS. Sign-in stops at
  once, and the nightly retention run anonymises them 30 days later (P57). They can download their data on the same
  page first.
- **A holder who isn't the customer:** their details are needed while a domain in their name is with us, because the
  registry has to have them. Once the domain has left, the retention rules remove them by themselves: the identity
  code or birth date after 30 days, the rest a year after last use. Tell them so, in writing, and when.
- **What stays in either case:** invoices and payment records for the time the bookkeeping rules require, the record
  of the emails sent for two years, and closed abuse reports for two years. The privacy policy's table lists every
  period (`/privacy#retention`).

## What this runbook never does

- It never acts on a request that fails § 1.
- It never sends a transfer code, or a holder's details, to an address that isn't the holder's own on file (§ 3) or
  the verified requester's (§ 6).
- It never changes a holder with "Correct holder details" (§ 4).
- It never asks a holder to tell staff their key when they can use their own link.
- It never promises a refund for a removed domain.
