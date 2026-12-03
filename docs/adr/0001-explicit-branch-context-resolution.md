# Explicit branch context resolution (DEC-20)

Every request that requires branch context explicitly identifies the branch so that a selection in another tab cannot change where an operation runs. The branch must belong to the active restaurant, and each operation still checks permissions and scope. If the last selected branch is saved, it is used only as a navigation preference and is offered only if it remains available to the user.

The branch lookup is scoped to the restaurant explicitly identified in the request. If the branch does not exist there, the request returns `404` before setting the branch context (DEC-35). For all web operations, including writes, route parameters identify the restaurant and branch whenever their contexts are required (DEC-36).

Opening an operational module from the restaurant level shows the branch selector. Links that already identify a branch open the module directly (DEC-43).

Jobs that require branch context receive `restaurant_id` and `branch_id` explicitly. The worker establishes the restaurant context first and resolves the branch within that restaurant before running the job (DEC-44).
