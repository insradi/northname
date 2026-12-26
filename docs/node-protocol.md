# Node protocol (server ↔ EPP worker), v1

How server and the Traficom EPP worker on node talk. Message schemas: [`/protocol`](../protocol). Server side: P24 (`web/app/Node`, `web/app/Registry/Node`). Worker: P25/P26 (`/epp-worker`).

## 1. Principles

- **Only node talks to Traficom.** Server never opens an EPP connection, and its IP is not allowed at Traficom. That is the Katakri separation.
- **Node always initiates.** The worker calls server's internal API through the WireGuard tunnel (P03). Nothing on node accepts connections, not even over the tunnel.
- **Server never stores the EPP password.** It is sealed to the worker's public key, so server can't open it again (§6).
- **At-most-once for changes.** A command that changes something at the registry is never handed out twice. If a result is lost, the registry pipeline's next attempt asks the registry what happened before repeating anything (P20).

## 2. Transport

| | |
|---|---|
| Production | `http://10.77.0.1:8080/internal/node/v1/` |
| Staging | `http://10.77.0.1:8082/internal/node/v1/` (8081 is the PowerDNS API on localhost) |
| Encryption | WireGuard (`wg-northname`). No TLS inside the tunnel; every request and response is signed (§3) |
| Allowed from | `10.77.0.2` on `wg-northname` only (nftables + nginx) |
| Format | `POST`, `Content-Type: application/json`, `Accept: application/json`, UTF-8 |

The worker works for **one** environment and holds that environment's signing secret.

## 3. Signing

Shared secret: `NODE_API_SECRET` (64 hex characters). On server it lives in `/etc/northname/secrets/node-api-<env>`; on node, in the worker's `0600` config file (P25).

**Request headers**

| Header | Value |
|---|---|
| `X-Node-Timestamp` | Unix time in seconds; must be within ±300 s of server time |
| `X-Node-Nonce` | 16–64 characters `[A-Za-z0-9_-]`, never reused (server remembers each nonce for 600 s) |
| `X-Node-Signature` | `hex(HMAC-SHA256(secret, METHOD "\n" PATH "\n" TIMESTAMP "\n" NONCE "\n" hex(SHA256(body))))`. No request has a query string: the signature wouldn't cover it, so one that does is refused (P51) |

`PATH` is the request path without the query string, e.g. `/internal/node/v1/heartbeat`. `body` is the exact bytes sent.

**Response header** (on every response that passed verification)

`X-Server-Signature = hex(HMAC-SHA256(secret, STATUS "\n" NONCE "\n" hex(SHA256(body))))`, where `NONCE` is the request's nonce. The worker must verify it and discard unsigned or mismatched responses.

**Rejections:** `401 {"error":"unauthorized"}` (unsigned, bad signature, stale timestamp, replayed nonce), `404` when a request didn't come through the internal vhost, `503` when server has no secret configured. These are not signed.

## 4. Endpoints

### `POST heartbeat`

Send every **30 s**. Schemas: `heartbeat.request`, `heartbeat.response`.

- **Worker sends:** its version, the environment it's configured for (`test`/`production`), EPP session state (`connected`, `error`), and its X25519 public key (`config_public_key`).
- **Server returns:** `epp` = non-secret connection settings from Admin → Settings → Registries (`host`, `port`, `registrar_id`, `username`, `environment`), or `null` while incomplete. The worker (re)connects when these change.
- **No heartbeat for 5 minutes:** server alerts staff once (admin notification, audit log). The next heartbeat sends "back online".
- **A new public key** makes server forget which secrets node had confirmed and asks staff to enter the EPP password again.

### `POST jobs/lease`

Long poll. Request `{ "max": 1..10, "wait_seconds": 0..25 }`; response `{ "jobs": [...] }`. Server answers as soon as jobs exist, otherwise after `wait_seconds`. Keep the HTTP timeout above `wait_seconds` (nginx allows 60 s).

Each job has `id` (UUID), `kind` (`epp` | `config`), `command`, `payload`, `lease_token`, `lease_expires_at` and `deadline_at`. Jobs come in priority order: `domain.check` 10, config 5, others 0.

### `POST jobs/{id}/result`

`{ "lease_token", "status": "succeeded", "result": {...} }` or `{ "lease_token", "status": "failed", "error": { "kind", "code", "message", "retry_after"? } }`.

| Answer | Meaning | Worker does |
|---|---|---|
| `200 {"status":"accepted"}` | stored | done |
| `200 {"status":"duplicate"}` | already stored | done |
| `404` | unknown job | drop it |
| `409` | lease lost | drop it; do not retry |
| `422` | invalid body | log it (without payload) and report `failed` with `needs_human` |
| network error / 5xx | unknown | retry the same body with a **new nonce** until `lease_expires_at` |

