<?php

namespace App\Actions\Teams;

use App\Enums\EmploymentStatus;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CreateTeam
{
    public function handle(User $user, string $name, ?string $restaurantSlug = null, string $headquartersSlug = 'main'): Team
    {
        return DB::transaction(function () use ($user, $name, $restaurantSlug, $headquartersSlug) {
            $team = Team::create([
                'owner_id' => $user->id,
                'name' => $name,
                'slug' => $restaurantSlug,
                'is_personal' => false,
            ]);

            $team->memberships()->create([
                'user_id' => $user->id,
                'status' => EmploymentStatus::Active,
            ]);

            $headquarters = $team->createPendingBranch($headquartersSlug);
            DB::table('restaurant_headquarters')->insert(['restaurant_id' => $team->id, 'branch_id' => $headquarters->id]);
            $user->switchTeam($team);

            return $team;
        });
    }
}
