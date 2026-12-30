<?php

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Models\Branch;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

class ServicePinRetries
{
    public function __construct(private DatabaseClock $clock, private EffectivePermissions $permissions) {}

    /**
     * Only call after validating the device and selection. Return a denial normally so failures commit.
     * A null result means no usable PIN or current selection was available for verification.
     *
     * @param  Closure(): ?bool  $verify
     */
    public function attempt(Team $restaurant, Branch $branch, User $employee, Closure $verify): bool
    {
        return DB::transaction(function () use ($restaurant, $branch, $employee, $verify) {
            if (! $this->permissions->hasAvailableServiceAccess($restaurant, $employee, $branch)) {
                return false;
            }

            // Serialize even the first two attempts, when no retry row exists yet.
            $member = $restaurant->memberships()->where('user_id', $employee->id)
                ->where('status', EmploymentStatus::Active)->lockForUpdate()->firstOrFail();
            $retries = DB::table('service_pin_retries')->where('membership_id', $member->id);
            $state = $retries->first();
            if ($state?->paused_until !== null && $this->clock->now()->lt(CarbonImmutable::parse($state->paused_until, 'UTC'))) {
                return false;
            }
            $verified = $verify();
            if ($verified === null) {
                return false;
            }
            if ($verified) {
                $retries->delete();

                return true;
            }

            $failures = $state?->paused_until === null ? ($state->failures ?? 0) + 1 : 1;
            DB::table('service_pin_retries')->updateOrInsert(['membership_id' => $member->id], [
                'failures' => $failures,
                'paused_until' => $failures === 5 ? $this->clock->now()->addMinutes(5)->format('Y-m-d H:i:s.u') : null,
            ]);

            return false;
        });
    }
}
