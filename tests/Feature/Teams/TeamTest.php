<?php

use App\Enums\EmploymentStatus;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;

it('shows no restaurant or preferred team for an account without employment', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('teams.index'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page->has('teams', 0)->where('currentTeam', null));
});

test('teams can be created', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->post(route('teams.store'), [
            'name' => 'Test Team',
        ]);

    $response->assertRedirect();

    $this->assertDatabaseHas('teams', [
        'name' => 'Test Team',
        'is_personal' => false,
    ]);
});

test('teams cannot be created when the policy denies it', function () {
    $user = User::factory()->create();

    Gate::before(fn ($user, string $ability) => $ability === 'create' ? false : null);

    $response = $this
        ->actingAs($user)
        ->post(route('teams.store'), [
            'name' => 'Test Team',
        ]);

    $response->assertForbidden();

    $this->assertDatabaseMissing('teams', [
        'name' => 'Test Team',
    ]);
});

test('team slug uses next available suffix', function () {
    $user = User::factory()->create();

    Team::factory()->create(['name' => 'Acme', 'slug' => 'acme']);
    Team::factory()->create(['name' => 'Acme One', 'slug' => 'acme-1']);
    Team::factory()->create(['name' => 'Acme Ten', 'slug' => 'acme-10']);

    $this
        ->actingAs($user)
        ->post(route('teams.store'), [
            'name' => 'Acme',
        ]);

    $this->assertDatabaseHas('teams', [
        'name' => 'Acme',
        'slug' => 'acme-11',
    ]);
});

test('the team edit page can be rendered', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($user);

    $response = $this
        ->actingAs($user)
        ->get(route('teams.edit', $team));

    $response
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('teams/edit')
            ->missing('members')->missing('invitations')->missing('availableRoles'),
        );
});

test('teams can be updated by owners', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $user->id, 'name' => 'Original Name']);

    $team->members()->attach($user);

    $response = $this
        ->actingAs($user)
        ->patch(route('teams.update', $team), [
            'name' => 'Updated Name',
        ]);

    $response->assertRedirect(route('teams.edit', $team->fresh()));

    $this->assertDatabaseHas('teams', [
        'id' => $team->id,
        'name' => 'Updated Name',
    ]);
});

test('teams cannot be updated by members', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $owner->id]);

    $team->members()->attach([$owner->id, $member->id]);

    $response = $this
        ->actingAs($member)
        ->patch(route('teams.update', $team), [
            'name' => 'Updated Name',
        ]);

    $response->assertForbidden();
});

it('requires a reviewed departure and current password instead of deleting a membership', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $owner->id]);

    $team->members()->attach([$owner->id, $member->id]);

    $url = route('teams.leave', $team);
    $this->actingAs($member)->delete($url)->assertSessionHasErrors(['password', 'confirmed', 'revision']);
    expect($member->belongsToTeam($team))->toBeTrue();
    $review = $this->get($url)->assertOk()->inertiaProps('employee');
    $this->withCookie(config('session.cookie'), session()->getId());
    $response = $this->delete($url, $review + ['password' => 'password', 'confirmed' => true]);

    $response->assertRedirect(route('teams.index'));
    $response->assertInertiaFlash('toast', ['type' => 'success', 'message' => "You left {$team->name}."]);
    $this->assertDatabaseHas('team_members', ['id' => $review['membership'], 'status' => 'terminated']);

    expect($member->fresh()->belongsToTeam($team))->toBeFalse();
});

