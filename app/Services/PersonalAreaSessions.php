<?php

namespace App\Services;

use App\Models\PersonalAreaSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

abstract class PersonalAreaSessions
{
    private const IDLE_MINUTES = 30;

    private const ABSOLUTE_HOURS = 12;

    /** @var class-string<PersonalAreaSession> */
    protected const string MODEL = PersonalAreaSession::class;

    public function __construct(protected DatabaseClock $clock, protected EffectivePermissions $permissions, protected AccountSecondFactor $secondFactor) {}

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

    /** @return array<int, int|string> */
    abstract protected function employmentVersions(User $user): array;

    /** @param array<int, int|string> $versions */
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
