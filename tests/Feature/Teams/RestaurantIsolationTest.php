<?php

use App\Actions\Teams\CreateTeam;
use App\Http\Middleware\EnsureDashboardAccess;
use App\Http\Middleware\EnsureTeamMembership;
use App\Models\Team;
use App\Models\User;
use App\Tenancy\MissingRestaurantContext;
use App\Tenancy\RestaurantContext;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

test('only the read-only public menu bypasses restaurant membership', function () {
    foreach (Route::getRoutes() as $route) {
        if ($route->named('menu.show')) {
            expect($route->methods())->toBe(['GET', 'HEAD']);

            continue;
        }
        if (array_intersect(['team', 'current_team'], $route->parameterNames())) {
            expect($route->gatherMiddleware())->toContain(in_array('current_team', $route->parameterNames(), true) ? EnsureDashboardAccess::class : EnsureTeamMembership::class);
        }
    }
});

test('the dashboard establishes the route restaurant without changing the saved team', function () {
    $user = User::factory()->create();
    $saved = app(CreateTeam::class)->handle($user, 'Saved restaurant');
    $restaurant = Team::factory()->create(['owner_id' => $user->id]);
    $restaurant->members()->attach($user);

    $this->dashboardAs($user, $restaurant)->get(route('dashboard', ['current_team' => $restaurant]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->where('currentTeam.id', $restaurant->id));

    $context = app(RestaurantContext::class);
    expect($context->restaurant()->is($restaurant))->toBeTrue()
        ->and($user->fresh()->current_team_id)->toBe($saved->id)
        ->and(fn () => $context->establish($saved))->toThrow(LogicException::class);

    app()->forgetScopedInstances();
    expect(fn () => app(RestaurantContext::class)->restaurant())->toThrow(MissingRestaurantContext::class);
});

it('rechecks the original restaurant before renaming it after switching in another tab', function (bool $revoked) {
    $user = User::factory()->create();
    $second = app(CreateTeam::class)->handle($user, 'Second restaurant');
    $first = app(CreateTeam::class)->handle($user, 'First Restaurant');

    $settings = $this->actingAs($user)->dashboardAs($user, $first)->get(route('establishment.index', $first))->assertOk();
    $renameUrl = route('establishment.rename', ['current_team' => $settings->inertiaProps('currentTeam.slug')]);

    // Laravel's HTTP test client reuses the application between requests.
    app()->forgetScopedInstances();
    $this->post(route('teams.switch', $second))->assertRedirect();
    expect($user->fresh()->current_team_id)->toBe($second->id);

    if ($revoked) {
        $first->members()->detach($user);
    }

    app()->forgetScopedInstances();
    $response = $this->patch($renameUrl, ['name' => 'Renamed First Restaurant', 'revision' => $settings->inertiaProps('revision')]);

    if ($revoked) {
        $response->assertForbidden();
        expect($first->fresh()->name)->toBe('First Restaurant');
    } else {
        $response->assertRedirect();
        expect($first->fresh()->name)->toBe('Renamed First Restaurant');
    }

    expect($second->fresh()->name)->toBe($second->name)
        ->and($user->fresh()->current_team_id)->toBe($second->id);
})->with(['access retained' => false, 'access revoked before submission' => true]);

it('rejects a stale rename after another restaurant takes its former display name', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner)->post(route('teams.store'), ['name' => 'Mesa', 'restaurant_slug' => 'mesa', 'branch_slug' => 'main'])->assertRedirect();
    $first = $owner->fresh()->currentTeam;
    $settings = $this->dashboardAs($owner, $first)->get(route('establishment.index', $first))->assertOk();
    $originalSlug = $settings->inertiaProps('currentTeam.slug');
    $formTarget = route('establishment.rename', ['current_team' => $originalSlug]);
    $review = ['revision' => $settings->inertiaProps('revision')];

    app()->forgetScopedInstances();
    $this->patch($formTarget, $review + ['name' => 'Casa Norte'])->assertRedirect()->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $this->post(route('teams.store'), ['name' => 'Mesa', 'restaurant_slug' => 'mesa-2', 'branch_slug' => 'main'])->assertRedirect();
    $second = $owner->fresh()->currentTeam;

    app()->forgetScopedInstances();
    $this->patch($formTarget, $review + ['name' => 'Mesa Central'])->assertSessionHasErrors('revision');

    expect($second->fresh()->name)->toBe('Mesa')
        ->and($first->fresh()->name)->toBe('Casa Norte')
        ->and($first->fresh()->slug)->toBe($originalSlug)
        ->and($second->slug)->not->toBe($originalSlug);
});

test('a saved team does not grant access or establish a context', function () {
    $user = User::factory()->create();
    $restaurant = Team::factory()->create();
    $user->update(['current_team_id' => $restaurant->id]);

    $this->actingAs($user)->post(route('teams.switch', $restaurant))->assertForbidden();
    expect(fn () => app(RestaurantContext::class)->restaurant())->toThrow(MissingRestaurantContext::class);
});

test('the account page only exposes a preferred restaurant while membership is active', function (bool $revoked) {
    $user = User::factory()->create();
    $owned = app(CreateTeam::class)->handle($user, 'Owned restaurant');
    $preferred = Team::factory()->create();
    $preferred->members()->attach($user);
    $user->switchTeam($preferred);

    if ($revoked) {
        $preferred->members()->detach($user);
    }

    $page = $this->actingAs($user)->get(route('teams.index'))->assertOk();
    $page->assertInertia(fn (Assert $props) => $props->component('teams/index')
        ->where('auth.user.id', $user->id)
        ->missing('auth.user.current_team')
        ->missing('auth.user.current_team_id'));

    $teams = collect($page->inertiaProps('teams'))->keyBy('id');
    expect($teams->has($owned->id))->toBeTrue()
        ->and($teams->has($preferred->id))->toBe(! $revoked);

    if ($revoked) {
        expect($page->inertiaProps('currentTeam'))->toBeNull();
    } else {
        expect($page->inertiaProps('currentTeam.id'))->toBe($preferred->id);
    }
})->with(['accessible preference' => false, 'revoked preference' => true]);

it('keeps employee records and invitations out of account settings even for owners', function () {
    $owner = User::factory()->create();
    $restaurant = Team::factory()->create(['owner_id' => $owner->id]);
    $restaurant->members()->attach($owner);
    $employee = User::factory()->create();
    $restaurant->members()->attach($employee);

    $url = "/settings/teams/$restaurant->slug";
    $this->actingAs($owner)->get(route('teams.index'))->assertInertia(fn (Assert $page) => $page
        ->missing('members')->missing('invitations')->missing('availableRoles'))->assertDontSee($employee->email);
    $this->delete($url, ['name' => $restaurant->name])->assertNotFound();
    $this->patch("$url/members/$employee->id", ['role' => 'admin'])->assertNotFound();
    $this->delete("$url/members/$employee->id")->assertNotFound();
    $this->post("$url/invitations")->assertNotFound();
    $this->delete("$url/invitations/unknown")->assertNotFound();
    $this->actingAs($employee)->get(route('teams.index'))->assertInertia(fn (Assert $page) => $page->missing('pendingInvitations'));
    $this->post('/invitations/unknown/accept')->assertNotFound();
    $this->delete('/invitations/unknown')->assertNotFound();
    expect($employee->belongsToTeam($restaurant))->toBeTrue();
    $this->assertDatabaseCount('role_assignments', 0);
    $this->assertDatabaseCount('employee_invitations', 0);
});
