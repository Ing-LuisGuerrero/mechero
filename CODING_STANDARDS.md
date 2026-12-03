# Mechero coding standards

Apply these standards to the code in scope. Use the application's existing structure and conventions, the vocabulary in [CONTEXT.md](CONTEXT.md), and the decisions in [docs/adr](docs/adr). If a standard conflicts with an existing decision or convention, surface the conflict before changing the convention across the project.

## Entry points and business rules

- Validate external input at the entry point. Use Laravel validation for input shape, including required fields, types, lengths, and formats. Use a Form Request where appropriate and share reusable input rules through the existing validation mechanisms.
- Keep controllers, Form Requests, job handlers, and commands focused on their entry-point responsibilities. Resolve the input and required context, enforce caller authorization where applicable, delegate the use case, and translate its outcome into the transport's response.
- Put business decisions and state changes in the actions, services, or domain objects that own them. An action or service may serve as the public entry point for a use case and orchestrate internal collaborators with distinct responsibilities. Enforce business invariants on every execution path, including jobs and commands that bypass HTTP.
- Use typed inputs and explicit preconditions for internal operations. When a business invariant or internal contract is violated, raise an exception that identifies the failure. Let unexpected failures propagate to the application's error handling. Translate known failures at the relevant boundary so internal code stays independent of HTTP responses and form validators. Enforce database invariants with constraints where appropriate, especially when concurrent writes can invalidate a prior check.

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

## Transactions and locks

- Give each workflow one clear owner for its transaction and lock coordination. Keep SQL and Redis lock acquisition at a consistent level for operations that share resources. Use the existing coordination point or establish one when the workflow needs it.
- Define a consistent acquisition order across paths that share locks. Make the affected resources, SQL row selection and ordering, Redis keys, and acquisition sequence visible at the coordination point. Acquire SQL row locks inside the transaction that uses them. For Redis locks, define the lease and wait limits and ensure ownership is released on failure. Keep the protected work within the effective lock lifetime.

## Names and values

- Use names that express business intent. Give a complex condition a descriptive boolean name when that makes its meaning visible. Extract a method or class when naming it gives the reader a clearer responsibility or a reusable operation.
- Use enums for closed sets of domain values, named constants for fixed values with domain meaning, configuration for deployment-dependent settings, and a policy or method for values derived from business rules. Keep simple literals inline when their meaning is clear and they carry no shared rule.

## Review before finishing

1. Can the caller invoke the use case through one clear entry point with explicit inputs and dependencies?
2. Are input shape, authorization, and business invariants enforced where each can be checked consistently?
3. Does each helper or abstraction have a clear owner, and do dependencies flow without cycles?
4. For context-sensitive code, where is context declared, resolved, and checked? For concurrent writes, where are locks acquired and in what order?
5. Do names, enums, constants, and configuration make the code's intent visible? Do the relevant tests exercise the changed behavior and its important failure modes?
