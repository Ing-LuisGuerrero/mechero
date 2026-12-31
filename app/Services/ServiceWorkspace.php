<?php

namespace App\Services;

use App\Data\ApprovalInput;
use App\Data\Seating;
use App\Data\ServiceDevice;
use App\Enums\AccessPermission;
use App\Enums\ExecutionLevel;
use App\Enums\GuestCountResult;
use App\Models\Branch;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class ServiceWorkspace
{
    public function __construct(private EffectivePermissions $permissions, private DatabaseClock $clock, private GuestCountChanges $guestCounts) {}

    /**
     * Both session types hold the restaurant and branch locks through seating and the resulting floor read.
     * Claim only the availability the employee selected, even if a visit opened and ended in between.
     *
     * @return array{sections: list<string>, tables?: list<array<string, mixed>>, hiddenTableVersions?: array<int, int>, canOpen?: bool, opened?: bool, result?: value-of<GuestCountResult>, approval?: array<string,mixed>|null}
     */
    public function saveSeating(Team $restaurant, User $actor, Branch $branch, Seating|ApprovalInput $seating, ?ServiceDevice $device = null): array
    {
        if ($seating instanceof ApprovalInput || $seating->visit !== null) {
            $result = $this->guestCounts->save($restaurant, $actor, $branch, $seating, $device);
            $workspace = $this->sections($restaurant, $actor, $branch, $device);
            // A retry can expire before the review is read back.
            if ($result === GuestCountResult::ApprovalRequired && ! isset($workspace['approval'])) {
                $result = GuestCountResult::Stale;
            }

            return ['result' => $result->value] + $workspace;
        }
        if (! $this->permissions->hasAvailableServiceAccess($restaurant, $actor, $branch)
            || ! $this->canViewFloor($restaurant, $actor, $branch)
            || ! $this->permissions->has($restaurant, $actor, AccessPermission::OpenBill, $branch)) {
            throw new AuthorizationException;
        }
        $member = $restaurant->memberships()->where('user_id', $actor->id)->sole();
        $opened = $branch->tables()->whereKey($seating->table)->whereNotNull('applied_at')->where('is_active', true)
            ->where('seating_version', $seating->seatingVersion)
            ->whereNotExists(DB::table('bills')->where('dining_table_id', $seating->table)->whereNull('visit_ended_at'))
            ->increment('seating_version') === 1;
        if ($opened) {
            DB::table('bills')->insert([
                'dining_table_id' => $seating->table, 'guest_count' => $seating->guests,
                'opened_by' => $member->id, 'waiter_id' => $member->id,
                'opened_at' => $this->clock->now()->format('Y-m-d H:i:s.u'),
            ]);
        }

        return ['opened' => $opened] + $this->sections($restaurant, $actor, $branch, $device);
    }

    private function canViewFloor(Team $restaurant, User $actor, Branch $branch): bool
    {
        return $branch->table_service && $this->permissions->has($restaurant, $actor, AccessPermission::ViewFloor, $branch);
    }

    private function historyScope(Team $restaurant, User $actor, Branch $branch): ?AccessPermission
    {
        foreach ([AccessPermission::ViewAnyTableHistory, AccessPermission::ViewOwnTableHistory] as $permission) {
            if ($this->permissions->has($restaurant, $actor, $permission, $branch)) {
                return $permission;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function history(Team $restaurant, User $actor, Branch $branch, int $visit): array
    {
        if (! $this->permissions->hasAvailableServiceAccess($restaurant, $actor, $branch)
            || ! $this->canViewFloor($restaurant, $actor, $branch)
            || ! ($scope = $this->historyScope($restaurant, $actor, $branch))) {
            throw new AuthorizationException;
        }

        $employees = DB::table('team_members')->where('team_id', $restaurant->id)
            ->leftJoin('users', 'users.id', '=', 'team_members.user_id')->select('team_members.id', 'users.name');
        // Read the active assignment, opening and all saved counts from the same visit snapshot.
        $events = DB::table('bills')
            ->join('dining_tables as tables', 'tables.id', '=', 'bills.dining_table_id')
            ->joinSub($employees, 'opener', 'opener.id', '=', 'bills.opened_by')
            ->leftJoin('guest_count_changes as changes', 'changes.bill_id', '=', 'bills.id')
            ->leftJoinSub($employees, 'editor', 'editor.id', '=', 'changes.changed_by')
            ->where('tables.branch_id', $branch->id)->whereNotNull('tables.applied_at')
            ->where('bills.id', $visit)->whereNull('bills.visit_ended_at')
            ->when($scope === AccessPermission::ViewOwnTableHistory, fn ($query) => $query
                ->whereIn('bills.waiter_id', $restaurant->memberships()->where('user_id', $actor->id)->select('id')))
            ->orderBy('changes.id')->get(['tables.name as table_name', 'bills.opened_at', 'opener.name as opened_by',
                'bills.guest_count', 'changes.changed_at', 'editor.name as changed_by', 'changes.previous_count', 'changes.new_count']);
        $first = $events->first();
        if (! $first) {
            throw new AuthorizationException;
        }

        $changes = [];
        foreach ($events as $event) {
            if ($event->changed_at !== null) {
                $changes[] = [
                    'time' => CarbonImmutable::parse($event->changed_at, 'UTC')->toISOString(),
                    'employee' => $event->changed_by ?? 'Former employee',
                    'from' => $event->previous_count, 'to' => $event->new_count,
                ];
            }
        }

        // Seating assigns the opener as the initial waiter. The current waiter can change.
        $opener = $first->opened_by ?? 'Former employee';

        return [
            'table' => $first->table_name, 'timeZone' => $branch->time_zone,
            'opening' => [
                'time' => CarbonImmutable::parse($first->opened_at, 'UTC')->toISOString(),
                'employee' => $opener, 'waiter' => $opener, 'guests' => $first->previous_count ?? $first->guest_count,
            ],
            'changes' => $changes,
        ];
    }

    /**
     * @param  list<string>  $stations
     * @return list<array<string,mixed>>
     */
    public function tickets(Team $restaurant, User $actor, Branch $branch, array $stations): array
    {
        $authorized = $this->permissions->ticketStations($restaurant, $actor, $branch);
        if (! $stations || ! $this->permissions->hasAvailableServiceAccess($restaurant, $actor, $branch)
            || array_diff($stations, array_keys($authorized))) {
            throw new AuthorizationException;
        }

        $areas = array_map(fn (string $key) => explode(':', $key)[1], $stations);
        $lines = DB::table('preparation_requests as requests')
            ->join('order_lines as lines', 'lines.id', '=', 'requests.line_id')
            ->join('order_rounds as rounds', 'rounds.id', '=', 'lines.round_id')
            ->join('bills', 'bills.id', '=', 'rounds.bill_id')
            ->join('dining_tables as tables', 'tables.id', '=', 'bills.dining_table_id')
            ->where('requests.branch_id', $branch->id)->where('rounds.branch_id', $branch->id)
            ->where('tables.branch_id', $branch->id)->whereNull('bills.visit_ended_at')
            ->where(function ($query) use ($areas) {
                $query->whereIn('area_id', array_diff($areas, ['general']));
                if (in_array('general', $areas, true)) {
                    $query->orWhereNull('area_id');
                }
            })
            ->orderBy('sent_at')->orderBy('rounds.id')->orderBy('lines.id')
            ->get(['order_number', 'number', 'sent_at', 'area_id', 'destination', 'tables.name as table_name',
                'lines.name', 'quantity', 'note', 'lines.status']);
        $now = $this->clock->now();
        $tickets = [];
        foreach ($lines as $line) {
            $area = $line->area_id ?? 'general';
            $key = $line->order_number.':'.$area;
            $station = $authorized[$branch->id.':'.$area];
            if ($line->area_id !== null && $line->destination !== $station) {
                $station = $line->destination.' #'.$area;
            }
            $tickets[$key] ??= [
                'id' => $key, 'table' => $line->table_name, 'order' => $line->order_number,
                'round' => $line->number, 'station' => $station,
                'elapsedMs' => (int) CarbonImmutable::parse($line->sent_at, 'UTC')->diffInMilliseconds($now),
                'lines' => [],
            ];
            $tickets[$key]['lines'][] = ['name' => $line->name, 'quantity' => $line->quantity, 'note' => $line->note, 'status' => $line->status];
        }

        return array_values($tickets);
    }

    /** @return array{sections: list<string>, tables?: list<array<string, mixed>>, hiddenTableVersions?: array<int, int>, canOpen?: bool, preparation?: array<string,mixed>, approval?: array<string,mixed>|null} */
    public function sections(Team $restaurant, User $actor, Branch $branch, ?ServiceDevice $device = null): array
    {
        $stations = $this->permissions->ticketStations($restaurant, $actor, $branch);
        $result = ['sections' => []];
        if ($stations) {
            $result['sections'][] = 'Preparación';
            $result['preparation'] = ['stations' => $stations, 'branchId' => $branch->id, 'employeeId' => $actor->id];
        }
        if (! $this->canViewFloor($restaurant, $actor, $branch)) {
            return $result;
        }

        $canOpen = $this->permissions->has($restaurant, $actor, AccessPermission::OpenBill, $branch);
        $details = $this->permissions->has($restaurant, $actor, AccessPermission::ViewBillDetails, $branch);
        $level = $this->permissions->level($restaurant, $actor, AccessPermission::UpdateGuestCount, $branch);
        $canUpdate = $level !== ExecutionLevel::Denied;
        $pending = null;
        if ($device && $level === ExecutionLevel::RequiresApproval) {
            $pending = $this->guestCounts->pending($restaurant, $actor, $branch, $device);
            $result['approval'] = null;
        }
        $ordering = $this->permissions->has($restaurant, $actor, AccessPermission::TakeOrders, $branch);
        $history = $this->historyScope($restaurant, $actor, $branch);
        array_unshift($result['sections'], 'Mesas');
        $result['canOpen'] = $canOpen;

        // Read each seating version and its active visit in the same database snapshot.
        $floor = DB::table('dining_tables as tables')->where('tables.branch_id', $branch->id)->whereNotNull('tables.applied_at')
            ->leftJoin('bills', fn ($join) => $join->on('bills.dining_table_id', '=', 'tables.id')->whereNull('bills.visit_ended_at'))
            ->leftJoin('team_members', 'team_members.id', '=', 'bills.waiter_id')
            ->leftJoin('users', 'users.id', '=', 'team_members.user_id')
            ->get(['tables.id', 'tables.name', 'tables.capacity', 'tables.zone_id', 'tables.is_active', 'tables.seating_version',
                'bills.id as visit_id', 'bills.guest_count', 'bills.opened_at', 'bills.awaiting_payment', 'team_members.user_id', 'users.name as waiter'])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);
        $now = $this->clock->now();
        $zones = $branch->zones()->whereNotNull('applied_at')->get(['id', 'name'])->keyBy('id');
        $tables = [];
        foreach ($floor as $table) {
            if (! $table->is_active && $table->visit_id === null) {
                // A delayed response can still contain the old visit. Keep its successor's
                // version without returning inactive table details or any bill information.
                if ($table->seating_version > 0) {
                    $result['hiddenTableVersions'][$table->id] = $table->seating_version;
                }

                continue;
            }
            $row = [
                'id' => $table->id,
                'name' => $table->name,
                'capacity' => $table->capacity,
                'zone' => $zones->get($table->zone_id)?->name,
                'seatingVersion' => $table->seating_version,
            ];
            if ($table->visit_id !== null) {
                $opened = CarbonImmutable::parse($table->opened_at, 'UTC');
                $row['visit'] = [
                    'inactive' => ! $table->is_active, 'guests' => $table->guest_count,
                    'elapsed' => (int) $opened->diffInSeconds($now),
                ];
                if ($table->awaiting_payment) {
                    $row['visit']['awaitingPayment'] = true;
                }
                if ($history === AccessPermission::ViewAnyTableHistory || ($history === AccessPermission::ViewOwnTableHistory && $table->user_id === $actor->id)) {
                    $row['visit']['historyId'] = $table->visit_id;
                }
                if (! $table->awaiting_payment && $canUpdate && $table->user_id === $actor->id) {
                    $row['visit']['editableId'] = $table->visit_id;
                    // Another device may have changed the visit before we read the floor.
                    if ($pending && $pending['table'] === $table->id && $pending['visit'] === $table->visit_id
                        && $pending['previous'] === $table->guest_count) {
                        $result['approval'] = $pending;
                    }
                }
                if (! $table->awaiting_payment && $ordering && $table->user_id === $actor->id) {
                    $row['orderBill'] = $table->visit_id;
                }
                if ($details) {
                    $row['bill'] = ['id' => $table->visit_id, 'waiter' => $table->waiter ?? 'Former employee', 'opened' => $opened->toISOString(), 'timeZone' => $branch->time_zone];
                }
            }
            $tables[] = $row;
        }

        return $result + ['tables' => $tables];
    }
}
