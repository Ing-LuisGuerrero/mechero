<?php

use App\Http\DashboardCookies;
use App\Http\PersonalServiceCookies;
use App\Models\DashboardSession;
use App\Models\User;
use App\Services\DashboardSessions;
use App\Services\DatabaseClock;
use App\Services\PersonalServiceSessions;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->time = CarbonImmutable::parse('2026-12-11 10:00:00.250000', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturnUsing(fn () => $this->time);
    $this->app->instance(DatabaseClock::class, $clock);
    $this->employee = User::factory()->make();
    $this->employee->save();
    $this->sessions = app(DashboardSessions::class);
    $this->credential = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
    $this->cookieName = '__Host-mechero_dashboard';
    $credential = $this->credential;

    // Test-only routes exercise the real web stack and Laravel authentication
    // middleware. They do not expose a production login or restaurant resource.
    Route::middleware('web')->group(function () use ($credential) {
        Route::get('_guard/identity', fn (Request $request) => response()->json([
            'actor' => $request->user()->id,
            'account' => Auth::guard('web')->id(),
        ]))->middleware('auth:dashboard');
        Route::get('_guard/account', fn (Request $request) => response()->json([
            'actor' => $request->user()->id,
        ]))->middleware('auth:web');
        Route::get('_guard/cookie', fn (Request $request, DashboardCookies $cookies) => response()->noContent()
            ->withCookie($cookies->issue($request, $credential)));
        Route::post('_guard/end', function (Request $request, DashboardCookies $cookies, DashboardSessions $sessions) {
            if (($credential = $cookies->credential($request)) !== null) {
                $sessions->end($credential);
            }

            return response()->noContent()->withCookie($cookies->forget($request));
        });
    });
});

it('allows three distinct identities in one browser without accepting Dashboard proof for personal Service', function () {
    $actor = User::factory()->create();
    $account = User::factory()->create();
    $service = app(PersonalServiceSessions::class);
    $secret = $service->authenticateWithPassword($actor->email, 'password');
    $cookie = '__Host-mechero_personal_service';
    Route::get('_guard/service-cookie', fn (Request $request, PersonalServiceCookies $cookies) => response()->noContent()
        ->withCookie($cookies->issue($request, $secret)))->middleware('web');
    Route::get('_guard/service', fn (Request $request) => response()->json([
        'service' => $request->user()->id, 'dashboard' => $request->user('dashboard')->id, 'account' => $request->user('web')->id,
    ]))->middleware(['web', 'auth:personal_service']);
    $this->actingAs($account)->withCookie($this->cookieName, $this->credential)->withCookie($cookie, $this->credential)
        ->get('https://localhost/_guard/service', ['Accept' => 'application/json'])->assertUnauthorized();
    $issued = $this->get('https://localhost/_guard/service-cookie')->assertCookie($cookie, $secret)->getCookie($cookie, decrypt: false);
    expect($issued->isSecure())->toBeTrue()->and($issued->isHttpOnly())->toBeTrue()->and($issued->getDomain())->toBeNull();
    $this->withUnencryptedCookie($cookie, $issued->getValue())->get('https://localhost/_guard/service')
        ->assertExactJson(['service' => $actor->id, 'dashboard' => $this->employee->id, 'account' => $account->id]);
});

it('authenticates only the Dashboard actor while preserving a different account login', function () {
    $account = User::factory()->create();
    $before = DashboardSession::query()->sole()->idle_expires_at;
    $this->time = $this->time->addMinutes(7);

    $this->actingAs($account, 'web')->withCookie($this->cookieName, $this->credential)
        ->get('https://localhost/_guard/identity', ['Accept' => 'application/json'])
        ->assertOk()->assertExactJson(['actor' => $this->employee->id, 'account' => $account->id]);

    $this->assertAuthenticatedAs($account, 'web');
    expect(DashboardSession::query()->sole()->idle_expires_at->equalTo($before))->toBeTrue();
});

it('does not use account login or bearer input when the Dashboard cookie is absent', function () {
    $this->actingAs($this->employee, 'web')->withSession(['auth.password_confirmed_at' => time(), 'login.id' => $this->employee->id])
        ->get('https://localhost/_guard/identity', [
            'Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->credential,
        ])->assertUnauthorized();
    $this->assertAuthenticatedAs($this->employee, 'web');
});

it('does not let a Dashboard cookie authenticate account routes', function () {
    $this->withCookie($this->cookieName, $this->credential)
        ->get('https://localhost/_guard/account', ['Accept' => 'application/json'])->assertUnauthorized();
    $this->assertGuest('web');
});

