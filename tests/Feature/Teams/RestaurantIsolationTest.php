<?php

use App\Enums\TeamRole;
use App\Http\Middleware\EnsureDashboardAccess;
use App\Http\Middleware\EnsureTeamMembership;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Tenancy\MissingRestaurantContext;
use App\Tenancy\RestaurantContext;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

test('only the read-only public menu bypasses restaurant membership', function () {
    foreach (Route::getRoutes() as $route) {
        if ($route->named('menu.show')) {
            expect($route->methods())->toBe(['GET', 'HEAD']);

            continue;
        }
        if (array_intersect(['team', 'current_team'], $route->parameterNames())) {
            expect($route->gatherMiddleware())->toContain($route->named('dashboard', 'employees', 'roles', 'role-creation.*', 'deactivation.*', 'termination.*', 'reactivation.*', 'delegation.*', 'assignments.*', 'employee-invitations.*', 'products.*') ? EnsureDashboardAccess::class : EnsureTeamMembership::class);
        }
    }
});

test('the dashboard establishes the route restaurant without changing the saved team', function () {
    $user = User::factory()->create();
    $saved = $user->currentTeam;
    $restaurant = Team::factory()->create(['owner_id' => $user->id]);
    $restaurant->members()->attach($user, ['role' => TeamRole::Member]);

    $this->dashboardAs($user, $restaurant)->get(route('dashboard', ['current_team' => $restaurant]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->where('currentTeam.id', $restaurant->id));

    $context = app(RestaurantContext::class);
    expect($context->restaurant()->is($restaurant))->toBeTrue()
        ->and($user->fresh()->current_team_id)->toBe($saved->id)
        ->and(fn () => $context->establish($saved))->toThrow(LogicException::class);

    app()->forgetScopedInstances();
    expect(fn () => app(RestaurantContext::class)->restaurant())->toThrow(MissingRestaurantContext::class);
});

test('a rename from the first tab respects its target and current access after switching in another tab', function (bool $revoked) {
    $user = User::factory()->create();
    $second = $user->currentTeam;
    $first = Team::factory()->create(['name' => 'First Restaurant']);
    $first->members()->attach($user, ['role' => TeamRole::Admin]);
    $user->switchTeam($first);

    $settings = $this->actingAs($user)->get(route('teams.edit', $first))->assertOk();
    expect($settings->inertiaProps('permissions.canUpdateTeam'))->toBeTrue();
    $renameUrl = route('teams.update', ['team' => $settings->inertiaProps('team.slug')]);

    // Laravel's HTTP test client reuses the application between requests.
    app()->forgetScopedInstances();
    $this->post(route('teams.switch', $second))->assertRedirect();
    expect($user->fresh()->current_team_id)->toBe($second->id);

    if ($revoked) {
        $first->members()->detach($user);
    }

    app()->forgetScopedInstances();
    $response = $this->patch($renameUrl, ['name' => 'Renamed First Restaurant']);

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

test('a stale rename form still targets its restaurant after another takes its former display name', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner)->post(route('teams.store'), ['name' => 'Mesa'])->assertRedirect();
    $first = $owner->fresh()->currentTeam;
    $settings = $this->get(route('teams.edit', $first))->assertOk();
    $originalSlug = $settings->inertiaProps('team.slug');
    $formTarget = route('teams.update', ['team' => $originalSlug]);

    app()->forgetScopedInstances();
    $this->patch($formTarget, ['name' => 'Casa Norte'])->assertRedirect();
    app()->forgetScopedInstances();
    $this->post(route('teams.store'), ['name' => 'Mesa'])->assertRedirect();
    $second = $owner->fresh()->currentTeam;

    app()->forgetScopedInstances();
    $this->patch($formTarget, ['name' => 'Mesa Central'])->assertRedirect();

    expect($second->fresh()->name)->toBe('Mesa')
        ->and($first->fresh()->name)->toBe('Mesa Central')
        ->and($first->fresh()->slug)->toBe($originalSlug)
        ->and($second->slug)->not->toBe($originalSlug);
});

test('a saved team does not grant access or establish a context', function () {
    $user = User::factory()->create();
    $restaurant = Team::factory()->create();
    $user->update(['current_team_id' => $restaurant->id]);

    $this->actingAs($user)->get(route('teams.edit', $restaurant))->assertForbidden();
    expect(fn () => app(RestaurantContext::class)->restaurant())->toThrow(MissingRestaurantContext::class);
});

test('the account page only exposes a preferred restaurant while membership is active', function (bool $revoked) {
    $user = User::factory()->create();
    $personal = $user->currentTeam;
    $preferred = Team::factory()->create();
    $preferred->members()->attach($user, ['role' => TeamRole::Member]);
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
    expect($teams->has($personal->id))->toBeTrue()
        ->and($teams->has($preferred->id))->toBe(! $revoked);

    if ($revoked) {
        expect($page->inertiaProps('currentTeam'))->toBeNull();
    } else {
        expect($page->inertiaProps('currentTeam.id'))->toBe($preferred->id);
    }
})->with(['accessible preference' => false, 'revoked preference' => true]);

test('team settings only list invitations from the addressed restaurant', function () {
    $user = User::factory()->create();
    $restaurant = Team::factory()->create();
    $restaurant->members()->attach($user, ['role' => TeamRole::Owner]);
    $local = TeamInvitation::factory()->for($restaurant)->create();
    TeamInvitation::factory()->for($user->currentTeam)->create();

    $this->actingAs($user)->get(route('teams.edit', $restaurant))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('invitations', 1)->where('invitations.0.code', $local->code));
});

test('a restaurant owner cannot delete another owned restaurant’s invitation or membership here', function () {
    $owner = User::factory()->create();
    $other = $owner->currentTeam;
    $restaurant = Team::factory()->create();
    $restaurant->members()->attach($owner, ['role' => TeamRole::Owner]);
    $member = User::factory()->create();
    $other->members()->attach($member, ['role' => TeamRole::Member]);
    $invitation = TeamInvitation::factory()->for($other)->create();

    $this->actingAs($owner)->delete(route('teams.invitations.destroy', [$restaurant, $invitation]))->assertNotFound();
    $this->delete(route('teams.members.destroy', [$restaurant, $member]))->assertNotFound();

    $this->assertModelExists($invitation);
    expect($member->belongsToTeam($other))->toBeTrue();
});

test('invitation creation takes the restaurant from the route rather than the payload or preference', function () {
    Notification::fake();
    $owner = User::factory()->create();
    $restaurant = Team::factory()->create();
    $restaurant->members()->attach($owner, ['role' => TeamRole::Owner]);

    $this->actingAs($owner)->post(route('teams.invitations.store', $restaurant), [
        'email' => 'employee@example.com',
        'role' => TeamRole::Member->value,
        'team_id' => $owner->current_team_id,
    ])->assertRedirect(route('teams.edit', $restaurant));

    $this->assertDatabaseHas('team_invitations', ['email' => 'employee@example.com', 'team_id' => $restaurant->id]);
    $this->assertDatabaseMissing('team_invitations', ['email' => 'employee@example.com', 'team_id' => $owner->current_team_id]);
});
