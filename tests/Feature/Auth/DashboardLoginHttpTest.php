<?php

use App\Models\User;
use App\Services\DatabaseClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia;
use Laravel\Passkeys\Support\WebAuthn;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\PasskeyAuthenticator;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

function dashboardBrowserCredential(PublicKeyCredential $credential): array
{
    return [
        'id' => Base64UrlSafe::encodeUnpadded($credential->rawId),
        'rawId' => Base64UrlSafe::encodeUnpadded($credential->rawId),
        'type' => 'public-key',
        'response' => [
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded($credential->response->clientDataJSON->rawData),
            'authenticatorData' => Base64UrlSafe::encodeUnpadded($credential->response->authenticatorData->authData),
            'signature' => Base64UrlSafe::encodeUnpadded($credential->response->signature),
            'userHandle' => Base64UrlSafe::encodeUnpadded($credential->response->userHandle),
        ],
    ];
}

beforeEach(function () {
    config(['passkeys.relying_party_id' => 'localhost', 'passkeys.allowed_origins' => ['https://localhost']]);
    $this->time = CarbonImmutable::parse('2026-12-11 10:00:00.250000', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturnUsing(fn () => $this->time);
    $this->app->instance(DatabaseClock::class, $clock);
    $this->employee = User::factory()->create();
    $this->login = 'https://localhost/login?dashboard=1&restaurant=casa&section=roles';
    $this->withCredentials()->withSession(['_token' => str_repeat('c', 40)])->withHeaders([
        'Origin' => 'https://localhost', 'X-CSRF-TOKEN' => str_repeat('c', 40), 'Sec-Fetch-Site' => 'same-origin',
    ]);
});

it('no longer exposes a separate Dashboard sign-in flow', function () {
    $this->getJson('https://localhost/dashboard-auth')->assertNotFound();
    foreach (['password', 'passkey-challenge', 'passkey', 'complete'] as $step) {
        $this->postJson('https://localhost/dashboard-auth/'.$step)->assertNotFound();
    }
});

it('redirects old Dashboard links to the shared sign-in page without disclosing account identity', function () {
    $this->get('https://localhost/dashboard-login?restaurant=casa&section=roles&next=/other')->assertRedirect($this->login);
    $this->get($this->login)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/login')->where('destination', '/casa/roles')
            ->missing('auth')->missing('teams')->missing('currentTeam')->has('errors'));
    $this->actingAs($this->employee)->get($this->login)->assertRedirect('/casa/roles');
});

it('offers the same page over HTTPS for a blocked browser visit or Inertia navigation to :dataset', function (string $path) {
    $this->app['env'] = 'production';
    $this->actingAs($this->employee);
    $this->get('http://localhost'.$path)->assertBadRequest()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/request-blocked')
            ->where('secureUrl', 'https://localhost'.$path)->missing('auth')->missing('dashboard')->missing('currentTeam'));

    $this->withSession(['inertia.flash_data' => ['notice' => 'Private feedback']])
        ->get('http://localhost'.$path, ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
        ->assertBadRequest()->assertHeader('X-Inertia', 'true')->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('component', 'auth/request-blocked')->assertJsonPath('props.secureUrl', 'https://localhost'.$path)
        ->assertJsonMissingPath('props.auth')->assertJsonMissingPath('props.currentTeam')->assertJsonMissingPath('flash');
})->with([
    'account sign-in' => '/login',
    'account settings' => '/settings/profile',
    'Dashboard sign-in' => '/login?dashboard=1&restaurant=casa',
    'a restaurant before resolving it' => '/casa/employees',
    'personal Service' => '/service',
    'a shared terminal' => '/terminal',
]);

it('shows an Inertia error without replaying a blocked Dashboard form when :dataset', function (string $scheme, array $headers, int $status) {
    $this->post("$scheme://localhost/casa/employees/invitations", ['email' => 'private@example.test'], ['X-Inertia' => 'true'] + $headers)
        ->assertStatus($status)->assertHeader('X-Inertia', 'true')->assertJsonPath('component', 'auth/request-blocked')
        ->assertJsonPath('props.secureUrl', $status === 400 ? 'https://localhost' : null)
        ->assertDontSee('private@example.test')->assertSessionMissing('_old_input');
})->with([
    'the connection is insecure' => ['http', ['Origin' => 'http://localhost'], 400],
    'the origin differs' => ['https', ['Origin' => 'https://other.test'], 403],
    'the page token expired' => ['https', ['X-CSRF-TOKEN' => 'wrong'], 419],
]);

