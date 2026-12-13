<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\RoleSnapshot;
use App\Models\User;
use App\Services\RoleAdministration;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

it('requires guests to sign in before resolving restaurant and product links', function () {
    config(['auth.allow_insecure_dashboard' => true]);
    $user = User::factory()->create();
    $restaurant = app(CreateTeam::class)->handle($user, 'Private restaurant');
    $this->get("/$restaurant->slug/dashboard")->assertRedirectToRoute('login', ['dashboard' => 1, 'restaurant' => $restaurant->slug]);
    $this->get('/login?dashboard=1&restaurant='.$restaurant->slug)->assertInertia(fn (Assert $page) => $page
        ->where('destination', "/$restaurant->slug/dashboard")->missing('currentTeam')->missing('auth'));
    foreach (['/dashboard', "/$restaurant->slug/employees/1/terminate", "/$restaurant->slug/employees/1/roles", "/$restaurant->slug/products/999"] as $url) {
        $this->get($url)->assertRedirectToRoute('login', ['dashboard' => 1])->assertHeader('Cache-Control', 'no-store, private');
    }
    $this->withSession(['_token' => 'test-csrf'])->post("/$restaurant->slug/employees/invitations",
        ['_token' => 'test-csrf'], ['Origin' => url('/')])->assertRedirectToRoute('login', ['dashboard' => 1]);
    expect(session()->has('url.intended'))->toBeFalse();
});

it('returns to the requested :dataset after Dashboard sign-in without sharing an account destination', function (string $path) {
    config(['auth.allow_insecure_dashboard' => true]);
    $url = "/casa-norte/$path";
    $login = $this->get($url.'?next=/other')->assertStatus(303)->headers->get('Location');
    $this->get($login)->assertInertia(fn (Assert $page) => $page->component('auth/login')
        ->where('destination', $url)->missing('currentTeam')->missing('auth')->missing('dashboard'));
    expect(session()->has('url.intended'))->toBeFalse();
})->with(['employee directory' => 'employees', 'role catalog' => 'roles', 'invitation list' => 'employees/invitations', 'terminal list' => 'terminals']);

it('falls back to restaurant selection for an invalid Dashboard destination', function (mixed $section) {
    config(['auth.allow_insecure_dashboard' => true]);
    $this->get(route('login', ['dashboard' => 1, 'restaurant' => 'casa', 'section' => $section]))
        ->assertInertia(fn (Assert $page) => $page->where('destination', '/dashboard'));
})->with(['external URL' => '//other.test', 'employee action' => 'termination.store', 'form' => 'assignments.edit', 'array' => [['employees']]]);

it('offers restaurant selection when a direct Dashboard link no longer exists', function () {
    $owner = User::factory()->create();
    $restaurant = app(CreateTeam::class)->handle($owner, 'Casa');
    $this->dashboardAs($owner, $restaurant);
    foreach (['/missing/dashboard', '/missing/employees', '/missing/roles'] as $url) {
        $this->get($url)->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('auth/dashboard-unavailable')->missing('currentTeam')->missing('dashboard'));
    }
});

it('lists only current Dashboard destinations and denies a restored grant until fresh sign-in', function () {
    $owner = User::factory()->create();
    $employee = User::factory()->create();
    $restaurant = app(CreateTeam::class)->handle($owner, 'Casa');
    $restaurant->members()->attach($employee);
    $this->dashboardAs($employee, $restaurant);
    $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('auth/restaurants')->where('restaurants', [])->missing('auth')->missing('teams')->missing('currentTeam'));

    $roles = app(RoleAdministration::class);
    $definition = new RoleDefinition($restaurant->id, 'Staff manager', RoleTemplate::EmployeeAdministrator, PermissionScope::Restaurant);
    $role = $roles->create($restaurant, $owner, $definition, $definition->revision(), (string) Str::uuid());
    $roles->assign($restaurant, $owner, $employee, $role);
    $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('restaurants', [['name' => 'Casa', 'slug' => $restaurant->slug, 'requiresLogin' => false]]));
    $this->get("/$restaurant->slug/dashboard")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('currentTeam.slug', $restaurant->slug)->where('dashboard.catalog', false)->missing('pendingInvitations')->missing('auth')->missing('teams'));
    $this->get("/$restaurant->slug/products/999")->assertForbidden();
    $roles->remove($restaurant, $owner, $employee, $role);
    $roles->assign($restaurant, $owner, $employee, $role);
    $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('restaurants', [['name' => 'Casa', 'slug' => $restaurant->slug, 'requiresLogin' => true]]));
    $teams = $this->get(route('teams.index'))->inertiaProps('teams');
    expect(collect($teams)->firstWhere('id', $restaurant->id)['dashboard'])->toBe('requires_login');
    $this->get("/$restaurant->slug/dashboard")->assertForbidden()->assertInertia(fn (Assert $page) => $page
        ->component('auth/dashboard-unavailable')->missing('currentTeam')->missing('dashboard')->missing('auth'));
    $this->assertAuthenticatedAs($employee, 'web');
    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest('web');
    $this->post(route('login.store'), ['email' => $employee->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($employee, 'web');
    $this->withCookie(config('session.cookie'), session()->getId())->get("/$restaurant->slug/dashboard")->assertOk();
});

