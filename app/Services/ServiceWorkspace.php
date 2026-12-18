<?php

namespace App\Services;

use App\Data\Seating;
use App\Enums\AccessPermission;
use App\Models\Branch;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class ServiceWorkspace
{
    public function __construct(private EffectivePermissions $permissions, private DatabaseClock $clock) {}

    /**
     * Both session types hold the restaurant and branch locks through seating and the resulting floor read.
     * The unique active visit index settles competing inserts without locking unrelated tables.
     *
     * @return array{sections: list<string>, tables?: list<array<string, mixed>>, canOpen?: bool, opened: bool}
     */
    public function openBill(Team $restaurant, User $actor, Branch $branch, Seating $seating): array
    {
        if (! $this->permissions->hasAvailableServiceAccess($restaurant, $actor, $branch)
            || ! $this->canViewFloor($restaurant, $actor, $branch)
            || ! $this->permissions->has($restaurant, $actor, AccessPermission::OpenBill, $branch)) {
            throw new AuthorizationException;
        }
        $member = $restaurant->memberships()->where('user_id', $actor->id)->sole();
        $opened = $branch->tables()->whereKey($seating->table)->whereNotNull('applied_at')->where('is_active', true)->exists()
            && DB::table('bills')->insertOrIgnore([
                'dining_table_id' => $seating->table, 'guest_count' => $seating->guests,
                'opened_by' => $member->id, 'waiter_id' => $member->id,
                'opened_at' => $this->clock->now()->format('Y-m-d H:i:s.u'),
            ]) === 1;

        return ['opened' => $opened] + $this->sections($restaurant, $actor, $branch);
    }

    private function canViewFloor(Team $restaurant, User $actor, Branch $branch): bool
    {
        return $branch->table_service && $this->permissions->has($restaurant, $actor, AccessPermission::ViewFloor, $branch);
    }

    /** @return array{sections: list<string>, tables?: list<array<string, mixed>>, canOpen?: bool} */
    public function sections(Team $restaurant, User $actor, Branch $branch): array
    {
        if (! $this->canViewFloor($restaurant, $actor, $branch)) {
            return ['sections' => []];
        }

        $canOpen = $this->permissions->has($restaurant, $actor, AccessPermission::OpenBill, $branch);
        $details = $this->permissions->has($restaurant, $actor, AccessPermission::ViewBillDetails, $branch);
        $ordering = $this->permissions->has($restaurant, $actor, AccessPermission::TakeOrders, $branch);
        $result = ['sections' => ['Mesas'], 'canOpen' => $canOpen];

        $visits = DB::table('bills')->whereNull('visit_ended_at')
            ->whereIn('dining_table_id', $branch->tables()->select('id'))
            ->join('team_members', 'team_members.id', '=', 'bills.waiter_id')
            ->leftJoin('users', 'users.id', '=', 'team_members.user_id')
            ->get(['bills.id', 'dining_table_id', 'guest_count', 'opened_at', 'users.name as waiter', 'users.id as waiter_user'])->keyBy('dining_table_id');
        $now = $this->clock->now();
        $zones = $branch->zones()->whereNotNull('applied_at')->get(['id', 'name'])->keyBy('id');
        $floor = $branch->tables()->whereNotNull('applied_at')
            ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $visits->keys()))
            ->get(['id', 'name', 'capacity', 'zone_id', 'is_active'])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);
        $tables = [];
        foreach ($floor as $table) {
            $row = [
                'id' => $table->id,
                'name' => $table->name,
                'capacity' => $table->capacity,
                'zone' => $zones->get($table->zone_id)?->name,
            ];
            if ($visit = $visits->get($table->id)) {
                $opened = CarbonImmutable::parse($visit->opened_at, 'UTC');
                $row['visit'] = [
                    'inactive' => ! $table->is_active, 'guests' => $visit->guest_count,
                    'elapsed' => (int) $opened->diffInSeconds($now),
                ];
                if ($ordering && $visit->waiter_user === $actor->id) {
                    $row['orderBill'] = $visit->id;
                }
                if ($details) {
                    $row['bill'] = ['id' => $visit->id, 'waiter' => $visit->waiter ?? 'Former employee', 'opened' => $opened->toISOString(), 'timeZone' => $branch->time_zone];
                }
            }
            $tables[] = $row;
        }

        return $result + ['tables' => $tables];
    }
}
