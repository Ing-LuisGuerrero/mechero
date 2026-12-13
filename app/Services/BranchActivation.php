<?php

namespace App\Services;

use App\Enums\ActivationRequirement;
use App\Enums\BranchState;
use App\Enums\ManagementAction;
use App\Models\Branch;
use App\Models\Team;

/** DashboardSessions holds the restaurant lock across the review and the write. */
final readonly class BranchActivation
{
    public function __construct(private EffectivePermissions $permissions) {}

    /**
     * @param  iterable<Branch>  $branches
     * @return array<int, array{missing: list<string>, blockers: list<string>, activationRevision: string|null}>
     */
    public function reviews(Team $restaurant, iterable $branches): array
    {
        $staffed = $this->permissions->hasAdministrativeEmployee($restaurant);
        $menu = $restaurant->publishedMenu();
        $menuRevision = array_filter($menu) ? hash('sha256', json_encode($menu, JSON_THROW_ON_ERROR)) : null;
        $reviews = [];
        foreach ($branches as $branch) {
            $missing = $branch->missingProfileFields($restaurant);
            $blockers = [];
            if ($missing) {
                $blockers[] = ActivationRequirement::Profile->value;
            }
            if (! $staffed) {
                $blockers[] = ActivationRequirement::Staff->value;
            }
            if ($menuRevision === null) {
                $blockers[] = ActivationRequirement::Menu->value;
            }
            if (! $branch->table_service && ! $branch->takeaway) {
                $blockers[] = ActivationRequirement::Modes->value;
            }
            if ($branch->table_service && ! $branch->hasActiveTable()) {
                $blockers[] = ActivationRequirement::Table->value;
            }
            $activationRevision = null;
            if (! $blockers && $restaurant->withdrawn_at === null && ($branch->isInInitialSetup() || $branch->state() === BranchState::Suspended)) {
                $activationRevision = hash('sha256', json_encode([
                    $restaurant->only(['id', 'name', 'slug', 'country', 'currency']), $menuRevision,
                    $branch->getAttributes(), $branch->tables, $branch->zones, $branch->workAreas,
                    $branch->areaAssignments->map->getAttributes(),
                ], JSON_THROW_ON_ERROR));
            }
            $reviews[$branch->id] = compact('missing', 'blockers', 'activationRevision');
        }

        return $reviews;
    }

    public function confirm(Team $restaurant, Branch $branch, DashboardManagement $management, string $revision): bool
    {
        $current = $restaurant->branches()->with(['tables', 'zones', 'workAreas', 'areaAssignments'])->lockForUpdate()->findOrFail($branch->id);
        $action = $current->state() === BranchState::Suspended ? ManagementAction::ReactivateBranches : ManagementAction::ActivateBranches;
        $management->require($action, $current);
        if ($this->reviews($restaurant, [$current])[$current->id]['activationRevision'] !== $revision) {
            return false;
        }

        if ($current->isInInitialSetup()) {
            $current->resource_period_started_at = now()->toImmutable();
        }
        $current->is_active = true;
        $current->suspended_at = null;
        $current->save();

        return true;
    }
}
