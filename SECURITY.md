# Security

Northname looks after other people's domains, money and identity. If you have found a way in, thank you for telling, and please tell in
private first.

## Telling us

**[Report a vulnerability](../../security/advisories/new)** (the button under *Security* on GitHub). Only the maintainers can read it. If that
doesn't work, open an issue that says only that you have found something, without what it is, and we'll find a way.

What helps: what you did, what happened, what you think somebody could do with it, and the version (`web/VERSION`). A guess is fine. Please try
things on an installation of your own: `northname install` makes a demo in a quarter of an hour. **Never on somebody's shop.**

You'll get an answer within a week, usually sooner. We'll tell you what we make of it and when a repair is out, and name you in the
changelog if you like. This is a project of volunteers: there is no reward to pay.

## Which versions

The newest one gets repairs. `northname update` brings it, and the changelog says first what needs doing.

## If you run a shop

- The page *System → Monitoring* in the admin warns about packages with known holes, and `northname update` brings the repaired ones.
- [docs/security-review.md](docs/security-review.md): what was looked at, what was found, and what is accepted and why.
- [docs/runbooks/incidents.md](docs/runbooks/incidents.md): what to do on the day something has happened.
- Give customers and researchers an address of your own: every shop answers for itself. `security@` under your domain comes in as a support
  request once you have a service box.
