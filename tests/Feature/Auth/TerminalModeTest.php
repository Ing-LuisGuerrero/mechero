<?php

use App\Http\Middleware\SelectBrowserMode;
use App\Models\User;
use App\Services\PersonalServiceSessions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->account = User::factory()->create();
    $this->actingAs($this->account)->withCredentials()->withSession(['_token' => 'csrf'])
        ->withHeaders(['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => 'csrf']);
    $this->url = 'https://localhost/terminal';
});

it('does not end personal access on the warning page or without explicit same-origin confirmation', function () {
    $this->get('http://localhost/terminal')->assertBadRequest();
    $this->get($this->url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn ($page) => $page->where('active', false)->missing('auth')->missing('teams')->missing('currentTeam'));
    $this->postJson("$this->url/enter")->assertUnprocessable();
    $this->postJson("$this->url/enter", ['confirmed' => true], ['Origin' => 'https://other.test'])->assertForbidden();
    $this->postJson("$this->url/enter", ['confirmed' => true], ['X-CSRF-TOKEN' => 'invalid'])->assertStatus(419);
    $this->postJson("$this->url/leave", ['confirmed' => true])->assertConflict();
    $this->assertAuthenticatedAs($this->account);
});

it('keeps local HTTP terminal mode and pairing cookies separate from HTTPS', function () {
    $this->app['env'] = 'local';
    $this->withHeader('Origin', 'http://localhost');
    $url = 'http://localhost/terminal';
    $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('localHttp', true));
    $mode = $this->postJson("$url/enter", ['confirmed' => true])->assertNoContent()
        ->assertCookieMissing(SelectBrowserMode::COOKIE)->getCookie('mechero_terminal_mode_local');
    expect($mode->isSecure())->toBeFalse()->and($mode->isHttpOnly())->toBeTrue();
    $this->withCookie('mechero_terminal_mode_local', $mode->getValue());
    $this->get('http://localhost/dashboard')->assertRedirect($url);
    $this->get($url)->assertInertia(fn ($page) => $page->where('active', true)->where('localHttp', true));
    $this->get($this->url)->assertInertia(fn ($page) => $page->where('active', false)->where('localHttp', false));
    $this->withSession(['_token' => 'csrf']);
    $pairing = $this->postJson("$url/pairing")->assertOk();
    $code = $pairing->json('pairing.code');
    $device = $pairing->assertCookieMissing('__Host-mechero_device_'.$code)->getCookie('mechero_device_local_'.$code);
    expect($device->isSecure())->toBeFalse()->and($device->isHttpOnly())->toBeTrue();
    $this->withCookie('mechero_device_local_'.$code, $device->getValue())->postJson("$url/pairing/cancel", compact('code'))
        ->assertOk()->assertCookieExpired('mechero_device_local_'.$code);
    $this->postJson("$url/leave", ['confirmed' => true])->assertNoContent()->assertCookieExpired('mechero_terminal_mode_local');
});

it('ends only this profile’s sessions and incomplete sign-ins on :dataset', function (string $action) {
    auth()->guard('web')->forgetUser();
    $this->post('https://localhost/login', ['email' => $this->account->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($this->account, 'web');
    $browser = session()->getId();
    $this->withCookie(config('session.cookie'), $browser)->withHeader('X-CSRF-TOKEN', csrf_token());
    $employee = User::factory()->create();
    $service = app(PersonalServiceSessions::class);
    $otherService = $service->authenticateWithPassword($employee->email, 'password');
    $this->withCookies([
        '__Host-mechero_personal_service' => $service->authenticateWithPassword($employee->email, 'password'),
        '__Host-mechero_personal_service_pending' => $service->beginPasswordLogin($employee->email, 'password')['credential'],
        '__Host-mechero_personal_service_passkey' => $service->challengePasskeyLogin()['credential'],
    ]);
    if ($action === 'leave') {
        $this->withCookie(SelectBrowserMode::COOKIE, bin2hex(random_bytes(32)));
    }
    $response = $this->postJson("$this->url/$action", ['confirmed' => true])->assertNoContent();
    $this->assertGuest('web');
    expect(session()->getId())->not->toBe($browser);
    $mode = $response->getCookie(SelectBrowserMode::COOKIE);
    expect($mode->isSecure())->toBeTrue()->and($mode->isHttpOnly())->toBeTrue()->and($mode->getDomain())->toBeNull()
        ->and($mode->getPath())->toBe('/')->and($mode->getSameSite())->toBe('lax')->and($mode->isCleared())->toBe($action === 'leave');
    foreach (['', '_pending', '_passkey'] as $suffix) {
        $response->assertCookieExpired("__Host-mechero_personal_service{$suffix}");
    }
    expect(DB::table('personal_service_sessions')->whereNotNull('ended_at')->count())->toBe(1);
    foreach (['personal_service_login_attempts', 'personal_service_passkey_challenges'] as $table) {
        expect(DB::table($table)->whereNull('completed_at')->count())->toBe(0);
    }
    expect($service->authenticatedUser($otherService)->id)->toBe($employee->id);
    $this->assertDatabaseEmpty('service_terminals');
})->with(['entering terminal mode' => 'enter', 'leaving after a delayed sign-in response' => 'leave']);

it('cancels the pending Fortify challenge in the browser session on :dataset', function (string $action) {
    auth()->guard('web')->forgetUser();
    $user = User::factory()->withTwoFactor()->create();
    $challenge = $this->post('https://localhost/login', ['email' => $user->email, 'password' => 'password'])->assertRedirectToRoute('two-factor.login');
    $attempt = session('login.attempt');
    $this->assertDatabaseHas('account_login_attempts', ['id' => $attempt]);
    $cookie = $challenge->getCookie(config('session.cookie'), decrypt: false);
    $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())->withHeader('X-CSRF-TOKEN', csrf_token());
    session()->flush();
    if ($action === 'leave') {
        $this->withCookie(SelectBrowserMode::COOKIE, bin2hex(random_bytes(32)));
    }

    $this->postJson("$this->url/$action", ['confirmed' => true])
        ->assertNoContent()->assertSessionMissing('login');
    $this->assertDatabaseMissing('account_login_attempts', ['id' => $attempt]);
    $this->assertGuest();
})->with(['entering terminal mode' => 'enter', 'leaving after a delayed challenge response' => 'leave']);

it('rejects personal pages, partial payloads and writes before resolving a restaurant or user in terminal mode', function () {
    $this->withCookie(SelectBrowserMode::COOKIE, bin2hex(random_bytes(32)));
    foreach (['login', 'settings/profile', 'dashboard', 'unknown/employees', 'service', 'dashboard-login', 'service-login', 'service-auth/session'] as $path) {
        $this->get("https://localhost/$path")->assertRedirect($this->url)->assertContent('');
        $this->get("https://localhost/$path", ['X-Inertia' => 'true', 'X-Inertia-Partial-Data' => 'auth,teams,employees'])
            ->assertConflict()->assertHeader('X-Inertia-Location', $this->url)->assertContent('');
    }
    foreach (['login', 'logout', 'service-auth/password', 'terminal/enter'] as $path) {
        $this->postJson("https://localhost/$path")->assertConflict()->assertContent('');
    }
    $this->get($this->url)->assertInertia(fn ($page) => $page->where('active', true)->missing('auth')->missing('teams'));
    $this->postJson("$this->url/leave", ['confirmed' => true])->assertNoContent()->assertCookieExpired(SelectBrowserMode::COOKIE);
    $this->assertGuest();
});
