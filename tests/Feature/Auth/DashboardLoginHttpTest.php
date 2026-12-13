<?php

use App\Models\DashboardLoginAttempt;
use App\Models\DashboardPasskeyChallenge;
use App\Models\DashboardSession;
use App\Models\User;
use App\Services\DashboardSessions;
use App\Services\DatabaseClock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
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
    $this->employee = User::factory()->make();
    $this->employee->save();
    $this->sessions = app(DashboardSessions::class);
    $this->withCredentials()->withSession(['_token' => str_repeat('c', 40)])->withHeaders([
        'Origin' => 'https://localhost', 'X-CSRF-TOKEN' => str_repeat('c', 40), 'Sec-Fetch-Site' => 'same-origin',
    ]);
});

it('checks Dashboard time without renewal and only accepts activity before expiry', function () {
    $credential = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
    $picker = $this->withCookie('__Host-mechero_dashboard', $credential)->get('https://localhost/dashboard');
    $this->withHeaders(['X-Dashboard-Session' => $picker->inertiaProps('dashboardSession'), 'X-Dashboard-Revision' => $picker->inertiaProps('dashboardRevision')]);
    $url = 'https://localhost/dashboard-auth/session';
    $this->time = $this->time->addMinutes(29);
    $this->getJson($url)->assertExactJson(['remaining_ms' => 60000])->assertHeader('Cache-Control', 'no-store, private');
    $this->time = $this->time->addSeconds(59);
    $this->getJson($url)->assertExactJson(['remaining_ms' => 1000]);
    $this->postJson($url)->assertExactJson(['remaining_ms' => 1800000]);
    $this->time = $this->time->addMinutes(30);
    $this->postJson($url)->assertForbidden();
    $this->getJson($url)->assertForbidden();
    expect(DashboardSession::query()->sole()->idle_expires_at->equalTo($this->time))->toBeTrue();
});

it('ends only the presented Dashboard session and rejects retained cookies without signing out the account', function () {
    $phone = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
    $browser = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
    $this->actingAs($this->employee, 'web')->withCookie('__Host-mechero_dashboard', $browser);
    $this->withHeader('X-Dashboard-Session', $this->get('https://localhost/dashboard')->inertiaProps('dashboardSession'));
    $url = 'https://localhost/dashboard-auth/session';
    $this->deleteJson($url)->assertNoContent()->assertCookieExpired('__Host-mechero_dashboard')->assertHeader('Cache-Control', 'no-store, private');
    $this->postJson($url)->assertForbidden();
    $this->assertAuthenticatedAs($this->employee, 'web');
    expect($this->sessions->authenticatedUser($phone)->id)->toBe($this->employee->id);
});

it('does not renew or sign out a replacement Dashboard session from an old tab', function () {
    $old = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
    $binding = $this->withCookie('__Host-mechero_dashboard', $old)->get('https://localhost/dashboard')->inertiaProps('dashboardSession');
    $replacement = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
    $this->withCookie('__Host-mechero_dashboard', $replacement)->withHeader('X-Dashboard-Session', $binding);
    $this->time = $this->time->addMinutes(5);
    $url = 'https://localhost/dashboard-auth/session';
    $this->getJson($url)->assertConflict();
    $this->postJson($url)->assertConflict();
    $this->deleteJson($url)->assertConflict()->assertCookieMissing('__Host-mechero_dashboard');
    expect($this->sessions->remainingMilliseconds($replacement))->toBe(1500000);
});

it('requires both same origin and CSRF for Dashboard activity and sign-out', function () {
    $credential = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
    $binding = $this->withCookie('__Host-mechero_dashboard', $credential)->get('https://localhost/dashboard')->inertiaProps('dashboardSession');
    $this->withHeader('X-Dashboard-Session', $binding);
    foreach (['POST', 'DELETE'] as $method) {
        $this->json($method, 'https://localhost/dashboard-auth/session', [], ['Origin' => 'https://other.test'])->assertForbidden();
        $this->json($method, 'https://localhost/dashboard-auth/session', [], ['X-CSRF-TOKEN' => 'wrong'])->assertStatus(419);
    }
    expect($this->sessions->authenticatedUser($credential)->id)->toBe($this->employee->id);
});