it('keeps the directory available until the last role granting employee access is removed', function () {
    $owner = User::factory()->create();
    $employee = User::factory()->create();
    $restaurant = app(CreateTeam::class)->handle($owner, 'Casa');
    $restaurant->members()->attach($employee);
    $restaurant->branches()->create(['name' => 'Centro', 'slug' => 'centro']);
    $roles = app(RoleAdministration::class);
    $assigned = [];
    foreach ([RoleTemplate::EmployeeAdministrator, RoleTemplate::EmployeeAdministrator, RoleTemplate::TerminalAdministrator] as $index => $template) {
        $scope = $template === RoleTemplate::TerminalAdministrator ? PermissionScope::AllBranches : PermissionScope::Restaurant;
        $definition = new RoleDefinition($restaurant->id, "Lead $index", $template, $scope);
        $role = $roles->create($restaurant, $owner, $definition, $definition->revision(), (string) Str::uuid());
        $roles->assign($restaurant, $owner, $employee, $role);
        $assigned[] = $role;
    }
    $url = "/$restaurant->slug/employees";
    $this->dashboardAs($employee, $restaurant)->get($url)->assertOk();
    $roles->remove($restaurant, $owner, $employee, $assigned[0]);
    $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('dashboard.employees', true));
    $roles->remove($restaurant, $owner, $employee, $assigned[1]);
    $this->get($url)->assertForbidden();
    $this->get("/$restaurant->slug/dashboard")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.employees', false)->where('dashboard.terminals', true));
    $this->assertAuthenticatedAs($employee, 'web');
});

it('shows only the directory granted to the signed-in employee', function (string $allowed, string $denied) {
    $owner = User::factory()->create();
    $employee = User::factory()->create();
    $restaurant = app(CreateTeam::class)->handle($owner, 'Casa');
    $restaurant->members()->attach($employee);
    $other = app(CreateTeam::class)->handle($owner, 'Elsewhere');
    $grant = ['scope' => 'restaurant', 'branch_ids' => []];
    $role = RoleSnapshot::create([
        'restaurant_id' => $restaurant->id, 'name' => 'Independent reader',
        'template' => RoleTemplate::EmployeeAdministrator,
        'grants' => ['dashboard:access' => $grant, "$allowed:view" => $grant],
        'creation_attempt' => (string) Str::uuid(), 'reviewed_revision' => str_repeat('0', 64),
    ]);
    app(RoleAdministration::class)->assign($restaurant, $owner, $employee, $role);
    $this->dashboardAs($employee, $restaurant);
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
    $restaurant->members()->attach($employee);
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

it('rejects a catalog form from a different restaurant or a replaced web session', function () {
    $user = User::factory()->create();
    $first = app(CreateTeam::class)->handle($user, 'First');
    $second = app(CreateTeam::class)->handle($user, 'Second');
    $this->dashboardAs($user, $first)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
        ->has('restaurants', 2)->where('restaurants.0.slug', $first->slug)->where('restaurants.1.slug', $second->slug));
    $binding = $this->get("/$first->slug/products/new")->inertiaProps('dashboard.binding');
    $this->post("/$second->slug/products", ['name' => 'Wrong destination'])->assertForbidden();
    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest('web');
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($user, 'web');
    $this->withCookie(config('session.cookie'), session()->getId())->withHeader('X-CSRF-TOKEN', csrf_token())
        ->withHeader('X-Dashboard-Context', $binding)
        ->post("/$first->slug/products", ['name' => 'Stale submission'])->assertForbidden();
    $this->assertDatabaseCount('products', 0);
});
