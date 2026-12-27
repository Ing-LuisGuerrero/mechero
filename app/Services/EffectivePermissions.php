<?php

namespace App\Services;

use App\Enums\AccessPermission;
use App\Enums\EmploymentStatus;
use App\Enums\PermissionScope;
use App\Models\Branch;
use App\Models\Membership;
use App\Models\RoleSnapshot;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** Evaluates grants, Service availability prerequisites and administrative staffing, not authenticated area entry. */
class EffectivePermissions
{
    public function has(Team $restaurant, User $user, AccessPermission $permission, ?Branch $branch = null): bool
    {
        $restaurant = Team::query()->where('is_personal', false)->find($restaurant->id);
        if ($restaurant === null || $this->activeEmployment($restaurant, $user) === null) {
            return false;
        }

        if ($permission->isBranchScoped()) {
            if ($branch === null || ! $restaurant->branches()->whereKey($branch->getKey())->exists()) {
                return false;
            }
        }

        return $this->covered($restaurant, $user, $permission, $branch);
    }

    /**
     * Resolve each candidate once. A review changes only which role IDs contribute.
     *
     * @param  iterable<RoleSnapshot>  $roles
     * @param  Collection<int, Branch>  $branches
     * @return list<array{id: int, name: string, sources: array<string, list<int|string>>, stations: list<array{name:string, sources:list<int>}>}>
     */
    public function serviceSources(Team $restaurant, Membership $employment, iterable $roles, Collection $branches): array
    {
        if ($employment->team_id !== $restaurant->id || $employment->status !== EmploymentStatus::Active) {
            return [];
        }

        $labels = Branch::labels($branches);
        $branches->loadMissing('workAreas');
        $matrix = [];
        foreach ($branches->whereNull('closed_at') as $branch) {
            $sources = [];
            foreach (AccessPermission::SERVICE as $permission) {
                $ids = [];
                if ($restaurant->owner_id === $employment->user_id && $permission->isGrantedToOwner()) {
                    $ids[] = 'owner';
                }
                foreach ($roles as $role) {
                    if ($this->grants($role, $permission, $branch)) {
                        $ids[] = $role->id;
                    }
                }
                $sources[$permission->value] = $ids;
            }
            $stations = [];
            foreach ($branch->ticketStations() as $key => $name) {
                $ids = [];
                foreach ($roles as $role) {
                    if (isset($role->grants[AccessPermission::ViewTickets->value]['stations'][$key])) {
                        $ids[] = $role->id;
                    }
                }
                $stations[] = ['name' => $name, 'sources' => $ids];
            }
            $matrix[] = ['id' => $branch->id, 'name' => $labels[$branch->id], 'sources' => $sources, 'stations' => $stations];
        }

        return $matrix;
    }

    /** @return array<string,string> */
    public function ticketStations(Team $restaurant, User $actor, Branch $branch): array
    {
        $authorized = [];
        foreach ($this->roles($restaurant, $actor) as $role) {
            if ($this->grants($role, AccessPermission::ViewTickets, $branch)) {
                $authorized += $role->grants[AccessPermission::ViewTickets->value]['stations'] ?? [];
            }
        }

        return $authorized ? array_intersect_key($branch->ticketStations(), $authorized) : [];
    }

    /**
     * @param  Collection<int, RoleSnapshot>  $roles
     * @param  Collection<int, Branch>  $branches
     * @return list<int>
     */
    public function floorWithoutEntry(Team $restaurant, User $employee, Collection $roles, Collection $branches): array
    {
        $missing = [];
        foreach ($branches as $branch) {
            if (! $branch->closed_at && $this->covered($restaurant, $employee, AccessPermission::ViewFloor, $branch, $roles)
                && ! $this->covered($restaurant, $employee, AccessPermission::AccessService, $branch, $roles)) {
                $missing[] = $branch->id;
            }
        }

        return $missing;
    }

    /** @param Collection<int, RoleSnapshot>|null $roles */
    private function covered(Team $restaurant, User $user, AccessPermission $permission, ?Branch $branch, ?Collection $roles = null): bool
    {
        if ($restaurant->owner_id === $user->id && $permission->isGrantedToOwner()) {
            return true;
        }

        foreach ($roles ?? $this->roles($restaurant, $user) as $role) {
            if ($this->grants($role, $permission, $branch)) {
                return true;
            }
        }

        return false;
    }

    public function grants(RoleSnapshot $role, AccessPermission $permission, ?Branch $branch): bool
    {
        if (in_array($permission, AccessPermission::PROTECTED_CHECKOUT, true)) {
            return false;
        }
        $grant = $role->grants[$permission->value] ?? null;
        if ($grant === null) {
            return false;
        }
        if (! $permission->isBranchScoped()) {
            return $grant['scope'] === PermissionScope::Restaurant->value;
        }

        return $branch !== null && $role->restaurant_id === $branch->restaurant_id
            && ($grant['scope'] === PermissionScope::AllBranches->value
                || ($grant['scope'] === PermissionScope::NamedBranches->value && in_array($branch->getKey(), $grant['branch_ids'], true)));
    }

