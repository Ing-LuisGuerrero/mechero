<?php

namespace App\Services;

use App\Enums\EmploymentAction;
use App\Enums\EmploymentStatus;
use App\Models\Membership;
use App\Models\Team;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use LogicException;
use SensitiveParameter;

final class EmploymentChanges
{
    public function __construct(private DatabaseClock $clock) {}

    /** The caller holds the restaurant lock and has confirmed the action. */
    public function record(
        Team $restaurant, Membership $target, EmploymentAction $action, string $attempt, string $revision,
        #[SensitiveParameter] ?string $reason = null,
    ): void {
        if ($target->team_id !== $restaurant->id || $target->user_id === null || $target->user_id === $restaurant->owner_id
            || ! $action->canApplyTo($target->status)) {
            throw new LogicException('This employment cannot be changed.');
        }
        if ($action === EmploymentAction::Depart && $reason !== null) {
            throw new LogicException('A voluntary departure cannot have an owner note.');
        }
        $target->status = $action->endsEmployment() ? EmploymentStatus::Terminated : EmploymentStatus::Inactive;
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
            DB::table('employment_changes')->where($key)->where('event', EmploymentAction::Deactivate->value)
                ->whereNull('retention_ends_at')->whereNotNull('historical_role_ids')->update(['retention_ends_at' => $deadline]);
        }
        $change = DB::table('employment_changes')->insertGetId($key + [
            'event' => $action->value, 'historical_role_ids' => $roles->toJson(JSON_THROW_ON_ERROR), 'retention_ends_at' => $deadline,
            'attempt' => $attempt, 'revision' => $revision, 'reason' => $reason !== null ? Crypt::encryptString($reason) : null,
            'created_at' => $now, 'deliver_at' => $now,
        ]);
        if ($action === EmploymentAction::Depart) {
            DB::table('departure_owner_notices')->insert(['change_id' => $change, 'created_at' => $now, 'deliver_at' => $now]);
        }
    }
}
