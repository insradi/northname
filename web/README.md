# The app

The shop, the client area, the staff's admin (`/admin`) and the API, in one Laravel application. How each part works and the rules it keeps to:
[docs/internals.md](../docs/internals.md). How to run the checks: [CONTRIBUTING.md](../CONTRIBUTING.md).

| | |
|---|---|
| `app/Registry` | One contract for all registries, the queue every call goes through, and the adapters: `Dynadot`, `Ovh`, `Ax`, `Node` (.fi) |
| `app/Checkout`, `app/Payments`, `app/Billing` | Orders, ways to pay, account credit, invoices, VAT, refunds |
| `app/ClientArea`, `app/Portfolio`, `app/Renewals` | What customers do with their domains |
| `app/Dns`, `app/Health`, `app/Forwarding`, `app/MailForwarding` | DNS hosting, checks, web and email forwarding |
| `app/Filament` | The admin |
| `app/Api` | The API, its webhooks and their description |
| `resources/{legal,guides,notices}` | Texts, one file per language |
| `service-box/` | What runs on the service box: plain PHP, nothing of the app |
| `outside/` | The script that watches a shop from another machine |
| `scripts/` | Brand files, and the page checks |

Main packages: Laravel 13, Filament 5, Livewire 4, Horizon 5, brick/money, dompdf; Pest 4, Larastan 3 and Pint for the checks.

`VERSION` is the version of the whole project.
