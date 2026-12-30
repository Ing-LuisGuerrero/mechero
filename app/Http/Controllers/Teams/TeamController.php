<?php

namespace App\Http\Controllers\Teams;

use App\Actions\Teams\CreateTeam;
use App\Enums\EmploymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\SaveTeamRequest;
use App\Models\Team;
use App\Services\DashboardAccess;
use App\Services\EffectivePermissions;
use App\Services\EmployeeInvitations;
use App\Services\EmployeeReactivations;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    /**
     * Display a listing of the user's teams.
     */
    public function index(
        Request $request,
        EffectivePermissions $permissions,
        DashboardAccess $dashboard,
        EmployeeInvitations $invitations,
        EmployeeReactivations $reactivations,
    ): Response {
        $user = $request->user();

        return Inertia::render('teams/index', [
            'departures' => Team::query()->join('team_members', 'team_members.team_id', '=', 'teams.id')
                ->where('teams.is_personal', false)->where('teams.owner_id', '!=', $user->id)
                ->where('team_members.user_id', $user->id)
                ->whereIn('team_members.status', [EmploymentStatus::Active, EmploymentStatus::Inactive])
                ->orderBy('teams.name')->toBase()->get(['teams.slug', 'teams.name', 'team_members.status']),
            'reactivations' => $reactivations->pendingFor($user),
            'employmentOffers' => $invitations->pendingFor($user),
            'teams' => $user->teams()->get()->map(fn (Team $team) => [
                ...get_object_vars($user->toUserTeam($team)),
                'dashboard' => $dashboard->entry($team, $user)->value,
                'canManagePin' => $permissions->hasServiceAccessForPinPreparation($team, $user),
                'serviceBranches' => array_column($permissions->availableServiceBranches($team, $user), 'name'),
            ]),
        ]);
    }

    /**
     * Store a newly created team.
     */
    public function store(SaveTeamRequest $request, CreateTeam $createTeam): RedirectResponse
    {
        Gate::authorize('create', Team::class);

        try {
            $createTeam->handle($request->user(), $request->validated('name'), $request->validated('restaurant_slug'), $request->validated('branch_slug'));
        } catch (UniqueConstraintViolationException $error) {
            if (! Team::withTrashed()->where('slug', $request->validated('restaurant_slug'))->exists()) {
                throw $error;
            }
            throw ValidationException::withMessages(['restaurant_slug' => 'This restaurant slug is already taken.']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Restaurant created. Your first branch is pending setup.']);

        return to_route('teams.index');
    }

    /**
     * Switch the user's current team.
     */
    public function switch(Request $request, Team $team): RedirectResponse
    {
        abort_unless($request->user()->belongsToTeam($team), 403);

        $request->user()->switchTeam($team);

        return to_route('teams.index');
    }
}
