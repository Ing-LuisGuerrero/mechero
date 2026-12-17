<?php

namespace App\Services;

use App\Enums\AccessPermission;
use App\Models\Branch;
use App\Models\Team;
use App\Models\User;

final readonly class ServiceWorkspace
{
    public function __construct(private EffectivePermissions $permissions) {}

    /**
     * Both session types hold the current Service entry and branch locks during this read.
     *
     * @return array{sections: list<string>, tables?: list<array{name: string, capacity: int|null, zone: string|null}>}
     */
    public function sections(Team $restaurant, User $actor, Branch $branch): array
    {
        if (! $branch->table_service || ! $this->permissions->has($restaurant, $actor, AccessPermission::ViewFloor, $branch)) {
            return ['sections' => []];
        }

        $zones = $branch->zones()->whereNotNull('applied_at')->get(['id', 'name'])->keyBy('id');
        $active = $branch->tables()->whereNotNull('applied_at')->where('is_active', true)
            ->get(['name', 'capacity', 'zone_id'])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);
        $tables = [];
        foreach ($active as $table) {
            $tables[] = [
                'name' => $table->name,
                'capacity' => $table->capacity,
                'zone' => $zones->get($table->zone_id)?->name,
            ];
        }

        return ['sections' => ['Mesas'], 'tables' => $tables];
    }
}
