<?php

namespace App\Services;

use App\Enums\ActivationRequirement;
use App\Enums\BranchState;
use App\Enums\ManagementAction;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\Product;
use App\Models\ProductAreaAssignment;
use App\Models\Team;
use App\Models\WorkArea;
use Illuminate\Support\Facades\DB;

/** DashboardSessions holds the restaurant write lock across the change and its notices. */
final readonly class EstablishmentChanges
{
    public function __construct(private DatabaseClock $clock) {}

    public function unpublish(Team $restaurant, Product $product): void
    {
        $current = $restaurant->products()->findOrFail($product->id);
        if ($current->published === null) {
            return;
        }

        $lastOffer = $restaurant->isOnlyPublishedOffer($current);
        $current->published = null;
        $current->save();

        if ($lastOffer) {
            $this->notifyOwner($restaurant, $restaurant->activeBranches()->get(['id']), ActivationRequirement::Menu);
        }
    }

    /** @param array<string, string|null> $settings */
    public function saveRegion(Team $restaurant, array $settings): void
    {
        $before = clone $restaurant;
        $restaurant->forceFill($settings)->save();
        if (! $restaurant->wasChanged(['country', 'currency'])) {
            return;
        }

        $affected = $restaurant->activeBranches()->get()->filter(fn (Branch $branch) => ! $branch->missingProfileFields($before) && $branch->missingProfileFields($restaurant));
        $this->notifyOwner($restaurant, $affected, ActivationRequirement::Profile);
    }

    /** @param array{location?: array<string, string|null>, time_zone?: string|null, weekly_hours?: array<mixed>} $changes */
    public function saveBranchProfile(Team $restaurant, Branch $branch, array $changes): void
    {
        $complete = $branch->missingProfileFields($restaurant) === [];
        $branch->forceFill($changes)->save();
        if ($branch->state() === BranchState::Active && $complete && $branch->missingProfileFields($restaurant)) {
            $this->notifyOwner($restaurant, [$branch], ActivationRequirement::Profile);
        }
    }

    public function applyResourceCutoff(Team $restaurant, Branch $branch, DashboardManagement $management, string $revision): bool
    {
        $current = $restaurant->branches()->with(['tables', 'workAreas', 'areaAssignments.product:id,name'])->findOrFail($branch->id);
        $management->require(ManagementAction::ViewBranchResources, $current);
        $tables = $current->tables->whereNotNull('queued_active');
        $areas = $current->workAreas->whereNotNull('queued');
        $assignments = $current->areaAssignments->where('is_queued', true);
        if ($tables->isNotEmpty()) {
            $management->require(ManagementAction::ConfigureTables, $current);
        }
        if ($areas->isNotEmpty()) {
            $management->require(ManagementAction::ConfigureWorkAreas, $current);
        }
        if ($assignments->isNotEmpty()) {
            $management->require(ManagementAction::AssignProductWorkAreas, $current);
        }
        if ($restaurant->withdrawn_at || $current->cutoffRevision() !== $revision) {
            return false;
        }
        if ($tables->contains(fn (DiningTable $table) => $table->queued_active === $table->is_active || $table->draft_active !== null)
            || $areas->contains(fn (WorkArea $area) => ! $area->hasValidQueuedChange())
            || $assignments->contains(fn (ProductAreaAssignment $assignment) => ! $assignment->hasValidQueuedChange($current))) {
            return false;
        }

        $hadTable = $current->hasActiveTable();
        $now = $this->clock->now()->startOfSecond();
        $previousTables = $current->tables->whereNotNull('applied_at')->map(fn (DiningTable $table) => $table->only(['id', 'name', 'is_active', 'applied_at']))->values();
        $previousAreas = $current->workAreas->whereNotNull('applied_at')->map(fn (WorkArea $area) => $area->only(['id', 'effective', 'applied_at']))->values();
        $previousAssignments = $current->areaAssignments->whereNotNull('area_id')
            ->map(fn (ProductAreaAssignment $assignment) => $assignment->only(['product_id', 'area_id', 'applied_at']))->values();
        DB::table('branch_resource_periods')->insert([
            'branch_id' => $current->id, 'started_at' => $current->resource_period_started_at,
            'ended_at' => $now, 'tables' => $previousTables->toJson(), 'work_areas' => $previousAreas->toJson(),
            'product_assignments' => $previousAssignments->toJson(),
        ]);
        foreach ($tables as $table) {
            $table->is_active = $table->queued_active;
            $table->applied_at = $now;
            $table->queued_active = null;
            $table->save();
        }
        foreach ($areas as $area) {
            $area->effective = $area->queued;
            $area->applied_at = $now;
            $area->queued = null;
            $area->save();
        }
        foreach ($assignments as $assignment) {
            $assignment->area_id = $assignment->queued_area_id;
            $assignment->applied_at = $now;
            $assignment->queued_area_id = null;
            $assignment->is_queued = false;
            $assignment->save();
        }
        $current->resource_period_started_at = $now;
        $current->resource_queue_version++;
        $current->save();
        if ($current->state() === BranchState::Active && $current->table_service && $hadTable && ! $current->hasActiveTable()) {
            $this->notifyOwner($restaurant, [$current], ActivationRequirement::Table);
        }

        return true;
    }

    /** @param iterable<Branch> $branches */
    private function notifyOwner(Team $restaurant, iterable $branches, ActivationRequirement $requirement): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        $notices = [];
        foreach ($branches as $branch) {
            $notices[] = [
                'restaurant_id' => $restaurant->id, 'branch_id' => $branch->id, 'requirement' => $requirement->value,
                'created_at' => $now, 'deliver_at' => $now,
            ];
        }
        DB::table('branch_readiness_notices')->insert($notices);
    }
}