it('keeps HTTPS denials as JSON for sign-in endpoints and explicit JSON clients', function () {
    $this->get('http://localhost/service-auth')->assertBadRequest()->assertJsonStructure(['message'])->assertHeaderMissing('X-Inertia');
    $this->getJson('http://localhost/service')->assertBadRequest()->assertJsonStructure(['message'])->assertHeaderMissing('X-Inertia');
});

it('allows insecure Dashboard access only in local development or an opted-in test', function (string $environment, bool $enabled, int $status) {
    $this->app['env'] = $environment;
    config(['auth.allow_insecure_dashboard' => $enabled]);
    $response = $this->get('http://mechero.test/login?dashboard=1')->assertStatus($status)->assertHeader('Cache-Control', 'no-store, private');
    if ($status === 200) {
        $response->assertInertia(fn (AssertableInertia $page) => $page->component('auth/login')
            ->where('destination', '/dashboard')->where('localHttp', $environment === 'local'));
    }
})->with([['testing', false, 400], ['testing', true, 200], ['local', false, 200], ['staging', true, 400], ['production', true, 400]]);

it('uses one Fortify login for Dashboard and Settings without remembering the browser', function () {
    $this->post($this->login, ['email' => $this->employee->email, 'password' => 'password', 'remember' => true])
        ->assertRedirect('/casa/roles')->assertCookieMissing(Auth::guard('web')->getRecallerName());
    $this->assertAuthenticatedAs($this->employee, 'web');
    $this->withCookie(config('session.cookie'), session()->getId());
    foreach (['dashboard', 'settings/profile'] as $path) {
        session()->flush();
        Auth::forgetGuards();
        $this->get('https://localhost/'.$path)->assertOk();
        $this->assertAuthenticatedAs($this->employee, 'web');
    }
    $this->assertDatabaseEmpty('account_login_attempts');
});

it('shows Fortify errors without flashing the password or losing the requested section', function () {
    $this->from($this->login)->post($this->login, ['email' => $this->employee->email, 'password' => 'wrong'])
        ->assertRedirect($this->login)->assertSessionHasErrors('email')->assertSessionMissing('_old_input.password');
    $this->withCookie(config('session.cookie'), session()->getId())->get($this->login)
        ->assertInertia(fn ($page) => $page->where('destination', '/casa/roles')->has('errors.email'));
    $this->assertGuest();
});

it('keeps failed MFA retryable without extending its deadline', function (string $factor) {
    $this->employee->forceFill([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['existing-recovery-code'])),
    ])->save();
    $this->post($this->login, ['email' => $this->employee->email, 'password' => 'password', 'remember' => true])
        ->assertRedirectToRoute('two-factor.login');
    $this->assertGuest('web');
    $attempt = session('login.attempt');
    $this->time = $this->time->addMinutes(4);
    $url = 'https://localhost/two-factor-challenge';
    $this->post($url, ['attempt' => $attempt, 'recovery_code' => 'invalid'])->assertSessionHasErrors();
    $this->assertGuest();
    if ($factor === 'expired') {
        $this->time = $this->time->addMinute();
        $this->post($url, ['attempt' => $attempt, 'recovery_code' => 'existing-recovery-code'])
            ->assertRedirect($this->login)->assertSessionMissing('login');
        $this->assertGuest();
        expect($this->employee->fresh()->recoveryCodes())->toBe(['existing-recovery-code']);

        $this->post($this->login, ['email' => $this->employee->email, 'password' => 'password'])
            ->assertRedirectToRoute('two-factor.login');
        expect(session('login.attempt'))->not->toBe($attempt);
        $attempt = session('login.attempt');
    }
    $input = $factor === 'TOTP' ? ['code' => (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP')] : ['recovery_code' => 'existing-recovery-code'];
    $this->post($url, ['attempt' => $attempt, ...$input])->assertRedirect('/casa/roles')
        ->assertCookieMissing(auth()->guard('web')->getRecallerName());
    $this->assertAuthenticatedAs($this->employee);
    $this->get('https://localhost/dashboard')->assertOk();
    if ($factor === 'recovery') {
        expect($this->employee->fresh()->recoveryCodes())->not->toContain('existing-recovery-code');
    }
})->with(['TOTP', 'recovery', 'expired']);

