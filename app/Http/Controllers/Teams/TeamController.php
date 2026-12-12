<?php

namespace App\Http\Controllers\Teams;

use App\Actions\Teams\CreateTeam;
use App\Enums\AccessPermission;
use App\Enums\EmploymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\SaveTeamRequest;
use App\Models\Team;
use App\Services\DatabaseClock;
use App\Services\EffectivePermissions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    /**
     * Display a listing of the user's teams.
     */
    public function index(Request $request, DatabaseClock $clock, EffectivePermissions $permissions): Response
    {
        $user = $request->user();
        $email = strtolower($user->email);

        return Inertia::render('teams/index', [
            'departures' => Team::query()->join('team_members', 'team_members.team_id', '=', 'teams.id')
                ->where('teams.is_personal', false)->where('teams.owner_id', '!=', $user->id)
                ->where('team_members.user_id', $user->id)
                ->whereIn('team_members.status', [EmploymentStatus::Active, EmploymentStatus::Inactive])
                ->orderBy('teams.name')->toBase()->get(['teams.slug', 'teams.name', 'team_members.status']),
            'reactivations' => Team::query()->join('employee_reactivations as requests', 'requests.restaurant_id', '=', 'teams.id')
                ->where('teams.is_personal', false)->whereNull('teams.withdrawn_at')->where('requests.employee_id', $user->id)
                ->where('requests.status', 'pending')->where('requests.expires_at', '>', $clock->now()->format('Y-m-d H:i:s.u'))
                ->orderBy('requests.expires_at')->get(['requests.id', 'teams.name']),
            'employmentOffers' => Team::query()
                ->join('employee_invitations as offers', 'offers.restaurant_id', '=', 'teams.id')
                ->where('teams.is_personal', false)->whereNull('teams.withdrawn_at')
                ->where('offers.email', $email)->where('offers.status', 'pending')
                ->where('offers.expires_at', '>', $clock->now()->format('Y-m-d H:i:s.u'))
                ->orderBy('offers.expires_at')->get(['offers.id', 'teams.name']),
            'teams' => $user->teams()->get()->map(fn (Team $team) => [
                ...get_object_vars($user->toUserTeam($team)),
                'canRename' => Gate::allows('update', $team),
                'dashboard' => $permissions->has($team, $user, AccessPermission::AccessDashboard),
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
     * Show the team edit page.
     */
    public function edit(Team $team): Response
    {
        Gate::authorize('view', $team);

        return Inertia::render('teams/edit', [
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
                'slug' => $team->slug,
                'isPersonal' => $team->is_personal,
            ],
            'canUpdateTeam' => Gate::allows('update', $team),
        ]);
    }

    /**
     * Update the specified team.
     */
    public function update(SaveTeamRequest $request, Team $team): RedirectResponse
    {
        $team = DB::transaction(function () use ($request, $team) {
            $team = Team::whereKey($team->id)->lockForUpdate()->firstOrFail();
            Gate::authorize('update', $team);

            $team->update(['name' => $request->validated('name')]);

            return $team;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team updated.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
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
