<?php

namespace App\Actions\Teams;

use App\Enums\EmploymentStatus;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CreateTeam
{
    /**
     * Create a new team and add the user as owner.
     */
    public function handle(User $user, string $name): Team
    {
        return DB::transaction(function () use ($user, $name) {
            $team = Team::create([
                'owner_id' => $user->id,
                'name' => $name,
                'is_personal' => false,
            ]);

            $team->memberships()->create([
                'user_id' => $user->id,
                'role' => TeamRole::Owner,
                'status' => EmploymentStatus::Active,
            ]);

            $user->switchTeam($team);

            return $team;
        });
    }
}
