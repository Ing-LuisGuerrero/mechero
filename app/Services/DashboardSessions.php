<?php

namespace App\Services;

use App\Enums\AccessPermission;
use App\Models\DashboardSession;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use SensitiveParameter;

/** Internal backend only. Cookie, CSRF, throttling and browser integration are not supplied here. */
class DashboardSessions
{
    private const IDLE_MINUTES = 30;

    private const ABSOLUTE_HOURS = 12;

    public function __construct(
        private DatabaseClock $clock,
        private EffectivePermissions $permissions,
        private TwoFactorAuthenticationProvider $twoFactor,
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
            // All issuance/security-version changes lock the account first.
            // This also serializes recovery-code consumption in this use case.
            $user = User::query()->where('email', $email)->lockForUpdate()->first();
            if ($user === null || ! $user->hasVerifiedEmail() || ! Hash::check($password, $user->password)) {
                throw new AuthorizationException('Fresh account authentication is required.');
            }

            if ($user->hasEnabledTwoFactorAuthentication()) {
                $recovery = $recoveryCode === null ? null : collect($user->recoveryCodes())
                    ->first(fn (string $stored) => hash_equals($stored, $recoveryCode));
                if ($recovery !== null) {
                    $user->replaceRecoveryCode($recovery);
                } elseif ($code === null || ! $this->twoFactor->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $code)) {
                    throw new AuthorizationException('Fresh account authentication is required.');
                }
            }

            // Capture entry-ending versions under the same restaurant locks
            // as role removal, including employments without an entry grant.
            // Stable ordering keeps concurrent multi-restaurant logins safe.
            $restaurantIds = Team::query()->where('is_personal', false)
                ->whereHas('memberships', fn ($query) => $query->where('user_id', $user->id))
                ->orderBy('id')->sharedLock()->pluck('id');
            $versions = Membership::query()->where('user_id', $user->id)->whereIn('team_id', $restaurantIds)
                ->pluck('dashboard_entry_version', 'id')->map(fn ($version) => (int) $version)->all();
            $now = $this->clock->now();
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
        });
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
    public function withAccess(Team $restaurant, #[SensitiveParameter] string $credential, bool $writesRestaurant, Closure $operation): mixed
    {
        return DB::transaction(function () use ($restaurant, $credential, $writesRestaurant, $operation) {
            $session = $this->findSession($credential);
            $user = User::query()->sharedLock()->findOrFail($session->user_id);
            $query = Team::query()->where('is_personal', false);
            $writesRestaurant ? $query->lockForUpdate() : $query->sharedLock();
            $current = $query->find($restaurant->id);
            // Order: account, restaurant (correct mode upfront), session.
            // Existing role/catalog services can now take the same restaurant
            // lock without upgrading a read lock during a catalog write.
            $session = DashboardSession::query()->sharedLock()->findOrFail($session->id);
            $this->requireValid($session, $user, $this->clock->now());
            $employment = $current === null ? null : $this->permissions->activeEmployment($current, $user);
            if ($employment === null || ($session->employment_versions[$employment->id] ?? 0) !== $employment->dashboard_entry_version
                || ! $this->permissions->has($current, $user, AccessPermission::AccessDashboard)) {
                throw new AuthorizationException('Dashboard access is unavailable.');
            }

            $result = $operation($user, $current);
            // An operation can wait on its own product/target locks. Do not
            // return its result or commit its writes after session expiry.
            $this->requireValid($session, $user, $this->clock->now());

            return $result;
        });
    }

    /** Only deliberate visible activity reports may call this method. */
    public function recordActivity(#[SensitiveParameter] string $credential): void
    {
        DB::transaction(function () use ($credential): void {
            $session = $this->findSession($credential);
            $user = User::query()->sharedLock()->findOrFail($session->user_id);
            $session = DashboardSession::query()->lockForUpdate()->findOrFail($session->id);
            $now = $this->clock->now();
            $this->requireValid($session, $user, $now);
            $session->update(['idle_expires_at' => $now->addMinutes(self::IDLE_MINUTES)->min($session->absolute_expires_at)]);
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
