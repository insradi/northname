# The .fi worker

A small PHP program that takes work from the app and carries it out at Traficom, the .fi registry, over EPP. It runs on a server of its own
(`node`), because the registry asks for that: the client certificate, its key and the EPP password are there and nowhere else, and nothing
connects to that server.

Only registrars accredited by Traficom need it. Everybody else leaves it out, and the app never asks for it.

- **Protocol:** [docs/node-protocol.md](../docs/node-protocol.md), with what Traficom's EPP does differently in § 6. If you came here to write an EPP
  client for .fi, start there.
- **How it works, and its rules:** *The .fi worker* in [docs/internals.md](../docs/internals.md).
- **On a server:** `northname add node`.

It uses no framework and no database. The tests bring an EPP server and an app of their own, over real TLS:

```bash
composer install
vendor/bin/pint --test && vendor/bin/phpstan analyse && vendor/bin/pest
```
