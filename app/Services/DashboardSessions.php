<?php

namespace App\Services;

use App\Enums\AccessPermission;
use App\Exceptions\DashboardLoginUnavailable;
use App\Models\DashboardLoginAttempt;
use App\Models\DashboardPasskeyChallenge;
use App\Models\DashboardSession;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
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

/** Authentication and authority only; HTTP transport belongs to the Dashboard login endpoints. */
class DashboardSessions
{
    private const IDLE_MINUTES = 30;

    private const ABSOLUTE_HOURS = 12;

    private const PENDING_MFA_MINUTES = 5;

    public function __construct(
        private DatabaseClock $clock,
        private EffectivePermissions $permissions,
        private AccountSecondFactor $secondFactor,
        private GenerateVerificationOptions $passkeyOptions,
        private VerifyPasskey $verifyPasskey,
    ) {}

    /**
     * Complete one fresh password/configured-MFA ceremony without authenticating
     * the account guard. The returned secret is for the Dashboard cookie only.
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
            $challenge = DashboardPasskeyChallenge::query()->create([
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
            $challenge = DashboardPasskeyChallenge::query()->whereKey($challengeId)
                ->where('credential_hash', hash('sha256', $credential))->lockForUpdate()->first()
                ?? throw new DashboardLoginUnavailable('Restart Dashboard authentication.');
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
            $query = DashboardLoginAttempt::query()->whereKey($attemptId)->where('credential_hash', hash('sha256', $credential));
            $attempt = (clone $query)->first() ?? throw new DashboardLoginUnavailable('Restart Dashboard authentication.');
            // Account, sorted restaurants, then attempt. Sample time only after
            // all waits, and consume proof together with session issuance.
            $user = User::query()->lockForUpdate()->findOrFail($attempt->user_id);
            $versions = $this->employmentVersions($user);
            $attempt = $query->lockForUpdate()->firstOrFail();
            if ($attempt->passkey_id !== null && Passkeys::passkeyModel()::query()->whereKey($attempt->passkey_id)
                ->where('user_id', $user->id)->sharedLock()->first() === null) {
                throw new DashboardLoginUnavailable('Restart Dashboard authentication.');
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
        if (! $this->consumeProof(DashboardLoginAttempt::class, $credential, $attemptId)) {
            throw new DashboardLoginUnavailable('This Dashboard login is no longer current.');
        }
    }

    public function cancelPasskeyChallenge(int $challengeId, #[SensitiveParameter] string $credential): void
    {
        if (! $this->consumeProof(DashboardPasskeyChallenge::class, $credential, $challengeId)) {
            throw new DashboardLoginUnavailable('This Dashboard login is no longer current.');
        }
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
            $session = DashboardSession::query()->sharedLock()->findOrFail($session->id);
            $this->requireValid($session, $user, $this->clock->now());

            return $user;
        });
    }

    /** @return list<array{name: string, slug: string}> */
    public function availableRestaurants(#[SensitiveParameter] string $credential): array
    {
        return DB::transaction(function () use ($credential): array {
            $session = $this->findSession($credential);
            $user = User::query()->sharedLock()->findOrFail($session->user_id);
            $restaurants = Team::query()->where('is_personal', false)
                ->whereHas('memberships', fn ($query) => $query->where('user_id', $user->id))
                ->orderBy('id')->sharedLock()->get();
            $session = DashboardSession::query()->sharedLock()->findOrFail($session->id);
            $this->requireValid($session, $user, $this->clock->now());
            $choices = $restaurants->filter(fn (Team $team) => $this->canEnter($team, $user, $session))
                ->sortBy('name')->map(fn (Team $team) => ['name' => $team->name, 'slug' => $team->slug])->all();
            $this->requireValid($session, $user, $this->clock->now());

            return array_values($choices);
        });
    }

    private function canEnter(Team $restaurant, User $user, DashboardSession $session): bool
    {
        $employment = $this->permissions->activeEmployment($restaurant, $user);

        return $employment !== null && ($session->employment_versions[$employment->id] ?? 0) === $employment->dashboard_entry_version
            && $this->permissions->has($restaurant, $user, AccessPermission::AccessDashboard);
    }

    /**
     * Hold current session and restaurant authority through the protected work.
     * The callback must enforce the action's own permissions and target rules.
     * Reads never count as activity. Choose write mode before taking any lock.
     *
     * @template T
     *
     * @param  Closure(User, Team): T  $operation
     * @return T
     */
    public function withAccess(Team $restaurant, #[SensitiveParameter] string $credential, bool $writesRestaurant, Closure $operation, bool $writesAccount = false): mixed
    {
        return DB::transaction(function () use ($restaurant, $credential, $writesRestaurant, $operation, $writesAccount) {
            $session = $this->findSession($credential);
            // A confirmation can consume a recovery code. Never upgrade a shared lock after locking the restaurant.
            $user = User::query()->lock($writesAccount)->findOrFail($session->user_id);
            $query = Team::query()->where('is_personal', false);
            $writesRestaurant ? $query->lockForUpdate() : $query->sharedLock();
            $current = $query->find($restaurant->id);
            // Order: account, restaurant (correct mode upfront), session.
            // Existing role/catalog services can now take the same restaurant
            // lock without upgrading a read lock during a catalog write.
            $session = DashboardSession::query()->sharedLock()->findOrFail($session->id);
            $this->requireValid($session, $user, $this->clock->now());
            if ($current === null || ! $this->canEnter($current, $user, $session)) {
                throw new AuthorizationException('Dashboard access is unavailable.');
            }

            $result = $operation($user, $current);
            // An operation can wait on its own product/target locks. Do not
            // return its result or commit its writes after session expiry.
            $this->requireValid($session, $user, $this->clock->now());

            return $result;
        });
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
            $query = DashboardSession::query();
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

    /** Ends this browser profile's Dashboard credential only, including all its tabs. */
    public function end(#[SensitiveParameter] string $credential): void
    {
        DB::transaction(function () use ($credential): void {
            $session = DashboardSession::query()->where('credential_hash', hash('sha256', $credential))->lockForUpdate()->first();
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

    /** @return array{attempt_id: int, credential: string, requires_mfa: bool} */
    private function createPendingLogin(User $user, ?int $passkeyId, CarbonImmutable $now): array
    {
        $credential = bin2hex(random_bytes(32));
        $attempt = DashboardLoginAttempt::query()->create([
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
            $this->consumeProof(DashboardPasskeyChallenge::class, $challenge);
        }
        if ($login !== null) {
            $this->consumeProof(DashboardLoginAttempt::class, $login);
        }
    }

    /** @param class-string<DashboardLoginAttempt>|class-string<DashboardPasskeyChallenge> $model */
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

    private function requirePasskeyChallenge(DashboardPasskeyChallenge $challenge, User $user, CarbonImmutable $now): void
    {
        if ($challenge->completed_at !== null || $now->greaterThanOrEqualTo($challenge->expires_at)
            || ! $user->hasVerifiedEmail()) {
            throw new DashboardLoginUnavailable('Restart Dashboard authentication.');
        }
    }

    private function requirePassword(string $email, #[SensitiveParameter] string $password): User
    {
        // Issuance, recovery-code consumption and security-version writers all
        // serialize on this account row, without logging into the web guard.
        $user = User::query()->where('email', $email)->lockForUpdate()->first();
        if ($user === null || ! $user->hasVerifiedEmail() || ! Hash::check($password, $user->password)) {
            throw new AuthorizationException('Fresh account authentication is required.');
        }

        return $user;
    }

    /** @return array<int, int> */
    private function employmentVersions(User $user): array
    {
        // Capture ending versions under the role-removal restaurant locks,
        // including employments without entry. Use stable restaurant order.
        $restaurantIds = Team::query()->where('is_personal', false)
            ->whereHas('memberships', fn ($query) => $query->where('user_id', $user->id))
            ->orderBy('id')->sharedLock()->pluck('id');

        return Membership::query()->where('user_id', $user->id)->whereIn('team_id', $restaurantIds)
            ->pluck('dashboard_entry_version', 'id')->map(fn ($version) => (int) $version)->all();
    }

    /** @param array<int, int> $versions */
    private function issue(User $user, array $versions, CarbonImmutable $now): string
    {
        $credential = bin2hex(random_bytes(32));
        DashboardSession::query()->create([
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

    private function requirePendingLogin(DashboardLoginAttempt $attempt, User $user, CarbonImmutable $now): void
    {
        if ($attempt->completed_at !== null || $now->greaterThanOrEqualTo($attempt->expires_at)
            || $attempt->user_id !== $user->id || ! $user->hasVerifiedEmail()
            || ! hash_equals($attempt->security_fingerprint, $this->securityFingerprint($user))) {
            throw new DashboardLoginUnavailable('Restart Dashboard authentication.');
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

    private function findSession(#[SensitiveParameter] string $credential): DashboardSession
    {
        return DashboardSession::query()->where('credential_hash', hash('sha256', $credential))->first()
            ?? throw new AuthorizationException('Fresh Dashboard authentication is required.');
    }

    private function requireValid(DashboardSession $session, User $user, CarbonImmutable $now): void
    {
        if ($session->ended_at !== null || $session->security_version !== $user->employee_session_version
            || ! $user->hasVerifiedEmail() || $now->greaterThanOrEqualTo($session->idle_expires_at)
            || $now->greaterThanOrEqualTo($session->absolute_expires_at)) {
            throw new AuthorizationException('Fresh Dashboard authentication is required.');
        }
    }
}
