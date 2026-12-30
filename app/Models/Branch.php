<?php

namespace App\Models;

use App\Enums\BranchState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * @property array<string, string|null>|null $location
 * @property string|null $time_zone
 * @property CarbonImmutable|null $resource_period_started_at
 * @property array<string, array{mode: string|null, periods: list<array{start: string, end: string}>}>|null $weekly_hours
 */
#[Fillable(['name', 'slug', 'is_active', 'uses_restaurant_name'])]
#[Hidden(['location', 'time_zone', 'weekly_hours', 'table_service', 'takeaway', 'resource_period_started_at', 'resource_queue_version', 'closure_version', 'requires_access_review', 'tables', 'zones', 'workAreas', 'areaAssignments', 'terminals'])]
class Branch extends Model
{
    public const WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'location' => 'array', 'weekly_hours' => 'array',
            'requires_access_review' => 'boolean',
            'table_service' => 'boolean', 'takeaway' => 'boolean', 'resource_period_started_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<DiningTable, $this> */
    public function tables(): HasMany
    {
        return $this->hasMany(DiningTable::class)->orderBy('id');
    }

    /** @return HasMany<PhysicalZone, $this> */
    public function zones(): HasMany
    {
        return $this->hasMany(PhysicalZone::class)->orderBy('id');
    }

    /** @return HasMany<WorkArea, $this> */
    public function workAreas(): HasMany
    {
        return $this->hasMany(WorkArea::class)->orderBy('id');
    }

    /** @return HasMany<ServiceTerminal, $this> */
    public function terminals(): HasMany
    {
        return $this->hasMany(ServiceTerminal::class)->orderBy('id');
    }

    /** @return array<string, string> Inactive stations retain their submitted work. */
    public function ticketStations(): array
    {
        $stations = ['general' => 'General preparation'];
        foreach ($this->workAreas as $area) {
            if ($area->effective) {
                $stations[$area->id] = $area->effective['name'];
            }
        }

        $counts = array_count_values(array_map('mb_strtolower', $stations));
        $labels = [];
        foreach ($stations as $id => $name) {
            if ($counts[mb_strtolower($name)] > 1 || preg_match('/ (?:#\d+|\(virtual\))$/i', $name)) {
                $name .= $id === 'general' ? ' (virtual)' : " #$id";
            }
            $labels[$this->id.':'.$id] = $name;
        }

        return $labels;
    }

    /** @return HasMany<ProductAreaAssignment, $this> */
    public function areaAssignments(): HasMany
    {
        return $this->hasMany(ProductAreaAssignment::class)->orderBy('id');
    }

    public function canAssignTo(?int $areaId): bool
    {
        if ($areaId === null) {
            return true;
        }
        $area = $this->workAreas->find($areaId);
        $settings = $this->isInInitialSetup() ? $area?->effective : ($area->queued ?? $area?->effective);

        return $settings['active'] ?? false;
    }

    public function isInInitialSetup(): bool
    {
        return $this->state() === BranchState::Pending && $this->resource_period_started_at === null;
    }

    public function hasResourcePeriod(): bool
    {
        return $this->resource_period_started_at !== null && in_array($this->state(), [BranchState::Active, BranchState::Suspended], true);
    }

    public function hasActiveTable(): bool
    {
        return $this->tables->contains(fn (DiningTable $table) => $table->applied_at !== null && $table->is_active);
    }

    public function selectServiceModes(bool $tableService, bool $takeaway): void
    {
        if (! $this->isInInitialSetup()) {
            throw new LogicException('Service modes can only be selected during initial setup.');
        }
        $this->table_service = $tableService;
        $this->takeaway = $takeaway;
        $this->save();
    }

    public function applyInitialTable(int $draftId): DiningTable
    {
        if (! $this->isInInitialSetup()) {
            throw new LogicException('An activated branch must wait for a resource cutoff.');
        }
        $draft = $this->tables()->whereNull('applied_at')->findOrFail($draftId);
        $draft->applied_at = now()->toImmutable();
        $draft->is_active = true;
        if ($draft->draft_capacity !== null) {
            $draft->capacity = $draft->draft_capacity['people'];
            $draft->capacity_changed_at = $draft->applied_at;
            $draft->draft_capacity = null;
        }
        $draft->save();

        return $draft;
    }

    public function tableRevision(DiningTable $table): string
    {
        return hash('sha256', json_encode([$this->id, $this->name, $this->state(), $this->time_zone, $this->closure_version, $this->resource_queue_version, $table], JSON_THROW_ON_ERROR));
    }

    public function saveAvailabilityDraft(DiningTable $table, bool $active): void
    {
        if (! $this->hasResourcePeriod() || $table->branch_id !== $this->id || ! $table->applied_at || $table->queued_active !== null) {
            throw new LogicException('Only an applied table outside the queue can change availability.');
        }
        $table->draft_active = $active === $table->is_active ? null : $active;
        $table->save();
    }

    public function changeTableQueue(DiningTable $table, bool $remove): void
    {
        if (! $this->hasResourcePeriod() || $table->branch_id !== $this->id
            || ($remove ? $table->queued_active === null : $table->availabilityDraft() === null)) {
            throw new LogicException('This table does not have the reviewed availability change.');
        }
        if ($remove) {
            $table->draft_active = $table->applied_at ? $table->queued_active : null;
            $table->queued_active = null;
            if (! $table->applied_at) {
                $table->draft_capacity = $table->queued_capacity;
                $table->queued_capacity = null;
            }
        } else {
            $table->queued_active = $table->availabilityDraft();
            $table->draft_active = null;
            if (! $table->applied_at) {
                $table->queued_capacity = $table->draft_capacity;
                $table->draft_capacity = null;
            }
        }
        $table->save();
        $this->increment('resource_queue_version');
    }

