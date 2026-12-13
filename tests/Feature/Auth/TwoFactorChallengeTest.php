<?php

use App\Models\User;
use App\Services\DatabaseClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
});

test('two factor challenge redirects to login when not authenticated', function () {
    $response = $this->get(route('two-factor.login'));

    $response->assertRedirect(route('login'));
});

test('two factor challenge can be rendered', function () {
    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->withTwoFactor()->create();

    $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->get(route('two-factor.login'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/two-factor-challenge'),
        );
});

it('rejects pending account authentication after :dataset without consuming the recovery code', function (string $change) {
    $user = User::factory()->withTwoFactor()->create();
    $start = CarbonImmutable::parse('2026-12-12 12:00:00.123456', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturn($start, $change === 'five minutes' ? $start->addMinutes(5) : $start);
    $this->app->instance(DatabaseClock::class, $clock);
    $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertRedirectToRoute('two-factor.login');
    $attempt = session('login.attempt');
    $code = $user->recoveryCodes()[0];
    match ($change) {
        'verification loss' => $user->forceFill(['email_verified_at' => null])->save(),
        'factor replacement' => $user->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP')])->save(),
        'password replacement' => $user->update(['password' => 'new-password']),
        'another attempt' => $attempt = (string) Str::uuid(),
        'five minutes' => null,
    };
    $this->post(route('two-factor.login.store'), ['attempt' => $attempt, 'recovery_code' => $code])->assertRedirectToRoute('login');
    $this->assertGuest();
    expect($user->fresh()->recoveryCodes())->toContain($code);
})->with(['verification loss', 'factor replacement', 'password replacement', 'another attempt', 'five minutes']);

it('consumes the current account attempt and recovery code once after a failed verification', function () {
    $user = User::factory()->withTwoFactor()->create();
    $this->post(route('login'), ['email' => $user->email, 'password' => 'password']);
    $attempt = $this->get(route('two-factor.login'))->assertOk()->inertiaProps('attempt');
    $this->post(route('two-factor.login.store'), ['attempt' => $attempt, 'recovery_code' => 'incorrect'])->assertSessionHasErrors();
    $this->assertGuest();
    $code = $user->recoveryCodes()[0];
    $this->post(route('two-factor.login.store'), ['attempt' => $attempt, 'recovery_code' => $code])->assertRedirectToRoute('teams.index');
    $this->assertAuthenticatedAs($user);
    $this->assertDatabaseEmpty('account_login_attempts');
    expect($user->fresh()->recoveryCodes())->not->toContain($code);
});

it('rolls back recovery code consumption when account verification finishes at expiry', function (array $query) {
    $user = User::factory()->withTwoFactor()->create();
    $start = CarbonImmutable::parse('2026-12-12 12:00:00.123456', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturn($start, $start->addMinutes(5)->subMicrosecond(), $start->addMinutes(5));
    $this->app->instance(DatabaseClock::class, $clock);
    $this->post(route('login', $query), ['email' => $user->email, 'password' => 'password']);
    $code = $user->recoveryCodes()[0];
    $this->post(route('two-factor.login.store'), ['attempt' => session('login.attempt'), 'recovery_code' => $code])
        ->assertConflict()->assertHeader('X-Inertia-Location', route('login', $query))->assertSessionMissing('login');
    $this->assertGuest();
    expect($user->fresh()->recoveryCodes())->toContain($code);
})->with([
    'Settings' => [[]],
    'Dashboard' => [['dashboard' => 1, 'restaurant' => 'casa', 'section' => 'employees']],
]);
