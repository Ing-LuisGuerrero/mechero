<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\RoleSnapshot;
use App\Models\User;
use App\Services\RoleAdministration;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'Casa');
    $this->branch = $this->restaurant->branches()->create(['name' => 'North', 'slug' => 'north']);
    $this->url = '/'.$this->restaurant->slug.'/roles';
    $this->choices = ['template' => 'terminal_administrator', 'scope' => 'named_branches', 'branches' => [$this->branch->id]];
    $this->withCredentials()->dashboardAs($this->owner, $this->restaurant);
});

it('keeps closed branches in saved roles but offers only current branches and stations for creation', function () {
    $ticket = $this->postJson($this->url.'/review', $this->choices)->assertOk()->json('ticket');
    $this->postJson($this->url, compact('ticket'))->assertOk();
    $this->branch->forceFill(['closed_at' => now()])->save();
    $pending = $this->restaurant->createPendingBranch('annex', 'North');
    $area = $pending->workAreas()->make();
    $area->forceFill(['effective' => ['name' => 'Bar', 'active' => true], 'applied_at' => now()])->save();

    $this->get($this->url)->assertOk()->assertInertia(fn ($page) => $page
        ->where('closedBranchIds', [$this->branch->id])
        ->where('roles.0.grants.terminals:view.branches', [['id' => $this->branch->id, 'name' => 'North /north']])
        ->has('creationBranches', 2)->where('creationBranches.1', [
            'id' => $pending->id, 'name' => 'North /annex',
            'stations' => ["$pending->id:general" => 'General preparation', "$pending->id:$area->id" => 'Bar'],
        ]));
});

it('binds ticket grants to reviewed stations and never expands them to a whole branch', function () {
    $area = $this->branch->workAreas()->make();
    $area->forceFill(['effective' => ['name' => 'Bar', 'active' => true], 'applied_at' => now()])->save();
    $south = $this->restaurant->branches()->create(['name' => 'South', 'slug' => 'south']);
    $grant = ['scope' => 'named_branches', 'branches' => [$this->branch->id], 'stations' => $this->branch->ticketStations()];
    $review = fn ($choice) => $this->postJson($this->url.'/review', ['template' => 'custom_service', 'grants' => ['tickets:view' => $choice]]);
    $review(['stations' => []] + $grant)->assertUnprocessable();
    $review(['branches' => [$south->id]] + $grant)->assertUnprocessable();
    $review(['scope' => 'all_branches', 'branches' => []] + $grant)->assertUnprocessable();
    $review(['stations' => [$south->id.':general' => 'General preparation']] + $grant)->assertUnprocessable();
    $ticket = $review($grant)->assertOk()->assertJsonPath('area.service', false)->json('ticket');
    $area->forceFill(['effective' => ['name' => 'Drinks', 'active' => true]])->save();
    $this->postJson($this->url, compact('ticket'))->assertUnprocessable();
});

it('distinguishes same-name stations and shows current names without changing grant identities', function () {
    $branch = $this->branch;
    $areas = [];
    foreach (['Bar', 'Bar', 'General preparation'] as $name) {
        $area = $branch->workAreas()->make();
        $area->forceFill(['effective' => ['name' => $name, 'active' => true], 'applied_at' => now()])->save();
        $areas[] = $area;
    }
    [$first, $second, $physical] = $areas;
    $labels = [
        "$branch->id:general" => 'General preparation (virtual)',
        "$branch->id:$first->id" => "Bar #$first->id",
        "$branch->id:$second->id" => "Bar #$second->id",
        "$branch->id:$physical->id" => "General preparation #$physical->id",
    ];
    expect($branch->ticketStations())->toBe($labels);
    $key = "$branch->id:$second->id";
    $grant = ['scope' => 'named_branches', 'branches' => [$branch->id], 'stations' => [$key => $labels[$key]]];
    $ticket = $this->postJson($this->url.'/review', ['template' => 'custom_service', 'grants' => ['tickets:view' => $grant]])
        ->assertOk()->assertJsonPath('grants.tickets:view.stations', $grant['stations'])->json('ticket');
    $id = $this->postJson($this->url, compact('ticket'))->assertOk()->json('id');
    $second->forceFill(['effective' => ['name' => 'Patio', 'active' => true]])->save();
    $this->postJson($this->url, compact('ticket'))->assertOk()->assertJsonPath('id', $id)
        ->assertJsonPath('grants.tickets:view.stations', [$key => 'Patio']);
    $this->get($this->url)->assertInertia(fn ($page) => $page->where('roles.0.grants.tickets:view.stations', [$key => 'Patio']));
    $grant['stations'] = [$key => 'Patio'];
    $this->postJson($this->url.'/review', ['name' => 'New reader', 'template' => 'custom_service', 'grants' => ['tickets:view' => $grant]])
        ->assertJsonPath('matches.0.grants.tickets:view.stations', [$key => 'Patio']);
    expect(RoleSnapshot::sole()->grants['tickets:view']['stations'])->toBe([$key => $labels[$key]]);
});

