<?php

namespace App\Services;

use App\Data\RoleDefinition;
use App\Enums\AccessPermission;
use App\Enums\EmploymentStatus;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Exceptions\InactiveEmployment;
use App\Exceptions\IneligibleDelegationTarget;
use App\Models\Branch;
use App\Models\Membership;
use App\Models\RoleSnapshot;
use App\Models\Team;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Internal use cases. HTTP callers must additionally enforce the approved area/assurance boundary. */
class RoleAdministration
{
    public function __construct(
        private EffectivePermissions $permissions,
        private EmployeeInvitations $invitations,
        private EmployeeAccessDirectory $directory,
        private Gate $gate,
    ) {}

    /**
     * Read-only preparation, not a confirmation credential or a reservation.
     *
     * @param  PermissionScope|array<string, array{scope: string, branches: list<int>, stations?: array<string,string>}>  $scope
     * @param  list<int>  $branchIds
     * @return array{
     *     restaurant: array{id: int, name: string}, definition: RoleDefinition, revision: string,
     *     suggested_name: string, branches: array<int, string>, all_branches_notice: string|null,
     *     area_entry: array{dashboard: bool, service: bool},
     *     consequences: array{read_only: bool, assigns_roles: bool, changes_delegation: bool},
     *     matches: list<array{id: int, name: string, template: string, grants: array<string, array{scope: string, branch_ids: list<int>}>}>
     * }
     */
    public function reviewCreation(Team $restaurant, User $owner, RoleTemplate $template, PermissionScope|array $scope, array $branchIds = [], ?string $name = null): array
    {
        return DB::transaction(function () use ($restaurant, $owner, $template, $scope, $branchIds, $name) {
            $restaurant = $this->lockRestaurant($restaurant);
            $this->gate->forUser($owner)->authorize('createRole', $restaurant);
            $this->requireNewGrantsAllowed($restaurant);
            $definition = new RoleDefinition($restaurant->id, $name ?? $template->label(), $template, $scope, $branchIds);
            $this->validateDefinition($restaurant, $definition);
            $branches = $restaurant->branchLabels();
            $selected = array_intersect_key($branches, array_flip($branchIds));
            $suggestedName = $template->label().match ($scope) {
                PermissionScope::AllBranches => ' / All branches',
                PermissionScope::NamedBranches => ' / '.implode(' + ', $selected),
                default => '',
            };
            try {
                $suggested = new RoleDefinition($restaurant->id, $suggestedName, $template, $scope, $branchIds);
            } catch (InvalidArgumentException) {
                // Scope/branches already passed validation. A long or non-plain
                // branch name must not produce an invalid suggested role name.
                $suggested = new RoleDefinition($restaurant->id, $template->label().' / '.count($selected).' selected '.Str::plural('branch', count($selected)), $template, $scope, $branchIds);
            }
            if ($name === null) {
                $definition = $suggested;
            }

            return [
                'restaurant' => ['id' => $restaurant->id, 'name' => $restaurant->name],
                'definition' => $definition,
                'revision' => $definition->revision(),
                'suggested_name' => $suggested->name,
                'branches' => $branches,
                'all_branches_notice' => in_array(PermissionScope::AllBranches->value, array_column($definition->grants, 'scope'), true) ? 'Includes current and future branches.' : null,
                'area_entry' => [
                    'dashboard' => array_key_exists(AccessPermission::AccessDashboard->value, $definition->grants),
                    'service' => array_key_exists(AccessPermission::AccessService->value, $definition->grants),
                ],
                'consequences' => ['read_only' => true, 'assigns_roles' => false, 'changes_delegation' => false],
                'matches' => array_values($this->snapshotsMatchingNameOrGrants($restaurant, $definition)->map(fn (RoleSnapshot $role) => [
                    'id' => $role->id, 'name' => $role->name, 'template' => $role->template->value, 'grants' => $role->grants,
                ])->all()),
            ];
        });
    }

    /** @return Collection<int, RoleSnapshot> */
    public function matchingSnapshots(Team $restaurant, User $owner, RoleDefinition $definition): Collection
    {
        $restaurant = $restaurant->fresh() ?? throw new DomainException('Restaurant unavailable.');
        $this->gate->forUser($owner)->authorize('createRole', $restaurant);
        $this->validateDefinition($restaurant, $definition);

        return $this->snapshotsMatchingNameOrGrants($restaurant, $definition);
    }

