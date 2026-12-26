# Contributing

Thank you for looking in here. Bug reports, corrections, translations, new registries and payment methods are all welcome. For something
large, open an issue first, so that nobody writes for a week what somebody else has half done.

**Found a security hole?** Please don't open an issue: [SECURITY.md](SECURITY.md) says how to tell in private.

## Finding your way

- [docs/internals.md](docs/internals.md): how every part works, and the rules it keeps to. **Read the part before you change it, and change
  the note together with the code.**
- [docs/extending.md](docs/extending.md): adding a registry, a payment method, a DNS service, a template, a language.
- [docs/make-it-yours.md](docs/make-it-yours.md): what a shop changes without touching the code.
- [docs/milestones.md](docs/milestones.md): what the numbers in comments mean, as in "(P62)". New work needs none.

| Folder | What it is |
|---|---|
| `web` | The app: PHP 8.4, Laravel, Filament, Livewire, Horizon; plain CSS and hardly any JavaScript |
| `epp-worker` | The .fi worker: plain PHP |
| `protocol` | The messages between the two, as JSON schemas |
| `infra`, `northname`, `northname.ps1` | Everything that touches a server, in bash |

## Trying your change

Any of these three. The first needs nothing on your computer.

**1. Open a pull request.** GitHub runs every check there is, with the versions a real server has: code style, static analysis, all tests, and
every page in a browser for accessibility and weight.

**2. On your computer.** PHP 8.4 with `bcmath curl dom gd gmp intl mbstring pcntl pdo_mysql pdo_sqlite redis sodium zip`, Composer, Node 20 or
newer, and MariaDB. In `web`:

```bash
composer install && npm ci && npm run build
export DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_DATABASE=northname_test DB_USERNAME=... DB_PASSWORD=...
export APP_KEY=base64:$(openssl rand -base64 32)
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=2G
vendor/bin/pest                     # about ten minutes; vendor/bin/pest tests/Feature/Dns is a part of it
bash scripts/quality/pages.sh       # every page in a browser; CHROMIUM_PATH says where yours is
```

The database is emptied by the tests, so give them one of their own. In `epp-worker` the same three programs, without a database. The
scripts have their own check: `bash infra/test.sh`.

**3. On a server of your own** that `northname install` has set up: `./northname push web "what changed"` runs the same checks there and puts the
change on staging.

## What we look at

- **Tests.** A bug gets a test that fails without the repair. Registries and payment methods have a fake each, so nothing outside is
  ever called by a test.
- **Code** follows what is around it. Pint settles the style, PHPStan runs at level 6. Comments say why, not what.
- **Servers** are changed by the numbered scripts in `infra/scripts` only. Each may run twice without harm, works at any provider, and keeps to
  bash 3.2 and plain tools where a Mac runs it (`northname`, `infra/lib.sh`, `infra/setup.sh`).
- **Nobody's own details:** no real domain, address, account or person in code, tests or screenshots. Use `northname.example`, `esimerkki.fi`,
  `192.0.2.1`.
- **The security rules** at the end of [docs/security-review.md](docs/security-review.md). Most are checked by themselves, ten are not.
- **People first.** Customers read plain language, pages meet WCAG 2.2 AA, a price for the first year stands beside the price of the
  next.

## Texts and languages

The shop speaks English, Finnish and Swedish. **You only need English.** Write the sentence in the code, `__('Your order is paid.')`, and say in
the pull request that translations are missing: the check lists them and lets them pass there. Whoever merges adds them, because a
version isn't made without them. `php artisan translations:missing` shows the same list.

If you speak Finnish or Swedish, corrections are especially welcome. `:brand` stands for the shop's name and never gets an ending; in Finnish
it is joined to a word (`:brand-tili`).

Legal texts (`web/resources/legal`) and guides (`web/resources/guides`) keep the same sections in all three languages. Change what you can and
say what is left.

## Licence

Northname is under the [MIT licence](LICENSE), and so is what you send in. Only send what you wrote yourself or may pass on, and name the
source of anything else. Templates from the Domain Connect repository carry no licence, so they can't come in here.
