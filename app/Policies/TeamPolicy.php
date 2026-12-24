<?php

namespace App\Policies;

use App\Models\Team;
use App\Models\User;
use App\Services\EffectivePermissions;

class TeamPolicy
{
    public function __construct(private EffectivePermissions $permissions) {}

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Team $team): bool
    {
        return $user->belongsToTeam($team);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return true;
    }

    public function createRole(User $actor, Team $restaurant): bool
    {
        return $this->permissions->isActiveOwner($restaurant, $actor);
    }

    public function manageRoleDelegation(User $actor, Team $restaurant): bool
    {
        return $this->permissions->isActiveOwner($restaurant, $actor);
    }
}
