<?php

namespace App\Services;

use App\Enums\AccessPermission;
use App\Enums\EmploymentStatus;
use App\Enums\RoleTemplate;
use App\Models\Branch;
use App\Models\RoleSnapshot;
use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Internal read use cases. Callers must also enforce Dashboard session/assurance requirements.
 *
 * @phpstan-type GrantView array{scope: string, branches: list<array{id: int, name: string}>, stations?: array<string,string>, level?: string}
 * @phpstan-type RoleView array{id: int, name: string, template: string, grants: array<string, GrantView>}
 * @phpstan-type TemplateView array{template: string, permissions: list<array{permission: string, branch_scoped: bool}>}
 * @phpstan-type EmployeeView array{membership_id: int, name: string, status: string, role_state: string, roles: list<RoleView>, serviceSources?: list<array{id: int, name: string, sources: array<string, list<int|string>>}>}
 */
class EmployeeAccessDirectory
{
    public function __construct(private EffectivePermissions $permissions, private DatabaseClock $clock) {}

    /**
     * Inactive/terminated assignments are reference only, never effective grants.
     *
     * @return list<EmployeeView>
     */
    public function employees(Team $restaurant, User $actor): array
    {
        return DB::transaction(function () use ($restaurant, $actor) {
            $restaurant = $this->requireView($restaurant, $actor, AccessPermission::ViewEmployees);

            return $this->employeeRows($restaurant, $actor);
        });
    }

    /**
     * @return array{
     *     employees: list<EmployeeView>, closedBranchIds: list<int>, ownerMembership: int|null,
     *     canManageEmployment: bool, canInvite: bool, delegationTargets: list<int>, assignmentTargets: list<int>, reactivationTargets: list<int>
     * }
     */
    public function employeeManagement(Team $restaurant, User $actor): array
    {
        return DB::transaction(function () use ($restaurant, $actor) {
            $restaurant = $this->requireView($restaurant, $actor, AccessPermission::ViewEmployees);
            $employees = $this->employeeRows($restaurant, $actor);
            $owner = $actor->id === $restaurant->owner_id;
            $ownerId = $restaurant->memberships()->where('user_id', $restaurant->owner_id)->value('id');
            $canReactivate = $restaurant->withdrawn_at === null && $actor->can('manageEmployeeReactivations', $restaurant);
            $canManageDelegation = $actor->can('manageRoleDelegation', $restaurant);
            $canManageRoles = $actor->can('viewRoleAssignments', $restaurant)
                && ($this->permissions->has($restaurant, $actor, AccessPermission::AssignRoles)
                    || $this->permissions->has($restaurant, $actor, AccessPermission::RemoveRoles));
            $administrators = [];
            $targets = [];
            $reactivationTargets = [];
            foreach ($employees as $employee) {
                $id = $employee['membership_id'];
                if ($canReactivate && $id !== $ownerId && $employee['status'] === EmploymentStatus::Inactive->value) {
                    $reactivationTargets[] = $id;
                }
                if ($employee['role_state'] !== 'current') {
                    continue;
                }
                $admin = array_any($employee['roles'], fn ($role) => $this->permissions->grantsPersonnelAdministration($role['grants']));
                if ($canManageDelegation && $id !== $ownerId && $admin) {
                    $administrators[] = $id;
                }
                if ($canManageRoles && ($owner || ($id !== $ownerId && ! $admin))) {
                    $targets[] = $id;
                }
            }

            return [
                'closedBranchIds' => $restaurant->closedBranchIds(), 'ownerMembership' => $ownerId,
                'canManageEmployment' => $actor->can('manageEmployment', $restaurant),
                'canInvite' => $restaurant->withdrawn_at === null && $actor->can('inviteEmployees', $restaurant),
                'employees' => $employees, 'delegationTargets' => $administrators, 'assignmentTargets' => $targets,
                'reactivationTargets' => $reactivationTargets,
            ];
        });
    }

    /** @return list<EmployeeView> */
    private function employeeRows(Team $restaurant, User $actor): array
    {
        $locations = $restaurant->branches()->orderBy('id')->get();
        $branches = Branch::labels($locations);
        $roles = RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->get()->keyBy('id')->all();
        $assignments = DB::table('role_assignments')->where('restaurant_id', $restaurant->id)
            ->orderBy('role_snapshot_id')->get()->groupBy('membership_id');

        // A returning employee reuses the membership. An earlier period must not hide a later one.
        $expired = DB::table('employment_changes')->select('membership_id')->where('restaurant_id', $restaurant->id)
            ->whereIn('event', ['terminated', 'departed'])->groupBy('membership_id')
            ->havingRaw('MAX(retention_ends_at) <= ?', [$this->clock->now()->format('Y-m-d H:i:s.u')]);

        return array_values($restaurant->memberships()
            ->where('history_erased', false)
            ->where(fn ($query) => $query->where('status', '!=', EmploymentStatus::Terminated)->orWhereNotIn('id', $expired))
            ->with('user:id,name')->orderBy('id')->get()
            ->map(function ($employment) use ($restaurant, $actor, $locations, $branches, $roles, $assignments) {
                $assignedRoles = [];
                foreach ($assignments->get($employment->id, []) as $assignment) {
                    $assignedRoles[] = $roles[$assignment->role_snapshot_id];
                }

                return [
                    'membership_id' => $employment->id,
                    'name' => $employment->user_id === null ? 'Deleted account' : $employment->user->name,
                    'status' => $employment->status->value,
                    'role_state' => $employment->status === EmploymentStatus::Active ? 'current' : 'historical',
                    'roles' => array_map(fn (RoleSnapshot $role) => $this->roleView($role, $branches, $restaurant), $assignedRoles),
                    ...($actor->id === $restaurant->owner_id && $employment->status === EmploymentStatus::Active
                        ? ['serviceSources' => $this->permissions->serviceSources($restaurant, $employment, $assignedRoles, $locations)] : []),
                ];
            })->all());
    }

