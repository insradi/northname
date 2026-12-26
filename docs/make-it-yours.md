# Make it your own shop

Northname is the name of the software and of the shop it was written for. Yours can be called anything (P75). Nothing in
the code, the scripts or the texts names a shop, its domain or its addresses: all of that is in one file.

## 1. The one file: `infra/hosts.conf`

| Key | What it is |
|---|---|
| `SHOP_NAME` | The name customers see in every page, email, invoice, PDF and logo. Any letters, spaces, `.`, `&`, `+`, `-`; no quotes |
| `SHOP_DOMAIN` | Your domain, registered already. The site is there and at `www.`, staging at `staging.`, the nameservers are `ns1.` and `ns2.` under it, and email comes from `noreply@` unless you say otherwise |
| `SHOP_COUNTRY` | The country you sell from, two letters. If you charge VAT, its rate is the domestic one |
| `ADMIN_EMAIL` | Your address for Let's Encrypt. Customers never see it |
| `STAGING_USER` | The user name that opens staging (empty: `staging`). Its password is made on server |
| `SES_DKIM` | Only for email through Amazon SES: the domain's three Easy DKIM tokens |
| `DEMO` | `yes` makes staging a demo: registry, payments and emails are made up (§ 15). Production never is one |
| `SERVER_V4`, … | The servers. Only the first is needed. Without `NS1_V4` and `NS2_V4` it answers for its domains itself. Leave `NODE_V4` empty if you aren't a .fi registrar: nothing then asks for node or watches it. Leave `BOX_V4` empty for a shop without a service box: customers are then not offered web and email forwarding, their domains never show a page of yours, and your own domain takes no email |

`./northname install` asks for the first four and fills them in. The file belongs to your installation and never to the project:
git leaves it alone.

**Changing one later:** edit the file, then `./northname run` with `04-app-stack.sh`, `05-powerdns-primary.sh` (both on server) and
`06-powerdns-secondary.sh` (on ns1 and ns2), and `./northname update --here`, which also draws the logos with the new name. A new
**domain** also needs certificates (`11-tls-certificates.sh`, then `04` again), and its nameservers and DS record at its registry. The
old domain's zone stays in PowerDNS until you delete it.

## 2. Texts

- **The name** is `:brand` in every translated sentence, in the legal texts (`web/resources/legal`) and in emails; the
  translator fills it in. Finnish joins it to the next word (`:brand-tili`), so any name works without inflecting it.
- **In code** use `App\Support\Brand`: `name()`, `domain()`, `country()`, `nameservers()`, `tagline()`, `fileName()`.
- **What you register yourself** is worked out from the catalogue. The site calls the shop a registrar only for active
  endings that go through the .fi registry or the .ax forms; switch an ending on or off in Admin → Catalogue → Endings and the
  front page, the footer, the domain rules and the contact page follow. A new shop has .fi on if you said that you are a registrar
  there, and .ax off, because that takes an agreement with the Government of Åland.
- **The legal texts are drafts for a seller in Finland** who uses the .fi, .ax, OVH and Dynadot registries. Have them
  rewritten for your country and your registries, then seal them (`web/scripts/legal/seal.ps1`).
- **The privacy policy says where your servers, your backups and your email provider are** (in the EU) without naming the companies.
  Change what isn't so, write their names in if you like, and keep [your own record](compliance/processing-record.md) in step.
- **Who the seller is** (name, address, email, phone) is in Admin → Settings → Billing.
- **Languages:** English, Finnish and Swedish. Another one, or fewer: *Another language* in [extending.md](extending.md).

## 3. Logo and colours

- **The same design with your name:** nothing to do. A build sees that the files in the repository are for another shop
  (`web/resources/brand/made-for.json`) and draws them again: logos, icons, link previews, email and invoice logos.
- **Colours, the arrow and the typeface:** `web/scripts/brand/spec.mjs` for the files, `web/resources/css/storefront.css`
  for the site, `app/Filament/NorthnameColors.php` for the admin, and the first lines of `resources/views/service-box/page.blade.php`
  for the page your customers' domains show while they have no website (it loads nothing, so it has its own). Then
  `npm run brand`.
- **A logo of your own:** put your files in place of those in `web/public/brand`, `web/public` (favicon, app icon,
  `site.webmanifest`) and `web/resources/brand`, under the same names, and write your name, domain and country in
  `made-for.json`: then no build touches them. The mark in the site's header is drawn in
  `resources/views/layouts/storefront.blade.php`.
- **A name the typeface has no letters for** (Greek, Cyrillic) gives a logo without the name; use one of your own.

## 4. VAT

Off until you switch it on in Admin → Settings → Billing. The rules are the EU's: the seller's own country, reverse
charge for businesses, the customer's rate through OSS for everybody else in the EU. For a seller outside the EU it
refuses to charge anything. **Check the rates in Admin → Billing → VAT rates first.**