it('bootstraps only CSRF state without sharing account or restaurant payloads', function () {
    $this->actingAs($this->employee, 'web');
    $this->get('https://localhost/dashboard-auth')->assertOk()
        ->assertExactJson(['csrf_token' => str_repeat('c', 40)])->assertHeader('Cache-Control', 'no-store, private');
    $this->assertDatabaseCount('dashboard_login_attempts', 0);
    $this->assertDatabaseCount('dashboard_sessions', 0);
});

it('renders the independent sign-in page without account identity or restaurant shared props', function () {
    $this->actingAs($this->employee, 'web');
    $this->get('https://localhost/dashboard-login')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/dashboard-login')
            ->missing('auth')->missing('teams')->missing('currentTeam')->missing('errors'));
    $this->assertDatabaseCount('dashboard_login_attempts', 0);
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
    'Dashboard sign-in' => '/dashboard-login?restaurant=casa',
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
    $this->get('http://localhost/dashboard-auth')->assertBadRequest()->assertJsonStructure(['message'])->assertHeaderMissing('X-Inertia');
    $this->getJson('http://localhost/service')->assertBadRequest()->assertJsonStructure(['message'])->assertHeaderMissing('X-Inertia');
});

it('cancels matching primary proof without ending existing area or account authentication', function () {
    $old = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
    $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $this->actingAs($this->employee, 'web')->withCookie('__Host-mechero_dashboard', $old)
        ->withCookie('__Host-mechero_dashboard_pending', $pending['credential']);
    $this->deleteJson('https://localhost/dashboard-auth/pending', ['attempt_id' => $pending['attempt_id']])
        ->assertNoContent()->assertCookieExpired('__Host-mechero_dashboard_pending')->assertCookieMissing('__Host-mechero_dashboard')
        ->assertHeader('Cache-Control', 'no-store, private');
    // Retaining the original cookie cannot undo server-side cancellation.
    $this->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $pending['attempt_id']])->assertConflict();
    expect($this->sessions->authenticatedUser($old)->id)->toBe($this->employee->id);
    $this->assertAuthenticatedAs($this->employee, 'web');
    $this->assertDatabaseCount('dashboard_sessions', 1);
});

it('cancels a passkey challenge so a retained secret and valid signature cannot produce primary proof', function () {
    $authenticator = new PasskeyAuthenticator($this->employee);
    $challenge = $this->sessions->challengePasskeyLogin();
    $assertion = dashboardBrowserCredential($authenticator->assertion($challenge['options'], origin: 'https://localhost', rpId: 'localhost'));
    $this->withCookie('__Host-mechero_dashboard_passkey', $challenge['credential'])
        ->deleteJson('https://localhost/dashboard-auth/passkey-challenge', ['challenge_id' => $challenge['challenge_id']])
        ->assertNoContent()->assertCookieExpired('__Host-mechero_dashboard_passkey')->assertCookieMissing('__Host-mechero_dashboard_pending');
    $this->postJson('https://localhost/dashboard-auth/passkey', ['challenge_id' => $challenge['challenge_id'], 'credential' => $assertion])->assertConflict();
    expect($authenticator->passkey->fresh()->credential['counter'])->toBe(0);
    $this->assertDatabaseCount('dashboard_login_attempts', 0);
    $this->assertDatabaseCount('dashboard_sessions', 0);
});

