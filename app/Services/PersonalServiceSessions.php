<?php

namespace App\Services;

use App\Enums\AccessPermission;
use App\Models\Branch;
use App\Models\PersonalServiceSession;
use App\Models\Team;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

class PersonalServiceSessions extends PersonalAreaSessions
{
    protected const string MODEL = PersonalServiceSession::class;

    /** @return array<int, string> Branch IDs are unique across restaurants. */
    protected function employmentVersions(User $user): array
    {
        $restaurants = Team::query()->where('is_personal', false)
            ->whereHas('memberships', fn ($query) => $query->where('user_id', $user->id))
            ->orderBy('id')->sharedLock()->pluck('id');

        $versions = [];
        foreach (DB::table('service_entry_versions')->join('team_members', 'membership_id', '=', 'team_members.id')
            ->where('user_id', $user->id)->whereIn('team_id', $restaurants)->get(['branch_id', 'version']) as $row) {
            $versions[$row->branch_id] = $row->version;
        }

        return $versions;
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
