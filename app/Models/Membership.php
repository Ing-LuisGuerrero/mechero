<?php

namespace App\Models;

use App\Enums\EmploymentStatus;
use App\Enums\TeamRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $team_id
 * @property int $user_id
 * @property TeamRole $role
 * @property EmploymentStatus $status
 * @property int $dashboard_entry_version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 * @property-read User $user
 */
#[Fillable(['team_id', 'user_id', 'role', 'status'])]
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
        static::updated(function (Membership $membership) {
            if ($membership->wasChanged('status') && $membership->status !== EmploymentStatus::Active) {
                $membership->invalidateServiceEntry($membership->team->branches()->pluck('id')->all());
                EmployeeInvitation::cancelPending($membership->team_id, $membership->user_id);
                EmployeeReactivation::cancelPending($membership->team_id, $membership);
            }
        });
    }

    /** @param array<int, int> $branchIds */
    public function invalidateServiceEntry(array $branchIds): void
    {
        $version = (string) Str::uuid();
        DB::table('service_entry_versions')->upsert(array_map(fn (int $id) => [
            'membership_id' => $this->id, 'branch_id' => $id, 'version' => $version,
        ], $branchIds), ['branch_id', 'membership_id'], ['version']);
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

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => TeamRole::class,
            'status' => EmploymentStatus::class,
            'dashboard_entry_version' => 'integer',
        ];
    }
}
