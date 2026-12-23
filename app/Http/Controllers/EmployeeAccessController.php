<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Services\EmployeeAccessDirectory;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeAccessController extends Controller
{
    public function __construct(private EmployeeAccessDirectory $directory) {}

    public function employees(Request $request, Team $current_team): Response
    {
        return Inertia::render('employees', $this->directory->employeeManagement($current_team, $request->user()));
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
