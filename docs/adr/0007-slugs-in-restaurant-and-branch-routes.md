# Slugs in restaurant and branch routes (DEC-37 to DEC-39)

Web routes identify restaurants and branches by user-chosen slugs. Slugs must follow a valid format and cannot use reserved words. A restaurant slug is unique across Mechero, and a branch slug is unique within its restaurant because it is resolved in that restaurant's context. Changing the display name leaves the slug and existing links intact.

In V1, the user chooses the slug when creating the entity, and it stays fixed (DEC-40). The value remains reserved within its uniqueness scope even if the entity is archived or deleted, so an old link never identifies a different entity (DEC-41).
