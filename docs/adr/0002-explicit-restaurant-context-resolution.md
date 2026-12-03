# Explicit restaurant context resolution (DEC-21)

Every request that reads or modifies a restaurant's data must identify the restaurant explicitly, even when the operation does not require a branch. This narrows DEC-05 by limiting the active selection to navigation, so changing it in one tab cannot redirect reads or writes initiated in another. The application checks restaurant access and operation-specific permissions when it processes the request.

The general entry point always leads to the restaurant selector. The application establishes the context when the user navigates to the selected restaurant's URL (DEC-42).
