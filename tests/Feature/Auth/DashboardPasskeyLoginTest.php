<?php

use App\Models\DashboardLoginAttempt;
use App\Models\DashboardPasskeyChallenge;
use App\Models\DashboardSession;
use App\Models\User;
use App\Services\DashboardSessions;
use App\Services\DatabaseClock;
use App\Services\PersonalServiceSessions;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\PasskeyAuthenticator;

beforeEach(function () {
    config([
        'passkeys.relying_party_id' => 'mechero.test',
        'passkeys.allowed_origins' => ['https://mechero.test'],
        'passkeys.timeout' => 60000,
    ]);
    $this->time = CarbonImmutable::parse('2026-12-11 10:00:00.250000', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturnUsing(fn () => $this->time);
    $this->app->instance(DatabaseClock::class, $clock);
    $this->sessions = app(DashboardSessions::class);
    $this->employee = User::factory()->make();
    $this->employee->save();
    $this->authenticator = new PasskeyAuthenticator($this->employee);
});

it('keeps Service passkey challenges and pending MFA unusable in Dashboard', function () {
    $this->employee->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['once']))])->save();
    $service = app(PersonalServiceSessions::class);
    $challenge = $service->challengePasskeyLogin();
    $assertion = $this->authenticator->assertion($challenge['options']);
    expect(fn () => $this->sessions->beginPasskeyLogin($challenge['challenge_id'], $challenge['credential'], $assertion))
        ->toThrow(AuthorizationException::class);
    $proof = $service->beginPasskeyLogin($challenge['challenge_id'], $challenge['credential'], $assertion);
    expect($proof['requires_mfa'])->toBeTrue();
    expect(fn () => $this->sessions->completeLogin($proof['attempt_id'], $proof['credential'], recoveryCode: 'once'))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $service->completeLogin($proof['attempt_id'], $proof['credential']))->toThrow(AuthorizationException::class);
    $credential = $service->completeLogin($proof['attempt_id'], $proof['credential'], recoveryCode: 'once');
    expect($service->authenticatedUser($credential)->id)->toBe($this->employee->id);
    $this->assertDatabaseCount('dashboard_sessions', 0);
    $this->assertGuest();
});

it('verifies a signed passkey assertion without authenticating the account or Dashboard before completion', function () {
    $challenge = $this->sessions->challengePasskeyLogin();
    $record = DashboardPasskeyChallenge::query()->sole();
    expect($challenge['credential'])->toHaveLength(64)
        ->and($record->expires_at->format('H:i:s.u'))->toBe('10:01:00.250000')
        ->and($record->toArray())->not->toHaveKeys(['credential_hash', 'options'])
        ->and(json_encode(DB::table('dashboard_passkey_challenges')->get()))->not->toContain($challenge['credential']);
    $this->time = $this->time->addSeconds(40);
    $assertion = $this->authenticator->assertion($challenge['options']);
    $pending = $this->sessions->beginPasskeyLogin($challenge['challenge_id'], $challenge['credential'], $assertion);

    expect($pending['credential'])->not->toBe($challenge['credential'])
        ->and(DashboardLoginAttempt::query()->sole()->expires_at->format('H:i:s.u'))->toBe('10:05:40.250000')
        ->and($this->authenticator->passkey->fresh()->credential['counter'])->toBe(1);
    expect(fn () => $this->sessions->recordActivity($pending['credential']))->toThrow(AuthorizationException::class);
    $this->assertGuest('web');
    $this->assertDatabaseCount('dashboard_sessions', 0);
    $credential = $this->sessions->completeLogin($pending['attempt_id'], $pending['credential']);
    $this->sessions->recordActivity($credential);
    expect(DashboardSession::query()->sole()->user_id)->toBe($this->employee->id);
    $this->assertGuest('web');
});