    /** @return Collection<int, RoleSnapshot> */
    private function snapshotsMatchingNameOrGrants(Team $restaurant, RoleDefinition $definition): Collection
    {
        return RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->orderBy('id')->get()
            ->filter(function (RoleSnapshot $role) use ($definition, $restaurant) {
                // Renaming a station does not change which permissions a role grants.
                $grants = $role->grants;
                $tickets = AccessPermission::ViewTickets->value;
                if (isset($grants[$tickets]['stations'], $definition->grants[$tickets])) {
                    $grants[$tickets]['stations'] = $restaurant->ticketStationLabels($grants[$tickets]['stations']);
                }

                return $role->name === $definition->name || $grants === $definition->grants;
            })->values();
    }

    public function create(Team $restaurant, User $owner, RoleDefinition $definition, string $reviewedRevision, string $attempt): RoleSnapshot
    {
        if (! Str::isUuid($attempt)) {
            throw new InvalidArgumentException('A creation attempt must be a UUID.');
        }

        return DB::transaction(function () use ($restaurant, $owner, $definition, $reviewedRevision, $attempt) {
            $restaurant = $this->lockRestaurant($restaurant);
            $this->gate->forUser($owner)->authorize('createRole', $restaurant);
            if ($definition->restaurantId !== $restaurant->id || $definition->revision() !== $reviewedRevision) {
                throw new DomainException('The definition changed. Review the complete role again.');
            }

            $existing = RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->where('creation_attempt', $attempt)->first();
            if ($existing !== null) {
                if ($existing->reviewed_revision !== $reviewedRevision) {
                    throw new DomainException('This attempt already created a different reviewed role.');
                }

                return $existing;
            }

            $this->requireNewGrantsAllowed($restaurant);
            $this->validateDefinition($restaurant, $definition);

            return RoleSnapshot::query()->create([
                'restaurant_id' => $restaurant->id,
                'name' => $definition->name,
                'template' => $definition->template,
                'grants' => $definition->grants,
                'creation_attempt' => $attempt,
                'reviewed_revision' => $reviewedRevision,
            ]);
        });
    }

    /**
     * Read the selected snapshots and their revision together; this reserves no authority.
     *
     * @return array{
     *     restaurant: array{id: int, name: string}, administrator: array{membership_id: int, name: string},
     *     revision: string, branches: array<int, string>,
     *     roles: list<array{id: int, name: string, template: string, grants: array<string, array{scope: string, branch_ids: list<int>}>}>
     * }
     */
    public function delegationList(Team $restaurant, User $owner, User $administrator): array
    {
        return DB::transaction(function () use ($restaurant, $owner, $administrator) {
            $restaurant = $this->lockRestaurant($restaurant, write: false);
            $list = $this->readDelegation($restaurant, $owner, $administrator);

            return [
                'restaurant' => ['id' => $restaurant->id, 'name' => $restaurant->name],
                'administrator' => $list['administrator'], 'revision' => $list['revision'],
                'branches' => $restaurant->branchLabels(),
                'roles' => array_values(RoleSnapshot::query()->where('restaurant_id', $restaurant->id)
                    ->whereIn('id', $list['selected'])->orderBy('id')->get()->map(fn (RoleSnapshot $role) => [
                        'id' => $role->id, 'name' => $role->name, 'template' => $role->template->value, 'grants' => $role->grants,
                    ])->all()),
            ];
        });
    }

    /** @return array<string, mixed> */
    public function reviewDelegation(Team $restaurant, User $owner, User $administrator): array
    {
        return DB::transaction(function () use ($restaurant, $owner, $administrator) {
            $restaurant = $this->lockRestaurant($restaurant, write: false);
            $list = $this->readDelegation($restaurant, $owner, $administrator);
            $branches = $restaurant->branchLabels();
            $closed = $restaurant->closedBranchIds();
            $choices = [];
            foreach (RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->orderBy('id')->get() as $role) {
                $protected = $this->permissions->grantsPersonnelAdministration($role->grants);
                if ($protected && ! in_array($role->id, $list['selected'], true)) {
                    continue;
                }
                $choices[] = [
                    ...$this->directory->roleView($role, $branches, $restaurant),
                    'protected' => $protected,
                    'removalOnly' => ! $protected && $role->namesClosedBranch($closed),
                ];
            }

            return [...$list, 'roles' => $choices];
        });
    }