it('issues Dashboard access only on completed account passkey sign-in :dataset', function (string $factor) {
    if ($factor !== 'without MFA') {
        $this->employee->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => encrypt(json_encode(['unused']))])->save();
    }
    $authenticator = new PasskeyAuthenticator($this->employee);
    $response = $this->getJson('https://localhost/passkeys/login/options')->assertOk();
    $options = WebAuthn::fromJson(json_encode($response->json('options')), PublicKeyCredentialRequestOptions::class);
    $assertion = dashboardBrowserCredential($authenticator->assertion($options, origin: 'https://localhost', rpId: 'localhost'));
    $this->postJson('https://localhost/passkeys/login', ['credential' => $assertion, 'remember' => true])->assertOk()
        ->assertCookieMissing(auth()->guard('web')->getRecallerName())->assertSessionMissing('passkey.verification_options');
    if ($factor !== 'without MFA') {
        $this->assertGuest();
        $attempt = session('login.attempt');
        $this->assertDatabaseHas('account_login_attempts', ['id' => $attempt, 'passkey_id' => $authenticator->passkey->id]);
        if ($factor === 'removed passkey') {
            $authenticator->passkey->delete();
            $this->post('https://localhost/two-factor-challenge', ['attempt' => $attempt, 'recovery_code' => 'unused'])->assertRedirectToRoute('login');
            $this->assertGuest();
            expect($this->employee->fresh()->recoveryCodes())->toBe(['unused']);

            return;
        }
        $this->post('https://localhost/two-factor-challenge', ['attempt' => $attempt, 'recovery_code' => 'unused'])
            ->assertRedirectToRoute('teams.index')->assertCookieMissing(auth()->guard('web')->getRecallerName());
    }
    $this->assertAuthenticatedAs($this->employee);
    $this->get('https://localhost/dashboard')->assertOk();
    $this->assertDatabaseEmpty('account_login_attempts');
})->with(['without MFA', 'with MFA', 'removed passkey']);

it('rejects a passkey assertion without a matching session challenge and valid signature', function (string $failure) {
    $authenticator = new PasskeyAuthenticator($this->employee);
    $response = $this->getJson('https://localhost/passkeys/login/options')->assertOk();
    $options = WebAuthn::fromJson(json_encode($response->json('options')), PublicKeyCredentialRequestOptions::class);
    $assertion = dashboardBrowserCredential($authenticator->assertion($options, origin: 'https://localhost', rpId: 'localhost', corruptSignature: $failure === 'signature'));
    if ($failure === 'different tab') {
        $this->getJson('https://localhost/passkeys/login/options')->assertOk();
    } elseif ($failure === 'missing challenge') {
        session()->forget('passkey.verification_options');
    }
    $this->postJson('https://localhost/passkeys/login', ['credential' => $assertion])->assertUnprocessable();
    $this->assertGuest();
    expect($authenticator->passkey->fresh()->credential['counter'])->toBe(0);
})->with(['different tab', 'signature', 'missing challenge']);

it('rate limits passkey options without replacing the last challenge', function () {
    $this->withCookie(config('session.cookie'), session()->getId());
    for ($i = 0; $i < 10; $i++) {
        $this->getJson('https://localhost/passkeys/login/options')->assertOk();
    }
    $options = session('passkey.verification_options');
    $this->getJson('https://localhost/passkeys/login/options')->assertTooManyRequests()
        ->assertSessionHas('passkey.verification_options', $options);
});

it('keeps the MFA rate limit bound to the employee across new password attempts', function () {
    $user = User::factory()->withTwoFactor()->create();
    $input = ['email' => $user->email, 'password' => 'password'];
    $this->post($this->login, $input)->assertRedirectToRoute('two-factor.login');
    $url = 'https://localhost/two-factor-challenge';
    for ($i = 0; $i < 5; $i++) {
        $this->postJson($url, ['attempt' => session('login.attempt'), 'recovery_code' => 'wrong'])->assertUnprocessable();
    }
    $this->post($this->login, $input)->assertRedirectToRoute('two-factor.login');
    $this->postJson($url, ['attempt' => session('login.attempt'), 'recovery_code' => $user->recoveryCodes()[0]])->assertTooManyRequests();
    $this->assertGuest();
});
