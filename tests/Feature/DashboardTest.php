<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Enums\TeamRole;
use App\Models\RoleSnapshot;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\RoleAdministration;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

it('requires Dashboard sign-in before resolving restaurant and product links even for a signed-in account owner', function () {
    config(['auth.guards.dashboard.allow_insecure_cookies' => true]);
    $user = User::factory()->create();
    $restaurant = app(CreateTeam::class)->handle($user, 'Private restaurant');
    $this->actingAs($user);
    foreach (['/dashboard', "/$restaurant->slug/dashboard", "/$restaurant->slug/employees", "/$restaurant->slug/roles", "/$restaurant->slug/products/999"] as $url) {
        $this->get($url)->assertRedirectToRoute('dashboard-sign-in')->assertHeader('Cache-Control', 'no-store, private');
    }
    expect(session()->has('url.intended'))->toBeFalse();
});

it('lists only current Dashboard destinations and denies a restored grant until fresh sign-in', function () {
    $owner = User::factory()->create();
    $employee = User::factory()->create();
    $restaurant = app(CreateTeam::class)->handle($owner, 'Casa');
    $restaurant->members()->attach($employee, ['role' => TeamRole::Admin]);
    $this->actingAs($owner)->dashboardAs($employee, $restaurant);
    $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('auth/restaurants')->where('restaurants', [])->missing('auth')->missing('teams')->missing('currentTeam'));

    $roles = app(RoleAdministration::class);
    $definition = new RoleDefinition($restaurant->id, 'Staff manager', RoleTemplate::EmployeeAdministrator, PermissionScope::Restaurant);
    $role = $roles->create($restaurant, $owner, $definition, $definition->revision(), (string) Str::uuid());
    $roles->assign($restaurant, $owner, $employee, $role);
    $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('restaurants', [['name' => 'Casa', 'slug' => $restaurant->slug]]));
    $this->get("/$restaurant->slug/dashboard")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('currentTeam.slug', $restaurant->slug)->where('dashboard.catalog', false)->missing('pendingInvitations')->missing('auth')->missing('teams'));
    $this->get("/$restaurant->slug/products/999")->assertForbidden();
    $roles->remove($restaurant, $owner, $employee, $role);
    $roles->assign($restaurant, $owner, $employee, $role);
    $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('restaurants', []));
    $this->get("/$restaurant->slug/dashboard")->assertForbidden()->assertInertia(fn (Assert $page) => $page
        ->component('auth/dashboard-unavailable')->missing('currentTeam')->missing('dashboard')->missing('auth'));
    $this->dashboardAs($employee, $restaurant)->get("/$restaurant->slug/dashboard")->assertOk();
});

it('shows only the directory granted to the Dashboard actor even when the account owner is signed in', function (string $allowed, string $denied) {
    $owner = User::factory()->create();
    $employee = User::factory()->create();
    $restaurant = app(CreateTeam::class)->handle($owner, 'Casa');
    $restaurant->members()->attach($employee, ['role' => TeamRole::Member]);
    $other = app(CreateTeam::class)->handle($owner, 'Elsewhere');
    $grant = ['scope' => 'restaurant', 'branch_ids' => []];
    $role = RoleSnapshot::create([
        'restaurant_id' => $restaurant->id, 'name' => 'Independent reader',
        'template' => RoleTemplate::EmployeeAdministrator,
        'grants' => ['dashboard:access' => $grant, "$allowed:view" => $grant],
        'creation_attempt' => (string) Str::uuid(), 'reviewed_revision' => str_repeat('0', 64),
    ]);
    app(RoleAdministration::class)->assign($restaurant, $owner, $employee, $role);
    $this->actingAs($owner)->dashboardAs($employee, $restaurant);
    $this->get("/$restaurant->slug/$allowed")->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertDontSee($owner->email)->assertDontSee($employee->email)
        ->assertInertia(fn (Assert $page) => $page->component($allowed)
            ->where("dashboard.$allowed", true)->where("dashboard.$denied", false)->where('dashboard.catalog', false)
            ->has($allowed, $allowed === 'employees' ? 2 : 1)->missing($denied)->missing('auth')->missing('teams'));
    foreach (["/$restaurant->slug/$denied", "/$other->slug/$allowed"] as $url) {
        $this->get($url)->assertForbidden()->assertInertia(fn (Assert $page) => $page
            ->component('auth/dashboard-unavailable')->missing('employees')->missing('roles')->missing('templates')->missing('currentTeam'));
    }
})->with([['employees', 'roles'], ['roles', 'employees']]);

