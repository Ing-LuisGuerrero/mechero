# Employee data cleanup

Laravel schedules `employees:prune` hourly. Run the scheduler every minute. The command uses a single database UTC time for each run. Access checks still enforce deadlines on every request. Physical deletion follows on the next successful run, so alert on missed or failed runs. After resolving a failure, rerun `php artisan employees:prune` and check the exit status. Earlier batches can commit independently. Running it again neither extends a deadline nor resends an email.

- Ended and expired personal-area sessions, login proofs and passkey challenges lose their stored credentials. Expired account MFA proofs are deleted. A revoked or expired device loses its verifier, then its metadata 30 days after revocation or expiry.
- Cleanup deletes expired terminal pairing requests and approval session hashes. Each hash lasts until the latest deadline of any pairing reviewed in that session. On sign-out, the marker expires at the later of that deadline and five minutes after sign-out began.
- Delivery records expire 30 days after the event, even after retries. The lifetime of an offer ends at its actual outcome or its untouched expiry. After a further 30 days the offer is deleted. Creating or resending an offer leaves only an unlinked operation UUID to prevent replay. Removing an accepted invitation does not remove the grant.
- Each departure or termination fixes the period’s deadline at 12 calendar months, clamping leap day to February 28 when necessary. Cleanup deletes the period’s events, historical roles and notes. It removes the final assignment rows only if the relationship is still closed and no later period remains. Inactivity alone has no such deadline.
- The remaining closed membership is an access barrier, not a directory record. Its account and restaurant keys and entry versions prevent reuse of personal sessions on rehire and bind the one invalidated PIN verifier and retry state. It has no employment dates, grants, notes or branch history. These references are pseudonymous, not anonymous. Deleting the account must remove the PIN material earlier.

Account deletion runs immediately, without waiting for cleanup. A verified non-owner reviews every active and inactive restaurant and confirms with their password and configured second factor. A change in ownership, employment, pending decisions, account security or initiating session invalidates the review. Each open employment ends as a voluntary departure. Earlier deadlines stay fixed. Records lose their account links, recipient addresses and private reasons, and the directory shows “Deleted account” with the original employee number. PIN material and account credentials are removed. A new registration needs a new invitation. Restaurant devices and coworkers’ independently reauthorized invitations survive.

These are product cutoffs, not a legal determination. Confirm legal exceptions, scheduler operations and backup erasure separately before release. Never serve a restored copy before replaying erasures and invalidations.

## A restored backup needs more than scheduled cleanup

**Keep traffic, scheduled jobs and outgoing mail disconnected until recovery is verified.** A backup taken before an account deletion or sign-out has no record of that decision. The pruning job can enforce stored deadlines. It cannot infer later changes.

In a PostgreSQL 17.12 rehearsal with application revision `c4823d8`, two isolated databases started from the same verified physical base backup. The source then committed a non-owner account deletion and a Dashboard sign-out, crossed a closed employment’s 12-month deadline and an expired offer’s 30-day deadline using a controlled application clock, and ran cleanup. A named recovery point followed those commits. One copy used only the base backup. The other replayed archived PostgreSQL write-ahead logs through that point.

| Synthetic record count               | Base only | Base plus pruning | Full replay | Full replay plus pruning |
| ------------------------------------ | --------: | ----------------: | ----------: | -----------------------: |
| Accounts                             |         4 |                 4 |           3 |                        3 |
| Deleted employee’s PIN record        |         1 |                 1 |           0 |                        0 |
| Closed period’s private note         |         1 |                 0 |           0 |                        0 |
| Expired invitation                   |         1 |                 0 |           0 |                        0 |
| Signed-out owner’s Dashboard session |         1 |                 1 |           0 |                        0 |
| Restaurants                          |         2 |                 2 |           2 |                        2 |

The second restaurant’s owner signed in after replay and saw only their restaurant. The rehearsal used private local sockets and synthetic data. We removed the three temporary clusters, the physical backup and archived write-ahead logs. No provider, off-site recovery or actual 30-day expiry was tested.

## Before reopening a recovered environment

1. Identify the source, restore target and last confirmed erasures and access changes from independent recovery evidence. Verify the backup and continuity of its recovery logs. Restore into isolation with access restricted to recovery operators.
2. Recover through **all** confirmed changes. The rehearsal used `pg_basebackup`, `pg_verifybackup` and PostgreSQL recovery through a named marker. A marker predating later writes is insufficient. If there is a gap, a deliberately earlier recovery target, or no reliable way to identify the last committed changes, keep the copy offline. An independent reconciliation procedure would be required. Never replay user-facing actions or resend messages to reconstruct state.
3. Check database time and run `employees:prune` before resuming any other scheduler work. Verify erasure and de-identification, credential and session invalidations, offer status and pending email against the expected recovered state. Include an unrelated current restaurant as a positive control. Keep evidence free of names, addresses, notes, credentials and raw backups.
4. Repeat the exercise with the selected infrastructure. Document every snapshot, replica, log archive and temporary recovery copy, the access boundary separating them from the application, removal of temporary copies and measured expiry against the 30-day rolling maximum. A successful local replay cannot establish these guarantees.
