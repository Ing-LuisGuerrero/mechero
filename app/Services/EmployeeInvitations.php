<?php

namespace App\Services;

use App\Enums\AccessPermission;
use App\Enums\EmploymentStatus;
use App\Models\EmployeeInvitation;
use App\Models\RoleSnapshot;
use App\Models\Team;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Internal transitions. Callers must authenticate the Dashboard actor or personal account separately. */
class EmployeeInvitations
{
    public function __construct(
        private EffectivePermissions $permissions,
        private DatabaseClock $clock,
        private Gate $gate,
    ) {}

    public function issue(Team $restaurant, User $actor, string $email, int $roleId, string $attempt): int
    {
        $email = strtolower(trim($email));
        Validator::make(compact('email', 'attempt'), ['email' => 'required|email|max:255', 'attempt' => 'required|uuid'])->validate();

        return DB::transaction(function () use ($restaurant, $actor, $email, $roleId, $attempt) {
            $restaurant = $this->lockRestaurant($restaurant);
            $role = $this->authorizeOffer($restaurant, $actor, $roleId, 'inviteEmployees');
            $prior = DB::table('employee_invitation_notices')->where('attempt', $attempt)->first();
            if ($prior) {
                if ($prior->event !== 'issued' || $prior->actor_id !== $actor->id || $prior->role_snapshot_id !== $roleId
                    || ! EmployeeInvitation::query()->where('restaurant_id', $restaurant->id)->where('email', $email)->whereKey($prior->invitation_id)->exists()) {
                    throw new DomainException('This attempt was used for a different invitation.');
                }

                return $prior->invitation_id;
            }
            $this->requireEligibleEmail($restaurant, $email);
            $pending = EmployeeInvitation::query()->where('restaurant_id', $restaurant->id)->where('email', $email)->where('status', 'pending')->first();
            if ($pending && $this->stillPending($restaurant, $pending)) {
                throw new DomainException('An invitation is already pending for this email.');
            }
            $invitation = EmployeeInvitation::query()->create([
                'restaurant_id' => $restaurant->id, 'email' => $email, 'inviter_id' => $actor->id,
                'authorizer_id' => $actor->id, 'authorized_as_owner' => $restaurant->owner_id === $actor->id,
                'role_snapshot_id' => $role->id, 'expires_at' => $this->clock->now()->addDays(3),
            ]);
            $this->notice($invitation, 'issued', $actor, $attempt);

            return $invitation->id;
        });
    }

    public function replaceRole(Team $restaurant, User $actor, int $id, int $revision, int $roleId): string
    {
        return DB::transaction(function () use ($restaurant, $actor, $id, $revision, $roleId) {
            $restaurant = $this->lockRestaurant($restaurant);
            $invitation = $this->forAdministrator($restaurant, $actor, $id, $revision);
            if ($invitation->status !== 'pending') {
                return $invitation->status;
            }
            $this->authorizeOffer($restaurant, $actor, $roleId, 'administerInvitations');
            $this->requireEligibleEmail($restaurant, $invitation->email);
            if ($roleId === $invitation->role_snapshot_id) {
                throw new DomainException('Choose a different role.');
            }
            $invitation->role_snapshot_id = $roleId;
            $invitation->needs_replacement = false;
            $invitation->authorizer_id = $actor->id;
            $invitation->authorized_as_owner = $actor->id === $restaurant->owner_id;
            $invitation->revision++;
            $invitation->save();

            return $invitation->status;
        });
    }

    public function resend(Team $restaurant, User $actor, int $id, int $revision, string $attempt): string
    {
        Validator::make(compact('attempt'), ['attempt' => 'required|uuid'])->validate();

        return DB::transaction(function () use ($restaurant, $actor, $id, $revision, $attempt) {
            $restaurant = $this->lockRestaurant($restaurant);
            $invitation = $this->forAdministrator($restaurant, $actor, $id, $revision);
            if ($invitation->status === 'pending') {
                $this->authorizeOffer($restaurant, $actor, $invitation->role_snapshot_id, 'administerInvitations');
                if ($invitation->needs_replacement) {
                    throw new DomainException('The invitation needs a replacement role.');
                }
                $this->requireEligibleEmail($restaurant, $invitation->email);
                $this->notice($invitation, 'resent', $actor, $attempt);
            }

            return $invitation->status;
        });
    }

