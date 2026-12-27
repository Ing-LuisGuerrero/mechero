<?php

namespace App\Models;

use App\Concerns\HasOfferHistory;
use App\Enums\EmploymentStatus;
use App\Exceptions\ReactivationAttemptConflict;
use App\Services\EffectivePermissions;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $restaurant_id
 * @property int $membership_id
 * @property int|null $owner_id
 * @property int|null $employee_id
 * @property list<int> $previous_roles
 * @property list<int> $role_ids
 * @property int $revision
 * @property bool $needs_replacement
 * @property string $status
 * @property CarbonImmutable $expires_at
 */
class EmployeeReactivation extends Model
{
    use HasOfferHistory;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $attributes = ['revision' => 1, 'status' => 'pending'];

    protected function casts(): array
    {
        return ['previous_roles' => 'array', 'role_ids' => 'array', 'expires_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime', 'needs_replacement' => 'boolean'];
    }

    public static function cancelPending(int $restaurant, ?Membership $member = null): void
    {
        $query = self::query()->where('restaurant_id', $restaurant)->where('status', 'pending');
        if ($member) {
            $query->where(fn ($q) => $q->where('membership_id', $member->id)->orWhere('owner_id', $member->user_id));
        }
        self::cancelUnexpired($query);
    }

    /** @param Collection<int, Membership>|null $memberships Both participants read under the restaurant lock. */
    public function currentStatus(Team $restaurant, CarbonImmutable $now, ?Collection $memberships = null): string
    {
        if ($this->status !== 'pending') {
            return $this->status;
        }
        if ($now->gte($this->expires_at)) {
            return 'expired';
        }
        if ($restaurant->id !== $this->restaurant_id || $restaurant->withdrawn_at || $restaurant->owner_id !== $this->owner_id
            || $restaurant->owner_id === $this->employee_id) {
            return 'cancelled';
        }

        $memberships ??= $restaurant->memberships()->whereIn('user_id', [$this->owner_id, $this->employee_id])->get();
        $ownerEmployment = $memberships->firstWhere('user_id', $this->owner_id);
        $member = $memberships->find($this->membership_id);
        if (! $ownerEmployment || ! $restaurant->owner->can('manageEmployeeReactivations', [$restaurant, $ownerEmployment])
            || $member?->team_id !== $restaurant->id || $member->user_id !== $this->employee_id
            || $member->status !== EmploymentStatus::Inactive) {
            return 'cancelled';
        }

        return 'pending';
    }

    /** @param list<int> $roleIds */
    public function proposeRoles(array $roleIds): void
    {
        sort($roleIds);
        if ($this->exists) {
            if ($roleIds === $this->role_ids) {
                throw new DomainException('Select a different set or resend the existing request.');
            }
            $this->revision++;
            $this->needs_replacement = false;
        }
        $this->role_ids = $roleIds;
    }

    public function employeeRevision(): string
    {
        return hash_hmac('sha256', json_encode(['reactivation', $this->id, $this->employee_id, $this->revision, $this->role_ids], JSON_THROW_ON_ERROR), config('app.key'));
    }

    /** @return list<RoleSnapshot>|null */
    public function selectableRoles(Team $restaurant, EffectivePermissions $permissions): ?array
    {
        if ($this->needs_replacement) {
            return null;
        }

        $roles = RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->whereKey($this->role_ids)->orderBy('id')->get();
        if ($roles->isEmpty() || $roles->modelKeys() !== $this->role_ids || ! $roles->every(fn ($role) => $permissions->branchesAreSelectable($restaurant, $role->grants))) {
            return null;
        }

        return array_values($roles->all());
    }

    public function notice(string $event, string $attempt, CarbonImmutable $now): void
    {
        if (DB::table('retired_offer_attempts')->where('attempt', $attempt)->exists()) {
            throw new ReactivationAttemptConflict('This reactivation attempt has expired.');
        }
        $stamp = $now->format('Y-m-d H:i:s.u');
        $notice = ['reactivation_id' => $this->id, 'attempt' => $attempt, 'event' => $event];
        if (! DB::table('reactivation_notices')->insertOrIgnore($notice + ['created_at' => $stamp, 'deliver_at' => $stamp])
            && ! DB::table('reactivation_notices')->where($notice)->exists()) {
            throw new ReactivationAttemptConflict('This attempt was used for a different reactivation notice.');
        }
    }
}
