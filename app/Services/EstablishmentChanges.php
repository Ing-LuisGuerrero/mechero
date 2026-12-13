<?php

namespace App\Services;

use App\Enums\ActivationRequirement;
use App\Enums\BranchState;
use App\Models\Branch;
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
