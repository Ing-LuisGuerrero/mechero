<?php

namespace App\Http\Controllers;

use App\Enums\ManagementAction;
use App\Models\Branch;
use App\Models\Team;
use App\Rules\PermanentSlug;
use App\Services\DashboardManagement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class EstablishmentController extends Controller
{
    public function index(Request $request, Team $current_team): Response
    {
        $configuration = $this->configuration($current_team, $request->attributes->get('dashboardManagement'));

        return Inertia::render('establishment', ['branches' => $configuration['branches'], 'revision' => $configuration['revision']]);
    }

    public function store(Request $request, Team $current_team): RedirectResponse
    {
        $this->checkReview($request, $current_team, ManagementAction::CreateBranches);
        $data = $request->validate([
            'branch_slug' => [...PermanentSlug::rules(), Rule::unique('branches', 'slug')->where('restaurant_id', $current_team->id)],
            'name' => ['nullable', 'string', 'max:255'],
        ]);
        $current_team->createPendingBranch($data['branch_slug'], $data['name'] ?? null);

        return $this->saved($current_team, 'Branch created. Setup is pending.');
    }

    public function headquarters(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        $request->attributes->get('dashboardManagement')->require(ManagementAction::ViewBranchConfigurationAndReadiness, $branch);
        $version = $this->checkReview($request, $current_team, ManagementAction::ChangeHeadquarters);
        if (! $current_team->changeHeadquarters($branch, $version)) {
            return to_route('establishment.index', $current_team)->withErrors(['revision' => 'Review the current headquarters before choosing a different branch.']);
        }

        return $this->saved($current_team, 'Headquarters changed. Branch operations are unchanged.');
    }

    public function rename(Request $request, Team $current_team): RedirectResponse
    {
        $this->checkReview($request, $current_team, ManagementAction::EditRestaurantConfiguration);
        $current_team->update($request->validate(['name' => ['required', 'string', 'max:255']]));

        return $this->saved($current_team, 'Restaurant name saved. Branches using this name now match it.');
    }

    public function renameBranch(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        $this->checkReview($request, $current_team, ManagementAction::EditBranchConfiguration, $branch);
        $name = $request->validate(['name' => ['present', 'nullable', 'string', 'max:255']])['name'];
        $current_team->renameBranch($branch, $name);

        return $this->saved($current_team, $name === null ? 'Branch now uses the restaurant name.' : 'Branch name saved.');
    }

    private function checkReview(Request $request, Team $restaurant, ManagementAction $action, ?Branch $branch = null): int
    {
        $management = $request->attributes->get('dashboardManagement');
        $management->require($action, $branch);
        $current = $this->configuration($restaurant, $management);
        $request->validate(['revision' => ['required', 'string', Rule::in([$current['revision']])]], [
            'revision.in' => 'The establishment changed. Review the latest details before trying again.',
        ]);

        return $current['version'];
    }

    /** @return array{branches: list<array<string, mixed>>, revision: string, version: int} */
    private function configuration(Team $restaurant, DashboardManagement $management): array
    {
        $headquarters = DB::table('restaurant_headquarters')->where('restaurant_id', $restaurant->id)->sole();
        $branches = array_values($management->branchesFor(ManagementAction::ViewBranchConfigurationAndReadiness)
            ->orderBy('name')->orderBy('slug')->get()->map(fn (Branch $branch) => [
                'name' => $branch->name, 'slug' => $branch->slug, 'state' => $branch->state()->value,
                'inherited' => (bool) $branch->uses_restaurant_name, 'headquarters' => $branch->id === $headquarters->branch_id,
            ])->all());
        $version = $headquarters->version;
        $revision = hash('sha256', json_encode([$restaurant->id, $restaurant->name, $version, $branches], JSON_THROW_ON_ERROR));

        return compact('branches', 'revision', 'version');
    }

    private function saved(Team $restaurant, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('establishment.index', $restaurant);
    }
}