## 5. Email, if you have a service box

- **Your own domain's mail comes to the box** (`05-powerdns-primary.sh` publishes the MX record). `support@`, `abuse@`,
  `postmaster@`, `hostmaster@` and `security@` reach the admin by themselves. For people of yours, such as `anna@`, write in
  Admin → Settings → Email forwarding which mailbox each goes to. If somebody else receives your domain's mail, change the
  MX line in that script, or it takes your record out.
- **Then set Settings → Email → Support address** to `support@` your domain, so that customers can answer by email.
- **The blocklists the spam filter asks** each have terms of their own, and a shop is a commercial user. Those that are on
  from the start allow a small shop to ask for free; Settings → Email forwarding says what each one wants. Rspamd's own
  feeds are for non-commercial use, and the box can't even reach them.
- **Limits:** forwarded mail leaves through the same connection as your order emails unless you enter another one. Keep "all
  domains together" well under what your mail provider lets you send in a day.

## 6. Names customers have you watch

- **How many** an account may watch is in Admin → Settings → Registries, 25 from the start.
- **The registries' public records are asked in your name.** Each has terms, and all of them forbid high volume. The
  limits in `config/northname.php` (`name_watch.budgets`) keep well below that; raise them only if you know that the
  registry agrees.
- **Servers whose terms forbid keeping even one answer are left out** (`rdap_left_out`, read on 2026-12-23): .ovh, .shop,
  CentralNic's sixty endings and others. Customers then see only whether such a name is free. If a registry gives you its
  permission, take its server off that list.

## 7. Domains that move

- **A transfer of a .fi or .ax domain costs you nothing** and adds no time, so the catalogue has it at €0. Your markup rules
  make a price of that: with a minimum margin or prices that end in .99 it isn't nothing any more. To offer it free, add a
  rule for the ending and the action "transfer" with no markup, no minimum margin and no rounding.
- **How much at once** is in `config/northname.php` (`portfolio`): 200 domains in one go, 100 pasted transfers, 20 offers a
  day from one account.
- **Customers unlock their domains themselves** when they want to leave. Dynadot's documentation says that its API does this
  only for accounts that have agreed to its "skip lock" terms. If yours hasn't, the work waits for you in Admin → Registry
  operations: unlock the domain in Dynadot's panel and press "Retry now". Do it the same day; the registries' rules give
  you five.

## 8. WHOIS privacy, if you sell through Dynadot

- **It costs nothing** at Dynadot, and which endings allow it is read from its price list every night. If Dynadot ever writes a
  price there, the switch disappears for that ending instead of promising what isn't free.
- **Leave the default privacy of your Dynadot account on "Full"** (My Domains → Domain Defaults): a new domain has it for the
  few seconds until the shop has sent what the customer chose.
- **Give your Dynadot account the address of a mailbox a person reads.** Messages to holders who are hidden come there, and you
  have promised to pass them on (`docs/runbooks/holder-requests.md` § 7).

## 9. The API your customers' programs use

- **It is there from the start** and carries your name, at `https://your domain/api/v1`, with its pages at `/developers`. The
  terms of service allow it, and say that you can stop a token or a webhook that does harm (Admin → Billing → Accounts → the
  account).
- **How much a program may call** is in `config/northname.php` (`api`): 120 calls a minute with one token, 300 for an account, 10
  of them orders. Checking names has the budget of the shop's search, because it asks the same registries.
- **Everything is paid from account credit,** so a program can't spend more than the customer has paid in.
- **Behind a proxy or a CDN,** the app has to see the caller's own address, or tokens limited to certain addresses stop working
  and every alert about a new address names your proxy.

## 10. Guides, a page for each ending, and free tools

- **Prices take care of themselves:** the guides and the endings' pages read them from your catalogue, and an ending you don't
  sell has no page.
- **When a registry stops giving out new names,** as OVH has done with .ovh, switch off "New registrations" for that ending
  (Admin → Catalogue → Endings) and leave "Sold in the storefront" on: nobody can order a new name any more, and the names your customers
  have are renewed as before.
- **The guides** are plain text in `web/resources/guides`, one file per language. They say "we" and never your name, and what
  they say about transfers, email forwarding and your own registries follows your settings. A text about an ending you know
  well is three files called after it (`en`, `fi`, `sv`) in `endings/`; the ones for .fi and .ax were written for a shop that
  registers them itself.
- **What each ending's page says about who may have one** comes from two lists in `config/northname.php` (`guides`). For an
  ending in neither, it says that the registry decides.
- **The free tools ask other people's servers from yours.** The limits are in `config/northname.php` (`tools`): 20 look-ups a
  minute for one visitor, 5 at the same time for everybody. More of them at once need more PHP workers
  (`04-app-stack.sh`), or your shop gets slow while somebody looks things up.
