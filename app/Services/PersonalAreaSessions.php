<?php

namespace App\Services;

use App\Exceptions\AreaLoginUnavailable;
use App\Models\PersonalAreaLoginAttempt;
use App\Models\PersonalAreaPasskeyChallenge;
use App\Models\PersonalAreaSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\Support\WebAuthn;
use SensitiveParameter;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

abstract class PersonalAreaSessions
{
    private const IDLE_MINUTES = 30;

    private const ABSOLUTE_HOURS = 12;

    /** @var class-string<PersonalAreaSession> */
    protected const string MODEL = PersonalAreaSession::class;

    /** @var class-string<PersonalAreaLoginAttempt> */
    protected const string ATTEMPT = PersonalAreaLoginAttempt::class;

    /** @var class-string<PersonalAreaPasskeyChallenge> */
    protected const string CHALLENGE = PersonalAreaPasskeyChallenge::class;

    private const PENDING_MFA_MINUTES = 5;

    public function __construct(
        protected DatabaseClock $clock,
        protected EffectivePermissions $permissions,
        protected AccountSecondFactor $secondFactor,
        private GenerateVerificationOptions $passkeyOptions,
        private VerifyPasskey $verifyPasskey,
    ) {}

    /**
     * The public attempt ID binds the rendered challenge to its protected cookie.
     * Neither the ID nor the pending cookie is an authenticated area session.
     *
     * @return array{attempt_id: int, credential: string, requires_mfa: bool}
     */
    public function beginPasswordLogin(
        string $email,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] ?string $previousLogin = null,
        #[SensitiveParameter] ?string $previousChallenge = null,
    ): array {
        return DB::transaction(function () use ($email, $password, $previousLogin, $previousChallenge): array {
            $user = $this->requirePassword($email, $password);
            $verifiedAt = $this->clock->now();
            $this->cancelReplacedProofs($previousLogin, $previousChallenge);

            return $this->createPendingLogin($user, null, $verifiedAt);
        });
    }

    /** @return array{challenge_id: int, credential: string, options: PublicKeyCredentialRequestOptions} */
    public function challengePasskeyLogin(
        #[SensitiveParameter] ?string $previousLogin = null,
        #[SensitiveParameter] ?string $previousChallenge = null,
    ): array {
        $options = ($this->passkeyOptions)();

        return DB::transaction(function () use ($options, $previousLogin, $previousChallenge): array {
            $this->cancelReplacedProofs($previousLogin, $previousChallenge);
            $credential = bin2hex(random_bytes(32));
            $challenge = static::CHALLENGE::query()->create([
                'credential_hash' => hash('sha256', $credential),
                'options' => json_decode(WebAuthn::toJson($options), true, flags: JSON_THROW_ON_ERROR),
                'expires_at' => $this->clock->now()->addMilliseconds(Passkeys::timeout()),
            ]);

            return ['challenge_id' => $challenge->id, 'credential' => $credential, 'options' => $options];
        });
    }

    /** @return array{attempt_id: int, credential: string, requires_mfa: bool} */
    public function beginPasskeyLogin(
        int $challengeId,
        #[SensitiveParameter] string $credential,
        #[SensitiveParameter] PublicKeyCredential $assertion,
        #[SensitiveParameter] ?string $previousLogin = null,
    ): array {
        return DB::transaction(function () use ($challengeId, $credential, $assertion, $previousLogin): array {
            // Resolve the candidate without locking, then account -> challenge
            // -> passkey. The verifier locks/rechecks ownership and signature.
            $candidate = $this->verifyPasskey->getPasskey($assertion);
            $user = User::query()->lockForUpdate()->findOrFail($candidate->user_id);
            $challenge = static::CHALLENGE::query()->whereKey($challengeId)
                ->where('credential_hash', hash('sha256', $credential))->lockForUpdate()->first()
                ?? throw new AreaLoginUnavailable('Restart area authentication.');
            $this->requirePasskeyChallenge($challenge, $user, $this->clock->now());
            $options = WebAuthn::fromJson(json_encode($challenge->options, JSON_THROW_ON_ERROR), PublicKeyCredentialRequestOptions::class);
            $passkey = ($this->verifyPasskey)($assertion, $options, $user);
            $this->cancelReplacedProofs($previousLogin, null);
            $now = $this->clock->now();
            $this->requirePasskeyChallenge($challenge, $user, $now);
            $pending = $this->createPendingLogin($user, $passkey->id, $now);
            $challenge->update(['completed_at' => $now]);

            return $pending;
        });
    }

    public function completeLogin(
        int $attemptId,
        #[SensitiveParameter] string $credential,
        #[SensitiveParameter] ?string $code = null,
        #[SensitiveParameter] ?string $recoveryCode = null,
        #[SensitiveParameter] ?string $previousSession = null,
    ): string {
        return DB::transaction(function () use ($attemptId, $credential, $code, $recoveryCode, $previousSession): string {
            $query = static::ATTEMPT::query()->whereKey($attemptId)->where('credential_hash', hash('sha256', $credential));
            $attempt = (clone $query)->first() ?? throw new AreaLoginUnavailable('Restart area authentication.');
            // Account, sorted restaurants, then attempt. Sample time only after
            // all waits, and consume proof together with session issuance.
            $user = User::query()->lockForUpdate()->findOrFail($attempt->user_id);
            $versions = $this->employmentVersions($user);
            $attempt = $query->lockForUpdate()->firstOrFail();
            if ($attempt->passkey_id !== null && Passkeys::passkeyModel()::query()->whereKey($attempt->passkey_id)
                ->where('user_id', $user->id)->sharedLock()->first() === null) {
                throw new AreaLoginUnavailable('Restart area authentication.');
            }
            $this->requirePendingLogin($attempt, $user, $this->clock->now());
            $this->secondFactor->verify($user, $code, $recoveryCode);
            // This session-only lock comes last. Never acquire another account,
            // restaurant, attempt or passkey lock while replacing the cookie.
            if ($previousSession !== null) {
                $this->end($previousSession);
            }
            $now = $this->clock->now();
            $this->requirePendingLogin($attempt, $user, $now);
            $sessionCredential = $this->issue($user, $versions, $now);
            $attempt->update(['completed_at' => $now]);

            return $sessionCredential;
        });
    }

    public function cancelLogin(int $attemptId, #[SensitiveParameter] string $credential): void
    {
        if (! $this->consumeProof(static::ATTEMPT, $credential, $attemptId)) {
            throw new AreaLoginUnavailable('This login is no longer current.');
        }
    }

    public function cancelPasskeyChallenge(int $challengeId, #[SensitiveParameter] string $credential): void
    {
        if (! $this->consumeProof(static::CHALLENGE, $credential, $challengeId)) {
            throw new AreaLoginUnavailable('This login is no longer current.');
        }
    }

    /** @return array{attempt_id: int, credential: string, requires_mfa: bool} */
    private function createPendingLogin(User $user, ?int $passkeyId, CarbonImmutable $now): array
    {
        $credential = bin2hex(random_bytes(32));
        $attempt = static::ATTEMPT::query()->create([
            'user_id' => $user->id,
            'passkey_id' => $passkeyId,
            'credential_hash' => hash('sha256', $credential),
            'security_fingerprint' => $this->securityFingerprint($user),
            'primary_verified_at' => $now,
            'expires_at' => $now->addMinutes(self::PENDING_MFA_MINUTES),
        ]);

        return ['attempt_id' => $attempt->id, 'credential' => $credential, 'requires_mfa' => $user->hasEnabledTwoFactorAuthentication()];
    }

    private function cancelReplacedProofs(#[SensitiveParameter] ?string $login, #[SensitiveParameter] ?string $challenge): void
    {
        // After the account, always challenge before pending proof. Passkey
        // verification holds its challenge before cancelling the old pending
        // proof too; reversing these rows could deadlock across account actors.
        if ($challenge !== null) {
            $this->consumeProof(static::CHALLENGE, $challenge);
        }
        if ($login !== null) {
            $this->consumeProof(static::ATTEMPT, $login);
        }
    }

    /** @param class-string<PersonalAreaLoginAttempt>|class-string<PersonalAreaPasskeyChallenge> $model */
    private function consumeProof(string $model, #[SensitiveParameter] string $credential, ?int $id = null): bool
    {
        $query = $model::query()->where('credential_hash', hash('sha256', $credential))->whereNull('completed_at');
        if ($id !== null) {
            $query->whereKey($id);
        }

        // Cancellation consumes primary proof without issuing authentication.
        // The conditional write serializes with verification/completion.
        return $query->update(['completed_at' => $this->clock->now()]) === 1;
    }

    private function requirePasskeyChallenge(PersonalAreaPasskeyChallenge $challenge, User $user, CarbonImmutable $now): void
    {
        if ($challenge->completed_at !== null || $now->greaterThanOrEqualTo($challenge->expires_at)
            || ! $user->hasVerifiedEmail()) {
            throw new AreaLoginUnavailable('Restart area authentication.');
        }
    }

    private function requirePendingLogin(PersonalAreaLoginAttempt $attempt, User $user, CarbonImmutable $now): void
    {
        if ($attempt->completed_at !== null || $now->greaterThanOrEqualTo($attempt->expires_at)
            || $attempt->user_id !== $user->id || ! $user->hasVerifiedEmail()
            || ! hash_equals($attempt->security_fingerprint, $this->securityFingerprint($user))) {
            throw new AreaLoginUnavailable('Restart area authentication.');
        }
    }

    private function securityFingerprint(User $user): string
    {
        // Pending primary proof cannot survive a password, identity, MFA
        // configuration or account-wide session-revocation change. Recovery
        // codes themselves are checked live, not frozen into the proof.
        return hash('sha256', json_encode([
            $user->password, $user->email, $user->email_verified_at?->toISOString(),
            $user->two_factor_secret, $user->two_factor_confirmed_at?->toISOString(),
            $user->employee_session_version,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Complete one fresh password/configured-MFA ceremony without authenticating
     * the account guard. The returned secret is for this area’s cookie only.
     * This is not the multi-step browser or passkey login flow.
     */
    public function authenticateWithPassword(
        string $email,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] ?string $code = null,
        #[SensitiveParameter] ?string $recoveryCode = null,
    ): string {
        return DB::transaction(function () use ($email, $password, $code, $recoveryCode): string {
            $user = $this->requirePassword($email, $password);
            $this->secondFactor->verify($user, $code, $recoveryCode);

            return $this->issue($user, $this->employmentVersions($user), $this->clock->now());
        });
    }

    /**
     * Resolve identity for Laravel's request guard, without renewing activity.
     * This snapshot grants no restaurant/action authority: protected work must
     * still use withAccess and enforce its own action permissions there.
     */
    public function authenticatedUser(#[SensitiveParameter] string $credential): User
    {
        return DB::transaction(function () use ($credential): User {
            $session = $this->findSession($credential);
            $user = User::query()->sharedLock()->findOrFail($session->user_id);
            $session = static::MODEL::query()->sharedLock()->findOrFail($session->id);
            $this->requireValid($session, $user, $this->clock->now());

            return $user;
        });
    }

    /** @param list<array{name: string, slug: string, branches?: list<array{id: int, name: string}>}> $destinations */
    public function destinationRevision(array $destinations): string
    {
        return hash('sha256', json_encode($destinations, JSON_THROW_ON_ERROR));
    }

    public function remainingMilliseconds(#[SensitiveParameter] string $credential): int
    {
        return $this->sessionClock($credential, false);
    }

    /** Only deliberate visible activity reports may call this method. */
    public function recordActivity(#[SensitiveParameter] string $credential): int
    {
        return $this->sessionClock($credential, true);
    }

    private function sessionClock(#[SensitiveParameter] string $credential, bool $activity): int
    {
        return DB::transaction(function () use ($credential, $activity): int {
            $session = $this->findSession($credential);
            $user = User::query()->sharedLock()->findOrFail($session->user_id);
            $query = static::MODEL::query();
            $activity ? $query->lockForUpdate() : $query->sharedLock();
            $session = $query->findOrFail($session->id);
            $now = $this->clock->now();
            $this->requireValid($session, $user, $now);
            if ($activity) {
                $session->update(['idle_expires_at' => $now->addMinutes(self::IDLE_MINUTES)->min($session->absolute_expires_at)]);
            }

            return (int) $now->diffInMilliseconds($session->idle_expires_at->min($session->absolute_expires_at));
        });
    }

    /** Ends this browser profile's area credential only, including all its tabs. */
    public function end(#[SensitiveParameter] string $credential): void
    {
        DB::transaction(function () use ($credential): void {
            $session = static::MODEL::query()->where('credential_hash', hash('sha256', $credential))->lockForUpdate()->first();
            if ($session !== null && $session->ended_at === null) {
                $session->update(['ended_at' => $this->clock->now()]);
            }
        });
    }

    /** Future employee lanes must capture/check this same account-wide version. */
    public function endAllFor(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            $current->increment('employee_session_version');
        });
    }

    protected function requirePassword(string $email, #[SensitiveParameter] string $password): User
    {
        // Issuance, recovery-code consumption and security-version writers all
        // serialize on this account row, without logging into the web guard.
        $user = User::query()->where('email', $email)->lockForUpdate()->first();
        if ($user === null || ! $user->hasVerifiedEmail() || ! Hash::check($password, $user->password)) {
            throw new AuthorizationException('Fresh account authentication is required.');
        }

        return $user;
    }

    /** @return array<int, int>|array<array-key, string> */
    abstract protected function employmentVersions(User $user): array;

    /** @param array<int, int>|array<array-key, string> $versions */
    protected function issue(User $user, array $versions, CarbonImmutable $now): string
    {
        $credential = bin2hex(random_bytes(32));
        static::MODEL::query()->create([
            'user_id' => $user->id,
            'credential_hash' => hash('sha256', $credential),
            'security_version' => $user->employee_session_version,
            'employment_versions' => $versions,
            'authenticated_at' => $now,
            'idle_expires_at' => $now->addMinutes(self::IDLE_MINUTES),
            'absolute_expires_at' => $now->addHours(self::ABSOLUTE_HOURS),
        ]);

        return $credential;
    }

    protected function findSession(#[SensitiveParameter] string $credential): PersonalAreaSession
    {
        return static::MODEL::query()->where('credential_hash', hash('sha256', $credential))->first()
            ?? throw new AuthorizationException('Fresh area authentication is required.');
    }

    protected function requireValid(PersonalAreaSession $session, User $user, CarbonImmutable $now): void
    {
        if ($session->ended_at !== null || $session->security_version !== $user->employee_session_version
            || ! $user->hasVerifiedEmail() || $now->greaterThanOrEqualTo($session->idle_expires_at)
            || $now->greaterThanOrEqualTo($session->absolute_expires_at)) {
            throw new AuthorizationException('Fresh area authentication is required.');
        }
    }
}
