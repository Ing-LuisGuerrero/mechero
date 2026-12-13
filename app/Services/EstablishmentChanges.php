<?php

namespace App\Services;

use App\Enums\ActivationRequirement;
use App\Enums\BranchState;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\Product;
use App\Models\Team;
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

    public function applyTableCutoff(Team $restaurant, Branch $branch, string $revision): bool
    {
        $current = $restaurant->branches()->with('tables')->findOrFail($branch->id);
        if ($restaurant->withdrawn_at || $current->cutoffRevision() !== $revision) {
            return false;
        }
        $queued = $current->tables->filter(fn (DiningTable $table) => $table->queued_active !== null);
        if ($queued->contains(fn (DiningTable $table) => $table->queued_active === $table->is_active || $table->draft_active !== null)) {
            return false;
        }

        $hadTable = $current->hasActiveTable();
        $now = $this->clock->now()->startOfSecond();
        $previous = $current->tables->whereNotNull('applied_at')->map(fn (DiningTable $table) => $table->only(['id', 'name', 'is_active', 'applied_at']))->values();
        DB::table('branch_resource_periods')->insert([
            'branch_id' => $current->id, 'started_at' => $current->resource_period_started_at,
            'ended_at' => $now, 'tables' => $previous->toJson(),
        ]);
        foreach ($queued as $table) {
            $table->is_active = $table->queued_active;
            $table->applied_at = $now;
            $table->queued_active = null;
            $table->save();
        }
        $current->resource_period_started_at = $now;
        $current->table_queue_version++;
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
