<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property CarbonImmutable|null $applied_at
 * @property-read Product $product
 */
class ProductAreaAssignment extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['has_draft' => 'boolean', 'is_queued' => 'boolean', 'applied_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function revision(Branch $branch): string
    {
        $areas = $branch->workAreas->only(array_filter([$this->area_id, $this->draft_area_id, $this->queued_area_id]))
            ->map(fn (WorkArea $area) => $area->only(['id', 'effective', 'queued']));

        return hash('sha256', json_encode([
            $branch->id, $branch->name, $branch->state(), $branch->time_zone, $branch->closure_version, $branch->resource_queue_version,
            $this->getAttributes(), $this->product->name, $areas,
        ], JSON_THROW_ON_ERROR));
    }

    public static function saveDraft(Branch $branch, Product $product, ?int $areaId): ?self
    {
        if ($branch->restaurant_id !== $product->restaurant_id || (! $branch->isInInitialSetup() && ! $branch->hasResourcePeriod())) {
            throw new LogicException('The product must belong to the restaurant of a configurable branch.');
        }
        $assignment = $branch->areaAssignments()->where('product_id', $product->id)->first() ?? new self;
        $assignment->restaurant_id = $branch->restaurant_id;
        $assignment->product_id = $product->id;
        $assignment->has_draft = $areaId !== $assignment->area_id && (! $assignment->is_queued || $areaId !== $assignment->queued_area_id);
        if (($areaId !== null && $areaId < 1) || ($assignment->has_draft && ! $branch->canAssignTo($areaId))) {
            return null;
        }
        $assignment->draft_area_id = $assignment->has_draft ? $areaId : null;
        if ($assignment->exists || $assignment->has_draft) {
            $branch->areaAssignments()->save($assignment);
        }

        return $assignment;
    }

    public function applyInitial(Branch $branch): void
    {
        if (! $branch->isInInitialSetup() || $this->branch_id !== $branch->id || ! $this->has_draft || ! $branch->canAssignTo($this->draft_area_id)) {
            throw new LogicException('Only a valid draft at this branch can be applied during initial setup.');
        }
        $this->area_id = $this->draft_area_id;
        $this->has_draft = false;
        $this->draft_area_id = null;
        $this->applied_at = now()->toImmutable();
        $this->save();
    }

    public function changeQueue(Branch $branch, bool $remove): void
    {
        if (! $branch->hasResourcePeriod() || $this->branch_id !== $branch->id
            || ($remove ? ! $this->is_queued : ! $this->has_draft || ! $branch->canAssignTo($this->draft_area_id))) {
            throw new LogicException('This product does not have a valid assignment change at this branch.');
        }
        if ($remove) {
            if (! $this->has_draft) {
                $this->has_draft = true;
                $this->draft_area_id = $this->queued_area_id;
            }
            $this->queued_area_id = null;
        } else {
            $this->queued_area_id = $this->draft_area_id;
            $this->draft_area_id = null;
            $this->has_draft = false;
        }
        $this->is_queued = ! $remove;
        $this->save();
        $branch->increment('resource_queue_version');
    }

    public function hasValidQueuedChange(Branch $branch): bool
    {
        return $this->branch_id === $branch->id && $this->is_queued && $this->area_id !== $this->queued_area_id
            && $branch->canAssignTo($this->queued_area_id);
    }
}