it('rejects stale-tab cancellation without consuming or clearing newer proof', function (string $purpose) {
    $passkey = $purpose === 'passkey-challenge';
    $older = $passkey ? $this->sessions->challengePasskeyLogin() : $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $newer = $passkey ? $this->sessions->challengePasskeyLogin() : $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $field = $passkey ? 'challenge_id' : 'attempt_id';
    $cookie = $passkey ? '__Host-mechero_dashboard_passkey' : '__Host-mechero_dashboard_pending';
    $this->withCookie($cookie, $newer['credential'])
        ->deleteJson('https://localhost/dashboard-auth/'.$purpose, [$field => $older[$field]])
        ->assertConflict()->assertCookieMissing($cookie);
    $model = $passkey ? DashboardPasskeyChallenge::class : DashboardLoginAttempt::class;
    expect($model::query()->findOrFail($newer[$field])->completed_at)->toBeNull();
    $this->deleteJson('https://localhost/dashboard-auth/'.$purpose, [$field => $newer[$field]])
        ->assertNoContent()->assertCookieExpired($cookie);
})->with(['pending', 'passkey-challenge']);

it('consumes both replaced proof types atomically when starting a new primary ceremony', function (string $method) {
    $oldPending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $oldChallenge = $this->sessions->challengePasskeyLogin();
    $other = User::factory()->create();
    $response = $this->withCookie('__Host-mechero_dashboard_pending', $oldPending['credential'])
        ->withCookie('__Host-mechero_dashboard_passkey', $oldChallenge['credential'])
        ->postJson('https://localhost/dashboard-auth/'.$method, ['email' => $other->email, 'password' => 'password'])->assertOk();
    expect(DashboardLoginAttempt::query()->findOrFail($oldPending['attempt_id'])->completed_at)->not->toBeNull()
        ->and(DashboardPasskeyChallenge::query()->findOrFail($oldChallenge['challenge_id'])->completed_at)->not->toBeNull();
    if ($method === 'password') {
        $response->assertCookieExpired('__Host-mechero_dashboard_passkey');
        $this->withCookie('__Host-mechero_dashboard_pending', $response->getCookie('__Host-mechero_dashboard_pending')->getValue());
        $completed = $this->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $response->json('attempt_id')])->assertNoContent();
        expect($this->sessions->authenticatedUser($completed->getCookie('__Host-mechero_dashboard')->getValue())->id)->toBe($other->id);
    } else {
        $response->assertCookieExpired('__Host-mechero_dashboard_pending');
    }
    $this->withCookie('__Host-mechero_dashboard_pending', $oldPending['credential'])
        ->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $oldPending['attempt_id']])->assertConflict();
})->with(['password', 'passkey-challenge']);

it('preserves earlier proof when replacement authentication fails or issuance rolls back', function (string $failure) {
    $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    if ($failure === 'invalid password') {
        $this->withCookie('__Host-mechero_dashboard_pending', $pending['credential'])
            ->postJson('https://localhost/dashboard-auth/password', ['email' => $this->employee->email, 'password' => 'wrong'])
            ->assertUnprocessable()->assertCookieMissing('__Host-mechero_dashboard_pending');
    } else {
        DashboardLoginAttempt::creating(fn () => throw new RuntimeException('Issuance failed.'));
        try {
            expect(fn () => $this->sessions->beginPasswordLogin($this->employee->email, 'password', $pending['credential']))->toThrow(RuntimeException::class, 'Issuance failed.');
        } finally {
            DashboardLoginAttempt::flushEventListeners();
        }
    }
    $credential = $this->sessions->completeLogin($pending['attempt_id'], $pending['credential']);
    expect($this->sessions->authenticatedUser($credential)->id)->toBe($this->employee->id);
})->with(['invalid password', 'failed issuance']);

it('stages password login in an encrypted host-only pending cookie without granting either login', function () {
    app('cookie')->setDefaultPathAndDomain('/account', '.example.test', false, 'strict');
    $response = $this->postJson('https://localhost/dashboard-auth/password', ['email' => $this->employee->email, 'password' => 'password'])
        ->assertOk()->assertExactJson(['attempt_id' => DashboardLoginAttempt::query()->sole()->id, 'requires_mfa' => false])
        ->assertHeader('Cache-Control', 'no-store, private')->assertCookieMissing('__Host-mechero_dashboard');
    $pending = $response->getCookie('__Host-mechero_dashboard_pending');
    $wire = $response->getCookie('__Host-mechero_dashboard_pending', decrypt: false);
    expect($pending->getValue())->toMatch('/\A[a-f0-9]{64}\z/')
        ->and($wire->getValue())->not->toBe($pending->getValue())
        ->and($wire->isSecure())->toBeTrue()->and($wire->isHttpOnly())->toBeTrue()
        ->and($wire->getPath())->toBe('/')->and($wire->getDomain())->toBeNull()
        ->and($wire->getSameSite())->toBe('lax')->and($wire->getExpiresTime())->toBe(0)
        ->and($response->getContent())->not->toContain($pending->getValue());
    $this->assertGuest('web');
    $this->assertDatabaseCount('dashboard_sessions', 0);
});

