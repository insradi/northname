# Runbook: a customer lost their second factor

When a customer can't sign in because they lost their authenticator app **and** their recovery codes, staff can
remove their two-factor authentication. This is the most dangerous thing staff do for a customer: done for the wrong
person, it hands them the account and every domain in it. So it is slow on purpose, announced to everyone on the
customer's accounts, and audited at every step (P49, `App\Security\AccountRecoveries`).

**A forgotten password is not this.** The customer resets it themselves from "Forgot your password?" on the sign-in
page. This runbook is only for a lost second factor.

## 1. Before anything: who is asking?

Never start a recovery from an email or a chat message alone: whoever writes to us may have taken over the
customer's mailbox. Ask the person to contact us, then check who they are against what only the real customer would
know. Both checks are required; the admin panel refuses to start a recovery without them.

1. **Holder details.** Ask for the name, address and phone number of the holder of one of their domains, without
   saying which domain or what is on file. Compare with the domain's holder in Admin → Registry → Domains (or the
   account's contacts). Close is not enough: the street address and phone number must match.
2. **Order history.** Ask for one of their order numbers (the eight characters in the order email, e.g. `3F9A1C2B`),
   roughly when it was placed, its amount, and how it was paid. Compare with Admin → Billing → Orders.

Write down in the recovery's notes **how they contacted us and what matched** ("phoned from +358…; holder address and
the September order matched"). **Never** write an identity code, a birth date or a card number in the notes.

If anything doesn't match, stop. Tell them politely that we can't verify it this way and that they can try again
with the right details. Don't say which detail was wrong.

## 2. Start the recovery

Admin → Security → 2FA recoveries → **Start a 2FA recovery**:

- the customer's sign-in email,
- tick both identity checks you did,
- the notes from step 1.

What happens at once:

- The recovery waits **72 hours** (`northname.security.recovery_wait_hours`).
- **Everyone on the customer's accounts is emailed**: the customer and every member of every account they are in.
  Each email has the person's own link to cancel the recovery. A real customer ignores it; if someone is trying to
  take the account over, the real people get three days to stop it.
- The start is audited (`security.recovery_opened`).

Tell the customer it takes three days, and why.

## 3. While it waits

- **If someone cancels it from their email,** the recovery stops, the customer is told, and staff get a notification
  in the admin panel. Don't just start another one. Contact the customer and the person who cancelled, and find out
  why.
- **If the customer finds their codes after all,** cancel it in the admin panel with the reason.
- Staff can cancel it too, with a reason, if anything about it feels wrong.

## 4. Complete it

After the waiting period, the **Remove two-factor authentication** action on the recovery page is enabled (it is
refused before, whatever the button says). Completing it:

- removes the customer's authenticator secret and recovery codes, so the password alone signs them in;
- alerts the customer and the owners and technical members of their accounts that two-factor authentication was
  removed by support after a recovery;
- is audited (`security.recovery_completed` and `two_factor.removed_by_staff`).

Tell the customer to sign in and **turn two-factor authentication on again straight away** (Account → Security).

## What this runbook never does

- It never resets a password: the customer does that themselves by email.
- It never shows, reads out or emails a transfer code, a recovery code or a password.
- It never shortens the waiting period. If a domain is about to be lost, lock it at the registry instead
  (Admin → Billing → Accounts → Freeze locks every domain in the account).
- It is not for staff sign-ins: staff two-factor authentication belongs to the admin panel.