    public function cancel(Team $restaurant, User $actor, int $id, int $revision): string
    {
        return DB::transaction(function () use ($restaurant, $actor, $id, $revision) {
            $restaurant = $this->lockRestaurant($restaurant);
            $invitation = $this->forAdministrator($restaurant, $actor, $id, $revision);
            if ($invitation->status === 'pending') {
                $invitation->status = 'cancelled';
                $invitation->save();
            }

            return $invitation->status;
        });
    }

    /** @return list<array<string, mixed>> */
    public function directory(Team $restaurant, User $actor): array
    {
        return DB::transaction(function () use ($restaurant, $actor) {
            $restaurant = Team::query()->where('is_personal', false)->sharedLock()->findOrFail($restaurant->id);
            $this->gate->forUser($actor)->authorize('viewInvitations', $restaurant);

            $closed = $restaurant->closedBranchIds();

            return array_values(EmployeeInvitation::query()->where('restaurant_id', $restaurant->id)->visibleAt($this->clock->now())->with(['role', 'authorizer'])
                ->orderByDesc('id')->get()->map(function (EmployeeInvitation $offer) use ($restaurant, $closed) {
                    $status = $this->currentStatus($restaurant, $offer);

                    return [
                        'id' => $offer->id, 'email' => $offer->email, 'revision' => $offer->revision,
                        'role' => $offer->role->only('id', 'name'), 'expires_at' => $offer->expires_at,
                        'status' => $status,
                        'needsReplacement' => $status === 'pending' && ($offer->needs_replacement || $offer->role->namesClosedBranch($closed)),
                    ];
                })->all());
        });
    }

    /** @return list<array{id: int, name: string}> */
    public function pendingFor(User $recipient): array
    {
        return DB::transaction(function () use ($recipient) {
            $recipient = User::query()->sharedLock()->find($recipient->id);
            if (! $recipient?->hasVerifiedEmail()) {
                return [];
            }

            $pending = EmployeeInvitation::query()->where('email', strtolower($recipient->email))->where('status', 'pending')
                ->where('expires_at', '>', $this->clock->now()->format('Y-m-d H:i:s.u'));
            $restaurants = Team::query()->where('is_personal', false)->whereNull('withdrawn_at')
                ->whereIn('id', (clone $pending)->select('restaurant_id'))->orderBy('id')->sharedLock()->get()->keyBy('id');
            if ($restaurants->isEmpty()) {
                return [];
            }

            // A role replacement or cancellation may have committed while we waited for the restaurants.
            $offers = $pending->whereIn('restaurant_id', $restaurants->modelKeys())
                ->with(['role', 'authorizer'])->orderBy('expires_at')->get();
            $links = [];
            foreach ($offers as $offer) {
                $restaurant = $restaurants[$offer->restaurant_id];
                if ($recipient->can('accessAsRecipient', $offer) && $this->currentStatus($restaurant, $offer) === 'pending') {
                    $links[] = ['id' => $offer->id, 'name' => $restaurant->name];
                }
            }

            return $links;
        });
    }

    public function restaurantForRecipient(User $recipient, int $id): Team
    {
        $invitation = EmployeeInvitation::query()->where('email', strtolower($recipient->email))
            ->visibleAt($this->clock->now())->findOrFail($id);
        $this->gate->forUser($recipient)->authorize('accessAsRecipient', $invitation);

        return Team::query()->where('is_personal', false)->findOrFail($invitation->restaurant_id);
    }