it('completes MFA-free login with the matching encrypted cookie once without changing account authentication', function () {
    $account = User::factory()->create();
    $this->actingAs($account, 'web');
    $pending = $this->postJson('https://localhost/dashboard-auth/password', ['email' => $this->employee->email, 'password' => 'password'])->assertOk();
    $this->withUnencryptedCookie('__Host-mechero_dashboard_pending', $pending->getCookie('__Host-mechero_dashboard_pending', decrypt: false)->getValue());
    $response = $this->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $pending->json('attempt_id')])
        ->assertNoContent()->assertCookieExpired('__Host-mechero_dashboard_pending')->assertHeader('Cache-Control', 'no-store, private');
    $credential = $response->getCookie('__Host-mechero_dashboard')->getValue();
    expect($this->sessions->authenticatedUser($credential)->id)->toBe($this->employee->id);
    $this->assertAuthenticatedAs($account, 'web');
    $this->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $pending->json('attempt_id')])->assertConflict();
    $this->assertDatabaseCount('dashboard_sessions', 1);
});

it('requires fresh password proof despite an existing account login and never flashes submitted secrets', function (string $failure) {
    $this->actingAs($this->employee, 'web');
    if ($failure === 'unverified email') {
        $this->employee->forceFill(['email_verified_at' => null])->save();
    }
    $this->post('https://localhost/dashboard-auth/password', [
        'email' => $failure === 'unknown email' ? 'absent@example.test' : $this->employee->email,
        'password' => $failure === 'wrong password' ? 'incorrect' : 'password',
    ])->assertUnprocessable()->assertJsonValidationErrors('email')
        ->assertHeader('Cache-Control', 'no-store, private')->assertSessionMissing('_old_input')
        ->assertCookieMissing('__Host-mechero_dashboard_pending');
    $this->assertDatabaseCount('dashboard_login_attempts', 0);
})->with(['wrong password', 'unknown email', 'unverified email']);

it('requires both a same-origin request and a valid Laravel CSRF token before creating proof', function (array $headers, int $status) {
    $this->withHeaders($headers)->postJson('https://localhost/dashboard-auth/password', ['email' => $this->employee->email, 'password' => 'password'])
        ->assertStatus($status)->assertHeader('Cache-Control', 'no-store, private')->assertCookieMissing('__Host-mechero_dashboard_pending');
    $this->assertDatabaseCount('dashboard_login_attempts', 0);
})->with([
    'missing origin' => [['Origin' => ''], 403],
    'foreign origin with a valid token' => [['Origin' => 'https://another.test'], 403],
    'same-site is not same-origin' => [['Sec-Fetch-Site' => 'same-site'], 403],
    'missing token despite same-origin fetch metadata' => [['X-CSRF-TOKEN' => ''], 419],
    'wrong token despite same-origin fetch metadata' => [['X-CSRF-TOKEN' => 'wrong'], 419],
]);

it('allows Dashboard sign-in over HTTP only in local development or an opted-in test', function (string $environment, bool $enabled, int $status) {
    $this->app['env'] = $environment;
    config(['auth.guards.dashboard.allow_insecure_cookies' => $enabled]);
    $response = $this->withHeaders(['Origin' => 'http://localhost'])->postJson('http://localhost/dashboard-auth/password', [
        'email' => $this->employee->email, 'password' => 'password',
    ])->assertStatus($status)->assertHeader('Cache-Control', 'no-store, private');
    $this->assertDatabaseCount('dashboard_login_attempts', $status === 200 ? 1 : 0);
    if ($status === 200) {
        $response->assertCookie('mechero_dashboard_pending_local')->assertCookieMissing('__Host-mechero_dashboard_pending');
    }
})->with([['testing', false, 400], ['testing', true, 200], ['local', false, 200], ['staging', true, 400], ['production', true, 400]]);