    /**
     * Current Service grants, independent of availability, PINs and device authorization.
     *
     * @return Collection<int, Membership>
     */
    public function serviceEmployees(Team $restaurant, Branch $branch): Collection
    {
        if ($branch->restaurant_id !== $restaurant->id || $restaurant->withdrawn_at !== null) {
            return new Collection;
        }

        $roleIds = RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->get()
            ->filter(fn (RoleSnapshot $role) => $this->grants($role, AccessPermission::AccessService, $branch))->modelKeys();
        $assigned = DB::table('role_assignments')->where('restaurant_id', $restaurant->id)->whereIn('role_snapshot_id', $roleIds)->select('membership_id');

        return $restaurant->memberships()->where('status', EmploymentStatus::Active)
            ->where(fn ($query) => $query->where('user_id', $restaurant->owner_id)->orWhereIn('id', $assigned))
            ->with('user:id,name')->orderBy('id')->get();
    }

    /** @return list<array{id: int, name: string, floorRevision?: string}> Discovery only, never an authorization decision. */
    public function availableServiceBranches(Team $restaurant, User $user): array
    {
        $restaurant = Team::query()->where('is_personal', false)->whereNull('withdrawn_at')->find($restaurant->id);
        if (! $restaurant || ! $this->activeEmployment($restaurant, $user)) {
            return [];
        }

        $roles = $this->roles($restaurant, $user);

        $branches = $restaurant->branches()->where('is_active', true)->whereNull('closed_at')
            ->orderBy('name')->orderBy('id')->get()
            ->filter(fn (Branch $branch) => $restaurant->owner_id === $user->id || $roles->contains(fn (RoleSnapshot $role) => $this->grants($role, AccessPermission::AccessService, $branch)));
        $available = [];
        $labels = Branch::labels($branches);
        foreach ($branches as $branch) {
            $choice = ['id' => $branch->id, 'name' => $labels[$branch->id]];
            // Invalidate a personal tab on resume or activity even when entry survives a floor grant removal.
            if ($branch->table_service && $this->covered($restaurant, $user, AccessPermission::ViewFloor, $branch, $roles)) {
                $choice['floorRevision'] = hash('sha256', json_encode([
                    $branch->resource_period_started_at,
                    $this->covered($restaurant, $user, AccessPermission::ViewBillDetails, $branch, $roles),
                    $this->covered($restaurant, $user, AccessPermission::OpenBill, $branch, $roles),
                    $this->covered($restaurant, $user, AccessPermission::UpdateGuestCount, $branch, $roles),
                    $this->covered($restaurant, $user, AccessPermission::TakeOrders, $branch, $roles),
                    $this->covered($restaurant, $user, AccessPermission::ViewOwnTableHistory, $branch, $roles),
                    $this->covered($restaurant, $user, AccessPermission::ViewAnyTableHistory, $branch, $roles),
                ], JSON_THROW_ON_ERROR));
            }
            $available[] = $choice;
        }

        return $available;
    }

    /** @return list<array{id: int, name: string, view: bool, revoke: bool, authorize: bool}> */
    public function terminalBranches(Team $restaurant, User $actor): array
    {
        if (! $this->has($restaurant, $actor, AccessPermission::AccessDashboard)) {
            return [];
        }
        $owner = $restaurant->owner_id === $actor->id;
        $roles = $this->roles($restaurant, $actor);
        $branches = [];
        $locations = $restaurant->branches()->orderBy('name')->orderBy('id')->get();
        $labels = Branch::labels($locations);
        foreach ($locations as $branch) {
            $view = $owner || $roles->contains(fn (RoleSnapshot $role) => $this->grants($role, AccessPermission::ViewTerminals, $branch));
            $revoke = $owner || $roles->contains(fn (RoleSnapshot $role) => $this->grants($role, AccessPermission::RevokeTerminals, $branch));
            $authorize = ! $restaurant->withdrawn_at && ! $branch->closed_at && ($owner || $roles->contains(fn (RoleSnapshot $role) => $this->grants($role, AccessPermission::AuthorizeTerminals, $branch)));
            if ($view || $revoke || $authorize) {
                $branches[] = ['id' => $branch->id, 'name' => $labels[$branch->id], 'view' => $view, 'revoke' => $revoke, 'authorize' => $authorize];
            }
        }

        return $branches;
    }

    public function activeEmployment(Team $restaurant, User $user): ?Membership
    {
        return $restaurant->memberships()->where('user_id', $user->id)
            ->where('status', EmploymentStatus::Active)->first();
    }

    /** Only supply employment read under the current restaurant lock. */
    public function isActiveOwner(Team $restaurant, User $user, ?Membership $employment = null): bool
    {
        if ($restaurant->is_personal || $restaurant->owner_id !== $user->id) {
            return false;
        }
        if ($employment === null) {
            return $this->activeEmployment($restaurant, $user) !== null;
        }

        return $employment->team_id === $restaurant->id
            && $employment->user_id === $user->id
            && $employment->status === EmploymentStatus::Active;
    }

