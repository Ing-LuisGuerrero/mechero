<?php

namespace App\Services;

use App\Enums\EmploymentAction;
use App\Enums\EmploymentStatus;
use App\Models\EmployeeInvitation;
use App\Models\EmployeeReactivation;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use SensitiveParameter;

final class DeleteAccount
{
    public function __construct(
        private AccountSecondFactor $secondFactor,
        private EmploymentChanges $changes,
        private DatabaseClock $clock,
    ) {}

    /** @return array<string, mixed> */
    public function review(User $actor, #[SensitiveParameter] string $session): array
    {
        $actor = User::query()->findOrFail($actor->id);
        if (Team::withTrashed()->where('owner_id', $actor->id)->exists()) {
            return ['blocked' => 'You cannot delete your account while you own a restaurant.'];
        }
        if (! $actor->hasVerifiedEmail()) {
            return ['blocked' => 'Verify your email address before deleting your account.'];
        }

        return $this->consequences($actor, $session, (string) Str::uuid());
    }

    public function confirm(
        User $actor, #[SensitiveParameter] string $session, string $attempt, string $revision,
        #[SensitiveParameter] string $password, #[SensitiveParameter] ?string $code, #[SensitiveParameter] ?string $recoveryCode,
    ): void {
        DB::transaction(function () use ($actor, $session, $attempt, $revision, $password, $code, $recoveryCode) {
            $user = User::query()->lockForUpdate()->findOrFail($actor->id);
            if (! $user->hasVerifiedEmail()) {
                throw new AuthorizationException;
            }
            // Use the same account-before-restaurant order as acceptance and voluntary departure.
            $restaurants = Team::withTrashed()->where('owner_id', $user->id)
                ->orWhereIn('id', $user->teamMemberships()->select('team_id'))
                ->orWhereIn('id', EmployeeInvitation::query()->select('restaurant_id')->where('email', $user->email)
                    ->orWhere('respondent_id', $user->id)->orWhere('inviter_id', $user->id)->orWhere('authorizer_id', $user->id))
                ->orWhereIn('id', EmployeeReactivation::query()->select('restaurant_id')->where('owner_id', $user->id))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($restaurants->contains('owner_id', $user->id)) {
                throw new DomainException('You cannot delete your account while you own a restaurant.');
            }
            $review = $this->consequences($user, $session, $attempt);
            if (! hash_equals($review['revision'], $revision)) {
                throw new DomainException('Your account or restaurant access changed. Review the details again.');
            }
            if (! Hash::check($password, $user->password)) {
                throw new AuthorizationException;
            }
            $this->secondFactor->verify($user, $code, $recoveryCode);
            $expires = $this->clock->now()->addMinutes(5);
            $members = $user->teamMemberships()->orderBy('team_id')->lockForUpdate()->get();
            $ids = [];
            foreach ($members as $member) {
                $ids[] = $member->id;
                if ($member->status !== EmploymentStatus::Terminated) {
                    $this->changes->record($restaurants->get($member->team_id), $member, EmploymentAction::Depart, (string) Str::uuid(), $revision);
                }
            }
            $this->eraseReferences($user, $ids);
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            // Passkeys, outstanding account proofs and both employee session families cascade.
            $user->delete();
            if ($this->clock->now()->gte($expires)) {
                throw new DomainException('Confirmation expired. Verify your account again.');
            }
        });
    }

    /** @return array<string, mixed> */
    private function consequences(User $user, #[SensitiveParameter] string $session, string $attempt): array
    {
        $employments = Membership::query()->join('teams', 'teams.id', '=', 'team_members.team_id')
            ->where('user_id', $user->id)->where('status', '!=', EmploymentStatus::Terminated)
            ->orderBy('team_id')->toBase()->get(['team_members.id', 'team_id', 'name', 'status', 'dashboard_entry_version', 'service_employment_version']);
        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        $invitations = EmployeeInvitation::query()->where('status', 'pending')->where('expires_at', '>', $now)
            ->where(fn ($query) => $query->where('email', $user->email)->orWhere('authorizer_id', $user->id))
            ->orderBy('id')->toBase()->get(['id', 'revision']);
        $reactivations = EmployeeReactivation::query()->where('status', 'pending')->where('expires_at', '>', $now)
            ->where(fn ($query) => $query->where('employee_id', $user->id)->orWhere('owner_id', $user->id))
            ->orderBy('id')->toBase()->get(['id', 'revision']);
        $state = ['delete-account', $user->id, $user->loginFingerprint(), $session, $attempt, $employments, $invitations, $reactivations];

        return [
            'attempt' => $attempt, 'revision' => hash_hmac('sha256', json_encode($state, JSON_THROW_ON_ERROR), config('app.key')),
            'requiresMfa' => $user->hasEnabledTwoFactorAuthentication(),
            'restaurants' => $employments->map(fn ($member) => ['name' => $member->name, 'status' => $member->status]),
            'pending' => $invitations->count() + $reactivations->count(),
        ];
    }

    /** @param list<int> $members */
    private function eraseReferences(User $user, array $members): void
    {
        $now = $this->clock->now();
        $offers = EmployeeInvitation::query()->where('email', $user->email)->orWhere('respondent_id', $user->id)
            ->orWhere('authorizer_id', $user->id)->get();
        foreach ($offers as $offer) {
            if ($offer->status === 'pending') {
                $offer->status = $now->gte($offer->expires_at) ? 'expired' : 'cancelled';
            }
            if ($offer->email === $user->email || $offer->respondent_id === $user->id) {
                $offer->email = 'Deleted account';
                $offer->respondent_id = null;
            }
            $offer->save();
        }
        foreach (['service_pins', 'service_pin_notices', 'service_pin_retries'] as $table) {
            DB::table($table)->whereIn('membership_id', $members)->delete();
        }
        DB::table('employment_changes')->whereIn('membership_id', $members)->update(['reason' => null, 'deliver_at' => null]);
        foreach ([
            'employee_invitations' => ['inviter_id', 'authorizer_id'],
            'employee_invitation_notices' => ['actor_id', 'recipient_id'],
            'employee_reactivations' => ['owner_id', 'employee_id'],
            'team_members' => ['user_id'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                DB::table($table)->where($column, $user->id)->update([$column => null]);
            }
        }
    }
}
