<?php

namespace App\Services;

use App\Enums\AccessPermission;
use App\Exceptions\ServiceSignInRequired;
use App\Models\Branch;
use App\Models\PersonalServiceLoginAttempt;
use App\Models\PersonalServicePasskeyChallenge;
use App\Models\PersonalServiceSession;
use App\Models\Team;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

class PersonalServiceSessions extends PersonalAreaSessions
{
    protected const string MODEL = PersonalServiceSession::class;

    protected const string ATTEMPT = PersonalServiceLoginAttempt::class;

    protected const string CHALLENGE = PersonalServicePasskeyChallenge::class;

    /** @return Collection<int, Team> */
    private function restaurants(User $user): Collection
    {
        return Team::query()->where('is_personal', false)
            ->whereHas('memberships', fn ($query) => $query->where('user_id', $user->id))
            ->orderBy('id')->sharedLock()->get();
    }

    /** @return array<array-key, string> */
    protected function employmentVersions(User $user): array
    {
        return $this->versions($user, $this->restaurants($user)->modelKeys());
    }

    /**
     * @param  array<int, int>  $restaurants
     * @return array<array-key, string>
     */
    private function versions(User $user, array $restaurants): array
    {
        $versions = [];
        $rows = DB::table('team_members')->leftJoin('service_entry_versions', 'membership_id', '=', 'team_members.id')
            ->where('user_id', $user->id)->whereIn('team_id', $restaurants)
            ->get(['team_id', 'service_employment_version', 'branch_id', 'version']);
        foreach ($rows as $row) {
            if ($row->service_employment_version !== null) {
                $versions["restaurant:$row->team_id"] = $row->service_employment_version;
            }
            if ($row->branch_id !== null) {
                $versions[$row->branch_id] = $row->version;
            }
        }

        return $versions;
    }

    /** @param array<array-key, string> $current */
    private function hasCurrentEntry(PersonalServiceSession $session, Team $restaurant, int $branchId, array $current): bool
    {
        $atLogin = $session->employment_versions;
        $employment = "restaurant:$restaurant->id";

        return ($atLogin[$employment] ?? null) === ($current[$employment] ?? null)
            && ($atLogin[$branchId] ?? null) === ($current[$branchId] ?? null);
    }

    /** @return list<array{name: string, slug: string, branches: list<array{id: int, name: string}>}> */
    public function destinations(#[SensitiveParameter] string $credential, ?string $requestedRestaurantSlug = null): array
    {
        return DB::transaction(function () use ($credential, $requestedRestaurantSlug) {
            $session = $this->findSession($credential);
            $actor = User::query()->sharedLock()->findOrFail($session->user_id);
            $restaurants = $this->restaurants($actor);
            $session = PersonalServiceSession::query()->sharedLock()->findOrFail($session->id);
            $this->requireValid($session, $actor, $this->clock->now());
            $versions = $this->versions($actor, $restaurants->modelKeys());
            $choices = [];
            foreach ($restaurants->sortBy('name') as $restaurant) {
                $available = $this->permissions->availableServiceBranches($restaurant, $actor);
                $branches = [];
                foreach ($available as $branch) {
                    if ($this->hasCurrentEntry($session, $restaurant, $branch['id'], $versions)) {
                        $branches[] = $branch;
                    }
                }
                if ($branches) {
                    $choices[] = ['name' => $restaurant->name, 'slug' => $restaurant->slug, 'branches' => $branches];
                } elseif ($available && $restaurant->slug === $requestedRestaurantSlug) {
                    throw new ServiceSignInRequired('Sign in to Service again for this restaurant.');
                }
            }
            $this->requireValid($session, $actor, $this->clock->now());

            return $choices;
        });
    }

    /**
     * Keep the authorized destination and session locked until the operation completes.
     *
     * @template T
     *
     * @param  Closure(User, Team, Branch): T  $operation
     * @return T
     */
    public function withAccess(Team $restaurant, Branch $branch, #[SensitiveParameter] string $credential, Closure $operation): mixed
    {
        return DB::transaction(function () use ($restaurant, $branch, $credential, $operation) {
            $session = $this->findSession($credential);
            $actor = User::query()->sharedLock()->findOrFail($session->user_id);
            $current = Team::query()->where('is_personal', false)->whereNull('withdrawn_at')->sharedLock()->find($restaurant->id);
            $destination = $current?->branches()->where('is_active', true)->whereNull('closed_at')->sharedLock()->find($branch->id);
            $session = PersonalServiceSession::query()->sharedLock()->findOrFail($session->id);
            $this->requireValid($session, $actor, $this->clock->now());
            if (! $current || ! $destination || ! $this->permissions->has($current, $actor, AccessPermission::AccessService, $destination)) {
                throw new AuthorizationException('Service access is unavailable.');
            }
            if (! $this->hasCurrentEntry($session, $current, $destination->id, $this->versions($actor, [$current->id]))) {
                throw new ServiceSignInRequired('Sign in to Service again for this branch.');
            }

            $result = $operation($actor, $current, $destination);
            $this->requireValid($session, $actor, $this->clock->now());

            return $result;
        }, attempts: 5);
    }
}
