# Security review

The first one, by the project's own authors, on 2026-12-25, before the project was published. It says what was looked at and how, what was found and what became of
it, what is accepted as it is and why, and which rules follow for new code. The next review adds a chapter of its own; nothing here is
taken out.

## What was looked at, and how

- **Read:** the web app (about 95 000 lines in `web/app`, the pages, the scripts for the browser), the EPP worker, the service box's two programs, and
  the installer with every server script. Not line by line everywhere: the parts where strangers' input, money, rights, secrets or
  root meet were read in full, the rest was searched for the patterns that go wrong.
- **Tried, not only thought:**
  - two processes paid from the same credit at the same moment;
  - the live server was asked for a name that isn't the shop's, and got more requests than one visitor makes;
  - a browser walked through a whole demo (search, order, pay, account, admin) with the new policy for browsers switched on;
  - on every server: which files could somebody change who isn't root, who listens, whose keys open the door;
  - the worker's user tried to connect to places it has no business with;
  - the box's agent and a whole backup with its restore ran after each change.
- **Checked on every push since:** all tests, the page checks (which now fail on anything the policy stops), and the lists of known security
  problems in the packages.
- **Not done:** nobody from outside has tested it. Paying with a real PayPal and BTCPay account under the new rule for forms wasn't
  tried.

## What was found, and is fixed

### Serious

| What was wrong | What it allowed | Now |
|---|---|---|
| The search kept its results where the browser could change them, and nobody checked again that a name had the ending whose price it got | Ordering an expensive ending at the price of a cheap one | The browser may only change what was typed; the cart, the checkout and the order each check that the name belongs to the ending (`Tld::gives()`) |
| Two orders at the same moment read the same balance: the lock was there, but the database showed the second one what it had seen before the wait | Spending account credit twice (proved: €10 paid for €20) | The database shows what is true now (READ COMMITTED), and the balance is read under the lock |
| Links in emails took the shop's address from the request, and the server answered to any name | An email of ours with a link for a new password that led to a stranger's server | Links always carry the shop's own address; a request for another name gets no answer |
| The tool's own files on the server could be changed by every user of it, because Windows packs files that way | Somebody who had taken over the web app could have become root the next time the tool ran | Unpacked so that only root may change them. `northname check` looks at it on every host, `infra/test.sh` at the scripts |

### Middling

| What was wrong | Now |
|---|---|
| A signed-in browser could change the account's email address without the password, and nobody was told: with it the account was gone | Password (and code) first; the old address and the account's owners hear of it |
| Sessions elsewhere went on after a new password | They end, and an email says that the password was changed |
| Adding a member or making somebody an owner took one click in an open session | The password first; owners and technical members hear of it |
| No policy told browsers what our pages may load and run | A strict one for customers' pages (no script in a page, nothing from elsewhere, no frames), a looser one for the admin, which is built on scripts in the page |
| The demo's public mailbox showed emails to staff, new passwords among them | It keeps nothing that goes to staff |
| The service box's agent, as root, wrote into a folder that belongs to the user who reads strangers' mail | That user changes its own notes. Root only reads there, and takes nothing from it unchecked |

### Small

| What was wrong | Now |
|---|---|
| Limits counted each IPv6 address, of which one connection has billions | They count the network of one connection (`IpAddress::subscriber()`), in the app and in nginx |
| Guessing passwords for one account from many places wasn't limited, and the answer took longer when an address exists | A limit for each account from places it doesn't know, and the same time either way |
| A name with a line end at its end passed some checks | Patterns end where the text ends (`/D`) |
| The signature between server and node didn't cover what follows a "?" | Such a request is refused |
| An email with parts within parts without end kept the server busy | Ten levels, then it stops |
| The address of a registrar's server could name another port than the one that was checked | Refused |
| Amazon's notices about email could be sent again later | Taken once, and only within a day |
| Owners weren't told when mail for their domain was sent elsewhere | They are, for a new mailbox and for other mail servers |
| A typo in an account number was printed on every order | The check digits are checked (IBAN) |
| Two quick clicks could send a refund twice | One at a time, and looked at again under the lock |
| Some fields took text of any length | They have limits |
| A link could switch somebody to another account without a word | The page says which account it is, and so do cart and checkout |
| Sessions and stored searches from one visitor could fill the memory | nginx limits what one visitor may ask, and a search that finds nothing isn't kept |
| Failed sign-ins kept whatever was typed as an email address, which could be a password | Only an address is kept |
| There were three ways to tell a public internet address, one stricter than the others | One, the strict one (`PublicAddress::is()`) |
| The backup program on the server took any storage address from the app, a folder of the server or an option for `ssh` included. Tried out: restic didn't get as far as running a command, but only by the order of the words | A web address and a bucket, or SFTP with checked parts |
| Root used `git` in a folder of the user who builds releases; a repository's settings can make git start programs | That user runs it |
| The EPP worker could connect to anywhere | To the registry, a resolver and server's API only |
| Email went out over a connection that might have been tampered with before its encryption began | Anything that came too early ends it |
| Servers believed a neighbour's word for a better route, and SSH offered things nobody uses | Neither any more (scripts 01 and 02) |
| nginx can refuse a new configuration without a word, and the scripts took that for a success | They look whether it was taken (`parts/reload-nginx.sh`) |
| Files in the app's storage could be handed out by a signed address, which nothing used | Switched off |
| nginx's error log held whole addresses of visitors who were merely too fast | They are only in the other log, without what follows the "?" |

