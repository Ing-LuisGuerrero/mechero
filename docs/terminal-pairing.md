# Recovering a terminal pairing

The QR opens the Dashboard chooser. Its fragment contains only the same request code a person can type. The administrator enters the separate screen identifier, reviews the exact branch and name, and confirms with their account password and configured second factor. Neither device receives the other’s sign-in. This identifies a browser profile, not physical hardware.

The target already holds a provisional random 256-bit proof **before** the final confirmation. Only the winning start sets that generation’s encrypted Secure, HttpOnly, host-only cookie. Its 31-day storage lifetime covers the five-minute handoff plus the 30-day authorization. Only the database decides validity. The one-way verifier on a pending request cannot authorize use.

Terminal mode and pairing require HTTPS except in [local development](dashboard-sessions.md). Local HTTP uses separate encrypted HttpOnly cookies for browser mode and pairing. Switching from HTTP to HTTPS does not carry over the terminal authorization.

Entering or leaving terminal mode signs out the account and personal Service in this browser only. Both transitions cancel unfinished sign-ins, including pending MFA challenges. Leaving repeats the cleanup in case a delayed sign-in response arrived after entry.

Signing out cancels this session’s pending approvals. Reviews, confirmations and sign-out share a session lock, so another tab cannot obtain a review or consume a recovery code if sign-out wins. If confirmation wins, sign-out removes the approval unless the target has already completed pairing. [Cleanup](employee-retention.md) keeps the sign-out marker until every reviewed request has expired. Approvals from other sessions of the same account stay valid.

- Lost start response or missing cookie: cancel and start again. Concurrent starts use one pending request without extending it. Cancelling or abandoning renewal leaves the existing verifier and deadline alone.
- On the original screen, check approval and explicitly complete pairing. Completion rechecks the administrator’s account, employment and grants, restaurant, branch, reviewed details, target, both deadlines, provisional proof and source generation. Promote the verifier, replace any previous generation and consume the request in a single transaction. No response must deliver a credential after commit.
- Lost final response: reload. A successful commit is already usable; a retry cannot create another terminal or extend time. If uncommitted, review again or cancel. A distinct cookie name per generation keeps a delayed response from overwriting a renewal. Unused cookies are cleared on the next pairing check.
- Revoke a live terminal in Dashboard before moving it or leaving terminal mode, even if the device cookie is missing. A rejected exit preserves any pending renewal. A successful exit cancels this browser’s pending request.
- Revocation detaches the browser; an outstanding renewal against that generation cannot become a new authorization. Start a new request for the destination. Failure never restores the source. Expired or revoked credentials cannot unlock employees. Administrator access is rechecked at completion, not required for subsequent use.

## Using the paired terminal

Open Service from the connected screen. Only the protected screen request returns eligible names, never the initial page or its history. Selecting a name opens a six-digit PIN form. A rejected selection, wrong PIN, missing PIN and active retry pause use the same message. None signs the person into a personal area.

Lock and Switch employee both end the current server session before another employee can unlock. Tabs discard pending input and fetch current state. If the lock cannot be confirmed, keep the terminal attended and retry the lock. The browser remembers only the version being locked so a reload cannot expose that employee again. Never automatically retry a PIN, lock, employee switch or bill opening.

Only [idempotent order writes](terminal-capacity.md#order-retries) can retry automatically. Each attempt must match the original employee screen and pass the current session, branch, assignment and permission checks. Automatic retries do not extend the idle deadline, even when the first request never reached the server. Tapping **Retry** counts as deliberate input. Locking, switching employees or losing the session discards pending retries; the next employee never inherits them.

The server checks the device and employee on each read and before counting activity. Visible deliberate input can extend the two-minute idle deadline, never the 12-hour maximum or device expiry. A visible tab checks for remote changes every 15 seconds without renewing access. On return from the background it hides the screen until the server responds. This polling interval is a browser implementation choice, not an authorization grace period.

Release still requires capacity limits and physical-browser evidence. Test profiles and virtual authenticators do not certify a real shared device.