it('does not complete a pending attempt with another purpose, a tampered cookie, or body bearer input', function (string $failure) {
    $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    match ($failure) {
        'session cookie' => $this->withCookie('__Host-mechero_dashboard', $pending['credential']),
        'challenge cookie' => $this->withCookie('__Host-mechero_dashboard_passkey', $pending['credential']),
        'tampered cookie' => $this->withUnencryptedCookie('__Host-mechero_dashboard_pending', 'tampered'),
        'no cookie' => null,
    };
    $this->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $pending['attempt_id'], 'credential' => $pending['credential']])
        ->assertConflict()->assertCookieMissing('__Host-mechero_dashboard');
    $this->assertDatabaseCount('dashboard_sessions', 0);
})->with(['session cookie', 'challenge cookie', 'tampered cookie', 'no cookie']);

it("rejects an older tab's attempt ID without consuming or clearing the newer actor's pending cookie", function () {
    $older = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $other = User::factory()->create();
    $newer = $this->postJson('https://localhost/dashboard-auth/password', ['email' => $other->email, 'password' => 'password'])->assertOk();
    $this->withCookie('__Host-mechero_dashboard_pending', $newer->getCookie('__Host-mechero_dashboard_pending')->getValue());
    $this->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $older['attempt_id']])
        ->assertConflict()->assertCookieMissing('__Host-mechero_dashboard_pending')->assertCookieMissing('__Host-mechero_dashboard');
    $response = $this->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $newer->json('attempt_id')])->assertNoContent();
    expect($this->sessions->authenticatedUser($response->getCookie('__Host-mechero_dashboard')->getValue())->id)->toBe($other->id);
});

it('keeps failed MFA retryable without sliding its deadline and accepts the configured factor', function (string $factor) {
    $this->employee->forceFill([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['existing-recovery-code'])),
    ])->save();
    $pending = $this->postJson('https://localhost/dashboard-auth/password', ['email' => $this->employee->email, 'password' => 'password'])
        ->assertOk()->assertJsonPath('requires_mfa', true);
    $this->withCookie('__Host-mechero_dashboard_pending', $pending->getCookie('__Host-mechero_dashboard_pending')->getValue());
    $this->time = $this->time->addMinutes(4);
    $this->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $pending->json('attempt_id')])
        ->assertUnprocessable()->assertCookieMissing('__Host-mechero_dashboard_pending');
    $this->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $pending->json('attempt_id'), 'recovery_code' => 'invalid'])
        ->assertUnprocessable();
    expect(DashboardLoginAttempt::query()->sole()->expires_at->format('H:i:s.u'))->toBe('10:05:00.250000');
    $input = $factor === 'TOTP' ? ['code' => (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP')] : ['recovery_code' => 'existing-recovery-code'];
    $this->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $pending->json('attempt_id'), ...$input])->assertNoContent();
    expect(DashboardSession::query()->sole()->authenticated_at->format('H:i:s.u'))->toBe('10:04:00.250000');
    if ($factor === 'recovery') {
        expect($this->employee->fresh()->recoveryCodes())->not->toContain('existing-recovery-code');
    }
})->with(['TOTP', 'recovery']);

it('rejects expired or security-revoked primary proof without replacing the existing Dashboard session', function (string $failure) {
    $previous = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
    $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    if ($failure === 'expiry') {
        $this->time = $this->time->addMinutes(5);
    } else {
        $this->employee->forceFill(['password' => 'different-password'])->save();
    }
    $this->withCookie('__Host-mechero_dashboard', $previous)->withCookie('__Host-mechero_dashboard_pending', $pending['credential'])
        ->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $pending['attempt_id']])
        ->assertConflict()->assertCookieMissing('__Host-mechero_dashboard');
    expect(DashboardSession::query()->sole()->ended_at)->toBeNull();
    $this->assertDatabaseCount('dashboard_sessions', 1);
})->with(['expiry', 'security change']);

