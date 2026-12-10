<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse;

test('login screen can be rendered', function () {
    $response = $this->get(route('login'));

    $response->assertOk();
});

test('signed-in users visiting login reach the restaurant selector after their preferred membership is revoked', function () {
    $user = User::factory()->create();
    $accessible = $user->currentTeam;
    $revoked = Team::factory()->create();
    $revoked->members()->attach($user, ['role' => TeamRole::Member]);
    $user->switchTeam($revoked);
    $revoked->members()->detach($user);

    $redirect = $this->actingAs($user)->get(route('login'));
    $redirect->assertRedirectToRoute('teams.index');

    $this->get($redirect->headers->get('Location'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('teams/index')
            ->where('currentTeam', null)
            ->has('teams', 1)
            ->where('teams.0.id', $accessible->id));
});

test('login screen includes team invitation context', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create(['name' => 'Laravel Team']);
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'email' => 'invited@example.com',
        'invited_by' => $owner->id,
    ]);

    $response = $this->get(route('login', ['invitation' => $invitation->code]));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('auth/login')
        ->where('teamInvitation.code', $invitation->code)
        ->where('teamInvitation.teamName', 'Laravel Team'),
    );
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard'));

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->hasFlash('signedIn', true));
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->missingFlash('signedIn'));
});

test('a global account without a restaurant can sign in and reach the empty selector', function () {
    $user = User::factory()->make();
    $user->save();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirectToRoute('teams.index');
    $this->assertAuthenticatedAs($user);
    $this->get(route('teams.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('teams/index')->has('teams', 0));
    $this->assertDatabaseCount('teams', 0);
});

test('passkey login response redirects to the current team dashboard', function () {
    $user = User::factory()->create();

    $request = Request::create(route('login', absolute: false), 'GET', server: [
        'HTTP_ACCEPT' => 'application/json',
    ]);
    $request->setLaravelSession($this->app['session.store']);
    $request->setUserResolver(fn () => $user);

    $jsonResponse = app(PasskeyLoginResponse::class)->toResponse($request);

    expect($jsonResponse->getData()->redirect)->toBe(route('dashboard', ['current_team' => $user->personalTeam()->slug]));
});

test('users with two factor enabled are redirected to two factor challenge', function () {
    if (! Features::canManageTwoFactorAuthentication()) {
        $this->markTestSkipped('Two-factor authentication is not enabled.');
    }

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->withTwoFactor()->create();

    $response = $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertRedirect(route('two-factor.login'));
    $response->assertSessionHas('login.id', $user->id);
    $this->assertGuest();
});

test('invalid credentials return to the login form with its invitation context', function (array $query) {
    $user = User::factory()->create();

    $this->from(route('home'))->post(route('login.store', $query), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ])->assertRedirectToRoute('login', $query)->assertSessionHasErrors('email');

    $this->assertGuest();
})->with([[[]], [['invitation' => 'test-invitation']]]);

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('logout'));

    $this->assertGuest();
    $response->assertRedirect(route('home'));
});

test('users are rate limited', function () {
    $user = User::factory()->create();

    RateLimiter::increment(md5('login'.implode('|', [$user->email, '127.0.0.1'])), amount: 5);

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $response->assertTooManyRequests();
});
