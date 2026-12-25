<?php

namespace App\Policies;

use App\Enums\AccessPermission;
use App\Enums\EmploymentStatus;
use App\Models\Membership;
use App\Models\RoleSnapshot;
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

    public function viewRoleAssignments(User $actor, Team $restaurant): bool
    {
        return $this->permissions->has($restaurant, $actor, AccessPermission::AccessDashboard)
            && $this->permissions->has($restaurant, $actor, AccessPermission::ViewEmployees)
            && $this->permissions->has($restaurant, $actor, AccessPermission::ViewRoles);
    }

    public function assignRole(User $actor, Team $restaurant, Membership $employment, RoleSnapshot $role): bool
    {
        return $this->permissions->canDelegate($restaurant, $actor, $role, AccessPermission::AssignRoles)
            && $this->canChangeRolesFor($actor, $restaurant, $employment);
    }

    public function removeRole(User $actor, Team $restaurant, Membership $employment, RoleSnapshot $role): bool
    {
        return $this->permissions->canDelegate($restaurant, $actor, $role, AccessPermission::RemoveRoles)
            && $this->canChangeRolesFor($actor, $restaurant, $employment);
    }

    private function canChangeRolesFor(User $actor, Team $restaurant, Membership $employment): bool
    {
        if ($employment->team_id !== $restaurant->id || $employment->status !== EmploymentStatus::Active) {
            return false;
        }
        if ($restaurant->owner_id === $actor->id) {
            return true;
        }

        return $employment->user_id !== $actor->id
            && $employment->user_id !== $restaurant->owner_id
            && ! $this->permissions->isPersonnelAdministrator($restaurant, $employment->user);
    }
}