it('requires configured MFA after passkey user verification and preserves an unrelated account login', function () {
    $this->employee->forceFill([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $accountUser = User::factory()->make();
    $accountUser->save();
    $this->actingAs($accountUser);
    $challenge = $this->sessions->challengePasskeyLogin();
    $pending = $this->sessions->beginPasskeyLogin($challenge['challenge_id'], $challenge['credential'], $this->authenticator->assertion($challenge['options']));

    expect(fn () => $this->sessions->completeLogin($pending['attempt_id'], $pending['credential']))->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('dashboard_sessions', 0);
    $code = (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP');
    $this->sessions->completeLogin($pending['attempt_id'], $pending['credential'], $code);
    expect(DashboardSession::query()->sole()->user_id)->toBe($this->employee->id);
    $this->assertAuthenticatedAs($accountUser, 'web');
});

it('rejects invalid WebAuthn proof without consuming the challenge or advancing its passkey', function (string $failure) {
    $challenge = $this->sessions->challengePasskeyLogin();
    $assertion = match ($failure) {
        'challenge' => $this->authenticator->assertion($challenge['options'], challenge: random_bytes(32)),
        'origin' => $this->authenticator->assertion($challenge['options'], origin: 'https://another.test'),
        'relying party' => $this->authenticator->assertion($challenge['options'], rpId: 'another.test'),
        'user verification' => $this->authenticator->assertion($challenge['options'], userVerified: false),
        'signature' => $this->authenticator->assertion($challenge['options'], corruptSignature: true),
    };
    expect(fn () => $this->sessions->beginPasskeyLogin($challenge['challenge_id'], $challenge['credential'], $assertion))
        ->toThrow(InvalidPasskeyException::class);
    expect($this->authenticator->passkey->fresh()->credential['counter'])->toBe(0)
        ->and(DashboardPasskeyChallenge::query()->sole()->completed_at)->toBeNull();
    $this->assertDatabaseCount('dashboard_login_attempts', 0);
    $this->assertDatabaseCount('dashboard_sessions', 0);
})->with(['challenge', 'origin', 'relying party', 'user verification', 'signature']);

it('rejects an assertion when the challenge secret belongs to another browser attempt', function () {
    $challenge = $this->sessions->challengePasskeyLogin();
    $other = $this->sessions->challengePasskeyLogin();
    $assertion = $this->authenticator->assertion($challenge['options']);

    expect(fn () => $this->sessions->beginPasskeyLogin($challenge['challenge_id'], $other['credential'], $assertion))
        ->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('dashboard_login_attempts', 0);
    expect($this->authenticator->passkey->fresh()->credential['counter'])->toBe(0);
});

it('consumes a passkey challenge once even before its configured MFA challenge is completed', function () {
    $challenge = $this->sessions->challengePasskeyLogin();
    $assertion = $this->authenticator->assertion($challenge['options']);
    $this->sessions->beginPasskeyLogin($challenge['challenge_id'], $challenge['credential'], $assertion);

    expect(fn () => $this->sessions->beginPasskeyLogin($challenge['challenge_id'], $challenge['credential'], $assertion))
        ->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('dashboard_login_attempts', 1);
    $this->assertDatabaseCount('dashboard_sessions', 0);
});

it('enforces the separate WebAuthn deadline before granting a new five-minute pending-MFA window', function (int $microseconds, bool $allowed) {
    config(['passkeys.timeout' => 45000]);
    $challenge = $this->sessions->challengePasskeyLogin();
    $assertion = $this->authenticator->assertion($challenge['options']);
    $this->time = $this->time->addMicroseconds($microseconds);
    if ($allowed) {
        $pending = $this->sessions->beginPasskeyLogin($challenge['challenge_id'], $challenge['credential'], $assertion);
        $this->time = $this->time->addMinutes(5);
        expect(fn () => $this->sessions->completeLogin($pending['attempt_id'], $pending['credential']))->toThrow(AuthorizationException::class);
    } else {
        expect(fn () => $this->sessions->beginPasskeyLogin($challenge['challenge_id'], $challenge['credential'], $assertion))
            ->toThrow(AuthorizationException::class);
        $this->assertDatabaseCount('dashboard_login_attempts', 0);
    }
    $this->assertDatabaseCount('dashboard_sessions', 0);
})->with([[44999999, true], [45000000, false], [45000001, false]]);

it('requires a currently verified account and a still-registered passkey', function (string $failure) {
    $challenge = $this->sessions->challengePasskeyLogin();
    $assertion = $this->authenticator->assertion($challenge['options']);
    if ($failure === 'unverified account') {
        $this->employee->forceFill(['email_verified_at' => null])->save();
        expect(fn () => $this->sessions->beginPasskeyLogin($challenge['challenge_id'], $challenge['credential'], $assertion))
            ->toThrow(AuthorizationException::class);
    } else {
        $this->authenticator->passkey->delete();
        expect(fn () => $this->sessions->beginPasskeyLogin($challenge['challenge_id'], $challenge['credential'], $assertion))
            ->toThrow(InvalidPasskeyException::class);
    }
    $this->assertDatabaseCount('dashboard_login_attempts', 0);
})->with(['unverified account', 'removed passkey']);

it('cannot finish pending authentication after the verified passkey is removed or account sessions are revoked', function (string $change) {
    $challenge = $this->sessions->challengePasskeyLogin();
    $pending = $this->sessions->beginPasskeyLogin($challenge['challenge_id'], $challenge['credential'], $this->authenticator->assertion($challenge['options']));
    if ($change === 'passkey removed') {
        $this->authenticator->passkey->delete();
    } else {
        $this->sessions->endAllFor($this->employee);
    }
    expect(fn () => $this->sessions->completeLogin($pending['attempt_id'], $pending['credential']))->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('dashboard_sessions', 0);
})->with(['passkey removed', 'employee sessions revoked']);

it('rolls back passkey counter changes when verification finishes at the WebAuthn deadline', function () {
    $challenge = $this->sessions->challengePasskeyLogin();
    Event::listen(PasskeyVerified::class, function () {
        $this->time = $this->time->addMinute();
    });

    expect(fn () => $this->sessions->beginPasskeyLogin($challenge['challenge_id'], $challenge['credential'], $this->authenticator->assertion($challenge['options'])))
        ->toThrow(AuthorizationException::class);
    expect($this->authenticator->passkey->fresh()->credential['counter'])->toBe(0)
        ->and($this->authenticator->passkey->fresh()->last_used_at)->toBeNull()
        ->and(DashboardPasskeyChallenge::query()->sole()->completed_at)->toBeNull();
    $this->assertDatabaseCount('dashboard_login_attempts', 0);
});
