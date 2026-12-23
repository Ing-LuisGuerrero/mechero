<?php

use App\Actions\Teams\CreateTeam;
use App\Enums\EmploymentAction;
use App\Enums\EmploymentStatus;
use App\Models\ServiceTerminal;
use App\Models\User;
use App\Services\DatabaseClock;
use App\Services\EmployeeAccessDirectory;
use App\Services\EmploymentChanges;
use App\Services\PersonalServiceSessions;
use App\Services\ServicePinStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('profile history is encrypted over HTTPS but remains navigable over local HTTP', function () {
    $this->app['env'] = 'local';
    $this->actingAs(User::factory()->create());

    $this->get('https://mechero.test/settings/profile')->assertOk()->assertViewHas('page.encryptHistory', true);
    $this->get('http://mechero.test/settings/profile')->assertOk()->assertViewMissing('page.encryptHistory');
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();

    expect($user->name)->toBe('Test User');
    expect($user->email)->toBe('test@example.com');
    expect($user->email_verified_at)->toBeNull();
});

test('email is stored in lowercase so the user can still log in', function () {
    $user = User::factory()->create();

    $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => 'Test@Example.com',
        ])
        ->assertSessionHasNoErrors();

    expect($user->refresh()->email)->toBe('test@example.com');

    $this->post(route('logout'));

    $this->post(route('login.store'), [
        'email' => 'Test@Example.com',
        'password' => 'password',
    ]);

    $this->assertAuthenticatedAs($user);
});

test('email must be unique regardless of case', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('profile.edit'))
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => 'Taken@Example.com',
        ]);

    $response
        ->assertSessionHasErrors('email')
        ->assertRedirect(route('profile.edit'));
});

test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

function deletionReview(User $user): array
{
    $test = test();
    $review = $test->actingAs($user)->from(route('profile.edit'))->get(route('profile.edit'))->assertOk()->inertiaProps('deletion');
    $test->withCookie(config('session.cookie'), session()->getId());

    return $review + ['password' => 'password'];
}

it('deletes a verified account without employments after reviewing the consequences', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasErrors('revision');
    $this->delete(route('profile.destroy'), deletionReview($user))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'));

    $this->assertGuest();
    expect($user->fresh())->toBeNull();
});

it('requires the current password to delete an account even after a recent confirmation', function () {
    $user = User::factory()->create();

    $data = deletionReview($user);
    $response = $this->withSession(['auth.password_confirmed_at' => time()])
        ->delete(route('profile.destroy'), [...$data, 'password' => 'wrong-password']);

    $response
        ->assertSessionHasErrors('password')
        ->assertRedirect(route('profile.edit'));

    expect($user->fresh())->not->toBeNull();
});

it('refuses all departures when the employee becomes an owner after review', function (bool $trashed) {
    $owner = User::factory()->create();
    $other = app(CreateTeam::class)->handle(User::factory()->create(), 'Other restaurant');
    $other->members()->attach($owner);
    $review = deletionReview($owner);
    $restaurant = app(CreateTeam::class)->handle($owner, 'Protected restaurant');
    if ($trashed) {
        $restaurant->delete();
    }

    $message = 'You cannot delete your account while you own a restaurant.';
    $this->delete(route('profile.destroy'), $review)
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasErrors(['revision' => $message]);

    $this->assertAuthenticatedAs($owner);
    $this->assertDatabaseEmpty('employment_changes');
    expect(deletionReview($owner)['blocked'])->toBe($message)
        ->and($restaurant->fresh()->owner_id)->toBe($owner->id)
        ->and($restaurant->memberships()->count())->toBe(1)
        ->and($owner->fresh())->not->toBeNull();
})->with([true, false]);

it('requires a new review when employment status or the initiating session changes', function (string $change) {
    $employee = User::factory()->create();
    $restaurant = app(CreateTeam::class)->handle(User::factory()->create(), 'Casa Norte');
    $membership = $restaurant->memberships()->create(['user_id' => $employee->id]);
    $data = deletionReview($employee);
    match ($change) {
        'session' => $this->withCookie(config('session.cookie'), Str::random(40)),
        'employment' => $membership->update(['status' => EmploymentStatus::Inactive]),
        'attempt' => $data['attempt'] = (string) Str::uuid(),
    };
    $this->delete(route('profile.destroy'), $data)->assertSessionHasErrors('revision');
    $this->assertDatabaseEmpty('employment_changes');
    $this->assertAuthenticatedAs($employee);
})->with(['session', 'employment', 'attempt']);

