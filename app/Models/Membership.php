<?php

namespace App\Models;

use App\Enums\EmploymentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $team_id
 * @property int|null $user_id
 * @property EmploymentStatus $status
 * @property bool $history_erased
 * @property int $dashboard_entry_version
 * @property int $assignment_version
 * @property int $delegation_version
 * @property string|null $service_employment_version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 * @property-read User $user
 */
#[Fillable(['team_id', 'user_id', 'status'])]
#[Hidden(['service_employment_version', 'assignedRoles'])]
class Membership extends Pivot
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'team_members';

    /**
     * Indicates if the IDs are auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = true;

    protected static function booted(): void
    {
        static::updating(function (Membership $membership) {
            // A session started while away must not become valid on return, even for a future branch.
            if ($membership->isDirty('status')) {
                $membership->service_employment_version = (string) Str::uuid();
            }
        });

        static::updated(function (Membership $membership) {
            if ($membership->wasChanged('status') && $membership->status !== EmploymentStatus::Active) {
                EmployeeInvitation::cancelPending($membership->team_id, $membership->user_id);
                EmployeeReactivation::cancelPending($membership->team_id, $membership);
                if ($membership->status === EmploymentStatus::Terminated) {
                    DB::table('service_pins')->where('membership_id', $membership->id)->update(['invalidated' => true]);
                }
            }
        });
    }

    /** @return array{revision: string, selected: list<int>} */
    public function delegationSelection(): array
    {
        $ids = DB::table('role_delegations')->where('restaurant_id', $this->team_id)
            ->where('membership_id', $this->id)->orderBy('role_snapshot_id')->pluck('role_snapshot_id')->all();

        return [
            'revision' => hash('sha256', json_encode([$this->team_id, $this->id, $this->dashboard_entry_version, $this->delegation_version, $ids], JSON_THROW_ON_ERROR)),
            'selected' => array_values($ids),
        ];
    }

    /**
     * @param  array<int, int|string>  $roleIds
     * @param  array<int, string>  $branchLabels
     * @param  array<int, int|string>  $closedBranchIds
     */
    public function assignmentRevision(array $roleIds, array $branchLabels, array $closedBranchIds): string
    {
        sort($roleIds);
        sort($closedBranchIds);

        return hash('sha256', json_encode([
            $this->id, $this->dashboard_entry_version, $this->assignment_version,
            $roleIds, $branchLabels, $closedBranchIds,
        ], JSON_THROW_ON_ERROR));
    }

    /** @param array{entry: list<int>, requests: list<int>, approvers: list<int>} $branches */
    public function invalidateServiceAccess(array $branches): void
    {
        // Restoring access must not revive a previous session or a selection on someone else's screen.
        foreach (['service_entry_versions' => $branches['entry'], 'guest_approver_versions' => $branches['approvers']] as $table => $ids) {
            if ($ids) {
                $version = (string) Str::uuid();
                DB::table($table)->upsert(array_map(fn (int $id) => [
                    'membership_id' => $this->id, 'branch_id' => $id, 'version' => $version,
                ], $ids), ['branch_id', 'membership_id'], ['version']);
            }
        }
        if ($branches['requests']) {
            DB::table('service_approvals')->where('requested_by', $this->id)->whereNotNull('pending_session')
                ->whereIn('branch_id', $branches['requests'])->delete();
        }
    }

    /**
     * Get the team that the membership belongs to.
     *
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Get the user that belongs to this membership.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsToMany<RoleSnapshot, $this> */
    public function assignedRoles(): BelongsToMany
    {
        return $this->belongsToMany(RoleSnapshot::class, 'role_assignments', 'membership_id', 'role_snapshot_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => EmploymentStatus::class,
            'dashboard_entry_version' => 'integer',
        ];
    }
}