    /** @return array{administrator: array{membership_id: int, name: string}, revision: string, selected: list<int>} */
    private function readDelegation(Team $restaurant, User $owner, User $administrator): array
    {
        $this->gate->forUser($owner)->authorize('manageRoleDelegation', $restaurant);
        $employment = $this->requireDelegationAdministrator($restaurant, $administrator);
        $employment->load('user:id,name');

        return [
            'administrator' => ['membership_id' => $employment->id, 'name' => $employment->user->name],
            ...$employment->delegationSelection(),
        ];
    }

    /** @param list<int> $roleIds The complete selection from the delegation editor. */
    public function confirmDelegation(Team $restaurant, User $owner, User $administrator, array $roleIds, string $reviewedRevision): void
    {
        $this->replaceDelegationList($restaurant, $owner, $administrator, $roleIds, $reviewedRevision, allowProtectedReferences: false);
    }

    /** @param list<int> $roleIds Stored references alone never authorize personnel grants. */
    public function setDelegationList(Team $restaurant, User $owner, User $administrator, array $roleIds, string $reviewedRevision): void
    {
        $this->replaceDelegationList($restaurant, $owner, $administrator, $roleIds, $reviewedRevision, allowProtectedReferences: true);
    }

    /** @param list<int> $roleIds */
    private function replaceDelegationList(Team $restaurant, User $owner, User $administrator, array $roleIds, string $reviewedRevision, bool $allowProtectedReferences): void
    {
        DB::transaction(function () use ($restaurant, $owner, $administrator, $roleIds, $reviewedRevision, $allowProtectedReferences) {
            $restaurant = $this->lockRestaurant($restaurant);
            $this->gate->forUser($owner)->authorize('manageRoleDelegation', $restaurant);
            $this->requireNewGrantsAllowed($restaurant);
            $roleIds = array_values(array_unique($roleIds));
            $roles = RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->whereIn('id', $roleIds)->get(['id', 'grants']);
            if (! $allowProtectedReferences && $roles->contains(fn (RoleSnapshot $role) => $this->permissions->grantsPersonnelAdministration($role->grants))) {
                throw new DomainException('Only the owner can grant employee administration.');
            }
            $employment = $this->requireDelegationAdministrator($restaurant, $administrator);
            if ($employment->delegationSelection()['revision'] !== $reviewedRevision) {
                throw new DomainException('The delegation list changed. Review it again.');
            }
            if ($roles->count() !== count($roleIds)) {
                throw new DomainException('Every delegated role must belong to this restaurant.');
            }

            $employment->increment('delegation_version');
            DB::table('role_delegations')->where('restaurant_id', $restaurant->id)->where('membership_id', $employment->id)->delete();
            foreach ($roleIds as $roleId) {
                DB::table('role_delegations')->insert([
                    'restaurant_id' => $restaurant->id, 'membership_id' => $employment->id, 'role_snapshot_id' => $roleId,
                ]);
            }
            $this->invitations->recheckAuthorizer($restaurant, $administrator);
        });
    }

    /** @return array<string, mixed> */
    public function reviewAssignments(Team $restaurant, User $actor, int $membership): array
    {
        return DB::transaction(function () use ($restaurant, $actor, $membership) {
            $restaurant = $this->lockRestaurant($restaurant, write: false);
            $this->gate->forUser($actor)->authorize('viewRoleAssignments', $restaurant);
            $employment = $this->assignmentTarget($restaurant, $membership);
            $employee = $employment->user;
            [$assigned, $assignable, $removable] = $this->assignmentOptions($restaurant, $actor, $employment);
            $roles = $assigned->merge($assignable)->sortBy('id');
            $locations = $restaurant->branches()->orderBy('id')->get();
            $branches = Branch::labels($locations);
            $closed = array_values($locations->whereNotNull('closed_at')->map(fn (Branch $branch) => $branch->id)->all());
            $reviews = [];
            foreach ($roles as $role) {
                $canRemove = in_array($role->id, $removable, true);
                $missing = [];
                if ($canRemove || ! $assigned->has($role->id)) {
                    $proposed = $canRemove ? $assigned->except([$role->id]) : $assigned->merge([$role]);
                    $missing = $this->permissions->floorWithoutEntry($restaurant, $employee, $proposed, $locations);
                }
                $reviews[] = [
                    ...$this->directory->roleView($role, $branches, $restaurant),
                    'assigned' => $assigned->has($role->id), 'removable' => $canRemove,
                    'floorWithoutEntry' => array_map(fn (int $id) => $branches[$id], $missing),
                    'retainsAccess' => $canRemove && $role->overlapsAnotherRole($assigned, $closed),
                ];
            }

            return [
                'employee' => ['name' => $employee->name, 'membership_id' => $employment->id],
                'revision' => $employment->assignmentRevision($assigned->modelKeys(), $branches, $closed),
                'roles' => $reviews, 'closedBranchIds' => $closed,
                ...($actor->id === $restaurant->owner_id
                    ? ['serviceSources' => $this->permissions->serviceSources($restaurant, $employment, $roles, $locations)] : []),
            ];
        });
    }

