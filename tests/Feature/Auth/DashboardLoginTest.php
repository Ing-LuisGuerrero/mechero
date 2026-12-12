<?php

use App\Actions\Teams\CreateTeam;
use App\Models\DashboardLoginAttempt;
use App\Models\DashboardSession;
use App\Models\User;
use App\Services\DashboardSessions;
use App\Services\DatabaseClock;
use App\Services\PersonalServiceSessions;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    $this->time = CarbonImmutable::parse('2026-12-11 10:00:00.250000', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturnUsing(fn () => $this->time);
    $this->app->instance(DatabaseClock::class, $clock);
    $this->sessions = app(DashboardSessions::class);
    $this->employee = User::factory()->make();
    $this->employee->forceFill([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['existing-recovery-code'])),
    ])->save();
});

it('isolates Service cancellation and refuses completion exactly five minutes after password proof', function () {
    $service = app(PersonalServiceSessions::class);
    $dashboard = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $proof = $service->beginPasswordLogin($this->employee->email, 'password', $dashboard['credential']);
    expect(fn () => $service->cancelLogin($dashboard['attempt_id'], $dashboard['credential']))->toThrow(AuthorizationException::class);
    $this->sessions->cancelLogin($dashboard['attempt_id'], $dashboard['credential']);
    $this->time = $this->time->addMinutes(5);
    expect(fn () => $service->completeLogin($proof['attempt_id'], $proof['credential'], recoveryCode: 'existing-recovery-code'))
        ->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('personal_service_sessions', 0);
    expect($this->employee->fresh()->recoveryCodes())->toBe(['existing-recovery-code']);
});

it('keeps verified primary proof separate from an authenticated Dashboard or account session', function () {
    $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $attempt = DashboardLoginAttempt::query()->sole();

    expect($pending['attempt_id'])->toBe($attempt->id)
        ->and($pending['credential'])->toHaveLength(64)
        ->and($attempt->expires_at->format('H:i:s.u'))->toBe('10:05:00.250000')
        ->and($attempt->toArray())->not->toHaveKeys(['credential_hash', 'security_fingerprint'])
        ->and(json_encode(DB::table('dashboard_login_attempts')->get()))->not->toContain($pending['credential']);
    expect(fn () => $this->sessions->recordActivity($pending['credential']))->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('dashboard_sessions', 0);
    $this->assertGuest('web');
});

it('requires fresh verified-account password proof even when the account guard is already authenticated', function (string $failure) {
    $this->actingAs($this->employee);
    if ($failure === 'unverified account') {
        $this->employee->forceFill(['email_verified_at' => null])->save();
    }
    $email = $failure === 'unknown account' ? 'absent@example.test' : $this->employee->email;
    $password = $failure === 'wrong password' ? 'incorrect' : 'password';

    expect(fn () => $this->sessions->beginPasswordLogin($email, $password))->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('dashboard_login_attempts', 0);
    $this->assertDatabaseCount('dashboard_sessions', 0);
})->with(['unknown account', 'wrong password', 'unverified account']);

