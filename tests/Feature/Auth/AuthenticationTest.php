<?php

use App\Actions\Teams\CreateTeam;
use App\Models\Team;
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
    $accessible = app(CreateTeam::class)->handle($user, 'Accessible restaurant');
    $revoked = Team::factory()->create();
    $revoked->members()->attach($user);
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

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('teams.index'));

    $this->get(route('teams.index'))->assertInertia(fn (Assert $page) => $page->hasFlash('signedIn', true));
    $this->get(route('teams.index'))->assertInertia(fn (Assert $page) => $page->missingFlash('signedIn'));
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

test('passkey login response redirects to the account team list', function () {
    $user = User::factory()->create();

    $request = Request::create(route('login', absolute: false), 'GET', server: [
        'HTTP_ACCEPT' => 'application/json',
    ]);
    $request->setLaravelSession($this->app['session.store']);
    $request->setUserResolver(fn () => $user);

    $jsonResponse = app(PasskeyLoginResponse::class)->toResponse($request);

    expect($jsonResponse->getData()->redirect)->toBe(route('teams.index'));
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

it('returns failed sign-ins to login without forwarding obsolete invitation codes', function (array $query) {
    $user = User::factory()->create();

    $this->from(route('home'))->post(route('login.store', $query), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ])->assertRedirectToRoute('login')->assertSessionHasErrors('email');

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