    public function confirmAssignment(Team $restaurant, User $actor, int $membership, int $role, bool $assign, ?string $reviewedRevision): void
    {
        DB::transaction(function () use ($restaurant, $actor, $membership, $role, $assign, $reviewedRevision) {
            $restaurant = $this->lockRestaurant($restaurant);
            $this->gate->forUser($actor)->authorize('viewRoleAssignments', $restaurant);
            $snapshot = RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->findOrFail($role);
            $employment = $this->assignmentTarget($restaurant, $membership);
            $assigned = $this->permissions->roles($restaurant, $employment->user)->modelKeys();
            if ($reviewedRevision !== $employment->assignmentRevision($assigned, $restaurant->branchLabels(), $restaurant->closedBranchIds())) {
                throw new DomainException('Roles or branches changed. Review the updated access before trying again.');
            }

            $this->applyAssignment($restaurant, $actor, $employment, $snapshot, $assign ? AccessPermission::AssignRoles : AccessPermission::RemoveRoles);
        });
    }

    public function assign(Team $restaurant, User $actor, User $employee, RoleSnapshot $role): void
    {
        $this->changeAssignment($restaurant, $actor, $employee, $role, AccessPermission::AssignRoles);
    }

    public function remove(Team $restaurant, User $actor, User $employee, RoleSnapshot $role): void
    {
        $this->changeAssignment($restaurant, $actor, $employee, $role, AccessPermission::RemoveRoles);
    }

    /**
     * Advisory snapshot references only; directory/catalog fields require their own read authority.
     *
     * @return array{assignable: list<int>, removable: list<int>}
     */
    public function assignmentChoices(Team $restaurant, User $actor, User $employee): array
    {
        return DB::transaction(function () use ($restaurant, $actor, $employee) {
            $restaurant = $this->lockRestaurant($restaurant, write: false);
            if (! $this->permissions->has($restaurant, $actor, AccessPermission::AccessDashboard)) {
                throw new AuthorizationException('Dashboard entry is required for role changes.');
            }
            $employment = $this->requireEmployment($restaurant, $employee);
            [, $assignable, $removable] = $this->assignmentOptions($restaurant, $actor, $employment);

            return ['assignable' => array_map(fn (RoleSnapshot $role) => $role->id, $assignable), 'removable' => $removable];
        });
    }

    /** @return array{Collection<int, RoleSnapshot>, list<RoleSnapshot>, list<int>} */
    private function assignmentOptions(Team $restaurant, User $actor, Membership $employment): array
    {
        $assigned = $this->permissions->roles($restaurant, $employment->user)->sortBy('id')->keyBy('id');
        $removable = [];
        foreach ($assigned as $role) {
            if ($actor->can('removeRole', [$restaurant, $employment, $role])) {
                $removable[] = $role->id;
            }
        }

        $assignable = [];
        if ($restaurant->withdrawn_at === null) {
            $others = RoleSnapshot::query()->where('restaurant_id', $restaurant->id)
                ->whereNotIn('id', $assigned->modelKeys())->orderBy('id')->get();
            foreach ($others as $role) {
                if ($actor->can('assignRole', [$restaurant, $employment, $role])
                    && $this->permissions->branchesAreSelectable($restaurant, $role->grants)) {
                    $assignable[] = $role;
                }
            }
        }

        return [$assigned, $assignable, $removable];
    }

