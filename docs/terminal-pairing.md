# Recovering a terminal pairing

The QR opens the Dashboard chooser. Its fragment contains only the same request code a person can type. The administrator enters the separate screen identifier, reviews the exact branch and name, and confirms with their account password and configured second factor. Neither device receives the other’s sign-in. This identifies a browser profile, not physical hardware.

The target already holds a provisional random 256-bit proof **before** the final confirmation. Only the winning start sets that generation’s encrypted Secure, HttpOnly, host-only cookie. Its 31-day storage lifetime covers the five-minute handoff plus the 30-day authorization. Only the database decides validity. The one-way verifier on a pending request cannot authorize use.

- Lost start response or missing cookie: cancel and start again. Concurrent starts use one pending request without extending it. Cancelling or abandoning renewal leaves the existing verifier and deadline alone.
- On the original screen, check approval and explicitly complete pairing. In Dashboard lock order, recheck the administrator’s session and grants, restaurant, branch, reviewed details, target, both deadlines, provisional proof and source generation. Promote the verifier, replace any previous generation and consume the request in a single transaction. No response must deliver a credential after commit.
- Lost final response: reload. A successful commit is already usable; a retry cannot create another terminal or extend time. If uncommitted, review again or cancel. A distinct cookie name per generation keeps a delayed response from overwriting a renewal. Unused cookies are cleared on the next pairing check.
- A live authorization must be revoked in Dashboard before moving or exiting. Revocation detaches the browser; an outstanding renewal against that generation cannot become a new authorization. Start a new request for the destination. Failure never restores the source. Expired or revoked credentials cannot unlock employees. Administrator access is rechecked at completion, not required for subsequent use.

Release still requires capacity limits and physical-browser evidence. Test profiles and virtual authenticators do not certify a real shared device.