it('denies both directories after losing employee administration while retaining terminal administration', function () {
    $owner = User::factory()->create();
    $employee = User::factory()->create();
    $restaurant = app(CreateTeam::class)->handle($owner, 'Casa');
    $restaurant->members()->attach($employee, ['role' => TeamRole::Admin]);
    $roles = app(RoleAdministration::class);
    foreach ([RoleTemplate::TerminalAdministrator, RoleTemplate::EmployeeAdministrator] as $template) {
        $scope = $template === RoleTemplate::TerminalAdministrator ? PermissionScope::AllBranches : PermissionScope::Restaurant;
        $definition = new RoleDefinition($restaurant->id, $template->label(), $template, $scope);
        $role = $roles->create($restaurant, $owner, $definition, $definition->revision(), (string) Str::uuid());
        $roles->assign($restaurant, $owner, $employee, $role);
    }
    $this->dashboardAs($employee, $restaurant);
    $this->get("/$restaurant->slug/employees")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('employees', 2)->has('employees.1.roles', 2)->missing('employees.1.email')->missing('templates'));
    $this->get("/$restaurant->slug/roles")->assertOk()->assertInertia(fn (Assert $page) => $page->has('roles', 2)->has('templates', 3)->missing('employees'));
    $roles->remove($restaurant, $owner, $employee, $role);
    $this->get("/$restaurant->slug/dashboard")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.employees', false)->where('dashboard.roles', false));
    $this->get("/$restaurant->slug/employees")->assertForbidden();
    $this->get("/$restaurant->slug/roles")->assertForbidden();
});

it('rejects a catalog form from a different restaurant or a replaced Dashboard session', function () {
    $user = User::factory()->create();
    $first = app(CreateTeam::class)->handle($user, 'First');
    $second = app(CreateTeam::class)->handle($user, 'Second');
    $this->dashboardAs($user, $first)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
        ->has('restaurants', 2)->where('restaurants.0.slug', $first->slug)->where('restaurants.1.slug', $second->slug));
    $binding = $this->get("/$first->slug/products/new")->inertiaProps('dashboard.binding');
    $this->post("/$second->slug/products", ['name' => 'Wrong destination'])->assertForbidden();
    $this->dashboardAs($user, $first)->withHeader('X-Dashboard-Context', $binding)
        ->post("/$first->slug/products", ['name' => 'Stale submission'])->assertForbidden();
    $this->assertDatabaseCount('products', 0);
});

it('shows pending invitations in account team settings for the invited account', function () {
    $owner = User::factory()->create(['name' => 'Taylor Otwell']);
    $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
    $team = Team::factory()->create(['name' => 'Laravel Team']);

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'email' => 'invited@example.com',
        'invited_by' => $owner->id,
    ]);

    $response = $this
        ->actingAs($invitedUser)
        ->get(route('teams.index'));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('teams/index')
        ->has('pendingInvitations', 1)
        ->where('pendingInvitations.0.code', $invitation->code)
        ->where('pendingInvitations.0.inviterName', 'Taylor Otwell')
        ->where('pendingInvitations.0.team.name', 'Laravel Team')
        ->where('pendingInvitations.0.team.slug', $team->slug)
        ->missing('pendingInvitations.0.teamName'),
    );
});

it('excludes accepted invitations from account team settings', function () {
    $owner = User::factory()->create();
    $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    TeamInvitation::factory()->accepted()->create([
        'team_id' => $team->id,
        'email' => 'invited@example.com',
        'invited_by' => $owner->id,
    ]);

    $response = $this
        ->actingAs($invitedUser)
        ->get(route('teams.index'));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('teams/index')
        ->has('pendingInvitations', 0),
    );
});

it('excludes expired invitations from account team settings without deleting them', function () {
    $owner = User::factory()->create();
    $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $invitation = TeamInvitation::factory()->expired()->create([
        'team_id' => $team->id,
        'email' => 'invited@example.com',
        'invited_by' => $owner->id,
    ]);

    $response = $this
        ->actingAs($invitedUser)
        ->get(route('teams.index'));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('teams/index')
        ->has('pendingInvitations', 0),
    );

    $this->assertDatabaseHas('team_invitations', [
        'id' => $invitation->id,
    ]);
});

it('keeps other users’ invitations private in account team settings', function () {
    $owner = User::factory()->create();
    $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $invitation = TeamInvitation::factory()->expired()->create([
        'team_id' => $team->id,
        'email' => 'someone@example.com',
        'invited_by' => $owner->id,
    ]);

    $response = $this
        ->actingAs($invitedUser)
        ->get(route('teams.index'));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('teams/index')
        ->has('pendingInvitations', 0),
    );

    $this->assertDatabaseHas('team_invitations', [
        'id' => $invitation->id,
    ]);
});
