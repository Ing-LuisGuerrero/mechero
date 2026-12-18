# Terminal capacity before release

**Leave terminal entry closed until the target deployment has been measured and its limits reviewed.** The development trial below shows why: the lower test limit rejected legitimate requests at another restaurant. The higher limit admitted the same workload but left little CPU headroom. Neither is a deployment recommendation.

## Application controls

Configure all five positive integer values together. Missing or invalid settings deny entry with 503, except that local development and tests may leave every value blank. These are admission budgets per database second, not employee retry rules.

| Setting                        | Scope                                                                                                                                        |
| ------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------- |
| `TERMINAL_UNPAIRED_SOURCE_RPS` | Unpaired terminal traffic by request IP. Verify trusted proxies before use. Authorized terminals sharing the same network bypass this check. |
| `TERMINAL_PROFILE_RPS`         | Per operation class, per terminal browser or Dashboard session. Changing the selected employee does not change the bucket.                   |
| `TERMINAL_PAIRING_RPS`         | Aggregate mode entry, pairing creation, retrieval, Dashboard lookups and confirmations, and finalization.                                    |
| `TERMINAL_SCREEN_RPS`          | Aggregate authorized selection, status and activity checks. Include visible-tab polling and deliberate input when sizing this budget.        |
| `TERMINAL_UNLOCK_RPS`          | Aggregate authorized unlock requests before employee lookup and expensive PIN work.                                                          |

An atomic database upsert admits or rejects each request at each gate, even across processes. The application counts attempts before the Dashboard transaction so a rolled-back review cannot erase its cost. Each bucket holds an HMAC, period and count. `employees:prune` removes expired buckets hourly. No raw address, credential, name or PIN is stored in them. A full bucket returns 429 with `Retry-After: 1`. Lock, remote revocation, cancellation and exit remain available. The five-failure, five-minute employee/restaurant pause is independent: a capacity denial does not verify a PIN, record a failure, reset a count or extend a pause.

## Order retries

Order writes share the screen budget with polling and activity checks. After a network failure, timeout, unreadable response or HTTP 5xx, Service can retry twice, after 500 ms and then 1,500 ms. Adds, edits and removals reuse the original operation UUID and payload. A round reuses its reviewed line versions. The terminal marks automatic attempts separately from the order so the marker never changes the operation fingerprint or extends the [employee session](terminal-pairing.md#using-the-paired-terminal).

HTTP 429 stops automatic order retries. A previous attempt may already have committed. The terminal keeps the ticket and pending operation in memory, waits for the `Retry-After` interval in seconds, then offers **Retry**. Use that button rather than adding the item again. A rate-limited screen check cannot renew the current deadline or restore an expired session. Never automatically retry other terminal writes.

## Isolated measurements

Linux development orb, 4 CPU quota, 6 GiB, PHP 8.4.28, PostgreSQL 17 over a local socket, Laravel Argon2id at 64 MiB and four passes. Separate PHP processes invoked Laravel's HTTP kernel with encrypted test cookies, same-origin CSRF and one simulated source address. Each used a separate database connection in one disposable schema. This measures the integrated application, excluding TLS, real networks, reverse proxy, production session storage and PHP worker queues.

Two synthetic restaurants had 24 eligible names each. Each signing-in client completed 16 cycles of list → correct PIN → verify displayed identity → lock. One client belonged to the second restaurant. Two other workers each made 44 read requests: one listed names and one checked a pending pairing including QR generation. The paced trial waited 1.2 seconds after each cycle and 450 ms between reads. The burst trials used no delay after success, 85 ms after denial and 55 ms between reads. All trials checked for leftover sessions and retry rows. Peak RSS was about 129 MiB per signing-in worker.

| Trial                         | Clients unlocking | Accepted / offered | Accepted per second | First / second restaurant unlock p95 | List / pairing p95 |
| ----------------------------- | ----------------: | -----------------: | ------------------: | -----------------------------------: | -----------------: |
| Paced, test cap 16            |                 7 |          112 / 112 |                 4.9 |                         328 / 389 ms |         19 / 16 ms |
| Burst, baseline without gates |                 4 |            64 / 64 |                21.5 |                         174 / 173 ms |         22 / 14 ms |
| Burst, test cap 16            |                 4 |            48 / 64 |                15.6 |                         180 / 180 ms |         19 / 19 ms |
| Burst, test cap 24            |                 4 |            64 / 64 |                20.4 |                         184 / 183 ms |         21 / 17 ms |
| Burst, baseline without gates |                 7 |          112 / 112 |                17.4 |                         407 / 394 ms |         48 / 50 ms |
| Burst, test cap 16            |                 7 |           78 / 112 |                16.0 |                         407 / 381 ms |         61 / 57 ms |
| Burst, test cap 24            |                 7 |          112 / 112 |                16.9 |                         397 / 440 ms |         56 / 52 ms |

Test settings other than the unlock cap were 30 per unpaired source, 30 per profile per class, 50 pairing and 150 screen requests per second. At 16, the second restaurant lost 4 of 16 valid unlocks in each burst. At 24, the seven-client burst used 25.7 PHP CPU seconds including bootstrap over a 6.62-second measurement window. Fixed-second windows can admit bursts on both sides of a boundary. They do not cap simultaneous workers or guarantee fairness. A separate PostgreSQL race verified that a correct submission waiting behind the fifth failure on a different terminal was rejected.

## Release decision

Repeat with the expected concurrent terminals, tab counts, roster sizes, peak arrival pattern, proxy configuration, worker pool and unrelated site traffic. Include key rotation, new unpaired profiles, rejected lookups, slow storage, independent restaurants and service interruptions. Agree on acceptable tail latency, legitimate denials and resource headroom before selecting values. Monitor aggregate counts by operation and status, latency percentiles, CPU, memory, worker queues, database waits and cleanup completion. Keep request bodies, cookies, full URLs, SQL bindings, IPs and employee details out of operational reports. Verify actual provider logging and retention separately.

Every request still reaches the application and database. If ingress or worker queues saturate before these gates can protect unrelated traffic, measure upstream capacity protection before release. This local exercise cannot determine whether the deployment needs it. No gateway was provisioned or deployment settings changed.
