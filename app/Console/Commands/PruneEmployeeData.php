<?php

namespace App\Console\Commands;

use App\Enums\EmploymentStatus;
use App\Services\DatabaseClock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneEmployeeData extends Command
{
    protected $signature = 'employees:prune';

    protected $description = 'Erase expired employment history, notices and authentication records';

    public function handle(DatabaseClock $clock): void
    {
        $now = $clock->now();
        $current = $now->format('Y-m-d H:i:s.u');
        $cutoff = $now->subDays(30)->format('Y-m-d H:i:s.u');
        DB::table('terminal_request_budgets')->where('period', '<', $now->getTimestamp())->delete();
        DB::table('terminal_pairings')->where('expires_at', '<=', $current)->delete();
        DB::table('terminal_approval_sessions')->where('expires_at', '<=', $current)->delete();
        DB::table('service_approvals')->whereNotNull('pending_session')->where('expires_at', '<=', $current)->delete();
        DB::table('terminal_employee_sessions')->where('idle_expires_at', '<=', $current)->orWhere('absolute_expires_at', '<=', $current)->delete();
        DB::table('account_login_attempts')->where('expires_at', '<=', $current)->delete();
        foreach (['personal_service_login_attempts', 'personal_service_passkey_challenges'] as $proof) {
            DB::table($proof)->whereNotNull('completed_at')->orWhere('expires_at', '<=', $current)->delete();
        }
        DB::table('personal_service_sessions')->whereNotNull('ended_at')->orWhere('idle_expires_at', '<=', $current)
            ->orWhere('absolute_expires_at', '<=', $current)->delete();
        DB::table('service_terminals')->whereNotNull('credential_hash')->where(fn ($q) => $q
            ->whereNotNull('revoked_at')->orWhere('authorized_at', '<=', $cutoff))->update(['credential_hash' => null]);
        DB::table('service_terminals')->where('revoked_at', '<=', $cutoff)
            ->orWhere('authorized_at', '<=', $now->subDays(60)->format('Y-m-d H:i:s.u'))->delete();
        DB::table('service_pin_notices')->where('created_at', '<=', $cutoff)->delete();
        DB::table('departure_owner_notices')->where('created_at', '<=', $cutoff)->delete();
        DB::table('branch_readiness_notices')->where('created_at', '<=', $cutoff)->delete();
        DB::table('employment_changes')->where('created_at', '<=', $cutoff)
            ->where(fn ($q) => $q->whereNotNull('deliver_at')->orWhere('attempts', '>', 0))
            ->update(['deliver_at' => null, 'attempts' => 0]);

        foreach ([['employee_invitations', 'employee_invitation_notices', 'invitation_id'],
            ['employee_reactivations', 'reactivation_notices', 'reactivation_id']] as [$offers, $notices, $key]) {
            DB::transaction(function () use ($offers, $notices, $key, $cutoff) {
                $ended = DB::table($offers)->whereRaw('COALESCE(ended_at, expires_at) <= ?', [$cutoff]);
                // An outcome notice can be written a few microseconds after the offer ends.
                $due = DB::table($notices)->where('created_at', '<=', $cutoff)->orWhereIn($key, (clone $ended)->select('id'));
                // Keep only the opaque idempotency key. A replay must not create a new offer.
                DB::table('retired_offer_attempts')->insertOrIgnoreUsing(['attempt'],
                    DB::table($notices)->whereIn('id', (clone $due)->select('id'))
                        ->whereIn('event', ['issued', 'send', 'resent', 'resend'])->select('attempt'));
                $due->delete();
                $ended->delete();
            });
        }

        $restaurants = DB::table('employment_changes')->where('retention_ends_at', '<=', $current)
            ->distinct()->orderBy('restaurant_id')->pluck('restaurant_id');
        foreach ($restaurants as $restaurant) {
            DB::transaction(function () use ($restaurant, $current) {
                // Order against rehire, which reuses the membership and replaces its grants.
                DB::table('teams')->where('id', $restaurant)->lockForUpdate()->first();
                $expired = DB::table('employment_changes')->where('restaurant_id', $restaurant)->where('retention_ends_at', '<=', $current);
                $ending = (clone $expired)->whereIn('event', ['departed', 'terminated'])->pluck('membership_id');
                $expired->delete();
                $closed = DB::table('team_members')->where('team_id', $restaurant)->whereIn('id', $ending)
                    ->where('status', EmploymentStatus::Terminated)
                    ->whereNotIn('id', DB::table('employment_changes')->where('restaurant_id', $restaurant)->select('membership_id'));
                $members = (clone $closed)->pluck('id');
                foreach (['role_assignments', 'role_delegations', 'service_entry_versions', 'guest_approver_versions'] as $table) {
                    DB::table($table)->whereIn('membership_id', $members)->delete();
                }
                // Keep only the relationship key and entry barriers for PIN reuse, retry and fresh-login checks.
                $closed->update(['history_erased' => true, 'created_at' => null, 'updated_at' => null]);
            });
        }
    }
}
