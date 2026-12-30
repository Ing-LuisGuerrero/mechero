<?php

namespace App\Policies;

use App\Enums\AccessPermission;
use App\Enums\EmploymentStatus;
use App\Models\Branch;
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

    public function viewInvitations(User $actor, Team $restaurant): bool
    {
        return $this->hasDashboardPermission($actor, $restaurant, AccessPermission::ViewInvitations);
    }

    public function inviteEmployees(User $actor, Team $restaurant, ?RoleSnapshot $role = null): bool
    {
        return $role === null
            ? $this->hasDashboardPermission($actor, $restaurant, AccessPermission::InviteEmployees)
            : $this->permissions->canDelegate($restaurant, $actor, $role, AccessPermission::InviteEmployees);
    }

    public function administerInvitations(User $actor, Team $restaurant, ?RoleSnapshot $role = null): bool
    {
        return $role === null
            ? $this->hasDashboardPermission($actor, $restaurant, AccessPermission::AdministerInvitations)
            : $this->permissions->canDelegate($restaurant, $actor, $role, AccessPermission::AdministerInvitations);
    }

    public function manageEmployment(User $actor, Team $restaurant): bool
    {
        return $this->permissions->isActiveOwner($restaurant, $actor);
    }

    public function manageEmployeeReactivations(User $actor, Team $restaurant, ?Membership $employment = null): bool
    {
        return $this->permissions->isActiveOwner($restaurant, $actor, $employment);
    }

    public function viewTerminals(User $actor, Team $restaurant, Branch $branch, ?Membership $employment = null): bool
    {
        return $this->permissions->hasTerminalPermission($restaurant, $actor, $branch, AccessPermission::ViewTerminals, $employment);
    }

    public function revokeTerminals(User $actor, Team $restaurant, Branch $branch, ?Membership $employment = null): bool
    {
        return $this->permissions->hasTerminalPermission($restaurant, $actor, $branch, AccessPermission::RevokeTerminals, $employment);
    }

    private function hasDashboardPermission(User $actor, Team $restaurant, AccessPermission $permission): bool
    {
        return $this->permissions->has($restaurant, $actor, AccessPermission::AccessDashboard)
            && $this->permissions->has($restaurant, $actor, $permission);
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
