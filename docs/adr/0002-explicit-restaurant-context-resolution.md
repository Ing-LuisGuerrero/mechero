# Explicit restaurant context resolution (DEC-21)

Every request that reads or modifies a restaurant's data must identify the restaurant explicitly, even when the operation does not require a branch. This narrows DEC-05 by limiting the active selection to navigation, so changing it in one tab cannot redirect reads or writes initiated in another. The application checks restaurant access and operation-specific permissions when it processes the request.

The general entry point always leads to the restaurant selector. The application establishes the context when the user navigates to the selected restaurant's URL (DEC-42).

The **preferred restaurant** (`users.current_team_id`) is a saved navigation preference. The selector may suggest it only if the user still has access. It neither grants access nor supplies a missing restaurant for a read or write. Visiting another restaurant's URL does not overwrite the preference.

**Write-target invariant:** A write must target the restaurant shown when the user initiated the action, or fail without writing. The form carries that target from render to submission. On submission, the server resolves the target and rechecks authorization; it never substitutes the preferred restaurant. For example, if one tab shows A’s settings and another selects B, saving the original form may rename A, never B. If access to A was revoked, neither restaurant is renamed.

The **current restaurant** is fixed for one operation. An HTTP request identifies it in the route; a tenant-scoped job carries the `restaurant_id` captured at dispatch; a command takes an explicit restaurant argument or reads it from configuration for that specific task. For example, switching the preferred restaurant after queuing an export cannot change which restaurant is exported.

Once the entry point establishes the restaurant, downstream code may use `RestaurantContext` without passing the restaurant through every call. Tenant work must stop if no context was established or if code tries to switch restaurants during the operation. The context identifies which restaurant to query; it does not replace record scoping or permission checks.
