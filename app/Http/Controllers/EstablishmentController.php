<?php

namespace App\Http\Controllers;

use App\Concerns\PasswordValidationRules;
use App\Enums\ManagementAction;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\PhysicalZone;
use App\Models\ProductAreaAssignment;
use App\Models\Team;
use App\Models\WorkArea;
use App\Rules\PermanentSlug;
use App\Services\BranchAvailability;
use App\Services\DashboardManagement;
use App\Services\EstablishmentChanges;
use App\Services\RestaurantAvailability;
use DateTimeZone;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Currencies;

class EstablishmentController extends Controller
{
    use PasswordValidationRules;

    public function __construct(private readonly BranchAvailability $availability, private readonly EstablishmentChanges $changes) {}

    public function index(Request $request, Team $current_team, RestaurantAvailability $restaurants): Response
    {
        $management = $request->attributes->get('dashboardManagement');
        $management->require(ManagementAction::ViewSharedCatalog);
        $configuration = $this->configuration($current_team, $management, includeReadiness: true);

        unset($configuration['version']);

        return Inertia::render('establishment', $configuration + [
            'requiresMfa' => $request->user()->hasEnabledTwoFactorAuthentication(),
            'availability' => $restaurants->review($current_team, $management, $request->attributes->get('dashboard')['binding']),
            'closedBranches' => $management->branchesFor(ManagementAction::ViewClosedBranches)->orderBy('name')->orderBy('slug')->get()
                ->map(fn (Branch $branch) => $this->availability->reopeningReview($current_team, $branch)),
            'products' => $current_team->products()->orderBy('name')->orderBy('id')->get(['id', 'name']),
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
        $this->changes->saveRegion($current_team, $data);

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
        $this->changes->saveBranchProfile($current_team, $branch, [
            'time_zone' => $data['time_zone'],
            'location' => array_replace($branch->location ?? [], array_diff_key($data, ['time_zone' => true])),
        ]);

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
        $this->changes->saveBranchProfile($current_team, $branch, ['weekly_hours' => $data['hours']]);

        return $this->saved($current_team, 'Weekly hours saved. Branch status is unchanged.');
    }

    public function modes(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        $this->checkReview($request, $current_team, ManagementAction::EditBranchConfiguration, $branch);
        abort_unless($branch->isInInitialSetup(), 403);
        $request->validate(['table_service' => ['required', 'boolean'], 'takeaway' => ['required', 'boolean']]);
        $branch->selectServiceModes($request->boolean('table_service'), $request->boolean('takeaway'));

        return $this->saved($current_team, 'Service modes saved. The branch is still pending.');
    }

    public function tableDraft(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        $this->checkReview($request, $current_team, ManagementAction::ConfigureTables, $branch);
        abort_unless($branch->isInInitialSetup() || $branch->hasResourcePeriod(), 403);
        $data = $request->validate([
            'draft' => ['nullable', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:255'],
        ]);
        $table = $request->filled('draft') ? $branch->tables()->findOrFail($request->integer('draft')) : new DiningTable;
        abort_if(! $table->applied_at && $table->queued_active !== null, 404);
        $capacity = $request->has('capacity') ? $this->capacity($request) : ($table->draft_capacity['people'] ?? null);
        if (! $table->saveDraft($branch, $data['name'], $capacity)) {
            return back()->withErrors(['name' => 'Another table at this branch already uses or reserves that name.']);
        }

        return $this->resourceResult($current_team, $table->applied_at && $table->draft_name === null
            ? 'Name draft cleared. The current name and queue are unchanged.'
            : 'Table draft saved. The current configuration is unchanged.');
    }

    public function confirmTableName(Request $request, Team $current_team, Branch $branch, DiningTable $table): RedirectResponse
    {
        $this->checkTableReview($request, $branch, $table);
        $queue = $this->queueAtCutoff($request, $branch);
        abort_unless($table->applied_at && $table->draft_name !== null, 403);
        if (! $table->confirmName($branch, $queue)) {
            return back()->withErrors(['revision' => 'That table name is no longer available. Review the draft and choose another name.']);
        }

        return $this->resourceResult($current_team, $queue ? 'Name queued. The current table name is unchanged.' : 'Table renamed. Availability is unchanged.');
    }

    public function unqueueTableName(Request $request, Team $current_team, Branch $branch, DiningTable $table): RedirectResponse
    {
        $this->checkTableReview($request, $branch, $table);
        $request->validate(['confirmed' => ['accepted']]);
        abort_unless($branch->hasResourcePeriod() && $table->queued_name !== null, 403);
        $table->unqueueName($branch);

        return $this->resourceResult($current_team, 'Name removed from the queue. The draft is still available.');
    }

    private function capacity(Request $request): ?int
    {
        $data = $request->validate([
            'capacity' => ['present', 'nullable', 'regex:/^[1-9][0-9]?$/D'],
        ], ['capacity.regex' => 'Enter a whole number from 1 to 99, or leave it blank.']);

        return $data['capacity'] === null ? null : $request->integer('capacity');
    }

    public function tableCapacityDraft(Request $request, Team $current_team, Branch $branch, DiningTable $table): RedirectResponse
    {
        $this->checkTableReview($request, $branch, $table);
        abort_unless($table->applied_at !== null, 403);
        $table->saveCapacityDraft($branch, $this->capacity($request));

        return $this->resourceResult($current_team, $table->draft_capacity ? 'Capacity draft saved.' : 'Capacity draft cleared. The queue is unchanged.');
    }

    public function confirmTableCapacity(Request $request, Team $current_team, Branch $branch, DiningTable $table): RedirectResponse
    {
        $this->checkTableReview($request, $branch, $table);
        $queue = $this->queueAtCutoff($request, $branch);
        abort_unless($table->applied_at && $table->draft_capacity && ($queue || $branch->isInInitialSetup()), 403);
        $table->confirmCapacity($branch, $queue);

        return $this->resourceResult($current_team, $queue ? 'Capacity queued. The current capacity is unchanged.' : 'Table capacity updated.');
    }

    public function unqueueTableCapacity(Request $request, Team $current_team, Branch $branch, DiningTable $table): RedirectResponse
    {
        $this->checkTableReview($request, $branch, $table);
        $request->validate(['confirmed' => ['accepted']]);
        abort_unless($branch->hasResourcePeriod() && $table->applied_at && $table->queued_capacity, 403);
        $table->unqueueCapacity($branch);

        return $this->resourceResult($current_team, 'Capacity removed from the queue. The draft is still available.');
    }

    public function applyTable(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        $this->checkReview($request, $current_team, ManagementAction::ConfigureTables, $branch);
        abort_unless($branch->isInInitialSetup(), 403);
        $request->validate(['draft' => ['required', 'integer', 'min:1'], 'confirmed' => ['accepted']]);
        $table = $branch->applyInitialTable($request->integer('draft'));

        return $this->resourceResult($current_team, "Table $table->name applied. The branch is still pending.");
    }

    public function tableAvailability(Request $request, Team $current_team, Branch $branch, DiningTable $table): RedirectResponse
    {
        $this->checkTableReview($request, $branch, $table);
        abort_unless($branch->hasResourcePeriod() && $table->applied_at && $table->queued_active === null, 403);
        $request->validate(['active' => ['required', 'boolean']]);
        $branch->saveAvailabilityDraft($table, $request->boolean('active'));

        return $this->resourceResult($current_team, $table->draft_active === null ? 'Draft removed.' : 'Draft saved. Table availability is unchanged.');
    }

    public function tableQueue(Request $request, Team $current_team, Branch $branch, DiningTable $table): RedirectResponse
    {
        $this->checkTableReview($request, $branch, $table);
        abort_unless($branch->hasResourcePeriod(), 403);
        $request->validate(['confirmed' => ['accepted']]);
        $remove = $request->isMethod('delete');
        abort_unless($remove ? $table->queued_active !== null : $table->availabilityDraft() !== null, 403);
        $branch->changeTableQueue($table, $remove);

        return $this->resourceResult($current_team, $remove ? 'Removed from the queue and kept as a draft.' : 'Table queued. Availability is unchanged.');
    }

    private function checkTableReview(Request $request, Branch $branch, DiningTable $table): void
    {
        $request->attributes->get('dashboardManagement')->require(ManagementAction::ConfigureTables, $branch);
        abort_unless($branch->isInInitialSetup() || $branch->hasResourcePeriod(), 403);
        $request->validate(['revision' => ['required', 'string', Rule::in([$branch->tableRevision($table)])]], [
            'revision.in' => 'The table changed. Review the latest details before trying again.',
        ]);
    }

    private function checkZoneReview(Request $request, Team $restaurant, Branch $branch): void
    {
        $this->checkReview($request, $restaurant, ManagementAction::ConfigurePhysicalZones, $branch);
        abort_unless($branch->isInInitialSetup() || $branch->hasResourcePeriod(), 403);
    }

    public function zoneDraft(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        $this->checkZoneReview($request, $current_team, $branch);
        $delete = $request->boolean('delete');
        $data = $request->validate([
            'delete' => ['sometimes', 'boolean'],
            'zone' => [Rule::requiredIf($delete), 'nullable', 'integer', 'min:1'],
            'name' => $delete ? ['prohibited'] : ['required', 'string', 'max:255'],
        ]);
        $zone = $request->filled('zone') ? $branch->zones()->findOrFail($request->integer('zone')) : new PhysicalZone;
        if (! $zone->saveDraft($branch, $delete ? null : $data['name'])) {
            return $delete || ($zone->is_queued && $zone->queued_name === null)
                ? back()->withErrors(['revision' => 'Resolve pending changes and move all tables out of this zone before deleting it.'])
                : back()->withErrors(['name' => 'Another zone at this branch already uses or reserves that name.']);
        }

        return $this->resourceResult($current_team, $zone->has_draft ? 'Zone draft saved.' : 'Zone draft cleared. The queue is unchanged.');
    }

    public function discardZoneDraft(Request $request, Team $current_team, Branch $branch, PhysicalZone $zone): RedirectResponse
    {
        $this->checkZoneReview($request, $current_team, $branch);
        $request->validate(['confirmed' => ['accepted']]);
        abort_unless($zone->has_draft, 403);
        if (! $zone->discardDraft($branch)) {
            return back()->withErrors(['revision' => 'Remove table moves to this zone before discarding it.']);
        }

        return $this->resourceResult($current_team, 'Zone draft discarded.');
    }

    private function queueAtCutoff(Request $request, Branch $branch): bool
    {
        $data = $request->validate(['confirmed' => ['accepted'], 'timing' => ['required', 'in:now,cutoff']]);
        $queue = $data['timing'] === 'cutoff';
        abort_if($queue && ! $branch->hasResourcePeriod(), 403);

        return $queue;
    }

    public function confirmZone(Request $request, Team $current_team, Branch $branch, PhysicalZone $zone): RedirectResponse
    {
        $this->checkZoneReview($request, $current_team, $branch);
        $queue = $this->queueAtCutoff($request, $branch);
        abort_unless($zone->has_draft, 403);
        if (! $zone->confirmDraft($branch, $queue)) {
            return back()->withErrors(['revision' => 'Check the zone name and table assignments before confirming again.']);
        }
        if (! $zone->exists) {
            $deletedAt = now($branch->time_zone ?? 'UTC')->format('Y-m-d H:i:s e');

            return $this->resourceResult($current_team, "Zone deleted at $deletedAt.");
        }

        return $this->resourceResult($current_team, $queue ? 'Zone change queued.' : 'Zone applied.');
    }

    public function unqueueZone(Request $request, Team $current_team, Branch $branch, PhysicalZone $zone): RedirectResponse
    {
        $this->checkZoneReview($request, $current_team, $branch);
        $request->validate(['confirmed' => ['accepted']]);
        abort_unless($branch->hasResourcePeriod() && $zone->is_queued, 403);
        $zone->unqueue($branch);

        return $this->resourceResult($current_team, 'Zone change removed from the queue. The draft is still available.');
    }

    public function tableZoneDraft(Request $request, Team $current_team, Branch $branch, DiningTable $table): RedirectResponse
    {
        $this->checkZoneReview($request, $current_team, $branch);
        $data = $request->validate(['zone' => ['present', 'nullable', 'integer', 'min:1']]);
        if (! $table->saveZoneDraft($branch, $data['zone'] === null ? null : $request->integer('zone'))) {
            return back()->withErrors(['zone' => 'Choose a table and zone that are applied or queued at this branch.']);
        }

        return $this->resourceResult($current_team, $table->has_zone_draft ? 'Table move saved as a draft.' : 'Move draft cleared. The queue is unchanged.');
    }

    public function confirmTableZone(Request $request, Team $current_team, Branch $branch, DiningTable $table): RedirectResponse
    {
        $this->checkZoneReview($request, $current_team, $branch);
        $queue = $this->queueAtCutoff($request, $branch);
        abort_unless($table->has_zone_draft, 403);
        if (! $table->confirmZoneDraft($branch, $queue)) {
            return back()->withErrors(['revision' => 'The table and destination zone must both be available when the move takes effect.']);
        }

        return $this->resourceResult($current_team, $queue ? 'Table move queued.' : 'Table zone updated.');
    }

    public function unqueueTableZone(Request $request, Team $current_team, Branch $branch, DiningTable $table): RedirectResponse
    {
        $this->checkZoneReview($request, $current_team, $branch);
        $request->validate(['confirmed' => ['accepted']]);
        abort_unless($branch->hasResourcePeriod() && $table->zone_queued, 403);
        $table->unqueueZone($branch);

        return $this->resourceResult($current_team, 'Table move removed from the queue. The draft is still available.');
    }

    public function workAreaDraft(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        $this->checkReview($request, $current_team, ManagementAction::ConfigureWorkAreas, $branch);
        abort_unless($branch->isInInitialSetup() || $branch->hasResourcePeriod(), 403);
        $data = $request->validate([
            'work_area' => ['nullable', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:255'],
            'active' => ['required', 'boolean'],
        ]);
        $area = $request->filled('work_area') ? $branch->workAreas()->findOrFail($request->integer('work_area')) : new WorkArea;
        $area->saveDraft($branch, $data['name'], $request->boolean('active'));

        return $this->resourceResult($current_team, $area->draft ? 'Work area draft saved.' : 'Draft removed. Current and queued settings are unchanged.');
    }

    public function applyWorkArea(Request $request, Team $current_team, Branch $branch, WorkArea $workArea): RedirectResponse
    {
        $this->checkWorkAreaReview($request, $branch, $workArea);
        abort_unless($branch->isInInitialSetup() && $workArea->draft, 403);
        $workArea->applyInitial($branch);

        return $this->resourceResult($current_team, 'Work area applied. The branch is still pending.');
    }

    public function workAreaQueue(Request $request, Team $current_team, Branch $branch, WorkArea $workArea): RedirectResponse
    {
        $this->checkWorkAreaReview($request, $branch, $workArea);
        $remove = $request->isMethod('delete');
        abort_unless($branch->hasResourcePeriod() && ($remove ? $workArea->queued : $workArea->draft), 403);
        $workArea->changeQueue($branch, $remove);

        return $this->resourceResult($current_team, $remove ? 'Removed from the queue. The draft is still available.' : 'Work area queued. Current settings are unchanged.');
    }

    private function checkWorkAreaReview(Request $request, Branch $branch, WorkArea $area): void
    {
        $request->attributes->get('dashboardManagement')->require(ManagementAction::ConfigureWorkAreas, $branch);
        $request->validate([
            'revision' => ['required', 'string', Rule::in([$area->revision($branch)])],
            'confirmed' => ['accepted'],
        ], ['revision.in' => 'The work area changed. Review the latest details before trying again.']);
    }

    public function areaAssignmentDraft(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        $this->checkReview($request, $current_team, ManagementAction::AssignProductWorkAreas, $branch);
        abort_unless($branch->isInInitialSetup() || $branch->hasResourcePeriod(), 403);
        $data = $request->validate([
            'product' => ['required', 'integer', 'min:1'],
            'area' => ['present', 'nullable', 'integer', 'min:1'],
        ]);
        $product = $current_team->products()->findOrFail($request->integer('product'));
        $assignment = ProductAreaAssignment::saveDraft($branch, $product, $data['area'] === null ? null : $request->integer('area'));
        if (! $assignment) {
            return back()->withErrors(['area' => 'Choose an active work area in this branch or leave the product unassigned.']);
        }

        return $this->resourceResult($current_team, $assignment->has_draft ? 'Assignment draft saved.' : 'Draft removed. Current and queued assignments are unchanged.');
    }

    public function applyAreaAssignment(Request $request, Team $current_team, Branch $branch, ProductAreaAssignment $areaAssignment): RedirectResponse
    {
        $this->checkAssignmentReview($request, $branch, $areaAssignment);
        abort_unless($branch->isInInitialSetup(), 403);
        $areaAssignment->applyInitial($branch);

        return $this->resourceResult($current_team, 'Assignment applied. The branch is still pending.');
    }

    public function areaAssignmentQueue(Request $request, Team $current_team, Branch $branch, ProductAreaAssignment $areaAssignment): RedirectResponse
    {
        $this->checkAssignmentReview($request, $branch, $areaAssignment);
        abort_unless($branch->hasResourcePeriod(), 403);
        $remove = $request->isMethod('delete');
        $areaAssignment->changeQueue($branch, $remove);

        return $this->resourceResult($current_team, $remove ? 'Removed from the queue. The draft is still available.' : 'Assignment queued. The current assignment is unchanged.');
    }

    private function checkAssignmentReview(Request $request, Branch $branch, ProductAreaAssignment $assignment): void
    {
        $request->attributes->get('dashboardManagement')->require(ManagementAction::AssignProductWorkAreas, $branch);
        $request->validate([
            'revision' => ['required', 'string', Rule::in([$assignment->revision($branch)])],
            'confirmed' => ['accepted'],
        ], ['revision.in' => 'The assignment, product or work area changed. Review the latest details before trying again.']);
        abort_unless($request->isMethod('delete') ? $assignment->is_queued : $assignment->has_draft, 403);
        if (! $request->isMethod('delete') && ! $branch->canAssignTo($assignment->draft_area_id)) {
            throw ValidationException::withMessages(['revision' => 'The target work area must be active. Review the assignment draft.']);
        }
    }

    public function resourceCutoff(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        $data = $request->validate(['revision' => ['required', 'string', 'size:64'], 'confirmed' => ['accepted']]);
        if (! $this->changes->applyResourceCutoff($current_team, $branch, $request->attributes->get('dashboardManagement'), $data['revision'])) {
            return to_route('establishment.index', $current_team)->withErrors(['revision' => 'The queue changed or cannot be applied. Review all queued changes again. Nothing was applied.']);
        }

        return $this->resourceResult($current_team, 'All queued changes applied. A new resource period has started.');
    }

    private function resourceResult(Team $restaurant, string $message): RedirectResponse
    {
        Inertia::flash('resourceResult', $message);

        return to_route('establishment.index', $restaurant);
    }

    public function activate(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'string', 'size:64'], 'confirmed' => ['accepted'], 'access_reviewed' => ['sometimes', 'boolean'],
        ]);
        if (! $this->availability->activate($current_team, $branch, $request->attributes->get('dashboardManagement'), $data['revision'], $request->boolean('access_reviewed'))) {
            return to_route('establishment.index', $current_team)->withErrors(['revision' => 'Branch readiness changed. Review the latest requirements and Service access before confirming again.']);
        }

        return $this->saved($current_team, "Branch /$branch->slug is active. Its menu is public and authorized staff can enter Service.");
    }

    public function suspend(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        $data = $request->validate(['revision' => ['required', 'string', 'size:64'], 'confirmed' => ['accepted']]);
        if (! $this->availability->suspend($current_team, $branch, $request->attributes->get('dashboardManagement'), $data['revision'])) {
            return to_route('establishment.index', $current_team)->withErrors(['revision' => 'The branch changed. Review its current status before suspending it.']);
        }

        return $this->saved($current_team, "Branch /$branch->slug is suspended. Its menu and Service are temporarily unavailable.");
    }

    public function availability(Request $request, Team $current_team, RestaurantAvailability $restaurants): RedirectResponse
    {
        $reactivate = $request->routeIs('establishment.reactivate');

        return $this->confirmAvailability($request, $current_team,
            fn (array $data) => $restaurants->confirm(
                $current_team, $request->attributes->get('dashboardManagement'), $request->attributes->get('dashboard')['binding'],
                $reactivate, $data['revision'], $data['password'], $data['code'] ?? null, $data['recovery_code'] ?? null,
            ),
            'Restaurant details or access changed. Review the latest information before confirming again.',
            $reactivate ? 'Restaurant reactivated for setup. Review staff access before activating each branch.'
                : 'Restaurant withdrawn. Service and public menus are off at all branches.',
        );
    }

    public function close(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        return $this->confirmAvailability($request, $current_team,
            fn (array $data) => $this->availability->close(
                $current_team, $branch, $request->attributes->get('dashboardManagement'), $data['revision'],
                $data['password'], $data['code'] ?? null, $data['recovery_code'] ?? null,
            ),
            'Review the latest branch details. To close headquarters, first make another branch headquarters.',
            "Branch /$branch->slug closed. You can reopen it under Closed branches.",
        );
    }

    /** @param callable(array<string, string>): bool $confirm */
    private function confirmAvailability(Request $request, Team $restaurant, callable $confirm, string $stale, string $success): RedirectResponse
    {
        $back = to_route('establishment.index', $restaurant);
        $validator = Validator::make($request->all(), [
            'revision' => ['required', 'string', 'size:64'], 'confirmed' => ['accepted'],
        ] + $this->accountConfirmationRules());
        if ($validator->fails()) {
            return $back->withErrors($validator);
        }
        try {
            $changed = $confirm($validator->validated());
        } catch (AuthenticationException $error) {
            return $back->withErrors(['password' => $error->getMessage()]);
        }

        return $changed ? $this->saved($restaurant, $success) : $back->withErrors(['revision' => $stale]);
    }

    public function reopen(Request $request, Team $current_team, Branch $branch): RedirectResponse
    {
        $data = $request->validate(['revision' => ['required', 'string', 'size:64'], 'confirmed' => ['accepted']]);
        if (! $this->availability->reopen($current_team, $branch, $request->attributes->get('dashboardManagement'), $data['revision'])) {
            return to_route('establishment.index', $current_team)->withErrors(['revision' => 'Review the latest branch details before reopening.']);
        }

        return $this->saved($current_team, "Branch /$branch->slug reopened for setup. Service stays off until activation.");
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

        if ($current_team->wasChanged('name')) {
            $slugs = $request->attributes->get('dashboardManagement')->branchesFor(ManagementAction::ViewBranchConfigurationAndReadiness)
                ->where('uses_restaurant_name', true)->orderBy('slug')->pluck('slug')->all();
            Inertia::flash('renamedBranches', $slugs);
        }

        return $this->saved($current_team, 'Restaurant name saved.');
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
    private function configuration(Team $restaurant, DashboardManagement $management, bool $includeReadiness = false): array
    {
        $headquarters = DB::table('restaurant_headquarters')->where('restaurant_id', $restaurant->id)->sole();
        $locations = $management->branchesFor(ManagementAction::ViewBranchConfigurationAndReadiness)
            ->whereIn('id', $management->branchesFor(ManagementAction::ViewBranchResources)->select('id'))
            ->with(['tables', 'zones', 'workAreas', 'areaAssignments.product:id,name'])->orderBy('name')->orderBy('slug')->get();
        $branches = array_values($locations->map(fn (Branch $branch) => [
            'name' => $branch->name, 'slug' => $branch->slug, 'state' => $branch->state()->value,
            'inherited' => (bool) $branch->uses_restaurant_name, 'headquarters' => $branch->id === $headquarters->branch_id,
            'location' => $branch->location, 'timeZone' => $branch->time_zone, 'hours' => $branch->weekly_hours,
            'initialSetup' => $branch->isInInitialSetup(), 'tableService' => $branch->table_service, 'takeaway' => $branch->takeaway,
            'periodStartedAt' => $branch->resource_period_started_at?->setTimezone($branch->time_zone ?? 'UTC')->format('Y-m-d H:i:s e'),
            'cutoffRevision' => $branch->cutoffRevision(),
            'zones' => $branch->zones->map(fn (PhysicalZone $zone) => [
                'id' => $zone->id, 'name' => $zone->name,
                'draft' => $zone->has_draft ? ['name' => $zone->draft_name] : null,
                'queued' => $zone->is_queued ? ['name' => $zone->queued_name] : null,
                'canDeleteNow' => $zone->canDelete($branch, false), 'canDeleteAtCutoff' => $zone->canDelete($branch, true),
                'appliedAt' => $zone->applied_at?->setTimezone($branch->time_zone ?? 'UTC')->format('Y-m-d H:i:s e'),
            ])->all(),
            'workAreas' => $branch->workAreas->map(fn (WorkArea $area) => [
                'id' => $area->id, 'effective' => $area->effective, 'draft' => $area->draft, 'queued' => $area->queued,
                'revision' => $area->revision($branch),
                'appliedAt' => $area->applied_at?->setTimezone($branch->time_zone ?? 'UTC')->format('Y-m-d H:i:s e'),
            ])->all(),
            'areaAssignments' => $branch->areaAssignments->map(fn (ProductAreaAssignment $assignment) => [
                'id' => $assignment->id, 'productId' => $assignment->product_id, 'productName' => $assignment->product->name,
                'areaId' => $assignment->area_id, 'revision' => $assignment->revision($branch),
                'draft' => $assignment->has_draft ? ['areaId' => $assignment->draft_area_id, 'valid' => $branch->canAssignTo($assignment->draft_area_id)] : null,
                'queued' => $assignment->is_queued ? ['areaId' => $assignment->queued_area_id, 'valid' => $assignment->hasValidQueuedChange($branch)] : null,
                'appliedAt' => $assignment->applied_at?->setTimezone($branch->time_zone ?? 'UTC')->format('Y-m-d H:i:s e'),
            ])->all(),
            'tables' => $branch->tables->map(fn (DiningTable $table) => [
                'id' => $table->id, 'name' => $table->name, 'active' => $table->is_active,
                'capacity' => $table->capacity, 'draftCapacity' => $table->draft_capacity, 'queuedCapacity' => $table->queued_capacity,
                'capacityChangedAt' => $table->capacity_changed_at?->setTimezone($branch->time_zone ?? 'UTC')->format('Y-m-d H:i:s e'),
                'zoneId' => $table->zone_id,
                'draftZone' => $table->has_zone_draft ? ['id' => $table->draft_zone_id, 'valid' => $table->canMoveTo($branch, $table->draft_zone_id, $branch->hasResourcePeriod())] : null,
                'queuedZone' => $table->zone_queued ? ['id' => $table->queued_zone_id, 'valid' => $table->canMoveTo($branch, $table->queued_zone_id, true)] : null,
                'zoneChangedAt' => $table->zone_changed_at?->setTimezone($branch->time_zone ?? 'UTC')->format('Y-m-d H:i:s e'),
                'draftName' => $table->draft_name, 'queuedName' => $table->queued_name,
                'renamedAt' => $table->renamed_at?->setTimezone($branch->time_zone ?? 'UTC')->format('Y-m-d H:i:s e'),
                'draftActive' => $table->availabilityDraft(), 'queuedActive' => $table->queued_active,
                'revision' => $branch->tableRevision($table),
                'appliedAt' => $table->applied_at?->setTimezone($branch->time_zone ?? 'UTC')->format('Y-m-d H:i:s e'),
            ])->all(),
        ])->all());
        $version = $headquarters->version;
        $region = $restaurant->only(['country', 'currency', 'language', 'date_format', 'clock']);
        $business = $restaurant->business_details;
        $revision = hash('sha256', json_encode([$restaurant->id, $restaurant->name, $region, $business, $version, $branches, $locations->pluck('closure_version')], JSON_THROW_ON_ERROR));

        // Publishing a new menu invalidates activation reviews, not unrelated profile edits.
        if ($includeReadiness) {
            $reviews = $this->availability->reviews($restaurant, $locations);
            foreach ($locations as $index => $branch) {
                $branches[$index] += $reviews[$branch->id];
                $branches[$index]['closureRevision'] = $this->availability->closureRevision($restaurant, $branch, $headquarters->branch_id, $version);
            }
        }

        return compact('branches', 'region', 'business', 'revision', 'version');
    }

    private function saved(Team $restaurant, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('establishment.index', $restaurant);
    }
}