test('leaving current team switches to alphabetically first remaining team', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create(['name' => 'Mike']);

    $zuluTeam = Team::factory()->create(['name' => 'Zulu Team', 'owner_id' => $owner->id]);
    $zuluTeam->members()->attach([$owner->id, $member->id]);

    $alphaTeam = Team::factory()->create(['name' => 'Alpha Team']);
    $alphaTeam->members()->attach($member);

    $betaTeam = Team::factory()->create(['name' => 'Beta Team']);
    $betaTeam->members()->attach($member);

    $member->update(['current_team_id' => $zuluTeam->id]);

    $url = route('teams.leave', $zuluTeam);
    $review = $this->actingAs($member)->get($url)->inertiaProps('employee');
    $this->withCookie(config('session.cookie'), session()->getId());
    $response = $this->delete($url, $review + ['password' => 'password', 'confirmed' => true]);

    $response->assertRedirect(route('teams.index'));

    expect($member->fresh()->belongsToTeam($zuluTeam))->toBeFalse();
    expect($member->fresh()->current_team_id)->toEqual($alphaTeam->id);
});

test('personal teams cannot be left', function () {
    $user = User::factory()->create();
    $personalTeam = Team::factory()->personal()->create(['owner_id' => $user->id]);
    $personalTeam->members()->attach($user);

    $response = $this
        ->actingAs($user)
        ->delete(route('teams.leave', $personalTeam));

    $response->assertForbidden();

    expect($user->fresh()->belongsToTeam($personalTeam))->toBeTrue();
});

it('prevents the current owner from leaving without any assigned roles', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $owner->id]);
    $team->members()->attach($owner);

    expect($owner->ownsTeam($team))->toBeTrue()
        ->and($owner->ownedTeams->contains($team))->toBeTrue()
        ->and($team->owner->is($owner))->toBeTrue();
    $this->actingAs($owner)->get(route('teams.index'))->assertInertia(fn (Assert $page) => $page->has('departures', 0));
    $this->get(route('teams.departure', $team))->assertForbidden();
    $this->delete(route('teams.leave', $team))->assertForbidden();
    expect($owner->fresh()->belongsToTeam($team))->toBeTrue();
});

it('lets an :dataset employee leave after confirmation without changing restaurant ownership', function (EmploymentStatus $status) {
    $owner = User::factory()->create();
    $employee = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $owner->id]);
    $team->members()->attach($owner);
    $team->members()->attach($employee, ['status' => $status]);

    expect($employee->ownsTeam($team))->toBeFalse()
        ->and($employee->ownedTeams->contains($team))->toBeFalse()
        ->and($employee->can('update', $team))->toBeFalse();
    $this->actingAs($employee)->get(route('teams.index'))->assertInertia(fn (Assert $page) => $page
        ->has('departures', 1)->where('departures.0.slug', $team->slug)->where('departures.0.status', $status->value));
    $review = $this->get(route('teams.departure', $team))->assertOk()->inertiaProps('employee');
    $this->withCookie(config('session.cookie'), session()->getId())
        ->delete(route('teams.leave', $team), $review + ['password' => 'password', 'confirmed' => true])
        ->assertRedirectToRoute('teams.index')->assertSessionHasNoErrors();
    $this->assertDatabaseHas('team_members', ['id' => $review['membership'], 'user_id' => $employee->id, 'status' => 'terminated']);
    expect($team->fresh()->owner_id)->toBe($owner->id);
})->with(['active' => EmploymentStatus::Active, 'inactive' => EmploymentStatus::Inactive]);

test('users cannot leave teams they dont belong to', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();

    $response = $this
        ->actingAs($user)
        ->delete(route('teams.leave', $team));

    $response->assertForbidden();
});

test('users can switch teams', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($user);

    $response = $this
        ->actingAs($user)
        ->from(route('teams.index'))
        ->post(route('teams.switch', $team));

    $response->assertRedirectToRoute('teams.index');

    expect($user->fresh()->current_team_id)->toEqual($team->id);
});

test('users cannot switch to team they dont belong to', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();

    $response = $this
        ->actingAs($user)
        ->post(route('teams.switch', $team));

    $response->assertForbidden();
});

test('guests cannot access teams', function () {
    $response = $this->get(route('teams.index'));

    $response->assertRedirect(route('login'));
});
