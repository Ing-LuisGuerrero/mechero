<?php

namespace App\Http\Controllers;

use App\Enums\AccessPermission;
use App\Models\Team;
use App\Services\EffectivePermissions;
use App\Services\EmployeeAccessDirectory;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeAccessController extends Controller
{
    public function __construct(private EmployeeAccessDirectory $directory) {}

    public function employees(Request $request, Team $current_team, EffectivePermissions $permissions): Response
    {
        $actor = $request->user();
        $employees = $this->directory->employees($current_team, $actor);
        $administrators = [];
        $targets = [];
        $owner = $actor->id === $current_team->owner_id;
        $canManage = $permissions->has($current_team, $actor, AccessPermission::ViewRoles)
            && ($permissions->has($current_team, $actor, AccessPermission::AssignRoles) || $permissions->has($current_team, $actor, AccessPermission::RemoveRoles));
        $ownerId = $current_team->memberships()->where('user_id', $current_team->owner_id)->value('id');
        foreach ($employees as $employee) {
            if ($employee['role_state'] !== 'current') {
                continue;
            }
            $id = $employee['membership_id'];
            $admin = array_any($employee['roles'], fn ($role) => $permissions->grantsPersonnelAdministration($role['grants']));
            if ($owner && $id !== $ownerId && $admin) {
                $administrators[] = $id;
            }
            if ($canManage && ($owner || ($id !== $ownerId && ! $admin))) {
                $targets[] = $id;
            }
        }

        return Inertia::render('employees', [
            'closedBranchIds' => $current_team->closedBranchIds(),
            'ownerMembership' => $ownerId,
            'canManageEmployment' => $owner,
            'canInvite' => $current_team->withdrawn_at === null && $permissions->has($current_team, $actor, AccessPermission::InviteEmployees),
            'employees' => $employees, 'delegationTargets' => $administrators, 'assignmentTargets' => $targets,
        ]);
    }

    public function roles(Request $request, Team $current_team): Response
    {
        $actor = $request->user();
        $closed = $current_team->closedBranchIds();
        $choices = null;
        if ($current_team->owner_id === $actor->id && $current_team->withdrawn_at === null) {
            $choices = [];
            $labels = $current_team->branchLabels();
            foreach ($current_team->branches()->whereNull('closed_at')->with('workAreas')->get() as $branch) {
                $choices[] = ['id' => $branch->id, 'name' => $labels[$branch->id], 'stations' => $branch->ticketStations()];
            }
        }

        return Inertia::render('roles', [
            ...$this->directory->catalog($current_team, $actor),
            'closedBranchIds' => $closed,
            'creationBranches' => $choices,
        ]);
    }
}
