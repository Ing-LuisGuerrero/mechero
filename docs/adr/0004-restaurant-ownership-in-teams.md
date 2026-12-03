# Restaurant ownership in `teams` (DEC-30)

Every restaurant has a required `teams.owner_id` that references `users.id`. The direct reference guarantees one owner per restaurant, allows a user to own multiple restaurants, and keeps ownership independent of any employment relationship between that user and the same restaurant.
