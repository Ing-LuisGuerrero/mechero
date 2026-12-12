<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\BranchState;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\User;
use App\Services\EffectivePermissions;
use App\Services\RoleAdministration;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'La Parrilla', 'parrilla', 'centro');
    $this->first = $this->restaurant->branches()->sole();
    $this->url = route('establishment.index', $this->restaurant);
    $this->dashboardAs($this->owner, $this->restaurant)->from($this->url);
    $this->review = fn () => ['revision' => $this->get($this->url)->assertOk()->inertiaProps('revision')];
});

it('lets the owner prepare a second branch without enabling Service or changing headquarters', function () {
    $this->first->update(['is_active' => true]);
    $other = app(CreateTeam::class)->handle($this->owner, 'Other', headquartersSlug: 'plaza');
    $page = $this->get($this->url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $page->assertInertia(fn ($p) => $p->component('establishment')->where('dashboard.establishment', true)
        ->missing('auth')->missing('teams')->missing('members')->has('branches', 1)
        ->where('branches.0.headquarters', true)->where('branches.0.state', 'active'));
    $this->post("$this->url/branches", ['revision' => $page->inertiaProps('revision'), 'branch_slug' => 'plaza',
        'is_active' => true, 'headquarters' => true, 'restaurant_id' => $other->id])->assertRedirect($this->url)->assertSessionHasNoErrors();
    $branch = $this->restaurant->branches()->where('slug', 'plaza')->sole();
    expect($branch->state())->toBe(BranchState::Pending)->and($branch->name)->toBe('La Parrilla')
        ->and(app(EffectivePermissions::class)->hasAvailableServiceAccess($this->restaurant, $this->owner, $branch))->toBeFalse()
        ->and($this->first->fresh()->state())->toBe(BranchState::Active)->and($other->branches()->count())->toBe(1);
    $this->assertDatabaseHas('restaurant_headquarters', ['restaurant_id' => $this->restaurant->id, 'branch_id' => $this->first->id]);
    $this->get('/parrilla/menu/plaza')->assertOk()->assertSee('Branch: plaza')->assertSee('not available yet');
});

it('distinguishes branches sharing a name when selecting access, reviewing grants and entering Service', function () {
    $east = $this->restaurant->createPendingBranch('east');
    $this->restaurant->createPendingBranch('west', 'West');
    $this->restaurant->branches()->update(['is_active' => true]);

    $labels = ['La Parrilla /centro', 'La Parrilla /east', 'West'];
    $choices = $this->get('/parrilla/roles')->assertOk()->inertiaProps('creationBranches');
    $terminals = $this->get('/parrilla/terminals')->assertOk()->inertiaProps('dashboard.terminalBranches');
    $service = app(EffectivePermissions::class)->availableServiceBranches($this->restaurant, $this->owner);
    foreach ([$choices, $terminals, $service] as $branches) {
        expect(array_column($branches, 'name'))->toBe($labels);
    }

    $roles = app(RoleAdministration::class);
    $review = $roles->reviewCreation($this->restaurant, $this->owner, RoleTemplate::ServiceAccess, PermissionScope::NamedBranches, [$east->id]);
    expect($review['branches'][$east->id])->toBe('La Parrilla /east');
    $roles->create($this->restaurant, $this->owner, $review['definition'], $review['revision'], (string) Str::uuid());
    $this->get('/parrilla/roles')->assertInertia(fn ($page) => $page
        ->where('roles.0.grants.service:access.branches', [['id' => $east->id, 'name' => 'La Parrilla /east']]));
    expect($east->fresh()->name)->toBe('La Parrilla');
});

it('identifies same-named public menus by slug and excludes closed branches from the catalog links', function () {
    $this->restaurant->createPendingBranch('north', 'Express')->update(['is_active' => true]);
    $this->restaurant->createPendingBranch('south', 'Express')->update(['is_active' => true]);
    $this->restaurant->createPendingBranch('old', 'Old')->forceFill(['is_active' => true, 'permanently_closed_at' => now()])->save();
    $this->get('/parrilla/products')->assertInertia(fn ($page) => $page->where('branches', [
        ['name' => 'Express /north', 'slug' => 'north'], ['name' => 'Express /south', 'slug' => 'south'],
    ]));
    $this->get('/parrilla/menu/old')->assertSee('Express /north')->assertSee('Express /south')->assertDontSee('Branch: centro');
    $this->get('/parrilla/menu/south')->assertSeeText('Express /south')->assertDontSeeText('Express /north');
    $this->restaurant->update(['withdrawn_at' => now()]);
    $this->get('/parrilla/products')->assertInertia(fn ($page) => $page->has('branches', 0));
});

it('keeps reserved, malformed and previously used branch links unavailable', function (string $slug) {
    $this->restaurant->createPendingBranch('former')->forceFill(['permanently_closed_at' => now()])->save();
    $this->post("$this->url/branches", ($this->review)() + ['branch_slug' => $slug])->assertSessionHasErrors('branch_slug');
    expect($this->restaurant->branches()->count())->toBe(2);
})->with(['centro', 'former', 'settings', 'north--west', '']);

it('moves headquarters only once per review and preserves all three branch configurations', function () {
    $this->first->update(['is_active' => true]);
    $next = $this->restaurant->createPendingBranch('east', 'East');
    $this->restaurant->createPendingBranch('west', 'West')->forceFill(['suspended_at' => now()])->save();
    $branches = fn () => $this->restaurant->branches()->orderBy('id')->get()->toArray();
    $before = $branches();
    $review = ($this->review)();
    $this->put("$this->url/branches/east/headquarters", $review)->assertRedirect($this->url)->assertSessionHasNoErrors();
    $this->put("$this->url/branches/west/headquarters", $review)->assertSessionHasErrors('revision');
    $this->assertDatabaseHas('restaurant_headquarters', ['restaurant_id' => $this->restaurant->id, 'branch_id' => $next->id]);
    $this->put("$this->url/branches/centro/headquarters", ($this->review)())->assertSessionHasNoErrors();
    $this->put("$this->url/branches/west/headquarters", $review)->assertSessionHasErrors('revision');
    expect($branches())->toBe($before);
    $this->assertDatabaseCount('restaurant_headquarters', 1);
    $this->assertDatabaseHas('restaurant_headquarters', ['branch_id' => $this->first->id, 'version' => 3]);
});

it('propagates a restaurant rename only to branches following it and restores the current name on request', function () {
    $this->post("$this->url/branches", ($this->review)() + ['branch_slug' => 'east', 'name' => 'East'])->assertSessionHasNoErrors();
    $east = $this->restaurant->branches()->where('slug', 'east')->sole();
    $url = "$this->url/branches/east";
    $review = ($this->review)();
    $this->patch($this->url, $review + ['name' => 'La Casa', 'slug' => 'changed'])->assertSessionHasNoErrors();
    $this->patch($url, $review + ['name' => null])->assertSessionHasErrors('revision');
    expect($this->first->fresh()->name)->toBe('La Casa')->and($east->fresh()->name)->toBe('East');
    $this->patch($url, ($this->review)() + ['name' => null])->assertSessionHasNoErrors();
    expect($east->fresh()->name)->toBe('La Casa');
    $this->patch($this->url, ($this->review)() + ['name' => 'Bistro'])->assertSessionHasNoErrors();
    expect($east->fresh()->name)->toBe('Bistro');
    $this->patch($url, ($this->review)() + ['name' => 'Express', 'slug' => 'ignored', 'is_active' => true])->assertSessionHasNoErrors();
    $this->get('/parrilla/menu/east')->assertOk()->assertSee('Bistro')->assertSee('Express')->assertSee('not available yet');
    expect($this->first->fresh()->name)->toBe('Bistro');
});

it('refuses to rename or designate a closed or foreign branch', function (string $slug, int $status) {
    $this->restaurant->createPendingBranch('former')->forceFill(['permanently_closed_at' => now()])->save();
    app(CreateTeam::class)->handle($this->owner, 'Other', headquartersSlug: 'outside');
    $review = ($this->review)();
    $this->get($this->url)->assertInertia(fn ($p) => $p->has('branches', 1));
    $this->put("$this->url/branches/$slug/headquarters", $review)->assertStatus($status);
    $this->patch("$this->url/branches/$slug", $review + ['name' => 'Changed'])->assertStatus($status);
    $this->assertDatabaseMissing('branches', ['name' => 'Changed']);
    $this->assertDatabaseHas('restaurant_headquarters', ['branch_id' => $this->first->id]);
})->with([['former', 403], ['outside', 404]]);

it('blocks all establishment writes after :dataset', function (string $loss) {
    $this->restaurant->createPendingBranch('east');
    $review = ($this->review)();
    if ($loss === 'withdrawal') {
        $this->restaurant->update(['withdrawn_at' => now()]);
        $this->get($this->url)->assertInertia(fn ($p) => $p->where('dashboard.readOnly', true));
    } elseif ($loss === 'stale session binding') {
        $this->withHeader('X-Dashboard-Context', 'previous');
    } else {
        $admin = User::factory()->create();
        $this->restaurant->members()->attach($admin);
        $roles = app(RoleAdministration::class);
        $definition = new RoleDefinition($this->restaurant->id, 'Personnel', RoleTemplate::EmployeeAdministrator, PermissionScope::Restaurant);
        $role = $roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
        $roles->assign($this->restaurant, $this->owner, $admin, $role);
        $this->dashboardAs($admin, $this->restaurant)->get('/parrilla/dashboard')->assertInertia(fn ($p) => $p->where('dashboard.establishment', false));
        $this->get($this->url)->assertForbidden();
    }

    $this->post("$this->url/branches", $review + ['branch_slug' => 'west'])->assertForbidden();
    $this->put("$this->url/branches/east/headquarters", $review)->assertForbidden();
    $this->patch("$this->url/branches/east", $review + ['name' => 'Changed'])->assertForbidden();
    $this->patch($this->url, $review + ['name' => 'Changed'])->assertForbidden();
    $this->assertDatabaseCount('branches', 2);
    $this->assertDatabaseMissing('branches', ['name' => 'Changed']);
    $this->assertDatabaseHas('restaurant_headquarters', ['branch_id' => $this->first->id]);
    expect($this->restaurant->fresh()->name)->toBe('La Parrilla');
})->with(['withdrawal', 'stale session binding', 'switching to an employee administrator']);
