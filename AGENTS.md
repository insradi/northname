# Notes for coding agents

Northname is a domain registrar somebody runs on their own servers: real customers, real money, real domains. This file is short on
purpose. [CONTRIBUTING.md](CONTRIBUTING.md) is for you as much as for people.

**Where things are**

| | |
|---|---|
| `web/` | The app: Laravel, Filament (admin), Livewire, Horizon. Shop, client area, admin, API |
| `epp-worker/` | The .fi worker: a standalone PHP program, no framework, no database |
| `protocol/` | JSON schemas of the messages between those two |
| `infra/`, `northname` | Bash that installs, updates and moves the servers |
| `docs/internals.md` | **How every part works and what it must keep to. Read the part before you change it,** and change the note with the code |

**Rules that are easy to break**

1. **Registries are only called through queued `RegistryOperation`s.** Register, renew and transfer are never repeated without looking at the
   registry first.
2. **Money is integer cents,** moves only through `PaymentSettlement` and `Ledger`, and is decided under a lock.
3. **Secrets, transfer codes and identity codes** never reach a log, an exception, a page or the audit log. Credentials live in Admin →
   Settings, never in `.env` or in code.
4. **A check that couldn't ask says so.** It never reports the alarming answer ("missing", "expired", "free") because something didn't
   answer.
5. **Every text a customer reads** goes through `__()`, in plain words, without the shop's name (`:brand`) and without a price that isn't
   worked out.
6. **No page loads anything from elsewhere,** and none has a script or a style in it.
7. **Nothing names one installation:** no domain, address, account or country in code, scripts or tests. The examples are
   `northname.example`, `192.0.34.x` and the like.
8. The rules at the end of [docs/security-review.md](docs/security-review.md).

**Checking your work:** CONTRIBUTING.md has the commands. Style, analysis and tests have to pass; look at a page you changed in a browser,
on a narrow screen too, and press its buttons. Say what you couldn't check.

**Never** run the installer, `northname` commands or `artisan` against somebody's server unless they asked for exactly that, and never answer
its questions for passwords, keys or a host's fingerprint.