it('seals independent Service scopes and rechecks every named branch before creating a custom role', function () {
    $south = $this->restaurant->branches()->create(['name' => 'South', 'slug' => 'south']);
    $choices = ['template' => 'custom_service', 'name' => 'Floor reader', 'grants' => [
        'floor:view' => ['scope' => 'named_branches', 'branches' => [$south->id, $this->branch->id]],
        'service:access' => ['scope' => 'named_branches', 'branches' => [$this->branch->id]],
    ]];
    $review = $this->postJson($this->url.'/review', $choices)->assertOk()->assertJsonPath('template', 'custom_service')
        ->assertJsonPath('area', ['dashboard' => false, 'service' => true])->assertJsonCount(2, 'grants')
        ->assertJsonCount(1, 'grants.service:access.branches')->assertJsonPath('grants.service:access.branches.0.name', 'North')
        ->assertJsonPath('grants.floor:view.branches.0.name', 'North')->assertJsonPath('grants.floor:view.branches.1.name', 'South');
    $ticket = ['ticket' => $review->json('ticket')];
    $id = $this->postJson($this->url, $ticket)->assertOk()->assertJsonPath('grants', $review->json('grants'))->json('id');
    $this->postJson($this->url, $ticket)->assertJsonPath('id', $id);
    $choices['name'] = 'Another reader';
    $duplicate = $this->postJson($this->url.'/review', $choices)->assertJsonPath('matches.0.id', $id);
    $south->forceFill(['closed_at' => now()])->save();
    $this->postJson($this->url, ['ticket' => $duplicate->json('ticket')])->assertUnprocessable();
    $this->assertDatabaseCount('role_snapshots', 1);
    $this->assertDatabaseCount('role_assignments', 0);
    $this->assertDatabaseCount('role_delegations', 0);
});

it('saves each Service grant alone across current and future branches', function (string $permission) {
    $grants = [$permission => ['scope' => 'all_branches', 'branches' => []]];
    $review = $this->postJson($this->url.'/review', ['template' => 'custom_service', 'grants' => $grants])
        ->assertOk()->assertJsonPath('grants', $grants)->assertJsonPath('area.service', $permission === 'service:access');
    $this->postJson($this->url, ['ticket' => $review->json('ticket')])->assertOk()->assertJsonPath('grants', $grants);
    $this->get($this->url)->assertInertia(fn ($page) => $page->has('templates', 3)->where('roles.0.template', 'custom_service')
        ->where('roles.0.grants', $grants));
})->with(['service:access', 'floor:view', 'bills:view', 'bills:open', 'bills:update-guests', 'bills:approve-guest-updates', 'orders:take', 'bills:view-own-history', 'bills:view-any-history']);

