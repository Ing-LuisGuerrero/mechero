<?php

use App\Http\Middleware\SelectBrowserMode;
use App\Models\User;
use App\Services\DashboardSessions;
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
    $this->get($url)->assertOk();
    $mode = $this->postJson("$url/enter", ['confirmed' => true])->assertNoContent()
        ->assertCookieMissing(SelectBrowserMode::COOKIE)->getCookie('mechero_terminal_mode_local');
    expect($mode->isSecure())->toBeFalse()->and($mode->isHttpOnly())->toBeTrue();
    $this->withCookie('mechero_terminal_mode_local', $mode->getValue());
    $this->get('http://localhost/dashboard')->assertRedirect($url);
    $this->get($this->url)->assertInertia(fn ($page) => $page->where('active', false));
    $this->withSession(['_token' => 'csrf']);
    $pairing = $this->postJson("$url/pairing")->assertOk();
    $code = $pairing->json('pairing.code');
    $device = $pairing->assertCookieMissing('__Host-mechero_device_'.$code)->getCookie('mechero_device_local_'.$code);
    expect($device->isSecure())->toBeFalse()->and($device->isHttpOnly())->toBeTrue();
    $this->withCookie('mechero_device_local_'.$code, $device->getValue())->postJson("$url/pairing/cancel", compact('code'))
        ->assertOk()->assertCookieExpired('mechero_device_local_'.$code);
    $this->postJson("$url/leave", ['confirmed' => true])->assertNoContent()->assertCookieExpired('mechero_terminal_mode_local');
});

it('ends only this profile’s sessions and incomplete sign-ins even with different people in each area', function () {
    $other = [];
    foreach (['dashboard' => app(DashboardSessions::class), 'personal_service' => app(PersonalServiceSessions::class)] as $name => $area) {
        $employee = User::factory()->create();
        $local = $area->authenticateWithPassword($employee->email, 'password');
        $other[] = [$area, $area->authenticateWithPassword($employee->email, 'password'), $employee];
        $pending = $area->beginPasswordLogin($employee->email, 'password');
        $challenge = $area->challengePasskeyLogin();
        $this->withCookies(["__Host-mechero_$name" => $local, "__Host-mechero_{$name}_pending" => $pending['credential'],
            "__Host-mechero_{$name}_passkey" => $challenge['credential']]);
    }
    $response = $this->postJson("$this->url/enter", ['confirmed' => true])->assertNoContent();
    $this->assertGuest();
    $mode = $response->getCookie(SelectBrowserMode::COOKIE);
    expect($mode->isSecure())->toBeTrue()->and($mode->isHttpOnly())->toBeTrue()->and($mode->getDomain())->toBeNull()
        ->and($mode->getPath())->toBe('/')->and($mode->getSameSite())->toBe('lax');
    foreach (['dashboard', 'personal_service'] as $name) {
        foreach (['', '_pending', '_passkey'] as $suffix) {
            $response->assertCookieExpired("__Host-mechero_{$name}{$suffix}");
        }
        expect(DB::table("{$name}_sessions")->whereNotNull('ended_at')->count())->toBe(1);
        foreach (['login_attempts', 'passkey_challenges'] as $table) {
            expect(DB::table("{$name}_{$table}")->whereNull('completed_at')->count())->toBe(0);
        }
    }
    foreach ($other as [$area, $credential, $employee]) {
        expect($area->authenticatedUser($credential)->id)->toBe($employee->id);
    }
    $this->assertDatabaseEmpty('service_terminals');
});

it('rejects personal pages, partial payloads and writes before resolving a restaurant or user in terminal mode', function () {
    $this->withCookie(SelectBrowserMode::COOKIE, bin2hex(random_bytes(32)));
    foreach (['login', 'settings/profile', 'dashboard', 'unknown/employees', 'service', 'dashboard-login', 'service-login', 'dashboard-auth/session', 'service-auth/session'] as $path) {
        $this->get("https://localhost/$path")->assertRedirect($this->url)->assertContent('');
        $this->get("https://localhost/$path", ['X-Inertia' => 'true', 'X-Inertia-Partial-Data' => 'auth,teams,employees'])
            ->assertConflict()->assertHeader('X-Inertia-Location', $this->url)->assertContent('');
    }
    foreach (['login', 'dashboard-auth/password', 'service-auth/password', 'terminal/enter'] as $path) {
        $this->postJson("https://localhost/$path")->assertConflict()->assertContent('');
    }
    $this->get($this->url)->assertInertia(fn ($page) => $page->where('active', true)->missing('auth')->missing('teams'));
    $this->postJson("$this->url/leave", ['confirmed' => true])->assertNoContent()->assertCookieExpired(SelectBrowserMode::COOKIE);
    $this->assertGuest();
});
