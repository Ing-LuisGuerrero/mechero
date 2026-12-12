<?php

namespace App\Services;

use App\Enums\AccessPermission;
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

    /** @return array<int, string> Branch IDs are unique across restaurants. */
    protected function employmentVersions(User $user): array
    {
        return $this->versions($user, $this->restaurants($user)->modelKeys());
    }

    /**
     * @param  array<int, int>  $restaurants
     * @return array<int, string>
     */
    private function versions(User $user, array $restaurants): array
    {
        $versions = [];
        foreach (DB::table('service_entry_versions')->join('team_members', 'membership_id', '=', 'team_members.id')
            ->where('user_id', $user->id)->whereIn('team_id', $restaurants)->get(['branch_id', 'version']) as $row) {
            $versions[$row->branch_id] = $row->version;
        }

        return $versions;
    }

    /** @param list<array{name: string, slug: string, branches: list<array{id: int, name: string}>}> $destinations */
    public function destinationRevision(array $destinations): string
    {
        return hash('sha256', json_encode($destinations, JSON_THROW_ON_ERROR));
    }

    /** @return list<array{name: string, slug: string, branches: list<array{id: int, name: string}>}> */
    public function destinations(#[SensitiveParameter] string $credential): array
    {
        return DB::transaction(function () use ($credential) {
            $session = $this->findSession($credential);
            $actor = User::query()->sharedLock()->findOrFail($session->user_id);
            $restaurants = $this->restaurants($actor);
            $session = PersonalServiceSession::query()->sharedLock()->findOrFail($session->id);
            $this->requireValid($session, $actor, $this->clock->now());
            $versions = $this->versions($actor, $restaurants->modelKeys());
            $choices = [];
            foreach ($restaurants->sortBy('name') as $restaurant) {
                $branches = [];
                foreach ($this->permissions->availableServiceBranches($restaurant, $actor) as $branch) {
                    if (($session->employment_versions[$branch['id']] ?? null) === ($versions[$branch['id']] ?? null)) {
                        $branches[] = $branch;
                    }
                }
                if ($branches) {
                    $choices[] = ['name' => $restaurant->name, 'slug' => $restaurant->slug, 'branches' => $branches];
                }
            }
            $this->requireValid($session, $actor, $this->clock->now());

            return $choices;
        });
    }

    /**
     * Read-only entry check. The account preference and other tabs never supply the destination.
     *
     * @template T
     *
     * @param  Closure(User, Team, Branch): T  $read
     * @return T
     */
    public function withAccess(Team $restaurant, Branch $branch, #[SensitiveParameter] string $credential, Closure $read): mixed
    {
        return DB::transaction(function () use ($restaurant, $branch, $credential, $read) {
            $session = $this->findSession($credential);
            $actor = User::query()->sharedLock()->findOrFail($session->user_id);
            $current = Team::query()->where('is_personal', false)->whereNull('withdrawn_at')->sharedLock()->find($restaurant->id);
            $destination = $current?->branches()->where('is_active', true)->whereNull('permanently_closed_at')->sharedLock()->find($branch->id);
            $session = PersonalServiceSession::query()->sharedLock()->findOrFail($session->id);
            $this->requireValid($session, $actor, $this->clock->now());
            if (! $current || ! $destination || ! $this->permissions->has($current, $actor, AccessPermission::AccessService, $destination)) {
                throw new AuthorizationException('Service access is unavailable.');
            }
            $version = DB::table('service_entry_versions')->where('branch_id', $destination->id)
                ->whereIn('membership_id', $current->memberships()->where('user_id', $actor->id)->select('id'))->value('version');
            if (($session->employment_versions[$destination->id] ?? null) !== $version) {
                throw new AuthorizationException('Sign in to Service again for this branch.');
            }

            $result = $read($actor, $current, $destination);
            $this->requireValid($session, $actor, $this->clock->now());

            return $result;
        });
    }
}
