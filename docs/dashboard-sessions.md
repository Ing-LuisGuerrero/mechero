# Dashboard session design

Keep Fortify's `web` guard for account functions and use a separate, database-backed Dashboard credential. The internal password/MFA session kernel is implemented; the browser guard, cookies, passkey ceremony and route replacement below are integration design, not completed functionality.

[MEC-24](https://linear.app/mechero/issue/MEC-24), [MEC-28](https://linear.app/mechero/issue/MEC-28) and [MEC-5](https://linear.app/mechero/issue/MEC-5) supply the approved policy. The tables, APIs, cookie names and lock protocol here are engineering choices within that policy. No Service/PIN/device entry, notification transport, retention cleanup or legacy-data conversion accompanies this work.

## A Dashboard credential cannot authenticate the account guard

Fortify remains explicitly bound to `web`. A dedicated Dashboard request guard will resolve only an opaque Dashboard cookie and will never fall back to `web`, a remember cookie, `login.id` or a generic password-confirmation timestamp. A request chooses its authentication lane before user resolution, tenant resolution or Inertia shared props. Account routes always use `web`; Dashboard routes use only the Dashboard actor. Route targets remain explicit typed restaurants/branches.

The proposed production cookie is `__Host-mechero_dashboard`, with Secure, HttpOnly, Path=/, no Domain and SameSite=Lax. It contains a random 256-bit secret, not account data, permissions or a restaurant selection. Store only its SHA-256 verifier. Keep the existing encrypted Laravel account-session cookie separate; a Dashboard login or logout must not regenerate/invalidate the account session or log the account guard in or out. Do not put either credential in JavaScript storage, URLs, shared props or diagnostic output. Require CSRF and same-origin validation for login, activity, sign-out and mutations. Local HTTP testing may use explicitly development-only cookie settings; production must fail closed without HTTPS.

## Fresh authentication fixes the actor and starts both clocks

`DashboardSessions::authenticateWithPassword` verifies the current password, verified email and configured Fortify TOTP or existing recovery code in one backend call. It locks the account while checking and issuing; recovery-code replacement and issuance share the transaction. It does not accept account-session proof or an MFA-completed flag. It creates a new independent credential without rebinding any existing session's actor. This one-call internal API is not a new browser form or the final staged authentication protocol.

The browser design uses a separate opaque pending-flow cookie/record for password or WebAuthn primary proof followed by configured MFA. It binds purpose, browser, actor, account-security version, fresh primary proof and single-use completion. Reuse a configured-MFA challenge completed in that same flow, never an earlier account login. Recheck verified email/security state at completion. Passkeys reuse the pinned verification primitives without calling their controller's `web` login. Account login remains available independently, and general entry returns to restaurant selection rather than an intended/preferred restaurant.

The lifetime of that partially completed login is not settled by SD3 or SD4. Recommend five non-sliding minutes from successful primary verification to configured-MFA completion; after expiry, restart authentication. This is a new user-visible timing proposal requiring Luis's decision. Do not add a pending browser flow with an invented lifetime. WebAuthn challenge expiry remains separately enforced.

## Database records own expiry and ending

`dashboard_sessions` records a permanent actor, one-way credential verifier, account security-version snapshot, employment entry-version snapshots, authentication time, idle deadline, absolute deadline and optional local end time. All session times preserve fractional seconds. `users.employee_session_version` provides account-wide employee-session invalidation; future Service lanes must capture/check the same version. This does not yet wire successful password change/reset to all required effects or implement PIN invalidation.

Only deliberate visible activity may call `recordActivity`. It locks and validates the still-current session before setting idle expiry to the earlier of database-now plus 30 minutes and the original 12-hour deadline. Protected reads, pointer movement and polling never call it. At or beyond either deadline it denies; late activity, a late Laravel session save, fresh authentication elsewhere and cleanup jobs cannot extend the old record. `end` marks only the presented Dashboard credential. `endAllFor` advances the account version; it changes no account login, employment, grants or other employee.

Use database wall time after waiting for locks. PostgreSQL uses `clock_timestamp()`, because transaction-start `CURRENT_TIMESTAMP` can predate a lock wait. SQLite uses its database clock for disposable tests. Unsupported database drivers fail closed. Production database clock synchronization remains an operational prerequisite; browser timestamps never determine validity.

## Protected work retains authority until its transaction completes

`withAccess` takes an explicit restaurant, credential and read/write mode. It locks the account shared, the non-personal restaurant in the correct mode upfront, and the session shared. It then checks authoritative deadlines/version/verified email, active employment and effective Dashboard entry. The callback enforces action authority, scope, target and withdrawal rules and materializes the protected result while locks are held. Expiry is checked again after callback work before returning/committing. Do not stream or defer protected model/permission reads beyond this transaction.

Catalog writes take the restaurant's exclusive lock before any product lock, avoiding a shared-to-exclusive upgrade. Existing role writers retain their restaurant-first protocol when called internally; Dashboard-protected calls hold the account lock before entering them. Fresh authentication takes the account exclusive lock, then shared locks on that account's existing non-personal restaurants in ascending ID order before capturing employment versions and creating the session. Account-security invalidation takes the account exclusive lock. Local ending takes only the session exclusive lock. No method may call a higher-order lock acquisition while holding a lower-order lock. Password/security operations belong to the account lane, not a Dashboard callback. Future lifecycle/invitation writers must respect this order, including account foreign-key locks; legacy paths do not yet implement it.

`RoleAdministration` now advances `team_members.dashboard_entry_version` atomically only when ordinary-role removal loses the final effective Dashboard entry grant. Protected admission compares that employment's current version with the session's captured version. Restoring a role does not decrease the version, so old sessions remain denied in that restaurant across devices; other restaurants remain independent. Overlapping entry, action-only loss, repeated no-op removal and protected owner entry do not advance it. Roles, scopes and later gains remain current checks, not frozen session grants.

Authentication captures versions even for existing employments without Dashboard entry. An employment created after authentication starts at version zero; a missing snapshot means zero, so a new relationship or grant does not itself add a fresh-login requirement. Its first subsequent entry loss still advances the version and blocks that old credential. Lifecycle writers must retain employment identity and advance the version for their approved ending transitions before integration. This slice supplies no lifecycle writer, personal-team conversion or deletion/recreation shortcut.

## Replace bypass routes before exposing the flow

Replace Dashboard/catalog admission, selector redirects and all related shared props together. Deny or replace legacy membership-based settings, invitations, leave and delete paths that can bypass employment/permission/revocation contracts. Keep independently authorized account security and invitation responses reachable without Dashboard entry. Couple password writes with employee-version changes under the account lock; resets additionally need the approved PIN invalidation once that credential boundary is implemented. Fortify recovery consumption and MFA/security writers must join the same account coordination before parallel entry paths are exposed.

Protected responses need no-store handling, minimal authorized projections and no replay/retargeting after reauthentication. Browser activity and logout notices span this area's tabs only; hide protected work on expiry, wake and history restoration until validity is rechecked. The server remains authoritative when a tab is asleep or unreachable. Terminal-mode admission must eventually prohibit account/Dashboard use and explicitly end this profile's personal lanes without affecting other devices.

## Validate each boundary on the real stack

| Boundary | Required evidence before integrated exposure |
| --- | --- |
| Authentication | Real password and WebAuthn ceremonies; configured TOTP/recovery; no old account/remember-cookie bypass or duplicate same-flow MFA; no usable proof before completion |
| Expiry/activity | Before/at/after 30 minutes and 12 hours, including fractional times and lock waits; deliberate activity only; sleep/resume and stale saves cannot revive access |
| Isolation | Laptop/phone and account/Dashboard/Service independence; local logout across tabs; immutable actor and explicit target; no automatic replay |
| Authority | Current entry plus independent actions/scopes; additive overlap; loss/restoration; unrelated restaurants preserved; private/partial/error/history payload checks |
| Concurrency | Actual waiting SQL lock, committed local/account/restaurant revocation, then denied stale work; earlier authorized work remains; issuance and recovery consumption order correctly |
| Password events | Successful change/reset end all employee lanes; only reset invalidates PINs; failure changes neither; terminal authorization and coworkers remain |

The internal kernel passes 315 tests and 1,794 assertions on each disposable SQLite and PostgreSQL 17 database, plus Pint and PHPStan. Its tests cover password/TOTP/recovery, exact clocks, activity isolation, local/account ending, explicit context, transactional rollback, restaurant loss/restoration, overlapping entry, independent action denial, later grants and owner entry. Five two-process PostgreSQL probes observe actual waiting SQL locks and verify account invalidation, local ending, expiry after waiting, restaurant entry loss/restoration and fresh version capture. Earlier authorized work remains. Browser, passkey, cross-lane, lifecycle, lost-response and deployment guarantees require separate execution; the design itself is not evidence that those flows work.
