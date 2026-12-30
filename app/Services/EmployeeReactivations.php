<?php

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Enums\ReactivationAction;
use App\Exceptions\ReactivationChanged;
use App\Exceptions\ReactivationExpired;
use App\Models\EmployeeReactivation;
use App\Models\Membership;
use App\Models\RoleSnapshot;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class EmployeeReactivations
{
    public function __construct(
        private EffectivePermissions $permissions,
        private EmployeeAccessDirectory $directory,
        private DatabaseClock $clock,
        private Gate $gate,
    ) {}

    /** @return array<string, mixed> */
    public function prepare(Team $restaurant, User $owner, int $membership): array
    {
        return DB::transaction(function () use ($restaurant, $owner, $membership) {
            [$restaurant, $member] = $this->authorizeOwner($restaurant, $owner, $membership, write: false);
            $now = $this->clock->now();
            $review = $this->ownerReview($restaurant, $member, $now);
            $last = $review['last'];

            return [
                'employee' => $member->user->name, 'membership' => $member->id, 'previous' => $review['previous'],
                'catalog' => $this->directory->catalog($restaurant, $owner)['roles'],
                'closedBranchIds' => $restaurant->closedBranchIds(),
                'status' => $last?->isVisibleAt($now) ? $review['status'] : null,
                'pending' => $review['status'] === 'pending' ? $last->only('role_ids', 'expires_at', 'needs_replacement') : null,
                'revision' => $review['revision'], 'attempt' => (string) Str::uuid(),
            ];
        });
    }

    /** @param list<int> $roleIds */
    public function manage(
        Team $restaurant, User $owner, int $membership, ReactivationAction $action,
        string $revision, string $attempt, array $roleIds = [],
    ): void {
        if (! Str::isUuid($attempt)) {
            throw new InvalidArgumentException('A reactivation attempt must be a UUID.');
        }

        DB::transaction(function () use ($restaurant, $owner, $membership, $action, $revision, $attempt, $roleIds) {
            [$restaurant, $member] = $this->authorizeOwner($restaurant, $owner, $membership, write: true);
            $now = $this->clock->now();
            $review = $this->ownerReview($restaurant, $member, $now);
            $needsPending = $action !== ReactivationAction::Send;
            if (! hash_equals($review['revision'], $revision) || $needsPending !== ($review['status'] === 'pending')) {
                throw new ReactivationChanged('This request changed. Review its current status.');
            }

            $offer = $review['last'];
            if ($action === ReactivationAction::Send) {
                if ($offer?->status === 'pending') {
                    $offer->status = $review['status'];
                    $offer->save();
                }
                $offer = new EmployeeReactivation;
                $offer->membership_id = $member->id;
                $offer->restaurant_id = $restaurant->id;
                $offer->employee_id = $member->user_id;
                $offer->owner_id = $owner->id;
                $offer->previous_roles = $review['previous'];
                $offer->expires_at = $now->addDays(3);
            }
            if ($action === ReactivationAction::Cancel) {
                $offer->status = 'cancelled';
                $offer->save();

                return;
            }
            if ($action !== ReactivationAction::Resend) {
                $offer->proposeRoles($roleIds);
            }
            if (! $offer->selectableRoles($restaurant, $this->permissions)) {
                throw new DomainException('Choose roles with available scopes in this restaurant.');
            }
            $offer->save();
            if ($action === ReactivationAction::Send || $action === ReactivationAction::Resend) {
                $offer->notice($action->value, $attempt, $now);
            }
        });
    }

    /** @return list<array{id: int, name: string}> */
    public function pendingFor(User $employee): array
    {
        return DB::transaction(function () use ($employee) {
            $employee = User::query()->sharedLock()->find($employee->id);
            if (! $employee?->hasVerifiedEmail()) {
                return [];
            }

            $pending = EmployeeReactivation::query()->where('employee_id', $employee->id)->where('status', 'pending')
                ->where('expires_at', '>', $this->clock->now()->format('Y-m-d H:i:s.u'));
            $restaurants = Team::query()->where('is_personal', false)->whereNull('withdrawn_at')
                ->whereIn('id', (clone $pending)->select('restaurant_id'))->orderBy('id')->sharedLock()->with('owner')->get()->keyBy('id');
            if ($restaurants->isEmpty()) {
                return [];
            }

            // A request may have expired or been cancelled while we waited for the restaurants.
            $offers = $pending->whereIn('restaurant_id', $restaurants->modelKeys())->orderBy('expires_at')->get();
            $restaurants->load(['memberships' => fn ($query) => $query
                ->join('teams', 'teams.id', '=', 'team_members.team_id')
                ->where(fn ($query) => $query->where('team_members.user_id', $employee->id)
                    ->orWhereColumn('team_members.user_id', 'teams.owner_id'))
                ->select('team_members.id', 'team_id', 'user_id', 'status')]);
            $now = $this->clock->now();
            $links = [];
            foreach ($offers as $offer) {
                $restaurant = $restaurants[$offer->restaurant_id];
                if ($employee->can('accessAsRecipient', $offer)
                    && $offer->currentStatus($restaurant, $now, $restaurant->memberships) === 'pending') {
                    $links[] = ['id' => $offer->id, 'name' => $restaurant->name];
                }
            }

            return $links;
        });
    }

    /** @return array<string, mixed> */
    public function review(User $employee, int $id): array
    {
        return DB::transaction(function () use ($employee, $id) {
            [$restaurant, $offer] = $this->authorizeRecipient($employee, $id, write: false);
            $status = $offer->currentStatus($restaurant, $this->clock->now());
            if ($status !== 'pending') {
                return ['id' => $id, 'status' => $status];
            }
            $branches = $restaurant->branchLabels();
            $roles = $offer->selectableRoles($restaurant, $this->permissions);

            return [
                'id' => $id, 'status' => $status, 'restaurant' => $restaurant->name, 'owner' => $restaurant->owner->name,
                'expires' => $offer->expires_at, 'revision' => $offer->employeeRevision(),
                'roles' => array_map(fn (RoleSnapshot $role) => $this->directory->roleView($role, $branches, $restaurant), $roles ?? []),
            ];
        });
    }

    public function respond(User $employee, int $id, string $revision, bool $accept): void
    {
        DB::transaction(function () use ($employee, $id, $revision, $accept) {
            [$restaurant, $offer] = $this->authorizeRecipient($employee, $id, write: true);
            $now = $this->clock->now();
            if ($offer->currentStatus($restaurant, $now) !== 'pending') {
                return;
            }
            if (! hash_equals($offer->employeeRevision(), $revision)) {
                throw new ReactivationChanged('The request changed. Review all roles again.');
            }
            if ($accept) {
                $this->restoreAccess($restaurant, $offer);
            }
            $offer->status = $accept ? 'accepted' : 'declined';
            $offer->save();
            $offer->notice($offer->status, (string) Str::uuid(), $now);
            if ($this->clock->now()->gte($offer->expires_at)) {
                throw new ReactivationExpired('This request expired before your response was saved.');
            }
        });
    }

    /** @return array{Team, Membership} */
    private function authorizeOwner(Team $restaurant, User $owner, int $membership, bool $write): array
    {
        $restaurant = Team::query()->where('is_personal', false)->lock($write)->findOrFail($restaurant->id);
        if ($restaurant->withdrawn_at !== null) {
            throw new AuthorizationException;
        }
        $this->gate->forUser($owner)->authorize('manageEmployeeReactivations', $restaurant);
        $member = $restaurant->memberships()->where('status', EmploymentStatus::Inactive)
            ->where('user_id', '!=', $restaurant->owner_id)->findOrFail($membership);

        return [$restaurant, $member];
    }

    /** @return array{previous: list<int>, last: ?EmployeeReactivation, status: ?string, revision: string} */
    private function ownerReview(Team $restaurant, Membership $member, CarbonImmutable $now): array
    {
        $previous = array_values(DB::table('role_assignments')->where('restaurant_id', $restaurant->id)->where('membership_id', $member->id)
            ->orderBy('role_snapshot_id')->pluck('role_snapshot_id')->all());
        // Even hidden requests must invalidate earlier send forms.
        $last = EmployeeReactivation::query()->where('restaurant_id', $restaurant->id)->where('membership_id', $member->id)->latest('id')->first();
        $status = $last?->currentStatus($restaurant, $now);
        $revision = hash_hmac('sha256', json_encode([
            $member->id, $member->user_id, $member->dashboard_entry_version, $previous, $last?->id, $last?->revision, $status,
        ], JSON_THROW_ON_ERROR), config('app.key'));

        return compact('previous', 'last', 'status', 'revision');
    }

    /** @return array{Team, EmployeeReactivation} */
    private function authorizeRecipient(User $employee, int $id, bool $write): array
    {
        $employee = User::query()->sharedLock()->findOrFail($employee->id);

        // The account link identifies the restaurant through this employee's request, never their preferred team.
        $query = EmployeeReactivation::query()->where('employee_id', $employee->id)->whereKey($id);
        $restaurant = Team::query()->where('is_personal', false)->where('id', (clone $query)->select('restaurant_id'))->lock($write)->firstOrFail();
        $offer = $query->where('restaurant_id', $restaurant->id)->visibleAt($this->clock->now())->firstOrFail();
        $this->gate->forUser($employee)->authorize('accessAsRecipient', $offer);

        return [$restaurant, $offer];
    }

    private function restoreAccess(Team $restaurant, EmployeeReactivation $offer): void
    {
        $roles = $offer->selectableRoles($restaurant, $this->permissions);
        if (! $roles) {
            throw new DomainException('The owner must update this request.');
        }
        $member = $restaurant->memberships()->findOrFail($offer->membership_id);
        $keys = ['restaurant_id' => $restaurant->id, 'membership_id' => $member->id];
        DB::table('role_delegations')->where($keys)->delete();
        DB::table('role_assignments')->where($keys)->delete();
        DB::table('role_assignments')->insert(array_map(fn (RoleSnapshot $role) => $keys + ['role_snapshot_id' => $role->id], $roles));
        $member->dashboard_entry_version++;
        $member->status = EmploymentStatus::Active;
        $member->save();
    }
}
