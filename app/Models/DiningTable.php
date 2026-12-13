<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property CarbonImmutable|null $applied_at
 * @property CarbonImmutable|null $renamed_at
 * @property CarbonImmutable|null $zone_changed_at
 * @property bool|null $draft_active
 * @property bool|null $queued_active
 */
#[Fillable(['name'])]
class DiningTable extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'applied_at' => 'immutable_datetime', 'renamed_at' => 'immutable_datetime',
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

    public function saveDraft(Branch $branch, string $name): bool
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
        return $this->queued_name !== null || $this->queued_active !== null || $this->zone_queued;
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
            $this->applied_at = $now;
            $this->queued_active = null;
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
