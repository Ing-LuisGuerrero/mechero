<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property CarbonImmutable|null $applied_at
 * @property CarbonImmutable|null $renamed_at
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

    public function hasQueuedChange(): bool
    {
        return $this->queued_name !== null || $this->queued_active !== null;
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
