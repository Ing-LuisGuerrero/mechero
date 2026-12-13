<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property array{name: string, active: bool}|null $draft
 * @property array{name: string, active: bool}|null $queued
 * @property array{name: string, active: bool}|null $effective
 * @property CarbonImmutable|null $applied_at
 */
class WorkArea extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['draft' => 'array', 'queued' => 'array', 'effective' => 'array', 'applied_at' => 'immutable_datetime'];
    }

    public function revision(Branch $branch): string
    {
        return hash('sha256', json_encode([
            $branch->id, $branch->name, $branch->state(), $branch->time_zone, $branch->closure_version, $branch->resource_queue_version, $this,
            $this->draft && ! $this->draft['active'] ? $branch->areaAssignments->where('area_id', $this->id)->pluck('product_id') : null,
        ], JSON_THROW_ON_ERROR));
    }

    public function saveDraft(Branch $branch, string $name, bool $active): void
    {
        if ((! $branch->isInInitialSetup() && ! $branch->hasResourcePeriod()) || ($this->exists && $this->branch_id !== $branch->id)) {
            throw new LogicException('The work area must belong to a configurable branch.');
        }
        if (blank($name)) {
            throw new LogicException('A work area requires a name.');
        }
        $intended = compact('name', 'active');
        $this->draft = $intended === $this->effective || $intended === $this->queued ? null : $intended;
        $branch->workAreas()->save($this);
    }

    public function applyInitial(Branch $branch): void
    {
        if (! $branch->isInInitialSetup() || $this->branch_id !== $branch->id || ! $this->draft) {
            throw new LogicException('Only a draft at this branch can be applied during initial setup.');
        }
        $this->effective = $this->draft;
        $this->draft = null;
        $this->applied_at = now()->toImmutable();
        $this->save();
    }

    public function changeQueue(Branch $branch, bool $remove): void
    {
        if (! $branch->hasResourcePeriod() || $this->branch_id !== $branch->id || ! ($remove ? $this->queued : $this->draft)) {
            throw new LogicException('This work area does not have the reviewed change.');
        }
        if ($remove) {
            $this->draft ??= $this->queued;
            $this->queued = null;
        } else {
            $this->queued = $this->draft;
            $this->draft = null;
        }
        $this->save();
        $branch->increment('resource_queue_version');
    }

    public function hasValidQueuedChange(): bool
    {
        return $this->queued !== $this->effective && filled($this->queued['name'] ?? null) && is_bool($this->queued['active'] ?? null);
    }
}
