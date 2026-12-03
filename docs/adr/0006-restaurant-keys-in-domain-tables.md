# Restaurant keys in domain tables (DEC-34)

New domain tables that reference a restaurant use `restaurant_id` as a foreign key to `teams.id`, in line with DEC-04 and DEC-29. Reused starter kit tables keep `team_id` so they can retain their existing relationships and flows.