it('reviews and saves independent guest execution and approval scopes without changing direct grants', function () {
    $south = $this->restaurant->branches()->create(['name' => 'South', 'slug' => 'south']);
    $choices = ['template' => 'custom_service', 'grants' => [
        'bills:update-guests' => ['scope' => 'all_branches', 'branches' => [], 'level' => 'requires_approval'],
        'bills:approve-guest-updates' => ['scope' => 'named_branches', 'branches' => [$this->branch->id, $south->id]],
    ]];
    $review = $this->postJson($this->url.'/review', $choices)->assertOk()
        ->assertJsonPath('grants.bills:update-guests.level', 'requires_approval')
        ->assertJsonPath('grants.bills:approve-guest-updates.branches.1.name', 'South');
    $this->postJson($this->url, ['ticket' => $review->json('ticket')])->assertOk()->assertJsonPath('grants', $review->json('grants'));
    $choices['name'] = 'Direct';
    $choices['grants']['bills:update-guests']['level'] = 'allowed';
    $ticket = $this->postJson($this->url.'/review', $choices)->assertOk()->assertJsonPath('matches', [])->json('ticket');
    $id = $this->postJson($this->url, compact('ticket'))->assertOk()->assertJsonMissingPath('grants.bills:update-guests.level')->json('id');
    unset($choices['grants']['bills:update-guests']['level']);
    $choices['name'] = 'Legacy';
    $this->postJson($this->url.'/review', $choices)->assertJsonPath('matches.0.id', $id);
});

it('rejects empty, unsupported or invalid custom Service grants', function (array $grants) {
    $this->postJson($this->url.'/review', ['template' => 'custom_service', 'grants' => $grants])->assertUnprocessable()->assertJsonMissingPath('ticket');
})->with([
    [[]], [['dashboard:access' => ['scope' => 'all_branches', 'branches' => []]]],
    [['bills:request-payment' => ['scope' => 'all_branches', 'branches' => []]]],
    [['bills:resume-ordering' => ['scope' => 'all_branches', 'branches' => []]]],
    [['bills:cancel-own-empty' => ['scope' => 'all_branches', 'branches' => []]]],
    [['bills:cancel-any-empty' => ['scope' => 'all_branches', 'branches' => []]]],
    [['bills:approve-guest-updates' => ['scope' => 'all_branches', 'branches' => [], 'level' => 'requires_approval']]],
    [['bills:update-guests' => ['scope' => 'all_branches', 'branches' => [], 'level' => 'denied']]],
    [['service:access' => ['scope' => 'all_branches', 'branches' => [], 'level' => 'requires_approval']]],
    [['floor:view' => ['scope' => 'restaurant', 'branches' => []]]],
    [['floor:view' => ['scope' => 'named_branches', 'branches' => []]]],
    [['floor:view' => ['scope' => 'named_branches', 'branches' => [1, 1]]]],
    [['bills:view-own-history' => ['scope' => 'named_branches', 'branches' => ['1']]]],
    [['bills:view-any-history' => ['scope' => 'named_branches', 'branches' => [1, 1]]]],
    [['service:access' => ['scope' => 'all_branches', 'branches' => [1]]]],
]);

it('creates exactly one reviewed role per confirmation attempt and allows a deliberate duplicate', function () {
    $review = $this->postJson($this->url.'/review', $this->choices)->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('name', 'Terminal administrator / North')
        ->assertJsonPath('grants.dashboard:access.scope', 'restaurant')
        ->assertJsonPath('grants.terminals:authorize.branches.0.name', 'North')->assertJsonPath('matches', []);
    $this->assertDatabaseCount('role_snapshots', 0);
    $ticket = ['ticket' => $review->json('ticket')];
    $id = $this->postJson($this->url, $ticket)->assertOk()->json('id');
    $this->postJson($this->url, $ticket)->assertJsonPath('id', $id)->assertJsonPath('grants', $review->json('grants'));
    $this->assertDatabaseCount('role_snapshots', 1);
    $duplicate = $this->postJson($this->url.'/review', $this->choices + ['name' => '  Manager  '])->assertOk()
        ->assertJsonPath('matches.0.id', $id)->assertJsonPath('matches.0.grants.terminals:view.branches.0.name', 'North');
    $this->postJson($this->url, ['ticket' => $duplicate->json('ticket')])->assertOk();
    expect(RoleSnapshot::orderBy('id')->pluck('name')->all())->toBe(['Terminal administrator / North', 'Manager']);
    $this->assertDatabaseCount('role_assignments', 0);
});

