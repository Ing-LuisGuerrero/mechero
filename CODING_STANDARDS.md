# Mechero coding standards

Apply these standards to the code in scope. Use the application's existing structure and conventions, the vocabulary in [CONTEXT.md](CONTEXT.md), and the decisions in [docs/adr](docs/adr). If a standard conflicts with an existing decision or convention, surface the conflict before changing the convention across the project.

## Language

- Use English for technical artifacts in the repository regardless of the language of prompts, sources of truth, or knowledge bases. This applies to code identifiers (including variable, function, and class names), comments, docblocks, test descriptions, ADRs, and other technical documentation. Use the project's established English domain vocabulary.
- Follow the target locale for user-facing strings and preserve the original wording of verbatim quotes and external values the application must retain.

## Form submission

- Every form must lock all fields and disable all form buttons as soon as the user submits it. Make text and number inputs read-only and disable other controls, including selectors and quantity steppers. Prevent repeat submissions by keyboard as well as by click or tap.
- Keep the form locked until the request finishes. If the form stays open, restore each control to its appropriate state after success, validation errors, or network failures.
- Background autosave is separate from explicit submission. If users can keep editing during autosave, preserve newer edits when a response arrives or a request fails.

## Dashboard form design

- Use the shared `SaveButton` for Save submissions. It keeps a stable width, shows “Saving” with a trailing spinner, prevents repeat submission, and announces the pending state without relying on motion. Pass the pending state of the save request itself. If another action temporarily blocks Save, disable it without showing “Saving”.
- Use `PendingActionButton` for other dashboard actions that submit changes. Give the submitting button a verb-specific label and status announcement. Only the action in progress shows a spinner.

## Entry points and business rules

- Validate external input at the entry point. Use Laravel validation for input shape, including required fields, types, lengths, and formats. Use a Form Request where appropriate and share reusable input rules through the existing validation mechanisms.
- Keep controllers, Form Requests, job handlers, and commands focused on their entry-point responsibilities. Resolve the input and required context, enforce caller authorization where applicable, delegate the use case, and translate its outcome into the transport's response.
- Keep use-case queries out of controllers, including reads for pages and lists. Ask the owning service or directory for the data and actions available to the actor in the requested scope. Load related records in batches to avoid N+1 queries, including during permission checks.
- Put business decisions and state changes in the actions, services, or domain objects that own them. An action or service may serve as the public entry point for a use case and orchestrate internal collaborators with distinct responsibilities. Enforce business invariants on every execution path, including jobs and commands that bypass HTTP.
- Use typed inputs and explicit preconditions for internal operations. When a business invariant or internal contract is violated, raise an exception that identifies the failure. Let unexpected failures propagate to the application's error handling. Translate known failures at the relevant boundary so internal code stays independent of HTTP responses and form validators. Enforce database invariants with constraints where appropriate, especially when concurrent writes can invalidate a prior check.

## Authorization

- Give independent permissions distinct Laravel policy abilities. For example, `TeamPolicy::viewTerminals` and `TeamPolicy::revokeTerminals` apply separately in each branch. The policy decides who may act. The use case and domain objects decide whether the target is eligible and how its state changes.
- Reuse the same ability for navigation, action visibility, and direct requests. Use `$actor->can(...)` to present choices and `$this->gate->forUser($actor)->authorize(...)` to enforce access for the supplied actor.
- Check route-level permissions before validating protected input. The use case must still authorize each review, confirmation, and retry. When permissions can change concurrently, recheck them against current data inside the transaction, after acquiring any required locks and before writing or returning a previous result.

## Module design and dependencies

- Prefer deep modules. Give callers a small, intention-revealing interface with clear inputs and outcomes. Keep sequencing, persistence details, and internal collaborators behind that interface. A caller should be able to invoke the use case without knowing which internal steps to run or in what order.
- Follow Tell, Don't Ask. Ask the owner of state to perform a business operation and enforce its rules there. Use queries to read and present data. For example, call `$order->cancel()` when the order owns cancellation rules, so each caller uses the same transition.
- Keep dependencies directed from entry points to use cases and from use cases to their collaborators. If two collaborators need one another, move shared behavior to its natural owner or move sequencing into the calling use case. Keep lower-level code independent of its callers.
- Check for equivalent behavior in the project, Laravel, and PHP before adding an implementation. Keep private helpers with the component whose responsibility they implement. When independent callers share a genuinely general operation, give it one reusable home named for its responsibility.
- Let Laravel's service container assemble dependencies. Declare required collaborators through constructor injection, or use method injection at container-managed entry points. Register explicit bindings in service providers when resolution needs configuration or an implementation choice. Keep dependencies visible in signatures and match the lifetime of stateful dependencies to their scope.
- Apply SOLID and design patterns when they solve a concrete responsibility, dependency, or variation problem. Apply Open/Closed at established points of variation, where a new implementation can extend behavior without scattering edits across callers. Add an interface, adapter, or extra layer when it earns its place by making an actual boundary or variation clearer.