## Accepted, and why

| What | Why it stays |
|---|---|
| **The admin's policy for browsers allows scripts in the page.** | Filament, which the admin is built with, needs them. Nothing may be loaded from or sent to elsewhere, everything customers write is shown as text, and staff need a second factor |
| **DNSSEC keys aren't changed on a schedule.** | Each zone's key never leaves the server, and changing it is the one step that can take a domain offline. After a leak: switch DNSSEC off and on again for the domain, which waits for the registry and makes a new key |
| **No passkeys yet.** | Password with an authenticator app is there, required for staff. Passkeys are a feature for later, not a hole |
| **Signing up tells whether an address has an account.** | The other way (a silent email) confuses honest people. It is limited to twenty tries an hour for one connection; signing in and "forgot password" don't tell |
| **Staff who may change settings see the last four characters of long secrets.** | So that they can tell which key is in use |
| **The session cookie has no `__Host-` prefix.** | A shop without a domain runs over HTTP, where browsers refuse it. It is secure and closed to scripts wherever there is HTTPS |
| **A demo's mailbox can be read by everybody in the demo.** | That is what it is for. A demo says on every page that nothing in it is real |
| **Horizon's page (queues, owners only) shows in another font.** | It asks for one from elsewhere, and the policy says no |
| **What a backup holds can be read by whoever controls the app that owns the server.** | The app decides where backups go. It has nearly all of those secrets anyway; the rest are keys of the DNS and the other environment |
| **An update trusts whoever controls the project's repository.** | True of every program. Signed versions that `northname update` checks would be better, and aren't there yet |
| **Node:** six points, from the rented server to the missing antivirus | `docs/katakri-node.md` |

## Rules for new code

Those that nothing checks by itself. The rest fails a push.

1. **What the browser sends isn't what we sent it.** A public property of a Livewire component that the page doesn't change is `#[Locked]`. A price is always
   worked out again on the server, for exactly the thing that is ordered.
2. **Money moves under a lock,** and what decides about it is read after the lock is taken, with `lockForUpdate()`.
3. **Pages have no scripts, `style=""` or `<style>` in them.** One that needs more asks for exactly that: `SecurityHeaders::allow()`.
4. **Whatever could take an account or a domain away** asks for the password again (`IdentityCheck` or `password.confirm`) and tells the owners
   (`SecurityAlerts`), at the old address when the address changes.
5. **Limits** count `IpAddress::subscriber()`, never the bare address.
6. **Our server connects to an address somebody else chose** only after `PublicAddress::is()`, and to exactly the address that was checked.
7. **A pattern that lets something into a file, a command or a DNS record** ends with `/D`, and where it is used it is checked again. Commands are lists, never
   text put together.
8. **Root doesn't trust folders of others:** it runs nothing from them, writes nothing into them, and follows no link out of them.
9. **What root unpacks** gets `--no-same-owner --no-same-permissions`.
10. **An alert's title never holds what a customer wrote,** and no secret ever gets into a message, a log or an exception.

## Doing it again

- **On every change:** somebody who didn't write it, with the rules above. A tool such as Claude Code's `/security-review` helps, and doesn't replace them.
- **Before a version that touches** signing in, money, the API, mail that comes in, or anything root runs: read that part again with the rules above.
- **Once a year,** with `docs/compliance/information-security.md`: all of it, and by somebody else if you can.
- **Somebody tells you about a hole?** `docs/runbooks/incidents.md`. Answer at once, fix it, then say what it was.