it('rotates only the presented Dashboard session on successful completion and preserves other devices and account login', function () {
    $oldActor = User::factory()->create();
    $account = User::factory()->create();
    $old = $this->sessions->authenticateWithPassword($oldActor->email, 'password');
    $phone = $this->sessions->authenticateWithPassword($oldActor->email, 'password');
    $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $this->actingAs($account, 'web')->withCookie('__Host-mechero_dashboard', $old)
        ->withCookie('__Host-mechero_dashboard_pending', $pending['credential'])
        ->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $pending['attempt_id']])->assertNoContent();
    expect(fn () => $this->sessions->authenticatedUser($old))->toThrow(AuthorizationException::class);
    expect($this->sessions->authenticatedUser($phone)->id)->toBe($oldActor->id);
    $this->assertAuthenticatedAs($account, 'web');
});

it('keeps account passkey sign-in independent of Dashboard :dataset', function (bool $mfa) {
    if ($mfa) {
        $this->employee->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => encrypt(json_encode(['unused']))])->save();
    }
    $authenticator = new PasskeyAuthenticator($this->employee);
    $response = $this->getJson('https://localhost/passkeys/login/options')->assertOk();
    $options = WebAuthn::fromJson(json_encode($response->json('options')), PublicKeyCredentialRequestOptions::class);
    $assertion = dashboardBrowserCredential($authenticator->assertion($options, origin: 'https://localhost', rpId: 'localhost'));
    $response = $this->postJson('https://localhost/passkeys/login', ['credential' => $assertion, 'remember' => true])->assertOk();
    $this->assertDatabaseEmpty('dashboard_sessions');
    if (! $mfa) {
        $this->assertAuthenticatedAs($this->employee);
        $this->assertDatabaseEmpty('account_login_attempts');

        return;
    }
    $response->assertCookieMissing(auth()->guard('web')->getRecallerName());
    $this->assertGuest();
    $attempt = session('login.attempt');
    $this->assertDatabaseHas('account_login_attempts', ['id' => $attempt, 'passkey_id' => $authenticator->passkey->id]);
    $authenticator->passkey->delete();
    $this->post('https://localhost/two-factor-challenge', ['attempt' => $attempt, 'recovery_code' => 'unused'])->assertRedirectToRoute('login');
    $this->assertGuest();
    expect($this->employee->fresh()->recoveryCodes())->toBe(['unused']);
})->with(['without MFA' => false, 'when the passkey is removed before MFA' => true]);

it('verifies browser-format passkey assertions through the pinned parser without logging into the account guard', function () {
    $authenticator = new PasskeyAuthenticator($this->employee);
    $response = $this->postJson('https://localhost/dashboard-auth/passkey-challenge')->assertOk()
        ->assertJsonStructure(['challenge_id', 'options' => ['challenge', 'rpId']])
        ->assertCookieMissing('__Host-mechero_dashboard')->assertCookieExpired('__Host-mechero_dashboard_pending');
    $secret = $response->getCookie('__Host-mechero_dashboard_passkey')->getValue();
    expect($response->getContent())->not->toContain($secret);
    $options = WebAuthn::fromJson(json_encode($response->json('options')), PublicKeyCredentialRequestOptions::class);
    $assertion = dashboardBrowserCredential($authenticator->assertion($options, origin: 'https://localhost', rpId: 'localhost'));
    $this->withCookie('__Host-mechero_dashboard_passkey', $secret);
    $pending = $this->postJson('https://localhost/dashboard-auth/passkey', ['challenge_id' => $response->json('challenge_id'), 'credential' => $assertion])
        ->assertOk()->assertJsonPath('requires_mfa', false)->assertCookieExpired('__Host-mechero_dashboard_passkey');
    $this->assertGuest('web');
    $this->assertDatabaseCount('dashboard_sessions', 0);
    $this->withCookie('__Host-mechero_dashboard_pending', $pending->getCookie('__Host-mechero_dashboard_pending')->getValue())
        ->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $pending->json('attempt_id')])->assertNoContent();
    $this->postJson('https://localhost/dashboard-auth/passkey', ['challenge_id' => $response->json('challenge_id'), 'credential' => $assertion])->assertConflict();
});