## Restaurant and branch context

- Make required context visible in the operation's contract. Require a typed restaurant or branch argument, or use an explicit context contract when context is supplied by the caller's execution scope. A context contract must identify the required scope and raise a specific exception when internal code executes without it.
- Follow [ADR 0002](docs/adr/0002-explicit-restaurant-context-resolution.md), [ADR 0001](docs/adr/0001-explicit-branch-context-resolution.md), and [ADR 0007](docs/adr/0007-slugs-in-restaurant-and-branch-routes.md). Resolve the restaurant explicitly at the entry point. Resolve a required branch within that restaurant. Web routes identify the required scopes by slug. Jobs carry the required IDs and resolve restaurant before branch. Treat the last selection as a navigation preference. Check access and operation-specific permissions independently of context resolution.
- Keep the context requirement visible to architecture tests through a typed signature or an explicit contract. If a convention is chosen for automatic enforcement, test the declaration with an architecture test and test resolution, missing context, and cross-restaurant branch access through the applicable runtime paths.

## Database migrations

- Use one migration file per new table. Its `up()` creates that table and its `down()` drops only that table. Order files so referenced tables exist before their foreign keys are created.

## Atomic operations and locks

- When an action applies data someone reviewed, send the revision they saw. The server must check that revision and apply the change atomically. Cover every field the action will apply: for a basic product, a change to the name or category invalidates the review just as a price change does. On a mismatch, leave the public version untouched, show the latest draft, and require a new explicit confirmation.
- Prefer a datastore's native atomic operation when it can enforce the full invariant. For example, apply an increment in the database, or use a conditional update that changes a record only if it is still in the expected state. Check the operation's result so a concurrent change is handled explicitly. Use database constraints to protect invariants such as uniqueness across all writers.
- Use explicit locks only when a concrete race condition requires coordination beyond what atomic operations, constraints, or transaction isolation already provide. When locks are justified, give the workflow one clear owner for lock coordination and keep SQL and Redis lock acquisition at a consistent level across operations that share resources.
- Define a consistent acquisition order across paths that share locks. Make the affected resources, SQL row selection and ordering, Redis keys, and acquisition sequence visible at the coordination point. Acquire SQL row locks inside the transaction that uses them. For Redis locks, define the lease and wait limits and ensure ownership is released on failure. Keep the protected work within the effective lock lifetime.

## Transactions and ACID

- **Atomicity.** When related writes on the same database connection must succeed or fail together, put them in one transaction owned by the use case. Let failures abort the transaction and roll back partial changes.
- **Consistency.** Preserve business invariants at commit. Enforce them through domain logic and use database constraints where the database can express the rule.
- **Isolation.** Identify what concurrent transactions can observe or change and choose an isolation or coordination strategy that preserves the invariant. Keep transactions short.
- **Durability.** Treat a successful commit as the point at which the database change is recorded, and use storage configured for the durability the operation requires. When an external effect depends on that change, schedule it after commit. If delivery must survive a crash between commit and dispatch, record the intent in the same transaction and deliver it with retries.

## Names and values

- Use names that express business intent. Give a complex condition a descriptive boolean name when that makes its meaning visible. Extract a method or class when naming it gives the reader a clearer responsibility or a reusable operation.
- Use enums for closed sets of domain values, named constants for fixed values with domain meaning, configuration for deployment-dependent settings, and a policy or method for values derived from business rules. Keep simple literals inline when their meaning is clear and they carry no shared rule.

## Regression tests

- Write self-explanatory test names that state the expected behavior and its condition, such as “it authorizes a member when they have the required permission.” Use Pest's `it(...)` for behavior tests. Describe the business rule directly instead of relying on specification labels or shorthand.
- Test both the actions an actor can see and the ones they can invoke directly. For a reviewed write, revoke permission between review and confirmation and verify that the rejected request leaves the data unchanged.
- Test each independent reason to reject an action by changing one input at a time. For stale publication, keep the other fields fixed, assert that the public menu still shows the previous values after rejection, then verify that reviewing and publishing the new draft updates the menu.
- Make timing tests deterministic. Hold the write request open while checking the pending controls, then release it and check the resulting state. Use two tabs for stale-review scenarios so the test exercises what each person actually saw.
- Give each browser test run its own disposable database. The runner that outlives the web server must own cleanup of the database and its side files. Verify cleanup after both a successful run and a forced failure; the runner may stop the server before the server's exit handler runs.

## Review before finishing

1. Can the caller invoke the use case through one clear entry point with explicit inputs and dependencies?
2. Are input shape, authorization, and business invariants enforced where each can be checked consistently?
3. Does each helper or abstraction have a clear owner, and do dependencies flow without cycles?
4. For context-sensitive code, where is context declared, resolved, and checked? For writes, what preserves integrity on failure or under concurrency? If explicit locks are needed, where and in what order are they acquired?
5. Do names, enums, constants, and configuration make the code's intent visible? Do the relevant tests exercise the changed behavior and its important failure modes?
