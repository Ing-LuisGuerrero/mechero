<?php

namespace App\Services;

use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use SensitiveParameter;

final class ManageServicePin
{
    public function __construct(
        private EffectivePermissions $permissions,
        private AccountSecondFactor $secondFactor,
        private ServicePinStore $pins,
        private DatabaseClock $clock,
    ) {}

    /** @return array{attempt: string, revision: string, replacing: bool} */
    public function review(Team $restaurant, User $employee, #[SensitiveParameter] string $session): array
    {
        return DB::transaction(function () use ($restaurant, $employee, $session) {
            $employee = User::query()->sharedLock()->findOrFail($employee->id);
            $member = $this->eligible($restaurant, $employee, false);

            return $this->reviewedState($restaurant, $employee, $member, $session, (string) Str::uuid());
        });
    }

    public function save(
        Team $restaurant, User $employee, #[SensitiveParameter] string $session, string $attempt, string $revision,
        #[SensitiveParameter] string $pin, #[SensitiveParameter] string $password,
        #[SensitiveParameter] ?string $code, #[SensitiveParameter] ?string $recoveryCode,
    ): void {
        DB::transaction(function () use ($restaurant, $employee, $session, $attempt, $revision, $pin, $password, $code, $recoveryCode) {
            $actor = User::query()->lockForUpdate()->findOrFail($employee->id);
            $current = Team::query()->sharedLock()->findOrFail($restaurant->id);
            $member = $this->eligible($current, $actor, true);
            $review = $this->reviewedState($current, $actor, $member, $session, $attempt);
            if (! hash_equals($review['revision'], $revision)) {
                throw new DomainException('Your account or Service PIN changed. Review the current details and try again.');
            }
            if (! Hash::check($password, $actor->password)) {
                throw new AuthenticationException;
            }
            try {
                $this->secondFactor->verify($actor, $code, $recoveryCode);
            } catch (AuthorizationException) {
                throw new AuthenticationException;
            }
            $expires = $this->clock->now()->addMinutes(5);
            $first = $this->pins->replace($member, $pin);
            $now = $this->clock->now()->format('Y-m-d H:i:s.u');
            DB::table('service_pin_notices')->insert([
                'membership_id' => $member->id, 'revision' => $revision, 'event' => $first ? 'set' : 'replaced',
                'created_at' => $now, 'deliver_at' => $now,
            ]);
            if ($this->clock->now()->gte($expires)) {
                throw new DomainException('Confirmation expired. Verify your account again.');
            }
        });
    }

    private function eligible(Team $restaurant, User $employee, bool $writing): Membership
    {
        if (! $employee->hasVerifiedEmail() || ! $this->permissions->hasServiceAccessForPinPreparation($restaurant, $employee)) {
            throw new AuthorizationException;
        }

        return $restaurant->memberships()->where('user_id', $employee->id)->lock($writing)->sole();
    }

    /** @return array{attempt: string, revision: string, replacing: bool} */
    private function reviewedState(Team $restaurant, User $actor, Membership $member, #[SensitiveParameter] string $session, string $attempt): array
    {
        $pin = DB::table('service_pins')->where('membership_id', $member->id)->first(['version', 'invalidated']);
        $state = ['service-pin', $actor->id, $actor->employee_session_version, $actor->email, $actor->two_factor_confirmed_at,
            $session, $attempt, $restaurant->id, $restaurant->name, $member->id, $member->service_employment_version, $pin];

        return ['attempt' => $attempt, 'revision' => hash_hmac('sha256', json_encode($state, JSON_THROW_ON_ERROR), config('app.key')),
            'replacing' => $pin !== null];
    }
}