it('completes configured MFA with a real TOTP once and starts area clocks at completion', function () {
    $restaurant = app(CreateTeam::class)->handle($this->employee, 'Mechero');
    $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $this->time = $this->time->addMinutes(4);
    $code = (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP');
    $credential = $this->sessions->completeLogin($pending['attempt_id'], $pending['credential'], $code);
    $session = DashboardSession::query()->sole();

    expect($credential)->not->toBe($pending['credential'])
        ->and($session->user_id)->toBe($this->employee->id)
        ->and($session->authenticated_at->format('H:i:s.u'))->toBe('10:04:00.250000')
        ->and($session->idle_expires_at->format('H:i:s.u'))->toBe('10:34:00.250000')
        ->and($session->absolute_expires_at->format('H:i:s.u'))->toBe('22:04:00.250000')
        ->and($this->sessions->withAccess($restaurant, $credential, false, fn (User $actor) => $actor->id))->toBe($this->employee->id);
    expect(fn () => $this->sessions->completeLogin($pending['attempt_id'], $pending['credential'], $code))
        ->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('dashboard_sessions', 1);
    $this->assertGuest('web');
});

it('accepts completion just before five full minutes and rejects it at or after the deadline', function (int $microseconds, bool $allowed) {
    $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $this->time = $this->time->addMicroseconds($microseconds);
    if ($allowed) {
        $credential = $this->sessions->completeLogin($pending['attempt_id'], $pending['credential'], recoveryCode: 'existing-recovery-code');
        $this->sessions->recordActivity($credential);
        expect($this->employee->fresh()->recoveryCodes())->not->toContain('existing-recovery-code');
        $this->assertDatabaseCount('dashboard_sessions', 1);
    } else {
        expect(fn () => $this->sessions->completeLogin($pending['attempt_id'], $pending['credential'], recoveryCode: 'existing-recovery-code'))
            ->toThrow(AuthorizationException::class);
        expect($this->employee->fresh()->recoveryCodes())->toContain('existing-recovery-code');
        $this->assertDatabaseCount('dashboard_sessions', 0);
    }
})->with([[299999999, true], [300000000, false], [300000001, false]]);

it('does not consume proof or extend its deadline after missing or incorrect MFA', function () {
    $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    foreach ([null, 'not-a-valid-code'] as $code) {
        $this->time = $this->time->addMinutes(2);
        expect(fn () => $this->sessions->completeLogin($pending['attempt_id'], $pending['credential'], $code))
            ->toThrow(AuthorizationException::class);
    }
    $attempt = DashboardLoginAttempt::query()->sole();
    expect($attempt->completed_at)->toBeNull()
        ->and($attempt->expires_at->format('H:i:s.u'))->toBe('10:05:00.250000');
    $this->assertDatabaseCount('dashboard_sessions', 0);
    $credential = $this->sessions->completeLogin($pending['attempt_id'], $pending['credential'], recoveryCode: 'existing-recovery-code');
    $this->sessions->recordActivity($credential);
    $this->assertDatabaseCount('dashboard_sessions', 1);
});

it('rejects expired proof after earlier incorrect MFA instead of sliding the five-minute window', function () {
    $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $this->time = $this->time->addMinutes(4);
    expect(fn () => $this->sessions->completeLogin($pending['attempt_id'], $pending['credential'], 'not-a-valid-code'))
        ->toThrow(AuthorizationException::class);
    $this->time = $this->time->addMinute();

    expect(fn () => $this->sessions->completeLogin($pending['attempt_id'], $pending['credential'], recoveryCode: 'existing-recovery-code'))
        ->toThrow(AuthorizationException::class);
    expect($this->employee->fresh()->recoveryCodes())->toContain('existing-recovery-code');
    $this->assertDatabaseCount('dashboard_sessions', 0);
});

it('binds completion to both the pending cookie secret and the reviewed challenge', function () {
    $first = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $other = User::factory()->make();
    $other->save();
    $second = $this->sessions->beginPasswordLogin($other->email, 'password');
    foreach ([$second['credential'], 'invalid-cookie'] as $credential) {
        expect(fn () => $this->sessions->completeLogin($first['attempt_id'], $credential, recoveryCode: 'existing-recovery-code'))
            ->toThrow(AuthorizationException::class);
    }
    $this->assertDatabaseCount('dashboard_sessions', 0);
    $credential = $this->sessions->completeLogin($second['attempt_id'], $second['credential']);
    expect(DashboardSession::query()->sole()->user_id)->toBe($other->id);
    expect(fn () => $this->sessions->completeLogin($first['attempt_id'], $credential, recoveryCode: 'existing-recovery-code'))
        ->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('dashboard_sessions', 1);
});

it('requires new primary proof after an incompatible account security change', function (string $change) {
    $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    match ($change) {
        'password changed' => $this->employee->forceFill(['password' => 'replacement-password'])->save(),
        'email changed' => $this->employee->forceFill(['email' => 'changed@example.test'])->save(),
        'email unverified' => $this->employee->forceFill(['email_verified_at' => null])->save(),
        'MFA disabled' => $this->employee->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save(),
        'MFA replaced' => $this->employee->forceFill(['two_factor_secret' => encrypt('KRUGS4ZANFZSAYJA')])->save(),
        'employee sessions revoked' => $this->sessions->endAllFor($this->employee),
    };

    expect(fn () => $this->sessions->completeLogin($pending['attempt_id'], $pending['credential'], recoveryCode: 'existing-recovery-code'))
        ->toThrow(AuthorizationException::class);
    expect($this->employee->fresh()->recoveryCodes())->toContain('existing-recovery-code');
    $this->assertDatabaseCount('dashboard_sessions', 0);
})->with(['password changed', 'email changed', 'email unverified', 'MFA disabled', 'MFA replaced', 'employee sessions revoked']);

it('checks recovery codes against the current account instead of accepting the codes present at primary verification', function () {
    $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $this->employee->forceFill(['two_factor_recovery_codes' => encrypt(json_encode(['new-recovery-code']))])->save();

    expect(fn () => $this->sessions->completeLogin($pending['attempt_id'], $pending['credential'], recoveryCode: 'existing-recovery-code'))
        ->toThrow(AuthorizationException::class);
    $credential = $this->sessions->completeLogin($pending['attempt_id'], $pending['credential'], recoveryCode: 'new-recovery-code');
    $this->sessions->recordActivity($credential);
    expect($this->employee->fresh()->recoveryCodes())->not->toContain('new-recovery-code');
    $this->assertDatabaseCount('dashboard_sessions', 1);
});

it('rolls back MFA consumption and session issuance when verification reaches the pending deadline', function () {
    $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
    $this->time = $this->time->addMinutes(4);
    // Even a successful recovery ceremony can reach expiry before it finishes.
    Event::listen(RecoveryCodeReplaced::class, function () {
        $this->time = $this->time->addMinute();
    });

    expect(fn () => $this->sessions->completeLogin($pending['attempt_id'], $pending['credential'], recoveryCode: 'existing-recovery-code'))
        ->toThrow(AuthorizationException::class);
    expect(DashboardLoginAttempt::query()->sole()->completed_at)->toBeNull()
        ->and($this->employee->fresh()->recoveryCodes())->toContain('existing-recovery-code');
    $this->assertDatabaseCount('dashboard_sessions', 0);
});