it('rejects a passkey assertion when its protected challenge binding or cryptographic proof is invalid', function (string $failure) {
    $authenticator = new PasskeyAuthenticator($this->employee);
    $challenge = $this->sessions->challengePasskeyLogin();
    $secret = $challenge['credential'];
    $id = $challenge['challenge_id'];
    if ($failure === 'different tab') {
        $secret = $this->sessions->challengePasskeyLogin()['credential'];
    } elseif ($failure === 'expiry') {
        $this->time = $this->time->addMinute();
    }
    $assertion = dashboardBrowserCredential($authenticator->assertion($challenge['options'], origin: 'https://localhost', rpId: 'localhost', corruptSignature: $failure === 'signature'));
    if ($failure !== 'no cookie') {
        $this->withCookie('__Host-mechero_dashboard_passkey', $secret);
    }
    $this->postJson('https://localhost/dashboard-auth/passkey', ['challenge_id' => $id, 'credential' => $assertion])
        ->assertStatus($failure === 'signature' ? 422 : 409)->assertCookieMissing('__Host-mechero_dashboard_pending')->assertHeader('Cache-Control', 'no-store, private');
    $this->assertDatabaseCount('dashboard_login_attempts', 0);
    expect($authenticator->passkey->fresh()->credential['counter'])->toBe(0);
})->with(['different tab', 'expiry', 'signature', 'no cookie']);

it('rate limits fresh primary attempts and returns uncached JSON rather than redirecting with old input', function () {
    for ($i = 0; $i < 5; $i++) {
        $this->post('https://localhost/dashboard-auth/password', ['email' => $this->employee->email, 'password' => 'wrong'])->assertUnprocessable();
    }
    $this->post('https://localhost/dashboard-auth/password', ['email' => $this->employee->email, 'password' => 'password'])
        ->assertTooManyRequests()->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Content-Type', 'application/json');
    $this->assertDatabaseCount('dashboard_login_attempts', 0);
});

it('rate limits passkey challenge creation without allowing a throttled request to create more records', function () {
    for ($i = 0; $i < 10; $i++) {
        $this->postJson('https://localhost/dashboard-auth/passkey-challenge')->assertOk();
    }
    $this->postJson('https://localhost/dashboard-auth/passkey-challenge')->assertTooManyRequests()
        ->assertHeader('Cache-Control', 'no-store, private')->assertCookieMissing('__Host-mechero_dashboard_passkey');
    $this->assertDatabaseCount('dashboard_passkey_challenges', 10);
});

it('keeps the MFA rate budget bound to the proven actor across newly created pending attempts', function () {
    $this->employee->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
    for ($i = 0; $i < 5; $i++) {
        $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
        $this->withCookie('__Host-mechero_dashboard_pending', $pending['credential'])
            ->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $pending['attempt_id'], 'recovery_code' => 'wrong'])->assertUnprocessable();
    }
    $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $this->withCookie('__Host-mechero_dashboard_pending', $pending['credential'])
        ->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $pending['attempt_id'], 'code' => (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP')])
        ->assertTooManyRequests()->assertHeader('Cache-Control', 'no-store, private');
    $this->assertDatabaseCount('dashboard_sessions', 0);
    $other = User::factory()->create();
    $pending = $this->sessions->beginPasswordLogin($other->email, 'password');
    $response = $this->withCookie('__Host-mechero_dashboard_pending', $pending['credential'])
        ->postJson('https://localhost/dashboard-auth/complete', ['attempt_id' => $pending['attempt_id']])->assertNoContent();
    expect($this->sessions->authenticatedUser($response->getCookie('__Host-mechero_dashboard')->getValue())->id)->toBe($other->id);
});