it('rejects a remembered account as fresh Dashboard authentication', function () {
    $guard = Auth::guard('web');
    $this->withCookie($guard->getRecallerName(), $this->employee->id.'|'.$this->employee->remember_token.'|'.$this->employee->password)
        ->get('https://localhost/_guard/account', ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('actor', $this->employee->id);

    Auth::forgetGuards();
    $this->get('https://localhost/_guard/identity', ['Accept' => 'application/json'])->assertUnauthorized();
});

it('rejects invalid Dashboard credentials even when the account is signed in', function (string $failure) {
    $credential = $this->credential;
    match ($failure) {
        'ended' => $this->sessions->end($credential),
        'account revocation' => $this->sessions->endAllFor($this->employee),
        'idle deadline' => $this->time = $this->time->addMinutes(30),
        'absolute deadline' => DashboardSession::query()->update(['absolute_expires_at' => $this->time]),
        'unverified email' => $this->employee->forceFill(['email_verified_at' => null])->save(),
        'pending password' => $credential = $this->sessions->beginPasswordLogin($this->employee->email, 'password')['credential'],
        'passkey challenge' => $credential = $this->sessions->challengePasskeyLogin()['credential'],
        'unknown' => $credential = str_repeat('a', 64),
    };

    $this->actingAs($this->employee, 'web')->withCookie($this->cookieName, $credential)
        ->get('https://localhost/_guard/identity', ['Accept' => 'application/json'])->assertUnauthorized();
})->with(['ended', 'account revocation', 'idle deadline', 'absolute deadline', 'unverified email', 'pending password', 'passkey challenge', 'unknown']);

it('round-trips an encrypted host-only HTTPS cookie despite account cookie defaults', function () {
    app('cookie')->setDefaultPathAndDomain('/account', '.example.test', false, 'strict');
    $response = $this->get('https://localhost/_guard/cookie')->assertNoContent()->assertCookie($this->cookieName, $this->credential);
    $cookie = $response->getCookie($this->cookieName, decrypt: false);
    expect($cookie->getPath())->toBe('/')
        ->and($cookie->getDomain())->toBeNull()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getExpiresTime())->toBe(0)
        ->and($cookie->getValue())->not->toBe($this->credential);
    expect($response->getContent())->not->toContain($this->credential);

    $this->withUnencryptedCookie($this->cookieName, $cookie->getValue())
        ->get('https://localhost/_guard/identity', ['Accept' => 'application/json'])
        ->assertOk()->assertExactJson(['actor' => $this->employee->id, 'account' => null]);
});

it('rejects a Dashboard cookie that lacks valid Laravel encryption', function (bool $tamper) {
    $value = $this->credential;
    if ($tamper) {
        $value = $this->get('https://localhost/_guard/cookie')->getCookie($this->cookieName, decrypt: false)->getValue();
        $value = substr_replace($value, $value[10] === 'a' ? 'b' : 'a', 10, 1);
    }
    $this->withUnencryptedCookie($this->cookieName, $value)
        ->get('https://localhost/_guard/identity', ['Accept' => 'application/json'])->assertUnauthorized();
})->with(['plaintext' => false, 'tampered ciphertext' => true]);

it('preserves Dashboard authentication when the account signs out through Fortify', function () {
    $this->actingAs($this->employee, 'web')->withCookie($this->cookieName, $this->credential)
        ->post(route('logout'))->assertRedirect()->assertCookieMissing($this->cookieName);
    $this->assertGuest('web');

    Auth::forgetGuards();
    $this->get('https://localhost/_guard/identity', ['Accept' => 'application/json'])
        ->assertOk()->assertExactJson(['actor' => $this->employee->id, 'account' => null]);
});

it('refuses Dashboard issuance and authentication over HTTP by default', function () {
    $this->get('http://localhost/_guard/cookie')->assertBadRequest();
    $this->withCookie($this->cookieName, $this->credential)
        ->get('http://localhost/_guard/identity', ['Accept' => 'application/json'])->assertUnauthorized();
});

it('isolates local HTTP cookies from secure Dashboard sessions without extra configuration', function () {
    $this->app['env'] = 'local';
    $localName = 'mechero_dashboard_local';
    $response = $this->get('http://localhost/_guard/cookie')->assertNoContent()->assertCookieMissing($this->cookieName);
    $cookie = $response->getCookie($localName, decrypt: false);
    expect($cookie->isSecure())->toBeFalse()->and($cookie->isHttpOnly())->toBeTrue()->and($cookie->getDomain())->toBeNull();

    $this->withUnencryptedCookie($localName, $cookie->getValue())
        ->get('http://localhost/_guard/identity', ['Accept' => 'application/json'])->assertOk();

    Auth::forgetGuards();
    $this->get('https://localhost/_guard/identity', ['Accept' => 'application/json'])->assertUnauthorized();
    $secure = $this->get('https://localhost/_guard/cookie')->assertCookieMissing($localName)->getCookie($this->cookieName);
    expect($secure->isSecure())->toBeTrue();
});

it('refuses insecure cookies in production even when the test option is enabled', function () {
    config(['auth.guards.dashboard.allow_insecure_cookies' => true]);
    $this->app->instance('env', 'production');

    $this->get('http://localhost/_guard/cookie')->assertBadRequest();
    $this->withCookie('mechero_dashboard_local', $this->credential)
        ->get('http://localhost/_guard/identity', ['Accept' => 'application/json'])->assertUnauthorized();
});

it('ends only the presented Dashboard credential and expires only its cookie', function () {
    $phone = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
    $this->actingAs($this->employee, 'web')->withCookie($this->cookieName, $this->credential)
        ->post('https://localhost/_guard/end')->assertNoContent()->assertCookieExpired($this->cookieName)
        ->assertCookieMissing(Auth::guard('web')->getRecallerName());

    expect($this->sessions->authenticatedUser($phone)->id)->toBe($this->employee->id);
    $this->assertAuthenticatedAs($this->employee, 'web');
    Auth::forgetGuards();
    $this->get('https://localhost/_guard/identity', ['Accept' => 'application/json'])->assertUnauthorized();
});
