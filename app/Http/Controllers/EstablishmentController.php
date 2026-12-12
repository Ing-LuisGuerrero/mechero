<?php

namespace App\Http\Controllers;

use App\Enums\ManagementAction;
use App\Models\Branch;
use App\Models\Team;
use App\Rules\PermanentSlug;
use App\Services\DashboardManagement;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Currencies;

class EstablishmentController extends Controller
{
    public function index(Request $request, Team $current_team): Response
    {
        $configuration = $this->configuration($current_team, $request->attributes->get('dashboardManagement'));

        unset($configuration['version']);

        return Inertia::render('establishment', $configuration + [
            'countries' => Countries::getNames('en'),
            'currencies' => $this->currencies(),
            'currencyLocked' => $current_team->hasCatalogPrices(),
            'timeZones' => DateTimeZone::listIdentifiers(),
            'countryZones' => $current_team->country ? DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $current_team->country) : [],
            'weekdays' => Branch::WEEKDAYS,
        ]);
    }

    /** @return array<string, string> */
    private function currencies(): array
    {
        return array_filter(Currencies::getNames('en'), Currencies::isValidInAnyCountry(...), ARRAY_FILTER_USE_KEY);
    }

    public function region(Request $request, Team $current_team): RedirectResponse
    {
        $this->checkReview($request, $current_team, ManagementAction::EditRestaurantConfiguration);
        $data = $request->validate([
            'country' => ['present', 'nullable', 'string', Rule::in(array_keys(Countries::getNames('en')))],
            'currency' => ['present', 'nullable', 'string', Rule::in(array_keys($this->currencies()))],
            'language' => ['required_with:country', 'nullable', 'string', 'in:en,es'],
            'date_format' => ['required_with:country', 'nullable', 'string', 'in:DD/MM/YYYY,MM/DD/YYYY,YYYY-MM-DD'],
            'clock' => ['required_with:country', 'nullable', 'string', 'in:12,24'],
        ]);
        if ($data['currency'] !== $current_team->currency && $current_team->hasCatalogPrices()) {
            return back()->withErrors(['currency' => 'The currency cannot change while there are saved or published prices.']);
        }
        $current_team->forceFill($data)->save();

        return $this->saved($current_team, 'Regional settings saved for all branches.');
    }

    public function business(Request $request, Team $current_team): RedirectResponse
    {
        $this->checkReview($request, $current_team, ManagementAction::EditRestaurantConfiguration);
        $details = $request->validate([
            ...$this->contactRules(),
            'website' => ['nullable', 'url:http,https', 'max:2048'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'tax_id' => ['nullable', 'string', 'max:255'],
            'fiscal_address' => ['nullable', 'string', 'max:1000'],
        ]);
        $current_team->business_details = array_replace($current_team->business_details ?? [], $details);
        $current_team->save();

        return $this->saved($current_team, 'Restaurant details saved.');
    }

    /** @return array<string, list<string>> */
    private function contactRules(): array
    {
        return [
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50', 'regex:/\d/'],
        ];
    }

    public function location(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        $this->checkReview($request, $current_team, ManagementAction::EditBranchConfiguration, $branch);
        $data = $request->validate([
            ...$this->contactRules(),
            'city' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
            'unit' => ['nullable', 'string', 'max:255'],
            'neighborhood' => ['nullable', 'string', 'max:255'],
            'region' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:32'],
            'latitude' => ['present_with:longitude', 'required_with:longitude', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['present_with:latitude', 'required_with:latitude', 'nullable', 'numeric', 'between:-180,180'],
            'time_zone' => ['present', 'nullable', 'string', Rule::in(DateTimeZone::listIdentifiers())],
        ]);
        $branch->time_zone = $data['time_zone'];
        unset($data['time_zone']);
        $branch->location = array_replace($branch->location ?? [], $data);
        $branch->save();

        return $this->saved($current_team, 'Branch details saved.');
    }

    public function hours(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        $this->checkReview($request, $current_team, ManagementAction::EditBranchConfiguration, $branch);
        $weekdays = implode(',', Branch::WEEKDAYS);
        $data = $request->validate([
            'hours' => ['required', "array:$weekdays", "required_array_keys:$weekdays"],
            'hours.*' => ['array:mode,periods'],
            'hours.*.mode' => ['present', 'nullable', 'string', 'in:closed,all_day,periods'],
            'hours.*.periods' => ['present', 'list', 'required_if:hours.*.mode,periods', 'prohibited_unless:hours.*.mode,periods'],
            'hours.*.periods.*' => ['array:start,end'],
            'hours.*.periods.*.start' => ['required', 'date_format:H:i'],
            'hours.*.periods.*.end' => ['required', 'date_format:H:i', 'different:hours.*.periods.*.start'],
        ], [
            'hours.*.periods.*.end.different' => 'Choose different times or select Open 24 hours.',
        ]);
        $branch->weekly_hours = $data['hours'];
        $branch->save();

        return $this->saved($current_team, 'Weekly hours saved. Branch status is unchanged.');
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

    /** @return array{branches: list<array<string, mixed>>, region: array<string, mixed>, business: array<string, string|null>|null, revision: string, version: int} */
    private function configuration(Team $restaurant, DashboardManagement $management): array
    {
        $headquarters = DB::table('restaurant_headquarters')->where('restaurant_id', $restaurant->id)->sole();
        $branches = array_values($management->branchesFor(ManagementAction::ViewBranchConfigurationAndReadiness)
            ->orderBy('name')->orderBy('slug')->get()->map(fn (Branch $branch) => [
                'name' => $branch->name, 'slug' => $branch->slug, 'state' => $branch->state()->value,
                'inherited' => (bool) $branch->uses_restaurant_name, 'headquarters' => $branch->id === $headquarters->branch_id,
                'location' => $branch->location, 'timeZone' => $branch->time_zone, 'hours' => $branch->weekly_hours,
                'missing' => $branch->missingProfileFields($restaurant),
            ])->all());
        $version = $headquarters->version;
        $region = $restaurant->only(['country', 'currency', 'language', 'date_format', 'clock']);
        $business = $restaurant->business_details;
        $revision = hash('sha256', json_encode([$restaurant->id, $restaurant->name, $region, $business, $version, $branches], JSON_THROW_ON_ERROR));

        return compact('branches', 'region', 'business', 'revision', 'version');
    }

    private function saved(Team $restaurant, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('establishment.index', $restaurant);
    }
}
