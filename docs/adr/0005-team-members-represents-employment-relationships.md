# The `team_members` table represents employment relationships (DEC-31)

Each row in `team_members` represents a user's employment relationship with a restaurant. It has its own identity and is unique on `team_id` and `user_id`. Role assignments use separate records so that an employment relationship can have multiple roles. Restaurant ownership is stored in `teams.owner_id` as defined in DEC-30.