    public function hasValidTableQueue(): bool
    {
        $names = array_fill_keys($this->tables->pluck('name')->all(), true);
        foreach ($this->tables as $table) {
            if (! $table->hasValidQueuedCapacity()) {
                return false;
            }
            if ($table->zone_queued && ! $table->canMoveTo($this, $table->queued_zone_id, true)) {
                return false;
            }
            if ($table->queued_active !== null && ($table->queued_active === $table->is_active || $table->draft_active !== null)) {
                return false;
            }
            if ($table->queued_name !== null) {
                if (! $table->applied_at || blank($table->queued_name) || isset($names[$table->queued_name])) {
                    return false;
                }
                $names[$table->queued_name] = true;
            }
        }

        return true;
    }

    public function hasValidZoneQueue(): bool
    {
        $names = array_fill_keys($this->zones->pluck('name')->filter(fn ($name) => $name !== null)->all(), true);
        foreach ($this->zones->where('is_queued', true) as $zone) {
            if ($zone->queued_name === null) {
                if ($zone->has_draft || ! $zone->canDelete($this, true)) {
                    return false;
                }
            } elseif (blank($zone->queued_name) || isset($names[$zone->queued_name])) {
                return false;
            } else {
                $names[$zone->queued_name] = true;
            }
        }

        return true;
    }

    public function cutoffRevision(): ?string
    {
        if (! $this->hasResourcePeriod() || (! $this->tables->contains->hasQueuedChange() && ! $this->zones->contains('is_queued', true)
            && $this->workAreas->whereNotNull('queued')->isEmpty() && $this->areaAssignments->where('is_queued', true)->isEmpty())) {
            return null;
        }

        // A later draft is outside the review. Removing and re-queueing the same values still changes the version.
        $tables = $this->tables->filter(fn (DiningTable $table) => $table->applied_at || $table->hasQueuedChange())
            ->map(fn (DiningTable $table) => $table->only(['id', 'name', 'renamed_at', 'queued_name', 'applied_at', 'is_active', 'queued_active',
                'capacity', 'capacity_changed_at', 'queued_capacity',
                'zone_id', 'zone_changed_at', 'zone_queued', 'queued_zone_id']))->values();
        $zones = $this->zones->filter(fn (PhysicalZone $zone) => $zone->name !== null || $zone->is_queued)
            ->map(fn (PhysicalZone $zone) => $zone->only(['id', 'name', 'applied_at', 'is_queued', 'queued_name']))->values();
        $areas = $this->workAreas->filter(fn (WorkArea $area) => $area->effective || $area->queued)
            ->map(fn (WorkArea $area) => $area->only(['id', 'effective', 'applied_at', 'queued']))->values();
        $assignments = $this->areaAssignments->filter(fn (ProductAreaAssignment $assignment) => $assignment->area_id || $assignment->is_queued)
            ->map(fn (ProductAreaAssignment $assignment) => [
                $assignment->only(['product_id', 'area_id', 'applied_at', 'is_queued', 'queued_area_id']),
                $assignment->is_queued ? $assignment->product->name : null,
            ])->values();

        return hash('sha256', json_encode([
            $this->restaurant_id, $this->id, $this->name, $this->state(), $this->time_zone, $this->table_service,
            $this->resource_period_started_at, $this->closure_version, $this->resource_queue_version, $tables, $zones, $areas, $assignments,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return list<string> */
    public function missingProfileFields(Team $restaurant): array
    {
        if ($this->restaurant_id !== $restaurant->id) {
            throw new LogicException('The profile must belong to the selected restaurant.');
        }

        $missing = [];
        foreach (['country' => $restaurant->country, 'currency' => $restaurant->currency,
            'city' => $this->location['city'] ?? null, 'address or directions' => $this->location['address'] ?? null,
            'time zone' => $this->time_zone] as $field => $value) {
            if (blank($value)) {
                $missing[] = $field;
            }
        }
        $open = false;
        foreach (self::WEEKDAYS as $day) {
            $hours = $this->weekly_hours[$day] ?? null;
            if (! isset($hours['mode']) || ($hours['mode'] === 'periods' && ! $hours['periods'])) {
                $missing[] = 'weekly hours';

                return $missing;
            }
            $open = $open || $hours['mode'] !== 'closed';
        }
        if (! $open) {
            $missing[] = 'at least one open day';
        }

        return $missing;
    }

    protected static function booted(): void
    {
        static::updating(function (Branch $branch) {
            if ($branch->isDirty(['slug', 'restaurant_id'])) {
                throw new LogicException('A branch cannot change its restaurant or permanent slug.');
            }
        });
    }

    /**
     * @param  Collection<int, Branch>  $branches
     * @return array<int, string>
     */
    public static function labels(Collection $branches): array
    {
        $counts = $branches->countBy('name');

        return $branches->mapWithKeys(fn (Branch $branch) => [
            $branch->id => $branch->label($counts[$branch->name] > 1),
        ])->all();
    }

    public function label(?bool $ambiguous = null): string
    {
        $ambiguous ??= once(fn () => self::query()->where('restaurant_id', $this->restaurant_id)
            ->where('name', $this->name)->whereKeyNot($this->id)->exists());

        return $this->uses_restaurant_name || $ambiguous ? "$this->name /$this->slug" : $this->name;
    }

    public function state(): BranchState
    {
        return match (true) {
            $this->closed_at !== null => BranchState::Closed,
            (bool) $this->is_active => BranchState::Active,
            $this->suspended_at !== null => BranchState::Suspended,
            default => BranchState::Pending,
        };
    }
}