    /**
     * Checks current grants and branch availability only, not identity, session or device validity.
     * PIN preparation has a separate, broader availability rule.
     */
    public function hasAvailableServiceAccess(Team $restaurant, User $user, Branch $branch): bool
    {
        return DB::transaction(function () use ($restaurant, $user, $branch) {
            $restaurant = Team::query()->where('is_personal', false)->sharedLock()->find($restaurant->id);
            if ($restaurant === null || $restaurant->withdrawn_at !== null) {
                return false;
            }

            $branch = $restaurant->branches()->where('is_active', true)
                ->whereNull('closed_at')->find($branch->id);

            return $branch !== null && $this->has($restaurant, $user, AccessPermission::AccessService, $branch);
        });
    }

    /**
     * Checks grant-based eligibility only; PIN setup still requires account confirmation and configured MFA.
     * A branch need not be active for preparation. This does not authorize Service entry or change a PIN.
     */
    public function hasServiceAccessForPinPreparation(Team $restaurant, User $user): bool
    {
        return DB::transaction(function () use ($restaurant, $user) {
            $restaurant = Team::query()->where('is_personal', false)->sharedLock()->find($restaurant->id);
            if ($restaurant === null || $restaurant->withdrawn_at !== null || $this->activeEmployment($restaurant, $user) === null) {
                return false;
            }

            foreach ($restaurant->branches()->whereNull('closed_at')->get() as $branch) {
                if ($this->has($restaurant, $user, AccessPermission::AccessService, $branch)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * Checks for an active owner or an active employee with Dashboard access and personnel-management permission.
     * This staffing check does not activate branches or authorize Dashboard or Service entry.
     */
    public function hasAdministrativeEmployee(Team $restaurant): bool
    {
        return DB::transaction(function () use ($restaurant) {
            $restaurant = Team::query()->where('is_personal', false)->sharedLock()->find($restaurant->id);
            if ($restaurant === null || ($owner = User::query()->find($restaurant->owner_id)) === null) {
                return false;
            }

            if ($this->activeEmployment($restaurant, $owner) !== null) {
                return true;
            }

            foreach ($restaurant->memberships()->where('status', EmploymentStatus::Active)->with('user:id')->get() as $employment) {
                if ($this->has($restaurant, $employment->user, AccessPermission::AccessDashboard)
                    && $this->isPersonnelAdministrator($restaurant, $employment->user)) {
                    return true;
                }
            }

            return false;
        });
    }

    public function isPersonnelAdministrator(Team $restaurant, User $user): bool
    {
        foreach ($this->roles($restaurant, $user) as $role) {
            if ($this->grantsPersonnelAdministration($role->grants)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $grants */
    public function grantsPersonnelAdministration(array $grants): bool
    {
        foreach (array_keys($grants) as $permission) {
            if (AccessPermission::from($permission)->isPersonnelAdministration()) {
                return true;
            }
        }

        return false;
    }

    /** The shared delegation check for role assignment, removal and invitation role selection. */
    public function canDelegate(Team $restaurant, User $actor, RoleSnapshot $role, AccessPermission $action): bool
    {
        if (! in_array($action, [AccessPermission::AssignRoles, AccessPermission::RemoveRoles, AccessPermission::InviteEmployees, AccessPermission::AdministerInvitations], true)) {
            throw new \InvalidArgumentException('This action does not select an existing role.');
        }

        $current = Team::query()->where('is_personal', false)->find($restaurant->id);
        $role = RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->find($role->id);
        if ($current === null || $role === null || ($employment = $this->activeEmployment($current, $actor)) === null) {
            return false;
        }
        if ($current->owner_id === $actor->id) {
            return true;
        }

        return $this->has($current, $actor, AccessPermission::AccessDashboard)
            && $this->has($current, $actor, $action)
            && ! $this->grantsPersonnelAdministration($role->grants)
            && DB::table('role_delegations')->where('restaurant_id', $current->id)
                ->where('membership_id', $employment->id)->where('role_snapshot_id', $role->id)->exists();
    }

    /** @param array<string, array{scope: string, branch_ids: list<int>}> $grants */
    public function branchesAreSelectable(Team $restaurant, array $grants): bool
    {
        foreach ($grants as $grant) {
            if ($grant['scope'] === PermissionScope::NamedBranches->value
                && $restaurant->branches()->whereIn('id', $grant['branch_ids'])->whereNull('closed_at')->count() !== count($grant['branch_ids'])) {
                return false;
            }
        }

        return true;
    }

    /** @return Collection<int, RoleSnapshot> */
    public function roles(Team $restaurant, User $user): Collection
    {
        $employment = $this->activeEmployment($restaurant, $user);

        return RoleSnapshot::query()->where('restaurant_id', $restaurant->id)
            ->whereIn('id', DB::table('role_assignments')->select('role_snapshot_id')
                ->where('restaurant_id', $restaurant->id)->where('membership_id', $employment?->id))
            ->get();
    }
}
