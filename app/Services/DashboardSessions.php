<?php

namespace App\Services;

use App\Enums\AccessPermission;
use App\Models\DashboardLoginAttempt;
use App\Models\DashboardPasskeyChallenge;
use App\Models\DashboardSession;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** Authentication and authority only; HTTP transport belongs to the Dashboard login endpoints. */
class DashboardSessions extends PersonalAreaSessions
{
    protected const string MODEL = DashboardSession::class;

    protected const string ATTEMPT = DashboardLoginAttempt::class;

    protected const string CHALLENGE = DashboardPasskeyChallenge::class;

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

    /**
     * Compare the open page with current authority inside withAccess. An
     * overlapping role or a Service-only change need not discard an open form.
     *
     * @param  list<array{id: int, name: string, view: bool, revoke: bool, authorize: bool}>  $terminals
     */
    public function accessRevision(Team $restaurant, User $actor, array $terminals): string
    {
        $owner = $restaurant->owner_id === $actor->id;
        $grants = [];
        $delegation = null;
        if (! $owner) {
            foreach ($this->permissions->roles($restaurant, $actor) as $role) {
                foreach (AccessPermission::cases() as $permission) {
                    if (! $permission->isBranchScoped() && $this->permissions->grants($role, $permission, null)) {
                        $grants[$permission->value] = true;
                    }
                }
            }
            ksort($grants);
            $delegation = $this->permissions->activeEmployment($restaurant, $actor)?->delegationRevision();
        }

        return hash('sha256', json_encode([$restaurant->id, $restaurant->slug, $restaurant->name,
            $restaurant->withdrawn_at !== null, $restaurant->reactivation_version, $owner, $grants, $delegation, $terminals], JSON_THROW_ON_ERROR));
    }

    public function currentRevision(#[SensitiveParameter] string $credential, ?string $restaurantId): ?string
    {
        if ($restaurantId === null) {
            return $this->destinationRevision($this->availableRestaurants($credential));
        }

        $restaurant = Team::query()->find((int) $restaurantId);
        if (! $restaurant) {
            return null;
        }

        try {
            return $this->withAccess($restaurant, $credential, false, fn (User $actor, Team $current) => $this->accessRevision($current, $actor, $this->permissions->terminalBranches($current, $actor)));
        } catch (AuthorizationException) {
            return null;
        }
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
     * @param  Closure(User, Team, DashboardManagement, DashboardSession): T  $operation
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
            $this->requireCurrentAccess($current, $user, $session);

            $result = $operation($user, $current, new DashboardManagement($current, $user, $writesRestaurant), $session);
            // An operation can wait on its own product/target locks. Do not
            // return its result or commit its writes after session expiry.
            $this->requireValid($session, $user, $this->clock->now());

            return $result;
        });
    }

    /** Called with the account, restaurant and original session locked, including at pairing completion. */
    public function requireCurrentAccess(?Team $restaurant, User $actor, DashboardSession $session): void
    {
        $this->requireValid($session, $actor, $this->clock->now());
        if (! $restaurant || $session->user_id !== $actor->id || ! $this->canEnter($restaurant, $actor, $session)) {
            throw new AuthorizationException('Dashboard access is unavailable.');
        }
    }

    /** @return array<int, int> */
    protected function employmentVersions(User $user): array
    {
        // Capture ending versions under the role-removal restaurant locks,
        // including employments without entry. Use stable restaurant order.
        $restaurantIds = Team::query()->where('is_personal', false)
            ->whereHas('memberships', fn ($query) => $query->where('user_id', $user->id))
            ->orderBy('id')->sharedLock()->pluck('id');

        return Membership::query()->where('user_id', $user->id)->whereIn('team_id', $restaurantIds)
            ->pluck('dashboard_entry_version', 'id')->map(fn ($version) => (int) $version)->all();
    }
}
