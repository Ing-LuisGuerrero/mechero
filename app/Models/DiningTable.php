<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property CarbonImmutable|null $applied_at
 * @property CarbonImmutable|null $renamed_at
 * @property CarbonImmutable|null $capacity_changed_at
 * @property array{people: positive-int|null}|null $draft_capacity
 * @property array{people: positive-int|null}|null $queued_capacity
 * @property CarbonImmutable|null $zone_changed_at
 * @property bool|null $draft_active
 * @property bool|null $queued_active
 */
#[Fillable(['name'])]
#[Hidden(['seating_version'])]
class DiningTable extends Model
{
    public const MAX_CAPACITY = 99;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'applied_at' => 'immutable_datetime', 'renamed_at' => 'immutable_datetime',
            'capacity_changed_at' => 'immutable_datetime', 'draft_capacity' => 'array', 'queued_capacity' => 'array',
            'zone_changed_at' => 'immutable_datetime', 'has_zone_draft' => 'boolean', 'zone_queued' => 'boolean',
            'is_active' => 'boolean', 'draft_active' => 'boolean', 'queued_active' => 'boolean',
        ];
    }

    private function nameAvailable(Branch $branch, string $name): bool
    {
        return filled($name) && $branch->tables()
            ->when($this->exists, fn ($query) => $query->whereKeyNot($this->id))
            ->whereAny(['name', 'draft_name', 'queued_name'], $name)->doesntExist();
    }

    public function saveDraft(Branch $branch, string $name, ?int $initialCapacity): bool
    {
        if ((! $branch->isInInitialSetup() && ! $branch->hasResourcePeriod())
            || ($this->exists && $this->branch_id !== $branch->id) || (! $this->applied_at && $this->queued_active !== null)) {
            throw new LogicException('Only a local table or an unqueued new table can be edited.');
        }
        if (! $this->nameAvailable($branch, $name)) {
            return false;
        }
        if ($this->applied_at) {
            $this->draft_name = $name === $this->name || $name === $this->queued_name ? null : $name;
        } else {
            $this->name = $name;
            $this->setCapacityDraft($initialCapacity);
        }
        $branch->tables()->save($this);

        return true;
    }

    public function confirmName(Branch $branch, bool $queue): bool
    {
        if ($this->branch_id !== $branch->id || ! $this->applied_at || $this->draft_name === null
            || (! $branch->hasResourcePeriod() && ($queue || ! $branch->isInInitialSetup()))) {
            throw new LogicException('Only a reviewed name for an applied table can be confirmed at this branch.');
        }
        if (! $this->nameAvailable($branch, $this->draft_name)) {
            return false;
        }
        if ($queue) {
            $this->queued_name = $this->draft_name;
            $branch->increment('resource_queue_version');
        } else {
            $this->name = $this->draft_name;
            $this->renamed_at = now()->toImmutable();
        }
        $this->draft_name = null;
        $this->save();

        return true;
    }

    public function unqueueName(Branch $branch): void
    {
        if ($this->branch_id !== $branch->id || ! $branch->hasResourcePeriod() || $this->queued_name === null) {
            throw new LogicException('This table has no queued name at this branch.');
        }
        $this->draft_name ??= $this->queued_name;
        $this->queued_name = null;
        $this->save();
        $branch->increment('resource_queue_version');
    }

    /** @phpstan-assert-if-true int<1, 99>|null $people */
    private static function validCapacity(mixed $people): bool
    {
        return $people === null || (is_int($people) && $people >= 1 && $people <= self::MAX_CAPACITY);
    }

    private function setCapacityDraft(?int $people): void
    {
        if (! self::validCapacity($people)) {
            throw new LogicException('Table capacity must be between 1 and 99 people or unset.');
        }
        $change = ['people' => $people];
        $this->draft_capacity = $people === $this->capacity || $change === $this->queued_capacity ? null : $change;
    }

    public function saveCapacityDraft(Branch $branch, ?int $people): void
    {
        if ($this->branch_id !== $branch->id || ! $this->applied_at || (! $branch->isInInitialSetup() && ! $branch->hasResourcePeriod())) {
            throw new LogicException('Only an applied table at a configurable branch can change capacity separately.');
        }
        $this->setCapacityDraft($people);
        $this->save();
    }

    public function confirmCapacity(Branch $branch, bool $queue): void
    {
        if ($this->branch_id !== $branch->id || ! $this->applied_at || ! $this->draft_capacity
            || ! ($queue ? $branch->hasResourcePeriod() : $branch->isInInitialSetup())) {
            throw new LogicException('Capacity can only be applied directly during initial setup.');
        }
        if ($queue) {
            $this->queued_capacity = $this->draft_capacity;
            $branch->increment('resource_queue_version');
        } else {
            $this->capacity = $this->draft_capacity['people'];
            $this->capacity_changed_at = now()->toImmutable();
        }
        $this->draft_capacity = null;
        $this->save();
    }

    public function unqueueCapacity(Branch $branch): void
    {
        if ($this->branch_id !== $branch->id || ! $this->applied_at || ! $branch->hasResourcePeriod() || ! $this->queued_capacity) {
            throw new LogicException('This table has no independently queued capacity change at this branch.');
        }
        $this->draft_capacity ??= $this->queued_capacity;
        $this->queued_capacity = null;
        $this->save();
        $branch->increment('resource_queue_version');
    }

    public function hasValidQueuedCapacity(): bool
    {
        if ($this->queued_capacity === null) {
            return true;
        }
        if ((! $this->applied_at && ! $this->queued_active) || ! array_key_exists('people', $this->queued_capacity)) {
            return false;
        }
        $people = $this->queued_capacity['people'];

        return $people !== $this->capacity && self::validCapacity($people);
    }

    public function canMoveTo(Branch $branch, ?int $zoneId, bool $atCutoff): bool
    {
        if ($this->branch_id !== $branch->id || (! $this->applied_at && ! ($atCutoff && $this->queued_active))) {
            return false;
        }
        if ($zoneId === null) {
            return true;
        }
        $zone = $branch->zones->find($zoneId);

        return $zone !== null && (! $zone->is_queued || $zone->queued_name !== null)
            && ($zone->name !== null || ($atCutoff && $zone->is_queued));
    }

    public function saveZoneDraft(Branch $branch, ?int $zoneId): bool
    {
        if ($this->branch_id !== $branch->id || (! $branch->isInInitialSetup() && ! $branch->hasResourcePeriod())) {
            throw new LogicException('The table must belong to a configurable branch.');
        }
        $change = $zoneId !== $this->zone_id && (! $this->zone_queued || $zoneId !== $this->queued_zone_id);
        if (($zoneId !== null && $zoneId < 1) || ($change && ! $this->canMoveTo($branch, $zoneId, $branch->hasResourcePeriod()))) {
            return false;
        }
        $this->has_zone_draft = $change;
        $this->draft_zone_id = $change ? $zoneId : null;
        $this->save();

        return true;
    }

    public function confirmZoneDraft(Branch $branch, bool $queue): bool
    {
        if (! $this->has_zone_draft || (! $branch->hasResourcePeriod() && ($queue || ! $branch->isInInitialSetup()))
            || ! $this->canMoveTo($branch, $this->draft_zone_id, $queue)) {
            return false;
        }
        if ($queue) {
            $this->zone_queued = true;
            $this->queued_zone_id = $this->draft_zone_id;
            $branch->increment('resource_queue_version');
        } else {
            $this->zone_id = $this->draft_zone_id;
            $this->zone_changed_at = now()->toImmutable();
        }
        $this->draft_zone_id = null;
        $this->has_zone_draft = false;
        $this->save();

        return true;
    }

    public function unqueueZone(Branch $branch): void
    {
        if ($this->branch_id !== $branch->id || ! $branch->hasResourcePeriod() || ! $this->zone_queued) {
            throw new LogicException('This table has no queued move at this branch.');
        }
        if (! $this->has_zone_draft) {
            $this->has_zone_draft = true;
            $this->draft_zone_id = $this->queued_zone_id;
        }
        $this->zone_queued = false;
        $this->queued_zone_id = null;
        $this->save();
        $branch->increment('resource_queue_version');
    }

    public function hasQueuedChange(): bool
    {
        return $this->queued_name !== null || $this->queued_active !== null || $this->queued_capacity !== null || $this->zone_queued;
    }

    public function applyQueuedChanges(CarbonImmutable $now): void
    {
        if ($this->queued_name !== null) {
            $this->name = $this->queued_name;
            $this->renamed_at = $now;
            $this->queued_name = null;
        }
        if ($this->queued_active !== null) {
            $this->is_active = $this->queued_active;
            $this->seating_version++;
            $this->applied_at = $now;
            $this->queued_active = null;
        }
        if ($this->queued_capacity !== null) {
            $this->capacity = $this->queued_capacity['people'];
            $this->capacity_changed_at = $now;
            $this->queued_capacity = null;
        }
        if ($this->zone_queued) {
            $this->zone_id = $this->queued_zone_id;
            $this->zone_changed_at = $now;
            $this->zone_queued = false;
            $this->queued_zone_id = null;
        }
        $this->save();
    }

    public function availabilityDraft(): ?bool
    {
        if ($this->queued_active !== null) {
            return null;
        }

        return $this->applied_at === null ? true : $this->draft_active;
    }
}