    /** @return array<string, mixed> */
    public function reviewInvitations(Team $restaurant, User $actor): array
    {
        return DB::transaction(function () use ($restaurant, $actor) {
            $restaurant = $this->lockRestaurant($restaurant, write: false);
            $canView = $actor->can('viewInvitations', $restaurant);
            $issue = $this->invitationRoles($restaurant, $actor, 'inviteEmployees');
            if (! $canView && $issue === null) {
                throw new AuthorizationException;
            }
            $manage = $canView ? $this->invitationRoles($restaurant, $actor, 'administerInvitations') : null;
            $choices = ($issue ?? []) + ($manage ?? []);
            ksort($choices);
            $branches = $restaurant->branchLabels();

            return [
                'offers' => $canView ? $this->invitations->directory($restaurant, $actor) : null,
                'issueRoles' => $issue === null ? null : array_keys($issue),
                'manageRoles' => $manage === null ? null : array_keys($manage),
                'choices' => array_map(fn (RoleSnapshot $role) => $this->directory->roleView($role, $branches, $restaurant), array_values($choices)),
            ];
        });
    }

    /**
     * Advisory role IDs only, not invitation or recipient eligibility. Writers must recheck current authority.
     *
     * @return list<int>
     */
    public function invitationRoleChoices(Team $restaurant, User $actor, AccessPermission $action): array
    {
        $ability = match ($action) {
            AccessPermission::InviteEmployees => 'inviteEmployees',
            AccessPermission::AdministerInvitations => 'administerInvitations',
            default => throw new InvalidArgumentException('Choose invitation issuance or pending-role replacement.'),
        };

        return DB::transaction(function () use ($restaurant, $actor, $ability) {
            $restaurant = $this->lockRestaurant($restaurant, write: false);
            if (! $this->permissions->has($restaurant, $actor, AccessPermission::AccessDashboard)) {
                throw new AuthorizationException('Dashboard entry is required for invitation role selection.');
            }

            return array_keys($this->invitationRoles($restaurant, $actor, $ability) ?? []);
        });
    }

    /**
     * @param  'inviteEmployees'|'administerInvitations'  $ability
     * @return array<int, RoleSnapshot>|null Roles by ID, or null when the action itself is unavailable.
     */
    private function invitationRoles(Team $restaurant, User $actor, string $ability): ?array
    {
        if ($restaurant->withdrawn_at !== null || ! $actor->can($ability, $restaurant)) {
            return null;
        }

        $choices = [];
        foreach (RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->orderBy('id')->get() as $role) {
            if ($actor->can($ability, [$restaurant, $role]) && $this->permissions->branchesAreSelectable($restaurant, $role->grants)) {
                $choices[$role->id] = $role;
            }
        }

        return $choices;
    }

    /** Advisory preview only. Removal must independently recheck current authority. */
    public function removalRetainsAccess(Team $restaurant, User $actor, User $employee, RoleSnapshot $role): bool
    {
        return DB::transaction(function () use ($restaurant, $actor, $employee, $role) {
            $restaurant = $this->lockRestaurant($restaurant, write: false);
            $employment = $this->requireEmployment($restaurant, $employee);
            $role = RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->findOrFail($role->id);
            $this->gate->forUser($actor)->authorize('removeRole', [$restaurant, $employment, $role]);
            $assigned = $this->permissions->roles($restaurant, $employee);
            if (! $assigned->contains('id', $role->id)) {
                throw new DomainException('This role is no longer assigned to the employee.');
            }

            return $role->overlapsAnotherRole($assigned, $restaurant->closedBranchIds());
        });
    }

    private function assignmentTarget(Team $restaurant, int $membership): Membership
    {
        $employment = $restaurant->memberships()->findOrFail($membership);
        if ($employment->status !== EmploymentStatus::Active) {
            throw new InactiveEmployment('This employee is no longer active. No changes were saved.');
        }

        return $employment;
    }

    private function changeAssignment(Team $restaurant, User $actor, User $employee, RoleSnapshot $role, AccessPermission $action): void
    {
        DB::transaction(function () use ($restaurant, $actor, $employee, $role, $action) {
            $restaurant = $this->lockRestaurant($restaurant);
            $employment = $this->requireEmployment($restaurant, $employee);
            $role = RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->findOrFail($role->id);
            $this->applyAssignment($restaurant, $actor, $employment, $role, $action);
        });
    }

