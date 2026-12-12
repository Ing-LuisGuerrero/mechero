# Service PIN storage

The credential belongs to one restaurant employment. Only a current authorized terminal selection may initiate a login check. The store does not authorize an employee or reset the shared retry budget. Keep the employment locked in the caller's transaction, including on first setup, before accessing its PIN row.

`ServicePinStore` uses HMAC-SHA-256 with an independent secret over the purpose, restaurant, employment and exact six digits, then Laravel's salted Argon2id hasher. A database copy alone lacks the HMAC key. This does not protect against simultaneous loss of the key and database. Keep the PIN, derived input and keys out of logs, traces, exception reports and job data. Disable public debug output. Never use a user's PIN as an identifier.

## Provision and rotate keys

Provision `SERVICE_PIN_KEYS` through the runtime secret manager, separate from the database, its backups and `APP_KEY`. Use independent, cryptographically random 32-byte values encoded as standard base64, separated by commas, active key first. Restrict access to the runtime and protected recovery process, including any cached Laravel configuration. Do not commit the keys. Malformed configuration, an unavailable required key or an unknown verifier format must stop the operation. Do not count service outages as employee mistakes.

1. Distribute the new key after the current key to every worker, refresh configuration and restart workers. Once all can read both, put the new key first everywhere.
2. New writes use the first key. Successful verification migrates an older verifier without changing the PIN version. An invalidated row remains unusable and still requires its old key to compare the next proposed value. Successful replacement overwrites the row. There is no list of older PINs.
3. Count references grouped by `key_id` (SHA-256 of the decoded key), including inactive and invalidated rows. Retire an old key only when nothing needs it, including approved restore points. An untouched previous verifier can require a long overlap. Never bypass the comparison to complete rotation.

For an outage, suspend affected PIN operations, recover the required version from protected key custody, verify availability and retry with current authorization. If recovery is impossible or compromise is suspected, keep affected use disabled and escalate for incident review, invalidation and account-verified replacement. Do not invent a manager override, wipe previous verifiers or reset pause state.

## Capacity baseline, not a release limit

On the development Linux orb (4 CPU quota, 6 GiB, PHP 8.4.28), Laravel Argon2id defaults used 64 MiB, four passes and one thread. A PHP CLI worker with Laravel bootstrapped checked a synthetic matching HMAC input 40 times after setup. One worker measured 105.9 ms median, 110.7 ms p95, 9.4 checks/s and 119.6 MiB peak process RSS. Four concurrent workers each ran 40 checks: 141.9–142.5 ms median, 143.5–153.2 ms p95, about 28 checks/s combined and 119.5–119.6 MiB peak RSS per process. Replacement or key migration can require two expensive operations.

These numbers exclude HTTP, storage, locks and normal traffic. Repeat on the chosen deployment infrastructure with representative mixed load before exposing terminal entry or setting aggregate limits (MEC-54). No production provider or hardware performance is implied.
