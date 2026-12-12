<?php

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Models\Membership;
use App\Models\Team;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use LogicException;

final class EmploymentChanges
{
    public function __construct(private DatabaseClock $clock) {}

    /** The caller holds the restaurant lock and has confirmed the action. */
    public function record(Team $restaurant, Membership $target, string $event, string $attempt, string $revision, ?string $reason = null): void
    {
        if ($target->team_id !== $restaurant->id || $target->user_id === $restaurant->owner_id
            || $target->status === EmploymentStatus::Terminated) {
            throw new LogicException('This employment cannot be ended.');
        }
        $target->status = match ($event) {
            'terminated', 'departed' => EmploymentStatus::Terminated,
            'deactivated' => EmploymentStatus::Inactive,
            default => throw new LogicException('Unknown employment change.'),
        };
        $target->dashboard_entry_version++;
        $target->save();
        $key = ['restaurant_id' => $restaurant->id, 'membership_id' => $target->id];
        DB::table('role_delegations')->where($key)->delete();
        $roles = DB::table('role_assignments')->where($key)->orderBy('role_snapshot_id')->pluck('role_snapshot_id');
        $changedAt = $this->clock->now();
        $now = $changedAt->format('Y-m-d H:i:s.u');
        $deadline = null;
        if ($target->status === EmploymentStatus::Terminated) {
            $deadline = $changedAt->addMonthsNoOverflow(12)->format('Y-m-d H:i:s.u');
            // A return reuses the membership. Only open deactivations belong to this period.
            DB::table('employment_changes')->where($key)->where('event', 'deactivated')
                ->whereNull('retention_ends_at')->whereNotNull('historical_role_ids')->update(['retention_ends_at' => $deadline]);
        }
        $change = DB::table('employment_changes')->insertGetId($key + [
            'event' => $event, 'historical_role_ids' => $roles->toJson(JSON_THROW_ON_ERROR), 'retention_ends_at' => $deadline,
            'attempt' => $attempt, 'revision' => $revision, 'reason' => $reason !== null ? Crypt::encryptString($reason) : null,
            'created_at' => $now, 'deliver_at' => $now,
        ]);
        if ($event === 'departed') {
            DB::table('departure_owner_notices')->insert(['change_id' => $change, 'created_at' => $now, 'deliver_at' => $now]);
        }
    }
}
