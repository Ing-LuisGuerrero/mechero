<?php

namespace App\Http\Controllers;

use App\Enums\EmploymentStatus;
use App\Models\Branch;
use App\Models\Membership;
use App\Models\RoleSnapshot;
use App\Models\Team;
use App\Services\EffectivePermissions;
use App\Services\EmployeeAccessDirectory;
use App\Services\RoleAdministration;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class RoleAssignmentController extends Controller
{
    public function __construct(private RoleAdministration $roles, private EffectivePermissions $permissions) {}

    public function edit(Request $request, Team $current_team, int $membership): Response|RedirectResponse
    {
        $employment = $current_team->memberships()->findOrFail($membership);
        if ($employment->status !== EmploymentStatus::Active) {
            return to_route('employees', $current_team);
        }
        $actor = $request->user();
        $employee = $employment->user;
        $choices = $this->roles->assignmentChoices($current_team, $actor, $employee);
        $assigned = $this->permissions->roles($current_team, $employee)->keyBy('id');
        $locations = $current_team->branches()->orderBy('id')->get();
        $branches = Branch::labels($locations);
        $roles = RoleSnapshot::query()->where('restaurant_id', $current_team->id)
            ->whereIn('id', [...$assigned->modelKeys(), ...$choices['assignable']])->orderBy('id')->get();

        return Inertia::render('assignments', [
            'closedBranchIds' => $locations->whereNotNull('closed_at')->values()->modelKeys(),
            'employee' => ['name' => $employee->name, 'membership_id' => $membership],
            'revision' => $this->revision($employment, $assigned->modelKeys()),
            'roles' => $roles->map(function (RoleSnapshot $role) use ($assigned, $choices, $branches, $locations, $current_team, $actor, $employee) {
                $removable = in_array($role->id, $choices['removable'], true);
                $missing = [];
                if ($removable || ! $assigned->has($role->id)) {
                    $proposed = $removable ? $assigned->except([$role->id]) : $assigned->merge([$role]);
                    $missing = $this->permissions->floorWithoutEntry($current_team, $employee, $proposed, $locations);
                }

                return [
                    'id' => $role->id, 'name' => $role->name, 'template' => $role->template->value,
                    'grants' => EmployeeAccessDirectory::grantView($role->grants, $branches),
                    'assigned' => $assigned->has($role->id), 'removable' => $removable,
                    'floorWithoutEntry' => array_map(fn (int $id) => $branches[$id], $missing),
                    'retainsAccess' => $removable && $this->roles->removalRetainsAccess($current_team, $actor, $employee, $role),
                ];
            }),
        ]);
    }

    public function change(Request $request, Team $current_team, int $membership, int $role): RedirectResponse
    {
        $employment = $current_team->memberships()->findOrFail($membership);
        $snapshot = RoleSnapshot::query()->where('restaurant_id', $current_team->id)->findOrFail($role);
        if ($employment->status !== EmploymentStatus::Active) {
            return to_route('employees', $current_team)->withErrors(['assignment' => 'This employee is no longer active. No changes were saved.']);
        }
        $redirect = to_route('assignments.edit', [$current_team, $membership]);
        $assigned = $this->permissions->roles($current_team, $employment->user)->modelKeys();
        if ($request->input('revision') !== $this->revision($employment, $assigned)) {
            return $redirect->withErrors(['assignment' => 'Assignments changed. Review the current roles and try again.']);
        }
        $assign = $request->routeIs('assignments.assign');
        try {
            if ($assign) {
                $this->roles->assign($current_team, $request->user(), $employment->user, $snapshot);
            } else {
                $this->roles->remove($current_team, $request->user(), $employment->user, $snapshot);
            }
        } catch (DomainException $error) {
            return $redirect->withErrors(['assignment' => $error->getMessage()]);
        }
        Inertia::flash($assign ? 'roleAssigned' : 'roleRemoved', $membership);

        return $redirect;
    }

    /** @param array<int, int|string> $ids */
    private function revision(Membership $employment, array $ids): string
    {
        sort($ids);

        return hash('sha256', json_encode([$employment->id, $employment->dashboard_entry_version, $employment->assignment_version, $ids], JSON_THROW_ON_ERROR));
    }
}
