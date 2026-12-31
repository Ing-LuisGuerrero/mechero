# Employee access foundation

Dashboard handles employee administration, roles, delegation, offers, lifecycle changes and terminal management. Account settings handle the employee’s own decisions. Personal Service has its own sign-in and branch selection. A [paired terminal](terminal-pairing.md) admits one employee at a time using their restaurant PIN.

## Approved contracts and local implementation choices are separate

[MEC-7](https://linear.app/mechero/issue/MEC-7), its MEC-24–29 contracts, and [MEC-5](https://linear.app/mechero/issue/MEC-5) own the approved functional rules and safeguards. The app is undeployed. Local verification covers independent sessions, operation-specific confirmations, pairing, credential replacement and interrupted responses. [Terminal limits](terminal-capacity.md) still need deployment measurements and approval. [Data retention and recovery](employee-retention.md) still need legal review and provider verification.

Local choices in this slice use Laravel/Eloquent, immutable JSON permission definitions, SHA-256 definition revisions, caller-supplied UUID creation-attempt identifiers, composite foreign keys, and SQL transactions serialized by restaurant. These are implementation choices to review, not additional product approvals or security-confirmation credentials. A revision digest and attempt identifier never substitute for authenticated area entry or operation-specific assurance.

## Ownership and employment have independent identities

Fresh schema creation requires `teams.owner_id`, separate from the unique `(team_id, user_id)` employment relationship. Restaurant creation records ownership and active owner employment in one transaction. Registration creates only the global personal account and sends it to the restaurant selector. Account authentication/verification can also return an account with no restaurant to that selector.

`team_members` records employment and its status. Each `role_assignments` row links that employment to one immutable role snapshot in the same restaurant. Employees can hold zero or more roles. Only `teams.owner_id` identifies the owner.

Account settings show the signed-in person’s area choices, invitations, reactivation requests and voluntary departure. Only the active owner can rename a restaurant or manage its branches in Dashboard. Personal teams are never restaurant destinations.

Account deletion remains blocked while `owner_id` identifies the user, including soft-deleted restaurants. The owner foreign key also restricts deletion. A verified non-owner can review all affected employments and [delete their account](employee-retention.md). This never transfers ownership.

## Dashboard entry does not grant product-catalog management

`EnsureDashboardAccess` restricts the eight product-catalog endpoints to the current owner with active employment in the explicitly routed restaurant. Dashboard access, any combination of the three access templates and delegation lists grant none of these actions. An explicit route-name allowlist rejects future endpoints until their authority is allocated.

The middleware reloads the non-personal restaurant and current employment inside a transaction. Reads take the existing shared restaurant lock after locking the account; catalog writes take its exclusive lock before any product lock and hold it through authorization and controller execution. This orders these requests with writers following the same protocol, rather than trusting ownership or employment observed before the write. Withdrawal preserves authorized saved-catalog reads and denies these business-configuration writes. Existing cross-restaurant bindings, input validation and reviewed-draft publication checks still apply. No personal-team fixture is converted or accepted as a restaurant.

`User::factory()->create()` creates only an account, just like registration. The demo and browser seeders use `CreateTeam` to create a restaurant and its active owner employment explicitly.

The selector, Dashboard and catalog share the Settings login. Account team settings and invitation responses have their own permission checks. See [Dashboard sessions](dashboard-sessions.md) for admission, stale-form protection and revocation.

## The owner can satisfy administrative staffing without a second employee

`EffectivePermissions::hasAdministrativeEmployee` checks whether the restaurant has an active owner or an active employee with Dashboard access and at least one personnel-management permission. It reloads the restaurant and checks the owner account before evaluating employees. An active owner qualifies without another hire, ordinary role assignment, Service grant/PIN, or reference branch. An empty delegation list does not remove coverage or confer delegation authority.

The result covers any branch in that restaurant, independently of branch-specific terminal/Service grants or navigation preferences. Read-only, Service-only and terminal-only employees, inactive/terminated employment, and pending invitations do not independently satisfy it. The transaction takes the existing restaurant-first shared lock; it changes no employment, assignment, delegation, branch state, session or terminal record and sends no notice. Removing the last non-owner administrator preserves coverage while the owner qualifies.

New branches start pending, including the first headquarters. In Dashboard → Establishment, only the verified owner with active employment can confirm activation, suspension or reactivation. `BranchAvailability` rechecks staffing, the branch profile, the published menu and every selected service mode before activation or reactivation under the Dashboard restaurant lock. Changing the menu invalidates an old activation review without invalidating unrelated profile edits. Loss of staffing alone never suspends a branch or revokes Service access.

The current basic catalog publishes the same priced items at every active branch. A published price of zero counts. Takeaway needs no table. Table service, alone or alongside takeaway, requires an active table explicitly applied at this branch. Saving a table draft has no effect on readiness. First activation starts the resource period. Reactivation preserves it and applies no pending changes.

## The owner reviews tables, physical zones, work areas and product assignments together

Before first activation, the owner can review and apply a new table immediately. After activation, Dashboard → Establishment → Tables separates current availability from drafts and queued changes. The owner saves a draft, reviews the difference and queues it. Removing a queued change returns it to drafts for editing. Neither step changes the current tables. New tables and changes between active and inactive follow the same rule, including during suspension.

An applied table can change its name or number independently of availability. **Rename** saves a draft. **Review name** lets the owner apply it now without ending the current period or, after activation, queue it for the next cutoff. Applying a newer draft now leaves a previously queued name in place. Replacing or removing the queued name requires separate confirmation. Current, draft and queued names reserve the identifier within that branch only. The table keeps its identity, and the view shows separate timestamps for name and availability changes.

**Capacity (people)** is optional. Enter a whole number from 1 to 99 or leave it blank for **Not set**. A new table and its capacity take effect together. For an applied table, including an inactive one, use **Edit capacity** and **Review capacity**. Before first activation, apply the reviewed value immediately. After activation, even during suspension, queue changes and removals for the next owner-confirmed cutoff. If 4 is current, 6 is queued and 8 is a newer draft, the cutoff records 4 for the previous period, applies 6 and keeps 8 as a draft. Capacity has no effect on availability, branch readiness or party size in Service.

In **Physical zones**, the owner groups tables by location. Names are unique within the branch. Each table, including an inactive one, belongs to one zone or none. Zones have no availability setting and never affect activation, preparation or routing. Use **Tables** inside the dialog to assign a zone or choose **No zone**.

Review zone changes and table moves before applying them now or queueing them for the next cutoff. A move that needs a queued table or zone must wait for that cutoff. Only empty zones can be deleted. The owner can queue deletion after queueing all remaining tables to move out. Removing a required move blocks the whole cutoff until the owner repairs the queue. A pending move into a zone must be resolved before deleting it, so no draft is silently lost.

Dashboard → Establishment → Work areas follows the table availability rules for creating, renaming, activating and deactivating a preparation station. Work areas are optional for activation. Each branch keeps its own settings. For example, if Kitchen is active and the owner queues a rename to Hot kitchen, saving a newer Cold kitchen draft leaves both earlier values intact. The owner can review and replace the queued change, remove it while keeping the newer draft, or apply Hot kitchen and leave Cold kitchen in drafts.

In **Product assignments**, the owner can choose one principal work area per product at each branch or leave it unassigned. Before activation, apply the area first. After activation, the owner can queue an area and its dependent assignments together. Removing that area from the queue blocks the entire cutoff if a new assignment would lose its active target. Existing assignments remain visible when their area becomes inactive. Select **Unassigned** to draft a removal. Assignments never control publication, readiness or order routing.

**Apply next-period changes** ends the resource period for that branch. All resource dialogs show the same complete queue. Under the Dashboard restaurant lock, `EstablishmentChanges` checks the review and each required management action, records the prior effective tables, zones, work areas and assignments, applies the whole queue and starts the next period. A changed queue requires fresh review, even if someone removed and requeued identical values. Later drafts stay out of the confirmation. Hours, login and elapsed time never trigger it. The cutoff does not affect Service sessions, permissions or any other branch.

## Active branches keep Service access when a requirement goes missing

Dashboard → Establishment identifies missing requirements and explains how to restore them. Unpublishing the last priced item leaves the public menu at its existing address with its categories and an empty-menu message. Neither that change nor an incomplete profile suspends a branch or ends an employee session. A later reactivation still requires a complete review.

`EstablishmentChanges` records one notice per active branch when its published menu becomes empty, its complete profile becomes incomplete, or a cutoff leaves a table-service branch without its last active table. Replacing the last table in the same cutoff keeps the branch ready. Takeaway alone never needs a table. The Dashboard restaurant lock covers both the write and the notice. Missing several fields still means one incomplete profile. A read, another edit while the same requirement is missing, or a repair schedules nothing. A later loss starts a new event. Renaming the restaurant lists the branches that inherited the new name in the owner’s result, without email.

`employees:deliver` resolves the current verified owner with active employment on each attempt. The message identifies the branch and the requirement that was lost. Its link opens Establishment under normal Dashboard authentication and authorization. The queue stores no recipient address, profile values or employee details. Delivery and cleanup use the same retry and expiry rules as employee email below.

## Employees can prepare a PIN before their branch becomes active

`EffectivePermissions::hasServiceAccessForPinPreparation` takes an explicit restaurant and user. Under the existing restaurant-first shared lock, it requires current active employment, a non-personal/non-deleted restaurant that has not withdrawn, and effective Access Service covering at least one existing branch that is not closed. It reuses the grant evaluator, including the owner's finite explicit Service permission; administrative-staffing status alone is insufficient. Named scopes remain fixed, separate roles compose additively, and all-branches grants require an actual qualifying branch rather than a hypothetical future one. No Dashboard permission or delegation list is required.

Pending and suspended branches permit PIN preparation but block Service entry. A closed branch is excluded without rewriting the role or denying another eligible branch in the same scope. `ManageServicePin` rechecks eligibility, the reviewed state, the account password and configured MFA inside the save transaction. [PIN storage](service-pins.md) rejects reuse of the current or last invalidated value. A replacement invalidates previous terminal sessions for this employment without resetting accumulated failures.

## Choosing a Service PIN

`ServicePinSelection::rules()` validates `service_pin` and its matching `service_pin_confirmation` for setup, change and replacement only. Both fields bypass trimming and Laravel’s old-input flash. Six digits may start with zero. Identical digits and straight, non-wrapping sequences are rejected. Repeated blocks and wraparound are allowed.

This rule does not verify a PIN, check reuse, store credentials or expose a setup route. Terminal unlock must not apply selection rules. Eligibility, account confirmation, credential protection and retry state remain separate checks.

## Service availability requires the requested branch to be active

`EffectivePermissions::hasAvailableServiceAccess` takes an explicit restaurant, user and branch. It reloads the non-personal/non-deleted restaurant under the existing restaurant-first shared lock, rejects withdrawal, resolves the current branch within that restaurant, and requires `is_active` with no closure. The existing grant evaluator then requires current active employment and effective Access Service in that exact branch. Owner Service grants cannot bypass availability or employment. Another branch's Service grant, terminal authority, Dashboard access, staffing readiness and navigation preferences cannot substitute for it.

**Suspend branch** takes the selected active branch out of Service and replaces its public menu with a temporary notice. The same transaction ends employee sessions on that branch’s terminals. Each suspension advances the branch’s terminal version, so a terminal that missed the outage must discard its old employee selection. An old suspension confirmation cannot suspend the branch again after reactivation.

Pending and suspended branches still allow authorized staffing, PIN preparation and terminal administration. Neither state admits personal or terminal Service users or exposes the employee picker. Roles, PINs, failure counts, retry pauses and device authorizations keep their existing terms. Opening hours and commercial restrictions do not change Service access, and entry grants no commercial permissions.

**Review reactivation** becomes available when the branch meets all requirements. Staff with valid personal authentication can enter again under their current grants. Shared terminals require a fresh unlock. Neither transition extends any deadline, applies queued changes, starts a new resource period or affects Dashboard, another branch or another restaurant.

**Close branch** moves the branch to **Closed branches**. The verified owner with active employment must first move headquarters elsewhere if needed. Dashboard checks the reviewed restaurant, branch, state and headquarters again before checking the owner’s password and configured second factor. The same transaction ends employee sessions on the branch’s terminals. The branch keeps its history and permanent menu link, which now shows a closure notice and links to other active branches.

No new grant can name the closed branch. Existing assignments keep their full scopes and remain removable. A pending invitation or reactivation naming that branch needs a valid replacement and a fresh recipient review within the original deadline. An unchanged all-branches offer still works, but never admits staff to the closed branch. Authorized staff can still list or revoke its terminals, but cannot pair or renew them. Closing a branch does not withdraw the restaurant.

**Reopen branch** has no deadline. Only the current verified owner with active employment can confirm it. A previously operating branch returns to Suspended and an unopened one to Setup pending. Preparation resumes without changing the resource period or applying queued changes. A branch that follows the restaurant name picks up its current name. Earlier resource and terminal pairing reviews no longer apply. Affected offers still need replacement, even if the branch reopens before expiry.

Before separate activation, the owner must review everyone who would have Service access. Dashboard uses the terminal picker’s grant rules: active owner and active employees with named or all-branch Service grants, each listed once. Confirmation rechecks the list and readiness together under the restaurant lock. A changed list requires another review. Activation restores the published menu at its original address without reviving ended sessions, expired credentials or removed grants.

## Restaurant withdrawal and reactivation

In Dashboard → Establishment, only the current verified owner with active employment can withdraw or reactivate the restaurant. Both actions require explicit confirmation, a fresh password and any configured second factor. Dashboard locks the account, restaurant and session and checks the review again before consuming a recovery code. A changed branch, pending offer set on withdrawal or staff access list on return requires a fresh review.

**Withdraw restaurant** suspends active branches, hides all public menus and cancels pending employee invitations and reactivation requests. Pending, suspended and closed branches keep their states. The database ends terminal employee sessions and advances each branch’s terminal version, so even a terminal that missed withdrawal cannot reuse a previous selection. Device authorizations, PINs, retry pauses and sessions at other restaurants stay intact. Configuration and new grants are blocked. Existing permissions still govern reads, role removal, deactivation, termination, departure and terminal revocation.

**Reactivate restaurant** has no deadline. The owner reviews all branches, active staff, assigned roles and delegation lists. Reactivation restores preparation only. It does not revive cancelled offers, removed grants, ended sessions or expired credentials. The restaurant’s new version invalidates older Dashboard forms and pending terminal confirmations. Staff need fresh personal Service authentication for this restaurant or a new terminal unlock. Each branch still requires separate readiness and staff review before Service and its published menu return. Neither action starts a new resource period or applies queued changes.

## Personal Service and Dashboard share code, not credentials

`PersonalAreaSessions` verifies password or signed passkey proof, configured MFA, the five-minute pending deadline and the 30-minute idle and 12-hour absolute deadlines. Each area uses separate challenge, pending and session tables. Laravel resolves `personal_service` only from its own encrypted host-only cookie. Personal Service supports sign-in and branch selection in the browser.

`PersonalServiceSessions::destinations` returns current, authorized branches for this session. `withAccess` checks the explicit restaurant and branch again before a read. Removing the last effective Service grant changes the version for that employee and branch. Regranting access requires fresh authentication there. Other branches, overlapping grants and Dashboard keep their independent access. Account password events invalidate both personal areas.

Each change of employment status also changes the employee’s Service version for that restaurant. Reactivation and rehire therefore require a fresh sign-in, even if the employee signed in elsewhere while inactive or the restaurant opens a new branch after their return. An eligible restaurant or branch link takes them through sign-in back to that destination. Ineligible locations stay unavailable. Other restaurants remain accessible, and a terminal selection made before deactivation cannot identify the returning employee.

## A terminal authorization is separate from employee access

`TerminalAdministration` checks `TeamPolicy::viewTerminals` to list devices in a branch and `TeamPolicy::revokeTerminals` to review or revoke a device there. Both require Dashboard access. The Dashboard menu uses the same policies with the employee’s roles loaded once for all branches. A revoke-only administrator can review one device by ID without listing others, even after branch closure or restaurant withdrawal. `TerminalPairing` checks authorization separately. Renewal replaces the previous credential only when the original screen confirms.

Revocation locks the account, restaurant and device in that order. It checks the original Dashboard session, restaurant name, branch label, device details and credential against the review. `ServiceTerminal::revoke` clears the verifier, detaches the browser and ends only that terminal’s employee session in the same transaction. Authorization expires after 30 days. A retry returns the expired or revoked status without changing any dates. The device disappears 30 days after expiry or revocation.

`TerminalEmployees` validates device proof and current availability before returning names and opaque selection values. `TerminalSessions` verifies the selected employee’s PIN and permits a single active session on that terminal. Locking or switching ends the previous session before another employee can unlock.

## A guest count approval applies once

When the assigned waiter saves a guest count that requires approval, Service keeps one request on that device for up to two minutes. Minimizing, retrying or changing approvers does not restart the clock. **Back** restores the proposed count if the visit is still editable. Dismissal, expiry, locking or switching employees leaves the count unchanged.

On personal devices and shared terminals, the server reports the outcome of **Save** separately from the floor. `approval_required` opens the review immediately, even if another table changed. `pending` means the waiter must finish or dismiss an earlier request first.

Another active employee with Service access and approval rights at that branch reviews the waiter, branch, table and both counts, then enters their own six-digit Service PIN. The picker lists recent approvers on this device and branch first. The personal browser cookie for this ordering grants no access. Service checks only the selected employee, even when PINs match.

On confirmation, `GuestCountChanges` rechecks the session, both employees’ authority, the assigned open visit and the reviewed values. It updates the count and links one guest change to the approval, requester, approver and time in the same transaction. The waiter stays signed in, assigned and recorded as the actor. Losing the required authority invalidates the request or the affected approver selection, even if the owner later restores the grant.

Unlocks and approvals share one failure count per employee and restaurant across devices and branches. Five consecutive failed checks pause both uses for five minutes. Only the selected employee incurs a failure. A [capacity denial](terminal-capacity.md), stale selection or missing PIN incurs none. A successful check or an elapsed pause resets the count.

## Saved roles preserve their grants and scopes

`RoleDefinition` requires a trimmed single-line name of 1–100 characters. The three fixed templates (Service access, Terminal administrator and Employee administrator) keep their full permission sets. Their branch-scoped grants share one selection; restaurant-level grants stay restaurant-level. Assignments never override the saved scopes.

A custom Service role starts empty and requires at least one permission. Access Service, View floor, View bill details, Open bill, Update guest count, Approve others: guest count, Take orders, View own table history and View any table history each cover named branches or all current and future branches independently. View tickets requires specific stations in each named branch. The active owner has protected entry and floor grants across all branches. Viewing the floor still requires normal Service entry checks.

For **Update guest count**, **Allowed** wins over **Requires approval** at each branch. No execution grant means **Denied**. Existing guest-edit grants and the Mesero default allow direct edits without granting **Approve others: guest count**. The active owner has both protected grants at all branches. Neither grant replaces Service entry or permits self-approval.

`TeamPolicy::createRole` allows only the restaurant owner with active employment. Dashboard uses this ability to offer creation and checks it before validating either request. `RoleAdministration` authorizes the supplied actor under the restaurant lock at review and confirmation, including retries. A direct `matchingSnapshots` call checks the same ability against current ownership.

`RoleAdministration::create` checks the restaurant and reviewed definition inside its transaction. A retry returns the original snapshot. A new attempt can create an identical snapshot if the restaurant has not been withdrawn and the selected branches remain eligible. Creation assigns nobody and changes no delegation list. Application model updates/deletes are rejected; bulk SQL must not be used to edit snapshots.

The Roles page offers creation only to the active owner of a restaurant that has not been withdrawn. Review shows the final name, fixed template or custom origin, entry effects, exact grants, scopes and matching roles. Choosing an existing role only displays that record. Editing choices requires another review. Changing the starting point clears the previous name and grant selections.

## Creation reviews prepare the exact definition without reserving authority

`RoleAdministration::reviewCreation` takes an explicit restaurant, current owner, role origin, scope selections and an optional name. It uses the restaurant-first transaction lock, requires active owner employment, and rejects withdrawal or an unselectable named branch. The response contains restaurant identity, the complete immutable `RoleDefinition`, its revision, branch names, Dashboard/Service grant effects, the all-branches notice when applicable, and immutable/no-assignment/no-delegation-change consequences. Entry effects describe grants only, not authenticated or currently available area access.

Fixed templates suggest the template name with named branches or All branches; restaurant-level personnel roles need no branch suffix. Custom roles suggest “Custom Service role” because grants may have different scopes. When branch labels would make the suggestion invalid, a selected-branch count keeps it within the existing plain-text, single-line, 100-character contract. Branch references remain intact; owner-supplied names must pass validation and are never truncated. An omitted name uses the suggestion; an explicitly blank name is invalid.

For Dashboard’s duplicate notice, `RoleAdministration::reviewCreation` returns roles in the same restaurant that match the proposed name or grants. Each match includes its snapshot ID, name, template origin and complete original scopes. The notice does not block creation. Review creates no snapshot, assignment or delegation entry. Its `RoleDefinition` object is an internal backend contract, not an HTTP serialization format.

`POST /{current_team}/roles/review` calls `DashboardRoleCreation::review` to prepare the preview and encrypt the reviewed inputs, revision, attempt UUID and Dashboard session/restaurant binding. `POST /{current_team}/roles` accepts only that ticket. `DashboardRoleCreation::confirm` checks the binding, rebuilds the definition from the fixed template or custom selections and passes it to `RoleAdministration::create` with the original revision and attempt. Both requests require protected Dashboard transport and current owner authority.

The browser keeps only the encrypted ticket for an unresolved submission in tab session storage. An explicit retry in the same session reuses that attempt, including after reload. A new Dashboard session cannot replay it. If creation already succeeded, a retry returns the saved role with current display labels even if a station has since changed its name.

## Permission union and delegation serve different purposes

`EffectivePermissions::has` reads current active employment and persisted assignments for the explicit restaurant. It evaluates the requested permission and branch independently. Named scope stays fixed; all-branches scope covers future branches. Owner grants come from a finite explicit access catalog. `DashboardManagement` checks separate owner-only management actions and their restaurant or branch scope under the Dashboard transaction.

Each protected entry point also checks the session, deadlines and action target. Service additionally checks branch availability and, for a shared screen, device validity. An all-branches grant covering a pending branch permits preparation only.

`RoleAdministration` supplies separate ordinary assignment/removal operations and owner-controlled per-administrator lists. New lists start empty and confer no operational grants. `EffectivePermissions::canDelegate` checks whether the actor can select a specific role for assignment, removal, an initial invitation or a pending-role replacement. Invite does not depend on Assign; replacement uses Administer invitations without requiring Invite or Assign. Non-owners cannot promote personnel administrators, change their own assignments, change another administrator's assignments, or change the owner's assignments. Owner self-management concerns ordinary roles only. Losing the final personnel grant clears the effective delegation list, so a later new administrator assignment starts empty.

`TeamPolicy::manageRoleDelegation` allows only the restaurant owner with active employment to manage delegation lists. The Employees page uses this ability to show editor links for eligible administrators. Both editor routes check it before looking up the target employee or validating input.

`RoleAdministration::delegationList` and `reviewDelegation` check this ability for the supplied actor under a shared restaurant lock. The target must be an active personnel administrator other than the owner. `Membership::delegationSelection` reads the selected role IDs once and uses those same IDs to compute the list revision. The internal list returns only the restaurant and administrator identities, branch labels, selected snapshots with their immutable grants, and revision. Neither read changes access or exposes private contacts, credentials, PIN state or lifecycle reasons.

Owners open the editor from Employees. `GET /{current_team}/employees/{membership}/delegation` uses `reviewDelegation` to show distinct role references and full scopes, even when names match. Roles naming a closed branch still allow removal of existing assignments. The editor hides personnel-administration roles unless the owner needs to remove a stored reference. Such a reference never confers delegation rights. Owners can inspect the list after withdrawal but cannot save changes.

`PUT` on the same route replaces the complete selection, including an explicitly empty list. Dashboard also checks the session/restaurant binding. `confirmDelegation` rejects protected roles in the submitted selection. It shares the transaction logic of `setDelegationList`. Under an exclusive restaurant lock, both recheck `manageRoleDelegation` for the supplied actor, the administrator’s eligibility, withdrawal, list revision and restaurant scope of every role. A stale form reloads the saved list instead of overwriting it. Changing the list rechecks pending offers authorized by that administrator in the same transaction.

`withdrawn_at` and `closed_at` exclude a restaurant or branch from Service entry. New named definitions and assignments reject an entire set containing a closed branch. Withdrawal blocks new snapshots and assignments. Ordinary removal remains available. Changing a branch from active to inactive advances `terminal_version`, so even a terminal that sleeps through the interruption requires a fresh unlock. The full establishment workflows belong to [MEC-6](https://linear.app/mechero/issue/MEC-6).

## Directory reads expose only access-administration data

`EmployeeAccessDirectory::employees` requires current active employment, Dashboard entry and the independent View employees grant in the explicit restaurant. It returns restaurant-wide membership references, identification names, employment state and assigned snapshot names/origins/grants/scopes. Delegation-list membership and branch coverage do not filter visibility. Employees with no role or no reference branch are included. It never serializes an account/profile model or returns private contacts, credentials, PIN state or internal reasons, including to the owner through this minimal interface.

`role_state` marks assignments as current for active employment and historical for inactive/terminated employment. It does not certify Service availability, sessions or effective area entry. The directory reads retained assignments, never snapshots from earlier employment periods.

`EmployeeAccessDirectory::employeeManagement` builds the Employees page from the same rows under the shared restaurant lock. It shows **Manage roles** for eligible employees when the actor can view role assignments and has either Assign roles or Remove roles. The link does not imply authority over any particular role. Historical assignments never qualify an employee for role changes or delegation.

`catalog` separately requires Dashboard entry and View roles. It returns the three offered templates with permission scope classifications and every restaurant-owned snapshot, including unused and identically named/defined snapshots with distinct IDs. Stored grants retain restaurant/named/all-branches scope modes. Named branches include IDs and names, even after closure. Both pages show “Includes current and future branches.” for all-branches grants. Owner authority is not synthesized as a fourth template or ordinary assignment. Neither read method grants delegation or changes access.

`EmployeeAccessDirectory::roleManagement` builds the Roles page under the same shared restaurant lock as the catalog. It labels all branches together so saved roles and creation choices distinguish names consistently. Only the active owner of a restaurant that has not been withdrawn gets creation choices. These include pending and suspended branches and their stations, and exclude closed branches.

`/{current_team}/employees` and `/{current_team}/roles` use the same Laravel session as Settings. The Dashboard and sidebar show each link only with its own current grant. Direct requests recheck that grant before sharing any page data. Expanding an assignment shows its stored permissions, not a combined access decision or the latest template definition.

## Removal previews distinguish overlap from unrelated remaining access

`RoleAdministration::reviewAssignments` and `removalRetainsAccess` both use `RoleSnapshot::overlapsAnotherRole` to decide when to show MEC-25 R2's approved note, “This employee will still have access through another role.” The editor reuses the assignments it loaded for the review. Both paths check `TeamPolicy::removeRole` for an active employee and a snapshot actually assigned in that restaurant. The preview holds a shared restaurant lock and changes no assignments or delegation lists.

Only the same permission in an overlapping scope counts. Named scope intersection, named/all-branches overlap, two all-branches grants and shared restaurant-level grants qualify. Different permissions or disjoint named scopes do not. For example, two branch-disjoint Terminal administrator roles still share restaurant-level Dashboard entry; Service/North and Terminals/North share no permission. The removed snapshot itself, unused snapshots, another employee's assignments and protected ownership do not count as another assigned role. Partial overlap triggers only the note, never a claim that every removed grant survives.

Employees → Manage roles shows the note beside each applicable removal. Removal independently checks current authority; losing delegation after preview denies the write and preserves the assignments.

## Assignment reviews warn about floor access without entry

For each proposed assignment or removal, Dashboard combines the resulting roles and protected grants at each non-closed branch. It names branches where the employee would have View floor without Access Service. For example, assigning a role with entry at North and floor access at North and South flags only South. A separate South entry role clears the warning. Reviewing removal of the last South entry grant brings it back. The warning never blocks confirmation or changes the selected grants. Cancelling writes nothing.

`Membership::assignmentRevision` covers employment and assignment versions, assigned role IDs, branch IDs, displayed labels and closure state. `RoleAdministration::confirmAssignment` checks that revision and applies the change under the same restaurant write lock. Creating, renaming, closing or reopening a branch between review and confirmation invalidates the old review. Dashboard reloads the current roles and branches without applying the change, so the actor can review the new warnings before confirming.

## Assignment choices use the same authority rules as writes

`TeamPolicy::viewRoleAssignments` requires Dashboard entry, View employees and View roles. All three Dashboard editor routes check it before looking up the employee or role. `RoleAdministration::reviewAssignments` and `confirmAssignment` recheck it for the supplied actor under a shared and an exclusive restaurant lock, respectively.

`TeamPolicy::assignRole` and `TeamPolicy::removeRole` check the specific restaurant, active employment and role snapshot. Each calls `EffectivePermissions::canDelegate` with its own action. A delegated administrator can change only ordinary employees’ roles, never their own, the owner's or another administrator's. The active owner can manage their own ordinary roles without a delegation list. The editor checks each choice separately. `confirmAssignment`, `assign` and `remove` authorize the action again under the restaurant write lock.

`RoleAdministration::assignmentChoices` requires Dashboard entry and an active target. It returns only `assignable` and `removable` snapshot IDs under a shared restaurant lock. Like `removalRetainsAccess`, `assign` and `remove`, it checks action authority independently of the editor's viewing permissions. Assignment choices exclude already-assigned snapshots. An identical snapshot with a different ID remains a separate choice. Removal choices include only assigned snapshots the actor may remove.

Closed named branches exclude a whole snapshot from new assignment choices, never silently narrow it. Restaurant withdrawal empties new assignment choices, while authorized ordinary removal remains available for existing assignments, including closed-branch associations. All-branches scope stays distinct from a named closed-branch selection. Each Dashboard change applies to one role and requires the original session and restaurant.

## Invitation role choices keep invitation permissions independent

`TeamPolicy::viewInvitations`, `inviteEmployees` and `administerInvitations` each require Dashboard entry and the corresponding restaurant permission. Dashboard checks the session, restaurant binding and action permission before validating changes. Invite employees opens the creation form without exposing other recipients. View invitations opens history without granting any action. An actor with only Administer invitations can manage a known invitation directly. Opening the page requires View invitations or Invite employees.

`RoleAdministration::reviewInvitations` builds the page under a shared restaurant lock. After withdrawal, only authorized history remains available. A hidden section has a null role list. An empty list means the actor has permission but no eligible roles, so an administrator with history access can still cancel a pending offer.

`RoleAdministration::invitationRoleChoices` takes an explicit restaurant, actor and action. It requires active Dashboard employment and returns selectable snapshot IDs under a shared restaurant lock. Missing action authority or restaurant withdrawal returns no choices; unrelated actions are rejected. Both reads check `inviteEmployees` for initial roles and `administerInvitations` for replacements. Given a snapshot, each ability calls `EffectivePermissions::canDelegate` for its own action. Neither requires Assign roles or the role's operational permissions. A non-owner can select only roles on their current delegation list and never personnel-administration grants. The owner can select ordinary administrative snapshots without a delegation list.

Choices preserve duplicate snapshot references without changing grants or exposing profiles, contact details or full catalog data. Non-active named branches remain selectable until closure; one closed branch excludes a whole named-scope snapshot, while all-branches and restaurant-level snapshots remain distinct.

## Employee invitations grant access only on explicit acceptance

`EmployeeInvitations` allows one pending offer per restaurant and account email. Under the restaurant write lock, it authorizes the supplied actor for the exact snapshot on issuance (including retries), replacement and resend. Cancellation requires Administer invitations without a delegation allowance. Dashboard rejects stale revisions on pending offers.

Replacement changes the authorizer and increments the revision; resend does neither. Both preserve the original three-day database deadline. Directory reads, delivery and recipient decisions check the stored authorizer's `inviteEmployees` permission for the original role or `administerInvitations` after replacement. Role removal and delegation writes recheck outstanding offers in the same transaction. Employment and restaurant lifecycle writers must hold the restaurant lock and save the models so their cancellation hooks run; bulk SQL updates bypass those hooks.

`EmployeeInvitationPolicy::accessAsRecipient` requires a verified account matching the invited email and, after a response, the recorded respondent. It requires neither employment nor Dashboard access. A link addressed to a different email returns 404. Review and response reload and lock the account before locking the restaurant and rechecking the recipient policy.

Settings → Teams lists pending offers for the account's current verified email. `EmployeeInvitations::pendingFor` takes shared locks on the account first, then on matching restaurants in ID order. It checks the same status as the Dashboard directory without changing the offers. Expiry, restaurant withdrawal or loss of the authorizer's permission hides the link. An offer that only needs a replacement role stays visible.

Invitation emails link directly to the offer. Laravel keeps the review destination through sign-in or registration and email verification in the same browser session. Reviewing the role does not join the restaurant. Accept and decline submit the revision bound to that account; a changed role requires a fresh decision. Acceptance rechecks authority, scope, time and employment, then activates exactly that snapshot. Returning after termination clears old assignments and delegation. Retrying a completed response returns its outcome without restoring access. Acceptance does not switch teams, create a PIN or sign in to Dashboard or Service.

## Owners can deactivate or terminate employment

`TeamPolicy::manageEmployment` reserves deactivation, termination and access to private owner notes for the restaurant’s active owner, even after withdrawal. The employee profile uses this permission to show those controls. Dashboard checks it on each of these routes before looking up the target employee or validating a form. `EmployeeLifecycle` rechecks the supplied actor under the restaurant lock for reviews, confirmations, retries and note requests. Reactivation and voluntary departure have separate rules.

Owners can deactivate active employees and terminate active or inactive employees. They cannot change their own employment. Dashboard shows the restaurant, employee, state change and number of pending invitations the employee currently authorizes. Confirmation covers that action, session, restaurant, owner, employee, employment version and invitation set. A repeated attempt cannot affect a later activation.

Deactivation requires no extra credentials. Termination checks the current password and configured second factor in the same transaction as the change. It never grants reusable confirmation. At five minutes after verification the transaction must roll back, including any recovery code replacement. A terminated employee must accept a new invitation to return.

Both actions retain historical assignments, clear delegation and increment the restaurant-specific Dashboard entry version. Saving the membership cancels the employee’s pending authorizations. Termination also cancels a pending reactivation and requires a new review if that request changed. An optional encrypted owner note never enters mail or shared page data. The current owner can request only the latest change’s note for a non-active employee. The request checks the original Dashboard context and retention deadline. Hiding the note or switching tabs clears the visible text. The employee email contains only the restaurant and outcome.

## Employees can leave without Dashboard access

Settings → Teams lets a verified non-owner leave their own active or inactive employment. Inactive restaurants appear separately and cannot be opened as active teams. Personal teams and ownership are protected. The employee reviews the restaurant, identity, state and cancellations, then confirms with their current password and configured second factor. No manager approval or reason is required.

Departure ends access like termination. The personal account and other employments stay intact. Returning requires a new invitation and acceptance. The departing employee and current owner receive separate emails with independent retries. Departure invalidates personal Service access, terminal selections and the restaurant PIN. Temporary deactivation instead preserves the PIN for a fresh unlock after a valid return.

## Returning does not restart the history deadline

Deactivation, termination and departure record the assigned role IDs with the employment change. Deactivation alone starts no clock. Termination or departure sets a deadline 12 calendar months later for that change and the period’s open deactivations, including private reasons. February 29 maps to February 28 the following year. The directory hides terminated employments at the latest closed period’s deadline, without hiding active or inactive returns. [Scheduled cleanup](employee-retention.md) removes expired history independently.

Accepting a new invitation replaces assignments without changing earlier deadlines. Historical IDs never grant access. Assignment and delegation reviews include the target’s Dashboard entry version so a form opened before departure cannot change a rehired employee’s access, even if the role IDs match.

## Reactivation requires both owner review and employee acceptance

`TeamPolicy::manageEmployeeReactivations` requires the restaurant owner to have active employment. Dashboard checks this permission before looking up the employee or validating a change. `EmployeeReactivations` rechecks the supplied actor under the restaurant lock for review, send, replacement, resend and cancellation. Only inactive employees other than the owner qualify. Withdrawal blocks reactivation even when the owner can still terminate employment.

Dashboard → Employees → Reactivation shows historical roles separately from an empty selection. The owner proposes a complete set of roles. One request can be pending per employment. Replacing roles invalidates the employee’s previous review. Neither replacement nor explicit resend extends the original three-day deadline.

`EmployeeReactivationPolicy::accessAsRecipient` requires the verified account identified by the request’s employee ID. It follows that account through verified email changes and requires no Dashboard access. A link for another account returns 404. Listing, review and response lock the employee account before the restaurant. For Settings → Teams, `EmployeeReactivations::pendingFor` locks matching restaurants in ID order and lists pending requests by expiry. A request that needs replacement roles stays visible but cannot be accepted.

For pending requests, the list, review, response and offer emails check the proposing owner’s current authority. Delivery also checks the recipient policy before sending or resending a request and the current owner’s permission before emailing a response.

Cancellation, decline, loss of authority, withdrawal or expiry restores no access. Acceptance rechecks employment, the deadline and every proposed scope under the restaurant lock. It replaces assignments with exactly the reviewed snapshots, clears delegation and requires fresh area entry. The request retains previous role references. Replaying a response cannot restore a subsequently removed role.

## Ended offers disappear after 30 days

Dashboard and recipient links stop showing invitations and reactivation requests 30 days after acceptance, decline, cancellation or expiry. Expiry counts from the original three-day deadline even if nobody opens the link. Existing rows without an end time use their original expiry as the cutoff reference. Hiding a request does not undo employment, reset the owner’s review or prevent a fresh offer. This visibility rule does not erase stored data or replace the separate delivery deadline.

## Employee email runs after commit

Invitation and reactivation offers, explicit resends, responses, deactivation, termination, departure and PIN setup/replacement schedule email in the same transaction as the change. Laravel’s scheduler runs `php artisan employees:deliver` every minute. Configure a direct mail transport, the public HTTPS `APP_URL`, a sender and the scheduler before enabling delivery. When work is due, the command checks the sender address and transport before reserving an attempt. It rejects the default log mailer, composite transports, configured recipient overrides and HTTP account links. Only tests may use the in-memory transport without HTTPS. A valid address does not prove that the provider has verified the sender.

The command claims up to 100 due notices per run. Each send rechecks the current offer, authority, branches, recipient eligibility and original deadline. Role replacement alone sends nothing; a queued offer uses the current role. The account link carries no acceptance credential. Responses go only to the current active owner’s verified address and include only the employee name and outcome. Expiry and cancellation send nothing.

The command reserves a retry before contacting the provider, without holding a restaurant lock during mail delivery. It retries after five minutes and then one hour, with three total attempts. These are implementation defaults, not an SLA. A provider may accept a message before an acknowledgment is lost; a retry can duplicate the email, never the access change. Delivery stops at 30 days from the event. Repeated submissions of the same resend attempt produce one notice. Distinct explicit resends are separate events; no numeric resend budget has been approved.

During an outage, check scheduler failures, due counts and oldest pending age without exporting addresses, bodies, links or provider diagnostics. Correct the transport, sender or HTTPS configuration and restart workers with refreshed configuration. Let the scheduler resume due work. Never reset attempt counts, replay an employment change or move an offer deadline. For an exhausted offer, an authorized administrator can request a fresh resend only while it remains eligible. Verify delivery, provider retry behavior, suppression rules and metadata retention in a controlled provider environment before release.

## All included mutations share one lock order

Each `RoleAdministration` mutation starts a SQL transaction and locks the explicit restaurant row before checking current ownership, employment, assignments or delegation. The check and write therefore share the same serialization point. Delegation-list replacement additionally rejects a stale reviewed list revision. Uniqueness and composite foreign keys reject duplicate employment/assignments/attempts and cross-restaurant assignment/delegation records.

Directory, catalog, administrative staffing, PIN preparation and Service availability reads hold a shared lock on the same restaurant row while they check access and build the result. Readers can run together. Role writers cannot revoke authority or change assignments midway through a read. Dashboard locks the account before the restaurant.

Future establishment writers must coordinate with this protocol. Losing the authority behind an offer cancels it in the same transaction. Restoring authority later cannot reopen that offer.

## Validation maps to a bounded part of the acceptance contract

`EmployeeAccessTest` covers MEC-25 template allocations, Service/North + Terminals/South composition, partial overlap/removal, future branches, immutable definitions, deliberate duplicates versus retries, stale review, invalid names/scopes, owner creation/list authority, distinct delegation lists without operational access, protected targets, current employment, owner self-management, and C1 preparation exclusions. Hypothetical independent-grant fixtures are explicitly labeled analytical; the product cannot create their permission subsets. Registration and account-deletion tests cover the affected account boundaries.

The full PHP suite was exercised on disposable SQLite and PostgreSQL 17 databases. A separate two-connection PostgreSQL validation observed a waiting assignment's SQL lock, committed delegation revocation, then verified denial with no assignment; an assignment committed before revocation remained. Two concurrent confirmations of one creation attempt returned the same snapshot. This evidence covers the included kernel's ordering, not offer/session/credential races or PostgreSQL 18 deployment validation.

Directory/catalog scenarios cover MEC-25 R3a's empty/North-only delegation with restaurant-wide viewing, Service/terminal denials, independent viewing permissions and Dashboard prerequisite, exact privacy projections, inactive/terminated historical roles, duplicate/unused snapshot references, scope preservation and cross-restaurant isolation. A separate two-process PostgreSQL probe observed a read waiting on the restaurant lock, committed the actor's role revocation, then verified that the waiting read denied access; the pre-revocation read succeeded. The probe and test databases were removed afterward.

Removal-preview scenarios cover R2's partial overlap followed by actual North denial/South retention, unrelated permissions, disjoint scopes, duplicate snapshots, named/all-branches overlap in both directions, shared restaurant-level Dashboard entry, owner self-management, protected targets, independent Remove roles authority, inactive employment, foreign/missing assignments and delegation revocation between preview and removal.

Creation-review scenarios cover R1's complete terminal/personnel allocations, suggested and edited names, Unicode length boundaries, invalid branch-label fallback, explicit scope rejection, owner-only access, same-name/definition duplicate references and tenant isolation, deliberate duplicate creation, and no review writes. They exercise review-to-create rejection after owner/employment loss, withdrawal, branch closure or a changed name, plus all-branches coverage after a future branch appears.

Delegation-list read scenarios cover R4's empty/personal lists, distinct per-employment revisions, unchanged operational access, exact privacy projection, current identity despite stale models, explicit restaurant versus navigation preference, unused/foreign snapshot exclusion, duplicate-name references, named/all-branches scope preservation, and reading after withdrawal without allowing grant changes. Reads and subsequent writes reject lost ownership/employment, inactive/terminated targets, ordinary/terminal-only employees, and protected-owner targets. The existing single-personnel-grant analytical cases also exercise target eligibility through this reader; they remain unavailable as MVP product configurations.

Assignment-choice scenarios cover independent action permissions, empty/separate lists, delegation without operational access, self/owner/personnel protections, owner self-management, active/foreign actor and target checks, duplicate references, explicit restaurant isolation, exact ID-only output and no writes. Non-active branch fixtures remain selectable before closure; mixed closed-branch scopes are wholly excluded, all-branches scope remains distinct, and authorized ordinary removal succeeds after withdrawal. Stale choices cannot authorize writes after delegation revocation or target promotion; rejected mutations preserve assignments.

Staffing tests cover active owners without assigned roles, inactive or absent owners, administrators with empty delegation lists, read-only employees, pending invitations and restaurant isolation. Each personnel permission requires Dashboard entry, which a separate snapshot can provide. Removing the last non-owner administrator preserves coverage while the owner qualifies.

PIN-preparation access scenarios cover non-active branches without Dashboard/delegation, named/all-branches scope, mixed closed/non-closed scope without snapshot edits, zero/closed-only/future branches, unrelated terminal permissions, additive Service assignment/removal, inactive/terminated employment, missing Service permission, current withdrawal despite stale models, explicit restaurant isolation, invalid restaurant contexts, and owner Service authority.

Invitation-role choice scenarios cover separate Invite/Administer/Assign/Remove grants, action authority without Dashboard entry, empty and distinct personal delegation lists, owner-only personnel grants, duplicate references, unheld operational permissions, explicit restaurant versus navigation preference, stale list revocation, inactive/terminated/foreign actors, invalid contexts/actions, non-active branch preparation, whole closed-scope exclusion and current withdrawal. Analytical independent-grant fixtures remain unavailable as configurable MVP templates.

Available-Service scenarios cover current availability despite stale branch models, North denial with South retained, owner non-exemption, unchanged grants and PIN preparation, independent permission/scope checks, additive assignment/removal, active/inactive/terminated/absent employment, all-branches versus named coverage at newly created branches, current withdrawal despite stale restaurant models, navigation independence, and foreign/missing branch and invalid restaurant rejection. These exercise the grant/availability portion of MEC-29's acceptance examples only; no session creation, ending or fresh-unlock behavior is claimed.

Product-catalog tests deny non-owners on all eight endpoints without changing products, categories or publication. Controls cover the active owner without ordinary roles, explicit restaurant versus navigation preference, loss of ownership or employment, personal-team exclusion, withdrawal and public-menu behavior. A separate two-process PostgreSQL middleware probe observed a catalog write waiting on the restaurant lock, committed owner-employment deactivation, then observed 403 with no stale write; a previously completed authorized write remained.

## Integrated checks and release limits

`tests/Concurrency/EmployeeChangesTest.php` runs separately from the default PHP suite. It uses independent PostgreSQL processes and disposable schemas to check that waiting requests honor committed changes to authority, offers, terminal sessions and PIN retries. Run `vendor/bin/pest tests/Concurrency` against a disposable PostgreSQL database that permits schema creation. SQLite cannot exercise those row locks.

`npm run test:browser` exercises [Dashboard sign-in and activity](dashboard-sessions.md), catalog publication, employee administration, account deletion, personal Service, PIN replacement and [shared terminals](terminal-pairing.md) over local HTTPS. The suite uses isolated Chromium profiles and a virtual authenticator. [MEC-64](https://linear.app/mechero/issue/MEC-64) tracks physical devices, deployment checks and the remaining release evidence.

The browser runner saves the latest failed trace for each test under `storage/logs/playwright/`, outside the results directory Playwright clears on reruns. Open the printed path with `npx playwright show-trace <path>`. Traces can include session cookies and request bodies. Keep them local and delete them after diagnosis.
