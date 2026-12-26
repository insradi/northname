# Runbook: a customer withdraws from an order

A consumer may withdraw from an order made online within 14 days, without a reason (Consumer Protection Act 38/1978,
6:14-6:19 §). The notice comes through `/{locale}/withdraw`, by email, or in any other clear way: the customer doesn't have
to use the page. What customers are told is on `/refunds` (`web/resources/legal`).

**The clock:** the money must be back within **14 days of the notice**. The alert in the admin gives the date.

## 1. What has happened already

A notice from the page is a support request with the kind **Withdrawal** (Admin → Support → Requests; there is a filter).
The customer has had their confirmation by email, with what they sent and the time.

- **The order hadn't been paid, and the customer was signed in:** it is cancelled already. Nothing to do but answer and
  close. If a payment still arrives, it goes to account credit: send it back (§ 3).
- **Everything else is yours:** a paid order, a partly paid one, a notice about some of an order's domains, or one from
  somebody who wasn't signed in.

A notice that came by email or letter: open a request for it (or use the one it answers), write the notice into it with
**Add the customer's message**, and confirm it by answering with what they sent and when it arrived.

## 2. Is there still a right?

Find the order (Admin → Billing → Orders; the search takes the order number). A notice from somebody who wasn't signed in
names an order number anybody could have typed: check who is asking as in `holder-requests.md` § 1 before you cancel
anything.

| The order | What to do |
|---|---|
| Not paid | The customer owes nothing. Answer, and let the order expire by itself |
| Paid, waiting to be checked (Billing → Orders) | **Reject and refund**, with the money sent back to the payment method. PayPal and bitcoin go back at once. A bank transfer lands on account credit: pay it out (§ 3) |
| Paid, a registry operation waiting (a .ax task, an OVH task, "needs human") | Stop it first: Registry → Registry operations → **Cancel**. That puts the price on account credit; then § 3 |
| Paid, a domain on its way here from another registrar (P66) | The right still runs. For a .com and the like, cancel the transfer in Dynadot's panel: the hourly look then fails the item and puts its price on account credit; then § 3. A .fi transfer is done within minutes, and an .ax one is an .ax task (the row above) |
| Registered, moved to us, renewed or restored, and the order has the agreement `start_now` | The right has ended. Answer kindly with a link to `/refunds#withdrawal`. No refund |
| Registered, but **without** the agreement `start_now` | The customer never asked us to start at once, so the right still runs. Refund it all (§ 3). The domain can't be handed back to the registry: switch automatic renewal off and let it expire, or agree with the customer |
| Some domains registered, some not | Refund the ones that aren't |
| Account credit added, not all of it used | Pay back what is unused (§ 3) |

What the customer accepted, `start_now` included, is on the order's page ("Terms accepted").

**Late?** The period ends at midnight Finnish time 14 days after the order. If that is a Saturday, a Sunday or a public
holiday, the next working day still counts. It is the day the notice was **sent** that matters.

**A business** has no right of withdrawal. The app doesn't know who is a consumer: a holder that is an organisation, or a
VAT ID on the account, usually says so. In doubt, treat them as a consumer.

## 3. Send the money back

The law wants it back **the same way it was paid**, unless the customer expressly agrees to something else:

- **PayPal or bitcoin:** Billing → Payments → the payment → refund to the payment method.
- **Bank transfer:** ask for the account number in the request, then Billing → Payments → refund by bank transfer. Make the
  transfer, and confirm it in Billing → Refunds.
- **Account credit:** refund to account credit.
- **Credit the customer no longer wants:** Billing → Accounts → the account → pay out credit. What they added themselves can only
  go back this way. A bonus for an invitation isn't paid out; the page says how much of the credit is one.

If a cancelled operation has already put the price on account credit, pay that credit out instead of refunding the payment:
otherwise the money goes back twice.

## 4. Answer and close

Tell the customer what you cancelled, what you sent back and how, or why the right had ended, and that they can take it to
the Consumer Disputes Board. Then close the request. It stays three years (`support_requests`), as proof of what was agreed.
