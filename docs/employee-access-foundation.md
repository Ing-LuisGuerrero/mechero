# Employee access foundation

The foundation implements an internal role/delegation kernel and permission-checked employee-directory/catalog reads. It does not enable the employee/access MVP on web routes, and the existing starter-kit membership policies are not the new authorization contract.

## Approved contracts and local implementation choices are separate

[MEC-7](https://linear.app/mechero/issue/MEC-7), its MEC-24–29 contracts, and [MEC-5](https://linear.app/mechero/issue/MEC-5) own the approved functional rules and S1–S4/A1–A2 safeguards. The implementation authorization permits bounded work while concrete session, credential, pairing, recovery, abuse-control, delivery/privacy, and retention decisions remain open. The app is undeployed; no production-data conversion is needed or implemented.

Local choices in this slice use Laravel/Eloquent, immutable JSON permission definitions, SHA-256 definition revisions, caller-supplied UUID creation-attempt identifiers, composite foreign keys, and SQL transactions serialized by restaurant. These are implementation choices to review, not additional product approvals or security-confirmation credentials. A revision digest and attempt identifier never substitute for authenticated area entry or operation-specific assurance.

## Ownership and employment have independent identities

Fresh schema creation requires `teams.owner_id`, separate from the unique `(team_id, user_id)` employment relationship. Restaurant creation records ownership and active owner employment in one transaction. Registration creates only the global personal account and sends it to the restaurant selector. Account authentication/verification can also return an account with no restaurant to that selector.

The existing starter-kit `role` column, `TeamRole`, `HasTeams` ownership helpers, and team-management controllers remain pending replacement. They are not inputs to `EffectivePermissions` or `RoleAdministration`. Test factories still construct personal-team fixtures for existing starter-kit regression tests; the new kernel rejects those fixtures as restaurant contexts. This slice does not certify restaurant onboarding or silently convert a personal team.

The account-delete request refuses deletion while `owner_id` identifies the user, including soft-deleted records. The owner foreign key also restricts deletion. This implements the bounded A2 guard; it does not approve account erasure, history deletion, ownership transfer, or a retention policy.

## Roles freeze a complete template definition

`RoleDefinition` accepts exactly the three approved templates, an explicit scope, and a trimmed single-line name of 1–100 characters. Each branch-scoped grant receives the same named/all-branches selection; restaurant-level grants stay restaurant-level. There is no permission-subset input or assignment-level scope.

`RoleAdministration::create` rechecks current ownership, employment, explicit restaurant, reviewed definition and branch selectability inside its transaction. One creation attempt returns one snapshot. A different deliberately initiated attempt may create an identical snapshot; `matchingSnapshots` supplies same-name/definition matches for the eventual non-blocking duplicate notice. Creation assigns nobody and changes no delegation list. Application model updates/deletes are rejected; bulk SQL must not be used to edit snapshots.

The future HTTP/UI boundary must reconstruct definitions from current offered templates, validate external input, display the complete review and notices, and require confirmation again when name/grants/scopes change. No creation screen, confirmation credential, suggested-name UI, or role lifecycle tooling is supplied here.

## Permission union and delegation serve different purposes

`EffectivePermissions::has` reads current active employment and persisted assignments for the explicit restaurant. It evaluates the requested permission and branch independently. Named scope stays fixed; all-branches scope covers future branches. Owner grants come from a finite explicit access catalog, never `cases()` or a default allow. This catalog does not implement the separate M1–M4 management powers.

Grant evaluation is not complete Service/Dashboard authorization: session mode, account assurance, device validity, Service availability, deadlines and operation-specific target checks must still be enforced by future protected entry points. In particular, an all-branches grant covering a pending branch is a preparation grant, not permission to enter Service there.

`RoleAdministration` supplies separate ordinary assignment/removal operations and owner-controlled per-administrator lists. New lists start empty and confer no operational grants. `canDelegate` shares list/action eligibility across assignment, removal and initial invitation selection without making Invite depend on Assign. It is not an invitation issuer or acceptance handler. Non-owners cannot promote personnel administrators, change their own assignments, change another administrator's assignments, or change the owner's assignments. Owner self-management concerns ordinary roles only. Losing the final personnel grant clears the effective delegation list, so a later new administrator assignment starts empty.

`withdrawn_at` and `permanently_closed_at` record the narrow C1 grant-preparation exclusions. New named definitions/assignments reject an entire set containing a closed branch. Withdrawal blocks new snapshots/assignments; ordinary removal remains available. These columns do not implement establishment state transitions, withdrawal execution, Service availability or session invalidation.

## Directory reads expose only access-administration data

`EmployeeAccessDirectory::employees` requires current active employment, Dashboard entry and the independent View employees grant in the explicit restaurant. It returns restaurant-wide membership references, identification names, employment state and assigned snapshot names/origins/grants/scopes. Delegation-list membership and branch coverage do not filter visibility. Employees with no role or no reference branch are included. It never serializes an account/profile model or returns private contacts, credentials, PIN state or internal reasons, including to the owner through this minimal interface.

`role_state` marks assignments as current for active employment and historical for inactive/terminated employment. It does not certify Service availability, sessions or effective area entry. Historical references come from retained assignments; this is not a lifecycle event ledger and supplies no new retention policy. Lifecycle writers must preserve the approved historical reference and exact-set return rules when they are implemented.

`catalog` separately requires Dashboard entry and View roles. It returns the three offered templates with permission scope classifications and every restaurant-owned snapshot, including unused and identically named/defined snapshots with distinct IDs. Stored grants retain restaurant/named/all-branches scope modes. Named branches include IDs and names, even after permanent closure; all-branches grants remain explicit current/future scopes, never a list frozen at read time. The future UI must render the approved “Includes current and future branches.” notice. Owner authority is not synthesized as a fourth template or ordinary assignment. Neither read method grants delegation or changes access.

These are internal backend use cases, not protected HTTP endpoints or a UI. Dashboard session/account assurance remains a caller obligation. The read projection, stable ID ordering and shared SQL lock are local implementation choices, not additional product approvals.

## All included mutations share one lock order

Each `RoleAdministration` mutation starts a SQL transaction and locks the explicit restaurant row before checking current ownership, employment, assignments or delegation. The check and write therefore share the same serialization point. Delegation-list replacement additionally rejects a stale reviewed list revision. Uniqueness and composite foreign keys reject duplicate employment/assignments/attempts and cross-restaurant assignment/delegation records.

Directory/catalog reads take a shared lock on that same restaurant row inside their transaction before authorization and materializing the projection. Readers can run together, while included role writers cannot revoke authority or change assignments midway through a read. This coordinates the included kernel only; future lifecycle and branch writers must join the same protocol. It does not choose session invalidation or a system-wide locking architecture.

Future ownership, employment, establishment, branch-availability, offer and credential writers must coordinate their conflicting changes with this protocol or replace it with a reviewed protocol. Existing starter-kit writers do not implement it. The kernel must not be exposed as a complete access system before those writers and protected entry points are integrated. Pending-offer cancellation on authority loss, even after restoration, is still unimplemented.

## Validation maps to a bounded part of the acceptance contract

`EmployeeAccessTest` covers MEC-25 template allocations, Service/North + Terminals/South composition, partial overlap/removal, future branches, immutable definitions, deliberate duplicates versus retries, stale review, invalid names/scopes, owner creation/list authority, distinct delegation lists without operational access, protected targets, current employment, owner self-management, and C1 preparation exclusions. Hypothetical independent-grant fixtures are explicitly labeled analytical; the product cannot create their permission subsets. Registration and account-deletion tests cover the affected account boundaries.

The full PHP suite was exercised on disposable SQLite and PostgreSQL 17 databases. A separate two-connection PostgreSQL validation observed a waiting assignment's SQL lock, committed delegation revocation, then verified denial with no assignment; an assignment committed before revocation remained. Two concurrent confirmations of one creation attempt returned the same snapshot. This evidence covers the included kernel's ordering, not offer/session/credential races or PostgreSQL 18 deployment validation.

Directory/catalog scenarios cover MEC-25 R3a's empty/North-only delegation with restaurant-wide viewing, Service/terminal denials, independent viewing permissions and Dashboard prerequisite, exact privacy projections, inactive/terminated historical roles, duplicate/unused snapshot references, scope preservation and cross-restaurant isolation. The full suite passes 175 tests and 1,200 assertions on each disposable SQLite and PostgreSQL 17 database. A separate two-process PostgreSQL probe observed a read waiting on the restaurant lock, committed the actor's role revocation, then verified that the waiting read denied access; the pre-revocation read succeeded. The probe and test databases were removed afterward.

Remaining integration work includes replacing the starter-kit membership paths, review/directory/scope/removal-note UI, area authentication and configured-MFA assurance (A1), invitation/reactivation/lifecycle workflows, availability enforcement, PIN/device sessions, confidential notification delivery, and reviewed deletion/retention handling. No deployment, push, legacy-data transition, or general audit logging accompanies this slice.