- **The WHOIS lookup** has the visitor's own browser ask the registry, so that page may connect to any `https:` address, and only
  that one.
- **Search engines** find everything in `/sitemap.xml`. Give its address to Google's and Bing's tools for site owners once the
  site is open.

## 11. Promo codes, and credit for customers who bring others

- **Promo codes** are in Admin → Catalogue → Promo codes, and there are none until you make one. A code may sell below cost: the
  page tells you when you save it, and a check does every day.
- **"Every renewal" is a promise you can't take back.** A domain ordered with such a code keeps the discount for as long as it
  stays with you, also after the code has ended. For a promotion with an end choose "the first year only".
- **A limit for each customer** is worth setting: without one, somebody can order a hundred domains with the same code.
- **Invitations are off** until you switch them on in Admin → Settings → Billing. Both sides get account credit 30 days after the
  new customer's order was paid; the time and the other limits are in `config/northname.php` (`invitations`). The terms of
  service mention it only while it is on.
- **Keep the least order well above the two credits together,** or somebody earns by inviting themselves in ways the comparison
  of accounts can't see. In doubt it waits for you in Admin → Billing → Invitations.
- **Ask your accountant how such credit is booked.** It is given, not paid in, and the yearly export shows it on a line of its
  own.

## 12. Before the first customer: who looks, and who stands in

- **Somebody has to look at the shop from outside:** a server that is gone sends no alert. The service box does it by itself; for
  a shop without one, any other Linux machine or an uptime service will do. It takes ten minutes
  (`docs/runbooks/monitoring.md` § 1), and the monitoring page says when nobody does.
- **Enter addresses under "Monitoring alerts to"** (Admin → Settings → Email) that don't depend on the shop's own servers.
- **What waits in the admin is emailed to each of your staff** at their own address, only the headlines. Settings → Email switches
  that off, and Security → Staff for one person.
- **Write the sheet of paper** for whoever stands in for you, and practise a recovery (`docs/runbooks/continuity.md` § 1,
  `drills.md`). Our renewals reminds you a month after the installation, and every half year.
- **The usual texts of notices to customers** (terms that change, a shop that closes, maintenance, an incident) are in
  `web/resources/notices`, one file per language. They were written for a seller in Finland, like the legal texts. How long before
  the day customers have to hear is in `config/northname.php` (`notices`).

## 13. What keeps the software's name

Things customers never read: PHP namespaces and class names, `config/northname.php`, the admin's own explanations, system
users, folders (`/etc/northname`, `/srv/northname`), services, databases, the catalog zone `catalog.northname.invalid`
and the `northname` block in the DNS templates. Renaming them gains nothing and makes every update harder. Invoices are
numbered `NN-2026-000001`; the letters are `InvoiceIssuer::INVOICE_SERIES`, to be changed before the first invoice or
never.

## 14. Your own changes

- **How everything works** is in [internals.md](internals.md), part by part, with the rules each part keeps to. Read the part
  before you change it.
- **Keep them in commits on a branch of your own.** `./northname update` refuses to run over changed files; merge the new version into
  your branch and install the result (`docs/runbooks/migration.md` § 12).
- **Browsers are told to load nothing from elsewhere** and to run no scripts that stand in a page (P51). So a script or a style goes into a
  file under `web/resources`, not into the page; and a page that must load something from another company says so itself, with
  `SecurityHeaders::allow()`. That company then sees your visitors, and belongs into the privacy policy. The rules for code that
  touches money, sign-ins or files are at the end of [security-review.md](security-review.md).
- **`./northname push web "what changed"`** tries a change on your server before anybody sees it: code style, analysis, every test, each
  page in a browser. Then it is on staging. `./northname promote` puts it into production.
- **No PHP is needed on your computer.** The tests run on the server, so allow it 8 GB of memory if you change code there.

## 15. A demo

- **For looking around, or for showing somebody.** Its registry sells every name but a few, its payment page asks you what should arrive,
  and the emails it would have sent are on the site. "What you can try" at the top of every page lists the rest.
- **It has a password,** because everybody who can open it can read its emails, sign-in links included. If you take the password
  away (`04-app-stack.sh`), let nobody type anything real into it.
- **What a demo has is never real afterwards:** `./northname demo off` deletes its customers, orders, domains and settings before the shop can
  start. Staff keep their sign-in.
- **It can't be switched on in production,** whatever `infra/hosts.conf` says.

## 16. How it is kept that way

- `TranslationsTest` fails when a customer-facing text has the name or the domain written into it.
- `AnotherShopTest` runs the app as "Esimerkki Domains" in Estonia (`tests/Fixtures/another-shop.conf`), and
  `EmailTemplatesTest` sends every email in its name. Both fail on any trace of Northname.
