<?php

namespace App\Http\Controllers;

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
        $actor = $request->user('dashboard');
        $employees = $this->directory->employees($current_team, $actor);
        $administrators = [];
        if ($actor->id === $current_team->owner_id) {
            $ownerMembership = $permissions->activeEmployment($current_team, $actor);
            foreach ($employees as $employee) {
                if ($employee['membership_id'] !== $ownerMembership?->id && $employee['role_state'] === 'current'
                    && array_any($employee['roles'], fn ($role) => $permissions->grantsPersonnelAdministration($role['grants']))) {
                    $administrators[] = $employee['membership_id'];
                }
            }
        }

        return Inertia::render('employees', [
            'employees' => $employees, 'delegationTargets' => $administrators,
        ]);
    }

    public function roles(Request $request, Team $current_team): Response
    {
        $actor = $request->user('dashboard');

        return Inertia::render('roles', [
            ...$this->directory->catalog($current_team, $actor),
            'creationBranches' => $current_team->owner_id === $actor->id && $current_team->withdrawn_at === null
                ? $current_team->branches()->whereNull('permanently_closed_at')->orderBy('id')->get(['id', 'name'])
                : null,
        ]);
    }
}
