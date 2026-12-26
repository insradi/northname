# Adding to Northname

What other shops will want first: another registry or wholesaler, another way to pay. Both have one contract, a fake for the tests, and one
place where they are plugged in.

**How to find every place that has to know the newcomer:** add its case to the enum and run PHPStan. It names each `match` that doesn't
handle it yet.

## A registry or a wholesaler

A registry is a class that implements [`App\Registry\RegistryBackend`](../web/app/Registry/RegistryBackend.php). The contract is in its
comments; what matters most:

- **Everything it throws is a `RegistryError`,** and its kind decides what happens next:

  | Kind | When | What the app does |
  |---|---|---|
  | `retryable` | no connection, too many calls, maintenance | tries again, from a minute up to two hours later, seven times |
  | `permanent` | the registry said no: the name is taken, the code is wrong | ends the work and gives the customer the money back |
  | `needsHuman` | trying again isn't safe, and neither is giving up | leaves it to staff |
  | `waiting` | somebody or something else goes on with it | waits for the result |

  **Not knowing whether a registration went through is `retryable`:** before it tries again, the app looks with `info()` whether the domain is
  there already. That works only if `info()` says `object_not_found` for a domain that isn't in the account, and nothing else.
- **`renew()` refuses an expiry date that isn't the present one,** so that a repeated renewal can't add a second year.
- **`check()` leaves out what it couldn't learn.** Customers then see "Try later". A guess would sell somebody a name that is taken.
- **No key, no transfer code and no address with a key in it** in a message: staff read them, and they are kept.
- **Slow registries:** Dynadot takes one call a second from the whole shop. Look at how `DynadotApi` lets calls take turns.

What the registry can do besides goes into small contracts of its own: `HidesHolders` (WHOIS privacy), `TransfersAway`, `HoldsDomains`.

**Step by step**

1. A case in `App\Enums\RegistryBackend`, and a folder `app/Registry/<Name>` with the class and whatever talks to the API.
2. Its credentials as `SettingDefinition`s in `App\Settings\Groups\RegistrySettings`, secrets as `SettingType::Secret`. The page in the admin
   makes itself; add a question to its "Test connection".
3. Plug it in: `BackendManager::extend()` in `AppServiceProvider`.
4. What PHPStan names: how customers read who the registrar is, what a new holder takes, what the public record shows.
5. `config/northname.php`: `renewals.lead_days`, `client_area.max_nameservers`, `name_watch.budgets`, `reconciliation.list_accounts` when it can
   list its domains, `checkout.agreements` when customers have to accept its terms.
6. Costs: a command like `ovh:sync-prices` that fills `tld_costs`, followed by `pricing:check-margins`. An ending without a cost or a
   markup has no price and can't be sold.
7. The privacy policy (`web/resources/legal`) says who gets the holder's details, and so does the
   [processing record](compliance/processing-record.md).

**Tests.** Add the backend to the list at the top of `tests/Feature/Registry/RegistryBackendContractTest.php`, against a stand-in for its API that
keeps a state (`tests/Support/FakeOvh.php` is one). Then tests of its own for each error it gives. If it has a sandbox, try every command there
before you write the stand-in: what documentation says and what an API does are two things.

Endings are then moved to it in the admin (Catalogue → Endings).

## A way to pay

A way to pay is a class that implements [`App\Payments\Contracts\Gateway`](../web/app/Payments/Contracts/Gateway.php).

- **Money that arrives goes through `PaymentSettlement::receive()`,** whatever it is for. It knows part payments, too much, too late, and the same
  payment told twice; give it the gateway's own ID for the payment as the reference.
- **Never believe what the browser or a webhook says.** Check the webhook's signature, then ask the gateway itself what was paid.
- **Where the customer pays on the gateway's page:** a controller with `start` and `return`, as `BtcPayController` has.

**Step by step**

1. A case in `App\Enums\PaymentGateway`; the class in `app/Payments/Gateways`; the rest in a folder of its own.
2. Settings in `App\Settings\Groups\PaymentSettings`, with a constant for the section, and `missingRequired()` in `isAvailable()`.
3. Plug it in: `Gateways::extend()` in `AppServiceProvider`, and its place and name in `App\Checkout\PaymentMethods`. **The order there is the
   law's:** what can involve credit comes last, and nothing is chosen for the customer.
4. A webhook: a route in `routes/webhooks.php` (they pass the staging password by themselves), its signature check, a row in
   `gateway_events` for each delivery, and its address in `App\Monitoring\OutsideWatch`.
5. If customers go to the gateway's page: its address in `SecurityHeaders::paymentServices()`, or browsers stop them.
6. Money back the way it came: a class with `RefundsToOriginalMethod`, built on `OriginalMethodRefunds`, named in `Gateways::refundsFor()`.
   Without it staff refund by bank or to account credit.
7. A nightly comparison in `App\Payments\Reconciliation`, if the gateway can list a day's payments.
8. The gateway in the privacy policy and the processing record.

**Tests** like `tests/Feature/Payments/BtcPayTest.php`: paid, paid in parts, too much, too late, told twice, a forged webhook, refunded.

## Smaller things

| | |
|---|---|
| **Another DNS service** | `App\Dns\DnsProvider`, plugged in with `DnsProviders::extend()`. `BunnyDnsProvider` is an empty one to start from |
| **A DNS template** | a JSON file in `web/resources/dns-templates` and its words in `App\Dns\Templates\TemplateTexts`. Written by you, from the service's own instructions |
| **A guide, or a text about an ending** | three files in `web/resources/guides`; [internals.md](internals.md) has the rules |
| **A call in the API** | an entry in `App\Api\Spec\Endpoints`, a controller, a line in `ApiContractTest` |
| **An email** | a notification, and a sample of it in `EmailTemplatesTest`, which then tries it in every language |
| **Something to watch** | a class extending `App\Monitoring\BaseCheck`, listed in `Monitor::CHECKS`. It answers "unknown" when it can't find out |
| **A table with somebody's details** | a rule in `App\Privacy\RetentionRules` that says when they go |
| **A button for staff** | its name in `StaffActions::ABILITIES`, which says who may press it |

## Another language

1. `web/config/northname.php`, `locales`: the code, its name, and the locale for dates and amounts.
2. `web/lang/<code>.json` and `web/lang/<code>/{auth,pagination,passwords,validation}.php`. `php artisan translations:missing <code>` lists what is
   left. The English sentence is the key; keep every `:placeholder`.
3. `web/resources/{legal,guides,notices}/<code>`, with the same sections as the English ones. The tests compare them.
4. `npm run brand` for the link previews, whose words are in `web/scripts/brand/spec.mjs`.

A shop that sells in fewer languages takes the others out of `locales`.
