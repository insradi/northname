# Runbook: a security incident

What to do when something threatens the shop's registrar or DNS service: a break-in, a leaked credential, an outage
that stops domains from working, data seen by someone who shouldn't have. The duties behind it: M68 §§ 5.5 and 6 and
Act 917/2014 § 170(1)(7) as a .fi registrar, the Cybersecurity Act 124/2025 §§ 11–14 as a DNS service provider, and
GDPR articles 33–34 for personal data. They are the duties of a shop in Finland: look up your own country's. The risks it answers are
in `docs/compliance/information-security.md` § 9.

## Who

**The owner runs incidents**: decides, acts and reports, and is the registrar's security contact at Traficom. When the owner can't be
reached, whoever is on the sheet of `continuity.md` § 1 stands in.

| Who | Contact | For |
|---|---|---|
| Traficom, National Cyber Security Centre | Traficom's online incident form (*Tietoturvahäiriöilmoitus*), or cert@traficom.fi; by phone in serious cases, to the number Traficom gave registrars | Incident notices (§ 4) |
| Traficom, .fi technical | fi-domain-tech@traficom.fi | EPP, DNSSEC and the .fi zone |
| The .ax registry | whois.ax | .ax domains |
| Dynadot | Support in the Dynadot account | The API key, the reseller account, gTLD domains |
| OVH | Support in the OVH account | OVH keys and domains |
| The servers' provider | A ticket in its panel; the machine's console there | The servers, the network |
| Amazon Web Services | Support in the AWS console | SES and SNS |
| PayPal, BTCPay | Their dashboards | Payment credentials |
| Data Protection Ombudsman | tietosuoja.fi, breach notification form | Personal data breaches |
| Police | poliisi.fi | Crimes: break-ins, fraud, extortion |

## 1. Write it down

Start a note at once and keep adding to it: when it began, when we learned of it, what was seen, what was done and
when. It becomes the notices in § 4 and the report at the end. Keep it with the project (`docs/incidents/` is the
place, one file per incident, `YYYY-MM-DD-short-name.md`), but **never put a secret, an identity code or a customer's
full details in it**: name the account or domain instead.

## 2. Is it significant?

Report it (§ 4) if it hits any of these, or if unsure:

- the shop's own services or production systems: someone got in or tried hard, a vulnerability or misconfiguration
  that exposed them, a credential leaked;
- customers' security or data: personal data, transfer codes, domains moved, nameservers or DNS changed by someone
  else;
- the .fi zone, directly or through us (a wrong DS record at Traficom, a flood of bad changes);
- DNS service: ns1 and ns2 stop answering, or answer wrongly, for customers' zones for a considerable time;
- anything that keeps coming back, lasts unusually long, looks deliberate, or can't be fixed by us alone.

## 3. Contain it

Stop the damage first, then find the cause. Keep evidence: don't wipe a server before its logs are saved.

| What happened | First moves |
|---|---|
| A credential leaked (Dynadot, OVH, PayPal, BTCPay, SES) | Replace it with the provider and enter the new one in Admin → Settings (the old one stops working when revoked). For Dynadot, check its IP allowlist still names only server. Look through the provider's own log for use |
| A staff account misused | Take its staff role away (Admin → Security → Staff), reset its password and 2FA, read the audit log for what it did |
| A customer account taken over | Freeze the account (Admin → Billing → Accounts: it locks every domain), revoke its API tokens and remove webhooks nobody knows on the same page (a new password doesn't end them), tell the owners, follow `account-recovery.md` for getting it back |
| A customer's API token has leaked | The customer revokes it (Account → API), or you do on the account's page; it stops at once. The audit log shows what was done with it (`api_token` in the context), and Admin → Billing → Orders what was ordered |
| Somebody tells us of a hole in the software | Thank them, and answer within a day. Try it on a rehearsal (`infra/scripts/28-rehearsal.sh`), never on the live shop. Look in the logs whether it was used: if so, § 2. Fix it, then add it to `docs/security-review.md` |
| A domain moved or changed without the holder | Freeze the account; ask the registry to lock or reverse (Dynadot support, Traficom, the .ax registry); Admin → Registry → Registry drift shows what differs |
| server broken into | Firewall it off or stop it in the provider's panel; rebuild on a fresh server from the last backup (`migration.md`, choice 2, "still running": n); replace every secret in `/etc/northname/secrets` and `APP_KEY`-protected setting |
| node broken into | Stop the worker (`systemctl stop northname-epp-worker@staging` and any other instance); tell Traficom so it blocks the EPP certificate; make new keys (`infra/scripts/14`), upload the new certificate, send a new EPP password |
| ns1 or ns2 down or wrong | Check that the other one answers (`dig @<its address> <domain> SOA`); `systemctl status pdns` on it; zones come from server's catalog, so a replaced one fills itself (`migration.md`, choice 2) |
| DNSSEC broken for a zone | Don't pull the DS in a hurry: check with `delv` what fails. A key problem is fixed on server; a wrong DS at the registry is removed there (Admin → DNS → Zones shows the state) |
| Email stopped (SES suspended) | Notices, alerts and links stop. Put another SMTP provider in Settings → Email; nothing else changes |

## 4. Tell the ones who must be told

One report to Traficom can cover both roles; say that the shop is both a .fi registrar and a DNS service provider.

| Who | When | How | What |
|---|---|---|---|
| **Traficom, as registrar** (M68 § 6, Act § 170(1)(7)) | **Within 24 hours** of learning of it; complete it **within three days** | The online form or cert@traficom.fi | How long it is expected to last, its effects, what was fixed, what stops it recurring, and its cause and how it happened when known |
| **Traficom, as DNS service provider** (Cybersecurity Act §§ 11–13) | **Early warning within 24 hours**; **notification within 72 hours**; an intermediate report if asked; **final report within a month** of the notification | The same | Early warning: whether it looks deliberate or unlawful, and whether it can affect other countries. Notification: the first assessment, its severity and impact, any signs of the attack. Final: a full description, the cause, what was done, the effect across borders |
| **Customers concerned** (Cybersecurity Act § 14) | Without undue delay | Admin → Support → Notices, the kind "A security incident": it goes to the owners and technical members of every account, or only of those that have the domains you list, and stands on every page of the site for as long as you say. While email is down, the site alone | What happened, what it means for them, what they can do themselves |
| **Data Protection Ombudsman** (GDPR art. 33) | **Within 72 hours**, when personal data was lost, changed or seen, unless it is unlikely to harm anyone | tietosuoja.fi's form | What data and whose, the likely consequences, what was done |
| **The people whose data it is** (GDPR art. 34) | Without undue delay, when the risk to them is high | Email | The same, in plain words, and what they should do |
| **The provider involved** (Dynadot, OVH, Traficom EPP, PayPal, BTCPay, AWS, the servers' provider) | At once | Its support | That its credential or service is involved |

If a crime was committed, report it to the police as well.

## 5. Recover and learn

1. Bring the service back and check it works: the deploy health check, `php artisan registry:reconcile` (every
   registry agrees), `php artisan own-renewals:check`, `dig` and `delv` on the shop's domain and a customer zone, a test
   email (Admin → Settings → Email).
2. Finish the note: the timeline, the cause, what fixed it, what changes so it can't recur. If the shop had to be brought
   back from its backup, write that down in Admin → System → Drills too (`northname restore` does it by itself).
3. Send the reports still due (§ 4).
4. Update the risk register (`information-security.md` § 9) and this runbook.
