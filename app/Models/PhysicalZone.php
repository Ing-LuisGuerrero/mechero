<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** @property CarbonImmutable|null $applied_at */
class PhysicalZone extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['has_draft' => 'boolean', 'is_queued' => 'boolean', 'applied_at' => 'immutable_datetime'];
    }

    private function nameAvailable(Branch $branch, string $name): bool
    {
        return filled($name) && $branch->zones()
            ->when($this->exists, fn ($query) => $query->whereKeyNot($this->id))
            ->whereAny(['name', 'draft_name', 'queued_name'], $name)->doesntExist();
    }

    public function canDelete(Branch $branch, bool $atCutoff): bool
    {
        return $this->branch_id === $branch->id && ! $branch->tables->contains(
            fn (DiningTable $table) => $table->draft_zone_id === $this->id || $table->queued_zone_id === $this->id
                || ($table->zone_id === $this->id && ! ($atCutoff && $table->zone_queued))
        );
    }

    public function discardDraft(Branch $branch): bool
    {
        if ($this->branch_id !== $branch->id || ! $this->has_draft || (! $branch->isInInitialSetup() && ! $branch->hasResourcePeriod())) {
            throw new LogicException('Only a draft at this branch can be discarded.');
        }
        if ($this->name === null && ! $this->is_queued) {
            if (! $this->canDelete($branch, false)) {
                return false;
            }
            $this->delete();
        } else {
            $this->draft_name = null;
            $this->has_draft = false;
            $this->save();
        }

        return true;
    }

    public function saveDraft(Branch $branch, ?string $name): bool
    {
        if ((! $branch->isInInitialSetup() && ! $branch->hasResourcePeriod()) || ($this->exists && $this->branch_id !== $branch->id)) {
            throw new LogicException('The zone must belong to a configurable branch.');
        }
        if ($this->is_queued && $this->queued_name === null) {
            return false;
        }
        if ($name === null) {
            if ($this->name === null || $this->is_queued || $this->has_draft || ! $this->canDelete($branch, $branch->hasResourcePeriod())) {
                return false;
            }
        } elseif (! $this->nameAvailable($branch, $name)) {
            return false;
        }
        $this->has_draft = $name !== $this->name && (! $this->is_queued || $name !== $this->queued_name);
        $this->draft_name = $this->has_draft ? $name : null;
        $branch->zones()->save($this);

        return true;
    }

    public function confirmDraft(Branch $branch, bool $queue): bool
    {
        if ($this->branch_id !== $branch->id || ! $this->has_draft
            || (! $branch->hasResourcePeriod() && ($queue || ! $branch->isInInitialSetup()))) {
            throw new LogicException('Only a draft at this branch can be confirmed.');
        }
        if ($this->draft_name === null) {
            if ($this->name === null || $this->is_queued || ! $this->canDelete($branch, $queue)) {
                return false;
            }
            if (! $queue) {
                $this->delete();

                return true;
            }
        } elseif (! $this->nameAvailable($branch, $this->draft_name)) {
            return false;
        }
        if ($queue) {
            $this->is_queued = true;
            $this->queued_name = $this->draft_name;
            $branch->increment('resource_queue_version');
        } else {
            $this->name = $this->draft_name;
            $this->applied_at = now()->toImmutable();
        }
        $this->draft_name = null;
        $this->has_draft = false;
        $this->save();

        return true;
    }

    public function unqueue(Branch $branch): void
    {
        if ($this->branch_id !== $branch->id || ! $branch->hasResourcePeriod() || ! $this->is_queued) {
            throw new LogicException('This zone has no queued change at this branch.');
        }
        if (! $this->has_draft) {
            $this->has_draft = true;
            $this->draft_name = $this->queued_name;
        }
        $this->is_queued = false;
        $this->queued_name = null;
        $this->save();
        $branch->increment('resource_queue_version');
    }
}
