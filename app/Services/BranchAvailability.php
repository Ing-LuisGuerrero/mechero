<?php

namespace App\Services;

use App\Enums\ActivationRequirement;
use App\Enums\BranchState;
use App\Enums\ManagementAction;
use App\Models\Branch;
use App\Models\ServiceTerminal;
use App\Models\Team;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** DashboardSessions holds the restaurant lock across the review and the write. */
final readonly class BranchAvailability
{
    public function __construct(private EffectivePermissions $permissions, private AccountConfirmation $confirmation) {}

    /**
     * @param  iterable<Branch>  $branches
     * @return array<int, array{missing: list<string>, blockers: list<string>, activationRevision: string|null, suspensionRevision: string|null}>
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
            $suspensionRevision = $this->suspensionRevision($restaurant, $branch);
            $reviews[$branch->id] = compact('missing', 'blockers', 'activationRevision', 'suspensionRevision');
        }

        return $reviews;
    }

    private function suspensionRevision(Team $restaurant, Branch $branch): ?string
    {
        if ($restaurant->withdrawn_at !== null || $branch->state() !== BranchState::Active) {
            return null;
        }

        // The branch trigger advances terminal_version on every suspension, even if the branch reopens immediately.
        return hash('sha256', json_encode([
            $restaurant->only(['id', 'name', 'slug']),
            $branch->only(['id', 'name', 'slug', 'table_service', 'takeaway', 'terminal_version']),
        ], JSON_THROW_ON_ERROR));
    }

    public function suspend(Team $restaurant, Branch $branch, DashboardManagement $management, string $revision): bool
    {
        $current = $restaurant->branches()->lockForUpdate()->findOrFail($branch->id);
        $management->require(ManagementAction::SuspendBranches, $current);
        if ($this->suspensionRevision($restaurant, $current) !== $revision) {
            return false;
        }

        $current->is_active = false;
        $current->suspended_at = now();
        $current->save();
        $this->endTerminalSessions($current);

        return true;
    }

    public function closureRevision(Team $restaurant, Branch $branch, int $headquartersId, int $headquartersVersion): ?string
    {
        if ($restaurant->withdrawn_at !== null || $branch->id === $headquartersId || $branch->state() === BranchState::Closed) {
            return null;
        }

        return hash('sha256', json_encode([
            'permanent-closure', $restaurant->only(['id', 'name', 'slug']), $headquartersId, $headquartersVersion,
            $branch->only(['id', 'name', 'slug', 'terminal_version']), $branch->state(),
        ], JSON_THROW_ON_ERROR));
    }

    public function closePermanently(
        Team $restaurant, Branch $branch, DashboardManagement $management, string $revision,
        #[SensitiveParameter] string $password, #[SensitiveParameter] ?string $code, #[SensitiveParameter] ?string $recoveryCode,
    ): bool {
        $current = $restaurant->branches()->lockForUpdate()->findOrFail($branch->id);
        $owner = $management->require(ManagementAction::PermanentlyCloseBranches, $current);
        $headquarters = DB::table('restaurant_headquarters')->where('restaurant_id', $restaurant->id)->sharedLock()->sole();
        if ($this->closureRevision($restaurant, $current, $headquarters->branch_id, $headquarters->version) !== $revision) {
            return false;
        }

        $this->confirmation->verify($owner, 'branch-closure', $password, $code, $recoveryCode);
        $current->is_active = false;
        $current->permanently_closed_at = now();
        $current->save();
        $this->endTerminalSessions($current);

        return true;
    }

    private function endTerminalSessions(Branch $branch): void
    {
        DB::table('terminal_employee_sessions')->whereIn('terminal_id',
            ServiceTerminal::query()->where('branch_id', $branch->id)->select('id'))->delete();
    }

    public function activate(Team $restaurant, Branch $branch, DashboardManagement $management, string $revision): bool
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
