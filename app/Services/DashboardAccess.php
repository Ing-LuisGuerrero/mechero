<?php

namespace App\Services;

use App\Enums\AccessPermission;
use App\Enums\DashboardEntry;
use App\Models\Team;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class DashboardAccess
{
    public function __construct(private EffectivePermissions $permissions) {}

    public function restaurantBinding(Team $restaurant): string
    {
        return hash_hmac('sha256', $restaurant->id.':'.$restaurant->reactivation_version, session()->getId());
    }

    /** @return list<array{name: string, slug: string, requiresLogin: bool}> */
    public function restaurantChoices(User $actor): array
    {
        return DB::transaction(function () use ($actor): array {
            $user = User::query()->sharedLock()->findOrFail($actor->id);

            $restaurants = Team::query()->where('is_personal', false)
                ->whereHas('memberships', fn ($query) => $query->where('user_id', $user->id))
                ->orderBy('id')->sharedLock()->get();
            $choices = [];
            foreach ($restaurants->sortBy('name') as $team) {
                $entry = $this->entry($team, $user);
                if ($entry !== DashboardEntry::Unavailable) {
                    $choices[] = ['name' => $team->name, 'slug' => $team->slug, 'requiresLogin' => $entry === DashboardEntry::RequiresLogin];
                }
            }

            return $choices;
        });
    }

    public function entry(Team $restaurant, User $user): DashboardEntry
    {
        $employment = $this->permissions->activeEmployment($restaurant, $user);
        if (! $user->hasVerifiedEmail() || ! $employment || ! $this->permissions->has($restaurant, $user, AccessPermission::AccessDashboard)) {
            return DashboardEntry::Unavailable;
        }

        return session('dashboard_entry_versions.'.$employment->id, 0) === $employment->dashboard_entry_version
            ? DashboardEntry::Available : DashboardEntry::RequiresLogin;
    }

    /**
     * @template T
     *
     * @param  Closure(User, Team, DashboardManagement): T  $operation
     * @return T
     */
    public function withAccess(Team $restaurant, User $actor, bool $writesRestaurant, Closure $operation, bool $writesAccount = false): mixed
    {
        return DB::transaction(function () use ($restaurant, $actor, $writesRestaurant, $operation, $writesAccount) {
            // Confirmations can consume a recovery code. Take the account lock before the restaurant lock.
            $user = User::query()->lock($writesAccount)->findOrFail($actor->id);
            $current = Team::query()->where('is_personal', false)->lock($writesRestaurant)->find($restaurant->id);
            if (! $current || ! hash_equals($actor->password, $user->password) || $this->entry($current, $user) !== DashboardEntry::Available) {
                throw new AuthorizationException('Dashboard access is unavailable.');
            }

            return $operation($user, $current, new DashboardManagement($current, $user, $writesRestaurant));
        });
    }
}