    /** @return array{templates: list<TemplateView>, roles: list<RoleView>} */
    public function catalog(Team $restaurant, User $actor): array
    {
        return DB::transaction(function () use ($restaurant, $actor) {
            $restaurant = $this->requireView($restaurant, $actor, AccessPermission::ViewRoles);

            return $this->catalogRows($restaurant, $restaurant->branchLabels());
        });
    }

    /**
     * @return array{
     *     templates: list<TemplateView>, roles: list<RoleView>, closedBranchIds: list<int>,
     *     creationBranches: list<array{id: int, name: string, stations: array<string, string>}>|null
     * }
     */
    public function roleManagement(Team $restaurant, User $actor): array
    {
        return DB::transaction(function () use ($restaurant, $actor) {
            $restaurant = $this->requireView($restaurant, $actor, AccessPermission::ViewRoles);
            $branches = $restaurant->branches()->orderBy('id')->get(['id', 'name', 'slug', 'uses_restaurant_name', 'closed_at']);
            $labels = Branch::labels($branches);
            $choices = null;
            if ($restaurant->withdrawn_at === null && $actor->can('createRole', $restaurant)) {
                $choices = [];
                foreach ($branches->whereNull('closed_at')->load('workAreas') as $branch) {
                    $choices[] = ['id' => $branch->id, 'name' => $labels[$branch->id], 'stations' => $branch->ticketStations()];
                }
            }

            return [
                ...$this->catalogRows($restaurant, $labels),
                'closedBranchIds' => array_values($branches->whereNotNull('closed_at')->map(fn (Branch $branch) => $branch->id)->all()),
                'creationBranches' => $choices,
            ];
        });
    }

    /**
     * @param  array<int, string>  $branches
     * @return array{templates: list<TemplateView>, roles: list<RoleView>}
     */
    private function catalogRows(Team $restaurant, array $branches): array
    {
        return [
            'templates' => array_map(fn (RoleTemplate $template) => [
                'template' => $template->value,
                'permissions' => array_map(fn (AccessPermission $permission) => [
                    'permission' => $permission->value, 'branch_scoped' => $permission->isBranchScoped(),
                ], $template->permissions()),
            ], [RoleTemplate::ServiceAccess, RoleTemplate::TerminalAdministrator, RoleTemplate::EmployeeAdministrator]),
            'roles' => array_values(RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->orderBy('id')->get()
                ->map(fn (RoleSnapshot $role) => $this->roleView($role, $branches, $restaurant))->all()),
        ];
    }

    private function requireView(Team $restaurant, User $actor, AccessPermission $permission): Team
    {
        // Match the mutation kernel's restaurant-first lock order. Parallel
        // readers may share this lock; assignments/delegation cannot change
        // between authorization and materializing the complete read result.
        $restaurant = Team::query()->where('is_personal', false)->sharedLock()->find($restaurant->id);
        if ($restaurant === null) {
            throw new AuthorizationException('This directory is not available to this account.');
        }
        if (! $this->permissions->has($restaurant, $actor, AccessPermission::AccessDashboard)
            || ! $this->permissions->has($restaurant, $actor, $permission)) {
            throw new AuthorizationException('This directory is not available to this account.');
        }

        return $restaurant;
    }

    /**
     * @param  array<int, string>  $branches
     * @return RoleView
     */
    public function roleView(RoleSnapshot $role, array $branches, Team $restaurant): array
    {
        return ['id' => $role->id, 'name' => $role->name, 'template' => $role->template->value, 'grants' => self::grantView($role->grants, $branches, $restaurant)];
    }

    /**
     * @param  array<string, array{scope: string, branch_ids: list<int>, stations?: array<string,string>, level?: string}>  $definition
     * @param  array<int, string>  $branches
     * @return array<string, GrantView>
     */
    public static function grantView(array $definition, array $branches, Team $restaurant): array
    {
        $grants = [];
        foreach ($definition as $permission => $grant) {
            if (isset($grant['stations'])) {
                $grant['stations'] = $restaurant->ticketStationLabels($grant['stations']);
            }
            $grants[$permission] = [
                'scope' => $grant['scope'],
                'branches' => array_map(fn (int $id) => ['id' => $id, 'name' => $branches[$id]], $grant['branch_ids']),
                ...(isset($grant['level']) ? ['level' => $grant['level']] : []),
                ...(isset($grant['stations']) ? ['stations' => $grant['stations']] : []),
            ];
        }

        return $grants;
    }
}