it('rolls back all departures and MFA consumption at the exact deadline and permits a fresh retry', function () {
    $employee = User::factory()->withTwoFactor()->create();
    $owner = User::factory()->create();
    foreach (['Casa Norte', 'Casa Sur'] as $name) {
        app(CreateTeam::class)->handle($owner, $name)->members()->attach($employee);
    }
    $time = CarbonImmutable::now();
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturnUsing(fn () => User::query()->whereKey($employee)->exists() ? $time : $time->addMinutes(5));
    $this->app->instance(DatabaseClock::class, $clock);
    $review = deletionReview($employee);
    $this->delete(route('profile.destroy'), $review)->assertSessionHasErrors('password');
    $this->delete(route('profile.destroy'), $review + ['recovery_code' => 'recovery-code-1'])->assertSessionHasErrors('revision');
    expect($employee->fresh()->recoveryCodes())->toBe(['recovery-code-1'])
        ->and($employee->teamMemberships()->where('status', 'active')->count())->toBe(2);
    $this->assertDatabaseEmpty('employment_changes');
    $this->assertDatabaseEmpty('departure_owner_notices');
    $this->app->instance(DatabaseClock::class, new DatabaseClock);
    $this->delete(route('profile.destroy'), deletionReview($employee) + ['recovery_code' => 'recovery-code-1'])->assertSessionHasNoErrors();
    $this->assertDatabaseCount('departure_owner_notices', 2);
    $this->assertGuest();
});

it('ends active and inactive employment without restarting closed history or affecting coworkers and devices', function () {
    config(['auth.service_pin_keys' => base64_encode(random_bytes(32))]);
    $employee = User::factory()->create();
    $owner = User::factory()->create();
    $active = app(CreateTeam::class)->handle($owner, 'Casa Norte');
    $member = $active->memberships()->create(['user_id' => $employee->id]);
    $branch = $active->branches()->create(['name' => 'Centro', 'slug' => 'centro']);
    $terminal = ServiceTerminal::forceCreate(['branch_id' => $branch->id, 'name' => 'Front', 'authorized_at' => now(), 'credential_hash' => hash('sha256', random_bytes(32))]);
    $changes = app(EmploymentChanges::class);
    foreach ([EmploymentAction::Deactivate, EmploymentAction::Terminate] as $action) {
        $team = app(CreateTeam::class)->handle($owner, $action->value);
        $employment = $team->memberships()->create(['user_id' => $employee->id, 'status' => 'active']);
        $changes->record($team, $employment, $action, (string) Str::uuid(), Str::random(64), 'Private reason');
    }
    $deadline = DB::table('employment_changes')->where('event', 'terminated')->value('retention_ends_at');
    app(ServicePinStore::class)->replace($member, '047293');
    app(PersonalServiceSessions::class)->authenticateWithPassword($employee->email, 'password');
    $this->post(route('login.store'), ['email' => $employee->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($employee, 'web');
    $data = deletionReview($employee);
    expect($data['restaurants'])->toBe([['name' => 'Casa Norte', 'status' => 'active'], ['name' => 'deactivated', 'status' => 'inactive']]);
    $this->delete(route('profile.destroy'), $data)->assertSessionHasNoErrors()->assertRedirectToRoute('home');
    $this->assertGuest();
    $this->assertDatabaseCount('departure_owner_notices', 2);
    $this->assertDatabaseHas('employment_changes', ['event' => 'terminated', 'retention_ends_at' => $deadline]);
    foreach (['personal_service_sessions', 'service_pins'] as $table) {
        $this->assertDatabaseEmpty($table);
    }
    expect(DB::table('team_members')->whereNull('user_id')->where('status', 'terminated')->count())->toBe(3)
        ->and(DB::table('employment_changes')->whereNotNull('reason')->count())->toBe(0)
        ->and($terminal->fresh()->credential_hash)->toBe($terminal->credential_hash)
        ->and($owner->teamMemberships()->count())->toBe(3)
        ->and(app(EmployeeAccessDirectory::class)->employees($active, $owner)[1]['name'])->toBe('Deleted account');
    $new = User::factory()->create(['email' => $employee->email]);
    expect($new->teamMemberships()->count())->toBe(0);
});
