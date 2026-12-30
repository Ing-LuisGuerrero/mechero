<?php

namespace App\Services;

use App\Data\ApprovalInput;
use App\Data\Seating;
use App\Data\ServiceDevice;
use App\Enums\AccessPermission;
use App\Enums\ApprovalAction;
use App\Enums\EmploymentStatus;
use App\Enums\ExecutionLevel;
use App\Models\Branch;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

final readonly class GuestCountChanges
{
    public function __construct(private EffectivePermissions $permissions, private ServiceApprovers $approvers, private DatabaseClock $clock) {}

    /**
     * The session holds the restaurant and branch locks. Confirmations lock the request, then the
     * original visit, then the selected employee's PIN attempt. Never issue a reusable grant.
     *
     * @return array{updated: bool, approvalIssue?: string}
     */
    public function save(Team $restaurant, User $actor, Branch $branch, Seating|ApprovalInput $input, ?ServiceDevice $device): array
    {
        return DB::transaction(function () use ($restaurant, $actor, $branch, $input, $device) {
            if (! $branch->table_service || ! $this->permissions->hasAvailableServiceAccess($restaurant, $actor, $branch)
                || ! $this->permissions->has($restaurant, $actor, AccessPermission::ViewFloor, $branch)) {
                throw new AuthorizationException;
            }
            $member = $this->permissions->activeEmployment($restaurant, $actor) ?? throw new AuthorizationException;
            $level = $this->permissions->level($restaurant, $actor, AccessPermission::UpdateGuestCount, $branch);
            if ($input instanceof Seating && $level === ExecutionLevel::Allowed) {
                return ['updated' => $this->apply($branch, $member, $input) !== null];
            }
            if (! $device || $level !== ExecutionLevel::RequiresApproval) {
                throw new AuthorizationException;
            }
            $query = DB::table('service_approvals')->where('pending_session', $device->session);
            if ($input instanceof Seating) {
                $pending = (clone $query)->lockForUpdate()->first();
                if ($pending) {
                    // A personal login spans restaurants. Do not lock the origin or expose its details here.
                    $requester = $actor->teamMemberships()->where('status', EmploymentStatus::Active)->whereKey($pending->requested_by)->first();
                    $origin = $requester?->team()->where('is_personal', false)->whereNull('withdrawn_at')->first();
                    $originBranch = $origin?->branches()->whereKey($pending->branch_id)->first();
                    if ($originBranch && $this->permissions->has($origin, $actor, AccessPermission::AccessService, $originBranch)
                        && $this->permissions->has($origin, $actor, AccessPermission::ViewFloor, $originBranch)
                        && $this->permissions->level($origin, $actor, AccessPermission::UpdateGuestCount, $originBranch) === ExecutionLevel::RequiresApproval
                        && $this->currentReview($originBranch, $requester, $pending, false)) {
                        return ['updated' => false, 'approvalIssue' => 'pending'];
                    }
                    $query->where('id', $pending->id)->delete();
                }
                $review = $this->review($branch, $member, $input, true);
                if (! $review) {
                    return ['updated' => false];
                }
                $expires = $this->clock->now()->addMinutes(2);
                $created = DB::table('service_approvals')->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'branch_id' => $branch->id, 'requested_by' => $member->id,
                    'pending_session' => $device->session, 'device_hash' => $device->profile,
                    'expires_at' => ($device->deadline?->min($expires) ?? $expires)->format('Y-m-d H:i:s.u'),
                    'bill_id' => $input->visit, 'dining_table_id' => $input->table, 'revision' => $review['revision'],
                    'previous_count' => $input->previous, 'new_count' => $input->guests,
                ]);

                return $created ? ['updated' => false] : ['updated' => false, 'approvalIssue' => 'pending'];
            }

            $query->where('id', $input->approval)->where('requested_by', $member->id)->where('branch_id', $branch->id);
            $request = (clone $query)->lockForUpdate()->first();
            if (! $request) {
                return ['updated' => false, 'approvalIssue' => 'stale'];
            }
            if ($input->action === ApprovalAction::Dismiss) {
                $query->delete();

                return ['updated' => false];
            }
            $review = $this->currentReview($branch, $member, $request, true);
            if (! $review) {
                $query->delete();

                return ['updated' => false, 'approvalIssue' => 'stale'];
            }
            if ($input->action === ApprovalAction::Retry) {
                return ['updated' => false];
            }
            $approver = $this->approvers->verify($restaurant, $branch, $member, $input, $review['deadline']);
            $now = $this->clock->now();
            if ($now->gte($review['deadline'])) {
                $query->delete();

                return ['updated' => false, 'approvalIssue' => 'stale'];
            }
            if (! $approver) {
                return ['updated' => false, 'approvalIssue' => 'denied'];
            }
            $change = $this->apply($branch, $member, $review['seating'], $now);
            if ($change === null || $query->update([
                'approved_by' => $approver->id, 'approved_at' => $now->format('Y-m-d H:i:s.u'),
                'guest_count_change_id' => $change, 'pending_session' => null,
            ]) !== 1) {
                throw new LogicException('The locked guest change and approval must commit together.');
            }

            return ['updated' => true];
        });
    }

    /** @return array<string, mixed>|null */
    public function pending(Team $restaurant, User $actor, Branch $branch, ServiceDevice $device): ?array
    {
        $query = DB::table('service_approvals')->where('pending_session', $device->session)->where('branch_id', $branch->id);
        $request = $query->first();
        if (! $request) {
            return null;
        }
        $member = $this->permissions->activeEmployment($restaurant, $actor);
        $review = $member ? $this->currentReview($branch, $member, $request, false) : null;
        if (! $member || ! $review) {
            $query->where('id', $request->id)->delete();

            return null;
        }

        return [
            'id' => $request->id, 'requester' => $member->user->name, 'branch' => $branch->label(),
            'tableName' => $review['table'], 'table' => $request->dining_table_id, 'visit' => $request->bill_id,
            'previous' => $request->previous_count, 'guests' => $request->new_count,
            'remaining' => (int) $this->clock->now()->diffInMilliseconds($review['deadline']),
        ] + $this->approvers->choices($restaurant, $branch, $member, $request->id, $device->profile);
    }

    /** @return array{table: string, seating: Seating, deadline: CarbonImmutable}|null */
    private function currentReview(Branch $branch, Membership $member, stdClass $request, bool $lock): ?array
    {
        if ($member->id !== $request->requested_by || ! $branch->is_active || $branch->closed_at || ! $branch->table_service) {
            return null;
        }
        $seating = new Seating($request->dining_table_id, $request->new_count, $request->bill_id, $request->previous_count);
        $review = $this->review($branch, $member, $seating, $lock);
        $deadline = CarbonImmutable::parse($request->expires_at, 'UTC');
        if (! $review || $review['revision'] !== $request->revision || $this->clock->now()->gte($deadline)) {
            return null;
        }

        return ['table' => $review['table'], 'seating' => $seating, 'deadline' => $deadline];
    }

    /** @return array{table: string, revision: string}|null */
    private function review(Branch $branch, Membership $member, Seating $seating, bool $lock): ?array
    {
        $visit = $this->visit($branch, $member, $seating);
        $bill = ($lock ? $visit->lockForUpdate() : $visit)->first();
        if (! $bill) {
            return null;
        }
        $table = $branch->tables()->findOrFail($seating->table);
        // Reopening a branch, resuming orders or restoring a count must not revive a review.
        $revision = hash('sha256', json_encode([
            $branch->id, $branch->terminal_version, $branch->label(), $table->name, $table->renamed_at,
            $seating, $table->seating_version,
            $member->id, $member->user_id, $member->user->name, $member->service_employment_version,
            $bill->opened_at, $bill->checkout_version,
        ], JSON_THROW_ON_ERROR));

        return ['table' => $table->name, 'revision' => $revision];
    }

    private function visit(Branch $branch, Membership $member, Seating $seating): Builder
    {
        return DB::table('bills')->where('id', $seating->visit)->whereNull('visit_ended_at')->where('awaiting_payment', false)
            ->whereIn('dining_table_id', $branch->tables()->whereKey($seating->table)->select('id'))
            ->where('waiter_id', $member->id)->where('guest_count', $seating->previous);
    }

    private function apply(Branch $branch, Membership $member, Seating $seating, ?CarbonImmutable $approvedAt = null): ?int
    {
        if (! $this->visit($branch, $member, $seating)->update(['guest_count' => $seating->guests])) {
            return null;
        }

        DB::table('dining_tables')->where('id', $seating->table)->increment('seating_version');
        // Direct edits can wait for another order here. An approval already holds the visit lock.
        $changedAt = $approvedAt ?? $this->clock->now();

        return DB::table('guest_count_changes')->insertGetId([
            'bill_id' => $seating->visit, 'changed_by' => $member->id, 'changed_at' => $changedAt->format('Y-m-d H:i:s.u'),
            'previous_count' => $seating->previous, 'new_count' => $seating->guests,
        ]);
    }
}
