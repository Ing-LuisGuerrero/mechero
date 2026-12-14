# Settings and Dashboard share one Laravel session

Fortify signs both areas in through `/login` and out through `POST /logout`. Laravel’s `web` guard and session cookie identify the account. Personal Service keeps its own guard, cookie and branch checks. [Shared terminals](terminal-pairing.md) keep their own mode, device authorization and employee unlock.

## Laravel controls the lifetime

`SESSION_LIFETIME` sets the inactivity limit in minutes (120 by default). Normal requests that save the Laravel session refresh it. Typing into an unsaved form does not. Neither area runs a separate activity timer or uses a persistent remember cookie. After expiry, the next protected request requires sign-in.

Signing out ends access to both areas in this browser. Where supported, BroadcastChannel tells other open tabs to leave the signed-in page. Other devices and personal Service stay signed in. Switching to terminal mode clears both personal logins and unfinished sign-ins on this browser. Leaving terminal mode does not restore them.

## Changing a password signs the account out everywhere

After verifying the current password and configured MFA, a successful change ends the shared session in this browser. Laravel’s `auth.session` middleware rejects other browsers on their next request. One fresh sign-in with the new password and configured MFA restores access to Settings and Dashboard, subject to current permissions. Failed changes leave sessions intact.

Both a successful change and a completed password reset end the account’s personal Service and terminal employee sessions. A change preserves valid restaurant PINs. A reset invalidates them in every restaurant. Neither clears failed PIN attempts, shortens a pause, revokes a terminal or signs out other employees.

## Dashboard links keep their destination

The default destination is Settings → Teams. A Dashboard link sends guests to `/login?dashboard=1` with an optional restaurant slug and section. `DashboardDestination` selects an allowed GET route. Invalid destinations fall back to `/dashboard`. Old `/dashboard-login` links redirect to the shared page. Forms and mutations never resume automatically.

Passwords and passkeys use the same Fortify MFA challenge when configured. The pending attempt lasts five minutes and cannot authenticate a request. For terminal pairing, the browser carries the public `#pair` fragment through login and MFA in tab-scoped storage. The restaurant selector consumes it once.

## Restaurant permissions still apply

Unverified users can manage their profile and verify their email, but cannot enter Dashboard. `EnsureDashboardAccess` checks the explicit restaurant before binding products or sharing data. `DashboardAccess::withAccess` locks the account and restaurant in that order. Each operation checks current employment, grants, withdrawal and action-specific permissions. Settings actions such as responding to invitations, leaving a restaurant or managing a PIN do not require Dashboard permission.

At login Laravel stores nonzero `team_members.dashboard_entry_version` values in the session. Removing the final Dashboard grant advances that employment’s version. Restoring it requires a fresh login for that restaurant. Other restaurants and overlapping grants remain independent.

`X-Dashboard-Context` binds a form to its restaurant, reactivation version and original Laravel session without exposing the session ID. Reactivation invalidates older forms and terminal approvals. Redirect feedback uses the new binding so the owner sees the confirmation. Dashboard pages omit the account team list. Production deployments must identify HTTPS correctly behind proxies.