    /** @return array<string, mixed> */
    public function review(Team $restaurant, User $recipient, int $id): array
    {
        return DB::transaction(function () use ($restaurant, $recipient, $id) {
            $recipient = User::query()->sharedLock()->findOrFail($recipient->id);
            $restaurant = $this->lockRestaurant($restaurant);
            $invitation = $this->forRecipient($restaurant, $recipient, $id);
            if (! $this->stillPending($restaurant, $invitation)) {
                return ['status' => $invitation->status];
            }
            $role = $invitation->role;

            return [
                'status' => 'pending', 'revision' => $this->reviewKey($invitation, $recipient), 'expires_at' => $invitation->expires_at,
                'restaurant' => $restaurant->only('id', 'name'),
                'inviter' => $invitation->inviter_id === null ? 'Deleted account' : User::query()->findOrFail($invitation->inviter_id)->name,
                'authorizer' => $invitation->authorizer_id === $invitation->inviter_id ? null : $invitation->authorizer->name,
                'role' => ['id' => $role->id, 'name' => $role->name, 'template' => $role->template->value,
                    'grants' => EmployeeAccessDirectory::grantView($role->grants, $restaurant->branchLabels(), $restaurant)],
                'dashboard' => isset($role->grants[AccessPermission::AccessDashboard->value]),
                'service' => isset($role->grants[AccessPermission::AccessService->value]),
                'selectable' => $this->selectable($restaurant, $invitation),
            ];
        });
    }

    public function respond(Team $restaurant, User $recipient, int $id, string $revision, bool $accept): string
    {
        return DB::transaction(function () use ($restaurant, $recipient, $id, $revision, $accept) {
            $recipient = User::query()->sharedLock()->findOrFail($recipient->id);
            $restaurant = $this->lockRestaurant($restaurant);
            $invitation = $this->forRecipient($restaurant, $recipient, $id);
            if (! $this->stillPending($restaurant, $invitation)) {
                return $invitation->status;
            }
            if (! hash_equals($this->reviewKey($invitation, $recipient), $revision)) {
                throw new DomainException('The offered role changed. Review the invitation again.');
            }
            if ($accept) {
                $this->requireEligibleEmail($restaurant, $invitation->email);
                if (! $this->selectable($restaurant, $invitation)) {
                    throw new DomainException('The invitation needs a replacement role.');
                }
                $employment = $restaurant->memberships()->firstOrNew(['user_id' => $recipient->id]);
                if ($restaurant->owner_id === $recipient->id || ($employment->exists && $employment->status !== EmploymentStatus::Terminated)) {
                    throw new DomainException('An existing employment cannot be changed by invitation.');
                }
                if ($employment->exists) {
                    foreach (['role_assignments', 'role_delegations'] as $table) {
                        DB::table($table)->where('restaurant_id', $restaurant->id)->where('membership_id', $employment->id)->delete();
                    }
                    $employment->dashboard_entry_version++;
                    $employment->history_erased = false;
                }
                $employment->status = EmploymentStatus::Active;
                $employment->save();
                DB::table('role_assignments')->insert(['restaurant_id' => $restaurant->id, 'membership_id' => $employment->id, 'role_snapshot_id' => $invitation->role_snapshot_id]);
            }
            $invitation->respondent_id = $recipient->id;
            $invitation->status = $accept ? 'accepted' : 'declined';
            $invitation->save();
            $this->notice($invitation, $invitation->status, $recipient, (string) Str::uuid(), $restaurant->owner_id);
            if ($this->clock->now()->gte($invitation->expires_at)) {
                throw new DomainException('This invitation expired before your response was saved.');
            }

            return $invitation->status;
        });
    }

    /** Called inside the restaurant mutation, before a later grant can restore authority. */
    public function recheckAuthorizer(Team $restaurant, User $actor): void
    {
        $offers = EmployeeInvitation::query()->where('restaurant_id', $restaurant->id)->where('authorizer_id', $actor->id)
            ->where('status', 'pending')->with(['authorizer', 'role'])->get();
        foreach ($offers as $offer) {
            $this->stillPending($restaurant, $offer);
        }
    }

    private function stillPending(Team $restaurant, EmployeeInvitation $invitation): bool
    {
        $status = $this->currentStatus($restaurant, $invitation);
        if ($status !== $invitation->status) {
            $invitation->status = $status;
            $invitation->save();
        }

        return $status === 'pending';
    }

    private function currentStatus(Team $restaurant, EmployeeInvitation $invitation): string
    {
        if ($invitation->status !== 'pending') {
            return $invitation->status;
        }
        if ($this->clock->now()->gte($invitation->expires_at)) {
            return 'expired';
        }
        $ability = $invitation->revision === 1 ? 'inviteEmployees' : 'administerInvitations';
        if ($restaurant->withdrawn_at !== null || ($invitation->authorized_as_owner && $restaurant->owner_id !== $invitation->authorizer_id)
            || ! $invitation->authorizer->can($ability, [$restaurant, $invitation->role])) {
            return 'cancelled';
        }

        return 'pending';
    }