    private function applyAssignment(Team $restaurant, User $actor, Membership $employment, RoleSnapshot $role, AccessPermission $action): void
    {
        $assignment = ['restaurant_id' => $restaurant->id, 'membership_id' => $employment->id, 'role_snapshot_id' => $role->id];
        if ($action === AccessPermission::RemoveRoles) {
            $this->gate->forUser($actor)->authorize('removeRole', [$restaurant, $employment, $role]);
            $employee = $employment->user;
            $hadDashboardEntry = $this->permissions->has($restaurant, $employee, AccessPermission::AccessDashboard);
            $removed = DB::table('role_assignments')->where($assignment)->delete();
            if (! $removed) {
                return;
            }
            $employment->increment('assignment_version');
            if ($employee->id !== $restaurant->owner_id && isset($role->grants[AccessPermission::AccessService->value])) {
                $remaining = $this->permissions->roles($restaurant, $employee);
                $lost = [];
                foreach ($restaurant->branches()->get() as $branch) {
                    if ($this->permissions->grants($role, AccessPermission::AccessService, $branch)
                        && ! $remaining->contains(fn (RoleSnapshot $other) => $this->permissions->grants($other, AccessPermission::AccessService, $branch))) {
                        $lost[] = $branch->id;
                    }
                }
                $employment->invalidateServiceEntry($lost);
            }
            if ($hadDashboardEntry && ! $this->permissions->has($restaurant, $employee, AccessPermission::AccessDashboard)) {
                // Restoring a role must not revive a session ended by
                // losing the final additive Dashboard-entry grant.
                $employment->increment('dashboard_entry_version');
            }
            if (! $this->permissions->isPersonnelAdministrator($restaurant, $employee)
                && DB::table('role_delegations')->where('restaurant_id', $restaurant->id)->where('membership_id', $employment->id)->delete()) {
                $employment->increment('delegation_version');
            }
            $this->invitations->recheckAuthorizer($restaurant, $employee);

            return;
        }

        $this->gate->forUser($actor)->authorize('assignRole', [$restaurant, $employment, $role]);
        $this->requireNewGrantsAllowed($restaurant);
        $this->validateBranches($restaurant, $role->grants);
        if (DB::table('role_assignments')->insertOrIgnore($assignment)) {
            $employment->increment('assignment_version');
        }
    }

    private function lockRestaurant(Team $restaurant, bool $write = true): Team
    {
        // All mutations in this kernel lock the restaurant first. This serializes
        // delegation/assignment revocation with writes relying on that authority.
        return Team::query()->where('is_personal', false)->lock($write)->findOrFail($restaurant->id);
    }

    private function requireEmployment(Team $restaurant, User $employee): Membership
    {
        return $this->permissions->activeEmployment($restaurant, $employee)
            ?? throw new DomainException('Ordinary role changes require active employment.');
    }

    private function requireDelegationAdministrator(Team $restaurant, User $administrator): Membership
    {
        $employment = $this->permissions->activeEmployment($restaurant, $administrator);
        if ($employment === null || $restaurant->owner_id === $administrator->id || ! $this->permissions->isPersonnelAdministrator($restaurant, $administrator)) {
            throw new IneligibleDelegationTarget('This employee is no longer eligible for a delegation list. No changes were saved.');
        }

        return $employment;
    }

    private function requireNewGrantsAllowed(Team $restaurant): void
    {
        if ($restaurant->withdrawn_at !== null) {
            throw new DomainException('A withdrawn restaurant cannot create new access grants.');
        }
    }

    private function validateDefinition(Team $restaurant, RoleDefinition $definition): void
    {
        if ($definition->restaurantId !== $restaurant->id) {
            throw new DomainException('The reviewed role belongs to a different restaurant.');
        }
        $this->validateBranches($restaurant, $definition->grants);
        $grant = $definition->grants[AccessPermission::ViewTickets->value] ?? null;
        if ($grant) {
            $remaining = $grant['stations'] ?? [];
            foreach ($restaurant->branches()->whereKey($grant['branch_ids'])->with('workAreas')->get() as $branch) {
                $matches = array_intersect_assoc($remaining, $branch->ticketStations());
                if (! $matches) {
                    throw new DomainException('Select a current station in each named branch.');
                }
                $remaining = array_diff_key($remaining, $matches);
            }
            if ($remaining) {
                throw new DomainException('The selected stations changed. Reload the roles and review again.');
            }
        }
    }

    /** @param array<string, array{scope: string, branch_ids: list<int>}> $grants */
    private function validateBranches(Team $restaurant, array $grants): void
    {
        if (! $this->permissions->branchesAreSelectable($restaurant, $grants)) {
            throw new DomainException('Every named branch must be selectable in this restaurant.');
        }
    }
}