it('binds a reviewed role to its restaurant even when the same owner has both open', function () {
    $other = app(CreateTeam::class)->handle($this->owner, 'Other');
    $ticket = $this->postJson($this->url.'/review', [
        'template' => 'employee_administrator', 'scope' => 'restaurant', 'branches' => [],
    ])->assertOk()->json('ticket');

    app()->forgetScopedInstances();
    $binding = $this->get("/$other->slug/roles")->assertOk()->inertiaProps('dashboard.binding');
    $this->postJson("/$other->slug/roles", compact('ticket'), ['X-Dashboard-Context' => $binding])
        ->assertUnprocessable()->assertExactJson(['message' => 'Review this role again before creating it.']);
    $this->assertDatabaseEmpty('role_snapshots');

    app()->forgetScopedInstances();
    $this->postJson($this->url, compact('ticket'))->assertOk();
    expect(RoleSnapshot::sole()->restaurant_id)->toBe($this->restaurant->id);
});

it('requires a new review for altered choices, a replaced session or a closed branch', function () {
    $ticket = ['ticket' => $this->postJson($this->url.'/review', $this->choices)->assertOk()->json('ticket')];
    $this->postJson($this->url, $ticket + ['name' => 'Different'])->assertUnprocessable()
        ->assertExactJson(['message' => 'Review changes before creating this role.']);
    $this->postJson($this->url, ['ticket' => 'invalid'])->assertUnprocessable()
        ->assertExactJson(['message' => 'Review this role again before creating it.']);
    $this->dashboardAs($this->owner, $this->restaurant)->postJson($this->url, $ticket)->assertUnprocessable();
    $new = $this->postJson($this->url.'/review', $this->choices)->assertOk()->json('ticket');
    $this->restaurant->branches()->update(['closed_at' => now(), 'is_active' => false]);
    $this->get($this->url)->assertInertia(fn ($page) => $page->where('creationBranches', []));
    $this->postJson($this->url, ['ticket' => $new])->assertUnprocessable();
    $this->assertDatabaseCount('role_snapshots', 0);
});

it('rejects invalid templates, names and scopes before issuing a review', function (array $changes) {
    $this->postJson($this->url.'/review', $changes + $this->choices)->assertUnprocessable()->assertJsonMissingPath('ticket');
})->with([
    [['template' => 'owner']], [['template' => 'employee_administrator']], [['scope' => 'all_branches']],
    [['branches' => []]], [['branches' => [99999]]], [['branches' => [1.5]]], [['name' => ' ']], [['name' => str_repeat('a', 101)]],
]);

it('keeps the catalog readable but rejects both requests before validation when the role creation policy denies access', function () {
    Gate::before(fn (User $user, string $ability) => $ability === 'createRole' ? false : null);

    $this->get($this->url)->assertOk()->assertInertia(fn ($page) => $page->where('creationBranches', null));
    foreach ([$this->url.'/review', $this->url] as $url) {
        $this->postJson($url, [])->assertForbidden()
            ->assertExactJson(['message' => 'Role creation is unavailable. Reopen the restaurant.']);
    }
    $this->assertDatabaseEmpty('role_snapshots');
});

it('does not let an employee administrator or a withdrawn restaurant create roles', function () {
    $ticket = $this->postJson($this->url.'/review', $this->choices)->assertOk()->json('ticket');
    $admin = User::factory()->create();
    $this->restaurant->members()->attach($admin);
    $definition = new RoleDefinition($this->restaurant->id, 'Personnel', RoleTemplate::EmployeeAdministrator, PermissionScope::Restaurant);
    $roles = app(RoleAdministration::class);
    $role = $roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $roles->assign($this->restaurant, $this->owner, $admin, $role);
    foreach ([$admin, $this->owner] as $actor) {
        if ($actor === $this->owner) {
            $this->restaurant->forceFill(['withdrawn_at' => now()])->save();
        }
        $this->dashboardAs($actor, $this->restaurant)->get($this->url)->assertOk()->assertInertia(fn ($page) => $page->where('creationBranches', null));
        $this->postJson($this->url.'/review', $this->choices)->assertForbidden();
        $this->postJson($this->url, ['ticket' => $ticket])->assertForbidden();
    }
    $this->assertDatabaseCount('role_snapshots', 1);
});
