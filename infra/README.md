# The servers

Everything that touches a server. [`../northname`](../northname) is the program you use; it runs these scripts in the right order, on the right hosts, and
only when they have changed.

| | |
|---|---|
| `setup.sh` | Its steps for installing, adding, moving and restoring |
| `lib.sh` | How it reaches a host, packs the project and remembers where it was |
| `remote.sh` | The server's side of `northname.ps1` |
| `hosts.example.conf` | The one file that says whose shop this is and where its servers are. Yours is `hosts.conf`, which git leaves alone |
| `scripts/` | One numbered script for each thing a host needs. Each may run twice, and says at its top what it does |
| `test.sh` | Tries all of it on your computer, without a server: `bash infra/test.sh` |

Which hosts a shop can have, and what moving one takes: [docs/runbooks/migration.md](../docs/runbooks/migration.md).

**Rules for a new script:** any provider (no fixed address, interface or disk), every host but the server may be missing, only missing packages
are installed, `set -euo pipefail` on a line of its own, and line ends as on Linux. `scripts/28-rehearsal.sh` installs `northname-rehearsal`, which
gives you throwaway hosts to try it on.