### `POST poll-messages` (P26)

One message from the registry's EPP poll queue. Schema: `poll-message.request`: `message_id`, `text`, and optional `queued_at`, `object` (a domain name or contact ID), `remaining`.

- **Server answers** `200 {"status":"accepted"}` or `{"status":"duplicate"}` (same `message_id` again).
- **The worker acknowledges the message at the registry only after such an answer,** so nothing is lost when server is unreachable.
- **The worker forwards a few messages at a time between jobs:** every 5 minutes, or every 20 seconds while a backlog lasts. It uses at most half of its EPP message allowance, so jobs always have room.
- **Server stores every message** (`registry_poll_messages`). Echoes of Northname's own changes ("Domain created", "Contact updated", …) are only kept. Anything else alerts staff and, for a domain in the app, checks it against the registry at once (P43's reconciliation, with a `domain.info` through the worker). Whatever differs goes to Admin → Registry → Registry drift for staff to accept or dismiss; nothing is copied over unseen.

## 5. Job lifecycle

```
pending ──lease──> leased ──result──> completed | failed
   │                  │
   │ deadline passed  │ lease ran out
   ▼                  ▼
expired        read-only command, attempts < 3, before deadline → pending again
               any other command → expired (a late result is still accepted)
```

- **Lease:** 120 s. **Read-only commands** (handed out again after a lost lease): `domain.check`, `domain.info`, `domain.transfer_status`, `domain.list`.
- **Deadline:** the server-side waiter gives up at the deadline: 70 s for EPP commands (a burst can make a job wait up to a minute for the worker's message allowance), 8 s for checks, 10 min for config jobs. The pipeline then retries with backoff. Before repeating a create, renew or transfer, it runs `info` or `transfer_status` first.
- **Cleanup:** payloads (contact data, auth codes, sealed secrets) and results are removed as soon as server has read them, and at the latest one hour after the job finished. Jobs are deleted after 30 days.

## 6. Commands

Payload and result of every command: [`protocol/commands.schema.json`](../protocol/commands.schema.json).

| Command | EPP (RFC 5731 + secDNS, P26) | Result |
|---|---|---|
| `domain.check` | `<domain:check>` (bulk) | `results[]` |
| `domain.create` | contact create/reuse, host create when glue is needed, `<domain:create>` | `domain_info` |
| `domain.renew` | `<domain:renew>` with `curExpDate` = `current_expiry` | `domain_info` |
| `domain.transfer` | `<domain:transfer op="request">`; the nameservers the domain had are put back if the registry has none afterwards (P66) | `transfer_info` |
| `domain.transfer_status` | `<domain:transfer op="query">` | `transfer_info` |
| `domain.info` | `<domain:info>`; **`object_not_found` when the domain isn't sponsored by us** | `domain_info` |
| `domain.update_nameservers` | `<domain:update>` ns add/rem | `{}` |
| `domain.update_contacts` | contact create/update, `<domain:update>` | `{}` |
| `domain.change_holder` (P66) | contact create, `<domain:update>` with the holder's key, or a request for that key | `{state}`: `done` or `key_sent` |
| `domain.add_ds` / `domain.remove_ds` | `<domain:update>` + `secDNS:update` (idempotent) | `{}` |
| `domain.set_lock` | `clientTransferProhibited` add/rem | `{}` |
| `domain.auth_code` | `<domain:info>` authInfo, or generate and set one | `{auth_code}` |
| `domain.list` | the worker's own list / registry report | `domains[]` |
| `config.set_secret` | open the sealed secret, save it to the `0600` config, reconnect | `{key, fingerprint, applied_at}` |

**Contacts:**
- **IDs:** `contact_id` is Northname's ID. Traficom assigns its own contact IDs (`C5195177`) and ignores the one sent.
- **The worker:**
  - reports every registrant record it created or used as `contact_handles` in the results of `domain.create` and `domain.update_contacts`; server keeps them in `contact_registry_handles` and sends the ID back as `registry_handle`
  - remembers the ID and a fingerprint of what it sent, so an unchanged contact costs no EPP message and a changed one is updated in place
- **.fi fields:** `first_name`/`last_name` for people, `registration_number` for organisations. `registry_data` may hold `fi_is_finnish`, `fi_holder_type` (0–7), `fi_identity` (Finnish personal identity code) and `fi_birth_date` (people outside Finland). This is personal data: never logged. An incomplete contact is refused as `contact_incomplete` before anything reaches Traficom.

**How Traficom's registry differs from plain EPP** (its document *EPP interface*, which Traficom gives its registrars, and tested against its test registry in September and December 2026; implemented in `/epp-worker`):
- **One kind of change per `<domain:update>`:** nameservers, DS records, registrant and transfer key each go separately.
- **Nameservers** don't need host objects. One inside the domain itself needs its addresses (`glue_required` otherwise).
- **DS:** adding a record that already exists is an error (2004), so the worker checks first. Removing a missing one is fine.
- **Renewal:** a stale `curExpDate` is refused (2306) → `expiry_mismatch`, needs a person.
- **Transfers:** there is no transfer query, no period, and no `clientTransferProhibited`. Transfers complete at once, so `domain.transfer_status` is an info. A domain moves only with a transfer key its registrar sets (`domain.auth_code` sets a fresh 20-character key), so `transfer_locked` means "has no key" and `domain.set_lock` with `locked: true` removes the key.
- **Registrant change:** a holder with a different business ID or type needs a key Traficom emails to the holder (2003 "transferkey"). `domain.update_contacts` stops there with `registrant_change_needs_key`; `domain.change_holder` asks Traficom to send the key (`pwregistranttransfer` "new") and takes it later as `holder_key`. A key works for a month, and asking again makes the earlier one useless. The email calls it "Siirtoavain / Överföringskod / Holder transfer key" and gives 12 characters. A wrong key is refused within seconds. **Traficom's test registry sends it from `domain@epptest.fi`, a domain without any DNS,** so careful mail servers, our service box among them, turn it away (450); to read one, let that sender in for a moment (tried 2026-12-23).
- **Registrar change:** DS records go with it, says Traficom's document. Whether the nameservers stay isn't said, so the worker looks and puts them back.
- **Domains of other registrars:** 2303, or a stripped info without dates → `object_not_found`.
- **No domain list:** `domain.list` answers `command_not_supported`; reconciliation checks domains one by one.

## 7. Errors

`kind` decides what the pipeline does:

| kind | Pipeline | Typical EPP result codes |
|---|---|---|
| `retryable` | retry with backoff (`retry_after` respected) | connection lost, timeout, 2400, 2500–2502 |
| `permanent` | operation failed; order item refunded | 2302 exists (`domain_not_available`), 2303 (`object_not_found`), 2202 (`auth_code_invalid`), 2304/2305 status prohibits, 2306 policy |
| `needs_human` | parked for staff | anything where neither retrying nor refunding is safe, e.g. a 2xxx code the worker doesn't recognise |

Codes are stable `snake_case`. Messages are shown to staff and must never contain credentials, auth codes or full EPP XML.

The server itself adds `node_offline`, `epp_not_connected`, `node_timeout` (retryable) and `node_environment_mismatch`, `node_bad_result` (needs human).

## 8. Secrets (`config.set_secret`)

1. **Staff enter** the EPP password in Admin → Settings → Registries (authenticator code required). It is refused unless node is online and has published `config_public_key`.
2. **Server seals it** (`sealed = base64(crypto_box_seal(value, worker_public_key))`), draws a random 16-byte `salt`, and keeps only `expected_fingerprint = sha256(salt ∥ value)[0:16]`. The plaintext is never written anywhere.
3. **The worker opens it** with its private key, stores the value `0600`, reconnects, and returns `fingerprint = sha256(salt ∥ value)[0:16]`.
4. **Server compares** the fingerprints. On a match it records "on node since …, fingerprint …" (audited). On a mismatch the job fails with `fingerprint_mismatch`.

The worker's X25519 key pair is generated on node (P25) and never leaves it.

## 9. Environments

The heartbeat's `environment` must match Settings → Registries → "Use the Traficom EPP sandbox" (on = `test`). If it doesn't, server doesn't send EPP jobs, and operations are parked with `node_environment_mismatch`. Development and tests use Traficom's test environment only.

## 10. Worker obligations (P25)

- **Heartbeat:** every 30 s. **Lease:** `wait_seconds` 20, `max` 1, one job at a time. EPP sessions are serial.
- **EPP session** (P25/P26):
  - at most 25 messages a minute; Traficom allows 30
  - a hello after 2 idle minutes: Traficom's test registry dropped quiet connections after about 5, though its document says 30
  - a new session after 40 h
  - a command whose write failed is sent again once after a new login, because the registry never received it; a command whose answer was lost is never repeated
- **Verify** every response signature, and use a new nonce per request.
- **Report** a result for every leased job before `lease_expires_at`, or let it lapse. Never run a job whose `deadline_at` has passed.
- **Never log** payloads, results, credentials, auth codes or full EPP frames. Log command, job ID, result code and duration.
- **Keep** the signing secret, the X25519 private key and the EPP password in `0600` files owned by the `epp` user.
