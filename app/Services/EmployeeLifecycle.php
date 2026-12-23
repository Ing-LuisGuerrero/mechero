<?php

namespace App\Services;

use App\Data\EmploymentConfirmation;
use App\Enums\EmploymentAction;
use App\Enums\EmploymentStatus;
use App\Models\EmployeeInvitation;
use App\Models\EmployeeReactivation;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use SensitiveParameter;

final readonly class EmployeeLifecycle
{
    private const CONFIRMATION_MINUTES = 5;

    public function __construct(
        private EffectivePermissions $permissions,
        private AccountConfirmation $confirmation,
        private EmploymentChanges $changes,
        private DatabaseClock $clock,
    ) {}

    public function ownerNote(Team $restaurant, User $owner, int $membership): ?string
    {
        return DB::transaction(function () use ($restaurant, $owner, $membership) {
            [$restaurant, $owner] = $this->lockContext($restaurant, $owner);
            $target = $this->employeeOf($restaurant, $owner, $membership);
            if ($target->status === EmploymentStatus::Active) {
                throw (new ModelNotFoundException)->setModel(Membership::class, $membership);
            }

            // Never fall back to a previous note when the latest change has none.
            $change = DB::table('employment_changes')->where('restaurant_id', $restaurant->id)
                ->where('membership_id', $target->id)->latest('id')->first(['reason', 'retention_ends_at']);
            if ($change?->reason === null || ($change->retention_ends_at !== null && $this->clock->now()->gte($change->retention_ends_at))) {
                return null;
            }

            return Crypt::decryptString($change->reason);
        });
    }

    public function authorize(Team $restaurant, User $actor, EmploymentAction $action, ?int $membership): void
    {
        DB::transaction(fn () => $this->participants($restaurant, $actor, $action, $membership, write: false));
    }

    /** @return array<string, mixed>|null */
    public function review(Team $restaurant, User $actor, EmploymentAction $action, ?int $membership, #[SensitiveParameter] string $binding): ?array
    {
        return DB::transaction(function () use ($restaurant, $actor, $action, $membership, $binding) {
            [$restaurant, $actor, $target] = $this->participants($restaurant, $actor, $action, $membership, write: false);
            if (! $action->canApplyTo($target->status)) {
                return null;
            }

            $review = [
                'employee' => $this->preview($restaurant, $target, $actor, $action, $binding, (string) Str::uuid()),
                'requiresMfa' => $action->endsEmployment() && $actor->hasEnabledTwoFactorAuthentication(),
            ];

            return $action === EmploymentAction::Depart
                ? $review + ['restaurant' => $restaurant->only('name', 'slug')]
                : $review + ['terminate' => $action === EmploymentAction::Terminate];
        });
    }

    /** Returns false when the same confirmation has already been applied. */
    public function confirm(
        Team $restaurant, User $actor, EmploymentAction $action, ?int $membership,
        #[SensitiveParameter] string $binding, #[SensitiveParameter] EmploymentConfirmation $input,
    ): bool {
        $result = DB::transaction(function () use ($restaurant, $actor, $action, $membership, $binding, $input): bool|AuthenticationException {
            [$restaurant, $actor, $target] = $this->participants($restaurant, $actor, $action, $membership, write: true);
            // A retry must never apply the old decision to a later employment period.
            $previous = DB::table('employment_changes')->where('attempt', $input->attempt)->first(['membership_id', 'event', 'revision']);
            if ($previous !== null) {
                if ($previous->membership_id !== $target->id || $previous->event !== $action->value || ! hash_equals($previous->revision, $input->revision)) {
                    throw new AuthorizationException;
                }

                return false;
            }

            $preview = $this->preview($restaurant, $target, $actor, $action, $binding, $input->attempt);
            if (! $action->canApplyTo($target->status) || ! hash_equals($preview['revision'], $input->revision)) {
                throw new DomainException($action === EmploymentAction::Depart
                    ? 'Your employment or pending requests changed. Review your departure again.'
                    : 'The employee or pending requests changed. Review the employee again.');
            }

            if ($action->endsEmployment()) {
                $password = $input->password ?? throw new InvalidArgumentException('A password is required to end employment.');
                try {
                    $this->confirmation->verify($actor, 'termination', $password, $input->code, $input->recoveryCode);
                } catch (AuthenticationException $error) {
                    // Commit the failed-attempt counter when the rate limiter shares this database.
                    return $error;
                }
                $expires = $this->clock->now()->addMinutes(self::CONFIRMATION_MINUTES);
            }

            $this->changes->record($restaurant, $target, $action, $input->attempt, $input->revision, $input->reason);
            if ($action === EmploymentAction::Depart && $actor->isCurrentTeam($restaurant)) {
                $actor->update(['current_team_id' => $actor->fallbackTeam()?->id]);
            }
            if (isset($expires) && $this->clock->now()->gte($expires)) {
                throw new AuthorizationException('Termination confirmation expired.');
            }

            return true;
        });
        if ($result instanceof AuthenticationException) {
            throw $result;
        }

        return $result;
    }

    /** @return array{Team, User} */
    private function lockContext(Team $restaurant, User $actor, ?EmploymentAction $write = null): array
    {
        // Match DashboardAccess's account-before-restaurant order, including for personal departures.
        $actor = User::query()->lock($write?->endsEmployment() ?? false)->findOrFail($actor->id);
        if (! $actor->hasVerifiedEmail()) {
            throw new AuthorizationException;
        }
        $restaurant = Team::query()->lock($write !== null)->findOrFail($restaurant->id);
        if ($restaurant->is_personal) {
            throw new AuthorizationException;
        }

        return [$restaurant, $actor];
    }

    /** @return array{Team, User, Membership} */
    private function participants(Team $restaurant, User $actor, EmploymentAction $action, ?int $membership, bool $write): array
    {
        if (($action === EmploymentAction::Depart) !== ($membership === null)) {
            throw new InvalidArgumentException('Only an owner action takes an employee membership.');
        }
        [$restaurant, $actor] = $this->lockContext($restaurant, $actor, $write ? $action : null);
        if ($membership === null) {
            if ($restaurant->owner_id === $actor->id) {
                throw new AuthorizationException;
            }
            $target = $restaurant->memberships()->where('user_id', $actor->id)->first() ?? throw new AuthorizationException;
            $target->setRelation('user', $actor);
        } else {
            $target = $this->employeeOf($restaurant, $actor, $membership);
            if ($target->user_id === null) {
                throw (new ModelNotFoundException)->setModel(Membership::class, $membership);
            }
            $target->load('user:id,name');
        }

        return [$restaurant, $actor, $target];
    }

    private function employeeOf(Team $restaurant, User $owner, int $membership): Membership
    {
        if ($restaurant->owner_id !== $owner->id || ! $this->permissions->activeEmployment($restaurant, $owner)) {
            throw new AuthorizationException;
        }
        $target = $restaurant->memberships()->findOrFail($membership);
        if ($target->user_id === $owner->id) {
            throw new AuthorizationException;
        }

        return $target;
    }

    /** @return array{membership: int, name: string, status: string, pending: int, reactivation: bool, attempt: string, revision: string} */
    private function preview(Team $restaurant, Membership $target, User $actor, EmploymentAction $action, #[SensitiveParameter] string $binding, string $attempt): array
    {
        $terminate = $action->endsEmployment();
        $binding = $action === EmploymentAction::Depart ? 'departure:'.$binding : $binding;
        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        $offers = EmployeeInvitation::query()->where('restaurant_id', $restaurant->id)->where('authorizer_id', $target->user_id)
            ->where('status', 'pending')->where('expires_at', '>', $now)->orderBy('id')->pluck('revision', 'id');
        $reactivation = $terminate ? EmployeeReactivation::query()->where('membership_id', $target->id)->where('status', 'pending')
            ->where('expires_at', '>', $now)->first(['id', 'revision']) : null;
        $state = [$terminate ? 'terminate' : 'deactivate', $binding, $attempt, $restaurant->id, $restaurant->name, $restaurant->owner_id,
            $actor->id, $terminate ? $actor->loginFingerprint() : null,
            $target->id, $target->user_id, $target->user->name, $target->status, $target->dashboard_entry_version, $offers, $reactivation];

        return ['membership' => $target->id, 'name' => $target->user->name, 'status' => $target->status->value, 'pending' => $offers->count(),
            'reactivation' => $reactivation !== null,
            'attempt' => $attempt, 'revision' => hash_hmac('sha256', json_encode($state, JSON_THROW_ON_ERROR), config('app.key'))];
    }
}