    private function forAdministrator(Team $restaurant, User $actor, int $id, int $revision): EmployeeInvitation
    {
        $this->gate->forUser($actor)->authorize('administerInvitations', $restaurant);
        $invitation = EmployeeInvitation::query()->where('restaurant_id', $restaurant->id)->visibleAt($this->clock->now())->findOrFail($id);
        if ($this->stillPending($restaurant, $invitation) && $invitation->revision !== $revision) {
            throw new DomainException('The offered role changed. Review the invitation again.');
        }

        return $invitation;
    }

    private function forRecipient(Team $restaurant, User $recipient, int $id): EmployeeInvitation
    {
        $invitation = EmployeeInvitation::query()->where('restaurant_id', $restaurant->id)->visibleAt($this->clock->now())->findOrFail($id);
        $this->gate->forUser($recipient)->authorize('accessAsRecipient', $invitation);

        return $invitation;
    }

    public function canSendOffer(Team $restaurant, EmployeeInvitation $invitation): bool
    {
        return $invitation->restaurant_id === $restaurant->id
            && $this->currentStatus($restaurant, $invitation) === 'pending'
            && $this->selectable($restaurant, $invitation)
            && $this->eligibleEmail($restaurant, $invitation->email);
    }

    private function selectable(Team $restaurant, EmployeeInvitation $invitation): bool
    {
        return ! $invitation->needs_replacement && $this->permissions->branchesAreSelectable($restaurant, $invitation->role->grants);
    }

    private function eligibleEmail(Team $restaurant, string $email): bool
    {
        return $restaurant->memberships()->where('status', '!=', EmploymentStatus::Terminated)
            ->whereHas('user', fn ($query) => $query->whereRaw('lower(email) = ?', [$email]))->doesntExist();
    }

    private function requireEligibleEmail(Team $restaurant, string $email): void
    {
        if (! $this->eligibleEmail($restaurant, $email)) {
            throw new DomainException('An existing employment cannot be changed by invitation.');
        }
    }

    private function reviewKey(EmployeeInvitation $invitation, User $recipient): string
    {
        return hash_hmac('sha256', "employee-invitation:$invitation->id:$invitation->revision:$recipient->id", config('app.key'));
    }

    /** @param 'inviteEmployees'|'administerInvitations' $ability */
    private function authorizeOffer(Team $restaurant, User $actor, int $roleId, string $ability): RoleSnapshot
    {
        $role = RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->findOrFail($roleId);
        if ($restaurant->withdrawn_at !== null) {
            throw new AuthorizationException;
        }
        $this->gate->forUser($actor)->authorize($ability, [$restaurant, $role]);
        if (! $this->permissions->branchesAreSelectable($restaurant, $role->grants)) {
            throw new DomainException('Every named branch must be selectable in this restaurant.');
        }

        return $role;
    }

    private function lockRestaurant(Team $restaurant): Team
    {
        return Team::query()->where('is_personal', false)->lockForUpdate()->findOrFail($restaurant->id);
    }

    private function notice(EmployeeInvitation $invitation, string $event, User $actor, string $attempt, ?int $recipientId = null): void
    {
        if (DB::table('retired_offer_attempts')->where('attempt', $attempt)->exists()) {
            throw new DomainException('This invitation attempt has expired. Review a new invitation.');
        }
        $notice = [
            'attempt' => $attempt, 'invitation_id' => $invitation->id, 'event' => $event, 'actor_id' => $actor->id,
            'recipient_id' => $recipientId, 'role_snapshot_id' => $invitation->role_snapshot_id, 'revision' => $invitation->revision,
        ];
        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        if (! DB::table('employee_invitation_notices')->insertOrIgnore($notice + ['created_at' => $now, 'deliver_at' => $now])
            && ! DB::table('employee_invitation_notices')->where($notice)->exists()) {
            throw new DomainException('This attempt was used for a different invitation.');
        }
    }
}
